<?php
/*
Plugin Name: Titan Zero Scheduling & Enquiries Manager
Description: Bookings, calendars, booking pages and missed-call text-back for service businesses. Works on its own, with optional Titan Zero services.
Version: 3.1.0
Requires at least: 6.6
Requires PHP: 7.4
Author: Titan Zero
License: GPL-2.0-only
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: titan-zero-scheduling-enquiries-manager
Domain Path: /languages
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Scheduling & Enquiries Manager owns its WordPress admin navigation. Do not boot the suite Workspace shell.
require_once __DIR__ . '/includes/class-tzsem-customer-admin.php';
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.


if ( ! defined( 'TZSEM_VERSION' ) ) {
    define( 'TZSEM_VERSION', '3.1.0' );
}

require_once dirname( __FILE__ ) . '/includes/class-tzsem-tables.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-placeholder-service-cleanup.php';
TZSEM_Placeholder_Service_Cleanup::boot();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-ai-free-services.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-history-reconciliation.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-migration-handoff.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-record-reconciliation.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-call-lifecycle.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-telephony-adapter.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-messaging-replies.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-telephone-delivery.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-twilio-sms.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-twilio-status.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-twilio-call-events.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-escalation-ack.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-call-routing.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-escalation-state-store.php';
add_action( 'init', array( 'TZSEM_Escalation_State_Store', 'boot' ) );
require_once dirname( __FILE__ ) . '/includes/class-tzsem-call-intake.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-caller-automation.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-telephone-flow.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-call-reliability.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-demand-capacity.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-automation-pattern-discovery.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-workflow-orchestrator.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-workflow-rules.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-event-deduplication.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-inbox.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-inbox-store.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-inbox-dispatch-bridge.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-commit-handoff.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-action-outbox.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-reminder-bridge.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-waitlist-bridge.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-waitlist-acceptance.php';
add_action( 'init', array( 'TZSEM_Booking_Action_Outbox', 'boot' ) );
require_once dirname( __FILE__ ) . '/includes/class-tzsem-api.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-suite-gateway.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-central-tenant.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-ai-connector.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-ai-pairing.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-central-entitlements.php';
TZSEM_Central_Entitlements::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-smart-tasks.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-smart-task-outbox.php';
TZSEM_Smart_Task_Outbox::boot();
TZSEM_Telephone_Delivery::boot();
TZSEM_Twilio_SMS::boot();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-operations-monitor.php';
TZSEM_Operations_Monitor::boot();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-smart-task-recovery.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-smart-task-events.php';
TZSEM_Smart_Task_Events::register();
// The AI assistant is not part of the free build. The empty [tz_sem_ai_assistant] stub is no longer registered (issue #185).
// Its tag is stripped from page content instead, so old pages do not show raw shortcode text.
require_once dirname( __FILE__ ) . '/includes/class-tzsem-retired-shortcodes.php';
TZSEM_Retired_Shortcodes::boot();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-access.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-hosted-ai-connector.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-legacy-privacy.php';
TZSEM_Legacy_Privacy::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-agent-gateway.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-agent-gateway-admin.php';
TZSEM_Agent_Gateway_Admin::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-agent-executor.php';
TZSEM_Agent_Executor::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-report-admin.php';
TZSEM_Booking_Report_Admin::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-location-registry.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-location-store.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-location-admin.php';
TZSEM_Location_Admin::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-location-policy-store.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-location-policy-admin.php';
TZSEM_Location_Policy_Admin::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-staff-access.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-staff-access-admin.php';
TZSEM_Staff_Access_Admin::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-setup-page.php';
TZSEM_Setup_Page::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-lead-intake.php';
// Public AI answer box and service finder (issues #20, #23, #24). Rules-first; no hosted calls by default.
require_once dirname( __FILE__ ) . '/includes/class-tzsem-ai-widget.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-native-faq.php';
TZSEM_Native_FAQ::register();
TZSEM_AI_Widget::boot();
// Service finder panel and selected-service field on the booking form (issue #23; owner decision 2026-11-18).
require_once dirname( __FILE__ ) . '/includes/class-tzsem-service-finder-wiring.php';
TZSEM_Service_Finder_Wiring::boot();
// Guided booking panel, confirmation step and submit gate on the booking form (issue #441).
require_once dirname( __FILE__ ) . '/includes/class-tzsem-guided-booking-form.php';
TZSEM_Guided_Booking_Form::boot();
// Cancel/reschedule assistant runtime entry point (issues #25, #336). Read-only decision; no booking writes.
require_once dirname( __FILE__ ) . '/includes/class-tzsem-cancel-assistant-api.php';
TZSEM_Cancel_Assistant_API::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-human-handoff.php';

/**
 * Translate persisted values without passing dynamic data to the
 * literal-string translation helpers.
 */
if ( ! function_exists( 'tzsem_translate_legacy_value' ) ) {
    function tzsem_translate_legacy_value( $tzsem_value ) {
        if ( ! is_string( $tzsem_value ) && ! is_int( $tzsem_value ) && ! is_float( $tzsem_value ) ) {
            return '';
        }
        $tzsem_value = (string) $tzsem_value;
        if ( function_exists( 'get_translations_for_domain' ) ) {
            return get_translations_for_domain( 'titan-zero-scheduling-enquiries-manager' )->translate( $tzsem_value );
        }
        return $tzsem_value;
    }
}

// No load_plugin_textdomain() call: WordPress.org loads translations automatically for plugins hosted there (WordPress 4.6+).

//define("TZSEM_DYNAMIC_LOADING", true);

// Front-end assets must be enqueued through WordPress; legacy in-content script printing is disabled.
if ( ! defined( 'TZSEM_BOOK_DEFER_SCRIPTS_LOADING' ) ) {
    define( 'TZSEM_BOOK_DEFER_SCRIPTS_LOADING', true );
}

if ( ! defined( 'TZSEM_BOOK_DEFAULT_form_structure' ) ) {
    define('TZSEM_BOOK_DEFAULT_form_structure', '[[{"form_identifier":"","name":"fieldname1","shortlabel":"","index":0,"ftype":"fapp","userhelp":"","userhelpTooltip":false,"csslayout":"","title":"Appointment","services":[],"openhours":[{"name":"Default","openhours":[{"type":"all","d":"","h1":8,"m1":0,"h2":17,"m2":0}]}],"allOH":[{"name":"Default","openhours":[{"type":"all","d":"","h1":8,"m1":0,"h2":17,"m2":0}]}],"dateFormat":"mm/dd/yy","showDropdown":false,"dropdownRange":"-10:+10","working_dates":[true,true,true,true,true,true,true],"numberOfMonths":1,"firstDay":0,"minDate":"0","maxDate":"","defaultDate":"","invalidDates":"","required":true,"fBuild":{}},{"form_identifier":"","name":"name","shortlabel":"","index":1,"ftype":"ftext","userhelp":"","userhelpTooltip":false,"csslayout":"","title":"Name","predefined":"","predefinedClick":false,"required":true,"size":"medium","equalTo":"","fBuild":{}},{"form_identifier":"","name":"phone","shortlabel":"","index":2,"ftype":"ftext","userhelp":"","userhelpTooltip":false,"csslayout":"","title":"Phone","predefined":"","predefinedClick":false,"required":false,"size":"medium","equalTo":"","fBuild":{}},{"form_identifier":"","name":"email","shortlabel":"","index":3,"ftype":"femail","userhelp":"","userhelpTooltip":false,"csslayout":"","title":"Email","predefined":"","predefinedClick":false,"required":true,"size":"medium","equalTo":"","fBuild":{}}],[{"title":"","description":"","formlayout":"top_aligned","formtemplate":"tz_sem_m5","evalequations":1,"autocomplete":1}]]');
}


if ( ! defined( 'TZSEM_BOOK_DEFAULT_track_IP' ) ) {
    define('TZSEM_BOOK_DEFAULT_track_IP', true);
}

if ( ! defined( 'TZSEM_BOOK_DEFAULT_fp_subject' ) ) {
    define('TZSEM_BOOK_DEFAULT_fp_subject', 'Notification to administrator: Booking request received...');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_fp_inc_additional_info' ) ) {
    define('TZSEM_BOOK_DEFAULT_fp_inc_additional_info', 'true');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_fp_return_page' ) ) {
    define('TZSEM_BOOK_DEFAULT_fp_return_page', get_site_url());
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_fp_message' ) ) {
    define('TZSEM_BOOK_DEFAULT_fp_message', "The following booking request has been received:\n\n<%INFO%>\n\n");
}

if ( ! defined( 'TZSEM_BOOK_DEFAULT_cu_enable_copy_to_user' ) ) {
    define('TZSEM_BOOK_DEFAULT_cu_enable_copy_to_user', 'true');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cu_user_email_field' ) ) {
    define('TZSEM_BOOK_DEFAULT_cu_user_email_field', 'email');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cu_subject' ) ) {
    define('TZSEM_BOOK_DEFAULT_cu_subject', 'Confirmation: Your booking has been received...');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cu_message' ) ) {
    define('TZSEM_BOOK_DEFAULT_cu_message', "Your appointment is received. We look forward to seeing you then.\n\nThis is a copy of the data sent:\n\n<%INFO%>\n\nBest Regards.");
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_email_format' ) ) {
    define('TZSEM_BOOK_DEFAULT_email_format','text');
}

if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_use_validation' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_use_validation', 'true');
}

if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_is_required' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_is_required', 'This field is required.');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_is_email' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_is_email', 'Please enter a valid email address.');
}

if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_datemmddyyyy' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_datemmddyyyy', 'Please enter a valid date with this format(mm/dd/yyyy)');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_dateddmmyyyy' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_dateddmmyyyy', 'Please enter a valid date with this format(dd/mm/yyyy)');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_number' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_number', 'Please enter a valid number.');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_digits' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_digits', 'Please enter only digits.');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_max' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_max', 'Please enter a value less than or equal to {0}.');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_min' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_min', 'Please enter a value greater than or equal to {0}.');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_vs_text_maxapp' ) ) {
    define('TZSEM_BOOK_DEFAULT_vs_text_maxapp', 'Please select a max of  {0} appointments per customer.');
}

if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_enable_captcha' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_enable_captcha', 'true');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_width' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_width', '180');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_height' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_height', '60');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_chars' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_chars', '5');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_font' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_font', 'font1');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_min_font_size' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_min_font_size', '25');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_max_font_size' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_max_font_size', '35');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_noise' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_noise', '200');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_noise_length' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_noise_length', '4');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_background' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_background', 'ffffff');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_border' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_border', 'ffffff');
}
if ( ! defined( 'TZSEM_BOOK_DEFAULT_cv_text_enter_valid_captcha' ) ) {
    define('TZSEM_BOOK_DEFAULT_cv_text_enter_valid_captcha', 'Please enter a valid captcha code.');
}

if ( ! defined( 'TZSEM_BOOK_REP_ARR' ) ) {
    define('TZSEM_BOOK_REP_ARR', '[+arr1237]');
}

if ( ! defined( 'TZSEM_SCHCALTITLE_ADMIN' ) ) {
    define ('TZSEM_SCHCALTITLE_ADMIN', '%email%');
}
if ( ! defined( 'TZSEM_SCHCALCONTENT_ADMIN' ) ) {
    define ('TZSEM_SCHCALCONTENT_ADMIN', '%INFO%');
}
if ( ! defined( 'TZSEM_SCHCALTITLE_PUBLIC' ) ) {
    define ('TZSEM_SCHCALTITLE_PUBLIC', 'Booked');
}
if ( ! defined( 'TZSEM_SCHCALCONTENT_PUBLIC' ) ) {
    define ('TZSEM_SCHCALCONTENT_PUBLIC', 'This time-slot is booked');
}

/* Standalone services load on plugins_loaded after optional integrations register. */
if ( ! function_exists( 'tzsem_workspace_ready' ) ) {
    function tzsem_workspace_ready() {
        // Compatibility probe only. A missing Workspace is never an activation blocker.
        return class_exists( 'TZSEM_Local_Business', false ) && class_exists( 'TZSEM_Local_Customers', false );
    }
}
require_once __DIR__ . '/includes/class-tzsem-standalone-runtime.php';

/** Seed the default calendar only after the standalone schema is available. */
if ( ! function_exists( 'tzsem_seed_form_for_member' ) ) {
    function tzsem_seed_form_for_member() {
        global $wpdb, $tzsem_plugin;
        if ( ! is_admin() || ! class_exists( 'TZSEM_Scoped_Store' ) || TZSEM_Scoped_Store::company_id() < 1 || ! is_object( $tzsem_plugin ) || ! method_exists( $tzsem_plugin, 'install' ) ) { return; }
        $table = $wpdb->prefix . TZSEM_Tables::FORMS;
        $count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(id) FROM %i', $table ) );
        if ( null === $count || (int) $count > 0 ) { return; }
        $tzsem_plugin->install( false );
    }
}

/** Boots Scheduling & Enquiries Manager once, after Workspace. */
if ( ! function_exists( 'tzsem_boot' ) ) {
    function tzsem_boot() {
        static $booted = false;
        if ( $booted ) { return; }
        TZSEM_Standalone_Runtime::boot();
        $booted = true;
        // The public webhook routes are registered here, not at file load, so a site without Workspace exposes no endpoint.
        TZSEM_Telephony_Adapter::register();
        TZSEM_Messaging_Replies::register();
        TZSEM_Twilio_Status::boot();
        TZSEM_Twilio_Call_Events::boot();
        TZSEM_Access::register();
    TZSEM_Lead_Intake::register();
    TZSEM_Human_Handoff::register();
        add_action( 'admin_init', 'tzsem_seed_form_for_member', 30 );
        require_once dirname( __FILE__ ) . '/includes/class-tzsem-connect-bridge.php';
        TZSEM_Connect_Bridge::register();
        require_once dirname( __FILE__ ) . '/includes/class-tzsem-leads-bridge.php';
        TZSEM_Leads_Bridge::register();
        global $tzsem_plugin;
        require_once dirname( __FILE__ ) . '/tzsem-bootstrap.inc.php';
    }
}

/** Activation must fail before WordPress records the plugin as active without Workspace. */
if ( ! function_exists( 'tzsem_activate' ) ) {
    function tzsem_activate() {
        // Data saved under the earlier internal names is copied once to the current names,
        // before the install steps below create empty tables and default options under those names.
        require_once dirname( __FILE__ ) . '/includes/class-tzsem-legacy-import.php';
        TZSEM_Legacy_Import::run();
        TZSEM_Standalone_Runtime::boot();
        TZSEM_Standalone_Runtime::install();
        tzsem_boot();
        // Activation (and the reactivation that upgrades from 3.0.128) creates every plugin table without
        // requiring a logged-in administrator, so a WP-CLI or unattended activation still gets the schema.
        // Each step is idempotent (dbDelta or a checked CREATE), so running it again on reactivation is safe.
        if ( ! class_exists( 'TZSEM_Slot_Holds' ) ) { require_once dirname( __FILE__ ) . '/includes/class-tzsem-slot-holds.php'; }
        if ( class_exists( 'TZSEM_Slot_Holds' ) ) { TZSEM_Slot_Holds::create_schema(); }
        if ( class_exists( 'TZSEM_Booking_Action_Outbox' ) ) { TZSEM_Booking_Action_Outbox::create_schema(); }
        // Local records of finished Smart Tasks. Nothing else creates this table, so without it they were never kept.
        if ( class_exists( 'TZSEM_Smart_Task_Outbox' ) ) { TZSEM_Smart_Task_Outbox::create_schema(); }
        // Call lifecycle failures are shown as an admin notice. Reactivation is the retry path, so a stored
        // failure from an earlier attempt is cleared first.
        delete_option( TZSEM_Call_Lifecycle::FAILURE_OPTION );
        TZSEM_Call_Lifecycle::run_install();
        // Keep the stored legacy AI key on upgrade (owner decision, 2026-12-09). 3.0.128 deletes the key the
        // first time an admin loads it unless this flag is set, so a rollback to 3.0.128 would lose the key.
        // The flag keeps its earlier name because 3.0.128 reads it under that name.
        update_option( 'tz_fd_ai_connector_migration_20261015', 1, false );
        if ( class_exists( 'TZSEM_Business_Schema' ) ) { TZSEM_Business_Schema::run(); }
        global $tzsem_plugin;
        if ( is_object( $tzsem_plugin ) && method_exists( $tzsem_plugin, 'install' ) ) { $tzsem_plugin->install( false ); }
    }
}

// Scheduled events stop when the plugin is deactivated, so nothing keeps running without it.
// uninstall.php clears the same list when the plugin is deleted; keep the two lists in step.
if ( ! function_exists( 'tzsem_clear_scheduled_events' ) ) {
    function tzsem_clear_scheduled_events() {
        $hooks = include dirname( __FILE__ ) . '/includes/tzsem-cron-hooks.php';
        require_once dirname( __FILE__ ) . '/includes/tzsem-cron-clear.php';
        foreach ( $hooks as $hook ) {
            tzsem_unschedule_all_events( $hook );
        }
    }
}

register_activation_hook( __FILE__, 'tzsem_activate' );
register_deactivation_hook( __FILE__, 'tzsem_clear_scheduled_events' );
// Ephemeral encrypted recovery payloads must not survive deactivation. Native bookings are untouched.
function tzsem_clear_booking_recovery( $network_wide = false ) {
    require_once __DIR__ . '/includes/class-tzsem-connected-booking-recovery.php';
    TZSEM_Connected_Booking_Recovery::purge_network( $network_wide );
}
register_deactivation_hook( __FILE__, 'tzsem_clear_booking_recovery' );
function tzsem_clear_portal_identities( $network_wide = false ) {
    require_once __DIR__ . '/includes/class-tzsem-portal-identity-store.php';
    TZSEM_Portal_Identity_Store::purge_network( $network_wide );
}
register_deactivation_hook( __FILE__, 'tzsem_clear_portal_identities' );
add_action( 'plugins_loaded', 'tzsem_boot', 20 );

// Titan Zero UI pack (optional). The plugin works without the ui-pack folder.
if ( file_exists( __DIR__ . '/ui-pack/ui/tz-app-pack.php' ) ) { require_once __DIR__ . '/ui-pack/ui/tz-app-pack.php'; }

// Admin-only, nonce-verified site discovery for the booking customer selector.

// Bundled UI graphics catalogue (admin-only route).
if ( is_admin() ) {
    require_once __DIR__ . '/includes/class-tzsem-ui-graphics.php';
}
