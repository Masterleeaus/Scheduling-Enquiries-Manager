<?php
/**
 * The booking waitlist is not offered on Free for this release (issue #580, Jason's decision on 23 December 2026):
 * customers have no way to join one, so nothing a Free site owner reads may promise it. The waitlist code and tables
 * stay in place for a later release. Pure PHP, no WordPress, no network.
 *   php tests/contract/free-no-waitlist-promise-tests.php
 */
$root = dirname( __DIR__, 2 );
$plugin = $root . '/titan-zero-scheduling-enquiries-manager';
$pass = 0;
$fail = 0;
function fw_check( $name, $ok ) {
	global $pass, $fail;
	$ok ? $pass++ : $fail++;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
}

$readme = (string) file_get_contents( $plugin . '/readme.txt' );
fw_check( 'W1 readme.txt does not mention a waitlist', '' !== $readme && 0 === preg_match( '/wait[\s-]?list|waiting list/i', $readme ) );

$page = (string) file_get_contents( $plugin . '/includes/class-tzsem-ai-services-page.php' );
fw_check( 'W2 the Intelligence screen shows the waitlist outcome row only when records exist',
	false !== strpos( $page, "if ( 'booking.waitlist_filled' === \$type && ! isset( \$summary['types'][\$type] ) ) { continue; }" ) );

$doc = (string) file_get_contents( $root . '/docs/RELEASE-READINESS-3.1.0.md' );
fw_check( 'W3 the release readiness report lists no waitlist entry point for visitors', '' !== $doc &&
	0 === preg_match( '/links, waitlist,|\| Customer portal and waitlist \|/', $doc ) );

$joins = array();
$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin, FilesystemIterator::SKIP_DOTS ) );
foreach ( $files as $file ) {
	if ( 'php' !== $file->getExtension() ) { continue; }
	$code = (string) file_get_contents( $file->getPathname() );
	if ( preg_match( '/(add_shortcode|register_rest_route|wp_ajax_nopriv_|admin_post_nopriv_)[^;]*wait/i', $code ) ) { $joins[] = substr( $file->getPathname(), strlen( $plugin ) + 1 ); }
}
fw_check( 'W4 no shortcode, public route or public form handler offers a way to join a waitlist', array() === $joins );
if ( array() !== $joins ) { echo '  found in: ' . implode( ', ', $joins ) . "\n"; }

echo "Summary (free-no-waitlist-promise): {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
