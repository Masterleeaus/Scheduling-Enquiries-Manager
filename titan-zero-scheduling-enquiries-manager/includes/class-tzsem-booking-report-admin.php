<?php
/**
 * Booking report screen and CSV export for the administrator (issue #12).
 *
 * Reads the same appointments as the Calendar, through TZSEM_Booking_View::fetch() (company scoped), and
 * summarises them per day. The export refuses to write a file when the read was truncated, so a CSV never
 * shows partial counts as complete. It holds dates and counts only.
 *
 * Issue #365 (owner decisions D1 to D4 in issue #533, 2026-12-13) adds, for administrators only:
 * - enquiry-to-booking conversion from explicit links, and the median time to the first logged reply (D2);
 * - revenue from settled payments recorded by this plugin, less refunds (D1). The plugin records no payments, so the
 *   screen says so and shows no figure;
 * - saved views of the report filters, kept per company in the tzsem_report_views_{company} option (D3);
 * - customer segments by service and by location for this site, as counts only (D4).
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-booking-view.php';
require_once __DIR__ . '/class-tzsem-booking-reports.php';
require_once __DIR__ . '/class-tzsem-booking-report-summary.php';
require_once __DIR__ . '/class-tzsem-company-read-context.php';
require_once __DIR__ . '/class-tzsem-tables.php';
require_once __DIR__ . '/class-tzsem-customer-segments.php';
require_once __DIR__ . '/class-tzsem-report-saved-views.php';
require_once __DIR__ . '/class-tzsem-enquiry-outcomes.php';

final class TZSEM_Booking_Report_Admin {

	const PAGE = 'tzsem-booking-report';
	const CAP  = 'manage_options';

	/** Saved report views, one option per company (owner decision D3: administrators only). */
	const VIEWS_PREFIX = 'tzsem_report_views_';
	const VIEW_SAVE    = 'tzsem_report_view_save';
	const VIEW_DELETE  = 'tzsem_report_view_delete';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 137 );
		add_action( 'admin_post_tzsem_booking_report_csv', array( __CLASS__, 'handle_csv' ) );
		add_action( 'admin_post_' . self::VIEW_SAVE, array( __CLASS__, 'handle_save_view' ) );
		add_action( 'admin_post_' . self::VIEW_DELETE, array( __CLASS__, 'handle_delete_view' ) );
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

	/** Lead sources chosen on the report, or null for all. Unknown values are dropped. */
	private static function sources( $raw ) {
		if ( ! is_array( $raw ) ) { return null; }
		$out = array_values( array_unique( array_intersect( array_map( 'strval', $raw ), TZSEM_Booking_Reports::LEAD_SOURCES ) ) );
		return empty( $out ) ? null : $out;
	}

	/** @return array{summary: ?array, error: string, truncated: bool, items: array} */
	private static function build( $from, $to ) {
		$out = array( 'summary' => null, 'error' => '', 'truncated' => false, 'items' => array() );
		$read = TZSEM_Booking_View::fetch( $from, $to, 0 );
		if ( empty( $read['available'] ) ) { $out['error'] = 'no_company'; return $out; }
		$out['truncated'] = ! empty( $read['truncated'] );
		$out['items']     = is_array( $read['items'] ) ? $read['items'] : array();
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
	private static function lead_sources( $from, $to, $sources = null ) {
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
		$rows = self::only_sources( $rows, $sources );
		try {
			$out['breakdown'] = TZSEM_Booking_Reports::lead_source_breakdown( $from, $to, $rows );
		} catch ( InvalidArgumentException $e ) {
			$out['error'] = $e->getMessage();
		}
		return $out;
	}

	/** Rows whose mapped lead source is in $sources; every row when $sources is null. */
	private static function only_sources( $rows, $sources ) {
		if ( null === $sources ) { return $rows; }
		return array_values( array_filter( $rows, function ( $row ) use ( $sources ) {
			return is_array( $row ) && in_array( TZSEM_Booking_Reports::normalise_lead_source( $row['source'] ?? null ), $sources, true );
		} ) );
	}

	/**
	 * Conversion and first-response figures for the current company and range (owner decision D2). An enquiry counts
	 * as booked only through its explicit booking link, and only while that booking still exists for the company.
	 *
	 * @return array{outcomes: ?array, error: string}
	 */
	private static function enquiry_outcomes( $from, $to, $sources = null ) {
		global $wpdb;
		$out        = array( 'outcomes' => null, 'error' => '' );
		$company_id = TZSEM_Company_Read_Context::id();
		if ( $company_id < 1 ) { $out['error'] = 'no_company'; return $out; }
		if ( ! TZSEM_Enquiry_Outcomes::available() ) { $out['error'] = 'not_ready'; return $out; }
		$window = TZSEM_Booking_Reports::utc_window( $from, $to );
		if ( null === $window ) { $out['error'] = 'invalid_date_range'; return $out; }
		$limit = TZSEM_Booking_Reports::MAX_ENQUIRY_ROWS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own enquiries and bookings tables; values are bound with prepare(). Caching would show stale figures on a live report.
		$rows  = $wpdb->get_results( $wpdb->prepare(
			'SELECT e.source, e.received_utc, e.first_response_utc, CASE WHEN b.id IS NULL THEN 0 ELSE 1 END AS booked FROM %i e LEFT JOIN %i b ON b.id = e.booking_id AND b.company_id = e.company_id WHERE e.company_id = %d AND e.received_utc >= %s AND e.received_utc < %s ORDER BY e.id DESC LIMIT %d',
			$wpdb->prefix . TZSEM_Tables::ENQUIRIES, $wpdb->prefix . TZSEM_Tables::BOOKINGS, $company_id, $window['start'], $window['end'], $limit + 1
		), ARRAY_A );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { $out['error'] = 'read_failed'; return $out; }
		if ( count( $rows ) > $limit ) { $out['error'] = 'truncated'; return $out; }
		try {
			$out['outcomes'] = TZSEM_Booking_Reports::enquiry_outcomes( $from, $to, self::only_sources( $rows, $sources ) );
		} catch ( InvalidArgumentException $e ) {
			$out['error'] = $e->getMessage();
		}
		return $out;
	}

	/** Option that holds one company's saved views. */
	public static function views_option( $company ) {
		return self::VIEWS_PREFIX . absint( $company );
	}

	/**
	 * Saved views for one company, validated. A stored set that no longer validates is not used (fail closed).
	 *
	 * @return array
	 */
	public static function saved_views( $company ) {
		$company = absint( $company );
		if ( $company < 1 ) { return array(); }
		$stored = get_option( self::views_option( $company ), array() );
		try {
			return TZSEM_Report_Saved_Views::validate_set( (string) $company, is_array( $stored ) ? $stored : array() );
		} catch ( InvalidArgumentException $e ) {
			return array();
		}
	}

	/**
	 * Saves the current filters as a named view for the request's company. A view with the same name is replaced.
	 * Administrators only (owner decision D3); the capability is checked here as well as in the handler.
	 *
	 * @return string|WP_Error The saved view id.
	 */
	public static function save_view( $name, $from, $to, $sources ) {
		if ( ! current_user_can( self::CAP ) ) { return new WP_Error( 'forbidden', __( 'You do not have permission to save report views.', 'titan-zero-scheduling-enquiries-manager' ) ); }
		$company = TZSEM_Company_Read_Context::id();
		if ( $company < 1 ) { return new WP_Error( 'no_company', __( 'Set up your business first.', 'titan-zero-scheduling-enquiries-manager' ) ); }
		$raw = array(
			'id'           => str_replace( '-', '', wp_generate_uuid4() ),
			'company_id'   => (string) $company,
			'name'         => is_string( $name ) ? trim( $name ) : '',
			'from'         => $from,
			'to'           => $to,
			'lead_sources' => self::sources( $sources ),
		);
		try {
			$set = TZSEM_Report_Saved_Views::upsert( (string) $company, self::saved_views( $company ), $raw );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( $e->getMessage(), __( 'The view could not be saved.', 'titan-zero-scheduling-enquiries-manager' ) );
		}
		update_option( self::views_option( $company ), $set, false );
		foreach ( $set as $view ) {
			if ( strtolower( $view['name'] ) === strtolower( $raw['name'] ) ) { return $view['id']; }
		}
		return new WP_Error( 'not_saved', __( 'The view could not be saved.', 'titan-zero-scheduling-enquiries-manager' ) );
	}

	/** Deletes one saved view of the request's company. Administrators only. @return true|WP_Error */
	public static function delete_view( $id ) {
		if ( ! current_user_can( self::CAP ) ) { return new WP_Error( 'forbidden', __( 'You do not have permission to delete report views.', 'titan-zero-scheduling-enquiries-manager' ) ); }
		$company = TZSEM_Company_Read_Context::id();
		if ( $company < 1 ) { return new WP_Error( 'no_company', __( 'Set up your business first.', 'titan-zero-scheduling-enquiries-manager' ) ); }
		try {
			$set = TZSEM_Report_Saved_Views::remove( (string) $company, self::saved_views( $company ), (string) $id );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( $e->getMessage(), __( 'The view could not be deleted.', 'titan-zero-scheduling-enquiries-manager' ) );
		}
		update_option( self::views_option( $company ), $set, false );
		return true;
	}

	/** Report page address with the given query arguments. */
	private static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/** Admin-post: save the posted filters as a view. POST, capability and nonce are checked. */
	public static function handle_save_view() {
		self::require_post();
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'You do not have permission to save report views.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( self::VIEW_SAVE );
		$name    = isset( $_POST['view_name'] ) ? sanitize_text_field( wp_unslash( $_POST['view_name'] ) ) : '';
		$from    = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		$to      = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$sources = isset( $_POST['sources'] ) && is_array( $_POST['sources'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['sources'] ) ) : null;
		$result  = self::save_view( $name, $from, $to, $sources );
		wp_safe_redirect( self::page_url( is_wp_error( $result ) ? array( 'view_error' => 'save' ) : array( 'view' => $result, 'view_saved' => 1 ) ) );
		exit;
	}

	/** Admin-post: delete one saved view. POST, capability and nonce are checked. */
	public static function handle_delete_view() {
		self::require_post();
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'You do not have permission to delete report views.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( self::VIEW_DELETE );
		$id     = isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '';
		$result = self::delete_view( $id );
		wp_safe_redirect( self::page_url( is_wp_error( $result ) ? array( 'view_error' => 'delete' ) : array( 'view_deleted' => 1 ) ) );
		exit;
	}

	private static function require_post() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
		}
	}

	/** Display name of a segment key: a service name, or a location name from the location registry. */
	private static function segment_label( $key, $kind, $location_names ) {
		if ( '' === $key ) {
			return 'service' === $kind ? __( 'No service', 'titan-zero-scheduling-enquiries-manager' ) : __( 'No location', 'titan-zero-scheduling-enquiries-manager' );
		}
		return 'location' === $kind && isset( $location_names[ $key ] ) ? $location_names[ $key ] : $key;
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
		$company = TZSEM_Company_Read_Context::id();
		$views   = self::saved_views( $company );
		$view_id = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$view    = '' !== $view_id ? TZSEM_Report_Saved_Views::find( $views, $view_id ) : null;
		if ( null !== $view ) {
			$from    = $view['from'];
			$to      = $view['to'];
			$sources = $view['lead_sources'];
		} else {
			list( $from, $to ) = self::range(
				isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : null,
				isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : null
			);
			$sources = self::sources( isset( $_GET['sources'] ) && is_array( $_GET['sources'] ) ? array_map( 'sanitize_key', wp_unslash( $_GET['sources'] ) ) : null );
		}
		$built = self::build( $from, $to );

		echo '<div class="wrap"><h1>' . esc_html__( 'Booking report', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
		if ( isset( $_GET['view_saved'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Report view saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
		if ( isset( $_GET['view_deleted'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Report view deleted.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
		if ( isset( $_GET['view_error'] ) ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The report view could not be changed. Check the name (up to 80 characters), the dates, and that there are fewer than 50 views.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
		if ( '' !== $view_id && null === $view ) { echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'That saved view was not found, so the default range is shown.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
		if ( null !== $view ) {
			/* translators: %s: saved view name. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Saved view: %s', 'titan-zero-scheduling-enquiries-manager' ), $view['name'] ) ) . '</strong></p>';
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<label>' . esc_html__( 'From', 'titan-zero-scheduling-enquiries-manager' ) . ' <input type="date" name="from" value="' . esc_attr( $from ) . '"></label> ';
		echo '<label>' . esc_html__( 'To', 'titan-zero-scheduling-enquiries-manager' ) . ' <input type="date" name="to" value="' . esc_attr( $to ) . '"></label> ';
		echo '<fieldset class="tzsem-report-sources"><legend>' . esc_html__( 'Lead sources (enquiry figures only; none ticked means all)', 'titan-zero-scheduling-enquiries-manager' ) . '</legend>';
		foreach ( TZSEM_Booking_Reports::LEAD_SOURCES as $source ) {
			echo '<label><input type="checkbox" name="sources[]" value="' . esc_attr( $source ) . '"' . checked( null !== $sources && in_array( $source, $sources, true ), true, false ) . '> ' . esc_html( self::lead_source_label( $source ) ) . '</label> ';
		}
		echo '</fieldset>';
		echo '<button class="button" type="submit">' . esc_html__( 'Show', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';

		if ( 'no_company' === $built['error'] ) {
			echo '<p>' . esc_html__( 'Set up your business first. The report applies to one business at a time.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
			return;
		}

		self::render_saved_views( $views, $view, $from, $to, $sources );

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

		$lead = self::lead_sources( $from, $to, $sources );
		echo '<h2>' . esc_html__( 'Enquiries by lead source', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		if ( null === $lead['breakdown'] ) {
			$message = 'truncated' === $lead['error']
				? __( 'The date range has more enquiries than one report can count. Narrow the range.', 'titan-zero-scheduling-enquiries-manager' )
				: __( 'Lead source figures could not be read, so none are shown.', 'titan-zero-scheduling-enquiries-manager' );
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $message ) . '</p></div>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Lead source', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Enquiries', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			foreach ( $lead['breakdown']['by_lead_source'] as $source => $count ) {
				if ( null !== $sources && ! in_array( (string) $source, $sources, true ) ) { continue; }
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

		self::render_outcomes( self::enquiry_outcomes( $from, $to, $sources ) );

		// Revenue (owner decision D1): settled payments recorded by this plugin, less refunds. The plugin records no
		// payments or refunds, so no figure is shown rather than a zero or a quoted price.
		echo '<h2>' . esc_html__( 'Revenue', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<p>' . esc_html__( 'No revenue figure is shown. Revenue counts settled payments recorded by this plugin, less refunds, and this plugin does not record payments or refunds.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';

		self::render_segments( $built['items'], (int) $company );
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

	/** Saved views list and the form that saves the current filters. Administrators only, like the whole screen. */
	private static function render_saved_views( $views, $current, $from, $to, $sources ) {
		echo '<h2>' . esc_html__( 'Saved views', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		if ( empty( $views ) ) {
			echo '<p>' . esc_html__( 'No saved views yet. Save the dates and lead sources above to open them again later.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped tzsem-report-views"><thead><tr><th>' . esc_html__( 'View', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Dates', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Lead sources', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Actions', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			foreach ( $views as $saved ) {
				$labels = null === $saved['lead_sources'] ? array( __( 'All', 'titan-zero-scheduling-enquiries-manager' ) ) : array_map( array( __CLASS__, 'lead_source_label' ), $saved['lead_sources'] );
				echo '<tr><td><a href="' . esc_url( self::page_url( array( 'view' => $saved['id'] ) ) ) . '">' . esc_html( $saved['name'] ) . '</a></td>';
				echo '<td>' . esc_html( $saved['from'] . ' - ' . $saved['to'] ) . '</td><td>' . esc_html( implode( ', ', $labels ) ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::VIEW_DELETE ) . '"><input type="hidden" name="view" value="' . esc_attr( $saved['id'] ) . '">';
				wp_nonce_field( self::VIEW_DELETE );
				echo '<button class="button" type="submit">' . esc_html__( 'Delete', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tzsem-report-view-save">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::VIEW_SAVE ) . '"><input type="hidden" name="from" value="' . esc_attr( $from ) . '"><input type="hidden" name="to" value="' . esc_attr( $to ) . '">';
		foreach ( null === $sources ? array() : $sources as $source ) {
			echo '<input type="hidden" name="sources[]" value="' . esc_attr( $source ) . '">';
		}
		wp_nonce_field( self::VIEW_SAVE );
		echo '<label>' . esc_html__( 'Save these filters as', 'titan-zero-scheduling-enquiries-manager' ) . ' <input type="text" name="view_name" maxlength="80" required value="' . esc_attr( is_array( $current ) ? $current['name'] : '' ) . '"></label> ';
		echo '<button class="button" type="submit">' . esc_html__( 'Save view', 'titan-zero-scheduling-enquiries-manager' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'Saving with the name of an existing view replaces its filters. Only administrators can see and change saved views.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></form>';
	}

	/** Conversion from explicit booking links and the median time to the first logged reply (owner decision D2). */
	private static function render_outcomes( $result ) {
		echo '<h2>' . esc_html__( 'Enquiry to booking conversion', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		$outcomes = $result['outcomes'];
		if ( null === $outcomes ) {
			if ( 'not_ready' === $result['error'] ) {
				$message = __( 'Conversion and reply figures are not available until the enquiry table is updated. Reload this page as an administrator.', 'titan-zero-scheduling-enquiries-manager' );
			} elseif ( 'truncated' === $result['error'] ) {
				$message = __( 'The date range has more enquiries than one report can count. Narrow the range.', 'titan-zero-scheduling-enquiries-manager' );
			} else {
				$message = __( 'Conversion and reply figures could not be read, so none are shown.', 'titan-zero-scheduling-enquiries-manager' );
			}
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $message ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'An enquiry counts as booked when a booking is linked to it on the Enquiries screen and that booking still exists.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Lead source', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Enquiries', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Booked', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Conversion', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
		foreach ( $outcomes['by_lead_source'] as $source => $bucket ) {
			if ( 0 === $bucket['enquiries'] ) { continue; }
			echo '<tr><td>' . esc_html( self::lead_source_label( (string) $source ) ) . '</td><td>' . esc_html( (string) $bucket['enquiries'] ) . '</td><td>' . esc_html( (string) $bucket['booked'] ) . '</td><td>' . esc_html( self::percent( $bucket['conversion']['rate'] ) ) . '</td></tr>';
		}
		echo '<tr><th>' . esc_html__( 'Total', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html( (string) $outcomes['total'] ) . '</th><th>' . esc_html( (string) $outcomes['booked'] ) . '</th><th>' . esc_html( self::percent( $outcomes['conversion']['rate'] ) ) . '</th></tr>';
		echo '</tbody></table>';

		$response = $outcomes['response'];
		echo '<h2>' . esc_html__( 'Response speed', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		if ( null === $response['median_seconds'] ) {
			echo '<p>' . esc_html__( 'No median is shown: no enquiry in this range has a logged reply. A reply is logged when an approved reply is sent from Draft reply, or when Log reply is pressed on the Enquiries screen.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		} else {
			echo '<p>' . esc_html( sprintf(
				/* translators: 1: median minutes to the first reply, 2: enquiries with a logged reply. */
				__( 'Median time to the first logged reply: %1$s minutes, across %2$d enquiries with a logged reply.', 'titan-zero-scheduling-enquiries-manager' ),
				number_format_i18n( $response['median_seconds'] / 60, 1 ), (int) $response['responded']
			) ) . '</p>';
		}
		echo '<p>' . esc_html( sprintf(
			/* translators: 1: enquiries with no logged reply, 2: enquiries whose logged reply is earlier than the enquiry. */
			__( '%1$d enquiries have no logged reply. %2$d have a reply time earlier than the enquiry and are left out of the median.', 'titan-zero-scheduling-enquiries-manager' ),
			(int) $response['awaiting'], (int) $response['unusable']
		) ) . '</p>';
	}

	/** Customer segments by service and by location for this site, as counts only (owner decision D4). */
	private static function render_segments( $items, $company ) {
		echo '<h2>' . esc_html__( 'Customer segments', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		try {
			$segments = TZSEM_Customer_Segments::by_service_and_location( $items );
		} catch ( InvalidArgumentException $e ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Customer segments could not be built, so none are shown.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html( sprintf(
			/* translators: 1: active appointments, 2: customers, 3: appointments without an email address. */
			__( 'Active appointments in this range on this site: %1$d, for %2$d customers. A customer is counted by booking email; %3$d appointments have no email and are counted as appointments only.', 'titan-zero-scheduling-enquiries-manager' ),
			(int) $segments['appointments'], (int) $segments['customers'], (int) $segments['without_email']
		) ) . '</p>';
		$names = array();
		if ( class_exists( 'TZSEM_Location_Store' ) ) {
			foreach ( TZSEM_Location_Store::locations( (string) $company )['locations'] as $location ) {
				$names[ $location['id'] ] = $location['name'];
			}
		}
		$tables = array(
			'service'  => array( __( 'By service', 'titan-zero-scheduling-enquiries-manager' ), __( 'Service', 'titan-zero-scheduling-enquiries-manager' ), $segments['by_service'] ),
			'location' => array( __( 'By location', 'titan-zero-scheduling-enquiries-manager' ), __( 'Location', 'titan-zero-scheduling-enquiries-manager' ), $segments['by_location'] ),
		);
		foreach ( $tables as $kind => $table ) {
			echo '<h3>' . esc_html( $table[0] ) . '</h3>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html( $table[1] ) . '</th><th>' . esc_html__( 'Customers', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Appointments', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			if ( empty( $table[2] ) ) {
				echo '<tr><td colspan="3">' . esc_html__( 'No active appointments in this range.', 'titan-zero-scheduling-enquiries-manager' ) . '</td></tr>';
			}
			foreach ( $table[2] as $row ) {
				echo '<tr><td>' . esc_html( self::segment_label( $row['key'], $kind, $names ) ) . '</td><td>' . esc_html( (string) $row['customers'] ) . '</td><td>' . esc_html( (string) $row['appointments'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/** A rate as a percentage with one decimal, or a dash when there is nothing to divide by. */
	private static function percent( $rate ) {
		return null === $rate ? '-' : number_format_i18n( $rate * 100, 1 ) . '%';
	}
}
