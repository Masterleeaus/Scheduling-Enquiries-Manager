<?php
/**
 * Offline tests for the hosted account pairing (issue #347): TZSEM_AI_Pairing and its seven-field response.
 *
 * Run: php -d error_reporting=-1 tests/ai-connector/run-pairing-tests.php
 * No WordPress install and no network. Options and filters are in-memory shims. The transport is replaced
 * through the tzsem_ai_pairing_transport filter, so no request leaves the process.
 *
 * Secrets are generated at runtime and never written into this file. The per-site secret is supplied by the
 * secret store (the tzsem_central_site_secret filter here, or the TZSEM_CENTRAL_SITE_SECRET constant).
 *
 * Order matters: the pairing endpoint and secret constants can be defined only once, so the constant checks run last.
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['tz_opts']    = array();
$GLOBALS['tz_filters'] = array();
$GLOBALS['tz_calls']   = array();
$GLOBALS['tz_reply']   = null;
$GLOBALS['tz_store']   = bin2hex( random_bytes( 32 ) ); // the provisioned per-site secret (runtime value)

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['tz_opts'] ) ? $GLOBALS['tz_opts'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['tz_opts'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $dep = '', $autoload = 'yes' ) {
    if ( array_key_exists( $k, $GLOBALS['tz_opts'] ) ) { return false; }
    $GLOBALS['tz_opts'][ $k ] = $v;
    return true;
}
function delete_option( $k ) { unset( $GLOBALS['tz_opts'][ $k ] ); return true; }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['tz_filters'][ $tag ][] = $cb; return true; }
function apply_filters( $tag, $value, ...$args ) {
    foreach ( isset( $GLOBALS['tz_filters'][ $tag ] ) ? $GLOBALS['tz_filters'][ $tag ] : array() as $cb ) {
        $value = $cb( $value, ...$args );
    }
    return $value;
}
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_cache_delete( $key, $group ) { return true; }
class Pairing_Lock_WPDB {
    public $options = 'wp_options'; public $last_error = '';
    function prepare( $sql, ...$args ) { return array( $sql, $args ); }
    function get_var( $query ) { $v = $GLOBALS['tz_opts'][$query[1][1]] ?? null; return null === $v ? null : (string) $v; }
    function query( $query ) {
        list($sql,$a)=$query;
        if ( 0 === strpos( $sql, 'INSERT IGNORE' ) ) { if ( isset( $GLOBALS['tz_opts'][$a[1]] ) ) return 0; $GLOBALS['tz_opts'][$a[1]]=$a[2]; return 1; }
        if ( 0 === strpos( $sql, 'UPDATE' ) ) { if ( (string)($GLOBALS['tz_opts'][$a[3]]??'') !== $a[4] ) return 0; $GLOBALS['tz_opts'][$a[3]]=$a[1]; return 1; }
        if ( 0 === strpos( $sql, 'DELETE' ) ) { if ( (string)($GLOBALS['tz_opts'][$a[1]]??'') !== $a[2] ) return 0; unset($GLOBALS['tz_opts'][$a[1]]); return 1; }
        return false;
    }
}
$wpdb = new Pairing_Lock_WPDB();


require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-connector.php';
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-central-tenant.php';
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-pairing.php';

const ENDPOINT   = 'https://titanzero.pro/api/tzfd/pair';
const OTHER_END  = 'https://central-staging.titanzero.io/api/tzfd/pair';
const CODE       = 'ABCD-1234_EFGH-5678'; // Central's codes are base64url: '-' and '_' both occur, 16 to 128 characters
const COMPANY    = '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f';
const COMPANY_B  = '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d';
const FEATURE    = 'https://superchargedat.work/api/tzfd/ai';
const EIGHT      = array( 'contract', 'site', 'company_uuid', 'operations', 'nonce', 'issued_at', 'expires_at', 'feature_endpoint' );

$GLOBALS['tz_fail'] = 0;
$GLOBALS['tz_pass'] = 0;
function check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['tz_pass']++; } else { $GLOBALS['tz_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

function reset_state() {
    $GLOBALS['tz_opts']    = array();
    $GLOBALS['tz_filters'] = array();
    $GLOBALS['tz_calls']   = array();
    $GLOBALS['tz_reply']   = null;
    $GLOBALS['tz_last_response_body'] = null;
    add_filter( 'tzsem_central_site_secret', function () { return $GLOBALS['tz_store']; } );
    add_filter( 'tzsem_ai_pairing_transport', function ( $raw, $request ) {
        $GLOBALS['tz_calls'][] = $request;
        $r = $GLOBALS['tz_reply'];
        $out = is_callable( $r ) ? $r( $request ) : $r;
        if ( is_array( $out ) && isset( $out['body'] ) ) { $GLOBALS['tz_last_response_body'] = $out['body']; }
        return $out;
    }, 10, 2 );
}

function use_endpoint( $url ) {
    add_filter( 'tzsem_ai_pairing_endpoint', function () use ( $url ) { return $url; } );
}

/**
 * A pairing reply built the way the hosted service builds one: the seven assertion fields in the body, signed
 * with the provisioned secret over "<timestamp>.<nonce>.<body>" in the X-TZFD-* headers, nonce echoed from the request.
 * $claims overrides body fields (null removes one); $headers overrides headers (null removes one);
 * $body replaces the whole body; $key signs with a different key.
 */
function signed_reply( array $claims = array(), array $headers = array(), $body = null, $key = null ) {
    return function ( $request ) use ( $claims, $headers, $body, $key ) {
        $sent = json_decode( $request['body'], true );
        $now  = time();
        $data = array(
            'contract'     => 'central-pairing/1',
            'site'         => $sent['site'],
            'company_uuid' => COMPANY,
            'operations'   => array( 'hosted.request' ),
            'nonce'        => $sent['nonce'],
            'issued_at'    => $now,
            'expires_at'   => $now + 600,
            'feature_endpoint' => FEATURE,
        );
        foreach ( $claims as $k => $v ) {
            if ( null === $v ) { unset( $data[ $k ] ); } else { $data[ $k ] = $v; }
        }
        $text = null !== $body ? $body : json_encode( $data );
        $hdrs = array(
            'X-TZFD-Timestamp' => (string) $now,
            'X-TZFD-Nonce'     => $sent['nonce'],
            'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( null !== $key ? $key : $GLOBALS['tz_store'], (string) $now, $sent['nonce'], $text ),
        );
        foreach ( $headers as $k => $v ) {
            if ( null === $v ) { unset( $hdrs[ $k ] ); } else { $hdrs[ $k ] = $v; }
        }
        return array( 'status_code' => 200, 'body' => $text, 'headers' => $hdrs );
    };
}

function pair_with( $reply, $code = CODE ) {
    $GLOBALS['tz_reply'] = $reply;
    $GLOBALS['tz_calls'] = array();
    return TZSEM_AI_Pairing::pair( $code );
}

function stored_record() { return get_option( TZSEM_Central_Tenant::OPTION, null ); }
function stored_secret() { return get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' ); }
function stored_endpoint() { return get_option( TZSEM_AI_Connector::OPTION, array() )['endpoint'] ?? ''; }
function stored_connector_secret() { return get_option( TZSEM_AI_Connector::SECRET_OPTION, '' ); }
function stored_company() { $r = stored_record(); return is_array( $r ) ? $r['company_uuid'] : ''; }
function lock_held() { return array_key_exists( TZSEM_AI_Pairing::LOCK_OPTION, $GLOBALS['tz_opts'] ); }

// ---- A. Endpoint: off by default, https only ----
reset_state();
check( 'A1 endpoint defaults to the owner-recorded Central pairing URL (titanzero.pro, owner decision 2026-12-13)', 'https://titanzero.pro/api/tzfd/pair' === TZSEM_AI_Pairing::endpoint() );
reset_state();
add_filter( 'tzsem_ai_pairing_endpoint', function () { return ''; } );
check( 'A1b an empty filter turns pairing off', '' === TZSEM_AI_Pairing::endpoint() );
$r = pair_with( signed_reply() );
check( 'A2 pairing is off by default: status pairing_off and no transport call', 'pairing_off' === $r['status'] && 0 === count( $GLOBALS['tz_calls'] ) );
check( 'A3 pairing off stores nothing (no site id, no pairing, no secret)', ! array_key_exists( TZSEM_AI_Pairing::SITE_OPTION, $GLOBALS['tz_opts'] ) && null === stored_record() && '' === stored_secret() );

reset_state();
use_endpoint( ENDPOINT );
check( 'A4 an https endpoint from the filter is accepted', ENDPOINT === TZSEM_AI_Pairing::endpoint() );

reset_state();
use_endpoint( 'http://titanzero.pro/api/tzfd/pair' );
check( 'A5 http endpoint is refused', '' === TZSEM_AI_Pairing::endpoint() );

reset_state();
use_endpoint( 'https://user:pass@titanzero.pro/api/tzfd/pair' );
check( 'A6 endpoint with userinfo is refused', '' === TZSEM_AI_Pairing::endpoint() );

reset_state();
use_endpoint( 'https:///api/tzfd/pair' );
check( 'A7 endpoint with no host is refused', '' === TZSEM_AI_Pairing::endpoint() );

reset_state();
use_endpoint( 'ftp://titanzero.pro/api/tzfd/pair' );
check( 'A8 non-https scheme is refused', '' === TZSEM_AI_Pairing::endpoint() );

reset_state();
add_filter( 'tzsem_ai_pairing_endpoint', function () { return array( ENDPOINT ); } );
check( 'A9 a non-string endpoint is refused', '' === TZSEM_AI_Pairing::endpoint() );

reset_state();
use_endpoint( 'https://titanzero.pro/' . str_repeat( 'a', 2100 ) );
check( 'A10 an endpoint over 2048 characters is refused', '' === TZSEM_AI_Pairing::endpoint() );

// ---- A2. Central address: default https://titanzero.pro, settable by filter (constant in section I) ----
reset_state();
check( 'A11 the Central address defaults to https://titanzero.pro', 'https://titanzero.pro' === TZSEM_AI_Pairing::central_url() );
reset_state();
add_filter( 'tzsem_central_url', function () { return 'https://staging.titanzero.pro/'; } );
check( 'A12 the tzsem_central_url filter moves the pairing endpoint (trailing slash dropped)', 'https://staging.titanzero.pro' === TZSEM_AI_Pairing::central_url() && 'https://staging.titanzero.pro/api/tzfd/pair' === TZSEM_AI_Pairing::endpoint() );
reset_state();
add_filter( 'tzsem_central_url', function () { return 'http://titanzero.pro'; } );
check( 'A13 an http Central address turns pairing off', '' === TZSEM_AI_Pairing::central_url() && '' === TZSEM_AI_Pairing::endpoint() );
reset_state();
add_filter( 'tzsem_central_url', function () { return 'https://titanzero.pro/?next=evil'; } );
check( 'A14 a Central address with a query is refused', '' === TZSEM_AI_Pairing::central_url() );
reset_state();
add_filter( 'tzsem_central_url', function () { return 'https://staging.titanzero.pro'; } );
use_endpoint( ENDPOINT );
check( 'A15 the pairing endpoint filter still wins over the Central address', ENDPOINT === TZSEM_AI_Pairing::endpoint() );
check( 'A16 site ids made only of dots are refused (Central refuses them)', ! TZSEM_AI_Pairing::valid_site_id( '..' ) && ! TZSEM_AI_Pairing::valid_site_id( '' ) && TZSEM_AI_Pairing::valid_site_id( 'site-1.example_2' ) );

// ---- B. Pairing code validation ----
reset_state();
use_endpoint( ENDPOINT );
$r = pair_with( signed_reply(), '' );
check( 'B1 empty code is invalid_code and sends nothing', 'invalid_code' === $r['status'] && 0 === count( $GLOBALS['tz_calls'] ) );
$r = pair_with( signed_reply(), 'ABC D12345' );
check( 'B2 code with a space is invalid_code', 'invalid_code' === $r['status'] && 0 === count( $GLOBALS['tz_calls'] ) );
$r = pair_with( signed_reply(), 'ABCDEFGHIJKLMNO' );
check( 'B3 code shorter than 16 characters is invalid_code (Central CODE_RE)', 'invalid_code' === $r['status'] && 0 === count( $GLOBALS['tz_calls'] ) );
$r = pair_with( signed_reply(), str_repeat( 'A', 129 ) );
check( 'B4 code longer than 128 characters is invalid_code (Central CODE_RE)', 'invalid_code' === $r['status'] );
$r = pair_with( signed_reply(), 'Zm9v_YmFy-YmF6_cXV4-cXV1eC1jb2Rl' );
check( 'B4b a 32-character base64url code with _ and - (as Central mints them) is sent', 'paired' === $r['status'] && 1 === count( $GLOBALS['tz_calls'] ) );
$r = pair_with( signed_reply(), 'ABCD-1234+EFGH-5678' );
check( 'B4c a code with a character outside base64url is invalid_code', 'invalid_code' === $r['status'] && 0 === count( $GLOBALS['tz_calls'] ) );
$r = pair_with( signed_reply(), array( CODE ) );
check( 'B5 a non-string code is invalid_code', 'invalid_code' === $r['status'] );
$r = pair_with( signed_reply() );
check( 'B6 a valid code reaches the transport exactly once', 'paired' === $r['status'] && 1 === count( $GLOBALS['tz_calls'] ) );

// ---- C. Request wire format (unchanged: contract, site, nonce, code) ----
$req  = $GLOBALS['tz_calls'][0];
$sent = json_decode( $req['body'], true );
check( 'C0 the contract constant is central-pairing/1', 'central-pairing/1' === TZSEM_AI_Pairing::CONTRACT );
check( 'C1 request method is POST to the configured endpoint', isset( $req['method'] ) && 'POST' === $req['method'] && ENDPOINT === $req['url'] );
check( 'C2 request body is JSON with contract central-pairing/1', is_array( $sent ) && 'central-pairing/1' === $sent['contract'] );
$sent_keys = is_array( $sent ) ? array_keys( $sent ) : array();
sort( $sent_keys );
check( 'C3 request body carries exactly contract, site, nonce and code', array( 'code', 'contract', 'nonce', 'site' ) === $sent_keys );
check( 'C4 request nonce and site are 32-character hex', is_array( $sent ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $sent['nonce'] ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $sent['site'] ) );
check( 'C5 request body carries the pairing code', is_array( $sent ) && CODE === $sent['code'] );
check( 'C6 request body carries no secret', false === strpos( $req['body'], $GLOBALS['tz_store'] ) );
check( 'C7 timeout is 8 seconds and redirects are not followed', 8 === $req['timeout'] && 0 === $req['redirection'] );
check( 'C8 request is sent as application/json', 'application/json' === $req['headers']['Content-Type'] );
// Central's POST /api/tzfd/pair checks these headers before it reads the body (front-desk-pairing.mjs checkSignedHeaders).
check( 'C9 X-TZFD-Contract is central-pairing/1', 'central-pairing/1' === $req['headers']['X-TZFD-Contract'] );
check( 'C10 X-TZFD-Site is the site in the body', isset( $req['headers']['X-TZFD-Site'] ) && $sent['site'] === $req['headers']['X-TZFD-Site'] );
check( 'C11 X-TZFD-Nonce is the 32-hex nonce in the body', isset( $req['headers']['X-TZFD-Nonce'] ) && $sent['nonce'] === $req['headers']['X-TZFD-Nonce'] );
check( 'C12 X-TZFD-Timestamp is the current Unix time in seconds (Central allows 300 s)', isset( $req['headers']['X-TZFD-Timestamp'] ) && 1 === preg_match( '/^\d{10}$/', $req['headers']['X-TZFD-Timestamp'] ) && abs( time() - (int) $req['headers']['X-TZFD-Timestamp'] ) <= 5 );
check( 'C13 no header carries the secret or the code', false === strpos( json_encode( $req['headers'] ), $GLOBALS['tz_store'] ) && false === strpos( json_encode( $req['headers'] ), CODE ) );

// ---- D. The seven fields of the response: each one is checked ----
reset_state();
use_endpoint( ENDPOINT );
$r = pair_with( signed_reply() );
check( 'D1 a response with exactly the seven signed fields pairs', 'paired' === $r['status'] && COMPANY === stored_company() );
check( 'D2 the response body has exactly the eight signed fields', is_string( $GLOBALS['tz_last_response_body'] ) && EIGHT === array_keys( json_decode( $GLOBALS['tz_last_response_body'], true ) ) );
foreach ( EIGHT as $field ) {
    reset_state();
    use_endpoint( ENDPOINT );
    $r = pair_with( signed_reply( array( $field => null ) ) );
    check( "D4 a response missing '{$field}' is refused", 'invalid_response' === $r['status'] && null === stored_record() );
}
reset_state();
use_endpoint( ENDPOINT );
$r = pair_with( signed_reply( array( 'contract' => 'central-pairing/0' ) ) );
check( 'D5 contract central-pairing/0 is refused (contract_unsupported)', 'invalid_response' === $r['status'] && 'contract_unsupported' === $r['reason'] && null === stored_record() );
$r = pair_with( signed_reply( array( 'site' => 'someone-else' ) ) );
check( 'D6 a site that is not this site is refused (site_mismatch)', 'invalid_response' === $r['status'] && 'site_mismatch' === $r['reason'] && null === stored_record() );
$r = pair_with( signed_reply( array( 'company_uuid' => 42 ) ) );
check( 'D7 a local integer company_uuid is refused (company_invalid)', 'invalid_response' === $r['status'] && 'company_invalid' === $r['reason'] && null === stored_record() );
$r = pair_with( signed_reply( array( 'company_uuid' => '00000000-0000-0000-0000-000000000000' ) ) );
check( 'D8 a nil company_uuid is refused (company_invalid)', 'invalid_response' === $r['status'] && 'company_invalid' === $r['reason'] );
$r = pair_with( signed_reply( array( 'operations' => array() ) ) );
check( 'D9 an empty operations list is refused (malformed)', 'invalid_response' === $r['status'] && 'malformed' === $r['reason'] );
$r = pair_with( signed_reply( array( 'operations' => array( 7 ) ) ) );
check( 'D10 a non-string operation is refused (malformed)', 'invalid_response' === $r['status'] && 'malformed' === $r['reason'] );
$r = pair_with( signed_reply( array( 'nonce' => str_repeat( '0', 32 ) ) ) );
check( 'D11 a body nonce that differs from the signed header is refused (nonce_mismatch)', 'invalid_response' === $r['status'] && 'nonce_mismatch' === $r['reason'] );
$r = pair_with( signed_reply( array( 'issued_at' => '1700000000' ) ) );
check( 'D12 issued_at must be an integer (malformed)', 'invalid_response' === $r['status'] && 'malformed' === $r['reason'] );
$r = pair_with( signed_reply( array( 'issued_at' => time() + 3600, 'expires_at' => time() + 7200 ) ) );
check( 'D13 an issued_at in the future is refused (future_dated)', 'invalid_response' === $r['status'] && 'future_dated' === $r['reason'] );
$r = pair_with( signed_reply( array( 'expires_at' => time() - 10, 'issued_at' => time() - 700 ) ) );
check( 'D14 an expired assertion is refused (expired)', 'invalid_response' === $r['status'] && 'expired' === $r['reason'] );
$r = pair_with( signed_reply( array( 'expires_at' => time() + 7200 ) ) );
check( 'D15 a lifetime over one hour is refused (lifetime_invalid)', 'invalid_response' === $r['status'] && 'lifetime_invalid' === $r['reason'] );

// ---- E. Body and header integrity, and the no-secret rule ----
reset_state();
use_endpoint( ENDPOINT );
$r = pair_with( signed_reply( array(), array(), null, str_repeat( 'b', 64 ) ) );
check( 'E1 a signature made with another key is refused (bad_signature)', 'invalid_response' === $r['status'] && 'bad_signature' === $r['reason'] && null === stored_record() );
$r = pair_with( signed_reply( array(), array( 'X-TZFD-Nonce' => str_repeat( '0', 32 ) ) ) );
check( 'E2 a nonce header that does not echo the request is refused', 'invalid_response' === $r['status'] && 'nonce_not_echoed' === $r['reason'] && null === stored_record() );
$r = pair_with( signed_reply( array(), array( 'X-TZFD-Signature' => null ) ) );
check( 'E3 a missing signature header is refused (bad_signature)', 'invalid_response' === $r['status'] && null === stored_record() );
$r = pair_with( signed_reply( array(), array( 'X-TZFD-Timestamp' => (string) ( time() - 3600 ) ) ) );
check( 'E4 a timestamp outside the skew window is refused (stale)', 'invalid_response' === $r['status'] && 'stale' === $r['reason'] );
$r = pair_with( signed_reply( array( 'secret' => $GLOBALS['tz_store'] ) ) );
check( 'E5 a response that carries a secret field is refused (fields_mismatch)', 'invalid_response' === $r['status'] && 'fields_mismatch' === $r['reason'] && null === stored_record() );
$r = pair_with( signed_reply( array( 'extra_field' => 'x' ) ) );
check( 'E6 an extra field beyond the eight is refused (fields_mismatch)', 'invalid_response' === $r['status'] && 'fields_mismatch' === $r['reason'] && null === stored_record() );

reset_state();
use_endpoint( ENDPOINT );
$r = pair_with( signed_reply() );
$secret = $GLOBALS['tz_store'];
check( 'E7 the response body never contains the secret', is_string( $GLOBALS['tz_last_response_body'] ) && false === strpos( $GLOBALS['tz_last_response_body'], $secret ) );
check( 'E8 the result never contains the secret or the code', false === strpos( json_encode( $r ), $secret ) && false === strpos( json_encode( $r ), CODE ) );
check( 'E9 the stored pairing record never contains the secret', false === strpos( serialize( stored_record() ), $secret ) );
check( 'E10 the secret is stored from the secret store, and the pairing code is stored nowhere', $secret === stored_secret() && false === strpos( serialize( $GLOBALS['tz_opts'] ), CODE ) );
check( 'E11 the pairing lock is released after success', ! lock_held() );

// ---- F. Pairing through the secret store: rotation and missing secret ----
reset_state();
use_endpoint( ENDPOINT );
TZSEM_AI_Connector::grant_consent( array( 'booking_details' ) );
pair_with( signed_reply() );
$connector = get_option( TZSEM_AI_Connector::OPTION, array() );
check( 'F1 a successful pairing revokes earlier consent', empty( $connector['consent'] ) );
$site_before = TZSEM_AI_Pairing::site_id();
$GLOBALS['tz_store'] = bin2hex( random_bytes( 32 ) ); // the operator provisions a new secret
$r = pair_with( signed_reply() );
check( 'F2 rotation: a pairing with a new provisioned secret replaces the stored secret', 'paired' === $r['status'] && $GLOBALS['tz_store'] === stored_secret() );
check( 'F3 the site id is stable across re-pairing', $site_before === TZSEM_AI_Pairing::site_id() );

reset_state();
use_endpoint( ENDPOINT );
$GLOBALS['tz_store'] = 'too-short';
$r = pair_with( signed_reply( array(), array(), null, 'too-short' ) );
check( 'F4 a secret shorter than 32 characters is secret_missing and nothing is sent', 'secret_missing' === $r['status'] && 0 === count( $GLOBALS['tz_calls'] ) );
reset_state();
use_endpoint( ENDPOINT );
add_filter( 'tzsem_central_site_secret', function () { return 42; } );
$r = pair_with( signed_reply() );
check( 'F5 a non-string provisioned secret is secret_missing and nothing is sent', 'secret_missing' === $r['status'] && 0 === count( $GLOBALS['tz_calls'] ) );

// ---- G. Failed or refused exchanges keep the existing pairing ----
$GLOBALS['tz_store'] = bin2hex( random_bytes( 32 ) ); // section F left a short secret in the store
reset_state();
use_endpoint( ENDPOINT );
pair_with( signed_reply() );
$good_secret  = $GLOBALS['tz_store'];
$good_record  = stored_record();
$keep = function ( $label, $r, $status ) use ( $good_secret, $good_record ) {
    check( $label, $status === $r['status'] && $good_secret === stored_secret() && $good_record === stored_record() && ! lock_held() );
};
$keep( 'G1 HTTP 500 is rejected and the old pairing is kept', pair_with( function () { return array( 'status_code' => 500, 'body' => '' ); } ), 'rejected' );
$keep( 'G2 a non-JSON body is invalid_response and the old pairing is kept', pair_with( function () { return array( 'status_code' => 200, 'body' => 'not json' ); } ), 'invalid_response' );
$keep( 'G3 a transport error is offline and the old pairing is kept', pair_with( function () { return array( 'error' => 'offline' ); } ), 'offline' );
$keep( 'G4 a reply over 16384 bytes is invalid_response', pair_with( function () { return array( 'status_code' => 200, 'body' => str_repeat( 'x', 16385 ) ); } ), 'invalid_response' );
$r = pair_with( function () { throw new RuntimeException( 'boom' ); } );
check( 'G5 a transport exception is offline, not fatal, and keeps the old pairing', 'offline' === $r['status'] && $good_record === stored_record() && $good_secret === stored_secret() && ! lock_held() );
$GLOBALS['tz_store'] = $good_secret;
$keep( 'G6 a different company without the owner\'s switch is refused and the old company is kept', pair_with( signed_reply( array( 'company_uuid' => COMPANY_B ) ) ), 'company_switch_required' );
check( 'G7 that refusal is company_switch_required (issue #543) and the old company stays', 'company_switch_required' === pair_with( signed_reply( array( 'company_uuid' => COMPANY_B ) ) )['status'] && COMPANY === stored_company() );

// Central's refusals (docs/integration/FRONT_DESK_PAIRING.md): each maps to a plain status and keeps the old pairing.
function central_error( $http, $error ) {
    return function () use ( $http, $error ) {
        return array( 'status_code' => $http, 'body' => json_encode( array( 'error' => $error, 'detail' => 'not shown' ) ), 'headers' => array() );
    };
}
$keep( 'G8 403 pairing_refused (unknown, used or expired code) is rejected', pair_with( central_error( 403, 'pairing_refused' ) ), 'rejected' );
$keep( 'G9 409 company_change_required is its own status', pair_with( central_error( 409, 'company_change_required' ) ), 'company_change_required' );
$keep( 'G10 409 replayed is rejected', pair_with( central_error( 409, 'replayed' ) ), 'rejected' );
$keep( 'G11 429 rate_limited is rate_limited', pair_with( central_error( 429, 'rate_limited' ) ), 'rate_limited' );
$keep( 'G12 503 unavailable (site secret not set up on Central) is unavailable', pair_with( central_error( 503, 'unavailable' ) ), 'unavailable' );
$keep( 'G13 400 invalid_request is rejected', pair_with( central_error( 400, 'invalid_request' ) ), 'rejected' );
$r = pair_with( central_error( 403, 'pairing_refused' ) );
check( 'G14 the result keeps only Central\'s error token and the HTTP status, never the body', 'pairing_refused' === $r['reason'] && 403 === $r['http_status'] && false === strpos( json_encode( $r ), 'not shown' ) );
$r = pair_with( central_error( 403, 'Bad <b>token</b>' ) );
check( 'G15 an error value that is not a short token is dropped', 'rejected' === $r['status'] && ! isset( $r['reason'] ) );

// ---- H. Lock ----
reset_state();
use_endpoint( ENDPOINT );
$GLOBALS['tz_opts'][ TZSEM_AI_Pairing::LOCK_OPTION ] = time();
$r = pair_with( signed_reply() );
check( 'H1 a fresh lock means busy and no transport call', 'busy' === $r['status'] && 0 === count( $GLOBALS['tz_calls'] ) );
$GLOBALS['tz_opts'][ TZSEM_AI_Pairing::LOCK_OPTION ] = time() - TZSEM_AI_Pairing::LOCK_STALE - 1;
$r = pair_with( signed_reply() );
check( 'H2 an expired legacy lock is taken over and pairing proceeds', 'paired' === $r['status'] && ! lock_held() );

// ---- J. The AI endpoint: an eighth signed field that sets the connector endpoint ----
reset_state();
use_endpoint( ENDPOINT );
TZSEM_AI_Connector::grant_consent( array( 'booking_details' ) );
$r = pair_with( signed_reply() );
check( 'J1 the connector endpoint is taken from the signed feature_endpoint', 'paired' === $r['status'] && FEATURE === stored_endpoint() );
check( 'J2 the connector holds the same secret from the store and the site id of this pairing', $GLOBALS['tz_store'] === stored_connector_secret() && TZSEM_AI_Pairing::site_id() === get_option( TZSEM_AI_Connector::OPTION, array() )['site_id'] );

reset_state();
use_endpoint( ENDPOINT );
pair_with( signed_reply() );
$good_endpoint = stored_endpoint();
$tamper = function ( $inner ) {
    return function ( $request ) use ( $inner ) {
        $resp = $inner( $request );
        $data = json_decode( $resp['body'], true );
        $data['feature_endpoint'] = 'https://superchargedat.work/api/tzfd/other';
        $resp['body'] = json_encode( $data );
        return $resp;
    };
};
$r = pair_with( $tamper( signed_reply() ) );
check( 'J3 an endpoint changed after signing is refused (bad_signature) and the connector endpoint is unchanged', 'invalid_response' === $r['status'] && 'bad_signature' === $r['reason'] && $good_endpoint === stored_endpoint() );

$r = pair_with( signed_reply( array( 'feature_endpoint' => null ) ) );
check( 'J4 a response without feature_endpoint is refused (fields_mismatch) and the connector endpoint is unchanged', 'invalid_response' === $r['status'] && 'fields_mismatch' === $r['reason'] && $good_endpoint === stored_endpoint() );

$r = pair_with( signed_reply( array( 'feature_endpoint' => 'https://evil.example.test/ai' ) ) );
check( 'J5 a signed endpoint on another host is refused (endpoint_invalid), nothing stored', 'invalid_response' === $r['status'] && 'endpoint_invalid' === $r['reason'] && $good_endpoint === stored_endpoint() && $GLOBALS['tz_store'] === stored_secret() );

$r = pair_with( signed_reply( array( 'feature_endpoint' => 'http://superchargedat.work/api/tzfd/ai' ) ) );
check( 'J6 a signed endpoint over http is refused (endpoint_invalid)', 'invalid_response' === $r['status'] && 'endpoint_invalid' === $r['reason'] && $good_endpoint === stored_endpoint() );

$r = pair_with( signed_reply( array( 'feature_endpoint' => FEATURE ), array(), null, str_repeat( 'c', 64 ) ) );
check( 'J7 a valid endpoint with a bad signature is refused and nothing is set', 'bad_signature' === $r['reason'] && $good_endpoint === stored_endpoint() );

$r = pair_with( signed_reply( array( 'feature_endpoint' => 'https://superchargedat.work/api/tzfd/other' ) ) );
check( 'J8 a new signed endpoint on the same host is accepted and replaces the old one', 'paired' === $r['status'] && 'https://superchargedat.work/api/tzfd/other' === stored_endpoint() );

// ---- K. Feature endpoint host allowlist (#551): canonical HTTPS host plus legacy compatibility ----
function feature_reply( $url ) { return signed_reply( array( 'feature_endpoint' => $url ) ); }
function refused_feature( $url, $reset = true ) {
    if ( $reset ) { reset_state(); use_endpoint( ENDPOINT ); } // $reset false keeps the filters the test set up
    $r = pair_with( feature_reply( $url ) );
    return 'invalid_response' === $r['status'] && 'endpoint_invalid' === $r['reason'] && null === stored_record() && '' === stored_endpoint();
}

reset_state();
use_endpoint( ENDPOINT );
check( 'K0 the default allowlist is titanzero.pro and both legacy hosts', array( 'titanzero.pro', 'superchargedat.work', 'app.superchargedat.work' ) === TZSEM_AI_Pairing::feature_hosts() );
$r = pair_with( feature_reply( 'https://app.superchargedat.work/api/tzfd/ai' ) );
check( 'K0b an https endpoint on app.superchargedat.work is accepted and set', 'paired' === $r['status'] && 'https://app.superchargedat.work/api/tzfd/ai' === stored_endpoint() );
reset_state();
use_endpoint( ENDPOINT );
$r = pair_with( feature_reply( 'https://superchargedat.work/api/tzfd/ai' ) );
check( 'K1 positive: an https endpoint on superchargedat.work is accepted and set', 'paired' === $r['status'] && 'https://superchargedat.work/api/tzfd/ai' === stored_endpoint() );

reset_state();
use_endpoint( ENDPOINT );
$r = pair_with( feature_reply( 'https://SuperchargedAT.work/api/tzfd/ai' ) );
check( 'K1b host case is ignored: an uppercase host on the allowlist is accepted', 'paired' === $r['status'] );

check( 'K2 subdomain is refused (api.superchargedat.work)', refused_feature( 'https://api.superchargedat.work/api/tzfd/ai' ) );
check( 'K2b deeper subdomain is refused', refused_feature( 'https://a.b.superchargedat.work/api/tzfd/ai' ) );
check( 'K3 lookalike is refused (superchargedat.work.example.test)', refused_feature( 'https://superchargedat.work.example.test/api/tzfd/ai' ) );
check( 'K3b lookalike is refused (evilsuperchargedat.work)', refused_feature( 'https://evilsuperchargedat.work/api/tzfd/ai' ) );
check( 'K3c lookalike is refused (superchargedat.worx)', refused_feature( 'https://superchargedat.worx/api/tzfd/ai' ) );
check( 'K4 http is refused on the allowlisted host', refused_feature( 'http://superchargedat.work/api/tzfd/ai' ) );
check( 'K5 an explicit port is refused', refused_feature( 'https://superchargedat.work:8443/api/tzfd/ai' ) );
check( 'K6 userinfo is refused', refused_feature( 'https://user@superchargedat.work/api/tzfd/ai' ) );
check( 'K7 a trailing dot on the host is refused (not an exact match)', refused_feature( 'https://superchargedat.work./api/tzfd/ai' ) );
reset_state();
use_endpoint( ENDPOINT );
$canonical_feature = 'https://titanzero.pro/api/tzfd/v1/ai';
$r = pair_with( feature_reply( $canonical_feature ) );
check( 'K8 signed canonical endpoint is accepted without a filter', 'paired' === $r['status'] && $canonical_feature === stored_endpoint() );
$r = pair_with( signed_reply( array( 'feature_endpoint' => $canonical_feature ), array(), null, str_repeat( 'c', 64 ) ) );
check( 'K8a invalid signature does not replace the canonical pairing', 'bad_signature' === $r['reason'] && $canonical_feature === stored_endpoint() );
check( 'K8b marketing host is refused', refused_feature( 'https://titanzero.io/api/tzfd/v1/ai' ) );
check( 'K8c untrusted subdomain is refused', refused_feature( 'https://api.titanzero.pro/api/tzfd/v1/ai' ) );
check( 'K8d lookalike is refused', refused_feature( 'https://titanzero.pro.example.test/api/tzfd/v1/ai' ) );
check( 'K8e canonical http is refused', refused_feature( 'http://titanzero.pro/api/tzfd/v1/ai' ) );
check( 'K8f canonical explicit port is refused', refused_feature( 'https://titanzero.pro:443/api/tzfd/v1/ai' ) );
check( 'K8g canonical userinfo is refused', refused_feature( 'https://user@titanzero.pro/api/tzfd/v1/ai' ) );
check( 'K8h canonical trailing-dot host is refused', refused_feature( 'https://titanzero.pro./api/tzfd/v1/ai' ) );

reset_state();
use_endpoint( ENDPOINT );
add_filter( 'tzsem_ai_feature_hosts', function () { return array( 'titanzero.pro' ); } );
check( 'K9 the filter tzsem_ai_feature_hosts replaces the default list', array( 'titanzero.pro' ) === TZSEM_AI_Pairing::feature_hosts() );
check( 'K9b with the override, the default host is refused', refused_feature( 'https://superchargedat.work/api/tzfd/ai', false ) );
reset_state();
use_endpoint( ENDPOINT );
add_filter( 'tzsem_ai_feature_hosts', function () { return array( 'titanzero.pro' ); } );
$r = pair_with( feature_reply( 'https://titanzero.pro/api/tzfd/ai' ) );
check( 'K9c with the override, an allowlisted host is accepted and set', 'paired' === $r['status'] && 'https://titanzero.pro/api/tzfd/ai' === stored_endpoint() );
reset_state();
use_endpoint( ENDPOINT );
add_filter( 'tzsem_ai_feature_hosts', function () { return 'superchargedat.work'; } );
check( 'K10 a non-array filter result allows nothing', array() === TZSEM_AI_Pairing::feature_hosts() && refused_feature( 'https://superchargedat.work/api/tzfd/ai', false ) );

// ---- K2. The connector pre-check refuses before anything is stored ----
reset_state();
use_endpoint( ENDPOINT );
$good_secret = $GLOBALS['tz_store'];
check( 'K11 accepts() is true for an https endpoint, a valid site id and a 32+ character secret', TZSEM_AI_Connector::accepts( FEATURE, 'site-1', $good_secret ) );
check( 'K11b accepts() refuses an http endpoint', ! TZSEM_AI_Connector::accepts( 'http://superchargedat.work/api/tzfd/ai', 'site-1', $good_secret ) );
check( 'K11c accepts() refuses a short secret', ! TZSEM_AI_Connector::accepts( FEATURE, 'site-1', 'short' ) );
check( 'K11d accepts() refuses a bad site id', ! TZSEM_AI_Connector::accepts( FEATURE, 'bad site id!', $good_secret ) );
check( 'K11e accepts() writes nothing', null === stored_record() && '' === stored_endpoint() && '' === stored_secret() );

// ---- I. Constants win over filters (defined last: a constant can be set only once) ----
define( 'TZSEM_AI_PAIRING_ENDPOINT', ENDPOINT );
define( 'TZSEM_CENTRAL_SITE_SECRET', $GLOBALS['tz_store'] );
reset_state();
use_endpoint( OTHER_END );
add_filter( 'tzsem_central_site_secret', function () { return bin2hex( random_bytes( 32 ) ); } );
check( 'I1 the TZSEM_AI_PAIRING_ENDPOINT constant wins over the filter', ENDPOINT === TZSEM_AI_Pairing::endpoint() );
check( 'I2 the TZSEM_CENTRAL_SITE_SECRET constant wins over the filter', $GLOBALS['tz_store'] === TZSEM_Central_Tenant::provisioned_secret() );
$r = pair_with( signed_reply() );
check( 'I3 pairing through the constants sends to the constant endpoint and pairs', 'paired' === $r['status'] && ENDPOINT === $GLOBALS['tz_calls'][0]['url'] );

define( 'TZSEM_CENTRAL_URL', 'https://central.example.test' );
check( 'I4 the TZSEM_CENTRAL_URL constant sets the Central address', 'https://central.example.test' === TZSEM_AI_Pairing::central_url() );
check( 'I5 TZSEM_AI_PAIRING_ENDPOINT still wins over TZSEM_CENTRAL_URL', ENDPOINT === TZSEM_AI_Pairing::endpoint() );

// The operator's provisioning tool may set the site id in wp-config.php.
define( 'TZSEM_CENTRAL_SITE_ID', 'provisioned-site.01' );
reset_state();
$r = pair_with( signed_reply() );
$sent = json_decode( $GLOBALS['tz_calls'][0]['body'], true );
check( 'I6 TZSEM_CENTRAL_SITE_ID is the site id sent in the body and the header, and pairs', 'paired' === $r['status'] && 'provisioned-site.01' === $sent['site'] && 'provisioned-site.01' === $GLOBALS['tz_calls'][0]['headers']['X-TZFD-Site'] );
check( 'I7 with TZSEM_CENTRAL_SITE_ID nothing is generated into the site id option', ! array_key_exists( TZSEM_AI_Pairing::SITE_OPTION, $GLOBALS['tz_opts'] ) );

// Titan Central was retired (Supercharged #471). The newer TZSEM_SUPERCHARGED_URL wins over the older TZSEM_CENTRAL_URL.
define( 'TZSEM_SUPERCHARGED_URL', 'https://supercharged.example.test/' );
check( 'I8 TZSEM_SUPERCHARGED_URL wins over TZSEM_CENTRAL_URL, without the trailing slash', 'https://supercharged.example.test' === TZSEM_AI_Pairing::central_url() );
check( 'I9 TZSEM_AI_PAIRING_ENDPOINT still wins over TZSEM_SUPERCHARGED_URL', ENDPOINT === TZSEM_AI_Pairing::endpoint() );

echo "\n{$GLOBALS['tz_pass']} passed, {$GLOBALS['tz_fail']} failed\n";
exit( 0 === $GLOBALS['tz_fail'] ? 0 : 1 );
