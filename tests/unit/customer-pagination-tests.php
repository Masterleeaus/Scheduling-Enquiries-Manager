<?php
/* Isolated actual Customers page and scoped store, fake database only. */
define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
function absint( $v ) { return abs( (int) $v ); }
function add_action() {}
function current_user_can( $v ) { return $v === 'tz_sem_access'; }
function wp_die() { throw new RuntimeException( 'not allowed' ); }
function sanitize_text_field( $v ) { return is_string( $v ) ? trim( strip_tags( $v ) ) : ''; }
function sanitize_key( $v ) { return sanitize_text_field( $v ); }
function wp_unslash( $v ) { return $v; }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return esc_html( $v ); }
function esc_textarea( $v ) { return esc_html( $v ); }
function esc_url( $v ) { return esc_html( $v ); }
function __( $v, $domain = '' ) { return $v; }
function esc_html__( $v, $domain = '' ) { return esc_html( $v ); }
function esc_attr__( $v, $domain = '' ) { return esc_attr( $v ); }
function wp_kses( $v, $allowed ) { return $v; }
function wp_nonce_field() {}
function admin_url( $v ) { return 'https://example.test/wp-admin/' . $v; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
final class TZSEM_UI_Graphics {
    public static function brand_html() { return ''; }
    public static function channel_html() { return ''; }
    public static function allowed_html() { return array(); }
}
final class TZSEM_Scoped_Store {
    public static function company_id() { return 5; }
}
final class Pagination_Fake_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $fail = false;
    public $rows = array();
    public $queries = 0;
    public function esc_like( $v ) { return $v; }
    public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
    public function get_results( $query, $mode ) {
        ++$this->queries;
        list( $sql, $params ) = $query;
        if ( $this->fail ) { $this->last_error = 'synthetic DB error'; return array(); }
        $this->last_error = '';
        $scoped = strpos( $sql, 'WHERE company_id = %d' ) !== false && $params[1] === 5;
        if ( ! $scoped ) { throw new RuntimeException( 'missing company scope' ); }
        $before = false !== strpos( $sql, 'AND id < %d' ) ? $params[2] : PHP_INT_MAX;
        $rows = array_values( array_filter( $this->rows, static function ( $r ) use ( $before ) { return $r['company_id'] === 5 && $r['id'] < $before; } ) );
        usort( $rows, static function ( $a, $b ) { return $b['id'] <=> $a['id']; } );
        return array_slice( $rows, 0, end( $params ) );
    }
    public function get_row( $query, $mode ) {
        list( $sql, $args ) = $query;
        if ( strpos( $sql, 'id = %d AND company_id = %d' ) === false ) { throw new RuntimeException( 'missing edit scope' ); }
        foreach ( $this->rows as $r ) { if ( $r['id'] === $args[1] && $r['company_id'] === $args[2] ) { return $r; } }
        return null;
    }
}
$wpdb = new Pagination_Fake_DB();
for ( $i = 1; $i <= 202; ++$i ) {
    $wpdb->rows[] = array( 'id' => $i, 'company_id' => $i === 202 ? 6 : 5, 'name' => $i === 202 ? 'Other company' : 'Synthetic ' . $i, 'email' => '', 'phone' => '' );
}
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-customers.php';
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-customer-admin.php';
function page_html( $params ) {
    $_GET = $params;
    ob_start(); TZSEM_Customer_Admin::page(); return ob_get_clean();
}
function links( $html ) {
    preg_match_all( '/href="([^"]+)"/', $html, $m );
    $result = array();
    foreach ( $m[1] as $href ) { parse_str( (string) parse_url( html_entity_decode( $href ), PHP_URL_QUERY ), $q ); $result[] = $q; }
    return $result;
}
function ok( $yes, $label ) {
    if ( ! $yes ) { echo "FAIL $label\n"; ++$GLOBALS['bad']; }
    else { echo "PASS $label\n"; ++$GLOBALS['good']; }
}
$good = $bad = 0; $current = array(); $all = array(); $counts = array(); $second = array();
for ( $i = 0; $i < 6; ++$i ) {
    $html = page_html( $current ); $ids = array(); $next = null;
    foreach ( links( $html ) as $q ) {
        if ( isset( $q['customer'] ) ) { $ids[] = (int) $q['customer']; if ( $i === 1 ) { $second[] = $q; } }
        elseif ( isset( $q['customer_before'] ) ) { $next = $q; }
    }
    $all = array_merge( $all, $ids ); $counts[] = count( $ids );
    if ( null === $next ) { break; }
    $current = $next;
}
ok( $counts === array( 50, 50, 50, 50, 1 ) && $all === range( 201, 1 ), '201 own records reached exactly once across bounded pages' );
ok( count( array_unique( $all ) ) === count( $all ) && ! in_array( 202, $all, true ), 'foreign and duplicate records excluded' );
ok( isset( $second[0]['customer_before'] ) && (int) $second[0]['customer_before'] === 152, 'edit links retain older page cursor' );
ok( strpos( page_html( array( 'customer' => '202' ) ), 'Customer not found.' ) !== false, 'foreign edit not permitted' );
ok( strpos( page_html( array( 'customer' => '1' ) ), 'value="Synthetic 1"' ) !== false, 'old customer can be edited' );
ok( page_html( array( 'customer_before' => array( '1' ) ) ) === page_html( array() ), 'malformed cursor resets to newest page' );
ok( count( TZSEM_Local_Customers::search( '', array( 'limit' => 200 ) ) ) === 200, 'ordinary bounded picker unchanged' );
$wpdb->rows[] = array( 'id' => PHP_INT_MAX, 'company_id' => 5, 'name' => 'Max local ID', 'email' => '', 'phone' => '' );
ok( strpos( page_html( array( 'customer' => (string) PHP_INT_MAX ) ), 'value="Max local ID"' ) !== false, 'largest valid signed integer selector remains exact' );
ok( strpos( page_html( array( 'customer' => '9999999999999999999' ) ), 'value="Max local ID"' ) === false, 'overflow selector does not saturate to another customer' );
array_pop( $wpdb->rows );
$wpdb->fail = true;
$unavailable = page_html( array() );
ok( strpos( $unavailable, 'Customer records could not be loaded.' ) !== false && strpos( $unavailable, 'No customers yet' ) === false, 'database error distinguished from empty list' );
$wpdb->fail = false; $wpdb->rows = array();
ok( strpos( page_html( array() ), 'No customers yet' ) !== false, 'genuine empty list stays truthful' );
echo "Summary (customer-pagination): $good passed, $bad failed\n";
exit( $bad ? 1 : 0 );
