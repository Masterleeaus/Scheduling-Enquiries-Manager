<?php
/** Disposable installed WordPress: exercise exact mounted admin renderers, no external requests. */
if ( ! defined( 'ABSPATH' ) || ! class_exists( 'TZSEM_Paid_AI_Workspace' ) ) { exit( 1 ); }
$fail = 0;
require_once WP_PLUGIN_DIR . "/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ui-graphics.php";
function ch_check( $ok, $label ) {
    global $fail;
    if ( ! $ok ) { ++$fail; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
}
function ch_page( $callable ) {
    ob_start();
    call_user_func( $callable );
    return ob_get_clean();
}
wp_set_current_user( 1 );
global $wpdb;
$co = (int) TZSEM_Scoped_Store::company_id();
ch_check( $co > 0, 'fixture company available' );
$tag = substr( md5( uniqid( '', true ) ), 0, 8 );
$count = 0;
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$count ) { ++$count; return new WP_Error( 'fixture_blocked', 'No requests permitted' ); }, 0, 3 );
$old_get = $_GET;
// The real CI site already contains enquiries from earlier suites. Prove a prior qualifying
// quote remains in the unfiltered list, then isolate the ordinary enquiry using the actual
// status-filtered page. Temporarily move pre-existing closed rows only in this disposable DB;
// restore their exact IDs/status in finally so this test does not contaminate later suites.
$prior = TZSEM_Lead_Intake::receive( array( 'company_id' => $co, 'name' => 'Prior quote ' . $tag, 'email' => 'prior-' . $tag . '@example.test', 'enquiry' => 'Can I get a quote for a deep clean of my 2 bedroom home?' ) );
$ordinary = TZSEM_Lead_Intake::receive( array( 'company_id' => $co, 'name' => 'Test ' . $tag, 'email' => $tag . '@example.test', 'enquiry' => 'What is your opening time' ) );
$_GET = array();
$mixed = ch_page( array( 'TZSEM_Enquiry_Review', 'page' ) );
ch_check( $prior > 0 && false !== strpos( $mixed, 'Prior quote ' . $tag ) && false !== strpos( $mixed, 'Test ' . $tag ) && 1 === substr_count( $mixed, 'class="tzsem-contextual-hosted-link"' ), 'mixed prior quote and ordinary enquiry legitimately show one contextual link' );
$enquiry_table = $wpdb->prefix . TZSEM_Tables::ENQUIRIES;
$prior_closed = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE company_id=%d AND status=%s', $enquiry_table, $co, 'closed' ) );
ch_check( is_array( $prior_closed ) && empty( $wpdb->last_error ), 'read existing closed fixture IDs' );
$moved = array();
try {
    foreach ( (array) $prior_closed as $id ) {
        $ok = 1 === $wpdb->update( $enquiry_table, array( 'status' => 'reviewed' ), array( 'id' => (int) $id, 'company_id' => $co, 'status' => 'closed' ) );
        ch_check( $ok, 'temporarily isolate prior closed enquiry' );
        if ( $ok ) { $moved[] = (int) $id; }
    }
    ch_check( 1 === $wpdb->update( $enquiry_table, array( 'status' => 'closed' ), array( 'id' => $ordinary, 'company_id' => $co, 'status' => 'new' ) ), 'ordinary enquiry put in isolated closed status' );
    $_GET = array( 'status' => 'closed' );
    $empty = ch_page( array( 'TZSEM_Enquiry_Review', 'page' ) );
    ch_check( false !== strpos( $empty, 'Test ' . $tag ) && false === strpos( $empty, 'Prior quote ' . $tag ) && false === strpos( $empty, 'tzsem-contextual-hosted-link' ), 'ordinary-only filtered enquiry has no upgrade placement' );
} finally {
    foreach ( $moved as $id ) {
        ch_check( 1 === $wpdb->update( $enquiry_table, array( 'status' => 'closed' ), array( 'id' => $id, 'company_id' => $co, 'status' => 'reviewed' ) ), 'restored exact prior closed enquiry' );
    }
    $_GET = array();
}
$q1 = TZSEM_Lead_Intake::receive( array( 'company_id' => $co, 'name' => 'Quote ' . $tag, 'email' => 'q-' . $tag . '@example.test', 'enquiry' => 'Can I get a quote for a deep clean of my 3 bedroom home?' ) );
$q2 = TZSEM_Lead_Intake::receive( array( 'company_id' => $co, 'name' => 'Quote two ' . $tag, 'email' => 'q2-' . $tag . '@example.test', 'enquiry' => 'Can I get a quote for a deep clean of my 4 bedroom home?' ) );
$quote = ch_page( array( 'TZSEM_Enquiry_Review', 'page' ) );
ch_check( $ordinary > 0 && $q1 > 0 && $q2 > 0, 'real local enquiries saved' );
ch_check( false !== strpos( $quote, 'Quote ' . $tag ) && false !== strpos( $quote, 'Quote two ' . $tag ) && 1 === substr_count( $quote, 'class="tzsem-contextual-hosted-link"' ) && false !== strpos( $quote, 'tzsem-ai-services#tzsem-hosted-levels' ), 'quote list has one owner contextual navigation irrespective of count' );
$forms = $wpdb->prefix . 'tz_forms';
$bk = $wpdb->prefix . 'tz_bookings';
$wpdb->insert( $forms, array( 'company_id' => $co, 'form_name' => 'Context fixture ' . $tag ) );
$form = (int) $wpdb->insert_id;
$date = gmdate( 'Y-m-d', time() - 86400 * 2 );
$posted = serialize( array( 'apps' => array( array( 'date' => $date, 'slot' => '09:00/10:00', 'service' => 'Fixture clean', 'cancelled' => '' ) ), 'name' => 'Booking ' . $tag, 'email' => 'b-' . $tag . '@example.test' ) );
$wpdb->insert( $bk, array( 'formid' => $form, 'time' => $date . ' 10:00:00', 'ipaddr' => '127.0.0.1', 'notifyto' => 'b-' . $tag . '@example.test', 'posted_data' => $posted, 'data' => 'RT', 'whoadded' => '1', 'company_id' => $co ) );
$bid = (int) $wpdb->insert_id;
$_GET = array( 'tab' => 'completed', 'range' => 'past30', 's' => (string) $bid );
$completed = ch_page( array( 'TZSEM_Admin_Menu', 'page_bookings' ) );
ch_check( $bid > 0 && false !== strpos( $completed, '<tr><td>#' . $bid . '</td>' ) && 1 === substr_count( $completed, 'class="tzsem-contextual-hosted-link"' ), 'completed bookings has one contextual follow-up link' );
$_GET = array( 'tab' => 'upcoming' );
$upcoming = ch_page( array( 'TZSEM_Admin_Menu', 'page_bookings' ) );
ch_check( false === strpos( $upcoming, 'tzsem-contextual-hosted-link' ), 'ordinary upcoming bookings have no upsell' );
$staff = new WP_User( wp_create_user( 'contextstaff' . $tag, 'fixture-only', 'staff-' . $tag . '@example.test' ) );
$staff->set_role( 'subscriber' ); $staff->add_cap( 'tz_sem_access' );
wp_set_current_user( $staff->ID );
$_GET = array();
$staff_quote = ch_page( array( 'TZSEM_Enquiry_Review', 'page' ) );
ch_check( false !== strpos( $staff_quote, 'Quote ' . $tag ) && false === strpos( $staff_quote, 'tzsem-contextual-hosted-link' ), 'staff enquiry page has no owner contextual CTA' );
$_GET = array( 'tab' => 'completed', 'range' => 'past30', 's' => (string) $bid );
$staff_book = ch_page( array( 'TZSEM_Admin_Menu', 'page_bookings' ) );
ch_check( false !== strpos( $staff_book, '<tr><td>#' . $bid . '</td>' ) && false === strpos( $staff_book, 'tzsem-contextual-hosted-link' ), 'staff completed bookings has no owner contextual CTA' );
ch_check( 0 === $count, 'page rendering made zero wp_http attempts' );
$_GET = $old_get;
wp_set_current_user( 1 );
exit( $fail ? 1 : 0 );
