<?php
/** Disposable WP-CLI integration for transactional booking-confirmed outcomes. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb;
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-final-booking-write.php';
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-transaction-storage.php';
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-create-transaction.php';
$company = (int) TZSEM_Scoped_Store::company_id();
$table = TZSEM_Smart_Task_Outbox::table();
$bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$tag = 'confirm-receipt-' . wp_generate_password( 10, false, false );
$count = static function () use ( $wpdb, $table, $company ) {
    return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_type=%s', $table, $company, 'booking.confirmed' ) );
};
$book_count = static function () use ( $wpdb, $bookings, $company, $tag ) {
    return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d AND data=%s', $bookings, $company, $tag ) );
};
$row = array( 'formid'=>1, 'time'=>current_time('mysql'), 'ipaddr'=>'', 'notifyto'=>'', 'posted_data'=>'x', 'data'=>$tag, 'whoadded'=>'1' );
$approved = array( 'apps'=>array( array( 'id'=>1, 'cancelled'=>'', 'date'=>'2027-02-01', 'time'=>'09:00' ) ) );
$pending = $approved; $pending['apps'][0]['cancelled'] = 'Pending';
$failed = 0; $passed = 0;
$check = static function ( $name, $ok ) use ( &$failed, &$passed ) {
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
    if ( $ok ) { ++$passed; } else { ++$failed; }
};
$check( 'hourly recovery is scheduled independently of single dispatch', false !== wp_next_scheduled( TZSEM_Smart_Task_Outbox::RECOVERY_HOOK ) );
$before = $count();
$confirmed = TZSEM_Booking_Create_Transaction::create( $wpdb, $company, $row, $approved, 'instant' );
$check( 'approved booking committed with exactly one receipt', 'success' === $confirmed['status'] && $before+1 === $count() );
$receipt = $wpdb->get_row( $wpdb->prepare( 'SELECT state,task_key FROM %i WHERE company_id=%d AND task_type=%s AND task_key=%s', $table, $company, 'booking.confirmed', 'booking:confirmed:' . $confirmed['id'] ), ARRAY_A );
$check( 'receipt has exact scoped booking identity and starts pending', 'pending' === ( $receipt['state'] ?? '' ) );
// Simulate a committed booking whose one-shot wake disappeared.
wp_clear_scheduled_hook( TZSEM_Smart_Task_Outbox::HOOK );
do_action( TZSEM_Smart_Task_Outbox::RECOVERY_HOOK );
$check( 'hourly recovery drains lost wake to local-only terminal', 'local' === $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i WHERE company_id=%d AND task_key=%s', $table, $company, 'booking:confirmed:' . $confirmed['id'] ) ) );
TZSEM_Smart_Task_Outbox::dispatch();
$check( 'dispatch retry cannot create a second receipt', $before+1 === $count() );
$request = TZSEM_Booking_Create_Transaction::create( $wpdb, $company, $row, $approved, 'request' );
$check( 'pending request saved but not counted', 'success' === $request['status'] && $before+1 === $count() );
$other = TZSEM_Booking_Create_Transaction::create( $wpdb, $company, $row, $pending, 'instant' );
$check( 'non-approved appointment not counted', 'success' === $other['status'] && $before+1 === $count() );
$empty = TZSEM_Booking_Create_Transaction::create( $wpdb, $company, $row, array('apps'=>array()), 'instant' );
$check( 'quote/enquiry with no appointment not counted', 'success' === $empty['status'] && $before+1 === $count() );
$jobs = array( array('initial_row'=>$row,'params'=>$approved), array('initial_row'=>$row,'params'=>$approved) );
$series = TZSEM_Booking_Create_Transaction::create_series( $wpdb, $company, $jobs, 'instant' );
$check( 'series commits two approved bookings and two receipts', 'success' === $series['status'] && $before+3 === $count() );
$old_book_count = $book_count(); $calls = 0;
$rollback = TZSEM_Booking_Create_Transaction::create_series( $wpdb, $company, $jobs, 'instant', static function () use ( &$calls ) { return ++$calls < 2; } );
$check( 'series refusal rolls back both booking and receipt', 'failed' === $rollback['status'] && $before+3 === $count() && $old_book_count === $book_count() );
$filter = static function ( $query ) use ( $table ) {
    if ( false !== strpos( $query, 'INSERT INTO `' . $table . '`' ) ) { return 'UPDATE `' . $table . '` SET state=state WHERE 1=0'; }
    return $query;
};
add_filter( 'query', $filter );
$failed_create = TZSEM_Booking_Create_Transaction::create( $wpdb, $company, $row, $approved, 'instant' );
remove_filter( 'query', $filter );
$check( 'receipt persistence failure rolls back booking and receipt', 'failed' === $failed_create['status'] && $before+3 === $count() && $old_book_count === $book_count() );
// Remove only this test's own bookings and associated receipt keys so the shared disposable site remains stable.
$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE company_id=%d AND data=%s', $bookings, $company, $tag ) );
foreach ( $ids as $id ) {
    $wpdb->delete( $table, array( 'company_id'=>$company, 'task_type'=>'booking.confirmed', 'task_key'=>'booking:confirmed:' . (int) $id ) );
}
$wpdb->delete( $bookings, array( 'company_id'=>$company, 'data'=>$tag ) );
echo "Summary: $passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
