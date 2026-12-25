<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-main-class.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/includes/class-tzsem-request-scalar.php';

require_once dirname( __FILE__ ) . '/includes/class-tzsem-access-list.php';
require_once __DIR__ . '/includes/class-tzsem-stored-data.php';
require_once __DIR__ . '/includes/class-tzsem-public-slot-records.php';
add_action( 'admin_notices', array( 'TZSEM_Public_Slot_Records', 'admin_notice' ) );

class TZSEM_SchedulingPlugin extends TZSEM_BOOK_BaseClass {

    private $menu_parameter = 'tzsem';
    private $prefix = 'tz_sem_scheduling';
    private $plugin_name = 'Scheduling & Enquiries Manager';
    private $plugin_URL = '';
    public $table_items = TZSEM_Tables::FORMS;
    public $table_messages = TZSEM_Tables::BOOKINGS;
    public $print_counter = 1;
    private $include_user_data_csv = false;
    // true: every booking submission must carry a valid 'tz_sem_actions_bookingform' nonce (the hidden anonce field) before any posted value is read.
    private $booking_form_nonce = true;
    public $TZSEM_CFPP_global_templates;
    protected $postURL;

    protected $paid_statuses = array('Pending','Cancelled','Cancelled by customer','Rejected','Attended');
    public $shorttag = 'TZSEM_SCHEDULING';
    const BLOCKED_BY_ADMIN_INDICATOR = 'BLOCKED@BY.ADMIN';
    public $blocked_by_admin_indicator = self::BLOCKED_BY_ADMIN_INDICATOR;

    protected $tags_allowed = array(
                                  'a' => array(
                                      'href' => array(),
                                      'title' => array(),
                                      'target' => array(),
                                      'style' => array(),
                                      'class' => array(),
                                  ),
                                  'br' => array(),
                                  'em' => array(),
                                  'b' => array(),
                                  'strong' => array(),
                                  'img' => array(
                                            'src' => array(),
                                            'width' => array(),
                                            'height' => array(),
                                            'border' => array(),
                                            'style' => array(),
                                            'class' => array(),
                                            ),
                              );

    public function _install() {
        global $wpdb;

        // New installs start with Onboarding and the dashboard widget on. Quotes now belong to Titan Zero Quotes.
        // An existing site keeps whatever it has chosen on the Add-ons page.
        if ( false === get_option( 'tz_sem_addons_active_list', false ) ) {
            update_option( 'tz_sem_addons_active_list', array( 'tzsem-Onboarding', 'tzsem-DashboardWidget' ) );
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();

        $table_messages = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
        $sql_messages   = "CREATE TABLE {$table_messages} (
            id int(10) NOT NULL AUTO_INCREMENT,
            formid INT NOT NULL,
            time datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
            ipaddr VARCHAR(250) DEFAULT '' NOT NULL,
            notifyto VARCHAR(250) DEFAULT '' NOT NULL,
            data mediumtext,
            posted_data mediumtext,
            whoadded VARCHAR(250) DEFAULT '' NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 0,
            KEY company_id (company_id),
            UNIQUE KEY id (id)
        ) {$charset_collate};";

        dbDelta( $sql_messages );

        $table_forms = $wpdb->prefix . TZSEM_Tables::FORMS;
        $sql_forms   = "CREATE TABLE {$table_forms} (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            company_id bigint(20) unsigned NOT NULL DEFAULT 0,
            form_name VARCHAR(250) DEFAULT '' NOT NULL,
            form_structure mediumtext,
            calendar_language VARCHAR(250) DEFAULT '' NOT NULL,
            date_format VARCHAR(250) DEFAULT '' NOT NULL,
            product_name VARCHAR(250) DEFAULT '' NOT NULL,
            pay_later_label VARCHAR(250) DEFAULT '' NOT NULL,
            defaultstatus VARCHAR(250) DEFAULT '' NOT NULL,
            defaultpaidstatus VARCHAR(250) DEFAULT '' NOT NULL,
            fp_from_email VARCHAR(250) DEFAULT '' NOT NULL,
            fp_from_name text,
            fp_destination_emails text,
            fp_subject text,
            fp_inc_additional_info VARCHAR(10) DEFAULT '' NOT NULL,
            fp_return_page VARCHAR(250) DEFAULT '' NOT NULL,
            fp_message text,
            fp_emailformat VARCHAR(10) DEFAULT '' NOT NULL,
            fp_emailtomethod VARCHAR(10) DEFAULT '' NOT NULL,
            fp_destination_emails_field VARCHAR(200) DEFAULT '' NOT NULL,
            cu_enable_copy_to_user VARCHAR(10) DEFAULT '' NOT NULL,
            cu_user_email_field VARCHAR(250) DEFAULT '' NOT NULL,
            cu_subject VARCHAR(250) DEFAULT '' NOT NULL,
            cu_message text,
            cu_emailformat VARCHAR(10) DEFAULT '' NOT NULL,
            fp_emailfrommethod VARCHAR(10) DEFAULT '' NOT NULL,
            vs_text_maxapp TEXT,
            vs_text_is_required TEXT,
            vs_text_is_email TEXT,
            vs_text_datemmddyyyy TEXT,
            vs_text_dateddmmyyyy TEXT,
            vs_text_number TEXT,
            vs_text_digits TEXT,
            vs_text_max TEXT,
            vs_text_min TEXT,
            vs_text_pageof TEXT,
            vs_text_submitbtn TEXT,
            vs_text_previousbtn TEXT,
            vs_text_nextbtn TEXT,
            vs_text_quantity TEXT,
            vs_text_cancel TEXT,
            vs_text_cost TEXT,
            vs_text_nomore TEXT,
            vs_text_nmore TEXT,
            tz_sem_user_access text,
            tz_sem_user_access_settings VARCHAR(10) DEFAULT '' NOT NULL,
            display_emails_endtime VARCHAR(10) DEFAULT '' NOT NULL,
            rep_enable VARCHAR(10) DEFAULT '' NOT NULL,
            rep_days VARCHAR(10) DEFAULT '' NOT NULL,
            rep_hour VARCHAR(10) DEFAULT '' NOT NULL,
            rep_emails text,
            rep_subject text,
            rep_emailformat VARCHAR(10) DEFAULT '' NOT NULL,
            rep_message text,
            cv_enable_captcha VARCHAR(20) DEFAULT '' NOT NULL,
            cv_width VARCHAR(20) DEFAULT '' NOT NULL,
            cv_height VARCHAR(20) DEFAULT '' NOT NULL,
            cv_chars VARCHAR(20) DEFAULT '' NOT NULL,
            cv_font VARCHAR(20) DEFAULT '' NOT NULL,
            cv_min_font_size VARCHAR(20) DEFAULT '' NOT NULL,
            cv_max_font_size VARCHAR(20) DEFAULT '' NOT NULL,
            cv_noise VARCHAR(20) DEFAULT '' NOT NULL,
            cv_noise_length VARCHAR(20) DEFAULT '' NOT NULL,
            cv_background VARCHAR(20) DEFAULT '' NOT NULL,
            cv_border VARCHAR(20) DEFAULT '' NOT NULL,
            cv_text_enter_valid_captcha VARCHAR(200) DEFAULT '' NOT NULL,
            UNIQUE KEY id (id),
            KEY company_id (company_id)
        ) {$charset_collate};";

        // Existing forms tables get company_id (and the default-company backfill) before dbDelta runs.
        // The default form insert below writes company_id, so it must exist even when Workspace's step 600 has not run.
        if ( class_exists( 'TZSEM_Business_Schema' ) ) {
            $tzsem_forms_default = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::legacy_owner() : 0;
            TZSEM_Business_Schema::ensure_company_column( TZSEM_Tables::FORMS, $tzsem_forms_default );
        }

        dbDelta( $sql_forms );


        // insert initial data
        $tzsem_local_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM %i", $wpdb->prefix.TZSEM_Tables::FORMS ) );
        // Seed only for a real company. With no membership the default form waits for tzsem_seed_form_for_member(), never company 0.
        if ( !$tzsem_local_count && TZSEM_Scoped_Store::company_id() > 0 )
        {
            define('TZSEM_BOOK_DEFAULT_fp_from_email', get_the_author_meta('user_email', get_current_user_id()) );
            define('TZSEM_BOOK_DEFAULT_fp_destination_emails', TZSEM_Settings_Extras::default_notify_email( TZSEM_BOOK_DEFAULT_fp_from_email ));
            $wpdb->insert( $wpdb->prefix.TZSEM_Tables::FORMS, array( 'company_id' => TZSEM_Scoped_Store::company_id(), 'id' => 1,
                                      'form_name' => 'Form 1',

                                      'form_structure' => $this->get_option('form_structure', TZSEM_BOOK_DEFAULT_form_structure),

                                      'calendar_language' => $this->get_option('calendar_language', ''),
                                      'date_format' => $this->get_option('date_format', 'mm/dd/yy'),
                                      'product_name' => $this->get_option('product_name', 'Booking'),
                                      'pay_later_label' => $this->get_option('pay_later_label', 'Pay later'),

                                      'fp_from_email' => $this->get_option('fp_from_email', TZSEM_BOOK_DEFAULT_fp_from_email),
                                      'fp_destination_emails' => $this->get_option('fp_destination_emails', TZSEM_BOOK_DEFAULT_fp_destination_emails),
                                      'fp_subject' => $this->get_option('fp_subject', TZSEM_BOOK_DEFAULT_fp_subject),
                                      'fp_inc_additional_info' => $this->get_option('fp_inc_additional_info', TZSEM_BOOK_DEFAULT_fp_inc_additional_info),
                                      'fp_return_page' => $this->get_option('fp_return_page', TZSEM_BOOK_DEFAULT_fp_return_page),
                                      'fp_message' => $this->get_option('fp_message', TZSEM_BOOK_DEFAULT_fp_message),
                                      'fp_emailformat' => $this->get_option('fp_emailformat', TZSEM_BOOK_DEFAULT_email_format),

                                      'cu_enable_copy_to_user' => $this->get_option('cu_enable_copy_to_user', TZSEM_BOOK_DEFAULT_cu_enable_copy_to_user),
                                      'cu_user_email_field' => $this->get_option('cu_user_email_field', TZSEM_BOOK_DEFAULT_cu_user_email_field),
                                      'cu_subject' => $this->get_option('cu_subject', TZSEM_BOOK_DEFAULT_cu_subject),
                                      'cu_message' => $this->get_option('cu_message', TZSEM_BOOK_DEFAULT_cu_message),
                                      'cu_emailformat' => $this->get_option('cu_emailformat', TZSEM_BOOK_DEFAULT_email_format),

                                      'vs_text_maxapp' => $this->get_option('vs_text_maxapp', TZSEM_BOOK_DEFAULT_vs_text_maxapp),
                                      'vs_text_is_required' => $this->get_option('vs_text_is_required', TZSEM_BOOK_DEFAULT_vs_text_is_required),
                                      'vs_text_is_email' => $this->get_option('vs_text_is_email', TZSEM_BOOK_DEFAULT_vs_text_is_email),
                                      'vs_text_datemmddyyyy' => $this->get_option('vs_text_datemmddyyyy', TZSEM_BOOK_DEFAULT_vs_text_datemmddyyyy),
                                      'vs_text_dateddmmyyyy' => $this->get_option('vs_text_dateddmmyyyy', TZSEM_BOOK_DEFAULT_vs_text_dateddmmyyyy),
                                      'vs_text_number' => $this->get_option('vs_text_number', TZSEM_BOOK_DEFAULT_vs_text_number),
                                      'vs_text_digits' => $this->get_option('vs_text_digits', TZSEM_BOOK_DEFAULT_vs_text_digits),
                                      'vs_text_max' => $this->get_option('vs_text_max', TZSEM_BOOK_DEFAULT_vs_text_max),
                                      'vs_text_min' => $this->get_option('vs_text_min', TZSEM_BOOK_DEFAULT_vs_text_min),
                                      'vs_text_pageof' => $this->get_option('vs_text_pageof', 'Page {0} of {0}'),
                                      'vs_text_submitbtn' => $this->get_option('vs_text_submitbtn', 'Submit'),
                                      'vs_text_previousbtn' => $this->get_option('vs_text_previousbtn', 'Previous'),
                                      'vs_text_nextbtn' => $this->get_option('vs_text_nextbtn', 'Next'),

                                      'vs_text_quantity' => $this->get_option_not_empty('vs_text_quantity', __( 'Quantity', 'titan-zero-scheduling-enquiries-manager' )),
                                      'vs_text_cancel' => $this->get_option_not_empty('vs_text_cancel', __( 'Cancel', 'titan-zero-scheduling-enquiries-manager' )),
                                      'vs_text_cost' => $this->get_option_not_empty('vs_text_cost', __( 'Cost', 'titan-zero-scheduling-enquiries-manager' )),
									  'vs_text_nomore' => $this->get_option_not_empty('vs_text_nomore', __( 'No more slots available.', 'titan-zero-scheduling-enquiries-manager' )),
                                      'vs_text_nmore' => $this->get_option_not_empty('vs_text_nmore', __( 'Selected time is no longer available. Please select a different time.', 'titan-zero-scheduling-enquiries-manager' )),

                                      'rep_enable' => $this->get_option('rep_enable', 'no'),
                                      'rep_days' => $this->get_option('rep_days', '1'),
                                      'rep_hour' => $this->get_option('rep_hour', '0'),
                                      'rep_emails' => $this->get_option('rep_emails', ''),
                                      'rep_subject' => $this->get_option('rep_subject', 'Submissions report...'),
                                      'rep_emailformat' => $this->get_option('rep_emailformat', 'text'),
                                      'rep_message' => $this->get_option('rep_message', 'Attached you will find the data from the form submissions.'),

                                      'cv_enable_captcha' => $this->get_option('cv_enable_captcha', TZSEM_BOOK_DEFAULT_cv_enable_captcha),
                                      'cv_width' => $this->get_option('cv_width', TZSEM_BOOK_DEFAULT_cv_width),
                                      'cv_height' => $this->get_option('cv_height', TZSEM_BOOK_DEFAULT_cv_height),
                                      'cv_chars' => $this->get_option('cv_chars', TZSEM_BOOK_DEFAULT_cv_chars),
                                      'cv_font' => $this->get_option('cv_font', TZSEM_BOOK_DEFAULT_cv_font),
                                      'cv_min_font_size' => $this->get_option('cv_min_font_size', TZSEM_BOOK_DEFAULT_cv_min_font_size),
                                      'cv_max_font_size' => $this->get_option('cv_max_font_size', TZSEM_BOOK_DEFAULT_cv_max_font_size),
                                      'cv_noise' => $this->get_option('cv_noise', TZSEM_BOOK_DEFAULT_cv_noise),
                                      'cv_noise_length' => $this->get_option('cv_noise_length', TZSEM_BOOK_DEFAULT_cv_noise_length),
                                      'cv_background' => $this->get_option('cv_background', TZSEM_BOOK_DEFAULT_cv_background),
                                      'cv_border' => $this->get_option('cv_border', TZSEM_BOOK_DEFAULT_cv_border),
                                      'cv_text_enter_valid_captcha' => $this->get_option('cv_text_enter_valid_captcha', TZSEM_BOOK_DEFAULT_cv_text_enter_valid_captcha)
                                     )
                      );
        }
    }


    public function get_status_list() {
        $statuses = array('Approved');
        foreach ($this->paid_statuses as $tzsem_item)
            $statuses[] = $tzsem_item;
        return $statuses;
    }


    public function render_status_box( $name, $tzsem_local_selected, $displayall = false ) {
        echo '<select name="'.esc_attr($name).'" id="'.esc_attr($name).'">';
        if ($displayall)
            echo '<option value="all"'.($tzsem_local_selected == 'all'?' selected':'').'>'.esc_html(__('[All]','titan-zero-scheduling-enquiries-manager')).'</option>';
        echo '<option value=""'.($tzsem_local_selected == ''?' selected':'').'>'.esc_html(__('Approved','titan-zero-scheduling-enquiries-manager')).'</option>';
        foreach ($this->paid_statuses as $tzsem_item)
            echo '<option value="'.esc_attr($tzsem_item).'"'.($tzsem_local_selected == $tzsem_item?' selected':'').'>'.esc_html(tzsem_translate_legacy_value($tzsem_item)).'</option>';
        echo '</select>';
    }


    /**
     * Tags and attributes of the booking form HTML: the markup in tzsem-public-int.inc.php and what the add-ons add
     * through the tzsem_the_form filter (password fields, captcha widget and nonce, SMS and WhatsApp
     * buttons, admin status select). Used for deferred script loading, where that HTML has no script or style tags.
     * Anything not listed is dropped. Add-ons that need another tag must enqueue their script and style instead.
     */
    public function booking_form_markup_allowed() {
        $tzsem_common = array(
            'class' => true, 'id' => true, 'style' => true, 'role' => true, 'data-*' => true,
            'aria-live' => true, 'aria-atomic' => true, 'hidden' => true,
        );
        $tzsem_local_field = array_merge( $tzsem_common, array(
            'type' => true, 'name' => true, 'value' => true, 'size' => true, 'autocomplete' => true,
            'checked' => true, 'disabled' => true, 'required' => true, 'vt' => true,
        ) );
        return array(
            'form'     => array_merge( $tzsem_common, array( 'name' => true, 'action' => true, 'method' => true, 'enctype' => true ) ),
            'input'    => $tzsem_local_field,
            'select'   => array_merge( $tzsem_common, array( 'name' => true ) ),
            'option'   => array_merge( $tzsem_common, array( 'value' => true, 'selected' => true ) ),
            'label'    => array_merge( $tzsem_common, array( 'for' => true ) ),
            'img'      => array_merge( $tzsem_common, array( 'src' => true, 'alt' => true, 'border' => true ) ),
            'a'        => array_merge( $tzsem_common, array( 'href' => true, 'target' => true, 'rel' => true ) ),
            'div'      => array_merge( $tzsem_common, array( 'generated' => true ) ),
            'p'        => $tzsem_common,
            'span'     => $tzsem_common,
            'button'   => array_merge( $tzsem_common, array( 'type' => true, 'disabled' => true ) ),
            'fieldset' => $tzsem_common,
            'legend'   => $tzsem_common,
            'br'       => array(),
        );
    }

    /**
     * Tags and attributes used by the admin booking lists and the add-on settings forms.
     * Admin markup that comes from add-on code or from filter_list() is passed through
     * wp_kses() with this list before it is echoed. Anything not listed is dropped.
     */
    public function admin_markup_allowed() {
        $tzsem_global = array(
            'class' => true, 'id' => true, 'style' => true, 'title' => true, 'role' => true,
            'lang' => true, 'tabindex' => true, 'hidden' => true, 'data-*' => true,
            'aria-hidden' => true, 'aria-label' => true, 'aria-labelledby' => true,
            'aria-describedby' => true, 'aria-live' => true,
        );
        $tzsem_local_field = array_merge( $tzsem_global, array(
            'name' => true, 'value' => true, 'type' => true, 'size' => true, 'placeholder' => true,
            'checked' => true, 'selected' => true, 'disabled' => true, 'readonly' => true,
            'required' => true, 'multiple' => true, 'min' => true, 'max' => true, 'step' => true,
            'maxlength' => true, 'autocomplete' => true, 'rows' => true, 'cols' => true,
            'for' => true, 'accept' => true,
        ) );
        $tzsem_cell = array_merge( $tzsem_global, array(
            'colspan' => true, 'rowspan' => true, 'align' => true, 'valign' => true,
            'scope' => true, 'width' => true, 'height' => true,
        ) );
        $tzsem_allowed = array(
            'a'        => array_merge( $tzsem_global, array( 'href' => true, 'target' => true, 'rel' => true, 'name' => true ) ),
            'img'      => array_merge( $tzsem_global, array( 'src' => true, 'alt' => true, 'width' => true, 'height' => true, 'hspace' => true, 'vspace' => true, 'align' => true, 'border' => true ) ),
            'form'     => array_merge( $tzsem_global, array( 'action' => true, 'method' => true, 'enctype' => true, 'name' => true, 'target' => true, 'autocomplete' => true ) ),
            'input'    => $tzsem_local_field,
            'select'   => $tzsem_local_field,
            'textarea' => $tzsem_local_field,
            'option'   => array_merge( $tzsem_global, array( 'value' => true, 'selected' => true, 'disabled' => true, 'label' => true ) ),
            'optgroup' => array_merge( $tzsem_global, array( 'label' => true, 'disabled' => true ) ),
            'button'   => array_merge( $tzsem_global, array( 'type' => true, 'name' => true, 'value' => true, 'disabled' => true ) ),
            'label'    => array_merge( $tzsem_global, array( 'for' => true ) ),
            'fieldset' => array_merge( $tzsem_global, array( 'name' => true, 'disabled' => true ) ),
            'td'       => $tzsem_cell,
            'th'       => $tzsem_cell,
            'table'    => array_merge( $tzsem_global, array( 'width' => true, 'align' => true, 'border' => true, 'cellspacing' => true, 'cellpadding' => true ) ),
            'col'      => array_merge( $tzsem_global, array( 'span' => true, 'width' => true ) ),
            'tr'       => array_merge( $tzsem_global, array( 'align' => true, 'valign' => true ) ),
            'ol'       => array_merge( $tzsem_global, array( 'type' => true, 'start' => true ) ),
            'ul'       => array_merge( $tzsem_global, array( 'type' => true ) ),
            'li'       => array_merge( $tzsem_global, array( 'value' => true ) ),
            'details'  => array_merge( $tzsem_global, array( 'open' => true ) ),
        );
        // Text containers and layout tags take only the global attributes.
        foreach ( array( 'div', 'span', 'p', 'em', 'strong', 'b', 'i', 'small', 'code', 'pre', 'nobr', 'br', 'hr',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'summary', 'legend', 'dl', 'dt', 'dd', 'thead', 'tbody', 'tfoot',
            'caption', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'sup', 'sub', 'kbd' ) as $tzsem_tag ) {
            if ( ! isset( $tzsem_allowed[ $tzsem_tag ] ) ) {
                $tzsem_allowed[ $tzsem_tag ] = $tzsem_global;
            }
        }
        return $tzsem_allowed;
    }


    /** Trusted automation-only entry; never downgrade to an unguarded status change. */
    public function cancel_pending_revision( $id, $company_id, $revision ) {
        if ( ! is_int( $company_id ) || $company_id < 1 ||
             ! is_string( $revision ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $revision ) ) { return false; }
        return $this->update_status( $id, 'Cancelled', -1, $company_id, $revision );
    }

    public function update_status($id, $status, $indexonly = '-1', $company_id = null, $expected_pending_revision = null)
    {
        global $wpdb;
        if ( (!is_int($id) && !is_string($id)) ||
             !filter_var($id, FILTER_VALIDATE_INT, array('options'=>array('min_range'=>1))) ||
             !is_string($status) || strlen($status)>250 ||
             1!==preg_match('//u',$status) || preg_match('/[\x00-\x1F\x7F]/',$status) ) { return false; }
        if ( (!is_int($indexonly) && !is_string($indexonly)) ||
             false===filter_var($indexonly,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>-1))) ) { return false; }
        require_once __DIR__ . '/includes/class-tzsem-lifecycle-rules.php';
        $status = 'Approved' === $status ? '' : $status;
        if ( ! TZSEM_Lifecycle_Rules::is_allowed_admin_status( $status, $this->get_status_list() ) ) { return false; }
        // Manual approval/cancellation must come from the authorised legacy list;
        // invoice updates use TZSEM_API. The auto-cancel worker is independently
        // rechecked against its exact pending revision, timer and current company.
        if ( ( '' === $status || ( null === $expected_pending_revision && in_array( $status, array( 'Cancelled', 'Cancelled by customer' ), true ) ) ) &&
             ( ! current_user_can( 'tz_sem_access' ) ||
               'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ||
               ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_booking' ) ) ) { return false; }

        // Enforcement belongs at the mutation layer, not only in a screen that calls it.
        // Background jobs pass the company resolved from their authoritative form row.
        require_once __DIR__ . '/includes/class-tzsem-scoped-store.php';
        $tzsem_local_company = null === $company_id ? TZSEM_Scoped_Store::company_id() : absint( $company_id );
        if ( $tzsem_local_company < 1 ) { return false; }
        // A browser request cannot override the active Workspace company by supplying an ID.
        if ( is_user_logged_in() && TZSEM_Scoped_Store::company_id() > 0 &&
             $tzsem_local_company !== TZSEM_Scoped_Store::company_id() ) { return false; }
        // Optional cancel reason (rs) from the admin list action. It is read only when the list nonce is valid
        // (the same tz_sem_actions_booking nonce that the list branches check before they call this method).
        // Unslash once, then sanitise before the value is used.
        // A cancellation reason is accepted only from the same POST request as the
        // authorised booking-list mutation. Never merge a GET 'rs' with a POST nonce.
        // Nonce and method are verified first; $_POST['rs'] is read only after that check passes.
        $tzsem_reason_nonce_ok = 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) )
            && wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_booking' );
        $tzsem_reason_read_ok = $tzsem_reason_nonce_ok && isset( $_POST['rs'] ) && is_string( $_POST['rs'] );
        $tzsem_cancel_reason = $tzsem_reason_read_ok ? sanitize_textarea_field( wp_unslash( $_POST['rs'] ) ) : '';
        // Length cap applies to the sanitised reason that would be stored.
        $tzsem_reason_nonce_ok = $tzsem_reason_read_ok && strlen( $tzsem_cancel_reason ) <= 1000;
        $tzsem_cancel_reason = $tzsem_reason_nonce_ok ? $tzsem_cancel_reason : '';
        require_once __DIR__ . '/includes/class-tzsem-local-status-transaction.php';
        $result = TZSEM_Local_Status_Transaction::mutate( $wpdb, $this, (int) $id, (int) $tzsem_local_company,
            $status, (int) $indexonly, $tzsem_reason_nonce_ok ? $tzsem_cancel_reason : null, null, $expected_pending_revision );
        if ( empty( $result['ok'] ) || empty( $result['changed'] ) ) { return false; }
        do_action( 'tzsem_update_status', $id, $status );
        if ( ! empty( $result['status_changed'] ) ) { do_action( 'tzsem_booking_status_persisted', $id, $status, $indexonly ); }
        return true;
    }


    /* Using timezone from WordPress settings */
    public function localtimezone_strtotime( $datestring ) {
        $timezone_string = get_option('timezone_string');
        $gmt_offset = get_option('gmt_offset', 0);
        if (empty($timezone_string))
        {
            if ($gmt_offset == 0)
                $timezone_string = 'UTC';
            else
            {
                $timezone_string = $gmt_offset;
                if(substr($gmt_offset, 0, 1) != "-" && substr($gmt_offset, 0, 1) != "+" && substr($gmt_offset, 0, 1) != "U")
                    $timezone_string = "+" . $gmt_offset;
            }
        }
        try
        {
            $result = new DateTime($datestring, new DateTimeZone($timezone_string));
            return strtotime($result->format('Y-m-d H:i:s'));
        }
        catch (Exception $e)
        {
            return strtotime($datestring);
        }
    }


    /* Filter for placing the item into the contents */
    public function filter_list( $atts ) {
        global $wpdb;
        // Booking lists show customer details, so the shortcode is for administrators only.
        if ( ! current_user_can( 'tz_sem_access' ) ) { return ''; }
        extract( shortcode_atts( array(
	    	'calendar' => '',  // accepts comma separated IDs
	    	'fields' => 'DATE,TIME,email',
	    	'from' => "today",
	    	'to' => "today +30 days",
            'paidonly' => "",
            'status' => "notcancelled",   // "all" means all statuses
            'service' => "",
            'email' => "",
            'onlycurrentuser' => "",
            'maxitems' => "",
            'limit' => "10000"
	    ), $atts ) );

        if ( !is_admin() )
        {
            wp_enqueue_style('tzsemapp-publicstyle', plugins_url('css/stylepublic.css', __FILE__), array(), '1.0.0');
        }

        if (strtolower($status) == 'approved')
            $status = '';

        ob_start();

        if ($this->get_option('date_format', 'mm/dd/yy') == 'dd/mm/yy')
        {
            $from = str_replace('/','.',$from);
            $to = str_replace('/','.',$to);
        }

        // calculate dates
        $from = gmdate("Y-m-d",$this->localtimezone_strtotime($from));
        $to = gmdate("Y-m-d",$this->localtimezone_strtotime($to));
        $to_query = gmdate("Y-m-d",$this->localtimezone_strtotime($to." +1 day"));




        $tzsem_table_name = $wpdb->prefix . TZSEM_Tables::BOOKINGS;

        // Each optional filter is a pair of placeholders. A flag of 0 switches the filter off, so its clause is always true.
        // The query is one literal string, which $wpdb->prepare() can check.
        $tzsem_only_current = 0;
        $tzsem_current_id   = 0;
        if ( strtolower( $onlycurrentuser ) === 'yes' || strtolower( $onlycurrentuser ) === 'true' ) {
            $current_user      = wp_get_current_user();
            $tzsem_only_current = 1;
            // No logged-in user: -1 matches no booking, the same result as the old "1=0" clause.
            $tzsem_current_id   = $current_user->ID ? (int) $current_user->ID : -1;
        }

        $tzsem_email_filter = ( $email !== '' ) ? 1 : 0;

        $cal_ids      = array();
        $calendar_arr = explode( ',', $calendar );

        foreach ( $calendar_arr as $cal ) {
            $cal_clean = trim( $cal );
            if ( $cal_clean ) {
                $cal_int   = intval( $cal_clean );
                $cal_ids[] = $cal_int;
                $this->setId( $cal_int );
            }
        }

        // An empty list means no calendar filter. FIND_IN_SET matches the same ids as the old IN (...) list.
        $tzsem_calendar_list = implode( ',', $cal_ids );

        $tzsem_selection = array();

        $tzsem_local_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT notifyto, posted_data, data, formid, id, time FROM %i WHERE notifyto <> %s AND (%d = 0 OR whoadded = %d) AND (%d = 0 OR notifyto = %s) AND (%s = '' OR FIND_IN_SET(formid, %s)) AND time <= %s ORDER BY time DESC LIMIT 0, %d",
                $tzsem_table_name,
                $this->blocked_by_admin_indicator,
                $tzsem_only_current,
                $tzsem_current_id,
                $tzsem_email_filter,
                (string) $email,
                $tzsem_calendar_list,
                $tzsem_calendar_list,
                $to_query,
                intval( $limit )
            )
        );

        foreach($tzsem_local_rows as $tzsem_item)
        {
            $tzsem_data = TZSEM_Stored_Data::decode_booking($tzsem_item->posted_data);
            if (null === $tzsem_data || !isset($tzsem_data["apps"])) { continue; }
            if (!$paidonly || (!empty($tzsem_data['paid']) && $tzsem_data['paid']))
            {
                $appindex = 0;
                if (is_array($tzsem_data["apps"]))
                    foreach($tzsem_data["apps"] as $tzsem_app)
                    {
                        $appindex++;
                        if ($tzsem_app["date"] >= $from && $tzsem_app["date"] <= $to &&
                           ($status == 'notcancelled' || $status == 'all' || $status == $tzsem_app["cancelled"]) &&
                           ($status != 'notcancelled' || ('Cancelled by customer' != $tzsem_app["cancelled"] && 'Cancelled' != $tzsem_app["cancelled"]) )
                           )
                        {
                            if ($service == '' || $service == $tzsem_app["service"])
                                $tzsem_selection[] = array(
                                                     $tzsem_app["date"]." ".$tzsem_app["slot"],
                                                     $tzsem_app["date"],
                                                     str_replace("/","-",$tzsem_app["slot"]),
                                                     $tzsem_data,
                                                     sanitize_email($tzsem_item->notifyto),
                                                     $tzsem_item->data,
                                                     $tzsem_app["cancelled"],
                                                     $tzsem_app["service"],
                                                     $appindex,                       // 8
                                                     $tzsem_item->formid,                   // 9
                                                     $tzsem_app["quant"],              // 10
                                                     $tzsem_item->time,                   // 11
                                                     $tzsem_item->id                   // 12                                                     
                                                    );
                        }
                    }
            }
        }

        // order time-slots
        if ( !function_exists( 'tzsembkfastsortfn' ) )
        {
            function tzsembkfastsortfn( $a, $b ) { return ( $a[0] > $b[0] ? 1 : -1 ); }
        }
        usort( $tzsem_selection, "tzsembkfastsortfn" );

        // clean fields IDs
        $fields = explode(",",trim($fields));
        for($tzsem_j=0; $tzsem_j<count($fields); $tzsem_j++)
            $fields[$tzsem_j] = strtolower(trim($fields[$tzsem_j]));

        // print table
        if (!count($tzsem_selection))
        {
            echo '<div class="tz_sem_noapps">';
            if (class_exists('TZSEM_Local_Brand')) { TZSEM_Local_Brand::empty_state('search',__('No appointments found with the selected filters','titan-zero-scheduling-enquiries-manager')); } else { echo esc_html(__('No appointments found with the selected filters','titan-zero-scheduling-enquiries-manager')); }
            echo '</div>';
        }
        else for($tzsem_i=0; $tzsem_i<count($tzsem_selection) && ($maxitems == '' || $tzsem_i < $maxitems); $tzsem_i++)
        {
            echo '<div class="tz_sem_app_no_wrap">';
            for($tzsem_j=0; $tzsem_j<count($fields); $tzsem_j++)
            {
                echo '<div class="tz_sem_field_'.intval($tzsem_j).($tzsem_selection[$tzsem_i][6]!=''?' tz_sem_cancelled':'').'">';
                switch ($fields[$tzsem_j]) {
                    case 'rownumber':
                        echo intval($tzsem_i)+1;
                        break;
                    case 'weekday':
                        echo esc_html(ucfirst(tzsem_translate_legacy_value(gmdate('l',strtotime($tzsem_selection[$tzsem_i][1])))));
                        break;
                    case 'date':
                        echo esc_html($this->format_date($tzsem_selection[$tzsem_i][1]));
                        break;
                    case 'time':
                        echo esc_html($tzsem_selection[$tzsem_i][2]);
                        break;
                    case 'email':
                        $tzsem_mail = is_scalar( $tzsem_selection[$tzsem_i][4] ?? null ) ? sanitize_email( (string) $tzsem_selection[$tzsem_i][4] ) : '';
                        if ( $tzsem_mail && is_email( $tzsem_mail ) ) {
                            echo '<a href="' . esc_url( 'mailto:' . $tzsem_mail ) . '">' . esc_html( $tzsem_mail ) . '</a>&nbsp;';
                        }
                        break;
                    case 'service':
                        echo esc_html($tzsem_selection[$tzsem_i][7])."&nbsp;";
                        break;
                    case 'quantity':
                        echo esc_html($tzsem_selection[$tzsem_i][10])."&nbsp;";
                        break;
                    case 'cancelled':
                        if ($tzsem_selection[$tzsem_i][6] == '')
                            echo esc_html(__('Approved','titan-zero-scheduling-enquiries-manager'));
                        else
                            echo esc_html(tzsem_translate_legacy_value($tzsem_selection[$tzsem_i][6]));
                        echo '&nbsp;';
                        break;
                    case 'data':
                        echo esc_html(substr($tzsem_selection[$tzsem_i][5],strpos($tzsem_selection[$tzsem_i][5],"\n\n")+2));
                        break;
                    case 'paid':
                        echo esc_html(( (!empty($tzsem_selection[$tzsem_i][3]['paid']) && $tzsem_selection[$tzsem_i][3]['paid'])?__('Yes','titan-zero-scheduling-enquiries-manager'):'&nbsp;'));
                        break;
                    case 'options':
                        if ( is_admin() && $this->check_current_user_access( intval( $tzsem_selection[$tzsem_i][9] ) ) )
                        {
                            echo '<div style="width:100px; zoom:75%; overflow:none">';                            
                            ?><div style="clear:both;"><nobr><?php $this->render_status_box('sb'.intval($tzsem_selection[$tzsem_i][12]).'_'.intval($tzsem_selection[$tzsem_i][8]), $tzsem_selection[$tzsem_i][6]); ?><br><input style="float:left" class="button tzsem-ups-item" type="button" name="calups_<?php echo intval($tzsem_selection[$tzsem_i][12]); ?>" data-tzsem-id="<?php echo intval($tzsem_selection[$tzsem_i][12]); ?>" data-tzsem-item="<?php echo intval($tzsem_selection[$tzsem_i][8]); ?>" value="<?php esc_html_e('Update Status','titan-zero-scheduling-enquiries-manager'); ?>" /></nobr></div><?php
                            echo '</div>';
                        }
                        else
                            echo "&nbsp;";
                        break;                         
                    default:
                        $tzsem_cell_value = isset($tzsem_selection[$tzsem_i][3][$fields[$tzsem_j]]) ? $tzsem_selection[$tzsem_i][3][$fields[$tzsem_j]] : '';
                        if (is_array($tzsem_cell_value))
                            echo esc_html(implode(",",$tzsem_cell_value));
                        else
                            echo esc_html(($tzsem_cell_value==''?'&nbsp;':$tzsem_cell_value)."&nbsp;");
                }
                echo '</div>';
            }
            echo '</div>';
            echo '<div class="tz_sem_app_break"></div>';
        }
        $tzsem_nonce = wp_create_nonce( 'tz_sem_actions_booking' );
        if ( is_admin() && current_user_can('tz_sem_access') ) {
            // The Update Status buttons (data-tzsem-id, data-tzsem-item) are wired by js/inline/m1-upsitem.js.
            wp_enqueue_script( 'tzsem-upsitem', plugins_url( 'js/inline/m1-upsitem.js', __FILE__ ), array(), '1.0.0', true );
            wp_localize_script( 'tzsem-upsitem', 'tzsemUpsItem', array(
                'page'   => $this->menu_parameter,
                'anonce' => $tzsem_nonce,
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only value, cast to int below.
                'cal'    => intval( tzsem_request_text( 'get', "cal" ) ),
            ) );
        }
        $buffered_contents = ob_get_contents();
        ob_end_clean();
        // Shortcode output (TZSEM_SCHEDULING_LIST): admin list markup only, so it goes through the admin allow-list.
        return wp_kses( $buffered_contents, $this->admin_markup_allowed() );
    }
    


    /* output of the booking form */
    public function output_filter_content( $atts ) {
        $tzsem_form_html = $this->build_booking_form( $atts );
        echo wp_kses( $tzsem_form_html, $this->booking_form_markup_allowed() );
    }


    /** Shortcode and block callback: only allowed form markup is returned; assets are enqueued separately. */
    public function filter_content( $atts ) {
        $tzsem_form_html = $this->build_booking_form( $atts );
        return wp_kses( $tzsem_form_html, $this->booking_form_markup_allowed() );
    }


    /* Builds the booking form HTML. Returns unescaped markup; callers escape it (filter_content, output_filter_content). */
    private function build_booking_form( $atts ) {
        global $wpdb;
        extract( shortcode_atts( array(
    		                           'id'       => '',
    		                           'calendar' => '',
    	                        ), $atts ) );
        // [TZSEM_SCHEDULING calendar="ID"] from the setup wizard. An ID that is not a calendar of this company is ignored, so the default form renders.
        if ( '' === $id && is_scalar( $calendar ) && '' !== (string) $calendar ) {
            $tzsem_calendar_id      = absint( $calendar );
            $tzsem_calendar_company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
            if ( $tzsem_calendar_id > 0 && $tzsem_calendar_company > 0 &&
                (int) TZSEM_Scoped_Store::company_for_form( $tzsem_calendar_id ) === $tzsem_calendar_company ) {
                $id = (string) $tzsem_calendar_id;
            }
        }
        // Shortcode attributes are public input. Never allow a cross-business
        // calendar ID (or a malformed value coerced to a different ID) to render.
        if ( '' !== $id ) {
            if ( ( ! is_string( $id ) && ! is_int( $id ) ) ||
                ! preg_match( '/^[1-9][0-9]{0,17}$/D', (string) $id ) ) {
                return '';
            }
            $tzsem_public_form_id = absint( $id );
            $tzsem_public_company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
            if ( $tzsem_public_company < 1 ||
                (int) TZSEM_Scoped_Store::company_for_form( $tzsem_public_form_id ) !== $tzsem_public_company ) {
                return '';
            }
            $this->item = $tzsem_public_form_id;
        }

    	/**
    	 * Filters applied before generate the form,
    	 * is passed as parameter an array with the forms attributes, and return the list of attributes
    	 */
        $atts = apply_filters( 'tzsem_pre_form',  $atts );

        ob_start();
        $this->insert_public_item();
        $buffered_contents = ob_get_contents();
        ob_end_clean();

	    /**
	     * Filters applied after generating the form. Asset files are enqueued separately through WordPress.
	     */
	    $buffered_contents = apply_filters( 'tzsem_the_form', $buffered_contents,  $this->item );

        return $buffered_contents;
    }


    function insert_public_item() {
        global $wpdb;

        // Initializing the $form_counter
        if(!isset($GLOBALS['tzsem_form_sequence_number'])) $GLOBALS['tzsem_form_sequence_number'] = 0;
        $GLOBALS['tzsem_form_sequence_number']++;
        $this->print_counter = $GLOBALS['tzsem_form_sequence_number']; // Current form

        $pageof_label = $this->get_option('vs_text_pageof', 'Page {0} of {0}');
        $pageof_label = ($pageof_label==''?'Page {0} of {0}':$pageof_label);
        $previous_label = $this->get_option('vs_text_previousbtn', 'Previous');
        $previous_label = ($previous_label==''?'Previous':$previous_label);
        $next_label = $this->get_option('vs_text_nextbtn', 'Next');
        $next_label = ($next_label==''?'Next':$next_label);

        $calendar_language = $this->get_option('calendar_language','');
        if ($calendar_language == '') $calendar_language = $this->autodetect_language();

        // Front-end scripts and styles are always enqueued; never print assets inside shortcode content.
        wp_enqueue_style('tzsemapp-calendarstyle', plugins_url('css/cupertino/calendar.css', __FILE__), array(), '1.0.0');
            wp_enqueue_style('tzsemapp-publicstyle', plugins_url('css/stylepublic.css', __FILE__), array(), '1.0.0');
            wp_enqueue_style('wp-jquery-ui-dialog');

            $has_lang_file = false;
            if ($calendar_language != '' && file_exists(dirname( __FILE__ ).'/js/languages/jquery.ui.datepicker-'.$calendar_language.'.js'))
            {
                $has_lang_file = true;
                wp_enqueue_script($this->prefix.'_language_file', plugins_url('js/languages/jquery.ui.datepicker-'.$calendar_language.'.js', __FILE__), array("jquery","jquery-ui-core","jquery-ui-sortable","jquery-ui-tabs","jquery-ui-droppable","jquery-ui-button","jquery-ui-datepicker"), '1.0.0', true);
            }

            $js_dependencies = array("jquery","jquery-ui-core","jquery-ui-datepicker","jquery-ui-widget","jquery-ui-position","jquery-ui-tooltip","jquery-ui-dialog");
            if ($has_lang_file)
                $js_dependencies[] = $this->prefix.'_language_file';
            
            wp_enqueue_script($this->prefix.'_validatejs'.$this->print_counter, $this->fixurl($this->get_site_url( false ),'tz_sem_resources=validatejs&cal='.$this->item.'&counter='.$this->print_counter), array('jquery'), '1.0.0', true);
            $js_dependencies[] = $this->prefix.'_validatejs'.$this->print_counter;
            
            
            if (defined("TZSEM_DYNAMIC_LOADING"))
            {
                wp_enqueue_script( $this->prefix.'_builder_script',
                     $this->fixurl($this->get_site_url( false ), 'tz_sem_resources=public'), $js_dependencies, '1.0.0', true );
            }
            else                
            {
                wp_enqueue_script( $this->prefix.'_builder_script',
                     plugins_url('js/tzsemform-public.js', __FILE__), $js_dependencies, (string) filemtime(__DIR__.'/js/tzsemform-public.js').'-form-json-1', true );
            }
            
            


            wp_localize_script($this->prefix.'_builder_script', $this->prefix.'_tz_sem_form_config'.('_'.$this->print_counter), array('obj' =>
            '{"pub":true,"identifier":"'.('_'.$this->print_counter).'","messages": {
                                    "required": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_is_required', TZSEM_BOOK_DEFAULT_vs_text_is_required))).'",
                                    "maxapp": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_maxapp', TZSEM_BOOK_DEFAULT_vs_text_maxapp))).'",
                                    "language": "'.str_replace(array('"'),array('\\"'),$calendar_language).'",
                                    "date_format": "'.str_replace(array('"'),array('\\"'),$this->get_option('date_format', 'mm/dd/yy')).'",
                                    "email": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_is_email', TZSEM_BOOK_DEFAULT_vs_text_is_email))).'",
                                    "datemmddyyyy": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_datemmddyyyy', TZSEM_BOOK_DEFAULT_vs_text_datemmddyyyy))).'",
                                    "dateddmmyyyy": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_dateddmmyyyy', TZSEM_BOOK_DEFAULT_vs_text_dateddmmyyyy))).'",
                                    "number": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_number', TZSEM_BOOK_DEFAULT_vs_text_number))).'",
                                    "digits": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_digits', TZSEM_BOOK_DEFAULT_vs_text_digits))).'",
                                    "max": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_max', TZSEM_BOOK_DEFAULT_vs_text_max))).'",
                                    "min": "'.str_replace(array('"'),array('\\"'),tzsem_translate_legacy_value($this->get_option('vs_text_min', TZSEM_BOOK_DEFAULT_vs_text_min))).'",
                                    "maxlength": "'.str_replace(array('"'),array('\\"'),__('Please enter no more than {0} characters.','titan-zero-scheduling-enquiries-manager')).'",
                                    "minlength": "'.str_replace(array('"'),array('\\"'),__('Please enter at least {0} characters.','titan-zero-scheduling-enquiries-manager')).'",
    	                    	    "previous": "'.str_replace(array('"'),array('\\"'),$previous_label).'",
    	                    	    "next": "'.str_replace(array('"'),array('\\"'),$next_label).'",
    	                    	    "pageof": "'.str_replace(array('"'),array('\\"'),$pageof_label).'"
            	                }}'
            ));

        $button_label = $this->get_option('vs_text_submitbtn', 'Submit');
        $button_label = ($button_label==''?'Submit':$button_label);


        // START:: code to load form settings
        $tzsem_raw_form_str = str_replace("\r"," ",str_replace("\n"," ",$this->cleanJSON($this->translate_json($this->get_option('form_structure', TZSEM_BOOK_DEFAULT_form_structure)))));

        $tzsem_form_data = json_decode( $tzsem_raw_form_str );
        if( is_null( $tzsem_form_data ) ){
            // Retain the legacy escaped-JSON recovery without depending on the removed JSON class.
            $tzsem_form_data = json_decode( stripslashes( $tzsem_raw_form_str ) );
        }
        if ( ! is_array( $tzsem_form_data ) ) {
            echo esc_html__( 'This booking form is temporarily unavailable. Please contact the site owner.', 'titan-zero-scheduling-enquiries-manager' );
            return;
        }

        $tzsem_template_style = '';
        if( !is_null( $tzsem_form_data ) )
        {
        	if( !empty( $tzsem_form_data[ 0 ] ) )
        	{
        		foreach( $tzsem_form_data[ 0 ] as $tzsem_key => $object )
        		{
        			if ($object->ftype == 'fcheck' || $object->ftype == 'fradio' || $object->ftype == 'fdropdown')
        			{
        			    if ( isset( $object->choices ) && is_array( $object->choices ) ) {
        			        foreach ( $object->choices as $ki => $tzsem_choice_item ) {
        			            if ( is_string( $tzsem_choice_item ) ) {
        			                $object->choices[ $ki ] = str_replace('@', TZSEM_BOOK_REP_ARR, $tzsem_choice_item);
        			            }
        			        }
        			    }
        			    $tzsem_form_data[ 0 ][ $tzsem_key ] = $object;
        				$tzsem_raw_form_str = wp_json_encode( $tzsem_form_data );
        			}
                    else if ($object->ftype == 'fapp')
                    {
                        if (is_admin() && defined('TZSEM_ADMIN_BOOKING_MULTIPLE_SERVICES') && TZSEM_ADMIN_BOOKING_MULTIPLE_SERVICES) {
                            $object->maxNumberOfApp = 0;
                            if (isset($object->title) && is_string($object->title) && preg_match('/^appointments?$/i', trim($object->title))) {
                                $object->title = __('Choose service', 'titan-zero-scheduling-enquiries-manager');
                            }
                        }
                        $object->csslayout = apply_filters ('tzsem_csslayout', $object->csslayout, $this->item);
                        if (!defined('TZSEM_HOUR_BLOCK_TIMES')) {
                            try { $object->tzsem_calendar = TZSEM_Calendar::site_policy($object,$this->get_option('date_format','mm/dd/yy')); }
                            catch (InvalidArgumentException $error) { $object->tzsem_calendar = array('version'=>0); }
                        }
                    }

                    if (defined('TZSEM_HOUR_BLOCK_TIMES'))
                    {
                        if ($object->ftype != 'fapp')
                        {
                            $object->csslayout = 'donotdisplayfield';
                            if (property_exists($object, 'required') && $object->required)
                                $object->required = false;
                            if (!empty($object->minlength))
                                $object->minlength = '';
                            if (!empty($object->maxlength))
                                $object->maxlength = '';
                            if (property_exists($object, 'equalTo') && $object->equalTo)
                                $object->equalTo = '';
                            $object->ftype = 'ftext';
                        }
                        else
                        {
                            $object->maxNumberOfApp = 9999;
                            $object->showQuantity = 1;
                        }
                        $tzsem_form_data[ 0 ][ $tzsem_key ] = $object;
                        //$tzsem_raw_form_str = wp_json_encode( $tzsem_form_data );
                    }
                    $tzsem_raw_form_str = wp_json_encode( $tzsem_form_data );
        		}
        	}
            $tzsem_form_template = '';
        	if( isset( $tzsem_form_data[ 1 ] ) && isset( $tzsem_form_data[ 1 ][ 0 ] ) && isset( $tzsem_form_data[ 1 ][ 0 ]->formtemplate ) )
        	{
        		$tzsem_templatelist = $this->available_templates();
                $tzsem_form_template = substr(md5($tzsem_form_data[ 1 ][ 0 ]->formtemplate),0,10);
        		if(  isset( $tzsem_templatelist[ $tzsem_form_data[ 1 ][ 0 ]->formtemplate ] ) )
                {
                    $tzsem_template_style = 'tzsem-template-'.$tzsem_form_template;
                    wp_enqueue_style( $tzsem_template_style, $tzsem_templatelist[ $tzsem_form_data[ 1 ][ 0 ]->formtemplate ][ 'file' ], array(), '1.0.0' );
                }
        	}
            
        }

        $tzsem_raw_form_str = str_replace('"','&quot;',esc_attr($tzsem_raw_form_str));
        // END:: code to load form settings

        if (!defined('TZSEM_AUTH_INCLUDE')) define('TZSEM_AUTH_INCLUDE',true);
        include_once $this->part_path( 'tzsem-public-int.inc.php' );
        // Public scripts and styles remain enqueued for WordPress to print in wp_head/wp_footer.
        // $this->print_counter++;
    }


    public function getValidateScript() {
        
        ob_start();        
        
        ?>
         var tz_sem_hour_cancel_label = '<?php echo esc_js( tzsem_translate_legacy_value( $this->get_option_not_empty('vs_text_cancel', __( 'Cancel', 'titan-zero-scheduling-enquiries-manager' )) ) ); ?>';
         var tz_sem_hour_close_label = '<?php echo esc_js( __( 'Close', 'titan-zero-scheduling-enquiries-manager' ) ); ?>';
         var tz_sem_hour_quantity_label = '<?php echo esc_js( tzsem_translate_legacy_value( $this->get_option_not_empty('vs_text_quantity', __( 'Quantity', 'titan-zero-scheduling-enquiries-manager' )) ) ); ?>';
         var tz_sem_hour_cost_label = '<?php echo esc_js( tzsem_translate_legacy_value( $this->get_option_not_empty('vs_text_cost', __( 'Cost', 'titan-zero-scheduling-enquiries-manager' )) ) ); ?>';
         var tz_sem_hour_overlapping_label = '<?php echo esc_js( tzsem_translate_legacy_value( $this->get_option_not_empty('vs_text_nmore', __( 'Selected time is no longer available. Please select a different time.', 'titan-zero-scheduling-enquiries-manager' )) ) ); ?>';
		 var tz_sem_hour_nomore_label = '<?php echo esc_js( tzsem_translate_legacy_value( $this->get_option_not_empty('vs_text_nomore', __( 'No more slots available.', 'titan-zero-scheduling-enquiries-manager' )) ) ); ?>';
         var tz_sem_hour_avoid_overlapping = 0;
         var tz_sem_hboverbooking_handler<?php echo esc_html($this->print_counter-1); ?> = false;
         function tz_sem_scheduling_pform_doValidate<?php echo '_'.esc_html($this->print_counter); ?>(form)
         {   
            var counteridn = <?php echo esc_html($this->print_counter); ?>;         
            var counterid = "_"+counteridn;
            try { if (form.tz_sem_scheduling_pform_status.value == '1') return false; } catch (e) {}
            $dexQuery = jQuery.noConflict();
            try { form.tz_sem_ref_page.value = document.location; } catch (e) {}
            $dexQuery = jQuery.noConflict();<?php if (!is_admin() && $this->get_option('cv_enable_captcha', TZSEM_BOOK_DEFAULT_cv_enable_captcha) != 'false' && function_exists('imagecreatetruecolor')) { ?>
            var result = '';
            try {
            if (!tz_sem_hboverbooking_handler<?php echo esc_html($this->print_counter-1); ?>) {
            if (form.hdcaptcha_tz_sem_scheduling_post.value == '') { setTimeout( "tz_sem_scheduling_cerror"+counterid+"()", 100); return false; }
            var result = $dexQuery.ajax({ type: "GET", url: "<?php echo esc_js($this->get_site_url()); ?>?ps="+counterid+"&tz_sem_scheduling_pform_process=2&tz_sem_scheduling_id=<?php echo intval($this->item); ?>&inAdmin=1&ps="+counterid+"&hdcaptcha_tz_sem_scheduling_post="+encodeURIComponent(form.hdcaptcha_tz_sem_scheduling_post.value), async: false }).responseText;
            }
            } catch (e) {result='';}
            if (!tz_sem_hboverbooking_handler<?php echo esc_html($this->print_counter-1); ?> && result.indexOf("captchafailed") != -1) {
                $dexQuery("#captchaimg"+counterid).attr('src', $dexQuery("#captchaimg"+counterid).attr('src')+'&'+Math.floor((Math.random() * 99999) + 1));
                setTimeout( "tz_sem_scheduling_cerror"+counterid+"()", 100);
                return false;
            } else <?php } ?>
            {
                var tz_sem_efb_error = 0; 
                $dexQuery("#"+form.id).find(".tz_sem_efb_error").each(function(index){
                if ($dexQuery(this).css("display")!="none")
                    tz_sem_efb_error++;
                });
                if (tz_sem_efb_error==0)
                {
                    if (!tz_sem_hboverbooking_handler<?php echo esc_html($this->print_counter-1); ?>)
                    {
                        try { form.tz_sem_scheduling_pform_status.value = '1';	 } catch (e) {}
                        tzsemhbblink<?php echo esc_html('_'.$this->print_counter); ?>(".pbSubmit:visible", form);
                        $dexQuery("#"+form.id).find(".avoid_overlapping_before").not(".ignore,.ignorepb").removeClass("avoid_overlapping_before").removeClass("valid").addClass("avoid_overlapping");
                        tz_sem_hour_avoid_overlapping = 1;
                        try {
                            $dexQuery("#"+form.id).find(".avoid_overlapping").valid();
                        } catch (e) { tz_sem_hour_avoid_overlapping = 0; }
                        function check_tz_sem_hour_avoid_overlapping(){
		                    if (tz_sem_hour_avoid_overlapping>0)
		                        setTimeout(check_tz_sem_hour_avoid_overlapping,100);
		                    else
		                    {
                                var tz_sem_efb_error = 0;
                                $dexQuery("#"+form.id).find(".tz_sem_efb_error").each(function(index){
                                    if ($dexQuery(this).css("display")!="none")
                                        tz_sem_efb_error++;
                                    });
                                try { form.tz_sem_scheduling_pform_status.value = '0';	 } catch (e) {}
                                if (tz_sem_efb_error==0)
                                {
                                    tz_sem_hboverbooking_handler<?php echo esc_html($this->print_counter-1); ?> = true;
                                    if (tz_sem_scheduling_pform_doValidate<?php echo esc_html('_'.$this->print_counter); ?>(form))
                                    {
                                        $dexQuery( ".pbSubmit" ).unbind();
                                        if ($dexQuery( ".pbSubmit" ).hasClass("nofirst"))
                                            return false;
                                        $dexQuery( ".pbSubmit" ).addClass("nofirst");
                                        form.submit();
                                    }
                                }
		                    }
		                }
		                check_tz_sem_hour_avoid_overlapping();
                        return false;
                    }
                    <?php
                    /**
				     * Action called before insert the data into database.
				     * To the function are passed two parameters: the array with submitted data, and the number of form in the page.
				     */

				    do_action( 'tzsem_script_after_validation', $this->print_counter, $this->item );

	                ?>
	        		$dexQuery("#"+form.id).find( '.ignore' ).closest( '.fields' ).remove();
	        	}
	        	document.getElementById("form_structure"+counterid).value = '';
	        	document.getElementById("refpage"+counterid).value = document.location;
                try {
                    if (tz_sem_efb_error==0)
                    {
                        form.tz_sem_scheduling_pform_status.value = '1';
                        tzsemhbblink<?php echo esc_html('_'.$this->print_counter); ?>(".pbSubmit", form);
                    }
                } catch (e) {}
                if (form.querySelector('[name="tzsem_recovery_token"]') && (!window.tzsemPrepareConnectedRecovery || !window.tzsemPrepareConnectedRecovery(form))) return false;
                return true;
            }
         }
         function tzsemhbblink<?php echo esc_html('_'.$this->print_counter); ?>(selector, form){
             try {
                 $dexQuery = jQuery.noConflict();
                 $dexQuery(selector).fadeOut(1000, function(){
                     $dexQuery(this).fadeIn(1000, function(){
                             try {
                                 if (form.tz_sem_scheduling_pform_status.value != '0')
                                     tzsemhbblink<?php echo esc_html('_'.$this->print_counter); ?>(this, form);
                             } catch (e) { }
                     });
                 });
             } catch (e) {}
         }
         function tz_sem_scheduling_cerror<?php echo esc_html('_'.$this->print_counter); ?>(){$dexQuery = jQuery.noConflict();$dexQuery("#hdcaptcha_error<?php echo esc_html('_'.$this->print_counter); ?>").css("display","block");$dexQuery.tzsemform.markCaptchaError($dexQuery("#hdcaptcha_tz_sem_scheduling_post<?php echo esc_html('_'.$this->print_counter); ?>")[0],$dexQuery("#hdcaptcha_error<?php echo esc_html('_'.$this->print_counter); ?>")[0]);}
        <?php
        
        $buffered_contents = ob_get_contents();
        ob_end_clean();
        
        return $buffered_contents;
    }

    /* Code for the admin area */

    public function plugin_page_links( $links ) {
        $settings_link = '<a href="admin.php?page='.TZSEM_Admin_Menu::SETTINGS.'">'.__('Settings','titan-zero-scheduling-enquiries-manager').'</a>';
    	array_unshift($links, $settings_link);
    	return $links;
    }


    public function admin_menu() {
        // No top-level menu and no Settings > Options entry here: Scheduling & Enquiries Manager owns the one menu (R04).
        // The rest of the Workspace menu (Dashboard, Calendar, Bookings, Services, Addons, Settings)
        // and the Settings tabs are added by TZSEM_Admin_Menu. See includes/class-tzsem-admin-menu.php.

    }



    function insert_button() {
        // Form data is provided by the company-scoped selector below. Do not
        // query the entire forms table here merely to construct unused HTML.
        if ( ! is_user_logged_in() ) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only editor routing.
        wp_enqueue_style( 'wp-jquery-ui-dialog' );
        wp_enqueue_script( 'jquery-ui-dialog' );
        wp_enqueue_script( 'tz_sem_hour_classic_editor', plugins_url( '/js/insertpanel.js', __FILE__ ), array(), '1.0.0', true );

        wp_localize_script( 'tz_sem_hour_classic_editor', 'tz_sem_hour_formsclassic', array(
            'forms' => $this->getThisUserForms(),
            'siteUrl' => get_site_url(),
        ) );
        wp_add_inline_script( 'tz_sem_hour_classic_editor', 'document.addEventListener("click",function(e){var a=e.target.closest?e.target.closest("a.tzsemhbinsertb"):null;if(a){e.preventDefault();if(typeof tz_sem_appointments_fpanel!=="undefined"){tz_sem_appointments_fpanel.open();}}});' );

        print '<a href="#" class="tzsemhbinsertb" title="' . esc_attr__( 'Insert Scheduling & Enquiries Manager booking form', 'titan-zero-scheduling-enquiries-manager' ) . '"><img hspace="5" src="' . esc_url( plugins_url( '/images/tz_sem_form.gif', __FILE__ ) ) . '" alt="' . esc_attr__( 'Insert Scheduling & Enquiries Manager booking form', 'titan-zero-scheduling-enquiries-manager' ) . '" /></a>';
    }

    function getThisUserForms() {
        require_once __DIR__ . '/includes/class-tzsem-scoped-store.php';
        require_once __DIR__ . '/includes/class-tzsem-access-list.php';
        $forms = array( array(
            'value' => 0,
            'label' => __( '- Please select a booking form -', 'titan-zero-scheduling-enquiries-manager' ),
        ) );
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 || ! is_user_logged_in() ) { return $forms; }
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id,form_name,tz_sem_user_access FROM %i WHERE company_id = %d ORDER BY form_name',
            $wpdb->prefix . TZSEM_Tables::FORMS, $company
        ) );
        if ( ! is_array( $rows ) ) { return $forms; }
        $can_manage = current_user_can( 'tz_sem_access' );
        $user_id = get_current_user_id();
        foreach ( $rows as $row ) {
            if ( ! $can_manage && ! in_array( $user_id, TZSEM_Access_List::decode( $row->tz_sem_user_access ), true ) ) {
                continue;
            }
            $forms[] = array(
                'value' => absint( $row->id ),
                'label' => sanitize_text_field( $row->form_name ),
            );
        }
        return $forms;
    }


    /**
     * Returns the full path of one of the plugin's own PHP parts. A missing part stops
     * with a clear message, instead of a blank page. The caller includes the file itself,
     * so the part runs in the caller's variable scope.
     */
    private function part_path( $relative_path ) {
        $path = dirname( __FILE__ ) . '/' . $relative_path;
        if ( is_readable( $path ) ) {
            return $path;
        }
        wp_die( esc_html( sprintf(
            /* translators: %s: file name inside the plugin folder. */
            __( 'Scheduling & Enquiries Manager is incomplete: the file %s is missing. Reinstall the plugin.', 'titan-zero-scheduling-enquiries-manager' ),
            $relative_path
        ) ) );
    }

    public function settings_page() {
        global $wpdb;
        
        if ($this->get_param("page") === TZSEM_Admin_Menu::HELP)
        {
            include_once $this->part_path( 'tzsem-help.inc.php' );
        }
        else if ($this->get_param("page") === TZSEM_Admin_Menu::SETTINGS)
        {
            include_once $this->part_path( 'tzsem-settings.inc.php' );
        }
        else if (in_array( $this->get_param("page"), array( TZSEM_Admin_Menu::ADDONS, 'tzsem_addons' ), true ))
        {
            include_once $this->part_path( 'tzsem-addons.inc.php' );
        } 
        else if ($this->get_param("cal") || $this->get_param("cal") == '0' || $this->get_param("pwizard") == '1')
        {
            $this->item = intval($this->get_param("cal"));
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
            if (isset($_GET["edit"]) && tzsem_request_text( 'get', "edit" ) == '1')
                include_once $this->part_path( 'tzsem-admin-int.inc.php' );
            else if ($this->get_param("schedule") == '1')
                include_once $this->part_path( 'tzsem-admin-int-schedule.inc.php' );
            else if ($this->get_param("list") == '1')
                include_once $this->part_path( 'tzsem-admin-int-message-list.inc.php' );
            else if ($this->get_param("report") == '1')
                include_once $this->part_path( 'tzsem-admin-int-report.inc.php' );
            else if ($this->get_param("addbk") == '1')
                include_once $this->part_path( 'tzsem-admin-int-add-booking.inc.php' );
            else if ($this->get_param("blocktimes") == '1')
                include_once $this->part_path( 'tzsem-admin-int-block-times.inc.php' );
            else if ($this->get_param("pwizard") == '1')
            {
                if ($this->get_param("cal"))
                    $this->item = intval($this->get_param("cal"));
                include_once $this->part_path( 'tzsem-publish-wizzard.inc.php' );
            }
            else
                include_once $this->part_path( 'tzsem-admin-int.inc.php' );
        }
        else
            include_once $this->part_path( 'tzsem-admin-int-list.inc.php' );
    }


    function gutenberg_block() {
        global $wpdb;
        
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
        if (!isset($_GET["page"]) || substr(tzsem_request_text( 'get', "page" ),0,3) != 'tz_sem_') {

            wp_enqueue_script('tz_sem_hour_gutenberg_editor', plugins_url('/js/block.js', __FILE__), array(), '1.0.0', true);

            wp_enqueue_style('tzsemapp-calendarstyle', plugins_url('css/cupertino/calendar.css', __FILE__), array(), '1.0.0');
            wp_enqueue_style('tzsemapp-publicstyle', plugins_url('css/stylepublic.css', __FILE__), array(), '1.0.0');
            if (defined("TZSEM_DYNAMIC_LOADING"))
            {
                wp_enqueue_script( $this->prefix.'_builder_script',
                       $this->fixurl($this->get_site_url( false ),'tz_sem_resources=public'),array("jquery","jquery-ui-core","jquery-ui-datepicker","jquery-ui-widget","jquery-ui-position","jquery-ui-tooltip"), '1.0.0', true );
            }
            else
            {
                wp_enqueue_script( $this->prefix.'_builder_script',
                      plugins_url('js/tzsemform-public.js', __FILE__),array("jquery","jquery-ui-core","jquery-ui-datepicker","jquery-ui-widget","jquery-ui-position","jquery-ui-tooltip"), (string) filemtime(__DIR__.'/js/tzsemform-public.js').'-form-json-1', true );
            }    

            $forms = $this->getThisUserForms();

            wp_localize_script( 'tz_sem_hour_gutenberg_editor', 'tz_sem_hour_forms', array(
                                'forms' => $forms,
                                'siteUrl' => get_site_url()
                              ) );
        }
                          
    }


public function render_form_admin( $atts ) {
    global $wpdb;

    // 1. Check if formId is set. If not, bail early.
    if ( empty( $atts['formId'] ) ) {
        return esc_html__( 'Please select a booking form.', 'titan-zero-scheduling-enquiries-manager' );
    }

    // The block attribute can come from the public REST renderer: reject type coercion
    // and verify the form belongs to the current business before rendering it.
    $tzsem_raw_id = $atts['formId'];
    if ( ! is_string( $tzsem_raw_id ) && ! is_int( $tzsem_raw_id ) ) {
        return esc_html__( 'Please select a booking form.', 'titan-zero-scheduling-enquiries-manager' );
    }
    if ( ! preg_match( '/^[1-9][0-9]{0,17}$/D', (string) $tzsem_raw_id ) ) {
        return esc_html__( 'Please select a booking form.', 'titan-zero-scheduling-enquiries-manager' );
    }
    $form_id = absint( $tzsem_raw_id );
    $tzsem_company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
    if ( $tzsem_company < 1 || (int) TZSEM_Scoped_Store::company_for_form( $form_id ) !== $tzsem_company ) {
        return esc_html__( 'Please select a booking form.', 'titan-zero-scheduling-enquiries-manager' );
    }

    // The ownership constraint is repeated in SQL to avoid a cross-business race.
    $tzsem_table_name = $wpdb->prefix . TZSEM_Tables::FORMS;
    $tzsem_myrows = $wpdb->get_results(
        $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND company_id = %d', $tzsem_table_name, $form_id, $tzsem_company )
    );

    // If the form doesn't exist in the DB, bail early.
    if ( empty( $tzsem_myrows ) ) {
        return esc_html__( 'Please select a booking form.', 'titan-zero-scheduling-enquiries-manager' );
    }

    // 3. Determine if we are inside the Gutenberg Editor via the REST API
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
    $is_gutenberg_editor = defined( 'REST_REQUEST' ) && REST_REQUEST && ! empty( $_REQUEST['context'] ) && 'edit' === tzsem_request_text( 'request', 'context' );

    // 4. Handle Frontend Output
    if ( ! $is_gutenberg_editor ) {
        return $this->filter_content( array( 'id' => $form_id ) );
    }

    // 5. Handle Editor Output
    $this->setId( $form_id );

    // Prevent PHP warning if instanceId is missing
    $instance_id = isset( $atts['instanceId'] ) && is_scalar( $atts['instanceId'] )
        ? substr( sanitize_text_field( (string) $atts['instanceId'] ), 0, 80 )
        : (string) wp_rand( 10000, 99999 );
    $escaped_id  = esc_attr( $instance_id );

    // Clean up the form structure string
    $form_structure = esc_attr( $this->get_option( 'form_structure' ) );
    $form_structure = str_replace( array( "\r", "\n" ), '', $form_structure );

    // Use sprintf for a clean, readable HTML template
    return sprintf(
        '<div style="padding: 30px 20px; border: 2px dashed #4a5366; background-color: #232834; color: #a4acba; border-radius: 8px; text-align: center; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Oxygen-Sans, Ubuntu, Cantarell, \'Helvetica Neue\', sans-serif;">
            <span style="font-size: 32px; display: block; margin-bottom: 12px;">✅</span>
            <strong style="font-size: 16px; color: #1d2327; display: block; margin-bottom: 8px;">%1$s</strong>
            <span style="font-size: 14px; color: #50575e;">%2$s</span>
        </div>',
        esc_html__( 'OK, booking form selected. Great!', 'titan-zero-scheduling-enquiries-manager' ),
        esc_html__( 'The appointment booking form will appear here when viewed in the public website.', 'titan-zero-scheduling-enquiries-manager' )
    );
    /**
    return sprintf(
        '<input type="hidden" name="form_structure%1$s" id="form_structure%1$s" value="%2$s" />
        <fieldset class="tz_sem_gutenberg_editor" disabled>
            <div id="tzsemform">
                <div id="tz_sem_form_%1$s">
                    <div id="formheader_%1$s"></div>
                    <div id="fieldlist_%1$s"></div>
                </div>
            </div>
        </fieldset>',
        $escaped_id,
        $form_structure
    );
    */
}


    function insert_adminScripts( $hook ) {
        
        // Use the admin hook suffix rather than reading request parameters to identify the settings screen.
        if ( is_string( $hook ) && false !== strpos( $hook, 'page_tz_sem_settings' ) ) {
            wp_enqueue_style( 'tzsem-settings-screen', plugins_url( 'css/tzsem-settings.css', __FILE__ ), array(), (string) filemtime( __DIR__ . '/css/tzsem-settings.css' ) );
        }
        
        if ($this->get_param("page") == $this->menu_parameter && $this->get_param("blocktimes") != '1' && $this->get_param("addbk") != '1')
        {


            if (defined("TZSEM_DYNAMIC_LOADING"))
            {
                wp_enqueue_script($this->prefix.'_builder_script', $this->get_site_url( true ).'?tz_sem_resources=admin', array("jquery","jquery-ui-core","jquery-ui-sortable","jquery-ui-tabs","jquery-ui-droppable","jquery-ui-button","jquery-ui-datepicker"), '1.0.0', true);
            }
            else
            {
                // Papa Parse 5.7.0 (MIT) provides Papa.parse for CSV import; the builder bundle no longer embeds it.
                wp_enqueue_script($this->prefix.'_papaparse', plugins_url('js/tzsemform-admin-fields/00_jquery.parse.min.js', __FILE__), array(), '5.7.0', true);
                wp_enqueue_script($this->prefix.'_form_json', plugins_url('js/tzsem-form-json.js', __FILE__), array('jquery'), (string) filemtime(__DIR__.'/js/tzsem-form-json.js'), true);
                wp_enqueue_script($this->prefix.'_builder_script', plugins_url('js/tzsemform-admin.js', __FILE__), array("jquery","jquery-ui-core","jquery-ui-sortable","jquery-ui-tabs","jquery-ui-droppable","jquery-ui-button","jquery-ui-datepicker", $this->prefix.'_papaparse', $this->prefix.'_form_json'), (string) filemtime(__DIR__.'/js/tzsemform-admin.js'), true);
            }
                
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
            if (isset($_GET["report"]) && tzsem_request_text( 'get', "report" ) == '1') 
            {
                wp_enqueue_script('tzsemstatschart', plugins_url('js/chart.js', __FILE__), array('jquery'), '1.0.0', true);
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
            if (isset($_GET["calendarview"]) && tzsem_request_text( 'get', "calendarview" ) == '1')
            {
                wp_enqueue_script( 'jquery-ui-dialog' );
                
                wp_enqueue_style('tzsem-jquery-schedcalstyle', plugins_url('/tzsem-calendar/css/cupertino/calendar.css', __FILE__), array(), '1.0.0');
                wp_enqueue_style('tzsem-jquery-schedcalstylemv', plugins_url('/tzsem-calendar/css/main.css', __FILE__), array(), '1.0.0');
                
                wp_enqueue_script('underscore');
                wp_enqueue_script('tzsem-schedcal-rrule', plugins_url('/tzsem-calendar/js/rrule.js', __FILE__), array(), '1.0.0', true);  
                wp_enqueue_script('tzsem-schedcal-common', plugins_url('/tzsem-calendar/js/Common.js', __FILE__), array('jquery'), '1.0.0', true);

                if (file_exists(dirname( __FILE__ ).'/tzsem-calendar/language/tz_sem_calendar_lang_'.$this->mv_autodetect_language().'.js'))
                    $langscript = plugins_url('/tzsem-calendar/language/tz_sem_calendar_lang_'.$this->mv_autodetect_language().'.js', __FILE__);
                else
                    $langscript = plugins_url('/tzsem-calendar/language/tz_sem_calendar_lang_en_GB.js', __FILE__);

                wp_enqueue_script('tzsemtslots-schedcal-lang', $langscript, array(), '1.0.0', true);
                // Declare dependencies so the scripts load in the order they need: the calendar reads the
                // language strings and Common.js when it loads; tzsemcalendar.js calls both.
                wp_enqueue_script('tzsemtslots-schedcal-calendar', plugins_url('/tzsem-calendar/js/jquery.calendar.js', __FILE__), array('jquery', 'tzsem-schedcal-common', 'tzsemtslots-schedcal-lang'), '1.0.0', true);
                wp_enqueue_script('tzsemtslots-schedcal-alert', plugins_url('/tzsem-calendar/js/jquery.alert.js', __FILE__), array('jquery'), '1.0.0', true);
                wp_enqueue_script('tzsemtslots-schedcal-tzsemcalendar', plugins_url('/tzsem-calendar/js/tzsemcalendar.js', __FILE__), array('jquery', 'jquery-ui-dialog', 'tzsem-schedcal-rrule', 'tzsem-schedcal-common', 'tzsemtslots-schedcal-lang', 'tzsemtslots-schedcal-calendar', 'tzsemtslots-schedcal-alert'), '1.0.0', true);
            }

            wp_enqueue_style('tzsem-jquery-ui-style', plugins_url('/css/cupertino/jquery-ui-1.8.20.custom.css', __FILE__), array(), '1.0.0');            
            wp_enqueue_style('tzsemapp-style', plugins_url('/css/style.css', __FILE__), array(), '1.0.0');
            wp_enqueue_style('tzsemapp-newadminstyle', plugins_url('/css/newadminlayout.css', __FILE__), array(), (string) filemtime( __DIR__ . '/css/newadminlayout.css' ));
            wp_enqueue_script('tzsem-admin-accessibility', plugins_url('/js/tzsem-admin-accessibility.js', __FILE__), array(), '1.0.0', true);
            $calendar_language = $this->get_option('calendar_language','');
            if ($calendar_language == '') $calendar_language = $this->autodetect_language();
            if ($calendar_language != '')
                wp_enqueue_script($this->prefix.'_language_file', plugins_url('js/languages/jquery.ui.datepicker-'.$calendar_language.'.js', __FILE__), array("jquery","jquery-ui-core","jquery-ui-sortable","jquery-ui-tabs","jquery-ui-droppable","jquery-ui-button","jquery-ui-datepicker"), '1.0.0', true);
        }  else if ($this->get_param("blocktimes") == '1') {                        
            foreach ( array( 'jquery-ui-core','jquery-ui-sortable','jquery-ui-tabs','jquery-ui-droppable','jquery-ui-button','jquery-ui-datepicker' ) as $tzsem_ui_dep ) { wp_enqueue_script( $tzsem_ui_dep ); }
            
            
            wp_enqueue_style('tzsemapp-newadminstyle', plugins_url('/css/newadminlayout.css', __FILE__), array(), (string) filemtime( __DIR__ . '/css/newadminlayout.css' ));
        }
        if( 'post.php' != $hook  && 'post-new.php' != $hook )
            return;
        // space to include some script in the post or page areas if needed
    }


    function mv_autodetect_language()
    {
            $basename = '/tzsem-calendar/language/tz_sem_calendar_lang_';
    
            $binfo = str_replace('-','_',get_bloginfo('language'));
    
            $tzsem_options = array ($binfo,
                              strtolower($binfo),
                              substr(strtolower($binfo),0,2)."_".substr(strtoupper($binfo),strlen(strtoupper($binfo))-2,2),
                              substr(strtolower($binfo),0,2)."_".substr(strtoupper($binfo),0,2),
                              substr(strtolower($binfo),0,2),
                              substr(strtolower($binfo),strlen(strtolower($binfo))-2,2)
                              );
            foreach ($tzsem_options as $tzsem_option)
            {
                if (file_exists(dirname( __FILE__ ).$basename.$tzsem_option.'.js'))
                    return $tzsem_option;
                $tzsem_option = str_replace ("-","_", $tzsem_option);
                if (file_exists(dirname( __FILE__ ).$basename.$tzsem_option.'.js'))
                    return $tzsem_option;
            }
            return '';
    }

    function autodetect_language() {
        $basename = '/js/languages/jquery.ui.datepicker-';

        $tzsem_options = array (get_bloginfo('language'),
                          strtolower(get_bloginfo('language')),
                          substr(strtolower(get_bloginfo('language')),0,2)."-".substr(strtoupper(get_bloginfo('language')),strlen(strtoupper(get_bloginfo('language')))-2,2),
                          substr(strtolower(get_bloginfo('language')),0,2),
                          substr(strtolower(get_bloginfo('language')),strlen(strtolower(get_bloginfo('language')))-2,2)
                          );
        foreach ($tzsem_options as $tzsem_option)
        {
            if (file_exists(dirname( __FILE__ ).$basename.$tzsem_option.'.js'))
                return $tzsem_option;
            $tzsem_option = str_replace ("-","_", $tzsem_option);
            if (file_exists(dirname( __FILE__ ).$basename.$tzsem_option.'.js'))
                return $tzsem_option;
        }
        return '';
    }


   public function data_management_pluginsloaded() {
       
       tzsem_loading_add_ons();

       // Scheduled report sending runs from WP-Cron (see run_scheduled_reports) instead of on every front-end request.
       add_action( 'tz_sem_reports_cron', array( $this, 'run_scheduled_reports' ) );
       if ( ! wp_next_scheduled( 'tz_sem_reports_cron' ) )
           wp_schedule_event( time() + 300, 'hourly', 'tz_sem_reports_cron' );

       // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
       if (isset($_GET["tz_sem_resources"]))
       {
           add_filter( 'trp_allow_tp_to_run', 'tzsem_hour_tp_disable_filter' );
       }
   }


   function data_management_loaded() {
        global $wpdb;

        $action = $this->get_param('tz_sem_do_action_loaded');
    	if (!$action) return; // go out if the call isn't for this one

        if ( 'wizard' === $action ) {
            // Publishing modifies WordPress posts and must never use an unverified calendar.
            if ( 'POST' !== ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) || ! current_user_can( 'tz_sem_access' ) ) {
                wp_die( esc_html__( 'Not authorized to publish a booking form.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            $tzsem_wizard_nonce = tzsem_request_text( 'post', 'anonce' );
            if ( ! is_string( $tzsem_wizard_nonce ) || ! wp_verify_nonce( $tzsem_wizard_nonce, 'tz_sem_actions_pwizard' ) ) {
                $this->nonce_failed();
            }
            require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';
            $tzsem_wizard_id = TZSEM_Admin_Request_Ids::positive( tzsem_request_text( 'post', 'tz_sem_hour_id' ) );
            if ( null === $tzsem_wizard_id || ! $this->check_current_user_access( $tzsem_wizard_id ) ) {
                wp_die( esc_html__( 'Calendar access denied.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            $this->item = $tzsem_wizard_id;
            $tzsem_publish_to = tzsem_request_text( 'post', 'whereto' );
            if ( ! is_string( $tzsem_publish_to ) || ! in_array( $tzsem_publish_to, array( '0', '1', '2', '3' ), true ) ) {
                wp_die( esc_html__( 'Invalid publishing destination.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
            if ( ( '0' === $tzsem_publish_to || '2' === $tzsem_publish_to ) && ! current_user_can( 'edit_pages' ) ) {
                wp_die( esc_html__( 'Page editing permission required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            if ( ( '1' === $tzsem_publish_to || '3' === $tzsem_publish_to ) && ! current_user_can( 'edit_posts' ) ) {
                wp_die( esc_html__( 'Post editing permission required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            $shortcode = '[TZSEM_SCHEDULING  id="'.$this->item .'"]';
            $this->postURL = $this->publish_on( $tzsem_publish_to, $this->sanitize( (isset($_POST["publishpage"]) ? tzsem_request_text( 'post', "publishpage" ) : '') ), $this->sanitize( (isset($_POST["publishpost"]) ? tzsem_request_text( 'post', "publishpost" ) : '') ), $shortcode, $this->sanitize( (isset($_POST["posttitle"]) ? tzsem_request_text( 'post', "posttitle" ) : '' ) )); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            return;
        }

        // ...
        echo esc_html__( 'Some unexpected error happened. If you see this error contact the support service at ', 'titan-zero-scheduling-enquiries-manager' );

        exit();
    }


    private function publish_on( $whereto, $publishpage = '', $publishpost = '', $content = '', $posttitle = 'Booking Form' ) {
        global $wpdb;
        $id = '';
        if ( ! in_array( (string) $whereto, array( '0', '1', '2', '3' ), true ) ) { return ''; }
        if ($whereto == '0' || $whereto =='1') // new page
        {
            $my_post = array(
              'post_title'    => $posttitle,
              'post_type' => ($whereto == '0'?'page':'post'),
              'post_content'  => __( 'This is a <b>preview</b> page, remember to publish it if needed. You can edit the full calendar and form settings into the admin settings page.<br /><br /> ', 'titan-zero-scheduling-enquiries-manager' ).$content,
              'post_status'   => 'draft'
            );

            // Insert the post into the database
            $id = wp_insert_post( $my_post );
        }
        else
        {
            $id = ($whereto == '2'?$publishpage:$publishpost);
            $post = get_post( $id );
            // Prevent a valid post ID being substituted for a page destination (or vice versa).
            $expected_post_type = '2' === (string) $whereto ? 'page' : 'post';
            if ( ! $post || $post->post_type !== $expected_post_type || ! current_user_can( 'edit_post', $post->ID ) ) { return ''; }
            $pos = strpos($post->post_content,$content);
            if ($pos === false)
            {
                $my_post = array(
                      'ID'           => $id,
                      'post_content' => $content.$post->post_content,
                  );
                // Update the post into the database
                wp_update_post( $my_post );
            }
        }
        return get_permalink( $id );
    }


    function print_tz_sem_calendar_format( $tzsem_data, $formid = 0, $dataquery = '', $startdate = '', $enddate = '' ) {
        // $tzsem_data[$tzsem_k]["d"] - date
        // $tzsem_data[$tzsem_k]["h1"] - hour
        // $tzsem_data[$tzsem_k]["m1"] - minute
        // $tzsem_data[$tzsem_k]["h2"] - hour end
        // $tzsem_data[$tzsem_k]["m2"] - minute end
        // $tzsem_data[$tzsem_k]["info"] - description

        function tzsem_js_to_php_time( $jsdate ) {
          $ret = null;
          if(preg_match('@(\d+)/(\d+)/(\d+)\s+(\d+):(\d+)((am|pm)*)@', $jsdate, $matches)==1){
            if ($matches[6]=="pm")
                if ($matches[4]<12)
                    $matches[4] += 12;
            $ret = mktime($matches[4], $matches[5], 0, $matches[1], $matches[2], $matches[3]);
          }else if(preg_match('@(\d+)/(\d+)/(\d+)@', $jsdate, $matches)==1){
            $ret = mktime(0, 0, 0, $matches[1], $matches[2], $matches[3]);
          }
          return $ret;
        }


        function tzsem_php_to_mysql_time( $phpDate ) {
            return gmdate("Y-m-d H:i:s", $phpDate);
        }


        function tzsem_php_to_js_time( $phpDate ) {
            return @gmdate("m/d/Y H:i", $phpDate);
        }


        function tzsem_mysql_to_php_time( $sqlDate ) {
            $a1 = explode (" ",$sqlDate);
            $a2 = explode ("-",$a1[0]);
            $a3 = explode (":",$a1[1]);
            $a3[0] = isset($a3[0]) ? intval($a3[0]) : 0;
            $a3[1] = isset($a3[1]) ? intval($a3[1]) : 0;
            $a3[2] = isset($a3[2]) ? intval($a3[2]) : 0;
            $a2[0] = isset($a2[0]) ? intval($a2[0]) : 0;
            $a2[1] = isset($a2[1]) ? intval($a2[1]) : 0;
            $a2[2] = isset($a2[2]) ? intval($a2[2]) : 0;
            $t = mktime( $a3[0], $a3[1], $a3[2], $a2[1], $a2[2], $a2[0] );
            return $t;
        }

        usort($tzsem_data, array($this, 'wptsbk_custom_sort') );

        // Only bookings inside the requested range are sent to the calendar.
        $tzsem_data = array_values( array_filter( $tzsem_data, function ( $tzsem_item ) use ( $startdate, $enddate ) {
            return $this->date_in_range( $tzsem_item['d'] ?? '', $startdate, $enddate );
        } ) );

        $ret = array();
        $ret['events'] = array();
        $ret["issort"] = true;
        $ret['error'] = null;
        $d1 = tzsem_js_to_php_time( $startdate );
        $d2 = tzsem_js_to_php_time( $enddate );
        $d1 = mktime(0, 0, 0,  gmdate("m", $d1), gmdate("d", $d1), gmdate("Y", $d1));
        $d2 = mktime(0, 0, 0, gmdate("m", $d2), gmdate("d", $d2), gmdate("Y", $d2))+24*60*60-1;
        $ret["start"] = tzsem_php_to_js_time($d1);
        $ret["end"] = tzsem_php_to_js_time($d2);

        $aid = 1;
        foreach ($tzsem_data as $tzsem_item)
        {
            $datetime = $tzsem_item["d"]." ".$tzsem_item["h1"].":".($tzsem_item["m1"]<10?"0":"").$tzsem_item["m1"];
            $datetime2 = $tzsem_item["d"]." ".$tzsem_item["h2"].":".($tzsem_item["m2"]<10?"0":"").$tzsem_item["m2"];
            $ev = array(
                $aid++,//mt_rand(1,9999999), //$row["id"],
                $tzsem_item["e"],
                tzsem_php_to_js_time(tzsem_mysql_to_php_time($datetime)),
                tzsem_php_to_js_time(tzsem_mysql_to_php_time($datetime2)),
                0, // is  all day event?
                0, // more than one day event
                '',//Recurring event rule,
                '#3CF',
                0,//editable
                '',
                '',//$attends
                $tzsem_item["info"],
                '',
                1
            );
            $ret['events'][] = $ev;
        }
        $dataoutput = wp_json_encode($ret);
        do_action( 'tzsem_cache_store', $formid, $dataquery, $dataoutput );
        echo wp_json_encode( $ret );
        exit;
    }


    /**
     * True when a booking date falls inside the requested range. Both ends are inclusive and compared by day.
     * The dates are read by strtotime() and formatted by gmdate() in the same zone (WordPress keeps the PHP default
     * zone at UTC), so the day does not shift. An empty or unreadable range keeps every date.
     */
    private function date_in_range( $date, $startdate, $enddate ) {
        $start = strtotime( (string) $startdate );
        $end   = strtotime( (string) $enddate );
        $day   = strtotime( (string) $date );
        // A damaged date must not bypass a requested range. An empty range is
        // permitted for legacy clients, but does not legitimize invalid records.
        if ( ! is_string( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) ||
             ! checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ||
             false === $day ) {
            return false;
        }
        if ( '' === $startdate && '' === $enddate ) {
            return true;
        }
        if ( false === $start || false === $end ) {
            return false;
        }
        $day_str = gmdate( 'Y-m-d', $day );
        return $day_str >= gmdate( 'Y-m-d', $start ) && $day_str <= gmdate( 'Y-m-d', $end );
    }

    public function wptsbk_custom_sort( $a, $b ) {
          return ((($a['d']>$b['d']) ||
                   ($a['d']==$b['d'] && $a['h1']>$b['h1']) ||
                   ($a['d']==$b['d'] && $a['h1']==$b['h1'] && $a['m1']>$b['m1'])) ? 1 : -1);
    }


    function check_current_user_access( $calid = '' )
    {
        // A WordPress capability alone does not authorize crossing companies.
        // Verify the calendar's owner before reading its stored access list.
        $calid = absint( $calid );
        if ( $calid < 1 || ! is_user_logged_in() || ! class_exists( 'TZSEM_Scoped_Store' ) ) {
            return false;
        }
        $company = TZSEM_Scoped_Store::company_id();
        if ( $company < 1 || TZSEM_Scoped_Store::company_for_form( $calid ) !== $company ) {
            return false;
        }
        $user_id = get_current_user_id();
        if ( $user_id < 1 ) { return false; }
        $saved_id = $this->item;
        $this->setID( $calid );
        // The delegated list (tz_sem_user_access) never grants on its own: the page capability is required (issue #189).
        $allowed = current_user_can( 'tz_sem_access' );
        $this->setID( $saved_id );
        return $allowed;
    }


    function data_management() {
        global $wpdb;
            
        // Invalid request types must never reach sanitize_text_field()/absint() as arrays.
        $tzsem_requested_action = tzsem_request_text( 'post', 'tz_sem_app_action' );
        if ( '' === $tzsem_requested_action ) { $tzsem_requested_action = tzsem_request_text( 'get', 'tz_sem_app_action' ); }
        // A POST endpoint must not have a second, contradictory action in the query string.
        // Disallow request-method confusion before any calendar or resource processing.
        if ( 'POST' === ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) &&
            isset( $_GET['tz_sem_app_action'] ) &&
            tzsem_request_text( 'get', 'tz_sem_app_action' ) !== $tzsem_requested_action ) {
            status_header( 400 );
            exit;
        }
        if ( ! is_string( $tzsem_requested_action ) || strlen( $tzsem_requested_action ) > 32 ) {
            status_header( 400 );
            exit;
        }
        $tzsem_requested_action = sanitize_key( wp_unslash( $tzsem_requested_action ) );
        if ( in_array( $tzsem_requested_action, array( 'get_slots', 'get_native_slots', 'mv' ), true ) && 'POST' !== ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ) {
            status_header( 405 );
            header( 'Allow: POST' );
            exit;
        }
        if ( in_array( $tzsem_requested_action, array( 'get_slots', 'get_native_slots', 'mv' ), true ) && 'POST' === ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) )
        {
            $tzsem_raw_form = tzsem_request_text( 'post', 'formid' );
            $tzsem_raw_field = tzsem_request_text( 'post', 'formfield' );
            if ( ! is_scalar( $tzsem_raw_form ) || ! ctype_digit( (string) $tzsem_raw_form ) ||
                 ! is_string( $tzsem_raw_field ) || strlen( $tzsem_raw_field ) > 128 ) {
                status_header( 400 );
                header( 'Content-Type: application/json; charset=UTF-8' );
                echo '[]';
                exit;
            }
            $formid = absint( $tzsem_raw_form );
            $field = sanitize_key( $tzsem_raw_field );

            // Public availability is intentionally anonymous, but a form ID must never be
            // trusted as a tenant boundary. Resolve ownership from the canonical forms table
            // and bind the booking query to the same owner. Unknown/legacy unowned forms fail closed.
            require_once __DIR__ . '/includes/class-tzsem-public-slot-scope.php';
            $tzsem_slot_company = TZSEM_Public_Slot_Scope::owner_for_form( $formid );
            if ( $tzsem_slot_company < 1 ) {
                status_header( 404 );
                header( 'Content-Type: application/json; charset=UTF-8' );
                echo '[]';
                exit;
            }
            // A connected form never presents local availability or exposes native identifiers.
            if ( 'mv' !== $tzsem_requested_action ) {
                require_once __DIR__ . '/includes/class-tzsem-connected-booking.php';
                $tzsem_durations = null;
                $tzsem_map = TZSEM_Connected_Booking::validated_mapping( $wpdb, $formid, $tzsem_durations );
                if ( null !== $tzsem_map || 'get_native_slots' === $tzsem_requested_action ) {
                    header( 'Content-Type: application/json; charset=UTF-8' );
                    header( 'Cache-Control: no-store, private' );
                    header( 'X-Content-Type-Options: nosniff' );
                    if ( ! is_array( $tzsem_map ) || ( $tzsem_map['local_company_id'] ?? null ) !== $tzsem_slot_company || ( $tzsem_map['field'] ?? null ) !== $field ) {
                        status_header( 503 ); echo '{"connected":true,"available":false}'; exit;
                    }
                    if ( 'get_slots' === $tzsem_requested_action ) {
                        echo '{"connected":true}'; exit;
                    }
                    require_once __DIR__ . '/includes/class-tzsem-connected-booking-read.php';
                    $tzsem_local_service = tzsem_request_text( 'post', 'service' );
                    $tzsem_native = TZSEM_Connected_Booking_Read::public_day( $tzsem_map, $tzsem_local_service, tzsem_request_text( 'post', 'date' ), is_string( $tzsem_local_service ) ? ( $tzsem_durations[$tzsem_local_service] ?? null ) : null );
                    if ( false === $tzsem_native ) { status_header( 503 ); echo '{"connected":true,"available":false}'; exit; }
                    echo wp_json_encode( array( 'connected' => true, 'available' => true, 'slots' => $tzsem_native ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response.
                    exit;
                }
            }
            // Staff multi-view must also match the Workspace company's active context.
            if ( 'mv' === $tzsem_requested_action &&
                 ! TZSEM_Public_Slot_Scope::staff_can_view( $tzsem_slot_company ) ) {
                status_header( 403 );
                echo 'Forbidden';
                exit;
            }

            // The multi-view calendar feed (POST, tz_sem_app_action=mv) shows booking details to staff only.
            if ('mv' === $tzsem_requested_action)
            {
                if ( ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
                if ( ! is_user_logged_in() || ! $this->check_current_user_access( $formid ) ) { echo esc_html__( 'Authentication required', 'titan-zero-scheduling-enquiries-manager' ); exit; }
            }

            if ('mv' === $tzsem_requested_action)
            {
                $t_content_admin = get_option('tz_sem_schcalcontent_admin',TZSEM_SCHCALCONTENT_ADMIN);
                $t_title_admin = get_option('tz_sem_schcaltitle_admin',TZSEM_SCHCALTITLE_ADMIN);
                $t_content_public = get_option('tz_sem_schcalcontent_public',TZSEM_SCHCALCONTENT_PUBLIC);
                $t_title_public = get_option('tz_sem_schcaltitle_public',TZSEM_SCHCALTITLE_PUBLIC);
                $t_content_admin = apply_filters( 'tzsem_mv_content_admin_filter', $t_content_admin,  intval($formid) );
                $t_title_admin = apply_filters( 'tzsem_mv_title_admin_filter', $t_title_admin,  intval($formid) );
                $t_content_public = apply_filters( 'tzsem_mv_content_public_filter', $t_content_public,  intval($formid) );
                $t_title_public = apply_filters( 'tzsem_mv_title_public_filter', $t_title_public,  intval($formid) );
            }

            // Reject malformed/oversized date ranges before querying and decoding bookings.
            // Reject array/object parameters before calling WordPress string sanitizers.
            $tzsem_raw_start = tzsem_request_text( 'post', 'startdate' );
            $tzsem_raw_end   = tzsem_request_text( 'post', 'enddate' );
            if ( ! is_string( $tzsem_raw_start ) || ! is_string( $tzsem_raw_end ) ) {
                status_header( 400 );
                header( 'Content-Type: application/json; charset=UTF-8' );
                echo '[]';
                exit;
            }
            $tzsem_range_start = $tzsem_raw_start;
            $tzsem_range_end   = $tzsem_raw_end;
            if ( ! TZSEM_Public_Slot_Scope::valid_date_range( $tzsem_range_start, $tzsem_range_end ) ) {
                status_header( 400 );
                header( 'Content-Type: application/json; charset=UTF-8' );
                echo '[]';
                exit;
            }

            // Blocked slots are left out of the calendar feed unless the setting shows them.
            $tzsem_include_blocked = ( tzsem_request_text( 'request', 'tz_sem_app_action' ) != 'mv' || get_option('tz_sem_sch_admin_blockedt','') == 'Yes' );
            if ( $tzsem_include_blocked )
                $dataquery = $wpdb->prepare( "SELECT data,notifyto,posted_data FROM %i WHERE formid=%d AND company_id=%d", $wpdb->prefix.TZSEM_Tables::BOOKINGS, $formid, $tzsem_slot_company );
            else
                $dataquery = $wpdb->prepare( "SELECT data,notifyto,posted_data FROM %i WHERE formid=%d AND company_id=%d AND notifyto<>%s", $wpdb->prefix.TZSEM_Tables::BOOKINGS, $formid, $tzsem_slot_company, $this->blocked_by_admin_indicator );

            // The cached feed depends on the date range, so the range is part of the cache key.
            $dataquery .= '|' . $tzsem_range_start . '|' . $tzsem_range_end;
            do_action( 'tzsem_cache_check', $formid, $dataquery );

            // Clear the previous query's error state so the availability response
            // reflects only this database read. A current failure is fail-closed below.
            if ( method_exists( $wpdb, 'flush' ) ) { $wpdb->flush(); }
            // The same two queries as $dataquery, written out so each prepare() call gets a literal string.
            if ( $tzsem_include_blocked )
                $tzsem_myrows = $wpdb->get_results( $wpdb->prepare( "SELECT id,data,notifyto,posted_data FROM %i WHERE formid=%d AND company_id=%d", $wpdb->prefix.TZSEM_Tables::BOOKINGS, $formid, $tzsem_slot_company ) );
            else
                $tzsem_myrows = $wpdb->get_results( $wpdb->prepare( "SELECT id,data,notifyto,posted_data FROM %i WHERE formid=%d AND company_id=%d AND notifyto<>%s", $wpdb->prefix.TZSEM_Tables::BOOKINGS, $formid, $tzsem_slot_company, $this->blocked_by_admin_indicator ) );
            
            // A failed query must not be interpreted as an empty calendar. Otherwise a
            // public client could offer times already occupied by existing bookings.
            if ( ! TZSEM_Public_Slot_Records::valid_query_result( $tzsem_myrows, $wpdb->last_error ?? '' ) ) {
                status_header( 503 );
                header( 'Content-Type: application/json; charset=UTF-8' );
                header( 'Cache-Control: no-store, private' );
                header( 'X-Content-Type-Options: nosniff' );
                echo '[]';
                exit;
            }
            $tmp2 = array();
            $tzsem_local_range_start = $tzsem_range_start;
            $tzsem_local_range_end   = $tzsem_range_end;

            $excluded_tzsemcalendar = ',,'.get_option('tz_sem_schcalcontent_exclude','').','; // fields excluded form multi view calendar

            // Owner decision (#183): a stored row with an unreadable payload is skipped, not fatal. The row is logged and
            // flagged to the admin (Scheduling & Enquiries Manager notice), so the problem stays visible; public booking keeps working.
            $tzsem_unreadable = TZSEM_Public_Slot_Records::unreadable_row_ids( $tzsem_myrows );
            TZSEM_Public_Slot_Records::record_skipped_rows( $formid, $tzsem_unreadable );
            for ($tzsem_i=0; $tzsem_i < count($tzsem_myrows); $tzsem_i++)
            {
                $tzsem_data = TZSEM_Stored_Data::decode_booking($tzsem_myrows[$tzsem_i]->posted_data);
                if ( ! TZSEM_Public_Slot_Records::valid_booking_payload( $tzsem_data ) ) {
                    continue;
                }
                if ( is_array( $tzsem_data['apps'] ) )
                {
                    for($tzsem_k=0; $tzsem_k<count($tzsem_data['apps']); $tzsem_k++) {
                        $tzsem_entry = $tzsem_data['apps'][$tzsem_k];
                        $tzsem_field = isset( $tzsem_entry['field'] ) ? $tzsem_entry['field'] : '';
                        if ( TZSEM_Scheduling_Rules::is_occupied_status(
                                $tzsem_entry['cancelled'] ?? '', isset( $tzsem_data['lock'] )
                            ) &&
                            ( '' === $tzsem_field || '' === $field || $tzsem_field === $field ) &&
                            ( 'mv' !== $tzsem_requested_action || false === strpos( $excluded_tzsemcalendar, ',' . $tzsem_field . ',' ) ) )
                        {
                            if ( ! $this->date_in_range( $tzsem_data["apps"][$tzsem_k]["date"] ?? '', $tzsem_local_range_start, $tzsem_local_range_end ) )
                                continue;

                            $slot = $tzsem_data["apps"][$tzsem_k]["slot"] ?? null;
                            // Stored data may predate the current schema. Never turn
                            // malformed appointment times into zero-hour public slots.
                            if ( ! is_string( $slot ) ||
                                 ! preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9][\/-]([01][0-9]|2[0-3]):[0-5][0-9]$/D', $slot ) ) {
                                continue;
                            }
                            $quantity = TZSEM_Scheduling_Rules::normalize_quantity( $tzsem_entry['quant'] ?? 1 );

                            $availitem = array("d"=>$tzsem_entry['date'] ,"h1"=>intval(substr($slot,0,2)),"m1"=>intval(substr($slot,3,2)),"h2"=>intval(substr($slot,6,2)),"m2"=>intval(substr($slot,9,2)),"serviceindex"=>intval($tzsem_entry['serviceindex'] ?? 0),"quantity"=>$quantity);

                            if ( ! empty( $tzsem_entry['sid'] ) )
                                $availitem["sid"] = intval( $tzsem_entry['sid'] );

                            $tmp2[] = $availitem;

                            if (tzsem_request_text( 'request', 'tz_sem_app_action' ) == 'mv' && $this->check_current_user_access($formid))
                            {
                                $tzsem_data["INFO"] = $this->sanitize($tzsem_myrows[$tzsem_i]->data);
                                $tmp2[count($tmp2)-1]["info"] = wp_kses_post( $this->replace_tags( $this->sanitize($t_content_admin), $tzsem_data, false, $tzsem_k, true ) );  //   $tzsem_myrows[$tzsem_i]->data;
                                $tmp2[count($tmp2)-1]["e"] = esc_html( $this->replace_tags( $this->sanitize($t_title_admin), $tzsem_data, false, $tzsem_k, true ) );  // sanitize_email($tzsem_myrows[$tzsem_i]->notifyto);
                            }
                        }
                    }
                }
            }
            if (tzsem_request_text( 'request', 'tz_sem_app_action' ) == 'mv')
            {
                if (is_admin() && $this->check_current_user_access(intval($formid)))
                    $this->print_tz_sem_calendar_format( $tmp2, $formid, $dataquery, $tzsem_range_start, $tzsem_range_end );
                else 
                    echo esc_html__( 'Authentication required', 'titan-zero-scheduling-enquiries-manager' );
            }
            else {
                $dataoutput = wp_json_encode($tmp2);
                header( 'Content-Type: application/json; charset=UTF-8' );
                header( 'X-Content-Type-Options: nosniff' );
                header( 'Cache-Control: no-store, private' );
                do_action( 'tzsem_cache_store', $formid, $dataquery, $dataoutput );
                echo $dataoutput; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response, never HTML.
                //{type:"all",d:"",h1:8,m1:0,h2:17,m2:0}                
            }
		    exit;
        }

    	if ( isset( $_GET['tz_sem_resources'] ) )
    	{
            if ( 'GET' !== ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ) {
                status_header( 405 );
                header( 'Allow: GET' );
                exit;
            }
            $tzsem_raw_resource = tzsem_request_text( 'get', 'tz_sem_resources' );
            if ( ! is_string( $tzsem_raw_resource ) || strlen( $tzsem_raw_resource ) > 40 ) {
                status_header( 400 );
                exit;
            }
            $tzsem_resource = sanitize_key( $tzsem_raw_resource );
    		if ( 'admin' === $tzsem_resource )
    		{
    			// Admin builder resources must never be served to unauthenticated visitors.
                if ( ! is_user_logged_in() || ! current_user_can( 'tz_sem_access' ) ) {
                    status_header( 403 );
                    header( 'Content-Type: text/plain; charset=UTF-8' );
                    header( 'X-Content-Type-Options: nosniff' );
                    echo 'Forbidden';
                    exit;
                }
                header( 'X-Content-Type-Options: nosniff' );
                require_once dirname( __FILE__ ).'/js/tzsemform-loader-admin.php';
    		}
            else if ( 'validatejs' === $tzsem_resource )
    		{
                // This public script belongs to a real form; reject malformed IDs and
                // arrays before loading per-form validation configuration.
                $tzsem_script_form = tzsem_request_text( 'get', 'cal' );
                $tzsem_script_counter = tzsem_request_text( 'get', 'counter' );
                if ( ! is_scalar( $tzsem_script_form ) || ! ctype_digit( (string) $tzsem_script_form ) ||
                     ! is_scalar( $tzsem_script_counter ) || ! ctype_digit( (string) $tzsem_script_counter ) ||
                     strlen( (string) $tzsem_script_counter ) > 7 ) {
                    status_header( 400 );
                    exit;
                }
                require_once __DIR__ . '/includes/class-tzsem-public-slot-scope.php';
                $tzsem_form_id = absint( $tzsem_script_form );
                if ( $tzsem_form_id < 1 || TZSEM_Public_Slot_Scope::owner_for_form( $tzsem_form_id ) < 1 ) {
                    status_header( 404 );
                    exit;
                }
                header( 'Content-Type: application/javascript; charset=UTF-8' );
                header( 'X-Content-Type-Options: nosniff' );
                $this->print_counter = absint( $tzsem_script_counter );
                $this->item = $tzsem_form_id;                
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- This is a JavaScript response (Content-type application/javascript), not an HTML script tag. The body is built per form: it defines the per-form function names that tzsemform-public.js and the form markup call, and it includes the output of the tzsem_script_after_validation action. Every dynamic value is escaped in getValidateScript() (esc_js, esc_html, intval). Moving it to a static enqueued file would need the per-form values passed another way, so it stays an endpoint for now.
                echo $this->clean_sanitize($this->getValidateScript());
    		}            
    		else if ( 'public' === $tzsem_resource )
    		{
    			header( 'X-Content-Type-Options: nosniff' );
    			require_once dirname( __FILE__ ).'/js/tzsemform-loader-public.php';
    		}
    		else { status_header( 404 ); exit; }
    		exit;
    	}

        // Scheduled reports are sent only by the tz_sem_reports_cron event (run_scheduled_reports). No page load, admin or
        // front end, runs check_reports(), because it writes options and CSV files and can send mail.

        if ($this->get_param($this->prefix.'_captcha') == 'captcha' )
        {
            include_once $this->part_path( 'captcha/captcha.php' );
            exit;
        }
		
        if ( isset( $_REQUEST[ $this->prefix . '_blockmultiple' ] ) &&
             '1' === tzsem_request_text( 'request', $this->prefix . '_blockmultiple' ) && is_admin() )
        {
            // Reject GET and mixed-method CSRF requests before evaluating submitted fields.
            if ( 'POST' !== ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ||
                 ! isset( $_POST[ $this->prefix . '_blockmultiple' ] ) ||
                 '1' !== tzsem_request_text( 'post', $this->prefix . '_blockmultiple' ) ||
                 ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_admin' ) ) {
                $this->nonce_failed();
            }
            $this->block_multiple();
            return;
        }  		

        if ( 'GET' === ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) && isset( $_GET[ $this->prefix . '_csv1' ] ) && is_admin() && $this->check_current_user_access( intval( tzsem_request_text( 'get', 'cal' ) ) ) )
        {
            // The message list export sends the list nonce in anonce (GET form).
            if ( ! wp_verify_nonce( tzsem_request_text( 'get', 'anonce' ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
            $this->export_csv();
            return;
        }

        if ( 'GET' === ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) && isset( $_GET[ $this->prefix . '_csv2' ] ) && is_admin() && $this->check_current_user_access( intval( tzsem_request_text( 'get', 'cal' ) ) ) )
        {
            if ( ! wp_verify_nonce( tzsem_request_text( 'get', 'anonce' ), 'tz_sem_actions_booking' ) ) { $this->nonce_failed(); }
            $this->export_csv_schedule(array());
            return;
        }

        if ( $this->get_param($this->prefix.'_post_options') && is_admin() && $this->check_current_user_access(intval($this->get_param($this->prefix.'_id'))))
        {
            if ( 'POST' !== ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) || ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_admin' ) ) { $this->nonce_failed(); }
            $this->save_options();
            return;
        }

        if (!isset($_SERVER['REQUEST_METHOD']))
            return;

        if ( isset( $_REQUEST['TZSEM_post_edition'] ) && 'POST' !== ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ) {
            wp_die( esc_html__( 'Settings changes require POST.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( 'POST' == sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) && isset( $_POST['TZSEM_post_edition'] ) && current_user_can('tz_sem_access') && is_admin() )
        {
            $this->save_edition();
            return;
        }

    	if ( 'POST' != sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! isset( $_POST[$this->prefix.'_pform_process'] ) )
    	    if ( 'GET' != sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || !isset( $_GET['hdcaptcha_'.$this->prefix.'_post'] ) )
    		    return;

        // The booking form nonce is verified before any posted value is read (item id, captcha, fields).
        // A page cache can serve a form whose nonce has expired; the visitor is asked to reload instead of failing silently.
        if ( 'POST' === tzsem_request_text( 'server', 'REQUEST_METHOD' ) && ( $this->booking_form_nonce || is_admin() ) )
        {
            $tzsem_anonce = tzsem_request_text( 'post', 'anonce' );
            if ( ! wp_verify_nonce( $tzsem_anonce, 'tz_sem_actions_bookingform' ) )
            {
                echo esc_html__( 'This booking form has expired. Please reload the page and submit it again.', 'titan-zero-scheduling-enquiries-manager' );
                exit;
            }
        }

        if ($this->get_param($this->prefix.'_id')) $this->item = intval($this->get_param($this->prefix.'_id'));

        // wp-admin/admin-ajax.php is also reachable by anonymous callers. URL context is not authority.
        $tzsem_admin_submission = is_admin() && get_current_user_id() > 0
            && $this->check_current_user_access( (int) $this->item );

        @session_start();
        $sequence = '';
        if (isset($_GET["ps"])) $sequence = tzsem_request_text( 'get', "ps" ); else if (isset($_POST["tz_sem_pform_psequence"])) $sequence = tzsem_request_text( 'post', "tz_sem_pform_psequence" );
        // Booking CAPTCHA: the answer must match the challenge in the browser's cookie, within the wrong-answer limits.
        require_once __DIR__ . '/includes/class-tzsem-captcha.php';
        $captcha_required = (!$tzsem_admin_submission && $this->get_option('cv_enable_captcha', TZSEM_BOOK_DEFAULT_cv_enable_captcha) != 'false' && function_exists('imagecreatetruecolor'));
        $captcha_id = !empty($_COOKIE['rand_code'.$sequence]) ? sanitize_key(wp_unslash($_COOKIE['rand_code'.$sequence])) : '';
        $captcha_answer = (string) $this->get_param('hdcaptcha_'.$this->prefix.'_post');
        $tzsem_submission_ok = apply_filters( 'tzsem_valid_submission', true );
        if (
               !$tzsem_submission_ok ||
               ( $captcha_required && !TZSEM_Captcha::check_answer($captcha_id, $captcha_answer, TZSEM_Captcha::client_key()) )
           )
        {
            echo 'captchafailed';
            exit;
        }

    	// if this isn't the real post (it was the captcha verification) then echo ok and exit
        if ( 'POST' != sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! isset( $_POST[$this->prefix.'_pform_process'] ) )
    	{
    	    echo 'ok';
            exit;
    	}

        $posted_items = array();
        foreach ($_POST as $tzsem_item => $tzsem_value)
            $posted_items[sanitize_key($tzsem_item)] = $this->sanitize( wp_unslash( $tzsem_value ) );

        if (isset($_GET["blocktimes"]) && $tzsem_admin_submission && current_user_can( 'tz_sem_access' ))
            define('TZSEM_HOUR_BLOCK_TIMES_PROCESS', true);

        // get form info
        //---------------------------
        //require_once(ABSPATH . "wp-admin" . '/includes/file.php');
        $tzsem_form_data = json_decode($this->cleanJSON($this->get_option('form_structure', TZSEM_BOOK_DEFAULT_form_structure)));
        // A damaged or partially saved form configuration must not reach the
        // appointment parser or produce an apparently successful booking.
        if ( ! is_array( $tzsem_form_data ) || ! isset( $tzsem_form_data[0] ) || ! is_array( $tzsem_form_data[0] ) ) {
            echo esc_html__( 'This booking form is not configured correctly. Please ask an administrator to check its fields.', 'titan-zero-scheduling-enquiries-manager' );
            exit;
        }
        // Guided booking confirmation and the service finder field, checked before anything is saved (issue #441).
        // 'pass' and 'ready' continue unchanged; 'confirm' and 'refuse' end the request with the HTML built there.
        require_once __DIR__ . '/includes/class-tzsem-guided-booking-form.php';
        $tzsem_guided = TZSEM_Guided_Booking_Form::gate( $posted_items );
        if ( 'pass' !== $tzsem_guided['status'] && 'ready' !== $tzsem_guided['status'] ) {
            echo $tzsem_guided['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html and esc_attr in TZSEM_Guided_Booking_Form.
            exit;
        }
        $fields = array();

        $apps = $this->extract_appointments($tzsem_form_data[0], $posted_items, $sequence);
        // A form with an appointment picker must not save a customer-only row
        // when the picker did not yield a valid selection. Keep non-booking
        // contact forms working (they intentionally contain no fapp field).
        require_once __DIR__ . '/includes/class-tzsem-booking-submission-guard.php';
        if ( ! TZSEM_Booking_Submission_Guard::selection_allowed( $tzsem_form_data[0], $apps ) ) {
            echo esc_html__( 'Please choose a valid service, date and appointment time before saving.', 'titan-zero-scheduling-enquiries-manager' );
            exit;
        }
        if ($this instanceof TZSEM_Scheduling_Plugin && !$this->calendar_selection_is_valid($apps)) {
            $this->endSubmission();
            return;
        }
        // Only public intake uses request mode; admin and block-time paths retain donor behavior.
        $tzsem_intake_mode = ( ! $tzsem_admin_submission && ! defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS') )
            ? TZSEM_Intake_Mode::get_for_form( (int) $this->item )
            : TZSEM_Intake_Mode::MODE_INSTANT;
        $apps = TZSEM_Intake_Mode::apply_to_appointments($apps, $tzsem_intake_mode);

        $honeypotcheck = sanitize_key(get_option('tz_sem_honeypot',''));
        if ($honeypotcheck != '' && (isset($_POST[$honeypotcheck]) && tzsem_request_text( 'post', $honeypotcheck ) != ''))
    	{
    	    echo esc_html__( 'Blocked by anti-spam rule. Please contact our support service if you this this is an error.', 'titan-zero-scheduling-enquiries-manager' );
            exit;
    	}

        // A public booking whose form has no resolvable company would be stored where no confirmation, reminder or staff
        // view can reach it. Refuse it before the capacity lock and the insert, and say so.
        if ( ! $tzsem_admin_submission && ! defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS') && TZSEM_Scoped_Store::company_id() < 1 ) {
            echo esc_html__( 'This booking could not be saved because the form is not linked to an active business. Please contact us to make the booking.', 'titan-zero-scheduling-enquiries-manager' );
            exit;
        }

        $tzsem_price = $this->extract_total_price ($apps);
        $apptext = $this->get_appointments_text ($apps);
        $excluded_items = array();

        foreach ($tzsem_form_data[0] as $tzsem_item)
            if ($tzsem_item->ftype != 'fapp' && !defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS'))
            {
                if ($tzsem_item->ftype == 'femail' && isset($posted_items[$tzsem_item->name.$sequence]))
                    $posted_items[$tzsem_item->name.$sequence] = sanitize_email($posted_items[$tzsem_item->name.$sequence]);
                $fields[$tzsem_item->name] = $tzsem_item->title;
                if ($tzsem_item->ftype == 'fPhone') // join fields for phone fields
                {
                    $posted_items[$tzsem_item->name.$sequence] = '';
                    for($tzsem_i=0; $tzsem_i<=substr_count($tzsem_item->dformat," "); $tzsem_i++)
                    {
                        $posted_items[$tzsem_item->name.$sequence] .= ($posted_items[$tzsem_item->name.$sequence."_".$tzsem_i]!=''?($tzsem_i==0?'':'-').$posted_items[$tzsem_item->name.$sequence."_".$tzsem_i]:'');
                        unset($posted_items[$tzsem_item->name.$sequence."_".$tzsem_i]);
                    }
                }
            }
            else
            {
                $fields[$tzsem_item->name] = $tzsem_item->title;
                $posted_items[$tzsem_item->name.$sequence] = $apptext;
                $excluded_items[] = $tzsem_item->name;
            }



        // Server-side customer field checks for public bookings. The browser validator is not enough on its own.
        if ( ! $tzsem_admin_submission && ! defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS') ) {
            require_once __DIR__ . '/includes/class-tzsem-customer-field-check.php';
            $tzsem_check_fields = array();
            foreach ($tzsem_form_data[0] as $tzsem_item) {
                // Photo fields are checked by TZSEM_Booking_Uploads below; they have no text value.
                if ($tzsem_item->ftype == 'fapp' || $tzsem_item->ftype == 'ffile') continue;
                $tzsem_check_key = $tzsem_item->name.$sequence;
                $tzsem_check_fields[] = array(
                    'ftype'    => $tzsem_item->ftype,
                    'name'     => (string) $tzsem_item->name,
                    'title'    => (string) $tzsem_item->title,
                    'required' => TZSEM_Customer_Field_Check::is_required($tzsem_item),
                    // Email is read before sanitize_email() so an invalid address is refused, not blanked.
                    'value'    => $tzsem_item->ftype == 'femail'
                        ? tzsem_request_text( 'post', $tzsem_check_key )
                        : (string) ( $posted_items[$tzsem_check_key] ?? '' ),
                );
            }
            $tzsem_check_error = TZSEM_Customer_Field_Check::first_error($tzsem_check_fields);
            if ('' !== $tzsem_check_error) {
                echo esc_html($tzsem_check_error);
                exit;
            }
        }

        // Customer photos (issue #581): checked here, saved privately just before the booking is written.
        $tzsem_upload_pending = array();
        if ( ! defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS') ) {
            require_once __DIR__ . '/includes/class-tzsem-booking-uploads.php';
            $tzsem_uploads = TZSEM_Booking_Uploads::collect(
                $tzsem_form_data[0], $sequence, $_FILES,
                'is_uploaded_file', array( 'TZSEM_Booking_Uploads', 'detect_mime' ),
                (bool) $tzsem_admin_submission
            );
            if ( isset( $tzsem_uploads['error'] ) ) {
                echo esc_html( $tzsem_uploads['error'] );
                exit;
            }
            $tzsem_upload_pending = $tzsem_uploads['pending'];
            foreach ( $tzsem_upload_pending as $tzsem_upload_field => $tzsem_upload_files ) {
                $posted_items[ $tzsem_upload_field . $sequence ] = TZSEM_Booking_Uploads::summary( $tzsem_upload_files );
            }
        }

        // grab posted data
        //---------------------------
        $buffer = __('Appointments','titan-zero-scheduling-enquiries-manager').":\n".$apptext."\n";

        $founddata = false;
        $tzsem_local_params = array();
        // Discount hook: Quotes and Invoicing apply their discounts through this filter. Scheduling & Enquiries Manager has no coupons.
        $tzsem_price = (float) apply_filters( 'tzsem_invoice_amount', (float) $tzsem_price, array( 'formid' => (int) $this->item, 'itemnumber' => 0 ) );
        $tzsem_price = number_format( $tzsem_price, 2, '.', '' );
        $tzsem_local_params["final_price"] = $tzsem_price;
        $tzsem_local_params["final_price_short"] = number_format($tzsem_price,0);
        $tzsem_local_params["request_timestamp"] = $this->format_date(gmdate("Y-m-d", current_time('timestamp'))). " ". (gmdate("H:i:s", current_time('timestamp')));
        $tzsem_local_params["tzsem_intake_mode"] = $tzsem_intake_mode;
        $tzsem_local_params["apps"] = $apps;
        foreach ($apps as $appitem)
        {
           $is_military_t = (!isset($appitem["military"]) || $appitem["military"] == 0 || $appitem["military"] == '');
           $tzsem_local_params["app_service_".$appitem["id"]] = $appitem["service"];
           $tzsem_local_params["app_status_".$appitem["id"]] = $appitem["cancelled"];
           $tzsem_local_params["app_duration_".$appitem["id"]] = $appitem["duration"];
           $tzsem_local_params["app_price_".$appitem["id"]] = $appitem["price"];
           $tzsem_local_params["app_date_".$appitem["id"]] = $this->format_date($appitem["date"]);
           $tzsem_local_params["app_slot_".$appitem["id"]] = $appitem["slot"];
           $slotpieces = explode("/",$appitem["slot"]);
           $tzsem_local_params["app_starttime_".$appitem["id"]] = $this->format12hours(trim(@$slotpieces[0]), $is_military_t);
           $tzsem_local_params["app_endtime_".$appitem["id"]] = $this->format12hours(trim(@$slotpieces[1]), $is_military_t);
           $tzsem_local_params["app_quantity_".$appitem["id"]] = $appitem["quant"];
           $founddata = true;
        }

        $tzsem_local_params["formid"] = $this->item;
        $tzsem_local_params["formname"] = $this->get_option('form_name');
        $tzsem_local_params["referrer"] = $posted_items["refpage".$sequence] ?? '';
        foreach ($posted_items as $tzsem_item => $tzsem_value)
            if (isset($fields[str_replace($sequence,'',$tzsem_item)]))
            {
                if (is_array($tzsem_value))
                {
                    for ($iv=0; $iv<count($tzsem_value); $iv++)
                        $tzsem_value[$iv] = str_replace(TZSEM_BOOK_REP_ARR, "@", $tzsem_value[$iv]);
                }
                else
                    $tzsem_value = str_replace(TZSEM_BOOK_REP_ARR, "@", $tzsem_value);
                if (!in_array(str_replace($sequence,'',$tzsem_item), $excluded_items))
                    $buffer .= ($fields[str_replace($sequence,'',$tzsem_item)]?$fields[str_replace($sequence,'',$tzsem_item)] . ": ":""). (is_array($tzsem_value)?($this->recursive_implode(", ",$tzsem_value)):($tzsem_value)) . "\n\n";
                $tzsem_local_params[str_replace($sequence,'',$tzsem_item)] = $tzsem_value;
                $founddata = true;
            }

        $buffer_A = (defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS')?__('BLOCKED BY ADMIN','titan-zero-scheduling-enquiries-manager')."\n\n":'') . $buffer;

        $_SESSION['rand_code'.$sequence] = '';
        if (!empty($_COOKIE['rand_code'.$sequence])) set_transient( "tzsem-captcha-".sanitize_key($_COOKIE['rand_code'.$sequence]) , '' , 1800 );
        
	    /**
	     * Action called before insert the data into database.
	     * To the function is passed an array with submitted data.
	     */
	    do_action( 'tzsem_process_data_before_insert', $tzsem_local_params );

        if (!$founddata)
        {
            do_action( 'tzsem_process_data_insert_failed', $tzsem_local_params );
            echo esc_html__( 'Empty post! No data received.', 'titan-zero-scheduling-enquiries-manager' );
            exit;
        }

        // Persist the selected customer relationship only for an authenticated
        // administrator with access to this calendar. Public submissions cannot
        // supply a customer ID or impersonate an existing CRM record.
        if ( $tzsem_admin_submission && ! defined( 'TZSEM_HOUR_BLOCK_TIMES_PROCESS' ) ) {
            // Reject malformed customer identifiers rather than absint() coercing
            // arrays, negative numbers or partial text into another customer ID.
            require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';
            $tzsem_customer_raw = $posted_items['tz_sem_customer_id'] ?? '';
            $tzsem_crm_id = '' === $tzsem_customer_raw ? 0 : TZSEM_Admin_Request_Ids::positive( $tzsem_customer_raw );
            if ( null === $tzsem_crm_id ) {
                do_action( 'tzsem_process_data_insert_failed', $tzsem_local_params );
                echo esc_html__( 'Invalid customer selection. Refresh the booking form and choose a customer.', 'titan-zero-scheduling-enquiries-manager' );
                exit;
            }
            // The Add Booking selector is backed by Scheduling & Enquiries Manager's own customer table.
            // Never resolve its numeric IDs against Workspace: the two stores can
            // independently contain a customer with the same integer ID.
            require_once __DIR__ . '/includes/class-tzsem-local-customers.php';
            require_once __DIR__ . '/includes/class-tzsem-scoped-store.php';
            if ( $tzsem_crm_id ) {
                $tzsem_local_customer = TZSEM_Local_Customers::find( $tzsem_crm_id );
                $tzsem_active_company = (int) TZSEM_Scoped_Store::company_id();
                if ( is_array( $tzsem_local_customer ) && $tzsem_active_company > 0 &&
                     (int) ( $tzsem_local_customer['company_id'] ?? 0 ) === $tzsem_active_company &&
                     (int) ( $tzsem_local_customer['id'] ?? 0 ) === $tzsem_crm_id ) {
                    $tzsem_local_params['customer_id'] = $tzsem_crm_id;
                    $tzsem_local_params['customer_source'] = 'scheduling_local';
                } else {
                    // An invalid/foreign customer selection cannot be silently bound.
                    do_action( 'tzsem_process_data_insert_failed', $tzsem_local_params );
                    echo esc_html__( 'The selected customer no longer exists. Refresh the booking form and select a valid customer.', 'titan-zero-scheduling-enquiries-manager' );
                    exit;
                }
            }
        }

        // insert into database
        //---------------------------
        $current_user = wp_get_current_user();
        $tzsem_local_params["username"] = $current_user->user_login;
        $this->add_field_verify($wpdb->prefix.TZSEM_Tables::BOOKINGS, "whoadded");

        $to = $this->get_option('cu_user_email_field', TZSEM_BOOK_DEFAULT_cu_user_email_field);
        $sanitized_email = sanitize_email( ( !empty($posted_items[$to.$sequence]) ? $posted_items[$to.$sequence] : '' ) );
        if (defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS'))
            $sanitized_email = $this->blocked_by_admin_indicator;

        // Explicit connected forms use only the canonical Supercharged writer.
        // This branch precedes local capacity locks, insert and local confirmation hooks.
        require_once __DIR__ . '/includes/class-tzsem-connected-booking.php';
        $tzsem_reviewed_durations = null;
        $tzsem_connected = TZSEM_Connected_Booking::validated_mapping( $wpdb, (int) $this->item, $tzsem_reviewed_durations );
        if ( null !== $tzsem_connected || '' !== tzsem_request_text( 'post', 'tzsem_recovery_token' ) ) {
            if ( $tzsem_upload_pending ) {
                echo esc_html__( 'Connected bookings do not yet support photo attachments. Contact the business to arrange photo delivery; no new booking was submitted.', 'titan-zero-scheduling-enquiries-manager' );
                return;
            }
            // The remote create-only contract cannot represent requests, group
            // bookings, block time or admin status/CRM changes. Fail closed.
            $tzsem_remote = array( 'status' => 'unconfirmed' );
            if ( ! $tzsem_admin_submission && ! defined( 'TZSEM_HOUR_BLOCK_TIMES_PROCESS' ) &&
                 TZSEM_Intake_Mode::MODE_INSTANT === $tzsem_intake_mode ) {
                $tzsem_remote = TZSEM_Connected_Booking::submit(
                    $tzsem_connected, (int) $this->item, (int) TZSEM_Scoped_Store::company_id(),
                    $tzsem_local_params, $sanitized_email, tzsem_request_text( 'post', 'tzsem_recovery_token' ), $tzsem_reviewed_durations
                );
            }
            if ( 'confirmed' === $tzsem_remote['status'] ) {
                echo '<p>' . esc_html__( 'Your booking is confirmed.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo '<p>' . sprintf( /* translators: %s: canonical booking reference */ esc_html__( 'Booking reference: %s', 'titan-zero-scheduling-enquiries-manager' ), esc_html( $tzsem_remote['id'] ) ) . '</p>';
            } elseif ( 'existing' === $tzsem_remote['status'] ) {
                echo esc_html__( 'This request already has a booking record. Contact the business to check its current status.', 'titan-zero-scheduling-enquiries-manager' );
            } else {
                echo esc_html__( 'The connected booking could not be confirmed. Contact the business before submitting a different request. No local booking was created.', 'titan-zero-scheduling-enquiries-manager' );
            }
            return;
        }

        if (!$this->performAdvancedDoubleBookingVerification($tzsem_local_params, $sequence))
        {
            do_action( 'tzsem_process_data_insert_failed', $tzsem_local_params );
            $this->endSubmission();
            return; // in the case it shouldn't break the whole process
        }

        // Multi-location commit check (issue #369, T2). A booking that names no location is unchanged. No server-built
        // snapshot source exists yet, so a booking that names a location is refused (fail closed).
        require_once __DIR__ . '/includes/class-tzsem-multi-location-commit.php';
        $tzsem_location_check = TZSEM_Multi_Location_Commit::revalidate( (int) TZSEM_Scoped_Store::company_id(), $tzsem_local_params, null );
        if ( empty( $tzsem_location_check['ok'] ) ) {
            do_action( 'tzsem_process_data_insert_failed', $tzsem_local_params );
            echo esc_html__( 'This location cannot take the booking at this time. Choose another time or location.', 'titan-zero-scheduling-enquiries-manager' );
            $this->endSubmission();
            return;
        }

        // Photos move into a private staging folder now and become the booking's files once it is saved.
        $tzsem_upload_token = '';
        if ( $tzsem_upload_pending ) {
            $tzsem_staged = TZSEM_Booking_Uploads::stage( $tzsem_upload_pending );
            if ( null === $tzsem_staged ) {
                do_action( 'tzsem_process_data_insert_failed', $tzsem_local_params );
                echo esc_html__( 'Your photos could not be saved, so the booking was not sent. Please try again, or send it without photos.', 'titan-zero-scheduling-enquiries-manager' );
                exit;
            }
            $tzsem_upload_token = $tzsem_staged['token'];
            $tzsem_local_params[ TZSEM_Booking_Uploads::REFS_KEY ] = $tzsem_staged['refs'];
            $tzsem_local_params['tzsem_upload_stage'] = $tzsem_upload_token;
        }

        // Keep initial insert and final booking payload atomic. A failed final
        // write must not leave an incomplete booking visible to future readers.
        require_once __DIR__ . '/includes/class-tzsem-final-booking-write.php';
        require_once __DIR__ . '/includes/class-tzsem-transaction-storage.php';
        require_once __DIR__ . '/includes/class-tzsem-booking-create-transaction.php';
        $tzsem_create_result = TZSEM_Booking_Create_Transaction::create(
            $wpdb,
            (int) TZSEM_Scoped_Store::company_id(),
            array(
                'formid' => $this->item,
                'time' => current_time('mysql'),
                'ipaddr' => ( get_option('tz_sem_storeip', TZSEM_BOOK_DEFAULT_track_IP) ? tzsem_request_text( 'server', 'REMOTE_ADDR' ) : '' ),
                'notifyto' => $sanitized_email,
                'posted_data' => serialize($tzsem_local_params),
                'data' => $buffer_A,
                'whoadded' => (string) $current_user->ID,
            ),
            $tzsem_local_params,
            $tzsem_intake_mode
        );
        // If rollback and connection closure are not acknowledged, the authority lock is retained.
        // Retain the capacity frame too, so a later writer cannot check stale availability before authority.
        if ( ! empty( $tzsem_create_result['authority_unresolved'] ) && $this instanceof TZSEM_Scheduling_Plugin ) {
            $this->retain_capacity_reservation();
        }
        if ( 'failed' === $tzsem_create_result['status'] && '' !== $tzsem_upload_token ) {
            // Only a definitive pre-commit failure permits discarding staged bytes.
            TZSEM_Booking_Uploads::discard( $tzsem_upload_token );
        }
        if ( 'success' !== $tzsem_create_result['status'] ) {
            if ( 'failed' === $tzsem_create_result['status'] ) {
                do_action( 'tzsem_process_data_insert_failed', $tzsem_local_params );
            }
            if ( 'unknown' === $tzsem_create_result['status'] ) {
                echo esc_html__( 'The booking outcome could not be confirmed. Contact the administrator before trying again to avoid a duplicate.', 'titan-zero-scheduling-enquiries-manager' );
            } else {
                echo esc_html__( 'The booking could not be saved. Please contact the administrator if this continues.', 'titan-zero-scheduling-enquiries-manager' );
            }
            return;
        }
        $item_number = (int) $tzsem_create_result['id'];
        $tzsem_local_params = $tzsem_create_result['params'];
        if ( '' !== $tzsem_upload_token ) {
            if ( ! TZSEM_Booking_Uploads::commit( $tzsem_upload_token, $item_number, $tzsem_local_params[ TZSEM_Booking_Uploads::REFS_KEY ] ) ) {
                echo esc_html__( 'A booking record exists, but its photo receipt is incomplete. Contact the business before retrying; do not submit another booking.', 'titan-zero-scheduling-enquiries-manager' );
                return;
            }
        }

        // Optional external links and booking-created events are post-commit effects.
        // Do not emit them for incomplete or mismatched stored bookings.



        // Post-persistence hooks can send notifications or queue remote work;
        // they MUST execute only after the authoritative final write is verified.
        // Call action for data processing
	    //---------------------------------

	    /**
	     * Action called after inserted the data into database.
	     * To the function is passed an array with submitted data.
	     */
        // A legacy callback may temporarily change status before the normalized event at priority 20.
        // Scope the invariant to this booking so a nested submission keeps its own mode.
        $tzsem_submission_form = (int) $this->item;
        $tzsem_request_event = function( $payload ) use ( $item_number, $tzsem_submission_form ) {
            if ( is_array( $payload ) && isset( $payload['booking_id'], $payload['form_id'] ) &&
                 (int) $payload['booking_id'] === (int) $item_number && (int) $payload['form_id'] === $tzsem_submission_form ) {
                return TZSEM_Intake_Mode::request_event_payload( $payload );
            }
            return $payload;
        };
        if ( TZSEM_Intake_Mode::MODE_REQUEST === $tzsem_intake_mode ) {
            add_filter( 'tzsem_booking_created_payload', $tzsem_request_event, PHP_INT_MAX );
        }
        require_once __DIR__ . '/includes/class-tzsem-post-commit-dispatch.php';
        // Notifications and optional integrations are secondary to a committed
        // booking. Do not throw a post-commit callback error back to the visitor:
        // the appointment already exists, and a retry could create a duplicate.
        try {
            TZSEM_Post_Commit_Dispatch::run_booking_created(
                'tzsem_process_data', array( &$tzsem_local_params ), (int) $item_number
            );
        } finally {
            remove_filter( 'tzsem_booking_created_payload', $tzsem_request_event, PHP_INT_MAX );
        }



        $this->ready_to_go_reservation( $item_number, "" );
        $_SESSION[ 'tz_sem_cff_form_data' ] = $item_number;

        if ($tzsem_admin_submission)
            return;

        /**
		 * Filters applied to decide if the website should be redirected to the thank you page after submit the form,
		 * pass a boolean as parameter and returns a boolean
		 */
		$redirect = true;
        $redirect = apply_filters( 'tzsem_redirect', $redirect );

        if ( TZSEM_Intake_Mode::MODE_REQUEST === $tzsem_intake_mode ) {
            // The instant-confirm return page may promise approval. Requests stay on a neutral acknowledgment.
            $acknowledgment = TZSEM_Intake_Mode::acknowledgment();
            if ( $redirect ) {
                wp_die( esc_html( $acknowledgment ), esc_html__( 'Booking request received', 'titan-zero-scheduling-enquiries-manager' ), array( 'response' => 200 ) );
            }
            echo '<p class="tzsem-request-received">' . esc_html( $acknowledgment ) . '</p>';
            return;
        }

        if( $redirect )
        {
            // With no return page of its own (or one that is the home page), the visitor used to land on the home page with
            // no confirmation (#184). Show the confirmation here instead; a custom return page keeps its redirect.
            $tzsem_return_setting = trim( (string) $this->get_option( 'fp_return_page', TZSEM_BOOK_DEFAULT_fp_return_page ) );
            if ( '' === $tzsem_return_setting || untrailingslashit( $tzsem_return_setting ) === untrailingslashit( home_url( '/' ) ) ) {
                $this->render_booking_confirmation( $item_number );
                return;
            }
            // Never emit a raw Location header from an administrator-configurable URL.
            // wp_safe_redirect validates the destination against allowed hosts.
            $tzsem_destination = $this->replace_tags(
                $this->translate_permalink( $this->get_option( 'fp_return_page', TZSEM_BOOK_DEFAULT_fp_return_page ) ),
                $tzsem_local_params,
                true
            );
            wp_safe_redirect( $tzsem_destination, 303, 'Scheduling & Enquiries Manager' );
            exit();
        }
    }


    /**
     * Confirmation shown after a public booking is saved (#184): the booking reference and the booked date and slot, read
     * back from the stored row. Used when the calendar has no return page of its own. A row that cannot be read shows the
     * reference and confirmation text without the slot line.
     */
    private function render_booking_confirmation( $booking_id ) {
        global $wpdb;
        $booking_id = absint( $booking_id );
        $row        = $wpdb->get_row( $wpdb->prepare( 'SELECT posted_data FROM %i WHERE id=%d', $wpdb->prefix . TZSEM_Tables::BOOKINGS, $booking_id ), ARRAY_A );
        $posted     = is_array( $row ) ? @unserialize( (string) $row['posted_data'], array( 'allowed_classes' => false ) ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Stored value may be damaged; a failed read is handled below.
        $slot       = is_array( $posted ) && ! empty( $posted['apps'][0] ) && is_array( $posted['apps'][0] ) ? $posted['apps'][0] : array();
        $date       = isset( $slot['date'] ) && is_string( $slot['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $slot['date'] ) ? $slot['date'] : '';
        $start      = isset( $slot['slot'] ) && is_string( $slot['slot'] ) && preg_match( '/^(\d{2}:\d{2})/', $slot['slot'], $m ) ? $m[1] : '';
        $when       = '' !== $date ? date_i18n( get_option( 'date_format' ), strtotime( $date ) ) . ( '' !== $start ? ' ' . $start : '' ) : '';
        $message    = '<p>' . esc_html__( 'Your booking is confirmed.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        $message   .= '<p>' . sprintf( /* translators: %d: booking reference number */ esc_html__( 'Booking reference: %d', 'titan-zero-scheduling-enquiries-manager' ), $booking_id ) . '</p>';
        if ( '' !== $when ) {
            $message .= '<p>' . sprintf( /* translators: %s: booked date and start time */ esc_html__( 'Date and time: %s', 'titan-zero-scheduling-enquiries-manager' ), esc_html( $when ) ) . '</p>';
        }
        wp_die( wp_kses_post( $message ), esc_html__( 'Booking confirmed', 'titan-zero-scheduling-enquiries-manager' ), array( 'response' => 200 ) );
    }


    public function endSubmission() {
        // Link back to the referring page instead of a javascript: URL.
        $tzsem_back = wp_get_referer();
        if ( ! $tzsem_back ) {
            $tzsem_back = home_url( '/' );
        }
        $tzsem_back = wp_validate_redirect( $tzsem_back, home_url( '/' ) );
        echo esc_html__( 'Selected time is no longer available', 'titan-zero-scheduling-enquiries-manager' ) . ' <a href="' . esc_url( $tzsem_back ) . '">' . esc_html__( 'please go back and select another time', 'titan-zero-scheduling-enquiries-manager' ) . '</a>.';
        exit;
    }


    public function performAdvancedDoubleBookingVerification( $tzsem_local_params, $sequence = "_1", $is_double_check = false ) {
        global $wpdb;

        if ( ! isset( $tzsem_local_params["apps"] ) || ! is_array( $tzsem_local_params["apps"] ) || empty( $tzsem_local_params["apps"] ) ) {
            return false;
        }

        $tzsem_form_data = json_decode( $this->cleanJSON( $this->get_option( 'form_structure', TZSEM_BOOK_DEFAULT_form_structure ) ) );
        $requested = array();
        foreach ( $tzsem_local_params["apps"] as $current_app ) {
            if ( ! isset( $current_app["date"], $current_app["slot"], $current_app["service"] ) ) {
                continue;
            }
            $current_app["quant"] = TZSEM_Scheduling_Rules::normalize_quantity( $current_app["quant"] ?? 1 );
            $requested[] = TZSEM_Scheduling_Rules::with_service_configuration( $current_app, $tzsem_form_data );
        }
        if ( empty( $requested ) || count( $requested ) !== count( $tzsem_local_params["apps"] ) ) {
            return false;
        }

        $capacity_owner = class_exists( 'TZSEM_Scoped_Store' )
            ? (int) TZSEM_Scoped_Store::company_for_form( (int) $this->item ) : 0;
        if ( $capacity_owner < 1 ) { return false; }
        // Read the complete occupancy history. A bounded last-2000 query can
        // falsely advertise a fully occupied older slot as available; failed
        // database reads must also fail closed rather than mean zero bookings.
        require_once __DIR__ . '/includes/class-tzsem-booking-capacity-reader.php';
        $latestitems = TZSEM_Booking_Capacity_Reader::all_for_calendar( (int) $this->item, $capacity_owner );
        if ( null === $latestitems ) { return false; }

        $stored = array();
        foreach ( $latestitems as $tzsem_item ) {
            if ( $is_double_check && $tzsem_item->id == $is_double_check ) {
                continue;
            }
            $latestdata = TZSEM_Stored_Data::decode_booking($tzsem_item->posted_data);
            if ( ! isset( $latestdata["apps"] ) || ! is_array( $latestdata["apps"] ) ) {
                continue;
            }
            $has_lock = isset( $latestdata["lock"] );
            foreach ( $latestdata["apps"] as $tzsem_app ) {
                $status = isset( $tzsem_app["cancelled"] ) ? $tzsem_app["cancelled"] : '';
                if ( ! TZSEM_Scheduling_Rules::is_occupied_status( $status, $has_lock ) ||
                     ! isset( $tzsem_app["date"], $tzsem_app["slot"], $tzsem_app["service"] ) ) {
                    continue;
                }
                $tzsem_app["quant"] = TZSEM_Scheduling_Rules::normalize_quantity( $tzsem_app["quant"] ?? 1 );
                $stored[] = TZSEM_Scheduling_Rules::with_service_configuration( $tzsem_app, $tzsem_form_data );
            }
        }

        foreach ( $requested as $index => $candidate ) {
            $other_requested = $requested;
            unset( $other_requested[$index] );
            if ( TZSEM_Scheduling_Rules::capacity_exceeded( $candidate, $stored, array_values( $other_requested ) ) ) {
                if ( $is_double_check ) {
                    $wpdb->query( $wpdb->prepare(
                        'DELETE FROM %i WHERE id=%d AND formid=%d AND company_id=%d',
                        $wpdb->prefix . TZSEM_Tables::BOOKINGS, (int) $is_double_check, (int) $this->item, $capacity_owner
                    ) );
                }
                return false;
            }
        }

        return true;
    }

public function replace_tags ( $tzsem_message, $tzsem_local_params, $urlencode = false, $slotindex = '', $strongs = false ) {
        if ($slotindex !== '' && isset($tzsem_local_params["apps"][$slotindex]))
        {
            $slotindex++;
            $tzsem_local_params["app_service"] = $tzsem_local_params["app_service_".$slotindex];
            $tzsem_local_params["app_status"] = $tzsem_local_params["app_status_".$slotindex];
            $tzsem_local_params["app_duration"] = $tzsem_local_params["app_duration_".$slotindex];
            $tzsem_local_params["app_date"] = $tzsem_local_params["app_date_".$slotindex];
            $tzsem_local_params["app_slot"] = $tzsem_local_params["app_slot_".$slotindex];
            $tzsem_local_params["app_starttime"] = $tzsem_local_params["app_starttime_".$slotindex];
            $tzsem_local_params["app_endtime"] = $tzsem_local_params["app_endtime_".$slotindex];
            $tzsem_local_params["app_quantity"] = $tzsem_local_params["app_quantity_".$slotindex];
        }

        foreach ($tzsem_local_params as $tzsem_item => $tzsem_value)
        {
            if ($urlencode)
                $tzsem_value = rawurlencode( (is_array($tzsem_value)?'':$tzsem_value) );
            $tzsem_value = (is_array($tzsem_value)?($this->recursive_implode(", ",$tzsem_value)):($tzsem_value));
            if ($strongs) $tzsem_value = esc_html($tzsem_value);
            $tzsem_message = @str_replace('<'.'%'.$tzsem_item.'%'.'>', $tzsem_value, $tzsem_message);
            $tzsem_message = @str_replace('%'.$tzsem_item.'%', $tzsem_value, $tzsem_message);
        }

        for ($tzsem_i=0;$tzsem_i<500;$tzsem_i++)
        {
            $tzsem_message = str_replace('<'.'%fieldname'.$tzsem_i.'%'.'>',"",$tzsem_message);
            $tzsem_message = str_replace('%fieldname'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('<'.'%fieldname'.$tzsem_i.'_block%'.'>',"",$tzsem_message);
            $tzsem_message = str_replace('%fieldname'.$tzsem_i.'_endblock%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_date_'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_slot_'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_starttime_'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_endtime_'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_service_'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_status_'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_duration_'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_price_'.$tzsem_i.'%',"",$tzsem_message);
            $tzsem_message = str_replace('%app_quantity_'.$tzsem_i.'%',"",$tzsem_message);
        }

        // Remove empty blocks
	    while( preg_match( "/%\s*(.+)_block\s*%/", $tzsem_message, $matches ) )
	    {
	    	if( empty( $tzsem_local_params[ ''.$matches[ 1 ] ] ) )
	    	{
	    		$from = strpos( $tzsem_message, $matches[ 0 ] );
	    		if( preg_match( "/%\s*(".$matches[ 1 ].")_endblock\s*%/", $tzsem_message, $matches_end ) )
	    		{
	    			$lenght = strpos( $tzsem_message, $matches_end[ 0 ] ) + strlen( $matches_end[ 0 ] ) - $from;
	    		}
	    		else
	    		{
	    			$lenght = strlen( $matches[ 0 ] );
	    		}
	    		$tzsem_message = substr_replace( $tzsem_message, '', $from, $lenght );
	    	}
	    	else
	    	{
	    		$tzsem_message = preg_replace( array( "/%\s*".$matches[ 1 ]."_block\s*%/", "/%\s*".$matches[ 1 ]."_endblock\s*%/"), "", $tzsem_message );
	    	}
	    }

        $tzsem_message = str_replace('<'.'%email'.'%'.'>',"",$tzsem_message);
        $tzsem_message = str_replace('%email'.'%',"",$tzsem_message);
        $tzsem_message = str_replace('%username'.'%',"",$tzsem_message);
        return $tzsem_message;
    }


    public function extract_appointments( $tzsem_local_form, $tzsem_data, $sequence ) {
        $apps = array();
        $subid = 0;
        if ((is_admin() && get_current_user_id() > 0 && $this->check_current_user_access( (int) $this->item )) || defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS'))
		{
            // The admin status choice is only read when the booking form nonce is valid.
            $tzsem_anonce    = tzsem_request_text( 'post', "anonce" );
            $tzsem_anonce_ok = wp_verify_nonce( $tzsem_anonce, 'tz_sem_actions_bookingform' ) || wp_verify_nonce( $tzsem_anonce, 'tz_sem_actions_admin' );
            if ($tzsem_anonce_ok && is_admin() && isset($_POST["statusbox"]))
                $status = tzsem_request_text( 'post', "statusbox" );
            else
			    $status = $this->get_option('defaultpaidstatus', '');
		}
        else
            $status = $this->get_option('defaultstatus', '');
        if (defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS')) $status = '';
        foreach($tzsem_local_form as $field)
            if ($field->ftype == 'fapp' && @$tzsem_data[$field->name.$sequence] != '')
            {
                $apps_text = explode(';',$tzsem_data[$field->name.$sequence]);
                $fieldtotalcost = 0;
                $fieldpostedcost = floatval(@$tzsem_data["tcost".$field->name.$sequence]);
                foreach($apps_text as $app_item_text)
                {
                    $item_split = explode(' ',$app_item_text);  
                    if (!isset($item_split[2])) {
                            continue; 
                    }                    
                    $item_split[2] = intval($item_split[2]);
                    if (!isset($field->services[ $item_split[2] ])) {
                        continue;
                    }
                    $quant = TZSEM_Scheduling_Rules::normalize_quantity(
                        $item_split[3] ?? 1,
                        intval($field->services[ $item_split[2] ]->capacity)
                    );
                    $subid++;
                    $fieldtotalcost += (floatval($field->services[ $item_split[2] ]->price) * $quant);
                    $sdate = strtotime($item_split[0]);
                    if ($sdate > 0)
                        $apps[] = array (
                                         'id' => $subid,
                                         'cancelled' => $status,
                                         'serviceindex' => $item_split[2],
                                         'service' => $field->services[ $item_split[2] ]->name,
                                         'duration' => $field->services[ $item_split[2] ]->duration,
                                         'price' => floatval($field->services[ $item_split[2] ]->price) * $quant,
                                         'date' =>  gmdate("Y-m-d", $sdate),
                                         'slot' => sanitize_text_field($item_split[1]),
                                         'military' => (!empty($field->militaryTime) ? $field->militaryTime : 0),
                                         'field' => $field->name,
                                         'quant' => $quant,
                                         'sid' => (isset($field->services[ $item_split[2] ]->idx)?$field->services[ $item_split[2] ]->idx:'')  // service ID
                                         );
                }
                //if ($fieldtotalcost < $fieldpostedcost)      // this is to support javascript price calculations
                //    $apps[count($apps)-1]["price"] = $fieldpostedcost;
            }
        return $apps;
    }


    function extract_total_price( $apps ) {
        $tzsem_price = 0;
        foreach( $apps as $tzsem_app )
            $tzsem_price += floatval( $tzsem_app["price"] );
        return number_format( $tzsem_price, 2, '.', '' );
    }

    function get_appointments_text( $apps ) {
        $tzsem_option = $this->get_option('display_emails_endtime', '');
        $text = '';
        foreach($apps as $tzsem_app)
        {
            $slot = str_replace("/","-",$tzsem_app["slot"]);
            if (!isset($tzsem_app["military"]) || $tzsem_app["military"] == 0 || $tzsem_app["military"] == '')
            {
                $times = explode("-",$slot);
                $times[0] = explode(":",$times[0]);
                $times[1] = explode(":",$times[1]);
                if ($tzsem_option != '')
                    $slot = ($times[0][0]>12?$times[0][0]-12:$times[0][0]).":".$times[0][1].' '.($times[0][0]>=12?'PM':'AM');
                else
                    $slot = ($times[0][0]>12?$times[0][0]-12:$times[0][0]).":".$times[0][1].' '.($times[0][0]>=12?'PM':'AM') ." - ".
                            ($times[1][0]>12?$times[1][0]-12:$times[1][0]).":".$times[1][1].' '.($times[1][0]>=12?'PM':'AM');

            }
            $text .= " - ".$this->format_date($tzsem_app["date"])." ".$slot.(isset($tzsem_app["quant"]) && $tzsem_app["quant"]>1?' ('.$tzsem_app["quant"].')':'')." (".$tzsem_app["service"].")\n";
        }
        return $text;
    }


    function format12hours( $time, $is_non_military ) {
        if ($is_non_military)
        {
            $times = explode(":",$time);
            $time = ($times[0]>12?$times[0]-12:$times[0]).":".$times[1].' '.($times[0]>=12?'PM':'AM');
        }
        return $time;
    }


    function format_date( $tzsem_date ) {
        $format = $this->get_option( 'date_format', 'mm/dd/yy' );
        if (!$format) $format = 'mm/dd/yy';
        $format = str_replace( 'mm', 'm', $format );
        $format = str_replace( 'dd', 'd', $format );
        $format = str_replace( 'yy', 'Y', $format );
        $format = str_replace( 'DD', 'K', $format );
        $format = str_replace( 'MM', 'Q', $format );

        $dconv = gmdate( $format, strtotime($tzsem_date) );

        $dconv = str_replace( 'K', ucfirst ( tzsem_translate_legacy_value( gmdate( 'l', strtotime( $tzsem_date ) ) ) ), $dconv );
        $dconv = str_replace( 'Q', ucfirst ( tzsem_translate_legacy_value( gmdate( 'F', strtotime( $tzsem_date ) ) ) ), $dconv );

        return $dconv;
    }

    function ready_to_go_reservation( $itemnumber, $payer_email = "", $resendonly = false ) {

        global $wpdb;

        // A resend is an admin action. The public booking path also calls this without $resendonly.
        if ( $resendonly && ! current_user_can( 'tz_sem_access' ) ) { return false; }

        // Never load customer details for a booking outside the active business.
        // Resend requests are privileged, but must also remain tenant-scoped.
        require_once __DIR__ . '/includes/class-tzsem-confirmation-lookup.php';
        $tzsem_confirm_row = TZSEM_Confirmation_Lookup::booking(
            $wpdb, (int) $itemnumber, (int) TZSEM_Scoped_Store::company_id()
        );
        if ( null === $tzsem_confirm_row ) { return false; }
        $tzsem_myrows = array( $tzsem_confirm_row );
        $tzsem_local_params = TZSEM_Stored_Data::decode_booking($tzsem_myrows[0]->posted_data);
        if (null === $tzsem_local_params || !isset($tzsem_myrows[0]->formid)) { return false; }
        if (!isset($tzsem_local_params['apps'])) { $tzsem_local_params['apps']=array(); }
        $tzsem_pending_request = TZSEM_Intake_Mode::is_pending_request( $tzsem_local_params );
        $tzsem_settled_request = TZSEM_Intake_Mode::settled_request_summary( $tzsem_local_params );
        // The form must belong to the booking's company. Company 0 or a mismatch returns no form.
        $tzsem_booking_company = isset( $tzsem_myrows[0]->company_id ) ? (int) $tzsem_myrows[0]->company_id : 0;
        $tzsem_form_row        = TZSEM_Form_Access::row_for_company( $tzsem_myrows[0]->formid, $tzsem_booking_company );
        $mycalendarrows     = $tzsem_form_row ? array( $tzsem_form_row ) : array(); 
        if (!is_array($mycalendarrows) || !isset($mycalendarrows[0]) || !empty($wpdb->last_error)) { return false; }

        $this->item = intval($tzsem_myrows[0]->formid);

        $buffer_A = $tzsem_myrows[0]->data;
        $buffer = $buffer_A;

        if ('true' == $this->get_option('fp_inc_additional_info', TZSEM_BOOK_DEFAULT_fp_inc_additional_info))
        {
            $buffer .="ADDITIONAL INFORMATION\n"
                  ."*********************************\n";

            $basic_data = "IP: ".$tzsem_myrows[0]->ipaddr."\n"
              ."Server Time:  ".gmdate("Y-m-d H:i:s", current_time('timestamp'))."\n";

		    /**
		     *	Includes additional information to the email's message,
		     *  are passed two parameters: the basic information, and the IP address
		     */
		    $basic_data = apply_filters( 'tzsem_additional_information',  $basic_data, $tzsem_myrows[0]->ipaddr );
		    $tzsem_local_params["additional"] = $basic_data;
            $tzsem_local_params["server_time"] = gmdate("Y-m-d H:i:s", current_time('timestamp'));
		    $buffer .= $basic_data;
        }

        // 1- Send email
        //---------------------------
        $attachments = array();

        $tzsem_message = str_replace('<'.'%', '%', tzsem_translate_legacy_value($this->get_option('fp_message', TZSEM_BOOK_DEFAULT_fp_message)));
        $tzsem_message = str_replace('%'.'>', '%', $tzsem_message);
        $subject = str_replace('<'.'%', '%', tzsem_translate_legacy_value($this->get_option('fp_subject', TZSEM_BOOK_DEFAULT_fp_subject)));
        $subject = str_replace('%'.'>', '%', $subject);

        if ('html' == $this->get_option('fp_emailformat', TZSEM_BOOK_DEFAULT_email_format))
            $tzsem_message = str_replace('%INFO%',str_replace("\n","<br />",esc_html($buffer)),$tzsem_message);
        else
            $tzsem_message = str_replace('%INFO%',$buffer,$tzsem_message);

        /**
		 *	Attach or modify attached files,
		 *  Example for adding ical or PDF attachments
		 */
		$attachments = apply_filters( 'tzsem_email_attachments',  $attachments, $tzsem_local_params, $this->item);

        $tzsem_local_params["apps"] = $this->get_appointments_text($tzsem_local_params["apps"]);
        foreach ($tzsem_local_params as $tzsem_item => $tzsem_value)
        {
            $tzsem_message = str_replace('%'.$tzsem_item.'%',(is_array($tzsem_value)?($this->recursive_implode(", ",$tzsem_value)):($tzsem_value)),$tzsem_message);
            $subject = str_replace('%'.$tzsem_item.'%',(is_array($tzsem_value)?($this->recursive_implode(", ",$tzsem_value)):($tzsem_value)),$subject);
            // Visitor-posted "_link" values are never used as attachment paths. Only server-generated files
            // supplied through the tzsem_email_attachments filter (for example the iCal invitations) are attached.
        }

        $tzsem_message = str_replace('%itemnumber%',$itemnumber,$tzsem_message);
        $subject = str_replace('%itemnumber%',$itemnumber,$subject);

        $from = $this->get_option('fp_from_email', (defined('TZSEM_BOOK_DEFAULT_fp_from_email')?TZSEM_BOOK_DEFAULT_fp_from_email:''));
        $from_name = $this->get_option('fp_from_name', '');
        $to = explode(",",$this->get_option('fp_destination_emails', (defined('TZSEM_BOOK_DEFAULT_fp_destination_emails')?TZSEM_BOOK_DEFAULT_fp_destination_emails:'')));
        
        
        $is_html_admin = ('html' == $this->get_option('fp_emailformat', (defined('TZSEM_BOOK_DEFAULT_email_format')?TZSEM_BOOK_DEFAULT_email_format:'text')));
        $html_filter = function() { return 'text/html'; };
        if ( $is_html_admin ) { add_filter( 'wp_mail_content_type', $html_filter ); }

        $replyto = sanitize_email($tzsem_myrows[0]->notifyto);

        if ($this->get_option('fp_emailtomethod', "fixed") == 'customer')
        {
            $text_addr = $tzsem_local_params[$this->get_option('fp_destination_emails_field', "fixed")];
            if (is_array($text_addr))
                $text_addr = implode(", ",$text_addr);
            $pattern = '/[a-zA-Z0-9_\.\+-]+@[A-Za-z0-9_-]+\.([A-Za-z0-9_-][A-Za-z0-9_]+)/'; //regex for pattern of e-mail address
            preg_match_all($pattern, $text_addr, $matches);
            // Visitor-typed addresses: keep only valid ones, capped at 5. They are added to the admin list, never substituted for it.
            $tzsem_visitor_to = array_slice( array_values( array_filter( $matches[0], 'is_email' ) ), 0, 5 );
            if (count($tzsem_visitor_to) > 0)
                $to = array_merge( $to, $tzsem_visitor_to );
        }
        $to = array_unique ( array_map( 'trim', $to ) );

        $tzsem_message = $this->replace_tags($tzsem_message, $tzsem_local_params, false, '', $is_html_admin);
        $subject = $this->replace_tags($subject, $tzsem_local_params);


        // if is_admin and not required emails end function here
        // The admin "send notification e-mails" choice only counts when the booking form nonce is valid.
        $tzsem_anonce    = tzsem_request_text( 'post', "anonce" );
        $tzsem_anonce_ok = wp_verify_nonce( $tzsem_anonce, 'tz_sem_actions_bookingform' ) || wp_verify_nonce( $tzsem_anonce, 'tz_sem_actions_admin' );
        $tzsem_send_now  = $tzsem_anonce_ok && isset($_POST["sendemails_admin"]);
        if (is_admin() && get_current_user_id() > 0 && $this->check_current_user_access( (int) $this->item ) && !$tzsem_send_now && !$resendonly)
            return;

        foreach ($to as $tzsem_item)
            if (trim($tzsem_item) != '')
            {
                $headers = array();
                $headers[] = "From: " . $from;
                if ($replyto!='')
                    $headers[] = "Reply-To: " . $replyto;
                $headers[] = "X-Mailer: PHP/" . phpversion();

                //wp_mail(trim($tzsem_item), $subject, $tzsem_message,
                //    "From: ".$from_1."\r\n".
                //    ($replyto!=''?"Reply-To: ".$replyto."\r\n":'').
                //    $content_type.
                //    "X-Mailer: PHP/" . phpversion(), $attachments);                   

                wp_mail(trim($tzsem_item), $subject, $tzsem_message, $headers, $attachments);
            }

        if ( $is_html_admin ) { remove_filter( 'wp_mail_content_type', $html_filter ); }
        
        // A front-end booking does not call check_reports(). The tz_sem_reports_cron event sends these reports on their schedule.

        // 2- Send copy to user
        //---------------------------
        $destination_to = sanitize_email($tzsem_myrows[0]->notifyto);
        if (($destination_to != '' || $payer_email != '') && 'true' == $this->get_option('cu_enable_copy_to_user', TZSEM_BOOK_DEFAULT_cu_enable_copy_to_user))
        {
            $tzsem_message = str_replace('<'.'%', '%', tzsem_translate_legacy_value($this->get_option('cu_message', TZSEM_BOOK_DEFAULT_cu_message)));
            $tzsem_message = str_replace('%'.'>', '%', $tzsem_message);

            $subject = str_replace('<'.'%', '%', tzsem_translate_legacy_value($this->get_option('cu_subject', TZSEM_BOOK_DEFAULT_cu_subject)));
            $subject = str_replace('%'.'>', '%', $subject);
            if ('html' == $this->get_option('cu_emailformat', TZSEM_BOOK_DEFAULT_email_format))
                $tzsem_message = str_replace('%INFO%',str_replace("\n","<br />",esc_html($buffer_A)).'</pre>',$tzsem_message);
            else
                $tzsem_message = str_replace('%INFO%',$buffer_A,$tzsem_message);

            $tzsem_message = str_replace('%itemnumber%',$itemnumber,$tzsem_message);
            $subject = str_replace('%itemnumber%',$itemnumber,$subject);

            $tzsem_message = $this->replace_tags($tzsem_message, $tzsem_local_params, false, '', 'html' === $this->get_option('cu_emailformat', TZSEM_BOOK_DEFAULT_email_format));
            $subject = $this->replace_tags($subject, $tzsem_local_params);

            // Do not reuse instant-confirm copy or calendar invitations for a pending request.
            $customer_attachments = $attachments;
            if ( $tzsem_pending_request ) {
                $subject = __( 'Booking request received', 'titan-zero-scheduling-enquiries-manager' );
                $tzsem_message = TZSEM_Intake_Mode::acknowledgment() . "\n\n"
                    . __( 'Request reference:', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . (int) $itemnumber . "\n\n" . $buffer_A;
                if ( 'html' === $this->get_option('cu_emailformat', TZSEM_BOOK_DEFAULT_email_format) ) {
                    $tzsem_message = nl2br( esc_html( $tzsem_message ) );
                }
                $customer_attachments = array();
            } elseif ( null !== $tzsem_settled_request ) {
                $subject = __( 'Booking request status update', 'titan-zero-scheduling-enquiries-manager' );
                $tzsem_message = __( 'Current appointment statuses:', 'titan-zero-scheduling-enquiries-manager' ) . "\n"
                    . $tzsem_settled_request . "\n\n"
                    . __( 'Request reference:', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . (int) $itemnumber;
                if ( 'html' === $this->get_option('cu_emailformat', TZSEM_BOOK_DEFAULT_email_format) ) {
                    $tzsem_message = nl2br( esc_html( $tzsem_message ) );
                }
                $customer_attachments = array();
            }

            if (!strpos($from,">"))
                $from = '"'.($from_name!=''?$from_name:$from).'" <'.$from.'>';            
                        
            $is_html_cu = ('html' == $this->get_option('cu_emailformat', TZSEM_BOOK_DEFAULT_email_format));
            if ( $is_html_cu ) { add_filter( 'wp_mail_content_type', $html_filter ); }
            
            $headers_cu = array();
            $headers_cu[] = "From: " . $from;
            $headers_cu[] = "X-Mailer: PHP/" . phpversion();

            if ($destination_to != '') {
                // Customer-only boundary: management links must never reach admin or payer copies.
                $customer_message = apply_filters('tzsem_customer_copy_message', $tzsem_message, $tzsem_myrows[0], $headers_cu, $this);
                wp_mail($destination_to, $subject, $customer_message, $headers_cu, $customer_attachments);
            }
            if ($destination_to != $payer_email && $payer_email != '')
                wp_mail(trim($payer_email), $subject, $tzsem_message, $headers_cu, $customer_attachments);
                
            if ( $is_html_cu ) { remove_filter( 'wp_mail_content_type', $html_filter ); }            
        }
        
        // Remove generated .ics invitations, but only those inside this plugin's upload folder.
        $tzsem_upload_dir = wp_upload_dir();
        $tzsem_ics_base   = realpath( trailingslashit( $tzsem_upload_dir['basedir'] ) . 'titan-zero-scheduling-enquiries-manager' );
        foreach ($attachments as $tzsem_item)
        {
            if ( false === $tzsem_ics_base || ! is_string( $tzsem_item ) || 'ics' !== strtolower( pathinfo( $tzsem_item, PATHINFO_EXTENSION ) ) )
                continue;
            $tzsem_real_item = realpath( $tzsem_item );
            if ( false !== $tzsem_real_item && 0 === strpos( $tzsem_real_item, trailingslashit( $tzsem_ics_base ) ) )
                wp_delete_file( $tzsem_real_item );
        }

    }


    function recursive_implode( $glue, array $array, $include_keys = false, $trim_all = true ) {
    	$glued_string = '';

    	// Recursively iterates array and adds key/value to glued string
    	array_walk_recursive($array, function($tzsem_value, $tzsem_key) use ($glue, $include_keys, &$glued_string)
    	{
    		$include_keys and $glued_string .= $tzsem_key.$glue;
    		$glued_string .= $tzsem_value.$glue;
    	});

    	// Removes last $glue from string
    	strlen($glue) > 0 and $glued_string = substr($glued_string, 0, -strlen($glue));

    	// Trim ALL whitespace
    	// $trim_all and $glued_string = preg_replace("/(\s)/ixsm", '', $glued_string);

    	return (string) $glued_string;
    }


    function available_templates() {
        if ( ! empty( $this->TZSEM_CFPP_global_templates ) ) {
            return $this->TZSEM_CFPP_global_templates;
        }

        // Distribution-safe JSON descriptors replace the legacy INI files.
        // Keep the template prefixes and filenames unchanged for saved bookings.
        $this->TZSEM_CFPP_global_templates = array();
        $templates_path = plugin_dir_path( __FILE__ ) . 'templates';
        if ( ! is_dir( $templates_path ) ) {
            return $this->TZSEM_CFPP_global_templates;
        }

        foreach ( glob( $templates_path . '/*/config.json' ) ?: array() as $descriptor ) {
            $folder = basename( dirname( $descriptor ) );
            if ( ! preg_match( '/^[0-9]{2}$/', $folder ) ) {
                continue;
            }
            $data = json_decode( file_get_contents( $descriptor ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static bundled JSON descriptor, not a remote resource.
            if ( ! is_array( $data ) ) {
                continue;
            }
            $required = array( 'prefix', 'file', 'title', 'thumbnail', 'description' );
            if ( array_diff( $required, array_keys( $data ) ) ) {
                continue;
            }
            if ( ! preg_match( '/^[a-zA-Z0-9_]+$/', (string) $data['prefix'] ) ) {
                continue;
            }
            foreach ( array( 'file', 'thumbnail' ) as $asset ) {
                $filename = (string) $data[ $asset ];
                if ( '' === $filename || basename( $filename ) !== $filename || ! file_exists( dirname( $descriptor ) . '/' . $filename ) ) {
                    continue 2;
                }
                $data[ $asset ] = plugins_url( 'templates/' . $folder . '/' . $filename, __FILE__ );
            }
            $this->TZSEM_CFPP_global_templates[ $data['prefix'] ] = $data;
        }
        return $this->TZSEM_CFPP_global_templates;
    }

    function block_multiple()
    {
        global $wpdb;
        // The write method is also used directly: never rely exclusively on the dispatcher.
        if ( 'POST' !== ( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ||
             ! isset( $_POST[ $this->prefix . '_blockmultiple' ] ) ||
             '1' !== tzsem_request_text( 'post', $this->prefix . '_blockmultiple' ) ||
             ! wp_verify_nonce( tzsem_request_text( 'post', 'anonce' ), 'tz_sem_actions_admin' ) ) {
            $this->nonce_failed();
        }
        require_once __DIR__ . '/includes/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce( 200, 262144 );
        // Same capability as the calendar and bookings screens (edit_pages). Checked before any row is written.
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        // Reject malformed selections before any booking rows are written. Never treat 0 as "all calendars".
        // Non-string bdate input is kept as an array so the is_string() check below rejects it, as before.
        if ( isset( $_POST['bdate'] ) && is_string( $_POST['bdate'] ) ) {
            $raw_dates = sanitize_text_field( wp_unslash( $_POST['bdate'] ) );
        } else {
            $raw_dates = isset( $_POST['bdate'] ) ? array() : '';
        }
        if ( isset( $_POST['selectedcalendar'] ) && is_array( $_POST['selectedcalendar'] ) ) {
            $raw_calendars = array_map( 'sanitize_text_field', wp_unslash( $_POST['selectedcalendar'] ) );
        } elseif ( isset( $_POST['selectedcalendar'] ) && is_string( $_POST['selectedcalendar'] ) ) {
            $raw_calendars = sanitize_text_field( wp_unslash( $_POST['selectedcalendar'] ) );
        } else {
            $raw_calendars = array();
        }
        if ( ! is_string( $raw_dates ) || strlen( $raw_dates ) > 4096 || ! is_array( $raw_calendars ) || count( $raw_calendars ) > 100 || empty( $raw_calendars ) ) {
            wp_die( esc_html__( 'Invalid blocked-time selection.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        $rawfromfield = array_map( 'trim', explode( ',', sanitize_text_field( $raw_dates ) ) );
        if ( count( $rawfromfield ) > 100 || in_array( '', $rawfromfield, true ) ) {
            wp_die( esc_html__( 'Invalid blocked-time dates.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        // Validate each date exactly once. strtotime() silently normalizes invalid days.
        foreach ( $rawfromfield as $raw_date ) {
            $tzsem_valid_date = false;
            if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $raw_date, $tzsem_parts ) ) {
                $tzsem_valid_date = checkdate( (int) $tzsem_parts[2], (int) $tzsem_parts[3], (int) $tzsem_parts[1] );
            } elseif ( preg_match( '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})$/D', $raw_date, $tzsem_parts ) ) {
                // Match the configured legacy date order, rather than guessing.
                $tzsem_date_order = $this->get_option( 'date_format', 'mm/dd/yy' );
                $tzsem_month = 'dd/mm/yy' === $tzsem_date_order ? (int) $tzsem_parts[2] : (int) $tzsem_parts[1];
                $tzsem_day   = 'dd/mm/yy' === $tzsem_date_order ? (int) $tzsem_parts[1] : (int) $tzsem_parts[2];
                $tzsem_valid_date = checkdate( $tzsem_month, $tzsem_day, (int) $tzsem_parts[3] );
            }
            if ( ! $tzsem_valid_date ) {
                wp_die( esc_html__( 'Invalid blocked-time date.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
        }
        $calendars = array();
        foreach ( $raw_calendars as $raw_calendar ) {
            if ( ! is_scalar( $raw_calendar ) || ! ctype_digit( (string) $raw_calendar ) || absint( $raw_calendar ) < 1 ) {
                wp_die( esc_html__( 'Invalid calendar.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
            $calendar = absint( $raw_calendar );
            if ( ! $this->check_current_user_access( $calendar ) ) {
                wp_die( esc_html__( 'Calendar access denied.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            $calendars[] = $calendar;
        }
        $calendars = array_unique( $calendars );
        require_once __DIR__ . '/includes/class-tzsem-connected-booking.php';
        // Remote availability is owned by Supercharged. Reject the whole bulk
        // selection before the first local blocked-time write.
        foreach ( $calendars as $calendar ) {
            if ( ! TZSEM_Connected_Booking::local_write_allowed( $calendar ) ) {
                wp_die( esc_html__( 'Manage connected calendar availability in Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 409 ) );
            }
        }
        $company_id = class_exists( 'TZSEM_Scoped_Store' ) ? absint( TZSEM_Scoped_Store::company_id() ) : 0;
        if ( $company_id < 1 ) {
            wp_die( esc_html__( 'Company context required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        $tzsem_block_clock = array();
        foreach ( array( 'h1' => 23, 'h2' => 23, 'm1' => 59, 'm2' => 59 ) as $part => $max ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- strict digit-only check on the next line; sanitize_text_field() would trim whitespace and change which values pass.
            $value = isset( $_POST[ $part ] ) ? wp_unslash( $_POST[ $part ] ) : null;
            if ( ! is_scalar( $value ) || ! ctype_digit( (string) $value ) || (int) $value > $max ) {
                wp_die( esc_html__( 'Invalid blocked-time hours.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
            }
            $tzsem_block_clock[ $part ] = (int) $value;
        }
        $tzsem_authority_locks = TZSEM_Connected_Booking::lock_local_forms( $wpdb, $calendars );
        if ( false === $tzsem_authority_locks ) { wp_die( esc_html__( 'Connected calendar or concurrent change; no local blocked times were saved.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 409 ) ); }
        try {
        $current_user = wp_get_current_user();
        
        foreach ($rawfromfield as $tzsem_rawfrom)
        {
            $tzsem_rawfrom = trim($tzsem_rawfrom);
            
            foreach ($calendars as $calendar)
            {
                $this->setId( $calendar );
                // Reject invalid and reversed intervals before writing a blocked slot.
                $start_ts = strtotime( $tzsem_rawfrom . ' ' . $tzsem_block_clock['h1'] . ':' . $tzsem_block_clock['m1'] );
                $end_ts   = strtotime( $tzsem_rawfrom . ' ' . $tzsem_block_clock['h2'] . ':' . $tzsem_block_clock['m2'] );
                if ( false === $start_ts || false === $end_ts || $end_ts <= $start_ts || $end_ts - $start_ts > DAY_IN_SECONDS ) {
                    wp_die( esc_html__( 'Invalid blocked-time interval.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                }

                // Skip any calendar the current user cannot manage. The check uses the same ID that the row is written
                // with ($calendar), so calendar 0 is checked as formid 0 and not against the first form. Every non-zero
                // calendar is checked exactly as before. The first form is still loaded above for the date format.
                if ( $this->check_current_user_access( $calendar ) )
                {

                    if ($this->get_option('date_format', 'mm/dd/yy') == 'dd/mm/yy')
                        $tzsem_rawfrom = str_replace('/','.',$tzsem_rawfrom);
                    $from = gmdate("Y-m-d H:i", strtotime($tzsem_rawfrom. " ".tzsem_request_text( 'post', "h1" ). ":".tzsem_request_text( 'post', "m1" )));
                    $to = gmdate("Y-m-d H:i", strtotime($tzsem_rawfrom. " ".tzsem_request_text( 'post', "h2" ). ":".tzsem_request_text( 'post', "m2" )));
                    $duration = ceil((strtotime($tzsem_rawfrom. " ".tzsem_request_text( 'post', "h2" ). ":".tzsem_request_text( 'post', "m2" )) -  strtotime($tzsem_rawfrom. " ".tzsem_request_text( 'post', "h1" ). ":".tzsem_request_text( 'post', "m1" )))  / 60);
                            
                    
                    $apps = array();
                    $apps[] = array ( 'id' => 1,
                                      'cancelled' => '',
                                      'serviceindex' => -1,
                                      'service' => __('[all services]','titan-zero-scheduling-enquiries-manager'),
                                      'duration' => $duration,
                                      'price' => 0, //$field->services[ $item_split[2] ]->price,
                                      'date' => gmdate("Y-m-d", strtotime($tzsem_rawfrom. " ".tzsem_request_text( 'post', "h1" ). ":".tzsem_request_text( 'post', "m1" ))),
                                      'slot' => gmdate("H:i", strtotime($tzsem_rawfrom. " ".tzsem_request_text( 'post', "h1" ). ":".tzsem_request_text( 'post', "m1" )))."/". gmdate("H:i", strtotime($tzsem_rawfrom. " ".tzsem_request_text( 'post', "h2" ). ":".tzsem_request_text( 'post', "m2" ))),
                                      'military' => 0,
                                      'field' => '',
                                      'quant' => 0
                                    );    
                                    
                     $apptext = __('BLOCKED BY ADMIN','titan-zero-scheduling-enquiries-manager').  "\n\n" . $this->get_appointments_text ($apps);                        
                     
                      $tzsem_local_params = array();
                     $tzsem_local_params["apps"] = $apps;
                     $current_user = wp_get_current_user();
                     $rows_affected = $wpdb->insert( $wpdb->prefix.TZSEM_Tables::BOOKINGS, array( 'company_id' => $company_id, 'formid' => $calendar,
                                                                                                 'time' => current_time('mysql'),
                                                                                                 'ipaddr' => (get_option('tz_sem_storeip', TZSEM_BOOK_DEFAULT_track_IP)? tzsem_request_text( 'server', 'REMOTE_ADDR' ) : ''),
                                                                                                 'notifyto' => $this->blocked_by_admin_indicator,
                                                                                                 'posted_data' => serialize($tzsem_local_params),
                                                                                                 'data' => $apptext,
                                                                                                 'whoadded' => "".$current_user->ID
                                                                                                ) );
                }
            }
        }
        } finally { TZSEM_Connected_Booking::unlock_forms( $wpdb, $tzsem_authority_locks ); }
    }
	

    function save_edition() {
        require_once __DIR__ . '/includes/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce();
        global $wpdb;

        if ( ! wp_verify_nonce( tzsem_request_text( 'post', "nonce" ), 'tz_sem_actions_admin' ) ) { $this->nonce_failed(); }
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }

        $posted_items = array();
        foreach ($_POST as $tzsem_item => $tzsem_value)
            $posted_items[sanitize_key($tzsem_item)] = $this->sanitize( wp_unslash( $tzsem_value ) );
        if (isset($_POST["gotab"]) && tzsem_request_text( 'post', "gotab" ) == '')
        {
            update_option( 'tz_sem_rep_enable', sanitize_text_field($posted_items["tz_sem_rep_enable"]));
            update_option( 'tz_sem_rep_days', sanitize_text_field($posted_items["tz_sem_rep_days"]));
            update_option( 'tz_sem_rep_hour', sanitize_text_field($posted_items["tz_sem_rep_hour"]));
            update_option( 'tz_sem_rep_emails', sanitize_text_field($posted_items["tz_sem_rep_emails"]));
            update_option( 'tz_sem_fp_from_email', sanitize_text_field($posted_items["tz_sem_fp_from_email"]));
            // Report subject and body are sent as plain text without placeholder replacement, so they are sanitized directly.
            update_option( 'tz_sem_rep_subject', tzsem_request_text( 'post', "tz_sem_rep_subject" ));
            update_option( 'tz_sem_rep_emailformat', sanitize_text_field($posted_items["tz_sem_rep_emailformat"]));
            if ( 'html' === sanitize_text_field( $posted_items["tz_sem_rep_emailformat"] ) ) {
                update_option( 'tz_sem_rep_message', wp_kses_post( tzsem_request_text( 'post', 'tz_sem_rep_message' ) ));
            } else {
                update_option( 'tz_sem_rep_message', sanitize_textarea_field( tzsem_request_text( 'post', "tz_sem_rep_message" ) ));
            }
        }
        else if (isset($_POST["gotab"]) && tzsem_request_text( 'post', "gotab" ) == 'csvarea')
        {
            update_option( 'tz_sem_bocsvexclude', sanitize_text_field($posted_items["bocsvexclude"]));
            update_option( 'tz_sem_schcsvexclude', sanitize_text_field($posted_items["schcsvexclude"]));
        }
        else if (isset($_POST["gotab"]) && tzsem_request_text( 'post', "gotab" ) == 'miscsettings')
        {
            $honeypot = sanitize_key($posted_items["tz_sem_honeypot"]);
            // sanitize_key() lowercases the posted value, so compare against the lowercase sentinel.
            if ($honeypot == 'yes')
                $honeypot = 'tzsemhb'.substr(sanitize_key(md5(wp_generate_uuid4())),0,5);
            update_option( 'tz_sem_honeypot', $honeypot);
            update_option( 'tz_sem_storeip', sanitize_text_field($posted_items["tz_sem_storeip"]));
            // Only save the language when the field was posted, so a save without it never blanks the stored value.
            if ( isset( $_POST["tz_sem_admin_language"] ) ) {
                update_option( 'tz_sem_admin_language', tzsem_request_text( 'post', "tz_sem_admin_language" ) );
            }
            if ( current_user_can( 'tz_sem_access' ) ) {
                TZSEM_Intake_Mode::set_default( TZSEM_Intake_Mode::normalize( sanitize_key( tzsem_request_text( 'post', 'intake_default' ) ) ) );
                $tzsem_intake_posted = ( isset( $_POST['intake_form'] ) && is_array( $_POST['intake_form'] ) ) ? map_deep( wp_unslash( $_POST['intake_form'] ), 'sanitize_text_field' ) : array();
                foreach ( $tzsem_intake_posted as $tzsem_intake_fid => $tzsem_intake_mode ) {
                    TZSEM_Intake_Mode::set_for_form( (int) $tzsem_intake_fid, TZSEM_Intake_Mode::normalize( sanitize_key( (string) $tzsem_intake_mode ) ) );
                }
            }
        }
        else if (current_user_can('tz_sem_access') && isset($_POST["gotab"]) && tzsem_request_text( 'post', "gotab" ) == 'schedulecalarea')
        {
            update_option( 'tz_sem_schcaltitle_admin', $this->clean_sanitize($posted_items["schcaltitle_admin"]));
            update_option( 'tz_sem_schcalcontent_admin', $this->clean_sanitize($posted_items["schcalcontent_admin"]));
            update_option( 'tz_sem_schcaltitle_public', $this->clean_sanitize($posted_items["schcaltitle_public"]));
            update_option( 'tz_sem_schcalcontent_public', $this->clean_sanitize($posted_items["schcalcontent_public"]));
            update_option( 'tz_sem_sch_admin_blockedt', sanitize_text_field($posted_items["tz_sem_sch_admin_blockedt"]));
            update_option( 'tz_sem_schcalcontent_exclude', trim(str_replace(' ','',str_replace('>','',str_replace('<','',str_replace('%','',tzsem_request_text( 'post', "tz_sem_schcalcontent_exclude" )))))));
            update_option( 'tz_sem_schcalcontent_otherparams', $this->clean_sanitize($posted_items["tz_sem_schcalcontent_otherparams"]));

        }
        else if (current_user_can('tz_sem_access') && isset($_POST["gotab"]) && tzsem_request_text( 'post', "gotab" ) == 'fixarea')
        {
            update_option( 'TZSEM_LOAD_SCRIPTS', ($posted_items["ccscriptload"]=="1"?"0":"1") );
            update_option( 'TZSEM_CSV_CHARFIX', ($posted_items["csvcharautofix"]==""?"":"1") );
            update_option( 'TZSEM_CSV_SEPARATOR', ($posted_items["csvseparator"]==";"?";":",") );
            if ($posted_items["cccharsets"] != '')
            {
                $target_charset = str_replace('`','``',sanitize_text_field($posted_items["cccharsets"]));
                $tables = array( $wpdb->prefix.TZSEM_Tables::BOOKINGS, $wpdb->prefix.TZSEM_Tables::FORMS );
                foreach ($tables as $tab)
                {
                    $tzsem_tab_name = $this->sanitizeTableName($tab);
                    $tzsem_myrows   = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $tzsem_tab_name ) );
                    $tzsem_collate  = $this->sanitizeTableName($target_charset);
                    foreach ($tzsem_myrows as $tzsem_item)
	                {
	                    $tzsem_col_name = $this->sanitizeTableName($tzsem_item->Field);
	        	        $type = $tzsem_item->Type;
	        	        // Column types are matched against a fixed list. Identifiers use %i and the length uses %d.
	        	        if (preg_match("/^varchar\((\d+)\)$/i", $type, $mat))
	        	            $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i VARCHAR(%d) COLLATE %i', $tzsem_tab_name, $tzsem_col_name, $tzsem_col_name, (int) $mat[1], $tzsem_collate ) );
	        	        elseif (!strcasecmp($type, "CHAR"))
	        	            $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i CHAR COLLATE %i', $tzsem_tab_name, $tzsem_col_name, $tzsem_col_name, $tzsem_collate ) );
	        	        elseif (!strcasecmp($type, "TEXT"))
	        	            $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i TEXT COLLATE %i', $tzsem_tab_name, $tzsem_col_name, $tzsem_col_name, $tzsem_collate ) );
	        	        elseif (!strcasecmp($type, "MEDIUMTEXT"))
	        	            $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i MEDIUMTEXT COLLATE %i', $tzsem_tab_name, $tzsem_col_name, $tzsem_col_name, $tzsem_collate ) );
	                }
                }
            }
        }
        // The custom CSS editor (editionarea) was removed. Stored TZSEM_CSS data is left untouched and is not saved or output.
    }


    function save_options() {
        require_once __DIR__ . '/includes/class-tzsem-admin-write-guard.php';
        TZSEM_Admin_Write_Guard::enforce();
        global $wpdb;
        require_once __DIR__ . '/includes/class-tzsem-admin-request-ids.php';
        $tzsem_save_calendar_id = TZSEM_Admin_Request_Ids::positive( isset( $_POST[ $this->prefix . '_id' ] ) ? sanitize_text_field( wp_unslash( $_POST[ $this->prefix . '_id' ] ) ) : null );
        if ( null === $tzsem_save_calendar_id ) {
            wp_die( esc_html__( 'Invalid booking calendar.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        $this->item = $tzsem_save_calendar_id;

        if ( ! wp_verify_nonce( tzsem_request_text( 'post', "anonce" ), 'tz_sem_actions_admin' ) ) { $this->nonce_failed(); }
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        // The route checked the calendar named in the query string (get_param() reads GET first). This function writes to the
        // calendar in the POST body, so check that calendar too. Without this, the two could differ.
        if ( ! $this->check_current_user_access( $this->item ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }

        if (false == get_option('TZSEM_ONE_TIME_3UPDATE',false))
        {
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'fp_from_name');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'vs_text_nmore');
			$this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'vs_text_nomore');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'vs_text_cost');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'vs_text_cancel');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'vs_text_quantity');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'calendar_language');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'date_format');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'vs_text_maxapp');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'defaultstatus');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'defaultpaidstatus');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'tz_sem_user_access_settings');
            $this->add_field_verify($wpdb->prefix.TZSEM_Tables::FORMS, 'display_emails_endtime');
            update_option('TZSEM_ONE_TIME_3UPDATE',true);
        }
        $_pdata = wp_unslash( $_POST );
        if ( ! isset( $_pdata['form_structure'] ) || ! is_string( $_pdata['form_structure'] ) ||
            strlen( $_pdata['form_structure'] ) > 1048576 || '' === trim( $_pdata['form_structure'] ) ) {
            wp_die( esc_html__( 'Invalid form configuration.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        while ((substr_count($_pdata['form_structure'],"\\") > 30) || substr_count($_pdata['form_structure'],"\\\"title\\\":"))
            foreach ($_pdata as $tzsem_item => $tzsem_value)
                if (!is_array($tzsem_value))
                    $_pdata[$tzsem_item] = stripcslashes($tzsem_value);

        $tzsem_fp_is_html  = ( 'html' === sanitize_text_field( $_pdata['fp_emailformat'] ?? '' ) ) ? 'html' : 'text';
        $tzsem_cu_is_html  = ( 'html' === sanitize_text_field( $_pdata['cu_emailformat'] ?? '' ) ) ? 'html' : 'text';

        $tzsem_verified_structure = $this->admin_process_json( $_pdata['form_structure'] );
        if ( '' === $tzsem_verified_structure ) {
            wp_die( esc_html__( 'Invalid booking form structure.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        $tzsem_data = array(
                      'form_structure' => $this->clean_sanitize( $tzsem_verified_structure ),

                      'vs_text_maxapp' => sanitize_text_field($_pdata['vs_text_maxapp']),
                      'calendar_language' => sanitize_text_field($_pdata['calendar_language']),
                      'date_format' => sanitize_text_field($_pdata['date_format']),
                      'product_name' => sanitize_text_field($_pdata['product_name']),
                      'pay_later_label' => sanitize_text_field($_pdata['pay_later_label']),
                      'fp_from_email' => sanitize_text_field($_pdata['fp_from_email']),
                     // 'fp_from_name' => sanitize_text_field($_pdata['fp_from_name']),
                      'fp_destination_emails' => sanitize_text_field(@$_pdata['fp_destination_emails']),
                      'fp_subject' => $this->tz_sem_sanitize_template_value( $_pdata['fp_subject'] ?? '', 'line' ),
                      'fp_inc_additional_info' => sanitize_text_field($_pdata['fp_inc_additional_info']),
                      'fp_return_page' => sanitize_text_field($_pdata['fp_return_page']),
                      'fp_message' => $this->tz_sem_sanitize_template_value( $_pdata['fp_message'] ?? '', $tzsem_fp_is_html ),
                      'fp_emailformat' => sanitize_text_field($_pdata['fp_emailformat']),

                      'defaultstatus' => sanitize_text_field($_pdata['defaultstatus']),
                      'defaultpaidstatus' => sanitize_text_field($_pdata['defaultpaidstatus']),

                      'fp_emailtomethod' => sanitize_text_field($_pdata['fp_emailtomethod']),
                      'fp_destination_emails_field' => sanitize_text_field(@$_pdata['fp_destination_emails_field']),

                      'cu_enable_copy_to_user' => sanitize_text_field($_pdata['cu_enable_copy_to_user']),
                      'cu_user_email_field' => sanitize_text_field(@$_pdata['cu_user_email_field']),
                      'cu_subject' => $this->tz_sem_sanitize_template_value( $_pdata['cu_subject'] ?? '', 'line' ),
                      'cu_message' => $this->tz_sem_sanitize_template_value( $_pdata['cu_message'] ?? '', $tzsem_cu_is_html ),
                      'cu_emailformat' => sanitize_text_field($_pdata['cu_emailformat']),
                      'fp_emailfrommethod' => sanitize_text_field($_pdata['fp_emailfrommethod']),

                      'vs_text_is_required' => sanitize_text_field($_pdata['vs_text_is_required']),
                      'vs_text_is_email' => sanitize_text_field($_pdata['vs_text_is_email']),
                      'vs_text_datemmddyyyy' => sanitize_text_field($_pdata['vs_text_datemmddyyyy']),
                      'vs_text_dateddmmyyyy' => sanitize_text_field($_pdata['vs_text_dateddmmyyyy']),
                      'vs_text_number' => sanitize_text_field($_pdata['vs_text_number']),
                      'vs_text_digits' => sanitize_text_field($_pdata['vs_text_digits']),
                      'vs_text_max' => sanitize_text_field($_pdata['vs_text_max']),
                      'vs_text_min' => sanitize_text_field($_pdata['vs_text_min']),
                      'vs_text_pageof' => sanitize_text_field($_pdata['vs_text_pageof']),
                      'vs_text_submitbtn' => sanitize_text_field($_pdata['vs_text_submitbtn']),
                      'vs_text_previousbtn' => sanitize_text_field($_pdata['vs_text_previousbtn']),
                      'vs_text_nextbtn' => sanitize_text_field($_pdata['vs_text_nextbtn']),

                      'vs_text_quantity' => sanitize_text_field($_pdata['vs_text_quantity']),
                      'vs_text_cancel' => sanitize_text_field($_pdata['vs_text_cancel']),
                      'vs_text_cost' => sanitize_text_field($_pdata['vs_text_cost']),
					  'vs_text_nomore' => sanitize_text_field($_pdata['vs_text_nomore']),   
                      'vs_text_nmore' => sanitize_text_field($_pdata['vs_text_nmore']),

                      'tz_sem_user_access' => serialize($this->sanitize( ( isset($_pdata["tz_sem_user_access"]) ? $_pdata["tz_sem_user_access"] : array() ) )),
                      'tz_sem_user_access_settings' => sanitize_text_field($_pdata['tz_sem_user_access_settings']),
                      'display_emails_endtime' => sanitize_text_field($_pdata['display_emails_endtime']),
                      'rep_enable' => sanitize_text_field($_pdata['rep_enable']),
                      'rep_days' => sanitize_text_field($_pdata['rep_days']),
                      'rep_hour' => sanitize_text_field($_pdata['rep_hour']),
                      'rep_emails' => sanitize_text_field($_pdata['rep_emails']),
                      'rep_subject' => $this->tz_sem_sanitize_template_value( $_pdata['rep_subject'] ?? '', 'line' ),
                      'rep_emailformat' => sanitize_text_field($_pdata['rep_emailformat']),
                      'rep_message' => $this->tz_sem_sanitize_template_value( $_pdata['rep_message'] ?? '', ( 'html' === sanitize_text_field( $_pdata['rep_emailformat'] ?? '' ) ? 'html' : 'text' ) ),

                      'cv_enable_captcha' => sanitize_text_field($_pdata['cv_enable_captcha']),
                      'cv_width' => sanitize_text_field($_pdata['cv_width']),
                      'cv_height' => sanitize_text_field($_pdata['cv_height']),
                      'cv_chars' => sanitize_text_field($_pdata['cv_chars']),
                      'cv_font' => sanitize_text_field($_pdata['cv_font']),
                      'cv_min_font_size' => sanitize_text_field($_pdata['cv_min_font_size']),
                      'cv_max_font_size' => sanitize_text_field($_pdata['cv_max_font_size']),
                      'cv_noise' => sanitize_text_field($_pdata['cv_noise']),
                      'cv_noise_length' => sanitize_text_field($_pdata['cv_noise_length']),
                      'cv_background' => sanitize_text_field(str_replace('#','',$_pdata['cv_background'])),
                      'cv_border' => sanitize_text_field(str_replace('#','',$_pdata['cv_border'])),
                      'cv_text_enter_valid_captcha' => sanitize_text_field($_pdata['cv_text_enter_valid_captcha'])
    	);

        // Access lists decide who may manage bookings, so only administrators may change them.
        if ( ! current_user_can( 'tz_sem_access' ) ) {
            unset( $tzsem_data['tz_sem_user_access'], $tzsem_data['tz_sem_user_access_settings'] );
        }

        $wpdb->update( $wpdb->prefix.TZSEM_Tables::FORMS, $tzsem_data, array( 'id' => $this->item, 'company_id' => TZSEM_Scoped_Store::company_id() ));

        $tzsem_data = array( 'fp_from_name' => sanitize_text_field($_pdata['fp_from_name']) );
        $wpdb->update( $wpdb->prefix.TZSEM_Tables::FORMS, $tzsem_data, array( 'id' => $this->item, 'company_id' => TZSEM_Scoped_Store::company_id() ));

        // save_options() runs from the init hook, before any output, so a normal redirect is possible.
        if (isset($_pdata["savepublish"]))
        {
            wp_safe_redirect( admin_url( 'admin.php?page=tzsem&pwizard=1&cal=' . intval($this->item) ) );
            exit;
        } else if (isset($_pdata["savereturn"]))
        {
            wp_safe_redirect( admin_url( 'admin.php?page=tzsem&confirm=1' ) );
            exit;
        }
    }


    function get_form_field_label( $fieldid, $tzsem_local_form ) {
            foreach($tzsem_local_form as $tzsem_item)
                if ($tzsem_item->name == $fieldid)
                {
                    if (isset($tzsem_item->shortlabel) && $tzsem_item->shortlabel != '')
                        return $tzsem_item->shortlabel;
                    else
                        return $tzsem_item->title;
                }
        return $fieldid;
    }


    function generateSafeFileName( $filename ) {
        $filename = strtolower( wp_strip_all_tags( $filename ) );
        $filename = str_replace( ';', '_', $filename );
        $filename = str_replace( '#', '_', $filename );
        $filename = str_replace( ' ', '_', $filename );
        $filename = str_replace( "'", '', $filename );
        $filename = str_replace( '"', '', $filename );
        $filename = str_replace( '__' ,'_', $filename );
        $filename = str_replace( '&', 'and', $filename );
        $filename = str_replace( '/', '_', $filename );
        $filename = str_replace( '\\' ,'_', $filename );
        $filename = str_replace( '?', '', $filename );
        return sanitize_file_name( $filename );
    }

    function clean_csv_value( $tzsem_value ) {
        // A quoted CSV field can still execute as a spreadsheet formula. Block formula
        // prefixes even when hidden behind whitespace, newlines or a UTF-8 BOM.
        if ( ! is_scalar( $tzsem_value ) && null !== $tzsem_value ) { return ''; }
        $value = (string) $tzsem_value;
        $value = str_replace( array( "\r\n", "\r" ), "\n", $value );
        // Preserve ordinary spaces inside values, but remove spreadsheet control characters.
        $value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value );
        $probe = preg_replace( '/^(?:\xEF\xBB\xBF|[\s\x{00A0}\x{2000}-\x{200B}\x{FEFF}])+/u', '', $value );
        if ( null === $probe ) {
            // Latin-1 values (already converted) are not valid UTF-8, so strip byte-level whitespace and BOM instead.
            $probe = preg_replace( '/^(?:\xEF\xBB\xBF|[\s\xA0])+/', '', $value );
        }
        $first = ( '' !== $value ) ? $value[0] : '';
        if ( in_array( $first, array( "\t", "\r" ), true ) || ( is_string( $probe ) && '' !== $probe && in_array( $probe[0], array( '=', '+', '-', '@' ), true ) ) ) {
            return "'" . $value;
        }
        return $value;
    }

    /** CSV delimiter must be a single supported character, never an option-controlled string. */
    private function csv_separator() {
        return ';' === get_option( 'TZSEM_CSV_SEPARATOR', ',' ) ? ';' : ',';
    }


    function export_csv() {
        require_once __DIR__ . '/includes/class-tzsem-admin-export-request.php';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only CSV export; enforce() checks capability, GET method and the tz_sem_actions_booking nonce before anything else runs.
        TZSEM_Admin_Export_Request::enforce( $_REQUEST );
        if ( !is_admin() )
            return;
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        global $wpdb;

        $this->item = intval( $this->get_param("cal") );
        require_once __DIR__ . '/includes/class-tzsem-admin-report-scope.php';
        $tzsem_export_company = TZSEM_Admin_Report_Scope::enforce( $this->item );

        if ( $this->item )
        {
            $tzsem_local_form = json_decode( $this->cleanJSON( $this->get_option( 'form_structure', TZSEM_BOOK_DEFAULT_form_structure ) ) );
            $tzsem_local_form = ( is_array( $tzsem_local_form ) && isset( $tzsem_local_form[0] ) ) ? $tzsem_local_form[0] : array();
        }
        else
            $tzsem_local_form = array();

        // Every condition is a placeholder in one prepared query. A condition that is not in use is switched off by its flag.
        $tzsem_has_search = (bool) $this->get_param( 'search' );
        $tzsem_like       = $tzsem_has_search ? '%' . $wpdb->esc_like( $this->get_param( 'search' ) ) . '%' : '';

        // Export filters are read only after TZSEM_Admin_Export_Request::enforce() validates capability and nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export filter; nonce verified by TZSEM_Admin_Export_Request::enforce() above.
        $tzsem_rawfrom = isset( $_GET['dfrom'] ) ? tzsem_request_text( 'get', 'dfrom' ) : '';
        // Export filters are read only after TZSEM_Admin_Export_Request::enforce() validates capability and nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export filter; nonce verified by TZSEM_Admin_Export_Request::enforce() above.
        $tzsem_rawto   = isset( $_GET['dto'] )   ? tzsem_request_text( 'get', 'dto' ) : '';

        if ( $this->get_option( 'date_format', 'mm/dd/yy' ) === 'dd/mm/yy' ) {
            $tzsem_rawfrom = str_replace( '/', '.', $tzsem_rawfrom );
            $tzsem_rawto   = str_replace( '/', '.', $tzsem_rawto );
        }

        require_once __DIR__ . '/includes/class-tzsem-export-dates.php';
        $tzsem_has_from = '' !== $tzsem_rawfrom;
        $tzsem_has_to   = '' !== $tzsem_rawto;
        $tzsem_dates  = TZSEM_Export_Dates::range( $tzsem_has_from ? $tzsem_rawfrom : null, $tzsem_has_to ? $tzsem_rawto : null );
        if ( null === $tzsem_dates ) {
            wp_die( esc_html__( 'Invalid export date range.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        $tzsem_date_start = $tzsem_has_from ? $tzsem_dates[0] : '';
        $tzsem_date_end   = $tzsem_has_to ? $tzsem_dates[1] . ' 23:59:59' : '';

        $tzsem_has_form = ( $this->item != 0 );

        $tzsem_table_name = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
        $tzsem_events_query = $wpdb->prepare(
            'SELECT * FROM %i WHERE company_id=%d AND (%d = 1 OR (data LIKE %s OR posted_data LIKE %s)) AND (%d = 1 OR `time` >= %s) AND (%d = 1 OR `time` <= %s) AND (%d = 1 OR formid = %d) ORDER BY `time` DESC',
            $tzsem_table_name, $tzsem_export_company,
            $tzsem_has_search ? 0 : 1, $tzsem_like, $tzsem_like,
            $tzsem_has_from ? 0 : 1, $tzsem_date_start,
            $tzsem_has_to ? 0 : 1, $tzsem_date_end,
            $tzsem_has_form ? 0 : 1, (int) $this->item
        );

        /**
         * Allows modify the query of messages, passing the query as parameter
         * returns the new query
         */
        $tzsem_events_query = apply_filters( 'tzsem_csv_query', $tzsem_events_query );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Developer-only filter, kept with its existing contract. The query passed in is built by $wpdb->prepare() above, with every request value (search, dfrom, dto, form id) as a placeholder. No request input is concatenated into it. Filter callbacks are registered by code, never from request data. The sniff cannot see through apply_filters(), so the annotation stays.
        $tzsem_events = $wpdb->get_results( $tzsem_events_query );
        require_once __DIR__ . '/includes/class-tzsem-csv-booking-fields.php';
        if ( ! TZSEM_CSV_Booking_Fields::valid_query_result( $tzsem_events ) ) {
            wp_die( esc_html__( 'Booking export could not be completed. Please retry.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) );
        }

        if ($this->include_user_data_csv)
            $fields = array("ID", "Form", "Time", "IP Address", "email");
        else
            $fields = array("ID", "Form", "Time", "email");

        $fields_exclude = explode(",",trim(get_option('tz_sem_bocsvexclude',"")));
        $fields_exclude_org = array();
        for($tzsem_j=0; $tzsem_j<count($fields_exclude); $tzsem_j++)
        {
           $fields_exclude_org[] = (trim($fields_exclude[$tzsem_j]));
           $fields_exclude[$tzsem_j] = strtolower(trim($fields_exclude[$tzsem_j]));
        }

        $fields = array_values(array_diff($fields, $fields_exclude_org));

        $newfields = array();
        for($tzsem_j=0; $tzsem_j<count($fields); $tzsem_j++)
           if (!in_array($fields[$tzsem_j],$fields_exclude))
               $newfields[] = $fields[$tzsem_j];
        $fields = $newfields;

        $saved_formid = $this->item;

        $values = array();
        foreach ($tzsem_events as $tzsem_item)
        {
            $tzsem_value = array();
            if (in_array('ID',$fields)) $tzsem_value[] = $tzsem_item->id;
            $this->item = $tzsem_item->formid;
            if (in_array('Form',$fields)) $tzsem_value[] = $this->get_option('form_name','');
            $this->item = $saved_formid;
            if (in_array('Time',$fields)) $tzsem_value[] = $tzsem_item->time;
            if ($this->include_user_data_csv)
                if (in_array('IP Address',$fields)) $tzsem_value[] = $tzsem_item->ipaddr;
            if (in_array('email',$fields)) $tzsem_value[] = sanitize_email($tzsem_item->notifyto);

            $tzsem_data = !empty($tzsem_item->posted_data) ? TZSEM_Stored_Data::decode_booking($tzsem_item->posted_data) : array();
            if (!is_array($tzsem_data)) { $tzsem_data=array(); }

            $end = count($fields);
            for ($tzsem_i=0; $tzsem_i<$end; $tzsem_i++)
                {  //  if (isset($tzsem_data[$fields[$tzsem_i]]) )
                    if (isset($tzsem_data[$fields[$tzsem_i]]))
                        $tzsem_d = $tzsem_data[$fields[$tzsem_i]];
                    else if (!isset($tzsem_value[$tzsem_i]))
                        $tzsem_d = "";
                    else
                        $tzsem_d = $tzsem_value[$tzsem_i];
                    if (substr($fields[$tzsem_i],0,strlen('app_status_')) == 'app_status_')
                    {
                       $tzsem_d = TZSEM_CSV_Booking_Fields::appointment_status( $tzsem_data, (string) $fields[$tzsem_i] );
                       if ($tzsem_d == '')
                           $tzsem_d = __('Approved','titan-zero-scheduling-enquiries-manager');
                    }
                    $tzsem_value[$tzsem_i] = $tzsem_d;
                    unset($tzsem_data[$fields[$tzsem_i]]);
                }

            if (is_array($tzsem_data)) foreach ($tzsem_data as $tzsem_k => $tzsem_d)
                if ($tzsem_k != 'apps' && $tzsem_k != 'itemnumber' && !in_array(strtolower($tzsem_k),$fields_exclude))
                {
                   $fields[] = $tzsem_k;
                   if (substr($tzsem_k,0,strlen('app_status_')) == 'app_status_')
                   {
                       $tzsem_d = TZSEM_CSV_Booking_Fields::appointment_status( $tzsem_data, (string) $tzsem_k );
                       if ($tzsem_d == '')
                           $tzsem_d = __('Approved','titan-zero-scheduling-enquiries-manager');
                   }
                   $tzsem_value[] = $tzsem_d;
                }
            $values[] = $tzsem_value;
        }

        $separator = $this->csv_separator();

        $filename = $this->generateSafeFileName(strtolower($this->get_option('form_name','export'))).'_'.gmdate("m_d_y");

        header("Content-type: application/octet-stream");
        header("Content-Disposition: attachment; filename=".$filename.".csv");
        // CSV is a file download, not HTML, so rows are written to the response stream unchanged.
        $tzsem_csv = '';
        $end = count($fields);
        for ($tzsem_i=0; $tzsem_i<$end; $tzsem_i++)
        {
            $hlabel = $this->iconv("utf-8", "ISO-8859-1//TRANSLIT//IGNORE", $this->get_form_field_label($fields[$tzsem_i],$tzsem_local_form));
            $tzsem_csv .= '"'.str_replace('"','""', $this->clean_csv_value($hlabel)).'"'.$separator;
        }

        $tzsem_csv .= "\n";
        foreach ( $values as $tzsem_item )
        {
            for ( $tzsem_i=0; $tzsem_i<$end; $tzsem_i++ )
            {
                if ( !isset( $tzsem_item[$tzsem_i] ) )
                    $tzsem_item[$tzsem_i] = '';
                if (is_array($tzsem_item[$tzsem_i]))
                    $tzsem_item[$tzsem_i] = implode(',',$tzsem_item[$tzsem_i]);
                $tzsem_item[$tzsem_i] = $this->iconv("utf-8", "ISO-8859-1//TRANSLIT//IGNORE", $tzsem_item[$tzsem_i]);
                $tzsem_csv .= '"'.str_replace('"','""', $this->clean_csv_value($tzsem_item[$tzsem_i])).'"'.$separator;
            }
            $tzsem_csv .= "\n";
        }

        echo $tzsem_csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file download, not HTML; the cells are CSV-quoted above.
        exit;
    }


    function export_csv_schedule( $atts ) {
        require_once __DIR__ . '/includes/class-tzsem-admin-export-request.php';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only CSV export; enforce() checks capability, GET method and the tz_sem_actions_booking nonce before anything else runs.
        TZSEM_Admin_Export_Request::enforce( $_REQUEST );
        if ( !is_admin() )
            return;
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        global $wpdb;
        extract( shortcode_atts( array(
	    	'calendar' => '',
	    	'fields' => 'DATE,TIME,SERVICE,final_price,paid,email,data,cancelled',
	    	'from' => "today",
	    	'to' => "today +30 days",
            'paidonly' => "",
            'status' => "-1"
	    ), $atts ) );

        // Export filters are read only after TZSEM_Admin_Export_Request::enforce() validates capability and nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export filter; nonce verified by TZSEM_Admin_Export_Request::enforce() above.
        if (isset($_GET["dfrom"])) $from = tzsem_request_text( 'get', "dfrom" );
        // Export filters are read only after TZSEM_Admin_Export_Request::enforce() validates capability and nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export filter; nonce verified by TZSEM_Admin_Export_Request::enforce() above.
        if (isset($_GET["dto"])) $to = tzsem_request_text( 'get', "dto" );
        // Export filters are read only after TZSEM_Admin_Export_Request::enforce() validates capability and nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export filter; nonce verified by TZSEM_Admin_Export_Request::enforce() above.
        if (isset($_GET["status"])) $status = tzsem_request_text( 'get', "status" );
        // Export filters are read only after TZSEM_Admin_Export_Request::enforce() validates capability and nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export filter; nonce verified by TZSEM_Admin_Export_Request::enforce() above.
        if (isset($_GET["paid"])) $paidonly = tzsem_request_text( 'get', "paid" );
        require_once __DIR__ . '/includes/class-tzsem-export-dates.php';
        // Shortcode attributes and request values are untrusted; never coerce malformed IDs to zero (all calendars).
        $tzsem_requested_calendar = $this->get_param( 'cal' );
        $tzsem_calendar_input = $tzsem_requested_calendar ? $tzsem_requested_calendar : $calendar;
        $calendar = TZSEM_Export_Dates::calendar_id( $tzsem_calendar_input );
        if ( null === $calendar ) {
            wp_die( esc_html__( 'Invalid export calendar.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        require_once __DIR__ . '/includes/class-tzsem-admin-report-scope.php';
        $tzsem_export_company = TZSEM_Admin_Report_Scope::enforce( $calendar );

        ob_start();

        // calculate dates
        // Use the already validated, tenant-scoped calendar throughout the export.
        // Re-reading a raw GET parameter here could select the wrong form settings.
        $this->item = (int) $calendar;
        if ($this->get_option('date_format', 'mm/dd/yy') == 'dd/mm/yy' || $this->get_option('date_format', 'mm/dd/yy') == 'd M, y')
        {
            $from = str_replace('/','.',$from);
            $to = str_replace('/','.',$to);
        }

        $from = str_replace(',',' ',$from);
        $to = str_replace(',',' ',$to);
        
        $tzsem_dates = TZSEM_Export_Dates::range( $from, $to );
        if ( null === $tzsem_dates ) {
            ob_end_clean();
            wp_die( esc_html__( 'Invalid export date range.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
        }
        list( $from, $to ) = $tzsem_dates;

        // pre-select time-slots
        $tzsem_selection = array();

        require_once __DIR__ . '/includes/class-tzsem-booking-export-reader.php';
        require_once __DIR__ . '/includes/class-tzsem-csv-booking-fields.php';
        $tzsem_local_rows = TZSEM_Booking_Export_Reader::read( (int) $tzsem_export_company, (int) $calendar, $to );
        if ( null === $tzsem_local_rows ) {
            ob_end_clean();
            wp_die( esc_html__( 'Booking export could not be completed. Please retry.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) );
        }

        require_once __DIR__ . '/includes/class-tzsem-export-appointment-selection.php';
        foreach ( $tzsem_local_rows as $tzsem_item ) {
            foreach ( TZSEM_Export_Appointment_Selection::from_row( $tzsem_item, $from, $to, $paidonly, $status ) as $tzsem_local_event ) {
                $tzsem_selection[] = $tzsem_local_event;
            }
        }

        // order time-slots
        if (!function_exists('tzsembkfastsortfn'))
        {
            function tzsembkfastsortfn( $a, $b ) { return ( $a[0] > $b[0] ? 1 : -1 ); }
        }
        usort($tzsem_selection, "tzsembkfastsortfn" );

        // clean fields IDs
        $fields = explode(",",trim($fields));
        for($tzsem_j=0; $tzsem_j<count($fields); $tzsem_j++)
           $fields[$tzsem_j] = strtolower(trim($fields[$tzsem_j]));

        $fields_exclude = explode(",",trim(get_option('tz_sem_schcsvexclude',"")));
        for($tzsem_j=0; $tzsem_j<count($fields_exclude); $tzsem_j++)
           $fields_exclude[$tzsem_j] = strtolower(trim($fields_exclude[$tzsem_j]));

        $fields = array_values(array_diff ($fields, $fields_exclude));

        $separator = $this->csv_separator();

		
        if ($this->item)
        {
            $tzsem_forms = json_decode( $this->cleanJSON( $this->get_option( 'form_structure', TZSEM_BOOK_DEFAULT_form_structure ) ) );
            $tzsem_local_form = is_array( $tzsem_forms ) && isset( $tzsem_forms[0] ) ? $tzsem_forms[0] : array();
        }
        else
            $tzsem_local_form = array();

        $filename = $this->generateSafeFileName(strtolower($this->get_option('form_name','export'))).'_'.gmdate("m_d_y");

        header("Content-type: application/octet-stream");
        header("Content-Disposition: attachment; filename=".$filename.".csv");
        // CSV is a file download, not HTML, so rows are written to the response stream unchanged.
        $tzsem_csv = '';
		
        $end = count($fields);
        for ($tzsem_i=0; $tzsem_i<$end; $tzsem_i++)
        {
            $hlabel = $this->iconv("utf-8", "ISO-8859-1//TRANSLIT//IGNORE", $this->get_form_field_label($fields[$tzsem_i],$tzsem_local_form));
			if ($hlabel == 'cancelled') $hlabel = 'status';
            $tzsem_csv .= '"'.str_replace('"','""', $this->clean_csv_value($hlabel)).'"'.$separator;
        }
        $tzsem_csv .= "\n";		
		
        // print table
        for($tzsem_i=0; $tzsem_i<count($tzsem_selection); $tzsem_i++)
        {
            for($tzsem_j=0; $tzsem_j<count($fields); $tzsem_j++)
            {
                if ($tzsem_j>0) $tzsem_csv .= $separator;
                $tzsem_csv .= '"';
                switch ($fields[$tzsem_j]) {
                    case 'date':
                        $tzsem_value = $tzsem_selection[$tzsem_i][1];
                        break;
                    case 'time':
                        $tzsem_value = $tzsem_selection[$tzsem_i][2];
                        break;
                    case 'email':
                        $tzsem_value = $tzsem_selection[$tzsem_i][4];
                        break;
                    case 'service':
                        $tzsem_value = $tzsem_selection[$tzsem_i][7];
                        break;
                    case 'quantity':
                        $tzsem_value = $tzsem_selection[$tzsem_i][8];
                        break;
                    case 'cancelled':
                        if ($tzsem_selection[$tzsem_i][6] == '')
                            $tzsem_value = __('Approved','titan-zero-scheduling-enquiries-manager');
                        else
                            $tzsem_value = $tzsem_selection[$tzsem_i][6];
                        break;
                    case 'data':
                        $tzsem_details = (string) $tzsem_selection[$tzsem_i][5];
                        $tzsem_separator_position = strpos( $tzsem_details, "\n\n" );
                        $tzsem_value = false === $tzsem_separator_position ? $tzsem_details : substr( $tzsem_details, $tzsem_separator_position + 2 );
                        break;
                    case 'paid':
                        $tzsem_value = (@$tzsem_selection[$tzsem_i][3]['paid']?__('Yes','titan-zero-scheduling-enquiries-manager'):'');
                        break;
                    default:
                        $tzsem_value = $tzsem_selection[$tzsem_i][3][$fields[$tzsem_j]] ?? '';
                }
                if ( is_array( $tzsem_value ) ) { $tzsem_value = implode( ',', $tzsem_value ); }
                $tzsem_csv .= str_replace( '"', '""', $this->clean_csv_value( $tzsem_value ) );
                $tzsem_csv .= '"';
            }
            $tzsem_csv .= "\n";
        }

        echo $tzsem_csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file download, not HTML; the cells are CSV-quoted above.
        exit;
    }


    public function fixurl( $base, $tzsem_param ) {
        if (strpos($base,'?'))
            return $base."&".$tzsem_param;
        else
		{
			$base = rtrim($base,"/")."/";
            return $base."?".$tzsem_param;
		}
    }


    public function setId( $id ) {
        $this->item = intval( $id );
    }

    public function getId() {
        return intval( $this->item );
    }    

    public function translate_permalink( $url )
    {
        $postid = url_to_postid( $url );
        if ($postid)
        {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 'wpml_object_id' is WPML's own public filter name; it cannot be renamed.
            $newpostid = apply_filters( 'wpml_object_id', $postid, 'post', TRUE );
            if ( $newpostid != $postid )
                $url = get_permalink( $newpostid );
        }
        return $url;
    }


    public function filter_allowed_tags( $content ) {
        return  wp_kses( $content, $this->tags_allowed );
    }


    public function admin_process_json( $str ) {
        if ( ! is_string( $str ) || strlen( $str ) > 1048576 ) { return ''; }
        $data = json_decode( $this->cleanJSON( $str ) );
        if ( ! is_array( $data ) || ! isset( $data[0], $data[1][0] ) ||
             ! is_array( $data[0] ) || count( $data[0] ) > 200 || ! is_object( $data[1][0] ) ) { return ''; }
        foreach ( array( 'title', 'description' ) as $key ) {
            $value = $data[1][0]->$key ?? '';
            if ( ! is_string( $value ) ) { return ''; }
            $data[1][0]->$key = $this->filter_allowed_tags( $value );
        }
        foreach ( $data[0] as $field ) {
            if ( ! is_object( $field ) || ! isset( $field->ftype ) || ! is_string( $field->ftype ) ) { return ''; }
            foreach ( array( 'title', 'userhelpTooltip', 'userhelp' ) as $key ) {
                $value = $field->$key ?? '';
                if ( ! is_string( $value ) ) { return ''; }
                $field->$key = $this->filter_allowed_tags( $value );
            }
            if ( in_array( $field->ftype, array( 'fradio', 'fcheck', 'fdropdown' ), true ) ) {
                if ( ! isset( $field->choices ) || ! is_array( $field->choices ) || count( $field->choices ) > 200 ) { return ''; }
                foreach ( $field->choices as $index => $choice ) {
                    if ( ! is_string( $choice ) ) { return ''; }
                    $field->choices[$index] = $this->filter_allowed_tags( $choice );
                }
            } elseif ( 'fapp' === $field->ftype ) {
                if ( ! isset( $field->services ) || ! is_array( $field->services ) || count( $field->services ) > 200 ) { return ''; }
                foreach ( $field->services as $service ) {
                    if ( ! is_object( $service ) || ! isset( $service->name ) || ! is_string( $service->name ) ) { return ''; }
                    $service->name = $this->filter_allowed_tags( $service->name );
                }
                if ( isset( $field->emptySelect ) ) {
                    if ( ! is_string( $field->emptySelect ) ) { return ''; }
                    $field->emptySelect = $this->filter_allowed_tags( $field->emptySelect );
                }
            }
        }
        return wp_json_encode( $data ) ?: '';
    }


    public function translate_json( $str ) {
        $tzsem_form_data = json_decode( $this->cleanJSON( $str ) );
        if (is_array($tzsem_form_data))
        {
            $tzsem_form_data[1][0]->title = $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[1][0]->title));
            $tzsem_form_data[1][0]->description = $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[1][0]->description));

            for ($tzsem_i=0; $tzsem_i < count($tzsem_form_data[0]); $tzsem_i++)
            {
                if (property_exists($tzsem_form_data[0][$tzsem_i], 'title'))
                    $tzsem_form_data[0][$tzsem_i]->title = $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->title));
                $tzsem_form_data[0][$tzsem_i]->userhelpTooltip = $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->userhelpTooltip));
                $tzsem_form_data[0][$tzsem_i]->userhelp = $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->userhelp));

                $tzsem_form_data[0][$tzsem_i]->csslayout = esc_attr(str_replace('"', ' ', sanitize_text_field(tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->csslayout))));

                if (property_exists($tzsem_form_data[0][$tzsem_i], 'predefined') && $tzsem_form_data[0][$tzsem_i]->predefined != '' && $tzsem_form_data[0][$tzsem_i]->ftype != 'fapp')
                    $tzsem_form_data[0][$tzsem_i]->predefined = tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->predefined);

                if ($tzsem_form_data[0][$tzsem_i]->ftype == 'fCommentArea')
                    $tzsem_form_data[0][$tzsem_i]->userhelp = $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->userhelp));
                else if ($tzsem_form_data[0][$tzsem_i]->ftype == 'fradio' || $tzsem_form_data[0][$tzsem_i]->ftype == 'fcheck' || $tzsem_form_data[0][$tzsem_i]->ftype == 'fdropdown')
                {
                        for ($tzsem_j=0; $tzsem_j < count($tzsem_form_data[0][$tzsem_i]->choices); $tzsem_j++)
                            $tzsem_form_data[0][$tzsem_i]->choices[$tzsem_j] = $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->choices[$tzsem_j]));
                }
                else if ($tzsem_form_data[0][$tzsem_i]->ftype == 'fapp')
                {
                    for ($tzsem_j=0; $tzsem_j < count($tzsem_form_data[0][$tzsem_i]->services); $tzsem_j++)
                        $tzsem_form_data[0][$tzsem_i]->services[$tzsem_j]->name = $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->services[$tzsem_j]->name));
                    if (isset($tzsem_form_data[0][$tzsem_i]->emptySelect))
                        $tzsem_form_data[0][$tzsem_i]->emptySelect= $this->filter_allowed_tags(tzsem_translate_legacy_value($tzsem_form_data[0][$tzsem_i]->emptySelect));
                }
            }
            $str = wp_json_encode($tzsem_form_data);
        }
        return $str;
    }


    private function get_records_csv( $formid, $form_name = "", &$tzsem_new_last_id = 0 ) {
        global $wpdb;

        require_once __DIR__ . '/includes/class-tzsem-scoped-store.php';
        $formid = absint( $formid );
        $company = TZSEM_Scoped_Store::company_for_form( $formid );
        // Cron has no logged-in company context: derive ownership from the saved form,
        // never from the current request. Unknown forms must never export records.
        if ( $formid < 1 || $company < 1 ) { return ''; }
        $saved_item = $this->item;
        $this->item = $formid;

        $last_sent_id = get_option('tz_sem_last_sent_id_'.$formid, '0');
        $tzsem_events = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE formid=%d AND company_id=%d AND id>%d ORDER BY id ASC',
            $wpdb->prefix . TZSEM_Tables::BOOKINGS, $formid, $company, absint( $last_sent_id )
        ) );

        if ($wpdb->num_rows <= 0) // if no rows, return empty
        {
            $this->item = $saved_item;
            return '';
        }

        if ($this->item)
        {
            $tzsem_local_form = json_decode($this->cleanJSON($this->get_option('form_structure', TZSEM_BOOK_DEFAULT_form_structure)));
            $tzsem_local_form = $tzsem_local_form[0];
        }
        else
            $tzsem_local_form = array();

        $buffer = '';
        if ($this->include_user_data_csv)
            $fields = array("Submission ID", "Form", "Time", "IP Address", "email");
        else
            $fields = array("Submission ID", "Form", "Time", "email");

        $fields_exclude = explode(",",trim(get_option('tz_sem_bocsvexclude',"")));
        $fields_exclude_org = array();
        for($tzsem_j=0; $tzsem_j<count($fields_exclude); $tzsem_j++)
        {
           $fields_exclude_org[] = (trim($fields_exclude[$tzsem_j]));
           $fields_exclude[$tzsem_j] = strtolower(trim($fields_exclude[$tzsem_j]));
        }

        $fields = array_values(array_diff($fields, $fields_exclude_org));

        $newfields = array();
        for($tzsem_j=0; $tzsem_j<count($fields); $tzsem_j++)
           if (!in_array($fields[$tzsem_j],$fields_exclude))
               $newfields[] = $fields[$tzsem_j];
        $fields = $newfields;


        $values = array();
        foreach ($tzsem_events as $tzsem_item)
        {
            $tzsem_value = array();
            if (in_array('Submission ID',$fields)) $tzsem_value[] = $tzsem_item->id;
            if (in_array('Form',$fields)) $tzsem_value[] = $this->get_option('form_name','');
            if (in_array('Time',$fields)) $tzsem_value[] = $tzsem_item->time;
            if ($this->include_user_data_csv)
                if (in_array('IP Address',$fields)) $tzsem_value[] = $tzsem_item->ipaddr;
            if (in_array('email',$fields)) $tzsem_value[] = sanitize_email($tzsem_item->notifyto);

            $last_sent_id = $tzsem_item->id;
            $tzsem_data = !empty($tzsem_item->posted_data) ? TZSEM_Stored_Data::decode_booking($tzsem_item->posted_data) : array();
            if (!is_array($tzsem_data)) { $tzsem_data=array(); }

            $end = count($fields);
            for ($tzsem_i=0; $tzsem_i<$end; $tzsem_i++)
            { //if (isset($tzsem_data[$fields[$tzsem_i]]) ){
                if (isset($tzsem_data[$fields[$tzsem_i]]))
                    $tzsem_d = $tzsem_data[$fields[$tzsem_i]];
                else if (!isset($tzsem_value[$tzsem_i]))
                    $tzsem_d = "";
                else
                    $tzsem_d = $tzsem_value[$tzsem_i];
                if (substr($fields[$tzsem_i],0,strlen('app_status_')) == 'app_status_')
                {
                   $tzsem_d = TZSEM_CSV_Booking_Fields::appointment_status( $tzsem_data, (string) $fields[$tzsem_i] );
                   if ($tzsem_d == '')
                       $tzsem_d = __('Approved','titan-zero-scheduling-enquiries-manager');
                }
                $tzsem_value[$tzsem_i] = $tzsem_d;
                unset($tzsem_data[$fields[$tzsem_i]]);
            }

            if (is_array($tzsem_data)) foreach ($tzsem_data as $tzsem_k => $tzsem_d)
                if ($tzsem_k != 'apps' && $tzsem_k != 'itemnumber' && !in_array(strtolower($tzsem_k),$fields_exclude))
                {
                   $fields[] = $tzsem_k;
                   if (substr($tzsem_k,0,strlen('app_status_')) == 'app_status_')
                   {
                       $tzsem_d = TZSEM_CSV_Booking_Fields::appointment_status( $tzsem_data, (string) $tzsem_k );
                       if ($tzsem_d == '')
                           $tzsem_d = __('Approved','titan-zero-scheduling-enquiries-manager');
                   }
                   $tzsem_value[] = $tzsem_d;
                }
            $values[] = $tzsem_value;
        }
        // The cursor is returned to the caller and stored only after the report file is written and mailed.
        $tzsem_new_last_id = $last_sent_id;


        $separator = $this->csv_separator();

        $end = count($fields);
        for ($tzsem_i=0; $tzsem_i<$end; $tzsem_i++)
        {
            $hlabel = $this->iconv("utf-8", "ISO-8859-1//TRANSLIT//IGNORE", $this->get_form_field_label($fields[$tzsem_i],$tzsem_local_form));
            $buffer .= '"'.str_replace('"','""', $this->clean_csv_value( $hlabel )).'"'.$separator;
        }
        $buffer .= "\n";
        foreach ($values as $tzsem_item)
        {
            for ($tzsem_i=0; $tzsem_i<$end; $tzsem_i++)
            {
                if (!isset($tzsem_item[$tzsem_i]))
                    $tzsem_item[$tzsem_i] = '';
                if (is_array($tzsem_item[$tzsem_i]))
                    $tzsem_item[$tzsem_i] = implode(',',$tzsem_item[$tzsem_i]);
                $tzsem_item[$tzsem_i] = $this->iconv("utf-8", "ISO-8859-1//TRANSLIT//IGNORE", $tzsem_item[$tzsem_i]);
                $buffer .= '"'.str_replace('"','""', $this->clean_csv_value( $tzsem_item[$tzsem_i] )).'"'.$separator;
            }
            $buffer .= "\n";
        }

        $this->item = $saved_item;

        return $buffer;

    }

    /**
     * WP-Cron callback for the tz_sem_reports_cron event. check_reports() is private, so this public method calls it.
     */
    public function run_scheduled_reports() {
        $this->check_reports();
    }

    private function check_reports( $skip_verification = false ) {
        global $wpdb;
        // Scheduled reports execute without a logged-in company session. Restrict both
        // global and per-calendar exports to the configured standalone owner.
        require_once __DIR__ . '/includes/class-tzsem-scoped-store.php';
        $tzsem_report_owner = (int) TZSEM_Scoped_Store::legacy_owner();
        if ( $tzsem_report_owner < 1 ) {
            return;
        }

        $last_verified = get_option( 'tz_sem_last_verified', '' );
        if ( $skip_verification || $last_verified == '' || $last_verified < gmdate("Y-m-d H:i:s", strtotime("-1 minutes")) )  // verification to don't check too fast to avoid overloading the site
        {
            update_option('tz_sem_last_verified',gmdate("Y-m-d H:i:s"));
            
            // Customer exports must never be written beneath public uploads.
            // Fail closed on hosts with no verified private temporary directory.
            $tmp_dir = realpath( get_temp_dir() );
            $site_root = realpath( ABSPATH );
            $uploads = wp_upload_dir( null, false );
            $uploads_root = realpath( $uploads['basedir'] ?? '' );
            $private_dir_ok = $tmp_dir && is_dir( $tmp_dir ) && wp_is_writable( $tmp_dir );
            foreach ( array( $site_root, $uploads_root ) as $public_root ) {
                if ( $public_root && $tmp_dir && ( $tmp_dir === $public_root || 0 === strpos( $tmp_dir, trailingslashit( $public_root ) ) ) ) {
                    $private_dir_ok = false;
                }
            }
            if ( ! $private_dir_ok ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional diagnostic log for a failed background job.
                error_log( 'Scheduling & Enquiries Manager: scheduled CSV reports skipped; no private temporary directory.' );
                return;
            }

            // global reports for all forms
            if (get_option('tz_sem_rep_enable', 'no') == 'yes' && get_option('tz_sem_rep_days', '') != '' && get_option('tz_sem_rep_emails', '') != '' )
            {
                $formid = 0;
                $verify_after = gmdate("Y-m-d H:i:s", strtotime("-".get_option('tz_sem_rep_days', '')." days"));
                $last_sent = get_option('tz_sem_last_sent'.$formid, '');
                if ($last_sent == '' || $last_sent < $verify_after)  // check if this form needs to check for a new report
                {
                    // The gate is written only after the report mail is accepted (or when there is nothing to send).
                    $tzsem_gate_value = gmdate("Y-m-d ".(get_option('tz_sem_rep_hour', '')<'10'?'0':'').get_option('tz_sem_rep_hour', '').":00:00");
                    $text = '';
                    require_once __DIR__ . '/includes/class-tzsem-scoped-store.php';
                    // Legacy global report preferences belong only to the legacy owner.
                    $report_owner = TZSEM_Scoped_Store::legacy_owner();
                    $forms = $report_owner > 0 ? $wpdb->get_results( $wpdb->prepare(
                        'SELECT id,fp_from_email,form_name,rep_days,rep_hour,rep_emails,rep_subject,rep_emailformat,rep_message,rep_enable FROM %i WHERE company_id=%d',
                        $wpdb->prefix . TZSEM_Tables::FORMS, $report_owner
                    ) ) : array();
                    if ( ! is_array( $forms ) || ! empty( $wpdb->last_error ) ) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional diagnostic log for a failed background job.
                        error_log( 'Scheduling & Enquiries Manager: global scheduled report skipped after database read failure.' );
                        return;
                    }
                    // " WHERE rep_emails<>'' AND rep_enable='yes'"
                    $attachments = array();
                    $tzsem_pending_cursors = array();
                    foreach ($forms as $tzsem_local_form)  // for each form with the reports enabled
                    {
                        $tzsem_csv_cursor = 0;
                        $csv = $this->get_records_csv($tzsem_local_form->id, $tzsem_local_form->form_name, $tzsem_csv_cursor);
                        if ($csv != '')
                        {
                            $tzsem_pending_cursors[ (int) $tzsem_local_form->id ] = $tzsem_csv_cursor;
                            $text ="- ".substr_count($csv,",\n\"").' submissions from '.$tzsem_local_form->form_name."\n";
                            $filename = tempnam( $tmp_dir, 'tzsem-' );
                            if ( false === $filename ) { continue; }
                            if ( false === file_put_contents( $filename, $csv, LOCK_EX ) ) { wp_delete_file( $filename ); continue; }
                            require_once __DIR__ . '/includes/class-tzsem-local-filesystem.php';
                            if ( ! TZSEM_Local_Filesystem::make_private( $filename ) ) { wp_delete_file( $filename ); continue; }
                            $attachments[] = $filename;
                        }
                    }
                                    
                    $is_html_rep = ('html' == get_option('tz_sem_rep_emailformat',''));
                    $html_filter = function() { return 'text/html'; };
                    if ( $is_html_rep ) { add_filter( 'wp_mail_content_type', $html_filter ); }
                    
                    $headers_rep = array();
                    $headers_rep[] = "From: \"" . get_option('tz_sem_fp_from_email','') . "\" <" . get_option('tz_sem_fp_from_email','') . ">";
                    $headers_rep[] = "X-Mailer: PHP/" . phpversion();

                    $tzsem_gate_ok = true; // nothing to send, so nothing to retry
                    if (count($attachments))
                    {
                        $tzsem_rep_sent = wp_mail( str_replace(" ","",str_replace(";",",",get_option('tz_sem_rep_emails',''))), get_option('tz_sem_rep_subject',''), get_option('tz_sem_rep_message','')."\n".$text, $headers_rep, @$attachments);
                        $tzsem_gate_ok = (bool) $tzsem_rep_sent;
                        // Advance each form's cursor only when the mail was accepted, so unsent rows are retried next run.
                        if ( $tzsem_rep_sent ) {
                            foreach ( $tzsem_pending_cursors as $tzsem_cursor_form => $tzsem_cursor_id )
                                update_option('tz_sem_last_sent_id_'.$tzsem_cursor_form, $tzsem_cursor_id);
                        }
                    }
                    // On failure the gate stays unchanged, so the next run sees the same rows and retries.
                    if ( $tzsem_gate_ok )
                        update_option('tz_sem_last_sent'.$formid, $tzsem_gate_value);
                        
                    if ( $is_html_rep ) { remove_filter( 'wp_mail_content_type', $html_filter ); }                                    
                                    
                                    
                    foreach ($attachments as $tzsem_file_path)
                        wp_delete_file($tzsem_file_path);                                      
                }
            }

            // reports for specific forms
            $forms = $wpdb->get_results( $wpdb->prepare(
                "SELECT id,form_name,fp_from_email,rep_days,rep_hour,rep_emails,rep_subject,rep_emailformat,rep_message,rep_enable FROM %i WHERE company_id=%d AND rep_emails<>'' AND rep_enable='yes'",
                $wpdb->prefix . TZSEM_Tables::FORMS,
                $tzsem_report_owner
            ) );
            if ( ! is_array( $forms ) || ! empty( $wpdb->last_error ) ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional diagnostic log for a failed background job.
                error_log( 'Scheduling & Enquiries Manager: per-form scheduled reports skipped after database read failure.' );
                return;
            }
            foreach ($forms as $tzsem_local_form)  // for each form with the reports enabled
            {
                $formid = absint( $tzsem_local_form->id );
                if ( $formid < 1 || (int) TZSEM_Scoped_Store::company_for_form( $formid ) !== $tzsem_report_owner ) {
                    continue;
                }
                $verify_after = gmdate("Y-m-d H:i:s", strtotime("-".$tzsem_local_form->rep_days." days"));
                $last_sent = get_option('tz_sem_last_sent'.$formid, '');
                if ($skip_verification || $last_sent == '' || $last_sent < $verify_after)  // check if this form needs to check for a new report
                {
                    // The gate is written only after the report mail is accepted (or when there is nothing to send).
                    $tzsem_gate_value = gmdate("Y-m-d ".($tzsem_local_form->rep_hour<'10'?'0':'').$tzsem_local_form->rep_hour.":00:00");
                    $tzsem_csv_cursor = 0;
                    $csv = $this->get_records_csv($formid, $tzsem_local_form->form_name, $tzsem_csv_cursor);
                    $tzsem_gate_ok = true; // nothing to send, so nothing to retry
                    if ($csv != '')
                    {
                        $filename = tempnam( $tmp_dir, 'tzsem-' );
                        if ( false === $filename ) { continue; }
                        if ( false === file_put_contents( $filename, $csv, LOCK_EX ) ) { wp_delete_file( $filename ); continue; }
                        require_once __DIR__ . '/includes/class-tzsem-local-filesystem.php';
                            if ( ! TZSEM_Local_Filesystem::make_private( $filename ) ) { wp_delete_file( $filename ); continue; }
                        $attachments = array( $filename );
                        
                        $is_html_frep = ('html' == $tzsem_local_form->rep_emailformat);
                        $html_filter = function() { return 'text/html'; };
                        if ( $is_html_frep ) { add_filter( 'wp_mail_content_type', $html_filter ); }
                        
                        $headers_frep = array();
                        $headers_frep[] = "From: \"" . $tzsem_local_form->fp_from_email . "\" <" . $tzsem_local_form->fp_from_email . ">";
                        $headers_frep[] = "X-Mailer: PHP/" . phpversion();

                        $tzsem_frep_sent = wp_mail( str_replace(" ","",str_replace(";",",",$tzsem_local_form->rep_emails)), $tzsem_local_form->rep_subject, $tzsem_local_form->rep_message, $headers_frep, $attachments);
                        $tzsem_gate_ok = (bool) $tzsem_frep_sent;
                        // On failure the cursor and the gate both stay unchanged, so the next run retries the same rows.
                        if ( $tzsem_frep_sent )
                            update_option('tz_sem_last_sent_id_'.$formid, $tzsem_csv_cursor);
                        if ( $tzsem_gate_ok )
                            update_option('tz_sem_last_sent'.$formid, $tzsem_gate_value);
                                
                        if ( $is_html_frep ) { remove_filter( 'wp_mail_content_type', $html_filter ); }
                        
                        foreach ( $attachments as $tzsem_file_path )
                            wp_delete_file( $tzsem_file_path );                                  
                    }
                }
            } // end foreach
        } // end if
    }  // end check_reports function


    protected function iconv( $from, $to, $text ) {
        $text = trim( $text );
        if ( strlen( $text ) > 1 && ( in_array( substr( $text, 0, 1 ), array( '=', '@', '+', '-' ), true ) ) )
        {
                $text = chr( 9 ).$text;
        }
        if ( get_option( 'TZSEM_CSV_CHARFIX', "" ) == "" && function_exists( 'iconv' ) )
            return iconv( $from, $to, $text );
        else
            return $text;
    }


    /**
     * Sanitizes an admin-written message or subject template.
     * Placeholders such as <%INFO%> are protected while the rest is cleaned.
     * $mode: 'line' (subject), 'text' (plain text body), 'html' (HTML body).
     * $value must already be unslashed.
     */
    private function tz_sem_sanitize_template_value( $value, $mode = 'text' ) {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $value        = (string) $value;
        $placeholders = array();
        $value        = preg_replace_callback(
            '/<%.*?%>/s',
            function ( $tzsem_match ) use ( &$placeholders ) {
                $tzsem_token                = '{tzsemph' . count( $placeholders ) . '}';
                $placeholders[ $tzsem_token ] = $tzsem_match[0];
                return $tzsem_token;
            },
            $value
        );
        if ( 'html' === $mode ) {
            $value = wp_kses_post( $value );
        } elseif ( 'line' === $mode ) {
            $value = sanitize_text_field( $value );
        } else {
            $value = sanitize_textarea_field( $value );
        }
        return strtr( $value, $placeholders );
    }


} // end class
