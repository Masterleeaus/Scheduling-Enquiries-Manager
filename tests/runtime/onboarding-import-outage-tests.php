<?php
/**
 * Real-WordPress outage checks for the service imports in the setup wizard (issue #447, child of #340).
 *
 * The wizard reads services from a web page the administrator names (wp_safe_remote_get) and from a CSV upload.
 * When the page fetch fails, is refused or is oversized, and when the upload is bad, the wizard must return a
 * user-facing error, leave the draft's service candidates as they were, and leave normal booking working.
 *
 * Failures are simulated with pre_http_request, so no request leaves the sandbox. The page target is example.com, a
 * reserved domain. wp_safe_remote_get checks the host before that filter runs. If the sandbox cannot resolve
 * example.com, the page cases are reported as SKIP, not PASS. The private-address case (10.255.255.1) needs no DNS.
 *
 * Limits of this check:
 * - pre_http_request bypasses WordPress's limit_response_size. The oversize case therefore proves only the wizard's
 *   own MAX_HTML guard, not what WordPress does with a page larger than limit_response_size on the wire.
 * - is_uploaded_file() is false for any file this process creates, so an accepted upload cannot be driven in-process.
 *   The upload cases here are all refused. The accepted-upload path is not covered by this file.
 *
 * Runs inside a disposable WordPress site, via WP-CLI, from tests/runtime/run-wp-runtime.sh:
 *   wp eval-file tests/runtime/onboarding-import-outage-tests.php --user=1
 * Output: one line per check, "PASS|FAIL|SKIP name -- detail". The summary line is last.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_obo'] = array( 'PASS' => 0, 'FAIL' => 0, 'SKIP' => 0 );

function tzsem_obo_out( $status, $name, $detail = '' ) {
	$GLOBALS['tzsem_obo'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return 'PASS' === $status;
}

function tzsem_obo_ok( $name, $ok, $detail = '' ) {
	return tzsem_obo_out( $ok ? 'PASS' : 'FAIL', $name, $detail );
}

function tzsem_obo_skip( $name, $why ) {
	tzsem_obo_out( 'SKIP', $name, $why );
}

function tzsem_obo_response( $code, $body ) {
	return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}

function tzsem_obo_summary_and_exit() {
	echo 'Summary (onboarding-import-outage): ' . (int) $GLOBALS['tzsem_obo']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_obo']['FAIL'] . ' failed, ' . (int) $GLOBALS['tzsem_obo']['SKIP'] . " skipped\n";
	exit( (int) $GLOBALS['tzsem_obo']['FAIL'] > 0 ? 1 : 0 );
}

$tzsem_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array(
	'class-tzsem-tables.php', 'class-tzsem-intake-mode.php', 'class-tzsem-final-booking-write.php',
	'class-tzsem-transaction-storage.php', 'class-tzsem-booking-create-transaction.php', 'class-tzsem-scoped-store.php',
) as $tzsem_file ) {
	if ( is_readable( $tzsem_inc . $tzsem_file ) ) {
		require_once $tzsem_inc . $tzsem_file;
	}
}

if ( ! class_exists( 'TZSEM_Onboarding' ) || ! class_exists( 'TZSEM_Scoped_Store' ) || ! class_exists( 'TZSEM_Booking_Create_Transaction' ) ) {
	tzsem_obo_ok( 'onboarding-import: setup wizard and booking classes are loaded', false, 'a required class is missing from the active plugin' );
	tzsem_obo_summary_and_exit();
}

global $wpdb, $tzsem_addons_objs_list;
wp_set_current_user( 1 );

$tzsem_obo_company = (int) TZSEM_Scoped_Store::company_id();
tzsem_obo_ok( 'onboarding-import: a company resolves for the administrator', $tzsem_obo_company > 0, 'company=' . $tzsem_obo_company );
if ( $tzsem_obo_company < 1 ) {
	tzsem_obo_summary_and_exit();
}

$tzsem_obo_bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$tzsem_obo_orig_draft = TZSEM_Scoped_Store::get( TZSEM_Onboarding::DRAFT, array() );
$tzsem_obo_orig_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
$_SERVER['REQUEST_METHOD'] = 'POST';
$tzsem_obo_nonce = wp_create_nonce( 'tz_sem_setup' );

// The handler ends with wp_safe_redirect() + exit, and with wp_die() on bad input. Both are turned into exceptions here,
// so each case returns to this file. The redirect filter runs before the exit, so the step and error are still seen.
$tzsem_obo_redirect = function ( $location ) {
	throw new RuntimeException( 'REDIRECT ' . $location );
};
add_filter( 'wp_redirect', $tzsem_obo_redirect, 1 );

$tzsem_obo_die = function () {
	return function ( $message ) {
		throw new RuntimeException( 'DIE ' . wp_strip_all_tags( (string) $message ) );
	};
};
add_filter( 'wp_die_handler', $tzsem_obo_die );

// Simulated page responses. Only the mode changes between cases; every request is answered here, none leaves the sandbox.
$tzsem_obo_mode  = 'transport';
$tzsem_obo_calls = 0;
$tzsem_obo_http  = function ( $pre, $args, $url ) use ( &$tzsem_obo_mode, &$tzsem_obo_calls ) {
	$tzsem_obo_calls++;
	switch ( $tzsem_obo_mode ) {
		case 'transport':
			return new WP_Error( 'http_request_failed', 'simulated page outage' );
		case 'http500':
			return tzsem_obo_response( 500, '<html>server error</html>' );
		case 'oversize':
			return tzsem_obo_response( 200, str_repeat( 'x', TZSEM_Onboarding::MAX_HTML + 1 ) );
		default:
			return tzsem_obo_response( 200, '<ul><li>Drain clearing $80</li></ul>' );
	}
};
add_filter( 'pre_http_request', $tzsem_obo_http, 10, 3 );

$tzsem_obo_fetch_msg = 'The service web page could not be fetched safely.';
$tzsem_obo_size_msg  = 'Invalid service web page response.';
$tzsem_obo_csv_msg   = 'Invalid CSV upload. Select a CSV file up to 256 KB.';
$tzsem_obo_page      = 'https://example.com/services';
$tzsem_obo_resolves  = (bool) wp_http_validate_url( $tzsem_obo_page );

/** Runs the setup handler for one POST. Returns the redirect step and error, or the wp_die message. */
function tzsem_obo_run( array $post, array $files ) {
	global $tzsem_addons_objs_list;
	$_POST    = $post;
	$_REQUEST = $post;
	$_FILES   = $files;
	$obo      = isset( $tzsem_addons_objs_list['tzsem-Onboarding'] ) ? $tzsem_addons_objs_list['tzsem-Onboarding'] : new TZSEM_Onboarding();
	try {
		$obo->handle_post();
		return array( 'outcome' => 'returned', 'step' => '', 'error' => '' );
	} catch ( RuntimeException $e ) {
		$msg = $e->getMessage();
		if ( 0 === strpos( $msg, 'REDIRECT ' ) ) {
			parse_str( (string) wp_parse_url( substr( $msg, 9 ), PHP_URL_QUERY ), $query );
			return array(
				'outcome' => 'redirect',
				'step'    => (string) ( $query['step'] ?? '' ),
				'error'   => isset( $query['error'] ) ? rawurldecode( (string) $query['error'] ) : '',
			);
		}
		return array( 'outcome' => 'died', 'step' => '', 'error' => substr( $msg, 4 ) );
	}
}

/** Puts a known candidate list in the draft, so a later change to it is visible. Returns the seeded list. */
function tzsem_obo_seed() {
	$draft               = TZSEM_Onboarding::draft();
	$draft['candidates'] = array( array( 'name' => 'Outage baseline service', 'price' => '', 'source' => 'typed' ) );
	TZSEM_Scoped_Store::update( TZSEM_Onboarding::DRAFT, $draft );
	return $draft['candidates'];
}

/** Writes one booking through the same transaction the customer form uses. Returns its status and the row change. */
function tzsem_obo_booking( $wpdb, $bookings, $company ) {
	$email  = 'obo-' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '@example.test';
	$params = array( 'formid' => 1, 'name' => 'Outage Customer', 'email' => $email, 'notes' => 'outage runtime check' );
	$row    = array(
		'formid' => 1, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1',
		'notifyto' => $email, 'posted_data' => serialize( $params ), 'data' => 'OUTAGE CUSTOMER', 'whoadded' => '1', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- posted_data holds the plugin's own PHP-serialized format
	);
	$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $bookings ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw table count, bypasses the object cache
	$res    = TZSEM_Booking_Create_Transaction::create( $wpdb, $company, $row, $params, TZSEM_Intake_Mode::MODE_INSTANT );
	$after  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $bookings ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw table count, bypasses the object cache
	return array( 'status' => (string) ( $res['status'] ?? 'none' ), 'added' => $after - $before );
}

/**
 * One failure case: the import must return the expected error with the draft unchanged, make the expected number of
 * HTTP calls (null = not asserted), and normal booking must still succeed with exactly one new row.
 */
$tzsem_obo_failure = function ( $label, $mode, array $post, array $files, $expect_error, $expect_calls ) use ( $wpdb, $tzsem_obo_bookings, $tzsem_obo_company, $tzsem_obo_nonce, &$tzsem_obo_mode, &$tzsem_obo_calls ) {
	$seed                = tzsem_obo_seed();
	$tzsem_obo_mode       = $mode;
	$tzsem_obo_calls      = 0;
	$post['tz_sem_setup_action'] = 'sources';
	$post['tz_sem_setup_nonce']  = $tzsem_obo_nonce;
	$out                 = tzsem_obo_run( $post, $files );
	$draft_after         = TZSEM_Onboarding::draft()['candidates'];
	$calls_ok            = null === $expect_calls || $expect_calls === $tzsem_obo_calls;
	$detail              = 'outcome=' . $out['outcome'] . ' step=' . $out['step'] . ' error=' . var_export( $out['error'], true ) . ' calls=' . $tzsem_obo_calls;
	tzsem_obo_ok( "onboarding-import: {$label} returns a user-facing error", 'redirect' === $out['outcome'] && '2' === $out['step'] && $expect_error === $out['error'], $detail );
	if ( null !== $expect_calls ) {
		tzsem_obo_ok( "onboarding-import: {$label} makes {$expect_calls} HTTP call(s)", $calls_ok, 'calls=' . $tzsem_obo_calls );
	}
	tzsem_obo_ok( "onboarding-import: {$label} leaves the draft service list unchanged", $draft_after === $seed, 'candidates=' . count( (array) $draft_after ) );
	$bk = tzsem_obo_booking( $wpdb, $tzsem_obo_bookings, $tzsem_obo_company );
	tzsem_obo_ok( "onboarding-import: {$label} leaves normal booking working", 'success' === $bk['status'] && 1 === $bk['added'], 'status=' . $bk['status'] . ' rows_added=' . $bk['added'] );
};

$tzsem_obo_page_post = array( 'sources' => array( 'url' ), 'web_url' => $tzsem_obo_page );

// Positive controls: the same handler, with the same stubs, succeeds on a normal request. Without these, the failure
// results above would not show that the handler works at all.
$tzsem_obo_mode  = 'ok';
$tzsem_obo_calls = 0;
if ( $tzsem_obo_resolves ) {
	$out = tzsem_obo_run( array( 'tz_sem_setup_action' => 'sources', 'tz_sem_setup_nonce' => $tzsem_obo_nonce ) + $tzsem_obo_page_post, array() );
	$names = array_column( (array) TZSEM_Onboarding::draft()['candidates'], 'name' );
	tzsem_obo_ok( 'onboarding-import: control, a normal page fetch moves to step 3 with no error', 'redirect' === $out['outcome'] && '3' === $out['step'] && '' === $out['error'], 'step=' . $out['step'] . ' error=' . var_export( $out['error'], true ) );
	tzsem_obo_ok( 'onboarding-import: control, the page service is read into the draft', in_array( 'Drain clearing', $names, true ), 'names=' . implode( '|', $names ) );
} else {
	tzsem_obo_skip( 'onboarding-import: control, normal page fetch', 'example.com is refused or does not resolve here, so the page path cannot be exercised' );
}
$tzsem_obo_mode = 'transport';
$out = tzsem_obo_run( array( 'tz_sem_setup_action' => 'sources', 'tz_sem_setup_nonce' => $tzsem_obo_nonce, 'sources' => array( 'site' ) ), array() );
tzsem_obo_ok( 'onboarding-import: control, a calendar-only import moves to step 3 with no error', 'redirect' === $out['outcome'] && '3' === $out['step'] && '' === $out['error'], 'step=' . $out['step'] . ' error=' . var_export( $out['error'], true ) );

// Page failures. Each case needs example.com to resolve; the private-address case does not.
if ( $tzsem_obo_resolves ) {
	$tzsem_obo_failure( 'failed page fetch (transport error)', 'transport', $tzsem_obo_page_post, array(), $tzsem_obo_fetch_msg, 1 );
	$tzsem_obo_failure( 'failed page fetch (HTTP 500)', 'http500', $tzsem_obo_page_post, array(), $tzsem_obo_fetch_msg, 1 );
	$tzsem_obo_failure( 'oversized page fetch', 'oversize', $tzsem_obo_page_post, array(), $tzsem_obo_size_msg, 1 );
} else {
	foreach ( array( 'failed page fetch (transport error)', 'failed page fetch (HTTP 500)', 'oversized page fetch' ) as $tzsem_obo_skipped ) {
		tzsem_obo_skip( "onboarding-import: {$tzsem_obo_skipped}", 'example.com is refused or does not resolve here' );
	}
}

// A private address is refused by wp_safe_remote_get before any request is made, whatever the stub would return.
$tzsem_obo_failure( 'page on a private address (unroutable)', 'transport', array( 'sources' => array( 'url' ), 'web_url' => 'https://10.255.255.1/services' ), array(), $tzsem_obo_fetch_msg, null );

// Bad CSV uploads. Each is refused before any parsing. None of them makes an HTTP call.
$tzsem_obo_csv_post = array( 'sources' => array( 'csv' ) );
$tzsem_obo_failure( 'CSV step with no file', 'transport', $tzsem_obo_csv_post, array(), $tzsem_obo_csv_msg, 0 );
$tzsem_obo_failure( 'CSV upload with a PHP upload error', 'transport', $tzsem_obo_csv_post, array(
	'services_csv' => array( 'name' => 'services.csv', 'type' => 'text/csv', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0 ),
), $tzsem_obo_csv_msg, 0 );
$tzsem_obo_failure( 'CSV upload with a non-CSV name', 'transport', $tzsem_obo_csv_post, array(
	'services_csv' => array( 'name' => 'services.txt', 'type' => 'text/plain', 'tmp_name' => '/nonexistent/tzsem-outage-447.txt', 'error' => 0, 'size' => 40 ),
), $tzsem_obo_csv_msg, 0 );
$tzsem_obo_failure( 'CSV upload over the size limit', 'transport', $tzsem_obo_csv_post, array(
	'services_csv' => array( 'name' => 'services.csv', 'type' => 'text/csv', 'tmp_name' => '/nonexistent/tzsem-outage-447.csv', 'error' => 0, 'size' => TZSEM_Onboarding::MAX_CSV + 1 ),
), $tzsem_obo_csv_msg, 0 );
$tzsem_obo_failure( 'empty CSV upload', 'transport', $tzsem_obo_csv_post, array(
	'services_csv' => array( 'name' => 'services.csv', 'type' => 'text/csv', 'tmp_name' => '/nonexistent/tzsem-outage-447.csv', 'error' => 0, 'size' => 0 ),
), $tzsem_obo_csv_msg, 0 );

// A real local CSV that was not sent by an HTTP upload. is_uploaded_file() refuses it, which is the rule being tested.
$tzsem_obo_local_csv = tempnam( sys_get_temp_dir(), 'tzsemobo' );
if ( false !== $tzsem_obo_local_csv ) {
	file_put_contents( $tzsem_obo_local_csv, "name,price\nDrain clearing,80\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary test fixture
	$tzsem_obo_failure( 'CSV that was not an HTTP upload', 'transport', $tzsem_obo_csv_post, array(
		'services_csv' => array( 'name' => 'services.csv', 'type' => 'text/csv', 'tmp_name' => $tzsem_obo_local_csv, 'error' => 0, 'size' => filesize( $tzsem_obo_local_csv ) ),
	), $tzsem_obo_csv_msg, 0 );
	unlink( $tzsem_obo_local_csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes the temporary test fixture
} else {
	tzsem_obo_skip( 'onboarding-import: CSV that was not an HTTP upload', 'could not create a temporary file' );
}

// Clean up: remove the hooks, restore the request globals and the draft this check found.
remove_filter( 'pre_http_request', $tzsem_obo_http, 10 );
remove_filter( 'wp_redirect', $tzsem_obo_redirect, 1 );
remove_filter( 'wp_die_handler', $tzsem_obo_die );
$_POST    = array();
$_REQUEST = array();
$_FILES   = array();
if ( null === $tzsem_obo_orig_method ) {
	unset( $_SERVER['REQUEST_METHOD'] );
} else {
	$_SERVER['REQUEST_METHOD'] = $tzsem_obo_orig_method;
}
TZSEM_Scoped_Store::update( TZSEM_Onboarding::DRAFT, $tzsem_obo_orig_draft );

tzsem_obo_summary_and_exit();
