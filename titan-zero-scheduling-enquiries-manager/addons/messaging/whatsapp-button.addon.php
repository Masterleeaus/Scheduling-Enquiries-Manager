<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/whatsapp-button.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once dirname( __DIR__ ) . '/core/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-ui-graphics.php';

if( !class_exists( 'TZSEM_WhatsappButton' ) )
{
    /**
     * Shows a "chat on WhatsApp" link under the booking form. Opens a chat with the
     * configured number and a prefilled message. No API account is needed.
     */
    class TZSEM_WhatsappButton extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-WhatsappButton";
		protected $name = "WhatsApp open chat button";
		protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const KEY = 'whatsapp';

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
			$this->description = $this->tr_apply("The add-on adds a WhatsApp chat button below the booking form.", 'titan-zero-scheduling-enquiries-manager' );
            if ( ! $this->addon_is_active() ) return;

            add_filter( 'tzsem_the_form', array( $this, 'append_button' ), 99, 2 );
        } // End __construct

        /************************ SETTINGS *****************************/

        public function get_addon_settings()
        {
            return TZSEM_Addon_Support::global_settings_block( self::KEY, self::defaults(), array(
                'number' => array( 'label' => __( 'WhatsApp number', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text', 'help' => __( 'International format, for example +61400000000.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'message' => array( 'label' => __( 'Pre-filled message', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text', 'help' => '' ),
                'label' => array( 'label' => __( 'Button label', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text', 'help' => '' ),
            ), __( 'Default for new calendars. Each calendar can change these in its own settings.', 'titan-zero-scheduling-enquiries-manager' ) );
        }

        public static function defaults()
        {
            return array(
                'number'  => '',
                'message' => __( 'Hello, I have a question about a booking.', 'titan-zero-scheduling-enquiries-manager' ),
                'label'   => __( 'Chat on WhatsApp', 'titan-zero-scheduling-enquiries-manager' ),
            );
        }

        public function get_addon_form_settings( $form_id )
        {
            $defaults = self::defaults();
            $request  = TZSEM_Addon_Support::form_request( self::KEY, $form_id );
            if ( null !== $request ) {
                TZSEM_Addon_Support::save_form_settings( self::KEY, $form_id, $defaults, $request );
            }
            $values = TZSEM_Addon_Support::form_settings( self::KEY, $form_id, $defaults );

            echo '<h3>' . esc_html( $this->name ) . '</h3>';
            echo '<input type="hidden" name="TZSEM_' . esc_attr( self::KEY ) . '_id" value="' . esc_attr( (string) (int) $form_id ) . '" />';
            TZSEM_Addon_Support::render_table( 'tz_sem_' . self::KEY . '_', array(
                'number'  => array( 'label' => __( 'WhatsApp number', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text',
                                    'help'  => __( 'Full international number, for example 61412345678. Digits only, no + or spaces needed.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'message' => array( 'label' => __( 'Prefilled message', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'textarea' ),
                'label'   => array( 'label' => __( 'Button label', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text' ),
            ), $values );
            return '';
        } // end get_addon_form_settings

        /************************ HOOKS *****************************/

        /** Appends the chat link after the form. Adds nothing when no valid number is set. */
        public function append_button( $html, $formid )
        {
            if ( ! is_string( $html ) ) { return $html; }
            $settings = TZSEM_Addon_Support::form_settings( self::KEY, (int) $formid, self::defaults() );
            $url      = TZSEM_Addon_Support::whatsapp_url( $settings['number'], $settings['message'] );
            if ( '' === $url ) { return $html; }

            return $html . '<p class="tzsem-chat-link" style="margin-top:12px;"><a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url( $url ) . '">' . wp_kses( TZSEM_UI_Graphics::channel_html( 'whatsapp', 24 ), TZSEM_UI_Graphics::allowed_html() ) . esc_html( $settings['label'] ) . '</a></p>';
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $tzsem_WhatsappButton_obj = new TZSEM_WhatsappButton();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $tzsem_WhatsappButton_obj->get_addon_id() ] = $tzsem_WhatsappButton_obj;
}
