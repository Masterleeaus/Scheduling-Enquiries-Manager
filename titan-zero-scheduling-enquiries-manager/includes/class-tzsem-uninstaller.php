<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall touches plugin-owned tables and options directly. Identifiers are bound with %i or come from fixed lists.
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Data lifecycle for uninstall.php. Loaded only when the plugin is deleted.
 *
 * Every uninstall, on every site of a network:
 *   - removes the plugin's scheduled events,
 *   - removes its transients (cache, captcha, rate limits, short-lived sign-in tokens),
 *   - removes the calendar invitation files it wrote to its uploads folder.
 *
 * Only when wp-config.php defines TZ_DELETE_DATA_ON_UNINSTALL as true, on every site:
 *   - drops the plugin's own tables (TZSEM_Tables::owned() plus the standalone and legacy tables below),
 *   - deletes the plugin's options: settings, business profile, add-on state, and credentials.
 *
 * Never, under any setting: Workspace-owned tables (tz_customers, tz_sites, tz_services, tz_staff, tz_audit),
 * see TZSEM_Tables::is_external_owner(). The legacy name tzsem_customers maps to tz_customers and is excluded.
 */
final class TZSEM_Uninstaller {

    /**
     * Option-name prefixes the plugin owns. tz_sem_ and tzsem_ are the settings families.
     * tzsem_ covers the AI connector and its secret, outbox state, pipeline labels, schema versions and
     * local business settings.
     */
    const OPTION_PREFIXES = array( 'tz_sem_', 'tzsem_', self::PRE_RENAME_UNDERSCORED, self::PRE_RENAME_SHORT, self::PRE_RENAME_LONG );

    /** Transient-name prefixes. tzsem- is the captcha form. */
    const TRANSIENT_PREFIXES = array( 'tz_sem_', 'tzsem_', 'tzsem-', self::PRE_RENAME_UNDERSCORED, self::PRE_RENAME_SHORT, self::PRE_RENAME_LONG );

    /**
     * Prefixes from before the identifier rename. TZSEM_Legacy_Import copies data saved under them and never deletes
     * it, so uninstall removes those copies too. Written in pieces so tools/rebrand/rename-internal.py leaves them as they are.
     */
    const PRE_RENAME_UNDERSCORED = 'tz' . '_fd_';
    const PRE_RENAME_SHORT       = 'tz' . 'fd_';
    const PRE_RENAME_LONG        = 'titan_zero_' . 'front' . '_desk_';

    /** Plugin-owned tables outside TZSEM_Tables::owned(). Bare names. */
    const EXTRA_TABLES = array(
        'tzsem_local_customers',
        'tzsem_local_services',
        'tzsem_customer_event_outbox',
    );

    /**
     * Earlier table names from before the tz_ rename. Read from TZSEM_Tables::MIGRATION, but tzsem_customers
     * is the shell's customers table, so it is never listed here.
     */
    const LEGACY_TABLES = array(
        'tzsem_forms',
        'tzsem_messages',
        'tzsem_cache',
        'tzsem_icalexport',
        'tzsem_SingleDaysSelection',
        'tzsem_pipeline',
        'tzsem_pipeline_events',
        'tzsem_addon_records',
    );

    /** Credentials, link state, locks and drafts. Removed on every uninstall, even without the data opt-in (ported from main). */
    const ALWAYS_OPTIONS = array(
        'tzsem_ai_connector_secret',
        'tzsem_ai_connector',
        'tzsem_hosted_ai_consent',
        'tz_sem_ai_consent',
        'tz_sem_ai_api_key',
        'tz_sem_ai_local_key',
        'tzsem_ai_budget_lock',
        'tzsem_ai_binding_epoch',
        'tzsem_ai_unauthorised_probe',
        'tzsem_ai_last_service_error',
        'tz_sem_migration_lock_v1',
        'tz_sem_setup_draft',
    );

    /** Earlier chat table kept for the privacy exporter and eraser (class-tzsem-legacy-privacy.php). Dropped only on opt-in (ported from main). */
    const LEGACY_CHAT_TABLE = 'tz_ai_conversations';

    /** Option that stores the cursor of a background worker. Always removed. */
    const CURSOR_OPTION = 'tzsem_customer_event_company_cursor_v1';

    /** Subfolder of the uploads directory that holds the plugin's generated files. */
    const UPLOAD_SUBDIR = 'titan-zero-scheduling-enquiries-manager';

    /** Pattern of the calendar invitation files the plugin writes. */
    const INVITATION_GLOB = 'tzsem-booking_*.ics';

    /**
     * Bare names of every table opt-in uninstall drops, after the Workspace guard.
     *
     * @return string[]
     */
    public static function tables_to_drop() {
        $names = array_merge( TZSEM_Tables::owned(), self::EXTRA_TABLES, self::LEGACY_TABLES );
        $names = array_values( array_unique( $names ) );
        $out   = array();
        foreach ( $names as $bare ) {
            if ( TZSEM_Tables::is_external_owner( $bare ) ) { continue; }
            if ( 1 !== preg_match( '/^(tz|tzsem)_[A-Za-z0-9_]+$/D', $bare ) ) { continue; }
            $out[] = $bare;
        }
        return $out;
    }

    /**
     * The same tables under their names from before the identifier rename (see the PRE_RENAME_ prefixes above).
     *
     * @return string[]
     */
    public static function old_name_tables_to_drop() {
        $out = array();
        foreach ( self::tables_to_drop() as $bare ) {
            if ( 0 === strpos( $bare, 'tzsem_' ) ) {
                $out[] = self::PRE_RENAME_SHORT . substr( $bare, 6 );
            } elseif ( 0 === strpos( $bare, 'tz_sem_' ) ) {
                $out[] = self::PRE_RENAME_UNDERSCORED . substr( $bare, 7 );
            }
        }
        return $out;
    }

    /**
     * Run the plan for every site in the network, or for the single site.
     * WordPress runs uninstall.php once per plugin, so a network uninstall must visit each blog.
     *
     * @param bool $opt_in True only when TZ_DELETE_DATA_ON_UNINSTALL is defined as true.
     */
    public static function uninstall_network( $opt_in ) {
        if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
            self::uninstall_site( (bool) $opt_in );
            return;
        }
        $ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
        if ( ! is_array( $ids ) || empty( $ids ) ) {
            $ids = array( get_current_blog_id() );
        }
        foreach ( $ids as $blog_id ) {
            switch_to_blog( (int) $blog_id );
            try {
                self::uninstall_site( (bool) $opt_in );
            } finally {
                restore_current_blog();
            }
        }
    }

    /**
     * Run the plan for the current blog. Expects the blog context to be set by the caller.
     *
     * @param bool $opt_in True only when the owner opted in to data erasure.
     */
    public static function uninstall_site( $opt_in ) {
        global $wpdb;

        // Always: scheduled events, transients, generated files.
        require_once __DIR__ . '/class-tzsem-connected-booking-recovery.php';
        TZSEM_Connected_Booking_Recovery::purge_all();
        require_once __DIR__ . '/class-tzsem-portal-identity-store.php';
        TZSEM_Portal_Identity_Store::purge_all();
        self::clear_scheduled_events();
        self::delete_transients( $wpdb );
        delete_option( self::CURSOR_OPTION );
        self::delete_invitation_files();
        self::delete_always_options( $wpdb );

        if ( true !== $opt_in ) { return; }

        // Opt-in: customer photos first (their folder name is an option), then tables, then options.
        if ( ! class_exists( 'TZSEM_Booking_Uploads' ) && file_exists( __DIR__ . '/class-tzsem-booking-uploads.php' ) ) {
            require_once __DIR__ . '/class-tzsem-booking-uploads.php';
        }
        if ( class_exists( 'TZSEM_Booking_Uploads' ) && ! TZSEM_Booking_Uploads::delete_all() ) {
            wp_die( esc_html__( 'Photo storage could not be erased safely. Booking records and recovery options have been retained. Resolve the private storage configuration before retrying deletion.', 'titan-zero-scheduling-enquiries-manager' ) );
        }

        // Opt-in: tables first, then options. Dropping tables does not depend on the options.
        foreach ( self::tables_to_drop() as $bare ) {
            $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $bare ) );
        }
        foreach ( self::old_name_tables_to_drop() as $bare ) {
            $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $bare ) );
        }
        $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . self::LEGACY_CHAT_TABLE ) );
        self::delete_options( $wpdb );
        self::delete_user_notice_flags( $wpdb );
    }

    /**
     * Credentials, link state and locks: always removed by exact name, so a sealed AI secret never outlives the plugin.
     * Rate-limit counters (tzsem_rl_ rows) are removed with the other settings on opt-in.
     */
    private static function delete_always_options( $wpdb ) {
        foreach ( self::ALWAYS_OPTIONS as $option ) {
            delete_option( $option );
        }
    }

    /** Dismissed admin-notice flags are per-user meta. Only the plugin's own keys are removed. */
    private static function delete_user_notice_flags( $wpdb ) {
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( 'tz_sem_notice_dismissed_' ) . '%' ) );
    }

    /** Remove every queued event for each hook the plugin schedules. */
    private static function clear_scheduled_events() {
        require_once __DIR__ . '/tzsem-cron-clear.php';
        $hooks = include __DIR__ . '/tzsem-cron-hooks.php';
        foreach ( (array) $hooks as $hook ) {
            tzsem_unschedule_all_events( $hook );
        }
    }

    /** Delete the plugin's transients and their timeout rows. */
    private static function delete_transients( $wpdb ) {
        foreach ( self::TRANSIENT_PREFIXES as $prefix ) {
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                $wpdb->esc_like( '_transient_' . $prefix ) . '%',
                $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
            ) );
        }
    }

    /** Delete every option whose name starts with one of the plugin's prefixes. */
    private static function delete_options( $wpdb ) {
        foreach ( self::OPTION_PREFIXES as $prefix ) {
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( $prefix ) . '%'
            ) );
        }
    }

    /** Remove the calendar invitation files from the plugin's uploads folder only. */
    private static function delete_invitation_files() {
        $uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : array();
        $base    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
        if ( '' === $base ) { return; }
        $files = glob( rtrim( $base, '/\\' ) . '/' . self::UPLOAD_SUBDIR . '/' . self::INVITATION_GLOB );
        foreach ( (array) $files as $file ) {
            if ( is_file( $file ) ) { wp_delete_file( $file ); }
        }
    }
}
