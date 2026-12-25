<?php
/**
 * Standalone tests for the AI Services connector screen (TZSEM_AI_Services_Page, issues #4 and #261).
 * Run: php -l on the page file, then: php tests/unit/ai-services-admin-tests.php
 * No WordPress install and no network: option storage and WP escaping helpers are in-memory shims.
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['tz_opts'] = array();

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['tz_opts'] ) ? $GLOBALS['tz_opts'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['tz_opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['tz_opts'][ $k ] ); return true; }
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
function apply_filters( $tag, $value, ...$args ) {
    if ( isset( $GLOBALS['tz_filters'][ $tag ] ) ) { return call_user_func( $GLOBALS['tz_filters'][ $tag ], $value, ...$args ); }
    return array_key_exists( $tag, $GLOBALS['tz_filter_values'] ?? array() ) ? $GLOBALS['tz_filter_values'][ $tag ] : $value;
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { return true; }
function add_submenu_page( ...$args ) { return 'hook'; }
function add_option( $k, $v, $d = '', $autoload = null ) { if ( array_key_exists( $k, $GLOBALS['tz_opts'] ) ) { return false; } $GLOBALS['tz_opts'][ $k ] = $v; return true; }
$GLOBALS['tz_can']      = true; // Capability switch for the handler tests. Defaults to allowed.
$GLOBALS['tz_nonce_ok'] = true; // Nonce switch for the handler tests. Defaults to valid.
function current_user_can( $cap ) { return (bool) $GLOBALS['tz_can'] && ! in_array( $cap, $GLOBALS['tz_denied_caps'] ?? array(), true ); }
function check_admin_referer( $action = -1 ) { if ( ! $GLOBALS['tz_nonce_ok'] ) { throw new RuntimeException( 'wp_die' ); } return true; }
function wp_verify_nonce( $nonce, $action ) { return $GLOBALS['tz_nonce_ok'] && 'fixture-nonce' === $nonce && in_array( $action, array( 'tzsem_ai_connector_admin', 'tzsem_ai_services_local_downgrade' ), true ); }
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) { if ( $echo ) { echo ''; } return ''; }
function wp_unslash( $v ) { return $v; }
// Real WordPress exits after a redirect. The shim throws instead, so a handler's redirect URL can be read in a test.
function wp_safe_redirect( $u ) { throw new RuntimeException( 'redirect:' . $u ); }
function wp_die( $m = '', $t = 0 ) { throw new RuntimeException( 'wp_die' ); }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function menu_page_url( $slug, $display = true ) {
    $url = in_array( $slug, array( 'tz_sem_addons', 'tzsem-paid-ai-workspace' ), true )
        ? admin_url( 'admin.php?page=' . rawurlencode( $slug ) ) : '';
    if ( $display ) { echo esc_url( $url ); }
    return $url;
}
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function __( $s, $d = '' ) { return $s; }
function checked( $c, $cur = true, $echo = true ) { $r = $c ? " checked='checked'" : ''; if ( $echo ) { echo $r; } return $r; }

require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-central-tenant.php';
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-services-page.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-central-tenant.php';
$GLOBALS['tz_filter_values'] = array();

$GLOBALS['tz_fail'] = 0;
$GLOBALS['tz_pass'] = 0;
function check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['tz_pass']++; } else { $GLOBALS['tz_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

function render_page() {
    ob_start();
    TZSEM_AI_Services_Page::render();
    return ob_get_clean();
}

$P       = 'TZSEM_AI_Services_Page';
$allowed = TZSEM_AI_Connector::disclosure()['data_classes'];

// Scope normalisation: only disclosed scopes survive, duplicates collapse, non-strings drop.
$scopes = $P::normalise_scopes( array( $allowed[0], $allowed[0], 'root.everything', 42, null, array( 'x' ) ), $allowed );
check( 'scopes keep only disclosed values', $scopes === array( $allowed[0] ), json_encode( $scopes ) );
check( 'empty submission yields no scopes', array() === $P::normalise_scopes( array(), $allowed ) );
check( 'unknown-only submission yields no scopes', array() === $P::normalise_scopes( array( 'delete.all' ), $allowed ) );

// Retention: whole days 1..365 only.
check( 'retention accepts 30', 30 === $P::normalise_retention( '30' ) && 30 === $P::normalise_retention( 30 ) );
check( 'retention accepts bounds 1 and 365', 1 === $P::normalise_retention( '1' ) && 365 === $P::normalise_retention( '365' ) );
check( 'retention refuses 0, 366, negatives', false === $P::normalise_retention( '0' ) && false === $P::normalise_retention( '366' ) && false === $P::normalise_retention( '-5' ) );
check( 'retention refuses decimals, words and arrays', false === $P::normalise_retention( '3.5' ) && false === $P::normalise_retention( 'ten' ) && false === $P::normalise_retention( array( 3 ) ) );
check( 'retention refuses null and 1e2', false === $P::normalise_retention( null ) && false === $P::normalise_retention( '1e2' ) );

// Event rows: only four fields, bad rows skipped, latency clamped.
$rows = $P::event_rows( array(
    array( 'at' => 100, 'feature' => 'faq.answer', 'status' => 'ok', 'latency_ms' => 12, 'payload' => 'SECRET-BODY', 'secret' => 'SECRET-KEY' ),
    'not-an-array',
    array( 'at' => 101, 'feature' => 'agent.run', 'status' => 'offline', 'latency_ms' => -4 ),
) );
check( 'event rows skip non-array entries', 2 === count( $rows ) );
check( 'event rows keep only redacted fields', array( 'at', 'feature', 'status', 'latency_ms' ) === array_keys( $rows[0] ) );
check( 'event latency is never negative', 0 === $rows[1]['latency_ms'] );

// Usage and fair-use text comes from the descriptor (issue #372 item 3).
$usage_assistant = $P::usage_text( array( 'usage_model' => 'owner-set monthly company AI budget and per-request domain limits required for customer-funded AI (BYOK)' ) );
check( 'usage line keeps the owner budget requirement', 'Owner-set monthly company AI budget and per-request domain limits required for customer-funded AI (BYOK).' === $usage_assistant, $usage_assistant );
$usage_agent = $P::usage_text( array( 'usage_model' => 'owner-set monthly company AI budget and per-request domain limits required for customer-funded AI (BYOK); supported non-voice communications are customer-funded' ) );
check( 'usage line limits customer-funded communications to non-voice', false !== strpos( $usage_agent, 'non-voice communications are customer-funded' ) );
check( 'free level without usage model says no hosted usage', false !== strpos( $P::usage_text( array() ), 'No hosted usage' ) );
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'page renders usage requirements and owner budget policy', false !== strpos( $html, 'Usage requirements' ) && false !== strpos( $html, 'owner-set monthly company AI budget' ) );
check( 'free owner sees contextual plan comparison and optional canonical link', false !== strpos( $html, 'href="#tzsem-hosted-levels"' ) && false !== strpos( $html, 'id="tzsem-hosted-levels"' ) && 1 === substr_count( $html, 'Open Titan Zero to review plans and availability' ) && false === strpos( $html, 'Subscribe now' ) );
$GLOBALS['tz_denied_caps'] = array( 'manage_options' );
$staff_html = render_page();
check( 'local staff can read Intelligence but see no plan upsell or hosted link', false === strpos( $staff_html, 'Review hosted capability levels' ) && false === strpos( $staff_html, 'Open Titan Zero to review plans and availability' ) && false !== strpos( $staff_html, 'Smart Tasks' ) );
check( 'new plan confirmation and billing summary is owner-only', false === strpos( $staff_html, 'tzsem-plan-summary' ) && false !== strpos( $html, 'tzsem-plan-summary' ) );
unset( $GLOBALS['tz_denied_caps'] );
check( 'page does not offer SMS or voice pass-through', false === strpos( $html, 'SMS and voice are passed through at disclosed provider cost' ) );
check( 'owner sees working catalogue but no numeric price or checkout', false !== strpos( $html, 'Titan Zero working catalogue' ) && false !== strpos( $html, 'Free, Plus, Team and Enterprise are working catalogue names' ) && false !== strpos( $html, 'Standalone Free stays local' ) && false !== strpos( $html, 'Connected remote booking is separate' ) && false !== strpos( $html, 'One company subscription' ) && false !== strpos( $html, 'Exact features, prices and checkout are not approved or activated here' ) && false === strpos( $html, 'Planned subscription pricing (AUD)' ) && false === strpos( $html, 'BYOK / month' ) && false === strpos( $html, 'Managed AI / month' ) && 0 === preg_match( '/A\$(?:20|29|50|79|99|199|249)\b/', $html ) );
check( 'page shows owner budget policy without included AI allowances', false !== strpos( $html, 'Managed funding is intended only when approved and configured' ) && false !== strpos( $html, 'BYOK) requires explicit selection' ) && false !== strpos( $html, 'owner-set monthly company AI budget' ) && false !== strpos( $html, 'approved internal ceiling' ) && false !== strpos( $html, 'No AI calls or usage credits are included' ) );
check( 'staff see no target catalogue', false === strpos( $staff_html, 'Titan Zero working catalogue' ) && false === strpos( $staff_html, 'Free, Plus, Team and Enterprise are working catalogue names' ) );
$fresh = array( 'reason' => 'no_entitlement', 'assistant' => false, 'agent_team' => false );
$unpaired = array( 'state' => 'not_paired', 'ended_at' => 0 );
$unchecked = array( 'status' => '' );
check( 'fresh owner only may review canonical plans', $P::show_plan_information( true, $fresh, $unpaired, $unchecked, array() ) );
check( 'staff never sees discovery link', ! $P::show_plan_information( false, $fresh, $unpaired, $unchecked, array() ) );
check( 'prior owner disconnect history is not a new lead', ! $P::show_plan_information( true, $fresh, $unpaired, $unchecked, array( array( 'action' => 'disconnect' ) ) ) );
check( 'unknown pairing history is not a new lead', ! $P::show_plan_information( true, $fresh, $unpaired, $unchecked, 'invalid' ) );
foreach ( array( 'active', 'no_known_entitlement', 'paused_agents', 'grace', 'grace_inactive', 'cache_expired', 'revoked', 'cancelled', 'over_budget', 'budget_exhausted', 'failed_payment', 'invalid_company', 'company_mismatch', 'unsupported_schema', 'unknown_state' ) as $reason ) {
    $test_resolved = $fresh; $test_resolved['reason'] = $reason;
    check( 'no plan upsell for ' . $reason, ! $P::show_plan_information( true, $test_resolved, $unpaired, $unchecked, array() ) );
}
foreach ( array( 'active', 'expired', 'site_changed', 'no_hosted', 'broken', 'revoked' ) as $state ) {
    $test_health = $unpaired; $test_health['state'] = $state;
    check( 'no discovery link for pairing ' . $state, ! $P::show_plan_information( true, $fresh, $test_health, $unchecked, array() ) );
}
check( 'prior pairing end is not a new lead', ! $P::show_plan_information( true, $fresh, array( 'state' => 'not_paired', 'ended_at' => 100 ), $unchecked, array() ) );
foreach ( array( 'ok', 'offline', 'unauthenticated', 'unsigned_paid_refused', 'plan_failed', 'not_paired' ) as $status ) {
    check( 'historical plan check not upsell ' . $status, ! $P::show_plan_information( true, $fresh, $unpaired, array( 'status' => $status ), array() ) );
}

$cta_options = $GLOBALS['tz_opts'];
$GLOBALS['tz_opts'][ TZSEM_Central_Tenant::AUDIT_OPTION ] = array( array( 'action' => 'disconnect', 'company_uuid' => '00000000-0000-4000-8000-000000000001', 'at' => time() ) );
check( 'actual owner disconnect history suppresses discovery', false === strpos( render_page(), 'Open Titan Zero to review plans and availability' ) );
$GLOBALS['tz_opts'] = $cta_options;
$GLOBALS['tz_opts'][ TZSEM_Central_Tenant::ENDED_OPTION ] = array( 'reason' => 'revoked', 'at' => time() );
check( 'actual revoked prior pairing render does not upsell', false === strpos( render_page(), 'Open Titan Zero to review plans and availability' ) );
$GLOBALS['tz_opts'] = $cta_options;
foreach ( array( 'paused_agents', 'grace', 'revoked', 'over_budget', 'failed_payment' ) as $state ) {
    $GLOBALS['tz_opts'][ TZSEM_AI_Services::OPTION ] = array( 'schema_version' => 1, 'company_id' => 1, 'state' => $state, 'entitlements' => array( 'assistant' ), 'expires_at' => time() + 60 );
    check( 'actual render not upsell for ' . $state, false === strpos( render_page(), 'Open Titan Zero to review plans and availability' ) );
    $GLOBALS['tz_opts'] = $cta_options;
}
$GLOBALS['tz_opts'][ TZSEM_AI_Services::OPTION ] = array( 'schema_version' => 1, 'company_id' => 1, 'state' => 'active', 'entitlements' => array( 'assistant' ), 'expires_at' => time() - 1 );
$stale_html = render_page();
check( 'actual stale render does not upsell', false === strpos( $stale_html, 'Open Titan Zero to review plans and availability' ) );
check( 'site-local hosted AI off explicitly does not cancel company billing', false !== strpos( $stale_html, 'Turn off hosted AI on this site' ) && false !== strpos( $stale_html, 'It does not cancel your company subscription or change billing' ) && false === strpos( $stale_html, 'Switch this site to Free' ) );
$GLOBALS['tz_opts'] = $cta_options;

check( 'intelligence links use registered menu URLs', false !== strpos( $html, 'admin.php?page=tz_sem_addons' ) && false !== strpos( $html, 'Automation settings' ) );
check( 'intelligence omits an unregistered menu link', false === strpos( $html, 'FAQ gaps</a>' ) );

// Render: default state, no consent, no secret shown.
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'page shows no consent by default', false !== strpos( $html, 'None recorded' ) );
check( 'Free owner sees paid dependency for public Answer Box fallback', false !== strpos( $html, 'requires faq.read consent and a current signed Assistant or Team capability' ) && false !== strpos( $html, 'This setting alone does not enable hosted requests on Free.' ) );
check( 'page shows no hosted event rows by default', false !== strpos( $html, 'No hosted AI events recorded' ) );
check( 'consent boxes are unticked by default', false === strpos( $html, "checked='checked'" ) );

// Pair the site with a secret, grant one scope, log an event, then render again.
$secret = 'S3CRET-' . str_repeat( 'k', 40 );
TZSEM_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-a', $secret );
TZSEM_AI_Connector::grant_consent( array( $allowed[0] ) );
TZSEM_AI_Connector::set_entitlements( array( 'free_ai' ) );
$GLOBALS['tz_opts'][ TZSEM_AI_Connector::EVENT_OPTION ] = array( array( 'at' => time(), 'feature' => 'faq.answer', 'status' => 'ok', 'latency_ms' => 9 ) );
$html = render_page();
check( 'page shows granted scope after consent', false !== strpos( $html, 'Granted for: ' . htmlspecialchars( $allowed[0], ENT_QUOTES ) ) );
check( 'granted scope box is ticked', 1 === preg_match( '/value="' . preg_quote( htmlspecialchars( $allowed[0], ENT_QUOTES ), '/' ) . '"\s+checked=\'checked\'/', $html ) );
check( 'revoke control appears after consent', false !== strpos( $html, 'Revoke consent' ) );
check( 'event log row renders', false !== strpos( $html, 'faq.answer' ) && false !== strpos( $html, '>9<' ) );
check( 'provider secret is never rendered', false === strpos( $html, $secret ) && false === strpos( $html, 'S3CRET' ) );
check( 'endpoint is shown only as set or not set', false !== strpos( $html, 'Set' ) && false === strpos( $html, 'hosted.example.test' ) );

// Revocation clears consent for the screen as well.
TZSEM_AI_Connector::revoke_consent();
$html = render_page();
check( 'after revocation the screen shows no consent', false !== strpos( $html, 'None recorded' ) && false === strpos( $html, 'Revoke consent' ) );

// Connector-side retention accepts the page's values.
check( 'connector accepts retention set by the page', $P::normalise_retention( '45' ) === 45 && TZSEM_AI_Connector::set_retention_days( 45 ) && 45 === TZSEM_AI_Connector::retention_days() );

// Usage and funding terms (#372 item 3): every usage model in the descriptor is rendered on the page.
$desc_levels = TZSEM_AI_Services::descriptors()['levels'];
$html        = render_page();
check( 'usage section heading renders', false !== strpos( $html, 'Usage and funding terms' ) );
$activity_source = (string) file_get_contents( __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-services-page.php' );
check( 'legacy immutable reminder task identity is labeled accepted for sending, not delivered',
    false !== strpos( $activity_source, "'booking.reminder_delivered' => __( 'Reminders accepted for sending'" ) &&
    false !== strpos( $activity_source, 'recipient delivery is not confirmed' ) &&
    false === strpos( $activity_source, "'Reminders delivered'" ) );

check( 'assistant usage model renders', false !== strpos( $html, htmlspecialchars( $desc_levels['assistant']['usage_model'], ENT_QUOTES ) ) );
check( 'agent team usage model renders funding terms without a voice offer', false !== strpos( $html, htmlspecialchars( $desc_levels['agent_team']['usage_model'], ENT_QUOTES ) ) && false !== strpos( $html, 'non-voice communications are customer-funded' ) && false === strpos( $html, 'SMS and voice' ) );
check( 'free level shows no hosted usage model', false !== strpos( $html, 'No hosted usage model for this level.' ) );
// Agent Team panel: this standalone run does not load the gateway, so the panel must degrade, not fatal.
$html = render_page();
check( 'agent panel heading renders', false !== strpos( $html, 'Agent Team controls' ) );
check( 'agent panel says unavailable when the gateway is not loaded', false !== strpos( $html, 'Agent permissions are not available on this build.' ) );
check( 'agent panel adds no write form', false === strpos( $html, 'tzsem_agent_state' ) && false === strpos( $html, 'tzsem_agent_grant' ) );
// Connect and disconnect screen (#333): the secret field is write-only and the page shows only paired / not paired.
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'unpaired screen offers the connect hosted account form (pairing code, issue #347)', false !== strpos( $html, 'name="pairing_code"' ) && false === strpos( $html, 'name="endpoint"' ) && false === strpos( $html, 'name="secret"' ) );
check( 'unpaired screen has no disconnect control', false === strpos( $html, 'tzsem_ai_connector_disconnect' ) );
check( 'pairing code input is a text field with no value attribute and autocomplete off', 1 === preg_match( '/<input type="text" id="tzsem-ai-pairing-code" name="pairing_code"[^>]*>/', $html, $m ) && false === strpos( $m[0], 'value=' ) && false !== strpos( $m[0], 'autocomplete="off"' ) );
check( 'connect form posts to the connect action', false !== strpos( $html, 'value="tzsem_ai_connector_connect"' ) );
check( 'connect control stays disabled until hosted pairing is live', 1 === preg_match( '/<input type="text" id="tzsem-ai-pairing-code"[^>]* disabled \/>/', $html ) && 1 === preg_match( '/<button type="submit" class="button button-secondary" disabled>/', $html ) );
// #452 reconciled with #504: an endpoint alone is not enough. Without a provisioned site credential the control stays disabled.
$GLOBALS['tz_filters']['tzsem_ai_pairing_endpoint'] = function () { return 'https://pair.example.test/api/tzfd/pair'; };
$html = render_page();
check( 'endpoint without a site credential keeps the connect control disabled', 1 === preg_match( '/<input type="text" id="tzsem-ai-pairing-code"[^>]* disabled \\/>/', $html ) );
check( 'endpoint without a site credential explains the missing credential', false !== strpos( $html, 'no site credential yet' ) );
unset( $GLOBALS['tz_filters']['tzsem_ai_pairing_endpoint'] );
$html = render_page();
check( 'connect control returns to disabled when the endpoint is unset again', 1 === preg_match( '/<input type="text" id="tzsem-ai-pairing-code"[^>]* disabled \/>/', $html ) );

// #452: disconnect also removes the Central company pairing, so the site can be re-paired to another company.
$now    = time();
$nonce  = bin2hex( random_bytes( 16 ) );
$claims = array(
    'contract' => 'central-pairing/1', 'site' => 'site-a', 'company_uuid' => '11111111-1111-4111-8111-111111111111',
    'operations' => array( 'hosted.request' ), 'nonce' => $nonce, 'issued_at' => $now, 'expires_at' => $now + 600,
    'feature_endpoint' => 'https://hosted.example.test/ai',
);
$cbody  = json_encode( $claims );
$cheads = array( 'X-TZFD-Timestamp' => (string) $now, 'X-TZFD-Nonce' => $nonce, 'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $secret, (string) $now, $nonce, $cbody ) );
$paired = TZSEM_Central_Tenant::connect( $cbody, $cheads, 'site-a', $secret, $now );
check( 'central pairing is stored before disconnect', ! empty( $paired['ok'] ) && TZSEM_Central_Tenant::status()['connected'] );
TZSEM_AI_Connector::disconnect();
check( 'disconnect removes the central pairing and its credential', false === TZSEM_Central_Tenant::status()['connected'] && 'not_paired' === TZSEM_Central_Tenant::resolve( 'site-a', TZSEM_Central_Tenant::OPERATION_HOSTED, $now )['reason'] );

TZSEM_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-a', $secret );
$html = render_page();
check( 'a connector without a Central pairing keeps the connect form, so the owner can pair again (issue #543)', false !== strpos( $html, 'id="tzsem-ai-pairing-code"' ) && false !== strpos( $html, 'value="tzsem_ai_connector_disconnect"' ) );
update_option( TZSEM_AI_Pairing::SITE_OPTION, 'site-a' );
$nonce  = bin2hex( random_bytes( 16 ) );
$claims['nonce'] = $nonce;
$cbody  = json_encode( $claims );
$cheads = array( 'X-TZFD-Timestamp' => (string) $now, 'X-TZFD-Nonce' => $nonce, 'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $secret, (string) $now, $nonce, $cbody ) );
TZSEM_Central_Tenant::connect( $cbody, $cheads, 'site-a', $secret, $now );
$html = render_page();
check( 'paired screen replaces the connect form with disconnect', false === strpos( $html, 'id="tzsem-ai-pairing-code"' ) && false !== strpos( $html, 'value="tzsem_ai_connector_disconnect"' ) );
check( 'paired screen offers the company switch with a required tick (issue #543)', false !== strpos( $html, 'id="tzsem-ai-switch-code"' ) && 1 === preg_match( '/name="switch_company" value="1" required/', $html ) );
check( 'paired screen never renders the secret', false === strpos( $html, $secret ) && false === strpos( $html, 'S3CRET' ) );

TZSEM_AI_Connector::disconnect();
$html = render_page();
check( 'after disconnect the connect form returns', false !== strpos( $html, 'name="pairing_code"' ) && false === strpos( $html, 'value="tzsem_ai_connector_disconnect"' ) );
check( 'after disconnect the secret is not stored', false === TZSEM_AI_Connector::status()['secret_set'] );

$GLOBALS['tz_opts'] = array();
$_GET['tzsem_ai'] = 'connect_invalid';
$html = render_page();
check( 'invalid connection notice is shown', false !== strpos( $html, 'Connection not saved' ) );
$_GET['tzsem_ai'] = 'disconnected';
$html = render_page();
check( 'disconnect notice is shown', false !== strpos( $html, 'Hosted AI disconnected' ) );
unset( $_GET['tzsem_ai'] );

// Login step states (issue #504, local part): the connect control follows real configuration, never UI state.
$GLOBALS['tz_opts'] = array();
$_GET['tzsem_ai'] = 'connect_saved';
// The endpoint now defaults to the owner-recorded Central URL, so turn it off explicitly for this state.
$GLOBALS['tz_filters']['tzsem_ai_pairing_endpoint'] = function () { return ''; };
check( 'pairing_ready is off with no endpoint', 'off' === TZSEM_AI_Services_Page::pairing_ready() );
$html = render_page();
check( 'off state: connect control is disabled and says pairing is not available', 1 === preg_match( '/<button type="submit" class="button button-secondary" disabled>/', $html ) && false !== strpos( $html, 'not available on this site yet' ) );
check( 'off state: a next-step line asks the owner to connect', false !== strpos( $html, 'Next step: connect the hosted account below.' ) );
unset( $GLOBALS['tz_filters']['tzsem_ai_pairing_endpoint'] );
unset( $_GET['tzsem_ai'] );

$GLOBALS['tz_filter_values']['tzsem_ai_pairing_endpoint'] = 'https://titanzero.pro/api/tzfd/pair';
check( 'pairing_ready is no_secret when an endpoint is set but no credential is provisioned', 'no_secret' === TZSEM_AI_Services_Page::pairing_ready() );
$html = render_page();
check( 'no_secret state: control stays disabled and says a site credential is needed', 1 === preg_match( '/<button type="submit" class="button button-secondary" disabled>/', $html ) && false !== strpos( $html, 'no site credential yet' ) );

$GLOBALS['tz_filter_values']['tzsem_central_site_secret'] = str_repeat( 'a', 64 );
check( 'pairing_ready is ready with an endpoint and a provisioned credential', 'ready' === TZSEM_AI_Services_Page::pairing_ready() );
$html = render_page();
check( 'ready state: connect input and button are enabled', 1 === preg_match( '/<input type="text" id="tzsem-ai-pairing-code"[^>]* required \/>/', $html ) && 1 === preg_match( '/<button type="submit" class="button button-secondary">/', $html ) );
check( 'ready state: the secret is never rendered', false === strpos( $html, str_repeat( 'a', 64 ) ) );
check( 'ready state: no disabled-reason sentence is shown', false === strpos( $html, 'stays disabled' ) );
unset( $GLOBALS['tz_filter_values']['tzsem_ai_pairing_endpoint'], $GLOBALS['tz_filter_values']['tzsem_central_site_secret'] );

// Pairing status to notice mapping (handle_connect redirects after this mapping, so the mapping is tested directly).
check( 'paired maps to connect_saved', 'connect_saved' === TZSEM_AI_Services_Page::pairing_notice( 'paired' ) );
check( 'pairing_off maps to pair_off', 'pair_off' === TZSEM_AI_Services_Page::pairing_notice( 'pairing_off' ) );
check( 'busy and offline map to pair_offline', 'pair_offline' === TZSEM_AI_Services_Page::pairing_notice( 'busy' ) && 'pair_offline' === TZSEM_AI_Services_Page::pairing_notice( 'offline' ) );
check( 'secret_missing maps to pair_not_provisioned', 'pair_not_provisioned' === TZSEM_AI_Services_Page::pairing_notice( 'secret_missing' ) );
check( 'rejected maps to pair_rejected', 'pair_rejected' === TZSEM_AI_Services_Page::pairing_notice( 'rejected' ) );
check( 'invalid_response, invalid_code and unknown statuses map to connect_invalid', 'connect_invalid' === TZSEM_AI_Services_Page::pairing_notice( 'invalid_response' ) && 'connect_invalid' === TZSEM_AI_Services_Page::pairing_notice( 'invalid_code' ) && 'connect_invalid' === TZSEM_AI_Services_Page::pairing_notice( 'something_raw' ) );

$_GET['tzsem_ai'] = 'pair_not_provisioned';
$html = render_page();
check( 'pair_not_provisioned notice is shown and says nothing was sent', false !== strpos( $html, 'does not have one. Nothing was sent.' ) );
$_GET['tzsem_ai'] = 'pair_rejected';
$html = render_page();
check( 'pair_rejected notice is shown and keeps the previous connection', false !== strpos( $html, 'did not accept this pairing code' ) );
unset( $_GET['tzsem_ai'] );

// Next-step line follows the connection, consent and plan state.
$GLOBALS['tz_opts'] = array();
TZSEM_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-b', str_repeat( 'b', 64 ) );
$html = render_page();
check( 'connected without consent: next step is consent', false !== strpos( $html, 'Next step: grant hosted data consent below.' ) );
TZSEM_AI_Connector::grant_consent( array( 'faq.read' ) );
$html = render_page();
check( 'consent granted and no verified plan: next step explains the free level', false !== strpos( $html, 'stays on the free level' ) );

// ---- Connector handlers: capability and nonce failures, code never echoed (#452, #457, #372) -----------
// Each handler either wp_die()s (throws 'wp_die') before any change, or redirects (throws 'redirect:<url>').
function run_handler( $fn ) {
    try {
        $fn();
        return 'returned';
    } catch ( RuntimeException $e ) {
        return $e->getMessage();
    }
}

$GLOBALS['tz_opts'] = array();
$hs_secret = 'H5ECRET-' . str_repeat( 'q', 40 );
$hs_code   = 'PAIR-CODE-7788_ab12CD';
TZSEM_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-h', $hs_secret );
TZSEM_AI_Connector::grant_consent( array( $allowed[0] ) );
$hs_calls = 0;
$GLOBALS['tz_filters']['tzsem_ai_pairing_endpoint'] = function () { return 'https://pair.example.test/api/tzfd/pair'; };
$GLOBALS['tz_filter_values']['tzsem_central_site_secret'] = str_repeat( 'b', 64 );
$GLOBALS['tz_filters']['tzsem_ai_pairing_transport'] = function ( $value, $request ) use ( &$hs_calls ) {
    $hs_calls++;
    return array( 'status_code' => 403, 'body' => '', 'headers' => array() );
};

// Capability failure: a user without tz_sem_access is stopped before any change.
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['tz_can'] = false;
$_POST = array( 'pairing_code' => $hs_code, '_wpnonce' => 'fixture-nonce' );
check( 'connect without capability wp_dies', 'wp_die' === run_handler( array( $P, 'handle_connect' ) ) && 0 === $hs_calls );
check( 'disconnect without capability wp_dies and keeps the connection', 'wp_die' === run_handler( array( $P, 'handle_disconnect' ) ) && TZSEM_AI_Connector::status()['secret_set'] );
check( 'revoke without capability wp_dies and keeps consent', 'wp_die' === run_handler( array( $P, 'handle_revoke' ) ) && TZSEM_AI_Connector::status()['consent'] );
$GLOBALS['tz_can'] = true;

// Staff have plugin access, not site-wide hosted authority. A valid nonce alone never grants it.
$GLOBALS['tz_denied_caps'] = array( 'manage_options' );
$staff = render_page();
check( 'staff local Intelligence contains no hosted forms, plan, site ID or mutation nonce', false !== strpos( $staff, 'Smart Tasks' ) && false === strpos( $staff, 'Hosted AI consent' ) && false === strpos( $staff, 'Site ID for Titan Zero' ) && false === strpos( $staff, 'tzsem_ai_connector_' ) && false === strpos( $staff, 'tzsem_ai_services_local_downgrade' ) );
$protected_handlers = array( 'handle_connect', 'handle_consent', 'handle_revoke', 'handle_disconnect', 'handle_retention', 'handle_clear_events', 'handle_local_downgrade' );
$before = $GLOBALS['tz_opts'];
foreach ( $protected_handlers as $handler ) {
    $_POST = array( '_wpnonce' => 'fixture-nonce', 'pairing_code' => $hs_code, 'scopes' => array( $allowed[0] ), 'retention_days' => '5' );
    check( 'staff valid nonce denied: ' . $handler, 'wp_die' === run_handler( array( $P, $handler ) ) && $before === $GLOBALS['tz_opts'] && 0 === $hs_calls );
}
unset( $GLOBALS['tz_denied_caps'] );
foreach ( $protected_handlers as $handler ) {
    foreach ( array( 'GET', 'P<b></b>OST', ' POST ', 'post', 'query-only', 'array-nonce', 'bad-nonce' ) as $state ) {
        $_SERVER['REQUEST_METHOD'] = in_array( $state, array( 'GET', 'P<b></b>OST', ' POST ', 'post' ), true ) ? $state : 'POST';
        $_GET = array( '_wpnonce' => 'fixture-nonce' );
        $_POST = array( 'pairing_code' => $hs_code, 'scopes' => array( $allowed[0] ), 'retention_days' => '5' );
        if ( 'query-only' !== $state ) { $_POST['_wpnonce'] = 'array-nonce' === $state ? array( 'fixture-nonce' ) : ( 'bad-nonce' === $state ? 'bad' : 'fixture-nonce' ); }
        check( 'owner ' . $state . ' denied: ' . $handler, 'wp_die' === run_handler( array( $P, $handler ) ) && $before === $GLOBALS['tz_opts'] && 0 === $hs_calls );
    }
}
$_SERVER['REQUEST_METHOD'] = 'POST'; $_GET = array(); $_POST = array( '_wpnonce' => 'fixture-nonce', 'pairing_code' => $hs_code );

// Nonce failure: a valid capability with a bad or missing nonce is stopped before any change.
$GLOBALS['tz_nonce_ok'] = false;
check( 'connect with a bad nonce wp_dies and sends nothing', 'wp_die' === run_handler( array( $P, 'handle_connect' ) ) && 0 === $hs_calls );
check( 'disconnect with a bad nonce keeps the secret and endpoint', 'wp_die' === run_handler( array( $P, 'handle_disconnect' ) ) && TZSEM_AI_Connector::status()['secret_set'] && TZSEM_AI_Connector::status()['endpoint_set'] );
check( 'revoke with a bad nonce keeps consent', 'wp_die' === run_handler( array( $P, 'handle_revoke' ) ) && TZSEM_AI_Connector::status()['consent'] );
$_POST = array( 'scopes' => array( $allowed[0] ) );
check( 'consent save with a bad nonce wp_dies', 'wp_die' === run_handler( array( $P, 'handle_consent' ) ) );
$GLOBALS['tz_nonce_ok'] = true;
$_POST = array();

// Rejected pairing: the code is sent once, never appears in the redirect, the options or the page, and the old connection stays.
$_POST = array( 'pairing_code' => $hs_code, '_wpnonce' => 'fixture-nonce' );
$out = run_handler( array( $P, 'handle_connect' ) );
check( 'rejected pairing redirects with the pair_rejected notice', 0 === strpos( $out, 'redirect:' ) && false !== strpos( $out, 'tzsem_ai=pair_rejected' ), $out );
check( 'rejected pairing sent the code once', 1 === $hs_calls );
check( 'the pairing code is not in the redirect URL', false === strpos( $out, $hs_code ) );
check( 'the pairing code is not stored in any option', false === strpos( serialize( $GLOBALS['tz_opts'] ), $hs_code ) );
check( 'rejected pairing keeps the previous secret and consent', TZSEM_AI_Connector::status()['secret_set'] && TZSEM_AI_Connector::status()['consent'] );
$_GET['tzsem_ai'] = 'pair_rejected';
$html = render_page();
check( 'rendered page after a rejected pairing never shows the code', false === strpos( $html, $hs_code ) && false === strpos( $html, $hs_secret ) );
$_GET = array();
$_POST = array();

// Disconnect with a valid capability and nonce removes the connection and redirects with the notice.
$_POST = array( '_wpnonce' => 'fixture-nonce' );
$out = run_handler( array( $P, 'handle_disconnect' ) );
check( 'valid disconnect redirects with the disconnected notice', 0 === strpos( $out, 'redirect:' ) && false !== strpos( $out, 'tzsem_ai=disconnected' ), $out );
check( 'valid disconnect removes the secret, endpoint and consent', ! TZSEM_AI_Connector::status()['secret_set'] && ! TZSEM_AI_Connector::status()['endpoint_set'] && ! TZSEM_AI_Connector::status()['consent'] );

// Status row: connection state only, never the endpoint URL or the secret.
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'status shows Not paired before connecting', false !== strpos( $html, 'Not paired' ) );
TZSEM_AI_Connector::configure( 'https://hosted.example.test/ai', 'site-h', $hs_secret );
$html = render_page();
check( 'connector settings alone do not verify a pairing', false !== strpos( $html, 'Not verified as paired' ) && false === strpos( $html, 'Paired with the hosted service' ) && false === strpos( $html, 'hosted.example.test' ) && false === strpos( $html, $hs_secret ) );
// Model the persisted result of a verified pairing, without making a hosted request.
$paired_site = TZSEM_AI_Pairing::site_id();
update_option( TZSEM_Central_Tenant::OPTION, array(
    'v'            => TZSEM_Central_Tenant::RECORD_VERSION,
    'site_id'      => $paired_site,
    'company_uuid' => '11111111-1111-4111-8111-111111111111',
    'expires_at'   => time() + 600,
    'operations'   => array( TZSEM_Central_Tenant::OPERATION_HOSTED ),
), false );
update_option( TZSEM_Central_Tenant::SECRET_OPTION, $hs_secret, false );
check( 'the saved pairing fixture is active for this site', 'active' === TZSEM_Central_Tenant::health( $paired_site )['state'] );
$html = render_page();
check( 'status shows Paired after connecting, without the endpoint URL', false !== strpos( $html, 'Paired with the hosted service' ) && false === strpos( $html, 'hosted.example.test' ) && false === strpos( $html, $hs_secret ) );
check( 'a paired site shows the Check plan now button and the plan row', ! TZSEM_Central_Tenant::status()['connected'] || ( false !== strpos( $html, 'Check plan now' ) && false !== strpos( $html, 'Plan from Titan Zero' ) ) );

check( 'owner plan check is a single explicit POST by the plan card', 1 === substr_count( $html, 'value="tzsem_central_check_plan"' ) && strpos( $html, 'tzsem-plan-actions' ) < strpos( $html, 'value="tzsem_central_check_plan"' ) && false !== strpos( $html, 'Review connection settings' ) && false !== strpos( $html, 'does not purchase or activate a subscription' ) );
$GLOBALS['tz_denied_caps'] = array( 'manage_options' );
$staff_html = render_page();
check( 'paired staff sees no plan check form', false === strpos( $staff_html, 'value="tzsem_central_check_plan"' ) );
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = array( '_wpnonce' => 'fixture-nonce' );
check( 'staff valid nonce cannot check plan', 'wp_die' === run_handler( array( $P, 'handle_check_plan' ) ) );
unset( $GLOBALS['tz_denied_caps'] );
$_SERVER['REQUEST_METHOD'] = 'GET';
check( 'owner valid nonce GET cannot check plan', 'wp_die' === run_handler( array( $P, 'handle_check_plan' ) ) );
foreach ( array( 'P<b></b>OST', ' POST ', 'post', array( 'POST' ) ) as $method ) {
    $_SERVER['REQUEST_METHOD'] = $method;
    check( 'owner malformed method cannot check plan', 'wp_die' === run_handler( array( $P, 'handle_check_plan' ) ) );
}
$_SERVER['REQUEST_METHOD'] = 'POST'; $_GET = array( '_wpnonce' => 'fixture-nonce' ); $_POST = array();
check( 'owner query-only nonce cannot check plan', 'wp_die' === run_handler( array( $P, 'handle_check_plan' ) ) );
$_GET = array(); $_POST = array( '_wpnonce' => array( 'fixture-nonce' ) );
check( 'owner array nonce cannot check plan', 'wp_die' === run_handler( array( $P, 'handle_check_plan' ) ) );
$_POST = array( '_wpnonce' => 'fixture-nonce' ); $GLOBALS['tz_nonce_ok'] = false;
check( 'owner invalid nonce cannot check plan', 'wp_die' === run_handler( array( $P, 'handle_check_plan' ) ) );
$GLOBALS['tz_nonce_ok'] = true;
$pair_record = get_option( TZSEM_Central_Tenant::OPTION ); $expired = $pair_record; $expired['expires_at'] = time() - 1;
update_option( TZSEM_Central_Tenant::OPTION, $expired, false );
check( 'expired pairing hides owner check and refuses stale form', false === strpos( render_page(), 'value="tzsem_central_check_plan"' ) && false !== strpos( run_handler( array( $P, 'handle_check_plan' ) ), 'plan_not_paired' ) );
update_option( TZSEM_Central_Tenant::OPTION, $pair_record, false ); $_POST = array();

// Titan Central: setup steps, address, Site ID, plan and Central's refusals in plain words.
$_GET = array();
$GLOBALS['tz_opts'] = array();
$html = render_page();
check( 'the page lists how to connect this site to Titan Zero', false !== strpos( $html, 'How to connect this site to Titan Zero' ) && false !== strpos( $html, 'TZSEM_CENTRAL_SITE_SECRET' ) );
check( 'the page shows the default Titan Zero address', false !== strpos( $html, 'https://titanzero.pro' ) );
check( 'the page shows the Site ID the operator provisions', false !== strpos( $html, '<code>' . TZSEM_AI_Pairing::site_id() . '</code>' ) );
check( 'an unpaired site shows Not paired for the plan', false !== strpos( $html, 'Not paired. The site uses Free.' ) );
check( 'an unpaired site has no Check plan now button', false === strpos( $html, 'Check plan now' ) );
check( 'the pairing code field takes Central codes (16 to 128, with _)', false !== strpos( $html, 'pattern="[A-Za-z0-9_\\-]{16,128}"' ) && false !== strpos( $html, 'maxlength="128"' ) );
foreach ( array( 'company_change_required' => 'pair_company', 'rate_limited' => 'pair_busy', 'unavailable' => 'pair_unavailable', 'site_invalid' => 'pair_site_invalid' ) as $st => $code ) {
    check( "pairing status {$st} maps to {$code}", $code === TZSEM_AI_Services_Page::pairing_notice( $st ) );
    $_GET['tzsem_ai'] = $code;
    check( "notice {$code} is shown", false !== strpos( render_page(), 'notice-success' ) );
}
foreach ( array( 'ok' => 'plan_ok', 'not_paired' => 'plan_not_paired', 'origin_mismatch' => 'plan_origin_mismatch', 'offline' => 'plan_offline', 'unavailable' => 'plan_offline', 'unauthenticated' => 'plan_unauthenticated', 'invalid_response' => 'plan_failed', 'raw_thing' => 'plan_failed' ) as $st => $code ) {
    check( "plan status {$st} maps to {$code}", $code === TZSEM_AI_Services_Page::plan_notice( $st ) );
}
$_GET = array();
$levels = TZSEM_AI_Services::descriptors()['levels'];
check( 'plan text: not checked yet', false !== strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => '', 'checked_at' => 0, 'plan_level' => '' ), $levels ), 'Not checked yet' ) );
check( 'plan text: an ok check names the plan and the time', false !== strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => 'ok', 'checked_at' => 1797000000, 'plan_level' => 'agent_team' ), $levels ), $levels['agent_team']['label'] ) );
check( 'plan text: signed success can claim confirmation', false !== strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => 'ok', 'checked_at' => 1797000000, 'plan_level' => 'agent_team', 'signature_verified' => true ), $levels ), 'confirmed by Titan Zero' ) );
check( 'plan text: unsigned or historic unknown success is not signed confirmation', false === strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => 'ok', 'checked_at' => 1797000000, 'plan_level' => 'free', 'signature_verified' => false ), $levels ), 'confirmed by Titan Zero' ) );

check( 'plan text: unauthenticated says the site is on Free', false !== strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => 'unauthenticated', 'checked_at' => 1797000000, 'plan_level' => '' ), $levels ), 'on Free' ) );
check( 'plan text: offline says the last plan stays until it expires', false !== strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => 'offline', 'checked_at' => 1797000000, 'plan_level' => '' ), $levels ), 'stays until it expires' ) );
check( 'plan text: an unsigned paid plan says it was not applied (issue #551)', false !== strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => 'unsigned_paid_refused', 'checked_at' => 1797000000, 'plan_level' => '' ), $levels ), 'without a signature, so it was not applied' ) );
check( 'plan text: an unsigned answer says it was not used (issue #551 strict default)', false !== strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => 'unsigned_refused', 'checked_at' => 1797000000, 'plan_level' => '' ), $levels ), 'without a signature, so the answer was not used' ) );

check( 'plan text: origin mismatch tells owner to pair again without any transport', false !== strpos( TZSEM_AI_Services_Page::plan_text( array( 'status' => 'origin_mismatch', 'checked_at' => 1797000000, 'plan_level' => '' ), $levels ), 'Nothing was sent' ) );

echo "\n{$GLOBALS['tz_pass']} passed, {$GLOBALS['tz_fail']} failed\n";
exit( 0 === $GLOBALS['tz_fail'] ? 0 : 1 );
