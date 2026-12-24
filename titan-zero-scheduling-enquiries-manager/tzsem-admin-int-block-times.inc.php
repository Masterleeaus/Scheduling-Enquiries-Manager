<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-admin-int-block-times.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/includes/class-tzsem-request-scalar.php';
require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';

require_once dirname( __FILE__ ) . '/includes/class-tzsem-access-list.php';

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter; no state change.
$this->item = TZSEM_Admin_Request_Ids::calendar( $_GET );
if ( null === $this->item ) {
    wp_die( esc_html__( 'Invalid calendar identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
}

require_once __DIR__ . '/includes/class-tzsem-admin-report-scope.php';
$tzsem_report_company = TZSEM_Admin_Report_Scope::enforce( $this->item );

$current_user        = wp_get_current_user();
$tzsem_current_user_access = current_user_can( 'tz_sem_access' );

$tzsem_access_option = $this->get_option( 'tz_sem_user_access', '' );
$tzsem_allowed_users = TZSEM_Access_List::decode( $tzsem_access_option );

$tzsem_has_custom_access = is_array( $tzsem_allowed_users ) && in_array( $current_user->ID, $tzsem_allowed_users, true );

if ( ! is_admin() || ( ! $tzsem_current_user_access && ! $tzsem_has_custom_access ) ) {
    wp_die( 
        esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' ), 
        '', 
        array( 'response' => 403 ) 
    );
}

define('TZSEM_HOUR_BLOCK_TIMES', true);

$tzsem_message = '';
$tzsem_opensecond = false;



if ( 'POST' === tzsem_request_text( 'server', 'REQUEST_METHOD' ) && isset( $_POST[$this->prefix.'_pform_process'] ) ) 
{
    echo '<div id="setting-error-settings_updated" class="updated settings-error"><p><strong>';
    esc_html_e('Booking added. It appears now in the','titan-zero-scheduling-enquiries-manager');
    echo ' <a href="'.esc_url( add_query_arg( array( 'page' => sanitize_key( $this->menu_parameter ), 'cal' => absint( $this->item ), 'list' => 1 ), admin_url( 'admin.php' ) ) ).'">';
    esc_html_e('bookings list','titan-zero-scheduling-enquiries-manager');
    echo '</a>. </strong></p></div>';
} else if ($this->get_param($this->prefix.'_blockmultiple') == '1' && is_admin() )
{
    $tzsem_opensecond = true;
    echo '<div id="setting-error-settings_updated" class="updated settings-error"><p><strong>';
    esc_html_e('Blocked time added. It appears listed in the','titan-zero-scheduling-enquiries-manager');
    echo ' <a href="'.esc_url( add_query_arg( array( 'page' => sanitize_key( $this->menu_parameter ), 'cal' => absint( $this->item ), 'list' => 1 ), admin_url( 'admin.php' ) ) ).'">';
    esc_html_e('bookings list','titan-zero-scheduling-enquiries-manager');
    echo '</a>. ';
    esc_html_e('You can un-block it from the ','titan-zero-scheduling-enquiries-manager');
    echo '<a href="'.esc_url( add_query_arg( array( 'page' => sanitize_key( $this->menu_parameter ), 'cal' => absint( $this->item ), 'list' => 1 ), admin_url( 'admin.php' ) ) ).'">';
    esc_html_e('bookings list','titan-zero-scheduling-enquiries-manager');
    echo '</a>.</strong></p></div>';
}


$tzsem_local_selected = array();
// Selected calendars are sanitized before use. The POST is accepted only with a valid tz_sem_actions_admin anonce.
$tzsem_posted_calendars = array();
$tzsem_is_calendar_selection = 'POST' === tzsem_request_text( 'server', 'REQUEST_METHOD' ) && isset( $_POST['selectedcalendar'] );
if ( $tzsem_is_calendar_selection ) {
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_admin' ) ) {
        wp_die( esc_html__( 'Invalid blocked-time security token.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
    }
    $tzsem_posted_calendars_input = isset( $_POST['selectedcalendar'] ) && is_array( $_POST['selectedcalendar'] )
        ? array_map( 'sanitize_text_field', wp_unslash( $_POST['selectedcalendar'] ) )
        : null;
    if ( ! is_array( $tzsem_posted_calendars_input ) || count( $tzsem_posted_calendars_input ) < 1 || count( $tzsem_posted_calendars_input ) > 100 ) {
        wp_die( esc_html__( 'Invalid calendar selection.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
    }
    foreach ( $tzsem_posted_calendars_input as $tzsem_calendar_raw ) {
        $tzsem_local_calendar_id = TZSEM_Admin_Request_Ids::positive( $tzsem_calendar_raw );
        if ( null === $tzsem_local_calendar_id || ! TZSEM_Admin_Report_Scope::authorized( $tzsem_local_calendar_id ) ) {
            wp_die( esc_html__( 'Calendar access denied.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        $tzsem_posted_calendars[] = $tzsem_local_calendar_id;
    }
    $tzsem_local_selected = array_values( array_unique( $tzsem_posted_calendars ) );
} else {
    $tzsem_local_selected = array( $this->item );
}


$tzsem_nonce = wp_create_nonce( 'tz_sem_actions_admin' );

// Page assets (review R2). Enqueued here because this template renders after admin_enqueue_scripts.
wp_register_style( 'tzsem-block-times-inline', false, array(), '2.0.1' );
wp_enqueue_style( 'tzsem-block-times-inline' );
wp_add_inline_style( 'tzsem-block-times-inline', ".clear{clear:both;}\n.tzsem-first-button{margin-right:10px !important;}\n.tzsem-buttons-container{margin:1em 1em 1em 0;}\n.tzsem-return-link{float:right;}\n#tzsemform .donotdisplayfield { display:none !important;}\n#tzsemform .captcha { display:none !important;}" );

// Flag read by the public form script (tz_sem_hour_in_admin). Printed in the footer before the form scripts.
wp_register_script( 'tzsem-block-times-inline', false, array(), '2.0.1', true );
wp_enqueue_script( 'tzsem-block-times-inline' );
wp_add_inline_script( 'tzsem-block-times-inline', 'var tz_sem_hour_in_admin=true;', 'before' );

wp_enqueue_script( 'tzsem-block-times', plugins_url( 'js/inline/admina-block-times.js', __FILE__ ), array( 'jquery', 'jquery-ui-core', 'jquery-ui-sortable', 'jquery-ui-tabs', 'jquery-ui-droppable', 'jquery-ui-button', 'jquery-ui-datepicker' ), '2.0.1', true );
wp_localize_script( 'tzsem-block-times', 'tzsemBlockTimesData', array(
    'selectDateMessage' => __( 'Please select at least one date in the calendar', 'titan-zero-scheduling-enquiries-manager' ),
) );


?>
<div class="wrap">

<h1><?php echo wp_kses( TZSEM_UI_Graphics::brand_html( 'availability' ), TZSEM_UI_Graphics::allowed_html() ); ?><?php esc_html_e('Block Times','titan-zero-scheduling-enquiries-manager'); ?></h1>

<div class="tzsem-buttons-container">
	<a href="<?php print esc_url(admin_url('admin.php?page='.$this->menu_parameter));?>" class="tzsem-return-link">&larr;<?php esc_html_e('Return to the calendars list','titan-zero-scheduling-enquiries-manager'); ?></a>
    <div class="clear"></div>
</div>


<div class="tzsem-adintsection-container">
	<div class="tzsem-breadcrumb">
		<div class="tzsem-step<?php if (!$tzsem_opensecond) { ?> tzsem-step-active<?php } ?>" data-step="1">
			<i>A</i>
			<label><?php esc_html_e('Single - Block Existing Time-slot','titan-zero-scheduling-enquiries-manager'); ?></label>
		</div>
		<div class="tzsem-step<?php if ($tzsem_opensecond) { ?> tzsem-step-active<?php } ?>" data-step="2">
			<i>B</i>
			<label><?php esc_html_e('Multiple - Block time range','titan-zero-scheduling-enquiries-manager'); ?></label>
		</div>
	</div>

    <div class="tzsem-adintsection<?php if (!$tzsem_opensecond) { ?> tzsem-adintsection-active"<?php } ?> data-step="1">
       <div class="inside"> 
	   
            <p><?php echo wp_kses( 
                                __( 'This page is for <strong>blocking some of the available times</strong>. For services with multiple capacity be sure to select the "quantity" to be blocked.', 'titan-zero-scheduling-enquiries-manager' ), 
                                array(
                                    'strong' => array(),
                                ) 
                            ); ?> 
               <?php esc_html_e('To un-block times, delete the "blocked" entry from the','titan-zero-scheduling-enquiries-manager'); ?> <a href="<?php echo esc_url( add_query_arg( array( 'page' => sanitize_key( $this->menu_parameter ), 'cal' => absint( $this->item ), 'list' => 1 ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e('booking orders list','titan-zero-scheduling-enquiries-manager'); ?></a>.</p> </p>
            
            
            <p><?php echo wp_kses( 
                                    __( 'If you want to block complete dates please use instead the invalid dates feature.', 'titan-zero-scheduling-enquiries-manager' ), 
                                    array(
                                        'a' => array(
                                            'href'   => array(),
                                            'target' => array(),
                                        ),
                                    ) 
                                ); ?></p>
            
            
            <?php $this->output_filter_content(array('id' => intval($this->item) ));  ?>
       </div>
     </div>
     

    <div class="tzsem-adintsection<?php if ($tzsem_opensecond) { ?> tzsem-adintsection-active"<?php } ?>" data-step="2">
      <div class="inside" id="tzsemform">   

        <p>
            <?php 
            echo wp_kses( 
                __( 'This page is for <strong>blocking a range of time</strong> for ALL services and optionally for all booking forms.', 'titan-zero-scheduling-enquiries-manager' ),
                array(
                    'strong' => array(),
                )
            ); 
            ?>
        </p>

        <p>
            <?php 
            echo wp_kses( 
                __( 'If you want to block complete dates please use instead the invalid dates feature.', 'titan-zero-scheduling-enquiries-manager' ),
                array(
                    'a' => array(
                        'href'   => array(),
                        'target' => array(),
                    ),
                )
            ); 
            ?>
        </p>
         
        <form class="tz_sem_p_form" name="tz_sem_scheduling_pform_2" id="tz_sem_scheduling_pform_2" action="" method="post" enctype="multipart/form-data">
        <input type="hidden" name="anonce" value="<?php echo esc_attr($tzsem_nonce); ?>" />
        <input type="hidden" name="<?php echo esc_attr($this->prefix); ?>_blockmultiple" value="1" />
        <strong><?php esc_html_e('Booking Form','titan-zero-scheduling-enquiries-manager'); ?>:</strong><br />
        <select name="selectedcalendar[]" id="selectedcalendar" multiple required>         
              <?php
                    
                $tzsem_myrows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE company_id=%d", $wpdb->prefix . TZSEM_Tables::FORMS, $tzsem_report_company ) );                                                                     
                foreach ( $tzsem_myrows as $tzsem_item ) {
                    $tzsem_allowed_users = TZSEM_Access_List::decode( $tzsem_item->tz_sem_user_access );
                    $tzsem_has_user_access = is_array( $tzsem_allowed_users ) && in_array( $current_user->ID, $tzsem_allowed_users, true );

                    if ( $tzsem_current_user_access || $tzsem_has_user_access ) {
                       $tzsem_is_selected = ( ! empty( $tzsem_local_selected ) && is_array( $tzsem_local_selected ) && in_array( $tzsem_item->id, $tzsem_local_selected  ) ) ? ' selected' : '';
                        
                        echo '<option value="' . intval( $tzsem_item->id ) . '"' . esc_html($tzsem_is_selected) . '>';
                        echo esc_html( $tzsem_item->form_name );
                        echo '</option>';
                    }
                }                    
              ?>                          
        </select><br /><em><?php esc_html_e('CTRL+click to mark multiple','titan-zero-scheduling-enquiries-manager'); ?></em><br /><br />
        
        <strong><?php esc_html_e('Date','titan-zero-scheduling-enquiries-manager'); ?>:</strong><br />
        <div id="tz_sem_bt_datepicker"></div>
        <em><?php esc_html_e('You can select multiple dates','titan-zero-scheduling-enquiries-manager'); ?></em>
        <input autocomplete="off" type="hidden" id="bdate" name="bdate" required value="" ><br /><br />
        
        <strong><?php esc_html_e('Start time','titan-zero-scheduling-enquiries-manager'); ?>:</strong><br />
        <select name="h1"><?php
            for ($tzsem_i=0;$tzsem_i<24;$tzsem_i++)
            {
                echo '<option value="'.intval($tzsem_i).'" '.(($tzsem_i==8)?"selected":"").'>'.intval($tzsem_i).'</option>';
            }
            ?></select> : <select name="m1"><?php
            for ($tzsem_i=0;$tzsem_i<60;$tzsem_i=$tzsem_i+5)
            {
                echo '<option value="'.intval($tzsem_i).'" '.(($tzsem_i==0)?"selected":"").'>'.($tzsem_i<10?"0":"").intval($tzsem_i).'</option>';
            }
            ?></select>
        <!--<input type="text" name="starttime" value="08:00" required>--><br /><br />
        
        <strong><?php esc_html_e('End time','titan-zero-scheduling-enquiries-manager'); ?>:</strong><br />
        <select name="h2"><?php
            for ($tzsem_i=0;$tzsem_i<24;$tzsem_i++)
            {
                echo '<option value="'.intval($tzsem_i).'" '.(($tzsem_i==17)?"selected":"").'>'.intval($tzsem_i).'</option>';
            }
            ?></select> : <select name="m2"><?php
            for ($tzsem_i=0;$tzsem_i<60;$tzsem_i=$tzsem_i+5)
            {
                echo '<option value="'.intval($tzsem_i).'" '.(($tzsem_i==0)?"selected":"").'>'.($tzsem_i<10?"0":"").intval($tzsem_i).'</option>';
            }
            ?></select><br /><br />
        
        <input type="submit" value="<?php esc_html_e('Block time','titan-zero-scheduling-enquiries-manager'); ?>" />
        </form>
        
         
       </div>	
    </div>     


</div>	

</div>
