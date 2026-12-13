<?php
/**
 * Unit test bootstrap for the Free AI foundation (#42, #21, #22).
 * Plain PHP, no WordPress. Run: php tests/unit/run.php
 * Loads the plugin classes under test and supplies in-memory storage and cache doubles.
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

$plugin_inc = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array(
    'class-tzsem-intent-engine.php',
    'class-tzsem-tenant-storage.php',
    'class-tzsem-knowledge-store.php',
    'class-tzsem-answer-cache.php',
    'class-tzsem-business-facts.php',
    'class-tzsem-embedding-provider.php',
    'class-tzsem-faq-search.php',
) as $file ) {
    require_once $plugin_inc . $file;
}

/** In-memory tenant storage. Keeps companies apart exactly as the scoped option store does. */
final class TZSEM_Test_Memory_Storage implements TZSEM_Tenant_Storage {
    public $data = array();
    public $fail_writes = false;
    public function read( $key, $company, $default ) {
        return array_key_exists( $company . '|' . $key, $this->data ) ? $this->data[ $company . '|' . $key ] : $default;
    }
    public function write( $key, $company, $value ) {
        if ( $this->fail_writes ) { return false; }
        $this->data[ $company . '|' . $key ] = $value;
        return true;
    }
}

/** In-memory cache backend. */
final class TZSEM_Test_Memory_Cache implements TZSEM_Cache_Backend {
    public $items = array();
    public function get( $key ) { return $this->items[ $key ] ?? false; }
    public function set( $key, $value, $ttl ) { $this->items[ $key ] = $value; return true; }
    public function delete( $key ) { unset( $this->items[ $key ] ); }
}

/** Minimal assertion helpers and result tracking. */
$GLOBALS['tzsem_t_pass'] = 0;
$GLOBALS['tzsem_t_fail'] = 0;
$GLOBALS['tzsem_t_fails'] = array();
function t_ok( $cond, $name ) {
    if ( $cond ) { $GLOBALS['tzsem_t_pass']++; return; }
    $GLOBALS['tzsem_t_fail']++;
    $GLOBALS['tzsem_t_fails'][] = $name;
    echo "FAIL $name\n";
}
function t_eq( $expected, $actual, $name ) {
    t_ok( $expected === $actual, $name . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' );
}
