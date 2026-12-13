<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom tables. Live availability must not be served from cache; values are bound with prepare() and %i placeholders.
/**
 * Reservation snapshot for guided booking (issue #533, owner decision 6; section #441).
 *
 * Builds the complete, company-scoped reservation list that TZSEM_Guided_Booking::propose() and ::submit() need,
 * from the plugin's own stored bookings and any active slot holds. It only reads. The guided panel uses the
 * snapshot to propose times; a booking is still written only by the existing booking path, after the customer's
 * explicit confirmation with the existing confirmation token.
 *
 * Rules:
 *  - Only this company's rows are read, from this site's tables ($wpdb->prefix). A row that names another company
 *    is left out.
 *  - Cancelled, cancelled-by-customer and rejected appointments do not block a time. Any other status blocks it,
 *    as in TZSEM_Scheduling (unknown statuses are treated as taken).
 *  - Holds block a time only while their state is "held" and they have not expired.
 *  - A stored appointment blocks every catalogue resource that lists its service ID (plus resources that serve
 *    every service). When its service is not in the catalogue, it blocks every resource. Stored bookings have no
 *    resource column, so this errs towards offering fewer times, never a taken one.
 *  - Stored times are local wall-clock times in the site time zone; they are converted to UTC instants.
 *  - Appointments that ended more than two days ago are left out (the longest resource buffer is one day). The
 *    form gate refuses times in the past, so these rows can never decide a slot.
 *  - When anything cannot be read completely (a query error, an unreadable stored booking or hold, too many
 *    rows for the engine), the result is null, so guided booking fails closed: no times and no confirmation.
 *
 * build() is pure and covered by standalone unit tests. for_company() adds the database reads.
 * GPL-2.0-only.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-resource-availability.php';
require_once __DIR__ . '/class-tzsem-stored-data.php';
require_once __DIR__ . '/class-tzsem-public-slot-records.php';
require_once __DIR__ . '/class-tzsem-slot-holds.php';
require_once __DIR__ . '/class-tzsem-tables.php';

final class TZSEM_Guided_Booking_Reservations {
    /** Appointment statuses that free their time. Matches TZSEM_Scheduling::occupied(). */
    const RELEASED = array( 'Cancelled', 'Cancelled by customer', 'Rejected' );

    /** Appointments that ended before now minus this many seconds cannot affect a future slot. */
    const LOOKBACK_SECONDS = 172800;

    const PAGE_SIZE = 250;

    /**
     * Snapshot for one company, read from this site's stored bookings and slot holds.
     *
     * @param int   $company_id Company the request is scoped to (from the request's tenant, never a posted field).
     * @param mixed $catalog    The company's saved resource catalogue.
     * @return array|null Reservation rows for TZSEM_Slot_Search, or null when they cannot be read completely.
     */
    public static function for_company( $company_id, $catalog ) {
        $company = is_int( $company_id ) ? $company_id : ( is_string( $company_id ) && ctype_digit( $company_id ) ? (int) $company_id : 0 );
        if ( $company < 1 ) { return null; }
        try {
            $now      = time();
            $bookings = self::read_bookings( $company );
            if ( null === $bookings ) { return null; }
            $holds = self::read_holds( $company, $now );
            if ( null === $holds ) { return null; }
            $zone = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
            return self::build( $company, $catalog, $bookings, $holds, $zone, $now );
        } catch ( Throwable $e ) {
            return null;
        }
    }

    /**
     * Pure snapshot builder.
     *
     * @param int          $company_id   Company the snapshot is for.
     * @param mixed        $catalog      Resource catalogue (validated here).
     * @param mixed        $booking_rows Stored booking rows (objects or arrays with id, company_id, posted_data).
     * @param mixed        $hold_rows    Slot hold rows (objects or arrays with the tz_slot_holds columns).
     * @param DateTimeZone $zone         Time zone of the stored booking dates and slots.
     * @param int          $now          Current Unix time.
     * @return array|null Reservation rows, or null when any input cannot be read completely.
     */
    public static function build( $company_id, $catalog, $booking_rows, $hold_rows, DateTimeZone $zone, $now ) {
        $company = (int) $company_id;
        if ( $company < 1 || ! is_int( $now ) || ! is_array( $booking_rows ) || ! is_array( $hold_rows ) ) { return null; }
        try {
            $catalog = TZSEM_Resource_Catalog::validate( $catalog );
        } catch ( Throwable $e ) {
            return null;
        }
        $all = array();
        foreach ( $catalog['resources'] as $resource ) { $all[] = $resource['id']; }
        $floor = $now - self::LOOKBACK_SECONDS;
        $out   = array();

        foreach ( $booking_rows as $raw ) {
            $row = self::row( $raw );
            if ( null === $row ) { return null; }
            $id = self::positive_id( isset( $row['id'] ) ? $row['id'] : null );
            if ( 0 === $id ) { return null; }
            if ( array_key_exists( 'company_id', $row ) && self::positive_id( $row['company_id'] ) !== $company ) { continue; }
            if ( ! isset( $row['posted_data'] ) || ! is_string( $row['posted_data'] ) ) { return null; }
            $data = TZSEM_Stored_Data::decode_booking( $row['posted_data'] );
            if ( ! is_array( $data ) ) { return null; }
            if ( ! array_key_exists( 'apps', $data ) ) { continue; } // A contact-only submission books no time.
            if ( ! TZSEM_Public_Slot_Records::valid_booking_payload( $data ) ) { return null; }
            foreach ( array_values( $data['apps'] ) as $index => $app ) {
                $status = isset( $app['cancelled'] ) ? $app['cancelled'] : '';
                if ( in_array( $status, self::RELEASED, true ) ) { continue; }
                $interval = self::interval( $app['date'], $app['slot'], $zone );
                if ( null === $interval ) { return null; }
                if ( $interval[1] <= $floor ) { continue; }
                $quantity = isset( $app['quant'] ) && is_numeric( $app['quant'] ) ? (int) $app['quant'] : 1;
                $quantity = max( 1, min( 10000, $quantity ) );
                foreach ( self::resources_for( isset( $app['sid'] ) ? $app['sid'] : '', $catalog, $all ) as $resource_id ) {
                    $out[] = array(
                        'id'          => 'b' . $id . '-' . $index,
                        'resource_id' => $resource_id,
                        'quantity'    => $quantity,
                        'status'      => 'confirmed',
                        'start'       => gmdate( 'Y-m-d\TH:i:s\Z', $interval[0] ),
                        'end'         => gmdate( 'Y-m-d\TH:i:s\Z', $interval[1] ),
                    );
                }
            }
        }

        $known = array_flip( $all );
        foreach ( $hold_rows as $raw ) {
            $row = self::row( $raw );
            if ( null === $row ) { return null; }
            $id = self::positive_id( isset( $row['id'] ) ? $row['id'] : null );
            if ( 0 === $id ) { return null; }
            if ( ! isset( $row['company_id'] ) || (string) $row['company_id'] !== (string) $company ) { continue; }
            if ( ! isset( $row['state'] ) || 'held' !== $row['state'] ) { continue; }
            $expires = self::utc_datetime( isset( $row['expires_at'] ) ? $row['expires_at'] : null );
            if ( null === $expires ) { return null; }
            if ( $expires <= $now ) { continue; } // An expired hold no longer blocks the time.
            $payload = TZSEM_Slot_Holds::confirmation_payload( $row, (string) $company );
            if ( false === $payload ) { return null; }
            $start = TZSEM_Resource_Availability::instant( $payload['start'] );
            $end   = TZSEM_Resource_Availability::instant( $payload['end'] );
            if ( $end <= $floor ) { continue; }
            foreach ( $payload['required_resource_ids'] as $resource_id ) {
                // A hold on a resource that is no longer in the catalogue cannot block any time that is offered.
                if ( ! isset( $known[ $resource_id ] ) ) { continue; }
                $out[] = array(
                    'id'          => 'h' . $id,
                    'resource_id' => $resource_id,
                    'quantity'    => $payload['quantity'],
                    'status'      => 'held',
                    'start'       => gmdate( 'Y-m-d\TH:i:s\Z', $start ),
                    'end'         => gmdate( 'Y-m-d\TH:i:s\Z', $end ),
                );
            }
        }

        // The engine accepts at most this many rows. A cut list would not be complete, so fail closed instead.
        if ( count( $out ) > TZSEM_Resource_Availability::MAX_RESERVATIONS ) { return null; }
        return $out;
    }

    /**
     * Resources one stored appointment blocks: those that list its service ID, plus those that serve every
     * service. When no resource lists the service, every resource is blocked.
     */
    private static function resources_for( $service_id, $catalog, $all ) {
        $sid = is_scalar( $service_id ) ? trim( (string) $service_id ) : '';
        if ( '' === $sid ) { return $all; }
        $listed    = array();
        $catch_all = array();
        foreach ( $catalog['resources'] as $resource ) {
            if ( in_array( $sid, (array) $resource['service_ids'], true ) ) {
                $listed[] = $resource['id'];
            } elseif ( array() === (array) $resource['service_ids'] ) {
                $catch_all[] = $resource['id'];
            }
        }
        return array() === $listed ? $all : array_merge( $listed, $catch_all );
    }

    /**
     * UTC start and end of a stored appointment. Date is Y-m-d and slot is "HH:MM/HH:MM" (or with a hyphen), both
     * local to the site time zone. Null when the interval cannot be built.
     *
     * @return array|null Array of two Unix times.
     */
    private static function interval( $date, $slot, DateTimeZone $zone ) {
        $from = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ' ' . substr( $slot, 0, 5 ), $zone );
        $to   = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ' ' . substr( $slot, 6, 5 ), $zone );
        if ( ! $from || ! $to ) { return null; }
        $start = $from->getTimestamp();
        $end   = $to->getTimestamp();
        return $end > $start ? array( $start, $end ) : null;
    }

    private static function utc_datetime( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value ) ) { return null; }
        $when = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
        return $when && $when->format( 'Y-m-d H:i:s' ) === $value ? $when->getTimestamp() : null;
    }

    private static function row( $raw ) {
        if ( is_object( $raw ) ) { return get_object_vars( $raw ); }
        return is_array( $raw ) ? $raw : null;
    }

    private static function positive_id( $value ) {
        if ( is_int( $value ) ) { return $value > 0 ? $value : 0; }
        if ( ! is_string( $value ) || ! preg_match( '/\A[1-9][0-9]{0,18}\z/', $value ) ) { return 0; }
        $id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
        return false === $id ? 0 : $id;
    }

    /* ------------------------------------------------------------------ */
    /* Database reads (WordPress only)                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Every stored booking row of one company on this site, newest first, read in pages.
     *
     * @return array|null Rows, or null when any page fails or the cursor misbehaves.
     */
    private static function read_bookings( $company ) {
        global $wpdb;
        if ( ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) { return null; }
        $table  = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
        $cursor = PHP_INT_MAX;
        $rows   = array();
        do {
            $wpdb->last_error = '';
            $page = $wpdb->get_results( $wpdb->prepare(
                'SELECT id, company_id, posted_data FROM %i WHERE company_id = %d AND id < %d ORDER BY id DESC LIMIT %d',
                $table, $company, $cursor, self::PAGE_SIZE
            ) );
            if ( ! is_array( $page ) || ! empty( $wpdb->last_error ) ) { return null; }
            foreach ( $page as $row ) {
                $id = is_object( $row ) && isset( $row->id ) ? self::positive_id( is_int( $row->id ) ? $row->id : (string) $row->id ) : 0;
                // A repeated or non-descending id would loop forever or skip rows.
                if ( 0 === $id || $id >= $cursor ) { return null; }
                $cursor = $id;
                $rows[] = $row;
            }
        } while ( count( $page ) === self::PAGE_SIZE );
        return $rows;
    }

    /**
     * Unexpired held slot holds of one company on this site.
     *
     * @return array|null Rows, or null when the table cannot be read or holds too many rows.
     */
    private static function read_holds( $company, $now ) {
        global $wpdb;
        if ( ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) { return null; }
        $limit = TZSEM_Resource_Availability::MAX_RESERVATIONS + 1;
        $wpdb->last_error = '';
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, company_id, state, start_utc, end_utc, expires_at, payload FROM %i WHERE company_id = %s AND state = %s AND expires_at > %s ORDER BY id ASC LIMIT %d',
            $wpdb->prefix . TZSEM_Tables::SLOT_HOLDS, (string) $company, 'held', gmdate( 'Y-m-d H:i:s', $now ), $limit
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) || count( $rows ) >= $limit ) { return null; }
        return $rows;
    }
}
