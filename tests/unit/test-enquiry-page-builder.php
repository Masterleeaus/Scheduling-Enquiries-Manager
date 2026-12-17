<?php
/** Source regression checks for the page generator; WordPress browser tests remain required. */
function tzsem_test_enquiry_page_builder() {
    $root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
    $portal = (string) file_get_contents( $root . 'class-tzsem-client-portal.php' );
    $review = (string) file_get_contents( $root . 'class-tzsem-enquiry-review.php' );
    tzsem_assert( false !== strpos( $portal, "'post_status' => 'draft'" ), 'enquiry generator creates drafts only' );
    tzsem_assert( false !== strpos( $portal, "'post_content' => '[tzsem_enquiry_form]'" ), 'uses the existing intake shortcode' );
    tzsem_assert( false !== strpos( $portal, 'check_admin_referer( self::ACTION_ENQUIRY_PAGE )' ), 'enquiry generator verifies its nonce' );
    tzsem_assert( false !== strpos( $portal, 'self::can_create_enquiry_page()' ), 'generator checks page creation permissions' );
    tzsem_assert( false !== strpos( $portal, 'GET_LOCK(%s, 5)' ), 'draft creation serializes concurrent requests' );
    tzsem_assert( false !== strpos( $review, 'tzsem-customer-portal-manager#tzsem-enquiry-builder' ), 'inbox links directly to builder' );
}
