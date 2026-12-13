<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-request-value.php';


require_once __DIR__ . '/class-tzsem-pipeline.php';

/**
 * Scheduling & Enquiries Manager > Pipeline: the staff queue for bookings the checks have not approved, and 30-day telemetry.
 * Each action is a POST to admin-post.php with its own nonce, and needs the same capability as Bookings.
 */
final class TZSEM_Pipeline_Screen {

    const PAGE   = TZSEM_Tables::PIPELINE;
    const ACTION = 'tz_sem_pipeline_action';
    const CAP    = 'tz_sem_access';
    const PARENT = 'tzsem';
    const LABEL_ACTION = 'tzsem_pipeline_save_labels';
    const LABEL_OPTION = 'tzsem_pipeline_display_labels';

    public static function register() {
        add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 112 );
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
        add_action( 'admin_post_' . self::LABEL_ACTION, array( __CLASS__, 'save_labels' ) );
    }

    public static function add_menu() {
        add_submenu_page(
            self::PARENT,
            __( 'Pipeline', 'titan-zero-scheduling-enquiries-manager' ),
            __( 'Pipeline', 'titan-zero-scheduling-enquiries-manager' ),
            self::CAP,
            self::PAGE,
            TZSEM_Admin_Menu::ui_wrap( array( __CLASS__, 'render' ), self::PAGE )
        );
    }

    public static function render() {
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to view this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        global $wpdb;
        $table = $wpdb->prefix . TZSEM_Pipeline::TABLE_STATE;

        // Company isolation: the queue shows only this company's pipeline rows.
        $company = TZSEM_Scoped_Store::company_id();
        // No company means no rows (fail closed).
        $open = $company < 1 ? array() : $wpdb->get_results( $wpdb->prepare(
            "SELECT booking_id, formid, state, reason, source, attempts, updated FROM %i WHERE company_id = %d AND state IN (%s, %s, %s) ORDER BY updated DESC LIMIT %d",
            $table, $company,
            TZSEM_Pipeline_Rules::PROCESSING, TZSEM_Pipeline_Rules::PROCESSED, TZSEM_Pipeline_Rules::ESCALATED, 200
        ) );
        $open_available = is_array( $open ) && empty( $wpdb->last_error );
        if ( ! $open_available ) { $open = array(); }
        $done = $company < 1 ? array() : $wpdb->get_results( $wpdb->prepare(
            "SELECT booking_id, formid, state, reason, source, updated FROM %i WHERE company_id = %d AND state IN (%s, %s) ORDER BY updated DESC LIMIT %d",
            $table, $company, TZSEM_Pipeline_Rules::APPROVED, TZSEM_Pipeline_Rules::REJECTED, 20
        ) );
        $done_available = is_array( $done ) && empty( $wpdb->last_error );
        if ( ! $done_available ) { $done = array(); }
        $stats = TZSEM_Pipeline::stats( 30 );

        echo '<div class="wrap tzsem-pipeline-page"><h1>' . wp_kses( TZSEM_UI_Graphics::brand_html( 'inbox' ), TZSEM_UI_Graphics::allowed_html() ) . esc_html__( 'Pipeline', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
        self::notice();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view flag; the save it reports was nonce-checked in save_labels().
        if ( isset( $_GET['labels_saved'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['labels_saved'] ) ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Stage display names saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
        if ( ! $open_available || ! $done_available || empty( $stats['available'] ) ) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Pipeline records could not be loaded. Check the database before relying on an empty queue or zero totals.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
        }
        echo '<p class="tzsem-pipeline-intro">' . esc_html__( 'Every booking from the website assistant or your channels is checked here before it is confirmed. Approve it, reject it, or ask for another check.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';

        // Stage overview: one card per stage, with its count for the last 30 days.
        $avg = empty( $stats['available'] ) ? '—' : ( null === $stats['avg_minutes_to_approve'] ? '—' : (string) $stats['avg_minutes_to_approve'] );
        echo '<h2 class="tzsem-pipeline-h2">' . esc_html__( 'Where bookings are now', 'titan-zero-scheduling-enquiries-manager' ) . ' <span class="tzsem-pipeline-sub">' . esc_html__( '(last 30 days)', 'titan-zero-scheduling-enquiries-manager' ) . '</span></h2>';
        echo '<ol class="tzsem-pipeline-flow">';
        $stages = array(
            TZSEM_Pipeline_Rules::PROCESSING => array( __( 'Being checked', 'titan-zero-scheduling-enquiries-manager' ), __( 'Automatic checks are running.', 'titan-zero-scheduling-enquiries-manager' ) ),
            TZSEM_Pipeline_Rules::PROCESSED  => array( __( 'Waiting for approval', 'titan-zero-scheduling-enquiries-manager' ), __( 'A team member approves, rejects or asks for a re-check.', 'titan-zero-scheduling-enquiries-manager' ) ),
            TZSEM_Pipeline_Rules::ESCALATED  => array( __( 'Needs staff', 'titan-zero-scheduling-enquiries-manager' ), __( 'An exception that needs a person to look at it.', 'titan-zero-scheduling-enquiries-manager' ) ),
            TZSEM_Pipeline_Rules::APPROVED   => array( __( 'Approved', 'titan-zero-scheduling-enquiries-manager' ), __( 'Confirmed. Kept in decision history.', 'titan-zero-scheduling-enquiries-manager' ) ),
            TZSEM_Pipeline_Rules::REJECTED   => array( __( 'Rejected', 'titan-zero-scheduling-enquiries-manager' ), __( 'Declined. Kept in decision history.', 'titan-zero-scheduling-enquiries-manager' ) ),
        );
        foreach ( $stages as $state => $meta ) {
            $n = isset( $stats['counts'][ $state ] ) ? (int) $stats['counts'][ $state ] : 0;
            $count = ! empty( $stats['available'] ) ? (string) $n : '—';
            echo '<li class="tzsem-pipeline-step tzsem-pipeline-step--' . esc_attr( sanitize_html_class( $state ) ) . '">';
            echo '<span class="tzsem-pipeline-count">' . esc_html( $count ) . '</span>';
            echo '<strong>' . esc_html( self::display_label( $state, $meta[0] ) ) . '</strong>';
            echo '<span class="tzsem-pipeline-hint">' . esc_html( $meta[1] ) . '</span></li>';
        }
        echo '</ol>';
        echo '<p class="tzsem-pipeline-avg">' . esc_html__( 'Average time from booking to approval:', 'titan-zero-scheduling-enquiries-manager' ) . ' <strong>' . esc_html( $avg ) . ( '—' === $avg ? '' : ' ' . esc_html__( 'minutes', 'titan-zero-scheduling-enquiries-manager' ) ) . '</strong></p>';

        // Queue: the only bookings that need a decision now.
        echo '<h2 class="tzsem-pipeline-h2">' . esc_html__( 'Needs your action now', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p class="tzsem-pipeline-sub">' . esc_html__( 'Check the reason, then approve, reject or ask for a re-check.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        if ( empty( $open ) ) {
            echo '<p class="tzsem-pipeline-empty">' . esc_html( $open_available ? __( 'Nothing is waiting for you.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'The open queue is unavailable. Check the database and reload this page.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
        } else {
            self::table_start();
            foreach ( $open as $row ) { self::open_row( $row ); }
            echo '</tbody></table>';
        }

        // History: decisions already made.
        echo '<h2 class="tzsem-pipeline-h2">' . esc_html__( 'Recent decisions', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        if ( empty( $done ) ) {
            echo '<p class="tzsem-pipeline-empty">' . esc_html( $done_available ? __( 'No decisions yet.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Recent decisions are unavailable. Check the database and reload this page.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
        } else {
            self::table_start();
            foreach ( $done as $row ) {
                $facts = TZSEM_Pipeline::details( (int) $row->booking_id );
                echo '<tr><td>#' . (int) $row->booking_id . '</td><td>' . esc_html( self::who( $facts ) ) . '</td>';
                echo '<td>' . esc_html( self::when( $facts ) ) . '</td>';
                echo '<td>' . wp_kses( self::state_tag( $row->state ), TZSEM_Local_Brand::allowed_html() ) . '</td>';
                echo '<td>' . esc_html( (string) $row->reason ) . '</td><td></td></tr>';
            }
            echo '</tbody></table>';
        }

        // Settings are kept out of the way: one collapsed section.
        echo '<details class="tzsem-pipeline-settings"><summary>' . esc_html__( 'Stage names and settings', 'titan-zero-scheduling-enquiries-manager' ) . '</summary>';
        echo '<p>' . esc_html__( 'This is the booking approval workflow. Its states drive validation, approvals and notifications, so they cannot be reordered here. You can change the names staff see.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        self::label_form();
        echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=tzsem-settings' ) ) . '">' . esc_html__( 'Configure Scheduling & Enquiries Manager', 'titan-zero-scheduling-enquiries-manager' ) . '</a> <a class="button" href="' . esc_url( admin_url( 'admin.php?page=tz_sem_bookings' ) ) . '">' . esc_html__( 'Open booking management', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
        echo '</details>';
        echo '</div>';
    }

    /** Display labels are presentation only; never mutate booking state identifiers. */
    private static function display_label( $state, $default ) {
        $labels = get_option( self::LABEL_OPTION . '_' . (int) TZSEM_Scoped_Store::company_id(), array() );
        return is_array( $labels ) && isset( $labels[ $state ] ) && is_string( $labels[ $state ] ) && '' !== $labels[ $state ] ? $labels[ $state ] : $default;
    }

    private static function label_defaults() {
        return array(
            TZSEM_Pipeline_Rules::PROCESSING => __( 'Being checked', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_Pipeline_Rules::PROCESSED => __( 'Waiting for approval', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_Pipeline_Rules::ESCALATED => __( 'Needs staff', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_Pipeline_Rules::APPROVED => __( 'Approved', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_Pipeline_Rules::REJECTED => __( 'Rejected', 'titan-zero-scheduling-enquiries-manager' ),
        );
    }

    private static function label_form() {
        echo '<details class="tzsem-pipeline-guide"><summary>' . esc_html__( 'Customize stage names', 'titan-zero-scheduling-enquiries-manager' ) . '</summary>';
        echo '<p>' . esc_html__( 'Change the names shown to staff. Booking statuses, order, approvals and automation remain unchanged.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr( self::LABEL_ACTION ) . '">';
        wp_nonce_field( self::LABEL_ACTION );
        foreach ( self::label_defaults() as $state => $default ) {
            echo '<p><label><strong>' . esc_html( $default ) . '</strong><br><input class="regular-text" type="text" maxlength="60" name="labels[' . esc_attr( $state ) . ']" value="' . esc_attr( self::display_label( $state, $default ) ) . '"></label></p>';
        }
        submit_button( __( 'Save display names', 'titan-zero-scheduling-enquiries-manager' ) );
        echo '</form></details>';
    }

    public static function save_labels() {
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'Access denied.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( self::LABEL_ACTION );
        if ( (int) TZSEM_Scoped_Store::company_id() < 1 ) { wp_die( esc_html__( 'Company context required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        $raw = isset( $_POST['labels'] ) && is_array( $_POST['labels'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['labels'] ) ) : array();
        $clean = array();
        foreach ( self::label_defaults() as $state => $default ) {
            if ( isset( $raw[ $state ] ) && is_string( $raw[ $state ] ) ) {
                $label = trim( $raw[ $state ] );
                if ( '' !== $label ) { $clean[ $state ] = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 60 ) : substr( $label, 0, 60 ); }
            }
        }
        update_option( self::LABEL_OPTION . '_' . (int) TZSEM_Scoped_Store::company_id(), $clean, false );
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&labels_saved=1' ) );
        exit;
    }

    public static function handle() {
        if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
            wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You do not have permission to do that.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        $id = TZSEM_Request_Value::id( sanitize_text_field( wp_unslash( $_POST['booking_id'] ?? '' ) ) );
        if ( $id < 1 ) { wp_die( esc_html__( 'Invalid booking ID.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) ); }
        require_once __DIR__ . '/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce( 20, 8192 );
        check_admin_referer( 'tz_sem_pipeline_' . $id, '_tz_pipeline' );

        $do    = is_string( $_POST['do'] ?? null ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
        $actor = 'staff:' . get_current_user_id();
        // Company isolation: staff can act only on a booking in their own company. Details are read in that scope.
        if ( $id < 1 || null === TZSEM_Pipeline::details( $id ) ) {
            $result = array( 'ok' => false, 'error' => 'not_found' );
        } else {
            switch ( $do ) {
                case 'approve':
                    $result = TZSEM_Pipeline::approve( $id, $actor, 'approved by staff' );
                    break;
                case 'reject':
                    $result = TZSEM_Pipeline::reject( $id, $actor, 'rejected by staff' );
                    break;
                case 'recheck':
                    $result = TZSEM_Pipeline::recheck( $id, $actor );
                    break;
                default:
                    $result = array( 'ok' => false, 'error' => 'unknown_action' );
            }
        }
        $code = ! empty( $result['ok'] ) ? 'done' : (string) ( $result['error'] ?? 'failed' );
        wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'tz_sem_pl_msg' => $code ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /* ---------- Rendering helpers ---------- */

    private static function open_row( $row ) {
        $id    = (int) $row->booking_id;
        $facts = TZSEM_Pipeline::details( $id );
        echo '<tr><td>#' . esc_html( (string) $id ) . '</td><td>' . esc_html( self::when( $facts ) ) . '</td>';
        echo '<td>' . esc_html( self::who( $facts ) ) . '</td>';
        echo '<td>' . esc_html( (string) ( $facts['service'] ?? '' ) ) . '</td>';
        echo '<td>' . esc_html( (string) $row->source ) . '</td>';
        echo '<td>' . wp_kses( self::state_tag( $row->state ), TZSEM_Local_Brand::allowed_html() ) . '</td>';
        echo '<td>' . esc_html( (string) $row->reason ) . '</td><td>';

        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:2px">';
        wp_nonce_field( 'tz_sem_pipeline_' . $id, '_tz_pipeline' );
        echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
        echo '<input type="hidden" name="booking_id" value="' . esc_attr( (string) $id ) . '">';
        if ( TZSEM_Pipeline_Rules::can_move( $row->state, TZSEM_Pipeline_Rules::APPROVED ) ) {
            echo '<button class="button button-primary" name="do" value="approve">' . esc_html__( 'Approve', 'titan-zero-scheduling-enquiries-manager' ) . '</button> ';
        }
        if ( TZSEM_Pipeline_Rules::can_move( $row->state, TZSEM_Pipeline_Rules::REJECTED ) ) {
            echo '<button class="button" name="do" value="reject">' . esc_html__( 'Reject', 'titan-zero-scheduling-enquiries-manager' ) . '</button> ';
        }
        if ( TZSEM_Pipeline_Rules::ESCALATED === $row->state || TZSEM_Pipeline_Rules::PROCESSED === $row->state ) {
            echo '<button class="button" name="do" value="recheck">' . esc_html__( 'Check again', 'titan-zero-scheduling-enquiries-manager' ) . '</button>';
        }
        echo '</form></td></tr>';
    }

    private static function table_start() {
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__( 'Booking', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '<th>' . esc_html__( 'Slot', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '<th>' . esc_html__( 'Customer', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '<th>' . esc_html__( 'Service', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '<th>' . esc_html__( 'Source', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '<th>' . esc_html__( 'State', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '<th>' . esc_html__( 'Reason', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '<th>' . esc_html__( 'Actions', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        echo '</tr></thead><tbody>';
    }

    private static function notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display of a result code only; the action it reports was nonce-checked in handle().
        $code = is_string( $_GET['tz_sem_pl_msg'] ?? null ) ? sanitize_key( wp_unslash( $_GET['tz_sem_pl_msg'] ) ) : '';
        if ( '' === $code ) { return; }
        $messages = array(
            'done'          => array( 'success', __( 'Done.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'slot_taken'    => array( 'error', __( 'That time is already taken by another booking. Reject this one or ask the customer for another time.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'bad_transition'=> array( 'error', __( 'This booking cannot move to that state.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'busy'          => array( 'error', __( 'The calendar is busy. Try again in a moment.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'not_found'     => array( 'error', __( 'That booking was not found.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'unreadable'    => array( 'error', __( 'That booking could not be read.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'save_failed'   => array( 'error', __( 'The calendar could not be updated.', 'titan-zero-scheduling-enquiries-manager' ) ),
        );
        $kind = isset( $messages[ $code ] ) ? $messages[ $code ] : array( 'error', __( 'That action did not work.', 'titan-zero-scheduling-enquiries-manager' ) );
        echo '<div class="notice notice-' . esc_attr( $kind[0] ) . ' is-dismissible"><p>' . esc_html( $kind[1] ) . '</p></div>';
    }

    private static function who( $facts ) {
        if ( ! is_array( $facts ) ) { return '-'; }
        $parts = array_filter( array( (string) $facts['name'], (string) $facts['email'], (string) $facts['phone'] ), 'strlen' );
        return $parts ? implode( ' · ', $parts ) : '-';
    }

    private static function when( $facts ) {
        if ( ! is_array( $facts ) ) { return '-'; }
        return trim( $facts['date'] . ' ' . $facts['slot'] );
    }

    /** The state as a status tag: icon plus label. */
    private static function state_tag( $state ) {
        $icons = array(
            TZSEM_Pipeline_Rules::PROCESSING => 'new',
            TZSEM_Pipeline_Rules::PROCESSED  => 'waiting',
            TZSEM_Pipeline_Rules::APPROVED   => 'confirmed',
            TZSEM_Pipeline_Rules::ESCALATED  => 'needs-attention',
            TZSEM_Pipeline_Rules::REJECTED   => 'cancelled',
        );
        $label = self::state_label( $state );
        return isset( $icons[ (string) $state ] ) ? TZSEM_Local_Brand::status_tag( $icons[ (string) $state ], $label ) : esc_html( $label );
    }

    private static function state_label( $state ) {
        $labels = array(
            TZSEM_Pipeline_Rules::PROCESSING => __( 'Being checked', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_Pipeline_Rules::PROCESSED  => __( 'Waiting for approval', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_Pipeline_Rules::APPROVED   => __( 'Approved', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_Pipeline_Rules::ESCALATED  => __( 'Needs staff', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_Pipeline_Rules::REJECTED   => __( 'Rejected', 'titan-zero-scheduling-enquiries-manager' ),
        );
        return self::display_label( $state, isset( $labels[ (string) $state ] ) ? $labels[ (string) $state ] : (string) $state );
    }
}
