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
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-uploads.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
$tzsem_photos = 'TZSEM_Booking_Uploads';
if ( defined( 'TZSEM_PRIVATE_UPLOAD_ROOT' ) || '' !== get_option( $tzsem_photos::DIR_OPTION, '' ) || '' !== get_option( $tzsem_photos::KEY_OPTION, '' ) ) {
    echo "FAIL uninstall-wipe -- expected a disposable site without pre-existing private photo options; refusing to overwrite them
";
    exit( 1 );
}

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
$tzsem_wipe_booking = (int) $wpdb->insert_id;
update_option( 'tz_sem_wipe_probe', 'set' );
update_option( 'tzsem_ai_connector_secret', 'probe-secret', false );
// Issue #365: saved report views and the enquiry outcome schema marker are plugin options too.
update_option( 'tzsem_report_views_1', array(), false );
update_option( 'tzsem_enquiry_outcomes_schema', '1', false );

$tzsem_before_owned = 0;
foreach ( $tzsem_owned as $tzsem_bare ) {
	if ( $tzsem_exists( $wpdb->prefix . $tzsem_bare ) ) { $tzsem_before_owned++; }
}

// Exercise fail-closed storage loss before providing the real disposable root. The option and
// actual fixture bytes must be retained. Then stage/commit a genuine PNG and prove uninstall erases it.
$tzsem_photo_root = sys_get_temp_dir() . '/tzsem-uninstall-photos-' . bin2hex( random_bytes( 12 ) );
$tzsem_photo_name = 'tzsem-private-' . strtolower( wp_generate_password( 24, false, false ) );
wp_mkdir_p( $tzsem_photo_root . '/' . $tzsem_photo_name );
$tzsem_photo_base = $tzsem_photo_root . '/' . $tzsem_photo_name;
$tzsem_retained = $tzsem_photo_base . '/retained-fixture.upload';
file_put_contents( $tzsem_retained, 'missing-root retained bytes' );
add_option( $tzsem_photos::DIR_OPTION, $tzsem_photo_name, '', false );
$tzsem_refusal = ! $tzsem_photos::delete_all() && $tzsem_photo_name === get_option( $tzsem_photos::DIR_OPTION, '' )
    && 'missing-root retained bytes' === file_get_contents( $tzsem_retained ) && $tzsem_exists( $tzsem_probe );
if ( ! $tzsem_refusal ) { echo "FAIL uninstall-wipe -- missing root refuses deletion and preserves fixture bytes and identity
"; exit( 1 ); }
define( 'TZSEM_PRIVATE_UPLOAD_ROOT', $tzsem_photo_root );
define( 'TZSEM_PRIVATE_UPLOAD_WEB_ROOT', ABSPATH );
$tzsem_png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEUlEQVR4nGP4z8AARGDiPwMAHfAD/aAzCYkAAAAASUVORK5CYII=' );
$tzsem_png_path = wp_tempnam( 'tzsem-wipe-photo' );
file_put_contents( $tzsem_png_path, $tzsem_png );
$tzsem_pending = array( 'fieldname7' => array( array( 'name' => 'wipe.png', 'mime' => 'image/png', 'ext' => 'png', 'tmp_name' => $tzsem_png_path, 'size' => strlen( $tzsem_png ) ) ) );
$tzsem_staged = $tzsem_photos::stage( $tzsem_pending, static function () { return copy( ...func_get_args() ); } );
if ( ! is_array( $tzsem_staged ) || ! $tzsem_wipe_booking ) { echo "FAIL uninstall-wipe -- could not stage synthetic photo
"; exit( 1 ); }
$wpdb->update( $tzsem_probe, array( 'posted_data' => serialize( array( 'formid' => 1, 'email' => 'wipe@example.test', 'tzsem_uploads' => $tzsem_staged['refs'], 'tzsem_upload_stage' => $tzsem_staged['token'] ) ) ), array( 'id' => $tzsem_wipe_booking ) );
$tzsem_committed = $tzsem_photos::commit( $tzsem_staged['token'], $tzsem_wipe_booking, $tzsem_staged['refs'] );
$tzsem_photo_path = $tzsem_photos::file_path( $tzsem_wipe_booking, $tzsem_staged['refs']['fieldname7'][0]['id'] );
$tzsem_unrelated = $tzsem_photo_root . '/outside-owned-store.txt';
file_put_contents( $tzsem_unrelated, 'not owned by the plugin' );
if ( ! $tzsem_committed || '' === $tzsem_photo_path || $tzsem_png !== file_get_contents( $tzsem_photo_path ) ) { echo "FAIL uninstall-wipe -- synthetic booking photo bytes not committed
"; exit( 1 ); }

define( 'WP_UNINSTALL_PLUGIN', 'titan-zero-scheduling-enquiries-manager/titan-zero-scheduling-enquiries-manager.php' );
define( 'TZ_DELETE_DATA_ON_UNINSTALL', true );
require WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/uninstall.php';

$tzsem_results = array();
$tzsem_results[] = array( $tzsem_refusal, 'PASS', 'missing private root refuses erasure and retains fixture identities and bytes' );
$tzsem_results[] = array( ! file_exists( $tzsem_photo_base ) && ! file_exists( $tzsem_photo_path ) && ! file_exists( $tzsem_retained ), 'PASS', 'opt-in uninstall erases real committed photo and retained bytes' );
$tzsem_results[] = array( 'not owned by the plugin' === file_get_contents( $tzsem_unrelated ), 'PASS', 'uninstall leaves unrelated sibling outside the owned photo store untouched' );
$tzsem_results[] = array( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN (%s,%s)", $tzsem_photos::DIR_OPTION, $tzsem_photos::KEY_OPTION ) ), 'PASS', 'uninstall removes private directory and key options after byte erasure' );
wp_delete_file( $tzsem_png_path );
wp_delete_file( $tzsem_unrelated );
rmdir( $tzsem_photo_root );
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
