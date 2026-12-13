<?php
/**
 * Booking report screen and CSV export for the administrator (issue #12).
 *
 * Reads the same appointments as the Calendar, through TZSEM_Booking_View::fetch() (company scoped), and
 * summarises them per day. The export refuses to write a file when the read was truncated, so a CSV never
 * shows partial counts as complete. It holds dates and counts only.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-booking-view.php';
require_once __DIR__ . '/class-tzsem-booking-reports.php';
require_once __DIR__ . '/class-tzsem-booking-report-summary.php';
require_once __DIR__ . '/class-tzsem-company-read-context.php';
require_once __DIR__ . '/class-tzsem-tables.php';

final class TZSEM_Booking_Report_Admin {

	const PAGE = 'tzsem-booking-report';
	const CAP  = 'manage_options';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 137 );
		add_action( 'admin_post_tzsem_booking_report_csv', array( __CLASS__, 'handle_csv' ) );
	}

	public static function menu() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$parent = class_exists( 'TZSEM_Admin_Menu' ) ? TZSEM_Admin_Menu::PARENT : '';
		add_submenu_page( $parent, __( 'Booking report', 'titan-zero-scheduling-enquiries-manager' ), __( 'Booking report', 'titan-zero-scheduling-enquiries-manager' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** Range from the request, defaulting to the last 30 days ending today (UTC). Invalid input falls back to the default. */
	private static function range( $from, $to ) {
		$today = gmdate( 'Y-m-d' );
		$to    = is_string( $to ) && '' !== $to ? $to : $today;
		$from  = is_string( $from ) && '' !== $from ? $from : gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS );
		return array( $from, $to );
	}

	/** @return array{summary: ?array, error: string, truncated: bool} */
	private static function build( $from, $to ) {
		$out = array( 'summary' => null, 'error' => '', 'truncated' => false );
		$read = TZSEM_Booking_View::fetch( $from, $to, 0 );
		if ( empty( $read['available'] ) ) { $out['error'] = 'no_company'; return $out; }
		$out['truncated'] = ! empty( $read['truncated'] );
		try {
			$out['summary'] = TZSEM_Booking_Report_Summary::summarise( $read['items'], $from, $to );
		} catch ( InvalidArgumentException $e ) {
			$out['error'] = $e->getMessage();
		}
		return $out;
	}

	/**
	 * Enquiries per lead source for the current company and range. Reads only source and received time, scoped by
	 * company_id in the WHERE clause. Returns breakdown null with an error code when the read fails or is truncated.
	 *
	 * @return array{breakdown: ?array, error: string}
	 */
	private static function lead_sources( $from, $to ) {
		global $wpdb;
		$out        = array( 'breakdown' => null, 'error' => '' );
		$company_id = TZSEM_Company_Read_Context::id();
		if ( $company_id < 1 ) { $out['error'] = 'no_company'; return $out; }
		$window = TZSEM_Booking_Reports::utc_window( $from, $to );
		if ( null === $window ) { $out['error'] = 'invalid_date_range'; return $out; }
		$limit = TZSEM_Booking_Reports::MAX_ENQUIRY_ROWS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own enquiries table; values are bound with prepare(). Caching would show stale counts on a live report.
		$rows  = $wpdb->get_results( $wpdb->prepare(
			'SELECT source, received_utc FROM %i WHERE company_id = %d AND received_utc >= %s AND received_utc < %s ORDER BY id DESC LIMIT %d',
			$wpdb->prefix . TZSEM_Tables::ENQUIRIES, $company_id, $window['start'], $window['end'], $limit + 1
		), ARRAY_A );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { $out['error'] = 'read_failed'; return $out; }
		if ( count( $rows ) > $limit ) { $out['error'] = 'truncated'; return $out; }
		try {
			$out['breakdown'] = TZSEM_Booking_Reports::lead_source_breakdown( $from, $to, $rows );
		} catch ( InvalidArgumentException $e ) {
			$out['error'] = $e->getMessage();
		}
		return $out;
	}

	/** Display labels for LEAD_SOURCES values. */
	private static function lead_source_label( $source ) {
		$labels = array(
			'phone'    => __( 'Phone', 'titan-zero-scheduling-enquiries-manager' ),
			'web_form' => __( 'Web form', 'titan-zero-scheduling-enquiries-manager' ),
			'walk_in'  => __( 'Walk-in', 'titan-zero-scheduling-enquiries-manager' ),
			'referral' => __( 'Referral', 'titan-zero-scheduling-enquiries-manager' ),
			'social'   => __( 'Social', 'titan-zero-scheduling-enquiries-manager' ),
			'other'    => __( 'Other', 'titan-zero-scheduling-enquiries-manager' ),
			'unknown'  => __( 'Unknown', 'titan-zero-scheduling-enquiries-manager' ),
		);
		return $labels[ $source ] ?? $source;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only date range for the report; no state changes.
	/**
	 * Site-wide utilisation for the range (owner decision, issue #533, 2026-12-13): booked minutes on active
	 * appointments divided by the bookable minutes of active locations that have weekly hours set, capped at 100%.
	 * Null when no active location has weekly hours, so no rate is guessed.
	 *
	 * @return array{rate:float,capacity_minutes:int}|null
	 */
	public static function utilisation( $booked_minutes, $from, $to ) {
		$company = TZSEM_Company_Read_Context::id();
		if ( $company < 1 || ! class_exists( 'TZSEM_Location_Store' ) || ! class_exists( 'TZSEM_Location_Registry' ) ) { return null; }
		$start = date_create_immutable( (string) $from );
		$end   = date_create_immutable( (string) $to );
		if ( false === $start || false === $end || $end < $start ) { return null; }
		$days     = (int) $start->diff( $end )->days + 1;
		$capacity = array_sum( TZSEM_Location_Registry::capacity_minutes( TZSEM_Location_Store::locations( (string) $company )['locations'], $days ) );
		if ( $capacity < 1 ) { return null; }
		return array( 'rate' => min( 1.0, max( 0, (int) $booked_minutes ) / $capacity ), 'capacity_minutes' => (int) $capacity );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		list( $from, $to ) = self::range(
			isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : null,
			isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : null
		);
		$built = self::build( $from, $to );

		echo '<div class="wrap"><h1>' . esc_html__( 'Booking report', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<label>' . esc_html__( 'From', 'titan-zero-scheduling-enquiries-manager' ) . ' <input type="date" name="from" value="' . esc_attr( $from ) . '"></label> ';
		echo '<label>' . esc_html__( 'To', 'titan-zero-scheduling-enquiries-manager' ) . ' <input type="date" name="to" value="' . esc_attr( $to ) . '"></label> ';
		echo '<button class="button" type="submit">' . esc_html__( 'Show', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';

		if ( 'no_company' === $built['error'] ) {
			echo '<p>' . esc_html__( 'Set up your business first. The report applies to one business at a time.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
			return;
		}
		if ( '' !== $built['error'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The report could not be built from the stored appointments, so no figures are shown. Check the date range and try again.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div></div>';
			return;
		}
		if ( $built['truncated'] ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The date range has more stored records than one report can read. Narrow the range. CSV export is off until it fits.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
		}
		$summary = $built['summary'];
		$totals  = $summary['totals'];
		echo '<h2>' . esc_html__( 'Appointments', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<p>' . esc_html( sprintf(
			/* translators: 1: appointments, 2: cancelled, 3: active. */
			__( '%1$d appointments, %2$d cancelled, %3$d active.', 'titan-zero-scheduling-enquiries-manager' ),
			$totals['appointments'], $totals['cancelled'], $totals['active']
		) ) . '</p>';
		echo '<p>' . esc_html( sprintf(
			/* translators: 1: booked minutes, 2: active appointments without a usable end time. */
			__( '%1$d booked minutes on active appointments. %2$d active appointments have no usable end time and are not counted in minutes.', 'titan-zero-scheduling-enquiries-manager' ),
			$totals['booked_minutes'], $totals['duration_unknown']
		) ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Appointments', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Cancelled', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Active', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
		foreach ( $summary['days'] as $day ) {
			echo '<tr><td>' . esc_html( $day['date'] ) . '</td><td>' . esc_html( (string) $day['appointments'] ) . '</td><td>' . esc_html( (string) $day['cancelled'] ) . '</td><td>' . esc_html( (string) $day['active'] ) . '</td></tr>';
		}
		echo '</tbody></table>';

		if ( ! $built['truncated'] ) {
			echo '<p><a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'tzsem_booking_report_csv', 'from' => $from, 'to' => $to ), admin_url( 'admin-post.php' ) ), 'tzsem_booking_report_csv' ) ) . '">' . esc_html__( 'Download CSV', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
		}

		$lead = self::lead_sources( $from, $to );
		echo '<h2>' . esc_html__( 'Enquiries by lead source', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		if ( null === $lead['breakdown'] ) {
			$message = 'truncated' === $lead['error']
				? __( 'The date range has more enquiries than one report can count. Narrow the range.', 'titan-zero-scheduling-enquiries-manager' )
				: __( 'Lead source figures could not be read, so none are shown.', 'titan-zero-scheduling-enquiries-manager' );
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $message ) . '</p></div>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Lead source', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Enquiries', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			foreach ( $lead['breakdown']['by_lead_source'] as $source => $count ) {
				echo '<tr><td>' . esc_html( self::lead_source_label( (string) $source ) ) . '</td><td>' . esc_html( (string) $count ) . '</td></tr>';
			}
			echo '<tr><th>' . esc_html__( 'Total', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html( (string) $lead['breakdown']['total'] ) . '</th></tr>';
			echo '</tbody></table>';

			echo '<h3>' . esc_html__( 'Recent enquiries', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
			if ( (int) $lead['breakdown']['total'] > (int) $lead['breakdown']['recent_shown'] ) {
				echo '<p>' . esc_html( sprintf(
					/* translators: 1: rows shown, 2: total enquiries in range. */
					__( 'Showing the newest %1$d of %2$d enquiries.', 'titan-zero-scheduling-enquiries-manager' ),
					(int) $lead['breakdown']['recent_shown'], (int) $lead['breakdown']['total']
				) ) . '</p>';
			}
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Received (UTC)', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Lead source', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			foreach ( $lead['breakdown']['recent'] as $enquiry ) {
				echo '<tr><td>' . esc_html( $enquiry['received_utc'] ) . '</td><td>' . esc_html( self::lead_source_label( (string) $enquiry['source'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		$util = self::utilisation( (int) $totals['booked_minutes'], $from, $to );
		echo '<h2>' . esc_html__( 'Utilisation', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		if ( null === $util ) {
			echo '<p>' . esc_html__( 'No utilisation rate is shown. Set bookable hours per week on your active locations (Locations screen) to see one.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		} else {
			echo '<p>' . esc_html( sprintf(
				/* translators: 1: utilisation percentage, 2: booked minutes, 3: bookable minutes. */
				__( '%1$s%% of bookable time was booked: %2$d of %3$d minutes, across active locations with bookable hours set.', 'titan-zero-scheduling-enquiries-manager' ),
				number_format_i18n( $util['rate'] * 100, 1 ), (int) $totals['booked_minutes'], $util['capacity_minutes']
			) ) . '</p>';
		}

		echo '<h2>' . esc_html__( 'Not measured yet', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<p>' . esc_html__( 'This plugin does not store these yet, so the report does not show them: first-response time, revenue and refunds, and enquiry-to-booking conversion.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		echo '</div>';
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- check_admin_referer() below verifies the nonce.
	public static function handle_csv() {
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'You do not have permission to export this report.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( 'tzsem_booking_report_csv' );
		list( $from, $to ) = self::range(
			isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : null,
			isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : null
		);
		$built = self::build( $from, $to );
		if ( null === $built['summary'] || $built['truncated'] ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) ) );
			exit;
		}
		$csv = TZSEM_Booking_Reports::csv( array( 'date', 'appointments', 'cancelled', 'active' ), TZSEM_Booking_Report_Summary::csv_rows( $built['summary'] ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="booking-report-' . $from . '-to-' . $to . '.csv"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body; cells are neutralised by TZSEM_Booking_Reports::csv().
		echo $csv;
		exit;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
}
