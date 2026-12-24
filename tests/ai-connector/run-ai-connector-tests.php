<?php
/**
 * Offline tests for TZSEM_AI_Connector (contract tzsem-ai/1).
 *
 * Run: php -l and then  php tests/ai-connector/run-ai-connector-tests.php
 * No WordPress install and no network: option storage and filters are in-memory shims,
 * and every provider call goes through the fake transport below.
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['tz_opts']    = array();
$GLOBALS['tz_filters'] = array();
$GLOBALS['tz_calls']   = array();
$GLOBALS['tz_reply']   = null;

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
function __( $text, $domain = '' ) { return $text; } // translation shim for the pure audit_rows() helper
class WP_Error {
    private $code;
    public function __construct( $code = '', $message = '' ) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }

require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-central-tenant.php';
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-connector.php';

define( 'SECRET', bin2hex( random_bytes( 32 ) ) ); // generated at run time, never a literal
const SITE   = 'site-a';

$GLOBALS['tz_fail'] = 0;
$GLOBALS['tz_pass'] = 0;
function check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['tz_pass']++; } else { $GLOBALS['tz_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

/** Builds a fake service reply. Overrides let a test tamper with any part. */
function fake_reply( array $req, array $o = array() ) {
    $ts     = isset( $o['ts'] ) ? $o['ts'] : (string) time();
    $nonce  = isset( $o['nonce'] ) ? $o['nonce'] : $req['headers']['X-TZFD-Nonce'];
    $json   = isset( $o['json'] ) ? $o['json'] : array(
        'contract' => 'tzsem-ai/1', 'site' => isset( $o['site'] ) ? $o['site'] : SITE,
        'status'   => 'ok', 'data' => array( 'answer' => 'Open 8 to 5' ),
        'usage'    => array( 'tokens_in' => 10, 'tokens_out' => 20, 'cache_hit' => false ),
    );
    $body   = isset( $o['body'] ) ? $o['body'] : json_encode( $json );
    $secret = isset( $o['secret'] ) ? $o['secret'] : SECRET;
    $sig    = isset( $o['sig'] ) ? $o['sig'] : TZSEM_AI_Connector::sign( $secret, $ts, $nonce, $body );
    return array(
        'status_code' => isset( $o['code'] ) ? $o['code'] : 200,
        'headers'     => array( 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce, 'X-TZFD-Signature' => $sig ),
        'body'        => $body,
    );
}

add_filter( 'tzsem_ai_connector_transport', function ( $value, $req ) {
    $GLOBALS['tz_calls'][] = $req;
    $reply = $GLOBALS['tz_reply'];
    if ( null === $reply ) { return array( 'error' => 'offline' ); }
    return is_callable( $reply ) ? $reply( $req ) : $reply;
}, 10, 2 );

function reset_state() {
    $GLOBALS['tz_opts']  = array();
    $GLOBALS['tz_calls'] = array();
    $GLOBALS['tz_reply'] = null;
    $GLOBALS['tz_filters']['tzsem_ai_connector_budget_limits'] = array();
}
/** Signed pairing assertion (issue #376) for this site and company; the hosted call needs it. */
function pair_site( $company = '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f', $site = SITE ) {
    $now   = time();
    $nonce = bin2hex( random_bytes( 16 ) );
    $body  = json_encode( array(
        'contract' => 'central-pairing/1', 'site' => $site, 'company_uuid' => $company,
        'operations' => array( 'hosted.request' ), 'nonce' => $nonce,
        'issued_at' => $now, 'expires_at' => $now + 600,
        'feature_endpoint' => 'https://titanzero.pro/api/tzfd/ai',
    ) );
    $headers = array(
        'X-TZFD-Timestamp' => (string) $now,
        'X-TZFD-Nonce'     => $nonce,
        'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( SECRET, (string) $now, $nonce, $body ),
    );
    return TZSEM_Central_Tenant::connect( $body, $headers, $site, SECRET, $now );
}
function connect_all( $paid = true ) {
    pair_site();
    TZSEM_AI_Connector::configure( 'https://ai.example.test/v1/request', SITE, SECRET );
    TZSEM_AI_Connector::grant_consent( array( 'faq.read', 'reports.read', 'customer.read', 'booking.read', 'booking.write' ) );
    TZSEM_AI_Connector::set_entitlements( array( 'free_ai', 'assistant', 'agent_team' ) );
    if ( $paid ) { native_embedding_grant(); }
}
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-business.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-scoped-store.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-central-entitlements.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-hosted-ai-connector.php';
function absint( $value ) { return abs( (int) $value ); }
/** Synthetic verified cache; signed response ingestion is tested in the entitlement harness. */
function native_embedding_grant( $site = SITE, $company = 1, $state = 'active', $expires = null, $consent = true, array $tiers = array( 'assistant' ) ) {
    update_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, $site );
    update_option( TZSEM_AI_Services::OPTION, array( 'schema_version' => 1, 'company_id' => $company, 'state' => $state, 'entitlements' => $tiers,
        'expires_at' => $expires ?? time() + 3600, 'source' => 'central', 'contract' => TZSEM_Central_Entitlements::CONTRACT ) );
    TZSEM_Scoped_Store::update( 'tz_sem_faq_embedding_consent', $consent, 1 );
}
function calls() { return count( $GLOBALS['tz_calls'] ); }
function with_limits( array $limits ) {
    $GLOBALS['tz_filters']['tzsem_ai_connector_budget_limits'] = array(
        function ( $l ) use ( $limits ) { return $limits + $l; },
    );
}
$C = 'TZSEM_AI_Connector';

// 1. Defaults are off: no consent, no transport.
reset_state();
$r = $C::request( 'faq.answer', array( 'q' => 'hours' ) );
check( 'consent is off by default and blocks the call', 'consent_required' === $r['status'] && true === $r['use_local'] && 0 === calls() );

// 2. Consent without a configured endpoint fails safe.
reset_state();
$C::grant_consent( array( 'faq.read' ) );
$C::set_entitlements( array( 'free_ai' ) );
$r = $C::request( 'faq.answer' );
check( 'unset endpoint returns not_configured without transport', 'not_configured' === $r['status'] && 0 === calls() );

// 3. Configure validation.
reset_state();
check( 'http endpoint rejected', false === $C::configure( 'http://ai.example.test/x', SITE, SECRET ) );
check( 'short secret rejected', false === $C::configure( 'https://ai.example.test/x', SITE, 'short' ) );
check( 'bad site id rejected', false === $C::configure( 'https://ai.example.test/x', "a b\n", SECRET ) );
check( 'valid configuration accepted', true === $C::configure( 'https://ai.example.test/x', SITE, SECRET ) );

// 4. Tier and scope gates.
reset_state();
connect_all( false );
$C::set_entitlements( array( 'free_ai' ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
// The plan comes from Central (TZSEM_Central_Entitlements) as the cached entitlement payload.
$plan = function ( array $ents, $expires = null ) {
    update_option( TZSEM_AI_Services::OPTION, array( 'schema_version' => 1, 'company_id' => 1, 'state' => 'active',
        'entitlements' => $ents, 'expires_at' => null === $expires ? time() + 3600 : $expires, 'source' => 'central' ) );
};
$r = $C::request( 'assistant.turn' );
check( 'plan gate: assistant turn with no plan from Central is plan_required, uses local and sends nothing', 'plan_required' === $r['status'] && 0 === calls() && true === $r['use_local'] );
$plan( array() ); // Central said free
$r = $C::request( 'assistant.turn' );
check( 'plan gate: assistant turn on the free plan is plan_required', 'plan_required' === $r['status'] && 0 === calls() );
// A paired site's legacy capabilities cannot reach hosted services on Free.
$legacy_hosted = array( 'faq.answer', 'faq.embed_query', 'faq.suggest_batch', 'insight.monthly' );
$before_usage = $C::usage();
foreach ( $legacy_hosted as $feature ) {
    $blocked = $C::request( $feature, array( 'question' => 'Business hours' ) );
    check( 'paired-Free ' . $feature . ' denies before transport or reservation',
        'plan_required' === $blocked['status'] && true === $blocked['use_local'] && 0 === calls() && $before_usage === $C::usage() );
}
foreach ( array(
    array( 'other-site' ),
    array( SITE, 2 ),
    array( SITE, 1, 'revoked' ),
    array( SITE, 1, 'active', time() - 1 ),
) as $fixture ) {
    native_embedding_grant( ...$fixture );
    foreach ( $legacy_hosted as $feature ) {
        $blocked = $C::request( $feature );
        check( 'invalid paid grant denies ' . $feature . ' before reserve and send',
            'plan_required' === $blocked['status'] && 0 === calls() && $before_usage === $C::usage() );
    }
}
native_embedding_grant();
foreach ( $legacy_hosted as $feature ) {
    $before = calls();
    check( 'current paid signed-site fixture preserves ' . $feature . ' dispatch',
        'ok' === $C::request( $feature, array( 'question' => 'Business hours' ) )['status'] && $before + 1 === calls() );
}
$GLOBALS['tz_calls'] = array();
$plan( array( 'assistant' ) );
$r = $C::request( 'assistant.turn' );
check( 'plan gate: assistant turn on the AI Assistant plan reaches transport', 'ok' === $r['status'] && 1 === calls() && false === $r['use_local'] );
$GLOBALS['tz_calls'] = array();
$r = $C::request( 'agent.run' );
check( 'plan gate: agent run on the AI Assistant plan is plan_required', 'plan_required' === $r['status'] && 0 === calls() );
$plan( array( 'agent_team' ) );
$r = $C::request( 'agent.run' );
check( 'plan gate: agent run on the AI Agent Team plan reaches transport', 1 === calls() && 'plan_required' !== $r['status'] );
$GLOBALS['tz_calls'] = array();
$r = $C::request( 'assistant.turn' );
check( 'plan gate: the AI Agent Team plan includes the assistant', 'ok' === $r['status'] && 1 === calls() );
$GLOBALS['tz_calls'] = array();
$plan( array( 'agent_team' ), time() - 1 );
$r = $C::request( 'agent.run' );
check( 'plan gate: an expired plan cache falls back to free (Central unreachable for too long)', 'plan_required' === $r['status'] && 0 === calls() );
$GLOBALS['tz_calls'] = array();
$GLOBALS['tz_reply'] = null;
$C::set_entitlements( array( 'free_ai', 'agent_team' ) );
$C::grant_consent( array( 'faq.read' ) );
$r = $C::request( 'agent.run' );
check( 'scope not granted by admin is refused', 'scope_not_granted' === $r['status'] && in_array( 'booking.write', $r['missing_scopes'], true ) && 0 === calls() );
$C::grant_consent( array( 'faq.read', 'bogus.scope' ) );
check( 'unknown scopes are dropped on grant', array( 'faq.read' ) === $C::status()['scopes'] );

// 5. Unknown feature and invalid payload.
reset_state();
connect_all();
check( 'unknown feature is not allowed', 'feature_not_allowed' === $C::request( 'shell.exec' )['status'] && 0 === calls() );
$r = $C::request( 'faq.answer', array( 'q' => str_repeat( 'x', 20000 ) ) );
check( 'oversized payload is invalid and uncharged', 'invalid_request' === $r['status'] && 0 === calls() && empty( $C::usage()['budget'] ) );
$r = $C::request( 'faq.answer', array( 'q' => 'ok', 'context' => array( 'note' => str_repeat( 'y', 2001 ) ) ) );
check( 'text over 2000 characters is refused even under the byte cap, uncharged', 'invalid_request' === $r['status'] && 0 === calls() && empty( $C::usage()['budget'] ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$r = $C::request( 'faq.answer', array( 'q' => 'ok', 'context' => array( 'note' => str_repeat( 'y', 2000 ) ) ) );
check( 'text of exactly 2000 characters is accepted', 'ok' === $r['status'] && 1 === calls(), $r['status'] . ' calls=' . calls() );

// 6. Happy path: signed request, verified response, no secret in the wire body or result.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$r = $C::request( 'faq.answer', array( 'q' => 'hours' ) );
check( 'happy path returns ok with data', true === $r['ok'] && 'ok' === $r['status'] && 'Open 8 to 5' === $r['data']['answer'] && false === $r['use_local'] );
$req = $GLOBALS['tz_calls'][0];
$h   = $req['headers'];
check( 'request carries contract, site and a 32-hex nonce', 'tzsem-ai/1' === $h['X-TZFD-Contract'] && SITE === $h['X-TZFD-Site'] && 1 === preg_match( '/^[0-9a-f]{32}$/', $h['X-TZFD-Nonce'] ) );
check( 'request signature verifies over timestamp.nonce.body', hash_equals( $C::sign( SECRET, $h['X-TZFD-Timestamp'], $h['X-TZFD-Nonce'], $req['body'] ), $h['X-TZFD-Signature'] ) );
check( 'secret never appears in the wire request', false === strpos( json_encode( $req ), SECRET ) );
check( 'secret never appears in result, status or usage', false === strpos( json_encode( array( $r, $C::status(), $C::usage() ) ), SECRET ) );
check( 'request uses https endpoint only', 0 === strpos( $req['url'], 'https://' ) );

// 7. Budget: reserve before the call, refuse with allowance_exhausted, concurrent nested call sees the reservation.
reset_state();
connect_all();
with_limits( array( 'model_fallback' => 2 ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$C::request( 'faq.answer' );
$C::request( 'faq.answer' );
$before = calls();
$r = $C::request( 'faq.answer' );
check( 'third call over a limit of 2 is allowance_exhausted', 'allowance_exhausted' === $r['status'] && true === $r['use_local'] && 2 === $before && 2 === calls() );

reset_state();
connect_all();
with_limits( array( 'model_fallback' => 1 ) );
$nested = null;
$GLOBALS['tz_reply'] = function ( $req ) use ( $C, &$nested ) {
    if ( null === $nested ) { $nested = $C::request( 'faq.answer' ); }
    return fake_reply( $req );
};
$outer = $C::request( 'faq.answer' );
check( 'reservation happens before the provider call (nested call is refused)', 'allowance_exhausted' === $nested['status'] && 'ok' === $outer['status'] && 1 === calls() );

// 8. Offline service: local fallback and the reservation is returned.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = null; // fake transport reports offline
$r = $C::request( 'faq.answer' );
check( 'offline service returns offline with use_local', 'offline' === $r['status'] && true === $r['use_local'] );
check( 'offline call gives its budget unit back', 0 === ( $C::usage()['budget']['model_fallback'] ?? 0 ) );

// 8b. budget_left reads the same ledger request() reserves from, and never changes it (#542).
reset_state();
connect_all();
with_limits( array( 'embedding' => 2 ) );
foreach ( array(
    'paired Free' => array( SITE, 1, 'active', null, true, array() ),
    'wrong signed site' => array( 'site-b' ),
    'missing signed site' => array( '' ),
    'wrong company' => array( SITE, 2 ),
    'expired grant' => array( SITE, 1, 'active', time() - 1 ),
    'revoked grant' => array( SITE, 1, 'revoked' ),
    'no scoped consent' => array( SITE, 1, 'active', null, false ),
) as $label => $fixture ) {
    native_embedding_grant( ...$fixture );
    $blocked = $C::request( 'faq.embed_query', array( 'text' => 'gutters' ) );
    check( $label . ': no embedding transport or budget reservation',
        ( 'no scoped consent' === $label ? 'consent_required' : 'plan_required' ) === $blocked['status'] &&
        0 === calls() && 2 === $C::budget_left( 'embedding' ) );
}
native_embedding_grant();
$C::revoke_consent();
$blocked = $C::request( 'faq.embed_query', array( 'text' => 'gutters' ) );
check( 'connector consent withdrawn: no embedding transport or reservation', 'consent_required' === $blocked['status'] && 0 === calls() && 2 === $C::budget_left( 'embedding' ) );
$C::grant_consent( array( 'faq.read' ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
check( 'budget_left starts at the limit', 2 === $C::budget_left( 'embedding' ) );
$C::request( 'faq.embed_query', array( 'text' => 'gutters' ) );
check( 'budget_left drops by one after a completed call', 1 === $C::budget_left( 'embedding' ) );
$snapshot = $C::usage();
$C::budget_left( 'embedding' );
check( 'budget_left does not reserve or write', $snapshot === $C::usage() );
$GLOBALS['tz_reply'] = null;
$C::request( 'faq.embed_query', array( 'text' => 'gutters' ) );
check( 'an offline call leaves budget_left unchanged', 1 === $C::budget_left( 'embedding' ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$C::request( 'faq.embed_query', array( 'text' => 'gutters' ) );
check( 'budget_left reaches zero at the limit', 0 === $C::budget_left( 'embedding' ) );
check( 'request agrees with budget_left at zero', 'allowance_exhausted' === $C::request( 'faq.embed_query', array( 'text' => 'gutters' ) )['status'] );
check( 'unknown budget has no units', 0 === $C::budget_left( 'no_such_budget' ) );

// 9. Default transport is not reachable in this harness (no wp_remote_post): offline, never a network call.
reset_state();
connect_all();
$saved_transport = $GLOBALS['tz_filters']['tzsem_ai_connector_transport'];
$GLOBALS['tz_filters']['tzsem_ai_connector_transport'] = array();
$r = $C::request( 'faq.answer' );
check( 'without a transport filter the connector degrades to offline', 'offline' === $r['status'] && 0 === calls() );
$GLOBALS['tz_filters']['tzsem_ai_connector_transport'] = $saved_transport;

// 10. Tamper and replay checks on the response.
$cases = array(
    'bad signature'          => array( 'sig' => 'sha256=' . str_repeat( '0', 64 ) ),
    'signed with other key'  => array( 'secret' => str_repeat( 'z', 48 ) ),
    'nonce not echoed'       => array( 'nonce' => str_repeat( 'a', 32 ) ),
    'stale timestamp'        => array( 'ts' => (string) ( time() - 1000 ) ),
    'wrong tenant (signed)'  => array( 'site' => 'site-b' ),
    'non-json body'          => array( 'body' => 'not json' ),
    'oversized response'     => array( 'body' => json_encode( array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'ok', 'data' => array( 'x' => str_repeat( 'a', 70000 ) ) ) ) ),
);
foreach ( $cases as $label => $o ) {
    reset_state();
    connect_all();
    $GLOBALS['tz_reply'] = function ( $req ) use ( $o ) { return fake_reply( $req, $o ); };
    $r = $C::request( 'faq.answer' );
    check( "response rejected: $label", 'invalid_response' === $r['status'] && true === $r['use_local'], $r['status'] );
}
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { $r = fake_reply( $req ); $r['headers'] = array_map( 'strval', $r['headers'] ); unset( $r['headers']['X-TZFD-Signature'] ); return $r; };
check( 'missing signature header is rejected', 'invalid_response' === $C::request( 'faq.answer' )['status'] );

// 10b. Replay: a validly signed reply captured for one request must not satisfy the next request.
reset_state();
connect_all();
$captured = null;
$GLOBALS['tz_reply'] = function ( $req ) use ( &$captured ) { $captured = fake_reply( $req ); return $captured; };
$first_reply = $C::request( 'faq.answer' );
$GLOBALS['tz_reply'] = function ( $req ) use ( &$captured ) { return $captured; };
$replayed    = $C::request( 'faq.answer' );
check( 'the first signed reply verifies', 'ok' === $first_reply['status'] );
check( 'a captured valid reply replayed on a new request is refused', 'invalid_response' === $replayed['status'] && true === $replayed['use_local'], $replayed['status'] );

// 11. Service status codes and signed service statuses.
$statuses = array(
    'http 500 is service_error'          => array( 'code' => 500 ),
    'signed service_error'              => array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'service_error' ) ),
    'signed allowance_exhausted'        => array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'allowance_exhausted' ) ),
    'signed contract_unsupported'       => array( 'json' => array( 'contract' => 'tzsem-ai/9', 'site' => SITE, 'status' => 'contract_unsupported' ) ),
);
$expect = array( 'http 500 is service_error' => 'service_error', 'signed service_error' => 'service_error', 'signed allowance_exhausted' => 'allowance_exhausted', 'signed contract_unsupported' => 'contract_unsupported' );
foreach ( $statuses as $label => $o ) {
    reset_state();
    connect_all();
    $GLOBALS['tz_reply'] = function ( $req ) use ( $o ) { return fake_reply( $req, $o ); };
    $r = $C::request( 'faq.answer' );
    check( "status mapping: $label", $expect[ $label ] === $r['status'] && true === $r['use_local'], $r['status'] );
}

// 12. Revocation takes effect at once; disconnect clears the secret.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
check( 'call succeeds before revocation', 'ok' === $C::request( 'faq.answer' )['status'] );
$C::revoke_consent();
$before = calls();
check( 'revocation blocks the next call with no transport', 'consent_required' === $C::request( 'faq.answer' )['status'] && $before === calls() );
connect_all();
$C::disconnect();
check( 'disconnect removes the secret', false === $C::status()['secret_set'] && false === $C::status()['connected'] );

// 13. Usage counters and cache hits are recorded; allowance resets by month.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) {
    return fake_reply( $req, array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'ok', 'data' => array(), 'usage' => array( 'tokens_in' => 5, 'tokens_out' => 7, 'cache_hit' => true ) ) ) );
};
$C::request( 'faq.answer' );
$f = $C::usage()['features']['faq.answer'];
check( 'usage records calls, ok, tokens and cache hits', 1 === $f['calls'] && 1 === $f['ok'] && 5 === $f['tokens_in'] && 7 === $f['tokens_out'] && 1 === $f['cache_hits'] );
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$prev = gmdate( 'Y-m', strtotime( gmdate( 'Y-m-01' ) . ' -1 month' ) );
$GLOBALS['tz_opts'][ TZSEM_AI_Connector::USAGE_PREFIX . $prev ] = array( 'budget' => array( 'model_fallback' => 200 ) );
check( 'last month\'s exhausted allowance does not block this month', 'ok' === $C::request( 'faq.answer' )['status'] );

// 14. Stale lock is taken over; a live lock makes the request wait (busy) without a call.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$GLOBALS['tz_opts'][ TZSEM_AI_Connector::LOCK_OPTION ] = time();
$r = $C::request( 'faq.answer' );
check( 'live budget lock returns busy without a call', 'busy' === $r['status'] && 0 === calls() );
$GLOBALS['tz_opts'][ TZSEM_AI_Connector::LOCK_OPTION ] = time() - 60;
check( 'stale budget lock is cleared and the call proceeds', 'ok' === $C::request( 'faq.answer' )['status'] );
check( 'lock is released after use', ! array_key_exists( TZSEM_AI_Connector::LOCK_OPTION, $GLOBALS['tz_opts'] ) );

// 15. Entitlements and budgets are per feature. Defaults are the standing per-site monthly contract figures.
$GLOBALS['tz_filters']['tzsem_ai_connector_budget_limits'] = array();
$defaults = $C::budget_limits();
check( 'budget table matches contract figures', array( 'model_fallback' => 200, 'embedding' => 800, 'faq_batch' => 16, 'insight' => 4 ) === $defaults );
check( 'default model_fallback budget is 200 per site per month', 200 === $defaults['model_fallback'] );
check( 'default embedding budget is 800 per site per month', 800 === $defaults['embedding'] );
check( 'default faq_batch budget is 16 per site per month', 16 === $defaults['faq_batch'] );
check( 'default insight budget is 4 per site per month', 4 === $defaults['insight'] );
check( 'budget table has no pilot values left', ! in_array( $defaults['model_fallback'], array( 50 ), true ) && ! in_array( $defaults['faq_batch'], array( 4 ), true ) && ! in_array( $defaults['insight'], array( 1 ), true ) );

// 15b. Issue #331: live set is 'contract'; the pilot set is named and selectable only by the profile filter.
$profiles = $C::budget_profiles();
check( 'profiles hold contract and pilot sets', array( 'contract', 'pilot' ) === array_keys( $profiles ) );
check( 'pilot profile holds provisional #284 figures', array( 'model_fallback' => 50, 'embedding' => 200, 'faq_batch' => 4, 'insight' => 1 ) === $profiles['pilot'] );
$GLOBALS['tz_filters']['tzsem_ai_connector_budget_profile'] = array();
check( 'live budget profile defaults to contract', $profiles['contract'] === $C::budget_limits() );
$GLOBALS['tz_filters']['tzsem_ai_connector_budget_profile'] = array( function () { return 'pilot'; } );
check( 'profile filter can select the pilot set', $profiles['pilot'] === $C::budget_limits() );
$GLOBALS['tz_filters']['tzsem_ai_connector_budget_profile'] = array( function () { return 'unknown'; } );
check( 'unknown profile name falls back to contract', $profiles['contract'] === $C::budget_limits() );
$GLOBALS['tz_filters']['tzsem_ai_connector_budget_profile'] = array();

// 16. Disclosure: provider, data classes, quota, and the event-log retention the owner approved (30 days, #348, #533).
reset_state();
$d = $C::disclosure();
check( 'disclosure names provider, data classes and quota', isset( $d['provider'] ) && in_array( 'customer.read', $d['data_classes'], true ) && 200 === $d['quota']['model_fallback'] );
check( 'disclosure states the approved 30-day event-log retention', array( 'event_log_days' => 30, 'default_days' => 30 ) === $d['retention'] && ! in_array( 'retention', $d['owner_decisions'], true ) );
$C::set_retention_days( 7 );
check( 'disclosure follows the retention the administrator set', 7 === $C::disclosure()['retention']['event_log_days'] );
reset_state();
check( 'disclosure never includes the secret', false === strpos( json_encode( $d ), SECRET ) );

// 16b. AI is on by default; a setup notice names the data and the terms link (placeholder, owner review).
reset_state();
check( 'AI is enabled by default', true === TZSEM_AI_Connector::status()['enabled'] );
$n = TZSEM_AI_Connector::setup_notice();
check( 'setup notice is approved by the owner (no review flag) and names the data classes', false === $n['owner_review'] && false !== strpos( $n['text'], 'customer.read' ) );
check( 'setup notice records the owner approval of issue #348', 'owner_approved_issue_348' === $n['wording_status'] && false === strpos( $n['text'], 'OWNER REVIEW' ) );
check( 'setup notice carries a consent confirmation that names the withdrawal right', false !== strpos( $n['confirmation'], 'agree' ) && false !== strpos( $n['confirmation'], 'withdraw' ) );
$GLOBALS['tz_filters']['tzsem_ai_consent_confirmation'] = array( function () { return 'Filtered test confirmation.'; } );
check( 'consent confirmation comes from the tzsem_ai_consent_confirmation filter', 'Filtered test confirmation.' === TZSEM_AI_Connector::setup_notice()['confirmation'] );
unset( $GLOBALS['tz_filters']['tzsem_ai_consent_confirmation'] );
check( 'setup notice never includes the secret', false === strpos( json_encode( $n ), SECRET ) );
check( 'default terms link is the owner-approved terms page (not draft)', 'https://titanzero.io/scheduling-enquiries-terms/' === $n['terms_url'] && 'owner_approved_issue_348' === $n['terms_status'] );
$GLOBALS['tz_filters']['tzsem_ai_terms_url'] = array( function () { return 'https://owner.example.test/terms'; } );
check( 'terms link comes from the tzsem_ai_terms_url filter', 'https://owner.example.test/terms' === TZSEM_AI_Connector::setup_notice()['terms_url'] );
unset( $GLOBALS['tz_filters']['tzsem_ai_terms_url'] );
TZSEM_AI_Connector::set_enabled( false );
check( 'turning AI off makes requests return ai_disabled without transport', 'ai_disabled' === $C::request( 'faq.answer' )['status'] && 0 === count( $GLOBALS['tz_calls'] ) );
TZSEM_AI_Connector::set_enabled( true );

// 17. Cost report: counters are summed, cache ratio is hits over successes, money only with a full price table.
reset_state();
$GLOBALS['tz_opts'][ TZSEM_AI_Connector::USAGE_PREFIX . gmdate( 'Y-m' ) ] = array(
    'budget'   => array( 'model_fallback' => 3 ),
    'features' => array(
        'faq.answer'      => array( 'calls' => 4, 'ok' => 3, 'fallback_local' => 1, 'tokens_in' => 1000, 'tokens_out' => 500, 'embedding_tokens' => 0, 'cache_hits' => 1, 'latency_ms' => 90 ),
        'faq.embed_query' => array( 'calls' => 2, 'ok' => 2, 'fallback_local' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'embedding_tokens' => 2000, 'cache_hits' => 0, 'latency_ms' => 40 ),
    ),
);
$cr = $C::cost_report();
check( 'cost report sums calls, tokens and embedding tokens', 6 === $cr['totals']['calls'] && 5 === $cr['totals']['ok'] && 1000 === $cr['totals']['tokens_in'] && 2000 === $cr['totals']['embedding_tokens'] );
check( 'cache hit ratio is hits over successful calls', 0.2 === $cr['cache_hit_ratio'] );
check( 'no money figure without a price table', false === $cr['cost_known'] && null === $cr['cost'] );
check( 'incomplete price table produces no cost', false === $C::cost_report( array( 'input' => 0.5, 'output' => 1.5 ) )['cost_known'] );
check( 'negative price is rejected, not used', false === $C::cost_report( array( 'input' => -1, 'output' => 1, 'embedding' => 1 ) )['cost_known'] );
$priced = $C::cost_report( array( 'input' => 0.5, 'output' => 1.5, 'embedding' => 0.1 ) );
check( 'cost equals priced tokens per 1,000 (1000*0.5+500*1.5+2000*0.1)/1000 = 1.45', true === $priced['cost_known'] && 1.45 === $priced['cost'] );
reset_state();
$empty = $C::cost_report( array( 'input' => 1, 'output' => 1, 'embedding' => 1 ) );
check( 'empty month reports zero calls and a zero cache ratio', 0 === $empty['totals']['calls'] && 0.0 === $empty['cache_hit_ratio'] && 0.0 === $empty['cost'] );

// 18. Tenant ceiling: counts at the contract budget ceilings, no money assumed.
$t = $C::tenant_ceiling( 100 );
check( 'tenant ceiling scales each budget by tenant count', 20000 === $t['max_units_by_budget']['model_fallback'] && 80000 === $t['max_units_by_budget']['embedding'] && 1600 === $t['max_units_by_budget']['faq_batch'] && 400 === $t['max_units_by_budget']['insight'] && 102000 === $t['max_units_total'] );
check( 'negative tenant count is clamped to zero', 0 === $C::tenant_ceiling( -5 )['max_units_total'] );
// 19. Consent is bound to the disclosure version; an old consent does not count.
reset_state();
connect_all();
check( 'structured disclosure is present in status', isset( $C::status()['disclosure']['provider'] ) && 'tzsem-ai-consent-1' === $C::status()['consent_version'] );
$GLOBALS['tz_opts'][ TZSEM_AI_Connector::OPTION ]['consent_version'] = 'tzsem-ai-consent-0';
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$before = calls();
check( 'consent under an older disclosure version is refused without transport', 'consent_required' === $C::request( 'faq.answer' )['status'] && $before === calls() );
check( 'status reports consent false for an older disclosure version', false === $C::status()['consent'] );
$C::grant_consent( array( 'faq.read' ) );
check( 'granting again under the current version restores the call', 'ok' === $C::request( 'faq.answer' )['status'] );

// 20. Event log: redacted, bounded, cleared on demand, never holds the secret or payload.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$C::request( 'faq.answer', array( 'question' => 'PRIVATE-QUESTION-TEXT' ) );
$C::request( 'shell.exec' );
$events = $C::events();
check( 'each request writes one event', 2 === count( $events ) && 'faq.answer' === $events[0]['feature'] && 'ok' === $events[0]['status'] );
check( 'unknown feature is logged as unknown, not as the caller string', 'unknown' === $events[1]['feature'] && 'feature_not_allowed' === $events[1]['status'] );
check( 'event entries hold only at, feature, status, latency_ms', array( 'at', 'feature', 'status', 'latency_ms' ) === array_keys( $events[0] ) );
$blob = json_encode( array( $events, $C::status() ) );
check( 'payload and secret never appear in the event log or status', false === strpos( $blob, 'PRIVATE-QUESTION-TEXT' ) && false === strpos( $blob, SECRET ) );
for ( $i = 0; $i < 60; $i++ ) { $C::request( 'faq.answer' ); }
check( 'event log is bounded to EVENT_LIMIT', TZSEM_AI_Connector::EVENT_LIMIT === count( $C::events() ) );
check( 'clear_events empties the log', true === $C::clear_events() && array() === $C::events() );

// 21. Retention: only integers 1..365 accepted; events older than the window are pruned on write.
check( 'retention default is 30 days', 30 === $C::retention_days() );
check( 'retention 0 is refused', false === $C::set_retention_days( 0 ) );
check( 'retention 366 is refused', false === $C::set_retention_days( 366 ) );
check( 'retention string "7" is refused (must be an integer)', false === $C::set_retention_days( '7' ) );
check( 'retention 7 is accepted', true === $C::set_retention_days( 7 ) && 7 === $C::retention_days() );
$GLOBALS['tz_opts'][ TZSEM_AI_Connector::EVENT_OPTION ] = array(
    array( 'at' => time() - 8 * 86400, 'feature' => 'faq.answer', 'status' => 'ok', 'latency_ms' => 1 ),
    array( 'at' => time() - 86400, 'feature' => 'faq.answer', 'status' => 'ok', 'latency_ms' => 1 ),
);
$C::request( 'faq.answer' );
$ages = array_map( function ( $e ) { return time() - $e['at']; }, $C::events() );
check( 'event older than retention is pruned on the next write', 2 === count( $C::events() ) && max( $ages ) < 7 * 86400 + 5 );

// 22. Budget race (single-process interleaving): ten requests made inside an outer provider call never push
// model_fallback past its limit of 3. Each interleaved request reserves before it calls the provider.
reset_state();
connect_all();
with_limits( array( 'model_fallback' => 3 ) );
$interleaved = array();
$depth       = 0;
$GLOBALS['tz_reply'] = function ( $req ) use ( $C, &$interleaved, &$depth ) {
    if ( 0 === $depth ) {
        $depth++;
        for ( $i = 0; $i < 10; $i++ ) { $interleaved[] = $C::request( 'faq.answer' )['status']; }
        $depth--;
    }
    return fake_reply( $req );
};
$outer  = $C::request( 'faq.answer' );
$counts = array_count_values( $interleaved );
check( 'interleaved requests stop at the model_fallback limit of 3', 3 === calls() && 'ok' === $outer['status'] && 2 === ( $counts['ok'] ?? 0 ) && 8 === ( $counts['allowance_exhausted'] ?? 0 ) );
check( 'race leaves exactly 3 units recorded', 3 === ( $C::usage()['budget']['model_fallback'] ?? -1 ) );

// 20. Hosted fallback hook (#353): the answer box's tzsem_ai_generative_fallback is wired to the connector,
// so every hosted answer is charged to the model_fallback monthly budget.
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-answer-box.php';
$H = 'TZSEM_AI_Answer_Box';
reset_state();
check( 'hook passes through text an earlier provider supplied, with no call', 'earlier' === $H::hosted_fallback( 'earlier', 'q', 'en' ) && 0 === calls() );
reset_state();
check( 'hook returns null when the connector is not configured or paired', null === $H::hosted_fallback( null, 'hours', 'en' ) && 0 === calls() );
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) {
    return fake_reply( $req, array( 'json' => array(
        'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'ok',
        'data' => array( 'answer' => 'We are open weekdays.' ),
        'usage' => array( 'tokens_in' => 5, 'tokens_out' => 7, 'cache_hit' => false ),
    ) ) );
};
$ans = $H::hosted_fallback( null, 'hours', 'en' );
check( 'hook returns the hosted answer and charges model_fallback once', 'We are open weekdays.' === $ans && 1 === calls() && 1 === ( $C::usage()['budget']['model_fallback'] ?? -1 ) );
with_limits( array( 'model_fallback' => 1 ) );
$second = $H::hosted_fallback( null, 'hours again', 'en' );
check( 'hook returns null once the monthly model_fallback budget is used, with no transport call', null === $second && 1 === calls() );
// 14. Connect, consent, revoke and disconnect leave an audit trail with no secret (issue #372).
reset_state();
$C::configure( 'https://ai.example.test/v1/request', SITE, SECRET );
$C::grant_consent( array( 'faq.read', 'booking.write', 'bogus.scope' ) );
$C::revoke_consent();
$C::disconnect();
$trail   = $C::audit_log();
$actions = array_column( $trail, 'action' );
check( 'audit trail records connect, consent, revoke and disconnect in order', array( 'connect', 'consent_granted', 'consent_revoked', 'disconnect' ) === $actions, implode( ',', $actions ) );
check( 'connect entry holds no endpoint, host or site id', array( 'at', 'action' ) === array_keys( $trail[0] ) && false === strpos( json_encode( $trail ), 'ai.example.test' ) && false === strpos( json_encode( $trail ), SITE ) );
check( 'consent entry keeps only known granted scopes', array( 'faq.read', 'booking.write' ) === $trail[1]['scopes'] );
check( 'audit trail never holds the secret', false === strpos( json_encode( $trail ), SECRET ) );
check( 'disconnect keeps the audit trail', 4 === count( $C::audit_log() ) );
check( 'audit trail is bounded', TZSEM_AI_Connector::AUDIT_LIMIT === 100 );
reset_state();
for ( $i = 0; $i < TZSEM_AI_Connector::AUDIT_LIMIT + 5; $i++ ) { $C::revoke_consent(); }
check( 'audit trail is pruned to the limit', TZSEM_AI_Connector::AUDIT_LIMIT === count( $C::audit_log() ) );
reset_state();
check( 'rejected connection writes no audit entry', false === $C::configure( 'http://ai.example.test/x', SITE, SECRET ) && array() === $C::audit_log() );

// 15. No credential or customer-context leak on revoke, outage, failed pairing, service error or downgrade (issue #423).
// The marker stands for customer text that must never reach a result, status, event, usage or audit surface.
const LEAK_MARK = 'PRIVATE-CUSTOMER-CONTEXT-423';
$leak_surfaces  = static function ( $r ) use ( $C ) {
    return json_encode( array( $r, $C::status(), $C::usage(), $C::events(), $C::audit_log() ) );
};
$leak_clean     = static function ( $blob ) {
    return false === strpos( $blob, LEAK_MARK ) && false === strpos( $blob, SECRET ) && false === strpos( $blob, 'ai.example.test' );
};
$leak_seen      = array();

// 15a. Revoke: refused before transport, nothing leaks.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$C::revoke_consent();
$before = calls();
$r      = $C::request( 'faq.answer', array( 'q' => LEAK_MARK ) );
$blob   = $leak_surfaces( $r );
$leak_seen[] = $blob;
check( 'revoke: request refused with no transport call', 'consent_required' === $r['status'] && $before === calls() );
check( 'revoke: customer text, secret and endpoint absent from every surface', $leak_clean( $blob ) );

// 15b. Outage: transport reports offline; the result is local fallback with no data.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = null;
$r    = $C::request( 'faq.answer', array( 'q' => LEAK_MARK ) );
$blob = $leak_surfaces( $r );
$leak_seen[] = $blob;
check( 'outage: offline, local fallback, empty data', 'offline' === $r['status'] && true === $r['use_local'] && array() === $r['data'] );
check( 'outage: customer text, secret and endpoint absent from every surface', $leak_clean( $blob ) );

// 15c. Outage by exception: an exception carrying customer text is treated as offline and not stored.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { throw new RuntimeException( 'network down ' . LEAK_MARK ); };
$r    = $C::request( 'faq.answer', array( 'q' => LEAK_MARK ) );
$blob = $leak_surfaces( $r );
$leak_seen[] = $blob;
check( 'transport exception: treated as offline, no crash', 'offline' === $r['status'] && true === $r['use_local'] );
check( 'transport exception: exception text and customer text absent from every surface', $leak_clean( $blob ) );

// 15d. Service error: a 500 that echoes the customer text is not surfaced.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) {
    return fake_reply( $req, array( 'code' => 500, 'body' => json_encode( array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'echo' => LEAK_MARK ) ) ) );
};
$r    = $C::request( 'faq.answer', array( 'q' => LEAK_MARK ) );
$blob = $leak_surfaces( $r );
$leak_seen[] = $blob;
check( 'service error: status service_error with empty data', 'service_error' === $r['status'] && array() === $r['data'] );
check( 'service error: echoed customer text absent from every surface', $leak_clean( $blob ) );

// 15e. Invalid response: a correctly signed body without a status field is refused; its echo is not kept.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) {
    return fake_reply( $req, array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'echo' => LEAK_MARK ) ) );
};
$r    = $C::request( 'faq.answer', array( 'q' => LEAK_MARK ) );
$blob = $leak_surfaces( $r );
$leak_seen[] = $blob;
check( 'invalid response: refused as invalid_response with empty data', 'invalid_response' === $r['status'] && array() === $r['data'] );
check( 'invalid response: echoed customer text absent from every surface', $leak_clean( $blob ) );

// 15f. Failed pairing or checkout: consent and endpoint exist but the site is not paired, so nothing is sent.
reset_state();
$C::configure( 'https://ai.example.test/v1/request', SITE, SECRET );
$C::grant_consent( array( 'faq.read' ) );
$C::set_entitlements( array( 'assistant' ) );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$r    = $C::request( 'faq.answer', array( 'q' => LEAK_MARK ) );
$blob = $leak_surfaces( $r );
$leak_seen[] = $blob;
check( 'failed pairing: not_configured with no transport call', 'not_configured' === $r['status'] && 0 === calls() );
check( 'failed pairing: customer text, secret and endpoint absent from every surface', $leak_clean( $blob ) );

// 15g. Downgrade: the admin page now revokes consent on a local downgrade. Hosted calls stop; the history keeps the revoke.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
check( 'downgrade: a call succeeds before the downgrade', 'ok' === $C::request( 'faq.answer' )['status'] );
$C::revoke_consent(); // what handle_local_downgrade() does when consent is granted
$before = calls();
$r      = $C::request( 'faq.answer', array( 'q' => LEAK_MARK ) );
$blob   = $leak_surfaces( $r );
$leak_seen[] = $blob;
check( 'downgrade: hosted request stops with no transport call', 'consent_required' === $r['status'] && $before === calls() );
check( 'downgrade: revoke is recorded in the connection history', in_array( 'consent_revoked', array_column( $C::audit_log(), 'action' ), true ) );
check( 'downgrade: customer text, secret and endpoint absent from every surface', $leak_clean( $blob ) );

// 15h. Across the whole section, no surface ever held the customer text, the secret or the endpoint.
check( 'section 15: no leak in any recorded surface', $leak_clean( implode( "\n", $leak_seen ) ) );

require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-services-page.php';
$rows =TZSEM_AI_Services_Page::audit_rows( array( array( 'at' => 5, 'action' => 'connect' ), array( 'at' => 6, 'action' => 'bogus' ), array( 'at' => 7, 'action' => 'consent_granted', 'scopes' => array( 'faq.read', 'booking.write' ) ) ) );
check( 'audit page rows map known actions only, with scope detail', 2 === count( $rows ) && '' === $rows[0]['detail'] && 'faq.read, booking.write' === $rows[1]['detail'] );
check( 'audit page rows carry no secret text', false === strpos( json_encode( $rows ), SECRET ) );

// 16. Issue #542: a signed paid-service cap/emergency stop gives the local unit back and holds further budgeted
// calls without a round trip until the hold ends. Free has no hosted request allowance.
reset_state();
connect_all();
with_limits( array( 'model_fallback' => 5 ) );
native_embedding_grant();
$GLOBALS['tz_reply'] = function ( $req ) {
    return fake_reply( $req, array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'allowance_exhausted', 'data' => array( 'reason' => 'site_cap' ) ) ) );
};
$r = $C::request( 'faq.answer' );
$used = $C::usage();
check( 'server cap: reason passed to the caller', 'allowance_exhausted' === $r['status'] && true === $r['use_local'] && array( 'reason' => 'site_cap' ) === $r['data'] );
check( 'server cap: local budget unit given back', 0 === (int) ( $used['budget']['model_fallback'] ?? 0 ) );
$hold = $C::server_hold();
check( 'server cap: hold set until the next month', is_array( $hold ) && 'site_cap' === $hold['reason'] && $hold['until'] > time() && $hold['until'] <= time() + 32 * 86400 );
$before = calls();
$r = $C::request( 'faq.answer' );
$e = $C::request( 'faq.embed_query' );
check( 'server cap: later budgeted calls answer locally without a request', $before === calls() && 'allowance_exhausted' === $r['status'] && 'allowance_exhausted' === $e['status'] && 'site_cap' === $r['data']['reason'] );
check( 'server cap: status shows the hold', 'site_cap' === $C::status()['server_hold']['reason'] );
$GLOBALS['tz_opts'][ $C::SERVER_HOLD_OPTION ]['until'] = time() - 1;
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$r = $C::request( 'faq.answer' );
check( 'server cap: an ended hold lets calls through again', 'ok' === $r['status'] && null === $C::server_hold() );

// Hold lengths: month-end in Melbourne for site and company caps, shorter for the rest.
$t = gmmktime( 13, 30, 0, 11, 30, 2026 ); // 1 Dec 2026 00:30 in Melbourne
check( 'hold: site cap lasts to 1 Jan 2027 00:00 Melbourne', gmmktime( 13, 0, 0, 12, 31, 2026 ) === $C::server_hold_until( 'site_cap', $t ) );
$t2 = gmmktime( 12, 0, 0, 11, 30, 2026 ); // 30 Nov 2026 23:00 in Melbourne
check( 'hold: company cap at 11 pm on 30 Nov ends at midnight', gmmktime( 13, 0, 0, 11, 30, 2026 ) === $C::server_hold_until( 'company_cap', $t2 ) );
check( 'hold: service cap one hour, paused 15 minutes, rate limit one minute, unknown 15 minutes',
    $t + 3600 === $C::server_hold_until( 'service_cap', $t ) && $t + 900 === $C::server_hold_until( 'paused', $t )
    && $t + 60 === $C::server_hold_until( 'rate_limited', $t ) && $t + 900 === $C::server_hold_until( '', $t ) );

// An unknown reason is dropped, and an old service that sends none still holds briefly.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) {
    return fake_reply( $req, array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'allowance_exhausted', 'data' => array( 'reason' => '<script>' ) ) ) );
};
$r = $C::request( 'faq.answer' );
$hold = $C::server_hold();
check( 'server cap: unknown reason dropped, short hold', array() === $r['data'] && '' === $hold['reason'] && $hold['until'] <= time() + 900 );
$C::disconnect();
check( 'server cap: disconnect clears the hold', null === $C::server_hold() );
connect_all();
$GLOBALS['tz_opts'][ $C::SERVER_HOLD_OPTION ] = array( 'reason' => 'paused', 'until' => time() + 900 );
$C::configure( 'https://ai.example.test/v1/request', SITE, SECRET );
check( 'server cap: reconnecting clears the hold', null === $C::server_hold() );

// Plan-level features (not on the Free meter) are not held.
$GLOBALS['tz_opts'][ $C::SERVER_HOLD_OPTION ] = array( 'reason' => 'site_cap', 'until' => time() + 900 );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
update_option( TZSEM_AI_Services::OPTION, array( 'schema_version' => 1, 'company_id' => 1, 'state' => 'active',
    'entitlements' => array( 'assistant' ), 'expires_at' => time() + 3600, 'source' => 'central', 'contract' => TZSEM_Central_Entitlements::CONTRACT ) );
$before = calls();
$r = $C::request( 'assistant.turn', array( 'message' => 'hi' ) );
check( 'server cap: hosted assistant on a paid plan still sends', $before + 1 === calls() );

// Legacy compatibility capability: no installed connector can send from standalone, Free or stale entitlement state.
$GLOBALS['tz_hosted_sends'] = 0;
add_filter( 'tzsem_hosted_ai_connector', function ( $connector ) {
    return new class() {
        public function send( $capability, $payload ) {
            ++$GLOBALS['tz_hosted_sends'];
            return array( 'ok' => true, 'capability' => $capability );
        }
    };
} );
$GLOBALS['tz_opts'] = array( 'tzsem_hosted_ai_consent' => 'granted' );
$before = $GLOBALS['tz_hosted_sends'];
$blocked = TZSEM_Hosted_AI_Connector::request( 'free_ai' );
check( 'legacy hosted connector: standalone Free is refused before send', is_wp_error( $blocked ) && 'tzsem_hosted_ai_plan_required' === $blocked->get_error_code() && $before === $GLOBALS['tz_hosted_sends'] );

pair_site();
native_embedding_grant( SITE, 1, 'active', null, true, array() ); // paired but Free
$before = $GLOBALS['tz_hosted_sends'];
$blocked = TZSEM_Hosted_AI_Connector::request( 'free_ai' );
check( 'legacy hosted connector: paired Free is refused before send', is_wp_error( $blocked ) && 'tzsem_hosted_ai_plan_required' === $blocked->get_error_code() && $before === $GLOBALS['tz_hosted_sends'] );

$invalid_grants = array(
    'revoked' => array( SITE, 1, 'revoked' ),
    'expired' => array( SITE, 1, 'active', time() - 1 ),
    'wrong company' => array( SITE, 2 ),
    'wrong paired site pin' => array( 'other-site' ),
);
foreach ( $invalid_grants as $label => $grant ) {
    native_embedding_grant( ...$grant );
    $before = $GLOBALS['tz_hosted_sends'];
    $blocked = TZSEM_Hosted_AI_Connector::request( 'assistant' );
    check( 'legacy hosted connector: ' . $label . ' is refused before send', is_wp_error( $blocked ) && 'tzsem_hosted_ai_plan_required' === $blocked->get_error_code() && $before === $GLOBALS['tz_hosted_sends'] );
}
native_embedding_grant();
delete_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION );
$before = $GLOBALS['tz_hosted_sends'];
$blocked = TZSEM_Hosted_AI_Connector::request( 'assistant' );
check( 'legacy hosted connector: unsigned cache pin is refused before send', is_wp_error( $blocked ) && 'tzsem_hosted_ai_plan_required' === $blocked->get_error_code() && $before === $GLOBALS['tz_hosted_sends'] );

native_embedding_grant( SITE, 1, 'active', null, true, array( 'assistant' ) );
foreach ( array( 'free_ai', 'assistant' ) as $capability ) {
    $before = $GLOBALS['tz_hosted_sends'];
    $result = TZSEM_Hosted_AI_Connector::request( $capability );
    check( 'legacy hosted connector: paid Assistant permits ' . $capability, is_array( $result ) && true === $result['ok'] && $before + 1 === $GLOBALS['tz_hosted_sends'] );
}
$before = $GLOBALS['tz_hosted_sends'];
$blocked = TZSEM_Hosted_AI_Connector::request( 'agent_team' );
check( 'legacy hosted connector: Assistant cannot request Agent Team', is_wp_error( $blocked ) && 'tzsem_hosted_ai_plan_required' === $blocked->get_error_code() && $before === $GLOBALS['tz_hosted_sends'] );

native_embedding_grant( SITE, 1, 'active', null, true, array( 'agent_team' ) );
$before = $GLOBALS['tz_hosted_sends'];
$result = TZSEM_Hosted_AI_Connector::request( 'agent_team' );
check( 'legacy hosted connector: paid Agent Team permits Team capability', is_array( $result ) && true === $result['ok'] && $before + 1 === $GLOBALS['tz_hosted_sends'] );
native_embedding_grant( SITE, 1, 'revoked' ); // downgrade/revocation is effective on the next retry too.
$before = $GLOBALS['tz_hosted_sends'];
$blocked = TZSEM_Hosted_AI_Connector::request( 'free_ai' );
check( 'legacy hosted connector: repeated request after downgrade remains blocked', is_wp_error( $blocked ) && 'tzsem_hosted_ai_plan_required' === $blocked->get_error_code() && $before === $GLOBALS['tz_hosted_sends'] );

// 23. Issue #551: reply handling. An unsigned 401 on the AI route is confirmed by the plan check, whose own 401
// ends the pairing through the shared revoke path; a stale clock (400) or replay (409) never does. Titan Zero's AI
// route answers 401 for a stale timestamp or replayed nonce too, so a plan check that is not a 401 keeps the pairing.
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-pairing.php';
$GLOBALS['tz_plan_reply'] = null;
$GLOBALS['tz_plan_gets']  = 0;
add_filter( 'tzsem_central_entitlements_transport', function ( $raw, $request ) {
    $GLOBALS['tz_plan_gets']++;
    return is_callable( $GLOBALS['tz_plan_reply'] ) ? ($GLOBALS['tz_plan_reply'])( $request ) : ( null === $GLOBALS['tz_plan_reply'] ? array( 'error' => 'offline' ) : $GLOBALS['tz_plan_reply'] );
}, 10, 2 );

foreach ( array( 400 => 'stale clock', 409 => 'replayed nonce' ) as $code => $label ) {
    reset_state();
    connect_all();
    $GLOBALS['tz_plan_gets'] = 0;
    $GLOBALS['tz_reply'] = array( 'status_code' => $code, 'headers' => array(), 'body' => '{"error":"x"}' );
    $r = $C::request( 'faq.answer' );
    check( "reply $code ($label): service_error, pairing kept, no plan check", 'service_error' === $r['status'] && array() === $r['data']
        && '' !== $C::status()['site_id'] && $C::status()['secret_set'] && 0 === $GLOBALS['tz_plan_gets'] && ! empty( TZSEM_Central_Tenant::status()['connected'] ) );
}

reset_state();
connect_all();
with_limits( array( 'model_fallback' => 5 ) );
$GLOBALS['tz_plan_gets'] = 0;
$GLOBALS['tz_reply']      = array( 'status_code' => 401, 'headers' => array(), 'body' => '{"error":"unauthorised"}' );
$GLOBALS['tz_plan_reply'] = array( 'status_code' => 401, 'headers' => array(), 'body' => '{"error":"unauthorised"}' );
$r = $C::request( 'faq.answer' );
$st = $C::status();
check( 'reply 401: plan check confirms, pairing ends (secret, endpoint, site, consent gone)', 'pairing_revoked' === $r['status'] && true === $r['use_local']
    && 1 === $GLOBALS['tz_plan_gets'] && ! $st['secret_set'] && ! $st['endpoint_set'] && '' === $st['site_id'] && ! $st['consent']
    && empty( TZSEM_Central_Tenant::status()['connected'] ) );
check( 'reply 401: revocation recorded once in the audit trail', 1 === count( array_filter( $C::audit_log(), function ( $e ) { return 'revoked' === $e['action']; } ) ) );
check( 'reply 401: reserved unit given back', 0 === (int) ( $C::usage()['budget']['model_fallback'] ?? 0 ) );
$before = calls();
$r = $C::request( 'faq.answer' );
check( 'reply 401: nothing more is sent after the pairing ended', $before === calls() && 'pairing_revoked' !== $r['status'] && true === $r['use_local'] );

foreach ( array( 'offline' => array( 'error' => 'offline' ), 'plan check 400 (stale)' => array( 'status_code' => 400, 'headers' => array(), 'body' => '' ),
                 'plan check 409 (replay)' => array( 'status_code' => 409, 'headers' => array(), 'body' => '' ) ) as $label => $plan ) {
    reset_state();
    connect_all();
    with_limits( array( 'model_fallback' => 5 ) );
    $GLOBALS['tz_plan_gets']  = 0;
    $GLOBALS['tz_reply']      = array( 'status_code' => 401, 'headers' => array(), 'body' => '' );
    $GLOBALS['tz_plan_reply'] = $plan;
    $r = $C::request( 'faq.answer' );
    check( "reply 401, $label: pairing kept, reason unauthorised, unit given back", 'service_error' === $r['status'] && array( 'reason' => 'unauthorised' ) === $r['data']
        && 1 === $GLOBALS['tz_plan_gets'] && $C::status()['secret_set'] && ! empty( TZSEM_Central_Tenant::status()['connected'] )
        && 0 === (int) ( $C::usage()['budget']['model_fallback'] ?? 0 ) && 'unauthorised' === $C::status()['last_service_error']['reason'] );
    $r = $C::request( 'faq.answer' );
    check( "reply 401, $label: a second 401 within five minutes does not check again", 1 === $GLOBALS['tz_plan_gets'] && 'service_error' === $r['status'] );
}
$GLOBALS['tz_plan_reply'] = null;

// service_error reasons: allowlisted reason kept, the rest read service_error; no-work reasons give the unit back.
$signed_error = function ( $reason ) {
    return function ( $req ) use ( $reason ) {
        $data = null === $reason ? array() : array( 'reason' => $reason );
        return fake_reply( $req, array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'service_error', 'data' => $data ) ) );
    };
};
$cases = array(
    'feature_unavailable' => array( 'feature_unavailable', 0 ),
    'plan_required'       => array( 'plan_required', 0 ),
    'permission_denied'   => array( 'permission_denied', 0 ),
    'service_unavailable' => array( 'service_unavailable', 1 ),
    '<b>evil</b>'         => array( 'service_error', 1 ),
    str_repeat( 'a', 41 ) => array( 'service_error', 1 ),
    'unauthorised'        => array( 'service_error', 1 ), // only the plugin names an unsigned 401 this way
    'Plan_Required'       => array( 'plan_required', 0 ),  // sanitize_key lower-cases, as WordPress does
);
foreach ( $cases as $sent => $want ) {
    reset_state();
    connect_all();
    with_limits( array( 'model_fallback' => 5 ) );
    $GLOBALS['tz_reply'] = $signed_error( $sent );
    $r = $C::request( 'faq.answer' );
    $used = (int) ( $C::usage()['budget']['model_fallback'] ?? 0 );
    $last = $C::status()['last_service_error'];
    check( 'service_error reason ' . substr( $sent, 0, 20 ) . ': kept as ' . $want[0] . ', units used ' . $want[1],
        'service_error' === $r['status'] && array( 'reason' => $want[0] ) === $r['data'] && $want[1] === $used
        && is_array( $last ) && $want[0] === $last['reason'] && 'faq.answer' === $last['feature'] && $C::status()['secret_set'] );
}
reset_state();
connect_all();
$GLOBALS['tz_reply'] = $signed_error( null );
$r = $C::request( 'faq.answer' );
check( 'service_error with no reason reads service_error', array( 'reason' => 'service_error' ) === $r['data'] );
$GLOBALS['tz_reply'] = function ( $req ) { return fake_reply( $req ); };
$r = $C::request( 'faq.answer' );
check( 'service_error: a successful call clears the last error', 'ok' === $r['status'] && null === $C::status()['last_service_error'] );
$GLOBALS['tz_reply'] = $signed_error( 'plan_required' );
$C::request( 'faq.answer' );
$C::disconnect();
check( 'service_error: disconnect clears the last error', null === $C::last_service_error() );
update_option( $C::LAST_ERROR_OPTION, array( 'reason' => '<script>', 'at' => time() ) );
check( 'service_error: a stored reason outside the allowlist is not shown', null === $C::last_service_error() );

// budget_exhausted (Titan Zero's company AI budget is spent) is kept and waits for the next month, like company_cap.
reset_state();
connect_all();
with_limits( array( 'model_fallback' => 5 ) );
$GLOBALS['tz_reply'] = function ( $req ) {
    return fake_reply( $req, array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'allowance_exhausted', 'data' => array( 'reason' => 'budget_exhausted' ) ) ) );
};
$r = $C::request( 'faq.answer' );
$hold = $C::server_hold();
check( 'budget_exhausted: reason passed to the caller, unit given back', 'allowance_exhausted' === $r['status'] && array( 'reason' => 'budget_exhausted' ) === $r['data']
    && 0 === (int) ( $C::usage()['budget']['model_fallback'] ?? 0 ) );
check( 'budget_exhausted: held until the next month, as company_cap', is_array( $hold ) && 'budget_exhausted' === $hold['reason']
    && $C::server_hold_until( 'company_cap' ) === $hold['until'] && $hold['until'] > time() + 900 );
$t = gmmktime( 12, 0, 0, 11, 30, 2026 ); // 30 Nov 2026 23:00 in Melbourne
check( 'budget_exhausted: at 11 pm on 30 Nov the hold ends at Melbourne midnight', gmmktime( 13, 0, 0, 11, 30, 2026 ) === $C::server_hold_until( 'budget_exhausted', $t )
    && $C::server_hold_until( 'company_cap', $t ) === $C::server_hold_until( 'budget_exhausted', $t ) );
reset_state();
connect_all();
$GLOBALS['tz_reply'] = function ( $req ) {
    return fake_reply( $req, array( 'json' => array( 'contract' => 'tzsem-ai/1', 'site' => SITE, 'status' => 'allowance_exhausted', 'data' => array( 'reason' => 'budget_exhausted' ) ) ) );
};
$r = $C::request( 'assistant.turn', array( 'text' => 'hi' ) );
check( 'budget_exhausted on an AI Assistant turn: reason passed to the caller', 'allowance_exhausted' === $r['status'] && array( 'reason' => 'budget_exhausted' ) === $r['data'] );


// Simulate same ownership but a new valid pairing while old entitlement probe is in flight.
reset_state();
connect_all();
$GLOBALS['tz_reply'] = array( 'status_code' => 401, 'headers' => array(), 'body' => '' );
$GLOBALS['tz_plan_reply'] = function ( $request ) {
    pair_site( '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f', 'site-new' );
    TZSEM_AI_Connector::configure( 'https://ai.example.test/v1/request', 'site-new', SECRET );
    return array( 'status_code' => 401, 'headers' => array(), 'body' => '' );
};
$r = $C::request( 'faq.answer' );
check( 'in-flight stale plan probe cannot revoke new valid pairing', 'site-new' === TZSEM_Central_Tenant::status()['site_id'] && ! empty(TZSEM_Central_Tenant::status()['connected']) && 'site-new' === $C::status()['site_id'] );

// Provisioned credentials may be supplied by an operator filter instead of the stored key.
reset_state();
connect_all();
$GLOBALS['tz_operator_secret'] = SECRET;
add_filter( 'tzsem_central_site_secret', function () { return $GLOBALS['tz_operator_secret']; } );
$GLOBALS['tz_plan_reply'] = function ( $request ) {
    $GLOBALS['tz_operator_secret'] = bin2hex( random_bytes( 32 ) );
    return array( 'status_code' => 401, 'headers' => array(), 'body' => '' );
};
$check = TZSEM_Central_Entitlements::refresh();
check( 'old plan 401 cannot revoke after the provisioned credential changes during transport', 'pairing_changed' === $check['status'] && ! empty( TZSEM_Central_Tenant::status()['connected'] ) );
$GLOBALS['tz_filters']['tzsem_central_site_secret'] = array();
echo "\n{$GLOBALS['tz_pass']} passed, {$GLOBALS['tz_fail']} failed\n";
exit( $GLOBALS['tz_fail'] > 0 ? 1 : 0 );
