<?php
/**
 * Customer portal forgery checks (issue #581): the one-time sign-in link, sign-out and the sign-in request each
 * refuse a forged or replayed request and change nothing. Runs inside WordPress as a guest, in-process:
 *   wp eval-file tests/runtime/portal-csrf-wp-tests.php
 * wp_die() and redirects are captured instead of ending the process. No mail is sent: wp_mail is captured.
 * Output: one line per check, "PASS|FAIL name -- detail", then a summary. Like the other extra WordPress files it
 * exits normally either way, so the CI step gates on FAIL lines and the files after this one still run. Not shipped.
 */

$local_cli = defined( 'ABSPATH' ) && defined( 'WP_CLI' ) && WP_CLI && defined( 'DB_NAME' ) && defined( 'DB_HOST' );
$ordinary_fixture = $local_cli &&
    preg_match( '/^(?:tzsem_rt_[A-Za-z0-9_]+|wp_fd_ci)$/D', DB_NAME ) &&
    preg_match( '/^(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?$/D', DB_HOST ) &&
    in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true );
$full_fixture = false;
$full_socket = '/tmp/tzsem-sentinel-mariadb/mysqld.sock';
// Dedicated installed-ZIP clone: only the measured namespace, exact disposable DB and test-only observer.
if ( $local_cli && '1' === getenv( 'TZSEM_FULL_FREE_ACCEPTANCE' ) &&
     preg_match( '/^[a-f0-9]{40}$/D', (string) getenv( 'TZSEM_FULL_SOURCE_SHA' ) ) &&
     preg_match( '/^[a-f0-9]{64}$/D', (string) getenv( 'CANDIDATE_ZIP_SHA' ) ) &&
     defined( 'TZSEM_FULL_EGRESS_OBSERVER_ACTIVE' ) && true === TZSEM_FULL_EGRESS_OBSERVER_ACTIVE &&
     defined( 'DB_USER' ) && preg_match( '/^tzsem_full_(fresh|upgraded)_([a-f0-9]{12})$/D', DB_NAME, $full_db ) &&
     $full_db[1] === getenv( 'CANDIDATE_STAGE' ) && $full_db[2] === getenv( 'TZSEM_FULL_PORTAL_FIXTURE' ) &&
     'tzfull_' . $full_db[2] === DB_USER && 'localhost:' . $full_socket === DB_HOST &&
     file_exists( $full_socket ) && 'socket' === filetype( $full_socket ) && realpath( $full_socket ) === $full_socket &&
     preg_match( '~^/tmp/tzsem-full\.[A-Za-z0-9]{6}/wp/$~D', ABSPATH ) &&
     realpath( ABSPATH ) === rtrim( ABSPATH, '/' ) && ! is_link( rtrim( ABSPATH, '/' ) ) && ! is_link( dirname( rtrim( ABSPATH, '/' ) ) ) &&
     is_file( ABSPATH . 'wp-config.php' ) && ! is_link( ABSPATH . 'wp-config.php' ) &&
     is_file( ABSPATH . 'wp-content/mu-plugins/zzz-tzsem-full-egress-observer.php' ) && ! is_link( ABSPATH . 'wp-content/mu-plugins/zzz-tzsem-full-egress-observer.php' ) &&
     'tzsem-fixture.test' === gethostname() &&
     preg_match( '/^uts:\[[0-9]+\]$/D', (string) getenv( 'TZSEM_OUTER_UTS' ) ) &&
     preg_match( '/^net:\[[0-9]+\]$/D', (string) getenv( 'TZSEM_OUTER_NET' ) ) &&
     is_link( '/proc/self/ns/uts' ) && is_link( '/proc/self/ns/net' ) ) {
    $uts = readlink( '/proc/self/ns/uts' ); $net = readlink( '/proc/self/ns/net' );
    $full_url = 'http://127.0.0.1:' . ( 'fresh' === $full_db[1] ? '8094' : '8095' );
    $full_fixture = is_string( $uts ) && is_string( $net ) && preg_match( '/^uts:\[[0-9]+\]$/D', $uts ) &&
        preg_match( '/^net:\[[0-9]+\]$/D', $net ) && $uts !== getenv( 'TZSEM_OUTER_UTS' ) && $net !== getenv( 'TZSEM_OUTER_NET' ) &&
        rtrim( home_url(), '/' ) === $full_url && rtrim( site_url(), '/' ) === $full_url;
}
if ( ! $ordinary_fixture && ! $full_fixture ) {
	echo "FAIL harness -- disposable loopback WP-CLI required\n";
	exit( 1 );
}

$GLOBALS['tzsem_pc'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_pc_check( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_pc'][ $ok ? 'PASS' : 'FAIL' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

if ( ! class_exists( 'TZSEM_Client_Portal' ) || ! class_exists( 'TZSEM_Scoped_Store' ) ) {
	tzsem_pc_check( 'portal-csrf: client portal classes are loaded', false );
echo "Summary (portal-csrf-wp): 0 passed, 1 failed\n";
	return;
}

/** Thrown by the captured wp_die() and redirect, so the handler stops where it would have exited. */
final class TZSEM_Portal_Csrf_Stop extends Exception {
	public $kind;
	public $status;
	public $body;
	public function __construct( $kind, $status, $body ) {
		parent::__construct( $kind );
		$this->kind   = $kind;
		$this->status = (int) $status;
		$this->body   = (string) $body;
	}
}

wp_set_current_user( 0 );
$pc_company = (int) TZSEM_Scoped_Store::company_id();
tzsem_pc_check( 'portal-csrf: the guest request resolves a company', $pc_company > 0, 'company=' . $pc_company );

$pc_portal = new TZSEM_Client_Portal();
$pc_mail   = 0;
$pc_die    = static function () {
	return static function ( $message, $title = '', $args = array() ) {
		$status = is_array( $args ) && isset( $args['response'] ) ? $args['response'] : 500;
		throw new TZSEM_Portal_Csrf_Stop( 'die', $status, is_scalar( $message ) ? $message : '' );
	};
};
$pc_redirect = static function ( $location, $status ) {
	throw new TZSEM_Portal_Csrf_Stop( 'redirect', $status, (string) $location );
};
$pc_no_mail = static function ( $null ) use ( &$pc_mail ) {
	$pc_mail++;
	return true;
};
add_filter( 'wp_die_handler', $pc_die, PHP_INT_MAX );
add_filter( 'wp_die_ajax_handler', $pc_die, PHP_INT_MAX );
// WP-CLI hooks wp_redirect itself and answers false, so capture the location before it runs.
add_filter( 'wp_redirect', $pc_redirect, PHP_INT_MIN, 2 );
add_filter( 'pre_wp_mail', $pc_no_mail, PHP_INT_MAX );

$pc_saved = array( $_GET, $_POST, $_COOKIE, $_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['REMOTE_ADDR'] ?? null );

/** Runs one handler with a simulated request; returns the stop it ended with, or null if it returned. */
$pc_run = static function ( $method, $handler, array $get, array $post, array $cookie ) use ( $pc_portal ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_GET    = $get;
	$_POST   = $post;
	$_COOKIE = $cookie;
	try {
		$pc_portal->$handler();
	} catch ( TZSEM_Portal_Csrf_Stop $stop ) {
		return $stop;
	}
	return null;
};
$pc_is = static function ( $stop, $kind, $needle = '' ) {
	return $stop instanceof TZSEM_Portal_Csrf_Stop && $kind === $stop->kind && ( '' === $needle || false !== strpos( $stop->body, $needle ) );
};
$pc_link = static function ( $token ) {
	return TZSEM_Portal_Identity_Store::read( 'link', $token );
};
$pc_new_link = static function ( $email ) use ( $pc_company ) {
	$token = wp_generate_password( 40, false, false );
	TZSEM_Portal_Identity_Store::create( 'link', $token, array( 'email' => $email, 'company_id' => $pc_company ), TZSEM_Client_Portal::LINK_TTL );
	return $token;
};
$pc_sessions = static function () {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read of stored transients.
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( TZSEM_Portal_Identity_Store::PREFIX . 'session_' ) . '%' ) );
};
$pc_email = 'portal-csrf-' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '@example.test';
$pc_login = TZSEM_Client_Portal::PARAM_LOGIN;

/* ---- One-time sign-in link ---- */
$pc_token = $pc_new_link( $pc_email );
$pc_other = $pc_new_link( $pc_email );
$pc_count = $pc_sessions();

$stop = $pc_run( 'GET', 'handle_login_link', array( $pc_login => $pc_token ), array(), array() );
tzsem_pc_check( 'L1 opening the emailed link shows a confirmation form', $pc_is( $stop, 'die', 'Sign in' ) && 200 === $stop->status );
preg_match( '/name="_wpnonce" value="([^"]+)"/', $pc_is( $stop, 'die' ) ? $stop->body : '', $m );
$pc_nonce = $m[1] ?? '';
tzsem_pc_check( 'L1 the confirmation form carries a nonce', '' !== $pc_nonce );
tzsem_pc_check( 'L1 opening the link does not use it up (prefetch safe)', is_array( $pc_link( $pc_token ) ) );
tzsem_pc_check( 'L1 opening the link opens no session', $pc_count === $pc_sessions(), 'before=' . var_export( $pc_count, true ) );

$stop = $pc_run( 'POST', 'handle_login_link', array(), array( $pc_login => $pc_token, '_wpnonce' => 'forged' ), array() );
tzsem_pc_check( 'L2 a confirmation with a forged nonce is sent to the expired notice', $pc_is( $stop, 'redirect', 'expired' ) );
tzsem_pc_check( 'L2 a forged confirmation leaves the link unused and opens no session', is_array( $pc_link( $pc_token ) ) && $pc_count === $pc_sessions() );

$stop = $pc_run( 'POST', 'handle_login_link', array(), array( $pc_login => $pc_token ), array() );
tzsem_pc_check( 'L3 a confirmation with no nonce is refused', $pc_is( $stop, 'redirect', 'expired' ) && is_array( $pc_link( $pc_token ) ) );

$stop = $pc_run( 'POST', 'handle_login_link', array(), array( $pc_login => $pc_other, '_wpnonce' => $pc_nonce ), array() );
tzsem_pc_check( 'L4 a nonce issued for one link cannot confirm another link', $pc_is( $stop, 'redirect', 'expired' ) && is_array( $pc_link( $pc_other ) ) && $pc_count === $pc_sessions() );

$stop = $pc_run( 'POST', 'handle_login_link', array(), array( $pc_login => 'NoSuchToken' . substr( md5( uniqid( '', true ) ), 0, 20 ), '_wpnonce' => $pc_nonce ), array() );
tzsem_pc_check( 'L5 an unknown token is refused', $pc_is( $stop, 'redirect', 'expired' ) && $pc_count === $pc_sessions() );

$stop = $pc_run( 'POST', 'handle_login_link', array(), array( $pc_login => $pc_token, '_wpnonce' => $pc_nonce ), array() );
tzsem_pc_check( 'L6 the confirmed link signs in and returns to the portal', $pc_is( $stop, 'redirect' ) && false === strpos( $stop->body, 'expired' ) );
tzsem_pc_check( 'L6 the confirmed link is used up', false === $pc_link( $pc_token ) );
tzsem_pc_check( 'L6 exactly one session is opened', null === $pc_count || $pc_count + 1 === $pc_sessions(), 'after=' . var_export( $pc_sessions(), true ) );

$stop = $pc_run( 'POST', 'handle_login_link', array(), array( $pc_login => $pc_token, '_wpnonce' => $pc_nonce ), array() );
tzsem_pc_check( 'L7 replaying the same confirmation is refused', $pc_is( $stop, 'redirect', 'expired' ) && ( null === $pc_count || $pc_count + 1 === $pc_sessions() ) );
TZSEM_Portal_Identity_Store::revoke( 'link', $pc_other );

/* ---- Sign-out ---- */
$pc_session = TZSEM_Client_Portal::open_session( array( 'email' => $pc_email, 'company_id' => $pc_company ) );
$pc_victim  = TZSEM_Client_Portal::open_session( array( 'email' => 'other-' . $pc_email, 'company_id' => $pc_company ) );
$pc_alive   = static function ( $session ) {
	return is_array( TZSEM_Portal_Identity_Store::read( 'session', $session ) );
};
$pc_proof   = static function ( $session ) {
	return hash_hmac( 'sha256', 'logout|' . $session, wp_salt( 'auth' ) );
};
$pc_cookie  = array( TZSEM_Client_Portal::COOKIE => $pc_session );
$pc_out     = wp_create_nonce( TZSEM_Client_Portal::NONCE_LOGOUT );
$pc_action  = TZSEM_Client_Portal::PARAM_LOGOUT;

$stop = $pc_run( 'GET', 'handle_logout', array( 'action' => $pc_action, '_wpnonce' => $pc_out ), array(), $pc_cookie );
tzsem_pc_check( 'O1 a sign-out link opened with GET is refused', $pc_is( $stop, 'die' ) && 403 === $stop->status && $pc_alive( $pc_session ) );

$stop = $pc_run( 'POST', 'handle_logout', array(), array( 'action' => $pc_action, '_wpnonce' => 'forged', 'tzsem_logout_proof' => $pc_proof( $pc_session ) ), $pc_cookie );
tzsem_pc_check( 'O2 a sign-out with a forged nonce is refused', $pc_is( $stop, 'die' ) && 403 === $stop->status && $pc_alive( $pc_session ) );

$stop = $pc_run( 'POST', 'handle_logout', array(), array( 'action' => $pc_action, '_wpnonce' => $pc_out ), $pc_cookie );
tzsem_pc_check( 'O3 a cross-site sign-out with the shared guest nonce but no session proof is refused', $pc_is( $stop, 'die' ) && 403 === $stop->status && $pc_alive( $pc_session ) );

$stop = $pc_run( 'POST', 'handle_logout', array(), array( 'action' => $pc_action, '_wpnonce' => $pc_out, 'tzsem_logout_proof' => $pc_proof( $pc_victim ) ), $pc_cookie );
tzsem_pc_check( 'O4 a proof made for another session is refused', $pc_is( $stop, 'die' ) && 403 === $stop->status && $pc_alive( $pc_session ) && $pc_alive( $pc_victim ) );

$stop = $pc_run( 'POST', 'handle_logout', array(), array( 'action' => $pc_action, '_wpnonce' => $pc_out, 'tzsem_logout_proof' => $pc_proof( $pc_session ) ), $pc_cookie );
tzsem_pc_check( 'O5 a genuine sign-out ends only that session', $pc_is( $stop, 'redirect' ) && ! $pc_alive( $pc_session ) && $pc_alive( $pc_victim ) );
TZSEM_Portal_Identity_Store::revoke( 'session', $pc_victim );

/* ---- Sign-in request ---- */
$pc_ip_key = TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::IP_THROTTLE_PREFIX, md5( '198.51.100.7' ) );
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-rate-limit.php';
TZSEM_Rate_Limit::release( $pc_ip_key );
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
$pc_mail = 0;
$stop = $pc_run( 'GET', 'handle_request', array( 'action' => TZSEM_Client_Portal::ACTION_REQUEST, 'email' => $pc_email ), array(), array() );
tzsem_pc_check( 'Q1 a sign-in request sent with GET is refused', $pc_is( $stop, 'die' ) && 405 === $stop->status && 0 === $pc_mail );

$stop = $pc_run( 'POST', 'handle_request', array(), array( 'action' => TZSEM_Client_Portal::ACTION_REQUEST, '_wpnonce' => 'forged', 'email' => $pc_email ), array() );
tzsem_pc_check( 'Q2 a cross-site sign-in request with a forged nonce is refused', $pc_is( $stop, 'redirect', 'invalid' ) );
tzsem_pc_check( 'Q2 a forged sign-in request sends no mail and does not use the address limit', 0 === $pc_mail && false === get_option( TZSEM_Rate_Limit::option_name( $pc_ip_key ), false ) );
TZSEM_Rate_Limit::release( $pc_ip_key );

/* ---- Restore ---- */
remove_filter( 'wp_die_handler', $pc_die, PHP_INT_MAX );
remove_filter( 'wp_die_ajax_handler', $pc_die, PHP_INT_MAX );
remove_filter( 'wp_redirect', $pc_redirect, PHP_INT_MIN );
remove_filter( 'pre_wp_mail', $pc_no_mail, PHP_INT_MAX );
list( $_GET, $_POST, $_COOKIE ) = $pc_saved;
if ( null === $pc_saved[3] ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $pc_saved[3]; }

if ( null === $pc_saved[4] ) { unset( $_SERVER['REMOTE_ADDR'] ); } else { $_SERVER['REMOTE_ADDR'] = $pc_saved[4]; }
TZSEM_Portal_Identity_Store::erase_for( $pc_email );
TZSEM_Portal_Identity_Store::erase_for( 'other-' . $pc_email );
echo 'Summary (portal-csrf-wp): ' . $GLOBALS['tzsem_pc']['PASS'] . ' passed, ' . $GLOBALS['tzsem_pc']['FAIL'] . " failed\n";
