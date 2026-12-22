<?php
/**
 * Standalone checks for the local waitlist (issue #581): the offer producer, the verified acceptance and the
 * cancellation recovery ranking. No WordPress, database or network: the outbox and the owner filters are stubs.
 * Run: php tests/unit/booking-waitlist-tests.php (exit 1 on any failure). Not shipped in the plugin.
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['wl_filters'] = array();
function apply_filters( $tag, $value, ...$args ) {
    return isset( $GLOBALS['wl_filters'][ $tag ] ) ? call_user_func_array( $GLOBALS['wl_filters'][ $tag ], array_merge( array( $value ), $args ) ) : $value;
}

/** Outbox stub: records each enqueue so the test can count notifications. */
final class TZSEM_Booking_Action_Outbox {
    public static $rows = array();
    public static function enqueue( $company, $booking, $action, $recipient, $event ) {
        self::$rows[] = array( $company, $booking, $action, $recipient, $event );
        return true;
    }
}

$root = __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/';
require_once $root . 'class-tzsem-booking-waitlist-bridge.php';
require_once $root . 'class-tzsem-booking-waitlist-acceptance.php';
require_once $root . 'class-tzsem-booking-opportunities.php';

$wl_fail = 0;
$wl_pass = 0;
function wl_check( $ok, $name ) {
    global $wl_fail, $wl_pass;
    if ( $ok ) { $wl_pass++; } else { $wl_fail++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
}
function wl_throws( $fn ) {
    try { $fn(); return false; } catch ( InvalidArgumentException $e ) { return true; }
}

$now = 1800000000;
$waitlist = array(
    'company_id' => 7, 'verified_company_id' => 7, 'booking_id' => 41, 'recipient_id' => 9,
    'authoritative' => true, 'status' => 'waiting', 'contact_opt_in' => true,
);
$slot = array(
    'company_id' => 7, 'verified_company_id' => 7, 'slot_id' => 300, 'revision' => 2,
    'offer_expires_at_utc' => $now + 3600, 'authoritative' => true, 'available' => true, 'offer_approved' => true,
);

/* ---- Offer producer: refuses anything not owner-verified, available, approved and opted in ---- */
$offer = TZSEM_Booking_Waitlist_Bridge::offer( $waitlist, $slot, 9, $now );
wl_check( is_array( $offer ) && 'waitlist_offer' === $offer['action'], 'W1 a verified, available, approved, opted-in slot produces an offer' );
wl_check( false === $offer['booking_mutated'], 'W1 producing an offer changes no booking' );
wl_check( 1 === preg_match( '/\Awaitlist-v1:[a-f0-9]{64}\z/', $offer['event'] ), 'W1 the offer carries a stable hashed event id' );
wl_check( $offer === TZSEM_Booking_Waitlist_Bridge::offer( $waitlist, $slot, 9, $now + 60 ), 'W2 a retry of the same offer version gives the same event (no second notification)' );
$next = TZSEM_Booking_Waitlist_Bridge::offer( $waitlist, array_merge( $slot, array( 'revision' => 3 ) ), 9, $now );
wl_check( is_array( $next ) && $next['event'] !== $offer['event'], 'W2 a new slot revision gives a new event' );

$refusals = array(
    'opted-out customer'              => array( array_merge( $waitlist, array( 'contact_opt_in' => false ) ), $slot, 9 ),
    'entry no longer waiting'         => array( array_merge( $waitlist, array( 'status' => 'offered' ) ), $slot, 9 ),
    'slot not available'              => array( $waitlist, array_merge( $slot, array( 'available' => false ) ), 9 ),
    'slot offer not approved'         => array( $waitlist, array_merge( $slot, array( 'offer_approved' => false ) ), 9 ),
    'waitlist not authoritative'      => array( array_merge( $waitlist, array( 'authoritative' => 'yes' ) ), $slot, 9 ),
    'slot not authoritative'          => array( $waitlist, array_merge( $slot, array( 'authoritative' => 1 ) ), 9 ),
    'slot from another company'       => array( $waitlist, array_merge( $slot, array( 'company_id' => 8, 'verified_company_id' => 8 ) ), 9 ),
    'unverified waitlist company'     => array( array_merge( $waitlist, array( 'verified_company_id' => 8 ) ), $slot, 9 ),
    'unverified slot company'         => array( $waitlist, array_merge( $slot, array( 'verified_company_id' => null ) ), 9 ),
    'recipient is not the entry owner' => array( $waitlist, $slot, 10 ),
    'offer already expired'           => array( $waitlist, array_merge( $slot, array( 'offer_expires_at_utc' => $now ) ), 9 ),
    'offer open for over a day'       => array( $waitlist, array_merge( $slot, array( 'offer_expires_at_utc' => $now + 86401 ) ), 9 ),
    'string ids'                      => array( array_merge( $waitlist, array( 'booking_id' => '41' ) ), $slot, 9 ),
    'zero slot id'                    => array( $waitlist, array_merge( $slot, array( 'slot_id' => 0 ) ), 9 ),
);
foreach ( $refusals as $label => $args ) {
    wl_check( false === TZSEM_Booking_Waitlist_Bridge::offer( $args[0], $args[1], $args[2], $now ), 'W3 no offer: ' . $label );
}
wl_check( false === TZSEM_Booking_Waitlist_Bridge::offer( 'x', $slot, 9, $now ) && false === TZSEM_Booking_Waitlist_Bridge::offer( $waitlist, $slot, 9, -1 ), 'W3 no offer for malformed input' );

TZSEM_Booking_Action_Outbox::$rows = array();
wl_check( true === TZSEM_Booking_Waitlist_Bridge::queue_offer( $waitlist, $slot, 9, $now ) && 1 === count( TZSEM_Booking_Action_Outbox::$rows ), 'W4 a valid offer is queued once in the outbox' );
wl_check( array( 7, 41, 'waitlist_offer', 9, $offer['event'] ) === TZSEM_Booking_Action_Outbox::$rows[0], 'W4 the queued row is scoped to the company, booking, recipient and event' );
wl_check( false === TZSEM_Booking_Waitlist_Bridge::queue_offer( array_merge( $waitlist, array( 'contact_opt_in' => false ) ), $slot, 9, $now ) && 1 === count( TZSEM_Booking_Action_Outbox::$rows ), 'W4 a refused offer queues nothing' );

/* ---- Acceptance: only the recipient, only before expiry, only with every owner check and a matching receipt ---- */
$cand = TZSEM_Booking_Waitlist_Acceptance::candidate( $offer, 7, 9, $now + 10 );
wl_check( is_array( $cand ) && $cand['booking_id'] === 41 && $cand['slot_id'] === 300 && 0 === strpos( $cand['request_id'], 'accept-v1:' ), 'A1 the recipient can form an acceptance before expiry' );
wl_check( $cand['request_id'] === TZSEM_Booking_Waitlist_Acceptance::candidate( $offer, 7, 9, $now + 20 )['request_id'], 'A1 the acceptance request id is stable, so a retry commits once' );
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::candidate( $offer, 7, 10, $now + 10 ), 'A2 another customer cannot accept the offer (IDOR)' );
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::candidate( $offer, 8, 9, $now + 10 ), 'A2 another company cannot accept the offer' );
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::candidate( $offer, 7, 9, $now + 3600 ), 'A3 an expired offer cannot be accepted' );
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::candidate( array_merge( $offer, array( 'event' => 'waitlist-v1:forged' ) ), 7, 9, $now + 10 ), 'A4 a forged event id is refused' );
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::candidate( array_merge( $offer, array( 'action' => 'reschedule' ) ), 7, 9, $now + 10 ), 'A4 an offer for another action is refused' );

$receipt = array_merge( $cand, array( 'ok' => true, 'committed' => true, 'commit_id' => 'commit-0001', 'committed_at_utc' => $now + 11 ) );
wl_check( true === TZSEM_Booking_Waitlist_Acceptance::valid_receipt( $receipt, $cand ), 'A5 a matching owner receipt is accepted' );
foreach ( array(
    'not committed'          => array( 'committed' => false ),
    'bad commit id'          => array( 'commit_id' => 'x' ),
    'committed before accept' => array( 'committed_at_utc' => $now + 9 ),
    'committed after expiry' => array( 'committed_at_utc' => $now + 3600 ),
    'other slot'             => array( 'slot_id' => 301 ),
    'other recipient'        => array( 'recipient_id' => 10 ),
    'other request id'       => array( 'request_id' => 'accept-v1:other' ),
) as $label => $change ) {
    wl_check( false === TZSEM_Booking_Waitlist_Acceptance::valid_receipt( array_merge( $receipt, $change ), $cand ), 'A5 receipt refused: ' . $label );
}

// Every owner check defaults to false: with no owner integration nothing is ever committed.
$commits = 0;
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::accept_verified( $offer, 7, 9, $now + 10 ), 'A6 with no owner integration an acceptance commits nothing' );
$owner = array(
    'tzsem_waitlist_accept_verify_owner_v1'     => static function () { return true; },
    'tzsem_waitlist_accept_verify_recipient_v1' => static function () { return true; },
    'tzsem_waitlist_accept_offer_current_v1'    => static function () { return true; },
    'tzsem_waitlist_accept_owner_commit_v1'     => static function ( $null, $c ) use ( &$commits, $now ) {
        $commits++;
        return array_merge( $c, array( 'ok' => true, 'committed' => true, 'commit_id' => 'commit-0001', 'committed_at_utc' => $now + 11 ) );
    },
);
foreach ( array( 'tzsem_waitlist_accept_verify_owner_v1', 'tzsem_waitlist_accept_verify_recipient_v1', 'tzsem_waitlist_accept_offer_current_v1' ) as $gate ) {
    $GLOBALS['wl_filters'] = $owner;
    $GLOBALS['wl_filters'][ $gate ] = static function () { return false; };
    $before = $commits;
    wl_check( false === TZSEM_Booking_Waitlist_Acceptance::accept_verified( $offer, 7, 9, $now + 10 ) && $before === $commits, 'A7 a failed owner check stops the commit: ' . $gate );
}
$GLOBALS['wl_filters'] = $owner;
$GLOBALS['wl_filters']['tzsem_waitlist_accept_owner_commit_v1'] = static function () { throw new RuntimeException( 'database down' ); };
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::accept_verified( $offer, 7, 9, $now + 10 ), 'A8 an owner error is treated as not committed' );
$GLOBALS['wl_filters'] = $owner;
$GLOBALS['wl_filters']['tzsem_waitlist_accept_owner_commit_v1'] = static function ( $null, $c ) use ( $now ) {
    return array_merge( $c, array( 'ok' => true, 'committed' => true, 'commit_id' => 'commit-0001', 'committed_at_utc' => $now + 11, 'slot_id' => 999 ) );
};
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::accept_verified( $offer, 7, 9, $now + 10 ), 'A8 a receipt for another slot is not reported as committed' );
$GLOBALS['wl_filters'] = $owner;
$done = TZSEM_Booking_Waitlist_Acceptance::accept_verified( $offer, 7, 9, $now + 10 );
wl_check( is_array( $done ) && true === $done['committed'] && 'commit-0001' === $done['commit_id'] && $cand['request_id'] === $done['request_id'], 'A9 all owner checks and a matching receipt commit once' );
$GLOBALS['wl_filters'] = $owner;
$before = $commits;
wl_check( false === TZSEM_Booking_Waitlist_Acceptance::accept_verified( $offer, 7, 10, $now + 10 ) && $before === $commits, 'A9 another customer never reaches the owner commit' );
$GLOBALS['wl_filters'] = array();

/* ---- Cancellation recovery: read-only ranking of eligible entries ---- */
$ctx = array( 'verified_company_id' => 7, 'snapshot_complete' => true, 'snapshot_authoritative' => true );
$cancel = array( 'company_id' => 7, 'owner_verified' => true, 'status' => 'cancelled', 'booking_id' => 41, 'service_id' => 3, 'location_id' => 2 );
$entry = static function ( $id, array $over = array() ) {
    return array_merge( array( 'company_id' => 7, 'owner_verified' => true, 'entry_id' => $id, 'status' => 'waiting', 'contact_opt_in' => true, 'service_id' => 3, 'location_id' => 2, 'priority' => 10, 'joined_at' => '2026-01-0' . $id ), $over );
};
$rec = TZSEM_Booking_Opportunities::cancellation_recovery( 7, $cancel, array(
    $entry( 1 ), $entry( 2, array( 'priority' => 50 ) ), $entry( 3 ),
    $entry( 4, array( 'contact_opt_in' => false ) ), $entry( 5, array( 'status' => 'offered' ) ),
    $entry( 6, array( 'service_id' => 4 ) ), $entry( 7, array( 'location_id' => 9 ) ),
), $ctx );
wl_check( array( 2, 1, 3 ) === array_column( $rec['eligible_waitlist'], 'entry_id' ), 'R1 eligible entries are ranked by priority, then by who joined first' );
wl_check( true === $rec['read_only'] && false === $rec['offers_sent'] && false === $rec['reservation_created'] && true === $rec['requires_atomic_hold'], 'R1 recovery sends nothing and reserves nothing' );
wl_check( wl_throws( static function () use ( $cancel, $entry, $ctx ) { TZSEM_Booking_Opportunities::cancellation_recovery( 7, $cancel, array( $entry( 1, array( 'company_id' => 8 ) ) ), $ctx ); } ), 'R2 an entry from another company is refused' );
wl_check( wl_throws( static function () use ( $cancel, $entry, $ctx ) { TZSEM_Booking_Opportunities::cancellation_recovery( 7, $cancel, array( $entry( 1 ), $entry( 1 ) ), $ctx ); } ), 'R2 a duplicate entry is refused' );
wl_check( wl_throws( static function () use ( $cancel, $entry, $ctx ) { TZSEM_Booking_Opportunities::cancellation_recovery( 7, $cancel, array( $entry( 1, array( 'priority' => 101 ) ) ), $ctx ); } ), 'R2 an out-of-range priority is refused' );
wl_check( wl_throws( static function () use ( $cancel, $ctx ) { TZSEM_Booking_Opportunities::cancellation_recovery( 7, array_merge( $cancel, array( 'status' => 'confirmed' ) ), array(), $ctx ); } ), 'R3 a booking that is not cancelled frees nothing' );
wl_check( wl_throws( static function () use ( $cancel, $ctx ) { TZSEM_Booking_Opportunities::cancellation_recovery( 7, $cancel, array(), array_merge( $ctx, array( 'verified_company_id' => 8 ) ) ); } ), 'R3 an unverified company scope is refused' );
wl_check( wl_throws( static function () use ( $cancel, $ctx ) { TZSEM_Booking_Opportunities::cancellation_recovery( 7, $cancel, array(), array_merge( $ctx, array( 'snapshot_complete' => false ) ) ); } ), 'R3 an incomplete snapshot is refused' );

echo "Summary (booking-waitlist): {$wl_pass} passed, {$wl_fail} failed" . PHP_EOL;
exit( $wl_fail > 0 ? 1 : 0 );
