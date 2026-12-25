<?php
/** Disposable installed WordPress read-only GET navigation regression; no booking is submitted. */
if ( ! defined( 'ABSPATH' ) ) { echo "FAIL customer booking navigation requires WordPress\n"; exit( 1 ); }
global $wpdb;
$pass=$fail=0; $ids=array(); $option_keys=array(); $customer=0; $foreign=0;
$previous_user=get_current_user_id(); $previous_get=$_GET;
$check=static function($yes,$description) use (&$pass,&$fail){
    if ($yes) { ++$pass; echo "PASS customer navigation: $description\n"; }
    else { ++$fail; echo "FAIL customer navigation: $description\n"; }
};
$render=static function($params){
    $_GET=$params; ob_start();
    try { TZSEM_Customer_Admin::page(); return ob_get_clean(); }
    catch(Throwable $error) { ob_end_clean(); throw $error; }
};
$table=$wpdb->prefix . TZSEM_Tables::FORMS;
$cust_table=$wpdb->prefix . 'tzsem_local_customers';
try {
    wp_set_current_user(1);
    $company=(int)TZSEM_Scoped_Store::company_id();
    if ($company<1 || !current_user_can('tz_sem_access') || defined('TZSEM_CONNECTED_BOOKING_FORMS')) throw new RuntimeException('fixture scope unavailable');
    $foreign_company=$company+1000000;
    $tag='Customer navigation '.substr(md5(uniqid('',true)),0,12);
    $customer=(int)TZSEM_Local_Customers::create(array('name'=>$tag));
    if (!$customer || 1!==$wpdb->insert($cust_table,array('company_id'=>$foreign_company,'name'=>$tag.' foreign','created_at'=>current_time('mysql',true)))) throw new RuntimeException('fixture customer');
    $foreign=(int)$wpdb->insert_id;
    foreach(array('local'=>$company,'connected'=>$company,'invalid'=>$company,'foreign'=>$foreign_company) as $kind=>$owner){
        if (1!==$wpdb->insert($table,array('company_id'=>$owner,'form_name'=>$tag.' '.$kind))) throw new RuntimeException('fixture calendar');
        $ids[$kind]=array((int)$wpdb->insert_id,$owner);
    }
    foreach(array('connected'=>array('fixture'=>true),'invalid'=>'malformed') as $kind=>$map){
        $option_key=TZSEM_Connected_Booking::MAP_PREFIX.$ids[$kind][0];
        if (!add_option($option_key,$map,'','no')) throw new RuntimeException('map fixture option already exists');
        $option_keys[]=$option_key;
    }
    $html=$render(array('customer'=>(string)$customer));
    $check(false!==strpos($html,'name="page" value="tzsem"') && false!==strpos($html,'name="addbk" value="1"') && false!==strpos($html,'name="tz_sem_customer_id" value="'.$customer.'"') && false!==strpos($html,'name="cal" required'),'actual existing router GET with verified customer');
    $check(false!==strpos($html,'<option value="'.$ids['local'][0].'">'),'own local calendar offered');
    foreach(array('connected','invalid','foreign') as $kind){
        $check(false===strpos($html,'<option value="'.$ids[$kind][0].'">'),$kind.' calendar not offered');
    }
    $check(false!==strpos($html,'name="customer_id" value="'.$customer.'"') && false!==strpos($html,'Save customer'),'existing customer save still available');
    $check(false===strpos($render(array('customer'=>(string)$foreign)),'name="tz_sem_customer_id"'),'foreign customer cannot navigate');
    $check(false===strpos($render(array()),'name="tz_sem_customer_id"'),'new unsaved customer cannot navigate');
    $check(is_array(TZSEM_Local_Customers::find($customer)) && null===TZSEM_Local_Customers::find($foreign),'scoped records unchanged');
} catch(Throwable $error) {
    $check(false,'harness '.$error->getMessage());
} finally {
    foreach($option_keys as $key) delete_option($key);
    foreach($ids as $row) $wpdb->delete($table,array('id'=>$row[0],'company_id'=>$row[1]));
    if ($customer>0) $wpdb->delete($cust_table,array('id'=>$customer,'company_id'=>$company));
    if ($foreign>0) $wpdb->delete($cust_table,array('id'=>$foreign,'company_id'=>$foreign_company));
    $_GET=$previous_get; wp_set_current_user($previous_user);
}
echo "Summary (customer-booking-navigation-wp): $pass passed, $fail failed\n";
exit($fail?1:0);
