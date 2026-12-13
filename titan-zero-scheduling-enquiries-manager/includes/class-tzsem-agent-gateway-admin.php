<?php
/**
 * Admin screen for the agent gateway (issue #14): which tools the hosted agent may use, pause, resume and
 * emergency stop, and the read-only action receipt viewer. Every change is capability and nonce checked.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-agent-tool-permissions.php';
require_once __DIR__ . '/class-tzsem-agent-gateway.php';

final class TZSEM_Agent_Gateway_Admin {

	const PAGE = 'tzsem-agent-receipts';
	const CAP  = 'manage_options';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 135 );
		add_action( 'admin_post_tzsem_agent_state', array( __CLASS__, 'handle_state' ) );
		add_action( 'admin_post_tzsem_agent_grant', array( __CLASS__, 'handle_grant' ) );
		add_action( 'admin_post_tzsem_agent_approval', array( __CLASS__, 'handle_approval' ) );
	}

	public static function menu() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$parent = class_exists( 'TZSEM_Admin_Menu' ) ? TZSEM_Admin_Menu::PARENT : '';
		add_submenu_page( $parent, __( 'Agent permissions and receipts', 'titan-zero-scheduling-enquiries-manager' ), __( 'Agent permissions', 'titan-zero-scheduling-enquiries-manager' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** Company this screen manages. Zero means no business is set up yet. */
	private static function company() {
		return class_exists( 'TZSEM_Scoped_Store' ) ? (string) TZSEM_Scoped_Store::company_id() : '0';
	}

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'You do not have permission to change agent permissions.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( $action, '_wpnonce' );
	}

	private static function back( $code ) {
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'tzsem_agent_notice' => sanitize_key( $code ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() checks the capability and check_admin_referer() first.
	public static function handle_state() {
		self::guard( 'tzsem_agent_state' );
		$state = isset( $_POST['state'] ) ? sanitize_key( wp_unslash( $_POST['state'] ) ) : '';
		if ( ! in_array( $state, array( 'active', 'paused', 'stopped' ), true ) ) { self::back( 'bad_state' ); }
		try {
			TZSEM_Agent_Gateway::set_state( new TZSEM_Agent_Gateway_Option_Store(), self::company(), $state );
		} catch ( InvalidArgumentException $e ) {
			self::back( 'no_grant' );
		}
		self::back( 'state_' . $state );
	}

	public static function handle_grant() {
		self::guard( 'tzsem_agent_grant' );
		$store   = new TZSEM_Agent_Gateway_Option_Store();
		$company = self::company();
		$current = $store->get_grant( $company );
		$tools   = isset( $_POST['tools'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['tools'] ) ) : array();
		$tools   = array_values( array_intersect( $tools, array_keys( TZSEM_Agent_Tool_Permissions::catalogue() ) ) );
		$grant   = array(
			'company_id'   => $company,
			'agent_id'     => is_array( $current ) && isset( $current['agent_id'] ) ? (string) $current['agent_id'] : 'scheduling-enquiries-agent',
			'state'        => is_array( $current ) && isset( $current['state'] ) ? (string) $current['state'] : 'active',
			'dry_run'      => ! empty( $_POST['dry_run'] ),
			'version'      => is_array( $current ) && isset( $current['version'] ) ? (int) $current['version'] : 1,
			'expires_at'   => null,
			'tools'        => $tools,
			'auto_approve' => array(),
			'max_per_hour' => array(),
		);
		try {
			TZSEM_Agent_Gateway::save_grant( $store, $grant );
		} catch ( InvalidArgumentException $e ) {
			self::back( 'grant_invalid' );
		}
		self::back( 'grant_saved' );
	}

	/** Approve or reject one call that is waiting. The decision is made here, by a person, never by the agent. */
	public static function handle_approval() {
		self::guard( 'tzsem_agent_approval' );
		$id      = isset( $_POST['approval_id'] ) ? sanitize_text_field( wp_unslash( $_POST['approval_id'] ) ) : '';
		$verdict = isset( $_POST['verdict'] ) ? sanitize_key( wp_unslash( $_POST['verdict'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || ! in_array( $verdict, array( 'approve', 'reject' ), true ) ) { self::back( 'approval_bad_request' ); }
		$company = self::company();
		if ( '0' === $company ) { self::back( 'approval_no_business' ); }
		$result = TZSEM_Agent_Gateway::resolve_approval(
			new TZSEM_Agent_Gateway_Option_Store(),
			TZSEM_Agent_Gateway_Option_Store::secret(),
			$company,
			$id,
			$verdict,
			time(),
			get_current_user_id()
		);
		self::back( 'approval_' . $result['reason'] );
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing

	/** Calls waiting for a decision. Approve runs the call once if it is still allowed. Reject records a denial. */
	private static function render_approval_queue( $store, $company ) {
		$pending = TZSEM_Agent_Gateway::pending_approvals( $store, $company, time() );
		echo '<h2>' . esc_html__( 'Waiting for your approval', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		if ( array() === $pending ) {
			echo '<p>' . esc_html__( 'Nothing is waiting.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Approving runs the call once, and only if the agent is still allowed to make it now. Unanswered requests expire after two hours.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		foreach ( $pending as $entry ) {
			echo '<div style="border:1px solid #c3c4c7;padding:12px;margin-bottom:12px;max-width:52em">';
			echo '<p><strong>' . esc_html( (string) $entry['tool'] ) . '</strong> &middot; '
				. esc_html__( 'agent', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . esc_html( (string) $entry['agent_id'] ) . '</p>';
			echo '<p>' . esc_html__( 'Asked', 'titan-zero-scheduling-enquiries-manager' ) . ': '
				. esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['requested_at'] ) )
				. ' &middot; ' . esc_html__( 'Expires', 'titan-zero-scheduling-enquiries-manager' ) . ': '
				. esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['expires_at'] ) ) . '</p>';
			if ( is_array( $entry['args'] ) && array() !== $entry['args'] ) {
				echo '<ul>';
				foreach ( $entry['args'] as $name => $value ) {
					if ( is_scalar( $value ) ) {
						echo '<li>' . esc_html( (string) $name ) . ': ' . esc_html( (string) $value ) . '</li>';
					}
				}
				echo '</ul>';
			}
			foreach ( array( 'approve' => __( 'Approve', 'titan-zero-scheduling-enquiries-manager' ), 'reject' => __( 'Reject', 'titan-zero-scheduling-enquiries-manager' ) ) as $verdict => $label ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
				wp_nonce_field( 'tzsem_agent_approval', '_wpnonce' );
				echo '<input type="hidden" name="action" value="tzsem_agent_approval">'
					. '<input type="hidden" name="approval_id" value="' . esc_attr( (string) $entry['approval_id'] ) . '">'
					. '<input type="hidden" name="verdict" value="' . esc_attr( $verdict ) . '">';
				echo '<button class="button ' . ( 'approve' === $verdict ? 'button-primary' : 'button-secondary' ) . '" type="submit">' . esc_html( $label ) . '</button></form>';
			}
			echo '</div>';
		}
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$store   = new TZSEM_Agent_Gateway_Option_Store();
		$company = self::company();
		$notice  = isset( $_GET['tzsem_agent_notice'] ) ? sanitize_key( wp_unslash( $_GET['tzsem_agent_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$grant   = '0' === $company ? null : $store->get_grant( $company );
		$tool    = isset( $_GET['tool'] ) ? sanitize_key( wp_unslash( $_GET['tool'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$outcome = isset( $_GET['outcome'] ) ? sanitize_key( wp_unslash( $_GET['outcome'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$filters = array_filter( array( 'tool' => $tool ?: null, 'outcome' => $outcome ?: null ) );
		try {
			$view = '0' === $company ? null : TZSEM_Agent_Gateway::receipts_view( $store, TZSEM_Agent_Gateway_Option_Store::secret(), $company, $filters, 50 );
		} catch ( InvalidArgumentException $e ) {
			$view = null;
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'Agent permissions and receipts', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
		if ( '' !== $notice ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
		}
		if ( '0' === $company ) {
			echo '<p>' . esc_html__( 'Set up your business first. Agent permissions apply to one business at a time.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'Nothing is allowed until you grant it. Tools that change bookings or contact customers need your approval unless you choose otherwise.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';

		$state = is_array( $grant ) ? (string) $grant['state'] : 'none';
		echo '<h2>' . esc_html__( 'Current state', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<p>' . esc_html__( 'State', 'titan-zero-scheduling-enquiries-manager' ) . ': <strong>' . esc_html( $state ) . '</strong>'
			. ( is_array( $grant ) ? ' &middot; ' . esc_html__( 'grant version', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . esc_html( (string) $grant['version'] ) : '' ) . '</p>';
		foreach ( array( 'active' => __( 'Resume', 'titan-zero-scheduling-enquiries-manager' ), 'paused' => __( 'Pause', 'titan-zero-scheduling-enquiries-manager' ), 'stopped' => __( 'Emergency stop', 'titan-zero-scheduling-enquiries-manager' ) ) as $value => $label ) {
			if ( is_array( $grant ) && $value === $state ) { continue; }
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
			wp_nonce_field( 'tzsem_agent_state', '_wpnonce' );
			echo '<input type="hidden" name="action" value="tzsem_agent_state"><input type="hidden" name="state" value="' . esc_attr( $value ) . '">';
			echo '<button class="button" type="submit">' . esc_html( $label ) . '</button></form>';
		}

		self::render_approval_queue( $store, $company );

		echo '<h2>' . esc_html__( 'Tools the agent may use', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tzsem_agent_grant', '_wpnonce' );
		echo '<input type="hidden" name="action" value="tzsem_agent_grant">';
		$granted = is_array( $grant ) ? (array) $grant['tools'] : array();
		foreach ( TZSEM_Agent_Tool_Permissions::catalogue() as $name => $spec ) {
			$approval = $spec['approval'] ? __( 'needs your approval', 'titan-zero-scheduling-enquiries-manager' ) : __( 'no approval needed', 'titan-zero-scheduling-enquiries-manager' );
			echo '<p><label><input type="checkbox" name="tools[]" value="' . esc_attr( $name ) . '"' . checked( in_array( $name, $granted, true ), true, false ) . '> '
				. esc_html( $name ) . ' <span class="description">(' . esc_html( $spec['risk'] ) . ', ' . esc_html( $approval ) . ')</span></label></p>';
		}
		$dry = is_array( $grant ) && ! empty( $grant['dry_run'] );
		echo '<p><label><input type="checkbox" name="dry_run" value="1"' . checked( $dry, true, false ) . '> '
			. esc_html__( 'Dry run: record what the agent would do, change nothing', 'titan-zero-scheduling-enquiries-manager' ) . '</label></p>';
		echo '<p><button class="button button-primary" type="submit">' . esc_html__( 'Save permissions', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';

		echo '<h2>' . esc_html__( 'Action receipts', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		if ( is_array( $view ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- TZSEM_Action_Receipt_Viewer::render() escapes every value it prints.
			echo TZSEM_Action_Receipt_Viewer::render( $view );
		}
		echo '</div>';
	}
}
