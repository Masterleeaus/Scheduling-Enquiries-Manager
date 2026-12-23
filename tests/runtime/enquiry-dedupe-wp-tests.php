<?php
/** Installed WordPress local intake duplicate identity, with synthetic data and no real egress. */
global $wpdb;
$company = (int) TZSEM_Scoped_Store::company_id();
$tag = substr( md5( uniqid( '', true ) ), 0, 12 );
$ids = array();
$failures = 0;
$baseline = 'true' === getenv( 'TZSEM_DEDUPE_BASELINE' );
$check = static function ( $label, $ok ) use ( &$failures ) {
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
    if ( ! $ok ) { ++$failures; }
};
$mail = static function () { return false; };
$http = static function () { return new WP_Error( 'fixture_no_network' ); };
add_filter( 'pre_wp_mail', $mail, PHP_INT_MAX );
add_filter( 'pre_http_request', $http, PHP_INT_MAX );
$base = array( 'company_id' => $company, 'name' => 'Fixture ' . $tag, 'email' => 'fixture-' . $tag . '@example.test', 'phone' => '0400000001', 'preferred_contact' => 'phone', 'source' => 'builder-form', 'campaign_id' => 8, 'campaign_title' => 'Fixture campaign', 'enquiry' => 'Please provide opening hours ' . $tag );
$send = static function ( $changes = array() ) use ( $base, &$ids ) {
    $record = array_merge( $base, $changes );
    $id = TZSEM_Lead_Intake::receive( $record );
    if ( $id > 0 ) { $ids[ $record['company_id'] . ':' . $id ] = array( $record['company_id'], $id ); }
    return $id;
};
try {
    $first = $send();
    $check( 'first genuine local enquiry is stored', $first > 0 );
    $check( 'identical replay returns same id', $first === $send() );
    foreach ( array(
        'phone' => '0400000002',
        'preferred_contact' => 'email',
        'source' => 'website-form',
        'campaign_id' => 9,
        'campaign_title' => 'Changed campaign',
        'privacy_consent_utc' => gmdate( 'Y-m-d H:i:s' ),
    ) as $field => $value ) {
        $changed = $send( array( $field => $value ) );
        $check( 'changed ' . $field . ' is retained as distinct request', $changed > 0 && $changed !== $first && $changed === $send( array( $field => $value ) ) );
    }
    $with_consent = $send( array( 'privacy_consent_utc' => gmdate( 'Y-m-d H:i:s' ) ) );
    $check( 'consented retry with a new timestamp keeps its consented record', $with_consent > 0 && $with_consent !== $first && $with_consent === $send( array( 'privacy_consent_utc' => gmdate( 'Y-m-d H:i:s', time() + 1 ) ) ) );
    $other = $send( array( 'company_id' => $company + 1000 ) );
    $check( 'other company does not match prior enquiry', $other > 0 && $other !== $first );
    $stored = $wpdb->get_row( $wpdb->prepare( 'SELECT phone, privacy_consent_utc FROM %i WHERE company_id=%d AND id=%d', TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES ), $company, $send( array( 'phone' => '0400000002' ) ) ) );
    $check( 'new contact details actually persisted', $stored && '0400000002' === $stored->phone );
    $wpdb->update( TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES ), array( 'created' => '2000-01-01 00:00:00' ), array( 'company_id' => $company, 'id' => $first ) );
    $later = $send();
    $check( 'same request outside dedupe window becomes a new enquiry', $later > 0 && $later !== $first );
} finally {
    remove_filter( 'pre_wp_mail', $mail, PHP_INT_MAX );
    remove_filter( 'pre_http_request', $http, PHP_INT_MAX );
    foreach ( $ids as $entry ) {
        list( $co, $id ) = $entry;
        $wpdb->delete( TZSEM_Local_Audit::table_name(), array( 'company_id' => $co, 'entity_type' => 'enquiry', 'entity_id' => $id ) );
        $wpdb->delete( TZSEM_Tables::name( TZSEM_Tables::ENQUIRY_TRIAGE ), array( 'company_id' => $co, 'enquiry_id' => $id ) );
        $wpdb->delete( TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES ), array( 'company_id' => $co, 'id' => $id ) );
    }
}
if ( $baseline ) { if ( $failures < 1 ) { exit( 1 ); } echo 'PASS reproduced baseline duplicate identity loss' . "\n"; }
elseif ( $failures ) { exit( 1 ); }
