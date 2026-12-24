<?php
/** Mounted WordPress local urgency, legacy throttling and no real egress. */
global $wpdb;
$company = (int) TZSEM_Scoped_Store::company_id();
$tag = substr( md5( uniqid( '', true ) ), 0, 12 );
$opt = TZSEM_Enquiry_Triage::ALERT_OPTION;
$admin_opt = TZSEM_Enquiry_Triage::ALERT_ADMIN_OPTION;
$prior_user = get_current_user_id(); $prior_post = $_POST; $prior_request = $_REQUEST; $prior_method = $_SERVER['REQUEST_METHOD'] ?? null;
$last = 'tz_sem_urgent_alert_last_' . $company;
$rate = 'urgent-enquiry-alert|' . $company;
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-rate-limit.php';
$rate_name = TZSEM_Rate_Limit::option_name( $rate );
$previous = array( $opt => get_option( $opt, null ), $admin_opt => get_option( $admin_opt, null ), $last => get_option( $last, null ), $rate_name => get_option( $rate_name, null ) );
$ids = array();
$calls = 0;
$http = 0;
$mail_valid = true;
$mode = 'accepted';
$failures = 0;
$check = static function ( $label, $ok ) use ( &$failures ) {
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
    if ( ! $ok ) { ++$failures; }
};
$guard = static function () use ( &$http ) { ++$http; return new WP_Error( 'fixture_no_network' ); };
$mail = static function ( $result, $args ) use ( &$calls, &$mail_valid, &$mode, $tag ) {
    ++$calls;
    $mail_valid = $mail_valid && false === strpos( $args['message'], $tag ) && false === strpos( $args['message'], '@example.test' );
    if ( 'unknown' === $mode ) { throw new RuntimeException( 'Synthetic mail handoff uncertainty' ); }
    return 'accepted' === $mode;
};
add_filter( 'pre_http_request', $guard, PHP_INT_MAX );
add_filter( 'pre_wp_mail', $mail, PHP_INT_MAX, 2 );
$send = static function ( $urgent ) use ( $company, $tag, &$ids ) {
    $n = count( $ids );
    $id = TZSEM_Lead_Intake::receive( array( 'company_id' => $company, 'name' => 'Fixture ' . $tag . $n, 'email' => 'test-' . $tag . $n . '@example.test', 'enquiry' => ( $urgent ? 'This is urgent, the pipe has burst. ' : 'What are your opening hours? ' ) . $tag . $n ) );
    $ids[] = $id;
    $map = TZSEM_Enquiry_Triage::map_for_company( $company, array( $id ) );
    return $id > 0 && isset( $map[ $id ] ) && ( $urgent ? 'urgent' : 'normal' ) === $map[ $id ]->urgency;
};
$reset = static function () use ( $last, $rate ) { delete_option( $last ); TZSEM_Rate_Limit::release( $rate ); };
// Establish the real local administrator control, not a forged legacy scalar or marker.
$confirm = static function () {
    wp_set_current_user(1); $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array(TZSEM_Enquiry_Triage::SETTING_NONCE_FIELD=>wp_create_nonce(TZSEM_Enquiry_Triage::SETTING_NONCE),'urgent_alert'=>'1'); $_REQUEST=$_POST;
    $redirect=static function($url){throw new RuntimeException('fixture_redirect');};
    add_filter('wp_redirect',$redirect,PHP_INT_MIN);
    try { TZSEM_Enquiry_Triage::handle_alert_setting(); return false; }
    catch(RuntimeException $e) { return 'fixture_redirect'===$e->getMessage(); }
    finally { remove_filter('wp_redirect',$redirect,PHP_INT_MIN); }
};

try {
    $reset(); delete_option( $opt ); delete_option( $admin_opt );
    $check( 'opt-in absent leaves urgent enquiry visible without mail', $send( true ) && 0 === $calls );
    update_option( $opt, '1', false );
    $check( 'legacy scalar may be staff-written and cannot send without administrator reaffirmation', $send( true ) && 0 === $calls && '1' === get_option($opt) );
    update_option( $admin_opt, array( '1' ), false );
    $check( 'malformed saved confirmation is not consent and preserves urgent enquiry without mail', $send( true ) && 0 === $calls );
    $duplicate = '{"enabled":"0","version":1,"enabled":"1","administrator_id":1,"confirmed_at":' . time() . ',"revision":"' . str_repeat( 'a', 32 ) . '"}';
    update_option( $admin_opt, $duplicate, false );
    $check( 'duplicate-marker keys are not administrator consent and cannot send mail', $send( true ) && 0 === $calls );
    delete_option( $admin_opt );
    $check( 'actual administrator reaffirmation saves versioned opt-in', $confirm() );
    $check( 'normal enquiry never alerts', $send( false ) && 0 === $calls );
    // Simulate revocation after the first consent sample but before the mail handoff/rate reservation completes.
    $revoke = static function($pre)use($admin_opt){delete_option($admin_opt);return $pre;};
    add_filter('pre_option_admin_email',$revoke,PHP_INT_MAX);
    try { $check( 'revocation during preparation retains urgent enquiry and prevents mail', $send(true) && 0===$calls ); }
    finally { remove_filter('pre_option_admin_email',$revoke,PHP_INT_MAX); }
    $reset(); $check( 'explicit administrator can reaffirm again after revocation', $confirm() );
    update_option( $last, time() - 10, false );
    $check( 'legacy last accepted alert still throttles on update', $send( true ) && 0 === $calls );
    $reset();
    $check( 'explicit opt-in sends accepted synthetic alert', $send( true ) && 1 === $calls && $mail_valid );
    $check( 'second urgent enquiry is retained but throttled', $send( true ) && 1 === $calls );
    $reset(); $mode = 'rejected';
    $check( 'explicit rejected mail does not lose enquiry', $send( true ) && 2 === $calls );
    $check( 'rejected attempt does not auto-repeat within window', $send( true ) && 2 === $calls );
    $reset(); $mode = 'unknown';
    $check( 'uncertain mail does not lose stored enquiry or triage', $send( true ) && 3 === $calls );
    $check( 'uncertain attempt does not auto-repeat within window', $send( true ) && 3 === $calls );
    update_option( $rate_name, ( time() - 1 ) . ':1', false );
    $mode = 'accepted';
    $check( 'a genuinely expired window permits a new urgent alert', $send( true ) && 4 === $calls );
    $check( 'no external HTTP requests', 0 === $http );
} finally {
    wp_set_current_user($prior_user); $_POST=$prior_post; $_REQUEST=$prior_request; if(null===$prior_method){unset($_SERVER['REQUEST_METHOD']);}else{$_SERVER['REQUEST_METHOD']=$prior_method;}
    remove_filter( 'pre_http_request', $guard, PHP_INT_MAX );
    remove_filter( 'pre_wp_mail', $mail, PHP_INT_MAX );
    foreach ( $previous as $key => $value ) { if ( null === $value ) { delete_option( $key ); } else { update_option( $key, $value, false ); } }
    foreach ( $ids as $id ) {
        if ( $id > 0 ) {
            $wpdb->delete( TZSEM_Local_Audit::table_name(), array( 'company_id' => $company, 'entity_type' => 'enquiry', 'entity_id' => $id ) );
            $wpdb->delete( TZSEM_Tables::name( TZSEM_Tables::ENQUIRY_TRIAGE ), array( 'company_id' => $company, 'enquiry_id' => $id ) );
            $wpdb->delete( TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES ), array( 'company_id' => $company, 'id' => $id ) );
        }
    }
}
if ( $failures ) { exit( 1 ); }
