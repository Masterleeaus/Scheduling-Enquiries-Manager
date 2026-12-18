<?php
/**
 * Contract for the one optional hosted call the Free FAQ search may make: a query embedding (#21).
 *
 * The default native provider uses the signed Supercharged connector for the current local business only.
 * The existing filter remains available to explicit provider integrations. Without dedicated embedding consent
 * or a working connector, the Free path remains local and returns only approved text.
 *
 * Implementations must never throw. A null return means "proxy unavailable or refused", which the search treats
 * as a normal, expected outcome.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

interface TZSEM_Embedding_Provider {
    /**
     * @param string $text Already redacted text. Never a raw customer record.
     * @return float[]|null Embedding vector, or null when unavailable.
     */
    public function embed( $text );
}

/**
 * A provider whose calls are already counted by the plugin's connector budget (#542). The FAQ search does not keep
 * a second counter for it: it asks allowance_left() before a hosted attempt, and the connector reserves, releases
 * and settles each unit. Explicit filter providers stay plain TZSEM_Embedding_Provider and keep the search's own cap.
 */
interface TZSEM_Metered_Embedding_Provider extends TZSEM_Embedding_Provider {
    /** @return int Embedding calls left this month in the shared budget; 0 when unknown. Never throws. */
    public function allowance_left();
}

/** Unavailable provider for calls with no resolved company. */
final class TZSEM_Embedding_Provider_Stub implements TZSEM_Embedding_Provider {
    public function embed( $text ) {
        return null;
    }
}

/** Native signed Supercharged adapter; no provider key, no raw customer record, no cross-owner routing. */
final class TZSEM_Embedding_Provider_Native implements TZSEM_Metered_Embedding_Provider {
    const BUDGET = 'embedding';
    private $company;
    public function __construct( $company ) { $this->company = (int) $company; }

    /** Units left in the connector's embedding budget, the same ledger request() reserves from. Deny when unsure. */
    public function allowance_left() {
        try {
            if ( ! class_exists( 'TZSEM_AI_Connector' ) || ! method_exists( 'TZSEM_AI_Connector', 'budget_left' ) ) { return 0; }
            return max( 0, (int) TZSEM_AI_Connector::budget_left( self::BUDGET ) );
        } catch ( Throwable $e ) { return 0; }
    }

    /** Local-only readiness check, before the search reserves a semantic attempt. */
    public function ready() {
        try {
            if ( $this->company < 1 || ! class_exists( 'TZSEM_Local_Business' ) ||
                 (int) TZSEM_Local_Business::id() !== $this->company ||
                 ! class_exists( 'TZSEM_AI_Connector' ) || ! class_exists( 'TZSEM_Scoped_Store' ) ||
                 ! class_exists( 'TZSEM_Central_Tenant' ) || ! class_exists( 'TZSEM_AI_Pairing' ) ) { return false; }
            if ( true !== TZSEM_Scoped_Store::get( 'tz_sem_faq_embedding_consent', false, $this->company ) ) { return false; }
            $status = TZSEM_AI_Connector::status();
            $site = TZSEM_AI_Pairing::current_site_id();
            if ( empty( $status['enabled'] ) || empty( $status['consent'] ) || empty( $status['connected'] ) ||
                 ! in_array( 'faq.read', $status['scopes'] ?? array(), true ) || ! empty( $status['server_hold'] ) ||
                 ! is_string( $site ) || '' === $site || $site !== ( $status['site_id'] ?? null ) ) { return false; }
            $pair = TZSEM_Central_Tenant::resolve( $site, TZSEM_Central_Tenant::OPERATION_HOSTED );
            return ! empty( $pair['ok'] );
        } catch ( Throwable $e ) { return false; }
    }

    public function embed( $text ) {
        try {
        if ( ! $this->ready() ) { return null; }
        if ( ! is_string( $text ) || '' === trim( $text ) || strlen( $text ) > 2000 ||
             0 !== preg_match( '~@|https?://|www\\.|\\+?\\d(?:[\\s().-]?\\d){7,}~iu', $text ) ) { return null; }
            $reply = TZSEM_AI_Connector::request( 'faq.embed_query', array( 'text' => $text ) );
            if ( empty( $reply['ok'] ) || ! is_array( $reply['data']['embedding'] ?? null ) ) { return null; }
            $vector = $reply['data']['embedding'];
            if ( empty( $vector ) || count( $vector ) > 3072 || array_values( $vector ) !== $vector ) { return null; }
            $nonzero = false;
            foreach ( $vector as $value ) {
                if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) || abs( (float) $value ) > 1.000001 ) { return null; }
                $nonzero = $nonzero || 0.0 !== (float) $value;
            }
            if ( ! $nonzero || ! $this->ready() ) { return null; }
            return array_map( 'floatval', $vector );
        } catch ( Throwable $e ) { return null; }
    }
}

final class TZSEM_Embedding_Provider_Resolver {

    /** Explicit provider override, otherwise native for a resolved company or local stub. */
    public static function resolve( $company = 0 ) {
        $provider = function_exists( 'apply_filters' ) ? apply_filters( 'tzsem_embedding_provider', null ) : null;
        return $provider instanceof TZSEM_Embedding_Provider ? $provider : ( (int) $company > 0 ? new TZSEM_Embedding_Provider_Native( $company ) : new TZSEM_Embedding_Provider_Stub() );
    }
}
