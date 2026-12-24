<?php
/**
 * "Your plan" summary (issue #558, plugin side of #584). The rows are a pure function of the cached payload, the
 * resolved level and the last plan check: Free shows local features without hosted metering; signed paid tier is shown,
 * but the current contract does not authenticate funding, usage, renewals or add-ons, so they stay unavailable.
 * The card makes no network call.
 */
require_once __DIR__ . '/wp-stubs.php';
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $n ) { return number_format( (float) $n ); }
}

function tzsem_test_plan_summary() {
	$root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
	require_once $root . 'class-tzsem-ai-services.php';
	require_once $root . 'class-tzsem-plan-summary.php';
	$S   = 'TZSEM_Plan_Summary';
	$now = 1798000000;
	$by  = static function ( array $rows ) {
		$out = array();
		foreach ( $rows as $r ) { $out[ $r['key'] ] = $r; }
		return $out;
	};
	$free     = array( 'level' => 'free_ai', 'reason' => 'no_entitlement' );
	$asst     = array( 'level' => 'assistant', 'reason' => 'active' );
	$team     = array( 'level' => 'agent_team', 'reason' => 'grace' );
	$check    = array( 'status' => 'ok', 'checked_at' => 1797990000, 'plan_level' => 'assistant', 'signature_verified' => true );
	$base     = array( 'schema_version' => 1, 'company_id' => 1, 'state' => 'active', 'entitlements' => array( 'assistant' ), 'expires_at' => $now + 3600, 'plan_level' => 'assistant', 'checked_at' => 1797990000 );

	// Free: plan name, what is included, how to get a paid plan. No paid-only rows.
	$r = $by( $S::rows( null, $free, array(), false, $now ) );
	tzsem_assert_same( 'Free', $r['plan']['value'], 'Free shows the Free plan' );
	tzsem_assert_same( 'Signed capability', $r['plan']['label'], 'summary distinguishes capability from billing segments' );
	tzsem_assert( isset( $r['included'] ) && false !== strpos( $r['included']['value'], 'Local records and receipts are separate from hosted AI metering' ), 'Free distinguishes local records from hosted AI metering' );
	tzsem_assert( false !== strpos( $r['paid_plans']['value'], 'Connect this site only when you are ready to use verified hosted access' ) && false !== strpos( $r['paid_plans']['value'], 'not separate subscriptions' ), 'an unpaired Free site is told how to connect without a billing claim' );
	tzsem_assert( ! isset( $r['usage'] ) && ! isset( $r['key_mode'] ) && ! isset( $r['renews'] ) && ! isset( $r['addons'] ), 'Free shows no usage, key mode, renewal or add-on rows' );
	$r = $by( $S::rows( null, $free, array(), true, $now ) );
	tzsem_assert( false !== strpos( $r['paid_plans']['value'], 'once Titan Zero confirms it' ), 'a paired Free site waits for Titan Zero to confirm a paid plan' );
	$r = $by( $S::rows( $base + array( 'usage' => array( array( 'label' => 'X', 'used' => 1, 'limit' => 2 ) ) ), $free, $check, true, $now ) );
	tzsem_assert( ! isset( $r['usage'] ), 'a Free level never shows usage, even if a stale payload holds some' );

	// Paid plan with today's reply (plan level only): every extra field reads "Not available yet".
	$r = $by( $S::rows( $base, $asst, $check, true, $now, true ) );
	tzsem_assert_same( 'Assistant', $r['plan']['value'], 'the Assistant plan is named' );
	foreach ( array( 'key_mode', 'usage', 'renews', 'addons' ) as $k ) {
		tzsem_assert( false === $r[ $k ]['available'] && 0 === strpos( $r[ $k ]['value'], 'Not available yet.' ), "$k says not available yet when Titan Zero does not send it" );
	}
	tzsem_assert( false !== strpos( $r['checked']['value'], '2026-12-23 01:40 UTC' ), 'the last confirmed time is shown in UTC' );

	// Paid plan with the fields present.
	$full = $base + array(
		'key_mode'  => 'own_key',
		'renews_at' => $now + 86400 * 10,
		'addons'    => array( array( 'id' => 'sites', 'label' => 'Extra sites' ), array( 'id' => 'x', 'label' => '<b>Voice</b>' ) ),
		'usage_period' => gmdate( 'Y-m', $now ),
		'usage'     => array( array( 'label' => 'Assistant interactions', 'used' => 1250, 'limit' => 5000 ), array( 'label' => 'AI tokens', 'used' => 99, 'limit' => null ), array( 'label' => '', 'used' => 1 ), array( 'label' => 'Bad', 'used' => -4 ), 'junk' ),
	);
	$r = $by( $S::rows( $full, $asst, $check, true, $now, true ) );
	tzsem_assert( false === $r['key_mode']['available'] && false === strpos( $r['key_mode']['value'], 'provider charges' ), 'cache extras do not establish actual provider funding details' );
	tzsem_assert( false === $r['usage']['available'] && false === strpos( $r['usage']['value'], '1,250' ), 'even current-month cache extras are not part of the signed plan-level contract' );
	tzsem_assert( false === $r['renews']['available'], 'cache extras do not establish renewal date' );
	tzsem_assert( false === $r['addons']['available'] && false === strpos( $r['addons']['value'], 'Voice' ), 'unapproved add-on catalogue does not advertise voice or other offers' );
	$r = $by( $S::rows( array( 'key_mode' => 'managed', 'addons' => array(), 'renews_at' => $now - 5 ) + $base, $team, $check, true, $now, true ) );
	tzsem_assert_same( 'Agent Team', $r['plan']['value'], 'the Agent Team plan is named' );
	tzsem_assert( false === $r['key_mode']['available'] && false === strpos( $r['key_mode']['value'], 'included in your plan' ), 'managed AI never advertises included provider calls' );
	tzsem_assert( false === $r['addons']['available'], 'empty add-on cache does not prove there are none' );
	tzsem_assert( false === $r['renews']['available'], 'a renewal date in the past is not shown' );
	tzsem_assert( isset( $r['grace'] ), 'a grace period is called out' );
	$r = $by( $S::rows( array( 'key_mode' => 'free_tokens', 'renews_at' => '2027-01-01' ) + $base, $asst, $check, true, $now, true ) );
	tzsem_assert( false === $r['key_mode']['available'] && false === $r['renews']['available'], 'unknown key modes and non-numeric dates are not guessed' );

	// A cache is not itself evidence of current signed site/company authority.
	$r = $by( $S::rows( $full, $asst, $check, true, $now ) );
	tzsem_assert_same( 'Free', $r['plan']['value'], 'unverified cache does not present a paid site plan' );
	tzsem_assert( isset( $r['cached'] ) && false !== strpos( $r['cached']['value'], 'not confirmed for this site' ) && ! isset( $r['usage'], $r['key_mode'] ), 'cached tier is explicitly unconfirmed and reveals no paid metadata' );
	$r = $by( $S::rows( $full, $asst, $check, false, $now, true ) );
	tzsem_assert_same( 'Free', $r['plan']['value'], 'unpaired site cannot display verified paid plan even with a true flag' );
	foreach ( array( 'cache_expired', 'company_mismatch', 'revoked', 'over_budget', 'cancelled' ) as $reason ) {
		$r = $by( $S::rows( $full, array( 'level' => 'free_ai', 'reason' => $reason ), $check, true, $now, true ) );
		tzsem_assert( 'Free' === $r['plan']['value'] && ! isset( $r['usage'], $r['renews'], $r['key_mode'] ), $reason . ' preserves Free and hides paid-only details' );
	}

	foreach ( array( '', '2025-12', '2099-01', array( '2026-12' ) ) as $period ) {
		$stale = $full; $stale['usage_period'] = $period;
		$r = $by( $S::rows( $stale, $asst, $check, true, $now, true ) );
		tzsem_assert( false === $r['usage']['available'], 'absent, stale, future or malformed usage month is unavailable' );
	}
	$unknown_limits = $full;
	$unknown_limits['usage'] = array(
		array( 'label' => 'Missing limit', 'used' => 1 ),
		array( 'label' => 'Zero limit', 'used' => 2, 'limit' => 0 ),
		array( 'label' => 'Negative limit', 'used' => 3, 'limit' => -1 ),
		array( 'label' => 'Text limit', 'used' => 4, 'limit' => '500' ),
		array( 'label' => 'Explicit null', 'used' => 5, 'limit' => null ),
		array( 'label' => '<b></b>', 'used' => 6, 'limit' => 1 ),
	);
	$r = $by( $S::rows( $unknown_limits, $asst, $check, true, $now, true ) );
	tzsem_assert( false === $r['usage']['available'] && false === strpos( $r['usage']['value'], 'no plan limit' ) && false === strpos( $r['usage']['value'], '6 of' ), 'missing, null, malformed, zero and negative limits cannot be marketed as unlimited' );

	foreach ( array( 'offline', 'invalid_response', 'unsigned_refused', 'rate_limited', 'unavailable' ) as $status ) {
		$r = $by( $S::rows( $full, $asst, array( 'status' => $status, 'checked_at' => $now - 10, 'plan_level' => 'assistant' ), true, $now, true ) );
		tzsem_assert( false === $r['attempt']['available'] && 'Last plan check' === $r['attempt']['label'] && false === strpos( $r['attempt']['value'], 'confirmed by Titan Zero' ) && false !== strpos( $r['checked']['value'], '2026-12-23 01:40 UTC' ), $status . ' timestamp is an attempt, not confirmation' );
	}
	$r = $by( $S::rows( $full, $asst, array( 'status' => 'ok', 'checked_at' => $now - 10, 'plan_level' => 'agent_team' ), true, $now, true ) );
	tzsem_assert( false === $r['attempt']['available'] && true === $r['checked']['available'], 'successful check for another tier remains an attempt alongside prior signed cache confirmation' );
	$r = $by( $S::rows( $full, $asst, array( 'status' => 'ok', 'checked_at' => $now + 10, 'plan_level' => 'assistant' ), true, $now, true ) );
	tzsem_assert( ! isset( $r['attempt'] ) && false !== strpos( $r['checked']['value'], '2026-12-23 01:40 UTC' ), 'future check timestamp is ignored and prior signed confirmation remains' );
	$r = $by( $S::rows( $full, $asst, array( 'status' => 'ok', 'checked_at' => $now - 10, 'plan_level' => 'assistant', 'signature_verified' => false ), true, $now, true ) );
	tzsem_assert( isset( $r['attempt'] ) && false === $r['attempt']['available'], 'unsigned success cannot advance last signed confirmation' );
	$r = $by( $S::rows( $full, $team, $check, true, $now, true ) );
	tzsem_assert( false === strpos( $r['grace']['value'], 'keep working' ) && false !== strpos( $r['grace']['value'], 'does not grant hosted access' ), 'grace language does not promise authorization' );

	// Wiring: the Intelligence page renders the card, and the card code makes no network call.
	$page = (string) file_get_contents( $root . 'class-tzsem-ai-services-page.php' );
	$card = (string) file_get_contents( $root . 'class-tzsem-plan-summary.php' );
	tzsem_assert( false !== strpos( $page, 'TZSEM_Plan_Summary::render( $payload, $resolved' ), 'the Intelligence page shows the plan card' );
	foreach ( array( 'wp_remote_', 'wp_safe_remote_', 'refresh(', 'Hosted_Client', 'curl_' ) as $needle ) {
		tzsem_assert( false === strpos( $card, $needle ), "the plan card does not call $needle" );
	}
}

// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure (issue #192).
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
