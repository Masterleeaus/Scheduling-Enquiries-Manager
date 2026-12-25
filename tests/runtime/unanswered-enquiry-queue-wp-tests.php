<?php
/** Installed WordPress read-only unanswered enquiry queue: synthetic data, no external services. */
global $wpdb;
$company = (int) TZSEM_Scoped_Store::company_id();
$tag = substr( md5( uniqid( '', true ) ), 0, 12 );
$table = TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES );
$triage = TZSEM_Tables::name( TZSEM_Tables::ENQUIRY_TRIAGE );
$previous_user = get_current_user_id();
$previous_get = $_GET;
$ids = array();
$users = array();
$failures = 0;
$http_count = 0;
$mail_count = 0;
$writes = 0;
$check = static function ( $label, $ok ) use ( &$failures ) {
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
    if ( ! $ok ) { ++$failures; }
};
$http = static function () use ( &$http_count ) { ++$http_count; return new WP_Error( 'fixture_no_network' ); };
$mail = static function () use ( &$mail_count ) { ++$mail_count; return false; };
$write_watch = static function ( $sql ) use ( &$writes, $table, $triage ) {
    if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER)\b/i', $sql ) && ( false !== strpos( $sql, $table ) || false !== strpos( $sql, $triage ) ) ) { ++$writes; }
    return $sql;
};
add_filter( 'pre_http_request', $http, PHP_INT_MAX );
add_filter( 'pre_wp_mail', $mail, PHP_INT_MAX );
$create = static function ( $key, $hours, $status = 'new', $state = 'none', $responded = false, $co = null, $intent = 'general' ) use ( $wpdb, $table, $triage, $company, $tag, &$ids ) {
    $co = null === $co ? $company : $co;
    // Give old synthetic cases a valid early date so unrelated historical fixture rows cannot mask them in the 100-row queue.
    $when = gmdate( 'Y-m-d H:i:s', ( $hours >= 24 ? 7 * 86400 : time() ) - $hours * 3600 );
    $id = TZSEM_Lead_Intake::receive( array( 'company_id' => $co, 'name' => 'Queue ' . $tag . ' ' . $key, 'email' => 'queue-' . $key . '-' . $tag . '@example.test', 'enquiry' => 'Opening hours fixture ' . $tag . ' ' . $key ) );
    if ( $id < 1 ) { throw new RuntimeException( 'Could not create fixture' ); }
    $ids[ $key ] = array( 'id' => $id, 'company' => $co );
    $wpdb->update( $table, array( 'received_utc' => $when, 'status' => $status, 'first_response_utc' => $responded ? gmdate( 'Y-m-d H:i:s' ) : null ), array( 'id' => $id, 'company_id' => $co ) );
    if ( 'untriaged' === $state ) { $wpdb->delete( $triage, array( 'company_id' => $co, 'enquiry_id' => $id ) ); }
    else { $wpdb->update( $triage, array( 'spam_state' => $state, 'primary_intent' => $intent ), array( 'company_id' => $co, 'enquiry_id' => $id ) ); }
    return $id;
};
$render = static function ( $filter ) {
    $_GET = array( 'status' => $filter );
    ob_start();
    try { TZSEM_Enquiry_Review::page(); return ob_get_clean(); }
    catch ( Throwable $e ) { ob_end_clean(); throw $e; }
};
try {
    wp_set_current_user( 1 );
    // Fresh installed fixture has no eligible records; no lazy triage table creation is needed.
    $old_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE company_id=%d AND status IN ('new','reviewed') AND (first_response_utc IS NULL OR CAST(first_response_utc AS CHAR) = '0000-00-00 00:00:00') AND received_utc >= '1970-01-01 00:00:00' AND received_utc <= %s", $table, $company, gmdate( 'Y-m-d H:i:s', time() - 86400 ) ) );
    if ( 0 === $old_count ) {
        add_filter( 'query', $write_watch );
        $check( 'fresh empty queue is empty without schema or enquiry writes', array() === TZSEM_Enquiry_Review::unanswered_for_company( $company ) && 0 === $writes );
        remove_filter( 'query', $write_watch );
    }
    $older = $create( 'older', 28 );
    $oldest = $create( 'oldest', 30, 'reviewed' );
    $restored = $create( 'restored', 27, 'new', 'restored', false, null, 'spam' );
    $untriaged = $create( 'untriaged', 26, 'new', 'untriaged' );
    $create( 'recent', 23 );
    $create( 'closed', 40, 'closed' );
    $create( 'replied', 40, 'reviewed', 'none', true );
    $create( 'held', 40, 'new', 'held' );
    $create( 'confirmed', 40, 'new', 'confirmed' );
    $create( 'spam', 40, 'new', 'none', false, null, 'spam' );
    $foreign = $create( 'foreign', 40, 'new', 'none', false, $company + 1000 );
    $legacy = $create( 'legacy-zero', 31 );
    $legacy_held = $create( 'legacy-held', 40, 'new', 'held' );
    $legacy_recent = $create( 'legacy-recent', 23 );
    $legacy_closed = $create( 'legacy-closed', 40, 'closed' );
    // Only the disposable fixture session is allowed to seed legacy zero timestamps.
    // Restore the actual mode before exercising any production query.
    $sql_mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
    if ( ! is_string( $sql_mode ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'Cannot read fixture mode' ); }
    $fixture_mode = implode( ',', array_diff( explode( ',', $sql_mode ), array( 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE' ) ) );
    try {
        if ( false === $wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $fixture_mode ) ) ) { throw new RuntimeException( 'Cannot set fixture mode' ); }
        foreach ( array( $legacy, $legacy_held, $legacy_recent, $legacy_closed, $foreign ) as $legacy_id ) {
            $fixture_company = $legacy_id === $foreign ? $company + 1000 : $company;
            if ( 1 !== $wpdb->update( $table, array( 'first_response_utc' => '0000-00-00 00:00:00' ), array( 'id' => $legacy_id, 'company_id' => $fixture_company ) ) ) {
                throw new RuntimeException( 'Cannot seed legacy response fixture' );
            }
        }
    } finally {
        if ( false === $wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $sql_mode ) ) ) { throw new RuntimeException( 'Cannot restore fixture mode' ); }
    }
    if ( $sql_mode !== $wpdb->get_var( 'SELECT @@SESSION.sql_mode' ) || ! empty( $wpdb->last_error ) ) { throw new RuntimeException( 'Fixture mode not restored' ); }
    $check( 'normal new/reviewed status remains unchanged', in_array( $older, array_map( 'intval', array_column( TZSEM_Enquiry_Review::list_for_company( $company, 'new' ), 'id' ) ), true ) );
    $expected = array( $legacy, $oldest, $older, $restored, $untriaged );
    $owned_ids = array_column( $ids, 'id' );
    $filtered_ids = static function ( $rows ) use ( $owned_ids ) {
        return is_array( $rows ) ? array_values( array_intersect( array_map( 'intval', array_column( $rows, 'id' ) ), $owned_ids ) ) : array();
    };
    add_filter( 'query', $write_watch );
    $rows = TZSEM_Enquiry_Review::unanswered_for_company( $company );
    $check( 'queue exact old open no-reply nonspam records, including untriaged and restored; oldest first', $expected === $filtered_ids( $rows ) );
    $check( 'queue uses hard limit 100', count( TZSEM_Enquiry_Review::unanswered_for_company( $company, 1000 ) ) <= 100 );
    $check( 'explicit requested limit is applied', count( TZSEM_Enquiry_Review::unanswered_for_company( $company, 1 ) ) <= 1 );
    $check( 'foreign direct company selection refused', is_wp_error( TZSEM_Enquiry_Review::unanswered_for_company( $company + 1000 ) ) );
    $html = $render( 'unanswered' );
    $check( 'mounted filter shows queue and honest no-reply-log wording', strpos( $html, 'No reply logged (24+ hours)' ) !== false && strpos( $html, 'does not send messages or prove' ) !== false );
    $visible = array();
    foreach ( $ids as $key => $entry ) { if ( false !== strpos( $html, 'Queue ' . $tag . ' ' . $key ) ) { $visible[] = $entry['id']; } }
    sort( $visible ); $sorted = $expected; sort( $sorted );
    $check( 'mounted queue renders exactly expected local synthetic rows', $visible === $sorted );
    $check( 'no contextual paid availability CTA in local queue', false === strpos( $html, 'contextual-hosted' ) && false === strpos( $html, 'https://titanzero.pro' ) );
    // Simulate unavailable persisted triage evidence rather than treating all rows as safe or the queue as empty.
    $bad_source = static function ( $sql ) use ( $triage ) {
        return false !== strpos( $sql, 'SELECT e.* FROM ' ) && false !== strpos( $sql, $triage ) ? 'SELECT * FROM tzsem_fixture_nonexistent_triage_source' : $sql;
    };
    $old_suppress = $wpdb->suppress_errors( true );
    add_filter( 'query', $bad_source );
    try {
        $check( 'unavailable triage evidence returns explicit failure', is_wp_error( TZSEM_Enquiry_Review::unanswered_for_company( $company ) ) );
        $bad_html = $render( 'unanswered' );
        $check( 'unavailable queue has truthful notice and no customer rows', false !== strpos( $bad_html, 'unanswered enquiry queue is unavailable' ) && false === strpos( $bad_html, 'Queue ' . $tag ) );
    } finally {
        remove_filter( 'query', $bad_source );
        $wpdb->suppress_errors( $old_suppress );
    }

    remove_filter( 'query', $write_watch );

    $staff = wp_create_user( 'queue-staff-' . $tag, wp_generate_password( 20 ), 'staff-' . $tag . '@example.test' );
    $subscriber = wp_create_user( 'queue-subscriber-' . $tag, wp_generate_password( 20 ), 'sub-' . $tag . '@example.test' );
    if ( is_wp_error( $staff ) || is_wp_error( $subscriber ) ) { throw new RuntimeException( 'Could not create fixture users' ); }
    $users = array( $staff, $subscriber );
    $operator = new WP_User( $staff );
    $operator->set_role( 'subscriber' );
    $operator->add_cap( 'tz_sem_access' );
    ( new WP_User( $subscriber ) )->set_role( 'subscriber' );
    wp_set_current_user( $staff );
    $check( 'staff with enquiry capability sees same company, not foreign', $expected === $filtered_ids( TZSEM_Enquiry_Review::unanswered_for_company( $company ) ) && is_wp_error( TZSEM_Enquiry_Review::unanswered_for_company( $company + 1000 ) ) );
    wp_set_current_user( $subscriber );
    $check( 'unprivileged subscriber cannot query the queue', is_wp_error( TZSEM_Enquiry_Review::unanswered_for_company( $company ) ) );
    // Real page capability check must deny before reading/rendering enquiry records.
    $die = static function () { return static function () { throw new RuntimeException( 'fixture_wp_die' ); }; };
    add_filter( 'wp_die_handler', $die );
    try { $render( 'unanswered' ); $check( 'subscriber page denied', false ); }
    catch ( RuntimeException $e ) { $check( 'subscriber page denied', 'fixture_wp_die' === $e->getMessage() ); }
    finally { remove_filter( 'wp_die_handler', $die ); }
    $check( 'queue inspection wrote no enquiry/triage rows', 0 === $writes );
    // Explicit owner log, not a queue GET or an outbound message.
    wp_set_current_user( 1 );
    $first = gmdate( 'Y-m-d H:i:s', time() - 60 );
    $check( 'legacy zero date can be logged once', true === TZSEM_Enquiry_Outcomes::record_first_response( $company, $legacy, $first ) );
    $check( 'second legacy reply cannot overwrite first', false === TZSEM_Enquiry_Outcomes::record_first_response( $company, $legacy, gmdate( 'Y-m-d H:i:s' ) ) );
    $check( 'logged timestamp preserved', $first === $wpdb->get_var( $wpdb->prepare( 'SELECT first_response_utc FROM %i WHERE id = %d AND company_id = %d', $table, $legacy, $company ) ) );
    $check( 'foreign zero date cannot be logged', false === TZSEM_Enquiry_Outcomes::record_first_response( $company, $foreign, $first ) );
    $check( 'foreign zero date remains unchanged', '0000-00-00 00:00:00' === $wpdb->get_var( $wpdb->prepare( 'SELECT CAST(first_response_utc AS CHAR) FROM %i WHERE id = %d AND company_id = %d', $table, $foreign, $company + 1000 ) ) );
    $check( 'logged legacy enquiry leaves unanswered queue', ! in_array( $legacy, $filtered_ids( TZSEM_Enquiry_Review::unanswered_for_company( $company ) ), true ) );
    $check( 'no mail or external HTTP attempted', 0 === $mail_count && 0 === $http_count );
} finally {
    remove_filter( 'query', $write_watch );
    remove_filter( 'pre_http_request', $http, PHP_INT_MAX );
    remove_filter( 'pre_wp_mail', $mail, PHP_INT_MAX );
    $_GET = $previous_get;
    wp_set_current_user( $previous_user );
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( $users as $uid ) { wp_delete_user( $uid ); }
    foreach ( $ids as $entry ) {
        $co = $entry['company']; $id = $entry['id'];
        $wpdb->delete( TZSEM_Local_Audit::table_name(), array( 'company_id' => $co, 'entity_type' => 'enquiry', 'entity_id' => $id ) );
        $wpdb->delete( $triage, array( 'company_id' => $co, 'enquiry_id' => $id ) );
        $wpdb->delete( $table, array( 'company_id' => $co, 'id' => $id ) );
    }
}
if ( $failures ) { exit( 1 ); }
