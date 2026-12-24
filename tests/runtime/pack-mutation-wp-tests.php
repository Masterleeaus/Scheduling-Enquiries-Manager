<?php
/**
 * Disposable installed-WordPress pack mutation checks. Run with wp eval-file --user=1.
 * No remote service or real catalogue integration is invoked.
 */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
wp_set_current_user( 1 );
global $wpdb;
$company = TZSEM_Scoped_Store::company_id();
if ( $company < 1 || ! class_exists( 'TZSEM_Pack_Mutation' ) || ! class_exists( 'TZSEM_Vertical_Packs' ) ) { echo "FAIL pack fixture setup\n"; exit( 1 ); }
$passes = 0;
$fails = 0;
$check = static function ( $name, $ok ) use ( &$passes, &$fails ) {
    if ( $ok ) { ++$passes; } else { ++$fails; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
};
$keys = array_merge( TZSEM_Pack_Mutation::KEYS, array( TZSEM_Pack_Mutation::CLAIM_KEY, 'tz_sem_ai_greeting' ) );
$names = array();
$backup = array();
TZSEM_Scoped_Store::migrate_company( $company );
foreach ( $keys as $key ) {
    $name = TZSEM_Scoped_Store::option_name( $key, $company );
    $names[$key] = $name;
    $backup[$key] = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name=%s", $name ), ARRAY_A );
}
$http_guard = static function () { return new WP_Error( 'fixture_no_http', 'No network calls in pack fixture' ); };
add_filter( 'pre_http_request', $http_guard, PHP_INT_MAX );
$hooks = array( 'tzsem_pack_catalog_items', 'tzsem_pack_catalog_items_removed', 'tzsem_vertical_pack_installed', 'tzsem_vertical_pack_uninstalled' );
foreach ( $hooks as $hook ) { remove_all_actions( $hook ); } // Disposable WP-CLI process only.
$counts = array_fill_keys( $hooks, 0 );
foreach ( $hooks as $hook ) { add_action( $hook, static function () use ( &$counts, $hook ) { ++$counts[$hook]; }, 1 ); }
$set = static function ( $key, $value ) use ( $names ) { update_option( $names[$key], $value, false ); };
$reset = static function () use ( $keys, $names, $set, &$counts ) {
    foreach ( $keys as $key ) { delete_option( $names[$key] ); }
    foreach ( array( 'tz_sem_installed_packs', 'tz_sem_pack_vars', 'tz_sem_pack_edits', 'tz_sem_pack_kb', 'tz_sem_user_packs', 'tz_sem_business_profile' ) as $key ) { $set( $key, array() ); }
    $set( 'tz_sem_ai_services', '' );
    $set( 'tz_sem_ai_system_prompt', '' );
    foreach ( $counts as $hook => $n ) { $counts[$hook] = 0; }
};
try {
    $reset();
    $read_empty = TZSEM_Pack_Mutation::run( 'fixture', '', static function ( $ctx ) {
        return '' === $ctx->read( 'tz_sem_ai_system_prompt', 'missing' ) && $ctx->write( 'tz_sem_ai_system_prompt', '' );
    } );
    $check( 'existing empty prompt is distinct from missing', true === $read_empty );

    $set( 'tz_sem_installed_packs', array( 'cleaning' => array( 'id'=>'cleaning', 'name'=>'Legacy', 'catalog'=>1 ) ) );
    $set( 'tz_sem_ai_system_prompt', '<!-- pack:cleaning -->' . "\nOld prompt and owner text" );
    $set( 'tz_sem_pack_edits', array( 'cleaning' => array( 'kb'=>array( 0=>array( 'a'=>'old' ) ) ) ) );
    $check( 'canonical alias reflects raw installed identity', TZSEM_Vertical_Packs::is_installed( 'residential' ) );
    $legacy_edits = array( 'kb'=>array( 0=>array( 'a'=>'old' ) ) );
    $check( 'canonical alias reads unambiguous legacy edit without migrating stored ownership', $legacy_edits === TZSEM_Vertical_Packs::edits( 'residential' ) && $legacy_edits === TZSEM_Vertical_Packs::edits( 'cleaning' ) && array( 'cleaning'=>$legacy_edits ) === TZSEM_Vertical_Packs::edits() );
    $check( 'same alias install denied and no hook', is_wp_error( TZSEM_Vertical_Packs::install_pack( 'residential' ) ) && 0 === array_sum( $counts ) );
    $check( 'legacy uninstall refuses ambiguous prompt/catalogue ownership', false === TZSEM_Vertical_Packs::uninstall_pack( 'residential' ) && 0 === array_sum( $counts ) && isset( TZSEM_Vertical_Packs::installed()['cleaning'] ) );
    $check( 'explicit alias edit clear removes all equivalent edits', true === TZSEM_Vertical_Packs::save_edits( 'residential', array() ) && array() === TZSEM_Vertical_Packs::edits() );

    $divergent = array( 'cleaning'=>array( 'kb'=>array( 0=>array( 'a'=>'old' ) ) ), 'residential'=>array( 'kb'=>array( 0=>array( 'a'=>'new' ) ) ) );
    $set( 'tz_sem_pack_edits', $divergent );
    $check( 'divergent legacy and canonical edits cannot be cleared by alias reset', is_wp_error( TZSEM_Vertical_Packs::save_edits( 'residential', array() ) ) && $divergent === TZSEM_Vertical_Packs::edits() && 0 === array_sum( $counts ) );
    $set( 'tz_sem_installed_packs', array() );
    $set( 'tz_sem_ai_system_prompt', '' );
    $check( 'divergent aliases block first install without any dispatch or local change', is_wp_error( TZSEM_Vertical_Packs::install_pack( 'residential' ) ) && array() === TZSEM_Vertical_Packs::installed() && $divergent === TZSEM_Vertical_Packs::edits() && 0 === array_sum( $counts ) );
    $called = false;
    $wizard_conflict = TZSEM_Vertical_Packs::prepare_install( 'residential', null, static function () use ( &$called ) { $called = true; return array(); } );
    $check( 'divergent aliases block wizard before details callback', is_wp_error( $wizard_conflict ) && ! $called && $divergent === TZSEM_Vertical_Packs::edits() && 0 === array_sum( $counts ) );

    $reset();
    $set( 'tz_sem_installed_packs', 'corrupt scalar' );
    $check( 'malformed installed state cannot be overwritten or dispatched', is_wp_error( TZSEM_Vertical_Packs::install_pack( 'residential' ) ) && 'corrupt scalar' === TZSEM_Scoped_Store::get( 'tz_sem_installed_packs', '' ) && 0 === array_sum( $counts ) );
    $reset();
    $set( 'tz_sem_pack_edits', 'not serialized array' );
    $check( 'malformed edits cannot be overwritten', is_wp_error( TZSEM_Vertical_Packs::save_edits( 'residential', array() ) ) && 'not serialized array' === TZSEM_Scoped_Store::get( 'tz_sem_pack_edits', '' ) );
    $reset();
    $registration = static function () { return array( array( 'id'=>'fixture-dupe', 'name'=>'First' ), array( 'id'=>'fixture-dupe', 'name'=>'Second' ) ); };
    add_filter( 'tzsem_vertical_packs_register', $registration );
    $dupe = TZSEM_Vertical_Packs::available()['fixture-dupe'] ?? array();
    $check( 'duplicate registered identity preserves first and blocks mutation', 'First' === ( $dupe['name'] ?? '' ) && ! empty( $dupe['ownership_conflict'] ) && is_wp_error( TZSEM_Vertical_Packs::install_pack( 'fixture-dupe' ) ) && 0 === array_sum( $counts ) );
    $set( 'tz_sem_user_packs', array( 'fixture-dupe'=>array( 'id'=>'fixture-dupe','name'=>'Uploaded' ) ) );
    $check( 'registered and uploaded identity collision refuses install', is_wp_error( TZSEM_Vertical_Packs::install_pack( 'fixture-dupe' ) ) && 0 === array_sum( $counts ) );
    remove_filter( 'tzsem_vertical_packs_register', $registration );
    $set( 'tz_sem_installed_packs', array( 'cleaning'=>array( 'id'=>'cleaning' ), 'residential'=>array( 'id'=>'residential' ) ) );
    $check( 'dual raw alias ownership refuses edit mutation', is_wp_error( TZSEM_Vertical_Packs::save_edits( 'residential', array() ) ) && array() === TZSEM_Vertical_Packs::edits() );
    $reset();
    $malformed_upload = array( 'fixture-shadow'=>array( 'id'=>'fixture-shadow', 'name'=>'' ) );
    $set( 'tz_sem_user_packs', $malformed_upload );
    $valid_extension = static function () { return array( array( 'id'=>'fixture-shadow','name'=>'Valid extension' ) ); };
    add_filter( 'tzsem_vertical_packs_register', $valid_extension );
    $available_shadow = TZSEM_Vertical_Packs::available()['fixture-shadow'] ?? array();
    $check( 'malformed uploaded identity cannot be shadowed by a valid extension', ! empty( $available_shadow['ownership_conflict'] ) && is_wp_error( TZSEM_Vertical_Packs::install_pack( 'fixture-shadow' ) ) && $malformed_upload === TZSEM_Scoped_Store::get( 'tz_sem_user_packs', array() ) && 0 === array_sum( $counts ) );
    remove_filter( 'tzsem_vertical_packs_register', $valid_extension );
    $reset();
    $nested_vars = array( 'price_note'=>array( 'bad' ) );
    $set( 'tz_sem_pack_vars', $nested_vars );
    $safe_vars = TZSEM_Vertical_Packs::vars();
    $check( 'malformed nested vars read safely and block any install', is_string( $safe_vars['price_note'] ?? null ) && is_wp_error( TZSEM_Vertical_Packs::install_pack( 'residential' ) ) && $nested_vars === TZSEM_Scoped_Store::get( 'tz_sem_pack_vars', array() ) && 0 === array_sum( $counts ) );
    $reset();
    $nested_edits = array( 'residential'=>array( 'kb'=>array( 0=>array( 'a'=>array( 'bad' ) ) ) ) );
    $set( 'tz_sem_pack_edits', $nested_edits );
    $check( 'malformed nested edits are not applied or overwritten', is_wp_error( TZSEM_Vertical_Packs::install_pack( 'residential' ) ) && $nested_edits === TZSEM_Scoped_Store::get( 'tz_sem_pack_edits', array() ) && 0 === array_sum( $counts ) );
    $reset();
    $bad_fields = array(
        array( 'extra_prompt'=>array( 'bad' ) ),
        array( 'service_types'=>array( array( 'bad' ) ) ),
        array( 'kb'=>array( array( 'q'=>array( 'bad' ), 'a'=>'A' ) ) ),
        array( 'catalog'=>array( array( 'sku'=>array( 'bad' ), 'label'=>'Price' ) ) ),
        array( 'catalog'=>array( array( 'sku'=>'BAD', 'label'=>array( 'bad' ) ) ) ),
    );
    foreach ( $bad_fields as $bad ) {
        $entry = array_merge( array( 'id'=>'fixture-invalid', 'name'=>'Invalid shape' ), $bad );
        $provider = static function () use ( $entry ) { return array( $entry ); };
        add_filter( 'tzsem_vertical_packs_register', $provider );
        $ok = is_wp_error( TZSEM_Vertical_Packs::install_pack( 'fixture-invalid' ) ) && 0 === array_sum( $counts ) && array() === TZSEM_Vertical_Packs::installed();
        remove_filter( 'tzsem_vertical_packs_register', $provider );
        $check( 'malformed registered field is refused before application: ' . implode( ',', array_keys( $bad ) ), $ok );
    }
    $reset();
    $set( 'tz_sem_business_profile', array( 'name'=>'Existing', 'services'=>'Unrelated existing service' ) );
    $wizard_observed = false;
    $wizard_hook = static function () use ( &$wizard_observed ) {
        $services = TZSEM_Scoped_Store::get( 'tz_sem_ai_services', '' );
        $wizard_observed = false !== strpos( $services, 'Unrelated existing service' ) && false !== strpos( $services, 'Selected wizard service' ) &&
            is_wp_error( TZSEM_Vertical_Packs::install_pack( 'commercial-office' ) );
    };
    add_action( 'tzsem_vertical_pack_installed', $wizard_hook, 2 );
    $wizard = new ReflectionMethod( 'TZSEM_Onboarding', 'apply_pack_details' );
    $wizard->setAccessible( true );
    $wizard_result = TZSEM_Vertical_Packs::prepare_install( 'residential', null, static function ( $ctx ) use ( $wizard ) {
        return $wizard->invokeArgs( null, array( $ctx, array( 'business_name'=>'Wizard' ), array( array( 'name'=>'Selected wizard service' ) ) ) );
    } );
    remove_action( 'tzsem_vertical_pack_installed', $wizard_hook, 2 );
    $check( 'wizard profile and selected services confirmed before hook; unrelated services retained', is_array( $wizard_result ) && $wizard_observed && 1 === $counts['tzsem_vertical_pack_installed'] );

    $reset();
    $pack = TZSEM_Vertical_Packs::available()['residential'];
    $set( 'tz_sem_ai_system_prompt', 'Existing owner prompt.' );
    $owned_kb = array( 'residential'=>array( 'owner note'=>'Do not remove' ) );
    $set( 'tz_sem_pack_kb', $owned_kb );
    $install_hook_state = false;
    $observer = static function ( $id ) use ( &$install_hook_state ) { $install_hook_state = isset( TZSEM_Vertical_Packs::installed()[$id] ); };
    add_action( 'tzsem_vertical_pack_installed', $observer, 2, 1 );
    $result = TZSEM_Vertical_Packs::install_pack( 'residential' );
    $check( 'new install confirms local ownership before installed hook', is_array( $result ) && ! empty( $result['ok'] ) && $install_hook_state );
    remove_action( 'tzsem_vertical_pack_installed', $observer, 2 );
    $meta = TZSEM_Vertical_Packs::installed()['residential'] ?? array();
    $check( 'new install stores immutable ownership snapshot', 1 === ( $meta['ownership_version'] ?? null ) && is_array( $meta['pack_snapshot'] ?? null ) );
    $prompt = TZSEM_Scoped_Store::get( 'tz_sem_ai_system_prompt', '' );
    $set( 'tz_sem_ai_system_prompt', $prompt . "\nOwner appended text." );
    $check( 'new uninstall removes exact owned block only', true === TZSEM_Vertical_Packs::uninstall_pack( 'residential' ) && "Existing owner prompt.\nOwner appended text." === TZSEM_Scoped_Store::get( 'tz_sem_ai_system_prompt', '' ) );
    $check( 'pre-existing unowned KB bytes remain unchanged', $owned_kb === TZSEM_Scoped_Store::get( 'tz_sem_pack_kb', array() ) );

    $reset();
    $other_db = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
    $other_db->suppress_errors( true );
    $set( 'tz_sem_business_profile', array( 'name'=>'Before' ) );
    $stale = TZSEM_Pack_Mutation::run( 'fixture_stale', '', static function ( $ctx ) use ( $other_db, $wpdb, $names ) {
        $ctx->read( 'tz_sem_business_profile' );
        $other_db->query( $other_db->prepare( "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s", maybe_serialize( array( 'name'=>'Concurrent' ) ), $names['tz_sem_business_profile'] ) );
        return $ctx->write( 'tz_sem_business_profile', array( 'name'=>'Stale' ) );
    } );
    $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $names['tz_sem_business_profile'] ) );
    $check( 'stale CAS cannot overwrite independent changed profile', is_wp_error( $stale ) && array( 'name'=>'Concurrent' ) === maybe_unserialize( $raw ) );
    $status = TZSEM_Pack_Mutation::recovery_status();
    $check( 'failed CAS retains durable claim', is_array( $status ) && '' !== $status['fingerprint'] );
    $check( 'surviving claim denies later pack mutations', is_wp_error( TZSEM_Vertical_Packs::install_pack( 'residential' ) ) && 0 === array_sum( $counts ) );
    $check( 'unrelated greeting read/write remains available', true === TZSEM_Scoped_Store::update( 'tz_sem_ai_greeting', 'Pack fixture greeting', $company ) || 'Pack fixture greeting' === TZSEM_Scoped_Store::get( 'tz_sem_ai_greeting', '', $company ) );
    $fingerprint = $status['fingerprint'];
    $nonce = wp_create_nonce( 'pack_reconcile_' . $fingerprint );
    $method = $_SERVER['REQUEST_METHOD'] ?? null;
    foreach ( array( 'GET', 'post', ' POST ', "POST\n", array( 'POST' ), 'P<b></b>OST' ) as $bad_method ) {
        $_SERVER['REQUEST_METHOD'] = $bad_method;
        $check( 'malformed recovery method preserves exact claim and has no effects', is_wp_error( TZSEM_Pack_Mutation::reconcile( $fingerprint, $nonce, true ) ) && $status === TZSEM_Pack_Mutation::recovery_status() && 0 === array_sum( $counts ) );
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $check( 'forged nonce recovery rejected', is_wp_error( TZSEM_Pack_Mutation::reconcile( $fingerprint, 'invalid', true ) ) );
    $check( 'unchecked recovery rejected', is_wp_error( TZSEM_Pack_Mutation::reconcile( $fingerprint, $nonce, false ) ) );
    $check( 'owner recovery clears claim without dispatch', true === TZSEM_Pack_Mutation::reconcile( $fingerprint, $nonce, true ) && null === TZSEM_Pack_Mutation::recovery_status() && 0 === array_sum( $counts ) );
    if ( null === $method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $method; }

    // An independent WP CLI process holds the actual database lock inside a synthetic install hook.
    $reset();
    $dir = sys_get_temp_dir() . '/tzsem-pack-' . bin2hex( random_bytes( 8 ) );
    $other_company = $company + 1000;
    $other_name = TZSEM_Scoped_Store::option_name( 'tz_sem_pack_vars', $other_company );
    $other_backup = $wpdb->get_row( $wpdb->prepare( "SELECT option_value,autoload FROM {$wpdb->options} WHERE option_name=%s", $other_name ), ARRAY_A );
    $process = null;
    $pipes = array();
    try {
        if ( ! function_exists( 'proc_open' ) || ! mkdir( $dir, 0700 ) || ! isset( $_SERVER['argv'][0] ) ) { throw new RuntimeException( 'child fixture unavailable' ); }
        file_put_contents( $dir . '/fixture', 'disposable' );
        $env = getenv();
        $env['TZSEM_PACK_FIXTURE_CHILD'] = '1';
        $env['TZSEM_PACK_FIXTURE_DIR'] = $dir;
        $command = array( PHP_BINARY, $_SERVER['argv'][0], '--allow-root', '--path=' . ABSPATH, 'eval-file', __DIR__ . '/pack-mutation-concurrency-worker.php', '--user=1' );
        $process = proc_open( $command, array( 0=>array('pipe','r'), 1=>array('file',$dir.'/stdout','w'), 2=>array('file',$dir.'/stderr','w') ), $pipes, null, $env );
        if ( ! is_resource( $process ) ) { throw new RuntimeException( 'child launch failed' ); }
        fclose( $pipes[0] );
        $end = microtime( true ) + 20;
        while ( ! is_file( $dir . '/hook' ) && microtime( true ) < $end ) { usleep( 50000 ); clearstatcache(); }
        if ( ! is_file( $dir . '/hook' ) ) { throw new RuntimeException( 'independent child did not reach hook' ); }
        $alias = TZSEM_Vertical_Packs::install_pack( 'cleaning' );
        $different = TZSEM_Vertical_Packs::install_pack( 'commercial-office' );
        $check( 'independent process holds all same-company pack mutations', is_wp_error( $alias ) && is_wp_error( $different ) && 0 === array_sum( $counts ) );
        $other_saved = TZSEM_Scoped_Store::update( 'tz_sem_pack_vars', array( 'fixture'=>'independent' ), $other_company );
        $check( 'separate scoped company absolute setting remains independent', true === $other_saved );
        $claim = TZSEM_Pack_Mutation::recovery_status();
        $before_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $blocked = TZSEM_Pack_Mutation::reconcile( $claim['fingerprint'], wp_create_nonce( 'pack_reconcile_' . $claim['fingerprint'] ), true );
        $check( 'owner cannot clear claim while independent worker holds lock', is_wp_error( $blocked ) );
        if ( null === $before_method ) { unset( $_SERVER['REQUEST_METHOD'] ); } else { $_SERVER['REQUEST_METHOD'] = $before_method; }
        file_put_contents( $dir . '/continue', 'yes' );
        $code = proc_close( $process );
        $process = null;
        $check( 'independent worker dispatched once and cleared exact claim', 0 === $code && "one\n" === file_get_contents( $dir . '/hook' ) && null === TZSEM_Pack_Mutation::recovery_status() );
    } catch ( Throwable $e ) {
        $check( 'independent process contention fixture completed', false );
    } finally {
        if ( is_resource( $process ) ) { file_put_contents( $dir . '/continue', 'yes' ); proc_close( $process ); }
        delete_option( $other_name );
        if ( null !== $other_backup ) { $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,%s)", $other_name, $other_backup['option_value'], $other_backup['autoload'] ) ); }
        wp_cache_delete( $other_name, 'options' );
        foreach ( array( 'fixture', 'hook', 'continue', 'stdout', 'stderr' ) as $file ) { if ( is_file( $dir . '/' . $file ) ) { unlink( $dir . '/' . $file ); } }
        if ( is_dir( $dir ) ) { rmdir( $dir ); }
    }

    $reset();
    $throw = static function () { throw new RuntimeException( 'synthetic hook failure' ); };
    add_action( 'tzsem_vertical_pack_installed', $throw, 5 );
    $first = TZSEM_Vertical_Packs::install_pack( 'residential' );
    remove_action( 'tzsem_vertical_pack_installed', $throw, 5 );
    $snapshot_counts = $counts;
    $second = TZSEM_Vertical_Packs::install_pack( 'residential' );
    $check( 'unknown hook outcome cannot automatically replay', is_wp_error( $first ) && is_wp_error( $second ) && $snapshot_counts === $counts && 1 === $counts['tzsem_vertical_pack_installed'] );
} finally {
    foreach ( $keys as $key ) {
        $name = $names[$key];
        $row = $backup[$key];
        delete_option( $name );
        if ( null !== $row ) {
            $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,%s)", $name, $row['option_value'], $row['autoload'] ) );
            wp_cache_delete( $name, 'options' );
        }
    }
    wp_cache_delete( 'alloptions', 'options' );
    wp_cache_delete( 'notoptions', 'options' );
    remove_filter( 'pre_http_request', $http_guard, PHP_INT_MAX );
}
echo "Summary (pack-mutation-wp): {$passes} passed, {$fails} failed\n";
exit( $fails > 0 ? 1 : 0 );
