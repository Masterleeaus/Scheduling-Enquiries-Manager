<?php
/**
 * Real-WordPress checks for the hosted AI lifecycle (issue #543): pair, plan, hosted outage, quota exhaustion,
 * per-minute ceiling, downgrade to Free, revocation by Titan Central and by the hosted service, disconnect, and the
 * uninstall coverage of every option the lifecycle writes.
 *
 * Titan Central and the hosted AI service are stand-ins behind the plugin's own transport filters
 * (tzsem_ai_pairing_transport, tzsem_central_entitlements_transport, tzsem_ai_connector_transport), so no request
 * leaves the site. The per-site secret is generated in this process and given through the tzsem_central_site_secret
 * filter; it is never written to a file. Everything this file stores is removed at the end, and options that were
 * there before are put back, so later checks on the same site see it as it was.
 *
 *   wp --allow-root --path=<wp> eval-file tests/runtime/hosted-ai-lifecycle-runtime-tests.php
 * Output: one "PASS|FAIL name -- detail" line per check. Exits 1 on any failure.
 */
if ( ! defined( 'ABSPATH' ) ) { echo "FAIL harness -- run through WP-CLI eval-file\n"; exit( 1 ); }

$GLOBALS['tzsem_hal'] = array( 'pass' => 0, 'fail' => 0 );
function tzsem_hal_ok( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_hal'][ $ok ? 'pass' : 'fail' ]++;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . 'hosted-ai-lifecycle: ' . $name . ( '' !== (string) $detail ? ' -- ' . $detail : '' ) . "\n";
}

foreach ( array( 'TZSEM_AI_Connector', 'TZSEM_AI_Pairing', 'TZSEM_Central_Tenant', 'TZSEM_Central_Entitlements', 'TZSEM_AI_Services' ) as $tzsem_hal_class ) {
	if ( ! class_exists( $tzsem_hal_class ) ) {
		tzsem_hal_ok( 'plugin class ' . $tzsem_hal_class . ' is loaded', false );
		echo 'Summary: ' . $GLOBALS['tzsem_hal']['pass'] . ' passed, ' . $GLOBALS['tzsem_hal']['fail'] . " failed\n";
		exit( 1 );
	}
}
if ( defined( 'TZSEM_CENTRAL_SITE_SECRET' ) || defined( 'TZSEM_CENTRAL_SITE_ID' ) ) {
	echo "SKIP hosted-ai-lifecycle: this site defines its own Central constants; the checks need a disposable site\n";
	return;
}

global $wpdb;

// ---- Snapshot, so the site is left as it was found ----------------------------------------------------------------
$tzsem_hal_before = array();
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'tzsem_' ) . '%' ) ) as $tzsem_hal_name ) {
	$tzsem_hal_before[ $tzsem_hal_name ] = get_option( $tzsem_hal_name );
}
$tzsem_hal_cron_before = (bool) wp_next_scheduled( TZSEM_Central_Entitlements::CRON );
$tzsem_hal_bookings    = $wpdb->prefix . 'tz_bookings';
$tzsem_hal_count       = function () use ( $wpdb, $tzsem_hal_bookings ) {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tzsem_hal_bookings ) );
};
$tzsem_hal_rows_before = $tzsem_hal_count();

// ---- Stand-ins for Titan Central and the hosted service -----------------------------------------------------------
$GLOBALS['tzsem_hal_central'] = array(
	'secret'  => bin2hex( random_bytes( 32 ) ),
	'company' => '3f2b8c1e-5d4a-4b7e-9c1f-0a1b2c3d4e5f',
	'plan'    => 'agent_team',
	'plan_http' => 200,
	'gets'    => 0,
);
$GLOBALS['tzsem_hal_hosted'] = array( 'mode' => 'ok', 'sent' => 0 );

$tzsem_hal_filters = array(
	'tzsem_central_site_secret' => function () { return $GLOBALS['tzsem_hal_central']['secret']; },
	'tzsem_ai_pairing_transport' => function ( $pre, $request ) {
		$c    = $GLOBALS['tzsem_hal_central'];
		$sent = json_decode( $request['body'], true );
		$now  = time();
		$body = wp_json_encode( array(
			'contract' => 'central-pairing/1', 'site' => $sent['site'], 'company_uuid' => $c['company'],
			'operations' => array( 'hosted.request', 'entitlements.read' ), 'nonce' => $sent['nonce'],
			'issued_at' => $now, 'expires_at' => $now + 600, 'feature_endpoint' => 'https://superchargedat.work/api/tzfd/ai',
		) );
		return array( 'status_code' => 200, 'body' => $body, 'headers' => array(
			'X-TZFD-Timestamp' => (string) $now, 'X-TZFD-Nonce' => $sent['nonce'],
			'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $c['secret'], (string) $now, $sent['nonce'], $body ),
		) );
	},
	'tzsem_central_entitlements_transport' => function ( $pre, $request ) {
		$GLOBALS['tzsem_hal_central']['gets']++;
		$c = $GLOBALS['tzsem_hal_central'];
		if ( 200 !== $c['plan_http'] ) { return array( 'status_code' => $c['plan_http'], 'body' => '{}' ); }
		// Signed as Supercharged signs plan replies (server PR #1018); an unsigned paid level is refused (issue #551).
		$body  = wp_json_encode( array( 'contract' => 'tzfd-entitlements/1', 'site' => $request['headers']['X-TZFD-Site'], 'plan_level' => $c['plan'] ) );
		$ts    = (string) time();
		$nonce = $request['headers']['X-TZFD-Nonce'];
		return array( 'status_code' => 200, 'body' => $body, 'headers' => array(
			'X-TZFD-Contract' => 'tzfd-entitlements/1', 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce,
			'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $c['secret'], $ts, $nonce, $body ),
		) );
	},
	'tzsem_ai_connector_transport' => function ( $pre, $request ) {
		$GLOBALS['tzsem_hal_hosted']['sent']++;
		$mode = $GLOBALS['tzsem_hal_hosted']['mode'];
		if ( 'offline' === $mode ) { return array( 'error' => 'offline' ); }
		if ( 'http503' === $mode ) { return array( 'status_code' => 503, 'body' => '' ); }
		$sent  = json_decode( $request['body'], true );
		$ts    = (string) time();
		$nonce = $request['headers']['X-TZFD-Nonce'];
		$body  = wp_json_encode( array( 'contract' => 'tzsem-ai/1', 'site' => $sent['site'], 'status' => $mode, 'data' => 'ok' === $mode ? array( 'answer' => 'We open at 8.' ) : array() ) );
		return array( 'status_code' => 200, 'body' => $body, 'headers' => array(
			'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce,
			'X-TZFD-Signature' => TZSEM_AI_Connector::sign( $GLOBALS['tzsem_hal_central']['secret'], $ts, $nonce, $body ),
		) );
	},
);
foreach ( $tzsem_hal_filters as $tzsem_hal_tag => $tzsem_hal_cb ) { add_filter( $tzsem_hal_tag, $tzsem_hal_cb, 10, 2 ); }

$tzsem_hal_sent  = function () { return $GLOBALS['tzsem_hal_hosted']['sent']; };
$tzsem_hal_ask   = function ( $feature = 'faq.answer' ) { return TZSEM_AI_Connector::request( $feature, array( 'question' => 'When do you open?', 'message' => 'hi', 'goal' => 'x' ) ); };
$tzsem_hal_level = function () { return TZSEM_AI_Services::resolve( get_option( TZSEM_AI_Services::OPTION, null ), class_exists( 'TZSEM_Local_Business' ) ? (int) TZSEM_Local_Business::id() : 1 )['level']; };
$tzsem_hal_pair  = function () {
	return TZSEM_AI_Pairing::pair( 'Q29kZU9uZV9fX19fX19fX19fX19fXzE' );
};
$tzsem_hal_consent = function () { TZSEM_AI_Connector::grant_consent( array( 'faq.read', 'reports.read', 'customer.read', 'booking.read', 'booking.write' ) ); };

try {
	// Start from an unpaired site.
	TZSEM_AI_Connector::disconnect();
	delete_option( TZSEM_Central_Tenant::ENDED_OPTION );
	delete_option( TZSEM_AI_Connector::RATE_OPTION );

	// 1. Standalone: nothing hosted is configured, nothing is sent, the site works on Free.
	$r = $tzsem_hal_ask();
	tzsem_hal_ok( 'unpaired site sends nothing and the caller uses local rules', true === $r['use_local'] && 0 === $tzsem_hal_sent() );
	tzsem_hal_ok( 'unpaired site is on the free level', 'free_ai' === $tzsem_hal_level() );

	// 2. Pair, plan and consent.
	$r = $tzsem_hal_pair();
	tzsem_hal_ok( 'pairing with a code succeeds', 'paired' === $r['status'], $r['status'] );
	tzsem_hal_ok( 'the plan is read from Central at once', 'agent_team' === $tzsem_hal_level() && 1 === $GLOBALS['tzsem_hal_central']['gets'] );
	TZSEM_Central_Entitlements::ensure_schedule();
	tzsem_hal_ok( 'the hourly plan check is scheduled while paired', (bool) wp_next_scheduled( TZSEM_Central_Entitlements::CRON ) );
	tzsem_hal_ok( 'pairing does not give consent', 'consent_required' === $tzsem_hal_ask()['status'] && 0 === $tzsem_hal_sent() );
	$tzsem_hal_consent();
	tzsem_hal_ok( 'with consent, a hosted FAQ answer is used', 'ok' === $tzsem_hal_ask()['status'] && 1 === $tzsem_hal_sent() );

	// 3. Hosted outage: nothing local breaks and no allowance is used.
	$used = (int) ( TZSEM_AI_Connector::usage()['budget']['model_fallback'] ?? 0 );
	$rows = $tzsem_hal_count();
	foreach ( array( 'offline', 'http503' ) as $mode ) {
		$GLOBALS['tzsem_hal_hosted']['mode'] = $mode;
		$r = $tzsem_hal_ask();
		tzsem_hal_ok( "outage ({$mode}): the caller is told to use local rules", true === $r['use_local'] && in_array( $r['status'], array( 'offline', 'service_error' ), true ), $r['status'] );
	}
	tzsem_hal_ok( 'outage: the offline attempt gave its allowance back', $used + 1 === (int) ( TZSEM_AI_Connector::usage()['budget']['model_fallback'] ?? 0 ) );
	tzsem_hal_ok( 'outage: no booking row was written or removed', $rows === $tzsem_hal_count() );
	tzsem_hal_ok( 'outage: the pairing and plan stay', 'active' === TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() )['state'] && 'agent_team' === $tzsem_hal_level() );
	$GLOBALS['tzsem_hal_hosted']['mode'] = 'ok';

	// 4. Quota exhaustion: the monthly allowance and the hosted service's own answer.
	$cap = function ( $limits ) { $limits['model_fallback'] = (int) ( TZSEM_AI_Connector::usage()['budget']['model_fallback'] ?? 0 ); return $limits; };
	add_filter( 'tzsem_ai_connector_budget_limits', $cap );
	$before = $tzsem_hal_sent();
	$r = $tzsem_hal_ask();
	remove_filter( 'tzsem_ai_connector_budget_limits', $cap );
	tzsem_hal_ok( 'quota: with the monthly allowance used up, nothing is sent and local rules are used', 'allowance_exhausted' === $r['status'] && $r['use_local'] && $before === $tzsem_hal_sent(), $r['status'] );
	$GLOBALS['tzsem_hal_hosted']['mode'] = 'allowance_exhausted';
	$r = $tzsem_hal_ask();
	tzsem_hal_ok( 'quota: the hosted service saying the allowance is used up is passed on', 'allowance_exhausted' === $r['status'] && $r['use_local'] );
	$GLOBALS['tzsem_hal_hosted']['mode'] = 'ok';
	// Issue #542: that reply also holds further hosted calls until the hold ends; clear it for the checks below.
	delete_option( TZSEM_AI_Connector::SERVER_HOLD_OPTION );
	$two = function () { return 2; };
	add_filter( 'tzsem_ai_connector_rate_limit', $two );
	delete_option( TZSEM_AI_Connector::RATE_OPTION );
	$tzsem_hal_ask( 'assistant.turn' );
	$tzsem_hal_ask( 'assistant.turn' );
	$before = $tzsem_hal_sent();
	$r = $tzsem_hal_ask( 'assistant.turn' );
	remove_filter( 'tzsem_ai_connector_rate_limit', $two );
	tzsem_hal_ok( 'rate: past the per-minute ceiling nothing is sent', 'rate_limited' === $r['status'] && $before === $tzsem_hal_sent(), $r['status'] );

	// 5. Dispatch the installed hourly hook, then simulate a stale event left by an older install.
	$hourly = TZSEM_Central_Entitlements::CRON;
	tzsem_hal_ok( 'downgrade: installed WordPress registered the entitlement cron callback',
		false !== has_action( $hourly, array( 'TZSEM_Central_Entitlements', 'run_scheduled' ) ) );
	$GLOBALS['tzsem_hal_central']['plan'] = 'free';
	$plan_calls = $GLOBALS['tzsem_hal_central']['gets'];
	do_action( $hourly );
	tzsem_hal_ok( 'downgrade: signed hourly reply switches to Free and clears the schedule',
		'free_ai' === $tzsem_hal_level() && $plan_calls + 1 === $GLOBALS['tzsem_hal_central']['gets'] && ! wp_next_scheduled( $hourly ) );
	$http_calls = 0;
	$deny_http = static function () use ( &$http_calls ) {
		++$http_calls;
		return new WP_Error( 'tzsem_fixture_http_denied', 'Network is disabled for this installed cron fixture.' );
	};
	add_filter( 'pre_http_request', $deny_http, PHP_INT_MAX );
	try {
		$plan_calls = $GLOBALS['tzsem_hal_central']['gets'];
		$connector_calls = $tzsem_hal_sent();
		wp_schedule_event( time() + 60, 'hourly', $hourly );
		tzsem_hal_ok( 'paired Free cron: fixture installed a stale event', (bool) wp_next_scheduled( $hourly ) );
		do_action( $hourly );
		tzsem_hal_ok( 'paired Free cron: stale event cleared, local Free retained, and no outbound attempt',
			'free_ai' === $tzsem_hal_level() && ! wp_next_scheduled( $hourly ) &&
			$plan_calls === $GLOBALS['tzsem_hal_central']['gets'] && $connector_calls === $tzsem_hal_sent() && 0 === $http_calls,
			'http=' . $http_calls . ' entitlement=' . ( $GLOBALS['tzsem_hal_central']['gets'] - $plan_calls ) .
			' connector=' . ( $tzsem_hal_sent() - $connector_calls ) );
	} finally {
		remove_filter( 'pre_http_request', $deny_http, PHP_INT_MAX );
	}
	$before = $tzsem_hal_sent();
	tzsem_hal_ok( 'downgrade: Agent Team calls stop once Central says Free', 'plan_required' === $tzsem_hal_ask( 'agent.run' )['status'] && $before === $tzsem_hal_sent() );
	foreach ( array( 'faq.answer', 'faq.embed_query', 'faq.suggest_batch', 'insight.monthly' ) as $feature ) {
		tzsem_hal_ok( 'downgrade: ' . $feature . ' does not leave the site', 'plan_required' === $tzsem_hal_ask( $feature )['status'] && $before === $tzsem_hal_sent() );
	}
	$GLOBALS['tzsem_hal_central']['plan'] = 'agent_team';
	TZSEM_Central_Entitlements::refresh();

	// A verified paid cache can go stale while the installed site is still paired.
	// Expiry is deterministic: mutate only the disposable cached deadline, not the clock or credential.
	$cached_paid = get_option( TZSEM_AI_Services::OPTION, null );
	$paid_site = TZSEM_AI_Pairing::site_id();
	$paid_pin = get_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, '' );
	if ( ! is_array( $cached_paid ) || 'agent_team' !== $tzsem_hal_level() || '' === $paid_site || $paid_site !== $paid_pin ) {
		throw new RuntimeException( 'expiry fixture requires an active verified paid cache' );
	}
	$http_calls = 0;
	add_filter( 'pre_http_request', $deny_http, PHP_INT_MAX );
	try {
		update_option( TZSEM_AI_Services::OPTION, array_replace( $cached_paid, array( 'expires_at' => time() - 1 ) ) );
		$plan_calls = $GLOBALS['tzsem_hal_central']['gets'];
		$connector_calls = $tzsem_hal_sent();
		if ( ! wp_next_scheduled( $hourly ) ) { wp_schedule_event( time() + 60, 'hourly', $hourly ); }
		tzsem_hal_ok( 'expiry: installed fixture has a scheduled paid-era event', (bool) wp_next_scheduled( $hourly ) );
		do_action( $hourly );
		$expired = $tzsem_hal_ask( 'assistant.turn' );
		tzsem_hal_ok( 'expiry: paired stale plan stays local and clears cron without outbound attempts',
			'free_ai' === $tzsem_hal_level() && $paid_site === TZSEM_AI_Pairing::site_id() &&
			$paid_pin === get_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, '' ) && ! wp_next_scheduled( $hourly ) &&
			'plan_required' === $expired['status'] && true === $expired['use_local'] &&
			$plan_calls === $GLOBALS['tzsem_hal_central']['gets'] && $connector_calls === $tzsem_hal_sent() && 0 === $http_calls );
	} finally {
		remove_filter( 'pre_http_request', $deny_http, PHP_INT_MAX );
		update_option( TZSEM_AI_Services::OPTION, $cached_paid );
		wp_clear_scheduled_hook( $hourly );
	}

	// 6. Revocation by Titan Central (401 on the plan check).
	$GLOBALS['tzsem_hal_central']['plan_http'] = 401;
	$r = TZSEM_Central_Entitlements::refresh();
	$GLOBALS['tzsem_hal_central']['plan_http'] = 200;
	$health = TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() );
	tzsem_hal_ok( 'Central revoke: the pairing reads as revoked', 'revoked' === $health['state'], $health['state'] );
	tzsem_hal_ok( 'Central revoke: the cached plan, secret, endpoint and consent are gone', null === get_option( TZSEM_AI_Services::OPTION, null ) && '' === (string) get_option( TZSEM_AI_Connector::SECRET_OPTION, '' ) && false === TZSEM_AI_Connector::status()['consent'] && false === get_option( TZSEM_Central_Tenant::SECRET_OPTION, false ) );
	tzsem_hal_ok( 'Central revoke: the hourly plan check is unscheduled', ( null === TZSEM_Central_Entitlements::ensure_schedule() ) && ! wp_next_scheduled( TZSEM_Central_Entitlements::CRON ) );
	$before = $tzsem_hal_sent();
	$tzsem_hal_consent();
	tzsem_hal_ok( 'Central revoke: nothing is sent afterwards', true === $tzsem_hal_ask()['use_local'] && $before === $tzsem_hal_sent() );
	tzsem_hal_ok( 'Central revoke: pairing again recovers', 'paired' === $tzsem_hal_pair()['status'] && 'active' === TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() )['state'] );

	// 7. Revocation by the hosted service, in a signed reply.
	$tzsem_hal_consent();
	$GLOBALS['tzsem_hal_hosted']['mode'] = 'pairing_revoked';
	$r = $tzsem_hal_ask();
	$GLOBALS['tzsem_hal_hosted']['mode'] = 'ok';
	tzsem_hal_ok( 'hosted revoke: the signed reply ends the pairing', 'pairing_revoked' === $r['status'] && 'revoked' === TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() )['state'] );
	tzsem_hal_ok( 'hosted revoke: the cached plan and consent are gone', null === get_option( TZSEM_AI_Services::OPTION, null ) && false === TZSEM_AI_Connector::status()['consent'] );

	// 8. Owner disconnect.
	$tzsem_hal_pair();
	$tzsem_hal_consent();
	TZSEM_AI_Connector::set_retention_days( 14 );
	TZSEM_AI_Connector::disconnect();
	tzsem_hal_ok( 'disconnect: the pairing, secret, endpoint, consent and cached plan are gone', 'not_paired' === TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() )['state'] && false === TZSEM_AI_Connector::status()['consent'] && null === get_option( TZSEM_AI_Services::OPTION, null ) && false === get_option( TZSEM_Central_Tenant::SECRET_OPTION, false ) );
	tzsem_hal_ok( 'disconnect: the owner\'s log retention setting is kept', 14 === TZSEM_AI_Connector::retention_days() );
	TZSEM_Central_Entitlements::ensure_schedule();
	tzsem_hal_ok( 'disconnect: the hourly plan check is unscheduled', ! wp_next_scheduled( TZSEM_Central_Entitlements::CRON ) );
	$before = $tzsem_hal_sent();
	tzsem_hal_ok( 'disconnect: nothing is sent afterwards', true === $tzsem_hal_ask()['use_local'] && $before === $tzsem_hal_sent() );
	tzsem_hal_ok( 'no booking row was written or removed by any of the above', $tzsem_hal_rows_before === $tzsem_hal_count() );

	// 9. Uninstall coverage: every option the lifecycle wrote is one the uninstaller removes (prefix tzsem_).
	$written = array();
	foreach ( array( TZSEM_AI_Connector::OPTION, TZSEM_AI_Connector::SECRET_OPTION, TZSEM_AI_Connector::AUDIT_OPTION, TZSEM_AI_Connector::EVENT_OPTION, TZSEM_AI_Connector::RATE_OPTION, TZSEM_Central_Tenant::OPTION, TZSEM_Central_Tenant::SECRET_OPTION, TZSEM_Central_Tenant::NONCE_OPTION, TZSEM_Central_Tenant::AUDIT_OPTION, TZSEM_Central_Tenant::ENDED_OPTION, TZSEM_AI_Services::OPTION, TZSEM_AI_Pairing::SITE_OPTION ) as $name ) {
		if ( 0 !== strpos( $name, 'tzsem_' ) ) { $written[] = $name; }
	}
	tzsem_hal_ok( 'uninstall: every hosted AI and pairing option has the tzsem_ prefix the uninstaller removes', array() === $written, implode( ',', $written ) );
	if ( ! class_exists( 'TZSEM_Uninstaller' ) ) { require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-uninstaller.php'; }
	tzsem_hal_ok( 'uninstall: the uninstaller removes options by the tzsem_ prefix', in_array( 'tzsem_', TZSEM_Uninstaller::OPTION_PREFIXES, true ) );
} catch ( Throwable $e ) {
	tzsem_hal_ok( 'lifecycle ran without an error', false, get_class( $e ) . ': ' . $e->getMessage() );
} finally {
	foreach ( $tzsem_hal_filters as $tzsem_hal_tag => $tzsem_hal_cb ) { remove_filter( $tzsem_hal_tag, $tzsem_hal_cb, 10 ); }
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'tzsem_' ) . '%' ) ) as $tzsem_hal_name ) {
		if ( ! array_key_exists( $tzsem_hal_name, $tzsem_hal_before ) ) { delete_option( $tzsem_hal_name ); }
	}
	foreach ( $tzsem_hal_before as $tzsem_hal_name => $tzsem_hal_value ) { update_option( $tzsem_hal_name, $tzsem_hal_value ); }
	if ( ! $tzsem_hal_cron_before ) { wp_clear_scheduled_hook( TZSEM_Central_Entitlements::CRON ); }
}
tzsem_hal_ok( 'the site is left with the options it had before', ( function () use ( $wpdb, $tzsem_hal_before ) {
	$now = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'tzsem_' ) . '%' ) );
	sort( $now );
	$was = array_keys( $tzsem_hal_before );
	sort( $was );
	return $now === $was;
} )() );

echo 'Summary: ' . $GLOBALS['tzsem_hal']['pass'] . ' passed, ' . $GLOBALS['tzsem_hal']['fail'] . " failed\n";
if ( $GLOBALS['tzsem_hal']['fail'] > 0 ) { exit( 1 ); }
