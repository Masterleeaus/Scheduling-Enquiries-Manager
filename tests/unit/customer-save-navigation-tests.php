<?php
/* Isolated actual Customers page and scoped store, fake database only. */
define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
function absint( $v ) { return abs( (int) $v ); }
function add_action() {}
function current_user_can($v) { return $GLOBALS['can'] && $v === 'tz_sem_access';}
function sanitize_email($v) { return filter_var($v,FILTER_SANITIZE_EMAIL); }
function is_email($v) { return filter_var($v,FILTER_VALIDATE_EMAIL); }
function sanitize_textarea_field($v) { return sanitize_text_field($v); }
function current_time($type,$gmt=false) {return '2026-12-25 00:00:00';}
function check_admin_referer($action,$field) { if (!$GLOBALS['nonce']) throw new RuntimeException('nonce'); }
class RedirectCaught extends RuntimeException {}
function wp_safe_redirect($url) { throw new RedirectCaught($url); }
function get_option($k,$v=null) {return $v;}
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
    public $queries = 0; public $calendar_queries=0; public $writes=0; public $write_fail=false; public $insert_id=203;
    public function esc_like( $v ) { return $v; }
    public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
    public function insert($table,$fields) {
        ++$this->writes; if ($this->write_fail) return false;
        if ($table!=='wp_tzsem_local_customers' || $fields['company_id']!==5) throw new RuntimeException('scope');
        $this->rows[]=array_merge($fields,array('id'=>$this->insert_id)); return 1;
    }
    public function update($table,$fields,$where) {
        ++$this->writes; if ($this->write_fail) return false;
        if ($table!=='wp_tzsem_local_customers' || $where['company_id']!==5) throw new RuntimeException('scope');
        foreach($this->rows as &$r) { if ($r['id']===$where['id'] && $r['company_id']===5) {$updated=array_merge($r,$fields); if ($updated===$r) return 0; $r=$updated; return 1; } }
        return false;
    }
    public function get_results( $query, $mode = null ) {
        if (strpos($query[0],'SELECT id, form_name')!==false) {
            ++$this->calendar_queries;
            if ($query[1][1]!==5) throw new RuntimeException('calendar scope');
            $this->last_error='';return array((object)array('id'=>8,'form_name'=>'Local'));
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
$good=$bad=0;$can=$nonce=true;
function submit_customer($params,$method='POST') {
 $_SERVER['REQUEST_METHOD']=$method; $_POST=$params;
 try { TZSEM_Customer_Admin::save(); }
 catch(RedirectCaught $e) { parse_str(parse_url($e->getMessage(),PHP_URL_QUERY),$q);return $q; }
 catch(RuntimeException $e) {return array('rejected'=>$e->getMessage());}
 throw new RuntimeException('save did not terminate');
}
$q=submit_customer(array('name'=>'Synthetic created'));
ok($q===array('page'=>'tz-customers','tzsem_status'=>'saved','customer'=>'203'),'new customer redirect exact persisted id, only route args');
ok($wpdb->writes===1 && TZSEM_Local_Customers::find(203)['name']==='Synthetic created','new customer single scoped insert');
if(isset($q['customer'])) {$h=page_html($q);}else {$h=page_html(array());}
ok(strpos($h,'Customer saved.')!==false && strpos($h,'name="tz_sem_customer_id" value="203"')!==false,'save leads immediately to existing booking card');
ok(strpos($h,'href="https://example.test/wp-admin/admin.php?page=tz-customers">Add another customer</a>')!==false,'clear action to blank customer form');
$q=submit_customer(array('customer_id'=>'1','name'=>'Synthetic changed'));
ok($q===array('page'=>'tz-customers','tzsem_status'=>'saved','customer'=>'1'),'older customer update remains selected');
ok($wpdb->writes===2 && TZSEM_Local_Customers::find(1)['name']==='Synthetic changed','update single scoped write');
$q=submit_customer(array('customer_id'=>'202','name'=>'Foreign update'));
ok($q===array('page'=>'tz-customers','tzsem_status'=>'error')&&$wpdb->writes===2,'foreign customer rejected no id or database write');
$wpdb->write_fail=true;
$q=submit_customer(array('name'=>'Synthetic fail'));
ok($q===array('page'=>'tz-customers','tzsem_status'=>'error'),'failed create no redirect id');
$q=submit_customer(array('customer_id'=>'1','name'=>'Synthetic fail'));
ok($q===array('page'=>'tz-customers','tzsem_status'=>'error'),'failed update no redirect id');
$wpdb->write_fail=false;$before=$wpdb->writes;$can=false;
ok(isset(submit_customer(array('name'=>'Denied'))['rejected'])&&$wpdb->writes===$before,'permission denial remains');
$can=true;$nonce=false;
ok(isset(submit_customer(array('name'=>'Denied'))['rejected'])&&$wpdb->writes===$before,'nonce denial remains');
$nonce=true;
ok(isset(submit_customer(array('name'=>'Denied'),'GET')['rejected'])&&$wpdb->writes===$before,'GET mutation forbidden');
$q=submit_customer(array('customer_id'=>'2','name'=>'Synthetic 2'));
ok($q===array('page'=>'tz-customers','tzsem_status'=>'saved','customer'=>'2'),'successful update boolean must not redirect to customer 1');
$q=submit_customer(array('customer_id'=>'2','name'=>'Synthetic 2'));
ok($q===array('page'=>'tz-customers','tzsem_status'=>'saved','customer'=>'2'),'unchanged scoped update row count zero still redirects customer 2');
$blank=page_html(array());
ok(strpos($blank,'Add another customer')===false && strpos($blank,'name="tz_sem_customer_id"')===false,'blank page has no selected record or new action');
echo "Summary: $good passed, $bad failed\n";exit($bad?1:0);
