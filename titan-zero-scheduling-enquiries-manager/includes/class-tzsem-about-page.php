<?php
/**
 * About: the founder's covenant and the shared product principles (issue #701).
 *
 * A read-only screen opened from a low-prominence link on the Help screen. The covenant is bundled with the plugin and
 * shown exactly as written, untranslated, so its wording cannot drift. Nothing is stored, sent or asked of the reader:
 * no form, no tick box, no onboarding step and no upsell. Same capability as Help.
 * GPL-2.0-or-later.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TZSEM_About_Page {
	const PAGE = 'tzsem-about';

	/** The covenant's version line. Change it only together with the text, and update docs/FOUNDERS-COVENANT.md. */
	const VERSION = 'Version 1, 25 December 2026';

	/** Where corrections and suggestions go: the plugin's public issue tracker. */
	const CORRECTIONS_URL = 'https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues';

	public static function register() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'admin_menu', array( __CLASS__, 'add_route' ), 120 );
		}
	}

	/** Hidden route, like the other screens opened from a link on another screen. */
	public static function add_route() {
		add_submenu_page( '', __( 'About', 'titan-zero-scheduling-enquiries-manager' ), __( 'About', 'titan-zero-scheduling-enquiries-manager' ), 'tz_sem_access', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * The covenant, paragraph by paragraph, exactly as the founder approved it. Deliberately not translatable:
	 * a translation would be a different text. tests/unit/founders-covenant-test.php pins every character.
	 */
	public static function covenant() {
		return array(
			'I declare not that I know the answers to existence, but that I have chosen how I shall seek them.',
			'I will pursue truth without extinguishing hope.',
			'I will embrace discovery without surrendering discernment.',
			'I will use my knowledge and abilities to expand opportunity rather than restrict it.',
			'I will seek prosperity without allowing wealth to determine my purpose.',
			'I will welcome collective wisdom without surrendering individual sovereignty.',
			'I will recognise myself as equally deserving of the humanity, freedom and compassion I wish for others.',
			'I will remain open to becoming more than I presently understand myself to be.',
			'My success shall ultimately be measured not by the magnitude of my achievements, but by the integrity with which I have lived.',
			'This is my commitment to my existence.',
		);
	}

	/** The product's shared principles: how the product is run, kept apart from the founder's personal declaration. */
	public static function principles() {
		return array(
			__( 'Truth: say what the product does and does not do, plainly and without misleading claims.', 'titan-zero-scheduling-enquiries-manager' ),
			__( 'Humanity: treat the people who use it, and their customers, with dignity.', 'titan-zero-scheduling-enquiries-manager' ),
			__( 'Hope: build things that widen what small businesses can do.', 'titan-zero-scheduling-enquiries-manager' ),
			__( 'Sovereignty: your data stays on your site, and you decide whether to connect any outside service.', 'titan-zero-scheduling-enquiries-manager' ),
			__( 'Collective participation: anyone can suggest a correction or an improvement.', 'titan-zero-scheduling-enquiries-manager' ),
			__( 'Accessibility: every screen should work by keyboard and with a screen reader.', 'titan-zero-scheduling-enquiries-manager' ),
			__( 'Sustainability: the product has to pay its way to last, but purpose comes ahead of making the most money.', 'titan-zero-scheduling-enquiries-manager' ),
		);
	}

	public static function render() {
		if ( ! current_user_can( 'tz_sem_access' ) ) {
			wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
		}
		echo self::markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes every value it prints.
	}

	/** The screen's HTML. Every value is escaped here; kept separate so tests can read it without a screen. */
	public static function markup() {
		$html  = '<div class="wrap tzsem-about">';
		$html .= '<h1>' . esc_html__( 'About', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
		$html .= '<section aria-labelledby="tzsem-about-covenant">';
		$html .= '<h2 id="tzsem-about-covenant">' . esc_html__( "Founder's covenant", 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		$html .= '<p>' . esc_html__( 'This is a personal declaration by the founder of Titan Zero, the team behind this plugin. It is shared as written, in English. Using the plugin does not mean you agree with it or endorse it, and there is nothing to accept.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		$html .= '<blockquote lang="en" class="tzsem-about-covenant-text">';
		foreach ( self::covenant() as $paragraph ) {
			$html .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		$html .= '</blockquote>';
		$html .= '<p class="description">' . esc_html( self::VERSION ) . '</p>';
		$html .= '</section>';
		$html .= '<section aria-labelledby="tzsem-about-principles">';
		$html .= '<h2 id="tzsem-about-principles">' . esc_html__( 'Product principles', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		$html .= '<p>' . esc_html__( 'Separate from the covenant above, these are the principles the product is built and run by.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
		$html .= '<ul>';
		foreach ( self::principles() as $principle ) {
			$html .= '<li>' . esc_html( $principle ) . '</li>';
		}
		$html .= '</ul>';
		$html .= '</section>';
		$html .= '<section aria-labelledby="tzsem-about-corrections">';
		$html .= '<h2 id="tzsem-about-corrections">' . esc_html__( 'Corrections and suggestions', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
		$html .= '<p>' . esc_html__( 'To report a mistake on this page or suggest a change to the principles, open an issue on the plugin\'s public tracker. The covenant itself is the founder\'s own words and changes only with a new version.', 'titan-zero-scheduling-enquiries-manager' ) . ' ';
		$html .= '<a href="' . esc_url( self::CORRECTIONS_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the issue tracker', 'titan-zero-scheduling-enquiries-manager' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'titan-zero-scheduling-enquiries-manager' ) . '</span></a></p>';
		$html .= '</section>';
		$html .= '</div>';
		return $html;
	}
}
