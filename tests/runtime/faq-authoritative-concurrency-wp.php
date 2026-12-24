<?php
/** Disposable installed-WordPress fixture; invoked by run-faq-authoritative-concurrency.sh. */
if ( '1' !== getenv( 'TZSEM_FAQ_TEST_ALLOW' ) ) { throw new RuntimeException( 'disposable fixture flag required' ); }
if ( ! class_exists( 'TZSEM_FAQ_Authoritative_Storage' ) ) { throw new RuntimeException( 'activate plugin first' ); }
function faq_fixture_check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
$mode = $args[0] ?? '';
$c = (int) ( $args[1] ?? 0 );
$signal = $args[2] ?? '';
faq_fixture_check( $c > 100000000 && is_string( $signal ) && '' !== $signal, 'fixture scope' );
$k = TZSEM_FAQ_Authoritative_Storage::KEY;
$name = TZSEM_Scoped_Store::option_name( $k, $c );
$s = new TZSEM_FAQ_Authoritative_Storage();
$store = new TZSEM_Knowledge_Store( $s, $c, static function () { return true; } );
$entry = array( 'question' => 'Do you clean rugs?', 'answer' => 'Yes, disposable fixture only.', 'keywords' => array( 'rugs' ), 'lang' => 'en', 'status' => 'approved' );

if ( 'seed' === $mode ) {
    faq_fixture_check( 0 === $store->version() && null === get_option( $name, null ), 'fixture collision' );
    faq_fixture_check( false !== file_put_contents( $signal . '.owned', 'disposable fixture' ), 'fixture ownership marker' );
    $r = $store->save_entry( $entry, 0 );
    faq_fixture_check( ! empty( $r['ok'] ) && 1 === $r['version'], 'seed' );
    faq_fixture_check( false !== file_put_contents( $signal . '.id', $r['id'] ), 'fixture marker' );
    exit;
}
if ( 'cleanup' === $mode ) {
    if ( file_exists( $signal . '.owned' ) ) {
        delete_option( $name );
        unlink( $signal . '.owned' );
        if ( file_exists( $signal . '.id' ) ) { unlink( $signal . '.id' ); }
        if ( file_exists( $signal . '.held' ) ) { unlink( $signal . '.held' ); }
        if ( file_exists( $signal . '.release' ) ) { unlink( $signal . '.release' ); }
    }
    exit;
}
faq_fixture_check( file_exists( $signal . '.id' ), 'fixture marker missing' );
$id = trim( file_get_contents( $signal . '.id' ) );
$entry['id'] = $id;
if ( 'hold' === $mode ) {
    faq_fixture_check( $s->acquire( $k, $c ), 'lock denied' );
    try {
        $doc = $s->read( $k, $c, null );
        faq_fixture_check( 1 === $doc['version'], 'initial' );
        faq_fixture_check( false !== file_put_contents( $signal . '.held', 'ready' ), 'barrier write' );
        $deadline = time() + 45;
        while ( ! file_exists( $signal . '.release' ) && time() < $deadline ) { usleep( 50000 ); }
        faq_fixture_check( file_exists( $signal . '.release' ), 'barrier release timed out' );
        $doc['version'] = 2;
        $doc['entries'][ $id ]['status'] = 'draft';
        faq_fixture_check( $s->write( $k, $c, $doc ), 'commit failed' );
    } finally { $s->release( $k, $c ); }
    exit;
}
if ( 'race' === $mode ) {
    faq_fixture_check( file_exists( $signal . '.held' ), 'barrier missing' );
    $r = $store->save_entry( $entry, 1 );
    faq_fixture_check( empty( $r['ok'] ) && 'busy' === $r['code'], 'older lock incorrectly stolen' );
    exit;
}
if ( 'stale' === $mode ) {
    faq_fixture_check( 2 === $store->version(), 'expected revision 2' );
    $r = $store->save_entry( $entry, 1 );
    faq_fixture_check( empty( $r['ok'] ) && 'conflict' === $r['code'], 'stale overwrite' );
    exit;
}
if ( 'cache' === $mode || 'poison-seed' === $mode ) {
    $persistent = '1' === getenv( 'TZSEM_FAQ_REQUIRE_PERSISTENT' );
    if ( $persistent ) { faq_fixture_check( wp_using_ext_object_cache(), 'persistent object cache required' ); }
    if ( 'poison-seed' === $mode || ! $persistent ) {
        $fake = array( 'version' => 1, 'entries' => array( $id => array_merge( $entry, array( 'answer_hash' => hash( 'sha256', 'fixture' ) ) ) ) );
        wp_cache_delete( 'notoptions', 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_set( $name, serialize( $fake ), 'options' );
        if ( 'poison-seed' === $mode ) { exit; }
    }
    $stale = get_option( $name, null );
    faq_fixture_check( is_array( $stale ) && 1 === $stale['version'], 'stale cache not observable' );
    faq_fixture_check( 2 === $store->version() && ! $store->entries( false ) && isset( $store->entries( true )[ $id ] ), 'stale object cache served' );
    $r = $store->delete_entry( $id, 2 );
    faq_fixture_check( ! empty( $r['ok'] ) && 3 === $r['version'], 'delete' );
    faq_fixture_check( ! $store->entries( true ), 'deleted retained' );
    exit;
}
if ( 'cache-check' === $mode ) {
    faq_fixture_check( '1' === getenv( 'TZSEM_FAQ_REQUIRE_PERSISTENT' ) && wp_using_ext_object_cache(), 'controlled persistent fixture required' );
    faq_fixture_check( false === wp_cache_get( $name, 'options' ), 'persistent stale entry was not evicted' );
    faq_fixture_check( 3 === $store->version() && ! $store->entries( true ), 'delete not visible across worker processes' );
    exit;
}
throw new RuntimeException( 'unknown mode' );
