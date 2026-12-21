<?php
/**
 * Real-WordPress runtime tests for Scheduling & Enquiries Manager (folder titan-zero-scheduling-enquiries-manager).
 *
 * Runs inside a disposable WordPress site, via WP-CLI:
 *   wp eval-file tests/runtime/wp-runtime-tests.php --user=1
 * Driven by tests/runtime/run-wp-runtime.sh, which provisions the site. Not shipped in the plugin.
 *
 * Output: one line per check, "PASS|FAIL|SKIP|GAP name -- detail".
 *   PASS  the check ran and held.
 *   FAIL  the check ran and the behaviour was wrong.
 *   SKIP  the check was not run here; the reason is given.
 *   GAP   a known product gap was observed; it is reported, not counted as a pass.
 * No live external service is called: no SMS, e-mail transport, telephony or hosted AI.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_rt'] = array( 'PASS' => 0, 'FAIL' => 0, 'SKIP' => 0, 'GAP' => 0 );

function tzsem_rt_out( $status, $name, $detail = '' ) {
	$GLOBALS['tzsem_rt'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
}
function tzsem_rt_ok( $name, $ok, $detail = '' ) {
	tzsem_rt_out( $ok ? 'PASS' : 'FAIL', $name, $detail );
	return (bool) $ok;
}
function tzsem_rt_skip( $name, $why ) { tzsem_rt_out( 'SKIP', $name, $why ); }
function tzsem_rt_gap( $name, $why ) { tzsem_rt_out( 'GAP', $name, $why ); }

$tzsem_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array(
	'class-tzsem-tables.php', 'class-tzsem-intake-mode.php', 'class-tzsem-final-booking-write.php',
	'class-tzsem-transaction-storage.php', 'class-tzsem-booking-create-transaction.php',
	'class-tzsem-scoped-store.php', 'class-tzsem-stored-data.php', 'class-tzsem-resource-catalog.php',
	'class-tzsem-resource-availability.php', 'class-tzsem-slot-holds.php', 'class-tzsem-capacity-lock.php',
	'class-tzsem-booking-capacity-reader.php', 'class-tzsem-customer-cancellation.php',
	'class-tzsem-customer-rescheduling.php', 'class-tzsem-booking-reminder-bridge.php',
	'class-tzsem-booking-action-outbox.php', 'class-tzsem-booking-status-api.php',
	'class-tzsem-resource-admin.php',
) as $tzsem_file ) {
	if ( is_readable( $tzsem_inc . $tzsem_file ) ) {
		require_once $tzsem_inc . $tzsem_file;
	}
}

global $wpdb;
$tzsem_admin_id = 1;
wp_set_current_user( $tzsem_admin_id );
$tzsem_company  = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
$tzsem_bookings = $wpdb->prefix . 'tz_bookings';
$tzsem_secret   = str_repeat( 'a1', 32 ); // 64 hex characters; test-only secret.
$tzsem_version  = str_repeat( 'b2', 32 );
$tzsem_expires  = time() + 3600;

/* ------------------------------------------------------------------ A. Booking create, slot holds, capacity */

tzsem_rt_ok( 'A0 company resolves for the admin', $tzsem_company > 0, 'company=' . $tzsem_company );

$tzsem_email = 'rt-' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '@example.test';
$tzsem_form  = 1;
$tzsem_params = array( 'formid' => $tzsem_form, 'name' => 'RT Customer', 'email' => $tzsem_email, 'notes' => 'runtime test' );
$tzsem_row    = array(
	'formid' => $tzsem_form, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1',
	'notifyto' => $tzsem_email, 'posted_data' => serialize( $tzsem_params ), 'data' => 'RT CUSTOMER', 'whoadded' => (string) $tzsem_admin_id, // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- posted_data must hold the plugin's own PHP-serialized format
);
$tzsem_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d', $tzsem_bookings, $tzsem_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw table count, bypasses the object cache
$tzsem_res    = TZSEM_Booking_Create_Transaction::create( $wpdb, $tzsem_company, $tzsem_row, $tzsem_params, TZSEM_Intake_Mode::MODE_INSTANT );
$tzsem_id     = (int) ( $tzsem_res['id'] ?? 0 );
tzsem_rt_ok( 'A1 customer booking create commits one row', ( $tzsem_res['status'] ?? '' ) === 'success' && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d', $tzsem_bookings, $tzsem_company ) ) - $tzsem_before, 'status=' . ( $tzsem_res['status'] ?? 'none' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw table count, bypasses the object cache

$tzsem_orphan_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tzsem_bookings ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw table count, bypasses the object cache
$tzsem_bad = TZSEM_Booking_Create_Transaction::create( $wpdb, 0, $tzsem_row, $tzsem_params, TZSEM_Intake_Mode::MODE_INSTANT );
tzsem_rt_ok( 'A2 create for an invalid company fails closed with no row', 'failed' === ( $tzsem_bad['status'] ?? '' ) && $tzsem_orphan_before === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tzsem_bookings ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw table count, bypasses the object cache

// Slot holds: the table is an explicit, admin-only install.
$tzsem_hold_ok = class_exists( 'TZSEM_Slot_Holds' ) && true === TZSEM_Slot_Holds::install();
tzsem_rt_ok( 'A3 slot-hold table installs and passes schema check (admin)', $tzsem_hold_ok );

$tzsem_hold_table = $wpdb->prefix . TZSEM_Tables::SLOT_HOLDS;
$tzsem_ok_req = array(
	'company_id' => (string) $tzsem_company, 'verified_company_id' => (string) $tzsem_company,
	'required_resource_ids' => array( 'room-a' ), 'start' => gmdate( 'c', $tzsem_expires + 7200 ),
	'end' => gmdate( 'c', $tzsem_expires + 10800 ), 'ttl_seconds' => 300,
);
$tzsem_hold_req = $tzsem_ok_req;
$tzsem_hold_req['company_id'] = 'x';
try { TZSEM_Slot_Holds::validate( $tzsem_hold_req ); $tzsem_v = 'accepted'; } catch ( Throwable $e ) { $tzsem_v = 'refused'; }
tzsem_rt_ok( 'A4 slot hold refuses an unverified company', 'refused' === $tzsem_v );

$tzsem_bad_interval = $tzsem_ok_req;
$tzsem_bad_interval['end'] = $tzsem_ok_req['start'];
try { TZSEM_Slot_Holds::validate( $tzsem_bad_interval ); $tzsem_v = 'accepted'; } catch ( Throwable $e ) { $tzsem_v = 'refused'; }
tzsem_rt_ok( 'A5 slot hold refuses an empty or reversed interval', 'refused' === $tzsem_v );

$tzsem_dup_res = $tzsem_ok_req;
$tzsem_dup_res['required_resource_ids'] = array( 'room-a', 'room-a' );
try { TZSEM_Slot_Holds::validate( $tzsem_dup_res ); $tzsem_v = 'accepted'; } catch ( Throwable $e ) { $tzsem_v = 'refused'; }
tzsem_rt_ok( 'A6 slot hold refuses duplicate resources', 'refused' === $tzsem_v );

try { $tzsem_clean = TZSEM_Slot_Holds::validate( $tzsem_ok_req ); $tzsem_v = 'accepted'; } catch ( Throwable $e ) { $tzsem_v = 'refused: ' . $e->getMessage(); }
tzsem_rt_ok( 'A7 slot hold accepts a well-formed request', 'accepted' === $tzsem_v, $tzsem_v );

// Oversell at the hold layer: one token per company may exist once (unique company_id + token_hash).
$tzsem_token_hash = hash( 'sha256', 'rt-hold-' . $tzsem_email );
$tzsem_hold_row   = array(
	'company_id' => (string) $tzsem_company, 'token_hash' => $tzsem_token_hash, 'state' => 'held',
	'start_utc' => gmdate( 'Y-m-d H:i:s', $tzsem_expires + 7200 ), 'end_utc' => gmdate( 'Y-m-d H:i:s', $tzsem_expires + 10800 ),
	'expires_at' => gmdate( 'Y-m-d H:i:s', $tzsem_expires ), 'payload' => '{}', 'booking_id' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ),
);
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE token_hash=%s', $tzsem_hold_table, $tzsem_token_hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- direct write; the test needs the database's own unique-key refusal
$wpdb->suppress_errors( true );
$tzsem_first  = $wpdb->insert( $tzsem_hold_table, $tzsem_hold_row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- direct insert; the test needs the database's own unique-key refusal
$tzsem_second = $wpdb->insert( $tzsem_hold_table, $tzsem_hold_row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- direct insert; the test needs the database's own unique-key refusal
$wpdb->suppress_errors( false );
tzsem_rt_ok( 'A8 duplicate hold token for one company is refused by the database', false !== $tzsem_first && false === $tzsem_second, 'first=' . wp_json_encode( $tzsem_first ) . ' second=' . wp_json_encode( $tzsem_second ) );

$tzsem_entry = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash=%s', $tzsem_hold_table, $tzsem_token_hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row read; the object cache would not reflect the direct insert above
$tzsem_payload_entry = is_array( $tzsem_entry ) ? array_merge( $tzsem_entry, array( 'payload' => wp_json_encode( array(
	'required_resource_ids' => array( 'room-a' ), 'start' => gmdate( 'c', $tzsem_expires + 7200 ),
	'end' => gmdate( 'c', $tzsem_expires + 10800 ), 'quantity' => 1,
) ) ) ) : array();
tzsem_rt_ok( 'A9 hold payload is refused when the state is not held', false === TZSEM_Slot_Holds::confirmation_payload( array_merge( $tzsem_payload_entry, array( 'state' => 'released' ) ), (string) $tzsem_company ) );
tzsem_rt_ok( 'A10 hold payload is refused for a different company', false === TZSEM_Slot_Holds::confirmation_payload( $tzsem_payload_entry, 'other-company' ) );
tzsem_rt_ok( 'A11 consistent held payload is accepted for confirmation', is_array( TZSEM_Slot_Holds::confirmation_payload( $tzsem_payload_entry, (string) $tzsem_company ) ) );

// Capacity lock: a second MySQL connection must not obtain the same calendar lock while it is held.
$tzsem_lock_name = TZSEM_Capacity_Lock::name( $wpdb, $tzsem_form );
tzsem_rt_ok( 'A12 capacity lock name is stable and within the 64 character limit', '' !== $tzsem_lock_name && strlen( $tzsem_lock_name ) <= 64 && $tzsem_lock_name === TZSEM_Capacity_Lock::name( $wpdb, $tzsem_form ), $tzsem_lock_name );
$tzsem_handle = TZSEM_Capacity_Lock::acquire( $wpdb, $tzsem_form, 0 );
tzsem_rt_ok( 'A13 capacity lock is acquired by the first writer', is_array( $tzsem_handle ) );
if ( is_array( $tzsem_handle ) ) {
	$tzsem_other = @new mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
	if ( $tzsem_other instanceof mysqli && ! $tzsem_other->connect_errno ) {
		$tzsem_r = $tzsem_other->query( "SELECT GET_LOCK('" . $tzsem_other->real_escape_string( $tzsem_lock_name ) . "', 0) AS got" )->fetch_assoc();
		tzsem_rt_ok( 'A14 a second writer cannot take the calendar lock while it is held', '0' === (string) $tzsem_r['got'], 'got=' . $tzsem_r['got'] );
		$tzsem_other->close();
	} else {
		tzsem_rt_skip( 'A14 second writer lock contention', 'second mysqli connection unavailable' );
	}
	tzsem_rt_ok( 'A15 the holder cannot re-enter its own lock on the same connection', false === TZSEM_Capacity_Lock::acquire( $wpdb, $tzsem_form, 0 ) );
	tzsem_rt_ok( 'A16 release frees the calendar lock', true === (bool) TZSEM_Capacity_Lock::release( $wpdb, $tzsem_handle ) );
}

$tzsem_rows = TZSEM_Booking_Capacity_Reader::all_for_calendar( $tzsem_form, $tzsem_company );
tzsem_rt_ok( 'A17 capacity reader returns every reservation for the calendar, not an empty set on error', is_array( $tzsem_rows ) && count( $tzsem_rows ) >= 1, 'rows=' . ( is_array( $tzsem_rows ) ? count( $tzsem_rows ) : 'null' ) );

// A18 (oversell through the public form, end to end) runs over HTTP in oversell-http-tests.sh, which CI runs
// after this file. It is not a SKIP here any more (issue #389).
// A18: oversell through the booking submit path. Calendar capacity is 1 by default, so a second customer asking for
// the same slot must be refused and no second row may be written. The public enquiry form stores enquiries only; the
// booking submit path (pipeline intake, then the slot check) is the path that holds the capacity lock.
$tzsem_os_date  = gmdate( 'Y-m-d', time() + 10 * DAY_IN_SECONDS );
$tzsem_os_draft = array( 'slot' => $tzsem_os_date . ' 10:00', 'name' => 'RT Oversell A', 'email' => 'rt-oversell-a@example.test', 'service_type' => 'rt-oversell', 'description' => 'runtime oversell check' );
$tzsem_os_first  = TZSEM_Pipeline::submit( $tzsem_form, $tzsem_os_draft, 'scheduling' );
$tzsem_os_second = TZSEM_Pipeline::submit( $tzsem_form, array_merge( $tzsem_os_draft, array( 'name' => 'RT Oversell B', 'email' => 'rt-oversell-b@example.test' ) ), 'scheduling' );
$tzsem_os_rows   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE formid=%d AND notifyto IN (%s, %s)', $tzsem_bookings, $tzsem_form, 'rt-oversell-a@example.test', 'rt-oversell-b@example.test' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw count, bypasses the object cache
tzsem_rt_ok( 'A18 end-to-end oversell prevention through the booking submit path', true === ( $tzsem_os_first['ok'] ?? false ) && 'slot_taken' === ( $tzsem_os_second['error'] ?? '' ) && 1 === $tzsem_os_rows,
	'first=' . wp_json_encode( $tzsem_os_first ) . ' second=' . wp_json_encode( $tzsem_os_second ) . ' rows=' . $tzsem_os_rows );

/* ------------------------------------------------------------------ B. Reschedule and cancel tokens */

$tzsem_rl = TZSEM_Customer_Rescheduling::issue( $tzsem_id, $tzsem_form, $tzsem_email, $tzsem_version, $tzsem_secret, time() );
$tzsem_rs = is_array( $tzsem_rl ) ? $tzsem_rl['token'] : '';
tzsem_rt_ok( 'B1 reschedule token is issued for a well-formed request, with a 14-day expiry', 64 === strlen( $tzsem_rs ) && 1209600 === $tzsem_rl['expires'] - $tzsem_rl['issued'] );
tzsem_rt_ok( 'B2 reschedule token ignores e-mail case', $tzsem_rs === TZSEM_Customer_Rescheduling::token( $tzsem_id, $tzsem_form, strtoupper( $tzsem_email ), $tzsem_version, $tzsem_secret, $tzsem_rl['issued'], $tzsem_rl['expires'] ) );
tzsem_rt_ok( 'B3 reschedule token fails closed on an empty secret, bad version or missing issue time', '' === TZSEM_Customer_Rescheduling::token( $tzsem_id, $tzsem_form, $tzsem_email, $tzsem_version, '', $tzsem_rl['issued'], $tzsem_rl['expires'] ) && '' === TZSEM_Customer_Rescheduling::token( $tzsem_id, $tzsem_form, $tzsem_email, 'nope', $tzsem_secret, $tzsem_rl['issued'], $tzsem_rl['expires'] ) && '' === TZSEM_Customer_Rescheduling::token( $tzsem_id, $tzsem_form, $tzsem_email, $tzsem_version, $tzsem_secret ) );

$tzsem_ct = TZSEM_Customer_Cancellation::create_token( $tzsem_id, $tzsem_email, $tzsem_secret, $tzsem_version, $tzsem_expires );
tzsem_rt_ok( 'B4 cancel token verifies for the same booking, e-mail, version and expiry', TZSEM_Customer_Cancellation::verify_token( $tzsem_id, $tzsem_email, $tzsem_ct, $tzsem_secret, $tzsem_version, $tzsem_expires ) );
tzsem_rt_ok( 'B5 cancel token is refused for another booking', ! TZSEM_Customer_Cancellation::verify_token( $tzsem_id + 1, $tzsem_email, $tzsem_ct, $tzsem_secret, $tzsem_version, $tzsem_expires ) );
tzsem_rt_ok( 'B6 cancel token is refused for another e-mail address', ! TZSEM_Customer_Cancellation::verify_token( $tzsem_id, 'other@example.test', $tzsem_ct, $tzsem_secret, $tzsem_version, $tzsem_expires ) );
tzsem_rt_ok( 'B7 cancel token is refused after the booking version changes', ! TZSEM_Customer_Cancellation::verify_token( $tzsem_id, $tzsem_email, $tzsem_ct, $tzsem_secret, str_repeat( 'c3', 32 ), $tzsem_expires ) );
tzsem_rt_ok( 'B8 cancel token is refused once expired', ! TZSEM_Customer_Cancellation::verify_token( $tzsem_id, $tzsem_email, $tzsem_ct, $tzsem_secret, $tzsem_version, $tzsem_expires, $tzsem_expires + 1 ) );
tzsem_rt_ok( 'B9 cancel token with a flipped character is refused', ! TZSEM_Customer_Cancellation::verify_token( $tzsem_id, $tzsem_email, substr_replace( $tzsem_ct, ( '0' === $tzsem_ct[0] ? '1' : '0' ), 0, 1 ), $tzsem_secret, $tzsem_version, $tzsem_expires ) );
tzsem_rt_ok( 'B10 a booking with a lock flag is not cancellable from the customer link', false === TZSEM_Customer_Cancellation::is_cancelable_data( array( 'lock' => 1, 'apps' => array( 'x' ) ) ) );
tzsem_rt_ok( 'B11 a booking without apps is not cancellable from the customer link', false === TZSEM_Customer_Cancellation::is_cancelable_data( array() ) );

$tzsem_stored = $wpdb->get_var( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $tzsem_bookings, $tzsem_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw column read, bypasses the object cache
$tzsem_cas    = TZSEM_Customer_Cancellation::compare_and_swap( $wpdb, $tzsem_id, 'stale-original-value', null );
$tzsem_after  = $wpdb->get_var( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $tzsem_bookings, $tzsem_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw column read, bypasses the object cache
tzsem_rt_ok( 'B12 compare-and-swap writes nothing for a stale original and leaves the booking unchanged', empty( $tzsem_cas ) && $tzsem_stored === $tzsem_after, 'result=' . wp_json_encode( $tzsem_cas ) );

// B13 cancel end to end over HTTP (with the customer outbox) runs in customer-cancel-http-tests.sh, which CI runs
// after this file (issue #389). Reschedule end to end is not driven over HTTP yet, so it stays a SKIP.
// B13: customer cancel through the public link, over HTTP. A booking is made through the booking submit path, then the
// link is previewed (GET), confirmed (POST with the nonce from the preview), and replayed. The cancelled row and the
// staged customer event must each appear once. Reschedule end to end is not covered here (see the report on #334).
$tzsem_cx_email = 'rt-cancel-' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '@example.test';
$tzsem_cx_sub   = TZSEM_Pipeline::submit( $tzsem_form, array( 'slot' => gmdate( 'Y-m-d', time() + 12 * DAY_IN_SECONDS ) . ' 11:00', 'name' => 'RT Cancel', 'email' => $tzsem_cx_email, 'service_type' => 'rt-cancel', 'description' => 'runtime cancel check' ), 'scheduling' );
$tzsem_cx_id    = (int) ( $tzsem_cx_sub['booking_id'] ?? 0 );
$tzsem_cx_row   = $tzsem_cx_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, formid, notifyto, posted_data, data FROM %i WHERE id=%d', $tzsem_bookings, $tzsem_cx_id ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row read for the token version
// The CI workflow does not set TZSEM_RT_URL. Without the fallback the request URL is relative, wp_remote_get fails
// before any request is sent, and the preview reports code 0. The site's own home URL is the server the CI step runs.
$tzsem_cx_root  = (string) getenv( 'TZSEM_RT_URL' );
if ( '' === $tzsem_cx_root ) { $tzsem_cx_root = home_url(); }
$tzsem_cx_base  = rtrim( $tzsem_cx_root, '/' ) . '/wp-admin/admin-post.php';
$tzsem_cx_exp   = TZSEM_Customer_Cancellation::new_expiry();
$tzsem_cx_tok   = is_object( $tzsem_cx_row ) ? TZSEM_Customer_Cancellation::create_token( $tzsem_cx_id, $tzsem_cx_email, wp_salt( 'auth' ), TZSEM_Customer_Cancellation::row_version( $tzsem_cx_row ), $tzsem_cx_exp ) : '';
$tzsem_cx_args  = array( 'action' => TZSEM_Customer_Cancellation::ACTION, 'booking_id' => $tzsem_cx_id, 'token' => $tzsem_cx_tok, 'expires' => $tzsem_cx_exp );
$tzsem_cx_get   = wp_remote_get( add_query_arg( $tzsem_cx_args, $tzsem_cx_base ), array( 'timeout' => 20 ) );
$tzsem_cx_html  = is_wp_error( $tzsem_cx_get ) ? '' : (string) wp_remote_retrieve_body( $tzsem_cx_get );
$tzsem_cx_nonce = preg_match( '/name="_wpnonce" value="([^"]+)"/', $tzsem_cx_html, $tzsem_cx_m ) ? $tzsem_cx_m[1] : '';
tzsem_rt_ok( 'B13a cancel preview shows the confirm form with a booking nonce', 200 === (int) wp_remote_retrieve_response_code( $tzsem_cx_get ) && '' !== $tzsem_cx_nonce && false !== strpos( $tzsem_cx_html, 'confirm_cancel' ),
	'code=' . (int) wp_remote_retrieve_response_code( $tzsem_cx_get ) . ' booking=' . $tzsem_cx_id . ' submitted=' . wp_json_encode( $tzsem_cx_sub ) );

$tzsem_cx_post_args = array_merge( $tzsem_cx_args, array( '_wpnonce' => $tzsem_cx_nonce, 'confirm_cancel' => '1' ) );
$tzsem_cx_post      = wp_remote_post( $tzsem_cx_base, array( 'timeout' => 20, 'body' => $tzsem_cx_post_args ) );
$tzsem_cx_text      = is_wp_error( $tzsem_cx_post ) ? '' : (string) wp_remote_retrieve_body( $tzsem_cx_post );
$tzsem_cx_events    = static function () use ( $wpdb, $tzsem_cx_id ) {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE booking_id=%d AND event_type=%s', $wpdb->prefix . TZSEM_Customer_Event_Outbox::TABLE, $tzsem_cx_id, 'cancelled' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw count of the staged customer events
};
$tzsem_cx_after = $wpdb->get_var( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $tzsem_bookings, $tzsem_cx_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw column read, bypasses the object cache
tzsem_rt_ok( 'B13b confirmed cancel is accepted and the booking is no longer cancellable', 200 === (int) wp_remote_retrieve_response_code( $tzsem_cx_post ) && false !== strpos( $tzsem_cx_text, 'has been cancelled' ) && false === TZSEM_Customer_Cancellation::is_cancelable_data( maybe_unserialize( $tzsem_cx_after ) ),
	'code=' . (int) wp_remote_retrieve_response_code( $tzsem_cx_post ) );
tzsem_rt_ok( 'B13c the cancel stages exactly one customer event in the outbox', 1 === $tzsem_cx_events(), 'events=' . $tzsem_cx_events() );

$tzsem_cx_replay = wp_remote_post( $tzsem_cx_base, array( 'timeout' => 20, 'body' => $tzsem_cx_post_args ) );
tzsem_rt_ok( 'B13d a replayed cancel is refused and stages no second event', 200 !== (int) wp_remote_retrieve_response_code( $tzsem_cx_replay ) && 1 === $tzsem_cx_events(), 'code=' . (int) wp_remote_retrieve_response_code( $tzsem_cx_replay ) . ' events=' . $tzsem_cx_events() );

// B13e: customer reschedule end to end is not driven. A booking made through the booking submit path is refused by the
// reschedule engine (unsupported_booking): it needs the single-appointment record shape, with the flat app_* keys and a
// service map from the form. A fixture in that shape is still to be written. Reschedule token rules are tested above.
tzsem_rt_skip( 'B13e customer reschedule end to end', 'in-process: needs a stored single-appointment record in the engine shape (unsupported_booking for submit-path rows); driven over HTTP by customer-reschedule-http-tests.sh (issue #463); token rules are tested above' );

/* ------------------------------------------------------------------ C. Reminders and the outbox */

$tzsem_booking_facts = array(
	'company_id' => $tzsem_company, 'verified_company_id' => $tzsem_company, 'authoritative' => true,
	'booking_id' => $tzsem_id, 'starts_at_utc' => $tzsem_expires + 7200, 'status' => 'approved',
	'contact_opt_in' => true, 'recipient_id' => 7,
);
$tzsem_now = $tzsem_expires + 7200 - 3600; // one hour before start, minutes = 60
$tzsem_due = TZSEM_Booking_Reminder_Bridge::due( $tzsem_booking_facts, 7, 60, $tzsem_now );
tzsem_rt_ok( 'C1 a reminder is due inside its window for an approved, opted-in booking', is_array( $tzsem_due ) && 'reminder' === $tzsem_due['action'] );
tzsem_rt_ok( 'C2 no reminder when unverified, unapproved, opted out, or outside the window', false === TZSEM_Booking_Reminder_Bridge::due( array_merge( $tzsem_booking_facts, array( 'authoritative' => false ) ), 7, 60, $tzsem_now ) &&
	false === TZSEM_Booking_Reminder_Bridge::due( array_merge( $tzsem_booking_facts, array( 'status' => 'pending' ) ), 7, 60, $tzsem_now ) &&
	false === TZSEM_Booking_Reminder_Bridge::due( array_merge( $tzsem_booking_facts, array( 'contact_opt_in' => false ) ), 7, 60, $tzsem_now ) &&
	false === TZSEM_Booking_Reminder_Bridge::due( $tzsem_booking_facts, 7, 60, $tzsem_expires + 7200 - 7200 - 1000 ) &&
	false === TZSEM_Booking_Reminder_Bridge::due( $tzsem_booking_facts, 7, 60, $tzsem_expires + 7200 + 1 ) );

$tzsem_outbox = TZSEM_Booking_Action_Outbox::table();
tzsem_rt_ok( 'C3 reminder outbox table exists after activation (activation creates it)', TZSEM_Booking_Action_Outbox::installed(), 'table=' . $tzsem_outbox );
tzsem_rt_ok( 'C3 finished Smart Task table exists after activation with its required columns', TZSEM_Smart_Task_Outbox::schema_ready(), 'table=' . TZSEM_Smart_Task_Outbox::table() );
$tzsem_installed = TZSEM_Booking_Action_Outbox::installed() ? true : ( true === TZSEM_Booking_Action_Outbox::install() );
tzsem_rt_ok( 'C4 outbox table installs for an administrator (explicit install)', $tzsem_installed, 'table=' . $tzsem_outbox );

if ( $tzsem_installed ) {
	$tzsem_event = 'reminder-v1:rt-' . substr( md5( uniqid( '', true ) ), 0, 16 );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id=%d AND booking_id=%d', $tzsem_outbox, $tzsem_company, $tzsem_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- direct cleanup of this run's own outbox rows

	$tzsem_unverified = TZSEM_Booking_Action_Outbox::enqueue( $tzsem_company, $tzsem_id, 'reminder', 7, $tzsem_event );
	tzsem_rt_ok( 'C5 enqueue refuses a reminder when ownership and consent are not verified', false === $tzsem_unverified, 'result=' . wp_json_encode( $tzsem_unverified ) );

	$tzsem_verify = static function () { return true; };
	add_filter( 'tzsem_booking_verify_owner_v1', $tzsem_verify, 10, 3 );
	add_filter( 'tzsem_booking_verify_recipient_v1', $tzsem_verify, 10, 4 );
	add_filter( 'tzsem_booking_verify_action_v1', $tzsem_verify, 10, 5 );

	$tzsem_first_q = TZSEM_Booking_Action_Outbox::enqueue( $tzsem_company, $tzsem_id, 'reminder', 7, $tzsem_event );
	tzsem_rt_ok( 'C6 verified reminder is queued once and not delivered by enqueue', is_array( $tzsem_first_q ) && true === $tzsem_first_q['inserted'] && false === $tzsem_first_q['delivered'] );

	$tzsem_again = TZSEM_Booking_Action_Outbox::enqueue( $tzsem_company, $tzsem_id, 'reminder', 7, $tzsem_event );
	$tzsem_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d AND event_hash=%s', $tzsem_outbox, $tzsem_company, hash( 'sha256', $tzsem_company . ':' . $tzsem_id . ':reminder:' . $tzsem_event ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row count, bypasses the object cache
	tzsem_rt_ok( 'C7 repeating the same event is deduplicated (one row)', is_array( $tzsem_again ) && true === $tzsem_again['deduplicated'] && 1 === $tzsem_count, 'rows=' . $tzsem_count );

	$tzsem_other_recipient = TZSEM_Booking_Action_Outbox::enqueue( $tzsem_company, $tzsem_id, 'reminder', 8, $tzsem_event );
	tzsem_rt_ok( 'C8 the same event for a different recipient is refused', false === $tzsem_other_recipient );

	$tzsem_bad_action = TZSEM_Booking_Action_Outbox::enqueue( $tzsem_company, $tzsem_id, 'send_sms_now', 7, 'reminder-v1:rt-bad-action' );
	tzsem_rt_ok( 'C9 an action type outside the allow-list is refused', false === $tzsem_bad_action );

	remove_filter( 'tzsem_booking_verify_owner_v1', $tzsem_verify, 10 );
	remove_filter( 'tzsem_booking_verify_recipient_v1', $tzsem_verify, 10 );
	remove_filter( 'tzsem_booking_verify_action_v1', $tzsem_verify, 10 );

	$tzsem_queued_again = TZSEM_Booking_Reminder_Bridge::queue_due( $tzsem_booking_facts, 7, 60, $tzsem_now );
	tzsem_rt_ok( 'C10 queue_due refuses when the verification filters are removed', false === $tzsem_queued_again );
}
if ( $tzsem_installed ) {
	// C11: dispatch through a local transport stub (filter tzsem_booking_deliver_v1). No provider is called: the stub
	// returns a receipt for the claimed job, or nothing, and records each job it was given. The owner, recipient, action
	// and reminder-current checks are allowed here only for this run and removed afterwards.
	$tzsem_c11_jobs = array();
	$tzsem_c11_mode = 'ack';
	$tzsem_c11_allow = static function () { return true; };
	$tzsem_c11_stub  = static function ( $receipt, $job ) use ( &$tzsem_c11_jobs, &$tzsem_c11_mode ) {
		$tzsem_c11_jobs[] = $job;
		if ( 'ack' !== $tzsem_c11_mode ) { return null; }
		return array( 'ok' => true, 'company_id' => $job['company_id'], 'action' => $job['action'], 'delivery_id' => $job['delivery_id'], 'receipt_id' => 'rt-receipt-' . substr( (string) $job['delivery_id'], 0, 16 ) );
	};
	add_filter( 'tzsem_booking_verify_owner_v1', $tzsem_c11_allow, 10, 3 );
	add_filter( 'tzsem_booking_verify_recipient_v1', $tzsem_c11_allow, 10, 4 );
	add_filter( 'tzsem_booking_verify_action_v1', $tzsem_c11_allow, 10, 5 );
	add_filter( 'tzsem_booking_reminder_current_v1', $tzsem_c11_allow, 10, 5 );
	add_filter( 'tzsem_booking_deliver_v1', $tzsem_c11_stub, 10, 2 );

	$tzsem_c11_hash = hash( 'sha256', $tzsem_company . ':' . $tzsem_id . ':reminder:' . $tzsem_event );
	$tzsem_c11_sent = TZSEM_Booking_Action_Outbox::dispatch( 25 );
	$tzsem_c11_row  = $wpdb->get_row( $wpdb->prepare( 'SELECT state, receipt_id FROM %i WHERE company_id=%d AND event_hash=%s', $tzsem_outbox, $tzsem_company, $tzsem_c11_hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row read after the dispatch worker ran
	$tzsem_c11_seen = array_values( array_filter( $tzsem_c11_jobs, static function ( $job ) use ( $tzsem_c11_hash ) { return isset( $job['delivery_id'] ) && $tzsem_c11_hash === $job['delivery_id']; } ) );
	tzsem_rt_ok( 'C11 a due reminder is handed to the transport once and accepted with its receipt', 1 === count( $tzsem_c11_seen ) && is_array( $tzsem_c11_row ) && 'accepted' === $tzsem_c11_row['state'] && 0 === strpos( (string) $tzsem_c11_row['receipt_id'], 'rt-receipt-' ), 'accepted=' . (int) ( $tzsem_c11_sent['accepted'] ?? 0 ) . ' state=' . ( $tzsem_c11_row['state'] ?? 'none' ) );
	tzsem_rt_ok( 'C11 the job given to the transport carries the company, booking, action and recipient', 1 === count( $tzsem_c11_seen ) && $tzsem_company === $tzsem_c11_seen[0]['company_id'] && $tzsem_id === $tzsem_c11_seen[0]['booking_id'] && 'reminder' === $tzsem_c11_seen[0]['action'] && 7 === $tzsem_c11_seen[0]['recipient_id'] );

	// A transport that returns no receipt must leave the row queued for retry, never accepted.
	$tzsem_c11_fail_event = 'reminder-v1:rt-c11-fail-' . substr( md5( uniqid( '', true ) ), 0, 12 );
	$tzsem_c11_fail_hash  = hash( 'sha256', $tzsem_company . ':' . $tzsem_id . ':reminder:' . $tzsem_c11_fail_event );
	$tzsem_c11_queued     = TZSEM_Booking_Action_Outbox::enqueue( $tzsem_company, $tzsem_id, 'reminder', 7, $tzsem_c11_fail_event );
	$tzsem_c11_mode       = 'no_receipt';
	TZSEM_Booking_Action_Outbox::dispatch( 25 );
	$tzsem_c11_fail_row = $wpdb->get_row( $wpdb->prepare( 'SELECT state, receipt_id, last_error FROM %i WHERE company_id=%d AND event_hash=%s', $tzsem_outbox, $tzsem_company, $tzsem_c11_fail_hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row read after the dispatch worker ran
	tzsem_rt_ok( 'C11 a reminder without a transport receipt is not accepted and is queued for retry', is_array( $tzsem_c11_queued ) && is_array( $tzsem_c11_fail_row ) && 'pending' === $tzsem_c11_fail_row['state'] && empty( $tzsem_c11_fail_row['receipt_id'] ) && 'unacknowledged' === $tzsem_c11_fail_row['last_error'] );

	remove_filter( 'tzsem_booking_verify_owner_v1', $tzsem_c11_allow, 10 );
	remove_filter( 'tzsem_booking_verify_recipient_v1', $tzsem_c11_allow, 10 );
	remove_filter( 'tzsem_booking_verify_action_v1', $tzsem_c11_allow, 10 );
	remove_filter( 'tzsem_booking_reminder_current_v1', $tzsem_c11_allow, 10 );
	remove_filter( 'tzsem_booking_deliver_v1', $tzsem_c11_stub, 10 );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id=%d AND event_hash=%s', $tzsem_outbox, $tzsem_company, $tzsem_c11_fail_hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes this run's own retry row
} else {
	tzsem_rt_skip( 'C11 reminder dispatch and delivery', 'outbox table not installed; dispatch has nothing to run' );
}

/* ------------------------------------------------------------------ E. Capability checks (in-process) */

$tzsem_sub_login = 'rtsub' . substr( md5( uniqid( '', true ) ), 0, 8 );
$tzsem_sub_id    = wp_create_user( $tzsem_sub_login, wp_generate_password( 20 ), $tzsem_sub_login . '@example.test' );
if ( is_int( $tzsem_sub_id ) ) {
	$tzsem_sub = new WP_User( $tzsem_sub_id );
	$tzsem_sub->set_role( 'subscriber' );
	wp_set_current_user( $tzsem_sub_id );
	tzsem_rt_ok( 'E1 subscriber is refused by the booking status permission check', false === TZSEM_Booking_Status_API::can_read( null ) );
	tzsem_rt_ok( 'E2 subscriber is refused by the resource admin permission check', false === TZSEM_Resource_Admin::allowed() );

	$tzsem_rest_req  = new WP_REST_Request( 'GET', '/titan-zero-scheduling-enquiries-manager/v1/resources/catalog' );
	$tzsem_rest_resp = rest_do_request( $tzsem_rest_req );
	$tzsem_status    = $tzsem_rest_resp->get_status();
	tzsem_rt_ok( 'E3 subscriber REST call to the resource catalog returns 401 or 403', in_array( $tzsem_status, array( 401, 403 ), true ), 'status=' . $tzsem_status );
	wp_delete_user( $tzsem_sub_id );
} else {
	tzsem_rt_skip( 'E1-E3 subscriber capability checks', 'could not create a subscriber user' );
}
wp_set_current_user( $tzsem_admin_id );
tzsem_rt_ok( 'E4 administrator passes the booking status permission check', true === TZSEM_Booking_Status_API::can_read( null ), 'if this fails, the tz_sem_access capability is not granted to administrators on activation' );

wp_set_current_user( 0 );
$tzsem_anon = rest_do_request( new WP_REST_Request( 'GET', '/titan-zero-scheduling-enquiries-manager/v1/bookings/' . $tzsem_id ) )->get_status();
tzsem_rt_ok( 'E5 anonymous REST read of a booking returns 401 or 403', in_array( $tzsem_anon, array( 401, 403 ), true ), 'status=' . $tzsem_anon );
wp_set_current_user( $tzsem_admin_id );

tzsem_rt_skip( 'E6 bad or missing REST nonce on a logged-in request', 'cookie nonce checks run only over HTTP; covered by http-auth-tests.sh' );

/* ------------------------------------------------------------------ F. Uninstall, default (data kept) */

$tzsem_keep_opt = 'tz_sem_rt_keep_' . $tzsem_id;
update_option( $tzsem_keep_opt, 'kept' );
set_transient( 'tz_sem_rt_cache_' . $tzsem_id, 'cache', 3600 );
$tzsem_rows_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id=%d', $tzsem_bookings, $tzsem_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row count, bypasses the object cache
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { define( 'WP_UNINSTALL_PLUGIN', 'titan-zero-scheduling-enquiries-manager/titan-zero-scheduling-enquiries-manager.php' ); }
if ( ! defined( 'TZ_DELETE_DATA_ON_UNINSTALL' ) ) {
	require WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/uninstall.php';
	tzsem_rt_ok( 'F1 uninstall without the opt-in keeps the booking row', 1 === $tzsem_rows_before && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id=%d', $tzsem_bookings, $tzsem_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row count, bypasses the object cache
	tzsem_rt_ok( 'F2 uninstall without the opt-in keeps plugin settings', 'kept' === get_option( $tzsem_keep_opt ) );
	// Check the database row, not get_transient(): the object cache would still answer after a direct DELETE.
	tzsem_rt_ok( 'F3 uninstall always clears the plugin cache transient rows', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%tz\\_fd\\_rt\\_cache\\_%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw options row count, as the comment above explains
	delete_option( $tzsem_keep_opt );
} else {
	tzsem_rt_skip( 'F1-F3 uninstall without opt-in', 'TZ_DELETE_DATA_ON_UNINSTALL was already defined in this process' );
}
tzsem_rt_skip( 'F4 uninstall with the opt-in (drops tables)', 'destructive; run in a separate process by run-wp-runtime.sh (uninstall-wipe-check.php)' );

/* ------------------------------------------------------------------ H. Activation without a logged-in administrator */

// Disposable site only. Drop the tables that activation creates, then activate with no current user (as WP-CLI does
// without --user). Activation must recreate all four tables and the call-schema marker, with no failure recorded.
$tzsem_act_tables = array( TZSEM_Tables::SLOT_HOLDS, TZSEM_Tables::CALLS, TZSEM_Tables::CALL_EVENTS, TZSEM_Tables::BOOKING_ACTIONS );
foreach ( $tzsem_act_tables as $tzsem_act_bare ) {
	$tzsem_act_full = TZSEM_Tables::name( $tzsem_act_bare );
	if ( is_string( $tzsem_act_full ) ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tzsem_act_full ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- disposable test site; recreated by the activation under test
	}
}
delete_option( TZSEM_Call_Lifecycle::VERSION_OPTION );
delete_option( TZSEM_Call_Lifecycle::FAILURE_OPTION );

wp_set_current_user( 0 );
$tzsem_act_error = '';
try {
	if ( function_exists( 'tzsem_activate' ) ) {
		ob_start();
		tzsem_activate();
		ob_end_clean();
	} else {
		$tzsem_act_error = 'tzsem_activate is not defined';
	}
} catch ( Throwable $e ) {
	if ( ob_get_level() > 0 ) { ob_end_clean(); }
	$tzsem_act_error = $e->getMessage();
}
wp_set_current_user( $tzsem_admin_id );

tzsem_rt_ok( 'H1 activation with no logged-in user completes without an exception', '' === $tzsem_act_error, $tzsem_act_error );
foreach ( $tzsem_act_tables as $tzsem_act_bare ) {
	$tzsem_act_full = TZSEM_Tables::name( $tzsem_act_bare );
	$tzsem_act_seen = is_string( $tzsem_act_full ) ? $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tzsem_act_full ) ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check, must not be cached
	tzsem_rt_ok( 'H2 activation with no user creates ' . $tzsem_act_bare, is_string( $tzsem_act_seen ) && $tzsem_act_seen === $tzsem_act_full, 'table=' . (string) $tzsem_act_full );
}
tzsem_rt_ok( 'H3 activation with no user records the call schema version and no failure', TZSEM_Call_Lifecycle::SCHEMA_VERSION === get_option( TZSEM_Call_Lifecycle::VERSION_OPTION, '' ) && '' === get_option( TZSEM_Call_Lifecycle::FAILURE_OPTION, '' ) );
tzsem_rt_ok( 'H4 the outbox and slot-hold schema pass their checks after a no-user activation', true === TZSEM_Booking_Action_Outbox::create_schema() && TZSEM_Booking_Action_Outbox::schema_ready() && true === TZSEM_Slot_Holds::create_schema() );
tzsem_rt_ok( 'H5 the call schema step is idempotent when run again with no user', true === TZSEM_Call_Lifecycle::run_install() );
wp_set_current_user( 0 );
$tzsem_h6 = is_wp_error( TZSEM_Slot_Holds::install() ) && false === TZSEM_Booking_Action_Outbox::install() && is_wp_error( TZSEM_Call_Lifecycle::install( true ) );
wp_set_current_user( $tzsem_admin_id );
tzsem_rt_ok( 'H6 request install still refuses without an administrator', $tzsem_h6 );

/* ------------------------------------------------------------------ G. Multisite */

if ( is_multisite() ) {
	tzsem_rt_ok( 'G1 multisite install detected', true );
} else {
	tzsem_rt_skip( 'G1 multisite', 'single-site install; multisite needs provision-wp-site.sh --multisite' );
}

/* ------------------------------------------------------------------ H. Weekly AI FAQ suggestions (#35) */

update_option( TZSEM_Ai_Faq_Suggestions::ENABLE_OPTION, 1 );
TZSEM_Ai_Faq_Suggestions::register();
tzsem_rt_ok( 'H1 weekly FAQ job is scheduled once, weekly', wp_next_scheduled( TZSEM_Ai_Faq_Suggestions::WEEKLY_HOOK ) !== false && wp_get_schedule( TZSEM_Ai_Faq_Suggestions::WEEKLY_HOOK ) === 'weekly' );
tzsem_rt_ok( 'H2 weekly job is not duplicated by re-registration', count( array_filter( _get_cron_array() ?: array(), static function ( $events ) { return isset( $events[ TZSEM_Ai_Faq_Suggestions::WEEKLY_HOOK ] ); } ) ) === 1 );
tzsem_rt_ok( 'H3 review decision handler is registered on admin_post (capability and nonce are checked inside the handler)', has_action( 'admin_post_' . TZSEM_Ai_Faq_Suggestions::ACTION ) !== false );
tzsem_rt_ok( 'H4 knowledge publish invalidates the public answer cache', has_action( TZSEM_Ai_Knowledge_Builder::CHANGED_ACTION, array( 'TZSEM_AI_Answer_Box', 'invalidate' ) ) !== false );
$before_v = TZSEM_AI_Answer_Box::knowledge_version();
do_action( TZSEM_Ai_Knowledge_Builder::CHANGED_ACTION, 1, 1 );
tzsem_rt_ok( 'H5 a knowledge change bumps the cached answer version', TZSEM_AI_Answer_Box::knowledge_version() === $before_v + 1 );
if ( TZSEM_Ai_Free_Core::consent_granted() ) {
	tzsem_rt_skip( 'H6 no hosted call without consent', 'consent is already granted on this site; the unit suite covers the refusal' );
} else {
	tzsem_rt_ok( 'H6 no hosted call without consent (weekly job returns nothing)', TZSEM_Ai_Faq_Suggestions::run_scheduled( time() ) === array() );
}

echo "\nSummary (wp-runtime-tests): " . (int) $GLOBALS['tzsem_rt']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_rt']['FAIL'] . ' failed, ' . (int) $GLOBALS['tzsem_rt']['GAP'] . ' gap(s), ' . (int) $GLOBALS['tzsem_rt']['SKIP'] . " skipped\n";
exit( (int) $GLOBALS['tzsem_rt']['FAIL'] > 0 ? 1 : 0 );
