<?php
/**
 * Booking outcomes become local Smart Tasks (issue #580, box 2), on an installed site with the real tables.
 * A booking saved as approved, a status change to cancelled, a move to a new time and a reminder the mail system
 * accepted each add one row to the Smart Task table, read back from the booking's own row. Repeats add nothing,
 * a hook whose status the booking does not have adds nothing, and a booking on a calendar the company does not own
 * adds nothing. The dispatcher then keeps every row on this site, and nothing is sent off the site.
 *   wp eval-file tests/runtime/booking-outcome-tasks-wp-tests.php --user=1
 * Output: PASS/FAIL lines and a summary; exits normally so the CI step gates on the log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_bo'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_bo_check( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_bo'][ $ok ? 'PASS' : 'FAIL' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}
function tzsem_bo_summary() {
	echo 'Summary (booking-outcome-tasks-wp): ' . $GLOBALS['tzsem_bo']['PASS'] . ' passed, ' . $GLOBALS['tzsem_bo']['FAIL'] . " failed\n";
}

foreach ( array( 'TZSEM_Booking_Outcome_Tasks', 'TZSEM_Smart_Task_Outbox', 'TZSEM_Scoped_Store', 'TZSEM_Tables' ) as $bo_class ) {
	if ( ! class_exists( $bo_class ) ) {
		tzsem_bo_check( 'harness: ' . $bo_class . ' is loaded', false );
		tzsem_bo_summary();
		return;
	}
}

global $wpdb, $tzsem_plugin;
wp_set_current_user( 1 );
$bo_form    = 1;
$bo_company = (int) TZSEM_Scoped_Store::company_for_form( $bo_form );
tzsem_bo_check( 'B0 calendar 1 has an owning company and the Smart Task table exists', $bo_company > 0 && TZSEM_Smart_Task_Outbox::installed(), 'company=' . $bo_company );
if ( $bo_company < 1 || ! TZSEM_Smart_Task_Outbox::installed() ) {
	tzsem_bo_summary();
	return;
}

// Any outside request is a failure: record it and refuse it. Mail is answered locally so no message leaves the site.
$bo_outside = array();
$bo_http    = static function ( $pre, $args, $url ) use ( &$bo_outside ) {
	$bo_outside[] = (string) $url;
	return new WP_Error( 'tzsem_bo_blocked', 'blocked by the booking outcome test' );
};
$bo_mail = static function () { return true; };
add_filter( 'pre_http_request', $bo_http, PHP_INT_MAX, 3 );
add_filter( 'pre_wp_mail', $bo_mail, PHP_INT_MAX );

$bo_bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$bo_outbox   = TZSEM_Smart_Task_Outbox::table();
$bo_run      = substr( md5( uniqid( '', true ) ), 0, 10 );
$bo_ids      = array();

$bo_booking = static function ( $form, $status, $date ) use ( $wpdb, $bo_bookings, $bo_company, $bo_run, &$bo_ids ) {
	$email = 'outcome-' . $bo_run . '@example.test';
	$data  = array( 'email' => $email, 'formname' => 'Outcome test', 'apps' => array(
		array( 'id' => 1, 'sid' => '0', 'service' => 'Regular clean', 'date' => $date, 'slot' => '09:00 - 10:00', 'cancelled' => $status, 'quant' => 1 ),
	) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture row in the plugin's own table.
	$wpdb->insert( $bo_bookings, array( 'formid' => $form, 'time' => current_time( 'mysql' ), 'ipaddr' => '203.0.113.9', 'notifyto' => $email,
		'posted_data' => serialize( $data ), 'data' => 'Outcome test ' . $bo_run, 'whoadded' => '1', 'company_id' => $bo_company ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the plugin's own stored format.
	$id       = (int) $wpdb->insert_id;
	$bo_ids[] = $id;
	return $id;
};
$bo_move = static function ( $id, $date ) use ( $wpdb, $bo_bookings ) {
	$data = TZSEM_Stored_Data::decode_booking( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $bo_bookings, $id ) ) );
	$data['apps'][0]['date'] = $date;
	$wpdb->update( $bo_bookings, array( 'posted_data' => serialize( $data ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the plugin's own stored format.
};
$bo_rows = static function ( $id, $type = '' ) use ( $wpdb, $bo_outbox, $bo_company ) {
	$like = $wpdb->esc_like( 'booking:' ) . '%' . $wpdb->esc_like( ':' . $id ) . '%';
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT task_type, task_key, state FROM %i WHERE company_id=%d AND task_key LIKE %s', $bo_outbox, $bo_company, $like ), ARRAY_A );
	$out  = array();
	foreach ( (array) $rows as $row ) {
		// Match the booking id as a whole part of the key, not a prefix of a longer id.
		$parts = explode( ':', (string) $row['task_key'] );
		if ( ! isset( $parts[2] ) || (string) $id !== $parts[2] ) { continue; }
		if ( '' === $type || $type === $row['task_type'] ) { $out[] = $row; }
	}
	return $out;
};

/* ---- The listeners are registered on the plugin's own hooks ---- */
tzsem_bo_check( 'B1 booking outcomes listen on the save, status and move hooks',
	false !== has_action( 'tzsem_process_data', array( 'TZSEM_Booking_Outcome_Tasks', 'on_booking_saved' ) ) &&
	false !== has_action( 'tzsem_update_status', array( 'TZSEM_Booking_Outcome_Tasks', 'on_status' ) ) &&
	false !== has_action( 'tzsem_booking_time_changed', array( 'TZSEM_Booking_Outcome_Tasks', 'on_time_changed' ) ) );
$bo_addon = (string) file_get_contents( WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/addons/messaging/reminder.addon.php' );
tzsem_bo_check( 'B2 the reminder add-on records a reminder only after the mail system accepted it',
	(bool) preg_match( '/if \( \$sent && class_exists\( \'TZSEM_Booking_Outcome_Tasks\' \) \) \{\s*TZSEM_Booking_Outcome_Tasks::reminder_delivered\(/', $bo_addon ) );

/* ---- Confirmed ---- */
$bo_a = $bo_booking( $bo_form, '', '2031-03-03' );
TZSEM_Booking_Outcome_Tasks::on_booking_saved( array( 'itemnumber' => $bo_a, 'formid' => $bo_form ) );
TZSEM_Booking_Outcome_Tasks::on_booking_saved( array( 'itemnumber' => $bo_a, 'formid' => $bo_form ) );
do_action( 'tzsem_update_status', $bo_a, '' );
tzsem_bo_check( 'B3 a booking saved as approved is one confirmed Smart Task, however often it is reported', 1 === count( $bo_rows( $bo_a, 'booking.confirmed' ) ), wp_json_encode( $bo_rows( $bo_a ) ) );

$bo_p = $bo_booking( $bo_form, 'Pending', '2031-03-04' );
TZSEM_Booking_Outcome_Tasks::on_booking_saved( array( 'itemnumber' => $bo_p, 'formid' => $bo_form ) );
do_action( 'tzsem_update_status', $bo_p, 'Cancelled' );
do_action( 'tzsem_update_status', $bo_p, '' );
tzsem_bo_check( 'B4 a pending booking records nothing, even when a hook says it was approved or cancelled', array() === $bo_rows( $bo_p ), wp_json_encode( $bo_rows( $bo_p ) ) );

/* ---- Cancelled, through the plugin's own status change ---- */
$bo_changed = is_object( $tzsem_plugin ) && method_exists( $tzsem_plugin, 'update_status' ) ? $tzsem_plugin->update_status( $bo_a, 'Cancelled', '-1', $bo_company ) : false;
tzsem_bo_check( 'B5 cancelling the booking through the plugin records one cancelled Smart Task', true === $bo_changed && 1 === count( $bo_rows( $bo_a, 'booking.cancelled' ) ), 'changed=' . var_export( $bo_changed, true ) );
$tzsem_plugin->update_status( $bo_a, 'Cancelled by customer', '-1', $bo_company );
tzsem_bo_check( 'B6 a second cancellation of the same booking adds nothing', 1 === count( $bo_rows( $bo_a, 'booking.cancelled' ) ) );
do_action( 'tzsem_update_status', $bo_a, 'Rejected' );
tzsem_bo_check( 'B7 other statuses are not booking outcomes', 2 === count( $bo_rows( $bo_a ) ), wp_json_encode( $bo_rows( $bo_a ) ) );

/* ---- Rescheduled ---- */
$bo_r = $bo_booking( $bo_form, '', '2031-04-01' );
$bo_move( $bo_r, '2031-04-08' );
do_action( 'tzsem_booking_time_changed', $bo_r, $bo_form, $bo_company );
do_action( 'tzsem_booking_time_changed', $bo_r, $bo_form, $bo_company );
tzsem_bo_check( 'B8 a move to a new time is one rescheduled Smart Task, and the same move twice adds nothing', 1 === count( $bo_rows( $bo_r, 'booking.rescheduled' ) ) );
$bo_move( $bo_r, '2031-04-15' );
do_action( 'tzsem_booking_time_changed', $bo_r, $bo_form, $bo_company );
tzsem_bo_check( 'B9 a second move to another time is a second rescheduled Smart Task', 2 === count( $bo_rows( $bo_r, 'booking.rescheduled' ) ) );
do_action( 'tzsem_booking_time_changed', $bo_r, $bo_form, $bo_company + 1000 );
do_action( 'tzsem_booking_time_changed', $bo_r, $bo_form + 1000, $bo_company );
$bo_move( $bo_r, '2031-04-22' );
do_action( 'tzsem_booking_time_changed', $bo_r, $bo_form, $bo_company + 1000 );
tzsem_bo_check( 'B10 a move reported with the wrong company or calendar records nothing', 2 === count( $bo_rows( $bo_r, 'booking.rescheduled' ) ) );

/* ---- Reminder delivered ---- */
TZSEM_Booking_Outcome_Tasks::reminder_delivered( $bo_r, 0, $bo_company );
TZSEM_Booking_Outcome_Tasks::reminder_delivered( $bo_r, 0, $bo_company );
tzsem_bo_check( 'B11 an accepted reminder is one reminder Smart Task per appointment and time', 1 === count( $bo_rows( $bo_r, 'booking.reminder_delivered' ) ) );
TZSEM_Booking_Outcome_Tasks::reminder_delivered( $bo_r, 4, $bo_company );
TZSEM_Booking_Outcome_Tasks::reminder_delivered( $bo_r, 0, $bo_company + 1000 );
tzsem_bo_check( 'B12 a reminder for an appointment the booking lacks, or for another company, records nothing', 1 === count( $bo_rows( $bo_r, 'booking.reminder_delivered' ) ) );

/* ---- A booking with no owned calendar ---- */
$bo_x = $bo_booking( 0, '', '2031-05-01' );
TZSEM_Booking_Outcome_Tasks::on_booking_saved( array( 'itemnumber' => $bo_x, 'formid' => 0 ) );
do_action( 'tzsem_update_status', $bo_x, '' );
TZSEM_Booking_Outcome_Tasks::reminder_delivered( $bo_x, 0, $bo_company );
tzsem_bo_check( 'B13 a booking whose calendar the company does not own records nothing', array() === $bo_rows( $bo_x ) );

/* ---- The dispatcher keeps every row on this site ---- */
TZSEM_Smart_Task_Outbox::dispatch( 50 );
$bo_states = array();
foreach ( array( $bo_a, $bo_r ) as $bo_id ) {
	foreach ( $bo_rows( $bo_id ) as $bo_row ) { $bo_states[] = $bo_row['task_type'] . '=' . $bo_row['state']; }
}
$bo_local = array() !== $bo_states && array() === array_filter( $bo_states, static function ( $s ) { return '=local' !== substr( $s, -6 ); } );
tzsem_bo_check( 'B14 on Free every booking outcome is kept as a local record', $bo_local, implode( ',', $bo_states ) );
tzsem_bo_check( 'B15 nothing was sent off the site', array() === $bo_outside, implode( ' ', $bo_outside ) );

/* ---- Clean up the fixture rows ---- */
foreach ( $bo_ids as $bo_id ) {
	foreach ( $bo_rows( $bo_id ) as $bo_row ) {
		$wpdb->delete( $bo_outbox, array( 'company_id' => $bo_company, 'task_key' => $bo_row['task_key'] ) );
	}
	$wpdb->delete( $bo_bookings, array( 'id' => $bo_id ) );
}
remove_filter( 'pre_http_request', $bo_http, PHP_INT_MAX );
remove_filter( 'pre_wp_mail', $bo_mail, PHP_INT_MAX );
tzsem_bo_summary();
