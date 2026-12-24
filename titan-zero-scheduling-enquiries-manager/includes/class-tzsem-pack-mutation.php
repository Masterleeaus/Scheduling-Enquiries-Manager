<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-pack-import-guard.php';
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact durable claims, lock authority and compare-and-swap for eight plugin-owned options require uncached conditional SQL. All identifiers and values are bound.

/**
 * Internal, nonautoload option coordination for pack/onboarding mutations only.
 * All protected read/modify/write operations must use the context supplied by run().
 * No expiry or automatic replay: a possible write or hook outcome requires owner reconciliation.
 */
final class TZSEM_Pack_Mutation {
    const CLAIM_KEY = 'tz_sem_pack_mutation_claim_v1';
    const KEYS = array(
        'tz_sem_installed_packs', 'tz_sem_pack_vars', 'tz_sem_pack_edits', 'tz_sem_pack_kb',
        'tz_sem_user_packs', 'tz_sem_business_profile', 'tz_sem_ai_services', 'tz_sem_ai_system_prompt'
    );
    private static $active = false;
    private $company;
    private $lock;
    private $claim;
    private $preimages = array();
    private $effect = false;
    private $require_current = true;

    private function __construct( $company, $lock, $claim, $require_current = true ) {
        $this->company = $company;
        $this->lock = $lock;
        $this->claim = $claim;
        $this->require_current = $require_current;
    }
    public static function error() {
        return new WP_Error( 'tzsem_pack_mutation_blocked', __( 'Pack changes are blocked or may be incomplete. Refresh and check the recovery notice before retrying.', 'titan-zero-scheduling-enquiries-manager' ) );
    }
    private static function lock_name( $company ) {
        global $wpdb;
        return 'tzsem_pack_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->options . ':' . $company ), 0, 40 );
    }
    private static function with_lock( $company, callable $callback, $require_current = true ) {
        global $wpdb;
        if ( ! defined( 'DB_NAME' ) || ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_row' ) || self::$active || $company < 1 || ( $require_current && $company !== TZSEM_Scoped_Store::company_id() ) ) { return self::error(); }
        $lock = self::lock_name( $company );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { return self::error(); }
        self::$active = true;
        try { return $callback( $lock ); }
        catch ( Throwable $e ) { return self::error(); }
        finally {
            self::$active = false;
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }
    private static function name( $key, $company ) {
        if ( ! in_array( $key, self::KEYS, true ) && self::CLAIM_KEY !== $key ) { throw new RuntimeException( 'pack_invalid_key' ); }
        return TZSEM_Scoped_Store::option_name( $key, $company );
    }
    private static function row( $name ) {
        global $wpdb;
        $wpdb->last_error = '';
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_id, option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ), ARRAY_A );
        if ( '' !== (string) $wpdb->last_error ) { throw new RuntimeException( 'pack_row_read_failed' ); }
        if ( null === $row ) { return null; }
        if ( ! isset( $row['option_id'] ) || ! array_key_exists( 'option_value', $row ) || ! is_string( $row['option_value'] ) ) { throw new RuntimeException( 'pack_row_invalid' ); }
        return array( 'id' => (int) $row['option_id'], 'raw' => $row['option_value'] );
    }
    private static function invalidate( $name ) {
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        wp_cache_delete( 'alloptions', 'options' );
    }
    private static function raw( $value ) {
        if ( ! is_array( $value ) && ! is_string( $value ) ) { throw new RuntimeException( 'pack_invalid_value' ); }
        return (string) maybe_serialize( $value );
    }
    public static function run( $operation, $id, callable $callback ) {
        return self::run_for_company( TZSEM_Scoped_Store::company_id(), $operation, $id, $callback, true );
    }

    private static function run_for_company( $company, $operation, $id, callable $callback, $require_current ) {
        global $wpdb;
        return self::with_lock( $company, static function ( $lock ) use ( $company, $operation, $id, $callback, $wpdb, $require_current ) {
            $name = self::name( self::CLAIM_KEY, $company );
            if ( null !== self::row( $name ) ) { return self::error(); }
            TZSEM_Scoped_Store::migrate_company( $company );
            if ( ! self::protected_migration_ready( $company ) ) { return self::error(); }
            $claim = wp_json_encode( array( 'token' => wp_generate_uuid4(), 'company' => $company, 'operation' => $operation, 'id' => (string) $id, 'utc' => time() ) );
            if ( ! is_string( $claim ) ) { return self::error(); }
            $inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) SELECT %s, %s, 'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID()", $wpdb->options, $name, $claim, $lock ) );
            self::invalidate( $name );
            if ( 1 !== $inserted ) { return self::error(); }
            $context = new self( $company, $lock, $claim, $require_current );
            $context->assert_authority();
            foreach ( self::KEYS as $key ) { $context->preimages[$key] = self::row( self::name( $key, $company ) ); }
            foreach ( $context->preimages as $key => $row ) {
                if ( null !== $row && ! self::valid_value( $key, maybe_unserialize( $row['raw'] ) ) ) {
                    $context->verify();
                    if ( ! self::clear_exact( $company, $lock, $claim ) ) { return self::error(); }
                    return new WP_Error( 'tzsem_pack_state_invalid', __( 'Stored pack settings have an invalid format. No pack changes were made. Ask the site owner to review the saved settings.', 'titan-zero-scheduling-enquiries-manager' ) );
                }
            }
            $result = $callback( $context );
            if ( ( is_wp_error( $result ) || false === $result ) && $context->effect ) { return self::error(); }
            $context->verify();
            if ( ! self::clear_exact( $company, $lock, $claim ) ) { return self::error(); }
            return $result;
        }, $require_current );
    }
    private function assert_authority() {
        global $wpdb;
        if ( ! self::$active || ( $this->require_current && $this->company !== TZSEM_Scoped_Store::company_id() ) ) { throw new RuntimeException( 'pack_scope_changed' ); }
        $name = self::name( self::CLAIM_KEY, $this->company );
        $ok = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name = %s AND BINARY option_value = BINARY %s AND IS_USED_LOCK(%s) = CONNECTION_ID()', $wpdb->options, $name, $this->claim, $this->lock ) );
        if ( '1' !== (string) $ok ) { throw new RuntimeException( 'pack_claim_lost' ); }
    }
    public function read( $key, $default = array() ) {
        $this->assert_authority();
        if ( ! array_key_exists( $key, $this->preimages ) ) { throw new RuntimeException( 'pack_invalid_key' ); }
        $row = $this->preimages[$key];
        return null === $row ? $default : maybe_unserialize( $row['raw'] );
    }
    private static function plain_data( $value, $depth = 0 ) {
        if ( $depth > 32 || is_object( $value ) || is_resource( $value ) ) { return false; }
        if ( is_array( $value ) ) {
            foreach ( $value as $item ) { if ( ! self::plain_data( $item, $depth + 1 ) ) { return false; } }
        }
        return true;
    }
    /** Validate every field consumed by pack rendering, fill and external catalogue dispatch. */
    public static function valid_pack( $pack ) {
        if ( ! TZSEM_Pack_Import_Guard::validate( $pack ) ) { return false; }
        foreach ( array( 'icon', 'tagline', 'description', 'extra_prompt' ) as $field ) {
            if ( array_key_exists( $field, $pack ) && ! is_string( $pack[$field] ) ) { return false; }
        }
        foreach ( array( 'service_types', 'staff_skills' ) as $field ) {
            foreach ( $pack[$field] ?? array() as $item ) { if ( ! is_string( $item ) ) { return false; } }
        }
        foreach ( $pack['urgency_signals'] ?? array() as $items ) {
            if ( ! is_array( $items ) ) { return false; }
            foreach ( $items as $item ) { if ( ! is_string( $item ) ) { return false; } }
        }
        foreach ( $pack['kb'] ?? array() as $row ) {
            if ( ! is_array( $row ) || ! is_string( $row['q'] ?? null ) || ! is_string( $row['a'] ?? null ) ) { return false; }
            if ( isset( $row['keywords'] ) && ! is_string( $row['keywords'] ) ) { return false; }
        }
        $skus = array();
        foreach ( $pack['catalog'] ?? array() as $row ) {
            if ( ! is_array( $row ) || ! is_string( $row['sku'] ?? null ) || '' === trim( $row['sku'] ) ||
                 ! is_string( $row['label'] ?? null ) || isset( $skus[$row['sku']] ) ) { return false; }
            $skus[$row['sku']] = true;
            if ( isset( $row['unit_price'] ) && ! self::valid_price( $row['unit_price'] ) ) { return false; }
            foreach ( array( 'kind', 'unit', 'keywords' ) as $field ) { if ( isset( $row[$field] ) && ! is_string( $row[$field] ) ) { return false; } }
        }
        return true;
    }

    private static function valid_price( $value ) {
        return ( is_int( $value ) || is_float( $value ) || is_string( $value ) ) && is_numeric( $value ) &&
            is_finite( (float) $value ) && (float) $value >= 0;
    }

    public static function valid_edits( $edits ) {
        if ( ! is_array( $edits ) || ! self::plain_data( $edits ) ) { return false; }
        foreach ( array( 'kb', 'catalog', 'kb_removed', 'kb_added' ) as $field ) {
            if ( array_key_exists( $field, $edits ) && ! is_array( $edits[$field] ) ) { return false; }
        }
        foreach ( $edits['kb'] ?? array() as $index => $row ) {
            if ( ! is_int( $index ) || $index < 0 || ! is_array( $row ) ) { return false; }
            foreach ( array( 'q', 'a' ) as $field ) { if ( array_key_exists( $field, $row ) && ! is_string( $row[$field] ) ) { return false; } }
        }
        foreach ( $edits['kb_removed'] ?? array() as $index ) {
            if ( ! is_int( $index ) || $index < 0 ) { return false; }
        }
        foreach ( $edits['kb_added'] ?? array() as $row ) {
            if ( ! is_array( $row ) || ! is_string( $row['q'] ?? null ) || ! is_string( $row['a'] ?? null ) ) { return false; }
        }
        foreach ( $edits['catalog'] ?? array() as $sku => $row ) {
            if ( ( ! is_string( $sku ) && ! is_int( $sku ) ) || '' === (string) $sku || ! is_array( $row ) ) { return false; }
            if ( array_key_exists( 'label', $row ) && ! is_string( $row['label'] ) ) { return false; }
            if ( array_key_exists( 'unit_price', $row ) && ! self::valid_price( $row['unit_price'] ) ) { return false; }
        }
        return true;
    }

    private static function valid_value( $key, $value ) {
        if ( in_array( $key, array( 'tz_sem_ai_services', 'tz_sem_ai_system_prompt' ), true ) ) { return is_string( $value ); }
        if ( ! is_array( $value ) || ! self::plain_data( $value ) ) { return false; }
        if ( 'tz_sem_pack_vars' === $key ) {
            foreach ( $value as $var => $text ) { if ( ! is_string( $var ) || ! is_string( $text ) ) { return false; } }
        }
        if ( in_array( $key, array( 'tz_sem_installed_packs', 'tz_sem_pack_edits', 'tz_sem_user_packs' ), true ) ) {
            foreach ( $value as $id => $record ) {
                if ( ! is_string( $id ) || '' === $id || sanitize_key( $id ) !== $id || ! is_array( $record ) ) { return false; }
                if ( 'tz_sem_pack_edits' !== $key && ( $record['id'] ?? '' ) !== $id ) { return false; }
                if ( 'tz_sem_user_packs' === $key && ! self::valid_pack( $record ) ) { return false; }
                if ( 'tz_sem_pack_edits' === $key && ! self::valid_edits( $record ) ) { return false; }
            }
        }
        if ( 'tz_sem_business_profile' === $key && isset( $value['services'] ) && ! is_string( $value['services'] ) ) { return false; }
        return true;
    }

    public function write( $key, $value ) {
        global $wpdb;
        $this->assert_authority();
        if ( ! array_key_exists( $key, $this->preimages ) ) { throw new RuntimeException( 'pack_invalid_key' ); }
        if ( ! self::valid_value( $key, $value ) ) { throw new RuntimeException( 'pack_invalid_value' ); }
        $name = self::name( $key, $this->company );
        $claim_name = self::name( self::CLAIM_KEY, $this->company );
        $before = $this->preimages[$key];
        $raw = self::raw( $value );
        if ( null !== $before && $before['raw'] === $raw ) {
            if ( self::row( $name ) !== $before ) { throw new RuntimeException( 'pack_preimage_changed' ); }
            return true;
        }
        $this->effect = true;
        if ( null === $before ) {
            $changed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) SELECT %s, %s, 'no' FROM %i AS claim WHERE claim.option_name = %s AND BINARY claim.option_value = BINARY %s AND IS_USED_LOCK(%s) = CONNECTION_ID()", $wpdb->options, $name, $raw, $wpdb->options, $claim_name, $this->claim, $this->lock ) );
        } else {
            $changed = $wpdb->query( $wpdb->prepare( "UPDATE %i AS target JOIN %i AS claim ON claim.option_name = %s AND BINARY claim.option_value = BINARY %s SET target.option_value = %s, target.autoload = 'no' WHERE target.option_name = %s AND target.option_id = %d AND BINARY target.option_value = BINARY %s AND IS_USED_LOCK(%s) = CONNECTION_ID()", $wpdb->options, $wpdb->options, $claim_name, $this->claim, $raw, $name, $before['id'], $before['raw'], $this->lock ) );
        }
        self::invalidate( $name );
        $after = self::row( $name );
        if ( 1 !== $changed || null === $after || $raw !== $after['raw'] || ( null !== $before && $before['id'] !== $after['id'] ) ) { throw new RuntimeException( 'pack_write_unconfirmed' ); }
        $this->preimages[$key] = $after;
        $this->assert_authority();
        return true;
    }
    /** Compatibility seam for existing trusted absolute-value store callers. RMW callers must use run(). */
    public static function absolute_update( $key, $value, $company ) {
        $result = self::run_for_company( $company, 'setting', $key, static function ( $ctx ) use ( $key, $value ) {
            $before = $ctx->preimages[$key];
            if ( null !== $before && $before['raw'] === self::raw( $value ) ) { return false; }
            return $ctx->write( $key, $value );
        }, false );
        return true === $result;
    }

    public static function absolute_delete( $key, $company ) {
        $result = self::run_for_company( $company, 'setting_delete', $key, static function ( $ctx ) use ( $key ) {
            global $wpdb;
            $ctx->assert_authority();
            $before = $ctx->preimages[$key];
            if ( null === $before ) { return false; }
            $name = self::name( $key, $ctx->company );
            $claim = self::name( self::CLAIM_KEY, $ctx->company );
            $ctx->effect = true;
            $changed = $wpdb->query( $wpdb->prepare( 'DELETE target FROM %i AS target JOIN %i AS claim ON claim.option_name = %s AND BINARY claim.option_value = BINARY %s WHERE target.option_name = %s AND target.option_id = %d AND BINARY target.option_value = BINARY %s AND IS_USED_LOCK(%s) = CONNECTION_ID()', $wpdb->options, $wpdb->options, $claim, $ctx->claim, $name, $before['id'], $before['raw'], $ctx->lock ) );
            self::invalidate( $name );
            if ( 1 !== $changed || null !== self::row( $name ) ) { throw new RuntimeException( 'pack_delete_unconfirmed' ); }
            $ctx->preimages[$key] = null;
            return true;
        }, false );
        return true === $result;
    }

    /** Only copy missing legacy values, and never during an outstanding operation. */
    public static function migrate_key( $key, $company ) {
        global $wpdb;
        if ( ! in_array( $key, self::KEYS, true ) || $company < 1 || $company !== TZSEM_Scoped_Store::legacy_owner() ) { return false; }
        if ( ! defined( 'DB_NAME' ) || ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_row' ) ) {
            // Pure storage harnesses without legacy source need no migration; any real legacy value remains unconfirmed.
            return null === get_option( $key, null );
        }
        $lock = self::lock_name( $company );
        // If this connection already holds our lock, do not acquire it recursively.
        $held = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) );
        if ( ! $held && '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { return false; }
        try {
            $name = self::name( $key, $company );
            if ( null !== self::row( $name ) ) { return true; }
            if ( null !== self::row( self::name( self::CLAIM_KEY, $company ) ) ) { return false; }
            $old = self::row( $key );
            if ( null === $old ) { return true; }
            $changed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) SELECT %s, %s, 'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID()", $wpdb->options, $name, $old['raw'], $lock ) );
            self::invalidate( $name );
            if ( ( 1 !== $changed && 0 !== $changed ) || null === self::row( $name ) ) { return false; }
            return 1 === $changed ? 'copied' : true;
        } catch ( Throwable $e ) { return false; }
        finally { if ( ! $held ) { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); } }
    }

    private static function protected_migration_ready( $company ) {
        if ( $company !== TZSEM_Scoped_Store::legacy_owner() || get_option( 'tzsem_c' . $company . '_scope_migrated', false ) ) { return true; }
        foreach ( self::KEYS as $key ) {
            if ( null !== self::row( $key ) && null === self::row( self::name( $key, $company ) ) ) { return false; }
        }
        return true;
    }

    public function verify() {
        $this->assert_authority();
        foreach ( $this->preimages as $key => $expected ) {
            if ( self::row( self::name( $key, $this->company ) ) !== $expected ) { throw new RuntimeException( 'pack_state_changed' ); }
        }
    }
    public function dispatch( $hook, ...$args ) {
        if ( ! in_array( $hook, array( 'tzsem_pack_catalog_items', 'tzsem_pack_catalog_items_removed', 'tzsem_vertical_pack_installed', 'tzsem_vertical_pack_uninstalled' ), true ) ) { throw new RuntimeException( 'pack_invalid_hook' ); }
        $this->verify();
        $this->effect = true;
        switch ( $hook ) {
            case 'tzsem_pack_catalog_items':
                do_action( 'tzsem_pack_catalog_items', ...$args );
                break;
            case 'tzsem_pack_catalog_items_removed':
                do_action( 'tzsem_pack_catalog_items_removed', ...$args );
                break;
            case 'tzsem_vertical_pack_installed':
                do_action( 'tzsem_vertical_pack_installed', ...$args );
                break;
            case 'tzsem_vertical_pack_uninstalled':
                do_action( 'tzsem_vertical_pack_uninstalled', ...$args );
                break;
        }
        $this->verify();
    }
    private static function clear_exact( $company, $lock, $claim ) {
        global $wpdb;
        $name = self::name( self::CLAIM_KEY, $company );
        $changed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = BINARY %s AND IS_USED_LOCK(%s) = CONNECTION_ID()', $wpdb->options, $name, $claim, $lock ) );
        self::invalidate( $name );
        return 1 === $changed && null === self::row( $name );
    }
    public static function recovery_status() {
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 ) { return null; }
        try {
            $row = self::row( self::name( self::CLAIM_KEY, $company ) );
            if ( null === $row ) { return null; }
            $record = json_decode( $row['raw'], true );
            return array( 'fingerprint' => hash( 'sha256', $row['raw'] ), 'operation' => is_array( $record ) ? (string) ( $record['operation'] ?? '' ) : '', 'id' => is_array( $record ) ? (string) ( $record['id'] ?? '' ) : '' );
        } catch ( Throwable $e ) { return array( 'fingerprint' => '', 'operation' => '', 'id' => '' ); }
    }
    /** The calling controller must also enforce request size/rate and a company-authorized owner. */
    public static function reconcile( $fingerprint, $nonce, $confirmed ) {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false;
        if ( 'POST' !== $method || true !== $confirmed || ! current_user_can( 'manage_options' ) || ! current_user_can( 'tz_sem_access' ) ||
            ! is_string( $fingerprint ) || ! preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) ||
            ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'pack_reconcile_' . $fingerprint ) ) { return self::error(); }
        $company = TZSEM_Scoped_Store::company_id();
        return self::with_lock( $company, static function ( $lock ) use ( $company, $fingerprint ) {
            $row = self::row( self::name( self::CLAIM_KEY, $company ) );
            if ( null === $row || ! hash_equals( $fingerprint, hash( 'sha256', $row['raw'] ) ) ) { return self::error(); }
            return self::clear_exact( $company, $lock, $row['raw'] ) ? true : self::error();
        } );
    }
}
