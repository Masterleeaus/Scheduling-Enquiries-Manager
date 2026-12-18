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
final class TZSEM_AI_Pairing {
    public static function current_site_id() { return 'site-a'; }
}
final class TZSEM_Central_Tenant {
    const OPERATION_HOSTED = 'hosted.request';
    public static $paired = true;
    public static function resolve( $site, $operation ) { return array( 'ok' => self::$paired && 'site-a' === $site && self::OPERATION_HOSTED === $operation ); }
}
final class TZSEM_AI_Connector {
    public static $status = array( 'enabled' => true, 'consent' => true, 'connected' => true, 'scopes' => array( 'faq.read' ), 'site_id' => 'site-a', 'server_hold' => null );
    public static function status() { return self::$status; }
    public static $calls = array();
    public static $reply = array( 'ok' => true, 'data' => array( 'embedding' => array( 0.3, 0.4 ) ) );
    public static $revoke = false;
    public static $during_request = null;
    public static $left = 800;
    public static function budget_left( $key ) { return 'embedding' === $key ? self::$left : 0; }
    public static function request( $feature, $data ) {
        self::$calls[] = array( $feature, $data );
        if ( is_callable( self::$during_request ) ) { call_user_func( self::$during_request ); }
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
// Real FAQ_Search with the native adapter and a previously built index.
$root = __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/';
foreach ( array( 'tenant-storage', 'knowledge-store', 'business-facts', 'answer-cache', 'intent-engine', 'faq-search' ) as $name ) {
    require_once $root . 'class-tzsem-' . $name . '.php';
}
final class Native_Embedding_Test_Storage implements TZSEM_Tenant_Storage {
    public $data = array();
    public function read( $key, $company, $default ) { return $this->data[$company][$key] ?? $default; }
    public function write( $key, $company, $value ) { $this->data[$company][$key] = $value; return true; }
}
TZSEM_AI_Connector::$revoke = false;
TZSEM_Scoped_Store::$consent = true;
TZSEM_AI_Connector::$reply = array( 'ok' => true, 'data' => array( 'embedding' => array( 0.3, 0.4 ) ) );
$mem = new Native_Embedding_Test_Storage();
$manager = static function () { return true; };
$faq = new TZSEM_Knowledge_Store( $mem, 1, $manager );
$faq->save_entry( array( 'question' => 'Do you offer gutter cleaning?', 'answer' => 'Yes, we clean gutters.', 'keywords' => array( 'gutters' ), 'status' => 'approved' ) );
$search = new TZSEM_FAQ_Search( $faq, new TZSEM_Business_Facts( $mem, 1, $manager ), new TZSEM_Answer_Cache(), $mem, $p, array( 'can_manage' => $manager ) );
check_embedding( 'indexed' === $search->index_entries()['code'] && 1 === $search->index_progress()['indexed'], 'native adapter builds a live index' );
$before = count( TZSEM_AI_Connector::$calls );
$budget = $mem->read( TZSEM_FAQ_Search::BUDGET_KEY, 1, null );
foreach ( array( 'dedicated', 'scope', 'hold', 'pairing' ) as $denial ) {
    TZSEM_Scoped_Store::$consent = 'dedicated' !== $denial;
    TZSEM_AI_Connector::$status['scopes'] = 'scope' === $denial ? array() : array( 'faq.read' );
    TZSEM_AI_Connector::$status['server_hold'] = 'hold' === $denial ? array( 'reason' => 'paused' ) : null;
    TZSEM_Central_Tenant::$paired = 'pairing' !== $denial;
    $r = $search->answer( 'rainwater drainage' );
    check_embedding( 'no_answer' === $r['status'] && 0 === $r['model_calls'] && $before === count( TZSEM_AI_Connector::$calls ) &&
        $budget === $mem->read( TZSEM_FAQ_Search::BUDGET_KEY, 1, null ), 'existing index with local denial: no calls or allowance (' . $denial . ')' );
    $known = $search->answer( 'Do you offer gutter cleaning?' );
    check_embedding( 'answered' === $known['status'] && 0 === $known['model_calls'], 'deterministic FAQ survives local denial' );
}
TZSEM_Central_Tenant::$paired = true;
$r = $search->answer( 'rainwater drainage' );
check_embedding( 'answered' === $r['status'] && 1 === $r['model_calls'] && $before + 1 === count( TZSEM_AI_Connector::$calls ), 'same query recovers after consent and pairing restored' );
// One ledger (#542): the connector budget meters native calls, so the search keeps no counter of its own for them.
check_embedding( null === $mem->read( TZSEM_FAQ_Search::BUDGET_KEY, 1, null ), 'native index and query write no second local counter' );
check_embedding( 800 === $p->allowance_left(), 'native allowance reads the connector embedding budget' );
$mem->write( TZSEM_FAQ_Search::BUDGET_KEY, 1, array( 'month' => gmdate( 'Y-m' ), 'count' => TZSEM_FAQ_Search::EMBED_MONTHLY_LIMIT ) );
$before = count( TZSEM_AI_Connector::$calls );
$r = $search->answer( 'rainwater drainage outlet' );
check_embedding( 'answered' === $r['status'] && $before + 1 === count( TZSEM_AI_Connector::$calls ), 'a full stale local counter no longer blocks the metered native path' );
TZSEM_AI_Connector::$left = 0;
$before = count( TZSEM_AI_Connector::$calls );
$r = $search->answer( 'rainwater drainage pipe' );
check_embedding( 'no_answer' === $r['status'] && 'budget_exhausted' === $r['reason'] && 0 === $r['model_calls'] && $before === count( TZSEM_AI_Connector::$calls ), 'connector budget at zero: no call and no attempt counted' );
$known = $search->answer( 'Do you offer gutter cleaning?' );
check_embedding( 'answered' === $known['status'] && 0 === $known['model_calls'], 'deterministic FAQ survives a used-up connector budget' );
TZSEM_AI_Connector::$left = 800;
// Real Knowledge Builder publication projection changes while native transport is in flight.
$GLOBALS['native_kb_option'] = array();
function get_option( $key, $default = false ) {
    return 'tz_sem_ai_kb' === $key ? $GLOBALS['native_kb_option'] : $default;
}
require_once $root . 'class-tzsem-ai-knowledge-builder.php';
$GLOBALS['native_kb_option'] = array( 1 => array( 'version' => 1, 'entries' => array(
    'kb-111111111111' => array( 'id' => 'kb-111111111111', 'status' => 'published', 'question' => 'Do you inspect roofs?', 'answer' => 'Old roof answer.', 'sources' => array() ),
) ) );
$search->index_entries();
TZSEM_AI_Connector::$during_request = static function () {
    $GLOBALS['native_kb_option'][1]['version'] = 2;
    $GLOBALS['native_kb_option'][1]['entries']['kb-111111111111']['status'] = 'draft';
};
$before = count( TZSEM_AI_Connector::$calls );
$r = $search->answer( 'rainwater drainage' );
check_embedding( 'knowledge_changed' === $r['reason'] && null === $r['answer'] && 1 === $r['model_calls'] &&
    $before + 1 === count( TZSEM_AI_Connector::$calls ), 'Builder withdrawal during native call invalidates all candidates' );
TZSEM_AI_Connector::$during_request = null;
$search->index_entries();
$r = $search->answer( 'rainwater drainage' );
check_embedding( 'answered' === $r['status'] && 'Yes, we clean gutters.' === $r['answer'], 'next query uses current published index' );
TZSEM_AI_Connector::$during_request = static function () {
    $GLOBALS['native_kb_option'][1]['version'] = 3;
    $GLOBALS['native_kb_option'][1]['entries']['kb-222222222222'] = array( 'id' => 'kb-222222222222', 'status' => 'published', 'question' => 'Do you install tanks?', 'answer' => 'New tank answer.', 'sources' => array() );
};
$r = $search->answer( 'rainwater drainage' );
check_embedding( 'knowledge_changed' === $r['reason'] && null === $r['answer'] && 1 === $r['model_calls'], 'competing publication during query also refuses old ranking' );
TZSEM_AI_Connector::$during_request = null;
exit( $fail > 0 ? 1 : 0 );
