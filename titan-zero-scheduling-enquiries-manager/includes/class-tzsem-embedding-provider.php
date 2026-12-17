<?php
/**
 * Contract for the one optional hosted call the Free FAQ search may make: a query embedding (#21).
 *
 * The connector from the AI-connector lane (TZSEM_AI_Connector) is not on main yet, so this file defines the
 * interface, a stub that is always unavailable, and a filter. The connector registers itself with
 * add_filter( 'tzsem_embedding_provider', ... ) and returns an object implementing this interface.
 * Until that happens the Free path works without it, and every answer it gives still comes from approved text.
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

/** Default provider: always unavailable. Keeps the Free path fully local. */
final class TZSEM_Embedding_Provider_Stub implements TZSEM_Embedding_Provider {
    public function embed( $text ) {
        return null;
    }
}

/** Native signed Supercharged adapter; no provider key, no raw customer record, no cross-owner routing. */
final class TZSEM_Embedding_Provider_Native implements TZSEM_Embedding_Provider {
    private $company;
    public function __construct( $company ) { $this->company = (int) $company; }

    public function embed( $text ) {
        if ( $this->company < 1 || ! class_exists( 'TZSEM_Local_Business' ) ||
             (int) TZSEM_Local_Business::id() !== $this->company ||
             ! class_exists( 'TZSEM_AI_Connector' ) || ! class_exists( 'TZSEM_Scoped_Store' ) ) { return null; }
        // The dedicated existing embedding consent is additional to the connector's scope/consent gate.
        if ( true !== TZSEM_Scoped_Store::get( 'tz_sem_faq_embedding_consent', false, $this->company ) ) { return null; }
        if ( ! is_string( $text ) || '' === trim( $text ) || strlen( $text ) > 2000 ||
             0 !== preg_match( '~@|https?://|www\\.|\\+?\\d(?:[\\s().-]?\\d){7,}~iu', $text ) ) { return null; }
        try {
            $reply = TZSEM_AI_Connector::request( 'faq.embed_query', array( 'text' => $text ) );
            if ( empty( $reply['ok'] ) || ! is_array( $reply['data']['embedding'] ?? null ) ) { return null; }
            $vector = $reply['data']['embedding'];
            if ( empty( $vector ) || count( $vector ) > 3072 || array_values( $vector ) !== $vector ) { return null; }
            $nonzero = false;
            foreach ( $vector as $value ) {
                if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) || abs( (float) $value ) > 1.000001 ) { return null; }
                $nonzero = $nonzero || 0.0 !== (float) $value;
            }
            if ( ! $nonzero || (int) TZSEM_Local_Business::id() !== $this->company ||
                 true !== TZSEM_Scoped_Store::get( 'tz_sem_faq_embedding_consent', false, $this->company ) ) { return null; }
            return array_map( 'floatval', $vector );
        } catch ( Throwable $e ) { return null; }
    }
}

final class TZSEM_Embedding_Provider_Resolver {

    /** Returns the registered provider, or the stub. Anything that is not a provider is ignored. */
    public static function resolve( $company = 0 ) {
        $provider = function_exists( 'apply_filters' ) ? apply_filters( 'tzsem_embedding_provider', null ) : null;
        return $provider instanceof TZSEM_Embedding_Provider ? $provider : ( (int) $company > 0 ? new TZSEM_Embedding_Provider_Native( $company ) : new TZSEM_Embedding_Provider_Stub() );
    }
}
