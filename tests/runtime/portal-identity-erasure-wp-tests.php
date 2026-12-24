<?php
/** Installed WordPress regression: no object-cache-only authoritative portal credentials. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb;
$store = 'TZSEM_Portal_Identity_Store';
$co = TZSEM_Scoped_Store::company_id();
$email = 'portal-erase-' . bin2hex( random_bytes( 8 ) ) . '@example.test';
$other = 'portal-keep-' . bin2hex( random_bytes( 8 ) ) . '@example.test';
$legacy_a = wp_generate_password( 40, false, false );
$legacy_plain = wp_generate_password( 40, false, false );
$legacy_b = wp_generate_password( 40, false, false );
$cache_old = wp_generate_password( 40, false, false );
$link = wp_generate_password( 40, false, false );
$same_foreign = wp_generate_password( 40, false, false );
$other_link = wp_generate_password( 40, false, false );
$expiry = wp_generate_password( 40, false, false );
$old_cache = wp_using_ext_object_cache();
$old_cookie = $_COOKIE[ TZSEM_Client_Portal::COOKIE ] ?? null;
$pass = 0;
$check = static function( $ok, $label ) use ( &$pass ) {
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$pass; echo "PASS portal-identity-erasure: $label\n";
};
$read_as = static function( $token ) {
    $_COOKIE[ TZSEM_Client_Portal::COOKIE ] = $token;
    return TZSEM_Client_Portal::session_email();
};
$legacy_key = static function( $token ) { return TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::SESSION_PREFIX, $token ); };
$identity = array( 'email' => $email, 'company_id' => $co );
$keep = array( 'email' => $other, 'company_id' => $co );
try {
    // Create actual legacy database transients, then switch WordPress to its actual object-cache code path.
    wp_using_ext_object_cache( false );
    set_transient( $legacy_key( $legacy_a ), $identity, TZSEM_Client_Portal::SESSION_TTL );
    set_transient( $legacy_key( $legacy_plain ), strtoupper( $email ), TZSEM_Client_Portal::SESSION_TTL );
    set_transient( $legacy_key( $legacy_b ), $keep, TZSEM_Client_Portal::SESSION_TTL );
    $normal = TZSEM_Client_Portal::open_session( $identity );
    $check( '' !== $normal && $email === $read_as( $normal ), 'normal DB mode new session valid' );
    wp_using_ext_object_cache( true );
    set_transient( $legacy_key( $cache_old ), $identity, TZSEM_Client_Portal::SESSION_TTL );
    $check( is_array( get_transient( $legacy_key( $cache_old ) ) ) && '' === $read_as( $cache_old ) && '' === $read_as( $legacy_a ), 'legacy DB or cache-only identity fails closed; reauthentication required' );
    $session = TZSEM_Client_Portal::open_session( $identity );
    $keep_session = TZSEM_Client_Portal::open_session( $keep );
    $check( '' !== $session && '' !== $keep_session && $email === $read_as( $session ) && $other === $read_as( $keep_session ), 'object-cache branch uses same durable valid sessions' );
    $check( false === get_transient( $legacy_key( $session ) ) && false === get_transient( $legacy_key( $keep_session ) ), 'new identities never written to object cache' );

    $check( $store::create( 'link', $link, $identity, 1200 ) && $store::create( 'link', $other_link, $keep, 1200 ) && $store::create( 'session', $same_foreign, array( 'email' => $email, 'company_id' => $co + 999 ), 7200 ), 'durable one-time links and a foreign-company identity staged' );
    $check( '' === $read_as( $same_foreign ), 'foreign-company session denied' );
    $key = $store::key( 'session', $session );
    $raw = $wpdb->get_row( $wpdb->prepare( 'SELECT option_name,option_value,autoload FROM %i WHERE option_name=%s', $wpdb->options, $key ), ARRAY_A );
    $check( is_array( $raw ) && 'no' === $raw['autoload'] && false === strpos( $raw['option_name'], $session ) && false === strpos( $raw['option_value'], $session ), 'identity is nonautoloaded with hashed bearer only' );

    // Exercise an actual failed delete. Erasure must not falsely claim success.
    $fault = static function( $sql ) use ( $wpdb, $key ) {
        if ( 0 === stripos( $sql, 'DELETE FROM' ) && false !== strpos( $sql, $key ) ) { return 'DELETE FROM nonexisting_portal_fixture_table'; }
        return $sql;
    };
    $old_suppression = $wpdb->suppress_errors( true );
    add_filter( 'query', $fault );
    try { $failed = TZSEM_Privacy_Exporter::erase( $email, 1 ); }
    finally { remove_filter( 'query', $fault ); $wpdb->suppress_errors( $old_suppression ); }
    $check( ! empty( $failed['items_retained'] ), 'storage failure is explicitly reported as retained, not false erase success' );

    $result = TZSEM_Privacy_Exporter::erase( $email, 1 );
    $check( ! empty( $result['items_removed'] ) && empty( $result['items_retained'] ) && ! empty( $result['done'] ), 'retry finishes exact-address erasure' );
    $check( '' === $read_as( $normal ) && '' === $read_as( $session ) && false === $store::read( 'link', $link ) && false === $store::read( 'session', $same_foreign ), 'all exact-address durable sessions and links inaccessible after erasure' );
    $check( '' === $read_as( $cache_old ), 'old cache-only credential remains unauthorized even if its unenumerable legacy cache entry has not expired' );
    $check( $other === $read_as( $keep_session ) && is_array( $store::read( 'link', $other_link ) ), 'unrelated customer identities untouched' );
    $check( null === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, '_transient_' . $legacy_key( $legacy_a ) ) ) &&
        null === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, '_transient_timeout_' . $legacy_key( $legacy_a ) ) ) &&
        null !== $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, '_transient_' . $legacy_key( $legacy_b ) ) ), 'matching legacy DB identity and expiry erased despite cache mode; other legacy row retained' );
    $check( null === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key ) ), 'authoritative DB identity physically absent' );
    $check( null === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, '_transient_' . $legacy_key( $legacy_plain ) ) ), 'very old raw mixed-case email-only DB record erased' );

    $claim = $store::read( 'link', $other_link );
    $lock = $store::lock( $other );
    try { $first = $store::claim_link( $other_link, $claim, $lock ); $again = $store::claim_link( $other_link, $claim, $lock ); }
    finally { $store::unlock( $lock ); }
    $check( true === $first && false === $again, 'only one exact one-time claim can commit' );
    $check( $store::create( 'session', $expiry, $keep, 1 ), 'short expiry fixture created' );
    $wpdb->update( $wpdb->options, array( 'option_value' => ( time() - 1 ) . '|' . $co . '|' . $other ), array( 'option_name' => $store::key( 'session', $expiry ) ), array( '%s' ), array( '%s' ) );
    $check( false === $store::read( 'session', $expiry ) && null === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $store::key( 'session', $expiry ) ) ), 'expired identity rejected and deleted' );
    $check( false === $store::create( 'session', $expiry, $keep, 7201 ), 'retention cannot exceed fixed session lifetime' );
    $check( false === $store::create( 'link', $expiry, $keep, 1201 ), 'retention cannot exceed fixed link lifetime' );
    $check( $other === $read_as( $keep_session ), 'unrelated valid session survives both erase and expiry cleanup' );
    echo "Summary (portal-identity-erasure-wp): $pass passed, 0 failed\n";
} finally {
    $store::erase_for( $email ); $store::erase_for( $other );
    delete_transient( $legacy_key( $cache_old ) );
    wp_using_ext_object_cache( false );
    delete_transient( $legacy_key( $legacy_a ) );
    delete_transient( $legacy_key( $legacy_plain ) );
    delete_transient( $legacy_key( $legacy_b ) );
    wp_using_ext_object_cache( $old_cache );
    if ( null === $old_cookie ) { unset( $_COOKIE[ TZSEM_Client_Portal::COOKIE ] ); }
    else { $_COOKIE[ TZSEM_Client_Portal::COOKIE ] = $old_cookie; }
}
