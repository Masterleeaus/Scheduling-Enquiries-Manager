<?php
/**
 * Pure check for issue #300: the default booking form must not ship the placeholder service "Service 1".
 *
 * A calendar with no stored form_structure falls back to TZSEM_BOOK_DEFAULT_form_structure (titan-zero-scheduling-enquiries-manager.php),
 * and that fallback is what the admin Add Booking and the public appointment dropdown read. The check decodes the
 * fallback exactly as the plugin does and asserts that the appointment field has no services and no "Service 1" entry.
 */

$tzsem_root = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager';
$tzsem_src  = (string) file_get_contents( $tzsem_root . '/titan-zero-scheduling-enquiries-manager.php' );

$tzsem_failed = 0;
function tzsem_300_ok( $name, $ok, $detail = '' ) {
	global $tzsem_failed;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
	if ( ! $ok ) { $tzsem_failed++; }
	return (bool) $ok;
}

// Read the define() literal the same way PHP would, without loading WordPress.
$matched = preg_match( "/define\\(\\s*'TZSEM_BOOK_DEFAULT_form_structure'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*\\)/s", $tzsem_src, $m )
	|| preg_match( "/define\\(\\s*'TZSEM_BOOK_DEFAULT_form_structure'\\s*,\\s*'(.*?)'\\s*\\)\\s*;/s", $tzsem_src, $m );
if ( ! $matched ) {
	tzsem_300_ok( 'default form: template constant found', false, 'define not found in titan-zero-scheduling-enquiries-manager.php' );
	exit( 1 );
}
$json = str_replace( "\\'", "'", $m[1] );
$form = json_decode( $json, true );
tzsem_300_ok( 'default form: template decodes as JSON', is_array( $form ) );

$appointment = null;
if ( is_array( $form ) && isset( $form[0] ) && is_array( $form[0] ) ) {
	foreach ( $form[0] as $field ) {
		if ( is_array( $field ) && ( $field['ftype'] ?? '' ) === 'fapp' ) { $appointment = $field; break; }
	}
}
tzsem_300_ok( 'default form: has one appointment (fapp) field', null !== $appointment );

$services = is_array( $appointment ) ? ( $appointment['services'] ?? null ) : null;
tzsem_300_ok( 'default form: appointment field has a services list', is_array( $services ) );
tzsem_300_ok( 'default form: new calendar starts with no services', is_array( $services ) && 0 === count( $services ) );

$names = is_array( $services ) ? array_map( function ( $s ) { return is_array( $s ) ? ( $s['name'] ?? '' ) : ''; }, $services ) : array();
tzsem_300_ok( 'default form: no "Service 1" placeholder listed', ! in_array( 'Service 1', $names, true ) );

// Owner decision on #375: the empty-calendar wording is kept as shipped. Pin it in every shipped copy of the text.
$tzsem_wording_public = 'No services are available to book yet. Please contact us.';
$tzsem_wording_admin  = 'Add a service first. This booking form cannot take appointments until a service is set up.';
$tzsem_wording_files  = array(
	'js/src/tzsemform-public.src.js',
	'js/tzsemform-public-fields/35_tzsemform.fapp.js',
	'js/tzsemform-public.js',
);
foreach ( $tzsem_wording_files as $tzsem_rel ) {
	$tzsem_text = (string) file_get_contents( $tzsem_root . '/' . $tzsem_rel );
	tzsem_300_ok( 'empty calendar wording (public) in ' . $tzsem_rel, false !== strpos( $tzsem_text, $tzsem_wording_public ) );
	tzsem_300_ok( 'empty calendar wording (admin) in ' . $tzsem_rel, false !== strpos( $tzsem_text, $tzsem_wording_admin ) );
}

exit( $tzsem_failed ? 1 : 0 );
