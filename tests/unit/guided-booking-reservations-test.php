<?php
/**
 * Unit checks for the guided booking reservation source (TZSEM_Guided_Booking_Reservations, issue #533 decision 6,
 * section #441). Covers the snapshot contents, cancelled and rejected appointments, expired and released holds,
 * rows of another company, read failures (null, so guided booking fails closed), and the effect on the real slot
 * engine (a booked time is not offered, a cancelled one is).
 * Pure PHP, no WordPress needed. A small stand-in for $wpdb drives the database reads. Not shipped in the plugin.
 * Run: php -d error_reporting=-1 tests/unit/guided-booking-reservations-test.php   (exit 0 when every check passes)
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
}

$includes = getenv( 'TZSEM_INCLUDES' ) ? getenv( 'TZSEM_INCLUDES' ) : dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes';
require_once $includes . '/class-tzsem-guided-booking-reservations.php';
require_once $includes . '/class-tzsem-guided-booking.php';

$GLOBALS['gbres_pass'] = 0;
$GLOBALS['gbres_fail'] = 0;
function gbres_check( $label, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['gbres_pass']++; return; }
    $GLOBALS['gbres_fail']++;
    echo "FAIL: $label" . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

$R    = 'TZSEM_Guided_Booking_Reservations';
$ZONE = new DateTimeZone( 'Australia/Melbourne' );
// "Now" is Sunday 2026-10-04 12:00 UTC. Monday 2026-10-05 09:00 AEDT is 2026-10-04T22:00:00Z.
$NOW = gmmktime( 12, 0, 0, 10, 4, 2026 );

$weekdays = array_map( function ( $d ) { return array( 'day' => $d, 'start' => '09:00', 'end' => '17:00' ); }, array( 1, 2, 3, 4, 5 ) );
$catalog  = array(
    'schema_version' => 1,
    'locations'      => array( array( 'id' => 'mel', 'name' => 'Melbourne', 'timezone' => 'Australia/Melbourne', 'enabled' => true ) ),
    'resources'      => array(
        array( 'id' => 'tech1', 'name' => 'Tech One', 'kind' => 'provider', 'location_id' => 'mel', 'capacity' => 1, 'enabled' => true, 'service_ids' => array( '5' ), 'weekly' => $weekdays ),
        array( 'id' => 'tech2', 'name' => 'Tech Two', 'kind' => 'provider', 'location_id' => 'mel', 'capacity' => 1, 'enabled' => true, 'service_ids' => array( '8' ), 'weekly' => $weekdays ),
    ),
);

/** One stored booking row, as the bookings table returns it. */
function gbres_booking( $id, $apps, $company = '7' ) {
    return (object) array( 'id' => (string) $id, 'company_id' => (string) $company, 'posted_data' => serialize( array( 'formid' => 1, 'apps' => $apps ) ) );
}
function gbres_app( $date, $slot, $sid = '5', $status = '', $quant = 1 ) {
    return array( 'id' => 1, 'cancelled' => $status, 'serviceindex' => 0, 'service' => 'Deep Clean', 'duration' => 60, 'price' => 0,
        'date' => $date, 'slot' => $slot, 'military' => 1, 'field' => 'fieldname1', 'quant' => $quant, 'sid' => $sid );
}
/** One slot hold row, as the holds table returns it (ARRAY_A). */
function gbres_hold( $id, $start, $end, $expires, $company = '7', $state = 'held', $resources = array( 'tech1' ) ) {
    return array( 'id' => (string) $id, 'company_id' => $company, 'state' => $state,
        'start_utc' => gmdate( 'Y-m-d H:i:s', strtotime( $start ) ), 'end_utc' => gmdate( 'Y-m-d H:i:s', strtotime( $end ) ),
        'expires_at' => $expires,
        'payload' => json_encode( array( 'required_resource_ids' => $resources, 'start' => $start, 'end' => $end, 'quantity' => 1 ) ) );
}
function gbres_ids( $rows ) {
    return is_array( $rows ) ? array_map( function ( $r ) { return $r['id'] . '@' . $r['resource_id']; }, $rows ) : null;
}

// 1. Snapshot contents: a stored 09:00-10:00 Melbourne appointment becomes one UTC reservation on tech1.
$snap = $R::build( 7, $catalog, array( gbres_booking( 41, array( gbres_app( '2026-10-05', '09:00/10:00', '5', 'Pending', 2 ) ) ) ), array(), $ZONE, $NOW );
gbres_check( 'snapshot is an array', is_array( $snap ) );
gbres_check( 'one reservation for the booked service', is_array( $snap ) && 1 === count( $snap ), json_encode( $snap ) );
$row = is_array( $snap ) && isset( $snap[0] ) ? $snap[0] : array();
gbres_check( 'reservation is on the resource that lists the service', 'tech1' === ( $row['resource_id'] ?? '' ) );
gbres_check( 'local start is converted to UTC', '2026-10-04T22:00:00Z' === ( $row['start'] ?? '' ), $row['start'] ?? '' );
gbres_check( 'local end is converted to UTC', '2026-10-04T23:00:00Z' === ( $row['end'] ?? '' ), $row['end'] ?? '' );
gbres_check( 'quantity is kept', 2 === ( $row['quantity'] ?? 0 ) );
gbres_check( 'stored booking counts as taken', 'confirmed' === ( $row['status'] ?? '' ) );
gbres_check( 'reservation id names the booking', 'b41-0' === ( $row['id'] ?? '' ) );
$hyphen = $R::build( 7, $catalog, array( gbres_booking( 42, array( gbres_app( '2026-10-05', '09:00-10:00' ) ) ) ), array(), $ZONE, $NOW );
gbres_check( 'a hyphenated slot is read too', is_array( $hyphen ) && '2026-10-04T22:00:00Z' === $hyphen[0]['start'] );

// 2. Statuses: cancelled, cancelled by customer and rejected free the time; anything else keeps it.
foreach ( array( 'Cancelled', 'Cancelled by customer', 'Rejected' ) as $status ) {
    $s = $R::build( 7, $catalog, array( gbres_booking( 50, array( gbres_app( '2026-10-05', '09:00/10:00', '5', $status ) ) ) ), array(), $ZONE, $NOW );
    gbres_check( "status '$status' does not block", array() === $s );
}
foreach ( array( '', 'Pending', 'Approved', 'Attended', 'Some add-on status' ) as $status ) {
    $s = $R::build( 7, $catalog, array( gbres_booking( 51, array( gbres_app( '2026-10-05', '09:00/10:00', '5', $status ) ) ) ), array(), $ZONE, $NOW );
    gbres_check( "status '$status' blocks", is_array( $s ) && 1 === count( $s ) );
}
$mixed = $R::build( 7, $catalog, array( gbres_booking( 52, array(
    gbres_app( '2026-10-05', '09:00/10:00', '5', 'Cancelled' ),
    gbres_app( '2026-10-05', '11:00/12:00', '5', '' ),
) ) ), array(), $ZONE, $NOW );
gbres_check( 'only the active appointment of a mixed booking is kept', array( 'b52-1@tech1' ) === gbres_ids( $mixed ), json_encode( gbres_ids( $mixed ) ) );

// 3. Company scoping: a row of another company is left out.
$cross = $R::build( 7, $catalog, array(
    gbres_booking( 60, array( gbres_app( '2026-10-05', '09:00/10:00' ) ), '8' ),
    gbres_booking( 61, array( gbres_app( '2026-10-05', '10:00/11:00' ) ), '7' ),
), array( gbres_hold( 9, '2026-10-05T00:00:00Z', '2026-10-05T01:00:00Z', '2026-10-04 12:10:00', '8' ) ), $ZONE, $NOW );
gbres_check( 'bookings and holds of another company are excluded', array( 'b61-0@tech1' ) === gbres_ids( $cross ), json_encode( gbres_ids( $cross ) ) );

// 4. Holds: an active hold blocks; expired or released holds do not.
$holds = $R::build( 7, $catalog, array(), array(
    gbres_hold( 1, '2026-10-05T00:00:00Z', '2026-10-05T01:00:00Z', '2026-10-04 12:05:00' ),
    gbres_hold( 2, '2026-10-05T02:00:00Z', '2026-10-05T03:00:00Z', '2026-10-04 11:59:59' ),
    gbres_hold( 3, '2026-10-05T03:00:00Z', '2026-10-05T04:00:00Z', '2026-10-04 12:00:00' ),
    gbres_hold( 4, '2026-10-05T04:00:00Z', '2026-10-05T05:00:00Z', '2026-10-04 12:05:00', '7', 'released' ),
    gbres_hold( 5, '2026-10-05T05:00:00Z', '2026-10-05T06:00:00Z', '2026-10-04 12:05:00', '7', 'held', array( 'gone', 'tech2' ) ),
), $ZONE, $NOW );
gbres_check( 'active hold blocks; expired and released holds do not; unknown resources are skipped', array( 'h1@tech1', 'h5@tech2' ) === gbres_ids( $holds ), json_encode( gbres_ids( $holds ) ) );
gbres_check( 'hold reservation is marked held', is_array( $holds ) && 'held' === $holds[0]['status'] && '2026-10-05T00:00:00Z' === $holds[0]['start'] );

// 5. Service mapping: an unknown or missing service blocks every resource; a resource for all services is included.
$unknown = $R::build( 7, $catalog, array( gbres_booking( 70, array( gbres_app( '2026-10-05', '09:00/10:00', '99' ) ) ) ), array(), $ZONE, $NOW );
gbres_check( 'service not in the catalogue blocks every resource', array( 'b70-0@tech1', 'b70-0@tech2' ) === gbres_ids( $unknown ) );
$blank = $R::build( 7, $catalog, array( gbres_booking( 71, array( gbres_app( '2026-10-05', '09:00/10:00', '' ) ) ) ), array(), $ZONE, $NOW );
gbres_check( 'appointment without a service blocks every resource', array( 'b71-0@tech1', 'b71-0@tech2' ) === gbres_ids( $blank ) );
$wide = $catalog;
$wide['resources'][] = array( 'id' => 'room', 'name' => 'Room', 'kind' => 'room', 'location_id' => 'mel', 'capacity' => 1, 'enabled' => true, 'service_ids' => array(), 'weekly' => $weekdays );
$both = $R::build( 7, $wide, array( gbres_booking( 72, array( gbres_app( '2026-10-05', '09:00/10:00', '8' ) ) ) ), array(), $ZONE, $NOW );
gbres_check( 'a resource that serves every service is blocked too', array( 'b72-0@tech2', 'b72-0@room' ) === gbres_ids( $both ), json_encode( gbres_ids( $both ) ) );

// 6. Old appointments, contact-only rows and an empty site.
$old = $R::build( 7, $catalog, array( gbres_booking( 80, array( gbres_app( '2026-09-01', '09:00/10:00' ) ) ) ), array(), $ZONE, $NOW );
gbres_check( 'appointment that ended long ago is left out', array() === $old );
$contact = (object) array( 'id' => '81', 'company_id' => '7', 'posted_data' => serialize( array( 'formid' => 1, 'name' => 'Ana' ) ) );
gbres_check( 'contact-only submission books no time', array() === $R::build( 7, $catalog, array( $contact ), array(), $ZONE, $NOW ) );
gbres_check( 'no bookings and no holds give an empty, complete snapshot', array() === $R::build( 7, $catalog, array(), array(), $ZONE, $NOW ) );

// 7. Read failures give null, so guided booking offers nothing and confirms nothing.
gbres_check( 'unreadable booking list gives null', null === $R::build( 7, $catalog, null, array(), $ZONE, $NOW ) );
gbres_check( 'unreadable hold list gives null', null === $R::build( 7, $catalog, array(), false, $ZONE, $NOW ) );
gbres_check( 'company 0 gives null', null === $R::build( 0, $catalog, array(), array(), $ZONE, $NOW ) );
gbres_check( 'invalid catalogue gives null', null === $R::build( 7, array( 'schema_version' => 99 ), array(), array(), $ZONE, $NOW ) );
$broken = (object) array( 'id' => '90', 'company_id' => '7', 'posted_data' => 'not stored data' );
gbres_check( 'unreadable stored booking gives null', null === $R::build( 7, $catalog, array( $broken ), array(), $ZONE, $NOW ) );
gbres_check( 'booking with a damaged slot gives null', null === $R::build( 7, $catalog, array( gbres_booking( 91, array( gbres_app( '2026-10-05', '9am' ) ) ) ), array(), $ZONE, $NOW ) );
gbres_check( 'booking row without an id gives null', null === $R::build( 7, $catalog, array( (object) array( 'company_id' => '7', 'posted_data' => serialize( array() ) ) ), array(), $ZONE, $NOW ) );
$bad_hold = gbres_hold( 6, '2026-10-05T00:00:00Z', '2026-10-05T01:00:00Z', '2026-10-04 12:05:00' );
$bad_hold['payload'] = '{"broken"';
gbres_check( 'damaged active hold gives null', null === $R::build( 7, $catalog, array(), array( $bad_hold ), $ZONE, $NOW ) );
$bad_expiry = gbres_hold( 7, '2026-10-05T00:00:00Z', '2026-10-05T01:00:00Z', 'tomorrow' );
gbres_check( 'hold with an unreadable expiry gives null', null === $R::build( 7, $catalog, array(), array( $bad_expiry ), $ZONE, $NOW ) );
$many = array();
for ( $i = 1; $i <= 5001; $i++ ) { $many[] = gbres_hold( $i, '2026-10-05T00:00:00Z', '2026-10-05T01:00:00Z', '2026-10-04 12:05:00' ); }
gbres_check( 'more rows than the engine accepts gives null', null === $R::build( 7, $catalog, array(), $many, $ZONE, $NOW ) );

// 8. Database reads through a stand-in $wpdb: rows of this company are read in pages, and any failure gives null.
final class GBRES_Fake_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $bookings = array();
    public $holds = array();
    public $fail = '';
    public $queries = array();
    public function prepare( $query, ...$args ) { return array( $query, $args ); }
    public function get_results( $prepared, $output = null ) {
        $this->queries[] = $prepared;
        list( $sql, $args ) = $prepared;
        if ( 0 === strpos( $args[0], 'wp_tz_bookings' ) ) {
            if ( 'bookings' === $this->fail ) { $this->last_error = 'Table is missing'; return null; }
            $out = array();
            foreach ( $this->bookings as $row ) {
                if ( (int) $row->company_id === $args[1] && (int) $row->id < $args[2] ) { $out[] = $row; }
            }
            usort( $out, function ( $a, $b ) { return (int) $b->id <=> (int) $a->id; } );
            return array_slice( $out, 0, $args[3] );
        }
        if ( 'holds' === $this->fail ) { $this->last_error = 'Table is missing'; return array(); }
        return array_values( array_filter( $this->holds, function ( $h ) use ( $args ) { return $h['company_id'] === $args[1] && $h['expires_at'] > $args[3]; } ) );
    }
}
$future = gmdate( 'Y-m-d', time() + 3 * 86400 );
$GLOBALS['wpdb'] = new GBRES_Fake_DB();
for ( $i = 1; $i <= 260; $i++ ) {
    $GLOBALS['wpdb']->bookings[] = gbres_booking( $i, array( gbres_app( $future, '09:00/10:00', '5', $i < 260 ? 'Cancelled' : '' ) ) );
}
$GLOBALS['wpdb']->bookings[] = gbres_booking( 900, array( gbres_app( $future, '10:00/11:00' ) ), '8' );
$read = $R::for_company( 7, $catalog );
gbres_check( 'database read walks every page of this company', is_array( $read ) && array( 'b260-0@tech1' ) === gbres_ids( $read ), json_encode( gbres_ids( $read ) ) );
gbres_check( 'database read asked for this company only', 7 === $GLOBALS['wpdb']->queries[0][1][1] );
gbres_check( 'database read used a second page', 3 <= count( $GLOBALS['wpdb']->queries ) );
$GLOBALS['wpdb']->fail = 'bookings';
gbres_check( 'booking query failure gives null', null === $R::for_company( 7, $catalog ) );
$GLOBALS['wpdb']->fail = 'holds';
gbres_check( 'hold query failure gives null', null === $R::for_company( 7, $catalog ) );
$GLOBALS['wpdb']->fail = '';
gbres_check( 'for_company refuses company 0', null === $R::for_company( 0, $catalog ) );
unset( $GLOBALS['wpdb'] );
gbres_check( 'no database gives null', null === $R::for_company( 7, $catalog ) );

// 9. Real engine: the booked 09:00 time is not offered, the next one is; a cancelled booking frees 09:00 again.
$criteria = array(
    'company_id' => '7', 'verified_company_id' => '7', 'snapshot_company_id' => '7', 'snapshot_complete' => true,
    'required_resource_ids' => array( 'tech1' ), 'service_id' => '5', 'location_id' => 'mel',
    'start' => '2026-10-04T22:00:00Z', 'end' => '2026-10-05T06:00:00Z', 'duration_minutes' => 60, 'step_minutes' => 60, 'limit' => 20,
);
$taken = $R::build( 7, $catalog, array( gbres_booking( 100, array( gbres_app( '2026-10-05', '09:00/10:00' ) ) ) ), array(), $ZONE, $NOW );
$offer = TZSEM_Guided_Booking::propose( $catalog, $criteria, $taken );
gbres_check( 'engine accepts the snapshot', 'ok' === $offer['status'], $offer['status'] );
gbres_check( 'booked time is not offered', 'ok' === $offer['status'] && '2026-10-04T23:00:00Z' === $offer['slots'][0]['start'], json_encode( $offer['slots'][0] ?? null ) );
$freed = $R::build( 7, $catalog, array( gbres_booking( 100, array( gbres_app( '2026-10-05', '09:00/10:00', '5', 'Cancelled' ) ) ) ), array(), $ZONE, $NOW );
$offer = TZSEM_Guided_Booking::propose( $catalog, $criteria, $freed );
gbres_check( 'cancelled booking frees the time', 'ok' === $offer['status'] && '2026-10-04T22:00:00Z' === $offer['slots'][0]['start'] );
$other = $R::build( 7, $catalog, array( gbres_booking( 101, array( gbres_app( '2026-10-05', '09:00/10:00', '8' ) ) ) ), array(), $ZONE, $NOW );
$offer = TZSEM_Guided_Booking::propose( $catalog, $criteria, $other );
gbres_check( 'booking for another resource service leaves this time free', 'ok' === $offer['status'] && '2026-10-04T22:00:00Z' === $offer['slots'][0]['start'] );
gbres_check( 'null snapshot fails closed in the engine', 'engine_unavailable' === TZSEM_Guided_Booking::propose( $catalog, $criteria, $R::build( 7, $catalog, null, array(), $ZONE, $NOW ) )['status'] );

echo "Summary: {$GLOBALS['gbres_pass']} passed, {$GLOBALS['gbres_fail']} failed (guided-booking-reservations-test)\n";
exit( 0 === $GLOBALS['gbres_fail'] ? 0 : 1 );
