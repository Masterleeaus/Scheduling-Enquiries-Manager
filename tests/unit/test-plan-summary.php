<?php
/**
 * "Your plan" summary (issue #558, plugin side of #584). The rows are a pure function of the cached payload, the
 * resolved level and the last plan check: Free shows what is included and nothing counted; a paid plan shows key
 * mode, usage, renewal and add-ons only when the stored payload carries them, and "Not available yet" otherwise.
 * The card makes no network call.
 */
require_once __DIR__ . '/wp-stubs.php';
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $domain = '' ) { return 1 === (int) $n ? $one : $many; }
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $n ) { return number_format( (float) $n ); }
}

function tzsem_test_plan_summary() {
	$root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
	require_once $root . 'class-tzsem-ai-services.php';
	require_once $root . 'class-tzsem-plan-summary.php';
	require_once $root . 'class-tzsem-titan-zero-links.php';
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

	// Trials, site limits and plan scope (owner and Titan Zero decisions, 2026-12-23).
	$r = $by( $S::rows( null, $free, array(), false, $now ) );
	tzsem_assert( false !== strpos( $r['trials']['value'], 'Assistant: 25 requests. Agent Team: 10 workflows.' ), 'Free shows the trial allowances' );
	tzsem_assert( false !== strpos( $r['trials']['value'], 'Titan Zero runs and counts the trial' ), 'the trial is run by Titan Zero, not this site' );
	tzsem_assert( false !== strpos( $r['paid_plans']['value'], 'up to 3 WordPress sites and Agent Team up to 10' ), 'Free names the site limits of each paid plan' );
	tzsem_assert( false !== strpos( $r['paid_plans']['value'], 'Phone and voice are not included' ), 'Free says phone and voice are not included' );
	$r = $by( $S::rows( $base, $asst, $check, true, $now ) );
	tzsem_assert( 0 === strpos( $r['sites']['value'], 'Up to 3 WordPress sites' ), 'Assistant shows 3 connected sites' );
	$r = $by( $S::rows( $base, $team, $check, true, $now ) );
	tzsem_assert( 0 === strpos( $r['sites']['value'], 'Up to 10 WordPress sites' ), 'Agent Team shows 10 connected sites' );
	$plugin = (string) file_get_contents( $root . 'class-tzsem-plan-summary.php' );
	tzsem_assert( false === strpos( $plugin, 'trial_used' ) && false === strpos( $plugin, 'update_option' ), 'the card keeps no trial count or other stored state' );

	// Buttons: buying is for administrators, checking again needs a pairing; links come from one place.
	$labels = static function ( array $acts ) { return array_map( static function ( $a ) { return $a['type'] . ':' . $a['label']; }, $acts ); };
	$urls = $S::action_urls();
	tzsem_assert_same( array( 'link:Subscribe to Assistant', 'link:Subscribe to Agent Team', 'link:Try Assistant free (25 requests)', 'link:Try Agent Team free (10 workflows)', 'anchor:Connect this site' ), $labels( $S::actions( 'free_ai', false, true, true, $urls ) ), 'an unpaired Free admin can subscribe, start a trial and connect' );
	$paired_free = $labels( $S::actions( 'free_ai', true, true, true, $urls ) );
	tzsem_assert_same( 'check:Check my plan again', end( $paired_free ), 'a paired Free admin can check the plan again' );
	tzsem_assert_same( array( 'link:Upgrade to Agent Team', 'link:Manage subscription', 'check:Check my plan again' ), $labels( $S::actions( 'assistant', true, true, true, $urls ) ), 'an Assistant admin can upgrade, manage and check' );
	tzsem_assert_same( array( 'link:Manage subscription', 'check:Check my plan again' ), $labels( $S::actions( 'agent_team', true, true, true, $urls ) ), 'an Agent Team admin can manage and check' );
	tzsem_assert_same( array( 'check:Check my plan again' ), $labels( $S::actions( 'assistant', true, false, true, $urls ) ), 'staff can check the plan again but not buy' );
	tzsem_assert_same( array(), $labels( $S::actions( 'free_ai', false, false, true, $urls ) ), 'staff on an unpaired site get no buttons' );
	tzsem_assert_same( array( 'anchor:Connect this site' ), $labels( $S::actions( 'free_ai', false, true, true, array() ) ), 'an invalid Titan Zero address shows no subscribe or trial link' );

	$L = 'TZSEM_Titan_Zero_Links';
	tzsem_assert_same( 'https://titanzero.pro/app/front-desk/upgrade?plan=assistant', $L::upgrade_url( 'assistant' ), 'Subscribe to Assistant opens the planned upgrade page for Assistant' );
	tzsem_assert_same( 'https://titanzero.pro/app/front-desk/upgrade?plan=agent_team', $L::upgrade_url( 'agent_team' ), 'Agent Team links carry plan=agent_team' );
	tzsem_assert_same( 'https://titanzero.pro/app/front-desk/upgrade', $L::upgrade_url( 'enterprise' ), 'an unknown plan adds nothing' );
	tzsem_assert_same( 'https://titanzero.pro/app/front-desk/trial?plan=assistant', $L::trial_url( 'assistant' ), 'the trial link opens Titan Zero\'s trial page' );
	tzsem_assert_same( 'https://titanzero.pro/app/front-desk/connect', $L::connect_url(), 'connect opens Titan Zero\'s Front Desk settings' );
	tzsem_assert_same( 'https://titanzero.pro/app/front-desk/upgrade', $L::billing_url(), 'manage subscription opens the upgrade page until Titan Zero confirms a billing page' );
	$keys = array_map( static function ( $a ) { return $a['key'] . '=' . $a['status']; }, $L::all() );
	tzsem_assert_same( array( 'sign_in=confirmed', 'pairing=confirmed', 'plan_check=confirmed', 'upgrade=planned', 'trial=planned', 'connect=planned', 'billing=not_confirmed' ), $keys, 'every Titan Zero address is listed in one place with its status' );
	$links = (string) file_get_contents( $root . 'class-tzsem-titan-zero-links.php' );
	foreach ( array( 'wp_remote_', 'site_id', 'update_option' ) as $needle ) {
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
