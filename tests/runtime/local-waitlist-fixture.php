<?php
/** Synthetic fixture: actual current portal session, source booking and local write authority. */
if (!defined('ABSPATH')) { exit(1); }
global $wpdb;
$mode=(string)getenv('TZSEM_WL_MODE');$form=(int)getenv('TZSEM_WL_FORM');$id=(int)getenv('TZSEM_WL_ID');$email=(string)getenv('TZSEM_WL_EMAIL');$rev=(string)getenv('TZSEM_WL_REV');$marker=(string)getenv('TZSEM_WL_MARKER');
$company=(int)TZSEM_Scoped_Store::company_id();
$forms=$wpdb->prefix.TZSEM_Tables::FORMS;$bookings=$wpdb->prefix.TZSEM_Tables::BOOKINGS;$receipt=TZSEM_Smart_Task_Outbox::table();
require_once WP_PLUGIN_DIR.'/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-create-transaction.php';
require_once WP_PLUGIN_DIR.'/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-final-booking-write.php';
function wl_assert($ok,$msg){if(!$ok){WP_CLI::error($msg);}}
class TZSEM_Waitlist_Close_Fault_DB extends wpdb {
    public $rollback_attempted=false; public $close_attempted=false; public $explicit_unlock=false;
    public function query($query) {
        if ('COMMIT'===$query){$this->last_error='synthetic commit unknown';return false;}
        if ('ROLLBACK'===$query){$this->rollback_attempted=true;$this->last_error='synthetic rollback unknown';return false;}
        if (false!==strpos($query,'RELEASE_LOCK(')){$this->explicit_unlock=true;}
        return parent::query($query);
    }
    public function close(){ $this->close_attempted=true; return false; }
    public function fixture_close(){return parent::close();}
}
if ( 'gate_disabled'===$mode || 'gate_enabled'===$mode ) {
    $enabled='gate_enabled'===$mode;
    wl_assert($enabled===TZSEM_Local_Waitlist::enabled(),'unexpected strict waitlist opt-in');
    $hooks=array(
        'tzsem_client_portal_sections'=>'render_portal',
        'admin_menu'=>'menu',
        'admin_post_'.TZSEM_Local_Waitlist::ACTION=>'customer_post',
        'admin_post_nopriv_'.TZSEM_Local_Waitlist::ACTION=>'customer_post',
        'admin_post_'.TZSEM_Local_Waitlist::OWNER_ACTION=>'owner_post',
    );
    foreach($hooks as $hook=>$method){wl_assert($enabled===(false!==has_action($hook,array('TZSEM_Local_Waitlist',$method))),'unexpected waitlist hook '.$hook);}
    if(!$enabled){
        foreach(array(TZSEM_Local_Waitlist::join(0,true),TZSEM_Local_Waitlist::offer(0,'2030-01-01','11:00',''),TZSEM_Local_Waitlist::accept(0,'',true),TZSEM_Local_Waitlist::withdraw(0,'')) as $r){
            wl_assert('disabled'===($r['error']??null),'direct disabled action authorized');
        }
    }
    echo 'WL_GATE='.($enabled?'enabled':'disabled')."
";exit;
}
if ('setup'===$mode){
    $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=1 AND company_id=%d',$forms,$company),ARRAY_A);wl_assert(is_array($row),'missing source calendar');
    unset($row['id']);$row['form_name']='TZSEM synthetic local waitlist '.bin2hex(random_bytes(8));
    $row['form_structure']=wp_json_encode(array(array(
      array('ftype'=>'fapp','name'=>'fieldname1','services'=>array(array('name'=>'Synthetic waitlist service','idx'=>'wl-test','price'=>0,'duration'=>60,'capacity'=>1,'pb'=>0,'pa'=>0,'ohindex'=>0))),
      array('ftype'=>'ftext','name'=>'name','title'=>'Name','required'=>true),
      array('ftype'=>'femail','name'=>'email','title'=>'Email','required'=>true)
    ),array()));
    $row['cu_user_email_field']='email'; wl_assert(1===$wpdb->insert($forms,$row),'cannot create calendar');echo 'WL_FORM='.(int)$wpdb->insert_id."\n";exit;
}
$name=$wpdb->get_var($wpdb->prepare('SELECT form_name FROM %i WHERE id=%d AND company_id=%d',$forms,$form,$company));
wl_assert(is_string($name)&&0===strpos($name,'TZSEM synthetic local waitlist '),'not a synthetic calendar');
if ('cleanup'===$mode){
    $ids=$wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company));
    foreach($ids as $bid){$wpdb->delete($receipt,array('company_id'=>$company,'task_key'=>'booking:confirmed:'.(int)$bid));$wpdb->delete($receipt,array('company_id'=>$company,'task_key'=>'booking:waitlist:'.(int)$bid));$wpdb->delete($receipt,array('company_id'=>$company,'task_key'=>'booking:cancelled:'.(int)$bid.':local-status'));}
    $wpdb->delete($bookings,array('company_id'=>$company,'formid'=>$form));$wpdb->delete($forms,array('company_id'=>$company,'id'=>$form));exit;
}
wl_assert((bool)preg_match('/^[a-z0-9.-]+@example\.test$/D',$email),'non-synthetic email');
$day=gmdate('Y-m-d',time()+40*DAY_IN_SECONDS);
if('source'===$mode){
    $app=array('id'=>1,'cancelled'=>'Cancelled','serviceindex'=>0,'sid'=>'wl-test','service'=>'Synthetic waitlist service','duration'=>60,'price'=>0,'date'=>$day,'slot'=>'09:00/10:00','field'=>'fieldname1','quant'=>1);
    $row=array('formid'=>$form,'time'=>current_time('mysql'),'ipaddr'=>'','notifyto'=>$email,'posted_data'=>'x','data'=>'Synthetic source','whoadded'=>'1');
    $r=TZSEM_Booking_Create_Transaction::create($wpdb,$company,$row,array('apps'=>array($app),'name'=>'Synthetic Customer','email'=>$email,'app_status_1'=>'Cancelled'),'instant');
    wl_assert('success'===$r['status'],'source creation refused');echo 'WL_ID='.(int)$r['id']."\n";exit;
}
$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d AND company_id=%d AND formid=%d',$bookings,$id,$company,$form));wl_assert(is_object($row),'not a fixture booking');
$data=TZSEM_Stored_Data::decode_booking($row->posted_data);$meta=$data[TZSEM_Local_Waitlist::KEY]??null;
if('snapshot'===$mode){
    $all=$wpdb->get_results($wpdb->prepare('SELECT id,posted_data FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company));
    $count=0;$confirmed=0;$filled=0;$new=0;
    foreach($all as $r){$p=TZSEM_Stored_Data::decode_booking($r->posted_data);if((int)($p['tzsem_waitlist_source']??0)!==$id){continue;}$count++;$new=(int)$r->id;
      $confirmed+=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,'booking:confirmed:'.$new));
      $filled+=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',$receipt,$company,'booking:waitlist:'.$new));
    }
    echo 'WL_STATE='.($meta['state']??'none')."\n".'WL_REV='.($meta['rev']??'')."\n".'WL_COUNTS='.$count.':'.$confirmed.':'.$filled."\n".'WL_NEW='.$new."\n";exit;
}
if('forge'===$mode){
    $data[TZSEM_Local_Waitlist::KEY]=array('state'=>'offered','rev'=>str_repeat('a',32),'sig'=>str_repeat('b',64));
    $wpdb->update($bookings,array('posted_data'=>serialize($data)),array('id'=>$id,'company_id'=>$company,'formid'=>$form));exit;
}
if('expire'===$mode){
    // Inject an already-expired signed fixture state through the exact metadata writer; production has no expiry override.
    $row->waitlist_email=$email;$row->waitlist_data=$data;
    $meta['expires_at']=time()-1;
    $save=new ReflectionMethod('TZSEM_Local_Waitlist','save');$save->setAccessible(true);
    wl_assert($save->invoke(null,$row,$meta),'expiry fixture failed');exit;
}
if('export'===$mode){
    $r=TZSEM_Privacy_Exporter::export($email);
    $json=wp_json_encode($r);
    wl_assert(false!==strpos($json,'Waitlist state')&&false!==strpos($json,'Waitlist new booking reference')&&false===strpos($json,$meta['sig']??'no-signature-found'),'privacy export missed or exposed internal state');
    echo "WL_EXPORT=verified\n";exit;
}
if('erase_off'===$mode){
    wl_assert(!TZSEM_Local_Waitlist::enabled() && 'accepted'===($meta['state']??null),'expected existing accepted state while feature off');
    $accepted=(int)($meta['accepted_id']??0);
    wl_assert($accepted>0,'missing accepted reference');
    $r=TZSEM_Privacy_Exporter::erase($email,1);
    wl_assert(!empty($r['items_removed']),'privacy erase did not report removal');
    $count=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND id IN (%d,%d)',$bookings,$company,$id,$accepted));
    wl_assert(0===$count,'feature-off privacy erase retained waitlist source or accepted booking');
    // Clean only exact synthetic receipt identities, if the privacy callback
    // leaves anonymous accounting records as intended.
    foreach(array($id,$accepted) as $bid){
        $wpdb->delete($receipt,array('company_id'=>$company,'task_key'=>'booking:confirmed:'.$bid));
        $wpdb->delete($receipt,array('company_id'=>$company,'task_key'=>'booking:waitlist:'.$bid));
        $wpdb->delete($receipt,array('company_id'=>$company,'task_key'=>'booking:cancelled:'.$bid.':local-status'));
    }
    echo "WL_ERASE_OFF=verified
";exit;
}
if('block'===$mode){
    $before=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company));
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array('tz_sem_scheduling_blockmultiple'=>'1','anonce'=>wp_create_nonce('tz_sem_actions_admin'),'bdate'=>$day,
        'selectedcalendar'=>array((string)$form),'h1'=>'11','m1'=>'00','h2'=>'12','m2'=>'00');
    (new TZSEM_Scheduling_Plugin())->block_multiple();
    $after=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company));
    wl_assert($after===$before+1,'admin blocked time not stored');echo "WL_RESULT=blocked\n";exit;
}
if('offer'===$mode || 'cancel_new'===$mode){
    if('cancel_new'===$mode){$engine=new TZSEM_Scheduling_Plugin();$_SERVER['REQUEST_METHOD']='POST';$_POST=array('anonce'=>wp_create_nonce('tz_sem_actions_booking'));$r=$engine->update_status($id,'Cancelled');echo 'WL_RESULT='.($r?'cancelled':'refused')."\n";exit;}
    $r=TZSEM_Local_Waitlist::offer($id,$day,'11:00',$rev);
} else {
    // Real portal identity resolution, with synthetic authentication scoped to this fixture's company.
    wp_set_current_user(0);
    $token=wp_generate_password(40,false,false);
    set_transient(TZSEM_Client_Portal::token_key(TZSEM_Client_Portal::SESSION_PREFIX,$token),array('email'=>$email,'company_id'=>$company),TZSEM_Client_Portal::SESSION_TTL);
    $_COOKIE[TZSEM_Client_Portal::COOKIE]=$token;
    if('portal'===$mode){
        $html=(new TZSEM_Client_Portal())->portal_shortcode(array());
        wl_assert(false!==strpos($html,'Accepted new booking #')&&false!==strpos($html,'Waitlist for released appointments'),'accepted source missing from portal');
        echo "WL_PORTAL=verified\n";exit;
    }
    if('http_proof'===$mode){
        $cmd='join';$refl=new ReflectionMethod('TZSEM_Local_Waitlist','proof');$refl->setAccessible(true);
        echo 'WL_COOKIE='.$token."\n".'WL_NONCE='.wp_create_nonce(TZSEM_Local_Waitlist::ACTION)."\n".'WL_PROOF='.$refl->invoke(null,$cmd,$id,'')."\n";exit;
    }
    if('accept_before_authority'===$mode){
      $lock=TZSEM_Capacity_Lock::name($wpdb,$form,'authority');
      add_filter('query',static function($query)use($lock,$marker){if(false!==strpos($query,'GET_LOCK(')&&false!==strpos($query,$lock)){file_put_contents($marker,'locked');usleep(2000000);}return $query;});
    }
    if('accept_hold'===$mode||'accept_fail'===$mode){
      add_filter('query',static function($query)use($bookings,$receipt,$marker,$mode){
        if('accept_hold'===$mode&&0===strpos($query,'INSERT INTO `'.$bookings.'`')){file_put_contents($marker,'locked');usleep(2000000);}
        if('accept_fail'===$mode&&0===strpos($query,'INSERT INTO `'.$receipt.'`')&&false!==strpos($query,'booking.waitlist_filled')){return 'UPDATE `'.$receipt.'` SET state=state WHERE 1=0';}
        return $query;
      });
    }
    if('normal_close_fail'===$mode){
        // Exercise the normal public caller's actual capacity frame and canonical transaction.
        $before=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company));
        $original=$wpdb;$fault=new TZSEM_Waitlist_Close_Fault_DB(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);$fault->set_prefix($original->prefix);$wpdb=$fault;
        $engine=new TZSEM_Scheduling_Plugin();$engine->setId($form);
        $params=$data;unset($params[TZSEM_Local_Waitlist::KEY]);$params['apps'][0]['cancelled']='';$params['apps'][0]['slot']='15:00/16:00';$params['app_status_1']='';
        $initial=array('formid'=>$form,'time'=>current_time('mysql'),'ipaddr'=>'','notifyto'=>$email,'posted_data'=>'x','data'=>'Synthetic ordinary booking','whoadded'=>'0');
        try{
            wl_assert($engine->begin_capacity_reservation($params),'ordinary reservation unavailable');
            $r=TZSEM_Booking_Create_Transaction::create($fault,$company,$initial,$params,'instant');
            wl_assert('unknown'===($r['status']??null)&&!empty($r['authority_unresolved']),'ordinary closure not unknown');
            if (method_exists($engine,'retain_capacity_reservation')) { $engine->retain_capacity_reservation(); } // Same exact production public-submit branch; prior source has no retention.
            // A nested failed frame must not release the retained parent.
            wl_assert(!$engine->begin_capacity_reservation($params),'nested reservation unexpectedly acquired');
            $engine->finish_capacity_reservation();
            $engine->__destruct(); // Ordinary request teardown would otherwise release the parent.
        }finally{$wpdb=$original;}
        try{
            wl_assert($fault->rollback_attempted&&$fault->close_attempted&&!$fault->explicit_unlock,'ordinary unknown close must not explicitly unlock');
            wl_assert(false===TZSEM_Capacity_Lock::acquire($original,$form,0),'ordinary capacity mutex escaped unresolved transaction');
        }finally{$fault->fixture_close();}
        $lock=false;for($attempt=0;$attempt<20&&false===$lock;$attempt++){$lock=TZSEM_Capacity_Lock::acquire($original,$form,0);if(false===$lock){usleep(50000);}}wl_assert(is_array($lock),'ordinary capacity not released after actual DB termination');TZSEM_Capacity_Lock::release($original,$lock);
        wl_assert($before===(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company)),'ordinary unresolved transaction left phantom booking');
        $r=array('error'=>'unknown');
    }elseif('accept_close_fail'===$mode){
        $original=$wpdb;$fault=new TZSEM_Waitlist_Close_Fault_DB(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);$fault->set_prefix($original->prefix);$wpdb=$fault;
        try{$r=TZSEM_Local_Waitlist::accept($id,$rev,true);}
        finally{$wpdb=$original;}
        try{
            wl_assert('unknown'===($r['error']??null)&&$fault->rollback_attempted&&$fault->close_attempted&&!$fault->explicit_unlock,'unknown close must not explicitly unlock');
            wl_assert(false===TZSEM_Capacity_Lock::acquire($original,$form,0),'capacity mutex escaped unresolved transaction');
        }finally{$fault->fixture_close();}
        // The server may finish disconnect cleanup asynchronously. Before close the test above
        // strictly requires refusal; after actual close require release within a bounded 1s window.
        $lock=false;
        for($attempt=0;$attempt<20 && false===$lock;$attempt++){
            $lock=TZSEM_Capacity_Lock::acquire($original,$form,0);
            if(false===$lock){usleep(50000);}
        }
        wl_assert(is_array($lock),'capacity not released after connection termination');TZSEM_Capacity_Lock::release($original,$lock);
    }elseif('join'===$mode||'join_no_consent'===$mode){$r=TZSEM_Local_Waitlist::join($id,'join'===$mode,$rev);}
    elseif('withdraw'===$mode){$r=TZSEM_Local_Waitlist::withdraw($id,$rev);}
    elseif('forbidden_offer'===$mode){$r=TZSEM_Local_Waitlist::offer($id,$day,'11:00',$rev);}
    else{$r=TZSEM_Local_Waitlist::accept($id,$rev,'accept_no_consent'!==$mode);}
}
echo 'WL_RESULT='.(!empty($r['ok'])?$r['state']:$r['error'])."\n";
echo 'WL_RESULT_ID='.(int)($r['booking_id']??0)."\n";
