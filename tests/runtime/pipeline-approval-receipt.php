<?php
/** Real WordPress/DB fixture for the pipeline's atomic confirmation receipt; synthetic forms only. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb;
$mode = getenv( 'TZSEM_APPROVAL_MODE' );
$form = (int) getenv( 'TZSEM_AUTHORITY_FORM' );
$id = (int) getenv( 'TZSEM_APPROVAL_ID' );
$marker = getenv( 'TZSEM_AUTHORITY_MARKER' );
$company = (int) TZSEM_Scoped_Store::company_id();
$forms = $wpdb->prefix . TZSEM_Tables::FORMS;
$bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$receipt = TZSEM_Smart_Task_Outbox::table();
$notifications = $wpdb->prefix . TZSEM_Pipeline_Notification_Outbox::TABLE;
$name = $wpdb->get_var( $wpdb->prepare( 'SELECT form_name FROM %i WHERE company_id=%d AND id=%d', $forms, $company, $form ) );
if ( ! is_string( $name ) || 0 !== strpos( $name, 'TZSEM synthetic authority race ' ) ) { WP_CLI::error( 'Not a synthetic calendar' ); }
if ( 'pending' === $mode ) {
    $r = TZSEM_Pipeline::intake( $form, array( 'slot'=>gmdate('Y-m-d', time()+40*DAY_IN_SECONDS) . ' 10:00', 'name'=>'Synthetic approval', 'email'=>'synthetic-approval@example.test', 'service_type'=>'test' ), 'scheduling' );
    $id = (int) ( $r['booking_id'] ?? 0 );
    if ( ! $id || ! TZSEM_Pipeline::move( $id, TZSEM_Pipeline_Rules::PROCESSED, 'test' ) ) { WP_CLI::error( 'Could not create processed fixture' ); }
    echo 'APPROVAL_ID=' . $id . "\n"; exit;
}
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d AND formid=%d AND company_id=%d', $bookings, $id, $form, $company ) );
if ( ! is_object( $row ) ) { WP_CLI::error( 'Not a fixture booking' ); }
$parsed = TZSEM_Stored_Data::decode_booking( $row->posted_data );
if ( 'snapshot' === $mode ) {
    $state = TZSEM_Pipeline::state_of( $id );
    $count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_type=%s AND task_key=%s', $receipt, $company, 'booking.confirmed', 'booking:confirmed:' . $id ) );
    $notice = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d AND booking_id=%d', $notifications, $company, $id ) );
    echo 'APPROVAL_SNAPSHOT=' . $state . ':' . $parsed['apps'][0]['cancelled'] . ':' . $count . ':' . $notice . "\n"; exit;
}
if ('overlap'===$mode || 'malformed'===$mode) {
    // Seed a historical conflicting/corrupt reservation to exercise live approval, not a new public write.
    $app=$parsed['apps'][0];
    if ('overlap'===$mode) {
        $other=array('apps'=>array(array('id'=>1,'date'=>$app['date'],'slot'=>'10:30/11:30','field'=>'fieldname1','serviceindex'=>0,'sid'=>'test','cancelled'=>'','quant'=>1)));
        $payload=serialize($other);
    } else { $payload='invalid stored booking envelope'; }
    $wpdb->insert($bookings,array('company_id'=>$company,'formid'=>$form,'time'=>current_time('mysql'),'notifyto'=>'','ipaddr'=>'','posted_data'=>$payload,'data'=>'legacy overlap test','whoadded'=>'1'));
    exit;
}
if ( 'cleanup' === $mode ) {
    $wpdb->delete( $receipt, array( 'company_id'=>$company, 'task_type'=>'booking.confirmed','task_key'=>'booking:confirmed:' . $id ) );
    $wpdb->delete( $notifications, array( 'company_id'=>$company,'booking_id'=>$id ) ); exit;
}
if ( 'cancel' === $mode ) {
    $parsed['apps'][0]['cancelled'] = 'Cancelled by customer';
    $wpdb->update( $bookings, array('posted_data'=>serialize($parsed)), array('id'=>$id,'formid'=>$form,'company_id'=>$company) ); exit;
}
if ( 'approve_hold' === $mode || 'approve_fail' === $mode ) {
    add_filter( 'query', static function( $query ) use ( $receipt, $marker, $mode ) {
        if ( 0 === strpos( $query, 'INSERT INTO `' . $receipt . '`' ) ) {
            if ( 'approve_fail' === $mode ) { return 'UPDATE `' . $receipt . '` SET state=state WHERE 1=0'; }
            file_put_contents( $marker, 'locked' ); usleep( 2000000 );
        }
        return $query;
    } );
}
$r = TZSEM_Pipeline::approve( $id, 'staff:test', 'Synthetic approved fixture' );
echo 'APPROVAL_RESULT=' . ( ! empty($r['ok']) ? 'success' : ( $r['error'] ?? 'failed' ) ) . "\n";
