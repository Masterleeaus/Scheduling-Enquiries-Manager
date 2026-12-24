<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-admin-int-list.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/includes/class-tzsem-request-scalar.php';

if ( ! is_admin() || ! is_user_logged_in() ) {
    wp_die( esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}


require_once dirname( __FILE__ ) . '/includes/class-tzsem-access-list.php';
require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';
require_once __DIR__ . '/includes/class-tzsem-form-list-input.php';
require_once __DIR__ . '/includes/class-tzsem-calendar-write-result.php';

$tzsem_current_user_access = current_user_can('tz_sem_access');
// The plugin capability does not grant access to another company's calendars.
$tzsem_list_company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
if ( $tzsem_list_company <= 0 ) {
    wp_die( esc_html__( 'An active company is required to manage booking calendars.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}
// Calendar mutations must be submitted by POST. Reject legacy GET action URLs even
// when a valid nonce is present: GET requests are safe/read-only by contract.
foreach ( array( 'a', 'u', 'd', 'c' ) as $tzsem_list_mutation_key ) {
    if ( array_key_exists( $tzsem_list_mutation_key, $_GET ) ) {
        wp_die( esc_html__( 'Use the calendar action buttons to make changes.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
    }
}
$tzsem_list_method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
// Calendar actions are POST-only: verify the list nonce before any POST field is read.
if ( 'POST' === $tzsem_list_method && ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_list' ) ) {
    wp_die( esc_html__( 'You cannot modify these calendars.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}
$tzsem_list_payload = 'POST' === $tzsem_list_method ? $_POST : array();
// All mutations must be bound to this company and use validated identifiers.
$tzsem_list_action = TZSEM_Form_List_Input::validate( $tzsem_list_payload );
if ( is_wp_error( $tzsem_list_action ) ) {
    wp_die( esc_html__( 'Invalid calendar action parameters.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
}
if ( '' !== $tzsem_list_action['operation'] && ( ! $tzsem_current_user_access || ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_list' ) ) ) {
    wp_die( esc_html__( 'You cannot modify these calendars.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}

global $wpdb, $tzsem_addons_active_list, $tzsem_addons_objs_list;

$tzsem_message = "";
$tzsem_list_redirect = '';


if ( 'a' === $tzsem_list_action['operation'] )
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_list' ) ) { $this->nonce_failed(); }
    define('TZSEM_BOOK_DEFAULT_fp_from_email', get_the_author_meta('user_email', get_current_user_id()) );
    define('TZSEM_BOOK_DEFAULT_fp_destination_emails', TZSEM_Settings_Extras::default_notify_email( TZSEM_BOOK_DEFAULT_fp_from_email ));

    $tzsem_list_inserted = $wpdb->insert( $wpdb->prefix.TZSEM_Tables::FORMS, array(
                                      'company_id' => $tzsem_list_company,
                                      'form_name' => $tzsem_list_action['name'],

                                      'form_structure' => TZSEM_BOOK_DEFAULT_form_structure,

                                      'fp_from_email' => $this->get_option('fp_from_email', TZSEM_BOOK_DEFAULT_fp_from_email),
                                      'fp_destination_emails' => TZSEM_BOOK_DEFAULT_fp_destination_emails, // New calendars take the default alert recipients, not the current calendar's.
                                      'fp_subject' => $this->get_option('fp_subject', TZSEM_BOOK_DEFAULT_fp_subject),
                                      'fp_inc_additional_info' => $this->get_option('fp_inc_additional_info', TZSEM_BOOK_DEFAULT_fp_inc_additional_info),
                                      'fp_return_page' => TZSEM_Settings_Extras::default_return_page( TZSEM_BOOK_DEFAULT_fp_return_page ),
                                      'fp_message' => $this->get_option('fp_message', TZSEM_BOOK_DEFAULT_fp_message),
                                      'fp_emailformat' => $this->get_option('fp_emailformat', TZSEM_BOOK_DEFAULT_email_format),

                                      'cu_enable_copy_to_user' => TZSEM_Settings_Extras::default_customer_confirm( TZSEM_BOOK_DEFAULT_cu_enable_copy_to_user ),
                                      'cu_user_email_field' => $this->get_option('cu_user_email_field', TZSEM_BOOK_DEFAULT_cu_user_email_field),
                                      'cu_subject' => $this->get_option('cu_subject', TZSEM_BOOK_DEFAULT_cu_subject),
                                      'cu_message' => $this->get_option('cu_message', TZSEM_BOOK_DEFAULT_cu_message),
                                      'cu_emailformat' => $this->get_option('cu_emailformat', TZSEM_BOOK_DEFAULT_email_format),

                                      'vs_text_is_required' => $this->get_option('vs_text_is_required', TZSEM_BOOK_DEFAULT_vs_text_is_required),
                                      'vs_text_maxapp' => $this->get_option('vs_text_maxapp', TZSEM_BOOK_DEFAULT_vs_text_maxapp),
                                      'vs_text_is_email' => $this->get_option('vs_text_is_email', TZSEM_BOOK_DEFAULT_vs_text_is_email),
                                      'vs_text_datemmddyyyy' => $this->get_option('vs_text_datemmddyyyy', TZSEM_BOOK_DEFAULT_vs_text_datemmddyyyy),
                                      'vs_text_dateddmmyyyy' => $this->get_option('vs_text_dateddmmyyyy', TZSEM_BOOK_DEFAULT_vs_text_dateddmmyyyy),
                                      'vs_text_number' => $this->get_option('vs_text_number', TZSEM_BOOK_DEFAULT_vs_text_number),
                                      'vs_text_digits' => $this->get_option('vs_text_digits', TZSEM_BOOK_DEFAULT_vs_text_digits),
                                      'vs_text_max' => $this->get_option('vs_text_max', TZSEM_BOOK_DEFAULT_vs_text_max),
                                      'vs_text_min' => $this->get_option('vs_text_min', TZSEM_BOOK_DEFAULT_vs_text_min),

                                      'cv_enable_captcha' => $this->get_option('cv_enable_captcha', TZSEM_BOOK_DEFAULT_cv_enable_captcha),
                                      'cv_width' => $this->get_option('cv_width', TZSEM_BOOK_DEFAULT_cv_width),
                                      'cv_height' => $this->get_option('cv_height', TZSEM_BOOK_DEFAULT_cv_height),
                                      'cv_chars' => $this->get_option('cv_chars', TZSEM_BOOK_DEFAULT_cv_chars),
                                      'cv_font' => $this->get_option('cv_font', TZSEM_BOOK_DEFAULT_cv_font),
                                      'cv_min_font_size' => $this->get_option('cv_min_font_size', TZSEM_BOOK_DEFAULT_cv_min_font_size),
                                      'cv_max_font_size' => $this->get_option('cv_max_font_size', TZSEM_BOOK_DEFAULT_cv_max_font_size),
                                      'cv_noise' => $this->get_option('cv_noise', TZSEM_BOOK_DEFAULT_cv_noise),
                                      'cv_noise_length' => $this->get_option('cv_noise_length', TZSEM_BOOK_DEFAULT_cv_noise_length),
                                      'cv_background' => $this->get_option('cv_background', TZSEM_BOOK_DEFAULT_cv_background),
                                      'cv_border' => $this->get_option('cv_border', TZSEM_BOOK_DEFAULT_cv_border),
                                      'cv_text_enter_valid_captcha' => $this->get_option('cv_text_enter_valid_captcha', TZSEM_BOOK_DEFAULT_cv_text_enter_valid_captcha)
                                     )
                      );

    if ( ! TZSEM_Calendar_Write_Result::inserted( $tzsem_list_inserted, $wpdb->insert_id, $wpdb->last_error ) ) {
        wp_die( esc_html__( 'Calendar creation failed. No calendar was confirmed.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 500 ) );
    }
    $tzsem_list_redirect = '?page=tzsem&cal=' . absint( $wpdb->insert_id );
}
else if ( 'u' === $tzsem_list_action['operation'] )
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_list' ) ) { $this->nonce_failed(); }
    $tzsem_list_updated = $wpdb->query( $wpdb->prepare('UPDATE %i SET form_name=%s WHERE id=%d AND company_id=%d', $wpdb->prefix.TZSEM_Tables::FORMS, $tzsem_list_action['name'], $tzsem_list_action['id'], $tzsem_list_company ) );
    $tzsem_list_verified = $wpdb->get_var( $wpdb->prepare( 'SELECT form_name FROM %i WHERE id=%d AND company_id=%d', $wpdb->prefix . TZSEM_Tables::FORMS, $tzsem_list_action['id'], $tzsem_list_company ) );
    if ( ! TZSEM_Calendar_Write_Result::updated( $tzsem_list_updated, $tzsem_list_verified, $tzsem_list_action['name'], $wpdb->last_error ) ) {
        wp_die( esc_html__( 'Calendar rename was not verified.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 500 ) );
    }
    $tzsem_message = __( 'Item updated', 'titan-zero-scheduling-enquiries-manager' );
}
else if ( 'd' === $tzsem_list_action['operation'] )
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_list' ) ) { $this->nonce_failed(); }
    $tzsem_list_deleted = $wpdb->query( $wpdb->prepare('DELETE FROM %i WHERE id=%d AND company_id=%d', $wpdb->prefix.TZSEM_Tables::FORMS, $tzsem_list_action['id'], $tzsem_list_company ) );
    if ( ! TZSEM_Calendar_Write_Result::deleted( $tzsem_list_deleted, $wpdb->last_error ) ) {
        wp_die( esc_html__( 'Calendar deletion failed or the calendar no longer exists.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 500 ) );
    }
    $tzsem_message = __( 'Item deleted', 'titan-zero-scheduling-enquiries-manager' );
} else if ( 'c' === $tzsem_list_action['operation'] )
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_list' ) ) { $this->nonce_failed(); }
    $tzsem_myrows = $wpdb->get_row( $wpdb->prepare("SELECT * FROM %i WHERE id=%d AND company_id=%d", $wpdb->prefix.TZSEM_Tables::FORMS, $tzsem_list_action['id'], $tzsem_list_company ) , ARRAY_A); 
    // The clone belongs to the current company, never to the company of the row it copies.
    if ( is_array( $tzsem_myrows ) && $tzsem_list_company > 0 ) {
        unset($tzsem_myrows["id"]);
        $tzsem_myrows["company_id"] = $tzsem_list_company;
        $tzsem_myrows["form_name"] = 'Cloned: '.$tzsem_myrows["form_name"];
        $tzsem_list_cloned = $wpdb->insert( $wpdb->prefix . TZSEM_Tables::FORMS, $tzsem_myrows );
        if ( ! TZSEM_Calendar_Write_Result::inserted( $tzsem_list_cloned, $wpdb->insert_id, $wpdb->last_error ) ) {
            wp_die( esc_html__( 'Calendar duplication failed.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 500 ) );
        }
    } else {
        wp_die( esc_html__( 'The selected calendar could not be found in this business.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 404 ) );
    }
    $tzsem_message = __( 'Item duplicated/cloned', 'titan-zero-scheduling-enquiries-manager' );
}

// Post/Redirect/Get prevents browser refreshes from repeating a mutation.
if ( '' !== $tzsem_list_action['operation'] ) {
    $tzsem_list_destination = 'admin.php?page=' . rawurlencode( $this->menu_parameter );
    if ( 'a' === $tzsem_list_action['operation'] && (int) $wpdb->insert_id > 0 ) {
        $tzsem_list_destination .= '&cal=' . (int) $wpdb->insert_id;
        // The quick wizard posts the same validated creation form, with the same nonce.
        if ( current_user_can( 'manage_options' ) && '1' === tzsem_request_text( 'post', 'tzsem_return_setup' ) ) {
            $tzsem_list_destination = 'admin.php?page=tzsem-setup&step=quick-launch';
        }
    }
    wp_safe_redirect( admin_url( $tzsem_list_destination ) );
    exit;
}

// Success notices are never inferred from an untrusted query parameter.

if ($tzsem_message) echo "<div id='setting-error-settings_updated' class='updated'><h2>".esc_html($tzsem_message)."</h2></div>";

$tzsem_nonce = wp_create_nonce( 'tz_sem_actions_list' );

// Page assets (review R2). Enqueued here because this template renders after admin_enqueue_scripts.
wp_register_style( 'tzsem-admin-list-inline', false, array(), '2.0.1' );
wp_enqueue_style( 'tzsem-admin-list-inline' );
wp_add_inline_style( 'tzsem-admin-list-inline', 'input.button.tzsem-cal-row-btn{margin-bottom:5px;}' );
wp_enqueue_script( 'tzsem-admin-list', plugins_url( 'js/inline/admina-list.js', __FILE__ ), array(), '2.0.1', true );
wp_localize_script( 'tzsem-admin-list', 'tzsemListData', array(
    'page'     => $this->menu_parameter,
    'nonce'    => $tzsem_nonce,
    'redirect' => $tzsem_list_redirect,
) );

?>
<div class="wrap tzsem-admin-page tzsem-page tzsem-page-calendars">
<h1><?php echo esc_html($this->plugin_name); ?></h1>


<?php if ($tzsem_current_user_access) { ?>
 <div class="tzsem-section-container">
	<div class="tzsem-section">
		<label><?php esc_html_e('New Calendar','titan-zero-scheduling-enquiries-manager'); ?></label>&nbsp;&nbsp;&nbsp;
		<input type="text" name="tz_sem_itemname" id="tz_sem_itemname" placeholder=" - Calendar Name - " class="tzsem-new-calendar" />
		<input type="button" class="button-primary" value="<?php echo esc_attr__( 'Add New', 'titan-zero-scheduling-enquiries-manager' ); ?>" data-tzsem-action="tz_sem_addItem" />
	</div>
</div>
<?php } ?>

<h2><?php esc_html_e('Calendars List','titan-zero-scheduling-enquiries-manager'); ?></h2>

<div class="tzsem-section-container">
	<div class="tzsem-section">

  <table cellspacing="10" cellpadding="6" class="tzsem-calendars-list">
   <tr>
    <th align="left"><?php esc_html_e('ID','titan-zero-scheduling-enquiries-manager'); ?></th><th align="left"><?php esc_html_e('Form Name','titan-zero-scheduling-enquiries-manager'); ?></th><th align="left">&nbsp; &nbsp; <?php esc_html_e('Options','titan-zero-scheduling-enquiries-manager'); ?></th><th align="left"><?php esc_html_e('Shortcode for Pages and Posts','titan-zero-scheduling-enquiries-manager'); ?></th>
   </tr>
<?php

  $current_user = wp_get_current_user();
  $tzsem_myrows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE company_id = %d', $wpdb->prefix . TZSEM_Tables::FORMS, $tzsem_list_company ) ); 
  if ( ! is_array( $tzsem_myrows ) || ! empty( $wpdb->last_error ) ) {
      wp_die( esc_html__( 'Unable to load calendars.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 500 ) );
  }
  foreach ( $tzsem_myrows as $tzsem_item )
  {
   $tzsem_options = TZSEM_Access_List::decode($tzsem_item->tz_sem_user_access);

   if ( (int) $tzsem_item->company_id === $tzsem_list_company && ( $tzsem_current_user_access || in_array( (int) $current_user->ID, $tzsem_options, true ) ) )
   {
?>
   <tr>
    <td nowrap class="firstcol"><?php echo intval($tzsem_item->id); ?></td>
    <td nowrap><input type="text" name="calname_<?php echo intval($tzsem_item->id); ?>" id="calname_<?php echo intval($tzsem_item->id); ?>" value="<?php echo esc_attr($tzsem_item->form_name); ?>" /></td>

    <td>
<?php if ($tzsem_current_user_access) { ?>
                             <input class="tzsem-cal-row-btn button" type="button" name="calupdate_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Rename','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_updateItem" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
<?php } ?>
<?php if ($tzsem_current_user_access || (isset($tzsem_item->tz_sem_user_access_settings) && $tzsem_item->tz_sem_user_access_settings == 'true')) { ?>
                             <input class="tzsem-cal-row-btn button-primary button" type="button" name="calmanage_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Edit','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_manageSettings" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
<?php } ?>
<?php if ($tzsem_current_user_access) { ?>
                             <input class="tzsem-cal-row-btn button-primary button" type="button" name="calpublish_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Publish','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_publish" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
<?php } ?>
                             <input class="tzsem-cal-row-btn button-primary2 button" type="button" name="calmessages_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Booking Orders','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_viewMessages" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
                             <input class="tzsem-cal-row-btn button-primary2 button" type="button" name="calschedule_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Schedule','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_viewSchedule" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
                             <input class="tzsem-cal-row-btn button-primary3 button" type="button" name="caladdbk_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Add Booking','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_addbk" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
                             <input class="tzsem-cal-row-btn button-primary3 button" type="button" name="calblocktimes_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Block Times','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_blocktimes" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
                             <input class="tzsem-cal-row-btn button" type="button" name="calreport_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Stats','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_viewReport" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
<?php if ($tzsem_current_user_access) { ?>
                             <input class="tzsem-cal-row-btn button" type="button" name="calclone_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Clone','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_cloneItem" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
                             <input class="tzsem-cal-row-btn button" type="button" name="caldelete_<?php echo intval($tzsem_item->id); ?>" value="<?php esc_html_e('Delete','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="tz_sem_deleteItem" data-tzsem-id="<?php echo intval($tzsem_item->id); ?>" />
<?php } ?>
    </td>
    <td class="lastcol"><nobr>[<?php echo esc_html($this->shorttag); ?> id="<?php echo intval($tzsem_item->id); ?>"]<nobr></td>
   </tr>
<?php
    }
   }
?>

  </table>

     <div class="clearer"></div>

	</div>
</div>




<div id="normal-sortables" class="meta-box-sortables">

<?php if ($tzsem_current_user_access) { ?>


<?php
	if( count( $tzsem_addons_active_list ) )
	{
		foreach( $tzsem_addons_active_list as $tzsem_addon_id ) if( isset( $tzsem_addons_objs_list[ $tzsem_addon_id ] ) ) 
        {
            // Add-on settings are shown on the Add-ons page.
        }
	}
?>



<?php } ?>

</div>


[<a href="<?php echo esc_url('mailto:support@titanzero.io'); ?>"><?php esc_html_e('Free Support','titan-zero-scheduling-enquiries-manager'); ?></a>] | [<a href="<?php echo esc_url('mailto:support@titanzero.io'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Help','titan-zero-scheduling-enquiries-manager'); ?></a>]
</form>
</div>