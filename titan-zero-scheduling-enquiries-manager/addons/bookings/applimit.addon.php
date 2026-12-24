<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/applimit.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once dirname( __DIR__ ) . '/core/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';

if( !class_exists( 'TZSEM_appLimit' ) )
{
    /**
     * Limits how many appointments a customer can select in one booking submission.
     * Configured per calendar. 0 means unlimited.
     */
    class TZSEM_appLimit extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-appLimit";
		protected $name = "Limit the number of appointments per user";
		protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const KEY = 'applimit';

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
			$this->description = $this->tr_apply("The add-on limits how many appointments a customer can select in a single booking.", 'titan-zero-scheduling-enquiries-manager' );
            if ( ! $this->addon_is_active() ) return;

            add_action( 'tzsem_process_data_before_insert', array( $this, 'check_submission' ), 6, 1 );
        } // End __construct

        /************************ SETTINGS *****************************/

        public function get_addon_settings()
        {
            return TZSEM_Addon_Support::global_settings_block( self::KEY, self::defaults(), array(
                'max' => array( 'label' => __( 'Maximum appointments per customer', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'int', 'help' => __( '0 means no limit.', 'titan-zero-scheduling-enquiries-manager' ) ),
            ), __( 'Default for new calendars. Each calendar can change these in its own settings.', 'titan-zero-scheduling-enquiries-manager' ) );
        }

        public static function defaults()
        {
            return array( 'max' => 0 );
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
                'max' => array( 'label' => __( 'Maximum appointments per booking', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'int',
                                'help'  => __( 'The most appointments one customer can select in a single submission. 0 means no limit.', 'titan-zero-scheduling-enquiries-manager' ) ),
            ), $values );
            return '';
        } // end get_addon_form_settings

        /************************ HOOKS *****************************/

        /** Runs before insert. Refuses a submission that selects too many appointments. */
        public function check_submission( $tzsem_local_params )
        {
            if ( defined( 'TZSEM_HOUR_BLOCK_TIMES_PROCESS' ) ) { return; }
            if ( is_admin() && current_user_can( 'tz_sem_access' ) ) { return; }
            if ( ! is_array( $tzsem_local_params ) || ! isset( $tzsem_local_params['formid'] ) || ! isset( $tzsem_local_params['apps'] ) || ! is_array( $tzsem_local_params['apps'] ) ) { return; }

            $settings = TZSEM_Addon_Support::form_settings( self::KEY, (int) $tzsem_local_params['formid'], self::defaults() );
            $max      = (int) $settings['max'];
            if ( TZSEM_Addon_Support::exceeds_limit( count( $tzsem_local_params['apps'] ), $max ) ) {
                echo esc_html( sprintf( /* translators: %d: maximum number of appointments per customer. */ __( 'Please select a max of %d appointments per customer.', 'titan-zero-scheduling-enquiries-manager' ), $max ) );
                exit;
            }
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $TZSEM_appLimit_obj = new TZSEM_appLimit();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $TZSEM_appLimit_obj->get_addon_id() ] = $TZSEM_appLimit_obj;
}
