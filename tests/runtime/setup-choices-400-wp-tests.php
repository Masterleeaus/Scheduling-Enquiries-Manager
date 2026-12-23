<?php
/**
 * Real-WordPress checks for issue #400 T3 to T6, functional and negative.
 *   T3 the greeting is written by the real public enquiry handler at the first customer contact, only when none is
 *      saved and a business name exists; refused submissions write nothing
 *   T4 the setup wizard stores opening hours only when entered, per company, capped; blank hours stay missing
 *   T5 the finish step stores only ticked tags that the setup offered, in the one per-site list
 *   T6 smart reply facts come only from this company's published knowledge builder entries; drafts and sends are
 *      blocked while either fact is missing, and the profile and hours settings are not read
 *
 * Runs inside a disposable WordPress site, via WP-CLI (CI "Extra WordPress test files" step and run-wp-runtime.sh):
 *   wp eval-file tests/runtime/setup-choices-400-wp-tests.php --user=1
 * Output: one line per check, "PASS|FAIL name -- detail", and a summary. No live service is called and no mail is sent.
 * Every option it changes is put back at the end, and the enquiries it stores are deleted.
 *
 * The public handler and the wizard end with a redirect and exit, or with wp_die(). This file stops both by throwing
 * from the wp_redirect filter and from the wp_die handler, so the real handler runs to its end and the file goes on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['s400w'] = array( 'PASS' => 0, 'FAIL' => 0 );
function s400w_ok( $name, $ok, $detail = '' ) {
	$status = $ok ? 'PASS' : 'FAIL';
	$GLOBALS['s400w'][ $status ]++;
	echo esc_html( $status . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) ) . "\n";
	return (bool) $ok;
}

/** Thrown in place of the redirect or wp_die() that ends a request handler. */
final class S400W_Stop extends Exception {
	public $kind;
	public $status;
	public function __construct( $kind, $status ) {
		parent::__construct( $kind );
		$this->kind   = $kind;
		$this->status = (int) $status;
	}
}

/** Calls a private static method of the setup wizard. */
function s400w_call( $method, array $args ) {
	$ref = new ReflectionMethod( 'TZSEM_Onboarding', $method );
	$ref->setAccessible( true );
	return $ref->invokeArgs( null, $args );
}

$s400w_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array( 'class-tzsem-ai-setup-check.php', 'class-tzsem-ai-knowledge-builder.php', 'ai-assist/class-tzsem-ai-smart-reply-screen.php' ) as $s400w_file ) {
	require_once $s400w_inc . $s400w_file;
}
foreach ( array( 'TZSEM_Onboarding', 'TZSEM_Lead_Intake', 'TZSEM_Scoped_Store', 'TZSEM_Ai_Setup_Check', 'TZSEM_Ai_Knowledge_Builder', 'TZSEM_AI_Smart_Reply_Screen', 'TZSEM_Tables' ) as $s400w_class ) {
	if ( ! class_exists( $s400w_class ) ) {
		s400w_ok( 'setup-400: class is loaded', false, $s400w_class );
		echo "Summary (setup-choices-400-wp): 0 passed, 1 failed\n";
		exit( 1 );
	}
}

wp_set_current_user( 1 );
global $wpdb;
$s400w_company = (int) TZSEM_Scoped_Store::company_id();
$s400w_other   = $s400w_company + 1000;
$s400w_tag     = substr( md5( uniqid( '', true ) ), 0, 8 );
s400w_ok( 'setup-400: a company is selected on the test site', $s400w_company > 0, 'company=' . $s400w_company );

// Keep every value this file changes, and put it back at the end.
$s400w_scoped = array( 'tz_sem_ai_greeting', 'tz_sem_business_profile', 'tz_sem_ai_services', 'tz_sem_ai_service_area', 'tz_sem_ai_opening_hours', 'tz_sem_pack_vars' );
$s400w_backup = array();
foreach ( $s400w_scoped as $s400w_key ) {
	$s400w_backup[ $s400w_key ] = get_option( TZSEM_Scoped_Store::option_name( $s400w_key, $s400w_company ), null );
}
$s400w_tags_orig = get_option( TZSEM_Ai_Setup_Check::TAGS_OPTION, null );
$s400w_kb_orig   = get_option( TZSEM_Ai_Knowledge_Builder::OPTION, null );

/* ============ Owner-approved public enquiry consent (#533) ============ */
$s400w_policy_before = get_option( 'wp_page_for_privacy_policy', 0 );
$s400w_policy_page = 0;
try {
	update_option( 'wp_page_for_privacy_policy', 0 );
	$s400w_default = 'I agree that this business may use the details I provide to receive, manage and respond to my enquiry, including contacting me about it. This does not sign me up for marketing.';
	wp_set_current_user( 0 );
	$s400w_form = do_shortcode( '[tzsem_enquiry_form]' );
	s400w_ok( 'consent: exact approved copy and required unchecked checkbox are rendered', false !== strpos( $s400w_form, esc_html( $s400w_default ) ) && false !== strpos( $s400w_form, 'required type="checkbox" name="privacy_consent" value="1"' ) && false === strpos( $s400w_form, 'PLACEHOLDER' ) );
	s400w_ok( 'consent: unconfigured policy does not invent a URL', false === strpos( $s400w_form, 'tzsem-enquiry-privacy-policy' ) );
	wp_set_current_user( 1 );
	$s400w_policy_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'S400 test privacy policy', 'post_content' => 'Disposable policy fixture' ) );
	update_option( 'wp_page_for_privacy_policy', $s400w_policy_page );
	wp_set_current_user( 0 );
	$s400w_form = do_shortcode( '[tzsem_enquiry_form]' );
	$s400w_policy_url = get_privacy_policy_url();
	s400w_ok( 'consent: configured site policy link is adjacent to checkbox, escaped and uses business URL', '' !== $s400w_policy_url && false !== strpos( $s400w_form, 'class="tzsem-enquiry-privacy-policy"><a href="' . esc_url( $s400w_policy_url ) . '"' ) && strpos( $s400w_form, 'tzsem-enquiry-privacy-policy' ) > strpos( $s400w_form, 'name="privacy_consent"' ) );
	$s400w_override = static function () { return '<script>unsafe</script> My own enquiry wording & contact permission'; };
	add_filter( 'tzsem_enquiry_consent_text', $s400w_override );
	$s400w_form = do_shortcode( '[tzsem_enquiry_form]' );
	s400w_ok( 'consent: site override remains supported and escaped as text', false !== strpos( $s400w_form, esc_html( $s400w_override() ) ) && false === strpos( $s400w_form, '<script>unsafe</script>' ) && false === strpos( $s400w_form, esc_html( $s400w_default ) ) );
	remove_filter( 'tzsem_enquiry_consent_text', $s400w_override );
	$s400w_empty = static function () { return ''; };
	add_filter( 'tzsem_enquiry_consent_text', $s400w_empty );
	s400w_ok( 'consent: empty site override falls back to approved wording', $s400w_default === TZSEM_Lead_Intake::consent_text() );
	remove_filter( 'tzsem_enquiry_consent_text', $s400w_empty );
} finally {
	wp_set_current_user( 1 );
	update_option( 'wp_page_for_privacy_policy', $s400w_policy_before );
	if ( $s400w_policy_page > 0 ) { wp_delete_post( $s400w_policy_page, true ); }
}

/* ============ T3: greeting at the first customer contact, through the real public handler ============ */

add_filter( 'wp_redirect', static function ( $location, $status = 302 ) { throw new S400W_Stop( 'redirect', $status ); }, PHP_INT_MAX, 2 );
add_filter( 'wp_die_handler', static function () {
	return static function ( $message, $title = '', $args = array() ) {
		$code = is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 500;
		throw new S400W_Stop( 'die', $code );
	};
}, PHP_INT_MAX );

/** Posts one public enquiry through TZSEM_Lead_Intake::submit_public() as a signed-out visitor. Returns 'redirect' or 'die:<code>'. */
function s400w_submit( $email, array $overrides = array() ) {
	$method = $_SERVER['REQUEST_METHOD'] ?? null;
	$addr   = $_SERVER['REMOTE_ADDR'] ?? null;
	wp_set_current_user( 0 );
	$post = array_merge( array(
		'action'               => 'tzsem_public_enquiry',
		'_tzsem_enquiry_nonce' => wp_create_nonce( 'tzsem_public_enquiry' ),
		'name'                 => 'Setup Visitor',
		'email'                => $email,
		'enquiry'              => 'Do you clean gutters?',
		'privacy_consent'      => '1',
		'website'              => '',
	), $overrides );
	foreach ( $post as $k => $v ) { if ( null === $v ) { unset( $post[ $k ] ); } }
	$_POST                     = $post;
	$_REQUEST                  = $post;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	// A new address each time, so the one-per-minute limit of the form never decides a check here.
	static $n = 0;
	static $base = null;
	// The clean-install AI check uses 198.51.100.42 for its local enquiry. Keep this suite's
	// per-request addresses out of that range so its independent rate-limit fixture cannot
	// block a contact test if the random sequence reaches the same address.
	if ( null === $base ) { $base = wp_rand( 50, 200 ); }
	$n++;
	$_SERVER['REMOTE_ADDR']    = '198.51.100.' . ( $base + $n );
	$out = 'none';
	try {
		TZSEM_Lead_Intake::submit_public();
	} catch ( S400W_Stop $stop ) {
		$out = 'redirect' === $stop->kind ? 'redirect' : 'die:' . $stop->status;
	}
	$_POST    = array();
	$_REQUEST = array();
	if ( null === $method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $method; }
	if ( null === $addr ) { unset( $_SERVER['REMOTE_ADDR'] ); } else { $_SERVER['REMOTE_ADDR'] = $addr; }
	wp_set_current_user( 1 );
	return $out;
}

function s400w_greeting( $company ) {
	$g = TZSEM_Scoped_Store::get( 'tz_sem_ai_greeting', '', $company );
	return is_string( $g ) ? $g : '';
}

function s400w_enquiries( $email ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE email = %s', $wpdb->prefix . TZSEM_Tables::ENQUIRIES, $email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read
}

$s400w_name = 'S400 Gutters ' . $s400w_tag;
TZSEM_Scoped_Store::update( 'tz_sem_business_profile', array( 'name' => $s400w_name ), $s400w_company );
TZSEM_Scoped_Store::delete( 'tz_sem_ai_greeting', $s400w_company );
TZSEM_Scoped_Store::delete( 'tz_sem_ai_greeting', $s400w_other );

// Negative first: refused submissions write no greeting.
$s400w_mail = 's400-noconsent-' . $s400w_tag . '@example.test';
$r = s400w_submit( $s400w_mail, array( 'privacy_consent' => null ) );
s400w_ok( 'T3 a submission without consent is refused', 'die:400' === $r, $r );
s400w_ok( 'T3 a refused submission writes no greeting', '' === s400w_greeting( $s400w_company ) && 0 === s400w_enquiries( $s400w_mail ) );
$s400w_mail = 's400-forged-' . $s400w_tag . '@example.test';
$r = s400w_submit( $s400w_mail, array( '_tzsem_enquiry_nonce' => 'forged' ) );
s400w_ok( 'T3 a submission with a forged nonce is refused', 'die:403' === $r, $r );
$s400w_mail = 's400-honeypot-' . $s400w_tag . '@example.test';
$r = s400w_submit( $s400w_mail, array( 'website' => 'http://spam.example' ) );
s400w_ok( 'T3 a honeypot submission is refused', 'die:400' === $r, $r );
s400w_ok( 'T3 forged and honeypot submissions write no greeting', '' === s400w_greeting( $s400w_company ) && 0 === s400w_enquiries( $s400w_mail ) );

// Functional: the first accepted enquiry writes the greeting from the business name.
$s400w_mail = 's400-first-' . $s400w_tag . '@example.test';
$r = s400w_submit( $s400w_mail );
s400w_ok( 'T3 the first customer enquiry is accepted', 'redirect' === $r && 1 === s400w_enquiries( $s400w_mail ), $r );
s400w_ok( 'T3 the first contact writes the greeting from the business name', TZSEM_Ai_Setup_Check::greeting_text( $s400w_name ) === s400w_greeting( $s400w_company ), s400w_greeting( $s400w_company ) );
s400w_ok( 'T3 the greeting is written for this company only', '' === s400w_greeting( $s400w_other ) );

// A greeting the administrator wrote is never replaced.
$s400w_own = 'Welcome to ' . $s400w_tag . ', how can we help?';
TZSEM_Scoped_Store::update( 'tz_sem_ai_greeting', $s400w_own, $s400w_company );
$s400w_mail = 's400-second-' . $s400w_tag . '@example.test';
$r = s400w_submit( $s400w_mail );
s400w_ok( 'T3 a later enquiry keeps the greeting the administrator wrote', 'redirect' === $r && $s400w_own === s400w_greeting( $s400w_company ), s400w_greeting( $s400w_company ) );

// No business name: nothing is invented.
TZSEM_Scoped_Store::delete( 'tz_sem_ai_greeting', $s400w_company );
TZSEM_Scoped_Store::update( 'tz_sem_business_profile', array( 'name' => '' ), $s400w_company );
$s400w_mail = 's400-noname-' . $s400w_tag . '@example.test';
$r = s400w_submit( $s400w_mail );
s400w_ok( 'T3 with no business name the enquiry is stored and no greeting is invented', 'redirect' === $r && 1 === s400w_enquiries( $s400w_mail ) && '' === s400w_greeting( $s400w_company ), $r );

$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email LIKE %s', $wpdb->prefix . TZSEM_Tables::ENQUIRIES, 's400-%-' . $s400w_tag . '@example.test' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup

/* ============ T4: optional opening hours in the setup wizard ============ */

$s400w_services = array( array( 'name' => 'Gutter cleaning' ), array( 'name' => 'Pipe relining' ) );
$s400w_draft    = array( 'vertical' => '', 'trades' => array(), 'candidates' => array(), 'services' => $s400w_services, 'details' => array( 'business_name' => $s400w_name, 'opening_hours' => '' ) );
TZSEM_Scoped_Store::delete( 'tz_sem_ai_opening_hours', $s400w_company );
TZSEM_Scoped_Store::delete( 'tz_sem_ai_opening_hours', $s400w_other );

$err = TZSEM_Onboarding::apply_details( array( 'business_name' => $s400w_name, 'opening_hours' => '' ), $s400w_services );
s400w_ok( 'T4 the setup details save with blank hours', '' === $err, (string) $err );
s400w_ok( 'T4 blank hours store nothing', null === get_option( TZSEM_Scoped_Store::option_name( 'tz_sem_ai_opening_hours', $s400w_company ), null ) );
$s400w_state = s400w_call( 'ai_setup_state', array( $s400w_draft ) );
s400w_ok( 'T4 hours read as not configured until set', false === $s400w_state['hours_configured'] );
s400w_ok( 'T4 the AI gate lists hours as missing', in_array( 'hours', TZSEM_Ai_Setup_Check::ai_gate( $s400w_state )['missing'], true ) );

$err = TZSEM_Onboarding::apply_details( array( 'business_name' => $s400w_name, 'opening_hours' => 'Mon-Fri 7am-3pm' ), $s400w_services );
s400w_ok( 'T4 entered hours are stored for this company', '' === $err && 'Mon-Fri 7am-3pm' === TZSEM_Scoped_Store::get( 'tz_sem_ai_opening_hours', '', $s400w_company ) );
s400w_ok( 'T4 another company has no hours', '' === TZSEM_Scoped_Store::get( 'tz_sem_ai_opening_hours', '', $s400w_other ) );
$s400w_state = s400w_call( 'ai_setup_state', array( $s400w_draft ) );
s400w_ok( 'T4 saved hours count as configured on a later visit', true === $s400w_state['hours_configured'] && ! in_array( 'hours', TZSEM_Ai_Setup_Check::ai_gate( $s400w_state )['missing'], true ) );

TZSEM_Onboarding::apply_details( array( 'business_name' => $s400w_name, 'opening_hours' => '   ' ), $s400w_services );
s400w_ok( 'T4 a later blank answer keeps the saved hours', 'Mon-Fri 7am-3pm' === TZSEM_Scoped_Store::get( 'tz_sem_ai_opening_hours', '', $s400w_company ) );
TZSEM_Onboarding::apply_details( array( 'business_name' => $s400w_name, 'opening_hours' => str_repeat( 'Mon 9-5 ', 80 ) ), $s400w_services );
$s400w_hours = (string) TZSEM_Scoped_Store::get( 'tz_sem_ai_opening_hours', '', $s400w_company );
s400w_ok( 'T4 long hours text is capped', TZSEM_Onboarding::MAX_HOURS === mb_strlen( $s400w_hours ), 'length=' . mb_strlen( $s400w_hours ) );

/* ============ T5: ticked enquiry tags in the one per-site list ============ */

delete_option( TZSEM_Ai_Setup_Check::TAGS_OPTION );
$s400w_offered = s400w_call( 'offered_tags', array( $s400w_draft ) );
s400w_ok( 'T5 the setup offers one tag per service', array( 'gutter-cleaning', 'pipe-relining' ) === $s400w_offered, implode( ',', (array) $s400w_offered ) );
s400w_ok( 'T5 nothing ticked stores nothing', array() === TZSEM_Onboarding::save_ticked_tags( $s400w_draft, array() ) && null === get_option( TZSEM_Ai_Setup_Check::TAGS_OPTION, null ) );
s400w_ok( 'T5 a tag that was not offered is not stored', array() === TZSEM_Onboarding::save_ticked_tags( $s400w_draft, array( 'free-quotes', '<script>x</script>' ) ) && array() === TZSEM_Ai_Setup_Check::saved_tags() );
$s400w_added = TZSEM_Onboarding::save_ticked_tags( $s400w_draft, array( 'pipe-relining', 'not-offered' ) );
s400w_ok( 'T5 only the ticked offered tag is stored', array( 'pipe-relining' ) === $s400w_added && array( 'pipe-relining' ) === TZSEM_Ai_Setup_Check::saved_tags() );
s400w_ok( 'T5 the list is a site option, not a company option', null === get_option( TZSEM_Scoped_Store::option_name( TZSEM_Ai_Setup_Check::TAGS_OPTION, $s400w_company ), null ) && is_array( get_option( TZSEM_Ai_Setup_Check::TAGS_OPTION ) ) );
s400w_ok( 'T5 a saved tag is not offered again', array( 'gutter-cleaning' ) === s400w_call( 'offered_tags', array( $s400w_draft ) ) );
s400w_ok( 'T5 ticking a saved tag again stores nothing new', array() === TZSEM_Onboarding::save_ticked_tags( $s400w_draft, array( 'pipe-relining' ) ) && array( 'pipe-relining' ) === TZSEM_Ai_Setup_Check::saved_tags() );
TZSEM_Onboarding::save_ticked_tags( $s400w_draft, array( 'gutter-cleaning' ) );
s400w_ok( 'T5 a second tick adds to the same list', array( 'pipe-relining', 'gutter-cleaning' ) === TZSEM_Ai_Setup_Check::saved_tags() );

/* ============ T6: smart reply facts from published knowledge builder entries only ============ */

delete_option( TZSEM_Ai_Knowledge_Builder::OPTION );
TZSEM_Scoped_Store::update( 'tz_sem_business_profile', array( 'name' => $s400w_name ), $s400w_company );
TZSEM_Scoped_Store::update( 'tz_sem_ai_opening_hours', 'Mon-Fri 7am-3pm', $s400w_company );
$s400w_enq   = array( 'name' => 'Sam Visitor', 'enquiry' => 'Do you clean gutters?' );
$s400w_facts = TZSEM_AI_Smart_Reply_Screen::facts_for( $s400w_company );
s400w_ok( 'T6 the profile name and the hours setting are not used as facts', array( 'business' => '', 'hours' => '' ) === $s400w_facts, wp_json_encode( $s400w_facts ) );
$s400w_build = TZSEM_AI_Smart_Reply::build( $s400w_enq, $s400w_facts, 'acknowledge' );
s400w_ok( 'T6 a draft is blocked with no approved entries', 'blocked' === $s400w_build['status'] && 'missing_approved_facts' === $s400w_build['reason'] );

$s400w_approved = array(
	array( 'id' => 'business_name', 'text' => 'Sparkle ' . $s400w_tag, 'approved' => true ),
	array( 'id' => 'opening_hours', 'text' => 'Mon-Sat 8am-6pm', 'approved' => true ),
);
$s400w_biz = TZSEM_Ai_Knowledge_Builder::save_draft( $s400w_company, null, 'What is the name of your business?', 'Sparkle ' . $s400w_tag, array( 'business_name' ), time(), 1 );
s400w_ok( 'T6 a business name entry is saved as a draft', ! empty( $s400w_biz['ok'] ) && 'draft' === ( $s400w_biz['status'] ?? '' ) );
s400w_ok( 'T6 a draft entry is not a fact', '' === TZSEM_AI_Smart_Reply_Screen::facts_for( $s400w_company )['business'] );
$s400w_pub = TZSEM_Ai_Knowledge_Builder::publish( $s400w_company, (string) ( $s400w_biz['id'] ?? '' ), $s400w_approved, time(), 1 );
s400w_ok( 'T6 the business name entry is published against an approved fact', ! empty( $s400w_pub['ok'] ) );
$s400w_facts = TZSEM_AI_Smart_Reply_Screen::facts_for( $s400w_company );
s400w_ok( 'T6 the published entry supplies the business name', 'Sparkle ' . $s400w_tag === $s400w_facts['business'] && '' === $s400w_facts['hours'] );
s400w_ok( 'T6 a draft is still blocked while hours have no approved entry', 'blocked' === TZSEM_AI_Smart_Reply::build( $s400w_enq, $s400w_facts, 'acknowledge' )['status'] );

$s400w_unapproved = TZSEM_Ai_Knowledge_Builder::save_draft( $s400w_company, null, 'What are your opening hours?', 'Mon-Sat 8am-6pm', array( 'opening_hours' ), time(), 1 );
$s400w_refused    = TZSEM_Ai_Knowledge_Builder::publish( $s400w_company, (string) ( $s400w_unapproved['id'] ?? '' ), array( array( 'id' => 'opening_hours', 'text' => 'Mon-Sat 8am-6pm', 'approved' => false ) ), time(), 1 );
s400w_ok( 'T6 an hours entry without an approved source cannot be published', empty( $s400w_refused['ok'] ) && '' === TZSEM_AI_Smart_Reply_Screen::facts_for( $s400w_company )['hours'] );
$s400w_pub = TZSEM_Ai_Knowledge_Builder::publish( $s400w_company, (string) ( $s400w_unapproved['id'] ?? '' ), $s400w_approved, time(), 1 );
$s400w_facts = TZSEM_AI_Smart_Reply_Screen::facts_for( $s400w_company );
s400w_ok( 'T6 the published hours entry supplies the hours', ! empty( $s400w_pub['ok'] ) && 'Mon-Sat 8am-6pm' === $s400w_facts['hours'] );
$s400w_build = TZSEM_AI_Smart_Reply::build( $s400w_enq, $s400w_facts, 'acknowledge' );
s400w_ok( 'T6 with both approved entries the draft is built from them', 'draft' === $s400w_build['status'] && false !== strpos( $s400w_build['body'], 'Sparkle ' . $s400w_tag ) && false !== strpos( $s400w_build['body'], 'Mon-Sat 8am-6pm' ) );
s400w_ok( 'T6 the draft does not use the profile name or the hours setting', false === strpos( $s400w_build['body'], $s400w_name ) && false === strpos( $s400w_build['body'], '7am-3pm' ) );
s400w_ok( 'T6 another company has no facts from these entries', array( 'business' => '', 'hours' => '' ) === TZSEM_AI_Smart_Reply_Screen::facts_for( $s400w_other ) );

// Editing a published entry unpublishes it, so the fact is gone until it is approved again.
TZSEM_Ai_Knowledge_Builder::save_draft( $s400w_company, (string) $s400w_unapproved['id'], 'What are your opening hours?', 'Mon-Sun 6am-9pm', array( 'opening_hours' ), time() + 1, 1 );
$s400w_facts = TZSEM_AI_Smart_Reply_Screen::facts_for( $s400w_company );
s400w_ok( 'T6 an edited entry stops supplying its fact until published again', '' === $s400w_facts['hours'] && 'blocked' === TZSEM_AI_Smart_Reply::build( $s400w_enq, $s400w_facts, 'acknowledge' )['status'] );
$s400w_queued = array();
$s400w_res    = TZSEM_AI_Smart_Reply_Screen::send_for( array( 'tz_sem_access' => true ), true, $s400w_company, 1, 'Hello Sam, thanks.', $s400w_facts,
	static function () { return array( 'id' => 1, 'company_id' => 1, 'name' => 'Sam', 'email' => 'sam@example.test', 'enquiry' => 'x' ); },
	static function ( $email ) use ( &$s400w_queued ) { $s400w_queued[] = $email; return 'ref'; } );
s400w_ok( 'T6 a send is blocked while a fact is missing, nothing queued', 'blocked' === $s400w_res['status'] && array() === $s400w_queued );

// The page tells the owner what to approve when it is blocked.
TZSEM_Scoped_Store::update( 'tz_sem_business_profile', array( 'name' => $s400w_name ), $s400w_company );
$s400w_eid = TZSEM_Lead_Intake::receive( array( 'company_id' => $s400w_company, 'name' => 'Page Visitor', 'email' => 's400-page-' . $s400w_tag . '@example.test', 'enquiry' => 'Page check ' . $s400w_tag ) );
$_GET['enquiry'] = (string) $s400w_eid;
ob_start();
TZSEM_AI_Smart_Reply_Screen::render_page();
$s400w_html = (string) ob_get_clean();
unset( $_GET['enquiry'] );
s400w_ok( 'T6 the blocked page asks for approved knowledge entries and shows no send form', false !== strpos( $s400w_html, 'Approve a knowledge entry for your business name' ) && false === strpos( $s400w_html, 'name="confirm_send"' ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email = %s', $wpdb->prefix . TZSEM_Tables::ENQUIRIES, 's400-page-' . $s400w_tag . '@example.test' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup

/* ============ Put everything back ============ */
foreach ( $s400w_backup as $s400w_key => $s400w_value ) {
	$s400w_opt = TZSEM_Scoped_Store::option_name( $s400w_key, $s400w_company );
	if ( null === $s400w_value ) { delete_option( $s400w_opt ); } else { update_option( $s400w_opt, $s400w_value ); }
}
TZSEM_Scoped_Store::delete( 'tz_sem_ai_greeting', $s400w_other );
TZSEM_Scoped_Store::delete( 'tz_sem_ai_opening_hours', $s400w_other );
if ( null === $s400w_tags_orig ) { delete_option( TZSEM_Ai_Setup_Check::TAGS_OPTION ); } else { update_option( TZSEM_Ai_Setup_Check::TAGS_OPTION, $s400w_tags_orig, false ); }
if ( null === $s400w_kb_orig ) { delete_option( TZSEM_Ai_Knowledge_Builder::OPTION ); } else { update_option( TZSEM_Ai_Knowledge_Builder::OPTION, $s400w_kb_orig, false ); }

echo 'Summary (setup-choices-400-wp): ' . (int) $GLOBALS['s400w']['PASS'] . ' passed, ' . (int) $GLOBALS['s400w']['FAIL'] . " failed\n";
exit( (int) $GLOBALS['s400w']['FAIL'] > 0 ? 1 : 0 );
