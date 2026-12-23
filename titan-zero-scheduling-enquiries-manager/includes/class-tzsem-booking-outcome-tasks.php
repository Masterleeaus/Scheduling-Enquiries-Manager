<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Local transactional outcome authority; all parameters are bound.
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Booking outcomes emitted only by the actual local mutation and accepted mail paths. */
final class TZSEM_Booking_Outcome_Tasks {
    public static function approval_transition( array $before, array $after ) {
        if ( ! $before || array_keys( $before ) !== array_keys( $after ) ) { return false; }
        $pending = false;
        foreach ( $before as $index => $appointment ) {
            $previous = is_array( $appointment ) ? ( $appointment['cancelled'] ?? null ) : null;
            $current = is_array( $after[$index] ) ? ( $after[$index]['cancelled'] ?? null ) : null;
            if ( ! in_array( $previous, array( '', 'Pending' ), true ) || '' !== $current ) { return false; }
            $pending = $pending || 'Pending' === $previous;
        }
        return $pending;
    }

    /** The existing creation identity is shared by the later admin confirmation. */
    public static function stage_approval( $company, $booking ) {
        return self::stage_booking_outcome( $company, $booking, 'booking.confirmed', 'booking:confirmed:' . $booking );
    }

    /** Full local booking cancellation only; caller owns the locked committed transition. */
    public static function stage_cancellation( $company, $booking ) {
        return self::stage_booking_outcome( $company, $booking, 'booking.cancelled', 'booking:cancelled:' . $booking . ':local-status' );
    }

    private static function stage_booking_outcome( $company, $booking, $type, $key ) {
        // Called inside the canonical status/Pipeline transaction, after its
        // company/form capacity and row locks. Lock the receipt in that same transaction.
        global $wpdb;
        if ( ! is_int( $company ) || $company < 1 || ! is_int( $booking ) || $booking < 1 ||
             ! TZSEM_Smart_Task_Outbox::schema_ready() ) { return false; }
        $identity = hash( 'sha256', $company . ':' . $type . ':' . $key );
        $prior = $wpdb->get_row( $wpdb->prepare(
            'SELECT company_id,identity_hash,task_type,task_key,manual_seconds,human_seconds FROM %i WHERE company_id=%d AND identity_hash=%s FOR UPDATE',
            TZSEM_Smart_Task_Outbox::table(), $company, $identity
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) { return false; }
        if ( is_array( $prior ) ) {
            return (int) $prior['company_id'] === $company && hash_equals( $identity, (string) $prior['identity_hash'] ) &&
                $type === $prior['task_type'] && $key === $prior['task_key'] &&
                0 === (int) $prior['manual_seconds'] && 0 === (int) $prior['human_seconds'];
        }
        return TZSEM_Smart_Task_Outbox::enqueue( $company, $type, $key, 0, 0, '', false );
    }

    /** An accepted booking reminder is one completed outcome per actual appointment window. */
    public static function accepted_reminder( $company, $booking, $form, $index, $start, $end ) {
        $window = hash( 'sha256', $form . ':' . $index . ':' . $start . ':' . $end );
        return self::record_once( $company, 'booking.reminder_delivered', 'booking:reminder:' . $booking . ':' . $window, true );
    }

    /**
     * A later replay is the same outcome, not a new completion timestamp. Keep the
     * original immutable row. The general outbox enqueue contract remains strict.
     */
    private static function record_once( $company, $type, $key, $schedule ) {
        global $wpdb;
        if ( ! class_exists( 'TZSEM_Smart_Task_Outbox' ) || ! TZSEM_Smart_Task_Outbox::installed() ) { return false; }
        $identity = hash( 'sha256', $company . ':' . $type . ':' . $key );
        $lookup = static function() use ( $wpdb, $company, $type, $key, $identity ) {
            $row = $wpdb->get_row( $wpdb->prepare(
                'SELECT company_id, identity_hash, task_type, task_key, manual_seconds, human_seconds FROM %i WHERE company_id=%d AND identity_hash=%s LIMIT 1',
                TZSEM_Smart_Task_Outbox::table(), $company, $identity
            ), ARRAY_A );
            return is_array( $row ) && (int) $row['company_id'] === $company &&
                hash_equals( $identity, (string) $row['identity_hash'] ) && $type === $row['task_type'] &&
                $key === $row['task_key'] && 0 === (int) $row['manual_seconds'] && 0 === (int) $row['human_seconds'];
        };
        if ( $lookup() ) {
            if ( $schedule ) { TZSEM_Smart_Task_Outbox::schedule_dispatch(); }
            return true;
        }
        if ( TZSEM_Smart_Task_Outbox::enqueue( $company, $type, $key, 0, 0, '', $schedule ) ) { return true; }
        // A concurrent insertion may already have retained the original receipt.
        if ( ! $lookup() ) { return false; }
        if ( $schedule ) { TZSEM_Smart_Task_Outbox::schedule_dispatch(); }
        return true;
    }
}
