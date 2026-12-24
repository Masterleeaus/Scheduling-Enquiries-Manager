<?php
/**
 * Location admin and view screens (issue #362). Locations are registered here, once, and every staff grant must
 * then name one of them. Changes are limited to site administrators. Archiving is refused while a staff grant
 * still uses the location, so access is always revoked explicitly first.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-delegated-roles.php';
require_once __DIR__ . '/class-tzsem-location-registry.php';
require_once __DIR__ . '/class-tzsem-location-store.php';
require_once __DIR__ . '/class-tzsem-staff-access.php';

final class TZSEM_Location_Admin {

	const PAGE = 'tzsem-location-access';
	const CAP  = 'manage_options';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 135 );
		add_action( 'admin_post_tzsem_location_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_tzsem_location_status', array( __CLASS__, 'handle_status' ) );
	}

	public static function menu() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$parent = class_exists( 'TZSEM_Admin_Menu' ) ? TZSEM_Admin_Menu::PARENT : '';
		add_submenu_page( $parent, __( 'Location access & policies', 'titan-zero-scheduling-enquiries-manager' ), __( 'Location access & policies', 'titan-zero-scheduling-enquiries-manager' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function company() {
		return class_exists( 'TZSEM_Scoped_Store' ) ? (string) TZSEM_Scoped_Store::company_id() : '0';
	}

	private static function back( $code, $location = '' ) {
		$args = array( 'page' => self::PAGE, 'tzsem_location_notice' => sanitize_key( $code ) );
		if ( '' !== $location ) { $args['location'] = $location; }
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function text( $key ) {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checks the nonce first.
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() below checks the capability and the nonce first.
	private static function location_id() {
		return isset( $_POST['location_id'] ) && is_string( $_POST['location_id'] ) ? filter_var( wp_unslash( $_POST['location_id'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => TZSEM_Delegated_Roles::ID_PATTERN ) ) ) : false;
	}

	public static function handle_save() {
		self::guard( 'tzsem_location_save' );
		$company = self::company();
		if ( '0' === $company ) { self::back( 'no_business' ); }
		$mode = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? filter_var( wp_unslash( $_POST['mode'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A(?:create|update)\z/' ) ) ) : false;
		$id   = self::location_id();
		if ( false === $id ) { self::back( 'invalid_location_id' ); }
		$name = self::text( 'name' );
		$tz   = isset( $_POST['timezone'] ) && is_string( $_POST['timezone'] ) ? filter_var( wp_unslash( $_POST['timezone'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '~\A[A-Za-z]+(?:[/_+-][A-Za-z0-9_+-]+)*\z~' ) ) ) : false;
		if ( false === $tz ) { self::back( 'invalid_location_timezone' ); }
		// Only an omitted or deliberately empty/zero number clears the optional hours.
		$raw = ! isset( $_POST['weekly_hours'] ) ? '' : ( is_string( $_POST['weekly_hours'] ) ? filter_var( wp_unslash( $_POST['weekly_hours'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[0-9]{0,3}\z/' ) ) ) : false );
		if ( false === $raw ) { self::back( 'invalid_location_weekly_hours' ); }
		$hours = (int) $raw;
		if ( 'create' === $mode ) {
			$result = TZSEM_Location_Store::add( $company, get_current_user_id(), array( 'id' => $id, 'name' => $name, 'timezone' => $tz, 'status' => TZSEM_Location_Registry::STATUS_ACTIVE, 'weekly_hours' => $hours ), time() );
		} elseif ( 'update' === $mode ) {
			$result = TZSEM_Location_Store::update( $company, get_current_user_id(), $id, array( 'name' => $name, 'timezone' => $tz, 'weekly_hours' => $hours ), time() );
		} else {
			self::back( 'unknown_mode' );
		}
		self::back( $result['code'], $id );
	}

	public static function handle_status() {
		self::guard( 'tzsem_location_status' );
		$company = self::company();
		if ( '0' === $company ) { self::back( 'no_business' ); }
		$id     = self::location_id();
		if ( false === $id ) { self::back( 'invalid_location_id' ); }
		$action = isset( $_POST['status_action'] ) && is_string( $_POST['status_action'] ) ? filter_var( wp_unslash( $_POST['status_action'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A(?:archive|restore)\z/' ) ) ) : false;
		if ( ! in_array( $action, array( 'archive', 'restore' ), true ) ) { self::back( 'unknown_action', $id ); }
		if ( 'archive' === $action && self::grants_using( $company, $id ) > 0 ) { self::back( 'location_in_use', $id ); }
		$status = 'archive' === $action ? TZSEM_Location_Registry::STATUS_ARCHIVED : TZSEM_Location_Registry::STATUS_ACTIVE;
		$result = TZSEM_Location_Store::update( $company, get_current_user_id(), $id, array( 'status' => $status ), time() );
		self::back( $result['code'], $id );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'You do not have permission to change locations.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false;
		if ( 'POST' !== $method ) { wp_die( esc_html__( 'Submit the location form.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) ); }
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? filter_var( wp_unslash( $_POST['_wpnonce'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[A-Za-z0-9_-]{1,128}\z/' ) ) ) : false;
		if ( false === $nonce || ! wp_verify_nonce( $nonce, $action ) ) { wp_die( esc_html__( 'This location form expired.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
	}

	/** Number of stored staff grants that name this location. */
	private static function grants_using( $company, $location_id ) {
		$count = 0;
		foreach ( TZSEM_Staff_Access::grants( $company )['grants'] as $grant ) {
			if ( in_array( $location_id, $grant['location_ids'], true ) ) { $count++; }
		}
		return $count;
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$notice = isset( $_GET['tzsem_location_notice'] ) ? sanitize_key( wp_unslash( $_GET['tzsem_location_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$view   = isset( $_GET['location'] ) ? sanitize_text_field( wp_unslash( $_GET['location'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$company = self::company();
		echo '<div class="wrap tzsem-admin-page"><h1>' . esc_html__( 'Location access & policies', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
		echo '<p>' . esc_html__( 'Registered locations control staff access and location policies. Booking locations are managed separately in the resource catalogue.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		if ( current_user_can( 'tz_sem_access' ) ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=tzsem-locations' ) ) . '">' . esc_html__( 'Manage booking locations', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
		}
		if ( '' !== $notice ) { echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( str_replace( '_', ' ', $notice ) ) . '</p></div>'; }
		if ( '0' === $company ) {
			echo '<p>' . esc_html__( 'Set up your business first. Locations apply to one business at a time.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
			return;
		}
		$loaded = TZSEM_Location_Store::locations( $company );
		if ( $loaded['skipped'] > 0 ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( /* translators: %d: number of malformed stored locations. */ __( '%d stored location(s) are malformed and are not used. Recreate them.', 'titan-zero-scheduling-enquiries-manager' ), $loaded['skipped'] ) ) . '</p></div>';
		}
		$found = '' === $view ? null : TZSEM_Location_Registry::find( $loaded['locations'], $view );
		if ( '' !== $view && null === $found ) {
			echo '<p>' . esc_html__( 'That location is not registered.', 'titan-zero-scheduling-enquiries-manager' ) . ' <a href="' . esc_url( self::list_url() ) . '">' . esc_html__( 'Back to locations', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p></div>';
			return;
		}
		if ( null !== $found ) {
			self::render_view( $company, $found );
		} else {
			self::render_list( $loaded['locations'] );
			if ( class_exists( 'TZSEM_Location_Policy_Admin' ) ) { TZSEM_Location_Policy_Admin::render_section( $company ); }
		}
		echo '</div>';
	}

	private static function list_url() {
		return add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) );
	}

	private static function render_list( $locations ) {
		echo '<h2>' . esc_html__( 'Registered locations', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		if ( empty( $locations ) ) {
			echo '<p>' . esc_html__( 'No locations are registered yet. Staff access can only be granted at a registered location.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'ID', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Time zone', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Status', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			foreach ( $locations as $item ) {
				$link = add_query_arg( array( 'page' => self::PAGE, 'location' => $item['id'] ), admin_url( 'admin.php' ) );
				echo '<tr><td><a href="' . esc_url( $link ) . '">' . esc_html( $item['name'] ) . '</a></td><td>' . esc_html( $item['id'] ) . '</td><td>' . esc_html( $item['timezone'] ) . '</td><td>' . esc_html( $item['status'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<h2>' . esc_html__( 'Add a location', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		self::render_form( 'create', null );
	}

	private static function render_view( $company, $location ) {
		$id = $location['id'];
		echo '<p><a href="' . esc_url( self::list_url() ) . '">&larr; ' . esc_html__( 'All locations', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
		echo '<h2>' . esc_html( $location['name'] ) . '</h2>';
		echo '<table class="widefat striped"><tbody>';
		echo '<tr><th>' . esc_html__( 'ID', 'titan-zero-scheduling-enquiries-manager' ) . '</th><td>' . esc_html( $id ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Time zone', 'titan-zero-scheduling-enquiries-manager' ) . '</th><td>' . esc_html( $location['timezone'] ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Status', 'titan-zero-scheduling-enquiries-manager' ) . '</th><td>' . esc_html( $location['status'] ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Bookable hours per week', 'titan-zero-scheduling-enquiries-manager' ) . '</th><td>' . esc_html( empty( $location['weekly_hours'] ) ? __( 'Not set', 'titan-zero-scheduling-enquiries-manager' ) : (string) $location['weekly_hours'] ) . '</td></tr>';
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Staff access at this location', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		$here = array();
		foreach ( TZSEM_Staff_Access::grants( $company )['grants'] as $grant ) {
			if ( in_array( $id, $grant['location_ids'], true ) ) { $here[] = $grant; }
		}
		if ( empty( $here ) ) {
			echo '<p>' . esc_html__( 'No staff access is granted at this location.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'User ID', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Role', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Staff ID', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			foreach ( $here as $grant ) {
				echo '<tr><td>' . esc_html( (string) $grant['user_id'] ) . '</td><td>' . esc_html( $grant['role'] ) . '</td><td>' . esc_html( (string) ( $grant['staff_id'] ?? '' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Edit location', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		self::render_form( 'update', $location );

		echo '<h2>' . esc_html__( 'Status', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		$next   = TZSEM_Location_Registry::STATUS_ACTIVE === $location['status'] ? 'archive' : 'restore';
		$label  = 'archive' === $next ? __( 'Archive location', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Restore location', 'titan-zero-scheduling-enquiries-manager' );
		echo '<p>' . esc_html__( 'Archiving keeps the record and its history. It is refused while staff access still uses this location; revoke that access first.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tzsem_location_status', '_wpnonce' );
		echo '<input type="hidden" name="action" value="tzsem_location_status"><input type="hidden" name="location_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="status_action" value="' . esc_attr( $next ) . '">';
		echo '<p><button class="button" type="submit">' . esc_html( $label ) . '</button></p></form>';

		echo '<h2>' . esc_html__( 'Operation log for this location', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		$rows = array_values( array_filter( TZSEM_Location_Store::log( $company ), function ( $row ) use ( $id ) {
			return isset( $row['location_id'] ) && $row['location_id'] === $id;
		} ) );
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No changes recorded for this location yet.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time (UTC)', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Actor', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Action', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Fields', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $rows, 0, 50 ) as $row ) {
				echo '<tr><td>' . esc_html( gmdate( 'Y-m-d H:i:s', (int) $row['at'] ) ) . '</td><td>' . esc_html( (string) $row['actor_id'] ) . '</td><td>' . esc_html( $row['action'] ) . '</td><td>' . esc_html( implode( ', ', (array) $row['fields'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/** Create form (no location) or edit form (location is fixed; name, time zone and weekly hours change). */
	private static function render_form( $mode, $location ) {
		$is_new = null === $location;
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tzsem_location_save', '_wpnonce' );
		echo '<input type="hidden" name="action" value="tzsem_location_save"><input type="hidden" name="mode" value="' . esc_attr( $mode ) . '">';
		if ( $is_new ) {
			echo '<p><label>' . esc_html__( 'Location ID (letters, digits, - and _; fixed after saving)', 'titan-zero-scheduling-enquiries-manager' ) . ' <input type="text" name="location_id" class="regular-text" maxlength="64" required></label></p>';
		} else {
			echo '<input type="hidden" name="location_id" value="' . esc_attr( $location['id'] ) . '">';
		}
		echo '<p><label>' . esc_html__( 'Name', 'titan-zero-scheduling-enquiries-manager' ) . ' <input type="text" name="name" class="regular-text" maxlength="120" required value="' . esc_attr( $is_new ? '' : $location['name'] ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'Time zone', 'titan-zero-scheduling-enquiries-manager' ) . ' <select name="timezone">' . wp_timezone_choice( $is_new ? 'UTC' : $location['timezone'] ) . '</select></label></p>';
		echo '<p><label>' . esc_html__( 'Bookable hours per week (optional, used for the utilisation rate in the booking report)', 'titan-zero-scheduling-enquiries-manager' ) . ' <input type="number" name="weekly_hours" min="0" max="' . esc_attr( (string) TZSEM_Location_Registry::MAX_WEEKLY_HOURS ) . '" step="1" value="' . esc_attr( $is_new || empty( $location['weekly_hours'] ) ? '' : (string) $location['weekly_hours'] ) . '"></label></p>';
		echo '<p><button class="button button-primary" type="submit">' . esc_html( $is_new ? __( 'Add location', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Save changes', 'titan-zero-scheduling-enquiries-manager' ) ) . '</button></p></form>';
	}
}
