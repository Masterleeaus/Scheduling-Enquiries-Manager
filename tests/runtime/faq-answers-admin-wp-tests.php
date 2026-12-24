<?php
/**
 * Real-WordPress checks for the FAQ answers screen (issue #558, box 1; Free, local).
 * The owner adds, approves, moves back to draft and deletes FAQ answers in TZSEM_Knowledge_Store, which FAQ search
 * and the Answer Box read. Staff with plugin access but without manage_options see approved answers only and cannot
 * change them. A stale form changes nothing. Nothing contacts any service. Also checks that the Smart Tasks health
 * screen is in the plugin's own menu.
 *
 * Runs inside a disposable WordPress site, via WP-CLI, from the CI "Extra WordPress test files" step:
 *   wp eval-file tests/runtime/faq-answers-admin-wp-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail", then a summary.
 */
if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_fqa'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_fqa_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_fqa'][ $status ]++;
	echo esc_html( $status . ' faq-answers: ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

if ( ! class_exists( 'TZSEM_FAQ_Answers_Admin' ) || ! class_exists( 'TZSEM_Knowledge_Store' ) ) {
	tzsem_fqa_ok( 'classes are loaded at boot', false );
	echo 'Summary (faq-answers-admin-wp): 0 passed, 1 failed' . "\n";
	exit( 1 );
}
tzsem_fqa_ok( 'classes are loaded at boot', true );

// Count outbound HTTP: this screen must make none.
$GLOBALS['tzsem_fqa_http'] = 0;
add_filter( 'pre_http_request', static function ( $pre ) {
	$GLOBALS['tzsem_fqa_http']++;
	return new WP_Error( 'tzsem_fqa_blocked', 'blocked by test' );
}, 1 );

wp_set_current_user( 1 );
$fqa_company = (int) TZSEM_Local_Business::id();
$fqa_storage = new TZSEM_Scoped_Storage();
$fqa_orig    = $fqa_storage->read( TZSEM_Knowledge_Store::KEY, $fqa_company, null );
$fqa_storage->write( TZSEM_Knowledge_Store::KEY, $fqa_company, array( 'version' => 0, 'entries' => array() ) );

// 1. Menu placement.
global $submenu, $menu;
$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test builds the admin menu.
if ( ! is_array( $menu ) ) { $menu = array(); } // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test builds the admin menu.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
set_current_screen( 'dashboard' );
do_action( 'admin_menu' );
$fqa_slugs = array();
foreach ( (array) ( $submenu['tzsem'] ?? array() ) as $fqa_item ) { $fqa_slugs[] = (string) ( $fqa_item[2] ?? '' ); }
tzsem_fqa_ok( 'FAQ answers is in the plugin menu', in_array( TZSEM_FAQ_Answers_Admin::PAGE, $fqa_slugs, true ) );
tzsem_fqa_ok( 'Smart Tasks health is in the plugin menu', in_array( 'tzsem-smart-task-health', $fqa_slugs, true ) );
$fqa_tools = array();
foreach ( (array) ( $submenu['tools.php'] ?? array() ) as $fqa_item ) { $fqa_tools[] = (string) ( $fqa_item[2] ?? '' ); }
tzsem_fqa_ok( 'Smart Tasks health is no longer under Tools', ! in_array( 'tzsem-smart-task-health', $fqa_tools, true ) );

// 2. Owner adds a draft: kept, not shown to visitors.
$fqa_store = TZSEM_FAQ_Answers_Admin::store();
$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'save', array(
	'question' => 'Do you clean ovens on weekends?',
	'answer'   => 'Yes, oven cleans run on Saturdays from 8 am.',
	'keywords' => TZSEM_FAQ_Answers_Admin::keywords_from( 'oven, weekend, , oven' ),
	'status'   => 'draft',
), 0 );
tzsem_fqa_ok( 'a draft is saved', ! empty( $fqa_r['ok'] ) && 'saved' === $fqa_r['code'], wp_json_encode( $fqa_r ) );
$fqa_id = (string) ( $fqa_r['id'] ?? '' );
$fqa_all = $fqa_store->entries( true );
tzsem_fqa_ok( 'keywords are split, trimmed and de-duplicated', array( 'oven', 'weekend' ) === ( $fqa_all[ $fqa_id ]['keywords'] ?? null ) );
tzsem_fqa_ok( 'a draft is not visible to visitors', array() === $fqa_store->entries( false ) );

// 3. Approve, then FAQ search answers from it locally.
$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'approve', array( 'id' => $fqa_id ), $fqa_store->version() );
tzsem_fqa_ok( 'approve succeeds', ! empty( $fqa_r['ok'] ), wp_json_encode( $fqa_r ) );
tzsem_fqa_ok( 'the approved answer is visible to visitors', isset( $fqa_store->entries( false )[ $fqa_id ] ) );
if ( class_exists( 'TZSEM_Native_FAQ' ) ) {
	$fqa_ans = TZSEM_Native_FAQ::search()->answer( 'do you clean ovens on weekends', 'en' );
	tzsem_fqa_ok( 'FAQ search answers from the approved entry', is_array( $fqa_ans ) && false !== strpos( (string) wp_json_encode( $fqa_ans ), 'Saturdays' ), substr( (string) wp_json_encode( $fqa_ans ), 0, 200 ) );
}

// 4. A stale form changes nothing.
$fqa_stale = $fqa_store->version() - 1;
$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'draft', array( 'id' => $fqa_id ), $fqa_stale );
tzsem_fqa_ok( 'a stale form is refused as a conflict', empty( $fqa_r['ok'] ) && 'conflict' === ( $fqa_r['code'] ?? '' ) );
tzsem_fqa_ok( 'the entry stays approved after a stale form', isset( $fqa_store->entries( false )[ $fqa_id ] ) );


// The exact current version is required and a rendered document snapshot binds its entries to that version.
foreach ( array( null, -1, '1', PHP_INT_MAX ) as $fqa_version ) {
	$fqa_before = $fqa_store->snapshot( true );
	$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'delete', array( 'id' => $fqa_id ), $fqa_version );
	tzsem_fqa_ok( 'invalid or stale version fails without mutation', empty( $fqa_r['ok'] ) && $fqa_before === $fqa_store->snapshot( true ) );
}
tzsem_fqa_ok( 'public and manager snapshot versions match', $fqa_store->snapshot( false )['version'] === $fqa_store->snapshot( true )['version'] );
$fqa_die_handler = static function () {
	return static function ( $message, $title = '', $args = array() ) { throw new RuntimeException( 'wp_die:' . (int) ( $args['response'] ?? 0 ) ); };
};
$fqa_redirect = static function ( $location ) { throw new RuntimeException( 'unexpected redirect' ); };
add_filter( 'wp_die_handler', $fqa_die_handler, 999 );
add_filter( 'wp_redirect', $fqa_redirect, -999 );
$fqa_saved_method = $_SERVER['REQUEST_METHOD'] ?? null;
$fqa_saved_post = $_POST; $fqa_saved_get = $_GET; $fqa_saved_request = $_REQUEST;
$fqa_valid = array( 'op' => 'delete', 'id' => $fqa_id, 'version' => (string) $fqa_store->version(), '_wpnonce' => wp_create_nonce( TZSEM_FAQ_Answers_Admin::ACTION ) );
$fqa_bad_cases = array();
foreach ( array( 'GET', 'P<b></b>OST', ' POST ', 'post', "POST\n", array( 'POST' ) ) as $method ) { $fqa_bad_cases[] = array( $method, $fqa_valid, array(), 405 ); }
$fqa_query_nonce = $fqa_valid; unset( $fqa_query_nonce['_wpnonce'] );
$fqa_bad_cases[] = array( 'POST', $fqa_query_nonce, array( '_wpnonce' => $fqa_valid['_wpnonce'] ), 403 );
$fqa_missing_version = $fqa_valid; unset( $fqa_missing_version['version'] );
$fqa_bad_cases[] = array( 'POST', $fqa_missing_version, array(), 400 );
foreach ( array( '', ' 1', '01', '-1', '+1', "1\n", '1e0', array( '1' ), (string) PHP_INT_MAX . '0' ) as $v ) {
	$fqa_bad = $fqa_valid; $fqa_bad['version'] = $v; $fqa_bad_cases[] = array( 'POST', $fqa_bad, array(), 400 );
}
foreach ( array( 'del!ete', 'DELETE' ) as $op ) { $fqa_bad = $fqa_valid; $fqa_bad['op'] = $op; $fqa_bad_cases[] = array( 'POST', $fqa_bad, array(), 400 ); }
$fqa_bad = $fqa_valid; $fqa_bad['id'] .= "\n"; $fqa_bad_cases[] = array( 'POST', $fqa_bad, array(), 400 );
$fqa_bad = $fqa_valid; $fqa_bad['id'] .= '!'; $fqa_bad_cases[] = array( 'POST', $fqa_bad, array(), 400 );
$fqa_bad = $fqa_valid; $fqa_bad['id'] = array( $fqa_id ); $fqa_bad_cases[] = array( 'POST', $fqa_bad, array(), 400 );
foreach ( $fqa_bad_cases as $case ) {
	$_SERVER['REQUEST_METHOD'] = $case[0]; $_POST = $case[1]; $_GET = $case[2]; $_REQUEST = array_merge( $_GET, $_POST );
	$fqa_before = $fqa_store->snapshot( true ); $fqa_die = '';
	try { TZSEM_FAQ_Answers_Admin::handle(); } catch ( RuntimeException $e ) { $fqa_die = $e->getMessage(); }
	tzsem_fqa_ok( 'invalid direct handler request cannot mutate FAQ', 'wp_die:' . $case[3] === $fqa_die && $fqa_before === $fqa_store->snapshot( true ), $fqa_die );
}
if ( null === $fqa_saved_method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $fqa_saved_method; }
$_POST = $fqa_saved_post; $_GET = $fqa_saved_get; $_REQUEST = $fqa_saved_request;
remove_filter( 'wp_die_handler', $fqa_die_handler, 999 ); remove_filter( 'wp_redirect', $fqa_redirect, -999 );

// 5. Invalid input is refused.
$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'save', array( 'question' => '', 'answer' => 'x', 'status' => 'approved' ), $fqa_store->version() );
tzsem_fqa_ok( 'an empty question is refused', empty( $fqa_r['ok'] ) && 'invalid' === ( $fqa_r['code'] ?? '' ) );
$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'approve', array( 'id' => 'faq_missing' ), $fqa_store->version() );
tzsem_fqa_ok( 'approving a missing entry is refused', empty( $fqa_r['ok'] ) && 'not_found' === ( $fqa_r['code'] ?? '' ) );
$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'unknown', array(), $fqa_store->version() );
tzsem_fqa_ok( 'an unknown change is refused', empty( $fqa_r['ok'] ) );

// 6. Admin screen markup.
ob_start();
TZSEM_FAQ_Answers_Admin::render();
$fqa_html = (string) ob_get_clean();
tzsem_fqa_ok( 'the admin screen lists the answer', false !== strpos( $fqa_html, 'Do you clean ovens on weekends?' ) );
tzsem_fqa_ok( 'the admin screen has the add form with a nonce', false !== strpos( $fqa_html, 'name="action" value="tzsem_faq_answer"' ) && false !== strpos( $fqa_html, 'name="_wpnonce"' ) );

// 7. Staff with plugin access but no manage_options: approved only, no form, no writes.
require_once ABSPATH . 'wp-admin/includes/user.php';
$fqa_staff = wp_insert_user( array( 'user_login' => 'tzsem_fqa_staff_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password( 24 ), 'role' => 'subscriber' ) );
if ( is_wp_error( $fqa_staff ) ) {
	tzsem_fqa_ok( 'staff user created', false, $fqa_staff->get_error_message() );
} else {
	( new WP_User( (int) $fqa_staff ) )->add_cap( 'tz_sem_access' );
	// One draft so the staff view can prove drafts are hidden.
	TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'save', array( 'question' => 'Is parking available on site?', 'answer' => 'Street parking only, sorry.', 'status' => 'draft' ), $fqa_store->version() );
	wp_set_current_user( (int) $fqa_staff );
	$fqa_staff_store = TZSEM_FAQ_Answers_Admin::store();
	tzsem_fqa_ok( 'staff cannot manage', ! TZSEM_FAQ_Answers_Admin::can_manage() );
	$fqa_seen = $fqa_staff_store->entries( false === TZSEM_FAQ_Answers_Admin::can_manage() ? false : true );
	tzsem_fqa_ok( 'staff see approved answers only', 1 === count( $fqa_seen ) && isset( $fqa_seen[ $fqa_id ] ) );
	$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_staff_store, 'delete', array( 'id' => $fqa_id ), $fqa_staff_store->version() );
	tzsem_fqa_ok( 'staff cannot delete', empty( $fqa_r['ok'] ) && 'forbidden' === ( $fqa_r['code'] ?? '' ) );
	ob_start();
	TZSEM_FAQ_Answers_Admin::render();
	$fqa_staff_html = (string) ob_get_clean();
	tzsem_fqa_ok( 'staff screen shows no draft and no form', false === strpos( $fqa_staff_html, 'Is parking available' ) && false === strpos( $fqa_staff_html, 'name="action" value="tzsem_faq_answer"' ) );
	wp_set_current_user( 1 );
	wp_delete_user( (int) $fqa_staff );
}

// 8. Delete.
$fqa_r = TZSEM_FAQ_Answers_Admin::apply( $fqa_store, 'delete', array( 'id' => $fqa_id ), $fqa_store->version() );
tzsem_fqa_ok( 'delete succeeds', ! empty( $fqa_r['ok'] ) && 'deleted' === ( $fqa_r['code'] ?? '' ) );
tzsem_fqa_ok( 'the deleted answer is gone', ! isset( $fqa_store->entries( true )[ $fqa_id ] ) );

tzsem_fqa_ok( 'no outbound HTTP request was made', 0 === $GLOBALS['tzsem_fqa_http'], (string) $GLOBALS['tzsem_fqa_http'] );

// Clean up.
if ( null === $fqa_orig ) {
	TZSEM_Scoped_Store::delete( TZSEM_Knowledge_Store::KEY, $fqa_company );
} else {
	$fqa_storage->write( TZSEM_Knowledge_Store::KEY, $fqa_company, $fqa_orig );
}

$fqa_p = $GLOBALS['tzsem_fqa']['PASS'];
$fqa_f = $GLOBALS['tzsem_fqa']['FAIL'];
echo 'Summary (faq-answers-admin-wp): ' . (int) $fqa_p . ' passed, ' . (int) $fqa_f . ' failed' . "\n";
if ( $fqa_f > 0 ) { exit( 1 ); }
