<?php
/** Mounted WordPress local urgency, legacy throttling and no real egress. */
global $wpdb;
$company = (int) TZSEM_Scoped_Store::company_id();
$tag = substr( md5( uniqid( '', true ) ), 0, 12 );
$opt = TZSEM_Enquiry_Triage::ALERT_OPTION;
$last = 'tz_sem_urgent_alert_last_' . $company;
$rate = 'urgent-enquiry-alert|' . $company;
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-rate-limit.php';
$rate_name = TZSEM_Rate_Limit::option_name( $rate );
$previous = array( $opt => get_option( $opt, null ), $last => get_option( $last, null ), $rate_name => get_option( $rate_name, null ) );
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
try {
    $reset(); delete_option( $opt );
    $check( 'opt-in absent leaves urgent enquiry visible without mail', $send( true ) && 0 === $calls );
    update_option( $opt, '1', false );
    $check( 'normal enquiry never alerts', $send( false ) && 0 === $calls );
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
