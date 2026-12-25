<?php
/** Signed read contract regression; actual network is substituted. */
define('ABSPATH',__DIR__);
$options=array(); $mode='ok'; $requests=0; $catalogue_override=null;
function get_option($name,$default=false){global $options;return $options[$name]??$default;}
function wp_json_encode($value){return json_encode($value);}
function is_wp_error($value){return false;}
function wp_remote_retrieve_response_code($value){return $value['status'];}
function wp_remote_retrieve_body($value){return $value['body'];}
function wp_remote_retrieve_header($value,$key){return $value['headers'][$key]??'';}
function check($value,$label){if(!$value){fwrite(STDERR,"FAIL: $label\n");exit(1);}echo "PASS $label\n";}
function wp_safe_remote_post($url,$args){global $options,$mode,$requests,$company,$calendar,$service,$catalogue_override;$requests++;
 $p=json_decode($args['body'],true); $h=$args['headers'];$key=$options[TZSEM_Central_Tenant::SECRET_OPTION];
 if(0!==strpos($url,'https://titanzero.pro/api/tzfd/v1/')||$args['redirection']!==0||$args['sslverify']!==true||$h['X-TZFD-Signature']!==TZSEM_Central_Tenant::sign($key,$h['X-TZFD-Timestamp'],$h['X-TZFD-Nonce'],$args['body'])){exit(2);}
 if($mode==='offline'){return array('status'=>503);}
 $result=array('contract'=>$p['contract'],'site'=>$p['site'],'company_uuid'=>$mode==='foreign'?'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa':$company);
 if($p['contract']===TZSEM_Connected_Booking_Read::CATALOGUE){$result+=($catalogue_override??array('calendars'=>array(array('id'=>$calendar,'name'=>'Cleaning','timezone'=>'UTC')),'services'=>array(array('id'=>$service,'name'=>'Clean','duration_minutes'=>60))));}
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

// Actual owner renderer with a fake signed catalogue and local DB. No live transport or data.
define('ARRAY_A','ARRAY_A');
$actor=17; $allowed=true; $mapping_writes=0;
function get_current_user_id(){global $actor;return $actor;}
function current_user_can($cap){global $allowed;return $allowed;}
function wp_salt($scheme){return 'synthetic-nonce-key-only';}
function wp_die($msg,$title='',$args=array()){throw new RuntimeException('denied');}
function wp_unslash($v){return $v;}
function sanitize_text_field($v){return is_scalar($v)?trim((string)$v):'';}
function absint($v){return abs((int)$v);}
function esc_html($v){return htmlspecialchars((string)$v,ENT_QUOTES);}
function esc_attr($v){return esc_html($v);}
function esc_html__($v,$domain){return esc_html($v);}
function __($v,$domain){return $v;}
function selected($a,$b,$echo){return $a===$b?'selected="selected"':'';}
function submit_button($text,$kind='',$name='',$wrap=true){echo '<button name="'.esc_attr($name).'">'.esc_html($text).'</button>';}
function wp_nonce_field($action){echo '<input type="hidden" name="_wpnonce" value="fixture">';}
function check_admin_referer($action){if(($_POST['_wpnonce']??null)!=='fixture')throw new RuntimeException('nonce');}
function map_deep($value,$fn){return is_array($value)?array_map(fn($v)=>map_deep($v,$fn),$value):$fn($value);}
function maybe_unserialize($v){return unserialize($v);}
function add_option($key,$value,$unused='',$autoload=false){global $options,$mapping_writes;if(array_key_exists($key,$options))return false;$options[$key]=$value;$mapping_writes++;return true;}
class TZSEM_Local_Business { public static function id(){return 1;} }
require_once __DIR__.'/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-request-scalar.php';
require_once __DIR__.'/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-tables.php';
require_once __DIR__.'/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-connected-booking-admin.php';
class Catalogue_Review_Fixture {
 public $dbname='fixture';public $prefix='wp_';public $options='wp_options';public $last_error=''; public $row;
 function prepare($query,...$args){return array($query,$args);}
 function get_results($query,$format){return array($this->row);}
 function get_row($query,$format=null){if(strpos($query[0],'GET_LOCK')!==false)return (object)array('connection_id'=>9,'acquired'=>1);return $this->row;}
 function get_var($query){global $options;if(is_string($query))return $query==='SELECT CONNECTION_ID()'?9:null;if(strpos($query[0],'RELEASE_LOCK')!==false)return '1';if(strpos($query[0],'COUNT(*)')!==false)return '0';if(strpos($query[0],'option_value')!==false)return array_key_exists($query[1][1],$options)?serialize($options[$query[1][1]]):null;return null;}
}
$wpdb=new Catalogue_Review_Fixture();
$structure=array(array(array('ftype'=>'fapp','name'=>'fieldname1','services'=>array(array('idx'=>'service-a','duration'=>60,'capacity'=>1,'name'=>'Local clean'))),array('ftype'=>'ftext','name'=>'fieldname2')));
$wpdb->row=array('id'=>7,'form_name'=>'Fixture','form_structure'=>json_encode($structure),'cu_user_email_field'=>'email');
$options[TZSEM_Central_Tenant::OPTION]=array('v'=>1,'site_id'=>'site-a','company_uuid'=>$company,'expires_at'=>time()+3600,'operations'=>array('hosted.request'),'pairing_origin'=>'https://titanzero.pro');
$mode='ok';$catalogue_override=array('calendars'=>array(array('id'=>$calendar,'name'=>'Cleaning','timezone'=>'UTC')),'services'=>array(array('id'=>$service,'name'=>'Clean','duration_minutes'=>60)));
function render_review($fields){$_SERVER['REQUEST_METHOD']='POST';$_POST=array_merge(array('_wpnonce'=>'fixture','form_id'=>'7'),$fields);$_REQUEST=$_POST;ob_start();try{TZSEM_Connected_Booking_Admin::render();return ob_get_contents();}finally{ob_end_clean();}}
function review_token($html){return preg_match('/name="catalogue_review" value="([a-f0-9]{64})"/',$html,$matches)?$matches[1]:'';}
$preview=render_review(array('preview'=>'1'));$token=review_token($preview);
$submit=array('review_save'=>'1','form_revision'=>TZSEM_Connected_Booking::form_revision($wpdb->row),'calendar'=>$calendar,'name'=>'fieldname2','phone'=>'','service'=>array('service-a'=>$service),'acknowledge'=>'1','catalogue_review'=>$token);
$catalogue_override['calendars'][0]['timezone']='Australia/Melbourne';
$stale=render_review($submit);
check($mapping_writes===0,'changed same-ID calendar timezone cannot save unreviewed map');
check($token!==''&&review_token($stale)!==''&&review_token($stale)!==$token,'current catalogue requires a fresh owner review');
$catalogue_override['calendars'][0]['name']='Updated calendar';
$catalogue_override['services'][0]['name']='Updated service';
$submit['catalogue_review']=review_token($stale);
check(strpos(render_review($submit),'Native catalogue changed since review')!==false&&$mapping_writes===0,'same-ID names cannot silently change reviewed selection');
$submit['catalogue_review']=review_token(render_review(array('preview'=>'1')));
$verified=$submit['catalogue_review'];
$actor=18;check(strpos(render_review($submit),'Native catalogue changed since review')!==false&&$mapping_writes===0,'different actor cannot reuse review');$actor=17;
$submit['catalogue_review']=str_repeat('f',64);check(strpos(render_review($submit),'Native catalogue changed since review')!==false&&$mapping_writes===0,'tampered token refused');
unset($submit['catalogue_review']);check(strpos(render_review($submit),'Native catalogue changed since review')!==false&&$mapping_writes===0,'missing token refused');
$submit['catalogue_review']=$verified;
$review_projection=TZSEM_Connected_Booking_Read::catalogue();
$revision=TZSEM_Connected_Booking::form_revision($wpdb->row);
$extra_calendar=array('id'=>'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa','name'=>'Another','timezone'=>'UTC');
$extra_service=array('id'=>'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb','name'=>'Another clean','duration_minutes'=>30);
$review_projection['calendars'][]=$extra_calendar;$review_projection['services'][]=$extra_service;
$canonical=TZSEM_Connected_Booking_Admin::catalogue_review($review_projection,1,7,$revision);
$reordered=$review_projection;$reordered['calendars']=array_reverse($reordered['calendars']);$reordered['services']=array_reverse($reordered['services']);
check($canonical===TZSEM_Connected_Booking_Admin::catalogue_review($reordered,1,7,$revision),'catalogue row order does not invalidate exact review');
foreach(array(array(2,7,$revision),array(1,8,$revision),array(1,7,str_repeat('0',64))) as $scope){
 check($canonical!==TZSEM_Connected_Booking_Admin::catalogue_review($review_projection,$scope[0],$scope[1],$scope[2]),'different local company/form/revision does not share token');
}
foreach(array('site'=>'site-b','company_uuid'=>'cccccccc-cccc-4ccc-8ccc-cccccccccccc') as $field=>$value){$other=$review_projection;$other[$field]=$value;check($canonical!==TZSEM_Connected_Booking_Admin::catalogue_review($other,1,7,$revision),'different signed binding does not share token');}
foreach(array(4,481,'60') as $bad_duration){$bad=$review_projection;$bad['services'][0]['duration_minutes']=$bad_duration;check(TZSEM_Connected_Booking_Read::catalogue_projection($bad)===false,'invalid native duration rejected');}
$bad=$review_projection;$bad['services']=array('invalid_key'=>$bad['services'][0]);check(TZSEM_Connected_Booking_Read::catalogue_projection($bad)===false,'non-list service catalogue rejected');
$bad=$review_projection;$bad['calendars'][0]['timezone']='Not/Real';check(TZSEM_Connected_Booking_Read::catalogue_projection($bad)===false,'invalid timezone rejected');
$bad=$review_projection;$bad['services'][0]['name']=array();check(TZSEM_Connected_Booking_Read::catalogue_projection($bad)===false,'malformed native display name rejected');
$bad=$review_projection;$bad['calendars'][0]['name']='   ';check(TZSEM_Connected_Booking_Read::catalogue_projection($bad)===false,'blank native display name rejected');
$bad=$review_projection;$duplicate=$extra_calendar;$duplicate['id']=strtoupper($duplicate['id']);$bad['calendars'][]=$duplicate;check(TZSEM_Connected_Booking_Read::catalogue_projection($bad)===false,'case-insensitive duplicate calendar rejected');
$catalogue_override['calendars'][]=$catalogue_override['calendars'][0];
check(strpos(render_review($submit),'signed native catalogue is unavailable')!==false&&$mapping_writes===0,'duplicate ID catalogue refused');array_pop($catalogue_override['calendars']);
$save=render_review($submit);
check(strpos($save,'Mapping saved.')!==false&&$mapping_writes===1,'fresh exact owner review saves one mapping');
$saved=$options[TZSEM_Connected_Booking::MAP_PREFIX.'7'];
check($saved['timezone']==='Australia/Melbourne'&&!isset($saved['catalogue_review']),'stored authority map shape unchanged');
check(strpos(render_review($submit),'Mapping saved.')!==false&&$mapping_writes===1,'exact resubmit retains immutable mapping');
$catalogue_override['calendars'][0]['timezone']='UTC';
$submit['catalogue_review']=review_token(render_review(array('preview'=>'1')));
check(strpos(render_review($submit),'Mapping validation or persistence failed')!==false&&$mapping_writes===1&&$options[TZSEM_Connected_Booking::MAP_PREFIX.'7']===$saved,'even newly reviewed catalogue cannot rebind existing mapping');
echo "CONNECTED_BOOKING_CATALOGUE_REVIEW_OK\n";
