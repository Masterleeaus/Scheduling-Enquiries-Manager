<?php
/** Actual installed WordPress/InnoDB policy+audit atomicity. No external services. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb;
$PS = 'TZSEM_Location_Policy_Store';
wp_set_current_user( 1 );
$co = 'policy-' . bin2hex( random_bytes( 6 ) );
$rules_key = $PS::RULES_PREFIX . $co;
$log_key = $PS::LOG_PREFIX . $co;
$rule = static function( $id ) use ( $co ) { return array( 'id' => $id, 'company_id' => $co, 'location_id' => '*', 'services' => array( '*' ), 'min_amount_minor' => null, 'action' => 'require_approval', 'staff_ids' => array(), 'enabled' => true ); };
$rules = array( $rule( 'r1' ), $rule( 'r2' ) );
$ok_count = 0;
$check = static function( $ok, $label ) use ( &$ok_count ) { if ( ! $ok ) { throw new RuntimeException( $label ); } ++$ok_count; echo "PASS {$label}\n"; };
$enabled = static function() use ( $PS, $co ) { return array_column( $PS::rules( $co ), 'enabled' ); };
$log = static function() use ( $PS, $co ) { return $PS::log( $co ); };
$http = 0;
$deny_http = static function() use ( &$http ) { ++$http; return new WP_Error( 'fixture_blocked', 'No external traffic' ); };
add_filter( 'pre_http_request', $deny_http, PHP_INT_MAX );
try {
    $PS::save_rules( $co, $rules );
    update_option( $log_key, array(), false );
    $check( array( true, true ) === $enabled() && array() === $log(), 'fixture has original rules and empty audit' );
    // Simulate a failed storage statement at the actual WordPress query boundary.
    foreach ( array( $rules_key, $log_key ) as $target ) {
        $blocked = 0;
        $fault = static function( $sql ) use ( $wpdb, $target, &$blocked ) {
            if ( 0 === stripos( $sql, 'UPDATE' ) && false !== strpos( $sql, $target ) ) {
                ++$blocked; return "UPDATE `{$wpdb->options}` SET option_value=option_value WHERE 1=0";
            }
            return $sql;
        };
        add_filter( 'query', $fault );
        try { $result = $PS::bulk_set_enabled( $co, 1, array( 'r1' ), false, 100 ); }
        finally { remove_filter( 'query', $fault ); }
        $check( 1 === $blocked && ! $result['ok'] && 'policy_write_failed' === $result['code'] && array( true, true ) === $enabled() && array() === $log(), 'forced write failure leaves both original rules and audit unchanged: ' . ( $target === $rules_key ? 'rule' : 'audit' ) );
    }
    // An actual independent MySQL connection commits a disjoint change between
    // the first request's live reads and its CAS. Both changes must survive.
    $other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
    $other->set_prefix( $wpdb->base_prefix );
    $other->set_blog_id( get_current_blog_id() );
    $first = $wpdb;
    $check( $other->options === $first->options && (string) $other->get_var( 'SELECT CONNECTION_ID()' ) !== (string) $first->get_var( 'SELECT CONNECTION_ID()' ), 'independent connection targets the same site options table' );
    $interleaved = null; $busy = false; $attempts = 0;
    $interleave = static function( $sql ) use ( $PS, $co, $first, $other, $rules_key, &$busy, &$interleaved, &$attempts ) {
        if ( 0 === stripos( $sql, 'UPDATE' ) && false !== strpos( $sql, ' AS policy JOIN ' ) && false !== strpos( $sql, $rules_key ) && ! $busy ) {
            ++$attempts;
            if ( null === $interleaved ) {
                $busy = true;
                $GLOBALS['wpdb'] = $other;
                try { $interleaved = $PS::bulk_set_enabled( $co, 2, array( 'r2' ), false, 101 ); }
                finally { $GLOBALS['wpdb'] = $first; $busy = false; }
            }
        }
        return $sql;
    };
    add_filter( 'query', $interleave );
    try { $result = $PS::bulk_set_enabled( $co, 1, array( 'r1' ), false, 102 ); }
    finally { remove_filter( 'query', $interleave ); $other->close(); }
    $events = $log();
    $retry_state = array( 'attempts' => $attempts, 'interleaved' => $interleaved, 'result' => $result, 'enabled' => $enabled(), 'events' => $events );
    $check( 2 === $attempts && ! empty( $interleaved['ok'] ) && $result['ok'] && array( false, false ) === $enabled(), 'independent connection interleaving triggers CAS retry, both changes survive: ' . wp_json_encode( $retry_state ) );
    $check( 2 === count( $events ) && array( 'r1' ) === $events[0]['rule_ids'] && 1 === $events[0]['actor_id'] && array( 'r2' ) === $events[1]['rule_ids'] && 2 === $events[1]['actor_id'], 'both committed revisions have exactly their own audit entry' );
    $check( ! $PS::bulk_set_enabled( $co, 1, array( 'r1', 'unknown' ), true, 103 )['ok'] && array( false, false ) === $enabled() && 2 === count( $log() ), 'unknown selection changes neither rule nor audit' );
    // Simulate another independent connection committing the exact same revision
    // and operation before our first CAS: the verified pair is already complete.
    $other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
    $other->set_prefix( $first->base_prefix );
    $other->set_blog_id( get_current_blog_id() );
    $same = null; $busy = false; $attempts = 0;
    $same_interleave = static function( $sql ) use ( $PS, $co, $first, $other, $rules_key, &$busy, &$same, &$attempts ) {
        if ( 0 === stripos( $sql, 'UPDATE' ) && false !== strpos( $sql, ' AS policy JOIN ' ) && false !== strpos( $sql, $rules_key ) && ! $busy ) {
            ++$attempts;
            if ( null === $same ) {
                $busy = true; $GLOBALS['wpdb'] = $other;
                try { $same = $PS::bulk_set_enabled( $co, 1, array( 'r1' ), true, 104 ); }
                finally { $GLOBALS['wpdb'] = $first; $busy = false; }
            }
        }
        return $sql;
    };
    add_filter( 'query', $same_interleave );
    try { $result = $PS::bulk_set_enabled( $co, 1, array( 'r1' ), true, 104 ); }
    finally { remove_filter( 'query', $same_interleave ); $other->close(); }
    $check( 1 === $attempts && ! empty( $same['ok'] ) && $result['ok'] && array( true, false ) === $enabled() && 3 === count( $log() ), 'identical concurrent committed pair is verified without appending duplicate audit' );

    delete_option( $log_key );
    $result = $PS::bulk_set_enabled( $co, 1, array( 'r1' ), false, 105 );
    $check( $result['ok'] && array( false, false ) === $enabled() && 1 === count( $log() ), 'legacy missing audit initializes then commits exact change and receipt' );
    $check( 0 === $http, 'zero external HTTP attempts' );
} finally {
    remove_filter( 'pre_http_request', $deny_http, PHP_INT_MAX );
    delete_option( $rules_key ); delete_option( $log_key );
}
echo "Summary (location-policy-atomic-wp): {$ok_count} passed, 0 failed\n";
