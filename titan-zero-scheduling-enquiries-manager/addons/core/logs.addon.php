<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/logs.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/../../includes/class-tzsem-request-scalar.php';
require_once __DIR__.'/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';

if( !class_exists( 'TZSEM_ActivityLogsWidget' ) )
{
    /**
     * Keeps a log of booking changes (created, status changed, deleted) and shows
     * the most recent entries in the calendars list. Keeps the newest 500 entries.
     */
    class TZSEM_ActivityLogsWidget extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
        protected $addonID = "tzsem-ActivityLogsWidget";
        protected $name = 'Activity Logs';
        protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const OPTION = 'tzsem_activity_log';
        const MAX_ENTRIES = 500;
        const SHOW_ENTRIES = 100;

        /************************ CONSTRUCT *****************************/
        public function __construct()
        {
            $this->description = $this->tr_apply("The add-on logs booking additions, status changes and deletions, and shows the latest entries.", 'titan-zero-scheduling-enquiries-manager' );
            if ( ! $this->addon_is_active() ) return;

            add_action( 'tzsem_process_data', array( $this, 'log_created' ), 40, 1 );
            add_action( 'tzsem_update_status', array( $this, 'log_status' ), 40, 2 );
            add_action( 'tzsem_item_deleted', array( $this, 'log_deleted' ), 40, 1 );
        } // End __construct

        /************************ LOG STORAGE *****************************/

        public static function entries()
        {
            $log = get_option( self::OPTION, array() );
            return is_array( $log ) ? $log : array();
        }

        public static function record( $event, $booking_id, $formid, $detail = '' )
        {
            $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
            $tzsem_local_entry = array(
                'time'    => current_time( 'mysql' ),
                'event'   => (string) $event,
                'booking' => (int) $booking_id,
                'form'    => (int) $formid,
                'user'    => $user_id,
                'detail'  => (string) $detail,
            );
            $log = TZSEM_Addon_Support::append_log( self::entries(), $tzsem_local_entry, self::MAX_ENTRIES );
            update_option( self::OPTION, $log, false );
        }

        /************************ HOOKS *****************************/

        public function log_created( $tzsem_local_params )
        {
            if ( ! is_array( $tzsem_local_params ) ) { return; }
            $tzsem_local_count = isset( $tzsem_local_params['apps'] ) && is_array( $tzsem_local_params['apps'] ) ? count( $tzsem_local_params['apps'] ) : 0;
            $name  = isset( $tzsem_local_params['formname'] ) && is_string( $tzsem_local_params['formname'] ) ? $tzsem_local_params['formname'] : '';
            self::record( 'created', isset( $tzsem_local_params['itemnumber'] ) ? $tzsem_local_params['itemnumber'] : 0, isset( $tzsem_local_params['formid'] ) ? $tzsem_local_params['formid'] : 0,
                trim( $name . ' (' . $tzsem_local_count . ' appointment' . ( 1 === $tzsem_local_count ? '' : 's' ) . ')' ) );
        }

        public function log_status( $booking_id, $status = '' )
        {
            $tzsem_label = ( '' === (string) $status ) ? 'Approved' : (string) $status;
            self::record( 'status', $booking_id, 0, 'Status set to ' . $tzsem_label );
        }

        public function log_deleted( $booking_id )
        {
            self::record( 'deleted', $booking_id, 0, '' );
        }

        /************************ SETTINGS AND VIEWER *****************************/

        public function get_addon_settings()
        {
            $action = 'tz_sem_global_' . self::OPTION;
            if ( isset( $_POST['tz_sem_clear_log'] ) && isset( $_POST['_tz_sem_nonce'] ) && is_string( $_POST['_tz_sem_nonce'] ) && current_user_can( 'tz_sem_access' ) &&
                 wp_verify_nonce( tzsem_request_text( 'post', '_tz_sem_nonce' ), $action ) ) {
                update_option( self::OPTION, array(), false );
            }

            $entries = array_reverse( self::entries() );
            $shown   = array_slice( $entries, 0, self::SHOW_ENTRIES );

            ob_start();
            echo '<div class="tzsem-addons-container"><h2>' . esc_html( $this->name ) . '</h2>';
            /* translators: 1: number of entries shown, 2: total entries in the log, 3: maximum entries the log keeps. */
            echo '<p>' . esc_html( sprintf( __( 'Showing the latest %1$d of %2$d entries. The log keeps the newest %3$d.', 'titan-zero-scheduling-enquiries-manager' ), count( $shown ), count( $entries ), self::MAX_ENTRIES ) ) . '</p>';
            if ( empty( $shown ) ) {
                echo '<p><em>' . esc_html__( 'No activity has been logged yet.', 'titan-zero-scheduling-enquiries-manager' ) . '</em></p>';
            } else {
                echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Event', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Booking', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'User', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Details', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
                foreach ( $shown as $tzsem_local_entry ) {
                    echo '<tr>';
                    echo '<td>' . esc_html( isset( $tzsem_local_entry['time'] ) ? $tzsem_local_entry['time'] : '' ) . '</td>';
                    echo '<td>' . esc_html( self::event_label( isset( $tzsem_local_entry['event'] ) ? $tzsem_local_entry['event'] : '' ) ) . '</td>';
                    echo '<td>#' . esc_html( (string) ( isset( $tzsem_local_entry['booking'] ) ? (int) $tzsem_local_entry['booking'] : 0 ) ) . '</td>';
                    echo '<td>' . esc_html( (string) ( isset( $tzsem_local_entry['form'] ) ? (int) $tzsem_local_entry['form'] : 0 ) ) . '</td>';
                    echo '<td>' . esc_html( self::user_label( isset( $tzsem_local_entry['user'] ) ? (int) $tzsem_local_entry['user'] : 0 ) ) . '</td>';
                    echo '<td>' . esc_html( isset( $tzsem_local_entry['detail'] ) && is_scalar( $tzsem_local_entry['detail'] ) ? (string) $tzsem_local_entry['detail'] : '' ) . '</td>';
                    echo '</tr>';
                }
                echo '</tbody></table>';
            }
            echo '<form method="post" style="margin-top:12px;">';
            wp_nonce_field( $action, '_tz_sem_nonce' );
            echo '<input type="hidden" name="tz_sem_clear_log" value="1" />';
            submit_button( __( 'Clear log', 'titan-zero-scheduling-enquiries-manager' ), 'secondary', 'submit', false );
            echo '</form></div>';
            return ob_get_clean();
        }

        private static function event_label( $event )
        {
            switch ( $event ) {
                case 'created': return __( 'Booking created', 'titan-zero-scheduling-enquiries-manager' );
                case 'status':  return __( 'Status changed', 'titan-zero-scheduling-enquiries-manager' );
                case 'deleted': return __( 'Booking deleted', 'titan-zero-scheduling-enquiries-manager' );
            }
            return (string) $event;
        }

        private static function user_label( $user_id )
        {
            if ( $user_id <= 0 ) { return __( 'Visitor or system', 'titan-zero-scheduling-enquiries-manager' ); }
            $tzsem_user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
            return ( is_object( $tzsem_user ) && isset( $tzsem_user->user_login ) ) ? (string) $tzsem_user->user_login : '#' . $user_id;
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $TZSEM_ActivityLogsWidget_obj = new TZSEM_ActivityLogsWidget();

    // Add addon object to the objects list
    global $tzsem_addons_objs_list;
    $tzsem_addons_objs_list[ $TZSEM_ActivityLogsWidget_obj->get_addon_id() ] = $TZSEM_ActivityLogsWidget_obj;
}
