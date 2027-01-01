<?php
/** Paid workspace boundary regression: fake signed connector, no provider or network. */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['owner'] = true;
$GLOBALS['pin'] = 'site-test';
$GLOBALS['level'] = 'agent_team';
$GLOBALS['calls'] = array();
$GLOBALS['reply'] = array();
$GLOBALS['revoke'] = false;
function current_user_can( $cap ) { return $GLOBALS['owner']; }
$GLOBALS['user'] = 17;
$GLOBALS['options'] = array( 'plan' => array( 'source' => 'central', 'contract' => 'tzfd-entitlements/1', 'plan_level' => 'agent_team' ) );
$GLOBALS['verified_paid'] = true;
function get_current_user_id() { return $GLOBALS['user']; }
function get_option( $key, $default = false ) {
    if ( 'signed_pin' === $key ) { return $GLOBALS['pin']; }
    return $GLOBALS['options'][$key] ?? $default;
}
function wp_json_encode( $value ) { return json_encode( $value ); }
function __( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = '' ) { return esc_html( $text ); }
function esc_url( $url ) { return esc_html( $url ); }
function admin_url( $path ) { return 'https://example.test/wp-admin/' . $path; }
final class Recovery_Test_DB {
    public $options = 'wp_options';
    public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
    public function get_var( $query ) { return $GLOBALS['options'][$query[1][0]] ?? null; }
    public function query( $query ) {
        list( $sql, $args ) = $query;
        if ( 0 === strpos( $sql, 'INSERT IGNORE' ) ) {
            if ( array_key_exists( $args[0], $GLOBALS['options'] ) ) { return 0; }
            $GLOBALS['options'][$args[0]] = $args[1]; return 1;
        }
        if ( 0 === strpos( $sql, 'UPDATE' ) ) {
            if ( ( $GLOBALS['options'][$args[1]] ?? null ) !== $args[2] ) { return 0; }
            $GLOBALS['options'][$args[1]] = $args[0]; return 1;
        }
        if ( 0 === strpos( $sql, 'DELETE' ) ) {
            if ( ( $GLOBALS['options'][$args[0]] ?? null ) !== $args[1] ) { return 0; }
            unset( $GLOBALS['options'][$args[0]] ); return 1;
        }
        return false;
    }
}
$GLOBALS['wpdb'] = new Recovery_Test_DB();
final class TZSEM_Local_Business { public static function id() { return 1; } }
final class TZSEM_AI_Pairing { public static function current_site_id() { return 'site-test'; } }
final class TZSEM_Central_Entitlements { const SIGNATURE_OPTION = 'signed_pin'; public static function verified_paid_payload( $payload ) { return ! empty( $GLOBALS['verified_paid'] ) && is_array( $payload ) && 'central' === ( $payload['source'] ?? null ) && 'tzfd-entitlements/1' === ( $payload['contract'] ?? null ); } }
final class TZSEM_Central_Tenant {
    const OPERATION_HOSTED = 'hosted.request';
    public static function resolve( $site, $op ) {
        if ( ! empty( $GLOBALS['no_company'] ) ) { return array( 'ok' => false ); }
        return array( 'ok' => true, 'company_uuid' => '00000000-0000-4000-8000-000000000001' );
    }
}
final class TZSEM_AI_Services {
    const OPTION = 'plan';
    public static function resolve( $data, $company ) {
        return array( 'assistant' => in_array( $GLOBALS['level'], array( 'assistant', 'agent_team' ), true ), 'agent_team' => 'agent_team' === $GLOBALS['level'], 'reason' => $GLOBALS['plan_reason'] ?? 'active' );
    }
}
final class TZSEM_AI_Connector {
    public static function status() {
        return array_merge( array( 'site_id' => 'site-test', 'enabled' => true, 'consent' => true, 'scopes' => array( 'faq.read', 'customer.read', 'booking.read', 'booking.write' ) ), $GLOBALS['status_override'] ?? array() );
    }
    public static function request( $feature, $payload ) {
        $GLOBALS['calls'][] = array( $feature, $payload );
        if ( $GLOBALS['revoke'] ) { $GLOBALS['pin'] = ''; }
        return $GLOBALS['reply'];
    }
}
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-paid-ai-workspace.php';
$failed = 0;
function paid_check( $condition, $message ) { global $failed; if ( ! $condition ) { $failed++; } echo ( $condition ? 'PASS ' : 'FAIL ' ) . $message . PHP_EOL; }
$req = '00000000-0000-4000-8000-000000000011';
$run = '00000000-0000-4000-8000-000000000012';
$GLOBALS['reply'] = array( 'ok' => true, 'data' => array( 'kind' => 'draft', 'text' => 'Review this draft', 'run_id' => $run ) );
$r = TZSEM_Paid_AI_Workspace::submit( 'draft', $req, 'Draft a service policy' );
paid_check( ! empty( $r['ok'] ) && 'draft' === $r['kind'], 'Assistant uses validated draft result' );
paid_check( array( 'assistant.turn', array( 'operation' => 'draft', 'request_id' => $req, 'text' => 'Draft a service policy' ) ) === $GLOBALS['calls'][0], 'exact signed draft schema, no actor or company override' );
$GLOBALS['level'] = 'assistant';
$r = TZSEM_Paid_AI_Workspace::submit( 'start', $req, 'Internal review', 'front-desk-enquiry-reception' );
paid_check( empty( $r['ok'] ) && 1 === count( $GLOBALS['calls'] ), 'Assistant tier cannot start Team' );
$GLOBALS['level'] = 'agent_team';
$GLOBALS['owner'] = false;
paid_check( empty( TZSEM_Paid_AI_Workspace::submit( 'draft', $req, 'Draft a service policy' )['ok'] ), 'non-owner denied' );
$GLOBALS['owner'] = true;
$GLOBALS['pin'] = '';
paid_check( empty( TZSEM_Paid_AI_Workspace::submit( 'draft', $req, 'Draft a service policy' )['ok'] ), 'unsigned plan denied' );
$GLOBALS['pin'] = 'site-test';
foreach ( array( 'Email a@example.test', 'Call 0412 345 678', 'Read https://example.test', '', str_repeat( 'a', 1001 ) ) as $private ) {
    paid_check( empty( TZSEM_Paid_AI_Workspace::submit( 'draft', $req, $private )['ok'] ), 'invalid/contact-like input denied' );
}
paid_check( empty( TZSEM_Paid_AI_Workspace::submit( 'start', $req, 'Internal review', 'owner' )['ok'] ) && 1 === count( $GLOBALS['calls'] ), 'unrecognised role and all refused calls stay local' );
$GLOBALS['reply'] = array( 'ok' => true, 'data' => array( 'kind' => 'run', 'state' => 'queued', 'run_id' => $run ) );
$r = TZSEM_Paid_AI_Workspace::submit( 'start', $req, 'Internal review', 'front-desk-enquiry-reception' );
paid_check( ! empty( $r['ok'] ) && 'queued' === $r['state'] && 'agent.run' === $GLOBALS['calls'][1][0], 'Team start yields server run state' );
$r = TZSEM_Paid_AI_Workspace::submit( 'lookup', $req );
paid_check( ! empty( $r['ok'] ) && array( 'operation' => 'status', 'request_id' => $req ) === $GLOBALS['calls'][2][1], 'unknown outcome lookup never starts another run' );
$r = TZSEM_Paid_AI_Workspace::submit( 'status', '', '', '', $run );
paid_check( ! empty( $r['ok'] ) && array( 'operation' => 'status', 'run_id' => $run ) === $GLOBALS['calls'][3][1], 'existing run status uses only run id' );
$GLOBALS['reply']['data']['run_id'] = $req;
paid_check( empty( TZSEM_Paid_AI_Workspace::submit( 'status', '', '', '', $run )['ok'] ), 'mismatched run id refused' );
$GLOBALS['reply']['data']['run_id'] = $run;
$GLOBALS['revoke'] = true;
paid_check( empty( TZSEM_Paid_AI_Workspace::submit( 'status', '', '', '', $run )['ok'] ), 'withdrawn signed context discards result' );
// A lost reply must remain discoverable across fresh page loads without a repeated start.
$GLOBALS['pin'] = 'site-test';
$GLOBALS['revoke'] = false;
$GLOBALS['reply'] = array( 'ok' => false );
$before = count( $GLOBALS['calls'] );
$r = TZSEM_Paid_AI_Workspace::start_tracked( $req, 'Review internal process', 'front-desk-enquiry-reception' );
paid_check( empty( $r['ok'] ) && $before + 1 === count( $GLOBALS['calls'] ), 'one unconfirmed start was sent' );
$saved = TZSEM_Paid_AI_Workspace::recent_team_request();
paid_check( $req === $saved['request_id'] && '' === $saved['run_id'] && 32 === strlen( $saved['token'] ), 'original opaque reference survives lost reply and subsequent read' );
paid_check( false === strpos( serialize( $GLOBALS['options'] ), 'Review internal process' ), 'journal stores no prompt' );
$r = TZSEM_Paid_AI_Workspace::start_tracked( $req, 'Review internal process', 'front-desk-enquiry-reception' );
paid_check( 'recovery_required' === $r['status'] && $before + 1 === count( $GLOBALS['calls'] ), 'repeat POST never resends start' );
$r = TZSEM_Paid_AI_Workspace::start_tracked( $run, 'Another task', 'front-desk-enquiry-reception' );
paid_check( 'recovery_required' === $r['status'] && $before + 1 === count( $GLOBALS['calls'] ), 'new request cannot overwrite unresolved reference' );
$GLOBALS['user'] = 18;
paid_check( null === TZSEM_Paid_AI_Workspace::recent_team_request(), 'different administrator cannot see reference' );
$GLOBALS['user'] = 17;
$GLOBALS['pin'] = '';
paid_check( null === TZSEM_Paid_AI_Workspace::recent_team_request(), 'withdrawn signed plan hides reference' );
$GLOBALS['pin'] = 'site-test';
$GLOBALS['reply'] = array( 'ok' => true, 'data' => array( 'kind' => 'run', 'state' => 'queued', 'run_id' => $run ) );
$r = TZSEM_Paid_AI_Workspace::lookup_tracked( $req );
paid_check( ! empty( $r['ok'] ) && array( 'operation' => 'status', 'request_id' => $req ) === $GLOBALS['calls'][$before + 1][1], 'recovery is lookup only' );
$confirmed = TZSEM_Paid_AI_Workspace::recent_team_request();
paid_check( $req === $confirmed['request_id'] && $run === $confirmed['run_id'] && $saved['token'] === $confirmed['token'], 'confirmed run id survives reload' );
paid_check( ! TZSEM_Paid_AI_Workspace::clear_recovery( $run, $saved['token'] ), 'unrelated id cannot clear saved reference' );
paid_check( TZSEM_Paid_AI_Workspace::clear_recovery( $req, $saved['token'] ) && null === TZSEM_Paid_AI_Workspace::recent_team_request(), 'explicit matching acknowledgement clears local reference only' );
$GLOBALS['reply'] = array( 'ok' => false );
TZSEM_Paid_AI_Workspace::start_tracked( $req, 'A new intentional request', 'front-desk-enquiry-reception' );
$replacement = TZSEM_Paid_AI_Workspace::recent_team_request();
paid_check( $saved['token'] !== $replacement['token'] && ! TZSEM_Paid_AI_Workspace::clear_recovery( $req, $saved['token'] ), 'old acknowledgement cannot clear replacement even with same request id' );
paid_check( $replacement === TZSEM_Paid_AI_Workspace::recent_team_request(), 'replacement remains intact' );
TZSEM_Paid_AI_Workspace::clear_recovery( $req, $replacement['token'] );

// #585: a draft may name the knowledge documents it used. Only a short id and a plain title are kept.
$GLOBALS['pin'] = 'site-test';
$GLOBALS['revoke'] = false;
$draft = function ( $sources ) use ( $run ) {
    $data = array( 'kind' => 'draft', 'text' => 'Use a pH-neutral cleaner on stone benches.', 'run_id' => $run );
    if ( null !== $sources ) { $data['sources'] = $sources; }
    $GLOBALS['reply'] = array( 'ok' => true, 'data' => $data );
    return TZSEM_Paid_AI_Workspace::submit( 'draft', '00000000-0000-4000-8000-000000000021', 'How do I clean a stone bench?' );
};
$r = $draft( null );
paid_check( ! empty( $r['ok'] ) && array() === $r['sources'], 'draft without sources key still works, with no sources' );
$r = $draft( array( array( 'id' => 'stone-care.v2', 'title' => 'Stone and marble care' ), array( 'id' => 'chem-safety', 'title' => 'Chemical safety basics' ) ) );
paid_check( ! empty( $r['ok'] ) && array( 'stone-care.v2' => 'Stone and marble care', 'chem-safety' => 'Chemical safety basics' ) === $r['sources'], 'valid sources are kept as id and title' );
$r = $draft( array( array( 'title' => 'Stone and marble care', 'id' => 'stone-care.v2' ) ) );
paid_check( ! empty( $r['ok'] ) && array( 'stone-care.v2' => 'Stone and marble care' ) === $r['sources'], 'valid sources do not depend on JSON property order' );
$bad = array(
    'empty list' => array(),
    'not a list' => 'stone-care',
    'keyed map' => array( 'a' => array( 'id' => 'a', 'title' => 'A' ) ),
    'url in title' => array( array( 'id' => 'a', 'title' => 'See https://example.test' ) ),
    'markup in title' => array( array( 'id' => 'a', 'title' => '<b>Stone</b>' ) ),
    'empty title' => array( array( 'id' => 'a', 'title' => '  ' ) ),
    'long title' => array( array( 'id' => 'a', 'title' => str_repeat( 'a', 121 ) ) ),
    'bad id' => array( array( 'id' => '../etc', 'title' => 'Stone' ) ),
    'extra field' => array( array( 'title' => 'Stone', 'id' => 'a', 'text' => 'Full document text' ) ),
    'duplicate id' => array( array( 'id' => 'a', 'title' => 'One' ), array( 'id' => 'a', 'title' => 'Two' ) ),
    'too many' => array_map( function ( $i ) { return array( 'id' => 'd' . $i, 'title' => 'Doc ' . $i ); }, range( 1, 6 ) ),
);
foreach ( $bad as $label => $sources ) {
    $r = $draft( $sources );
    paid_check( empty( $r['ok'] ) && 'invalid_response' === $r['status'] && ! isset( $r['text'] ), 'malformed sources refuse the whole draft: ' . $label );
}

// #563: honest availability after downgrade, revocation, consent withdrawal or a lost grant.
function paid_status( $feature ) { return TZSEM_Paid_AI_Workspace::availability( $feature )['status']; }
$GLOBALS['level'] = 'agent_team';
$GLOBALS['verified_paid'] = false;
$GLOBALS['options']['plan'] = array( 'source' => 'legacy', 'contract' => 'tzfd-entitlements/0', 'plan_level' => 'agent_team', 'state' => 'active' );
$before_unverified = count( $GLOBALS['calls'] );
paid_check( 'plan_unverified' === paid_status( 'assistant.turn' ) && null === TZSEM_Paid_AI_Workspace::context( 'assistant.turn' ), 'an unverified paid cache has no Assistant context' );
paid_check( 'plan_unverified' === paid_status( 'agent.run' ) && null === TZSEM_Paid_AI_Workspace::context( 'agent.run' ), 'an unverified paid cache has no Team context' );
$unverified_draft = TZSEM_Paid_AI_Workspace::submit( 'draft', $req, 'Draft a service policy' );
$unverified_team = TZSEM_Paid_AI_Workspace::submit( 'start', $req, 'Internal review', 'front-desk-enquiry-reception' );
paid_check( empty( $unverified_draft['ok'] ) && empty( $unverified_team['ok'] ) && $before_unverified === count( $GLOBALS['calls'] ), 'unverified paid cache cannot send either paid request' );
$GLOBALS['verified_paid'] = true;
$GLOBALS['options']['plan'] = array( 'source' => 'central', 'contract' => 'tzfd-entitlements/1', 'plan_level' => 'agent_team' );
function paid_notice( $assistant, $team ) {
    $m = new ReflectionMethod( 'TZSEM_Paid_AI_Workspace', 'render_availability' );
    $m->setAccessible( true );
    ob_start(); $m->invoke( null, $assistant, $team ); return ob_get_clean();
}
paid_check( 'available' === paid_status( 'agent.run' ) && null !== TZSEM_Paid_AI_Workspace::context( 'agent.run' ), 'fully entitled Team is available with a context' );
paid_check( 'Site prerequisites met; Titan Zero must authorize each request.' === TZSEM_Paid_AI_Workspace::status_text( 'assistant.turn', 'available' ), 'Assistant readiness describes site prerequisites without promising remote execution' );
$cases = array(
    array( 'owner', false, 'no_permission' ),
    array( 'status_override', array( 'enabled' => false ), 'not_connected' ),
    array( 'status_override', array( 'site_id' => 'other-site' ), 'not_connected' ),
    array( 'status_override', array( 'consent' => false ), 'consent_required' ),
    array( 'pin', '', 'plan_unverified' ),
    array( 'status_override', array( 'scopes' => array( 'faq.read', 'customer.read' ) ), 'scope_missing' ),
    array( 'level', 'assistant', 'plan_excludes' ),
    array( 'no_company', true, 'company_unresolved' ),
);
$saved_globals = array( 'owner' => true, 'status_override' => array(), 'pin' => 'site-test', 'level' => 'agent_team', 'no_company' => false );
$texts = array();
foreach ( $cases as $case ) {
    $GLOBALS[ $case[0] ] = $case[1];
    $status = paid_status( 'agent.run' );
    paid_check( $case[2] === $status && null === TZSEM_Paid_AI_Workspace::context( 'agent.run' ), 'Team reports ' . $case[2] . ' and has no context' );
    $text = TZSEM_Paid_AI_Workspace::status_text( 'agent.run', $status );
    $texts[ $status ] = $text;
    paid_check( '' !== $text && 0 === preg_match( '~\$|https?://|secret~i', $text ), $case[2] . ' text names no price, address or secret' );
    $GLOBALS[ $case[0] ] = $saved_globals[ $case[0] ];
}
paid_check( count( array_unique( $texts ) ) === count( $texts ), 'each unmet requirement has its own wording' );
foreach ( array( 'not_connected', 'consent_required', 'plan_unverified', 'scope_missing', 'company_unresolved' ) as $recovery ) {
    paid_check( false !== strpos( $texts[ $recovery ], 'in Intelligence.' ), 'recovery points to the current Intelligence menu: ' . $recovery );
}
// A valid site pin may outlive the cached plan; the recovery message must not call it a current plan.
$GLOBALS['level'] = 'free_ai';
foreach ( array( 'cache_expired' => 'plan_unverified', 'revoked' => 'plan_inactive', 'company_mismatch' => 'company_unresolved' ) as $reason => $expected ) {
    $GLOBALS['plan_reason'] = $reason;
    paid_check( $expected === paid_status( 'agent.run' ) && null === TZSEM_Paid_AI_Workspace::context( 'agent.run' ), 'pinned Team plan reports ' . $reason . ' without granting context' );
}
$GLOBALS['level'] = 'assistant';
$GLOBALS['plan_reason'] = 'paused_agents';
paid_check( 'available' === paid_status( 'assistant.turn' ) && 'team_paused' === paid_status( 'agent.run' ) && null === TZSEM_Paid_AI_Workspace::context( 'agent.run' ), 'Team pause does not deny allowed Assistant access or permit a Team context' );
paid_check( false !== strpos( TZSEM_Paid_AI_Workspace::status_text( 'agent.run', 'team_paused' ), 'paused' ), 'Team pause gives separate recovery guidance' );
$GLOBALS['level'] = 'free_ai';
foreach ( array( 'revoked', 'expired', 'over_budget', 'paused_agents', 'grace_inactive', 'cache_expired' ) as $reason ) {
    $GLOBALS['plan_reason'] = $reason;
    $assistant_status = paid_status( 'assistant.turn' );
    $team_status = paid_status( 'agent.run' );
    paid_check( 'plan_excludes' !== $assistant_status && 'plan_excludes' !== $team_status && false === strpos( paid_notice( $assistant_status, $team_status ), 'Review hosted capability levels' ), 'no upsell when the plan is ' . $reason );
    foreach ( array( 'quote_request', 'booking_followup' ) as $surface ) {
        $link = TZSEM_Paid_AI_Workspace::contextual_hosted_link( $surface );
        paid_check( false !== strpos( $link, 'Review hosted service status in Intelligence' ) && false === strpos( $link, 'Review hosted capability levels' ), $surface . ' offers recovery rather than upgrade for ' . $reason );
    }
}
unset( $GLOBALS['plan_reason'] );
$GLOBALS['level'] = 'assistant';
paid_check( 'available' === paid_status( 'assistant.turn' ) && 'plan_excludes' === paid_status( 'agent.run' ), 'Assistant-only plan keeps Assistant and reports Team as not included' );
$GLOBALS['level'] = 'agent_team';
paid_check( 'unsupported' === paid_status( 'shell.exec' ), 'unknown feature is unsupported' );
$html = paid_notice( 'available', 'plan_excludes' );
paid_check( false !== strpos( $html, 'does not include Agent Teams' ) && false === strpos( $html, 'Assistant:' ) && false !== strpos( $html, 'does not cancel Team work already started' ), 'downgrade to Assistant names Team only and says earlier runs are not cancelled' );
$html = paid_notice( 'consent_required', 'consent_required' );
paid_check( 1 === substr_count( $html, 'tzsem-ai-availability' ) && false !== strpos( $html, 'Assistant and Agent Teams:' ), 'shared reason is shown once for both services' );
$html = paid_notice( 'plan_excludes', 'plan_excludes' );
paid_check( 1 === substr_count( $html, 'tzsem-ai-availability' ) && false !== strpos( $html, 'does not include the Assistant or Agent Teams' ), 'plan with neither service says so in one line' );
paid_check( 1 === substr_count( $html, 'Review hosted capability levels' ), 'both excluded has one comparison link' );
paid_check( false === strpos( paid_notice( 'consent_required', 'consent_required' ), 'Review hosted capability levels' ), 'permission recovery does not upsell' );
$GLOBALS['owner'] = false;
paid_check( false === strpos( paid_notice( 'plan_excludes', 'plan_excludes' ), 'Review hosted capability levels' ), 'non-owner cannot see comparison upsell' );
$GLOBALS['owner'] = true;
paid_check( '' === paid_notice( 'available', 'available' ), 'nothing extra when both services are ready' );
$GLOBALS['level'] = 'assistant';
$before = count( $GLOBALS['calls'] );
$html = TZSEM_Paid_AI_Workspace::contextual_hosted_link( 'quote_request' );
paid_check( 1 === substr_count( $html, '<a ' ) && false !== strpos( $html, 'Open hosted quote assistance' ) && false === strpos( $html, 'site-test' ), 'paid quote context has a single local link with no site identifier' );
$GLOBALS['level'] = 'free_ai';
$html = TZSEM_Paid_AI_Workspace::contextual_hosted_link( 'quote_request' );
paid_check( false !== strpos( $html, 'Local quote requests remain free' ) && false !== strpos( $html, 'Review hosted capability levels' ), 'verified Free comparison explicitly preserves quote requests' );
$GLOBALS['status_override'] = array( 'consent' => false );
$html = TZSEM_Paid_AI_Workspace::contextual_hosted_link( 'booking_followup' );
paid_check( false !== strpos( $html, 'Review hosted service status' ) && false === strpos( $html, 'Review hosted capability levels' ), 'consent loss directs recovery, not upgrade' );
unset( $GLOBALS['status_override'] );
$GLOBALS['owner'] = false;
paid_check( '' === TZSEM_Paid_AI_Workspace::contextual_hosted_link( 'quote_request' ), 'staff cannot see contextual upgrade' );
$GLOBALS['owner'] = true;
paid_check( '' === TZSEM_Paid_AI_Workspace::contextual_hosted_link( 'other' ) && $before === count( $GLOBALS['calls'] ), 'unknown surface denied and rendering never dispatches' );
exit( $failed ? 1 : 0 );
