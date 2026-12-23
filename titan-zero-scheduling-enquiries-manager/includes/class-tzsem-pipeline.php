<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-pipeline-rules.php';
require_once __DIR__ . '/class-tzsem-booking-outcome-tasks.php';
require_once __DIR__ . '/class-tzsem-stored-data.php';
require_once __DIR__ . '/class-tzsem-capacity-lock.php';
require_once __DIR__ . '/class-tzsem-connected-booking.php';
require_once __DIR__ . '/class-tzsem-smart-task-outbox.php';
require_once __DIR__ . '/class-tzsem-transaction-storage.php';
require_once __DIR__ . '/class-tzsem-booking-capacity-reader.php';
require_once __DIR__ . '/class-tzsem-scheduling.php';
require_once __DIR__ . '/class-tzsem-calendar.php';
require_once __DIR__ . '/class-tzsem-pipeline-notification-outbox.php';
require_once __DIR__ . '/class-tzsem-workspace-customer-owner.php';
require_once __DIR__ . '/agents/class-tzsem-orchestrator.php';

/**
 * Booking pipeline for bookings created by the assistant and by channel agents.
 *
 * This class holds the state and the calendar writes. The work is done by agents, run by the orchestrator:
 *   booking-intake (worker)     writes the booking as Pending and marks it processing
 *   booking-check (specialist)  runs the compliance checks; pass marks it processed
 *   slot-check (specialist)     confirms the slot is still free under the capacity lock
 *   approver (specialist)       approves, only when automatic approval is on
 * Staff approve or reject from the Pipeline screen. The pipeline manager holds the policy (automatic approval)
 * and can reject escalated bookings. The supervisor runs hourly to retry or escalate bookings left behind.
 *
 * Every move is written to tz_pipeline_events, so the event log doubles as telemetry.
 * Calendar status is only changed here through approve() and reject(), or by the supervisor's escalation,
 * which never changes it.
 *
 * Hooks:
 *   filter tz_sem_ai_create_booking        creates a booking (AI assistant)
 *   filter tzsem_pipeline_source          label for where the booking came from, e.g. "whatsapp:inbound"
 *   filter tzsem_pipeline_autonomous      true to approve automatically once the slot check passes
 *   filter tzsem_pipeline_slot_capacity   places per slot (default 1)
 *   filter tzsem_pipeline_duration        slot length in minutes (default 60)
 *   filter tzsem_pipeline_fulfilment_reasons  extra slot-check reasons (for workers and resources)
 *   action tzsem_pipeline_moved           after every state change: booking_id, from, to, stage, reason
 */
final class TZSEM_Pipeline {

    const TABLE_STATE  = TZSEM_Tables::PIPELINE;
    const TABLE_EVENTS = TZSEM_Tables::PIPELINE_EVENTS;
    const MESSAGES     = TZSEM_Tables::BOOKINGS;
    const OPTION_DB    = 'tz_sem_pipeline_db_version';
    const DB_VERSION   = '2';
    const CRON         = 'tz_sem_pipeline_supervisor';
    const ACTION_MOVED = 'tzsem_pipeline_moved';
    const MAX_BATCH    = 50;
    const SCAN_LIMIT   = 5000;

    public static function register() {
        add_action( 'init', array( __CLASS__, 'maybe_install' ) );
        add_action( self::CRON, array( __CLASS__, 'supervise' ) );
        add_filter( 'tz_sem_ai_create_booking', array( __CLASS__, 'ai_create_booking' ), 10, 2 );
    }

    /* ---------- Schema ---------- */

    public static function maybe_install() {
        if ( get_option( self::OPTION_DB ) !== self::DB_VERSION ) {
            global $wpdb;
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $p  = $wpdb->prefix;
            $cc = $wpdb->get_charset_collate();
            dbDelta( "CREATE TABLE {$p}" . self::TABLE_STATE . " (
                booking_id BIGINT(20) UNSIGNED NOT NULL,
                company_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                formid BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                state VARCHAR(20) NOT NULL DEFAULT 'processing',
                reason VARCHAR(500) NOT NULL DEFAULT '',
                source VARCHAR(60) NOT NULL DEFAULT '',
                attempts SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
                created DATETIME NOT NULL,
                updated DATETIME NOT NULL,
                PRIMARY KEY  (booking_id),
                KEY state_updated (state, updated)
            ) ENGINE=InnoDB $cc;" );
            dbDelta( "CREATE TABLE {$p}" . self::TABLE_EVENTS . " (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                company_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                booking_id BIGINT(20) UNSIGNED NOT NULL,
                stage VARCHAR(20) NOT NULL DEFAULT '',
                from_state VARCHAR(20) NOT NULL DEFAULT '',
                to_state VARCHAR(20) NOT NULL DEFAULT '',
                actor VARCHAR(60) NOT NULL DEFAULT '',
                reason VARCHAR(500) NOT NULL DEFAULT '',
                created DATETIME NOT NULL,
                PRIMARY KEY  (id),
                KEY booking_id (booking_id),
                KEY created (created)
            ) ENGINE=InnoDB $cc;" );
            update_option( self::OPTION_DB, self::DB_VERSION, false );
        }
        if ( ! wp_next_scheduled( self::CRON ) ) {
            wp_schedule_event( time() + 600, 'hourly', self::CRON );
        }
    }

    /* ---------- Entry points ---------- */

    /** Filter callback for the AI assistant's booking hook. Returns the array the assistant expects. */
    public static function ai_create_booking( $result, $args ) {
        if ( null !== $result ) { return $result; }
        if ( ! is_array( $args ) || empty( $args['formid'] ) || ! isset( $args['draft'] ) || ! is_array( $args['draft'] ) ) {
            return $result;
        }
        $source = (string) apply_filters( 'tzsem_pipeline_source', 'scheduling', $args );
        $source = substr( sanitize_text_field( $source ), 0, 60 );
        return self::submit( (int) $args['formid'], $args['draft'], $source );
    }

    /**
     * Entry point for a new booking. The orchestrator runs intake, then the checks.
     * Returns ok, booking_id, state and status ('confirmed' or 'pending_confirmation'), or ok false and an error code.
     * error codes: invalid_form, invalid_slot, invalid_duration, slot_taken, busy, save_failed.
     */
    public static function submit( $formid, array $draft, $source = 'scheduling' ) {
        return TZSEM_Orchestrator::submit( $formid, $draft, $source );
    }

    /**
     * Booking agent's intake: writes the booking to the calendar as Pending and marks it processing.
     * Returns ok and booking_id, or ok false and an error code. Called by the booking-intake worker only.
     */
    public static function intake( $formid, array $draft, $source = 'scheduling' ) {
        global $wpdb;
        $formid = (int) $formid;
        if ( $formid < 1 ) { return self::fail( 'invalid_form' ); }
        // Write under the calendar owner, resolved as occupied_count() resolves it. Refuse an unknown
        // owner, and refuse when a request company is active and differs from that owner.
        $owner_company  = TZSEM_Scoped_Store::company_for_form( $formid );
        $active_company = TZSEM_Scoped_Store::company_id();
        if ( $owner_company < 1 || ( $active_company > 0 && $active_company !== $owner_company ) ) {
            return self::fail( 'invalid_form' );
        }

        $parts = self::slot_parts( $draft );
        if ( null === $parts ) { return self::fail( 'invalid_slot' ); }

        $duration = (int) apply_filters( 'tzsem_pipeline_duration', TZSEM_Pipeline_Rules::DEFAULT_DURATION, $draft );
        $slot     = TZSEM_Pipeline_Rules::slot_string( $parts['start'], $duration );
        if ( '' === $slot ) { return self::fail( 'invalid_duration' ); }
        $date  = $parts['date'];
        $now   = current_time( 'mysql' );
        $f     = self::customer_fields( $draft );
        // Bind only to a real native customer record. Never trust an arbitrary incoming ID.
        $customer_id = isset( $draft['customer_id'] ) ? absint( $draft['customer_id'] ) : 0;
        require_once __DIR__ . '/class-tzsem-local-customers.php';
        if ( $customer_id ) {
            $crm_row = TZSEM_Local_Customers::find( $customer_id );
            $current_company = class_exists( 'TZSEM_Scoped_Store', false ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
            if ( TZSEM_Workspace_Customer_Owner::matches( $crm_row, $current_company ) ) {
                $crm_row = (object) $crm_row;
                $f['customer_name'] = isset( $crm_row->name ) && is_scalar( $crm_row->name ) ? sanitize_text_field( (string) $crm_row->name ) : '';
                $f['customer_email'] = isset( $crm_row->email ) && is_string( $crm_row->email ) ? sanitize_email( $crm_row->email ) : '';
                $f['customer_phone'] = isset( $crm_row->phone ) && is_scalar( $crm_row->phone ) ? sanitize_text_field( (string) $crm_row->phone ) : '';
            } else {
                $customer_id = 0;
            }
        } else {
            $customer_id = 0;
        }

        $lock  = TZSEM_Capacity_Lock::acquire( $wpdb, $formid );
        if ( false === $lock ) { return self::fail( 'busy' ); }

        $authority = TZSEM_Connected_Booking::lock_local_forms( $wpdb, array( $formid ) );
        if ( false === $authority ) { TZSEM_Capacity_Lock::release( $wpdb, $lock ); return self::fail( 'local_authority_unavailable' ); }
        try {
        $capacity = self::capacity( $formid, $date, $slot );
        $taken    = self::occupied_count( $formid, $date, $slot, 0 );
        if ( PHP_INT_MAX === $taken || $capacity < 1 ) { return self::fail('availability_unavailable'); }
        if ( ! TZSEM_Pipeline_Rules::fulfilment( array( 'occupied' => $taken, 'capacity' => $capacity ) )['ok'] ) {
            return self::fail( 'slot_taken' );
        }

        $data = array_merge( $f, array(
            'customer_id' => $customer_id,
            'apps'         => array( array(
                'date'         => $date,
                'slot'         => $slot,
                'field'        => '',
                'service'      => $f['service_type'],
                'cancelled'    => 'Pending',
                'cancelreason' => '',
                'quantity'     => 1,
                'serviceindex' => 0,
            ) ),
            'source'       => $source,
            'app_status_1' => 'Pending',
        ) );

        $lines = array();
        foreach ( $f as $key => $value ) {
            if ( '' !== $value ) { $lines[] = ucwords( str_replace( '_', ' ', $key ) ) . ': ' . $value; }
        }
        $lines[] = 'Slot: ' . $date . ' ' . $slot;
        $lines[] = 'Source: ' . $source;

        $saved = $wpdb->insert( $wpdb->prefix . self::MESSAGES, array(
            'company_id' => $owner_company,
            'formid'      => $formid,
            'time'        => $now,
            'ipaddr'      => '',
            'notifyto'    => $f['customer_email'],
            'posted_data' => serialize( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The calendar stores bookings this way.
            'data'        => implode( "\n", $lines ),
            'whoadded'    => '0',
        ) );
        if ( ! $saved ) {
            return self::fail( 'save_failed' );
        }
        $id = (int) $wpdb->insert_id;

        $tracked = $wpdb->insert( $wpdb->prefix . self::TABLE_STATE, array(
            'company_id' => $owner_company,
            'booking_id' => $id,
            'formid'     => $formid,
            'state'      => TZSEM_Pipeline_Rules::PROCESSING,
            'reason'     => '',
            'source'     => $source,
            'attempts'   => 0,
            'created'    => $now,
            'updated'    => $now,
        ) );
        if ( ! $tracked ) {
            // Keep the capacity mutex until the partial booking is removed. Releasing
            // it first allows a competing request to count a doomed reservation.
            $rolled_back = $wpdb->delete( $wpdb->prefix . self::MESSAGES, array( 'id' => $id, 'company_id' => $owner_company, 'formid' => $formid ) );
            if ( 1 !== (int) $rolled_back ) {
                // Report explicitly: a failed cleanup may leave a pending booking.
                return self::fail( 'rollback_failed' );
            }
            return self::fail( 'save_failed' );
        }
        } finally {
            TZSEM_Connected_Booking::unlock_forms( $wpdb, $authority );
            TZSEM_Capacity_Lock::release( $wpdb, $lock );
        }
        self::log( $id, 'intake', '', TZSEM_Pipeline_Rules::PROCESSING, $source, 'booking received' );

        return array( 'ok' => true, 'booking_id' => $id, 'state' => TZSEM_Pipeline_Rules::PROCESSING );
    }

    /* ---------- Staff and supervisor actions ---------- */

    /**
     * Staff approval. Checks the slot is still free, then confirms the booking in the calendar.
     * The automatic approver calls this too, with actor "specialist:approver".
     */
    public static function approve( $id, $actor = 'staff', $reason = 'approved by staff' ) {
        global $wpdb;
        $id  = (int) $id;
        $row = self::row( $id );
        if ( ! $row ) { return self::fail( 'not_found' ); }
        if ( ! TZSEM_Pipeline_Rules::can_move( $row->state, TZSEM_Pipeline_Rules::APPROVED ) ) { return self::fail( 'bad_transition' ); }
        $facts = self::details( $id );
        if ( null === $facts ) { return self::fail( 'unreadable' ); }

        $lock = TZSEM_Capacity_Lock::acquire( $wpdb, $facts['formid'] );
        if ( false === $lock ) { return self::fail( 'busy' ); }
        $authority = TZSEM_Connected_Booking::lock_local_forms( $wpdb, array( $facts['formid'] ) );
        if ( false === $authority ) { TZSEM_Capacity_Lock::release( $wpdb, $lock ); return self::fail( 'local_authority_unavailable' ); }
        $safe_unlock = true;
        try {
        // The state and slot observed before the mutex may be stale after waiting.
        $locked_row = self::row( $id );
        $locked_facts = self::details( $id );
        if ( ! $locked_row || ! TZSEM_Pipeline_Rules::can_move( $locked_row->state, TZSEM_Pipeline_Rules::APPROVED ) ||
             null === $locked_facts || (int) $locked_facts['formid'] !== (int) $facts['formid'] ) {
            return self::fail( 'bad_transition' );
        }
        $facts = $locked_facts;
        $parts=TZSEM_Pipeline_Rules::split_slot($facts['slot']);
        try {
            if ( null===$parts || TZSEM_Pipeline_Rules::duration_minutes($parts['start'],$parts['end'])===null ||
                 TZSEM_Calendar::instant($facts['date'].' '.$parts['start'].':00',wp_timezone()) <= time() ||
                 TZSEM_Calendar::instant($facts['date'].' '.$parts['end'].':00',wp_timezone()) -
                 TZSEM_Calendar::instant($facts['date'].' '.$parts['start'].':00',wp_timezone()) !== $facts['duration']*60 ) { return self::fail('slot_unavailable'); }
        } catch(Throwable $error) { return self::fail('slot_unavailable'); }
        $occupied = self::occupied_count( $facts['formid'], $facts['date'], $facts['slot'], $id );
        $capacity = self::capacity( $facts['formid'], $facts['date'], $facts['slot'] );
        if ( PHP_INT_MAX === $occupied || $capacity < 1 ) { return self::fail('availability_unavailable'); }
        $check = TZSEM_Pipeline_Rules::fulfilment( array( 'occupied'=>$occupied, 'capacity'=>$capacity ) );
        if ( ! $check['ok'] ) {
            return self::fail( 'slot_taken' );
        }
        return self::transactional_decision( $id, TZSEM_Pipeline_Rules::APPROVED,
            0 === strpos( (string) $actor, 'specialist:' ) ? 'specialist' : 'staff', $actor, $reason, '', $facts, $safe_unlock );
        } finally {
            if ( $safe_unlock ) {
                TZSEM_Connected_Booking::unlock_forms( $wpdb, $authority );
                TZSEM_Capacity_Lock::release( $wpdb, $lock );
            }
        }
    }

    /** Staff rejection. Marks the calendar entry Rejected. */
    public static function reject( $id, $actor = 'staff', $reason = 'rejected by staff' ) {
        global $wpdb;
        $id  = (int) $id;
        $row = self::row( $id );
        if ( ! $row ) { return self::fail( 'not_found' ); }
        if ( ! TZSEM_Pipeline_Rules::can_move( $row->state, TZSEM_Pipeline_Rules::REJECTED ) ) { return self::fail( 'bad_transition' ); }
        $lock = TZSEM_Capacity_Lock::acquire( $wpdb, (int) $row->formid );
        if ( false === $lock ) { return self::fail( 'busy' ); }
        $safe_unlock = true;
        try {
            $locked_row = self::row( $id );
            if ( ! $locked_row || (int) $locked_row->formid !== (int) $row->formid ||
                 ! TZSEM_Pipeline_Rules::can_move( $locked_row->state, TZSEM_Pipeline_Rules::REJECTED ) ) {
                return self::fail( 'bad_transition' );
            }
            return self::transactional_decision( $id, TZSEM_Pipeline_Rules::REJECTED,
                'staff', $actor, $reason, 'Rejected', null, $safe_unlock );
        } finally {
            if ( $safe_unlock ) { TZSEM_Capacity_Lock::release( $wpdb, $lock ); }
        }
    }

    /**
     * Staff asks for another check. Escalated bookings go back to processing and run the checks again.
     * Processed bookings run the slot check again.
     */
    public static function recheck( $id, $actor = 'staff' ) {
        $id  = (int) $id;
        $row = self::row( $id );
        if ( ! $row ) { return self::fail( 'not_found' ); }
        if ( TZSEM_Pipeline_Rules::ESCALATED === $row->state ) {
            if ( ! self::move( $id, TZSEM_Pipeline_Rules::PROCESSING, 'staff', 'sent back for another check', $actor ) ) { return self::fail( 'bad_transition' ); }
            return array( 'ok' => true, 'state' => TZSEM_Orchestrator::advance( $id ) );
        }
        if ( TZSEM_Pipeline_Rules::PROCESSED === $row->state ) {
            return array( 'ok' => true, 'state' => TZSEM_Orchestrator::advance( $id ) );
        }
        return self::fail( 'bad_transition' );
    }

    /**
     * Supervisor (hourly). Escalates bookings stuck in processing too long. Retries bookings left in
     * processing, and in processed when automatic approval is on. Never approves on its own unless automatic approval is on.
     */
    public static function supervise() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_STATE;

        // WP-Cron has no signed-in user, so each booking runs in its own company's scope (see in_company()).
        $stuck = $wpdb->get_results( $wpdb->prepare(
            "SELECT booking_id, company_id FROM %i WHERE state = %s AND updated <= %s ORDER BY updated ASC LIMIT %d",
            $table, TZSEM_Pipeline_Rules::PROCESSING, self::ago( TZSEM_Pipeline_Rules::STUCK_AFTER ), self::MAX_BATCH
        ) );
        foreach ( (array) $stuck as $row ) {
            self::in_company( (int) $row->company_id, function () use ( $row ) {
                self::move( (int) $row->booking_id, TZSEM_Pipeline_Rules::ESCALATED, 'supervisor', 'timed out in processing' );
            } );
        }

        $retry = $wpdb->get_results( $wpdb->prepare(
            "SELECT booking_id, company_id, state, source FROM %i WHERE state IN (%s, %s) AND updated <= %s ORDER BY updated ASC LIMIT %d",
            $table, TZSEM_Pipeline_Rules::PROCESSING, TZSEM_Pipeline_Rules::PROCESSED, self::ago( TZSEM_Pipeline_Rules::RETRY_AFTER ), self::MAX_BATCH
        ) );
        foreach ( (array) $retry as $row ) {
            self::in_company( (int) $row->company_id, function () use ( $row ) {
                $id = (int) $row->booking_id;
                if ( TZSEM_Pipeline_Rules::PROCESSING === $row->state || self::autonomous( $id, (string) $row->source ) ) {
                    TZSEM_Orchestrator::advance( $id );
                }
            } );
        }
    }

    /**
     * Runs $work with the request's company pinned to $company, then restores the previous scope. The pin
     * uses the tz_current_company_id filter, the same hook Workspace and Scheduling & Enquiries Manager use for company scope.
     */
    private static function in_company( $company, $work ) {
        $company = absint( $company );
        $pin     = static function () use ( $company ) { return $company; };
        add_filter( 'tz_current_company_id', $pin, 1000 );
        try {
            return $work();
        } finally {
            remove_filter( 'tz_current_company_id', $pin, 1000 );
        }
    }

    /* ---------- Reading ---------- */

    /** Telemetry for the last N days: counts per state, and average minutes from booking to approval. */
    public static function stats( $days = 30 ) {
        global $wpdb;
        $days  = max( 1, min( 365, (int) $days ) );
        $table = $wpdb->prefix . self::TABLE_STATE;
        $since = self::ago( $days * DAY_IN_SECONDS );

        // Company isolation: totals cover only the request's company. No company means no totals.
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 ) {
            return array( 'days' => $days, 'available' => false, 'counts' => array(), 'avg_minutes_to_approve' => null );
        }

        $counts = $wpdb->get_results( $wpdb->prepare( "SELECT state, COUNT(*) AS n FROM %i WHERE company_id = %d AND created >= %s GROUP BY state", $table, $company, $since ) );
        $counts_available = is_array( $counts ) && empty( $wpdb->last_error );
        if ( ! $counts_available ) { $counts = array(); }
        $avg    = $wpdb->get_var( $wpdb->prepare(
            "SELECT AVG(TIMESTAMPDIFF(MINUTE, created, updated)) FROM %i WHERE company_id = %d AND state = %s AND created >= %s",
            $table, $company, TZSEM_Pipeline_Rules::APPROVED, $since
        ) );
        $average_available = empty( $wpdb->last_error );
        $out = array( 'days' => $days, 'available' => $counts_available && $average_available, 'counts' => array(), 'avg_minutes_to_approve' => null );
        foreach ( $counts as $c ) { $out['counts'][ (string) $c->state ] = (int) $c->n; }
        if ( null !== $avg ) { $out['avg_minutes_to_approve'] = round( (float) $avg, 1 ); }
        return $out;
    }

    /** Booking facts for the checks and the staff screen, or null if the row is not a readable pipeline booking. */
    public static function details( $id ) {
        global $wpdb;
        // Company isolation: the booking is read only inside the request's company. No company means no row.
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 ) { return null; }
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT formid, notifyto, posted_data FROM %i WHERE id = %d AND company_id = %d', $wpdb->prefix . self::MESSAGES, (int) $id, $company ) );
        if ( ! $row ) { return null; }
        $data = TZSEM_Stored_Data::decode_booking( (string) $row->posted_data );
        if ( ! is_array( $data ) || empty( $data['apps'][0] ) || ! is_array( $data['apps'][0] ) ) { return null; }
        $app   = $data['apps'][0];
        $slot  = (string) ( $app['slot'] ?? '' );
        $split = TZSEM_Pipeline_Rules::split_slot( $slot );
        if ( null === $split ) { return null; }
        $duration = TZSEM_Pipeline_Rules::duration_minutes( $split['start'], $split['end'] );
        return array(
            'formid'   => (int) $row->formid,
            'date'     => (string) ( $app['date'] ?? '' ),
            'slot'     => $slot,
            'start'    => $split['start'],
            'duration' => null === $duration ? 0 : $duration,
            'service'  => (string) ( $app['service'] ?? '' ),
            'name'     => (string) ( $data['customer_name'] ?? '' ),
            'email'    => (string) ( $data['customer_email'] ?? $row->notifyto ),
            'phone'    => (string) ( $data['customer_phone'] ?? '' ),
        );
    }

    public static function state_of( $id ) {
        $row = self::row( (int) $id );
        return $row ? (string) $row->state : '';
    }

    public static function row( $id ) {
        global $wpdb;
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 || (int) $id < 1 ) { return null; }
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE booking_id = %d AND company_id = %d', $wpdb->prefix . self::TABLE_STATE, (int) $id, $company ) );
    }

    /* ---------- Used by the agents ---------- */

    /**
     * Moves a booking to a new state. The update only applies if the state is still the one we read,
     * so two requests cannot both move the same booking.
     */
    public static function move( $id, $to, $stage, $reason = '', $actor = '', $notify = true, $within_transaction = false ) {
        global $wpdb;
        $id  = (int) $id;
        // Standalone transitions must not leave state changed without an audit event.
        // Decisions already own a transaction and explicitly opt out of nesting.
        if ( ! $within_transaction ) {
            if ( ! self::move_storage_ready() || false === $wpdb->query( 'START TRANSACTION' ) ) { return false; }
        }
        $committed = false;
        try {
        $row = self::row( $id );
        if ( ! $row ) { return false; }
        $from = (string) $row->state;
        if ( ! TZSEM_Pipeline_Rules::can_move( $from, $to ) ) { return false; }

        $attempts = (int) $row->attempts;
        if ( TZSEM_Pipeline_Rules::PROCESSING === $to && TZSEM_Pipeline_Rules::ESCALATED === $from ) { $attempts++; }
        $done = $wpdb->update(
            $wpdb->prefix . self::TABLE_STATE,
            array(
                'state'    => $to,
                'reason'   => substr( sanitize_text_field( (string) $reason ), 0, 500 ),
                'attempts' => $attempts,
                'updated'  => current_time( 'mysql' ),
            ),
            array( 'booking_id' => $id, 'company_id' => (int) $row->company_id, 'state' => $from )
        );
        if ( 1 !== (int) $done ) { return false; }

        if ( ! self::log( $id, $stage, $from, $to, '' !== $actor ? $actor : $stage, $reason ) ) { return false; }
        if ( ! $within_transaction && false === $wpdb->query( 'COMMIT' ) ) { return false; }
        $committed = true;
        } catch ( Throwable $error ) {
            return false;
        } finally {
            if ( ! $within_transaction && ! $committed ) { $wpdb->query( 'ROLLBACK' ); }
        }
        if ( $notify ) {
            do_action( 'tzsem_pipeline_moved', $id, $from, $to, $stage, (string) $reason );
        }
        return true;
    }

    /** Writes a note to the event log without changing the state. */
    public static function note( $id, $stage, $text ) {
        $state = self::state_of( $id );
        if ( '' !== $state ) {
            self::log( (int) $id, $stage, $state, $state, $stage, $text );
        }
    }

    /**
     * Pipeline appointments have a legacy calendar-wide identity, not a configured service ID.
     * Use the most conservative configured buffers/capacity across that calendar instead of
     * pretending exact slot strings are the occupancy boundary.
     */
    private static function calendar_facts( $formid, $company ) {
        global $wpdb;
        $raw = $wpdb->get_var( $wpdb->prepare( 'SELECT form_structure FROM %i WHERE id=%d AND company_id=%d',
            $wpdb->prefix . TZSEM_Tables::FORMS, (int)$formid, (int)$company ) );
        if ( ! is_string($raw) || ! empty($wpdb->last_error) ) { return null; }
        $form = json_decode($raw);
        if ( ! is_array($form) || ! isset($form[0]) || ! is_array($form[0]) ) { return null; }
        try {
            $map = TZSEM_Scheduling::configuration($form[0]);
            $before=0; $after=0; $capacity=1000;
            foreach($map as $field){foreach($field['services'] as $service){
                $before=max($before,$service['pb']); $after=max($after,$service['pa']); $capacity=min($capacity,$service['capacity']);
            }}
            return array('before'=>$before,'after'=>$after,'capacity'=>$capacity);
        } catch (Throwable $error) { return null; }
    }

    /** Peak overlapping occupancy, not just equal slot strings. Read every page; unknown storage fails closed. */
    public static function occupied_count( $formid, $date, $slot, $exclude_id = 0 ) {
        $company = (int) TZSEM_Scoped_Store::company_for_form( (int) $formid );
        $active_company = (int) TZSEM_Scoped_Store::company_id();
        if ( $company < 1 || ( $active_company > 0 && $active_company !== $company ) ) { return PHP_INT_MAX; }
        $facts = self::calendar_facts($formid,$company);
        if ( null === $facts ) { return PHP_INT_MAX; }
        $rows = TZSEM_Booking_Capacity_Reader::all_for_calendar((int)$formid,$company);
        if ( ! is_array($rows) ) { return PHP_INT_MAX; }
        try {
            $candidate=TZSEM_Scheduling::interval($date,$slot,$facts['before'],$facts['after']);
            $events=array();
            foreach($rows as $row){
                if ((int)$row->id===(int)$exclude_id){continue;}
                $data=TZSEM_Stored_Data::decode_booking((string)$row->posted_data);
                if (!is_array($data)){return PHP_INT_MAX;}
                if (!array_key_exists('apps',$data)){continue;}
                if (!is_array($data['apps'])){return PHP_INT_MAX;}
                foreach($data['apps'] as $app){
                    if (!is_array($app)){return PHP_INT_MAX;}
                    $locked=array_key_exists('lock',$data);
                    // Only explicit release states relinquish capacity; unknown extensions are conservative.
                    if (!$locked && in_array($app['cancelled']??'',array('Cancelled','Cancelled by customer','Rejected'),true)){continue;}
                    $range=TZSEM_Scheduling::interval($app['date']??null,$app['slot']??null,$facts['before'],$facts['after']);
                    $start=max($range['start'],$candidate['start']);$end=min($range['end'],$candidate['end']);
                    if ($start >= $end){continue;}
                    $q=$app['quant']??($app['quantity']??1);
                    if ($locked || (-1===(int)($app['serviceindex']??0)&&''===($app['field']??''))){return 1000;}
                    $quantity=TZSEM_Scheduling::integer($q,1,100000);
                    if (null===$quantity){return PHP_INT_MAX;}
                    $events[$start]=($events[$start]??0)+$quantity; $events[$end]=($events[$end]??0)-$quantity;
                }
            }
            ksort($events,SORT_NUMERIC);$count=0;$peak=0;
            foreach($events as $change){$count+=$change;$peak=max($peak,$count);}
            return $peak;
        } catch(Throwable $error){return PHP_INT_MAX;}
    }

    /** Explicit pipeline policy may be more restrictive, never more permissive than configured service capacities. */
    public static function capacity( $formid, $date, $slot ) {
        $company=(int)TZSEM_Scoped_Store::company_for_form((int)$formid);
        $facts=$company>0?self::calendar_facts($formid,$company):null;
        if(null===$facts){return 0;}
        $capacity = (int) apply_filters( 'tzsem_pipeline_slot_capacity', 1, (int) $formid, $date, $slot );
        return max(1,min($facts['capacity'],1000,$capacity));
    }

    /**
     * Whether a booking that has passed the checks is approved without staff. The pipeline manager's
     * policy sets the default. The tzsem_pipeline_autonomous filter can override it.
     */
    public static function autonomous( $id, $source ) {
        $default = class_exists( 'TZSEM_Manager_Pipeline' ) ? (bool) TZSEM_Manager_Pipeline::policy()['autonomous'] : false;
        $args = array( 'booking_id' => (int) $id, 'source' => (string) $source );
        $autonomous = (bool) apply_filters( 'tzsem_pipeline_autonomous', $default, $args );
        return $autonomous;
    }

    /* ---------- Internals ---------- */

    private static function log( $id, $stage, $from, $to, $actor, $reason ) {
        global $wpdb;
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 || (int) $id < 1 ) { return; }
        return 1 === (int) $wpdb->insert( $wpdb->prefix . self::TABLE_EVENTS, array(
            'company_id' => $company,
            'booking_id' => (int) $id,
            'stage'      => substr( (string) $stage, 0, 20 ),
            'from_state' => substr( (string) $from, 0, 20 ),
            'to_state'   => substr( (string) $to, 0, 20 ),
            'actor'      => substr( sanitize_text_field( (string) $actor ), 0, 60 ),
            'reason'     => substr( sanitize_text_field( (string) $reason ), 0, 500 ),
            'created'    => current_time( 'mysql' ),
        ) );
    }

    /**
     * Require all tables touched by a decision to be genuinely transactional.
     * START TRANSACTION on a MyISAM table would silently leave a partial decision.
     */
    private static function decision_storage_ready() {
        global $wpdb;
        foreach ( array( self::MESSAGES, self::TABLE_STATE, self::TABLE_EVENTS, TZSEM_Pipeline_Notification_Outbox::TABLE ) as $suffix ) {
            $table = $wpdb->prefix . $suffix;
            $engine = $wpdb->get_var( $wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table
            ) );
            if ( ! is_string( $engine ) || 'INNODB' !== strtoupper( $engine ) ) { return false; }
        }
        return true;
    }

    /** Require transactional storage before a standalone state + event mutation. */
    private static function move_storage_ready() {
        global $wpdb;
        foreach ( array( self::TABLE_STATE, self::TABLE_EVENTS ) as $suffix ) {
            $engine = $wpdb->get_var( $wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
                $wpdb->prefix . $suffix
            ) );
            if ( ! is_string( $engine ) || 'INNODB' !== strtoupper( $engine ) ) { return false; }
        }
        return true;
    }

    /** Apply calendar/state/event changes as one database commit; publish hooks only after COMMIT. */
    private static function transactional_decision( $id, $to, $stage, $actor, $reason, $status, $approval_facts, &$safe_unlock ) {
        global $wpdb;
        $approving = TZSEM_Pipeline_Rules::APPROVED === $to;
        if ( ! self::decision_storage_ready() || ( $approving && (
             ! TZSEM_Smart_Task_Outbox::schema_ready() ||
             ! TZSEM_Transaction_Storage::require_innodb( array( TZSEM_Smart_Task_Outbox::table() ), $wpdb ) ) ) ) { return self::fail( 'transaction_storage_required' ); }
        $committed = false;
        $commit_attempted = false;
        $from = '';
        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) || ! empty($wpdb->last_error) ) { return self::fail( 'transaction_unavailable' ); }
            $row = self::row( $id );
            if ( ! $row || ! TZSEM_Pipeline_Rules::can_move( $row->state, $to ) ) {
                return self::fail( 'bad_transition' );
            }
            $from = (string) $row->state;
            $snapshot = self::calendar_snapshot( $id );
            if ( null === $snapshot ) { return self::fail( 'unreadable' ); }
            $calendar = TZSEM_Stored_Data::decode_booking( $snapshot->posted_data );
            // The capacity check was performed under the form lock for exactly this pending appointment.
            // Never restore a cancelled/edited/ambiguous appointment or mark a different slot as confirmed.
            if ( $approving && ( ! is_array( $approval_facts ) ||
                 (int) $snapshot->formid !== (int) $approval_facts['formid'] ||
                 ! isset( $calendar['apps'] ) || ! is_array( $calendar['apps'] ) || array_keys( $calendar['apps'] ) !== array( 0 ) ||
                 'Pending' !== ( $calendar['apps'][0]['cancelled'] ?? null ) ||
                 $approval_facts['date'] !== ( $calendar['apps'][0]['date'] ?? null ) ||
                 $approval_facts['slot'] !== ( $calendar['apps'][0]['slot'] ?? null ) ) ) { return self::fail( 'bad_transition' ); }
            if ( ! self::set_calendar_status( $id, $snapshot->posted_data, $status, 'Rejected' === $status ? $reason : '' ) ) {
                return self::fail( 'save_failed' );
            }
            // move() persists the state and event within the same transaction.
            // Its hook is delayed until COMMIT, so observers never see a rolled-back transition.
            if ( ! self::move( $id, $to, $stage, $reason, $actor, false, true ) ) {
                return self::fail( 'bad_transition' );
            }
            // Enqueue inside the same transaction as calendar/state/event writes.
            $company = TZSEM_Scoped_Store::company_id();
            if ( ! TZSEM_Pipeline_Notification_Outbox::stage( $company, (int) $id, $from, $to, $stage, $status, (string) $reason ) ) {
                return self::fail( 'notification_stage_failed' );
            }
            if ( $approving && ! TZSEM_Booking_Outcome_Tasks::stage_approval( (int) $company, (int) $id ) ) {
                return self::fail( 'confirmation_stage_failed' );
            }
            $commit_attempted = true;
            if ( false === $wpdb->query( 'COMMIT' ) || ! empty($wpdb->last_error) ) { return self::fail( 'commit_outcome_unknown' ); }
            $committed = true;
        } catch ( Throwable $error ) {
            return self::fail( $commit_attempted ? 'commit_outcome_unknown' : 'transaction_failed' );
        } finally {
            if ( ! $committed && ! TZSEM_Transaction_Storage::rollback_acknowledged_or_close( $wpdb ) ) {
                $safe_unlock = false;
                return self::fail( 'commit_outcome_unknown' );
            }
        }
        // Do not invoke untracked hooks directly; the queue is recoverable after a crash.
        try { TZSEM_Pipeline_Notification_Outbox::schedule(); } catch ( Throwable $ignored ) { /* Hourly recovery remains. */ }
        if ( $approving ) {
            try { TZSEM_Smart_Task_Outbox::schedule_dispatch(); } catch ( Throwable $ignored ) { /* Committed; hourly recovery can dispatch. */ }
        }
        return array( 'ok' => true, 'state' => $to );
    }

    /** Read the exact calendar payload for lossless compensation, always within company scope. */
    private static function calendar_snapshot( $id ) {
        global $wpdb;
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 || (int) $id < 1 ) { return null; }
        $snapshot = $wpdb->get_row( $wpdb->prepare(
            'SELECT formid, posted_data FROM %i WHERE id = %d AND company_id = %d FOR UPDATE',
            $wpdb->prefix . self::MESSAGES, (int) $id, $company
        ) );
        return is_object( $snapshot ) && empty( $wpdb->last_error ) && is_string( $snapshot->posted_data ) && is_array( TZSEM_Stored_Data::decode_booking( $snapshot->posted_data ) ) ? $snapshot : null;
    }

    /** Writes the calendar status on the booking's only appointment. Status hooks run from the outbox, not here. */
    private static function set_calendar_status( $id, $raw, $status, $cancelreason = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . self::MESSAGES;
        // Company isolation: only this company's booking is read and written.
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 ) { return false; }
        $data  = TZSEM_Stored_Data::decode_booking( (string) $raw );
        if ( ! is_array( $data ) || empty( $data['apps'][0] ) || ! is_array( $data['apps'][0] ) ) { return false; }

        $data['apps'][0]['cancelled']  = $status;
        $data['app_status_1']          = $status;
        if ( '' !== $cancelreason ) {
            $cancelreason = sanitize_text_field( $cancelreason );
            $data['apps'][0]['cancelreason'] = $cancelreason;
            $data['app_cancelreason_1']      = $cancelreason;
        }
        $saved = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET posted_data=%s WHERE id=%d AND company_id=%d AND BINARY posted_data=BINARY %s', $table, serialize( $data ), (int) $id, $company, $raw ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The calendar stores bookings this way.
        if ( 1 !== (int) $saved ) { return false; }
        return true;
    }

    /** Date and start time from the draft's slot ("Y-m-d H:i"), or null. */
    private static function slot_parts( array $draft ) {
        $slot = trim( (string) ( $draft['slot'] ?? '' ) );
        if ( 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})$/', $slot, $m ) ) { return null; }
        if ( ! TZSEM_Pipeline_Rules::valid_date( $m[1] ) || ! TZSEM_Pipeline_Rules::valid_time( $m[2] ) ) { return null; }
        return array( 'date' => $m[1], 'start' => $m[2] );
    }

    private static function customer_fields( array $draft ) {
        $urgency = sanitize_key( (string) ( $draft['urgency'] ?? '' ) );
        return array(
            'customer_name'   => sanitize_text_field( (string) ( $draft['name'] ?? '' ) ),
            'customer_email'  => sanitize_email( (string) ( $draft['email'] ?? '' ) ),
            'customer_phone'  => sanitize_text_field( (string) ( $draft['phone'] ?? '' ) ),
            'service_address' => sanitize_textarea_field( (string) ( $draft['address'] ?? '' ) ),
            'postcode'        => sanitize_text_field( (string) ( $draft['postcode'] ?? '' ) ),
            'service_type'    => sanitize_text_field( (string) ( $draft['service_type'] ?? '' ) ),
            'description'     => sanitize_textarea_field( (string) ( $draft['description'] ?? '' ) ),
            'urgency'         => '' !== $urgency ? $urgency : 'routine',
        );
    }

    /** The site-time datetime "N seconds ago", in the same format as the stored datetimes. */
    private static function ago( $seconds ) {
        return date( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - (int) $seconds ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- Naive site-time arithmetic, matched to the stored datetimes.
    }

    private static function fail( $code ) {
        return array( 'ok' => false, 'error' => (string) $code );
    }
}
