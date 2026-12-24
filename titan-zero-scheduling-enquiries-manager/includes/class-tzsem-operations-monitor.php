<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom tables. Live transactional data must not be served from cache; values are bound with prepare() or %i placeholders.
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Read-only operations health and explicitly authorised recovery of the Smart Tasks scheduler. */
final class TZSEM_Operations_Monitor {
    const PAGE = 'tzsem-smart-task-health';
    public static function boot() {
        // After the plugin's own menu exists (priority 11), so WordPress links the screen under it.
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
        // admin_menu, not admin_init: WordPress refuses an unknown tools.php page before admin_init runs.
        add_action( 'admin_menu', array( __CLASS__, 'redirect_old_address' ), 1 );
        add_action( 'admin_post_tzsem_rearm_smart_tasks', array( __CLASS__, 'rearm' ) );
    }
    /** The page used to be under Tools (tools.php?page=...). Old links and bookmarks now open it in the plugin menu. */
    public static function redirect_old_address() {
        global $pagenow;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing value; the redirect changes nothing.
        $page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( 'tools.php' !== $pagenow || self::PAGE !== $page ) { return; }
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
        exit;
    }
    public static function menu() {
        // In the plugin's own menu with the other plugin screens (#558), not under Tools.
        add_submenu_page( 'tzsem', __( 'Smart Tasks health', 'titan-zero-scheduling-enquiries-manager' ), __( 'Smart Tasks', 'titan-zero-scheduling-enquiries-manager' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
    }
    /**
     * Health figures belong to the selected Workspace company, not the whole
     * installation. The dispatcher itself must remain site-wide so cron can
     * drain every tenant's queue.
     */
    public static function company_id() {
        if ( ! class_exists( 'TZSEM_Scoped_Store' ) || ! method_exists( 'TZSEM_Scoped_Store', 'company_id' ) ) { return 0; }
        $value = TZSEM_Scoped_Store::company_id();
        if ( ! is_int( $value ) && ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) { return 0; }
        $original = (string) $value;
        $value = (int) $value;
        return $value > 0 && (string) $value === $original ? $value : 0;
    }
    public static function snapshot() {
        global $wpdb;
        $result = array( 'installed' => false, 'next_run' => null,
            'pending' => 0, 'leased' => 0, 'accepted' => 0, 'oldest_due' => null );
        $company = self::company_id();
        if ( ! $company ) { return $result; }
        $result['installed'] = TZSEM_Smart_Task_Outbox::installed();
        if ( ! $result['installed'] ) { return $result; }
        $next = wp_next_scheduled( TZSEM_Smart_Task_Outbox::HOOK );
        $result['next_run'] = $next ? (int) $next : null;
        $table = TZSEM_Smart_Task_Outbox::table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT state, COUNT(*) AS total FROM %i WHERE company_id = %d GROUP BY state', $table, $company
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { return $result; }
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) || ! isset( $row['state'], $row['total'] ) || ! is_string( $row['state'] ) ) { continue; }
            $state = $row['state'];
            if ( in_array( $state, array( 'pending', 'leased', 'accepted' ), true ) ) {
                $result[ $state ] = max( 0, (int) $row['total'] );
            }
        }
        $result['oldest_due'] = $wpdb->get_var( $wpdb->prepare(
            "SELECT MIN(available_at) FROM %i WHERE company_id = %d AND state = 'pending' AND available_at <= UTC_TIMESTAMP()", $table, $company
        ) );
        return $result;
    }
    public static function needs_attention( $snapshot, $now ) {
        return ! empty( $snapshot['installed'] ) && ( (int) $snapshot['pending'] + (int) $snapshot['leased'] > 0 ) &&
            ( empty( $snapshot['next_run'] ) || (int) $snapshot['next_run'] < $now - 300 );
    }
    public static function rearm() {
        if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
            wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Not authorised', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        require_once __DIR__ . '/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce( 10, 4096 );
        check_admin_referer( 'tzsem_rearm_smart_tasks' );
        if ( ! self::company_id() ) { wp_die( esc_html__( 'No active company selected.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        $snapshot = self::snapshot();
        if ( $snapshot['installed'] && $snapshot['pending'] + $snapshot['leased'] > 0 && ! wp_next_scheduled( TZSEM_Smart_Task_Outbox::HOOK ) ) {
            wp_schedule_single_event( time() + 60, TZSEM_Smart_Task_Outbox::HOOK );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&rearmed=1' ) );
        exit;
    }
    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $company = self::company_id();
        if ( ! $company ) {
            echo '<div class="wrap"><h1>' . wp_kses( TZSEM_UI_Graphics::brand_html( 'automation' ), TZSEM_UI_Graphics::allowed_html() ) . esc_html__( 'Scheduling & Enquiries Manager Smart Tasks Health', 'titan-zero-scheduling-enquiries-manager' ) . '</h1><p>' . esc_html__( 'Select a company to view its delivery queue.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
            return;
        }
        $data = self::snapshot();
        echo '<div class="wrap"><h1>' . wp_kses( TZSEM_UI_Graphics::brand_html( 'automation' ), TZSEM_UI_Graphics::allowed_html() ) . esc_html__( 'Scheduling & Enquiries Manager Smart Tasks — Delivery Health', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
        require_once __DIR__ . '/class-tzsem-local-automation-registry.php';
        TZSEM_Local_Automation_Registry::render( $company );
        echo '<h2>' . esc_html__( 'Delivery health', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p>' . esc_html__( 'This is delivery-queue monitoring, not the Workspace Smart Tasks totals. No AI/engine task separation is shown.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        echo '<table class="widefat striped"><tbody>';
        foreach ( array( 'installed'=>__( 'Outbox table installed', 'titan-zero-scheduling-enquiries-manager' ), 'pending'=>__( 'Pending deliveries', 'titan-zero-scheduling-enquiries-manager' ), 'leased'=>__( 'Leased deliveries', 'titan-zero-scheduling-enquiries-manager' ), 'accepted'=>__( 'Workspace-acknowledged deliveries', 'titan-zero-scheduling-enquiries-manager' ), 'oldest_due'=>__( 'Oldest due (UTC)', 'titan-zero-scheduling-enquiries-manager' ), 'next_run'=>__( 'Next scheduled worker (Unix timestamp)', 'titan-zero-scheduling-enquiries-manager' ) ) as $field => $label ) {
            $value = $data[$field];
            if ( is_bool( $value ) ) { $value = $value ? __( 'Yes', 'titan-zero-scheduling-enquiries-manager' ) : __( 'No', 'titan-zero-scheduling-enquiries-manager' ); }
            echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( null === $value ? __( 'Not available', 'titan-zero-scheduling-enquiries-manager' ) : (string) $value ) . '</td></tr>';
        }
        echo '</tbody></table>';
        if ( self::needs_attention( $data, time() ) ) { echo '<p><strong>' . esc_html__( 'Attention:', 'titan-zero-scheduling-enquiries-manager' ) . '</strong> ' . esc_html__( 'Delivery work exists without a current scheduler.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>'; }
        echo '<p>' . esc_html__( 'WP-Cron requires traffic or an external cron driver. Queue acceptance requires a valid Workspace acknowledgement.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="tzsem_rearm_smart_tasks">';
        wp_nonce_field( 'tzsem_rearm_smart_tasks' );
        submit_button( 'Re-arm missing schedule (no direct delivery)' );
        echo '</form></div>';
    }
}
