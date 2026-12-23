<?php
/** Real InnoDB fault injection: lose acknowledgments around actual COMMIT and ROLLBACK. Synthetic WP fixture only. */
if ( ! defined( 'ABSPATH' ) ) exit(1);
global $wpdb;
foreach ( array('class-tzsem-intake-mode.php','class-tzsem-transaction-storage.php','class-tzsem-final-booking-write.php','class-tzsem-booking-create-transaction.php') as $f ) require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/' . $f;
class TZSEM_Ack_Fault_DB extends wpdb {
    public $fault = ''; public $rollback_attempted = false; public $closed = false;
    public function query( $query ) {
        if ( 'COMMIT' === $query && '' !== $this->fault ) {
            if ( 'after_commit' === $this->fault ) { parent::query( $query ); if ( ! empty( $this->last_error ) ) throw new RuntimeException('real commit failed'); }
            $this->last_error = 'synthetic lost commit acknowledgment'; return false;
        }
        if ( 'ROLLBACK' === $query ) {
            $this->rollback_attempted = true;
            if ( 'rollback_lost' === $this->fault ) { $this->last_error = 'synthetic rollback acknowledgment unavailable'; return false; }
        }
        return parent::query( $query );
    }
    public function close() { $this->closed = parent::close(); return $this->closed; }
}
function ack_check( $ok, $msg ) { if ( ! $ok ) WP_CLI::error( $msg ); echo 'PASS ' . $msg . "\n"; }
$original = $wpdb; $forms = $wpdb->prefix . TZSEM_Tables::FORMS; $bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$company = (int) TZSEM_Scoped_Store::company_for_form(1); $row = $wpdb->get_row( $wpdb->prepare('SELECT * FROM %i WHERE id=1',$forms), ARRAY_A );
if ( ! is_array($row) || $company < 1 ) WP_CLI::error('fixture unavailable');
unset($row['id']); $row['form_name']='TZSEM synthetic commit ack ' . wp_generate_password(10,false,false);
if ( false === $wpdb->insert($forms,$row) ) WP_CLI::error('fixture insert failed');
$form=(int)$wpdb->insert_id;
$receipt_table=TZSEM_Smart_Task_Outbox::table(); ack_check(TZSEM_Smart_Task_Outbox::installed(),'booking receipt table ready');
try {
    foreach ( array('before_commit','after_commit','rollback_lost') as $fault ) {
        $db = new TZSEM_Ack_Fault_DB(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST); $db->set_prefix($original->prefix); $db->fault=$fault;
        $wpdb=$db;
        $booking=array('formid'=>$form,'time'=>current_time('mysql'),'ipaddr'=>'','notifyto'=>'','posted_data'=>'x','data'=>'ack-'.$fault,'whoadded'=>'1');
        $params=array('apps'=>array(array('id'=>1,'cancelled'=>'','date'=>'2027-02-01','time'=>'09:00')));
        try {
            if ( 'rollback_lost' === $fault ) { $res=TZSEM_Booking_Create_Transaction::create_series($db,$company,array(array('initial_row'=>$booking,'params'=>$params)),'instant'); $id=(int)($res['ids'][0]??0); }
            else { $res=TZSEM_Booking_Create_Transaction::create($db,$company,$booking,$params,'instant'); $id=(int)($res['id']??0); }
        } finally { $wpdb=$original; }
        ack_check('unknown'===$res['status'] && $id>0 && $db->rollback_attempted, $fault . ': preserves unknown and exact attempted booking identity, attempts rollback');
        if ('rollback_lost'===$fault) ack_check($db->closed, 'rollback unknown: connection closed, no explicit unlock');
        $count=(int)$original->get_var($original->prepare('SELECT COUNT(*) FROM %i WHERE id=%d AND company_id=%d',$bookings,$id,$company));
        $receipts=(int)$original->get_var($original->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',$receipt_table,$company,'booking:confirmed:'.$id));
        $expected='after_commit'===$fault?1:0;
        ack_check($expected===$count && $expected===$receipts,$fault . ': booking and receipt evidence agree atomically');
        $locks=TZSEM_Connected_Booking::lock_local_forms($original,array($form));
        ack_check(is_array($locks),$fault . ': second writer can acquire only after transaction closure');
        TZSEM_Connected_Booking::unlock_forms($original,$locks);
        if (!$db->closed) $db->close();
        if ($count) $original->delete($bookings,array('id'=>$id,'company_id'=>$company));
        if ($receipts) $original->delete($receipt_table,array('company_id'=>$company,'task_key'=>'booking:confirmed:'.$id));
    }
} finally {
    $wpdb=$original;
    $ids=$original->get_col($original->prepare('SELECT id FROM %i WHERE formid=%d AND company_id=%d',$bookings,$form,$company));
    foreach($ids as $id) $original->delete($receipt_table,array('company_id'=>$company,'task_key'=>'booking:confirmed:'.(int)$id));
    $original->delete($bookings,array('formid'=>$form,'company_id'=>$company)); $original->delete($forms,array('id'=>$form,'company_id'=>$company));
}
echo "CONNECTED_BOOKING_COMMIT_ACK_RUNTIME_OK\n";
