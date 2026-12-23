<?php
/**
 * The tzsem/v1 REST API on an installed site (part 1: calendars, services, enquiries).
 *   wp eval-file tests/runtime/rest-api-wp-tests.php --user=1
 * Runs real requests through WordPress's REST server: sign-in and capability checks, one business only (another
 * business's record answers 404), parameter validation (400), paging headers, the spam filter, and no outside request.
 * Output: PASS/FAIL lines and a summary; exits normally so the CI step gates on the log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_ra'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_ra_check( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_ra'][ $ok ? 'PASS' : 'FAIL' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}
function tzsem_ra_summary() {
	echo 'Summary (rest-api-wp): ' . $GLOBALS['tzsem_ra']['PASS'] . ' passed, ' . $GLOBALS['tzsem_ra']['FAIL'] . " failed\n";
}

foreach ( array( 'TZSEM_REST_API', 'TZSEM_Lead_Intake', 'TZSEM_Scoped_Store', 'TZSEM_Tables' ) as $ra_class ) {
	if ( ! class_exists( $ra_class ) ) {
		tzsem_ra_check( 'harness: ' . $ra_class . ' is loaded', false );
		tzsem_ra_summary();
		return;
	}
}

global $wpdb;
wp_set_current_user( 1 );
$ra_company = (int) TZSEM_Scoped_Store::company_id();
if ( $ra_company < 1 ) {
	tzsem_ra_check( 'R0 the site has a business', false );
	tzsem_ra_summary();
	return;
}

$ra_outside = array();
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$ra_outside ) {
	$ra_outside[] = (string) $url;
	return new WP_Error( 'tzsem_ra_blocked', 'blocked by the REST API test' );
}, PHP_INT_MAX, 3 );

$ra_get = static function ( $path, array $query = array() ) {
	$req = new WP_REST_Request( 'GET', '/' . TZSEM_REST_API::NS . $path );
	foreach ( $query as $key => $value ) {
		$req->set_param( $key, $value );
	}
	$res     = rest_do_request( $req );
	$data    = $res->get_data();
	$headers = $res->get_headers();
	return array(
		'status'  => $res->get_status(),
		'data'    => $data,
		'code'    => is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '',
		'total'   => isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : -1,
		'pages'   => isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : -1,
	);
};
$ra_ids = static function ( $data ) {
	return is_array( $data ) ? array_map( static function ( $item ) { return (int) ( $item['id'] ?? 0 ); }, array_values( array_filter( $data, 'is_array' ) ) ) : array();
};

/* ---- Fixtures ---- */
$ra_run   = substr( md5( uniqid( '', true ) ), 0, 10 );
$ra_forms = $wpdb->prefix . TZSEM_Tables::FORMS;
$ra_enq_t = $wpdb->prefix . TZSEM_Tables::ENQUIRIES;
$ra_tri_t = $wpdb->prefix . TZSEM_Tables::ENQUIRY_TRIAGE;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures in the plugin's own tables.
$wpdb->insert( $ra_forms, array( 'company_id' => $ra_company, 'form_name' => 'API calendar ' . $ra_run ) );
$ra_cal = (int) $wpdb->insert_id;
$wpdb->insert( $ra_forms, array( 'company_id' => $ra_company + 1000, 'form_name' => 'Other business calendar ' . $ra_run ) );
$ra_cal_foreign = (int) $wpdb->insert_id;
$ra_enq  = TZSEM_Lead_Intake::receive( array( 'company_id' => $ra_company, 'name' => 'Api Person', 'email' => 'api-' . $ra_run . '@example.test', 'phone' => '0400 123 456', 'enquiry' => 'Please quote a deep clean ' . $ra_run, 'source' => 'website-form' ) );
$ra_spam = TZSEM_Lead_Intake::receive( array( 'company_id' => $ra_company, 'name' => 'Spam Sender', 'email' => 'spam-' . $ra_run . '@example.test', 'enquiry' => 'Buy now ' . $ra_run, 'source' => 'website-form' ) );
if ( ! $wpdb->update( $ra_tri_t, array( 'spam_state' => 'held' ), array( 'company_id' => $ra_company, 'enquiry_id' => $ra_spam ) ) ) {
	$wpdb->insert( $ra_tri_t, array( 'company_id' => $ra_company, 'enquiry_id' => $ra_spam, 'spam_state' => 'held', 'created' => current_time( 'mysql' ) ) );
}
$wpdb->insert( $ra_enq_t, array( 'company_id' => $ra_company + 1000, 'name' => 'Other Business', 'email' => 'other-' . $ra_run . '@example.test', 'enquiry' => 'Not yours ' . $ra_run, 'source' => 'website-form', 'received_utc' => gmdate( 'Y-m-d H:i:s' ), 'status' => 'new', 'created' => current_time( 'mysql' ) ) );
$ra_enq_foreign = (int) $wpdb->insert_id;
// phpcs:enable WordPress.DB.DirectDatabaseQuery
tzsem_ra_check( 'R0 fixtures: two calendars and three enquiries across two businesses', $ra_cal > 0 && $ra_cal_foreign > 0 && $ra_enq > 0 && $ra_spam > 0 && $ra_enq_foreign > 0 );

/* ---- Routes are registered ---- */
$ra_routes = rest_get_server()->get_routes();
$ra_missing = array();
foreach ( array_keys( TZSEM_REST_API::routes() ) as $ra_path ) {
	if ( ! isset( $ra_routes[ '/' . TZSEM_REST_API::NS . $ra_path ] ) ) {
		$ra_missing[] = $ra_path;
	}
}
tzsem_ra_check( 'R1 every API route is registered with WordPress', array() === $ra_missing, implode( ', ', $ra_missing ) );

/* ---- Sign-in and access ---- */
wp_set_current_user( 0 );
$ra_r = $ra_get( '/enquiries' );
tzsem_ra_check( 'A1 signed out: 401', 401 === $ra_r['status'] && 'tzsem_rest_not_logged_in' === $ra_r['code'], $ra_r['status'] . ' ' . $ra_r['code'] );
$ra_sub = wp_insert_user( array( 'user_login' => 'ra_sub_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( is_wp_error( $ra_sub ) ? 0 : (int) $ra_sub );
$ra_denied = array();
foreach ( array( '/calendars', '/calendars/' . $ra_cal, '/services', '/enquiries', '/enquiries/' . $ra_enq ) as $ra_path ) {
	$ra_r = $ra_get( $ra_path );
	if ( 403 !== $ra_r['status'] || 'tzsem_rest_forbidden' !== $ra_r['code'] ) {
		$ra_denied[] = $ra_path . '=' . $ra_r['status'];
	}
}
tzsem_ra_check( 'A2 signed in without booking access: 403 on every route', ! is_wp_error( $ra_sub ) && array() === $ra_denied, implode( ', ', $ra_denied ) );
wp_set_current_user( 1 );
if ( ! is_wp_error( $ra_sub ) ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( (int) $ra_sub );
}

/* ---- Calendars ---- */
$ra_r = $ra_get( '/calendars', array( 'per_page' => 100 ) );
tzsem_ra_check( 'C1 the calendar list has this business\'s calendar and not the other business\'s', 200 === $ra_r['status'] && in_array( $ra_cal, $ra_ids( $ra_r['data'] ), true ) && ! in_array( $ra_cal_foreign, $ra_ids( $ra_r['data'] ), true ) );
tzsem_ra_check( 'C2 the calendar list sends the paging headers', $ra_r['total'] >= 1 && $ra_r['pages'] >= 1, $ra_r['total'] . '/' . $ra_r['pages'] );
$ra_r = $ra_get( '/calendars/' . $ra_cal );
tzsem_ra_check( 'C3 one calendar reads back by id', 200 === $ra_r['status'] && 'API calendar ' . $ra_run === ( $ra_r['data']['name'] ?? '' ) );
$ra_r = $ra_get( '/calendars/' . $ra_cal_foreign );
tzsem_ra_check( 'C4 another business\'s calendar answers 404, like an unknown id', 404 === $ra_r['status'] && 'tzsem_rest_not_found' === $ra_r['code'] && 404 === $ra_get( '/calendars/999999999' )['status'] );

/* ---- Validation ---- */
$ra_bad = array();
foreach ( array( array( '/calendars', array( 'per_page' => 101 ) ), array( '/calendars', array( 'page' => 0 ) ), array( '/enquiries', array( 'status' => 'deleted' ) ), array( '/enquiries', array( 'per_page' => 'lots' ) ) ) as $ra_case ) {
	$ra_r = $ra_get( $ra_case[0], $ra_case[1] );
	if ( 400 !== $ra_r['status'] ) {
		$ra_bad[] = $ra_case[0] . ' ' . wp_json_encode( $ra_case[1] ) . '=' . $ra_r['status'];
	}
}
tzsem_ra_check( 'V1 a bad page, per_page or status answers 400 before anything is read', array() === $ra_bad, implode( ', ', $ra_bad ) );

/* ---- Services ---- */
$ra_r = $ra_get( '/services' );
tzsem_ra_check( 'S1 the service list answers a list with paging headers', 200 === $ra_r['status'] && is_array( $ra_r['data'] ) && $ra_r['total'] >= 0 && $ra_r['pages'] >= 1 );

/* ---- Enquiries ---- */
$ra_r = $ra_get( '/enquiries', array( 'per_page' => 100 ) );
$ra_list = $ra_ids( $ra_r['data'] );
tzsem_ra_check( 'E1 the enquiry list has this business\'s enquiry', 200 === $ra_r['status'] && in_array( $ra_enq, $ra_list, true ) );
tzsem_ra_check( 'E2 the list leaves out enquiries held as spam and the other business\'s', ! in_array( $ra_spam, $ra_list, true ) && ! in_array( $ra_enq_foreign, $ra_list, true ) );
$ra_first = is_array( $ra_r['data'] ) && isset( $ra_r['data'][0] ) ? $ra_r['data'][0] : array();
tzsem_ra_check( 'E3 list items carry no message text', is_array( $ra_first ) && array() !== $ra_first && ! array_key_exists( 'message', $ra_first ) );
$ra_r = $ra_get( '/enquiries', array( 'per_page' => 100, 'include_spam' => true ) );
tzsem_ra_check( 'E4 include_spam=true adds the held enquiry, marked as spam', in_array( $ra_spam, $ra_ids( $ra_r['data'] ), true ) );
$ra_r = $ra_get( '/enquiries', array( 'per_page' => 100, 'status' => 'closed' ) );
tzsem_ra_check( 'E5 status=closed leaves out a new enquiry', 200 === $ra_r['status'] && ! in_array( $ra_enq, $ra_ids( $ra_r['data'] ), true ) );
$ra_r = $ra_get( '/enquiries/' . $ra_enq );
tzsem_ra_check( 'E6 one enquiry reads back with its contact details and message', 200 === $ra_r['status'] && 'Api Person' === ( $ra_r['data']['name'] ?? '' ) && false !== strpos( (string) ( $ra_r['data']['message'] ?? '' ), 'deep clean ' . $ra_run ) && false === ( $ra_r['data']['spam'] ?? null ) );
tzsem_ra_check( 'E7 another business\'s enquiry answers 404', 404 === $ra_get( '/enquiries/' . $ra_enq_foreign )['status'] );
$ra_r = $ra_get( '/enquiries', array( 'per_page' => 1, 'include_spam' => true ) );
tzsem_ra_check( 'E8 per_page=1 answers one item and says how many pages there are', 200 === $ra_r['status'] && 1 === count( (array) $ra_r['data'] ) && $ra_r['pages'] === $ra_r['total'] && $ra_r['total'] >= 2, $ra_r['total'] . '/' . $ra_r['pages'] );

tzsem_ra_check( 'N1 no outside request was made', array() === $ra_outside, implode( ', ', $ra_outside ) );

/* ---- Clean up ---- */
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- removing this file's fixtures.
$wpdb->delete( $ra_forms, array( 'id' => $ra_cal ), array( '%d' ) );
$wpdb->delete( $ra_forms, array( 'id' => $ra_cal_foreign ), array( '%d' ) );
foreach ( array( $ra_enq, $ra_spam, $ra_enq_foreign ) as $ra_id ) {
	$wpdb->delete( $ra_tri_t, array( 'enquiry_id' => $ra_id ), array( '%d' ) );
	$wpdb->delete( $ra_enq_t, array( 'id' => $ra_id ), array( '%d' ) );
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery

tzsem_ra_summary();
