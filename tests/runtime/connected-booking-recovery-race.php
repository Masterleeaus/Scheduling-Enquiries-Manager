<?php
/** Disposable installed WordPress concurrency fixture, no native/provider traffic. */
if (!defined('ABSPATH')) exit(1);
$token=getenv('TZSEM_RECOVERY_RACE_TOKEN'); $side=getenv('TZSEM_RECOVERY_RACE_SIDE'); $directory=getenv('TZSEM_RECOVERY_RACE_DIR'); $mode=getenv('TZSEM_RECOVERY_RACE_MODE');
if (!preg_match('/^[a-f0-9]{64}$/D',$token)) exit(1);
$key=TZSEM_Connected_Booking_Recovery::PREFIX.hash('sha256',$token);
if($side==='clean'){TZSEM_Connected_Booking_Recovery::expire($key);wp_clear_scheduled_hook('tzsem_booking_recovery_expire',array($key));exit;}
if($side==='prepare'){if(!wp_schedule_single_event(time()+1800,'tzsem_booking_recovery_expire',array($key))) WP_CLI::error('fixture expiry failed');exit;}
$mapping=array('local_company_id'=>1); $body=wp_json_encode(array('site'=>'synthetic','idempotency_key'=>$side==='second'?'second':'first','booking'=>array('customer_name'=>'synthetic')));
if($side==='status'){
    $data=get_option($key,null);if(!is_string($data)) WP_CLI::error('original record missing');
    // Real remember() path must accept exact first and reject changed data without deleting either.
    if(!TZSEM_Connected_Booking_Recovery::remember($token,1,1,$mapping,$body)) WP_CLI::error('original payload no longer recoverable');
    if(TZSEM_Connected_Booking_Recovery::remember($token,1,1,$mapping,$body.'edited')) WP_CLI::error('edited payload accepted');
    if(!wp_next_scheduled('tzsem_booking_recovery_expire',array($key))) WP_CLI::error('original expiry disappeared');
    echo "RECOVERY_ORIGINAL_RETAINED=1\n";exit;
}
$gate=static function()use($side,$directory){file_put_contents($directory.'/'.$side,'ready');$other=$side==='first'?'second':'first';for($i=0;$i<100;$i++){if(is_file($directory.'/'.$other))break;usleep(50000);}if(!is_file($directory.'/'.$other)) WP_CLI::error('race peer unavailable');if($side==='second')usleep(700000);};
if($mode==='cron_race'){
    // Both callers have already seen absent token, then compete for real WP cron.
    add_filter('pre_schedule_event',static function($pre,$event)use($gate,$key){if($event->hook==='tzsem_booking_recovery_expire'&&$event->args===array($key))$gate();return $pre;},10,2);
}else{
    // Exact cleanup event pre-provisioned; model both scheduling calls returning success.
    // Both actual database INSERT IGNORE calls are synchronized, not replaced.
    add_filter('pre_schedule_event',static function($pre,$event)use($key){return $event->hook==='tzsem_booking_recovery_expire'&&$event->args===array($key)?true:$pre;},10,2);
    add_filter('query',static function($sql)use($gate,$key){if(strpos($sql,'INSERT IGNORE')!==false&&strpos($sql,$key)!==false)$gate();return $sql;});
}
$result=TZSEM_Connected_Booking_Recovery::remember($token,1,1,$mapping,$body);
echo strtoupper($side).'_REMEMBER='.($result?'accepted':'refused')."\n";
