<?php
/**
 * Get-started screen (issue #15): the first-run checklist, optional progress recording with consent, and a plain
 * description of the optional hosted services. No notices on other screens, no registration, no countdowns.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-setup-checklist.php';

final class TZSEM_Setup_Page {

	const PAGE = 'tzsem-get-started';
	const CAP  = 'manage_options';

	public static function register() {
		// Priority 15: the top-level Scheduling & Enquiries Manager menu is added at priority 11 (class-tzsem-admin-menu.php). Registering this
		// submenu earlier gives it a hook name the parent never matches, so admin.php?page=tzsem-get-started returns 403.
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 15 );
		add_action( 'admin_post_tzsem_setup_manual', array( __CLASS__, 'handle_manual' ) );
		add_action( 'admin_post_tzsem_setup_consent', array( __CLASS__, 'handle_consent' ) );
		add_action( 'admin_post_tzsem_setup_discovery', array( __CLASS__, 'handle_discovery' ) );
	}

	public static function menu() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$parent = class_exists( 'TZSEM_Admin_Menu' ) ? TZSEM_Admin_Menu::PARENT : '';
		add_submenu_page( $parent, __( 'Get started', 'titan-zero-scheduling-enquiries-manager' ), __( 'Get started', 'titan-zero-scheduling-enquiries-manager' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** True while the Get started screen is the request's page. The admin notice renderers stay quiet here (issue #366). */
	public static function is_current_screen() {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		return self::PAGE === $page;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'You do not have permission to change setup settings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( $action, '_wpnonce' );
	}

	private static function back( $code ) {
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'tzsem_setup_notice' => sanitize_key( $code ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Result code => message shown after a save on this screen (issue #558). The codes are the ones back() sends.
	 *
	 * @return array
	 */
	public static function notice_messages() {
		return array(
			'saved'            => __( 'Your marked steps are saved.', 'titan-zero-scheduling-enquiries-manager' ),
			'progress_on'      => __( 'Progress records are on. Steps are recorded on this site only.', 'titan-zero-scheduling-enquiries-manager' ),
			'progress_off'     => __( 'Progress records are off. Nothing new is recorded.', 'titan-zero-scheduling-enquiries-manager' ),
			'progress_cleared' => __( 'Progress records are cleared.', 'titan-zero-scheduling-enquiries-manager' ),
			'discovery_on'     => __( 'Links to optional services are on.', 'titan-zero-scheduling-enquiries-manager' ),
			'discovery_off'    => __( 'Links to optional services are off.', 'titan-zero-scheduling-enquiries-manager' ),
			'bad_request'      => __( 'Nothing was changed. The request was not recognised, so reload this page and try again.', 'titan-zero-scheduling-enquiries-manager' ),
		);
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() checks the capability and the nonce first.
	public static function handle_manual() {
		self::guard( 'tzsem_setup_manual' );
		$known = array_keys( TZSEM_Setup_Checklist::steps() );
		$ticked = isset( $_POST['manual'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['manual'] ) ) : array();
		$manual = array();
		foreach ( $known as $key ) {
			if ( 'self' === TZSEM_Setup_Checklist::steps()[ $key ]['source'] ) { $manual[ $key ] = in_array( $key, $ticked, true ); }
		}
		update_option( TZSEM_Setup_Checklist::MANUAL_OPTION, $manual, false );
		self::back( 'saved' );
	}

	public static function handle_consent() {
		self::guard( 'tzsem_setup_consent' );
		$action = isset( $_POST['progress'] ) ? sanitize_key( wp_unslash( $_POST['progress'] ) ) : '';
		if ( 'on' === $action ) {
			update_option( TZSEM_Setup_Checklist::CONSENT_OPTION, true, false );
			self::back( 'progress_on' );
		}
		if ( 'off' === $action ) {
			update_option( TZSEM_Setup_Checklist::CONSENT_OPTION, false, false );
			self::back( 'progress_off' );
		}
		if ( 'clear' === $action ) {
			delete_option( TZSEM_Setup_Checklist::PROGRESS_OPTION );
			self::back( 'progress_cleared' );
		}
		self::back( 'bad_request' );
	}

	public static function handle_discovery() {
		self::guard( 'tzsem_setup_discovery' );
		$action = isset( $_POST['discovery'] ) ? sanitize_key( wp_unslash( $_POST['discovery'] ) ) : '';
		if ( 'on' === $action ) {
			update_option( TZSEM_Setup_Checklist::DISCOVERY_OPTION, true, false );
			self::back( 'discovery_on' );
		}
		if ( 'off' === $action ) {
			update_option( TZSEM_Setup_Checklist::DISCOVERY_OPTION, false, false );
			self::back( 'discovery_off' );
		}
		self::back( 'bad_request' );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$notice = isset( $_GET['tzsem_setup_notice'] ) ? sanitize_key( wp_unslash( $_GET['tzsem_setup_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$manual = get_option( TZSEM_Setup_Checklist::MANUAL_OPTION, array() );
		$detected = TZSEM_Setup_Checklist::facts();
		$state    = TZSEM_Setup_Checklist::evaluate( $detected, is_array( $manual ) ? $manual : array() );
		$consent = TZSEM_Setup_Checklist::stored_opt_in( get_option( TZSEM_Setup_Checklist::CONSENT_OPTION, false ) );
		$record  = get_option( TZSEM_Setup_Checklist::PROGRESS_OPTION, array() );
		$record  = TZSEM_Setup_Checklist::record( $consent, is_array( $record ) ? $record : array(), $state['steps'], time() );
		if ( $consent ) { update_option( TZSEM_Setup_Checklist::PROGRESS_OPTION, $record, false ); }

		echo '<div class="wrap"><h1>' . esc_html__( 'Get started', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
		// Issue #558: show a readable message for each result code, never the raw code. Unknown codes show nothing.
		$messages = self::notice_messages();
		if ( isset( $messages[ $notice ] ) ) {
			$class = 'bad_request' === $notice ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible" role="status"><p>' . esc_html( $messages[ $notice ] ) . '</p></div>';
		}

		echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=quick' ) ) . '">' . esc_html__( 'Start or resume smart setup', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
		echo '<h2>' . esc_html__( 'Setup checklist', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<p>' . esc_html( sprintf(
			/* translators: 1: steps done, 2: total steps. */
			__( '%1$d of %2$d steps done.', 'titan-zero-scheduling-enquiries-manager' ),
			$state['done_count'], $state['total']
		) ) . '</p>';
		// Issue #558: configured, published and tested are shown apart, so saved settings never read as ready to take bookings.
		foreach ( TZSEM_Setup_Checklist::by_stage( $state['steps'] ) as $stage => $group ) {
			if ( 0 === $group['total'] ) { continue; }
			echo '<h3 class="tzsem-setup-stage tzsem-setup-stage-' . esc_attr( $stage ) . '">' . esc_html( sprintf(
				/* translators: 1: stage name (Configured, Published or Tested), 2: steps done in the stage, 3: steps in the stage. */
				__( '%1$s: %2$d of %3$d', 'titan-zero-scheduling-enquiries-manager' ),
				$group['label'], $group['done'], $group['total']
			) ) . '</h3>';
			echo '<ol>';
			foreach ( $group['steps'] as $key => $step ) {
				$status = $step['done'] ? __( 'Done', 'titan-zero-scheduling-enquiries-manager' ) : __( 'To do', 'titan-zero-scheduling-enquiries-manager' );
				$source = 'self' === $step['source'] ? ' (' . __( 'you mark this', 'titan-zero-scheduling-enquiries-manager' ) . ')' : '';
				if ( ! empty( $step['detect'] ) ) {
					// Issue #558: say when the plugin found the step itself, so the owner knows no manual mark is needed.
					$source = ! empty( $detected[ $key ] ) ? ' (' . __( 'found automatically', 'titan-zero-scheduling-enquiries-manager' ) . ')' : ' (' . __( 'found automatically, or you mark this', 'titan-zero-scheduling-enquiries-manager' ) . ')';
				}
				echo '<li><strong>' . esc_html( $step['label'] ) . '</strong>: ' . esc_html( $status ) . esc_html( $source ) . '<br><span class="description">' . esc_html( $step['hint'] ) . '</span></li>';
			}
			echo '</ol>';
		}

		// AI-guided setup (issue #450): the setup wizard's review step holds the AI-guided suggestions. The wizard is a
		// hidden admin page, so this screen is the link that reaches it. Opening it changes nothing by itself.
		// Issue #558: Smart setup is the setup path; the detailed steps are optional extras. Their last step lists setup
		// suggestions checked on this site (issue #450), and nothing is sent anywhere.
		echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=1' ) ) . '">' . esc_html__( 'Add more business details (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '</a> <span class="description">' . esc_html__( 'Trade questions, example prices, policies and missed-call text-back. The last step, Review and finish, lists setup suggestions checked on this site. You confirm each one before anything is saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</span></p>';

		echo '<h3>' . esc_html__( 'Mark the steps you have done yourself', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tzsem_setup_manual', '_wpnonce' );
		echo '<input type="hidden" name="action" value="tzsem_setup_manual">';
		foreach ( TZSEM_Setup_Checklist::steps() as $key => $step ) {
			if ( 'self' !== $step['source'] ) { continue; }
			echo '<p><label><input type="checkbox" name="manual[]" value="' . esc_attr( $key ) . '"' . checked( ! empty( $manual[ $key ] ), true, false ) . '> ' . esc_html( $step['label'] ) . '</label></p>';
		}
		echo '<p><button class="button" type="submit">' . esc_html__( 'Save', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';

		echo '<h2>' . esc_html__( 'Setup progress records', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<p>' . esc_html__( 'If you turn this on, the plugin keeps the date each step was first seen done, on this site only. Nothing is sent anywhere. You can turn it off at any time, and clear the records.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		echo '<p>' . esc_html( $consent ? __( 'Progress records are on.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Progress records are off. Nothing is recorded.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( 'tzsem_setup_consent', '_wpnonce' );
		echo '<input type="hidden" name="action" value="tzsem_setup_consent"><input type="hidden" name="progress" value="' . esc_attr( $consent ? 'off' : 'on' ) . '">';
		echo '<button class="button" type="submit">' . esc_html( $consent ? __( 'Turn progress records off', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Turn progress records on', 'titan-zero-scheduling-enquiries-manager' ) ) . '</button></form>';
		if ( ! empty( $record ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block">';
			wp_nonce_field( 'tzsem_setup_consent', '_wpnonce' );
			echo '<input type="hidden" name="action" value="tzsem_setup_consent"><input type="hidden" name="progress" value="clear">';
			echo '<button class="button" type="submit">' . esc_html__( 'Clear the records', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
		}

		// Shown only when a progress record exists (issue #367, T3): no record, no measures.
		$measures = TZSEM_Setup_Checklist::measures( $record, $consent );
		if ( $measures['measured'] && ! empty( $record ) ) {
			echo '<h3>' . esc_html__( 'Setup measures for this site', 'titan-zero-scheduling-enquiries-manager' ) . '</h3><ul>';
			echo '<li>' . esc_html( sprintf(
				/* translators: 1: completion percentage, 2: steps recorded, 3: total steps. */
				__( 'Setup completion: %1$d%% (%2$d of %3$d steps recorded).', 'titan-zero-scheduling-enquiries-manager' ),
				$measures['completion_percent'], $measures['steps_done'], $measures['total']
			) ) . '</li>';
			if ( null !== $measures['first_booking_at'] ) {
				echo '<li>' . esc_html( sprintf(
					/* translators: %s: date and time of the first booking seen. */
					__( 'First booked job seen: %s.', 'titan-zero-scheduling-enquiries-manager' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $measures['first_booking_at'] )
				) ) . '</li>';
			} else {
				echo '<li>' . esc_html__( 'First booked job seen: none yet.', 'titan-zero-scheduling-enquiries-manager' ) . '</li>';
			}
			echo '<li>' . esc_html( $measures['converted'] ? __( 'Setup to first booking: reached.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Setup to first booking: not yet reached.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</li>';
			echo '</ul>';
		}

		echo '<h2>' . esc_html__( 'Optional hosted services', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<p>' . esc_html__( 'Booking, the calendar, customer records, reports, exports and staff access all work with this plugin alone. Nothing here is needed to take bookings.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		echo '<ul>';
		// Issue #558: name the screen that exists; the old copy pointed to an Integrations tab that is not in the plugin.
		// No link here: links to optional services stay off until the administrator opts in (issue #366).
		echo '<li><strong>' . esc_html__( 'Titan Zero AI Assistant (hosted, paid).', 'titan-zero-scheduling-enquiries-manager' ) . '</strong> '
			. esc_html__( 'Answers customer questions from the business details you publish. It stays off until you connect it and record consent on the Intelligence screen. Without it, the plugin answers from its own rules.', 'titan-zero-scheduling-enquiries-manager' ) . '</li>';
		echo '<li><strong>' . esc_html__( 'Titan Zero AI Agent Team (hosted, paid).', 'titan-zero-scheduling-enquiries-manager' ) . '</strong> '
			. esc_html__( 'Acts only through the tools you grant on the Agent permissions screen. Each action it tries is recorded in a receipt you can read there.', 'titan-zero-scheduling-enquiries-manager' ) . '</li>';
		echo '</ul>';

		// Discovery links: off by default, shown only after the administrator opts in and the plugin is in use.
		$opt_in = TZSEM_Setup_Checklist::stored_opt_in( get_option( TZSEM_Setup_Checklist::DISCOVERY_OPTION, false ) );
		if ( TZSEM_Setup_Checklist::discovery_visible( $opt_in, $detected ) ) {
			echo '<h3>' . esc_html__( 'Links to optional services', 'titan-zero-scheduling-enquiries-manager' ) . '</h3><ul>';
			foreach ( TZSEM_Setup_Checklist::discovery_links() as $link ) {
				echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=' . $link['page'] ) ) . '">' . esc_html( $link['label'] ) . '</a><br><span class="description">' . esc_html( $link['hint'] ) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '<p class="description">' . esc_html( $opt_in
			? __( 'Links to optional services are on for this site.', 'titan-zero-scheduling-enquiries-manager' )
			: __( 'Links to optional services are off. Turn them on to see them here once you start using the plugin. No registration is needed.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tzsem_setup_discovery', '_wpnonce' );
		echo '<input type="hidden" name="action" value="tzsem_setup_discovery"><input type="hidden" name="discovery" value="' . esc_attr( $opt_in ? 'off' : 'on' ) . '">';
		echo '<button class="button" type="submit">' . esc_html( $opt_in ? __( 'Hide links to optional services', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Show links to optional services', 'titan-zero-scheduling-enquiries-manager' ) ) . '</button></form>';
		echo '</div>';
	}
}
