<?php
/**
 * Offline tests for the site's plan from Titan Central: TZSEM_Central_Entitlements, contract tzfd-entitlements/1.
 *
 * Run: php -d error_reporting=-1 tests/central-tenant/run-central-entitlements-tests.php
 * No WordPress install and no network. Options and filters are in-memory shims. Both transports are replaced through
 * filters, and a fake Central checks each entitlements request the way Central's GET /api/tzfd/entitlements does
 * (apps/control-api/src/front-desk-pairing.mjs in Masterleeaus/Central): exact headers, a 64-hex bearer secret,
 * a fresh timestamp and a nonce used once. Secrets are generated at run time and never written into this file.
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['tz_opts']    = array();
$GLOBALS['tz_filters'] = array();

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['tz_opts'] ) ? $GLOBALS['tz_opts'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['tz_opts'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $dep = '', $autoload = 'yes' ) {
    if ( array_key_exists( $k, $GLOBALS['tz_opts'] ) ) { return false; }
    $GLOBALS['tz_opts'][ $k ] = $v;
    return true;
}
function delete_option( $k ) { unset( $GLOBALS['tz_opts'][ $k ] ); return true; }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['tz_filters'][ $tag ][] = $cb; return true; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['tz_actions'][ $tag ][] = $cb; return true; }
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

function wp_next_scheduled( $hook ) { return $GLOBALS['tz_cron'][ $hook ] ?? false; }
function wp_schedule_event( $timestamp, $recurrence, $hook ) { $GLOBALS['tz_cron'][ $hook ] = $timestamp; return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['tz_cron'][ $hook ] ); return 1; }

$plugin = __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/';
require $plugin . 'class-tzsem-ai-connector.php';
require $plugin . 'class-tzsem-central-tenant.php';
require $plugin . 'class-tzsem-ai-pairing.php';
require $plugin . 'class-tzsem-central-entitlements.php';

const COMPANY = '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f';
const CODE    = 'Zm9v_YmFy-YmF6_cXV4-cXV1eC1jb2Rl';
const FEATURE = 'https://superchargedat.work/api/tzfd/ai';
class_alias( 'TZSEM_Central_Entitlements', 'E' );

$GLOBALS['tz_fail'] = 0;
$GLOBALS['tz_pass'] = 0;
function check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['tz_pass']++; } else { $GLOBALS['tz_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

/** Central's view of the world: the site's secret, its plan and the nonces it has seen. */
function reset_state() {
    $GLOBALS['tz_opts']    = array();
    $GLOBALS['tz_filters'] = array();
    $GLOBALS['tz_secret']  = bin2hex( random_bytes( 32 ) );
    $GLOBALS['tz_plan']    = 'free';
    $GLOBALS['tz_central'] = null;   // null: fake Central answers; a callable or array replaces the answer
    $GLOBALS['tz_gets']    = array();
    $GLOBALS['tz_nonces']  = array();
    $GLOBALS['tz_refused'] = array();
    $GLOBALS['tz_cron'] = array();
    $GLOBALS['tz_sign']    = true;   // Supercharged signs every plan reply (#1018); false: an older unsigned server
    add_filter( 'tzsem_central_site_secret', function () { return $GLOBALS['tz_secret']; } );
    add_filter( 'tzsem_ai_pairing_transport', function ( $raw, $request ) { return signed_pairing( $request ); }, 10, 2 );
    add_filter( 'tzsem_central_entitlements_transport', function ( $raw, $request ) {
        $GLOBALS['tz_gets'][] = $request;
        $r = $GLOBALS['tz_central'];
        if ( null === $r ) { return fake_central( $request ); }
        return is_callable( $r ) ? $r( $request ) : $r;
    }, 10, 2 );
}

/** Central's signed central-pairing/1 reply for the request the plugin sent. */
function signed_pairing( $request ) {
    $sent = json_decode( $request['body'], true );
    $now  = time();
    $body = json_encode( array(
        'contract' => 'central-pairing/1', 'site' => $sent['site'], 'company_uuid' => COMPANY,
        'operations' => array( 'hosted.request', 'entitlements.read' ), 'nonce' => $sent['nonce'],
        'issued_at' => $now, 'expires_at' => $now + 600, 'feature_endpoint' => FEATURE,
    ) );
    return array( 'status_code' => 200, 'body' => $body, 'headers' => array(
        'X-TZFD-Timestamp' => (string) $now, 'X-TZFD-Nonce' => $sent['nonce'],
        'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $GLOBALS['tz_secret'], (string) $now, $sent['nonce'], $body ),
    ) );
}

/** GET /api/tzfd/entitlements as Central answers it: 400, 401 or 409 on a bad request, else 200 with plan_level. */
function fake_central( $request ) {
    $h = $request['headers'];
    $refuse = function ( $http, $why ) { $GLOBALS['tz_refused'][] = $why; return array( 'status_code' => $http, 'body' => json_encode( array( 'error' => $why ) ) ); };
    if ( 'GET' !== $request['method'] ) { return $refuse( 405, 'method' ); }
    if ( ( $h['X-TZFD-Contract'] ?? '' ) !== 'tzfd-entitlements/1' ) { return $refuse( 400, 'contract' ); }
    if ( 1 !== preg_match( '/^[A-Za-z0-9_.-]{1,64}$/', $h['X-TZFD-Site'] ?? '' ) ) { return $refuse( 400, 'site' ); }
    $ts = $h['X-TZFD-Timestamp'] ?? '';
    if ( 1 !== preg_match( '/^\d{10}$/', $ts ) || abs( (int) $ts - time() ) > 300 ) { return $refuse( 400, 'stale' ); }
    if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $h['X-TZFD-Nonce'] ?? '' ) ) { return $refuse( 400, 'nonce' ); }
    if ( 1 !== preg_match( '/^Bearer ([0-9a-f]{64})$/', $h['Authorization'] ?? '', $m ) || ! hash_equals( $GLOBALS['tz_secret'], $m[1] ) ) {
        return $refuse( 401, 'unauthenticated' );
    }
    $key = $h['X-TZFD-Site'] . '|' . $h['X-TZFD-Nonce'];
    if ( isset( $GLOBALS['tz_nonces'][ $key ] ) ) { return $refuse( 409, 'replayed' ); }
    $GLOBALS['tz_nonces'][ $key ] = true;
    $body  = json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => $h['X-TZFD-Site'], 'plan_level' => $GLOBALS['tz_plan'] ) );
    $reply = array( 'status_code' => 200, 'body' => $body );
    if ( ! empty( $GLOBALS['tz_sign'] ) ) { $reply['headers'] = sign_plan( $body, $h['X-TZFD-Nonce'] ); }
    return $reply;
}

/** Supercharged's signature headers for a plan reply body (server PR #1018). */
function sign_plan( $body, $nonce ) {
    $ts = (string) time();
    return array(
        'X-TZFD-Contract' => 'tzfd-entitlements/1', 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce,
        'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $GLOBALS['tz_secret'], $ts, $nonce, $body ),
    );
}

/** Replaces the secret store: 'stale' returns the secret stored at pairing, 'new' the one Central now holds. */
function use_secret_store( $mode ) {
    $GLOBALS['tz_filters']['tzsem_central_site_secret'] = array( function () use ( $mode ) { return 'stale' === $mode ? get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' ) : $GLOBALS['tz_secret']; } );
}

function cached() { return get_option( TZSEM_AI_Services::OPTION, null ); }
function level( $now = null ) { return TZSEM_AI_Services::resolve( cached(), 1, $now )['level']; }
function pair() { return TZSEM_AI_Pairing::pair( CODE ); }

// ---- A. Nothing is sent before pairing ----
reset_state();
$r = E::refresh();
check( 'A1 an unpaired site sends nothing and reports not_paired', 'not_paired' === $r['status'] && 0 === count( $GLOBALS['tz_gets'] ) );
check( 'A2 an unpaired site is on Free', 'free_ai' === level() && null === cached() );
check( 'A3 the default entitlements address is on Central (https://titanzero.pro)', 'https://titanzero.pro/api/tzfd/entitlements' === E::endpoint() );

// ---- B. Pairing reads the plan at once, with exactly Central's request ----
reset_state();
$r = pair();
check( 'B1 pairing succeeds', 'paired' === $r['status'] );
check( 'B2 pairing asks Central for the plan once', 1 === count( $GLOBALS['tz_gets'] ) && array() === $GLOBALS['tz_refused'], implode( ',', $GLOBALS['tz_refused'] ) );
$get = $GLOBALS['tz_gets'][0];
check( 'B3 the plan request is a GET to Central\'s entitlements route, with no redirects', 'GET' === $get['method'] && 'https://titanzero.pro/api/tzfd/entitlements' === $get['url'] && 0 === $get['redirection'] );
check( 'B4 headers are exactly Authorization, X-TZFD-Contract, X-TZFD-Site, X-TZFD-Timestamp and X-TZFD-Nonce',
    array( 'Authorization', 'X-TZFD-Contract', 'X-TZFD-Nonce', 'X-TZFD-Site', 'X-TZFD-Timestamp' ) === ( function ( $k ) { sort( $k ); return $k; } )( array_keys( $get['headers'] ) ) );
check( 'B5 X-TZFD-Site is the paired site', TZSEM_AI_Pairing::site_id() === $get['headers']['X-TZFD-Site'] );
check( 'B6 the bearer is the per-site secret, and the request has no body', 'Bearer ' . $GLOBALS['tz_secret'] === $get['headers']['Authorization'] && ! isset( $get['body'] ) );
check( 'B7 the free plan is cached as Free', 'free_ai' === level() && 'central' === cached()['source'] && 'free' === cached()['plan_level'] );
$check = E::last_check();
check( 'B8 the last check is ok, free, and holds no secret', 'ok' === $check['status'] && 'free' === $check['plan_level'] && false === strpos( serialize( get_option( E::STATE_OPTION ) ), $GLOBALS['tz_secret'] ) && true === $check['signature_verified'] );

// ---- C. Each plan level switches the hosted services ----
$GLOBALS['tz_plan'] = 'assistant';
$r = E::refresh();
check( 'C1 assistant from Central turns on the AI Assistant', 'ok' === $r['status'] && 'assistant' === $r['plan_level'] && 'assistant' === level() );
check( 'C2 assistant does not turn on the Agent Team', ! TZSEM_AI_Services::remote_service_allowed( 'agent_team', TZSEM_AI_Services::resolve( cached(), 1 ) ) );
check( 'C2a signed paid cache is confirmed for current active local site without a transport call', true === E::verified_paid_payload( cached() ) && true === E::last_check()['signature_verified'] );
$test_payload = cached();
check( 'C2b wrong company, expired or malformed cache never claims a confirmed paid plan', ! E::verified_paid_payload( array_merge( $test_payload, array( 'company_id' => 999 ) ) ) && ! E::verified_paid_payload( array_merge( $test_payload, array( 'expires_at' => time() - 1 ) ) ) && ! E::verified_paid_payload( array_merge( $test_payload, array( 'checked_at' => 'yesterday' ) ) ) );

$GLOBALS['tz_plan'] = 'agent_team';
E::refresh();
$resolved = TZSEM_AI_Services::resolve( cached(), 1 );
check( 'C3 agent_team from Central turns on the AI Agent Team, which includes the Assistant', 'agent_team' === $resolved['level'] && $resolved['assistant'] && $resolved['agent_team'] );
check( 'C4 the connector status shows the reported tier', array( 'agent_team' ) === TZSEM_AI_Connector::status()['entitlements'] );
$GLOBALS['tz_plan'] = 'free';
E::refresh();
check( 'C5 free from Central switches the paid levels off at once', 'free_ai' === level() );
check( 'C6 local features stay on at Free', true === TZSEM_AI_Services::local_features_enabled( TZSEM_AI_Services::resolve( cached(), 1 ) ) );
check( 'C7 each request used a fresh nonce (Central saw no replay)', ! in_array( 'replayed', $GLOBALS['tz_refused'], true ) && count( $GLOBALS['tz_nonces'] ) === count( $GLOBALS['tz_gets'] ) );

// ---- D. Central unreachable or busy: the last confirmed plan stays until it expires, then Free ----
$GLOBALS['tz_plan'] = 'agent_team';
$t0 = time();
E::refresh( $t0 );
foreach ( array(
    'offline'      => array( 'error' => 'offline' ),
    'unavailable'  => array( 'status_code' => 503, 'body' => '{"error":"entitlement_unavailable"}' ),
    'rate_limited' => array( 'status_code' => 429, 'body' => '{"error":"rate_limited"}' ),
    'replayed'     => array( 'status_code' => 409, 'body' => '{"error":"replayed"}' ),
    'rejected'     => array( 'status_code' => 400, 'body' => '{"error":"invalid_request"}' ),
) as $want => $answer ) {
    $GLOBALS['tz_central'] = $answer;
    $r = E::refresh( $t0 + 60 );
    check( "D1 {$want}: reported, and the Agent Team plan is kept", $want === $r['status'] && 'agent_team' === level( $t0 + 60 ) );
}
$GLOBALS['tz_central'] = function () { throw new RuntimeException( 'boom' ); };
$r = E::refresh( $t0 + 60 );
check( 'D2 a transport exception is offline, not fatal, and keeps the plan', 'offline' === $r['status'] && 'agent_team' === level( $t0 + 60 ) );
check( 'D3 the cached plan expires after the TTL (12 hours by default), then the site is on Free', 43200 === E::ttl() && 'agent_team' === level( $t0 + 43199 ) && 'free_ai' === level( $t0 + 43200 ) );

// ---- E. Answers that are not a valid tzfd-entitlements/1 reply for this site ----
$GLOBALS['tz_central'] = null;
E::refresh( $t0 );
$site = TZSEM_AI_Pairing::site_id();
foreach ( array(
    'E1 another contract'    => json_encode( array( 'contract' => 'tzfd-entitlements/2', 'site' => $site, 'plan_level' => 'free' ) ),
    'E2 another site'        => json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => 'other-site', 'plan_level' => 'free' ) ),
    'E3 an unknown level'    => json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => $site, 'plan_level' => 'pro' ) ),
    'E4 a level of the wrong type' => json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => $site, 'plan_level' => array( 'free' ) ) ),
    'E5 a missing level'     => json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => $site ) ),
    'E6 not JSON'            => 'not json',
    'E7 a JSON list'         => json_encode( array( 'tzfd-entitlements/1', $site, 'free' ) ),
    'E8 a body over 4096 bytes' => json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => $site, 'plan_level' => 'free', 'pad' => str_repeat( 'x', 4100 ) ) ),
) as $label => $body ) {
    $GLOBALS['tz_central'] = array( 'status_code' => 200, 'body' => $body );
    $r = E::refresh( $t0 + 60 );
    check( "{$label} is invalid_response and the plan is unchanged", 'invalid_response' === $r['status'] && 'agent_team' === level( $t0 + 60 ) );
}
$GLOBALS['tz_central'] = function ( $request ) use ( $site ) {
    $body = json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => $site, 'plan_level' => 'assistant', 'plan_level_until' => null ) );
    return array( 'status_code' => 200, 'body' => $body, 'headers' => sign_plan( $body, $request['headers']['X-TZFD-Nonce'] ) );
};
$r = E::refresh( $t0 + 60 );
check( 'E9 fields Central may add later are ignored', 'ok' === $r['status'] && 'assistant' === level( $t0 + 60 ) );

// ---- F. 401: Central no longer accepts the site (revoked, or secret rotated): the pairing ends (issue #543) ----
$GLOBALS['tz_central'] = null;
$GLOBALS['tz_plan']    = 'agent_team';
E::refresh();
$GLOBALS['tz_secret'] = bin2hex( random_bytes( 32 ) ); // the operator rotated the secret in Central only
use_secret_store( 'stale' );
$r = E::refresh();
check( 'F1 401 is unauthenticated and removes the cached plan at once', 'unauthenticated' === $r['status'] && null === cached() && 'free_ai' === level() );
check( 'F2 the last check records unauthenticated', 'unauthenticated' === E::last_check()['status'] );
check( 'F2b 401 ends the Central pairing and removes its credential', false === TZSEM_Central_Tenant::status()['connected'] && '' === (string) get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' ) );
check( 'F2c 401 removes the AI connector secret, endpoint and consent, so no hosted request is sent', false === TZSEM_AI_Connector::status()['secret_set'] && false === TZSEM_AI_Connector::status()['endpoint_set'] && false === TZSEM_AI_Connector::status()['consent'] );
check( 'F2d the revocation is recorded for the AI Services screen, with no secret', 'revoked' === TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() )['state'] && false === strpos( serialize( get_option( TZSEM_Central_Tenant::ENDED_OPTION ) ), $GLOBALS['tz_secret'] ) );
$GLOBALS['tz_gets'] = array();
check( 'F2e after the revocation the hourly check sends nothing (not_paired)', 'not_paired' === E::refresh()['status'] && 0 === count( $GLOBALS['tz_gets'] ) );
use_secret_store( 'new' ); // the operator put the new secret in wp-config.php
$r = pair();               // and the owner pairs again with a new code
check( 'F3 with the new secret in the secret store and a new pairing code, the plan is read again', 'paired' === $r['status'] && 'agent_team' === level() && 'ok' === E::last_check()['status'] );
check( 'F3b pairing again clears the revocation notice', 'active' === TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() )['state'] );

// ---- G. Secrets ----
$GLOBALS['tz_filters']['tzsem_central_site_secret'] = array( function () { return 'not-64-hex-' . str_repeat( 'z', 40 ); } );
$stored = get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' );
$GLOBALS['tz_secret'] = $stored;
$GLOBALS['tz_gets']   = array();
$r = E::refresh();
check( 'G1 a secret-store value Central would refuse falls back to the secret stored at pairing', 'ok' === $r['status'] && 'Bearer ' . $stored === $GLOBALS['tz_gets'][0]['headers']['Authorization'] );
update_option( TZSEM_Central_Tenant::SECRET_OPTION, str_repeat( 'Z', 64 ) );
$GLOBALS['tz_gets'] = array();
$r = E::refresh();
check( 'G2 without a 64 lower-case hex secret nothing is sent (secret_missing), and the plan is kept', 'secret_missing' === $r['status'] && 0 === count( $GLOBALS['tz_gets'] ) && 'agent_team' === level() );
update_option( TZSEM_Central_Tenant::SECRET_OPTION, $stored );
$r = E::refresh();
check( 'G3 no result, cached option or last check contains the secret', false === strpos( json_encode( $r ), $stored ) && false === strpos( serialize( cached() ), $stored ) && false === strpos( serialize( get_option( E::STATE_OPTION ) ), $stored ) );

// ---- H. Address and settings ----
reset_state();
add_filter( 'tzsem_ai_pairing_endpoint', function () { return 'https://central.example.test/prefix/api/tzfd/pair'; } );
check( 'H1 the entitlements address follows the pairing endpoint\'s path', 'https://central.example.test/prefix/api/tzfd/entitlements' === E::endpoint() );
reset_state();
add_filter( 'tzsem_ai_pairing_endpoint', function () { return 'https://central.example.test:8443/custom-pairing'; } );
check( 'H2 any other pairing path uses /api/tzfd/entitlements on the same origin', 'https://central.example.test:8443/api/tzfd/entitlements' === E::endpoint() );
reset_state();
add_filter( 'tzsem_central_url', function () { return 'https://staging.titanzero.pro'; } );
check( 'H3 the Central address setting moves the entitlements address too', 'https://staging.titanzero.pro/api/tzfd/entitlements' === E::endpoint() );
reset_state();
pair();
add_filter( 'tzsem_ai_pairing_endpoint', function () { return ''; } );
$GLOBALS['tz_gets'] = array();
$r = E::refresh();
check( 'H4 with pairing turned off, nothing is sent (central_off)', 'central_off' === $r['status'] && 0 === count( $GLOBALS['tz_gets'] ) );
reset_state();
add_filter( 'tzsem_central_entitlements_ttl', function () { return 60; } );
check( 'H5 the TTL filter is bounded to at least one hour', 3600 === E::ttl() );
reset_state();
add_filter( 'tzsem_central_entitlements_ttl', function () { return 10 * 86400; } );
check( 'H6 the TTL filter is bounded to at most 48 hours', 172800 === E::ttl() );

// ---- H7-H15. The bearer destination is pinned to the verified pairing origin. ----
reset_state();
$GLOBALS['tz_plan'] = 'assistant';
pair();
$site = TZSEM_AI_Pairing::site_id();
check( 'H7 successful pairing pins the actual canonical HTTPS origin', 'https://titanzero.pro' === TZSEM_Central_Tenant::pairing_origin( $site ) );
TZSEM_AI_Connector::grant_consent( array( 'faq' ) );
add_filter( 'tzsem_ai_pairing_endpoint', function () { return 'https://other.example.test/api/tzfd/pair'; } );
$GLOBALS['tz_gets'] = array();
$r = E::refresh();
check( 'H8 changed HTTPS host receives no bearer and existing paid admission is withdrawn', 'origin_mismatch' === $r['status'] && array() === $GLOBALS['tz_gets'] && 'free_ai' === level() && ! TZSEM_AI_Connector::status()['consent'] );
check( 'H9 origin mismatch preserves the previous pin and local pairing, not the new destination', 'https://titanzero.pro' === TZSEM_Central_Tenant::pairing_origin( $site ) && $site === E::paired_site_id() );
check( 'H10 an explicit new signed pairing pins the new origin and checks the new plan', 'paired' === pair()['status'] && 'https://other.example.test' === TZSEM_Central_Tenant::pairing_origin( $site ) && 'assistant' === level() && 'https://other.example.test/api/tzfd/entitlements' === $GLOBALS['tz_gets'][0]['url'] && ! TZSEM_AI_Connector::status()['consent'] );
add_filter( 'tzsem_ai_pairing_endpoint', function () { return 'https://other.example.test:8443/api/tzfd/pair'; } );
$GLOBALS['tz_gets'] = array();
check( 'H11 changed HTTPS port cannot receive a bearer', 'origin_mismatch' === E::refresh()['status'] && array() === $GLOBALS['tz_gets'] );

reset_state();
$GLOBALS['tz_plan'] = 'assistant';
pair();
$legacy = get_option( TZSEM_Central_Tenant::OPTION );
unset( $legacy['pairing_origin'] );
update_option( TZSEM_Central_Tenant::OPTION, $legacy );
$GLOBALS['tz_gets'] = array();
check( 'H12 legacy record without pin may refresh only at exact canonical route', 'ok' === E::refresh()['status'] && 1 === count( $GLOBALS['tz_gets'] ) && 'https://titanzero.pro/api/tzfd/entitlements' === $GLOBALS['tz_gets'][0]['url'] );
add_filter( 'tzsem_ai_pairing_endpoint', function () { return 'https://titanzero.pro/other/pair'; } );
$GLOBALS['tz_gets'] = array();
check( 'H13 legacy record cannot send the bearer even to another path on the canonical host', 'origin_mismatch' === E::refresh()['status'] && array() === $GLOBALS['tz_gets'] );

reset_state();
$GLOBALS['tz_plan'] = 'assistant';
pair();
E::ensure_schedule();
add_filter( 'tzsem_ai_pairing_endpoint', function () { return 'https://other.example.test/api/tzfd/pair'; } );
$GLOBALS['tz_gets'] = array();
E::run_scheduled();
check( 'H14 a stale scheduled refresh after host change sends nothing, clears cron and closes paid admission', array() === $GLOBALS['tz_gets'] && ! wp_next_scheduled( E::CRON ) && 'free_ai' === level() && 'origin_mismatch' === E::last_check()['status'] );

reset_state();
pair();
$broken = get_option( TZSEM_Central_Tenant::OPTION );
$broken['pairing_origin'] = null;
update_option( TZSEM_Central_Tenant::OPTION, $broken );
$GLOBALS['tz_gets'] = array();
check( 'H15 malformed pin fails closed instead of falling back', 'origin_mismatch' === E::refresh()['status'] && array() === $GLOBALS['tz_gets'] );

// ---- I. Disconnect removes the plan, and the hosted gate follows the plan ----
reset_state();
$GLOBALS['tz_plan'] = 'agent_team';
pair();
check( 'I1 after pairing on the Agent Team plan the site is on Agent Team', 'agent_team' === level() );
TZSEM_AI_Connector::disconnect();
check( 'I2 disconnect removes the cached plan and the last check', null === cached() && array() === get_option( E::STATE_OPTION, array() ) && 'free_ai' === level() );
$GLOBALS['tz_gets'] = array();
check( 'I3 after disconnect nothing is sent', 'not_paired' === E::refresh()['status'] && 0 === count( $GLOBALS['tz_gets'] ) );

// ---- J. Schedule hooks ----
$GLOBALS['tz_actions'] = array();
E::register();
check( 'J1 register() hooks the hourly check and the schedule keeper', isset( $GLOBALS['tz_actions']['tzsem_central_entitlements_refresh'], $GLOBALS['tz_actions']['admin_init'] ) );
$hooks = include __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/tzsem-cron-hooks.php';
check( 'J2 the cron hook is cleared on deactivation and uninstall', in_array( E::CRON, $hooks, true ) );

// ---- J3. Free automatic polling must never reach the transport ----
reset_state();
E::ensure_schedule();
E::run_scheduled();
check( 'J3 unpaired automatic check makes no request or schedule', 0 === count( $GLOBALS['tz_gets'] ) && false === wp_next_scheduled( E::CRON ) );
pair();
$before = count( $GLOBALS['tz_gets'] );
E::ensure_schedule();
check( 'J4 paired Free does not schedule automatic polling', false === wp_next_scheduled( E::CRON ) );
wp_schedule_event( time() + 60, 'hourly', E::CRON ); // stale schedule from an older installation.
E::run_scheduled();
check( 'J5 paired Free stale cron sends nothing and clears schedule', $before === count( $GLOBALS['tz_gets'] ) && false === wp_next_scheduled( E::CRON ) );
$GLOBALS['tz_plan'] = 'assistant';
E::refresh();
E::ensure_schedule();
check( 'J6 explicit plan check recovers paid service and schedules polling', 'assistant' === level() && false !== wp_next_scheduled( E::CRON ) );
$before = count( $GLOBALS['tz_gets'] );
E::run_scheduled();
check( 'J7 verified paid cron refreshes once', $before + 1 === count( $GLOBALS['tz_gets'] ) && false !== wp_next_scheduled( E::CRON ) );
$paid = cached();
$pin = get_option( E::SIGNATURE_OPTION, '' );
foreach ( array( 'expired' => array( 'expires_at' => time() - 1 ), 'revoked' => array( 'state' => 'revoked' ), 'wrong company' => array( 'company_id' => 2 ), 'unverified' => array( 'source' => 'unverified' ), 'unknown contract' => array( 'contract' => 'other' ) ) as $name => $change ) {
    update_option( TZSEM_AI_Services::OPTION, array_replace( $paid, $change ) );
    wp_schedule_event( time() + 60, 'hourly', E::CRON );
    $before = count( $GLOBALS['tz_gets'] );
    E::run_scheduled();
    check( 'J8 ' . $name . ' entitlement does not poll and clears cron', $before === count( $GLOBALS['tz_gets'] ) && false === wp_next_scheduled( E::CRON ) );
}
update_option( TZSEM_AI_Services::OPTION, $paid );
delete_option( E::SIGNATURE_OPTION );
$before = count( $GLOBALS['tz_gets'] );
E::ensure_schedule();
E::run_scheduled();
check( 'J9 missing signed site pin cannot poll', $before === count( $GLOBALS['tz_gets'] ) && false === wp_next_scheduled( E::CRON ) );
update_option( E::SIGNATURE_OPTION, $pin );
E::ensure_schedule();
$GLOBALS['tz_plan'] = 'free';
$before = count( $GLOBALS['tz_gets'] );
E::run_scheduled();
check( 'J10 signed downgrade clears polling immediately', $before + 1 === count( $GLOBALS['tz_gets'] ) && 'free_ai' === level() && false === wp_next_scheduled( E::CRON ) );
$before = count( $GLOBALS['tz_gets'] );
E::run_scheduled();
check( 'J11 subsequent Free cron makes no request', $before === count( $GLOBALS['tz_gets'] ) );


// ---- K. Signed Supercharged entitlement receipts (server PR #1018) ----
reset_state();
pair();
function signed_plan_reply( $request, $mode = 'ok' ) {
    $reply = fake_central( $request );
    $nonce = $request['headers']['X-TZFD-Nonce'];
    $ts = (string) time();
    if ( 'stale' === $mode ) { $ts = (string) ( time() - 601 ); }
    if ( 'nonce' === $mode ) { $nonce = bin2hex( random_bytes( 16 ) ); }
    $reply['headers'] = array(
        'X-TZFD-Contract' => E::CONTRACT,
        'X-TZFD-Timestamp' => $ts,
        'X-TZFD-Nonce' => $nonce,
        'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $GLOBALS['tz_secret'], $ts, $nonce, $reply['body'] ),
    );
    if ( 'tamper' === $mode ) { $reply['body'] = str_replace( '"assistant"', '"agent_team"', $reply['body'] ); }
    if ( 'partial' === $mode ) { unset( $reply['headers']['X-TZFD-Signature'] ); }
    if ( 'contract' === $mode ) { $reply['headers']['X-TZFD-Contract'] = 'other/1'; }
    return $reply;
}
$GLOBALS['tz_plan'] = 'assistant';
$GLOBALS['tz_central'] = function ( $request ) { return signed_plan_reply( $request ); };
$r = E::refresh();
check( 'K1 valid signed response updates plan and pins signed mode', 'ok' === $r['status'] && 'assistant' === level() && TZSEM_AI_Pairing::site_id() === get_option( E::SIGNATURE_OPTION ) );
foreach ( array( 'tamper', 'stale', 'nonce', 'partial', 'contract' ) as $mode ) {
    $GLOBALS['tz_central'] = function ( $request ) use ( $mode ) { return signed_plan_reply( $request, $mode ); };
    $r = E::refresh();
    check( "K2 {$mode} signed response refused", 'invalid_response' === $r['status'] && 'assistant' === level() );
}
$GLOBALS['tz_plan'] = 'agent_team';
$GLOBALS['tz_central'] = null;
$GLOBALS['tz_sign'] = false;
$r = E::refresh();
check( 'K3 unsigned upgrade refused after signed mode is pinned', 'unsigned_refused' === $r['status'] && 'assistant' === level() );
$GLOBALS['tz_central'] = function ( $request ) { return signed_plan_reply( $request ); };
$r = E::refresh();
check( 'K4 valid signed upgrade still accepted', 'ok' === $r['status'] && 'agent_team' === level() );
TZSEM_AI_Connector::disconnect();
check( 'K5 disconnect clears signed pin', '' === get_option( E::SIGNATURE_OPTION, '' ) );

// ---- K6-K9. Strict cutover is the default (issue #551): no constant defined, an unsigned reply never counts ----
reset_state();
$GLOBALS['tz_sign'] = false;
pair();
check( 'K6 by default an unsigned initial plan is refused', 'unsigned_refused' === E::last_check()['status'] && null === cached() );
check( 'K6 by default signed replies are required', true === E::require_signed() );
$GLOBALS['tz_plan'] = 'free';
$r = E::refresh();
check( 'K8 by default an unsigned free reply is refused too and changes nothing', 'unsigned_refused' === $r['status'] && null === cached() );
add_filter( 'tzsem_require_signed_entitlements', function () { return false; } );
check( 'K9 a filter cannot turn the signature requirement off', true === E::require_signed() );
unset( $GLOBALS['tz_filters']['tzsem_require_signed_entitlements'] );
$GLOBALS['tz_plan'] = 'assistant';
$GLOBALS['tz_central'] = function ( $request ) { return signed_plan_reply( $request ); };
$r = E::refresh();
check( 'K7 by default a valid signed plan is accepted', 'ok' === $r['status'] && 'assistant' === level() );
$GLOBALS['tz_central'] = null;

// The owner's opt-out for an older server that does not sign yet. Defined once, so every check after this runs with it.
define( 'TZSEM_REQUIRE_SIGNED_ENTITLEMENTS', false );
check( 'K10 with the opt-out defined as false, signed replies are not required', false === E::require_signed() );
add_filter( 'tzsem_require_signed_entitlements', function () { return true; } );
check( 'K11 a filter can still require signed replies under the opt-out', true === E::require_signed() );
unset( $GLOBALS['tz_filters']['tzsem_require_signed_entitlements'] );

// ---- L. Under the opt-out, no unsigned paid grant (issue #551): an older unsigned server may only move a site down to Free ----
reset_state();
$GLOBALS['tz_sign'] = false;
$GLOBALS['tz_plan'] = 'agent_team';
pair();
check( 'L1 an unsigned agent_team plan at pairing is refused and nothing paid is cached', 'unsigned_paid_refused' === E::last_check()['status'] && null === cached() && 'free_ai' === level() );
$GLOBALS['tz_plan'] = 'assistant';
$r = E::refresh();
check( 'L2 an unsigned assistant plan is refused', 'unsigned_paid_refused' === $r['status'] && 'free_ai' === level() && '' === get_option( E::SIGNATURE_OPTION, '' ) );
check( 'L3 the refusal holds no secret', false === strpos( serialize( get_option( E::STATE_OPTION ) ), $GLOBALS['tz_secret'] ) );
$GLOBALS['tz_plan'] = 'free';
$r = E::refresh();
check( 'L4 an unsigned free plan is still applied during migration (a downgrade is safe) without claiming signed confirmation', 'ok' === $r['status'] && 'free' === cached()['plan_level'] && 'free_ai' === level() && false === E::last_check()['signature_verified'] && false === E::verified_paid_payload( cached() ) );
$GLOBALS['tz_sign'] = true;
$GLOBALS['tz_plan'] = 'assistant';
$t0 = time();
$r = E::refresh( $t0 );
check( 'L5 a signed assistant plan from the same server is applied', 'ok' === $r['status'] && 'assistant' === level( $t0 ) );
reset_state();
pair();
$GLOBALS['tz_plan'] = 'agent_team';
$t0 = time();
E::refresh( $t0 );
// The pin is removed by hand to model a site that never pinned: an unsigned paid reply must still not extend the plan.
delete_option( E::SIGNATURE_OPTION );
$GLOBALS['tz_sign'] = false;
$r = E::refresh( $t0 + 200 );
check( 'L6 an unsigned paid reply does not refresh a cached paid plan, which then expires to Free', 'unsigned_paid_refused' === $r['status'] && 'agent_team' === level( $t0 + 200 ) && 'free_ai' === level( $t0 + 43200 ) );

echo "\n{$GLOBALS['tz_pass']} passed, {$GLOBALS['tz_fail']} failed\n";
exit( 0 === $GLOBALS['tz_fail'] ? 0 : 1 );
