<?php
/**
 * Real-WordPress checks for the AI-guided setup review step (issue #450; builds on #40, #171 and #400).
 * The review step lists suggestions with tick boxes for FAQs. Only ticked FAQs are saved, unapproved.
 * Tags are listed but never ticked and never saved. The greeting is not offered (written at first contact, #400).
 * AI is never turned on from the wizard.
 *
 * Runs inside a disposable WordPress site, via WP-CLI, from the CI "Extra WordPress test files" step:
 *   wp eval-file tests/runtime/ai-guided-setup-runtime-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail". No live service is called.
 *
 * Limit: the wizard's POST handler ends each branch with exit, so this file cannot call handle_post() and keep
 * running. It drives the review markup and the write path (apply_ai_setup) directly, through reflection. The write
 * path is the one the handler calls with the sanitized ai_pick values.
 * Real-WordPress checks for the AI-guided setup steps (issues #40, #171, #450): the optional opening-hours step keeps
 * saved hours and never invents them, the review step lists what is missing and offers only the tags that the
 * services produce, rendering writes nothing, and the finish action refuses a request without a valid nonce or
 * without the setup capability.
 *
 * Runs inside a disposable WordPress site, via WP-CLI, from tests/runtime/run-wp-runtime.sh:
 *   wp eval-file tests/runtime/ai-guided-setup-runtime-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail". No live service is called. No hosted AI is used.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_ais'] = array( 'PASS' => 0, 'FAIL' => 0 );

function tzsem_ais_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['tzsem_ais'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

/** Calls a private static method of the onboarding wizard. */
function tzsem_ais_call( $method, array $args ) {
	$ref = new ReflectionMethod( 'TZSEM_Onboarding', $method );
	$ref->setAccessible( true );
	return $ref->invokeArgs( null, $args );
}

/** Renders the review step to a string. */
function tzsem_ais_render( array $draft ) {
	ob_start();
	tzsem_ais_call( 'render_ai_setup_review', array( $draft ) );
	return (string) ob_get_clean();
}

// The FAQ retrieval class is loaded by its own suite and by the knowledge add-on, not at boot. Load it the same way
// faq-retrieval-wp-tests.php does, so this check does not depend on which suite ran before it.
if ( ! class_exists( 'TZSEM_FAQ_Retrieval' ) ) {
	$tzsem_ais_inc = ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager' : dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager' ) . '/includes/';
	require_once $tzsem_ais_inc . 'class-tzsem-scoped-store.php';
	require_once $tzsem_ais_inc . 'class-tzsem-ai-connector.php';
	require_once $tzsem_ais_inc . 'class-tzsem-faq-retrieval.php';
}

if ( ! class_exists( 'TZSEM_Onboarding' ) || ! class_exists( 'TZSEM_Ai_Setup_Check' ) || ! class_exists( 'TZSEM_Faq_Retrieval' ) || ! class_exists( 'TZSEM_Scoped_Store' ) ) {
	tzsem_ais_ok( 'ai-setup: wizard classes are loaded', false, 'TZSEM_Onboarding, TZSEM_Ai_Setup_Check, TZSEM_Faq_Retrieval or TZSEM_Scoped_Store is missing' );
	exit( 1 );
}

wp_set_current_user( 1 );
$ais_company = (int) TZSEM_Scoped_Store::company_id();
tzsem_ais_ok( 'ai-setup: a company is selected on the test site', $ais_company > 0 );
if ( $ais_company < 1 ) {
	echo 'Summary (ai-guided-setup-runtime): 0 passed, 1 failed' . "\n";
	exit( 1 );
}

// Keep the site's own FAQs and tags aside, start from none, and put them back at the end.
$ais_orig_entries = TZSEM_Faq_Retrieval::all_entries( $ais_company );
$ais_orig_tags    = get_option( TZSEM_Ai_Setup_Check::TAGS_OPTION, null );
TZSEM_Faq_Retrieval::save_entries( $ais_company, array() );
delete_option( TZSEM_Ai_Setup_Check::TAGS_OPTION );

// A small wizard draft. The names are unusual so they cannot collide with other suites on this site.
$ais_draft = array(
	'vertical'   => '',
	'trades'     => array(),
	'candidates' => array(),
	'services'   => array( array( 'name' => 'Gutter cleaning' ), array( 'name' => 'Pipe relining' ) ),
	'details'    => array( 'business_name' => 'RT Gutter and Pipe Co', 'opening_hours' => 'Mon-Fri 8am-5pm' ),
);

// The suggestions the review step should offer for this draft, read from the same state the wizard uses.
$ais_state    = tzsem_ais_call( 'ai_setup_state', array( $ais_draft ) );
$ais_offered  = TZSEM_Ai_Setup_Check::suggestions( $ais_state );
$ais_faq_ids  = array();
$ais_tag_id   = '';
$ais_greet    = 0;
foreach ( $ais_offered as $ais_s ) {
	if ( 'faq' === $ais_s['type'] ) { $ais_faq_ids[] = $ais_s['id']; }
	if ( 'tags' === $ais_s['type'] ) { $ais_tag_id = $ais_s['id']; }
	if ( 'greeting' === $ais_s['type'] ) { $ais_greet++; }
}

// 1. Suggestions are listed on the review step.
tzsem_ais_ok( 'ai-setup: two FAQ suggestions are offered for two services', 2 === count( $ais_faq_ids ) );
tzsem_ais_ok( 'ai-setup: a tag suggestion is offered for the services', '' !== $ais_tag_id );
tzsem_ais_ok( 'ai-setup: no greeting is offered on the review step', 0 === $ais_greet );

$ais_html = tzsem_ais_render( $ais_draft );
tzsem_ais_ok( 'ai-setup: review lists the suggestions', false !== strpos( $ais_html, 'Suggestions for you to review:' ) );
tzsem_ais_ok( 'ai-setup: each FAQ suggestion has its question text', false !== strpos( $ais_html, 'FAQ: Do you offer Gutter cleaning?' ) && false !== strpos( $ais_html, 'FAQ: Do you offer Pipe relining?' ) );
tzsem_ais_ok( 'ai-setup: the review posts the ai_setup action and the nonce', false !== strpos( $ais_html, 'name="tz_sem_setup_action" value="ai_setup"' ) && false !== strpos( $ais_html, 'name="tz_sem_setup_nonce"' ) );
// The action is escaped by esc_url() and then by wp_kses(), and the entity for "&" differs between WordPress versions
// ("&#038;", "&#38;" or "&amp;"). Decode the attribute and compare the URL itself, so every spelling of "&" is accepted
// and nothing else is. The page and the step are what the check is about.
$ais_action = preg_match( '/<form[^>]*\saction="([^"]*)"/', $ais_html, $ais_m ) ? html_entity_decode( $ais_m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
tzsem_ais_ok( 'ai-setup: the review form posts back to the setup review step', 1 === preg_match( '/admin\.php\?page=tzsem-setup&step=9$/', $ais_action ), 'action=' . $ais_action );

// 2. The tick boxes: one per FAQ, none for the tag, none for the greeting.
tzsem_ais_ok( 'ai-setup: exactly two tick boxes, one per FAQ', 2 === substr_count( $ais_html, 'name="ai_pick[]"' ) );
$ais_all_faq_ticked = true;
foreach ( $ais_faq_ids as $ais_id ) {
	if ( false === strpos( $ais_html, 'value="' . $ais_id . '"' ) ) { $ais_all_faq_ticked = false; }
}
tzsem_ais_ok( 'ai-setup: each FAQ has a tick box with its id', $ais_all_faq_ticked );
tzsem_ais_ok( 'ai-setup: the tag is listed as not saved by this step', false !== strpos( $ais_html, 'not saved by this step' ) );
tzsem_ais_ok( 'ai-setup: the tag has no tick box', false === strpos( $ais_html, 'value="' . $ais_tag_id . '"' ) );
tzsem_ais_ok( 'ai-setup: no greeting line on the review step', false === strpos( $ais_html, 'Greeting:' ) );
tzsem_ais_ok( 'ai-setup: the review states that FAQs are saved unapproved', false !== strpos( $ais_html, 'saved as not approved' ) );

// 3. Nothing is saved before the administrator posts a tick.
tzsem_ais_ok( 'ai-setup: no FAQ is saved before any tick', array() === TZSEM_Faq_Retrieval::all_entries( $ais_company ) );
tzsem_ais_ok( 'ai-setup: no tag is saved before any tick', array() === TZSEM_Ai_Setup_Check::saved_tags() );

// 4. Ticking one FAQ saves only that FAQ, unapproved. The unticked FAQ is not saved.
$ais_written = (int) tzsem_ais_call( 'apply_ai_setup', array( $ais_draft, array( $ais_faq_ids[1] ) ) );
tzsem_ais_ok( 'ai-setup: one ticked FAQ is written', 1 === $ais_written, 'written=' . $ais_written );
$ais_entries = TZSEM_Faq_Retrieval::all_entries( $ais_company );
tzsem_ais_ok( 'ai-setup: only the ticked FAQ is in the store', 1 === count( $ais_entries ) && 'Do you offer Pipe relining?' === ( $ais_entries[0]['question'] ?? '' ) );
tzsem_ais_ok( 'ai-setup: the saved FAQ is unapproved', 1 === count( $ais_entries ) && false === ( $ais_entries[0]['approved'] ?? true ) );
tzsem_ais_ok( 'ai-setup: the unticked FAQ is not saved', false === strpos( wp_json_encode( $ais_entries ), 'Gutter cleaning' ) );
tzsem_ais_ok( 'ai-setup: an unapproved FAQ is never answered from', array() === TZSEM_Faq_Retrieval::approved_entries( $ais_company ) );
tzsem_ais_ok( 'ai-setup: no tag is saved after a FAQ tick', array() === TZSEM_Ai_Setup_Check::saved_tags() );

// 5. Items that were not ticked, or were typed in by hand, are refused. Nothing new is saved.
$ais_tag_post = (int) tzsem_ais_call( 'apply_ai_setup', array( $ais_draft, array( $ais_tag_id ) ) );
tzsem_ais_ok( 'ai-setup: a tag id posted by hand is not saved', 0 === $ais_tag_post && array() === TZSEM_Ai_Setup_Check::saved_tags() );
$ais_unknown = (int) tzsem_ais_call( 'apply_ai_setup', array( $ais_draft, array( 'not-a-real-id' ) ) );
tzsem_ais_ok( 'ai-setup: an id the review does not offer is not saved', 0 === $ais_unknown && 1 === count( TZSEM_Faq_Retrieval::all_entries( $ais_company ) ) );
$ais_greet_before = TZSEM_Scoped_Store::get( 'tz_sem_ai_greeting', '' );
$ais_greet_post   = (int) tzsem_ais_call( 'apply_ai_setup', array( $ais_draft, array( 'greeting' ) ) );
tzsem_ais_ok( 'ai-setup: a greeting id posted by hand is not written', 0 === $ais_greet_post && $ais_greet_before === TZSEM_Scoped_Store::get( 'tz_sem_ai_greeting', '' ) );
$ais_none = (int) tzsem_ais_call( 'apply_ai_setup', array( $ais_draft, array() ) );
tzsem_ais_ok( 'ai-setup: nothing ticked saves nothing', 0 === $ais_none && 1 === count( TZSEM_Faq_Retrieval::all_entries( $ais_company ) ) );

// 6. After saving, the saved FAQ is no longer offered, so it cannot be saved twice.
$ais_state2   = tzsem_ais_call( 'ai_setup_state', array( $ais_draft ) );
$ais_faq_now  = array();
foreach ( TZSEM_Ai_Setup_Check::suggestions( $ais_state2 ) as $ais_s ) {
	if ( 'faq' === $ais_s['type'] ) { $ais_faq_now[] = $ais_s['id']; }
}
tzsem_ais_ok( 'ai-setup: the saved FAQ is not offered again', array( $ais_faq_ids[0] ) === $ais_faq_now );
$ais_html2 = tzsem_ais_render( $ais_draft );
tzsem_ais_ok( 'ai-setup: the review shows one tick box after one save', 1 === substr_count( $ais_html2, 'name="ai_pick[]"' ) );
$ais_again = (int) tzsem_ais_call( 'apply_ai_setup', array( $ais_draft, array( $ais_faq_ids[1] ) ) );
tzsem_ais_ok( 'ai-setup: ticking the same FAQ again saves nothing new', 0 === $ais_again && 1 === count( TZSEM_Faq_Retrieval::all_entries( $ais_company ) ) );

// 7. Issue #558: Smart setup is the setup path; the detailed steps are optional details and say so.
$ais_obj = null;
foreach ( (array) ( $GLOBALS['tzsem_addons_objs_list'] ?? array() ) as $ais_candidate ) {
	if ( $ais_candidate instanceof TZSEM_Onboarding ) { $ais_obj = $ais_candidate; break; }
}
$ais_page = function ( $step ) use ( &$ais_obj ) {
	$before = $_GET['step'] ?? null;
	if ( null === $step ) { unset( $_GET['step'] ); } else { $_GET['step'] = $step; }
	ob_start();
	$ais_obj->render();
	$html = (string) ob_get_clean();
	if ( null === $before ) { unset( $_GET['step'] ); } else { $_GET['step'] = $before; }
	return $html;
};
if ( null === $ais_obj ) {
	tzsem_ais_ok( 'setup-screens: the setup add-on object is loaded', false, 'no TZSEM_Onboarding object in the add-on list' );
} else {
	$ais_detail = $ais_page( '1' );
	tzsem_ais_ok( 'setup-screens: the detailed steps are titled as optional', false !== strpos( $ais_detail, 'More business details (optional)' ) && false === strpos( $ais_detail, 'Preset Setup</h1>' ) );
	tzsem_ais_ok( 'setup-screens: an administrator can go back to Smart setup', false !== strpos( $ais_detail, 'Back to Smart setup' ) && false !== strpos( $ais_detail, esc_url( admin_url( 'admin.php?page=tzsem-setup&step=quick' ) ) ) );
	// The Settings tab and a link with no step open Smart setup for an administrator, not the detailed steps.
	ob_start();
	TZSEM_Admin_Menu::render_settings_tabs( 'presets' );
	$ais_tabs = (string) ob_get_clean();
	tzsem_ais_ok( 'setup-screens: the Setup tab opens Smart setup for an administrator', false !== strpos( $ais_tabs, 'href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=quick' ) ) . '"' ) && false === strpos( $ais_tabs, 'href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup' ) ) . '"' ) );
	$ais_bare = $ais_page( null );
	tzsem_ais_ok( 'setup-screens: a link with no step opens Smart setup for an administrator', false !== strpos( $ais_bare, 'tzsem-quick-setup' ) && false === strpos( $ais_bare, 'More business details (optional)</h1>' ) );
	$ais_done = $ais_page( 'done' );
	tzsem_ais_ok( 'setup-screens: finishing leads to the launch checklist, not back to step 1', false !== strpos( $ais_done, esc_url( admin_url( 'admin.php?page=tzsem-get-started' ) ) ) && false === strpos( $ais_done, 'Open the setup wizard' ) );

	// A staff member with plugin access but without manage_options sees why Smart setup is not theirs, not a blank page.
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$ais_staff = wp_insert_user( array( 'user_login' => 'tzsem_ais_staff_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password( 24 ), 'role' => 'editor' ) );
	if ( is_wp_error( $ais_staff ) ) {
		tzsem_ais_ok( 'setup-screens: staff user created', false, $ais_staff->get_error_message() );
	} else {
		$ais_staff_user = new WP_User( (int) $ais_staff );
		$ais_staff_user->add_cap( 'tz_sem_access' );
		wp_set_current_user( (int) $ais_staff );
		$ais_quick = $ais_page( 'quick' );
		tzsem_ais_ok( 'setup-screens: staff on Smart setup see who runs it and where to go', false !== strpos( $ais_quick, 'An administrator runs Smart setup.' ) && false !== strpos( $ais_quick, esc_url( admin_url( 'admin.php?page=tzsem-setup&step=1' ) ) ) );
		ob_start();
		TZSEM_Admin_Menu::render_settings_tabs( 'presets' );
		$ais_staff_tabs = (string) ob_get_clean();
		tzsem_ais_ok( 'setup-screens: the Setup tab opens the business details for staff', false !== strpos( $ais_staff_tabs, 'href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=1' ) ) . '"' ) );
		$ais_staff_bare = $ais_page( null );
		tzsem_ais_ok( 'setup-screens: a link with no step opens the business details for staff', false !== strpos( $ais_staff_bare, 'More business details (optional)</h1>' ) && false === strpos( $ais_staff_bare, 'An administrator runs Smart setup.' ) );
		$ais_staff_done = $ais_page( 'done' );
		tzsem_ais_ok( 'setup-screens: staff finishing the details go to the dashboard', false !== strpos( $ais_staff_done, esc_url( admin_url( 'admin.php?page=tzsem' ) ) ) && false === strpos( $ais_staff_done, 'page=tzsem-get-started' ) );
		wp_set_current_user( 1 );
		wp_delete_user( (int) $ais_staff );
	}
}

// Clean up: put back the site's own FAQs, tags and greeting state.
TZSEM_Faq_Retrieval::save_entries( $ais_company, $ais_orig_entries );
if ( null === $ais_orig_tags ) {
	delete_option( TZSEM_Ai_Setup_Check::TAGS_OPTION );
} else {
	update_option( TZSEM_Ai_Setup_Check::TAGS_OPTION, $ais_orig_tags, false );
}

echo 'Summary (ai-guided-setup-runtime): ' . (int) $GLOBALS['tzsem_ais']['PASS'] . ' passed, ' . (int) $GLOBALS['tzsem_ais']['FAIL'] . " failed\n";
exit( (int) $GLOBALS['tzsem_ais']['FAIL'] > 0 ? 1 : 0 );
