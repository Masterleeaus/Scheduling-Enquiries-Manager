<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Safe decoder for legacy per-calendar WordPress user access lists.
 */
class TZSEM_Access_List {
    const MAX_SERIALIZED_BYTES = 1048576;
    const MAX_DEPTH = 32;

    /**
     * Decode the legacy serialized list without instantiating stored objects.
     *
     * @param mixed $serialized Serialized access-list value.
     * @return int[] Unique positive WordPress user IDs.
     */
    public static function decode( $serialized ) {
        if ( ! is_string( $serialized ) || '' === $serialized || strlen( $serialized ) > self::MAX_SERIALIZED_BYTES ) {
            return array();
        }

        // A legacy stored value may be damaged: unserialize() then raises a PHP notice (warning on 8.3+) and returns
        // false, which is handled below, so that notice is not reported. allowed_classes=false prevents object instantiation.
        set_error_handler( static function () { return true; } ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to this one call, restored below.
        try {
            $decoded = unserialize( $serialized, array( 'allowed_classes' => false, 'max_depth' => self::MAX_DEPTH ) );
        } catch ( Throwable $error ) {
            $decoded = false;
        } finally {
            restore_error_handler();
        }
        if ( ! is_array( $decoded ) ) {
            return array();
        }

        $ids = array();
        foreach ( $decoded as $candidate ) {
            if ( ! is_int( $candidate ) && ! is_string( $candidate ) ) {
                continue;
            }

            $id = filter_var(
                $candidate,
                FILTER_VALIDATE_INT,
                array( 'options' => array( 'min_range' => 1 ) )
            );
            if ( false === $id ) {
                continue;
            }

            $ids[ $id ] = $id;
        }

        return array_values( $ids );
    }
}
