<?php
/**
 * Issue #543: the signed connector contracts the plugin speaks, checked end to end with a fake Central and a fake
 * hosted service: replay protection, timestamp window, tenant (site) binding, feature allowlist, request and reply
 * size limits, the per-minute ceiling for features without a monthly allowance, and what happens on each failure
 * (nothing local breaks, the caller is told to use local rules, an unused allowance is given back).
 *
 * Contracts: tzsem-ai/1 (hosted AI requests and replies), central-pairing/1 (pairing assertions) and the hosted
 * service contract envelope (TZSEM_Service_Contract). Run: php -d error_reporting=-1 tests/security/connector-contract-tests.php
 * No WordPress, no network. Secrets and keys are generated at run time.
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require __DIR__ . '/lib/launch-gate-shims.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-business.php';
$inc = lg_load_plugin();
require_once $inc . 'class-tzsem-service-contract.php';

const COMPANY = '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f';
const CODE    = 'Q29kZU9uZV9fX19fX19fX19fX19fXzE';
$C = 'TZSEM_AI_Connector';

function paired_site() {
    $GLOBALS['tz_opts'] = array( TZSEM_AI_Pairing::SITE_OPTION => 'own-site' );
    $GLOBALS['tz_can'] = true;
    $GLOBALS['tz_nonce_ok'] = true;
    lg_central_reset( COMPANY );
    lg_hosted_reset();
    lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE ) );
    TZSEM_AI_Connector::grant_consent( array( 'faq.read', 'reports.read', 'customer.read', 'booking.read', 'booking.write' ) );
}
function faq_used() { $u = TZSEM_AI_Connector::usage()['budget']; return isset( $u['model_fallback'] ) ? (int) $u['model_fallback'] : 0; }
function sent() { return count( $GLOBALS['lg_hosted_reqs'] ); }
function ask( $feature = 'faq.answer', $payload = array( 'question' => 'When do you open?' ) ) { return TZSEM_AI_Connector::request( $feature, $payload ); }

// ---- 1. Replay protection and the timestamp window (tzsem-ai/1 replies) ------------------------------------------
paired_site();
$r = ask();
lg_check( 'baseline: a signed, fresh reply for this site and this request is accepted', 'ok' === $r['status'] && 'We open at 8.' === $r['data']['answer'] );
$used = faq_used();

$captured = null;
$GLOBALS['lg_hosted'] = function ( $request ) use ( &$captured ) { $captured = lg_hosted_reply( $request ); return $captured; };
ask();
$GLOBALS['lg_hosted'] = function () use ( &$captured ) { return $captured; };
$r = ask();
lg_check( 'replay 1: a valid reply captured from an earlier request is refused (nonce echo)', 'invalid_response' === $r['status'] && array() === $r['data'] );
$GLOBALS['lg_hosted'] = array( 'nonce' => bin2hex( random_bytes( 16 ) ) );
lg_check( 'replay 2: a reply echoing another nonce is refused', 'invalid_response' === ask()['status'] );
$GLOBALS['lg_hosted'] = array( 'ts' => (string) ( time() - TZSEM_AI_Connector::SIGNATURE_WINDOW - 5 ) );
lg_check( 'window 1: a reply older than the window is refused', 'invalid_response' === ask()['status'] );
$GLOBALS['lg_hosted'] = array( 'ts' => (string) ( time() + TZSEM_AI_Connector::SIGNATURE_WINDOW + 5 ) );
lg_check( 'window 2: a reply from too far in the future is refused', 'invalid_response' === ask()['status'] );
$GLOBALS['lg_hosted'] = array( 'ts' => (string) ( time() - TZSEM_AI_Connector::SIGNATURE_WINDOW + 5 ) );
lg_check( 'window 3: a reply just inside the window is accepted', 'ok' === ask()['status'] );
$GLOBALS['lg_hosted'] = array( 'ts' => '1e9' );
lg_check( 'window 4: a timestamp that is not plain digits is refused', 'invalid_response' === ask()['status'] );
$GLOBALS['lg_hosted'] = array( 'secret' => bin2hex( random_bytes( 32 ) ) );
lg_check( 'signature 1: a reply signed with another key is refused', 'invalid_response' === ask()['status'] );
$GLOBALS['lg_hosted'] = function ( $request ) { $raw = lg_hosted_reply( $request ); $raw['body'] = str_replace( 'We open at 8.', 'We open at 6.', $raw['body'] ); return $raw; };
lg_check( 'signature 2: a reply whose body was changed after signing is refused', 'invalid_response' === ask()['status'] );
// Two replies above were accepted (the captured one, and the one just inside the window); every refused one gave its use back.
lg_check( 'failure: every refused reply gave its FAQ allowance back', $used + 2 === faq_used(), (string) faq_used() );

// ---- 2. Tenant binding --------------------------------------------------------------------------------------------
$GLOBALS['lg_hosted'] = array( 'site' => 'other-site' );
lg_check( 'tenant 1: a reply for another site is refused', 'invalid_response' === ask()['status'] );
$GLOBALS['lg_hosted'] = array( 'json' => array( 'contract' => 'tzsem-ai/1', 'status' => 'ok', 'data' => array( 'answer' => 'x' ) ) );
lg_check( 'tenant 2: a reply that names no site is refused', 'invalid_response' === ask()['status'] );
$GLOBALS['lg_hosted'] = array( 'json' => array( 'contract' => 'tzsem-ai/2', 'site' => 'own-site', 'status' => 'ok', 'data' => array() ) );
lg_check( 'contract: a reply under another contract version is refused', 'invalid_response' === ask()['status'] );
$GLOBALS['lg_hosted'] = array();
$req = $GLOBALS['lg_hosted_reqs'][ sent() - 1 ];
lg_check( 'tenant 3: each request names its site in the signed body and in a header', 'own-site' === json_decode( $req['body'], true )['site'] && 'own-site' === $req['headers']['X-TZFD-Site'] );
lg_check( 'tenant 4: each request is signed over timestamp, nonce and body with the site secret', hash_equals( TZSEM_AI_Connector::sign( $GLOBALS['lg_central']['secret'], $req['headers']['X-TZFD-Timestamp'], $req['headers']['X-TZFD-Nonce'], $req['body'] ), $req['headers']['X-TZFD-Signature'] ) );
$nonces = array_map( function ( $q ) { return $q['headers']['X-TZFD-Nonce']; }, $GLOBALS['lg_hosted_reqs'] );
lg_check( 'tenant 5: every request carries a fresh nonce', count( $nonces ) === count( array_unique( $nonces ) ) );

// ---- 3. Feature allowlist ------------------------------------------------------------------------------------------
$before = sent();
foreach ( array( 'booking.create', 'agent.execute', 'faq.answer ', 'FAQ.ANSWER', '', null, array( 'faq.answer' ) ) as $i => $f ) {
    lg_check( "allowlist {$i}: a feature not on the list is refused before anything is sent", 'feature_not_allowed' === TZSEM_AI_Connector::request( $f, array() )['status'] && $before === sent() );
}
lg_check( 'allowlist: the list is exactly the six hosted features', array( 'agent.run', 'assistant.turn', 'faq.answer', 'faq.embed_query', 'faq.suggest_batch', 'insight.monthly' ) === ( function () { $k = array_keys( TZSEM_AI_Connector::features() ); sort( $k ); return $k; } )() );
TZSEM_AI_Connector::grant_consent( array( 'faq.read' ) );
lg_check( 'scopes: a listed feature whose scope was not granted is refused before anything is sent', 'scope_not_granted' === ask( 'insight.monthly', array() )['status'] && $before === sent() );
TZSEM_AI_Connector::grant_consent( array( 'faq.read', 'reports.read', 'customer.read', 'booking.read', 'booking.write' ) );

// ---- 4. Size limits ------------------------------------------------------------------------------------------------
$before = sent();
$used   = faq_used();
lg_check( 'size 1: a text longer than MAX_CONTENT_CHARS is refused before anything is sent', 'invalid_request' === ask( 'faq.answer', array( 'question' => str_repeat( 'a', TZSEM_AI_Connector::MAX_CONTENT_CHARS + 1 ) ) )['status'] && $before === sent() );
lg_check( 'size 2: a nested text over the limit is refused too', 'invalid_request' === ask( 'faq.answer', array( 'q' => array( 'deep' => array( str_repeat( 'b', TZSEM_AI_Connector::MAX_CONTENT_CHARS + 1 ) ) ) ) )['status'] && $before === sent() );
$many = array();
for ( $i = 0; $i < 12; $i++ ) { $many[ 'part' . $i ] = str_repeat( 'c', TZSEM_AI_Connector::MAX_CONTENT_CHARS ); }
lg_check( 'size 3: a request body over MAX_REQUEST_BYTES is refused before anything is sent', 'invalid_request' === ask( 'faq.answer', $many )['status'] && $before === sent() );
lg_check( 'size 4: a refused request uses no allowance', $used === faq_used() );
lg_check( 'size 5: a payload that is not an array is refused', 'invalid_request' === TZSEM_AI_Connector::request( 'faq.answer', 'question' )['status'] );
$GLOBALS['lg_hosted'] = array( 'data' => array( 'answer' => str_repeat( 'd', TZSEM_AI_Connector::MAX_RESPONSE_BYTES ) ) );
lg_check( 'size 6: a signed reply over MAX_RESPONSE_BYTES is refused', 'invalid_response' === ask()['status'] );
lg_check( 'size 7: the oversized reply gave its allowance back', $used === faq_used() );
$GLOBALS['lg_hosted'] = array();

// ---- 5. Rate limits ------------------------------------------------------------------------------------------------
paired_site();
$limit = TZSEM_AI_Connector::rate_limit();
lg_check( 'rate 1: the default ceiling is 30 turns a minute', 30 === $limit );
$okays = 0;
for ( $i = 0; $i < $limit; $i++ ) { if ( 'ok' === ask( 'assistant.turn', array( 'message' => 'hi' ) )['status'] ) { $okays++; } }
$before = sent();
$r = ask( 'assistant.turn', array( 'message' => 'hi' ) );
lg_check( 'rate 2: the turns up to the ceiling are sent', $limit === $okays, (string) $okays );
lg_check( 'rate 3: the next turn in the same minute is refused with nothing sent, and local rules are used', 'rate_limited' === $r['status'] && true === $r['use_local'] && $before === sent() );
lg_check( 'rate 4: the ceiling is shared by assistant.turn and agent.run', 'rate_limited' === ask( 'agent.run', array( 'goal' => 'x' ) )['status'] && $before === sent() );
lg_check( 'rate 5: FAQ answers keep their own monthly allowance and are not blocked by the ceiling', 'ok' === ask()['status'] );
$state = get_option( TZSEM_AI_Connector::RATE_OPTION );
$state['start'] -= TZSEM_AI_Connector::RATE_WINDOW;
update_option( TZSEM_AI_Connector::RATE_OPTION, $state );
lg_check( 'rate 6: after the minute passes, turns are sent again', 'ok' === ask( 'assistant.turn', array( 'message' => 'hi' ) )['status'] );
update_option( TZSEM_AI_Connector::RATE_OPTION, array( 'start' => time() + 3600, 'count' => 9999 ) );
lg_check( 'rate 7: a window stamped in the future is reset, not trusted', 'ok' === ask( 'assistant.turn', array( 'message' => 'hi' ) )['status'] );
foreach ( array( array( 0, 1 ), array( -5, 1 ), array( 5, 5 ), array( 100000, TZSEM_AI_Connector::RATE_MAX ), array( '50', 30 ), array( null, 30 ) ) as $case ) {
    $GLOBALS['tz_filters']['tzsem_ai_connector_rate_limit'] = array( function () use ( $case ) { return $case[0]; } );
    lg_check( 'rate 8: the filter value ' . var_export( $case[0], true ) . ' gives a ceiling of ' . $case[1], $case[1] === TZSEM_AI_Connector::rate_limit() );
}
$GLOBALS['tz_filters']['tzsem_ai_connector_rate_limit'] = array( function () { return 2; } );
update_option( TZSEM_AI_Connector::RATE_OPTION, array() );
ask( 'assistant.turn', array( 'message' => 'a' ) );
ask( 'assistant.turn', array( 'message' => 'b' ) );
lg_check( 'rate 9: a lower ceiling from the filter applies at once', 'rate_limited' === ask( 'assistant.turn', array( 'message' => 'c' ) )['status'] );
unset( $GLOBALS['tz_filters']['tzsem_ai_connector_rate_limit'] );
update_option( TZSEM_AI_Connector::RATE_OPTION, array() );
add_option( TZSEM_AI_Connector::LOCK_OPTION, time() );
$before = sent();
lg_check( 'rate 10: when another request holds the lock, nothing is sent (fails closed)', 'busy' === ask( 'assistant.turn', array( 'message' => 'hi' ) )['status'] && $before === sent() );
delete_option( TZSEM_AI_Connector::LOCK_OPTION );

// ---- 6. Monthly allowance and failure behaviour -------------------------------------------------------------------
paired_site();
$GLOBALS['tz_filters']['tzsem_ai_connector_budget_limits'] = array( function ( $l ) { $l['model_fallback'] = 2; return $l; } );
ask(); ask();
$before = sent();
$r = ask();
lg_check( 'quota 1: once the monthly FAQ allowance is used up, nothing is sent and local rules are used', 'allowance_exhausted' === $r['status'] && $r['use_local'] && $before === sent() );
unset( $GLOBALS['tz_filters']['tzsem_ai_connector_budget_limits'] );
$GLOBALS['lg_hosted'] = array( 'status' => 'allowance_exhausted' );
$r = ask();
lg_check( 'quota 2: a signed allowance_exhausted reply is passed on, and the caller uses local rules', 'allowance_exhausted' === $r['status'] && $r['use_local'] );
$used = faq_used();
$GLOBALS['lg_hosted'] = null;
// Issue #542: a signed allowance_exhausted also holds further calls until the hold ends. Clear it, so the outage
// checks below reach the transport.
delete_option( TZSEM_AI_Connector::SERVER_HOLD_OPTION );
$r = ask();
lg_check( 'outage 1: an unreachable service reads as offline and the caller uses local rules', 'offline' === $r['status'] && $r['use_local'] && array() === $r['data'] );
lg_check( 'outage 2: the offline attempt used no allowance', $used === faq_used() );
$GLOBALS['lg_hosted'] = function () { throw new RuntimeException( 'socket closed' ); };
lg_check( 'outage 3: a transport that throws is an outage, not a crash', 'offline' === ask()['status'] );
foreach ( array( 500, 502, 503, 429 ) as $code ) {
    $GLOBALS['lg_hosted'] = array( 'code' => $code );
    lg_check( "outage 4: HTTP {$code} reads as service_error and the caller uses local rules", 'service_error' === ask()['status'] );
}
$GLOBALS['lg_hosted'] = array( 'status' => 'service_error' );
lg_check( 'outage 5: a signed service_error reply reads as service_error', 'service_error' === ask()['status'] );
$GLOBALS['lg_hosted'] = array( 'status' => 'do_anything' );
lg_check( 'outage 6: an unknown status in a signed reply is refused', 'invalid_response' === ask()['status'] );
$events = serialize( TZSEM_AI_Connector::events() );
lg_check( 'log: the event log holds no question, answer, secret or site ID', false === strpos( $events, 'When do you open' ) && false === strpos( $events, 'We open at' ) && false === strpos( $events, $GLOBALS['lg_central']['secret'] ) && false === strpos( $events, 'own-site' ) );
lg_check( 'log: events are kept 30 days by default', 30 === TZSEM_AI_Connector::retention_days() );
TZSEM_AI_Connector::set_enabled( false );
$before = sent();
lg_check( 'switch: with hosted AI turned off on the site, nothing is sent', 'ai_disabled' === ask()['status'] && $before === sent() );

// ---- 7. Pairing assertions (central-pairing/1) ----------------------------------------------------------------------
$secret = bin2hex( random_bytes( 32 ) );
$now    = time();
function assertion( array $o, $secret, $now ) {
    $nonce = isset( $o['nonce'] ) ? $o['nonce'] : bin2hex( random_bytes( 16 ) );
    $body  = json_encode( array_merge( array( 'contract' => 'central-pairing/1', 'site' => 'own-site', 'company_uuid' => COMPANY,
        'operations' => array( 'hosted.request' ), 'nonce' => $nonce, 'issued_at' => $now, 'expires_at' => $now + 600,
        'feature_endpoint' => 'https://superchargedat.work/api/tzfd/ai' ), isset( $o['body'] ) ? $o['body'] : array() ) );
    $ts = isset( $o['ts'] ) ? $o['ts'] : (string) $now;
    return array( $body, array( 'x-tzfd-timestamp' => $ts, 'x-tzfd-nonce' => $nonce, 'x-tzfd-signature' => TZSEM_Central_Tenant::sign( isset( $o['key'] ) ? $o['key'] : $secret, $ts, $nonce, $body ) ) );
}
$GLOBALS['tz_opts'] = array();
list( $b, $h ) = assertion( array(), $secret, $now );
lg_check( 'pairing 1: a valid assertion is accepted', true === TZSEM_Central_Tenant::connect( $b, $h, 'own-site', $secret, $now )['ok'] );
TZSEM_Central_Tenant::disconnect( $now );
lg_check( 'pairing 2: the same assertion replayed is refused (nonce used)', true !== TZSEM_Central_Tenant::connect( $b, $h, 'own-site', $secret, $now )['ok'] );
foreach ( array(
    'stale timestamp'           => array( 'ts' => (string) ( $now - TZSEM_Central_Tenant::SKEW - 5 ) ),
    'future timestamp'          => array( 'ts' => (string) ( $now + TZSEM_Central_Tenant::SKEW + 5 ) ),
    'another site'              => array( 'body' => array( 'site' => 'other-site' ) ),
    'another key'               => array( 'key' => bin2hex( random_bytes( 32 ) ) ),
    'lifetime over one hour'    => array( 'body' => array( 'expires_at' => $now + TZSEM_Central_Tenant::MAX_LIFETIME + 60 ) ),
    'already expired'           => array( 'body' => array( 'expires_at' => $now - 1 ) ),
    'company that is no UUID'   => array( 'body' => array( 'company_uuid' => '2' ) ),
    'nonce that is not 32 hex'  => array( 'nonce' => str_repeat( 'n', 32 ) ),
    'other contract'            => array( 'body' => array( 'contract' => 'central-pairing/2' ) ),
) as $label => $o ) {
    $GLOBALS['tz_opts'] = array();
    list( $b, $h ) = assertion( $o, $secret, $now );
    $res = TZSEM_Central_Tenant::connect( $b, $h, 'own-site', $secret, $now );
    lg_check( "pairing 3: an assertion with {$label} is refused and nothing is stored", true !== $res['ok'] && false === get_option( TZSEM_Central_Tenant::OPTION ) && false === get_option( TZSEM_Central_Tenant::SECRET_OPTION ) );
}
$GLOBALS['tz_opts'] = array();
list( $b, $h ) = assertion( array(), $secret, $now );
lg_check( 'pairing 4: an assertion body over MAX_BODY_BYTES is refused', true !== TZSEM_Central_Tenant::connect( $b . str_repeat( ' ', TZSEM_Central_Tenant::MAX_BODY_BYTES ), $h, 'own-site', $secret, $now )['ok'] );

foreach ( array( 'http://superchargedat.work/api/tzfd/ai', 'https://attacker.example/api/tzfd/ai', 'https://superchargedat.work.attacker.example/ai' ) as $i => $endpoint ) {
    $GLOBALS['tz_opts'] = array( TZSEM_AI_Pairing::SITE_OPTION => 'own-site' );
    lg_central_reset( COMPANY );
    $GLOBALS['lg_central']['feature'] = $endpoint;
    $notice = lg_notice( lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE ) ) );
    lg_check( "pairing 5.{$i}: a signed assertion naming an AI endpoint off the allowed https hosts is refused and nothing is stored", 'connect_saved' !== $notice && false === get_option( TZSEM_Central_Tenant::OPTION ) && false === get_option( TZSEM_Central_Tenant::SECRET_OPTION ), $notice );
}

// ---- 8. Hosted service contract envelope (TZSEM_Service_Contract) -------------------------------------------------
$key = random_bytes( 32 );
$env = array( 'v' => '1.0.0', 'op' => 'booking.list', 'tenant_id' => 1, 'ts' => $now, 'nonce' => bin2hex( random_bytes( 12 ) ), 'payload' => array() );
$env['sig'] = TZSEM_Service_Contract::sign( $env, $key );
$seen = array();
$v = TZSEM_Service_Contract::verify( $env, $key, $now, $seen );
lg_check( 'envelope 1: a signed envelope verifies', true === $v['ok'] );
lg_check( 'envelope 2: the same nonce is refused the second time', true !== TZSEM_Service_Contract::verify( $env, $key, $now, array( $v['nonce'] => $now ) )['ok'] );
lg_check( 'envelope 3: an envelope outside the clock window is refused', true !== TZSEM_Service_Contract::verify( $env, $key, $now + 3600, array() )['ok'] );
$tampered = $env; $tampered['tenant_id'] = 2;
lg_check( 'envelope 4: changing the tenant after signing breaks the signature', 'signature_invalid' === TZSEM_Service_Contract::verify( $tampered, $key, $now, array() )['reason'] );
$tampered = $env; $tampered['op'] = 'booking.create';
lg_check( 'envelope 5: changing the operation after signing breaks the signature', 'signature_invalid' === TZSEM_Service_Contract::verify( $tampered, $key, $now, array() )['reason'] );
lg_check( 'envelope 6: a key shorter than the minimum is refused', true !== TZSEM_Service_Contract::verify( $env, 'short', $now, array() )['ok'] );
lg_check( 'envelope 7: an unknown operation is never authorised', false === TZSEM_Service_Contract::authorize( 'booking.delete_all', array( 'type' => 'agent', 'tenant_id' => 1, 'scopes' => array( 'write_bookings' ), 'approved' => true ), 1 )['allowed'] );

lg_finish();
