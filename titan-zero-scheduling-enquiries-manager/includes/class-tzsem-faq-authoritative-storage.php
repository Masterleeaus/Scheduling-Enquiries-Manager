<?php
/**
 * Authoritative FAQ option adapter. Only the FAQ registry uses this adapter.
 * The primary WordPress database session owns the lock. Raw CAS conditions
 * include its connection ID so a reconnect cannot replay an old write.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-scoped-store.php';
require_once __DIR__ . '/class-tzsem-tenant-storage.php';

final class TZSEM_FAQ_Authoritative_Storage implements TZSEM_Tenant_Storage, TZSEM_Tenant_Lock {
    const KEY = 'tz_sem_ai_faq_v1';
    private static $active = array();
    private $handles = array();
    private $raw = array();

    private function name( $key, $company ) {
        if ( self::KEY !== $key || ! is_int( $company ) || $company < 1 ) { return ''; }
        return TZSEM_Scoped_Store::option_name( $key, $company );
    }

    private function lock_name( $name ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || empty( $wpdb->options ) ) { return ''; }
        $database = ! empty( $wpdb->dbname ) ? $wpdb->dbname : ( defined( 'DB_NAME' ) ? DB_NAME : '' );
        if ( ! is_string( $database ) || '' === $database ) { return ''; }
        return 'tzsem-faq-' . substr( hash( 'sha256', $database . '|' . $wpdb->options . '|' . $name ), 0, 54 );
    }

    private static function valid_document( $doc ) {
        if ( ! is_array( $doc ) || ! isset( $doc['version'], $doc['entries'] ) || ! is_int( $doc['version'] ) || $doc['version'] < 0 || ! is_array( $doc['entries'] ) ) { return false; }
        foreach ( $doc['entries'] as $id => $entry ) {
            if ( ! is_string( $id ) || ! preg_match( '/\A[a-z0-9_]{3,64}\z/', $id ) ||
                ! is_array( $entry ) || ( $entry['id'] ?? null ) !== $id ||
                ! is_string( $entry['question'] ?? null ) || ! is_string( $entry['answer'] ?? null ) ||
                ! is_string( $entry['lang'] ?? null ) || ! in_array( $entry['status'] ?? null, array( 'approved', 'draft' ), true ) ||
                ! is_array( $entry['keywords'] ?? null ) || ! is_string( $entry['answer_hash'] ?? null ) ) { return false; }
            foreach ( $entry['keywords'] as $keyword ) {
                if ( ! is_string( $keyword ) ) { return false; }
            }
        }
        return true;
    }

    private static function decode( $raw ) {
        if ( ! is_serialized( $raw ) ) { throw new RuntimeException( 'FAQ document invalid' ); }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Convert only decode warnings/notices to a generic failure; never disclose stored data, and restore the prior handler in finally.
        set_error_handler( static function () { throw new RuntimeException( 'FAQ document invalid' ); }, E_WARNING | E_NOTICE );
        try {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- existing WordPress option encoding; never instantiate objects.
            $doc = unserialize( $raw, array( 'allowed_classes' => false ) );
        } finally { restore_error_handler(); }
        if ( ! self::valid_document( $doc ) ) { throw new RuntimeException( 'FAQ document invalid' ); }
        return $doc;
    }

    private function own_handle( $name, $verify_scope = true ) {
        $h = $this->handles[ $name ] ?? null;
        if ( ! is_array( $h ) ) { return null; }
        if ( ! isset( self::$active[ $h['lock'] ] ) || ! hash_equals( self::$active[ $h['lock'] ], $h['token'] ) ) { throw new RuntimeException( 'FAQ lock lost' ); }
        if ( $verify_scope && $h['lock'] !== $this->lock_name( $name ) ) { throw new RuntimeException( 'FAQ database scope changed' ); }
        return $h;
    }

    /** Database error text may contain submitted FAQ data. Keep it out of HTML output. */
    private static function query_quietly( callable $query ) {
        global $wpdb;
        $previous = $wpdb->suppress_errors( true );
        try { return $query(); }
        finally { $wpdb->suppress_errors( $previous ); }
    }

    public function acquire( $key, $company ) {
        global $wpdb;
        $name = $this->name( $key, $company );
        $lock = '' === $name ? '' : $this->lock_name( $name );
        if ( '' === $lock ) { throw new RuntimeException( 'FAQ lock unavailable' ); }
        if ( isset( self::$active[ $lock ] ) || isset( $this->handles[ $name ] ) ) { return false; }
        // Protect even a malformed or lost GET_LOCK response from a reentrant acquisition.
        $token = bin2hex( random_bytes( 16 ) );
        self::$active[ $lock ] = $token;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session lock cannot use cached option state.
        try { $row = self::query_quietly( static function () use ( $wpdb, $lock ) { return $wpdb->get_row( $wpdb->prepare( 'SELECT CONNECTION_ID() AS connection_id, GET_LOCK(%s, 2) AS acquired', $lock ) ); } ); }
        catch ( Throwable $e ) { throw new RuntimeException( 'FAQ lock unavailable' ); }
        if ( ! is_object( $row ) || ! isset( $row->connection_id, $row->acquired ) || (int) $row->connection_id < 1 || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'FAQ lock unavailable' ); }
        if ( '0' === (string) $row->acquired ) { unset( self::$active[ $lock ] ); return false; }
        if ( '1' !== (string) $row->acquired ) { throw new RuntimeException( 'FAQ lock unavailable' ); }
        $this->handles[ $name ] = array( 'lock' => $lock, 'conn' => (int) $row->connection_id, 'token' => $token );
        unset( $this->raw[ $name ] );
        return true;
    }

    private function read_raw( $name, $h = null ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || empty( $wpdb->options ) ) { throw new RuntimeException( 'FAQ storage unavailable' ); }
        try {
            $row = self::query_quietly( static function () use ( $wpdb, $name, $h ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative read must bypass the options cache and verify current DB-session lock ownership.
                return null === $h ? $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $name ) ) : $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s AND CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()', $wpdb->options, $name, $h['conn'], $h['lock'] ) );
            } );
            if ( ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'FAQ read failed' ); }
            if ( null === $row ) {
                if ( null !== $h ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- distinguish a missing option from a lost lock.
                    $state = self::query_quietly( static function () use ( $wpdb, $h ) { return $wpdb->get_var( $wpdb->prepare( 'SELECT IF(CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID(),1,0)', $h['conn'], $h['lock'] ) ); } );
                    if ( '1' !== (string) $state || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'FAQ lock lost' ); }
                }
                return null;
            }
            if ( ! is_object( $row ) || ! isset( $row->option_value ) || ! is_string( $row->option_value ) ) { throw new RuntimeException( 'FAQ row invalid' ); }
            return $row->option_value;
        } catch ( Throwable $e ) { throw new RuntimeException( 'FAQ storage unavailable' ); }
    }

    public function read( $key, $company, $default ) {
        $name = $this->name( $key, $company );
        if ( '' === $name ) { throw new RuntimeException( 'FAQ scope invalid' ); }
        $h = $this->own_handle( $name );
        $raw = $this->read_raw( $name, $h );
        if ( null !== $h ) { $this->raw[ $name ] = $raw; }
        if ( null === $raw ) { return $default; }
        return self::decode( $raw );
    }

    private static function evict( $name ) {
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }

    public function write( $key, $company, $value ) {
        global $wpdb;
        $name = $this->name( $key, $company );
        $h = $this->own_handle( $name );
        if ( '' === $name || null === $h || ! array_key_exists( $name, $this->raw ) || ! self::valid_document( $value ) ) { return false; }
        $old = $this->raw[ $name ];
        $doc = null === $old ? array( 'version' => 0, 'entries' => array() ) : self::decode( $old );
        if ( ! self::valid_document( $doc ) || PHP_INT_MAX === $doc['version'] || $value['version'] !== $doc['version'] + 1 ) { return false; }
        $new = maybe_serialize( $value );
        try {
            if ( null === $old ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional first insertion under this session's lock.
                $n = self::query_quietly( static function () use ( $wpdb, $name, $new, $h ) { return $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' FROM DUAL WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()", $wpdb->options, $name, $new, $h['conn'], $h['lock'] ) ); } );
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- raw-byte CAS prevents stale writes after concurrent mutation or connection loss.
                $n = self::query_quietly( static function () use ( $wpdb, $name, $new, $old, $h ) { return $wpdb->query( $wpdb->prepare( "UPDATE %i SET option_value=%s,autoload='no' WHERE option_name=%s AND BINARY option_value=BINARY %s AND CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()", $wpdb->options, $new, $name, $old, $h['conn'], $h['lock'] ) ); } );
            }
            if ( 1 !== $n || ! empty( $wpdb->last_error ) || $new !== $this->read_raw( $name, $h ) ) { return false; }
            $this->raw[ $name ] = $new;
            return true;
        } catch ( Throwable $e ) { return false; }
        finally { self::evict( $name ); }
    }

    public function release( $key, $company ) {
        global $wpdb;
        $name = $this->name( $key, $company );
        $h = $this->own_handle( $name, false );
        if ( null === $h ) { return; }
        $released = false;
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- never release a lock from a different session.
            $result = self::query_quietly( static function () use ( $wpdb, $h ) { return $wpdb->get_var( $wpdb->prepare( 'SELECT IF(CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID(), RELEASE_LOCK(%s), NULL)', $h['conn'], $h['lock'], $h['lock'] ) ); } );
            $released = '1' === (string) $result && empty( $wpdb->last_error );
        } catch ( Throwable $e ) { /* An uncertain release must not permit reentry. */ }
        finally {
            if ( $released ) { unset( self::$active[ $h['lock'] ] ); }
            unset( $this->handles[ $name ], $this->raw[ $name ] );
        }
    }
}
