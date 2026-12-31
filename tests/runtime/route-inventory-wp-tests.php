<?php
/**
 * Route and menu inventory stays current (issue #558, box 1). Builds the live inventory with
 * tools/release/route-inventory.php and checks that docs/ROUTE-INVENTORY.md lists exactly the same admin screens,
 * form and AJAX actions, REST routes, shortcodes and scheduled tasks. A new or removed way into the plugin fails
 * here until the document is regenerated.
 *
 * Runs inside a disposable WordPress site, via WP-CLI:
 *   wp eval-file tests/runtime/route-inventory-wp-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail", then a summary. No network call.
 */
if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_rinv'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_rinv_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_rinv'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
}

$tzsem_rinv_repo = dirname( __DIR__, 2 );
$tzsem_rinv_doc  = (string) file_get_contents( $tzsem_rinv_repo . '/docs/ROUTE-INVENTORY.md' );
tzsem_rinv_ok( 'the inventory document exists', '' !== $tzsem_rinv_doc );

// Live keys, one per line, from the generator.
$args = array( '--format=keys' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- read by the included generator
ob_start();
include $tzsem_rinv_repo . '/tools/release/route-inventory.php';
$tzsem_rinv_live = array_values( array_filter( array_map( 'trim', explode( "\n", (string) ob_get_clean() ) ) ) );
tzsem_rinv_ok( 'the live inventory lists admin screens', (bool) preg_grep( '/^screen tzsem$/', $tzsem_rinv_live ), count( $tzsem_rinv_live ) . ' keys' );

// Keys in the document: the first backticked cell of each table row, by section, and the scheduled task list.
$tzsem_rinv_prefix = array( 'Admin screens' => 'screen', 'REST routes' => 'rest', 'Shortcodes' => 'shortcode', 'Scheduled tasks' => 'cron' );
$tzsem_rinv_documented = array();
$tzsem_rinv_optional   = array();
$tzsem_rinv_section    = '';
foreach ( explode( "\n", $tzsem_rinv_doc ) as $line ) {
	if ( 1 === preg_match( '/^## (.+)$/', $line, $m ) ) { $tzsem_rinv_section = trim( $m[1] ); continue; }
	if ( 'Form and AJAX actions' === $tzsem_rinv_section && 1 === preg_match( '/^\| (form|ajax) \| `([^`]+)`/', $line, $m ) ) {
		$tzsem_rinv_documented[] = $m[1] . ' ' . $m[2];
	} elseif ( 'Scheduled tasks' === $tzsem_rinv_section && 1 === preg_match( '/^- `([^`]+)`/', $line, $m ) ) {
		$tzsem_rinv_documented[] = 'cron ' . $m[1];
	} elseif ( isset( $tzsem_rinv_prefix[ $tzsem_rinv_section ] ) && 1 === preg_match( '/^\| `([^`]+)`/', $line, $m ) ) {
		$key = 'Shortcodes' === $tzsem_rinv_section ? trim( $m[1], '[]' ) : str_replace( '\|', '|', $m[1] );
		$tzsem_rinv_documented[] = $tzsem_rinv_prefix[ $tzsem_rinv_section ] . ' ' . $key;
		// Rows that exist only while an add-on is on may be absent from the live site.
		if ( false !== strpos( $line, 'add-on is on' ) ) { $tzsem_rinv_optional[] = $tzsem_rinv_prefix[ $tzsem_rinv_section ] . ' ' . $key; }
	}
}

$tzsem_rinv_missing = array_diff( $tzsem_rinv_live, $tzsem_rinv_documented );
$tzsem_rinv_stale   = array_diff( $tzsem_rinv_documented, $tzsem_rinv_live, $tzsem_rinv_optional );
tzsem_rinv_ok( 'every live screen, action, route, shortcode and scheduled task is in docs/ROUTE-INVENTORY.md', array() === $tzsem_rinv_missing, implode( '; ', array_slice( $tzsem_rinv_missing, 0, 10 ) ) );
tzsem_rinv_ok( 'docs/ROUTE-INVENTORY.md lists nothing that is gone', array() === $tzsem_rinv_stale, implode( '; ', array_slice( $tzsem_rinv_stale, 0, 10 ) ) );

// Every admin screen asks for a capability, and none is open to every signed-in user.
global $submenu;
$tzsem_rinv_open = array();
foreach ( (array) $submenu as $parent => $items ) {
	foreach ( (array) $items as $item ) {
		if ( isset( $item[2] ) && 1 === preg_match( '/^tz/i', (string) $item[2] ) && in_array( (string) $item[1], array( '', 'read', 'exist' ), true ) ) {
			$tzsem_rinv_open[] = (string) $item[2];
		}
	}
}
tzsem_rinv_ok( 'no plugin screen is open to every signed-in user', array() === $tzsem_rinv_open, implode( ', ', $tzsem_rinv_open ) );

// Menu completeness (#558): every plugin screen that has a menu entry is in the plugin's own menu, once each,
// and screens added by other parts of the plugin sit right after the main screen they belong with.
$tzsem_rinv_menu   = isset( $submenu['tzsem'] ) ? array_map( 'strval', array_column( (array) $submenu['tzsem'], 2 ) ) : array();
$tzsem_rinv_dupes  = array_keys( array_filter( array_count_values( $tzsem_rinv_menu ), static function ( $n ) { return $n > 1; } ) );
tzsem_rinv_ok( 'no screen is listed twice in the plugin menu', array() === $tzsem_rinv_dupes, implode( ', ', $tzsem_rinv_dupes ) );
$tzsem_rinv_elsewhere = array();
foreach ( (array) $submenu as $parent => $items ) {
	if ( 'tzsem' === $parent || '' === (string) $parent ) { continue; }
	foreach ( (array) $items as $item ) {
		if ( isset( $item[2] ) && 1 === preg_match( '/^tz/i', (string) $item[2] ) ) { $tzsem_rinv_elsewhere[] = $parent . ' > ' . $item[2]; }
	}
}
tzsem_rinv_ok( 'no plugin screen is listed under another WordPress menu', array() === $tzsem_rinv_elsewhere, implode( ', ', $tzsem_rinv_elsewhere ) );
foreach ( array( 'tz_sem_support' => 'Help', 'tzsem-smart-task-health' => 'Smart Tasks' ) as $tzsem_rinv_slug => $tzsem_rinv_label ) {
	tzsem_rinv_ok( $tzsem_rinv_label . ' is in the plugin menu', in_array( $tzsem_rinv_slug, $tzsem_rinv_menu, true ) );
}
$tzsem_rinv_misplaced = array();
if ( class_exists( 'TZSEM_Admin_Menu' ) && method_exists( 'TZSEM_Admin_Menu', 'menu_groups' ) ) {
	foreach ( TZSEM_Admin_Menu::menu_groups() as $tzsem_rinv_anchor => $tzsem_rinv_group ) {
		$tzsem_rinv_at = array_search( $tzsem_rinv_anchor, $tzsem_rinv_menu, true );
		if ( false === $tzsem_rinv_at ) { continue; }
		$tzsem_rinv_present = array_values( array_intersect( $tzsem_rinv_group, $tzsem_rinv_menu ) );
		$tzsem_rinv_after   = array_slice( $tzsem_rinv_menu, $tzsem_rinv_at + 1, count( $tzsem_rinv_present ) );
		if ( $tzsem_rinv_after !== $tzsem_rinv_present ) { $tzsem_rinv_misplaced[] = $tzsem_rinv_anchor; }
	}
}
// A screen with no set place is listed after Help in whatever order it registered, as FAQ answers was.
$tzsem_rinv_unplaced = class_exists( 'TZSEM_Admin_Menu' ) ? array_values( array_diff( $tzsem_rinv_menu, TZSEM_Admin_Menu::main_menu_order() ) ) : array();
tzsem_rinv_ok( 'every screen in the plugin menu has a set place in the menu order', array() === $tzsem_rinv_unplaced, implode( ', ', $tzsem_rinv_unplaced ) );
tzsem_rinv_ok( 'grouped screens follow the main screen they belong with', array() === $tzsem_rinv_misplaced, implode( ', ', $tzsem_rinv_misplaced ) );

echo esc_html( sprintf( 'Summary (route-inventory-wp): %d passed, %d failed', $GLOBALS['tzsem_rinv']['PASS'], $GLOBALS['tzsem_rinv']['FAIL'] ) ) . "\n";
