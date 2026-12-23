<?php
/**
 * The site's hosted plan from Titan Central (contract tzfd-entitlements/1).
 *
 * Central answers GET /api/tzfd/entitlements for a paired site with its plan level: free, assistant or agent_team
 * (Central: apps/control-api/src/front-desk-pairing.mjs, docs/integration/FRONT_DESK_PAIRING.md). The level comes
 * from the company's PayPal subscription to a Front Desk plan. This class asks Central for it and turns the hosted
 * AI Assistant and AI Agent Team on or off through the cached entitlement that TZSEM_AI_Services already reads.
 *
 * Request (GET, no body):
 *   Authorization:    Bearer <per-site secret, 64 lower-case hex, from the secret store>
 *   X-TZFD-Contract:  tzfd-entitlements/1
 *   X-TZFD-Site:      <site id of the stored pairing>
 *   X-TZFD-Timestamp: <Unix seconds>
 *   X-TZFD-Nonce:     <32 hex, fresh per request>
 * Response 200:       {"contract":"tzfd-entitlements/1","site":"<site id>","plan_level":"free|assistant|agent_team"}
 * Supercharged signs the exact response body with the echoed request nonce. Issue #551: an unsigned reply is refused
 * by default (strict cutover), so a missing or stripped signature never changes the cached plan. Only while a site
 * still talks to an older server that does not sign may the owner define TZSEM_REQUIRE_SIGNED_ENTITLEMENTS as false
 * in wp-config.php: an unsigned reply may then move the site down to Free, until the first signed reply pins the site.
 * Issue #551: a paid level (assistant or agent_team) is applied only from a verified signed reply. An unsigned
 * reply from an older server may still move the site down to free during migration, but a paid level in an
 * unsigned reply is refused as unsigned_paid_refused and the cache is left as it is, so it expires to Free.
 *
 * Rules:
 * - Nothing is sent unless the site holds a Central pairing and a valid secret. The address is the pairing
 *   endpoint's, with /pair replaced by /entitlements, so the secret only goes to the Central the site paired with.
 * - The secret is sent only in the Authorization header over https, and is never stored by this class, returned,
 *   logged or shown. The response body is never returned or logged either.
 * - A verified answer is cached in the option TZSEM_AI_Services::OPTION for ttl() seconds (default 12 hours).
 *   free clears the paid levels at once; assistant and agent_team switch them on.
 * - Central unreachable, rate limited, unavailable or an invalid answer: the cache is left as it is, so a paid level
 *   keeps working until the cache expires and then the site falls back to Free (docs/AI-SERVICES-ENTITLEMENT-AND-DOWNGRADE.md).
 * - 401 (site revoked, or a secret Central no longer accepts): the pairing ends at once (TZSEM_AI_Connector::pairing_revoked()):
 *   the cached level, the pairing, the secret, the endpoint and consent are removed, so the site is Free and sends nothing.
 * - Local booking, customers, calendars and rules never depend on this class.
 *
 * Checked hourly by WP-Cron (hook tzsem_central_entitlements_refresh) only while a current signed paid plan
 * remains verified. Explicit successful pairing and Check plan now may discover or recover a plan.
 *
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-ai-services.php';

require_once __DIR__ . '/class-tzsem-ai-binding-guard.php';

final class TZSEM_Central_Entitlements {
    const CONTRACT           = 'tzfd-entitlements/1';
    const PATH               = '/api/tzfd/entitlements';
    const SIGNATURE_OPTION   = 'tzsem_entitlements_signed_site'; // verified site pin, no secret
    const STATE_OPTION       = 'tzsem_central_entitlements_state'; // last check: status, time, level; never a secret
    const CRON               = 'tzsem_central_entitlements_refresh';
    const TRANSPORT_FILTER   = 'tzsem_central_entitlements_transport';
    const TTL_FILTER         = 'tzsem_central_entitlements_ttl';
    const TTL_DEFAULT        = 43200;  // 12 hours: the cached level outlives a short Central outage
    const TTL_MIN            = 3600;
    const TTL_MAX            = 172800;
    const TIMEOUT            = 8;      // seconds
    const MAX_RESPONSE_BYTES = 4096;
    const SECRET_PATTERN     = '/^[0-9a-f]{64}$/D'; // Central's BEARER_RE

    /** Central's plan levels (FRONT_DESK_PLAN_LEVELS) and the entitlement each one gives the cached payload. */
    public static function plan_levels() {
        return array(
            'free'       => array(),
            'assistant'  => array( TZSEM_AI_Services::LEVEL_ASSISTANT ),
            'agent_team' => array( TZSEM_AI_Services::LEVEL_AGENT_TEAM ),
        );
    }

    public static function register() {
        add_action( self::CRON, array( __CLASS__, 'run_scheduled' ) );
        add_action( 'admin_init', array( __CLASS__, 'ensure_schedule' ) );
    }

    /** Automatic polling is paid-only; explicit pairing and owner plan checks use refresh() directly. */
    private static function automatic_refresh_allowed() {
        $site = self::paired_site_id();
        if ( '' === $site || $site !== get_option( self::SIGNATURE_OPTION, '' ) ||
             ! self::destination_matches( $site, self::endpoint() ) ) { return false; }
        $payload = get_option( TZSEM_AI_Services::OPTION, null );
        if ( ! is_array( $payload ) || 'central' !== ( $payload['source'] ?? null ) ||
             self::CONTRACT !== ( $payload['contract'] ?? null ) ||
             ! in_array( $payload['plan_level'] ?? null, array( 'assistant', 'agent_team' ), true ) ) { return false; }
        $company = class_exists( 'TZSEM_Local_Business' ) ? (int) TZSEM_Local_Business::id() : 1;
        if ( $company <= 0 ) { return false; }
        $resolved = TZSEM_AI_Services::resolve( $payload, $company );
        return ! empty( $resolved['assistant'] );
    }

    /** Read-only display authority for a paid cache from a verified, current site pairing. No network call. */
    public static function verified_paid_payload( $payload ) {
        $site = self::paired_site_id();
        if ( '' === $site || $site !== get_option( self::SIGNATURE_OPTION, '' ) ||
             ! self::destination_matches( $site, self::endpoint() ) ||
             ! class_exists( 'TZSEM_Central_Tenant' ) || 'active' !== ( TZSEM_Central_Tenant::health( $site )['state'] ?? '' ) ||
             ! is_array( $payload ) || 'central' !== ( $payload['source'] ?? null ) ||
             self::CONTRACT !== ( $payload['contract'] ?? null ) ||
             ! in_array( $payload['plan_level'] ?? null, array( 'assistant', 'agent_team' ), true ) ||
             ! is_int( $payload['checked_at'] ?? null ) || $payload['checked_at'] <= 0 || $payload['checked_at'] > time() ) { return false; }
        $company = class_exists( 'TZSEM_Local_Business' ) ? (int) TZSEM_Local_Business::id() : 1;
        if ( $company <= 0 ) { return false; }
        $resolved = TZSEM_AI_Services::resolve( $payload, $company );
        return ! empty( $resolved['assistant'] );
    }

    /** Maintain hourly polling only for an active, verified paid site. */
    public static function ensure_schedule() {
        if ( ! function_exists( 'wp_next_scheduled' ) ) { return; }
        $site = self::paired_site_id();
        $url = self::endpoint();
        // Do not leave a cached paid grant active when its bearer destination
        // changes. A deliberate new pairing restores admission after verification.
        if ( '' !== $site && '' !== $url && ! self::destination_matches( $site, $url ) ) {
            $payload = get_option( TZSEM_AI_Services::OPTION, null );
            if ( is_array( $payload ) && in_array( $payload['plan_level'] ?? null, array( 'assistant', 'agent_team' ), true ) ) {
                self::deny_origin( time() );
            }
        }
        $allowed = self::automatic_refresh_allowed();
        $next = wp_next_scheduled( self::CRON );
        if ( $allowed && ! $next ) {
            wp_schedule_event( time() + 300, 'hourly', self::CRON );
        } elseif ( ! $allowed && $next ) {
            wp_clear_scheduled_hook( self::CRON );
        }
    }

    /** Check admission again when a previously scheduled event fires. */
    public static function run_scheduled() {
        if ( self::automatic_refresh_allowed() ) {
            self::refresh();
        }
        self::ensure_schedule();
    }

    /**
     * The entitlements address, or '' when pairing is off. Derived from the pairing endpoint: a path ending in /pair
     * becomes /entitlements, any other path is replaced by /api/tzfd/entitlements on the same origin.
     */
    public static function endpoint() {
        if ( ! class_exists( 'TZSEM_AI_Pairing' ) ) { return ''; }
        $pair = TZSEM_AI_Pairing::endpoint();
        if ( '' === $pair ) { return ''; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure-PHP suite runs without WordPress.
        $parts  = parse_url( $pair );
        $origin = 'https://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
        $path   = isset( $parts['path'] ) ? (string) $parts['path'] : '';
        if ( 1 === preg_match( '#^(/[A-Za-z0-9_./-]*)?/pair$#D', $path ) ) {
            return $origin . substr( $path, 0, -strlen( 'pair' ) ) . 'entitlements';
        }
        return $origin . self::PATH;
    }

    /**
     * A new configuration must never redirect an existing bearer to another
     * origin. Old records without a pin may use only the exact canonical route.
     */
    private static function destination_matches( $site, $url ) {
        if ( '' === $site || '' === $url || ! class_exists( 'TZSEM_Central_Tenant' ) ) { return false; }
        $pin = TZSEM_Central_Tenant::pairing_origin( $site );
        if ( '' === $pin ) {
            return 'https://titanzero.pro/api/tzfd/entitlements' === $url;
        }
        $origin = TZSEM_Central_Tenant::https_origin( $url );
        return '' !== $origin && hash_equals( $pin, $origin );
    }

    private static function deny_origin( $now ) {
        self::apply( 'free', $now );
        if ( class_exists( 'TZSEM_AI_Connector' ) ) { TZSEM_AI_Connector::revoke_consent(); }
        return self::finish( 'origin_mismatch', $now );
    }

    /** How long a verified answer is cached, in seconds. Filter tzsem_central_entitlements_ttl, 1 to 48 hours. */
    public static function ttl() {
        $v = function_exists( 'apply_filters' ) ? apply_filters( 'tzsem_central_entitlements_ttl', self::TTL_DEFAULT ) : self::TTL_DEFAULT;
        if ( ! is_int( $v ) ) { $v = self::TTL_DEFAULT; }
        return max( self::TTL_MIN, min( self::TTL_MAX, $v ) );
    }

    /**
     * Asks Central for this site's plan level and applies it.
     *
     * @param int|null $now Unix time, or null for now.
     * @return array { status: ok|not_paired|central_off|secret_missing|offline|unauthenticated|rate_limited|
     *                 unavailable|replayed|rejected|invalid_response, plan_level?: string, http_status?: int }
     *               Never contains the secret or the response body.
     */
    public static function refresh( $now = null, $expected_generation = null ) {
        if ( ! TZSEM_AI_Binding_Guard::acquire() ) { return array( 'status' => 'busy' ); }
        try {
        $generation = TZSEM_AI_Binding_Guard::generation();
        if ( '' === $generation || ( null !== $expected_generation && ! hash_equals( $generation, $expected_generation ) ) ) { return array( 'status' => 'pairing_changed' ); }
        $now  = null === $now ? time() : (int) $now;
        $site = self::paired_site_id();
        if ( '' === $site ) { return self::finish( 'not_paired', $now ); }
        $url = self::endpoint();
        if ( '' === $url ) { return self::finish( 'central_off', $now ); }
        if ( ! self::destination_matches( $site, $url ) ) { return self::deny_origin( $now ); }
        $secret = self::secret();
        if ( '' === $secret ) { return self::finish( 'secret_missing', $now ); }

        $request = array(
            'url'         => $url,
            'method'      => 'GET',
            'headers'     => array(
                'Authorization'    => 'Bearer ' . $secret,
                'X-TZFD-Contract'  => self::CONTRACT,
                'X-TZFD-Site'      => $site,
                'X-TZFD-Timestamp' => (string) $now,
                'X-TZFD-Nonce'     => bin2hex( random_bytes( 16 ) ),
            ),
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,
        );
        $nonce = $request['headers']['X-TZFD-Nonce'];
        } finally { TZSEM_AI_Binding_Guard::release(); }
        try {
            $raw = self::transport( $request );
        } catch ( Throwable $e ) {
            $raw = array( 'error' => 'offline' );
        }
        $request = array();
        if ( ! TZSEM_AI_Binding_Guard::acquire() ) { return array( 'status' => 'busy' ); }
        try {
        $fresh = TZSEM_AI_Binding_Guard::generation();
        if ( '' === $fresh || ! hash_equals( $generation, $fresh ) || ! hash_equals( $secret, self::secret() ) || ! hash_equals( $url, self::endpoint() ) ) { return array( 'status' => 'pairing_changed' ); }
        if ( ! is_array( $raw ) || isset( $raw['error'] ) ) { return self::finish( 'offline', $now ); }

        $http = (int) ( $raw['status_code'] ?? 0 );
        if ( 200 === $http ) {
            $body = $raw['body'] ?? null;
            $level = self::read_level( $body, $site );
            $signed = self::verify_reply( $raw, $body, $site, $nonce, $secret, $now );
            if ( '' !== $level && false === $signed && ! self::has_signature_headers( $raw ) ) {
                // Issue #551: a well-formed reply with no signature at all. Named apart so the screen can say why.
                return self::finish( 'unsigned_refused', $now, array( 'http_status' => 200 ) );
            }
            if ( '' === $level || false === $signed ) { return self::finish( 'invalid_response', $now, array( 'http_status' => 200 ) ); }
            // Issue #551: no unsigned paid grant. Only a verified signed reply turns on a paid level.
            if ( null === $signed && 'free' !== $level ) { return self::finish( 'unsigned_paid_refused', $now, array( 'http_status' => 200 ) ); }
            if ( true === $signed ) { update_option( self::SIGNATURE_OPTION, $site, false ); }
            self::apply( $level, $now );
            return self::finish( 'ok', $now, array( 'plan_level' => $level, 'signature_verified' => true === $signed ) );
        }
        if ( 401 === $http ) {
            // Central does not accept this site any more (revoked, or a secret it no longer accepts). Issue #543: the
            // pairing ends here, not only the paid level, so no hosted request is sent on a pairing Central has
            // dropped. The pairing, secret, endpoint, consent and cached plan are removed and the revocation is
            // recorded for the AI Services screen. The owner pairs again with a new code. Local data is not touched.
            if ( class_exists( 'TZSEM_AI_Connector' ) ) {
                if ( ! TZSEM_AI_Connector::pairing_revoked() ) { return array( 'status' => 'busy' ); }
            } else {
                self::forget();
                if ( class_exists( 'TZSEM_Central_Tenant' ) ) { TZSEM_Central_Tenant::revoke( $now ); }
            }
            return self::finish( 'unauthenticated', $now, array( 'http_status' => 401 ) );
        }
        $map    = array( 429 => 'rate_limited', 503 => 'unavailable', 409 => 'replayed' );
        $status = isset( $map[ $http ] ) ? $map[ $http ] : 'rejected';
        return self::finish( $status, $now, array( 'http_status' => $http ) );
        } finally { TZSEM_AI_Binding_Guard::release(); }
    }

    /**
     * The plan level in a 200 body, or '' when the body is not a valid tzfd-entitlements/1 answer for this site.
     * Fields beyond the three are ignored, so Central can add fields without breaking older plugins.
     */
    public static function read_level( $body, $site ) {
        if ( ! is_string( $body ) || '' === $body || strlen( $body ) > self::MAX_RESPONSE_BYTES ) { return ''; }
        $data = json_decode( $body, true );
        if ( ! is_array( $data ) || array_values( $data ) === $data ) { return ''; }
        if ( ! isset( $data['contract'], $data['site'], $data['plan_level'] ) ) { return ''; }
        if ( self::CONTRACT !== $data['contract'] ) { return ''; }
        if ( ! is_string( $data['site'] ) || ! is_string( $site ) || ! hash_equals( $site, $data['site'] ) ) { return ''; }
        if ( ! is_string( $data['plan_level'] ) || ! array_key_exists( $data['plan_level'], self::plan_levels() ) ) { return ''; }
        return $data['plan_level'];
    }

    /** True when the reply carries at least one signature header (partial/broken signatures are not unsigned fallback). */
    private static function has_signature_headers( array $raw ) {
        $headers = isset( $raw['headers'] ) && is_array( $raw['headers'] ) ? array_change_key_case( $raw['headers'], CASE_LOWER ) : array();
        foreach ( array( 'x-tzfd-contract', 'x-tzfd-timestamp', 'x-tzfd-nonce', 'x-tzfd-signature' ) as $key ) {
            if ( array_key_exists( $key, $headers ) ) { return true; }
        }
        return false;
    }

    /** True: authenticated reply; null: legacy unsigned migration reply (may only set free); false: refusal. */
    private static function verify_reply( array $raw, $body, $site, $nonce, $secret, $now ) {
        $headers = isset( $raw['headers'] ) && is_array( $raw['headers'] ) ? array_change_key_case( $raw['headers'], CASE_LOWER ) : array();
        $keys = array( 'x-tzfd-contract', 'x-tzfd-timestamp', 'x-tzfd-nonce', 'x-tzfd-signature' );
        $present = false;
        foreach ( $keys as $key ) { if ( array_key_exists( $key, $headers ) ) { $present = true; break; } }
        if ( ! $present ) {
            // Unsigned: refused unless the owner opted out for an older server, and never once this site is pinned.
            return self::require_signed() || $site === get_option( self::SIGNATURE_OPTION, '' ) ? false : null;
        }
        foreach ( $keys as $key ) { if ( ! isset( $headers[ $key ] ) || ! is_string( $headers[ $key ] ) ) { return false; } }
        $ts = $headers['x-tzfd-timestamp'];
        if ( ! is_string( $body ) || self::CONTRACT !== $headers['x-tzfd-contract'] ||
             1 !== preg_match( '/^[0-9]{1,11}$/D', $ts ) || abs( (int) $ts - $now ) > 300 ||
             ! hash_equals( $nonce, $headers['x-tzfd-nonce'] ) ) { return false; }
        return hash_equals( TZSEM_Central_Tenant::sign( $secret, $ts, $nonce, $body ), $headers['x-tzfd-signature'] );
    }

    /**
     * Issue #551: signed plan replies are required unless TZSEM_REQUIRE_SIGNED_ENTITLEMENTS is defined as false
     * (migration from a server that does not sign yet). The filter can only tighten this, never loosen it, so another
     * plugin cannot turn the signature check off. Even when it is off, an unsigned reply can only move a site to Free.
     */
    public static function require_signed() {
        $opted_out = defined( 'TZSEM_REQUIRE_SIGNED_ENTITLEMENTS' ) && false === constant( 'TZSEM_REQUIRE_SIGNED_ENTITLEMENTS' );
        if ( ! $opted_out ) { return true; }
        return function_exists( 'apply_filters' ) ? true === apply_filters( 'tzsem_require_signed_entitlements', false ) : false;
    }

    /** Removes the cached plan and the last check. Called on 401 and when the site is disconnected. */
    public static function forget() {
        if ( ! TZSEM_AI_Binding_Guard::acquire() ) { return false; }
        try {
        delete_option( TZSEM_AI_Services::OPTION );
        delete_option( self::STATE_OPTION );
        delete_option( self::SIGNATURE_OPTION );
        if ( class_exists( 'TZSEM_AI_Connector' ) ) { TZSEM_AI_Connector::set_entitlements( array() ); }
        } finally { TZSEM_AI_Binding_Guard::release(); }
    }

    /** The last check for the admin screen: status, checked_at, plan_level. Never a secret. */
    public static function last_check() {
        $s = get_option( self::STATE_OPTION, array() );
        $s = is_array( $s ) ? $s : array();
        return array(
            'status'     => isset( $s['status'] ) && is_string( $s['status'] ) ? $s['status'] : '',
            'checked_at' => isset( $s['checked_at'] ) ? (int) $s['checked_at'] : 0,
            'plan_level' => isset( $s['plan_level'] ) && is_string( $s['plan_level'] ) ? $s['plan_level'] : '',
            'signature_verified' => true === ( $s['signature_verified'] ?? false ),
        );
    }

    /** Site id of the stored Central pairing, or '' when the site is not paired. No network call. */
    public static function paired_site_id() {
        if ( ! class_exists( 'TZSEM_Central_Tenant' ) ) { return ''; }
        $status = TZSEM_Central_Tenant::status();
        return ! empty( $status['connected'] ) && is_string( $status['site_id'] ) ? $status['site_id'] : '';
    }

    /**
     * The per-site secret Central checks: the secret store first (after a rotation the operator puts the new one
     * there), else the one stored at pairing. Only 64 lower-case hex is used, as Central requires.
     */
    private static function secret() {
        $s = class_exists( 'TZSEM_Central_Tenant' ) ? TZSEM_Central_Tenant::provisioned_secret() : '';
        if ( 1 !== preg_match( self::SECRET_PATTERN, $s ) ) {
            $s = (string) get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' );
        }
        return 1 === preg_match( self::SECRET_PATTERN, $s ) ? $s : '';
    }

    /** Writes the verified level as the cached entitlement payload that TZSEM_AI_Services::resolve() reads. */
    private static function apply( $level, $now ) {
        $company = class_exists( 'TZSEM_Local_Business' ) ? (int) TZSEM_Local_Business::id() : 1;
        update_option( TZSEM_AI_Services::OPTION, array(
            'schema_version' => TZSEM_AI_Services::SCHEMA_VERSION,
            'company_id'     => $company > 0 ? $company : 1, // the site-local company, never a Central UUID
            'state'          => TZSEM_AI_Services::STATE_ACTIVE,
            'entitlements'   => self::plan_levels()[ $level ],
            'expires_at'     => (int) $now + self::ttl(),
            'source'         => 'central',
            'contract'       => self::CONTRACT,
            'plan_level'     => $level,
            'checked_at'     => (int) $now,
        ), false );
        if ( class_exists( 'TZSEM_AI_Connector' ) ) {
            $tiers = array( 'free' => array( 'free_ai' ), 'assistant' => array( 'assistant' ), 'agent_team' => array( 'agent_team' ) );
            TZSEM_AI_Connector::set_entitlements( $tiers[ $level ] );
        }
    }

    private static function finish( $status, $now, array $extra = array() ) {
        $state = array( 'status' => $status, 'checked_at' => (int) $now );
        if ( isset( $extra['plan_level'] ) ) { $state['plan_level'] = $extra['plan_level']; }
        if ( 'ok' === $status ) { $state['signature_verified'] = true === ( $extra['signature_verified'] ?? false ); }
        if ( 'not_paired' !== $status ) { update_option( self::STATE_OPTION, $state, false ); }
        return array( 'status' => $status ) + $extra;
    }

    private static function transport( array $request ) {
        $raw = function_exists( 'apply_filters' ) ? apply_filters( 'tzsem_central_entitlements_transport', null, $request ) : null;
        if ( null !== $raw ) { return $raw; }
        if ( ! function_exists( 'wp_remote_get' ) ) { return array( 'error' => 'offline' ); }
        $response = wp_remote_get( $request['url'], array(
            'timeout'     => $request['timeout'],
            'headers'     => $request['headers'],
            'redirection' => 0,
        ) );
        if ( is_wp_error( $response ) ) { return array( 'error' => 'offline' ); }
        $headers = array();
        foreach ( array( 'x-tzfd-contract', 'x-tzfd-timestamp', 'x-tzfd-nonce', 'x-tzfd-signature' ) as $key ) {
            $value = wp_remote_retrieve_header( $response, $key );
            if ( '' !== $value && null !== $value ) { $headers[ $key ] = $value; }
        }
        return array(
            'status_code' => (int) wp_remote_retrieve_response_code( $response ),
            'body'        => (string) wp_remote_retrieve_body( $response ),
            'headers'     => $headers,
        );
    }
}
