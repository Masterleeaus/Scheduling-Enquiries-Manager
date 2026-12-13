<?php
/**
 * WordPress integration checks for the guided-booking core (TZSEM_Guided_Booking) under a real WordPress run (issue #440).
 * Run: wp --allow-root eval-file guided-booking-runtime-tests.php   (not shipped in the plugin)
 *
 * The class has no caller in the plugin on main (wiring to the booking form is open under #24). This file is the
 * caller: it loads the installed plugin copy, then drives the flow the way the form handler will: next_step(),
 * propose(), confirmation(), submit(). It uses the real slot engine (TZSEM_Slot_Search) and the real catalogue
 * validator. It calls no external service.
 *
 * Section 4 (issue #533 decision 6) checks the reservation source built from stored bookings and slot holds. It
 * switches guided booking on for this run only, and writes its own booking and hold rows inside one database
 * transaction that is rolled back at the end, so the site is left as it was.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$gbr_inc = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/';
require_once $gbr_inc . 'class-tzsem-guided-booking.php';

$GLOBALS['gbr_pass'] = 0;
$GLOBALS['gbr_fail'] = 0;
function gbr_check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['gbr_pass']++; } else { $GLOBALS['gbr_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

$G = 'TZSEM_Guided_Booking';

gbr_check( 'runs inside WordPress with the installed plugin copy', function_exists( 'wp_json_encode' ) && class_exists( $G ) );

$services = $G::normalise_services( array(
    array( 'id' => 'deep', 'name' => 'Deep Clean', 'duration_minutes' => 60 ),
    array( 'id' => 'win', 'name' => 'Window Wash', 'duration_minutes' => 30 ),
) );

$catalog = TZSEM_Resource_Catalog::validate( array(
    'schema_version' => 1,
    'locations'      => array( array( 'id' => 'mel', 'name' => 'Melbourne', 'timezone' => 'Australia/Melbourne', 'enabled' => true ) ),
    'resources'      => array( array(
        'id' => 'tech1', 'name' => 'Tech One', 'kind' => 'provider', 'location_id' => 'mel', 'capacity' => 1, 'enabled' => true,
        'service_ids' => array( 'deep' ),
        'weekly' => array( array( 'day' => 1, 'start' => '09:00', 'end' => '17:00' ) ),
    ) ),
) );

// Monday 2026-10-05 09:00 AEDT is 2026-10-04T22:00:00Z, the same window the unit test uses.
$criteria = function ( $company = 'acme', $verified = 'acme' ) {
    return array(
        'company_id' => $company, 'verified_company_id' => $verified,
        'snapshot_company_id' => $company, 'snapshot_complete' => true,
        'required_resource_ids' => array( 'tech1' ), 'service_id' => 'deep', 'location_id' => 'mel',
        'start' => '2026-10-04T22:00:00Z', 'end' => '2026-10-05T06:00:00Z',
        'duration_minutes' => 60, 'step_minutes' => 60, 'limit' => 20,
    );
};
$none = array();

// 1. Change wording is handed off through the real entry point, never reaching availability (defect #336 / #401).
$step = $G::next_step( 'I need to reschedule my appointment', $services );
gbr_check( 'change request hands off in WordPress', 'handoff' === $step['step'] && array() === $step['service_ids'], $step['step'] );
$step = $G::next_step( 'Please cancel my booking', $services );
gbr_check( 'cancel request hands off in WordPress', 'handoff' === $step['step'] );

// 2. Happy path: one clear service match, engine slot, confirmation, submit gate accepts the exact choice.
$step = $G::next_step( 'I want to book a deep clean', $services );
gbr_check( 'single match asks the customer to confirm the service', 'confirm_service' === $step['step'] && array( 'deep' ) === $step['service_ids'], $step['step'] );

$offer = $G::propose( $catalog, $criteria(), $none );
gbr_check( 'engine offers a slot from the catalogue', 'ok' === $offer['status'] && '2026-10-04T22:00:00Z' === $offer['slots'][0]['start'], $offer['status'] );

$service = $services[0];
$values  = $G::normalise_fields( array( 'name' => 'Ana', 'contact' => 'ana@example.com' ), array( 'name', 'contact' ) );
$slot    = array( 'start' => '2026-10-04T22:00:00Z', 'end' => '2026-10-04T23:00:00Z', 'resource_ids' => array( 'tech1' ) );

$conf = $G::confirmation( 'acme', $catalog, 'mel', $service, $slot, $values );
gbr_check( 'confirmation shows local Melbourne time', false !== strpos( $conf['lines'][1], 'Mon 5 Oct 2026, 09:00 to 10:00 AEDT' ), $conf['lines'][1] );
gbr_check( 'confirmation does not commit', false === $conf['commit'] && is_string( $conf['token'] ) && '' !== $conf['token'] );

$ready = $G::submit( 'acme', $catalog, $criteria(), $none, $service, $slot, $values, $conf['token'] );
gbr_check( 'submit accepts the exact confirmed choice', 'ready' === $ready['status'], $ready['status'] );

// 3. Negative paths at the submit gate.
$changed = $G::normalise_fields( array( 'name' => 'Bob', 'contact' => 'ana@example.com' ), array( 'name', 'contact' ) );
gbr_check( 'tampered name invalidates the token', 'confirmation_mismatch' === $G::submit( 'acme', $catalog, $criteria(), $none, $service, $slot, $changed, $conf['token'] )['status'] );
gbr_check( 'missing token is refused', 'confirmation_mismatch' === $G::submit( 'acme', $catalog, $criteria(), $none, $service, $slot, $values, null )['status'] );

$taken = array( array( 'id' => 'r1', 'resource_id' => 'tech1', 'quantity' => 1, 'status' => 'confirmed',
    'start' => '2026-10-04T22:00:00Z', 'end' => '2026-10-04T23:00:00Z' ) );
gbr_check( 'slot taken after confirmation is refused', 'slot_unavailable' === $G::submit( 'acme', $catalog, $criteria(), $taken, $service, $slot, $values, $conf['token'] )['status'] );
gbr_check( 'unavailable reservation snapshot fails closed', 'engine_unavailable' === $G::submit( 'acme', $catalog, $criteria(), null, $service, $slot, $values, $conf['token'] )['status'] );
gbr_check( 'tenant mismatch is refused before any slot work', 'tenant_mismatch' === $G::submit( 'acme', $catalog, $criteria( 'acme', 'other' ), $none, $service, $slot, $values, $conf['token'] )['status'] );

// 4. Reservation source from stored bookings (issue #533 decision 6). Guided booking is switched on for this run
//    only, with no tzsem_guided_booking_reservations filter, so the times come from the stored-bookings snapshot.
require_once $gbr_inc . 'class-tzsem-guided-booking-form.php';
global $wpdb;
$gbr_F       = 'TZSEM_Guided_Booking_Form';
$gbr_company = (int) TZSEM_Scoped_Store::company_id();
$gbr_book    = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$gbr_holds   = $wpdb->prefix . TZSEM_Tables::SLOT_HOLDS;
gbr_check( 'guided booking stays off by default', false === $gbr_F::enabled() );
gbr_check( 'no reservation filter is set, so the stored-bookings source is used', false === has_filter( 'tzsem_guided_booking_reservations' ) );

// The rows below are rolled back at the end, so every table they touch must be transactional.
$gbr_engines = array();
foreach ( array( $gbr_book, $gbr_holds, $wpdb->options ) as $gbr_t ) {
    $gbr_engines[ $gbr_t ] = strtolower( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $gbr_t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test-only engine check
}
$gbr_txn = $gbr_company > 0 && array( 'innodb' ) === array_values( array_unique( $gbr_engines ) );
if ( ! $gbr_txn ) {
    echo 'SKIP stored-bookings reservation source -- tables are not all InnoDB, so the test rows could not be rolled back: ' . wp_json_encode( $gbr_engines ) . "\n";
} else {
    $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test rows are rolled back below
    // Start from no bookings and no holds for this company (other suites leave rows in this site); rolled back below.
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id = %d', $gbr_book, $gbr_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- rolled back
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE company_id = %s', $gbr_holds, (string) $gbr_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- rolled back

    $gbr_days = array();
    for ( $gbr_d = 1; $gbr_d <= 7; $gbr_d++ ) { $gbr_days[] = array( 'day' => $gbr_d, 'start' => '00:00', 'end' => '24:00' ); }
    update_option( TZSEM_Scoped_Store::option_name( TZSEM_Resource_Admin::OPTION, $gbr_company ), array(
        'schema_version' => 1,
        'locations'      => array( array( 'id' => 'mel', 'name' => 'Melbourne', 'timezone' => 'Australia/Melbourne', 'enabled' => true ) ),
        'resources'      => array( array( 'id' => 'tech1', 'name' => 'Tech One', 'kind' => 'provider', 'location_id' => 'mel', 'capacity' => 1,
            'enabled' => true, 'service_ids' => array( '5' ), 'weekly' => $gbr_days ) ),
    ), false );
    $gbr_services = function () { return array( array( 'id' => '5', 'name' => 'Deep Clean', 'duration_minutes' => 60 ) ); };
    add_filter( 'tzsem_guided_booking_services', $gbr_services );
    add_filter( 'tzsem_guided_booking_enabled', '__return_true' );

    $gbr_offers = function () use ( $gbr_F ) {
        $_GET  = array( 'tzsem_gsvc' => '5' );
        $panel = $gbr_F::filter_form( '<form method="post" action="/book/"></form>', 1 );
        $_GET  = array();
        preg_match_all( '/tzsem_gslot=([0-9T:\-]+Z)/', $panel, $m );
        return array( 'panel' => $panel, 'slots' => array_values( array_unique( $m[1] ) ) );
    };
    // Stored bookings keep a local date and "HH:MM/HH:MM" slot in the site time zone.
    $gbr_local = function ( $utc ) {
        $from = ( new DateTimeImmutable( $utc ) )->setTimezone( wp_timezone() );
        $to   = $from->modify( '+60 minutes' );
        return $from->format( 'Y-m-d' ) === $to->format( 'Y-m-d' ) ? array( $from->format( 'Y-m-d' ), $from->format( 'H:i' ) . '/' . $to->format( 'H:i' ) ) : null;
    };
    $gbr_store = function ( $date, $slot, $status, $company ) use ( $wpdb, $gbr_book ) {
        $apps = array( array( 'id' => 1, 'cancelled' => $status, 'serviceindex' => 0, 'service' => 'Deep Clean', 'duration' => 60, 'price' => 0,
            'date' => $date, 'slot' => $slot, 'military' => 1, 'field' => 'fieldname1', 'quant' => 1, 'sid' => '5' ) );
        $wpdb->insert( $gbr_book, array( 'formid' => 1, 'time' => current_time( 'mysql' ), 'ipaddr' => '', 'notifyto' => 'gbr@example.com',
            'data' => '', 'posted_data' => serialize( array( 'formid' => 1, 'apps' => $apps ) ), 'whoadded' => '0', 'company_id' => $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- rolled back
        return (int) $wpdb->insert_id;
    };

    $gbr_free = $gbr_offers();
    gbr_check( 'switched on: real times appear from the stored-bookings source', count( $gbr_free['slots'] ) > 0 && false === strpos( $gbr_free['panel'], 'Times could not be checked' ), (string) count( $gbr_free['slots'] ) );

    $gbr_pick = '';
    $gbr_when = null;
    foreach ( $gbr_free['slots'] as $gbr_s ) {
        $gbr_when = $gbr_local( $gbr_s );
        if ( null !== $gbr_when ) { $gbr_pick = $gbr_s; break; }
    }
    gbr_check( 'an offered time fits in one local day', '' !== $gbr_pick, $gbr_pick );

    if ( '' !== $gbr_pick ) {
        $gbr_id = $gbr_store( $gbr_when[0], $gbr_when[1], 'Pending', $gbr_company );
        gbr_check( 'test booking row is stored for this company', $gbr_id > 0 );
        $gbr_after = $gbr_offers();
        gbr_check( 'a booked time disappears from the offered times', ! in_array( $gbr_pick, $gbr_after['slots'], true ) && count( $gbr_after['slots'] ) > 0, $gbr_pick );

        // The real gate refuses the booked time and still confirms a free one.
        $gbr_post = function ( $start ) {
            return array( 'tzsem_guided_service' => '5', 'tzsem_guided_start' => $start, 'tzsem_guided_end' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $start ) + 3600 ),
                'tzsem_guided_resource' => 'tech1', 'name' => 'Ana', 'contact' => 'ana@example.com', 'notes' => '', '_pform_process' => '1' );
        };
        gbr_check( 'gate refuses to confirm the booked time', 'refuse' === $gbr_F::gate( $gbr_post( $gbr_pick ) )['status'] );
        gbr_check( 'gate still confirms a free time', isset( $gbr_after['slots'][0] ) && 'confirm' === $gbr_F::gate( $gbr_post( $gbr_after['slots'][0] ) )['status'] );

        // A cancelled booking frees the time again.
        $wpdb->update( $gbr_book, array( 'posted_data' => serialize( array( 'formid' => 1, 'apps' => array( array( 'id' => 1, 'cancelled' => 'Cancelled', 'serviceindex' => 0,
            'service' => 'Deep Clean', 'duration' => 60, 'price' => 0, 'date' => $gbr_when[0], 'slot' => $gbr_when[1], 'military' => 1, 'field' => 'fieldname1', 'quant' => 1, 'sid' => '5' ) ) ) ) ),
            array( 'id' => $gbr_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- rolled back
        gbr_check( 'a cancelled booking does not block the time', in_array( $gbr_pick, $gbr_offers()['slots'], true ) );

        // Another company's booking at the same time does not block this company.
        $gbr_store( $gbr_when[0], $gbr_when[1], '', $gbr_company + 1 );
        gbr_check( 'another company booking does not block the time', in_array( $gbr_pick, $gbr_offers()['slots'], true ) );

        // An active slot hold blocks the time; an expired one does not.
        $gbr_hold = function ( $expires, $tag ) use ( $wpdb, $gbr_holds, $gbr_company, $gbr_pick ) {
            $end = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $gbr_pick ) + 3600 );
            $wpdb->insert( $gbr_holds, array( 'company_id' => (string) $gbr_company, 'token_hash' => hash( 'sha256', 'gbr-hold-' . $tag ), 'state' => 'held',
                'start_utc' => gmdate( 'Y-m-d H:i:s', strtotime( $gbr_pick ) ), 'end_utc' => gmdate( 'Y-m-d H:i:s', strtotime( $end ) ),
                'expires_at' => $expires, 'payload' => wp_json_encode( array( 'required_resource_ids' => array( 'tech1' ), 'start' => $gbr_pick, 'end' => $end, 'quantity' => 1 ) ),
                'booking_id' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- rolled back
            return (int) $wpdb->insert_id;
        };
        gbr_check( 'expired hold row is stored', $gbr_hold( gmdate( 'Y-m-d H:i:s', time() - 60 ), 'expired' ) > 0 );
        gbr_check( 'an expired hold does not block the time', in_array( $gbr_pick, $gbr_offers()['slots'], true ) );
        gbr_check( 'active hold row is stored', $gbr_hold( gmdate( 'Y-m-d H:i:s', time() + 600 ), 'active' ) > 0 );
        gbr_check( 'an active hold blocks the time', ! in_array( $gbr_pick, $gbr_offers()['slots'], true ) );

        // A stored booking that cannot be read makes the whole snapshot unavailable: no times, no confirmation.
        $wpdb->insert( $gbr_book, array( 'formid' => 1, 'time' => current_time( 'mysql' ), 'ipaddr' => '', 'notifyto' => '', 'data' => '',
            'posted_data' => 'not stored data', 'whoadded' => '0', 'company_id' => $gbr_company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- rolled back
        $gbr_broken = $gbr_offers();
        gbr_check( 'an unreadable stored booking fails closed (no times offered)', array() === $gbr_broken['slots'] && false !== strpos( $gbr_broken['panel'], 'Times could not be checked' ) );
        gbr_check( 'an unreadable stored booking fails closed (no confirmation)', 'refuse' === $gbr_F::gate( $gbr_post( $gbr_after['slots'][0] ?? $gbr_pick ) )['status'] );
    }

    remove_filter( 'tzsem_guided_booking_enabled', '__return_true' );
    remove_filter( 'tzsem_guided_booking_services', $gbr_services );
    $wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- leaves the site as it was
    wp_cache_flush();
    gbr_check( 'guided booking is off again after the test', false === $gbr_F::enabled() );
}

echo 'Summary: ' . $GLOBALS['gbr_pass'] . " passed, " . $GLOBALS['gbr_fail'] . " failed (guided-booking-runtime-tests)\n";
