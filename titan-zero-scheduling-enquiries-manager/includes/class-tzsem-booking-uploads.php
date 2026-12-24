<?php
/**
 * Customer photo uploads on the booking and quote forms (issue #581). GPL-2.0-only.
 *
 * Free and local: files stay on this site and nothing is sent anywhere.
 *   - Only JPEG, PNG and WebP images, checked by content, up to MAX_BYTES each and MAX_FILES per field.
 *   - Requires a dedicated administrator-provisioned non-webroot directory, with no public alias.
 *     Private storage is fail-closed without explicit configuration. Never rely on secret URLs.
 *   - Staff with the plugin's page capability open a file through an authenticated, nonce-checked admin request
 *     for a booking of their own business. No public URL exists.
 *   - Files are kept per booking (b-<keyed hash>) and removed with the booking, by privacy erase, by "delete all",
 *     and on uninstall when the site opts in to deleting its data.
 * The booking record keeps a plain-text summary in the field (file names) and the file list under REFS_KEY.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class TZSEM_Booking_Uploads {
    const FIELD_TYPE   = 'ffile';
    const REFS_KEY     = 'tzsem_uploads';
    const MAX_BYTES    = 5242880; // 5 MB per file.
    const MAX_FILES    = 5;       // Per field, when the field allows several files.
    const DIR_OPTION   = 'tzsem_private_uploads_dir';
    const KEY_OPTION   = 'tzsem_private_uploads_key';
    const ACTION       = 'tzsem_booking_file';
    const RECONCILE    = 'tzsem_booking_photo_reconcile';
    const FILE_SUFFIX  = '.upload';

    /** Allowed types: extension => MIME type. Checked against the file's content, not its name. */
    public static function allowed_types() {
        return array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' );
    }

    public static function register() {
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_download' ) );
        add_action( 'admin_post_' . self::RECONCILE, array( __CLASS__, 'handle_reconcile' ) );
        add_action( 'tzsem_item_deleted', array( __CLASS__, 'delete_for_booking' ), 10, 1 );
    }

    /* ------------------------------------------------------------------
     * Pure checks (no WordPress needed, covered by tests/unit/booking-uploads-tests.php)
     * ---------------------------------------------------------------- */

    /** The ffile fields of a form structure (the decoded field list). */
    public static function file_fields( $form_items ) {
        $out = array();
        foreach ( is_array( $form_items ) ? $form_items : array() as $item ) {
            if ( is_object( $item ) && isset( $item->ftype, $item->name ) && self::FIELD_TYPE === $item->ftype &&
                 is_string( $item->name ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,60}$/D', $item->name ) ) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /** One $_FILES entry, single or multiple, as a list of uploads. Empty slots (no file chosen) are left out. */
    public static function normalize( $entry ) {
        if ( ! is_array( $entry ) || ! isset( $entry['name'], $entry['tmp_name'], $entry['error'], $entry['size'] ) ) { return array(); }
        $list = array();
        if ( is_array( $entry['name'] ) ) {
            foreach ( array_keys( $entry['name'] ) as $i ) {
                $list[] = array(
                    'name'     => $entry['name'][ $i ] ?? '',
                    'tmp_name' => $entry['tmp_name'][ $i ] ?? '',
                    'error'    => $entry['error'][ $i ] ?? UPLOAD_ERR_NO_FILE,
                    'size'     => $entry['size'][ $i ] ?? 0,
                );
            }
        } else {
            $list[] = array( 'name' => $entry['name'], 'tmp_name' => $entry['tmp_name'], 'error' => $entry['error'], 'size' => $entry['size'] );
        }
        $files = array();
        foreach ( $list as $file ) {
            if ( ! is_scalar( $file['name'] ) || ! is_scalar( $file['tmp_name'] ) || ! is_scalar( $file['error'] ) || ! is_scalar( $file['size'] ) ) {
                $files[] = array( 'invalid' => true );
                continue;
            }
            if ( UPLOAD_ERR_NO_FILE === (int) $file['error'] && '' === (string) $file['name'] ) { continue; }
            $files[] = array( 'name' => (string) $file['name'], 'tmp_name' => (string) $file['tmp_name'], 'error' => (int) $file['error'], 'size' => (int) $file['size'] );
        }
        return $files;
    }

    /**
     * Checks one upload. $is_upload( $path ) confirms PHP received it; $detect( $path, $name ) returns the content's
     * MIME type or ''. Returns array( 'ok' => true, 'mime', 'ext', 'name' ) or array( 'ok' => false, 'code' ).
     */
    public static function check( array $file, $is_upload, $detect ) {
        if ( ! empty( $file['invalid'] ) ) { return array( 'ok' => false, 'code' => 'invalid' ); }
        if ( UPLOAD_ERR_INI_SIZE === $file['error'] || UPLOAD_ERR_FORM_SIZE === $file['error'] ) { return array( 'ok' => false, 'code' => 'too_large' ); }
        if ( UPLOAD_ERR_OK !== $file['error'] ) { return array( 'ok' => false, 'code' => 'failed' ); }
        if ( $file['size'] < 1 ) { return array( 'ok' => false, 'code' => 'empty' ); }
        if ( $file['size'] > self::MAX_BYTES ) { return array( 'ok' => false, 'code' => 'too_large' ); }
        if ( '' === $file['tmp_name'] || true !== call_user_func( $is_upload, $file['tmp_name'] ) ) { return array( 'ok' => false, 'code' => 'failed' ); }
        $types = self::allowed_types();
        $ext   = strtolower( (string) pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        if ( ! isset( $types[ $ext ] ) ) { return array( 'ok' => false, 'code' => 'type' ); }
        $mime = (string) call_user_func( $detect, $file['tmp_name'], $file['name'] );
        // The content must be the type the name says: a renamed file or a script with an image name is refused.
        if ( $mime !== $types[ $ext ] ) { return array( 'ok' => false, 'code' => 'type' ); }
        return array( 'ok' => true, 'mime' => $mime, 'ext' => 'jpeg' === $ext ? 'jpg' : $ext, 'name' => self::display_name( $file['name'], $ext ) );
    }

    /** A short, safe name to show staff. Never used as a path. */
    public static function display_name( $name, $ext ) {
        $base = (string) pathinfo( (string) $name, PATHINFO_FILENAME );
        $base = preg_replace( '/[^A-Za-z0-9 ._()-]+/u', '', $base );
        $base = trim( substr( (string) $base, 0, 80 ), " .-" );
        if ( '' === $base ) { $base = 'photo'; }
        return $base . '.' . ( 'jpeg' === $ext ? 'jpg' : $ext );
    }

    /**
     * Checks every file field of a submission. $files is $_FILES; $sequence is the form's field suffix.
     * Returns array( 'error' => message ) or array( 'pending' => array( field => list of checked files ) ).
     */
    public static function collect( $form_items, $sequence, $files, $is_upload, $detect, $admin = false ) {
        $pending = array();
        foreach ( self::file_fields( $form_items ) as $field ) {
            $entry   = is_array( $files ) && isset( $files[ $field->name . $sequence ] ) ? $files[ $field->name . $sequence ] : null;
            $uploads = self::normalize( $entry );
            $title   = isset( $field->title ) && is_scalar( $field->title ) ? trim( wp_strip_all_tags( (string) $field->title ) ) : '';
            $label   = '' !== $title ? $title : __( 'Photos', 'titan-zero-scheduling-enquiries-manager' );
            $limit   = self::allows_several( $field ) ? self::MAX_FILES : 1;
            if ( ! $uploads ) {
                if ( ! $admin && self::is_required( $field ) ) {
                    /* translators: %s: name of the upload field. */
                    return array( 'error' => sprintf( __( 'Please add a photo for %s.', 'titan-zero-scheduling-enquiries-manager' ), $label ) );
                }
                continue;
            }
            if ( count( $uploads ) > $limit ) {
                /* translators: 1: number of files allowed, 2: name of the upload field. */
                return array( 'error' => sprintf( _n( 'You can add %1$d photo for %2$s.', 'You can add up to %1$d photos for %2$s.', $limit, 'titan-zero-scheduling-enquiries-manager' ), $limit, $label ) );
            }
            $checked = array();
            foreach ( $uploads as $upload ) {
                $result = self::check( $upload, $is_upload, $detect );
                if ( ! $result['ok'] ) { return array( 'error' => self::message( $result['code'], $label ) ); }
                $checked[] = array_merge( $result, array( 'tmp_name' => $upload['tmp_name'], 'size' => $upload['size'] ) );
            }
            $pending[ $field->name ] = $checked;
        }
        return array( 'pending' => $pending );
    }

    public static function message( $code, $label ) {
        switch ( $code ) {
            case 'too_large':
                /* translators: 1: name of the upload field, 2: size limit in megabytes. */
                return sprintf( __( 'A photo for %1$s is too large. Each photo can be up to %2$d MB.', 'titan-zero-scheduling-enquiries-manager' ), $label, (int) ( self::MAX_BYTES / 1048576 ) );
            case 'type':
                /* translators: %s: name of the upload field. */
                return sprintf( __( 'A file for %s is not a JPEG, PNG or WebP photo.', 'titan-zero-scheduling-enquiries-manager' ), $label );
            case 'empty':
                /* translators: %s: name of the upload field. */
                return sprintf( __( 'A photo for %s is empty. Please choose it again.', 'titan-zero-scheduling-enquiries-manager' ), $label );
            default:
                /* translators: %s: name of the upload field. */
                return sprintf( __( 'A photo for %s could not be received. Please try again.', 'titan-zero-scheduling-enquiries-manager' ), $label );
        }
    }

    public static function is_required( $field ) {
        $value = is_object( $field ) && isset( $field->required ) ? $field->required : false;
        return true === $value || 1 === $value || 'true' === $value || '1' === $value;
    }

    public static function allows_several( $field ) {
        $value = is_object( $field ) && isset( $field->multiple ) ? $field->multiple : false;
        return true === $value || 1 === $value || 'true' === $value || '1' === $value;
    }

    /** Plain-text summary kept in the field itself, so emails, lists and exports show which photos came in. */
    public static function summary( array $checked ) {
        $names = array();
        foreach ( $checked as $file ) { $names[] = (string) $file['name']; }
        return implode( ', ', $names );
    }

    public static function valid_id( $id ) {
        return is_string( $id ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $id );
    }

    /** The stored file list of a booking: field => list of refs, only well-formed entries. */
    public static function refs( $booking ) {
        $out = array();
        $raw = is_array( $booking ) && isset( $booking[ self::REFS_KEY ] ) && is_array( $booking[ self::REFS_KEY ] ) ? $booking[ self::REFS_KEY ] : array();
        $types = array_unique( array_values( self::allowed_types() ) );
        foreach ( $raw as $field => $list ) {
            if ( ! is_string( $field ) || ! is_array( $list ) ) { continue; }
            foreach ( $list as $ref ) {
                if ( is_array( $ref ) && self::valid_id( $ref['id'] ?? null ) && is_string( $ref['name'] ?? null ) &&
                     in_array( $ref['mime'] ?? null, $types, true ) && is_int( $ref['size'] ?? null ) ) {
                    $out[ $field ][] = $ref;
                }
            }
        }
        return $out;
    }

    /** Strict receipt inventory: privacy/recovery must not silently omit malformed stored files. */
    public static function receipt_refs( $booking ) {
        if ( ! is_array( $booking ) ) { return false; }
        if ( ! array_key_exists( self::REFS_KEY, $booking ) ) { return array(); }
        $raw = $booking[ self::REFS_KEY ];
        if ( ! is_array( $raw ) ) { return false; }
        $refs = self::refs( $booking );
        $seen = array();
        foreach ( $raw as $field => $list ) {
            if ( ! is_string( $field ) || ! is_array( $list ) || count( $list ) !== count( $refs[ $field ] ?? array() ) ) { return false; }
            foreach ( $refs[ $field ] ?? array() as $ref ) {
                if ( isset( $seen[ $ref['id'] ] ) || ! is_string( $ref['sha256'] ?? null ) ||
                    1 !== preg_match( '/^[a-f0-9]{64}$/D', $ref['sha256'] ) || $ref['size'] < 1 || $ref['size'] > self::MAX_BYTES ) { return false; }
                $seen[ $ref['id'] ] = true;
            }
        }
        return $refs;
    }

    /* ------------------------------------------------------------------
     * Storage
     * ---------------------------------------------------------------- */

    /** Absolute path of the private folder, created with its deny files on first use. '' when unavailable. */
    public static function base_dir( $create = true ) {
        if ( ! defined( 'TZSEM_PRIVATE_UPLOAD_ROOT' ) || ! function_exists( 'wp_upload_dir' ) || ! function_exists( 'get_option' ) ) { return ''; }
        $configured = TZSEM_PRIVATE_UPLOAD_ROOT;
        if ( ! is_string( $configured ) || '' === $configured || ! is_dir( $configured ) || is_link( $configured ) ) { return ''; }
        $root = realpath( $configured );
        $uploads = wp_upload_dir( null, false );
        // A deployment administrator must provision a dedicated non-public directory. Refuse uncertain web roots.
        $docroot = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) && '' !== $_SERVER['DOCUMENT_ROOT'] ? realpath( $_SERVER['DOCUMENT_ROOT'] ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- filesystem comparison, not rendered.
        $declared = defined( 'TZSEM_PRIVATE_UPLOAD_WEB_ROOT' ) && is_string( TZSEM_PRIVATE_UPLOAD_WEB_ROOT ) ? realpath( TZSEM_PRIVATE_UPLOAD_WEB_ROOT ) : false;
        if ( false === $docroot && false === $declared ) { return ''; }
        if ( defined( 'TZSEM_PRIVATE_UPLOAD_WEB_ROOT' ) && false === $declared ) { return ''; }
        $public = array( realpath( ABSPATH ), false !== $docroot ? $docroot : $declared, isset( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false );
        if ( false !== $declared ) { $public[] = $declared; }
        if ( false === $root || DIRECTORY_SEPARATOR === $root ) { return ''; }
        foreach ( $public as $dir ) {
            if ( false === $dir || $root === $dir || 0 === strpos( $root, $dir . DIRECTORY_SEPARATOR ) || 0 === strpos( $dir, $root . DIRECTORY_SEPARATOR ) ) { return ''; }
        }
        $name = get_option( self::DIR_OPTION, '' );
        if ( ! is_string( $name ) || 1 !== preg_match( '/^tzsem-private-[a-z0-9]{24}$/D', $name ) ) {
            if ( ! $create || '' !== $name ) { return ''; }
            add_option( self::DIR_OPTION, 'tzsem-private-' . strtolower( wp_generate_password( 24, false, false ) ), '', false );
            $name = get_option( self::DIR_OPTION, '' );
            if ( ! is_string( $name ) || 1 !== preg_match( '/^tzsem-private-[a-z0-9]{24}$/D', $name ) ) { return ''; }
        }
        // Never silently switch an existing public-root store to empty private storage.
        if ( is_dir( rtrim( $uploads['basedir'], '/\\' ) . '/' . $name ) ) { return ''; }
        $dir = $root . '/' . $name;
        if ( is_link( $dir ) || ( $create && ! self::protect( $dir ) ) ) { return ''; }
        if ( realpath( $dir ) !== $dir ) { return ''; }
        return $dir;
    }

    /** Per-site secret for booking folder names. '' when it does not exist and $create is false. */
    private static function key( $create = true ) {
        $key = get_option( self::KEY_OPTION, '' );
        if ( is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $key ) ) { return $key; }
        if ( ! $create ) { return ''; }
        if ( '' !== $key ) { return ''; }
        add_option( self::KEY_OPTION, bin2hex( random_bytes( 32 ) ), '', false );
        $key = get_option( self::KEY_OPTION, '' );
        return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $key ) ? $key : '';
    }

    /** Creates a folder with deny rules for Apache and IIS and empty index pages. Returns false when it cannot. */
    private static function protect( $dir ) {
        if ( is_link( $dir ) || ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) || realpath( $dir ) !== $dir ) { return false; }
        $files = array(
            '.htaccess'  => "# Scheduling & Enquiries Manager private uploads.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
            'index.php'  => "<?php\n// Silence is golden.\n",
            'index.html' => '',
        );
        foreach ( $files as $file => $content ) {
            $path = $dir . '/' . $file;
            if ( ! file_exists( $path ) && false === @file_put_contents( $path, $content ) ) { return false; } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small fixed protection files in the plugin's own private folder.
        }
        return true;
    }

    /** A booking's folder: a keyed hash of its number, never the number itself. '' when there is no key. */
    private static function booking_dir( $base, $booking_id, $create_key = false ) {
        $key = self::key( $create_key );
        if ( '' === $key || (int) $booking_id < 1 ) { return ''; }
        return $base . '/b-' . substr( hash_hmac( 'sha256', 'booking|' . (int) $booking_id, $key ), 0, 32 );
    }

    /**
     * Moves the checked files into a staging folder before the booking is saved. Returns array( 'token', 'refs' )
     * or null when any file cannot be stored (nothing is left behind).
     */
    public static function stage( array $pending, $mover = null ) {
        if ( ! $pending ) { return array( 'token' => '', 'refs' => array() ); }
        $base = self::base_dir();
        if ( '' === $base ) { return null; }
        $token = bin2hex( random_bytes( 16 ) );
        $dir   = $base . '/staging/' . $token;
        if ( ! self::protect( $base . '/staging' ) || ! self::protect( $dir ) ) {
            self::remove_tree( $dir );
            return null;
        }
        $refs = array();
        foreach ( $pending as $field => $files ) {
            foreach ( $files as $file ) {
                $id   = bin2hex( random_bytes( 16 ) );
                $path = $dir . '/' . $id . self::FILE_SUFFIX;
                $hash = hash_file( 'sha256', $file['tmp_name'] );
                if ( ! is_string( $hash ) || ! self::move( $file['tmp_name'], $path, $mover ) || ! is_file( $path ) || is_link( $path ) || ! hash_equals( $hash, (string) hash_file( 'sha256', $path ) ) || (int) $file['size'] !== filesize( $path ) ) {
                    self::remove_tree( $dir );
                    return null;
                }
                $refs[ (string) $field ][] = array(
                    'id' => $id, 'name' => (string) $file['name'], 'mime' => (string) $file['mime'], 'size' => (int) $file['size'],
                    'sha256' => (string) hash_file( 'sha256', $path ), 'added' => gmdate( 'Y-m-d H:i:s' ),
                );
            }
        }
        return array( 'token' => $token, 'refs' => $refs );
    }

    /** Copy a genuine PHP upload straight into the dedicated private root, without media upload hooks.
     * PHP removes its own request temp file. The explicit mover argument is used only by isolated fixtures.
     */
    private static function move( $from, $to, $mover = null ) {
        if ( file_exists( $to ) || is_link( $to ) ) { return false; }
        $ok = is_callable( $mover ) ? (bool) call_user_func( $mover, $from, $to ) :
            ( is_uploaded_file( $from ) && copy( $from, $to ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- direct private upload, never expose customer image bytes to public media hooks.
        if ( $ok ) { @chmod( $to, 0640 ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- private permissions.
        return $ok;
    }

    /** Serialize finalization and erasure for the same booking; lock names reveal no booking identifiers. */
    private static function with_booking_lock( $base, $booking_id, $callback ) {
        $key = self::key( true );
        if ( '' === $base || '' === $key || (int) $booking_id < 1 || ! self::protect( $base . '/locks' ) ) { return false; }
        $lock = $base . '/locks/' . hash_hmac( 'sha256', 'receipt|' . (int) $booking_id, $key ) . '.lock';
        if ( is_link( $lock ) ) { return false; }
        $handle = fopen( $lock, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- local private coordination lock.
        if ( false === $handle ) { return false; }
        try {
            if ( ! flock( $handle, LOCK_EX ) ) { return false; }
            try { return call_user_func( $callback ); }
            finally { flock( $handle, LOCK_UN ); }
        } finally { fclose( $handle ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- close local lock.
    }

    /** After the booking is saved, the staged files become that booking's files. */
    public static function commit( $token, $booking_id, array $refs, $repair_conflict = false ) {
        $booking_id = (int) $booking_id;
        if ( '' === $token || $booking_id < 1 || 1 !== preg_match( '/^[a-f0-9]{32}$/D', (string) $token ) ) { return false; }
        $base = self::base_dir();
        return self::with_booking_lock( $base, $booking_id, static function () use ( $base, $token, $booking_id, $refs, $repair_conflict ) {
            return self::commit_locked( $base, $token, $booking_id, $refs, $repair_conflict );
        } );
    }

    private static function commit_locked( $base, $token, $booking_id, array $refs, $repair_conflict ) {
        $from = $base . '/staging/' . $token;
        $to   = self::booking_dir( $base, $booking_id, true );
        if ( '' === $to || ! is_dir( $from ) ) { return false; }
        if ( ! self::protect( $to ) || realpath( $from ) !== $from ) { return false; }
        // Keep any unfinalized bytes for an operator/retry. Never delete staged data on a partial move.
        foreach ( $refs as $list ) {
            foreach ( $list as $ref ) {
                if ( ! self::valid_id( $ref['id'] ?? null ) || ! is_string( $ref['sha256'] ?? null ) ) { return false; }
                $src = $from . '/' . $ref['id'] . self::FILE_SUFFIX;
                $dst = $to . '/' . $ref['id'] . self::FILE_SUFFIX;
                if ( $repair_conflict && is_file( $dst ) && ! is_link( $dst ) &&
                    ! hash_equals( $ref['sha256'], (string) hash_file( 'sha256', $dst ) ) &&
                    is_file( $src ) && ! is_link( $src ) && filesize( $src ) === $ref['size'] &&
                    hash_equals( $ref['sha256'], (string) hash_file( 'sha256', $src ) ) ) {
                    // Explicit owner recovery only: retain the mismatched private bytes for investigation/erasure.
                    $quarantine = $to . '/quarantine';
                    if ( ! self::protect( $quarantine ) || ! @rename( $dst, $quarantine . '/' . $ref['id'] . '-' . bin2hex( random_bytes( 16 ) ) . self::FILE_SUFFIX ) ) { return false; } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- exact private receipt only.
                }
                if ( ! file_exists( $dst ) ) {
                    if ( is_link( $src ) || ! is_file( $src ) || ! hash_equals( $ref['sha256'], (string) hash_file( 'sha256', $src ) ) ||
                        ! @rename( $src, $dst ) ) { return false; } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- private same-filesystem move.
                }
                if ( is_link( $dst ) || ! is_file( $dst ) || ! hash_equals( $ref['sha256'], (string) hash_file( 'sha256', $dst ) ) || filesize( $dst ) !== $ref['size'] ) { return false; }
            }
        }
        if ( glob( $from . '/*' . self::FILE_SUFFIX ) ) { return false; }
        self::remove_tree( $from );
        return true;
    }

    /** Exact private source for a confirmed booking's recorded receipt (final or retained stage). */
    public static function receipt_path( $booking_id, $booking, array $ref ) {
        if ( ! self::valid_id( $ref['id'] ?? null ) || ! is_string( $ref['sha256'] ?? null ) ||
            ! is_int( $ref['size'] ?? null ) || $ref['size'] < 1 || $ref['size'] > self::MAX_BYTES ) { return ''; }
        $paths = array( self::file_path( $booking_id, $ref['id'] ) );
        $base = self::base_dir( false );
        $token = is_array( $booking ) ? ( $booking['tzsem_upload_stage'] ?? '' ) : '';
        if ( '' !== $base && self::valid_id( $token ) ) {
            $dir = $base . '/staging/' . $token;
            if ( realpath( $dir ) === $dir ) { $paths[] = $dir . '/' . $ref['id'] . self::FILE_SUFFIX; }
        }
        foreach ( $paths as $path ) {
            if ( '' !== $path && ! is_link( $path ) && realpath( $path ) === $path &&
                is_file( $path ) && filesize( $path ) === $ref['size'] && hash_equals( $ref['sha256'], (string) hash_file( 'sha256', $path ) ) ) { return $path; }
        }
        return '';
    }

    /** Read and authorize on a live owner-scoped row, never from a request-supplied receipt. */
    public static function reconcile_booking( $booking_raw, $nonce, $apply = false ) {
        if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'tz_sem_access' ) ) { return array( 'ok' => false, 'status' => 403 ); }
        $id = is_scalar( $booking_raw ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $booking_raw ) ? (int) $booking_raw : 0;
        if ( $id < 1 || ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, self::RECONCILE . '_' . $id ) ) { return array( 'ok' => false, 'status' => 403 ); }
        $company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
        if ( $company < 1 ) { return array( 'ok' => false, 'status' => 403 ); }
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, posted_data FROM %i WHERE id=%d AND company_id=%d', $wpdb->prefix . TZSEM_Tables::BOOKINGS, $id, $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live scoped record.
        if ( ! is_object( $row ) || (int) $row->id !== $id ) { return array( 'ok' => false, 'status' => 404 ); }
        $booking = TZSEM_Stored_Data::decode_booking( (string) $row->posted_data );
        $refs = self::receipt_refs( $booking );
        $token = $booking['tzsem_upload_stage'] ?? '';
        if ( ! $refs || ! self::valid_id( $token ) ) { return array( 'ok' => false, 'status' => 404 ); }
        $all_final = true;
        foreach ( $refs as $list ) {
            foreach ( $list as $ref ) {
                $path = self::receipt_path( $id, $booking, $ref );
                if ( '' === $path ) { return array( 'ok' => false, 'status' => 409 ); }
                $all_final = $all_final && $path === self::file_path( $id, $ref['id'] );
            }
        }
        if ( ! $apply || $all_final ) { return array( 'ok' => true, 'status' => 200, 'complete' => $all_final ); }
        // Finalization never writes a booking or triggers confirmations; a conflicting destination is quarantined, never overwritten.
        $complete = self::commit( $token, $id, $refs, true );
        return array( 'ok' => $complete, 'status' => $complete ? 200 : 409, 'complete' => $complete );
    }

    public static function handle_reconcile() {
        $post = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false );
        $request = $post ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- each value is sanitized below and the nonce is verified before anything is read or changed.
        $id = isset( $request['booking'] ) && is_scalar( $request['booking'] ) ? sanitize_text_field( wp_unslash( (string) $request['booking'] ) ) : '';
        $nonce = isset( $request['_wpnonce'] ) && is_string( $request['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $request['_wpnonce'] ) ) : '';
        // Reject untrusted direct entry before the scoped helper revalidates the same authority.
        if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'tz_sem_access' ) ||
             ! preg_match( '/^[1-9][0-9]{0,18}$/D', $id ) || ! wp_verify_nonce( $nonce, self::RECONCILE . '_' . (int) $id ) ) {
            wp_die( esc_html__( 'Photo receipt review is not authorised.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        $result = self::reconcile_booking( $id, $nonce, $post );
        if ( empty( $result['ok'] ) ) { wp_die( esc_html__( 'The exact receipt could not be verified or finalized. No booking was created. Preserve the staged photos and contact the administrator.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => (int) $result['status'] ) ); }
        if ( ! empty( $result['complete'] ) ) { wp_die( esc_html__( 'The photo receipt is complete. No booking was created or resent.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 200 ) ); }
        $html = '<p>' . esc_html__( 'Finalize only the exact staged photos for this existing booking. Conflicting private files are retained in quarantine. This does not create a booking or send notifications.', 'titan-zero-scheduling-enquiries-manager' ) . '</p><form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post"><input type="hidden" name="action" value="' . esc_attr( self::RECONCILE ) . '"><input type="hidden" name="booking" value="' . esc_attr( $id ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '"><button type="submit">' . esc_html__( 'Finalize exact photo receipt', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
        wp_die( $html, '', array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every interpolated value is escaped at construction.
    }

    /** Erase exact booking-owned final and staged directories before removing the authoritative row. */
    public static function erase_receipt( $booking_id, $booking ) {
        if ( ! is_array( $booking ) ) { return false; }
        $token = $booking['tzsem_upload_stage'] ?? '';
        $refs = self::receipt_refs( $booking );
        if ( false === $refs ) { return false; }
        if ( ! $refs && '' === $token ) { return true; }
        $base = self::base_dir( false );
        if ( '' === $base || ( '' !== $token && ! self::valid_id( $token ) ) ) { return false; }
        return self::with_booking_lock( $base, $booking_id, static function () use ( $base, $booking_id, $token ) {
            return self::erase_locked( $base, $booking_id, $token );
        } );
    }

    private static function erase_locked( $base, $booking_id, $token ) {
        $dir = self::booking_dir( $base, $booking_id );
        if ( '' === $dir && '' === $token ) { return false; }
        $paths = array();
        if ( '' !== $dir ) { $paths[] = $dir; }
        if ( '' !== $token ) { $paths[] = $base . '/staging/' . $token; }
        foreach ( $paths as $path ) {
            if ( is_link( $path ) ) { return false; }
            if ( file_exists( $path ) ) { self::remove_tree( $path ); }
            clearstatcache( true, $path );
            if ( file_exists( $path ) || is_link( $path ) ) { return false; }
        }
        return true;
    }

    /** A failed save leaves no file behind. */
    public static function discard( $token ) {
        if ( 1 !== preg_match( '/^[a-f0-9]{32}$/D', (string) $token ) ) { return; }
        $base = self::base_dir( false );
        if ( '' !== $base ) { self::remove_tree( $base . '/staging/' . $token ); }
    }

    /** Path of one stored file, or '' when it is missing or outside the private folder. */
    public static function file_path( $booking_id, $id ) {
        if ( ! self::valid_id( $id ) || (int) $booking_id < 1 ) { return ''; }
        $base = self::base_dir( false );
        $dir  = '' !== $base ? self::booking_dir( $base, $booking_id ) : '';
        if ( '' === $dir ) { return ''; }
        $path = $dir . '/' . $id . self::FILE_SUFFIX;
        $real = realpath( $path );
        return ( ! is_link( $path ) && false !== $real && realpath( $dir ) === $dir && $real === $path && is_file( $real ) ) ? $real : '';
    }

    /** Removes one booking's files. Runs on tzsem_item_deleted, after a delete or a privacy erase. */
    public static function delete_for_booking( $booking_id ) {
        $booking_id = (int) $booking_id;
        if ( $booking_id < 1 ) { return; }
        $base = self::base_dir( false );
        $dir  = '' !== $base ? self::booking_dir( $base, $booking_id ) : '';
        if ( '' !== $dir ) { self::remove_tree( $dir ); }
    }

    /** Where a booking's photos are kept, for tests and diagnostics. '' when the folder cannot be named. */
    public static function booking_folder( $booking_id ) {
        $base = self::base_dir( false );
        return '' !== $base ? self::booking_dir( $base, $booking_id ) : '';
    }

    /** Removes the files of several bookings, for deletes that bypass tzsem_item_deleted. */
    public static function delete_for_bookings( array $booking_ids ) {
        foreach ( $booking_ids as $id ) { self::delete_for_booking( $id ); }
    }

    /** Uninstall with data deletion: the whole private folder goes. */
    public static function delete_all() {
        // An unavailable configured/legacy store must not lose its key or booking identity during uninstall.
        if ( '' === get_option( self::DIR_OPTION, '' ) ) { return true; }
        $base = self::base_dir( false );
        if ( '' === $base ) { return false; }
        self::remove_tree( $base );
        clearstatcache( true, $base );
        return ! file_exists( $base ) && ! is_link( $base );
    }

    /** Deletes a folder inside the private folder, and only there. */
    private static function remove_tree( $dir ) {
        $base = self::base_dir( false );
        $root = '' !== $base ? realpath( $base ) : false;
        $real = realpath( (string) $dir );
        if ( is_link( $dir ) || false === $root || false === $real || ( $real !== $root && 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) ) { return; }
        $items = scandir( $real );
        foreach ( is_array( $items ) ? $items : array() as $item ) {
            if ( '.' === $item || '..' === $item ) { continue; }
            $path = $real . DIRECTORY_SEPARATOR . $item;
            if ( is_dir( $path ) && ! is_link( $path ) ) {
                self::remove_tree( $path );
            } else {
                unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- delete only the verified private path; no external media filter may redirect deletion.
            }
        }
        @rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the folder may already be gone.
    }

    /** Content type of a file from what it holds; '' when unknown. */
    public static function detect_mime( $path, $name ) {
        $types = self::allowed_types();
        if ( function_exists( 'wp_check_filetype_and_ext' ) ) {
            $check = wp_check_filetype_and_ext( $path, $name, $types );
            // WordPress reads the real image type and blanks ext/type when the content and the name disagree.
            if ( empty( $check['type'] ) || ! in_array( $check['type'], $types, true ) ) { return ''; }
        }
        $info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a non-image is refused, not reported as a warning.
        if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) || empty( $info['mime'] ) ) { return ''; }
        return in_array( $info['mime'], $types, true ) ? (string) $info['mime'] : '';
    }

    /* ------------------------------------------------------------------
     * Staff access
     * ---------------------------------------------------------------- */

    public static function download_url( $booking_id, $id ) {
        return add_query_arg( array(
            'action'   => self::ACTION,
            'booking'  => (int) $booking_id,
            'file'     => $id,
            '_wpnonce' => wp_create_nonce( self::ACTION . '_' . (int) $booking_id . '_' . $id ),
        ), admin_url( 'admin-post.php' ) );
    }

    /** Links for one booking's photos, for the staff booking list. Escaped HTML, '' when there are none. */
    public static function admin_links( $booking_id, $booking ) {
        $refs = self::refs( $booking );
        if ( ! $refs ) { return ''; }
        $links = array();
        foreach ( $refs as $list ) {
            foreach ( $list as $ref ) {
                $links[] = '<a href="' . esc_url( self::download_url( $booking_id, $ref['id'] ) ) . '">' . esc_html( $ref['name'] ) . '</a>';
            }
        }
        if ( current_user_can( 'manage_options' ) && self::valid_id( $booking['tzsem_upload_stage'] ?? null ) ) {
            $url = add_query_arg( array( 'action' => self::RECONCILE, 'booking' => (int) $booking_id, '_wpnonce' => wp_create_nonce( self::RECONCILE . '_' . (int) $booking_id ) ), admin_url( 'admin-post.php' ) );
            $links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Review photo receipt', 'titan-zero-scheduling-enquiries-manager' ) . '</a>';
        }
        return '<div class="tzsem-booking-files"><span class="dashicons dashicons-format-image" aria-hidden="true"></span> ' .
            esc_html__( 'Photos:', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . implode( ', ', $links ) . '</div>';
    }

    /**
     * Resolves a staff request to one stored file, or a refusal. Kept apart from the response so it can be tested.
     * Returns array( 'ok' => true, 'path', 'ref' ) or array( 'ok' => false, 'status' ).
     */
    public static function authorize( $booking_raw, $id, $nonce ) {
        if ( ! is_user_logged_in() || ! current_user_can( 'tz_sem_access' ) ) { return array( 'ok' => false, 'status' => 403 ); }
        $booking_id = is_scalar( $booking_raw ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $booking_raw ) ? (int) $booking_raw : 0;
        if ( $booking_id < 1 || ! self::valid_id( $id ) || ! is_string( $nonce ) ||
             ! wp_verify_nonce( $nonce, self::ACTION . '_' . $booking_id . '_' . $id ) ) { return array( 'ok' => false, 'status' => 403 ); }
        $company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
        if ( $company < 1 ) { return array( 'ok' => false, 'status' => 403 ); }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live booking row; must not be served from a cache.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, posted_data FROM %i WHERE id=%d AND company_id=%d', $wpdb->prefix . TZSEM_Tables::BOOKINGS, $booking_id, $company ) );
        if ( ! is_object( $row ) || (int) $row->id !== $booking_id ) { return array( 'ok' => false, 'status' => 404 ); }
        $booking = class_exists( 'TZSEM_Stored_Data' ) ? TZSEM_Stored_Data::decode_booking( (string) $row->posted_data ) : null;
        $refs = self::receipt_refs( $booking );
        if ( false === $refs ) { return array( 'ok' => false, 'status' => 404 ); }
        foreach ( $refs as $list ) {
            foreach ( $list as $ref ) {
                if ( hash_equals( $ref['id'], $id ) ) {
                    $path = self::file_path( $booking_id, $id );
                    if ( '' === $path || ! is_string( $ref['sha256'] ?? null ) ||
                        ! hash_equals( $ref['sha256'], (string) hash_file( 'sha256', $path ) ) ||
                        $ref['size'] !== filesize( $path ) ) { return array( 'ok' => false, 'status' => 404 ); }
                    return array( 'ok' => true, 'path' => $path, 'ref' => $ref );
                }
            }
        }
        return array( 'ok' => false, 'status' => 404 );
    }

    public static function handle_download() {
        $booking = isset( $_GET['booking'] ) ? sanitize_text_field( wp_unslash( $_GET['booking'] ) ) : '';
        $file    = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
        $nonce   = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
        // Capability and a nonce bound to this booking and this file, before anything is read.
        if ( ! current_user_can( 'tz_sem_access' ) || ! self::valid_id( $file ) ||
             ! wp_verify_nonce( $nonce, self::ACTION . '_' . absint( $booking ) . '_' . $file ) ) {
            wp_die( esc_html__( 'This photo is not available.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        // authorize() repeats those checks and scopes the booking to the current business.
        $result = self::authorize( $booking, $file, $nonce );
        if ( empty( $result['ok'] ) ) {
            wp_die( esc_html__( 'This photo is not available.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => (int) $result['status'] ) );
        }
        nocache_headers();
        header( 'Content-Type: ' . $result['ref']['mime'] );
        header( 'Content-Length: ' . (string) filesize( $result['path'] ) );
        header( 'Content-Disposition: attachment; filename="' . str_replace( array( '"', "\r", "\n" ), '', $result['ref']['name'] ) . '"' );
        header( 'X-Content-Type-Options: nosniff' );
        header( "Content-Security-Policy: default-src 'none'; sandbox" );
        readfile( $result['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a verified private file to an authorised staff member.
        exit;
    }

    /** Privacy export rows for one booking's photos (name, type and size; the files stay with staff). */
    public static function export_items( $booking ) {
        $items = array();
        foreach ( self::refs( $booking ) as $list ) {
            foreach ( $list as $ref ) {
                $items[] = array(
                    'name'  => __( 'Uploaded photo', 'titan-zero-scheduling-enquiries-manager' ),
                    'value' => sprintf( '%s (%s, %s)', $ref['name'], $ref['mime'], size_format( $ref['size'] ) ),
                );
            }
        }
        return $items;
    }
}
