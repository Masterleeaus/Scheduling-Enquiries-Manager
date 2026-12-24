<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-publish-wizzard.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.

  if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

  if ( !is_admin() || !current_user_can('tz_sem_access') ) {echo esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' );exit;}

  $tzsem_nonce = wp_create_nonce( 'tz_sem_actions_pwizard' );
  wp_enqueue_script( 'tzsem-adminb-publish-wizard', plugins_url( 'js/inline/adminb-publish-wizard.js', __FILE__ ), array(), '2.0.1', true );

?>
<div class="tzsem-pwizard">

<h1><?php esc_html_e('Publish Scheduling & Enquiries Manager Form','titan-zero-scheduling-enquiries-manager'); ?></h1>



<div class="tzsem-buttons-container">
	<a href="<?php echo esc_url(admin_url('admin.php?page='.$this->menu_parameter));?>" class="tzsem-return-link">&larr;<?php esc_html_e('Return to the calendars list','titan-zero-scheduling-enquiries-manager'); ?></a>
	<div class="clear"></div>
</div>

<form method="post" action="?page=tzsem&pwizard=1" name="regForm" id="regForm">
 <input name="tz_sem_do_action_loaded" type="hidden" value="wizard" />
 <input name="anonce" type="hidden" value="<?php echo esc_attr($tzsem_nonce); ?>" />


<?php

if ($this->get_param('tz_sem_do_action_loaded') == 'wizard') {
?>
<div class="tzsem-section-container">
	<div class="tzsem-section tzsem-section-active" data-step="1">
        <h1><?php esc_html_e('Great! Form successfully published','titan-zero-scheduling-enquiries-manager'); ?></h1>
        <p class="tzsemmvcontainer"><?php esc_html_e('The booking form was placed into the page','titan-zero-scheduling-enquiries-manager'); ?> <a href="<?php echo esc_url($this->postURL); ?>"><?php echo esc_html($this->postURL); ?></a>.</p>
        <p class="tzsemmvcontainer"><?php esc_html_e('Now you can:','titan-zero-scheduling-enquiries-manager'); ?></p>
        <div style="clear:both"></div>
        <button class="button button-primary tzsemmvcontainer" type="button" id="nextBtn" data-tzsem-open="<?php echo esc_url($this->postURL); ?>"><?php esc_html_e('View the Published Booking Form','titan-zero-scheduling-enquiries-manager'); ?></button>
        <div style="clear:both"></div>
        <p class="tzsemmvcontainer">* <?php esc_html_e('Note: If the calendar was published in a new page or post it will be a \'draft\', you have to publish the page/post in the future if needed.','titan-zero-scheduling-enquiries-manager'); ?></p>
        <div style="clear:both"></div>
        <button class="button button-primary tzsemmvcontainer" type="button" id="nextBtn" data-tzsem-open="<?php echo esc_attr('?page=tzsem&cal=' . intval($this->item)); ?>"><?php esc_html_e('Edit the booking form settings and calendar availability','titan-zero-scheduling-enquiries-manager'); ?></button>
        <div style="clear:both"></div>
    </div>
</div>
<div style="clear:both"></div>
<?php
} else {
?>

<div class="tzsem-section-container">
	<div class="tzsem-section tzsem-section-active" data-step="1">
		<table class="form-table">
            <tbody>
				<tr valign="top">
					<th><label><?php esc_html_e('Select calendar','titan-zero-scheduling-enquiries-manager'); ?></label></th>
					<td>
                    <select id="tz_sem_hour_id" name="tz_sem_hour_id">
<?php
  // Never display calendars from another Workspace company in the publishing wizard.
  require_once __DIR__ . '/includes/class-tzsem-scoped-store.php';
  $tzsem_wizard_company = TZSEM_Scoped_Store::company_id();
  $tzsem_myrows = $tzsem_wizard_company > 0 ? $wpdb->get_results( $wpdb->prepare(
      'SELECT id, form_name FROM %i WHERE company_id=%d ORDER BY form_name',
      $wpdb->prefix . TZSEM_Tables::FORMS,
      $tzsem_wizard_company
  ) ) : array();
  foreach ( (array) $tzsem_myrows as $tzsem_item ) {
      if ( ! $this->check_current_user_access( (int) $tzsem_item->id ) ) { continue; }
      echo '<option value="'.esc_attr($tzsem_item->id).'"'.($tzsem_item->id==$this->item?' selected':'').'>'.esc_html($tzsem_item->form_name).'</option>';
  }
?>
            </select>
                    </td>
                </tr>
                <tr valign="top">
                    <th><label><?php esc_html_e('Where to publish it?','titan-zero-scheduling-enquiries-manager'); ?></label></th>
					<td>
                        <select name="whereto">
                          <option value="0"><?php esc_html_e('Into a new page','titan-zero-scheduling-enquiries-manager'); ?></option>
                          <option value="1"><?php esc_html_e('Into a new post','titan-zero-scheduling-enquiries-manager'); ?></option>
                          <option value="2"><?php esc_html_e('Into an existent page','titan-zero-scheduling-enquiries-manager'); ?></option>
                          <option value="3"><?php esc_html_e('Into an existent post','titan-zero-scheduling-enquiries-manager'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr valign="top" id="posttitle">
                    <th><label><?php esc_html_e('Page/Post Title','titan-zero-scheduling-enquiries-manager'); ?></label></th>
					<td>
                        <input type="text" name="posttitle" value="<?php echo esc_attr__( 'Booking Form', 'titan-zero-scheduling-enquiries-manager' ); ?>" />
                    </td>
                </tr>
                <tr valign="top"  id="ppage" style="display:none">
                    <th valign="top"></th>
					<td valign="top">

                       <h3 style="background:#cccccc; padding:5px;"><?php esc_html_e('Classic way? Just copy and paste the following shortcode into the page/post:','titan-zero-scheduling-enquiries-manager'); ?></h3>

                       <div style="border: 1px dotted black; background-color: #FFFACD ;padding:15px; font-weight: bold; margin:10px;">
                         [<?php echo esc_html($this->shorttag); ?> id="<?php echo intval($this->item); ?>"]
                       </div>


                       <br />
                       <h3 style="background:#cccccc; padding:5px;"><?php esc_html_e('Using New WordPress Editor (Gutenberg)?','titan-zero-scheduling-enquiries-manager'); ?> </h3>

                       <img src="<?php echo esc_url(plugins_url('/controllers/help/gutemberg.png', __FILE__)); ?>">

                       <br />
                       <h3 style="background:#cccccc; padding:5px;"><?php esc_html_e('Using classic WordPress editor or other editors?','titan-zero-scheduling-enquiries-manager'); ?></h3>

                        <?php esc_html_e('You can also publish the form in a post/page, use the dedicated icon','titan-zero-scheduling-enquiries-manager'); ?> <?php echo '<img hspace="5" src="'.esc_url(plugins_url('/images/tz_sem_form.gif', __FILE__)).'" alt="'.esc_attr(__('Insert Scheduling & Enquiries Manager','titan-zero-scheduling-enquiries-manager')).'" />';     ?>
                        <?php esc_html_e('which has been added to your Upload/Insert Menu, just below the title of your Post/Page', 'titan-zero-scheduling-enquiries-manager'); ?>

                    </td>
                </tr>
            </tbody>
       </table>
       <hr size="1" />
       <div class="tzsem-buttons-container">
			<input type="submit" id="subbtnnow" value="<?php esc_html_e('Publish Calendar','titan-zero-scheduling-enquiries-manager'); ?>" class="button button-primary" style="float:right;margin-right:10px"  />
			<div class="clear"></div>
		</div>
</form>
</div>
</div>
<?php } ?>




<div id="metabox_basic_settings" class="postbox" >
  <h3 class='hndle' style="padding:5px;"><span><?php esc_html_e('Note','titan-zero-scheduling-enquiries-manager'); ?></span></h3>
  <div class="inside">
   <?php esc_html_e('You can also publish the form in a post/page, use the dedicated icon','titan-zero-scheduling-enquiries-manager'); ?> <?php echo '<img hspace="5" src="'.esc_url(plugins_url('/images/tz_sem_form.gif', __FILE__)).'" alt="'.esc_attr(__('Insert Scheduling & Enquiries Manager','titan-zero-scheduling-enquiries-manager')).'" />';     ?>
   <?php esc_html_e('which has been added to your Upload/Insert Menu, just below the title of your Post/Page or under the "+" icon if using the Gutenberg editor.','titan-zero-scheduling-enquiries-manager'); ?>
   <br /><br />
  </div>
</div>
</div>
