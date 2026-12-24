<?php
/**
 * Site-to-Central company pairing (issue #376).
 *
 * The plugin keeps its own site-local integer company_id (TZSEM_Local_Business::id()) for every local
 * table, booking and setting. That integer is never sent to the hosted service and is never treated as a
 * Central company UUID. This class stores the one explicit pairing reference that maps the current site to
 * a canonical Central company UUID, plus the per-site credential used to sign hosted calls.
 *
 * Provisional wire format: the pairing assertion below uses the signing scheme of tzsem-ai/1 (HMAC-SHA256 over
 * "<timestamp>.<nonce>.<body>") and the field names in assertion_fields(). The Central #186 contract text
 * could not be read from this session, so the contract identifier and field names must be confirmed against
 * Central #186 before any hosted pairing goes live. See docs/CENTRAL-COMPANY-PAIRING.md.
 *
 * Fail-safe rules: every method returns a structured result. Nothing here deletes local booking data, and
 * resolve() never makes a network call. Missing, expired, mismatched or unknown-version pairings return an
 * error, so hosted calls stop while local booking keeps working.
 *
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-ai-binding-guard.php';

final class TZSEM_Central_Tenant {
    const RECORD_VERSION  = 1;                       // stored record layout; unknown versions fail closed
    const CONTRACT        = 'central-pairing/1';     // PROVISIONAL, see file header
    const OPTION          = 'tzsem_central_tenant';   // pairing reference (no secret), autoload off
    const SECRET_OPTION   = 'tzsem_central_tenant_secret'; // per-site credential, autoload off
    const NONCE_OPTION    = 'tzsem_central_pairing_nonces'; // consumed nonces => hash => time
    const AUDIT_OPTION    = 'tzsem_central_tenant_audit';   // company UUIDs and times only, never secrets
    const ENDED_OPTION    = 'tzsem_central_pairing_ended';  // why the last pairing ended without the owner: reason and time only
    const MIN_SECRET      = 32;                      // characters
    const MAX_BODY_BYTES  = 8192;
    const SKEW            = 300;                     // seconds either side of the site clock
    const MAX_LIFETIME    = 3600;                    // longest assertion lifetime accepted
    const NONCE_TTL       = 3600;                    // consumed nonces are remembered this long
    const AUDIT_LIMIT     = 20;
    const OPERATION_HOSTED = 'hosted.request';       // the only operation the AI connector uses
    const VALID_DEFAULT   = 31536000;                // a stored pairing stays valid 365 days from pairing
    const VALID_MIN       = 3600;                    // shortest stored validity the filter may set
    const VALID_MAX       = 34560000;                // longest stored validity the filter may set (400 days)

    /** Assertion fields the hosted service must send, all covered by the signature. feature_endpoint is the AI endpoint (eighth field, owner decision on #347). */
    public static function assertion_fields() {
        return array( 'contract', 'site', 'company_uuid', 'operations', 'nonce', 'issued_at', 'expires_at', 'feature_endpoint' );
    }

    /**
     * True only for a canonical, non-nil UUID string. A local integer (1, '1', 42) is always false, so the
     * site-local company_id can never pass as a Central company UUID.
     */
    public static function is_company_uuid( $value ) {
        if ( ! is_string( $value ) ) { return false; }
        if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value ) ) { return false; }
        return '00000000-0000-0000-0000-000000000000' !== strtolower( $value );
    }

    /**
     * The per-site secret from the secret store, provisioned by the Central operator. It is never taken from a
     * pairing response. Source: the constant TZSEM_CENTRAL_SITE_SECRET, else the filter tzsem_central_site_secret.
     * Returns '' when absent or shorter than MIN_SECRET, so nothing is sent without it. Never log or echo the result.
     */
    public static function provisioned_secret() {
        $raw = '';
        if ( defined( 'TZSEM_CENTRAL_SITE_SECRET' ) ) {
            $raw = constant( 'TZSEM_CENTRAL_SITE_SECRET' );
        } elseif ( function_exists( 'apply_filters' ) ) {
            $raw = apply_filters( 'tzsem_central_site_secret', '' );
        }
        return is_string( $raw ) && strlen( $raw ) >= self::MIN_SECRET ? $raw : '';
    }

    /** HMAC-SHA256 over "<timestamp>.<nonce>.<body>", formatted as sha256=<hex>. */
    public static function sign( $secret, $timestamp, $nonce, $body ) {
        return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $nonce . '.' . $body, (string) $secret );
    }

    /**
     * Checks a signed pairing assertion and returns its claims. Does not store anything.
     *
     * @param string $raw_body Exact JSON body as received (signature covers these bytes).
     * @param array  $headers  Response headers: X-TZFD-Timestamp, X-TZFD-Nonce, X-TZFD-Signature.
     * @param string $site_id  This site's identifier (must match the assertion's site).
     * @param string $secret   Per-site credential.
     * @param int    $now      Current Unix time.
     */
    public static function verify_assertion( $raw_body, array $headers, $site_id, $secret, $now ) {
        if ( ! is_string( $raw_body ) || '' === $raw_body || strlen( $raw_body ) > self::MAX_BODY_BYTES ) { return self::fail( 'malformed' ); }
        if ( ! is_string( $site_id ) || 1 !== preg_match( '/^[A-Za-z0-9_.-]{1,64}$/D', $site_id ) ) { return self::fail( 'site_invalid' ); }
        if ( ! is_string( $secret ) || strlen( $secret ) < self::MIN_SECRET ) { return self::fail( 'credential_missing' ); }

        $h = array();
        foreach ( $headers as $name => $value ) {
            if ( is_scalar( $value ) ) { $h[ strtolower( (string) $name ) ] = (string) $value; }
        }
        $ts    = isset( $h['x-tzfd-timestamp'] ) ? $h['x-tzfd-timestamp'] : '';
        $nonce = isset( $h['x-tzfd-nonce'] ) ? $h['x-tzfd-nonce'] : '';
        $sig   = isset( $h['x-tzfd-signature'] ) ? $h['x-tzfd-signature'] : '';
        if ( 1 !== preg_match( '/^[0-9]{1,11}$/D', $ts ) || abs( (int) $now - (int) $ts ) > self::SKEW ) { return self::fail( 'stale' ); }
        if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $nonce ) ) { return self::fail( 'nonce_invalid' ); }
        if ( ! hash_equals( self::sign( $secret, $ts, $nonce, $raw_body ), $sig ) ) { return self::fail( 'bad_signature' ); }

        $claims = json_decode( $raw_body, true );
        if ( ! is_array( $claims ) ) { return self::fail( 'malformed' ); }
        foreach ( self::assertion_fields() as $field ) {
            if ( ! array_key_exists( $field, $claims ) ) { return self::fail( 'missing_field' ); }
        }
        if ( self::CONTRACT !== $claims['contract'] ) { return self::fail( 'contract_unsupported' ); }
        if ( ! is_string( $claims['site'] ) || ! hash_equals( $site_id, $claims['site'] ) ) { return self::fail( 'site_mismatch' ); }
        if ( ! self::is_company_uuid( $claims['company_uuid'] ) ) { return self::fail( 'company_invalid' ); }
        if ( ! is_string( $claims['nonce'] ) || ! hash_equals( $nonce, $claims['nonce'] ) ) { return self::fail( 'nonce_mismatch' ); }
        if ( ! is_int( $claims['issued_at'] ) || ! is_int( $claims['expires_at'] ) ) { return self::fail( 'malformed' ); }
        if ( $claims['issued_at'] > (int) $now + 30 ) { return self::fail( 'future_dated' ); }
        if ( $claims['expires_at'] <= (int) $now ) { return self::fail( 'expired' ); }
        $life = $claims['expires_at'] - $claims['issued_at'];
        if ( $life < 1 || $life > self::MAX_LIFETIME ) { return self::fail( 'lifetime_invalid' ); }
        if ( ! is_array( $claims['operations'] ) || array() === $claims['operations'] ) { return self::fail( 'malformed' ); }
        foreach ( $claims['operations'] as $op ) {
            if ( ! is_string( $op ) ) { return self::fail( 'malformed' ); }
        }
        if ( self::nonce_seen( $nonce, $now ) ) { return self::fail( 'replayed' ); }

        return array( 'ok' => true, 'reason' => 'verified', 'claims' => $claims );
    }

    /**
     * Stores the pairing after a verified assertion. A different company than the current one is refused
     * unless $reassign is true. The site credential is replaced on every successful call (rotation).
     */
    public static function connect( $raw_body, array $headers, $site_id, $secret, $now, $reassign = false, $pairing_url = '' ) {
        if ( ! TZSEM_AI_Binding_Guard::acquire() ) { return self::fail( 'busy' ); }
        try {
        // The transport supplies the actual successful pairing request URL. It is
        // not a field from the assertion and cannot grant additional operations.
        $origin = '' === $pairing_url ? '' : self::https_origin( $pairing_url );
        if ( '' !== $pairing_url && '' === $origin ) { return self::fail( 'pairing_origin_invalid' ); }
        $v = self::verify_assertion( $raw_body, $headers, $site_id, $secret, $now );
        if ( empty( $v['ok'] ) ) { return $v; }
        $claims  = $v['claims'];
        $current = self::current();
        if ( null !== $current && $current['company_uuid'] !== $claims['company_uuid'] && ! $reassign ) {
            return self::fail( 'company_reassign_required' );
        }
        $action = null === $current ? 'connect' : ( $current['company_uuid'] === $claims['company_uuid'] ? 'rotate' : 'reassign' );

        $record = array(
            'v'            => self::RECORD_VERSION,
            'contract'     => self::CONTRACT,
            'site_id'      => $site_id,
            'company_uuid' => $claims['company_uuid'],
            'operations'   => array_values( array_unique( $claims['operations'] ) ),
            'paired_at'    => (int) $now,
            // The assertion proves the pairing at this moment (at most one hour old). The stored pairing
            // lasts self::valid_seconds() from now, so hosted calls keep working after the assertion's own
            // expiry. Re-pairing, rotation or disconnect replace or remove it.
            'expires_at'   => (int) $now + self::valid_seconds(),
        );
        if ( '' !== $origin ) {
            $record['pairing_origin'] = $origin;
        } elseif ( null !== $current && $current['site_id'] === $site_id && $current['company_uuid'] === $claims['company_uuid'] && isset( $current['pairing_origin'] ) ) {
            // A legacy same-company rotation cannot silently remove an existing pin.
            $record['pairing_origin'] = $current['pairing_origin'];
        }
        update_option( self::OPTION, $record, false );
        update_option( self::SECRET_OPTION, $secret, false );
        delete_option( self::ENDED_OPTION ); // a verified pairing replaces any earlier revocation notice
        self::remember_nonce( $headers, $now );
        self::audit( $action, $claims['company_uuid'], $now );
        return array( 'ok' => true, 'reason' => $action, 'company_uuid' => $claims['company_uuid'] );
        } finally { TZSEM_AI_Binding_Guard::release(); }
    }

    /** Normalize HTTPS host and effective port; userinfo and invalid URLs are refused. */
    public static function https_origin( $url ) {
        if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 ) { return ''; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure PHP contract tests use the same parser.
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ||
             'https' !== strtolower( $parts['scheme'] ) || '' === $parts['host'] ||
             isset( $parts['user'] ) || isset( $parts['pass'] ) ) { return ''; }
        $port = isset( $parts['port'] ) ? (int) $parts['port'] : 443;
        if ( $port < 1 || $port > 65535 ) { return ''; }
        return 'https://' . strtolower( $parts['host'] ) . ( 443 === $port ? '' : ':' . $port );
    }

    /** Return the origin pin only for the currently stored site. No credential. */
    public static function pairing_origin( $site_id ) {
        $record = self::current();
        if ( null === $record || ( $record['site_id'] ?? null ) !== $site_id || ! array_key_exists( 'pairing_origin', $record ) ) { return ''; }
        $origin = $record['pairing_origin'];
        return is_string( $origin ) && self::https_origin( $origin ) === $origin ? $origin : 'invalid';
    }

    /**
     * How long a stored pairing stays valid, in seconds. Default 365 days. The filter
     * tzsem_central_pairing_valid_seconds may change it, bounded to one hour .. 400 days.
     */
    public static function valid_seconds() {
        $v = function_exists( 'apply_filters' ) ? apply_filters( 'tzsem_central_pairing_valid_seconds', self::VALID_DEFAULT ) : self::VALID_DEFAULT;
        if ( ! is_int( $v ) ) { $v = self::VALID_DEFAULT; }
        return max( self::VALID_MIN, min( self::VALID_MAX, $v ) );
    }

    /**
     * Confirms this site may send an operation to its paired company. No network call is made.
     * Returns ok with company_uuid, or an error reason. Local data is never read or changed here.
     */
    public static function resolve( $site_id, $operation = self::OPERATION_HOSTED, $now = null ) {
        $now    = null === $now ? time() : (int) $now;
        $record = get_option( self::OPTION, null );
        if ( ! is_array( $record ) ) { return self::fail( 'not_paired' ); }
        if ( ! isset( $record['v'] ) || self::RECORD_VERSION !== $record['v'] ) { return self::fail( 'pairing_unsupported' ); }
        if ( ! isset( $record['site_id'], $record['company_uuid'], $record['expires_at'], $record['operations'] ) ) { return self::fail( 'pairing_invalid' ); }
        if ( ! is_string( $site_id ) || ! is_string( $record['site_id'] ) || ! hash_equals( $record['site_id'], $site_id ) ) { return self::fail( 'site_mismatch' ); }
        if ( ! self::is_company_uuid( $record['company_uuid'] ) ) { return self::fail( 'pairing_invalid' ); }
        if ( (int) $record['expires_at'] <= $now ) { return self::fail( 'pairing_expired' ); }
        if ( ! is_array( $record['operations'] ) || ! in_array( $operation, $record['operations'], true ) ) { return self::fail( 'operation_not_paired' ); }
        if ( '' === (string) get_option( self::SECRET_OPTION, '' ) ) { return self::fail( 'credential_missing' ); }
        return array( 'ok' => true, 'reason' => 'resolved', 'company_uuid' => $record['company_uuid'] );
    }

    /**
     * Removes the pairing reference and the site credential. Local bookings, customers, settings and
     * integer company_id values stay exactly as they were. An owner's disconnect also clears any earlier
     * revocation notice, so the screen starts again from "not paired".
     */
    public static function disconnect( $now = null ) {
        if ( ! TZSEM_AI_Binding_Guard::acquire() ) { return false; }
        try {
        return self::remove( 'disconnect', null === $now ? time() : (int) $now );
        } finally { TZSEM_AI_Binding_Guard::release(); }
    }

    /**
     * Titan Central or the hosted service said this site is no longer paired (issue #543). Removes the pairing and
     * the site credential like disconnect(), and records why and when, so the AI Services screen can tell the
     * owner what happened and offer to pair again. Only the reason and the time are kept: never a secret.
     */
    public static function revoke( $now = null ) {
        if ( ! TZSEM_AI_Binding_Guard::acquire() ) { return false; }
        try {
        $now = null === $now ? time() : (int) $now;
        self::remove( 'revoked', $now );
        update_option( self::ENDED_OPTION, array( 'reason' => 'revoked', 'at' => $now ), false );
        return true;
        } finally { TZSEM_AI_Binding_Guard::release(); }
    }

    /** Why the last pairing ended without the owner (reason revoked, time), or null. */
    public static function ended() {
        $e = get_option( self::ENDED_OPTION, null );
        if ( ! is_array( $e ) || ! isset( $e['reason'] ) || 'revoked' !== $e['reason'] ) { return null; }
        return array( 'reason' => 'revoked', 'at' => isset( $e['at'] ) ? (int) $e['at'] : 0 );
    }

    /**
     * Pairing health for the AI Services screen (issue #543). No network call and no secret in the answer.
     *
     * state: active (hosted calls may be sent), not_paired, revoked (Central or the hosted service ended it),
     *        expired, site_changed (the Site ID is not the one that was paired), no_hosted (paired without
     *        hosted.request), broken (unknown record version, invalid record or missing credential).
     *
     * @param string   $site_id This site's current Site ID.
     * @param int|null $now     Unix time.
     * @return array{state:string, company_uuid:string, expires_at:int, ended_at:int}
     */
    public static function health( $site_id, $now = null ) {
        $now    = null === $now ? time() : (int) $now;
        $record = get_option( self::OPTION, null );
        if ( ! is_array( $record ) ) {
            $ended = self::ended();
            return array(
                'state'        => null === $ended ? 'not_paired' : $ended['reason'],
                'company_uuid' => '',
                'expires_at'   => 0,
                'ended_at'     => null === $ended ? 0 : $ended['at'],
            );
        }
        $map = array(
            'resolved'             => 'active',
            'pairing_expired'      => 'expired',
            'site_mismatch'        => 'site_changed',
            'operation_not_paired' => 'no_hosted',
        );
        $r = self::resolve( $site_id, self::OPERATION_HOSTED, $now );
        return array(
            'state'        => isset( $map[ $r['reason'] ] ) ? $map[ $r['reason'] ] : 'broken',
            'company_uuid' => isset( $record['company_uuid'] ) && self::is_company_uuid( $record['company_uuid'] ) ? $record['company_uuid'] : '',
            'expires_at'   => isset( $record['expires_at'] ) ? (int) $record['expires_at'] : 0,
            'ended_at'     => 0,
        );
    }

    /**
     * True when the stored pairing no longer holds (expired, Site ID changed, or a broken record), so a new
     * verified pairing may replace it without the explicit company switch. A valid pairing, or one without
     * hosted.request that Central still holds, keeps the switch rule.
     */
    public static function replaceable( $site_id, $now = null ) {
        return in_array( self::health( $site_id, $now )['state'], array( 'expired', 'site_changed', 'broken' ), true );
    }

    private static function remove( $action, $now ) {
        $current = self::current();
        delete_option( self::SECRET_OPTION );
        delete_option( self::OPTION );
        delete_option( self::ENDED_OPTION );
        if ( null !== $current ) { self::audit( $action, $current['company_uuid'], $now ); }
        return true;
    }

    /** Admin status. Never includes the credential. */
    public static function status() {
        $current = self::current();
        return array(
            'connected'    => null !== $current && '' !== (string) get_option( self::SECRET_OPTION, '' ),
            'company_uuid' => null === $current ? '' : $current['company_uuid'],
            'site_id'      => null === $current ? '' : $current['site_id'],
            'expires_at'   => null === $current ? 0 : (int) $current['expires_at'],
            'operations'   => null === $current || ! is_array( $current['operations'] ?? null ) ? array() : array_values( array_filter( $current['operations'], 'is_string' ) ),
            'has_credential' => '' !== (string) get_option( self::SECRET_OPTION, '' ),
            'record_version' => self::RECORD_VERSION,
            'audit'        => self::audit_log(),
        );
    }

    /** Redacted audit trail: action, company UUID and time. */
    public static function audit_log() {
        $log = get_option( self::AUDIT_OPTION, array() );
        return is_array( $log ) ? array_values( $log ) : array();
    }

    /** Stored pairing record, or null. Used for status and reassignment checks only. */
    private static function current() {
        $record = get_option( self::OPTION, null );
        if ( ! is_array( $record ) || ! isset( $record['company_uuid'] ) || ! self::is_company_uuid( $record['company_uuid'] ) ) { return null; }
        return $record;
    }

    private static function nonce_seen( $nonce, $now ) {
        $seen = get_option( self::NONCE_OPTION, array() );
        if ( ! is_array( $seen ) ) { return false; }
        $key = hash( 'sha256', $nonce );
        return isset( $seen[ $key ] ) && (int) $seen[ $key ] >= (int) $now - self::NONCE_TTL;
    }

    private static function remember_nonce( array $headers, $now ) {
        $h = array();
        foreach ( $headers as $name => $value ) {
            if ( is_scalar( $value ) ) { $h[ strtolower( (string) $name ) ] = (string) $value; }
        }
        if ( ! isset( $h['x-tzfd-nonce'] ) ) { return; }
        $seen = get_option( self::NONCE_OPTION, array() );
        $seen = is_array( $seen ) ? $seen : array();
        foreach ( $seen as $key => $time ) {
            if ( (int) $time < (int) $now - self::NONCE_TTL ) { unset( $seen[ $key ] ); }
        }
        $seen[ hash( 'sha256', $h['x-tzfd-nonce'] ) ] = (int) $now;
        update_option( self::NONCE_OPTION, $seen, false );
    }

    private static function audit( $action, $company_uuid, $now ) {
        $log   = get_option( self::AUDIT_OPTION, array() );
        $log   = is_array( $log ) ? array_values( $log ) : array();
        $log[] = array( 'action' => (string) $action, 'company_uuid' => (string) $company_uuid, 'at' => (int) $now );
        $log   = array_slice( $log, -self::AUDIT_LIMIT );
        update_option( self::AUDIT_OPTION, $log, false );
    }

    private static function fail( $reason ) {
        return array( 'ok' => false, 'reason' => (string) $reason );
    }
}
