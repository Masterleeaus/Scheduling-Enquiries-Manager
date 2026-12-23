<?php
/** Explicit disposable installed WP fixture; every mail is synthetic and network blocked. */
if(!defined('ABSPATH')||'true'!==getenv('TZSEM_TIMED_NOTICE_DISPOSABLE'))exit(1);
global $wpdb,$tzsem_addons_objs_list;
$P='TZSEM_Timed_Notices';$A='TZSEM_Timed_Notice_Attempt';$company=(int)TZSEM_Scoped_Store::company_id();$forms=$wpdb->prefix.TZSEM_Tables::FORMS;$bookings=$wpdb->prefix.TZSEM_Tables::BOOKINGS;$outbox=TZSEM_Smart_Task_Outbox::table();
$pass=0;$fail=0;$ok=static function($n,$v)use(&$pass,&$fail){echo($v?'PASS ':'FAIL ').$n."\n";$v?++$pass:++$fail;};
$mode='accept';$sent=0;$http=0;
add_filter('pre_wp_mail',static function()use(&$mode,&$sent){++$sent;if('exception'===$mode)throw new RuntimeException('synthetic unknown mail acknowledgement');return 'reject'!==$mode;},PHP_INT_MAX);
add_filter('pre_http_request',static function()use(&$http){++$http;return new WP_Error('fixture_no_network');},PHP_INT_MAX);
wp_set_current_user(1);$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE company_id=%d ORDER BY id LIMIT 1',$forms,$company),ARRAY_A);unset($row['id']);$row['form_name']='Synthetic timed notice authority';$wpdb->insert($forms,$row);$form=(int)$wpdb->insert_id;
$active=TZSEM_Scoped_Store::option_name('tz_sem_addons_active_list',$company);update_option($active,array('tzsem-Reminder','tzsem-FollowUp'),false);
$defaults=array('hours'=>1,'subject'=>'Synthetic notice','body'=>'Synthetic body');
foreach(array('reminder','followup') as $key){TZSEM_Addon_Support::save_form_settings($key,$form,$defaults,$defaults);}
$rem=$tzsem_addons_objs_list['tzsem-Reminder'];$follow=$tzsem_addons_objs_list['tzsem-FollowUp'];
$ids=array();$seed=static function($start,$status='')use($wpdb,$company,$form,$bookings,&$ids){
 $tz=wp_timezone();$end=$start+60;$date=wp_date('Y-m-d',$start,$tz);$app=array('date'=>$date,'slot'=>wp_date('H:i',$start,$tz).'/'.(wp_date('Y-m-d',$end,$tz)===$date?wp_date('H:i',$end,$tz):'24:00'),'cancelled'=>$status,'service'=>'Synthetic notice','id'=>1,'quant'=>1);
 $wpdb->insert($bookings,array('company_id'=>$company,'formid'=>$form,'time'=>current_time('mysql'),'ipaddr'=>'','notifyto'=>'fixture@example.test','posted_data'=>serialize(array('apps'=>array($app))),'data'=>'synthetic timed notice','whoadded'=>'1'));$id=(int)$wpdb->insert_id;$ids[]=$id;return $id;
};
$move=static function($id,$start)use($wpdb,$bookings,$company){$tz=wp_timezone();$d=TZSEM_Stored_Data::decode_booking($wpdb->get_var($wpdb->prepare('SELECT posted_data FROM %i WHERE id=%d AND company_id=%d',$bookings,$id,$company)));$date=wp_date('Y-m-d',$start,$tz);$end=$start+60;$d['apps'][0]['date']=$date;$d['apps'][0]['slot']=wp_date('H:i',$start,$tz).'/'.(wp_date('Y-m-d',$end,$tz)===$date?wp_date('H:i',$end,$tz):'24:00');return 1===$wpdb->update($bookings,array('posted_data'=>serialize($d)),array('id'=>$id,'company_id'=>$company));};
$args=static function($hook,$id){foreach(_get_cron_array() as $time=>$hooks){foreach($hooks[$hook]??array() as $event){if((int)($event['args'][0]??0)===$id)return $event['args'];}}return array();};
$queue=static function($id,$key='reminder')use($P,$company,$rem,$follow){return $P::refresh_booking($key,'reminder'===$key?$rem::HOOK:$follow::HOOK,'reminder'===$key?'start':'end','reminder'===$key?-1:1,array(),$id,$company);};
$notice_args=static function($id,$key='reminder')use($wpdb,$company,$bookings,$P){$row=$wpdb->get_row($wpdb->prepare('SELECT id,formid,notifyto,posted_data FROM %i WHERE id=%d AND company_id=%d',$bookings,$id,$company));$method=new ReflectionMethod($P,'notice_context');$method->setAccessible(true);$c=$method->invoke(null,$row,$company,$id,0,$key);return array($id,0,$company,$c['due'],$c['revision']);};
$recent_due=(int)(floor(time()/60)*60)-60;$future_due=(int)(floor(time()/60)*60)+180;
$anchor=$seed($future_due+HOUR_IN_SECONDS);$moved=$seed($future_due+HOUR_IN_SECONDS+60);$later=$seed($future_due+HOUR_IN_SECONDS+120);
$ok('actual future reminder creates persisted exact due/revision args',$queue($anchor)===1&&count($anchor_args=$args($rem::HOOK,$anchor))===5&&$anchor_args[3]===$future_due&&preg_match('/^[a-f0-9]{64}$/D',$anchor_args[4]));
$ok('two more actual events scheduled for stale-move and timing cases',$queue($moved)===1&&count($moved_args=$args($rem::HOOK,$moved))===5&&$queue($later)===1&&count($later_args=$args($rem::HOOK,$later))===5);
// Move to a different window that would be due now; old event must not authorize sending it.
$move($moved,$recent_due+HOUR_IN_SECONDS);$fresh_moved=$notice_args($moved);
wp_set_current_user(0);
$ok('real old persisted job after move refused even when new appointment is actually due',!$rem->send_reminder(...$moved_args)&&0===$sent);
$ok('future job cannot be run early',!$rem->send_reminder(...$anchor_args)&&0===$sent);
$ok('legacy upgrade job only near current due, accepts actual due once',$rem->send_reminder($moved,0,$company)&&1===$sent&&!$rem->send_reminder(...$fresh_moved)&&1===$sent);
wp_set_current_user(1);$settings=array_replace($defaults,array('hours'=>2));TZSEM_Addon_Support::save_form_settings('reminder',$form,$defaults,$settings);wp_set_current_user(0);
$ok('real old persisted job after owner timer change refuses, no early/wrong slot',!$rem->send_reminder(...$later_args)&&1===$sent);
wp_set_current_user(1);TZSEM_Addon_Support::save_form_settings('reminder',$form,$defaults,$defaults);wp_set_current_user(0);
$past=$seed($recent_due-HOUR_IN_SECONDS);$ok('legacy reminder after appointment start refuses',!$rem->send_reminder($past,0,$company)&&1===$sent);
$future=$seed($future_due+HOUR_IN_SECONDS);$ok('legacy future due refuses',!$rem->send_reminder($future,0,$company)&&1===$sent);
$wrong=$seed($recent_due+HOUR_IN_SECONDS);$ok('foreign company and tampered revision refuse',!$rem->send_reminder($wrong,0,$company+1)&&!$rem->send_reminder($wrong,0,$company,$recent_due,str_repeat('f',64))&&1===$sent);
$exception=$seed($recent_due+HOUR_IN_SECONDS);$mode='exception';$exargs=$notice_args($exception);
$ok('uncertain mail exception retains pending marker, repeat cannot send',!$rem->send_reminder(...$exargs)&&2===$sent&&!$rem->send_reminder(...$exargs)&&2===$sent);$mode='accept';
$ok('uncertain marker cannot be erased while booking still exists',!$A::forget_deleted_booking($exception)&&!$rem->send_reminder(...$exargs)&&2===$sent);
$failure=$seed($recent_due+HOUR_IN_SECONDS);$mode='reject';$fargs=$notice_args($failure);
$ok('explicit mail false does not schedule retry; another genuine due event may try',!$rem->send_reminder(...$fargs)&&3===$sent);$mode='accept';
$ok('known local rejection permitted next real due attempt, accepted one cannot resend',$rem->send_reminder(...$fargs)&&4===$sent&&!$rem->send_reminder(...$fargs)&&4===$sent);
$follow_id=$seed($recent_due-HOUR_IN_SECONDS-60);$follow_args=$notice_args($follow_id,'followup');
$ok('follow-up cannot resend same appointment window',$follow->send_followup(...$follow_args)&&5===$sent&&!$follow->send_followup(...$follow_args)&&5===$sent);
$next_follow=$seed($future_due-HOUR_IN_SECONDS-60);$ok('future follow-up queued with exact due args',$queue($next_follow,'followup')===1&&count($old_follow=$args($follow::HOOK,$next_follow))===5);
$move($next_follow,$future_due+120-HOUR_IN_SECONDS-60);$follow->refresh_after_move($next_follow,$form,$company);$new_follow=$args($follow::HOOK,$next_follow);
$ok('committed move requeues follow-up exact new window, old reference no longer sends',count($new_follow)===5&&$old_follow[4]!==$new_follow[4]&&!$follow->send_followup(...$old_follow)&&5===$sent);
$wpdb->delete($bookings,array('id'=>$exception,'company_id'=>$company));do_action('tzsem_item_deleted',$exception);
$prefix=$A::PREFIX.$exception.'_';$ok('real deleted booking removes only its exact attempt markers',0===(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE option_name LIKE %s',$wpdb->options,$wpdb->esc_like($prefix).'%'))&&!$rem->send_reminder(...$exargs)&&5===$sent);
// Wait for the genuine persisted on-time cron job; no fake or injected clock.
while(time()<$anchor_args[3]){sleep(1);}
$ok('actual fresh scheduled reminder now due sends once and duplicate callback refuses',$rem->send_reminder(...$anchor_args)&&6===$sent&&!$rem->send_reminder(...$anchor_args)&&6===$sent);
$ok('all mail calls synthetic and no external HTTP',0===$http);
foreach($ids as $id){$P::clear_booking($rem::HOOK,$id,$company);$P::clear_booking($follow::HOOK,$id,$company);$wpdb->delete($bookings,array('id'=>$id,'company_id'=>$company));$A::forget_deleted_booking($id);}
echo "Summary: $pass passed, $fail failed\n";exit($fail?1:0);
