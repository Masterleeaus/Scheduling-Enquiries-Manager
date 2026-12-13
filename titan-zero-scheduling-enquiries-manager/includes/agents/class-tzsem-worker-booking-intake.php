<?php
/**
 * Worker: booking intake. Writes a booking as pending and marks it processing. It does not check or approve.
 * Tier: worker. Actions: draft.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-agent.php';

final class TZSEM_Worker_Booking_Intake extends TZSEM_Agent {

    const NAME = 'booking-intake';

    public function __construct() {
        parent::__construct( self::NAME, TZSEM_Agent_Tier::WORKER );
    }

    protected function handle( $action, array $args ) {
        if ( TZSEM_Agent_Tier::DRAFT !== $action ) {
            return $this->fail( 'unsupported_action' );
        }
        return TZSEM_Pipeline::intake(
            isset( $args['formid'] ) ? (int) $args['formid'] : 0,
            isset( $args['draft'] ) && is_array( $args['draft'] ) ? $args['draft'] : array(),
            isset( $args['source'] ) ? (string) $args['source'] : 'scheduling'
        );
    }
}
