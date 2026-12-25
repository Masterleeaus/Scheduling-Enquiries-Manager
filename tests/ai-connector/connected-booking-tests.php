<?php
/** Standalone connector regression: fake HTTP only, real request mapping/signing/receipt verification. */
define( 'ABSPATH', __DIR__ );
define( 'TZSEM_CONNECTED_BOOKING_FORMS', array( 7 => array() ) );
$options = array();
$requests = array();
$mode = 'ok';
function get_option( $name, $default = false ) { global $options; return $options[ $name ] ?? $default; }
function add_option( $name, $value, $deprecated = '', $autoload = true ) { global $options; if ( isset( $options[ $name ] ) ) { return false; } $options[ $name ] = $value; return true; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function is_wp_error( $value ) { return false; }
function wp_remote_retrieve_response_code( $value ) { return $value['status']; }
function wp_remote_retrieve_body( $value ) { return $value['body']; }
function wp_remote_retrieve_header( $value, $key ) { return $value['headers'][ $key ] ?? ''; }
function wp_safe_remote_post( $url, $args ) {
    global $requests, $mode, $options;
    check( TZSEM_Connected_Booking::URL === $url && 0 === $args['redirection'] && true === $args['sslverify'], 'fixed TLS endpoint, no redirects' );
    $request = json_decode( $args['body'], true );
    $headers = $args['headers'];
    $secret = $options[ TZSEM_Central_Tenant::SECRET_OPTION ];
    check( TZSEM_Central_Tenant::sign( $secret, $headers['X-TZFD-Timestamp'], $headers['X-TZFD-Nonce'], $args['body'] ) === $headers['X-TZFD-Signature'], 'request signed with current site credential' );
    check( ! isset( $request['company_id'], $request['booking']['price'] ), 'no caller tenant or price' );
    $requests[] = array( 'key' => $request['idempotency_key'], 'nonce' => $headers['X-TZFD-Nonce'], 'body' => $args['body'] );
    if ( 'offline' === $mode ) { return array( 'status' => 503, 'body' => '', 'headers' => array() ); }
    $body = json_encode( array( 'contract' => $request['contract'], 'site' => $request['site'],
        'idempotency_key' => 'wrong_key' === $mode ? 'unrelated' : $request['idempotency_key'], 'status' => 'ok',
        'booking' => array( 'id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'status' => 'cancelled' === $mode ? 'cancelled' : 'confirmed', 'version' => 'moved' === $mode ? 2 : 1 ) ) );
    $ts = (string) time();
    $nonce = 'wrong_nonce' === $mode ? str_repeat( 'a', 32 ) : $headers['X-TZFD-Nonce'];
    return array( 'status' => 200, 'body' => $body, 'headers' => array(
        'x-tzfd-contract' => $request['contract'], 'x-tzfd-timestamp' => $ts, 'x-tzfd-nonce' => $nonce,
        'x-tzfd-signature' => 'tampered' === $mode ? 'sha256=wrong' : TZSEM_Central_Tenant::sign( $secret, $ts, $nonce, $body ),
    ) );
}
function check( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, "FAIL: $message\n" ); exit( 1 ); } }
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-connected-booking.php';
$company = '11111111-1111-4111-8111-111111111111';
$mapping = array( 'local_company_id' => 1, 'company_uuid' => $company, 'calendar_id' => '22222222-2222-4222-8222-222222222222',
    'field' => 'fieldname1', 'services' => array( 'service-a' => '33333333-3333-4333-8333-333333333333' ),
    'name_field' => 'fieldname2', 'timezone' => 'Australia/Melbourne' );
$params = array( 'apps' => array( array( 'field' => 'fieldname1', 'sid' => 'service-a', 'quant' => 1, 'date' => '2027-02-02', 'slot' => '10:00/11:00', 'price' => 1 ) ), 'fieldname2' => 'Test customer' );
$options[ TZSEM_AI_Pairing::SITE_OPTION ] = 'site-a';
$options[ TZSEM_Central_Tenant::OPTION ] = array( 'v' => 1, 'site_id' => 'site-a', 'company_uuid' => $company, 'expires_at' => time() + 3600, 'operations' => array( 'hosted.request' ) );
$options[ TZSEM_Central_Tenant::SECRET_OPTION ] = str_repeat( 'b', 64 );
$submit = function () use ( $mapping, $params ) { return TZSEM_Connected_Booking::submit( $mapping, 7, 1, $params, 'test@example.test', null, array('service-a'=>60) ); };
check( null === TZSEM_Connected_Booking::mapping( 8 ), 'standalone form remains local' );
check( array() === TZSEM_Connected_Booking::mapping( 7 ), 'explicit invalid mapping never becomes local' );
check( false === TZSEM_Connected_Booking::payload( $mapping, 2, $params, 'test@example.test' ), 'local company mismatch' );
$booking = TZSEM_Connected_Booking::payload( $mapping, 1, $params, 'test@example.test' );
check( '2027-02-02T10:00:00+11:00' === $booking['starts_at'], 'calendar local time mapped to explicit offset' );
$bad = $params; $bad['apps'][0]['quant'] = 2;
check( false === TZSEM_Connected_Booking::payload( $mapping, 1, $bad, 'test@example.test' ), 'group booking unsupported' );
$bad = $params; $bad['apps'][0]['sid'] = 'unmapped';
check( false === TZSEM_Connected_Booking::payload( $mapping, 1, $bad, 'test@example.test' ), 'unknown service' );
$bad = $params; $bad['apps'][0]['date'] = '2027-04-04'; $bad['apps'][0]['slot'] = '02:00/03:00';
check( false === TZSEM_Connected_Booking::payload( $mapping, 1, $bad, 'test@example.test' ), 'ambiguous daylight saving time rejected' );
foreach ( array( '2025-04-06', '2027-04-04' ) as $fold ) {
    $bad = $params; $bad['apps'][0]['date'] = $fold; $bad['apps'][0]['slot'] = '02:30/03:30';
    check( false === TZSEM_Connected_Booking::payload( $mapping, 1, $bad, 'test@example.test' ), 'fold midpoint rejected ' . $fold );
    $bad['apps'][0]['slot'] = '03:00/04:00';
    check( false !== TZSEM_Connected_Booking::payload( $mapping, 1, $bad, 'test@example.test' ), 'post-fold unique time ' . $fold );
}
foreach ( array( '2025-10-05', '2027-10-03' ) as $gap ) {
    $bad = $params; $bad['apps'][0]['date'] = $gap; $bad['apps'][0]['slot'] = '02:30/03:30';
    check( false === TZSEM_Connected_Booking::payload( $mapping, 1, $bad, 'test@example.test' ), 'gap midpoint rejected ' . $gap );
}

$bad=$params;$bad['apps'][0]['slot']='10:00/11:30';$before=count($requests);check('unconfirmed'===TZSEM_Connected_Booking::submit($mapping,7,1,$bad,'test@example.test',null,array('service-a'=>60))['status']&&count($requests)===$before,'wrong reviewed duration no send');
// Existing wall-endpoint ambiguity rules are preserved; elapsed real minutes handle the transition.
foreach(array(array('2027-10-03',60),array('2027-04-04',180)) as $transition){
 $dst=$params;$dst['apps'][0]['date']=$transition[0];$dst['apps'][0]['slot']='01:30/03:30';
 $actual=TZSEM_Connected_Booking::payload($mapping,1,$dst,'test@example.test');
 check(TZSEM_Connected_Booking::booking_duration_matches($actual,$transition[1]),'DST elapsed exact minutes');
 check(!TZSEM_Connected_Booking::booking_duration_matches($actual,$transition[1]===60?120:60),'DST wall-minute mismatch denied');
}
$mode = 'offline'; check( 'unconfirmed' === $submit()['status'], 'lost acknowledgement not confirmed' );
$mode = 'ok'; check( 'confirmed' === $submit()['status'], 'verified remote receipt' );
check( $requests[0]['key'] === $requests[1]['key'] && $requests[0]['nonce'] !== $requests[1]['nonce'], 'same persistent identity with fresh nonce' );
$options[ TZSEM_Central_Tenant::SECRET_OPTION ] = str_repeat( 'c', 64 );
check( 'confirmed' === $submit()['status'] && $requests[2]['key'] === $requests[0]['key'], 'credential rotation retains identity' );
foreach ( array( 'wrong_key', 'wrong_nonce', 'tampered' ) as $mode ) { check( 'unconfirmed' === $submit()['status'], 'reject ' . $mode ); }
$mode = 'cancelled'; check( 'existing' === $submit()['status'], 'replayed cancellation not confirmed' );
$mode = 'moved'; check( 'existing' === $submit()['status'], 'replayed moved confirmed booking is not the original slot' );
$last = end( $requests );
check( $last['key'] === $requests[0]['key'] && $last['nonce'] !== $requests[0]['nonce'], 'moved replay same identity fresh nonce' );
$options[ TZSEM_Central_Tenant::OPTION ]['pairing_origin'] = 'https://titanzero.pro';
check( 'existing' === TZSEM_Connected_Booking::recover( array( 'body' => $requests[0]['body'] ), $mapping )['status'], 'recovery of changed booking requires reconciliation' );
$last = end( $requests );
check( $last['body'] === $requests[0]['body'] && $last['key'] === $requests[0]['key'] && $last['nonce'] !== $requests[0]['nonce'], 'recovery sends exact original body with fresh nonce' );
$before = count( $requests );
unset( $options[ TZSEM_Central_Tenant::OPTION ] );
check( 'unconfirmed' === $submit()['status'] && $before === count( $requests ), 'disconnected no network' );
$source = file_get_contents( __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/tzsem-main-class.inc.php' );
$entry = strpos( $source, '$tzsem_connected = TZSEM_Connected_Booking::validated_mapping' );
$local = strpos( $source, '$tzsem_create_result = TZSEM_Booking_Create_Transaction::create', $entry );
check( false !== $entry && false !== $local && $entry < $local, 'connected branch before local writer' );
check( false !== strpos( substr( $source, $entry, $local - $entry ), 'return;' ), 'connected result exits before local writer' );
echo "Connected booking contract checks passed\n";
