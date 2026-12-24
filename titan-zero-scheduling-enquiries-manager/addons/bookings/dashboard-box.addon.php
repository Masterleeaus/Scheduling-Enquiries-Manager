<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, addons/dashboard-box.addon.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
/*
*/

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/../../includes/class-tzsem-request-scalar.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-request-value.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-stored-data.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-scoped-store.php';

require_once dirname( __DIR__ ) . '/core/base.addon.php';

if( !class_exists( 'TZSEM_DashboardWidget' ) )
{
    class TZSEM_DashboardWidget extends TZSEM_BaseAddon
    {

        /************* ADDON SYSTEM - ATTRIBUTES AND METHODS *************/
		protected $addonID = "tzsem-DashboardWidget";
		protected $name = 'Dashboard Widget: Upcoming appointments';
		protected $description;
        protected $max_image_width = 250;
        public $category = ' Add-ons included in this plugin version';
        public $help = '';

        /** Keeps the posted value only when it is one of the allowed values; otherwise the fallback. */
        private static function allowed_value( $value, array $allowed, $fallback = '' )
        {
            return in_array( $value, $allowed, true ) ? $value : $fallback;
        }

        /** Dashboard settings belong to the selected Workspace company. */
        private static function setting( $key, $default = '' ) {
            if ( ! TZSEM_Scoped_Store::company_id() ) { return $default; }
            $company = TZSEM_Scoped_Store::company_id();
            $option = TZSEM_Scoped_Store::option_name( $key, $company );
            if ( $company === TZSEM_Scoped_Store::legacy_owner() && null === get_option( $option, null ) ) {
                $old_value = get_option( $key, null );
                if ( null !== $old_value ) { add_option( $option, $old_value, '', false ); }
            }
            return TZSEM_Scoped_Store::get( $key, $default );
        }

        private static function save_setting( $key, $value ) {
            if ( ! TZSEM_Scoped_Store::company_id() ) { return false; }
            return TZSEM_Scoped_Store::update( $key, $value );
        }

		public function get_addon_settings()
		{
			if( isset( $_POST[ 'tz_sem_dashboard' ] ) && current_user_can( TZSEM_Access::CAP ) && TZSEM_Scoped_Store::company_id() > 0 )
			{
				check_admin_referer( 'tz_sem_dashboard_settings', '_tz_sem_nonce_dashboard' );
                if (isset($_POST[ 'tz_sem_dashboard_maxitems' ])) self::save_setting( 'tz_sem_dashboard_maxitems', trim( absint( tzsem_request_text( 'post', 'tz_sem_dashboard_maxitems' ) ) ) );
                if (isset($_POST[ 'tz_sem_dashboard_columns' ])) self::save_setting( 'tz_sem_dashboard_columns', trim( tzsem_request_text( 'post', 'tz_sem_dashboard_columns' ) ) );
                if (isset($_POST[ 'tz_sem_dashboard_columnlabels' ])) self::save_setting( 'tz_sem_dashboard_columnlabels', trim( tzsem_request_text( 'post', 'tz_sem_dashboard_columnlabels' ) ) );
                if (isset($_POST[ 'tz_sem_dashboard_capability' ])) self::save_setting( 'tz_sem_dashboard_capability', self::allowed_value( tzsem_request_text( 'post', 'tz_sem_dashboard_capability' ), array( 'manage_options', 'edit_pages', 'publish_posts', 'edit_posts', 'read' ), 'manage_options' ) );
                if (isset($_POST[ 'tz_sem_dashboard_compactview' ]))
                    self::save_setting( 'tz_sem_dashboard_compactview', self::allowed_value( tzsem_request_text( 'post', 'tz_sem_dashboard_compactview' ), array( 'checked' ) ) );
                else
                    self::save_setting( 'tz_sem_dashboard_compactview', '' );
			}
			?>
			<form method="post">
				<div id="metabox_basic_settings" class="postbox" >
					<h3 class='hndle' style="padding:5px;"><span><?php print esc_html(__('Dashboard Widget: Upcoming appointments', 'titan-zero-scheduling-enquiries-manager')); ?></span></h3>
					<div class="inside">
						<table cellspacing="0" style="width:100%;">
							<tr>
								<td style="white-space:nowrap;width:200px;" valign="top"><?php esc_html_e('Maximum items listed', 'titan-zero-scheduling-enquiries-manager');?>:</td>
								<td>
									<input type="text" name="tz_sem_dashboard_maxitems" value="<?php echo esc_attr(( ( $tzsem_key = self::setting( 'tz_sem_dashboard_maxitems', '10' ) ) !== false ) ? $tzsem_key : '10'); ?>"   size="10" />
								</td>
							</tr>
							<tr>
								<td style="white-space:nowrap;width:200px;" valign="top"><?php esc_html_e('Columns', 'titan-zero-scheduling-enquiries-manager');?>:</td>
								<td>
									<input type="text" name="tz_sem_dashboard_columns" value="<?php echo esc_attr(( ( $tzsem_key = self::setting( 'tz_sem_dashboard_columns', 'TIME,SERVICE,data' ) ) !== false ) ? $tzsem_key : 'TIME,SERVICE,data'); ?>"  style="width:80%;" /><br />
                                    <em><?php print esc_html(__('Sample column names', 'titan-zero-scheduling-enquiries-manager')); ?>: final_price,formname,...<?php print esc_html(__('Click for more info about supported column names', 'titan-zero-scheduling-enquiries-manager')); ?>.</em>
								</td>
							</tr>
                            <tr>
								<td style="white-space:nowrap;width:200px;" valign="top"><?php esc_html_e('Column labels', 'titan-zero-scheduling-enquiries-manager');?>:</td>
								<td>
									<input type="text" name="tz_sem_dashboard_columnlabels" value="<?php echo esc_attr(( ( $tzsem_key = self::setting( 'tz_sem_dashboard_columnlabels', 'Time,Service,Data' ) ) !== false ) ? $tzsem_key : 'Time,Service,Data'); ?>"  style="width:80%;" /><br />
                                    <em><?php print esc_html(__('Visual column names at the top of the table', 'titan-zero-scheduling-enquiries-manager')); ?>.</em>
								</td>
							</tr>
                            
                            <tr>
								<td style="white-space:nowrap;width:200px;" valign="top"><?php esc_html_e('Compact view?', 'titan-zero-scheduling-enquiries-manager');?>:</td>
								<td>
									<input type="checkbox" name="tz_sem_dashboard_compactview" value="checked" <?php echo esc_attr( ( self::setting( 'tz_sem_dashboard_compactview' )  != '' ) ? " checked " : '' ); ?> />
                                    <em><?php print esc_html(__('Joins consecutive time-slots of the same booking', 'titan-zero-scheduling-enquiries-manager')); ?>.</em>
								</td>
							</tr>
						</table>
						<input type="submit" name="subbtnds" value="<?php esc_attr_e('Save settings', 'titan-zero-scheduling-enquiries-manager');?>" />
					</div>
					<input type="hidden" name="tz_sem_dashboard" value="1" />
					<input type="hidden" name="_tz_sem_nonce_dashboard" value="<?php echo esc_attr(wp_create_nonce( 'tz_sem_dashboard_settings' )); ?>" />
				</div>
			</form>
			<?php
		}



		/************************ ADDON CODE *****************************/

        /** Table styles for the widget, added to the dashboard through the style API. */
        const TABLE_CSS = '.tzsembtable {  border-collapse: collapse;border-spacing: 0;width: 100%;} .tzsembtable .tzsembth { text-align: left; border: 1px solid #333a48; background-color:#2b3140; color:#f2f4f8; } .tzsembtable .tzsembth th, .tzsembtable td {border: 1px solid #333a48;color:#f2f4f8;text-align: left;padding: 8px;word-break: normal; }.tzsembheadermth,.tzsembheadermtd{ text-align: left; border: 1px solid #333a48 !important; background-color:#3a2a2e ;color:#f2f4f8;}';

        /************************ ATTRIBUTES *****************************/


        /************************ CONSTRUCT *****************************/

        function __construct()
        {
			$this->description = $this->tr_apply("The add-on adds a widget to display a list of upcoming appointments in the dashboard welcome page.", 'titan-zero-scheduling-enquiries-manager' );
            // Check if the plugin is active
			if( !$this->addon_is_active() ) return;

            add_action('wp_dashboard_setup', array(&$this, 'add_dashboard_widgets') );
            add_action('admin_enqueue_scripts', array(&$this, 'enqueue_dashboard_assets') );
        } // End __construct

        /**
         * Adds the table styles to the Dashboard screen.
         */
        public function enqueue_dashboard_assets( $hook_suffix )
        {
            if ( 'index.php' !== $hook_suffix ) { return; }
            wp_register_style( 'tzsem-book-dashboard', false, array(), '2.0.1' );
            wp_add_inline_style( 'tzsem-book-dashboard', self::TABLE_CSS );
            wp_enqueue_style( 'tzsem-book-dashboard' );
        }


        public function add_dashboard_widgets() {
            // Apply capability restriction
            $required_cap = TZSEM_Access::CAP; // Scheduling & Enquiries Manager access only: Administrators and Titan Zero Worker/Manager. Editors are excluded.
            if ( current_user_can( $required_cap ) && TZSEM_Scoped_Store::company_id() > 0 ) {
        	    wp_add_dashboard_widget('dashboard_widget', __('Scheduling & Enquiries Manager', 'titan-zero-scheduling-enquiries-manager'), array(&$this, 'pp_DashboardWidget'));
            }
        }

        /************************ PRIVATE METHODS *****************************/



        /**
         * At-a-glance counts and quick links, shown above the appointment list.
         * Counts come from the bookings already loaded by the widget, so no extra
         * booking query is run. Quote counts moved to Titan Zero Quotes (19 Oct split) and are not shown here.
         */
        private function render_glance( $tzsem_events )
        {
            global $wpdb;
            $tzsem_today = current_time( 'Y-m-d' );
            $tzsem_week  = gmdate( 'Y-m-d', strtotime( $tzsem_today . ' +6 days' ) );
            $n_today = 0; $n_week = 0; $n_pending = 0;

            foreach ( (array) $tzsem_events as $tzsem_item )
            {
                if ( ! is_object( $tzsem_item ) || ! isset( $tzsem_item->posted_data ) ) { continue; }
                $tzsem_data = TZSEM_Stored_Data::decode_booking( $tzsem_item->posted_data );
                if ( ! is_array( $tzsem_data ) || empty( $tzsem_data['apps'] ) || ! is_array( $tzsem_data['apps'] ) ) continue;
                foreach ( $tzsem_data['apps'] as $tzsem_app )
                {
                    if ( ! is_array( $tzsem_app ) ) { continue; }
                    $date  = isset( $tzsem_app['date'] ) && is_string( $tzsem_app['date'] ) ? $tzsem_app['date'] : '';
                    $state = isset( $tzsem_app['cancelled'] ) && is_string( $tzsem_app['cancelled'] ) ? $tzsem_app['cancelled'] : '';
                    if ( $date === '' || strpos( $state, 'Cancelled' ) === 0 ) continue;
                    if ( $date === $tzsem_today ) $n_today++;
                    if ( $date >= $tzsem_today && $date <= $tzsem_week ) $n_week++;
                    if ( $date >= $tzsem_today && $state === 'Pending' ) $n_pending++;
                }
            }

            $cells = array(
                array( __( 'Today', 'titan-zero-scheduling-enquiries-manager' ),                    $n_today ),
                array( __( 'Next 7 days', 'titan-zero-scheduling-enquiries-manager' ),              $n_week ),
                array( __( 'Awaiting approval', 'titan-zero-scheduling-enquiries-manager' ),        $n_pending ),
            );

            // The Dashboard's top cards already show these counts, so the cells are printed only without them.
            if ( ! ( class_exists( 'TZSEM_Dashboard_Figures' ) && TZSEM_Dashboard_Figures::shown() ) )
            {
                echo '<div class="tzsem-stats">';
                foreach ( $cells as $cell )
                {
                    echo '<div class="tzsem-stat"><div class="tzsem-stat-n">'.intval( $cell[1] ).'</div>'
                        .'<div class="tzsem-stat-l">'.esc_html( $cell[0] ).'</div></div>';
                }
                echo '</div>';
            }

            // Quick links
            $links = array( array( __( 'Calendars', 'titan-zero-scheduling-enquiries-manager' ), admin_url( 'admin.php?page=tz_sem_calendar&manage=1' ) ) );
            $company_id = (int) TZSEM_Scoped_Store::company_id();
            $first_calendar = $company_id > 0 ? (int) $wpdb->get_var( $wpdb->prepare(
                'SELECT MIN(id) FROM %i WHERE company_id = %d',
                $wpdb->prefix . TZSEM_Tables::FORMS, $company_id
            ) ) : 0;
            if ( $first_calendar )
            {
                $links[] = array( __( 'Add booking', 'titan-zero-scheduling-enquiries-manager' ),  admin_url( 'admin.php?page=tzsem&cal=' . $first_calendar . '&addbk=1' ) );
                $links[] = array( __( 'Block times', 'titan-zero-scheduling-enquiries-manager' ),  admin_url( 'admin.php?page=tzsem&cal=' . $first_calendar . '&blocktimes=1' ) );
            }
            echo '<div class="tzsem-actions">';
            foreach ( $links as $link )
            {
                echo '<a class="tzsem-btn tzsem-btn-secondary" href="'.esc_url( $link[1] ).'">'.esc_html( $link[0] ).'</a>';
            }
            echo '</div>';
        }

		/************************ PUBLIC METHODS  *****************************/


		/**
         * print list
         */
		public function pp_DashboardWidget($atts = array())
		{
            global $wpdb, $tzsem_plugin;
            extract( shortcode_atts( array(
	        	'calendar' => '',
	        	'showdelete' => '0', // Still accepted so existing shortcodes keep working; renders nothing.
                'columnlabels' =>  __('Time', 'titan-zero-scheduling-enquiries-manager').",". __('Service', 'titan-zero-scheduling-enquiries-manager').",". __('Data', 'titan-zero-scheduling-enquiries-manager'),
	        	'columns' => 'TIME,SERVICE,data',
                'datefrom' => 'today',
                'dateto' => 'today +1 month',
                'paidonly' => "",
                'maxitems' => "10",
                'datelabel' => __('Date', 'titan-zero-scheduling-enquiries-manager'),
                'status' => "-1"
	        ), $atts ) );

            // Shortcodes are public input: reject nested values before string operations.
            // Variable variables are limited to the fixed allow-list above, so no other variable can be overwritten.
            foreach ( array( 'columns', 'columnlabels', 'datefrom', 'dateto', 'paidonly', 'maxitems', 'datelabel', 'status' ) as $parameter ) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- fixed allow-list above; no other variable can be overwritten.
                if ( ! is_string( $$parameter ) && ! is_int( $$parameter ) ) { return; }
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- fixed allow-list above; no other variable can be overwritten.
                $$parameter = (string) $$parameter;
            }
            if ( strlen( $columns ) > 500 || strlen( $columnlabels ) > 1000 || strlen( $status ) > 60 ) { return; }
            $configured_columns = self::setting( 'tz_sem_dashboard_columns', $columns );
            $configured_labels = self::setting( 'tz_sem_dashboard_columnlabels', $columnlabels );
            if ( ! is_string( $configured_columns ) || ! is_string( $configured_labels ) ) { return; }
            $columns = str_replace('>','',str_replace('<','',str_replace('%','', $configured_columns)));
            $columnlabels = wp_strip_all_tags( $configured_labels );

            if (self::setting( 'tz_sem_dashboard_compactview' ) != '') $compact = true; else $compact = false; 
            $maxitems = self::setting( 'tz_sem_dashboard_maxitems' );
            if ($maxitems == '')
                $maxitems = 10;
            else
                $maxitems = intval($maxitems);
            $maxitems = max( 1, min( 100, $maxitems ) );
            wp_enqueue_script( "jquery" );

            $company_id = (int) TZSEM_Scoped_Store::company_id();
            if ( $company_id <= 0 ) {
                return; // No active company: never show site-wide booking history.
            }
            $calendar = TZSEM_Request_Value::id( $calendar );
            // A supplied calendar must be company-owned; malformed values must not become an all-calendar request.
            if ( isset( $atts['calendar'] ) && ( ! is_scalar( $atts['calendar'] ) || ( '' !== (string) $atts['calendar'] && $calendar <= 0 ) ) ) {
                return;
            }
            $from_timestamp = is_string( $datefrom ) && strlen( $datefrom ) <= 64 ? strtotime( $datefrom ) : false;
            $to_timestamp = is_string( $dateto ) && strlen( $dateto ) <= 64 ? strtotime( $dateto ) : false;
            if ( false === $from_timestamp || false === $to_timestamp || $from_timestamp > $to_timestamp ) {
                return;
            }
            $from = gmdate( 'Y-m-d', $from_timestamp );
            $to = gmdate( 'Y-m-d', $to_timestamp );

            $table_messages = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
            $table_items    = $wpdb->prefix . TZSEM_Tables::FORMS;

            // Table names are bound as %i identifiers and the calendar id as %d. The former raw-SQL filter on this query was removed because raw SQL cannot be prepared.
            if ( $calendar ) {
                $tzsem_events = $wpdb->get_results( $wpdb->prepare(
                    "SELECT %i.* FROM %i INNER JOIN %i ON %i.formid = %i.id WHERE %i.company_id = %d AND %i.company_id = %d AND %i.formid = %d ORDER BY %i.time DESC",
                    $table_messages, $table_messages, $table_items, $table_messages, $table_items,
                    $table_messages, $company_id, $table_items, $company_id, $table_messages, $calendar, $table_messages
                ) );
            } else {
                $tzsem_events = $wpdb->get_results( $wpdb->prepare(
                    "SELECT %i.* FROM %i INNER JOIN %i ON %i.formid = %i.id WHERE %i.company_id = %d AND %i.company_id = %d ORDER BY %i.time DESC",
                    $table_messages, $table_messages, $table_items, $table_messages, $table_items,
                    $table_messages, $company_id, $table_items, $company_id, $table_messages
                ) );
            }

            $this->render_glance( $tzsem_events );
            echo '<h2 class="tzsem-section-title">'.esc_html(__('Next','titan-zero-scheduling-enquiries-manager'))." ".intval($maxitems)." ".esc_html(__('upcoming appointments','titan-zero-scheduling-enquiries-manager')).'</h2>';

            // pre-select time-slots
            $tzsem_selection = array();
            foreach((array)$tzsem_events as $tzsem_item)
            {
                if (!is_object($tzsem_item) || !isset($tzsem_item->posted_data, $tzsem_item->notifyto, $tzsem_item->data, $tzsem_item->id)) { continue; }
                $tzsem_data = TZSEM_Stored_Data::decode_booking($tzsem_item->posted_data);
                if (is_array($tzsem_data) && isset($tzsem_data["apps"]) && is_array($tzsem_data["apps"]) && (!$paidonly || !empty($tzsem_data['paid'])))
                {
                    foreach($tzsem_data["apps"] as $tzsem_app)
                        if (is_array($tzsem_app) && isset($tzsem_app['date'], $tzsem_app['slot'], $tzsem_app['cancelled'], $tzsem_app['service']) && is_string($tzsem_app['date']) && is_string($tzsem_app['slot']) && is_string($tzsem_app['cancelled']) && is_string($tzsem_app['service'])
                            && $tzsem_app["date"] >= $from && $tzsem_app["date"] <= $to && ($status == '-1' || $status == $tzsem_app["cancelled"]) 
						   && $tzsem_app["cancelled"] != 'Cancelled' && $tzsem_app["cancelled"] != 'Cancelled by customer')
                        {
                            $tzsem_selection[] = array( $tzsem_app["date"]." ".$tzsem_app["slot"], // 0
                                                  $tzsem_app["date"], // 1
                                                  $tzsem_app["slot"], // 2
                                                  $tzsem_data, // 3
                                                  sanitize_email($tzsem_item->notifyto), // 4
                                                  $tzsem_item->data, // 5
                                                  $tzsem_app["cancelled"], // 6
                                                  $tzsem_app["service"], // 7
                                                 '', // 8
                                                 '', // 9
                                                 $tzsem_item->id                      // 10
                                                 );
                        }
                }
            }

            // order time-slots
            usort($tzsem_selection, function ($a, $b) { return ($a[0] > $b[0]?1:-1); } );

            $count_selection = count($tzsem_selection);
            // Join consecutive items of the same booking
            if ( $compact )
            {
                for ($tzsem_i = 0; $tzsem_i < count($tzsem_selection)-1; $tzsem_i++)
                {
                    if (isset($tzsem_selection[$tzsem_i]) && isset($tzsem_selection[$tzsem_i+1]) && $tzsem_selection[$tzsem_i][10] == $tzsem_selection[$tzsem_i+1][10])
                    {
                        $time1 = explode("-",str_replace("/","-",$tzsem_selection[$tzsem_i][2]));
                        $time2 = explode("-",str_replace("/","-",$tzsem_selection[$tzsem_i+1][2]));
                        if (count($time1) >= 2 && count($time2) >= 2 && $time1[1] == $time2[0])
                        {
                            $tzsem_selection[$tzsem_i][2] = $time1[0] ."-".$time2[1];
                            $tzsem_selection[$tzsem_i][0] = $tzsem_selection[$tzsem_i][1]." ".$tzsem_selection[$tzsem_i][2];
                            //unset($tzsem_selection[$tzsem_i+1]);
                            for ($tzsem_j = $tzsem_i+1; $tzsem_j < count($tzsem_selection)-1; $tzsem_j++)
                                $tzsem_selection[$tzsem_j] = $tzsem_selection[$tzsem_j+1];
                            $tzsem_i--;
                            unset($tzsem_selection[count($tzsem_selection)-1]);
                        }
                    }
                }
            }

            // clean fields IDs
            $fields = explode(",",trim($columns));
            for($tzsem_j=0; $tzsem_j<count($fields); $tzsem_j++)
                $fields[$tzsem_j] = strtolower(trim($fields[$tzsem_j]));

            $columnlabels = explode(",", $columnlabels);
            $columns = explode(",", $columns);

            if (!count($tzsem_selection))
            {
                if (class_exists('TZSEM_Local_Brand')) { TZSEM_Local_Brand::empty_state('calendar', __('No upcoming appointments found','titan-zero-scheduling-enquiries-manager')); } else { echo esc_html(__('No upcoming appointments found','titan-zero-scheduling-enquiries-manager')); }
                return;
            }



            // list data rows
            $colnum = 0;
            $lastdate = '';
            for($tzsem_i=0; $tzsem_i<count($tzsem_selection) && $tzsem_i<$maxitems; $tzsem_i++)
            {
                $colnum++;
                if ($lastdate != $tzsem_selection[$tzsem_i][1])
                {
                    if ($lastdate != '') echo '</table></div>';
                    $lastdate = $tzsem_selection[$tzsem_i][1];
                    echo '<div style="overflow-x:auto;"><table class="tzsembtable"><tr>';
                    // list header rows
                    echo '<th class="tzsembheadermth">'.esc_html($datelabel).'</th>';
                    echo '<td class="tzsembheadermtd" nowrap>'.esc_html($lastdate).'</td>';
                    echo '<tr>';
                    $colnum = 0;
                    foreach ($columnlabels as $tzsem_item)
                    {
                        $colnum++;
                        echo '<th class="tzsembheader'.intval($colnum).' tzsembth">'.esc_html(trim($tzsem_item)).'</th>';
                    }
                    echo '</tr>';
                }
                echo '<tr class="'.($tzsem_selection[$tzsem_i][6]!=''?' tz_sem_cancelled':'').'">';
                for($tzsem_j=0; $tzsem_j<count($fields); $tzsem_j++)
                {
                   $nbsp = "\u{00A0}";
                   switch ($fields[$tzsem_j]) {
                        case 'date':
                            $tzsem_value = $tzsem_selection[$tzsem_i][1];
                            break;
                        case 'time':
                            $tzsem_value = $tzsem_selection[$tzsem_i][2];
                            break;
                        case 'email':
                            $tzsem_value = sanitize_email($tzsem_selection[$tzsem_i][4]).$nbsp;
                            break;
                        case 'service':
                            $tzsem_value = $tzsem_selection[$tzsem_i][7].$nbsp;
                            break;
                        case 'cancelled':
                            $tzsem_value = $nbsp;
                            break;
                        case 'data':
                            $message = is_string($tzsem_selection[$tzsem_i][5]) ? $tzsem_selection[$tzsem_i][5] : '';
                            $separator = strpos($message, "\n\n");
                            $tzsem_value = false !== $separator ? substr($message, $separator + 2) : $message;
                            break;
                        case 'paid':
                            $tzsem_value = (!empty($tzsem_selection[$tzsem_i][3]['paid'])?__('Yes','titan-zero-scheduling-enquiries-manager'):$nbsp);
                            break;
                        default:
                            $field_value = $tzsem_selection[$tzsem_i][3][$fields[$tzsem_j]] ?? '';
                            $tzsem_value = is_scalar($field_value) && '' !== (string)$field_value ? (string)$field_value . $nbsp : $nbsp;
                   }
                    echo '<td class="tzsembcol'.esc_html($colnum).'">'.esc_html(trim($tzsem_value)).'</td>';
                }
                echo '</tr>';
            }

            if ($lastdate != '') echo '</table></div>';

		} // end pp_DashboardWidget


    } // End Class

    // Main add-on code
    $TZSEM_DashboardWidget_obj = new TZSEM_DashboardWidget();

	// Add addon object to the objects list
	global $tzsem_addons_objs_list;
	$tzsem_addons_objs_list[ $TZSEM_DashboardWidget_obj->get_addon_id() ] = $TZSEM_DashboardWidget_obj;
}