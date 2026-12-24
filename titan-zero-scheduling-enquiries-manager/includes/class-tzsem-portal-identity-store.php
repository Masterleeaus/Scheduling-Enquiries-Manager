<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Security identities require live, prepared database reads and atomic claims, never an object cache.
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Short-lived portal identities, stored in non-autoloaded site options with a fixed expiry.
 * Unlike WP transients, these records are discoverable and erasable even when an external
 * object cache is enabled. Raw bearer tokens are never stored; only their SHA-256 keys.
 */
final class TZSEM_Portal_Identity_Store {
    const PREFIX = 'tzsem_portal_identity_v2_';

    public static function key( $kind, $token ) {
        if ( ! in_array( $kind, array( 'link', 'session' ), true ) || ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9]{20,64}$/D', $token ) ) { return ''; }
        return self::PREFIX . $kind . '_' . hash( 'sha256', $token );
    }

    private static function email( $email ) {
        if ( ! is_string( $email ) ) { return ''; }
        $email = strtolower( trim( $email ) );
        return is_email( $email ) && sanitize_email( $email ) === $email ? $email : '';
    }

    /** First field is numeric expiry; split only twice so a valid address may contain a delimiter. */
    private static function decode( $value ) {
        if ( ! is_string( $value ) ) { return false; }
        $parts = explode( '|', $value, 3 );
        if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! ctype_digit( $parts[1] ) ||
            (int) $parts[0] < 1 || (int) $parts[1] < 1 || '' === self::email( $parts[2] ) || self::email( $parts[2] ) !== $parts[2] ) { return false; }
        return array( 'expires' => (int) $parts[0], 'company_id' => (int) $parts[1], 'email' => $parts[2] );
    }

    public static function create( $kind, $token, array $identity, $ttl, $held_lock = false ) {
        global $wpdb;
        $key = self::key( $kind, $token );
        $email = self::email( $identity['email'] ?? '' );
        $company = isset( $identity['company_id'] ) && is_int( $identity['company_id'] ) ? $identity['company_id'] : 0;
        // The caller cannot lengthen the protocol's fixed retention windows.
        $limit = 'link' === $kind ? 1200 : 7200;
        if ( '' === $key || '' === $email || $company < 1 || ! is_int( $ttl ) || $ttl < 1 || $ttl > $limit ) { return false; }
        $own_lock = false === $held_lock;
        $lock = $own_lock ? self::lock( $email ) : $held_lock;
        if ( false === $lock || self::lock_name( $email ) !== $lock ) { return false; }
        try {
            self::purge_expired();
            // Include connection ownership in the write itself; wpdb may reconnect after a lost lock.
            return 1 === $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE IS_USED_LOCK(%s)=CONNECTION_ID()", $wpdb->options, $key, ( time() + $ttl ) . '|' . $company . '|' . $email, $lock ) );
        } finally {
            if ( $own_lock ) { self::unlock( $lock ); }
        }
    }

    private static function raw( $key ) {
        global $wpdb;
        $wpdb->last_error = '';
        $value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key ) );
        return empty( $wpdb->last_error ) && is_string( $value ) ? $value : false;
    }

    public static function read( $kind, $token ) {
        $key = self::key( $kind, $token );
        if ( '' === $key ) { return false; }
        $raw = self::raw( $key );
        $identity = self::decode( $raw );
        if ( false === $identity ) { return false; }
        if ( $identity['expires'] <= time() ) {
            self::delete_exact( $key, $raw );
            return false;
        }
        return $identity;
    }

    private static function delete_exact( $key, $raw, $lock = false ) {
        global $wpdb;
        if ( false !== $lock ) {
            return $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name=%s AND BINARY option_value=BINARY %s AND IS_USED_LOCK(%s)=CONNECTION_ID()', $wpdb->options, $key, $raw, $lock ) );
        }
        return $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name=%s AND BINARY option_value=BINARY %s', $wpdb->options, $key, $raw ) );
    }

    /** Only the one request deleting this exact unexpired link wins. Caller holds the identity lock. */
    public static function claim_link( $token, array $expected, $lock ) {
        $key = self::key( 'link', $token );
        if ( '' === $key ) { return false; }
        $raw = self::raw( $key );
        $identity = self::decode( $raw );
        if ( false === $identity || $identity !== $expected || $identity['expires'] <= time() || self::lock_name( $identity['email'] ) !== $lock ) { return false; }
        return 1 === self::delete_exact( $key, $raw, $lock );
    }

    /** Idempotent explicit revocation; a storage fault is not success. */
    public static function revoke( $kind, $token ) {
        global $wpdb;
        $key = self::key( $kind, $token );
        if ( '' === $key ) { return false; }
        $deleted = $wpdb->delete( $wpdb->options, array( 'option_name' => $key ), array( '%s' ) );
        return false !== $deleted && empty( $wpdb->last_error );
    }

    /** Serialize link issuance/claim against exact-email erasure on this site, without locking other clients. */
    private static function lock_name( $email ) {
        global $wpdb;
        return 'tzsem_portal_' . substr( hash_hmac( 'sha256', $wpdb->options . '|' . $email, wp_salt( 'auth' ) ), 0, 48 );
    }

    public static function lock( $email ) {
        global $wpdb;
        $email = self::email( $email );
        if ( '' === $email ) { return false; }
        $name = self::lock_name( $email );
        return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ? $name : false;
    }

    public static function unlock( $name ) {
        global $wpdb;
        if ( is_string( $name ) && '' !== $name ) { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); }
    }

    /** Exact-address erasure across the site's companies, not another customer's records. */
    public static function erase_for( $email ) {
        global $wpdb;
        $email = self::email( $email );
        $lock = self::lock( $email );
        if ( false === $lock ) { return false; }
        try {
            $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name,option_value FROM %i WHERE option_name LIKE %s AND option_value LIKE %s', $wpdb->options, $wpdb->esc_like( self::PREFIX ) . '%', '%' . $wpdb->esc_like( '|' . $email ) ) );
            if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { return false; }
            $count = 0;
            foreach ( $rows as $row ) {
                $identity = self::decode( $row->option_value );
                if ( false === $identity || $identity['email'] !== $email ) { continue; }
                $deleted = self::delete_exact( $row->option_name, $row->option_value, $lock );
                if ( 1 === $deleted ) { ++$count; continue; }
                // Logout or expiry cleanup may already have deleted this exact row.
                if ( false === $deleted || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', $lock ) ) ||
                    null !== $wpdb->get_var( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name=%s', $wpdb->options, $row->option_name ) ) || ! empty( $wpdb->last_error ) ) { return false; }
            }
            return $count;
        } finally {
            self::unlock( $lock );
        }
    }

    /** Ephemeral authorization must not outlive plugin deactivation or uninstall. */
    public static function purge_all() {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::PREFIX ) . '%' ) );
    }

    public static function purge_network( $network_wide = false ) {
        if ( ! $network_wide || ! is_multisite() ) { self::purge_all(); return; }
        foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog_id ) {
            switch_to_blog( (int) $blog_id );
            try { self::purge_all(); } finally { restore_current_blog(); }
        }
    }

    /** Run during WordPress's normal scheduled cleanup and on portal issuance. */
    public static function purge_expired() {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value,%s,1) AS UNSIGNED) <= %d', $wpdb->options, $wpdb->esc_like( self::PREFIX ) . '%', '|', time() ) );
    }
}
