<?php
/** Explicit audited Scheduling & Enquiries Manager add-on manifest (Pass 3).
 * Compatibility entries MUST remain until migration and dependent consumers are verified.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class TZSEM_Addon_Loader {
    /** @return array<string,array<string,string>> */
    public static function manifest() {
        return array(
            'bookings/applimit.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'bookings/auto-cancel-pending-status.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'bookings/calendarless-interface.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'bookings/dashboard-box.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'bookings/icalexport.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'core/base.addon.php' => array( 'domain' => 'infrastructure', 'policy' => 'active' ),
            'core/cache.addon.php' => array( 'domain' => 'infrastructure', 'policy' => 'active' ),
            'core/logs.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'core/onboarding.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'core/password.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'core/vertical-packs.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'messaging/email-blacklist.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'messaging/followup.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'messaging/missed-call.addon.php' => array( 'domain' => 'calls', 'policy' => 'active' ),
            'messaging/reminder.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'messaging/sms-button.addon.php' => array( 'domain' => 'calls', 'policy' => 'active' ),
            'messaging/webhook.addon.php' => array( 'domain' => 'bookings', 'policy' => 'active' ),
            'messaging/whatsapp-button.addon.php' => array( 'domain' => 'calls', 'policy' => 'active' ),
        );
    }

    /** Deterministic, explicitly listed PHP files; unlisted files can never load. */
    public static function files( $addons_dir ) {
        $base = rtrim( (string) $addons_dir, '/\\' );
        $files = array();
        foreach ( self::manifest() as $relative => $entry ) {
            if ( ! in_array( $entry['policy'], array( 'active', 'compatibility' ), true ) ) {
                continue;
            }
            $path = $base . '/' . $relative;
            if ( is_file( $path ) ) {
                $files[] = $path;
            }
        }
        return $files;
    }

    /** Booking/call catalog excludes modules awaiting owner migration. */
    public static function catalog_files( $addons_dir ) {
        $base = rtrim( (string) $addons_dir, '/\\' );
        $files = array();
        foreach ( self::manifest() as $relative => $entry ) {
            if ( 'active' === $entry['policy'] && in_array( $entry['domain'], array( 'bookings', 'calls' ), true ) && is_file( $base . '/' . $relative ) ) {
                $files[] = $base . '/' . $relative;
            }
        }
        return $files;
    }
    /** Published add-on IDs; compatibility entries remain loadable but not configurable here. */
    public static function domain_ids() {
        return array(
            'tzsem-appLimit' => 'bookings',
            'tzsem-AutoCancelStatus' => 'bookings',
            'tzsem-SingleDaysSelection' => 'bookings',
            'tzsem-DashboardWidget' => 'bookings',
            'tzsem-iCalExport' => 'bookings',
            'tzsem-Password' => 'bookings',
            'tzsem-EmailBlacklist' => 'bookings',
            'tzsem-FollowUp' => 'bookings',
            'tzsem-Reminder' => 'bookings',
            'tzsem-MissedCall' => 'calls',
            'tzsem-Cache' => 'infrastructure',
            'tzsem-ActivityLogsWidget' => 'bookings',
            'tzsem-Onboarding' => 'bookings',
            'tzsem-VerticalPacks' => 'bookings',
            'tzsem-SMSButton' => 'calls',
            'tzsem-WebHook' => 'bookings',
            'tzsem-WhatsappButton' => 'calls',
        );
    }

    public static function compatibility_ids() {
        // Every former compatibility module is now switchable; none remain.
        return array();
    }

    /** Request-local success flag; the rendering callback never processes a selection. */
    private static $selection_saved = false;

    public static function selection_saved() { return self::$selection_saved; }

    /** Runs only on the registered Add-ons page load, before WordPress sends admin HTML. */
    public static function handle_selection_request() {
        if ( ! is_admin() || ! is_user_logged_in() || ! current_user_can( 'tz_sem_access' ) ) {
            wp_die( esc_html__( 'You cannot manage Scheduling & Enquiries Manager add-ons.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        require_once __DIR__ . '/class-tzsem-request-scalar.php';
        global $tzsem_addons_active_list, $tzsem_addons_objs_list;

        // Add-on selections are state changes: never accept them from query strings.
        if ( isset( $_GET['b'] ) || isset( $_GET['tz_sem_addons_active_list'] ) ) {
            wp_die( esc_html__( 'Add-on changes must be submitted using POST.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        // Only the add-on selection form is handled here. Add-on settings forms post to this page too and check their own nonces.
        if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) && 'save_addons' === tzsem_request_text( 'post', 'tzsem_action' ) ) {
            require_once __DIR__ . '/class-tzsem-admin-write-guard.php';
            TZSEM_Admin_Write_Guard::enforce( 100, 32768 );
            if ( ! current_user_can( 'tz_sem_access' ) || ! is_user_logged_in() ) {
                wp_die( esc_html__( 'Insufficient permission to manage add-ons.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            if ( 'save_addons' !== tzsem_request_text( 'post', 'tzsem_action' ) ||
                 ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_list' ) ) {
                wp_die( esc_html__( 'Invalid add-on change request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            $tzsem_raw_selected = array();
            if ( isset( $_POST['tz_sem_addons_active_list'] ) ) {
                $tzsem_raw_selected = is_array( $_POST['tz_sem_addons_active_list'] )
                    ? array_map( 'sanitize_text_field', wp_unslash( $_POST['tz_sem_addons_active_list'] ) )
                    : false;
            }
            if ( ! is_array( $tzsem_raw_selected ) || count( $tzsem_raw_selected ) > 80 ) {
                wp_die( esc_html__( 'Invalid add-on selection.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
            $tzsem_allowed_addons = TZSEM_Addon_Loader::domain_ids();
            if ( TZSEM_Scoped_Store::company_id() < 1 ) {
                wp_die( esc_html__( 'Select a company before changing add-ons.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            $tzsem_existing_active = TZSEM_Scoped_Store::get( 'tz_sem_addons_active_list', array() );
            $tzsem_local_selected = array();
            foreach ( $tzsem_raw_selected as $tzsem_local_raw_id ) {
                if ( ! is_string( $tzsem_local_raw_id ) || strlen( $tzsem_local_raw_id ) > 128 ) {
                    wp_die( esc_html__( 'Invalid add-on identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                }
                $tzsem_local_id = $tzsem_local_raw_id; // Already unslashed and sanitized when read above.
                if ( ! isset( $tzsem_allowed_addons[ $tzsem_local_id ], $tzsem_addons_objs_list[ $tzsem_local_id ] ) ||
                     ! is_object( $tzsem_addons_objs_list[ $tzsem_local_id ] ) ) {
                    wp_die( esc_html__( 'Unknown add-on identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                }
                $tzsem_cat = (string) $tzsem_addons_objs_list[ $tzsem_local_id ]->category;
                if ( '' === $tzsem_cat || ' ' !== $tzsem_cat[0] ) {
                    wp_die( esc_html__( 'This add-on cannot be enabled in this version.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                }
                if ( ! TZSEM_Addon_Loader::selection_allowed( $tzsem_local_id, $tzsem_existing_active ) ) {
                    wp_die( esc_html__( 'New missed-call automation is not offered. Existing legacy settings are retained.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                }
                $tzsem_local_selected[] = $tzsem_local_id;
            }
            $tzsem_local_selected = TZSEM_Addon_Loader::preserve_compatibility_selections( $tzsem_existing_active, array_values( array_unique( $tzsem_local_selected ) ) );
            if ( false === TZSEM_Scoped_Store::update( 'tz_sem_addons_active_list', $tzsem_local_selected ) ) {
                // A no-op update is allowed only if persisted selections match the intended value.
                $tzsem_saved = TZSEM_Scoped_Store::get( 'tz_sem_addons_active_list', array() );
                if ( $tzsem_saved !== $tzsem_local_selected ) {
                    wp_die( esc_html__( 'Unable to save add-on settings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 500 ) );
                }
            }
            $tzsem_addons_active_list = TZSEM_Scoped_Store::get( 'tz_sem_addons_active_list', array() );
            self::$selection_saved = true;
        }
    }

    /** Legacy missed-call integrations remain manageable only while already enabled. */
    public static function selection_allowed( $id, $existing ) {
        return 'tzsem-MissedCall' !== $id || ( is_array( $existing ) && in_array( 'tzsem-MissedCall', $existing, true ) );
    }

    /** Existing transitional selections must survive a catalog-only save. */
    public static function preserve_compatibility_selections( $existing, $selected ) {
        $existing = is_array( $existing ) ? $existing : array();
        $selected = is_array( $selected ) ? $selected : array();
        $allowed = array_keys( self::domain_ids() );
        $compatibility = self::compatibility_ids();
        $visible = array_values( array_filter( array_intersect( $allowed, $selected ), static function ( $id ) use ( $existing ) {
            return self::selection_allowed( $id, $existing );
        } ) );
        $retained = array_values( array_intersect( $compatibility, $existing ) );
        return array_values( array_unique( array_merge( $visible, $retained ) ) );
    }

}
