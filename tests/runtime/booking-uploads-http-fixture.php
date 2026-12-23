<?php
/**
 * CI-only must-use fixture for tests/runtime/booking-uploads-http-tests.sh (issue #581). Copied into mu-plugins for
 * one run and removed afterwards. It receives a real multipart HTTP upload and passes it through the plugin's own
 * check and staging code, so the staging move runs through wp_handle_upload() with a genuine uploaded file, then it
 * reports what happened as JSON and discards the staged file. The token below is replaced by the script per run.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function tzsem_ci_upload_probe() {
	$token = isset( $_GET['probe'] ) ? sanitize_text_field( wp_unslash( $_GET['probe'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CI fixture, per-run token.
	if ( ! hash_equals( 'TZSEM_CI_PROBE_TOKEN', $token ) || ! class_exists( 'TZSEM_Booking_Uploads' ) ) {
		wp_send_json( array( 'ready' => false ), 403 );
	}
	// This disposable fixture owns only a newly created store. Never point an existing
	// site option at a different temporary root or clear an unknown storage key.
	if ( '' !== get_option( TZSEM_Booking_Uploads::DIR_OPTION, '' ) || '' !== get_option( TZSEM_Booking_Uploads::KEY_OPTION, '' ) ) {
		wp_send_json( array( 'ready' => false, 'storage_precondition' => false ), 409 );
	}
	define( 'TZSEM_PRIVATE_UPLOAD_ROOT', 'TZSEM_CI_PRIVATE_ROOT' );
	$file = isset( $_FILES['photo'] ) && is_array( $_FILES['photo'] ) ? $_FILES['photo'] : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- CI fixture; checked below.
	$file += array( 'name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0 );
	$out   = array( 'ready' => true, 'php_upload' => '' !== $file['tmp_name'] && is_uploaded_file( $file['tmp_name'] ) );
	$check = TZSEM_Booking_Uploads::check( $file, 'is_uploaded_file', array( 'TZSEM_Booking_Uploads', 'detect_mime' ) );
	$out['checked'] = ! empty( $check['ok'] );
	$out['code']    = isset( $check['code'] ) ? (string) $check['code'] : '';
	if ( $out['checked'] ) {
		$pending = array( 'fieldname7' => array( array( 'name' => $check['name'], 'mime' => $check['mime'], 'ext' => $check['ext'], 'tmp_name' => $file['tmp_name'], 'size' => (int) $file['size'] ) ) );
		$staged  = TZSEM_Booking_Uploads::stage( $pending );
		$out['staged'] = is_array( $staged ) && ! empty( $staged['token'] );
		if ( $out['staged'] ) {
			$base = TZSEM_Booking_Uploads::base_dir( false );
			$ref  = $staged['refs']['fieldname7'][0];
			$path = $base . '/staging/' . $staged['token'] . '/' . $ref['id'] . TZSEM_Booking_Uploads::FILE_SUFFIX;
			$uploads = wp_upload_dir( null, false );
			$out['in_private_folder'] = is_file( $path ) && 0 === strpos( wp_normalize_path( $path ), wp_normalize_path( $base ) . '/staging/' );
			$out['sha256']            = is_file( $path ) ? hash_file( 'sha256', $path ) : '';
			$out['ref_sha256']        = (string) $ref['sha256'];
			$out['temp_moved']        = ! file_exists( $file['tmp_name'] );
			$out['public_copies']     = count( (array) glob( rtrim( (string) $uploads['basedir'], '/' ) . '/{,*/,*/*/}' . $ref['id'] . '*', GLOB_BRACE ) );
			TZSEM_Booking_Uploads::discard( $staged['token'] );
			$out['discarded'] = ! file_exists( $path );
			$name = get_option( TZSEM_Booking_Uploads::DIR_OPTION, '' );
			$out['store_erased'] = $out['discarded'] && $base === realpath( TZSEM_PRIVATE_UPLOAD_ROOT ) . '/' . $name
				&& 1 === preg_match( '/^tzsem-private-[a-z0-9]{24}$/D', $name )
				&& TZSEM_Booking_Uploads::delete_all() && ! file_exists( $base );
			if ( $out['store_erased'] && $name === get_option( TZSEM_Booking_Uploads::DIR_OPTION, '' ) ) {
				delete_option( TZSEM_Booking_Uploads::DIR_OPTION );
				delete_option( TZSEM_Booking_Uploads::KEY_OPTION );
			}
			$out['fixture_options_cleared'] = '' === get_option( TZSEM_Booking_Uploads::DIR_OPTION, '' ) && '' === get_option( TZSEM_Booking_Uploads::KEY_OPTION, '' );
		}
	}
	wp_send_json( $out );
}
add_action( 'admin_post_nopriv_tzsem_ci_upload_probe', 'tzsem_ci_upload_probe' );
add_action( 'admin_post_tzsem_ci_upload_probe', 'tzsem_ci_upload_probe' );
