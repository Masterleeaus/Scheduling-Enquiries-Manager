<?php
/**
 * Owner-only paid AI workspace. Uses the existing signed site transport, not a local model or agent runner.
 * No customer records are loaded, no output is persisted, and no task is automatically performed here.
 * One opaque Team recovery reference per site/company/owner is stored before dispatch.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Internal opaque-reference storage. The options table's unique key is the claim authority. */
final class TZSEM_Team_Recovery_Store {
    private $db;
    public function __construct( $db ) { $this->db = $db; }

    public function read( $key ) {
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- concurrent reference must not use cached options.
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
        if ( ! is_string( $raw ) ) { return null; }
        $v = json_decode( $raw, true );
        if ( ! is_array( $v ) || ! is_string( $v['request_id'] ?? null ) || ! is_string( $v['run_id'] ?? null ) || ! is_string( $v['token'] ?? null ) ) { return null; }
        return $v;
    }

    public function claim( $key, array $record ) {
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional insert on unique option_name, never upsert.
        $n = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, wp_json_encode( $record ) ) );
        return 1 === $n;
    }

    public function complete( $key, array $observed, $run ) {
        $wpdb = $this->db;
        $next = $observed;
        $next['run_id'] = $run;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- exact-record compare-and-swap, no stale overwrite.
        $n = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", wp_json_encode( $next ), $key, wp_json_encode( $observed ) ) );
        return 1 === $n;
    }

    public function clear( $key, array $observed ) {
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- exact-record conditional deletion.
        $n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = %s", $key, wp_json_encode( $observed ) ) );
        return 1 === $n;
    }
}

final class TZSEM_Paid_AI_Workspace {
    const PAGE = 'tzsem-paid-ai-workspace';
    const NONCE = 'tzsem_paid_ai_workspace';
    const ROLES = array(
        'front-desk-enquiry-reception' => 'Enquiry reception',
        'front-desk-booking-coordinator' => 'Booking coordination',
        'front-desk-callback-follow-up' => 'Callback and follow-up',
        'front-desk-quote-intake' => 'Quote intake',
        'front-desk-supervisor' => 'Supervisor',
    );
    const STATES = array( 'queued', 'running', 'awaiting_approval', 'completed', 'failed', 'cancelled' );
    /** Most knowledge documents shown under one Assistant draft (#585). */
    const MAX_SOURCES = 5;

    public static function register() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 13 );
    }

    public static function menu() {
        add_submenu_page( 'tzsem', __( 'Assistant and Agent Teams', 'titan-zero-scheduling-enquiries-manager' ), __( 'Assistant and Agent Teams', 'titan-zero-scheduling-enquiries-manager' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
    }

    public static function can_manage() {
        return current_user_can( 'manage_options' ) && current_user_can( 'tz_sem_access' );
    }

    private static function id( $value ) {
        return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value );
    }

    private static function safe_text( $text ) {
        return is_string( $text ) && '' !== trim( $text ) && strlen( $text ) <= 1000 &&
            0 === preg_match( '~[\x00-\x1f\x7f<>@]|https?://|www\\.|\\+?\\d(?:[\\s().-]?\\d){7,}~iu', $text );
    }

    /**
     * Requires a locally current signed entitlement, current site binding and exact feature scopes.
     * Returns the first unmet requirement, so the owner sees an accurate reason after downgrade,
     * revocation, consent withdrawal or a lost grant. Only 'available' carries a context.
     */
    public static function availability( $feature ) {
        if ( ! self::can_manage() ) { return array( 'status' => 'no_permission', 'context' => null ); }
        if ( ! in_array( $feature, array( 'assistant.turn', 'agent.run' ), true ) ||
             ! class_exists( 'TZSEM_Local_Business' ) || ! class_exists( 'TZSEM_AI_Connector' ) ||
             ! class_exists( 'TZSEM_AI_Pairing' ) || ! class_exists( 'TZSEM_Central_Entitlements' ) ) {
            return array( 'status' => 'unsupported', 'context' => null );
        }
        $site = TZSEM_AI_Pairing::current_site_id();
        $s = TZSEM_AI_Connector::status();
        if ( '' === $site || $site !== ( $s['site_id'] ?? '' ) || empty( $s['enabled'] ) ) {
            return array( 'status' => 'not_connected', 'context' => null );
        }
        if ( empty( $s['consent'] ) ) { return array( 'status' => 'consent_required', 'context' => null ); }
        if ( $site !== get_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, '' ) ) {
            return array( 'status' => 'plan_unverified', 'context' => null );
        }
        $scopes = 'assistant.turn' === $feature ? array( 'faq.read', 'customer.read' ) : array( 'booking.read', 'booking.write', 'customer.read' );
        if ( array_diff( $scopes, (array) ( $s['scopes'] ?? array() ) ) ) { return array( 'status' => 'scope_missing', 'context' => null ); }
        $payload = get_option( TZSEM_AI_Services::OPTION, null );
        $plan = TZSEM_AI_Services::resolve( $payload, TZSEM_Local_Business::id() );
        // A saved site pin alone does not prove this cached paid plan came from the current signed pairing.
        // Keep the paid workspace hidden unless the read-only verifier accepts the exact current payload.
        $has_paid_service = ! empty( $plan['assistant'] ) || ! empty( $plan['agent_team'] );
        if ( $has_paid_service && ! TZSEM_Central_Entitlements::verified_paid_payload( $payload ) ) {
            return array( 'status' => 'plan_unverified', 'context' => null );
        }
        if ( empty( $plan[ 'assistant.turn' === $feature ? 'assistant' : 'agent_team' ] ) ) {
            // A stored signature pin identifies the site, not the freshness or state of its cached plan.
            $reason = (string) ( $plan['reason'] ?? '' );
            if ( in_array( $reason, array( 'no_entitlement', 'unsupported_schema', 'cache_expired' ), true ) ) {
                $status = 'plan_unverified';
            } elseif ( in_array( $reason, array( 'invalid_company', 'company_mismatch' ), true ) ) {
                $status = 'company_unresolved';
            } elseif ( 'paused_agents' === $reason ) {
                $status = 'agent.run' === $feature ? 'team_paused' : 'plan_inactive';
            } elseif ( in_array( $reason, array( 'active', 'no_known_entitlement' ), true ) ) {
                $status = 'plan_excludes';
            } else {
                $status = 'plan_inactive';
            }
            return array( 'status' => $status, 'context' => null );
        }
        $pair = TZSEM_Central_Tenant::resolve( $site, TZSEM_Central_Tenant::OPERATION_HOSTED );
        if ( empty( $pair['ok'] ) || ! self::id( $pair['company_uuid'] ?? null ) ) {
            return array( 'status' => 'company_unresolved', 'context' => null );
        }
        return array(
            'status' => 'available',
            'context' => array( 'site' => $site, 'company' => $pair['company_uuid'], 'user' => get_current_user_id() ),
        );
    }

    public static function context( $feature ) {
        return self::availability( $feature )['context'];
    }

    /** Plain owner-facing sentence for a status from availability(). Names no price and no secret. */
    public static function status_text( $feature, $status ) {
        $team = 'agent.run' === $feature;
        switch ( $status ) {
            case 'available':
                return $team ? __( 'Ready. Team grants in Titan Zero still apply to each run.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Site prerequisites met; Titan Zero must authorize each request.', 'titan-zero-scheduling-enquiries-manager' );
            case 'no_permission':
                return __( 'Site administrator access required.', 'titan-zero-scheduling-enquiries-manager' );
            case 'not_connected':
                return __( 'Not connected. This site is not paired with Titan Zero, or the pairing was turned off, ended or replaced. Pair again in Intelligence.', 'titan-zero-scheduling-enquiries-manager' );
            case 'consent_required':
                return __( 'Off. Hosted processing consent is not recorded for this site. Give consent in Intelligence.', 'titan-zero-scheduling-enquiries-manager' );
            case 'plan_unverified':
                return __( 'Off. There is no current signed capability from Titan Zero for this site. It may have expired, been withdrawn or not been checked yet. Check the plan in Intelligence.', 'titan-zero-scheduling-enquiries-manager' );
            case 'scope_missing':
                return __( 'Off. This site has not granted the data permissions this service needs. Grant them in Intelligence.', 'titan-zero-scheduling-enquiries-manager' );
            case 'team_paused':
                return __( 'Off. Agent Teams is paused. Review the pause in Titan Zero; Assistant access is checked separately.', 'titan-zero-scheduling-enquiries-manager' );
            case 'plan_inactive':
                return __( 'Off. The signed plan is not active for this service. Review the hosted plan in Intelligence.', 'titan-zero-scheduling-enquiries-manager' );
            case 'plan_excludes':
                return $team ? __( 'Not included. The current signed capability does not include Agent Teams.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Not included. The current signed capability does not include the Assistant.', 'titan-zero-scheduling-enquiries-manager' );
            case 'company_unresolved':
                return __( 'Off. The Titan Zero company for this site could not be confirmed. Check the pairing in Intelligence.', 'titan-zero-scheduling-enquiries-manager' );
            default:
                return __( 'Not available in this installation.', 'titan-zero-scheduling-enquiries-manager' );
        }
    }

    /**
     * One local link per relevant owner workflow, never a request or data transfer.
     * No customer names, record identifiers or search parameters are embedded in the URL.
     */
    public static function contextual_hosted_link( $surface ) {
        if ( ! self::can_manage() || ! in_array( $surface, array( 'quote_request', 'booking_followup' ), true ) ) { return ''; }
        $status = self::availability( 'assistant.turn' )['status'];
        if ( in_array( $status, array( 'unsupported', 'no_permission' ), true ) ) { return ''; }
        $url = admin_url( 'admin.php?page=tzsem-ai-services#tzsem-hosted-levels' );
        if ( 'available' === $status ) {
            // The paid workspace handles native navigation; this page does not transfer the local record.
            $url = admin_url( 'admin.php?page=' . self::PAGE );
            $label = 'quote_request' === $surface ? __( 'Open hosted quote assistance', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Open hosted booking follow-up', 'titan-zero-scheduling-enquiries-manager' );
            $description = __( 'Review the optional native workflow in your connected company. This link does not send local records.', 'titan-zero-scheduling-enquiries-manager' );
        } elseif ( 'plan_excludes' === $status ) {
            $label = __( 'Review hosted capability levels', 'titan-zero-scheduling-enquiries-manager' );
            $description = 'quote_request' === $surface ? __( 'Local quote requests remain free. Native quote creation and sending require a verified Titan Zero capability.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Local booking management stays free. Native job and invoice follow-up is optional.', 'titan-zero-scheduling-enquiries-manager' );
        } elseif ( 'not_connected' === $status && '' === (string) get_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, '' ) ) {
            $label = __( 'Review hosted connection and capability information', 'titan-zero-scheduling-enquiries-manager' );
            $description = __( 'No subscription or account is required for local bookings and enquiries.', 'titan-zero-scheduling-enquiries-manager' );
        } else {
            $label = __( 'Review hosted service status in Intelligence', 'titan-zero-scheduling-enquiries-manager' );
            $description = self::status_text( 'assistant.turn', $status );
            $url = admin_url( 'admin.php?page=tzsem-ai-services#tzsem-intelligence-connection' );
        }
        return '<p class="tzsem-contextual-hosted-link">' . esc_html( $description ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
    }

    /** Fixed schema, no caller-supplied company, plan, permissions or tool. The UUID is the logical request id. */
    public static function submit( $operation, $request_id, $text = '', $role = '', $run_id = '' ) {
        $feature = 'draft' === $operation ? 'assistant.turn' : 'agent.run';
        $before = self::context( $feature );
        if ( null === $before ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        if ( 'draft' === $operation && self::id( $request_id ) && self::safe_text( $text ) ) {
            $payload = array( 'operation' => 'draft', 'request_id' => $request_id, 'text' => trim( $text ) );
        } elseif ( 'start' === $operation && self::id( $request_id ) && self::safe_text( $text ) && is_string( $role ) && isset( self::ROLES[ $role ] ) ) {
            $payload = array( 'operation' => 'start', 'request_id' => $request_id, 'role' => $role, 'text' => trim( $text ) );
        } elseif ( 'status' === $operation && self::id( $run_id ) ) {
            $payload = array( 'operation' => 'status', 'run_id' => $run_id );
        } elseif ( 'lookup' === $operation && self::id( $request_id ) ) {
            $payload = array( 'operation' => 'status', 'request_id' => $request_id );
        } else {
            return array( 'ok' => false, 'status' => 'invalid_request' );
        }
        try {
            $reply = TZSEM_AI_Connector::request( $feature, $payload );
            if ( empty( $reply['ok'] ) || $before !== self::context( $feature ) ) {
                return array( 'ok' => false, 'status' => 'not_available' );
            }
            $data = $reply['data'] ?? array();
            if ( ! is_array( $data ) || ! self::id( $data['run_id'] ?? null ) ) { return array( 'ok' => false, 'status' => 'invalid_response' ); }
            if ( 'draft' === $operation && 'draft' === ( $data['kind'] ?? '' ) && is_string( $data['text'] ?? null ) &&
                 '' !== trim( $data['text'] ) && strlen( $data['text'] ) <= 4000 ) {
                $sources = self::sources( $data );
                if ( null === $sources ) { return array( 'ok' => false, 'status' => 'invalid_response' ); }
                return array( 'ok' => true, 'kind' => 'draft', 'text' => $data['text'], 'run_id' => $data['run_id'], 'sources' => $sources );
            }
            if ( 'draft' !== $operation && 'run' === ( $data['kind'] ?? '' ) && in_array( $data['state'] ?? '', self::STATES, true ) &&
                 ( 'status' !== $operation || $run_id === $data['run_id'] ) ) {
                return array( 'ok' => true, 'kind' => 'run', 'state' => $data['state'], 'run_id' => $data['run_id'] );
            }
        } catch ( Throwable $e ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        return array( 'ok' => false, 'status' => 'invalid_response' );
    }

    /**
     * Knowledge documents a draft was based on (#585). Optional: a reply without the key has no sources.
     * When present, the list must be non-empty and every entry valid, or the whole reply is refused, so an
     * answer never claims documents it cannot name. Only a short id and a plain title are kept: no address,
     * markup or document text from the server reaches the page. Returns null when the list is malformed.
     */
    private static function sources( array $data ) {
        if ( ! array_key_exists( 'sources', $data ) ) { return array(); }
        $list = $data['sources'];
        if ( ! is_array( $list ) || array() === $list || count( $list ) > self::MAX_SOURCES || array_values( $list ) !== $list ) { return null; }
        $out = array();
        foreach ( $list as $item ) {
            if ( ! is_array( $item ) || 2 !== count( $item ) || ! array_key_exists( 'id', $item ) || ! array_key_exists( 'title', $item ) ) { return null; }
            $id = $item['id'];
            $title = $item['title'];
            if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9._-]{0,63}$/D', $id ) ||
                 ! is_string( $title ) || '' === trim( $title ) || strlen( $title ) > 120 ||
                 0 !== preg_match( '~[\x00-\x1f\x7f<>]|https?://|www\.~iu', $title ) || isset( $out[ $id ] ) ) { return null; }
            $out[ $id ] = trim( $title );
        }
        return $out;
    }

    /** WordPress options are site-local. Hash the verified pairing and current owner, not posted IDs. */
    private static function recovery_key( array $context ) {
        return 'tzsem_team_recovery_' . hash( 'sha256', $context['site'] . '|' . $context['company'] . '|' . (int) $context['user'] );
    }

    private static function recovery_store() {
        global $wpdb;
        return new TZSEM_Team_Recovery_Store( $wpdb );
    }

    public static function recent_team_request() {
        $context = self::context( 'agent.run' );
        if ( null === $context ) { return null; }
        $value = self::recovery_store()->read( self::recovery_key( $context ) );
        if ( ! is_array( $value ) || ! self::id( $value['request_id'] ?? null ) ||
             ! is_string( $value['token'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $value['token'] ) ) { return null; }
        $run = $value['run_id'] ?? '';
        if ( '' !== $run && ! self::id( $run ) ) { return null; }
        return $value;
    }

    /** Persist the original reference using a conditional insert, never an upsert or retry. */
    public static function start_tracked( $request_id, $text, $role ) {
        $context = self::context( 'agent.run' );
        if ( null === $context ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        if ( ! self::id( $request_id ) || ! self::safe_text( $text ) || ! is_string( $role ) || ! isset( self::ROLES[ $role ] ) ) {
            return array( 'ok' => false, 'status' => 'invalid_request' );
        }
        $key = self::recovery_key( $context );
        $record = array( 'request_id' => $request_id, 'run_id' => '', 'token' => bin2hex( random_bytes( 16 ) ) );
        if ( ! self::recovery_store()->claim( $key, $record ) ) {
            return array( 'ok' => false, 'status' => 'recovery_required' );
        }
        if ( $context !== self::context( 'agent.run' ) ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        $result = self::submit( 'start', $request_id, $text, $role );
        self::remember_run( $context, $record, $result );
        return $result;
    }

    private static function remember_run( array $context, $observed, array $result ) {
        if ( ! is_array( $observed ) || empty( $result['ok'] ) || 'run' !== ( $result['kind'] ?? '' ) ||
             ! self::id( $result['run_id'] ?? null ) || $context !== self::context( 'agent.run' ) ) { return; }
        self::recovery_store()->complete( self::recovery_key( $context ), $observed, $result['run_id'] );
    }

    public static function lookup_tracked( $request_id ) {
        $context = self::context( 'agent.run' );
        if ( null === $context ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        $observed = self::recent_team_request();
        $result = self::submit( 'lookup', $request_id );
        if ( null !== $observed && $request_id === $observed['request_id'] ) {
            self::remember_run( $context, $observed, $result );
        }
        return $result;
    }

    /** Explicit acknowledgement only. The form token pins the exact local generation. */
    public static function clear_recovery( $request_id, $token ) {
        $context = self::context( 'agent.run' );
        $recent = self::recent_team_request();
        if ( null === $context || null === $recent || $request_id !== $recent['request_id'] ||
             ! is_string( $token ) || ! hash_equals( $recent['token'], $token ) ) { return false; }
        return self::recovery_store()->clear( self::recovery_key( $context ), $recent );
    }

    /**
     * One honest line per unavailable service, shared when both have the same reason.
     * Losing access here never cancels hosted work, so the owner is told where to review it.
     */
    private static function render_availability( $assistant_status, $team_status ) {
        $lines = array();
        if ( 'available' !== $assistant_status && $assistant_status === $team_status ) {
            $lines[] = __( 'Assistant and Agent Teams:', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . ( 'plan_excludes' === $team_status
                ? __( 'Not included. The current signed capability does not include the Assistant or Agent Teams.', 'titan-zero-scheduling-enquiries-manager' )
                : self::status_text( 'agent.run', $team_status ) );
        } else {
            if ( 'available' !== $assistant_status ) { $lines[] = __( 'Assistant:', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . self::status_text( 'assistant.turn', $assistant_status ); }
            if ( 'available' !== $team_status ) { $lines[] = __( 'Agent Teams:', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . self::status_text( 'agent.run', $team_status ); }
        }
        foreach ( $lines as $line ) {
            echo '<p class="notice notice-info tzsem-ai-availability">' . esc_html( $line ) . '</p>';
        }
        if ( self::can_manage() && in_array( 'plan_excludes', array( $assistant_status, $team_status ), true ) ) {
            echo '<p><a class="button button-secondary" href="' . esc_url( admin_url( 'admin.php?page=tzsem-ai-services#tzsem-hosted-levels' ) ) . '">' . esc_html__( 'Review hosted capability levels', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
        }
        if ( 'available' !== $team_status && 'no_permission' !== $team_status ) {
            echo '<p>' . esc_html__( 'Turning a service off on this site does not cancel Team work already started. Review, pause or stop earlier runs in Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }
    }

    public static function render() {
        if ( ! self::can_manage() ) { wp_die( esc_html__( 'You cannot access paid AI services.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        $result = null;
        $operation = '';
        $request_id = '';
        if ( isset( $_POST['tzsem_paid_operation'] ) ) {
            check_admin_referer( self::NONCE );
            $post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
            $operation = is_string( $post['tzsem_paid_operation'] ?? null ) ? sanitize_key( $post['tzsem_paid_operation'] ) : '';
            $request_id = is_string( $post['request_id'] ?? null ) ? $post['request_id'] : '';
            if ( 'start' === $operation ) {
                $result = self::start_tracked( $request_id, $post['text'] ?? '', $post['role'] ?? '' );
            } elseif ( 'lookup' === $operation ) {
                $result = self::lookup_tracked( $request_id );
            } elseif ( 'clear_recovery' === $operation ) {
                $result = '1' === ( $post['confirm_clear'] ?? null ) && self::clear_recovery( $request_id, $post['recovery_token'] ?? '' ) ? null : array( 'ok' => false, 'status' => 'not_available' );
            } else {
                $result = self::submit( $operation, $request_id, $post['text'] ?? '', $post['role'] ?? '', $post['run_id'] ?? '' );
            }
        }
        $assistant_status = self::availability( 'assistant.turn' )['status'];
        $team_status = self::availability( 'agent.run' )['status'];
        $assistant = 'available' === $assistant_status;
        $team = 'available' === $team_status;
        echo '<div class="wrap"><h1>' . esc_html__( 'Assistant and Agent Teams', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
        echo '<p>' . esc_html__( 'Work is processed by Titan Zero only when its hosted runtime and site permissions are enabled. A paid plan alone does not activate the service. No local booking or customer action is performed from this screen.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        if ( is_array( $result ) ) {
            if ( empty( $result['ok'] ) ) {
                echo '<p class="notice notice-warning">' . esc_html__( 'No confirmed result. Check your plan, consent and Titan Zero availability. Do not repeat a Team start after an uncertain outcome.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            } elseif ( 'draft' === $result['kind'] ) {
                echo '<h2>' . esc_html__( 'Draft for review', 'titan-zero-scheduling-enquiries-manager' ) . '</h2><pre style="white-space:pre-wrap">' . esc_html( $result['text'] ) . '</pre>';
                if ( ! empty( $result['sources'] ) ) {
                    echo '<p class="tzsem-ai-sources">' . esc_html__( 'Based on:', 'titan-zero-scheduling-enquiries-manager' ) . '</p><ul>';
                    foreach ( $result['sources'] as $title ) { echo '<li>' . esc_html( $title ) . '</li>'; }
                    echo '</ul>';
                } else {
                    echo '<p class="tzsem-ai-sources">' . esc_html__( 'No knowledge documents were named for this draft. Check it against your own information before using it.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                }
            } else {
                echo '<p>' . esc_html__( 'Run ID:', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( $result['run_id'] ) . '</code> &middot; ' . esc_html( $result['state'] ) . '</p>';
            }
        }
        $url = add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) );
        self::render_availability( $assistant_status, $team_status );
        // A tracked Team POST cannot start again on refresh; new starts require explicit acknowledgement of the prior reference.
        if ( $assistant || $team ) {
            echo '<p>' . esc_html__( 'Use general business instructions only. Do not include customer names, contact details, addresses, payment information or private records.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }
        if ( $assistant ) {
            echo '<h2>' . esc_html__( 'Reactive Assistant', 'titan-zero-scheduling-enquiries-manager' ) . '</h2><form method="post" action="' . esc_url( $url ) . '">';
            wp_nonce_field( self::NONCE );
            echo '<input type="hidden" name="request_id" value="' . esc_attr( wp_generate_uuid4() ) . '"><label>' . esc_html__( 'Draft request', 'titan-zero-scheduling-enquiries-manager' ) . '<br><textarea name="text" maxlength="1000" rows="4" class="large-text" required></textarea></label><p><button class="button button-primary" name="tzsem_paid_operation" value="draft">' . esc_html__( 'Request draft', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
        }
        if ( $team ) {
            echo '<h2>' . esc_html__( 'Agent Teams', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
            echo '<p>' . esc_html__( 'Start requests require the hosted team grant. Manage schedules, approvals and pause or stop in Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            $recent = self::recent_team_request();
            if ( null !== $recent ) {
                echo '<p>' . esc_html__( 'Saved recovery request ID:', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( $recent['request_id'] ) . '</code></p>';
                if ( '' !== $recent['run_id'] ) {
                    echo '<p>' . esc_html__( 'Last confirmed run ID:', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( $recent['run_id'] ) . '</code></p>';
                }
                echo '<p>' . esc_html__( 'Check the existing request or run before starting another. Clearing this reference does not cancel work in Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo '<form method="post" action="' . esc_url( $url ) . '">';
                wp_nonce_field( self::NONCE );
                echo '<input type="hidden" name="request_id" value="' . esc_attr( $recent['request_id'] ) . '"><input type="hidden" name="recovery_token" value="' . esc_attr( $recent['token'] ) . '"><p><label><input type="checkbox" name="confirm_clear" value="1" required> ' . esc_html__( 'I have checked the existing request and understand clearing this reference does not cancel it.', 'titan-zero-scheduling-enquiries-manager' ) . '</label></p><button class="button" name="tzsem_paid_operation" value="clear_recovery">' . esc_html__( 'Clear recovery reference', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
            } else {
            echo '<form method="post" action="' . esc_url( $url ) . '">';
            wp_nonce_field( self::NONCE );
            echo '<input type="hidden" name="request_id" value="' . esc_attr( wp_generate_uuid4() ) . '"><label>' . esc_html__( 'Role', 'titan-zero-scheduling-enquiries-manager' ) . ' <select name="role">';
            foreach ( self::ROLES as $id => $label ) { echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</option>'; }
            echo '</select></label><p><label>' . esc_html__( 'General internal task', 'titan-zero-scheduling-enquiries-manager' ) . '<br><textarea name="text" maxlength="1000" rows="4" class="large-text" required></textarea></label></p><button class="button button-primary" name="tzsem_paid_operation" value="start">' . esc_html__( 'Request team run', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
            }
            echo '<form method="post" action="' . esc_url( $url ) . '">';
            wp_nonce_field( self::NONCE );
            echo '<p><label>' . esc_html__( 'Run ID', 'titan-zero-scheduling-enquiries-manager' ) . ' <input name="run_id" maxlength="36" value="' . esc_attr( is_array( $result ) && 'run' === ( $result['kind'] ?? '' ) ? $result['run_id'] : ( $recent['run_id'] ?? '' ) ) . '" required></label> <button class="button" name="tzsem_paid_operation" value="status">' . esc_html__( 'Check run status', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            echo '<form method="post" action="' . esc_url( $url ) . '">';
            wp_nonce_field( self::NONCE );
            echo '<p><label>' . esc_html__( 'Original request ID (if no run ID was received)', 'titan-zero-scheduling-enquiries-manager' ) . ' <input name="request_id" maxlength="36" value="' . esc_attr( $recent['request_id'] ?? ( in_array( $operation, array( 'start', 'lookup' ), true ) && self::id( $request_id ) ? $request_id : '' ) ) . '" required></label> <button class="button" name="tzsem_paid_operation" value="lookup">' . esc_html__( 'Find existing run', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
        }
        if ( $assistant || $team ) {
            echo '<p>' . esc_html__( 'For connected booking follow-up, sign in to Titan Zero and review the booking under your company. No customer details are included in this link.', 'titan-zero-scheduling-enquiries-manager' ) . ' <a href="' . esc_url( 'https://titanzero.pro/app/bookings' ) . '" rel="noreferrer">' . esc_html__( 'Open native bookings', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
        }
        echo '<p><a href="' . esc_url( 'https://titanzero.pro' ) . '">' . esc_html__( 'Open Titan Zero', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p></div>';
    }
}
