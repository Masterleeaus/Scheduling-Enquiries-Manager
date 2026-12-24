<?php
/**
 * Real-WordPress checks for the local owner management REST API (TZSEM_Local_REST_API, /manage routes; issues #558 and #581).
 *
 * Every request goes through rest_do_request() with a WP_REST_Request, so WordPress's own argument validation,
 * permission callbacks and response headers are exercised. The file makes its own calendar, bookings, enquiry,
 * customer and users, and removes them at the end. The default fixture blocks outbound HTTP and mail;
 * configured external notification integrations are not part of this fixture.
 *
 * Runs inside a disposable WordPress site, via WP-CLI:
 *   wp eval-file tests/runtime/local-rest-api-wp-tests.php
 * Output: one line per check, "PASS|FAIL name -- detail", then a summary. No network call.
 */
if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_lra'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_lra_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_lra'][ $status ]++;
	echo esc_html( $status . ' local-rest-api: ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

// One request through the REST server. GET parameters go in the query, POST parameters in the body.
function tzsem_lra_call( $method, $path, $params = array() ) {
	$request = new WP_REST_Request( $method, '/titan-zero-scheduling-enquiries-manager/v1/manage' . $path );
	if ( 'GET' === $method ) { $request->set_query_params( $params ); } else { $request->set_body_params( $params ); }
	return rest_do_request( $request );
}
// Ids from a successful list answer, or an empty list for an error.
function tzsem_lra_ids( $response ) {
	$data = $response->get_data();
	if ( 200 !== $response->get_status() || ! is_array( $data ) ) { return array(); }
	$ids = array();
	foreach ( $data as $row ) {
		if ( is_array( $row ) && isset( $row['id'] ) ) { $ids[] = $row['id']; }
	}
	return $ids;
}
function tzsem_lra_detail( $response ) {
	$data = $response->get_data();
	return 'status=' . $response->get_status() . ( is_array( $data ) && isset( $data['code'] ) ? ' code=' . $data['code'] : '' );
}

if ( ! class_exists( 'TZSEM_Local_REST_API' ) ) {
	tzsem_lra_ok( 'TZSEM_Local_REST_API is loaded by the active plugin', false );
	echo 'Summary (local-rest-api-wp): ' . (int) $GLOBALS['tzsem_lra']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_lra']['FAIL'] . " failed\n";
	exit( 1 );
}

// Count and refuse default-fixture outbound HTTP; status notification hooks may be configured on other sites.
add_filter( 'pre_wp_mail', static function () { return true; }, PHP_INT_MAX );
$GLOBALS['tzsem_lra_http'] = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$GLOBALS['tzsem_lra_http'][] = (string) $url;
	return new WP_Error( 'tzsem_lra_blocked', 'Outbound HTTP is blocked in this test.' );
}, 1, 3 );

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';
$company = (int) TZSEM_Scoped_Store::company_id();
tzsem_lra_ok( 'company resolves for the test site', $company > 0, 'company=' . $company );

$routes = rest_get_server()->get_routes();
foreach ( array_keys( TZSEM_Local_REST_API::definitions() ) as $tzsem_lra_route ) {
	tzsem_lra_ok( 'route /manage' . $tzsem_lra_route . ' is registered', isset( $routes[ '/titan-zero-scheduling-enquiries-manager/v1/manage' . $tzsem_lra_route ] ) );
}

// Fixtures: one calendar, two bookings, one enquiry, one customer, all for this company.
$tag      = substr( md5( uniqid( '', true ) ), 0, 10 );
$forms    = $wpdb->prefix . TZSEM_Tables::FORMS;
$bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$wpdb->insert( $forms, array( 'company_id' => $company, 'form_name' => 'RT local API ' . $tag ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture
$form = (int) $wpdb->insert_id;
tzsem_lra_ok( 'test calendar created', $form > 0 );
$store = function ( $email, $apps, $private_name_only = false ) use ( $wpdb, $bookings, $form, $company, $tag ) {
	$posted = serialize( array( 'apps' => $apps, 'email' => $email, 'secret_note' => 'not-in-response' ) + ( $private_name_only ? array( 'private_name' => 'private-answer-only' ) : array( 'name' => 'RT API ' . $tag ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- stored in the plugin's own format.
	$wpdb->insert( $bookings, array( 'formid' => $form, 'time' => '2032-03-01 10:00:00', 'ipaddr' => '127.0.0.1', 'notifyto' => $email, 'posted_data' => $posted, 'data' => 'RT', 'whoadded' => '1', 'company_id' => $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture
	return (int) $wpdb->insert_id;
};
$email_a  = 'rt-api-a-' . $tag . '@example.test';
$email_b  = 'rt-api-b-' . $tag . '@example.test';
$booking_a = $store( $email_a, array( array( 'date' => '2032-03-10', 'slot' => '09:00/10:00', 'service' => 'RT clean', 'cancelled' => '' ) ) );
$booking_b = $store( $email_b, array( array( 'date' => '2032-04-20', 'slot' => '11:00/12:00', 'service' => 'RT repair', 'cancelled' => 'Cancelled' ) ), true );
tzsem_lra_ok( 'test bookings created', $booking_a > 0 && $booking_b > 0 );

$enquiries = TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES );
$wpdb->insert( $enquiries, array( 'company_id' => $company, 'name' => 'RT Enquirer ' . $tag, 'email' => 'rt-enq-' . $tag . '@example.test', 'enquiry' => 'RT enquiry ' . $tag, 'source' => 'rt', 'received_utc' => '2032-03-01 09:00:00', 'privacy_consent_utc' => '2032-03-01 09:00:00', 'created' => '2032-03-01 09:00:00', 'status' => 'new' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture
$enquiry = (int) $wpdb->insert_id;
tzsem_lra_ok( 'test enquiry created', $enquiry > 0 );

require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-customers.php';
$customer = (int) TZSEM_Local_Customers::create( array( 'name' => 'RT Customer ' . $tag, 'email' => 'rt-cust-' . $tag . '@example.test', 'phone' => '0400000000', 'address' => '1 RT Street', 'notes' => 'RT' ) );
tzsem_lra_ok( 'test customer created', $customer > 0 );

// Disposable fixture: use actual delegated role names, creating them only if Workspace is absent.
$delegated_roles = array( TZSEM_Access::ROLE_WORKER, TZSEM_Access::ROLE_MANAGER );
$created_roles = array();
foreach ( $delegated_roles as $role ) {
	if ( ! get_role( $role ) ) { add_role( $role, $role, array( 'read' => true ) ); $created_roles[] = $role; }
}
// Also exercise a directly granted tz_sem_access-only editor.
$users = array();
foreach ( array_merge( array( 'subscriber', 'editor', 'administrator' ), $delegated_roles ) as $role ) {
	$login = 'rt_api_' . $role . '_' . $tag;
	$uid   = wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password( 24, true, true ), 'user_email' => $login . '@example.test', 'role' => $role ) );
	$users[ $role ] = is_int( $uid ) ? $uid : 0;
}
tzsem_lra_ok( 'test users created', 5 === count( array_filter( $users ) ) );
$staff = new WP_User( $users['editor'] );
$staff->add_cap( 'tz_sem_access' );

// 1. Anonymous visitors are refused (401 for a request with no login).
wp_set_current_user( 0 );
$r = tzsem_lra_call( 'GET', '' );
tzsem_lra_ok( 'anonymous index refused', in_array( $r->get_status(), array( 401, 403 ), true ), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'GET', '/bookings' );
tzsem_lra_ok( 'anonymous booking list refused with 401', 401 === $r->get_status(), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/enquiries/' . $enquiry . '/status', array( 'status' => 'closed' ) );
tzsem_lra_ok( 'anonymous status change refused with 401', 401 === $r->get_status(), tzsem_lra_detail( $r ) );

// 2. A subscriber has no tz_sem_access and gets 403 everywhere.
wp_set_current_user( $users['subscriber'] );
foreach ( array( '', '/bookings', '/enquiries', '/customers', '/services', '/calendars' ) as $path ) {
	$r = tzsem_lra_call( 'GET', $path );
	tzsem_lra_ok( 'subscriber refused on /manage' . $path, 403 === $r->get_status(), tzsem_lra_detail( $r ) );
}

// 3. Delegated roles may discover metadata, never company-wide entity records or writes.
$denied_routes = array(
    array( 'GET', '/bookings', array() ), array( 'GET', '/bookings/' . $booking_a, array() ),
    array( 'POST', '/bookings/' . $booking_a . '/status', array( 'status'=>'Cancelled' ) ),
    array( 'GET', '/enquiries', array() ), array( 'GET', '/enquiries/' . $enquiry, array() ),
    array( 'POST', '/enquiries/' . $enquiry . '/status', array( 'status'=>'closed' ) ),
    array( 'GET', '/customers', array() ), array( 'GET', '/customers/' . $customer, array() ),
    array( 'GET', '/services', array() ), array( 'GET', '/workers', array() ), array( 'GET', '/locations', array() ),
    array( 'GET', '/calendars', array() ), array( 'GET', '/calendars/' . $form, array() ),
    array( 'GET', '/calendars/' . $form . '/booked-slots', array( 'date'=>'2032-03-10' ) ),
);
foreach ( array_merge( $delegated_roles, array( 'editor' ) ) as $role ) {
    wp_set_current_user( $users[$role] );
    tzsem_lra_ok( $role . ' has tz_sem_access and lacks manage_options', current_user_can( 'tz_sem_access' ) && ! current_user_can( 'manage_options' ) );
    $r = tzsem_lra_call( 'GET', '' );
    $d = $r->get_data();
    $allowed = array_values( array_filter( (array) ( $d['routes'] ?? array() ), static function ( $route ) { return ! empty( $route['allowed'] ); } ) );
    tzsem_lra_ok( $role . ' has metadata-only index', 200 === $r->get_status() && true === ( $d['access']['index'] ?? false ) && false === ( $d['access']['read'] ?? true ) && false === ( $d['access']['write'] ?? true ) && 15 === count( (array) ( $d['routes'] ?? array() ) ) && 1 === count( $allowed ) && 'index' === ( $allowed[0]['access'] ?? '' ) && false === strpos( wp_json_encode( $d ), $email_a ) );
    foreach ( $denied_routes as $route ) {
        $r = tzsem_lra_call( $route[0], $route[1], $route[2] );
        tzsem_lra_ok( $role . ' denied ' . $route[0] . ' ' . $route[1], 403 === $r->get_status() );
    }
}
wp_set_current_user( $users['administrator'] );
$r = tzsem_lra_call( 'GET', '' );
$d = $r->get_data();
tzsem_lra_ok( 'administrator has metadata, record read and write allowed', 200 === $r->get_status() && true === ( $d['access']['index'] ?? false ) && true === ( $d['access']['read'] ?? false ) && true === ( $d['access']['write'] ?? false ) );

$r = tzsem_lra_call( 'GET', '/bookings', array( 'calendar_id' => $form, 'per_page' => 1 ) );
$h = $r->get_headers();
tzsem_lra_ok( 'administrator booking list answers 200', 200 === $r->get_status(), tzsem_lra_detail( $r ) );
tzsem_lra_ok( 'booking list sets X-WP-Total', isset( $h['X-WP-Total'] ) && '2' === (string) $h['X-WP-Total'], wp_json_encode( $h ) );
tzsem_lra_ok( 'booking list sets X-WP-TotalPages', isset( $h['X-WP-TotalPages'] ) && '2' === (string) $h['X-WP-TotalPages'] );
tzsem_lra_ok( 'booking list says whether the scan was cut short', isset( $h['X-TZSEM-Scan-Truncated'] ) && '0' === (string) $h['X-TZSEM-Scan-Truncated'] );
$d = $r->get_data();
tzsem_lra_ok( 'first page has one booking, newest first', array( $booking_b ) === tzsem_lra_ids( $r ) );
$r = tzsem_lra_call( 'GET', '/bookings', array( 'calendar_id' => $form, 'per_page' => 1, 'page' => 2 ) );
$d = $r->get_data();
tzsem_lra_ok( 'second page has the other booking', array( $booking_a ) === tzsem_lra_ids( $r ) );
$r = tzsem_lra_call( 'GET', '/bookings', array( 'calendar_id' => $form, 'per_page' => 1, 'page' => 3 ) );
tzsem_lra_ok( 'a page past the end is a 400', 400 === $r->get_status() && 'rest_invalid_page_number' === ( $r->get_data()['code'] ?? '' ), tzsem_lra_detail( $r ) );

$r = tzsem_lra_call( 'GET', '/bookings', array( 'calendar_id' => $form, 'status' => 'confirmed', 'from' => '2032-03-01', 'to' => '2032-03-31' ) );
$d = $r->get_data();
tzsem_lra_ok( 'status and date filters find only the confirmed March booking', array( $booking_a ) === tzsem_lra_ids( $r ), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'GET', '/bookings', array( 'calendar_id' => $form, 'status' => 'cancelled' ) );
$d = $r->get_data();
tzsem_lra_ok( 'cancelled filter finds the cancelled booking', array( $booking_b ) === tzsem_lra_ids( $r ), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'GET', '/bookings', array( 'search' => $email_a ) );
$d = $r->get_data();
tzsem_lra_ok( 'search by email finds one booking', array( $booking_a ) === tzsem_lra_ids( $r ), tzsem_lra_detail( $r ) );

foreach ( array( 'not-in-response', 'private-answer-only' ) as $hidden ) {
	$r = tzsem_lra_call( 'GET', '/bookings', array( 'calendar_id' => $form, 'search' => $hidden ) );
	tzsem_lra_ok( 'private projected-out answer cannot affect authorized search IDs or count', 200 === $r->get_status() && array() === $r->get_data() && '0' === (string) ( $r->get_headers()['X-WP-Total'] ?? '' ) );
}
$r = tzsem_lra_call( 'GET', '/bookings', array( 'calendar_id' => $form, 'search' => strtoupper( $email_a ) ) );
tzsem_lra_ok( 'projected visible email search case-insensitive', 200 === $r->get_status() && array( $booking_a ) === tzsem_lra_ids( $r ) );
$r = tzsem_lra_call( 'GET', '/bookings/' . $booking_b );
tzsem_lra_ok( 'noncanonical private-name field is never projected as customer name', 200 === $r->get_status() && $email_b === ( $r->get_data()['customer'] ?? '' ) && false === strpos( wp_json_encode( $r->get_data() ), 'private-answer-only' ) );

// 4. Filter validation is a 400 before anything is read.
$bad = array(
	'unknown status'      => array( 'status' => 'bogus' ),
	'impossible date'     => array( 'from' => '2032-02-30' ),
	'malformed date'      => array( 'to' => '10/03/2032' ),
	'per_page over 100'   => array( 'per_page' => 500 ),
	'page zero'           => array( 'page' => 0 ),
	'from after to'       => array( 'from' => '2032-05-01', 'to' => '2032-04-01' ),
	'search over 100'     => array( 'search' => str_repeat( 'a', 101 ) ),
);
foreach ( $bad as $label => $params ) {
	$r = tzsem_lra_call( 'GET', '/bookings', $params );
	tzsem_lra_ok( 'booking list refuses ' . $label . ' with 400', 400 === $r->get_status() && 'tzsem_invalid_request' !== ( $r->get_data()['code'] ?? '' ), tzsem_lra_detail( $r ) );
}
$r = tzsem_lra_call( 'GET', '/enquiries', array( 'status' => 'archived' ) );
tzsem_lra_ok( 'enquiry list refuses an unknown status with 400', 400 === $r->get_status(), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'GET', '/calendars/' . $form . '/booked-slots' );
tzsem_lra_ok( 'booked slots need a date (400)', 400 === $r->get_status(), tzsem_lra_detail( $r ) );

// 5. One booking: minimal projection, and 404 for a missing id.
$r = tzsem_lra_call( 'GET', '/bookings/' . $booking_a );
$d = $r->get_data();
tzsem_lra_ok( 'booking detail answers 200', 200 === $r->get_status(), tzsem_lra_detail( $r ) );
tzsem_lra_ok( 'booking detail has its appointment', isset( $d['appointments'][0]['date'], $d['appointments'][0]['start'], $d['appointments'][0]['status'] ) && '2032-03-10' === $d['appointments'][0]['date'] && '09:00' === $d['appointments'][0]['start'] && 'confirmed' === $d['appointments'][0]['status'] );
$json = (string) wp_json_encode( $d );
tzsem_lra_ok( 'booking detail leaves out the stored form payload and IP address', 200 === $r->get_status() && false === strpos( $json, 'not-in-response' ) && false === strpos( $json, '127.0.0.1' ) && ! isset( $d['posted_data'] ) );
foreach ( array( '/bookings/', '/enquiries/', '/customers/' ) as $path ) {
	$r = tzsem_lra_call( 'GET', $path . '999999999' );
	tzsem_lra_ok( 'missing id on ' . rtrim( $path, '/' ) . ' is a 404', 404 === $r->get_status(), tzsem_lra_detail( $r ) );
}
$r = tzsem_lra_call( 'GET', '/calendars/999999999/booked-slots', array( 'date' => '2032-03-10' ) );
tzsem_lra_ok( 'booked slots for a missing calendar is a 404', 404 === $r->get_status(), tzsem_lra_detail( $r ) );

// 6. Enquiries, customers, services, workers, locations, calendars.
$r = tzsem_lra_call( 'GET', '/enquiries', array( 'status' => 'new', 'per_page' => 100 ) );
$ids = tzsem_lra_ids( $r );
tzsem_lra_ok( 'enquiry list with status new includes the test enquiry', 200 === $r->get_status() && in_array( $enquiry, $ids, true ) );
tzsem_lra_ok( 'enquiry list sets paging headers', isset( $r->get_headers()['X-WP-Total'], $r->get_headers()['X-WP-TotalPages'] ) );
$r = tzsem_lra_call( 'GET', '/enquiries/' . $enquiry );
$d = $r->get_data();
tzsem_lra_ok( 'enquiry detail shows consent as yes or no only', 200 === $r->get_status() && isset( $d['privacy_consent'] ) && true === $d['privacy_consent'] && ! isset( $d['privacy_consent_utc'] ), tzsem_lra_detail( $r ) );

$r = tzsem_lra_call( 'GET', '/customers', array( 'search' => 'rt-cust-' . $tag ) );
$h = $r->get_headers();
tzsem_lra_ok( 'customer search finds the test customer', '1' === (string) ( $h['X-WP-Total'] ?? '' ) && array( $customer ) === tzsem_lra_ids( $r ), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'GET', '/customers/' . $customer );
$d = $r->get_data();
tzsem_lra_ok( 'customer detail has contact details and a bookings list', 200 === $r->get_status() && '1 RT Street' === ( $d['address'] ?? '' ) && isset( $d['bookings'] ) && is_array( $d['bookings'] ), tzsem_lra_detail( $r ) );

foreach ( array( '/services', '/workers', '/locations', '/calendars' ) as $path ) {
	$r = tzsem_lra_call( 'GET', $path );
	tzsem_lra_ok( 'administrator can read ' . $path, 200 === $r->get_status() && is_array( $r->get_data() ), tzsem_lra_detail( $r ) );
}
$r = tzsem_lra_call( 'GET', '/locations', array( 'source' => 'registry' ) );
tzsem_lra_ok( 'administrator can read the location registry', 200 === $r->get_status(), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'GET', '/calendars' );
$cal_ids = tzsem_lra_ids( $r );
tzsem_lra_ok( 'calendar list includes the test calendar', in_array( $form, $cal_ids, true ) );
$r = tzsem_lra_call( 'GET', '/calendars/' . $form . '/booked-slots', array( 'date' => '2032-03-10' ) );
$d = $r->get_data();
tzsem_lra_ok( 'booked slots list the taken time', 200 === $r->get_status() && array( '09:00/10:00' ) === ( $d['booked_slots'] ?? null ) && 1 === ( $d['active_appointments'] ?? null ), wp_json_encode( $d ) );

// 7. Writes: a delegated worker is refused and nothing changes.
wp_set_current_user( $users[TZSEM_Access::ROLE_WORKER] );
$r = tzsem_lra_call( 'POST', '/enquiries/' . $enquiry . '/status', array( 'status' => 'reviewed' ) );
tzsem_lra_ok( 'staff without manage_options cannot change an enquiry status (403)', 403 === $r->get_status(), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/bookings/' . $booking_a . '/status', array( 'status' => 'Cancelled' ) );
tzsem_lra_ok( 'staff without manage_options cannot change a booking status (403)', 403 === $r->get_status(), tzsem_lra_detail( $r ) );
$still = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $enquiries, $enquiry ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
tzsem_lra_ok( 'refused write left the enquiry unchanged', 'new' === $still, (string) $still );
$r = tzsem_lra_call( 'GET', '/enquiries/' . $enquiry . '/status' );
tzsem_lra_ok( 'a write route does not answer GET', in_array( $r->get_status(), array( 404, 405 ), true ), tzsem_lra_detail( $r ) );

// 8. Writes by an administrator go through the plugin's own status code.
wp_set_current_user( $users['administrator'] );
$r = tzsem_lra_call( 'GET', '' );
$d = $r->get_data();
tzsem_lra_ok( 'administrator index says write yes', 200 === $r->get_status() && isset( $d['access']['write'] ) && true === $d['access']['write'], tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/enquiries/' . $enquiry . '/status', array( 'status' => 'bogus' ) );
tzsem_lra_ok( 'an unknown enquiry status is a 400', 400 === $r->get_status(), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/enquiries/' . $enquiry . '/status', array( 'status' => 'reviewed' ) );
$d = $r->get_data();
tzsem_lra_ok( 'administrator changes the enquiry status', 200 === $r->get_status() && 'reviewed' === ( $d['status'] ?? '' ) && true === ( $d['changed'] ?? null ), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/enquiries/999999999/status', array( 'status' => 'closed' ) );
tzsem_lra_ok( 'enquiry status for a missing id is a 404', 404 === $r->get_status(), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/bookings/999999999/status', array( 'status' => 'Cancelled' ) );
tzsem_lra_ok( 'booking status for a missing id is a 404', 404 === $r->get_status(), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/bookings/' . $booking_a . '/status', array( 'status' => 'paid' ) );
tzsem_lra_ok( 'payment status is refused on a booking', in_array( $r->get_status(), array( 400, 422 ), true ), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/bookings/' . $booking_a . '/status', array( 'status' => 'Cancelled' ) );
$d = $r->get_data();
tzsem_lra_ok( 'administrator cancels the booking', 200 === $r->get_status() && true === ( $d['changed'] ?? null ) && isset( $d['booking']['appointments'][0]['status'] ) && 'cancelled' === $d['booking']['appointments'][0]['status'], tzsem_lra_detail( $r ) );

// 8b. The record id comes only from the address (review on PR #657). An id in the query, form body or JSON body is
// refused before any lookup or change, so a request for one record can never act on another.
wp_set_current_user( $users['administrator'] );
$tzsem_lra_b_before = wp_json_encode( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $bookings, $booking_b ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads this run's own row
$r = tzsem_lra_call( 'GET', '/bookings/' . $booking_a, array( 'id' => $booking_b ) );
tzsem_lra_ok( 'a query id beside the address id is refused', 400 === $r->get_status() && 'tzsem_rest_ambiguous_id' === ( $r->get_data()['code'] ?? '' ), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'GET', '/bookings/' . $booking_a, array( 'id' => $booking_a ) );
tzsem_lra_ok( 'even a matching query id is refused', 400 === $r->get_status(), tzsem_lra_detail( $r ) );
$r = tzsem_lra_call( 'POST', '/bookings/' . $booking_a . '/status', array( 'status' => 'Approved', 'id' => $booking_b ) );
tzsem_lra_ok( 'a form-body id on a booking status change is refused', 400 === $r->get_status(), tzsem_lra_detail( $r ) );
$tzsem_lra_json = new WP_REST_Request( 'POST', '/titan-zero-scheduling-enquiries-manager/v1/manage/bookings/' . $booking_a . '/status' );
$tzsem_lra_json->set_header( 'Content-Type', 'application/json' );
$tzsem_lra_json->set_body( wp_json_encode( array( 'status' => 'Approved', 'id' => $booking_b ) ) );
$r = rest_do_request( $tzsem_lra_json );
tzsem_lra_ok( 'a JSON-body id on a booking status change is refused', 400 === $r->get_status(), tzsem_lra_detail( $r ) );
$tzsem_lra_b_after = wp_json_encode( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $bookings, $booking_b ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads this run's own row
tzsem_lra_ok( 'the other booking is unchanged after refused requests', $tzsem_lra_b_before === $tzsem_lra_b_after, 'row changed' );
if ( $enquiry > 0 ) {
	$r = tzsem_lra_call( 'GET', '/enquiries/' . $enquiry, array( 'id' => $enquiry + 1 ) );
	tzsem_lra_ok( 'a query id on an enquiry read is refused', 400 === $r->get_status(), tzsem_lra_detail( $r ) );
	$r = tzsem_lra_call( 'POST', '/enquiries/' . $enquiry . '/status', array( 'status' => 'closed', 'id' => $enquiry + 1 ) );
	tzsem_lra_ok( 'a form-body id on an enquiry status change is refused', 400 === $r->get_status(), tzsem_lra_detail( $r ) );
}
if ( $customer > 0 ) {
	$r = tzsem_lra_call( 'GET', '/customers/' . $customer, array( 'id' => $customer + 1 ) );
	tzsem_lra_ok( 'a query id on a customer read is refused', 400 === $r->get_status(), tzsem_lra_detail( $r ) );
}
$tzsem_lra_unit = new WP_REST_Request( 'GET', '/titan-zero-scheduling-enquiries-manager/v1/manage/bookings/1' );
$tzsem_lra_unit->set_url_params( array( 'id' => '9223372036854775808' ) );
tzsem_lra_ok( 'an address id beyond the integer range is refused', is_wp_error( TZSEM_Local_REST_API::url_id( $tzsem_lra_unit ) ) );
$tzsem_lra_unit->set_url_params( array( 'id' => '007' ) );
tzsem_lra_ok( 'an address id with leading zeros is refused', is_wp_error( TZSEM_Local_REST_API::url_id( $tzsem_lra_unit ) ) );
$tzsem_lra_unit->set_url_params( array() );
tzsem_lra_ok( 'a missing address id is refused', is_wp_error( TZSEM_Local_REST_API::url_id( $tzsem_lra_unit ) ) );
$tzsem_lra_unit->set_url_params( array( 'id' => '42' ) );
tzsem_lra_ok( 'a plain address id is accepted', 42 === TZSEM_Local_REST_API::url_id( $tzsem_lra_unit ) );

// 9. No default hosted HTTP transport was attempted.
tzsem_lra_ok( 'no default-fixture outbound HTTP request was made', array() === $GLOBALS['tzsem_lra_http'], implode( ', ', array_slice( $GLOBALS['tzsem_lra_http'], 0, 3 ) ) );

// Clean up this run's own records.
wp_set_current_user( 0 );
foreach ( array( $booking_a, $booking_b ) as $id ) {
	if ( $id > 0 ) { $wpdb->delete( $bookings, array( 'id' => $id ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes this run's own rows
}
if ( $form > 0 ) { $wpdb->delete( $forms, array( 'id' => $form ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes this run's own rows
if ( $enquiry > 0 ) { $wpdb->delete( $enquiries, array( 'id' => $enquiry ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes this run's own rows
if ( $customer > 0 ) { $wpdb->delete( $wpdb->prefix . 'tzsem_local_customers', array( 'id' => $customer ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes this run's own rows
foreach ( $users as $uid ) {
	if ( $uid > 0 ) { wp_delete_user( $uid ); }
}
foreach ( $created_roles as $role ) { remove_role( $role ); }

echo 'Summary (local-rest-api-wp): ' . (int) $GLOBALS['tzsem_lra']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_lra']['FAIL'] . " failed\n";
exit( (int) $GLOBALS['tzsem_lra']['FAIL'] > 0 ? 1 : 0 );
