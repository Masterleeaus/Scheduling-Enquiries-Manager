<?php
/** Source-only setup/legacy selection regression: actual onboarding class and loader, fake local stores only. */
define('ABSPATH',__DIR__);
function add_action(){}
function sanitize_text_field($v){return is_scalar($v)?trim(strip_tags((string)$v)):'';}
function wp_unslash($v){return is_array($v)?array_map('wp_unslash',$v):(is_string($v)?stripslashes($v):$v);}
function is_admin(){return true;}
function is_user_logged_in(){return $GLOBALS['fixture_logged'];}
function current_user_can($cap){return 'tz_sem_access'===$cap&&$GLOBALS['fixture_cap'];}
function wp_verify_nonce($nonce,$action){return 'synthetic-valid'===$nonce&&'tz_sem_actions_list'===$action;}
function esc_html__($text,$domain){return $text;}
function wp_die($message,$title='',$args=array()){throw new RuntimeException('fixture rejection',(int)($args['response']??500));}
function is_wp_error($v){return false;}
final class FakePackContext{
 public $data=array();
 function read($k,$d){return $this->data[$k]??$d;}
 function write($k,$v){$this->data[$k]=$v;}
}
final class TZSEM_Pack_Mutation {
 public static $ctx;
 public static function run($a,$b,$callback){return $callback(self::$ctx);}
}
final class TZSEM_Vertical_Packs {
 const VARS_OPTION='vars';
 public static function default_vars(){return array('service_area'=>'');}
}
final class TZSEM_Scoped_Store {
 public static $data=array(),$reads=0,$writes=0,$company=1,$write_ok=true;
 public static function get($k,$d){++self::$reads;return self::$data[$k]??$d;}
 public static function company_id(){return self::$company;}
 public static function update($k,$v){++self::$writes;if(!self::$write_ok)return false;self::$data[$k]=$v;return true;}
}
final class TZSEM_MissedCall {
 public static function defaults(){return array('inbound_secret'=>'','sms_url'=>'','sms_auth_header'=>'Authorization','sms_auth_value'=>'','booking_url'=>'','message'=>'synthetic');}
 public static function settings_error($s){return '';}
}
final class TZSEM_Addon_Support{
 public static $stored=array(),$writes=0;
 public static function global_settings($k,$defaults){return array_merge($defaults,self::$stored);}
 public static function save_global_settings($k,$defaults,$new){++self::$writes;self::$stored=$new;return true;}
}
$root=__DIR__.'/../../titan-zero-scheduling-enquiries-manager/';
require $root.'includes/class-tzsem-addon-loader.php';
require $root.'addons/core/onboarding.addon.php';
TZSEM_Pack_Mutation::$ctx=new FakePackContext();
$pass=$fail=0;
function ck($yes,$label){global $pass,$fail;if($yes){++$pass;echo "PASS $label\n";}else{++$fail;echo "FAIL $label\n";}}
$missed='tzsem-MissedCall';$reminder='tzsem-Reminder';$onboarding='tzsem-Onboarding';
ck(TZSEM_Addon_Loader::preserve_compatibility_selections(array(),array($missed,$reminder))===array($reminder),'fresh cannot add legacy gateway via selection helper');
ck(TZSEM_Addon_Loader::preserve_compatibility_selections(array($missed,$reminder),array($missed,$onboarding))===array($missed,$onboarding),'active upgraded gateway survives unrelated selected changes');
ck(TZSEM_Addon_Loader::preserve_compatibility_selections(array($missed,$reminder),array($reminder))===array($reminder),'upgraded gateway may explicitly disable');
ck(TZSEM_Addon_Loader::preserve_compatibility_selections(array($reminder),array($reminder,$missed))===array($reminder),'disabled gateway cannot be newly reenabled');
ck(method_exists('TZSEM_Addon_Loader','selection_allowed')&&!TZSEM_Addon_Loader::selection_allowed($missed,array())&&TZSEM_Addon_Loader::selection_allowed($missed,array($missed))&&TZSEM_Addon_Loader::selection_allowed($reminder,array()),'selection helper differentiates fresh and upgraded');
$forged=array('business_name'=>'Synthetic cleaning','service_area'=>'Local area','missed_call_on'=>'1','sms_url'=>'https://example.test/gateway','sms_auth_header'=>'Authorization','sms_auth_value'=>'synthetic-key','booking_url'=>'https://example.test/booking');
$clean=array('business_name'=>'Synthetic cleaning','service_area'=>'Local area','booking_url'=>'https://example.test/booking');
ck(method_exists('TZSEM_Onboarding','booking_only_details')&&TZSEM_Onboarding::booking_only_details($forged)===$clean,'draft strips only legacy fields and preserves local data');
$services=array(array('name'=>'Synthetic service'));
TZSEM_Addon_Support::$stored=array();
$err=TZSEM_Onboarding::apply_details($forged,$services,'synthetic-inbound');
ck($err===''&&TZSEM_Addon_Support::$writes===0&&TZSEM_Addon_Support::$stored===array(),'fresh forged setup fields cannot configure gateway');
ck(TZSEM_Pack_Mutation::$ctx->data['tz_sem_business_profile']['name']==='Synthetic cleaning'&&TZSEM_Pack_Mutation::$ctx->data['tz_sem_business_profile']['services']==='Synthetic service','local pack details remain applied');
$old=array('inbound_secret'=>'old-legacy-secret','sms_url'=>'https://example.test/old-gateway','sms_auth_value'=>'old-key','history'=>'synthetic retained record');
TZSEM_Addon_Support::$stored=$old;TZSEM_Addon_Support::$writes=0;
$err=TZSEM_Onboarding::apply_details($forged,$services,'replacement-secret');
ck($err===''&&TZSEM_Addon_Support::$writes===0&&TZSEM_Addon_Support::$stored===$old,'upgraded gateway settings/history untouched even forged setup');
$on=file_get_contents($root.'addons/core/onboarding.addon.php');
$ad=file_get_contents($root.'tzsem-addons.inc.php');
$header=file_get_contents($root.'titan-zero-scheduling-enquiries-manager.php');
$readme=file_get_contents($root.'readme.txt');
$help=file_get_contents($root.'tzsem-help.inc.php');
ck(strpos($on,'name="missed_call_on"')===false&&strpos($on,'name="sms_url"')===false&&strpos($on,'name="sms_auth_value"')===false,'ordinary detailed wizard no gateway controls');
ck(strpos($on,"save_global_settings( 'missed_call'")===false&&strpos($on,'TZSEM_Signed_Request::new_secret()')===false,'ordinary wizard has no gateway writes or secret generation');
ck(strpos($on,"rest_url( 'titan-zero-scheduling-enquiries-manager/v1/missed-call' )")===false,'done wizard no webhook endpoint');
$loader=file_get_contents($root.'includes/class-tzsem-addon-loader.php');
$menu=file_get_contents($root.'includes/class-tzsem-admin-menu.php');
ck(substr_count($ad,'TZSEM_Addon_Loader::selection_allowed( $tzsem_local_id,')===2&&substr_count($loader,'TZSEM_Addon_Loader::selection_allowed( $tzsem_local_id,')===1&&strpos($ad,'TZSEM_Scoped_Store::update( \'tz_sem_addons_active_list\'')===false&&strpos($ad,'TZSEM_Addon_Loader::selection_saved()')!==false,'one pre-render POST guard plus both display gates, no selection mutation in renderer');
ck(strpos($menu,"$".'addons_hook = add_submenu_page( self::PARENT,')!==false&&strpos($menu,"add_action( 'load-' . ".'$addons_hook'.", array( 'TZSEM_Addon_Loader', 'handle_selection_request' ) )")!==false,'actual canonical Add-ons load hook registers before admin rendering');
ck(strpos($header,'Description: Local bookings, enquiries, customer records, calendars and Smart Tasks for cleaning businesses.')!==false,'public header accurately local cleaning scope');
ck(strpos($readme,'New installations do not offer missed-call automation.')!==false&&strpos($readme,'Existing legacy local SMS gateway and phone-system integration')!==false,'readme describes new exclusion and retained legacy integration');
ck(strpos($readme,'Existing enabled legacy local SMS gateways only; no new activation')!==false,'public main features accurately disclose legacy-only SMS gateway');
ck(strpos($help,'New activation or re-enabling is not offered.')!==false&&strpos($help,'when you turn this on')===false&&strpos($help,'Legacy missed-call settings are available only while already enabled.')!==false,'help documents existing enabled legacy gateway only');
ck(strpos($ad,'Local add-ons do not require a subscription.')!==false&&strpos($ad,'Add-on availability depends on your plan and connected services.')===false,'local add-ons copy never implies paid lock');

// Exercise actual pre-render handler with synthetic requests; no WordPress or remote calls.
$dashboard='tzsem-DashboardWidget';
$tzsem_addons_objs_list[$dashboard]=(object)array('category'=>' Included');
$tzsem_addons_objs_list[$reminder]=(object)array('category'=>' Included');
$tzsem_addons_objs_list[$missed]=(object)array('category'=>' Legacy');
$tzsem_addons_objs_list[$onboarding]=(object)array('category'=>' Setup');
function selection_case($before,$post,$get=array(),$method='POST',$cap=true,$logged=true,$company=1,$write_ok=true){
 $GLOBALS['fixture_cap']=$cap;$GLOBALS['fixture_logged']=$logged;
 TZSEM_Scoped_Store::$company=$company;TZSEM_Scoped_Store::$write_ok=$write_ok;
 TZSEM_Scoped_Store::$data['tz_sem_addons_active_list']=$before;
 TZSEM_Scoped_Store::$reads=TZSEM_Scoped_Store::$writes=0;
 $_POST=$post;$_GET=$get;$_SERVER['REQUEST_METHOD']=$method;unset($_SERVER['CONTENT_LENGTH']);
 if(!method_exists('TZSEM_Addon_Loader','handle_selection_request'))return array(599,$before,0,0,false);
 $property=new ReflectionProperty('TZSEM_Addon_Loader','selection_saved');$property->setAccessible(true);$property->setValue(null,false);
 try{TZSEM_Addon_Loader::handle_selection_request();$status=200;}catch(RuntimeException $e){$status=$e->getCode();}
 return array($status,TZSEM_Scoped_Store::$data['tz_sem_addons_active_list'],TZSEM_Scoped_Store::$reads,TZSEM_Scoped_Store::$writes,TZSEM_Addon_Loader::selection_saved());
}
function selection_post($ids,$nonce='synthetic-valid'){return array('tzsem_action'=>'save_addons','anonce'=>$nonce,'tz_sem_addons_active_list'=>$ids);}
$fresh=array($onboarding,$dashboard);$legacy=array($onboarding,$dashboard,$missed);$canonical=array($dashboard,$reminder,$missed,$onboarding);$off=array($dashboard,$reminder,$onboarding);
ck(selection_case($fresh,array(),array('b'=>'1'),'GET')===array(405,$fresh,0,0,false),'pre-render GET denied without reading or writing scope');
ck(selection_case($fresh,selection_post(array($missed),'invalid'))===array(403,$fresh,0,0,false),'pre-render bad nonce denied before scope read/write');
ck(selection_case($fresh,selection_post(array($missed)),array(),'POST',false)===array(403,$fresh,0,0,false),'pre-render missing capability denied before scope read/write');
ck(selection_case($fresh,selection_post(array($missed)),array(),'POST',true,false)===array(403,$fresh,0,0,false),'pre-render missing login denied before scope read/write');
ck(selection_case($fresh,selection_post(array($missed)),array(),'POST',true,true,0)===array(403,$fresh,0,0,false),'pre-render missing company denied before scope read/write');
ck(selection_case($fresh,selection_post($missed))===array(400,$fresh,0,0,false),'pre-render malformed selection denied before scope read/write');
ck(selection_case($fresh,selection_post(array('unknown')))===array(400,$fresh,1,0,false),'pre-render unknown manifest ID denied before write');
ck(selection_case($fresh,selection_post(array_merge($fresh,array($missed))))===array(403,$fresh,1,0,false),'pre-render fresh legacy forged activation denied before write');
ck(selection_case($legacy,selection_post(array_merge($legacy,array($reminder))))===array(200,$canonical,2,1,true),'pre-render valid unsorted legacy save preserves active gateway and canonical order');
ck(selection_case($canonical,selection_post($canonical),array(),'POST',true,true,1,false)===array(200,$canonical,3,1,true),'pre-render persisted no-op remains successful');
ck(selection_case($canonical,selection_post($off))===array(200,$off,2,1,true),'pre-render explicit legacy disable persists only remaining add-ons');
ck(selection_case($off,selection_post(array_merge($off,array($missed))))===array(403,$off,1,0,false),'pre-render disabled legacy reactivation denied without write');
ck(selection_case($legacy,array('tz_sem_save_missed_call'=>'1'))===array(200,$legacy,0,0,false),'other add-on setting form remains delegated to its existing handler');
ck(selection_case($legacy,selection_post($off),array(),'POST',true,true,1,false)===array(500,$legacy,2,1,false),'pre-render failed persistence cannot report success');

echo "Summary (legacy-gateway-containment): $pass passed, $fail failed\n";exit($fail?1:0);
