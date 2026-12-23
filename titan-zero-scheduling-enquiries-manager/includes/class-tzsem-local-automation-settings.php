<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live local authority; do not use a stale cached add-on selection.
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-stored-data.php';
require_once __DIR__ . '/class-tzsem-addon-support.php';

/** A read-only, allowlisted view of local booking automations; no provider or add-on loader. */
final class TZSEM_Local_Automation_Settings {
    const IDS = array( 'reminder' => 'tzsem-Reminder', 'followup' => 'tzsem-FollowUp', 'autocancel' => 'tzsem-AutoCancelStatus' );

    private static function stored( $option ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! is_string( $option ) || '' === $option ) { return array( false, null ); }
        $raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $option ) );
        if ( ! empty( $wpdb->last_error ) ) { return array( false, null ); }
        if ( null === $raw ) { return array( true, null ); }
        $value = TZSEM_Stored_Data::decode( $raw );
        return is_array( $value ) ? array( true, $value ) : array( false, null );
    }

    /** Null means the saved selection could not be verified; never authorize a worker on null. */
    public static function state( $key, $company ) {
        if ( ! is_string( $key ) || ! isset( self::IDS[ $key ] ) || ! is_int( $company ) || $company < 1 || ! class_exists( 'TZSEM_Scoped_Store' ) ) { return null; }
        list( $ok, $active ) = self::stored( TZSEM_Scoped_Store::option_name( 'tz_sem_addons_active_list', $company ) );
        if ( ! $ok ) { return null; }
        // The ordinary boot migration already copies the legacy owner's selection. Never
        // fall back to a site-global list in a worker, which could re-enable a removed selection.
        if ( null === $active ) { return false; }
        foreach ( $active as $id ) { if ( ! is_string( $id ) ) { return null; } }
        return in_array( self::IDS[ $key ], $active, true );
    }

    public static function enabled( $key, $company ) {
        return true === self::state( $key, $company );
    }

    /** Read only the existing saved hours, using the same verified-owner legacy fallback as timed notice settings. */
    public static function hours( $key, $company, $form = 0 ) {
        if ( ! isset( self::IDS[ $key ] ) || ! is_int( $company ) || $company < 1 || ! is_int( $form ) || $form < 0 ) { return null; }
        if ( $form > 0 && TZSEM_Scoped_Store::company_for_form( $form ) !== $company ) { return null; }
        $legacy = TZSEM_Addon_Support::OPTION_PREFIX . $key . '_global';
        list( $ok, $global ) = self::stored( TZSEM_Scoped_Store::option_name( $legacy, $company ) );
        if ( ! $ok ) { return null; }
        if ( null === $global && $company === (int) TZSEM_Scoped_Store::legacy_owner() ) {
            list( $ok, $global ) = self::stored( $legacy );
            if ( ! $ok ) { return null; }
        }
        $hours = is_array( $global ) ? ( $global['hours'] ?? 0 ) : 0;
        if ( $form > 0 ) {
            $legacy = TZSEM_Addon_Support::OPTION_PREFIX . $key . '_form_' . $form;
            list( $ok, $local ) = self::stored( TZSEM_Scoped_Store::option_name( $legacy, $company ) );
            if ( ! $ok ) { return null; }
            if ( null === $local ) {
                list( $ok, $local ) = self::stored( $legacy );
                if ( ! $ok ) { return null; }
            }
            if ( is_array( $local ) && array_key_exists( 'hours', $local ) ) { $hours = $local['hours']; }
        }
        if ( ! is_int( $hours ) && ( ! is_string( $hours ) || ! preg_match( '/^[0-9]+$/D', $hours ) ) ) { return null; }
        $value = filter_var( $hours, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
        return false === $value ? null : $value;
    }
}
