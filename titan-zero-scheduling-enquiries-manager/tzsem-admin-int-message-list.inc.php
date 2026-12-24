<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-admin-int-message-list.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/includes/class-tzsem-request-scalar.php';
require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';
require_once __DIR__ . '/includes/class-tzsem-stored-data.php';
require_once __DIR__ . '/includes/class-tzsem-admin-filter-input.php';

require_once __DIR__ . '/includes/class-tzsem-lifecycle-rules.php';
require_once __DIR__ . '/includes/class-tzsem-admin-booking-access.php';
require_once __DIR__ . '/includes/class-tzsem-admin-mutation-request.php';
require_once __DIR__ . '/includes/class-tzsem-admin-action-result.php';
require_once __DIR__ . '/includes/class-tzsem-booking-delete-service.php';

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter; no state change.
$this->item = TZSEM_Admin_Request_Ids::calendar( $_GET );
if ( null === $this->item ) {
    wp_die( esc_html__( 'Invalid calendar identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
}

require_once __DIR__ . '/includes/class-tzsem-admin-report-scope.php';
$tzsem_report_company = TZSEM_Admin_Report_Scope::enforce( $this->item );

$current_user = wp_get_current_user();
$tzsem_current_user_access = current_user_can('tz_sem_access');

$tzsem_calendar_access_ids = TZSEM_Access_List::decode(
    $this->get_option( 'tz_sem_user_access', serialize( array() ) )
);
// The page capability is required. A delegated list (tz_sem_user_access) never opens the screen on its own (issue #189).
if ( ! is_admin() || ! $tzsem_current_user_access )
{
    echo esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' );
    exit;
}

// Never execute a booking mutation from a GET URL, even when it contains a nonce.
foreach ( array( 'statusmark', 'resend', 'delmark', 'del', 'ld', 'ud', 'lu' ) as $tzsem_mutation_key ) {
    if ( array_key_exists( $tzsem_mutation_key, $_GET ) ) {
        wp_die( esc_html__( 'Booking changes require a POST submission.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
    }
}
$tzsem_request_method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
// Booking actions are POST-only: verify the booking nonce before any POST field is read.
if ( 'POST' === $tzsem_request_method && ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_booking' ) ) {
    wp_die( esc_html__( 'Invalid booking action or security token.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}
$tzsem_mutation_request = 'POST' === $tzsem_request_method ? $_POST : array();
if ( ! TZSEM_Admin_Mutation_Request::validate( $tzsem_mutation_request ) ) {
    wp_die( esc_html__( 'Invalid booking action or security token.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}

// Authorize actual target rows before any bulk write, deletion or resend.
// The branch-specific CSRF nonce verification below remains required.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
if ( ! TZSEM_Admin_Booking_Access::authorize_request( $tzsem_mutation_request, $this->item ) ) {
    wp_die( esc_html__( 'You are not allowed to change these bookings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination parameter; no state change.
$tzsem_current_page = TZSEM_Admin_Request_Ids::page( $_GET );
if ( null === $tzsem_current_page ) {
    wp_die( esc_html__( 'Invalid page number.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
}
$tzsem_records_per_page = 50;

$tzsem_message = "";

if (isset($_POST['statusmark']) && tzsem_request_text( 'post', 'statusmark' ) != '')
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
    $tzsem_raw_status = isset($_POST['sbmi']) ? tzsem_request_text( 'post', 'sbmi' ) : null;
    $status = is_string($tzsem_raw_status) ? $tzsem_raw_status : null;

    if ( ! TZSEM_Lifecycle_Rules::is_allowed_admin_status( $status, $this->get_status_list() ) ) {
        $tzsem_message = __('Invalid booking status; no bookings were changed.','titan-zero-scheduling-enquiries-manager');
    } else {
        $tzsem_selected = 0;
        $tzsem_updated = 0;
        $tzsem_failed = 0;
        for ( $tzsem_i = 0; $tzsem_i <= $tzsem_records_per_page; $tzsem_i++ ) {
            $tzsem_c_value = tzsem_request_text( 'post', 'c' . $tzsem_i );
            if ( '' === $tzsem_c_value ) { continue; }
            $tzsem_selected++;
            if ( true === $this->update_status( absint( $tzsem_c_value ), $status ) ) {
                $tzsem_updated++;
            } else {
                $tzsem_failed++;
            }
        }
        $tzsem_message = TZSEM_Admin_Action_Result::bulk_status_message( $tzsem_selected, $tzsem_updated, $tzsem_failed );
    }
}
else if (isset($_POST['resend']) && tzsem_request_text( 'post', 'resend' ) != '')
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
    $tzsem_resend_result = $this->ready_to_go_reservation( absint( tzsem_request_text( 'post', 'resend' ) ), '', true );
    $tzsem_message = false === $tzsem_resend_result
        ? __( 'Unable to process notification resend for this booking.', 'titan-zero-scheduling-enquiries-manager' )
        : __( 'Notification resend request processed; delivery is not guaranteed.', 'titan-zero-scheduling-enquiries-manager' );
}
else if (isset($_POST['delmark']) && tzsem_request_text( 'post', 'delmark' ) != '')
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
    $tzsem_selected_ids = array();
    for ( $tzsem_i = 0; $tzsem_i <= $tzsem_records_per_page; $tzsem_i++ ) {
        $tzsem_c_value = tzsem_request_text( 'post', 'c' . $tzsem_i );
        if ( '' !== $tzsem_c_value ) {
            $tzsem_selected_ids[] = $tzsem_c_value; // Authorised and validated above.
        }
    }
    $tzsem_delete_result = TZSEM_Booking_Delete_Service::delete_selected( $tzsem_selected_ids, $this->item, (int) TZSEM_Scoped_Store::company_id(), $wpdb );
    $tzsem_message = TZSEM_Admin_Action_Result::bulk_delete_message( $tzsem_delete_result );
    if ( $tzsem_delete_result['deleted'] > 0 ) {
        do_action( 'tzsem_cache_clean', $this->item );
    }
}
else if (isset($_POST['del']) && tzsem_request_text( 'post', 'del' ) == 'all')
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
    $tzsem_local_company = (int) TZSEM_Scoped_Store::company_id(); // Company-scoped: "delete all" removes only this company's bookings.
    if ( $tzsem_local_company > 0 ) {
        $tzsem_table = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
        // Delete only rows in a scoped snapshot using the receipt-aware path; a concurrent new booking must not be included.
        $tzsem_photo_ids = ( $this->item == '' || $this->item == '0' )
            ? $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE company_id=%d', $tzsem_table, $tzsem_local_company ) )
            : $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE formid=%d AND company_id=%d', $tzsem_table, absint( $this->item ), $tzsem_local_company ) );
        if ( ! is_array( $tzsem_photo_ids ) || ! empty( $wpdb->last_error ) ) {
            $tzsem_message = __( 'Unable to check bookings; no bookings were deleted.', 'titan-zero-scheduling-enquiries-manager' );
        } else {
            $tzsem_delete_result = array( 'selected' => 0, 'deleted' => 0, 'failed' => 0 );
            foreach ( array_chunk( $tzsem_photo_ids, 50 ) as $tzsem_chunk ) {
                $tzsem_chunk_result = TZSEM_Booking_Delete_Service::delete_selected( $tzsem_chunk, '' === $this->item ? 0 : $this->item, $tzsem_local_company, $wpdb );
                foreach ( $tzsem_chunk_result as $tzsem_result_key => $tzsem_result_count ) { $tzsem_delete_result[ $tzsem_result_key ] += $tzsem_result_count; }
            }
            $tzsem_message = TZSEM_Admin_Action_Result::bulk_delete_message( $tzsem_delete_result );
            if ( $tzsem_delete_result['deleted'] > 0 ) { do_action( 'tzsem_cache_clean', $this->item ); }
        }
    } else {
        $tzsem_message = __( 'The business context is unavailable; no bookings were deleted.', 'titan-zero-scheduling-enquiries-manager' );
    }
}
// Payment status is owned by Titan Zero Invoicing (19 Oct split). Scheduling & Enquiries Manager no longer writes a paid flag.
else if (isset($_POST['ld']) && tzsem_request_text( 'post', 'ld' ) != '')
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
    $tzsem_delete_result = TZSEM_Booking_Delete_Service::delete_selected(
        array( tzsem_request_text( 'post', 'ld' ) ), $this->item, (int) TZSEM_Scoped_Store::company_id(), $wpdb
    );
    $tzsem_message = TZSEM_Admin_Action_Result::single_delete_message( $tzsem_delete_result );
    if ( $tzsem_delete_result['deleted'] > 0 ) {
        do_action( 'tzsem_cache_clean', $this->item );
    }
}
else if (isset($_POST['ud']) && tzsem_request_text( 'post', 'ud' ) != '')
{
    if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
    $tzsem_raw_status = isset($_POST['status']) ? tzsem_request_text( 'post', 'status' ) : null;
    $status = is_string($tzsem_raw_status) ? $tzsem_raw_status : null;

    if ( ! TZSEM_Lifecycle_Rules::is_allowed_admin_status( $status, $this->get_status_list() ) ) {
        $tzsem_message = __('Invalid booking status; no change was made.','titan-zero-scheduling-enquiries-manager');
    } else {
        $tzsem_status_updated = isset( $_POST['udidx'] )
            ? $this->update_status( absint( tzsem_request_text( 'post', 'ud' ) ), $status, absint( tzsem_request_text( 'post', 'udidx' ) ) )
            : $this->update_status( absint( tzsem_request_text( 'post', 'ud' ) ), $status );
        $tzsem_message = true === $tzsem_status_updated
            ? __( 'Status updated', 'titan-zero-scheduling-enquiries-manager' )
            : __( 'Status was not changed; verify the booking and its current status.', 'titan-zero-scheduling-enquiries-manager' );

        if ( true === $tzsem_status_updated && ! empty( $_POST['or'] ) && tzsem_request_text( 'post', 'or' ) === 'shlist' )
        {
          $tzsem_go = 'admin.php?page=' . $this->menu_parameter . '&schedule=1&cal=' . intval(tzsem_request_text( 'get', "cal" )) . '#sb' . intval(tzsem_request_text( 'post', "ud" )) . '_' . intval(tzsem_request_text( 'post', "udidx" ));
          if ( ! headers_sent() ) {
              wp_safe_redirect( admin_url( $tzsem_go ) );
          } else {
              printf( '<meta http-equiv="refresh" content="0;url=%s" />', esc_url( admin_url( $tzsem_go ) ) );
          }
          exit;
        }
    }
}

if ($this->item != 0)
    $tzsem_myform = $wpdb->get_results( $wpdb->prepare('SELECT * FROM %i WHERE id=%d AND company_id=%d', $wpdb->prefix . TZSEM_Tables::FORMS, $this->item, TZSEM_Scoped_Store::company_id()) ); 

list( $tzsem_valid_from, $tzsem_valid_to ) = TZSEM_Admin_Filter_Input::enforce( $_GET, $this->get_option( 'date_format', 'mm/dd/yy' ) );
$tzsem_rawfrom = TZSEM_Admin_Filter_Input::text( $_GET, 'dfrom', 80 );
$tzsem_rawto = TZSEM_Admin_Filter_Input::text( $_GET, 'dto', 80 );
$tzsem_raw_search = TZSEM_Admin_Filter_Input::text( $_GET, 'search', 200 );
if ( null === $tzsem_raw_search ) {
    wp_die( esc_html__( 'Invalid search filter.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
}
$tzsem_search_on = ( '' !== $tzsem_raw_search ) ? 1 : 0;
$tzsem_search    = '';
if ( $tzsem_search_on ) {
    $search      = $tzsem_raw_search;
    $tzsem_search = '%' . $wpdb->esc_like( $search ) . '%';
}


$tzsem_from_on = null !== $tzsem_valid_from ? 1 : 0;
$tzsem_from = $tzsem_valid_from ?? '';
$tzsem_to_on = null !== $tzsem_valid_to ? 1 : 0;
$tzsem_to = ( $tzsem_valid_to ?? '' ) . ' 23:59:59';

$tzsem_form_on = ( $this->item != 0 ) ? 1 : 0;
$tzsem_local_form_id = (int) $this->item;

$tzsem_table_name = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
// First Query: Pagination Count
$tzsem_eventscount = $wpdb->get_results( $wpdb->prepare(
    "SELECT count(id) as ck FROM %i WHERE company_id=%d
    AND ( %d = 0 OR (data LIKE %s OR posted_data LIKE %s) )
    AND ( %d = 0 OR (`time` >= %s) )
    AND ( %d = 0 OR (`time` <= %s) )
    AND ( %d = 0 OR formid = %d )",
    $tzsem_table_name, $tzsem_report_company, $tzsem_search_on, $tzsem_search, $tzsem_search, $tzsem_from_on, $tzsem_from, $tzsem_to_on, $tzsem_to, $tzsem_form_on, $tzsem_local_form_id
) );

if ( ! is_array( $tzsem_eventscount ) || ! isset( $tzsem_eventscount[0]->ck ) || ! empty( $wpdb->last_error ) ) {
    wp_die( esc_html__( 'Unable to read booking totals.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) );
}
$tzsem_total_pages = ceil( max( 0, (int) $tzsem_eventscount[0]->ck ) / $tzsem_records_per_page );

$tzsem_offset = ( $tzsem_current_page - 1 ) * $tzsem_records_per_page;

// Second Query: Items
$tzsem_events = $wpdb->get_results( $wpdb->prepare(
    "SELECT * FROM %i WHERE company_id=%d
    AND ( %d = 0 OR (data LIKE %s OR posted_data LIKE %s) )
    AND ( %d = 0 OR (`time` >= %s) )
    AND ( %d = 0 OR (`time` <= %s) )
    AND ( %d = 0 OR formid = %d )
    ORDER BY `time` DESC LIMIT %d, %d",
    $tzsem_table_name, $tzsem_report_company, $tzsem_search_on, $tzsem_search, $tzsem_search, $tzsem_from_on, $tzsem_from, $tzsem_to_on, $tzsem_to, $tzsem_form_on, $tzsem_local_form_id, $tzsem_offset, $tzsem_records_per_page
) );
if ( ! is_array( $tzsem_events ) || ! empty( $wpdb->last_error ) ) {
    wp_die( esc_html__( 'Unable to read bookings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) );
}
$tzsem_nonce = wp_create_nonce( 'tz_sem_actions_booking' );

?>
<div class="wrap tzsem-admin-page tzsem-page tzsem-page-bookings">
    <h1 class="wp-heading-inline"><?php esc_html_e('Booking Orders','titan-zero-scheduling-enquiries-manager'); ?> - <?php if ($this->item != 0) echo esc_html( ! empty( $tzsem_myform ) ? $tzsem_myform[0]->form_name : __( 'Calendar not found', 'titan-zero-scheduling-enquiries-manager' ) ); else echo esc_html__( 'All forms', 'titan-zero-scheduling-enquiries-manager' ); ?></h1>
    <a href="<?php echo esc_url(admin_url('admin.php?page='.$this->menu_parameter));?>" class="page-title-action">&larr; <?php esc_html_e('Return to the calendars list','titan-zero-scheduling-enquiries-manager'); ?></a>
    <hr class="wp-header-end">
    <?php if ( $this->item != 0 && empty( $tzsem_myform ) ) { echo '<div class="notice notice-error"><p>' . esc_html__( 'This calendar was not found for the current company.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>'; } ?>

    <?php if ($tzsem_message && !isset($_POST['ud'])) echo "<div id='setting-error-settings_updated' class='updated notice is-dismissible'><p><strong>".esc_html($tzsem_message)."</strong></p></div>"; ?>

<?php
    // Bookings list behaviour lives in js/inline/. Page values reach it through wp_localize_script().
    wp_enqueue_script( 'tzsem-adminb-message-paging', plugins_url( 'js/inline/adminb-message-paging.js', __FILE__ ), array(), '2.0.1', true );
    wp_enqueue_script( 'tzsem-adminb-message-list', plugins_url( 'js/inline/adminb-message-list.js', __FILE__ ), array( 'jquery' ), '2.0.1', true );
    wp_localize_script( 'tzsem-adminb-message-list', 'tzsemAdminBList', array(
        'page'    => $this->menu_parameter,
        'nonce'   => $tzsem_nonce,
        'cal'     => intval(tzsem_request_text( 'get', "cal" )),
        'strings' => array(
            'confirmResend' => __( 'Are you sure that you want to resend the notification emails for this item?', 'titan-zero-scheduling-enquiries-manager' ),
            'confirmDelete' => __( 'Are you sure that you want to delete this item?', 'titan-zero-scheduling-enquiries-manager' ),
            'sending'       => __( 'Sending...', 'titan-zero-scheduling-enquiries-manager' ),
            'sent'          => __( 'Sent!', 'titan-zero-scheduling-enquiries-manager' ),
        ),
    ) );
    ?>

    <div class="tablenav top">
        <form action="admin.php" method="get" style="display:inline-block; margin-bottom: 10px;">
            <input type="hidden" name="page" value="<?php echo esc_attr($this->menu_parameter); ?>" />
            <input type="hidden" name="cal" value="<?php echo esc_attr($this->item); ?>" />
            <input type="hidden" name="list" value="1" />
            <input type="hidden" name="anonce" value="<?php echo esc_attr( wp_create_nonce( 'tz_sem_actions_booking' ) ); ?>" />
            
            <div class="alignleft actions tzsemno-wrap-div">
                <select id="cal" name="cal" class="selectmh">
                    <?php if ($tzsem_current_user_access) { ?> <option value="0">[<?php esc_html_e('All Items','titan-zero-scheduling-enquiries-manager'); ?>]</option><?php } ?>
                    <?php
                    $tzsem_myrows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE company_id=%d', $wpdb->prefix . TZSEM_Tables::FORMS, $tzsem_report_company ) );
                    $tzsem_saved_id = $this->item;
                    foreach ($tzsem_myrows as $tzsem_item) {
                        $this->setId($tzsem_item->id);
                        $tzsem_calendar_access_ids = TZSEM_Access_List::decode(
                            $this->get_option( 'tz_sem_user_access', serialize( array() ) )
                        );
                        if ( $tzsem_current_user_access || in_array( (int) $current_user->ID, $tzsem_calendar_access_ids, true ) )
                            echo '<option value="'.esc_attr($tzsem_item->id).'"'.(intval($tzsem_item->id)==intval($tzsem_saved_id)?" selected":"").'>'.esc_html($tzsem_item->form_name).'</option>';
                    }
                    $this->setId($tzsem_saved_id);
                    ?>
                </select>
                
                <input  type="search" name="search" placeholder="<?php esc_attr_e('Search...','titan-zero-scheduling-enquiries-manager'); ?>" value="<?php echo esc_attr($tzsem_raw_search); ?>">
                <input autocomplete="off" type="date" id="dfrom" name="dfrom" placeholder="<?php esc_attr_e('From','titan-zero-scheduling-enquiries-manager'); ?>" value="<?php echo esc_attr($tzsem_rawfrom); ?>" size="10">
                <input autocomplete="off" type="date" id="dto" name="dto" placeholder="<?php esc_attr_e('To','titan-zero-scheduling-enquiries-manager'); ?>" value="<?php echo esc_attr($tzsem_rawto); ?>" size="10">
                
                <input type="submit" name="ds" value="<?php esc_html_e('Filter','titan-zero-scheduling-enquiries-manager'); ?>" class="button buttonnf">
                <input type="submit" name="<?php echo esc_attr($this->prefix); ?>_csv1" value="<?php esc_html_e('Export CSV','titan-zero-scheduling-enquiries-manager'); ?>" class="button buttonnf">
            </div>
        </form>


        <div class="tablenav-pages tzsem-wp-pagination<?php if($tzsem_total_pages <= 1) echo ' one-page'; ?>">
            <?php if ( $tzsem_total_pages > 0 ) : ?>
                <span class="displaying-num"><?php
	/* translators: %s: Number of items. */
	echo esc_html( sprintf( _n( '%s item', '%s items', $tzsem_eventscount[0]->ck, 'titan-zero-scheduling-enquiries-manager' ), number_format_i18n( $tzsem_eventscount[0]->ck ) ) );
	?></span>
                
                <?php 
                // Build the base URL for the pagination links
                $tzsem_base_url = 'admin.php?page='.sanitize_key($this->menu_parameter).'&cal='.intval($this->item).'&list=1&dfrom='.rawurlencode(sanitize_text_field($tzsem_rawfrom)).'&dto='.rawurlencode(sanitize_text_field($tzsem_rawto)).'&search='.rawurlencode($this->clean_sanitize($tzsem_raw_search));
                ?>
                <span class="pagination-links">
                    <?php if ( $tzsem_current_page == 1 ) : ?>
                        <span class="tablenav-pages-navspan button disabled" aria-hidden="true">&laquo;</span>
                        <span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span>
                    <?php else : ?>
                        <a class="first-page button" href="<?php echo esc_url($tzsem_base_url . '&p=1'); ?>"><span class="screen-reader-text"><?php esc_html_e( 'First page', 'titan-zero-scheduling-enquiries-manager' ); ?></span><span aria-hidden="true">&laquo;</span></a>
                        <a class="prev-page button" href="<?php echo esc_url($tzsem_base_url . '&p=' . ($tzsem_current_page - 1)); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Previous page', 'titan-zero-scheduling-enquiries-manager' ); ?></span><span aria-hidden="true">&lsaquo;</span></a>
                    <?php endif; ?>

                    <span class="paging-input">
                        <label for="current-page-selector" class="screen-reader-text"><?php esc_html_e( 'Current Page', 'titan-zero-scheduling-enquiries-manager' ); ?></label>
                        <input class="current-page" id="current-page-selector" type="text" name="p" value="<?php echo esc_attr( $tzsem_current_page ); ?>" size="<?php echo intval(strlen( (string) $tzsem_total_pages )); ?>" aria-describedby="table-paging" data-base-url="<?php echo esc_url( $tzsem_base_url ); ?>">
                        <span class="tablenav-paging-text"> <?php esc_html_e( 'of', 'titan-zero-scheduling-enquiries-manager' ); ?> <span class="total-pages"><?php echo esc_html( number_format_i18n( $tzsem_total_pages ) ); ?></span></span>
                    </span>

                    <?php if ( $tzsem_current_page == $tzsem_total_pages ) : ?>
                        <span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>
                        <span class="tablenav-pages-navspan button disabled" aria-hidden="true">&raquo;</span>
                    <?php else : ?>
                        <a class="next-page button" href="<?php echo esc_url($tzsem_base_url . '&p=' . ($tzsem_current_page + 1)); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Next page', 'titan-zero-scheduling-enquiries-manager' ); ?></span><span aria-hidden="true">&rsaquo;</span></a>
                        <a class="last-page button" href="<?php echo esc_url($tzsem_base_url . '&p=' . $tzsem_total_pages); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Last page', 'titan-zero-scheduling-enquiries-manager' ); ?></span><span aria-hidden="true">&raquo;</span></a>
                    <?php endif; ?>
                </span>
            <?php endif; ?>
        </div>
    </div>
    <div class="clear"></div>
    <div id="tzsem_printable_contents">
        <form name="tzsem_table_form" id="tzsem_table_form" action="<?php echo esc_url( admin_url( 'admin.php?page=' . rawurlencode( $this->menu_parameter ) . '&cal=' . (int) $this->item . '&list=1' ) ); ?>" method="post">
            <input type="hidden" name="page" value="<?php echo esc_attr($this->menu_parameter); ?>" />
            <input type="hidden" name="cal" value="<?php echo intval(tzsem_request_text( 'get', "cal" )); ?>" />
            <input type="hidden" name="list" value="1" />
            <input type="hidden" name="anonce" value="<?php echo esc_attr( wp_create_nonce( 'tz_sem_actions_booking' ) ); ?>" />
            <input type="hidden" name="delmark" value="1" />
            <input type="hidden" name="statusmark" value="" />
            <input type="hidden" name="sbmi" value="" /> 
            <input type="hidden" name="anonce" value="<?php echo esc_attr($tzsem_nonce); ?>" />
            <div class="tzsem-orderssection-container">
            <table class="wp-list-table widefat fixed striped tzsem-orders-list">
                <thead>
                <tr>
                    <td id="cb" class="manage-column column-cb check-column"><input type="checkbox" name="tzsemcontrolck" id="tzsemcontrolck" value="" data-tzsem-action="mark-all"></td>
                    <th scope="col" class="manage-column column-id" ><?php esc_html_e('ID','titan-zero-scheduling-enquiries-manager'); ?></th>
                    <th scope="col" class="manage-column column-date" ><?php esc_html_e('Submission Date','titan-zero-scheduling-enquiries-manager'); ?></th>
                    <th scope="col" class="manage-column column-email" ><?php esc_html_e('Email','titan-zero-scheduling-enquiries-manager'); ?></th>
                    <th scope="col" class="manage-column column-message" ><?php esc_html_e('Message','titan-zero-scheduling-enquiries-manager'); ?></th>
                    <th scope="col" class="manage-column column-options tzsemnopr"><?php esc_html_e('Actions','titan-zero-scheduling-enquiries-manager'); ?></th>
                </tr>
                </thead>
                <tbody id="the-list">
                 <?php for ($tzsem_i=0; $tzsem_i<$tzsem_records_per_page; $tzsem_i++) if (isset($tzsem_events[$tzsem_i])) {
                          $tzsem_posted_data = TZSEM_Stored_Data::decode_booking($tzsem_events[$tzsem_i]->posted_data);
                          $tzsem_cancelled = 0;
                          $status = '';
                          if (!is_array($tzsem_posted_data)) $tzsem_posted_data = array();
                          if (!isset($tzsem_posted_data["apps"]) || !is_array($tzsem_posted_data["apps"])) $tzsem_posted_data["apps"] = array();
                          for($tzsem_k=0; $tzsem_k<count($tzsem_posted_data["apps"]); $tzsem_k++)
                              if (isset($tzsem_posted_data["apps"][$tzsem_k]["cancelled"]) && $tzsem_posted_data["apps"][$tzsem_k]["cancelled"] != '') {
                                  $tzsem_cancelled++;
                                  $status = $tzsem_posted_data["apps"][$tzsem_k]["cancelled"];
                              }
                          if ($tzsem_cancelled && $tzsem_cancelled != count($tzsem_posted_data["apps"])) 
                             $status = '';                    
                 ?>
                  <tr class="<?php if ( $tzsem_cancelled && $tzsem_cancelled == count( $tzsem_posted_data["apps"] ) && $status != 'Attended') { echo 'tz_sem_cancelled'; } ?>" valign="top">
                    <th scope="row" class="check-column"><input type="checkbox" name="c<?php echo intval($tzsem_i); ?>" value="<?php echo intval($tzsem_events[$tzsem_i]->id); ?>" /></th>
                    <td><?php echo intval($tzsem_events[$tzsem_i]->id); ?></td>
                    <td><?php echo esc_html($this->format_date(substr($tzsem_events[$tzsem_i]->time,0,16)).gmdate(" H:i",strtotime($tzsem_events[$tzsem_i]->time))); ?></td>
                    <td><a href="<?php echo esc_url( 'mailto:' . sanitize_email($tzsem_events[$tzsem_i]->notifyto) ); ?>"><?php echo esc_html(sanitize_email($tzsem_events[$tzsem_i]->notifyto)); ?></a></td>
                    <td class="tzsemmessage">
                      <div class="tzsemmessagemw">
                        <?php
                        if ( $tzsem_cancelled && $tzsem_cancelled != count( $tzsem_posted_data["apps"] ) ) echo '<div class="notice notice-warning inline"><p><strong>* '.esc_html(__('Contains','titan-zero-scheduling-enquiries-manager')).' '.esc_html($tzsem_cancelled).' '.esc_html(__('non-approved or cancelled dates','titan-zero-scheduling-enquiries-manager')).'. <a href="'.esc_url( add_query_arg( array( 'page' => sanitize_key( $this->menu_parameter ), 'cal' => absint( $this->item ), 'schedule' => 1 ), admin_url( 'admin.php' ) ) ).'">'.esc_html(__('See details in schedule','titan-zero-scheduling-enquiries-manager')).'</a>.</strong></p></div>';
                        
                        $tzsem_raw_message = isset( $tzsem_events[$tzsem_i]->data ) && is_scalar( $tzsem_events[$tzsem_i]->data )
                            ? (string) $tzsem_events[$tzsem_i]->data : '';
                        $tzsem_data = nl2br( esc_html( $tzsem_raw_message ) );
                        // Legacy attachment entries use a matching <field> and <field>_url pair.
                        // Reject malformed stored values; never derive an HTML attribute from arrays.
                        foreach ( $tzsem_posted_data as $tzsem_item => $tzsem_value ) {
                            if ( ! is_string( $tzsem_item ) || substr( $tzsem_item, -4 ) !== '_url' ) { continue; }
                            $tzsem_base_key = substr( $tzsem_item, 0, -4 );
                            if ( '' === $tzsem_base_key || ! isset( $tzsem_posted_data[ $tzsem_base_key ] ) ||
                                ! is_scalar( $tzsem_posted_data[ $tzsem_base_key ] ) ) { continue; }
                            $tzsem_label = (string) $tzsem_posted_data[ $tzsem_base_key ];
                            $tzsem_url = is_array( $tzsem_value ) && isset( $tzsem_value[0] ) && is_string( $tzsem_value[0] )
                                ? $tzsem_value[0] : ( is_string( $tzsem_value ) ? $tzsem_value : '' );
                            $tzsem_safe_url = esc_url( $tzsem_url, array( 'http', 'https' ) );
                            if ( '' === $tzsem_label || '' === $tzsem_safe_url ) { continue; }
                            $tzsem_data = str_replace(
                                esc_html( $tzsem_label ),
                                '<a href="' . esc_url( $tzsem_safe_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $tzsem_label ) . '</a><br />',
                                $tzsem_data
                            );
                        }
                        // Never reverse HTML escaping for stored messages. Any genuine image markup must be independently validated by wp_kses().
                        echo '<div class="tzsem-appointment-header">'; // style="display:none"
                        $tzsem_filtered = apply_filters( 'tzsem_booking_orders_item', $tzsem_data, $tzsem_posted_data );
                        $tzsem_data = str_replace('<br /><br />', '</div><div>',$this->filter_allowed_tags($tzsem_filtered));

                        $tzsem_appts = "";

                        foreach ( $tzsem_posted_data['apps'] as $tzsem_app ) {
                            if ( ! is_array( $tzsem_app ) ) { continue; }
                            // Booking data may predate the current schema or have been corrupted.
                            // Never pass arrays/objects to WordPress escaping or date functions.
                            $tzsem_date = isset( $tzsem_app['date'] ) && is_scalar( $tzsem_app['date'] ) ? (string) $tzsem_app['date'] : '';
                            $tzsem_slot = isset( $tzsem_app['slot'] ) && is_scalar( $tzsem_app['slot'] ) ? (string) $tzsem_app['slot'] : '';
                            $tzsem_service = isset( $tzsem_app['service'] ) && is_scalar( $tzsem_app['service'] ) ? (string) $tzsem_app['service'] : '';
                            $tzsem_quant = isset( $tzsem_app['quant'] ) && is_numeric( $tzsem_app['quant'] ) ? (int) $tzsem_app['quant'] : 0;
                            if ( '' === $tzsem_date || '' === $tzsem_slot ) { continue; }
                            $tzsem_appts .= '<div class="tzsem-appointment-badge">' .
                                '<span class="dashicons dashicons-clock"></span>' .
                                '<span class="tzsem-time">' . esc_html( $this->format_date( $tzsem_date ) ) . ' ' . esc_html( $tzsem_slot ) .
                                ( $tzsem_quant > 1 ? ' (' . esc_html( (string) $tzsem_quant ) . ')' : '' ) . '</span>' .
                                '<span class="tzsem-service">' . esc_html( $tzsem_service ) . '</span></div>';
                        }

                        
                        if ( class_exists( 'TZSEM_Booking_Uploads' ) ) {
                            // Built with esc_url and esc_html; links are nonce-bound staff requests, never public file addresses.
                            $tzsem_appts .= TZSEM_Booking_Uploads::admin_links( (int) $tzsem_events[$tzsem_i]->id, $tzsem_posted_data );
                        }
                        echo wp_kses( $tzsem_appts, array( 'div' => array( 'class' => true ), 'span' => array( 'class' => true, 'aria-hidden' => true ), 'a' => array( 'href' => true ) ) ) . '</div><div style="display:none">' . wp_kses( $tzsem_data, $this->tags_allowed );
                        echo '</div>';
                        
                        
                        ?>
                       </div>
                    </td>
                    <td class="tzsemnopr">
                      <div style="margin-bottom: 5px;">
                          <?php $this->render_status_box('sb'.intval($tzsem_events[$tzsem_i]->id), $status); ?>
                      </div>
                    <div class="row-actions visible">
                          <span class="inline"><a href="#" data-tzsem-action="resend" data-id="<?php echo intval($tzsem_events[$tzsem_i]->id); ?>"><?php esc_html_e('Resend Email','titan-zero-scheduling-enquiries-manager'); ?></a> | </span>
                          <span class="trash"><a href="#" data-tzsem-action="delete-row" data-id="<?php echo intval($tzsem_events[$tzsem_i]->id); ?>" class="submitdelete"><?php esc_html_e('Delete','titan-zero-scheduling-enquiries-manager'); ?></a></span>
                      </div>                      
                    </td>
                  </tr>
                 <?php } ?>
                </tbody>
            </table>
            </div>
            
            <div class="tzsemnoprint tablenav bottom" style="margin-top: 15px;">
                <div class="alignleft actions">
                    <?php $this->render_status_box('statusbox_markeditems', ''); ?>
                    <input class="button" type="button" name="pbutton" value="<?php esc_html_e('Apply Status','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="apply-status" />
                    <input class="button" type="button" name="pbutton" value="<?php esc_html_e('Delete Selected','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="delete-marked" style="margin-left: 10px;" /> 
                </div>
                <div class="alignright actions">
                    <input class="button" type="button" value="<?php esc_html_e('Print List','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="print" style="margin-right:20px;" />
                    <input class="button button-link-delete" type="button" name="pbutton" value="<?php esc_html_e('Delete ALL Bookings','titan-zero-scheduling-enquiries-manager'); ?>" data-tzsem-action="delete-all" />
                </div>
                <div class="clear"></div>
            </div>
        </form>
    </div>
</div>

