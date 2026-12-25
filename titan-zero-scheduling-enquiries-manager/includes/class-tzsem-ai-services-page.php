<?php
/**
 * AI Services admin view inside the one installed plugin (Free / Assistant / Agent Team).
 *
 * Shows status, the descriptor comparison, the local downgrade and the hosted connector controls:
 * consent (grant and revoke), event retention and the redacted event log (#4, #261).
 * It does not take payment or card details, and rendering makes no network calls.
 * Connect: the administrator enters the single-use pairing code shown by the hosted service (issue #347); the
 * exchange is handled by TZSEM_AI_Pairing, which sends a request only when the pairing endpoint is configured.
 * Disconnect removes the secret, endpoint and consent (nonce and capability checked). The secret is never shown.
 * The "Connect account" control (hosted account pairing, #46) stays disabled until that verified pairing is live.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-ai-services.php';
require_once __DIR__ . '/class-tzsem-ai-connector.php';
require_once __DIR__ . '/class-tzsem-central-tenant.php';
require_once __DIR__ . '/class-tzsem-ai-pairing.php';
require_once __DIR__ . '/class-tzsem-central-entitlements.php';
require_once __DIR__ . '/class-tzsem-paid-ai-workspace.php';
require_once __DIR__ . '/class-tzsem-plan-summary.php';

final class TZSEM_AI_Services_Page {
    const SLUG   = 'tzsem-ai-services';
    const ACTION = 'tzsem_ai_services_local_downgrade';
    const NONCE  = 'tzsem_ai_services_local_downgrade';

    const ACTION_CONSENT    = 'tzsem_ai_connector_consent';
    const ACTION_REVOKE     = 'tzsem_ai_connector_revoke';
    const ACTION_RETENTION  = 'tzsem_ai_connector_retention';
    const ACTION_CLEAR      = 'tzsem_ai_connector_clear_events';
    const ACTION_CONNECT    = 'tzsem_ai_connector_connect';
    const ACTION_DISCONNECT = 'tzsem_ai_connector_disconnect';
    const ACTION_CHECK_PLAN = 'tzsem_central_check_plan';
    const CONNECTOR_NONCE   = 'tzsem_ai_connector_admin';

    public static function register() {
        TZSEM_Paid_AI_Workspace::register();
        add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 12 );
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_local_downgrade' ) );
        add_action( 'admin_post_' . self::ACTION_CONSENT, array( __CLASS__, 'handle_consent' ) );
        add_action( 'admin_post_' . self::ACTION_REVOKE, array( __CLASS__, 'handle_revoke' ) );
        add_action( 'admin_post_' . self::ACTION_RETENTION, array( __CLASS__, 'handle_retention' ) );
        add_action( 'admin_post_' . self::ACTION_CLEAR, array( __CLASS__, 'handle_clear_events' ) );
        add_action( 'admin_post_' . self::ACTION_CONNECT, array( __CLASS__, 'handle_connect' ) );
        add_action( 'admin_post_' . self::ACTION_DISCONNECT, array( __CLASS__, 'handle_disconnect' ) );
        add_action( 'admin_post_' . self::ACTION_CHECK_PLAN, array( __CLASS__, 'handle_check_plan' ) );
    }

    public static function add_page() {
        add_submenu_page(
            'tzsem',
            __( 'Intelligence', 'titan-zero-scheduling-enquiries-manager' ),
            __( 'Intelligence', 'titan-zero-scheduling-enquiries-manager' ),
            'tz_sem_access',
            self::SLUG,
            array( __CLASS__, 'render' )
        );
    }

    /** Forget the cached hosted entitlement on this site. Local data and features are untouched. */
    public static function handle_local_downgrade() {
        self::guard_connector_request( self::NONCE );
        if ( ! TZSEM_AI_Connector::local_downgrade() ) { self::redirect_notice( 'binding_busy' ); }
        wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tzsem_ai' => 'local_free' ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /** Records consent for the scopes the administrator ticked. Nothing is granted by default. */
    public static function handle_consent() {
        self::guard_connector_request();
        $raw    = isset( $_POST['scopes'] ) && is_array( $_POST['scopes'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['scopes'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $scopes = self::normalise_scopes( $raw, self::allowed_scopes() );
        if ( array() === $scopes ) {
            self::redirect_notice( 'consent_none' );
        }
        if ( ! TZSEM_AI_Connector::grant_consent( $scopes, '1' === self::post_string( 'answer_box_fallback' ) ) ) { self::redirect_notice( 'binding_busy' ); }
        self::redirect_notice( 'consent_saved' );
    }

    /** Immediate revocation. The connector makes no transport call after this. */
    public static function handle_revoke() {
        self::guard_connector_request();
        if ( ! TZSEM_AI_Connector::revoke_consent() ) { self::redirect_notice( 'binding_busy' ); }
        self::redirect_notice( 'consent_revoked' );
    }

    /**
     * Connect hosted account (issue #347): the admin enters the single-use pairing code shown by Titan Zero.
     * TZSEM_AI_Pairing exchanges it over https for a signed central-pairing/1 assertion. The per-site secret comes from the secret store. The code is read once, passed on and
     * dropped; it is never echoed, logged or stored. Consent is revoked by a successful pairing, so data is
     * never sent to a new endpoint on old consent.
     */
    public static function handle_connect() {
        self::guard_connector_request();
        // Only two fields are read: the code and the owner's company switch tick. A company, site or tenant value
        // posted with the form is never read: the company comes from Central's signed answer, the site from this site.
        $code   = self::post_string( 'pairing_code' );
        $switch = '1' === self::post_string( 'switch_company' );
        $result = TZSEM_AI_Pairing::pair( $code, $switch );
        $code   = '';
        $status = isset( $result['status'] ) ? (string) $result['status'] : '';
        $reason = isset( $result['reason'] ) ? (string) $result['reason'] : '';
        self::redirect_notice( self::pairing_notice( $status, $reason ) );
    }

    /**
     * Maps a TZSEM_AI_Pairing status to the notice code shown on the screen. Unknown statuses read as a generic
     * invalid connection, so no raw status value reaches the owner.
     *
     * @param string $status Status from TZSEM_AI_Pairing::pair().
     * @param string $reason Reason from TZSEM_AI_Pairing::pair(); reassign marks a company switch.
     * @return string Notice code.
     */
    public static function pairing_notice( $status, $reason = '' ) {
        if ( 'paired' === (string) $status && 'reassign' === (string) $reason ) {
            return 'connect_switched';
        }
        $map = array(
            'company_switch_required' => 'pair_switch',
            'paired'         => 'connect_saved',
            'pairing_off'    => 'pair_off',
            'busy'           => 'pair_offline',
            'offline'        => 'pair_offline',
            'secret_missing' => 'pair_not_provisioned',
            'rejected'       => 'pair_rejected',
            'company_change_required' => 'pair_company',
            'rate_limited'   => 'pair_busy',
            'unavailable'    => 'pair_unavailable',
            'site_invalid'   => 'pair_site_invalid',
        );
        return isset( $map[ (string) $status ] ) ? $map[ (string) $status ] : 'connect_invalid';
    }

    /** Asks Titan Central for this site's plan now (GET /api/tzfd/entitlements). Nonce and capability checked. */
    public static function handle_check_plan() {
        // Checking a plan contacts Titan Zero and may change the local signed tier.
        // Restrict this specific operation to the site administrator, not staff.
        if ( ! TZSEM_Paid_AI_Workspace::can_manage() ) {
            wp_die( esc_html__( 'Site administrator access is required to check the plan.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false ) ) {
            wp_die( esc_html__( 'Submit the plan check form.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        // Read the nonce from the POST body only, not a bookmark or query string.
        $nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately below.
        if ( ! wp_verify_nonce( $nonce, self::CONNECTOR_NONCE ) ) {
            wp_die( esc_html__( 'This plan check form expired. Reload the Intelligence page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        // A stored record is not necessarily an unexpired pairing for this site.
        $health = TZSEM_Central_Tenant::health( TZSEM_AI_Pairing::site_id() );
        if ( ! in_array( $health['state'], array( 'active', 'no_hosted' ), true ) || ! TZSEM_Central_Tenant::status()['connected'] ) {
            self::redirect_notice( 'plan_not_paired' );
        }
        $result = TZSEM_Central_Entitlements::refresh();
        self::redirect_notice( self::plan_notice( isset( $result['status'] ) ? (string) $result['status'] : '' ) );
    }

    /**
     * Maps a TZSEM_Central_Entitlements::refresh() status to a notice code. Unknown statuses read as plan_failed.
     *
     * @param string $status Status from refresh().
     * @return string Notice code.
     */
    public static function plan_notice( $status ) {
        $map = array(
            'ok'              => 'plan_ok',
            'not_paired'      => 'plan_not_paired',
            'central_off'     => 'pair_off',
            'origin_mismatch' => 'plan_origin_mismatch',
            'secret_missing'  => 'pair_not_provisioned',
            'offline'         => 'plan_offline',
            'rate_limited'    => 'plan_offline',
            'unavailable'     => 'plan_offline',
            'unauthenticated' => 'plan_unauthenticated',
        );
        return isset( $map[ (string) $status ] ) ? $map[ (string) $status ] : 'plan_failed';
    }

    /**
     * Plain sentence for the last plan check, from TZSEM_Central_Entitlements::last_check(). Pure function.
     *
     * @param array $check  Output of last_check().
     * @param array $levels Descriptor levels, for the plan names.
     * @return string
     */
    public static function plan_text( array $check, array $levels ) {
        $names = array( 'free' => 'free_ai', 'assistant' => 'assistant', 'agent_team' => 'agent_team' );
        $when  = $check['checked_at'] > 0 ? gmdate( 'Y-m-d H:i', (int) $check['checked_at'] ) . ' UTC' : '';
        switch ( $check['status'] ) {
            case '':
                return __( 'Not checked yet. The plan is checked with Titan Zero after pairing. A verified paid plan is checked hourly.', 'titan-zero-scheduling-enquiries-manager' );
            case 'ok':
                $level = isset( $names[ $check['plan_level'] ] ) ? $names[ $check['plan_level'] ] : 'free_ai';
                return true === ( $check['signature_verified'] ?? false )
                    /* translators: 1: plan name, 2: date and time in UTC */
                    ? sprintf( __( '%1$s, confirmed by Titan Zero at %2$s.', 'titan-zero-scheduling-enquiries-manager' ), self::label_for( $level, $levels ), $when )
                    /* translators: 1: plan name, 2: date and time in UTC */
                    : sprintf( __( '%1$s, reported at %2$s; no signed confirmation recorded for this check.', 'titan-zero-scheduling-enquiries-manager' ), self::label_for( $level, $levels ), $when );
            case 'unauthenticated':
                /* translators: %s: date and time in UTC */
                return sprintf( __( 'Titan Zero did not accept this site at %s, so the site is on Free. The site may have been disconnected in Titan Zero, or its secret replaced. Pair again with a new code.', 'titan-zero-scheduling-enquiries-manager' ), $when );
            case 'origin_mismatch':
                return __( 'The configured Titan Zero address differs from the verified pairing. Nothing was sent. Local Free features are available; pair again with a new code before enabling hosted services.', 'titan-zero-scheduling-enquiries-manager' );
            case 'unsigned_paid_refused':
                /* translators: %s: date and time in UTC */
                return sprintf( __( 'Titan Zero reported a paid plan at %s without a signature, so it was not applied. The last confirmed plan stays until it expires, then the site uses Free. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' ), $when );
            case 'unsigned_refused':
                /* translators: %s: date and time in UTC */
                return sprintf( __( 'Titan Zero answered the plan check at %s without a signature, so the answer was not used. The last confirmed plan stays until it expires, then the site uses Free. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' ), $when );
            case 'offline':
            case 'rate_limited':
            case 'unavailable':
                /* translators: %s: date and time in UTC */
                return sprintf( __( 'Titan Zero could not be reached at %s. The last confirmed plan stays until it expires, then the site uses Free. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' ), $when );
            default:
                /* translators: %s: date and time in UTC */
                return sprintf( __( 'The plan check at %s did not succeed. The last confirmed plan stays until it expires, then the site uses Free.', 'titan-zero-scheduling-enquiries-manager' ), $when );
        }
    }

    /**
     * Whether the connect control may be used on this site: 'off' when no https pairing endpoint is configured
     * (the default), 'no_secret' when the endpoint is set but no credential is provisioned, else 'ready'.
     * Nothing is sent in either non-ready state.
     *
     * @return string off|no_secret|ready
     */
    public static function pairing_ready() {
        if ( '' === TZSEM_AI_Pairing::endpoint() ) { return 'off'; }
        if ( ! class_exists( 'TZSEM_Central_Tenant' ) || '' === TZSEM_Central_Tenant::provisioned_secret() ) { return 'no_secret'; }
        return 'ready';
    }

    /**
     * Plain sentence for the Titan Central pairing state (issue #543), from TZSEM_Central_Tenant::health(). Pure
     * function. Never shows the secret or the company UUID.
     *
     * @param array $health Output of TZSEM_Central_Tenant::health().
     * @return string
     */
    public static function pairing_health_text( array $health ) {
        $state = isset( $health['state'] ) ? (string) $health['state'] : '';
        switch ( $state ) {
            case 'active':
                /* translators: %s: date in UTC */
                return sprintf( __( 'Paired. The pairing is valid until %s UTC. Pair again with a new code before then to keep hosted AI on.', 'titan-zero-scheduling-enquiries-manager' ), gmdate( 'Y-m-d', (int) $health['expires_at'] ) );
            case 'revoked':
                $when = ! empty( $health['ended_at'] ) ? gmdate( 'Y-m-d H:i', (int) $health['ended_at'] ) . ' UTC' : '';
                /* translators: %s: date and time in UTC */
                return sprintf( __( 'Ended by Titan Zero at %s: the site was disconnected in Titan Zero or the hosted service, or its site secret is no longer accepted. Hosted AI is off and nothing is sent. Pair again with a new code below. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' ), $when );
            case 'expired':
                /* translators: %s: date in UTC */
                return sprintf( __( 'Expired on %s UTC. Hosted AI is off and nothing is sent. Pair again with a new code below. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' ), gmdate( 'Y-m-d', (int) $health['expires_at'] ) );
            case 'site_changed':
                return __( 'The Site ID of this site is not the one that was paired. Hosted AI is off and nothing is sent. Pair again with a new code below.', 'titan-zero-scheduling-enquiries-manager' );
            case 'no_hosted':
                return __( 'Paired, but Titan Zero did not allow hosted requests for this site, so hosted AI stays off. Ask your Titan Zero admin to include hosted.request, then pair again.', 'titan-zero-scheduling-enquiries-manager' );
            case 'broken':
                return __( 'The stored pairing cannot be used. Hosted AI is off and nothing is sent. Pair again with a new code below.', 'titan-zero-scheduling-enquiries-manager' );
            default:
                return __( 'Not paired. Local features work without it.', 'titan-zero-scheduling-enquiries-manager' );
        }
    }

    /**
     * One plain sentence telling the owner the next setup step (connect, then consent, then plan).
     * Built only from the stored connection and consent state and the verified plan level.
     *
     * @param array $status   Output of TZSEM_AI_Connector::status().
     * @param array $resolved Output of TZSEM_AI_Services::resolve().
     * @return string
     */
    public static function next_step_text( array $status, array $resolved ) {
        if ( ! $status['endpoint_set'] && ! $status['secret_set'] ) {
            return __( 'Next step: connect the hosted account below.', 'titan-zero-scheduling-enquiries-manager' );
        }
        if ( empty( $status['consent'] ) ) {
            return __( 'Next step: grant hosted data consent below. Hosted requests stay off until you do.', 'titan-zero-scheduling-enquiries-manager' );
        }
        if ( TZSEM_AI_Services::LEVEL_FREE === $resolved['level'] ) {
            return __( 'Next step: none. The hosted plan is shown only after a verified response from the hosted service. Until then this site stays on the free level.', 'titan-zero-scheduling-enquiries-manager' );
        }
        return __( 'Consent is granted and the hosted plan is verified. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' );
    }

    /** Removes the secret, endpoint and consent. Usage history and the event log are kept. */
    public static function handle_disconnect() {
        self::guard_connector_request();
        if ( ! TZSEM_AI_Connector::disconnect() ) { self::redirect_notice( 'binding_busy' ); }
        self::redirect_notice( 'disconnected' );
    }

    public static function handle_retention() {
        self::guard_connector_request();
        $raw  = isset( $_POST['retention_days'] ) ? sanitize_text_field( wp_unslash( $_POST['retention_days'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $days = self::normalise_retention( $raw );
        if ( false === $days || ! TZSEM_AI_Connector::set_retention_days( $days ) ) {
            self::redirect_notice( 'retention_invalid' );
        }
        self::redirect_notice( 'retention_saved' );
    }

    public static function handle_clear_events() {
        self::guard_connector_request();
        TZSEM_AI_Connector::clear_events();
        self::redirect_notice( 'events_cleared' );
    }

    /** Links resolve through WordPress's registered menu routes and its capability checks. */
    private static function intelligence_link( $slug, $label, $cap = 'tz_sem_access' ) {
        if ( ! current_user_can( $cap ) ) { return; }
        $url = menu_page_url( $slug, false );
        if ( $url ) { echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> '; }
    }

    private static function render_local_intelligence_card() {
        echo '<section class="tzsem-card"><h2>' . esc_html__( 'Smart Tasks', 'titan-zero-scheduling-enquiries-manager' ) . '</h2><p><strong>' . esc_html__( 'Free — local automation', 'titan-zero-scheduling-enquiries-manager' ) . '</strong></p><p>' . esc_html__( 'Rules, enquiry triage, booking workflows and reminders work locally. Hosted AI is optional.', 'titan-zero-scheduling-enquiries-manager' ) . '</p><p><a class="button button-primary" href="#tzsem-smart-task-activity">' . esc_html__( 'Task activity', 'titan-zero-scheduling-enquiries-manager' ) . '</a> ';
        self::intelligence_link( 'tz_sem_addons', __( 'Automation settings', 'titan-zero-scheduling-enquiries-manager' ) );
        self::intelligence_link( 'tz_sem_enquiries', __( 'Enquiries and triage', 'titan-zero-scheduling-enquiries-manager' ) );
        self::intelligence_link( 'tzsem-ai-gaps', __( 'FAQ gaps', 'titan-zero-scheduling-enquiries-manager' ) );
        self::intelligence_link( 'tzsem-ai-faq-review', __( 'FAQ review', 'titan-zero-scheduling-enquiries-manager' ) );
        self::intelligence_link( 'tzsem-monthly-insights', __( 'Monthly insights', 'titan-zero-scheduling-enquiries-manager' ) );
        echo '</p></section>';
    }

    /** Only an unconnected new owner may see the neutral discovery link. Never turn recovery into an upsell. */
    public static function show_plan_information( $owner, array $resolved, array $health, array $last_check, $pairing_history ) {
        return $owner && is_array( $pairing_history ) && array() === $pairing_history && 'not_paired' === ( $health['state'] ?? '' ) &&
            0 === (int) ( $health['ended_at'] ?? 0 ) &&
            'no_entitlement' === ( $resolved['reason'] ?? '' ) &&
            empty( $resolved['assistant'] ) && empty( $resolved['agent_team'] ) &&
            '' === ( $last_check['status'] ?? '' );
    }

    private static function render_intelligence_hub( array $resolved, array $health ) {
        $owner = TZSEM_Paid_AI_Workspace::can_manage();
        $assistant = $owner && null !== TZSEM_Paid_AI_Workspace::context( 'assistant.turn' );
        $team = $owner && null !== TZSEM_Paid_AI_Workspace::context( 'agent.run' );
        echo '<p><strong>' . esc_html__( 'Titan Zero connection:', 'titan-zero-scheduling-enquiries-manager' ) . '</strong> ' . esc_html( self::pairing_health_text( $health ) ) . ' <a href="#tzsem-intelligence-connection">' . esc_html__( 'Connection settings', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
        echo '<div class="tzsem-intelligence-grid">';
        self::render_local_intelligence_card();
        echo '<section class="tzsem-card"><h2>' . esc_html__( 'Assistant', 'titan-zero-scheduling-enquiries-manager' ) . '</h2><p><strong>' . esc_html__( 'Signed capability — reactive', 'titan-zero-scheduling-enquiries-manager' ) . '</strong></p><p>' . esc_html__( 'Request a draft or assistance when you need it. Review the response before taking action.', 'titan-zero-scheduling-enquiries-manager' ) . '</p><p>' . esc_html( ! $owner ? __( 'Site administrator access required.', 'titan-zero-scheduling-enquiries-manager' ) : ( $assistant ? __( 'Site prerequisites met; Titan Zero must authorize each request', 'titan-zero-scheduling-enquiries-manager' ) : ( empty( $resolved['assistant'] ) ? __( 'Assistant capability not confirmed', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Check pairing, consent and required scopes', 'titan-zero-scheduling-enquiries-manager' ) ) ) ) . '</p><p>';
        if ( $owner ) { self::intelligence_link( TZSEM_Paid_AI_Workspace::PAGE, __( 'Open Assistant workspace', 'titan-zero-scheduling-enquiries-manager' ), 'manage_options' ); }
        echo '<a href="#tzsem-intelligence-consent">' . esc_html__( 'Hosted permissions', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p></section>';
        echo '<section class="tzsem-card"><h2>' . esc_html__( 'Team', 'titan-zero-scheduling-enquiries-manager' ) . '</h2><p><strong>' . esc_html__( 'Signed capability — proactive', 'titan-zero-scheduling-enquiries-manager' ) . '</strong></p><p>' . esc_html__( 'Request specialist team work. Manage schedules in Titan Zero and review permitted actions and approvals here.', 'titan-zero-scheduling-enquiries-manager' ) . '</p><p>' . esc_html( ! $owner ? __( 'Site administrator access required.', 'titan-zero-scheduling-enquiries-manager' ) : ( $team ? __( 'Hosted request prerequisites met; team grants still apply', 'titan-zero-scheduling-enquiries-manager' ) : ( empty( $resolved['agent_team'] ) ? __( 'Team capability not confirmed', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Check pairing, consent and required scopes', 'titan-zero-scheduling-enquiries-manager' ) ) ) ) . '</p><p>';
        if ( $owner ) { self::intelligence_link( TZSEM_Paid_AI_Workspace::PAGE, __( 'Open Team workspace', 'titan-zero-scheduling-enquiries-manager' ), 'manage_options' ); self::intelligence_link( 'tzsem-agent-receipts', __( 'Permissions and approvals', 'titan-zero-scheduling-enquiries-manager' ), 'manage_options' ); }
        echo '</p></section></div>';
        // Keep the comparison table available, but don't present an upgrade CTA for a paused, stale or inactive plan.
        $comparison_reason = (string) ( $resolved['reason'] ?? '' );
        if ( $owner && in_array( $comparison_reason, array( 'active', 'no_known_entitlement', 'no_entitlement' ), true ) && ( empty( $resolved['assistant'] ) || empty( $resolved['agent_team'] ) ) ) {
            echo '<p><a class="button button-secondary" href="#tzsem-hosted-levels">' . esc_html__( 'Review hosted capability levels', 'titan-zero-scheduling-enquiries-manager' ) . '</a> ' . esc_html__( 'Free local functions remain available without a subscription.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }
    }

    private static function render_smart_task_activity() {
        echo '<section id="tzsem-smart-task-activity" class="tzsem-card"><h2>' . esc_html__( 'Smart Tasks activity', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        if ( ! current_user_can( 'manage_options' ) ) {
            echo '<p>' . esc_html__( 'An administrator can review the local task reporting queue.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></section>';
            return;
        }
        $summary = class_exists( 'TZSEM_Smart_Task_Outbox' ) && class_exists( 'TZSEM_Scoped_Store' ) ? TZSEM_Smart_Task_Outbox::delivery_summary( (int) TZSEM_Scoped_Store::company_id() ) : array( 'available' => false );
        if ( empty( $summary['available'] ) ) {
            echo '<p>' . esc_html__( 'Local reporting records are unavailable. This does not mean that local automations stopped.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></section>';
            return;
        }
        echo '<p>' . esc_html__( 'These are local delivery records for completed business outcomes, not all Smart Tasks or the Titan Zero ledger total. Waiting and retrying describe reporting, not failed customer actions. Reminder acceptance means WordPress accepted the email for sending; recipient delivery is not confirmed.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        echo '<dl class="tzsem-intelligence-counts">';
        foreach ( array( 'accepted' => __( 'Accepted reports', 'titan-zero-scheduling-enquiries-manager' ), 'local' => __( 'Kept on this site (not sent)', 'titan-zero-scheduling-enquiries-manager' ), 'pending' => __( 'Waiting to report', 'titan-zero-scheduling-enquiries-manager' ), 'leased' => __( 'Reporting in progress', 'titan-zero-scheduling-enquiries-manager' ), 'retrying' => __( 'Of waiting: retry scheduled', 'titan-zero-scheduling-enquiries-manager' ) ) as $key => $label ) {
            echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( number_format_i18n( $summary[$key] ) ) . '</dd></div>';
        }
        echo '</dl>';
        $labels = array( 'booking.confirmed' => __( 'Bookings confirmed', 'titan-zero-scheduling-enquiries-manager' ), 'booking.rescheduled' => __( 'Bookings rescheduled', 'titan-zero-scheduling-enquiries-manager' ), 'booking.cancelled' => __( 'Bookings cancelled', 'titan-zero-scheduling-enquiries-manager' ), 'booking.reminder_delivered' => __( 'Reminders accepted for sending', 'titan-zero-scheduling-enquiries-manager' ), 'call.callback_completed' => __( 'Callbacks completed', 'titan-zero-scheduling-enquiries-manager' ), 'call.recovery_delivered' => __( 'Missed-call recovery delivered', 'titan-zero-scheduling-enquiries-manager' ), 'call.routing_completed' => __( 'Calls routed', 'titan-zero-scheduling-enquiries-manager' ), 'booking.waitlist_filled' => __( 'Waitlist bookings filled', 'titan-zero-scheduling-enquiries-manager' ) );
        echo '<div class="tzsem-table-wrap"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Outcome', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Accepted', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Kept on this site', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Waiting / in progress', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
        foreach ( $labels as $type => $label ) {
            $counts = $summary['types'][$type] ?? array( 'accepted' => 0, 'local' => 0, 'pending' => 0, 'leased' => 0 );
            // This is historical reporting, not a waitlist offer. Do not advertise a zero-history capability.
            if ( 'booking.waitlist_filled' === $type && 0 === array_sum( $counts ) ) { continue; }
            echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( (string) $counts['accepted'] ) . '</td><td>' . esc_html( (string) $counts['local'] ) . '</td><td>' . esc_html( (string) ( $counts['pending'] + $counts['leased'] ) ) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<p class="description">' . esc_html__( 'Reporting retries use the existing background delivery queue. Check connection settings and WordPress scheduled-task health if reports remain waiting. Do not repeat a completed booking or call to recover a report.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></section>';
    }

    public static function render() {
        if ( ! current_user_can( 'tz_sem_access' ) ) {
            wp_die( esc_html__( 'You are not allowed to view this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        // Staff may use local Intelligence without reading site-wide connector state,
        // receiving mutation nonces or seeing hosted plan and consent controls.
        if ( ! TZSEM_Paid_AI_Workspace::can_manage() ) {
            echo '<div class="wrap tzsem-admin-page tzsem-ai-services"><h1>' . esc_html__( 'Intelligence', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
            self::render_local_intelligence_card();
            self::render_smart_task_activity();
            echo '</div>';
            return;
        }
        $payload  = get_option( TZSEM_AI_Services::OPTION, null );
        $company = class_exists( 'TZSEM_Local_Business' ) ? (int) TZSEM_Local_Business::id() : 1;
        $resolved = TZSEM_AI_Services::resolve( $payload, $company );
        $desc     = TZSEM_AI_Services::descriptors();
        $levels   = isset( $desc['levels'] ) && is_array( $desc['levels'] ) ? $desc['levels'] : array();
        $notice   = isset( $_GET['tzsem_ai'] ) ? sanitize_key( wp_unslash( $_GET['tzsem_ai'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $status   = TZSEM_AI_Connector::status();
        $notices  = self::notice_texts();
        $setup    = TZSEM_AI_Connector::setup_notice();
        $tenant   = TZSEM_Central_Tenant::status();
        $central_url = TZSEM_AI_Pairing::central_url();
        $site_id  = TZSEM_AI_Pairing::site_id();
        $health   = TZSEM_Central_Tenant::health( $site_id );
        $active   = 'active' === $health['state'];
        ?>
        <div class="wrap tzsem-admin-page tzsem-ai-services">
            <h1><?php esc_html_e( 'Intelligence', 'titan-zero-scheduling-enquiries-manager' ); ?></h1>
            <p><?php esc_html_e( 'Scheduling & Enquiries Manager is one plugin. Booking, customers, calendars, rules, FAQ and reports always work on this site. Hosted AI is optional.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>

            <?php if ( isset( $notices[ $notice ] ) ) : ?>
                <div class="notice <?php echo 'binding_busy' === $notice ? 'notice-error' : 'notice-success'; ?>"><p><?php echo esc_html( $notices[ $notice ] ); ?></p></div>
            <?php endif; ?>

            <?php if ( TZSEM_Paid_AI_Workspace::can_manage() ) : ?>
                <?php TZSEM_Plan_Summary::render( $payload, $resolved, ! empty( $tenant['connected'] ), TZSEM_Central_Entitlements::verified_paid_payload( $payload ) ); ?>
                <div class="tzsem-plan-actions">
                    <?php if ( ! empty( $tenant['connected'] ) && in_array( $health['state'], array( 'active', 'no_hosted' ), true ) ) : ?>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CHECK_PLAN ); ?>" />
                            <?php wp_nonce_field( self::CONNECTOR_NONCE ); ?>
                            <p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Check plan now', 'titan-zero-scheduling-enquiries-manager' ); ?></button>
                                <span class="description"><?php esc_html_e( 'Asks Titan Zero for this site’s plan. This does not purchase or activate a subscription.', 'titan-zero-scheduling-enquiries-manager' ); ?></span></p>
                        </form>
                    <?php endif; ?>
                    <p><a href="#tzsem-intelligence-connection"><?php esc_html_e( 'Review connection settings', 'titan-zero-scheduling-enquiries-manager' ); ?></a></p>
                </div>
            <?php endif; ?>
            <?php self::render_intelligence_hub( $resolved, $health ); ?>
            <?php self::render_smart_task_activity(); ?>
            <h2><?php esc_html_e( 'Current status', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <table class="widefat striped" style="max-width:52em">
                <tbody>
                    <tr><th scope="row"><?php esc_html_e( 'Hosted level', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php echo esc_html( self::label_for( $resolved['level'], $levels ) ); ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Reason', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php echo esc_html( TZSEM_AI_Services::reason_text( $resolved['reason'] ) ); ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Local features', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php esc_html_e( 'Always enabled', 'titan-zero-scheduling-enquiries-manager' ); ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Hosted data consent', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php
                            if ( $status['consent'] ) {
                                echo esc_html( sprintf(
                                    /* translators: %s: comma-separated list of data classes */
                                    __( 'Granted for: %s', 'titan-zero-scheduling-enquiries-manager' ),
                                    implode( ', ', $status['scopes'] )
                                ) );
                            } else {
                                esc_html_e( 'None recorded. Hosted processing stays off until you agree to it.', 'titan-zero-scheduling-enquiries-manager' );
                            }
                        ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Hosted account connection', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php echo ( $status['endpoint_set'] && $status['secret_set'] && $active ) ? esc_html__( 'Paired with the hosted service', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'Not verified as paired', 'titan-zero-scheduling-enquiries-manager' ); ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Hosted AI endpoint', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php echo $status['endpoint_set'] ? esc_html__( 'Set', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'Not set. Connect below if you use the hosted service.', 'titan-zero-scheduling-enquiries-manager' ); ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Titan Zero address', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php echo '' !== $central_url ? esc_html( $central_url ) : esc_html__( 'Not set. Pairing is off on this site.', 'titan-zero-scheduling-enquiries-manager' ); ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Site ID for Titan Zero', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php echo '' !== $site_id ? '<code>' . esc_html( $site_id ) . '</code>' : esc_html__( 'Not valid. Check TZSEM_CENTRAL_SITE_ID in wp-config.php.', 'titan-zero-scheduling-enquiries-manager' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Titan Zero pairing', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php echo esc_html( self::pairing_health_text( $health ) ); ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e( 'Plan from Titan Zero', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <td><?php echo esc_html( $tenant['connected'] ? self::plan_text( TZSEM_Central_Entitlements::last_check(), $levels ) : __( 'Not paired. The site uses Free.', 'titan-zero-scheduling-enquiries-manager' ) ); ?></td></tr>
                </tbody>
            </table>
            <p class="description"><?php echo esc_html( self::next_step_text( $status, $resolved ) ); ?></p>

            <h2 id="tzsem-intelligence-connection"><?php esc_html_e( 'Connection', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <?php if ( $status['endpoint_set'] || $status['secret_set'] ) : ?>
                <p><?php echo $active ? esc_html__( 'This site is paired with the hosted service. The secret is stored and is never shown on this screen.', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'Connection settings are stored, but pairing is not verified. Hosted processing stays off.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                <?php if ( $tenant['connected'] && ! in_array( TZSEM_Central_Tenant::OPERATION_HOSTED, $tenant['operations'], true ) ) : ?>
                    <p class="description"><?php esc_html_e( 'Titan Zero paired this site without hosted requests, so hosted AI stays off. Ask your Titan Zero admin to include hosted.request for this site, then pair again.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_DISCONNECT ); ?>" />
                    <?php wp_nonce_field( self::CONNECTOR_NONCE ); ?>
                    <p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Disconnect', 'titan-zero-scheduling-enquiries-manager' ); ?></button>
                        <span class="description"><?php esc_html_e( 'Removes the pairing, the site key, the endpoint, consent and the cached plan. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' ); ?></span></p>
                </form>
                <?php if ( $active ) : ?>
                    <?php $switch_dis = 'ready' === self::pairing_ready() ? '' : ' disabled'; ?>
                    <h3><?php esc_html_e( 'Move this site to another company', 'titan-zero-scheduling-enquiries-manager' ); ?></h3>
                    <p class="description"><?php esc_html_e( 'Create a pairing code in the other company on Titan Zero, enter it here and tick the box. The company comes from Titan Zero, never from this form. The plan and consent of the current company are cleared. If the code is refused, the current pairing stays.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CONNECT ); ?>" />
                        <?php wp_nonce_field( self::CONNECTOR_NONCE ); ?>
                        <p>
                            <label for="tzsem-ai-switch-code"><?php esc_html_e( 'Pairing code from the other company', 'titan-zero-scheduling-enquiries-manager' ); ?></label><br />
                            <input type="text" id="tzsem-ai-switch-code" name="pairing_code" maxlength="128" pattern="[A-Za-z0-9_\-]{16,128}" autocomplete="off" spellcheck="false" class="regular-text" required<?php echo $switch_dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute string ?> />
                        </p>
                        <p><label><input type="checkbox" name="switch_company" value="1" required<?php echo $switch_dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute string ?> /> <?php esc_html_e( 'Move this site to the company of this code', 'titan-zero-scheduling-enquiries-manager' ); ?></label></p>
                        <p><button type="submit" class="button button-secondary"<?php echo $switch_dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute string ?>><?php esc_html_e( 'Move this site', 'titan-zero-scheduling-enquiries-manager' ); ?></button></p>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ( ! $active || ! ( $status['endpoint_set'] || $status['secret_set'] ) ) : ?>
                <?php $pair_state = self::pairing_ready(); $dis = 'ready' === $pair_state ? '' : ' disabled'; ?>
                <?php if ( in_array( $health['state'], array( 'revoked', 'expired', 'site_changed', 'broken', 'no_hosted' ), true ) ) : ?>
                    <div class="notice notice-warning inline"><p><?php echo esc_html( self::pairing_health_text( $health ) ); ?></p></div>
                <?php endif; ?>
                <h3><?php esc_html_e( 'Connect hosted account', 'titan-zero-scheduling-enquiries-manager' ); ?></h3>
                <p class="description"><?php esc_html_e( 'Optional. Booking, customers, calendars and FAQ work without it. Read the hosted AI consent below before you connect. Enter the pairing code shown by Titan Zero. Each code works once.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                <p><strong><?php esc_html_e( 'How to connect this site to Titan Zero', 'titan-zero-scheduling-enquiries-manager' ); ?></strong></p>
                <ol>
                    <li><?php esc_html_e( 'In Titan Zero, open Settings and create a WordPress site connection. It shows the site secret and a pairing code once.', 'titan-zero-scheduling-enquiries-manager' ); ?></li>
                    <li><?php esc_html_e( 'Add the secret to wp-config.php as TZSEM_CENTRAL_SITE_SECRET. Never paste it into a page or a setting. TZSEM_SUPERCHARGED_URL changes the Titan Zero address if you were given another one.', 'titan-zero-scheduling-enquiries-manager' ); ?></li>
                    <li><?php esc_html_e( 'Enter the code below and press Connect hosted account. Then grant consent. Titan Zero confirms the site’s signed Free, Assistant or Team capability level; these are not separate subscriptions. Only verified paid capabilities are checked hourly.', 'titan-zero-scheduling-enquiries-manager' ); ?></li>
                </ol>
                <?php $pairing_live = '' !== TZSEM_AI_Pairing::endpoint(); // Enabled only when a pairing endpoint is configured (constant or filter). Off by default. ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CONNECT ); ?>" />
                    <?php wp_nonce_field( self::CONNECTOR_NONCE ); ?>
                    <p>
                        <label for="tzsem-ai-pairing-code"><?php esc_html_e( 'Pairing code', 'titan-zero-scheduling-enquiries-manager' ); ?></label><br />
                        <input type="text" id="tzsem-ai-pairing-code" name="pairing_code" maxlength="128" pattern="[A-Za-z0-9_\-]{16,128}" autocomplete="off" spellcheck="false" class="regular-text" required<?php echo $dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute string ?> />
                    </p>
                    <p><button type="submit" class="button button-secondary"<?php echo $dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute string ?>><?php esc_html_e( 'Connect hosted account', 'titan-zero-scheduling-enquiries-manager' ); ?></button></p>
                    <?php if ( 'off' === $pair_state ) : ?>
                        <p class="description"><?php esc_html_e( 'Hosted account pairing is not available on this site yet, so this control stays disabled.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                    <?php elseif ( 'no_secret' === $pair_state ) : ?>
                        <p class="description"><?php esc_html_e( 'Pairing is configured, but this site has no site credential yet. The control stays disabled until the hosted service operator provides one.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                    <?php endif; ?>
                </form>
            <?php endif; ?>

            <h2 id="tzsem-hosted-levels"><?php esc_html_e( 'Signed capability levels', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <table class="widefat striped" style="max-width:52em">
                <thead><tr>
                    <th scope="col"><?php esc_html_e( 'Level', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    <th scope="col"><?php esc_html_e( 'What it adds', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    <th scope="col"><?php esc_html_e( 'Usage requirements', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ( $levels as $key => $level ) : ?>
                    <tr>
                        <td><?php echo esc_html( (string) $level['label'] ); ?></td>
                        <td><?php echo esc_html( (string) $level['disclosure'] ); ?></td>
                        <td><?php echo esc_html( self::usage_text( $level ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2><?php esc_html_e( 'Titan Zero working catalogue', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <p><?php esc_html_e( 'Free, Plus, Team and Enterprise are working catalogue names, not the legacy signed Assistant and Agent Team capability levels. Standalone Free stays local. Connected remote booking is separate and needs consent, authorization and verified paid funding or a permitted user-hosted route. One company subscription is intended across Titan Zero and the paired plugin. Exact features, prices and checkout are not approved or activated here.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
            <p><?php esc_html_e( 'Managed funding is intended only when approved and configured. Customer-funded AI (BYOK) requires explicit selection. Both require an owner-set monthly company AI budget and per-request domain/field limits; managed funding also requires an approved internal ceiling. No AI calls or usage credits are included. Local operations continue when the budget is exhausted; non-voice communications are customer-funded. Plugin-origin phone, voice and missed-call automation are excluded.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
            <?php if ( self::show_plan_information( TZSEM_Paid_AI_Workspace::can_manage(), $resolved, $health, TZSEM_Central_Entitlements::last_check(), get_option( TZSEM_Central_Tenant::AUDIT_OPTION, array() ) ) ) : ?>
                <p><a href="<?php echo esc_url( 'https://titanzero.pro' ); ?>" rel="noreferrer"><?php esc_html_e( 'Open Titan Zero to review plans and availability', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
                    <?php esc_html_e( 'This is an optional link to the hosted service, not a purchase or connection request.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
            <?php endif; ?>

            <h2><?php esc_html_e( 'Usage and funding terms', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <table class="widefat striped" style="max-width:52em">
                <thead><tr>
                    <th scope="col"><?php esc_html_e( 'Level', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    <th scope="col"><?php esc_html_e( 'Usage requirements and customer-funded communications', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ( $levels as $key => $level ) : ?>
                    <tr>
                        <td><?php echo esc_html( (string) $level['label'] ); ?></td>
                        <td><?php
                            if ( isset( $level['usage_model'] ) && '' !== (string) $level['usage_model'] ) {
                                echo esc_html( (string) $level['usage_model'] );
                            } else {
                                esc_html_e( 'No hosted usage model for this level.', 'titan-zero-scheduling-enquiries-manager' );
                            }
                        ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2 id="tzsem-intelligence-consent"><?php esc_html_e( 'Hosted AI consent', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <p class="description"><?php echo esc_html( $setup['text'] ); ?>
                <a href="<?php echo esc_url( $setup['terms_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
            </p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CONSENT ); ?>" />
                <?php wp_nonce_field( self::CONNECTOR_NONCE ); ?>
                <fieldset>
                    <legend class="screen-reader-text"><?php esc_html_e( 'Data the hosted service may receive', 'titan-zero-scheduling-enquiries-manager' ); ?></legend>
                    <?php foreach ( $status['disclosure']['data_classes'] as $scope ) : ?>
                        <label style="display:block">
                            <input type="checkbox" name="scopes[]" value="<?php echo esc_attr( $scope ); ?>" <?php checked( in_array( $scope, $status['scopes'], true ) ); ?> />
                            <?php echo esc_html( $scope ); ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <p><label>
                    <input type="checkbox" name="answer_box_fallback" value="1" <?php checked( TZSEM_AI_Connector::answer_box_fallback_enabled() ); ?> />
                    <?php esc_html_e( 'Allow the public Answer Box to ask Titan Zero when local answers do not match (requires faq.read consent and a current signed Assistant or Team capability).', 'titan-zero-scheduling-enquiries-manager' ); ?>
                </label></p>
                <p class="description"><?php esc_html_e( 'Unmatched visitor questions may be sent only when hosted access is verified. This setting alone does not enable hosted requests on Free. Approved local answers are used first; sensitive questions and unavailable or exhausted hosted services still use the local handoff.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                <p class="description"><?php echo esc_html( $setup['confirmation'] ); ?></p>
                <p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save consent', 'titan-zero-scheduling-enquiries-manager' ); ?></button></p>
            </form>
            <?php if ( $status['consent'] ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_REVOKE ); ?>" />
                    <?php wp_nonce_field( self::CONNECTOR_NONCE ); ?>
                    <p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Revoke consent', 'titan-zero-scheduling-enquiries-manager' ); ?></button>
                        <span class="description"><?php esc_html_e( 'Hosted requests stop at once. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' ); ?></span></p>
                </form>
            <?php endif; ?>

            <h2><?php esc_html_e( 'Connection and consent history', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <?php $trail = self::audit_rows( TZSEM_AI_Connector::audit_log() ); ?>
            <?php if ( array() === $trail ) : ?>
                <p><?php esc_html_e( 'No connection or consent changes recorded.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
            <?php else : ?>
                <table class="widefat striped" style="max-width:52em">
                    <thead><tr>
                        <th scope="col"><?php esc_html_e( 'When (UTC)', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <th scope="col"><?php esc_html_e( 'Change', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <th scope="col"><?php esc_html_e( 'Detail', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ( $trail as $row ) : ?>
                        <tr>
                            <td><?php echo esc_html( gmdate( 'Y-m-d H:i:s', $row['at'] ) ); ?></td>
                            <td><?php echo esc_html( $row['label'] ); ?></td>
                            <td><?php echo esc_html( $row['detail'] ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <h2><?php esc_html_e( 'Event log retention', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_RETENTION ); ?>" />
                <?php wp_nonce_field( self::CONNECTOR_NONCE ); ?>
                <p>
                    <label for="tzsem-ai-retention"><?php esc_html_e( 'Keep events for (days)', 'titan-zero-scheduling-enquiries-manager' ); ?></label>
                    <input type="number" id="tzsem-ai-retention" name="retention_days" min="1" max="<?php echo esc_attr( (string) TZSEM_AI_Connector::RETENTION_MAX ); ?>" value="<?php echo esc_attr( (string) $status['retention_days'] ); ?>" />
                    <button type="submit" class="button button-secondary"><?php esc_html_e( 'Save retention', 'titan-zero-scheduling-enquiries-manager' ); ?></button>
                </p>
            </form>

            <h2><?php esc_html_e( 'Hosted AI event log', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <p class="description"><?php esc_html_e( 'Only the time, feature, result and latency are kept. Prompts, replies and keys are never logged.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
            <?php $rows = self::event_rows( TZSEM_AI_Connector::events() ); ?>
            <?php if ( array() === $rows ) : ?>
                <p><?php esc_html_e( 'No hosted AI events recorded.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
            <?php else : ?>
                <table class="widefat striped" style="max-width:52em">
                    <thead><tr>
                        <th scope="col"><?php esc_html_e( 'When (UTC)', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <th scope="col"><?php esc_html_e( 'Feature', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <th scope="col"><?php esc_html_e( 'Result', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                        <th scope="col"><?php esc_html_e( 'Latency (ms)', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ( $rows as $row ) : ?>
                        <tr>
                            <td><?php echo esc_html( gmdate( 'Y-m-d H:i:s', $row['at'] ) ); ?></td>
                            <td><?php echo esc_html( $row['feature'] ); ?></td>
                            <td><?php echo esc_html( $row['status'] ); ?></td>
                            <td><?php echo esc_html( (string) $row['latency_ms'] ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CLEAR ); ?>" />
                    <?php wp_nonce_field( self::CONNECTOR_NONCE ); ?>
                    <button type="submit" class="button button-secondary"><?php esc_html_e( 'Clear event log', 'titan-zero-scheduling-enquiries-manager' ); ?></button>
                </form>
            <?php endif; ?>

            <?php if ( TZSEM_Paid_AI_Workspace::can_manage() ) : ?>
                <p><a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => TZSEM_Paid_AI_Workspace::PAGE ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Open Assistant and Agent Teams', 'titan-zero-scheduling-enquiries-manager' ); ?></a></p>
            <?php endif; ?>

            <?php self::render_agent_team_panel(); ?>

            <?php if ( class_exists( 'TZSEM_Quote_Request_Share' ) ) { TZSEM_Quote_Request_Share::render_panel(); } ?>

            <h2><?php esc_html_e( 'Hosted AI changes', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
            <?php if ( TZSEM_AI_Services::LEVEL_FREE !== $resolved['level'] || null !== $payload ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
                    <?php wp_nonce_field( self::NONCE ); ?>
                    <p>
                        <button type="submit" class="button button-secondary"><?php esc_html_e( 'Turn off hosted AI on this site', 'titan-zero-scheduling-enquiries-manager' ); ?></button>
                        <span class="description"><?php esc_html_e( 'Revokes hosted AI consent and clears the cached plan on this site. Nothing local is deleted. It does not cancel your company subscription or change billing; manage those in Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ); ?></span>
                    </p>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Plain-words usage line for one level: the descriptor's usage model, including customer-funded communications
     * and fair use. A level without a usage model gets a plain Free line. Pure function.
     *
     * @param array $level One level from data/ai-services/capabilities-v1.json.
     * @return string
     */
    public static function usage_text( array $level ) {
        $model = isset( $level['usage_model'] ) && is_string( $level['usage_model'] ) ? trim( $level['usage_model'] ) : '';
        if ( '' === $model ) {
            return __( 'No hosted usage. Hosted AI stays off until you opt in.', 'titan-zero-scheduling-enquiries-manager' );
        }
        return ucfirst( $model ) . '.';
    }

    /**
     * Keeps only scopes the connector defines for this build. Pure function, no WordPress calls.
     *
     * @param array $raw     Submitted values (untrusted).
     * @param array $allowed Scopes the disclosure lists.
     * @return string[]
     */
    public static function normalise_scopes( array $raw, array $allowed ) {
        $out = array();
        foreach ( $raw as $scope ) {
            if ( is_string( $scope ) && in_array( $scope, $allowed, true ) ) {
                $out[] = $scope;
            }
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * Accepts an integer or a decimal digit string from 1 to the connector maximum. Anything else is false.
     *
     * @param mixed $raw
     * @return int|false
     */
    public static function normalise_retention( $raw ) {
        if ( is_string( $raw ) && 1 === preg_match( '/^\d{1,3}$/D', $raw ) ) {
            $raw = (int) $raw;
        }
        if ( ! is_int( $raw ) || $raw < 1 || $raw > TZSEM_AI_Connector::RETENTION_MAX ) {
            return false;
        }
        return $raw;
    }

    /**
     * Reduces stored event rows to the four redacted fields the screen may show.
     *
     * @param array $events
     * @return array<int, array{at:int, feature:string, status:string, latency_ms:int}>
     */
    public static function event_rows( array $events ) {
        $rows = array();
        foreach ( $events as $event ) {
            if ( ! is_array( $event ) ) {
                continue;
            }
            $rows[] = array(
                'at'         => isset( $event['at'] ) ? (int) $event['at'] : 0,
                'feature'    => isset( $event['feature'] ) && is_string( $event['feature'] ) ? $event['feature'] : '',
                'status'     => isset( $event['status'] ) && is_string( $event['status'] ) ? $event['status'] : '',
                'latency_ms' => isset( $event['latency_ms'] ) ? max( 0, (int) $event['latency_ms'] ) : 0,
            );
        }
        return $rows;
    }

    /**
     * Turns stored audit entries into the three fields the screen shows. Pure function.
     *
     * @param array $entries Entries from TZSEM_AI_Connector::audit_log().
     * @return array<int, array{at:int, label:string, detail:string}>
     */
    public static function audit_rows( array $entries ) {
        $labels = array(
            'connect'         => __( 'Connected to the hosted service', 'titan-zero-scheduling-enquiries-manager' ),
            'consent_granted' => __( 'Consent granted', 'titan-zero-scheduling-enquiries-manager' ),
            'consent_revoked' => __( 'Consent revoked', 'titan-zero-scheduling-enquiries-manager' ),
            'disconnect'      => __( 'Disconnected', 'titan-zero-scheduling-enquiries-manager' ),
            'revoked'         => __( 'Pairing ended by Titan Zero', 'titan-zero-scheduling-enquiries-manager' ),
        );
        $rows = array();
        foreach ( $entries as $entry ) {
            if ( ! is_array( $entry ) || ! isset( $entry['action'] ) || ! isset( $labels[ $entry['action'] ] ) ) {
                continue;
            }
            $detail = '';
            if ( isset( $entry['scopes'] ) && is_array( $entry['scopes'] ) ) {
                $detail = implode( ', ', array_map( 'strval', $entry['scopes'] ) );
            }
            $rows[] = array(
                'at'     => isset( $entry['at'] ) ? (int) $entry['at'] : 0,
                'label'  => $labels[ $entry['action'] ],
                'detail' => $detail,
            );
        }
        return $rows;
    }

    /** @return string[] */
    private static function allowed_scopes() {
        $disclosure = TZSEM_AI_Connector::disclosure();
        return isset( $disclosure['data_classes'] ) && is_array( $disclosure['data_classes'] ) ? $disclosure['data_classes'] : array();
    }

    /** @return array<string, string> */
    private static function notice_texts() {
        return array(
            'binding_busy'      => __( 'The connection change could not be confirmed. Reload and retry if it is still needed; do not assume hosted AI has stopped.', 'titan-zero-scheduling-enquiries-manager' ),
            'local_free'        => __( 'Hosted AI is switched off on this site. Your bookings, customers and settings were not changed.', 'titan-zero-scheduling-enquiries-manager' ),
            'consent_saved'     => __( 'Hosted AI consent saved for the scopes you ticked.', 'titan-zero-scheduling-enquiries-manager' ),
            'consent_none'      => __( 'No consent saved. Tick at least one data class to grant consent.', 'titan-zero-scheduling-enquiries-manager' ),
            'consent_revoked'   => __( 'Hosted AI consent revoked. No hosted requests will be sent.', 'titan-zero-scheduling-enquiries-manager' ),
            'retention_saved'   => __( 'Event log retention saved.', 'titan-zero-scheduling-enquiries-manager' ),
            'retention_invalid' => __( 'Retention must be a whole number of days from 1 to 365.', 'titan-zero-scheduling-enquiries-manager' ),
            'events_cleared'    => __( 'Hosted AI event log cleared.', 'titan-zero-scheduling-enquiries-manager' ),
            'connect_saved'     => __( 'Hosted AI service connected. Consent is needed again before any hosted request is sent.', 'titan-zero-scheduling-enquiries-manager' ),
            'connect_switched'  => __( 'This site is now paired with the company of the code. The earlier company\'s plan and consent were cleared. Grant consent again before any hosted request is sent. Local data is unchanged.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_switch'       => __( 'That code belongs to another company than the one this site is paired with, so nothing was changed. To move the site, create a new code in the other company and use Move this site to another company.', 'titan-zero-scheduling-enquiries-manager' ),
            'connect_invalid'   => __( 'Connection not saved. Check the pairing code and try again. Your previous connection, if any, is unchanged.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_off'          => __( 'Hosted account pairing is not available on this site yet. Nothing was sent.', 'titan-zero-scheduling-enquiries-manager' ),
            'plan_origin_mismatch' => __( 'The Titan Zero address has changed. Nothing was sent. Pair again with a new code to use hosted services.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_offline'      => __( 'Could not reach the hosted service, or another pairing is in progress. Your previous connection, if any, is unchanged. Try again later.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_not_provisioned' => __( 'Hosted account pairing needs a site credential from the hosted service operator, and this site does not have one. Nothing was sent.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_rejected'     => __( 'The hosted service did not accept this pairing code. Check the code, or ask for a new one. Your previous connection, if any, is unchanged.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_company'      => __( 'Titan Zero has this site under another company. Disconnect it from that company in Titan Zero first, or create the code in the right company. Nothing was changed here.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_busy'         => __( 'Titan Zero received too many tries. Wait a minute, then try again with the same code if it has not expired.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_unavailable'  => __( 'Titan Zero could not finish pairing this site. Ask your Titan Zero admin to check that this site and its secret are set up. Your code was not used.', 'titan-zero-scheduling-enquiries-manager' ),
            'pair_site_invalid' => __( 'The Site ID set in wp-config.php (TZSEM_CENTRAL_SITE_ID) is not valid. Use 1 to 64 letters, digits, dots, dashes or underscores. Nothing was sent.', 'titan-zero-scheduling-enquiries-manager' ),
            'plan_ok'           => __( 'Plan checked with Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ),
            'plan_not_paired'   => __( 'This site is not paired with Titan Zero, so it uses Free. Nothing was sent.', 'titan-zero-scheduling-enquiries-manager' ),
            'plan_offline'      => __( 'Titan Zero could not be reached. The last confirmed plan stays until it expires. Try again later.', 'titan-zero-scheduling-enquiries-manager' ),
            'plan_unauthenticated' => __( 'Titan Zero no longer accepts this site, so hosted AI is now on Free. Pair again with a new code.', 'titan-zero-scheduling-enquiries-manager' ),
            'plan_failed'       => __( 'The plan check did not succeed. The last confirmed plan stays until it expires.', 'titan-zero-scheduling-enquiries-manager' ),
            'disconnected'      => __( 'Hosted AI disconnected. The pairing, site key, endpoint, consent and cached plan were removed. Local features are unchanged.', 'titan-zero-scheduling-enquiries-manager' ),
        ) + ( class_exists( 'TZSEM_Quote_Request_Share' ) ? TZSEM_Quote_Request_Share::notice_texts() : array() );
    }

    /** Reads one submitted text field. Anything that is not a string (for example an array) reads as empty. */
    private static function post_string( $key ) {
        $raw = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return is_string( $raw ) ? trim( $raw ) : '';
    }

    /** A site administrator alone can change the site-wide connector. Only accept a nonce in the POST body. */
    private static function guard_connector_request( $nonce_action = self::CONNECTOR_NONCE ) {
        if ( ! TZSEM_Paid_AI_Workspace::can_manage() ) {
            wp_die( esc_html__( 'Site administrator access is required to change hosted AI settings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false ) ) {
            wp_die( esc_html__( 'Submit the hosted AI settings form.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        $nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately below.
        if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
            wp_die( esc_html__( 'This hosted AI settings form expired. Reload the Intelligence page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
    }

    private static function redirect_notice( $code ) {
        wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tzsem_ai' => $code ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Read-only summary of the agent gateway for this business: state, grant version, granted tools, dry run,
     * and receipts waiting on a human approval. Pause, resume and stop stay on the Agent permissions screen.
     * Nothing here changes a grant, so the panel adds no new write path.
     */
    private static function render_agent_team_panel() {
        echo '<h2>' . esc_html__( 'Agent Team controls', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        if ( ! class_exists( 'TZSEM_Agent_Gateway_Option_Store' ) || ! class_exists( 'TZSEM_Scoped_Store' ) ) {
            echo '<p class="description">' . esc_html__( 'Agent permissions are not available on this build.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            return;
        }
        $company = (string) TZSEM_Scoped_Store::company_id();
        if ( '0' === $company ) {
            echo '<p class="description">' . esc_html__( 'Set up your business first. Agent permissions apply to one business at a time.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            return;
        }
        $store    = new TZSEM_Agent_Gateway_Option_Store();
        $grant    = $store->get_grant( $company );
        $state    = is_array( $grant ) && isset( $grant['state'] ) ? (string) $grant['state'] : 'none';
        $tools    = is_array( $grant ) && isset( $grant['tools'] ) && is_array( $grant['tools'] ) ? $grant['tools'] : array();
        // Live queue, not old receipts: a call stops counting once a person has decided it.
        $pending  = count( TZSEM_Agent_Gateway::pending_approvals( $store, $company, time() ) );
        $manage = add_query_arg( array( 'page' => 'tzsem-agent-receipts' ), admin_url( 'admin.php' ) );
        ?>
        <table class="widefat striped" style="max-width:52em">
            <tbody>
                <tr><th scope="row"><?php esc_html_e( 'Agent state', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    <td><strong><?php echo esc_html( $state ); ?></strong><?php if ( is_array( $grant ) ) : ?>
                        &middot; <?php esc_html_e( 'grant version', 'titan-zero-scheduling-enquiries-manager' ); ?> <?php echo esc_html( (string) ( $grant['version'] ?? 1 ) ); ?>
                    <?php endif; ?></td></tr>
                <tr><th scope="row"><?php esc_html_e( 'Tools granted', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    <td><?php echo esc_html( (string) count( $tools ) ); ?></td></tr>
                <tr><th scope="row"><?php esc_html_e( 'Dry run', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    <td><?php echo is_array( $grant ) && ! empty( $grant['dry_run'] ) ?esc_html__( 'On. Changes are recorded, not made.', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'Off', 'titan-zero-scheduling-enquiries-manager' ); ?></td></tr>
                <tr><th scope="row"><?php esc_html_e( 'Waiting for your approval', 'titan-zero-scheduling-enquiries-manager' ); ?></th>
                    <td><?php echo esc_html( (string) $pending ); ?></td></tr>
            </tbody>
        </table>
        <p><a class="button button-secondary" href="<?php echo esc_url( $manage ); ?>"><?php esc_html_e( 'Manage agent permissions, approvals and pause or stop', 'titan-zero-scheduling-enquiries-manager' ); ?></a></p>
        <?php
    }

    /** @return string */
    private static function label_for( $level, array $levels ) {
        if ( isset( $levels[ $level ]['label'] ) ) {
            return (string) $levels[ $level ]['label'];
        }
        return __( 'Free', 'titan-zero-scheduling-enquiries-manager' );
    }
}
