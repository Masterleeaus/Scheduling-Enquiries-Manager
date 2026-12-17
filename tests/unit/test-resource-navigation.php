<?php
/** Static navigation regression checks; actual handlers remain covered by runtime tests. */
function tzsem_test_resource_navigation() {
    $root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
    $resources = (string) file_get_contents( $root . 'class-tzsem-resource-admin.php' );
    $locations = (string) file_get_contents( $root . 'class-tzsem-location-admin.php' );
    $policies = (string) file_get_contents( $root . 'class-tzsem-location-policy-admin.php' );
    $menu = (string) file_get_contents( $root . 'class-tzsem-admin-menu.php' );
    tzsem_assert( false !== strpos( $resources, "LOCATIONS_SLUG = 'tzsem-locations'" ), 'booking location route retained' );
    tzsem_assert( false !== strpos( $locations, "PAGE = 'tzsem-location-access'" ), 'location registry has distinct route' );
    tzsem_assert( false !== strpos( $policies, "'page' => 'tzsem-location-access'" ), 'policy redirects to access route' );
    tzsem_assert( false !== strpos( $menu, "'page' => 'tzsem-location-access'" ), 'access route is in shared navigation' );
    tzsem_assert( false !== strpos( $resources, 'That resource was not found.' ), 'stale edit links cannot open a create form' );
}
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
