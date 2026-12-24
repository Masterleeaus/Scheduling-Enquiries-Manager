<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/reminder.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom tables. Live transactional data must not be served from cache; values are bound with prepare() or %i placeholders.
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once dirname( __DIR__ ) . '/core/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-timed-notices.php';

if( !class_exists( 'TZSEM_Reminder' ) )
{
    /**
     * Reminder emails sent a set number of hours before each approved appointment.
     * Configured per calendar in the form editor.
     */
    class TZSEM_Reminder extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-Reminder";
		protected $name = "Reminder notifications for bookings";
		protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const KEY  = 'reminder';
        const HOOK = 'tzsem_addon_reminder_send';

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
			$this->description = $this->tr_apply("The add-on emails customers a reminder a set number of hours before each approved appointment.", 'titan-zero-scheduling-enquiries-manager' );
            // Register local callbacks regardless of the request company; each worker verifies the actual booking company.

            add_action( 'tzsem_process_data', array( $this, 'schedule_reminders' ), 40, 1 );
            add_action( self::HOOK, array( $this, 'send_reminder' ), 10, 5 );
            // A customer reschedule or a status change (approval, cancellation) re-queues the reminders.
            add_action( 'tzsem_booking_time_changed', array( $this, 'refresh_after_move' ), 20, 3 );
            add_action( 'tzsem_update_status', array( $this, 'refresh_after_status' ), 60, 2 );
        } // End __construct

        /************************ SETTINGS *****************************/

        public function get_addon_settings()
        {
            return TZSEM_Addon_Support::global_settings_block( self::KEY, self::defaults(), array(
                'hours' => array( 'label' => __( 'Send reminder before (hours)', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'int', 'help' => __( '0 turns reminders off.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'subject' => array( 'label' => __( 'Reminder email subject', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text', 'help' => '' ),
                'body' => array( 'label' => __( 'Reminder email message', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'textarea', 'help' => __( 'Placeholders:', 'titan-zero-scheduling-enquiries-manager' ) . ' %booking_id%, %service%, %date%, %start%, %end%.' ),
            ), __( 'Default for new calendars. Each calendar can change these in its own settings.', 'titan-zero-scheduling-enquiries-manager' ) );
        }

        public static function defaults()
        {
            return array(
                'hours'   => 0,
                'subject' => 'Reminder: your appointment on %date% at %start%',
                'body'    => "Hello,\n\nThis is a reminder of your booking #%booking_id% for %service% on %date% from %start% to %end%.\n\nThank you.",
            );
        }

        private static function specs()
        {
            return array(
                'hours'   => array( 'label' => __( 'Send reminder hours before', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'int',
                                    'help'  => '0 turns reminders off. Changes apply to bookings saved after the change.' ),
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

        /** Called after a booking is stored: schedule one reminder per appointment. */
        public function schedule_reminders( $tzsem_local_params )
        {
            TZSEM_Timed_Notices::schedule_booking( (array) $tzsem_local_params, self::KEY, self::HOOK, 'start', -1, self::defaults() );
        }

        /** Booking time changed: drop the queued reminders for the old slot and queue them for the new one. */
        public function refresh_after_move( $booking_id, $form_id, $company_id )
        {
            TZSEM_Timed_Notices::clear_booking( self::HOOK, $booking_id, $company_id );
            $this->queue_for_booking( $booking_id, $company_id );
        }

        /** Status changed (for example approved or cancelled): rebuild the queue. Delivery still checks the status. */
        public function refresh_after_status( $booking_id, $status )
        {
            global $wpdb;
            $booking_id = (int) $booking_id;
            if ( $booking_id < 1 || ! is_object( $wpdb ) ) { return; }
            $company_id = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT company_id FROM %i WHERE id=%d",
                $wpdb->prefix . TZSEM_Tables::BOOKINGS,
                $booking_id
            ) );
            if ( $company_id < 1 ) { return; }
            TZSEM_Timed_Notices::clear_booking( self::HOOK, $booking_id, $company_id );
            $this->queue_for_booking( $booking_id, $company_id );
        }

        /** Reads the booking's current slots and queues one reminder per appointment, scoped to its company. */
        private function queue_for_booking( $booking_id, $company_id )
        {
            global $wpdb;
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, formid, posted_data FROM %i WHERE id=%d AND company_id=%d",
                $wpdb->prefix . TZSEM_Tables::BOOKINGS,
                (int) $booking_id,
                (int) $company_id
            ) );
            if ( ! is_object( $row ) ) { return; }
            $tzsem_data = TZSEM_Stored_Data::decode_booking( $row->posted_data );
            if ( ! is_array( $tzsem_data ) || ! isset( $tzsem_data['apps'] ) || ! is_array( $tzsem_data['apps'] ) ) { return; }
            TZSEM_Timed_Notices::schedule_booking( array( 'itemnumber' => (int) $row->id, 'formid' => (int) $row->formid, 'apps' => $tzsem_data['apps'] ),
                self::KEY, self::HOOK, 'start', -1, self::defaults(), (int) $company_id );
        }

        /** Cron callback. Sends only to approved appointments that are still booked. */
        public function send_reminder( $booking_id, $index, $company_id = 0, $due = null, $revision = null )
        {
            return TZSEM_Timed_Notices::deliver( self::KEY, $booking_id, $index, array( '' ), self::defaults(), $company_id, $due, $revision );
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $tzsem_Reminder_obj = new TZSEM_Reminder();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $tzsem_Reminder_obj->get_addon_id() ] = $tzsem_Reminder_obj;
}
