<?php
/** Durable bounded original-request recovery; browser holds only a random bearer token. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class TZSEM_Connected_Booking_Recovery {
    const PREFIX = 'tzsem_booking_recovery_';
    const TTL = 1800;
    private static function key( $token ) {
        return is_string( $token ) && preg_match( '/^[a-f0-9]{64}$/D', $token ) ? self::PREFIX . hash( 'sha256', $token ) : false;
    }
    private static function encryption_key() { return hash( 'sha256', wp_salt( 'auth' ) . '|tzsem-booking-recovery-v1', true ); }
    private static function decode( $encoded, $key ) {
        if ( ! is_string( $encoded ) || ! function_exists( 'openssl_decrypt' ) ) { return false; }
        $raw = base64_decode( $encoded, true );
        if ( false === $raw || strlen( $raw ) < 29 || strlen( $raw ) > 12000 ) { return false; }
        $plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::encryption_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), $key );
        $record = is_string( $plain ) ? json_decode( $plain, true ) : null;
        return is_array( $record ) && is_int( $record['expires'] ?? null ) && $record['expires'] > time() ? $record : false;
    }
    private static function map_hash( $mapping ) { return hash( 'sha256', wp_json_encode( $mapping ) ); }
    /** Fresh read distinguishes a missing row from DB failure. Never trust cached absence for token ownership. */
    private static function fresh( $key ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) { return false; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable capability identity must bypass option caches.
        $value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key ) );
        return empty( $wpdb->last_error ) ? $value : false;
    }
    private static function matches( $encoded, $key, $form, $company, $mapping, $body ) {
        $record = self::decode( $encoded, $key );
        return is_array( $record ) && $record['form'] === $form && $record['company'] === $company && $record['mapping'] === self::map_hash( $mapping ) && hash_equals( $record['body'], $body );
    }
    public static function remember( $token, $form, $company, $mapping, $body ) {
        global $wpdb;
        $key = self::key( $token );
        if ( false === $key || ! function_exists( 'openssl_encrypt' ) ) { return false; }
        $old = self::fresh( $key );
        if ( null !== $old ) { return self::matches( $old, $key, $form, $company, $mapping, $body ); }
        $record = array( 'form' => $form, 'company' => $company, 'mapping' => self::map_hash( $mapping ), 'body' => $body, 'expires' => time() + self::TTL );
        $iv = random_bytes( 12 ); $tag = '';
        $cipher = openssl_encrypt( wp_json_encode( $record ), 'aes-256-gcm', self::encryption_key(), OPENSSL_RAW_DATA, $iv, $tag, $key );
        if ( false === $cipher || strlen( $tag ) !== 16 ) { return false; }
        // Schedule BEFORE any record can become visible to another request. On a scheduling race,
        // only an already committed exact record can proceed. Never delete a competing request's row.
        if ( ! wp_schedule_single_event( $record['expires'], 'tzsem_booking_recovery_expire', array( $key ) ) ) {
            return self::matches( self::fresh( $key ), $key, $form, $company, $mapping, $body );
        }
        $encoded = base64_encode( $iv . $tag . $cipher );
        // WordPress add_option() can perform ON DUPLICATE KEY UPDATE. A true insert-once is required.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic first writer, no overwrite, non-autoloaded private ciphertext.
        $result = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)', $wpdb->options, $key, $encoded, 'no' ) );
        if ( false === $result || ! empty( $wpdb->last_error ) ) { return false; }
        wp_cache_delete( $key, 'options' ); wp_cache_delete( 'notoptions', 'options' );
        // Even if INSERT IGNORE skipped a competing insert, only the original authenticated body may proceed.
        return self::matches( self::fresh( $key ), $key, $form, $company, $mapping, $body );
    }
    public static function expire( $key ) {
        if ( is_string( $key ) && preg_match( '/^tzsem_booking_recovery_[a-f0-9]{64}$/D', $key ) ) { delete_option( $key ); }
    }
    /** Query only exact names in this private option family; never inspect unrelated settings. */
    private static function names( $after = '', $limit = 100 ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) || ! method_exists( $wpdb, 'esc_like' ) ) { return array(); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lifecycle cleanup of our own bounded option family.
        $keys = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name LIMIT %d', $wpdb->options, $wpdb->esc_like( self::PREFIX ) . '%', $after, $limit ) );
        return is_array( $keys ) ? $keys : array();
    }
    /** Complement cron: opportunistic bounded sweep on traffic, even if cron missed expiry. */
    public static function maybe_sweep() {
        if ( get_transient( 'tzsem_recovery_sweep_lock' ) ) { return; }
        set_transient( 'tzsem_recovery_sweep_lock', 1, 300 );
        $after = get_option( 'tzsem_recovery_sweep_cursor', '' );
        $keys = self::names( is_string( $after ) ? $after : '' );
        foreach ( $keys as $key ) {
            if ( ! preg_match( '/^tzsem_booking_recovery_[a-f0-9]{64}$/D', $key ) ) { continue; }
            $stored = self::fresh( $key );
            if ( false !== $stored && false === self::decode( $stored, $key ) ) {
                self::expire( $key );
                wp_clear_scheduled_hook( 'tzsem_booking_recovery_expire', array( $key ) );
            }
        }
        update_option( 'tzsem_recovery_sweep_cursor', count( $keys ) < 100 ? '' : end( $keys ), false );
    }
    /** Always remove transient encrypted requests on plugin removal, not durable bookings or mapping. */
    public static function purge_all() {
        $after = '';
        do {
            $keys = self::names( $after );
            foreach ( $keys as $key ) { self::expire( $key ); }
            if ( $keys ) { $after = end( $keys ); }
        } while ( count( $keys ) === 100 );
        wp_unschedule_hook( 'tzsem_booking_recovery_expire' );
        delete_transient( 'tzsem_recovery_sweep_lock' );
        delete_option( 'tzsem_recovery_sweep_cursor' );
    }
    public static function purge_network( $network_wide = false ) {
        if ( ! $network_wide || ! is_multisite() ) { self::purge_all(); return; }
        foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog_id ) {
            switch_to_blog( (int) $blog_id );
            try { self::purge_all(); } finally { restore_current_blog(); }
        }
    }
    public static function register() {
        add_action( 'init', array( __CLASS__, 'maybe_sweep' ) );
        add_action( 'tzsem_booking_recovery_expire', array( __CLASS__, 'expire' ) );
        add_action( 'wp_ajax_nopriv_tzsem_booking_recover', array( __CLASS__, 'ajax' ) );
        add_action( 'wp_ajax_tzsem_booking_recover', array( __CLASS__, 'ajax' ) );
    }
    public static function ajax() {
        nocache_headers();
        $failure = array( 'status' => 'unconfirmed' );
        if ( 'POST' !== tzsem_request_text( 'server', 'REQUEST_METHOD' ) || ! wp_verify_nonce( tzsem_request_text( 'post', 'nonce' ), 'tzsem_booking_recover' ) ) { wp_send_json( $failure, 403 ); }
        $key = self::key( tzsem_request_text( 'post', 'token' ) );
        $form = filter_var( tzsem_request_text( 'post', 'form' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
        if ( false === $key || false === $form ) { wp_send_json( $failure, 400 ); }
        $record = self::decode( self::fresh( $key ), $key );
        $mapping = TZSEM_Connected_Booking::mapping( $form );
        if ( ! is_array( $record ) || $record['form'] !== $form || ! is_array( $mapping ) || $record['mapping'] !== self::map_hash( $mapping ) ||
            $record['company'] !== TZSEM_Scoped_Store::company_for_form( $form ) || $record['company'] !== ( $mapping['local_company_id'] ?? null ) ) { wp_send_json( $failure, 403 ); }
        $result = TZSEM_Connected_Booking::recover( $record, $mapping );
        wp_send_json( $result, 'unconfirmed' === $result['status'] ? 503 : 200 );
    }
}
