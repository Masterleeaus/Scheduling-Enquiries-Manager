<?php
/**
 * Pure tests for the enquiries-by-lead-source breakdown on the booking report screen (issue #365, T1).
 * Synthetic rows only. The admin read is checked by source inspection, because WordPress is not loaded here.
 */

function tzsem_test_lead_source_breakdown() {
	$B = 'TZSEM_Booking_Reports';

	// Stored source text maps to the report's lead source list. Unlisted text is 'other', empty is 'unknown'.
	tzsem_assert_same( 'web_form', $B::normalise_lead_source( 'website-form' ), 'website-form maps to web_form' );
	tzsem_assert_same( 'phone', $B::normalise_lead_source( 'Phone' ), 'source matching ignores case' );
	tzsem_assert_same( 'walk_in', $B::normalise_lead_source( ' walk-in ' ), 'source matching trims whitespace' );
	tzsem_assert_same( 'other', $B::normalise_lead_source( 'radio-advert' ), 'unlisted source text maps to other' );
	tzsem_assert_same( 'unknown', $B::normalise_lead_source( '' ), 'empty source maps to unknown' );
	tzsem_assert_same( 'unknown', $B::normalise_lead_source( null ), 'null source maps to unknown' );
	tzsem_assert_same( 'unknown', $B::normalise_lead_source( array( 'phone' ) ), 'non-string source maps to unknown' );
	foreach ( $B::SOURCE_ALIASES as $alias => $target ) {
		tzsem_assert( in_array( $target, $B::LEAD_SOURCES, true ), 'alias ' . $alias . ' targets a listed lead source' );
	}

	// Window: whole days, inclusive, in UTC. Month and leap-year ends roll over correctly.
	$w = $B::utc_window( '2026-05-01', '2026-05-31' );
	tzsem_assert_same( array( 'start' => '2026-05-01 00:00:00', 'end' => '2026-06-01 00:00:00' ), $w, 'window covers May 1 to May 31 inclusive' );
	$leap = $B::utc_window( '2028-02-28', '2028-02-29' );
	tzsem_assert_same( '2028-03-01 00:00:00', $leap['end'], 'window end rolls over a leap day' );
	tzsem_assert( null === $B::utc_window( '2026-06-01', '2026-05-01' ), 'reversed window is rejected' );
	tzsem_assert( null === $B::utc_window( '2026-02-30', '2026-03-01' ), 'impossible date is rejected' );

	$rows = array(
		array( 'source' => 'website-form', 'received_utc' => '2026-05-02 09:00:00' ),
		array( 'source' => 'phone', 'received_utc' => '2026-05-31 23:59:59' ),
		array( 'source' => '', 'received_utc' => '2026-05-15 12:00:00' ),
		array( 'source' => 'referral', 'received_utc' => '2026-06-01 00:00:00' ),
		array( 'source' => 'phone', 'received_utc' => '2026-04-30 23:59:59' ),
		array( 'source' => 'radio', 'received_utc' => '2026-05-20 08:00:00' ),
	);
	$b = $B::lead_source_breakdown( '2026-05-01', '2026-05-31', $rows );
	tzsem_assert_same( 4, $b['total'], 'breakdown counts only enquiries received in range' );
	tzsem_assert_same( 1, $b['by_lead_source']['web_form'], 'website-form counted as web_form' );
	tzsem_assert_same( 1, $b['by_lead_source']['phone'], 'last second of the last day is in range, first second of next day is not' );
	tzsem_assert_same( 1, $b['by_lead_source']['unknown'], 'empty source counted as unknown, not dropped' );
	tzsem_assert_same( 1, $b['by_lead_source']['other'], 'unlisted source counted as other' );
	tzsem_assert_same( 0, $b['by_lead_source']['referral'], 'enquiry on the day after the range is excluded' );
	tzsem_assert_same( $B::LEAD_SOURCES, array_keys( $b['by_lead_source'] ), 'every lead source key is present in order' );
	tzsem_assert( $b['reconciled'] === true, 'breakdown is reconciled' );

	// Per-enquiry list (T1): newest first, in range only, mapped source, and only received time and source kept.
	tzsem_assert_same( 4, $b['recent_shown'], 'recent list holds every in-range enquiry when under the cap' );
	tzsem_assert_same( '2026-05-31 23:59:59', $b['recent'][0]['received_utc'], 'recent list is sorted newest first' );
	tzsem_assert_same( 'phone', $b['recent'][0]['source'], 'recent list shows the mapped source' );
	tzsem_assert_same( array( 'received_utc', 'source' ), array_keys( $b['recent'][0] ), 'recent rows carry only received time and source' );
	tzsem_assert( false === strpos( json_encode( $b['recent'] ), 'radio' ), 'recent list never shows raw unlisted source text' );
	$many_recent = array();
	for ( $i = 0; $i < $B::MAX_RECENT_ENQUIRIES + 50; $i++ ) {
		$many_recent[] = array( 'source' => 'phone', 'received_utc' => sprintf( '2026-05-%02d 10:00:00', 1 + ( $i % 28 ) ) );
	}
	$capped = $B::lead_source_breakdown( '2026-05-01', '2026-05-31', $many_recent );
	tzsem_assert_same( $B::MAX_RECENT_ENQUIRIES + 50, $capped['total'], 'capped list still counts every enquiry in the totals' );
	tzsem_assert_same( $B::MAX_RECENT_ENQUIRIES, $capped['recent_shown'], 'recent list is capped at MAX_RECENT_ENQUIRIES' );
	tzsem_assert_same( 50 + $B::MAX_RECENT_ENQUIRIES, $capped['by_lead_source']['phone'], 'per-source count is not capped with the list' );

	$empty = $B::lead_source_breakdown( '2025-01-01', '2025-01-31', $rows );
	tzsem_assert_same( 0, $empty['total'], 'empty range has zero total' );
	tzsem_assert_same( 0, array_sum( $empty['by_lead_source'] ), 'empty range has zero per-source counts' );

	tzsem_throws( function () use ( $B ) { $B::lead_source_breakdown( '2026-06-01', '2026-05-01', array() ); }, 'reversed range throws' );
	tzsem_throws( function () use ( $B ) { $B::lead_source_breakdown( '2026-05-01', '2026-05-31', 'rows' ); }, 'non-array rows throw' );
	tzsem_throws( function () use ( $B ) { $B::lead_source_breakdown( '2026-05-01', '2026-05-31', array( array( 'source' => 'phone' ) ) ); }, 'row without received_utc throws' );
	tzsem_throws( function () use ( $B ) { $B::lead_source_breakdown( '2026-05-01', '2026-05-31', array( array( 'source' => 'phone', 'received_utc' => '2026-02-30 10:00:00' ) ) ); }, 'impossible received date throws' );
	tzsem_throws( function () use ( $B ) { $B::lead_source_breakdown( '2026-05-01', '2026-05-31', array( array( 'source' => 'phone', 'received_utc' => '2026-05-02' ) ) ); }, 'received_utc without a time throws' );
	tzsem_throws( function () use ( $B ) {
		$many = array_fill( 0, $B::MAX_ENQUIRY_ROWS + 1, array( 'source' => 'phone', 'received_utc' => '2026-05-02 10:00:00' ) );
		$B::lead_source_breakdown( '2026-05-01', '2026-05-31', $many );
	}, 'more rows than the cap throws' );

	// Source inspection of the admin read: company scope, capability gates and the column allowlist.
	$admin = file_get_contents( dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-report-admin.php' );
	tzsem_assert( false !== strpos( $admin, 'WHERE company_id = %d AND received_utc >= %s AND received_utc < %s' ), 'lead source read is company scoped and bounded by the UTC window' );
	tzsem_assert( false !== strpos( $admin, "'SELECT source, received_utc FROM %i" ), 'lead source read selects only source and received time' );
	tzsem_assert( false === strpos( $admin, 'SELECT *' ), 'lead source read does not select whole enquiry rows' );
	tzsem_assert( false !== strpos( $admin, 'TZSEM_Company_Read_Context::id()' ), 'lead source read takes the company from the read context' );
	tzsem_assert_same( 7, substr_count( $admin, 'current_user_can( self::CAP )' ), 'menu, render, CSV export, the two saved-view handlers and the two saved-view writes each check the report capability' );
	tzsem_assert( false !== strpos( $admin, "check_admin_referer( 'tzsem_booking_report_csv' )" ), 'CSV export still verifies its nonce' );
	tzsem_assert( false !== strpos( $admin, "foreach ( \$lead['breakdown']['recent'] as \$enquiry )" ), 'recent enquiry list is rendered from the scoped breakdown only' );
	tzsem_assert( false !== strpos( $admin, "esc_html( \$enquiry['received_utc'] ) . '</td><td>' . esc_html( self::lead_source_label(" ), 'recent enquiry rows show only received time and the source label' );
	tzsem_assert_same( 1, substr_count( $admin, 'self::lead_sources( $from, $to, $sources )' ), 'lead source read is called once, from render' );
	tzsem_assert( false !== strpos( $admin, "public static function render() {\n\t\tif ( ! current_user_can( self::CAP ) ) { return; }\n\t\t\$company = TZSEM_Company_Read_Context::id();" ), 'render returns before any read when the viewer lacks the capability' );
	tzsem_assert( false !== strpos( $admin, "TZSEM_Booking_Reports::csv( array( 'date', 'appointments', 'cancelled', 'active' )" ), 'CSV export keeps the date and count columns only, with no per-enquiry rows' );
}

// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure.
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
