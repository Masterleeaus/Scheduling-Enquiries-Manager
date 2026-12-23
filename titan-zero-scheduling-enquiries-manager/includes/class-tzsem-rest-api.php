<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned tables, read live and scoped to the current company; every value is bound with prepare() and %i.
/**
 * The plugin's REST API for owners and staff (namespace tzsem/v1).
 *
 * One versioned API for the plugin's own records, documented in docs/api/openapi.json and docs/API.md. Every route:
 *  - needs a signed-in WordPress user with the tz_sem_access capability (WordPress cookie login with the wp_rest nonce
 *    in X-WP-Nonce, or an application password), and a business set up on this site;
 *  - reads only the current business's records; a record of another business answers 404, the same as an unknown id;
 *  - validates its parameters through the route schema, so a bad value answers 400 before anything is read;
 *  - answers errors in WordPress's standard shape: {"code", "message", "data": {"status"}};
 *  - pages lists with page and per_page (at most 100) and the X-WP-Total and X-WP-TotalPages headers.
 * The API runs on this site only. Nothing here contacts another service.
 *
 * Part 1 (issue #558/#589 API work): calendars, services and enquiries, read-only.
 *
 * @package TZSEMScheduling
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tzsem-tables.php';

final class TZSEM_REST_API {

	const NS           = 'tzsem/v1';
	const MAX_PER_PAGE = 100;
	const CAPABILITY   = 'tz_sem_access';
	/** Enquiry statuses the Enquiries screen uses. */
	const ENQUIRY_STATUSES = array( 'new', 'reviewed', 'closed' );

	public static function register() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		}
	}

	/**
	 * Every route of this API: path => list of endpoints (methods, callback, permission, args). Read by register_routes()
	 * and by the spec test, so the documentation and the code cannot drift apart.
	 *
	 * @return array<string,array<int,array>>
	 */
	public static function routes() {
		$id     = array( 'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true, 'description' => 'Record id.' ) );
		$paging = array(
			'page'     => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1, 'description' => 'Page number, from 1.' ),
			'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE, 'default' => 20, 'description' => 'Items per page, at most 100.' ),
		);
		return array(
			'/calendars'                 => array( array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'list_calendars' ), 'args' => $paging ) ),
			'/calendars/(?P<id>\d+)'     => array( array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get_calendar' ), 'args' => $id ) ),
			'/services'                  => array( array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'list_services' ), 'args' => $paging ) ),
			'/enquiries'                 => array( array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'list_enquiries' ), 'args' => $paging + array(
				'status'       => array( 'type' => 'string', 'enum' => self::ENQUIRY_STATUSES, 'description' => 'Only enquiries with this status.' ),
				'include_spam' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Include enquiries held or confirmed as spam.' ),
			) ) ),
			'/enquiries/(?P<id>\d+)'     => array( array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get_enquiry' ), 'args' => $id ) ),
		);
	}

	public static function register_routes() {
		// One call per endpoint, so each call names its own permission check; WordPress merges endpoints on one path.
		foreach ( self::routes() as $path => $endpoints ) {
			foreach ( $endpoints as $endpoint ) {
				register_rest_route( self::NS, $path, array(
					'methods'             => $endpoint['methods'],
					'callback'            => $endpoint['callback'],
					'args'                => isset( $endpoint['args'] ) ? $endpoint['args'] : array(),
					'permission_callback' => array( __CLASS__, 'can_read' ),
				) );
			}
		}
	}

	/* ------------------------------------------------------------------
	 * Shared checks and answers
	 * ---------------------------------------------------------------- */

	/** A signed-in user with booking access, on a site with a business. 401 when signed out, 403 otherwise. */
	public static function can_read( $request = null ) {
		unset( $request );
		if ( ! is_user_logged_in() ) {
			return self::error( 'tzsem_rest_not_logged_in', __( 'Sign in to use this API.', 'titan-zero-scheduling-enquiries-manager' ), 401 );
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return self::error( 'tzsem_rest_forbidden', __( 'You do not have access to bookings on this site.', 'titan-zero-scheduling-enquiries-manager' ), 403 );
		}
		if ( self::company() < 1 ) {
			return self::error( 'tzsem_rest_no_business', __( 'Set up your business on this site first.', 'titan-zero-scheduling-enquiries-manager' ), 403 );
		}
		return true;
	}

	public static function company() {
		return class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
	}

	public static function error( $code, $message, $status ) {
		return new WP_Error( (string) $code, (string) $message, array( 'status' => (int) $status ) );
	}

	/** page and per_page from a validated request, as integers. */
	private static function paging( $request ) {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) $request->get_param( 'per_page' ) ) );
		return array( $page, $per_page, ( $page - 1 ) * $per_page );
	}

	/** A list answer with the paging headers. */
	private static function page_response( array $items, $total, $per_page ) {
		$response = new WP_REST_Response( $items, 200 );
		$response->header( 'X-WP-Total', (string) (int) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) max( 1, (int) ceil( $total / max( 1, $per_page ) ) ) );
		return $response;
	}

	private static function unavailable() {
		return self::error( 'tzsem_rest_unavailable', __( 'These records cannot be read right now.', 'titan-zero-scheduling-enquiries-manager' ), 503 );
	}

	private static function not_found() {
		return self::error( 'tzsem_rest_not_found', __( 'No such record.', 'titan-zero-scheduling-enquiries-manager' ), 404 );
	}

	/* ------------------------------------------------------------------
	 * Calendars
	 * ---------------------------------------------------------------- */

	private static function calendar_item( array $row ) {
		return array( 'id' => (int) $row['id'], 'name' => sanitize_text_field( (string) $row['form_name'] ) );
	}

	public static function list_calendars( $request ) {
		global $wpdb;
		list( , $per_page, $offset ) = self::paging( $request );
		$table = $wpdb->prefix . TZSEM_Tables::FORMS;
		$wpdb->last_error = '';
		$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d', $table, self::company() ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, form_name FROM %i WHERE company_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', $table, self::company(), $per_page, $offset ), ARRAY_A );
		if ( null === $total || ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return self::unavailable();
		}
		return self::page_response( array_map( array( __CLASS__, 'calendar_item' ), $rows ), (int) $total, $per_page );
	}

	public static function get_calendar( $request ) {
		global $wpdb;
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, form_name FROM %i WHERE company_id = %d AND id = %d', $wpdb->prefix . TZSEM_Tables::FORMS, self::company(), (int) $request->get_param( 'id' ) ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return self::unavailable();
		}
		return is_array( $row ) ? new WP_REST_Response( self::calendar_item( $row ), 200 ) : self::not_found();
	}

	/* ------------------------------------------------------------------
	 * Services
	 * ---------------------------------------------------------------- */

	public static function list_services( $request ) {
		if ( ! class_exists( 'TZSEM_Local_Services' ) ) {
			return self::unavailable();
		}
		list( , $per_page, $offset ) = self::paging( $request );
		// The service list holds at most 200 active services; page it here so the answer matches the Services screen.
		$rows  = array_reverse( (array) TZSEM_Local_Services::list( array( 'limit' => 200 ) ) );
		$items = array();
		foreach ( array_slice( $rows, $offset, $per_page ) as $row ) {
			$items[] = array(
				'id'               => (int) $row['id'],
				'name'             => sanitize_text_field( (string) $row['name'] ),
				'description'      => sanitize_textarea_field( (string) $row['description'] ),
				'price'            => (string) $row['price'],
				'duration_minutes' => (int) $row['duration_minutes'],
				'gst_applies'      => (bool) (int) $row['gst_applies'],
			);
		}
		return self::page_response( $items, count( $rows ), $per_page );
	}

	/* ------------------------------------------------------------------
	 * Enquiries
	 * ---------------------------------------------------------------- */

	private static function enquiry_item( $row, $with_message ) {
		$item = array(
			'id'                 => (int) $row->id,
			'received_utc'       => (string) $row->received_utc,
			'name'               => sanitize_text_field( (string) $row->name ),
			'email'              => sanitize_email( (string) $row->email ),
			'phone'              => sanitize_text_field( (string) $row->phone ),
			'preferred_contact'  => sanitize_key( (string) $row->preferred_contact ),
			'source'             => sanitize_key( (string) $row->source ),
			'status'             => sanitize_key( (string) $row->status ),
			'booking_id'         => (int) $row->booking_id,
			'first_response_utc' => null === $row->first_response_utc ? null : (string) $row->first_response_utc,
			'intent'             => null === $row->primary_intent ? '' : sanitize_key( (string) $row->primary_intent ),
			'urgency'            => null === $row->urgency ? '' : sanitize_key( (string) $row->urgency ),
			'spam'               => in_array( (string) $row->spam_state, array( 'held', 'confirmed' ), true ),
		);
		if ( $with_message ) {
			$item['message'] = sanitize_textarea_field( (string) $row->enquiry );
		}
		return $item;
	}

	private static function enquiry_select() {
		return 'SELECT e.id, e.received_utc, e.name, e.email, e.phone, e.preferred_contact, e.source, e.status, e.booking_id, e.first_response_utc, e.enquiry, t.primary_intent, t.urgency, t.spam_state
			FROM %i e LEFT JOIN %i t ON t.company_id = e.company_id AND t.enquiry_id = e.id';
	}

	public static function list_enquiries( $request ) {
		global $wpdb;
		list( , $per_page, $offset ) = self::paging( $request );
		$status = $request->get_param( 'status' );
		$where  = ' WHERE e.company_id = %d';
		$args   = array( $wpdb->prefix . TZSEM_Tables::ENQUIRIES, $wpdb->prefix . TZSEM_Tables::ENQUIRY_TRIAGE, self::company() );
		if ( is_string( $status ) && in_array( $status, self::ENQUIRY_STATUSES, true ) ) {
			$where .= ' AND e.status = %s';
			$args[] = $status;
		}
		if ( true !== $request->get_param( 'include_spam' ) ) {
			$where .= " AND ( t.spam_state IS NULL OR t.spam_state NOT IN ( 'held', 'confirmed' ) )";
		}
		$wpdb->last_error = '';
		$from  = substr( self::enquiry_select(), strpos( self::enquiry_select(), 'FROM' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL fragments from this class; every value is a placeholder.
		$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) ' . $from . $where, ...$args ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL fragments from this class; every value is a placeholder.
		$rows  = $wpdb->get_results( $wpdb->prepare( self::enquiry_select() . $where . ' ORDER BY e.received_utc DESC, e.id DESC LIMIT %d OFFSET %d', ...array_merge( $args, array( $per_page, $offset ) ) ) );
		if ( null === $total || ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return self::unavailable();
		}
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::enquiry_item( $row, false );
		}
		return self::page_response( $items, (int) $total, $per_page );
	}

	public static function get_enquiry( $request ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL fragment from this class; every value is a placeholder.
		$row = $wpdb->get_row( $wpdb->prepare( self::enquiry_select() . ' WHERE e.company_id = %d AND e.id = %d', $wpdb->prefix . TZSEM_Tables::ENQUIRIES, $wpdb->prefix . TZSEM_Tables::ENQUIRY_TRIAGE, self::company(), (int) $request->get_param( 'id' ) ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return self::unavailable();
		}
		return is_object( $row ) ? new WP_REST_Response( self::enquiry_item( $row, true ), 200 ) : self::not_found();
	}
}
