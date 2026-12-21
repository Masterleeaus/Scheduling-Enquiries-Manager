<?php
/**
 * Installed WordPress checks for the three dashboard views (issue #558): Business keeps the original dashboard,
 * Operations shows today's work and Intelligence shows local FAQ figures, each behind an allow-listed ?view= and
 * reached from plain tab links. Nothing here calls a hosted service.
 *
 * Runs inside a disposable WordPress site, via WP-CLI, from tests/runtime/run-wp-runtime.sh:
 *   wp eval-file tests/runtime/dashboard-views-runtime-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail".
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_dv'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzsem_dv_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_dv'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

if ( ! class_exists( 'TZSEM_Admin_Menu' ) || ! class_exists( 'TZSEM_Dashboard_Figures' ) ) {
	tzsem_dv_ok( 'dashboard-views: dashboard classes are loaded', false, 'TZSEM_Admin_Menu or TZSEM_Dashboard_Figures is missing' );
	exit( 1 );
}

wp_set_current_user( 1 );

$tzsem_dv_render = function ( $view ) {
	$before = $_GET['view'] ?? null;
	if ( null === $view ) { unset( $_GET['view'] ); } else { $_GET['view'] = $view; }
	ob_start();
	try {
		TZSEM_Admin_Menu::page_dashboard();
	} catch ( Throwable $e ) {
		echo 'RENDER-ERROR ' . esc_html( $e->getMessage() );
	}
	$html = (string) ob_get_clean();
	if ( null === $before ) { unset( $_GET['view'] ); } else { $_GET['view'] = $before; }
	return $html;
};

$tzsem_dv_base = admin_url( 'admin.php?page=tzsem' );

// 1. Business (no view): the original dashboard, with the three tabs and Business marked current.
$tzsem_dv_html = $tzsem_dv_render( null );
tzsem_dv_ok( 'dashboard-views: Business renders without an error', false === strpos( $tzsem_dv_html, 'RENDER-ERROR' ) && false !== strpos( $tzsem_dv_html, 'tzsem-dashboard-view-business' ) );
tzsem_dv_ok( 'dashboard-views: Business keeps the welcome and upcoming bookings cards', false !== strpos( $tzsem_dv_html, 'tzsem-welcome' ) && false !== strpos( $tzsem_dv_html, 'Upcoming bookings' ) );
tzsem_dv_ok( 'dashboard-views: three tabs link to each view', false !== strpos( $tzsem_dv_html, 'href="' . esc_url( $tzsem_dv_base ) . '"' ) && false !== strpos( $tzsem_dv_html, 'href="' . esc_url( add_query_arg( 'view', 'operations', $tzsem_dv_base ) ) . '"' ) && false !== strpos( $tzsem_dv_html, 'href="' . esc_url( add_query_arg( 'view', 'intelligence', $tzsem_dv_base ) ) . '"' ) );
tzsem_dv_ok( 'dashboard-views: the Business tab is marked current', 1 === substr_count( $tzsem_dv_html, 'aria-current="page"' ) && (bool) preg_match( '/nav-tab-active" href="[^"]*page=tzsem" aria-current="page">Business</', $tzsem_dv_html ) );

// 2. Operations: today's work and links to the filtered screens that hold it.
$tzsem_dv_html = $tzsem_dv_render( 'operations' );
tzsem_dv_ok( 'dashboard-views: Operations renders without an error', false === strpos( $tzsem_dv_html, 'RENDER-ERROR' ) && false !== strpos( $tzsem_dv_html, 'tzsem-dashboard-view-operations' ) );
tzsem_dv_ok( 'dashboard-views: Operations shows today in time order', false !== strpos( $tzsem_dv_html, '>Today</h2>' ) && false !== strpos( $tzsem_dv_html, 'Every calendar, in time order' ) );
tzsem_dv_ok( 'dashboard-views: enquiries to review open the list filtered to new', false !== strpos( $tzsem_dv_html, esc_url( admin_url( 'admin.php?page=tz_sem_enquiries&status=new' ) ) ) );
tzsem_dv_ok( 'dashboard-views: Operations does not repeat the Business cards', false === strpos( $tzsem_dv_html, 'tzsem-welcome' ) && false === strpos( $tzsem_dv_html, 'Recent bookings' ) );
$tzsem_dv_ops = TZSEM_Dashboard_Figures::operations();
tzsem_dv_ok( 'dashboard-views: the enquiry count reads the real table', true === $tzsem_dv_ops['new_enquiries_available'], 'new=' . (int) $tzsem_dv_ops['new_enquiries'] );

// 3. Intelligence: local figures only, with the counting opt-in respected.
$tzsem_dv_html = $tzsem_dv_render( 'intelligence' );
tzsem_dv_ok( 'dashboard-views: Intelligence renders without an error', false === strpos( $tzsem_dv_html, 'RENDER-ERROR' ) && false !== strpos( $tzsem_dv_html, 'tzsem-dashboard-view-intelligence' ) );
tzsem_dv_ok( 'dashboard-views: Intelligence says nothing is sent anywhere', false !== strpos( $tzsem_dv_html, 'Nothing is sent anywhere.' ) );
tzsem_dv_ok( 'dashboard-views: topics with no answer open FAQ gaps filtered to missing', false !== strpos( $tzsem_dv_html, esc_url( add_query_arg( 'coverage', 'missing', admin_url( 'admin.php?page=tzsem-ai-gaps' ) ) ) ) );
$tzsem_dv_intel = TZSEM_Dashboard_Figures::intelligence( TZSEM_Company_Read_Context::id(), time() );
if ( ! empty( $tzsem_dv_intel['available'] ) && empty( $tzsem_dv_intel['counted'] ) ) {
	tzsem_dv_ok( 'dashboard-views: question figures show a dash while counting is off', false !== strpos( $tzsem_dv_html, 'Question counting is off' ) );
} else {
	tzsem_dv_ok( 'dashboard-views: counting state is reported', true, 'available=' . wp_json_encode( $tzsem_dv_intel['available'] ) . ' counted=' . wp_json_encode( $tzsem_dv_intel['counted'] ) );
}

// 4. An unknown view falls back to Business.
$tzsem_dv_html = $tzsem_dv_render( 'not-a-view' );
tzsem_dv_ok( 'dashboard-views: an unknown view shows Business', false !== strpos( $tzsem_dv_html, 'tzsem-dashboard-view-business' ) );

echo 'Summary (dashboard-views-runtime): ' . (int) $GLOBALS['tzsem_dv']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_dv']['FAIL'] . " failed\n";
if ( 0 === (int) $GLOBALS['tzsem_dv']['PASS'] ) { echo "FAIL dashboard-views: no check ran\n"; }
exit( (int) $GLOBALS['tzsem_dv']['FAIL'] > 0 ? 1 : 0 );
