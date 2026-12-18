<?php
// In-memory option fixture for offline connector tests only; the entitlement harness
// independently verifies the signed response that creates this cache and site pin.
$tzsem_test_paid_inc = dirname( __DIR__, 3 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
require_once $tzsem_test_paid_inc . 'class-tzsem-local-business.php';
require_once $tzsem_test_paid_inc . 'class-tzsem-ai-services.php';
require_once $tzsem_test_paid_inc . 'class-tzsem-central-entitlements.php';

function tzsem_fixture_verified_paid_plan( $site ) {
    update_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, $site );
    update_option( TZSEM_AI_Services::OPTION, array(
        'schema_version' => 1,
        'company_id' => TZSEM_Local_Business::id(),
        'state' => 'active',
        'entitlements' => array( 'assistant' ),
        'expires_at' => time() + 3600,
        'source' => 'central',
    ) );
}
