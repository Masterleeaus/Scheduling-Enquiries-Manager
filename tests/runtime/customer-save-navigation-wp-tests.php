<?php
/** Installed WordPress customer save hook/redirect regression. Synthetic disposable fixtures only. */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'TZSEM_DISPOSABLE_WP_FIXTURE' ) ) { echo "FAIL isolated WordPress fixture required\n"; exit(1); }
final class TZSEM_Test_Customer_Redirect extends RuntimeException {}
global $wpdb;
$pass=$fail=0; $company=0; $foreign_company=0; $foreign=0; $calendar=0;
$prior_user=get_current_user_id(); $prior_get=$_GET; $prior_post=$_POST; $prior_request=$_REQUEST; $prior_server=$_SERVER;
$tag='Synthetic customer save '.wp_generate_uuid4();
$before_name=$tag.' before'; $new_name=$tag.' new'; $edited_name=$tag.' edited';
$cust_table=$wpdb->prefix.'tzsem_local_customers'; $forms_table=$wpdb->prefix.TZSEM_Tables::FORMS;
$check=static function($yes,$label) use (&$pass,&$fail) { if($yes){++$pass;echo "PASS customer save WP: $label\n";}else{++$fail;echo "FAIL customer save WP: $label\n";} };
$find_ids=static function($name) use ($wpdb,$cust_table,&$company) { return array_map('intval',$wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE company_id = %d AND name = %s',$cust_table,$company,$name))); };
$redirect_filter=static function($location,$status){
    if(!is_string($location)||''===$location) throw new RuntimeException('expected a non-empty validated redirect');
    throw new TZSEM_Test_Customer_Redirect($location,(int)$status);
};
$submit=static function($fields) use ($redirect_filter) {
    $_GET=array(); $_POST=array_merge(array('action'=>'tzsem_customer_save','tzsem_customer_nonce'=>wp_create_nonce('tzsem_customer_save')), $fields); $_REQUEST=$_POST;
    $_SERVER['REQUEST_METHOD']='POST'; $_SERVER['CONTENT_LENGTH']=(string)strlen(http_build_query($_POST));
    // wp_safe_redirect validates first; capture before WP-CLI's default redirect suppressor.
    add_filter('wp_redirect',$redirect_filter,PHP_INT_MIN,2);
    try { do_action('admin_post_tzsem_customer_save'); throw new RuntimeException('save action returned without redirect'); }
    catch(TZSEM_Test_Customer_Redirect $r) {
        $url=$r->getMessage(); parse_str((string)wp_parse_url($url,PHP_URL_QUERY),$args);
        return array('url'=>$url,'status'=>$r->getCode(),'args'=>$args);
    } finally { remove_filter('wp_redirect',$redirect_filter,PHP_INT_MIN); }
};
$render=static function($args){ $_GET=$args;ob_start();try{TZSEM_Customer_Admin::page();return ob_get_clean();}catch(Throwable $e){ob_end_clean();throw $e;} };
$valid_route=static function($r,$expected){
    $admin=admin_url('admin.php');
    $status_ok=302===$r['status'];
    $origin_ok=wp_parse_url($r['url'],PHP_URL_SCHEME)===wp_parse_url($admin,PHP_URL_SCHEME) && wp_parse_url($r['url'],PHP_URL_HOST)===wp_parse_url($admin,PHP_URL_HOST) && wp_parse_url($r['url'],PHP_URL_PORT)===wp_parse_url($admin,PHP_URL_PORT);
    $path_ok=wp_parse_url($r['url'],PHP_URL_PATH)===wp_parse_url($admin,PHP_URL_PATH);
    $args_ok=$r['args']===$expected;
    if(!$status_ok || !$origin_ok || !$path_ok || !$args_ok) echo 'Fixture redirect mismatch: '.json_encode(array('status'=>$status_ok,'origin'=>$origin_ok,'path'=>$path_ok,'args'=>$args_ok))."\n";
    return $status_ok && $origin_ok && $path_ok && $args_ok;
};
try {
    wp_set_current_user(1); $company=(int)TZSEM_Scoped_Store::company_id();
    if($company<1 || !current_user_can('tz_sem_access') || !has_action('admin_post_tzsem_customer_save',array('TZSEM_Customer_Admin','save')) || defined('TZSEM_CONNECTED_BOOKING_FORMS')) throw new RuntimeException('fixture scope or action unavailable');
    if (!class_exists('TZSEM_UI_Graphics',false)) {
        // WP-CLI does not enter the admin-only production bootstrap. Load the exact installed dependency.
        $graphics_file=WP_PLUGIN_DIR.'/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ui-graphics.php';
        if(!is_file($graphics_file)) throw new RuntimeException('installed admin graphics dependency missing');
        require_once $graphics_file;
        if(!class_exists('TZSEM_UI_Graphics',false)) throw new RuntimeException('installed admin graphics dependency did not define its class');
    }
    $foreign_company=$company+1000000;
    if(!TZSEM_Local_Customers::create(array('name'=>$before_name))) throw new RuntimeException('before fixture');
    if(1!==$wpdb->insert($forms_table,array('company_id'=>$company,'form_name'=>$tag.' calendar'))) throw new RuntimeException('calendar fixture');
    $calendar=(int)$wpdb->insert_id;
    if(1!==$wpdb->insert($cust_table,array('company_id'=>$foreign_company,'name'=>$tag.' foreign','created_at'=>current_time('mysql',true)))) throw new RuntimeException('foreign fixture');
    $foreign=(int)$wpdb->insert_id;
    $r=$submit(array('name'=>$new_name)); $new_ids=$find_ids($new_name); $id=(int)($new_ids[0]??0);
    $check(count($new_ids)===1 && $id>1 && is_array(TZSEM_Local_Customers::find($id)),'actual action created one scoped local customer');
    if($id<1) throw new RuntimeException('created fixture not found');
    $check($valid_route($r,array('page'=>'tz-customers','tzsem_status'=>'saved','customer'=>(string)$id)),'actual safe redirect has status and exact created id');
    $html=$render($r['args']);
    $check(strpos($html,'Customer saved.')!==false && strpos($html,'name="tz_sem_customer_id" value="'.$id.'"')!==false && strpos($html,'<option value="'.$calendar.'">')!==false,'redirected actual page offers local booking for saved customer');
    $check(strpos($html,'href="'.esc_url(admin_url('admin.php?page=tz-customers')).'">Add another customer</a>')!==false,'clear action returns to blank customer form');
    $blank=$render(array('page'=>'tz-customers'));
    $check(strpos($blank,'Add another customer')===false && strpos($blank,'name="tz_sem_customer_id"')===false,'blank route has no selected customer or booking card');
    $r=$submit(array('customer_id'=>(string)$id,'name'=>$edited_name));
    $check($valid_route($r,array('page'=>'tz-customers','tzsem_status'=>'saved','customer'=>(string)$id)) && $find_ids($edited_name)===array($id) && !$find_ids($new_name),'actual update keeps same id and changes only fixture');
    $r=$submit(array('customer_id'=>(string)$id,'name'=>$edited_name));
    $check($valid_route($r,array('page'=>'tz-customers','tzsem_status'=>'saved','customer'=>(string)$id)) && $find_ids($edited_name)===array($id),'actual unchanged update still selects id greater than one');
    $r=$submit(array('customer_id'=>(string)$foreign,'name'=>$tag.' prohibited'));
    $check($valid_route($r,array('page'=>'tz-customers','tzsem_status'=>'error')) && null===TZSEM_Local_Customers::find($foreign) && !$find_ids($tag.' prohibited'),'foreign update rejected with no selected id');
    $foreign_row=$wpdb->get_row($wpdb->prepare('SELECT name FROM %i WHERE id=%d AND company_id=%d',$cust_table,$foreign,$foreign_company),ARRAY_A);
    $check(is_array($foreign_row) && $foreign_row['name']===$tag.' foreign','foreign fixture unchanged');
    $r=$submit(array('name'=>''));
    $check($valid_route($r,array('page'=>'tz-customers','tzsem_status'=>'error')),'failed creation returns generic error without id');
} catch(Throwable $e){$check(false,'harness '.$e->getMessage());}
finally {
    if($company>0){foreach(array($before_name,$new_name,$edited_name,$tag.' prohibited') as $name){foreach($find_ids($name) as $id){$wpdb->delete($cust_table,array('id'=>$id,'company_id'=>$company,'name'=>$name));}}}
    if($calendar>0)$wpdb->delete($forms_table,array('id'=>$calendar,'company_id'=>$company));
    if($foreign>0)$wpdb->delete($cust_table,array('id'=>$foreign,'company_id'=>$foreign_company));
    $_GET=$prior_get; $_POST=$prior_post; $_REQUEST=$prior_request; $_SERVER=$prior_server; wp_set_current_user($prior_user);
}
echo "Summary (customer-save-navigation-wp): $pass passed, $fail failed\n";exit($fail?1:0);
