<?php
/**
 * Pairing with the hosted AI service (issue #347).
 *
 * Owner decisions recorded on #347: the pairing endpoint is https://titanzero.pro/api/tzfd/pair (Central's
 * sign-in address, owner decision of 2026-12-13 on #533, replacing central.titanzero.io from #456). The Central
 * address (default https://titanzero.pro), now served by Supercharged, is set with the constant TZSEM_SUPERCHARGED_URL,
 * the older constant TZSEM_CENTRAL_URL or the filter tzsem_central_url;
 * the pairing and plan (entitlements) routes are under it.
 * the site owner enters a pairing code shown by Supercharged, and the per-site secret is delivered out of
 * band through the secret store, provisioned by the Central operator. It is never in the pairing response.
 *
 * Rules:
 * - The endpoint is the constant TZSEM_AI_PAIRING_ENDPOINT, else the filter tzsem_ai_pairing_endpoint, else
 *   central_url() . '/api/tzfd/pair'. A filter may return '' to turn pairing off. Only https URLs with a host and no
 *   userinfo are used. Nothing is sent until an administrator enters a pairing code.
 * - Request headers match Central's POST /api/tzfd/pair (contract central-pairing/1): X-TZFD-Contract, X-TZFD-Site,
 *   X-TZFD-Timestamp (Unix seconds) and X-TZFD-Nonce (the same 32 hex as the body), Content-Type application/json.
 * - Central's refusals are mapped to plain statuses: 400 and 403 rejected, 409 company_change_required or rejected
 *   (replayed), 429 rate_limited, 503 unavailable. Only Central's short error token is kept, never the body.
 * - The per-site secret is read from the secret store (TZSEM_Central_Tenant::provisioned_secret()) and is never
 *   sent, returned or logged. Without it, nothing is sent.
 * - The pairing code is single use. It is sent once, in the JSON body over HTTPS, and is never stored,
 *   logged, echoed or returned.
 * - The response body carries exactly the eight signed fields of central-pairing/1 and nothing else: the seven
 *   assertion fields plus feature_endpoint, the AI endpoint. It is signed with HMAC-SHA256 in the X-TZFD-Timestamp,
 *   X-TZFD-Nonce and X-TZFD-Signature headers, so the endpoint is covered by the same signature. The signature and
 *   every field are checked by TZSEM_Central_Tenant::connect(). The nonce must echo the request. The feature endpoint
 *   must be https with an exact host in feature_hosts() (default titanzero.pro plus two legacy exact hosts, filter tzsem_ai_feature_hosts).
 *   Subdomains, lookalike domains, http, a port or userinfo are refused. It is then set as the AI connector endpoint.
 * - A refused or failed exchange leaves the existing pairing and credential unchanged.
 * - Company switch (issue #543): a verified pairing for a different company than the stored one replaces the mapping
 *   only when the owner ticked the switch on the AI Services screen ($switch_company), or when the stored pairing no
 *   longer holds (expired, Site ID changed or a broken record). The cached plan, its last check, consent and the
 *   connector entitlements are then cleared, so nothing from the earlier company carries over. Without the switch a
 *   different company is refused as company_switch_required and the earlier pairing stays.
 *
 * Request (POST, JSON body):    {"contract":"central-pairing/1","site":"<site id>","nonce":"<32 hex>","code":"<pairing code>"}
 * Response (JSON body, 200):    {"contract":"central-pairing/1","site":"<site id>","company_uuid":"<uuid>","operations":["..."],"nonce":"<32 hex>","issued_at":<int>,"expires_at":<int>,"feature_endpoint":"https://..."}
 * Response headers:             X-TZFD-Timestamp, X-TZFD-Nonce, X-TZFD-Signature (sha256=<hex>)
 *
 * See docs/AI-SERVICE-CONNECTOR-CONTRACT.md, section "Pairing", and docs/CENTRAL-COMPANY-PAIRING.md.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-ai-binding-guard.php';

final class TZSEM_AI_Pairing {

    const CONTRACT        = 'central-pairing/1';
    const ENDPOINT_CONST  = 'TZSEM_AI_PAIRING_ENDPOINT';
    const ENDPOINT_FILTER = 'tzsem_ai_pairing_endpoint';
    const TRANSPORT_FILTER = 'tzsem_ai_pairing_transport';
    const SITE_OPTION     = 'tzsem_ai_pair_site_id';
    const LOCK_OPTION     = 'tzsem_ai_pair_lock';
    const LOCK_STALE      = 120;    // conservative lease, renewed before changing the local binding
    private static $lease = null;
    const TIMEOUT         = 8;      // seconds
    const MAX_REQUEST_BYTES  = 1024;
    const MAX_RESPONSE_BYTES = 16384;
    /** Same as Central's CODE_RE (front-desk-pairing.mjs): its codes are base64url, so '_' and '-' both occur. */
    const CODE_PATTERN    = '/^[A-Za-z0-9_-]{16,128}$/D';
    const SECRET_PATTERN  = '/^[0-9a-f]{64}$/D';
    const SITE_PATTERN    = '/^[A-Za-z0-9_.-]{1,64}$/D';
    const FEATURE_HOSTS_FILTER = 'tzsem_ai_feature_hosts';
    /** Canonical Supercharged platform host (owner decision 2026-12-14). */
    const FEATURE_HOST_CANONICAL = 'titanzero.pro';
    const FEATURE_HOST_DEFAULT = 'superchargedat.work';
    /** SuperchargedAt.Work's app host (owner decision 2026-12-13). Also allowed by default. */
    const FEATURE_HOST_APP     = 'app.superchargedat.work';
    const SITE_CONST      = 'TZSEM_CENTRAL_SITE_ID';
    /** Preferred name for the address constant. Titan Central was retired; Supercharged serves the same routes. */
    const SUPERCHARGED_URL_CONST = 'TZSEM_SUPERCHARGED_URL';
    /** Older name, still read so existing sites keep working. */
    const CENTRAL_URL_CONST  = 'TZSEM_CENTRAL_URL';
    const CENTRAL_URL_FILTER = 'tzsem_central_url';
    /** Central's sign-in address (owner decision 2026-12-13). */
    const DEFAULT_CENTRAL_URL = 'https://titanzero.pro';
    const PAIR_PATH       = '/api/tzfd/pair';

    /** Owner decision (issue #456, recorded 2026-12-09): the pairing endpoint on Central. */
    const DEFAULT_ENDPOINT = 'https://titanzero.pro/api/tzfd/pair';

    /**
     * Supercharged's address (formerly Titan Central), without a trailing slash: the constant TZSEM_SUPERCHARGED_URL,
     * else the older constant TZSEM_CENTRAL_URL, else the filter tzsem_central_url, else https://titanzero.pro. It must be https with a host, and no userinfo, query or fragment.
     * Returns '' when the configured value is not valid, so nothing is sent to it.
     */
    public static function central_url() {
        $raw = self::DEFAULT_CENTRAL_URL;
        if ( defined( self::SUPERCHARGED_URL_CONST ) ) {
            $raw = constant( self::SUPERCHARGED_URL_CONST );
        } elseif ( defined( self::CENTRAL_URL_CONST ) ) {
            $raw = constant( self::CENTRAL_URL_CONST );
        } elseif ( function_exists( 'apply_filters' ) ) {
            $raw = apply_filters( 'tzsem_central_url', self::DEFAULT_CENTRAL_URL );
        }
        if ( ! self::valid_https_url( $raw ) ) { return ''; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- see valid_https_url().
        $parts = parse_url( $raw );
        if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) ) { return ''; }
        return rtrim( (string) $raw, '/' );
    }

    /**
     * The https pairing endpoint, or '' when pairing is off. The constant TZSEM_AI_PAIRING_ENDPOINT first, then the
     * filter tzsem_ai_pairing_endpoint, then central_url() . '/api/tzfd/pair' (https://titanzero.pro/api/tzfd/pair).
     */
    public static function endpoint() {
        $central = self::central_url();
        $default = '' === $central ? '' : $central . self::PAIR_PATH;
        $raw     = $default;
        if ( defined( self::ENDPOINT_CONST ) ) {
            $raw = constant( self::ENDPOINT_CONST );
        } elseif ( function_exists( 'apply_filters' ) ) {
            $raw = apply_filters( 'tzsem_ai_pairing_endpoint', $default );
        }
        return self::valid_https_url( $raw ) ? (string) $raw : '';
    }

    /**
     * Exchanges a single-use pairing code for Central's signed pairing assertion. The per-site secret is never in
     * the exchange: it comes from the secret store and only signs and checks.
     *
     * @param string $code           Single-use pairing code from SuperchargedAt.Work.
     * @param bool   $switch_company True only when the owner ticked "move this site to the company of this code".
     * @return array { status: paired|pairing_off|invalid_code|site_invalid|secret_missing|busy|offline|rejected|
     *               company_change_required|company_switch_required|rate_limited|unavailable|invalid_response,
     *               reason?: connect|rotate|reassign|..., ... }
     *               Never contains the code, the secret, the response body, the signature or a company UUID.
     */
    public static function pair( $code, $switch_company = false ) {
        $endpoint = self::endpoint();
        if ( '' === $endpoint ) { return self::result( 'pairing_off' ); }
        if ( ! is_string( $code ) || 1 !== preg_match( self::CODE_PATTERN, $code ) ) { return self::result( 'invalid_code' ); }
        if ( ! self::lock() ) { return self::result( 'busy' ); }

        try {
            return self::exchange( $endpoint, $code, true === $switch_company );
        } finally {
            self::unlock();
        }
    }

    private static function exchange( $endpoint, $code, $switch_company ) {
        if ( ! TZSEM_AI_Binding_Guard::acquire() ) { return self::result( 'busy' ); }
        try {
        $site_id = self::site_id();
        if ( '' === $site_id ) { return self::result( 'site_invalid' ); }

        $secret = TZSEM_Central_Tenant::provisioned_secret();
        if ( '' === $secret ) { return self::result( 'secret_missing' ); }

        $nonce = bin2hex( random_bytes( 16 ) );
        $body  = self::encode( array(
            'contract' => self::CONTRACT,
            'site'     => $site_id,
            'nonce'    => $nonce,
            'code'     => $code,
        ) );
        if ( ! is_string( $body ) || strlen( $body ) > self::MAX_REQUEST_BYTES ) { return self::result( 'invalid_code' ); }

        // Central checks these headers before it reads the body (checkSignedHeaders in front-desk-pairing.mjs).
        $request = array(
            'url'         => $endpoint,
            'method'      => 'POST',
            'headers'     => array(
                'Content-Type'     => 'application/json',
                'X-TZFD-Contract'  => self::CONTRACT,
                'X-TZFD-Site'      => $site_id,
                'X-TZFD-Timestamp' => (string) time(),
                'X-TZFD-Nonce'     => $nonce,
            ),
            'body'        => $body,
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,
        );

        $generation = TZSEM_AI_Binding_Guard::generation( false );
        if ( '' === $generation ) { return self::result( 'busy' ); }
        } finally { TZSEM_AI_Binding_Guard::release(); }

        try {
            $raw = self::transport( $request );
        } catch ( Throwable $e ) {
            return self::result( 'offline' );
        }
        if ( ! is_array( $raw ) || isset( $raw['error'] ) ) { return self::result( 'offline' ); }
        $http = (int) ( $raw['status_code'] ?? 0 );
        if ( 200 !== $http ) { return self::refusal( $http, $raw ); }

        $response_body = isset( $raw['body'] ) && is_string( $raw['body'] ) ? $raw['body'] : '';
        if ( strlen( $response_body ) > self::MAX_RESPONSE_BYTES ) { return self::result( 'invalid_response' ); }
        $data = json_decode( $response_body, true );
        if ( ! is_array( $data ) ) { return self::result( 'invalid_response' ); }

        // Exactly the eight signed fields: a missing field, an extra field (including any secret) or a non-object body is refused.
        $fields = TZSEM_Central_Tenant::assertion_fields();
        if ( array() !== array_diff( array_keys( $data ), $fields ) || array() !== array_diff( $fields, array_keys( $data ) ) ) {
            return self::result( 'invalid_response', array( 'reason' => 'fields_mismatch' ) );
        }

        $headers = isset( $raw['headers'] ) && is_array( $raw['headers'] ) ? $raw['headers'] : array();
        $echo    = '';
        foreach ( $headers as $name => $value ) {
            if ( is_scalar( $value ) && 'x-tzfd-nonce' === strtolower( (string) $name ) ) { $echo = (string) $value; }
        }
        if ( '' === $echo || ! hash_equals( $nonce, $echo ) ) { return self::result( 'invalid_response', array( 'reason' => 'nonce_not_echoed' ) ); }

        // The AI endpoint is signed with the rest of the body and must match a trusted exact HTTPS host.
        $feature = is_string( $data['feature_endpoint'] ) ? $data['feature_endpoint'] : '';
        if ( ! self::feature_endpoint_allowed( $feature ) ) {
            return self::result( 'invalid_response', array( 'reason' => 'endpoint_invalid' ) );
        }

        // Refuse before anything is stored: the connector must accept the endpoint, site and secret, or the old connection stays.
        if ( ! TZSEM_AI_Connector::accepts( $feature, $site_id, $secret ) ) {
            return self::result( 'invalid_response', array( 'reason' => 'endpoint_rejected' ) );
        }

        // connect() verifies the signature, timestamp, nonce, site, company, lifetime and replay, then stores the pairing.
        // The company always comes from the signed assertion, never from the request that started the pairing.
        // The transport may have outlived its lease. Never save an assertion after another owner request took it.
        if ( ! self::renew_lock() ) { return self::result( 'busy' ); }
        if ( ! TZSEM_AI_Binding_Guard::acquire() ) { return self::result( 'busy' ); }
        try {
        $fresh = TZSEM_AI_Binding_Guard::generation( false );
        if ( '' === $fresh || ! hash_equals( $generation, $fresh ) || ! hash_equals( $secret, TZSEM_Central_Tenant::provisioned_secret() ) || ! hash_equals( $endpoint, self::endpoint() ) || ! hash_equals( $site_id, self::current_site_id() ) ) { return self::result( 'busy' ); }
        $reassign = $switch_company || TZSEM_Central_Tenant::replaceable( $site_id, time() );
        $v = TZSEM_Central_Tenant::connect( $response_body, $headers, $site_id, $secret, time(), $reassign, $endpoint );
        $response_body = '';
        $data          = array();
        if ( empty( $v['ok'] ) && 'company_reassign_required' === $v['reason'] ) {
            return self::result( 'company_switch_required' );
        }
        if ( empty( $v['ok'] ) ) { return self::result( 'invalid_response', array( 'reason' => (string) $v['reason'] ) ); }
        if ( 'reassign' === $v['reason'] ) {
            // A different company now owns this site's pairing: the earlier company's plan and its last check go.
            if ( class_exists( 'TZSEM_Central_Entitlements' ) ) {
                TZSEM_Central_Entitlements::forget();
            } else {
                delete_option( TZSEM_AI_Services::OPTION );
                TZSEM_AI_Connector::set_entitlements( array() );
            }
        }

        // Only after the signed pairing is stored: the endpoint and the secret go to the AI connector.
        if ( ! TZSEM_AI_Connector::configure( $feature, $site_id, $secret ) ) {
            return self::result( 'invalid_response', array( 'reason' => 'endpoint_rejected' ) );
        }
        TZSEM_AI_Connector::revoke_consent(); // a new pairing needs consent again
        } finally { TZSEM_AI_Binding_Guard::release(); }
        // Read the site's plan from Central now, so the AI Services screen shows it at once. A failure here keeps the
        // pairing: the hourly check tries again, and until then the site stays on the free level.
        if ( class_exists( 'TZSEM_Central_Entitlements' ) ) { TZSEM_Central_Entitlements::refresh(); }
        return self::result( 'paired', array( 'reason' => (string) $v['reason'] ) );
    }

    /**
     * Stable per-site id, created once and kept across re-pairing. The Central operator provisions this id with the
     * site secret before pairing, so the AI Services screen shows it. The constant TZSEM_CENTRAL_SITE_ID, when
     * defined (for example by Central's provisioning tool), wins; an invalid constant gives '' and nothing is sent.
     */
    public static function site_id() {
        if ( defined( self::SITE_CONST ) ) {
            $id = constant( self::SITE_CONST );
            return self::valid_site_id( $id ) ? $id : '';
        }
        $id = get_option( self::SITE_OPTION, '' );
        if ( self::valid_site_id( $id ) ) { return $id; }
        $id = bin2hex( random_bytes( 16 ) );
        update_option( self::SITE_OPTION, $id, false );
        return $id;
    }

    /**
     * The site's current Site ID without creating one: the constant when defined, else the stored option, else ''.
     * The AI connector compares it with the Site ID it was paired under, so a site whose Site ID changed (a clone, a
     * move, a new constant) stops signing as the old site until the owner pairs again (issue #543).
     */
    public static function current_site_id() {
        if ( defined( self::SITE_CONST ) ) {
            $id = constant( self::SITE_CONST );
            return self::valid_site_id( $id ) ? $id : '';
        }
        $id = get_option( self::SITE_OPTION, '' );
        return self::valid_site_id( $id ) ? $id : '';
    }

    /** Central's site id rule: 1 to 64 of A-Z a-z 0-9 _ . - and not made only of dots. */
    public static function valid_site_id( $id ) {
        return is_string( $id ) && 1 === preg_match( self::SITE_PATTERN, $id ) && 1 !== preg_match( '/^\.+$/D', $id );
    }

    /** https, with a host, and no userinfo. */
    public static function valid_https_url( $url ) {
        if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 ) { return false; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure-PHP suite runs without WordPress; the checks below are the same either way.
        $parts = parse_url( $url );
        return is_array( $parts )
            && isset( $parts['scheme'], $parts['host'] )
            && 'https' === strtolower( $parts['scheme'] )
            && '' !== $parts['host']
            && ! isset( $parts['user'] ) && ! isset( $parts['pass'] );
    }

    /**
     * The hosts the AI feature endpoint may be on. Default: titanzero.pro and the two legacy hosts. The
     * filter tzsem_ai_feature_hosts replaces the list. A non-array result allows nothing; non-string entries are dropped.
     */
    public static function feature_hosts() {
        $default = array( self::FEATURE_HOST_CANONICAL, self::FEATURE_HOST_DEFAULT, self::FEATURE_HOST_APP );
        $hosts   = function_exists( 'apply_filters' )
            ? apply_filters( 'tzsem_ai_feature_hosts', $default )
            : $default;
        if ( ! is_array( $hosts ) ) { return array(); }
        $clean = array();
        foreach ( $hosts as $host ) {
            if ( is_string( $host ) && '' !== $host ) { $clean[] = strtolower( $host ); }
        }
        return $clean;
    }

    /** https only, no userinfo, no explicit port, and a host that is exactly one entry of feature_hosts(). */
    public static function feature_endpoint_allowed( $url ) {
        if ( ! self::valid_https_url( $url ) ) { return false; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- see valid_https_url().
        $parts = parse_url( $url );
        if ( isset( $parts['port'] ) ) { return false; }
        return in_array( strtolower( $parts['host'] ), self::feature_hosts(), true );
    }

    private static function transport( array $request ) {
        $raw = function_exists( 'apply_filters' ) ? apply_filters( 'tzsem_ai_pairing_transport', null, $request ) : null;
        if ( null !== $raw ) { return $raw; }
        if ( ! function_exists( 'wp_remote_post' ) ) { return array( 'error' => 'offline' ); }
        $response = wp_remote_post( $request['url'], array(
            'timeout'     => $request['timeout'],
            'headers'     => $request['headers'],
            'body'        => $request['body'],
            'redirection' => 0,
        ) );
        if ( is_wp_error( $response ) ) { return array( 'error' => 'offline' ); }
        $headers = array();
        foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
            $headers[ (string) $name ] = is_array( $value ) ? implode( ',', $value ) : (string) $value;
        }
        return array(
            'status_code' => (int) wp_remote_retrieve_response_code( $response ),
            'body'        => (string) wp_remote_retrieve_body( $response ),
            'headers'     => $headers,
        );
    }

    /** Fresh lock row; null means absent, false means database failure. */
    private static function lock_row() {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) { return false; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Pairing serialization must bypass stale option caches.
        $value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::LOCK_OPTION ) );
        return empty( $wpdb->last_error ) ? $value : false;
    }
    private static function clear_lock_cache() {
        wp_cache_delete( self::LOCK_OPTION, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }
    /** True first insert or conditional takeover of the same expired lease. add_option can upsert. */
    private static function lock() {
        global $wpdb;
        if ( null !== self::$lease ) { return false; }
        $old = self::lock_row();
        if ( false === $old ) { return false; }
        $now = time();
        try { $lease = $now . ':' . bin2hex( random_bytes( 16 ) ); } catch ( Throwable $e ) { return false; }
        if ( null === $old ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Unique row insert, never overwrite a live owner.
            $result = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)', $wpdb->options, self::LOCK_OPTION, $lease, 'no' ) );
        } else {
            // Accept the deployed legacy numeric timestamp only for stale takeover, never as ownership.
            if ( ! is_string( $old ) || ! preg_match( '/^(\d{1,12})(?::[a-f0-9]{32})?$/D', $old, $parts ) || (int) $parts[1] > $now || $now - (int) $parts[1] < self::LOCK_STALE ) { return false; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Exact compare-and-swap prevents two stale takeovers.
            $result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=%s', $wpdb->options, $lease, 'no', self::LOCK_OPTION, $old ) );
        }
        if ( 1 !== $result || ! empty( $wpdb->last_error ) || self::lock_row() !== $lease ) { return false; }
        self::$lease = $lease;
        self::clear_lock_cache();
        return true;
    }
    /** Recheck and renew exact ownership before writing the signed binding. */
    private static function renew_lock() {
        global $wpdb;
        if ( ! is_string( self::$lease ) || self::lock_row() !== self::$lease ) { return false; }
        $parts = explode( ':', self::$lease, 2 );
        $next = time() . ':' . $parts[1];
        if ( $next === self::$lease ) { return true; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Renewal uses the exact owner token, never a stale cache.
        $result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=%s', $wpdb->options, $next, 'no', self::LOCK_OPTION, self::$lease ) );
        if ( 1 !== $result || ! empty( $wpdb->last_error ) || self::lock_row() !== $next ) { return false; }
        self::$lease = $next;
        self::clear_lock_cache();
        return true;
    }
    private static function unlock() {
        global $wpdb;
        if ( ! is_string( self::$lease ) ) { return; }
        $lease = self::$lease;
        self::$lease = null;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release only the exact owner; an old finally cannot unlock a successor.
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name=%s AND BINARY option_value=%s', $wpdb->options, self::LOCK_OPTION, $lease ) );
        self::clear_lock_cache();
    }

    /** JSON encoding that works with or without WordPress loaded. */
    private static function encode( $value ) {
        return function_exists( 'wp_json_encode' ) ? wp_json_encode( $value ) : json_encode( $value );
    }

    /**
     * Maps a non-200 answer from Central's POST /api/tzfd/pair to a status. Only Central's short error token
     * ({"error":"..."}) is read; the body is otherwise dropped and never returned or logged.
     */
    private static function refusal( $http, array $raw ) {
        $error = '';
        $body  = isset( $raw['body'] ) && is_string( $raw['body'] ) && strlen( $raw['body'] ) <= 1024 ? json_decode( $raw['body'], true ) : null;
        if ( is_array( $body ) && isset( $body['error'] ) && is_string( $body['error'] ) && 1 === preg_match( '/^[a-z_]{1,40}$/D', $body['error'] ) ) {
            $error = $body['error'];
        }
        $extra = array( 'http_status' => (int) $http );
        if ( '' !== $error ) { $extra['reason'] = $error; }
        if ( 409 === $http && 'company_change_required' === $error ) { return self::result( 'company_change_required', $extra ); }
        if ( 429 === $http ) { return self::result( 'rate_limited', $extra ); }
        if ( 503 === $http ) { return self::result( 'unavailable', $extra ); }
        return self::result( 'rejected', $extra ); // 400, 403 pairing_refused, 409 replayed, 405, 413, 415 and anything else
    }

    private static function result( $status, array $extra = array() ) {
        return array( 'status' => $status ) + $extra;
    }
}
