<?php
/**
 * Dashboard views (issue #558): Business, Operations and Intelligence. The view selector is pure and allow-listed;
 * the views read only local figures and link to existing filtered screens. Installed checks live in
 * tests/runtime/dashboard-views-runtime-tests.php.
 */
require_once __DIR__ . '/wp-stubs.php';

function tzsem_test_dashboard_views() {
	$root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
	require_once $root . 'class-tzsem-dashboard-figures.php';
	$F = 'TZSEM_Dashboard_Figures';

	tzsem_assert_same( array( 'business', 'operations', 'intelligence' ), array_keys( $F::views() ), 'three views in tab order, Business first' );
	tzsem_assert_same( 'business', $F::view_from( '' ), 'no view means Business' );
	tzsem_assert_same( 'operations', $F::view_from( 'operations' ), 'Operations is selected by name' );
	tzsem_assert_same( 'intelligence', $F::view_from( ' Intelligence ' ), 'view names ignore case and spaces' );
	tzsem_assert_same( 'business', $F::view_from( 'reports' ), 'an unknown view falls back to Business' );
	tzsem_assert_same( 'business', $F::view_from( array( 'operations' ) ), 'a non-string view falls back to Business' );

	$menu    = (string) file_get_contents( $root . 'class-tzsem-admin-menu.php' );
	$figures = (string) file_get_contents( $root . 'class-tzsem-dashboard-figures.php' );
	tzsem_assert( false !== strpos( $menu, "TZSEM_Dashboard_Figures::view_from(" ), 'the dashboard reads the view through the allow-list' );
	tzsem_assert( false !== strpos( $menu, "'&status=new'" ), 'enquiries to review open the enquiry list filtered to new' );
	tzsem_assert( false !== strpos( $menu, "add_query_arg( 'coverage', 'missing', \$gaps_url )" ), 'topics with no answer open FAQ gaps filtered to missing' );
	tzsem_assert( false !== strpos( $figures, "\$out['counted']        = TZSEM_Ai_Free_Core::consent_granted()" ), 'question figures follow the counting opt-in' );
	tzsem_assert( false === stripos( substr( $menu, (int) strpos( $menu, 'function render_dashboard_intelligence' ), 4000 ), 'Hosted_Client' ), 'the Intelligence view makes no hosted call' );
}

// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure (issue #192).
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
