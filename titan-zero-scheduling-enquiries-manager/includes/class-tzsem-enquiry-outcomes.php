<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom tables. Live report data must not be served from cache; values are bound with prepare() and %i placeholders.
/**
 * Enquiry outcomes for the booking report (issue #365 T2 and T3, owner decision D2 in issue #533, 2026-12-13).
 *
 * Two facts are stored on each tz_enquiries row, scoped by company_id like the row itself:
 * - booking_id and booking_linked_utc: an explicit link to the booking that was made from the enquiry. Conversion
 *   counts only these links, and only while the linked booking still exists for the same company. Nothing is guessed
 *   from names, email addresses or dates.
 * - first_response_utc: the time of the first logged reply. A reply is logged when an owner-approved reply is queued
 *   from the Draft reply screen, or when staff press Log reply on the Enquiries screen. Only the first one is kept.
 *
 * The columns are added by TZSEM_Business_Schema::run() on activation, and by maybe_upgrade() on an existing site.
 * They live in tz_enquiries, which an opt-in uninstall drops; the schema marker option starts with tzsem_.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-tables.php';
require_once __DIR__ . '/class-tzsem-request-value.php';

final class TZSEM_Enquiry_Outcomes {

	const SCHEMA_OPTION  = 'tzsem_enquiry_outcomes_schema';
	const SCHEMA_VERSION = '1';

	const LINK_ACTION  = 'tzsem_enquiry_link_booking';
	const REPLY_ACTION = 'tzsem_enquiry_log_reply';
	const NONCE_FIELD  = 'tzsem_enquiry_outcome_nonce';

	/** The capability that may change an enquiry, the same as the enquiry status change. */
	const CAP = 'tz_sem_access';

	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ), 3 );
		add_action( 'admin_post_' . self::LINK_ACTION, array( __CLASS__, 'handle_link' ) );
		add_action( 'admin_post_' . self::REPLY_ACTION, array( __CLASS__, 'handle_log_reply' ) );
	}

	/** Adds the outcome columns on an existing site once, for an administrator, without reactivation. */
	public static function maybe_upgrade() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		if ( self::SCHEMA_VERSION === (string) get_option( self::SCHEMA_OPTION, '' ) ) { return; }
		if ( self::ensure_columns() ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
		}
	}

	/**
	 * Adds booking_id, booking_linked_utc and first_response_utc to tz_enquiries when they are missing.
	 *
	 * @return bool True when the table exists and all three columns are present afterwards.
	 */
	public static function ensure_columns() {
		global $wpdb;
		$table = TZSEM_Tables::checked_name( TZSEM_Tables::ENQUIRIES );
		if ( is_wp_error( $table ) ) { return false; }
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { return false; }
		if ( ! self::has_column( $table, 'booking_id' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed plugin table from TZSEM_Tables; adds the enquiry-to-booking link (owner decision D2).
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN booking_id bigint(20) unsigned NOT NULL DEFAULT 0', $table ) );
		}
		if ( ! self::has_column( $table, 'booking_linked_utc' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed plugin table from TZSEM_Tables; records when the link was set.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN booking_linked_utc datetime NULL DEFAULT NULL', $table ) );
		}
		if ( ! self::has_column( $table, 'first_response_utc' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed plugin table from TZSEM_Tables; records the first logged reply (owner decision D2).
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN first_response_utc datetime NULL DEFAULT NULL', $table ) );
		}
		return self::has_column( $table, 'booking_id' ) && self::has_column( $table, 'booking_linked_utc' ) && self::has_column( $table, 'first_response_utc' );
	}

	/** True when the outcome columns are present, so reads and writes may use them. */
	public static function available() {
		global $wpdb;
		$table = TZSEM_Tables::checked_name( TZSEM_Tables::ENQUIRIES );
		if ( is_wp_error( $table ) ) { return false; }
		return self::has_column( $table, 'booking_id' ) && self::has_column( $table, 'first_response_utc' );
	}

	private static function has_column( $table, $column ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) );
		return ! empty( $rows );
	}

	/**
	 * Records the first logged reply to one enquiry of one company. A later reply never moves the time.
	 *
	 * @param int    $company_id Company from the request context, never from a form.
	 * @param int    $enquiry_id Enquiry id.
	 * @param string $when_utc   Y-m-d H:i:s in UTC. Defaults to now.
	 * @return bool True when this call stored the time, false when one was already stored or the write was refused.
	 */
	public static function record_first_response( $company_id, $enquiry_id, $when_utc = null ) {
		global $wpdb;
		$company_id = (int) TZSEM_Request_Value::id( $company_id );
		$enquiry_id = (int) TZSEM_Request_Value::id( $enquiry_id );
		$when_utc   = null === $when_utc ? gmdate( 'Y-m-d H:i:s' ) : (string) $when_utc;
		if ( $company_id < 1 || $enquiry_id < 1 || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $when_utc ) ) { return false; }
		if ( ! self::available() ) { return false; }
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET first_response_utc = %s WHERE id = %d AND company_id = %d AND (first_response_utc IS NULL OR CAST(first_response_utc AS CHAR) = '0000-00-00 00:00:00')",
			$wpdb->prefix . TZSEM_Tables::ENQUIRIES, $when_utc, $enquiry_id, $company_id
		) );
		return 1 === $updated;
	}

	/**
	 * Links one enquiry to the booking made from it, or clears the link with booking id 0. Both the enquiry and the
	 * booking must belong to the company, so a link never crosses companies.
	 *
	 * @return true|WP_Error WP_Error data['status'] is 400, 403, 404 or 500.
	 */
	public static function link_booking( $company_id, $enquiry_id, $booking_id ) {
		global $wpdb;
		$company_id = (int) TZSEM_Request_Value::id( $company_id );
		$enquiry_id = (int) TZSEM_Request_Value::id( $enquiry_id );
		$booking_id = is_numeric( $booking_id ) && (int) $booking_id >= 0 && (string) (int) $booking_id === (string) $booking_id ? (int) $booking_id : -1;
		if ( $company_id < 1 ) {
			return new WP_Error( 'tzsem_no_company', __( 'No company is selected.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 403 ) );
		}
		if ( $enquiry_id < 1 || $booking_id < 0 ) {
			return new WP_Error( 'tzsem_bad_input', __( 'Enter the booking ID as a whole number.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 400 ) );
		}
		if ( ! self::available() ) {
			return new WP_Error( 'tzsem_unavailable', __( 'The enquiry table is not ready yet. Reload the page and try again.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 500 ) );
		}
		$enquiries = $wpdb->prefix . TZSEM_Tables::ENQUIRIES;
		$found     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d AND company_id = %d', $enquiries, $enquiry_id, $company_id ) );
		if ( 1 !== $found ) {
			return new WP_Error( 'tzsem_not_found', __( 'Enquiry not found.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 404 ) );
		}
		if ( $booking_id > 0 ) {
			$owned = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d AND company_id = %d', $wpdb->prefix . TZSEM_Tables::BOOKINGS, $booking_id, $company_id ) );
			if ( 1 !== $owned ) {
				return new WP_Error( 'tzsem_booking_not_found', __( 'No booking with that ID belongs to this business.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 404 ) );
			}
		}
		$linked_at = $booking_id > 0 ? gmdate( 'Y-m-d H:i:s' ) : null;
		$updated   = $wpdb->update(
			$enquiries,
			array( 'booking_id' => $booking_id, 'booking_linked_utc' => $linked_at ),
			array( 'id' => $enquiry_id, 'company_id' => $company_id ),
			array( '%d', '%s' ),
			array( '%d', '%d' )
		);
		if ( false === $updated ) {
			return new WP_Error( 'tzsem_db', __( 'The booking link could not be saved.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 500 ) );
		}
		self::audit( $company_id, $enquiry_id, 'enquiry.booking_link', $booking_id > 0
			/* translators: %d: booking ID. */
			? sprintf( __( 'Enquiry linked to booking %d.', 'titan-zero-scheduling-enquiries-manager' ), $booking_id )
			: __( 'Booking link removed from the enquiry.', 'titan-zero-scheduling-enquiries-manager' ) );
		return true;
	}

	/** Admin-post: link or clear a booking on one enquiry. POST, capability, nonce and company are checked. */
	public static function handle_link() {
		self::require_post();
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'You do not have permission to do this.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( self::LINK_ACTION, self::NONCE_FIELD );
		$enquiry = TZSEM_Request_Value::id( sanitize_text_field( wp_unslash( $_POST['enquiry'] ?? '' ) ) );
		$booking = trim( sanitize_text_field( wp_unslash( $_POST['booking_id'] ?? '' ) ) );
		$result  = self::link_booking( (int) TZSEM_Scoped_Store::company_id(), $enquiry, '' === $booking ? '0' : $booking );
		self::back( is_wp_error( $result ) ? array( 'outcome_error' => $result->get_error_code() ) : array( 'outcome_saved' => 'link' ) );
	}

	/** Admin-post: log the first reply to one enquiry now. POST, capability, nonce and company are checked. */
	public static function handle_log_reply() {
		self::require_post();
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'You do not have permission to do this.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( self::REPLY_ACTION, self::NONCE_FIELD );
		$enquiry = (int) TZSEM_Request_Value::id( sanitize_text_field( wp_unslash( $_POST['enquiry'] ?? '' ) ) );
		$company = (int) TZSEM_Scoped_Store::company_id();
		$stored  = self::record_first_response( $company, $enquiry );
		if ( $stored ) {
			self::audit( $company, $enquiry, 'enquiry.reply_logged', __( 'First reply to the enquiry logged.', 'titan-zero-scheduling-enquiries-manager' ) );
		}
		self::back( $stored ? array( 'outcome_saved' => 'reply' ) : array( 'outcome_error' => 'tzsem_reply_not_logged' ) );
	}

	/**
	 * The link and reply controls for one enquiry row (a tz_enquiries row read with SELECT *, so the outcome columns
	 * are present once the schema step has run). Every value is escaped here.
	 */
	public static function row_html( $row ) {
		$enquiry_id = is_object( $row ) ? absint( $row->id ?? 0 ) : 0;
		$booking    = is_object( $row ) ? (int) ( $row->booking_id ?? 0 ) : 0;
		$replied    = is_object( $row ) ? (string) ( $row->first_response_utc ?? '' ) : '';
		// Before the schema step has added the columns there is nothing to show or change.
		if ( $enquiry_id < 1 || ! property_exists( $row, 'booking_id' ) || ! property_exists( $row, 'first_response_utc' ) ) { return ''; }
		$html       = '<div class="tzsem-enquiry-outcome">';
		if ( '' !== $replied && '0000-00-00 00:00:00' !== $replied ) {
			/* translators: %s: date and time of the first reply, in UTC. */
			$html .= '<p>' . esc_html( sprintf( __( 'First reply: %s UTC', 'titan-zero-scheduling-enquiries-manager' ), $replied ) ) . '</p>';
		} else {
			$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::REPLY_ACTION ) . '" /><input type="hidden" name="enquiry" value="' . esc_attr( (string) $enquiry_id ) . '" />'
				. wp_nonce_field( self::REPLY_ACTION, self::NONCE_FIELD, true, false )
				. '<button class="button" type="submit">' . esc_html__( 'Log reply', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
		}
		$field = 'tzsem_booking_link_' . $enquiry_id;
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::LINK_ACTION ) . '" /><input type="hidden" name="enquiry" value="' . esc_attr( (string) $enquiry_id ) . '" />'
			. wp_nonce_field( self::LINK_ACTION, self::NONCE_FIELD, true, false )
			. '<label for="' . esc_attr( $field ) . '">' . esc_html__( 'Booking ID made from this enquiry', 'titan-zero-scheduling-enquiries-manager' ) . '</label> '
			. '<input id="' . esc_attr( $field ) . '" type="number" min="0" step="1" class="small-text" name="booking_id" value="' . esc_attr( $booking > 0 ? (string) $booking : '' ) . '" /> '
			. '<button class="button" type="submit">' . esc_html__( 'Save link', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
		return $html . '</div>';
	}

	/** Notice for the Enquiries screen after a link or reply action, or an empty string. Escaped here. */
	public static function notice_html() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only notice after a redirect; no state change.
		$saved = isset( $_GET['outcome_saved'] ) ? sanitize_key( wp_unslash( $_GET['outcome_saved'] ) ) : '';
		$error = isset( $_GET['outcome_error'] ) ? sanitize_key( wp_unslash( $_GET['outcome_error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'link' === $saved ) { return '<div class="notice notice-success inline"><p>' . esc_html__( 'Booking link saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
		if ( 'reply' === $saved ) { return '<div class="notice notice-success inline"><p>' . esc_html__( 'First reply logged.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
		if ( '' === $error ) { return ''; }
		$messages = array(
			'tzsem_booking_not_found' => __( 'No booking with that ID belongs to this business, so no link was saved.', 'titan-zero-scheduling-enquiries-manager' ),
			'tzsem_bad_input'         => __( 'Enter the booking ID as a whole number.', 'titan-zero-scheduling-enquiries-manager' ),
			'tzsem_reply_not_logged'  => __( 'No reply was logged. A first reply may already be recorded for this enquiry.', 'titan-zero-scheduling-enquiries-manager' ),
		);
		$message = $messages[ $error ] ?? __( 'The change could not be saved. Reload the page and try again.', 'titan-zero-scheduling-enquiries-manager' );
		return '<div class="notice notice-error inline"><p>' . esc_html( $message ) . '</p></div>';
	}

	private static function require_post() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
		}
	}

	private static function back( $args ) {
		$page = class_exists( 'TZSEM_Admin_Menu' ) ? TZSEM_Admin_Menu::ENQUIRIES : 'tz_sem_enquiries';
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	/** Best effort: the change is already saved, so an audit failure does not undo it. */
	private static function audit( $company_id, $enquiry_id, $action, $summary ) {
		if ( ! class_exists( 'TZSEM_Local_Audit' ) || ! method_exists( 'TZSEM_Local_Audit', 'insert' ) ) { return; }
		$actor = (int) get_current_user_id();
		try {
			TZSEM_Local_Audit::insert( $company_id, $actor, $actor ? 'user' : 'system', array(
				'plugin' => 'titan-zero-scheduling-enquiries-manager', 'action' => $action, 'entity' => 'enquiry', 'entity_id' => $enquiry_id,
				'summary' => $summary,
			) );
		} catch ( Throwable $error ) {
			return;
		}
	}
}
