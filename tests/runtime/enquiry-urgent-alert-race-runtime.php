<?php
/**
 * Separate disposable WP CLI processes: two distinct urgent enquiries, one mail attempt.
 * Run only on an isolated synthetic site. Concurrent processes share TZSEM_URGENT_ALERT_FIXTURE_DIR.
 */
if ( 'true' !== getenv( 'TZSEM_URGENT_ALERT_DISPOSABLE' ) || ! defined( 'ABSPATH' ) ) { exit( 1 ); }
$dir = getenv( 'TZSEM_URGENT_ALERT_FIXTURE_DIR' );
$worker = getenv( 'TZSEM_URGENT_ALERT_WORKER' );
if ( ! is_dir( $dir ) || ! in_array( $worker, array( 'a', 'b' ), true ) ) { exit( 1 ); }
add_filter( 'pre_http_request', static function () { return new WP_Error( 'fixture_no_network' ); }, PHP_INT_MAX );
add_filter( 'pre_wp_mail', static function ( $result, $mail ) use ( $dir, $worker ) {
    // Allow both workers to reach the old pre-send race, but never send a real email.
    file_put_contents( $dir . '/mail-' . $worker, 'attempt' );
    $deadline = microtime( true ) + 3;
    while ( ! file_exists( $dir . '/mail-' . ( 'a' === $worker ? 'b' : 'a' ) ) && microtime( true ) < $deadline ) { usleep( 50000 ); }
    return true;
}, PHP_INT_MAX, 2 );
$company = (int) TZSEM_Scoped_Store::company_id();
file_put_contents( $dir . '/ready-' . $worker, 'ready' );
$deadline = microtime( true ) + 10;
while ( ! file_exists( $dir . '/ready-' . ( 'a' === $worker ? 'b' : 'a' ) ) && microtime( true ) < $deadline ) { usleep( 50000 ); }
$id = TZSEM_Lead_Intake::receive( array(
    'company_id' => $company,
    'name' => 'Fixture ' . $worker,
    'email' => 'fixture-' . $worker . '@example.test',
    'enquiry' => 'This is urgent, the pipe has burst. Synthetic fixture ' . $worker,
) );
$triage = TZSEM_Enquiry_Triage::map_for_company( $company, array( $id ) );
if ( $id < 1 || empty( $triage[ $id ] ) || 'urgent' !== $triage[ $id ]->urgency ) { echo "FAIL worker did not retain urgent enquiry\n"; exit( 1 ); }
echo "PASS worker retained urgent enquiry\n";
