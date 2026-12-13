<?php
/**
 * Issue #179 (owner decision): Customers is in the shared Scheduling & Enquiries Manager navigation, after Enquiries, gated by tz_sem_access.
 * Reads the nav definition from source because the UI shell needs the TZSEM_UI_Core base class, which these tests do not load.
 */
function tzsem_test_customers_nav() {
	$path = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/ui-pack/ui/tz-app-scheduling.php';
	$src  = (string) file_get_contents( $path );

	preg_match( '/function nav_items\(\) \{(.*?)\n\t\}/s', $src, $m );
	$block = isset( $m[1] ) ? $m[1] : '';
	tzsem_assert( '' !== $block, 'nav_items() is readable from the scheduling UI pack' );

	preg_match_all( "/'page' => '([^']+)'/", $block, $pages );
	$pages = $pages[1];

	$enq = array_search( 'tz_sem_enquiries', $pages, true );
	$cus = array_search( 'tz-customers', $pages, true );
	tzsem_assert( false !== $cus, 'Customers page is listed in the shared navigation' );
	tzsem_assert( false !== $enq && false !== $cus && $cus === $enq + 1, 'Customers sits directly after Enquiries' );

	preg_match( "/'page' => 'tz-customers'.*?'cap' => '([^']+)'/", $block, $cap );
	tzsem_assert_same( 'tz_sem_access', isset( $cap[1] ) ? $cap[1] : '', 'Customers nav item requires tz_sem_access' );
}
