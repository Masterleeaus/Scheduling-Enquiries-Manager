<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-ai-free-core.php';

/**
 * Monthly improvement report (issue #41).
 *
 * - Local deterministic report first. It needs no consent, connector or key.
 * - Aggregates only: counts grouped by status and source from tz_enquiries, and call outcomes from tz_calls.
 *   The SQL selects no name, email, phone or message column. Labels are scrubbed of contact details.
 * - Every row carries its denominator. Rows below MIN_CELL are omitted. The whole report is suppressed below MIN_BASE.
 * - The optional hosted summary is one batch per company per month. It gets the report rows only, and it is
 *   rejected if it states a figure the report does not contain.
 * - A hosted failure, missing consent or missing connector returns the local report alone.
 */
final class TZSEM_Ai_Monthly_Insights {
	const MIN_CELL       = 5;
	const MIN_BASE       = 10;
	const MAX_ATTEMPTS   = 2;
	const SUMMARY_MAX    = 600;
	const STATE_PREFIX   = 'tz_sem_ai_insights_';

	/** Source categories reported. Anything else is grouped as 'other'. */
	const SOURCES = array( 'web', 'phone', 'sms', 'email', 'walk_in' );

	public static function month_window( $month ) {
		if ( ! is_string( $month ) || ! preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m ) ) {
			return null;
		}
		$start = gmmktime( 0, 0, 0, (int) $m[2], 1, (int) $m[1] );
		$end   = gmmktime( 0, 0, 0, (int) $m[2] + 1, 1, (int) $m[1] );
		return array( 'start' => gmdate( 'Y-m-d H:i:s', $start ), 'end' => gmdate( 'Y-m-d H:i:s', $end ) );
	}

	/**
	 * Enquiry counts for one company and month from tz_enquiries. $db is a wpdb-compatible object.
	 * Returns array( 'base' => int, 'by_status' => array, 'by_source' => array ) or null.
	 */
	public static function aggregate( $db, $company_id, $month ) {
		$win = self::month_window( $month );
		$cid = (int) $company_id;
		if ( null === $win || $cid < 1 ) { return null; }
		$table = $db->prefix . 'tz_enquiries';
		$rows = $db->get_results( $db->prepare(
			'SELECT status, source, COUNT(*) AS n FROM %i WHERE company_id = %d AND created >= %s AND created < %s GROUP BY status, source',
			$table, $cid, $win['start'], $win['end']
		), ARRAY_A );
		$base = 0; $by_status = array(); $by_source = array();
		foreach ( (array) $rows as $r ) {
			$n = (int) $r['n'];
			$base += $n;
			$by_status[ (string) $r['status'] ] = ( $by_status[ (string) $r['status'] ] ?? 0 ) + $n;
			$src = in_array( (string) $r['source'], self::SOURCES, true ) ? (string) $r['source'] : 'other';
			$by_source[ $src ] = ( $by_source[ $src ] ?? 0 ) + $n;
		}
		ksort( $by_status );
		ksort( $by_source );
		return array( 'base' => $base, 'by_status' => $by_status, 'by_source' => $by_source );
	}

	/** Call states the report groups by. Anything else is grouped as 'other'. */
	const CALL_STATES = array( 'ringing', 'answered', 'missed', 'abandoned', 'completed', 'failed' );

	/**
	 * Call outcome counts for one company and month from tz_calls. The table holds hashes and states only,
	 * so the SQL selects no caller identifier. Returns array( 'base' => int, 'by_state' => array ) or null.
	 */
	public static function aggregate_calls( $db, $company_id, $month ) {
		$win = self::month_window( $month );
		$cid = (int) $company_id;
		if ( null === $win || $cid < 1 ) { return null; }
		$table = $db->prefix . 'tz_calls';
		$rows = $db->get_results( $db->prepare(
			'SELECT state, COUNT(*) AS n FROM %i WHERE company_id = %d AND created_at >= %s AND created_at < %s GROUP BY state',
			$table, $cid, $win['start'], $win['end']
		), ARRAY_A );
		$base = 0; $by_state = array();
		foreach ( (array) $rows as $r ) {
			$n = (int) $r['n'];
			$base += $n;
			$st = in_array( (string) $r['state'], self::CALL_STATES, true ) ? (string) $r['state'] : 'other';
			$by_state[ $st ] = ( $by_state[ $st ] ?? 0 ) + $n;
		}
		ksort( $by_state );
		return array( 'base' => $base, 'by_state' => $by_state );
	}

	/**
	 * Extra report section for call outcomes (missed calls are the callback pattern). Empty when there are no calls.
	 * Rows are built from the call counts, so each carries the call total as its denominator.
	 */
	public static function call_outcome_section( $calls ) {
		if ( null === $calls || (int) $calls['base'] < 1 ) { return array(); }
		$rows = array();
		foreach ( $calls['by_state'] as $state => $n ) {
			$rows[] = array( 'label' => $state, 'count' => (int) $n, 'base' => (int) $calls['base'] );
		}
		return array( 'section' => 'Call outcomes', 'rows' => $rows );
	}

	/**
	 * Local report. $agg from aggregate(). $extra is an array of sections, each
	 * array( 'section' => label, 'rows' => array( array( 'label', 'count', 'base' ) ) ), for example
	 * unanswered FAQ topics (base = questions handled), callback patterns and response handling (base = requests).
	 */
	public static function local_report( $month, array $agg, array $extra ) {
		$win  = self::month_window( $month );
		$base = (int) $agg['base'];
		$report = array(
			'month'      => $month,
			'window'     => $win,
			'base'       => $base,
			'suppressed' => $base < self::MIN_BASE,
			'sections'   => array(),
			'omitted'    => 0,
			'text'       => array(),
		);
		if ( $report['suppressed'] ) {
			$report['text'][] = sprintf( 'Too few enquiries in %s to report (%d). The report needs at least %d.', $month, $base, self::MIN_BASE );
			return $report;
		}
		$sections = array(
			array( 'section' => 'Enquiries by status', 'rows' => self::rows( $agg['by_status'], $base ) ),
			array( 'section' => 'Enquiries by source', 'rows' => self::rows( $agg['by_source'], $base ) ),
		);
		foreach ( $extra as $sec ) {
			if ( ! is_array( $sec ) || empty( $sec['rows'] ) ) { continue; }
			$rows = array();
			foreach ( $sec['rows'] as $r ) {
				$cnt = (int) ( $r['count'] ?? 0 );
				$den = (int) ( $r['base'] ?? 0 );
				if ( $cnt < self::MIN_CELL || $den < self::MIN_BASE ) { $report['omitted']++; continue; }
				$rows[] = array( 'label' => TZSEM_Ai_Free_Core::scrub( TZSEM_Ai_Free_Core::plain_text( $r['label'] ?? '', 120 ) ), 'count' => $cnt, 'base' => $den, 'share' => round( $cnt / $den, 4 ) );
			}
			$sections[] = array( 'section' => TZSEM_Ai_Free_Core::scrub( TZSEM_Ai_Free_Core::plain_text( $sec['section'], 80 ) ), 'rows' => $rows );
		}
		foreach ( $sections as $sec ) {
			$lines = array();
			foreach ( $sec['rows'] as $r ) {
				$share = $r['share'] ?? round( $r['count'] / $base, 4 );
				$lines[] = sprintf( '%s: %d of %d (%s%%)', $r['label'], $r['count'], $r['base'] ?? $base, number_format( $share * 100, 1, '.', '' ) );
			}
			$report['sections'][] = array( 'section' => $sec['section'], 'rows' => $sec['rows'] );
			if ( ! empty( $lines ) ) { $report['text'][] = $sec['section'] . ': ' . implode( '; ', $lines ) . '.'; }
		}
		return $report;
	}

	/**
	 * Full report: local always, hosted summary when allowed. $now is the time of the request, used for the hosted state.
	 * Returns array( 'local' => report, 'summary' => string|null, 'summary_status' => string ).
	 */
	public static function report( $company_id, $month, $db, array $extra, $now ) {
		$cid = (int) $company_id;
		$agg = self::aggregate( $db, $cid, $month );
		if ( null === $agg ) {
			return array( 'ok' => false, 'error' => 'invalid_month_or_company' );
		}
		$local = self::local_report( $month, $agg, $extra );
		if ( $local['suppressed'] ) {
			return array( 'ok' => true, 'local' => $local, 'summary' => null, 'summary_status' => 'suppressed' );
		}
		$hosted = self::hosted_summary( $cid, $month, $local, $now );
		return array( 'ok' => true, 'local' => $local, 'summary' => $hosted['summary'], 'summary_status' => $hosted['status'] );
	}

	/** One hosted summary per company per month. Returns array( 'summary' => string|null, 'status' => string ). */
	public static function hosted_summary( $company_id, $month, array $local, $now ) {
		$cid = (int) $company_id;
		$key = self::STATE_PREFIX . $cid . '_' . $month;
		$state = get_option( $key, array() );
		$state = is_array( $state ) ? $state : array();
		if ( ! empty( $state['summary'] ) && 'ok' === ( $state['status'] ?? '' ) ) {
			return array( 'summary' => $state['summary'], 'status' => 'cached' );
		}
		if ( ! TZSEM_Ai_Free_Core::consent_granted() ) {
			return array( 'summary' => null, 'status' => 'consent_required' );
		}
		if ( (int) ( $state['attempts'] ?? 0 ) >= self::MAX_ATTEMPTS ) {
			return array( 'summary' => null, 'status' => 'retry_exhausted' );
		}
		$state['attempts'] = (int) ( $state['attempts'] ?? 0 ) + 1;
		$rows = array();
		foreach ( $local['sections'] as $sec ) {
			foreach ( $sec['rows'] as $r ) {
				$rows[] = array( 'section' => $sec['section'], 'label' => $r['label'] ?? '', 'count' => $r['count'], 'base' => $r['base'] ?? $local['base'] );
			}
		}
		$call = TZSEM_Ai_Free_Core::hosted_call( 'insights.summary', array(
			'month' => $month,
			'base'  => $local['base'],
			'rows'  => $rows,
		), $cid );
		if ( empty( $call['ok'] ) ) {
			$state['status'] = $state['attempts'] >= self::MAX_ATTEMPTS ? 'failed' : 'retry';
			$state['last_error'] = $call['error'];
			update_option( $key, $state, false );
			return array( 'summary' => null, 'status' => $call['error'] );
		}
		$text = TZSEM_Ai_Free_Core::plain_text( $call['data']['summary'] ?? '', self::SUMMARY_MAX );
		$allowed = implode( ' ', $local['text'] );
		if ( '' === $text || ! empty( TZSEM_Ai_Free_Core::ungrounded_figures( $text, array( $allowed ) ) ) ) {
			$state['status'] = 'rejected';
			update_option( $key, $state, false );
			return array( 'summary' => null, 'status' => 'ungrounded_summary' );
		}
		$state['status']  = 'ok';
		$state['summary'] = $text;
		$state['usage']   = $call['usage'];
		unset( $state['last_error'] );
		update_option( $key, $state, false );
		return array( 'summary' => $text, 'status' => 'ok' );
	}

	/**
	 * Month shown on the page: the requested YYYY-MM when it is valid, otherwise the last complete month in site time.
	 */
	public static function page_month( $requested ) {
		if ( is_string( $requested ) && null !== self::month_window( $requested ) ) {
			return $requested;
		}
		return wp_date( 'Y-m', strtotime( 'first day of last month', current_time( 'timestamp' ) ) );
	}

	/** The only payload the native hosted report accepts: fixed categories and suppressed counts.
	 * Arbitrary status names, extra report labels, customer fields and local IDs never leave WordPress.
	 */
	public static function native_payload( $month, array $report ) {
		$base = $report['base'] ?? null;
		if ( null === self::month_window( $month ) || ! empty( $report['suppressed'] ) || ! is_int( $base ) || $base < self::MIN_BASE || $base > 1000000000 ) { return null; }
		$allowed = array( 'Enquiries by source' => array_merge( self::SOURCES, array( 'other' ) ), 'Call outcomes' => array_merge( self::CALL_STATES, array( 'other' ) ) );
		$rows = array();
		foreach ( $report['sections'] ?? array() as $section ) {
			$name = $section['section'] ?? '';
			if ( ! is_string( $name ) || ! isset( $allowed[ $name ] ) ) { continue; }
			foreach ( $section['rows'] ?? array() as $row ) {
				$label = $row['label'] ?? '';
				$count = $row['count'] ?? null;
				$den = $row['base'] ?? null;
				if ( ! in_array( $label, $allowed[ $name ], true ) || ! is_int( $count ) || ! is_int( $den ) || $count < self::MIN_CELL || $den < self::MIN_BASE || $count > $den || $den > 1000000000 ) { continue; }
				$rows[] = array( 'section' => $name, 'label' => $label, 'count' => $count, 'base' => $den );
			}
		}
		return empty( $rows ) || count( $rows ) > 13 ? null : array( 'month' => $month, 'base' => $base, 'rows' => $rows );
	}

	/** Current local owner plus live pairing and reports consent. Never accepts an ID from the browser. */
	private static function native_context( $company ) {
		if ( ! class_exists( 'TZSEM_Local_Business' ) || ! class_exists( 'TZSEM_AI_Connector' ) || ! class_exists( 'TZSEM_Central_Tenant' ) || ! class_exists( 'TZSEM_AI_Pairing' ) ||
			$company < 1 || (int) TZSEM_Local_Business::id() !== $company || ! current_user_can( 'manage_options' ) ) { return null; }
		$status = TZSEM_AI_Connector::status();
		if ( empty( $status['enabled'] ) || empty( $status['consent'] ) || ! in_array( 'reports.read', $status['scopes'] ?? array(), true ) ) { return null; }
		$site = TZSEM_AI_Pairing::current_site_id();
		$pair = TZSEM_Central_Tenant::resolve( $site, TZSEM_Central_Tenant::OPERATION_HOSTED );
		return empty( $pair['ok'] ) ? null : array( $site, $pair['company_uuid'] );
	}

	/** Request only from a deliberate administrator action, never on report GET. */
	public static function native_summary( $company, $month, array $report ) {
		$context = self::native_context( $company );
		$payload = self::native_payload( $month, $report );
		if ( null === $context || null === $payload ) { return null; }
		try { $reply = TZSEM_AI_Connector::request( 'insight.monthly', $payload ); }
		catch ( Throwable $e ) { return null; }
		// Compare again after network I/O so a changed pairing or withdrawn consent cannot publish the response.
		if ( $context !== self::native_context( $company ) || empty( $reply['ok'] ) || ! is_string( $reply['data']['summary'] ?? null ) ) { return null; }
		$text = TZSEM_Ai_Free_Core::plain_text( $reply['data']['summary'], self::SUMMARY_MAX );
		return '' === $text || ! empty( TZSEM_Ai_Free_Core::ungrounded_figures( $text, $report['text'] ?? array() ) ) ? null : $text;
	}

	private static function native_receipt_key( $company, $month, array $report ) {
		$context = self::native_context( $company );
		$payload = self::native_payload( $month, $report );
		if ( null === $context || null === $payload ) { return ''; }
		return 'tzsem_insight_' . hash( 'sha256', wp_json_encode( array( $context, $company, get_current_user_id(), $payload ) ) );
	}

	public static function handle_native_summary() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'tz_sem_access' ) ) {
			wp_die( esc_html__( 'You are not allowed to request a hosted report.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tzsem_native_insight' );
		$month = isset( $_POST['month'] ) && is_string( $_POST['month'] ) ? sanitize_text_field( wp_unslash( $_POST['month'] ) ) : '';
		$company = (int) TZSEM_Scoped_Store::company_id();
		global $wpdb;
		$agg = self::aggregate( $wpdb, $company, $month );
		if ( null !== $agg ) {
			$report = self::local_report( $month, $agg, array_filter( array( self::call_outcome_section( self::aggregate_calls( $wpdb, $company, $month ) ) ) ) );
			$key = self::native_receipt_key( $company, $month, $report );
			if ( '' !== $key && false === get_transient( $key ) ) {
				$text = self::native_summary( $company, $month, $report );
				if ( $key === self::native_receipt_key( $company, $month, $report ) ) {
					set_transient( $key, array( 'summary' => $text ), 300 );
				}
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'tzsem-monthly-insights', 'month' => $month ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Registers the local report page and a separate explicit hosted POST action. GET never calls the hosted service. */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 13 );
		add_action( 'admin_post_tzsem_native_insight', array( __CLASS__, 'handle_native_summary' ) );
	}

	public static function add_page() {
		add_submenu_page(
			'tzsem',
			__( 'Monthly insights', 'titan-zero-scheduling-enquiries-manager' ),
			__( 'Monthly insights', 'titan-zero-scheduling-enquiries-manager' ),
			'tz_sem_access',
			'tzsem-monthly-insights',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Local monthly report for the current company. Counts only, with denominators; small cells are hidden.
	 * Reads ?month=YYYY-MM when valid. Makes no hosted call, so a page view never uses the generation budget.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'tz_sem_access' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
		global $wpdb;
		$requested = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only month filter.
		$month     = self::page_month( $requested );
		$company   = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
		$agg       = self::aggregate( $wpdb, $company, $month );
		$calls     = null === $agg ? null : self::aggregate_calls( $wpdb, $company, $month );
		$extra     = array_filter( array( self::call_outcome_section( $calls ) ) );

		echo '<div class="wrap tzsem-monthly-insights">';
		echo '<h1>' . esc_html__( 'Monthly insights', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Counts from your own enquiries, worked out on this site. This page sends nothing to a hosted service.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		if ( null === $agg ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The report could not be built for this month.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div></div>';
			return;
		}
		$report = self::local_report( $month, $agg, $extra );
		$key = self::native_receipt_key( $company, $month, $report );
		if ( '' !== $key ) {
			$receipt = get_transient( $key );
			if ( is_array( $receipt ) ) {
				echo '<p>' . esc_html( $receipt['summary'] ?? __( 'Hosted summary unavailable. Your local report is unchanged.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
			} else {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="tzsem_native_insight"><input type="hidden" name="month" value="' . esc_attr( $month ) . '">';
				wp_nonce_field( 'tzsem_native_insight' );
				echo '<p>' . esc_html__( 'Optional: send only grouped enquiry-source and call-outcome counts to Supercharged. No customer records are sent.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
				submit_button( __( 'Request Supercharged summary', 'titan-zero-scheduling-enquiries-manager' ), 'secondary' );
				echo '</form>';
			}
		}
		foreach ( $report['text'] as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		foreach ( $report['sections'] as $sec ) {
			if ( empty( $sec['rows'] ) ) { continue; }
			echo '<h2>' . esc_html( $sec['section'] ) . '</h2>';
			echo '<table class="widefat striped" style="max-width:52em"><thead><tr><th scope="col">' . esc_html__( 'Group', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Count', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Of', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Share', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			foreach ( $sec['rows'] as $row ) {
				echo '<tr><td>' . esc_html( (string) $row['label'] ) . '</td><td>' . esc_html( (string) $row['count'] ) . '</td><td>' . esc_html( (string) $row['base'] ) . '</td><td>' . esc_html( number_format( (float) $row['share'] * 100, 1, '.', '' ) ) . '%</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	/** Rows with count, base and share for a count map. Small cells are dropped. */
	private static function rows( array $counts, $base ) {
		$out = array();
		foreach ( $counts as $label => $n ) {
			if ( (int) $n < self::MIN_CELL ) { continue; }
			$out[] = array( 'label' => (string) $label, 'count' => (int) $n, 'base' => $base, 'share' => round( $n / $base, 4 ) );
		}
		return $out;
	}
}
