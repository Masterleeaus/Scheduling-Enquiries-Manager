<?php
/** Actual local approval and accepted email accounting. No real mail or network. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb, $tzsem_plugin;
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-timed-notices.php';
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-outcome-tasks.php';
wp_set_current_user( 1 );
$company = (int) TZSEM_Scoped_Store::company_id();
$forms = $wpdb->prefix . TZSEM_Tables::FORMS;
$form_row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=1 AND company_id=%d',$forms,$company),ARRAY_A);
if (!is_array($form_row)) { throw new RuntimeException('fixture source form'); }
unset($form_row['id']);
$form_row['form_name']='Booking outcome synthetic fixture';
$form_row['form_structure']=wp_json_encode(array(array((object)array('ftype'=>'fapp','name'=>'fieldname1','services'=>array((object)array('name'=>'Synthetic fixture','idx'=>'outcome-test','duration'=>60,'capacity'=>1,'pb'=>0,'pa'=>0,'ohindex'=>0)))),array()));
if (1!==$wpdb->insert($forms,$form_row)) { throw new RuntimeException('fixture calendar'); }
$form=(int)$wpdb->insert_id;
$fixture_date = gmdate('Y-m-d',time()+30*DAY_IN_SECONDS);
$table = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$outbox = TZSEM_Smart_Task_Outbox::table();
$tag = 'outcomes-' . wp_generate_password( 10, false, false );
$ids = array();
$pass = 0; $fail = 0;
$ok = static function ( $label, $value ) use ( &$pass, &$fail ) {
    echo ( $value ? 'PASS ' : 'FAIL ' ) . $label . "\n";
    $value ? ++$pass : ++$fail;
};
$seed = static function ( $statuses ) use ( $wpdb, $table, $company, $form, $tag, $fixture_date, &$ids ) {
    $apps = array();
    foreach ( $statuses as $i=>$status ) {
        $date=gmdate('Y-m-d',strtotime($fixture_date)+count($ids)*7*DAY_IN_SECONDS);
        $slot=($i===0?'09:00/10:00':'10:00/11:00');
        $app=array('id'=>$i+1,'date'=>$date,'slot'=>$slot,'service'=>'Synthetic fixture','serviceindex'=>0,'sid'=>'outcome-test','duration'=>60,'price'=>0,'field'=>'fieldname1','quant'=>1);
        if ( null !== $status ) { $app['cancelled'] = $status; }
        $apps[] = $app;
    }
    if ( 1 !== $wpdb->insert( $table, array( 'company_id'=>$company, 'formid'=>$form, 'time'=>current_time('mysql'), 'ipaddr'=>'', 'notifyto'=>'fixture@example.test', 'posted_data'=>serialize(array('apps'=>$apps)), 'data'=>$tag, 'whoadded'=>'1' ) ) ) { throw new RuntimeException( 'fixture booking insert' ); }
    $ids[] = (int) $wpdb->insert_id;
    return (int) $wpdb->insert_id;
};
$count = static function ( $booking, $type ) use ( $wpdb, $outbox, $company ) {
    $key = 'booking:confirmed:' . $booking;
    if ( 'booking.reminder_delivered' === $type ) { $key = 'booking:reminder:' . $booking . ':'; }
    if ( 'booking.cancelled' === $type ) { $key = 'booking:cancelled:' . $booking . ':local-status'; }
    return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_type=%s AND (task_key=%s OR task_key LIKE %s)', $outbox, $company, $type, $key, 'booking.reminder_delivered' === $type ? $wpdb->esc_like($key).'%' : $wpdb->esc_like($key) ) );
};
$status = static function ( $id, $index = 0 ) use ( $wpdb, $table, $company ) {
    $data = TZSEM_Stored_Data::decode_booking( $wpdb->get_var( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d AND company_id=%d', $table, $id, $company ) ) );
    return $data['apps'][$index]['cancelled'] ?? null;
};
$original_post = $_POST; $original_request = $_SERVER['REQUEST_METHOD'] ?? null;
$option = TZSEM_Scoped_Store::option_name( 'tzsem_addon_reminder_form_' . $form, $company );
$default = new stdClass(); $old = get_option( $option, $default );
$follow_option=TZSEM_Scoped_Store::option_name('tzsem_addon_followup_form_'.$form,$company);$old_follow=get_option($follow_option,$default);
$active_option = TZSEM_Scoped_Store::option_name( 'tz_sem_addons_active_list', $company );
$old_active = get_option( $active_option, $default );
$defaults = array( 'hours'=>1, 'subject'=>'Synthetic reminder', 'body'=>'Synthetic body' );
$accept = false; $mail_calls=0;
$mail = static function () use ( &$accept, &$mail_calls ) { ++$mail_calls; return $accept; };
add_filter( 'pre_wp_mail', $mail, PHP_INT_MAX );
try {
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = array( 'anonce'=> wp_create_nonce('tz_sem_actions_booking') );
    $id = $seed( array('Pending','Pending') );
    $good_nonce=$_POST['anonce']; $_POST['anonce']='invalid';
    $ok('approval requires booking nonce',false===$tzsem_plugin->update_status($id,'',0) && 'Pending'===$status($id,0));
    $_POST['anonce']=$good_nonce; wp_set_current_user(0);
    $ok('unauthenticated generic approval refused',false===$tzsem_plugin->update_status($id,'',0) && 'Pending'===$status($id,0));
    wp_set_current_user(2); $_POST['anonce']=wp_create_nonce('tz_sem_actions_booking');
    $ok('subscriber with valid nonce cannot approve',false===$tzsem_plugin->update_status($id,'',0) && 'Pending'===$status($id,0));
    wp_set_current_user(1); $_POST['anonce']=$good_nonce;
    $ok('admin cannot approve foreign company override',false===$tzsem_plugin->update_status($id,'',0,$company+1) && 'Pending'===$status($id,0));
    $ok( 'first partial admin approval is not a completed outcome', $tzsem_plugin->update_status($id,'',0) && ''===$status($id,0) && 'Pending'===$status($id,1) && 0===$count($id,'booking.confirmed') );
    $ok( 'final approval commits one existing-format company receipt', $tzsem_plugin->update_status($id,'',1) && ''===$status($id,1) && 1===$count($id,'booking.confirmed') );
    $ok( 'repeating approved state does not emit again', false===$tzsem_plugin->update_status($id,'',1) && 1===$count($id,'booking.confirmed') );
    $ok( 'prior confirmation and later pending/approved cycle keep one receipt', $tzsem_plugin->update_status($id,'Pending',1) && $tzsem_plugin->update_status($id,'',1) && 1===$count($id,'booking.confirmed') );
    $invalid = $seed( array(null,'Pending') );
    $ok( 'unknown prior status not treated as pending or approved outcome', false===$tzsem_plugin->update_status($invalid,'') && 0===$count($invalid,'booking.confirmed') );
    $failure = $seed( array('Pending') );
    $deny = static function( $query ) use ( $outbox ) {
        if ( false !== strpos( $query, 'INSERT INTO `'.$outbox.'`' ) ) { return 'UPDATE `'.$outbox.'` SET state=state WHERE 1=0'; }
        return $query;
    };
    add_filter('query',$deny);
    $result = $tzsem_plugin->update_status($failure,'');
    remove_filter('query',$deny);
    $ok( 'receipt write failure rolls back status and no outcome', false===$result && 'Pending'===$status($failure) && 0===$count($failure,'booking.confirmed') );
    $ok( 'safe explicit retry completes one receipt', $tzsem_plugin->update_status($failure,'') && 1===$count($failure,'booking.confirmed') );
    $cancel = $seed(array('','Pending'));
    $_POST['anonce']='invalid';
    $ok('manual cancellation requires a valid booking nonce',false===$tzsem_plugin->update_status($cancel,'Cancelled')&&''===$status($cancel,0)&&0===$count($cancel,'booking.cancelled'));
    wp_set_current_user(2);$_POST['anonce']=wp_create_nonce('tz_sem_actions_booking');
    $ok('subscriber with valid nonce cannot cancel or count booking',false===$tzsem_plugin->update_status($cancel,'Cancelled')&&''===$status($cancel,0)&&0===$count($cancel,'booking.cancelled'));
    wp_set_current_user(1);$_POST['anonce']=$good_nonce;$_SERVER['REQUEST_METHOD']='GET';
    $ok('manual GET cannot cancel or count booking',false===$tzsem_plugin->update_status($cancel,'Cancelled')&&''===$status($cancel,0)&&0===$count($cancel,'booking.cancelled'));
    $_SERVER['REQUEST_METHOD']='POST';
    $ok('foreign company manual cancellation refuses',false===$tzsem_plugin->update_status($cancel,'Cancelled',-1,$company+1)&&''===$status($cancel,0));
    $ok('first partial cancellation does not count whole booking',$tzsem_plugin->update_status($cancel,'Cancelled',0)&&'Cancelled'===$status($cancel,0)&&'Pending'===$status($cancel,1)&&0===$count($cancel,'booking.cancelled'));
    add_filter('query',$deny);$result=$tzsem_plugin->update_status($cancel,'Cancelled',1);remove_filter('query',$deny);
    $ok('final cancellation receipt failure rolls back status',false===$result&&'Pending'===$status($cancel,1)&&0===$count($cancel,'booking.cancelled'));
    $ok('final cancellation stages one committed whole booking receipt',$tzsem_plugin->update_status($cancel,'Cancelled',1)&&'Cancelled'===$status($cancel,1)&&1===$count($cancel,'booking.cancelled'));
    $completed=$wpdb->get_var($wpdb->prepare('SELECT completed_at FROM %i WHERE company_id=%d AND task_key=%s',$outbox,$company,'booking:cancelled:'.$cancel.':local-status'));
    $_POST['rs']='Synthetic reason edit';$result=$tzsem_plugin->update_status($cancel,'Cancelled',1);unset($_POST['rs']);
    $ok('reason-only or repeated cancellation cannot alter immutable receipt', $result&&false===$tzsem_plugin->update_status($cancel,'Cancelled',1)&&1===$count($cancel,'booking.cancelled')&&$completed===$wpdb->get_var($wpdb->prepare('SELECT completed_at FROM %i WHERE company_id=%d AND task_key=%s',$outbox,$company,'booking:cancelled:'.$cancel.':local-status')) );
    $already=$seed(array('Cancelled by customer','Rejected'));
    $ok('already released customer/rejected booking cannot produce a second cancellation receipt',$tzsem_plugin->update_status($already,'Cancelled')&&0===$count($already,'booking.cancelled'));
    $reject=$seed(array('Pending'));
    $ok('rejection alone is not a cancellation',$tzsem_plugin->update_status($reject,'Rejected')&&0===$count($reject,'booking.cancelled'));
    // Real admin block writer uses a reserved notifyto marker, not a real customer booking.
    $_POST=array('tz_sem_scheduling_blockmultiple'=>'1','anonce'=>wp_create_nonce('tz_sem_actions_admin'),
        'bdate'=>gmdate('Y-m-d',time()+350*DAY_IN_SECONDS),'selectedcalendar'=>array((string)$form),'h1'=>'11','m1'=>'00','h2'=>'12','m2'=>'00');
    $tzsem_plugin->block_multiple();
    $block_id=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE company_id=%d AND formid=%d AND notifyto=%s ORDER BY id DESC LIMIT 1',$table,$company,$form,TZSEM_SchedulingPlugin::BLOCKED_BY_ADMIN_INDICATOR));
    if($block_id>0){$ids[]=$block_id;}
    $_POST=array('anonce'=>$good_nonce);
    $ok('real blocked-time row releases without customer cancellation receipt',$block_id>0&&''===$status($block_id)&&$tzsem_plugin->update_status($block_id,'Cancelled')&&'Cancelled'===$status($block_id)&&0===$count($block_id,'booking.cancelled'));
    $legacy_lock=$seed(array(''));
    $legacy_data=TZSEM_Stored_Data::decode_booking($wpdb->get_var($wpdb->prepare('SELECT posted_data FROM %i WHERE id=%d AND company_id=%d',$table,$legacy_lock,$company)));
    $legacy_data['lock']=true;$wpdb->update($table,array('posted_data'=>serialize($legacy_data)),array('id'=>$legacy_lock,'company_id'=>$company));
    $ok('legacy top-level lock row releases without receipt',$tzsem_plugin->update_status($legacy_lock,'Cancelled')&&'Cancelled'===$status($legacy_lock)&&0===$count($legacy_lock,'booking.cancelled'));
    // Use actual due appointment windows, not future bookings passed directly to a cron worker.
    $make_due=static function($id,$kind,$shift=0)use($wpdb,$table,$company){
        $tz=wp_timezone();$now=time();$point=(int)(floor($now/60)*60)-60+$shift;
        $start='reminder'===$kind?$point+HOUR_IN_SECONDS:$point-HOUR_IN_SECONDS-60;
        $end=$start+60;$date=wp_date('Y-m-d',$start,$tz);
        $end_label=wp_date('Y-m-d',$end,$tz)===$date?wp_date('H:i',$end,$tz):'24:00';
        $data=TZSEM_Stored_Data::decode_booking($wpdb->get_var($wpdb->prepare('SELECT posted_data FROM %i WHERE id=%d AND company_id=%d',$table,$id,$company)));
        $data['apps'][0]['date']=$date;$data['apps'][0]['slot']=wp_date('H:i',$start,$tz).'/'.$end_label;
        $wpdb->update($table,array('posted_data'=>serialize($data)),array('id'=>$id,'company_id'=>$company));
    };
    $rid = $seed(array(''));$make_due($rid,'reminder');
    update_option( $active_option, array_values( array_unique( array_merge( is_array( $old_active ) ? $old_active : array(), array( 'tzsem-Reminder', 'tzsem-FollowUp' ) ) ) ), false );
    TZSEM_Addon_Support::save_form_settings('reminder',$form,$defaults,$defaults);
    TZSEM_Addon_Support::save_form_settings('followup',$form,$defaults,$defaults);
    wp_set_current_user(0);
    $mail_calls = 0;
    $deliver = static function($booking,$key='reminder') use ($defaults,$company) {
        return TZSEM_Timed_Notices::deliver($key,$booking,0,array(''),$defaults,$company);
    };
    $r = $deliver($rid);
    $ok( 'rejected email never counts an accepted reminder', false===$r && 1===$mail_calls && 0===$count($rid,'booking.reminder_delivered') );
    $accept = true;
    $ok( 'accepted mail produces one local receipt', $deliver($rid) && 2===$mail_calls && 1===$count($rid,'booking.reminder_delivered') );
    $ok( 'replayed accepted reminder suppresses duplicate mail and preserves original outcome', ! $deliver($rid) && 2===$mail_calls && 1===$count($rid,'booking.reminder_delivered') );
    $follow=$seed(array(''));$make_due($follow,'followup');
    $ok( 'only due follow-up sends, acceptance does not count a reminder', $deliver($follow,'followup') && 3===$mail_calls && 0===$count($follow,'booking.reminder_delivered') );
    $make_due($rid,'reminder',-60);
    $ok( 'new due appointment window has a distinct accepted reminder outcome', $deliver($rid) && 4===$mail_calls && 2===$count($rid,'booking.reminder_delivered') );
    $mail_failure = $seed(array(''));$make_due($mail_failure,'reminder');
    add_filter('query',$deny);
    $result = $deliver($mail_failure);
    remove_filter('query',$deny);
    $ok( 'accepted mail stays accepted even if accounting write fails; no false receipt', $result && 5===$mail_calls && 0===$count($mail_failure,'booking.reminder_delivered') && !$deliver($mail_failure) && 5===$mail_calls );
    $pending = $seed(array('Pending'));
    $ok( 'pending and foreign scope refuse before mail', false===$deliver($pending) && false===TZSEM_Timed_Notices::deliver('reminder',$rid,0,array(''),$defaults,$company+1) && 5===$mail_calls );
    wp_set_current_user( 1 );
    ob_start();
    TZSEM_AI_Services_Page::render();
    $activity_html = ob_get_clean();
    $ok( 'Intelligence reports mail acceptance, not confirmed recipient delivery, without changing stored task identity',
        false !== strpos( $activity_html, 'Reminders accepted for sending' ) &&
        false !== strpos( $activity_html, 'recipient delivery is not confirmed' ) &&
        false === strpos( $activity_html, 'Reminders delivered' ) &&
        2 === $count( $rid, 'booking.reminder_delivered' ) );
} finally {
    remove_filter('pre_wp_mail',$mail,PHP_INT_MAX);
    $_POST=$original_post;
    if ( null === $original_request ) { unset($_SERVER['REQUEST_METHOD']); } else { $_SERVER['REQUEST_METHOD']=$original_request; }
    if ( $old === $default ) { delete_option($option); } else { update_option($option,$old); }
    if ( $old_follow === $default ) { delete_option($follow_option); } else { update_option($follow_option,$old_follow); }
    if ( $old_active === $default ) { delete_option( $active_option ); } else { update_option( $active_option, $old_active, false ); }
    foreach ( $ids as $id ) {
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE company_id=%d AND (task_key=%s OR task_key LIKE %s)', $outbox,$company,'booking:confirmed:'.$id,$wpdb->esc_like('booking:reminder:'.$id.':').'%'));
        $wpdb->delete($outbox,array('company_id'=>$company,'task_key'=>'booking:cancelled:'.$id.':local-status'));
        $wpdb->delete($table,array('company_id'=>$company,'formid'=>$form,'id'=>$id));
        TZSEM_Timed_Notice_Attempt::forget_deleted_booking($id);
    }
    $wpdb->delete($forms,array('id'=>$form,'company_id'=>$company));
}
echo "Summary: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
