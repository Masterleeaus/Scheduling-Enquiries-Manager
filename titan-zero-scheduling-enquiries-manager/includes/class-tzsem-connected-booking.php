<?php
/**
 * Explicitly mapped, connected public booking intake. No local booking write,
 * local notification or fallback is allowed for a connected form.
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-central-tenant.php';
require_once __DIR__ . '/class-tzsem-ai-pairing.php';

final class TZSEM_Connected_Booking {
    const CONTRACT = 'tzfd-booking/1';
    const AUDIENCE = 'supercharged.booking.create';
    const URL = 'https://titanzero.pro/api/tzfd/v1/bookings';
    const FORMS = 'TZSEM_CONNECTED_BOOKING_FORMS';
    const KEY_OPTION = 'tzsem_connected_booking_identity_key';
    const MAP_PREFIX = 'tzsem_connected_booking_form_';

    /** null = local; false = invalid connected configuration (never fall back). */
    public static function mapping( $form_id ) {
        if ( ! defined( self::FORMS ) ) {
            if ( ! is_int( $form_id ) || $form_id < 1 ) { return false; }
            $saved = get_option( self::MAP_PREFIX . $form_id, null );
            return null === $saved ? null : ( is_array( $saved ) ? $saved : false );
        }
        $maps = constant( self::FORMS );
        if ( ! is_array( $maps ) ) { return false; }
        if ( ! array_key_exists( $form_id, $maps ) ) { return null; }
        return is_array( $maps[ $form_id ] ) ? $maps[ $form_id ] : false;
    }

    /** Local creation must never bypass an explicit connected mapping. */
    public static function local_write_allowed( $form_id ) {
        if ( ! is_int( $form_id ) && ! ( is_string( $form_id ) && ctype_digit( $form_id ) ) ) { return false; }
        $id = (int) $form_id;
        return $id > 0 && null === self::mapping( $id );
    }

    /** Reject nonexistent and ambiguous local times (DST gap/fold), not merely PHP normalization. */
    private static function instant( $date, $time, DateTimeZone $zone ) {
        if ( ! is_string( $date ) || ! is_string( $time ) ||
             ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) || ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time ) ) { return false; }
        $wall = $date . ' ' . $time;
        $utc = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $wall, new DateTimeZone( 'UTC' ) );
        if ( ! $utc || $utc->format( 'Y-m-d H:i' ) !== $wall ) { return false; }
        $stamp = $utc->getTimestamp();
        $changes = $zone->getTransitions( $stamp - 172800, $stamp + 172800 );
        if ( ! is_array( $changes ) ) { return false; }
        // A transition at UTC t changes the wall clock from t+old offset to
        // t+new offset. The half-open interval between them is never uniquely
        // representable, including on older PHP/tzdata implementations.
        $previous = null;
        foreach ( $changes as $change ) {
            $offset = (int) $change['offset'];
            if ( null !== $previous && $offset !== $previous ) {
                $before = (int) $change['ts'] + $previous;
                $after = (int) $change['ts'] + $offset;
                if ( $stamp >= min( $before, $after ) && $stamp < max( $before, $after ) ) { return false; }
            }
            $previous = $offset;
        }
        $matches = array();
        foreach ( $changes as $change ) {
            $candidate = ( new DateTimeImmutable( '@' . ( $stamp - $change['offset'] ) ) )->setTimezone( $zone );
            if ( $candidate->format( 'Y-m-d H:i' ) === $wall ) { $matches[ $candidate->getTimestamp() ] = $candidate; }
        }
        return 1 === count( $matches ) ? reset( $matches ) : false;
    }

    public static function unique_local_slot( $date, $start, $end, DateTimeZone $zone ) {
        $a = self::instant( $date, $start, $zone ); $b = self::instant( $date, $end, $zone );
        return false !== $a && false !== $b && $b > $a;
    }

    /** Map trusted form/service IDs and validated customer fields, never posted hosted identifiers or prices. */
    public static function payload( $mapping, $company_id, array $params, $email ) {
        if ( ! is_array( $mapping ) || ( $mapping['local_company_id'] ?? null ) !== $company_id ||
             ! TZSEM_Central_Tenant::is_company_uuid( $mapping['company_uuid'] ?? null ) ||
             ! TZSEM_Central_Tenant::is_company_uuid( $mapping['calendar_id'] ?? null ) ||
             ! is_string( $mapping['field'] ?? null ) || ! is_array( $mapping['services'] ?? null ) ||
             ! is_string( $mapping['name_field'] ?? null ) || ! is_string( $mapping['timezone'] ?? null ) ||
             ! isset( $params['apps'] ) || ! is_array( $params['apps'] ) || 1 !== count( $params['apps'] ) ||
             ! isset( $params['apps'][0] ) || ! is_array( $params['apps'][0] ) ) { return false; }
        $app = $params['apps'][0];
        if ( ( $app['field'] ?? null ) !== $mapping['field'] || 1 !== ( $app['quant'] ?? null ) ||
             ! is_scalar( $app['sid'] ?? null ) || '' === (string) $app['sid'] ) { return false; }
        $service = $mapping['services'][ (string) $app['sid'] ] ?? null;
        if ( ! TZSEM_Central_Tenant::is_company_uuid( $service ) || ! is_string( $app['slot'] ?? null ) ||
             ! preg_match( '/^(\d{2}:\d{2})\/(\d{2}:\d{2})$/D', $app['slot'], $slot ) ) { return false; }
        try {
            $zone = new DateTimeZone( $mapping['timezone'] );
            $start = self::instant( $app['date'] ?? null, $slot[1], $zone );
            $end = self::instant( $app['date'] ?? null, $slot[2], $zone );
        } catch ( Throwable $e ) { return false; }
        if ( false === $start || false === $end || $end <= $start ) { return false; }
        $name = $params[ $mapping['name_field'] ] ?? null;
        if ( ! is_string( $name ) || '' === trim( $name ) || strlen( $name ) > 200 ) { return false; }
        $phone_field = $mapping['phone_field'] ?? '';
        if ( ! is_string( $phone_field ) ) { return false; }
        $phone = '' === $phone_field ? '' : ( $params[ $phone_field ] ?? '' );
        if ( ! is_string( $phone ) || ! is_string( $email ) || strlen( $phone ) > 80 || strlen( $email ) > 254 ||
             ( '' === trim( $email ) && '' === trim( $phone ) ) ) { return false; }
        $booking = array(
            'calendar_id' => strtolower( $mapping['calendar_id'] ), 'service_id' => strtolower( $service ),
            'customer_name' => trim( $name ), 'starts_at' => $start->format( DATE_ATOM ), 'ends_at' => $end->format( DATE_ATOM ),
        );
        if ( '' !== trim( $email ) ) { $booking['customer_email'] = trim( $email ); }
        if ( '' !== trim( $phone ) ) { $booking['customer_phone'] = trim( $phone ); }
        return $booking;
    }

    /** Stable across requests and pairing-secret rotation; one non-autoloaded random site key, no PII journal. */
    private static function identity_key() {
        $key = get_option( self::KEY_OPTION, '' );
        if ( '' === $key ) {
            add_option( self::KEY_OPTION, bin2hex( random_bytes( 32 ) ), '', false );
            $key = get_option( self::KEY_OPTION, '' );
        }
        return is_string( $key ) && preg_match( '/^[a-f0-9]{64}$/D', $key ) ? $key : '';
    }

    /** Return only verified receipts; every other outcome is uncertain and forbids local fallback. */
    public static function submit( $mapping, $form_id, $company_id, array $params, $email, $recovery_token = null ) {
        $failure = array( 'status' => 'unconfirmed' );
        try {
            $booking = self::payload( $mapping, $company_id, $params, $email );
            if ( false === $booking || ! is_int( $form_id ) || $form_id < 1 ) { return $failure; }
            $site = TZSEM_AI_Pairing::current_site_id();
            $binding = TZSEM_Central_Tenant::resolve( $site );
            if ( ! defined( self::FORMS ) ) {
                $record = get_option( TZSEM_Central_Tenant::OPTION, null );
                if ( ! is_array( $record ) || ( $record['pairing_origin'] ?? null ) !== 'https://titanzero.pro' || TZSEM_AI_Pairing::endpoint() !== 'https://titanzero.pro/api/tzfd/pair' ) { return $failure; }
            }
            // The signed pairing currently grants hosted.request only. The explicit
            // form mapping and independent server connection grant are both required.
            if ( empty( $binding['ok'] ) || $binding['company_uuid'] !== $mapping['company_uuid'] ) { return $failure; }
            $secret = get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' );
            if ( ! is_string( $secret ) || ! preg_match( '/^[a-f0-9]{64}$/D', $secret ) ) { return $failure; }
            $identity = self::identity_key();
            if ( '' === $identity ) { return $failure; }
            $canonical = wp_json_encode( array( $site, $binding['company_uuid'], $form_id, $booking ) );
            if ( ! is_string( $canonical ) ) { return $failure; }
            // Identical submissions intentionally recover the same booking, even
            // after an uncertain HTTP response; edited submissions are not retries.
            $key = 'wp-booking-' . hash_hmac( 'sha256', $canonical, $identity );
            $body = wp_json_encode( array( 'contract' => self::CONTRACT, 'audience' => self::AUDIENCE,
                'site' => $site, 'idempotency_key' => $key, 'booking' => $booking ) );
            if ( ! is_string( $body ) || strlen( $body ) > 8192 ) { return $failure; }
            if ( null !== $recovery_token && ! TZSEM_Connected_Booking_Recovery::remember( $recovery_token, $form_id, $company_id, $mapping, $body ) ) { return $failure; }
            return self::send_body( $body, $site, $secret, $key );
        } catch ( Throwable $e ) { return $failure; }
    }

    /** Recovery accepts only a server-authenticated original envelope, never a posted customer payload. */
    public static function recover( $record, $mapping ) {
        $failure = array( 'status' => 'unconfirmed' );
        try {
            $site = TZSEM_AI_Pairing::current_site_id();
            $binding = TZSEM_Central_Tenant::resolve( $site );
            $pin = get_option( TZSEM_Central_Tenant::OPTION, null );
            if ( ! is_array( $mapping ) || empty( $binding['ok'] ) || $binding['company_uuid'] !== $mapping['company_uuid'] ||
                ! is_array( $pin ) || ( $pin['pairing_origin'] ?? null ) !== 'https://titanzero.pro' || TZSEM_AI_Pairing::endpoint() !== 'https://titanzero.pro/api/tzfd/pair' ) { return $failure; }
            $secret = get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' );
            $body = $record['body']; $decoded = json_decode( $body, true );
            if ( ! is_array( $decoded ) || ( $decoded['site'] ?? null ) !== $site || ! is_string( $secret ) || ! preg_match( '/^[a-f0-9]{64}$/D', $secret ) ||
                ! preg_match( '/^wp-booking-[a-f0-9]{64}$/D', $decoded['idempotency_key'] ?? '' ) ) { return $failure; }
            return self::send_body( $body, $site, $secret, $decoded['idempotency_key'] );
        } catch ( Throwable $e ) { return $failure; }
    }

    private static function send_body( $body, $site, $secret, $key ) {
        $failure = array( 'status' => 'unconfirmed' );
        try {
            $nonce = bin2hex( random_bytes( 16 ) );
            $ts = (string) time();
            $response = wp_safe_remote_post( self::URL, array(
                'timeout' => 12, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 8192,
                'headers' => array( 'Content-Type' => 'application/json', 'X-TZFD-Contract' => self::CONTRACT,
                    'X-TZFD-Site' => $site, 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce,
                    'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $secret, $ts, $nonce, $body ) ),
                'body' => $body,
            ) );
            if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { return $failure; }
            $raw = wp_remote_retrieve_body( $response );
            $reply_ts = wp_remote_retrieve_header( $response, 'x-tzfd-timestamp' );
            $reply_nonce = wp_remote_retrieve_header( $response, 'x-tzfd-nonce' );
            $signature = wp_remote_retrieve_header( $response, 'x-tzfd-signature' );
            if ( ! is_string( $raw ) || strlen( $raw ) > 8192 || ! is_string( $reply_ts ) ||
                 ! preg_match( '/^\d{1,11}$/D', $reply_ts ) || abs( time() - (int) $reply_ts ) > 300 ||
                 ! is_string( $reply_nonce ) || ! hash_equals( $nonce, $reply_nonce ) ||
                 self::CONTRACT !== wp_remote_retrieve_header( $response, 'x-tzfd-contract' ) ||
                 ! is_string( $signature ) || ! hash_equals( TZSEM_Central_Tenant::sign( $secret, $reply_ts, $nonce, $raw ), $signature ) ) { return $failure; }
            $out = json_decode( $raw, true );
            $receipt = is_array( $out ) ? ( $out['booking'] ?? null ) : null;
            if ( ! is_array( $out ) || 5 !== count( $out ) || ( $out['contract'] ?? null ) !== self::CONTRACT ||
                 ( $out['site'] ?? null ) !== $site || ( $out['idempotency_key'] ?? null ) !== $key ||
                 ( $out['status'] ?? null ) !== 'ok' || ! is_array( $receipt ) || 3 !== count( $receipt ) ||
                 ! TZSEM_Central_Tenant::is_company_uuid( $receipt['id'] ?? null ) ||
                 ! is_int( $receipt['version'] ?? null ) || $receipt['version'] < 1 ||
                 ! in_array( $receipt['status'] ?? null, array( 'confirmed', 'cancelled', 'waitlisted', 'completed', 'no_show' ), true ) ) { return $failure; }
            // A replay may return a current non-confirmed booking. Never claim it is confirmed.
            return array( 'status' => 'confirmed' === $receipt['status'] ? 'confirmed' : 'existing', 'id' => $receipt['id'] );
        } catch ( Throwable $e ) { return $failure; }
    }
}
