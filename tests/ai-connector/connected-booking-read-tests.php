<?php
/** Signed read contract regression; actual network is substituted. */
define('ABSPATH',__DIR__);
$options=array(); $mode='ok'; $requests=0;
function get_option($name,$default=false){global $options;return $options[$name]??$default;}
function wp_json_encode($value){return json_encode($value);}
function is_wp_error($value){return false;}
function wp_remote_retrieve_response_code($value){return $value['status'];}
function wp_remote_retrieve_body($value){return $value['body'];}
function wp_remote_retrieve_header($value,$key){return $value['headers'][$key]??'';}
function check($value,$label){if(!$value){fwrite(STDERR,"FAIL: $label\n");exit(1);}echo "PASS $label\n";}
function wp_safe_remote_post($url,$args){global $options,$mode,$requests,$company,$calendar,$service;$requests++;
 $p=json_decode($args['body'],true); $h=$args['headers'];$key=$options[TZSEM_Central_Tenant::SECRET_OPTION];
 if(0!==strpos($url,'https://titanzero.pro/api/tzfd/v1/')||$args['redirection']!==0||$args['sslverify']!==true||$h['X-TZFD-Signature']!==TZSEM_Central_Tenant::sign($key,$h['X-TZFD-Timestamp'],$h['X-TZFD-Nonce'],$args['body'])){exit(2);}
 if($mode==='offline'){return array('status'=>503);}
 $result=array('contract'=>$p['contract'],'site'=>$p['site'],'company_uuid'=>$mode==='foreign'?'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa':$company);
 if($p['contract']===TZSEM_Connected_Booking_Read::CATALOGUE){$result+=array('calendars'=>array(array('id'=>$calendar,'name'=>'Cleaning','timezone'=>'UTC')),'services'=>array(array('id'=>$service,'name'=>'Clean','duration_minutes'=>60)));}
 else{$result+=array('calendar_id'=>$p['calendar_id'],'service_id'=>$p['service_id'],'timezone'=>'UTC','from'=>$p['from'],'to'=>$p['to'],'duration_minutes'=>$mode==='native_drift'?90:60,'slots'=>array(array('start'=>'2027-02-02T10:00:00.000Z','end'=>$mode==='native_drift'?'2027-02-02T11:30:00.000Z':($mode==='bad_slot'?'2027-02-02T10:30:00.000Z':'2027-02-02T11:00:00.000Z'))));}
 $raw=json_encode($result); $ts=(string)time();$nonce=$h['X-TZFD-Nonce'];
 return array('status'=>200,'body'=>$raw,'headers'=>array('x-tzfd-contract'=>$p['contract'],'x-tzfd-timestamp'=>$ts,'x-tzfd-nonce'=>$mode==='wrong_nonce'?str_repeat('a',32):$nonce,'x-tzfd-signature'=>$mode==='tamper'?'bad':TZSEM_Central_Tenant::sign($key,$ts,$nonce,$raw)));
}
require_once __DIR__.'/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-connected-booking-read.php';
$company='11111111-1111-4111-8111-111111111111';$calendar='22222222-2222-4222-8222-222222222222';$service='33333333-3333-4333-8333-333333333333';
$options[TZSEM_AI_Pairing::SITE_OPTION]='site-a';
$options[TZSEM_Central_Tenant::OPTION]=array('v'=>1,'site_id'=>'site-a','company_uuid'=>$company,'expires_at'=>time()+3600,'operations'=>array('hosted.request'),'pairing_origin'=>'https://titanzero.pro');
$options[TZSEM_Central_Tenant::SECRET_OPTION]=str_repeat('b',64);
$map=array('company_uuid'=>$company,'calendar_id'=>$calendar,'services'=>array('local-a'=>$service),'timezone'=>'UTC');
$available=fn()=>TZSEM_Connected_Booking_Read::availability($map,'local-a','2027-02-02T09:00:00.000Z','2027-02-02T12:00:00.000Z',60);
check(TZSEM_Connected_Booking_Read::catalogue()['calendars'][0]['id']===$calendar,'verified catalogue');
check(count($available())===1,'verified native free slot');
$mode='native_drift';check($available()===false,'same-ID signed native 90-minute drift refused for reviewed 60-minute service');$mode='ok';
foreach(array('offline','foreign','wrong_nonce','tamper') as $mode){check(TZSEM_Connected_Booking_Read::catalogue()===false,"catalogue refuses $mode");check($available()===false,"availability refuses $mode");}
$mode='bad_slot';check($available()===false,'reject signed wrong duration');
$mode='ok'; check(TZSEM_Connected_Booking_Read::public_day($map,'local-a','2027-02-02',60)===array(array('start'=>'10:00','end'=>'11:00')),'public day returns only local clock free slots');
$before=$requests;check(TZSEM_Connected_Booking_Read::public_day($map,'local-a','2027-02-30',60)===false&&$requests===$before,'invalid date has no egress');check(TZSEM_Connected_Booking_Read::availability($map,'not-mapped','2027-02-02T09:00:00.000Z','2027-02-02T12:00:00.000Z',60)===false&&$requests===$before,'unmapped service sends no request');
foreach(array(null,'60',4,481) as $unknown){check(TZSEM_Connected_Booking_Read::availability($map,'local-a','2027-02-02T09:00:00.000Z','2027-02-02T12:00:00.000Z',$unknown)===false&&$requests===$before,'missing/invalid reviewed duration no request');}
unset($options[TZSEM_Central_Tenant::OPTION]['pairing_origin']);check(TZSEM_Connected_Booking_Read::catalogue()===false&&$requests===$before,'legacy unpinned pairing sends no request');
$options[TZSEM_Central_Tenant::OPTION]['pairing_origin']='https://staging.example';check(TZSEM_Connected_Booking_Read::catalogue()===false&&$requests===$before,'custom origin credential sends no request');
unset($options[TZSEM_Central_Tenant::OPTION]);check(TZSEM_Connected_Booking_Read::catalogue()===false&&$requests===$before,'disconnect never sends request');
echo "PASS connected booking read tests\n";
