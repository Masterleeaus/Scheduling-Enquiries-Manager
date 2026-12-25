<?php
/**
 * Explicitly mapped, connected public booking intake. No local booking write,
 * local notification or fallback is allowed for a connected form.
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-central-tenant.php';
require_once __DIR__ . '/class-tzsem-ai-pairing.php';
require_once __DIR__ . '/class-tzsem-capacity-lock.php';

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

    /** Current option from the authoritative database, bypassing request and persistent object caches.
     * Called only while the same per-form authority lock is held by every supported writer. */
    public static function fresh_mapping( $db, $form_id ) {
        if ( defined( self::FORMS ) ) { return self::mapping( $form_id ); }
        if ( ! is_int( $form_id ) || $form_id < 1 || ! isset( $db->options ) || ! method_exists( $db, 'prepare' ) || ! method_exists( $db, 'get_var' ) ) { return false; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- This security-sensitive routing decision must not use stale cached options.
        $value = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $db->options, self::MAP_PREFIX . $form_id ) );
        if ( ! empty( $db->last_error ) ) { return false; }
        if ( null === $value ) { return null; }
        $decoded = maybe_unserialize( $value );
        return is_array( $decoded ) ? $decoded : false;
    }

    /** A reviewed mapping pins the exact local data-collection structure and configured email field. */
    public static function form_revision( $row ) {
        if ( ! is_array( $row ) || ! is_string( $row['form_structure'] ?? null ) || ! is_string( $row['cu_user_email_field'] ?? null ) ) { return false; }
        return hash( 'sha256', $row['form_structure'] . "\0" . $row['cu_user_email_field'] );
    }

    public static function reviewed_form( $row ) {
        $parsed = json_decode( str_replace( array( '&qquot;', "\n", "\r" ), array( '\\"', '\\n', '' ), (string) $row['form_structure'] ), true );
        if ( ! is_array( $parsed ) || ! is_array( $parsed[0] ?? null ) ) { return false; }
        $field = null; $names = array(); $phones = array();
        foreach ( $parsed[0] as $f ) {
            if ( ! is_array( $f ) || ! is_string( $f['name'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9_]{1,100}$/D', $f['name'] ) ) { continue; }
            if ( 'fapp' === ( $f['ftype'] ?? null ) ) { if ( null !== $field ) { return false; } $field = $f; }
            if ( 'ffile' === ( $f['ftype'] ?? null ) ) { return false; } // No silent discard of customer photographs.
            if ( 'ftext' === ( $f['ftype'] ?? null ) ) { $names[$f['name']] = $f['title'] ?? $f['name']; $phones[$f['name']] = $f['title'] ?? $f['name']; }
        }
        if ( ! is_array( $field['services'] ?? null ) || ! $names || ! $field['services'] || count( $field['services'] ) > 50 ) { return false; }
        $services = array();
        foreach ( $field['services'] as $s ) {
            if ( ! is_array( $s ) || ! is_scalar( $s['idx'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,100}$/D', (string) $s['idx'] ) || isset( $services[(string) $s['idx']] ) || ! is_numeric( $s['duration'] ?? null ) || (float) $s['duration'] !== (float) (int) $s['duration'] || (int) $s['duration'] < 1 || (int) ( $s['capacity'] ?? 0 ) !== 1 ) { return false; }
            $services[(string) $s['idx']] = array( 'name' => (string) ( $s['name'] ?? '' ), 'duration' => (int) $s['duration'] );
        }
        return array( 'field' => $field['name'], 'services' => $services, 'names' => $names, 'phones' => $phones );
    }
    /** Derive duration from the reviewed local form, never add it to the immutable recovery mapping. */
    public static function reviewed_durations( $row, $mapping ) {
        if ( ! is_array( $row ) || ! is_string( $row['form_structure'] ?? null ) ) { return false; }
        $form = self::reviewed_form( $row );
        if ( ! $form || ! is_array( $mapping ) || ( $mapping['field'] ?? null ) !== $form['field'] || ! is_array( $mapping['services'] ?? null ) || ! $mapping['services'] ) { return false; }
        $out = array();
        foreach ( $mapping['services'] as $id => $native ) {
            if ( ! isset( $form['services'][$id] ) || ! TZSEM_Central_Tenant::is_company_uuid( $native ) ) { return false; }
            $minutes = $form['services'][$id]['duration'];
            if ( ! is_int( $minutes ) || $minutes < 5 || $minutes > 480 ) { return false; }
            $out[$id] = $minutes;
        }
        return $out;
    }

    /** Read/new-create policy only; original recovery separately checks the immutable mapping. */
    public static function validated_mapping( $db, $form_id, &$durations = null ) {
        $durations = null;
        $mapping = self::fresh_mapping( $db, $form_id );
        if ( ! is_array( $mapping ) ) { return $mapping; }
        // Explicit legacy wp-config mappings still require the actual scoped form duration. They alone may omit the revision pin.
        $legacy = defined( self::FORMS ) && ! isset( $mapping['form_revision'] );
        if ( ! is_int( $mapping['local_company_id'] ?? null ) || $mapping['local_company_id'] < 1 ||
            ( ! $legacy && ( ! is_string( $mapping['form_revision'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $mapping['form_revision'] ) ) ) ) { return false; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Revalidate exact current form rather than stale settings.
        $row = $db->get_row( $db->prepare( 'SELECT form_structure,cu_user_email_field FROM %i WHERE id=%d AND company_id=%d', $db->prefix . TZSEM_Tables::FORMS, $form_id, $mapping['local_company_id'] ), ARRAY_A );
        $revision = self::form_revision( $row );
        if ( ! empty( $db->last_error ) || ! is_string( $revision ) || ( ! $legacy && ! hash_equals( $mapping['form_revision'], $revision ) ) ) { return false; }
        $durations = self::reviewed_durations( $row, $mapping );
        return false === $durations ? false : $mapping;
    }

    /** Lock all affected forms in sorted order; check routing from the live DB before any local write. */
    public static function lock_local_forms( $db, array $form_ids ) {
        $ids = array();
        foreach ( $form_ids as $id ) {
            if ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) { return false; }
            if ( (int) $id < 1 ) { return false; }
            $ids[] = (int) $id;
        }
        $ids = array_unique( $ids ); sort( $ids, SORT_NUMERIC ); $locks = array();
        foreach ( $ids as $id ) {
            $lock = TZSEM_Capacity_Lock::acquire( $db, $id, 5, 'authority' );
            if ( false === $lock ) { self::unlock_forms( $db, $locks ); return false; }
            $locks[] = $lock;
            if ( null !== self::fresh_mapping( $db, $id ) ) { self::unlock_forms( $db, $locks ); return false; }
        }
        return $locks;
    }
    public static function unlock_forms( $db, array $locks ) {
        foreach ( array_reverse( $locks ) as $lock ) { TZSEM_Capacity_Lock::release( $db, $lock ); }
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

    /** Check elapsed UTC duration; local wall-clock subtraction is unsafe across DST changes. */
    public static function booking_duration_matches( $booking, $minutes ) {
        if ( ! is_array( $booking ) || ! is_int( $minutes ) || $minutes < 5 || $minutes > 480 || ! is_string( $booking['starts_at'] ?? null ) || ! is_string( $booking['ends_at'] ?? null ) ) { return false; }
        try { $a = new DateTimeImmutable( $booking['starts_at'] ); $b = new DateTimeImmutable( $booking['ends_at'] ); return $b->getTimestamp() - $a->getTimestamp() === $minutes * 60; } catch ( Throwable $e ) { return false; }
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
    public static function submit( $mapping, $form_id, $company_id, array $params, $email, $recovery_token = null, $reviewed_durations = null ) {
        $failure = array( 'status' => 'unconfirmed' );
        try {
            $booking = self::payload( $mapping, $company_id, $params, $email );
            if ( false === $booking || ! is_int( $form_id ) || $form_id < 1 ) { return $failure; }
            $sid = (string) $params['apps'][0]['sid'];
            if ( ! is_array( $reviewed_durations ) || ! self::booking_duration_matches( $booking, $reviewed_durations[$sid] ?? null ) ) { return $failure; }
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
            // A replay may return a later version at a different time. Only an unchanged
            // confirmed version 1 establishes the original submitted slot.
            return array( 'status' => 'confirmed' === $receipt['status'] && 1 === $receipt['version'] ? 'confirmed' : 'existing', 'id' => $receipt['id'] );
        } catch ( Throwable $e ) { return $failure; }
    }
}
