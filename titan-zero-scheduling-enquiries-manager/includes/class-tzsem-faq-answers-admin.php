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
		return new TZSEM_Knowledge_Store( new TZSEM_Scoped_Storage(), (int) TZSEM_Local_Business::id(), array( __CLASS__, 'can_manage' ) );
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
	 * @param int|null              $version Version the form was loaded with.
	 */
	public static function apply( TZSEM_Knowledge_Store $store, $op, array $input, $version ) {
		$id = isset( $input['id'] ) ? (string) $input['id'] : '';
		if ( 'delete' === $op ) {
			return $store->delete_entry( $id, $version );
		}
		if ( 'approve' === $op || 'draft' === $op ) {
			$all = $store->entries( true );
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
		check_admin_referer( self::ACTION );
		$op      = isset( $_POST['op'] ) && is_string( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$version = isset( $_POST['version'] ) && is_string( $_POST['version'] ) && ctype_digit( $_POST['version'] ) ? (int) $_POST['version'] : null;
		$input   = array(
			'id'       => isset( $_POST['id'] ) && is_string( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '',
			'question' => isset( $_POST['question'] ) && is_string( $_POST['question'] ) ? sanitize_text_field( wp_unslash( $_POST['question'] ) ) : '',
			'answer'   => isset( $_POST['answer'] ) && is_string( $_POST['answer'] ) ? sanitize_textarea_field( wp_unslash( $_POST['answer'] ) ) : '',
			'keywords' => isset( $_POST['keywords'] ) && is_string( $_POST['keywords'] ) ? self::keywords_from( wp_unslash( $_POST['keywords'] ) ) : array(),
			'status'   => isset( $_POST['status'] ) && is_string( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '',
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
		$entries = $store->entries( $manage );
		$version = $store->version();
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
