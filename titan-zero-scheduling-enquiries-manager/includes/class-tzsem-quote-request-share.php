<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Plugin-owned tables. Every read is company-scoped, prepared and live: a cached answer could hand Titan Zero a deleted request.
/**
 * Quote requests for Titan Zero (issue #589, plugin side).
 *
 * On a paid site, Titan Zero builds the quote, the invoice and the payment page. The free quote request stays on the
 * site: the website enquiry form, and booking forms where the customer can add photos. This class lets Titan Zero read
 * those requests through the site's existing signed connection (TZSEM_Service_Contract_REST), so it can start a quote
 * from them. Nothing is pushed: the site never makes an outside request here.
 *
 * The four legacy conditions below do not authorize a read while quarantined:
 *  1. The site is on a paid plan (Assistant or Agent Team), from the verified plan reply (TZSEM_AI_Services::resolve()).
 *  2. An administrator ticked "Share quote requests with Titan Zero" for this business (manage_options and a nonce).
 *     The tick also grants the contract scope read_quote_requests; removing the tick takes the scope away.
 *  3. The site holds a signed-connection key (TZSEM_Service_Contract_REST::key()).
 *  4. The scope read_quote_requests is granted.
 * QUARANTINED: every call is refused with 403 quote_requests_not_shared, even with all four legacy conditions.
 *
 * Reserved operations (contract 1.1.0, all currently refused):
 *  - quote_request.list        payload { since?: "Y-m-d H:i:s" UTC, at most 90 days back (default 30), limit?: 1-200 (50) }
 *                              Website enquiries (spam held or confirmed is left out) and booking form submissions that
 *                              carry customer photos, newest first: kind, id, received_utc, and intent or photo count.
 *  - quote_request.get         payload { kind: "enquiry"|"booking", id: int }
 *                              The customer's contact details, what they wrote, and the photo list (id, name, type, size).
 *  - quote_request.photo.get   payload { booking_id: int, photo_id: 32 hex }
 *                              One photo: name, type, size, SHA-256 and the file as base64.
 *
 * @package TZSEMScheduling
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tzsem-tables.php';
require_once __DIR__ . '/class-tzsem-stored-data.php';

final class TZSEM_Quote_Request_Share {

	const OPTION       = 'tzsem_quote_request_share';
	const ACTION       = 'tzsem_quote_request_share';
	const NONCE        = 'tzsem_quote_request_share';
	const SCOPE        = 'read_quote_requests';
	const DEFAULT_DAYS = 30;
	const MAX_DAYS     = 90;
	const SCAN_CAP     = 500;
	const MAX_TEXT     = 5000;
	const MAX_ANSWER   = 2000;

	public static function register() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_save' ) );
		}
	}

	/* ------------------------------------------------------------------
	 * The four conditions
	 * ---------------------------------------------------------------- */

	private static function company() {
		return class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
	}

	/** The administrator's tick, for this business only. */
	public static function ticked() {
		$company = self::company();
		$saved   = get_option( self::OPTION, array() );
		return $company > 0 && is_array( $saved ) && true === ( $saved['on'] ?? null ) && (int) ( $saved['company'] ?? 0 ) === $company;
	}

	/** True only on a verified Assistant or Agent Team plan for this business. */
	public static function paid() {
		if ( ! class_exists( 'TZSEM_AI_Services' ) ) {
			return false;
		}
		$company = self::company();
		if ( $company < 1 ) {
			return false;
		}
		$resolved = TZSEM_AI_Services::resolve( get_option( TZSEM_AI_Services::OPTION, null ), $company );
		return in_array( $resolved['level'] ?? '', array( TZSEM_AI_Services::LEVEL_ASSISTANT, TZSEM_AI_Services::LEVEL_AGENT_TEAM ), true );
	}

	public static function key_present() {
		return class_exists( 'TZSEM_Service_Contract_REST' ) && '' !== TZSEM_Service_Contract_REST::key();
	}

	public static function scope_granted() {
		return class_exists( 'TZSEM_Service_Contract_REST' ) && in_array( self::SCOPE, TZSEM_Service_Contract_REST::scopes(), true );
	}

	/** @return array{paid:bool,ticked:bool,key:bool,scope:bool,allowed:bool} */
	public static function status() {
		$status            = array(
			'paid'   => self::paid(),
			'ticked' => self::ticked(),
			'key'    => self::key_present(),
			'scope'  => self::scope_granted(),
		);
		// Fail closed until purpose-specific customer consent, withdrawal and binding generation are enforced.
		$status['allowed'] = false;
		return $status;
	}

	public static function allowed() {
		// Do not read legacy entitlement options or payload data on the blocked path.
		return false;
	}

	/* ------------------------------------------------------------------
	 * Administrator control
	 * ---------------------------------------------------------------- */

	/** Clears legacy sharing state only; enabling is refused on every tier. */
	public static function handle_save() {
		if ( ! class_exists( 'TZSEM_Paid_AI_Workspace' ) || ! TZSEM_Paid_AI_Workspace::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to change this setting.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false ) ) {
			wp_die( esc_html__( 'Submit the quote sharing settings form.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
		}
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately below.
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			wp_die( esc_html__( 'This settings form expired. Reload the Intelligence page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
		$on     = isset( $_POST['share_quote_requests'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['share_quote_requests'] ) );
		$notice = self::save( $on, get_current_user_id() );
		$page   = class_exists( 'TZSEM_AI_Services_Page' ) ? TZSEM_AI_Services_Page::SLUG : 'tzsem-ai-services';
		wp_safe_redirect( add_query_arg( array( 'page' => $page, 'tzsem_ai' => $notice ), admin_url( 'admin.php' ) ) . '#tzsem-quote-requests' );
		exit;
	}

	/**
	 * Enabling is quarantined; off removes the legacy tick and scope.
	 * Returns the notice code. Public for the runtime test; callers must have checked the capability and nonce.
	 *
	 * @param bool $on      Whether the box was ticked.
	 * @param int  $user_id Who changed it.
	 * @return string
	 */
	public static function save( $on, $user_id ) {
		if ( $on ) {
			return 'quote_share_quarantined';
		}
		$scopes = get_option( TZSEM_Service_Contract_REST::SCOPES_OPTION, array() );
		$scopes = is_array( $scopes ) ? array_values( array_filter( $scopes, 'is_string' ) ) : array();
		$scopes = array_values( array_diff( $scopes, array( self::SCOPE ) ) );
		delete_option( self::OPTION );
		update_option( TZSEM_Service_Contract_REST::SCOPES_OPTION, $scopes, false );
		return ! self::ticked() && ! self::scope_granted() ? 'quote_share_off' : 'quote_share_clear_unconfirmed';
	}

	/** Notice texts for the codes save() returns. */
	public static function notice_texts() {
		return array(
			'quote_share_quarantined' => __( 'Quote request sharing is unavailable. Nothing is shared through this connection.', 'titan-zero-scheduling-enquiries-manager' ),
			'quote_share_clear_unconfirmed' => __( 'Quote request sharing remains unavailable. Legacy setting cleanup could not be confirmed; retry.', 'titan-zero-scheduling-enquiries-manager' ),
			'quote_share_off'       => __( 'Quote requests are no longer shared with Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ),
			'quote_share_paid_only' => __( 'Sharing quote requests needs an Assistant or Agent Team plan. Nothing was changed.', 'titan-zero-scheduling-enquiries-manager' ),
		);
	}

	/** The panel on the AI Services screen. */
	public static function render_panel() {
		echo '<h2 id="tzsem-quote-requests">' . esc_html__( 'Quote requests for Titan Zero', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Quote request sharing is unavailable; nothing is shared. Local enquiries and bookings continue to work.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		if ( class_exists( 'TZSEM_Paid_AI_Workspace' ) && TZSEM_Paid_AI_Workspace::can_manage() && ( self::ticked() || self::scope_granted() ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			wp_nonce_field( self::NONCE );
			echo '<p><button type="submit" class="button button-secondary">' . esc_html__( 'Clear legacy sharing setting', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p>';
			echo '</form>';
		}
	}

	/* ------------------------------------------------------------------
	 * Contract operations
	 * ---------------------------------------------------------------- */

	/** Executors for TZSEM_Service_Contract_REST: each checks the four conditions before reading anything. */
	public static function executors() {
		return array(
			'quote_request.list'      => array( __CLASS__, 'contract_list' ),
			'quote_request.get'       => array( __CLASS__, 'contract_get' ),
			'quote_request.photo.get' => array( __CLASS__, 'contract_photo' ),
		);
	}

	public static function contract_list( $env ) {
		return self::allowed() ? self::list_requests( self::payload( $env ) ) : self::refuse( 403, 'quote_requests_not_shared' );
	}

	public static function contract_get( $env ) {
		return self::allowed() ? self::get_request( self::payload( $env ) ) : self::refuse( 403, 'quote_requests_not_shared' );
	}

	public static function contract_photo( $env ) {
		return self::allowed() ? self::get_photo( self::payload( $env ) ) : self::refuse( 403, 'quote_requests_not_shared' );
	}

	private static function payload( $env ) {
		return is_array( $env ) && isset( $env['payload'] ) && is_array( $env['payload'] ) ? $env['payload'] : array();
	}

	private static function positive_id( $value ) {
		return is_int( $value ) && $value > 0 ? $value : 0;
	}

	/**
	 * quote_request.list. Reads nothing unless the caller has passed allowed().
	 *
	 * @param array $payload Verified payload.
	 * @return array|WP_Error
	 */
	public static function list_requests( array $payload ) {
		if ( ! self::allowed() ) {
			return self::refuse( 403, 'quote_requests_not_shared' );
		}
		global $wpdb;
		$company = self::company();
		if ( $company < 1 ) {
			return self::refuse( 503, 'quote_requests_unavailable' );
		}
		$now   = time();
		$since = $now - self::DEFAULT_DAYS * DAY_IN_SECONDS;
		if ( array_key_exists( 'since', $payload ) ) {
			$raw  = $payload['since'];
			$date = is_string( $raw ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $raw ) ? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $raw, new DateTimeZone( 'UTC' ) ) : false;
			if ( ! $date instanceof DateTimeImmutable || $date->format( 'Y-m-d H:i:s' ) !== $raw ) {
				return self::refuse( 400, 'since_invalid' );
			}
			$since = $date->getTimestamp();
			if ( $since < $now - self::MAX_DAYS * DAY_IN_SECONDS || $since > $now ) {
				return self::refuse( 400, 'since_out_of_range' );
			}
		}
		$limit = 50;
		if ( array_key_exists( 'limit', $payload ) ) {
			if ( ! is_int( $payload['limit'] ) || $payload['limit'] < 1 || $payload['limit'] > 200 ) {
				return self::refuse( 400, 'limit_invalid' );
			}
			$limit = $payload['limit'];
		}
		$since_utc = gmdate( 'Y-m-d H:i:s', $since );
		$items     = array();

		$wpdb->last_error = '';
		$enquiries = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.id, e.received_utc, t.primary_intent FROM %i e LEFT JOIN %i t ON t.enquiry_id = e.id AND t.company_id = e.company_id
			WHERE e.company_id = %d AND e.received_utc >= %s AND ( t.spam_state IS NULL OR t.spam_state NOT IN ( 'held', 'confirmed' ) )
			ORDER BY e.received_utc DESC, e.id DESC LIMIT %d",
			$wpdb->prefix . TZSEM_Tables::ENQUIRIES,
			$wpdb->prefix . TZSEM_Tables::ENQUIRY_TRIAGE,
			$company,
			$since_utc,
			$limit + 1
		) );
		if ( ! is_array( $enquiries ) || '' !== (string) $wpdb->last_error ) {
			return self::refuse( 503, 'quote_requests_unavailable' );
		}
		foreach ( $enquiries as $row ) {
			$items[] = array(
				'kind'         => 'enquiry',
				'id'           => (int) $row->id,
				'received_utc' => (string) $row->received_utc,
				'intent'       => null === $row->primary_intent ? '' : sanitize_key( (string) $row->primary_intent ),
				'photos'       => 0,
			);
		}

		// Booking times are stored in site time; compare in site time, report in UTC.
		$since_local = function_exists( 'get_date_from_gmt' ) ? get_date_from_gmt( $since_utc ) : $since_utc;
		$bookings    = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, time, posted_data FROM %i WHERE company_id = %d AND time >= %s AND posted_data LIKE %s ORDER BY id DESC LIMIT %d',
			$wpdb->prefix . TZSEM_Tables::BOOKINGS,
			$company,
			$since_local,
			'%' . $wpdb->esc_like( TZSEM_Booking_Uploads::REFS_KEY ) . '%',
			self::SCAN_CAP + 1
		) );
		if ( ! is_array( $bookings ) || '' !== (string) $wpdb->last_error ) {
			return self::refuse( 503, 'quote_requests_unavailable' );
		}
		$scan_truncated = count( $bookings ) > self::SCAN_CAP;
		foreach ( array_slice( $bookings, 0, self::SCAN_CAP ) as $row ) {
			$photos = self::photo_list( TZSEM_Stored_Data::decode_booking( (string) $row->posted_data ) );
			if ( array() === $photos ) {
				continue;
			}
			$items[] = array(
				'kind'         => 'booking',
				'id'           => (int) $row->id,
				'received_utc' => function_exists( 'get_gmt_from_date' ) ? (string) get_gmt_from_date( (string) $row->time ) : (string) $row->time,
				'intent'       => '',
				'photos'       => count( $photos ),
			);
		}

		usort( $items, static function ( $a, $b ) {
			$by_time = strcmp( $b['received_utc'], $a['received_utc'] );
			return 0 !== $by_time ? $by_time : $b['id'] - $a['id'];
		} );
		return array(
			'requests'  => array_slice( $items, 0, $limit ),
			'truncated' => count( $items ) > $limit || $scan_truncated,
		);
	}

	/**
	 * quote_request.get. A request of another business, or an unknown id, answers 404 the same way.
	 *
	 * @param array $payload Verified payload.
	 * @return array|WP_Error
	 */
	public static function get_request( array $payload ) {
		if ( ! self::allowed() ) {
			return self::refuse( 403, 'quote_requests_not_shared' );
		}
		global $wpdb;
		$kind = isset( $payload['kind'] ) && is_string( $payload['kind'] ) ? $payload['kind'] : '';
		$id   = self::positive_id( $payload['id'] ?? null );
		if ( ! in_array( $kind, array( 'enquiry', 'booking' ), true ) || $id < 1 ) {
			return self::refuse( 400, 'payload_invalid' );
		}
		$company = self::company();
		if ( $company < 1 ) {
			return self::refuse( 503, 'quote_requests_unavailable' );
		}
		$wpdb->last_error = '';

		if ( 'enquiry' === $kind ) {
			$row = $wpdb->get_row( $wpdb->prepare(
				'SELECT e.id, e.name, e.email, e.phone, e.preferred_contact, e.enquiry, e.source, e.status, e.received_utc, t.primary_intent, t.urgency, t.spam_state
				FROM %i e LEFT JOIN %i t ON t.enquiry_id = e.id AND t.company_id = e.company_id WHERE e.company_id = %d AND e.id = %d LIMIT 1',
				$wpdb->prefix . TZSEM_Tables::ENQUIRIES,
				$wpdb->prefix . TZSEM_Tables::ENQUIRY_TRIAGE,
				$company,
				$id
			) );
			if ( '' !== (string) $wpdb->last_error ) {
				return self::refuse( 503, 'quote_requests_unavailable' );
			}
			if ( ! is_object( $row ) || in_array( (string) $row->spam_state, array( 'held', 'confirmed' ), true ) ) {
				return self::refuse( 404, 'quote_request_not_found' );
			}
			return array(
				'kind'         => 'enquiry',
				'id'           => (int) $row->id,
				'received_utc' => (string) $row->received_utc,
				'source'       => sanitize_key( (string) $row->source ),
				'status'       => sanitize_key( (string) $row->status ),
				'intent'       => sanitize_key( (string) $row->primary_intent ),
				'urgency'      => sanitize_key( (string) $row->urgency ),
				'contact'      => array(
					'name'              => self::text( $row->name, 190 ),
					'email'             => sanitize_email( (string) $row->email ),
					'phone'             => self::text( $row->phone, 60 ),
					'preferred_contact' => sanitize_key( (string) $row->preferred_contact ),
				),
				'message'      => self::text( $row->enquiry, self::MAX_TEXT, true ),
				'answers'      => array(),
				'photos'       => array(),
			);
		}

		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT m.id, m.time, m.notifyto, m.posted_data, f.form_name, f.form_structure FROM %i m INNER JOIN %i f ON f.id = m.formid AND f.company_id = %d
			WHERE m.company_id = %d AND m.id = %d LIMIT 1',
			$wpdb->prefix . TZSEM_Tables::BOOKINGS,
			$wpdb->prefix . TZSEM_Tables::FORMS,
			$company,
			$company,
			$id
		) );
		if ( '' !== (string) $wpdb->last_error ) {
			return self::refuse( 503, 'quote_requests_unavailable' );
		}
		if ( ! is_object( $row ) ) {
			return self::refuse( 404, 'quote_request_not_found' );
		}
		$data = TZSEM_Stored_Data::decode_booking( (string) $row->posted_data );
		if ( null === $data ) {
			return self::refuse( 503, 'quote_request_unreadable' );
		}
		return array(
			'kind'         => 'booking',
			'id'           => (int) $row->id,
			'received_utc' => function_exists( 'get_gmt_from_date' ) ? (string) get_gmt_from_date( (string) $row->time ) : (string) $row->time,
			'form'         => self::text( $row->form_name, 190 ),
			'contact'      => array( 'email' => sanitize_email( (string) $row->notifyto ) ),
			'message'      => '',
			'answers'      => self::answers( (string) $row->form_structure, $data ),
			'photos'       => self::photo_list( $data ),
		);
	}

	/**
	 * quote_request.photo.get. One photo of one booking of this business.
	 *
	 * @param array $payload Verified payload.
	 * @return array|WP_Error
	 */
	public static function get_photo( array $payload ) {
		if ( ! self::allowed() ) {
			return self::refuse( 403, 'quote_requests_not_shared' );
		}
		global $wpdb;
		$booking_id = self::positive_id( $payload['booking_id'] ?? null );
		$photo_id   = $payload['photo_id'] ?? null;
		if ( $booking_id < 1 || ! TZSEM_Booking_Uploads::valid_id( $photo_id ) ) {
			return self::refuse( 400, 'payload_invalid' );
		}
		$company = self::company();
		if ( $company < 1 ) {
			return self::refuse( 503, 'quote_requests_unavailable' );
		}
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, posted_data FROM %i WHERE company_id = %d AND id = %d LIMIT 1', $wpdb->prefix . TZSEM_Tables::BOOKINGS, $company, $booking_id ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return self::refuse( 503, 'quote_requests_unavailable' );
		}
		if ( ! is_object( $row ) ) {
			return self::refuse( 404, 'photo_not_found' );
		}
		$refs = TZSEM_Booking_Uploads::receipt_refs( TZSEM_Stored_Data::decode_booking( (string) $row->posted_data ) );
		foreach ( is_array( $refs ) ? $refs : array() as $list ) {
			foreach ( $list as $ref ) {
				if ( ! hash_equals( $ref['id'], $photo_id ) ) {
					continue;
				}
				// The same check as a staff download: the private file must match the size and SHA-256 recorded with the booking.
				$path = TZSEM_Booking_Uploads::file_path( $booking_id, $photo_id );
				if ( '' === $path || filesize( $path ) !== $ref['size'] ) {
					return self::refuse( 404, 'photo_not_found' );
				}
				$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local private file, size checked above.
				if ( ! is_string( $bytes ) || strlen( $bytes ) !== $ref['size'] || ! hash_equals( $ref['sha256'], hash( 'sha256', $bytes ) ) ) {
					return self::refuse( 404, 'photo_not_found' );
				}
				return array(
					'booking_id'     => $booking_id,
					'photo_id'       => $photo_id,
					'name'           => self::text( $ref['name'], 190 ),
					'mime'           => (string) $ref['mime'],
					'size'           => $ref['size'],
					'sha256'         => $ref['sha256'],
					'content_base64' => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary file in a JSON reply.
				);
			}
		}
		return self::refuse( 404, 'photo_not_found' );
	}

	/** Photo list of a decoded booking: id, name, type, size and SHA-256 of each saved photo with a complete receipt. */
	public static function photo_list( $booking ) {
		$out = array();
		if ( ! is_array( $booking ) || ! class_exists( 'TZSEM_Booking_Uploads' ) ) {
			return $out;
		}
		$refs = TZSEM_Booking_Uploads::receipt_refs( $booking );
		foreach ( is_array( $refs ) ? $refs : array() as $list ) {
			foreach ( $list as $ref ) {
				$out[] = array( 'id' => $ref['id'], 'name' => self::text( $ref['name'], 190 ), 'mime' => (string) $ref['mime'], 'size' => (int) $ref['size'], 'sha256' => (string) $ref['sha256'] );
			}
		}
		return $out;
	}

	/**
	 * The customer's answers: each named form field with a plain value, by its label. Photo fields are left out (the
	 * photos are listed on their own), and so is anything the form does not define.
	 *
	 * @param string $structure Stored form_structure JSON.
	 * @param array  $data      Decoded booking.
	 * @return array<int,array{name:string,label:string,value:string}>
	 */
	public static function answers( $structure, array $data ) {
		$out = array();
		foreach ( TZSEM_Service_Contract_REST::field_projection( $structure ) as $field ) {
			if ( TZSEM_Booking_Uploads::FIELD_TYPE === $field['type'] || ! array_key_exists( $field['name'], $data ) ) {
				continue;
			}
			$value = $data[ $field['name'] ];
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( $value, 'is_scalar' ) );
			}
			if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
				continue;
			}
			$out[] = array( 'name' => $field['name'], 'label' => self::text( $field['label'], 190 ), 'value' => self::text( $value, self::MAX_ANSWER, true ) );
		}
		return $out;
	}

	/** Plain text, without tags, cut to a length. */
	private static function text( $value, $max, $multiline = false ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
	}

	private static function refuse( $status, $reason ) {
		return new WP_Error( (string) $reason, 'Contract call refused: ' . (string) $reason, array( 'status' => (int) $status ) );
	}
}
