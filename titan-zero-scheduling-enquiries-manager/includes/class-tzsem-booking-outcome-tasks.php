<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * Records each finished booking outcome as a Smart Task (issue #580): a booking confirmed, cancelled or moved to a new
 * time, and a reminder email handed to the mail system. Every outcome is read back from the booking's own row before it
 * is recorded, so a hook argument alone never creates a task. The company comes from that row and must own the
 * booking's calendar. Each task key is stable, so a repeated hook or a second listener records nothing new.
 *
 * Recording only adds a row to the plugin's Smart Task table. On Free the dispatcher keeps that row on this site as a
 * local record (TZSEM_Smart_Tasks::report_completed returns local_only); nothing here makes an outside request.
 */
final class TZSEM_Booking_Outcome_Tasks {
    const CANCELLED = array( 'Cancelled', 'Cancelled by customer' );

    public static function register() {
        add_action( 'tzsem_process_data', array( __CLASS__, 'on_booking_saved' ), 45, 1 );
        add_action( 'tzsem_update_status', array( __CLASS__, 'on_status' ), 70, 2 );
        add_action( 'tzsem_booking_time_changed', array( __CLASS__, 'on_time_changed' ), 30, 3 );
    }

    /** A new booking that was saved as approved is a confirmed booking. */
    public static function on_booking_saved( $params ) {
        if ( ! is_array( $params ) || ! isset( $params['itemnumber'] ) ) { return false; }
        $row = self::booking( $params['itemnumber'] );
        if ( null === $row || ! self::has_status( $row['apps'], '' ) ) { return false; }
        return self::record( $row['company_id'], 'booking.confirmed', 'booking:confirmed:' . $row['id'] );
    }

    /** A status change to approved or to cancelled, confirmed against the stored booking. */
    public static function on_status( $booking_id, $status ) {
        if ( ! is_string( $status ) ) { return false; }
        if ( '' === $status ) {
            $type = 'booking.confirmed';
            $word = 'confirmed';
        } elseif ( in_array( $status, self::CANCELLED, true ) ) {
            $type = 'booking.cancelled';
            $word = 'cancelled';
        } else {
            return false;
        }
        $row = self::booking( $booking_id );
        if ( null === $row || ! self::has_status( $row['apps'], $status ) ) { return false; }
        return self::record( $row['company_id'], $type, 'booking:' . $word . ':' . $row['id'] );
    }

    /** A committed move to a new time. Each new set of times is one outcome; the same move twice is not. */
    public static function on_time_changed( $booking_id, $form_id, $company_id ) {
        $row = self::booking( $booking_id );
        if ( null === $row || (int) $form_id !== $row['form_id'] || (int) $company_id !== $row['company_id'] ) { return false; }
        $times = array();
        foreach ( $row['apps'] as $app ) {
            $times[] = (string) ( $app['date'] ?? '' ) . '|' . (string) ( $app['slot'] ?? '' );
        }
        if ( array() === $times ) { return false; }
        $revision = substr( hash( 'sha256', implode( ';', $times ) ), 0, 24 );
        return self::record( $row['company_id'], 'booking.rescheduled', 'booking:rescheduled:' . $row['id'] . ':' . $revision );
    }

    /** Called by the reminder add-on after wp_mail accepted a reminder. One per appointment and time. */
    public static function reminder_delivered( $booking_id, $index, $company_id ) {
        $row = self::booking( $booking_id );
        if ( null === $row || (int) $company_id !== $row['company_id'] || ! is_numeric( $index ) ||
             (int) $index < 0 || ! isset( $row['apps'][ (int) $index ] ) || ! is_array( $row['apps'][ (int) $index ] ) ) { return false; }
        $app  = $row['apps'][ (int) $index ];
        $slot = substr( hash( 'sha256', (string) ( $app['date'] ?? '' ) . '|' . (string) ( $app['slot'] ?? '' ) ), 0, 24 );
        return self::record( $row['company_id'], 'booking.reminder_delivered', 'booking:reminder:' . $row['id'] . ':' . (int) $index . ':' . $slot );
    }

    /**
     * The booking's own row, or null. The company is the row's company and must also own the row's calendar, so a
     * booking with no owned calendar records nothing.
     */
    private static function booking( $booking_id ) {
        global $wpdb;
        if ( ! is_numeric( $booking_id ) || (int) $booking_id < 1 || ! is_object( $wpdb ) ||
             ! class_exists( 'TZSEM_Tables' ) || ! class_exists( 'TZSEM_Stored_Data' ) || ! class_exists( 'TZSEM_Scoped_Store' ) ) { return null; }
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT id, formid, company_id, posted_data FROM %i WHERE id=%d',
            $wpdb->prefix . TZSEM_Tables::BOOKINGS,
            (int) $booking_id
        ), ARRAY_A );
        if ( ! is_array( $row ) ) { return null; }
        $company = (int) ( $row['company_id'] ?? 0 );
        $form    = (int) ( $row['formid'] ?? 0 );
        if ( $company < 1 || $form < 1 || TZSEM_Scoped_Store::company_for_form( $form ) !== $company ) { return null; }
        $data = TZSEM_Stored_Data::decode_booking( (string) ( $row['posted_data'] ?? '' ) );
        if ( ! is_array( $data ) || ! isset( $data['apps'] ) || ! is_array( $data['apps'] ) ) { return null; }
        return array( 'id' => (int) $row['id'], 'form_id' => $form, 'company_id' => $company, 'apps' => array_values( $data['apps'] ) );
    }

    private static function has_status( array $apps, $status ) {
        foreach ( $apps as $app ) {
            if ( is_array( $app ) && (string) ( $app['cancelled'] ?? '' ) === $status ) { return true; }
        }
        return false;
    }

    private static function record( $company, $type, $key ) {
        if ( ! class_exists( 'TZSEM_Smart_Task_Outbox' ) ) { return false; }
        return TZSEM_Smart_Task_Outbox::enqueue( $company, $type, $key, 0 );
    }
}
