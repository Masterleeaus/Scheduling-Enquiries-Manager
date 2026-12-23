<?php
/** Installed WordPress owner/staff authority regression. Disposable loopback CI only; no provider or mail. */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ||
     ! defined( 'DB_NAME' ) || ! preg_match( '/^(?:tzsem_rt_[A-Za-z0-9_]+|wp_fd_ci)$/D', DB_NAME ) ||
     ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
    echo "FAIL hosted connector owner fixture requires disposable local WP\n"; exit( 1 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
$P = 'TZSEM_AI_Services_Page'; $C = 'TZSEM_AI_Connector'; $T = 'TZSEM_Central_Tenant'; $E = 'TZSEM_Central_Entitlements';
$keys = array( $C::OPTION, $C::SECRET_OPTION, $C::EVENT_OPTION, $C::AUDIT_OPTION, $C::SERVER_HOLD_OPTION, $T::OPTION, $T::SECRET_OPTION, $T::ENDED_OPTION, $T::AUDIT_OPTION, $T::NONCE_OPTION, $E::SIGNATURE_OPTION, $E::STATE_OPTION, TZSEM_AI_Services::OPTION, TZSEM_AI_Pairing::SITE_OPTION, TZSEM_AI_Pairing::LOCK_OPTION );
$missing = new stdClass();
$snapshot = static function () use ( $keys, $missing ) { $out=array(); foreach($keys as $k){$out[$k]=get_option($k,$missing);} return $out; };
$restore = static function ( $values ) use ( $missing ) { foreach($values as $k=>$v){if($v===$missing){delete_option($k);}else{update_option($k,$v,false);}} };
$original = $snapshot();
$prior_user = get_current_user_id(); $old_post=$_POST; $old_get=$_GET; $old_request=$_REQUEST; $old_method=$_SERVER['REQUEST_METHOD']??null;
$staff = wp_insert_user(array('user_login'=>'tzsem-owner-scope-'.wp_generate_password(10,false,false),'user_pass'=>wp_generate_password(32),'role'=>'subscriber'));
if(is_wp_error($staff)){echo "FAIL create disposable staff\n";exit(1);}
$user=new WP_User($staff);$user->add_cap('tz_sem_access');
$pass=0;$fail=0;$network=0;
$ok=static function($label,$v)use(&$pass,&$fail){echo($v?'PASS ':'FAIL ').$label."\n";$v?++$pass:++$fail;};
$deny=static function()use(&$network){++$network;return new WP_Error('fixture_no_network');};
$die=static function(){return static function($message,$title='',$args=array()){throw new RuntimeException('die:'.(int)($args['response']??403));};};
$redirect=static function($url){throw new RuntimeException('redirect:'.(string)$url);};
add_filter('pre_http_request',$deny,PHP_INT_MAX);add_filter('wp_die_handler',$die,PHP_INT_MAX);add_filter('wp_redirect',$redirect,PHP_INT_MIN);
$run=static function($handler,$method,$post,$get=array())use($P){$_SERVER['REQUEST_METHOD']=$method;$_POST=$post;$_GET=$get;$_REQUEST=array_merge($get,$post);try{$P::$handler();return 'returned';}catch(RuntimeException $e){return $e->getMessage();}};
$render=static function()use($P){ob_start();$P::render();return ob_get_clean();};
$handlers=array('handle_consent','handle_revoke','handle_disconnect','handle_connect','handle_retention','handle_clear_events','handle_local_downgrade','handle_check_plan');
try {
    wp_set_current_user(1);
    $secret=bin2hex(random_bytes(32));$site=TZSEM_AI_Pairing::site_id();
    $C::configure('https://fixture.example.test/ai',$site,$secret);
    $C::grant_consent(array('faq.read','customer.read'));
    update_option(TZSEM_AI_Services::OPTION,array('schema_version'=>1,'company_id'=>(int)TZSEM_Local_Business::id(),'state'=>'active','entitlements'=>array('assistant'),'expires_at'=>time()+600),false);
    update_option($C::EVENT_OPTION,array(array('at'=>time(),'feature'=>'assistant.turn','status'=>'ok','latency_ms'=>1)),false);
    $seed=$snapshot();
    $ok('real site administrator has both capabilities', $P && TZSEM_Paid_AI_Workspace::can_manage());
    wp_set_current_user($staff);
    $ok('real staff can use plugin but cannot manage site',current_user_can('tz_sem_access')&&!current_user_can('manage_options'));
    $reads=0;$read=static function($pre)use(&$reads){++$reads;return $pre;};
    foreach(array($C::OPTION,$C::SECRET_OPTION,$T::OPTION,$T::SECRET_OPTION,TZSEM_AI_Services::OPTION) as $k){add_filter('pre_option_'.$k,$read,PHP_INT_MAX);}
    $html=$render();
    foreach(array($C::OPTION,$C::SECRET_OPTION,$T::OPTION,$T::SECRET_OPTION,TZSEM_AI_Services::OPTION) as $k){remove_filter('pre_option_'.$k,$read,PHP_INT_MAX);}
    $ok('staff local Intelligence renders without hosted forms or credential-state reads',false!==strpos($html,'Smart Tasks')&&false===strpos($html,'Hosted AI consent')&&false===strpos($html,'Site ID for Titan Zero')&&false===strpos($html,'tzsem_ai_connector_')&&false===strpos($html,$secret)&&0===$reads);
    foreach($handlers as $h){
        $nonce=wp_create_nonce('handle_local_downgrade'===$h?$P::NONCE:$P::CONNECTOR_NONCE);
        $post=array('_wpnonce'=>$nonce,'scopes'=>array('faq.read'),'retention_days'=>'7','pairing_code'=>'FA5-TEST-PAIR-CODE-0123456789','switch_company'=>'1');
        $result=$run($h,'POST',$post);
        $ok('staff nonce cannot mutate '.$h,'die:403'===$result&&$seed===$snapshot());
        $restore($seed);
    }
    wp_set_current_user(1);
    foreach($handlers as $h){
        $nonce=wp_create_nonce('handle_local_downgrade'===$h?$P::NONCE:$P::CONNECTOR_NONCE);
        foreach(array('GET','query-only','array-nonce','wrong-nonce') as $mode){
            $post=array('scopes'=>array('faq.read'),'retention_days'=>'7','pairing_code'=>'FA5-TEST-PAIR-CODE-0123456789');
            if('query-only'!==$mode){$post['_wpnonce']='array-nonce'===$mode?array($nonce):('wrong-nonce'===$mode?'invalid':$nonce);}
            $result=$run($h,'GET'===$mode?'GET':'POST',$post,array('_wpnonce'=>$nonce));
            $ok('owner '.$mode.' denied '.$h,('GET'===$mode?'die:405':'die:403')===$result&&$seed===$snapshot());
            $restore($seed);
        }
    }
    $nonce=wp_create_nonce($P::CONNECTOR_NONCE);
    $html=$render();
    $ok('owner still sees consent, disconnect and local controls',false!==strpos($html,'value="tzsem_ai_connector_consent"')&&false!==strpos($html,'value="tzsem_ai_connector_disconnect"')&&false===strpos($html,$secret));
    $r=$run('handle_consent','POST',array('_wpnonce'=>$nonce,'scopes'=>array('faq.read')));
    $ok('owner explicit consent applies only selected scope',0===strpos($r,'redirect:')&&$C::status()['consent']&&array('faq.read')===$C::status()['scopes']);
    $r=$run('handle_retention','POST',array('_wpnonce'=>$nonce,'retention_days'=>'7'));
    $ok('owner sets event retention',0===strpos($r,'redirect:')&&7===$C::retention_days());
    $r=$run('handle_clear_events','POST',array('_wpnonce'=>$nonce));
    $ok('owner clears event log',0===strpos($r,'redirect:')&&array()===$C::events());
    $r=$run('handle_revoke','POST',array('_wpnonce'=>$nonce));
    $ok('owner revokes consent',0===strpos($r,'redirect:')&&!$C::status()['consent']);
    $restore($seed);
    $r=$run('handle_local_downgrade','POST',array('_wpnonce'=>wp_create_nonce($P::NONCE)));
    $ok('owner local Free downgrade revokes consent without clearing pairing credential',0===strpos($r,'redirect:')&&!$C::status()['consent']&&$C::status()['secret_set']&&false===get_option(TZSEM_AI_Services::OPTION,false));
    $restore($seed);
    $r=$run('handle_disconnect','POST',array('_wpnonce'=>$nonce));
    $ok('owner explicit disconnect clears local credential and consent',0===strpos($r,'redirect:')&&!$C::status()['secret_set']&&!$C::status()['consent']);
    $ok('all denied actions and successful local owner controls made zero external requests',0===$network);
} finally {
    $restore($original);wp_set_current_user($prior_user);wp_delete_user($staff);$_POST=$old_post;$_GET=$old_get;$_REQUEST=$old_request;
    if(null===$old_method){unset($_SERVER['REQUEST_METHOD']);}else{$_SERVER['REQUEST_METHOD']=$old_method;}
    remove_filter('pre_http_request',$deny,PHP_INT_MAX);remove_filter('wp_die_handler',$die,PHP_INT_MAX);remove_filter('wp_redirect',$redirect,PHP_INT_MIN);
}
echo "Summary (hosted-connector-owner-wp): $pass passed, $fail failed\n";exit($fail?1:0);
