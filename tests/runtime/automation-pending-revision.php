<?php
/** Installed disposable WP/MariaDB worker guard fixture. No actual sends. */
if ( ! defined( 'ABSPATH' ) ) { exit(1); }
global $wpdb;
$mode=getenv('TZSEM_WORKER_MODE');
$id=(int)getenv('TZSEM_STATUS_ID');
$form=(int)getenv('TZSEM_STATUS_FORM');
$expected=(string)getenv('TZSEM_WORKER_REV');
$marker=(string)getenv('TZSEM_STATUS_MARKER');
$company=(int)TZSEM_Scoped_Store::company_id();
$table=$wpdb->prefix.TZSEM_Tables::BOOKINGS;
$confirmed=TZSEM_Smart_Task_Outbox::table();
$engine=new TZSEM_Scheduling_Plugin();
$row=$wpdb->get_row($wpdb->prepare('SELECT posted_data FROM %i WHERE id=%d AND formid=%d AND company_id=%d',$table,$id,$form,$company));
if (!is_object($row) || !is_string($row->posted_data)) { WP_CLI::error('Missing synthetic booking fixture'); }
$name=$wpdb->get_var($wpdb->prepare('SELECT form_name FROM %i WHERE id=%d AND company_id=%d',$wpdb->prefix.TZSEM_Tables::FORMS,$form,$company));
if (!is_string($name) || 0!==strpos($name,'TZSEM status authority synthetic ')) { WP_CLI::error('Not synthetic calendar'); }
if ('save_active'===$mode) {
    $option=TZSEM_Scoped_Store::option_name('tz_sem_addons_active_list',$company);
    $value=get_option($option,null);
    file_put_contents($marker.'.active',wp_json_encode(array('present'=>null!==$value,'value'=>$value)));
    exit;
}
if ('restore_active'===$mode) {
    $saved=json_decode((string)file_get_contents($marker.'.active'),true);
    $option=TZSEM_Scoped_Store::option_name('tz_sem_addons_active_list',$company);
    if (!is_array($saved) || !array_key_exists('present',$saved)) { WP_CLI::error('Missing fixture settings backup'); }
    if ($saved['present']) { update_option($option,$saved['value'],false); } else { delete_option($option); }
    exit;
}
if ('clean_timer'===$mode) {
    delete_option(TZSEM_Scoped_Store::option_name(TZSEM_Addon_Support::OPTION_PREFIX.'autocancel_form_'.$form,$company));
    exit;
}
if ('revision'===$mode) { echo 'WORKER_REV='.hash('sha256',$row->posted_data)."\n"; exit; }
if ('edit'===$mode) {
    $data=TZSEM_Stored_Data::decode_booking($row->posted_data);
    $data['worker_fixture_edit']='edited-after-scan';
    if (1!==$wpdb->update($table,array('posted_data'=>serialize($data)),array('id'=>$id,'formid'=>$form,'company_id'=>$company))) { WP_CLI::error('Edit refused'); }
    exit;
}
// Actual integrated owner-scoped enable. Test-only setup uses the exact option
// read by the production setting class; no stub or site-global fallback.
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-automation-settings.php';
if ('setting_on'===$mode || 'setting_off'===$mode || 'timer_extend'===$mode || 'timer_short'===$mode) {
    $enable='setting_off'!==$mode;
    update_option(TZSEM_Scoped_Store::option_name('tz_sem_addons_active_list',$company),$enable?array('tzsem-AutoCancelStatus'):array(),false);
    if ($enable!==TZSEM_Local_Automation_Settings::enabled('autocancel',$company)) { WP_CLI::error('Actual setting not observed'); }
    if ($enable) {
        $hours='timer_extend'===$mode?72:1;
        update_option(TZSEM_Scoped_Store::option_name(TZSEM_Addon_Support::OPTION_PREFIX.'autocancel_form_'.$form,$company),array('hours'=>$hours),false);
        if ($hours!==TZSEM_Local_Automation_Settings::hours('autocancel',$company,$form)) { WP_CLI::error('Actual scoped timer not observed'); }
        if ('setting_on'===$mode) {
            $old_time=wp_date('Y-m-d H:i:s',time()-2*HOUR_IN_SECONDS,wp_timezone());
            $wpdb->update($table,array('time'=>$old_time),array('id'=>$id,'company_id'=>$company));
        }
    }
    exit;
}
add_filter('pre_wp_mail',static function(){return true;},PHP_INT_MIN);
add_filter('pre_http_request',static function(){return new WP_Error('fixture_no_network');},PHP_INT_MIN);
$hooks=0;
add_action('tzsem_booking_status_persisted',static function($booking,$status)use($id,&$hooks){if((int)$booking===$id && 'Cancelled'===$status){++$hooks;}},10,2);
if ('capacity_hold'===$mode) {
    $lock=TZSEM_Capacity_Lock::acquire($wpdb,$form);
    if (false===$lock) { WP_CLI::error('Cannot acquire fixture capacity lock'); }
    file_put_contents($marker,'locked');
    usleep(2500000);
    TZSEM_Capacity_Lock::release($wpdb,$lock);
    exit;
}
if ('wait_cancel'===$mode) {
    add_filter('query',static function($sql)use($marker){
        if (false!==strpos($sql,'GET_LOCK(')) { file_put_contents($marker.'.waiting','waiting'); }
        return $sql;
    });
}
if ('hold'===$mode) {
    add_filter('query',static function($sql)use($table,$marker){
        if (0===strpos($sql,'UPDATE `'.$table.'` SET posted_data=')) { file_put_contents($marker,'locked');usleep(1500000); }
        return $sql;
    });
}
$r=$engine->cancel_pending_revision($id,$company,$expected);
echo 'WORKER_RESULT='.($r?'changed':'refused')."\n";
echo 'WORKER_HOOKS='.$hooks."\n";
