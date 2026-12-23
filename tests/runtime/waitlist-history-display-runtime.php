<?php
/** Opt-in synthetic fresh WP site only: waitlist reporting, never offering or activation. */
if ( ! defined('ABSPATH') || 'true' !== getenv('TZSEM_WAITLIST_HISTORY_DISPOSABLE') ) { exit(1); }
global $wpdb;
wp_set_current_user(1);
$company=(int)TZSEM_Scoped_Store::company_id();$table=TZSEM_Smart_Task_Outbox::table();
$pass=0;$fail=0;$ok=static function($n,$v)use(&$pass,&$fail){echo($v?'PASS ':'FAIL ').$n."\n";$v?++$pass:++$fail;};
$render=static function(){ob_start();TZSEM_AI_Services_Page::render();return ob_get_clean();};
$exists=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_type=%s',$table,$company,'booking.waitlist_filled'));
if($exists||TZSEM_Local_Waitlist::enabled()){echo "Refusing existing owner waitlist records or enabled feature\n";exit(1);}
$calls=0;add_filter('pre_http_request',static function()use(&$calls){++$calls;return new WP_Error('fixture_no_network');},PHP_INT_MAX);
$rows=array();$tag=bin2hex(random_bytes(8));
$seed=static function($c,$type,$state)use($wpdb,$table,$tag,&$rows){$key='booking:fixture:'.$tag.':'.count($rows);if(!TZSEM_Smart_Task_Outbox::enqueue($c,$type,$key,0,0,'',false))throw new RuntimeException('fixture receipt');$wpdb->update($table,array('state'=>$state),array('company_id'=>$c,'task_key'=>$key));$rows[]=array($c,$key);};
try{
 $ok('default dormant waitlist has no public action or owner menu',!TZSEM_Local_Waitlist::enabled()&&false===has_action('admin_post_nopriv_'.TZSEM_Local_Waitlist::ACTION,array('TZSEM_Local_Waitlist','customer_post'))&&false===has_action('admin_menu',array('TZSEM_Local_Waitlist','menu')));
 $html=$render();$ok('zero history row absent; normal booking outcome rows stay',false===strpos($html,'Waitlist bookings filled')&&false!==strpos($html,'Bookings confirmed')&&false!==strpos($html,'Reminders accepted for sending'));
 $seed($company+777,'booking.waitlist_filled','local');$ok('foreign history does not reveal waitlist row',false===strpos($render(),'Waitlist bookings filled'));
 foreach(array('accepted','local','pending','leased') as $state){$seed($company,'booking.waitlist_filled',$state);}
 $html=$render();$ok('own historical waitlist reports remain visible, with accepted/local/pending+leased counts',false!==strpos($html,'<tr><th scope="row">Waitlist bookings filled</th><td>1</td><td>1</td><td>2</td></tr>'));
 $ok('history display does not activate, transmit, or alter receipt rows',0===$calls&&!TZSEM_Local_Waitlist::enabled()&&4===(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_type=%s',$table,$company,'booking.waitlist_filled')));
}finally{foreach($rows as $r){$wpdb->delete($table,array('company_id'=>$r[0],'task_key'=>$r[1]));}}
echo "Summary: $pass passed, $fail failed\n";exit($fail?1:0);
