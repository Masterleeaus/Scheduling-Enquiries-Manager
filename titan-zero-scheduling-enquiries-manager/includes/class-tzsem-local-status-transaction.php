<?php
/** Serialized, canonical local status mutation for the admin list and Invoicing integration. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-capacity-lock.php';
require_once __DIR__ . '/class-tzsem-connected-booking.php';
require_once __DIR__ . '/class-tzsem-transaction-storage.php';
require_once __DIR__ . '/class-tzsem-smart-task-outbox.php';
require_once __DIR__ . '/class-tzsem-booking-outcome-tasks.php';

final class TZSEM_Local_Status_Transaction {
    private static function failure( $code ) { return array( 'ok'=>false, 'error'=>$code ); }
    private static function approved( $status ) { return '' === $status || 'Approved' === $status; }
    private static function released( $status ) { return in_array( $status, array( 'Cancelled', 'Cancelled by customer', 'Rejected' ), true ); }

    /** Called only after caller-specific authorization and allowed-status checks. Audit callback is in the transaction. */
    public static function mutate( $db, $engine, $id, $company, $status, $index = -1, $reason = null, $audit = null, $expected_pending_revision = null ) {
        global $wpdb;
        if ( $db !== $wpdb || ! is_int( $id ) || $id < 1 || ! is_int( $company ) || $company < 1 ||
             ! is_string( $status ) || ! is_int( $index ) || $index < -1 || ( null !== $audit && ! is_callable( $audit ) ) ) { return self::failure( 'db' ); }
        // Only the automatic Pending cancellation worker may supply a source revision.
        // No revision is accepted for approval, partial changes, or another mutation.
        if ( null !== $expected_pending_revision && ( ! is_string( $expected_pending_revision ) ||
             1 !== preg_match( '/^[a-f0-9]{64}$/D', $expected_pending_revision ) ||
             'Cancelled' !== $status || -1 !== $index || null !== $audit || null !== $reason ) ) {
            return self::failure( 'stale' );
        }
        $table = $db->prefix . TZSEM_Tables::BOOKINGS;
        $form = $db->get_var( $db->prepare( 'SELECT formid FROM %i WHERE id=%d AND company_id=%d', $table, $id, $company ) );
        if ( ! empty( $db->last_error ) ) { return self::failure( 'db' ); }
        if ( ! $form ) { return self::failure( 'not_found' ); }
        $form = (int) $form;
        if ( $company !== (int) TZSEM_Scoped_Store::company_for_form( $form ) ) { return self::failure( 'not_found' ); }
        $capacity = TZSEM_Capacity_Lock::acquire( $db, $form );
        if ( false === $capacity ) { return self::failure( 'busy' ); }
        $authority = TZSEM_Connected_Booking::lock_local_forms( $db, array( $form ) );
        if ( false === $authority ) { TZSEM_Capacity_Lock::release( $db, $capacity ); return self::failure( 'authority' ); }
        $start_attempted = false; $commit_attempted = false; $commit_confirmed = false; $receipt = false; $cancel_receipt = false;
        try {
            $tables = array( $table );
            if ( is_callable( $audit ) ) { $tables[] = TZSEM_Local_Audit::table_name(); }
            if ( ! TZSEM_Transaction_Storage::require_innodb( $tables, $db ) ) { return self::failure( 'storage' ); }
            $start_attempted = true;
            $started = false !== $db->query( 'START TRANSACTION' ) && empty( $db->last_error );
            if ( ! $started ) { return self::failure( 'db' ); }
            $row = $db->get_row( $db->prepare( 'SELECT formid,time,notifyto,posted_data FROM %i WHERE id=%d AND company_id=%d FOR UPDATE', $table, $id, $company ) );
            if ( ! empty( $db->last_error ) ) { return self::failure( 'db' ); }
            if ( ! is_object( $row ) || (int) $row->formid !== $form ) { return self::failure( 'not_found' ); }
            // The worker's initial scan cannot authorize a stale booking. Recheck
            // current per-company enable and exact persisted bytes under both mutexes
            // and the row lock; a concurrent approval or edit wins.
            if ( null !== $expected_pending_revision ) {
                if ( ! is_string( $row->posted_data ) ||
                     ! hash_equals( $expected_pending_revision, hash( 'sha256', $row->posted_data ) ) ||
                     ! class_exists( 'TZSEM_Local_Automation_Settings' ) ||
                     ! TZSEM_Local_Automation_Settings::enabled( 'autocancel', $company ) ) { return self::failure( 'stale' ); }
                // A timer or creation-time change while the worker waited is also
                // stale authority. Use the current scoped setting, current locked
                // row timestamp, and the existing timezone/DST-aware age policy.
                $hours = TZSEM_Local_Automation_Settings::hours( 'autocancel', $company, $form );
                if ( ! is_int( $hours ) || $hours <= 0 || ! is_string( $row->time ) ||
                     ! TZSEM_Addon_Support::is_older_than( $row->time, $hours, wp_timezone(), time() ) ) {
                    return self::failure( 'stale' );
                }

            }

            $old = TZSEM_Stored_Data::decode_booking( $row->posted_data );
            if ( ! is_array( $old ) || empty( $old['apps'] ) || ! is_array( $old['apps'] ) ||
                 array_keys( $old['apps'] ) !== range( 0, count( $old['apps'] )-1 ) || $index >= count( $old['apps'] ) ) { return self::failure( 'no_apps' ); }
            if ( null !== $expected_pending_revision ) {
                foreach ( $old['apps'] as $app ) {
                    if ( ! is_array( $app ) || 'Pending' !== ( $app['cancelled'] ?? null ) ) { return self::failure( 'stale' ); }
                }
            }
            $next = $old; $changed = false; $status_changed = false; $approving = array(); $occupied = array(); $all_approved = true; $cancelled_active = false;
            foreach ( $old['apps'] as $k=>$app ) {
                if ( ! is_array( $app ) || ! is_string( $app['cancelled'] ?? null ) ) { return self::failure( 'no_apps' ); }
                $before = $app['cancelled'];
                $after = ( -1 === $index || $index === $k ) ? $status : $before;
                if ( $before !== $after || ( ( -1 === $index || $index === $k ) && is_string( $reason ) && '' !== $reason ) ) {
                    // A cancelled/rejected slot was released. Never silently recreate it by a status edit,
                    // including an automatic paid-invoice update; staff must make a new checked booking.
                    if ( self::released( $before ) && ! self::released( $after ) ) { return self::failure( 'released' ); }
                    if ( self::approved( $after ) && ! self::approved( $before ) ) {
                        if ( 'Pending' !== $before || array_key_exists( 'lock', $old ) ) { return self::failure( 'unsupported' ); }
                        $approving[] = $app;
                    }
                    // Count the booking only when its final occupied appointment is
                    // genuinely cancelled. A partial release, rejection, reason edit
                    // or a relabel of an already released appointment is not a booking cancellation.
                    if ( ! self::released( $before ) && in_array( $after, array( 'Cancelled', 'Cancelled by customer' ), true ) ) { $cancelled_active = true; }
                    $status_changed = $status_changed || $before !== $after;
                    $next['apps'][$k]['cancelled'] = $after;
                    $next['app_status_' . ($k+1)] = $after;
                    if ( is_string( $reason ) ) {
                        $next['apps'][$k]['cancelreason'] = $reason;
                        $next['app_cancelreason_' . ($k+1)] = $reason;
                    }
                    $changed = true;
                }
                if ( ! self::approved( $after ) ) { $all_approved = false; }
                if ( ! self::released( $after ) ) { $occupied[] = $next['apps'][$k]; }
            }
            if ( ! $changed ) { return array( 'ok'=>true,'changed'=>false,'status_changed'=>false ); }
            if ( $approving ) {
                // Pipeline records have their own checked state transition. Neither generic caller may bypass it.
                $pipeline = $db->get_var( $db->prepare( 'SELECT booking_id FROM %i WHERE booking_id=%d AND company_id=%d', $db->prefix . TZSEM_Tables::PIPELINE, $id, $company ) );
                if ( ! empty( $db->last_error ) ) { return self::failure( 'db' ); }
                if ( null !== $pipeline ) { return self::failure( 'pipeline' ); }
                if ( ! is_object( $engine ) || ! method_exists( $engine, 'assess_status_approval' ) ) { return self::failure( 'unsupported' ); }
                $old_form = $engine->getId(); $old_id = $engine->option_buffered_id; $old_item = $engine->option_buffered_item;
                try {
                    $engine->setId( $form ); $engine->option_buffered_id = -1; $engine->option_buffered_item = false;
                    if ( ! $engine->assess_status_approval( $approving, $occupied, $id ) ) { return self::failure( 'capacity' ); }
                } finally {
                    $engine->setId( $old_form ); $engine->option_buffered_id = $old_id; $engine->option_buffered_item = $old_item;
                }
                $receipt = $all_approved;
            }
            // Blocked-time rows share the bookings table but are not customer
            // appointments. Keep their existing release behavior without accounting
            // an outcome. Older lock rows use the reserved payload marker.
            $blocked_time = array_key_exists( 'lock', $old ) ||
                ( is_string( $row->notifyto ?? null ) && 0 === strcasecmp( $row->notifyto, TZSEM_SchedulingPlugin::BLOCKED_BY_ADMIN_INDICATOR ) );
            $cancel_receipt = $cancelled_active && ! $occupied && ! $blocked_time;
            if ( ( $receipt || $cancel_receipt ) && ( ! TZSEM_Smart_Task_Outbox::schema_ready() || ! TZSEM_Transaction_Storage::require_innodb( array( TZSEM_Smart_Task_Outbox::table() ), $db ) ) ) { return self::failure( 'storage' ); }
            $saved = $db->query( $db->prepare( 'UPDATE %i SET posted_data=%s WHERE id=%d AND formid=%d AND company_id=%d AND BINARY posted_data=BINARY %s',
                $table, serialize( $next ), $id, $form, $company, $row->posted_data ) );
            if ( 1 !== $saved || ! empty( $db->last_error ) ) { return self::failure( 'db' ); }
            if ( is_callable( $audit ) && true !== $audit() ) { return self::failure( 'audit' ); }
            if ( $receipt && ! TZSEM_Booking_Outcome_Tasks::stage_approval( $company, $id ) ) { return self::failure( 'receipt' ); }
            if ( $cancel_receipt && ! TZSEM_Booking_Outcome_Tasks::stage_cancellation( $company, $id ) ) { return self::failure( 'receipt' ); }
            $commit_attempted = true;
            if ( false === $db->query( 'COMMIT' ) || ! empty( $db->last_error ) ) { return self::failure( 'commit_unknown' ); }
            $commit_confirmed = true;
        } catch ( Throwable $exception ) {
            return self::failure( $commit_attempted ? 'commit_unknown' : 'db' );
        } finally {
            if ( $start_attempted && ! $commit_confirmed && ! TZSEM_Transaction_Storage::rollback_acknowledged_or_close( $db ) ) { return self::failure( 'commit_unknown' ); }
            TZSEM_Connected_Booking::unlock_forms( $db, $authority );
            TZSEM_Capacity_Lock::release( $db, $capacity );
        }
        if ( $receipt || $cancel_receipt ) { try { TZSEM_Smart_Task_Outbox::schedule_dispatch(); } catch ( Throwable $ignored ) {} }
        return array( 'ok'=>true,'changed'=>true,'status_changed'=>$status_changed );
    }
}
