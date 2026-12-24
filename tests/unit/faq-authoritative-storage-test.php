<?php
// Standalone PHP: php tests/unit/faq-authoritative-storage-test.php
error_reporting( E_ALL );
set_error_handler( static function ( $n, $s ) { throw new RuntimeException( $s ); } );
define( 'ABSPATH', __DIR__ );
function absint( $v ) { return abs( (int) $v ); }
function is_serialized( $v ) { return is_string( $v ) && 0 === strpos( $v, 'a:' ); }
function maybe_serialize( $v ) { return serialize( $v ); }
$GLOBALS['faq_evicted'] = array();
function wp_cache_delete( $key, $group ) { $GLOBALS['faq_evicted'][] = array( $key, $group ); return true; }
function check( $b, $s ) { if ( ! $b ) { throw new RuntimeException( $s ); } }
function fails( $fn, $s ) { try { $fn(); } catch ( RuntimeException $e ) { return; } throw new RuntimeException( $s ); }

final class FAQ_Fake_DB {
    public $dbname = 'fixture', $prefix = 'wp_', $options = 'wp_options', $last_error = '', $cid = 19, $owner = 19, $acquired = '1', $raw = null, $failRead = false, $badReadback = false, $release = '1', $queries = array(), $writeCount = 0, $suppressed = false;
    public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
    public function suppress_errors( $v = true ) { $old = $this->suppressed; $this->suppressed = $v; return $old; }
    public function get_row( $q ) {
        list( $sql, $a ) = $q; $this->queries[] = $q; $this->last_error = '';
        check( $this->suppressed, 'database errors not scoped off' );
        if ( strpos( $sql, 'GET_LOCK' ) !== false ) { return (object) array( 'connection_id' => $this->cid, 'acquired' => $this->acquired ); }
        if ( $this->failRead ) { $this->last_error = 'fixture'; return null; }
        if ( strpos( $sql, 'IS_USED_LOCK' ) !== false && ( $a[2] !== $this->cid || $this->owner !== $this->cid ) ) { return null; }
        return null === $this->raw ? null : (object) array( 'option_value' => $this->badReadback && $this->writeCount ? 'corrupt' : $this->raw );
    }
    public function get_var( $q ) {
        list( $sql, $a ) = $q; $this->queries[] = $q; $this->last_error = '';
        check( $this->suppressed, 'database errors not scoped off' );
        if ( strpos( $sql, 'RELEASE_LOCK' ) !== false ) { return $a[0] === $this->cid && $this->owner === $this->cid ? $this->release : null; }
        return $a[0] === $this->cid && $this->owner === $this->cid ? '1' : '0';
    }
    public function query( $q ) {
        list( $sql, $a ) = $q; $this->queries[] = $q; $this->last_error = ''; $this->writeCount++;
        check( $this->suppressed, 'database errors not scoped off' );
        if ( strpos( $sql, 'INSERT INTO' ) === 0 ) {
            check( false !== strpos( $sql, 'IS_USED_LOCK' ), 'unguarded insert' );
            if ( null !== $this->raw || $a[3] !== $this->cid || $this->owner !== $this->cid ) { return 0; }
            $this->raw = $a[2]; return 1;
        }
        check( false !== strpos( $sql, 'BINARY option_value' ) && false !== strpos( $sql, 'IS_USED_LOCK' ), 'unguarded update' );
        if ( $a[3] !== $this->raw || $a[4] !== $this->cid || $this->owner !== $this->cid ) { return 0; }
        $this->raw = $a[1]; return 1;
    }
}
require dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-faq-authoritative-storage.php';
$wpdb = new FAQ_Fake_DB();
$k = TZSEM_FAQ_Authoritative_Storage::KEY;
$a = new TZSEM_FAQ_Authoritative_Storage(); $b = new TZSEM_FAQ_Authoritative_Storage();
$d1 = array( 'version' => 1, 'entries' => array() ); $d2 = array( 'version' => 2, 'entries' => array() );
check( null === $a->read( $k, 91, null ), 'missing not empty' );
check( ! $wpdb->suppressed, 'error display not restored' );
check( $a->acquire( $k, 91 ), 'acquire' );
check( ! $b->acquire( $k, 91 ), 'same request reentry' );
check( ! $a->write( $k, 91, $d1 ), 'must read first' );
check( null === $a->read( $k, 91, null ), 'locked missing' );
check( $a->write( $k, 91, $d1 ), 'insert' );
check( $d1 === $b->read( $k, 91, null ), 'authoritative readback' );
check( in_array( array( TZSEM_Scoped_Store::option_name( $k, 91 ), 'options' ), $GLOBALS['faq_evicted'], true ) && in_array( array( 'alloptions', 'options' ), $GLOBALS['faq_evicted'], true ) && in_array( array( 'notoptions', 'options' ), $GLOBALS['faq_evicted'], true ), 'cache eviction' );
check( $d1 === $a->read( $k, 91, null ), 'locked read' );
$wpdb->options = 'wp_2_options'; $wpdb->prefix = 'wp_2_'; $prev = count( $wpdb->queries );
fails( function () use ( $a, $k, $d2 ) { $a->write( $k, 91, $d2 ); }, 'switched blog write allowed' );
fails( function () use ( $a, $k ) { $a->read( $k, 91, null ); }, 'switched blog read allowed' );
check( $prev === count( $wpdb->queries ), 'changed table queried under old lock' );
$wpdb->options = 'wp_options'; $wpdb->prefix = 'wp_';
$wpdb->raw = serialize( array( 'version' => 4, 'entries' => array() ) );
check( ! $a->write( $k, 91, $d2 ), 'raw CAS reject' );
check( 4 === $b->read( $k, 91, null )['version'], 'CAS preserved row' );
$a->release( $k, 91 ); check( $b->acquire( $k, 91 ), 'release allows next' ); $b->release( $k, 91 );
$previous_handler = static function () { return true; };
set_error_handler( $previous_handler );
$wpdb->raw = 'a:2:{garbage}'; fails( function () use ( $a, $k ) { $a->read( $k, 91, null ); }, 'corrupt accepted' );
$observed_handler = set_error_handler( static function () { return true; } );
restore_error_handler();
restore_error_handler();
if ( $observed_handler !== $previous_handler ) { throw new RuntimeException( 'decode did not restore the original error handler' ); }
$wpdb->raw = serialize( $d1 ); $wpdb->failRead = true; fails( function () use ( $a, $k ) { $a->read( $k, 91, null ); }, 'database failure became absent' );
check( ! $wpdb->suppressed, 'error display not restored after failure' ); $wpdb->failRead = false;
$wpdb->acquired = '0'; check( ! $a->acquire( $k, 92 ), 'busy' ); $wpdb->acquired = '1';
check( $a->acquire( $k, 92 ), 'busy leaked guard' );
$a->read( $k, 92, null ); $wpdb->cid = 20;
check( ! $a->write( $k, 92, $d2 ), 'reconnected write allowed' );
$a->release( $k, 92 ); check( ! $b->acquire( $k, 92 ), 'uncertain release reopened lock' );
$wpdb->owner = 20; $wpdb->raw = serialize( $d1 );
check( $a->acquire( $k, 93 ), 'new scope' ); $a->read( $k, 93, null );
$wpdb->badReadback = true; check( ! $a->write( $k, 93, $d2 ), 'bad readback accepted' );
$wpdb->badReadback = false;
check( 2 === $b->read( $k, 93, null )['version'], 'uncertain write must not falsely deny committed revision' );
$a->release( $k, 93 );
echo "FAQ authoritative adapter fake checks passed\n";
