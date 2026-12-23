<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the plugin's own calendar table for the active company; values are bound with prepare() and %i.
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * The local automations on the Smart Tasks page (issue #580, box 2): which ones are on, when they run, a switch for
 * each add-on, and a link to each calendar's own settings. Everything here reads and writes this site's own settings;
 * the page and its switch make no outside request.
 */
final class TZSEM_Smart_Task_Automations {
    const ACTION = 'tzsem_smart_task_automation_switch';
    const NONCE  = 'tzsem_smart_task_automation_switch';

    public static function boot() {
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_switch' ) );
    }

    /** The add-ons this page can switch: id => settings key, the class whose defaults() hold the timing, and the timing words. */
    public static function addons() {
        return array(
            'tzsem-Reminder'         => array( 'key' => 'reminder', 'class' => 'TZSEM_Reminder', 'timing' => 'before', 'title' => __( 'Reminder emails', 'titan-zero-scheduling-enquiries-manager' ), 'what' => __( 'Emails the customer before each approved appointment.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'tzsem-FollowUp'         => array( 'key' => 'followup', 'class' => 'TZSEM_FollowUp', 'timing' => 'after', 'title' => __( 'Follow-up emails', 'titan-zero-scheduling-enquiries-manager' ), 'what' => __( 'Emails the customer after each appointment ends.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'tzsem-AutoCancelStatus' => array( 'key' => 'autocancel', 'class' => 'TZSEM_AutoCancelStatusManagement', 'timing' => 'pending', 'title' => __( 'Cancel unapproved bookings', 'titan-zero-scheduling-enquiries-manager' ), 'what' => __( 'Cancels a pending booking that nobody approves in time.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'tzsem-MissedCall'       => array( 'key' => 'missed_call', 'class' => 'TZSEM_MissedCall', 'timing' => '', 'title' => __( 'Missed-call text-back', 'titan-zero-scheduling-enquiries-manager' ), 'what' => __( 'Texts a booking link to a caller you missed, through the outside SMS gateway you set up in its settings. Nothing is sent until you set one up.', 'titan-zero-scheduling-enquiries-manager' ) ),
        );
    }

    /**
     * The bundled add-on files load only when an add-on is on or on the plugin's own pages. Load them here too, as the
     * Add-ons page does, so this page can read their defaults and switch one on. Each add-on still registers its hooks
     * only when it is on.
     */
    public static function load_addons() {
        global $tzsem_addons_objs_list;
        if ( is_array( $tzsem_addons_objs_list ) && array() === array_diff_key( self::addons(), $tzsem_addons_objs_list ) ) { return; }
        if ( ! class_exists( 'TZSEM_Addon_Loader' ) ) { return; }
        foreach ( TZSEM_Addon_Loader::files( dirname( __DIR__ ) . '/addons' ) as $file ) { require_once $file; }
    }

    public static function active_list() {
        $list = class_exists( 'TZSEM_Scoped_Store' ) ? TZSEM_Scoped_Store::get( 'tz_sem_addons_active_list', array() ) : array();
        return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
    }

    /** The list after one switch, or null if this add-on cannot be switched here. Keeps every other selection. */
    public static function switched_list( array $existing, $id, $on ) {
        global $tzsem_addons_objs_list;
        $addons = self::addons();
        if ( ! is_string( $id ) || ! isset( $addons[ $id ] ) || ! is_bool( $on ) || ! class_exists( 'TZSEM_Addon_Loader' ) ) { return null; }
        $allowed = TZSEM_Addon_Loader::domain_ids();
        if ( ! isset( $allowed[ $id ] ) ) { return null; }
        // The same rule as the Add-ons page: only add-ons included in this version can be switched on.
        if ( $on ) {
            $obj = is_array( $tzsem_addons_objs_list ) && isset( $tzsem_addons_objs_list[ $id ] ) ? $tzsem_addons_objs_list[ $id ] : null;
            $cat = is_object( $obj ) && isset( $obj->category ) ? (string) $obj->category : '';
            if ( '' === $cat || ' ' !== $cat[0] ) { return null; }
        }
        $selected = array_values( array_diff( $existing, array( $id ) ) );
        if ( $on ) { $selected[] = $id; }
        return TZSEM_Addon_Loader::preserve_compatibility_selections( $existing, array_values( array_unique( $selected ) ) );
    }

    /** Admin-post: switch one add-on on or off for the active company. POST, capability, nonce and size are checked. */
    public static function handle_switch() {
        if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
            wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'tz_sem_access' ) ) {
            wp_die( esc_html__( 'Not authorised', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        require_once __DIR__ . '/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce( 10, 4096 );
        check_admin_referer( self::NONCE );
        if ( ! TZSEM_Operations_Monitor::company_id() ) {
            wp_die( esc_html__( 'No active company selected.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        $id  = isset( $_POST['addon'] ) && is_string( $_POST['addon'] ) ? sanitize_text_field( wp_unslash( $_POST['addon'] ) ) : '';
        $raw = isset( $_POST['state'] ) && is_string( $_POST['state'] ) ? sanitize_key( wp_unslash( $_POST['state'] ) ) : '';
        if ( 'on' !== $raw && 'off' !== $raw ) {
            wp_die( esc_html__( 'Invalid switch.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        self::load_addons();
        $existing = self::active_list();
        $next     = self::switched_list( $existing, $id, 'on' === $raw );
        if ( null === $next ) {
            wp_die( esc_html__( 'This automation cannot be switched here.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        if ( false === TZSEM_Scoped_Store::update( 'tz_sem_addons_active_list', $next ) && self::active_list() !== $next ) {
            wp_die( esc_html__( 'Unable to save add-on settings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 500 ) );
        }
        wp_safe_redirect( add_query_arg( array( 'page' => TZSEM_Operations_Monitor::PAGE, 'automation' => 'saved' ), admin_url( 'tools.php' ) ) );
        exit;
    }

    /** The calendars of the active company: id => name. */
    public static function calendars( $company ) {
        global $wpdb;
        if ( ! is_int( $company ) || $company < 1 || ! is_object( $wpdb ) || ! class_exists( 'TZSEM_Tables' ) ) { return array(); }
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, form_name FROM %i WHERE company_id=%d ORDER BY id ASC LIMIT 200', $wpdb->prefix . TZSEM_Tables::FORMS, $company ), ARRAY_A );
        $out  = array();
        foreach ( (array) $rows as $row ) { $out[ (int) $row['id'] ] = (string) $row['form_name']; }
        return $out;
    }

    /** Words for one add-on's timing value. */
    public static function timing_text( $timing, $hours ) {
        $hours = (int) $hours;
        if ( '' === $timing ) { return __( 'When a call is missed', 'titan-zero-scheduling-enquiries-manager' ); }
        if ( $hours <= 0 ) { return __( 'Off (0 hours)', 'titan-zero-scheduling-enquiries-manager' ); }
        /* translators: %d: number of hours. */
        $n = sprintf( _n( '%d hour', '%d hours', $hours, 'titan-zero-scheduling-enquiries-manager' ), $hours );
        if ( 'before' === $timing ) {
            /* translators: %s: a number of hours, for example "24 hours". */
            return sprintf( __( '%s before the appointment', 'titan-zero-scheduling-enquiries-manager' ), $n );
        }
        if ( 'after' === $timing ) {
            /* translators: %s: a number of hours, for example "24 hours". */
            return sprintf( __( '%s after the appointment ends', 'titan-zero-scheduling-enquiries-manager' ), $n );
        }
        /* translators: %s: a number of hours, for example "24 hours". */
        return sprintf( __( 'After %s pending', 'titan-zero-scheduling-enquiries-manager' ), $n );
    }

    private static function defaults_for( array $addon ) {
        $class = $addon['class'];
        return class_exists( $class ) && method_exists( $class, 'defaults' ) ? (array) call_user_func( array( $class, 'defaults' ) ) : array( 'hours' => 0 );
    }

    public static function render_section( $company ) {
        if ( ! is_int( $company ) || $company < 1 || ! current_user_can( 'manage_options' ) ) { return; }
        self::load_addons();
        $active    = self::active_list();
        $calendars = self::calendars( $company );
        $addons_url = admin_url( 'admin.php?page=' . ( class_exists( 'TZSEM_Admin_Menu' ) ? TZSEM_Admin_Menu::ADDONS : 'tzsem_addons' ) );
        echo '<h2>' . esc_html__( 'Local automations', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p>' . esc_html__( 'These run on this site, except that missed-call text-back sends its texts through the SMS gateway you choose. Each finished booking outcome (confirmed, cancelled, moved, reminder sent) is also recorded once as a Smart Task here; that recording is always on and stays on this site on Free.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice after the switch redirect.
        if ( isset( $_GET['automation'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['automation'] ) ) ) {
            echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Automation switched.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        }
        echo '<table class="widefat striped tzsem-local-automations"><thead><tr><th scope="col">' . esc_html__( 'Automation', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'State', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Default timing', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Switch', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
        foreach ( self::addons() as $id => $addon ) {
            $on       = in_array( $id, $active, true );
            $defaults = self::defaults_for( $addon );
            $global   = class_exists( 'TZSEM_Addon_Support' ) ? TZSEM_Addon_Support::global_settings( $addon['key'], $defaults ) : $defaults;
            echo '<tr><th scope="row">' . esc_html( $addon['title'] ) . '<br><span class="description">' . esc_html( $addon['what'] ) . '</span></th>';
            echo '<td>' . esc_html( $on ? __( 'On', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Off', 'titan-zero-scheduling-enquiries-manager' ) ) . '</td>';
            echo '<td>' . esc_html( self::timing_text( $addon['timing'], $global['hours'] ?? 0 ) ) . '</td><td>';
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
            echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="addon" value="' . esc_attr( $id ) . '"><input type="hidden" name="state" value="' . esc_attr( $on ? 'off' : 'on' ) . '">';
            // One form per row: write the nonce without an id, so the page has no repeated id.
            echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '">';
            wp_referer_field();
            /* translators: %s: automation name. */
            $label = sprintf( $on ? __( 'Turn off %s', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Turn on %s', 'titan-zero-scheduling-enquiries-manager' ), $addon['title'] );
            echo '<button type="submit" class="button" aria-label="' . esc_attr( $label ) . '">' . esc_html( $on ? __( 'Turn off', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Turn on', 'titan-zero-scheduling-enquiries-manager' ) ) . '</button></form></td></tr>';
        }
        $alert_on = class_exists( 'TZSEM_Enquiry_Triage' ) && '1' === (string) get_option( TZSEM_Enquiry_Triage::ALERT_OPTION, '0' );
        $enquiries = admin_url( 'admin.php?page=' . ( class_exists( 'TZSEM_Admin_Menu' ) ? TZSEM_Admin_Menu::ENQUIRIES : 'tzsem-enquiries' ) );
        echo '<tr><th scope="row">' . esc_html__( 'Urgent enquiry alert', 'titan-zero-scheduling-enquiries-manager' ) . '<br><span class="description">' . esc_html__( 'Emails the site admin when a rule marks an enquiry urgent.', 'titan-zero-scheduling-enquiries-manager' ) . '</span></th>';
        echo '<td>' . esc_html( $alert_on ? __( 'On', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Off', 'titan-zero-scheduling-enquiries-manager' ) ) . '</td><td>' . esc_html__( 'At most one email every 15 minutes', 'titan-zero-scheduling-enquiries-manager' ) . '</td>';
        echo '<td><a href="' . esc_url( $enquiries ) . '">' . esc_html__( 'Change on the Enquiries screen', 'titan-zero-scheduling-enquiries-manager' ) . '</a></td></tr>';
        $rules = class_exists( 'TZSEM_Enquiry_Triage' ) ? count( (array) TZSEM_Enquiry_Triage::route_rules( $company ) ) : 0;
        echo '<tr><th scope="row">' . esc_html__( 'Enquiry routing rules', 'titan-zero-scheduling-enquiries-manager' ) . '<br><span class="description">' . esc_html__( 'Rules that sort enquiries by keyword. There is no editor for them yet.', 'titan-zero-scheduling-enquiries-manager' ) . '</span></th>';
        /* translators: %d: number of saved rules. */
        echo '<td>' . esc_html( sprintf( _n( '%d rule saved', '%d rules saved', $rules, 'titan-zero-scheduling-enquiries-manager' ), $rules ) ) . '</td><td>' . esc_html__( 'When an enquiry arrives', 'titan-zero-scheduling-enquiries-manager' ) . '</td><td>&mdash;</td></tr>';
        echo '</tbody></table>';
        echo '<p><a href="' . esc_url( $addons_url ) . '">' . esc_html__( 'All add-ons and their default settings', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';

        echo '<h3>' . esc_html__( 'Timing for each calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
        if ( array() === $calendars ) {
            echo '<p>' . esc_html__( 'This company has no calendars yet.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            return;
        }
        echo '<p>' . esc_html__( 'A calendar uses the default timing until its own settings change it. A switched-off automation does not run, whatever its timing.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        echo '<div class="tzsem-table-wrap"><table class="widefat striped tzsem-calendar-automations"><thead><tr><th scope="col">' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        $timed = array_filter( self::addons(), static function ( $a ) { return '' !== $a['timing']; } );
        foreach ( $timed as $addon ) { echo '<th scope="col">' . esc_html( $addon['title'] ) . '</th>'; }
        echo '<th scope="col">' . esc_html__( 'Settings', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
        foreach ( $calendars as $cal_id => $name ) {
            echo '<tr><th scope="row">' . esc_html( '' !== $name ? $name : '#' . $cal_id ) . '</th>';
            foreach ( $timed as $id => $addon ) {
                $values = class_exists( 'TZSEM_Addon_Support' ) ? TZSEM_Addon_Support::form_settings( $addon['key'], $cal_id, self::defaults_for( $addon ) ) : array();
                $text   = self::timing_text( $addon['timing'], $values['hours'] ?? 0 );
                if ( ! in_array( $id, $active, true ) ) { $text .= ' (' . __( 'switched off', 'titan-zero-scheduling-enquiries-manager' ) . ')'; }
                echo '<td>' . esc_html( $text ) . '</td>';
            }
            /* translators: %s: calendar name. */
            $aria = sprintf( __( 'Settings for %s', 'titan-zero-scheduling-enquiries-manager' ), '' !== $name ? $name : '#' . $cal_id );
            echo '<td><a href="' . esc_url( add_query_arg( array( 'page' => 'tzsem', 'cal' => $cal_id ), admin_url( 'admin.php' ) ) ) . '" aria-label="' . esc_attr( $aria ) . '">' . esc_html__( 'Calendar settings', 'titan-zero-scheduling-enquiries-manager' ) . '</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
