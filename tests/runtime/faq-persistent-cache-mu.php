<?php
/** Controlled fixture-only file-backed cache for one synthetic FAQ option; never included in the plugin ZIP. */
if ( '1' !== getenv( 'TZSEM_FAQ_TEST_ALLOW' ) || '1' !== getenv( 'TZSEM_FAQ_REQUIRE_PERSISTENT' ) ) { return; }
$key = getenv( 'TZSEM_FAQ_CACHE_KEY' );
$file = getenv( 'TZSEM_FAQ_CACHE_FILE' );
$dir = getenv( 'TZSEM_FAQ_CACHE_DIR' );
if ( ! is_string( $key ) || ! preg_match( '/\Atzsem_c[1-9][0-9]+_tz_sem_ai_faq_v1\z/', $key ) ||
    ! is_string( $file ) || '' === $file || ! is_string( $dir ) || false === realpath( $dir ) ||
    realpath( dirname( $file ) ) !== realpath( $dir ) || 'cache' !== basename( $file ) || is_link( $file ) ||
    ! class_exists( 'WP_Object_Cache' ) || wp_using_ext_object_cache() || ! ( $GLOBALS['wp_object_cache'] instanceof WP_Object_Cache ) ) {
    throw new RuntimeException( 'Invalid controlled FAQ cache fixture scope' );
}
final class TZSEM_Fixture_Persistent_Cache extends WP_Object_Cache {
    private $fixture_key;
    private $fixture_file;
    public function __construct( $key, $file ) {
        parent::__construct();
        $this->fixture_key = $key; $this->fixture_file = $file;
    }
    private function target( $key, $group ) { return 'options' === $group && $this->fixture_key === $key; }
    private function access( $op, $data = null ) {
        $f = fopen( $this->fixture_file, 'c+b' );
        if ( false === $f ) { throw new RuntimeException( 'Fixture cache open failed' ); }
        try {
            if ( ! flock( $f, LOCK_EX ) ) { throw new RuntimeException( 'Fixture cache lock failed' ); }
            rewind( $f ); $old = stream_get_contents( $f );
            if ( false === $old ) { throw new RuntimeException( 'Fixture cache read failed' ); }
            if ( 'get' === $op ) { return '' === $old ? false : $old; }
            if ( 'add' === $op && '' !== $old ) { return false; }
            if ( 'replace' === $op && '' === $old ) { return false; }
            if ( 'delete' === $op ) { $data = ''; }
            if ( ! is_string( $data ) || ! ftruncate( $f, 0 ) || ! rewind( $f ) || strlen( $data ) !== fwrite( $f, $data ) || ! fflush( $f ) ) {
                throw new RuntimeException( 'Fixture cache write failed' );
            }
            return 'delete' === $op ? '' !== $old : true;
        } finally { flock( $f, LOCK_UN ); fclose( $f ); }
    }
    public function get( $key, $group = 'default', $force = false, &$found = null ) {
        if ( ! $this->target( $key, $group ) ) { return parent::get( $key, $group, $force, $found ); }
        $v = $this->access( 'get' ); $found = false !== $v; return $v;
    }
    public function set( $key, $data, $group = 'default', $expire = 0 ) { return $this->target( $key, $group ) ? $this->access( 'set', $data ) : parent::set( $key, $data, $group, $expire ); }
    public function add( $key, $data, $group = 'default', $expire = 0 ) { return $this->target( $key, $group ) ? $this->access( 'add', $data ) : parent::add( $key, $data, $group, $expire ); }
    public function replace( $key, $data, $group = 'default', $expire = 0 ) { return $this->target( $key, $group ) ? $this->access( 'replace', $data ) : parent::replace( $key, $data, $group, $expire ); }
    public function delete( $key, $group = 'default', $deprecated = false ) { return $this->target( $key, $group ) ? $this->access( 'delete' ) : parent::delete( $key, $group, $deprecated ); }
}
$GLOBALS['wp_object_cache'] = new TZSEM_Fixture_Persistent_Cache( $key, $file );
wp_using_ext_object_cache( true );
