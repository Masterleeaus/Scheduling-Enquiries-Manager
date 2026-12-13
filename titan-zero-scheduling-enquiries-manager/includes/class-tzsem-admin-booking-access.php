<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
/** Record-level authorization for the existing administrator booking actions. GPL-2.0-only. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-access-list.php';
require_once __DIR__ . '/class-tzsem-scoped-store.php';

final class TZSEM_Admin_Booking_Access {
    /**
     * Validate every target before the dispatcher starts a bulk operation.
     * The existing nonce checks remain mandatory and are not replaced here.
     * Reading a calendar screen does not authorize arbitrary booking IDs.
     */
    public static function authorize_request( $request, $selected_calendar ) {
        if ( ! is_array( $request ) ) { return false; }
        $action = '';
        foreach ( array( 'statusmark', 'resend', 'delmark', 'del', 'lu', 'ld', 'ud' ) as $tzsem_key ) {
            if ( ! isset( $request[ $tzsem_key ] ) || '' === $request[ $tzsem_key ] ) { continue; }
            if ( 'del' === $tzsem_key && 'all' !== $request[ $tzsem_key ] ) { continue; }
            $action = $tzsem_key;
            break;
        }
        if ( '' === $action ) { return true; } // Plain list rendering does not need record lookups.
        if ( ! is_scalar( $request[ $action ] ) || ! function_exists( 'get_current_user_id' ) ||
            ! function_exists( 'current_user_can' ) ) { return false; }
        $user_id = self::positive_id( get_current_user_id() );
        $calendar = ( 0 === $selected_calendar || '0' === $selected_calendar ) ? 0 : self::positive_id( $selected_calendar );
        // Do not let a malformed `cal` become zero through the screen's legacy
        // intval coercion: zero is the explicit, administrator-only ALL scope.
        if ( array_key_exists( 'cal', $request ) ) {
            $raw_calendar = $request['cal'];
            $is_all = 0 === $raw_calendar || '0' === $raw_calendar;
            $requested_calendar = $is_all ? 0 : self::positive_id( $raw_calendar );
            if ( ( ! $is_all && ! $requested_calendar ) || $requested_calendar !== $calendar ) { return false; }
        }
        $administrator = current_user_can( 'tz_sem_access' );
        $company = ( class_exists( 'TZSEM_Scoped_Store' ) ) ? TZSEM_Scoped_Store::company_id() : 0;
        if ( $company < 1 ) { return false; }
        if ( $calendar > 0 && TZSEM_Scoped_Store::company_for_form( $calendar ) !== $company ) { return false; }
        if ( ! $user_id || ( 0 === $calendar && ! $administrator ) ) { return false; }

        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_row' ) ||
            ! isset( $wpdb->prefix ) || ! is_string( $wpdb->prefix ) ||
            1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $wpdb->prefix ) ) { return false; }
        $forms = $wpdb->prefix . TZSEM_Tables::FORMS;
        if ( 'del' === $action ) {
            if ( 0 === $calendar ) { return $administrator; }
            $row = $wpdb->get_row( $wpdb->prepare("SELECT id, tz_sem_user_access FROM %i WHERE id=%d AND company_id=%d", $forms, $calendar, $company) );
            return empty( $wpdb->last_error ) && is_object( $row ) && isset( $row->id ) &&
                self::positive_id( $row->id ) === $calendar && self::calendar_permission( $row, $user_id, $administrator );
        }

        $ids = array();
        if ( in_array( $action, array( 'statusmark', 'delmark' ), true ) ) {
            for ( $tzsem_i = 0; $tzsem_i <= 50; $tzsem_i++ ) {
                if ( isset( $request[ 'c' . $tzsem_i ] ) && '' !== $request[ 'c' . $tzsem_i ] ) {
                    $ids[] = $request[ 'c' . $tzsem_i ];
                }
            }
        } else { $ids[] = $request[ $action ]; }

        $messages = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
        foreach ( $ids as $raw_id ) {
            $id = self::positive_id( $raw_id );
            if ( ! $id ) { return false; }
            $row = $wpdb->get_row( $wpdb->prepare("SELECT b.id, b.formid, f.tz_sem_user_access FROM %i b INNER JOIN %i f ON f.id=b.formid AND f.company_id=%d WHERE b.id=%d AND b.company_id=%d", $messages, $forms, $company, $id, $company) );
            if ( ! empty( $wpdb->last_error ) || ! is_object( $row ) || ! isset( $row->id, $row->formid ) ||
                self::positive_id( $row->id ) !== $id || ! self::positive_id( $row->formid ) ||
                ( $calendar > 0 && self::positive_id( $row->formid ) !== $calendar ) ||
                ! self::calendar_permission( $row, $user_id, $administrator ) ) { return false; }
        }
        return true;
    }

    /**
     * A record is open only to the page capability. A delegated list (tz_sem_user_access) on the record's calendar
     * does not open it on its own (issue #189). The caller has already matched the record to the requested calendar.
     */
    private static function calendar_permission( $row, $user_id, $administrator ) {
        return (bool) $administrator;
    }

    /** Reject PHP's permissive coercion of partial strings, booleans and arrays. */
    private static function positive_id( $tzsem_value ) {
        if ( is_int( $tzsem_value ) ) { return $tzsem_value > 0 ? $tzsem_value : 0; }
        if ( ! is_string( $tzsem_value ) || 1 !== preg_match( '/^[0-9]+$/D', $tzsem_value ) ) { return 0; }
        $digits = ltrim( $tzsem_value, '0' );
        $id = filter_var( $digits, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
        return false === $id ? 0 : $id;
    }
}
