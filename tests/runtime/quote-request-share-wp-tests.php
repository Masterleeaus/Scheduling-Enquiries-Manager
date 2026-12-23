<?php
/**
 * Quote requests for Titan Zero on an installed site (issue #589, plugin side).
 *   wp eval-file tests/runtime/quote-request-share-wp-tests.php --user=1
 * Proves that Free and unticked sites expose nothing, that the tick is for paid plans and administrators only, that a
 * ticked paid site with a contract key answers the three read-only operations for its own business alone, through the
 * real signed REST route, and that a move to Free or removing the tick stops it at once. No outside request is made.
 * Output: PASS/FAIL lines and a summary; exits normally so the CI step gates on the log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_qr'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_qr_check( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_qr'][ $ok ? 'PASS' : 'FAIL' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}
function tzsem_qr_summary() {
	echo 'Summary (quote-request-share-wp): ' . $GLOBALS['tzsem_qr']['PASS'] . ' passed, ' . $GLOBALS['tzsem_qr']['FAIL'] . " failed\n";
}

foreach ( array( 'TZSEM_Quote_Request_Share', 'TZSEM_Service_Contract_REST', 'TZSEM_Service_Contract', 'TZSEM_Booking_Uploads', 'TZSEM_AI_Services', 'TZSEM_Lead_Intake', 'TZSEM_Scoped_Store' ) as $qr_class ) {
	if ( ! class_exists( $qr_class ) ) {
		tzsem_qr_check( 'harness: ' . $qr_class . ' is loaded', false );
		tzsem_qr_summary();
		return;
	}
}

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/file.php';
wp_set_current_user( 1 );
$qr_S       = 'TZSEM_Quote_Request_Share';
$qr_company = (int) TZSEM_Scoped_Store::company_id();
if ( $qr_company < 1 ) {
	tzsem_qr_check( 'Q0 the site has a company', false );
	tzsem_qr_summary();
	return;
}

// Keep what the site had, so this file leaves it as it found it.
$qr_saved = array();
foreach ( array( TZSEM_AI_Services::OPTION, TZSEM_Service_Contract_REST::KEY_OPTION, TZSEM_Service_Contract_REST::SCOPES_OPTION, TZSEM_Quote_Request_Share::OPTION, TZSEM_Booking_Uploads::DIR_OPTION, TZSEM_Booking_Uploads::KEY_OPTION ) as $qr_opt ) {
	$qr_saved[ $qr_opt ] = get_option( $qr_opt, null );
	delete_option( $qr_opt );
}

$qr_outside = array();
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$qr_outside ) {
	$qr_outside[] = (string) $url;
	return new WP_Error( 'tzsem_qr_blocked', 'blocked by the quote request test' );
}, PHP_INT_MAX, 3 );
$qr_copy = static function ( $from, $to ) {
	return copy( $from, $to );
};
// Photos are kept only in a private folder outside the web root that the site owner configures.
$qr_photo_root = sys_get_temp_dir() . '/tzsem-qr-photo-' . bin2hex( random_bytes( 12 ) );
wp_mkdir_p( $qr_photo_root );
if ( ! defined( 'TZSEM_PRIVATE_UPLOAD_ROOT' ) ) {
	define( 'TZSEM_PRIVATE_UPLOAD_ROOT', $qr_photo_root );
}
if ( ! defined( 'TZSEM_PRIVATE_UPLOAD_WEB_ROOT' ) ) {
	define( 'TZSEM_PRIVATE_UPLOAD_WEB_ROOT', ABSPATH );
}

/* ---- Fixtures: an enquiry, a spam-held enquiry, another business's enquiry, a booking with a photo ---- */
$qr_run   = substr( md5( uniqid( '', true ) ), 0, 10 );
$qr_enq_t = $wpdb->prefix . TZSEM_Tables::ENQUIRIES;
$qr_tri_t = $wpdb->prefix . TZSEM_Tables::ENQUIRY_TRIAGE;
$qr_bk_t  = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$qr_fm_t  = $wpdb->prefix . TZSEM_Tables::FORMS;
$qr_enq   = TZSEM_Lead_Intake::receive( array( 'company_id' => $qr_company, 'name' => 'Quinn Quote', 'email' => 'quote-' . $qr_run . '@example.test', 'phone' => '0400 111 222', 'enquiry' => 'Please quote a bond clean for a 3 bedroom house ' . $qr_run, 'source' => 'website-form' ) );
$qr_spam  = TZSEM_Lead_Intake::receive( array( 'company_id' => $qr_company, 'name' => 'Spam Sender', 'email' => 'spam-' . $qr_run . '@example.test', 'enquiry' => 'Cheap pills ' . $qr_run, 'source' => 'website-form' ) );
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures in the plugin's own tables.
$wpdb->update( $qr_tri_t, array( 'spam_state' => 'held' ), array( 'enquiry_id' => $qr_spam ) );
$wpdb->insert( $qr_enq_t, array( 'company_id' => $qr_company + 1000, 'name' => 'Other Business', 'email' => 'other-' . $qr_run . '@example.test', 'enquiry' => 'Not yours ' . $qr_run, 'source' => 'website-form', 'received_utc' => gmdate( 'Y-m-d H:i:s' ), 'status' => 'new', 'created' => current_time( 'mysql' ) ) );
$qr_foreign = (int) $wpdb->insert_id;
$qr_structure = wp_json_encode( array( array(
	array( 'name' => 'fieldname1', 'ftype' => 'ftext', 'title' => 'Address' ),
	array( 'name' => 'fieldname2', 'ftype' => 'ftextarea', 'title' => 'What needs doing' ),
	array( 'name' => 'fieldname7', 'ftype' => 'ffile', 'title' => 'Photos' ),
), array() ) );
$wpdb->insert( $qr_fm_t, array( 'company_id' => $qr_company, 'form_name' => 'Quote request ' . $qr_run, 'form_structure' => $qr_structure ) );
$qr_form = (int) $wpdb->insert_id;
$qr_png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEUlEQVR4nGP4z8AARGDiPwMAHfAD/aAzCYkAAAAASUVORK5CYII=' ); // 2x2 PNG.
$qr_tmp  = wp_tempnam( 'tzsem-qr-test' );
file_put_contents( $qr_tmp, $qr_png ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
$qr_staged = TZSEM_Booking_Uploads::stage( array( 'fieldname7' => array( array( 'name' => 'oven.png', 'mime' => 'image/png', 'ext' => 'png', 'tmp_name' => $qr_tmp, 'size' => strlen( $qr_png ) ) ) ), $qr_copy );
$qr_photo  = is_array( $qr_staged ) ? (string) ( $qr_staged['refs']['fieldname7'][0]['id'] ?? '' ) : '';
$qr_data   = array( 'email' => 'quote-' . $qr_run . '@example.test', 'fieldname1' => '1 Test Street', 'fieldname2' => 'Oven and windows ' . $qr_run, 'fieldname9' => 'not on the form', 'apps' => array(), 'tzsem_uploads' => is_array( $qr_staged ) ? $qr_staged['refs'] : array() );
$wpdb->insert( $qr_bk_t, array( 'formid' => $qr_form, 'time' => current_time( 'mysql' ), 'ipaddr' => '', 'notifyto' => $qr_data['email'], 'posted_data' => serialize( $qr_data ), 'data' => 'Quote request', 'whoadded' => '1', 'company_id' => $qr_company ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the plugin's own stored format.
$qr_booking = (int) $wpdb->insert_id;
// phpcs:enable WordPress.DB.DirectDatabaseQuery
$qr_committed = is_array( $qr_staged ) && true === TZSEM_Booking_Uploads::commit( $qr_staged['token'], $qr_booking, $qr_staged['refs'] );
tzsem_qr_check( 'Q0 fixtures: two enquiries, a quote form and a booking with a saved photo', $qr_enq > 0 && $qr_spam > 0 && $qr_foreign > 0 && $qr_form > 0 && $qr_booking > 0 && '' !== $qr_photo && $qr_committed );

$qr_env  = static function ( array $payload ) {
	return array( 'payload' => $payload );
};
$qr_code = static function ( $result ) {
	return is_wp_error( $result ) ? $result->get_error_code() : 'ok';
};
$qr_rest = static function ( $op, array $payload, $key ) use ( $qr_company ) {
	$env        = array( 'v' => TZSEM_Service_Contract::VERSION, 'op' => $op, 'tenant_id' => $qr_company, 'ts' => time(), 'nonce' => wp_generate_password( 24, false ), 'payload' => $payload );
	$env['sig'] = TZSEM_Service_Contract::sign( $env, $key );
	$req        = new WP_REST_Request( 'POST', '/' . TZSEM_Service_Contract_REST::NAMESPACE_V1 . TZSEM_Service_Contract_REST::ROUTE );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( wp_json_encode( $env ) );
	$res  = rest_do_request( $req );
	$data = $res->get_data();
	return array( 'status' => $res->get_status(), 'code' => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '', 'data' => $data );
};
$qr_all_refused = static function () use ( $qr_S, $qr_env, $qr_code, $qr_booking, $qr_photo, $qr_enq ) {
	return 'quote_requests_not_shared' === $qr_code( $qr_S::contract_list( $qr_env( array() ) ) ) &&
		'quote_requests_not_shared' === $qr_code( $qr_S::contract_get( $qr_env( array( 'kind' => 'enquiry', 'id' => $qr_enq ) ) ) ) &&
		'quote_requests_not_shared' === $qr_code( $qr_S::contract_photo( $qr_env( array( 'booking_id' => $qr_booking, 'photo_id' => $qr_photo ) ) ) );
};
$qr_key = bin2hex( random_bytes( 32 ) );
$qr_paid_payload = array( 'schema_version' => 1, 'company_id' => $qr_company, 'expires_at' => time() + 3600, 'state' => 'active', 'entitlements' => array( TZSEM_AI_Services::LEVEL_ASSISTANT ) );

/* ---- Free: nothing is exposed, and the tick is refused ---- */
update_option( TZSEM_Service_Contract_REST::KEY_OPTION, $qr_key, false );
tzsem_qr_check( 'F1 on Free the status is off and not paid', false === $qr_S::status()['paid'] && false === $qr_S::allowed() );
tzsem_qr_check( 'F2 on Free every operation is refused', $qr_all_refused() );
tzsem_qr_check( 'F3 on Free the tick is refused and nothing is saved', 'quote_share_paid_only' === $qr_S::save( true, 1 ) && null === get_option( TZSEM_Quote_Request_Share::OPTION, null ) && ! in_array( TZSEM_Quote_Request_Share::SCOPE, (array) get_option( TZSEM_Service_Contract_REST::SCOPES_OPTION, array() ), true ) );
// Even a tick and scope written straight into the database do not open it on Free.
update_option( TZSEM_Quote_Request_Share::OPTION, array( 'on' => true, 'company' => $qr_company, 'by' => 1, 'at' => time() ), false );
update_option( TZSEM_Service_Contract_REST::SCOPES_OPTION, array( TZSEM_Quote_Request_Share::SCOPE ), false );
tzsem_qr_check( 'F4 on Free a stored tick and scope still expose nothing', $qr_all_refused() );
$qr_r = $qr_rest( 'quote_request.list', array(), $qr_key );
tzsem_qr_check( 'F5 on Free the signed route refuses the list (403)', 403 === $qr_r['status'] && 'quote_requests_not_shared' === $qr_r['code'], $qr_r['status'] . ' ' . $qr_r['code'] );
delete_option( TZSEM_Quote_Request_Share::OPTION );
delete_option( TZSEM_Service_Contract_REST::SCOPES_OPTION );

/* ---- Paid but not ticked ---- */
update_option( TZSEM_AI_Services::OPTION, $qr_paid_payload, false );
tzsem_qr_check( 'U1 on a paid plan it is still off until an administrator ticks it', true === $qr_S::status()['paid'] && false === $qr_S::status()['ticked'] && $qr_all_refused() );
$qr_r = $qr_rest( 'quote_request.list', array(), $qr_key );
tzsem_qr_check( 'U2 the signed route refuses an unticked site (scope missing)', 403 === $qr_r['status'] && 'scope_missing' === $qr_r['code'], $qr_r['status'] . ' ' . $qr_r['code'] );

/* ---- The tick: administrators only, with a nonce ---- */
add_filter( 'wp_die_handler', static function () {
	return static function ( $message, $title = '', $args = array() ) {
		throw new RuntimeException( 'wp_die:' . ( is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 0 ) );
	};
} );
$qr_sub = wp_insert_user( array( 'user_login' => 'qr_staff_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
if ( ! is_wp_error( $qr_sub ) ) {
	get_userdata( (int) $qr_sub )->add_cap( 'tz_sem_access' );
}
wp_set_current_user( (int) $qr_sub );
$_POST = array( 'share_quote_requests' => '1', '_wpnonce' => wp_create_nonce( TZSEM_Quote_Request_Share::NONCE ) );
$_REQUEST = $_POST;
$qr_die = '';
try {
	$qr_S::handle_save();
} catch ( RuntimeException $e ) {
	$qr_die = $e->getMessage();
}
tzsem_qr_check( 'A1 staff who can manage bookings but are not administrators cannot tick it', 'wp_die:403' === $qr_die && false === $qr_S::ticked(), $qr_die );
wp_set_current_user( 1 );
$_POST    = array( 'share_quote_requests' => '1', '_wpnonce' => 'not-a-nonce' );
$_REQUEST = $_POST;
$qr_die   = '';
try {
	$qr_S::handle_save();
} catch ( RuntimeException $e ) {
	$qr_die = $e->getMessage();
}
tzsem_qr_check( 'A2 a forged form without a valid nonce is refused', 0 === strpos( $qr_die, 'wp_die:' ) && false === $qr_S::ticked(), $qr_die );
$_POST = array();
$_REQUEST = array();
if ( ! is_wp_error( $qr_sub ) ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( (int) $qr_sub );
}

/* ---- Paid, ticked, but no contract key ---- */
delete_option( TZSEM_Service_Contract_REST::KEY_OPTION );
tzsem_qr_check( 'K1 an administrator\'s tick on a paid plan is saved and grants the scope', 'quote_share_on' === $qr_S::save( true, 1 ) && true === $qr_S::ticked() && true === $qr_S::scope_granted() );
tzsem_qr_check( 'K2 without a contract key it still exposes nothing', false === $qr_S::status()['key'] && $qr_all_refused() );
update_option( TZSEM_Service_Contract_REST::KEY_OPTION, $qr_key, false );

/* ---- Allowed: the three operations ---- */
tzsem_qr_check( 'T0 paid, ticked, keyed and scoped: allowed', true === $qr_S::allowed() );
$qr_list = $qr_S::contract_list( $qr_env( array() ) );
$qr_seen = array();
foreach ( is_array( $qr_list ) ? $qr_list['requests'] : array() as $qr_item ) {
	$qr_seen[ $qr_item['kind'] . ':' . $qr_item['id'] ] = $qr_item;
}
tzsem_qr_check( 'T1 the list has the enquiry and the booking with a photo', isset( $qr_seen[ 'enquiry:' . $qr_enq ], $qr_seen[ 'booking:' . $qr_booking ] ) && 1 === $qr_seen[ 'booking:' . $qr_booking ]['photos'] );
tzsem_qr_check( 'T2 the list leaves out the enquiry held as spam and the other business\'s enquiry', ! isset( $qr_seen[ 'enquiry:' . $qr_spam ] ) && ! isset( $qr_seen[ 'enquiry:' . $qr_foreign ] ) );
tzsem_qr_check( 'T3 a bad since or limit is refused', 'since_invalid' === $qr_code( $qr_S::contract_list( $qr_env( array( 'since' => 'yesterday' ) ) ) ) &&
	'since_out_of_range' === $qr_code( $qr_S::contract_list( $qr_env( array( 'since' => gmdate( 'Y-m-d H:i:s', time() - 200 * DAY_IN_SECONDS ) ) ) ) ) &&
	'limit_invalid' === $qr_code( $qr_S::contract_list( $qr_env( array( 'limit' => 500 ) ) ) ) );

$qr_g = $qr_S::contract_get( $qr_env( array( 'kind' => 'enquiry', 'id' => $qr_enq ) ) );
tzsem_qr_check( 'G1 an enquiry comes with the contact details and the message', is_array( $qr_g ) && 'Quinn Quote' === $qr_g['contact']['name'] && 'quote-' . $qr_run . '@example.test' === $qr_g['contact']['email'] && false !== strpos( $qr_g['message'], 'bond clean' ) );
$qr_g = $qr_S::contract_get( $qr_env( array( 'kind' => 'booking', 'id' => $qr_booking ) ) );
$qr_labels = array();
foreach ( is_array( $qr_g ) ? $qr_g['answers'] : array() as $qr_a ) {
	$qr_labels[ $qr_a['label'] ] = $qr_a['value'];
}
tzsem_qr_check( 'G2 a booking comes with the form\'s answers by label and its photo list', is_array( $qr_g ) && '1 Test Street' === ( $qr_labels['Address'] ?? '' ) && 'Oven and windows ' . $qr_run === ( $qr_labels['What needs doing'] ?? '' ) &&
	1 === count( $qr_g['photos'] ) && $qr_photo === $qr_g['photos'][0]['id'] && 'image/png' === $qr_g['photos'][0]['mime'] );
tzsem_qr_check( 'G3 the photo field and values the form does not define are left out of the answers', ! isset( $qr_labels['Photos'] ) && false === strpos( wp_json_encode( $qr_g['answers'] ?? array() ), 'not on the form' ) );
tzsem_qr_check( 'G4 another business\'s enquiry and a spam-held enquiry are not found', 'quote_request_not_found' === $qr_code( $qr_S::contract_get( $qr_env( array( 'kind' => 'enquiry', 'id' => $qr_foreign ) ) ) ) &&
	'quote_request_not_found' === $qr_code( $qr_S::contract_get( $qr_env( array( 'kind' => 'enquiry', 'id' => $qr_spam ) ) ) ) );
tzsem_qr_check( 'G5 a bad kind or id is refused', 'payload_invalid' === $qr_code( $qr_S::contract_get( $qr_env( array( 'kind' => 'invoice', 'id' => 1 ) ) ) ) && 'payload_invalid' === $qr_code( $qr_S::contract_get( $qr_env( array( 'kind' => 'enquiry', 'id' => '1' ) ) ) ) );

$qr_p = $qr_S::contract_photo( $qr_env( array( 'booking_id' => $qr_booking, 'photo_id' => $qr_photo ) ) );
tzsem_qr_check( 'P1 the photo comes back byte for byte, with its type, size and SHA-256', is_array( $qr_p ) && $qr_png === base64_decode( $qr_p['content_base64'] ) && hash( 'sha256', $qr_png ) === $qr_p['sha256'] && strlen( $qr_png ) === $qr_p['size'] && 'image/png' === $qr_p['mime'] );
tzsem_qr_check( 'P2 a photo id the booking does not list, or a malformed one, is refused', 'photo_not_found' === $qr_code( $qr_S::contract_photo( $qr_env( array( 'booking_id' => $qr_booking, 'photo_id' => str_repeat( 'a', 32 ) ) ) ) ) &&
	'payload_invalid' === $qr_code( $qr_S::contract_photo( $qr_env( array( 'booking_id' => $qr_booking, 'photo_id' => '../../wp-config' ) ) ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test: move the booking to another business.
$wpdb->update( $qr_bk_t, array( 'company_id' => $qr_company + 1000 ), array( 'id' => $qr_booking ) );
tzsem_qr_check( 'P3 a booking of another business is not found, nor are its photos (IDOR)', 'photo_not_found' === $qr_code( $qr_S::contract_photo( $qr_env( array( 'booking_id' => $qr_booking, 'photo_id' => $qr_photo ) ) ) ) &&
	'quote_request_not_found' === $qr_code( $qr_S::contract_get( $qr_env( array( 'kind' => 'booking', 'id' => $qr_booking ) ) ) ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test: put it back.
$wpdb->update( $qr_bk_t, array( 'company_id' => $qr_company ), array( 'id' => $qr_booking ) );

/* ---- Through the real signed route ---- */
$qr_r = $qr_rest( 'quote_request.get', array( 'kind' => 'enquiry', 'id' => $qr_enq ), $qr_key );
tzsem_qr_check( 'H1 a signed request on the real route reads the enquiry', 200 === $qr_r['status'] && 'Quinn Quote' === ( $qr_r['data']['result']['contact']['name'] ?? '' ), (string) $qr_r['status'] );
$qr_r = $qr_rest( 'quote_request.get', array( 'kind' => 'enquiry', 'id' => $qr_enq ), str_repeat( 'b', 64 ) );
tzsem_qr_check( 'H2 a request signed with the wrong key is refused (401)', 401 === $qr_r['status'], (string) $qr_r['status'] );

/* ---- Stopping ---- */
update_option( TZSEM_AI_Services::OPTION, array_merge( $qr_paid_payload, array( 'state' => 'cancelled' ) ), false );
tzsem_qr_check( 'D1 after a move to Free it stops at once, though the tick is still stored', true === $qr_S::ticked() && $qr_all_refused() );
update_option( TZSEM_AI_Services::OPTION, $qr_paid_payload, false );
tzsem_qr_check( 'O1 removing the tick takes the scope away and stops it', 'quote_share_off' === $qr_S::save( false, 1 ) && false === $qr_S::ticked() && false === $qr_S::scope_granted() && $qr_all_refused() );

/* ---- The panel ---- */
ob_start();
$qr_S::render_panel();
$qr_html = (string) ob_get_clean();
tzsem_qr_check( 'R1 an administrator on a paid plan sees the tick box, unticked', false !== strpos( $qr_html, 'name="share_quote_requests"' ) && false === strpos( $qr_html, 'checked' ) );
delete_option( TZSEM_AI_Services::OPTION );
ob_start();
$qr_S::render_panel();
$qr_html = (string) ob_get_clean();
tzsem_qr_check( 'R2 on Free the panel has no tick box and says nothing is shared', false === strpos( $qr_html, 'share_quote_requests' ) && false !== strpos( $qr_html, 'nothing is shared' ) );

tzsem_qr_check( 'N1 no outside request was made', array() === $qr_outside, implode( ', ', $qr_outside ) );

/* ---- Clean up ---- */
TZSEM_Booking_Uploads::delete_for_booking( $qr_booking );
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- removing this file's fixtures.
$wpdb->delete( $qr_bk_t, array( 'id' => $qr_booking ), array( '%d' ) );
$wpdb->delete( $qr_fm_t, array( 'id' => $qr_form ), array( '%d' ) );
foreach ( array( $qr_enq, $qr_spam, $qr_foreign ) as $qr_id ) {
	$wpdb->delete( $qr_tri_t, array( 'enquiry_id' => $qr_id ), array( '%d' ) );
	$wpdb->delete( $qr_enq_t, array( 'id' => $qr_id ), array( '%d' ) );
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery
foreach ( $qr_saved as $qr_opt => $qr_value ) {
	if ( null === $qr_value ) {
		delete_option( $qr_opt );
	} else {
		update_option( $qr_opt, $qr_value, false );
	}
}

// The private photo folder was this file's own: remove it, so later checks start with no photo store.
if ( is_dir( $qr_photo_root ) ) {
	$qr_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $qr_photo_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $qr_it as $qr_file ) {
		$qr_file->isDir() && ! $qr_file->isLink() ? rmdir( $qr_file->getPathname() ) : unlink( $qr_file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- removing this file's own temporary folder.
	}
	rmdir( $qr_photo_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- this file's own temporary folder.
}
tzsem_qr_check( 'C1 the site is left with no photo store options from this file', null === $qr_saved[ TZSEM_Booking_Uploads::DIR_OPTION ] ? '' === (string) get_option( TZSEM_Booking_Uploads::DIR_OPTION, '' ) : true );

tzsem_qr_summary();
