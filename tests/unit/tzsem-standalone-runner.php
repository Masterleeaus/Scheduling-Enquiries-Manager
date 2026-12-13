<?php
/**
 * Standalone runner for the tests/unit/test-*.php files (issue #192).
 *
 * Each test file calls tzsem_test_* functions that use tzsem_assert(). run.php runs them inside one process. When a file
 * is run directly (php tests/unit/test-x.php), its footer loads this runner, which:
 *   - loads the same plugin classes that run.php loads,
 *   - runs every tzsem_test_* function defined by that file,
 *   - prints one PASS or FAIL line per assertion, then a summary line,
 *   - exits 1 on any FAIL, and also when the file ran zero assertions (a file with no checks cannot pass).
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) ) { define( 'TZSEM_UNIT_FILE_RUNNER', true ); }

if ( ! function_exists( 'tzsem_assert' ) ) {
	function tzsem_assert( $condition, $message ) {
		if ( $condition ) {
			$GLOBALS['tzsem_standalone']['pass']++;
			echo 'PASS ' . $message . "\n";
		} else {
			$GLOBALS['tzsem_standalone']['fail']++;
			echo 'FAIL ' . $message . "\n";
		}
	}
}

if ( ! function_exists( 'tzsem_assert_same' ) ) {
	function tzsem_assert_same( $expected, $actual, $message ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone CLI runner without WordPress; only builds a failure message.
		tzsem_assert( $expected === $actual, $message . ' | expected ' . json_encode( $expected ) . ' got ' . json_encode( $actual ) );
	}
}

if ( ! function_exists( 'tzsem_throws' ) ) {
	function tzsem_throws( $callable, $message ) {
		try {
			$callable();
			tzsem_assert( false, $message . ' | no exception thrown' );
		} catch ( Throwable $e ) {
			tzsem_assert( true, $message );
		}
	}
}

/**
 * Runs one test file in this process and returns the exit status (0 all passed, 1 otherwise).
 */
function tzsem_standalone_run( $file ) {
	$GLOBALS['tzsem_standalone'] = array( 'pass' => 0, 'fail' => 0 );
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
		'class-tzsem-workspace-customer-owner.php',
		'class-tzsem-agent-tool-permissions.php',
		'class-tzsem-action-receipt.php',
		'class-tzsem-action-receipt-viewer.php',
		'class-tzsem-agent-gateway.php',
		'class-tzsem-booking-report-summary.php',
		'class-tzsem-setup-checklist.php',
	) as $include ) {
		require_once $root . '/' . $include;
	}
	require_once __DIR__ . '/fixtures/fake-action-source.php';

	// The footer of $file is the script that called this function, so the file is already loaded here.
	require_once $file;
	$ran = 0;
	foreach ( get_defined_functions()['user'] as $fn ) {
		if ( 0 === strpos( $fn, 'tzsem_test_' ) ) {
			$fn();
			$ran++;
		}
	}
	$pass = $GLOBALS['tzsem_standalone']['pass'];
	$fail = $GLOBALS['tzsem_standalone']['fail'];
	if ( 0 === $ran ) {
		echo 'FAIL no tzsem_test_* function defined in ' . basename( $file ) . "\n";
		$fail++;
	}
	if ( 0 === $pass + $fail ) {
		echo 'FAIL no assertions ran in ' . basename( $file ) . "\n";
		$fail++;
	}
	echo basename( $file ) . ': ' . $pass . ' passed, ' . $fail . " failed\n";
	return $fail > 0 ? 1 : 0;
}
