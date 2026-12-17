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
function get_current_user_id() { return 17; }
function get_option( $key, $default = false ) {
    if ( 'signed_pin' === $key ) { return $GLOBALS['pin']; }
    return $default;
}
final class TZSEM_Local_Business { public static function id() { return 1; } }
final class TZSEM_AI_Pairing { public static function current_site_id() { return 'site-test'; } }
final class TZSEM_Central_Entitlements { const SIGNATURE_OPTION = 'signed_pin'; }
final class TZSEM_Central_Tenant {
    const OPERATION_HOSTED = 'hosted.request';
    public static function resolve( $site, $op ) {
        return array( 'ok' => true, 'company_uuid' => '00000000-0000-4000-8000-000000000001' );
    }
}
final class TZSEM_AI_Services {
    const OPTION = 'plan';
    public static function resolve( $data, $company ) {
        return array( 'assistant' => in_array( $GLOBALS['level'], array( 'assistant', 'agent_team' ), true ), 'agent_team' => 'agent_team' === $GLOBALS['level'] );
    }
}
final class TZSEM_AI_Connector {
    public static function status() {
        return array( 'site_id' => 'site-test', 'enabled' => true, 'consent' => true, 'scopes' => array( 'faq.read', 'customer.read', 'booking.read', 'booking.write' ) );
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
exit( $failed ? 1 : 0 );
