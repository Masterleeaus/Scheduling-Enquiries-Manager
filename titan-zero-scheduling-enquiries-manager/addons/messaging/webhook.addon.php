<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/webhook.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once dirname( __DIR__ ) . '/core/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';

if( !class_exists( 'TZSEM_WebHook' ) )
{
    /**
     * Sends signed booking events to one HTTPS endpoint. Delivery itself lives in
     * the core webhook module (includes/class-tzsem-webhooks.php); this
     * add-on supplies the destination and secret from the site settings.
     *
     * Events: booking.created and booking.status_update_attempted, schema version 1.
     * Each request is signed with HMAC-SHA256 in X-TZFD-Signature.
     */
    class TZSEM_WebHook extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-WebHook";
		protected $name = "WebHook";
		protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const KEY = 'webhook';

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
			$this->description = $this->tr_apply("The add-on sends signed booking events to an HTTPS endpoint you control.", 'titan-zero-scheduling-enquiries-manager' );
            if ( ! $this->addon_is_active() ) return;

            add_filter( 'tzsem_webhook_config', array( $this, 'provide_config' ), 10, 1 );
        } // End __construct

        /************************ SETTINGS *****************************/

        public static function defaults()
        {
            return array(
                'url'    => '',
                'secret' => '',
            );
        }

        public function get_addon_settings()
        {
            $defaults = self::defaults();
            $notice   = '';
            $request  = TZSEM_Addon_Support::global_request( self::KEY );
            if ( null !== $request ) {
                $current = TZSEM_Addon_Support::global_settings( self::KEY, $defaults );
                $url     = isset( $request['url'] ) ? sanitize_text_field( (string) $request['url'] ) : '';
                $secret  = isset( $request['secret'] ) ? sanitize_text_field( (string) $request['secret'] ) : '';
                if ( '' === $secret ) { $secret = $current['secret']; } // Blank keeps the stored secret.

                if ( null === TZSEM_Addon_Support::webhook_settings( $url, $secret ) ) {
                    $notice = '<div class="notice notice-error inline"><p>' . esc_html__( 'Enter an https:// address and a secret of at least 32 characters. Nothing was saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
                } else {
                    TZSEM_Addon_Support::save_global_settings( self::KEY, $defaults, array( 'url' => esc_url_raw( $url ), 'secret' => $secret ) );
                    $notice = '<div class="notice notice-success inline"><p>' . esc_html__( 'Webhook settings saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
                }
            }

            $stored = TZSEM_Addon_Support::global_settings( self::KEY, $defaults );
            $active = null !== TZSEM_Addon_Support::webhook_settings( $stored['url'], $stored['secret'] );

            ob_start();
            echo '<div class="tzsem-addons-container"><h2>' . esc_html( $this->name ) . '</h2>';
            echo wp_kses_post( $notice );
            echo '<p>' . esc_html( $active ? __( 'Status: sending events.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Status: not sending. Enter a destination and secret below.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
            echo '<form method="post">';
            wp_nonce_field( 'tz_sem_global_' . self::KEY, '_tz_sem_nonce' );
            echo '<input type="hidden" name="tz_sem_save_' . esc_attr( self::KEY ) . '" value="1" />';
            TZSEM_Addon_Support::render_table( 'tz_sem_global_' . self::KEY . '_', array(
                'url'    => array( 'label' => __( 'Destination URL', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text',
                                   'help'  => __( 'Must be https:// with no username, password or fragment.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'secret' => array( 'label' => __( 'Signing secret', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'password',
                                   'help'  => __( 'At least 32 characters. Stored encrypted in the site database; leave blank to keep the current secret. Verify the signature on your server with HMAC-SHA256 over the raw body.', 'titan-zero-scheduling-enquiries-manager' ) ),
            ), array( 'url' => $stored['url'] ) );
            submit_button( __( 'Save settings', 'titan-zero-scheduling-enquiries-manager' ), 'secondary', 'submit', false );
            echo '</form></div>';
            return ob_get_clean();
        }

        /************************ HOOKS *****************************/

        /** Supplies the destination to the core webhook sender. Empty when not configured. */
        public function provide_config( $settings )
        {
            $stored = TZSEM_Addon_Support::global_settings( self::KEY, self::defaults() );
            $config = TZSEM_Addon_Support::webhook_settings( $stored['url'], $stored['secret'] );
            return ( null === $config ) ? array() : $config;
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $tzsem_webhook_obj = new TZSEM_WebHook();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $tzsem_webhook_obj->get_addon_id() ] = $tzsem_webhook_obj;
}
