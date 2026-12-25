<?php
/** Signed read-only native booking catalogue and availability. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-central-tenant.php';
require_once __DIR__ . '/class-tzsem-ai-pairing.php';
require_once __DIR__ . '/class-tzsem-connected-booking.php';

final class TZSEM_Connected_Booking_Read {
    const CATALOGUE = 'tzfd-booking-catalogue/1';
    const AVAILABILITY = 'tzfd-booking-availability/1';

    private static function read( $contract, $path, $audience, array $extra = array() ) {
        try {
            // This connector currently supports only the canonical pairing origin.
            // Never forward an existing per-site credential after an origin change.
            if ( 'https://titanzero.pro/api/tzfd/pair' !== TZSEM_AI_Pairing::endpoint() ) { return false; }
            $site = TZSEM_AI_Pairing::current_site_id();
            $record = get_option( TZSEM_Central_Tenant::OPTION, null );
            // The separate signed pairing-origin fix must first pin an explicit pairing.
            // A legacy unpinned or custom-origin credential is never sent by this new endpoint.
            if ( ! is_array( $record ) || ( $record['pairing_origin'] ?? null ) !== 'https://titanzero.pro' ) { return false; }
            $binding = TZSEM_Central_Tenant::resolve( $site );
            if ( empty( $binding['ok'] ) ) { return false; }
            $secret = get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' );
            if ( ! is_string( $secret ) || ! preg_match( '/^[a-f0-9]{64}$/D', $secret ) ) { return false; }
            $body = wp_json_encode( array_merge( array( 'contract' => $contract, 'audience' => $audience, 'site' => $site ), $extra ) );
            if ( ! is_string( $body ) || strlen( $body ) > 1024 ) { return false; }
            $nonce = bin2hex( random_bytes( 16 ) ); $ts = (string) time();
            $response = wp_safe_remote_post( 'https://titanzero.pro/api/tzfd/v1/' . $path, array(
                'timeout' => 8, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 65536,
                'headers' => array( 'Content-Type' => 'application/json', 'X-TZFD-Contract' => $contract,
                    'X-TZFD-Site' => $site, 'X-TZFD-Timestamp' => $ts, 'X-TZFD-Nonce' => $nonce,
                    'X-TZFD-Signature' => TZSEM_Central_Tenant::sign( $secret, $ts, $nonce, $body ) ),
                'body' => $body,
            ) );
            if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { return false; }
            $raw = wp_remote_retrieve_body( $response ); $reply_ts = wp_remote_retrieve_header( $response, 'x-tzfd-timestamp' );
            $reply_nonce = wp_remote_retrieve_header( $response, 'x-tzfd-nonce' ); $signature = wp_remote_retrieve_header( $response, 'x-tzfd-signature' );
            if ( ! is_string( $raw ) || strlen( $raw ) > 65536 || ! is_string( $reply_ts ) || ! preg_match( '/^\d{1,11}$/D', $reply_ts ) || abs( time() - (int) $reply_ts ) > 300 ||
                 ! is_string( $reply_nonce ) || ! hash_equals( $nonce, $reply_nonce ) || $contract !== wp_remote_retrieve_header( $response, 'x-tzfd-contract' ) ||
                 ! is_string( $signature ) || ! hash_equals( TZSEM_Central_Tenant::sign( $secret, $reply_ts, $nonce, $raw ), $signature ) ) { return false; }
            $out = json_decode( $raw, true );
            if ( ! is_array( $out ) || ( $out['contract'] ?? null ) !== $contract || ( $out['site'] ?? null ) !== $site || ( $out['company_uuid'] ?? null ) !== $binding['company_uuid'] ) { return false; }
            // Recheck current pairing after HTTP; mapping never succeeds after disconnect/re-pair.
            $current = TZSEM_Central_Tenant::resolve( $site );
            if ( empty( $current['ok'] ) || $current['company_uuid'] !== $binding['company_uuid'] || get_option( TZSEM_Central_Tenant::SECRET_OPTION, '' ) !== $secret || get_option( TZSEM_Central_Tenant::OPTION, null ) !== $record ) { return false; }
            return $out;
        } catch ( Throwable $e ) { return false; }
    }

    /** Canonical, validated owner-visible catalogue. Order is not part of the review. */
    public static function catalogue_projection( $out ) {
        if ( ! is_array( $out ) || count( $out ) !== 5 || ( $out['contract'] ?? null ) !== self::CATALOGUE ||
             ! TZSEM_AI_Pairing::valid_site_id( $out['site'] ?? null ) || ! TZSEM_Central_Tenant::is_company_uuid( $out['company_uuid'] ?? null ) ||
             ! is_array( $out['calendars'] ?? null ) || ! is_array( $out['services'] ?? null ) || count( $out['calendars'] ) > 100 || count( $out['services'] ) > 100 ) { return false; }
        if ( array_values( $out['calendars'] ) !== $out['calendars'] || array_values( $out['services'] ) !== $out['services'] ) { return false; }
        $calendars = array(); $services = array();
        foreach ( $out['calendars'] as $row ) {
            if ( ! is_array( $row ) || count( $row ) !== 3 || ! TZSEM_Central_Tenant::is_company_uuid( $row['id'] ?? null ) || ! is_string( $row['name'] ?? null ) || '' === trim( $row['name'] ) || ! is_string( $row['timezone'] ?? null ) ) { return false; }
            try { new DateTimeZone( $row['timezone'] ); } catch ( Throwable $e ) { return false; }
            $id = strtolower( $row['id'] );
            if ( isset( $calendars[$id] ) ) { return false; }
            $calendars[$id] = array( 'id' => $row['id'], 'name' => $row['name'], 'timezone' => $row['timezone'] );
        }
        foreach ( $out['services'] as $row ) {
            if ( ! is_array( $row ) || count( $row ) !== 3 || ! TZSEM_Central_Tenant::is_company_uuid( $row['id'] ?? null ) || ! is_string( $row['name'] ?? null ) || '' === trim( $row['name'] ) || ! is_int( $row['duration_minutes'] ?? null ) || $row['duration_minutes'] < 5 || $row['duration_minutes'] > 480 ) { return false; }
            $id = strtolower( $row['id'] );
            if ( isset( $services[$id] ) ) { return false; }
            $services[$id] = array( 'id' => $row['id'], 'name' => $row['name'], 'duration_minutes' => $row['duration_minutes'] );
        }
        ksort( $calendars, SORT_STRING ); ksort( $services, SORT_STRING );
        return array( 'contract' => self::CATALOGUE, 'site' => $out['site'], 'company_uuid' => $out['company_uuid'], 'calendars' => array_values( $calendars ), 'services' => array_values( $services ) );
    }

    public static function catalogue() {
        $out = self::read( self::CATALOGUE, 'booking-catalogue', 'supercharged.booking.catalogue' );
        return false === self::catalogue_projection( $out ) ? false : $out;
    }

    private static function utc( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $value ) ) { return false; }
        try { $d = new DateTimeImmutable( $value ); return $d->format( 'Y-m-d\TH:i:s.v\Z' ) === $value ? $d : false; } catch ( Throwable $e ) { return false; }
    }
    /** IDs are read from the reviewed server-side map; never trust native IDs from a public request. */
    public static function availability( array $mapping, $local_service, $from, $to, $expected_minutes = null ) {
        if ( ! is_int( $expected_minutes ) || $expected_minutes < 5 || $expected_minutes > 480 || ! is_string( $local_service ) ) { return false; }
        $calendar = $mapping['calendar_id'] ?? null; $service = $mapping['services'][ (string) $local_service ] ?? null;
        $a = self::utc( $from ); $b = self::utc( $to );
        if ( ! TZSEM_Central_Tenant::is_company_uuid( $calendar ) || ! TZSEM_Central_Tenant::is_company_uuid( $service ) || false === $a || false === $b || $b <= $a || $b->getTimestamp() - $a->getTimestamp() > 604800 ) { return false; }
        $out = self::read( self::AVAILABILITY, 'booking-availability', 'supercharged.booking.availability', array( 'calendar_id' => $calendar, 'service_id' => $service, 'from' => $from, 'to' => $to ) );
        if ( ! is_array( $out ) || count( $out ) !== 10 || ( $out['company_uuid'] ?? null ) !== ( $mapping['company_uuid'] ?? null ) || ( $out['calendar_id'] ?? null ) !== $calendar || ( $out['service_id'] ?? null ) !== $service || ( $out['timezone'] ?? null ) !== ( $mapping['timezone'] ?? null ) || ( $out['from'] ?? null ) !== $from || ( $out['to'] ?? null ) !== $to || ( $out['duration_minutes'] ?? null ) !== $expected_minutes || ! is_array( $out['slots'] ?? null ) || count( $out['slots'] ) > 500 ) { return false; }
        $previous = null;
        foreach ( $out['slots'] as $slot ) {
            if ( ! is_array( $slot ) || count( $slot ) !== 2 ) { return false; }
            $start = self::utc( $slot['start'] ?? null ); $end = self::utc( $slot['end'] ?? null );
            if ( false === $start || false === $end || $start < $a || $end > $b || $end->getTimestamp() - $start->getTimestamp() !== 60 * $out['duration_minutes'] || ( null !== $previous && $start <= $previous ) ) { return false; }
            $previous = $start;
        }
        return $out['slots'];
    }
    /** Only local date, local form/service and reviewed mapping are exposed by the public slot route. */
    public static function public_day( array $mapping, $local_service, $day, $expected_minutes = null ) {
        if ( ! is_string( $day ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $day ) ||
             ! is_string( $local_service ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,100}$/D', $local_service ) ||
             ! is_string( $mapping['timezone'] ?? null ) ) { return false; }
        try {
            $zone = new DateTimeZone( $mapping['timezone'] );
            $start = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, $zone );
            if ( ! $start || $start->format( 'Y-m-d' ) !== $day || $start->format( 'H:i' ) !== '00:00' ) { return false; }
            $today = new DateTimeImmutable( 'today', $zone );
            if ( $start < $today || $start > $today->modify( '+366 days' ) ) { return false; }
            $end = $start->modify( '+1 day' );
            $utc = new DateTimeZone( 'UTC' );
            $slots = self::availability( $mapping, $local_service, $start->setTimezone( $utc )->format( 'Y-m-d\TH:i:s.v\Z' ), $end->setTimezone( $utc )->format( 'Y-m-d\TH:i:s.v\Z' ), $expected_minutes );
            if ( false === $slots ) { return false; }
            $result = array();
            foreach ( $slots as $slot ) {
                $a = self::utc( $slot['start'] )->setTimezone( $zone ); $b = self::utc( $slot['end'] )->setTimezone( $zone );
                // Existing create contract supports same-day slots only, rejects DST folds/gaps.
                if ( $a->format( 'Y-m-d' ) !== $day || $b->format( 'Y-m-d' ) !== $day || $a->format( 'H:i' ) >= $b->format( 'H:i' ) ) { continue; }
                if ( ! TZSEM_Connected_Booking::unique_local_slot( $day, $a->format( 'H:i' ), $b->format( 'H:i' ), $zone ) ) { continue; }
                $key = $a->format( 'H:i' ) . '/' . $b->format( 'H:i' );
                if ( isset( $result[$key] ) ) { $result[$key] = false; continue; }
                $result[$key] = array( 'start' => $a->format( 'H:i' ), 'end' => $b->format( 'H:i' ) );
            }
            return array_values( array_filter( $result ) );
        } catch ( Throwable $e ) { return false; }
    }

}
