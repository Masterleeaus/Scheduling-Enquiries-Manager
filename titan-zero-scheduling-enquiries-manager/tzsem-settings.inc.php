<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-settings.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */



if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/includes/class-tzsem-request-scalar.php';

if ( !is_admin() )
{
    echo esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' );
    exit;
}

$tzsem_is_admin = current_user_can('tz_sem_access');
if ( ! $tzsem_is_admin || ! is_user_logged_in() ) {
    wp_die( esc_html__( 'You cannot access these settings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}
// Administrative writes are bounded before any option is processed.
if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
    require_once __DIR__ . '/includes/class-tzsem-admin-write-guard.php';
    TZSEM_Admin_Write_Guard::enforce( 500, 1048576 );
}
// An attempted administrative settings POST must always carry a valid nonce.
if ( 'POST' === tzsem_request_text( 'server', 'REQUEST_METHOD' )
    && ! wp_verify_nonce( tzsem_request_text( 'post', 'nonce' ), 'tz_sem_actions_admin' ) ) {
    wp_die( esc_html__( 'Invalid settings nonce.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}

$tzsem_tzsemid = 'TZSEM_Scheduling & Enquiries Manager';

$tzsem_gotab = '';
if ( !empty($_POST["nonce"]) && current_user_can('tz_sem_access') && wp_verify_nonce( tzsem_request_text( 'post', "nonce" ), 'tz_sem_actions_admin') )
{
    if (isset($_POST["gotab"]))
    {
        $tzsem_gotab = tzsem_request_text( 'post', "gotab" );
        if ($tzsem_gotab == '')
            $tzsem_message = 'Email report settings updated.';
        else if ($tzsem_gotab == 'fixarea')
            $tzsem_message = 'Troubleshoot settings updated.';
        else if ($tzsem_gotab == 'csvarea')
            $tzsem_message = 'CSV settings updated.';
        else if ($tzsem_gotab == 'schedulecalarea')
            $tzsem_message = 'Schedule Calendar View settings updated.';
        else if ($tzsem_gotab == 'miscsettings')
            $tzsem_message = 'Misc settings updated.';

    }
    else
        if (isset($_GET["gotab"]))
            $tzsem_gotab = tzsem_request_text( 'get', "gotab" );
}

$tzsem_nonce = wp_create_nonce( 'tz_sem_actions_admin' );

?>
<?php
// Settings sections. A form posted from another section keeps its place; a fresh visit opens General.
$tzsem_section_for_gotab = array(
	''                => 'notifications',
	'fixarea'         => 'advanced',
	'csvarea'         => 'advanced',
	'schedulecalarea' => 'advanced',
	'miscsettings'    => 'booking',
);
$tzsem_active = 'general';
if ( isset( $_POST['gotab'] ) || isset( $_GET['gotab'] ) ) {
	$tzsem_active = isset( $tzsem_section_for_gotab[ $tzsem_gotab ] ) ? $tzsem_section_for_gotab[ $tzsem_gotab ] : 'general';
}
// A GET query parameter must not impersonate a successful settings save.
$tzsem_can_manage = current_user_can( 'tz_sem_access' );
$tzsem_nav = array(
	'general'      => __( 'General', 'titan-zero-scheduling-enquiries-manager' ),
	'booking'      => __( 'Booking rules', 'titan-zero-scheduling-enquiries-manager' ),
	'hours'        => __( 'Business hours', 'titan-zero-scheduling-enquiries-manager' ),
	'notifications'=> __( 'Notifications', 'titan-zero-scheduling-enquiries-manager' ),
	'integrations' => __( 'Integrations', 'titan-zero-scheduling-enquiries-manager' ),
	'advanced'     => __( 'Advanced', 'titan-zero-scheduling-enquiries-manager' ),
);
// The stylesheet is enqueued from admin_enqueue_scripts; the section-tab script prints in the admin footer.
wp_enqueue_script( 'tzsem-settings-tabs', plugin_dir_url( __FILE__ ) . 'js/inline/settings-tabs.js', array( 'jquery' ), '2.0.2', true );
wp_localize_script( 'tzsem-settings-tabs', 'tzsemSettingsTabs', array( 'active' => $tzsem_active ) );
?>
<div class="tzsem-set-head">
	<div>
		<h1><?php echo wp_kses( TZSEM_UI_Graphics::brand_html( 'settings' ), TZSEM_UI_Graphics::allowed_html() ); ?><?php esc_html_e('Settings','titan-zero-scheduling-enquiries-manager'); ?></h1>
		<p class="tzsem-set-sub"><?php esc_html_e('Set your business defaults and notification preferences.','titan-zero-scheduling-enquiries-manager'); ?></p>
	</div>
	<button type="button" class="button button-primary" id="tzsem-settings-save"><?php esc_html_e('Save changes','titan-zero-scheduling-enquiries-manager'); ?></button>
</div>
<?php
    if (isset($tzsem_message) && $tzsem_message != '') echo "<div id='setting-error-settings_updated' class='updated'><h2>".esc_html($tzsem_message)."</h2></div>";
?>
<div class="tzsem-set-layout">
	<nav class="tzsem-set-nav" aria-label="<?php esc_attr_e('Settings sections','titan-zero-scheduling-enquiries-manager'); ?>">
<?php foreach ( $tzsem_nav as $tzsem_key => $tzsem_label ) : ?>
		<a href="<?php echo esc_url( '#' . sanitize_html_class( $tzsem_key ) ); ?>" data-tab="<?php echo esc_attr( $tzsem_key ); ?>"<?php echo $tzsem_active === $tzsem_key ? ' class="is-active"' : ''; ?>><?php echo wp_kses( TZSEM_UI_Graphics::brand_html( $tzsem_key, 24 ), TZSEM_UI_Graphics::allowed_html() ); ?><?php echo esc_html( $tzsem_label ); ?></a>
<?php endforeach; ?>
	</nav>
	<div class="tzsem-set-body">
<!-- General -->
<div class="tzsem-tab<?php echo $tzsem_active === 'general' ? ' tab-active' : ''; ?>" data-tab="general">
	<h2><?php esc_html_e('General','titan-zero-scheduling-enquiries-manager'); ?></h2>
	<p class="tzsem-set-intro"><?php esc_html_e('Scheduling & Enquiries Manager uses its own business settings and currency when operating independently.','titan-zero-scheduling-enquiries-manager'); ?></p>
	<div class="tzsem-set-card">
		<h2><?php esc_html_e('Time zone','titan-zero-scheduling-enquiries-manager'); ?></h2>
		<p><?php esc_html_e('Times use the WordPress site time zone:','titan-zero-scheduling-enquiries-manager'); ?> <strong><?php echo esc_html( wp_timezone_string() ); ?></strong>. <a href="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>"><?php esc_html_e('Change it in WordPress settings','titan-zero-scheduling-enquiries-manager'); ?></a>.</p>
	</div>
<?php TZSEM_Settings_Extras::render_profile_card(); ?>
<?php TZSEM_Client_Portal::render_settings_card(); ?>
</div>

<!-- booking -->
<div class="tzsem-tab<?php echo $tzsem_active === 'booking' ? ' tab-active' : ''; ?>" data-tab="booking">
<div class="tzsem-subpane">
	<h2><?php esc_html_e('Booking rules and spam protection','titan-zero-scheduling-enquiries-manager'); ?></h2>
	<p class="tzsem-set-intro"><?php esc_html_e('How requests are confirmed, how spam is blocked, and what is stored about each customer.','titan-zero-scheduling-enquiries-manager'); ?></p>
    <form  method="post" action="" name="tzsemformconf7">
        <input name="nonce" type="hidden" value="<?php echo esc_attr($tzsem_nonce); ?>" />
        <input name="TZSEM_post_edition" type="hidden" value="1" />
        <input name="gotab" type="hidden" value="miscsettings" />
	    <table class="form-table">
            <tbody>
                <tr valign="top">
	    			<th scope="row">
	    				<label for="tz_sem_honeypot"><?php esc_html_e('Block spam bots','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<select id="tz_sem_honeypot" name="tz_sem_honeypot">
	    					<option value=""  <?php if (get_option('tz_sem_honeypot','') == "") echo 'selected'; ?> ><?php esc_html_e('No','titan-zero-scheduling-enquiries-manager'); ?></option>
                            <option value="Yes"  <?php if (get_option('tz_sem_honeypot','') != '') echo 'selected'; ?>  ><?php esc_html_e('Yes','titan-zero-scheduling-enquiries-manager'); ?></option>
	    				</select>
                        <br />
                       <?php esc_html_e('Adds a hidden field that stops most spam bots from submitting the form.','titan-zero-scheduling-enquiries-manager'); ?>
	    			</td>
	    		</tr>
                <tr valign="top">
	    			<th scope="row">
	    				<label for="tz_sem_storeip"><?php esc_html_e('Store user\'s IP address?','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<select id="tz_sem_storeip" name="tz_sem_storeip">
	    					<option value=""  <?php if (get_option('tz_sem_storeip', TZSEM_BOOK_DEFAULT_track_IP) == "") echo 'selected'; ?> ><?php esc_html_e('No','titan-zero-scheduling-enquiries-manager'); ?></option>
                            <option value="Yes"  <?php if (get_option('tz_sem_storeip',TZSEM_BOOK_DEFAULT_track_IP) != '') echo 'selected'; ?>  ><?php esc_html_e('Yes','titan-zero-scheduling-enquiries-manager'); ?></option>
	    				</select>
                        <br />
	    			</td>
	    		</tr>
                <tr valign="top">
	    			<th scope="row">
	    				<label for="tz_sem_admin_language"><?php esc_html_e('Admin language','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<select id="tz_sem_admin_language" name="tz_sem_admin_language">
	    					<option value=""  <?php if (get_option('tz_sem_admin_language', '') == '') echo 'selected'; ?> ><?php esc_html_e('Automatically detected from WordPress settings','titan-zero-scheduling-enquiries-manager'); ?></option>
                            <option value="english"  <?php if (get_option('tz_sem_admin_language','') == 'english') echo 'selected'; ?>  >English</option>
	    				</select>     
                        <br />                         
	    			</td>
	    		</tr> 				
	    	</tbody>
	    </table>
        <?php if ( current_user_can('tz_sem_access') ) :
            $tzsem_intake_forms = array();
            foreach ( TZSEM_Booking_View::calendar_names() as $tzsem_intake_id => $tzsem_intake_name ) {
                $tzsem_intake_forms[] = (object) array( 'id' => $tzsem_intake_id, 'form_name' => $tzsem_intake_name );
            }
            $tzsem_intake_default = TZSEM_Intake_Mode::default_mode();
        ?>
        <h3 id="tzsem-intake"><?php esc_html_e('Booking intake','titan-zero-scheduling-enquiries-manager'); ?></h3>
        <p class="description"><?php esc_html_e('Instant calendars confirm a booking straight away. Request calendars save each booking as Pending until you approve it; the time stays held while it waits. A calendar with no setting of its own follows the default.','titan-zero-scheduling-enquiries-manager'); ?></p>
        <table class="form-table">
            <tbody>
                <tr valign="top">
                    <th scope="row"><label for="intake_default"><?php esc_html_e('Default for calendars','titan-zero-scheduling-enquiries-manager'); ?></label></th>
                    <td>
                        <select id="intake_default" name="intake_default">
                            <option value="instant" <?php selected( $tzsem_intake_default, TZSEM_Intake_Mode::MODE_INSTANT ); ?>><?php esc_html_e('Instant confirmation','titan-zero-scheduling-enquiries-manager'); ?></option>
                            <option value="request" <?php selected( $tzsem_intake_default, TZSEM_Intake_Mode::MODE_REQUEST ); ?>><?php esc_html_e('Request (approve first)','titan-zero-scheduling-enquiries-manager'); ?></option>
                        </select>
                    </td>
                </tr>
                <?php foreach ( (array) $tzsem_intake_forms as $tzsem_intake_form ) :
                    $tzsem_intake_fid   = (int) $tzsem_intake_form->id;
                    $tzsem_intake_label = '' !== (string) $tzsem_intake_form->form_name ? $tzsem_intake_form->form_name : sprintf( /* translators: %d: calendar ID. */ __( 'Calendar %d', 'titan-zero-scheduling-enquiries-manager' ), $tzsem_intake_fid );
                    $tzsem_intake_mode  = TZSEM_Intake_Mode::get_for_form( $tzsem_intake_fid );
                ?>
                <tr valign="top">
                    <th scope="row"><label for="intake_form_<?php echo esc_attr( (string) $tzsem_intake_fid ); ?>"><?php echo esc_html( $tzsem_intake_label ); ?></label></th>
                    <td>
                        <select id="intake_form_<?php echo esc_attr( (string) $tzsem_intake_fid ); ?>" name="intake_form[<?php echo esc_attr( (string) $tzsem_intake_fid ); ?>]">
                            <option value="instant" <?php selected( $tzsem_intake_mode, TZSEM_Intake_Mode::MODE_INSTANT ); ?>><?php esc_html_e('Instant confirmation','titan-zero-scheduling-enquiries-manager'); ?></option>
                            <option value="request" <?php selected( $tzsem_intake_mode, TZSEM_Intake_Mode::MODE_REQUEST ); ?>><?php esc_html_e('Request (approve first)','titan-zero-scheduling-enquiries-manager'); ?></option>
                        </select>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

	    <input type="submit" value="<?php esc_attr_e('Save changes','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" />
    </form>
</div>
</div>

<!-- Business hours -->
<div class="tzsem-tab<?php echo $tzsem_active === 'hours' ? ' tab-active' : ''; ?>" data-tab="hours">
	<h2><?php esc_html_e('Business hours','titan-zero-scheduling-enquiries-manager'); ?></h2>
	<p class="tzsem-set-intro"><?php esc_html_e('Opening hours are set for each calendar and each worker, so a booking follows the hours of the calendar or worker it is for. There are no site-wide hours yet.','titan-zero-scheduling-enquiries-manager'); ?></p>
	<div class="tzsem-set-card tzsem-set-links">
		<p><?php esc_html_e('Open a calendar to set its hours, or open Workers and locations to set the hours of people, equipment and rooms.','titan-zero-scheduling-enquiries-manager'); ?></p>
		<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . TZSEM_Admin_Menu::CALENDAR ) ); ?>"><?php esc_html_e('Calendars','titan-zero-scheduling-enquiries-manager'); ?></a>
		<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . TZSEM_Admin_Menu::WORKERS ) ); ?>"><?php esc_html_e('Workers and locations','titan-zero-scheduling-enquiries-manager'); ?></a>
	</div>
</div>

<!-- notifications -->
<div class="tzsem-tab<?php echo $tzsem_active === 'notifications' ? ' tab-active' : ''; ?>" data-tab="notifications">
<div class="tzsem-subpane">
	<h2><?php esc_html_e('Automatic email reports','titan-zero-scheduling-enquiries-manager'); ?></h2>
	<p>
    <?php 
    echo wp_kses( 
        __( 'Automatic email reports for <b>ALL forms</b>: Send submissions in CSV format via email.', 'titan-zero-scheduling-enquiries-manager' ),
        array(
            'b' => array(),
        )
    ); 
    ?>
    </p>
	<form name="updatereportsettings" action="" method="post">
     <input name="TZSEM_post_edition" type="hidden" value="1" />
     <input name="gotab" type="hidden" value="" />
     <input name="nonce" type="hidden" value="<?php echo esc_attr($tzsem_nonce); ?>" />
     <table class="form-table">
        <tr valign="top">
        <td scope="row" colspan="2"><label for="tzsem-set-tz_sem_rep_enable"><strong><?php esc_html_e('Send reports automatically?','titan-zero-scheduling-enquiries-manager'); ?></strong></label>
          <?php $tzsem_option = get_option('tz_sem_rep_enable', 'no'); ?>
          <select id="tzsem-set-tz_sem_rep_enable" name="tz_sem_rep_enable">
           <option value="no"<?php if ($tzsem_option == 'no' || $tzsem_option == '') echo ' selected'; ?>><?php esc_html_e('No','titan-zero-scheduling-enquiries-manager'); ?></option>
           <option value="yes"<?php if ($tzsem_option == 'yes') echo ' selected'; ?>><?php esc_html_e('Yes','titan-zero-scheduling-enquiries-manager'); ?></option>
          </select>
          &nbsp; &nbsp; &nbsp; &nbsp; &nbsp;
          <label for="tzsem-set-tz_sem_rep_days"><strong><?php esc_html_e('Send a report every','titan-zero-scheduling-enquiries-manager'); ?>:</strong></label> <input type="text" id="tzsem-set-tz_sem_rep_days" name="tz_sem_rep_days" size="1" value="<?php echo esc_attr(get_option('tz_sem_rep_days', '1')); ?>" /> <?php esc_html_e('days','titan-zero-scheduling-enquiries-manager'); ?>
          &nbsp; &nbsp; &nbsp; &nbsp; &nbsp;
          <label for="tzsem-set-tz_sem_rep_hour"><strong><?php esc_html_e('Hour to send (server time)','titan-zero-scheduling-enquiries-manager'); ?>:</strong></label>
          <select id="tzsem-set-tz_sem_rep_hour" name="tz_sem_rep_hour">
           <?php
             $tzsem_hour = get_option('tz_sem_rep_hour', '0');
             for ($tzsem_k=0;$tzsem_k<24;$tzsem_k++)
                 echo '<option value="'.intval($tzsem_k).'"'.($tzsem_hour==$tzsem_k?' selected':'').'>'.($tzsem_k<10?'0':'').intval($tzsem_k).'</option>';
           ?>
          </select>
        </td>
        <tr valign="top">
        <th scope="row"><label for="tzsem-set-tz_sem_fp_from_email"><?php esc_html_e('Sender address','titan-zero-scheduling-enquiries-manager'); ?></label></th>
        <td><input type="text" id="tzsem-set-tz_sem_fp_from_email" name="tz_sem_fp_from_email" size="70" value="<?php echo esc_attr(get_option('tz_sem_fp_from_email', get_the_author_meta('user_email', get_current_user_id()) )); ?>" /></td>
        </tr>
        <tr valign="top">
        <th scope="row"><label for="tzsem-set-tz_sem_rep_emails"><?php esc_html_e('Recipient addresses','titan-zero-scheduling-enquiries-manager'); ?></label></th>
        <td><input type="text" id="tzsem-set-tz_sem_rep_emails" name="tz_sem_rep_emails" size="70" value="<?php echo esc_attr(get_option('tz_sem_rep_emails', '')); ?>" /></td>
        </tr>
        <tr valign="top">
        <th scope="row"><label for="tzsem-set-tz_sem_rep_subject"><?php esc_html_e('Subject line','titan-zero-scheduling-enquiries-manager'); ?></label></th>
        <td><input type="text" id="tzsem-set-tz_sem_rep_subject" name="tz_sem_rep_subject" size="70" value="<?php echo esc_attr(get_option('tz_sem_rep_subject', __( 'Submissions report...', 'titan-zero-scheduling-enquiries-manager' ))); ?>" /></td>
        </tr>
        <tr valign="top">
        <th scope="row"><label for="tzsem-set-tz_sem_rep_emailformat"><?php esc_html_e('Message format','titan-zero-scheduling-enquiries-manager'); ?></label></th>
        <td>
          <?php $tzsem_option = get_option('tz_sem_rep_emailformat', 'text'); ?>
          <select id="tzsem-set-tz_sem_rep_emailformat" name="tz_sem_rep_emailformat">
           <option value="text"<?php if ($tzsem_option != 'html') echo ' selected'; ?>><?php esc_html_e('Plain text (default)','titan-zero-scheduling-enquiries-manager'); ?></option>
           <option value="html"<?php if ($tzsem_option == 'html') echo ' selected'; ?>><?php esc_html_e('HTML (write HTML in the message box below)','titan-zero-scheduling-enquiries-manager'); ?></option>
          </select>
        </td>
        </tr>
        <tr valign="top">
        <th scope="row"><label for="tzsem-set-tz_sem_rep_message"><?php esc_html_e('Message (the CSV file is attached automatically','titan-zero-scheduling-enquiries-manager'); ?>)</label></th>
        <td><textarea id="tzsem-set-tz_sem_rep_message" name="tz_sem_rep_message" rows="3" cols="80"><?php echo esc_textarea(get_option('tz_sem_rep_message', __( 'Attached you will find the data from the form submissions.', 'titan-zero-scheduling-enquiries-manager' ))); ?></textarea></td>
        </tr>
     </table>
     <input type="submit" value="<?php esc_attr_e('Save report settings','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" />
     </form>
     <div class="clear"></div>
     <p><?php esc_html_e('Note: For setting up a report only for a specific form use the setting area available for that when editing each form settings','titan-zero-scheduling-enquiries-manager'); ?>.</p>

</div>
<div class="tzsem-subpane">
<?php TZSEM_Settings_Extras::render_notify_card(); ?>
</div>
<div class="tzsem-subpane">
	<h2><?php esc_html_e('Status update emails','titan-zero-scheduling-enquiries-manager'); ?></h2>
	<p class="tzsem-set-intro"><?php esc_html_e('Sent to the customer when an administrator changes a booking\'s status. Each status has its own subject and message.','titan-zero-scheduling-enquiries-manager'); ?></p>
	<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . TZSEM_Admin_Menu::EMAILS ) ); ?>"><?php esc_html_e('Edit status update emails','titan-zero-scheduling-enquiries-manager'); ?></a></p>
</div>

</div>

<!-- integrations -->
<div class="tzsem-tab<?php echo $tzsem_active === 'integrations' ? ' tab-active' : ''; ?>" data-tab="integrations">
<div class="tzsem-subpane">

</div>
<div class="tzsem-subpane">
	<h2><?php esc_html_e('Add-on settings','titan-zero-scheduling-enquiries-manager'); ?></h2>
	<p class="tzsem-set-intro"><?php esc_html_e('Each add-on keeps its own settings. They open from the add-on on the Add-ons page.','titan-zero-scheduling-enquiries-manager'); ?></p>
	<?php
	global $tzsem_addons_objs_list;
	$tzsem_with_settings = array();
	foreach ( (array) $tzsem_addons_objs_list as $tzsem_obj ) {
		if ( is_object( $tzsem_obj ) && method_exists( $tzsem_obj, 'get_addon_settings' ) && method_exists( $tzsem_obj, 'addon_is_active' ) && $tzsem_obj->addon_is_active() ) {
			$tzsem_with_settings[] = $tzsem_obj;
		}
	}
	if ( empty( $tzsem_with_settings ) ) :
		echo '<p>' . esc_html__( 'No add-on with settings is switched on.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
	else : ?>
	<table class="widefat striped">
		<tbody>
		<?php foreach ( $tzsem_with_settings as $tzsem_obj ) : ?>
			<tr><td><?php echo esc_html( $tzsem_obj->get_addon_name() ); ?></td><td><?php esc_html_e( 'On', 'titan-zero-scheduling-enquiries-manager' ); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>
	<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . TZSEM_Admin_Menu::ADDONS ) ); ?>"><?php esc_html_e('Open Add-ons','titan-zero-scheduling-enquiries-manager'); ?></a></p>
</div>
</div>

<!-- Advanced -->
<div class="tzsem-tab<?php echo $tzsem_active === 'advanced' ? ' tab-active' : ''; ?>" data-tab="advanced">
<div class="tzsem-subpane">
	<h2><?php esc_html_e('Troubleshooting','titan-zero-scheduling-enquiries-manager'); ?></h2>
	<p><b><?php esc_html_e('Important!','titan-zero-scheduling-enquiries-manager'); ?>:</b> <?php esc_html_e('Use this area only if you are experiencing conflicts with third party plugins, with the theme scripts or with the character encoding.','titan-zero-scheduling-enquiries-manager'); ?></p>
    <form  method="post" action="" name="tzsemformconf2">
        <input name="TZSEM_post_edition" type="hidden" value="1" />
        <input name="nonce" type="hidden" value="<?php echo esc_attr($tzsem_nonce); ?>" />
        <input name="gotab" type="hidden" value="fixarea" />
	    <table class="form-table">
            <tbody>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="ccscriptload"><?php esc_html_e('How scripts load','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<select id="ccscriptload" name="ccscriptload">
        <option value="0" <?php if (get_option('TZSEM_LOAD_SCRIPTS',"1") == "1") echo 'selected'; ?>><?php esc_html_e('Classic (recommended)','titan-zero-scheduling-enquiries-manager'); ?></option>
        <option value="1" <?php if (get_option('TZSEM_LOAD_SCRIPTS',"1") != "1") echo 'selected'; ?>><?php esc_html_e('Direct','titan-zero-scheduling-enquiries-manager'); ?></option>
       </select><br>
	    				<em><?php esc_html_e('Change the script load method if the form doesn\'t appear in the public website.','titan-zero-scheduling-enquiries-manager'); ?></em>
	    			</td>
	    		</tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="cccharsets"><?php esc_html_e('Text encoding','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<select id="cccharsets" name="cccharsets">
	    					<option value=""><?php esc_html_e('Keep current charset (Recommended)','titan-zero-scheduling-enquiries-manager'); ?></option>
                            <option value="utf8_general_ci">UTF-8 (<?php esc_html_e('try this first','titan-zero-scheduling-enquiries-manager'); ?>)</option>
                            <option value="latin1_swedish_ci">latin1_swedish_ci</option>
	    				</select><br>
	    				<em><?php esc_html_e('Update the charset if you are getting problems displaying special/non-latin characters. After updated you need to edit the special characters again.','titan-zero-scheduling-enquiries-manager'); ?></em>
	    			</td>
	    		</tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="csvcharautofix"><?php esc_html_e('Fix special characters in CSV files?','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<select id="csvcharautofix" name="csvcharautofix">
	    					<option <?php if (get_option('TZSEM_CSV_CHARFIX',"") == "") echo 'selected'; ?> value=""><?php esc_html_e('Yes','titan-zero-scheduling-enquiries-manager'); ?></option>
                            <option <?php if (get_option('TZSEM_CSV_CHARFIX',"") == "1") echo 'selected'; ?> value="1"><?php esc_html_e('No','titan-zero-scheduling-enquiries-manager'); ?></option>
	    				</select><br>
	    				<em><?php esc_html_e('Set to "No" if special characters appear with question marks "?" in the CSV file.','titan-zero-scheduling-enquiries-manager'); ?></em>
	    			</td>
	    		</tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="csvseparator"><?php esc_html_e('Column separator in CSV files','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<select id="csvseparator" name="csvseparator">
	    					<option <?php if (get_option('TZSEM_CSV_SEPARATOR',",") == ",") echo 'selected'; ?> value=","><?php esc_html_e('comma: ","','titan-zero-scheduling-enquiries-manager'); ?></option>
                            <option <?php if (get_option('TZSEM_CSV_SEPARATOR',",") == ";") echo 'selected'; ?> value=";"><?php esc_html_e('semicolon: ";"','titan-zero-scheduling-enquiries-manager'); ?></option>
	    				</select><br>
	    				<em><?php esc_html_e('Change it if you get the CSV columns mixed','titan-zero-scheduling-enquiries-manager'); ?></em>
	    			</td>
	    		</tr>
	    	</tbody>
	    </table>
	    <input type="submit" value="<?php esc_attr_e('Save changes','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" />
    </form>
</div>

<div class="tzsem-subpane">
	<h2><?php esc_html_e('CSV export','titan-zero-scheduling-enquiries-manager'); ?></h2>
    <form  method="post" action="" name="tzsemformconf5">
        <input name="TZSEM_post_edition" type="hidden" value="1" />
        <input name="nonce" type="hidden" value="<?php echo esc_attr($tzsem_nonce); ?>" />
        <input name="gotab" type="hidden" value="csvarea" />
	    <table class="form-table">
            <tbody>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="tzsem-set-bocsvexclude"><?php esc_html_e('Columns to leave out of the bookings CSV','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<input id="tzsem-set-bocsvexclude" name="bocsvexclude" type="text" value="<?php echo esc_attr(get_option('tz_sem_bocsvexclude',"")); ?>" /><br />
                        <em><?php echo wp_kses( 
                                __( 'Enter field names comma separated, example: <b>final_price,referrer,fieldname1,fieldname2</b>', 'titan-zero-scheduling-enquiries-manager' ), 
                                array(
                                    'b' => array(),
                                ) 
                            ); ?></em>
	    			</td>
	    		</tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="tzsem-set-schcsvexclude"><?php  esc_html_e('Columns to leave out of the schedule CSV','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<input id="tzsem-set-schcsvexclude" name="schcsvexclude" type="text" value="<?php echo esc_attr(get_option('tz_sem_schcsvexclude',"")); ?>" /><br />
                        <em><?php echo wp_kses( 
                                                __( 'Enter field names comma separated, example: <b>paid,cancelled</b>', 'titan-zero-scheduling-enquiries-manager' ), 
                                                array(
                                                    'b' => array(),
                                                ) 
                                            ); ?></em>
	    			</td>
	    		</tr>
	    	</tbody>
	    </table>
	    <input type="submit" value="<?php esc_attr_e('Save changes','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" />
    </form>
</div>

<div class="tzsem-subpane">
	<h2><?php esc_html_e('Calendar display','titan-zero-scheduling-enquiries-manager'); ?></h2>
    <p><?php esc_html_e( 'In this area you can customize the data displayed in the "', 'titan-zero-scheduling-enquiries-manager' ); ?><strong><?php esc_html_e( 'Schedule Calendar View', 'titan-zero-scheduling-enquiries-manager' ); ?></strong><?php esc_html_e( '" of the dashboard accessible through the "', 'titan-zero-scheduling-enquiries-manager' ); ?><strong><?php esc_html_e( 'Schedule', 'titan-zero-scheduling-enquiries-manager' ); ?></strong><?php esc_html_e( '" button in the', 'titan-zero-scheduling-enquiries-manager' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page='.$this->menu_parameter ) ); ?>"><?php esc_html_e( 'calendars list', 'titan-zero-scheduling-enquiries-manager' ); ?></a>.</p>
	<p><?php esc_html_e( 'For', 'titan-zero-scheduling-enquiries-manager' ); ?> <strong><?php esc_html_e( 'help and more configuration options', 'titan-zero-scheduling-enquiries-manager' ); ?></strong> <?php esc_html_e( 'check "Customizing the schedule calendar contents and colors".', 'titan-zero-scheduling-enquiries-manager' ); ?>
	
    <form  method="post" action="" name="tzsemformconf6">
        <input name="nonce" type="hidden" value="<?php echo esc_attr($tzsem_nonce); ?>" />
        <input name="TZSEM_post_edition" type="hidden" value="1" />
        <input name="gotab" type="hidden" value="schedulecalarea" />
	    <table class="form-table">
            <tbody>
                <tr valign="top">
	    	 		<th colspan="2" style="border-top: 1px dotted black">
	    				<label><?php esc_html_e('What the calendar shows in the admin area','titan-zero-scheduling-enquiries-manager'); ?>:</label>
	    			</th>
                </tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="tzsem-set-schcaltitle_admin"><?php esc_html_e('Event title','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<input id="tzsem-set-schcaltitle_admin" name="schcaltitle_admin" type="text" value="<?php echo esc_attr(get_option('tz_sem_schcaltitle_admin',TZSEM_SCHCALTITLE_ADMIN)); ?>" /><br />
                        <em><?php esc_html_e( 'Check the list of tags available for the contents.', 'titan-zero-scheduling-enquiries-manager' ); ?></em>
                        <em><br /><?php esc_html_e( 'The following additional tags are available for the specific time listed:', 'titan-zero-scheduling-enquiries-manager' ); ?> <b><?php esc_html_e( '%app_service% - %app_date% - %app_slot% - %app_quantity% - %app_status%', 'titan-zero-scheduling-enquiries-manager' ); ?></b> </em>
	    			</td>
	    		</tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="tzsem-set-schcalcontent_admin"><?php esc_html_e('Event details','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<textarea cols="80" rows="3"   id="tzsem-set-schcalcontent_admin" name="schcalcontent_admin"><?php echo esc_textarea(get_option('tz_sem_schcalcontent_admin',TZSEM_SCHCALCONTENT_ADMIN)); ?></textarea><br />
                        <em><?php esc_html_e( 'Check the list of tags available for the contents.', 'titan-zero-scheduling-enquiries-manager' ); ?></em>
                        <em><br /><?php esc_html_e( 'The following additional tags are available for the specific time listed:', 'titan-zero-scheduling-enquiries-manager' ); ?> <b><?php esc_html_e( '%app_service% - %app_date% - %app_slot% - %app_quantity% - %app_status%', 'titan-zero-scheduling-enquiries-manager' ); ?></b> </em>
	    			</td>
	    		</tr>
                <tr valign="top">
	    	 		<th colspan="2" style="border-top: 1px dotted black">
	    				<label><?php esc_html_e('What the calendar shows on your website','titan-zero-scheduling-enquiries-manager'); ?>:</label>
	    			</th>
                </tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="tzsem-set-schcaltitle_public"><?php esc_html_e('Event title','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<input id="tzsem-set-schcaltitle_public" name="schcaltitle_public" type="text" value="<?php echo esc_attr(get_option('tz_sem_schcaltitle_public',TZSEM_SCHCALTITLE_PUBLIC)); ?>" /><br />
                        <em><?php esc_html_e( 'Check the list of tags available for the contents.', 'titan-zero-scheduling-enquiries-manager' ); ?></em>
                        <em><br /><?php esc_html_e( 'The following additional tags are available for the specific time listed:', 'titan-zero-scheduling-enquiries-manager' ); ?> <b><?php esc_html_e( '%app_service% - %app_date% - %app_slot% - %app_quantity% - %app_status%', 'titan-zero-scheduling-enquiries-manager' ); ?></b> </em>
	    			</td>
	    		</tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="tzsem-set-schcalcontent_public"><?php esc_html_e('Event details','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<textarea cols="80" rows="3"  id="tzsem-set-schcalcontent_public" name="schcalcontent_public"><?php echo esc_textarea(get_option('tz_sem_schcalcontent_public',TZSEM_SCHCALCONTENT_PUBLIC)); ?></textarea><br />
                        <em><?php esc_html_e( 'Check the list of tags available for the contents.', 'titan-zero-scheduling-enquiries-manager' ); ?></em>
                        <em><br /><?php esc_html_e( 'The following additional tags are available for the specific time listed:', 'titan-zero-scheduling-enquiries-manager' ); ?> <b><?php esc_html_e( '%app_service% - %app_date% - %app_slot% - %app_quantity% - %app_status%', 'titan-zero-scheduling-enquiries-manager' ); ?></b> </em>
	    			</td>
	    		</tr>
                <tr valign="top">
	    	 		<th colspan="2" style="border-top: 1px dotted black">
	    				<label><?php esc_html_e('Advanced','titan-zero-scheduling-enquiries-manager'); ?>:</label>
	    			</th>
                </tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="tz_sem_sch_admin_blockedt"><?php esc_html_e('Show blocked times in the admin calendar?','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<select id="tz_sem_sch_admin_blockedt" name="tz_sem_sch_admin_blockedt">
	    					<option value=""  <?php if (get_option('tz_sem_sch_admin_blockedt','') != "Yes") echo 'selected'; ?> ><?php esc_html_e( 'No', 'titan-zero-scheduling-enquiries-manager' ); ?></option>
                            <option value="Yes"  <?php if (get_option('tz_sem_sch_admin_blockedt','') == 'Yes') echo 'selected'; ?>  ><?php esc_html_e( 'Yes', 'titan-zero-scheduling-enquiries-manager' ); ?></option>
	    				</select>
	    			</td>
	    		</tr>
	    		<tr valign="top">
	    			<th scope="row">
	    				<label for="tzsem-set-tz_sem_schcalcontent_exclude"><?php esc_html_e('Hide this calendar from the schedule','titan-zero-scheduling-enquiries-manager'); ?></label>
	    			</th>
	    			<td>
	    				<input size="80"  id="tzsem-set-tz_sem_schcalcontent_exclude" name="tz_sem_schcalcontent_exclude" value="<?php echo esc_attr(get_option('tz_sem_schcalcontent_exclude','')); ?>" /><br />
                        <em><?php esc_html_e( 'Indicate the calendar ID to be excluded, ex:', 'titan-zero-scheduling-enquiries-manager' ); ?> <strong><?php esc_html_e( 'fieldname1', 'titan-zero-scheduling-enquiries-manager' ); ?></strong><?php esc_html_e( '. Comma separated for multiple IDs.', 'titan-zero-scheduling-enquiries-manager' ); ?></em>
	    			</td>
	    		</tr>
	    	</tbody>
	    </table>
	    <input type="submit" value="<?php esc_attr_e('Save changes','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" />
    </form>
</div>



</div>

</div>
</div>
