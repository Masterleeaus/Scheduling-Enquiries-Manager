<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/followup.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once dirname( __DIR__ ) . '/core/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-timed-notices.php';

if( !class_exists( 'TZSEM_FollowUp' ) )
{
    /**
     * Follow-up emails sent a set number of hours after each appointment ends.
     * Only approved or attended appointments receive one.
     */
    class TZSEM_FollowUp extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-FollowUp";
		protected $name = "FollowUp notifications for bookings";
		protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const KEY  = 'followup';
        const HOOK = 'tzsem_addon_followup_send';

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
			$this->description = $this->tr_apply("The add-on emails customers a follow-up a set number of hours after each appointment ends.", 'titan-zero-scheduling-enquiries-manager' );
            // Register local callbacks regardless of the request company; each worker verifies the actual booking company.

            add_action( 'tzsem_process_data', array( $this, 'schedule_followups' ), 40, 1 );
            add_action( self::HOOK, array( $this, 'send_followup' ), 10, 5 );
            add_action( 'tzsem_booking_time_changed', array( $this, 'refresh_after_move' ), 20, 3 );
            add_action( 'tzsem_update_status', array( $this, 'refresh_after_status' ), 60, 2 );
        } // End __construct

        /************************ SETTINGS *****************************/

        public function get_addon_settings()
        {
            return TZSEM_Addon_Support::global_settings_block( self::KEY, self::defaults(), array(
                'hours' => array( 'label' => __( 'Send follow-up after (hours)', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'int', 'help' => __( '0 turns follow-ups off.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'subject' => array( 'label' => __( 'Follow-up email subject', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text', 'help' => '' ),
                'body' => array( 'label' => __( 'Follow-up email message', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'textarea', 'help' => __( 'Placeholders:', 'titan-zero-scheduling-enquiries-manager' ) . ' %booking_id%, %service%, %date%.' ),
            ), __( 'Default for new calendars. Each calendar can change these in its own settings.', 'titan-zero-scheduling-enquiries-manager' ) );
        }

        public static function defaults()
        {
            return array(
                'hours'   => 0,
                'subject' => 'Thank you for your visit on %date%',
                'body'    => "Hello,\n\nThank you for booking #%booking_id% for %service% on %date%. We hope it went well.\n\nPlease get in touch if we can help with anything else.",
            );
        }

        private static function specs()
        {
            return array(
                'hours'   => array( 'label' => __( 'Send follow-up hours after the end', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'int',
                                    'help'  => '0 turns follow-ups off. Changes apply to bookings saved after the change.' ),
                'subject' => array( 'label' => __( 'Email subject', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text',
                                    'help'  => __( 'Placeholders:', 'titan-zero-scheduling-enquiries-manager' ) . ' %booking_id% %formname% %service% %date% %start% %end%' ),
                'body'    => array( 'label' => __( 'Email body', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'textarea',
                                    'help'  => __( 'Same placeholders as the subject. Plain text is sent.', 'titan-zero-scheduling-enquiries-manager' ) ),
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
            TZSEM_Addon_Support::render_table( 'tz_sem_' . self::KEY . '_', self::specs(), $values );
            return '';
        } // end get_addon_form_settings

        /************************ HOOKS *****************************/

        public function schedule_followups( $tzsem_local_params )
        {
            TZSEM_Timed_Notices::schedule_booking( (array) $tzsem_local_params, self::KEY, self::HOOK, 'end', 1, self::defaults() );
        }

        public function refresh_after_move( $booking_id, $form_id, $company_id ) {
            TZSEM_Timed_Notices::refresh_booking( self::KEY, self::HOOK, 'end', 1, self::defaults(), $booking_id, $company_id );
        }

        public function refresh_after_status( $booking_id, $status ) {
            global $wpdb;
            $id=(int)$booking_id;
            if($id<1){return;}
            $company=(int)$wpdb->get_var($wpdb->prepare('SELECT company_id FROM %i WHERE id=%d',$wpdb->prefix.TZSEM_Tables::BOOKINGS,$id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom table; live booking data must not be served from cache.
            if($company>0&&empty($wpdb->last_error)){TZSEM_Timed_Notices::refresh_booking(self::KEY,self::HOOK,'end',1,self::defaults(),$id,$company);}
        }

        /** Cron callback. Approved and attended appointments only. */
        public function send_followup( $booking_id, $index, $company_id = 0, $due = null, $revision = null )
        {
            return TZSEM_Timed_Notices::deliver( self::KEY, $booking_id, $index, array( '', 'Attended' ), self::defaults(), $company_id, $due, $revision );
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $tzsem_FollowUp_obj = new TZSEM_FollowUp();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $tzsem_FollowUp_obj->get_addon_id() ] = $tzsem_FollowUp_obj;
}
