<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom tables. Live transactional data must not be served from cache; values are bound with prepare() or %i placeholders.

if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/includes/class-tzsem-request-scalar.php';
/* Scheduling & Enquiries Manager boot. Loads with standalone services or optional suite integrations. */
global $tzsem_plugin, $tzsem_addons_active_list, $tzsem_addons_objs_list;
require_once dirname( __FILE__ ) . '/includes/class-tzsem-business-schema.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-scoped-store.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-tenant-storage.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-intent-engine.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-knowledge-store.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-answer-cache.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-business-facts.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-embedding-provider.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-faq-search.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-form-access.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-vertical-registry.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-page.php';
require_once dirname( __FILE__ ) . '/includes/class-tzsem-builtin-verticals.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-status-api.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-business-knowledge.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-service-contract-rest.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-local-rest-api.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-addon-loader.php';

// loading add-ons
// -----------------------------------------
global $tzsem_addons_active_list, // List of addon IDs
	   $tzsem_addons_objs_list; // List of addon objects

$tzsem_addons_active_list = array();
if (!is_array($tzsem_addons_objs_list))
    $tzsem_addons_objs_list	 = array();

function tzsem_loading_add_ons()
{
	global $tzsem_addons_active_list, // List of addon IDs
		   $tzsem_addons_objs_list; // List of addon objects

    // Get the list of active addons
	$tzsem_addons_active_list = TZSEM_Scoped_Store::get_for_boot( 'tz_sem_addons_active_list', array() );
    if (!is_array($tzsem_addons_active_list))
        $tzsem_addons_active_list	 = array();
    
    // Local workers must be mounted even when the current request has no enabled add-ons.
    // They revalidate each booking/company at schedule/delivery time. Do not load any provider add-on here.
    require_once __DIR__ . '/addons/messaging/reminder.addon.php';
    require_once __DIR__ . '/addons/messaging/followup.addon.php';
    require_once __DIR__ . '/addons/bookings/auto-cancel-pending-status.addon.php';

    // --- ONE-TIME CHECK TO ENABLE CACHE ADD-ON ---
    //if ( ! get_option( 'tz_sem_cache_addon_initializeda', false ) ) {
    //    if ( ! in_array( 'tzsem-Cache', $tzsem_addons_active_list ) ) {
    //        $tzsem_addons_active_list[] = 'tzsem-Cache';
    //        update_option( 'tz_sem_addons_active_list', $tzsem_addons_active_list );
    //    }
    //    update_option( 'tz_sem_cache_addon_initializeda', '1' );
    //}
    // ---------------------------------------------
    
	if( !empty( $tzsem_addons_active_list )
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
        || ( isset( $_GET["page"] ) && tzsem_request_text( 'get', "page" ) == "tzsem" )
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
        || ( isset( $_GET["page"] ) && in_array( tzsem_request_text( 'get', "page" ), array( "tz_sem_addons", "tzsem_addons" ), true ) )
        // The setup wizard's page must exist even when no add-on is switched on, or WordPress shows "not allowed".
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for routing; this code path changes no state.
        || ( isset( $_GET["page"] ) && tzsem_request_text( 'get', "page" ) == "tzsem-setup" )
      )
	{
		$path = dirname( __FILE__ ).'/addons';
		// Group folders are listed by TZSEM_Addon_Loader, core first.
		foreach ( TZSEM_Addon_Loader::files( $path ) as $tzsem_addon_file )
		{
			require_once $tzsem_addon_file;
		}
	}
}



/* initialization / install */

include_once dirname( __FILE__ ) . '/classes/tzsem-base-class.inc.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-scheduling-rules.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-intake-mode.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-admin-menu.php';
TZSEM_Admin_Menu::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-about-page.php';
TZSEM_About_Page::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-ai-services-page.php';
TZSEM_AI_Services_Page::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-connected-booking-admin.php';
TZSEM_Connected_Booking_Admin::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-connected-booking-recovery.php';
TZSEM_Connected_Booking_Recovery::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-ai-monthly-insights.php';
TZSEM_Ai_Monthly_Insights::register();
include_once dirname( __FILE__ ) . '/includes/ai-assist/class-tzsem-ai-language-settings.php';
TZSEM_AI_Language_Settings::register();
include_once dirname( __FILE__ ) . '/includes/ai-assist/class-tzsem-ai-smart-reply-screen.php';
TZSEM_AI_Smart_Reply_Screen::register();
include_once dirname( __FILE__ ) . '/includes/ai-assist/class-tzsem-ai-summary-screen.php';
TZSEM_AI_Summary_Screen::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-admin-notices.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-view.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-admin-layout.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-shared-store.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-service-details.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-dashboard-figures.php';
TZSEM_Admin_Notices::register();
TZSEM_Admin_Layout::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-addon-support.php';
include_once dirname( __FILE__ ) . '/tzsem-main-class.inc.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-scheduling-plugin.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-scheduling-preview.php';
TZSEM_Scheduling_Preview::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-integration-events.php';
TZSEM_Integration_Events::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-webhooks.php';
TZSEM_Webhooks::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-privacy-exporter.php';
TZSEM_Privacy_Exporter::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-booking-uploads.php';
TZSEM_Booking_Uploads::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-quote-request-share.php';
TZSEM_Quote_Request_Share::register();
require_once __DIR__ . '/includes/class-tzsem-timed-notice-attempt.php';
TZSEM_Timed_Notice_Attempt::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-resource-admin.php';
TZSEM_Resource_Admin::register();
TZSEM_Service_Details::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-enquiry-review.php';
TZSEM_Enquiry_Review::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-enquiry-outcomes.php';
TZSEM_Enquiry_Outcomes::register();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-enquiry-triage.php';
TZSEM_Enquiry_Triage::register();
// Guided booking step and cancel/reschedule assistant: read-only REST entry points (issue #336).
require_once dirname( __FILE__ ) . '/includes/class-tzsem-guided-booking-runtime.php';
TZSEM_Guided_Booking_Runtime::register();
// Booking pipeline: managers, approval and supervisor for assistant and channel bookings.
include_once dirname( __FILE__ ) . '/includes/class-tzsem-pipeline-rules.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-pipeline.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-pipeline-screen.php';
TZSEM_Pipeline::register();
TZSEM_Pipeline_Notification_Outbox::boot();
require_once dirname( __FILE__ ) . '/includes/class-tzsem-customer-event-outbox.php';
TZSEM_Customer_Event_Outbox::boot();
TZSEM_Pipeline_Screen::register();



$tzsem_plugin = new TZSEM_Scheduling_Plugin;
add_action('tzsem_process_data_before_insert', array($tzsem_plugin, 'begin_capacity_reservation'), PHP_INT_MIN, 1);
add_action('tzsem_process_data', array($tzsem_plugin, 'finish_capacity_reservation'), PHP_INT_MIN, 1);
// A rejected/failed submission must release its per-calendar database lock as
// reliably as a successful insert, including invalid customer and insert errors.
add_action('tzsem_process_data_insert_failed', array($tzsem_plugin, 'finish_capacity_reservation'), PHP_INT_MIN, 1);


// Customer self-service, status emails, and the messaging and sync framework. These load on every
// site. Each one stays idle until it is used: status emails are sent only when an administrator
// changes a booking's status, and the vendor adapters that the framework classes expect are added
// by separate add-ons.
include_once dirname( __FILE__ ) . '/includes/class-tzsem-customer-cancellation.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-customer-rescheduling.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-client-portal.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-settings-extras.php';
TZSEM_Settings_Extras::register();
include_once dirname( __FILE__ ) . '/includes/class-tzsem-status-update-emails.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-addon-records.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-outbox.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-sync-queue.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-sms-provider.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-captcha-gate.php';
include_once dirname( __FILE__ ) . '/includes/class-tzsem-sync-addon.php';
( new TZSEM_Customer_Cancellation() )->register();
( new TZSEM_Customer_Rescheduling( $tzsem_plugin ) )->register();
( new TZSEM_Client_Portal() )->register();
require_once __DIR__ . '/includes/class-tzsem-local-waitlist.php';
TZSEM_Local_Waitlist::register();
( new TZSEM_Status_Update_Emails() )->register();
TZSEM_Outbox::boot();

// Without the GD library the booking CAPTCHA cannot be drawn, so it is skipped and bookings still work.
// Tell the administrator, so the protection is not missing silently.
add_action( 'admin_notices', function () {
    if ( function_exists( 'imagecreatetruecolor' ) || ! current_user_can( 'tz_sem_access' ) ) { return; }
    if ( 'false' === get_option( 'cv_enable_captcha', 'true' ) ) { return; }
    echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Scheduling & Enquiries Manager: the PHP GD library is not installed, so the booking CAPTCHA is turned off. Ask your host to enable GD to protect your booking form from automated submissions.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
} );
add_action( 'media_buttons', array($tzsem_plugin, 'insert_button'), 11);
add_action( 'init', array($tzsem_plugin, 'data_management'));
add_action( 'wp_loaded', array($tzsem_plugin, 'data_management_loaded'));
// Scheduling & Enquiries Manager boots during plugins_loaded. A callback added at a lower priority than the running one is never called,
// so when plugins_loaded has already started, run the loader now. Otherwise the add-on loader (and the setup wizard
// class) never loads on web requests and admin.php?page=tzsem-setup returns "not allowed".
if ( did_action( 'plugins_loaded' ) ) {
    $tzsem_plugin->data_management_pluginsloaded();
} else {
    add_action( 'plugins_loaded', array($tzsem_plugin, 'data_management_pluginsloaded'), -1);
}

if ( is_admin() ) {


    add_action('admin_enqueue_scripts', array($tzsem_plugin,'insert_adminScripts'), 1);
    add_filter("plugin_action_links_".plugin_basename( dirname( __FILE__ ) . '/titan-zero-scheduling-enquiries-manager.php' ), array($tzsem_plugin,'plugin_page_links'));
    add_action('admin_menu', array($tzsem_plugin,'admin_menu') );
    add_action('enqueue_block_editor_assets', array($tzsem_plugin,'gutenberg_block'));


} else {
    add_shortcode( $tzsem_plugin->shorttag, array($tzsem_plugin, 'filter_content') );
    add_shortcode( 'TZSEM_SCHEDULING_LIST', array($tzsem_plugin, 'filter_list') );
}

// register gutenberg block
if (function_exists('register_block_type'))
{
    add_action( 'init', 'tzsem_hour_register_dynamic_block' );

    function tzsem_hour_register_dynamic_block() {
        global $tzsem_plugin;

        register_block_type( 'tzsemhour/form-rendering', array(
            'api_version'     => 3,
            'attributes'      => array(
                'formId'      => array(
                    'type' => 'string',
                ),
                'instanceId'  => array(
                    'type' => 'string',
                ),
            ),
            'render_callback' => array( $tzsem_plugin, 'render_form_admin' ),
        ) );
    }
}

add_filter( 'block_categories_all', 'tzsem_hour_register_block_category', 10, 2 );

function tzsem_hour_register_block_category( $categories, $post ) {
    return array_merge(
        $categories,
        array(
            array(
                'slug'  => 'tzsemhour',
                'title' => __( 'Scheduling & Enquiries Manager', 'titan-zero-scheduling-enquiries-manager' ),
            ),
        )
    );
}




add_filter('autoptimize_filter_js_exclude', 'tzsem_hour_autoptimize_filter_js_exclude' );
function tzsem_hour_autoptimize_filter_js_exclude($excluded)
{
    return $excluded.",jquery.ui.datepicker-fr-CA.js,".
                     "jquery.ui.datepicker-es_ES.js,".
                     "jquery.ui.datepicker-no.js,".
                     "jquery.ui.datepicker-he_IL.js,".
                     "jquery.ui.datepicker-pt_BR.js,".
                     "jquery.ui.datepicker-ro_RO.js,".
                     "jquery.ui.datepicker-ru_RU.js,".
                     "jquery.ui.datepicker-sk_SK.js,".
                     "jquery.ui.datepicker-sl_SI.js,".
                     "jquery.ui.datepicker-sr_SR.js,".
                     "jquery.ui.datepicker-sv_SE.js,".
                     "jquery.ui.datepicker-tr_TR.js,".
                     "jquery.ui.datepicker-zh_CN.js,".
                     "jquery.ui.datepicker-zh_TW.js,".
                     "jquery.ui.datepicker-nl_NL.js,".
                     "jquery.ui.datepicker-pl_PL.js,".
                     "jquery.ui.datepicker-pt_PT.js,".
                     "jquery.ui.datepicker-bg_BG.js,".
                     "jquery.ui.datepicker-bs_BA.js,".
                     "jquery.ui.datepicker-cs_CZ.js,".
                     "jquery.ui.datepicker-da_DK.js,".
                     "jquery.ui.datepicker-de_DE.js,".
                     "jquery.ui.datepicker-eo_EO.js,".
                     "jquery.ui.datepicker-fa_IR.js,".
                     "jquery.ui.datepicker-fr_FR.js,".
                     "jquery.ui.datepicker-gl_ES.js,".
                     "jquery.ui.datepicker-hi_IN.js,".
                     "jquery.ui.datepicker-hu_HU.js,".
                     "jquery.ui.datepicker-hy_AM.js,".
                     "jquery.ui.datepicker-id_ID.js,".
                     "jquery.ui.datepicker-it_IT.js,".
                     "jquery.ui.datepicker-ka_GE.js,".
                     "jquery.ui.datepicker-ko_KR.js,".
                     "jquery.ui.datepicker-lt_LT.js,".
                     "jquery.ui.datepicker-ms_MY.js,".
                     "jquery.ui.datepicker-nb_NO.js,".
                     "jquery.ui.datepicker-be_BY.js,".
                     "jquery.ui.datepicker-mk_MK.js,".
                     "jquery.ui.datepicker-ml_IN.js,".
                     "jquery.ui.datepicker-az.js,".
                     "jquery.ui.datepicker-af.js,".
                     "jquery.ui.datepicker-ar.js,".
                     "jquery.ui.datepicker-ca.js,".
                     "jquery.ui.datepicker-el.js,".
                     "jquery.ui.datepicker-et.js,".
                     "jquery.ui.datepicker-eu.js,".
                     "jquery.ui.datepicker-fi.js,".
                     "jquery.ui.datepicker-hr.js,".
                     "jquery.ui.datepicker-ja.js,".
                     "jquery.ui.datepicker-lv.js,".
                     "jquery.ui.datepicker-sq.js,".
                     "jquery.ui.datepicker-ta.js,".
                     "jquery.ui.datepicker-th.js,".
                     "jquery.ui.datepicker-uk.js,".
                     "jquery.ui.datepicker-vi.js,".
                     "jquery.validate.min.js,tzsem-form-json.js,jquery.validate.js";
}


// code for compatibility with third party scripts

add_filter('litespeed_cache_optimize_js_excludes', 'tzsem_hour_litespeed_cache_optimize_js_excludes' );
function tzsem_hour_litespeed_cache_optimize_js_excludes($tzsem_options)
{
    return  "jquery.ui.datepicker-fr-CA.js\n".
                     "jquery.ui.datepicker-es_ES.js\n".
                     "jquery.ui.datepicker-no.js\n".
                     "jquery.ui.datepicker-he_IL.js\n".
                     "jquery.ui.datepicker-pt_BR.js\n".
                     "jquery.ui.datepicker-ro_RO.js\n".
                     "jquery.ui.datepicker-ru_RU.js\n".
                     "jquery.ui.datepicker-sk_SK.js\n".
                     "jquery.ui.datepicker-sl_SI.js\n".
                     "jquery.ui.datepicker-sr_SR.js\n".
                     "jquery.ui.datepicker-sv_SE.js\n".
                     "jquery.ui.datepicker-tr_TR.js\n".
                     "jquery.ui.datepicker-zh_CN.js\n".
                     "jquery.ui.datepicker-zh_TW.js\n".
                     "jquery.ui.datepicker-nl_NL.js\n".
                     "jquery.ui.datepicker-pl_PL.js\n".
                     "jquery.ui.datepicker-pt_PT.js\n".
                     "jquery.ui.datepicker-bg_BG.js\n".
                     "jquery.ui.datepicker-bs_BA.js\n".
                     "jquery.ui.datepicker-cs_CZ.js\n".
                     "jquery.ui.datepicker-da_DK.js\n".
                     "jquery.ui.datepicker-de_DE.js\n".
                     "jquery.ui.datepicker-eo_EO.js\n".
                     "jquery.ui.datepicker-fa_IR.js\n".
                     "jquery.ui.datepicker-fr_FR.js\n".
                     "jquery.ui.datepicker-gl_ES.js\n".
                     "jquery.ui.datepicker-hi_IN.js\n".
                     "jquery.ui.datepicker-hu_HU.js\n".
                     "jquery.ui.datepicker-hy_AM.js\n".
                     "jquery.ui.datepicker-id_ID.js\n".
                     "jquery.ui.datepicker-it_IT.js\n".
                     "jquery.ui.datepicker-ka_GE.js\n".
                     "jquery.ui.datepicker-ko_KR.js\n".
                     "jquery.ui.datepicker-lt_LT.js\n".
                     "jquery.ui.datepicker-ms_MY.js\n".
                     "jquery.ui.datepicker-nb_NO.js\n".
                     "jquery.ui.datepicker-be_BY.js\n".
                     "jquery.ui.datepicker-mk_MK.js\n".
                     "jquery.ui.datepicker-ml_IN.js\n".
                     "jquery.ui.datepicker-az.js\n".
                     "jquery.ui.datepicker-af.js\n".
                     "jquery.ui.datepicker-ar.js\n".
                     "jquery.ui.datepicker-ca.js\n".
                     "jquery.ui.datepicker-el.js\n".
                     "jquery.ui.datepicker-et.js\n".
                     "jquery.ui.datepicker-eu.js\n".
                     "jquery.ui.datepicker-fi.js\n".
                     "jquery.ui.datepicker-hr.js\n".
                     "jquery.ui.datepicker-ja.js\n".
                     "jquery.ui.datepicker-lv.js\n".
                     "jquery.ui.datepicker-sq.js\n".
                     "jquery.ui.datepicker-ta.js\n".
                     "jquery.ui.datepicker-th.js\n".
                     "jquery.ui.datepicker-uk.js\n".
                     "jquery.ui.datepicker-vi.js\n".
                     "jquery.validate.min.js\ntzsem-form-json.js\njquery.validate.js\njquery.js\n".$tzsem_options;
}

add_filter('option_sbp_settings', 'tzsem_hour_sbp_fix_conflict' );
function tzsem_hour_sbp_fix_conflict($tzsem_option)
{
    if(!is_admin())
    {
       if(is_array($tzsem_option) && isset($tzsem_option['jquery_to_footer']))
           unset($tzsem_option['jquery_to_footer']);
    }
    return $tzsem_option;
}

function tzsem_hour_tp_disable_filter()
{
    return false;
}



// prevent non-admin users from using the list shortcode
add_filter( 'content_save_pre', function ( $content ) {

    if ( current_user_can( 'tz_sem_access' ) ) {
        return $content;
    }
    
    $content = preg_replace(
        '/\[TZSEM_SCHEDULING_LIST[^\]]*\]/',
        '',
        $content
    );

    return $content;
});


// Exclude from SiteGround Speed Optimizer JS Combination
add_filter( 'sgo_javascript_combine_exclude', 'tzsem_hour_exclude_js_from_combination' );
function tzsem_hour_exclude_js_from_combination( $exclude_list ) {
    $exclude_list[] = 'tz_sem_scheduling_language_file';
    $exclude_list[] = 'tz_sem_scheduling_builder_script';
    return $exclude_list;
}

// Exclude from SiteGround Speed Optimizer JS Minification
add_filter( 'sgo_js_minify_exclude', 'tzsem_hour_exclude_js_from_minification' );
    function tzsem_hour_exclude_js_from_minification( $exclude_list ) {
    $exclude_list[] = 'tz_sem_scheduling_language_file';
    $exclude_list[] = 'tz_sem_scheduling_builder_script';
    return $exclude_list;
}
