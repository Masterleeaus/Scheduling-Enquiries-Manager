<?php
/** Actual local HTTP admin containment regression, isolated fresh/upgraded copies only. */
if(!defined('ABSPATH')||!defined('WP_CLI')||!WP_CLI||'1'!==getenv('TZSEM_DISPOSABLE_WP_FIXTURE')){echo "FAIL disposable fixture required\n";exit(1);}
global $wpdb;
$root=realpath(ABSPATH);$workspace=getenv('GITHUB_WORKSPACE');
$allowed_root=is_string($root)&&(preg_match('~^/tmp/tzsem-full\.[A-Za-z0-9]+/wp$~D',$root)||('true'===getenv('GITHUB_ACTIONS')&&is_string($workspace)&&$root===realpath($workspace.'/wp-site')));
$base=rtrim(home_url(),'/');$url=wp_parse_url($base);
if(!$allowed_root||!is_array($url)||'http'!==($url['scheme']??null)||!in_array($url['host']??'',array('127.0.0.1','localhost'),true)||!in_array($url['port']??0,array(8080,8094,8095),true)||!empty($url['path'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment'])||!function_exists('curl_init')){echo "FAIL isolated loopback fixture required\n";exit(1);}
$pass=$fail=0;$user=0;$prior_user=get_current_user_id();$snap=array();$curl=null;
$check=static function($ok,$label)use(&$pass,&$fail){if($ok){++$pass;echo "PASS legacy gateway WP: $label\n";}else{++$fail;echo "FAIL legacy gateway WP: $label\n";}};
$row=static function($key)use($wpdb){return $wpdb->get_row($wpdb->prepare('SELECT option_value, autoload FROM %i WHERE option_name = %s',$wpdb->options,$key),ARRAY_A);};
$value=static function($key,$default=null)use($row){$r=$row($key);return is_array($r)?maybe_unserialize($r['option_value']):$default;};
$invalidate=static function($key){wp_cache_delete($key,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');};
$put=static function($key,$data)use($invalidate,$value){$invalidate($key);update_option($key,$data,false);if($value($key)!==$data)throw new RuntimeException('fixture option write failed');};
$del=static function($key)use($invalidate){$invalidate($key);delete_option($key);};
try{
 wp_set_current_user(1);$company=(int)TZSEM_Scoped_Store::company_id();
 if($company<1||!current_user_can('manage_options')||!class_exists('TZSEM_Onboarding')||!class_exists('TZSEM_MissedCall'))throw new RuntimeException('fixture scope unavailable');
 $scoped=static function($k)use($company){return TZSEM_Scoped_Store::option_name($k,$company);};
 $active_key=$scoped('tz_sem_addons_active_list');$draft_key=$scoped(TZSEM_Onboarding::DRAFT);
 $gateway_legacy=TZSEM_Addon_Support::OPTION_PREFIX.'missed_call_global';$gateway_key=$scoped($gateway_legacy);
 $log_key=TZSEM_MissedCall::LOG_OPTION;$optout_key=TZSEM_MissedCall::OPTOUT_OPTION;
 $keys=array_merge(TZSEM_Scoped_Store::KEYS,TZSEM_Pack_Mutation::KEYS,array(TZSEM_Pack_Mutation::CLAIM_KEY,'scope_migrated',TZSEM_Onboarding::DRAFT,TZSEM_Onboarding::QUICK_DRAFT,TZSEM_Onboarding::DONE,$gateway_legacy));
 $names=array($gateway_legacy,$log_key,$optout_key);
 foreach(array_unique($keys) as $key)$names[]=$scoped($key);
 $form_ids=$wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE company_id = %d',$wpdb->prefix.TZSEM_Tables::FORMS,$company));
 foreach($form_ids as $id)$names[]='tzsem_intake_mode_'.(int)$id;
 foreach(array_unique($names) as $name)$snap[$name]=$row($name);
 $tag='Synthetic booking setup '.wp_generate_uuid4();
 $login='tzsemlegacy'.str_replace('-','',wp_generate_uuid4());$password=wp_generate_password(32,true,true);
 $user=wp_insert_user(array('user_login'=>$login,'user_pass'=>$password,'user_email'=>$login.'@example.test','role'=>'administrator'));
 if(is_wp_error($user)||!is_int($user)||$user<1)throw new RuntimeException('fixture user unavailable');
 foreach(array('_transient_tz_sem_setup_secret_'.$company.'_'.$user,'_transient_timeout_tz_sem_setup_secret_'.$company.'_'.$user) as $name)$snap[$name]=$row($name);
 $curl=curl_init();curl_setopt_array($curl,array(CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_COOKIEFILE=>'',CURLOPT_PROXY=>'',CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30));
 $http=static function($path,$post=null)use($base,$curl){
  if(!is_string($path)||0!==strpos($path,'/')||0===strpos($path,'//'))throw new RuntimeException('invalid fixture path');
  curl_setopt($curl,CURLOPT_URL,$base.$path);
  if(null===$post){curl_setopt($curl,CURLOPT_HTTPGET,true);}else{curl_setopt($curl,CURLOPT_POST,true);curl_setopt($curl,CURLOPT_POSTFIELDS,http_build_query($post,'','&',PHP_QUERY_RFC3986));}
  $body=curl_exec($curl);if(!is_string($body))throw new RuntimeException('fixture HTTP unavailable');
  return array('status'=>(int)curl_getinfo($curl,CURLINFO_HTTP_CODE),'html'=>$body,'redirect'=>(string)curl_getinfo($curl,CURLINFO_REDIRECT_URL));
 };
 $nonce=static function($r,$field){
  if(200!==$r['status']||!preg_match('~<input\b[^>]*\bname=["\x27]'.preg_quote($field,'~').'["\x27][^>]*>~i',$r['html'],$tag)||!preg_match('~\bvalue=["\x27]([^"\x27]+)["\x27]~i',$tag[0],$m))throw new RuntimeException('fixture nonce unavailable');
  return html_entity_decode($m[1],ENT_QUOTES);
 };
 $step=static function($r,$expected){$loc=wp_parse_url($r['redirect']);parse_str($loc['query']??'',$q);return in_array($r['status'],array(302,303),true)&&'tzsem-setup'===($q['page']??null)&&$expected===($q['step']??null);};
 $addons_path='/wp-admin/admin.php?page=tz_sem_addons';$setup_path='/wp-admin/admin.php?page=tzsem-setup&step=';
 $http('/wp-login.php');$login_result=$http('/wp-login.php',array('log'=>$login,'pwd'=>$password,'wp-submit'=>'Log In','redirect_to'=>$base.'/wp-admin/','testcookie'=>'1'));unset($password);
 $check(in_array($login_result['status'],array(302,303),true),'actual disposable owner login');
 $old_active=$value($active_key,array());if(!is_array($old_active))throw new RuntimeException('invalid fixture active list');
 $fresh=array('tzsem-Onboarding','tzsem-DashboardWidget');
 $put($active_key,$fresh);$del($gateway_key);$del($gateway_legacy);$del($log_key);$del($optout_key);
 $fresh_get=$http($addons_path);
 $check(200===$fresh_get['status']&&false===strpos($fresh_get['html'],'value="tzsem-MissedCall"')&&false===strpos($fresh_get['html'],'id="tzsemad-addon-tzsem-MissedCall"'),'fresh catalogue excludes switch and settings');
 $forged_addons=array('tzsem_action'=>'save_addons','anonce'=>$nonce($fresh_get,'anonce'),'tz_sem_addons_active_list'=>array_merge($fresh,array('tzsem-MissedCall')));
 $r=$http($addons_path,$forged_addons);
 $check(403===$r['status']&&$value($active_key) === $fresh&&null===$row($gateway_key),'fresh nonce-valid forged activation rejected with no settings');
 $st8=$http($setup_path.'8');$done=$http($setup_path.'done');
 $check(200===$st8['status']&&false!==strpos($st8['html'],'name="intake_mode"')&&false===strpos($st8['html'],'name="missed_call_on"')&&false===strpos($st8['html'],'name="sms_url"')&&false===strpos($st8['html'],'name="sms_auth_value"'),'fresh detailed confirmation retains local control only');
 $check(200===$done['status']&&false===strpos($done['html'],'/v1/missed-call')&&false===strpos($done['html'],'Inbound secret')&&false===strpos($done['html'],'Your existing enabled legacy'),'fresh done omits gateway endpoint or credentials');
 $draft=array('vertical'=>'other','trades'=>array(),'services'=>array(array('name'=>$tag)),'details'=>array('business_name'=>$tag,'service_area'=>'Synthetic area','intake_mode'=>'request','booking_choice'=>'link','booking_url'=>$base.'/','missed_call_on'=>'1','sms_url'=>'https://example.test/gateway','sms_auth_header'=>'Authorization','sms_auth_value'=>'synthetic-draft-secret'));
 $put($draft_key,$draft);
 $confirm=array('tz_sem_setup_action'=>'confirm','tz_sem_setup_nonce'=>$nonce($http($setup_path.'8'),'tz_sem_setup_nonce'),'intake_mode'=>'request','missed_call_on'=>'1','sms_url'=>'https://example.test/gateway','sms_auth_header'=>'Authorization','sms_auth_value'=>'synthetic-draft-secret');
 $r=$http($setup_path.'8',$confirm);$stored=$value($draft_key,array());
 $check($step($r,'9')&&'request'===($stored['details']['intake_mode']??null)&&!array_intersect(array('missed_call_on','sms_url','sms_auth_header','sms_auth_value'),array_keys($stored['details']??array()))&&null===$row($gateway_key),'actual nonce confirm discards forged and stale gateway fields');
 $put($draft_key,$draft);$review=$http($setup_path.'9');
 $r=$http($setup_path.'9',array('tz_sem_setup_action'=>'finish','tz_sem_setup_nonce'=>$nonce($review,'tz_sem_setup_nonce')));
 $profile=$value($scoped('tz_sem_business_profile'),array());
 $check($step($r,'done')&&null===$row($gateway_key)&&null===$row($draft_key)&&null===$row($scoped(TZSEM_Pack_Mutation::CLAIM_KEY))&&$value($active_key)===$fresh,'fresh actual stale-draft finish does not create gateway or activate add-on');
 $check(($profile['name']??null)===$tag&&false!==strpos($profile['services']??'',$tag)&&'request'===$value($scoped('tzsem_intake_default')),'fresh actual local business/service and intake setup preserved');
 $legacy=array_values(array_unique(array_merge($fresh,array('tzsem-MissedCall'))));$put($active_key,$legacy);
 $settings=TZSEM_MissedCall::defaults();$settings['inbound_secret']=str_repeat('a',64);$settings['sms_url']='https://example.test/legacy-gateway';$settings['booking_url']='https://example.test/booking';$settings['sms_auth_value']='synthetic-saved-gateway-key';
 $invalidate($gateway_key);TZSEM_Addon_Support::save_global_settings('missed_call',TZSEM_MissedCall::defaults(),$settings);
 $legacy_gateway=$row($gateway_key);if(!is_array($legacy_gateway))throw new RuntimeException('legacy gateway seed unavailable');
 $history=array(array('time'=>'2026-12-25 00:00 UTC','caller'=>'***0000','result'=>'sent'));$put($log_key,$history);$legacy_log=$row($log_key);
 $legacy_get=$http($addons_path);
 $check(200===$legacy_get['status']&&false!==strpos($legacy_get['html'],'value="tzsem-MissedCall"')&&false!==strpos($legacy_get['html'],'id="tzsemad-addon-tzsem-MissedCall"'),'enabled upgraded legacy add-on remains manageable');
 $done=$http($setup_path.'done');
 $check(200===$done['status']&&false!==strpos($done['html'],'Manage add-ons')&&false===strpos($done['html'],'/v1/missed-call')&&false===strpos($done['html'],'synthetic-saved-gateway-key'),'upgraded done offers neutral management without endpoint or credential');
 $put($draft_key,$draft);$review=$http($setup_path.'9');
 $r=$http($setup_path.'9',array('tz_sem_setup_action'=>'finish','tz_sem_setup_nonce'=>$nonce($review,'tz_sem_setup_nonce')));
 $check($step($r,'done')&&$row($gateway_key)===$legacy_gateway&&$row($log_key)===$legacy_log&&$value($active_key)===$legacy,'upgraded actual stale-draft finish preserves legacy active state, settings and history');
 $requested=array_merge($legacy,array('tzsem-Reminder'));
 $selected=array('tzsem-DashboardWidget','tzsem-Reminder','tzsem-MissedCall','tzsem-Onboarding');
 $r=$http($addons_path,array('tzsem_action'=>'save_addons','anonce'=>$nonce($http($addons_path),'anonce'),'tz_sem_addons_active_list'=>$requested));
 $check(200===$r['status']&&$value($active_key)===$selected&&$row($gateway_key)===$legacy_gateway&&$row($log_key)===$legacy_log,'actual unrelated add-on save preserves selected legacy gateway');
 $off=array('tzsem-DashboardWidget','tzsem-Reminder','tzsem-Onboarding');
 $r=$http($addons_path,array('tzsem_action'=>'save_addons','anonce'=>$nonce($http($addons_path),'anonce'),'tz_sem_addons_active_list'=>$off));
 $check(200===$r['status']&&$value($active_key)===$off&&$row($gateway_key)===$legacy_gateway&&$row($log_key)===$legacy_log,'actual legacy disable preserves saved settings and history');
 $off_get=$http($addons_path);$r=$http($addons_path,array('tzsem_action'=>'save_addons','anonce'=>$nonce($off_get,'anonce'),'tz_sem_addons_active_list'=>array_merge($off,array('tzsem-MissedCall'))));
 $check(403===$r['status']&&$value($active_key)===$off&&$row($gateway_key)===$legacy_gateway&&$row($log_key)===$legacy_log,'actual nonce-valid reenable rejected after explicit disable');
} catch(Throwable $e){$check(false,'fixture exception '.get_class($e));}
finally{
 if(is_resource($curl)||is_object($curl))curl_close($curl);
 foreach($snap as $key=>$before){
  $now=$row($key);
  if(null===$before){if(null!==$now)$wpdb->delete($wpdb->options,array('option_name'=>$key));}
  elseif(is_array($now)){$wpdb->update($wpdb->options,$before,array('option_name'=>$key));}
  else{$wpdb->insert($wpdb->options,array_merge(array('option_name'=>$key),$before));}
  $invalidate($key);
  if($row($key)!==$before)$check(false,'fixture option restore failed');
 }
 if(is_int($user)&&$user>0){require_once ABSPATH.'wp-admin/includes/user.php';if(!wp_delete_user($user))$check(false,'fixture user cleanup failed');}
 wp_set_current_user($prior_user);
}
echo "Summary (legacy-gateway-containment-wp): $pass passed, $fail failed\n";exit($fail?1:0);
