<?php
/** Free Smart Task completion reporting stays local unless a current paid connection is verified. */
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'TZSEM_CENTRAL_SITE_SECRET', str_repeat( 'c', 64 ) );

$GLOBALS['tzsem_test_options'] = array();
$GLOBALS['tzsem_owner_filter_calls'] = 0;
$GLOBALS['tzsem_owner_envelopes'] = array();
$GLOBALS['tzsem_scheduled_events'] = 0;

function __( $text, $domain = null ) { unset( $domain ); return $text; }
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['tzsem_test_options'] ) ? $GLOBALS['tzsem_test_options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) { unset( $autoload ); $GLOBALS['tzsem_test_options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['tzsem_test_options'][ $key ] ); return true; }
function apply_filters( $tag, $value ) {
    $args = func_get_args();
    if ( in_array( $tag, array( 'tzsem_suite_owner_request_v1', 'titan_zero_suite_owner_request_v1' ), true ) ) {
        $GLOBALS['tzsem_owner_filter_calls']++;
        $envelope = isset( $args[2] ) && is_array( $args[2] ) ? $args[2] : array();
        $GLOBALS['tzsem_owner_envelopes'][] = $envelope;
        if ( 'tzsem_suite_owner_request_v1' === $tag ) {
            return array( 'ok' => true, 'owner' => $envelope['owner'], 'company_id' => $envelope['company_id'], 'data' => array( 'recorded' => true ) );
        }
    }
    return $value;
}
function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
function wp_next_scheduled( $hook ) { unset( $hook ); return false; }
function wp_schedule_single_event( $timestamp, $hook ) { unset( $timestamp, $hook ); $GLOBALS['tzsem_scheduled_events']++; return true; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }

final class TZSEM_Local_Business {
    public static function id() { return 7; }
}

final class TZSEM_Test_WPDB {
    public $prefix = 'wp_';
    public $rows_affected = 0;
    public $last_error = '';
    public $row = array(
        'id' => 1, 'company_id' => 7, 'task_type' => 'booking.confirmed', 'task_key' => 'task-key-0001',
        'manual_seconds' => 300, 'human_seconds' => 0, 'completed_at' => '2026-12-19T00:00:00Z',
        'state' => 'pending', 'attempts' => 0, 'lease_token' => '',
    );

    public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
    public function prepare( $query, ...$args ) {
        foreach ( $args as $arg ) {
            $query = preg_replace_callback( '/%[ids]/', function ( $match ) use ( $arg ) {
                if ( '%i' === $match[0] ) { return '`' . str_replace( '`', '``', (string) $arg ) . '`'; }
                if ( '%s' === $match[0] ) { return "'" . addslashes( (string) $arg ) . "'"; }
                return (string) (int) $arg;
            }, $query, 1 );
        }
        return $query;
    }
    public function get_var( $query ) {
        if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) { return 'wp_tz_smart_task_outbox'; }
        if ( false !== strpos( $query, "state IN ('pending','leased')" ) ) {
            return in_array( $this->row['state'], array( 'pending', 'leased' ), true ) ? $this->row['id'] : null;
        }
        return null;
    }
    public function get_col( $query ) {
        return 'pending' === $this->row['state'] ? array( $this->row['id'] ) : array();
    }
    public function get_row( $query, $output = null ) { unset( $query, $output ); return $this->row; }
    public function query( $query ) {
        $this->rows_affected = 0;
        if ( false !== strpos( $query, "SET state='leased'" ) && 'pending' === $this->row['state'] ) {
            preg_match( "/lease_token='([a-f0-9]+)'/", $query, $match );
            $this->row['state'] = 'leased';
            $this->row['lease_token'] = $match[1] ?? '';
            $this->row['attempts']++;
            $this->rows_affected = 1;
            return 1;
        }
        if ( false !== strpos( $query, "SET state='local'" ) && 'leased' === $this->row['state'] ) {
            preg_match( "/lease_token='([a-f0-9]+)'/", $query, $match );
            if ( isset( $match[1] ) && hash_equals( $this->row['lease_token'], $match[1] ) ) {
                $this->row['state'] = 'local';
                $this->row['lease_token'] = '';
                $this->rows_affected = 1;
                return 1;
            }
        }
        return 0;
    }
}

function tzsem_test_assert( $condition, $message ) {
    if ( ! $condition ) { fwrite( STDERR, "FAIL: $message\n" ); exit( 1 ); }
}
function tzsem_test_same( $expected, $actual, $message ) {
    if ( $expected !== $actual ) {
        fwrite( STDERR, 'FAIL: ' . $message . ' expected ' . var_export( $expected, true ) . ' got ' . var_export( $actual, true ) . "\n" );
        exit( 1 );
    }
}
function tzsem_test_reset_owner_calls() { $GLOBALS['tzsem_owner_filter_calls'] = 0; $GLOBALS['tzsem_owner_envelopes'] = array(); }
function tzsem_test_report() { return TZSEM_Smart_Tasks::report_completed( 7, 'booking.confirmed', 'task-key-0001', 300, 0, '2026-12-19T00:00:00Z' ); }
function tzsem_test_active_pairing() {
    $site = 'test-site-01';
    update_option( TZSEM_AI_Pairing::SITE_OPTION, $site );
    update_option( TZSEM_Central_Tenant::OPTION, array( 'v' => 1, 'site_id' => $site, 'company_uuid' => '11111111-1111-4111-8111-111111111111', 'expires_at' => time() + 86400, 'operations' => array( TZSEM_Central_Tenant::OPERATION_HOSTED ) ) );
    update_option( TZSEM_Central_Tenant::SECRET_OPTION, str_repeat( 'd', 64 ) );
    update_option( TZSEM_AI_Connector::OPTION, array( 'enabled' => true, 'consent' => true, 'consent_version' => TZSEM_AI_Connector::CONSENT_VERSION, 'scopes' => array( 'reports.read' ), 'endpoint' => 'https://ai.example.test/api', 'site_id' => $site ) );
    update_option( TZSEM_AI_Connector::SECRET_OPTION, str_repeat( 'e', 64 ) );
}
function tzsem_test_paid_plan( $state = 'active', $expires = null ) {
    update_option( TZSEM_AI_Services::OPTION, array(
        'schema_version' => TZSEM_AI_Services::SCHEMA_VERSION, 'company_id' => 7, 'state' => $state,
        'entitlements' => array( TZSEM_AI_Services::LEVEL_ASSISTANT ), 'expires_at' => null === $expires ? time() + 3600 : $expires,
        'source' => 'central', 'contract' => TZSEM_Central_Entitlements::CONTRACT, 'plan_level' => 'assistant',
    ) );
}

require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-services.php';
require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-connector.php';
require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-pairing.php';
require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-central-tenant.php';
require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-central-entitlements.php';
require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-suite-gateway.php';
require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-smart-tasks.php';
require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-tables.php';
require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-smart-task-outbox.php';
$GLOBALS['wpdb'] = new TZSEM_Test_WPDB();

$local = tzsem_test_report();
tzsem_test_assert( ! empty( $local['local_only'] ), 'an unpaired Free site reports completion locally' );
tzsem_test_same( 0, $GLOBALS['tzsem_owner_filter_calls'], 'unpaired Free completion makes no suite-owner filter call' );

$dispatch = TZSEM_Smart_Task_Outbox::dispatch();
tzsem_test_same( 1, $dispatch['local'], 'Free outbox completion settles into local-only state' );
tzsem_test_same( 0, $dispatch['retried'], 'Free local-only completion is not retried' );
tzsem_test_same( 'local', $GLOBALS['wpdb']->row['state'], 'local-only outbox row is terminal' );
tzsem_test_same( 0, $GLOBALS['tzsem_owner_filter_calls'], 'Free outbox dispatch makes no suite-owner filter call' );

tzsem_test_active_pairing();
update_option( TZSEM_AI_Services::OPTION, array(
    'schema_version' => TZSEM_AI_Services::SCHEMA_VERSION, 'company_id' => 7, 'state' => 'active',
    'entitlements' => array(), 'expires_at' => time() + 3600, 'source' => 'central',
    'contract' => TZSEM_Central_Entitlements::CONTRACT, 'plan_level' => 'free',
) );
tzsem_test_assert( ! empty( tzsem_test_report()['local_only'] ), 'paired Free plan falls back to local-only' );
tzsem_test_same( 0, $GLOBALS['tzsem_owner_filter_calls'], 'paired Free plan makes no owner call' );

tzsem_test_active_pairing();
tzsem_test_paid_plan( 'active', time() - 1 );
tzsem_test_assert( ! empty( tzsem_test_report()['local_only'] ), 'expired paid cache falls back to local-only' );
tzsem_test_same( 0, $GLOBALS['tzsem_owner_filter_calls'], 'expired entitlement makes no owner call' );

tzsem_test_paid_plan( 'revoked' );
tzsem_test_assert( ! empty( tzsem_test_report()['local_only'] ), 'revoked paid entitlement falls back to local-only' );
tzsem_test_same( 0, $GLOBALS['tzsem_owner_filter_calls'], 'revoked entitlement makes no owner call' );

tzsem_test_paid_plan();
$unverified = get_option( TZSEM_AI_Services::OPTION );
$unverified['source'] = 'unverified';
update_option( TZSEM_AI_Services::OPTION, $unverified );
tzsem_test_assert( ! empty( tzsem_test_report()['local_only'] ), 'unverified entitlement source falls back to local-only' );
tzsem_test_same( 0, $GLOBALS['tzsem_owner_filter_calls'], 'unverified entitlement makes no owner call' );

tzsem_test_paid_plan();
update_option( TZSEM_Central_Tenant::OPTION, array( 'v' => 1, 'site_id' => 'test-site-01', 'company_uuid' => '11111111-1111-4111-8111-111111111111', 'expires_at' => time() - 1, 'operations' => array( TZSEM_Central_Tenant::OPERATION_HOSTED ) ) );
tzsem_test_assert( ! empty( tzsem_test_report()['local_only'] ), 'expired pairing falls back to local-only' );
tzsem_test_same( 0, $GLOBALS['tzsem_owner_filter_calls'], 'expired pairing makes no owner call' );

tzsem_test_active_pairing();
tzsem_test_paid_plan();
$GLOBALS['tzsem_test_options'][ TZSEM_AI_Connector::OPTION ]['consent'] = false;
tzsem_test_assert( ! empty( tzsem_test_report()['local_only'] ), 'revoked consent falls back to local-only' );
tzsem_test_same( 0, $GLOBALS['tzsem_owner_filter_calls'], 'revoked consent makes no owner call' );

tzsem_test_active_pairing();
tzsem_test_paid_plan();
tzsem_test_reset_owner_calls();
$paid = tzsem_test_report();
tzsem_test_assert( ! empty( $paid['ok'] ) && ! empty( $paid['recorded'] ), 'verified paid reporting retains the owner receipt path' );
tzsem_test_same( 2, $GLOBALS['tzsem_owner_filter_calls'], 'paid reporting invokes the existing owner hooks' );
tzsem_test_same( 7, $GLOBALS['tzsem_owner_envelopes'][0]['company_id'], 'paid report remains company scoped' );
tzsem_test_same( 'smart_task.record', $GLOBALS['tzsem_owner_envelopes'][0]['operation'], 'paid report uses smart_task.record' );

$summary = TZSEM_Smart_Task_Outbox::summarize_delivery_rows( array(
    array( 'task_type' => 'booking.confirmed', 'state' => 'accepted', 'total' => '2' ),
    array( 'task_type' => 'booking.confirmed', 'state' => 'local', 'total' => '3' ),
) );
tzsem_test_same( 2, $summary['accepted'], 'owner accepted reports remain separate' );
tzsem_test_same( 3, $summary['local'], 'local-only reports are visible separately' );
tzsem_test_same( 2, $summary['types']['booking.confirmed']['accepted'], 'per-type accepted reports are counted' );
tzsem_test_same( 3, $summary['types']['booking.confirmed']['local'], 'per-type local reports are counted' );

fwrite( STDOUT, "PASS: Free Smart Tasks stay local; paid reports remain scoped\n" );
