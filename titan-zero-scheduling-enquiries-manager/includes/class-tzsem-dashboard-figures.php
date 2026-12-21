<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned tables. Values are bound with prepare() and %i placeholders.
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-booking-view.php';
require_once __DIR__ . '/class-tzsem-company-read-context.php';
require_once __DIR__ . '/class-tzsem-booking-page.php';
require_once __DIR__ . '/class-tzsem-intake-mode.php';

/**
 * The headline figures across the top of the Dashboard: money booked today, bookings today, and
 * enquiries and bookings needing attention. Payments and quotes now belong to Titan Zero Invoicing and
 * Titan Zero Quotes (19 Oct split), so Scheduling & Enquiries Manager shows no figures for them. The dashboard add-on skips its own
 * count cells when these are shown, so each figure appears once.
 */
final class TZSEM_Dashboard_Figures {
    private static $shown = false;
    private static $service_prices_available = true;

    /** True once the top figures have been printed on this page. */
    public static function shown() {
        return self::$shown;
    }

    /** Price of each service, keyed by calendar ID and service name. */
    public static function service_prices() {
        global $wpdb;
        $map  = array();
        $company_id = TZSEM_Company_Read_Context::id();
        if ( $company_id < 1 ) { self::$service_prices_available = false; return $map; }
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, form_structure FROM %i WHERE company_id = %d', $wpdb->prefix . TZSEM_Tables::FORMS, $company_id ) );
        self::$service_prices_available = is_array( $rows ) && empty( $wpdb->last_error );
        if ( ! self::$service_prices_available ) { return $map; }
        foreach ( (array) $rows as $row ) {
            foreach ( TZSEM_Admin_Menu::services_in( (string) $row->form_structure ) as $service ) {
                $price = TZSEM_Local_Money::parse_amount( $service['price'] );
                $map[ (int) $row->id ][ $service['name'] ] = null === $price ? 0.0 : (float) $price;
            }
        }
        return $map;
    }

    public static function service_prices_available() {
        return self::$service_prices_available;
    }

    /**
     * Today's figures. Booked is the value of today's appointments that are not cancelled,
     * using each service's price.
     */
    public static function figures( $today = null ) {
        $today  = $today ?: TZSEM_Booking_View::today();
        $found  = TZSEM_Booking_View::fetch( $today, $today );
        $prices = self::service_prices();
        $booked = 0.0;
        $count  = 0;
        $wait   = 0;
        foreach ( $found['items'] as $item ) {
            if ( 'cancelled' === $item['status_class'] ) { continue; }
            $count++;
            if ( 'pending' === $item['status_class'] ) { $wait++; }
            $booked += $prices[ $item['form_id'] ][ $item['service'] ] ?? 0.0;
        }
        return array(
            'today'        => $today,
            'bookings_available' => ! empty( $found['available'] ) && ! empty( $found['calendar_names_available'] ) && self::service_prices_available(),
            'booked'       => round( $booked, 2 ),
            'bookings'     => $count,
            'pending'      => $wait,
            'truncated'    => ! empty( $found['truncated'] ),
        );
    }

    /** Visible note when the booking scan reached its row cap, so the totals are not read as complete. Escaped HTML, or '' when complete. */
    public static function truncation_note( $truncated ) {
        if ( empty( $truncated ) ) { return ''; }
        return '<div class="notice notice-warning inline"><p>' . esc_html( sprintf(
            /* translators: %s: maximum number of booking records the figures cover. */
            __( 'These figures cover only the most recent %s booking records, so some bookings may not be counted.', 'titan-zero-scheduling-enquiries-manager' ),
            number_format_i18n( TZSEM_Booking_View::MAX_ROWS )
        ) ) . '</p></div>';
    }

    /**
     * The headline tiles on the Dashboard: enquiries received today, bookings in the next seven days, and
     * bookings awaiting approval in that week.
     */
    public static function headline( $today = null ) {
        global $wpdb;
        $today = $today ?: TZSEM_Booking_View::today();
        $found = TZSEM_Booking_View::fetch( $today, TZSEM_Booking_View::add_days( $today, 6 ) );
        $upcoming  = 0;
        $attention = 0;
        foreach ( $found['items'] as $item ) {
            if ( 'cancelled' === $item['status_class'] ) { continue; }
            $upcoming++;
            if ( 'pending' === $item['status_class'] ) { $attention++; }
        }
        $company_id = TZSEM_Company_Read_Context::id();
        $enquiries_available = false;
        $enquiries = 0;
        if ( $company_id > 0 ) {
            // Enquiries are stored in UTC; use a half-open interval for the site's local day, including DST transitions.
            $zone = wp_timezone();
            $start = new DateTimeImmutable( $today . ' 00:00:00', $zone );
            $end = $start->modify( '+1 day' );
            $utc = new DateTimeZone( 'UTC' );
            $count = $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE company_id = %d AND received_utc >= %s AND received_utc < %s',
                $wpdb->prefix . TZSEM_Tables::ENQUIRIES,
                $company_id,
                $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
                $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' )
            ) );
            $enquiries_available = is_numeric( $count ) && empty( $wpdb->last_error );
            $enquiries = $enquiries_available ? (int) $count : 0;
        }
        return array(
            'enquiries' => $enquiries,
            'enquiries_available' => $enquiries_available,
            'upcoming'  => $upcoming,
            'upcoming_available' => ! empty( $found['available'] ) && ! empty( $found['calendar_names_available'] ),
            'attention' => $attention,
            'attention_available' => ! empty( $found['available'] ) && ! empty( $found['calendar_names_available'] ),
            'truncated' => ! empty( $found['truncated'] ),
        );
    }

    /**
     * Set-up steps for the Dashboard welcome card, each with whether it is done. Read from the settings
     * the steps write, so the card follows the real state of the site.
     */
    public static function setup_steps() {
        global $wpdb;
        $company_id = TZSEM_Company_Read_Context::id();
        $calendars = $company_id > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d', $wpdb->prefix . TZSEM_Tables::FORMS, $company_id ) ) : 0;
        $services  = 0;
        foreach ( self::service_prices() as $calendar_services ) { $services += count( $calendar_services ); }
        $quick = $company_id > 0 ? TZSEM_Scoped_Store::get( 'tzsem_quick_setup_v1', array(), $company_id ) : array();
        $quick_saved = is_array( $quick ) && ! empty( $quick['saved'] );
        $confirmation = null !== TZSEM_Scoped_Store::get( 'tzsem_intake_default', null, $company_id );
        if ( $quick_saved && ! empty( $quick['calendar'] ) && isset( $quick['mode'] ) && TZSEM_Booking_Page::is_valid_calendar( (int) $quick['calendar'] ) ) {
            $confirmation = $confirmation || TZSEM_Intake_Mode::get_for_form( (int) $quick['calendar'] ) === $quick['mode'];
        }
        return array(
            array( 'label' => __( 'Create your first calendar', 'titan-zero-scheduling-enquiries-manager' ), 'done' => $calendars > 0 ),
            array( 'label' => __( 'Add services and prices', 'titan-zero-scheduling-enquiries-manager' ), 'done' => $services > 0 ),
            array( 'label' => __( 'Choose how bookings are confirmed', 'titan-zero-scheduling-enquiries-manager' ), 'done' => $confirmation ),
            array( 'label' => __( 'Save business configuration', 'titan-zero-scheduling-enquiries-manager' ), 'done' => $quick_saved || '' !== (string) TZSEM_Scoped_Store::get( 'tz_sem_setup_done', '', $company_id ) ),
        );
    }

    /** Dashboard views (issue #558), in tab order. Business is the default and keeps the original dashboard. */
    public static function views() {
        return array(
            'business'     => __( 'Business', 'titan-zero-scheduling-enquiries-manager' ),
            'operations'   => __( 'Operations', 'titan-zero-scheduling-enquiries-manager' ),
            'intelligence' => __( 'Intelligence', 'titan-zero-scheduling-enquiries-manager' ),
        );
    }

    /** The view to show for a raw ?view= value. Pure: anything not in views() is Business. */
    public static function view_from( $raw ) {
        $key = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';
        return array_key_exists( $key, self::views() ) ? $key : 'business';
    }

    /**
     * Operations figures for today (issue #558): today's live bookings in time order, how many wait for approval
     * today, and how many enquiries are still marked new. Each figure carries its own available flag, so a failed
     * read shows as unavailable, never as zero.
     */
    public static function operations( $today = null ) {
        global $wpdb;
        $today = $today ?: TZSEM_Booking_View::today();
        $found = TZSEM_Booking_View::fetch( $today, $today );
        $items = array();
        $pending = 0;
        foreach ( $found['items'] as $item ) {
            if ( 'cancelled' === $item['status_class'] ) { continue; }
            $items[] = $item;
            if ( 'pending' === $item['status_class'] ) { $pending++; }
        }
        usort( $items, static function ( $a, $b ) { return array( $a['start'], $a['customer'] ) <=> array( $b['start'], $b['customer'] ); } );
        $company_id = TZSEM_Company_Read_Context::id();
        $new_available = false;
        $new = 0;
        if ( $company_id > 0 ) {
            $count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d AND status = %s', $wpdb->prefix . TZSEM_Tables::ENQUIRIES, $company_id, 'new' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counts only, from the plugin's own table.
            $new_available = is_numeric( $count ) && empty( $wpdb->last_error );
            $new = $new_available ? (int) $count : 0;
        }
        return array(
            'today'                => $today,
            'today_items'          => $items,
            'today_available'      => ! empty( $found['available'] ) && ! empty( $found['calendar_names_available'] ),
            'today_pending'        => $pending,
            'new_enquiries'        => $new,
            'new_enquiries_available' => $new_available,
            'truncated'            => ! empty( $found['truncated'] ),
        );
    }

    /**
     * Intelligence figures (issue #558), all local: questions counted over the last 30 days, how many found no
     * approved answer, topics with no answer yet, and published answers. Question counting needs the site's
     * opt-in, so counted is false without it and the view says so instead of showing zeros.
     */
    public static function intelligence( $company_id, $now ) {
        $out = array( 'available' => false, 'counted' => false, 'questions' => 0, 'unanswered' => 0, 'missing_topics' => 0, 'published' => 0 );
        $company_id = (int) $company_id;
        if ( $company_id < 1 || ! class_exists( 'TZSEM_Ai_Gap_Detection' ) || ! class_exists( 'TZSEM_Ai_Knowledge_Builder' ) || ! class_exists( 'TZSEM_Ai_Free_Core' ) ) {
            return $out;
        }
        $approved = array();
        $published = TZSEM_Ai_Knowledge_Builder::published( $company_id );
        foreach ( $published as $entry ) {
            $approved[] = (string) $entry['question'];
            $approved[] = (string) $entry['answer'];
        }
        $report = TZSEM_Ai_Gap_Detection::report( $company_id, (int) $now, TZSEM_Ai_Gap_Detection::RETENTION_DAYS, array( 'coverage' => 'missing' ), $approved );
        $out['available']      = true;
        $out['counted']        = TZSEM_Ai_Free_Core::consent_granted();
        $out['questions']      = (int) $report['total'];
        $out['unanswered']     = (int) $report['unanswered'];
        $out['missing_topics'] = count( $report['topics'] );
        $out['published']      = count( $published );
        return $out;
    }

    /** Prints the top cards of the Dashboard. */
    public static function render() {
        self::$shown = true;
        $f     = self::figures();
        $day_url = TZSEM_Booking_View::url( array( 'view' => 'day', 'date' => $f['today'] ) );
        $cards = array(
            array(
                'href'  => $day_url,
                'value' => ! empty( $f['bookings_available'] ) ? TZSEM_Local_Money::format( $f['booked'] ) : '—',
                'label' => __( 'Booked today', 'titan-zero-scheduling-enquiries-manager' ),
                'sub'   => ! empty( $f['bookings_available'] ) ? sprintf( /* translators: %d: number of appointments today. */ _n( '%d appointment', '%d appointments', $f['bookings'], 'titan-zero-scheduling-enquiries-manager' ), $f['bookings'] ) : '—',
            ),
            array(
                'href'  => $day_url,
                'value' => ! empty( $f['bookings_available'] ) ? (string) $f['bookings'] : '—',
                'label' => __( 'Bookings today', 'titan-zero-scheduling-enquiries-manager' ),
                'sub'   => ! empty( $f['bookings_available'] ) ? sprintf( /* translators: %d: bookings waiting for approval. */ __( '%d awaiting approval', 'titan-zero-scheduling-enquiries-manager' ), $f['pending'] ) : '—',
            ),
        );
        echo '<div class="tzsem-stats tzsem-stats-top" role="list">';
        foreach ( $cards as $card ) {
            echo '<a class="tzsem-stat" role="listitem" href="' . esc_url( $card['href'] ) . '">';
            echo '<span class="tzsem-stat-n">' . esc_html( $card['value'] ) . '</span>';
            echo '<span class="tzsem-stat-l">' . esc_html( $card['label'] ) . '</span>';
            echo '<span class="tzsem-stat-s">' . esc_html( $card['sub'] ) . '</span></a>';
        }
        echo '</div>';
        echo self::truncation_note( $f['truncated'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with esc_html() in truncation_note().
    }
}
