<?php
/** Disposable installed WordPress fixture for portal-cache-http-tests.sh. No mail or remote services. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb;
$key = (string) getenv( 'TZSEM_PORTAL_CACHE_FIXTURE' );
if ( ! preg_match( '/^[a-f0-9]{20}$/D', $key ) ) { throw new RuntimeException( 'Missing fixture key' ); }
$option = 'tzsem_portal_cache_test_' . $key;
if ( 'cleanup' === getenv( 'TZSEM_PORTAL_CACHE_MODE' ) ) {
    $saved = get_option( $option, array() );
    foreach ( $saved['posts'] ?? array() as $id ) { wp_delete_post( (int) $id, true ); }
    foreach ( $saved['bookings'] ?? array() as $id ) { $wpdb->delete( $wpdb->prefix . TZSEM_Bookings::TABLE, array( 'id' => (int) $id ), array( '%d' ) ); }
    foreach ( $saved['sessions'] ?? array() as $token ) { delete_transient( TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::SESSION_PREFIX, $token ) ); }
    $extra_session = (string) getenv( 'TZSEM_PORTAL_CACHE_NEW_SESSION' );
    if ( TZSEM_Client_Portal::is_token( $extra_session ) ) { delete_transient( TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::SESSION_PREFIX, $extra_session ) ); }
    if ( isset( $saved['link'] ) ) { delete_transient( TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::LINK_PREFIX, $saved['link'] ) ); }
    if ( array_key_exists( 'portal', $saved ) ) {
        if ( null === $saved['portal'] ) { delete_option( TZSEM_Client_Portal::OPT_PORTAL_PAGE ); }
        else { update_option( TZSEM_Client_Portal::OPT_PORTAL_PAGE, $saved['portal'] ); }
    }
    delete_option( $option );
    return;
}
$co = TZSEM_Scoped_Store::company_id();
$form = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE company_id=%d ORDER BY id LIMIT 1', $wpdb->prefix . TZSEM_Tables::FORMS, $co ) );
if ( $co < 1 || $form < 1 ) { throw new RuntimeException( 'Missing scoped calendar' ); }
$state = array( 'portal' => get_option( TZSEM_Client_Portal::OPT_PORTAL_PAGE, null ), 'posts' => array(), 'bookings' => array(), 'sessions' => array() );
// Save cleanup state as each fixture component is created.
update_option( $option, $state, false );
foreach ( array( 'portal' => '[tz_sem_client_portal]', 'embedded' => '[tz_sem_client_portal]', 'public' => 'Public fixture' ) as $kind => $content ) {
    $id = wp_insert_post( array( 'post_title' => 'Portal cache ' . $kind . ' ' . $key, 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => $content ), true );
    if ( is_wp_error( $id ) || ! $id ) { throw new RuntimeException( 'Could not create test page' ); }
    $state['posts'][] = $id;
    update_option( $option, $state, false );
    echo strtoupper( $kind ) . '=' . (int) $id . "\n";
}
update_option( TZSEM_Client_Portal::OPT_PORTAL_PAGE, $state['posts'][0], false );
foreach ( array( 'a', 'b' ) as $who ) {
    $email = 'portal-' . $who . '-' . $key . '@example.test';
    $data = serialize( array( 'name' => 'Portal fixture', 'email' => $email, 'apps' => array( array( 'date' => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ), 'slot' => '09:00/10:00', 'service' => 'Portal unique visit ' . strtoupper( $who ) . ' ' . $key ) ) ) );
    if ( 1 !== $wpdb->insert( $wpdb->prefix . TZSEM_Bookings::TABLE, array( 'formid' => $form, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1', 'notifyto' => $email, 'posted_data' => $data, 'data' => 'PORTAL_FIXTURE', 'whoadded' => '1' ) ) ) {
        throw new RuntimeException( 'Could not insert fixture' );
    }
    $state['bookings'][] = (int) $wpdb->insert_id;
    $token = TZSEM_Client_Portal::open_session( array( 'email' => $email, 'company_id' => $co ) );
    $state['sessions'][] = $token;
    update_option( $option, $state, false );
    echo 'MAIL_' . strtoupper( $who ) . '=' . $email . "\n";
    echo strtoupper( $who ) . '=' . $token . "\n";
}
$foreign = TZSEM_Client_Portal::open_session( array( 'email' => 'portal-b-' . $key . '@example.test', 'company_id' => $co + 999 ) );
$state['sessions'][] = $foreign;
$link = wp_generate_password( 40, false, false );
set_transient( TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::LINK_PREFIX, $link ), array( 'email' => 'portal-a-' . $key . '@example.test', 'company_id' => $co ), TZSEM_Client_Portal::LINK_TTL );
$state['link'] = $link;
update_option( $option, $state, false );
echo 'X=' . $foreign . "\n";
echo 'LOGIN=' . $link . "\n";
// The normal early cookie hook must also mark cooperating page caches as private.
$_COOKIE[ TZSEM_Client_Portal::COOKIE ] = $foreign;
( new TZSEM_Client_Portal() )->protect_private_request();
echo 'CACHE_FLAG=' . ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ? '1' : '0' ) . "\n";
unset( $_COOKIE[ TZSEM_Client_Portal::COOKIE ] );
