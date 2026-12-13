<?php
/**
 * Regression checks for issue #2: the Scheduling & Enquiries Manager free edition has no AI execution path.
 *
 * Runs with the PHP CLI only, no WordPress install needed:
 *   php tests/runtime/ai-free-edition-unit-tests.php
 *
 * Not shipped in the plugin. Exits 1 if any check fails.
 */

define( 'ABSPATH', __DIR__ . '/' );

$root   = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager';
$inc    = $root . '/includes';
$pass   = 0;
$fail   = 0;

function ai_check( $name, $ok, $detail = '' ) {
	global $pass, $fail;
	if ( $ok ) {
		$pass++;
	} else {
		$fail++;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

// Minimal WordPress stand-ins for the functions the two classes under test call.
if ( ! function_exists( '__' ) ) {
	function __( $text ) { return $text; }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text ) { return $text; }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) { return $url; }
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, $product ) {
		return isset( $GLOBALS['ai_test_filter'] ) && is_callable( $GLOBALS['ai_test_filter'] )
			? call_user_func( $GLOBALS['ai_test_filter'], $value, $product )
			: $value;
	}
}

require_once $inc . '/class-tzsem-addon-loader.php';

// 1. Add-on manifest and catalogue.
$ai_files = array();
foreach ( array_keys( TZSEM_Addon_Loader::manifest() ) as $relative ) {
	if ( preg_match( '/(^|\/)(ai|assistant|agent)[-.]/i', $relative ) ) {
		$ai_files[] = $relative;
	}
}
ai_check( 'manifest lists no AI add-on file', array() === $ai_files, implode( ',', $ai_files ) );

$ids = TZSEM_Addon_Loader::domain_ids();
ai_check( 'catalogue has no tzsem-AIAssistant', ! isset( $ids['tzsem-AIAssistant'] ) );
ai_check( 'catalogue has no tzsem-AISetup', ! isset( $ids['tzsem-AISetup'] ) );
ai_check( 'catalogue keeps booking add-ons', isset( $ids['tzsem-Reminder'], $ids['tzsem-Onboarding'] ) );

// 2. Negative: a legacy saved AI selection is dropped on the next catalogue save.
$kept = TZSEM_Addon_Loader::preserve_compatibility_selections(
	array( 'tzsem-AIAssistant', 'tzsem-AISetup' ),
	array()
);
ai_check( 'legacy AI selections are not preserved on save', array() === $kept, implode( ',', $kept ) );

$kept = TZSEM_Addon_Loader::preserve_compatibility_selections(
	array( 'tzsem-AIAssistant', 'tzsem-Reminder' ),
	array( 'tzsem-Reminder', 'tzsem-AIAssistant' )
);
ai_check( 'booking add-on survives while AI ID is dropped', array( 'tzsem-Reminder' ) === $kept, implode( ',', $kept ) );

// 3. Negative: an unlisted file in the add-ons folder can never load.
$tmp = sys_get_temp_dir() . '/tzsem-ai-test-' . getmypid();
@mkdir( $tmp . '/core', 0777, true );
file_put_contents( $tmp . '/core/ai-assistant.addon.php', '<?php' );
file_put_contents( $tmp . '/core/base.addon.php', '<?php' );
$loaded = TZSEM_Addon_Loader::files( $tmp );
ai_check( 'unlisted AI file is not loaded', ! in_array( $tmp . '/core/ai-assistant.addon.php', $loaded, true ) );
ai_check( 'listed base file is loaded', in_array( $tmp . '/core/base.addon.php', $loaded, true ) );
@unlink( $tmp . '/core/ai-assistant.addon.php' );
@unlink( $tmp . '/core/base.addon.php' );
@rmdir( $tmp . '/core' );
@rmdir( $tmp );

// 4. Upgrade links: the upgrade class is removed in the free build (main), so no sales or checkout URL can render.
ai_check( 'upgrade class is removed in the free build', ! file_exists( $inc . '/class-tzsem-upgrades.php' ) && ! class_exists( 'TZSEM_Upgrades', false ) );

// 5. Notice dismissal accepts only the speed reminder.
$notices = file_get_contents( $inc . '/class-tzsem-admin-notices.php' );
ai_check( 'dismiss handler allows only speed notice', false !== strpos( $notices, "\$known    = array( 'speed' );" ) );
ai_check( 'no AI key reminder left in notices', false === strpos( $notices, 'ai_key' ) );

// 6. The retired assistant stub is not a registered shortcode; its tag is stripped from content instead (#185).
$main = file_get_contents( $root . '/titan-zero-scheduling-enquiries-manager.php' );
ai_check(
	'retired AI shortcode is not registered',
	false === strpos( $main, "add_shortcode( 'tz_sem_ai_assistant'" ) && false !== strpos( $main, 'TZSEM_Retired_Shortcodes::boot();' )
);

// 7. Static scan: no outbound AI provider calls anywhere in the plugin PHP.
$php_files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
$remote    = array();
$ai_hosts  = array();
foreach ( $php_files as $file ) {
	if ( 'php' !== $file->getExtension() || false !== strpos( $file->getPathname(), '/vendor/' ) ) {
		continue;
	}
	$src  = file_get_contents( $file->getPathname() );
	$name = substr( $file->getPathname(), strlen( $root ) + 1 );
	if ( preg_match( '/\b(wp_remote_(post|get|request)|curl_init)\s*\(/', $src ) ) {
		$remote[] = $name;
	}
	if ( preg_match( '/api\.openai\.com|api\.anthropic\.com|generativelanguage\.googleapis|chat\/completions|v1\/messages/i', $src ) ) {
		$ai_hosts[] = $name;
	}
}
// The AI connector POSTs only after an admin configures an https endpoint, site id and secret (main's gated connector).
// The pairing class (issue #347) POSTs only after an administrator enters a pairing code.
// The Central plan check GETs only for a site that holds a Central pairing and a site secret.
sort( $remote );
$expected_remote = array( 'includes/class-tzsem-ai-connector.php', 'includes/class-tzsem-ai-pairing.php', 'includes/class-tzsem-central-entitlements.php', 'includes/class-tzsem-twilio-sms.php' );
ai_check( 'only the Twilio SMS transport, the gated AI connector, pairing and the paired-only Central plan check make outbound HTTP calls', $expected_remote === $remote, implode( ',', $remote ) );
ai_check( 'no AI provider host or endpoint in plugin PHP', array() === $ai_hosts, implode( ',', $ai_hosts ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
