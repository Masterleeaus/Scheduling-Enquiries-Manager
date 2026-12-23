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

echo esc_html( sprintf( 'Summary (route-inventory-wp): %d passed, %d failed', $GLOBALS['tzsem_rinv']['PASS'], $GLOBALS['tzsem_rinv']['FAIL'] ) ) . "\n";
