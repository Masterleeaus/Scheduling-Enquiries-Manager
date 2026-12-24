<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-admin-int-report.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.Security.NonceVerification.Recommended -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked. Read-only report parameters on a capability-gated admin screen; this screen changes no state.

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

if ( defined( 'ABSPATH' ) ) { require_once __DIR__ . '/includes/class-tzsem-request-scalar.php'; }
require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';
require_once __DIR__ . '/includes/class-tzsem-stored-data.php';
require_once __DIR__ . '/includes/class-tzsem-admin-filter-input.php';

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

if ( !is_admin() )
{
    echo esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' );
    exit;
}

global $tzsem_numberofdates;
$tzsem_numberofdates = [];


if ( $this->item != 0 ) {
    $tzsem_myform = $wpdb->get_results( $wpdb->prepare(
        'SELECT * FROM %i WHERE id=%d AND company_id=%d',
        $wpdb->prefix . TZSEM_Tables::FORMS, $this->item, $tzsem_report_company
    ) );
    if ( ! is_array( $tzsem_myform ) ) {
        wp_die( esc_html__( 'Unable to read calendar information.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) );
    }
}  


$tzsem_current_page = TZSEM_Admin_Request_Ids::page( $_GET );
if ( null === $tzsem_current_page ) {
    wp_die( esc_html__( 'Invalid page number.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
}
$tzsem_records_per_page = 100;

$tzsem_date_start = '';
$tzsem_date_end = '';

list( $tzsem_valid_from, $tzsem_valid_to ) = TZSEM_Admin_Filter_Input::enforce( $_GET, $this->get_option( 'date_format', 'mm/dd/yy' ) );
$tzsem_rawfrom = TZSEM_Admin_Filter_Input::text( $_GET, 'dfrom', 80 );
$tzsem_rawto = TZSEM_Admin_Filter_Input::text( $_GET, 'dto', 80 );
$tzsem_raw_search = TZSEM_Admin_Filter_Input::text( $_GET, 'search', 200 );
if ( null === $tzsem_raw_search ) {
    wp_die( esc_html__( 'Invalid search filter.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
}
$tzsem_search_on = ( '' !== $tzsem_raw_search ) ? 1 : 0;
$tzsem_like      = '';
if ( $tzsem_search_on ) {
    $search    = $tzsem_raw_search;
    $tzsem_like = '%' . $wpdb->esc_like( $search ) . '%';
}


$tzsem_from_on = null !== $tzsem_valid_from ? 1 : 0;
$tzsem_date_start = $tzsem_valid_from ?? '';
$tzsem_to_on = null !== $tzsem_valid_to ? 1 : 0;
$tzsem_date_end = $tzsem_valid_to ?? '';

$tzsem_item_on = ( $this->item != 0 ) ? 1 : 0;

$tzsem_events = $wpdb->get_results( $wpdb->prepare(
    "SELECT ipaddr, time, notifyto, posted_data FROM %i
     WHERE company_id=%d
       AND (%d = 0 OR (data LIKE %s OR posted_data LIKE %s))
       AND (%d = 0 OR (`time` >= %s))
       AND (%d = 0 OR (`time` <= %s))
       AND (%d = 0 OR formid = %d)
     ORDER BY `time` DESC",
    $wpdb->prefix . TZSEM_Tables::BOOKINGS, $tzsem_report_company,
    $tzsem_search_on, $tzsem_like, $tzsem_like,
    $tzsem_from_on, $tzsem_date_start,
    $tzsem_to_on, $tzsem_date_end . ' 23:59:59',
    $tzsem_item_on, $this->item
) );

// A database error must not be interpreted as an empty report. Validate the
// result collection before calculating statistics, totals or graph labels.
if ( ! is_array( $tzsem_events ) ) {
    wp_die( esc_html__( 'Unable to load booking statistics. Please retry.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) );
}
// general initialization
$tzsem_fields = array();
$tzsem_fields["date"] = array();
$tzsem_fields["ip"] = array();
$tzsem_fields["notifyto"] = array();

// --- MODIFICATION START: Init revenue variables ---
$tzsem_revenue_daily = array();
$tzsem_total_revenue = 0;
// --- MODIFICATION END ---

foreach ($tzsem_events as $tzsem_item)
{
    // Historical rows may be partially populated or damaged. Never use an
    // object as an array key or read undefined properties while reporting.
    if ( ! is_object( $tzsem_item ) || ! isset( $tzsem_item->time, $tzsem_item->notifyto, $tzsem_item->ipaddr ) ||
        ! is_scalar( $tzsem_item->time ) || ! is_scalar( $tzsem_item->notifyto ) ||
        ! is_scalar( $tzsem_item->ipaddr ) || ! isset( $tzsem_item->posted_data ) ||
        ! is_string( $tzsem_item->posted_data ) ) {
        continue;
    }
    $tzsem_item->time = (string) $tzsem_item->time;
    $tzsem_item->notifyto = (string) $tzsem_item->notifyto;
    $tzsem_item->ipaddr = (string) $tzsem_item->ipaddr;
    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/D', $tzsem_item->time ) ||
        strlen( $tzsem_item->notifyto ) > 254 || strlen( $tzsem_item->ipaddr ) > 64 ) {
        continue;
    }
    if (empty($tzsem_fields["date"]["k".substr($tzsem_item->time,0,10)])) $tzsem_fields["date"]["k".substr($tzsem_item->time,0,10)] = 0;
    if (empty($tzsem_fields["time"]["k".substr($tzsem_item->time,11,2)])) $tzsem_fields["time"]["k".substr($tzsem_item->time,11,2)] = 0;
    if (empty($tzsem_fields["notifyto"]["k".$tzsem_item->notifyto])) $tzsem_fields["notifyto"]["k".$tzsem_item->notifyto] = 0;
    if (empty($tzsem_fields["ip"]["k".$tzsem_item->ipaddr])) $tzsem_fields["ip"]["k".$tzsem_item->ipaddr] = 0;    
    
    $tzsem_fields["date"]["k".substr($tzsem_item->time,0,10)]++;
    $tzsem_fields["time"]["k".substr($tzsem_item->time,11,2)]++;
    $tzsem_fields["notifyto"]["k".$tzsem_item->notifyto]++;
    $tzsem_fields["ip"]["k".$tzsem_item->ipaddr]++;
    $tzsem_local_params = TZSEM_Stored_Data::decode_booking($tzsem_item->posted_data);
    if (null === $tzsem_local_params) { continue; }
    
    // --- MODIFICATION START: Calculate Revenue ---
    $tzsem_price = 0;
    if ( isset( $tzsem_local_params['final_price'] ) && is_scalar( $tzsem_local_params['final_price'] ) &&
        is_numeric( $tzsem_local_params['final_price'] ) ) {
        $tzsem_candidate_price = (float) $tzsem_local_params['final_price'];
        if ( is_finite( $tzsem_candidate_price ) && $tzsem_candidate_price >= 0 && $tzsem_candidate_price <= 1000000000 ) {
            $tzsem_price = $tzsem_candidate_price;
        }
    }
    
    $tzsem_date_key = "k".substr($tzsem_item->time,0,10);
    if (empty($tzsem_revenue_daily[$tzsem_date_key])) $tzsem_revenue_daily[$tzsem_date_key] = 0;
    $tzsem_revenue_daily[$tzsem_date_key] += $tzsem_price;
    $tzsem_total_revenue += $tzsem_price;
    // --- MODIFICATION END ---

    foreach ($tzsem_local_params as $tzsem_param => $tzsem_value)
        if ( is_string( $tzsem_param ) && strlen( $tzsem_param ) <= 80 && is_scalar( $tzsem_value ) &&
            strlen( (string) $tzsem_value ) < 100 )
        {
            if (empty($tzsem_fields[$tzsem_param]["k".$tzsem_value])) $tzsem_fields[$tzsem_param]["k".$tzsem_value] = 0;
            $tzsem_fields[$tzsem_param]["k".$tzsem_value]++;
        }
}


// line graphs
$tzsem_hourly_messages = '';
$tzsem_max_hourly_messages = 200;
for ($tzsem_i=0;$tzsem_i<=23;$tzsem_i++)
    if (isset($tzsem_fields['time']['k'.($tzsem_i<10?'0':'').$tzsem_i]))
    {
        $tzsem_hourly_messages .= $tzsem_fields['time']['k'.($tzsem_i<10?'0':'').$tzsem_i].($tzsem_i<23?',':'');
        if ($tzsem_max_hourly_messages < intval($tzsem_fields['time']['k'.($tzsem_i<10?'0':'').$tzsem_i]))
            $tzsem_max_hourly_messages = intval($tzsem_fields['time']['k'.($tzsem_i<10?'0':'').$tzsem_i]);
    }        
    else
        $tzsem_hourly_messages .='0'.($tzsem_i<23?',':'');

if ($tzsem_date_start == '')
{
    $tzsem_kkeys = array_keys($tzsem_fields["date"]);
    if (count($tzsem_kkeys))
        $tzsem_date_start = substr(min($tzsem_kkeys),1);
    else
        $tzsem_date_start = gmdate("Y-m-d");
}

if ($tzsem_date_end == '')
{
    $tzsem_kkeys = array_keys($tzsem_fields["date"]);    
    if (count($tzsem_kkeys))
        $tzsem_date_end = substr(max($tzsem_kkeys),1);
    else
        $tzsem_date_end = gmdate("Y-m-d");    
}

$tzsem_daily_messages = '';
$tzsem_daily_revenue_str = ''; // --- MODIFICATION: Init revenue string
$tzsem_max_daily_messages = 200;
$tzsem_date = $tzsem_date_start;
while ($tzsem_date <= $tzsem_date_end)
{
    // Messages Logic
    if (isset($tzsem_fields['date']['k'.$tzsem_date]))
    {
        $tzsem_daily_messages .= ','.$tzsem_fields['date']['k'.$tzsem_date];
        if ($tzsem_max_daily_messages < intval($tzsem_fields['date']['k'.$tzsem_date]))
            $tzsem_max_daily_messages = intval($tzsem_fields['date']['k'.$tzsem_date]);        
    }        
    else
        $tzsem_daily_messages .=',0';

    // --- MODIFICATION START: Revenue Logic ---
    if (isset($tzsem_revenue_daily['k'.$tzsem_date]))
        $tzsem_daily_revenue_str .= ','.$tzsem_revenue_daily['k'.$tzsem_date];
    else
        $tzsem_daily_revenue_str .= ',0';
    // --- MODIFICATION END ---

    $tzsem_date = gmdate("Y-m-d",strtotime($tzsem_date." +1 day"));
}
$tzsem_daily_messages = substr($tzsem_daily_messages,1);
$tzsem_daily_revenue_str = substr($tzsem_daily_revenue_str,1); // --- MODIFICATION: Trim string

if (!isset($_GET["field"]))
    $tzsem_field_filter = 'time';
else
    $tzsem_field_filter = sanitize_key(tzsem_request_text( 'get', "field" ));

$tzsem_color_array = array('ffb3ba','ffdfba','ffffba', 'baffc9', 'bae1ff', 'a8e6cf', 'dcedc1', 'ffd3b6', 'ffaaa5', 'ff8b94', 'eea990', 'adcbe3', 'e2f4c7');


if ($this->item)
{
    $tzsem_local_form = json_decode($this->cleanJSON($this->get_option('form_structure', TZSEM_BOOK_DEFAULT_form_structure)));
    $tzsem_local_form = $tzsem_local_form[0];
}
else
    $tzsem_local_form = array();

// Page assets (review R2). Enqueued here because this template renders after admin_enqueue_scripts.
$tzsem_report_deps = array( 'jquery', 'jquery-ui-core', 'jquery-ui-datepicker' );
if ( wp_script_is( 'tzsemstatschart', 'registered' ) ) {
    $tzsem_report_deps[] = 'tzsemstatschart';
}
wp_enqueue_script( 'tzsem-report', plugins_url( 'js/inline/admina-report.js', __FILE__ ), $tzsem_report_deps, '2.0.1', true );

?>

<h1><?php echo wp_kses( TZSEM_UI_Graphics::brand_html( 'analytics' ), TZSEM_UI_Graphics::allowed_html() ); ?><?php esc_html_e('Stats','titan-zero-scheduling-enquiries-manager'); ?> -<?php echo esc_html($this->get_option("form_name")); ?></h1>

<div class="tzsem-buttons-container">
	<a href="<?php print esc_url(admin_url('admin.php?page='.$this->menu_parameter));?>" class="tzsem-return-link">&larr;<?php esc_html_e('Return to the calendars list','titan-zero-scheduling-enquiries-manager'); ?></a>
	<div class="clear"></div>
</div>

<?php do_action( "tzsem_do_action_reportstats" ); ?>

<?php require_once dirname( __FILE__ ).'/tzsem-full-stats.inc.php'; ?>


<div class="tzsem-section-container">
	<div class="tzsem-section">
       <form action="admin.php" method="get">
        <input type="hidden" name="page" value="<?php echo esc_attr($this->menu_parameter); ?>" />
        <input type="hidden" name="cal" value="<?php echo intval($this->item); ?>" />
        <input type="hidden" name="report" value="1" />
        <input type="hidden" name="field" value="<?php echo esc_attr($tzsem_field_filter); ?>" />
        <input type="hidden" name="anonce" value="<?php echo esc_attr( wp_create_nonce( 'tz_sem_actions_booking' ) ); ?>" />
		<nobr><label><?php esc_html_e('Search for','titan-zero-scheduling-enquiries-manager'); ?>:</label> <input type="text" name="search" value="<?php echo esc_attr( $tzsem_raw_search); ?>">&nbsp;&nbsp;</nobr>
		<nobr><label><?php esc_html_e('From','titan-zero-scheduling-enquiries-manager'); ?>:</label> <input autocomplete="off" type="text" id="dfrom" name="dfrom" value="<?php echo esc_attr($tzsem_rawfrom); ?>" >&nbsp;&nbsp;</nobr>
		<nobr><label><?php esc_html_e('To','titan-zero-scheduling-enquiries-manager'); ?>:</label> <input autocomplete="off" type="text" id="dto" name="dto" value="<?php echo esc_attr($tzsem_rawto); ?>" >&nbsp;&nbsp;</nobr>		
		<nobr><label><?php esc_html_e('Item','titan-zero-scheduling-enquiries-manager'); ?>:</label> <select id="cal" name="cal">
          <?php if ($tzsem_current_user_access) { ?> <option value="0">[<?php esc_html_e('All Items','titan-zero-scheduling-enquiries-manager'); ?>]</option><?php } ?>
   <?php
    $tzsem_myrows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE company_id=%d", $wpdb->prefix . TZSEM_Tables::FORMS, $tzsem_report_company ) );
	$tzsem_saveditem = $this->item;
    foreach ($tzsem_myrows as $tzsem_item)
    {
        $this->setId($tzsem_item->id);
        $tzsem_options = $tzsem_calendar_access_ids; 
		$this->setId($tzsem_saveditem);
        if (!is_array($tzsem_options))
             $tzsem_options = array();        
        if ($tzsem_current_user_access || in_array($current_user->ID, $tzsem_options, true))
            echo '<option value="'.intval($tzsem_item->id).'"'.(intval($tzsem_item->id)==intval($this->item)?" selected":"").'>'.esc_html($tzsem_item->form_name).'</option>';
    }
   ?>
    </select></nobr>
		<nobr>
			<input type="submit" name="ds" value="<?php esc_html_e('Filter','titan-zero-scheduling-enquiries-manager'); ?>" class="button-primary button" style="float:right;">
		</nobr>
       </form>
       <div style="clear:both"></div>
	</div>
</div> 
<div class="container">  
  <div class="col6">  
    <div class="tzsem-graphs" >
	  <div class="tzsem-statssection-header">
	  	<h3><?php esc_html_e('Submissions per day in the selected date range.','titan-zero-scheduling-enquiries-manager'); ?></h3>
	  	<span><?php esc_html_e('Days from','titan-zero-scheduling-enquiries-manager'); ?> <?php echo esc_html($tzsem_date_start); ?> to <?php echo esc_html($tzsem_date_end); ?></span>
	  </div>
	  <div class="tzsem-statssection">
          <canvas id="chartperday"  st="<?php echo esc_attr($tzsem_date_start); ?>" et="<?php echo esc_attr($tzsem_date_end); ?>" label="<?php esc_html_e('Submissions.','titan-zero-scheduling-enquiries-manager'); ?>" questions='[{"color":"#008ec2","values":[<?php echo esc_attr($tzsem_daily_messages); ?>]}]'></canvas>
	  </div>
    </div> 
  </div>  
  <div class="col6">  
    <div class="tzsem-graphs" >
	  <div class="tzsem-statssection-header">
	  	<h3><?php esc_html_e('Total submissions per hour in the selected date range.','titan-zero-scheduling-enquiries-manager'); ?></h3>
	  	<span><?php esc_html_e('Days from','titan-zero-scheduling-enquiries-manager'); ?> <?php echo esc_html($tzsem_date_start); ?> to <?php echo esc_html($tzsem_date_end); ?></span>
	  </div>
	  <div class="tzsem-statssection">
          <canvas id="chartperhour"  st="<?php echo esc_attr($tzsem_date_start); ?>" et="<?php echo esc_attr($tzsem_date_end); ?>" label="<?php esc_html_e('Submissions.','titan-zero-scheduling-enquiries-manager'); ?>" questions='[{"color":"#008ec2","values":[<?php echo esc_attr($tzsem_hourly_messages); ?>]}]'></canvas>
	  </div>
    </div> 
  </div>
</div>

<br />

<div class="container">
  <div class="col12">
    <div class="tzsem-graphs">
        <div class="tzsem-statssection-header">
            <h3><?php esc_html_e('Revenue per day','titan-zero-scheduling-enquiries-manager'); ?> (Total: <?php echo esc_html( number_format( $tzsem_total_revenue, 2 ) ); ?>)</h3>
            <span><?php esc_html_e('Days from','titan-zero-scheduling-enquiries-manager'); ?> <?php echo esc_html($tzsem_date_start); ?> to <?php echo esc_html($tzsem_date_end); ?></span>
        </div>
        <div class="tzsem-statssection">
            <canvas id="chartrevenue" st="<?php echo esc_attr($tzsem_date_start); ?>" et="<?php echo esc_attr($tzsem_date_end); ?>" label="<?php esc_html_e('Revenue','titan-zero-scheduling-enquiries-manager'); ?>" questions='[{"color":"#4caf50","values":[<?php echo esc_attr($tzsem_daily_revenue_str); ?>]}]'></canvas>
        </div>
    </div>
  </div>
</div>
<br />

<div class="tzsem-statssection-container" style="background:#232834;border-color:#333a48;">
	<div class="tzsem-statssection-header">
        <form action="admin.php" name="cfm_formrep" method="get">
         <input type="hidden" name="page" value="<?php echo esc_attr($this->menu_parameter); ?>" />
         <input type="hidden" name="cal" value="<?php echo intval($this->item); ?>" />
         <input type="hidden" name="report" value="1" />
         <input type="hidden" name="search" value="<?php echo esc_attr($tzsem_raw_search); ?>" />
         <input type="hidden" name="dfrom" value="<?php echo esc_attr($tzsem_rawfrom); ?>" />
         <input type="hidden" name="dto" value="<?php echo esc_attr($tzsem_rawto); ?>" />
		 <h3><?php esc_html_e('Select field for the report','titan-zero-scheduling-enquiries-manager'); ?>: <select name="field">
              <?php
                   foreach ($tzsem_fields as $tzsem_item => $tzsem_value)
                       echo '<option value="'.esc_attr($tzsem_item).'"'.($tzsem_field_filter==$tzsem_item?' selected':'').'>'.esc_html($this->get_form_field_label($tzsem_item,$tzsem_local_form)).'</option>';
              ?>
         </select></h3>
        </form>
	</div>
	<div class="tzsem-statssection">
        <div id="tzsem_printable_contents">

        <div style="width:100%;padding:0;background:#232834;border:1px solid #333a48;color:#f2f4f8;">
         <div style="padding:10px;background:#1f232d;color:#f2f4f8;font-weight: bold;">
           <?php esc_html_e('Report of values for','titan-zero-scheduling-enquiries-manager'); ?>: <em><?php echo esc_html($this->get_form_field_label(sanitize_text_field($tzsem_field_filter),$tzsem_local_form)); ?></em>
         </div>

        <div style="padding:10px;">
        <?php
          $tzsem_arr = $tzsem_fields[$tzsem_field_filter] ?? null;
          if (!is_array($tzsem_arr))
              $tzsem_arr = array();
          arsort($tzsem_arr, SORT_NUMERIC);
          $tzsem_total = 0;
          /* $totalsize = 600; */
          foreach ($tzsem_arr as $tzsem_item => $tzsem_value)
              $tzsem_total += $tzsem_value;
          /* $max = max($tzsem_arr);
          $totalsize = round(600 / ($max/$tzsem_total) ); */
          $tzsem_local_count = 0;
          foreach ($tzsem_arr as $tzsem_item => $tzsem_value)
          {
              echo esc_html($tzsem_value.' times: '.(strlen($tzsem_item)>50?substr($tzsem_item,1,50).'...':substr($tzsem_item,1)));
              echo '<div style="width:'.esc_attr(round($tzsem_value/$tzsem_total*100)).'%;border:1px solid white;margin-bottom:3px;font-size:9px;text-align:center;font-weight:bold;background-color:#'.esc_attr($tzsem_color_array[$tzsem_local_count]).'">'.esc_html(round($tzsem_value/$tzsem_total*100,2)).'%</div>';
              $tzsem_local_count++;
              if ($tzsem_local_count >= count($tzsem_color_array)) $tzsem_local_count = count($tzsem_color_array)-1;
          }
        ?>
        </div>

         <div style="padding-right:5px;padding-left:5px;margin-bottom:20px;color:#a4acba;">&nbsp;&nbsp;* <?php esc_html_e('Number of times that appears each value. Percent in relation to the total of submissions.','titan-zero-scheduling-enquiries-manager'); ?><br />&nbsp;&nbsp;&nbsp;&nbsp; <?php esc_html_e('Date range from','titan-zero-scheduling-enquiries-manager'); ?> <?php echo esc_html($tzsem_date_start); ?> <?php esc_html_e('to','titan-zero-scheduling-enquiries-manager'); ?> <?php echo esc_html($tzsem_date_end); ?>.</div>
        </div>

        <div style="clear:both"></div>
        </div>
	</div>
</div>



<div class="tzsem-buttons-container">
	<input type="button" value="<?php esc_html_e('Print Stats','titan-zero-scheduling-enquiries-manager'); ?>" id="tzsem-print-stats" class="button button-primary" />
	<a href="<?php print esc_url(admin_url('admin.php?page='.$this->menu_parameter));?>" class="tzsem-return-link">&larr;<?php esc_html_e('Return to the calendars list','titan-zero-scheduling-enquiries-manager'); ?></a>
	<div class="clear"></div>
</div>
