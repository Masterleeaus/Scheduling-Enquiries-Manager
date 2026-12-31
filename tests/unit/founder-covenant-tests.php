<?php
/**
 * Founder's covenant on the Help screen (issue #701): exact approved text, bundled (no network), no forced agreement,
 * accessible markup, and reachable from the Help screen's section list.
 *   php tests/unit/founder-covenant-tests.php
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( '__' ) ) { function __( $s ) { return $s; } }
if ( ! function_exists( 'esc_html' ) ) { function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); } }
if ( ! function_exists( 'esc_html_e' ) ) { function esc_html_e( $s ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); } }
if ( ! function_exists( 'esc_url' ) ) { function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); } }

$root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager';
require_once $root . '/includes/class-tzsem-founder-covenant.php';

$pass = 0; $fail = 0;
function fc_check( $name, $ok ) { global $pass, $fail; if ( $ok ) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name\n"; } }

// The approved wording from issue #701, copied here so any change to the shipped text fails this check.
$approved = "I declare not that I know the answers to existence, but that I have chosen how I shall seek them.\n\n"
	. "I will pursue truth without extinguishing hope.\n\n"
	. "I will embrace discovery without surrendering discernment.\n\n"
	. "I will use my knowledge and abilities to expand opportunity rather than restrict it.\n\n"
	. "I will seek prosperity without allowing wealth to determine my purpose.\n\n"
	. "I will welcome collective wisdom without surrendering individual sovereignty.\n\n"
	. "I will recognise myself as equally deserving of the humanity, freedom and compassion I wish for others.\n\n"
	. "I will remain open to becoming more than I presently understand myself to be.\n\n"
	. "My success shall ultimately be measured not by the magnitude of my achievements, but by the integrity with which I have lived.\n\n"
	. 'This is my commitment to my existence.';
fc_check( 'C1 the shipped text is exactly the approved wording', $approved === TZSEM_Founder_Covenant::text() );
fc_check( 'C2 the wording has a version', '' !== trim( TZSEM_Founder_Covenant::VERSION ) );

ob_start();
TZSEM_Founder_Covenant::render( 'mailto:support@titanzero.io' );
$html = (string) ob_get_clean();

$every_line = true;
foreach ( TZSEM_Founder_Covenant::LINES as $line ) { if ( false === strpos( $html, '<p>' . esc_html( $line ) . '</p>' ) ) { $every_line = false; } }
fc_check( 'C3 every paragraph is shown, unchanged', $every_line );
fc_check( 'C4 nothing asks anyone to agree: no form, field, checkbox or button', 0 === preg_match( '/<(form|input|select|textarea|button)\b/i', $html ) );
fc_check( 'C5 it says it is personal, not an agreement, and not endorsed by using the plugin', false !== strpos( $html, 'not part of any agreement' ) && false !== strpos( $html, 'does not mean you endorse it' ) );
fc_check( 'C6 nothing is loaded from elsewhere: no script, image, frame or web address', 0 === preg_match( '/<(script|img|iframe|link)\b|https?:\/\//i', $html ) );
fc_check( 'C7 keyboard and screen reader: a heading, a native disclosure with a summary, and an English text block', false !== strpos( $html, '<h2 id="tzsem-help-about">' ) && false !== strpos( $html, '<details' ) && false !== strpos( $html, '<summary>' ) && false !== strpos( $html, '<blockquote lang="en">' ) );
fc_check( 'C8 there is a way to report a mistake in the text', false !== strpos( $html, 'href="mailto:support@titanzero.io"' ) && false !== strpos( $html, 'Report a mistake in this text' ) );

// The Help screen loads the class, renders it inside the help content and lists it in its section links.
$help = (string) file_get_contents( $root . '/tzsem-help.inc.php' );
fc_check( 'C9 the Help screen loads and renders the About section', false !== strpos( $help, "require_once __DIR__ . '/includes/class-tzsem-founder-covenant.php';" ) && false !== strpos( $help, 'TZSEM_Founder_Covenant::render( $tzsem_help_support_url );' ) );
fc_check( 'C10 the Help screen lists About in its section links', false !== strpos( $help, 'href="#tzsem-help-about"' ) );

echo "\n$pass passed, $fail failed\n";
exit( 0 === $fail ? 0 : 1 );
