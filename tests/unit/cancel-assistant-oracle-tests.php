<?php
/** Offline public cancel-assistant privacy regression. Actual API, token and tenant resolver; synthetic DB only. */
define('ABSPATH',__DIR__);
function absint($v){return abs((int)$v);}
function wp_salt($scheme){if($scheme!=='auth')throw new RuntimeException('salt');return 'synthetic-test-secret-not-real';}
function sanitize_email($v){return filter_var($v,FILTER_SANITIZE_EMAIL);}
function apply_filters($name,$value){return $value;}
final class Cancel_Test_DB {
 public $prefix='wp_',$last_error='',$bookings=array(),$owners=array(),$booking_reads=0,$owner_reads=0,$fail_booking=false,$fail_owner=false;
 public function prepare($sql,...$args){
  if(count($args)!==2||!is_int($args[1]))throw new RuntimeException('unsafe query');
  $table=$args[0]; if(!in_array($table,array('wp_tz_bookings','wp_tz_forms'),true))throw new RuntimeException('unexpected table');
  return str_replace(array('%i','%d'),array($table,(string)$args[1]),$sql);
 }
 public function get_row($sql){
  ++$this->booking_reads;
  if(!preg_match('/^SELECT id, formid, notifyto, posted_data, data FROM wp_tz_bookings WHERE id = ([1-9][0-9]*)$/D',$sql,$m))throw new RuntimeException('unexpected booking read');
  $this->last_error=$this->fail_booking?'synthetic booking error':'';
  if($this->fail_booking)return null;
  return $this->bookings[(int)$m[1]]??null;
 }
 public function get_var($sql){
  ++$this->owner_reads;
  if(!preg_match('/^SELECT company_id FROM wp_tz_forms WHERE id = ([1-9][0-9]*)$/D',$sql,$m))throw new RuntimeException('unexpected owner read');
  $this->last_error=$this->fail_owner?'synthetic owner error':'';
  if($this->fail_owner)return null;
  return $this->owners[(int)$m[1]]??null;
 }
}
final class Cancel_Test_Request {
 private $params,$method;
 public function __construct($params,$method='POST'){$this->params=$params;$this->method=$method;}
 public function get_params(){return $this->params;}
 public function get_method(){return $this->method;}
 public function get_body(){return http_build_query($this->params);}
 public function get_header($k){return '';}
}
$inc=__DIR__.'/../../titan-zero-scheduling-enquiries-manager/includes/';
require $inc.'class-tzsem-local-business.php';
require $inc.'class-tzsem-scoped-store.php';
require $inc.'class-tzsem-cancel-assistant-api.php';
$wpdb=new Cancel_Test_DB();
$wpdb->owners=array(10=>1,20=>2,30=>0);
function synth_row($id,$form,$email){return (object)array('id'=>$id,'formid'=>$form,'notifyto'=>$email,'posted_data'=>'synthetic-record-'.$id,'data'=>'synthetic-state');}
$wpdb->bookings=array(101=>synth_row(101,10,'own@example.test'),102=>synth_row(102,20,'foreign@example.test'),103=>synth_row(103,30,'unowned@example.test'),104=>synth_row(104,10,'other@example.test'));
$expires=time()+3600;
function token_for($row,$email,$expires,$version=null){return TZSEM_Customer_Cancellation::create_token($row->id,$email,wp_salt('auth'),$version??TZSEM_Customer_Cancellation::row_version($row),$expires);}
$own=$wpdb->bookings[101];$future=$expires;
$token=token_for($own,$own->notifyto,$future);
$foreign=$wpdb->bookings[102];$unknown=$wpdb->bookings[103];$other=$wpdb->bookings[104];
$base=array('message'=>'Please cancel my appointment','booking_id'=>999,'email'=>'guess@example.test','expires'=>(string)$future,'token'=>str_repeat('a',64));
function respond($overrides=array(),$message=null){global $base;$params=array_merge($base,$overrides);if($message!==null)$params['message']=$message;$r=new Cancel_Test_Request($params);if(!TZSEM_Cancel_Assistant_API::authorise($r))throw new RuntimeException('unexpected guard denial');return TZSEM_Cancel_Assistant_API::handle($r);}
$pass=$fail=0;
function check($yes,$label){global $pass,$fail;if($yes){++$pass;echo "PASS $label\n";}else{++$fail;echo "FAIL $label\n";}}
$missing=respond();check($missing['action']==='refuse' && strpos($missing['message'],'could not find')!==false,'missing generic refusal');
$past=time()-10;
$cases=array(
 'own wrong token'=>array('booking_id'=>101,'email'=>$own->notifyto),
 'own malformed token'=>array('booking_id'=>101,'email'=>$own->notifyto,'token'=>'malformed'),
 'own no token'=>array('booking_id'=>101,'email'=>$own->notifyto,'token'=>''),
 'own valid token wrong email'=>array('booking_id'=>101,'email'=>'wrong@example.test','token'=>$token),
 'correctly signed wrong recipient'=>array('booking_id'=>101,'email'=>'wrong@example.test','token'=>token_for($own,'wrong@example.test',$future)),
 'expired signed token'=>array('booking_id'=>101,'email'=>$own->notifyto,'expires'=>(string)$past,'token'=>token_for($own,$own->notifyto,$past)),
 'stale version signed token'=>array('booking_id'=>101,'email'=>$own->notifyto,'token'=>token_for($own,$own->notifyto,$future,str_repeat('b',64))),
 'token from other booking'=>array('booking_id'=>101,'email'=>$own->notifyto,'token'=>token_for($other,$other->notifyto,$future)),
 'foreign invalid token'=>array('booking_id'=>102,'email'=>$foreign->notifyto),
 'invalid owner invalid token'=>array('booking_id'=>103,'email'=>$unknown->notifyto),
 'missing booking valid other token'=>array('booking_id'=>999,'email'=>$own->notifyto,'token'=>$token),
 'zero booking id'=>array('booking_id'=>0,'email'=>$own->notifyto,'token'=>$token),
);
$before=$wpdb->owner_reads;
foreach($cases as $label=>$params){check(respond($params)===$missing,$label.' identical complete response');}
check($wpdb->owner_reads===$before,'unverified or missing booking never resolves form owner');
foreach(array('Please reschedule my booking','What are your hours?','Cancel and rebook') as $message){
 $empty=respond(array(),$message);
 check(respond(array('booking_id'=>101,'email'=>$own->notifyto),$message)===$empty,'unverified exists and missing identical for intent '.TZSEM_Cancel_Reschedule_Assistant::classify($message));
}
$valid=array('booking_id'=>101,'email'=>$own->notifyto,'token'=>$token);
$before=$wpdb->owner_reads;
check(respond($valid)['action']==='send_cancel_link','valid signed own cancel guidance retained');
check(respond($valid,'Please reschedule my booking')['action']==='send_reschedule_link','valid signed own reschedule guidance retained');
check(respond($valid,'What are your hours?')['action']==='handoff_to_staff','valid signed unrelated intent retains staff handoff');
check($wpdb->owner_reads===$before+3,'verified links resolve owner exactly once each');
$foreign_valid=array('booking_id'=>102,'email'=>$foreign->notifyto,'token'=>token_for($foreign,$foreign->notifyto,$future));
check(respond($foreign_valid)===$missing,'valid foreign link refused in actual standalone company context');
$unknown_valid=array('booking_id'=>103,'email'=>$unknown->notifyto,'token'=>token_for($unknown,$unknown->notifyto,$future));
check(respond($unknown_valid)===$missing,'valid link with unknown owner refused');
$wpdb->fail_owner=true;check(respond($valid)===$missing,'owner lookup error indistinguishable');$wpdb->fail_owner=false;
$wpdb->fail_booking=true;check(respond($valid)===$missing,'booking lookup error indistinguishable');$wpdb->fail_booking=false;
$old=$own->data;$own->data='changed-version';check(respond($valid)===$missing,'old token after actual row version change refused');$own->data=$old;
$encoded=json_encode(respond($valid));check(false===strpos($encoded,$own->notifyto)&&false===strpos($encoded,$token)&&false===strpos($encoded,$own->posted_data)&&!isset(respond($valid)['booking_id']),'valid response no personal data or secret fields');
check(!TZSEM_Cancel_Assistant_API::authorise(new Cancel_Test_Request($base,'GET')),'non-POST rejected');
check(!TZSEM_Cancel_Assistant_API::authorise(new Cancel_Test_Request(array_merge($base,array('message'=>str_repeat('a',3000))))),'oversized POST rejected');
echo "Summary (cancel-assistant-oracle): $pass passed, $fail failed\n";exit($fail?1:0);
