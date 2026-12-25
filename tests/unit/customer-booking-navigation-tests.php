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
    public $calendar_queries=0;
    public $calendar_fail=false;
    public $calendars=array();
    public function esc_like( $v ) { return $v; }
    public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
    public function get_results( $query, $mode = null ) {
        if ( false !== strpos( $query[0], 'SELECT id, form_name' ) ) {
            ++$this->calendar_queries;
            if ( $query[1][1] !== 5 || false === strpos( $query[0], 'WHERE company_id = %d' ) ) { throw new RuntimeException( 'missing calendar scope' ); }
            if ( $this->calendar_fail ) { $this->last_error='synthetic calendar read failure'; return null; }
            $this->last_error='';
            return array_map( static function( $r ) { return (object)$r; }, array_values( array_filter( $this->calendars, static function( $r ) { return $r['company_id']===5; } ) ) );
        }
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
function get_option( $name, $default = null ) {
    if ( $name === 'tzsem_connected_booking_form_7' ) { return array('connected'=>true); }
    if ( $name === 'tzsem_connected_booking_form_9' ) { return 'malformed'; }
    return $default;
}
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-tables.php';
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-view.php';
require __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-connected-booking.php';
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

$good=$bad=0;
$wpdb->calendars=array(
 array('id'=>7,'company_id'=>5,'form_name'=>'Connected'),
 array('id'=>8,'company_id'=>5,'form_name'=>'Own <local>'),
 array('id'=>9,'company_id'=>5,'form_name'=>'Invalid map'),
 array('id'=>10,'company_id'=>6,'form_name'=>'Foreign'),
 array('id'=>11,'company_id'=>5,'form_name'=>'Own second')
);
$html=page_html(array('customer'=>'1'));
ok(strpos($html,'<form method="get" action="https://example.test/wp-admin/admin.php"')!==false&&strpos($html,'name="page" value="tzsem"')!==false&&strpos($html,'name="addbk" value="1"')!==false&&strpos($html,'name="tz_sem_customer_id" value="1"')!==false,'older customer GET navigation uses the existing exact router');
ok(strpos($html,'name="cal" required')!==false&&strpos($html,'<option value="8">Own &lt;local&gt;</option>')!==false&&strpos($html,'<option value="11">Own second</option>')!==false,'own local calendars are selectable and escaped');
ok(strpos($html,'<option value="7">')===false&&strpos($html,'<option value="9">')===false&&strpos($html,'<option value="10">')===false,'connected invalid and foreign calendars excluded');
ok(strpos($html,'name="customer_id" value="1"')!==false&&strpos($html,'Save customer')!==false,'existing edit save form preserved');
foreach(array(array(),array('customer'=>'202'),array('customer'=>array('1')),array('customer'=>'9999999999999999999')) as $params){
 $before=$wpdb->calendar_queries;$out=page_html($params);
 ok(strpos($out,'name="tz_sem_customer_id"')===false&&$wpdb->calendar_queries===$before,'no calendar lookup or navigation without verified own customer');
}
$wpdb->calendars=array(array('id'=>7,'company_id'=>5,'form_name'=>'Connected'));
$out=page_html(array('customer'=>'1'));ok(strpos($out,'No local booking calendar is available')!==false&&strpos($out,'name="tz_sem_customer_id"')===false,'connected-only calendar does not offer local booking');
$wpdb->calendar_fail=true;
$out=page_html(array('customer'=>'1'));ok(strpos($out,'Calendars could not be loaded')!==false&&strpos($out,'No local booking calendar is available')===false&&strpos($out,'name="tz_sem_customer_id"')===false,'database failure not shown as no calendar');
echo "Summary (customer-booking-navigation): $good passed, $bad failed\n";
exit($bad?1:0);
