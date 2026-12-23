<?php
/** Real InnoDB acknowledgment failures for both local approval owners, synthetic data only. */
if ( ! defined('ABSPATH') ) exit(1);
global $wpdb;
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-final-booking-write.php';
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-create-transaction.php';
class TZSEM_Local_Status_Ack_DB extends wpdb {
    public $fault=''; public $rollback_attempted=false; public $closed=false; public $explicit_unlock=false;
    public function query($query) {
        if ( 'COMMIT'===$query && ''!==$this->fault ) {
            if ('after_commit'===$this->fault) { parent::query($query); if(!empty($this->last_error)) throw new RuntimeException('real commit failed'); }
            $this->last_error='synthetic unknown commit'; return false;
        }
        if ('ROLLBACK'===$query) {
            $this->rollback_attempted=true;
            if ('rollback_lost'===$this->fault){$this->last_error='synthetic unknown rollback';return false;}
        }
        if(false!==strpos($query,'RELEASE_LOCK(')){$this->explicit_unlock=true;}
        return parent::query($query);
    }
    public function close(){ $this->closed=parent::close(); return $this->closed; }
}
function status_ack_check($ok,$label){if(!$ok){WP_CLI::error($label);} echo 'PASS '.$label."\n";}
$original=$wpdb; $forms=$wpdb->prefix.TZSEM_Tables::FORMS; $bookings=$wpdb->prefix.TZSEM_Tables::BOOKINGS;
$company=(int)TZSEM_Scoped_Store::company_for_form(1); $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=1 AND company_id=%d',$forms,$company),ARRAY_A);
if(!is_array($row)||$company<1){WP_CLI::error('fixture calendar unavailable');}
unset($row['id']);$row['form_name']='TZSEM synthetic status-ack '.wp_generate_password(10,false,false);
$row['form_structure']=wp_json_encode(array(array(array('ftype'=>'fapp','name'=>'fieldname1','services'=>array(array('name'=>'Synthetic service','idx'=>'status-ack','duration'=>60,'capacity'=>1,'pb'=>0,'pa'=>0,'ohindex'=>0)))),array()));
if(1!==$wpdb->insert($forms,$row)){WP_CLI::error('fixture calendar create failed');}
$form=(int)$wpdb->insert_id; $receipt=TZSEM_Smart_Task_Outbox::table();$audit=TZSEM_Local_Audit::table_name();$notification=$wpdb->prefix.TZSEM_Pipeline_Notification_Outbox::TABLE;
try{
    $day=40;
    foreach(array('legacy','legacy_cancel','pipeline') as $owner){
        foreach(array('before_commit','after_commit','rollback_lost') as $fault){
            $date=gmdate('Y-m-d',time()+$day++*DAY_IN_SECONDS);
            if('pipeline'!==$owner){
                $app=array('id'=>1,'date'=>$date,'slot'=>'09:00/10:00','cancelled'=>'Pending','field'=>'fieldname1','serviceindex'=>0,'sid'=>'status-ack','service'=>'Synthetic service','duration'=>60,'quant'=>1,'price'=>0);
                $booking=array('formid'=>$form,'time'=>current_time('mysql'),'ipaddr'=>'','notifyto'=>'','posted_data'=>'x','data'=>'synthetic local ack','whoadded'=>'1');
                $r=TZSEM_Booking_Create_Transaction::create($wpdb,$company,$booking,array('apps'=>array($app),'app_status_1'=>'Pending'),'instant');
                $id=(int)($r['id']??0);
            }else{
                $r=TZSEM_Pipeline::intake($form,array('slot'=>$date.' 09:00','name'=>'Synthetic Pipeline','service_type'=>'test'),'scheduling');
                $id=(int)($r['booking_id']??0);
                status_ack_check($id>0&&TZSEM_Pipeline::move($id,TZSEM_Pipeline_Rules::PROCESSED,'test'),'synthetic pipeline processed');
            }
            if(!$id){WP_CLI::error('fixture booking create failed');}
            $db=new TZSEM_Local_Status_Ack_DB(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);$db->set_prefix($original->prefix);$db->fault=$fault;
            $wpdb=$db;
            try{
                if('pipeline'!==$owner){$result=TZSEM_API::set_booking_status($id,'legacy_cancel'===$owner?'Cancelled':'Approved');$unknown=is_wp_error($result)&&'tzsem_commit_outcome_unknown'===$result->get_error_code();}
                else{$result=TZSEM_Pipeline::approve($id,'staff:test','synthetic ack');$unknown='commit_outcome_unknown'===($result['error']??null);}
            }finally{$wpdb=$original;}
            status_ack_check($unknown&&$db->rollback_attempted,$owner.' '.$fault.' reports unknown and attempts rollback');
            if('rollback_lost'===$fault){status_ack_check($db->closed&&!$db->explicit_unlock,$owner.' rollback unknown closes connection without explicit unlock');}
            $data=TZSEM_Stored_Data::decode_booking($original->get_var($original->prepare('SELECT posted_data FROM %i WHERE id=%d AND company_id=%d',$bookings,$id,$company)));
            $key='legacy_cancel'===$owner?'booking:cancelled:'.$id.':local-status':'booking:confirmed:'.$id;
            $count=(int)$original->get_var($original->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,$key));
            $target='after_commit'===$fault?1:0;
            $side='pipeline'===$owner?(int)$original->get_var($original->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND booking_id=%d',$notification,$company,$id))
                :(int)$original->get_var($original->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND entity_id=%d AND entity_type=%s',$audit,$company,$id,'booking'));
            status_ack_check(($target?('legacy_cancel'===$owner?'Cancelled':''):'Pending')===$data['apps'][0]['cancelled']&&$target===$count&&$target===$side,$owner.' '.$fault.' actual status, receipt and side evidence agree atomically');
            if('pipeline'===$owner){status_ack_check(($target?'approved':'processed')===TZSEM_Pipeline::state_of($id),$owner.' '.$fault.' actual pipeline state agrees');}
            if('legacy_cancel'===$owner && 'after_commit'===$fault){
                $stamp=$original->get_var($original->prepare('SELECT completed_at FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,$key));
                // Real prior COMMIT succeeded but the caller never received ACK. Reload and repeat the same status through the audited API.
                $retry=TZSEM_API::set_booking_status($id,'Cancelled');
                status_ack_check(!is_wp_error($retry)&&empty($retry['changed'])&&1===(int)$original->get_var($original->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,$key))&&$stamp===$original->get_var($original->prepare('SELECT completed_at FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,$key)),'lost cancellation COMMIT acknowledgement, explicit same-state retry retains one immutable receipt');
            }
            $capacity=false;
            $attempts='rollback_lost'===$fault?20:1;
            for($attempt=0;$attempt<$attempts && false===$capacity;$attempt++){
                $capacity=TZSEM_Capacity_Lock::acquire($original,$form,0);
                if(false===$capacity&&$attempt+1<$attempts){usleep(50000);}
            }
            $authority=TZSEM_Connected_Booking::lock_local_forms($original,array($form));
            status_ack_check(is_array($capacity)&&is_array($authority),$owner.' '.$fault.' second writer acquires only after closure');
            TZSEM_Connected_Booking::unlock_forms($original,$authority);TZSEM_Capacity_Lock::release($original,$capacity);
            if(!$db->closed){$db->close();}
        }
    }
}finally{
    $wpdb=$original;
    $ids=$original->get_col($original->prepare('SELECT id FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company));
    foreach($ids as $id){
        $id=(int)$id;$original->delete($receipt,array('company_id'=>$company,'task_key'=>'booking:confirmed:'.$id));
        $original->delete($receipt,array('company_id'=>$company,'task_key'=>'booking:cancelled:'.$id.':local-status'));
        $original->delete($audit,array('company_id'=>$company,'entity_type'=>'booking','entity_id'=>$id));
        $original->delete($notification,array('company_id'=>$company,'booking_id'=>$id));
        $original->delete($wpdb->prefix.TZSEM_Tables::PIPELINE_EVENTS,array('company_id'=>$company,'booking_id'=>$id));
        $original->delete($wpdb->prefix.TZSEM_Tables::PIPELINE,array('company_id'=>$company,'booking_id'=>$id));
    }
    $original->delete($bookings,array('company_id'=>$company,'formid'=>$form));$original->delete($forms,array('company_id'=>$company,'id'=>$form));
}
echo "LOCAL_STATUS_COMMIT_ACK_RUNTIME_OK\n";
