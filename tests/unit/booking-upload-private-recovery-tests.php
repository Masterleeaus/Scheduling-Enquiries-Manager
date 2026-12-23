<?php
/** Standalone security and loss-safe finalization checks; isolated synthetic storage only. */
$root = sys_get_temp_dir() . '/tzsem-private-test-' . bin2hex( random_bytes( 12 ) );
mkdir( $root );
mkdir( $root . '/web' );
mkdir( $root . '/web/uploads' );
mkdir( $root . '/private', 0700 );
define( 'ABSPATH', $root . '/web/' );
define( 'TZSEM_PRIVATE_UPLOAD_WEB_ROOT', $root . '/web' );
$options = array();
function wp_upload_dir( ...$args ) { global $root; return array( 'basedir' => $root . '/web/uploads' ); }
function get_option( $key, $default = '' ) { global $options; return $options[$key] ?? $default; }
function add_option( $key, $value, ...$args ) { global $options; if ( isset( $options[$key] ) ) { return false; } $options[$key] = $value; return true; }
function wp_generate_password( ...$args ) { return str_repeat( 'a', 24 ); }
function wp_mkdir_p( $path ) { return is_dir( $path ) || mkdir( $path, 0700, true ); }
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-uploads.php';
function private_check($ok, $name) { echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL; if (!$ok) { exit(1); } }
private_check( '' === TZSEM_Booking_Uploads::base_dir(), 'unconfigured upload storage fails closed' );
define( 'TZSEM_PRIVATE_UPLOAD_ROOT', $root . '/private' );
$base = TZSEM_Booking_Uploads::base_dir();
private_check( $base === $root . '/private/tzsem-private-' . str_repeat('a',24), 'private root is used, no public-storage fallback' );
$old = $root . '/web/uploads/' . basename($base);
mkdir($old);
private_check( '' === TZSEM_Booking_Uploads::base_dir(), 'existing public-root store requires deliberate migration' ); rmdir($old);
$file = $root . '/photo.png'; file_put_contents($file, 'test bytes');
$pending = array('fieldname1'=>array(array('name'=>'photo.png','mime'=>'image/png','tmp_name'=>$file,'size'=>filesize($file))));
$staged = TZSEM_Booking_Uploads::stage($pending, 'copy');
private_check(is_array($staged), 'staged synthetic file');
$id=$staged['refs']['fieldname1'][0]['id'];
$stored=array('tzsem_uploads'=>$staged['refs'],'tzsem_upload_stage'=>$staged['token']);
private_check(TZSEM_Booking_Uploads::receipt_refs($stored) === $staged['refs'], 'complete receipt inventory exact');
$malformed=$stored; unset($malformed['tzsem_uploads']['fieldname1'][0]['sha256']);
private_check(false === TZSEM_Booking_Uploads::receipt_refs($malformed) && false === TZSEM_Booking_Uploads::erase_receipt(12,$malformed), 'malformed refs refuse without loss');
$duplicate=$stored; $duplicate['tzsem_uploads']['fieldname1'][]=$duplicate['tzsem_uploads']['fieldname1'][0];
private_check(false === TZSEM_Booking_Uploads::receipt_refs($duplicate), 'duplicate file identities refuse');

$stage = $base . '/staging/' . $staged['token'];
$bad = $staged['refs']; $bad['fieldname1'][0]['sha256'] = str_repeat('0',64);
private_check(!TZSEM_Booking_Uploads::commit($staged['token'], 12, $bad) && is_file($stage.'/'.$id.'.upload'), 'mismatched receipt retains staged bytes');
private_check(TZSEM_Booking_Uploads::commit($staged['token'], 12, $staged['refs']) && is_file(TZSEM_Booking_Uploads::file_path(12,$id)), 'exact receipt finalizes correct bytes');
TZSEM_Booking_Uploads::delete_all();
unlink($file); rmdir($root.'/private'); rmdir($root.'/web/uploads'); rmdir($root.'/web'); rmdir($root);
