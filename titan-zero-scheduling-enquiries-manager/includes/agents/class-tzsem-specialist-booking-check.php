<?php
/**
 * Specialist: booking check. Runs the compliance rules on a processing booking.
 * Pass moves it to processed. Fail escalates it to staff. Tier: specialist. Actions: check.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-agent.php';

final class TZSEM_Specialist_Booking_Check extends TZSEM_Agent {

    const NAME = 'booking-check';

    public function __construct() {
        parent::__construct( self::NAME, TZSEM_Agent_Tier::SPECIALIST );
    }

    protected function handle( $action, array $args ) {
        if ( TZSEM_Agent_Tier::CHECK !== $action ) {
            return $this->fail( 'unsupported_action' );
        }
        $id  = isset( $args['booking_id'] ) ? (int) $args['booking_id'] : 0;
        $row = TZSEM_Pipeline::row( $id );
        if ( ! $row ) {
            return $this->fail( 'not_found' );
        }
        if ( TZSEM_Pipeline_Rules::PROCESSING !== $row->state ) {
            return array( 'ok' => true, 'passed' => TZSEM_Pipeline_Rules::PROCESSED === $row->state, 'state' => (string) $row->state );
        }

        $facts = TZSEM_Pipeline::details( $id );
        if ( null === $facts ) {
            TZSEM_Pipeline::move( $id, TZSEM_Pipeline_Rules::ESCALATED, 'booking_check', 'booking_unreadable', self::NAME );
            return array( 'ok' => true, 'passed' => false, 'state' => TZSEM_Pipeline::state_of( $id ) );
        }

        $check = TZSEM_Pipeline_Rules::compliance( $facts, current_time( 'Y-m-d H:i' ) );
        if ( ! $check['ok'] ) {
            TZSEM_Pipeline::move( $id, TZSEM_Pipeline_Rules::ESCALATED, 'booking_check', implode( ', ', $check['reasons'] ), self::NAME );
            return array( 'ok' => true, 'passed' => false, 'state' => TZSEM_Pipeline::state_of( $id ) );
        }

        $moved = TZSEM_Pipeline::move( $id, TZSEM_Pipeline_Rules::PROCESSED, 'booking_check', 'passed booking checks', self::NAME );
        return array( 'ok' => true, 'passed' => $moved, 'state' => TZSEM_Pipeline::state_of( $id ) );
    }
}
