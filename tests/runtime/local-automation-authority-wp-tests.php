<?php
/** Mounted WP/MariaDB, synthetic company-scoped local automation settings and workers. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb, $tzsem_plugin;
wp_set_current_user( 1 );
$company = (int) TZSEM_Scoped_Store::company_id();
$other = 100000 + random_int( 1, 100000 );
$forms = $wpdb->prefix . TZSEM_Tables::FORMS;
$bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$tag = 'automation-' . bin2hex( random_bytes( 6 ) );
$source = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE company_id=%d ORDER BY id LIMIT 1', $forms, $company ), ARRAY_A );
if ( ! is_array( $source ) || ! is_object( $tzsem_plugin ) ) { throw new RuntimeException( 'fixture missing' ); }
unset( $source['id'] );
$forms_by_company = array();
$ids = array(); $options = array(); $count = 0; $mail = 0; $http = 0;
$check = static function ( $ok, $label ) use ( &$count ) {
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$count; echo "PASS {$label}\n";
};
$save = static function ( $key, $value ) use ( &$options ) {
    if ( ! array_key_exists( $key, $options ) ) { $options[$key] = get_option( $key, null ); }
    update_option( $key, $value, false );
};
$active = static function ( $c, $list ) use ( $save ) { $save( TZSEM_Scoped_Store::option_name( 'tz_sem_addons_active_list', $c ), $list ); };
$set_hours = static function ( $c, $form, $key ) use ( $save ) {
    $save( TZSEM_Scoped_Store::option_name( 'tzsem_addon_' . $key . '_form_' . $form, $c ), array( 'hours' => 2, 'subject' => 'Synthetic', 'body' => 'Synthetic' ) );
};
$mail_filter = static function () use ( &$mail ) { ++$mail; return true; };
$http_filter = static function () use ( &$http ) { ++$http; return new WP_Error( 'fixture_blocked', 'Synthetic; no HTTP' ); };
add_filter( 'pre_wp_mail', $mail_filter, PHP_INT_MAX );
add_filter( 'pre_http_request', $http_filter, PHP_INT_MAX );
$old_cron = get_option( 'cron', null );
$default = array( 'hours' => 2, 'subject' => 'Synthetic', 'body' => 'Synthetic' );
$seed = static function( $c, $form, $status ) use ( $wpdb, $bookings, $tag, &$ids ) {
    $posted = serialize( array( 'apps' => array( array( 'id' => 1, 'sid' => '0', 'service' => 'Synthetic', 'date' => gmdate( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ), 'slot' => '09:00/10:00', 'cancelled' => $status, 'quant' => 1 ) ) ) );
    $ok = $wpdb->insert( $bookings, array( 'formid' => $form, 'company_id' => $c, 'time' => wp_date( 'Y-m-d H:i:s', time() - 8 * HOUR_IN_SECONDS ), 'ipaddr' => '', 'notifyto' => $tag . '@example.test', 'posted_data' => $posted, 'data' => $tag, 'whoadded' => '1' ) );
    if ( 1 !== $ok ) { throw new RuntimeException( 'fixture booking' ); }
    $id = (int) $wpdb->insert_id; $ids[] = $id;
    return array( $id, $posted );
};
$status = static function( $id ) use ( $wpdb, $bookings ) {
    $data = TZSEM_Stored_Data::decode_booking( $wpdb->get_var( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $bookings, $id ) ) );
    return $data['apps'][0]['cancelled'] ?? null;
};
try {
    foreach ( array( $company, $other ) as $c ) {
        $row = $source; $row['company_id'] = $c; $row['form_name'] = $tag . '-' . $c;
        if ( 1 !== $wpdb->insert( $forms, $row ) ) { throw new RuntimeException( 'fixture calendar' ); }
        $f = (int) $wpdb->insert_id; $forms_by_company[$c] = $f;
        foreach ( array( 'reminder', 'followup', 'autocancel' ) as $key ) { $set_hours( $c, $f, $key ); }
    }
    $own_form = $forms_by_company[$company]; $foreign_form = $forms_by_company[$other];
    $active( $company, array( 'tzsem-Reminder' ) ); $active( $other, array( 'tzsem-FollowUp' ) );
    $check( TZSEM_Local_Automation_Settings::enabled( 'reminder', $company ) && ! TZSEM_Local_Automation_Settings::enabled( 'reminder', $other ) && ! TZSEM_Local_Automation_Settings::enabled( 'missed_call', $company ), 'active selection is exact-company and allowlisted' );
    $check( 2 === TZSEM_Local_Automation_Settings::hours( 'reminder', $company, $own_form ) && null === TZSEM_Local_Automation_Settings::hours( 'reminder', $company, $foreign_form ), 'read-only timing cannot cross calendar owner' );
    require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-automation-registry.php';
    ob_start(); TZSEM_Local_Automation_Registry::render( $company ); $html = ob_get_clean();
    $check( false !== strpos( $html, 'Saved selection' ) && false !== strpos( $html, esc_html( $tag . '-' . $company ) ) && false === strpos( $html, esc_html( $tag . '-' . $other ) ) && false === stripos( $html, 'missed-call' ) && false === strpos( $html, '<form' ), 'registry lists own local settings only, no provider or switch' );
    wp_set_current_user( 2 );
    ob_start(); TZSEM_Local_Automation_Registry::render( $company ); $staff_html = ob_get_clean();
    $check( '' === $staff_html, 'subscriber cannot read registry' );
    wp_set_current_user( 0 );
    list( $a, $a_data ) = $seed( $company, $own_form, '' );
    list( $b, $b_data ) = $seed( $other, $foreign_form, '' );
    $a_apps = TZSEM_Stored_Data::decode_booking( $a_data )['apps'];
    $b_apps = TZSEM_Stored_Data::decode_booking( $b_data )['apps'];
    $check( 1 === TZSEM_Timed_Notices::schedule_booking( array( 'itemnumber' => $a, 'formid' => $own_form, 'apps' => $a_apps ), 'reminder', TZSEM_Reminder::HOOK, 'start', -1, $default, $company ) && 0 === TZSEM_Timed_Notices::schedule_booking( array( 'itemnumber' => $b, 'formid' => $foreign_form, 'apps' => $b_apps ), 'reminder', TZSEM_Reminder::HOOK, 'start', -1, $default, $other ), 'scheduling honors actual booking company selection' );
    // Move real stored appointments to their legitimate due windows for direct legacy cron checks.
    $make_due=static function($id,$kind)use($wpdb,$bookings){
        $tz=wp_timezone();$point=(int)(floor(time()/60)*60)-60;
        $start='reminder'===$kind?$point+2*HOUR_IN_SECONDS:$point-2*HOUR_IN_SECONDS-60;$end=$start+60;
        $data=TZSEM_Stored_Data::decode_booking($wpdb->get_var($wpdb->prepare('SELECT posted_data FROM %i WHERE id=%d',$bookings,$id)));
        $date=wp_date('Y-m-d',$start,$tz);$data['apps'][0]['date']=$date;
        $data['apps'][0]['slot']=wp_date('H:i',$start,$tz).'/'.(wp_date('Y-m-d',$end,$tz)===$date?wp_date('H:i',$end,$tz):'24:00');
        $wpdb->update($bookings,array('posted_data'=>serialize($data)),array('id'=>$id));
    };
    $make_due($a,'reminder');$make_due($b,'followup');
    $check( TZSEM_Timed_Notices::deliver( 'reminder', $a, 0, array( '' ), $default, $company ) && ! TZSEM_Timed_Notices::deliver( 'reminder', $b, 0, array( '' ), $default, $other ) && 1 === $mail, 'queued reminder allowed only for enabled company' );
    $active( $company, array() );
    $check( ! TZSEM_Timed_Notices::deliver( 'reminder', $a, 0, array( '' ), $default, $company ) && 1 === $mail, 'disable after scheduling suppresses queued mail' );
    $check( TZSEM_Timed_Notices::deliver( 'followup', $b, 0, array( '' ), $default, $other ) && ! TZSEM_Timed_Notices::deliver( 'followup', $a, 0, array( '' ), $default, $company ) && 2 === $mail, 'followup respects independently enabled company' );
    list( $c, $c_data ) = $seed( $company, $own_form, 'Pending' );
    list( $d, $d_data ) = $seed( $other, $foreign_form, 'Pending' );
    $active( $company, array( 'tzsem-AutoCancelStatus' ) );
    $active( $other, array() );
    // The installed worker iterates all company calendars. Restrict this shared CI
    // fixture to its own synthetic calendars so a previous test's data is untouched.
    $restricted = false;
    $form_query = static function ( $sql ) use ( $forms, $own_form, $foreign_form, &$restricted ) {
        $prefix = "SELECT id, company_id FROM `{$forms}` WHERE company_id > 0";
        if ( $sql === $prefix ) { $restricted = true; return $prefix . " AND id IN (" . $own_form . "," . $foreign_form . ")"; }
        return $sql;
    };
    add_filter( 'query', $form_query );
    try { $cancelled = $GLOBALS['tzsem_addons_objs_list']['tzsem-AutoCancelStatus']->run_auto_cancel(); }
    finally { remove_filter( 'query', $form_query ); }
    $check( $restricted && 1 === $cancelled && 'Cancelled' === $status( $c ) && 'Pending' === $status( $d ), 'auto-cancel honors actual company enablement and canonical mutation' );
    $check( 1 === (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',TZSEM_Smart_Task_Outbox::table(),$company,'booking:cancelled:'.$c.':local-status')) && 0 === (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE company_id=%d AND task_key=%s',TZSEM_Smart_Task_Outbox::table(),$other,'booking:cancelled:'.$d.':local-status')), 'auto-cancel counts one committed local receipt; foreign Off has none' );
    list( $e, $e_data ) = $seed( $company, $own_form, 'Pending' );
    $approved = TZSEM_Stored_Data::decode_booking( $e_data ); $approved['apps'][0]['cancelled'] = '';
    $wpdb->update( $bookings, array( 'posted_data' => serialize( $approved ) ), array( 'id' => $e, 'company_id' => $company ) );
    $check( ! $tzsem_plugin->cancel_pending_revision( $e, $company, hash( 'sha256', $e_data ) ) && '' === $status( $e ), 'stale pre-approval cron revision cannot cancel confirmed booking' );
    list( $g, $g_data ) = $seed( $company, $own_form, 'Pending' );
    $active( $company, array() );
    $check( ! $tzsem_plugin->cancel_pending_revision( $g, $company, hash( 'sha256', $g_data ) ) && 'Pending' === $status( $g ), 'under-lock current Off prevents cancellation' );
    $check( 0 === $http, 'no external HTTP attempts' );
} finally {
    wp_set_current_user( 1 );
    remove_filter( 'pre_wp_mail', $mail_filter, PHP_INT_MAX );
    remove_filter( 'pre_http_request', $http_filter, PHP_INT_MAX );
    foreach ( $ids as $id ) {
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE task_key LIKE %s', TZSEM_Smart_Task_Outbox::table(), $wpdb->esc_like( 'booking:reminder:' . $id . ':' ) . '%' ) );
        $wpdb->delete( TZSEM_Smart_Task_Outbox::table(), array('company_id'=>$company,'task_key'=>'booking:cancelled:'.$id.':local-status') );
        $wpdb->delete( $bookings, array( 'id' => $id, 'data' => $tag ) );
        TZSEM_Timed_Notice_Attempt::forget_deleted_booking($id);
    }
    foreach ( $forms_by_company as $c => $f ) { $wpdb->delete( $forms, array( 'id' => $f, 'company_id' => $c ) ); }
    foreach ( $options as $k => $v ) { if ( null === $v ) { delete_option( $k ); } else { update_option( $k, $v, false ); } }
    if ( null === $old_cron ) { delete_option( 'cron' ); } else { update_option( 'cron', $old_cron, false ); }
}
echo "Summary (local-automation-authority-wp): {$count} passed, 0 failed\n";
