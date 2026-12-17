<?php
/** Source regression checks; actual handlers retain their existing runtime tests. */
function tzsem_test_quick_setup_provisioning() {
    $root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/';
    $onboarding = (string) file_get_contents( $root . 'addons/core/onboarding.addon.php' );
    $menu = (string) file_get_contents( $root . 'includes/class-tzsem-admin-menu.php' );
    $list = (string) file_get_contents( $root . 'tzsem-admin-int-list.inc.php' );
    tzsem_assert( false !== strpos( $onboarding, 'TZSEM_Admin_Menu::render_service_create_form(' ), 'setup reuses the service creator' );
    tzsem_assert( false !== strpos( $onboarding, "wp_nonce_field( 'tz_sem_actions_list', 'anonce' )" ), 'calendar creation uses native nonce' );
    tzsem_assert( false !== strpos( $list, 'tzsem_return_setup' ), 'native calendar handler returns to setup' );
    tzsem_assert( false !== strpos( $menu, 'self::render_service_create_form( $service_targets )' ), 'Services uses the same form' );
    tzsem_assert( false !== strpos( $onboarding, 'TZSEM_Setup_Checklist::evaluate(' ), 'setup reads authoritative checklist' );
}
