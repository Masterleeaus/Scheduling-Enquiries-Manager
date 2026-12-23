<?php
/**
 * Issue #543: the site-to-company mapping cannot be chosen by a browser or a request payload.
 *
 * The site's company has two sources only: the local company (TZSEM_Scoped_Store::company_id(), set by the site) and,
 * for hosted services, the company Titan Central signed into the pairing. This suite sends requests that name another
 * company, tenant or site on every path that uses the mapping, and checks each one is refused or ignored:
 *   A. the AI Services admin-post forms (connect, consent, plan check, disconnect, revoke, retention, clear log);
 *   B. a hosted AI request whose payload names another site or company;
 *   C. Titan Central answers that name another site or carry a company the owner did not approve;
 *   D. the signed service-contract REST route, with another tenant in the envelope or a company in the payload;
 *   E. a source scan: no request field named for a company, tenant or site is read from $_POST, $_GET, $_REQUEST,
 *      $_COOKIE or a REST request anywhere in the plugin.
 * Run: php -d error_reporting=-1 tests/security/company-mapping-override-tests.php  (no WordPress, no network)
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require __DIR__ . '/lib/launch-gate-shims.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-business.php';

/** The local company of this site. Test stand-in for the plugin's request-context store. */
final class TZSEM_Scoped_Store { public static function company_id() { return 1; } }

$inc = lg_load_plugin();
require_once $inc . 'class-tzsem-tables.php';
require_once $inc . 'class-tzsem-service-contract-rest.php';

const OWN_COMPANY   = '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f';
const OTHER_COMPANY = '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d';
const CODE          = 'Q29kZU9uZV9fX19fX19fX19fX19fXzE';

/** Fields a forged form or request might carry to steer the mapping. */
function forged_fields() {
    return array(
        'company_uuid' => OTHER_COMPANY, 'company_id' => '2', 'company' => OTHER_COMPANY, 'tenant_id' => '2',
        'tenant' => '2', 'site' => 'other-site', 'site_id' => 'other-site', 'endpoint' => 'https://attacker.example/api',
        'secret' => str_repeat( 'a', 64 ), 'plan_level' => 'agent_team', 'level' => 'agent_team',
    );
}
function fresh() {
    $GLOBALS['tz_opts'] = array( TZSEM_AI_Pairing::SITE_OPTION => 'own-site' );
    $GLOBALS['tz_can'] = true;
    $GLOBALS['tz_nonce_ok'] = true;
    lg_central_reset( OWN_COMPANY );
    lg_hosted_reset();
}
function mapping() {
    $s = TZSEM_Central_Tenant::status();
    return array( 'site' => $s['site_id'], 'company' => $s['company_uuid'], 'connected' => $s['connected'] );
}
$own_mapping = array( 'site' => 'own-site', 'company' => OWN_COMPANY, 'connected' => true );

// ---- A. AI Services admin-post forms ---------------------------------------------------------------------------
fresh();
$notice = lg_notice( lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE ) + forged_fields() ) );
lg_check( 'A1: connect with forged company, site, endpoint and secret fields pairs as normal', 'connect_saved' === $notice, $notice );
lg_check( 'A2: the mapping is the site\'s own Site ID and the company Central signed', $own_mapping === mapping() );
$sent = json_decode( $GLOBALS['lg_central']['pairs'][0]['body'], true );
$keys = array_keys( $sent );
sort( $keys );
lg_check( 'A3: the pairing request carries the site\'s own Site ID, and none of the forged fields', 'own-site' === $sent['site'] && array( 'code', 'contract', 'nonce', 'site' ) === $keys && array() === array_intersect( array_values( $sent ), array_values( forged_fields() ) ) );
lg_check( 'A4: the pairing request goes to the built-in Central address, not a posted one', 0 === strpos( $GLOBALS['lg_central']['pairs'][0]['url'], 'https://titanzero.pro/api/tzfd/pair' ), (string) $GLOBALS['lg_central']['pairs'][0]['url'] );
lg_check( 'A5: the stored secret is the provisioned one, not the posted one', get_option( TZSEM_Central_Tenant::SECRET_OPTION ) === $GLOBALS['lg_central']['secret'] );
lg_check( 'A6: the connector endpoint is the one Central signed', 'https://superchargedat.work/api/tzfd/ai' === get_option( TZSEM_AI_Connector::OPTION )['endpoint'] );

$GLOBALS['lg_central']['plan'] = 'assistant';
lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_check_plan' ), forged_fields() );
$get = end( $GLOBALS['lg_central']['gets'] );
lg_check( 'A7: a plan check with forged fields asks for the paired site only', 'own-site' === $get['headers']['X-TZFD-Site'] && 0 === strpos( $get['url'], 'https://titanzero.pro/api/tzfd/entitlements' ) );
lg_check( 'A8: the plan applied is Central\'s answer, not a posted level', 'assistant' === TZSEM_AI_Services::resolve( get_option( TZSEM_AI_Services::OPTION, null ), 1 )['level'] );

lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_consent' ), array( 'scopes' => array( 'faq.read' ) ) + forged_fields() );
lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_retention' ), array( 'retention_days' => '30' ) + forged_fields() );
lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_clear_events' ), forged_fields() );
lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_revoke' ), forged_fields() );
lg_check( 'A9: consent, retention, clear-log and revoke with forged fields leave the mapping unchanged', $own_mapping === mapping() && 'https://superchargedat.work/api/tzfd/ai' === get_option( TZSEM_AI_Connector::OPTION )['endpoint'] && 'own-site' === get_option( TZSEM_AI_Connector::OPTION )['site_id'] );

$GLOBALS['lg_central']['company'] = OTHER_COMPANY;
$notice = lg_notice( lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE ) + forged_fields() ) );
lg_check( 'A10: a forged company field is not the owner\'s switch tick: a code for another company is refused', 'pair_switch' === $notice && $own_mapping === mapping(), $notice );
foreach ( array( 'on', 'true', 'yes', '2', array( '1' ) ) as $i => $tick ) {
    $notice = lg_notice( lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE, 'switch_company' => $tick ) ) );
    lg_check( "A11.{$i}: only the exact tick value 1 moves the site to another company", 'pair_switch' === $notice && $own_mapping === mapping(), $notice );
}
$GLOBALS['tz_nonce_ok'] = false;
lg_check( 'A12: a cross-site form post without the nonce cannot move the site', 'wp_die' === lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE, 'switch_company' => '1' ) ) && $own_mapping === mapping() );
$GLOBALS['tz_nonce_ok'] = true;
$GLOBALS['tz_can'] = false;
lg_check( 'A13: a signed-in user without the plugin capability cannot move the site', 'wp_die' === lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE, 'switch_company' => '1' ) ) && $own_mapping === mapping() );
lg_check( 'A14: ... nor disconnect it', 'wp_die' === lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_disconnect' ), forged_fields() ) && $own_mapping === mapping() );
$GLOBALS['tz_can'] = true;

// ---- B. Hosted AI requests whose payload names another site or company -----------------------------------------
fresh();
lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE ) );
TZSEM_AI_Connector::grant_consent( array( 'faq.read' ) );
$r = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q', 'site' => 'other-site', 'company_uuid' => OTHER_COMPANY, 'tenant_id' => 2 ) );
$req  = end( $GLOBALS['lg_hosted_reqs'] );
$body = json_decode( $req['body'], true );
lg_check( 'B1: the request is signed for the paired site; payload keys cannot replace it', 'ok' === $r['status'] && 'own-site' === $body['site'] && 'own-site' === $req['headers']['X-TZFD-Site'] );
lg_check( 'B2: the payload stays nested under payload and never becomes the routing site', 'other-site' === $body['payload']['site'] && array( 'contract', 'site', 'feature', 'consent', 'payload' ) === array_keys( $body ) );
lg_check( 'B3: the request goes to the endpoint Central signed', 'https://superchargedat.work/api/tzfd/ai' === $req['url'] );
$GLOBALS['lg_hosted'] = array( 'site' => 'other-site' );
$r = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) );
lg_check( 'B4: a hosted reply addressed to another site is refused and its data is not used', 'invalid_response' === $r['status'] && array() === $r['data'] );
update_option( TZSEM_AI_Pairing::SITE_OPTION, 'other-site' );
$before = count( $GLOBALS['lg_hosted_reqs'] );
$r = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) );
lg_check( 'B5: when the site\'s own Site ID is changed, the old pairing is not used', 'not_configured' === $r['status'] && $before === count( $GLOBALS['lg_hosted_reqs'] ) );

// ---- C. Titan Central answers that name another site or company --------------------------------------------------
fresh();
$GLOBALS['tz_filters']['tzsem_ai_pairing_transport'] = array( function ( $raw, $request ) {
    $GLOBALS['lg_central']['pairs'][] = $request;
    $sent = json_decode( $request['body'], true );
    $now  = time();
    $body = json_encode( array( 'contract' => 'central-pairing/1', 'site' => 'other-site', 'company_uuid' => OWN_COMPANY,
        'operations' => array( 'hosted.request', 'entitlements.read' ), 'nonce' => $sent['nonce'], 'issued_at' => $now,
        'expires_at' => $now + 600, 'feature_endpoint' => 'https://superchargedat.work/api/tzfd/ai' ) );
    return array( 'status_code' => 200, 'body' => $body, 'headers' => array( 'X-TZFD-Timestamp' => (string) $now, 'X-TZFD-Nonce' => $sent['nonce'],
        'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $GLOBALS['lg_central']['secret'], (string) $now, $sent['nonce'], $body ) ) );
} );
$notice = lg_notice( lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE ) ) );
lg_check( 'C1: a signed pairing for another Site ID is refused and nothing is stored', 'connect_saved' !== $notice && false === mapping()['connected'] && false === get_option( TZSEM_Central_Tenant::SECRET_OPTION ), $notice );

fresh();
lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE ) );
$GLOBALS['tz_filters']['tzsem_central_entitlements_transport'] = array( function () {
    return array( 'status_code' => 200, 'body' => json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => 'other-site', 'plan_level' => 'free' ) ) );
} );
$before = get_option( TZSEM_AI_Services::OPTION );
$r = TZSEM_Central_Entitlements::refresh();
lg_check( 'C2: a plan answer for another Site ID is not applied', 'ok' !== $r['status'] && $before === get_option( TZSEM_AI_Services::OPTION ), $r['status'] );
$cached = get_option( TZSEM_AI_Services::OPTION );
lg_check( 'C3: the cached plan is bound to the local company, and another company id reads as Free', 'company_mismatch' === TZSEM_AI_Services::resolve( $cached, 2 )['reason'] && 'agent_team' === TZSEM_AI_Services::resolve( $cached, 1 )['level'] );

// ---- D. Signed service-contract REST route ---------------------------------------------------------------------
fresh();
$GLOBALS['wpdb'] = new class extends TZSEM_Launch_Gate_Fake_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $reads = array();
    public function get_row( $prepared ) { $this->reads[] = $prepared; return null; }
    public function get_results( $prepared ) { $this->reads[] = $prepared; return array(); }
};
$contract_key = random_bytes( 32 );
update_option( TZSEM_Service_Contract_REST::KEY_OPTION, $contract_key );
update_option( TZSEM_Service_Contract_REST::SCOPES_OPTION, array( 'read_settings', 'read_bookings', 'read_forms', 'write_bookings' ) );
function contract_call( $op, $tenant, array $payload, $key ) {
    $env = array( 'v' => '1.0.0', 'op' => $op, 'tenant_id' => $tenant, 'ts' => time(), 'nonce' => bin2hex( random_bytes( 12 ) ), 'payload' => $payload );
    $env['sig'] = TZSEM_Service_Contract::sign( $env, $key );
    $req = new WP_REST_Request( json_encode( $env ) );
    $ok  = TZSEM_Service_Contract_REST::permit( $req );
    if ( true !== $ok ) { return $ok; }
    return TZSEM_Service_Contract_REST::handle( $req );
}
function refusal( $r ) { return is_wp_error( $r ) ? $r->get_error_code() . '/' . $r->get_error_data()['status'] : 'answered'; }

$r = contract_call( 'capability.check', 1, array(), $contract_key );
lg_check( 'D1: a signed call for the local company is answered', $r instanceof WP_REST_Response && 200 === $r->status, refusal( $r ) );
$r = contract_call( 'capability.check', 2, array(), $contract_key );
lg_check( 'D2: a correctly signed call naming another company is refused 403 tenant_mismatch', 'tenant_mismatch/403' === refusal( $r ), refusal( $r ) );
$r = contract_call( 'booking.list', 2, array( 'from' => gmdate( 'Y-m-d' ), 'to' => gmdate( 'Y-m-d' ) ), $contract_key );
lg_check( 'D3: a booking list for another company is refused before any read', 'tenant_mismatch/403' === refusal( $r ) && array() === $GLOBALS['wpdb']->reads, refusal( $r ) );
$r = contract_call( 'capability.check', '1', array(), $contract_key );
lg_check( 'D4: a tenant sent as a string is refused', is_wp_error( $r ), refusal( $r ) );
$r = contract_call( 'booking.get', 1, array( 'booking_id' => 5, 'company_id' => 2, 'tenant_id' => 2 ), $contract_key );
$args = $GLOBALS['wpdb']->reads ? $GLOBALS['wpdb']->reads[0][1] : array();
lg_check( 'D5: a company named in the payload is ignored: the lookup is scoped to the local company', 'booking_not_found/404' === refusal( $r ) && 1 === $args[2] && 1 === $args[3] && 5 === $args[4], refusal( $r ) );
$GLOBALS['wpdb']->reads = array();
$r = contract_call( 'form_fields.list', 1, array( 'company_id' => 2 ), $contract_key );
$args = $GLOBALS['wpdb']->reads ? $GLOBALS['wpdb']->reads[0][1] : array();
lg_check( 'D6: form fields are read for the local company only, whatever the payload says', ! is_wp_error( $r ) && 1 === $args[1] );
$r = contract_call( 'booking.create', 1, array( 'company_id' => 1, 'approved' => true ), $contract_key );
lg_check( 'D7: a write is refused even when the payload claims approval', 'approval_required/403' === refusal( $r ), refusal( $r ) );
$r = contract_call( 'capability.check', 1, array(), random_bytes( 32 ) );
lg_check( 'D8: a call signed with another site\'s key is refused 401', 'signature_invalid/401' === refusal( $r ), refusal( $r ) );

// ---- E. Source scan: no request field chooses the company, tenant or site -----------------------------------------
$root  = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager';
$name  = '(?:[A-Za-z]+_)*(?:company|tenant|site)(?:_[A-Za-z]+)*'; // whole words only, so a honeypot named website is not one
$super = '/\$_(?:POST|GET|REQUEST|COOKIE)\s*\[\s*[\'"](' . $name . ')[\'"]/';
$param = '/->get_param\(\s*[\'"](' . $name . ')[\'"]|->get_header\(\s*[\'"](?:x[_-]?)?(?:tzsem|tzfd)?[_-]?(?:company|tenant)[^\'"]*[\'"]|post_string\(\s*[\'"](' . $name . ')[\'"]/i';
$bulk  = '/\$(?:params|input|json|body_params)\s*\[\s*[\'"](' . $name . ')[\'"]/';
$allowed = array( 'switch_company' ); // the owner's tick, a yes/no only; it never carries an id
$hits  = array();
$files = 0;
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $f ) {
    if ( 'php' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/vendor/' ) ) { continue; }
    $files++;
    $src = file_get_contents( $f->getPathname() );
    $reads_rest = 1 === preg_match( '/->get_(?:params|json_params|body_params|query_params)\(/', $src );
    foreach ( array( $super, $param ) as $re ) {
        if ( preg_match_all( $re, $src, $m ) ) {
            foreach ( array_filter( array_merge( $m[1], isset( $m[2] ) ? $m[2] : array() ) ) as $field ) {
                if ( ! in_array( $field, $allowed, true ) ) { $hits[] = basename( $f->getPathname() ) . ': ' . $field; }
            }
            if ( preg_match( '/get_header/', implode( ' ', $m[0] ) ) ) { $hits[] = basename( $f->getPathname() ) . ': header'; }
        }
    }
    if ( $reads_rest && preg_match_all( $bulk, $src, $m ) ) {
        foreach ( $m[1] as $field ) { $hits[] = basename( $f->getPathname() ) . ': ' . $field . ' (bulk params)'; }
    }
}
lg_check( 'E1: the scan read the whole plugin', $files > 100, (string) $files );
lg_check( 'E2: no browser or REST request field named for a company, tenant or site is read anywhere in the plugin', array() === $hits, implode( '; ', $hits ) );
lg_check( 'E3: the AI Services forms read only the pairing code, the switch tick, scopes, retention, explicit fallback opt-in and the plan-check nonce', ( function () use ( $root ) {
    preg_match_all( '/post_string\(\s*[\'"]([a-z_]+)[\'"]|\$_POST\[\s*[\'"]([a-z_]+)[\'"]/', file_get_contents( $root . '/includes/class-tzsem-ai-services-page.php' ), $m );
    $fields = array_values( array_unique( array_filter( array_merge( $m[1], $m[2] ) ) ) );
    sort( $fields );
    return array( '_wpnonce', 'answer_box_fallback', 'pairing_code', 'retention_days', 'scopes', 'switch_company' ) === $fields;
} )() );

lg_finish();
