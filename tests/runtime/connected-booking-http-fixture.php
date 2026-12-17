<?php
/**
 * Disposable WordPress HTTP acceptance fixture, installed as an MU plugin by CI only.
 * Never package this file. The real form handler, WordPress HTTP API and DB remain in use.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_cb_config = get_option( 'tzsem_cb_http_mapping', null );
if ( ! is_array( $tzsem_cb_config ) ) { return; }
define( 'TZSEM_CONNECTED_BOOKING_FORMS', array( 1 => $tzsem_cb_config ) );

add_filter( 'pre_http_request', function( $pre, $args, $url ) {
    if ( 'https://titanzero.pro/api/tzfd/v1/bookings' !== $url ) { return $pre; }
    $log = get_option( 'tzsem_cb_http_calls', array() );
    $headers = array_change_key_case( (array) $args['headers'], CASE_LOWER );
    $body = json_decode( (string) $args['body'], true );
    $secret = get_option( 'tzsem_central_tenant_secret', '' );
    $nonce = $headers['x-tzfd-nonce'] ?? '';
    $ts = $headers['x-tzfd-timestamp'] ?? '';
    $sig = 'sha256=' . hash_hmac( 'sha256', $ts . '.' . $nonce . '.' . $args['body'], $secret );
    $key = $body['idempotency_key'] ?? '';
    $valid = is_array( $body ) && 5 === count( $body ) &&
        ( $body['contract'] ?? '' ) === 'tzfd-booking/1' &&
        ( $body['audience'] ?? '' ) === 'supercharged.booking.create' &&
        ( $body['site'] ?? '' ) === 'ci-connected-site' &&
        ( $headers['x-tzfd-site'] ?? '' ) === 'ci-connected-site' &&
        ( $headers['x-tzfd-contract'] ?? '' ) === 'tzfd-booking/1' &&
        preg_match( '/^[a-f0-9]{32}$/D', $nonce ) &&
        abs( time() - (int) $ts ) <= 300 &&
        hash_equals( $sig, $headers['x-tzfd-signature'] ?? '' ) &&
        preg_match( '/^wp-booking-[a-f0-9]{64}$/D', $key ) &&
        ( $body['booking']['calendar_id'] ?? '' ) === '22222222-2222-4222-8222-222222222222' &&
        ( $body['booking']['service_id'] ?? '' ) === '33333333-3333-4333-8333-333333333333' &&
        ( $body['booking']['customer_email'] ?? '' ) === get_option( 'tzsem_cb_http_email', '' ) &&
        ! isset( $body['booking']['price'] ) && ! isset( $body['company_id'] );
    $log[] = array( 'valid' => (bool) $valid, 'key' => $key, 'nonce' => $nonce );
    update_option( 'tzsem_cb_http_calls', $log, false );
    if ( ! $valid ) { return new WP_Error( 'test_invalid_request', 'Invalid connected booking fixture request' ); }
    $receipts = get_option( 'tzsem_cb_http_receipts', array() );
    if ( ! isset( $receipts[ $key ] ) ) {
        $receipts[ $key ] = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        update_option( 'tzsem_cb_http_receipts', $receipts, false );
    }
    // The first response is lost AFTER the simulated canonical commit. Subsequent
    // attempts use the same receipt, even after local site credential rotation.
    if ( 'timeout' === get_option( 'tzsem_cb_http_mode' ) ) {
        return new WP_Error( 'http_request_failed', 'Disposable transport timeout after commit' );
    }
    $response = wp_json_encode( array(
        'contract' => 'tzfd-booking/1', 'site' => 'ci-connected-site',
        'idempotency_key' => $key, 'status' => 'ok',
        'booking' => array( 'id' => $receipts[ $key ], 'status' => 'confirmed', 'version' => 1 ),
    ) );
    $time = (string) time();
    return array(
        'headers' => array(
            'x-tzfd-contract' => 'tzfd-booking/1', 'x-tzfd-timestamp' => $time, 'x-tzfd-nonce' => $nonce,
            'x-tzfd-signature' => 'sha256=' . hash_hmac( 'sha256', $time . '.' . $nonce . '.' . $response, $secret ),
        ),
        'body' => $response, 'response' => array( 'code' => 200, 'message' => 'OK' ),
        'cookies' => array(), 'filename' => null,
    );
}, 10, 3 );
