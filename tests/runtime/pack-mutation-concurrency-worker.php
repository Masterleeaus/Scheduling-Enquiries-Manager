<?php
/** Child of disposable pack-mutation-wp-tests.php, never execute by itself. */
if ( ! defined( 'ABSPATH' ) || '1' !== getenv( 'TZSEM_PACK_FIXTURE_CHILD' ) ) { exit( 1 ); }
$dir = getenv( 'TZSEM_PACK_FIXTURE_DIR' );
if ( ! is_string( $dir ) || ! is_dir( $dir ) || ! is_file( $dir . '/fixture' ) ) { exit( 1 ); }
wp_set_current_user( 1 );
add_filter( 'pre_http_request', static function () { return new WP_Error( 'fixture_no_http', 'No HTTP in fixture' ); }, PHP_INT_MAX );
foreach ( array( 'tzsem_pack_catalog_items', 'tzsem_pack_catalog_items_removed', 'tzsem_vertical_pack_installed', 'tzsem_vertical_pack_uninstalled' ) as $hook ) { remove_all_actions( $hook ); }
add_action( 'tzsem_vertical_pack_installed', static function () use ( $dir ) {
    file_put_contents( $dir . '/hook', "one\n", LOCK_EX );
    $end = microtime( true ) + 20;
    while ( ! is_file( $dir . '/continue' ) && microtime( true ) < $end ) { usleep( 50000 ); clearstatcache(); }
    if ( ! is_file( $dir . '/continue' ) ) { throw new RuntimeException( 'fixture barrier timed out' ); }
}, 1 );
$result = TZSEM_Vertical_Packs::install_pack( 'residential' );
echo is_array( $result ) && ! empty( $result['ok'] ) ? "PASS child completed\n" : "FAIL child install\n";
exit( is_array( $result ) && ! empty( $result['ok'] ) ? 0 : 1 );
