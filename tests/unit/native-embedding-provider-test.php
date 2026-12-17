<?php
/** Standalone native embedding adapter contract: no real network or customer data. */
define( 'ABSPATH', __DIR__ . '/' );
final class TZSEM_Local_Business {
    public static $id = 1;
    public static function id() { return self::$id; }
}
final class TZSEM_Scoped_Store {
    public static $consent = false;
    public static function get( $key, $default, $company ) {
        if ( 'tz_sem_faq_embedding_consent' !== $key || 1 !== $company ) { throw new RuntimeException( 'unexpected scope' ); }
        return self::$consent;
    }
}
final class TZSEM_AI_Connector {
    public static $calls = array();
    public static $reply = array( 'ok' => true, 'data' => array( 'embedding' => array( 0.3, 0.4 ) ) );
    public static $revoke = false;
    public static function request( $feature, $data ) {
        self::$calls[] = array( $feature, $data );
        if ( self::$revoke ) { TZSEM_Scoped_Store::$consent = false; }
        return self::$reply;
    }
}
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-embedding-provider.php';
$fail = 0;
function check_embedding( $ok, $name ) {
    global $fail;
    if ( ! $ok ) { $fail++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
}
$p = TZSEM_Embedding_Provider_Resolver::resolve( 1 );
check_embedding( null === $p->embed( 'gutter cleaning' ) && 0 === count( TZSEM_AI_Connector::$calls ), 'dedicated consent off: no calls' );
TZSEM_Scoped_Store::$consent = true;
check_embedding( null === TZSEM_Embedding_Provider_Resolver::resolve( 2 )->embed( 'gutter cleaning' ), 'foreign company refused' );
check_embedding( null === TZSEM_Embedding_Provider_Resolver::resolve()->embed( 'gutter cleaning' ), 'unknown company refused' );
foreach ( array( 'email test@example.test', '0412 345 678', 'https://example.test', '', str_repeat( 'a', 2001 ) ) as $private ) {
    check_embedding( null === $p->embed( $private ), 'private or malformed text refused' );
}
check_embedding( 0 === count( TZSEM_AI_Connector::$calls ), 'all refused requests stay local' );
check_embedding( array( 0.3, 0.4 ) === $p->embed( 'gutter cleaning' ), 'valid signed-connector vector accepted' );
check_embedding( array( 'faq.embed_query', array( 'text' => 'gutter cleaning' ) ) === TZSEM_AI_Connector::$calls[0], 'single existing connector operation, no tenant override' );
foreach ( array( array(), array( 0, 0 ), array( '0.5' ), array( INF ), array( NAN ), array( 2 ), array( 1 => 0.5 ), array_fill( 0, 3073, 0.5 ) ) as $invalid ) {
    TZSEM_AI_Connector::$reply = array( 'ok' => true, 'data' => array( 'embedding' => $invalid ) );
    check_embedding( null === $p->embed( 'gutter cleaning' ), 'invalid vector refused' );
}
TZSEM_AI_Connector::$reply = array( 'ok' => false );
check_embedding( null === $p->embed( 'gutter cleaning' ), 'connector refusal stays local' );
TZSEM_AI_Connector::$reply = array( 'ok' => true, 'data' => array( 'embedding' => array( 0.5 ) ) );
TZSEM_AI_Connector::$revoke = true;
check_embedding( null === $p->embed( 'gutter cleaning' ), 'consent revoked during request discards vector' );
exit( $fail > 0 ? 1 : 0 );
