<?php
/**
 * Actual installed local customer list. Disposable synthetic records only, exact IDs removed in finally.
 * wp eval-file tests/runtime/customer-pagination-wp-tests.php
 */
if ( ! defined( 'ABSPATH' ) ) { echo "FAIL customer pagination harness not in WordPress\n"; exit( 1 ); }
global $wpdb;
$cp_pass = $cp_fail = 0;
$cp_check = static function ( $yes, $label ) use ( &$cp_pass, &$cp_fail ) {
    if ( $yes ) { ++$cp_pass; echo "PASS customer pagination: $label\n"; }
    else { ++$cp_fail; echo "FAIL customer pagination: $label\n"; }
};
$cp_before_user = get_current_user_id();
$cp_before_get = $_GET;
$cp_table = $wpdb->prefix . 'tzsem_local_customers';
$cp_ids = array(); $cp_foreign = 0;
$cp_tag = 'Synthetic pagination ' . substr( md5( uniqid( '', true ) ), 0, 12 );
$cp_render = static function ( $args ) {
    $_GET = $args;
    ob_start();
    try { TZSEM_Customer_Admin::page(); return ob_get_clean(); }
    catch ( Throwable $error ) { ob_end_clean(); throw $error; }
};
$cp_links = static function ( $html ) {
    preg_match_all( '/href="([^"]+)"/', $html, $m );
    $links = array();
    foreach ( $m[1] as $href ) {
        parse_str( (string) wp_parse_url( html_entity_decode( $href ), PHP_URL_QUERY ), $q );
        if ( isset( $q['page'] ) && 'tz-customers' === $q['page'] ) { $links[] = $q; }
    }
    return $links;
};
try {
    wp_set_current_user( 1 );
    $company = (int) TZSEM_Scoped_Store::company_id();
    if ( $company < 1 || ! current_user_can( 'tz_sem_access' ) || ! class_exists( 'TZSEM_Customer_Admin' ) ) {
        throw new RuntimeException( 'customer page or company not available' );
    }
    // Current company's 201 newest rows and one foreign fixture, never modify existing records.
    for ( $i = 0; $i < 201; ++$i ) {
        $id = TZSEM_Local_Customers::create( array( 'name' => $cp_tag . ' ' . $i ) );
        if ( ! $id ) { throw new RuntimeException( 'fixture insert' ); }
        $cp_ids[] = (int) $id;
    }
    $foreign_company = $company + 1000000;
    $inserted = $wpdb->insert( $cp_table, array( 'company_id' => $foreign_company, 'name' => $cp_tag . ' foreign', 'created_at' => current_time( 'mysql', true ) ) );
    if ( 1 !== $inserted ) { throw new RuntimeException( 'foreign fixture insert' ); }
    $cp_foreign = (int) $wpdb->insert_id;
    $seen = array(); $page_args = array(); $second = array(); $counts = array(); $foreign_seen = false;
    for ( $i = 0; $i < 5; ++$i ) {
        $html = $cp_render( $page_args );
        $foreign_seen = $foreign_seen || false !== strpos( $html, $cp_tag . ' foreign' );
        $links = $cp_links( $html ); $next = null; $n = 0;
        foreach ( $links as $q ) {
            if ( isset( $q['customer'] ) ) {
                ++$n;
                $id = (int) $q['customer'];
                if ( in_array( $id, $cp_ids, true ) ) { $seen[] = $id; }
                if ( 1 === $i ) { $second[] = $q; }
            } elseif ( isset( $q['customer_before'] ) ) { $next = $q; }
        }
        $counts[] = $n;
        if ( null === $next ) { break; }
        $page_args = $next;
    }
    $cp_check( $seen === array_reverse( $cp_ids ) && count( array_unique( $seen ) ) === 201, 'all 201 own records reachable exactly once' );
    $cp_check( count( $counts ) === 5 && array_slice( $counts, 0, 4 ) === array( 50, 50, 50, 50 ) && $counts[4] <= 50, 'bounded five pages' );
    $cp_check( ! $foreign_seen && ! in_array( $cp_foreign, $seen, true ), 'foreign company not visible' );
    $cp_check( isset( $second[0]['customer_before'] ) && (int) $second[0]['customer_before'] === $cp_ids[151], 'older edit link keeps current cursor' );
    $cp_check( false !== strpos( $cp_render( array( 'customer' => (string) $cp_foreign ) ), 'Customer not found.' ), 'foreign edit denied' );
    $cp_check( false !== strpos( $cp_render( array( 'customer' => (string) $cp_ids[0] ) ), 'value="' . esc_attr( $cp_tag . ' 0' ) . '"' ), 'oldest own record editable' );
    $malformed = $cp_links( $cp_render( array( 'customer_before' => array( '1' ) ) ) );
    $newest = $cp_links( $cp_render( array() ) );
    $cp_check( $malformed === $newest, 'malformed cursor returns newest view' );
    $cp_check( count( TZSEM_Local_Customers::search( '', array( 'limit' => 200 ) ) ) === 200, 'existing booking picker bound unchanged' );
    // Verify the actual DB driver error/result distinction without printing a diagnostic.
    $fault = static function ( $query ) use ( $wpdb, $cp_table ) {
        return false !== strpos( $query, $cp_table ) && false !== strpos( $query, 'ORDER BY id DESC LIMIT' )
            ? 'SELECT * FROM ' . $wpdb->prefix . 'tzsem_pagination_nonexistent_fixture' : $query;
    };
    $old_suppression = $wpdb->suppress_errors( true );
    add_filter( 'query', $fault, PHP_INT_MAX );
    try {
        $error_html = $cp_render( array() );
        $cp_check( false !== strpos( $error_html, 'Customer records could not be loaded.' ) && false === strpos( $error_html, 'No customers yet' ), 'database error is not an empty list' );
    } finally {
        remove_filter( 'query', $fault, PHP_INT_MAX );
        $wpdb->suppress_errors( $old_suppression );
    }
    $own_count = 0;
    foreach ( $cp_ids as $id ) { if ( is_array( TZSEM_Local_Customers::find( $id ) ) ) { ++$own_count; } }
    $cp_check( 201 === $own_count && null === TZSEM_Local_Customers::find( $cp_foreign ), 'read-only paging preserved all records and tenant scope' );
} catch ( Throwable $error ) {
    $cp_check( false, 'harness ' . $error->getMessage() );
} finally {
    foreach ( $cp_ids as $id ) { $wpdb->delete( $cp_table, array( 'id' => $id, 'company_id' => $company ) ); }
    if ( $cp_foreign > 0 ) { $wpdb->delete( $cp_table, array( 'id' => $cp_foreign, 'company_id' => $foreign_company ) ); }
    $_GET = $cp_before_get;
    wp_set_current_user( $cp_before_user );
}
echo "Summary (customer-pagination-wp): $cp_pass passed, $cp_fail failed\n";
exit( $cp_fail ? 1 : 0 );
