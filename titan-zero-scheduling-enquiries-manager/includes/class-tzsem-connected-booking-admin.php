<?php
/** Explicit, owner-reviewed form mapping. Rendering without a submitted request sends nothing. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-connected-booking.php';
require_once __DIR__ . '/class-tzsem-connected-booking-read.php';
require_once __DIR__ . '/class-tzsem-scoped-store.php';
final class TZSEM_Connected_Booking_Admin {
    const SLUG = 'tzsem-connected-booking';
    public static function register() { add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 ); }
    public static function menu() {
        add_submenu_page( 'tzsem', __( 'Connected booking setup', 'titan-zero-scheduling-enquiries-manager' ), __( 'Connected booking', 'titan-zero-scheduling-enquiries-manager' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
    }
    private static function owner() { return current_user_can( 'manage_options' ) && current_user_can( 'tz_sem_access' ) && TZSEM_Scoped_Store::company_id() > 0; }
    private static function form( $row ) { return TZSEM_Connected_Booking::reviewed_form( $row ); }
    private static function index( array $rows ) { $map = array(); foreach ( $rows as $row ) { $map[$row['id']] = $row; } return $map; }
    /** Bind the review to the actor, scoped form and the exact owner-visible signed catalogue. */
    public static function catalogue_review( $catalogue, $company, $form_id, $revision ) {
        $actor = get_current_user_id();
        $projection = TZSEM_Connected_Booking_Read::catalogue_projection( $catalogue );
        if ( false === $projection || ! is_int( $actor ) || $actor < 1 || ! is_int( $company ) || $company < 1 ||
             ! is_int( $form_id ) || $form_id < 1 || ! is_string( $revision ) || ! preg_match( '/^[a-f0-9]{64}$/D', $revision ) ) { return false; }
        $json = wp_json_encode( array( 'tzsem-connected-map-review-v1', $actor, $company, $form_id, $revision, $projection ) );
        $key = wp_salt( 'nonce' );
        return is_string( $json ) && is_string( $key ) && '' !== $key ? hash_hmac( 'sha256', $json, $key ) : false;
    }
    /** Initial mapping only. The local writer, blocked-time writer and this save share the authority mutex. */
    public static function save_initial( $db, $form_id, $company, array $expected_form, array $value ) {
        if ( defined( TZSEM_Connected_Booking::FORMS ) || ! is_int( $form_id ) || $form_id < 1 || ! is_int( $company ) || $company < 1 ||
            ( $value['local_company_id'] ?? null ) !== $company ) { return false; }
        $lock = TZSEM_Capacity_Lock::acquire( $db, $form_id, 5, 'authority' );
        if ( false === $lock ) { return false; }
        try {
            $existing = TZSEM_Connected_Booking::fresh_mapping( $db, $form_id );
            // No automatic rebind of an already connected form, even if its local table is empty.
            // Native history and pending recovery are not represented by the local booking count.
            if ( null !== $existing ) { return $existing === $value; }
            $latest = $db->get_row( $db->prepare( 'SELECT form_structure,cu_user_email_field FROM %i WHERE id=%d AND company_id=%d', $db->prefix . TZSEM_Tables::FORMS, $form_id, $company ), ARRAY_A );
            if ( ! is_array( $latest ) || ! empty( $db->last_error ) || self::form( $latest ) !== $expected_form ||
                ! is_string( $value['form_revision'] ?? null ) || TZSEM_Connected_Booking::form_revision( $latest ) !== $value['form_revision'] ) { return false; }
            $count = $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i WHERE formid=%d', $db->prefix . TZSEM_Tables::BOOKINGS, $form_id ) );
            if ( '0' !== (string) $count || ! empty( $db->last_error ) ) { return false; }
            $key = TZSEM_Connected_Booking::MAP_PREFIX . $form_id;
            // An immutable first insert plus a fresh database read, never overwrite a concurrent mapping.
            if ( ! add_option( $key, $value, '', false ) ) { return false; }
            return TZSEM_Connected_Booking::fresh_mapping( $db, $form_id ) === $value;
        } finally { TZSEM_Capacity_Lock::release( $db, $lock ); }
    }
    public static function render() {
        if ( ! self::owner() ) { wp_die( esc_html__( 'Permission denied.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        echo '<div class="wrap"><h1>' . esc_html__( 'Connected booking setup', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
        if ( defined( TZSEM_Connected_Booking::FORMS ) ) { echo '<p>' . esc_html__( 'This site uses explicit wp-config.php mappings. Change them there; this screen will not overwrite them.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; return; }
        echo '<p>' . esc_html__( 'First pair the site and grant connected booking on Titan Zero. Choose a local form and explicitly review its native calendar and service mapping. Connected forms never fall back to local bookings.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        global $wpdb; $company = (int) TZSEM_Scoped_Store::company_id();
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,form_name,form_structure,cu_user_email_field FROM %i WHERE company_id=%d ORDER BY id', $wpdb->prefix . TZSEM_Tables::FORMS, $company ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom table; live booking data must not be served from cache.
        if ( ! is_array( $rows ) ) { echo '</div>'; return; }
        $forms = array(); foreach ( $rows as $row ) { $forms[(int) $row['id']] = $row; }
        $selected = 0; $catalogue = false; $form = false; $review = false;
        if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
            check_admin_referer( self::SLUG );
            $raw_id = tzsem_request_text( 'post', 'form_id' );
            $selected = is_string( $raw_id ) && ctype_digit( $raw_id ) ? absint( $raw_id ) : 0;
            $form = isset( $forms[$selected] ) ? self::form( $forms[$selected] ) : false;
            if ( $form ) {
                // Existing local records are not mirrored into native availability.
                // Only a new/empty form can be mapped until an explicit migration is built.
                $count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE formid=%d AND company_id=%d', $wpdb->prefix . TZSEM_Tables::BOOKINGS, $selected, $company ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom table; live booking data must not be served from cache.
                if ( null === $count || '0' !== (string) $count ) { $form = false; }
            }
            if ( $form ) {
                $catalogue = TZSEM_Connected_Booking_Read::catalogue();
                $review = self::catalogue_review( $catalogue, $company, $selected, TZSEM_Connected_Booking::form_revision( $forms[$selected] ) );
                if ( false === $review ) { $catalogue = false; }
            }
            if ( ! $form || ! $catalogue ) { echo '<p>' . esc_html__( 'The form is unsupported or the signed native catalogue is unavailable. No mapping was changed.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>'; }
            elseif ( isset( $_POST['review_save'] ) ) {
                $posted_review = tzsem_request_text( 'post', 'catalogue_review' );
                if ( ! is_string( $posted_review ) || ! preg_match( '/^[a-f0-9]{64}$/D', $posted_review ) || ! hash_equals( $review, $posted_review ) ) {
                    echo '<p>' . esc_html__( 'Native catalogue changed since review or the review is missing. Review the current choices and confirm again. No mapping was changed.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                } else {
                    $calendars = self::index( $catalogue['calendars'] ); $native = self::index( $catalogue['services'] );
                    $calendar = tzsem_request_text( 'post', 'calendar' ); $name = tzsem_request_text( 'post', 'name' ); $phone = tzsem_request_text( 'post', 'phone' );
                    $submitted = isset( $_POST['service'] ) && is_array( $_POST['service'] ) ? map_deep( wp_unslash( $_POST['service'] ), 'sanitize_text_field' ) : array(); $map = array();
                    $reviewed_revision = tzsem_request_text( 'post', 'form_revision' ); $current_revision = TZSEM_Connected_Booking::form_revision( $forms[$selected] );
                    $ok = is_string( $current_revision ) && is_string( $reviewed_revision ) && hash_equals( $current_revision, $reviewed_revision ) && '1' === tzsem_request_text( 'post', 'acknowledge' ) && is_string( $calendar ) && is_string( $name ) && is_string( $phone ) && isset( $calendars[$calendar], $form['names'][$name] ) && ( '' === $phone || isset( $form['phones'][$phone] ) ) && $phone !== $name && count( $submitted ) === count( $form['services'] );
                    foreach ( $form['services'] as $id => $s ) { $choice = isset( $submitted[$id] ) && is_string( $submitted[$id] ) ? sanitize_text_field( $submitted[$id] ) : ''; if ( ! isset( $native[$choice] ) || $native[$choice]['duration_minutes'] !== $s['duration'] ) { $ok = false; break; } $map[$id] = $choice; }
                    if ( $ok ) {
                        $value=array('local_company_id'=>$company,'company_uuid'=>$catalogue['company_uuid'],'calendar_id'=>$calendar,'timezone'=>$calendars[$calendar]['timezone'],'field'=>$form['field'],'name_field'=>$name,'phone_field'=>$phone,'services'=>$map,'form_revision'=>$current_revision);
                        $ok = self::save_initial( $wpdb, $selected, $company, $form, $value );
                    }
                    echo '<p>' . esc_html( $ok ? __( 'Mapping saved. Customer bookings use Titan Zero only.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Mapping validation or persistence failed. The form may already be connected or have local bookings. Use a new empty form; do not rebind an existing connected form.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
                }
            }
        }
        echo '<form method="post">'; wp_nonce_field( self::SLUG ); echo '<label>' . esc_html__( 'Local booking form', 'titan-zero-scheduling-enquiries-manager' ) . ' <select name="form_id">';
        foreach ( $forms as $id => $row ) { echo '<option value="'.esc_attr($id).'" '.selected($selected,$id,false).'>'.esc_html($row['form_name']).'</option>'; }
        echo '</select></label> '; submit_button( __( 'Read signed catalogue', 'titan-zero-scheduling-enquiries-manager' ),'secondary','preview',false ); echo '</form>';
        if ( $catalogue && $form ) {
            echo '<form method="post">'; wp_nonce_field(self::SLUG); echo '<input type="hidden" name="form_id" value="'.esc_attr($selected).'"><input type="hidden" name="form_revision" value="'.esc_attr(TZSEM_Connected_Booking::form_revision($forms[$selected])).'"><input type="hidden" name="catalogue_review" value="'.esc_attr($review).'">';
            echo '<p><label>'.esc_html__('Native calendar','titan-zero-scheduling-enquiries-manager').' <select name="calendar" required>'; foreach($catalogue['calendars'] as $row){echo '<option value="'.esc_attr($row['id']).'">'.esc_html($row['name'].' — '.$row['timezone']).'</option>';} echo '</select></label></p>';
            foreach($form['services'] as $id=>$s){echo '<p><label>'.esc_html($s['name']).' <select name="service['.esc_attr($id).']" required><option value="">'.esc_html__('Select native service','titan-zero-scheduling-enquiries-manager').'</option>';foreach($catalogue['services'] as $row){if($row['duration_minutes']===$s['duration'])echo '<option value="'.esc_attr($row['id']).'">'.esc_html($row['name']).'</option>';}echo '</select></label></p>';}
            foreach(array('name'=>$form['names'],'phone'=>$form['phones']) as $key=>$fields){echo '<p><label>'.esc_html('name'===$key?__('Customer name field','titan-zero-scheduling-enquiries-manager'):__('Optional phone field','titan-zero-scheduling-enquiries-manager')).' <select name="'.esc_attr($key).'">';if('phone'===$key)echo '<option value="">'.esc_html__('None','titan-zero-scheduling-enquiries-manager').'</option>';foreach($fields as $id=>$label){echo '<option value="'.esc_attr($id).'">'.esc_html((string)$label).'</option>';}echo '</select></label></p>';}
            echo '<p><label><input type="checkbox" name="acknowledge" value="1" required> '.esc_html__('I reviewed this mapping. Available times come from Titan Zero and the final booking is confirmed there. Booking data is sent to Titan Zero and not stored locally.', 'titan-zero-scheduling-enquiries-manager').'</label></p>';submit_button(__('Save reviewed mapping','titan-zero-scheduling-enquiries-manager'),'primary','review_save');echo '</form>';
        }
        echo '</div>';
    }
}
