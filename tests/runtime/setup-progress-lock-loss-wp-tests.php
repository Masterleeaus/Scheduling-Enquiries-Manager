<?php
/** Actual disposable WP, two database connections. A stale renderer that loses its mutex must not recreate cleared history. */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'DB_NAME' ) ||
    ! preg_match( '/^(?:tzsem_rt_[A-Za-z0-9_]+|wp_fd_ci)$/D', DB_NAME ) || ! defined( 'DB_HOST' ) ||
    ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?$/D', DB_HOST ) ||
    ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
    echo "FAIL setup-progress lock loss requires disposable loopback WP-CLI\n"; exit( 1 );
}
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-setup-page.php';
global $wpdb;
$first=$wpdb;$second=null;$user_before=get_current_user_id();$before_super=array($_POST,$_GET,$_REQUEST,$_SERVER['REQUEST_METHOD']??null);
$C='TZSEM_Setup_Checklist';$missing=new stdClass();$before=array();
foreach(array($C::CONSENT_OPTION,$C::PROGRESS_OPTION,$C::MANUAL_OPTION) as $name){$before[$name]=get_option($name,$missing);}
$checks=0;$fails=0;$network=0;$mail=0;$lost=false;$fired=false;$clear='not run';
$ok=static function($label,$val)use(&$checks,&$fails){echo($val?'PASS ':'FAIL ').$label."\n";$val?++$checks:++$fails;};
$redirect=static function($url){throw new RuntimeException('redirect:'.(string)$url);};
$deny=static function()use(&$network){++$network;return new WP_Error('fixture_no_network');};
$deny_mail=static function()use(&$mail){++$mail;return false;};
$die=static function(){return static function($message,$title='',$args=array()){throw new RuntimeException('die:'.(int)($args['response']??403));};};
$hook=null;$raw=static function($db,$key){return $db->get_var($db->prepare('SELECT option_value FROM %i WHERE option_name=%s',$db->options,$key));};
add_filter('wp_redirect',$redirect,PHP_INT_MIN);add_filter('wp_die_handler',$die,PHP_INT_MAX);add_filter('pre_http_request',$deny,PHP_INT_MAX);add_filter('pre_wp_mail',$deny_mail,PHP_INT_MAX);
try {
    wp_set_current_user(1);update_option($C::CONSENT_OPTION,'1',false);delete_option($C::PROGRESS_OPTION);update_option($C::MANUAL_OPTION,array('hours'=>true),false);
    $second=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);$second->set_prefix($first->base_prefix);$second->set_blog_id(get_current_blog_id());
    $ok('fixture independent connections and exactly same site options table', $first->options===$second->options && (string)$first->get_var('SELECT CONNECTION_ID()')!==(string)$second->get_var('SELECT CONNECTION_ID()'));
    $name=TZSEM_Capacity_Lock::name($first,get_current_blog_id(),'setup-progress');
    $hook=static function($query)use(&$hook,&$fired,&$lost,&$clear,$first,$second,$name,$C){
        if(false===strpos($query,'INSERT INTO')||false===strpos($query,'IS_USED_LOCK(')||false===strpos($query,"'".$C::PROGRESS_OPTION."'")){return $query;}
        remove_filter('query',$hook,PHP_INT_MAX);$fired=true;
        // A simulated lost connection drops its named lock; the actual SQL is still attempted afterwards.
        $lost='1'===(string)$first->get_var($first->prepare('SELECT RELEASE_LOCK(%s)',$name));
        global $wpdb;$wpdb=$second;
        try {$_SERVER['REQUEST_METHOD']='POST';$_POST=array('_wpnonce'=>wp_create_nonce('tzsem_setup_consent'),'progress'=>'clear');$_GET=array();$_REQUEST=$_POST;
            try {TZSEM_Setup_Page::handle_consent();$clear='returned';}catch(RuntimeException $e){$clear=$e->getMessage();}
        } finally {$wpdb=$first;}
        return $query;
    };
    add_filter('query',$hook,PHP_INT_MAX);
    ob_start();TZSEM_Setup_Page::render();$html=ob_get_clean();
    $ok('actual stale renderer lost lock before its guarded INSERT', $fired&&$lost);
    $ok('independent real administrator clear completed while stale renderer paused',false!==strpos($clear,'progress_cleared'));
    $ok('stale original SQL did not recreate history or re-enable consent',null===$raw($first,$C::PROGRESS_OPTION)&&'0'===$raw($first,$C::CONSENT_OPTION));
    $ok('stale renderer does not claim success or show measures',false!==strpos($html,'Current progress records could not be verified')&&false===strpos($html,'Setup measures for this site'));
    $ok('no HTTP or mail attempts',0===$network&&0===$mail);
} finally {
    if(null!==$hook)remove_filter('query',$hook,PHP_INT_MAX);
    remove_filter('wp_redirect',$redirect,PHP_INT_MIN);remove_filter('wp_die_handler',$die,PHP_INT_MAX);remove_filter('pre_http_request',$deny,PHP_INT_MAX);remove_filter('pre_wp_mail',$deny_mail,PHP_INT_MAX);
    $wpdb=$first;
    foreach($before as $key=>$value){if($value===$missing)delete_option($key);else update_option($key,$value,false);}
    list($_POST,$_GET,$_REQUEST,$method)=$before_super;if(null===$method)unset($_SERVER['REQUEST_METHOD']);else $_SERVER['REQUEST_METHOD']=$method;wp_set_current_user($user_before);
    if(is_object($second))$second->close();
}
echo 'Summary (setup-progress-lock-loss-wp): '.$checks.' passed, '.$fails." failed\n";exit($fails?1:0);
