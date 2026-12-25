<?php
/**
 * Pure and source checks for the report additions of issue #365 (owner decisions D1 to D4 in issue #533, 2026-12-13):
 * conversion from explicit booking links and first-response speed (T2, T3, D2), revenue shown blank because the plugin
 * records no payments (T4, D1), saved views for administrators only (T6, D3), and customer segments by service and
 * location (T7, D4). T8: permission isolation and regression checks for each new report path.
 */

function tzsem_test_report_enquiry_outcomes() {
	$B    = 'TZSEM_Booking_Reports';
	$rows = array(
		// Web form: booked, replied after 10 minutes.
		array( 'source' => 'website-form', 'received_utc' => '2026-05-01 09:00:00', 'first_response_utc' => '2026-05-01 09:10:00', 'booked' => '1' ),
		// Web form: not booked, replied after 30 minutes.
		array( 'source' => 'web-form', 'received_utc' => '2026-05-02 09:00:00', 'first_response_utc' => '2026-05-02 09:30:00', 'booked' => '0' ),
		// Phone: booked, no reply logged.
		array( 'source' => 'phone', 'received_utc' => '2026-05-03 23:59:59', 'first_response_utc' => null, 'booked' => 1 ),
		// Unknown source: reply time before the enquiry, so it is unusable.
		array( 'source' => '', 'received_utc' => '2026-05-04 12:00:00', 'first_response_utc' => '2026-05-04 11:00:00', 'booked' => false ),
		// Outside the range: never counted.
		array( 'source' => 'phone', 'received_utc' => '2026-06-01 00:00:00', 'first_response_utc' => '2026-06-01 00:01:00', 'booked' => true ),
	);
	$o = $B::enquiry_outcomes( '2026-05-01', '2026-05-31', $rows );
	tzsem_assert_same( 4, $o['total'], 'outcomes: four enquiries in range' );
	tzsem_assert_same( 2, $o['booked'], 'outcomes: booked counts explicit links only' );
	tzsem_assert_same( 0.5, $o['conversion']['rate'], 'outcomes: conversion is booked over enquiries' );
	tzsem_assert_same( array( 'enquiries' => 2, 'booked' => 1 ), array( 'enquiries' => $o['by_lead_source']['web_form']['enquiries'], 'booked' => $o['by_lead_source']['web_form']['booked'] ), 'outcomes: web form aliases are counted together' );
	tzsem_assert_same( array( 'numerator' => 1, 'denominator' => 1 ), array_intersect_key( $o['by_lead_source']['phone']['conversion'], array( 'numerator' => 0, 'denominator' => 0 ) ), 'outcomes: phone converts one of one' );
	tzsem_assert_same( null, $o['by_lead_source']['social']['conversion']['rate'], 'outcomes: a source with no enquiries has no rate, not zero' );
	tzsem_assert_same( 1200, $o['response']['median_seconds'], 'outcomes: median of 600 and 1800 seconds is 1200' );
	tzsem_assert_same( 2, $o['response']['responded'], 'outcomes: two enquiries have a usable logged reply' );
	tzsem_assert_same( 1, $o['response']['awaiting'], 'outcomes: one enquiry has no logged reply' );
	tzsem_assert_same( 1, $o['response']['unusable'], 'outcomes: a reply before the enquiry is counted as unusable, not guessed' );
	tzsem_assert( true === $o['reconciled'], 'outcomes: totals reconcile' );

	$empty = $B::enquiry_outcomes( '2026-05-01', '2026-05-01', array() );
	tzsem_assert( 0 === $empty['total'] && null === $empty['conversion']['rate'] && null === $empty['response']['median_seconds'], 'outcomes: no enquiries gives no rate and no median' );
	$zero = $B::enquiry_outcomes( '2026-05-01', '2026-05-01', array( array( 'source' => 'phone', 'received_utc' => '2026-05-01 08:00:00', 'first_response_utc' => '0000-00-00 00:00:00', 'booked' => '0' ) ) );
	tzsem_assert_same( 1, $zero['response']['awaiting'], 'outcomes: a zero date reads as no reply logged' );

	tzsem_throws( function () use ( $B ) { $B::enquiry_outcomes( '2026-05-31', '2026-05-01', array() ); }, 'outcomes: reversed range throws' );
	tzsem_throws( function () use ( $B ) { $B::enquiry_outcomes( '2026-05-01', '2026-05-31', array( array( 'source' => 'phone', 'received_utc' => '2026-05-02 10:00:00', 'booked' => 'yes' ) ) ); }, 'outcomes: a booked flag that is not 0 or 1 throws' );
	tzsem_throws( function () use ( $B ) { $B::enquiry_outcomes( '2026-05-01', '2026-05-31', array( array( 'source' => 'phone', 'received_utc' => '2026-05-02 10:00:00', 'first_response_utc' => '2026-05-02', 'booked' => 0 ) ) ); }, 'outcomes: a malformed reply time throws' );
	tzsem_throws( function () use ( $B ) { $B::enquiry_outcomes( '2026-05-01', '2026-05-31', array( array( 'source' => 'phone', 'received_utc' => '2026-02-30 10:00:00', 'booked' => 0 ) ) ); }, 'outcomes: an impossible received date throws' );
	tzsem_throws( function () use ( $B ) { $B::enquiry_outcomes( '2026-05-01', '2026-05-31', array( 'not a row' ) ); }, 'outcomes: a row that is not an array throws' );
	tzsem_throws( function () use ( $B ) {
		$B::enquiry_outcomes( '2026-05-01', '2026-05-31', array_fill( 0, $B::MAX_ENQUIRY_ROWS + 1, array( 'source' => 'phone', 'received_utc' => '2026-05-02 10:00:00', 'booked' => 0 ) ) );
	}, 'outcomes: more rows than the cap throws' );
}

function tzsem_test_report_customer_segments_by_service_and_location() {
	$S     = 'TZSEM_Customer_Segments';
	$items = array(
		array( 'service' => 'Boiler service', 'location_id' => 'north', 'email' => 'Ann@Example.test', 'status_class' => 'confirmed', 'customer' => 'Ann' ),
		array( 'service' => 'Boiler service', 'location_id' => 'north', 'email' => 'ann@example.test', 'status_class' => 'attended' ),
		array( 'service' => 'Boiler service', 'location_id' => 'south', 'email' => 'bo@example.test', 'status_class' => 'pending' ),
		array( 'service' => 'Drain clear', 'location_id' => '', 'email' => '', 'status_class' => 'confirmed' ),
		array( 'service' => '', 'location_id' => '../bad', 'email' => 'cy@example.test', 'status_class' => 'other' ),
		array( 'service' => 'Drain clear', 'location_id' => 'north', 'email' => 'dee@example.test', 'status_class' => 'cancelled' ),
	);
	$r = $S::by_service_and_location( $items );
	tzsem_assert_same( 5, $r['appointments'], 'segments: cancelled appointments are left out' );
	tzsem_assert_same( 3, $r['customers'], 'segments: customers are counted once by email, without case' );
	tzsem_assert_same( 1, $r['without_email'], 'segments: an appointment without email is counted as an appointment only' );
	tzsem_assert_same( array( 'key' => 'Boiler service', 'appointments' => 3, 'customers' => 2 ), $r['by_service'][0], 'segments: the busiest service comes first with distinct customers' );
	tzsem_assert_same( array( 'Boiler service', '', 'Drain clear' ), array_column( $r['by_service'], 'key' ), 'segments: most appointments first, ties ordered by name' );
	$loc = array();
	foreach ( $r['by_location'] as $row ) { $loc[ $row['key'] ] = $row; }
	tzsem_assert_same( 2, $loc['north']['appointments'], 'segments: north has two active appointments' );
	tzsem_assert_same( 1, $loc['north']['customers'], 'segments: the same customer twice at north is one customer' );
	tzsem_assert_same( 2, $loc['']['appointments'], 'segments: no location and a malformed location id both read as no location' );
	tzsem_assert( ! isset( $loc['../bad'] ), 'segments: a malformed location id is never used as a key' );
	$flat = json_encode( $r ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- unit suite runs without WordPress.
	tzsem_assert( false === strpos( (string) $flat, '@' ) && false === strpos( (string) $flat, 'Ann' ), 'segments: the result holds no email address or customer name' );
	tzsem_assert( true === $r['reconciled'], 'segments: service and location totals reconcile with the appointment count' );
	$none = $S::by_service_and_location( array() );
	tzsem_assert( 0 === $none['appointments'] && array() === $none['by_service'] && array() === $none['by_location'], 'segments: no items gives empty segments' );
	tzsem_throws( function () use ( $S ) { $S::by_service_and_location( array( 'x' ) ); }, 'segments: an item that is not an array throws' );
	tzsem_throws( function () use ( $S ) { $S::by_service_and_location( 'x' ); }, 'segments: input that is not a list throws' );
}

function tzsem_test_report_saved_view_set_changes() {
	$V    = 'TZSEM_Report_Saved_Views';
	$base = array( 'id' => 'v1', 'company_id' => '7', 'name' => 'May web', 'from' => '2026-05-01', 'to' => '2026-05-31', 'location_ids' => null, 'lead_sources' => array( 'web_form' ) );
	$set  = $V::upsert( '7', array(), $base );
	tzsem_assert_same( 1, count( $set ), 'views: upsert adds a new view' );
	$set = $V::upsert( '7', $set, array_merge( $base, array( 'id' => 'v2', 'name' => 'MAY WEB', 'to' => '2026-05-15' ) ) );
	tzsem_assert( 1 === count( $set ) && 'v1' === $set[0]['id'] && '2026-05-15' === $set[0]['to'], 'views: the same name without case replaces the filters and keeps the id' );
	$set = $V::upsert( '7', $set, array_merge( $base, array( 'id' => 'v3', 'name' => 'All June', 'from' => '2026-06-01', 'to' => '2026-06-30', 'lead_sources' => null ) ) );
	tzsem_assert_same( 2, count( $set ), 'views: a new name adds a second view' );
	tzsem_assert_same( 'All June', $V::find( $set, 'v3' )['name'], 'views: find returns the view by id' );
	tzsem_assert_same( null, $V::find( $set, 'nope' ), 'views: find returns null for an unknown id' );
	tzsem_assert_same( array( 'v3' ), array_column( $V::remove( '7', $set, 'v1' ), 'id' ), 'views: remove drops only that view' );
	tzsem_assert_same( 2, count( $V::remove( '7', $set, 'nope' ) ), 'views: removing an unknown id changes nothing' );
	tzsem_throws( function () use ( $V, $set, $base ) { $V::upsert( '8', $set, array_merge( $base, array( 'company_id' => '8' ) ) ); }, 'views: a set of another company is refused' );
	tzsem_throws( function () use ( $V, $base ) { $V::upsert( '7', array(), array_merge( $base, array( 'name' => '' ) ) ); }, 'views: an empty name is refused' );
	tzsem_throws( function () use ( $V, $base ) { $V::upsert( '7', array(), array_merge( $base, array( 'lead_sources' => array( 'carrier_pigeon' ) ) ) ); }, 'views: an unknown lead source is refused' );
	$full = array();
	for ( $i = 0; $i < $V::MAX_VIEWS; $i++ ) { $full[] = array_merge( $base, array( 'id' => 'f' . $i, 'name' => 'Full ' . $i ) ); }
	tzsem_throws( function () use ( $V, $full, $base ) { $V::upsert( '7', $full, array_merge( $base, array( 'id' => 'extra', 'name' => 'One more' ) ) ); }, 'views: a full set refuses one more view' );
	tzsem_assert_same( $V::MAX_VIEWS, count( $V::upsert( '7', $full, array_merge( $base, array( 'id' => 'extra', 'name' => 'full 3' ) ) ) ), 'views: a full set still lets an existing view be replaced' );
}

/** T8: permission isolation and data-scope checks on the source of each new report path. */
function tzsem_test_report_paths_permission_isolation() {
	$root     = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
	$admin    = (string) file_get_contents( $root . 'class-tzsem-booking-report-admin.php' );
	$outcomes = (string) file_get_contents( $root . 'class-tzsem-enquiry-outcomes.php' );
	$fn       = function ( $src, $name ) {
		$start = strpos( $src, 'function ' . $name . '(' );
		if ( false === $start ) { return ''; }
		$next = strpos( $src, "\n\t}\n", $start );
		return substr( $src, $start, false === $next ? 4000 : $next - $start );
	};

	// D3: the report and its saved views are for administrators only.
	tzsem_assert( false !== strpos( $admin, "const CAP  = 'manage_options';" ), 'report capability is still manage_options (administrators only)' );
	foreach ( array( 'save_view', 'delete_view', 'handle_save_view', 'handle_delete_view' ) as $name ) {
		tzsem_assert( false !== strpos( $fn( $admin, $name ), 'current_user_can( self::CAP )' ), "saved views: $name checks the administrator capability" );
	}
	tzsem_assert( false !== strpos( $fn( $admin, 'handle_save_view' ), 'check_admin_referer( self::VIEW_SAVE )' ), 'saved views: save verifies its nonce' );
	tzsem_assert( false !== strpos( $fn( $admin, 'handle_delete_view' ), 'check_admin_referer( self::VIEW_DELETE )' ), 'saved views: delete verifies its nonce' );
	tzsem_assert( false !== strpos( $fn( $admin, 'handle_save_view' ), 'self::require_post()' ) && false !== strpos( $fn( $admin, 'handle_delete_view' ), 'self::require_post()' ), 'saved views: changes are POST only' );
	tzsem_assert( false !== strpos( $admin, "const VIEWS_PREFIX = 'tzsem_report_views_';" ), 'saved views: stored per company under a prefix the uninstaller erases' );
	tzsem_assert( false !== strpos( $fn( $admin, 'save_view' ), 'TZSEM_Company_Read_Context::id()' ) && false !== strpos( $fn( $admin, 'delete_view' ), 'TZSEM_Company_Read_Context::id()' ), 'saved views: the company comes from the read context, never the form' );

	// D2: conversion and response read is company scoped, joins bookings of the same company only, and selects no contact fields.
	$read = $fn( $admin, 'enquiry_outcomes' );
	tzsem_assert( false !== strpos( $read, 'WHERE e.company_id = %d AND e.received_utc >= %s AND e.received_utc < %s' ), 'outcomes read is company scoped and bounded by the UTC window' );
	tzsem_assert( false !== strpos( $read, 'LEFT JOIN %i b ON b.id = e.booking_id AND b.company_id = e.company_id' ), 'outcomes read counts a link only to a booking of the same company' );
	tzsem_assert( false === strpos( $read, 'e.email' ) && false === strpos( $read, 'e.name' ) && false === strpos( $read, 'e.phone' ), 'outcomes read selects no name, email or phone' );

	// D2 writes: link and reply are company scoped, capability and nonce checked, POST only.
	foreach ( array( 'handle_link' => 'self::LINK_ACTION', 'handle_log_reply' => 'self::REPLY_ACTION' ) as $name => $nonce ) {
		$body = $fn( $outcomes, $name );
		tzsem_assert( false !== strpos( $body, 'current_user_can( self::CAP )' ), "enquiry outcome: $name checks the capability" );
		tzsem_assert( false !== strpos( $body, "check_admin_referer( $nonce, self::NONCE_FIELD )" ), "enquiry outcome: $name verifies its nonce" );
		tzsem_assert( false !== strpos( $body, 'self::require_post()' ), "enquiry outcome: $name is POST only" );
		tzsem_assert( false !== strpos( $body, 'TZSEM_Scoped_Store::company_id()' ), "enquiry outcome: $name takes the company from the request context" );
	}
	$link = $fn( $outcomes, 'link_booking' );
	tzsem_assert( false !== strpos( $link, "'SELECT COUNT(*) FROM %i WHERE id = %d AND company_id = %d', \$wpdb->prefix . TZSEM_Tables::BOOKINGS" ), 'link: the booking must belong to the same company' );
	tzsem_assert( false !== strpos( $link, "'SELECT COUNT(*) FROM %i WHERE id = %d AND company_id = %d', \$enquiries" ), 'link: the enquiry must belong to the same company' );
	tzsem_assert( false !== strpos( $link, "array( 'id' => \$enquiry_id, 'company_id' => \$company_id )" ), 'link: the update is limited to the company row' );
	tzsem_assert( false !== strpos( $fn( $outcomes, 'record_first_response' ), "WHERE id = %d AND company_id = %d AND (first_response_utc IS NULL OR CAST(first_response_utc AS CHAR) = '0000-00-00 00:00:00')" ), 'first reply: only the first reply is kept, within the company' );
	tzsem_assert( false !== strpos( $fn( $outcomes, 'maybe_upgrade' ), "current_user_can( 'manage_options' )" ), 'schema step runs only for an administrator' );
	tzsem_assert( false !== strpos( $outcomes, "const SCHEMA_OPTION  = 'tzsem_enquiry_outcomes_schema';" ), 'schema marker option starts with tzsem_, so uninstall erases it' );

	// D1: no payment store is invented; the screen says why no revenue is shown.
	tzsem_assert( false !== strpos( $admin, 'this plugin does not record payments or refunds' ), 'revenue: the screen says the plugin records no payments' );
	tzsem_assert( false === stripos( $admin . $outcomes, 'CREATE TABLE' ), 'revenue: no new payment table is created by the report' );

	// D4: segments come from the company-scoped booking read and render counts only.
	$seg = $fn( $admin, 'render_segments' );
	tzsem_assert( false !== strpos( $seg, 'TZSEM_Customer_Segments::by_service_and_location( $items )' ), 'segments: built from the company-scoped booking items' );
	tzsem_assert( false === strpos( $seg, "['email']" ) && false === strpos( $seg, "['customer']" ), 'segments: the screen prints no email or customer name' );
}

// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure.
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
