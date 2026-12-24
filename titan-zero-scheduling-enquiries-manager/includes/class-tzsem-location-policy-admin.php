<?php
/**
 * Admin caller for the bulk enable and disable of location policy rules (issue #363, T2).
 *
 * Wiring: an admin-post handler, shown as a section of the Locations screen. Writes need the manage_options
 * capability (the same gate as the Locations screen) and a nonce for this action. The company comes from the
 * request's tenant scope, never from the form. No REST route is added: that would be a new public write surface
 * and is left for an owner decision.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-location-policy.php';
require_once __DIR__ . '/class-tzsem-location-policy-store.php';

final class TZSEM_Location_Policy_Admin {

	const ACTION = 'tzsem_policy_bulk';
	const CAP    = 'manage_options';
	const MAX    = 100;

	public static function register() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_bulk' ) );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() below checks the capability and the nonce first.
	public static function handle_bulk() {
		self::guard();
		$company = self::company();
		if ( '0' === $company ) { self::back( 'no_business' ); }
		$mode = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? filter_var( wp_unslash( $_POST['mode'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A(?:enable|disable)\z/' ) ) ) : '';
		if ( ! in_array( $mode, array( 'enable', 'disable' ), true ) ) { self::back( 'unknown_mode' ); }
		// Preserve exact IDs for validation; never sanitize invalid values into
		// another valid ID or silently drop a malformed value from a bulk request.
		$ids = isset( $_POST['rule_ids'] ) && is_array( $_POST['rule_ids'] ) ? wp_unslash( $_POST['rule_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kept exact on purpose: each id must be a string and the store refuses any id it does not hold, instead of sanitizing a bad value into another id.
		if ( count( $ids ) > self::MAX || array_values( $ids ) !== $ids ) { self::back( 'policy_refused_bulk_size_out_of_range' ); }
		foreach ( $ids as $id ) { if ( ! is_string( $id ) ) { self::back( 'policy_refused_invalid_bulk_rule_id' ); } }
		$result = TZSEM_Location_Policy_Store::bulk_set_enabled( $company, get_current_user_id(), $ids, 'enable' === $mode, time() );
		self::back( $result['ok'] ? 'policy_' . $result['code'] : 'policy_refused_' . $result['code'] );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	private static function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to change location policy.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false ) ) {
			wp_die( esc_html__( 'Submit the location policy form.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
		}
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html__( 'This location policy form expired.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
	}

	private static function company() {
		return class_exists( 'TZSEM_Scoped_Store' ) ? (string) TZSEM_Scoped_Store::company_id() : '0';
	}

	private static function back( $code ) {
		$args = array( 'page' => 'tzsem-location-access', 'tzsem_location_notice' => sanitize_key( $code ) );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Checklist of stored rules with bulk enable and disable buttons. Caller checks the capability. */
	public static function render_section( $company ) {
		echo '<h2>' . esc_html__( 'Location policy rules', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		$valid   = array();
		$skipped = 0;
		foreach ( TZSEM_Location_Policy_Store::rules( $company ) as $raw ) {
			try {
				$valid[] = TZSEM_Location_Policy::validate_rule( $raw );
			} catch ( InvalidArgumentException $e ) {
				$skipped++;
			}
		}
		if ( $skipped > 0 ) {
			echo '<p>' . esc_html( sprintf( /* translators: %d: number of malformed stored rules. */ __( '%d stored policy rule(s) are malformed and cannot be changed here.', 'titan-zero-scheduling-enquiries-manager' ), $skipped ) ) . '</p>';
		}
		if ( empty( $valid ) ) {
			echo '<p>' . esc_html__( 'No location policy rules are stored.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION, '_wpnonce' );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Select', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Rule ID', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Location', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Action', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Enabled', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
		foreach ( $valid as $rule ) {
			echo '<tr><td><input type="checkbox" name="rule_ids[]" value="' . esc_attr( $rule['id'] ) . '" id="rule-' . esc_attr( $rule['id'] ) . '"></td>';
			echo '<td><label for="rule-' . esc_attr( $rule['id'] ) . '">' . esc_html( $rule['id'] ) . '</label></td>';
			echo '<td>' . esc_html( (string) $rule['location_id'] ) . '</td><td>' . esc_html( $rule['action'] ) . '</td>';
			echo '<td>' . esc_html( $rule['enabled'] ? __( 'Yes', 'titan-zero-scheduling-enquiries-manager' ) : __( 'No', 'titan-zero-scheduling-enquiries-manager' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button class="button" type="submit" name="mode" value="enable">' . esc_html__( 'Enable selected', 'titan-zero-scheduling-enquiries-manager' ) . '</button> ';
		echo '<button class="button" type="submit" name="mode" value="disable">' . esc_html__( 'Disable selected', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p>';
		echo '</form>';
	}
}
