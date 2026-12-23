<?php
/**
 * "Your plan" summary (issue #558, plugin side of #584). The rows are a pure function of the cached payload, the
 * resolved level and the last plan check: Free shows what is included and nothing counted; a paid plan shows key
 * mode, usage, renewal and add-ons only when the stored payload carries them, and "Not available yet" otherwise.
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
	$check    = array( 'status' => 'ok', 'checked_at' => 1797990000, 'plan_level' => 'assistant' );
	$base     = array( 'schema_version' => 1, 'company_id' => 1, 'state' => 'active', 'entitlements' => array( 'assistant' ), 'expires_at' => $now + 3600, 'plan_level' => 'assistant' );

	// Free: plan name, what is included, how to get a paid plan. No paid-only rows.
	$r = $by( $S::rows( null, $free, array(), false, $now ) );
	tzsem_assert_same( 'Free', $r['plan']['value'], 'Free shows the Free plan' );
	tzsem_assert( isset( $r['included'] ) && false !== strpos( $r['included']['value'], 'Nothing is counted or sent off the site' ), 'Free says nothing is counted or sent off the site' );
	tzsem_assert( false !== strpos( $r['paid_plans']['value'], 'connect this site below' ), 'an unpaired Free site is told to subscribe in Titan Zero, then connect' );
	tzsem_assert( ! isset( $r['usage'] ) && ! isset( $r['key_mode'] ) && ! isset( $r['renews'] ) && ! isset( $r['addons'] ), 'Free shows no usage, key mode, renewal or add-on rows' );
	$r = $by( $S::rows( null, $free, array(), true, $now ) );
	tzsem_assert( false !== strpos( $r['paid_plans']['value'], 'check your plan again here' ), 'a paired Free site is told to check its plan again after subscribing' );
	$r = $by( $S::rows( $base + array( 'usage' => array( array( 'label' => 'X', 'used' => 1, 'limit' => 2 ) ) ), $free, $check, true, $now ) );
	tzsem_assert( ! isset( $r['usage'] ), 'a Free level never shows usage, even if a stale payload holds some' );

	// Paid plan with today's reply (plan level only): every extra field reads "Not available yet".
	$r = $by( $S::rows( $base, $asst, $check, true, $now ) );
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
		'usage'     => array( array( 'label' => 'Assistant interactions', 'used' => 1250, 'limit' => 5000 ), array( 'label' => 'AI tokens', 'used' => 99, 'limit' => null ), array( 'label' => '', 'used' => 1 ), array( 'label' => 'Bad', 'used' => -4 ), 'junk' ),
	);
	$r = $by( $S::rows( $full, $asst, $check, true, $now ) );
	tzsem_assert_same( 'Your own AI provider key', $r['key_mode']['value'], 'own key mode is shown' );
	tzsem_assert_same( "Assistant interactions: 1,250 of 5,000\nAI tokens: 99 used, no plan limit", $r['usage']['value'], 'usage lists valid allowances only, with and without a limit' );
	tzsem_assert_same( gmdate( 'j M Y', $now + 86400 * 10 ), $r['renews']['value'], 'the renewal date is shown' );
	tzsem_assert_same( 'Extra sites, Voice', $r['addons']['value'], 'add-on names are shown without markup' );
	$r = $by( $S::rows( array( 'key_mode' => 'managed', 'addons' => array(), 'renews_at' => $now - 5 ) + $base, $team, $check, true, $now ) );
	tzsem_assert_same( 'Agent Team', $r['plan']['value'], 'the Agent Team plan is named' );
	tzsem_assert_same( 'Managed AI, included in your plan', $r['key_mode']['value'], 'managed AI is shown' );
	tzsem_assert_same( 'None', $r['addons']['value'], 'an empty add-on list reads None' );
	tzsem_assert( false === $r['renews']['available'], 'a renewal date in the past is not shown' );
	tzsem_assert( isset( $r['grace'] ), 'a grace period is called out' );
	$r = $by( $S::rows( array( 'key_mode' => 'free_tokens', 'renews_at' => '2027-01-01' ) + $base, $asst, $check, true, $now ) );
	tzsem_assert( false === $r['key_mode']['available'] && false === $r['renews']['available'], 'unknown key modes and non-numeric dates are not guessed' );

	// Buttons: buying is for administrators, checking again needs a pairing; links come from one place.
	$labels = static function ( array $acts ) { return array_map( static function ( $a ) { return $a['type'] . ':' . $a['label']; }, $acts ); };
	$up = 'https://titanzero.pro'; $bill = 'https://titanzero.pro';
	tzsem_assert_same( array( 'link:Subscribe in Titan Zero', 'anchor:Connect this site' ), $labels( $S::actions( 'free_ai', false, true, true, $up, $bill ) ), 'an unpaired Free admin can subscribe and connect' );
	tzsem_assert_same( array( 'link:Subscribe in Titan Zero', 'check:Check my plan again' ), $labels( $S::actions( 'free_ai', true, true, true, $up, $bill ) ), 'a paired Free admin can subscribe and check the plan again' );
	tzsem_assert_same( array( 'link:Upgrade to Agent Team in Titan Zero', 'link:Manage subscription in Titan Zero', 'check:Check my plan again' ), $labels( $S::actions( 'assistant', true, true, true, $up, $bill ) ), 'an Assistant admin can upgrade, manage and check' );
	tzsem_assert_same( array( 'link:Manage subscription in Titan Zero', 'check:Check my plan again' ), $labels( $S::actions( 'agent_team', true, true, true, $up, $bill ) ), 'an Agent Team admin can manage and check' );
	tzsem_assert_same( array( 'check:Check my plan again' ), $labels( $S::actions( 'assistant', true, false, true, $up, $bill ) ), 'staff can check the plan again but not buy' );
	tzsem_assert_same( array(), $labels( $S::actions( 'free_ai', false, false, true, $up, $bill ) ), 'staff on an unpaired site get no buttons' );
	tzsem_assert_same( array( 'anchor:Connect this site' ), $labels( $S::actions( 'free_ai', false, true, true, '', '' ) ), 'an invalid Titan Zero address shows no subscribe link' );

	require_once $root . 'class-tzsem-titan-zero-links.php';
	$L = 'TZSEM_Titan_Zero_Links';
	tzsem_assert_same( TZSEM_AI_Pairing::central_url(), $L::upgrade_url(), 'until Titan Zero confirms a subscribe page, the link opens Titan Zero sign-in' );
	tzsem_assert( false === $L::is_dedicated( 'upgrade' ) && false === $L::is_dedicated( 'billing' ), 'the subscribe and billing pages are marked not confirmed' );
	$keys = array_map( static function ( $a ) { return $a['key']; }, $L::all() );
	tzsem_assert_same( array( 'sign_in', 'pairing', 'plan_check', 'upgrade', 'billing' ), $keys, 'every Titan Zero address is listed in one place' );
	$links = (string) file_get_contents( $root . 'class-tzsem-titan-zero-links.php' );
	foreach ( array( 'wp_remote_', 'site_id' ) as $needle ) {
		tzsem_assert( false === strpos( $links, $needle ), "the links code does not use $needle" );
	}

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
