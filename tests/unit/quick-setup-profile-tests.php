<?php
/** Actual local Smart Setup finish, fake WP/pack storage; no network or real data. */
define('ABSPATH',__DIR__);
function add_action(){}
function sanitize_text_field($v){return trim(strip_tags((string)$v));}
function sanitize_key($v){return strtolower(preg_replace('/[^A-Za-z0-9_-]/','',(string)$v));}
function esc_html__($v,$d){return $v;}
function __($v,$d){return $v;}
function wp_json_encode($v){return json_encode($v);}
function wp_unslash($v){return $v;}
function wp_safe_redirect($url){throw new RuntimeException($url);}
function add_query_arg($args,$url){return $url.'?'.http_build_query($args);}
function admin_url($p){return '/wp-admin/'.$p;}
function is_wp_error($v){return $v instanceof FakeError;}
final class FakeError{function get_error_message(){return 'synthetic pack failure';}}
final class TZSEM_Scoped_Store{
 public static $data=array(),$drift=false,$writes=0;
 public static function get($k,$d=array()){if(self::$drift&&'tz_sem_business_profile'===$k){$x=self::$data[$k]??array();$x['services']='Changed after committed write';return $x;}return self::$data[$k]??$d;}
 public static function update($k,$v){++self::$writes;self::$data[$k]=$v;return true;}
}
final class FakePackContext{
 public function read($k,$d){return TZSEM_Scoped_Store::$data[$k]??$d;}
 public function write($k,$v){TZSEM_Scoped_Store::update($k,$v);}
}
final class TZSEM_Pack_Mutation{
 public static $fail=false;
 public static function run($o,$i,$fn){return self::$fail?new FakeError():$fn(new FakePackContext);}
 public static function error(){return new FakeError;}
}
final class TZSEM_Vertical_Packs{const VARS_OPTION='vars';public static function default_vars(){return array('service_area'=>'');}}
final class TZSEM_Booking_Page{public static function is_valid_calendar($id){return in_array($id,array(0,7),true);}}
final class TZSEM_Intake_Mode{public static $written=array();public static function set_for_form($id,$mode){self::$written[]=array($id,$mode);return true;}public static function set_default($mode){self::$written[]=array(0,$mode);return true;}}
require __DIR__.'/../../titan-zero-scheduling-enquiries-manager/addons/core/onboarding.addon.php';
$pass=$fail=0;function ck($x,$label){global $pass,$fail;if($x){++$pass;echo "PASS $label\n";}else{++$fail;echo "FAIL $label\n";}}
function scenario($old,$names,$mode='request',$drift=false,$stale=false,$packfail=false,$calendar=7){
 $draft=array('name'=>'Synthetic business','vertical'=>'other','area'=>'Synthetic area','services'=>$names,'hours'=>'','calendar'=>$calendar,'mode'=>$mode,'reviewed'=>true);
 TZSEM_Scoped_Store::$data=array(TZSEM_Onboarding::QUICK_DRAFT=>$draft,'tz_sem_business_profile'=>array('name'=>'Previous', 'area'=>'Previous area','services'=>$old,'sentinel'=>'keep'));
 TZSEM_Scoped_Store::$writes=0;TZSEM_Scoped_Store::$drift=$drift;TZSEM_Pack_Mutation::$fail=$packfail;TZSEM_Intake_Mode::$written=array();
 $_POST=array('revision'=>$stale?'invalid':hash('sha256',wp_json_encode($draft)));
 $r=new ReflectionMethod('TZSEM_Onboarding','handle_quick');$r->setAccessible(true);
 $go='unexpected';try{$r->invoke(new TZSEM_Onboarding,'quick_finish',array());}catch(RuntimeException$e){parse_str(parse_url($e->getMessage(),PHP_URL_QUERY)??'', $go);}
 return array('redirect'=>$go,'profile'=>TZSEM_Scoped_Store::$data['tz_sem_business_profile'],'draft'=>TZSEM_Scoped_Store::$data[TZSEM_Onboarding::QUICK_DRAFT],'intake'=>TZSEM_Intake_Mode::$written,'writes'=>TZSEM_Scoped_Store::$writes);
}
function saved($r){return 'quick-launch'===($r['redirect']['step']??null)&&empty($r['redirect']['error'])&&!empty($r['draft']['saved'])&&array(array(7,'request'))===$r['intake'];}
$r=scenario('',array('New service'));ck(saved($r)&&'New service'===$r['profile']['services'],'fresh setup completes and saves selected calendar mode');
$r=scenario('Existing A, Existing B',array('New service'));ck(saved($r)&&'Existing A, Existing B, New service'===$r['profile']['services']&&'keep'===$r['profile']['sentinel'],'existing service names retained while new reviewed suggestion saves and launch completes');
$r=scenario('Existing A, Existing B',array('Existing B','Existing A'));ck(saved($r)&&'Existing A, Existing B'===$r['profile']['services'],'review reordering does not falsely fail exact committed readback');
$r=scenario('Existing A, Existing B',array());ck(saved($r)&&'Existing A, Existing B'===$r['profile']['services'],'discarding all suggested names preserves existing profile and completes local mode');
$r=scenario('Existing A',array('New service'),'request',true);ck(!empty($r['redirect']['error'])&&empty($r['draft']['saved'])&&array()===$r['intake'],'changed readback after commit still fails closed before intake');
$r=scenario('Existing A',array('New service'),'request',false,true);ck(!empty($r['redirect']['error'])&&0===$r['writes']&&array()===$r['intake'],'stale draft revision still refuses before any write');
$r=scenario('Existing A',array('New service'),'request',false,false,true);ck(!empty($r['redirect']['error'])&&0===$r['writes']&&array()===$r['intake'],'atomic pack failure still refuses before intake');
$r=scenario('Existing A',array('New service'),'request',false,false,false,999);ck('quick-review'===($r['redirect']['step']??null)&&0===$r['writes'],'missing calendar remains refused before any write');
echo "Summary quick setup profile: $pass passed, $fail failed\n";exit($fail?1:0);
