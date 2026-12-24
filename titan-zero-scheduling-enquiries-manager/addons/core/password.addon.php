<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/password.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/../../includes/class-tzsem-request-scalar.php';
require_once __DIR__.'/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';

if( !class_exists( 'TZSEM_Passwordaddon' ) )
{
    /**
     * Requires a shared password before the public form accepts a booking.
     * Set per calendar. The password is stored as a one-way hash, so it cannot
     * be read back; entering a new one replaces it. Passwords saved before
     * hashing was added are upgraded the first time they are used.
     */
    class TZSEM_Passwordaddon extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-Password";
		protected $name = "Password for making bookings";
		protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const KEY        = 'password';
        const FIELD_NAME = 'tz_sem_form_password';
        const NONCE_ACTION = 'tz_sem_booking_password';
        const NONCE_FIELD  = 'tz_sem_booking_password_nonce';

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
			$this->description = $this->tr_apply("The add-on requires customers to enter a password before a booking is accepted.", 'titan-zero-scheduling-enquiries-manager' );
            if ( ! $this->addon_is_active() ) return;

            add_filter( 'tzsem_the_form', array( $this, 'add_password_field' ), 98, 2 );
            add_action( 'tzsem_process_data_before_insert', array( $this, 'check_submission' ), 7, 1 );
        } // End __construct

        /************************ SETTINGS *****************************/

        public function get_addon_settings()
        {
            return TZSEM_Addon_Support::global_settings_block( self::KEY, self::defaults(), array(
                'password' => array( 'label' => __( 'Booking password', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'password', 'help' => __( 'Customers must enter this to make a booking. Leave blank to keep the current password.', 'titan-zero-scheduling-enquiries-manager' ) ),
            ), __( 'Default for new calendars. Each calendar can change these in its own settings.', 'titan-zero-scheduling-enquiries-manager' ) );
        }

        public static function defaults()
        {
            return array( 'password' => '' );
        }

        public function get_addon_form_settings( $form_id )
        {
            $defaults = self::defaults();
            $current  = TZSEM_Addon_Support::form_settings( self::KEY, $form_id, $defaults );
            $request  = TZSEM_Addon_Support::form_request( self::KEY, $form_id );
            if ( null !== $request ) {
                if ( ! empty( $request['clear'] ) ) {
                    $request['password'] = '';
                } elseif ( ! isset( $request['password'] ) || '' === trim( (string) $request['password'] ) ) {
                    $request['password'] = $current['password']; // Blank keeps the current password.
                }
                TZSEM_Addon_Support::save_form_settings( self::KEY, $form_id, $defaults, $request );
                $current = TZSEM_Addon_Support::form_settings( self::KEY, $form_id, $defaults );
            }

            echo '<h3>' . esc_html( $this->name ) . '</h3>';
            echo '<input type="hidden" name="TZSEM_' . esc_attr( self::KEY ) . '_id" value="' . esc_attr( (string) (int) $form_id ) . '" />';
            TZSEM_Addon_Support::render_table( 'tz_sem_' . self::KEY . '_', array(
                'password' => array( 'label' => __( 'Booking password', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'password',
                                     'help'  => ( '' !== $current['password'] ? __( 'A password is set. ', 'titan-zero-scheduling-enquiries-manager' ) : __( 'No password is set. ', 'titan-zero-scheduling-enquiries-manager' ) ) . __( 'Customers must enter it on the form.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'clear'    => array( 'label' => __( 'Remove the password', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'bool' ),
            ), array() );
            return '';
        } // end get_addon_form_settings

        /************************ HOOKS *****************************/

        /** Adds the password input just before the submit button of this calendar's form. */
        public function add_password_field( $html, $formid )
        {
            $settings = TZSEM_Addon_Support::form_settings( self::KEY, (int) $formid, self::defaults() );
            if ( '' === $settings['password'] || ! is_string( $html ) ) { return $html; }

            $field = '<div class="tzsem-form-password" style="margin:8px 0;">'
                   . '<label for="' . esc_attr( self::FIELD_NAME . '_' . (int) $formid ) . '">' . esc_html__( 'Booking password', 'titan-zero-scheduling-enquiries-manager' ) . '</label><br />'
                   . '<input type="password" autocomplete="off" required="required" id="' . esc_attr( self::FIELD_NAME . '_' . (int) $formid ) . '" name="' . esc_attr( self::FIELD_NAME ) . '" />'
                   . wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false, false )
                   . '</div>';

            if ( 1 === preg_match( '/<div id="tz_sem_subbtn/', $html, $m, PREG_OFFSET_CAPTURE ) ) {
                $pos = $m[0][1];
                return substr( $html, 0, $pos ) . $field . substr( $html, $pos );
            }
            $pos = strripos( $html, '</form>' );
            if ( false === $pos ) { return $html; }
            return substr( $html, 0, $pos ) . $field . substr( $html, $pos );
        }

        /** Runs before insert. Refuses the booking when the password is wrong or missing. */
        public function check_submission( $tzsem_local_params )
        {
            if ( defined( 'TZSEM_HOUR_BLOCK_TIMES_PROCESS' ) ) { return; }
            if ( is_admin() && current_user_can( 'tz_sem_access' ) ) { return; }
            if ( ! is_array( $tzsem_local_params ) || ! isset( $tzsem_local_params['formid'] ) ) { return; }

            $settings = TZSEM_Addon_Support::form_settings( self::KEY, (int) $tzsem_local_params['formid'], self::defaults() );
            if ( '' === $settings['password'] ) { return; }

            // The nonce is checked before the password is read. A stale or missing nonce refuses the booking.
            if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! is_string( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( tzsem_request_text( 'post', self::NONCE_FIELD ), self::NONCE_ACTION ) ) {
                echo esc_html__( 'Your booking form has expired or is out of date. Please reload the page and try again.', 'titan-zero-scheduling-enquiries-manager' );
                exit;
            }
            $given = ( isset( $_POST[ self::FIELD_NAME ] ) && is_string( $_POST[ self::FIELD_NAME ] ) )
                   ? tzsem_request_text( 'post', self::FIELD_NAME )
                   : '';
            if ( ! TZSEM_Addon_Support::password_matches( $given, $settings['password'] ) ) {
                echo esc_html__( 'The booking password is not correct. Please check it and try again.', 'titan-zero-scheduling-enquiries-manager' );
                exit;
            }
            if ( ! TZSEM_Addon_Support::is_password_hash( $settings['password'] ) ) {
                TZSEM_Addon_Support::upgrade_plain_password( self::KEY, (int) $tzsem_local_params['formid'], $settings['password'] );
            }
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $TZSEM_Passwordaddon_obj = new TZSEM_Passwordaddon();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $TZSEM_Passwordaddon_obj->get_addon_id() ] = $TZSEM_Passwordaddon_obj;
}
