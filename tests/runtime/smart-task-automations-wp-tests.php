<?php
/**
 * The local automations on the Smart Tasks page (issue #580, box 2), on an installed site. The page lists the
 * reminder, follow-up, cancel-unapproved and missed-call add-ons with their state and default timing and a switch for
 * each, shows the urgent enquiry alert and the saved routing rules, and gives each calendar's own timing with a link to
 * its settings. The switch changes only the one add-on and keeps every other selection. A user without
 * manage_options sees nothing. Nothing is sent off the site.
 *   wp eval-file tests/runtime/smart-task-automations-wp-tests.php --user=1
 * Output: PASS/FAIL lines and a summary; exits normally so the CI step gates on the log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_sa'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_sa_check( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_sa'][ $ok ? 'PASS' : 'FAIL' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}
function tzsem_sa_summary() {
	echo 'Summary (smart-task-automations-wp): ' . $GLOBALS['tzsem_sa']['PASS'] . ' passed, ' . $GLOBALS['tzsem_sa']['FAIL'] . " failed\n";
}

foreach ( array( 'TZSEM_Smart_Task_Automations', 'TZSEM_Operations_Monitor', 'TZSEM_Scoped_Store', 'TZSEM_Addon_Support', 'TZSEM_Addon_Loader' ) as $sa_class ) {
	if ( ! class_exists( $sa_class ) ) {
		tzsem_sa_check( 'harness: ' . $sa_class . ' is loaded', false );
		tzsem_sa_summary();
		return;
	}
}

wp_set_current_user( 1 );
$sa_company = (int) TZSEM_Operations_Monitor::company_id();
tzsem_sa_check( 'S0 the administrator has an active company that owns calendar 1', $sa_company > 0 && TZSEM_Scoped_Store::company_for_form( 1 ) === $sa_company, 'company=' . $sa_company );
if ( $sa_company < 1 ) {
	tzsem_sa_summary();
	return;
}

$sa_outside = array();
$sa_http    = static function ( $pre, $args, $url ) use ( &$sa_outside ) {
	$sa_outside[] = (string) $url;
	return new WP_Error( 'tzsem_sa_blocked', 'blocked by the automations test' );
};
add_filter( 'pre_http_request', $sa_http, PHP_INT_MAX, 3 );

$sa_saved_list = TZSEM_Scoped_Store::get( 'tz_sem_addons_active_list', array() );
$sa_render     = static function () use ( $sa_company ) {
	ob_start();
	TZSEM_Smart_Task_Automations::render_section( $sa_company );
	return (string) ob_get_clean();
};

tzsem_sa_check( 'S1 the switch is an admin-post form action', false !== has_action( 'admin_post_' . TZSEM_Smart_Task_Automations::ACTION, array( 'TZSEM_Smart_Task_Automations', 'handle_switch' ) ) );

/* ---- Switching keeps every other selection ---- */
TZSEM_Smart_Task_Automations::load_addons();
$sa_base = array_values( array_diff( is_array( $sa_saved_list ) ? $sa_saved_list : array(), array( 'tzsem-Reminder' ) ) );
$sa_on   = TZSEM_Smart_Task_Automations::switched_list( $sa_base, 'tzsem-Reminder', true );
tzsem_sa_check( 'S2 turning reminders on adds only that add-on', is_array( $sa_on ) && in_array( 'tzsem-Reminder', $sa_on, true ) && array() === array_diff( array_intersect( $sa_base, array_keys( TZSEM_Addon_Loader::domain_ids() ) ), $sa_on ), wp_json_encode( $sa_on ) );
$sa_off = TZSEM_Smart_Task_Automations::switched_list( (array) $sa_on, 'tzsem-Reminder', false );
tzsem_sa_check( 'S3 turning reminders off removes only that add-on', is_array( $sa_off ) && ! in_array( 'tzsem-Reminder', $sa_off, true ) && count( $sa_off ) === count( (array) $sa_on ) - 1, wp_json_encode( $sa_off ) );
tzsem_sa_check( 'S4 an add-on this page does not list cannot be switched here',
	null === TZSEM_Smart_Task_Automations::switched_list( $sa_base, 'tzsem-WebHook', true ) &&
	null === TZSEM_Smart_Task_Automations::switched_list( $sa_base, 'not-an-addon', true ) &&
	null === TZSEM_Smart_Task_Automations::switched_list( $sa_base, 'tzsem-Reminder', 'yes' ) );

/* ---- The page, with reminders on and a calendar timing of its own ---- */
TZSEM_Scoped_Store::update( 'tz_sem_addons_active_list', $sa_on );
$sa_defaults = class_exists( 'TZSEM_Reminder' ) ? TZSEM_Reminder::defaults() : array( 'hours' => 0, 'subject' => '', 'body' => '' );
$sa_option   = TZSEM_Addon_Support::form_option_name( 'reminder', 1 );
$sa_previous = '' === $sa_option ? null : get_option( $sa_option, null );
TZSEM_Addon_Support::save_form_settings( 'reminder', 1, $sa_defaults, array( 'hours' => '24', 'subject' => (string) $sa_defaults['subject'], 'body' => (string) $sa_defaults['body'] ) );
$sa_html = $sa_render();
tzsem_sa_check( 'S5 the page lists the four switchable automations, the urgent alert and the routing rules',
	false !== strpos( $sa_html, 'Local automations' ) && 4 === substr_count( $sa_html, 'name="action" value="' . TZSEM_Smart_Task_Automations::ACTION . '"' ) &&
	false !== strpos( $sa_html, 'Urgent enquiry alert' ) && false !== strpos( $sa_html, 'Enquiry routing rules' ) );
tzsem_sa_check( 'S6 reminders show as on with a switch to turn them off',
	1 === preg_match( '/Reminder emails.*?<td>On<\/td>.*?name="state" value="off".*?Turn off/s', $sa_html ) );
tzsem_sa_check( 'S7 the calendar row shows its own timing and links to its settings',
	false !== strpos( $sa_html, '24 hours before the appointment' ) &&
	false !== strpos( $sa_html, esc_url( add_query_arg( array( 'page' => 'tzsem', 'cal' => 1 ), admin_url( 'admin.php' ) ) ) ) );
tzsem_sa_check( 'S8 every switch form carries a nonce', 4 === substr_count( $sa_html, 'name="_wpnonce"' ) );

/* ---- Reminders off ---- */
TZSEM_Scoped_Store::update( 'tz_sem_addons_active_list', $sa_off );
$sa_html = $sa_render();
tzsem_sa_check( 'S9 with reminders off the row says Off and the calendar timing says switched off',
	1 === preg_match( '/Reminder emails.*?<td>Off<\/td>.*?name="state" value="on"/s', $sa_html ) && false !== strpos( $sa_html, '24 hours before the appointment (switched off)' ) );

/* ---- Someone without manage_options ---- */
$sa_sub = wp_insert_user( array( 'user_login' => 'sa_sub_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password( 20 ), 'role' => 'subscriber' ) );
if ( ! is_wp_error( $sa_sub ) ) {
	wp_set_current_user( $sa_sub );
	tzsem_sa_check( 'S10 a subscriber sees nothing of the automations', '' === $sa_render() );
	wp_set_current_user( 1 );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $sa_sub );
} else {
	tzsem_sa_check( 'S10 a subscriber sees nothing of the automations', false, $sa_sub->get_error_message() );
}

tzsem_sa_check( 'S11 nothing was sent off the site', array() === $sa_outside, implode( ' ', $sa_outside ) );

/* ---- Put the site back ---- */
TZSEM_Scoped_Store::update( 'tz_sem_addons_active_list', is_array( $sa_saved_list ) ? $sa_saved_list : array() );
if ( '' !== $sa_option ) {
	if ( null === $sa_previous ) { delete_option( $sa_option ); } else { update_option( $sa_option, $sa_previous, false ); }
}
remove_filter( 'pre_http_request', $sa_http, PHP_INT_MAX );
tzsem_sa_summary();
