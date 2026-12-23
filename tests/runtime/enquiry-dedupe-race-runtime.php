<?php
/** Run two separate WP CLI workers on an isolated disposable WP database. */
if ( 'true' !== getenv( 'TZSEM_DEDUPE_DISPOSABLE' ) || ! defined( 'ABSPATH' ) ) { exit( 1 ); }
$dir = getenv( 'TZSEM_DEDUPE_FIXTURE_DIR' );
$worker = getenv( 'TZSEM_DEDUPE_WORKER' );
$tag = getenv( 'TZSEM_DEDUPE_TAG' );
if ( ! is_dir( $dir ) || ! in_array( $worker, array( 'a', 'b' ), true ) || ! preg_match( '/^[a-z0-9-]+$/D', $tag ) ) { exit( 1 ); }
add_filter( 'pre_wp_mail', static function () { return false; }, PHP_INT_MAX );
add_filter( 'pre_http_request', static function () { return new WP_Error( 'fixture_no_network' ); }, PHP_INT_MAX );
$table = TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES );
add_filter( 'query', static function ( $sql ) use ( $dir, $worker, $table ) {
    if ( preg_match( '/^INSERT INTO\s+`?' . preg_quote( $table, '/' ) . '`?\s/i', $sql ) ) {
        file_put_contents( $dir . '/insert-' . $worker, 'ready' );
        $deadline = microtime( true ) + 2;
        while ( ! file_exists( $dir . '/insert-' . ( 'a' === $worker ? 'b' : 'a' ) ) && microtime( true ) < $deadline ) { usleep( 50000 ); }
    }
    return $sql;
} );
file_put_contents( $dir . '/ready-' . $worker, 'ready' );
$deadline = microtime( true ) + 10;
while ( ! file_exists( $dir . '/ready-' . ( 'a' === $worker ? 'b' : 'a' ) ) && microtime( true ) < $deadline ) { usleep( 50000 ); }
$id = TZSEM_Lead_Intake::receive( array(
    'company_id' => (int) TZSEM_Scoped_Store::company_id(),
    'name' => 'Synthetic identical enquiry',
    'email' => $tag . '@example.test',
    'phone' => '0400000001',
    'enquiry' => 'What are your opening hours? ' . $tag,
) );
if ( $id < 1 ) { echo "FAIL enquiry lost\n"; exit( 1 ); }
file_put_contents( $dir . '/id-' . $worker, (string) $id );
echo "PASS worker returned a stored enquiry id\n";
