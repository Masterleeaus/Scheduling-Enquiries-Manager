<?php
/**
 * Scheduling & Enquiries Manager local infrastructure. Loads the plugin's own standalone classes; no other plugin is required.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class TZSEM_Standalone_Runtime {
    private static $booted = false;
    public static function boot() {
        if ( self::$booted ) { return; }
        self::$booted = true;
        require_once __DIR__ . '/class-tzsem-local-business.php';
        require_once __DIR__ . '/class-tzsem-scoped-store.php';
        require_once __DIR__ . '/class-tzsem-local-customers.php';
        require_once __DIR__ . '/class-tzsem-local-audit.php';
        add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ), 2 );
        require_once __DIR__ . '/class-tzsem-local-services.php';
        require_once __DIR__ . '/class-tzsem-local-money.php';
        require_once __DIR__ . '/class-tzsem-legacy-compat.php';
        require_once __DIR__ . '/class-tzsem-local-brand.php';
    }
    /** Upgrade existing standalone sites without requiring plugin reactivation. */
    public static function maybe_upgrade() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        if ( version_compare( (string) get_option( 'tzsem_local_schema_version', '0' ), '4', '>=' ) ) { return; }
        self::install();
    }
    public static function install() {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        TZSEM_Local_Customers::install();
        TZSEM_Local_Services::install();
        if ( ! TZSEM_Local_Audit::install() ) { return; }
        // Schema 4: the finished Smart Task table, for sites updated in place without reactivation.
        if ( class_exists( 'TZSEM_Smart_Task_Outbox' ) && ! TZSEM_Smart_Task_Outbox::create_schema() ) { return; }
        update_option( 'tzsem_local_schema_version', '4', false );
    }
}
