<?php
/**
 * Real-WordPress checks for the get-started screen (issue #15): the checklist reads real counts, self-reported
 * steps are marked only by the administrator, progress is recorded only with consent, the screen is shown only
 * to administrators, and the Get started screen shows no admin notice (issue #366).
 *
 * Runs inside a disposable WordPress site, via WP-CLI, from tests/runtime/run-wp-runtime.sh:
 *   wp eval-file tests/runtime/setup-page-runtime-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail". No live service is called.
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'DB_NAME' ) ||
     ! preg_match( '/^(?:tzsem_rt_[A-Za-z0-9_]+|wp_fd_ci)$/D', DB_NAME ) || ! defined( 'DB_HOST' ) ||
     ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?$/D', DB_HOST ) ||
     ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
	echo "FAIL harness -- disposable loopback WP-CLI site required\n";
	exit( 1 );
}

$GLOBALS['tzsem_sp'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzsem_sp_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_sp'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

$tzsem_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
if ( ! is_readable( $tzsem_inc . 'class-tzsem-setup-page.php' ) ) {
	tzsem_sp_ok( 'setup-page: class file readable', false, 'class-tzsem-setup-page.php not found in the active plugin' );
	exit( 1 );
}
require_once $tzsem_inc . 'class-tzsem-setup-checklist.php';
require_once $tzsem_inc . 'class-tzsem-setup-page.php';

$sp_user_before = get_current_user_id();
$sp_missing = new stdClass();
$sp_options_before = array();
foreach ( array( TZSEM_Setup_Checklist::CONSENT_OPTION, TZSEM_Setup_Checklist::PROGRESS_OPTION, TZSEM_Setup_Checklist::MANUAL_OPTION, TZSEM_Setup_Checklist::DISCOVERY_OPTION ) as $sp_option ) { $sp_options_before[$sp_option] = get_option( $sp_option, $sp_missing ); }
wp_set_current_user( 1 );
delete_option( TZSEM_Setup_Checklist::CONSENT_OPTION );
delete_option( TZSEM_Setup_Checklist::PROGRESS_OPTION );
delete_option( TZSEM_Setup_Checklist::MANUAL_OPTION );

$sp_render = function () {
	ob_start();
	TZSEM_Setup_Page::render();
	return ob_get_clean();
};

// 1. Checklist on an empty site: every detected step is to do, and the count is shown.
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: administrator sees the checklist', false !== strpos( $sp_html, 'Setup checklist' ) && false !== strpos( $sp_html, 'of 7 steps done.' ) );
tzsem_sp_ok( 'setup-page: operating hours is marked as self-reported', false !== strpos( $sp_html, 'Operating hours</strong>: To do (you mark this)' ) );

// Issue #558: a save shows a readable message, never the raw result code; an unknown code shows nothing.
$_GET['tzsem_setup_notice'] = 'progress_on';
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: forged progress-on notice cannot claim success while recording is off', false !== strpos( $sp_html, 'notice-error' ) && false === strpos( $sp_html, 'Progress records are on. Steps are recorded on this site only.' ) && false === strpos( $sp_html, '<p>progress_on</p>' ) );
$_GET['tzsem_setup_notice'] = 'bad_request';
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: a refused request shows an error message', false !== strpos( $sp_html, 'notice-error' ) && false !== strpos( $sp_html, 'Nothing was changed.' ) );
$_GET['tzsem_setup_notice'] = 'made_up_code';
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: an unknown result code shows no notice', false === strpos( $sp_html, 'made_up_code' ) && false === strpos( $sp_html, 'is-dismissible' ) );
unset( $_GET['tzsem_setup_notice'] );
tzsem_sp_ok( 'setup-page: every result code has a message', array() === array_diff( array( 'saved', 'progress_on', 'progress_off', 'progress_cleared', 'discovery_on', 'discovery_off', 'bad_request' ), array_keys( TZSEM_Setup_Page::notice_messages() ) ) );
tzsem_sp_ok( 'setup-page: hosted services copy names the Intelligence screen', false !== strpos( $sp_html, 'record consent on the Intelligence screen' ) && false === strpos( $sp_html, 'Integrations tab' ) );

// 2. Self-reported steps are marked only by the administrator's save, and show as done.
update_option( TZSEM_Setup_Checklist::MANUAL_OPTION, array( 'hours' => true, 'reminders' => false, 'form' => false ), false );
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: a self-reported step shows done once marked', false !== strpos( $sp_html, 'Operating hours</strong>: Done (you mark this)' ) );
tzsem_sp_ok( 'setup-page: a self-reported step is not done by default', false !== strpos( $sp_html, 'Configure reminders</strong>: To do (you mark this)' ) );
// Issue #558: configured, published and tested are shown apart; a marked hours step counts toward Configured only.
$sp_booking_opt    = class_exists( 'TZSEM_Client_Portal' ) ? TZSEM_Client_Portal::OPT_BOOKING_PAGE : 'tz_sem_booking_page_id';
$sp_booking_before = get_option( $sp_booking_opt, null );
delete_option( $sp_booking_opt );
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: steps are grouped by launch stage', false !== strpos( $sp_html, 'tzsem-setup-stage-configure' ) && false !== strpos( $sp_html, 'tzsem-setup-stage-publish' ) && false !== strpos( $sp_html, 'tzsem-setup-stage-test' ) );
tzsem_sp_ok( 'setup-page: published stage is not done by configuration alone', false !== strpos( $sp_html, 'Published: 0 of 1' ) );

// Issue #558: the booking page made on Forms & portal counts as published once it is live with the booking shortcode.
$sp_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Setup check booking page', 'post_content' => '[tz_sem_booking_page]' ) );
if ( $sp_page && ! is_wp_error( $sp_page ) ) {
	update_option( $sp_booking_opt, (int) $sp_page, false );
	$sp_html = $sp_render();
	tzsem_sp_ok( 'setup-page: a published booking page is found automatically', false !== strpos( $sp_html, 'Publish the booking form</strong>: Done (found automatically)' ) && false !== strpos( $sp_html, 'Published: 1 of 1' ) );
	wp_update_post( array( 'ID' => (int) $sp_page, 'post_status' => 'draft' ) );
	$sp_html = $sp_render();
	tzsem_sp_ok( 'setup-page: a draft booking page does not count as published', false !== strpos( $sp_html, 'Publish the booking form</strong>: To do (found automatically, or you mark this)' ) && false !== strpos( $sp_html, 'Published: 0 of 1' ) );
	wp_update_post( array( 'ID' => (int) $sp_page, 'post_status' => 'publish', 'post_password' => 'fixture-only' ) );
	$sp_html = $sp_render();
	tzsem_sp_ok( 'setup-page: a protected booking page is not automatically counted', false === TZSEM_Setup_Checklist::booking_page_published() && false !== strpos( $sp_html, 'Published: 0 of 1' ) );
	wp_update_post( array( 'ID' => (int) $sp_page, 'post_password' => '', 'post_content' => '[[tz_sem_booking_page]]' ) );
	tzsem_sp_ok( 'setup-page: a literal booking shortcode does not count', false === TZSEM_Setup_Checklist::booking_page_published() );
	wp_update_post( array( 'ID' => (int) $sp_page, 'post_content' => '[[tz_sem_booking_page]] [tz_sem_booking_page]' ) );
	tzsem_sp_ok( 'setup-page: a real shortcode still counts beside a literal one', true === TZSEM_Setup_Checklist::booking_page_published() );
	wp_update_post( array( 'ID' => (int) $sp_page, 'post_status' => 'publish', 'post_content' => 'No form here.' ) );
	tzsem_sp_ok( 'setup-page: a published page without the booking shortcode does not count', false === TZSEM_Setup_Checklist::booking_page_published() );
	wp_delete_post( (int) $sp_page, true );
} else {
	tzsem_sp_ok( 'setup-page: booking page fixture created', false, 'wp_insert_post failed' );
}
if ( null === $sp_booking_before ) { delete_option( $sp_booking_opt ); } else { update_option( $sp_booking_opt, $sp_booking_before, false ); }
$sp_html = $sp_render();

// 3. Progress records: off by default, nothing written; on, done steps are stamped; off again, nothing new.
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: progress records are off by default', false !== strpos( $sp_html, 'Progress records are off. Nothing is recorded.' ) && false === get_option( TZSEM_Setup_Checklist::PROGRESS_OPTION, false ) );
update_option( TZSEM_Setup_Checklist::CONSENT_OPTION, true, false );
// Drop WordPress's same-request typed cache: a later request reads the persisted string.
wp_cache_delete( TZSEM_Setup_Checklist::CONSENT_OPTION, 'options' );
wp_cache_delete( 'alloptions', 'options' );
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: progress records on shows the state', false !== strpos( $sp_html, 'Progress records are on.' ) );
$sp_rec = get_option( TZSEM_Setup_Checklist::PROGRESS_OPTION, array() );
tzsem_sp_ok( 'setup-page: a done self-reported step is stamped once records are on', isset( $sp_rec['hours'] ) && ! isset( $sp_rec['reminders'] ) );
$sp_first = $sp_rec['hours'] ?? 0;
update_option( TZSEM_Setup_Checklist::CONSENT_OPTION, false, false );
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: turning records off keeps the stored record', $sp_first === ( get_option( TZSEM_Setup_Checklist::PROGRESS_OPTION, array() )['hours'] ?? -1 ) );
// 3b. Setup measures (issue #367) show only with consent and a progress record present. The record survives
// turning records off (checked above), so the measures are hidden by consent alone, not by an empty record.
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: measures are hidden while progress records are off', false === strpos( $sp_html, 'Setup measures for this site' ) );
update_option( TZSEM_Setup_Checklist::CONSENT_OPTION, true, false );
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: measures show with consent and a record', false !== strpos( $sp_html, 'Setup measures for this site' ) && false !== strpos( $sp_html, 'Setup completion:' ) );
// Real consent form actions, including readback failure and same-connection competing renderer.
$sp_before_super = array( $_POST, $_GET, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? null );
$sp_die = static function() { return static function($message,$title='',$args=array()) { throw new RuntimeException('die:'.(int)($args['response']??403)); }; };
$sp_redirect = static function($url) { throw new RuntimeException('redirect:'.(string)$url); };
$sp_run = static function($method,$post,$query=array()) { $_SERVER['REQUEST_METHOD']=$method; $_POST=$post; $_GET=$query; $_REQUEST=array_merge($query,$post); try { TZSEM_Setup_Page::handle_consent(); return 'returned'; } catch(RuntimeException $e) { return $e->getMessage(); } };
$sp_nonce = wp_create_nonce('tzsem_setup_consent');
$sp_request = static function($action)use($sp_nonce){return array('_wpnonce'=>$sp_nonce,'progress'=>$action);};
add_filter('wp_die_handler',$sp_die,PHP_INT_MAX);add_filter('wp_redirect',$sp_redirect,PHP_INT_MIN);
try {
    foreach(array('GET',"POST\n",array('POST')) as $method) { tzsem_sp_ok('setup-page: non-POST clear denied', 'die:405'===$sp_run($method,$sp_request('clear'))); }
    tzsem_sp_ok('setup-page: query nonce cannot clear', 'die:403'===$sp_run('POST',array('progress'=>'clear'),array('_wpnonce'=>$sp_nonce)));
    tzsem_sp_ok('setup-page: malformed action rejected without mutation', false!==strpos($sp_run('POST',$sp_request("clear\n")),'bad_request') && $sp_first===(get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,array())['hours']??-1));
    tzsem_sp_ok('setup-page: consent-on clear explicitly states turn off and clear', false!==strpos($sp_render(),'Turn progress records off and clear the records'));
    global $wpdb;
    $sp_lock=TZSEM_Capacity_Lock::acquire($wpdb,get_current_blog_id(),0,'setup-progress');
    tzsem_sp_ok('setup-page: fixture obtains actual site progress mutex',false!==$sp_lock);
    if(false!==$sp_lock){try {
        $held_record=get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,array());
        tzsem_sp_ok('setup-page: competing renderer cannot stamp while consent writer holds mutex', false!==strpos($sp_render(),'Current progress records could not be verified') && $held_record===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,array()));
        tzsem_sp_ok('setup-page: competing clear does not claim success', false!==strpos($sp_run('POST',$sp_request('clear')),'progress_unverified') && $held_record===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,array()));
    }finally{TZSEM_Capacity_Lock::release($wpdb,$sp_lock);}}
    // Replace this precise prepared guarded UPDATE with a harmless zero-row query, not an option hook.
    $block = static function($query) { return false!==strpos($query,'SET option_value=') && false!==strpos($query,'IS_USED_LOCK(') && false!==strpos($query,"'".TZSEM_Setup_Checklist::CONSENT_OPTION."'") ? 'SELECT 0 WHERE 1=0' : $query; };add_filter('query',$block,PHP_INT_MAX);
    try { tzsem_sp_ok('setup-page: failed guarded disable retains record and reports failure',false!==strpos($sp_run('POST',$sp_request('clear')),'progress_unverified') && $sp_first===(get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,array())['hours']??-1)); }
    finally {remove_filter('query',$block,PHP_INT_MAX);}
    tzsem_sp_ok('setup-page: actual off action preserves previous record', false!==strpos($sp_run('POST',$sp_request('off')),'progress_off') && $sp_first===(get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,array())['hours']??-1));
    tzsem_sp_ok('setup-page: clear while off deletes stored history', false!==strpos($sp_run('POST',$sp_request('clear')),'progress_cleared') && false===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,false));
    tzsem_sp_ok('setup-page: restart after clear still shows completed checklist without stamps', false!==strpos($sp_render(),'Operating hours</strong>: Done') && false===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,false));
    // WordPress legacy boolean false can persist as an empty string, not an absent option.
    update_option(TZSEM_Setup_Checklist::CONSENT_OPTION,false,false);
    $legacy=$wpdb->get_row($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,TZSEM_Setup_Checklist::CONSENT_OPTION));
    tzsem_sp_ok('setup-page: legacy empty consent row is not mistaken for absent',is_object($legacy)&&''===$legacy->option_value&&false!==strpos($sp_run('POST',$sp_request('on')),'progress_on'));
    tzsem_sp_ok('setup-page: explicit opt-in can start new local progress', false!==strpos($sp_render(),'Setup measures for this site'));
    tzsem_sp_ok('setup-page: clear while on first disables recording and deletes persisted bytes', false!==strpos($sp_run('POST',$sp_request('clear')),'progress_cleared') && '0'===get_option(TZSEM_Setup_Checklist::CONSENT_OPTION) && false===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,false));
    $_GET['tzsem_setup_notice']='progress_cleared';
    $sp_html=$sp_render();
    tzsem_sp_ok('setup-page: real clear redirect and second render do not recreate history',false!==strpos($sp_html,'Progress recording is off and the saved records are cleared.') && false===strpos($sp_html,'Setup measures for this site') && false===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,false) && false!==strpos($sp_render(),'Operating hours</strong>: Done') && false===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,false));
    update_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,'synthetic-unreadable-history',false);
    tzsem_sp_ok('setup-page: malformed saved history never gets overwritten or measured and remains clearable',false!==strpos($sp_run('POST',$sp_request('on')),'progress_on') && false!==strpos($sp_render(),'Saved progress history could not be read.') && false!==strpos($sp_render(),'Turn progress records off and clear the records') && 'synthetic-unreadable-history'===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION));
    foreach(array(serialize(array('hours'=>1)).'junk','a:2:{s:5:"hours";i:1;s:5:"hours";i:2;}') as $noncanonical){
        $wpdb->update($wpdb->options,array('option_value'=>$noncanonical),array('option_name'=>TZSEM_Setup_Checklist::PROGRESS_OPTION),array('%s'),array('%s'));
        $sp_html=$sp_render();$raw=$wpdb->get_row($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,TZSEM_Setup_Checklist::PROGRESS_OPTION));
        tzsem_sp_ok('setup-page: noncanonical array bytes retained until explicit clear',false!==strpos($sp_html,'Saved progress history could not be read.')&&false===strpos($sp_html,'Setup measures for this site')&&is_object($raw)&&$noncanonical===$raw->option_value);
    }
    tzsem_sp_ok('setup-page: explicit clear removes unreadable legacy history',false!==strpos($sp_run('POST',$sp_request('clear')),'progress_cleared') && false===get_option(TZSEM_Setup_Checklist::PROGRESS_OPTION,false));
} finally {remove_filter('wp_redirect',$sp_redirect,PHP_INT_MIN);remove_filter('wp_die_handler',$sp_die,PHP_INT_MAX);list($_POST,$_GET,$_REQUEST,$sp_method)=$sp_before_super;if(null===$sp_method)unset($_SERVER['REQUEST_METHOD']);else $_SERVER['REQUEST_METHOD']=$sp_method;}
update_option( TZSEM_Setup_Checklist::CONSENT_OPTION, false, false );

// 3c. The AI-guided setup is reachable from this screen (#450 T3, deferred to #533). The wizard is a hidden admin page,
// so this link is the only way in from the menu. Opening it changes nothing by itself.
$sp_html = $sp_render();
$sp_wizard = esc_url( admin_url( 'admin.php?page=tzsem-setup&step=1' ) );
tzsem_sp_ok( 'setup-page: Get started links to the setup wizard', false !== strpos( $sp_html, 'href="' . $sp_wizard . '"' ) && false !== strpos( $sp_html, 'Add more business details (optional)' ), 'expected href ' . $sp_wizard );
tzsem_sp_ok( 'setup-page: the wizard link says nothing is saved until confirmed', false !== strpos( $sp_html, 'You confirm each one before anything is saved.' ) );

// 4. No admin notice is added by this screen's own source (static check of the plugin file).
tzsem_sp_ok( 'setup-page: class adds no admin notice', false === strpos( (string) file_get_contents( $tzsem_inc . 'class-tzsem-setup-page.php' ), 'admin_notices' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the plugin's own source.

// 4b. The Get started screen shows no admin notice, even when a Scheduling & Enquiries Manager reminder is due (issue #366).
// Positive control first: the speed reminder shows on another Scheduling & Enquiries Manager screen, so the empty result below means something.
delete_user_meta( 1, 'tz_sem_notice_dismissed_speed' );
$sp_get_before = isset( $_GET['page'] ) ? $_GET['page'] : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test harness.
$_GET['page']  = 'tzsem-booking-report';
ob_start();
TZSEM_Admin_Notices::render();
$sp_control = ob_get_clean();
tzsem_sp_ok( 'setup-page: control, a Scheduling & Enquiries Manager reminder shows on another screen', false !== strpos( $sp_control, 'Booking availability can be cached' ) );
$_GET['page'] = TZSEM_Setup_Page::PAGE;
ob_start();
TZSEM_Admin_Notices::render();
TZSEM_Public_Slot_Records::admin_notice();
$sp_notices = ob_get_clean();
tzsem_sp_ok( 'setup-page: Get started screen shows no admin notice', '' === $sp_notices );
if ( null === $sp_get_before ) { unset( $_GET['page'] ); } else { $_GET['page'] = $sp_get_before; }

// 5. A subscriber sees nothing.
$sp_sub = get_users( array( 'role' => 'subscriber', 'number' => 1, 'fields' => 'ID' ) );
if ( ! empty( $sp_sub ) ) {
	wp_set_current_user( (int) $sp_sub[0] );
	tzsem_sp_ok( 'setup-page: subscriber sees nothing', '' === $sp_render() );
	wp_set_current_user( 1 );
} else {
	tzsem_sp_ok( 'setup-page: subscriber check skipped (no subscriber on this site)', true );
}

// 6. Discovery links (#366): off by default, and no link is shown without opt-in.
// Earlier suites on this disposable site create services and forms for the same company. The check below is about a
// site with no service and no calendar, so clear them for this company first (services are archived, forms deleted).
global $wpdb;
$sp_company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
// The suites after this file (wp-runtime-tests.php: A18 and B13 submit bookings through form 1) need the calendar row
// and the active services the provisioned site started with. Snapshot them here and put them back at the end of this file.
$sp_forms_t         = $wpdb->prefix . TZSEM_Tables::FORMS;
$sp_svc_t           = $wpdb->prefix . 'tzsem_local_services';
$sp_forms_before    = array();
$sp_services_active = array();
if ( $sp_company > 0 ) {
	$sp_forms_before    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE company_id = %d', $sp_forms_t, $sp_company ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable test site, snapshot for restore.
	$sp_services_active = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE company_id = %d AND archived = 0', $sp_svc_t, $sp_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable test site, snapshot for restore.
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET archived = 1 WHERE company_id = %d', $sp_svc_t, $sp_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable test site.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id = %d', $sp_forms_t, $sp_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable test site.
}
delete_option( TZSEM_Setup_Checklist::DISCOVERY_OPTION );
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: discovery links are off by default', false !== strpos( $sp_html, 'Links to optional services are off.' ) && false === strpos( $sp_html, 'admin.php?page=tzsem-ai-services' ) );
update_option( TZSEM_Setup_Checklist::DISCOVERY_OPTION, true, false );
wp_cache_delete( TZSEM_Setup_Checklist::DISCOVERY_OPTION, 'options' );
wp_cache_delete( 'alloptions', 'options' );
$sp_html = $sp_render();
tzsem_sp_ok( 'setup-page: persisted discovery opt-in remains visibly on after a cache miss', false !== strpos( $sp_html, 'Links to optional services are on for this site.' ) );
// The rule itself, for a site with no service and no calendar: opt-in alone shows nothing.
tzsem_sp_ok( 'setup-page: opt-in alone does not show links (rule)', false === TZSEM_Setup_Checklist::discovery_visible( true, array( 'services' => false, 'calendar' => false ) ) );
tzsem_sp_ok( 'setup-page: discovery is not visible without a service or calendar', false === TZSEM_Setup_Checklist::discovery_visible( true, array( 'services' => false, 'calendar' => false ) ) );
// The page must follow the rule for whatever this site holds. Earlier checks in the same run may have created
// services or forms, so the expected result is read from the live facts instead of assuming an empty site.
$sp_facts = TZSEM_Setup_Checklist::facts();
tzsem_sp_ok( 'setup-page: opt-in shows receipt links only when a service or calendar exists', ( ! empty( $sp_facts['services'] ) || ! empty( $sp_facts['calendar'] ) ) === ( false !== strpos( $sp_html, 'admin.php?page=tzsem-agent-receipts' ) ), 'services=' . wp_json_encode( $sp_facts['services'] ) . ' calendar=' . wp_json_encode( $sp_facts['calendar'] ) );
update_option( TZSEM_Setup_Checklist::DISCOVERY_OPTION, false, false );

// Put back the calendar rows and the active services this file cleared, so the later suites see the same site.
if ( $sp_company > 0 ) {
	foreach ( $sp_forms_before as $sp_form_row ) {
		$wpdb->replace( $sp_forms_t, $sp_form_row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- restores the row this file cleared.
	}
	if ( ! empty( $sp_services_active ) ) {
		$sp_ids = implode( ',', array_map( 'absint', $sp_services_active ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET archived = 0 WHERE company_id = %d AND id IN (' . $sp_ids . ')', $sp_svc_t, $sp_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- ids are absint values from this file's own snapshot.
	}
}

// Restore the fixture site's option snapshots, including absence, and original WP-CLI user.
foreach ( $sp_options_before as $sp_option => $sp_value ) {
    if ( $sp_value === $sp_missing ) { delete_option( $sp_option ); }
    else { update_option( $sp_option, $sp_value, false ); }
}
wp_set_current_user( $sp_user_before );

echo 'Summary (setup-page-runtime): ' . (int) $GLOBALS['tzsem_sp']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_sp']['FAIL'] . " failed\n";
exit( (int) $GLOBALS['tzsem_sp']['FAIL'] > 0 ? 1 : 0 );
