<?php
/**
 * Shared in-memory WordPress shims for the issue #543 launch-gate suites in tests/security/.
 *
 * No WordPress install and no network. Options, filters and actions live in globals. Every transport the plugin
 * has (Central pairing, Central plan, hosted AI) is replaced through its filter, so no request leaves the process.
 * Admin handlers end in wp_safe_redirect() or wp_die(); the shims throw instead, so a test can read the outcome.
 * A small fake $wpdb answers the INSERT IGNORE / UPDATE claim of TZSEM_Signed_Request so the REST contract can run.
 *
 * Secrets are generated at run time by the suites and are never written into a file.
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', dirname( __DIR__ ) . '/' ); }

$GLOBALS['tz_opts']    = array();
$GLOBALS['tz_filters'] = array();
$GLOBALS['tz_actions'] = array();
$GLOBALS['tz_can']      = true;
$GLOBALS['tz_nonce_ok'] = true;
$GLOBALS['tz_pass']     = 0;
$GLOBALS['tz_fail']     = 0;

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['tz_opts'] ) ? $GLOBALS['tz_opts'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['tz_opts'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $dep = '', $autoload = 'yes' ) {
    if ( array_key_exists( $k, $GLOBALS['tz_opts'] ) ) { return false; }
    $GLOBALS['tz_opts'][ $k ] = $v;
    return true;
}
function delete_option( $k ) { unset( $GLOBALS['tz_opts'][ $k ] ); return true; }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['tz_filters'][ $tag ][] = $cb; return true; }
function remove_all_filters( $tag ) { unset( $GLOBALS['tz_filters'][ $tag ] ); return true; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['tz_actions'][ $tag ][] = $cb; return true; }
function do_action( $tag, ...$args ) { $GLOBALS['tz_did'][] = $tag; }
function apply_filters( $tag, $value, ...$args ) {
    foreach ( isset( $GLOBALS['tz_filters'][ $tag ] ) ? $GLOBALS['tz_filters'][ $tag ] : array() as $cb ) {
        $value = $cb( $value, ...$args );
    }
    return $value;
}
function wp_json_encode( $v ) { return json_encode( $v ); }
function __( $s, $d = '' ) { return $s; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function checked( $c, $cur = true, $echo = true ) { $r = $c ? " checked='checked'" : ''; if ( $echo ) { echo $r; } return $r; }
function current_user_can( $cap ) { return (bool) $GLOBALS['tz_can']; }
function check_admin_referer( $action = -1 ) { if ( ! $GLOBALS['tz_nonce_ok'] ) { throw new RuntimeException( 'wp_die' ); } return true; }
function wp_verify_nonce( $nonce, $action ) { return $GLOBALS['tz_nonce_ok'] && 'fixture-nonce' === $nonce && 'tzsem_ai_connector_admin' === $action; }
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) { return ''; }
function wp_unslash( $v ) { return $v; }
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
function sanitize_text_field( $s ) { return is_string( $s ) ? trim( strip_tags( $s ) ) : ''; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function get_bloginfo( $k = '' ) { return 'Test site'; }

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public $code;
        public $message;
        public $data;
        public function __construct( $code = '', $message = '', $data = '' ) { $this->code = $code; $this->message = $message; $this->data = $data; }
        public function get_error_code() { return $this->code; }
        public function get_error_data() { return $this->data; }
    }
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        public $data;
        public $status;
        public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
    }
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
    /** Enough of WP_REST_Request for the contract route: a raw body and parameters from the URL or the body. */
    class WP_REST_Request {
        private $body;
        private $params;
        public function __construct( $body = '', array $params = array() ) { $this->body = $body; $this->params = $params; }
        public function get_body() { return $this->body; }
        public function get_param( $k ) { return array_key_exists( $k, $this->params ) ? $this->params[ $k ] : null; }
        public function set_param( $k, $v ) { $this->params[ $k ] = $v; }
        public function get_params() { return $this->params; }
    }
}

/** Fake $wpdb for TZSEM_Signed_Request::claim_signature(): a claim row is created once, then refused while fresh. */
class TZSEM_Launch_Gate_Fake_DB {
    public $options = 'wp_options';
    public $last_error = '';
    public $rows    = array();
    public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
    public function esc_like( $s ) { return addcslashes( (string) $s, "_%\\\\" ); }
    /** Only the exact lease row is exposed; unrelated application reads stay in the test subclass. */
    public function get_var( $prepared ) {
        list( $sql, $args ) = $prepared;
        if ( 'SELECT option_value FROM %i WHERE option_name=%s' !== $sql || array( $this->options, TZSEM_AI_Pairing::LOCK_OPTION ) !== $args ) { return null; }
        $value = $GLOBALS['tz_opts'][ $args[1] ] ?? null;
        return null === $value ? null : (string) $value;
    }
    public function query( $prepared ) {
        list( $sql, $args ) = $prepared;
        // Exact pairing lease bookkeeping, separate from booking writes and signed request nonce claims.
        if ( 'INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)' === $sql && $args[0] === $this->options && $args[1] === TZSEM_AI_Pairing::LOCK_OPTION ) {
            if ( isset( $GLOBALS['tz_opts'][ $args[1] ] ) ) { return 0; }
            $GLOBALS['tz_opts'][ $args[1] ] = $args[2]; return 1;
        }
        if ( 'UPDATE %i SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=%s' === $sql && $args[0] === $this->options && $args[3] === TZSEM_AI_Pairing::LOCK_OPTION ) {
            if ( (string) ( $GLOBALS['tz_opts'][ $args[3] ] ?? '' ) !== $args[4] ) { return 0; }
            $GLOBALS['tz_opts'][ $args[3] ] = $args[1]; return 1;
        }
        if ( 'DELETE FROM %i WHERE option_name=%s AND BINARY option_value=%s' === $sql && $args[0] === $this->options && $args[1] === TZSEM_AI_Pairing::LOCK_OPTION ) {
            if ( (string) ( $GLOBALS['tz_opts'][ $args[1] ] ?? '' ) !== $args[2] ) { return 0; }
            unset( $GLOBALS['tz_opts'][ $args[1] ] ); return 1;
        }
        if ( 0 === strpos( $sql, 'INSERT IGNORE' ) ) {
            if ( isset( $this->rows[ $args[0] ] ) ) { return 0; }
            $this->rows[ $args[0] ] = $args[1];
            return 1;
        }
        if ( 0 === strpos( $sql, 'UPDATE' ) ) {
            $name = $args[1];
            if ( isset( $this->rows[ $name ] ) && (int) $this->rows[ $name ] <= (int) $args[2] ) { $this->rows[ $name ] = $args[0]; return 1; }
            return 0;
        }
        return 0; // DELETE (purge) and anything else
    }
}
$GLOBALS['wpdb'] = new TZSEM_Launch_Gate_Fake_DB();
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
function wp_cache_delete( $k, $g = '' ) { return true; }

/** One PASS/FAIL line per check, the same format the CI log gate reads. */
function lg_check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['tz_pass']++; } else { $GLOBALS['tz_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

/** Prints the totals and exits 1 on any failure. */
function lg_finish() {
    echo "\n{$GLOBALS['tz_pass']} passed, {$GLOBALS['tz_fail']} failed\n";
    exit( 0 === $GLOBALS['tz_fail'] ? 0 : 1 );
}

/** Runs an admin-post handler and returns 'redirect:<url>' or 'wp_die'. */
function lg_run_handler( $callable, array $post ) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $post + array( '_wpnonce' => 'fixture-nonce' );
    try {
        $callable();
    } catch ( RuntimeException $e ) {
        $_POST = array();
        return $e->getMessage();
    }
    $_POST = array();
    return 'returned';
}

/** The notice code a handler redirected to, or ''. */
function lg_notice( $outcome ) {
    if ( 0 !== strpos( (string) $outcome, 'redirect:' ) ) { return ''; }
    $q = array();
    parse_str( (string) parse_url( substr( $outcome, 9 ), PHP_URL_QUERY ), $q );
    return isset( $q['tzsem_ai'] ) ? (string) $q['tzsem_ai'] : '';
}

/**
 * Fake Titan Central for both routes. Holds the site's provisioned secret, the company each new code belongs to,
 * the plan, and what it should answer next. Pairing replies are signed exactly as central-pairing/1 requires.
 */
function lg_central_reset( $company ) {
    $GLOBALS['lg_central'] = array(
        'secret'   => bin2hex( random_bytes( 32 ) ),
        'company'  => $company,
        'plan'     => 'agent_team',
        'plan_http' => 200,
        'pair_http' => 200,
        'feature'  => 'https://superchargedat.work/api/tzfd/ai',
        'pairs'    => array(),
        'gets'     => array(),
        'lifetime' => 600,
    );
    $GLOBALS['tz_filters']['tzsem_central_site_secret']            = array( function () { return $GLOBALS['lg_central']['secret']; } );
    $GLOBALS['tz_filters']['tzsem_ai_pairing_transport']           = array( 'lg_central_pair' );
    $GLOBALS['tz_filters']['tzsem_central_entitlements_transport'] = array( 'lg_central_plan' );
}

function lg_central_pair( $raw, $request ) {
    $c = $GLOBALS['lg_central'];
    $GLOBALS['lg_central']['pairs'][] = $request;
    if ( 200 !== $c['pair_http'] ) { return array( 'status_code' => $c['pair_http'], 'body' => json_encode( array( 'error' => 'pairing_refused' ) ) ); }
    $sent = json_decode( $request['body'], true );
    $now  = time();
    $body = json_encode( array(
        'contract' => 'central-pairing/1', 'site' => $sent['site'], 'company_uuid' => $c['company'],
        'operations' => array( 'hosted.request', 'entitlements.read' ), 'nonce' => $sent['nonce'],
        'issued_at' => $now, 'expires_at' => $now + $c['lifetime'], 'feature_endpoint' => $c['feature'],
    ) );
    return array( 'status_code' => 200, 'body' => $body, 'headers' => array(
        'X-TZFD-Timestamp' => (string) $now, 'X-TZFD-Nonce' => $sent['nonce'],
        'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $c['secret'], (string) $now, $sent['nonce'], $body ),
    ) );
}

function lg_central_plan( $raw, $request ) {
    $c = $GLOBALS['lg_central'];
    $GLOBALS['lg_central']['gets'][] = $request;
    if ( 200 !== $c['plan_http'] ) { return array( 'status_code' => $c['plan_http'], 'body' => json_encode( array( 'error' => 'unauthenticated' ) ) ); }
    // Signed as Supercharged signs plan replies (server PR #1018); an unsigned paid level is refused (issue #551).
    $body  = json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => $request['headers']['X-TZFD-Site'], 'plan_level' => $c['plan'] ) );
    $ts    = (string) time();
    $nonce = $request['headers']['X-TZFD-Nonce'];
    return array( 'status_code' => 200, 'body' => $body, 'headers' => array(
        'X-TZFD-Contract' => 'tzfd-entitlements/1', 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce,
        'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $c['secret'], $ts, $nonce, $body ),
    ) );
}

/**
 * Fake hosted AI service (tzsem-ai/1). $GLOBALS['lg_hosted'] is null (offline), an array of overrides, or a callable.
 * Replies are signed with the secret Central provisioned, over "<timestamp>.<nonce>.<body>", echoing the nonce.
 */
function lg_hosted_reset() {
    $GLOBALS['lg_hosted']      = array();
    $GLOBALS['lg_hosted_reqs'] = array();
    $GLOBALS['tz_filters']['tzsem_ai_connector_transport'] = array( 'lg_hosted_transport' );
}

function lg_hosted_transport( $raw, $request ) {
    $GLOBALS['lg_hosted_reqs'][] = $request;
    $o = $GLOBALS['lg_hosted'];
    if ( null === $o ) { return array( 'error' => 'offline' ); }
    if ( is_callable( $o ) ) { return $o( $request ); }
    return lg_hosted_reply( $request, $o );
}

function lg_hosted_reply( array $request, array $o = array() ) {
    $sent   = json_decode( $request['body'], true );
    $ts     = isset( $o['ts'] ) ? $o['ts'] : (string) time();
    $nonce  = isset( $o['nonce'] ) ? $o['nonce'] : $request['headers']['X-TZFD-Nonce'];
    $json   = isset( $o['json'] ) ? $o['json'] : array(
        'contract' => 'tzsem-ai/1', 'site' => isset( $o['site'] ) ? $o['site'] : $sent['site'],
        'status' => isset( $o['status'] ) ? $o['status'] : 'ok',
        'data' => isset( $o['data'] ) ? $o['data'] : array( 'answer' => 'We open at 8.' ),
    );
    $body   = isset( $o['body'] ) ? $o['body'] : json_encode( $json );
    $secret = isset( $o['secret'] ) ? $o['secret'] : $GLOBALS['lg_central']['secret'];
    return array(
        'status_code' => isset( $o['code'] ) ? $o['code'] : 200,
        'headers'     => array( 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce, 'X-TZFD-Signature' => isset( $o['sig'] ) ? $o['sig'] : TZSEM_AI_Connector::sign( $secret, $ts, $nonce, $body ) ),
        'body'        => $body,
    );
}

/** Loads the plugin classes the launch-gate suites use. */
function lg_load_plugin() {
    $inc = dirname( __DIR__, 3 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
    require_once $inc . 'class-tzsem-ai-services.php';
    require_once $inc . 'class-tzsem-ai-connector.php';
    require_once $inc . 'class-tzsem-central-tenant.php';
    require_once $inc . 'class-tzsem-ai-pairing.php';
    require_once $inc . 'class-tzsem-central-entitlements.php';
    require_once $inc . 'class-tzsem-ai-services-page.php';
    return $inc;
}
