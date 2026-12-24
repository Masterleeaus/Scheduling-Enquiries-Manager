<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-admin-int-schedule.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.Security.NonceVerification.Recommended -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked. Read-only schedule parameters on a capability-gated admin screen; this screen changes no state.

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/includes/class-tzsem-request-scalar.php';
require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';
require_once __DIR__ . '/includes/class-tzsem-admin-filter-input.php';

require_once dirname( __FILE__ ) . '/includes/class-tzsem-access-list.php';

$this->item = TZSEM_Admin_Request_Ids::calendar( $_GET );
if ( null === $this->item ) {
    wp_die( esc_html__( 'Invalid calendar identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
}

require_once __DIR__ . '/includes/class-tzsem-admin-report-scope.php';
$tzsem_report_company = TZSEM_Admin_Report_Scope::enforce( $this->item );

$current_user = wp_get_current_user();
$tzsem_current_user_access = current_user_can('tz_sem_access');
$tzsem_calendar_access_ids = TZSEM_Access_List::decode( $this->get_option( 'tz_sem_user_access', '' ) );

if ( !is_admin() || (!$tzsem_current_user_access && !in_array($current_user->ID, $tzsem_calendar_access_ids, true)))
{
    echo esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' );
    exit;
}

$tzsem_firstday = 0;
if ($this->item != 0)
{
    $tzsem_myform = $wpdb->get_results( $wpdb->prepare('SELECT * FROM %i WHERE id=%d AND company_id=%d', $wpdb->prefix.TZSEM_Tables::FORMS, $this->item, $tzsem_report_company) ); 
    if ( ! is_array( $tzsem_myform ) || ! isset( $tzsem_myform[0]->form_structure ) ) {
        wp_die( esc_html__( 'Calendar not found.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 404 ) );
    }
    $tzsem_raw_form_str = $this->cleanJSON( $tzsem_myform[0]->form_structure );
    $tzsem_form_data = json_decode( $tzsem_raw_form_str );
    if ( ! is_array( $tzsem_form_data ) || ! isset( $tzsem_form_data[0] ) || ! is_array( $tzsem_form_data[0] ) ) {
        wp_die( esc_html__( 'Invalid calendar configuration.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
    }
    foreach ( $tzsem_form_data[0] as $tzsem_item ) {
        if ( is_object( $tzsem_item ) && isset( $tzsem_item->ftype ) && 'fapp' === $tzsem_item->ftype ) {
            $tzsem_firstday = isset( $tzsem_item->firstDay ) ? absint( $tzsem_item->firstDay ) % 7 : 0;
            break;
        }
    }
}

$tzsem_default_from = gmdate("Y-m-d",strtotime("today -10 days"));
$tzsem_default_to = gmdate("Y-m-d",strtotime("today +30 days"));

// Use the same strict filter validation as booking lists and analytics reports.
// Invalid dates must not silently turn into a 1970 range.
list( $tzsem_selected_from, $tzsem_selected_to ) = TZSEM_Admin_Filter_Input::enforce( $_GET, $this->get_option( 'date_format', 'mm/dd/yy' ) );
$tzsem_dfrom = null === $tzsem_selected_from ? $tzsem_default_from : $tzsem_selected_from;
$tzsem_dto   = null === $tzsem_selected_to ? $tzsem_default_to : $tzsem_selected_to;

if ($this->get_option('date_format', 'mm/dd/yy') == 'd M, y')
{
	$tzsem_dfrom_formatted = gmdate("d/m/Y", strtotime($tzsem_dfrom));
    $tzsem_dto_formatted = gmdate("d/m/Y", strtotime($tzsem_dto));
}
else
{
    $tzsem_dfrom_formatted = $this->format_date($tzsem_dfrom);
    $tzsem_dto_formatted = $this->format_date($tzsem_dto);
}

// Page assets (review R2). Enqueued here because this template renders after admin_enqueue_scripts.
$tzsem_schedule_calendar_view = isset( $_GET["calendarview"] );
$tzsem_schedule_deps = array( 'jquery', 'jquery-ui-core', 'jquery-ui-datepicker' );
if ( $tzsem_schedule_calendar_view && wp_script_is( 'tzsemtslots-schedcal-tzsemcalendar', 'registered' ) ) {
    $tzsem_schedule_deps[] = 'tzsemtslots-schedcal-tzsemcalendar';
}
$tzsem_dformatc = $this->get_option( 'date_format', 'mm/dd/yy' );
if ( $tzsem_dformatc == 'd M, y' ) $tzsem_dformatc = 'dd/mm/yy';

wp_enqueue_script( 'tzsem-schedule', plugins_url( 'js/inline/admina-schedule.js', __FILE__ ), $tzsem_schedule_deps, '2.0.1', true );
wp_localize_script( 'tzsem-schedule', 'tzsemScheduleData', array(
    'calendarView' => $tzsem_schedule_calendar_view,
    'calendarId'   => intval( $this->item ),
    'firstDay'     => intval( $tzsem_firstday ),
    // The calendar feed (mv) checks this anonce on every request the calendar script makes.
    'pathCalendar' => $this->get_site_url( true ) . '?tz_sem_app_action=mv&formid=' . intval( $this->item ) . '&anonce=' . rawurlencode( wp_create_nonce( 'tz_sem_actions_booking' ) ),
    'dateFormat'   => $tzsem_dformatc,
) );

?>


<h1><?php echo wp_kses( TZSEM_UI_Graphics::brand_html( 'availability' ), TZSEM_UI_Graphics::allowed_html() ); ?><?php esc_html_e('Schedule','titan-zero-scheduling-enquiries-manager'); ?> -<?php if ($this->item != 0) echo esc_html($tzsem_myform[0]->form_name); else echo esc_html__( 'All forms', 'titan-zero-scheduling-enquiries-manager' ); ?></h1>

<div class="tzsem-buttons-container">

    <?php if (!isset($_GET["calendarview"])) { ?>
     <input type="button" value="<?php esc_html_e('Change to Schedule Calendar View','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" data-tzsem-url="<?php echo esc_attr('?page='.$this->menu_parameter.'&cal='.intval($this->item).'&schedule=1&calendarview=1'); ?>" />
    <?php } else { ?>
     <input type="button" value="<?php esc_html_e('Change to Schedule List View','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" data-tzsem-url="<?php echo esc_attr('?page='.$this->menu_parameter.'&cal='.intval($this->item).'&schedule=1'); ?>" />
     <input type="button" value="<?php esc_html_e('Customize Contents of this Calendar','titan-zero-scheduling-enquiries-manager'); ?>" class="button" style="margin-left:20px;" data-tzsem-url="<?php echo esc_attr('?page='.$this->menu_parameter.'_settings&gotab=schedulecalarea'); ?>" />
    <?php } ?>
	<a href="<?php print esc_url(admin_url('admin.php?page='.$this->menu_parameter));?>" class="tzsem-return-link">&larr;<?php esc_html_e('Return to the calendars list','titan-zero-scheduling-enquiries-manager'); ?></a>
	<div class="clear"></div>
</div>

<?php if (!isset($_GET["calendarview"])) { ?>

<div class="tzsem-section-container">
	<div class="tzsem-section">
      <form action="admin.php" method="get">
        <input type="hidden" name="page" value="<?php echo esc_attr($this->menu_parameter); ?>" />
        <input type="hidden" name="cal" value="<?php echo intval($this->item); ?>" />
        <input type="hidden" name="schedule" value="1" />
        <input type="hidden" name="anonce" value="<?php echo esc_attr( wp_create_nonce( 'tz_sem_actions_booking' ) ); ?>" />
		<nobr><label for="dfrom"><?php esc_html_e('From','titan-zero-scheduling-enquiries-manager'); ?>:</label> <input autocomplete="off" type="text" id="dfrom" name="dfrom" value="<?php echo esc_attr($tzsem_dfrom_formatted); ?>" >&nbsp;&nbsp;</nobr>
		<nobr><label for="dto"><?php esc_html_e('To','titan-zero-scheduling-enquiries-manager'); ?>:</label> <input autocomplete="off" type="text" id="dto" name="dto" value="<?php echo esc_attr($tzsem_dto_formatted); ?>" >&nbsp;&nbsp;</nobr>
		<nobr><label for="paid"><?php esc_html_e('Paid Status','titan-zero-scheduling-enquiries-manager'); ?>:</label> <select id="paid" name="paid">
         <option value=""><?php esc_html_e('All','titan-zero-scheduling-enquiries-manager'); ?></option>
         <option value="1" <?php if (!empty($_GET["paid"])) echo ' selected'; ?>><?php esc_html_e('Paid only','titan-zero-scheduling-enquiries-manager'); ?></option>
      </select></nobr>
        <nobr><label for="status"><?php esc_html_e('Booking Status','titan-zero-scheduling-enquiries-manager'); ?>:</label> <?php $this->render_status_box('status', (!isset($_GET["status"])?'all':tzsem_request_text( 'get', "status" )), true); ?></nobr>
		<nobr><label for="cal"><?php esc_html_e('Item','titan-zero-scheduling-enquiries-manager'); ?>:</label> <select id="cal" name="cal">
          <?php if ($tzsem_current_user_access) { ?> <option value="0">[<?php esc_html_e('All Items','titan-zero-scheduling-enquiries-manager'); ?>]</option><?php } ?>
   <?php
    $tzsem_myrows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE company_id=%d", $wpdb->prefix . TZSEM_Tables::FORMS, $tzsem_report_company ) );  
    $tzsem_saved_id = $this->item;
    foreach ($tzsem_myrows as $tzsem_item)
    {
        $this->setId($tzsem_item->id);
        if ($tzsem_current_user_access || in_array($current_user->ID, $tzsem_calendar_access_ids, true))
           echo '<option value="'.intval($tzsem_item->id).'"'.(intval($tzsem_item->id)==intval($tzsem_saved_id)?" selected":"").'>'.esc_html($tzsem_item->form_name).'</option>';
    }
    $this->setId($tzsem_saved_id);
   ?>
    </select></nobr>
       <div style="float:right;margin-top:3px;">
		<nobr>
            <input type="submit" name="ds" value="<?php esc_html_e('Filter','titan-zero-scheduling-enquiries-manager'); ?>" class="button-primary button" style="">
			<input type="submit" name="<?php echo esc_attr($this->prefix); ?>_csv2" value="<?php esc_html_e('Export to CSV','titan-zero-scheduling-enquiries-manager'); ?>" class="button" style="margin-left:10px;">
		</nobr>
       </div>
      </form>
      <div style="clear:both"></div>
	</div>
</div>


<br />

<div id="tzsem_printable_contents">

 <div class="tz_sem_app_no_wrap">
  <div class="tz_sem_field_0 tz_sem_field_header"><?php esc_html_e('Date','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_field_1 tz_sem_field_header"><?php esc_html_e('Slot','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_field_2 tz_sem_field_header"><?php esc_html_e('Service','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_field_3 tz_sem_field_header"><?php esc_html_e('Qty','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_field_4 tz_sem_field_header"><?php esc_html_e('Paid','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_field_5 tz_sem_field_header"><?php esc_html_e('Email','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_field_6 tz_sem_field_header"><?php esc_html_e('Data','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_field_7 tz_sem_field_header"><?php esc_html_e('Status','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_field_8 tz_sem_field_header"><?php esc_html_e('Options','titan-zero-scheduling-enquiries-manager'); ?></div>
  <div class="tz_sem_app_break"></div>
 </div>
 <div class="tz_sem_app_break"></div>
<?php

echo wp_kses( $this->filter_list( array(
                               'calendar' => ($this->item != 0 ? intval($this->item) : ''),
                               'fields' => 'DATE,TIME,SERVICE,quantity,paid,email,data,cancelled,options',
	    	                   'from' => esc_html($tzsem_dfrom),
	    	                   'to' => esc_html($tzsem_dto),
                               'paidonly' => esc_html( (!empty($_GET["paid"])?tzsem_request_text( 'get', "paid" ):'')),
                               'status' => (!isset($_GET["status"])?'all':esc_html(tzsem_request_text( 'get', "status" )))
                               ) ), $this->admin_markup_allowed() );

?>
</div>


<div class="tzsem-buttons-container">
    <input type="button" value="<?php esc_html_e('Print','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" id="tzsem-print-schedule" />
	<a href="<?php print esc_url(admin_url('admin.php?page='.$this->menu_parameter));?>" class="tzsem-return-link">&larr;<?php esc_html_e('Return to the calendars list','titan-zero-scheduling-enquiries-manager'); ?></a>
	<div class="clear"></div>
</div>


<?php } else { ?>

<div id="tz_sem_abc_printable_contents">

<p>
    <?php 
    echo wp_kses( 
        __( 'The purpose of this page is to <strong>display the bookings/schedule in a calendar view</strong>. You can add bookings from the public booking form or', 'titan-zero-scheduling-enquiries-manager' ),
        array(
            'strong' => array(),
        )
    ); 
    ?> 
    <a href="<?php echo esc_url( add_query_arg( array( 'page' => sanitize_key( $this->menu_parameter ), 'cal' => absint( $this->item ), 'addbk' => 1 ), admin_url( 'admin.php' ) ) ); ?>">
        <?php esc_html_e( 'add bookings from the dashboard', 'titan-zero-scheduling-enquiries-manager' ); ?>
    </a> 
    <?php 
    echo wp_kses( 
        __( 'and the bookings will appear in this calendar.<br />For CSV export, print and filter options switch to the "<strong>List View</strong>" with the button above this text.', 'titan-zero-scheduling-enquiries-manager' ),
        array(
            'br'     => array(),
            'strong' => array(),
        )
    ); 
    ?> 
</p>
<div class="clearer"></div>


            <div id="multicalendar"><div id="cal<?php echo intval($this->item); ?>" class="multicalendar"></div></div>

             <div style="clear:both;height:20px" ></div>

</div>

<?php } ?>













