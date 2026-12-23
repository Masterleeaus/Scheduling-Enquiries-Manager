<?php
/**
 * Pure tests for the first-run checklist (issue #15): detected versus self-reported steps, completion, and
 * progress recording that needs consent and never overwrites an earlier completion time.
 */
require_once __DIR__ . '/wp-stubs.php';

function tzsem_test_setup_checklist() {
	$C = 'TZSEM_Setup_Checklist';
	$steps = $C::steps();

	tzsem_assert_same( 7, count( $steps ), 'checklist has the seven first-run steps' );
	$self = array_keys( array_filter( $steps, function ( $s ) { return 'self' === $s['source']; } ) );
	sort( $self );
	tzsem_assert_same( array( 'form', 'hours', 'reminders' ), $self, 'steps that cannot be detected are self-reported' );

	$none = $C::evaluate( array(), array() );
	tzsem_assert( false === $none['complete'] && 0 === $none['done_count'], 'nothing is done for an empty site' );

	$detected = $C::evaluate( array( 'services' => true, 'calendar' => true, 'test_booking' => true, 'customer' => true ), array() );
	tzsem_assert_same( 4, $detected['done_count'], 'detected steps count as done when the facts say so' );
	tzsem_assert( false === $detected['steps']['hours']['done'] && false === $detected['steps']['reminders']['done'], 'self-reported steps are not done by detection' );

	$manual = $C::evaluate( array(), array( 'hours' => true, 'form' => true, 'reminders' => true ) );
	tzsem_assert( true === $manual['steps']['hours']['done'] && 3 === $manual['done_count'], 'a self-reported step counts once the administrator marks it' );
	tzsem_assert( false === $manual['steps']['services']['done'], 'a manual mark does not complete a detected step' );

	$all = $C::evaluate( array( 'services' => true, 'calendar' => true, 'test_booking' => true, 'customer' => true ), array( 'hours' => true, 'form' => true, 'reminders' => true ) );
	tzsem_assert( true === $all['complete'] && 7 === $all['done_count'] && 7 === $all['total'], 'all seven done is complete' );

	// Published form (issue #558): self-reported, but also done when the booking page is found live.
	tzsem_assert( true === ( $steps['form']['detect'] ?? null ) && 'self' === $steps['form']['source'], 'publishing the form can be found or marked' );
	tzsem_assert( empty( $steps['hours']['detect'] ) && empty( $steps['reminders']['detect'] ), 'hours and reminders are never found automatically' );
	$found = $C::evaluate( array( 'form' => true, 'hours' => true, 'reminders' => true ), array() );
	tzsem_assert( true === $found['steps']['form']['done'], 'a found booking page completes the publish step' );
	tzsem_assert( false === $found['steps']['hours']['done'] && false === $found['steps']['reminders']['done'], 'facts never complete hours or reminders' );
	tzsem_assert( true === $C::evaluate( array( 'form' => false ), array( 'form' => true ) )['steps']['form']['done'], 'a manual mark still completes the publish step' );
	tzsem_assert( false === $C::evaluate( array( 'form' => false ), array() )['steps']['form']['done'], 'no page and no mark leaves the publish step to do' );

	// Launch stages (issue #558): configured, published and tested are counted apart.
	tzsem_assert_same( array( 'configure', 'publish', 'test' ), array_keys( $C::stages() ), 'stages run configure, publish, test' );
	foreach ( $steps as $key => $step ) {
		tzsem_assert( isset( $C::stages()[ $step['stage'] ?? '' ] ), 'step has a known stage: ' . $key );
	}
	tzsem_assert_same( array( 'form' ), array_keys( array_filter( $steps, function ( $s ) { return 'publish' === $s['stage']; } ) ), 'publishing the form is the published stage' );
	tzsem_assert_same( array( 'test_booking', 'customer' ), array_keys( array_filter( $steps, function ( $s ) { return 'test' === $s['stage']; } ) ), 'test booking and customer record are the tested stage' );

	$empty_stages = $C::by_stage( $none['steps'] );
	tzsem_assert_same( array( 'configure', 'publish', 'test' ), array_keys( $empty_stages ), 'every stage is reported, in order' );
	tzsem_assert( 4 === $empty_stages['configure']['total'] && 1 === $empty_stages['publish']['total'] && 2 === $empty_stages['test']['total'], 'stage totals add up to the seven steps' );
	tzsem_assert( 0 === $empty_stages['configure']['done'] && false === $empty_stages['configure']['complete'], 'an empty site has no stage done' );

	$configured_only = $C::evaluate( array( 'services' => true, 'calendar' => true ), array( 'hours' => true, 'reminders' => true ) );
	$cfg_stages = $C::by_stage( $configured_only['steps'] );
	tzsem_assert( true === $cfg_stages['configure']['complete'] && false === $cfg_stages['publish']['complete'] && false === $cfg_stages['test']['complete'], 'saved settings complete configure only, not publish or test' );
	tzsem_assert( false === $configured_only['complete'], 'a configured site is not a complete launch checklist' );

	$all_stages = $C::by_stage( $all['steps'] );
	tzsem_assert( $all_stages['configure']['complete'] && $all_stages['publish']['complete'] && $all_stages['test']['complete'], 'all seven done completes every stage' );
	tzsem_assert_same( array( 'services', 'calendar', 'hours', 'reminders' ), array_keys( $all_stages['configure']['steps'] ), 'steps keep catalogue order inside a stage' );

	$odd = $C::by_stage( array( 'unknown' => array( 'done' => true ), 'form' => 'not-a-step', 'services' => array( 'done' => true ) ) );
	tzsem_assert( 1 === $odd['configure']['done'] && 0 === $odd['publish']['total'], 'unknown keys and malformed steps are ignored' );
	tzsem_assert_same( false, $odd['publish']['complete'], 'a stage with no steps is never complete' );

	// Progress records: no consent, no writes; consent, first completion time kept.
	$now = 1800000000;
	tzsem_assert_same( array(), $C::record( false, array(), $detected['steps'], $now ), 'without consent nothing is recorded' );
	$first = $C::record( true, array(), $detected['steps'], $now );
	tzsem_assert( 4 === count( $first ) && isset( $first['services'] ) && ! isset( $first['hours'] ), 'with consent only done steps are recorded' );
	$later = $C::record( true, $first, $all['steps'], $now + 500 );
	tzsem_assert( $now === $later['services'] && $now + 500 === $later['hours'], 'an earlier completion time is kept; new steps get their own time' );
	tzsem_assert_same( $first, $C::record( false, $first, $all['steps'], $now + 900 ), 'turning consent off freezes the existing record' );
	tzsem_assert_same( array( 'services' => $now ), $C::record( true, array( 'services' => $now ), array( 'services' => array( 'done' => true ), 'unknown' => array( 'done' => true ) ), $now + 1 ), 'steps not in the catalogue are never recorded' );

	// Setup measures (issue #367): consent-gated, per site, derived only from the stored record.
	$off = $C::measures( array( 'services' => $now ), false );
	tzsem_assert( false === $off['measured'] && null === $off['completion_percent'] && null === $off['converted'], 'without consent no setup measure is reported' );
	tzsem_assert_same( array(), array_diff( array( 'steps_done', 'completion_percent', 'configured_at', 'first_booking_at', 'seconds_to_first_booking', 'converted' ), array_keys( $off ) ), 'the unmeasured shape keeps every key' );

	$none_m = $C::measures( array(), true );
	tzsem_assert( true === $none_m['measured'] && 0 === $none_m['steps_done'] && 0 === $none_m['completion_percent'], 'consent with no record measures zero completion' );
	tzsem_assert( false === $none_m['complete'] && null === $none_m['first_booking_at'] && false === $none_m['converted'] && null === $none_m['configured_at'], 'no booking and no completion is not converted' );

	$partial = $C::measures( array( 'services' => $now, 'calendar' => $now + 10, 'hours' => $now + 20 ), true );
	tzsem_assert( 3 === $partial['steps_done'] && 43 === $partial['completion_percent'], 'three of seven steps is 43 percent' );
	tzsem_assert( null === $partial['seconds_to_first_booking'] && false === $partial['converted'] && null === $partial['configured_at'], 'no booking and no configuration means no time to first booking' );

	$booked = $C::measures( array( 'services' => $now, 'calendar' => $now + 10, 'hours' => $now + 20, 'test_booking' => $now + 300 ), true );
	tzsem_assert( 300 === $booked['seconds_to_first_booking'] && $now + 300 === $booked['first_booking_at'], 'time to first booking runs from the earliest recorded step' );
	tzsem_assert( false === $booked['converted'] && null === $booked['configured_at'], 'a booking before setup is configured does not count as converted' );

	$cfg = array( 'services' => $now, 'calendar' => $now + 10, 'hours' => $now + 20, 'form' => $now + 30, 'customer' => $now + 40, 'reminders' => $now + 50 );
	$cfg_only = $C::measures( $cfg, true );
	tzsem_assert( $now + 50 === $cfg_only['configured_at'] && false === $cfg_only['complete'] && false === $cfg_only['converted'], 'configured time is the last of the six non-booking steps; configured without a booking is not converted' );
	$cfg_booked = $C::measures( $cfg + array( 'test_booking' => $now + 60 ), true );
	tzsem_assert( true === $cfg_booked['converted'] && 60 === $cfg_booked['seconds_to_first_booking'], 'booking after configuration converts' );
	$before_cfg = $C::measures( array( 'test_booking' => $now + 5 ) + $cfg, true );
	tzsem_assert( false === $before_cfg['converted'] && $now + 5 === $before_cfg['first_booking_at'], 'a booking seen before configuration is not a conversion' );

	$full = array_fill_keys( array_keys( $C::steps() ), $now );
	$full['test_booking'] = $now + 60;
	$conv = $C::measures( $full, true );
	tzsem_assert( true === $conv['complete'] && 100 === $conv['completion_percent'] && true === $conv['converted'], 'complete setup with a booking is converted' );
	tzsem_assert( 60 === $conv['seconds_to_first_booking'], 'full record gives the time to first booking' );

	$skew = $C::measures( array( 'services' => $now, 'test_booking' => $now - 5 ), true );
	tzsem_assert( 0 === $skew['seconds_to_first_booking'], 'a booking stamped before the first step is clamped to zero, never negative' );
	tzsem_assert_same( 1, $C::measures( array( 'services' => $now, 'bogus' => $now ), true )['steps_done'], 'keys outside the catalogue are not counted as steps' );

	// Malformed stored values are ignored, never read as a time (a text booking time must not become 1970).
	$junk = $C::measures( array( 'services' => 'abc', 'calendar' => 0, 'hours' => -5, 'form' => null, 'customer' => array(), 'test_booking' => 'xyz' ), true );
	tzsem_assert( 0 === $junk['steps_done'] && null === $junk['first_booking_at'] && null === $junk['seconds_to_first_booking'], 'non-numeric, zero, negative and null entries are ignored' );
	$numeric_text = $C::measures( array( 'services' => (string) $now, 'test_booking' => (string) ( $now + 9 ) ), true );
	tzsem_assert( 2 === $numeric_text['steps_done'] && $now + 9 === $numeric_text['first_booking_at'] && 9 === $numeric_text['seconds_to_first_booking'], 'whole-number text times are read as times' );
	tzsem_assert( false === $C::measures( 'not-an-array', true )['converted'] && 0 === $C::measures( 'not-an-array', true )['steps_done'], 'a non-array record measures as empty' );
	// Discovery links (issue #366): off by default, after opt-in and activation only, no registration.
	$active = array( 'services' => true, 'calendar' => false );
	tzsem_assert( true === $C::stored_opt_in( true ), 'same-request explicit opt-in is accepted' );
	tzsem_assert( true === $C::stored_opt_in( '1' ), 'persisted WordPress explicit opt-in is accepted' );
	foreach ( array( false, null, '', '0', 'yes', 'true', 1, array( 1 ) ) as $not_opted_in ) {
		tzsem_assert( false === $C::stored_opt_in( $not_opted_in ), 'absence or malformed value stays off' );
	}
	tzsem_assert( false === $C::discovery_visible( null, $active ), 'discovery links are off when the option was never set' );
	tzsem_assert( false === $C::discovery_visible( false, $active ), 'discovery links stay off when the administrator has not opted in' );
	tzsem_assert( false === $C::discovery_visible( 'yes', $active ), 'a truthy non-boolean option does not turn discovery on' );
	tzsem_assert( false === $C::discovery_visible( true, array() ), 'opt-in alone does not show links before the plugin is in use' );
	tzsem_assert( false === $C::discovery_visible( true, array( 'services' => false, 'calendar' => false ) ), 'no service or calendar means the plugin is not yet in use' );
	tzsem_assert( true === $C::discovery_visible( true, $active ), 'opt-in with a service shows the links' );
	tzsem_assert( true === $C::discovery_visible( true, array( 'calendar' => true ) ), 'opt-in with a calendar shows the links' );

	$links = $C::discovery_links();
	tzsem_assert_same( array( 'pro', 'ai', 'agent' ), array_keys( $links ), 'discovery links cover Pro, AI and Agent in that order' );
	tzsem_assert_same( array( 'tzsem-booking-report', 'tzsem-ai-services', 'tzsem-agent-receipts' ), array_column( $links, 'page' ), 'each discovery link points to an existing admin screen' );
	$text = '';
	foreach ( $links as $link ) { $text .= $link['label'] . ' ' . $link['hint'] . ' '; }
	tzsem_assert( false === stripos( $text, 'register' ) && false === stripos( $text, 'sign up' ) && false === stripos( $text, 'buy' ), 'discovery copy never asks for registration or a purchase' );
	// Issue #366 T4: the Pro link makes no price or product claim (default decision, 2026-12-09).
	foreach ( array( 'no extra cost', 'separate', 'Pro plugin', 'free', 'price', 'included', 'licence', 'license', 'paid' ) as $claim ) {
		tzsem_assert( false === stripos( $links['pro']['hint'] . ' ' . $links['pro']['label'], $claim ), 'Pro link copy has no price or product claim: ' . $claim );
	}
}

// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure (issue #192).
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
