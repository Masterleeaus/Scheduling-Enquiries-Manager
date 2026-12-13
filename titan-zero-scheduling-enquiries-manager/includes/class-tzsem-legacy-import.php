<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * One-time copy of data saved under the plugin's earlier internal names (tzfd_, tz_fd_, titan_zero_front_desk_)
 * to the current names (tzsem_, tz_sem_). It runs on activation, copies and never deletes, so a site that goes back
 * to an earlier build still has its own data. Names that already exist under the current prefix are never overwritten.
 *
 * This file is excluded from tools/rebrand/rename-internal.py because it must keep the earlier names as written.
 */
final class TZSEM_Legacy_Import {
    const DONE_OPTION = 'tzsem_legacy_import_done';

    /** Earlier name fragment => current fragment, applied in this order. */
    private static $map = array(
        'tz_fd_frontdesk'       => 'tz_sem_scheduling',
        'tzfd_front_desk'       => 'tzsem_scheduling',
        'titan_zero_front_desk' => 'tzsem',
        'TZFD'                  => 'TZSEM',
        'tz_fd'                 => 'tz_sem',
        'tzfd'                  => 'tzsem',
    );

    /** Current name for an earlier name. */
    public static function current_name( $name ) {
        return str_replace( array_keys( self::$map ), array_values( self::$map ), (string) $name );
    }

    /** Copies earlier options and tables once. Returns counts, for tests and the activation log. */
    public static function run( $force = false ) {
        global $wpdb;
        $result = array( 'options' => 0, 'tables' => 0, 'skipped' => 0 );
        if ( ! $force && get_option( self::DONE_OPTION ) ) {
            return $result;
        }
        $like = array( $wpdb->esc_like( 'tzfd_' ) . '%', $wpdb->esc_like( 'tz_fd_' ) . '%', $wpdb->esc_like( 'titan_zero_front_desk_' ) . '%' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time activation copy, must not be cached
        $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $like[0], $like[1], $like[2] ) );
        $missing = new stdClass();
        foreach ( (array) $names as $old ) {
            $new = self::current_name( $old );
            if ( $new === $old ) { continue; }
            if ( get_option( $new, $missing ) !== $missing ) { ++$result['skipped']; continue; }
            add_option( $new, self::current_value( get_option( $old ) ), '', false );
            ++$result['options'];
        }
        foreach ( array( 'tzfd_', 'tz_fd_' ) as $legacy ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema read during activation
            $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $legacy ) . '%' ) );
            foreach ( (array) $tables as $old ) {
                $new = $wpdb->prefix . self::current_name( substr( $old, strlen( $wpdb->prefix ) ) );
                if ( $new === $old || strlen( $new ) > 64 ) { ++$result['skipped']; continue; }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema read during activation
                if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new ) ) ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a table this build already filled is left alone
                    if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new ) ) > 0 ) { ++$result['skipped']; continue; }
                } else {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- table names come from SHOW TABLES under this site's prefix
                    $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $new, $old ) );
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time activation copy
                if ( false !== $wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $new, $old ) ) ) { ++$result['tables']; }
            }
        }
        update_option( self::DONE_OPTION, gmdate( 'c' ), false );
        return $result;
    }

    /** Earlier names inside a stored value (add-on ids, hook names) are mapped too; secrets and text are left as they are. */
    private static function current_value( $value ) {
        if ( is_array( $value ) ) {
            $out = array();
            foreach ( $value as $k => $v ) {
                $out[ is_string( $k ) ? self::current_name( $k ) : $k ] = self::current_value( $v );
            }
            return $out;
        }
        if ( is_string( $value ) && preg_match( '/^[A-Za-z0-9_.:-]+$/', $value ) ) {
            return self::current_name( $value );
        }
        return $value;
    }
}
