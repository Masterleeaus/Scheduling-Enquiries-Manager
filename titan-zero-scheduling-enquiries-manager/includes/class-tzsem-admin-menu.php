<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom tables. Live transactional data must not be served from cache; values are bound with prepare() or %i placeholders.
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( defined( 'ABSPATH' ) ) { require_once __DIR__ . '/class-tzsem-request-scalar.php'; }
require_once __DIR__ . '/class-tzsem-request-value.php';

/**
 * Standalone Scheduling & Enquiries Manager administration routes.
 *
 * All primary pages live under Scheduling & Enquiries Manager in the native WordPress sidebar.
 */
final class TZSEM_Admin_Menu {
    const PARENT   = 'tzsem';
    const CALENDAR = 'tz_sem_calendar';
    // Standalone native customer administration; other CRM integrations are optional.
    const CUSTOMERS = 'tz-customers';
    const BOOKINGS = 'tz_sem_bookings';
    const SERVICES = 'tz_sem_services';
    const ENQUIRIES = 'tz_sem_enquiries';
    const ADDONS   = 'tz_sem_addons';
    const SETTINGS = 'tz_sem_settings';
    const HELP     = 'tz_sem_support';
    const EMAILS   = 'tzsem-status-update-emails';
    const PREVIEW  = 'tzsem-scheduling-preview';
    const SETUP    = 'tzsem-setup';
    const PACKS    = 'tzsem-packs';
    const WORKERS  = 'tzsem-resources';
    const EQUIPMENT = 'tzsem-equipment';
    const LOCATIONS = 'tzsem-locations';
    const PIPELINE = TZSEM_Tables::PIPELINE;
    /** Shared primary destinations for the native menu order and the UI pack. WordPress registers and authorizes each route separately. */
    public static function primary_navigation() {
        return array(
            array( 'page' => 'tzsem', 'label' => __( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tz_sem_bookings', 'label' => __( 'Bookings', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tz_sem_calendar', 'label' => __( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tz_sem_enquiries', 'label' => __( 'Enquiries', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tz-customers', 'label' => __( 'Customers', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tz_sem_services', 'label' => __( 'Services', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tz_pipeline', 'label' => __( 'Pipeline', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tzsem-resources', 'label' => __( 'Workers', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tzsem-equipment', 'label' => __( 'Equipment & rooms', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tzsem-locations', 'label' => __( 'Locations', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tzsem-location-access', 'label' => __( 'Location access & policies', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'manage_options' ),
            array( 'page' => 'tzsem-customer-portal-manager', 'label' => __( 'Forms & portal', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tzsem-ai-services', 'label' => __( 'Intelligence', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tzsem-booking-report', 'label' => __( 'Booking report', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'manage_options' ),
            array( 'page' => 'tz_sem_addons', 'label' => __( 'Add-ons', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
            array( 'page' => 'tz_sem_settings', 'label' => __( 'Settings', 'titan-zero-scheduling-enquiries-manager' ), 'cap' => 'tz_sem_access' ),
        );
    }

    /**
     * Screens added by other parts of the plugin, placed after the primary destination they belong with (#558).
     * Without this they were listed after Settings in whatever order they registered.
     */
    public static function menu_groups() {
        return array(
            self::PARENT                    => array( 'tzsem-get-started' ),
            self::BOOKINGS                  => array( 'tzsem-local-waitlist' ),
            'tzsem-customer-portal-manager' => array( 'tzsem-connected-booking' ),
            'tzsem-ai-services'             => array( 'tzsem-paid-ai-workspace', 'tzsem-agent-receipts', 'tzsem-faq-answers', 'tzsem-native-faq', 'tzsem-ai-gaps', 'tzsem-ai-faq-review', 'tzsem-ai-summaries', 'tzsem-ai-languages', 'tzsem-monthly-insights' ),
            'tzsem-booking-report'          => array( 'tzsem-smart-task-health', 'tzsem-staff-access' ),
            self::SETTINGS                  => array( self::HELP ),
        );
    }

    /** Standalone Scheduling & Enquiries Manager navigation order. */
    public static function main_menu_order() {
        $groups      = self::menu_groups();
        $tzsem_order = array();
        foreach ( array_column( self::primary_navigation(), 'page' ) as $page ) {
            $tzsem_order[] = $page;
            if ( isset( $groups[ $page ] ) ) {
                foreach ( $groups[ $page ] as $extra ) { $tzsem_order[] = $extra; }
            }
        }
        $tzsem_order = array_merge( $tzsem_order, array( self::EMAILS, self::PREVIEW, self::SETUP, self::PACKS ) );
        $tzsem_order = apply_filters( 'tzsem_admin_menu_order', $tzsem_order );
        return $tzsem_order;
    }

    public static function register() {
        add_action( 'admin_menu', array( __CLASS__, 'add_pages' ), 11 );
        add_action( 'admin_menu', array( __CLASS__, 'reorder_menu' ), 9999 );
        // Vertical Packs route (see load_packs_page). Runs after the add-on's own menu hook (116) and only adds the route if that did not.
        add_action( 'admin_menu', array( __CLASS__, 'add_packs_route' ), 120 );
        add_action( 'admin_init', array( __CLASS__, 'load_packs_page' ) );
        add_filter( 'parent_file', array( __CLASS__, 'highlight_parent' ) );
        add_action( 'admin_init', array( __CLASS__, 'redirect_legacy_routes' ) );
        add_action( 'admin_init', array( __CLASS__, 'hidden_setup_title' ) );
        add_action( 'admin_init', array( __CLASS__, 'hidden_page_titles' ) );
        add_action( 'admin_post_tz_sem_service_create', array( __CLASS__, 'create_service' ) );
        add_action( 'admin_post_tz_sem_service_update', array( __CLASS__, 'update_service' ) );
        add_action( 'admin_post_tz_sem_service_archive', array( __CLASS__, 'archive_service' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_navigation_script' ) );
    }

    /**
     * Vertical Packs is an add-on file. The boot loader reads that file only on a few pages, and the add-on
     * registers its menu route only when it is switched on. Without a route WordPress answers 403. These helpers
     * reuse the add-on's own object, handlers and render method; nothing is copied.
     */
    private static function packs_addon() {
        global $tzsem_addons_objs_list;
        if ( ! class_exists( 'TZSEM_Vertical_Packs' ) ) {
            $file = dirname( __DIR__ ) . '/addons/core/vertical-packs.addon.php';
            if ( ! is_file( $file ) ) { return null; }
            require_once $file;
        }
        $key = 'tzsem-VerticalPacks';
        $obj = ( isset( $tzsem_addons_objs_list[ $key ] ) && is_object( $tzsem_addons_objs_list[ $key ] ) ) ? $tzsem_addons_objs_list[ $key ] : null;
        // The add-on switch decides. The object is kept even when the add-on is off, so its handlers must not be reachable then.
        if ( null === $obj || ! method_exists( $obj, 'addon_is_active' ) || ! $obj->addon_is_active() ) { return null; }
        return $obj;
    }

    /** On the packs page, runs the add-on's POST and GET handlers when the add-on did not hook them itself. */
    public static function load_packs_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing value; the add-on's handlers check their own nonces.
        $page = isset( $_GET['page'] ) ? sanitize_key( tzsem_request_text( 'get', 'page' ) ) : '';
        if ( self::PACKS !== $page || ! current_user_can( 'tz_sem_access' ) ) { return; }
        $obj = self::packs_addon();
        if ( ! $obj ) { return; }
        if ( ! has_action( 'admin_init', array( $obj, 'handle_actions' ) ) ) { $obj->handle_actions(); }
        if ( ! has_action( 'admin_init', array( $obj, 'save_vars' ) ) ) { $obj->save_vars(); }
        if ( ! has_action( 'admin_enqueue_scripts', array( $obj, 'enqueue_packs_assets' ) ) ) { $obj->enqueue_packs_assets( '' ); }
    }

    /** Hidden route for the packs page, added only when the add-on has not added one. */
    public static function add_packs_route() {
        if ( has_action( 'admin_page_' . self::PACKS ) ) { return; }
        add_submenu_page( '', __( 'Industry packs', 'titan-zero-scheduling-enquiries-manager' ), __( 'Industry packs', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::PACKS, array( __CLASS__, 'page_packs' ) );
    }

    /** Renders the Vertical Packs page through the add-on's own render(). */
    public static function page_packs() {
        $obj = self::packs_addon();
        if ( ! $obj || ! method_exists( $obj, 'render' ) ) {
            wp_die( esc_html__( 'Vertical Packs is switched off. Switch it on under Add-ons to use it.', 'titan-zero-scheduling-enquiries-manager' ) );
        }
        $obj->render();
    }

    /** Keeps the selected Settings subtab highlighted when navigation uses a URL fragment. */
    public static function enqueue_navigation_script() {
        if ( ! class_exists( 'TZSEM_Admin_Layout' ) || ! TZSEM_Admin_Layout::is_scheduling_screen() ) { return; }
        wp_enqueue_script( 'wp-util' );
        wp_add_inline_script( 'wp-util', "(function(){function sync(){var hash=window.location.hash.slice(1);if(!hash){return;}var links=document.querySelectorAll('[data-tzsem-hash]');links.forEach(function(link){var active=link.getAttribute('data-tzsem-hash')===hash;link.classList.toggle('is-active',active);if(active){link.setAttribute('aria-current','page');}else{link.removeAttribute('aria-current');}});}document.addEventListener('DOMContentLoaded',sync);window.addEventListener('hashchange',sync);}());" );
        // Service archive confirmation is attached through WordPress's script API, not an inline HTML handler.
        wp_add_inline_script( 'wp-util', "document.addEventListener('submit',function(event){var form=event.target;if(!form||!form.matches||!form.matches('form[data-tzsem-confirm-archive]')){return;}var message=form.getAttribute('data-tzsem-confirm-archive');if(message&&!window.confirm(message)){event.preventDefault();}},true);" );
    }

    /** Both portal links deliberately open the shared booking/customer portal page builder. */
    public static function customer_portal_builder() {
        self::portal_builder();
    }

    public static function portal_builder() {
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'Access denied.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        if ( class_exists( 'TZSEM_Client_Portal' ) ) {
            ( new TZSEM_Client_Portal() )->render_builder_page();
            return;
        }
        wp_die( esc_html__( 'The portal builder is unavailable.', 'titan-zero-scheduling-enquiries-manager' ) );
    }

    /** Wraps an existing screen callback with the Scheduling & Enquiries Manager UI pack when it is present. Returns $callback otherwise. */
    public static function ui_wrap( $callback, $page ) {
        return class_exists( 'TZSEM_UI_Scheduling', false ) ? TZSEM_UI_Scheduling::wrap( $callback, $page ) : $callback;
    }

    /** Pages that are reached from the Settings tab bar or from other pages, not from the main menu. */
    public static function add_pages() {
        // Own the Scheduling & Enquiries Manager menu; retain all existing page slugs and callbacks.
        add_menu_page(
            __( 'Scheduling & Enquiries Manager', 'titan-zero-scheduling-enquiries-manager' ),
            __( 'Scheduling & Enquiries', 'titan-zero-scheduling-enquiries-manager' ),
            'tz_sem_access', self::PARENT,
            array( __CLASS__, 'route_scheduling' ),
            class_exists( 'TZSEM_UI_Graphics' ) && '' !== TZSEM_UI_Graphics::brand_icon( 'dashboard' ) ? TZSEM_UI_Graphics::brand_icon( 'dashboard' ) : 'dashicons-calendar-alt', 59
        );
        add_submenu_page( self::PARENT, __( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ), __( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::PARENT, array( __CLASS__, 'route_scheduling' ) );
        add_submenu_page( self::PARENT, __( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ), __( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::CALENDAR, self::ui_wrap( array( 'TZSEM_Admin_Menu', 'route_scheduling' ), self::CALENDAR ) );
        add_submenu_page( self::PARENT, __( 'Bookings', 'titan-zero-scheduling-enquiries-manager' ), __( 'Bookings', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::BOOKINGS, self::ui_wrap( array( __CLASS__, 'page_bookings' ), self::BOOKINGS ) );
        add_submenu_page( self::PARENT, __( 'Customers', 'titan-zero-scheduling-enquiries-manager' ), __( 'Customers', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::CUSTOMERS, self::ui_wrap( array( 'TZSEM_Customer_Admin', 'page' ), self::CUSTOMERS ) );
        add_submenu_page( self::PARENT, __( 'Services', 'titan-zero-scheduling-enquiries-manager' ), __( 'Services', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::SERVICES, self::ui_wrap( array( __CLASS__, 'page_services' ), self::SERVICES ) );
        // Enquiries belongs to the independent Scheduling & Enquiries Manager menu.
        add_submenu_page( self::PARENT, __( 'Enquiries', 'titan-zero-scheduling-enquiries-manager' ), __( 'Enquiries', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::ENQUIRIES, self::ui_wrap( array( 'TZSEM_Enquiry_Review', 'page' ), self::ENQUIRIES ) );
        $addons_hook = add_submenu_page( self::PARENT, __( 'Add-ons', 'titan-zero-scheduling-enquiries-manager' ), __( 'Add-ons', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::ADDONS, self::ui_wrap( array( 'TZSEM_Admin_Menu', 'route_scheduling' ), self::ADDONS ) );
        if ( is_string( $addons_hook ) && '' !== $addons_hook ) { add_action( 'load-' . $addons_hook, array( 'TZSEM_Addon_Loader', 'handle_selection_request' ) ); }
        add_submenu_page( self::PARENT, __( 'Settings', 'titan-zero-scheduling-enquiries-manager' ), __( 'Settings', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::SETTINGS, self::ui_wrap( array( 'TZSEM_Admin_Menu', 'route_scheduling' ), self::SETTINGS ) );

        // Help is in the menu (#558), last, after Settings.
        add_submenu_page( self::PARENT, __( 'Help', 'titan-zero-scheduling-enquiries-manager' ), __( 'Help', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::HELP, array( 'TZSEM_Admin_Menu', 'route_scheduling' ) );
        add_submenu_page( self::PARENT, __( 'Booking portal', 'titan-zero-scheduling-enquiries-manager' ), __( 'Forms & portal', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', 'tzsem-customer-portal-manager', self::ui_wrap( array( __CLASS__, 'customer_portal_builder' ), 'tzsem-customer-portal-manager' ) );
    }
    /** Old admin.php?page= slugs (from plugin links and older bookmarks) mapped to the current slug. */
    public static function legacy_routes() {
        return array(
            'tzsem_settings' => self::SETTINGS,
            'tzsem_support'  => self::HELP,
            'tzsem_addons'   => self::ADDONS,
        );
    }

    /** Highlight the independent Scheduling & Enquiries Manager menu on its own pages. */
    /**
     * The preset setup page is a hidden page under no parent. WordPress only finds titles for top-level or child pages,
     * so the title is set here; otherwise admin-header.php passes null to strip_tags() on every visit.
     */
    public static function hidden_setup_title() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu state.
        $page = isset( $_GET['page'] ) ? sanitize_key( tzsem_request_text( 'get', 'page' ) ) : '';
        if ( self::SETUP !== $page ) { return; }
        global $title;
        $title = __( 'Setup', 'titan-zero-scheduling-enquiries-manager' );
    }

    /**
     * Hidden pages registered under parent '' cannot be titled by WordPress: get_admin_page_title() never
     * searches the submenu for an empty parent, so admin-header.php passes null to strip_tags(). The title is
     * supplied through the global $title, which get_admin_page_title() returns first. Slugs, capabilities
     * and visible titles are unchanged.
     */
    public static function hidden_page_titles() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu state.
        $page = isset( $_GET['page'] ) ? sanitize_key( tzsem_request_text( 'get', 'page' ) ) : '';
        $titles = array(
            self::HELP                     => __( 'Help', 'titan-zero-scheduling-enquiries-manager' ),
            self::PACKS                    => __( 'Industry packs', 'titan-zero-scheduling-enquiries-manager' ),
            self::EMAILS                   => __( 'Scheduling & Enquiries Manager Status Emails', 'titan-zero-scheduling-enquiries-manager' ),
            'tzsem-customer-portal-manager' => __( 'Booking portal', 'titan-zero-scheduling-enquiries-manager' ),
        );
        if ( '' === $page || ! isset( $titles[ $page ] ) ) { return; }
        global $title;
        $title = $titles[ $page ];
    }

    public static function highlight_parent( $parent_file ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu state.
        $page = isset( $_GET['page'] ) ? sanitize_key( tzsem_request_text( 'get', 'page' ) ) : '';
        if ( self::is_scheduling_slug( $page ) || 'tzsem-customer-portal-manager' === $page ) {
            return self::PARENT;
        }
        return $parent_file;
    }

    /** True for a Scheduling & Enquiries Manager admin slug ('tzsem', 'tzsem-*', 'tz_sem_*'). Workspace and CRM slugs are not Scheduling & Enquiries Manager's. */
    public static function is_scheduling_slug( $slug ) {
        $slug = (string) $slug;
        return self::CUSTOMERS === $slug || 0 === strpos( $slug, 'tzsem' ) || 0 === strpos( $slug, 'tz_sem_' );
    }

    /**
     * Sends old Scheduling & Enquiries Manager routes to their current slug, keeping the other query arguments:
     * admin.php?page=tzsem_settings and similar, and options-general.php?page=tzsem (the removed Settings entry).
     */
    public static function redirect_legacy_routes() {
        global $pagenow;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing value; the redirect changes no data.
        $page = isset( $_GET['page'] ) ? sanitize_key( tzsem_request_text( 'get', 'page' ) ) : '';
        if ( '' === $page ) { return; }
        $map    = self::legacy_routes();
        $target = '';
        if ( 'options-general.php' === $pagenow && self::PARENT === $page ) {
            $target = self::PARENT;
        } elseif ( 'admin.php' === $pagenow && isset( $map[ $page ] ) ) {
            $target = $map[ $page ];
        }
        if ( '' === $target ) { return; }
        // Do not forward arbitrary request fields, nonces, tokens or untrusted URLs across admin redirects.
        // Only the read-only settings subtab is intentionally preserved for old bookmarks.
        $args = array( 'page' => $target );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only settings subtab on a redirect; no state change.
        if ( self::SETTINGS === $target && isset( $_GET['gotab'] ) && is_string( $_GET['gotab'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only settings subtab on a redirect; no state change.
            $tab = sanitize_key( wp_unslash( $_GET['gotab'] ) );
            if ( preg_match( '/^[a-z0-9_-]{1,40}$/D', $tab ) ) { $args['gotab'] = $tab; }
        }
        wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
        exit;
    }

    /** Orders Scheduling & Enquiries Manager’s native WordPress submenu. */
    public static function reorder_menu() {
        global $submenu;
        if ( empty( $submenu[ self::PARENT ] ) || ! is_array( $submenu[ self::PARENT ] ) ) { return; }
        $position = array_flip( self::main_menu_order() );
        $items = array();
        $extension_items = array();
        foreach ( $submenu[ self::PARENT ] as $item ) {
            if ( isset( $item[2], $position[ $item[2] ] ) ) { $items[ $position[ $item[2] ] ] = $item; }
            else { $extension_items[] = $item; }
        }
        ksort( $items );
        $submenu[ self::PARENT ] = array_merge( array_values( $items ), $extension_items );
    }

    /** Native Scheduling & Enquiries Manager page router; the primary slug opens Dashboard. */
    public static function route_scheduling() {
        // The top-level menu is registered with the Scheduling & Enquiries Manager capability, so only its roles see it. Every route under this
        // slug (calendar, bookings, settings, addons, help) needs edit_pages, the same as the submenu screens.
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        $plugin = self::plugin();
        if ( ! $plugin ) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing value.
        $page = isset( $_GET['page'] ) ? sanitize_key( tzsem_request_text( 'get', 'page' ) ) : '';
        $tab_pages = array( self::HELP => 'help' );
        // The add request from the list screen is handled by the settings page. The list form posts `a` in the body (POST),
        // so the flag is read from either method; the list handler still checks the nonce and value before it writes.
        if ( self::PARENT === $page && self::is_calendar_add_request() ) { $plugin->settings_page(); return; }
        if ( isset( $tab_pages[ $page ] ) ) {
            self::render_settings_tabs( $tab_pages[ $page ] );
        }
        if ( self::PARENT === $page && ! self::has_calendar_route() ) {
            self::page_dashboard();
            return;
        }
        // Calendar: every booking with Day, Week and Month views. The calendar list stays under manage=1.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing value.
        $manage = isset( $_GET['manage'] ) ? sanitize_key( tzsem_request_text( 'get', 'manage' ) ) : '';
        if ( self::CALENDAR === $page && ! self::has_calendar_route() && '1' !== $manage ) {
            TZSEM_Booking_View::render_page();
            return;
        }
        $plugin->settings_page();
    }

    /** True when the request asks to add a calendar: the `a` flag from the list form (POST) or an old link (GET). */
    public static function is_calendar_add_request() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Routing check only; the list handler verifies the nonce before any change.
        return isset( $_GET['a'] ) || isset( $_POST['a'] );
    }

    private static function has_calendar_route() {
        foreach ( array( 'cal', 'pwizard', 'confirm' ) as $key ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing value.
            if ( isset( $_GET[ $key ] ) ) { return true; }
        }
        return false;
    }

    private static function plugin() {
        global $tzsem_plugin;
        return ( is_object( $tzsem_plugin ) && method_exists( $tzsem_plugin, 'settings_page' ) ) ? $tzsem_plugin : null;
    }

    /** Apply the calendar's own user allow-list to service tools as well as its editor. */
    public static function can_manage_calendar( $calendar_id ) {
        $calendar_id = absint( $calendar_id );
        $plugin = self::plugin();
        return $calendar_id > 0 && $plugin && method_exists( $plugin, 'check_current_user_access' ) && $plugin->check_current_user_access( $calendar_id );
    }


    /* ---------------------------------------------------------------
     * Settings tab bar
     * ------------------------------------------------------------- */

    /**
     * Tabs in order. kind "tab" is a section of the Settings page (data-tab number and hash);
     * kind "page" opens its own admin page. The admin flag hides a tab from other users.
     */
    public static function settings_tabs() {
        return array(
            array( 'key' => 'reports',        'label' => __( 'Email reports', 'titan-zero-scheduling-enquiries-manager' ),       'kind' => 'tab',  'tab' => '1', 'hash' => 'reports',         'admin' => false ),
            array( 'key' => 'troubleshooting', 'label' => __( 'Troubleshooting', 'titan-zero-scheduling-enquiries-manager' ),    'kind' => 'tab',  'tab' => '2', 'hash' => 'troubleshooting', 'admin' => false ),
            array( 'key' => 'csv',            'label' => __( 'CSV export', 'titan-zero-scheduling-enquiries-manager' ),         'kind' => 'tab',  'tab' => '5', 'hash' => 'csv',             'admin' => false ),
            array( 'key' => 'calendar',       'label' => __( 'Calendar display', 'titan-zero-scheduling-enquiries-manager' ),   'kind' => 'tab',  'tab' => '6', 'hash' => 'calendar',        'admin' => true ),
            array( 'key' => 'other',          'label' => __( 'Other settings', 'titan-zero-scheduling-enquiries-manager' ),     'kind' => 'tab',  'tab' => '7', 'hash' => 'other',           'admin' => false ),
            array( 'key' => 'help',           'label' => __( 'Help', 'titan-zero-scheduling-enquiries-manager' ),               'kind' => 'page', 'slug' => self::HELP,                         'admin' => false ),
            array( 'key' => 'emails',         'label' => __( 'Status update emails', 'titan-zero-scheduling-enquiries-manager' ), 'kind' => 'page', 'slug' => self::EMAILS,                     'admin' => true ),
            array( 'key' => 'preview',        'label' => __( 'Scheduling Preview', 'titan-zero-scheduling-enquiries-manager' ), 'kind' => 'page', 'slug' => self::PREVIEW,                      'admin' => true ),
            array( 'key' => 'presets',        'label' => __( 'Setup', 'titan-zero-scheduling-enquiries-manager' ),              'kind' => 'page', 'slug' => self::SETUP,                        'admin' => true ),
            array( 'key' => 'packs',          'label' => __( 'Industry packs', 'titan-zero-scheduling-enquiries-manager' ),     'kind' => 'page', 'slug' => self::PACKS,                        'admin' => true ),
        );
    }

    /** URL of the Settings page, optionally at one section (for example settings#csv). */
    /**
     * Prints the Settings tab bar. $current is the active tab key. Every tab is a link to the
     * Settings page at its hash, or to its own admin page.
     */
    public static function render_settings_tabs( $current ) {
        $is_admin = current_user_can( 'tz_sem_access' );
        echo '<nav class="nav-tab-wrapper tzsem-tab-wrapper tzsem-settings-tabs" aria-label="' . esc_attr__( 'Settings tabs', 'titan-zero-scheduling-enquiries-manager' ) . '">';
        foreach ( self::settings_tabs() as $tab ) {
            if ( $tab['admin'] && ! $is_admin ) { continue; }
            $class = 'nav-tab' . ( $tab['key'] === $current ? ' nav-tab-active' : '' );
            if ( 'tab' === $tab['kind'] ) {
                $url = admin_url( 'admin.php?page=' . self::SETTINGS . '#' . $tab['hash'] );
                $channel = class_exists( 'TZSEM_UI_Graphics' ) ? ( array( 'ai' => 'ai', 'reports' => 'email' )[ $tab['key'] ] ?? '' ) : '';
                echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $class ) . '">' . ( '' !== $channel ? wp_kses( TZSEM_UI_Graphics::icon_html( TZSEM_UI_Graphics::channel_icon( $channel ), 24 ), TZSEM_UI_Graphics::allowed_html() ) : '' ) . esc_html( $tab['label'] ) . '</a>';
            } else {
                // Issue #558: the Setup tab opens Smart setup for administrators and the business details for plugin staff.
                $url = self::SETUP === $tab['slug'] ? self::setup_url() : admin_url( 'admin.php?page=' . $tab['slug'] );
                echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $tab['label'] ) . '</a>';
            }
        }
        echo '</nav>';
    }

    /* ---------------------------------------------------------------
     * Dashboard
     * ------------------------------------------------------------- */

    public static function setup_url() {
        return admin_url( 'admin.php?page=' . self::SETUP . ( current_user_can( 'manage_options' ) ? '&step=quick' : '&step=1' ) );
    }

    /** Dashboard view tabs (issue #558). Each tab is a plain link, so it works without JavaScript. */
    private static function render_dashboard_views_nav( $current ) {
        echo '<nav class="nav-tab-wrapper tzsem-tab-wrapper tzsem-dashboard-views" aria-label="' . esc_attr__( 'Dashboard views', 'titan-zero-scheduling-enquiries-manager' ) . '">';
        foreach ( TZSEM_Dashboard_Figures::views() as $key => $label ) {
            $url = 'business' === $key ? admin_url( 'admin.php?page=' . self::PARENT ) : add_query_arg( 'view', $key, admin_url( 'admin.php?page=' . self::PARENT ) );
            $on  = $key === $current;
            echo '<a class="nav-tab' . ( $on ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
        }
        echo '</nav>';
    }

    /** Operations view (issue #558): today's work, with links to the filtered screens that hold it. */
    private static function render_dashboard_operations( $today ) {
        $ops = TZSEM_Dashboard_Figures::operations( $today );
        $day_url = TZSEM_Booking_View::url( array( 'view' => 'day', 'date' => $today ) );
        $week_url = TZSEM_Booking_View::url( array( 'view' => 'week', 'date' => $today ) );
        if ( empty( $ops['today_available'] ) || empty( $ops['new_enquiries_available'] ) ) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Some figures could not be loaded. A dash means the database read failed; check the related screen before relying on a zero.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        }
        echo TZSEM_Dashboard_Figures::truncation_note( ! empty( $ops['truncated'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with esc_html() in truncation_note().
        echo '<div class="tzsem-stats" role="list">';
        TZSEM_Admin_Layout::stat( ! empty( $ops['today_available'] ) ? (string) count( $ops['today_items'] ) : '—', __( 'Bookings today', 'titan-zero-scheduling-enquiries-manager' ), __( 'not cancelled', 'titan-zero-scheduling-enquiries-manager' ), 'blue', $day_url );
        TZSEM_Admin_Layout::stat( ! empty( $ops['today_available'] ) ? (string) $ops['today_pending'] : '—', __( 'Waiting for approval', 'titan-zero-scheduling-enquiries-manager' ), __( 'today', 'titan-zero-scheduling-enquiries-manager' ), 'amber', $day_url );
        TZSEM_Admin_Layout::stat( ! empty( $ops['new_enquiries_available'] ) ? (string) $ops['new_enquiries'] : '—', __( 'Enquiries to review', 'titan-zero-scheduling-enquiries-manager' ), __( 'marked new', 'titan-zero-scheduling-enquiries-manager' ), 'red', admin_url( 'admin.php?page=' . self::ENQUIRIES . '&status=new' ) );
        echo '</div>';

        echo '<div class="tzsem-card"><div class="tzsem-card-head"><div><h2>' . esc_html__( 'Today', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p class="tzsem-muted">' . esc_html__( 'Every calendar, in time order', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        echo '<a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( $day_url ) . '">' . esc_html__( 'Open the day', 'titan-zero-scheduling-enquiries-manager' ) . '</a></div>';
        echo '<div class="tzsem-table-wrap"><table class="widefat tzsem-table"><thead><tr>';
        echo '<th scope="col">' . esc_html__( 'Time', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Customer', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Service', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Status', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '</tr></thead><tbody>';
        if ( empty( $ops['today_items'] ) ) {
            echo '<tr><td colspan="5" class="tzsem-muted">' . esc_html( empty( $ops['today_available'] ) ? __( 'Bookings could not be loaded. Check the database and reload.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'No bookings today.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</td></tr>';
        }
        foreach ( $ops['today_items'] as $item ) {
            echo '<tr><td>' . esc_html( '' !== $item['start'] ? $item['start'] : '—' ) . '</td><td><strong>' . esc_html( $item['customer'] ) . '</strong></td><td>' . esc_html( $item['service'] ) . '</td><td>' . esc_html( $item['calendar'] ) . '</td>';
            echo '<td><span class="tzsem-badge tzsem-badge-' . esc_attr( $item['status_class'] ) . '">' . esc_html( $item['status'] ) . '</span></td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<p><a href="' . esc_url( $week_url ) . '">' . esc_html__( 'See the week', 'titan-zero-scheduling-enquiries-manager' ) . '</a> · <a href="' . esc_url( self::add_booking_url() ) . '">' . esc_html__( 'Add booking', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p></div>';
    }

    /** Intelligence view (issue #558): local FAQ and question figures only. Nothing here calls a hosted service. */
    private static function render_dashboard_intelligence() {
        $intel = TZSEM_Dashboard_Figures::intelligence( TZSEM_Company_Read_Context::id(), time() );
        echo '<p class="tzsem-muted">' . esc_html__( 'Counted on this site from your own answers and the questions customers ask. Nothing is sent anywhere.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        if ( empty( $intel['available'] ) ) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'These figures are not available for this business yet. Select a business, or check that the FAQ features are installed.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        } elseif ( empty( $intel['counted'] ) ) {
            echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Question counting is off, so question figures show a dash. Turn it on from the Intelligence screen to see which questions your answers miss.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        }
        $counted = ! empty( $intel['available'] ) && ! empty( $intel['counted'] );
        $gaps_url = admin_url( 'admin.php?page=tzsem-ai-gaps' );
        echo '<div class="tzsem-stats" role="list">';
        TZSEM_Admin_Layout::stat( $counted ? (string) $intel['questions'] : '—', __( 'Questions asked', 'titan-zero-scheduling-enquiries-manager' ), __( 'last 30 days', 'titan-zero-scheduling-enquiries-manager' ), 'blue', $gaps_url );
        TZSEM_Admin_Layout::stat( $counted ? (string) $intel['unanswered'] : '—', __( 'Not answered', 'titan-zero-scheduling-enquiries-manager' ), __( 'last 30 days', 'titan-zero-scheduling-enquiries-manager' ), 'red', $gaps_url );
        TZSEM_Admin_Layout::stat( $counted ? (string) $intel['missing_topics'] : '—', __( 'Topics with no answer', 'titan-zero-scheduling-enquiries-manager' ), __( 'add an answer', 'titan-zero-scheduling-enquiries-manager' ), 'amber', add_query_arg( 'coverage', 'missing', $gaps_url ) );
        TZSEM_Admin_Layout::stat( ! empty( $intel['available'] ) ? (string) $intel['published'] : '—', __( 'Published answers', 'titan-zero-scheduling-enquiries-manager' ), __( 'used on your site', 'titan-zero-scheduling-enquiries-manager' ), 'green', admin_url( 'admin.php?page=tzsem-ai-faq-review' ) );
        echo '</div>';
        echo '<div class="tzsem-card"><h2>' . esc_html__( 'Next steps', 'titan-zero-scheduling-enquiries-manager' ) . '</h2><ul>';
        foreach ( array(
            'tzsem-ai-gaps'          => __( 'See which topics need an answer', 'titan-zero-scheduling-enquiries-manager' ),
            'tzsem-ai-faq-review'    => __( 'Review and publish answers', 'titan-zero-scheduling-enquiries-manager' ),
            'tzsem-monthly-insights' => __( 'Read this month\'s report', 'titan-zero-scheduling-enquiries-manager' ),
            'tzsem-ai-services'      => __( 'Open Intelligence', 'titan-zero-scheduling-enquiries-manager' ),
        ) as $slug => $label ) {
            echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '">' . esc_html( $label ) . '</a></li>';
        }
        echo '</ul></div>';
    }

    public static function page_dashboard() {
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        global $wpdb;
        $today   = TZSEM_Booking_View::today();
        // Issue #558: three views. Business is the original dashboard; Operations and Intelligence are their own screens.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selector, allow-listed.
        $view = TZSEM_Dashboard_Figures::view_from( isset( $_GET['view'] ) && is_string( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '' );
        if ( 'business' !== $view ) {
            echo '<div class="wrap tzsem-admin-page tzsem-page tzsem-page-dashboard tzsem-dashboard-view-' . esc_attr( $view ) . '">';
            TZSEM_Admin_Layout::header( __( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ), __( 'At a glance across enquiries and bookings.', 'titan-zero-scheduling-enquiries-manager' ), '', 'dashboard' );
            self::render_dashboard_views_nav( $view );
            if ( 'operations' === $view ) { self::render_dashboard_operations( $today ); }
            else { self::render_dashboard_intelligence(); }
            echo '</div>';
            return;
        }
        $head    = TZSEM_Dashboard_Figures::headline( $today );
        $steps   = TZSEM_Dashboard_Figures::setup_steps();
        $figures = TZSEM_Dashboard_Figures::figures( $today );
        $user    = wp_get_current_user();
        $first_name = $user->ID ? (string) get_user_meta( $user->ID, 'first_name', true ) : '';
        $first   = '' !== $first_name ? $first_name : (string) $user->display_name;
        $done_n  = 0;
        foreach ( $steps as $step ) { if ( $step['done'] ) { $done_n++; } }
        $total   = count( $steps );
        $percent = $total > 0 ? (int) round( 100 * $done_n / $total ) : 0;
        $can_set = current_user_can( 'tz_sem_access' );
        $ready   = $done_n >= $total;

        echo '<div class="wrap tzsem-admin-page tzsem-page tzsem-page-dashboard tzsem-dashboard-view-business">';
        TZSEM_Admin_Layout::header( __( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ), __( 'At a glance across enquiries and bookings.', 'titan-zero-scheduling-enquiries-manager' ), '', 'dashboard' );
        self::render_dashboard_views_nav( 'business' );
        if ( empty( $head['enquiries_available'] ) || empty( $head['upcoming_available'] ) || empty( $figures['bookings_available'] ) ) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Some dashboard figures could not be loaded. A dash or unavailable message means the database read failed; check the related screen before relying on a zero.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        }

        echo TZSEM_Dashboard_Figures::truncation_note( ! empty( $figures['truncated'] ) || ! empty( $head['truncated'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with esc_html() in truncation_note().

        // Welcome and set-up progress.
        echo '<div class="tzsem-card tzsem-welcome"><div class="tzsem-welcome-main">';
        /* translators: %s: first name of the signed-in user. */
        echo '<h2>' . esc_html( sprintf( __( 'Welcome back, %s', 'titan-zero-scheduling-enquiries-manager' ), $first ) ) . '</h2>';
        echo '<p class="tzsem-muted">' . esc_html( $ready ? __( 'Basic configuration is saved. Check the setup checklist before accepting public bookings.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Finish basic configuration, then review the launch checklist.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
        echo '<div class="tzsem-bar"><span style="width:' . (int) $percent . '%"></span></div>';
        /* translators: 1: steps done, 2: total steps. */
        echo '<p class="tzsem-muted tzsem-progress-text">' . esc_html( sprintf( __( '%1$d of %2$d steps complete', 'titan-zero-scheduling-enquiries-manager' ), $done_n, $total ) ) . '</p>';
        echo '<ul class="tzsem-steps">';
        foreach ( $steps as $step ) {
            echo '<li class="' . ( $step['done'] ? 'is-done' : '' ) . '">' . esc_html( $step['label'] ) . '</li>';
        }
        echo '</ul>';
        // Issue #558: basic configuration above is not the same as being live. Show the launch checklist by stage, from
        // the same source as Get started, so saved settings are never read as a published, tested booking path.
        if ( current_user_can( 'manage_options' ) && class_exists( 'TZSEM_Setup_Checklist', false ) ) {
            $manual = get_option( TZSEM_Setup_Checklist::MANUAL_OPTION, array() );
            $launch = TZSEM_Setup_Checklist::evaluate( TZSEM_Setup_Checklist::facts(), is_array( $manual ) ? $manual : array() );
            $parts  = array();
            foreach ( TZSEM_Setup_Checklist::by_stage( $launch['steps'] ) as $group ) {
                if ( 0 === $group['total'] ) { continue; }
                /* translators: 1: stage name (Configured, Published or Tested), 2: steps done in the stage, 3: steps in the stage. */
                $parts[] = sprintf( __( '%1$s %2$d of %3$d', 'titan-zero-scheduling-enquiries-manager' ), $group['label'], $group['done'], $group['total'] );
            }
            echo '<p class="tzsem-muted tzsem-launch-stages"><a href="' . esc_url( admin_url( 'admin.php?page=tzsem-get-started' ) ) . '">' . esc_html__( 'Launch checklist', 'titan-zero-scheduling-enquiries-manager' ) . '</a>: ' . esc_html( implode( ' · ', $parts ) ) . '</p>';
        }
        echo '</div>';
        if ( $can_set && ! $ready ) {
            echo '<div class="tzsem-welcome-action"><a class="tzsem-btn tzsem-btn-primary" href="' . esc_url( self::setup_url() ) . '">' . esc_html__( 'Continue setup', 'titan-zero-scheduling-enquiries-manager' ) . '</a></div>';
        } elseif ( $ready && current_user_can( 'manage_options' ) ) {
            echo '<div class="tzsem-welcome-action"><a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( admin_url( 'admin.php?page=tzsem-get-started' ) ) . '">' . esc_html__( 'Review launch checklist', 'titan-zero-scheduling-enquiries-manager' ) . '</a></div>';
        } elseif ( ! $ready ) {
            echo '<p class="tzsem-muted">' . esc_html__( 'Ask an administrator to run setup.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }
        echo '</div>';

        // Headline tiles.
        $week_url = TZSEM_Booking_View::url( array( 'view' => 'week', 'date' => $today ) );
        echo '<div class="tzsem-stats" role="list">';
        TZSEM_Admin_Layout::stat( ! empty( $head['enquiries_available'] ) ? (string) $head['enquiries'] : '—', __( 'New enquiries', 'titan-zero-scheduling-enquiries-manager' ), __( 'today', 'titan-zero-scheduling-enquiries-manager' ), 'red', admin_url( 'admin.php?page=' . self::ENQUIRIES ) );
        TZSEM_Admin_Layout::stat( ! empty( $head['upcoming_available'] ) ? (string) $head['upcoming'] : '—', __( 'Upcoming bookings', 'titan-zero-scheduling-enquiries-manager' ), __( 'next 7 days', 'titan-zero-scheduling-enquiries-manager' ), 'blue', $week_url );
        TZSEM_Admin_Layout::stat( ! empty( $head['attention_available'] ) ? (string) $head['attention'] : '—', __( 'Needs attention', 'titan-zero-scheduling-enquiries-manager' ), __( 'awaiting approval', 'titan-zero-scheduling-enquiries-manager' ), 'green', admin_url( 'admin.php?page=' . self::BOOKINGS . '&tab=approval&range=next7' ) );
        echo '</div>';

        echo '<div class="tzsem-dash-grid">';

        // Upcoming bookings.
        $upcoming = TZSEM_Booking_View::fetch( $today, TZSEM_Booking_View::add_days( $today, 6 ) );
        $rows     = array();
        foreach ( $upcoming['items'] as $item ) {
            if ( 'cancelled' === $item['status_class'] ) { continue; }
            $rows[] = $item;
        }
        usort( $rows, function ( $a, $b ) { return array( $a['date'], $a['start'] ) <=> array( $b['date'], $b['start'] ); } );
        echo '<div class="tzsem-card"><div class="tzsem-card-head"><div><h2>' . esc_html__( 'Upcoming bookings', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p class="tzsem-muted">' . esc_html__( 'Next 7 days, across every calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        echo '<a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( $week_url ) . '">' . esc_html__( 'View calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</a></div>';
        echo '<div class="tzsem-table-wrap"><table class="widefat tzsem-table"><thead><tr>';
        echo '<th>' . esc_html__( 'Customer', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Service', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Date and time', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Status', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '</tr></thead><tbody>';
        if ( empty( $rows ) ) {
            echo '<tr><td colspan="4" class="tzsem-muted">' . esc_html( empty( $upcoming['available'] ) || empty( $upcoming['calendar_names_available'] ) ? __( 'Bookings could not be loaded. Check the database and reload.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'No bookings in the next 7 days.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</td></tr>';
        }
        foreach ( array_slice( $rows, 0, 6 ) as $item ) {
            $when = mysql2date( 'D j M', $item['date'] ) . ( '' !== $item['start'] ? ', ' . $item['start'] : '' );
            echo '<tr><td><strong>' . esc_html( $item['customer'] ) . '</strong></td><td>' . ( class_exists( 'TZSEM_UI_Graphics' ) ? wp_kses( TZSEM_UI_Graphics::icon_html( TZSEM_UI_Graphics::service_icon( $item['service'] ), 24 ), TZSEM_UI_Graphics::allowed_html() ) : '' ) . esc_html( $item['service'] ) . '</td><td>' . esc_html( $when ) . '</td>';
            echo '<td><span class="tzsem-badge tzsem-badge-' . esc_attr( $item['status_class'] ) . '">' . esc_html( $item['status'] ) . '</span></td></tr>';
        }
        echo '</tbody></table></div></div>';

        // Right column: activity, then quick actions.
        echo '<div class="tzsem-side-col">';
        echo '<div class="tzsem-card"><div class="tzsem-card-head"><h2>' . esc_html__( 'Recent bookings', 'titan-zero-scheduling-enquiries-manager' ) . '</h2></div>';
        echo '<ul class="tzsem-activity">';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; values are bound with prepare().
        $recent_company = TZSEM_Company_Read_Context::id();
        $recent = $recent_company > 0 ? $wpdb->get_results( $wpdb->prepare(
            'SELECT id, time, posted_data FROM %i WHERE company_id = %d ORDER BY id DESC LIMIT 4',
            $wpdb->prefix . TZSEM_Bookings::TABLE, $recent_company
        ) ) : array();
        $recent_available = $recent_company > 0 && is_array( $recent ) && empty( $wpdb->last_error );
        if ( ! $recent_available ) { $recent = array(); }
        foreach ( $recent as $row ) {
            $data = TZSEM_Stored_Data::decode_booking( (string) $row->posted_data );
            $name = is_array( $data ) ? TZSEM_Booking_View::customer_name( $data ) : '';
            $name = '' !== $name ? $name : __( 'a customer', 'titan-zero-scheduling-enquiries-manager' );
            /* translators: %s: customer name. */
            echo '<li><strong>' . esc_html__( 'Booking received', 'titan-zero-scheduling-enquiries-manager' ) . '</strong><span>' . esc_html( sprintf( __( 'Booking from %s', 'titan-zero-scheduling-enquiries-manager' ), $name ) ) . '</span><small>' . esc_html( mysql2date( 'j M, H:i', (string) $row->time ) ) . '</small></li>';
        }
        if ( empty( $recent ) && ! $recent_available ) {
            echo '<li class="tzsem-muted">' . esc_html__( 'Booking activity is unavailable. Check the database and reload this page.', 'titan-zero-scheduling-enquiries-manager' ) . '</li>';
        } elseif ( empty( $recent ) ) {
            echo '<li class="tzsem-muted">' . esc_html__( 'Nothing yet. New bookings appear here.', 'titan-zero-scheduling-enquiries-manager' ) . '</li>';
        }
        echo '</ul></div>';

        $add_url = self::add_booking_url();
        echo '<div class="tzsem-card"><h2>' . esc_html__( 'Quick actions', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        $booked_today = ! empty( $figures['bookings_available'] ) ? TZSEM_Local_Money::format( $figures['booked'] ) : '—';
        echo '<p class="tzsem-muted">' . esc_html( sprintf( /* translators: %s: amount booked today. */ __( 'Today: %s booked', 'titan-zero-scheduling-enquiries-manager' ), $booked_today ) ) . '</p>';
        echo '<div class="tzsem-quick"><a class="tzsem-btn tzsem-btn-primary" href="' . esc_url( $add_url ) . '">+ ' . esc_html__( 'Add booking', 'titan-zero-scheduling-enquiries-manager' ) . '</a>';
        foreach ( array(
            self::ENQUIRIES => __( 'Review enquiries', 'titan-zero-scheduling-enquiries-manager' ),
            self::SERVICES => __( 'Manage services', 'titan-zero-scheduling-enquiries-manager' ),
            'tzsem-customer-portal-manager' => __( 'Forms & portal', 'titan-zero-scheduling-enquiries-manager' ),
            'tzsem-ai-services' => __( 'Intelligence', 'titan-zero-scheduling-enquiries-manager' ),
        ) as $page => $label ) {
            $url = menu_page_url( $page, false );
            if ( is_string( $url ) && '' !== $url ) {
                echo '<a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
            }
        }
        echo '</div>';
        echo '</div>';
        echo '</div>';

        echo '</div></div>';
    }

    /* ---------------------------------------------------------------
     * Bookings: upcoming bookings across calendars, with a link to each calendar's Booking Orders
     * ------------------------------------------------------------- */

    /** Link that opens the add-booking form on the first calendar, or the calendar when there is none. */
    public static function add_booking_url() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; the name is bound with prepare().
        // Never link to another company's calendar or guess a default when no company is selected.
        $company_id = TZSEM_Scoped_Store::company_id();
        $calendar_id = $company_id > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE company_id = %d ORDER BY id LIMIT 1', $wpdb->prefix . TZSEM_Tables::FORMS, $company_id ) ) : 0;
        return $calendar_id > 0 ? admin_url( 'admin.php?page=' . self::PARENT . '&cal=' . $calendar_id . '&addbk=1' ) : admin_url( 'admin.php?page=' . self::CALENDAR );
    }

    /**
     * Bookings across every calendar: tabs (all, upcoming, needs approval, completed), a filter bar,
     * the stat tiles from the mock-up, and the booking table. Each row opens its calendar's booking list.
     */
    public static function page_bookings() {
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        global $wpdb;
        $today = TZSEM_Booking_View::today();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; no state change.
        $tab     = is_string( $_GET['tab'] ?? null ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'all';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; no state change.
        $search  = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; no state change.
        $range   = is_string( $_GET['range'] ?? null ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : 'next30';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; no state change.
        $service = sanitize_text_field( wp_unslash( $_GET['service'] ?? '' ) );

        $from = TZSEM_Booking_View::add_days( $today, -60 );
        $to   = TZSEM_Booking_View::add_days( $today, 60 );
        $found = TZSEM_Booking_View::fetch( $from, $to );
        $items = $found['items'];
        $booking_data_error = empty( $found['available'] ) || empty( $found['calendar_names_available'] );

        // Stat tiles use the whole window; the table uses the tab and filters.
        $upcoming_week = 0; $needs = 0; $completed_month = 0;
        $month_start = substr( $today, 0, 8 ) . '01';
        foreach ( $items as $item ) {
            $live = 'cancelled' !== $item['status_class'];
            if ( $live && $item['date'] >= $today && $item['date'] <= TZSEM_Booking_View::add_days( $today, 6 ) ) { $upcoming_week++; }
            if ( 'pending' === $item['status_class'] ) { $needs++; }
            if ( $live && $item['date'] < $today && $item['date'] >= $month_start ) { $completed_month++; }
        }

        $list = array();
        foreach ( $items as $item ) {
            $live = 'cancelled' !== $item['status_class'];
            if ( 'upcoming' === $tab && ! ( $live && $item['date'] >= $today ) ) { continue; }
            if ( 'approval' === $tab && 'pending' !== $item['status_class'] ) { continue; }
            if ( 'completed' === $tab && ! ( $live && $item['date'] < $today ) ) { continue; }
            if ( 'next7' === $range && ! ( $item['date'] >= $today && $item['date'] <= TZSEM_Booking_View::add_days( $today, 6 ) ) ) { continue; }
            if ( 'next30' === $range && ! ( $item['date'] >= $today && $item['date'] <= TZSEM_Booking_View::add_days( $today, 29 ) ) ) { continue; }
            if ( 'past30' === $range && ! ( $item['date'] < $today && $item['date'] >= TZSEM_Booking_View::add_days( $today, -30 ) ) ) { continue; }
            if ( '' !== $service && $item['service'] !== $service ) { continue; }
            if ( '' !== $search ) {
                $hay = strtolower( $item['customer'] . ' ' . $item['email'] . ' ' . $item['booking_id'] );
                if ( false === strpos( $hay, strtolower( $search ) ) ) { continue; }
            }
            $list[] = $item;
        }
        usort( $list, function ( $a, $b ) { return array( $b['date'], $b['start'], $b['booking_id'] ) <=> array( $a['date'], $a['start'], $a['booking_id'] ); } );
        if ( 'upcoming' === $tab ) { usort( $list, function ( $a, $b ) { return array( $a['date'], $a['start'] ) <=> array( $b['date'], $b['start'] ); } ); }

        // Services for the filter.
        $service_names = array();
        foreach ( TZSEM_Dashboard_Figures::service_prices() as $calendar_services ) { foreach ( array_keys( $calendar_services ) as $name ) { $service_names[ $name ] = $name; } }
        ksort( $service_names );

        $tabs = array(
            'all'       => __( 'All bookings', 'titan-zero-scheduling-enquiries-manager' ),
            'upcoming'  => __( 'Upcoming', 'titan-zero-scheduling-enquiries-manager' ),
            'approval'  => __( 'Needs approval', 'titan-zero-scheduling-enquiries-manager' ),
            'completed' => __( 'Completed', 'titan-zero-scheduling-enquiries-manager' ),
        );
        $base = admin_url( 'admin.php?page=' . self::BOOKINGS );

        echo '<div class="wrap tzsem-admin-page tzsem-page tzsem-page-bookings">';
        TZSEM_Admin_Layout::header( __( 'Bookings', 'titan-zero-scheduling-enquiries-manager' ), __( 'Review requests, confirm appointments and keep each booking moving.', 'titan-zero-scheduling-enquiries-manager' ),
            '<a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( admin_url( 'admin.php?page=tzsem-booking-portal-builder' ) ) . '">' . esc_html__( 'Create & manage booking portal', 'titan-zero-scheduling-enquiries-manager' ) . '</a> <a class="tzsem-btn tzsem-btn-primary" href="' . esc_url( self::add_booking_url() ) . '">+ ' . esc_html__( 'New booking', 'titan-zero-scheduling-enquiries-manager' ) . '</a>', 'bookings' );

        if ( $booking_data_error ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Booking data could not be loaded. Check the database before relying on these lists or totals.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }

        if ( ! $booking_data_error && empty( $service_names ) && empty( $items ) ) {
            echo '<div class="tzsem-card">';
            if ( class_exists( 'TZSEM_Local_Brand' ) && method_exists( 'TZSEM_Local_Brand', 'empty_state' ) ) { TZSEM_Local_Brand::empty_state( 'bookings', __( 'No bookings yet. Create a calendar, and its bookings will appear here.', 'titan-zero-scheduling-enquiries-manager' ) ); }
            else { echo '<p class="tzsem-muted">' . esc_html__( 'No bookings yet. Create a calendar, and its bookings will appear here.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>'; }
            echo '</div></div>';
            return;
        }

        if ( ! $booking_data_error && 'completed' === $tab && ! empty( $list ) && class_exists( 'TZSEM_Paid_AI_Workspace' ) ) {
            echo wp_kses( TZSEM_Paid_AI_Workspace::contextual_hosted_link( 'booking_followup' ), array( 'p' => array( 'class' => true ), 'a' => array( 'href' => true ) ) );
        }

        echo '<div class="tzsem-stats" role="list">';
        TZSEM_Admin_Layout::stat( ! $booking_data_error ? (string) $upcoming_week : '—', __( 'Upcoming', 'titan-zero-scheduling-enquiries-manager' ), __( 'next 7 days', 'titan-zero-scheduling-enquiries-manager' ), 'blue', $base . '&tab=upcoming' );
        TZSEM_Admin_Layout::stat( ! $booking_data_error ? (string) $needs : '—', __( 'Needs approval', 'titan-zero-scheduling-enquiries-manager' ), __( 'requests', 'titan-zero-scheduling-enquiries-manager' ), 'amber', $base . '&tab=approval' );
        TZSEM_Admin_Layout::stat( ! $booking_data_error ? (string) $completed_month : '—', __( 'Completed', 'titan-zero-scheduling-enquiries-manager' ), __( 'this month', 'titan-zero-scheduling-enquiries-manager' ), 'green', $base . '&tab=completed' );
        echo '</div>';

        echo '<div class="tzsem-card">';
        echo '<nav class="tzsem-tabs" aria-label="' . esc_attr__( 'Booking lists', 'titan-zero-scheduling-enquiries-manager' ) . '">';
        foreach ( $tabs as $key => $label ) {
            echo '<a href="' . esc_url( $base . ( 'all' === $key ? '' : '&tab=' . $key ) ) . '"' . ( $key === $tab ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
        }
        echo '</nav>';

        echo '<form method="get" class="tzsem-filters" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr( self::BOOKINGS ) . '" />';
        echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
        echo wp_kses( TZSEM_UI_Graphics::brand_html( 'search', 24 ), TZSEM_UI_Graphics::allowed_html() ) . '<input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search customer or booking ID', 'titan-zero-scheduling-enquiries-manager' ) . '" aria-label="' . esc_attr__( 'Search customer or booking ID', 'titan-zero-scheduling-enquiries-manager' ) . '" />';
        echo '<label class="screen-reader-text" for="tz_sem_range">' . esc_html__( 'Date range', 'titan-zero-scheduling-enquiries-manager' ) . '</label><select id="tz_sem_range" name="range">';
        $ranges = array( 'next7' => __( 'Next 7 days', 'titan-zero-scheduling-enquiries-manager' ), 'next30' => __( 'Next 30 days', 'titan-zero-scheduling-enquiries-manager' ), 'past30' => __( 'Past 30 days', 'titan-zero-scheduling-enquiries-manager' ), 'all' => __( 'All dates', 'titan-zero-scheduling-enquiries-manager' ) );
        foreach ( $ranges as $key => $label ) { echo '<option value="' . esc_attr( $key ) . '"' . selected( $range, $key, false ) . '>' . esc_html( $label ) . '</option>'; }
        echo '</select>';
        echo '<label class="screen-reader-text" for="tz_sem_service">' . esc_html__( 'Service', 'titan-zero-scheduling-enquiries-manager' ) . '</label><select id="tz_sem_service" name="service"><option value="">' . esc_html__( 'All services', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
        foreach ( $service_names as $name ) { echo '<option value="' . esc_attr( $name ) . '"' . selected( $service, $name, false ) . '>' . esc_html( $name ) . '</option>'; }
        echo '</select>';
        echo '<button type="submit" class="tzsem-btn tzsem-btn-secondary">' . esc_html__( 'Filter', 'titan-zero-scheduling-enquiries-manager' ) . '</button>';
        echo '</form>';

        echo '<div class="tzsem-table-wrap"><table class="widefat tzsem-table"><thead><tr>';
        echo '<th>' . esc_html__( 'Booking', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Customer', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Service', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Date and time', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Status', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th></th>';
        echo '</tr></thead><tbody>';
        if ( empty( $list ) ) {
            echo '<tr><td colspan="9" class="tzsem-muted">' . esc_html( $booking_data_error ? __( 'Booking records are unavailable. Check the database and reload this page.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'No bookings match these filters.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</td></tr>';
        }
        foreach ( array_slice( $list, 0, 100 ) as $item ) {
            $when = mysql2date( 'D j M Y', $item['date'] ) . ( '' !== $item['start'] ? ', ' . $item['start'] : '' );
            $open = admin_url( 'admin.php?page=' . self::PARENT . '&cal=' . (int) $item['form_id'] . '&list=1' );
            echo '<tr><td>#' . (int) $item['booking_id'] . '</td><td><strong>' . esc_html( $item['customer'] ) . '</strong></td><td>' . ( class_exists( 'TZSEM_UI_Graphics' ) ? wp_kses( TZSEM_UI_Graphics::icon_html( TZSEM_UI_Graphics::service_icon( $item['service'] ), 24 ), TZSEM_UI_Graphics::allowed_html() ) : '' ) . esc_html( $item['service'] ) . '</td>';
            echo '<td>' . esc_html( $when ) . '</td>';
            echo '<td><span class="tzsem-badge tzsem-badge-' . esc_attr( $item['status_class'] ) . '">' . esc_html( $item['status'] ) . '</span></td>';
            echo '<td>' . esc_html( $item['calendar'] ) . '</td>';
            echo '<td><a class="tzsem-open" href="' . esc_url( $open ) . '">' . esc_html__( 'Open', 'titan-zero-scheduling-enquiries-manager' ) . ' &rarr;</a></td></tr>';
        }
        echo '</tbody></table></div>';
        echo '</div>';

        echo '<div class="tzsem-card tzsem-foot-card"><div><h3>' . esc_html__( 'Booking workflow', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
        echo '<p>' . esc_html__( 'Request, review details, confirm the time, then send confirmation.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        echo '<a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( admin_url( 'admin.php?page=' . self::ADDONS ) ) . '">' . esc_html__( 'Automations', 'titan-zero-scheduling-enquiries-manager' ) . '</a></div>';
        echo '</div>';
    }

    /* ---------------------------------------------------------------
     * Services: the services of every calendar, with a link to edit each calendar
     * ------------------------------------------------------------- */

    /** Appointment fields available as direct targets for the New Service form. */
    public static function service_fields_in( $structure ) {
        $decoded = json_decode( (string) $structure );
        if ( ! is_array( $decoded ) ) { $decoded = json_decode( stripslashes( (string) $structure ) ); }
        $out = array();
        if ( is_array( $decoded ) && isset( $decoded[0] ) ) { self::collect_service_fields( $decoded[0], $out ); }
        return $out;
    }

    private static function collect_service_fields( $node, array &$out ) {
        if ( is_object( $node ) ) {
            if ( isset( $node->ftype, $node->name ) && 'fapp' === $node->ftype && is_string( $node->name ) && '' !== $node->name ) {
                $out[] = array( 'name' => $node->name, 'title' => isset( $node->title ) && is_string( $node->title ) ? $node->title : '' );
                return;
            }
            foreach ( $node as $child ) { if ( is_array( $child ) || is_object( $child ) ) { self::collect_service_fields( $child, $out ); } }
        } elseif ( is_array( $node ) ) {
            foreach ( $node as $child ) { if ( is_array( $child ) || is_object( $child ) ) { self::collect_service_fields( $child, $out ); } }
        }
    }

    /** Append one service to the selected appointment field without replacing sibling form data. */
    private static function append_service_to_field( &$node, $field_name, array $service ) {
        if ( is_object( $node ) ) {
            if ( isset( $node->ftype, $node->name ) && 'fapp' === $node->ftype && (string) $node->name === $field_name ) {
                if ( ! isset( $node->services ) || ! is_array( $node->services ) ) { return 'target'; }
                if ( count( $node->services ) >= 200 ) { return 'limit'; }
                $used_ids = array();
                $max_id = 0;
                foreach ( $node->services as $existing ) {
                    if ( ! is_object( $existing ) ) { continue; }
                    if ( isset( $existing->name ) && is_string( $existing->name ) && 0 === strcasecmp( trim( $existing->name ), $service['name'] ) ) { return 'duplicate'; }
                    if ( isset( $existing->idx ) && is_scalar( $existing->idx ) ) {
                        $existing_id = (string) $existing->idx;
                        $used_ids[ $existing_id ] = true;
                        if ( ctype_digit( $existing_id ) ) { $max_id = max( $max_id, (int) $existing_id ); }
                    }
                }
                if ( $max_id >= PHP_INT_MAX - 1 ) { return 'limit'; }
                $new_id = $max_id + 1;
                while ( isset( $used_ids[ (string) $new_id ] ) && $new_id < PHP_INT_MAX ) { $new_id++; }
                if ( $new_id < 1 || $new_id >= PHP_INT_MAX ) { return 'limit'; }
                $service['idx'] = $new_id;
                $node->services[] = (object) $service;
                return 'created';
            }
            foreach ( $node as $key => $child ) {
                if ( is_array( $child ) || is_object( $child ) ) {
                    $result = self::append_service_to_field( $node->$key, $field_name, $service );
                    if ( 'target' !== $result ) { return $result; }
                }
            }
        } elseif ( is_array( $node ) ) {
            foreach ( $node as $key => $child ) {
                if ( is_array( $child ) || is_object( $child ) ) {
                    $result = self::append_service_to_field( $node[ $key ], $field_name, $service );
                    if ( 'target' !== $result ) { return $result; }
                }
            }
        }
        return 'target';
    }

    private static function service_integer( $value, $minimum, $maximum ) {
        if ( is_int( $value ) ) { $number = $value; }
        elseif ( is_string( $value ) && preg_match( '/\A[0-9]{1,10}\z/D', $value ) ) { $number = (int) $value; }
        else { return null; }
        return $number >= $minimum && $number <= $maximum ? $number : null;
    }

    /** Admin-post handler: creates a calendar service under the shared calendar lock. */
    public static function create_service() {
        if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
            wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to do this.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        require_once __DIR__ . '/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce( 40, 16384 );
        check_admin_referer( 'tz_sem_service_create', 'tz_sem_service_create_nonce' );
        $target = sanitize_text_field( wp_unslash( $_POST['target'] ?? '' ) );
        $name = TZSEM_Legacy_Compat::substr( trim( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ), 0, 120 );
        $price_raw = isset( $_POST['price'] ) && is_scalar( $_POST['price'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['price'] ) ) : '';
        if ( ! preg_match( '/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/D', $price_raw ) ) { self::service_redirect( array( 'error' => 'fields' ) ); }
        $price = TZSEM_Local_Money::parse_amount( $price_raw );
        $duration_input = isset( $_POST['duration'] ) && is_scalar( $_POST['duration'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['duration'] ) ) : null;
        $capacity_input = isset( $_POST['capacity'] ) && is_scalar( $_POST['capacity'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['capacity'] ) ) : null;
        $duration = self::service_integer( $duration_input, 1, 1440 );
        $capacity = self::service_integer( $capacity_input, 1, 1000000 );
        if ( '' === $name || null === $price || ! is_finite( (float) $price ) || $price < 0 || $price > 9999999999.99 || null === $duration || null === $capacity ) {
            self::service_redirect( array( 'error' => 'fields' ) );
        }
        if ( ! preg_match( '/\A([1-9][0-9]{0,9}):([0-9a-f]+)\z/D', $target, $matches ) || 0 !== strlen( $matches[2] ) % 2 ) {
            self::service_redirect( array( 'error' => 'target' ) );
        }
        $calendar_id = (int) $matches[1];
        $field_name = hex2bin( $matches[2] );
        if ( ! is_string( $field_name ) || '' === $field_name || ! preg_match( '//u', $field_name ) ) { self::service_redirect( array( 'error' => 'target' ) ); }
        if ( ! self::can_manage_calendar( $calendar_id ) ) { wp_die( esc_html__( 'You do not have permission to manage services in this calendar.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        // The service is written to the local catalogue first. The calendar copy is the booking
        // form's configuration and is written second. If the calendar write fails, the catalogue row is archived.
        $catalog_id = TZSEM_Shared_Store::create_service( array(
            'name'             => $name,
            'description'      => '',
            'duration_minutes' => $duration,
            'price'            => number_format( $price, 2, '.', '' ),
            'gst_applies'      => 0,
        ) );
        if ( false === $catalog_id ) { self::service_redirect( array( 'error' => 'database' ) ); }
        global $wpdb;
        $table = $wpdb->prefix . TZSEM_Tables::FORMS;
        $lock_name = 'tz_sem_svc_' . md5( $table . ':' . $calendar_id );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct $wpdb access to plugin-owned state is required; object caching would serve stale records or bypass lock semantics.
        $locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
        if ( ! $locked ) {
            // Workspace catalogue row was created before the calendar lock: compensate on failure.
            TZSEM_Shared_Store::archive_service( $catalog_id );
            self::service_redirect( array( 'error' => 'busy' ) );
        }
        $result = 'target';
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct $wpdb access to plugin-owned state is required; object caching would serve stale records or bypass lock semantics.
            // Company isolation: a calendar is read only inside the request's company. No company means no row.
            $company  = TZSEM_Scoped_Store::company_id();
            $calendar = $company > 0 ? $wpdb->get_row( $wpdb->prepare( 'SELECT form_structure FROM %i WHERE id = %d AND company_id = %d', $table, $calendar_id, $company ) ) : null;
            if ( ! $calendar && ! empty( $wpdb->last_error ) ) { $result = 'database'; }
            if ( $calendar ) {
                $structure = json_decode( (string) $calendar->form_structure );
                if ( ! is_array( $structure ) ) { $structure = json_decode( stripslashes( (string) $calendar->form_structure ) ); }
                $matching_targets = array_filter( self::service_fields_in( (string) $calendar->form_structure ), static function ( $field ) use ( $field_name ) { return $field_name === $field['name']; } );
                if ( 1 === count( $matching_targets ) && is_array( $structure ) && isset( $structure[0] ) ) {
                    $service = array(
                        'name' => $name,
                        'price' => number_format( $price, 2, '.', '' ),
                        'duration' => $duration,
                        'capacity' => $capacity,
                        'pb' => 0,
                        'pa' => 0,
                        'ohindex' => 0,
                    );
                    $result = self::append_service_to_field( $structure[0], $field_name, $service );
                    if ( 'created' === $result ) {
                        $encoded = wp_json_encode( $structure );
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct $wpdb access to plugin-owned state is required; object caching would serve stale records or bypass lock semantics.
                        $updated = is_string( $encoded ) ? $wpdb->query( $wpdb->prepare(
                            'UPDATE %i SET form_structure = %s WHERE id = %d AND company_id = %d AND BINARY form_structure = BINARY %s',
                            $table, $encoded, $calendar_id, $company, (string) $calendar->form_structure
                        ) ) : false;
                        if ( false === $updated ) { $result = 'database'; }
                        elseif ( 0 === $updated ) { $result = 'changed'; }
                    }
                }
            }
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct $wpdb access to plugin-owned state is required; object caching would serve stale records or bypass lock semantics.
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
        if ( 'created' === $result ) {
            TZSEM_Service_Details::link_catalog( $calendar_id, $name, $catalog_id );
        } else {
            TZSEM_Shared_Store::archive_service( $catalog_id );
        }
        self::service_redirect( 'created' === $result ? array( 'created' => 1 ) : array( 'error' => $result ) );
    }

    /** Shared guarded service creation form. Quick setup deliberately leaves price, duration and capacity empty. */
    public static function render_service_create_form( array $service_targets, $quick = false, $suggested_name = '', $selected_target = '' ) {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tz_sem_service_create" />';
        wp_nonce_field( 'tz_sem_service_create', 'tz_sem_service_create_nonce' );
        if ( $quick ) { echo '<input type="hidden" name="tzsem_return_setup" value="1">'; }
        echo '<div class="tzsem-form-grid"><div class="tzsem-full"><label for="tz_sem_service_target">' . esc_html__( 'Calendar and appointment field', 'titan-zero-scheduling-enquiries-manager' ) . '</label><select id="tz_sem_service_target" name="target" required><option value="">' . esc_html__( 'Choose a calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
        foreach ( $service_targets as $target => $label ) { echo '<option value="' . esc_attr( $target ) . '"' . selected( $selected_target, $target, false ) . '>' . esc_html( $label ) . '</option>'; }
        echo '</select></div>';
        echo '<div><label for="tz_sem_service_new_name">' . esc_html__( 'Service name', 'titan-zero-scheduling-enquiries-manager' ) . '</label><input id="tz_sem_service_new_name" name="name" type="text" maxlength="120" value="' . esc_attr( $suggested_name ) . '" required /></div>';
        echo '<div><label for="tz_sem_service_new_price">' . esc_html__( 'Price', 'titan-zero-scheduling-enquiries-manager' ) . ' (' . esc_html( TZSEM_Local_Money::currency_code() ) . ')</label><input id="tz_sem_service_new_price" name="price" type="number" min="0" max="9999999999.99" step="0.01" value="' . esc_attr( $quick ? '' : '0.00' ) . '" required /></div>';
        echo '<div><label for="tz_sem_service_new_duration">' . esc_html__( 'Duration (minutes)', 'titan-zero-scheduling-enquiries-manager' ) . '</label><input id="tz_sem_service_new_duration" name="duration" type="number" min="1" max="1440" value="' . esc_attr( $quick ? '' : '60' ) . '" required /></div>';
        echo '<div><label for="tz_sem_service_new_capacity">' . esc_html__( 'Capacity', 'titan-zero-scheduling-enquiries-manager' ) . '</label><input id="tz_sem_service_new_capacity" name="capacity" type="number" min="1" max="1000000" value="' . esc_attr( $quick ? '' : '1' ) . '" required /></div></div>';
        echo '<div class="tzsem-actions"><button type="submit" class="tzsem-btn tzsem-btn-primary">' . esc_html__( 'Create service', 'titan-zero-scheduling-enquiries-manager' ) . '</button></div></form>';
    }

    private static function service_redirect( $args ) {
        // Only the nonce-checked create form may return to the administrator-only setup screen.
        if ( current_user_can( 'manage_options' ) && '1' === tzsem_request_text( 'post', 'tzsem_return_setup' ) && wp_verify_nonce( tzsem_request_text( 'post', 'tz_sem_service_create_nonce' ), 'tz_sem_service_create' ) ) {
            wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::SETUP, 'step' => 'quick-launch' ), $args ), admin_url( 'admin.php' ) ) );
            exit;
        }
        wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::SERVICES ), $args ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public static function page_services() {
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        global $wpdb;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; no state change.
        $saved     = isset( $_GET['saved'] );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; no state change.
        $failed    = isset( $_GET['error'] );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only id; the strict numeric TZSEM_Request_Value::id() validator is the check.
        $edit_cal  = TZSEM_Request_Value::id( sanitize_text_field( wp_unslash( $_GET['cal'] ?? '' ) ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; no state change.
        $edit_name = sanitize_text_field( wp_unslash( $_GET['svc'] ?? '' ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter; no state change.
        $search    = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only id; the strict numeric TZSEM_Request_Value::id() validator is the check.
        $filter_cal = TZSEM_Request_Value::id( sanitize_text_field( wp_unslash( $_GET['filter_cal'] ?? '' ) ) );

        echo '<div class="wrap tzsem-admin-page tzsem-page tzsem-page-services">';
        TZSEM_Admin_Layout::header( __( 'Services', 'titan-zero-scheduling-enquiries-manager' ), __( 'Set up the services customers can request and your team can deliver.', 'titan-zero-scheduling-enquiries-manager' ),
            '<a class="tzsem-btn tzsem-btn-primary" href="#tzsem-service-create">+ ' . esc_html__( 'New service', 'titan-zero-scheduling-enquiries-manager' ) . '</a> <a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( admin_url( 'admin.php?page=' . self::CALENDAR . '&manage=1' ) ) . '">' . esc_html__( 'Manage calendars', 'titan-zero-scheduling-enquiries-manager' ) . '</a>', 'services' );
        TZSEM_Shared_Store::render_panel();
        if ( $saved ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Service address saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notices after checked admin-post actions.
        if ( isset( $_GET['updated'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Service updated in the catalogue and the calendar.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice.
        if ( isset( $_GET['archived'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Service archived. It can no longer be booked.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notices after a checked admin-post action.
        $service_error = isset( $_GET['error'] ) ? sanitize_key( tzsem_request_text( 'get', 'error' ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice; the service creation handler checks its POST nonce and capability.
        if ( isset( $_GET['created'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Service created in the selected calendar. You can edit its hours and other calendar settings there.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
        if ( $failed ) {
            $messages = array(
                'fields' => __( 'Enter a service name, valid price, duration and capacity.', 'titan-zero-scheduling-enquiries-manager' ),
                'busy' => __( 'This calendar is being updated. Wait a moment and retry.', 'titan-zero-scheduling-enquiries-manager' ),
                'duplicate' => __( 'That appointment field already has a service with this name.', 'titan-zero-scheduling-enquiries-manager' ),
                'rename' => __( 'Another service in this calendar already has a saved address under that name. Choose a different name.', 'titan-zero-scheduling-enquiries-manager' ),
                'limit' => __( 'The selected appointment field has reached its service limit.', 'titan-zero-scheduling-enquiries-manager' ),
                'database' => __( 'The service could not be saved. Reload the page and check the calendar.', 'titan-zero-scheduling-enquiries-manager' ),
                'changed' => __( 'The calendar changed while this service was being created. Reload the page and try again.', 'titan-zero-scheduling-enquiries-manager' ),
                'target' => __( 'Choose a current calendar appointment field and try again.', 'titan-zero-scheduling-enquiries-manager' ),
                'stale' => __( 'The calendar changed while this service was being saved. Reload the page and try again.', 'titan-zero-scheduling-enquiries-manager' ),
                'catalog' => __( 'The calendar was updated, but the service catalogue could not be archived. Contact an administrator to reconcile the records.', 'titan-zero-scheduling-enquiries-manager' ),
            );
            echo '<div class="notice notice-error inline"><p>' . esc_html( $messages[ $service_error ] ?? __( 'That service or calendar was not found. Reload the page and try again.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p></div>';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; the name is bound with prepare().
        $company_id = TZSEM_Scoped_Store::company_id();
        $calendars = $company_id > 0 ? $wpdb->get_results( $wpdb->prepare( 'SELECT id, form_name, form_structure FROM %i WHERE company_id = %d ORDER BY form_name', $wpdb->prefix . TZSEM_Tables::FORMS, $company_id ) ) : array();
        $service_data_available = is_array( $calendars ) && empty( $wpdb->last_error );
        if ( ! $service_data_available ) { $calendars = array(); }
        else { $calendars = array_values( array_filter( $calendars, static function ( $calendar ) { return self::can_manage_calendar( (int) $calendar->id ); } ) ); }
        if ( ! $service_data_available ) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Calendar and service records could not be loaded. Check the database and reload this page before relying on an empty catalog.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        }
        $rows = array();
        $calendar_options = array();
        foreach ( (array) $calendars as $calendar ) {
            $label = '' !== (string) $calendar->form_name ? $calendar->form_name : sprintf( /* translators: %d: calendar ID. */ __( 'Calendar %d', 'titan-zero-scheduling-enquiries-manager' ), (int) $calendar->id );
            $calendar_options[ (int) $calendar->id ] = $label;
            foreach ( self::services_in( (string) $calendar->form_structure ) as $service ) {
                $details = TZSEM_Service_Details::get( (int) $calendar->id, $service['name'] );
                $rows[] = array_merge( $service, array( 'calendar' => (int) $calendar->id, 'calendar_label' => $label, 'address' => $details['address'], 'location_id' => $details['location_id'] ) );
            }
        }
        $locations = TZSEM_Service_Details::location_options();

        $service_targets = array();
        foreach ( (array) $calendars as $calendar ) {
            $calendar_id = (int) $calendar->id;
            $calendar_label = '' !== (string) $calendar->form_name ? (string) $calendar->form_name : sprintf( /* translators: %d: calendar ID. */ __( 'Calendar %d', 'titan-zero-scheduling-enquiries-manager' ), $calendar_id );
            foreach ( self::service_fields_in( (string) $calendar->form_structure ) as $field ) {
                $target = $calendar_id . ':' . bin2hex( $field['name'] );
                $service_targets[ $target ] = $calendar_label . ' — ' . ( '' !== $field['title'] ? $field['title'] : $field['name'] );
            }
        }

        echo '<div id="tzsem-service-create" class="tzsem-card"><h2 class="tzsem-section-title">' . esc_html__( 'Add a service', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p class="tzsem-muted">' . esc_html__( 'Choose an appointment field. The new service is added to that calendar with its price, duration and capacity.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        if ( $service_data_available && $service_targets ) {
            self::render_service_create_form( $service_targets );
        } elseif ( ! $service_data_available ) {
            echo '<p class="tzsem-muted">' . esc_html__( 'Service creation is unavailable until calendar records can be loaded.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        } else {
            echo '<p class="tzsem-muted">' . esc_html__( 'Create a calendar with an appointment field first, then add services here.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }
        echo '</div>';

        if ( $edit_cal > 0 && '' !== $edit_name ) {
            foreach ( $rows as $row ) {
                if ( $row['calendar'] === $edit_cal && $row['name'] === $edit_name ) { self::service_form( $row, $locations ); break; }
            }
        }

        // Catalog card: how many services are live, and where to manage calendars.
        echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Use Add a service to create a service in an appointment field. Manage calendars for opening hours and other calendar rules. This screen also edits addresses and locations for existing services.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        echo '<div class="tzsem-card tzsem-foot-card"><div><h2 class="tzsem-card-title">' . esc_html__( 'Your service catalog', 'titan-zero-scheduling-enquiries-manager' ) . ' <span class="tzsem-badge tzsem-badge-active">' . esc_html( $service_data_available ? sprintf( /* translators: %d: number of active services. */ __( '%d ACTIVE', 'titan-zero-scheduling-enquiries-manager' ), count( $rows ) ) : __( 'UNAVAILABLE', 'titan-zero-scheduling-enquiries-manager' ) ) . '</span></h2>';
        echo '<p>' . esc_html__( 'Services are linked to calendars, durations, prices and addresses.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        echo '<a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( admin_url( 'admin.php?page=' . self::CALENDAR . '&manage=1' ) ) . '">' . esc_html__( 'Manage calendars', 'titan-zero-scheduling-enquiries-manager' ) . '</a></div>';

        // Services table with the filters from the mock-up.
        $shown = array();
        foreach ( $rows as $row ) {
            if ( $filter_cal > 0 && $row['calendar'] !== $filter_cal ) { continue; }
            if ( '' !== $search && false === stripos( $row['name'] . ' ' . $row['calendar_label'], $search ) ) { continue; }
            $shown[] = $row;
        }
        usort( $shown, function ( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );

        echo '<div class="tzsem-card"><div class="tzsem-card-head"><h2>' . esc_html__( 'Services', 'titan-zero-scheduling-enquiries-manager' ) . '</h2></div>';
        echo '<form method="get" class="tzsem-filters" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr( self::SERVICES ) . '" />';
        echo wp_kses( TZSEM_UI_Graphics::brand_html( 'search', 24 ), TZSEM_UI_Graphics::allowed_html() ) . '<input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search services', 'titan-zero-scheduling-enquiries-manager' ) . '" aria-label="' . esc_attr__( 'Search services', 'titan-zero-scheduling-enquiries-manager' ) . '" />';
        echo '<label class="screen-reader-text" for="tz_sem_filter_cal">' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</label><select id="tz_sem_filter_cal" name="filter_cal"><option value="0">' . esc_html__( 'All calendars', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
        foreach ( $calendar_options as $id => $label ) { echo '<option value="' . (int) $id . '"' . selected( $filter_cal, $id, false ) . '>' . esc_html( $label ) . '</option>'; }
        echo '</select><button type="submit" class="tzsem-btn tzsem-btn-secondary">' . esc_html__( 'Filter', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';

        echo '<div class="tzsem-table-wrap"><table class="widefat tzsem-table"><thead><tr>';
        echo '<th>' . esc_html__( 'Service', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Address', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Location', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Duration', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Price', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Capacity', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Visibility', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th></th>';
        echo '</tr></thead><tbody>';
        if ( empty( $rows ) ) {
            echo '<tr><td colspan="9">';
            if ( ! $service_data_available ) {
                echo '<p class="tzsem-muted">' . esc_html__( 'Service records are unavailable. Check the database and reload this page.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            } else {
                if ( class_exists( 'TZSEM_Local_Brand' ) && method_exists( 'TZSEM_Local_Brand', 'empty_state' ) ) { TZSEM_Local_Brand::empty_state( 'services', __( 'No services yet. Add them in a calendar, or run Smart setup.', 'titan-zero-scheduling-enquiries-manager' ) ); }
                else { echo '<p class="tzsem-muted">' . esc_html__( 'No services yet. Add them in a calendar, or run Smart setup.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>'; }
            }
            echo '</td></tr>';
        } elseif ( empty( $shown ) ) {
            echo '<tr><td colspan="7" class="tzsem-muted">' . esc_html__( 'No services match these filters.', 'titan-zero-scheduling-enquiries-manager' ) . '</td></tr>';
        }
        foreach ( $shown as $row ) {
            $address_url = admin_url( 'admin.php?page=' . self::SERVICES . '&cal=' . (int) $row['calendar'] . '&svc=' . rawurlencode( $row['name'] ) );
            $duration    = is_numeric( $row['duration'] ) ? sprintf( /* translators: %d: minutes. */ __( '%d min', 'titan-zero-scheduling-enquiries-manager' ), (int) $row['duration'] ) : (string) $row['duration'];
            $price       = is_numeric( $row['price'] ) ? TZSEM_Local_Money::format( (float) $row['price'] ) : (string) $row['price'];
            $where = isset( $locations[ $row['location_id'] ] ) ? $locations[ $row['location_id'] ] : '';
            $icon = class_exists( 'TZSEM_UI_Graphics' ) ? TZSEM_UI_Graphics::service_icon( $row['name'] ) : '';
            echo '<tr><td><div class="tzsem-service-identity">';
            if ( '' !== $icon ) { echo wp_kses( TZSEM_UI_Graphics::icon_html( $icon, 40 ), TZSEM_UI_Graphics::allowed_html() ); }
            echo '<strong>' . esc_html( $row['name'] ) . '</strong></div></td><td>' . esc_html( $row['calendar_label'] ) . '</td>';
            echo '<td>' . ( '' !== (string) $row['address'] ? '<span class="tzsem-cell-clip" title="' . esc_attr( $row['address'] ) . '">' . esc_html( $row['address'] ) . '</span>' : '<span class="tzsem-muted">' . esc_html__( 'No address yet', 'titan-zero-scheduling-enquiries-manager' ) . '</span>' ) . '</td>';
            echo '<td>' . ( '' !== $where ? esc_html( $where ) : '<span class="tzsem-muted">—</span>' ) . '</td>';
            echo '<td>' . ( '' !== $duration ? esc_html( $duration ) : '<span class="tzsem-muted">—</span>' ) . '</td>';
            echo '<td>' . ( '' !== $price ? esc_html( $price ) : '<span class="tzsem-muted">—</span>' ) . '</td>';
            echo '<td>' . ( '' !== (string) $row['capacity'] ? esc_html( $row['capacity'] ) : '<span class="tzsem-muted">—</span>' ) . '</td>';
            echo '<td><span class="tzsem-badge tzsem-badge-published">' . esc_html__( 'Published', 'titan-zero-scheduling-enquiries-manager' ) . '</span></td>';
            echo '<td class="tzsem-row-actions"><a class="tzsem-open" href="' . esc_url( $address_url ) . '">' . esc_html__( 'Address', 'titan-zero-scheduling-enquiries-manager' ) . '</a> &middot; ';
            echo '<a class="tzsem-open" href="' . esc_url( admin_url( 'admin.php?page=' . self::PARENT . '&cal=' . (int) $row['calendar'] . '&edit=1' ) ) . '">' . esc_html__( 'Edit calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</a></td></tr>';
        }
        echo '</tbody></table></div></div>';

        echo '<div class="tzsem-card tzsem-foot-card"><div><p class="tzsem-tip"><strong>' . esc_html__( 'Tip:', 'titan-zero-scheduling-enquiries-manager' ) . '</strong> ' . esc_html__( 'Add an address and location to each service, so customers and workers see where it is given.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        echo '<div class="tzsem-page-actions"><a class="tzsem-btn tzsem-btn-primary" href="' . esc_url( admin_url( 'admin.php?page=' . self::CALENDAR . '&manage=1' ) ) . '">+ ' . esc_html__( 'Manage calendars and services', 'titan-zero-scheduling-enquiries-manager' ) . '</a></div></div>';
        echo '</div>';
    }

    /** Address and location editor for one service, shown above the Services table. */
    private static function service_form( $row, $locations ) {
        $details = TZSEM_Service_Details::get( $row['calendar'], $row['name'] );
        // Edit: name, price, duration and capacity. The Workspace catalogue is updated first, then the calendar copy.
        echo '<div class="tzsem-card">';
        if ( class_exists( 'TZSEM_UI_Graphics' ) ) { echo wp_kses( TZSEM_UI_Graphics::picture_html( TZSEM_UI_Graphics::service_picture( $row['name'] ), 160 ), TZSEM_UI_Graphics::allowed_html() ); }
        echo '<h2 class="tzsem-section-title">' . esc_html__( 'Edit service', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tz_sem_service_update" />';
        echo '<input type="hidden" name="calendar" value="' . (int) $row['calendar'] . '" /><input type="hidden" name="service" value="' . esc_attr( $row['name'] ) . '" />';
        wp_nonce_field( 'tz_sem_service_update', 'tz_sem_service_update_nonce' );
        echo '<div class="tzsem-form-grid"><div><label for="tz_sem_edit_name">' . esc_html__( 'Service name', 'titan-zero-scheduling-enquiries-manager' ) . '</label><input id="tz_sem_edit_name" name="name" type="text" maxlength="120" required value="' . esc_attr( $row['name'] ) . '" /></div>';
        echo '<div><label for="tz_sem_edit_price">' . esc_html__( 'Price', 'titan-zero-scheduling-enquiries-manager' ) . '</label><input id="tz_sem_edit_price" name="price" type="text" inputmode="decimal" required value="' . esc_attr( (string) $row['price'] ) . '" /></div>';
        echo '<div><label for="tz_sem_edit_duration">' . esc_html__( 'Duration (minutes)', 'titan-zero-scheduling-enquiries-manager' ) . '</label><input id="tz_sem_edit_duration" name="duration" type="number" min="1" max="1440" required value="' . esc_attr( (string) $row['duration'] ) . '" /></div>';
        echo '<div><label for="tz_sem_edit_capacity">' . esc_html__( 'Capacity', 'titan-zero-scheduling-enquiries-manager' ) . '</label><input id="tz_sem_edit_capacity" name="capacity" type="number" min="1" required value="' . esc_attr( (string) $row['capacity'] ) . '" /></div></div>';
        echo '<div class="tzsem-actions"><button type="submit" class="tzsem-btn tzsem-btn-primary">' . esc_html__( 'Save service', 'titan-zero-scheduling-enquiries-manager' ) . '</button></div></form>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-tzsem-confirm-archive="' . esc_attr__( 'Archive this service? Customers will no longer be able to book it. Past bookings keep their details.', 'titan-zero-scheduling-enquiries-manager' ) . '">';
        echo '<input type="hidden" name="action" value="tz_sem_service_archive" /><input type="hidden" name="calendar" value="' . (int) $row['calendar'] . '" /><input type="hidden" name="service" value="' . esc_attr( $row['name'] ) . '" />';
        wp_nonce_field( 'tz_sem_service_archive', 'tz_sem_service_archive_nonce' );
        echo '<p><button type="submit" class="tzsem-btn tzsem-btn-secondary">' . esc_html__( 'Archive service', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form></div>';
        /* translators: %s: service name. */
        echo '<div class="tzsem-card"><h2 class="tzsem-section-title">' . esc_html( sprintf( __( 'Address for %s', 'titan-zero-scheduling-enquiries-manager' ), $row['name'] ) ) . '</h2>';
        echo '<p class="tzsem-muted">' . esc_html( $row['calendar_label'] ) . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="tz_sem_service_save" />';
        echo '<input type="hidden" name="calendar" value="' . (int) $row['calendar'] . '" />';
        echo '<input type="hidden" name="service" value="' . esc_attr( $row['name'] ) . '" />';
        wp_nonce_field( TZSEM_Service_Details::NONCE, 'tz_sem_service_nonce' );
        echo '<div class="tzsem-form-grid"><div class="tzsem-full"><label for="tz_sem_service_address">' . esc_html__( 'Address', 'titan-zero-scheduling-enquiries-manager' ) . '</label>';
        echo '<textarea id="tz_sem_service_address" name="address" rows="3" class="large-text">' . esc_textarea( $details['address'] ) . '</textarea>';
        echo '<p class="description">' . esc_html__( 'Where this service is given, such as a clinic room or the customer\'s home.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        echo '<div><label for="tz_sem_service_location">' . esc_html__( 'Location', 'titan-zero-scheduling-enquiries-manager' ) . '</label>';
        echo '<select id="tz_sem_service_location" name="location_id"><option value="">' . esc_html__( 'No saved location', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
        foreach ( $locations as $id => $name ) {
            echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $details['location_id'], (string) $id, false ) . '>' . esc_html( $name ) . '</option>';
        }
        echo '</select>';
        if ( empty( $locations ) ) { echo '<p class="description">' . esc_html__( 'Add a location under Locations to pick one here.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>'; }
        echo '</div></div>';
        echo '<div class="tzsem-actions"><button type="submit" class="tzsem-btn tzsem-btn-primary">' . esc_html__( 'Save address', 'titan-zero-scheduling-enquiries-manager' ) . '</button>';
        echo '<a class="tzsem-btn tzsem-btn-secondary" href="' . esc_url( admin_url( 'admin.php?page=' . self::SERVICES ) ) . '">' . esc_html__( 'Cancel', 'titan-zero-scheduling-enquiries-manager' ) . '</a></div>';
        echo '</form></div>';
    }

    /**
     * Edits a calendar service: Workspace catalogue first, then the calendar's copy under the calendar lock.
     * If the calendar write fails, the catalogue row is put back to its earlier values.
     */
    public static function update_service() {
        if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
            wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to do this.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        require_once __DIR__ . '/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce( 40, 16384 );
        check_admin_referer( 'tz_sem_service_update', 'tz_sem_service_update_nonce' );
        $calendar_id = TZSEM_Request_Value::id( sanitize_text_field( wp_unslash( $_POST['calendar'] ?? '' ) ) );
        $current     = sanitize_text_field( wp_unslash( $_POST['service'] ?? '' ) );
        $name       = TZSEM_Legacy_Compat::substr( trim( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ), 0, 120 );
        $price_raw   = isset( $_POST['price'] ) && is_scalar( $_POST['price'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['price'] ) ) : '';
        $duration    = self::service_integer( isset( $_POST['duration'] ) && is_scalar( $_POST['duration'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['duration'] ) ) : null, 1, 1440 );
        $capacity    = self::service_integer( isset( $_POST['capacity'] ) && is_scalar( $_POST['capacity'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['capacity'] ) ) : null, 1, 1000000 );
        $price       = preg_match( '/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/D', $price_raw ) ? TZSEM_Local_Money::parse_amount( $price_raw ) : null;
        if ( '' === $name || null === $price || ! is_finite( (float) $price ) || $price < 0 || $price > 9999999999.99 || null === $duration || null === $capacity ) { self::service_redirect( array( 'error' => 'fields' ) ); }
        if ( $calendar_id < 1 || ! self::can_manage_calendar( $calendar_id ) || ! TZSEM_Service_Details::service_exists( $calendar_id, $current ) ) {
            self::service_redirect( array( 'error' => 'target' ) );
        }
        // Refuse a rename onto a saved address entry before any write, so no partial change is left behind.
        if ( $name !== $current && TZSEM_Service_Details::has_entry( $calendar_id, $name ) ) {
            self::service_redirect( array( 'error' => 'rename' ) );
        }
        $price_text = number_format( $price, 2, '.', '' );
        $catalog_id = TZSEM_Service_Details::catalog_id( $calendar_id, $current );
        $snapshot   = $catalog_id ? TZSEM_Shared_Store::find_service( $catalog_id ) : null;
        if ( $catalog_id ) {
            if ( ! TZSEM_Shared_Store::update_service( $catalog_id, array( 'name' => $name, 'price' => $price_text, 'duration_minutes' => $duration ) ) ) {
                self::service_redirect( array( 'error' => 'database' ) );
            }
        }
        $result = self::write_calendar_service( $calendar_id, 'update', $current, array(
            'name' => $name, 'price' => $price_text, 'duration' => $duration, 'capacity' => $capacity,
        ) );
        if ( 'changed' !== $result ) {
            if ( $catalog_id && is_array( $snapshot ) ) {
                TZSEM_Shared_Store::update_service( $catalog_id, array( 'name' => (string) $snapshot['name'], 'price' => (string) $snapshot['price'], 'duration_minutes' => (int) $snapshot['duration_minutes'] ) );
            }
            self::service_redirect( array( 'error' => $result ) );
        }
        if ( ! $catalog_id ) {
            $new_catalog = TZSEM_Shared_Store::create_service( array( 'name' => $name, 'description' => '', 'duration_minutes' => $duration, 'price' => $price_text, 'gst_applies' => 0 ) );
            if ( false !== $new_catalog ) { $catalog_id = (int) $new_catalog; }
        }
        if ( ! TZSEM_Service_Details::rename( $calendar_id, $current, $name, $catalog_id ) ) {
            self::service_redirect( array( 'error' => 'database' ) );
        }
        self::service_redirect( array( 'updated' => 1 ) );
    }

    /** Archives a calendar service: removed from the calendar so it cannot be booked, and archived in the catalogue. */
    public static function archive_service() {
        if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
            wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to do this.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        require_once __DIR__ . '/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce( 40, 16384 );
        check_admin_referer( 'tz_sem_service_archive', 'tz_sem_service_archive_nonce' );
        $calendar_id = TZSEM_Request_Value::id( sanitize_text_field( wp_unslash( $_POST['calendar'] ?? '' ) ) );
        $current     = sanitize_text_field( wp_unslash( $_POST['service'] ?? '' ) );
        if ( $calendar_id < 1|| ! self::can_manage_calendar( $calendar_id ) || ! TZSEM_Service_Details::service_exists( $calendar_id, $current ) ) {
            self::service_redirect( array( 'error' => 'target' ) );
        }
        $catalog_id = TZSEM_Service_Details::catalog_id( $calendar_id, $current );
        $result     = self::write_calendar_service( $calendar_id, 'archive', $current, array() );
        if ( 'changed' !== $result ) { self::service_redirect( array( 'error' => $result ) ); }
        if ( $catalog_id && ! TZSEM_Shared_Store::archive_service( $catalog_id ) ) {
            self::service_redirect( array( 'error' => 'catalog' ) );
        }
        self::service_redirect( array( 'archived' => 1 ) );
    }

    /**
     * Updates or removes one service in a calendar's form structure under the same lock and compare-and-swap
     * as create_service(). Returns 'changed', 'busy', 'target', 'duplicate', 'changed' (stale copy) or 'database'.
     */
    private static function write_calendar_service( $calendar_id, $mode, $current, array $fields ) {
        global $wpdb;
        $table     = $wpdb->prefix . TZSEM_Tables::FORMS;
        $lock_name = 'tz_sem_svc_' . md5( $table . ':' . $calendar_id );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock name bound with prepare().
        $locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
        if ( ! $locked ) { return 'busy'; }
        $result = 'target';
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, bound with prepare().
            // Company isolation: a calendar is read only inside the request's company. No company means no row.
            $company  = TZSEM_Scoped_Store::company_id();
            $calendar = $company > 0 ? $wpdb->get_row( $wpdb->prepare( 'SELECT form_structure FROM %i WHERE id = %d AND company_id = %d', $table, $calendar_id, $company ) ) : null;
            if ( ! $calendar ) { $result = 'database'; }
            if ( $calendar ) {
                $structure = json_decode( (string) $calendar->form_structure );
                if ( ! is_array( $structure ) ) { $structure = json_decode( stripslashes( (string) $calendar->form_structure ) ); }
                if ( is_array( $structure ) && isset( $structure[0] ) ) {
                    $result = self::change_service_in_field( $structure[0], $current, $mode, $fields );
                    if ( 'changed' === $result ) {
                        $encoded = wp_json_encode( $structure );
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, bound with prepare(); compare-and-swap on the old value.
                        $updated = is_string( $encoded ) ? $wpdb->query( $wpdb->prepare(
                            'UPDATE %i SET form_structure = %s WHERE id = %d AND company_id = %d AND BINARY form_structure = BINARY %s',
                            $table, $encoded, $calendar_id, $company, (string) $calendar->form_structure
                        ) ) : false;
                        if ( false === $updated ) { $result = 'database'; }
                        elseif ( 0 === $updated ) { $result = 'stale'; }
                    }
                }
            }
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock name bound with prepare().
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
        return $result;
    }

    /** Finds a service by name in any appointment field and updates or removes it. Returns the same codes as write_calendar_service(). */
    private static function change_service_in_field( &$node, $current, $mode, array $fields ) {
        if ( is_object( $node ) ) {
            if ( isset( $node->ftype, $node->name ) && 'fapp' === $node->ftype && is_string( $node->name ) ) {
                if ( ! isset( $node->services ) || ! is_array( $node->services ) ) { return 'target'; }
                foreach ( $node->services as $i => $existing ) {
                    if ( ! is_object( $existing ) || ! isset( $existing->name ) || (string) $existing->name !== $current ) { continue; }
                    if ( 'archive' === $mode ) {
                        array_splice( $node->services, $i, 1 );
                        return 'changed';
                    }
                    if ( isset( $fields['name'] ) && $fields['name'] !== $current ) {
                        foreach ( $node->services as $other ) {
                            if ( is_object( $other ) && isset( $other->name ) && 0 === strcasecmp( trim( (string) $other->name ), $fields['name'] ) ) { return 'duplicate'; }
                        }
                    }
                    foreach ( $fields as $key => $value ) { $existing->$key = $value; }
                    return 'changed';
                }
            }
            foreach ( $node as $key => $child ) {
                if ( is_array( $child ) || is_object( $child ) ) {
                    $result = self::change_service_in_field( $node->$key, $current, $mode, $fields );
                    if ( 'target' !== $result ) { return $result; }
                }
            }
        } elseif ( is_array( $node ) ) {
            foreach ( $node as $key => $child ) {
                if ( is_array( $child ) || is_object( $child ) ) {
                    $result = self::change_service_in_field( $node[ $key ], $current, $mode, $fields );
                    if ( 'target' !== $result ) { return $result; }
                }
            }
        }
        return 'target';
    }

    /** Services stored in one calendar's form structure (JSON), as plain rows. */
    public static function services_in( $structure ) {
        $data = json_decode( (string) $structure, true );
        if ( ! is_array( $data ) ) { $data = json_decode( stripslashes( (string) $structure ), true ); }
        $out = array();
        self::collect_services( is_array( $data ) ? $data : array(), $out );
        return $out;
    }

    private static function collect_services( $node, array &$out ) {
        if ( ! is_array( $node ) ) { return; }
        foreach ( $node as $key => $value ) {
            if ( 'services' === $key && is_array( $value ) ) {
                foreach ( $value as $item ) {
                    if ( is_array( $item ) && ! empty( $item['name'] ) ) {
                        $out[] = array(
                            'name'     => (string) $item['name'],
                            'price'    => isset( $item['price'] ) ? (string) $item['price'] : '',
                            'duration' => isset( $item['duration'] ) ? (string) $item['duration'] : '',
                            'capacity' => isset( $item['capacity'] ) ? (string) $item['capacity'] : '',
                        );
                    }
                }
            } elseif ( is_array( $value ) ) {
                self::collect_services( $value, $out );
            }
        }
    }
}
