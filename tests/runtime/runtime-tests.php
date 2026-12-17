<?php
/**
 * Runtime checks for Scheduling & Enquiries Manager 3.0.128 r21 on the disposable test site.
 * Run: wp --allow-root eval-file runtime-tests.php   (not shipped in the plugin)
 */
// Resolves against the active WordPress install (WP_PLUGIN_DIR), not a fixed server path.
if ( ! defined( 'WP_PLUGIN_DIR' ) ) { echo "FAIL harness -- run through WP-CLI\n"; exit( 1 ); }
$tzsem_local_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array( 'class-tzsem-tables.php', 'class-tzsem-intake-mode.php', 'class-tzsem-final-booking-write.php', 'class-tzsem-transaction-storage.php', 'class-tzsem-booking-create-transaction.php', 'class-tzsem-privacy-exporter.php' ) as $tzsem_local_file ) {
    require_once $tzsem_local_inc . $tzsem_local_file;
}
global $wpdb;
$GLOBALS['rt_pass'] = 0; $GLOBALS['rt_fail'] = 0;
function rt_check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['rt_pass']++; } else { $GLOBALS['rt_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

wp_set_current_user( 1 );
$company = (int) TZSEM_Scoped_Store::company_id();
rt_check( 'company resolves for admin', $company > 0, 'company=' . $company );

$email  = 'rt-' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '@example.test';
$table  = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$count  = function () use ( $wpdb, $table, $company ) {
    return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE company_id = %d", $company ) );
};

// 1. Successful create through the real transaction.
$before = $count();
$params = array( 'formid' => 1, 'name' => 'RT Test', 'email' => $email, 'notes' => 'runtime test' );
$row    = array(
    'formid' => 1, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1',
    'notifyto' => $email, 'posted_data' => serialize( $params ), 'data' => 'RT TEST', 'whoadded' => '1',
);
$res = TZSEM_Booking_Create_Transaction::create( $wpdb, $company, $row, $params, TZSEM_Intake_Mode::MODE_INSTANT );
rt_check( 'create returns success', isset( $res['status'] ) && 'success' === $res['status'], 'status=' . ( $res['status'] ?? 'none' ) );
rt_check( 'create adds exactly one row', $count() === $before + 1, 'before=' . $before . ' after=' . $count() );
$new_id = (int) ( $res['id'] ?? 0 );
$stored = $wpdb->get_row( $wpdb->prepare( "SELECT company_id, posted_data FROM $table WHERE id = %d", $new_id ) );
rt_check( 'stored row carries the company id', $stored && (int) $stored->company_id === $company );
rt_check( 'stored payload includes the item number', $stored && false !== strpos( $stored->posted_data, 'itemnumber' ) );

// 2. A write for a company that does not exist must fail and leave no row behind.
$before2 = $count();
$bad = TZSEM_Booking_Create_Transaction::create( $wpdb, 0, $row, $params, TZSEM_Intake_Mode::MODE_INSTANT );
rt_check( 'create with invalid company fails closed', isset( $bad['status'] ) && 'failed' === $bad['status'] );
rt_check( 'failed create leaves no orphan row', $count() === $before2 );

// 3. Privacy export finds the test booking by its email.
$export = TZSEM_Privacy_Exporter::export( $email, 1 );
$items  = isset( $export['data'] ) ? $export['data'] : array();
rt_check( 'export returns the booking', ! empty( $items ) && true === ( $export['done'] ?? false ), 'items=' . count( $items ) );

// 4. Invalid export input matches nothing.
$none = TZSEM_Privacy_Exporter::export( '', 1 );
rt_check( 'export with empty email returns no data', empty( $none['data'] ?? array() ) );

// 5. Erase deletes the booking records for that address and reports it.
$erase = TZSEM_Privacy_Exporter::erase( $email, 1 );
rt_check( 'erase reports the booking as removed', true === ( $erase['items_removed'] ?? false ) && true === ( $erase['done'] ?? false ), json_encode( $erase['messages'] ?? array() ) );
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE LOWER(notifyto) = %s", $email ) );
rt_check( 'no booking rows remain for the erased address', 0 === $left, 'remaining=' . $left );
rt_check( 'erase leaves the other bookings for the company alone', $count() >= $before, 'before=' . $before . ' now=' . $count() );

// 6. Erase with empty input removes nothing.
$before3 = $count();
TZSEM_Privacy_Exporter::erase( '', 1 );
rt_check( 'erase with empty email removes nothing', $count() === $before3 );

require_once $tzsem_local_inc . 'class-tzsem-signed-request.php';
// 7. Missed-call request signatures (HMAC-SHA256 over timestamp.body, 300 s window, replay refused).
if ( class_exists( 'TZSEM_Signed_Request' ) ) {
    $secret = TZSEM_Signed_Request::new_secret();
    $body   = '{"event":"missed","from":"+61400000000"}';
    $now    = time();
    $ts     = (string) $now;
    $sig    = 'sha256=' . hash_hmac( 'sha256', $ts . '.' . $body, $secret );
    rt_check( 'generated secret is 64 characters', 64 === strlen( $secret ) );
    rt_check( 'valid signature is accepted', TZSEM_Signed_Request::signature_valid( $secret, $ts, $sig, $body, $now ) );
    rt_check( 'tampered body is refused', ! TZSEM_Signed_Request::signature_valid( $secret, $ts, $sig, $body . ' ', $now ) );
    rt_check( 'stale timestamp is refused', ! TZSEM_Signed_Request::signature_valid( $secret, (string) ( $now - 1000 ), 'sha256=' . hash_hmac( 'sha256', ( $now - 1000 ) . '.' . $body, $secret ), $body, $now ) );
    rt_check( 'short secret fails closed', ! TZSEM_Signed_Request::signature_valid( '0123', $ts, $sig, $body, $now ) );
    rt_check( 'missing sha256 prefix is refused', ! TZSEM_Signed_Request::signature_valid( $secret, $ts, substr( $sig, 7 ), $body, $now ) );
    $replay_sig = 'sha256=' . hash_hmac( 'sha256', 'rt-replay-' . $ts, $secret );
    rt_check( 'first use of a signature is claimed', TZSEM_Signed_Request::claim_signature( $replay_sig ) );
    rt_check( 'repeated signature is refused', ! TZSEM_Signed_Request::claim_signature( $replay_sig ) );
    $claim_key = TZSEM_Signed_Request::claim_key( $replay_sig );
    rt_check( 'claim stores a hash key, not the raw signature', false === strpos( $claim_key, $replay_sig ) && 0 === strpos( $claim_key, 'tz_sem_sig_' ) );
    $expired_sig = 'sha256=' . hash_hmac( 'sha256', 'rt-expired-' . $ts, $secret );
    rt_check( 'signature claimed at t', TZSEM_Signed_Request::claim_signature( $expired_sig, $now ) );
    rt_check( 'claim still held inside REPLAY_TTL', ! TZSEM_Signed_Request::claim_signature( $expired_sig, $now + TZSEM_Signed_Request::REPLAY_TTL - 1 ) );
    rt_check( 'expired claim can be reclaimed once', TZSEM_Signed_Request::claim_signature( $expired_sig, $now + TZSEM_Signed_Request::REPLAY_TTL ) );
    rt_check( 'reclaimed claim is held again', ! TZSEM_Signed_Request::claim_signature( $expired_sig, $now + TZSEM_Signed_Request::REPLAY_TTL + 1 ) );
    delete_option( $claim_key );
    delete_option( TZSEM_Signed_Request::claim_key( $expired_sig ) );

    // 8. Refused requests never claim a slot (issue #52). Drives the missed-call permission callback directly.
    $claim_rows = function () use ( $wpdb ) {
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '" . $wpdb->esc_like( TZSEM_Signed_Request::CLAIM_PREFIX ) . "%'" );
    };
    if ( class_exists( 'TZSEM_MissedCall' ) ) {
        $addon = ( new ReflectionClass( 'TZSEM_MissedCall' ) )->newInstanceWithoutConstructor();
        $refuse = function ( $ts, $sig ) use ( $addon, $body ) {
            $req = new WP_REST_Request( 'POST', '/titan-zero-scheduling-enquiries-manager/v1/missed-call' );
            $req->set_header( 'content-type', 'application/json' );
            $req->set_body( $body );
            $req->set_body_params( json_decode( $body, true ) );
            if ( null !== $ts ) { $req->set_header( 'x-tzfd-timestamp', $ts ); }
            if ( null !== $sig ) { $req->set_header( 'x-tzfd-signature', $sig ); }
            return $addon->rest_permission( $req );
        };
        $wrong_sig = 'sha256=' . str_repeat( '0', 64 );
        $stale_ts  = (string) ( $now - 1000 );
        $cases = array(
            'wrong signature is refused' => array( $ts, $wrong_sig ),
            'missing signature is refused' => array( $ts, null ),
            'malformed timestamp is refused' => array( 'not-a-time', $wrong_sig ),
            'stale timestamp is refused' => array( $stale_ts, 'sha256=' . hash_hmac( 'sha256', $stale_ts . '.' . $body, $secret ) ),
        );
        foreach ( $cases as $label => $case ) {
            $before_rows = $claim_rows();
            $result      = $refuse( $case[0], $case[1] );
            rt_check( $label, is_wp_error( $result ) && 401 === ( $result->get_error_data()['status'] ?? 0 ), is_wp_error( $result ) ? $result->get_error_code() : 'not an error' );
            rt_check( $label . ' without claiming', $claim_rows() === $before_rows, 'rows before=' . $before_rows . ' after=' . $claim_rows() );
        }

        // 9. The claim store stays bounded: an expired claim is purged. The purge runs on about 1 call in 20, so retry.
        $purge_sig = 'sha256=' . hash_hmac( 'sha256', 'rt-purge-' . $ts, $secret );
        TZSEM_Signed_Request::claim_signature( $purge_sig, $now - TZSEM_Signed_Request::REPLAY_TTL - 5 );
        $purged = 0;
        for ( $i = 0; $i < 500 && 0 === $purged; $i++ ) { $purged = TZSEM_Signed_Request::purge_expired( $now ); }
        $still_there = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", TZSEM_Signed_Request::claim_key( $purge_sig ) ) );
        rt_check( 'expired claim is purged from the store', 0 === $still_there && $purged >= 1, 'purged=' . $purged );

        // 10. A STOP or START sent to the missed-call route reaches the shared outbox, which sends booking texts and
        // replies (#358, deferred to #533). A STOP stored by the replies route also stops the missed-call text.
        if ( class_exists( 'TZSEM_Outbox' ) && class_exists( 'TZSEM_Contact_Rules' ) ) {
            $mc_number = '+6149' . wp_rand( 1000000, 9999999 );
            $mc_local  = TZSEM_MissedCall::normalise_number( $mc_number );
            $mc_stop   = TZSEM_MissedCall::handle( array( 'event' => 'inbound_sms', 'from' => $mc_number, 'body' => 'STOP' ) );
            rt_check( 'missed-call STOP is acknowledged', 'opted_out' === ( $mc_stop['result'] ?? '' ), wp_json_encode( $mc_stop ) );
            rt_check( 'missed-call STOP reaches the shared outbox', TZSEM_Outbox::is_opted_out( $mc_number ) );
            rt_check( 'shared outbox refuses a booking text after a missed-call STOP', '' === TZSEM_Outbox::queue( 'sms', $mc_number, 'Your booking is confirmed.', 0, 'rt' ) );
            $mc_start = TZSEM_MissedCall::handle( array( 'event' => 'inbound_sms', 'from' => $mc_number, 'body' => 'START' ) );
            rt_check( 'missed-call START is acknowledged', 'opted_in' === ( $mc_start['result'] ?? '' ), wp_json_encode( $mc_start ) );
            rt_check( 'missed-call START clears the shared outbox opt-out', ! TZSEM_Outbox::is_opted_out( $mc_number ) );
            // A STOP stored only in the shared outbox (as the replies route stores it) blocks the missed-call text.
            TZSEM_Outbox::opt_out( $mc_number );
            $mc_call = TZSEM_MissedCall::handle( array( 'event' => 'missed_call', 'from' => $mc_number, 'status' => 'missed' ) );
            rt_check( 'missed call is not texted after a STOP on the replies route', 'opted_out' === ( $mc_call['result'] ?? '' ), wp_json_encode( $mc_call ) );
            TZSEM_Outbox::opt_in( $mc_number );
            $mc_list = get_option( TZSEM_MissedCall::OPTOUT_OPTION, array() );
            update_option( TZSEM_MissedCall::OPTOUT_OPTION, array_values( array_diff( is_array( $mc_list ) ? $mc_list : array(), array( $mc_local ) ) ), false );
        } else {
            rt_check( 'shared outbox classes are loaded for the missed-call opt-out checks', false, 'TZSEM_Outbox or TZSEM_Contact_Rules not found' );
        }
    } else {
        rt_check( 'missed-call addon class is loaded for the refusal checks', false, 'TZSEM_MissedCall not found' );
    }
} else {
    rt_check( 'signed-request class is loaded', false, 'TZSEM_Signed_Request not found' );
}

// FAQ knowledge gap detection (issue #36).
require __DIR__ . '/ai-gap-runtime-checks.php';
// Issue #21: FAQ retrieval checks against the real options, transients and filters. Runs before the summary.
$rt_company_before_faq = $company; // the FAQ suite assigns its own $company (a per-run id); keep this suite's tenant
$GLOBALS['tzsem_nested_suite'] = 'runtime-tests';
require __DIR__ . '/faq-retrieval-wp-tests.php';
unset( $GLOBALS['tzsem_nested_suite'] );
$company = $rt_company_before_faq;
// The FAQ suite counts its own checks; fold them in so this suite's exit status covers them.
$GLOBALS['rt_pass'] += (int) $GLOBALS['wp_pass'];
$GLOBALS['rt_fail'] += (int) $GLOBALS['wp_fail'];
// 8. Signed call-events path for missed-call callback tasks (issue #30): credential gate, tenant denial
// before any write, duplicate and replay handling, anonymous caller, and no caller data in the response.
if ( class_exists( 'TZSEM_Telephony_Adapter' ) && class_exists( 'TZSEM_Call_Lifecycle' ) && class_exists( 'TZSEM_Missed_Call_Tasks' ) ) {
    if ( ! TZSEM_Contact_Actions::installed() ) { TZSEM_Contact_Actions::install(); }
    if ( TZSEM_Call_Lifecycle::SCHEMA_VERSION !== get_option( TZSEM_Call_Lifecycle::VERSION_OPTION, '' ) ) { TZSEM_Call_Lifecycle::run_install(); }
    $tc_tag     = 'rt' . substr( md5( uniqid( '', true ) ), 0, 8 );
    // faq-retrieval-wp-tests.php reassigns the global \$company, so take this section's tenant from the active site.
    $tc_company = (int) TZSEM_Scoped_Store::company_id();
    $tc_secret  = str_repeat( 'q', 40 );
    $tc_map     = array(
        'rt-tel-ok'    => array( 'enabled' => true, 'company_id' => $tc_company, 'provider' => 'rt_phone', 'secret' => $tc_secret ),
        'rt-tel-other' => array( 'enabled' => true, 'company_id' => $tc_company + 1000, 'provider' => 'rt_phone', 'secret' => $tc_secret ),
    );
    $tc_filter  = function ( $creds, $key_id ) use ( $tc_map ) { return isset( $tc_map[ $key_id ] ) ? $tc_map[ $key_id ] : $creds; };
    add_filter( 'tzsem_telephony_provider_credentials_v1', $tc_filter, 10, 2 );
    $tc_send = function ( $key_id, $secret, array $payload, $ts = null ) {
        $ts  = null === $ts ? (string) time() : (string) $ts;
        $raw = wp_json_encode( $payload );
        $req = new WP_REST_Request( 'POST', '/titan-zero-scheduling-enquiries-manager/v1/call-events' );
        $req->set_header( 'content-type', 'application/json' );
        $req->set_header( 'x-tzfd-key-id', $key_id );
        $req->set_header( 'x-tzfd-timestamp', $ts );
        $req->set_header( 'x-tzfd-signature', hash_hmac( 'sha256', $ts . '.' . $raw, $secret ) );
        $req->set_body( $raw );
        return TZSEM_Telephony_Adapter::receive( $req );
    };
    $tc_status = function ( $r ) { return is_wp_error( $r ) ? (int) ( $r->get_error_data()['status'] ?? 0 ) : $r->get_status(); };
    $tc_tasks  = function ( $call_id ) use ( $wpdb, $tc_company ) {
        $key = TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_id );
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . TZSEM_Contact_Actions::actions_table() . ' WHERE company_id = %d AND dedupe_key = %s', $tc_company, $key ) );
    };
    $tc_calls  = function ( $company_id, $call_id ) use ( $wpdb ) {
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . TZSEM_Call_Lifecycle::tables()['calls'] . ' WHERE company_id = %d AND external_call_hash = %s', $company_id, hash( 'sha256', $call_id ) ) );
    };

    $call_1 = 'CA-' . $tc_tag . '-1';
    $ev_1   = 'EV-' . $tc_tag . '-1';
    $ts_1   = (string) time();
    $r1 = $tc_send( 'rt-tel-ok', $tc_secret, array( 'call_id' => $call_1, 'event_id' => $ev_1, 'event' => 'missed', 'from' => '+61 400 111 222' ), $ts_1 );
    rt_check( 'signed missed call is accepted', 200 === $tc_status( $r1 ), 'status=' . $tc_status( $r1 ) );
    rt_check( 'missed call creates one callback task', 1 === $tc_tasks( $call_1 ) );
    $task_row = $wpdb->get_row( $wpdb->prepare( 'SELECT phone, state, match_status FROM ' . TZSEM_Contact_Actions::actions_table() . ' WHERE company_id = %d AND dedupe_key = %s', $tc_company, TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_1 ) ), ARRAY_A );
    rt_check( 'task stores the E.164 number and an open state', is_array( $task_row ) && '+61400111222' === $task_row['phone'] && 'open' === $task_row['state'] && 'unmatched' === $task_row['match_status'], json_encode( $task_row ) );
    $body_1 = is_wp_error( $r1 ) ? '' : wp_json_encode( $r1->get_data() );
    rt_check( 'response does not expose the caller number', '' !== $body_1 && false === strpos( $body_1, '400111222' ) && false === strpos( $body_1, '+61' ) );

    $r2 = $tc_send( 'rt-tel-ok', $tc_secret, array( 'call_id' => $call_1, 'event_id' => $ev_1, 'event' => 'missed', 'from' => '+61 400 111 222' ) );
    rt_check( 'redelivery with a new signature is accepted', 200 === $tc_status( $r2 ) );
    rt_check( 'redelivered event does not create a second task', 1 === $tc_tasks( $call_1 ) );
    $logged = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . TZSEM_Call_Lifecycle::tables()['events'] . ' WHERE company_id = %d AND external_event_hash = %s', $tc_company, hash( 'sha256', $ev_1 ) ) );
    rt_check( 'incoming provider event id is logged exactly once', 1 === $logged, 'rows=' . $logged );

    $r3 = $tc_send( 'rt-tel-ok', $tc_secret, array( 'call_id' => $call_1, 'event_id' => $ev_1, 'event' => 'missed', 'from' => '+61 400 111 222' ), $ts_1 );
    rt_check( 'identical signed request is answered as replayed', 200 === $tc_status( $r3 ) && ! is_wp_error( $r3 ) && true === ( $r3->get_data()['replayed'] ?? false ) );

    $call_2 = 'CA-' . $tc_tag . '-2';
    $r4 = $tc_send( 'rt-tel-ok', $tc_secret, array( 'call_id' => $call_2, 'event_id' => 'EV-' . $tc_tag . '-2', 'event' => 'missed', 'from' => 'anonymous' ) );
    rt_check( 'anonymous caller still gets a task, with no number stored', 200 === $tc_status( $r4 ) && 1 === $tc_tasks( $call_2 ) );
    $state_2 = $wpdb->get_row( $wpdb->prepare( 'SELECT phone, state FROM ' . TZSEM_Contact_Actions::actions_table() . ' WHERE company_id = %d AND dedupe_key = %s', $tc_company, TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_2 ) ), ARRAY_A );
    rt_check( 'anonymous caller task is marked no_callback_number', is_array( $state_2 ) && '' === $state_2['phone'] && 'no_callback_number' === $state_2['state'], json_encode( $state_2 ) );

    $call_3 = 'CA-' . $tc_tag . '-3';
    $r5 = $tc_send( 'rt-tel-other', $tc_secret, array( 'call_id' => $call_3, 'event_id' => 'EV-' . $tc_tag . '-3', 'event' => 'missed', 'from' => '+61400999888' ) );
    rt_check( 'credential for another business is denied with 403', 403 === $tc_status( $r5 ), 'status=' . $tc_status( $r5 ) );
    rt_check( 'wrong-tenant denial writes no call row for that business', 0 === $tc_calls( $tc_company + 1000, $call_3 ), 'rows=' . $tc_calls( $tc_company + 1000, $call_3 ) );
    rt_check( 'wrong-tenant denial creates no task on this site', 0 === $tc_tasks( $call_3 ) );

    rt_check( 'unknown provider key id is refused with 401', 401 === $tc_status( $tc_send( 'rt-tel-none', $tc_secret, array( 'call_id' => 'CA-x', 'event_id' => 'EV-x', 'event' => 'missed' ) ) ) );
    rt_check( 'wrong signing secret is refused with 401', 401 === $tc_status( $tc_send( 'rt-tel-ok', str_repeat( 'z', 40 ), array( 'call_id' => 'CA-y', 'event_id' => 'EV-y', 'event' => 'missed' ) ) ) );

    // Contact matching: two owner-verified rows for one number are ambiguous and resolve to no customer;
    // one row is only a candidate (never authenticated).
    $tc_candidates = array();
    $tc_cand_filter = function ( $candidates, $company_id, $e164 ) use ( &$tc_candidates ) { return $tc_candidates; };
    add_filter( 'tzsem_missed_call_contact_candidates_v1', $tc_cand_filter, 10, 3 );
    $tc_candidates = array(
        array( 'company_id' => $tc_company, 'customer_id' => 11, 'phone' => '+61400555666' ),
        array( 'company_id' => $tc_company, 'customer_id' => 12, 'phone' => '0400 555 666' ),
    );
    $call_4 = 'CA-' . $tc_tag . '-4';
    $r6 = $tc_send( 'rt-tel-ok', $tc_secret, array( 'call_id' => $call_4, 'event_id' => 'EV-' . $tc_tag . '-4', 'event' => 'missed', 'from' => '+61400555666' ) );
    rt_check( 'ambiguous caller match still creates a task', 200 === $tc_status( $r6 ) && 1 === $tc_tasks( $call_4 ) );
    $amb_row = $wpdb->get_row( $wpdb->prepare( 'SELECT match_status, customer_id FROM ' . TZSEM_Contact_Actions::actions_table() . ' WHERE company_id = %d AND dedupe_key = %s', $tc_company, TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_4 ) ), ARRAY_A );
    rt_check( 'two matching contacts are ambiguous and link no customer', is_array( $amb_row ) && 'ambiguous' === $amb_row['match_status'] && 0 === (int) $amb_row['customer_id'], json_encode( $amb_row ) );

    $tc_candidates = array( array( 'company_id' => $tc_company, 'customer_id' => 11, 'phone' => '+61400555666' ) );
    $call_5 = 'CA-' . $tc_tag . '-5';
    $r7 = $tc_send( 'rt-tel-ok', $tc_secret, array( 'call_id' => $call_5, 'event_id' => 'EV-' . $tc_tag . '-5', 'event' => 'missed', 'from' => '+61400555666' ) );
    $cand_row = $wpdb->get_row( $wpdb->prepare( 'SELECT match_status, customer_id FROM ' . TZSEM_Contact_Actions::actions_table() . ' WHERE company_id = %d AND dedupe_key = %s', $tc_company, TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_5 ) ), ARRAY_A );
    rt_check( 'one matching contact is a candidate only', 200 === $tc_status( $r7 ) && is_array( $cand_row ) && 'candidate' === $cand_row['match_status'] && 11 === (int) $cand_row['customer_id'], json_encode( $cand_row ) );
    remove_filter( 'tzsem_missed_call_contact_candidates_v1', $tc_cand_filter, 10 );

    remove_filter( 'tzsem_telephony_provider_credentials_v1', $tc_filter, 10 );
    $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . TZSEM_Contact_Actions::actions_table() . ' WHERE company_id = %d AND dedupe_key IN (%s, %s, %s, %s, %s)', $tc_company,
        TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_1 ), TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_2 ),
        TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_4 ), TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_5 ),
        TZSEM_Contact_Rules::dedupe_key( $tc_company, 'missed_call', 'rt_phone|' . $call_3 ) ) );
} else {
    rt_check( 'telephony adapter and missed-call tasks are loaded', false, 'classes missing' );
}
// 9. Free AI foundation (#42): real scoped options, real transient cache, real manager check.
$rt_fa_ok = class_exists( 'TZSEM_FAQ_Search' ) && class_exists( 'TZSEM_Answer_Cache' ) && class_exists( 'TZSEM_Scoped_Storage' );
rt_check( 'free AI foundation classes are loaded', $rt_fa_ok );
if ( $rt_fa_ok ) {
    $rt_fa_manager = static function () { return true; };
    $rt_fa_visitor = static function () { return false; };
    $rt_fa_other   = $company + 9000; // a second tenant that has no FAQ of its own
    $rt_fa_st      = new TZSEM_Scoped_Storage();
    $rt_fa_search  = static function ( $c, $can ) use ( $rt_fa_st ) {
        return new TZSEM_FAQ_Search(
            new TZSEM_Knowledge_Store( $rt_fa_st, $c, $can ),
            new TZSEM_Business_Facts( $rt_fa_st, $c, $can ),
            new TZSEM_Answer_Cache(),
            $rt_fa_st,
            null,
            array( 'can_manage' => $can, 'site' => TZSEM_Answer_Cache::site_id() )
        );
    };
    $rt_fa_store = new TZSEM_Knowledge_Store( $rt_fa_st, $company, $rt_fa_manager );
    $rt_fa_saved = $rt_fa_store->save_entry( array( 'question' => 'Do you charge a call out fee?', 'answer' => 'The call out fee is $80.', 'keywords' => array( 'call out', 'fee' ), 'status' => 'approved' ) );
    rt_check( 'manager saves an approved FAQ entry', 'saved' === $rt_fa_saved['code'], 'code=' . $rt_fa_saved['code'] );

    $rt_fa_visitor_store = new TZSEM_Knowledge_Store( $rt_fa_st, $company, $rt_fa_visitor );
    rt_check( 'visitor cannot save a FAQ entry', 'forbidden' === $rt_fa_visitor_store->save_entry( array( 'question' => 'x', 'answer' => 'y', 'status' => 'approved' ) )['code'] );

    $rt_fa_q1 = $rt_fa_search( $company, $rt_fa_manager )->answer( 'how much is the call out fee' );
    $rt_fa_q2 = $rt_fa_search( $company, $rt_fa_manager )->answer( 'how much is the call out fee' );
    rt_check( 'first known request is answered by rules', 'answered' === $rt_fa_q1['status'] && 0 === $rt_fa_q1['model_calls'], 'status=' . $rt_fa_q1['status'] );
    rt_check( 'repeat request is an exact cache hit with zero model calls', 'hit' === $rt_fa_q2['cache'] && 0 === $rt_fa_q2['model_calls'], 'cache=' . $rt_fa_q2['cache'] );

    $rt_fa_other_answer = $rt_fa_search( $rt_fa_other, $rt_fa_manager )->answer( 'how much is the call out fee' );
    rt_check( 'another tenant gets no answer and no cache hit from this tenant', 'answered' !== $rt_fa_other_answer['status'] && 'hit' !== $rt_fa_other_answer['cache'], 'status=' . $rt_fa_other_answer['status'] . ' cache=' . $rt_fa_other_answer['cache'] );

    $rt_fa_fid = $rt_fa_saved['id'];
    $rt_fa_store->save_entry( array( 'id' => $rt_fa_fid, 'question' => 'Do you charge a call out fee?', 'answer' => 'It is now $95.', 'keywords' => array( 'call out', 'fee' ), 'status' => 'approved' ), $rt_fa_store->version() );
    $rt_fa_q3 = $rt_fa_search( $company, $rt_fa_manager )->answer( 'how much is the call out fee' );
    rt_check( 'edited FAQ replaces the cached answer at once', 'miss' === $rt_fa_q3['cache'] && 'It is now $95.' === $rt_fa_q3['answer'], 'cache=' . $rt_fa_q3['cache'] );

    $rt_fa_store->delete_entry( $rt_fa_fid );
    $rt_fa_q4 = $rt_fa_search( $company, $rt_fa_manager )->answer( 'how much is the call out fee' );
    rt_check( 'deleted FAQ is no longer answered', 'no_answer' === $rt_fa_q4['status'] && null === $rt_fa_q4['answer'], 'status=' . $rt_fa_q4['status'] );

    // Clean up the test tenant data so the site is left as it was found.
    TZSEM_Scoped_Store::delete( TZSEM_Knowledge_Store::KEY, $company );
    TZSEM_Scoped_Store::delete( TZSEM_FAQ_Search::VECTOR_KEY, $company );
    TZSEM_Scoped_Store::delete( TZSEM_FAQ_Search::BUDGET_KEY, $company );
    TZSEM_Scoped_Store::delete( TZSEM_FAQ_Search::AUDIT_KEY, $company );
}

// Real WordPress options DB: two independent sessions observe absence before claiming.
require_once $tzsem_local_inc . 'class-tzsem-paid-ai-workspace.php';
$rt_recovery_db2 = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$rt_recovery_db2->options = $wpdb->options;
$rt_recovery_a = new TZSEM_Team_Recovery_Store( $wpdb );
$rt_recovery_b = new TZSEM_Team_Recovery_Store( $rt_recovery_db2 );
$rt_recovery_key = 'tzsem_team_recovery_' . hash( 'sha256', wp_generate_uuid4() );
$rt_recovery_first = array( 'request_id' => wp_generate_uuid4(), 'run_id' => '', 'token' => bin2hex( random_bytes( 16 ) ) );
$rt_recovery_second = array( 'request_id' => wp_generate_uuid4(), 'run_id' => '', 'token' => bin2hex( random_bytes( 16 ) ) );
rt_check( 'Team recovery both DB sessions observe empty reference', null === $rt_recovery_a->read( $rt_recovery_key ) && null === $rt_recovery_b->read( $rt_recovery_key ) );
$rt_recovery_dispatches = (int) $rt_recovery_a->claim( $rt_recovery_key, $rt_recovery_first ) + (int) $rt_recovery_b->claim( $rt_recovery_key, $rt_recovery_second );
rt_check( 'Team recovery unique insert permits one dispatch after overlapping reads', 1 === $rt_recovery_dispatches && $rt_recovery_first === $rt_recovery_b->read( $rt_recovery_key ) );
rt_check( 'Team recovery explicit clear and replacement', $rt_recovery_a->clear( $rt_recovery_key, $rt_recovery_first ) && $rt_recovery_b->claim( $rt_recovery_key, $rt_recovery_second ) );
rt_check( 'Team recovery stale completion and acknowledgement cannot change replacement', ! $rt_recovery_a->complete( $rt_recovery_key, $rt_recovery_first, wp_generate_uuid4() ) && ! $rt_recovery_a->clear( $rt_recovery_key, $rt_recovery_first ) && $rt_recovery_second === $rt_recovery_b->read( $rt_recovery_key ) );
rt_check( 'Team recovery current completion succeeds', $rt_recovery_b->complete( $rt_recovery_key, $rt_recovery_second, $rt_recovery_first['request_id'] ) );
$rt_recovery_current = $rt_recovery_b->read( $rt_recovery_key );
rt_check( 'Team recovery current reference can be cleared', is_array( $rt_recovery_current ) && $rt_recovery_b->clear( $rt_recovery_key, $rt_recovery_current ) );
$rt_recovery_db2->close();

// Issue #21: FAQ retrieval checks run last. Their option and filter changes would otherwise break the signed call-events checks above.
require __DIR__ . '/faq-retrieval-wp-tests.php';
echo "\nSummary: " . $GLOBALS["rt_pass"] . " passed, " . $GLOBALS["rt_fail"] . " failed\n";
exit( $GLOBALS['rt_fail'] > 0 ? 1 : 0 );
