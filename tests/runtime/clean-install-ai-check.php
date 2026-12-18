<?php
/**
 * Clean-install check for issue #2: a freshly activated Scheduling & Enquiries Manager free edition makes no AI
 * call and shows no AI credential prompt.
 *
 * Run on a disposable WordPress site straight after plugin activation, before any add-on or
 * option is set by a harness:
 *   wp --allow-root --path=<wp> eval-file tests/runtime/clean-install-ai-check.php
 *
 * Not shipped in the plugin. Prints FAIL lines and exits non-zero if any check fails.
 */
if ( ! defined( 'WP_PLUGIN_DIR' ) ) { echo "FAIL harness -- run through WP-CLI\n"; exit( 1 ); }

$GLOBALS['ci_pass'] = 0;
$GLOBALS['ci_fail'] = 0;
function ci_check( $name, $ok, $detail = '' ) {
	if ( $ok ) { $GLOBALS['ci_pass']++; } else { $GLOBALS['ci_fail']++; }
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

$tzsem_connector = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-connector.php';
if ( ! class_exists( 'TZSEM_AI_Connector' ) && is_readable( $tzsem_connector ) ) { require_once $tzsem_connector; }
ci_check( 'connector class loads on a clean install', class_exists( 'TZSEM_AI_Connector' ) );

// 1. No AI connection, secret, consent or entitlement is stored by default.
$status = class_exists( 'TZSEM_AI_Connector' ) ? TZSEM_AI_Connector::status() : array();
ci_check( 'AI connector reports not connected', isset( $status['connected'] ) && false === $status['connected'] );
ci_check( 'AI connector has no consent recorded', isset( $status['consent'] ) && false === $status['consent'] );
ci_check( 'AI connector has no entitlement', empty( $status['entitlements'] ) );
ci_check( 'no AI connector secret stored', false === get_option( 'tzsem_ai_connector_secret', false ) || '' === get_option( 'tzsem_ai_connector_secret', '' ) );
ci_check( 'no legacy AI API key option stored', false === get_option( 'tz_sem_ai_api_key', false ) && false === get_option( 'tz_sem_ai_local_key', false ) );

// 2. No AI cron job is scheduled.
$ai_hooks = array();
foreach ( (array) _get_cron_array() as $events ) {
	foreach ( (array) $events as $hook => $unused ) {
		if ( preg_match( '/(^|_)ai(_|$)|assistant|agent_team/i', (string) $hook ) ) { $ai_hooks[] = $hook; }
	}
}
ci_check( 'no AI cron event scheduled', array() === $ai_hooks, implode( ',', $ai_hooks ) );

// 3. Calling any hosted AI feature makes no outbound request. The transport seam records every attempt.
$transport_calls = 0;
$probe = function ( $pre, $request ) use ( &$transport_calls ) {
	$transport_calls++;
	return array( 'error' => 'offline' );
};
add_filter( 'tzsem_ai_connector_transport', $probe, 10, 2 );
$refused = 0;
if ( class_exists( 'TZSEM_AI_Connector' ) ) {
	foreach ( array_keys( TZSEM_AI_Connector::features() ) as $feature ) {
		$result = TZSEM_AI_Connector::request( $feature, array( 'question' => 'clean install probe' ) );
		if ( isset( $result['status'] ) && 'consent_required' === $result['status'] ) { $refused++; }
	}
}
remove_filter( 'tzsem_ai_connector_transport', $probe, 10 );
ci_check( 'no transport call for any hosted AI feature', 0 === $transport_calls, 'calls=' . $transport_calls );
ci_check( 'every hosted AI feature refused without consent', class_exists( 'TZSEM_AI_Connector' ) && $refused === count( TZSEM_AI_Connector::features() ) );

// 4. A real public enquiry still succeeds on this unpaired Free ZIP while outbound
// HTTP, mail and the connector transport are blocked. Count attempts, not replies.
final class TZSEM_Clean_Enquiry_Redirect extends RuntimeException {}
$clean_company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
$clean_ready = $clean_company > 0 && class_exists( 'TZSEM_Lead_Intake' ) && class_exists( 'TZSEM_Tables' );
ci_check( 'local enquiry path is available on the clean Free install', $clean_ready );
if ( $clean_ready ) {
	global $wpdb;
	$clean_email = 'free-zip-' . wp_generate_password( 10, false, false ) . '@example.test';
	$clean_saved_user = get_current_user_id();
	$clean_saved_post = $_POST;
	$clean_saved_request = $_REQUEST;
	$clean_saved_method = $_SERVER['REQUEST_METHOD'] ?? null;
	$clean_saved_address = $_SERVER['REMOTE_ADDR'] ?? null;
	$clean_http_calls = 0;
	$transport_calls = 0;
	$clean_redirected = false;
	$clean_http = static function ( $pre, $args, $url ) use ( &$clean_http_calls ) {
		$clean_http_calls++;
		return new WP_Error( 'tzsem_test_offline', 'Outbound HTTP disabled by the clean-install harness' );
	};
	$clean_no_mail = static function () { return false; };
	$clean_redirect = static function ( $location ) { throw new TZSEM_Clean_Enquiry_Redirect( $location ); };
	add_filter( 'pre_http_request', $clean_http, PHP_INT_MAX, 3 );
	add_filter( 'pre_wp_mail', $clean_no_mail, PHP_INT_MAX );
	add_filter( 'tzsem_ai_connector_transport', $probe, 10, 2 );
	add_filter( 'wp_redirect', $clean_redirect, PHP_INT_MAX );
	try {
		wp_set_current_user( 0 );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REMOTE_ADDR'] = '198.51.100.42';
		$_POST = array(
			'action' => 'tzsem_public_enquiry',
			'_tzsem_enquiry_nonce' => wp_create_nonce( 'tzsem_public_enquiry' ),
			'name' => 'Free ZIP Visitor',
			'email' => $clean_email,
			'enquiry' => 'Do you have availability next week?',
			'privacy_consent' => '1',
			'website' => '',
		);
		$_REQUEST = $_POST;
		TZSEM_Lead_Intake::submit_public();
	} catch ( TZSEM_Clean_Enquiry_Redirect $stop ) {
		// WP-CLI may rewrite the Location header. The accepted local row is
		// the success receipt; just verify the real handler reached its redirect.
		$clean_redirected = true;
	} finally {
		remove_filter( 'pre_http_request', $clean_http, PHP_INT_MAX );
		remove_filter( 'pre_wp_mail', $clean_no_mail, PHP_INT_MAX );
		remove_filter( 'tzsem_ai_connector_transport', $probe, 10 );
		remove_filter( 'wp_redirect', $clean_redirect, PHP_INT_MAX );
		wp_set_current_user( $clean_saved_user );
		$_POST = $clean_saved_post;
		$_REQUEST = $clean_saved_request;
		if ( null === $clean_saved_method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $clean_saved_method; }
		if ( null === $clean_saved_address ) { unset( $_SERVER['REMOTE_ADDR'] ); } else { $_SERVER['REMOTE_ADDR'] = $clean_saved_address; }
	}
	$clean_enquiries = $wpdb->prefix . TZSEM_Tables::ENQUIRIES;
	$clean_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d AND email = %s', $clean_enquiries, $clean_company, $clean_email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness read
	ci_check( 'Free public enquiry stores one local company row under network denial', $clean_redirected && 1 === $clean_count, 'rows=' . $clean_count );
	ci_check( 'Free public enquiry attempts neither WordPress HTTP nor hosted AI transport', 0 === $clean_http_calls && 0 === $transport_calls, 'http=' . $clean_http_calls . ' connector=' . $transport_calls );
	$wpdb->delete( $clean_enquiries, array( 'company_id' => $clean_company, 'email' => $clean_email ), array( '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness cleanup
}

echo 'Summary: ' . $GLOBALS['ci_pass'] . ' passed, ' . $GLOBALS['ci_fail'] . " failed\n";
if ( $GLOBALS['ci_fail'] > 0 ) { exit( 1 ); }
