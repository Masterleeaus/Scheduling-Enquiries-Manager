<?php
/**
 * Runtime checks for client portal session switching and session-scoped exposure (issue #334).
 *
 * Run inside a disposable WordPress site, via WP-CLI:
 *   wp eval-file tests/runtime/portal-session-switch-tests.php --user=1
 * Driven by tests/runtime/run-wp-runtime.sh. Not shipped in the plugin.
 *
 * Output: one line per check, "PASS|FAIL name -- detail". Exit 1 when any check fails.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_ps'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzsem_ps_check( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_ps'][ $ok ? 'PASS' : 'FAIL' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

if ( ! class_exists( 'TZSEM_Client_Portal' ) || ! class_exists( 'TZSEM_Scoped_Store' ) ) {
	echo "FAIL portal-session -- client portal classes not loaded\n";
	exit( 1 );
}

wp_set_current_user( 1 );
$tzsem_ps_company = (int) TZSEM_Scoped_Store::company_id();
tzsem_ps_check( 'P0 company resolves for the admin', $tzsem_ps_company > 0, 'company=' . $tzsem_ps_company );

$tzsem_ps_a = 'ClientA' . substr( md5( uniqid( '', true ) ), 0, 20 );   // letters and digits, valid token shape
$tzsem_ps_b = 'ClientB' . substr( md5( uniqid( '', true ) ), 0, 20 );
$tzsem_ps_c = 'ClientC' . substr( md5( uniqid( '', true ) ), 0, 20 );
$tzsem_ps_email_a = 'portal-a-' . substr( md5( $tzsem_ps_a ), 0, 8 ) . '@example.test';
$tzsem_ps_email_b = 'portal-b-' . substr( md5( $tzsem_ps_b ), 0, 8 ) . '@example.test';
$tzsem_ps_cookie  = TZSEM_Client_Portal::COOKIE;

$tzsem_ps_store = function ( $token, $identity ) {
	if ( is_array( $identity ) ) { TZSEM_Portal_Identity_Store::create( 'session', $token, $identity, TZSEM_Client_Portal::SESSION_TTL ); }
	else { set_transient( TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::SESSION_PREFIX, $token ), $identity, TZSEM_Client_Portal::SESSION_TTL ); }
};
$tzsem_ps_read_as = function ( $token ) use ( $tzsem_ps_cookie ) {
	$_COOKIE[ $tzsem_ps_cookie ] = $token;
	return TZSEM_Client_Portal::session_email();
};

$tzsem_ps_store( $tzsem_ps_a, array( 'email' => $tzsem_ps_email_a, 'company_id' => $tzsem_ps_company ) );
tzsem_ps_check( 'P1 a session for this company returns its client email', $tzsem_ps_read_as( $tzsem_ps_a ) === $tzsem_ps_email_a );

// P2: a session stored for another company is refused, even with the right token.
$tzsem_ps_store( $tzsem_ps_c, array( 'email' => $tzsem_ps_email_b, 'company_id' => $tzsem_ps_company + 999 ) );
tzsem_ps_check( 'P2 a session issued for another company returns no email', '' === $tzsem_ps_read_as( $tzsem_ps_c ) );

// P3: an email-only (legacy) session is refused.
$tzsem_ps_legacy = 'LegacyD' . substr( md5( uniqid( '', true ) ), 0, 20 );
$tzsem_ps_store( $tzsem_ps_legacy, $tzsem_ps_email_a );
tzsem_ps_check( 'P3 a legacy email-only session returns no email', '' === $tzsem_ps_read_as( $tzsem_ps_legacy ) );

// P4: malformed and unknown cookies return nothing.
tzsem_ps_check( 'P4 a short cookie value is refused without a lookup', '' === $tzsem_ps_read_as( 'short' ) );
tzsem_ps_check( 'P4 a cookie with symbols is refused', '' === $tzsem_ps_read_as( 'abc-def_ghi.jkl' ) );
tzsem_ps_check( 'P4 an unknown well-formed token returns no email', '' === $tzsem_ps_read_as( 'NoSuchSession' . substr( md5( uniqid( '', true ) ), 0, 20 ) ) );

// P5: switching sessions ends the previous session in this browser.
$tzsem_ps_store( $tzsem_ps_b, array( 'email' => $tzsem_ps_email_b, 'company_id' => $tzsem_ps_company ) );
$tzsem_ps_new_b = TZSEM_Client_Portal::open_session( array( 'email' => $tzsem_ps_email_b, 'company_id' => $tzsem_ps_company ), $tzsem_ps_a );
tzsem_ps_check( 'P5 opening a session for client B ends client A session in the same browser', '' === $tzsem_ps_read_as( $tzsem_ps_a ) );
tzsem_ps_check( 'P5 the new session is for client B only', $tzsem_ps_read_as( $tzsem_ps_new_b ) === $tzsem_ps_email_b );
tzsem_ps_check( 'P5 the new session token is not the old one', $tzsem_ps_new_b !== $tzsem_ps_a && TZSEM_Client_Portal::is_token( $tzsem_ps_new_b ) );

// P6: a stale or forged previous cookie does not delete anything else.
$tzsem_ps_other = 'OtherE' . substr( md5( uniqid( '', true ) ), 0, 20 );
$tzsem_ps_store( $tzsem_ps_other, array( 'email' => $tzsem_ps_email_a, 'company_id' => $tzsem_ps_company ) );
TZSEM_Client_Portal::open_session( array( 'email' => $tzsem_ps_email_b, 'company_id' => $tzsem_ps_company ), 'not-a-token' );
tzsem_ps_check( 'P6 a malformed previous cookie leaves other sessions alone', $tzsem_ps_read_as( $tzsem_ps_other ) === $tzsem_ps_email_a );
TZSEM_Client_Portal::open_session( array( 'email' => $tzsem_ps_email_b, 'company_id' => $tzsem_ps_company ), '' );
tzsem_ps_check( 'P6 an empty previous cookie leaves other sessions alone', $tzsem_ps_read_as( $tzsem_ps_other ) === $tzsem_ps_email_a );

// P7: sign-out ends the session (the logout handler deletes the same transient).
TZSEM_Portal_Identity_Store::revoke( 'session', $tzsem_ps_new_b );
tzsem_ps_check( 'P7 after sign-out the client B session returns no email', '' === $tzsem_ps_read_as( $tzsem_ps_new_b ) );

// P8: a session for one client never returns another client's bookings. The portal reads only session_email().
$tzsem_ps_session_a = TZSEM_Client_Portal::open_session( array( 'email' => $tzsem_ps_email_a, 'company_id' => $tzsem_ps_company ) );
$tzsem_ps_email_seen = $tzsem_ps_read_as( $tzsem_ps_session_a );
$tzsem_ps_records = TZSEM_Client_Portal::records_for( $tzsem_ps_email_seen );
tzsem_ps_check( 'P8 records for the session are scoped to the session client', $tzsem_ps_email_seen === $tzsem_ps_email_a && is_array( $tzsem_ps_records['bookings'] ) );

// P9/P10: customer record exposure. Each client sees only their own booking rows, never another client's.
global $wpdb;
$tzsem_ps_table  = $wpdb->prefix . TZSEM_Bookings::TABLE;
$tzsem_ps_forms  = $wpdb->prefix . TZSEM_Tables::FORMS;
$tzsem_ps_form   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE company_id=%d ORDER BY id LIMIT 1', $tzsem_ps_forms, $tzsem_ps_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup lookup
$tzsem_ps_when   = gmdate( 'Y-m-d', strtotime( '+30 days' ) );
$tzsem_ps_ids    = array();
foreach ( array( $tzsem_ps_email_a, $tzsem_ps_email_b ) as $tzsem_ps_mail ) {
	$tzsem_ps_posted = serialize( array( 'name' => 'Portal ' . $tzsem_ps_mail, 'email' => $tzsem_ps_mail, 'apps' => array( array( 'date' => $tzsem_ps_when, 'slot' => '', 'service' => 'Visit' ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- plugin's own stored format
	$wpdb->insert( $tzsem_ps_table, array( 'company_id' => $tzsem_ps_company, 'formid' => $tzsem_ps_form, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1', 'notifyto' => $tzsem_ps_mail, 'posted_data' => $tzsem_ps_posted, 'data' => 'PORTAL', 'whoadded' => '1' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture row
	$tzsem_ps_ids[ $tzsem_ps_mail ] = (int) $wpdb->insert_id;
}
// A corrupt/mis-mapped booking is not the form owner's record merely because it references that form.
$tzsem_ps_foreign_posted = serialize( array( 'email' => $tzsem_ps_email_a, 'apps' => array( array( 'date' => $tzsem_ps_when, 'slot' => '09:00/10:00', 'service' => 'Foreign visit' ) ) ) );
$wpdb->insert( $tzsem_ps_table, array( 'company_id' => $tzsem_ps_company + 999, 'formid' => $tzsem_ps_form, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1', 'notifyto' => $tzsem_ps_email_a, 'posted_data' => $tzsem_ps_foreign_posted, 'data' => 'PORTAL_FOREIGN', 'whoadded' => '1' ) );
$tzsem_ps_foreign_id = (int) $wpdb->insert_id;
$tzsem_ps_ids_a = wp_list_pluck( TZSEM_Client_Portal::records_for( $tzsem_ps_email_a )['bookings'], 'booking_id' );
$tzsem_ps_ids_b = wp_list_pluck( TZSEM_Client_Portal::records_for( $tzsem_ps_email_b )['bookings'], 'booking_id' );
tzsem_ps_check( 'P9 client A sees their own booking', in_array( $tzsem_ps_ids[ $tzsem_ps_email_a ], array_map( 'intval', $tzsem_ps_ids_a ), true ), 'ids=' . implode( ',', $tzsem_ps_ids_a ) );
tzsem_ps_check( 'P10 client A does not see client B booking', ! in_array( $tzsem_ps_ids[ $tzsem_ps_email_b ], array_map( 'intval', $tzsem_ps_ids_a ), true ) );
tzsem_ps_check( 'P10 client B sees their own booking and not client A', in_array( $tzsem_ps_ids[ $tzsem_ps_email_b ], array_map( 'intval', $tzsem_ps_ids_b ), true ) && ! in_array( $tzsem_ps_ids[ $tzsem_ps_email_a ], array_map( 'intval', $tzsem_ps_ids_b ), true ) );
tzsem_ps_check( 'P11 mismatched foreign booking owner cannot borrow the current company form to leak records', $tzsem_ps_foreign_id > 0 && ! in_array( $tzsem_ps_foreign_id, array_map( 'intval', $tzsem_ps_ids_a ), true ) );
$wpdb->delete( $tzsem_ps_table, array( 'id' => $tzsem_ps_foreign_id ) );
foreach ( $tzsem_ps_ids as $tzsem_ps_row_id ) {
	$wpdb->delete( $tzsem_ps_table, array( 'id' => $tzsem_ps_row_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes this test's fixture rows
}

TZSEM_Portal_Identity_Store::erase_for( $tzsem_ps_email_a );
TZSEM_Portal_Identity_Store::erase_for( $tzsem_ps_email_b );
delete_transient( TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::SESSION_PREFIX, $tzsem_ps_legacy ) );
unset( $_COOKIE[ $tzsem_ps_cookie ] );
echo "\nSummary (portal-session-switch-tests): " . (int) $GLOBALS['tzsem_ps']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_ps']['FAIL'] . " failed\n";
exit( $GLOBALS['tzsem_ps']['FAIL'] > 0 ? 1 : 0 );
