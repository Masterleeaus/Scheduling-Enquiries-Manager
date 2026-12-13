<?php
/**
 * Unit runner. Runs two suites in one process and exits 1 when any assertion in either fails:
 *   1. Standalone pure-PHP suite for the local-free cores (issues 11, 12, 14, 15). Not shipped in the plugin.
 *   2. Free AI case files under tests/unit/cases (bootstrap.php harness).
 * Run: php -l on changed files, then: php tests/unit/run.php
 * No WordPress is needed: ABSPATH is defined here so each class's guard passes.
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }

/* ---- Suite 1: local-free cores ---- */
$GLOBALS['tzsem_tests'] = array( 'pass' => 0, 'fail' => 0, 'failures' => array() );

function tzsem_assert( $condition, $message ) {
	if ( $condition ) {
		$GLOBALS['tzsem_tests']['pass']++;
	} else {
		$GLOBALS['tzsem_tests']['fail']++;
		$GLOBALS['tzsem_tests']['failures'][] = $message;
	}
}

function tzsem_assert_same( $expected, $actual, $message ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- unit suite runs without WordPress, so wp_json_encode() is unavailable; this only builds a failure message.
	tzsem_assert( $expected === $actual, $message . ' | expected ' . json_encode( $expected ) . ' got ' . json_encode( $actual ) );
}

function tzsem_throws( $callable, $message ) {
	try {
		$callable();
		tzsem_assert( false, $message . ' | no exception thrown' );
	} catch ( Throwable $e ) {
		tzsem_assert( true, $message );
	}
}

$root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes';
foreach ( array(
	'class-tzsem-delegated-roles.php',
	'class-tzsem-location-policy.php',
	'class-tzsem-location-registry.php',
	'class-tzsem-recurring-local-times.php',
	'class-tzsem-recurring-series.php',
	'class-tzsem-booking-reports.php',
	'class-tzsem-customer-segments.php',
	'class-tzsem-report-saved-views.php',
	'class-tzsem-agent-tool-permissions.php',
	'class-tzsem-action-receipt.php',
	'class-tzsem-action-receipt-viewer.php',
	'class-tzsem-agent-gateway.php',
	'class-tzsem-booking-report-summary.php',
	'class-tzsem-setup-checklist.php',
	'class-tzsem-workspace-customer-owner.php',
) as $file ) {
	require_once $root . '/' . $file;
}
require_once __DIR__ . '/fixtures/fake-action-source.php';

foreach ( glob( __DIR__ . '/test-*.php' ) as $file ) {
	require_once $file;
}

foreach ( get_defined_functions()['user'] as $fn ) {
	if ( 0 === strpos( $fn, 'tzsem_test_' ) ) {
		$fn();
	}
}

$local_t = $GLOBALS['tzsem_tests'];
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI runner writes plain text to stdout; HTML escaping helpers do not apply.
foreach ( $local_t['failures'] as $failure ) {
	echo 'FAIL ' . $failure . "\n";
}
echo 'Local-free suite: passed ' . $local_t['pass'] . ', failed ' . $local_t['fail'] . "\n";
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
$local_fail = $local_t['fail'];

/* ---- Suite 2: Free AI case files (main harness) ---- */
require __DIR__ . '/bootstrap.php';
foreach ( glob( __DIR__ . '/cases/*.php' ) as $case ) {
	require $case;
}
$pass = $GLOBALS['tzsem_t_pass'];
$fail = $GLOBALS['tzsem_t_fail'];
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI runner writes plain text to stdout; HTML escaping helpers do not apply.
echo "Free AI cases: assertions passed: $pass, failed: $fail\n";

exit( ( $local_fail > 0 || $fail > 0 ) ? 1 : 0 );
