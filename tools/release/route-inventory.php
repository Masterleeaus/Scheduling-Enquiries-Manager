<?php
/**
 * Route and menu inventory (issue #558, box 1). Prints, as Markdown, every way into the plugin on an installed
 * site: admin screens, form and AJAX actions, REST routes, shortcodes, scheduled tasks, add-ons and role access.
 *
 * Run on a disposable site with the plugin active:
 *   wp eval-file tools/release/route-inventory.php [--format=keys]
 * --format=keys prints one stable key per line (for example "screen tzsem-ai-services"), used by
 * tests/runtime/route-inventory-wp-tests.php to check docs/ROUTE-INVENTORY.md against the live site.
 *
 * Read-only: it builds the admin menu as user 1 and reads WordPress's registries. It sends nothing anywhere.
 * Hooks added only during admin_init or a specific screen load are not seen; the document says so.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$tzsem_inv_keys = in_array( '--format=keys', isset( $args ) && is_array( $args ) ? $args : array(), true );

wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/admin.php';
global $menu, $submenu, $wp_filter, $shortcode_tags, $tzsem_addons_objs_list;
$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- disposable read-only build
$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
set_current_screen( 'dashboard' );
// The plugin loads its add-ons only when one is on or an add-on screen is open. Load them as the Add-ons screen
// does, so their screens and actions are listed too.
// Load every add-on file even when some are already on, as the Add-ons screen does; require_once skips loaded ones.
if ( class_exists( 'TZSEM_Addon_Loader' ) ) {
	foreach ( TZSEM_Addon_Loader::files( WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/addons' ) as $tzsem_inv_file ) {
		require_once $tzsem_inv_file;
	}
}
do_action( 'admin_menu' );

$tzsem_inv_is_ours = static function ( $s ) {
	return 1 === preg_match( '/^(tz|titan-zero-scheduling)/i', (string) $s );
};
$tzsem_inv_callback = static function ( $cb ) {
	if ( is_string( $cb ) ) { return $cb; }
	if ( is_array( $cb ) && 2 === count( $cb ) ) {
		$owner = is_object( $cb[0] ) ? get_class( $cb[0] ) : (string) $cb[0];
		return $owner . '::' . (string) $cb[1];
	}
	return $cb instanceof Closure ? 'closure' : 'callable';
};
$tzsem_inv_clean = static function ( $s ) {
	return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) ) ) );
};

// Admin screens: top-level and submenu entries whose slug or parent is the plugin's.
$tzsem_inv_screens = array();
foreach ( (array) $menu as $item ) {
	if ( isset( $item[2] ) && $tzsem_inv_is_ours( $item[2] ) ) {
		$tzsem_inv_screens[ $item[2] ] = array( 'title' => $tzsem_inv_clean( $item[0] ), 'parent' => '(top level)', 'cap' => (string) $item[1] );
	}
}
foreach ( (array) $submenu as $parent => $items ) {
	foreach ( (array) $items as $item ) {
		if ( ! isset( $item[2] ) || ( ! $tzsem_inv_is_ours( $item[2] ) && ! $tzsem_inv_is_ours( $parent ) ) ) { continue; }
		if ( isset( $tzsem_inv_screens[ $item[2] ] ) && '(top level)' === $tzsem_inv_screens[ $item[2] ]['parent'] ) { continue; }
		$tzsem_inv_screens[ $item[2] ] = array( 'title' => $tzsem_inv_clean( $item[0] ), 'parent' => '' === (string) $parent ? '(not in the menu)' : (string) $parent, 'cap' => (string) $item[1] );
	}
}
ksort( $tzsem_inv_screens );

// Form posts (admin-post.php) and AJAX actions.
$tzsem_inv_actions = array();
foreach ( array_keys( (array) $wp_filter ) as $hook ) {
	if ( 1 !== preg_match( '/^(admin_post_nopriv_|admin_post_|wp_ajax_nopriv_|wp_ajax_)(.+)$/', $hook, $m ) || ! $tzsem_inv_is_ours( $m[2] ) ) { continue; }
	$kind   = 0 === strpos( $m[1], 'admin_post' ) ? 'form' : 'ajax';
	$public = false !== strpos( $m[1], 'nopriv' );
	$key    = $kind . ' ' . $m[2];
	if ( ! isset( $tzsem_inv_actions[ $key ] ) ) {
		$tzsem_inv_actions[ $key ] = array( 'kind' => $kind, 'action' => $m[2], 'signed_in' => false, 'visitors' => false, 'callback' => '' );
	}
	$tzsem_inv_actions[ $key ][ $public ? 'visitors' : 'signed_in' ] = true;
	foreach ( $wp_filter[ $hook ]->callbacks as $cbs ) {
		foreach ( $cbs as $cb ) { $tzsem_inv_actions[ $key ]['callback'] = $tzsem_inv_callback( $cb['function'] ); break 2; }
	}
}
ksort( $tzsem_inv_actions );

// REST routes in the plugin's namespaces.
$tzsem_inv_rest = array();
foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
	if ( 1 !== preg_match( '#^/(tzsem|titan-zero-scheduling-enquiries-manager)/v\d+/.+#', $route ) ) { continue; }
	$methods = array();
	$perms   = array();
	foreach ( $handlers as $h ) {
		$methods = array_merge( $methods, array_keys( array_filter( (array) ( $h['methods'] ?? array() ) ) ) );
		$perms[] = isset( $h['permission_callback'] ) ? $tzsem_inv_callback( $h['permission_callback'] ) : 'none';
	}
	$tzsem_inv_rest[ $route ] = array( 'methods' => implode( ', ', array_unique( $methods ) ), 'perm' => implode( ', ', array_unique( $perms ) ) );
}
ksort( $tzsem_inv_rest );

// Shortcodes.
$tzsem_inv_shortcodes = array();
foreach ( (array) $shortcode_tags as $tag => $cb ) {
	if ( $tzsem_inv_is_ours( $tag ) ) { $tzsem_inv_shortcodes[ $tag ] = $tzsem_inv_callback( $cb ); }
}
ksort( $tzsem_inv_shortcodes );

// Scheduled tasks: the plugin's own list, which deactivation and uninstall clear.
$tzsem_inv_cron_file = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/tzsem-cron-hooks.php';
$tzsem_inv_cron      = is_readable( $tzsem_inv_cron_file ) ? (array) include $tzsem_inv_cron_file : array();
sort( $tzsem_inv_cron );

// Add-ons and role access.
$tzsem_inv_addons = array();
foreach ( (array) $tzsem_addons_objs_list as $id => $obj ) {
	if ( is_object( $obj ) && method_exists( $obj, 'get_addon_name' ) ) {
		$tzsem_inv_addons[ (string) $id ] = array( 'name' => $tzsem_inv_clean( $obj->get_addon_name() ), 'on' => method_exists( $obj, 'addon_is_active' ) && $obj->addon_is_active() );
	}
}
ksort( $tzsem_inv_addons );
$tzsem_inv_roles = array();
foreach ( wp_roles()->roles as $role => $def ) {
	$caps = isset( $def['capabilities'] ) ? array_filter( (array) $def['capabilities'] ) : array();
	// Access is granted by a user_has_cap filter, so ask the filter for a user holding only this role.
	$probe        = new stdClass();
	$probe->roles = array( $role );
	$probe->ID    = 0;
	$granted      = apply_filters( 'user_has_cap', $caps, array( 'tz_sem_access' ), array( 'tz_sem_access', 0 ), $probe );
	$tzsem_inv_roles[ $role ] = array(
		'access' => ! empty( $granted['tz_sem_access'] ),
		'admin'  => ! empty( $caps['manage_options'] ),
	);
}

if ( $tzsem_inv_keys ) {
	foreach ( array_keys( $tzsem_inv_screens ) as $k ) { echo 'screen ' . $k . "\n"; }
	foreach ( array_keys( $tzsem_inv_actions ) as $k ) { echo $k . "\n"; }
	foreach ( array_keys( $tzsem_inv_rest ) as $k ) { echo 'rest ' . $k . "\n"; }
	foreach ( array_keys( $tzsem_inv_shortcodes ) as $k ) { echo 'shortcode ' . $k . "\n"; }
	foreach ( $tzsem_inv_cron as $k ) { echo 'cron ' . $k . "\n"; }
	return;
}

$yes = static function ( $b ) { return $b ? 'yes' : 'no'; };
echo "## Admin screens\n\n| Slug | Title | Parent | Capability |\n|---|---|---|---|\n";
foreach ( $tzsem_inv_screens as $slug => $s ) { echo "| `$slug` | {$s['title']} | `{$s['parent']}` | `{$s['cap']}` |\n"; }
echo "\n## Form and AJAX actions\n\n| Kind | Action | Signed-in users | Visitors | Handler |\n|---|---|---|---|---|\n";
foreach ( $tzsem_inv_actions as $a ) { echo "| {$a['kind']} | `{$a['action']}` | " . $yes( $a['signed_in'] ) . ' | ' . $yes( $a['visitors'] ) . " | `{$a['callback']}` |\n"; }
echo "\n## REST routes\n\n| Route | Methods | Permission check |\n|---|---|---|\n";
foreach ( $tzsem_inv_rest as $route => $r ) { echo '| `' . str_replace( '|', '\|', $route ) . "` | {$r['methods']} | `{$r['perm']}` |\n"; }
echo "\n## Shortcodes\n\n| Shortcode | Handler |\n|---|---|\n";
foreach ( $tzsem_inv_shortcodes as $tag => $cb ) { echo "| `[$tag]` | `$cb` |\n"; }
echo "\n## Scheduled tasks\n\n";
foreach ( $tzsem_inv_cron as $hook ) { echo "- `$hook`\n"; }
echo "\n## Add-ons\n\n| Id | Name | On by default |\n|---|---|---|\n";
foreach ( $tzsem_inv_addons as $id => $a ) { echo "| `$id` | {$a['name']} | " . $yes( $a['on'] ) . " |\n"; }
echo "\n## Role access\n\n| Role | Plugin screens (`tz_sem_access`) | Administrator (`manage_options`) |\n|---|---|---|\n";
foreach ( $tzsem_inv_roles as $role => $r ) { echo "| `$role` | " . $yes( $r['access'] ) . ' | ' . $yes( $r['admin'] ) . " |\n"; }
