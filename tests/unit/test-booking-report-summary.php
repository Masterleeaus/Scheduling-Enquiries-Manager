<?php
/**
 * Pure tests for the day-by-day appointment summary (issue #12): range checks, status buckets,
 * reconciliation, and a CSV that carries only dates and counts.
 */

function tzsem_test_booking_report_summary() {
	$S = 'TZSEM_Booking_Report_Summary';
	$items = array(
		array( 'date' => '2026-06-01', 'status_class' => 'confirmed', 'customer' => 'Ann', 'email' => 'ann@example.test' ),
		array( 'date' => '2026-06-01', 'status_class' => 'cancelled', 'customer' => 'Bo', 'email' => 'bo@example.test' ),
		array( 'date' => '2026-06-02', 'status_class' => 'pending', 'customer' => 'Cy', 'email' => 'cy@example.test' ),
		array( 'date' => '2026-06-02', 'status_class' => 'attended' ),
		array( 'date' => '2026-06-03', 'status_class' => 'weird' ),
		array( 'date' => '2026-07-09', 'status_class' => 'confirmed' ),
	);

	$s = $S::summarise( $items, '2026-06-01', '2026-06-03' );
	tzsem_assert_same( 3, count( $s['days'] ), 'one row per day in the range, including empty days' );
	tzsem_assert_same( 5, $s['totals']['appointments'], 'out-of-range appointment is not counted' );
	tzsem_assert_same( 1, $s['totals']['cancelled'], 'cancelled appointments are counted once' );
	tzsem_assert_same( 4, $s['totals']['active'], 'active is appointments minus cancelled' );
	tzsem_assert_same( 1, $s['totals']['other'], 'an unknown status goes to the other bucket, still counted' );
	tzsem_assert( true === $s['reconciled'], 'summary reports reconciled' );
	tzsem_assert_same( $s['totals']['appointments'], array_sum( array_column( $s['days'], 'appointments' ) ), 'day rows add to the total' );

	$empty = $S::summarise( array(), '2026-06-01', '2026-06-01' );
	tzsem_assert( 1 === count( $empty['days'] ) && 0 === $empty['totals']['appointments'], 'no items gives zero counts for each day' );

	tzsem_throws( function () use ( $S ) { $S::summarise( array(), '2026-06-05', '2026-06-01' ); }, 'range that ends before it starts is refused' );
	tzsem_throws( function () use ( $S ) { $S::summarise( array(), '2026-02-30', '2026-03-01' ); }, 'impossible date is refused' );
	tzsem_throws( function () use ( $S ) { $S::summarise( array(), '2025-01-01', '2026-06-01' ); }, 'range longer than a year is refused' );
	tzsem_throws( function () use ( $S ) { $S::summarise( array( array( 'status_class' => 'confirmed' ) ), '2026-06-01', '2026-06-01' ); }, 'item without a date is refused' );

	$rows = $S::csv_rows( $s );
	tzsem_assert_same( array( 'date', 'appointments', 'cancelled', 'active' ), array_keys( $rows[0] ), 'csv rows carry only date and counts' );
	$csv = TZSEM_Booking_Reports::csv( array( 'date', 'appointments', 'cancelled', 'active' ), $rows );
	tzsem_assert( false === strpos( $csv, '@example.test' ) && false === strpos( $csv, 'Ann' ), 'csv holds no customer names or emails' );
	tzsem_assert( 0 === strpos( $csv, '"date","appointments","cancelled","active"' ) || 0 === strpos( $csv, 'date,appointments,cancelled,active' ), 'csv header matches the requested columns' );
	tzsem_throws( function () { TZSEM_Booking_Reports::csv( array( 'customer' ), array() ); }, 'csv refuses a column outside the allowlist' );

	// Booked minutes (T5): active appointments only, from stored start and end; unusable times are counted, not guessed.
	$timed = array(
		array( 'date' => '2026-06-01', 'status_class' => 'confirmed', 'start' => '09:00', 'end' => '10:30' ),
		array( 'date' => '2026-06-01', 'status_class' => 'attended', 'start' => '11:00', 'end' => '11:30' ),
		array( 'date' => '2026-06-01', 'status_class' => 'cancelled', 'start' => '12:00', 'end' => '13:00' ),
		array( 'date' => '2026-06-02', 'status_class' => 'pending', 'start' => '09:00', 'end' => '' ),
		array( 'date' => '2026-06-02', 'status_class' => 'pending', 'start' => '10:00', 'end' => '09:00' ),
		array( 'date' => '2026-06-02', 'status_class' => 'pending', 'start' => '25:00', 'end' => '26:00' ),
	);
	$t = $S::summarise( $timed, '2026-06-01', '2026-06-02' );
	tzsem_assert_same( 120, $t['totals']['booked_minutes'], 'booked minutes add active appointments only (90 + 30)' );
	tzsem_assert_same( 3, $t['totals']['duration_unknown'], 'missing, reversed and out-of-clock times are counted as unknown' );
	tzsem_assert_same( 120, $t['days'][0]['booked_minutes'], 'booked minutes are reported per day (90 confirmed + 30 attended)' );
	tzsem_assert_same( 0, $t['days'][1]['booked_minutes'], 'a day with only unknown times has zero booked minutes' );
	tzsem_assert_same( 1, $t['totals']['cancelled'], 'cancelled appointment with times is still counted as cancelled, not as minutes' );
	tzsem_assert_same( array( 'date', 'appointments', 'cancelled', 'active' ), array_keys( $S::csv_rows( $t )[0] ), 'minutes do not leak into the CSV columns' );

	// Permission isolation for the summary path: the summary is pure, the admin screen gates it on the capability.
	$admin = file_get_contents( dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-report-admin.php' );
	tzsem_assert( false !== strpos( $admin, "const CAP  = 'manage_options';" ), 'report screen is limited to manage_options' );
	tzsem_assert( false !== strpos( $admin, 'TZSEM_Booking_View::fetch( $from, $to, 0 )' ), 'report reads appointments through the company-scoped fetch' );
}


// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure (issue #192).
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
