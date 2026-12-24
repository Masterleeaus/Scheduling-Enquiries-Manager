<?php
/** Short database session lock for hosted pairing state, never over transport. GPL-2.0-only. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class TZSEM_AI_Binding_Guard {
    private static $depth = 0;
    private static $name = '';
    private static $keys = array(
        'tzsem_central_tenant', 'tzsem_central_tenant_secret', 'tzsem_central_pairing_nonces',
        'tzsem_central_tenant_audit', 'tzsem_central_pairing_ended',
        'tzsem_ai_connector', 'tzsem_ai_connector_secret', 'tzsem_ai_pair_site_id',
        'tzsem_ai_services_entitlement', 'tzsem_ai_connector_audit', 'tzsem_central_entitlements_state', 'tzsem_entitlements_signed_site',
        'tzsem_ai_binding_epoch', 'tzsem_ai_last_service_error', 'tzsem_ai_unauthorised_probe', 'tzsem_ai_server_hold',
    );
    public static function acquire() {
        if ( self::$depth > 0 ) { self::$depth++; return true; }
        // Pure-PHP contract harnesses have no shared WP DB or process cache.
        if ( ! defined( 'WPINC' ) ) { self::$depth = 1; return true; }
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) { return false; }
        $name = 'tzsem-bind-' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->options ), 0, 50 );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Session-scoped serialization; never cache.
        $ok = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $name ) );
        if ( '1' !== (string) $ok || ! empty( $wpdb->last_error ) ) { return false; }
        self::$depth = 1;
        self::$name = $name;
        // Discard request-local and persistent stale option caches while all participating writers are serialized.
        foreach ( self::$keys as $key ) { wp_cache_delete( $key, 'options' ); }
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        return true;
    }
    public static function release() {
        if ( self::$depth < 1 || --self::$depth > 0 ) { return; }
        if ( '' === self::$name ) { return; }
        global $wpdb;
        $name = self::$name;
        self::$name = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only the same owning DB session can unlock.
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
    }
    private static function fresh( $key ) {
        if ( ! defined( 'WPINC' ) ) { return get_option( $key, null ); }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Authoritative snapshot independent of WP cache.
        $row = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key ) );
        if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'binding_read_failed' ); }
        return null === $row ? null : maybe_unserialize( $row );
    }
    public static function generation( $include_grant = true ) {
        if ( self::$depth < 1 ) { return ''; }
        try {
            $cfg = self::fresh( TZSEM_AI_Connector::OPTION );
            $cfg = is_array( $cfg ) ? array_intersect_key( $cfg, array_flip( array( 'enabled', 'endpoint', 'site_id', 'consent', 'consent_version', 'consent_at', 'scopes', 'answer_box_fallback' ) ) ) : array();
            return hash( 'sha256', serialize( array(
                self::fresh( TZSEM_Central_Tenant::OPTION ), self::fresh( TZSEM_Central_Tenant::NONCE_OPTION ),
                self::fresh( TZSEM_Central_Tenant::SECRET_OPTION ), self::fresh( TZSEM_AI_Connector::SECRET_OPTION ),
                self::fresh( 'tzsem_ai_pair_site_id' ), self::fresh( 'tzsem_ai_binding_epoch' ), $cfg,
                $include_grant ? self::fresh( TZSEM_AI_Services::OPTION ) : null,
                $include_grant ? self::fresh( TZSEM_Central_Entitlements::SIGNATURE_OPTION ) : null,
            ) ) );
        } catch ( Throwable $e ) { return ''; }
    }
    /** Distinguish even same-second/same-value owner binding changes; never sent over network. */
    public static function bump() {
        if ( self::$depth < 1 ) { return false; }
        try {
            $epoch = bin2hex( random_bytes( 16 ) );
            update_option( 'tzsem_ai_binding_epoch', $epoch, false );
            return $epoch === self::fresh( 'tzsem_ai_binding_epoch' );
        } catch ( Throwable $e ) { return false; }
    }
    public static function consent_revoked() {
        try { $cfg = self::fresh( TZSEM_AI_Connector::OPTION ); return is_array( $cfg ) && true !== ( $cfg['consent'] ?? false ) && empty( $cfg['scopes'] ); }
        catch ( Throwable $e ) { return false; }
    }
    public static function no_plan() {
        try { return null === self::fresh( TZSEM_AI_Services::OPTION ); }
        catch ( Throwable $e ) { return false; }
    }
    public static function disconnected() {
        try {
            $cfg = self::fresh( TZSEM_AI_Connector::OPTION );
            return self::consent_revoked() && self::no_plan() && empty( $cfg['site_id'] ) && empty( $cfg['endpoint'] )
                && null === self::fresh( TZSEM_AI_Connector::SECRET_OPTION ) && null === self::fresh( TZSEM_Central_Tenant::OPTION )
                && null === self::fresh( TZSEM_Central_Tenant::SECRET_OPTION );
        } catch ( Throwable $e ) { return false; }
    }
    public static function probe_timestamp( $generation ) {
        try {
            $r = self::fresh( TZSEM_AI_Connector::PROBE_OPTION );
            return is_array( $r ) && ($r['generation'] ?? '') === $generation ? (int) ($r['at'] ?? 0) : 0;
        } catch ( Throwable $e ) { return -1; }
    }
}
