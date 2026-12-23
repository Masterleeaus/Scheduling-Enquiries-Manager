<?php
/** Actual disposable WP connection fault: lock ownership lost just before insert. */
if ( 'true' !== getenv( 'TZSEM_DEDUPE_DISPOSABLE' ) || ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb;
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-capacity-lock.php';
$company = (int) TZSEM_Scoped_Store::company_id();
$table = TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES );
$email = 'dedupe-lost-owner-' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '@example.test';
$lost = false;
$inject = static function ( $sql ) use ( $wpdb, $company, $table, &$lost ) {
    if ( ! $lost && preg_match( '/^INSERT INTO\s+`?' . preg_quote( $table, '/' ) . '`?\s/i', $sql ) ) {
        $lost = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', TZSEM_Capacity_Lock::name( $wpdb, $company, 'enquiry-intake' ) ) );
    }
    return $sql;
};
add_filter( 'query', $inject );
$id = TZSEM_Lead_Intake::receive( array( 'company_id' => $company, 'name' => 'Synthetic lost lock', 'email' => $email, 'enquiry' => 'Opening hours?' ) );
remove_filter( 'query', $inject );
$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=%d AND email=%s', $table, $company, $email ) );
if ( ! $lost || 0 !== $id || 0 !== $rows ) { echo "FAIL lost intake ownership was not refused\n"; exit( 1 ); }
echo "PASS lost actual DB lock ownership refuses insert (no rows)\n";
