<?php
/**
 * Customer photo uploads inside WordPress (issue #581): the private folder and its deny files, the real content check,
 * staging and saving with a booking, staff-only access with a nonce bound to the booking and the file, removal with
 * the booking and by the privacy erase tool, and the privacy export rows.
 *   wp eval-file tests/runtime/booking-uploads-wp-tests.php
 * Uploads are simulated with temporary files and a copy in place of WordPress's upload handler (filter
 * tzsem_booking_upload_mover); the last checks run without it and expect the handler to refuse a non-HTTP file. Output: PASS/FAIL lines and a summary; exits normally so the CI step gates on the log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_bu'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_bu_check( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_bu'][ $ok ? 'PASS' : 'FAIL' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}
function tzsem_bu_summary() {
	echo 'Summary (booking-uploads-wp): ' . $GLOBALS['tzsem_bu']['PASS'] . ' passed, ' . $GLOBALS['tzsem_bu']['FAIL'] . " failed\n";
}

if ( ! class_exists( 'TZSEM_Booking_Uploads' ) || ! class_exists( 'TZSEM_Privacy_Exporter' ) ) {
	tzsem_bu_check( 'uploads: classes are loaded', false );
	tzsem_bu_summary();
	return;
}

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/file.php';
$bu_U       = 'TZSEM_Booking_Uploads';
$bu_table   = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$bu_png     = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEUlEQVR4nGP4z8AARGDiPwMAHfAD/aAzCYkAAAAASUVORK5CYII=' ); // 2x2 PNG.
$bu_tmp     = static function ( $content ) {
	$path = wp_tempnam( 'tzsem-upload-test' );
	file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
	return $path;
};
$bu_copy = static function () {
	return copy( ...func_get_args() );
};
if ( '' !== get_option( $bu_U::DIR_OPTION, '' ) || '' !== get_option( $bu_U::KEY_OPTION, '' ) ) {
    tzsem_bu_check( 'fixture owns a new store, not an existing directory or key', false );
    tzsem_bu_summary();
    return;
}
$bu_dir = sys_get_temp_dir() . '/tzsem-wp-photo-' . bin2hex( random_bytes( 12 ) );
wp_mkdir_p( $bu_dir );
define( 'TZSEM_PRIVATE_UPLOAD_ROOT', $bu_dir );
define( 'TZSEM_PRIVATE_UPLOAD_WEB_ROOT', ABSPATH );
wp_set_current_user( 1 );
$bu_company = (int) TZSEM_Scoped_Store::company_id();

/* ---- Private folder ---- */
$bu_base = $bu_U::base_dir();
$bu_name = (string) get_option( TZSEM_Booking_Uploads::DIR_OPTION, '' );
tzsem_bu_check( 'D1 the private folder is created outside uploads with explicit configuration', '' !== $bu_base && is_dir( $bu_base ) && 1 === preg_match( '/^tzsem-private-[a-z0-9]{24}$/', $bu_name ) && $bu_base === $bu_dir . '/' . $bu_name, $bu_name );
$bu_guarded = static function ( $dir ) {
	return is_dir( $dir ) && is_file( $dir . '/.htaccess' ) && false !== strpos( (string) file_get_contents( $dir . '/.htaccess' ), 'Require all denied' ) &&
		is_file( $dir . '/web.config' ) && is_file( $dir . '/index.php' ) && is_file( $dir . '/index.html' ) && '' === (string) file_get_contents( $dir . '/index.html' );
};
tzsem_bu_check( 'D1 the folder has Apache and IIS deny rules and empty index pages', $bu_guarded( $bu_base ) );
tzsem_bu_check( 'D1 asking again reuses the same folder', $bu_base === $bu_U::base_dir() );

/* ---- Real content check ---- */
$bu_png_path  = $bu_tmp( $bu_png );
$bu_text_path = $bu_tmp( "<?php echo 'x'; ?>" );
tzsem_bu_check( 'T1 a real PNG is recognised by its content', 'image/png' === $bu_U::detect_mime( $bu_png_path, 'photo.png' ) );
tzsem_bu_check( 'T2 a script renamed photo.png is refused', '' === $bu_U::detect_mime( $bu_text_path, 'photo.png' ) );
$bu_real_upload = static function () { return true; };
$bu_detect = array( 'TZSEM_Booking_Uploads', 'detect_mime' );
$bu_r = $bu_U::check( array( 'name' => 'photo.jpg', 'tmp_name' => $bu_png_path, 'error' => UPLOAD_ERR_OK, 'size' => strlen( $bu_png ) ), $bu_real_upload, $bu_detect );
tzsem_bu_check( 'T3 a PNG named .jpg is refused (content and name must agree)', false === $bu_r['ok'] && 'type' === $bu_r['code'] );
$bu_r = $bu_U::check( array( 'name' => 'photo.png', 'tmp_name' => $bu_png_path, 'error' => UPLOAD_ERR_OK, 'size' => strlen( $bu_png ) ), 'is_uploaded_file', $bu_detect );
tzsem_bu_check( 'T4 a file PHP did not receive as an upload is refused by the real check', false === $bu_r['ok'] && 'failed' === $bu_r['code'] );

/* ---- Staging, saving and staff access ---- */
$bu_pending = array( 'fieldname7' => array( array( 'name' => 'kitchen.png', 'mime' => 'image/png', 'ext' => 'png', 'tmp_name' => $bu_png_path, 'size' => strlen( $bu_png ) ) ) );
$bu_staged  = $bu_U::stage( $bu_pending, $bu_copy );
$bu_id      = is_array( $bu_staged ) ? ( $bu_staged['refs']['fieldname7'][0]['id'] ?? '' ) : '';
tzsem_bu_check( 'S1 photos are staged privately before the booking is written', is_array( $bu_staged ) && is_file( $bu_base . '/staging/' . $bu_staged['token'] . '/' . $bu_id . '.upload' ) );
tzsem_bu_check( 'D2 the staging folder and this upload\'s staging folder are guarded too', $bu_guarded( $bu_base . '/staging' ) && is_array( $bu_staged ) && $bu_guarded( $bu_base . '/staging/' . $bu_staged['token'] ) );
tzsem_bu_check( 'S1 the stored file name has no image extension', '' !== $bu_id && false === strpos( implode( ',', (array) glob( $bu_base . '/staging/*/*' ) ), '.png' ) );

$bu_email = 'uploads-' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '@example.test';
$bu_insert = static function ( $email, array $refs, $token = '' ) use ( $wpdb, $bu_table, $bu_company ) {
	$data = array( 'email' => $email, 'fieldname7' => 'kitchen.png', 'apps' => array(), 'tzsem_uploads' => $refs, 'tzsem_upload_stage' => $token );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture row.
	$wpdb->insert( $bu_table, array( 'formid' => 0, 'time' => current_time( 'mysql' ), 'ipaddr' => '', 'notifyto' => $email,
		'posted_data' => serialize( $data ), 'data' => 'Photos: kitchen.png', 'whoadded' => '1', 'company_id' => $bu_company ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the plugin's own stored format.
	return (int) $wpdb->insert_id;
};
$bu_booking = $bu_insert( $bu_email, is_array( $bu_staged ) ? $bu_staged['refs'] : array() );
tzsem_bu_check( 'S2 saving the booking moves its photos into its own folder', true === $bu_U::commit( $bu_staged['token'], $bu_booking, $bu_staged['refs'] ) && '' !== $bu_U::file_path( $bu_booking, $bu_id ) && ! is_dir( $bu_base . '/staging/' . $bu_staged['token'] ) );
$bu_folder = $bu_U::booking_folder( $bu_booking );
tzsem_bu_check( 'D3 the booking\'s folder is guarded', '' !== $bu_folder && $bu_guarded( $bu_folder ) );
tzsem_bu_check( 'D4 the booking\'s folder name is a keyed hash, not the booking number', 1 === preg_match( '/\/b-[a-f0-9]{32}$/', $bu_folder ) && ! is_dir( $bu_base . '/b' . $bu_booking ) && 'b' . $bu_booking !== basename( $bu_folder ) && 'b-' . $bu_booking !== basename( $bu_folder ), basename( $bu_folder ) );
tzsem_bu_check( 'D4 neighbouring booking numbers get unrelated folder names', $bu_U::booking_folder( $bu_booking + 1 ) !== $bu_folder && 1 === preg_match( '/\/b-[a-f0-9]{32}$/', $bu_U::booking_folder( $bu_booking + 1 ) ) );
tzsem_bu_check( 'S3 a path-like file id resolves to nothing', '' === $bu_U::file_path( $bu_booking, '../../wp-config' ) && '' === $bu_U::file_path( $bu_booking, str_repeat( 'f', 32 ) ) );

$bu_nonce = wp_create_nonce( TZSEM_Booking_Uploads::ACTION . '_' . $bu_booking . '_' . $bu_id );
$bu_auth  = $bu_U::authorize( (string) $bu_booking, $bu_id, $bu_nonce );
tzsem_bu_check( 'A1 staff with booking access can open the photo', ! empty( $bu_auth['ok'] ) && 'image/png' === $bu_auth['ref']['mime'] && $bu_png === file_get_contents( $bu_auth['path'] ) );
tzsem_bu_check( 'A2 a forged nonce is refused', 403 === ( $bu_U::authorize( (string) $bu_booking, $bu_id, 'forged' )['status'] ?? 0 ) );
$bu_other_id = str_repeat( 'c', 32 );
tzsem_bu_check( 'A3 a nonce for one photo does not open another', 403 === ( $bu_U::authorize( (string) $bu_booking, $bu_other_id, $bu_nonce )['status'] ?? 0 ) );
tzsem_bu_check( 'A4 a photo id the booking does not list is not found', 404 === ( $bu_U::authorize( (string) $bu_booking, $bu_other_id, wp_create_nonce( TZSEM_Booking_Uploads::ACTION . '_' . $bu_booking . '_' . $bu_other_id ) )['status'] ?? 0 ) );
tzsem_bu_check( 'A5 a malformed booking number is refused', 403 === ( $bu_U::authorize( $bu_booking . 'x', $bu_id, $bu_nonce )['status'] ?? 0 ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test: move the booking to another business.
$wpdb->update( $bu_table, array( 'company_id' => $bu_company + 1000 ), array( 'id' => $bu_booking ) );
tzsem_bu_check( 'A6 a booking of another business is not found (IDOR)', 404 === ( $bu_U::authorize( (string) $bu_booking, $bu_id, $bu_nonce )['status'] ?? 0 ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test: put it back.
$wpdb->update( $bu_table, array( 'company_id' => $bu_company ), array( 'id' => $bu_booking ) );
$bu_sub = wp_insert_user( array( 'user_login' => 'bu_sub_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( (int) $bu_sub );
tzsem_bu_check( 'A7 a logged-in user without booking access is refused', 403 === ( $bu_U::authorize( (string) $bu_booking, $bu_id, wp_create_nonce( TZSEM_Booking_Uploads::ACTION . '_' . $bu_booking . '_' . $bu_id ) )['status'] ?? 0 ) );
wp_set_current_user( 0 );
tzsem_bu_check( 'A8 a visitor who is not logged in is refused', 403 === ( $bu_U::authorize( (string) $bu_booking, $bu_id, $bu_nonce )['status'] ?? 0 ) );
wp_set_current_user( 1 );
if ( $bu_sub && ! is_wp_error( $bu_sub ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( (int) $bu_sub ); }

$bu_row   = $wpdb->get_row( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $bu_table, $bu_booking ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
$bu_data  = TZSEM_Stored_Data::decode_booking( (string) $bu_row->posted_data );
$bu_links = $bu_U::admin_links( $bu_booking, $bu_data );
tzsem_bu_check( 'L1 the booking list links each photo through the staff request, not a file address', false !== strpos( $bu_links, 'admin-post.php' ) && false !== strpos( $bu_links, 'kitchen.png' ) && false === strpos( $bu_links, $bu_name ) );
$bu_export = $bu_U::export_items( $bu_data );
tzsem_bu_check( 'E1 the privacy export lists the photo by name, type and size', 1 === count( $bu_export ) && false !== strpos( $bu_export[0]['value'], 'kitchen.png (image/png' ) );

/* ---- Full bytes, staged receipt reconciliation and privacy erase ---- */
$bu_image_export = TZSEM_Privacy_Exporter::export_photos( $bu_email, 1 );
$bu_image_item = $bu_image_export['data'][0]['data'] ?? array();
tzsem_bu_check( 'E2 export exact photo bytes as bounded Base64 and matching digest', $bu_png === base64_decode( $bu_image_item[3]['value'] ?? '', true ) && hash( 'sha256', $bu_png ) === ( $bu_image_item[2]['value'] ?? '' ) );
tzsem_bu_check( 'E3 next page completes and foreign email has no bytes', ! empty( TZSEM_Privacy_Exporter::export_photos( $bu_email, 2 )['done'] ) && array() === TZSEM_Privacy_Exporter::export_photos( 'unrelated@example.test', 1 )['data'] );
$bu_rec = $bu_U::stage( $bu_pending, $bu_copy );
$bu_rec_email = 'recover-' . wp_generate_password( 8, false ) . '@example.test';
$bu_rec_id = $bu_insert( $bu_rec_email, $bu_rec['refs'], $bu_rec['token'] );
$bu_rec_photo = $bu_rec['refs']['fieldname7'][0]['id'];
$bu_rec_nonce = wp_create_nonce( TZSEM_Booking_Uploads::RECONCILE . '_' . $bu_rec_id );
$bu_rec_data = TZSEM_Stored_Data::decode_booking( $wpdb->get_var( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $bu_table, $bu_rec_id ) ) );
$bu_staging_file = $bu_U::receipt_path( $bu_rec_id, $bu_rec_data, $bu_rec['refs']['fieldname7'][0] );
tzsem_bu_check( 'C1 confirmed database row retains exact staged bytes and read-only review does not move them', is_file( $bu_staging_file ) && '' === $bu_U::file_path( $bu_rec_id, $bu_rec_photo ) && false === $bu_U::reconcile_booking( $bu_rec_id, $bu_rec_nonce )['complete'] );
tzsem_bu_check( 'C2 bad nonce refuses', 403 === $bu_U::reconcile_booking( $bu_rec_id, 'forged', true )['status'] );
wp_set_current_user( 0 );
tzsem_bu_check( 'C3 unprivileged user cannot finalize', 403 === $bu_U::reconcile_booking( $bu_rec_id, $bu_rec_nonce, true )['status'] );
wp_set_current_user( 1 );
$wpdb->update( $bu_table, array( 'company_id' => $bu_company + 1000 ), array( 'id' => $bu_rec_id ) );
tzsem_bu_check( 'C4 wrong tenant cannot finalize', 404 === $bu_U::reconcile_booking( $bu_rec_id, $bu_rec_nonce, true )['status'] );
$wpdb->update( $bu_table, array( 'company_id' => $bu_company ), array( 'id' => $bu_rec_id ) );
$bu_rec_export = TZSEM_Privacy_Exporter::export_photos( $bu_rec_email, 1 );
tzsem_bu_check( 'C5 staged bytes included in exact privacy export', $bu_png === base64_decode( $bu_rec_export['data'][0]['data'][3]['value'] ?? '', true ) );
$bu_count_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE notifyto=%s', $bu_table, $bu_rec_email ) );
$bu_conflict_dir = $bu_U::booking_folder( $bu_rec_id );
wp_mkdir_p( $bu_conflict_dir );
file_put_contents( $bu_conflict_dir . '/' . $bu_rec_photo . '.upload', 'conflicting fixture bytes' ); // test-only deliberate conflict
$bu_rec_result = $bu_U::reconcile_booking( $bu_rec_id, $bu_rec_nonce, true );
$bu_quarantine = glob( $bu_conflict_dir . '/quarantine/*.upload' );
tzsem_bu_check( 'C6 owner repair quarantines mismatched bytes and installs verified receipt without loss', count( $bu_quarantine ) === 1 && 'conflicting fixture bytes' === file_get_contents( $bu_quarantine[0] ) && $bu_png === file_get_contents( $bu_U::file_path( $bu_rec_id, $bu_rec_photo ) ) );
$bu_rec_replay = $bu_U::reconcile_booking( $bu_rec_id, $bu_rec_nonce, true );
$bu_count_after = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE notifyto=%s', $bu_table, $bu_rec_email ) );
tzsem_bu_check( 'C6 owner review finalizes existing receipt and replay does not create bookings', ! empty( $bu_rec_result['complete'] ) && ! empty( $bu_rec_replay['complete'] ) && 1 === $bu_count_before && $bu_count_before === $bu_count_after );
TZSEM_Privacy_Exporter::erase( $bu_rec_email, 1 );
tzsem_bu_check( 'C6 privacy erase removes quarantine and finalized receipt', ! is_dir( $bu_conflict_dir ) );
$bu_retained = $bu_U::stage( $bu_pending, $bu_copy );
$bu_retained_email = 'staged-' . wp_generate_password( 8, false ) . '@example.test';
$bu_retained_id = $bu_insert( $bu_retained_email, $bu_retained['refs'], $bu_retained['token'] );
$bu_retained_path = $bu_base . '/staging/' . $bu_retained['token'];
$bu_erase_stage = TZSEM_Privacy_Exporter::erase( $bu_retained_email, 1 );
tzsem_bu_check( 'C7 privacy erase removes retained stage and confirmed booking identity', ! empty( $bu_erase_stage['items_removed'] ) && ! is_dir( $bu_retained_path ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id=%d', $bu_table, $bu_retained_id ) ) );

/* ---- Removal ---- */
do_action( 'tzsem_item_deleted', $bu_booking );
tzsem_bu_check( 'R1 deleting a booking removes its photos', '' === $bu_U::file_path( $bu_booking, $bu_id ) && ! is_dir( $bu_folder ) );
$wpdb->delete( $bu_table, array( 'id' => $bu_booking ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup.

$bu_staged2  = $bu_U::stage( $bu_pending, $bu_copy );
$bu_booking2 = $bu_insert( $bu_email, $bu_staged2['refs'] );
$bu_U::commit( $bu_staged2['token'], $bu_booking2, $bu_staged2['refs'] );
$bu_id2      = $bu_staged2['refs']['fieldname7'][0]['id'];
$bu_erase    = TZSEM_Privacy_Exporter::erase( $bu_email, 1 );
$bu_folder2  = $bu_U::booking_folder( $bu_booking2 );
tzsem_bu_check( 'R2 the privacy erase tool removes the booking and its photos', ! empty( $bu_erase['items_removed'] ) && '' === $bu_U::file_path( $bu_booking2, $bu_id2 ) && '' !== $bu_folder2 && ! is_dir( $bu_folder2 ) );

$bu_staged3 = $bu_U::stage( $bu_pending, $bu_copy );
$bu_U::discard( $bu_staged3['token'] );
tzsem_bu_check( 'R3 a booking that fails to save leaves no staged photo behind', ! is_dir( $bu_base . '/staging/' . $bu_staged3['token'] ) );



/* ---- Real mover: WordPress's upload handler (wp_handle_upload) still demands a real HTTP upload ---- */
$bu_staging_before = glob( $bu_base . '/staging/*', GLOB_ONLYDIR );
$bu_staged4        = $bu_U::stage( $bu_pending );
$bu_staging_after  = glob( $bu_base . '/staging/*', GLOB_ONLYDIR );
tzsem_bu_check( 'M1 without a test mover, a file that was not sent by HTTP upload is refused', null === $bu_staged4 );
tzsem_bu_check( 'M1 the refused file leaves no staging folder behind', array() === array_diff( (array) $bu_staging_after, (array) $bu_staging_before ) );
tzsem_bu_check( 'M1 the temp file is not moved anywhere', is_file( $bu_png_path ) );

$bu_store_erased = $bu_base === realpath( $bu_dir ) . '/' . $bu_name
    && $bu_name === get_option( $bu_U::DIR_OPTION, '' )
    && $bu_U::delete_all() && ! file_exists( $bu_base );
tzsem_bu_check( 'R4 fixture private store erased before removing its own directory/key options', $bu_store_erased );
if ( $bu_store_erased ) {
    delete_option( $bu_U::DIR_OPTION );
    delete_option( $bu_U::KEY_OPTION );
    rmdir( $bu_dir );
}
tzsem_bu_check( 'R4 fixture directory/key options are cleared', '' === get_option( $bu_U::DIR_OPTION, '' ) && '' === get_option( $bu_U::KEY_OPTION, '' ) );
wp_delete_file( $bu_png_path );
wp_delete_file( $bu_text_path );
tzsem_bu_summary();
