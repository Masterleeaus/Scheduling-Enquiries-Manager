<?php
/** Native standalone customer administration; scoped to Scheduling & Enquiries Manager's own local customer table. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class TZSEM_Customer_Admin {
    public static function boot() { add_action( 'admin_post_tzsem_customer_save', array( __CLASS__, 'save' ) ); }
    public static function save() {
        if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
            wp_die( esc_html__( 'Invalid customer request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'Not permitted.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        check_admin_referer( 'tzsem_customer_save', 'tzsem_customer_nonce' );
        if ( ! is_array( $_POST ) || count( $_POST ) > 30 ) {
            wp_die( esc_html__( 'Invalid customer request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        require_once __DIR__ . '/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce( 30, 16384 );
        // Reject malformed/oversized values rather than silently coercing arrays or
        // truncating an invalid email into a seemingly valid customer record.
        $raw_id = sanitize_text_field( wp_unslash( $_POST['customer_id'] ?? '0' ) );
        if ( ! is_string( $raw_id ) && ! is_int( $raw_id ) ) {
            wp_die( esc_html__( 'Invalid customer identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        $raw_id = (string) $raw_id;
        if ( ! ctype_digit( $raw_id ) || strlen( $raw_id ) > 20 ) {
            wp_die( esc_html__( 'Invalid customer identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        // absint() can saturate an oversized decimal string into a different ID.
        $valid_id = filter_var( $raw_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
        if ( false === $valid_id ) {
            wp_die( esc_html__( 'Invalid customer identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        $id = (int) $valid_id;
        $fields = array();
        foreach ( array( 'name' => 190, 'email' => 190, 'phone' => 60 ) as $key => $max_length ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- type and length are checked on the raw field; it is unslashed here and sanitized on the following lines.
            $raw_field = $_POST[ $key ] ?? '';
            if ( ! is_string( $raw_field ) || strlen( $raw_field ) > 4 * $max_length ) {
                wp_die( esc_html__( 'Invalid customer field.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
            $raw = wp_unslash( $raw_field );
            $fields[ $key ] = 'email' === $key ? sanitize_email( $raw ) : sanitize_text_field( $raw );
            if ( strlen( $fields[ $key ] ) > $max_length ) {
                wp_die( esc_html__( 'Customer field is too long.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
            if ( 'email' === $key && '' !== trim( $raw ) && ( ! is_email( $raw ) || ! is_email( $fields[ $key ] ) ) ) {
                wp_die( esc_html__( 'Enter a valid email address.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
        }
        foreach ( array( 'address' => 2000, 'notes' => 5000 ) as $key => $max_length ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- type and length are checked on the raw field; it is unslashed here and sanitized on the following line.
            $raw_field = $_POST[ $key ] ?? '';
            if ( ! is_string( $raw_field ) || strlen( $raw_field ) > 4 * $max_length ) {
                wp_die( esc_html__( 'Invalid customer details.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
            $fields[ $key ] = sanitize_textarea_field( wp_unslash( $raw_field ) );
            if ( strlen( $fields[ $key ] ) > $max_length ) {
                wp_die( esc_html__( 'Customer details are too long.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
        }
        $result = $id ? TZSEM_Local_Customers::update( $id, $fields ) : TZSEM_Local_Customers::create( $fields );
        $status = $result ? 'saved' : 'error';
        $redirect_args = array( 'page' => 'tz-customers', 'tzsem_status' => $status );
        // Continue with the persisted local customer, not an unverified submitted ID.
        if ( $result ) { $redirect_args['customer'] = $id ? $id : (int) $result; }
        wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
        exit;
    }
    public static function page() {
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'Not permitted.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        // This read-only selector must not coerce floats, signed numbers or arrays to another customer ID.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter; no state change.
        $customer_selector = isset( $_GET['customer'] ) && is_string( $_GET['customer'] ) ? sanitize_text_field( wp_unslash( $_GET['customer'] ) ) : '';
        $id = preg_match( '/^[1-9][0-9]{0,18}$/D', $customer_selector )
            ? filter_var( $customer_selector, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : false;
        $id = false === $id ? 0 : (int) $id;
        $customer = $id ? TZSEM_Local_Customers::find( $id ) : null;
        if ( $id && ! $customer ) { echo '<div class="notice notice-error"><p>' . esc_html__( 'Customer not found.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; }
        echo '<div class="wrap"><h1>' . wp_kses( TZSEM_UI_Graphics::brand_html( 'customers' ), TZSEM_UI_Graphics::allowed_html() ) . esc_html__( 'Customers', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter; no state change.
        if ( isset( $_GET['tzsem_status'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter; no state change.
            $status = is_string( $_GET['tzsem_status'] ) ? sanitize_key( wp_unslash( $_GET['tzsem_status'] ) ) : '';
            echo '<div class="notice ' . ( 'saved' === $status ? 'notice-success' : 'notice-error' ) . '"><p>' . ( 'saved' === $status ? esc_html__( 'Customer saved.', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'Unable to save customer; check name and email.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p></div>';
        }
        echo '<div class="tzsem-card"><h2>' . esc_html( $customer ? __( 'Edit customer', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Add customer', 'titan-zero-scheduling-enquiries-manager' ) ) . '</h2>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tzsem_customer_save">';
        if ( $customer ) { echo '<input type="hidden" name="customer_id" value="' . absint( $customer['id'] ) . '">'; }
        wp_nonce_field( 'tzsem_customer_save', 'tzsem_customer_nonce' );
        echo '<div class="tzsem-customer-fields tzsem-form-grid">';
        foreach ( array( 'name' => __( 'Name', 'titan-zero-scheduling-enquiries-manager' ), 'email' => __( 'Email', 'titan-zero-scheduling-enquiries-manager' ), 'phone' => __( 'Phone', 'titan-zero-scheduling-enquiries-manager' ) ) as $key => $label ) {
            $type = 'email' === $key ? 'email' : ( 'phone' === $key ? 'tel' : 'text' );
            echo '<div><label for="tzsem-customer-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><input class="regular-text" id="tzsem-customer-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $customer[ $key ] ?? '' ) . '" ' . ( 'name' === $key ? 'required' : '' ) . '></div>';
        }
        foreach ( array( 'address' => __( 'Address', 'titan-zero-scheduling-enquiries-manager' ), 'notes' => __( 'Customer notes', 'titan-zero-scheduling-enquiries-manager' ) ) as $key => $label ) {
            echo '<div><label for="tzsem-customer-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><textarea class="large-text" id="tzsem-customer-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" rows="3" maxlength="' . ( 'address' === $key ? '2000' : '5000' ) . '">' . esc_textarea( $customer[ $key ] ?? '' ) . '</textarea></div>';
        }
        echo '</div><div class="tzsem-actions"><button class="button button-primary" type="submit">' . esc_html__( 'Save customer', 'titan-zero-scheduling-enquiries-manager' ) . '</button></div></form></div>';
        if ( $customer ) {
            echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=tz-customers' ) ) . '">' . esc_html__( 'Add another customer', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
        }
        // Existing local customers can open the existing read-only Add Booking route.
        if ( $customer && class_exists( 'TZSEM_Booking_View' ) && class_exists( 'TZSEM_Connected_Booking' ) ) {
            $calendar_names = TZSEM_Booking_View::calendar_names();
            $local_calendars = array();
            foreach ( $calendar_names as $calendar_id => $calendar_name ) {
                if ( TZSEM_Connected_Booking::local_write_allowed( $calendar_id ) ) {
                    $local_calendars[ $calendar_id ] = $calendar_name;
                }
            }
            echo '<div class="tzsem-card"><h2>' . esc_html__( 'Add booking', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
            if ( ! TZSEM_Booking_View::calendar_names_available() ) {
                echo '<p>' . esc_html__( 'Calendars could not be loaded. Reload this page.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            } elseif ( ! $local_calendars ) {
                echo '<p>' . esc_html__( 'No local booking calendar is available. Connected calendars use Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            } else {
                echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="tzsem"><input type="hidden" name="addbk" value="1"><input type="hidden" name="tz_sem_customer_id" value="' . esc_attr( $customer['id'] ) . '">';
                echo '<label for="tzsem-customer-calendar">' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</label> <select id="tzsem-customer-calendar" name="cal" required>';
                foreach ( $local_calendars as $calendar_id => $calendar_name ) {
                    echo '<option value="' . esc_attr( $calendar_id ) . '">' . esc_html( $calendar_name ) . '</option>';
                }
                echo '</select> <button class="button" type="submit">' . esc_html__( 'Open add booking', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
            }
            echo '</div>';
        }
        echo '<h2>' . esc_html__( 'Existing customers', 'titan-zero-scheduling-enquiries-manager' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Email', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Phone', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th>' . esc_html__( 'Action', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter, no mutation.
        $raw_before = isset( $_GET['customer_before'] ) && is_string( $_GET['customer_before'] ) ? sanitize_text_field( wp_unslash( $_GET['customer_before'] ) ) : '';
        $before = preg_match( '/^[1-9][0-9]{0,18}$/D', $raw_before ) ? filter_var( $raw_before, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : false;
        $before = false === $before ? 0 : (int) $before;
        $customer_rows = TZSEM_Local_Customers::search( '', array( 'limit' => 51, 'before_id' => $before ) );
        $available = is_array( $customer_rows );
        $has_more = $available && count( $customer_rows ) > 50;
        $customer_rows = $available ? array_slice( $customer_rows, 0, 50 ) : array();
        if ( ! $available ) {
            echo '<tr><td colspan="4">' . esc_html__( 'Customer records could not be loaded. Reload this page.', 'titan-zero-scheduling-enquiries-manager' ) . '</td></tr>';
        } elseif ( empty( $customer_rows ) ) {
            echo '<tr><td colspan="4">' . ( $before > 0 ? esc_html__( 'No older customer records.', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'No customers yet. Customer records will appear here.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</td></tr>';
        }
        foreach ( $customer_rows as $row ) {
            $edit_args = array( 'page' => 'tz-customers', 'customer' => (int) $row['id'] );
            if ( $before > 0 ) { $edit_args['customer_before'] = $before; }
            echo '<tr><td>' . esc_html( $row['name'] ) . '</td><td>' . wp_kses( TZSEM_UI_Graphics::channel_html( 'email', 24 ), TZSEM_UI_Graphics::allowed_html() ) . esc_html( $row['email'] ) . '</td><td>' . wp_kses( TZSEM_UI_Graphics::channel_html( 'phone', 24 ), TZSEM_UI_Graphics::allowed_html() ) . esc_html( $row['phone'] ) . '</td><td><a href="' . esc_url( add_query_arg( $edit_args, admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Edit', 'titan-zero-scheduling-enquiries-manager' ) . '</a></td></tr>';
        }
        echo '</tbody></table>';
        if ( $before > 0 || $has_more ) {
            echo '<nav class="tzsem-actions" aria-label="' . esc_attr__( 'Customer list pagination', 'titan-zero-scheduling-enquiries-manager' ) . '">';
            if ( $before > 0 ) {
                echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=tz-customers' ) ) . '">' . esc_html__( 'Newest customers', 'titan-zero-scheduling-enquiries-manager' ) . '</a> ';
            }
            if ( $has_more ) {
                $last = end( $customer_rows );
                echo '<a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'tz-customers', 'customer_before' => (int) $last['id'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Older customers', 'titan-zero-scheduling-enquiries-manager' ) . '</a>';
            }
            echo '</nav>';
        }
        echo '</div>';
    }
}
TZSEM_Customer_Admin::boot();
