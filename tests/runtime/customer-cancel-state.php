<?php
/**
 * Helper for customer-cancel-http-tests.sh (issue #334, B13). Runs inside WordPress via WP-CLI:
 *   TZSEM_B13_MODE=setup   wp eval-file tests/runtime/customer-cancel-state.php --user=1
 *   TZSEM_B13_MODE=state   TZSEM_B13_ID=<id> ... (prints the booking state and outbox rows)
 *   TZSEM_B13_MODE=dispatch (runs the customer event outbox once, then prints the counts)
 * Setup prints KEY=value lines for the shell script. It sends no mail: wp_mail is captured by a filter.
 * Driven by tests/runtime/customer-cancel-http-tests.sh. Not shipped in the plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

global $wpdb;
$mode    = (string) getenv( 'TZSEM_B13_MODE' );
$company = (int) TZSEM_Scoped_Store::company_id();
$table   = $wpdb->prefix . TZSEM_Bookings::TABLE;
$outbox  = $wpdb->prefix . TZSEM_Customer_Event_Outbox::TABLE;

// Capture every wp_mail call instead of sending it. The count shows whether a customer message was produced.
$GLOBALS['tzsem_b13_mail'] = array();
add_filter( 'pre_wp_mail', static function ( $null, $atts ) {
	$GLOBALS['tzsem_b13_mail'][] = isset( $atts['to'] ) ? ( is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'] ) : '';
	return true;
}, 10, 2 );

if ( 'setup' === $mode ) {
	$form  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE company_id=%d ORDER BY id LIMIT 1', $wpdb->prefix . TZSEM_Tables::FORMS, $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup lookup
	$email = 'b13-' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '@example.test';
	$when  = gmdate( 'Y-m-d', strtotime( '+30 days' ) );
	$data  = array( 'name' => 'B13 Customer', 'email' => $email, 'apps' => array( array( 'date' => $when, 'slot' => '', 'service' => 'Visit', 'cancelled' => '' ) ) );
	$wpdb->insert( $table, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture row
		'formid' => $form, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1', 'notifyto' => $email,
		'posted_data' => serialize( $data ), 'data' => 'B13 CUSTOMER', 'whoadded' => '1', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the plugin's own stored format
	) );
	$id  = (int) $wpdb->insert_id;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, formid, notifyto, posted_data, data FROM %i WHERE id=%d', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture read
	$expires = TZSEM_Customer_Cancellation::new_expiry();
	$token   = TZSEM_Customer_Cancellation::create_token( $id, $email, wp_salt( 'auth' ), TZSEM_Customer_Cancellation::row_version( $row ), $expires );
	echo 'TZSEM_B13_ID=' . $id . "\n";
	echo 'TZSEM_B13_TOKEN=' . $token . "\n";
	echo 'TZSEM_B13_EXPIRES=' . $expires . "\n";
	echo 'TZSEM_B13_EMAIL=' . $email . "\n";
	echo 'TZSEM_B13_FORM=' . $form . "\n";
	echo 'TZSEM_B13_COMPANY=' . $company . "\n";
	exit( 0 );
}

$id = (int) getenv( 'TZSEM_B13_ID' );

if ( 'state' === $mode ) {
	$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
	$data = is_object( $row ) ? TZSEM_Stored_Data::decode_booking( (string) $row->posted_data ) : null;
	$cancelled = is_array( $data ) && ! empty( $data['apps'] ) && 'Cancelled by customer' === ( $data['apps'][0]['cancelled'] ?? '' );
	$events = $wpdb->get_results( $wpdb->prepare( 'SELECT event_type, state FROM %i WHERE booking_id=%d AND event_type=%s', $outbox, $id, 'cancelled' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
	echo 'TZSEM_B13_CANCELLED=' . ( $cancelled ? '1' : '0' ) . "\n";
	echo 'TZSEM_B13_EVENTS=' . wp_json_encode( $events ) . "\n";
	$tasks = $wpdb->get_results( $wpdb->prepare( 'SELECT task_type,state,manual_seconds,human_seconds FROM %i WHERE company_id=%d AND task_key LIKE %s', TZSEM_Smart_Task_Outbox::table(), $company, $wpdb->esc_like( 'booking:cancelled:' . $id . ':' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
	echo 'TZSEM_B13_SMART_TASKS=' . wp_json_encode( $tasks ) . "\n";
	echo 'TZSEM_B13_MAIL=' . count( $GLOBALS['tzsem_b13_mail'] ) . "\n";
	exit( 0 );
}

if ( 'dispatch' === $mode ) {
	$counts = TZSEM_Customer_Event_Outbox::dispatch( 25 );
	// The fixture is Free; settle the committed completion via the existing
	// reporting gate, not a synthetic enqueue.
	TZSEM_Smart_Task_Outbox::dispatch( 50 );
	echo 'TZSEM_B13_DISPATCH=' . wp_json_encode( $counts ) . "\n";
	echo 'TZSEM_B13_MAIL=' . count( $GLOBALS['tzsem_b13_mail'] ) . "\n";
	exit( 0 );
}

echo "FAIL harness -- unknown TZSEM_B13_MODE\n";
exit( 1 );
