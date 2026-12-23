<?php
/**
 * Helper for customer-reschedule-http-tests.sh (issue #463, B13 reschedule half). Runs inside WordPress via WP-CLI:
 *   TZSEM_RS_MODE=setup    wp eval-file tests/runtime/customer-reschedule-state.php --user=1
 *   TZSEM_RS_MODE=state    TZSEM_RS_ID=<id> ... (booking slot, receipt, outbox rows, reminder queue)
 *   TZSEM_RS_MODE=dispatch (runs the customer event outbox once, then prints counts and captured mail)
 *   TZSEM_RS_MODE=restore  TZSEM_RS_ID=<id> ... (removes the fixture booking and puts calendar 1 back)
 * Setup makes calendar 1 one appointment service (capacity 2, 60 minutes), turns on the customer copy, enables the
 * reminder add-on with a 2 hour lead when it can, stores one booking in the scheduler's own representation, and
 * prints KEY=value lines for the shell script. It sends no mail: wp_mail is captured by a filter.
 * Driven by tests/runtime/customer-reschedule-http-tests.sh. Not shipped in the plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

global $wpdb;
$mode     = (string) getenv( 'TZSEM_RS_MODE' );
$form_id  = 1;
$forms    = $wpdb->prefix . TZSEM_Tables::FORMS;
$bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$outbox   = $wpdb->prefix . TZSEM_Customer_Event_Outbox::TABLE;
$backup   = 'tzsem_reschedule_test_backup';
$company  = (int) TZSEM_Scoped_Store::company_id();

// Capture every wp_mail call instead of sending it. The reschedule email is queued, so it is captured at dispatch.
$GLOBALS['tzsem_rs_mail'] = array();
add_filter( 'pre_wp_mail', static function ( $null, $atts ) {
	$GLOBALS['tzsem_rs_mail'][] = isset( $atts['to'] ) ? ( is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'] ) : '';
	return true;
}, 10, 2 );

/** Unix timestamps of the reminder hook events queued for one booking, sorted. */
function tzsem_rs_reminder_times( $booking_id ) {
	$times = array();
	if ( ! function_exists( '_get_cron_array' ) || ! class_exists( 'TZSEM_Reminder' ) ) { return $times; }
	foreach ( _get_cron_array() as $timestamp => $hooks ) {
		if ( ! is_array( $hooks ) || empty( $hooks[ TZSEM_Reminder::HOOK ] ) || ! is_array( $hooks[ TZSEM_Reminder::HOOK ] ) ) { continue; }
		foreach ( $hooks[ TZSEM_Reminder::HOOK ] as $event ) {
			$args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
			if ( isset( $args[0] ) && (int) $args[0] === (int) $booking_id ) { $times[] = (int) $timestamp; }
		}
	}
	sort( $times );
	return $times;
}

/** Reminder lead time in hours for calendar 1, or 0 when the add-on is absent or off. */
function tzsem_rs_reminder_hours() {
	if ( ! class_exists( 'TZSEM_Reminder' ) || ! class_exists( 'TZSEM_Addon_Support' ) ) { return 0; }
	$settings = TZSEM_Addon_Support::form_settings( TZSEM_Reminder::KEY, 1, TZSEM_Reminder::defaults() );
	return is_array( $settings ) ? (int) ( $settings['hours'] ?? 0 ) : 0;
}

if ( 'setup' === $mode ) {
	// The plugin keeps its engine in a local variable at boot, so the harness builds one. TZSEM_Scheduling_Plugin
	// has no constructor in its class chain, so creating it has no side effects.
	$engine = $GLOBALS['tz_sem_plugin'] ?? new TZSEM_Scheduling_Plugin();
	if ( ! $engine instanceof TZSEM_Scheduling_Plugin ) {
		echo "FAIL harness -- scheduling engine not loaded\n";
		exit( 1 );
	}
	$form = $wpdb->get_row( $wpdb->prepare( 'SELECT form_structure, cu_enable_copy_to_user, cu_emailformat FROM %i WHERE id=%d', $forms, $form_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup read
	if ( ! is_array( $form ) ) {
		echo "FAIL reschedule setup -- calendar 1 does not exist\n";
		exit( 1 );
	}
	// A site with no add-on switched on (for example one upgraded from 3.0.128 with none active) does not load the
	// add-on files, so the reminder add-on class is absent in this process. Load the audited add-on list the way the
	// plugin does once any add-on is on; the list itself is switched on below and restored by the restore mode.
	if ( ! class_exists( 'TZSEM_Reminder' ) && class_exists( 'TZSEM_Addon_Loader' ) ) {
		$tzsem_rs_addons = dirname( ( new ReflectionClass( 'TZSEM_Addon_Loader' ) )->getFileName(), 2 ) . '/addons';
		foreach ( TZSEM_Addon_Loader::files( $tzsem_rs_addons ) as $tzsem_rs_file ) { require_once $tzsem_rs_file; }
	}
	$original_reminder = class_exists( 'TZSEM_Addon_Support' ) && class_exists( 'TZSEM_Reminder' ) ? TZSEM_Addon_Support::form_settings( TZSEM_Reminder::KEY, 1, TZSEM_Reminder::defaults() ) : null;
	// The reminder add-on re-queues reminders on a reschedule only while it is active. The CI add-on list does not
	// include it, so enable it for this run (the list is restored by the restore mode).
	$addons_scoped = class_exists( 'TZSEM_Scoped_Store' ) ? TZSEM_Scoped_Store::get_for_boot( 'tz_sem_addons_active_list', array() ) : array();
	$addons_legacy = get_option( 'tz_sem_addons_active_list', null );
	update_option( $backup, array( 'form' => $form, 'reminder' => $original_reminder, 'addons_scoped' => $addons_scoped, 'addons_legacy' => $addons_legacy ), false );
	if ( class_exists( 'TZSEM_Scoped_Store' ) && class_exists( 'TZSEM_Reminder' ) ) {
		$addons_on = array_values( array_unique( array_merge( (array) $addons_scoped, array( 'tzsem-Reminder' ) ) ) );
		TZSEM_Scoped_Store::update( 'tz_sem_addons_active_list', $addons_on );
		update_option( 'tz_sem_addons_active_list', $addons_on );
	}

	$decoded = json_decode( (string) $form['form_structure'] );
	$fname   = '';
	if ( is_array( $decoded ) && isset( $decoded[0] ) && is_array( $decoded[0] ) ) {
		foreach ( $decoded[0] as $field ) {
			if ( '' === $fname && is_object( $field ) && isset( $field->ftype, $field->name ) && 'fapp' === $field->ftype ) {
				$field->services = array( (object) array(
					'name' => 'Reschedule visit', 'price' => 0, 'duration' => 60, 'capacity' => 2, 'pb' => 0, 'pa' => 0, 'ohindex' => 0,
				) );
				$fname = (string) $field->name;
			}
		}
	}
	if ( '' === $fname ) {
		echo "FAIL reschedule setup -- calendar 1 has no appointment field\n";
		exit( 1 );
	}
	$wpdb->update( $forms, array( 'form_structure' => wp_json_encode( $decoded ), 'cu_enable_copy_to_user' => 'true', 'cu_emailformat' => 'text' ), array( 'id' => $form_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture write

	if ( class_exists( 'TZSEM_Addon_Support' ) && class_exists( 'TZSEM_Reminder' ) ) {
		$request = TZSEM_Reminder::defaults();
		$request['hours'] = '2';
		TZSEM_Addon_Support::save_form_settings( TZSEM_Reminder::KEY, $form_id, TZSEM_Reminder::defaults(), $request );
	}

	$when     = gmdate( 'Y-m-d', strtotime( '+30 days' ) );
	$new_when = gmdate( 'Y-m-d', strtotime( '+31 days' ) );
	$email    = 'rs-' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '@example.test';
	$app      = array( 'id' => 1, 'cancelled' => 'Approved', 'serviceindex' => 0, 'service' => 'Reschedule visit', 'duration' => 60,
		'price' => 0, 'date' => $when, 'slot' => '09:00/10:00', 'field' => $fname, 'quant' => 1, 'sid' => '' );
	$old_text = $engine->get_appointments_text( array( $app ) );
	$data     = array( 'name' => 'Reschedule Customer', 'email' => $email, 'formid' => $form_id, 'apps' => array( $app ) );
	$data[ $fname ]          = $old_text;
	$data['app_date_1']      = $engine->format_date( $when );
	$data['app_slot_1']      = '09:00/10:00';
	$data['app_starttime_1'] = $engine->format12hours( '09:00', true );
	$data['app_endtime_1']   = $engine->format12hours( '10:00', true );
	$data['app_status_1']    = 'Approved';
	$data['app_service_1']   = 'Reschedule visit';
	$data['app_duration_1']  = 60;
	$data['app_price_1']     = 0;
	$data['app_quantity_1']  = 1;

	$wpdb->insert( $bookings, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture row
		'formid' => $form_id, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1', 'notifyto' => $email,
		'posted_data' => serialize( $data ), 'data' => "Appointments:\n" . $old_text . "\n", 'whoadded' => '1', 'company_id' => $company, // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the plugin's own stored format
	) );
	$id  = (int) $wpdb->insert_id;
	$row = $id > 0 ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, formid, notifyto, posted_data, data FROM %i WHERE id=%d', $bookings, $id ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture read
	if ( ! is_object( $row ) ) {
		echo "FAIL reschedule setup -- booking row not stored\n";
		exit( 1 );
	}
	$version = TZSEM_Customer_Rescheduling::version( $row );
	$link    = TZSEM_Customer_Rescheduling::issue( $id, $form_id, $email, $version, wp_salt( 'auth' ) );
	if ( null === $link ) {
		echo "FAIL reschedule setup -- no reschedule link could be issued\n";
		exit( 1 );
	}

	// The reminder add-on queues one reminder per appointment when a booking is saved. Mirror that for this row.
	$hours  = tzsem_rs_reminder_hours();
	$before = array();
	if ( $hours > 0 && class_exists( 'TZSEM_Timed_Notices' ) && class_exists( 'TZSEM_Reminder' ) ) {
		TZSEM_Timed_Notices::schedule_booking( array( 'itemnumber' => $id, 'formid' => $form_id, 'apps' => array( $app ) ),
			TZSEM_Reminder::KEY, TZSEM_Reminder::HOOK, 'start', -1, TZSEM_Reminder::defaults(), $company );
		$before = tzsem_rs_reminder_times( $id );
	}
	$reminder_on = ( $hours > 0 && 1 === count( $before ) ) ? 1 : 0;

	update_option( $backup . '_fixture', array( 'id' => $id, 'hours' => $reminder_on ? $hours : 0,
		'new_date' => $new_when, 'new_start' => '11:00' ), false );

	echo 'TZSEM_RS_ID=' . $id . "\n";
	echo 'TZSEM_RS_FORM=' . $form_id . "\n";
	echo 'TZSEM_RS_EMAIL=' . $email . "\n";
	echo 'TZSEM_RS_TOKEN=' . $link['token'] . "\n";
	echo 'TZSEM_RS_ISSUED=' . $link['issued'] . "\n";
	echo 'TZSEM_RS_EXPIRES=' . $link['expires'] . "\n";
	echo 'TZSEM_RS_VERSION=' . $version . "\n";
	echo 'TZSEM_RS_OLDDATE=' . $when . "\n";
	echo 'TZSEM_RS_OLDSTART=09:00' . "\n";
	echo 'TZSEM_RS_NEWDATE=' . $new_when . "\n";
	echo 'TZSEM_RS_NEWSTART=11:00' . "\n";
	echo 'TZSEM_RS_REMINDER=' . $reminder_on . "\n";
	exit( 0 );
}

$id = (int) getenv( 'TZSEM_RS_ID' );

if ( 'state' === $mode ) {
	$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $bookings, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
	$data = is_object( $row ) ? TZSEM_Stored_Data::decode_booking( (string) $row->posted_data ) : null;
	$app  = is_array( $data ) && ! empty( $data['apps'][0] ) && is_array( $data['apps'][0] ) ? $data['apps'][0] : array();
	$events = $wpdb->get_results( $wpdb->prepare( 'SELECT event_type, state FROM %i WHERE booking_id=%d ORDER BY id', $outbox, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
	$fixture  = get_option( $backup . '_fixture' );
	$expected = 0;
	if ( is_array( $fixture ) && (int) $fixture['hours'] > 0 ) {
		$expected = ( new DateTimeImmutable( $fixture['new_date'] . ' ' . $fixture['new_start'] . ':00', wp_timezone() ) )->getTimestamp() - (int) $fixture['hours'] * 3600;
	}
	echo 'TZSEM_RS_APP_DATE=' . ( $app['date'] ?? '' ) . "\n";
	echo 'TZSEM_RS_APP_SLOT=' . ( $app['slot'] ?? '' ) . "\n";
	echo 'TZSEM_RS_STATUS=' . ( $app['cancelled'] ?? '' ) . "\n";
	echo 'TZSEM_RS_RECEIPT=' . ( is_array( $data ) && isset( $data[ TZSEM_Customer_Rescheduling::RECEIPT ] ) ? 1 : 0 ) . "\n";
	echo 'TZSEM_RS_EVENTS=' . wp_json_encode( $events ) . "\n";
	$tasks = $wpdb->get_results( $wpdb->prepare( 'SELECT task_type,state,manual_seconds,human_seconds FROM %i WHERE company_id=%d AND task_key LIKE %s', TZSEM_Smart_Task_Outbox::table(), $company, $wpdb->esc_like( 'booking:rescheduled:' . $id . ':' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
	echo 'TZSEM_RS_SMART_TASKS=' . wp_json_encode( $tasks ) . "\n";
	echo 'TZSEM_RS_REMINDERS=' . implode( ',', tzsem_rs_reminder_times( $id ) ) . "\n";
	echo 'TZSEM_RS_REMINDER_EXPECTED=' . $expected . "\n";
	exit( 0 );
}

// Inject one isolated Smart Task insert failure, not a booking or mail failure.
if ( 'receipt_failure' === $mode ) {
    $matches = 0;
    $key = 'booking:rescheduled:' . $id . ':';
    $fail_insert = static function ( $sql ) use ( &$matches, $wpdb, $key ) {
        if ( 0 === stripos( ltrim( $sql ), 'INSERT INTO' ) &&
            false !== strpos( $sql, TZSEM_Smart_Task_Outbox::table() ) && false !== strpos( $sql, $key ) ) {
            ++$matches;
            // Return a real zero-row query so enqueue fails without creating a receipt.
            return $wpdb->prepare( 'UPDATE %i SET state=state WHERE 1=0', TZSEM_Smart_Task_Outbox::table() );
        }
        return $sql;
    };
    add_filter( 'query', $fail_insert, PHP_INT_MAX );
    TZSEM_Customer_Event_Outbox::dispatch( 25 );
    remove_filter( 'query', $fail_insert, PHP_INT_MAX );
    $event = $wpdb->get_row( $wpdb->prepare( 'SELECT state,last_error FROM %i WHERE company_id=%d AND booking_id=%d AND event_type=%s', $outbox, $company, $id, 'rescheduled' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
    $tasks = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key LIKE %s', TZSEM_Smart_Task_Outbox::table(), $company, $wpdb->esc_like( $key ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
    echo 'TZSEM_RS_FAILURE_MATCHES=' . $matches . "\n";
    echo 'TZSEM_RS_FAILURE_STATE=' . ( $event['state'] ?? '' ) . "\n";
    echo 'TZSEM_RS_FAILURE_REASON=' . ( $event['last_error'] ?? '' ) . "\n";
    echo 'TZSEM_RS_FAILURE_TASKS=' . (int) $tasks . "\n";
    echo 'TZSEM_RS_MAIL_TO=' . implode( ',', $GLOBALS['tzsem_rs_mail'] ) . "\n";
    echo 'TZSEM_RS_MAIL=' . count( $GLOBALS['tzsem_rs_mail'] ) . "\n";
    // Advance only this disposable retry's due time, rather than waiting for real cron.
    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET available_at=UTC_TIMESTAMP() WHERE company_id=%d AND booking_id=%d AND event_type=%s AND state=%s', $outbox, $company, $id, 'rescheduled', 'pending' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture
    exit( 0 );
}

// Reclaim exactly one already-processed fixture event to model a worker that
// persisted the task receipt but lost its lease before acknowledging the event.
if ( 'receipt_reclaim' === $mode ) {
    $changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state=%s,lease_token=%s,locked_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE company_id=%d AND booking_id=%d AND event_type=%s AND state=%s', $outbox, 'leased', str_repeat( 'a', 64 ), $company, $id, 'rescheduled', 'dispatched' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable fixture
    echo 'TZSEM_RS_RECLAIM_FIXTURE=' . (int) $changed . "\n";
    // Ensure a retry using "now" would differ from the original created timestamp.
    sleep( 2 );
    TZSEM_Customer_Event_Outbox::dispatch( 25 );
    TZSEM_Smart_Task_Outbox::dispatch( 50 );
    echo 'TZSEM_RS_RECLAIM_MAIL=' . count( $GLOBALS['tzsem_rs_mail'] ) . "\n";
    exit( 0 );
}

if ( 'dispatch' === $mode ) {
	$counts = TZSEM_Customer_Event_Outbox::dispatch( 25 );
	// The fixture is Free; settle the committed completion via the existing
	// reporting gate, not a synthetic enqueue.
	TZSEM_Smart_Task_Outbox::dispatch( 50 );
	echo 'TZSEM_RS_DISPATCH=' . wp_json_encode( $counts ) . "\n";
	echo 'TZSEM_RS_MAIL=' . count( $GLOBALS['tzsem_rs_mail'] ) . "\n";
	echo 'TZSEM_RS_MAIL_TO=' . implode( ',', $GLOBALS['tzsem_rs_mail'] ) . "\n";
	exit( 0 );
}

if ( 'restore' === $mode ) {
	if ( $id > 0 ) {
		if ( class_exists( 'TZSEM_Timed_Notices' ) && class_exists( 'TZSEM_Reminder' ) ) {
			TZSEM_Timed_Notices::clear_booking( TZSEM_Reminder::HOOK, $id, $company );
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id=%d AND task_key LIKE %s', TZSEM_Smart_Task_Outbox::table(), $company, $wpdb->esc_like( 'booking:rescheduled:' . $id . ':' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE booking_id=%d', $outbox, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup
		$wpdb->delete( $bookings, array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup
	}
	$saved = get_option( $backup );
	if ( is_array( $saved ) && is_array( $saved['form'] ?? null ) ) {
		$wpdb->update( $forms, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture restore
			'form_structure' => (string) $saved['form']['form_structure'],
			'cu_enable_copy_to_user' => (string) $saved['form']['cu_enable_copy_to_user'],
			'cu_emailformat' => (string) $saved['form']['cu_emailformat'],
		), array( 'id' => $form_id ) );
	}
	if ( is_array( $saved ) && is_array( $saved['reminder'] ?? null ) && class_exists( 'TZSEM_Addon_Support' ) && class_exists( 'TZSEM_Reminder' ) ) {
		TZSEM_Addon_Support::save_form_settings( TZSEM_Reminder::KEY, $form_id, TZSEM_Reminder::defaults(), $saved['reminder'] );
	}
	if ( is_array( $saved ) && array_key_exists( 'addons_scoped', $saved ) && class_exists( 'TZSEM_Scoped_Store' ) ) {
		TZSEM_Scoped_Store::update( 'tz_sem_addons_active_list', (array) $saved['addons_scoped'] );
		if ( null === $saved['addons_legacy'] ) { delete_option( 'tz_sem_addons_active_list' ); } else { update_option( 'tz_sem_addons_active_list', $saved['addons_legacy'] ); }
	}
	delete_option( $backup );
	delete_option( $backup . '_fixture' );
	echo "TZSEM_RS_RESTORED=1\n";
	exit( 0 );
}

echo "FAIL harness -- unknown TZSEM_RS_MODE\n";
exit( 1 );
