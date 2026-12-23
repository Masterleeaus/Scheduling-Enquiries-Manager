<?php
/**
 * Public AI answer box shortcode [tzsem_ai_answer_box] (issue #20).
 *
 * Works without JavaScript: the question is a GET form on the same page, and the answer is
 * rendered on the server. Output is escaped and plain text only. Booking and enquiry links are
 * handoffs, not writes. Visitor identity is a salted hash of REMOTE_ADDR, never stored raw.
 *
 * GPL-2.0-only.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-ai-answer-box.php';
require_once __DIR__ . '/class-tzsem-service-finder.php';
require_once __DIR__ . '/class-tzsem-booking-assistant.php';

final class TZSEM_AI_Widget {

	const SHORTCODE = 'tzsem_ai_answer_box';
	const PARAM     = 'tzsem_ai_q';
	const CONV_PARAM = 'tzsem_ai_c';
	const STYLE     = 'tzsem-ai-answer-box';

	/** @var int Instance counter so several boxes on one page get unique IDs. */
	private static $instances = 0;

	public static function boot() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render' ) );
		// Hosted model fallback (#353): routes through the connector's model_fallback budget.
		add_filter( 'tzsem_ai_generative_fallback', array( 'TZSEM_AI_Answer_Box', 'hosted_fallback' ), 10, 3 );
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array|string $atts Shortcode attributes (unused).
	 * @return string HTML.
	 */
	public static function render( $atts = array() ) {
		unset( $atts );
		self::$instances++;
		$uid = 'tzsem-ai-' . self::$instances;

		wp_enqueue_style( self::STYLE, plugins_url( 'css/tzsem-ai-answer-box.css', dirname( __DIR__ ) . '/titan-zero-scheduling-enquiries-manager.php' ), array(), '1' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only public question; no state change. Sanitised with sanitize_text_field() below.
		$raw      = isset( $_GET[ self::PARAM ] ) ? wp_unslash( $_GET[ self::PARAM ] ) : '';
		$question = is_string( $raw ) ? sanitize_text_field( $raw ) : '';

		// Conversation token: carried in the form for conversation tracking. The fallback turn cap is per visitor (#353).
		// A missing or malformed token starts a new conversation.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by the regex below.
		$conv_raw = isset( $_GET[ self::CONV_PARAM ] ) ? wp_unslash( $_GET[ self::CONV_PARAM ] ) : '';
		$conv     = is_string( $conv_raw ) && preg_match( '/^[a-f0-9]{32}$/', $conv_raw ) ? $conv_raw : bin2hex( random_bytes( 16 ) );

		$answer_html = '';
		if ( '' !== trim( $question ) ) {
			$result      = TZSEM_AI_Answer_Box::answer( $question, self::visitor_key(), 'en', $conv );
			// Gap detection (#36) listens here. Every outcome counts, including cached answers.
			do_action( 'tzsem_ai_question_handled', $question, $result );
			$answer_html = self::answer_html( $result );
		}

		$booking = self::booking_url();
		$enquiry = self::enquiry_url();

		$out  = '<section class="tzsem-ai-box" aria-labelledby="' . esc_attr( $uid ) . '-title">';
		$out .= '<h2 id="' . esc_attr( $uid ) . '-title">' . esc_html__( 'Ask a question', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		// A GET form replaces the query string of its action URL. On plain permalinks the page is ?page_id=N, so that
		// query is sent as hidden fields. Without this the answer request lands on the home page (#185).
		$permalink = get_permalink();
		$permalink = is_string( $permalink ) && '' !== $permalink ? $permalink : home_url( '/' );
		$parts     = wp_parse_url( $permalink );
		$action    = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '/' );
		parse_str( $parts['query'] ?? '', $page_query );
		$out .= '<form class="tzsem-ai-form" action="' . esc_url( $action ) . '" method="get">';
		foreach ( $page_query as $page_key => $page_value ) {
			if ( is_string( $page_value ) && preg_match( '/^[A-Za-z0-9_\-]+$/', (string) $page_key ) ) {
				$out .= '<input type="hidden" name="' . esc_attr( $page_key ) . '" value="' . esc_attr( $page_value ) . '" />';
			}
		}
		$out .= '<input type="hidden" name="' . esc_attr( self::CONV_PARAM ) . '" value="' . esc_attr( $conv ) . '" />';
		$out .= '<label for="' . esc_attr( $uid ) . '-q">' . esc_html__( 'Your question', 'titan-zero-scheduling-enquiries-manager' ) . '</label>';
		$out .= '<input type="search" id="' . esc_attr( $uid ) . '-q" name="' . esc_attr( self::PARAM ) . '" maxlength="' . (int) TZSEM_AI_Answer_Box::MAX_QUESTION_LENGTH . '" value="' . esc_attr( $question ) . '" autocomplete="off" enterkeyhint="search">';
		$out .= '<button type="submit">' . esc_html__( 'Get answer', 'titan-zero-scheduling-enquiries-manager' ) . '</button>';
		$out .= '</form>';
		$out .= '<div class="tzsem-ai-answer" role="status" aria-live="polite">' . $answer_html . '</div>';
		$out .= '<p class="tzsem-ai-links">';
		if ( '' !== $booking ) {
			$out .= '<a href="' . esc_url( $booking ) . '">' . esc_html__( 'Book an appointment', 'titan-zero-scheduling-enquiries-manager' ) . '</a> ';
		}
		if ( '' !== $enquiry ) {
			$out .= '<a href="' . esc_url( $enquiry ) . '">' . esc_html__( 'Talk to a person', 'titan-zero-scheduling-enquiries-manager' ) . '</a>';
		}
		$out .= '</p></section>';

		return $out;
	}

	/**
	 * Plain-text answer markup. Model text is escaped like everything else.
	 *
	 * @param array $result Output of TZSEM_AI_Answer_Box::answer().
	 * @return string
	 */
	public static function answer_html( array $result ) {
		$messages = array(
			TZSEM_AI_Answer_Box::STATUS_INVALID => __( 'Please enter a question of up to 300 characters.', 'titan-zero-scheduling-enquiries-manager' ),
			TZSEM_AI_Answer_Box::STATUS_LIMITED => __( 'Too many questions were asked from this connection. Please try again later or talk to a person.', 'titan-zero-scheduling-enquiries-manager' ),
			TZSEM_AI_Answer_Box::STATUS_REFUSED => __( 'We do not have an approved answer to that question. Please talk to a person.', 'titan-zero-scheduling-enquiries-manager' ),
		);
		$status = isset( $result['status'] ) ? (string) $result['status'] : '';
		if ( TZSEM_AI_Answer_Box::STATUS_ANSWERED === $status && isset( $result['answer'] ) && is_string( $result['answer'] ) ) {
			$note = 'model' === ( $result['source'] ?? '' )
				? __( 'Automated answer. Please confirm details with us.', 'titan-zero-scheduling-enquiries-manager' )
				: '';
			return '<p>' . esc_html( $result['answer'] ) . '</p>' . ( '' !== $note ? '<p class="tzsem-ai-note">' . esc_html( $note ) . '</p>' : '' );
		}
		return '<p>' . esc_html( $messages[ $status ] ?? $messages[ TZSEM_AI_Answer_Box::STATUS_REFUSED ] ) . '</p>';
	}

	/** Salted, hashed visitor key. The raw address is never stored. */
	private static function visitor_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$ip = 'unknown';
		}
		return wp_hash( $ip );
	}

	/** Read only a tracked public page with a live shortcode. Never discover or publish pages here. */
	private static function managed_page_url( $id, $shortcode ) {
		$id = (int) $id;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'page' !== $post->post_type || 'publish' !== $post->post_status || '' !== (string) $post->post_password ||
			! shortcode_exists( $shortcode ) || ! preg_match_all( '/' . get_shortcode_regex( array( $shortcode ) ) . '/', (string) $post->post_content, $matches, PREG_SET_ORDER ) ) { return ''; }
		foreach ( $matches as $match ) {
			if ( '[' === $match[1] && ']' === $match[6] ) { continue; }
			$url = get_permalink( $id );
			$parts = is_string( $url ) ? wp_parse_url( $url ) : false;
			$home = wp_parse_url( home_url( '/' ) );
			if ( ! is_array( $parts ) || ! is_array( $home ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ||
				strtolower( $parts['host'] ?? '' ) !== strtolower( $home['host'] ?? '' ) ||
				( $parts['scheme'] ?? '' ) !== ( $home['scheme'] ?? '' ) || ( $parts['port'] ?? null ) !== ( $home['port'] ?? null ) ) { return ''; }
			return $url;
		}
		return '';
	}

	/** Site override remains authoritative; otherwise use the configured, published local booking page. */
	private static function booking_url() {
		$default = class_exists( 'TZSEM_Client_Portal' ) ? self::managed_page_url( get_option( TZSEM_Client_Portal::OPT_BOOKING_PAGE, 0 ), TZSEM_Client_Portal::SHORT_BOOKING ) : '';
		// Use the same local calendar selection as the destination shortcode. A missing or unreadable
		// calendar must not turn a published shell into a misleading booking handoff.
		if ( '' !== $default && ( ! class_exists( 'TZSEM_Booking_View' ) || TZSEM_Client_Portal::booking_form_id() < 1 || ! TZSEM_Booking_View::calendar_names_available() ) ) {
			$default = '';
		}
		$url = apply_filters( 'tzsem_ai_booking_url', $default );
		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}

	/** Site override remains authoritative; otherwise use the published, company-owned enquiry page. */
	private static function enquiry_url() {
		$default = '';
		if ( class_exists( 'TZSEM_Client_Portal' ) && class_exists( 'TZSEM_Scoped_Store' ) ) {
			$company = (int) TZSEM_Scoped_Store::company_id();
			if ( $company > 0 ) {
				// Builder already stores this exact scoped key. Avoid any public-request migration or provisioning.
				$id = get_option( TZSEM_Scoped_Store::option_name( TZSEM_Client_Portal::OPT_ENQUIRY_PAGE, $company ), 0 );
				$default = self::managed_page_url( $id, 'tzsem_enquiry_form' );
			}
		}
		$url = apply_filters( 'tzsem_ai_enquiry_url', $default );
		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}

}
