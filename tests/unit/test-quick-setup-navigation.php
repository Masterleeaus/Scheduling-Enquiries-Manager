<?php
/** Quick setup is additive, local-first and does not mark a site as launched. */
function tzsem_test_quick_setup_navigation() {
    $root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/';
    $src = (string) file_get_contents( $root . 'addons/core/onboarding.addon.php' );
    $page = (string) file_get_contents( $root . 'includes/class-tzsem-setup-page.php' );
    tzsem_assert( false !== strpos( $src, "const QUICK_DRAFT = 'tzsem_quick_setup_v1'" ), 'quick draft is separate from advanced draft' );
    tzsem_assert( false !== strpos( $page, 'step=quick' ), 'Get started links to quick setup' );
    tzsem_assert( false !== strpos( $src, 'hash_equals( $revision,' ), 'stale quick review is rejected' );
    tzsem_assert( false !== strpos( $src, 'Preview and publish booking portal' ), 'launch links to existing publish workflow' );
    tzsem_assert( false !== strpos( $src, 'Saving setup does not publish a page or prove booking works.' ), 'configuration is not presented as launch certification' );
}
