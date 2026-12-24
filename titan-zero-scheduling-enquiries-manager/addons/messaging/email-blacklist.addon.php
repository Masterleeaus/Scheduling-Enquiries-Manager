<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/email-blacklist.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once dirname( __DIR__ ) . '/core/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';

if( !class_exists( 'TZSEM_EmailBlacklistaddon' ) )
{
    /**
     * Refuses public bookings made with listed email addresses or domains.
     * Entries are site-wide: one per line, a full address, a domain, or @domain.
     */
    class TZSEM_EmailBlacklistaddon extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-EmailBlacklist";
		protected $name = "Email Blacklist";
		protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const KEY = 'emailblacklist';

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
			$this->description = $this->tr_apply("The add-on refuses public bookings made with blacklisted email addresses or domains.", 'titan-zero-scheduling-enquiries-manager' );
            if ( ! $this->addon_is_active() ) return;

            add_action( 'tzsem_process_data_before_insert', array( $this, 'check_submission' ), 5, 1 );
        } // End __construct

        /************************ SETTINGS *****************************/

        public static function defaults()
        {
            return array(
                'entries' => '',
                'message' => __( 'This email address cannot be used to make bookings. Please contact us if you believe this is a mistake.', 'titan-zero-scheduling-enquiries-manager' ),
            );
        }

        /** Translates the built-in default when it is shown to a visitor. Stored values are never changed. */
        public static function visitor_message( $message )
        {
            if ( self::defaults()['message'] !== $message ) { return $message; }
            return __( 'This email address cannot be used to make bookings. Please contact us if you believe this is a mistake.', 'titan-zero-scheduling-enquiries-manager' );
        }

        public function get_addon_settings()
        {
            $defaults = self::defaults();
            $request  = TZSEM_Addon_Support::global_request( self::KEY );
            if ( null !== $request ) {
                TZSEM_Addon_Support::save_global_settings( self::KEY, $defaults, array(
                    'entries' => sanitize_textarea_field( (string) ( $request['entries'] ?? '' ) ),
                    'message' => sanitize_text_field( (string) ( $request['message'] ?? '' ) ),
                ) );
            }
            $values = TZSEM_Addon_Support::global_settings( self::KEY, $defaults );

            ob_start();
            echo '<div class="tzsem-addons-container"><h2>' . esc_html( $this->name ) . '</h2>';
            echo '<form method="post">';
            wp_nonce_field( 'tz_sem_global_' . self::KEY, '_tz_sem_nonce' );
            echo '<input type="hidden" name="tz_sem_save_' . esc_attr( self::KEY ) . '" value="1" />';
            TZSEM_Addon_Support::render_table( 'tz_sem_global_' . self::KEY . '_', array(
                'entries' => array( 'label' => __( 'Blacklisted emails and domains', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'textarea',
                                    'help'  => __( 'One per line: a full address (name@example.com), a domain (example.com, which also covers subdomains) or @example.com.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'message' => array( 'label' => __( 'Message shown to the customer', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text' ),
            ), $values );
            submit_button( __( 'Save settings', 'titan-zero-scheduling-enquiries-manager' ), 'secondary', 'submit', false );
            echo '</form></div>';
            return ob_get_clean();
        }

        /************************ HOOKS *****************************/

        /** Runs before insert. Stops the submission when the customer's email is listed. */
        public function check_submission( $tzsem_local_params )
        {
            if ( defined( 'TZSEM_HOUR_BLOCK_TIMES_PROCESS' ) ) { return; }
            if ( is_admin() && current_user_can( 'tz_sem_access' ) ) { return; } // Staff-entered bookings are trusted.

            global $tzsem_plugin;
            $field = is_object( $tzsem_plugin ) ? $tzsem_plugin->get_option( 'cu_user_email_field', 'email' ) : 'email';
            if ( ! is_array( $tzsem_local_params ) || ! isset( $tzsem_local_params[ $field ] ) || ! is_string( $tzsem_local_params[ $field ] ) ) { return; }

            $settings = TZSEM_Addon_Support::global_settings( self::KEY, self::defaults() );
            $entries  = TZSEM_Addon_Support::parse_entries( $settings['entries'] );
            if ( TZSEM_Addon_Support::address_listed( $tzsem_local_params[ $field ], $entries ) ) {
                echo esc_html( self::visitor_message( $settings['message'] ) );
                exit;
            }
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $TZSEM_EmailBlacklistaddon_obj = new TZSEM_EmailBlacklistaddon();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $TZSEM_EmailBlacklistaddon_obj->get_addon_id() ] = $TZSEM_EmailBlacklistaddon_obj;
}
