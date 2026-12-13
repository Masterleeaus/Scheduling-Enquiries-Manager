<?php
/**
 * Specialist: approver. Confirms a booking in the calendar once the checks have passed and automatic
 * approval is on. Staff approvals do not go through this agent. Tier: specialist. Actions: approve.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-agent.php';

final class TZSEM_Specialist_Approver extends TZSEM_Agent {

    const NAME = 'approver';

    public function __construct() {
        parent::__construct( self::NAME, TZSEM_Agent_Tier::SPECIALIST );
    }

    protected function handle( $action, array $args ) {
        if ( TZSEM_Agent_Tier::APPROVE !== $action ) {
            return $this->fail( 'unsupported_action' );
        }
        $id     = isset( $args['booking_id'] ) ? (int) $args['booking_id'] : 0;
        $reason = isset( $args['reason'] ) ? (string) $args['reason'] : 'approved automatically';
        return TZSEM_Pipeline::approve( $id, 'specialist:' . self::NAME, $reason );
    }
}
