<?php
/**
 * Real-WordPress checks for the booking report additions of issue #365 (owner decisions D1 to D4 in issue #533,
 * 2026-12-13), and T8 permission isolation for each new path:
 * - schema step: the enquiry outcome columns are added for an administrator only;
 * - T2: explicit enquiry-to-booking links, refused across companies, and conversion counted from links to bookings that
 *   still exist;
 * - T3: the first logged reply is kept, a later one does not move it, and the median response is shown;
 * - T4: no revenue figure, with the plain note, because the plugin records no payments;
 * - T6: saved views and the lead source filter, for administrators only, kept per company;
 * - T7: customer segments by service and by location, counts only.
 *
 * Runs inside a disposable WordPress site, via WP-CLI:
 *   wp eval-file tests/runtime/report-outcomes-runtime-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail". No live service is called.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_ro'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzsem_ro_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_ro'][ $status ]++;
	echo esc_html( $status . ' report-outcomes: ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

$tzsem_ro_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array( 'class-tzsem-booking-report-admin.php', 'class-tzsem-enquiry-outcomes.php', 'class-tzsem-customer-segments.php', 'class-tzsem-report-saved-views.php' ) as $tzsem_ro_file ) {
	if ( ! is_readable( $tzsem_ro_inc . $tzsem_ro_file ) ) {
		tzsem_ro_ok( $tzsem_ro_file . ' readable', false, 'not found in the active plugin' );
		exit( 1 );
	}
	require_once $tzsem_ro_inc . $tzsem_ro_file;
}
require_once ABSPATH . 'wp-admin/includes/user.php';

/** Renders the report screen with the given query arguments and returns its HTML. */
function tzsem_ro_render( $args ) {
	$saved = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test input only.
	$_GET  = $args; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test input only.
	ob_start();
	TZSEM_Booking_Report_Admin::render();
	$html = (string) ob_get_clean();
	$_GET = $saved; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test input only.
	return $html;
}

wp_set_current_user( 1 );
global $wpdb;

$ro_company  = 1; // TZSEM_Local_Business::id() on a single-business site.
$ro_other    = 2;
$ro_forms    = $wpdb->prefix . 'tz_forms';
$ro_bookings = $wpdb->prefix . 'tz_bookings';
$ro_enq      = $wpdb->prefix . 'tz_enquiries';
$ro_from     = '2032-03-01';
$ro_to       = '2032-03-03';

// ---- Schema step: the outcome columns, added for an administrator only. -------------------------------------------
$ro_has = function ( $column ) use ( $wpdb, $ro_enq ) {
	return ! empty( $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $ro_enq, $column ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
};
tzsem_ro_ok( 'activation created the outcome columns', $ro_has( 'booking_id' ) && $ro_has( 'booking_linked_utc' ) && $ro_has( 'first_response_utc' ) );

// Simulate a site upgraded from a version without the columns.
foreach ( array( 'first_response_utc', 'booking_linked_utc', 'booking_id' ) as $ro_col ) {
	$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $ro_enq, $ro_col ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- test sets up an older schema on its disposable site.
}
delete_option( TZSEM_Enquiry_Outcomes::SCHEMA_OPTION );
$ro_sub_login = 'rt_ro_schema_' . wp_rand( 100000, 999999 );
$ro_sub       = wp_insert_user( array( 'user_login' => $ro_sub_login, 'user_pass' => wp_generate_password( 24, true, true ), 'user_email' => $ro_sub_login . '@example.test', 'role' => 'subscriber' ) );
wp_set_current_user( (int) $ro_sub );
TZSEM_Enquiry_Outcomes::maybe_upgrade();
tzsem_ro_ok( 'schema step does nothing for a subscriber', ! $ro_has( 'booking_id' ) && false === get_option( TZSEM_Enquiry_Outcomes::SCHEMA_OPTION ) );
wp_set_current_user( 1 );
if ( is_int( $ro_sub ) ) { wp_delete_user( $ro_sub ); }
TZSEM_Enquiry_Outcomes::maybe_upgrade();
tzsem_ro_ok( 'schema step adds the columns for an administrator', $ro_has( 'booking_id' ) && $ro_has( 'booking_linked_utc' ) && $ro_has( 'first_response_utc' ) );
tzsem_ro_ok( 'schema step records its version', TZSEM_Enquiry_Outcomes::SCHEMA_VERSION === get_option( TZSEM_Enquiry_Outcomes::SCHEMA_OPTION ) );
TZSEM_Enquiry_Outcomes::maybe_upgrade();
tzsem_ro_ok( 'schema step is safe to run again', TZSEM_Enquiry_Outcomes::available() );

// ---- Sample data: forms, bookings and enquiries for this company and another. -------------------------------------
$wpdb->insert( $ro_forms, array( 'company_id' => $ro_company, 'form_name' => 'RT outcomes form' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$ro_form = (int) $wpdb->insert_id;
$wpdb->insert( $ro_forms, array( 'company_id' => $ro_other, 'form_name' => 'RT outcomes other form' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$ro_form_other = (int) $wpdb->insert_id;
$ro_store = function ( $company, $form, $email, $extra, $apps ) use ( $wpdb, $ro_bookings ) {
	$posted = serialize( array_merge( array( 'apps' => $apps, 'name' => 'RT Outcome Customer', 'email' => $email ), $extra ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- stored in the plugin's own format.
	$wpdb->insert( $ro_bookings, array( 'formid' => $form, 'time' => '2032-02-20 10:00:00', 'ipaddr' => '127.0.0.1', 'notifyto' => $email, 'posted_data' => $posted, 'data' => 'RT', 'whoadded' => '1', 'company_id' => $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return (int) $wpdb->insert_id;
};
$ro_b1 = $ro_store( $ro_company, $ro_form, 'rt-outcome-a@example.test', array( 'location_id' => 'rt-north' ), array(
	array( 'date' => '2032-03-01', 'slot' => '09:00/10:00', 'service' => 'RT Seg Boiler', 'cancelled' => '' ),
	array( 'date' => '2032-03-02', 'slot' => '09:00/10:00', 'service' => 'RT Seg Boiler', 'cancelled' => '' ),
) );
$ro_b2 = $ro_store( $ro_company, $ro_form, 'rt-outcome-b@example.test', array(), array(
	array( 'date' => '2032-03-02', 'slot' => '11:00/12:00', 'service' => 'RT Seg Drain', 'cancelled' => '' ),
	array( 'date' => '2032-03-03', 'slot' => '11:00/12:00', 'service' => 'RT Seg Drain', 'cancelled' => 'Cancelled by customer' ),
) );
$ro_b3 = $ro_store( $ro_other, $ro_form_other, 'rt-outcome-other@example.test', array(), array(
	array( 'date' => '2032-03-02', 'slot' => '08:00/09:00', 'service' => 'RT Seg Other Company', 'cancelled' => '' ),
) );
tzsem_ro_ok( 'sample bookings stored', $ro_b1 > 0 && $ro_b2 > 0 && $ro_b3 > 0 && $ro_form > 0 && $ro_form_other > 0 );

$ro_enquiry = function ( $company, $source, $received ) use ( $wpdb, $ro_enq ) {
	$wpdb->insert( $ro_enq, array( 'company_id' => $company, 'source' => $source, 'received_utc' => $received, 'name' => 'RT Outcome Enquirer', 'email' => 'rt-outcome-enquirer@example.test', 'enquiry' => 'RT outcome enquiry', 'created' => $received, 'status' => 'new' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return (int) $wpdb->insert_id;
};
$ro_e1 = $ro_enquiry( $ro_company, 'website-form', '2032-03-01 09:00:00' );
$ro_e2 = $ro_enquiry( $ro_company, 'phone', '2032-03-02 10:00:00' );
$ro_e3 = $ro_enquiry( $ro_company, '', '2032-03-03 08:00:00' );
$ro_e4 = $ro_enquiry( $ro_other, 'phone', '2032-03-02 10:00:00' );
tzsem_ro_ok( 'sample enquiries stored', $ro_e1 > 0 && $ro_e2 > 0 && $ro_e3 > 0 && $ro_e4 > 0 );

// ---- T2: explicit links, company scoped. ---------------------------------------------------------------------------
tzsem_ro_ok( 'link an enquiry to a booking of the same company', true === TZSEM_Enquiry_Outcomes::link_booking( $ro_company, $ro_e1, (string) $ro_b1 ) );
$ro_err = TZSEM_Enquiry_Outcomes::link_booking( $ro_company, $ro_e2, (string) $ro_b3 );
tzsem_ro_ok( 'a booking of another company is refused', is_wp_error( $ro_err ) && 'tzsem_booking_not_found' === $ro_err->get_error_code() );
$ro_err = TZSEM_Enquiry_Outcomes::link_booking( $ro_company, $ro_e4, (string) $ro_b1 );
tzsem_ro_ok( 'an enquiry of another company is refused', is_wp_error( $ro_err ) && 'tzsem_not_found' === $ro_err->get_error_code() );
$ro_err = TZSEM_Enquiry_Outcomes::link_booking( $ro_company, $ro_e3, '12abc' );
tzsem_ro_ok( 'a booking id that is not a whole number is refused', is_wp_error( $ro_err ) && 'tzsem_bad_input' === $ro_err->get_error_code() );
TZSEM_Enquiry_Outcomes::link_booking( $ro_company, $ro_e3, (string) $ro_b2 );
tzsem_ro_ok( 'a link can be cleared with 0', true === TZSEM_Enquiry_Outcomes::link_booking( $ro_company, $ro_e3, '0' ) );
$ro_row = $wpdb->get_row( $wpdb->prepare( 'SELECT booking_id, booking_linked_utc FROM %i WHERE id = %d', $ro_enq, $ro_e3 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
tzsem_ro_ok( 'a cleared link stores no booking and no link time', is_array( $ro_row ) && 0 === (int) $ro_row['booking_id'] && null === $ro_row['booking_linked_utc'] );
$ro_row = $wpdb->get_row( $wpdb->prepare( 'SELECT booking_id FROM %i WHERE id = %d', $ro_enq, $ro_e4 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
tzsem_ro_ok( 'the other company enquiry is unchanged', is_array( $ro_row ) && 0 === (int) $ro_row['booking_id'] );

// ---- T3: first logged reply. --------------------------------------------------------------------------------------
tzsem_ro_ok( 'first reply is stored', true === TZSEM_Enquiry_Outcomes::record_first_response( $ro_company, $ro_e1, '2032-03-01 09:20:00' ) );
tzsem_ro_ok( 'a later reply does not move the first reply', false === TZSEM_Enquiry_Outcomes::record_first_response( $ro_company, $ro_e1, '2032-03-01 09:50:00' ) );
TZSEM_Enquiry_Outcomes::record_first_response( $ro_company, $ro_e2, '2032-03-02 10:40:00' );
tzsem_ro_ok( 'a reply cannot be logged on another company enquiry', false === TZSEM_Enquiry_Outcomes::record_first_response( $ro_company, $ro_e4, '2032-03-02 10:05:00' ) );
$ro_first = $wpdb->get_var( $wpdb->prepare( 'SELECT first_response_utc FROM %i WHERE id = %d', $ro_enq, $ro_e1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
tzsem_ro_ok( 'the stored first reply is the first one', '2032-03-01 09:20:00' === $ro_first );
$ro_first = $wpdb->get_var( $wpdb->prepare( 'SELECT first_response_utc FROM %i WHERE id = %d', $ro_enq, $ro_e4 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
tzsem_ro_ok( 'the other company enquiry has no reply time', null === $ro_first );

// ---- The report screen as administrator. ---------------------------------------------------------------------------
$ro_loc_option = TZSEM_Location_Store::LOCATIONS_PREFIX . $ro_company;
$ro_loc_before = get_option( $ro_loc_option, null );
$ro_log_option = TZSEM_Location_Store::LOG_PREFIX . $ro_company;
$ro_log_before = get_option( $ro_log_option, null );
TZSEM_Location_Store::add( (string) $ro_company, 1, array( 'id' => 'rt-north', 'name' => 'RT North Depot', 'timezone' => 'UTC' ), time() );
$ro_html = tzsem_ro_render( array( 'from' => $ro_from, 'to' => $ro_to ) );
tzsem_ro_ok( 'T2 conversion total: 3 enquiries, 1 booked, 33.3%', false !== strpos( $ro_html, '<tr><th>Total</th><th>3</th><th>1</th><th>33.3%</th></tr>' ) );
tzsem_ro_ok( 'T2 conversion by source: web form 1 of 1', false !== strpos( $ro_html, '<tr><td>Web form</td><td>1</td><td>1</td><td>100.0%</td></tr>' ) );
tzsem_ro_ok( 'T2 the other company enquiry is not counted', false !== strpos( $ro_html, '<tr><td>Phone</td><td>1</td><td>0</td><td>0.0%</td></tr>' ) );
tzsem_ro_ok( 'T3 median first reply is 30.0 minutes across 2 enquiries', false !== strpos( $ro_html, 'Median time to the first logged reply: 30.0 minutes, across 2 enquiries with a logged reply.' ) );
tzsem_ro_ok( 'T3 enquiries without a reply are counted', false !== strpos( $ro_html, '1 enquiries have no logged reply. 0 have a reply time earlier' ) );
tzsem_ro_ok( 'T4 no revenue figure, with the plain note', false !== strpos( $ro_html, 'No revenue figure is shown. Revenue counts settled payments recorded by this plugin, less refunds, and this plugin does not record payments or refunds.' ) );
tzsem_ro_ok( 'T7 segment by service: boiler has 1 customer and 2 appointments', false !== strpos( $ro_html, '<tr><td>RT Seg Boiler</td><td>1</td><td>2</td></tr>' ) );
tzsem_ro_ok( 'T7 segment by service: the cancelled drain appointment is left out', false !== strpos( $ro_html, '<tr><td>RT Seg Drain</td><td>1</td><td>1</td></tr>' ) );
tzsem_ro_ok( 'T7 segment by location shows the registered location name', false !== strpos( $ro_html, '<tr><td>RT North Depot</td><td>1</td><td>2</td></tr>' ) );
tzsem_ro_ok( 'T7 a booking with no location is counted under No location', false !== strpos( $ro_html, '<tr><td>No location</td><td>1</td><td>1</td></tr>' ) );
tzsem_ro_ok( 'T7 the other company booking is not in any segment', false === strpos( $ro_html, 'RT Seg Other Company' ) );
tzsem_ro_ok( 'the screen shows no customer or enquirer name or email', false === strpos( $ro_html, 'rt-outcome-' ) && false === strpos( $ro_html, 'RT Outcome Customer' ) && false === strpos( $ro_html, 'RT Outcome Enquirer' ) );

// A link counts only while the booking still exists.
$wpdb->delete( $ro_bookings, array( 'id' => $ro_b1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$ro_html_gone = tzsem_ro_render( array( 'from' => $ro_from, 'to' => $ro_to ) );
tzsem_ro_ok( 'T2 a link to a deleted booking is not counted as booked', false !== strpos( $ro_html_gone, '<tr><th>Total</th><th>3</th><th>0</th><th>0.0%</th></tr>' ) );

// ---- T6: lead source filter and saved views. -----------------------------------------------------------------------
$ro_phone = tzsem_ro_render( array( 'from' => $ro_from, 'to' => $ro_to, 'sources' => array( 'phone' ) ) );
tzsem_ro_ok( 'T6 the lead source filter keeps only phone in the conversion table', false !== strpos( $ro_phone, '<tr><th>Total</th><th>1</th><th>0</th><th>0.0%</th></tr>' ) && false === strpos( $ro_phone, '<td>Web form</td><td>1</td>' ) );
tzsem_ro_ok( 'T6 an unknown lead source in the request is ignored', false !== strpos( tzsem_ro_render( array( 'from' => $ro_from, 'to' => $ro_to, 'sources' => array( 'telepathy' ) ) ), '<tr><th>Total</th><th>3</th>' ) );

$ro_views_option = TZSEM_Booking_Report_Admin::views_option( $ro_company );
$ro_views_before = get_option( $ro_views_option, null );
delete_option( $ro_views_option );
$ro_view_id = TZSEM_Booking_Report_Admin::save_view( 'RT March phone', $ro_from, $ro_to, array( 'phone' ) );
tzsem_ro_ok( 'T6 an administrator saves a view', is_string( $ro_view_id ) && '' !== $ro_view_id );
$ro_views = TZSEM_Booking_Report_Admin::saved_views( $ro_company );
tzsem_ro_ok( 'T6 the saved view keeps its filters', 1 === count( $ro_views ) && array( 'phone' ) === $ro_views[0]['lead_sources'] && $ro_from === $ro_views[0]['from'] );
$ro_again = TZSEM_Booking_Report_Admin::save_view( 'rt march PHONE', $ro_from, '2032-03-02', array( 'phone' ) );
$ro_views = TZSEM_Booking_Report_Admin::saved_views( $ro_company );
tzsem_ro_ok( 'T6 saving with the same name replaces the view and keeps its id', $ro_again === $ro_view_id && 1 === count( $ro_views ) && '2032-03-02' === $ro_views[0]['to'] );
$ro_view_html = tzsem_ro_render( array( 'view' => (string) $ro_view_id ) );
tzsem_ro_ok( 'T6 opening the saved view applies its dates and sources', false !== strpos( $ro_view_html, 'Saved view: rt march PHONE' ) && false !== strpos( $ro_view_html, '<tr><th>Total</th><th>1</th><th>0</th><th>0.0%</th></tr>' ) );
tzsem_ro_ok( 'T6 an unknown view id falls back with a notice', false !== strpos( tzsem_ro_render( array( 'view' => 'nosuchview' ) ), 'That saved view was not found' ) );
tzsem_ro_ok( 'T6 a view with a bad name is refused', is_wp_error( TZSEM_Booking_Report_Admin::save_view( str_repeat( 'x', 81 ), $ro_from, $ro_to, null ) ) );

// Views are kept per company: another company's views are never read for this one.
$ro_other_option = TZSEM_Booking_Report_Admin::views_option( $ro_other );
$ro_other_before = get_option( $ro_other_option, null );
update_option( $ro_other_option, array( array( 'id' => 'othercoview', 'company_id' => (string) $ro_other, 'name' => 'RT other company view', 'from' => $ro_from, 'to' => $ro_to, 'location_ids' => null, 'lead_sources' => null ) ), false );
tzsem_ro_ok( 'T6 another company view is not listed for this company', null === TZSEM_Report_Saved_Views::find( TZSEM_Booking_Report_Admin::saved_views( $ro_company ), 'othercoview' ) );
tzsem_ro_ok( 'T6 another company view id does not open on this company', false !== strpos( tzsem_ro_render( array( 'view' => 'othercoview' ) ), 'That saved view was not found' ) );
$ro_stored = get_option( $ro_views_option );
update_option( $ro_views_option, array_merge( (array) $ro_stored, get_option( $ro_other_option ) ), false );
tzsem_ro_ok( 'T6 a stored set holding another company view is not used at all', array() === TZSEM_Booking_Report_Admin::saved_views( $ro_company ) );
update_option( $ro_views_option, $ro_stored, false );

// T8 permission isolation: editors and subscribers see nothing and change nothing.
foreach ( array( 'editor', 'subscriber' ) as $ro_role ) {
	$ro_login = 'rt_ro_' . $ro_role . '_' . wp_rand( 100000, 999999 );
	$ro_uid   = wp_insert_user( array( 'user_login' => $ro_login, 'user_pass' => wp_generate_password( 24, true, true ), 'user_email' => $ro_login . '@example.test', 'role' => $ro_role ) );
	if ( ! is_int( $ro_uid ) || $ro_uid < 1 ) {
		tzsem_ro_ok( 'temporary ' . $ro_role . ' user created', false, 'wp_insert_user failed' );
		continue;
	}
	wp_set_current_user( $ro_uid );
	$ro_before = get_option( $ro_views_option );
	tzsem_ro_ok( 'T8 ' . $ro_role . ' sees no report', '' === tzsem_ro_render( array( 'from' => $ro_from, 'to' => $ro_to ) ) );
	tzsem_ro_ok( 'T8 ' . $ro_role . ' sees no saved view', '' === tzsem_ro_render( array( 'view' => (string) $ro_view_id ) ) );
	$ro_save = TZSEM_Booking_Report_Admin::save_view( 'RT sneaky view', $ro_from, $ro_to, null );
	tzsem_ro_ok( 'T8 ' . $ro_role . ' cannot save a view', is_wp_error( $ro_save ) && 'forbidden' === $ro_save->get_error_code() );
	$ro_del = TZSEM_Booking_Report_Admin::delete_view( (string) $ro_view_id );
	tzsem_ro_ok( 'T8 ' . $ro_role . ' cannot delete a view', is_wp_error( $ro_del ) && 'forbidden' === $ro_del->get_error_code() );
	tzsem_ro_ok( 'T8 ' . $ro_role . ' leaves the stored views unchanged', get_option( $ro_views_option ) === $ro_before );
	tzsem_ro_ok( 'T8 ' . $ro_role . ' does not hold the report capability', ! current_user_can( TZSEM_Booking_Report_Admin::CAP ) );
	if ( 'subscriber' === $ro_role ) {
		tzsem_ro_ok( 'T8 subscriber cannot link bookings or log replies', ! current_user_can( TZSEM_Enquiry_Outcomes::CAP ) );
	}
	wp_set_current_user( 1 );
	wp_delete_user( $ro_uid );
}

tzsem_ro_ok( 'T6 an administrator deletes a view', true === TZSEM_Booking_Report_Admin::delete_view( (string) $ro_view_id ) && array() === TZSEM_Booking_Report_Admin::saved_views( $ro_company ) );

// ---- Clean up. ------------------------------------------------------------------------------------------------------
foreach ( array( $ro_b1, $ro_b2, $ro_b3 ) as $ro_id ) {
	if ( $ro_id > 0 ) { $wpdb->delete( $ro_bookings, array( 'id' => $ro_id ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
foreach ( array( $ro_form, $ro_form_other ) as $ro_id ) {
	if ( $ro_id > 0 ) { $wpdb->delete( $ro_forms, array( 'id' => $ro_id ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
foreach ( array( $ro_e1, $ro_e2, $ro_e3, $ro_e4 ) as $ro_id ) {
	if ( $ro_id > 0 ) { $wpdb->delete( $ro_enq, array( 'id' => $ro_id ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
if ( null === $ro_loc_before ) { delete_option( $ro_loc_option ); } else { update_option( $ro_loc_option, $ro_loc_before, false ); }
if ( null === $ro_views_before ) { delete_option( $ro_views_option ); } else { update_option( $ro_views_option, $ro_views_before, false ); }
if ( null === $ro_other_before ) { delete_option( $ro_other_option ); } else { update_option( $ro_other_option, $ro_other_before, false ); }
if ( null === $ro_log_before ) { delete_option( $ro_log_option ); } else { update_option( $ro_log_option, $ro_log_before, false ); }

echo 'Summary (report-outcomes-runtime): ' . (int) $GLOBALS['tzsem_ro']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_ro']['FAIL'] . " failed\n";
exit( (int) $GLOBALS['tzsem_ro']['FAIL'] > 0 ? 1 : 0 );
