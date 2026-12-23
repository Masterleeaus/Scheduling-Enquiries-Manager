<?php
/**
 * First-run checklist for the free plugin (issue #15). Pure PHP for the rules; WordPress reads only in facts().
 *
 * Some steps are detected from stored data (services, a calendar, any booking, any customer record). Others
 * cannot be detected from this plugin (operating hours and reminder settings are not stored as one value), so
 * they are marked by the administrator and labelled as self-reported. Nothing is marked done automatically
 * for a self-reported step.
 *
 * Progress is recorded locally, and only when the administrator has turned on progress recording. Nothing is
 * sent anywhere. Turning it off stops new records; existing records can be cleared from the same screen.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class TZSEM_Setup_Checklist {

	const CONSENT_OPTION  = 'tzsem_setup_progress_consent';
	const PROGRESS_OPTION = 'tzsem_setup_progress';
	const MANUAL_OPTION   = 'tzsem_setup_manual';
	const DISCOVERY_OPTION = 'tzsem_setup_discovery';

	/** WordPress reads a saved boolean true as the string '1' in a later request.
	 * Do not accept arbitrary truthy values: only the explicit stored opt-in counts.
	 */
	public static function stored_opt_in( $value ) {
		return true === $value || '1' === $value;
	}

	/**
	 * Discovery links to optional services. Off by default, and shown only after the administrator opts in AND the
	 * plugin is in use (see discovery_visible()). Each link opens an admin screen; none asks for registration.
	 * The "pro" link points to a local screen of this plugin. Its copy makes no price or product claim (issue #366, T4,
	 * default decision recorded 2026-12-09: neutral wording until the owner confirms any claim).
	 *
	 * @return array key => label, hint, page (admin.php?page= slug).
	 */
	public static function discovery_links() {
		return array(
			'pro'       => array( 'label' => __( 'Local reports and staff access', 'titan-zero-scheduling-enquiries-manager' ), 'hint' => __( 'A screen in this plugin, on this site. No registration is needed.', 'titan-zero-scheduling-enquiries-manager' ), 'page' => 'tzsem-booking-report' ),
			'ai'        => array( 'label' => __( 'Titan Zero AI Assistant (optional, hosted, paid)', 'titan-zero-scheduling-enquiries-manager' ), 'hint' => __( 'Off until you connect it and record consent. Booking works without it.', 'titan-zero-scheduling-enquiries-manager' ), 'page' => 'tzsem-ai-services' ),
			'agent'     => array( 'label' => __( 'Titan Zero AI Agent Team (optional, hosted, paid)', 'titan-zero-scheduling-enquiries-manager' ), 'hint' => __( 'Acts only through the tools you grant. Review its receipts before you grant more.', 'titan-zero-scheduling-enquiries-manager' ), 'page' => 'tzsem-agent-receipts' ),
		);
	}

	/**
	 * Links show only when the administrator has opted in (default off, so a null or missing option is off) and the
	 * plugin is activated in use: at least one service or calendar exists. Nothing is shown before that.
	 *
	 * @param mixed $opt_in   Stored discovery option; only a literal true counts.
	 * @param array $detected step => bool from facts().
	 */
	public static function discovery_visible( $opt_in, $detected ) {
		$detected = is_array( $detected ) ? $detected : array();
		return true === $opt_in && ( ! empty( $detected['services'] ) || ! empty( $detected['calendar'] ) );
	}

	/**
	 * Step key => label, how it is known, what it means, and its launch stage. Order is the order on screen.
	 *
	 * Stage (issue #558) separates what is configured, what is published to customers and what has been tested,
	 * so a site with every setting saved is not shown as ready to take bookings before the form is on a page and
	 * one booking has gone through. Stages are display groups only; done is still decided by evaluate().
	 */
	public static function steps() {
		return array(
			'services'     => array( 'label' => __( 'Service catalogue', 'titan-zero-scheduling-enquiries-manager' ), 'source' => 'detected', 'stage' => 'configure', 'hint' => __( 'Add the services you offer. At least one service must exist.', 'titan-zero-scheduling-enquiries-manager' ) ),
			'calendar'     => array( 'label' => __( 'Staff and calendar', 'titan-zero-scheduling-enquiries-manager' ), 'source' => 'detected', 'stage' => 'configure', 'hint' => __( 'Create a calendar (booking form) for the people or places you book.', 'titan-zero-scheduling-enquiries-manager' ) ),
			'hours'        => array( 'label' => __( 'Operating hours', 'titan-zero-scheduling-enquiries-manager' ), 'source' => 'self', 'stage' => 'configure', 'hint' => __( 'Set your own hours. None are assumed.', 'titan-zero-scheduling-enquiries-manager' ) ),
			'form'         => array( 'label' => __( 'Publish the booking form', 'titan-zero-scheduling-enquiries-manager' ), 'source' => 'self', 'detect' => true, 'stage' => 'publish', 'hint' => __( 'Place the booking form on a page customers can reach. This is found automatically when the booking page from Forms & portal is published. If you placed the form on another page, mark it yourself.', 'titan-zero-scheduling-enquiries-manager' ) ),
			'test_booking' => array( 'label' => __( 'Make a test booking', 'titan-zero-scheduling-enquiries-manager' ), 'source' => 'detected', 'stage' => 'test', 'hint' => __( 'Book once from the public form to check the whole path. Any booking counts, so a real one works too.', 'titan-zero-scheduling-enquiries-manager' ) ),
			'customer'     => array( 'label' => __( 'View a customer record', 'titan-zero-scheduling-enquiries-manager' ), 'source' => 'detected', 'stage' => 'test', 'hint' => __( 'Open a customer record to see what is stored.', 'titan-zero-scheduling-enquiries-manager' ) ),
			'reminders'    => array( 'label' => __( 'Configure reminders', 'titan-zero-scheduling-enquiries-manager' ), 'source' => 'self', 'stage' => 'configure', 'hint' => __( 'Choose when customers get reminders, or leave them off.', 'titan-zero-scheduling-enquiries-manager' ) ),
		);
	}

	/** Launch stage key => heading, in the order a site goes through them (issue #558). */
	public static function stages() {
		return array(
			'configure' => __( 'Configured', 'titan-zero-scheduling-enquiries-manager' ),
			'publish'   => __( 'Published', 'titan-zero-scheduling-enquiries-manager' ),
			'test'      => __( 'Tested', 'titan-zero-scheduling-enquiries-manager' ),
		);
	}

	/**
	 * Groups evaluated steps by launch stage (issue #558). Pure PHP.
	 *
	 * @param array $steps Output of evaluate()['steps'].
	 * @return array stage => label, steps (key => step), done, total, complete. Every stage is present, in stages() order.
	 */
	public static function by_stage( $steps ) {
		$out = array();
		foreach ( self::stages() as $stage => $label ) {
			$out[ $stage ] = array( 'label' => $label, 'steps' => array(), 'done' => 0, 'total' => 0, 'complete' => false );
		}
		$catalogue = self::steps();
		foreach ( (array) $steps as $key => $step ) {
			if ( ! isset( $catalogue[ $key ] ) || ! is_array( $step ) ) { continue; }
			$stage = $catalogue[ $key ]['stage'];
			$out[ $stage ]['steps'][ $key ] = $step;
			$out[ $stage ]['total']++;
			if ( ! empty( $step['done'] ) ) { $out[ $stage ]['done']++; }
		}
		foreach ( $out as $stage => $group ) {
			$out[ $stage ]['complete'] = $group['total'] > 0 && $group['done'] === $group['total'];
		}
		return $out;
	}

	/**
	 * @param array $detected step => bool, from facts(). Steps not listed are not done.
	 * @param array $manual   step => bool, self-reported by the administrator.
	 * @return array steps (key => label, source, done), done_count, total, complete.
	 */
	public static function evaluate( $detected, $manual ) {
		$detected = is_array( $detected ) ? $detected : array();
		$manual   = is_array( $manual ) ? $manual : array();
		$out      = array();
		$done     = 0;
		foreach ( self::steps() as $key => $step ) {
			// A self-reported step with detect set (issue #558) is also done when the facts show it; a manual mark still counts.
			$is_done = 'detected' === $step['source'] ? ! empty( $detected[ $key ] ) : ( ! empty( $manual[ $key ] ) || ( ! empty( $step['detect'] ) && ! empty( $detected[ $key ] ) ) );
			$out[ $key ] = array_merge( $step, array( 'done' => $is_done ) );
			if ( $is_done ) { $done++; }
		}
		$total = count( $out );
		return array( 'steps' => $out, 'done_count' => $done, 'total' => $total, 'complete' => $done === $total );
	}

	/**
	 * Records the first time each step is seen done, but only with consent. Returns the new record. Without
	 * consent, the stored record is returned unchanged and nothing is added.
	 *
	 * @param bool  $consent  Administrator turned progress recording on.
	 * @param array $existing step => unix time of first completion.
	 * @param array $steps    Output of evaluate()['steps'].
	 * @param int   $now      Unix seconds.
	 */
	public static function record( $consent, $existing, $steps, $now ) {
		$existing = is_array( $existing ) ? $existing : array();
		if ( true !== $consent ) { return $existing; }
		foreach ( (array) $steps as $key => $step ) {
			if ( ! empty( $step['done'] ) && ! isset( $existing[ $key ] ) && isset( self::steps()[ $key ] ) ) {
				$existing[ $key ] = (int) $now;
			}
		}
		return $existing;
	}

	/**
	 * Measures from the stored progress record, for this site only. Nothing is measured without consent, so a
	 * site that has not turned progress records on gets measured => false and no figures.
	 *
	 * Only well-formed entries count: a step key in the catalogue with a positive whole-number unix time. Anything
	 * else in the stored option (text, zero, negative, unknown keys) is ignored, never read as a time.
	 *
	 * completion_percent:       recorded steps as a whole percentage of the catalogue.
	 * configured_at:            unix time the last of the six non-booking steps was first seen done, or null.
	 * first_booking_at:         unix time the test_booking step was first seen done, or null.
	 * seconds_to_first_booking: from the earliest recorded step to the first booking, never negative; null if unknown.
	 * converted:                the first booking was seen on or after configuration (configured_at), or false.
	 *                           Approved definition (owner, issue #533, 2026-12-13), with the consent wording and
	 *                           "kept until cleared" retention as they stand (issue #367, T5 to T7).
	 *
	 * @param array $record  step => unix time of first completion (see record()).
	 * @param bool  $consent Administrator turned progress recording on.
	 * @return array
	 */
	public static function measures( $record, $consent ) {
		$steps = self::steps();
		if ( true !== $consent ) {
			return array( 'measured' => false, 'steps_done' => null, 'total' => count( $steps ), 'completion_percent' => null, 'complete' => null, 'configured_at' => null, 'first_booking_at' => null, 'seconds_to_first_booking' => null, 'converted' => null );
		}
		$record = is_array( $record ) ? $record : array();
		$known  = array();
		foreach ( $record as $key => $time ) {
			if ( ! isset( $steps[ $key ] ) ) { continue; }
			if ( is_int( $time ) && $time > 0 ) {
				$known[ $key ] = $time;
			} elseif ( is_string( $time ) && ctype_digit( $time ) && (int) $time > 0 ) {
				$known[ $key ] = (int) $time;
			}
		}
		$total   = count( $steps );
		$done    = count( $known );
		$first   = $done > 0 ? min( $known ) : null;
		$booking = isset( $known['test_booking'] ) ? $known['test_booking'] : null;

		$configured_keys = array_diff( array_keys( $steps ), array( 'test_booking' ) );
		$configured_at   = null;
		if ( count( array_intersect_key( $known, array_flip( $configured_keys ) ) ) === count( $configured_keys ) ) {
			$configured_at = max( array_intersect_key( $known, array_flip( $configured_keys ) ) );
		}

		return array(
			'measured'                  => true,
			'steps_done'                => $done,
			'total'                     => $total,
			'completion_percent'        => (int) round( 100 * $done / $total ),
			'complete'                  => $done === $total,
			'configured_at'             => $configured_at,
			'first_booking_at'          => $booking,
			'seconds_to_first_booking'  => ( null !== $booking && null !== $first ) ? max( 0, $booking - $first ) : null,
			'converted'                 => null !== $configured_at && null !== $booking && $booking >= $configured_at,
		);
	}

	/**
	 * True when the booking page that Forms & portal created is published and still holds the booking page shortcode
	 * (issue #558). Reads one page by its stored id. A draft, private, trashed or edited-away page does not count.
	 */
	public static function booking_page_published() {
		if ( ! class_exists( 'TZSEM_Client_Portal' ) || ! function_exists( 'get_post' ) ) { return false; }
		$id   = (int) get_option( TZSEM_Client_Portal::OPT_BOOKING_PAGE, 0 );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'page' !== $post->post_type || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) { return false; }
		$tag = TZSEM_Client_Portal::SHORT_BOOKING;
		if ( ! function_exists( 'get_shortcode_regex' ) || ! function_exists( 'shortcode_exists' ) || ! shortcode_exists( $tag ) ) { return false; }
		if ( ! preg_match_all( '/' . get_shortcode_regex( array( $tag ) ) . '/', (string) $post->post_content, $matches, PREG_SET_ORDER ) ) { return false; }
		foreach ( $matches as $match ) {
			// WordPress renders the doubly bracketed form as text, not a booking form.
			if ( '[' !== $match[1] || ']' !== $match[6] ) { return true; }
		}
		return false;
	}

	/**
	 * Current company facts for detected steps. Reads only counts, never names, emails or other customer fields.
	 * Each read is guarded so that a missing table or company returns false for that step, not an error.
	 *
	 * @return array step => bool
	 */
	public static function facts() {
		global $wpdb;
		$company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
		$out     = array( 'services' => false, 'calendar' => false, 'test_booking' => false, 'customer' => false, 'form' => false );
		if ( $company < 1 ) { return $out; }
		$out['form'] = self::booking_page_published();
		if ( class_exists( 'TZSEM_Local_Services' ) ) {
			$out['services'] = ! empty( TZSEM_Local_Services::list( array( 'limit' => 1 ) ) );
		}
		if ( class_exists( 'TZSEM_Tables' ) ) {
			$forms = $wpdb->prefix . TZSEM_Tables::FORMS;
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d', $forms, $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counts only.
			$out['calendar'] = null !== $count && (int) $count > 0;
			$bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
			$count    = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d', $bookings, $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counts only.
			$out['test_booking'] = null !== $count && (int) $count > 0;
			$customers = $wpdb->prefix . 'tzsem_local_customers';
			$count     = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d', $customers, $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counts only.
			$out['customer'] = null !== $count && (int) $count > 0;
		}
		return $out;
	}
}
