<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/auto-cancel-pending-status.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once dirname( __DIR__ ) . '/core/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-stored-data.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-local-automation-settings.php';

if( !class_exists( 'TZSEM_AutoCancelStatusManagement' ) )
{
    /**
     * Cancels pending bookings that have not been approved within a set number
     * of hours. Runs hourly through WP-Cron, per calendar.
     */
    class TZSEM_AutoCancelStatusManagement extends TZSEM_BaseAddon
    {
        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-AutoCancelStatus";
		protected $name = "Automatically cancel pending bookings";
		protected $description;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        const KEY  = 'autocancel';
        const HOOK = 'tzsem_addon_autocancel_run';
        const BATCH = 200;

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
			$this->description = $this->tr_apply("The add-on cancels pending bookings that are not approved within a set number of hours.", 'titan-zero-scheduling-enquiries-manager' );
            // Worker registration is independent of the request company's setting; each job checks its own company.
            add_action( self::HOOK, array( $this, 'run_auto_cancel' ) );
            if ( $this->addon_is_active() && ! wp_next_scheduled( self::HOOK ) ) {
                wp_schedule_event( time() + 300, 'hourly', self::HOOK );
            }
        } // End __construct

        /************************ SETTINGS *****************************/

        public function get_addon_settings()
        {
            return TZSEM_Addon_Support::global_settings_block( self::KEY, self::defaults(), array(
                'hours' => array( 'label' => __( 'Cancel pending bookings after (hours)', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'int', 'help' => __( '0 turns this off.', 'titan-zero-scheduling-enquiries-manager' ) ),
            ), __( 'Default for new calendars. Each calendar can change these in its own settings.', 'titan-zero-scheduling-enquiries-manager' ) );
        }

        public static function defaults()
        {
            return array( 'hours' => 0 );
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
                'hours' => array( 'label' => __( 'Cancel pending bookings after (hours)', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'int',
                                  'help'  => '0 turns this off. Only bookings where every appointment is still Pending are cancelled.' ),
            ), $values );
            return '';
        } // end get_addon_form_settings

        /************************ CRON *****************************/

        /**
         * Cancel stale pending bookings for every calendar with a positive limit.
         * Uses the core status update, so status hooks and emails still run.
         *
         * @return int Number of bookings cancelled in this run.
         */
        public function run_auto_cancel()
        {
            global $wpdb, $tzsem_plugin;
            if ( ! is_object( $wpdb ) || ! is_object( $tzsem_plugin ) || ! method_exists( $tzsem_plugin, 'cancel_pending_revision' ) ) {
                return 0;
            }

            $tz        = wp_timezone();
            $now       = time();
            $tzsem_cancelled = 0;
            $forms     = $wpdb->get_results( $wpdb->prepare( 'SELECT id, company_id FROM %i WHERE company_id > 0', $wpdb->prefix . TZSEM_Tables::FORMS ) );
            foreach ( (array) $forms as $tzsem_local_form ) {
                $formid   = (int) $tzsem_local_form->id;
                $company_id = absint( $tzsem_local_form->company_id );
                if ( $formid < 1 || $company_id < 1 || ! TZSEM_Local_Automation_Settings::enabled( self::KEY, $company_id ) ) { continue; }
                $settings = TZSEM_Addon_Support::form_settings_for_job( self::KEY, $formid, $company_id, self::defaults() );
                $hours    = (int) $settings['hours'];
                if ( $hours <= 0 ) { continue; }

                $tzsem_local_rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT id, time, posted_data FROM %i WHERE formid=%d AND company_id=%d AND posted_data LIKE %s ORDER BY id ASC LIMIT %d",
                    $wpdb->prefix . TZSEM_Tables::BOOKINGS,
                    $formid,
                    $company_id,
                    '%Pending%',
                    self::BATCH
                ) );
                foreach ( (array) $tzsem_local_rows as $row ) {
                    if ( ! TZSEM_Addon_Support::is_older_than( $row->time, $hours, $tz, $now ) ) { continue; }
                    $tzsem_data = TZSEM_Stored_Data::decode_booking( $row->posted_data );
                    if ( ! is_array( $tzsem_data ) || empty( $tzsem_data['apps'] ) || ! is_array( $tzsem_data['apps'] ) ) { continue; }
                    if ( ! TZSEM_Addon_Support::all_have_status( $tzsem_data['apps'], 'Pending' ) ) { continue; }
                    if ( ! TZSEM_Local_Automation_Settings::enabled( self::KEY, $company_id ) ) { continue; }
                    // Never use the ordinary admin status transition on a stale cron snapshot.
                    if ( false !== $tzsem_plugin->cancel_pending_revision( (int) $row->id, $company_id, hash( 'sha256', (string) $row->posted_data ) ) ) {
                        $tzsem_cancelled++;
                    }
                }
            }
            return $tzsem_cancelled;
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $TZSEM_AutoCancelStatusManagement_obj = new TZSEM_AutoCancelStatusManagement();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $TZSEM_AutoCancelStatusManagement_obj->get_addon_id() ] = $TZSEM_AutoCancelStatusManagement_obj;
}
