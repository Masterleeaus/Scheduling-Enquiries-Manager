<?php
/**
 * Issue #179 (owner decision): Customers is in the shared Scheduling & Enquiries Manager navigation, after Enquiries, gated by tz_sem_access.
 * Reads the nav definition from source because the UI shell needs the TZSEM_UI_Core base class, which these tests do not load.
 */
function tzsem_test_customers_nav() {
	$path = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-admin-menu.php';
	$src  = (string) file_get_contents( $path );

	preg_match( '/function primary_navigation\(\) \{(.*?)\n    \}/s', $src, $m );
	$block = isset( $m[1] ) ? $m[1] : '';
	tzsem_assert( '' !== $block, 'primary_navigation() is readable from the native menu registry' );

	preg_match_all( "/'page' => '([^']+)'/", $block, $pages );
	$pages = $pages[1];
	tzsem_assert_same( count( $pages ), count( array_unique( $pages ) ), 'primary navigation has unique slugs' );
	tzsem_assert( in_array( 'tzsem-customer-portal-manager', $pages, true ), 'booking portal has a primary destination' );
	tzsem_assert( in_array( 'tzsem-ai-services', $pages, true ), 'AI Services has a primary destination' );
	tzsem_assert( in_array( 'tzsem-booking-report', $pages, true ), 'booking report has a primary destination' );
	$pack = (string) file_get_contents( dirname( $path, 2 ) . '/ui-pack/ui/tz-app-scheduling.php' );
	tzsem_assert( false !== strpos( $pack, 'TZSEM_Admin_Menu::primary_navigation()' ), 'UI pack uses the same primary navigation registry' );

	$enq = array_search( 'tz_sem_enquiries', $pages, true );
	$cus = array_search( 'tz-customers', $pages, true );
	tzsem_assert( false !== $cus, 'Customers page is listed in the shared navigation' );
	tzsem_assert( false !== $enq && false !== $cus && $cus === $enq + 1, 'Customers sits directly after Enquiries' );

	preg_match( "/'page' => 'tz-customers'.*?'cap' => '([^']+)'/", $block, $cap );
	tzsem_assert_same( 'tz_sem_access', isset( $cap[1] ) ? $cap[1] : '', 'Customers nav item requires tz_sem_access' );
}
