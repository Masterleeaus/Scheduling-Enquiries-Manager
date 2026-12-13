<?php
/**
 * Opt-in uninstall check. DESTRUCTIVE: drops Scheduling & Enquiries Manager tables on the disposable site.
 * Run in its own process, after the other runtime checks:
 *   wp eval-file tests/runtime/uninstall-wipe-check.php --user=1
 * Output format matches wp-runtime-tests.php ("PASS|FAIL|GAP name -- detail").
 */
if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress\n";
	exit( 1 );
}
if ( defined( 'TZ_DELETE_DATA_ON_UNINSTALL' ) ) {
	echo "FAIL uninstall-wipe -- opt-in already defined in this process; run it alone\n";
	exit( 1 );
}

global $wpdb;
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-tables.php';

$tzsem_owned  = TZSEM_Tables::owned();
$tzsem_probe  = $wpdb->prefix . 'tz_bookings';
$tzsem_exists = static function ( $name ) use ( $wpdb ) {
	return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check, must not be cached
};

// Make sure there is data to be dropped, then keep a settings row to see it removed.
$wpdb->insert( $tzsem_probe, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- direct insert so there is data for the uninstall to drop
	'formid' => 1, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1', 'notifyto' => 'wipe@example.test',
	'posted_data' => serialize( array( 'formid' => 1 ) ), 'data' => 'WIPE', 'whoadded' => '1', 'company_id' => 1, // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- posted_data must hold the plugin's own PHP-serialized format
) );
update_option( 'tz_sem_wipe_probe', 'set' );
update_option( 'tzsem_ai_connector_secret', 'probe-secret', false );
// Issue #365: saved report views and the enquiry outcome schema marker are plugin options too.
update_option( 'tzsem_report_views_1', array(), false );
update_option( 'tzsem_enquiry_outcomes_schema', '1', false );

$tzsem_before_owned = 0;
foreach ( $tzsem_owned as $tzsem_bare ) {
	if ( $tzsem_exists( $wpdb->prefix . $tzsem_bare ) ) { $tzsem_before_owned++; }
}

define( 'WP_UNINSTALL_PLUGIN', 'titan-zero-scheduling-enquiries-manager/titan-zero-scheduling-enquiries-manager.php' );
define( 'TZ_DELETE_DATA_ON_UNINSTALL', true );
require WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/uninstall.php';

$tzsem_results = array();
$tzsem_results[] = array( ! $tzsem_exists( $tzsem_probe ), 'PASS', 'opt-in uninstall drops the bookings table' );
$tzsem_still = array();
foreach ( $tzsem_owned as $tzsem_bare ) {
	if ( $tzsem_exists( $wpdb->prefix . $tzsem_bare ) ) { $tzsem_still[] = $tzsem_bare; }
}
$tzsem_results[] = array( empty( $tzsem_still ), 'PASS', 'opt-in uninstall drops every table in TZSEM_Tables::owned()' . ( $tzsem_still ? ' (still present: ' . implode( ',', $tzsem_still ) . ')' : '' ) );
// Database row, not get_option(): the object cache would still answer after a direct DELETE.
$tzsem_results[] = array( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name=%s", 'tz_sem_wipe_probe' ) ), 'PASS', 'opt-in uninstall deletes plugin settings' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw options row count, bypasses the object cache
$tzsem_results[] = array( ! $tzsem_exists( $wpdb->prefix . 'tzsem_local_customers' ), 'PASS', 'opt-in uninstall drops tzsem_local_customers (outside TZSEM_Tables::owned(), listed in TZSEM_Uninstaller)' );
$tzsem_results[] = array( ! $tzsem_exists( $wpdb->prefix . 'tzsem_local_services' ), 'PASS', 'opt-in uninstall drops tzsem_local_services' );
$tzsem_results[] = array( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name=%s", 'tzsem_ai_connector_secret' ) ), 'PASS', 'opt-in uninstall deletes the AI connector secret option' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw options row count, bypasses the object cache
$tzsem_results[] = array( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN (%s, %s)", 'tzsem_report_views_1', 'tzsem_enquiry_outcomes_schema' ) ), 'PASS', 'opt-in uninstall deletes saved report views and the enquiry outcome schema marker' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw options row count, bypasses the object cache

$tzsem_local_failed = 0;
foreach ( $tzsem_results as $tzsem_local_r ) {
	list( $tzsem_ok, $tzsem_label, $tzsem_text ) = $tzsem_local_r;
	if ( 'GAP' === $tzsem_label ) {
		echo ( $tzsem_ok ? 'GAP' : 'PASS' ) . ' uninstall-wipe -- ' . esc_html( $tzsem_text ) . "\n";
	} else {
		if ( ! $tzsem_ok ) { $tzsem_local_failed++; }
		echo ( $tzsem_ok ? 'PASS' : 'FAIL' ) . ' uninstall-wipe -- ' . esc_html( $tzsem_text ) . "\n";
	}
}
echo "Summary (uninstall-wipe-check): owned tables present before wipe=" . (int) $tzsem_before_owned . "\n";
exit( $tzsem_local_failed > 0 ? 1 : 0 );
