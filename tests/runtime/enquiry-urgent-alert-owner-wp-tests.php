<?php
/** Installed administrator-only sitewide mail opt-in. Disposable local WP-CLI only, no send/provider. */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ||
     ! defined( 'DB_NAME' ) || ! preg_match( '/^(?:tzsem_rt_[A-Za-z0-9_]+|wp_fd_ci)$/D', DB_NAME ) ||
     ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
    echo "FAIL urgent alert owner fixture requires disposable local WP\n"; exit( 1 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
$T='TZSEM_Enquiry_Triage';$option=$T::ALERT_OPTION;$admin_option=$T::ALERT_ADMIN_OPTION;$missing=new stdClass();$original=get_option($option,$missing);$original_admin=get_option($admin_option,$missing);
$user_before=get_current_user_id();$post_before=$_POST;$get_before=$_GET;$request_before=$_REQUEST;$method_before=$_SERVER['REQUEST_METHOD']??null;
$users=array();$new_roles=array();$pass=0;$fail=0;$network=0;$mail=0;
$ok=static function($label,$value)use(&$pass,&$fail){echo($value?'PASS ':'FAIL ').$label."\n";$value?++$pass:++$fail;};
$deny=static function()use(&$network){++$network;return new WP_Error('fixture_no_network');};
$deny_mail=static function()use(&$mail){++$mail;return false;};
$die=static function(){return static function($message,$title='',$args=array()){throw new RuntimeException('die:'.(int)($args['response']??403));};};
$redirect=static function($url){throw new RuntimeException('redirect:'.(string)$url);};
$run=static function($method,$post,$get=array())use($T){$_SERVER['REQUEST_METHOD']=$method;$_POST=$post;$_GET=$get;$_REQUEST=array_merge($get,$post);try{$T::handle_alert_setting();return 'returned';}catch(RuntimeException $e){return $e->getMessage();}};
add_filter('pre_http_request',$deny,PHP_INT_MAX);add_filter('pre_wp_mail',$deny_mail,PHP_INT_MAX);add_filter('wp_die_handler',$die,PHP_INT_MAX);add_filter('wp_redirect',$redirect,PHP_INT_MIN);
try {
    // Exact real local roles; create only fixture roles if the site did not already have these role definitions.
    foreach(array('titan_zero_worker','titan_zero_manager') as $role){
        if(!get_role($role)){add_role($role,'Synthetic role',array('read'=>true));$new_roles[]=$role;}
        $id=wp_insert_user(array('user_login'=>'tzsem-alert-owner-'.wp_generate_password(10,false,false),'user_pass'=>wp_generate_password(32),'role'=>$role));
        if(is_wp_error($id))throw new RuntimeException('fixture role user failed');$users[$role]=$id;
    }
    wp_set_current_user(1);update_option($option,'1',false);delete_option($admin_option);
    $ok('site administrator sees actual opt-in control',$T::can_manage_alert_setting()&&false!==strpos($T::alert_setting_html(),$T::SETTING_ACTION));
    $ok('legacy scalar remains retained but unconfirmed and unchecked', '1'===get_option($option)&&null===get_option($admin_option,null)&&false!==strpos($T::alert_setting_html(),'could not be verified as administrator consent')&&false===strpos($T::alert_setting_html(),'checked='));
    foreach($users as $role=>$id){
        wp_set_current_user($id);$nonce=wp_create_nonce($T::SETTING_NONCE);
        $ok($role.' retains operational plugin cap but not sitewide setting',current_user_can('tz_sem_access')&&!current_user_can('manage_options')&&!$T::can_manage_alert_setting());
        $ok($role.' has no editable alert form',''===$T::alert_setting_html());
        $ok($role.' valid nonce cannot enable sitewide admin mail','die:403'===$run('POST',array($T::SETTING_NONCE_FIELD=>$nonce,'urgent_alert'=>'1'))&&'1'===get_option($option)&&null===get_option($admin_option,null));
    }
    wp_set_current_user(1);$nonce=wp_create_nonce($T::SETTING_NONCE);$good=array($T::SETTING_NONCE_FIELD=>$nonce,'urgent_alert'=>'1');
    foreach(array('GET',"POST\n",array('POST')) as $method){$ok('administrator malformed/non-POST method denied','die:405'===$run($method,$good)&&'1'===get_option($option)&&null===get_option($admin_option,null));}
    foreach(array(array('urgent_alert'=>'1'),array($T::SETTING_NONCE_FIELD=>array($nonce),'urgent_alert'=>'1'),array($T::SETTING_NONCE_FIELD=>'bad','urgent_alert'=>'1'),array($T::SETTING_NONCE_FIELD=>$nonce."\n",'urgent_alert'=>'1')) as $post){
        $ok('administrator query-only or invalid POST nonce denied','die:403'===$run('POST',$post,array($T::SETTING_NONCE_FIELD=>$nonce))&&'1'===get_option($option)&&null===get_option($admin_option,null));
    }
    foreach(array(array($T::SETTING_NONCE_FIELD=>$nonce),array($T::SETTING_NONCE_FIELD=>$nonce,'urgent_alert'=>array('1')),array($T::SETTING_NONCE_FIELD=>$nonce,'urgent_alert'=>"1\n"),array($T::SETTING_NONCE_FIELD=>$nonce,'urgent_alert'=>'2')) as $post){
        $ok('administrator invalid/missing setting cannot mutate','die:400'===$run('POST',$post)&&'1'===get_option($option)&&null===get_option($admin_option,null));
    }
    $block=static function($value,$old){return $old;};add_filter('pre_update_option_'.$admin_option,$block,PHP_INT_MAX,2);
    try{$ok('failed marker storage never redirects as saved','die:503'===$run('POST',$good)&&'1'===get_option($option)&&null===get_option($admin_option,null));}finally{remove_filter('pre_update_option_'.$admin_option,$block,PHP_INT_MAX);}
    $response=$run('POST',$good);$confirmed=get_option($admin_option,null);$record=json_decode($confirmed,true);
    $ok('administrator explicit reaffirmation persists versioned marker and redirects',0===strpos($response,'redirect:')&&false===strpos($response,'alert_setting_saved')&&'1'===get_option($option)&&1===($record['version']??null)&&'1'===($record['enabled']??null)&&1===($record['administrator_id']??null)&&false!==strpos($T::alert_setting_html(),'checked='));
    foreach($users as $role=>$id){wp_set_current_user($id);$post=array($T::SETTING_NONCE_FIELD=>wp_create_nonce($T::SETTING_NONCE),'urgent_alert'=>'0');$ok($role.' cannot disable administrator setting','die:403'===$run('POST',$post)&&$confirmed===get_option($admin_option));}
    wp_set_current_user(1);$response=$run('POST',array($T::SETTING_NONCE_FIELD=>wp_create_nonce($T::SETTING_NONCE),'urgent_alert'=>'0'));$revoked=json_decode(get_option($admin_option,''),true);
    $ok('administrator explicit disable revokes marker and clears rollback scalar',0===strpos($response,'redirect:')&&'0'===($revoked['enabled']??null)&&$record['revision']!==($revoked['revision']??null)&&'0'===get_option($option)&&false===strpos($T::alert_setting_html(),'checked='));
    $ok('setting changes emit zero HTTP and zero mail attempts',0===$network&&0===$mail);
} finally {
    if($original===$missing){delete_option($option);}else{update_option($option,$original,false);}if($original_admin===$missing){delete_option($admin_option);}else{update_option($admin_option,$original_admin,false);}
    wp_set_current_user($user_before);foreach($users as $id){wp_delete_user($id);}foreach($new_roles as $role){remove_role($role);}
    $_POST=$post_before;$_GET=$get_before;$_REQUEST=$request_before;if(null===$method_before){unset($_SERVER['REQUEST_METHOD']);}else{$_SERVER['REQUEST_METHOD']=$method_before;}
    remove_filter('pre_http_request',$deny,PHP_INT_MAX);remove_filter('pre_wp_mail',$deny_mail,PHP_INT_MAX);remove_filter('wp_die_handler',$die,PHP_INT_MAX);remove_filter('wp_redirect',$redirect,PHP_INT_MIN);
}
echo "Summary (urgent-alert-owner-wp): $pass passed, $fail failed\n";exit($fail?1:0);
