<?php
/**
 * Specialist: slot check. Confirms the slot is still free under the calendar's capacity lock, and asks
 * any extra jobs checks (workers, resources) through a filter. Pass leaves the booking processed.
 * Fail escalates it. Tier: specialist. Actions: check.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-agent.php';

final class TZSEM_Specialist_Slot_Check extends TZSEM_Agent {

    const NAME = 'slot-check';

    public function __construct() {
        parent::__construct( self::NAME, TZSEM_Agent_Tier::SPECIALIST );
    }

    protected function handle( $action, array $args ) {
        global $wpdb;
        if ( TZSEM_Agent_Tier::CHECK !== $action ) {
            return $this->fail( 'unsupported_action' );
        }
        $id  = isset( $args['booking_id'] ) ? (int) $args['booking_id'] : 0;
        $row = TZSEM_Pipeline::row( $id );
        if ( ! $row ) {
            return $this->fail( 'not_found' );
        }
        if ( TZSEM_Pipeline_Rules::PROCESSED !== $row->state ) {
            return array( 'ok' => true, 'passed' => false, 'state' => (string) $row->state );
        }

        $facts = TZSEM_Pipeline::details( $id );
        if ( null === $facts ) {
            TZSEM_Pipeline::move( $id, TZSEM_Pipeline_Rules::ESCALATED, 'slot_check', 'booking_unreadable', self::NAME );
            return array( 'ok' => true, 'passed' => false, 'state' => TZSEM_Pipeline::state_of( $id ) );
        }

        $lock = TZSEM_Capacity_Lock::acquire( $wpdb, $facts['formid'] );
        if ( false === $lock ) {
            // Left processed. The supervisor retries it.
            return array( 'ok' => true, 'passed' => false, 'busy' => true, 'state' => TZSEM_Pipeline_Rules::PROCESSED );
        }
        try {
            $check  = TZSEM_Pipeline_Rules::fulfilment( array(
                'occupied' => TZSEM_Pipeline::occupied_count( $facts['formid'], $facts['date'], $facts['slot'], $id ),
                'capacity' => TZSEM_Pipeline::capacity( $facts['formid'], $facts['date'], $facts['slot'] ),
            ) );
            $extra  = (array) apply_filters( 'tzsem_pipeline_fulfilment_reasons', array(), $facts, $id );
        } finally {
            // Release the capacity lock even when a count, the fulfilment rules or a filter throws.
            TZSEM_Capacity_Lock::release( $wpdb, $lock );
        }

        $reasons = TZSEM_Pipeline_Rules::merge_reasons( $check['reasons'], array_values( array_filter( $extra, 'is_string' ) ) );
        if ( ! empty( $reasons ) ) {
            TZSEM_Pipeline::move( $id, TZSEM_Pipeline_Rules::ESCALATED, 'slot_check', implode( ', ', $reasons ), self::NAME );
            return array( 'ok' => true, 'passed' => false, 'state' => TZSEM_Pipeline::state_of( $id ) );
        }

        TZSEM_Pipeline::note( $id, 'slot_check', 'passed the slot check; waiting for approval' );
        return array( 'ok' => true, 'passed' => true, 'state' => TZSEM_Pipeline_Rules::PROCESSED );
    }
}
