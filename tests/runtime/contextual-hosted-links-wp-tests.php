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
$ordinary = TZSEM_Lead_Intake::receive( array( 'company_id' => $co, 'name' => 'Test ' . $tag, 'email' => $tag . '@example.test', 'enquiry' => 'What is your opening time' ) );
$_GET = array();
$empty = ch_page( array( 'TZSEM_Enquiry_Review', 'page' ) );
ch_check( false === strpos( $empty, 'tzsem-contextual-hosted-link' ), 'ordinary enquiry has no upgrade placement' );
$q1 = TZSEM_Lead_Intake::receive( array( 'company_id' => $co, 'name' => 'Quote ' . $tag, 'email' => 'q-' . $tag . '@example.test', 'enquiry' => 'Can I get a quote for a deep clean of my 3 bedroom home?' ) );
$q2 = TZSEM_Lead_Intake::receive( array( 'company_id' => $co, 'name' => 'Quote two ' . $tag, 'email' => 'q2-' . $tag . '@example.test', 'enquiry' => 'Can I get a quote for a deep clean of my 4 bedroom home?' ) );
$quote = ch_page( array( 'TZSEM_Enquiry_Review', 'page' ) );
ch_check( $ordinary > 0 && $q1 > 0 && $q2 > 0, 'real local enquiries saved' );
ch_check( 1 === substr_count( $quote, 'class="tzsem-contextual-hosted-link"' ) && false !== strpos( $quote, 'tzsem-ai-services#tzsem-hosted-levels' ), 'quote list has one owner contextual navigation irrespective of count' );
$forms = $wpdb->prefix . 'tz_forms';
$bk = $wpdb->prefix . 'tz_bookings';
$wpdb->insert( $forms, array( 'company_id' => $co, 'form_name' => 'Context fixture ' . $tag ) );
$form = (int) $wpdb->insert_id;
$date = gmdate( 'Y-m-d', time() - 86400 * 2 );
$posted = serialize( array( 'apps' => array( array( 'date' => $date, 'slot' => '09:00/10:00', 'service' => 'Fixture clean', 'cancelled' => '' ) ), 'name' => 'Booking ' . $tag, 'email' => 'b-' . $tag . '@example.test' ) );
$wpdb->insert( $bk, array( 'formid' => $form, 'time' => $date . ' 10:00:00', 'ipaddr' => '127.0.0.1', 'notifyto' => 'b-' . $tag . '@example.test', 'posted_data' => $posted, 'data' => 'RT', 'whoadded' => '1', 'company_id' => $co ) );
$bid = (int) $wpdb->insert_id;
$_GET = array( 'tab' => 'completed', 'range' => 'past30' );
$completed = ch_page( array( 'TZSEM_Admin_Menu', 'page_bookings' ) );
ch_check( $bid > 0 && 1 === substr_count( $completed, 'class="tzsem-contextual-hosted-link"' ), 'completed bookings has one contextual follow-up link' );
$_GET = array( 'tab' => 'upcoming' );
$upcoming = ch_page( array( 'TZSEM_Admin_Menu', 'page_bookings' ) );
ch_check( false === strpos( $upcoming, 'tzsem-contextual-hosted-link' ), 'ordinary upcoming bookings have no upsell' );
$staff = new WP_User( wp_create_user( 'contextstaff' . $tag, 'fixture-only', 'staff-' . $tag . '@example.test' ) );
$staff->set_role( 'subscriber' ); $staff->add_cap( 'tz_sem_access' );
wp_set_current_user( $staff->ID );
$_GET = array();
$staff_quote = ch_page( array( 'TZSEM_Enquiry_Review', 'page' ) );
ch_check( false === strpos( $staff_quote, 'tzsem-contextual-hosted-link' ), 'staff enquiry page has no owner contextual CTA' );
$_GET = array( 'tab' => 'completed', 'range' => 'past30' );
$staff_book = ch_page( array( 'TZSEM_Admin_Menu', 'page_bookings' ) );
ch_check( false === strpos( $staff_book, 'tzsem-contextual-hosted-link' ), 'staff completed bookings has no owner contextual CTA' );
ch_check( 0 === $count, 'page rendering made zero wp_http attempts' );
$_GET = $old_get;
wp_set_current_user( 1 );
exit( $fail ? 1 : 0 );
