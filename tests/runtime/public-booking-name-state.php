<?php
/**
 * Helper for public-booking-name-http-tests.sh (issue #420). Runs inside WordPress via WP-CLI:
 *   TZSEM_PN_MODE=setup   TZSEM_PN_EMAIL=<test email>  wp eval-file tests/runtime/public-booking-name-state.php --user=1
 *       Prints TZSEM_PN_CAPTCHA=on|off first. When the CAPTCHA is required, it stops there and changes nothing, so the
 *       public POST is not sent. The CAPTCHA is never turned off by this file. Otherwise it checks the default form
 *       fields (name required, email required, phone optional), adds one appointment service to calendar 1, publishes
 *       a page with the calendar shortcode, and prints TZSEM_PN_PAGE and TZSEM_PN_DATE.
 *   TZSEM_PN_MODE=lookup  TZSEM_PN_EMAIL=<test email>  wp eval-file ...
 *       Prints the stored rows for that test email and the customer value the bookings list reads for the first row.
 *   TZSEM_PN_MODE=restore TZSEM_PN_EMAIL=<test email>  wp eval-file ...
 *       Deletes the test rows for that email (only addresses under example.test are accepted), puts calendar 1 back as
 *       it was, and removes the test page.
 * Driven by tests/runtime/public-booking-name-http-tests.sh. Not shipped in the plugin. No live service is called.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$tzsem_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array( 'class-tzsem-tables.php', 'class-tzsem-stored-data.php', 'class-tzsem-scheduling-rules.php', 'class-tzsem-customer-field-check.php' ) as $tzsem_file ) {
	if ( is_readable( $tzsem_inc . $tzsem_file ) ) {
		require_once $tzsem_inc . $tzsem_file;
	}
}

global $wpdb;
$mode     = (string) getenv( 'TZSEM_PN_MODE' );
$email    = (string) getenv( 'TZSEM_PN_EMAIL' );
$forms    = $wpdb->prefix . TZSEM_Tables::FORMS;
$bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$backup   = 'tzsem_pn_test_backup';
$form_id  = 1;
$date     = gmdate( 'Y-m-d', strtotime( '+30 days' ) );
$slot     = '13:00/14:00';

// Only a test address under example.test may be read or deleted by this helper.
$tzsem_pn_test_email = (bool) preg_match( '/^[a-z0-9._+-]+@example\.test$/', $email );

if ( 'answer' === $mode ) {
	// The code the server stored for one challenge. Only the test harness calls this; the check itself is unchanged.
	$challenge = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) getenv( 'TZSEM_PN_CHALLENGE' ) ) );
	$answer    = '' !== $challenge ? get_transient( 'tzsem-captcha-' . $challenge ) : false;
	echo 'TZSEM_PN_CODE=' . ( is_string( $answer ) ? $answer : '' ) . "\n";
	exit( 0 );
}

if ( 'setup' === $mode ) {
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT form_structure, cv_enable_captcha FROM %i WHERE id=%d', $forms, $form_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup read
	if ( ! is_array( $row ) ) {
		echo "FAIL public-booking setup -- calendar 1 does not exist\n";
		exit( 1 );
	}

	// Same rule the public handler applies: the CAPTCHA is required unless the form turns it off, and only when GD exists.
	$captcha_on = 'false' !== (string) $row['cv_enable_captcha'] && function_exists( 'imagecreatetruecolor' );
	// When it is on, the HTTP script answers it the way a visitor does: it loads the image and reads the code the server stored.
	echo 'TZSEM_PN_CAPTCHA=' . ( $captcha_on ? 'on' : 'off' ) . "\n";

	$decoded = json_decode( (string) $row['form_structure'] );
	$fields  = array();
	$fapp    = null;
	if ( is_array( $decoded ) && isset( $decoded[0] ) && is_array( $decoded[0] ) ) {
		foreach ( $decoded[0] as $field ) {
			if ( ! is_object( $field ) || ! isset( $field->ftype ) ) {
				continue;
			}
			if ( 'fapp' === $field->ftype ) {
				$fapp = $field;
			}
			if ( isset( $field->name ) ) {
				$fields[ (string) $field->name ] = $field;
			}
		}
	}

	$name_ok  = isset( $fields['name'] ) && 'ftext' === $fields['name']->ftype && TZSEM_Customer_Field_Check::is_required( $fields['name'] );
	$email_ok = isset( $fields['email'] ) && 'femail' === $fields['email']->ftype && TZSEM_Customer_Field_Check::is_required( $fields['email'] );
	$phone_ok = isset( $fields['phone'] ) && 'ftext' === $fields['phone']->ftype && ! TZSEM_Customer_Field_Check::is_required( $fields['phone'] );
	if ( null === $fapp || ! $name_ok || ! $email_ok || ! $phone_ok ) {
		echo 'FAIL public-booking setup -- calendar 1 needs an appointment field, a required name, a required email and an optional phone (appointment '
			. ( null === $fapp ? 'missing' : 'ok' ) . ', name ' . ( $name_ok ? 'ok' : 'not ok' ) . ', email ' . ( $email_ok ? 'ok' : 'not ok' )
			. ', phone ' . ( $phone_ok ? 'ok' : 'not ok' ) . ")\n";
		exit( 1 );
	}

	update_option( $backup, $row, false );
	$fapp->services = array( (object) array(
		'name' => 'Name check visit', 'price' => 0, 'duration' => 60, 'capacity' => 1, 'pb' => 0, 'pa' => 0, 'ohindex' => 0,
	) );
	$wpdb->update( $forms, array( 'form_structure' => wp_json_encode( $decoded ) ), array( 'id' => $form_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture write

	$page_id = wp_insert_post( array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Public booking name test form',
		'post_content' => '[TZSEM_SCHEDULING id="' . $form_id . '"]',
	) );
	if ( ! is_int( $page_id ) || $page_id < 1 ) {
		echo "FAIL public-booking setup -- could not publish the form page\n";
		exit( 1 );
	}
	update_option( $backup . '_page', $page_id, false );

	echo 'TZSEM_PN_PAGE=' . $page_id . "\n";
	echo 'TZSEM_PN_DATE=' . $date . "\n";
	exit( 0 );
}

if ( 'lookup' === $mode ) {
	if ( ! $tzsem_pn_test_email ) {
		echo "FAIL public-booking lookup -- TZSEM_PN_EMAIL is not a test address\n";
		exit( 1 );
	}
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, posted_data FROM %i WHERE formid=%d AND posted_data LIKE %s', $bookings, $form_id, '%' . $wpdb->esc_like( $email ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read, bypasses the object cache
	$rows = is_array( $rows ) ? $rows : array();
	echo 'TZSEM_PN_ROWS=' . count( $rows ) . "\n";
	if ( isset( $rows[0] ) ) {
		$first   = $rows[0];
		$decoded = TZSEM_Stored_Data::decode_booking( (string) $first['posted_data'] );
		$data    = is_array( $decoded ) ? $decoded : array();
		$from    = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$to      = gmdate( 'Y-m-d', strtotime( '+90 days' ) );
		$items   = TZSEM_Booking_View::items_from_booking( (int) $first['id'], $form_id, '', $email, $data, $from, $to );
		echo 'TZSEM_PN_ID=' . (int) $first['id'] . "\n";
		echo 'TZSEM_PN_NAME=' . (string) ( $data['name'] ?? '' ) . "\n";
		echo 'TZSEM_PN_PHONE=' . (string) ( $data['phone'] ?? '' ) . "\n";
		echo 'TZSEM_PN_LIST_CUSTOMER=' . (string) ( $items[0]['customer'] ?? '' ) . "\n";
	}
	exit( 0 );
}

if ( 'restore' === $mode ) {
	if ( $tzsem_pn_test_email ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE formid=%d AND posted_data LIKE %s', $bookings, $form_id, '%' . $wpdb->esc_like( $email ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup
	}
	$row = get_option( $backup );
	if ( is_array( $row ) ) {
		$wpdb->update( $forms, array( 'form_structure' => (string) $row['form_structure'], 'cv_enable_captcha' => (string) $row['cv_enable_captcha'] ), array( 'id' => $form_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture restore
	}
	$page_id = (int) get_option( $backup . '_page' );
	if ( $page_id > 0 ) {
		wp_delete_post( $page_id, true );
	}
	delete_option( $backup );
	delete_option( $backup . '_page' );
	echo "TZSEM_PN_RESTORED=1\n";
	exit( 0 );
}

echo "FAIL harness -- unknown TZSEM_PN_MODE\n";
exit( 1 );
