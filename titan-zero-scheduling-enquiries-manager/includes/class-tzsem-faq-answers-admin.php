<?php
/**
 * FAQ answers screen (issue #558, box 1; Free, local).
 *
 * The owner writes, approves, moves back to draft and deletes the FAQ answers kept in TZSEM_Knowledge_Store
 * (option tz_sem_ai_faq_v1, scoped per company). FAQ search and the Answer Box answer only from approved entries,
 * so before this screen an owner had no way to give them an answer. Onboarding suggestions are saved here as drafts.
 *
 * - Reading needs tz_sem_access. Staff without manage_options see approved answers only (the store hides drafts).
 * - Every change needs manage_options and a nonce, and is a POST to admin-post.php. The store checks the version the
 *   form was loaded with, so a stale form changes nothing.
 * - Nothing here contacts any service. Answers stay on this site.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-local-business.php';
require_once __DIR__ . '/class-tzsem-scoped-store.php';
require_once __DIR__ . '/class-tzsem-tenant-storage.php';
require_once __DIR__ . '/class-tzsem-faq-authoritative-storage.php';
require_once __DIR__ . '/class-tzsem-knowledge-store.php';

final class TZSEM_FAQ_Answers_Admin {
	const PAGE   = 'tzsem-faq-answers';
	const ACTION = 'tzsem_faq_answer';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 13 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/** The store for the current company. Writes are allowed for administrators with plugin access. */
	public static function store() {
		return new TZSEM_Knowledge_Store( new TZSEM_FAQ_Authoritative_Storage(), (int) TZSEM_Local_Business::id(), array( __CLASS__, 'can_manage' ) );
	}

	public static function can_manage() {
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) && current_user_can( 'tz_sem_access' );
	}

	public static function add_page() {
		add_submenu_page( 'tzsem', __( 'FAQ answers', 'titan-zero-scheduling-enquiries-manager' ), __( 'FAQ answers', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/** Splits a comma separated keyword field into clean keywords. */
	public static function keywords_from( $raw ) {
		$out = array();
		foreach ( explode( ',', (string) $raw ) as $kw ) {
			$kw = trim( sanitize_text_field( $kw ) );
			if ( '' !== $kw ) { $out[] = $kw; }
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Runs one change against the store. Returns the store's result array.
	 *
	 * @param TZSEM_Knowledge_Store $store
	 * @param string                $op      save | approve | draft | delete
	 * @param array                 $input   id, question, answer, keywords (string[]), status
	 * @param int                   $version Version the form was loaded with.
	 */
	public static function apply( TZSEM_Knowledge_Store $store, $op, array $input, $version ) {
		if ( ! self::can_manage() ) { return array( 'ok' => false, 'code' => 'forbidden' ); }
		if ( ! is_int( $version ) || $version < 0 ) { return array( 'ok' => false, 'code' => 'invalid' ); }
		$id = $input['id'] ?? '';
		if ( ! is_string( $id ) || ( '' !== $id && ! preg_match( '/\A[a-z0-9_]{3,64}\z/', $id ) ) ) { return array( 'ok' => false, 'code' => 'invalid' ); }
		if ( 'delete' === $op ) {
			return $store->delete_entry( $id, $version );
		}
		if ( 'approve' === $op || 'draft' === $op ) {
			$snapshot = $store->snapshot( true );
			if ( $snapshot['version'] < 0 ) { return array( 'ok' => false, 'code' => 'storage' ); }
			if ( $snapshot['version'] !== $version ) { return array( 'ok' => false, 'code' => 'conflict' ); }
			$all = $snapshot['entries'];
			if ( '' === $id || ! isset( $all[ $id ] ) ) {
				return array( 'ok' => false, 'code' => 'not_found', 'message' => 'That FAQ entry does not exist.' );
			}
			$entry = $all[ $id ];
			$entry['id']     = $id;
			$entry['status'] = 'approve' === $op ? TZSEM_Knowledge_Store::STATUS_APPROVED : TZSEM_Knowledge_Store::STATUS_DRAFT;
			return $store->save_entry( $entry, $version );
		}
		if ( 'save' === $op ) {
			$status = isset( $input['status'] ) && TZSEM_Knowledge_Store::STATUS_APPROVED === $input['status'] ? TZSEM_Knowledge_Store::STATUS_APPROVED : TZSEM_Knowledge_Store::STATUS_DRAFT;
			$entry  = array(
				'question' => isset( $input['question'] ) ? (string) $input['question'] : '',
				'answer'   => isset( $input['answer'] ) ? (string) $input['answer'] : '',
				'keywords' => isset( $input['keywords'] ) && is_array( $input['keywords'] ) ? $input['keywords'] : array(),
				'lang'     => 'en',
				'status'   => $status,
			);
			if ( '' !== $id ) { $entry['id'] = $id; }
			return $store->save_entry( $entry, $version );
		}
		return array( 'ok' => false, 'code' => 'invalid', 'message' => 'Unknown change.' );
	}

	public static function handle() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You cannot change FAQ answers.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false;
		if ( 'POST' !== $method ) { wp_die( esc_html__( 'Submit the FAQ form.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) ); }
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately below.
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) { wp_die( esc_html__( 'This FAQ form expired.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
		$raw_version = isset( $_POST['version'] ) && is_string( $_POST['version'] ) ? filter_var( wp_unslash( $_POST['version'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A(?:0|[1-9][0-9]*)\z/' ) ) ) : false;
		$version = filter_var( $raw_version, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		if ( false === $version || (string) $version !== $raw_version ) { wp_die( esc_html__( 'Reload the FAQ page before saving.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) ); }
		$op = isset( $_POST['op'] ) && is_string( $_POST['op'] ) ? filter_var( wp_unslash( $_POST['op'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A(?:save|approve|draft|delete)\z/' ) ) ) : false;
		if ( ! $op ) { wp_die( esc_html__( 'Unknown FAQ change.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) ); }
		$id = isset( $_POST['id'] ) ? ( is_string( $_POST['id'] ) ? filter_var( wp_unslash( $_POST['id'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A(?:[a-z0-9_]{3,64})?\z/' ) ) ) : false ) : '';
		if ( ! is_string( $id ) || ( '' !== $id && ! preg_match( '/\A[a-z0-9_]{3,64}\z/', $id ) ) ) { wp_die( esc_html__( 'Invalid FAQ answer.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) ); }
		$input   = array(
			'id'       => $id,
			'question' => isset( $_POST['question'] ) && is_string( $_POST['question'] ) ? sanitize_text_field( wp_unslash( $_POST['question'] ) ) : '',
			'answer'   => isset( $_POST['answer'] ) && is_string( $_POST['answer'] ) ? sanitize_textarea_field( wp_unslash( $_POST['answer'] ) ) : '',
			'keywords' => isset( $_POST['keywords'] ) && is_string( $_POST['keywords'] ) ? self::keywords_from( sanitize_text_field( wp_unslash( $_POST['keywords'] ) ) ) : array(),
			'status'   => isset( $_POST['status'] ) && is_string( $_POST['status'] ) && 'approved' === filter_var( wp_unslash( $_POST['status'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\Aapproved\z/' ) ) ) ? 'approved' : 'draft',
		);
		$result = self::apply( self::store(), $op, $input, $version );
		if ( ! empty( $result['ok'] ) && class_exists( 'TZSEM_AI_Answer_Box' ) && method_exists( 'TZSEM_AI_Answer_Box', 'invalidate' ) ) {
			TZSEM_AI_Answer_Box::invalidate();
		}
		$args = array( 'tzsem_faq' => ! empty( $result['ok'] ) ? sanitize_key( (string) $result['code'] ) : 'error_' . sanitize_key( (string) ( $result['code'] ?? 'invalid' ) ) );
		if ( empty( $result['ok'] ) && 'save' === $op && '' !== $input['id'] ) { $args['edit'] = $input['id']; }
		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	/** Plain message for a result code passed back in the address. */
	public static function notice_text( $code ) {
		$map = array(
			'saved'          => __( 'FAQ answer saved.', 'titan-zero-scheduling-enquiries-manager' ),
			'deleted'        => __( 'FAQ answer deleted.', 'titan-zero-scheduling-enquiries-manager' ),
			'error_storage' => __( 'FAQ storage could not be verified. Reload and check the current answers before trying again.', 'titan-zero-scheduling-enquiries-manager' ),
			'error_conflict' => __( 'The FAQ answers changed since you opened this page. Nothing was saved. Check the list and try again.', 'titan-zero-scheduling-enquiries-manager' ),
			'error_invalid'  => __( 'Nothing was saved. A question (up to 300 characters) and an answer (up to 2000 characters) are both needed.', 'titan-zero-scheduling-enquiries-manager' ),
			'error_not_found' => __( 'That FAQ answer no longer exists.', 'titan-zero-scheduling-enquiries-manager' ),
			'error_busy'     => __( 'Another FAQ change was being saved. Nothing was saved. Try again.', 'titan-zero-scheduling-enquiries-manager' ),
			'error_forbidden' => __( 'You cannot change FAQ answers.', 'titan-zero-scheduling-enquiries-manager' ),
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : ( 0 === strpos( (string) $code, 'error_' ) ? __( 'Nothing was saved.', 'titan-zero-scheduling-enquiries-manager' ) : '' );
	}

	private static function hidden( $name, $value ) {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
	}

	private static function action_button( $op, $id, $version, $label, $class = 'button button-small' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		wp_nonce_field( self::ACTION );
		self::hidden( 'action', self::ACTION );
		self::hidden( 'op', $op );
		self::hidden( 'id', $id );
		self::hidden( 'version', (int) $version );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	public static function render() {
		if ( ! current_user_can( 'tz_sem_access' ) ) {
			wp_die( esc_html__( 'You cannot view FAQ answers.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
		$store   = self::store();
		$manage  = self::can_manage();
		$snapshot = $store->snapshot( $manage );
		$entries = $snapshot['entries'];
		$version = $snapshot['version'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display state from a redirect.
		$code = isset( $_GET['tzsem_faq'] ) && is_string( $_GET['tzsem_faq'] ) ? sanitize_key( wp_unslash( $_GET['tzsem_faq'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which entry the form edits.
		$edit_id = isset( $_GET['edit'] ) && is_string( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
		$edit    = ( '' !== $edit_id && isset( $entries[ $edit_id ] ) ) ? $entries[ $edit_id ] : null;

		echo '<div class="wrap tzsem-faq-answers"><h1>' . esc_html__( 'FAQ answers', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
		echo '<p>' . esc_html__( 'Questions customers ask and the answers your booking page and answer box give. Only approved answers are shown to visitors. Drafts, including FAQs saved from Smart setup, wait here until you approve them. Answers stay on this site.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		$text = self::notice_text( $code );
		if ( '' !== $text ) {
			$class = 0 === strpos( $code, 'error_' ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $text ) . '</p></div>';
		}

		if ( $version < 0 ) { echo '<div class="notice notice-error"><p>' . esc_html( self::notice_text( 'error_storage' ) ) . '</p></div></div>'; return; }

		if ( empty( $entries ) ) {
			echo '<p><strong>' . esc_html__( 'No FAQ answers yet.', 'titan-zero-scheduling-enquiries-manager' ) . '</strong></p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Question', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Answer', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Status', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
			if ( $manage ) { echo '<th scope="col">' . esc_html__( 'Actions', 'titan-zero-scheduling-enquiries-manager' ) . '</th>'; }
			echo '</tr></thead><tbody>';
			foreach ( $entries as $id => $e ) {
				$approved = TZSEM_Knowledge_Store::STATUS_APPROVED === ( $e['status'] ?? '' );
				$answer   = (string) ( $e['answer'] ?? '' );
				echo '<tr><td>' . esc_html( (string) ( $e['question'] ?? '' ) ) . '</td><td>' . esc_html( function_exists( 'mb_substr' ) && mb_strlen( $answer ) > 160 ? mb_substr( $answer, 0, 160 ) . '…' : $answer ) . '</td>';
				echo '<td>' . ( $approved ? esc_html__( 'Approved', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'Draft, not shown to visitors', 'titan-zero-scheduling-enquiries-manager' ) ) . '</td>';
				if ( $manage ) {
					echo '<td><a class="button button-small" href="' . esc_url( self::page_url( array( 'edit' => $id ) ) ) . '">' . esc_html__( 'Edit', 'titan-zero-scheduling-enquiries-manager' ) . '</a> ';
					if ( $approved ) {
						self::action_button( 'draft', $id, $version, __( 'Move to draft', 'titan-zero-scheduling-enquiries-manager' ) );
					} else {
						self::action_button( 'approve', $id, $version, __( 'Approve', 'titan-zero-scheduling-enquiries-manager' ), 'button button-small button-primary' );
					}
					self::action_button( 'delete', $id, $version, __( 'Delete', 'titan-zero-scheduling-enquiries-manager' ), 'button button-small button-link-delete' );
					echo '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		if ( ! $manage ) {
			echo '<p class="description">' . esc_html__( 'An administrator adds and approves FAQ answers.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
			return;
		}

		$heading = $edit ? __( 'Edit FAQ answer', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Add an FAQ answer', 'titan-zero-scheduling-enquiries-manager' );
		echo '<h2>' . esc_html( $heading ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION );
		self::hidden( 'action', self::ACTION );
		self::hidden( 'op', 'save' );
		self::hidden( 'id', $edit ? $edit_id : '' );
		self::hidden( 'version', (int) $version );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="tzsem-faq-question">' . esc_html__( 'Question', 'titan-zero-scheduling-enquiries-manager' ) . '</label></th><td><input type="text" class="large-text" id="tzsem-faq-question" name="question" maxlength="300" required value="' . esc_attr( $edit ? (string) $edit['question'] : '' ) . '" /></td></tr>';
		echo '<tr><th scope="row"><label for="tzsem-faq-answer">' . esc_html__( 'Answer', 'titan-zero-scheduling-enquiries-manager' ) . '</label></th><td><textarea class="large-text" rows="5" id="tzsem-faq-answer" name="answer" maxlength="2000" required>' . esc_textarea( $edit ? (string) $edit['answer'] : '' ) . '</textarea></td></tr>';
		echo '<tr><th scope="row"><label for="tzsem-faq-keywords">' . esc_html__( 'Other words customers use (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '</label></th><td><input type="text" class="large-text" id="tzsem-faq-keywords" name="keywords" value="' . esc_attr( $edit ? implode( ', ', (array) ( $edit['keywords'] ?? array() ) ) : '' ) . '" /><p class="description">' . esc_html__( 'Separate with commas, for example: parking, car park.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></td></tr>';
		$status = $edit ? (string) $edit['status'] : TZSEM_Knowledge_Store::STATUS_DRAFT;
		echo '<tr><th scope="row"><label for="tzsem-faq-status">' . esc_html__( 'Status', 'titan-zero-scheduling-enquiries-manager' ) . '</label></th><td><select id="tzsem-faq-status" name="status">';
		echo '<option value="draft"' . selected( $status, TZSEM_Knowledge_Store::STATUS_DRAFT, false ) . '>' . esc_html__( 'Draft, not shown to visitors', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
		echo '<option value="approved"' . selected( $status, TZSEM_Knowledge_Store::STATUS_APPROVED, false ) . '>' . esc_html__( 'Approved', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
		echo '</select></td></tr></tbody></table>';
		submit_button( $edit ? __( 'Save changes', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Add answer', 'titan-zero-scheduling-enquiries-manager' ) );
		if ( $edit ) {
			echo '<p><a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Cancel editing', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
		}
		echo '</form></div>';
	}
}
