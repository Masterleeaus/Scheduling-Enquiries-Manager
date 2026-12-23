<?php
/** Disposable WP-CLI fixture for real legacy admin + invoicing status races. */
if ( ! defined( 'ABSPATH' ) ) { exit(1); }
global $wpdb;
$mode = getenv('TZSEM_STATUS_MODE'); $form = (int)getenv('TZSEM_STATUS_FORM'); $id = (int)getenv('TZSEM_STATUS_ID'); $marker = getenv('TZSEM_STATUS_MARKER');
$company = (int)TZSEM_Scoped_Store::company_id();
$forms = $wpdb->prefix . TZSEM_Tables::FORMS; $bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$receipt = TZSEM_Smart_Task_Outbox::table(); $audit = TZSEM_Local_Audit::table_name();
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-create-transaction.php';
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-final-booking-write.php';
$engine = new TZSEM_Scheduling_Plugin();
if ( 'setup' === $mode ) {
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=1 AND company_id=%d', $forms, $company), ARRAY_A);
    if (!is_array($row)) { WP_CLI::error('Missing default synthetic form source'); }
    unset($row['id']);
    $row['form_name']='TZSEM status authority synthetic ' . bin2hex(random_bytes(8));
    $row['form_structure']=wp_json_encode(array(array((object)array('ftype'=>'fapp','name'=>'fieldname1','services'=>array((object)array('name'=>'Synthetic service','idx'=>'status-test','duration'=>60,'capacity'=>1,'pb'=>0,'pa'=>0,'ohindex'=>0)))),array()));
    if (1!==$wpdb->insert($forms,$row)) { WP_CLI::error('Cannot clone calendar'); }
    echo 'STATUS_FORM='.(int)$wpdb->insert_id."\n"; exit;
}
$name=$wpdb->get_var($wpdb->prepare('SELECT form_name FROM %i WHERE id=%d AND company_id=%d',$forms,$form,$company));
if (!is_string($name) || 0!==strpos($name,'TZSEM status authority synthetic ')) { WP_CLI::error('Not a synthetic test form'); }
if ('pipeline'===$mode) {
    $r=TZSEM_Pipeline::intake($form,array('slot'=>gmdate('Y-m-d',time()+40*DAY_IN_SECONDS).' 11:00','name'=>'Synthetic pipeline','service_type'=>'test'),'scheduling');
    $id=(int)($r['booking_id']??0);
    if (!$id || !TZSEM_Pipeline::move($id,TZSEM_Pipeline_Rules::PROCESSED,'test')) { WP_CLI::error('Pipeline fixture refused'); }
    echo 'STATUS_ID='.$id."\n"; exit;
}
if ('create'===$mode || 'overlap'===$mode || 'cancelled'===$mode || 'closed'===$mode || 'multi'===$mode) {
    $status='cancelled'===$mode?'Cancelled':'Pending';
    $slot='overlap'===$mode?'09:30/10:30':('closed'===$mode?'20:00/21:00':'09:00/10:00');
    $app=array('id'=>1,'cancelled'=>$status,'serviceindex'=>0,'sid'=>'status-test','service'=>'Synthetic service','duration'=>60,'price'=>0,'date'=>gmdate('Y-m-d',time()+30*DAY_IN_SECONDS),'slot'=>$slot,'field'=>'fieldname1','quant'=>1);
    $data=array('apps'=>array($app),'app_status_1'=>$status,'name'=>'Synthetic status authority','email'=>'authority@example.test');
    if ('multi'===$mode) { $second=$app; $second['id']=2; $second['slot']='10:00/11:00'; $data['apps'][]=$second; $data['app_status_2']=$status; }
    $row=array('formid'=>$form,'time'=>current_time('mysql'),'ipaddr'=>'','notifyto'=>'','posted_data'=>'x','data'=>'Synthetic status authority','whoadded'=>'1');
    $r=TZSEM_Booking_Create_Transaction::create($wpdb,$company,$row,$data,'instant');
    if ('success'!==$r['status']) { WP_CLI::error('Fixture create refused'); }
    echo 'STATUS_ID='.(int)$r['id']."\n";exit;
}
if ('cleanup'===$mode) {
    $ids=$wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company));
    foreach ($ids as $booking_id) {
        $wpdb->delete($receipt,array('company_id'=>$company,'task_type'=>'booking.confirmed','task_key'=>'booking:confirmed:'.(int)$booking_id));
        $wpdb->delete($receipt,array('company_id'=>$company,'task_type'=>'booking.cancelled','task_key'=>'booking:cancelled:'.(int)$booking_id.':local-status'));
        $wpdb->delete($audit,array('company_id'=>$company,'entity_type'=>'booking','entity_id'=>(int)$booking_id));
        $wpdb->delete($wpdb->prefix.TZSEM_Tables::PIPELINE_EVENTS,array('booking_id'=>(int)$booking_id,'company_id'=>$company));
        $wpdb->delete($wpdb->prefix.TZSEM_Tables::PIPELINE,array('booking_id'=>(int)$booking_id,'company_id'=>$company));
    }
    $wpdb->delete($bookings,array('formid'=>$form,'company_id'=>$company));
    $wpdb->delete($forms,array('id'=>$form,'company_id'=>$company));exit;
}
$row=$wpdb->get_row($wpdb->prepare('SELECT posted_data FROM %i WHERE id=%d AND formid=%d AND company_id=%d',$bookings,$id,$form,$company));
if (!is_object($row)) { WP_CLI::error('Not a fixture booking'); }
if ('policy'===$mode) {
    $wpdb->update($forms,array('defaultpaidstatus'=>'Pending'),array('id'=>$form,'company_id'=>$company));
    if ('Pending'!==TZSEM_API::default_paid_status($id) || null!==TZSEM_API::default_paid_status() || null!==TZSEM_API::default_paid_status(PHP_INT_MAX)) { WP_CLI::error('Ambiguous or wrong-calendar paid status selected'); }
    echo "STATUS_POLICY=verified\n"; exit;
}
if ('snapshot'===$mode) {
    $data=TZSEM_Stored_Data::decode_booking($row->posted_data);
    $count=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,'booking:confirmed:'.$id));
    $audits=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND entity_type=%s AND entity_id=%d',$audit,$company,'booking',$id));
    $completed=$wpdb->get_var($wpdb->prepare('SELECT completed_at FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,'booking:confirmed:'.$id));
    echo 'STATUS_SNAPSHOT='.$data['apps'][0]['cancelled'].':'.$count.':'.$audits."\n";
    echo 'STATUS_RECEIPT_TIME='.(string)$completed."\n";
    echo 'STATUS_CANCEL_RECEIPTS='.(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,'booking:cancelled:'.$id.':local-status'))."\n";
    if (isset($data['apps'][1])) { echo 'STATUS_SECOND='.$data['apps'][1]['cancelled']."\n"; } exit;
}
if ('api_hold'===$mode || 'api_fail'===$mode) {
    add_filter('query',static function($query) use($receipt,$mode,$marker) {
        if (0===strpos($query,'INSERT INTO `'.$receipt.'`')) {
            if ('api_fail'===$mode) { return 'UPDATE `'.$receipt.'` SET state=state WHERE 1=0'; }
            file_put_contents($marker,'locked');usleep(2000000);
        }
        return $query;
    });
}
// Suppress actual provider/mail even when status hooks run after commit. Receipt is local-only.
add_filter('pre_wp_mail',static function(){return true;},PHP_INT_MIN);
add_filter('pre_http_request',static function(){return new WP_Error('fixture_no_network');},PHP_INT_MIN);
if (0===strpos($mode,'api')) {
    $r=TZSEM_API::set_booking_status($id,'api_pending'===$mode?'Pending':'Approved');
    echo 'STATUS_RESULT='.(is_wp_error($r)?$r->get_error_code():(!empty($r['changed'])?'changed':'noop'))."\n";
} else {
    $_SERVER['REQUEST_METHOD']='POST'; $_POST['anonce']=wp_create_nonce('tz_sem_actions_booking');
    $r=$engine->update_status($id,'admin_pending'===$mode?'Pending':('admin_cancel'===$mode?'Cancelled':''),'admin_first'===$mode?0:('admin_second'===$mode?1:-1));
    echo 'STATUS_RESULT='.($r?'changed':'refused')."\n";
}
