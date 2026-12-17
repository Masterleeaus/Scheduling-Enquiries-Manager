<?php
/** Local reporting summary is separate from hosted ledger counts and uses known outcome states. */
function tzsem_test_intelligence_delivery_summary() {
    require_once dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-smart-task-outbox.php';
    $summary = TZSEM_Smart_Task_Outbox::summarize_delivery_rows( array(
        array( 'task_type' => 'booking.confirmed', 'state' => 'accepted', 'total' => '3', 'retrying' => '0' ),
        array( 'task_type' => 'booking.confirmed', 'state' => 'pending', 'total' => '2', 'retrying' => '1' ),
        array( 'task_type' => 'call.callback_completed', 'state' => 'leased', 'total' => '1', 'retrying' => '0' ),
        array( 'task_type' => 'unknown', 'state' => 'accepted', 'total' => '99' ),
    ) );
    tzsem_assert_same( 3, $summary['accepted'], 'only known accepted reports count' );
    tzsem_assert_same( 2, $summary['pending'], 'pending reports remain separate' );
    tzsem_assert_same( 1, $summary['leased'], 'leased reports remain separate' );
    tzsem_assert_same( 1, $summary['retrying'], 'retrying is a subset of pending' );
    tzsem_assert_same( 2, count( $summary['types'] ), 'unknown types are ignored' );
}
