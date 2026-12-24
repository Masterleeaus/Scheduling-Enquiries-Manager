<?php
/** Seed the existing public Answer Box browser on the isolated, disposable full Free clone only. */
$local_cli = defined( 'ABSPATH' ) && defined( 'WP_CLI' ) && WP_CLI && defined( 'DB_NAME' ) && defined( 'DB_HOST' );
$full_fixture = false;
$full_socket = '/tmp/tzsem-sentinel-mariadb/mysqld.sock';
// Dedicated installed-ZIP clone: only the measured namespace, exact disposable DB and test-only observer.
if ( $local_cli && '1' === getenv( 'TZSEM_FULL_FREE_ACCEPTANCE' ) &&
     preg_match( '/^[a-f0-9]{40}$/D', (string) getenv( 'TZSEM_FULL_SOURCE_SHA' ) ) &&
     preg_match( '/^[a-f0-9]{64}$/D', (string) getenv( 'CANDIDATE_ZIP_SHA' ) ) &&
     defined( 'TZSEM_FULL_EGRESS_OBSERVER_ACTIVE' ) && true === TZSEM_FULL_EGRESS_OBSERVER_ACTIVE &&
     defined( 'DB_USER' ) && preg_match( '/^tzsem_full_(fresh|upgraded)_([a-f0-9]{12})$/D', DB_NAME, $full_db ) &&
     $full_db[1] === getenv( 'CANDIDATE_STAGE' ) && $full_db[2] === getenv( 'TZSEM_FULL_ANSWER_FIXTURE' ) &&
     'tzfull_' . $full_db[2] === DB_USER && 'localhost:' . $full_socket === DB_HOST &&
     file_exists( $full_socket ) && 'socket' === filetype( $full_socket ) && realpath( $full_socket ) === $full_socket &&
     preg_match( '~^/tmp/tzsem-full\.[A-Za-z0-9]{6}/wp/$~D', ABSPATH ) &&
     realpath( ABSPATH ) === rtrim( ABSPATH, '/' ) && ! is_link( rtrim( ABSPATH, '/' ) ) && ! is_link( dirname( rtrim( ABSPATH, '/' ) ) ) &&
     is_file( ABSPATH . 'wp-config.php' ) && ! is_link( ABSPATH . 'wp-config.php' ) &&
     is_file( ABSPATH . 'wp-content/mu-plugins/zzz-tzsem-full-egress-observer.php' ) && ! is_link( ABSPATH . 'wp-content/mu-plugins/zzz-tzsem-full-egress-observer.php' ) &&
     'tzsem-fixture.test' === gethostname() &&
     preg_match( '/^uts:\[[0-9]+\]$/D', (string) getenv( 'TZSEM_OUTER_UTS' ) ) &&
     preg_match( '/^net:\[[0-9]+\]$/D', (string) getenv( 'TZSEM_OUTER_NET' ) ) &&
     is_link( '/proc/self/ns/uts' ) && is_link( '/proc/self/ns/net' ) ) {
    $uts = readlink( '/proc/self/ns/uts' ); $net = readlink( '/proc/self/ns/net' );
    $full_url = 'http://127.0.0.1:' . ( 'fresh' === $full_db[1] ? '8094' : '8095' );
    $full_fixture = is_string( $uts ) && is_string( $net ) && preg_match( '/^uts:\[[0-9]+\]$/D', $uts ) &&
        preg_match( '/^net:\[[0-9]+\]$/D', $net ) && $uts !== getenv( 'TZSEM_OUTER_UTS' ) && $net !== getenv( 'TZSEM_OUTER_NET' ) &&
        rtrim( home_url(), '/' ) === $full_url && rtrim( site_url(), '/' ) === $full_url;
}
if ( ! $full_fixture ) {
	echo "FAIL harness -- private full Free clone WP-CLI required\n";
	exit( 1 );
}

// Clone-only setup; the enclosing full runner deletes this entire isolated DB and WP root and proves the original DB unchanged.
function tzsem_answer_fixture_require( $ok ) {
    if ( ! $ok ) { echo "FAIL Answer Box fixture prerequisite\n"; exit( 1 ); }
}
tzsem_answer_fixture_require( class_exists( 'TZSEM_AI_Widget' ) && class_exists( 'TZSEM_Client_Portal' ) &&
    class_exists( 'TZSEM_Scoped_Store' ) && class_exists( 'TZSEM_Booking_View' ) && class_exists( 'TZSEM_FAQ_Answers_Admin' ) &&
    class_exists( 'TZSEM_AI_Services' ) && class_exists( 'TZSEM_Local_Business' ) && class_exists( 'TZSEM_Native_FAQ' ) &&
    class_exists( 'TZSEM_AI_Answer_Box' ) && TZSEM_FAQ_Answers_Admin::can_manage() );
$company = (int) TZSEM_Scoped_Store::company_id();
tzsem_answer_fixture_require( $company > 0 && (int) TZSEM_Local_Business::id() === $company );
$resolved = TZSEM_AI_Services::resolve( get_option( TZSEM_AI_Services::OPTION, null ), $company );
tzsem_answer_fixture_require( empty( $resolved['assistant'] ) && empty( $resolved['agent_team'] ) &&
    ! TZSEM_Native_FAQ::consent() && ! TZSEM_AI_Answer_Box::fallback_enabled() );

// Reuse the real published pages already exercised by the full screen check. Never synthesize URLs or filter handoffs.
$raw_pages = getenv( 'TZSEM_FULL_ANSWER_PAGES' );
$allowed = array( 'tz_sem_booking_page', 'tzsem_enquiry_form', 'tz_sem_client_portal', 'tzsem_callback_form', 'tzsem_ai_answer_box' );
$pages = array();
tzsem_answer_fixture_require( is_string( $raw_pages ) && strlen( $raw_pages ) <= 400 );
foreach ( explode( ',', $raw_pages ) as $entry ) {
    tzsem_answer_fixture_require( 1 === preg_match( '/^([a-z_]+)=([1-9][0-9]{0,9})$/D', $entry, $m ) &&
        in_array( $m[1], $allowed, true ) && ! isset( $pages[$m[1]] ) );
    $id = (int) $m[2];
    $post = get_post( $id );
    tzsem_answer_fixture_require( is_object( $post ) && 'page' === $post->post_type && 'publish' === $post->post_status &&
        '' === (string) $post->post_password && '[' . $m[1] . ']' === $post->post_content && shortcode_exists( $m[1] ) );
    $pages[$m[1]] = $id;
}
tzsem_answer_fixture_require( count( $pages ) === count( $allowed ) && count( array_unique( $pages ) ) === count( $allowed ) );
global $wp_rewrite;
tzsem_answer_fixture_require( is_object( $wp_rewrite ) );
$wp_rewrite->set_permalink_structure( '' );
tzsem_answer_fixture_require( '' === get_option( 'permalink_structure' ) );
$booking = $pages['tz_sem_booking_page'];
$enquiry = $pages['tzsem_enquiry_form'];
update_option( TZSEM_Client_Portal::OPT_BOOKING_PAGE, $booking, false );
$enquiry_key = TZSEM_Scoped_Store::option_name( TZSEM_Client_Portal::OPT_ENQUIRY_PAGE, $company );
update_option( $enquiry_key, $enquiry, false );
tzsem_answer_fixture_require( (int) get_option( TZSEM_Client_Portal::OPT_BOOKING_PAGE ) === $booking &&
    (int) get_option( $enquiry_key ) === $enquiry && TZSEM_Client_Portal::booking_form_id() > 0 &&
    TZSEM_Booking_View::calendar_names_available() );

// Save an actual approved answer using the authoritative local owner API; do not call the Answer Box before the browser.
$store = TZSEM_FAQ_Answers_Admin::store();
$question = 'What are the fixture opening hours?';
$answer = 'Synthetic opening hours: Monday to Friday, 9am to 5pm.';
foreach ( $store->entries( true ) as $entry ) {
    tzsem_answer_fixture_require( $question !== ( $entry['question'] ?? '' ) );
}
$result = TZSEM_FAQ_Answers_Admin::apply( $store, 'save', array(
    'question' => $question, 'answer' => $answer, 'keywords' => array( 'fixture', 'opening hours' ), 'status' => 'approved',
), $store->version() );
$entry_id = $result['id'] ?? '';
$entries = $store->entries( false );
tzsem_answer_fixture_require( ! empty( $result['ok'] ) && is_string( $entry_id ) && isset( $entries[$entry_id] ) &&
    $question === $entries[$entry_id]['question'] && $answer === $entries[$entry_id]['answer'] );
TZSEM_AI_Answer_Box::invalidate();

foreach ( array( 'ANSWER' => $pages['tzsem_ai_answer_box'], 'BOOKING' => $booking, 'ENQUIRY' => $enquiry ) as $label => $page_id ) {
    $url = get_permalink( $page_id );
    tzsem_answer_fixture_require( is_string( $url ) && $full_url . '/?page_id=' . $page_id === $url );
    echo 'TZSEM_' . $label . '_PAGE=' . $url . "\n";
}
echo "PASS actual approved FAQ and tracked local handoff pages seeded in private Free clone\n";
