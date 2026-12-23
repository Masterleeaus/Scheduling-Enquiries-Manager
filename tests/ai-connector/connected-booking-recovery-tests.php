<?php
// Standalone contract gate: opaque capability, ciphertext only, exact request identity, TTL, scoped recovery.
define( 'ABSPATH', __DIR__ );
$options = array(); $schedule = true; $post = array(); $calls = 0; $owner = 1; $mapping = array( 'local_company_id' => 1, 'company_uuid' => 'synthetic' );
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_salt( $scope ) { return 'synthetic-site-salt'; }
function get_option( $key, $default = null ) { return $GLOBALS['options'][$key] ?? $default; }
function wp_cache_delete( $key, $group ) { return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][$key] ); }
function update_option( $key, $value, ...$unused ) { $GLOBALS['options'][$key] = $value; }
function get_transient( $key ) { return $GLOBALS['options']['transient_' . $key] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['options']['transient_' . $key] = $value; }
function delete_transient( $key ) { unset( $GLOBALS['options']['transient_' . $key] ); }
function wp_clear_scheduled_hook( $hook, $args ) { $GLOBALS['unscheduled'][] = array( $hook, $args ); }
function wp_unschedule_hook( $hook ) { $GLOBALS['unscheduled'][] = array( $hook, 'all' ); }
class Recovery_WPDB {
    public $options = 'wp_options'; public $last_error = '';
    function get_var( $args ) { return $GLOBALS['options'][$args[1]] ?? null; }
    function query( $args ) { if ( isset( $GLOBALS['options'][$args[1]] ) ) { return 0; } $GLOBALS['options'][$args[1]] = $args[2]; return 1; }
    function esc_like( $str ) { return addcslashes( $str, '_%' ); }
    function prepare( $sql, ...$args ) { return $args; }
    function get_col( $args ) {
        $keys = array_keys( $GLOBALS['options'] ); sort( $keys );
        return array_slice( array_values( array_filter( $keys, function( $key ) use ( $args ) { return 0 === strpos( $key, TZSEM_Connected_Booking_Recovery::PREFIX ) && strcmp( $key, $args[2] ) > 0; } ) ), 0, $args[3] );
    }
}
function wp_schedule_single_event( ...$args ) { return $GLOBALS['schedule']; }
function nocache_headers() {}
function tzsem_request_text( $source, $key ) { return 'server' === $source ? 'POST' : ( $GLOBALS['post'][$key] ?? '' ); }
function wp_verify_nonce( $nonce, $action ) { return 'nonce' === $nonce && 'tzsem_booking_recover' === $action; }
class Reply extends Exception {
    public array $result;
    public int $status;
    public function __construct( array $result, int $status ) {
        $this->result = $result;
        $this->status = $status;
    }
}
function wp_send_json( $res, $status ) { throw new Reply( $res, $status ); }
class TZSEM_Scoped_Store { static function company_for_form( $form ) { return $GLOBALS['owner']; } }
class TZSEM_Connected_Booking { static function mapping( $form ) { return $GLOBALS['mapping']; } static function recover( $record, $mapping ) { ++$GLOBALS['calls']; if ( $record['body'] !== $GLOBALS['body'] ) { throw new RuntimeException( 'payload changed' ); } return array( 'status' => 'confirmed' ); } }
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-connected-booking-recovery.php';
function check( $bool, $message ) { if ( ! $bool ) { throw new RuntimeException( $message ); } }
function ajax( $token, $form = '1', $nonce = 'nonce' ) { $GLOBALS['post'] = compact( 'token', 'form', 'nonce' ); try { TZSEM_Connected_Booking_Recovery::ajax(); } catch ( Reply $reply ) { return $reply; } throw new RuntimeException( 'no response' ); }
$wpdb = new Recovery_WPDB();
$token = str_repeat( 'a', 64 ); $key = TZSEM_Connected_Booking_Recovery::PREFIX . hash( 'sha256', $token );
$body = '{"customer_name":"Private Synthetic Name","idempotency_key":"original"}';
check( TZSEM_Connected_Booking_Recovery::remember( $token, 1, 1, $mapping, $body ), 'original recorded' );
check( false === strpos( $options[$key], 'Private Synthetic' ), 'raw name stored' );
check( TZSEM_Connected_Booking_Recovery::remember( $token, 1, 1, $mapping, $body ), 'exact original retry rejected' );
check( ! TZSEM_Connected_Booking_Recovery::remember( $token, 1, 1, $mapping, $body . 'edit' ), 'edited payload accepted' );
check( 403 === ajax( str_repeat( 'b', 64 ) )->status && 0 === $calls, 'foreign token accepted' );
check( 403 === ajax( $token, '2' )->status && 0 === $calls, 'foreign form accepted' );
check( 403 === ajax( $token, '1', 'wrong' )->status && 0 === $calls, 'missing nonce accepted' );
$owner = 2; check( 403 === ajax( $token )->status && 0 === $calls, 'foreign tenant accepted' ); $owner = 1;
check( 200 === ajax( $token )->status && 1 === $calls, 'exact recovery failed' );
// Construct an authenticated but expired record, avoiding a real 30-minute sleep.
$iv = random_bytes( 12 ); $tag = '';
$expired = array( 'form' => 1, 'company' => 1, 'mapping' => hash( 'sha256', wp_json_encode( $mapping ) ), 'body' => $body, 'expires' => time() - 1 );
$cipher = openssl_encrypt( wp_json_encode( $expired ), 'aes-256-gcm', hash( 'sha256', wp_salt( 'auth' ) . '|tzsem-booking-recovery-v1', true ), OPENSSL_RAW_DATA, $iv, $tag, $key );
$options[$key] = base64_encode( $iv . $tag . $cipher );
check( 403 === ajax( $token )->status && 1 === $calls, 'expired token accepted' );
TZSEM_Connected_Booking_Recovery::expire( $key ); check( ! isset( $options[$key] ), 'expired data retained' );
$schedule = false; check( ! TZSEM_Connected_Booking_Recovery::remember( $token, 1, 1, $mapping, $body ) && ! isset( $options[$key] ), 'cleanup failure allowed native send' );
$schedule = true; $wpdb = new Recovery_WPDB(); $unscheduled = array();
check( TZSEM_Connected_Booking_Recovery::remember( $token, 1, 1, $mapping, $body ), 'new fixture record' );
$valid = $options[$key]; $options[$key] = base64_encode( $iv . $tag . $cipher );
$valid_token = str_repeat( 'c', 64 ); $valid_key = TZSEM_Connected_Booking_Recovery::PREFIX . hash( 'sha256', $valid_token );
check( TZSEM_Connected_Booking_Recovery::remember( $valid_token, 1, 1, $mapping, $body ), 'valid fixture record' );
$unrelated = TZSEM_Connected_Booking_Recovery::PREFIX . 'not-a-token'; $options[$unrelated] = 'keep';
$options['blogname'] = 'keep';
TZSEM_Connected_Booking_Recovery::maybe_sweep();
check( ! isset( $options[$key] ) && isset( $options[$valid_key] ) && isset( $options[$unrelated] ), 'sweep removes only expired recovery ciphertext' );
check( in_array( array( 'tzsem_booking_recovery_expire', array( $key ) ), $unscheduled, true ), 'sweep did not clear exact cron args' );
TZSEM_Connected_Booking_Recovery::purge_all();
check( ! isset( $options[$valid_key] ) && isset( $options[$unrelated] ) && isset( $options['blogname'] ) && ! isset( $options['tzsem_recovery_sweep_cursor'] ), 'purge deletes only temporary recovery options' );
check( in_array( array( 'tzsem_booking_recovery_expire', 'all' ), $unscheduled, true ), 'purge did not clear every expiry event' );
echo "CONNECTED_BOOKING_RECOVERY_TESTS_OK\n";
