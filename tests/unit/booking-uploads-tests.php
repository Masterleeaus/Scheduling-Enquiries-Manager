<?php
/**
 * Standalone checks for customer photo uploads (issue #581): which fields take files, how $_FILES is read, the
 * type/size/count checks and the stored file list. No WordPress: the upload and content checks are injected.
 * Run: php tests/unit/booking-uploads-tests.php (exit 1 on any failure). Not shipped in the plugin.
 */
define( 'ABSPATH', __DIR__ . '/' );
function __( $text, $domain = '' ) { return $text; }
function _n( $single, $plural, $number, $domain = '' ) { return 1 === (int) $number ? $single : $plural; }
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }

require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-booking-uploads.php';
$U = 'TZSEM_Booking_Uploads';

$up_fail = 0;
$up_pass = 0;
function up_check( $ok, $name ) {
    global $up_fail, $up_pass;
    if ( $ok ) { $up_pass++; } else { $up_fail++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
}

$is_upload = static function ( $path ) { return 0 === strpos( $path, '/tmp/php' ); };
// Content check stub: the "real" type is encoded in the temp name, so a renamed file can be simulated.
$detect = static function ( $path, $name ) {
    if ( false !== strpos( $path, 'png' ) ) { return 'image/png'; }
    if ( false !== strpos( $path, 'jpeg' ) ) { return 'image/jpeg'; }
    if ( false !== strpos( $path, 'webp' ) ) { return 'image/webp'; }
    return '';
};
$file = static function ( $name, $tmp, $size = 1000, $error = UPLOAD_ERR_OK ) {
    return array( 'name' => $name, 'tmp_name' => $tmp, 'error' => $error, 'size' => $size );
};
$field = static function ( $name, array $props = array() ) {
    return (object) array_merge( array( 'ftype' => 'ffile', 'name' => $name, 'title' => 'Photos of the job' ), $props );
};

/* ---- Fields ---- */
$items = array(
    (object) array( 'ftype' => 'ftext', 'name' => 'fieldname1' ),
    $field( 'fieldname2' ),
    (object) array( 'ftype' => 'ffile', 'name' => '../evil' ),
    (object) array( 'ftype' => 'ffile' ),
    'not an object',
);
up_check( array( 'fieldname2' ) === array_map( static function ( $f ) { return $f->name; }, $U::file_fields( $items ) ), 'F1 only well-named photo fields are read' );
up_check( array() === $U::file_fields( null ), 'F1 a missing form has no photo fields' );

/* ---- Reading $_FILES ---- */
$single = $U::normalize( $file( 'kitchen.jpg', '/tmp/phpA' ) );
up_check( 1 === count( $single ) && 'kitchen.jpg' === $single[0]['name'], 'N1 a single upload is read' );
$multi = $U::normalize( array(
    'name' => array( 'a.jpg', '', 'b.png' ), 'tmp_name' => array( '/tmp/phpA', '', '/tmp/phpB' ),
    'error' => array( UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_OK ), 'size' => array( 10, 0, 20 ),
) );
up_check( 2 === count( $multi ) && 'b.png' === $multi[1]['name'], 'N2 several uploads are read and empty slots skipped' );
up_check( array() === $U::normalize( null ) && array() === $U::normalize( array( 'name' => 'x' ) ), 'N3 a missing or partial entry reads as no files' );
$nested = $U::normalize( array( 'name' => array( array( 'x.jpg' ) ), 'tmp_name' => array( array( '/tmp/phpA' ) ), 'error' => array( array( 0 ) ), 'size' => array( array( 1 ) ) ) );
up_check( 1 === count( $nested ) && ! empty( $nested[0]['invalid'] ), 'N4 a nested (crafted) entry is marked invalid, not read' );

/* ---- One file ---- */
$ok = $U::check( $file( 'Oven Before!.JPEG', '/tmp/phpjpeg1' ), $is_upload, $detect );
up_check( true === $ok['ok'] && 'image/jpeg' === $ok['mime'] && 'jpg' === $ok['ext'], 'C1 a JPEG is accepted and stored as jpg' );
up_check( 'Oven Before.jpg' === $ok['name'], 'C1 the shown name keeps only safe characters' );
up_check( true === $U::check( $file( 'a.png', '/tmp/phppng' ), $is_upload, $detect )['ok'] && true === $U::check( $file( 'a.webp', '/tmp/phpwebp' ), $is_upload, $detect )['ok'], 'C2 PNG and WebP are accepted' );
$refusals = array(
    'type'      => array( $file( 'invoice.pdf', '/tmp/phppdf' ), 'a PDF is not a photo' ),
    'type '     => array( $file( 'shell.php', '/tmp/phppng' ), 'a script name is refused even with image content' ),
    'type  '    => array( $file( 'photo.jpg', '/tmp/phppng' ), 'content that does not match the name is refused' ),
    'type   '   => array( $file( 'photo.png', '/tmp/phptext' ), 'a non-image named .png is refused' ),
    'type    '  => array( $file( 'photo.php.png', '/tmp/phptext' ), 'a double extension with no image inside is refused' ),
    'too_large' => array( $file( 'big.jpg', '/tmp/phpjpeg', TZSEM_Booking_Uploads::MAX_BYTES + 1 ), 'a file over 5 MB is refused' ),
    'too_large ' => array( $file( 'big.jpg', '/tmp/phpjpeg', 0, UPLOAD_ERR_INI_SIZE ), 'a file the server cut off for size is refused as too large' ),
    'empty'     => array( $file( 'zero.jpg', '/tmp/phpjpeg', 0 ), 'an empty file is refused' ),
    'failed'    => array( $file( 'part.jpg', '/tmp/phpjpeg', 10, UPLOAD_ERR_PARTIAL ), 'a partial upload is refused' ),
    'failed '   => array( $file( 'local.jpg', '/etc/passwd' ), 'a path PHP did not receive as an upload is refused' ),
    'invalid'   => array( array( 'invalid' => true ), 'a crafted entry is refused' ),
);
foreach ( $refusals as $code => $case ) {
    $r = $U::check( $case[0], $is_upload, $detect );
    up_check( false === $r['ok'] && trim( $code ) === $r['code'], 'C3 ' . $case[1] );
}
up_check( 5242880 === $U::MAX_BYTES, 'C4 the limit is exactly 5 MB' );
up_check( true === $U::check( $file( 'edge.jpg', '/tmp/phpjpeg', TZSEM_Booking_Uploads::MAX_BYTES ), $is_upload, $detect )['ok'], 'C4 a file of exactly 5 MB is accepted' );
up_check( 'photo.jpg' === $U::display_name( '../../.htaccess', 'jpg' ) && 'photo.png' === $U::display_name( '', 'png' ), 'C5 a name with only unsafe parts becomes "photo"' );
up_check( false === strpos( $U::display_name( '<script>x</script>', 'jpg' ), '<' ), 'C5 markup never survives in a shown name' );

/* ---- A whole submission ---- */
$form = array( (object) array( 'ftype' => 'ftext', 'name' => 'fieldname1' ), $field( 'fieldname2', array( 'multiple' => true ) ), $field( 'fieldname3', array( 'required' => true ) ) );
$files = array(
    'fieldname2_1' => array( 'name' => array( 'a.jpg', 'b.png' ), 'tmp_name' => array( '/tmp/phpjpeg', '/tmp/phppng' ), 'error' => array( 0, 0 ), 'size' => array( 10, 20 ) ),
    'fieldname3_1' => $file( 'c.webp', '/tmp/phpwebp', 30 ),
);
$r = $U::collect( $form, '_1', $files, $is_upload, $detect );
up_check( isset( $r['pending']['fieldname2'], $r['pending']['fieldname3'] ) && 2 === count( $r['pending']['fieldname2'] ), 'S1 every photo field of the form is read, with its own files' );
up_check( 'a.jpg, b.png' === $U::summary( $r['pending']['fieldname2'] ), 'S1 the field keeps a plain list of the photo names' );
$r = $U::collect( $form, '_1', array( 'fieldname2_1' => $files['fieldname2_1'] ), $is_upload, $detect );
up_check( isset( $r['error'] ) && false !== strpos( $r['error'], 'Photos of the job' ), 'S2 a required photo field with no photo is refused by name' );
$r = $U::collect( $form, '_1', array( 'fieldname2_1' => $files['fieldname2_1'] ), $is_upload, $detect, true );
up_check( isset( $r['pending'] ), 'S2 staff adding a booking may leave a required photo out' );
$six = array( 'name' => array_fill( 0, 6, 'p.jpg' ), 'tmp_name' => array_fill( 0, 6, '/tmp/phpjpeg' ), 'error' => array_fill( 0, 6, 0 ), 'size' => array_fill( 0, 6, 10 ) );
$r = $U::collect( $form, '_1', array( 'fieldname2_1' => $six, 'fieldname3_1' => $files['fieldname3_1'] ), $is_upload, $detect );
up_check( isset( $r['error'] ) && false !== strpos( $r['error'], 'up to 5' ), 'S3 more than 5 photos in one field is refused' );
$two = array( 'name' => array( 'a.webp', 'b.webp' ), 'tmp_name' => array( '/tmp/phpwebp', '/tmp/phpwebp' ), 'error' => array( 0, 0 ), 'size' => array( 1, 1 ) );
$r = $U::collect( $form, '_1', array( 'fieldname3_1' => $two ), $is_upload, $detect );
up_check( isset( $r['error'] ) && false !== strpos( $r['error'], '1 photo' ), 'S3 a single-photo field refuses a second photo' );
$bad = array( 'name' => array( 'a.jpg', 'evil.php' ), 'tmp_name' => array( '/tmp/phpjpeg', '/tmp/phptext' ), 'error' => array( 0, 0 ), 'size' => array( 10, 10 ) );
$r = $U::collect( $form, '_1', array( 'fieldname2_1' => $bad, 'fieldname3_1' => $files['fieldname3_1'] ), $is_upload, $detect );
up_check( isset( $r['error'] ) && ! isset( $r['pending'] ), 'S4 one bad file refuses the submission, so nothing is half saved' );
$r = $U::collect( array( (object) array( 'ftype' => 'ftext', 'name' => 'f' ) ), '_1', $files, $is_upload, $detect );
up_check( array() === $r['pending'], 'S5 a form with no photo field ignores any posted files' );

/* ---- Stored list ---- */
$id = str_repeat( 'ab', 16 );
$booking = array( 'tzsem_uploads' => array(
    'fieldname2' => array(
        array( 'id' => $id, 'name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 10 ),
        array( 'id' => '../../wp-config', 'name' => 'x', 'mime' => 'image/jpeg', 'size' => 1 ),
        array( 'id' => $id, 'name' => 'y', 'mime' => 'text/html', 'size' => 1 ),
        'junk',
    ),
    7 => array( array( 'id' => $id, 'name' => 'z', 'mime' => 'image/png', 'size' => 1 ) ),
) );
$refs = $U::refs( $booking );
up_check( array( 'fieldname2' ) === array_keys( $refs ) && 1 === count( $refs['fieldname2'] ), 'R1 only well-formed stored entries are used (no path ids, no other types)' );
up_check( true === $U::valid_id( $id ) && false === $U::valid_id( strtoupper( $id ) ) && false === $U::valid_id( $id . '/' ), 'R2 file ids are exactly 32 lower-case hex characters' );
up_check( array() === $U::refs( null ) && array() === $U::refs( array( 'tzsem_uploads' => 'x' ) ), 'R3 a booking without photos has none' );

echo "Summary (booking-uploads): {$up_pass} passed, {$up_fail} failed" . PHP_EOL;
exit( $up_fail > 0 ? 1 : 0 );
