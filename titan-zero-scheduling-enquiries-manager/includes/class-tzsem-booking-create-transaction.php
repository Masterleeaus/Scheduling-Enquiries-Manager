<?php
/**
 * Atomic creation of a Scheduling & Enquiries Manager booking and its final stored payload.
 * No post-save actions are invoked by this component.
 * GPL-2.0-only.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-recurring-series.php';
require_once __DIR__ . '/class-tzsem-connected-booking.php';

final class TZSEM_Booking_Create_Transaction {
    /** Only a real, wholly approved appointment booking is a confirmed outcome. */
    private static function confirmation_eligible( array $params, $intake_mode ) {
        if ( TZSEM_Intake_Mode::MODE_INSTANT !== $intake_mode ||
             empty( $params['apps'] ) || ! is_array( $params['apps'] ) ) { return false; }
        foreach ( $params['apps'] as $appointment ) {
            if ( ! is_array( $appointment ) || ! array_key_exists( 'cancelled', $appointment ) ||
                 '' !== $appointment['cancelled'] ) { return false; }
        }
        return true;
    }

    /** The receipt writer uses the global WP connection; a mismatched connection is never atomic. */
    private static function confirmation_table( $db ) {
        global $wpdb;
        if ( $db !== $wpdb || ! class_exists( 'TZSEM_Smart_Task_Outbox' ) ||
             ! TZSEM_Smart_Task_Outbox::installed() ) { return null; }
        return TZSEM_Smart_Task_Outbox::table();
    }

    private static function stage_confirmation( $company_id, $booking_id ) {
        return TZSEM_Smart_Task_Outbox::enqueue( $company_id, 'booking.confirmed',
            'booking:confirmed:' . $booking_id, 0, 0, '', false );
    }

    /** Never release routing authority while a transaction may still contain an uncommitted booking.
     * An acknowledged rollback closes the transaction, but does not prove a previous unknown COMMIT failed.
     * If rollback cannot be acknowledged, close the actual WP connection (server rolls back anything open)
     * or leave the advisory locks held until that connection ends. No explicit unlock on uncertain cleanup.
     */
    private static function finish_authority( $db, array $locks, $committed ) {
        if ( ! $committed ) {
            try { $rolled_back = false !== $db->query( 'ROLLBACK' ) && empty( $db->last_error ); }
            catch ( Throwable $ignored ) { $rolled_back = false; }
            if ( ! $rolled_back ) {
                try { if ( $db instanceof wpdb ) { $db->close(); } } catch ( Throwable $ignored ) { /* Keep locks until connection termination. */ }
                return false;
            }
        }
        TZSEM_Connected_Booking::unlock_forms( $db, $locks );
        return true;
    }

    /**
     * Result is success, failed or unknown. An unknown COMMIT acknowledgement
     * is not proof of a rollback and MUST NOT invite an automatic retry.
     */
    public static function create( $db, $company_id, array $initial_row, array $params, $intake_mode, $waitlist_claim = null ) {
        if ( ! is_object( $db ) || ! method_exists( $db, 'query' ) || ! method_exists( $db, 'insert' ) ||
             ! isset( $db->prefix ) || ! is_string( $db->prefix ) ||
             ! is_int( $company_id ) || $company_id < 1 ||
             ! class_exists( 'TZSEM_Tables' ) || ! class_exists( 'TZSEM_Final_Booking_Write' ) ||
             ! class_exists( 'TZSEM_Transaction_Storage' ) ) {
            return array( 'status' => 'failed', 'id' => 0 );
        }
        if ( ! TZSEM_Connected_Booking::local_write_allowed( $initial_row['formid'] ?? null ) ) {
            return array( 'status' => 'failed', 'id' => 0 );
        }
        $table = $db->prefix . TZSEM_Tables::BOOKINGS;
        $receipt_table = self::confirmation_eligible( $params, $intake_mode ) ? self::confirmation_table( $db ) : null;
        // The narrow, trusted waitlist acceptance callback must share this exact booking/receipt transaction.
        if ( null !== $waitlist_claim && ( null === $receipt_table || ! is_array($waitlist_claim) ||
             ! is_callable($waitlist_claim['check'] ?? null) || ! is_callable($waitlist_claim['stage'] ?? null) ) ) {
            return array( 'status' => 'failed', 'id' => 0 );
        }
        $transaction_tables = null === $receipt_table ? array( $table ) : array( $table, $receipt_table );
        if ( ! TZSEM_Transaction_Storage::require_innodb( $transaction_tables, $db ) ) {
            return array( 'status' => 'failed', 'id' => 0 );
        }
        $authority_locks = TZSEM_Connected_Booking::lock_local_forms( $db, array( $initial_row['formid'] ) );
        if ( false === $authority_locks ) { return array( 'status' => 'failed', 'id' => 0 ); }
        $started = false;
        $commit_attempted = false;
        $commit_confirmed = false;
        $id = 0;
        try {
            $started = false !== $db->query( 'START TRANSACTION' ) && empty( $db->last_error );
            if ( ! $started ) { return array( 'status' => 'failed', 'id' => 0 ); }
            // A local blocked-time writer also takes routing authority; recheck after obtaining it.
            if ( null !== $waitlist_claim && true !== call_user_func($waitlist_claim['check']) ) { return array('status'=>'failed','id'=>0); }
            $initial_row['company_id'] = $company_id;
            if ( false === $db->insert( $table, $initial_row ) || empty( $db->insert_id ) || ! empty( $db->last_error ) ) {
                return array( 'status' => 'failed', 'id' => 0 );
            }
            $id = (int) $db->insert_id;
            if ( $id < 1 ) { return array( 'status' => 'failed', 'id' => 0 ); }
            $params['itemnumber'] = $id;
            if ( TZSEM_Intake_Mode::MODE_REQUEST === $intake_mode ) {
                $params = TZSEM_Intake_Mode::request_payload( $params );
            }
            if ( ! TZSEM_Final_Booking_Write::persist( $db, $id, $company_id, serialize( $params ) ) ) {
                return array( 'status' => 'failed', 'id' => 0 );
            }
            if ( null !== $receipt_table && ! self::stage_confirmation( $company_id, $id ) ) {
                return array( 'status' => 'failed', 'id' => 0 );
            }
            if ( null !== $waitlist_claim && true !== call_user_func( $waitlist_claim['stage'], $id ) ) {
                return array( 'status' => 'failed', 'id' => 0 );
            }
            // The acknowledgement can be lost even if the database committed.
            $commit_attempted = true;
            $committed = $db->query( 'COMMIT' );
            if ( false === $committed || ! empty( $db->last_error ) ) {
                return array( 'status' => 'unknown', 'id' => $id );
            }
            $commit_confirmed = true;
            if ( null !== $receipt_table ) {
                try { TZSEM_Smart_Task_Outbox::schedule_dispatch(); } catch ( Throwable $ignored ) { /* Committed; cron can recover. */ }
            }
            return array( 'status' => 'success', 'id' => $id, 'params' => $params );
        } catch ( Throwable $exception ) {
            return array( 'status' => $commit_attempted ? 'unknown' : 'failed', 'id' => $commit_attempted ? $id : 0 );
        } finally {
            if ( ! self::finish_authority( $db, $authority_locks, $commit_confirmed ) ) { return array( 'status' => 'unknown', 'id' => $id, 'authority_unresolved' => true ); }
        }
    }

    /**
     * Writes every occurrence of one recurring series in a single transaction (issue #363, T3). All or nothing: a
     * refused occurrence, a failed write or a failed read-back rolls every occurrence back.
     *
     * @param array         $jobs        One entry per occurrence: array( 'initial_row' => array, 'params' => array ).
     *                                   1 to TZSEM_Recurring_Series::MAX_OCCURRENCES entries.
     * @param callable|null $is_free     Optional. Called with each job inside the transaction before its insert.
     *                                   Returning false refuses the whole series (for example, a clash with a booking).
     * @return array status (success, failed or unknown), ids (int[]), params (one payload per id, on success).
     *               An unknown COMMIT acknowledgement is not proof of a rollback and MUST NOT invite a retry.
     */
    public static function create_series( $db, $company_id, array $jobs, $intake_mode, $is_free = null ) {
        $refused = array( 'status' => 'failed', 'ids' => array() );
        if ( ! is_object( $db ) || ! method_exists( $db, 'query' ) || ! method_exists( $db, 'insert' ) ||
             ! isset( $db->prefix ) || ! is_string( $db->prefix ) ||
             ! is_int( $company_id ) || $company_id < 1 ||
             empty( $jobs ) || count( $jobs ) > TZSEM_Recurring_Series::MAX_OCCURRENCES || array_values( $jobs ) !== $jobs ||
             ( null !== $is_free && ! is_callable( $is_free ) ) ||
             ! class_exists( 'TZSEM_Tables' ) || ! class_exists( 'TZSEM_Final_Booking_Write' ) ||
             ! class_exists( 'TZSEM_Transaction_Storage' ) || ! class_exists( 'TZSEM_Recurring_Series' ) ) {
            return $refused;
        }
        // Reject the entire mixed series before a transaction, callback or write.
        foreach ( $jobs as $job ) {
            if ( ! is_array( $job ) || ! isset( $job['initial_row'] ) || ! is_array( $job['initial_row'] ) ||
                 ! TZSEM_Connected_Booking::local_write_allowed( $job['initial_row']['formid'] ?? null ) ) { return $refused; }
        }
        $table = $db->prefix . TZSEM_Tables::BOOKINGS;
        $receipt_table = null;
        foreach ( $jobs as $job ) {
            if ( is_array( $job['params'] ?? null ) && self::confirmation_eligible( $job['params'], $intake_mode ) ) {
                $receipt_table = self::confirmation_table( $db );
                break;
            }
        }
        $transaction_tables = null === $receipt_table ? array( $table ) : array( $table, $receipt_table );
        if ( ! TZSEM_Transaction_Storage::require_innodb( $transaction_tables, $db ) ) {
            return $refused;
        }
        $authority_locks = TZSEM_Connected_Booking::lock_local_forms( $db, array_map( function( $job ) { return $job['initial_row']['formid']; }, $jobs ) );
        if ( false === $authority_locks ) { return $refused; }
        $started          = false;
        $commit_attempted = false;
        $commit_confirmed = false;
        $ids              = array();
        $payloads         = array();
        try {
            $started = false !== $db->query( 'START TRANSACTION' ) && empty( $db->last_error );
            if ( ! $started ) { return $refused; }
            foreach ( $jobs as $job ) {
                if ( ! is_array( $job ) || ! isset( $job['initial_row'], $job['params'] ) || ! is_array( $job['initial_row'] ) || ! is_array( $job['params'] ) ) {
                    return $refused;
                }
                if ( null !== $is_free && true !== call_user_func( $is_free, $job ) ) { return $refused; }
                $row               = $job['initial_row'];
                $row['company_id'] = $company_id;
                if ( false === $db->insert( $table, $row ) || empty( $db->insert_id ) || ! empty( $db->last_error ) ) {
                    return $refused;
                }
                $id = (int) $db->insert_id;
                if ( $id < 1 ) { return $refused; }
                $params                 = $job['params'];
                $params['itemnumber']   = $id;
                if ( TZSEM_Intake_Mode::MODE_REQUEST === $intake_mode ) {
                    $params = TZSEM_Intake_Mode::request_payload( $params );
                }
                if ( ! TZSEM_Final_Booking_Write::persist( $db, $id, $company_id, serialize( $params ) ) ) {
                    return $refused;
                }
                if ( null !== $receipt_table && self::confirmation_eligible( $params, $intake_mode ) &&
                     ! self::stage_confirmation( $company_id, $id ) ) { return $refused; }
                $ids[]      = $id;
                $payloads[] = $params;
            }
            $commit_attempted = true;
            $committed        = $db->query( 'COMMIT' );
            if ( false === $committed || ! empty( $db->last_error ) ) {
                return array( 'status' => 'unknown', 'ids' => $ids );
            }
            $commit_confirmed = true;
            if ( null !== $receipt_table ) {
                try { TZSEM_Smart_Task_Outbox::schedule_dispatch(); } catch ( Throwable $ignored ) { /* Committed; cron can recover. */ }
            }
            return array( 'status' => 'success', 'ids' => $ids, 'params' => $payloads );
        } catch ( Throwable $exception ) {
            return array( 'status' => $commit_attempted ? 'unknown' : 'failed', 'ids' => $commit_attempted ? $ids : array() );
        } finally {
            if ( ! self::finish_authority( $db, $authority_locks, $commit_confirmed ) ) { return array( 'status' => 'unknown', 'ids' => $ids ); }
        }
    }
}
