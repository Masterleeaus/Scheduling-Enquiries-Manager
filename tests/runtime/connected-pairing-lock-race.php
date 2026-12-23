<?php
/** Disposable WordPress pairing serialization fixture. Actual local option SQL, synthetic signed replies only. */
if ( ! defined('ABSPATH') ) exit(1);
$side=getenv('TZSEM_PAIR_LOCK_SIDE');$directory=getenv('TZSEM_PAIR_LOCK_DIR');$secret=getenv('TZSEM_PAIR_LOCK_SECRET');
$A='11111111-1111-4111-8111-111111111111';$B='22222222-2222-4222-8222-222222222222';
$keys=array(TZSEM_AI_Pairing::LOCK_OPTION,TZSEM_AI_Pairing::SITE_OPTION,TZSEM_Central_Tenant::OPTION,TZSEM_Central_Tenant::SECRET_OPTION,TZSEM_Central_Tenant::NONCE_OPTION,TZSEM_Central_Tenant::ENDED_OPTION,TZSEM_Central_Tenant::AUDIT_OPTION,TZSEM_AI_Connector::OPTION,TZSEM_AI_Connector::SECRET_OPTION,TZSEM_AI_Connector::AUDIT_OPTION,TZSEM_AI_Connector::SERVER_HOLD_OPTION,TZSEM_AI_Services::OPTION,TZSEM_Central_Entitlements::STATE_OPTION,TZSEM_Central_Entitlements::SIGNATURE_OPTION);
// Backup previous options only in this disposable runtime fixture. Never use a live or customer WP database.
$backup='tzsem_pair_lock_race_fixture_backup';
if($side==='prepare'){
    if(get_option($backup,null)!==null) WP_CLI::error('pairing fixture backup already exists');
    $old=array();foreach($keys as $key){$old[$key]=get_option($key,null);delete_option($key);}if(!add_option($backup,$old,'',false)) WP_CLI::error('pairing fixture backup failed');
    update_option(TZSEM_AI_Pairing::SITE_OPTION,'synthetic-pair-lock-race',false);exit;
}
if($side==='clean'){
    $old=get_option($backup,null);if(is_array($old)){foreach($old as $key=>$value){if(null===$value)delete_option($key);else update_option($key,$value,false);}delete_option($backup);}exit;
}
if(null===get_option($backup,null)) WP_CLI::error('fixture not prepared');
if($side==='status'){$record=get_option(TZSEM_Central_Tenant::OPTION,null);$co=$record['company_uuid']??'';echo 'PAIR_FINAL_COMPANY='.($co===$A?'A':($co===$B?'B':'none'))."\n";echo 'PAIR_LOCK='. (null===get_option(TZSEM_AI_Pairing::LOCK_OPTION,null)?'none':'present')."\n";exit;}
if($side==='seed_stale'){update_option(TZSEM_AI_Pairing::LOCK_OPTION,(time()-TZSEM_AI_Pairing::LOCK_STALE-1).':'.str_repeat('a',32),false);exit;}
if($side==='clear_successor'){delete_option(TZSEM_AI_Pairing::LOCK_OPTION);exit;}
add_filter('tzsem_central_site_secret',static function()use($secret){return $secret;});
// Use real class transport hook but never allow actual external calls including post-pairing plan refresh.
add_filter('pre_http_request',static function(){return new WP_Error('fixture_outbound_blocked','Synthetic fixture blocks all outbound HTTP');},PHP_INT_MAX);
if(in_array($side,array('first','second'),true)){
    add_filter('query',static function($sql)use($side,$directory){
        if(strpos($sql,'INSERT IGNORE')===false||strpos($sql,TZSEM_AI_Pairing::LOCK_OPTION)===false)return $sql;
        file_put_contents($directory.'/'.$side,'ready');$other=$side==='first'?'second':'first';
        for($i=0;$i<100;$i++){if(is_file($directory.'/'.$other))break;usleep(50000);}
        if(!is_file($directory.'/'.$other))WP_CLI::error('race peer unavailable');
        if($side==='second')usleep(250000);return $sql;
    });
}
add_filter('tzsem_ai_pairing_transport',static function($raw,$request)use($side,$directory,$secret,$A,$B){
    file_put_contents($directory.'/'.$side.'-transport','called');
    if($side==='first')usleep(1800000);
    if($side==='failed')return array('error'=>'offline');
    if($side==='lost_lease'){
        // Inject a successor token on the actual DB between remote receipt and local persistence.
        global $wpdb;$value=time().':'.str_repeat('b',32);
        $wpdb->update($wpdb->options,array('option_value'=>$value),array('option_name'=>TZSEM_AI_Pairing::LOCK_OPTION));
    }
    $sent=json_decode($request['body'],true);$now=time();$body=wp_json_encode(array('contract'=>'central-pairing/1','site'=>$sent['site'],'company_uuid'=>$side==='first'?$A:$B,'operations'=>array('hosted.request'),'nonce'=>$sent['nonce'],'issued_at'=>$now,'expires_at'=>$now+600,'feature_endpoint'=>'https://titanzero.pro/api/tzfd/v1/ai'));
    return array('status_code'=>200,'body'=>$body,'headers'=>array('X-TZFD-Timestamp'=>(string)$now,'X-TZFD-Nonce'=>$sent['nonce'],'X-TZFD-Signature'=>TZSEM_Central_Tenant::sign($secret,(string)$now,$sent['nonce'],$body)));
},10,2);
$code=$side==='first'?'FIRST-CODE-123456789':'SECOND-CODE-987654321';
$res=TZSEM_AI_Pairing::pair($code,true);echo strtoupper($side).'_PAIR='.$res['status']."\n";
