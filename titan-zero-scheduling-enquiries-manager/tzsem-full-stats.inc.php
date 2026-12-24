<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-full-stats.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.Security.NonceVerification.Recommended -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked. Read-only statistics parameters on a capability-gated admin screen; this screen changes no state.

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';
require_once __DIR__ . '/includes/class-tzsem-stored-data.php';
require_once __DIR__ . '/includes/class-tzsem-booking-export-reader.php';

require_once dirname( __FILE__ ) . '/includes/class-tzsem-access-list.php';

global $wpdb;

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

// pre-select time-slots
$tzsem_selection = array();
// Read the complete company- and calendar-scoped history. Reporting must never
// silently drop older bookings or present a partial result after an SQL failure.
$tzsem_local_rows = TZSEM_Booking_Export_Reader::read(
    (int) $tzsem_report_company,
    (int) $this->item,
    '9999-12-31 23:59:59',
    (string) $this->blocked_by_admin_indicator
);
if ( null === $tzsem_local_rows ) {
    wp_die( esc_html__( 'Booking statistics are temporarily unavailable. No partial report was generated.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) );
}  

$tzsem_yearly_incoming = array();
$tzsem_monthly_incoming = array();
$tzsem_weekly_incoming = array();
$tzsem_daily_incoming = array();

$tzsem_yearly = array();
$tzsem_monthly = array();
$tzsem_weekly = array();
$tzsem_daily = array();
$tzsem_currentdate = strtotime(gmdate("Y-m-d"));


$tzsem_blockedstatuses = explode(",", get_option('tz_sem_statuses_block',',Attended'));

foreach($tzsem_local_rows as $tzsem_item)
{        
    $tzsem_data = TZSEM_Stored_Data::decode_booking($tzsem_item->posted_data);
    if (null === $tzsem_data || !isset($tzsem_data["apps"])) { continue; }
    foreach($tzsem_data["apps"] as $tzsem_app)
        if ( in_array($tzsem_app["cancelled"],$tzsem_blockedstatuses) )
        {       
                $tzsem_dt = strtotime($tzsem_app["date"]);
                $tzsem_dt_incoming = strtotime($tzsem_item->time);
                if ($tzsem_dt>=$tzsem_currentdate)
                {  
                    //$tzsem_selection[] = array($tzsem_app["date"]." ".$tzsem_app["slot"], $tzsem_app["date"], $tzsem_app["slot"]);
					if (!isset($tzsem_yearly["x".gmdate("Y",$tzsem_dt)])) $tzsem_yearly["x".gmdate("Y",$tzsem_dt)] = 0;
                    $tzsem_yearly["x".gmdate("Y",$tzsem_dt)]++;
					if (!isset($tzsem_monthly["x".gmdate("Ym",$tzsem_dt)])) $tzsem_monthly["x".gmdate("Ym",$tzsem_dt)] = 0;
                    $tzsem_monthly["x".gmdate("Ym",$tzsem_dt)]++;
					if (!isset($tzsem_weekly["x".gmdate("YW",$tzsem_dt)])) $tzsem_weekly["x".gmdate("YW",$tzsem_dt)] = 0;
                    $tzsem_weekly["x".gmdate("YW",$tzsem_dt)]++;
					if (!isset($tzsem_daily["x".gmdate("Ymd",$tzsem_dt)])) $tzsem_daily["x".gmdate("Ymd",$tzsem_dt)] = 0;
                    $tzsem_daily["x".gmdate("Ymd",$tzsem_dt)]++;                                   
                }
                if (empty($tzsem_yearly_incoming["x".gmdate("Y",$tzsem_dt_incoming)])) $tzsem_yearly_incoming["x".gmdate("Y",$tzsem_dt_incoming)] = 0;
                if (empty($tzsem_monthly_incoming["x".gmdate("Ym",$tzsem_dt_incoming)])) $tzsem_monthly_incoming["x".gmdate("Ym",$tzsem_dt_incoming)] = 0;
                if (empty($tzsem_weekly_incoming["x".gmdate("YW",$tzsem_dt_incoming)])) $tzsem_weekly_incoming["x".gmdate("YW",$tzsem_dt_incoming)] = 0;
                if (empty($tzsem_daily_incoming["x".gmdate("Ymd",$tzsem_dt_incoming)])) $tzsem_daily_incoming["x".gmdate("Ymd",$tzsem_dt_incoming)] = 0;                
                
                $tzsem_yearly_incoming["x".gmdate("Y",$tzsem_dt_incoming)]++;
                $tzsem_monthly_incoming["x".gmdate("Ym",$tzsem_dt_incoming)]++;
                $tzsem_weekly_incoming["x".gmdate("YW",$tzsem_dt_incoming)]++;
                $tzsem_daily_incoming["x".gmdate("Ymd",$tzsem_dt_incoming)]++;                  
        }    
}


function tzsem_stats_get_monthly($tzsem_arr, $is_incoming = false)
{
    $str = '';
    $tzsem_dt = ($is_incoming ? strtotime("-11 months") : time());
    $tzsem_dt = strtotime(gmdate("Y-m-01", $tzsem_dt));
    $x = []; $y = [];
    for ($tzsem_i=0;$tzsem_i<12;$tzsem_i++)
    {
        $x[] = gmdate("Ym",$tzsem_dt);
        $tzsem_key = "x".gmdate("Ym",$tzsem_dt);
        $y[] = (isset($tzsem_arr[$tzsem_key])?$tzsem_arr[$tzsem_key]:'0'); 
        $tzsem_dt = strtotime( "+1 month" ,$tzsem_dt);    
    }   
    echo ' x="'.esc_attr(join(",", $x)).'" y="'.esc_attr(join(",", $y)).'" '; 
}
function tzsem_stats_get_weekly($tzsem_arr, $is_incoming = false)
{
    $str = '';
    $tzsem_dt = ($is_incoming ? strtotime("-11 weeks") : time());
    $x = []; $y = [];
    for ($tzsem_i=0;$tzsem_i<12;$tzsem_i++)
    {
        $x[] = gmdate("YW",$tzsem_dt);
        $tzsem_key = "x".gmdate("YW",$tzsem_dt);
        $y[] = (isset($tzsem_arr[$tzsem_key])?$tzsem_arr[$tzsem_key]:'0');         
        $tzsem_dt = strtotime("+1 week",$tzsem_dt);    
    }   
    echo ' x="'.esc_attr(join(",", $x)).'" y="'.esc_attr(join(",", $y)).'" ';
}
function tzsem_stats_get_daily($tzsem_arr, $is_incoming = false)
{
    $str = '';
    $tzsem_dt = ($is_incoming ? strtotime("-29 days") : time());
    $x = []; $y = [];
    for ($tzsem_i=0;$tzsem_i<30;$tzsem_i++)
    {
        $x[] = gmdate("Ymd",$tzsem_dt);
        $tzsem_key = "x".gmdate("Ymd",$tzsem_dt); 
        $y[] = (isset($tzsem_arr[$tzsem_key])?$tzsem_arr[$tzsem_key]:'0'); 
        $tzsem_dt = strtotime("+1 day",$tzsem_dt);    
    }
    echo ' x="'.esc_attr(join(",", $x)).'" y="'.esc_attr(join(",", $y)).'" ';
}

// Page assets (review R2). Enqueued here because this template renders after admin_enqueue_scripts.
wp_register_style( 'tzsem-full-stats-inline', false, array(), '2.0.1' );
wp_enqueue_style( 'tzsem-full-stats-inline' );
wp_add_inline_style( 'tzsem-full-stats-inline', "#cTable th{background:#2b3140;color:#f2f4f8}\n#cTable td{vertical-align:top}" );

?>
<div class="tzsem-statssection-header"><h2><?php esc_html_e('Submission time stats (date in which the appointment request was received)','titan-zero-scheduling-enquiries-manager')?></h2></div>
<div class="container">  
  <div class="col4">  
    <div class="tzsem-graphs" >
    	<div class="tzsem-statssection-header">
    		<h3><?php esc_html_e('Incoming - Monthly Stats (lastest 12 months)','titan-zero-scheduling-enquiries-manager'); ?></h3>
    	</div>
    	<div class="tzsem-statssection">
            <canvas id="chartMonthlyIncoming" label="<?php esc_html_e('Submissions','titan-zero-scheduling-enquiries-manager'); ?>" <?php (tzsem_stats_get_monthly($tzsem_monthly_incoming, true)); ?> ></canvas>
    	</div>
    </div> 
  </div>
  <div class="col4">  
    <div class="tzsem-graphs" >
    	<div class="tzsem-statssection-header">
    		<h3><?php esc_html_e('Incoming - Weekly Stats (lastest 12 weeks)','titan-zero-scheduling-enquiries-manager'); ?></h3>
    	</div>
    	<div class="tzsem-statssection">
            <canvas id="chartWeeklyIncoming" label="<?php esc_html_e('Submissions','titan-zero-scheduling-enquiries-manager'); ?>" <?php (tzsem_stats_get_weekly($tzsem_weekly_incoming, true)); ?> ></canvas>
    	</div>
    </div> 
  </div>
  <div class="col4">  
    <div class="tzsem-graphs" >
    	<div class="tzsem-statssection-header">
    		<h3><?php esc_html_e('Daily Stats(next 30 days)','titan-zero-scheduling-enquiries-manager'); ?></h3>
    	</div>
    	<div class="tzsem-statssection">
            <canvas id="chartDailyIncoming" label="<?php esc_html_e('Submissions','titan-zero-scheduling-enquiries-manager'); ?>" <?php (tzsem_stats_get_daily($tzsem_daily_incoming, true)); ?>  ></canvas>
    	</div>
    </div> 
  </div> 
</div>

<div class="tzsem-statssection-header margin-top-15"><h2><?php esc_html_e('Booked times stats (appointment date)','titan-zero-scheduling-enquiries-manager')?></h2></div>
<div class="container">
  <div class="col4">  
    <div class="tzsem-graphs" >
    	<div class="tzsem-statssection-header">
    		<h3><?php esc_html_e('Monthly Stats (next 12 months)','titan-zero-scheduling-enquiries-manager'); ?></h3>
    	</div>
    	<div class="tzsem-statssection">
            <canvas id="chartMonthly" label="<?php esc_html_e('Booked times','titan-zero-scheduling-enquiries-manager'); ?>" <?php (tzsem_stats_get_monthly($tzsem_monthly)); ?> ></canvas>
    	</div>
    </div> 
  </div>
  <div class="col4">  
    <div class="tzsem-graphs" >
    	<div class="tzsem-statssection-header">
    		<h3><?php esc_html_e('Weekly Stats (next 12 weeks)','titan-zero-scheduling-enquiries-manager'); ?></h3>
    	</div>
    	<div class="tzsem-statssection">
            <canvas id="chartWeekly" label="<?php esc_html_e('Booked times','titan-zero-scheduling-enquiries-manager'); ?>" <?php (tzsem_stats_get_weekly($tzsem_weekly)); ?> ></canvas>
    	</div>
    </div> 
  </div>
  <div class="col4">  
    <div class="tzsem-graphs" >
    	<div class="tzsem-statssection-header">
    		<h3><?php esc_html_e('Daily Stats(next 30 days)','titan-zero-scheduling-enquiries-manager'); ?></h3>
    	</div>
    	<div class="tzsem-statssection">
            <canvas id="chartDaily" label="<?php esc_html_e('Booked times','titan-zero-scheduling-enquiries-manager'); ?>" <?php (tzsem_stats_get_daily($tzsem_daily)); ?>  ></canvas>
    	</div>
    </div> 
  </div> 
</div>
