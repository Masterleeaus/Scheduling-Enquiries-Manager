<?php
/**
 * Paid plans carry no phone, voice or missed-call automation (issue #583, plugin side).
 *
 * Plugin-origin Assistant and Team plans exclude phone, voice reception and missed-call automation. This checks every
 * boundary where the plugin could hand such work to Titan Zero: the hosted feature registry and its scopes, the hosted
 * connector capabilities, the Team roles the workspace may start, and the paid levels in the capability catalogue.
 * It also checks the Team roles against a copy of Titan Zero's FRONT_DESK_TEAM_ROLES
 * (server/infrastructure/front-desk/paid-command.ts) taken at Titan Zero commit e49e4c0c on 23 December 2026. This repo
 * cannot read Titan Zero in CI, so it is a snapshot: change both together. Issue #586 (the seven-role cleaning Team)
 * replaces this list; whoever lands #586 updates the copy here at the same time. Pure PHP, no WordPress, no network.
 *   php tests/contract/paid-no-voice-boundary-tests.php
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
if ( ! function_exists( '__' ) ) { function __( $s ) { return $s; } }
if ( ! function_exists( 'add_action' ) ) { function add_action() { return true; } }
if ( ! function_exists( 'add_filter' ) ) { function add_filter() { return true; } }
if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $tag, $value ) { return $value; } }
$GLOBALS['nv_opts'] = array();
if ( ! function_exists( 'get_option' ) ) { function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['nv_opts'] ) ? $GLOBALS['nv_opts'][ $k ] : $d; } }
if ( ! function_exists( 'add_option' ) ) { function add_option( $k, $v = '' ) { if ( array_key_exists( $k, $GLOBALS['nv_opts'] ) ) { return false; } $GLOBALS['nv_opts'][ $k ] = $v; return true; } }
if ( ! function_exists( 'update_option' ) ) { function update_option( $k, $v ) { $GLOBALS['nv_opts'][ $k ] = $v; return true; } }
if ( ! function_exists( 'delete_option' ) ) { function delete_option( $k ) { unset( $GLOBALS['nv_opts'][ $k ] ); return true; } }

$root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager';
require_once $root . '/includes/class-tzsem-ai-connector.php';
require_once $root . '/includes/class-tzsem-hosted-ai-connector.php';
require_once $root . '/includes/class-tzsem-paid-ai-workspace.php';

$pass = 0; $fail = 0;
function nv_check( $name, $ok, $detail = '' ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name" . ( '' !== $detail ? " -- $detail" : '' ) . "\n"; }
}
/** Words that name phone, voice or missed-call work. 'callback' is matched on its own below. */
function nv_voice( $value ) {
	return 1 === preg_match( '/(voice|phone|telephon|missed[_. -]?call|\bcall\b|calls\b|caller|ivr|dial|sms|twilio|whatsapp)/i', (string) $value );
}

// 1. Hosted feature registry: names and scopes.
$features = TZSEM_AI_Connector::features();
$bad = array();
foreach ( $features as $name => $def ) {
	if ( nv_voice( $name ) ) { $bad[] = $name; }
	foreach ( (array) ( $def['scopes'] ?? array() ) as $scope ) { if ( nv_voice( $scope ) ) { $bad[] = $name . ':' . $scope; } }
}
nv_check( 'U1 no hosted feature or scope names phone, voice, missed-call or a message channel', array() === $bad, implode( ',', $bad ) );
nv_check( 'U2 the hosted feature list is the six reviewed features', array( 'faq.answer', 'faq.embed_query', 'faq.suggest_batch', 'insight.monthly', 'assistant.turn', 'agent.run' ) === array_keys( $features ), implode( ',', array_keys( $features ) ) );

// 2. Legacy hosted connector capabilities.
nv_check( 'U3 the hosted connector offers only free_ai, assistant and agent_team', array( 'free_ai', 'assistant', 'agent_team' ) === TZSEM_Hosted_AI_Connector::CAPABILITIES );

// 3. Team roles the workspace may start.
$roles = TZSEM_Paid_AI_Workspace::ROLES;
// The one role whose name says "callback" is checked by what it does, not by its name. In Titan Zero (commit e49e4c0c,
// server/workforce/catalogue/roles/front-desk-callback-follow-up.ts) it only raises a staff task for a person to make
// the call and drafts written follow-ups: channels web, chat and email; tools booking_requests.list, clients.get,
// customer_messages.draft and staff_tasks.create; its prompt says never to phone, text or email anyone. The exemption
// covers that exact id and label only. If that role gains a calling tool or channel, remove it from this list.
$written_only = array( 'front-desk-callback-follow-up' => 'Callback and follow-up' );
$bad = array();
foreach ( $roles as $id => $label ) {
	if ( isset( $written_only[ $id ] ) && $written_only[ $id ] === $label ) { continue; }
	if ( nv_voice( $id . ' ' . $label ) ) { $bad[] = $id; }
}
nv_check( 'U4 no Team role takes calls or runs voice or missed-call work', array() === $bad, implode( ',', $bad ) );
$tz_roles = array( 'front-desk-enquiry-reception', 'front-desk-booking-coordinator', 'front-desk-callback-follow-up', 'front-desk-quote-intake', 'front-desk-supervisor' );
nv_check( 'U5 the Team roles match the copy of Titan Zero FRONT_DESK_TEAM_ROLES taken at e49e4c0c (23 Dec 2026; #586 replaces it)', $tz_roles === array_keys( $roles ), implode( ',', array_keys( $roles ) ) );

// 4. Capability catalogue: paid levels list no phone, voice or missed-call service, and Team says so.
$cat = json_decode( (string) file_get_contents( $root . '/data/ai-services/capabilities-v1.json' ), true );
$bad = array();
foreach ( array( 'assistant', 'agent_team' ) as $level ) {
	foreach ( (array) ( $cat['levels'][ $level ]['remote_services'] ?? array() ) as $service ) { if ( nv_voice( $service ) ) { $bad[] = $level . ':' . $service; } }
}
nv_check( 'U6 no paid level lists a phone, voice or missed-call service', is_array( $cat ) && array() === $bad, implode( ',', $bad ) );
nv_check( 'U7 the Team disclosure says plugin-origin phone, voice and missed-call automation is excluded', false !== stripos( (string) ( $cat['levels']['agent_team']['disclosure'] ?? '' ), 'phone, voice' ) );

// 5. An unknown voice feature is refused before any configuration is read.
nv_check( 'U8 a voice feature name is refused as not allowed', 'feature_not_allowed' === ( TZSEM_AI_Connector::request( 'voice.answer', array() )['status'] ?? '' ) );

echo "\n$pass passed, $fail failed\n";
exit( 0 === $fail ? 0 : 1 );
