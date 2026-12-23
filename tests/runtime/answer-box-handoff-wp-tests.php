<?php
/** Real installed-site checks: managed Answer Box links never expose unpublished or edited-away pages. */
if ( ! defined( 'ABSPATH' ) || ! class_exists( 'TZSEM_AI_Widget' ) || ! class_exists( 'TZSEM_Client_Portal' ) ) { exit( 1 ); }
$fail = 0;
function ab_handoff_check( $ok, $label ) { global $fail; if ( ! $ok ) { $fail++; } echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL; }
$company = (int) TZSEM_Scoped_Store::company_id();
$key = TZSEM_Scoped_Store::option_name( TZSEM_Client_Portal::OPT_ENQUIRY_PAGE, $company );
$old_booking = get_option( TZSEM_Client_Portal::OPT_BOOKING_PAGE, null );
$old_enquiry = get_option( $key, null );
$pages = array();
function ab_handoff_page( $content, $status = 'publish', $password = '' ) {
    global $pages;
    $id = wp_insert_post( array( 'post_title' => 'Handoff fixture ' . wp_generate_uuid4(), 'post_type' => 'page', 'post_status' => $status, 'post_password' => $password, 'post_content' => $content ) );
    if ( $id > 0 ) { $pages[] = $id; }
    return $id;
}
function ab_handoff_html() { return TZSEM_AI_Widget::render(); }
try {
    $booking = ab_handoff_page( '[' . TZSEM_Client_Portal::SHORT_BOOKING . ']' );
    $enquiry = ab_handoff_page( '[tzsem_enquiry_form]' );
    update_option( TZSEM_Client_Portal::OPT_BOOKING_PAGE, $booking, false );
    update_option( $key, $enquiry, false );
    $html = ab_handoff_html();
    ab_handoff_check( $booking > 0 && false !== strpos( $html, esc_url( get_permalink( $booking ) ) ) && false !== strpos( $html, 'Book an appointment' ), 'tracked published booking page is a local default' );
    ab_handoff_check( $enquiry > 0 && false !== strpos( $html, esc_url( get_permalink( $enquiry ) ) ) && false !== strpos( $html, 'Talk to a person' ), 'tracked published enquiry page is a local default' );
    wp_update_post( array( 'ID' => $booking, 'post_status' => 'draft' ) );
    wp_update_post( array( 'ID' => $enquiry, 'post_password' => 'fixture-only' ) );
    $html = ab_handoff_html();
    ab_handoff_check( false === strpos( $html, 'Book an appointment' ) && false === strpos( $html, 'Talk to a person' ), 'draft booking and password-protected enquiry never linked' );
    wp_update_post( array( 'ID' => $booking, 'post_status' => 'publish', 'post_content' => '[[' . TZSEM_Client_Portal::SHORT_BOOKING . ']]' ) );
    wp_update_post( array( 'ID' => $enquiry, 'post_password' => '', 'post_content' => 'Edited away' ) );
    $html = ab_handoff_html();
    ab_handoff_check( false === strpos( $html, 'Book an appointment' ) && false === strpos( $html, 'Talk to a person' ), 'escaped or removed form shortcodes never linked' );
    $override = static function () { return home_url( '/explicit-site-handoff/' ); };
    add_filter( 'tzsem_ai_booking_url', $override );
    $html = ab_handoff_html();
    ab_handoff_check( false !== strpos( $html, esc_url( home_url( '/explicit-site-handoff/' ) ) ), 'explicit site override remains authoritative' );
    remove_filter( 'tzsem_ai_booking_url', $override );
    $empty = static function () { return ''; };
    wp_update_post( array( 'ID' => $booking, 'post_content' => '[' . TZSEM_Client_Portal::SHORT_BOOKING . ']' ) );
    add_filter( 'tzsem_ai_booking_url', $empty );
    ab_handoff_check( false === strpos( ab_handoff_html(), 'Book an appointment' ), 'explicit empty override can disable a valid default' );
    remove_filter( 'tzsem_ai_booking_url', $empty );
    // A published managed page alone is not a working booking destination. Temporarily hide
    // the calendar rows on this disposable site, then restore their exact contents in finally.
    global $wpdb;
    $forms_table = $wpdb->prefix . TZSEM_Tables::FORMS;
    $form_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE company_id = %d', $forms_table, $company ), ARRAY_A );
    if ( ! is_array( $form_rows ) || empty( $form_rows ) || $wpdb->last_error ) { throw new RuntimeException( 'Calendar fixture missing' ); }
    try {
        $deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id = %d', $forms_table, $company ) );
        ab_handoff_check( count( $form_rows ) === $deleted && false === strpos( ab_handoff_html(), 'Book an appointment' ), 'published booking shell without a local calendar is not linked' );
        add_filter( 'tzsem_ai_booking_url', $override );
        ab_handoff_check( false !== strpos( ab_handoff_html(), esc_url( home_url( '/explicit-site-handoff/' ) ) ), 'explicit owner override remains authoritative even without a local calendar' );
        remove_filter( 'tzsem_ai_booking_url', $override );
    } finally {
        foreach ( $form_rows as $form ) { $wpdb->replace( $forms_table, $form ); }
    }
    ab_handoff_check( false !== strpos( ab_handoff_html(), 'Book an appointment' ), 'restored local calendar restores its managed booking link' );
} finally {
    if ( null === $old_booking ) { delete_option( TZSEM_Client_Portal::OPT_BOOKING_PAGE ); } else { update_option( TZSEM_Client_Portal::OPT_BOOKING_PAGE, $old_booking, false ); }
    if ( null === $old_enquiry ) { delete_option( $key ); } else { update_option( $key, $old_enquiry, false ); }
    foreach ( $pages as $id ) { wp_delete_post( $id, true ); }
}
echo 'Summary (answer-box-handoff-wp): ' . ( 9 - $fail ) . ' passed, ' . $fail . " failed\n";
exit( $fail ? 1 : 0 );
