<?php
/**
 * Issue #701: the About screen shows the founder's covenant exactly as approved, apart from the product principles,
 * with nothing to accept, nothing stored and every value escaped.
 * Pure PHP, no WordPress needed: php tests/unit/founders-covenant-test.php
 * Exits 1 if any check fails.
 */

define( 'ABSPATH', __DIR__ . '/' );
function __( $text, $domain = '' ) { return $text; }
function esc_html__( $text, $domain = '' ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }

$repo = dirname( __DIR__, 2 );
require_once $repo . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-about-page.php';

$fails  = 0;
$passes = 0;
$check  = function ( $ok, $name, $detail = '' ) use ( &$fails, &$passes ) {
	if ( $ok ) {
		++$passes;
	} else {
		++$fails;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
};

// The covenant as approved in issue #701, character for character. Change this only with a new approved version.
$approved = <<<'TXT'
I declare not that I know the answers to existence, but that I have chosen how I shall seek them.

I will pursue truth without extinguishing hope.

I will embrace discovery without surrendering discernment.

I will use my knowledge and abilities to expand opportunity rather than restrict it.

I will seek prosperity without allowing wealth to determine my purpose.

I will welcome collective wisdom without surrendering individual sovereignty.

I will recognise myself as equally deserving of the humanity, freedom and compassion I wish for others.

I will remain open to becoming more than I presently understand myself to be.

My success shall ultimately be measured not by the magnitude of my achievements, but by the integrity with which I have lived.

This is my commitment to my existence.
TXT;

$bundled = implode( "\n\n", TZSEM_About_Page::covenant() );
$check( $bundled === $approved, 'the bundled covenant matches the approved text exactly' );
$check( 10 === count( TZSEM_About_Page::covenant() ), 'the covenant has its ten paragraphs' );
$check( (bool) preg_match( '/^[\x20-\x7E]+$/', str_replace( "\n", ' ', $bundled ) ), 'the covenant is plain text with no markup or hidden characters' );
$check( '' !== TZSEM_About_Page::VERSION, 'the covenant shows a version line' );

$html = TZSEM_About_Page::markup();
$check( 1 === substr_count( $html, '<h1' ), 'the screen has one main heading' );
$check( false !== strpos( $html, '<blockquote lang="en"' ), 'the covenant is a quotation marked as English' );
foreach ( TZSEM_About_Page::covenant() as $i => $paragraph ) {
	if ( false === strpos( $html, '<p>' . esc_html( $paragraph ) . '</p>' ) ) {
		$check( false, 'covenant paragraph ' . ( $i + 1 ) . ' is shown whole' );
	}
}
$check( true, 'every covenant paragraph is shown whole (any miss is listed above)' );
$check( false !== strpos( $html, esc_html( TZSEM_About_Page::VERSION ) ), 'the version line is shown' );
$check( false !== strpos( $html, 'does not mean you agree with it or endorse it' ) && false !== strpos( $html, 'there is nothing to accept' ), 'the screen says using the plugin is not agreement and nothing has to be accepted' );

// Covenant and principles are separate sections.
$cov_at  = strpos( $html, 'id="tzsem-about-covenant"' );
$prin_at = strpos( $html, 'id="tzsem-about-principles"' );
$check( false !== $cov_at && false !== $prin_at && $prin_at > strpos( $html, '</blockquote>' ), 'the product principles are a separate section after the covenant' );
$principles = implode( ' ', TZSEM_About_Page::principles() );
foreach ( array( 'Truth', 'Humanity', 'Hope', 'Sovereignty', 'Collective participation', 'Accessibility', 'Sustainability', 'purpose comes ahead of making the most money' ) as $word ) {
	$check( false !== strpos( $principles, $word ), 'the principles include ' . $word );
}

// Nothing to accept, nothing stored, nothing sent, no upsell.
foreach ( array( '<form', '<input', '<button', '<select', '<textarea', '<script', '<iframe', '<img' ) as $tag ) {
	$check( false === stripos( $html, $tag ), 'the screen has no ' . trim( $tag, '<' ) );
}
foreach ( array( 'upgrade', 'pricing', 'checkout', 'trial', 'buy ' ) as $word ) {
	$check( false === stripos( $html, $word ), 'the screen does not mention ' . trim( $word ) );
}
$src = (string) file_get_contents( $repo . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-about-page.php' );
foreach ( array( 'update_option', 'add_option', 'set_transient', 'wp_remote_', 'update_user_meta', '$wpdb' ) as $call ) {
	$check( false === strpos( $src, $call ), 'the About screen does not call ' . $call );
}

// The one outside link is the public issue tracker, marked as opening a new tab.
preg_match_all( '/href="([^"]+)"/', $html, $links );
$check( array( TZSEM_About_Page::CORRECTIONS_URL ) === $links[1], 'the only link is the correction route', implode( ', ', $links[1] ) );
$check( false !== strpos( $html, 'rel="noopener"' ) && false !== strpos( $html, '(opens in a new tab)' ), 'the correction link says it opens a new tab' );

// The covenant names no person.
$check( false === stripos( $html, 'jason' ), 'the screen names no person' );

// Discoverable: the Help screen links to it, and it is not part of setup.
$help = (string) file_get_contents( $repo . '/titan-zero-scheduling-enquiries-manager/tzsem-help.inc.php' );
$check( false !== strpos( $help, 'TZSEM_About_Page::url()' ), 'the Help screen links to the About screen' );
$check( false !== strpos( (string) file_get_contents( $repo . '/docs/ROUTE-INVENTORY.md' ), '`tzsem-about`' ), 'the route inventory lists the About screen' );
foreach ( glob( $repo . '/titan-zero-scheduling-enquiries-manager/includes/*setup*.php' ) ?: array() as $setup ) {
	$check( false === strpos( (string) file_get_contents( $setup ), 'TZSEM_About_Page' ), basename( $setup ) . ' does not send people to the About screen' );
}

echo "Summary (founders-covenant): $passes passed, $fails failed\n";
exit( $fails > 0 ? 1 : 0 );
