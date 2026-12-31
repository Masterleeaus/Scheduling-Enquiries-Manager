<?php
/**
 * Issue #701: the Founder's Covenant on the Help screen keeps its exact wording, version and attribution, asks for
 * nothing and loads nothing from outside the plugin.
 * Run: php -d error_reporting=-1 tests/unit/founder-covenant-test.php
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
foreach ( array( 'esc_html', 'esc_attr', 'esc_url', '__', 'esc_html__', 'esc_attr__' ) as $fn ) {
	if ( ! function_exists( $fn ) ) {
		eval( 'function ' . $fn . '( $s, $d = "" ) { return in_array( "' . $fn . '", array( "__" ), true ) ? $s : htmlspecialchars( (string) $s, ENT_QUOTES, "UTF-8" ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test stubs only.
	}
}
if ( ! function_exists( 'esc_html_e' ) ) { function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); } }
if ( ! function_exists( 'esc_attr_e' ) ) { function esc_attr_e( $s, $d = '' ) { echo esc_attr( $s ); } }
$root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager';
require_once $root . '/includes/class-tzsem-founder-covenant.php';

$pass = 0; $fail = 0;
function ok( $name, $cond ) { global $pass, $fail; if ( $cond ) { $pass++; return; } $fail++; echo "FAIL: $name\n"; }

// The founder-approved text from issue #701, kept here on its own so a change in the plugin shows up as a failure.
$expected = "I declare not that I know the answers to existence, but that I have chosen how I shall seek them.
I will pursue truth without extinguishing hope.
I will embrace discovery without surrendering discernment.
I will use my knowledge and abilities to expand opportunity rather than restrict it.
I will seek prosperity without allowing wealth to determine my purpose.
I will welcome collective wisdom without surrendering individual sovereignty.
I will recognise myself as equally deserving of the humanity, freedom and compassion I wish for others.
I will remain open to becoming more than I presently understand myself to be.
My success shall ultimately be measured not by the magnitude of my achievements, but by the integrity with which I have lived.
This is my commitment to my existence.";

ok( 'C1 exact wording, line by line', implode( "\n", TZSEM_Founder_Covenant::lines() ) === $expected );
ok( 'C2 ten paragraphs', 10 === count( TZSEM_Founder_Covenant::lines() ) );
ok( 'C3 version and approval date', '1' === TZSEM_Founder_Covenant::VERSION && '2026-12-25' === TZSEM_Founder_Covenant::APPROVED );

ob_start();
TZSEM_Founder_Covenant::render( 'mailto:support@titanzero.io' );
$html = ob_get_clean();

foreach ( TZSEM_Founder_Covenant::lines() as $i => $line ) {
	ok( "R$i paragraph shown as written", false !== strpos( $html, '<p>' . htmlspecialchars( $line, ENT_QUOTES, 'UTF-8' ) . '</p>' ) );
}
ok( 'R10 anchor for the Help link', false !== strpos( $html, 'id="tzsem-help-about"' ) );
ok( 'R11 real headings for screen readers', false !== strpos( $html, '<h2 id="tzsem-help-about-title">' ) && false !== strpos( $html, '<h3 id="tzsem-help-about-covenant">' ) );
ok( 'R12 says it is personal, not terms, and needs no agreement', false !== strpos( $html, 'personal declaration by the founder of Titan Zero (version 1, 2026-12-25)' ) && false !== strpos( $html, 'nobody using this plugin is asked to agree with it' ) );
ok( 'R13 asks for nothing: no form, field, button or checkbox', ! preg_match( '/<(form|input|button|select|textarea)\b/i', $html ) );
ok( 'R14 loads nothing from outside: no script, image, frame or style', ! preg_match( '/<(script|img|iframe|link|style)\b/i', $html ) );
preg_match_all( '/href="([^"]*)"/', $html, $m );
ok( 'R15 only link is the support address', array( 'mailto:support@titanzero.io' ) === $m[1] );
ok( 'R16 no upsell words', ! preg_match( '/\b(upgrade|buy|plan|price|trial|subscribe)\b/i', $html ) );
ok( 'R17 correction route named', false !== strpos( $html, 'To report an error in this text' ) );

$help = file_get_contents( $root . '/tzsem-help.inc.php' );
ok( 'H1 Help contents list links to the section', false !== strpos( $help, 'href="#tzsem-help-about"' ) );
ok( 'H2 Help renders it outside the searchable items', false !== strpos( $help, 'TZSEM_Founder_Covenant::render( $tzsem_help_support_url )' ) && strpos( $help, 'TZSEM_Founder_Covenant::render' ) > strpos( $help, 'id="tzsem-help-addons"' ) );

echo "founder-covenant: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
