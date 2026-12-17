<?php
/** Static regression checks; WordPress runtime tests still required for actual query results. */
function tzsem_test_dashboard_navigation_regressions() {
    $root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
    $figures = (string) file_get_contents( $root . 'class-tzsem-dashboard-figures.php' );
    $menu = (string) file_get_contents( $root . 'class-tzsem-admin-menu.php' );
    tzsem_assert( false !== strpos( $figures, 'received_utc >= %s AND received_utc < %s' ), 'enquiry count uses a bounded UTC day' );
    tzsem_assert( false !== strpos( $figures, 'TZSEM_Tables::ENQUIRIES' ), 'enquiry count reads enquiry table' );
    tzsem_assert( false !== strpos( $menu, '&tab=approval&range=next7' ), 'approval tile opens matching weekly filter' );
    tzsem_assert( false === strpos( $menu, 'New enquiry received' ), 'recent booking rows are not labelled as enquiries' );
    tzsem_assert( false !== strpos( $menu, "add_submenu_page( self::PARENT, __( 'Booking portal'" ), 'portal is visible in native navigation' );
}
