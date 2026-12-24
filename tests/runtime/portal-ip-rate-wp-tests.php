<?php
/** Disposable actual WordPress DB interleaving for a guest portal's address limit. No mail or network. */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'DB_NAME' ) ||
     ! preg_match( '/^(?:tzsem_rt_[A-Za-z0-9_]+|wp_fd_ci)$/D', DB_NAME ) || ! defined( 'DB_HOST' ) ||
     ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?$/D', DB_HOST ) ||
     ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
    echo "FAIL portal-IP rate limit requires disposable loopback WP-CLI\n";
    exit( 1 );
}
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-rate-limit.php';

global $wpdb;
$first = $wpdb;
$second = null;
$user = get_current_user_id();
$before = array( $_POST, $_GET, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['REMOTE_ADDR'] ?? null );
$checks = 0; $fails = 0; $mail = 0; $network = 0; $hook = null;
$ok = static function ( $label, $pass ) use ( &$checks, &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ) . $label . "\n";
    $pass ? ++$checks : ++$fails;
};
$deny_mail = static function () use ( &$mail ) { ++$mail; return false; };
$deny_network = static function () use ( &$network ) { ++$network; return new WP_Error( 'fixture_no_network' ); };
$redirect = static function ( $url ) { throw new RuntimeException( 'redirect:' . $url ); };
$deny = static function () { return static function ( $message, $title = '', $args = array() ) { throw new RuntimeException( 'die:' . (int) ( $args['response'] ?? 403 ) ); }; };
add_filter( 'pre_wp_mail', $deny_mail, PHP_INT_MAX );
add_filter( 'pre_http_request', $deny_network, PHP_INT_MAX );
add_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
add_filter( 'wp_die_handler', $deny, PHP_INT_MAX );
$id = bin2hex( random_bytes( 8 ) );
$ip = '2001:db8:' . implode( ':', str_split( $id, 4 ) ) . '::1';
$key = TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::IP_THROTTLE_PREFIX, md5( $ip ) );
$name = TZSEM_Rate_Limit::option_name( $key );
$expiry_key = $key . '-fixture-expiry';
$fixed_key = $key . '-fixture-fixed';
$emails = array(); $keys = array();
for ( $i = 0; $i < 8; ++$i ) {
    $emails[$i] = 'portal-ip-' . $id . '-' . $i . '@example.invalid';
    $keys[$i] = TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::THROTTLE_PREFIX, md5( $emails[$i] ) );
}
$raw = static function ( $db, $key ) {
    return $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $db->options, TZSEM_Rate_Limit::option_name( $key ) ) );
};
$count = static function ( $r ) { return is_string( $r ) && preg_match( '/^[0-9]+:([0-9]+)$/D', $r, $m ) ? (int) $m[1] : -1; };
$portal = new TZSEM_Client_Portal();
$run = static function ( $email, $nonce ) use ( $portal, $ip ) {
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['REMOTE_ADDR'] = $ip;
    $_POST = array( 'email' => $email, '_wpnonce' => $nonce ); $_GET = array(); $_REQUEST = $_POST; $_COOKIE = array();
    try { $portal->handle_request(); } catch ( RuntimeException $e ) { return $e->getMessage(); }
    return 'returned';
};
try {
    wp_set_current_user( 0 );
    $nonce = wp_create_nonce( TZSEM_Client_Portal::NONCE_REQUEST );
    $ok( 'fixture isolated address and email counters initially absent', false === get_transient( $key ) && null === $raw( $first, $key ) && null === $raw( $first, $keys[0] ) );
    $bad = $run( $emails[0], 'forged' );
    $ok( 'forged nonce consumes neither address nor email allowance', false !== strpos( $bad, 'invalid' ) && null === $raw( $first, $key ) && null === $raw( $first, $keys[0] ) );
    // Legacy positive (even under cap), saturated and malformed counters all hold remaining
    // attempts for their original lifetime. Do not grant a second allowance or refresh its deadline.
    $ok( 'fixture uses actual database-backed transient expiry', ! wp_using_ext_object_cache() );
    $legacy_timeout = '_transient_timeout_' . $key;
    $legacy_neutral = null;
    foreach ( array( 1, TZSEM_Client_Portal::IP_LIMIT, 'malformed-count' ) as $legacy_count ) {
        set_transient( $key, $legacy_count, TZSEM_Client_Portal::IP_WINDOW );
        $deadline = get_option( $legacy_timeout );
        $legacy_result = $run( $emails[7], $nonce );
        if ( null === $legacy_neutral ) { $legacy_neutral = $legacy_result; }
        $ok( 'legacy live counter conservatively holds attempts with neutral result and unchanged deadline', $legacy_neutral === $legacy_result &&
            false !== strpos( $legacy_result, 'sent' ) && (string) $legacy_count === (string) get_transient( $key ) &&
            $deadline === get_option( $legacy_timeout ) && null === $raw( $first, $key ) && null === $raw( $first, $keys[7] ) );
    }
    // Expire only the fixture transient through the real WordPress timeout option; no time travel or sleep.
    update_option( $legacy_timeout, time() - 1, false );
    wp_cache_delete( $legacy_timeout, 'options' );
    $ok( 'expired legacy counter naturally releases the compatibility hold', false === get_transient( $key ) && null === $raw( $first, $key ) );
    $neutral = null;
    for ( $i = 0; $i < TZSEM_Client_Portal::IP_LIMIT - 1; ++$i ) {
        $result = $run( $emails[$i], $nonce );
        if ( null === $neutral ) { $neutral = $result; }
        $ok( 'within cap unknown address gets neutral response and claims distinct email allowance', $neutral === $result && $legacy_neutral === $result && false !== strpos( $result, 'sent' ) && 1 === $count( $raw( $first, $keys[$i] ) ) && $i + 1 === $count( $raw( $first, $key ) ) );
    }
    $second = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
    $second->set_prefix( $first->base_prefix ); $second->set_blog_id( get_current_blog_id() );
    $ok( 'independent actual DB connections share exact site option table', $first->options === $second->options && (string) $first->get_var( 'SELECT CONNECTION_ID()' ) !== (string) $second->get_var( 'SELECT CONNECTION_ID()' ) );
    $inner = 'not run'; $fired = false;
    // Pause outer request just before its counter SQL; independent connection consumes the final slot.
    $hook = static function ( $sql ) use ( &$hook, &$inner, &$fired, $name, $first, $second, $run, $emails, $nonce ) {
        if ( false === strpos( $sql, 'INSERT IGNORE INTO' ) || false === strpos( $sql, "'" . $name . "'" ) ) { return $sql; }
        remove_filter( 'query', $hook, PHP_INT_MAX ); $fired = true;
        global $wpdb; $wpdb = $second;
        try { $inner = $run( $emails[5], $nonce ); }
        finally { $wpdb = $first; }
        return $sql;
    };
    add_filter( 'query', $hook, PHP_INT_MAX );
    $outer = $run( $emails[4], $nonce );
    remove_filter( 'query', $hook, PHP_INT_MAX );
    $ok( 'two interleaved requests received the same neutral response', $fired && $neutral === $inner && $neutral === $outer );
    $ok( 'only the independent winner reaches email limiter, stale outer request is blocked', 1 === $count( $raw( $first, $keys[5] ) ) && null === $raw( $first, $keys[4] ) && TZSEM_Client_Portal::IP_LIMIT === $count( $raw( $first, $key ) ) );
    $last = $run( $emails[6], $nonce );
    $ok( 'subsequent distinct email denied before lookup, same neutral response', $neutral === $last && null === $raw( $first, $keys[6] ) && TZSEM_Client_Portal::IP_LIMIT === $count( $raw( $first, $key ) ) );
    // Real stored option deadlines, synthetic clock only: no sleep, no mail or provider.
    $t = time() - 3000;
    $ok( 'inactivity accepts staggered hits and extends actual persisted expiry', TZSEM_Rate_Limit::allow_inactivity( $expiry_key, 5, 600, $t ) &&
        TZSEM_Rate_Limit::allow_inactivity( $expiry_key, 5, 600, $t + 500 ) &&
        ( $t + 1100 ) . ':2' === $raw( $first, $expiry_key ) );
    $ok( 'earlier delayed caller cannot shorten current expiry', TZSEM_Rate_Limit::allow_inactivity( $expiry_key, 5, 600, $t + 450 ) &&
        ( $t + 1100 ) . ':3' === $raw( $first, $expiry_key ) );
    $ok( 'fourth and fifth accepted after first deadline extend exact expiry', TZSEM_Rate_Limit::allow_inactivity( $expiry_key, 5, 600, $t + 700 ) &&
        TZSEM_Rate_Limit::allow_inactivity( $expiry_key, 5, 600, $t + 800 ) &&
        ( $t + 1400 ) . ':5' === $raw( $first, $expiry_key ) );
    $ok( 'denied hit never extends expiry, next hit at exact deadline resets', ! TZSEM_Rate_Limit::allow_inactivity( $expiry_key, 5, 600, $t + 1399 ) &&
        ( $t + 1400 ) . ':5' === $raw( $first, $expiry_key ) &&
        TZSEM_Rate_Limit::allow_inactivity( $expiry_key, 5, 600, $t + 1400 ) &&
        ( $t + 2000 ) . ':1' === $raw( $first, $expiry_key ) );
    $ok( 'existing fixed-window mode retains first-hit expiry and resets at original deadline', TZSEM_Rate_Limit::allow( $fixed_key, 5, 600, $t ) &&
        TZSEM_Rate_Limit::allow( $fixed_key, 5, 600, $t + 500 ) &&
        ( $t + 600 ) . ':2' === $raw( $first, $fixed_key ) &&
        TZSEM_Rate_Limit::allow( $fixed_key, 5, 600, $t + 600 ) &&
        ( $t + 1200 ) . ':1' === $raw( $first, $fixed_key ) );
    $ok( 'no HTTP and no mail attempt including valid unknown emails', 0 === $network && 0 === $mail );
} finally {
    if ( null !== $hook ) { remove_filter( 'query', $hook, PHP_INT_MAX ); }
    $wpdb = $first;
    delete_transient( $key );
    foreach ( array_merge( array( $key, $expiry_key, $fixed_key ), $keys ) as $k ) { TZSEM_Rate_Limit::release( $k ); }
    foreach ( $emails as $email ) { TZSEM_Portal_Identity_Store::erase_for( $email ); }
    remove_filter( 'pre_wp_mail', $deny_mail, PHP_INT_MAX ); remove_filter( 'pre_http_request', $deny_network, PHP_INT_MAX );
    remove_filter( 'wp_redirect', $redirect, PHP_INT_MIN ); remove_filter( 'wp_die_handler', $deny, PHP_INT_MAX );
    list( $_POST, $_GET, $_REQUEST, $_COOKIE, $method, $addr ) = $before;
    if ( null === $method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $method; }
    if ( null === $addr ) { unset( $_SERVER['REMOTE_ADDR'] ); } else { $_SERVER['REMOTE_ADDR'] = $addr; }
    wp_set_current_user( $user );
    if ( is_object( $second ) ) { $second->close(); }
}
echo 'Summary (portal-ip-rate-wp): ' . $checks . ' passed, ' . $fails . " failed\n";
exit( $fails ? 1 : 0 );
