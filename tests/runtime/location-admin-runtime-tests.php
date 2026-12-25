<?php
/**
 * Real-WordPress checks for the location admin screens (issue #362): the admin-post handlers' capability and
 * nonce gates, create and update through the handlers, the archive refusal while staff access still uses a
 * location, restore, grants at an archived location, the detail view, and company storage that is not autoloaded.
 *
 * The handlers end in wp_safe_redirect() and exit. This harness captures the redirect URL by making the
 * wp_redirect filter throw, so each handler returns its result code to the test without ending the process.
 *
 * Runs inside a disposable WordPress site, via WP-CLI:
 *   wp eval-file tests/runtime/location-admin-runtime-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail". No live service is called.
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ||
     ! defined( 'DB_NAME' ) || ! preg_match( '/\A(?:tzsem_rt_[A-Za-z0-9_]+|wp_fd_ci)\z/', DB_NAME ) ||
     ! defined( 'DB_HOST' ) || ! preg_match( '/\A(?:127\.0\.0\.1|localhost)(?::[1-9][0-9]{0,4})?\z/', DB_HOST ) ||
     ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
	echo "FAIL harness -- location/staff fixture requires disposable loopback WordPress CLI\n";
	exit( 1 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';

$GLOBALS['tzsem_la'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzsem_la_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_la'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

/** Runs an admin-post handler and returns the notice code it redirects with, or the exception text. */
function tzsem_la_run( $callable ) {
	$GLOBALS['tzsem_la_redirect'] = null;
	$filter = function ( $location ) {
		throw new RuntimeException( 'redirect:' . $location );
	};
	// wp_die() (for example a failed nonce check) would end the process; make it throw so the test can read it.
	$die = function () {
		return function ( $message ) {
			throw new RuntimeException( 'die:' . wp_strip_all_tags( (string) $message ) );
		};
	};
	// Priority -999 runs before WP-CLI's own wp_redirect handler, which would otherwise print a warning.
	add_filter( 'wp_redirect', $filter, -999 );
	add_filter( 'wp_die_handler', $die, 999 );
	try {
		$callable();
		$out = 'no-redirect';
	} catch ( RuntimeException $e ) {
		$out = $e->getMessage();
	} finally {
		remove_filter( 'wp_redirect', $filter, -999 );
		remove_filter( 'wp_die_handler', $die, 999 );
	}
	$query = array();
	if ( 0 === strpos( $out, 'redirect:' ) ) {
		parse_str( (string) wp_parse_url( substr( $out, 9 ), PHP_URL_QUERY ), $query );
	} elseif ( 0 === strpos( $out, 'die:' ) ) {
		$query = array( 'die' => substr( $out, 4 ) );
	}
	return $query;
}

function tzsem_la_post( $action, $fields ) {
	$_POST    = array_merge( array( '_wpnonce' => wp_create_nonce( $action ) ), $fields );
	$_REQUEST = $_POST;
	$_SERVER['REQUEST_METHOD'] = 'POST';
}

function tzsem_la_clear_post() {
	$_POST    = array();
	$_REQUEST = array();
	unset( $_GET['location'], $_GET['tzsem_location_notice'] );
	$_SERVER['REQUEST_METHOD'] = 'GET';
}

$tzsem_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array( 'class-tzsem-delegated-roles.php', 'class-tzsem-location-registry.php', 'class-tzsem-location-store.php', 'class-tzsem-staff-access.php', 'class-tzsem-staff-access-admin.php', 'class-tzsem-location-admin.php', 'class-tzsem-location-policy.php', 'class-tzsem-location-policy-store.php', 'class-tzsem-location-policy-admin.php' ) as $tzsem_file ) {
	if ( ! is_readable( $tzsem_inc . $tzsem_file ) ) {
		tzsem_la_ok( 'location-admin: class file readable', false, $tzsem_file . ' not found in the active plugin' );
		exit( 1 );
	}
	require_once $tzsem_inc . $tzsem_file;
}

$LA  = 'TZSEM_Location_Admin';
$SA  = 'TZSEM_Staff_Access';
$ST  = 'TZSEM_Location_Store';
$co  = '1'; // The site's single business (TZSEM_Scoped_Store::company_id()).
$now = time();
$opt = array( 'tzsem_locations_' . $co, 'tzsem_location_log_' . $co, 'tzsem_staff_access_g_' . $co, 'tzsem_staff_access_l_' . $co, 'tzsem_location_policy_' . $co, 'tzsem_location_policy_log_' . $co, 'tzsem_location_policy_2', 'tzsem_location_policy_log_2', 'tzsem_locations_2', 'tzsem_location_log_2' );

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$admin  = empty( $admins ) ? 0 : (int) $admins[0];
tzsem_la_ok( 'location-admin: a site administrator exists for the run', $admin > 0 );
$original_user = get_current_user_id();
$original_request = array( $_POST, $_GET, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? null );
$missing = new stdClass();
$saved = array();
foreach ( $opt as $k ) { $saved[ $k ] = get_option( $k, $missing ); }
$sub = 0;
try {
wp_set_current_user( $admin );
foreach ( $opt as $k ) { delete_option( $k ); }

// 1. Wiring and gates.
tzsem_la_ok( 'location-admin: booking and access routes have distinct slugs', TZSEM_Location_Admin::PAGE !== TZSEM_Resource_Admin::LOCATIONS_SLUG );
tzsem_la_ok( 'location-admin: access route keeps administrator capability', 'manage_options' === TZSEM_Location_Admin::CAP );
tzsem_la_ok( 'location-admin: save action is registered', false !== has_action( 'admin_post_tzsem_location_save' ) );
tzsem_la_ok( 'location-admin: status action is registered', false !== has_action( 'admin_post_tzsem_location_status' ) );
$sub = wp_create_user( 'rt_la_sub_362', wp_generate_password( 20, true, true ), 'rt-la-sub-362@example.test' );
$sub = is_wp_error( $sub ) ? 0 : (int) $sub;
tzsem_la_ok( 'location-admin: a subscriber lacks the manage_options gate that every write checks', $sub > 0 && ! user_can( $sub, 'manage_options' ) );

// 2. Create through the handler: stored with autoload off, and refusals leave the registry unchanged.
tzsem_la_post( 'tzsem_location_save', array( 'mode' => 'create', 'location_id' => 'loc-n1', 'name' => 'North Depot', 'timezone' => 'Australia/Melbourne' ) );
$q = tzsem_la_run( array( $LA, 'handle_save' ) );
tzsem_la_ok( 'location-admin: administrator creates a location through the handler', 'created' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );
global $wpdb;
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'tzsem_locations_' . $co ) );
tzsem_la_ok( 'location-admin: the location option is not autoloaded', in_array( $autoload, array( 'no', 'off' ), true ), 'autoload=' . var_export( $autoload, true ) );

tzsem_la_post( 'tzsem_location_save', array( 'mode' => 'create', 'location_id' => 'loc-n1', 'name' => 'Again', 'timezone' => 'Australia/Melbourne' ) );
$q = tzsem_la_run( array( $LA, 'handle_save' ) );
tzsem_la_ok( 'location-admin: duplicate id is refused by the handler', 'duplicate_location_id' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );

tzsem_la_post( 'tzsem_location_save', array( 'mode' => 'create', 'location_id' => 'loc n2', 'name' => 'Free text', 'timezone' => 'Australia/Melbourne' ) );
$q = tzsem_la_run( array( $LA, 'handle_save' ) );
tzsem_la_ok( 'location-admin: free-text id with a space is refused', 'invalid_location_id' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );

tzsem_la_post( 'tzsem_location_save', array( 'mode' => 'create', 'location_id' => 'loc-n3', 'name' => 'Bad zone', 'timezone' => 'Mars/Olympus' ) );
$q = tzsem_la_run( array( $LA, 'handle_save' ) );
tzsem_la_ok( 'location-admin: unknown time zone is refused', 'invalid_location_timezone' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );

$_POST = array( 'mode' => 'create', 'location_id' => 'loc-n4', 'name' => 'Replay', 'timezone' => 'Australia/Melbourne', '_wpnonce' => 'forged' );
$_REQUEST = $_POST;
$q = tzsem_la_run( array( $LA, 'handle_save' ) );
tzsem_la_ok( 'location-admin: a request with a bad nonce is refused before any write', isset( $q['die'] ) && ! isset( $q['tzsem_location_notice'] ) && 1 === count( $ST::locations( $co )['locations'] ), wp_json_encode( $q ) );
tzsem_la_clear_post();

// 2b. Exact POST/body nonce and identifier checks: no normalized target or partial write.
$location_snapshot = static function () use ( $co ) { return array( get_option( 'tzsem_locations_' . $co ), get_option( 'tzsem_location_log_' . $co ) ); };
$staff_snapshot = static function () use ( $co ) { return array( get_option( 'tzsem_staff_access_g_' . $co ), get_option( 'tzsem_staff_access_l_' . $co ) ); };
$loc_before = $location_snapshot();
$valid_update = array( 'mode'=>'update', 'location_id'=>'loc-n1', 'name'=>'New name', 'timezone'=>'UTC' );
foreach ( array( 'GET', "POST\n", 'post', array('POST') ) as $bad_method ) {
	tzsem_la_post( 'tzsem_location_save', $valid_update ); $_SERVER['REQUEST_METHOD'] = $bad_method;
	$q = tzsem_la_run( array( $LA, 'handle_save' ) );
	tzsem_la_ok( 'location-admin: noncanonical method refuses save without state or audit change', isset( $q['die'] ) && $loc_before === $location_snapshot() );
}
tzsem_la_post( 'tzsem_location_save', $valid_update ); $_GET['_wpnonce'] = $_POST['_wpnonce']; unset( $_POST['_wpnonce'] ); $_REQUEST=array_merge($_GET,$_POST);
$q = tzsem_la_run( array( $LA, 'handle_save' ) );
tzsem_la_ok( 'location-admin: query-only nonce cannot authorize a POST save', isset( $q['die'] ) && $loc_before === $location_snapshot() ); unset( $_GET['_wpnonce'] );
foreach ( array( array('location_id'=>'<b>loc-n1</b>'), array('location_id'=>array('loc-n1')), array('mode'=>'UPDATE'), array('timezone'=>'<b>UTC</b>'), array('weekly_hours'=>array('1')), array('weekly_hours'=>'<b>1</b>') ) as $bad ) {
	tzsem_la_post( 'tzsem_location_save', array_merge($valid_update,$bad) );
	$q = tzsem_la_run( array( $LA, 'handle_save' ) );
	tzsem_la_ok( 'location-admin: malformed update cannot select or alter a valid location', $loc_before === $location_snapshot() && 'update' !== ($q['tzsem_location_notice']??'') );
}
foreach ( array( array('location_id'=>'<b>loc-n1</b>','status_action'=>'archive'),array('location_id'=>'loc-n1','status_action'=>'ARCHIVE') ) as $bad ) {
	tzsem_la_post( 'tzsem_location_status', $bad ); $q=tzsem_la_run(array($LA,'handle_status'));
	tzsem_la_ok( 'location-admin: malformed archive target or action leaves state and audit unchanged', $loc_before === $location_snapshot() && 'archive' !== ($q['tzsem_location_notice']??'') );
}
tzsem_la_post( 'tzsem_location_status', array('location_id'=>'loc-n1','status_action'=>'archive') ); $_SERVER['REQUEST_METHOD']='GET';
$q=tzsem_la_run(array($LA,'handle_status'));tzsem_la_ok('location-admin: valid owner nonce on GET cannot archive',isset($q['die'])&&$loc_before===$location_snapshot());

// Staff handlers use the real administrator capability, body nonce and exact list.
$SAA='TZSEM_Staff_Access_Admin';
$valid_grant=array('user_id'=>(string)$sub,'role'=>'staff','staff_id'=>'st-362','location_ids'=>array('loc-n1'));
$staff_before=$staff_snapshot();
foreach ( array(array('user_id'=>'-'.(string)$sub),array('user_id'=>array((string)$sub)),array('user_id'=>'1e0'),array('role'=>'STAFF'),array('role'=>'st!aff'),array('staff_id'=>'<b>st-362</b>'),array('location_ids'=>array('loc-n1',array('loc-n1'))),array('location_ids'=>array('loc-n1','<b>loc-n1</b>')),array('location_ids'=>array('loc-n1','loc-n1')),array('location_ids'=>array('x'=>'loc-n1')),array('location_ids'=>'loc-n1'),array('role'=>'company_admin','location_ids'=>array('loc-n1',array('bad')))) as $bad ) {
	tzsem_la_post('tzsem_staff_assign',array_merge($valid_grant,$bad));
	$q=tzsem_la_run(array($SAA,'handle_assign'));
	tzsem_la_ok('staff-admin: malformed grant is refused as a complete request',$staff_before===$staff_snapshot()&&'assigned'!==($q['tzsem_staff_notice']??''));
}
tzsem_la_post('tzsem_staff_assign',$valid_grant);$_SERVER['REQUEST_METHOD']='GET';$q=tzsem_la_run(array($SAA,'handle_assign'));
tzsem_la_ok('staff-admin: valid owner nonce on GET cannot grant',isset($q['die'])&&$staff_before===$staff_snapshot());
tzsem_la_post('tzsem_staff_assign',$valid_grant);$_GET['_wpnonce']=$_POST['_wpnonce'];unset($_POST['_wpnonce']);$_REQUEST=array_merge($_GET,$_POST);
$q=tzsem_la_run(array($SAA,'handle_assign'));tzsem_la_ok('staff-admin: query-only nonce cannot grant',isset($q['die'])&&$staff_before===$staff_snapshot());unset($_GET['_wpnonce']);
wp_set_current_user($sub);tzsem_la_post('tzsem_staff_assign',$valid_grant);$q=tzsem_la_run(array($SAA,'handle_assign'));
tzsem_la_ok('staff-admin: a delegated/nonadministrator cannot grant',isset($q['die'])&&$staff_before===$staff_snapshot());wp_set_current_user($admin);

tzsem_la_post('tzsem_staff_assign',$valid_grant);$q=tzsem_la_run(array($SAA,'handle_assign'));
tzsem_la_ok('staff-admin: exact valid administrator grant is stored','assigned'===($q['tzsem_staff_notice']??'')&&$SA::allowed($co,$sub,'loc-n1','view_schedule'));
$staff_before=$staff_snapshot();$valid_revoke=array('user_id'=>(string)$sub,'location_id'=>'loc-n1');
foreach ( array(array('user_id'=>'-'.(string)$sub),array('location_id'=>'<b>loc-n1</b>'),array('location_id'=>array('loc-n1'))) as $bad ) {
	tzsem_la_post('tzsem_staff_revoke',array_merge($valid_revoke,$bad));$q=tzsem_la_run(array($SAA,'handle_revoke'));
	tzsem_la_ok('staff-admin: malformed revoke preserves the exact grant and audit',$staff_before===$staff_snapshot()&&'revoked'!==($q['tzsem_staff_notice']??''));
}
tzsem_la_post('tzsem_staff_revoke',array('user_id'=>(string)$sub));$q=tzsem_la_run(array($SAA,'handle_revoke'));
tzsem_la_ok('staff-admin: absent revoke location is not an explicit all-location target',$staff_before===$staff_snapshot());
tzsem_la_post('tzsem_staff_revoke',$valid_revoke);$_SERVER['REQUEST_METHOD']='GET';$q=tzsem_la_run(array($SAA,'handle_revoke'));
tzsem_la_ok('staff-admin: valid owner nonce on GET cannot revoke',isset($q['die'])&&$staff_before===$staff_snapshot());
tzsem_la_post('tzsem_staff_revoke',$valid_revoke);$_GET['_wpnonce']=$_POST['_wpnonce'];unset($_POST['_wpnonce']);$_REQUEST=array_merge($_GET,$_POST);
$q=tzsem_la_run(array($SAA,'handle_revoke'));tzsem_la_ok('staff-admin: query-only nonce cannot revoke',isset($q['die'])&&$staff_before===$staff_snapshot());unset($_GET['_wpnonce']);
tzsem_la_post('tzsem_staff_revoke',$valid_revoke);$q=tzsem_la_run(array($SAA,'handle_revoke'));
tzsem_la_ok('staff-admin: exact administrator revoke stores the change','revoked'===($q['tzsem_staff_notice']??'')&&!$SA::allowed($co,$sub,'loc-n1','view_schedule'));
// Valid company-admin controls (form explicitly ignores valid location checkboxes).
$company_grant=array('user_id'=>(string)$sub,'role'=>'company_admin','staff_id'=>'','location_ids'=>array('loc-n1'));
tzsem_la_post('tzsem_staff_assign',$company_grant);$q=tzsem_la_run(array($SAA,'handle_assign'));tzsem_la_ok('staff-admin: valid company admin form remains supported','assigned'===($q['tzsem_staff_notice']??'')&&$SA::allowed($co,$sub,'loc-n1','view_schedule'));
$wide_before=$staff_snapshot();
tzsem_la_post('tzsem_staff_revoke',$valid_revoke);$q=tzsem_la_run(array($SAA,'handle_revoke'));
tzsem_la_ok('staff-admin: targeted revoke with company-wide grant only changes nothing','nothing_to_revoke'===($q['tzsem_staff_notice']??'')&&$wide_before===$staff_snapshot());
tzsem_la_post('tzsem_staff_assign',$valid_grant);$q=tzsem_la_run(array($SAA,'handle_assign'));
tzsem_la_ok('staff-admin: separate scoped grant can coexist with company-wide grant','assigned'===($q['tzsem_staff_notice']??'')&&2===count($SA::grants($co)['grants']));
ob_start();$SAA::render();$mixed_staff_screen=ob_get_clean();
tzsem_la_ok('staff-admin: company-wide revoke has its own explicit empty-target control',1===preg_match('~name="location_id" value=""[^>]*><button[^>]*>Revoke company-wide grant</button>~s',$mixed_staff_screen));
tzsem_la_ok('staff-admin: targeted revoke still renders the exact location control',1===preg_match('~name="location_id" value="loc-n1"[^>]*><button[^>]*>Revoke at this location</button>~s',$mixed_staff_screen));
tzsem_la_post('tzsem_staff_revoke',$valid_revoke);$q=tzsem_la_run(array($SAA,'handle_revoke'));
$remaining=$SA::grants($co)['grants'];tzsem_la_ok('staff-admin: targeted revoke removes scoped row but preserves existing company-wide grant','revoked'===($q['tzsem_staff_notice']??'')&&1===count($remaining)&&'company_admin'===$remaining[0]['role']);
tzsem_la_post('tzsem_staff_assign',$valid_grant);$q=tzsem_la_run(array($SAA,'handle_assign'));
$wide_before=$staff_snapshot();
wp_set_current_user($sub);tzsem_la_post('tzsem_staff_revoke',array('user_id'=>(string)$sub,'location_id'=>''));$q=tzsem_la_run(array($SAA,'handle_revoke'));
tzsem_la_ok('staff-admin: nonadministrator cannot use explicit company-wide revoke',isset($q['die'])&&$wide_before===$staff_snapshot());wp_set_current_user($admin);
tzsem_la_post('tzsem_staff_revoke',array('user_id'=>(string)$sub,'location_id'=>''));$q=tzsem_la_run(array($SAA,'handle_revoke'));
$remaining=$SA::grants($co)['grants'];tzsem_la_ok('staff-admin: explicitly empty company-wide revoke removes only that grant and preserves scoped access','revoked'===($q['tzsem_staff_notice']??'')&&1===count($remaining)&&'staff'===$remaining[0]['role']&&$SA::allowed($co,$sub,'loc-n1','view_schedule')&&!$SA::allowed($co,$sub,'loc-n1','manage_staff'));
tzsem_la_post('tzsem_staff_revoke',$valid_revoke);$q=tzsem_la_run(array($SAA,'handle_revoke'));
tzsem_la_ok('staff-admin: remaining scoped grant can be explicitly revoked','revoked'===($q['tzsem_staff_notice']??'')&&!$SA::allowed($co,$sub,'loc-n1','view_schedule'));
tzsem_la_clear_post();

// 3. Staff grants use the registry: registered and active only.
$g = $SA::assign( $co, $admin, true, array( 'company_id' => $co, 'user_id' => $sub, 'role' => 'staff', 'location_ids' => array( 'loc-n1' ), 'staff_id' => 'st-362' ), $now );
tzsem_la_ok( 'location-admin: grant to a registered active location is accepted', true === $g['ok'], $g['code'] );
$g = $SA::assign( $co, $admin, true, array( 'company_id' => $co, 'user_id' => $sub, 'role' => 'viewer', 'location_ids' => array( 'legacy-9' ), 'staff_id' => null ), $now );
tzsem_la_ok( 'location-admin: grant to an unregistered id is refused', false === $g['ok'] && 'unknown_location' === $g['code'], $g['code'] );

// 4. Archive is refused while a grant uses the location; it succeeds once the grant is revoked; restore works.
tzsem_la_post( 'tzsem_location_status', array( 'location_id' => 'loc-n1', 'status_action' => 'archive' ) );
$q = tzsem_la_run( array( $LA, 'handle_status' ) );
tzsem_la_ok( 'location-admin: archive is refused while staff access uses the location', 'location_in_use' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );
tzsem_la_ok( 'location-admin: a refused archive leaves the location active', 'active' === $ST::locations( $co )['locations'][0]['status'] );

$rv = $SA::revoke( $co, $admin, true, $sub, 'loc-n1', $now );
tzsem_la_ok( 'location-admin: revoking the grant at the location succeeds', true === $rv['ok'], $rv['code'] );
tzsem_la_post( 'tzsem_location_status', array( 'location_id' => 'loc-n1', 'status_action' => 'archive' ) );
$q = tzsem_la_run( array( $LA, 'handle_status' ) );
tzsem_la_ok( 'location-admin: archive succeeds once no grant uses the location', 'archive' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );
$g = $SA::assign( $co, $admin, true, array( 'company_id' => $co, 'user_id' => $sub, 'role' => 'viewer', 'location_ids' => array( 'loc-n1' ), 'staff_id' => null ), $now );
tzsem_la_ok( 'location-admin: an archived location takes no new grant', false === $g['ok'] && 'unknown_location' === $g['code'], $g['code'] );

tzsem_la_post( 'tzsem_location_status', array( 'location_id' => 'loc-n1', 'status_action' => 'restore' ) );
$q = tzsem_la_run( array( $LA, 'handle_status' ) );
tzsem_la_ok( 'location-admin: restore reactivates the location', 'restore' === ( $q['tzsem_location_notice'] ?? '' ) && 'active' === $ST::locations( $co )['locations'][0]['status'], wp_json_encode( $q ) );

// 5. Update through the handler: rename changes the name and logs only field names; the id is fixed.
tzsem_la_post( 'tzsem_location_save', array( 'mode' => 'update', 'location_id' => 'loc-n1', 'name' => 'North Depot (renamed)', 'timezone' => 'Australia/Sydney' ) );
$q = tzsem_la_run( array( $LA, 'handle_save' ) );
$row = $ST::locations( $co )['locations'][0];
tzsem_la_ok( 'location-admin: rename through the handler stores the new name and zone', 'update' === ( $q['tzsem_location_notice'] ?? '' ) && 'North Depot (renamed)' === $row['name'] && 'Australia/Sydney' === $row['timezone'], wp_json_encode( $q ) );
$log = $ST::log( $co );
tzsem_la_ok( 'location-admin: the operation log records ids and field names, not values', ! empty( $log ) && false === strpos( wp_json_encode( $log ), 'North Depot' ) && false === strpos( wp_json_encode( $log ), 'Sydney' ) );

// 6. Screens: list and detail render for the administrator; an unknown id says so.
$_GET['location'] = 'loc-n1';
ob_start();
$LA::render();
$detail = ob_get_clean();
tzsem_la_ok( 'location-admin: detail view shows access, the log and the edit form', false !== strpos( $detail, 'Staff access at this location' ) && false !== strpos( $detail, 'Operation log for this location' ) && false !== strpos( $detail, 'tzsem_location_save' ) );

$_GET['location'] = 'loc-nowhere';
ob_start();
$LA::render();
$missing = ob_get_clean();
tzsem_la_ok( 'location-admin: detail view for an unknown id says it is not registered', false !== strpos( $missing, 'That location is not registered.' ) );
unset( $_GET['location'] );

ob_start();
$LA::render();
$list = ob_get_clean();
tzsem_la_ok( 'location-admin: list view shows the registered name', false !== strpos( $list, 'North Depot (renamed)' ) );

// 7. Legacy grants: a grant at an id that is not registered is listed with a flag and keeps its revoke control.
$legacy = TZSEM_Delegated_Roles::validate( array( 'company_id' => $co, 'user_id' => $sub, 'role' => 'viewer', 'location_ids' => array( 'legacy-9' ), 'staff_id' => null ) );
update_option( 'tzsem_staff_access_g_' . $co, array( $legacy ), false );
ob_start();
TZSEM_Staff_Access_Admin::render();
$staff_screen = ob_get_clean();
tzsem_la_ok( 'location-admin: a legacy grant at an unregistered id is flagged on the staff access screen', false !== strpos( $staff_screen, 'legacy-9 (not registered: legacy grant)' ) );
tzsem_la_ok( 'location-admin: a legacy grant keeps its revoke control', false !== strpos( $staff_screen, 'Revoke at this location' ) );

// 8. Company isolation: a location registered for another company is not active or grantable for this one.
$other = TZSEM_Location_Store::add( '2', $admin, array( 'id' => 'loc-x1', 'name' => 'Other business site', 'timezone' => 'UTC', 'status' => 'active' ), $now );
tzsem_la_ok( 'location-admin: a location can be registered for a second company', true === $other['ok'], $other['code'] );
tzsem_la_ok( 'location-admin: another company\'s location is not in this company\'s registry', null === TZSEM_Location_Registry::find( $ST::locations( $co )['locations'], 'loc-x1' ) );
tzsem_la_ok( 'location-admin: another company\'s location is not active for this company', false === $ST::has_active( $co, array( 'loc-x1' ) ) );
$x = $SA::assign( $co, $admin, true, array( 'company_id' => $co, 'user_id' => $sub, 'role' => 'viewer', 'location_ids' => array( 'loc-x1' ), 'staff_id' => null ), $now );
tzsem_la_ok( 'location-admin: a grant in this company to another company\'s location is refused', false === $x['ok'] && 'unknown_location' === $x['code'], $x['code'] );
delete_option( 'tzsem_locations_2' );
delete_option( 'tzsem_location_log_2' );

// 8b. Negative cases (issue #362, closure checklist): a subscriber cannot write through either handler, and a
// location from another company is not shown on this company's detail view.
$before_locations = wp_json_encode( $ST::locations( $co )['locations'] );
wp_set_current_user( $sub );
tzsem_la_post( 'tzsem_location_save', array( 'mode' => 'create', 'location_id' => 'loc-sub', 'name' => 'Sneaky', 'timezone' => 'UTC' ) );
$q = tzsem_la_run( array( $LA, 'handle_save' ) );
tzsem_la_ok( 'location-admin: a subscriber cannot create a location through the save handler', isset( $q['die'] ) && wp_json_encode( $ST::locations( $co )['locations'] ) === $before_locations, wp_json_encode( $q ) );
tzsem_la_post( 'tzsem_location_status', array( 'location_id' => 'loc-n1', 'status_action' => 'archive' ) );
$q = tzsem_la_run( array( $LA, 'handle_status' ) );
tzsem_la_ok( 'location-admin: a subscriber cannot archive a location through the status handler', isset( $q['die'] ) && 'active' === $ST::locations( $co )['locations'][0]['status'], wp_json_encode( $q ) );
tzsem_la_clear_post();
wp_set_current_user( $admin );
$_GET['location'] = 'loc-x1';
ob_start();
$LA::render();
$foreign = ob_get_clean();
tzsem_la_ok( 'location-admin: another company\'s location id shows as not registered on this detail view', false !== strpos( $foreign, 'That location is not registered.' ) && false === strpos( $foreign, 'Other business site' ) );
unset( $_GET['location'] );

// 9. Bulk enable and disable of location policy rules (issue #363, T2). One admin-post caller, its own
// capability and nonce, one atomic write, and company scope from the tenant, not the form.
$PS = 'TZSEM_Location_Policy_Store';
$PA = 'TZSEM_Location_Policy_Admin';
$rule_of = function ( $id, $company, $enabled ) {
	return array( 'id' => $id, 'company_id' => $company, 'location_id' => '*', 'services' => array( '*' ), 'min_amount_minor' => null, 'action' => 'require_approval', 'staff_ids' => array(), 'enabled' => $enabled );
};
$PS::save_rules( $co, array( $rule_of( 'pr-1', $co, true ), $rule_of( 'pr-2', $co, false ) ) );
$PS::save_rules( '2', array( $rule_of( 'pr-x', '2', true ) ) );
$enabled_of = function ( $company, $id ) use ( $PS ) {
	foreach ( $PS::rules( $company ) as $r ) { if ( $r['id'] === $id ) { return $r['enabled']; } }
	return null;
};
$cross = null;
try { $PS::save_rules( $co, array( $rule_of( 'pr-9', '2', true ) ) ); } catch ( InvalidArgumentException $e ) { $cross = $e->getMessage(); }
tzsem_la_ok( 'policy-bulk: a rule from another company is refused by the store and nothing is saved', 'cross_company_rule' === $cross && null === $enabled_of( $co, 'pr-9' ), (string) $cross );

// Gate: a subscriber (no manage_options) is refused before any write, and the rule keeps its state.
wp_set_current_user( $sub );
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'disable', 'rule_ids' => array( 'pr-1' ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: a subscriber without the capability is refused with a 403 and nothing changes', isset( $q['die'] ) && true === $enabled_of( $co, 'pr-1' ), wp_json_encode( $q ) );
tzsem_la_clear_post();
wp_set_current_user( $admin );

// Nonce: a forged nonce is refused before any write.
$_POST = array( 'mode' => 'disable', 'rule_ids' => array( 'pr-1' ), '_wpnonce' => 'forged' );
$_REQUEST = $_POST;
$_SERVER['REQUEST_METHOD'] = 'POST';
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: a bad nonce is refused before any write', isset( $q['die'] ) && true === $enabled_of( $co, 'pr-1' ), wp_json_encode( $q ) );
tzsem_la_clear_post();

// A query-string nonce, even if valid for the administrator, is not a POST authorisation.
$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = array(); $_GET['_wpnonce'] = wp_create_nonce( 'tzsem_policy_bulk' ); $_REQUEST = $_GET;
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: valid owner nonce on GET is refused', isset( $q['die'] ) && true === $enabled_of( $co, 'pr-1' ) );
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = array( 'mode' => 'disable', 'rule_ids' => array( 'pr-1' ) ); $_REQUEST = array_merge( $_GET, $_POST );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: POST with query-only nonce is refused', isset( $q['die'] ) && true === $enabled_of( $co, 'pr-1' ) );
unset( $_GET['_wpnonce'] ); tzsem_la_clear_post();
foreach ( array( 'P<b></b>OST', ' POST ', 'post', array( 'POST' ) ) as $method ) {
	tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'disable', 'rule_ids' => array( 'pr-1' ) ) );
	$_SERVER['REQUEST_METHOD'] = $method;
	$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
	tzsem_la_ok( 'policy-bulk: malformed method is refused', isset( $q['die'] ) && true === $enabled_of( $co, 'pr-1' ) );
	tzsem_la_clear_post();
}
foreach ( array( 'disab!le', 'DISABLE', ' disable ', 'ena!ble', 'ENABLE', ' enable ', array( 'disable' ) ) as $mode ) {
	tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => $mode, 'rule_ids' => array( 'pr-1', 'pr-2' ) ) );
	$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
	tzsem_la_ok( 'policy-bulk: malformed mode is refused', 'unknown_mode' === ( $q['tzsem_location_notice'] ?? '' ) && true === $enabled_of( $co, 'pr-1' ) && false === $enabled_of( $co, 'pr-2' ) );
	tzsem_la_clear_post();
}

tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'disable', 'rule_ids' => array( 'pr-1', array( 'pr-2' ) ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: valid plus nested id refuses the entire batch', 'policy_refused_invalid_bulk_rule_id' === ( $q['tzsem_location_notice'] ?? '' ) && true === $enabled_of( $co, 'pr-1' ) );
tzsem_la_clear_post();

// Happy path: disable one selected rule in one write; the other rule is untouched.
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'disable', 'rule_ids' => array( 'pr-1' ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: admin disables a selected rule through the handler', 'policy_disabled' === ( $q['tzsem_location_notice'] ?? '' ) && false === $enabled_of( $co, 'pr-1' ), wp_json_encode( $q ) );
tzsem_la_ok( 'policy-bulk: a rule that was not selected keeps its state', false === $enabled_of( $co, 'pr-2' ) );

// Atomic refusal: one unknown id in the batch refuses the whole batch; the selected valid rule is not changed.
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'enable', 'rule_ids' => array( 'pr-1', 'pr-missing' ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: a batch with an unknown id is refused and writes nothing', 'policy_refused_unknown_rule_ids' === ( $q['tzsem_location_notice'] ?? '' ) && false === $enabled_of( $co, 'pr-1' ), wp_json_encode( $q ) );

// Other tenant: a rule that belongs to company 2 cannot be changed from company 1's screen.
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'disable', 'rule_ids' => array( 'pr-x' ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: another company\'s rule id is refused as unknown', 'policy_refused_unknown_rule_ids' === ( $q['tzsem_location_notice'] ?? '' ) && true === $enabled_of( '2', 'pr-x' ), wp_json_encode( $q ) );

// Input limits and modes: empty batch, duplicate ids, unknown mode, and array values are refused.
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'enable', 'rule_ids' => array() ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: an empty batch is refused', 'policy_refused_bulk_size_out_of_range' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'enable', 'rule_ids' => array( 'pr-2', 'pr-2' ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: duplicate ids are refused', 'policy_refused_duplicate_bulk_rule_id' === ( $q['tzsem_location_notice'] ?? '' ) && false === $enabled_of( $co, 'pr-2' ), wp_json_encode( $q ) );
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'delete', 'rule_ids' => array( 'pr-2' ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: an unknown mode is refused', 'unknown_mode' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'enable', 'rule_ids' => array( array( 'pr-2' ) ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: a nested array as an id refuses the entire batch', 'policy_refused_invalid_bulk_rule_id' === ( $q['tzsem_location_notice'] ?? '' ), wp_json_encode( $q ) );

// Enable through the handler, then the log: ids and action only, no rule values.
tzsem_la_post( 'tzsem_policy_bulk', array( 'mode' => 'enable', 'rule_ids' => array( 'pr-1' ) ) );
$q = tzsem_la_run( array( $PA, 'handle_bulk' ) );
tzsem_la_ok( 'policy-bulk: admin enables a selected rule through the handler', 'policy_enabled' === ( $q['tzsem_location_notice'] ?? '' ) && true === $enabled_of( $co, 'pr-1' ), wp_json_encode( $q ) );
$plog = $PS::log( $co );
tzsem_la_ok( 'policy-bulk: the log records the action, actor and rule id', ! empty( $plog ) && 'policy_bulk_enable' === $plog[0]['action'] && (int) $admin === (int) $plog[0]['actor_id'] && array( 'pr-1' ) === $plog[0]['rule_ids'] );
tzsem_la_ok( 'policy-bulk: the log holds no rule values', false === strpos( wp_json_encode( $plog ), 'require_approval' ) );
tzsem_la_ok( 'policy-bulk: policy rules are stored with autoload off', in_array( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'tzsem_location_policy_' . $co ) ), array( 'no', 'off' ), true ) );

// Screen: the Locations list shows the policy section with a checkbox per rule for this company only.
$_GET = array();
ob_start();
$LA::render();
$policy_screen = ob_get_clean();
tzsem_la_ok( 'policy-bulk: the Locations screen shows the rule checkboxes', false !== strpos( $policy_screen, 'name="rule_ids[]" value="pr-1"' ) && false === strpos( $policy_screen, 'pr-x' ) );

$PS::save_rules( '2', array() );
delete_option( 'tzsem_location_policy_2' );
delete_option( 'tzsem_location_policy_log_2' );
delete_option( 'tzsem_location_policy_' . $co );
delete_option( 'tzsem_location_policy_log_' . $co );

} finally {
	// Restore the exact option values and test identity even if a check throws.
	foreach ( $opt as $k ) {
		if ( $missing === $saved[ $k ] ) { delete_option( $k ); } else { update_option( $k, $saved[ $k ], false ); }
	}
	wp_set_current_user( $original_user );
	if ( $sub > 0 ) { wp_delete_user( $sub ); }
	list( $_POST, $_GET, $_REQUEST, $original_method ) = $original_request;
	if ( null === $original_method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $original_method; }
}

echo 'Summary (location-admin-runtime): ' . (int) $GLOBALS['tzsem_la']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_la']['FAIL'] . " failed\n";
exit( (int) $GLOBALS['tzsem_la']['FAIL'] > 0 ? 1 : 0 );
