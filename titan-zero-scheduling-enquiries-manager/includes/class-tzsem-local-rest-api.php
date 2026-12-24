<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Live records must not be served from cache. Every query is one fixed statement with values bound by prepare() and table names by %i.
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-stored-data.php';
require_once __DIR__ . '/class-tzsem-bookings.php';
require_once __DIR__ . '/class-tzsem-booking-view.php';
require_once __DIR__ . '/class-tzsem-rest-request-guard.php';

/**
 * Local REST API for owners (issues #558 and #581): read the plugin's Free records and change the
 * status of a booking or an enquiry, from the site itself.
 *
 * Management reads use local records only and do not call Titan Zero or send telemetry. Status mutations reuse existing
 * local transactions, including configured notifications (mail/SMTP) and integration hooks; installation-specific
 * plugins may perform their own external transport.
 * Authentication is WordPress's own: a logged-in cookie with an X-WP-Nonce (wp_rest) header, or an application
 * password. The metadata index needs tz_sem_access. Every record read and status write additionally needs
 * manage_options until explicit location and entity grants can safely scope delegated staff access.
 *
 * Reads reuse the plugin's existing readers and projections (TZSEM_Booking_View, TZSEM_Stored_Data,
 * TZSEM_Local_Services, TZSEM_Resource_Admin::catalog(), TZSEM_Location_Store, TZSEM_Bookings, TZSEM_API). The
 * two writes call the code the admin screens and Titan Zero Invoicing already use (TZSEM_API::set_booking_status()
 * and TZSEM_Enquiry_Review::set_status()), which check the status, lock the record and write the audit entry.
 * No route writes SQL of its own.
 */
final class TZSEM_Local_REST_API {
    const REST_NAMESPACE = 'titan-zero-scheduling-enquiries-manager/v1';
    const BASE           = '/manage';
    const CAP_READ       = 'tz_sem_access';
    const CAP_ADMIN      = 'manage_options';
    const MAX_PER_PAGE   = 100;
    /** Booking rows read for one list request. A list that reaches it says so in the X-TZSEM-Scan-Truncated header. */
    const SCAN_LIMIT     = 5000;
    /** Customers' table: TZSEM_Local_Customers keeps it private and outside TZSEM_Tables, so the name is repeated here. */
    const CUSTOMERS_TABLE = 'tzsem_local_customers';
    const ENQUIRY_STATUSES = array( 'new', 'reviewed', 'closed' );
    const BOOKING_STATUS_KEYS = array( 'confirmed', 'pending', 'attended', 'cancelled', 'rejected', 'other' );

    private static $registered = false;

    public static function register() {
        if ( self::$registered || ! function_exists( 'add_action' ) ) { return; }
        self::$registered = true;
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
        add_filter( 'rest_post_dispatch', array( __CLASS__, 'private_response_headers' ), 10, 3 );
    }

    /* ---------------------------------------------------------------
     * Permissions
     * ------------------------------------------------------------- */

    /** Metadata-only index access for a signed-in user with tz_sem_access in a resolved company. */
    public static function can_read( $request = null ) {
        return function_exists( 'current_user_can' ) && is_user_logged_in() && current_user_can( self::CAP_READ ) &&
            class_exists( 'TZSEM_Scoped_Store' ) && TZSEM_Scoped_Store::company_id() > 0;
    }

    /** Company-wide data read access is owner/admin only until delegated entity grants are resolved. */
    public static function can_data( $request = null ) {
        return self::can_read( $request ) && current_user_can( self::CAP_ADMIN );
    }

    /** Status writes require the same owner/admin capability. */
    public static function can_write( $request = null ) {
        return self::can_data( $request );
    }

    /* ---------------------------------------------------------------
     * Routes
     * ------------------------------------------------------------- */

    /** Route table: path => array( methods, callback, permission, args, description ). Also feeds the index route. */
    public static function definitions() {
        $id = array(
            'id' => array(
                'type' => 'integer', 'required' => true, 'minimum' => 1,
                'validate_callback' => 'rest_validate_request_arg',
                'sanitize_callback' => array( __CLASS__, 'preserve_url_id' ),
            ),
        );
        $paging = array(
            'page'     => self::int_arg( 1, 1, 100000 ),
            'per_page' => self::int_arg( 20, 1, self::MAX_PER_PAGE ),
        );
        return array(
            '' => array( 'GET', 'index', 'can_read', array(), 'This list of routes and what the current user may do.' ),
            '/bookings' => array( 'GET', 'list_bookings', 'can_data', $paging + array(
                'status'      => self::enum_arg( self::BOOKING_STATUS_KEYS ),
                'from'        => self::date_arg(),
                'to'          => self::date_arg(),
                'calendar_id' => self::int_arg( null, 1, PHP_INT_MAX ),
                'search'      => self::text_arg( 100 ),
            ), 'Bookings, newest first.' ),
            '/bookings/(?P<id>\d+)' => array( 'GET', 'get_booking', 'can_data', $id, 'One booking with its appointments.' ),
            '/bookings/(?P<id>\d+)/status' => array( 'POST', 'set_booking_status', 'can_write', $id + array(
                'status' => array(
                    'type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 250,
                    'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_text_field',
                ),
            ), 'Set the status of every appointment in one booking.' ),
            '/enquiries' => array( 'GET', 'list_enquiries', 'can_data', $paging + array(
                'status' => self::enum_arg( self::ENQUIRY_STATUSES ),
                'include_spam' => array(
                    'type' => 'boolean', 'default' => false,
                    'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'rest_sanitize_request_arg',
                ),
            ), 'Enquiries, newest first (held or confirmed spam excluded by default).' ),
            '/enquiries/(?P<id>\d+)' => array( 'GET', 'get_enquiry', 'can_data', $id, 'One enquiry.' ),
            '/enquiries/(?P<id>\d+)/status' => array( 'POST', 'set_enquiry_status', 'can_write', $id + array(
                'status' => self::enum_arg( self::ENQUIRY_STATUSES, true ),
            ), 'Set the status of one enquiry.' ),
            '/customers' => array( 'GET', 'list_customers', 'can_data', $paging + array(
                'search' => self::text_arg( 100 ),
            ), 'Customers, newest first.' ),
            '/customers/(?P<id>\d+)' => array( 'GET', 'get_customer', 'can_data', $id, 'One customer with their bookings.' ),
            '/services' => array( 'GET', 'list_services', 'can_data', $paging, 'Services that are not archived.' ),
            '/workers' => array( 'GET', 'list_workers', 'can_data', array(
                'kind' => self::enum_arg( array( 'provider', 'equipment', 'room' ) ),
            ), 'Workers, equipment and rooms from the Workers screen.' ),
            '/locations' => array( 'GET', 'list_locations', 'can_data', array(
                'source' => self::enum_arg( array( 'catalog', 'registry' ), false, 'catalog' ),
            ), 'Locations from the Locations screen (catalog) or the location access registry.' ),
            '/calendars' => array( 'GET', 'list_calendars', 'can_data', $paging, 'Booking calendars.' ),
            '/calendars/(?P<id>\d+)' => array( 'GET', 'get_calendar', 'can_data', $id, 'One booking calendar.' ),
            '/calendars/(?P<id>\d+)/booked-slots' => array( 'GET', 'booked_slots', 'can_data', $id + array(
                'date' => self::date_arg( true ),
            ), 'Time slots already booked on one calendar and date.' ),
        );
    }

    /** Runs on rest_api_init, so the REST functions are loaded. */
    public static function register_routes() {
        foreach ( self::definitions() as $path => $def ) {
            register_rest_route( self::REST_NAMESPACE, self::BASE . $path, array(
                'methods'             => $def[0],
                'callback'            => array( __CLASS__, $def[1] ),
                'permission_callback' => array( __CLASS__, $def[2] ),
                'args'                => $def[3],
            ) );
        }
    }

    /** Do not normalize a path id before the callback can check the exact URL bytes. */
    public static function preserve_url_id( $value ) {
        return $value;
    }

    public static function private_response_headers( $response, $server, $request ) {
        $base = '/' . self::REST_NAMESPACE . self::BASE;
        $route = strtolower( $request->get_route() );
        if ( ( $route === $base || 0 === strpos( $route, $base . '/' ) ) && is_object( $response ) && method_exists( $response, 'header' ) ) {
            $response->header( 'Cache-Control', 'private, no-store' );
            $response->header( 'X-Content-Type-Options', 'nosniff' );
        }
        return $response;
    }

    private static function int_arg( $default, $min, $max ) {
        $arg = array(
            'type' => 'integer', 'minimum' => $min, 'maximum' => $max,
            'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'absint',
        );
        if ( null !== $default ) { $arg['default'] = $default; }
        return $arg;
    }

    private static function enum_arg( $values, $required = false, $default = null ) {
        $arg = array(
            'type' => 'string', 'enum' => array_values( $values ), 'required' => $required,
            'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_key',
        );
        if ( null !== $default ) { $arg['default'] = $default; }
        return $arg;
    }

    private static function text_arg( $max ) {
        return array(
            'type' => 'string', 'maxLength' => $max,
            'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'sanitize_text_field',
        );
    }

    private static function date_arg( $required = false ) {
        return array(
            'type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', 'required' => $required,
            'description' => 'A date as Y-m-d.',
            'validate_callback' => array( __CLASS__, 'validate_date' ), 'sanitize_callback' => 'sanitize_text_field',
        );
    }

    /** Schema check, then a real calendar date (2026-02-30 is refused). */
    public static function validate_date( $value, $request, $param ) {
        $valid = rest_validate_request_arg( $value, $request, $param );
        if ( true !== $valid ) { return $valid; }
        return TZSEM_Bookings::valid_date( $value ) ? true : new WP_Error( 'rest_invalid_param', __( 'Use a real date as Y-m-d.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 400 ) );
    }

    /* ---------------------------------------------------------------
     * Index
     * ------------------------------------------------------------- */

    public static function index( $request ) {
        $bad = self::guard( $request, 'GET', true );
        if ( $bad ) { return $bad; }
        $can_data  = self::can_data( $request );
        $can_write = self::can_write( $request );
        $routes = array();
        foreach ( self::definitions() as $path => $def ) {
            $write = 'can_write' === $def[2];
            $metadata = 'can_read' === $def[2];
            $routes[] = array(
                'route'       => '/' . self::REST_NAMESPACE . self::BASE . $path,
                'methods'     => array( $def[0] ),
                'access'      => $metadata ? 'index' : ( $write ? 'write' : 'read' ),
                'allowed'     => $metadata ? true : ( $write ? $can_write : $can_data ),
                'args'        => array_keys( $def[3] ),
                'description' => $def[4],
            );
        }
        return self::response( array(
            'schema_version' => 1,
            'namespace'      => self::REST_NAMESPACE,
            'local_only'     => true,
            'access'         => array( 'index' => true, 'read' => $can_data, 'write' => $can_write ),
            'routes'         => $routes,
        ) );
    }

    /* ---------------------------------------------------------------
     * Bookings
     * ------------------------------------------------------------- */

    public static function list_bookings( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        global $wpdb;
        $company  = self::company();
        $status   = (string) $request->get_param( 'status' );
        $from     = (string) $request->get_param( 'from' );
        $to       = (string) $request->get_param( 'to' );
        $calendar = (int) $request->get_param( 'calendar_id' );
        $search   = trim( (string) $request->get_param( 'search' ) );
        if ( '' !== $from && '' !== $to && $from > $to ) {
            return self::error( 'rest_invalid_param', __( 'The from date must not be after the to date.', 'titan-zero-scheduling-enquiries-manager' ), 400 );
        }
        // Bound by company/calendar only. Hidden form answers must not affect scan membership or totals.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT m.id, m.formid, m.time, m.notifyto, m.posted_data FROM %i m INNER JOIN %i f ON f.id = m.formid AND f.company_id = %d WHERE m.company_id = %d AND ( %d = 0 OR m.formid = %d ) ORDER BY m.id DESC LIMIT %d",
            $wpdb->prefix . TZSEM_Tables::BOOKINGS,
            $wpdb->prefix . TZSEM_Tables::FORMS,
            $company, $company,
            $calendar, $calendar,
            self::SCAN_LIMIT
        ) );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { return self::unavailable(); }

        $names   = TZSEM_Booking_View::calendar_names();
        $matched = array();
        foreach ( $rows as $row ) {
            $booking = self::booking_projection( $row, $names );
            if ( null === $booking ) { continue; }
            // Only search fields present in this projection, never arbitrary stored form answers.
            if ( '' !== $search && false === stripos( $booking['customer'], $search ) && false === stripos( $booking['email'], $search ) ) { continue; }
            if ( self::booking_matches( $booking, $status, $from, $to ) ) { $matched[] = $booking; }
        }
        $response = self::paged( $request, $matched );
        if ( ! is_wp_error( $response ) ) {
            $response->header( 'X-TZSEM-Scan-Truncated', count( $rows ) >= self::SCAN_LIMIT ? '1' : '0' );
        }
        return $response;
    }

    public static function get_booking( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        $id = self::url_id( $request );
        if ( is_wp_error( $id ) ) { return $id; }
        $row = self::booking_row( $id );
        if ( is_wp_error( $row ) ) { return $row; }
        $booking = self::booking_projection( $row, TZSEM_Booking_View::calendar_names() );
        return null === $booking ? self::not_found() : self::response( $booking );
    }

    /** Whole-booking status change through TZSEM_API::set_booking_status() (status list, locks, audit, receipts). */
    public static function set_booking_status( $request ) {
        $bad = self::guard( $request, 'POST' );
        if ( $bad ) { return $bad; }
        if ( ! self::can_write( $request ) ) { return self::forbidden(); }
        $id  = self::url_id( $request );
        if ( is_wp_error( $id ) ) { return $id; }
        $row = self::booking_row( $id );
        if ( is_wp_error( $row ) ) { return $row; }
        if ( ! class_exists( 'TZSEM_API' ) || ! is_callable( array( 'TZSEM_API', 'set_booking_status' ) ) ) { return self::unavailable(); }
        $result = TZSEM_API::set_booking_status( $id, (string) $request->get_param( 'status' ) );
        if ( is_wp_error( $result ) ) { return $result; }
        $fresh   = self::booking_row( $id );
        $booking = is_wp_error( $fresh ) ? null : self::booking_projection( $fresh, TZSEM_Booking_View::calendar_names() );
        return self::response( array(
            'booking_id' => $id,
            'status'     => (string) ( $result['status'] ?? '' ),
            'changed'    => ! empty( $result['changed'] ),
            'booking'    => $booking,
        ) );
    }

    /**
     * The record id from the route path only (review on PR #657). WordPress merges JSON, body and query parameters
     * ahead of URL parameters, so get_param( 'id' ) could act on a different record than the URL names. Any id key
     * in the query, form body or JSON body is refused, and the path id must be a positive decimal integer.
     *
     * @return int|WP_Error
     */
    public static function url_id( $request ) {
        $url = is_object( $request ) && method_exists( $request, 'get_url_params' ) ? (array) $request->get_url_params() : array();
        foreach ( array( 'get_query_params', 'get_body_params', 'get_json_params' ) as $source ) {
            $params = is_object( $request ) && method_exists( $request, $source ) ? $request->$source() : array();
            if ( is_array( $params ) && array_key_exists( 'id', $params ) ) {
                return self::error( 'tzsem_rest_ambiguous_id', 'The record id must be given only in the address.', 400 );
            }
        }
        $raw = array_key_exists( 'id', $url ) ? $url['id'] : null;
        if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
            return self::error( 'tzsem_rest_invalid_id', 'The record id is missing or not valid.', 400 );
        }
        $raw = (string) $raw;
        $id  = 1 === preg_match( '/^[1-9][0-9]*$/D', $raw ) ? filter_var( $raw, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : false;
        if ( false === $id || (string) $id !== $raw ) {
            return self::error( 'tzsem_rest_invalid_id', 'The record id is missing or not valid.', 400 );
        }
        return (int) $id;
    }

    /** One company booking row joined to a company calendar, or a WP_Error. */
    private static function booking_row( $id ) {
        global $wpdb;
        if ( $id < 1 ) { return self::not_found(); }
        $company = self::company();
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT m.id, m.formid, m.time, m.notifyto, m.posted_data FROM %i m INNER JOIN %i f ON f.id = m.formid AND f.company_id = %d WHERE m.id = %d AND m.company_id = %d LIMIT 1',
            $wpdb->prefix . TZSEM_Tables::BOOKINGS,
            $wpdb->prefix . TZSEM_Tables::FORMS,
            $company, $id, $company
        ) );
        if ( ! empty( $wpdb->last_error ) ) { return self::unavailable(); }
        return is_object( $row ) ? $row : self::not_found();
    }

    /** Minimal booking projection: no raw form payload, uploads, tokens or consent records. */
    private static function booking_projection( $row, array $names ) {
        if ( ! is_object( $row ) || ! isset( $row->posted_data ) || ! is_string( $row->posted_data ) ) { return null; }
        $data = TZSEM_Stored_Data::decode_booking( $row->posted_data );
        if ( ! is_array( $data ) ) { return null; }
        $form  = (int) $row->formid;
        $email = is_string( $row->notifyto ?? null ) ? sanitize_email( $row->notifyto ) : '';
        // The admin view's fuzzy name finder can choose arbitrary private fields (e.g. private_name).
        // Only the canonical exact customer-name field is allowed in this API; otherwise use the email.
        $customer = is_string( $data['name'] ?? null ) ? sanitize_text_field( trim( $data['name'] ) ) : '';
        $location = isset( $data['location_id'] ) && is_string( $data['location_id'] ) && preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $data['location_id'] ) ? $data['location_id'] : '';
        $appointments = array();
        foreach ( (array) ( $data['apps'] ?? array() ) as $index => $app ) {
            if ( ! is_int( $index ) || ! is_array( $app ) ) { continue; }
            $raw    = is_string( $app['cancelled'] ?? null ) ? $app['cancelled'] : '';
            $label  = TZSEM_Booking_View::status( $raw );
            $slot   = TZSEM_Booking_View::parse_slot( $app['slot'] ?? '' );
            $date   = is_string( $app['date'] ?? null ) && TZSEM_Bookings::valid_date( $app['date'] ) ? $app['date'] : '';
            $appointments[] = array(
                'index'      => $index,
                'date'       => $date,
                'start'      => $slot ? $slot['start'] : '',
                'end'        => $slot ? $slot['end'] : '',
                'service'    => sanitize_text_field( is_scalar( $app['service'] ?? null ) ? (string) $app['service'] : '' ),
                'status'     => self::status_key( $raw ),
                'status_label' => $label['label'],
            );
        }
        return array(
            'id'           => (int) $row->id,
            'calendar_id'  => $form,
            'calendar'     => (string) ( $names[ $form ] ?? '' ),
            'created_at'   => is_string( $row->time ?? null ) ? sanitize_text_field( $row->time ) : '',
            'customer'     => sanitize_text_field( '' !== $customer ? $customer : $email ),
            'email'        => $email,
            'location_id'  => $location,
            'appointments' => $appointments,
        );
    }

    /** Stable status key for a stored appointment status ('' is confirmed). */
    private static function status_key( $raw ) {
        $map = array(
            '' => 'confirmed', 'Approved' => 'confirmed', 'Pending' => 'pending', 'Attended' => 'attended',
            'Cancelled' => 'cancelled', 'Cancelled by customer' => 'cancelled', 'Rejected' => 'rejected',
        );
        return $map[ $raw ] ?? 'other';
    }

    /** True when one appointment satisfies every given filter (status and date range) at once. */
    private static function booking_matches( array $booking, $status, $from, $to ) {
        if ( '' === $status && '' === $from && '' === $to ) { return true; }
        foreach ( $booking['appointments'] as $app ) {
            if ( '' !== $status && $app['status'] !== $status ) { continue; }
            if ( ( '' !== $from || '' !== $to ) && '' === $app['date'] ) { continue; }
            if ( '' !== $from && $app['date'] < $from ) { continue; }
            if ( '' !== $to && $app['date'] > $to ) { continue; }
            return true;
        }
        return false;
    }

    /* ---------------------------------------------------------------
     * Enquiries
     * ------------------------------------------------------------- */

    public static function list_enquiries( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        global $wpdb;
        $table = self::enquiries_table();
        $triage = TZSEM_Tables::name( TZSEM_Tables::ENQUIRY_TRIAGE );
        if ( null === $table || ! is_string( $triage ) ) { return self::unavailable(); }
        $company = self::company();
        $status = (string) $request->get_param( 'status' );
        $include_spam = true === $request->get_param( 'include_spam' ) ? 1 : 0;
        $total = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM %i e LEFT JOIN %i t ON t.company_id = e.company_id AND t.enquiry_id = e.id WHERE e.company_id = %d AND ( %s = '' OR e.status = %s ) AND ( %d = 1 OR t.spam_state IS NULL OR t.spam_state NOT IN ( 'held', 'confirmed' ) )",
            $table, $triage, $company, $status, $status, $include_spam
        ) );
        if ( null === $total || ! empty( $wpdb->last_error ) ) { return self::unavailable(); }
        list( $page, $per_page ) = self::page_args( $request );
        $pages = self::check_page( (int) $total, $page, $per_page );
        if ( is_wp_error( $pages ) ) { return $pages; }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT e.id, e.name, e.email, e.phone, e.preferred_contact, e.campaign_title, e.source, e.received_utc, e.privacy_consent_utc, e.status, e.booking_id, e.first_response_utc, t.primary_intent, t.urgency, t.spam_state FROM %i e LEFT JOIN %i t ON t.company_id = e.company_id AND t.enquiry_id = e.id WHERE e.company_id = %d AND ( %s = '' OR e.status = %s ) AND ( %d = 1 OR t.spam_state IS NULL OR t.spam_state NOT IN ( 'held', 'confirmed' ) ) ORDER BY e.id DESC LIMIT %d OFFSET %d",
            $table, $triage, $company, $status, $status, $include_spam, $per_page, ( $page - 1 ) * $per_page
        ) );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { return self::unavailable(); }
        return self::with_totals( self::response( array_map( array( __CLASS__, 'enquiry_projection' ), $rows ) ), (int) $total, $pages );
    }

    public static function get_enquiry( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        $id = self::url_id( $request );
        if ( is_wp_error( $id ) ) { return $id; }
        $row = self::enquiry_row( $id );
        return is_wp_error( $row ) ? $row : self::response( self::enquiry_projection( $row, true ) );
    }

    /** Enquiry status change through TZSEM_Enquiry_Review::set_status() (company scope, transaction, audit). */
    public static function set_enquiry_status( $request ) {
        $bad = self::guard( $request, 'POST' );
        if ( $bad ) { return $bad; }
        if ( ! self::can_write( $request ) ) { return self::forbidden(); }
        $id  = self::url_id( $request );
        if ( is_wp_error( $id ) ) { return $id; }
        $row = self::enquiry_row( $id );
        if ( is_wp_error( $row ) ) { return $row; }
        if ( ! class_exists( 'TZSEM_Enquiry_Review' ) || ! is_callable( array( 'TZSEM_Enquiry_Review', 'set_status' ) ) ) { return self::unavailable(); }
        $before = (string) $row->status;
        $result = TZSEM_Enquiry_Review::set_status( $id, (string) $request->get_param( 'status' ), self::company() );
        if ( is_wp_error( $result ) ) { return $result; }
        $fresh = self::enquiry_row( $id );
        if ( is_wp_error( $fresh ) ) { return $fresh; }
        return self::response( array(
            'enquiry_id' => $id,
            'status'     => (string) $fresh->status,
            'changed'    => $before !== (string) $fresh->status,
            'enquiry'    => self::enquiry_projection( $fresh, true ),
        ) );
    }

    private static function enquiries_table() {
        $table = TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES );
        return is_string( $table ) ? $table : null;
    }

    private static function enquiry_row( $id ) {
        global $wpdb;
        $table = self::enquiries_table();
        $triage = TZSEM_Tables::name( TZSEM_Tables::ENQUIRY_TRIAGE );
        if ( null === $table || ! is_string( $triage ) ) { return self::unavailable(); }
        if ( $id < 1 ) { return self::not_found(); }
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT e.id, e.name, e.email, e.phone, e.preferred_contact, e.enquiry, e.campaign_title, e.source, e.received_utc, e.privacy_consent_utc, e.status, e.booking_id, e.first_response_utc, t.primary_intent, t.urgency, t.spam_state FROM %i e LEFT JOIN %i t ON t.company_id = e.company_id AND t.enquiry_id = e.id WHERE e.id = %d AND e.company_id = %d LIMIT 1',
            $table, $triage, $id, self::company()
        ) );
        if ( ! empty( $wpdb->last_error ) ) { return self::unavailable(); }
        return is_object( $row ) ? $row : self::not_found();
    }

    /** Staff-visible enquiry projection. The message is detail-only and consent is a boolean. */
    public static function enquiry_projection( $row, $with_message = false ) {
        $item = array(
            'id'                => (int) $row->id,
            'name'              => sanitize_text_field( (string) $row->name ),
            'email'             => sanitize_email( (string) $row->email ),
            'phone'             => sanitize_text_field( (string) $row->phone ),
            'preferred_contact' => sanitize_key( (string) $row->preferred_contact ),
            'campaign'          => sanitize_text_field( (string) $row->campaign_title ),
            'source'            => sanitize_key( (string) $row->source ),
            'status'            => sanitize_key( (string) $row->status ),
            'received_utc'      => (string) $row->received_utc,
            'privacy_consent'   => ! empty( $row->privacy_consent_utc ),
            'booking_id'        => (int) $row->booking_id,
            'first_response_utc' => null === $row->first_response_utc ? null : (string) $row->first_response_utc,
            'intent'            => sanitize_key( (string) $row->primary_intent ),
            'urgency'           => sanitize_key( (string) $row->urgency ),
            'spam'              => in_array( (string) $row->spam_state, array( 'held', 'confirmed' ), true ),
        );
        if ( $with_message ) { $item['enquiry'] = sanitize_textarea_field( (string) $row->enquiry ); }
        return $item;
    }

    /* ---------------------------------------------------------------
     * Customers
     * ------------------------------------------------------------- */

    public static function list_customers( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        global $wpdb;
        $table   = $wpdb->prefix . self::CUSTOMERS_TABLE;
        $company = self::company();
        $search  = trim( (string) $request->get_param( 'search' ) );
        $like    = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
        $total = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE company_id = %d AND ( %s = '' OR name LIKE %s OR email LIKE %s OR phone LIKE %s )",
            $table, $company, $like, $like, $like, $like
        ) );
        if ( null === $total || ! empty( $wpdb->last_error ) ) { return self::unavailable(); }
        list( $page, $per_page ) = self::page_args( $request );
        $pages = self::check_page( (int) $total, $page, $per_page );
        if ( is_wp_error( $pages ) ) { return $pages; }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, company_id, name, email, phone, created_at FROM %i WHERE company_id = %d AND ( %s = '' OR name LIKE %s OR email LIKE %s OR phone LIKE %s ) ORDER BY id DESC LIMIT %d OFFSET %d",
            $table, $company, $like, $like, $like, $like, $per_page, ( $page - 1 ) * $per_page
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { return self::unavailable(); }
        return self::with_totals( self::response( array_map( array( __CLASS__, 'customer_projection' ), $rows ) ), (int) $total, $pages );
    }

    public static function get_customer( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        require_once __DIR__ . '/class-tzsem-local-customers.php';
        $id = self::url_id( $request );
        if ( is_wp_error( $id ) ) { return $id; }
        $customer = TZSEM_Local_Customers::find( $id );
        if ( ! is_array( $customer ) || (int) ( $customer['company_id'] ?? 0 ) !== self::company() ) { return self::not_found(); }
        $out = self::customer_projection( $customer );
        $out['address'] = (string) ( $customer['address'] ?? '' );
        $out['notes']   = (string) ( $customer['notes'] ?? '' );
        $out['bookings'] = class_exists( 'TZSEM_API' ) ? TZSEM_API::bookings_for_customer( (int) $customer['id'] ) : array();
        return self::response( $out );
    }

    public static function customer_projection( $row ) {
        return array(
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'email'      => (string) $row['email'],
            'phone'      => (string) $row['phone'],
            'created_at' => (string) $row['created_at'],
        );
    }

    /* ---------------------------------------------------------------
     * Services, workers, locations, calendars
     * ------------------------------------------------------------- */

    public static function list_services( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        global $wpdb;
        require_once __DIR__ . '/class-tzsem-local-services.php';
        $out = array();
        $services = TZSEM_Local_Services::list( array( 'limit' => 200 ) );
        if ( ! empty( $wpdb->last_error ) ) { return self::unavailable(); }
        foreach ( $services as $row ) {
            $out[] = array(
                'id'               => (int) $row['id'],
                'name'             => sanitize_text_field( (string) $row['name'] ),
                'description'      => sanitize_textarea_field( (string) $row['description'] ),
                'price'            => (string) $row['price'],
                'duration_minutes' => (int) $row['duration_minutes'],
                'gst_applies'      => ! empty( $row['gst_applies'] ),
            );
        }
        return self::paged( $request, $out );
    }

    public static function list_workers( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        $catalog = self::catalog();
        if ( is_wp_error( $catalog ) ) { return $catalog; }
        $kind = (string) $request->get_param( 'kind' );
        $out  = array();
        foreach ( (array) $catalog['resources'] as $resource ) {
            if ( '' !== $kind && $resource['kind'] !== $kind ) { continue; }
            $out[] = $resource;
        }
        return self::with_totals( self::response( $out ), count( $out ), $out ? 1 : 0 );
    }

    public static function list_locations( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        if ( 'registry' === (string) $request->get_param( 'source' ) ) {
            require_once __DIR__ . '/class-tzsem-location-store.php';
            $stored = TZSEM_Location_Store::locations( self::company() );
            $out    = array_values( (array) ( $stored['locations'] ?? array() ) );
        } else {
            $catalog = self::catalog();
            if ( is_wp_error( $catalog ) ) { return $catalog; }
            $out = array_values( (array) $catalog['locations'] );
        }
        return self::with_totals( self::response( $out ), count( $out ), $out ? 1 : 0 );
    }

    public static function list_calendars( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        $names = TZSEM_Booking_View::calendar_names();
        if ( ! TZSEM_Booking_View::calendar_names_available() ) { return self::unavailable(); }
        ksort( $names, SORT_NUMERIC );
        $out = array();
        foreach ( $names as $id => $name ) { $out[] = array( 'id' => (int) $id, 'name' => sanitize_text_field( (string) $name ) ); }
        return self::paged( $request, $out );
    }

    public static function get_calendar( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        $id = self::url_id( $request );
        if ( is_wp_error( $id ) ) { return $id; }
        $names = TZSEM_Booking_View::calendar_names();
        if ( ! TZSEM_Booking_View::calendar_names_available() ) { return self::unavailable(); }
        if ( ! isset( $names[ $id ] ) ) { return self::not_found(); }
        return self::response( array( 'id' => $id, 'name' => sanitize_text_field( (string) $names[ $id ] ) ) );
    }

    /** Booked (occupied) slots from TZSEM_Bookings::booked_slots(). Free slots are worked out by the booking form. */
    public static function booked_slots( $request ) {
        $bad = self::guard( $request, 'GET' );
        if ( $bad ) { return $bad; }
        $calendar = self::url_id( $request );
        if ( is_wp_error( $calendar ) ) { return $calendar; }
        $date     = (string) $request->get_param( 'date' );
        $names    = TZSEM_Booking_View::calendar_names();
        if ( ! TZSEM_Booking_View::calendar_names_available() ) { return self::unavailable(); }
        if ( ! isset( $names[ $calendar ] ) ) { return self::not_found(); }
        try {
            $slots = TZSEM_Bookings::booked_slots( $calendar, $date );
            $count = count( TZSEM_Bookings::appointments_on( $calendar, $date ) );
        } catch ( RuntimeException $e ) {
            return self::unavailable();
        }
        return self::response( array(
            'calendar_id'         => $calendar,
            'date'                => $date,
            'booked_slots'        => array_values( $slots ),
            'active_appointments' => $count,
        ) );
    }

    private static function catalog() {
        if ( ! class_exists( 'TZSEM_Resource_Admin' ) ) { require_once __DIR__ . '/class-tzsem-resource-admin.php'; }
        $catalog = TZSEM_Resource_Admin::catalog();
        if ( is_wp_error( $catalog ) ) { return self::unavailable(); }
        return $catalog;
    }

    /* ---------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------- */

    private static function company() {
        return class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
    }

    /** Transport bounds, then the permission again inside the callback. Returns a WP_Error or null. */
    private static function guard( $request, $method, $index_only = false ) {
        // An internal rest_do_request() has no raw body (null); the REST server sets '' for an empty HTTP body.
        if ( is_object( $request ) && method_exists( $request, 'get_body' ) && null === $request->get_body() ) { $request->set_body( '' ); }
        if ( ! TZSEM_REST_Request_Guard::check( $request, $method, 4096, 12 ) ) {
            return self::error( 'tzsem_invalid_request', __( 'Invalid request.', 'titan-zero-scheduling-enquiries-manager' ), 400 );
        }
        if ( ! ( $index_only ? self::can_read( $request ) : self::can_data( $request ) ) ) { return self::forbidden(); }
        return null;
    }

    private static function page_args( $request ) {
        $page     = max( 1, (int) $request->get_param( 'page' ) );
        $per_page = min( self::MAX_PER_PAGE, max( 1, (int) $request->get_param( 'per_page' ) ) );
        return array( $page, $per_page );
    }

    /** Total pages, or a 400 when the page is past the end (as WordPress core's own collections answer). */
    private static function check_page( $total, $page, $per_page ) {
        $pages = max( 1, (int) ceil( $total / $per_page ) );
        if ( $page > $pages && $total > 0 ) {
            return self::error( 'rest_invalid_page_number', __( 'The page number is larger than the number of pages.', 'titan-zero-scheduling-enquiries-manager' ), 400 );
        }
        return $total > 0 ? $pages : 0;
    }

    /** Pages an in-memory list (booking filters run on decoded rows). */
    private static function paged( $request, array $items ) {
        list( $page, $per_page ) = self::page_args( $request );
        $total = count( $items );
        $pages = self::check_page( $total, $page, $per_page );
        if ( is_wp_error( $pages ) ) { return $pages; }
        return self::with_totals( self::response( array_slice( $items, ( $page - 1 ) * $per_page, $per_page ) ), $total, $pages );
    }

    private static function with_totals( $response, $total, $pages ) {
        $response->header( 'X-WP-Total', (string) (int) $total );
        $response->header( 'X-WP-TotalPages', (string) (int) $pages );
        return $response;
    }

    private static function response( $data ) {
        $response = new WP_REST_Response( $data, 200 );
        $response->header( 'Cache-Control', 'private, no-store' );
        $response->header( 'X-Content-Type-Options', 'nosniff' );
        return $response;
    }

    private static function error( $code, $text, $status ) {
        return new WP_Error( $code, $text, array( 'status' => $status ) );
    }

    private static function not_found() {
        return self::error( 'tzsem_not_found', __( 'Not found.', 'titan-zero-scheduling-enquiries-manager' ), 404 );
    }

    private static function forbidden() {
        return self::error( 'tzsem_forbidden', __( 'You are not allowed to do this.', 'titan-zero-scheduling-enquiries-manager' ), is_user_logged_in() ? 403 : 401 );
    }

    private static function unavailable() {
        return self::error( 'tzsem_unavailable', __( 'This information is not available right now.', 'titan-zero-scheduling-enquiries-manager' ), 503 );
    }
}

TZSEM_Local_REST_API::register();
