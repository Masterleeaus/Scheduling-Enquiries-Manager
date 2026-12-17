<?php
/**
 * Owner-only paid AI workspace. Uses the existing signed site transport, not a local model or agent runner.
 * No customer records are loaded, no output is persisted, and no task is automatically performed here.
 * One opaque Team recovery reference per site/company/owner is stored before dispatch.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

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

    /** Requires a locally current signed entitlement, current site binding and exact feature scopes. */
    public static function context( $feature ) {
        if ( ! self::can_manage() || ! in_array( $feature, array( 'assistant.turn', 'agent.run' ), true ) ||
             ! class_exists( 'TZSEM_Local_Business' ) || ! class_exists( 'TZSEM_AI_Connector' ) ||
             ! class_exists( 'TZSEM_AI_Pairing' ) || ! class_exists( 'TZSEM_Central_Entitlements' ) ) { return null; }
        $site = TZSEM_AI_Pairing::current_site_id();
        $s = TZSEM_AI_Connector::status();
        if ( '' === $site || $site !== ( $s['site_id'] ?? '' ) || empty( $s['enabled'] ) || empty( $s['consent'] ) ||
             $site !== get_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, '' ) ) { return null; }
        $scopes = 'assistant.turn' === $feature ? array( 'faq.read', 'customer.read' ) : array( 'booking.read', 'booking.write', 'customer.read' );
        if ( array_diff( $scopes, (array) ( $s['scopes'] ?? array() ) ) ) { return null; }
        $plan = TZSEM_AI_Services::resolve( get_option( TZSEM_AI_Services::OPTION, null ), TZSEM_Local_Business::id() );
        if ( empty( $plan[ 'assistant.turn' === $feature ? 'assistant' : 'agent_team' ] ) ) { return null; }
        $pair = TZSEM_Central_Tenant::resolve( $site, TZSEM_Central_Tenant::OPERATION_HOSTED );
        if ( empty( $pair['ok'] ) || ! self::id( $pair['company_uuid'] ?? null ) ) { return null; }
        return array( 'site' => $site, 'company' => $pair['company_uuid'], 'user' => get_current_user_id() );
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
                return array( 'ok' => true, 'kind' => 'draft', 'text' => $data['text'], 'run_id' => $data['run_id'] );
            }
            if ( 'draft' !== $operation && 'run' === ( $data['kind'] ?? '' ) && in_array( $data['state'] ?? '', self::STATES, true ) &&
                 ( 'status' !== $operation || $run_id === $data['run_id'] ) ) {
                return array( 'ok' => true, 'kind' => 'run', 'state' => $data['state'], 'run_id' => $data['run_id'] );
            }
        } catch ( Throwable $e ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        return array( 'ok' => false, 'status' => 'invalid_response' );
    }

    /** WordPress options are site-local. Hash the verified pairing and current owner, not posted IDs. */
    private static function recovery_key( array $context ) {
        return 'tzsem_team_recovery_' . hash( 'sha256', $context['site'] . '|' . $context['company'] . '|' . (int) $context['user'] );
    }

    public static function recent_team_request() {
        $context = self::context( 'agent.run' );
        if ( null === $context ) { return null; }
        $value = get_option( self::recovery_key( $context ), null );
        if ( ! is_array( $value ) || ! self::id( $value['request_id'] ?? null ) ) { return null; }
        $run = $value['run_id'] ?? '';
        return array( 'request_id' => $value['request_id'], 'run_id' => self::id( $run ) ? $run : '' );
    }

    /** Persist the original reference before transport. add_option is an atomic first-claim, not a retry. */
    public static function start_tracked( $request_id, $text, $role ) {
        $context = self::context( 'agent.run' );
        if ( null === $context ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        if ( ! self::id( $request_id ) || ! self::safe_text( $text ) || ! is_string( $role ) || ! isset( self::ROLES[ $role ] ) ) {
            return array( 'ok' => false, 'status' => 'invalid_request' );
        }
        $key = self::recovery_key( $context );
        if ( ! add_option( $key, array( 'request_id' => $request_id, 'run_id' => '' ), '', false ) ) {
            return array( 'ok' => false, 'status' => 'recovery_required' );
        }
        if ( $context !== self::context( 'agent.run' ) ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        $result = self::submit( 'start', $request_id, $text, $role );
        self::remember_run( $context, $request_id, $result );
        return $result;
    }

    private static function remember_run( array $context, $request_id, array $result ) {
        if ( empty( $result['ok'] ) || 'run' !== ( $result['kind'] ?? '' ) || ! self::id( $result['run_id'] ?? null ) ||
             $context !== self::context( 'agent.run' ) ) { return; }
        $recent = self::recent_team_request();
        if ( null !== $recent && $request_id === $recent['request_id'] ) {
            update_option( self::recovery_key( $context ), array( 'request_id' => $request_id, 'run_id' => $result['run_id'] ), false );
        }
    }

    public static function lookup_tracked( $request_id ) {
        $context = self::context( 'agent.run' );
        if ( null === $context ) { return array( 'ok' => false, 'status' => 'not_available' ); }
        $result = self::submit( 'lookup', $request_id );
        self::remember_run( $context, $request_id, $result );
        return $result;
    }

    /** Explicit acknowledgement only. This cannot cancel or delete a Supercharged run. */
    public static function clear_recovery( $request_id ) {
        $context = self::context( 'agent.run' );
        $recent = self::recent_team_request();
        if ( null === $context || null === $recent || $request_id !== $recent['request_id'] ) { return false; }
        return delete_option( self::recovery_key( $context ) );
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
                $result = '1' === ( $post['confirm_clear'] ?? null ) && self::clear_recovery( $request_id ) ? null : array( 'ok' => false, 'status' => 'not_available' );
            } else {
                $result = self::submit( $operation, $request_id, $post['text'] ?? '', $post['role'] ?? '', $post['run_id'] ?? '' );
            }
        }
        $assistant = null !== self::context( 'assistant.turn' );
        $team = null !== self::context( 'agent.run' );
        echo '<div class="wrap"><h1>' . esc_html__( 'Assistant and Agent Teams', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
        echo '<p>' . esc_html__( 'Work is processed by Supercharged only when its hosted runtime and site permissions are enabled. A paid plan alone does not activate the service. No local booking or customer action is performed from this screen.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        if ( is_array( $result ) ) {
            if ( empty( $result['ok'] ) ) {
                echo '<p class="notice notice-warning">' . esc_html__( 'No confirmed result. Check your plan, consent and Supercharged availability. Do not repeat a Team start after an uncertain outcome.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            } elseif ( 'draft' === $result['kind'] ) {
                echo '<h2>' . esc_html__( 'Draft for review', 'titan-zero-scheduling-enquiries-manager' ) . '</h2><pre style="white-space:pre-wrap">' . esc_html( $result['text'] ) . '</pre>';
            } else {
                echo '<p>' . esc_html__( 'Run ID:', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( $result['run_id'] ) . '</code> &middot; ' . esc_html( $result['state'] ) . '</p>';
            }
        }
        $url = add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) );
        if ( ! $assistant && ! $team ) {
            echo '<p>' . esc_html__( 'Connect Supercharged, check the signed plan and grant the required scopes in AI Services.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }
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
            echo '<p>' . esc_html__( 'Start requests require the hosted team grant. Manage schedules, approvals and pause or stop in Supercharged.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            $recent = self::recent_team_request();
            if ( null !== $recent ) {
                echo '<p>' . esc_html__( 'Saved recovery request ID:', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( $recent['request_id'] ) . '</code></p>';
                if ( '' !== $recent['run_id'] ) {
                    echo '<p>' . esc_html__( 'Last confirmed run ID:', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( $recent['run_id'] ) . '</code></p>';
                }
                echo '<p>' . esc_html__( 'Check the existing request or run before starting another. Clearing this reference does not cancel work in Supercharged.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo '<form method="post" action="' . esc_url( $url ) . '">';
                wp_nonce_field( self::NONCE );
                echo '<input type="hidden" name="request_id" value="' . esc_attr( $recent['request_id'] ) . '"><p><label><input type="checkbox" name="confirm_clear" value="1" required> ' . esc_html__( 'I have checked the existing request and understand clearing this reference does not cancel it.', 'titan-zero-scheduling-enquiries-manager' ) . '</label></p><button class="button" name="tzsem_paid_operation" value="clear_recovery">' . esc_html__( 'Clear recovery reference', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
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
        echo '<p><a href="' . esc_url( 'https://titanzero.pro' ) . '">' . esc_html__( 'Open Supercharged', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p></div>';
    }
}
