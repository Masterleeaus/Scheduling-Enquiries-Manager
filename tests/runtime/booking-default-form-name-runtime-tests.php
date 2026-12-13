<?php
/**
 * Real-WordPress checks for the default booking form (issue #299).
 *
 * The default form used to ask only for an appointment and an email, so bookings had no customer name. The default
 * template now has a required "Name" field and an optional "Phone" field. These checks cover:
 *   1. the default template contains the fields with the right types and required flags;
 *   2. the server-side customer check refuses a booking without a name and accepts name + email;
 *   3. a booking stored through the public create path keeps the name and phone, and the bookings list reads the name.
 *
 * Scope: checks 1-3 run the same validation, create and read-back code the public form uses. They do not send an HTTP
 * POST through the form handler (tzsem_main_class process path), so the HTTP submission itself is not proven by this file.
 *
 * Runs inside a disposable WordPress site, via WP-CLI:
 *   wp eval-file tests/runtime/booking-default-form-name-runtime-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail". No live service is called.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_bn'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzsem_bn_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_bn'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

global $wpdb;

// 1. Default template.
$tzsem_bn_form = defined( 'TZSEM_BOOK_DEFAULT_form_structure' ) ? json_decode( TZSEM_BOOK_DEFAULT_form_structure ) : null;
$tzsem_bn_ok   = is_array( $tzsem_bn_form ) && isset( $tzsem_bn_form[0] ) && is_array( $tzsem_bn_form[0] );
tzsem_bn_ok( 'default-form: template decodes to a field list', $tzsem_bn_ok );
if ( ! $tzsem_bn_ok ) { exit( 1 ); }

$tzsem_bn_items = array();
foreach ( $tzsem_bn_form[0] as $tzsem_bn_item ) {
	if ( isset( $tzsem_bn_item->name ) ) { $tzsem_bn_items[ $tzsem_bn_item->name ] = $tzsem_bn_item; }
}

$tzsem_bn_name = $tzsem_bn_items['name'] ?? null;
tzsem_bn_ok( 'default-form: name field exists as a text field, required', $tzsem_bn_name && 'ftext' === $tzsem_bn_name->ftype && true === $tzsem_bn_name->required && 'Name' === $tzsem_bn_name->title );

$tzsem_bn_phone = $tzsem_bn_items['phone'] ?? null;
tzsem_bn_ok( 'default-form: phone field exists as a text field, optional', $tzsem_bn_phone && 'ftext' === $tzsem_bn_phone->ftype && false === $tzsem_bn_phone->required && 'Phone' === $tzsem_bn_phone->title );

$tzsem_bn_email = $tzsem_bn_items['email'] ?? null;
tzsem_bn_ok( 'default-form: email field kept and required', $tzsem_bn_email && 'femail' === $tzsem_bn_email->ftype && true === $tzsem_bn_email->required );

// 2. Server-side customer checks, built the same way the public submission builds them.
$tzsem_bn_check_file = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-customer-field-check.php';
if ( ! class_exists( 'TZSEM_Customer_Field_Check' ) ) { require_once $tzsem_bn_check_file; }

$tzsem_bn_build = function ( array $posted ) use ( $tzsem_bn_form ) {
	$fields = array();
	foreach ( $tzsem_bn_form[0] as $item ) {
		if ( 'fapp' === $item->ftype ) { continue; }
		$fields[] = array(
			'ftype'    => $item->ftype,
			'name'     => (string) $item->name,
			'title'    => (string) $item->title,
			'required' => TZSEM_Customer_Field_Check::is_required( $item ),
			'value'    => (string) ( $posted[ $item->name ] ?? '' ),
		);
	}
	return $fields;
};

$tzsem_bn_no_name = TZSEM_Customer_Field_Check::first_error( $tzsem_bn_build( array( 'email' => 'visitor@example.test' ) ) );
tzsem_bn_ok( 'public check: booking without a name is refused', 'Please enter Name.' === $tzsem_bn_no_name, 'got: ' . $tzsem_bn_no_name );

$tzsem_bn_ok_pair = TZSEM_Customer_Field_Check::first_error( $tzsem_bn_build( array( 'name' => 'Runtime Name', 'email' => 'visitor@example.test' ) ) );
tzsem_bn_ok( 'public check: name and email alone are accepted', '' === $tzsem_bn_ok_pair, 'got: ' . $tzsem_bn_ok_pair );

$tzsem_bn_markup = TZSEM_Customer_Field_Check::first_error( $tzsem_bn_build( array( 'name' => '<b>x</b>', 'email' => 'visitor@example.test' ) ) );
tzsem_bn_ok( 'public check: markup in the name is refused', '' !== $tzsem_bn_markup );

// 3. Store a booking shaped like a public submission (name + phone + email, no other customer fields) through the same
//    transactional create path the public form uses, then read it back the way the bookings list reads it.
foreach ( array( 'class-tzsem-intake-mode.php', 'class-tzsem-final-booking-write.php', 'class-tzsem-transaction-storage.php', 'class-tzsem-booking-create-transaction.php' ) as $tzsem_bn_inc ) {
	require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/' . $tzsem_bn_inc;
}
$tzsem_bn_table = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$tzsem_bn_date  = gmdate( 'Y-m-d', strtotime( '+30 days' ) );
$tzsem_bn_params = array(
	'apps'  => array( array( 'id' => 1, 'service' => '[all services]', 'date' => $tzsem_bn_date, 'slot' => '10:30/11:30', 'cancelled' => '', 'duration' => 60, 'price' => 0, 'quant' => 0 ) ),
	'name'  => 'Runtime Name',
	'phone' => '+61 400 000 000',
	'email' => 'visitor@example.test',
	'formid' => 1,
);
$tzsem_bn_created = TZSEM_Booking_Create_Transaction::create(
	$wpdb,
	1,
	array(
		'formid'      => 1,
		'time'        => current_time( 'mysql' ),
		'ipaddr'      => '127.0.0.1',
		'notifyto'    => 'visitor@example.test',
		'data'        => 'runtime-test-299',
		'posted_data' => serialize( $tzsem_bn_params ),
		'whoadded'    => '0',
	),
	$tzsem_bn_params,
	TZSEM_Intake_Mode::MODE_INSTANT
);
$tzsem_bn_id = 'success' === ( $tzsem_bn_created['status'] ?? '' ) ? (int) $tzsem_bn_created['id'] : 0;
tzsem_bn_ok( 'stored row: booking created through the public create path', $tzsem_bn_id > 0, 'status: ' . ( $tzsem_bn_created['status'] ?? 'none' ) );

if ( $tzsem_bn_id > 0 ) {
	$tzsem_bn_raw     = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id = %d', $tzsem_bn_table, $tzsem_bn_id ) );
	$tzsem_bn_decoded = TZSEM_Stored_Data::decode_booking( $tzsem_bn_raw );
	tzsem_bn_ok( 'stored row: name is kept in the stored booking', is_array( $tzsem_bn_decoded ) && 'Runtime Name' === ( $tzsem_bn_decoded['name'] ?? '' ) );
	tzsem_bn_ok( 'stored row: phone is kept in the stored booking', is_array( $tzsem_bn_decoded ) && '+61 400 000 000' === ( $tzsem_bn_decoded['phone'] ?? '' ) );

	$tzsem_bn_items_list = is_array( $tzsem_bn_decoded )
		? TZSEM_Booking_View::items_from_booking( $tzsem_bn_id, 1, '', 'visitor@example.test', $tzsem_bn_decoded, gmdate( 'Y-m-d' ), gmdate( 'Y-m-d', strtotime( '+60 days' ) ) )
		: array();
	$tzsem_bn_customer   = $tzsem_bn_items_list[0]['customer'] ?? '';
	tzsem_bn_ok( 'bookings list: customer column shows the name, not the email', 'Runtime Name' === $tzsem_bn_customer, 'got: ' . $tzsem_bn_customer );

	$wpdb->delete( $tzsem_bn_table, array( 'id' => $tzsem_bn_id ), array( '%d' ) );
}

echo 'SUMMARY PASS=' . (int) $GLOBALS['tzsem_bn']['PASS'] . ' FAIL=' . (int) $GLOBALS['tzsem_bn']['FAIL'] . "\n";
