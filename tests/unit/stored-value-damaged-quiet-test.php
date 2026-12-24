<?php
/**
 * Debugging pass: a damaged or cut-off stored value must be refused quietly. unserialize() raises a PHP notice
 * (a warning on PHP 8.3+) for such input, which CI's debug log found on every WordPress runtime job.
 * Run: php -d error_reporting=-1 tests/unit/stored-value-damaged-quiet-test.php
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-stored-data.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-access-list.php';

$pass = 0; $fail = 0;
$raised = array();
set_error_handler( static function ( $no, $msg ) use ( &$raised ) { $raised[] = $msg; return true; } );
function ok( $name, $cond ) { global $pass, $fail; if ( $cond ) { $pass++; return; } $fail++; echo "FAIL: $name\n"; }

$damaged = array( 'a:1:{s:1:"x";', 'a:1:{s:9:"x";i:1;}', 'a:2:{i:0;i:1;}', 'a:1:{i:0;O:8:"stdClass":0:{}}x' );
foreach ( $damaged as $i => $s ) {
	$raised = array();
	ok( "D$i stored data refuses damaged value", null === TZSEM_Stored_Data::decode_booking( $s ) );
	ok( "D$i stored data raises no PHP notice or warning", array() === $raised );
	$raised = array();
	ok( "A$i access list refuses damaged value", array() === TZSEM_Access_List::decode( $s ) );
	ok( "A$i access list raises no PHP notice or warning", array() === $raised );
}

// Good values still decode, and the caller's own error handler is back in place afterwards.
$raised = array();
$good = TZSEM_Stored_Data::decode_booking( serialize( array( 'name' => 'Sam', 'apps' => array() ) ) );
ok( 'G1 good booking decodes', is_array( $good ) && 'Sam' === $good['name'] );
ok( 'G2 good access list decodes', array( 3, 7 ) === TZSEM_Access_List::decode( serialize( array( 3, '7' ) ) ) );
trigger_error( 'probe', E_USER_NOTICE );
ok( 'G3 caller error handler restored', array( 'probe' ) === $raised );

restore_error_handler();
echo "stored-value-damaged-quiet: $pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
