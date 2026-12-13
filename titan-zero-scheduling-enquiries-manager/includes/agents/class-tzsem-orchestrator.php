<?php
/**
 * Runs the booking pipeline. Infrastructure, not an agent: it runs with manager authority so it can
 * direct the workers and specialists below it. Registers the default agents once.
 *
 * Order for one booking:  booking-intake (worker)  ->  booking-check (specialist)
 *                         ->  slot-check (specialist)  ->  approver (specialist, only when automatic)
 * Each step runs only when the booking is in the state the step expects.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-agent-tier.php';
require_once __DIR__ . '/class-tzsem-agent-registry.php';
require_once __DIR__ . '/class-tzsem-worker-booking-intake.php';
require_once __DIR__ . '/class-tzsem-specialist-booking-check.php';
require_once __DIR__ . '/class-tzsem-specialist-slot-check.php';
require_once __DIR__ . '/class-tzsem-specialist-approver.php';
require_once __DIR__ . '/class-tzsem-manager-pipeline.php';

final class TZSEM_Orchestrator {

    /** The orchestrator directs the pipeline, so it calls with manager authority. */
    const AUTHORITY = TZSEM_Agent_Tier::MANAGER;

    private static $booted = false;

    public static function boot() {
        if ( self::$booted ) { return; }
        self::$booted = true;
        foreach ( array(
            new TZSEM_Worker_Booking_Intake(),
            new TZSEM_Specialist_Booking_Check(),
            new TZSEM_Specialist_Slot_Check(),
            new TZSEM_Specialist_Approver(),
            new TZSEM_Manager_Pipeline(),
        ) as $agent ) {
            TZSEM_Agent_Registry::register( $agent );
        }
    }

    /** Intake, then the checks. Returns ok, booking_id, state and status for the customer. */
    public static function submit( $formid, array $draft, $source = 'scheduling' ) {
        self::boot();
        $intake = TZSEM_Agent_Registry::call( self::AUTHORITY, TZSEM_Worker_Booking_Intake::NAME, TZSEM_Agent_Tier::DRAFT, array(
            'formid' => (int) $formid,
            'draft'  => $draft,
            'source' => (string) $source,
        ) );
        if ( empty( $intake['ok'] ) ) { return $intake; }

        $id    = (int) $intake['booking_id'];
        $state = self::advance( $id );
        return array(
            'ok'         => true,
            'booking_id' => $id,
            'state'      => $state,
            'status'     => TZSEM_Pipeline_Rules::APPROVED === $state ? 'confirmed' : 'pending_confirmation',
        );
    }

    /**
     * Runs the next steps a booking is ready for. Returns the state afterwards.
     * processing -> booking check; processed -> slot check, then approval when automatic.
     */
    public static function advance( $id ) {
        self::boot();
        $id    = (int) $id;
        $state = TZSEM_Pipeline::state_of( $id );

        if ( TZSEM_Pipeline_Rules::PROCESSING === $state ) {
            $check = TZSEM_Agent_Registry::call( self::AUTHORITY, TZSEM_Specialist_Booking_Check::NAME, TZSEM_Agent_Tier::CHECK, array( 'booking_id' => $id ) );
            if ( empty( $check['passed'] ) ) { return TZSEM_Pipeline::state_of( $id ); }
            $state = TZSEM_Pipeline::state_of( $id );
        }

        if ( TZSEM_Pipeline_Rules::PROCESSED === $state ) {
            $slot = TZSEM_Agent_Registry::call( self::AUTHORITY, TZSEM_Specialist_Slot_Check::NAME, TZSEM_Agent_Tier::CHECK, array( 'booking_id' => $id ) );
            if ( empty( $slot['passed'] ) ) { return TZSEM_Pipeline::state_of( $id ); }
            $row = TZSEM_Pipeline::row( $id );
            if ( $row && TZSEM_Pipeline::autonomous( $id, (string) $row->source ) ) {
                TZSEM_Agent_Registry::call( self::AUTHORITY, TZSEM_Specialist_Approver::NAME, TZSEM_Agent_Tier::APPROVE, array(
                    'booking_id' => $id,
                    'reason'     => 'approved automatically',
                ) );
            }
        }
        return TZSEM_Pipeline::state_of( $id );
    }
}
