<?php
/** Source-only setup/legacy selection regression: actual onboarding class and loader, fake local stores only. */
define('ABSPATH',__DIR__);
function add_action(){}
function sanitize_text_field($v){return trim(strip_tags((string)$v));}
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
 public static $data=array();
 public static function update($k,$v){self::$data[$k]=$v;return true;}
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
ck(strpos($on,'name="missed_call_on"')===false&&strpos($on,'name="sms_url"')===false&&strpos($on,'name="sms_auth_value"')===false,'ordinary detailed wizard no gateway controls');
ck(strpos($on,"save_global_settings( 'missed_call'")===false&&strpos($on,'TZSEM_Signed_Request::new_secret()')===false,'ordinary wizard has no gateway writes or secret generation');
ck(strpos($on,"rest_url( 'titan-zero-scheduling-enquiries-manager/v1/missed-call' )")===false,'done wizard no webhook endpoint');
ck(substr_count($ad,'TZSEM_Addon_Loader::selection_allowed( $tzsem_local_id,')===3,'POST guard plus both catalogue/setting display gates');
ck(strpos($header,'Description: Local bookings, enquiries, customer records, calendars and Smart Tasks for cleaning businesses.')!==false,'public header accurately local cleaning scope');
ck(strpos($readme,'New installations do not offer missed-call automation.')!==false&&strpos($readme,'Existing legacy local SMS gateway and phone-system integration')!==false,'readme describes new exclusion and retained legacy integration');
echo "Summary (legacy-gateway-containment): $pass passed, $fail failed\n";exit($fail?1:0);
