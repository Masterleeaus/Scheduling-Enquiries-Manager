<?php
/**
 * The public enquiry form's consent line (owner decision 2026-12-23): the approved wording, with no placeholder tag.
 */
require_once __DIR__ . '/wp-stubs.php';

function tzsem_test_enquiry_consent_text() {
	$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-lead-intake.php' );
	tzsem_assert( false !== strpos( $src, "\$default = 'I agree that my details may be used to reply to this enquiry.';" ), 'the consent line uses the approved wording' );
	tzsem_assert( false === strpos( $src, '[PLACEHOLDER' ), 'the enquiry form code carries no placeholder tag' );
	tzsem_assert( false !== strpos( $src, "apply_filters( 'tzsem_enquiry_consent_text', \$default )" ), 'a site can still change the wording with its filter' );
}

// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure (issue #192).
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
