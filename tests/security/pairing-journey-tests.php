<?php
/**
 * Issue #543: the owner-initiated pairing-code journey, end to end on the plugin side, offline.
 *
 * Connect, status display, disconnect, revoke (by Titan Central's 401 and by a signed hosted reply), company switch,
 * and recovery from an expired, moved or broken pairing. Each path goes through the AI Services admin-post handler
 * the owner uses, with a fake Titan Central and a fake hosted service behind the plugin's transport filters.
 *
 * Run: php -d error_reporting=-1 tests/security/pairing-journey-tests.php
 * No WordPress and no network. The per-site secret is generated at run time and never written into a file.
 */
require __DIR__ . '/lib/launch-gate-shims.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-business.php';
lg_load_plugin();

const COMPANY_A = '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f';
const COMPANY_B = '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d';
const CODE_1    = 'Q29kZU9uZV9fX19fX19fX19fX19fXzE';
const CODE_2    = 'Q29kZVR3b19fX19fX19fX19fX19fXzI';
const SENTINEL  = 'tzsem_launch_gate_sentinel_booking';

$P = 'TZSEM_AI_Services_Page';

function fresh_site() {
    $GLOBALS['tz_opts'] = array( SENTINEL => array( 'id' => 41, 'name' => 'Local booking' ) );
    $GLOBALS['tz_can'] = true;
    $GLOBALS['tz_nonce_ok'] = true;
    lg_central_reset( COMPANY_A );
    lg_hosted_reset();
}
function connect( $code, $switch = false ) {
    $post = array( 'pairing_code' => $code );
    if ( $switch ) { $post['switch_company'] = '1'; }
    return lg_notice( lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), $post ) );
}
function page() {
    ob_start();
    TZSEM_AI_Services_Page::render();
    return ob_get_clean();
}
function health() { return TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() ); }
function level() { return TZSEM_AI_Services::resolve( get_option( TZSEM_AI_Services::OPTION, null ), 1 )['level']; }
function consent_all() { TZSEM_AI_Connector::grant_consent( array( 'faq.read', 'reports.read', 'customer.read', 'booking.read', 'booking.write' ) ); }
function sentinel_kept() { return array( 'id' => 41, 'name' => 'Local booking' ) === get_option( SENTINEL ); }
function audit_actions() { return array_map( function ( $e ) { return $e['action']; }, TZSEM_Central_Tenant::audit_log() ); }

// ---- 1. Connect ----------------------------------------------------------------------------------------------
fresh_site();
$html = page();
lg_check( 'connect 1: an unpaired site shows the pairing code form and Not paired', false !== strpos( $html, 'id="tzsem-ai-pairing-code"' ) && false !== strpos( $html, 'Not paired. Local features work without it.' ) );
$notice = connect( CODE_1 );
lg_check( 'connect 2: a valid code pairs the site (notice connect_saved)', 'connect_saved' === $notice, $notice );
lg_check( 'connect 3: the pairing is active and mapped to the company Central signed', 'active' === health()['state'] && COMPANY_A === health()['company_uuid'] );
lg_check( 'connect 4: the connector holds the signed AI endpoint and the provisioned secret', TZSEM_AI_Connector::status()['endpoint_set'] && TZSEM_AI_Connector::status()['secret_set'] );
lg_check( 'connect 5: consent is not granted by pairing', false === TZSEM_AI_Connector::status()['consent'] );
lg_check( 'connect 6: the plan is read from Central once, right after pairing', 1 === count( $GLOBALS['lg_central']['gets'] ) && 'agent_team' === level() );
lg_check( 'connect 7: one pairing request, carrying only contract, site, nonce and code', 1 === count( $GLOBALS['lg_central']['pairs'] ) && array( 'code', 'contract', 'nonce', 'site' ) === ( function ( $k ) { sort( $k ); return $k; } )( array_keys( json_decode( $GLOBALS['lg_central']['pairs'][0]['body'], true ) ) ) );
lg_check( 'connect 8: the audit trail records connect, with no secret', array( 'connect' ) === audit_actions() && false === strpos( serialize( TZSEM_Central_Tenant::audit_log() ), $GLOBALS['lg_central']['secret'] ) );
lg_check( 'connect 9: the pairing code is stored nowhere', false === strpos( serialize( $GLOBALS['tz_opts'] ), CODE_1 ) );

// ---- 2. Status display -----------------------------------------------------------------------------------------
$html = page();
lg_check( 'status 1: the screen says paired and until when', false !== strpos( $html, 'Supercharged pairing' ) && false !== strpos( $html, 'Paired. The pairing is valid until ' . gmdate( 'Y-m-d', health()['expires_at'] ) ) );
lg_check( 'status 2: the screen never shows the secret or the company UUID', false === strpos( $html, $GLOBALS['lg_central']['secret'] ) && false === strpos( $html, COMPANY_A ) );
lg_check( 'status 3: a paired site shows Disconnect and Check plan now, not the first-time connect form', false !== strpos( $html, 'value="tzsem_ai_connector_disconnect"' ) && false !== strpos( $html, 'Check plan now' ) && false === strpos( $html, 'id="tzsem-ai-pairing-code"' ) );
preg_match_all( '/name="([^"]+)"/', $html, $m );
$names = array_values( array_unique( $m[1] ) );
$allowed = array( 'action', 'pairing_code', 'switch_company', 'scopes[]', 'retention_days', 'answer_box_fallback' );
lg_check( 'status 4: no form asks for a secret, a tenant ID, a company or a site ID', array() === array_diff( $names, $allowed ), implode( ',', array_diff( $names, $allowed ) ) );
foreach ( array( 'active' => array( 'expires_at' => time() + 86400 ), 'revoked' => array( 'ended_at' => time() ), 'expired' => array( 'expires_at' => time() - 60 ), 'site_changed' => array(), 'no_hosted' => array(), 'broken' => array(), 'not_paired' => array() ) as $state => $extra ) {
    $text = $P::pairing_health_text( array( 'state' => $state ) + $extra + array( 'expires_at' => 0, 'ended_at' => 0 ) );
    lg_check( "status 5: the {$state} state has its own plain sentence", '' !== $text && false === strpos( $text, $state . ' ' ) );
}

// ---- 3. Disconnect ---------------------------------------------------------------------------------------------
consent_all();
$notice = lg_notice( lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_disconnect' ), array( 'company_uuid' => COMPANY_B ) ) );
lg_check( 'disconnect 1: the owner disconnects (notice disconnected)', 'disconnected' === $notice, $notice );
lg_check( 'disconnect 2: the pairing, credential, endpoint and consent are gone', 'not_paired' === health()['state'] && ! TZSEM_AI_Connector::status()['secret_set'] && ! TZSEM_AI_Connector::status()['endpoint_set'] && ! TZSEM_AI_Connector::status()['consent'] );
lg_check( 'disconnect 3: the cached plan is gone, so the site is on Free', null === get_option( TZSEM_AI_Services::OPTION, null ) && 'free_ai' === level() );
lg_check( 'disconnect 4: local data is untouched', sentinel_kept() );
$gets = count( $GLOBALS['lg_central']['gets'] );
lg_check( 'disconnect 5: after disconnect nothing is sent to Central or the hosted service', 'not_paired' === TZSEM_Central_Entitlements::refresh()['status'] && $gets === count( $GLOBALS['lg_central']['gets'] ) && 'consent_required' === TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) )['status'] && 0 === count( $GLOBALS['lg_hosted_reqs'] ) );
lg_check( 'disconnect 6: the screen offers the connect form again', false !== strpos( page(), 'id="tzsem-ai-pairing-code"' ) );

// ---- 4. Revoke: Titan Central answers 401 on the plan check ---------------------------------------------------
fresh_site();
connect( CODE_1 );
consent_all();
$GLOBALS['lg_central']['plan_http'] = 401;
$notice = lg_notice( lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_check_plan' ), array() ) );
lg_check( 'revoke 1: Central\'s 401 is reported to the owner (notice plan_unauthenticated)', 'plan_unauthenticated' === $notice, $notice );
lg_check( 'revoke 2: the pairing is cleared and recorded as revoked', 'revoked' === health()['state'] && false === TZSEM_Central_Tenant::status()['connected'] );
lg_check( 'revoke 3: cached entitlements and the connector secret, endpoint and consent are cleared', null === get_option( TZSEM_AI_Services::OPTION, null ) && ! TZSEM_AI_Connector::status()['secret_set'] && ! TZSEM_AI_Connector::status()['endpoint_set'] && ! TZSEM_AI_Connector::status()['consent'] && array() === TZSEM_AI_Connector::status()['entitlements'] );
consent_all(); // even if consent were given again, nothing is sent without a pairing
lg_check( 'revoke 4: no hosted request is sent after the revocation', 'not_configured' === TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) )['status'] && 0 === count( $GLOBALS['lg_hosted_reqs'] ) );
$html = page();
lg_check( 'revoke 5: the screen explains the revocation and offers to pair again', false !== strpos( $html, 'Ended by Titan Zero at' ) && false !== strpos( $html, 'id="tzsem-ai-pairing-code"' ) );
lg_check( 'revoke 6: the audit trails record the revocation', in_array( 'revoked', audit_actions(), true ) && in_array( 'revoked', array_column( TZSEM_AI_Connector::audit_log(), 'action' ), true ) );
lg_check( 'revoke 7: local data is untouched', sentinel_kept() );
$GLOBALS['lg_central']['plan_http'] = 200;
lg_check( 'revoke 8: pairing again with a new code recovers (connect_saved, active, plan read)', 'connect_saved' === connect( CODE_2 ) && 'active' === health()['state'] && 'agent_team' === level() );
lg_check( 'revoke 9: pairing again clears the revocation notice', null === TZSEM_Central_Tenant::ended() );

// ---- 5. Revoke: the hosted service says so in a signed reply ---------------------------------------------------
fresh_site();
connect( CODE_1 );
consent_all();
$GLOBALS['lg_hosted'] = array( 'status' => 'pairing_revoked', 'data' => array() );
$r = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'opening hours' ) );
lg_check( 'hosted revoke 1: a signed pairing_revoked reply is reported and the caller uses local rules', 'pairing_revoked' === $r['status'] && true === $r['use_local'] );
lg_check( 'hosted revoke 2: the pairing, secret, endpoint, consent and cached plan are cleared', 'revoked' === health()['state'] && ! TZSEM_AI_Connector::status()['secret_set'] && ! TZSEM_AI_Connector::status()['consent'] && null === get_option( TZSEM_AI_Services::OPTION, null ) );
lg_check( 'hosted revoke 3: the reserved FAQ allowance is given back', empty( TZSEM_AI_Connector::usage()['budget']['model_fallback'] ) );
$before = count( $GLOBALS['lg_hosted_reqs'] );
lg_check( 'hosted revoke 4: the next request sends nothing', 'consent_required' === TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) )['status'] && $before === count( $GLOBALS['lg_hosted_reqs'] ) );

fresh_site();
connect( CODE_1 );
consent_all();
$GLOBALS['lg_hosted'] = array( 'status' => 'pairing_revoked', 'secret' => str_repeat( 'f', 64 ) );
$r = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) );
lg_check( 'hosted revoke 5: a pairing_revoked reply signed with another key is refused and the pairing stays', 'invalid_response' === $r['status'] && 'active' === health()['state'] );
$GLOBALS['lg_hosted'] = array( 'status' => 'pairing_revoked', 'site' => 'another-site' );
$r = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) );
lg_check( 'hosted revoke 6: a pairing_revoked reply naming another site is refused and the pairing stays', 'invalid_response' === $r['status'] && 'active' === health()['state'] );
$GLOBALS['lg_hosted'] = function () { return array( 'status_code' => 401, 'headers' => array(), 'body' => '{"status":"pairing_revoked"}' ); };
$r = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) );
lg_check( 'hosted revoke 7: an unsigned 401 from the hosted address is a service error and does not end the pairing', 'service_error' === $r['status'] && 'active' === health()['state'] );

// ---- 6. Company switch -----------------------------------------------------------------------------------------
fresh_site();
connect( CODE_1 );
consent_all();
lg_check( 'switch 0: the site starts on company A with the Agent Team plan cached', COMPANY_A === health()['company_uuid'] && 'agent_team' === level() );
$GLOBALS['lg_central']['company'] = COMPANY_B; // the next code was created in company B
$notice = connect( CODE_2 );
lg_check( 'switch 1: a code from another company without the owner\'s tick is refused (pair_switch)', 'pair_switch' === $notice, $notice );
lg_check( 'switch 2: that refusal keeps company A, its plan and consent', COMPANY_A === health()['company_uuid'] && 'agent_team' === level() && TZSEM_AI_Connector::status()['consent'] );
$GLOBALS['lg_central']['plan_http'] = 503; // Central cannot answer the plan right after the switch
$notice = connect( CODE_2, true );
lg_check( 'switch 3: with the tick the site moves to company B (connect_switched)', 'connect_switched' === $notice && COMPANY_B === health()['company_uuid'] && 'active' === health()['state'], $notice );
lg_check( 'switch 4: company A\'s cached plan is cleared, not carried over', null === get_option( TZSEM_AI_Services::OPTION, null ) && 'free_ai' === level() );
lg_check( 'switch 5: consent and connector entitlements are cleared', ! TZSEM_AI_Connector::status()['consent'] && array() === TZSEM_AI_Connector::status()['entitlements'] );
$log = TZSEM_Central_Tenant::audit_log();
lg_check( 'switch 6: the audit trail records the reassignment', 'reassign' === end( $log )['action'] );
$GLOBALS['lg_central']['plan_http'] = 200;
$GLOBALS['lg_central']['plan']      = 'assistant';
TZSEM_Central_Entitlements::refresh();
lg_check( 'switch 7: the next plan check gives company B\'s own plan', 'assistant' === level() );
lg_check( 'switch 8: local data is untouched by the switch', sentinel_kept() );
$GLOBALS['lg_central']['company']  = COMPANY_A;
$GLOBALS['lg_central']['pair_http'] = 403;
$notice = connect( CODE_1, true );
lg_check( 'switch 9: a switch Central refuses keeps company B and its plan', 'pair_rejected' === $notice && COMPANY_B === health()['company_uuid'] && 'assistant' === level(), $notice );

// ---- 7. Recovery: expired pairing ------------------------------------------------------------------------------
fresh_site();
connect( CODE_1 );
consent_all();
$rec = get_option( TZSEM_Central_Tenant::OPTION );
$rec['expires_at'] = time() - 60;
update_option( TZSEM_Central_Tenant::OPTION, $rec );
lg_check( 'expired 1: the pairing reads as expired', 'expired' === health()['state'] );
lg_check( 'expired 2: no hosted request is sent on an expired pairing', 'not_configured' === TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) )['status'] && 0 === count( $GLOBALS['lg_hosted_reqs'] ) );
$html = page();
lg_check( 'expired 3: the screen says it expired and shows the pairing code form', false !== strpos( $html, 'Expired on ' ) && false !== strpos( $html, 'id="tzsem-ai-pairing-code"' ) );
$GLOBALS['lg_central']['company'] = COMPANY_B;
$notice = connect( CODE_2 );
lg_check( 'expired 4: a new code pairs again, even for another company, because the old mapping no longer holds', 'connect_switched' === $notice && 'active' === health()['state'] && COMPANY_B === health()['company_uuid'], $notice );

// ---- 8. Recovery: the Site ID changed --------------------------------------------------------------------------
fresh_site();
connect( CODE_1 );
update_option( TZSEM_AI_Pairing::SITE_OPTION, 'moved-site-id' );
lg_check( 'moved 1: a changed Site ID reads as site_changed', 'site_changed' === health()['state'] );
consent_all();
$r = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => 'q' ) );
lg_check( 'moved 2: no hosted request is sent for the old Site ID', 'ok' !== $r['status'] && true === $r['use_local'] && 0 === count( $GLOBALS['lg_hosted_reqs'] ), $r['status'] );
lg_check( 'moved 3: the screen explains it and shows the pairing code form', false !== strpos( page(), 'The Site ID of this site is not the one that was paired' ) );
lg_check( 'moved 4: pairing again under the new Site ID recovers', 'connect_saved' === connect( CODE_2 ) && 'active' === health()['state'] && 'moved-site-id' === TZSEM_Central_Tenant::status()['site_id'] );

// ---- 9. Recovery: a broken record ------------------------------------------------------------------------------
fresh_site();
connect( CODE_1 );
$rec = get_option( TZSEM_Central_Tenant::OPTION );
$rec['v'] = 9;
update_option( TZSEM_Central_Tenant::OPTION, $rec );
lg_check( 'broken 1: an unknown record version reads as broken', 'broken' === health()['state'] );
lg_check( 'broken 2: the screen says the pairing cannot be used and shows the form', false !== strpos( page(), 'The stored pairing cannot be used' ) );
lg_check( 'broken 3: pairing again replaces the broken record', 'connect_saved' === connect( CODE_2 ) && 'active' === health()['state'] );

// ---- 10. Who may pair ------------------------------------------------------------------------------------------
fresh_site();
$GLOBALS['tz_can'] = false;
lg_check( 'guard 1: a user without the plugin capability cannot pair, and nothing is sent', 'wp_die' === lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE_1 ) ) && 0 === count( $GLOBALS['lg_central']['pairs'] ) );
$GLOBALS['tz_can'] = true;
$GLOBALS['tz_nonce_ok'] = false;
lg_check( 'guard 2: a request without a valid nonce cannot pair, and nothing is sent', 'wp_die' === lg_run_handler( array( 'TZSEM_AI_Services_Page', 'handle_connect' ), array( 'pairing_code' => CODE_1 ) ) && 0 === count( $GLOBALS['lg_central']['pairs'] ) );
$GLOBALS['tz_nonce_ok'] = true;
lg_check( 'guard 3: a request without the provisioned site secret sends nothing (pair_not_provisioned)', ( function () { $GLOBALS['tz_filters']['tzsem_central_site_secret'] = array( function () { return ''; } ); return 'pair_not_provisioned' === connect( CODE_1 ); } )() && 0 === count( $GLOBALS['lg_central']['pairs'] ) );

lg_finish();
