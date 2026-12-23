<?php
/** Disposable two independent PHP process unique option claim + actual fault injection. */
if(!defined('ABSPATH')||'true'!==getenv('TZSEM_TIMED_NOTICE_DISPOSABLE'))exit(1);
global $wpdb; $A='TZSEM_Timed_Notice_Attempt';$mode=getenv('TZSEM_ATTEMPT_MODE');$dir=getenv('TZSEM_ATTEMPT_DIR');$args=array(1,99999999,1,0,2000000000,2000000060,'reminder');
if(in_array($mode,array('a','b'),true)){$other='a'===$mode?'b':'a';touch($dir.'/'.$mode);$end=time()+10;while(!file_exists($dir.'/'.$other)&&time()<$end){usleep(10000);}if(!file_exists($dir.'/'.$other))exit(1);$a=$A::claim(...$args);echo 'ATTEMPT_WON='.(is_array($a)?'1':'0')."\n";if(is_array($a)){file_put_contents($dir.'/winner',wp_json_encode($a));usleep(500000);if(!$A::owned($a))exit(1);}elseif($A::rejected($a))exit(1);exit;}
if('fault'!==$mode)exit(1);
$first=json_decode(file_get_contents($dir.'/winner'),true);if(!$A::rejected($first))exit(1);
class TimedNoticeFaultDB extends wpdb {
 public $fault='';public function query($q){if(''!==$this->fault&&strpos($q,'tzsem_timed_notice_attempt_v1_')!==false&&0===strpos($q,$this->fault)){$this->fault='';$n=parent::query($q);if(1!==$n)throw new RuntimeException('fixture fault not applied');$this->last_error='synthetic lost ACK';return false;}return parent::query($q);}
}
$orig=$wpdb;$fault=new TimedNoticeFaultDB(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);$fault->set_prefix($orig->prefix);$wpdb=$fault;$fault->fault='INSERT IGNORE';$lost=$A::claim(...$args);$wpdb=$orig;
if(false!==$lost||false!==$A::claim(...$args)){echo "FAIL claim acknowledgement\n";exit(1);}echo "PASS real INSERT applied with lost ACK cannot hand off or retry\n";
$wpdb->delete($wpdb->options,array('option_name'=>$first['key']));$second=$A::claim(...$args);$wpdb=$fault;$fault->fault='UPDATE';$lost=$A::accepted($second);$wpdb=$orig;
if(false!==$lost||false!==$A::claim(...$args)||$A::rejected($second)){echo "FAIL accepted acknowledgement\n";exit(1);}echo "PASS real accepted UPDATE applied with lost ACK remains durable and old pending token cannot clear\n";
$A::forget_deleted_booking($args[1]);$fault->close();
echo "TIMED_NOTICE_ATTEMPT_RACE_OK\n";
