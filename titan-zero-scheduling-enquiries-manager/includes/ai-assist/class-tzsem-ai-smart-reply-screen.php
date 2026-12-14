<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned enquiry table; values are bound with prepare().
/**
 * Owner preview screen for a smart reply draft (issue #402).
 *
 * Flow: the owner opens one enquiry, sees the draft, edits it, and presses Send. Nothing is sent without that press.
 * - Tenant: the enquiry is read only with the request's company id in the WHERE clause. Another company's enquiry id reads
 *   as "not found" and cannot be sent. The recipient address comes from the stored enquiry, never from the form.
 * - Send: needs a valid nonce and the tz_sem_access capability. The text is screened again on send. The outgoing body is the
 *   owner's text only; customer text is never copied into it.
 * - Delivery: the reply is queued through TZSEM_Outbox (company-scoped records, opt-out checks). The outbox sends it on its
 *   scheduled run. A queued reply is not reported as delivered.
 * - Metering: hosted drafts use TZSEM_AI_Metered_Draft_Client with the monthly allowance. Sending is not metered.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-ai-locale.php';
require_once __DIR__ . '/class-tzsem-ai-hosted-client.php';
require_once __DIR__ . '/class-tzsem-ai-smart-reply.php';
require_once __DIR__ . '/class-tzsem-ai-smart-reply-meter.php';

/** Production usage store: one company-scoped option holding the current month's count. Lock is an add_option mutex. */
final class TZSEM_AI_Smart_Reply_Option_Usage_Store implements TZSEM_AI_Smart_Reply_Usage_Store {
    const LOCK = 'tzsem_smart_reply_usage_lock';

    public function reserve( $company, $period, $limit ) {
        if ( ! $this->lock() ) { return false; }
        $row  = $this->read( $company, $period );
        $ok   = $row['used'] < (int) $limit;
        if ( $ok ) { $row['used']++; $this->write( $company, $period, $row ); }
        $this->unlock();
        return $ok;
    }

    public function release( $company, $period ) {
        if ( ! $this->lock() ) { return; }
        $row = $this->read( $company, $period );
        $row['used'] = max( 0, $row['used'] - 1 );
        $this->write( $company, $period, $row );
        $this->unlock();
    }

    public function used( $company, $period ) {
        return $this->read( $company, $period )['used'];
    }

    private function read( $company, $period ) {
        $stored = TZSEM_Scoped_Store::get( TZSEM_AI_Smart_Reply_Meter::USAGE_KEY, array(), $company );
        if ( ! is_array( $stored ) || ( $stored['period'] ?? '' ) !== $period ) { return array( 'period' => $period, 'used' => 0 ); }
        return array( 'period' => $period, 'used' => max( 0, (int) ( $stored['used'] ?? 0 ) ) );
    }

    private function write( $company, $period, array $row ) {
        TZSEM_Scoped_Store::update( TZSEM_AI_Smart_Reply_Meter::USAGE_KEY, array( 'period' => $period, 'used' => (int) $row['used'] ), $company );
    }

    private function lock() {
        for ( $attempt = 0; $attempt < 2; $attempt++ ) {
            if ( add_option( self::LOCK, time(), '', 'no' ) ) { return true; }
            $taken = (int) get_option( self::LOCK, 0 );
            if ( $taken > 0 && time() - $taken <= 10 ) { return false; }
            delete_option( self::LOCK );
        }
        return false;
    }

    private function unlock() {
        delete_option( self::LOCK );
    }
}

final class TZSEM_AI_Smart_Reply_Screen {
    const PAGE          = 'tz-fd-smart-reply';
    const SEND_ACTION   = 'tzsem_smart_reply_send';
    const SEND_NONCE    = 'tzsem_smart_reply_send';
    const NONCE_FIELD   = 'tzsem_smart_reply_nonce';
    const TEMPLATE_KEYS = array( 'acknowledge', 'request_details' );

    public static function register() {
        add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 15 );
        add_action( 'admin_post_' . self::SEND_ACTION, array( __CLASS__, 'handle_send' ) );
    }

    /** Hidden page (no menu entry). Opened from an enquiry row. */
    public static function add_page() {
        add_submenu_page(
            null,
            __( 'Draft reply', 'titan-zero-scheduling-enquiries-manager' ),
            __( 'Draft reply', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_AI_Smart_Reply::DRAFT_CAPABILITY,
            self::PAGE,
            array( __CLASS__, 'render_page' )
        );
    }

    /** Link to the preview for one enquiry. */
    public static function preview_url( $enquiry_id ) {
        return admin_url( 'admin.php?page=' . self::PAGE . '&enquiry=' . absint( $enquiry_id ) );
    }

    /**
     * Enquiry for one company, or null. The company filter is part of the query, so another company's enquiry reads as
     * not found. $fetch is injectable for tests; the default runs the company-scoped query.
     */
    public static function find_enquiry( $company, $enquiry_id, $fetch = null ) {
        $company = absint( $company );
        $id      = absint( $enquiry_id );
        if ( $company < 1 || $id < 1 ) { return null; }
        if ( null === $fetch ) { $fetch = array( __CLASS__, 'fetch_enquiry' ); }
        $row = call_user_func( $fetch, $company, $id );
        return is_array( $row ) && (int) ( $row['company_id'] ?? 0 ) === $company && (int) ( $row['id'] ?? 0 ) === $id ? $row : null;
    }

    /** Production fetch: company id and enquiry id both in the WHERE clause. */
    public static function fetch_enquiry( $company, $id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT id, company_id, name, email, enquiry, received_utc FROM %i WHERE id = %d AND company_id = %d',
            $wpdb->prefix . TZSEM_Tables::ENQUIRIES, $id, $company
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    /**
     * Knowledge builder source ids that make a published entry the approved business name or the approved opening hours
     * (#400 T6: smart reply facts come from approved knowledge builder entries only, and a draft is blocked without them).
     */
    const FACT_SOURCES = array( 'business' => 'business_name', 'hours' => 'opening_hours' );

    /** Longest fact value taken from an entry; a longer answer is cut, not refused. */
    const MAX_FACT_CHARS = 300;

    /**
     * Approved facts for the draft, read from this company's published knowledge builder entries only (#400 T6). The
     * business profile and the setup wizard's hours setting are not read. A fact with no published entry is '', and the
     * draft and the send are then blocked.
     */
    public static function facts_for( $company ) {
        $company = (int) $company;
        if ( $company < 1 ) { return self::facts_from_entries( array() ); }
        if ( ! class_exists( 'TZSEM_Ai_Knowledge_Builder' ) ) {
            $kb = dirname( __DIR__ ) . '/class-tzsem-ai-knowledge-builder.php';
            if ( is_readable( $kb ) ) { require_once $kb; }
        }
        $entries = class_exists( 'TZSEM_Ai_Knowledge_Builder' ) ? TZSEM_Ai_Knowledge_Builder::published( $company ) : array();
        return self::facts_from_entries( $entries );
    }

    /**
     * Pure. Maps published knowledge builder entries to the two smart reply facts. An entry supplies a fact when its source
     * list holds that fact's id (FACT_SOURCES); the fact is the entry's answer as plain text. When several entries supply
     * the same fact, the most recently updated one is used. Entries that are not published (status other than
     * 'published', when a status is present) are ignored, so a draft or an archived entry never supplies a fact.
     */
    public static function facts_from_entries( array $entries ) {
        $out  = array( 'business' => '', 'hours' => '' );
        $when = array( 'business' => -1, 'hours' => -1 );
        foreach ( $entries as $entry ) {
            if ( ! is_array( $entry ) || ! isset( $entry['answer'], $entry['sources'] ) || ! is_array( $entry['sources'] ) ) { continue; }
            if ( isset( $entry['status'] ) && 'published' !== $entry['status'] ) { continue; }
            $value = self::fact_text( $entry['answer'] );
            if ( '' === $value ) { continue; }
            $updated = (int) ( $entry['updated'] ?? 0 );
            foreach ( self::FACT_SOURCES as $fact => $source ) {
                if ( in_array( $source, array_map( 'strval', $entry['sources'] ), true ) && $updated > $when[ $fact ] ) {
                    $out[ $fact ]  = $value;
                    $when[ $fact ] = $updated;
                }
            }
        }
        return $out;
    }

    /** Plain text of an entry answer: no markup or control bytes, spaces collapsed, no trailing full stop, capped. */
    private static function fact_text( $text ) {
        $text = preg_replace( '/<[^>]*>?/', '', (string) $text );
        $text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $text );
        $text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
        $text = rtrim( $text, '. ' );
        return mb_substr( $text, 0, self::MAX_FACT_CHARS, 'UTF-8' );
    }

    /**
     * Send core, no WordPress calls. Order: nonce, capability, company, enquiry lookup (company-scoped), address, body screen,
     * queue. Returns status: queued, bad_nonce, forbidden, no_company, not_found, no_email, rejected, failed.
     *
     * @param callable $fetch fn( $company, $id ) => row|null
     * @param callable $queue fn( $email, $body ) => reference string or '' when refused
     */
    public static function send_for( array $caps, $nonce_ok, $company, $enquiry_id, $body, array $facts, callable $fetch, callable $queue ) {
        if ( true !== $nonce_ok ) { return array( 'status' => 'bad_nonce' ); }
        if ( ! TZSEM_AI_Smart_Reply::can_draft( $caps ) ) { return array( 'status' => 'forbidden' ); }
        $company = absint( $company );
        if ( $company < 1 ) { return array( 'status' => 'no_company' ); }
        $row = self::find_enquiry( $company, $enquiry_id, $fetch );
        if ( null === $row ) { return array( 'status' => 'not_found' ); }
        $email = isset( $row['email'] ) && is_string( $row['email'] ) ? trim( $row['email'] ) : '';
        if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) { return array( 'status' => 'no_email' ); }
        if ( null === self::facts_missing_check( $facts ) ) { return array( 'status' => 'blocked' ); }
        $clean = TZSEM_AI_Locale::clean_text( (string) $body );
        if ( null === $clean || ! TZSEM_AI_Smart_Reply::screen( $clean, $facts ) ) { return array( 'status' => 'rejected' ); }
        $ref = call_user_func( $queue, $email, $clean );
        if ( ! is_string( $ref ) || '' === $ref ) { return array( 'status' => 'failed' ); }
        return array( 'status' => 'queued', 'ref' => $ref );
    }

    /** Returns true when both approved facts are set, otherwise null. */
    private static function facts_missing_check( array $facts ) {
        return ( isset( $facts['business'], $facts['hours'] ) && '' !== trim( (string) $facts['business'] ) && '' !== trim( (string) $facts['hours'] ) ) ? true : null;
    }

    /** Admin-post: the send button. Nonce and capability are checked before any data is read. */
    public static function handle_send() {
        $caps    = array( TZSEM_AI_Smart_Reply::DRAFT_CAPABILITY => current_user_can( TZSEM_AI_Smart_Reply::DRAFT_CAPABILITY ) );
        $nonce   = isset( $_POST[ self::NONCE_FIELD ] ) ? wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::SEND_NONCE ) : false;
        $company = (int) TZSEM_Scoped_Store::company_id(); // company only from the request context, never from the form
        $id      = isset( $_POST['enquiry'] ) ? absint( wp_unslash( $_POST['enquiry'] ) ) : 0;
        $body    = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : '';
        $confirm = isset( $_POST['confirm_send'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['confirm_send'] ) );
        if ( ! $confirm ) {
            $result = array( 'status' => 'not_confirmed' );
        } else {
            $result = self::send_for( $caps, (bool) $nonce, $company, $id, $body, self::facts_for( $company ),
                array( __CLASS__, 'fetch_enquiry' ),
                static function ( $email, $text ) {
                    return (string) TZSEM_Outbox::queue( 'email', $email, $text, 0, 'smart_reply' );
                }
            );
        }
        if ( isset( $result['status'] ) && 'queued' === $result['status'] && class_exists( 'TZSEM_Local_Audit' ) ) {
            // Best effort: the reply is already queued, so an audit failure is not reported as a send failure.
            TZSEM_Local_Audit::insert( $company, (int) get_current_user_id(), 'user', array(
                'plugin' => 'titan-zero-scheduling-enquiries-manager', 'action' => 'enquiry.smart_reply_queued', 'entity' => 'enquiry', 'entity_id' => $id,
                'summary' => __( 'Owner-approved reply queued to send.', 'titan-zero-scheduling-enquiries-manager' ),
            ) );
        }
        if ( isset( $result['status'] ) && 'queued' === $result['status'] && class_exists( 'TZSEM_Enquiry_Outcomes' ) ) {
            // A queued owner-approved reply is a logged reply: the first one sets the enquiry's first-response time (D2).
            TZSEM_Enquiry_Outcomes::record_first_response( $company, $id );
        }
        $status = isset( $result['status'] ) ? sanitize_key( $result['status'] ) : 'failed';
        wp_safe_redirect( add_query_arg( array( 'enquiry' => $id, 'smart_reply' => $status ), admin_url( 'admin.php?page=' . self::PAGE ) ) );
        exit;
    }

    /** Admin page: the draft for one enquiry in one editable form with the Send button. Nothing is sent until Send is pressed. */
    public static function render_page() {
        if ( ! current_user_can( TZSEM_AI_Smart_Reply::DRAFT_CAPABILITY ) ) {
            wp_die( esc_html__( 'You do not have permission to open this page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only notice and template choice; edits are checked below.
        $enquiry_id = isset( $_GET['enquiry'] ) ? absint( wp_unslash( $_GET['enquiry'] ) ) : 0;
        $notice     = isset( $_GET['smart_reply'] ) ? sanitize_key( wp_unslash( $_GET['smart_reply'] ) ) : '';
        $template   = isset( $_GET['template'] ) ? sanitize_key( wp_unslash( $_GET['template'] ) ) : 'acknowledge';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $template, self::TEMPLATE_KEYS, true ) ) { $template = 'acknowledge'; }
        $company = (int) TZSEM_Scoped_Store::company_id();

        echo '<div class="wrap tzsem-smart-reply">';
        echo '<h1>' . esc_html__( 'Draft reply', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
        echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . TZSEM_Admin_Menu::ENQUIRIES ) ) . '">' . esc_html__( 'Back to enquiries', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
        echo '<p class="description">' . esc_html__( 'This is a draft for you to check and edit. It is not sent until you press Send. Sending queues the reply to the customer\'s email address on the enquiry.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        self::render_notice( $notice );

        $row = ( $company > 0 && $enquiry_id > 0 ) ? self::find_enquiry( $company, $enquiry_id ) : null;
        if ( null === $row ) {
            echo '<p>' . esc_html__( 'Enquiry not found.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
            return;
        }

        $facts = self::facts_for( $company );
        $draft = self::build_draft( $company, $row, $facts, $template );

        self::render_enquiry( $row );
        self::render_template_choice( $enquiry_id, $template );

        if ( 'blocked' === $draft['status'] ) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Approve a knowledge entry for your business name and one for your opening hours first. Nothing can be drafted or sent until then.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div></div>';
            return;
        }
        // One form: the owner edits the text in the box and presses Send. The send handler screens exactly what is in the box.
        $can_send = '' !== (string) $row['email'];
        echo '<h2>' . esc_html__( 'Draft text', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p><strong>' . esc_html__( 'Source', 'titan-zero-scheduling-enquiries-manager' ) . ':</strong> ' . esc_html( 'hosted' === $draft['source'] ? __( 'hosted draft (checked)', 'titan-zero-scheduling-enquiries-manager' ) : __( 'local template', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr( self::SEND_ACTION ) . '" />';
        echo '<input type="hidden" name="enquiry" value="' . (int) $enquiry_id . '" />';
        wp_nonce_field( self::SEND_NONCE, self::NONCE_FIELD );
        echo '<label for="tzsem-smart-reply-body">' . esc_html__( 'Reply text (you can edit it)', 'titan-zero-scheduling-enquiries-manager' ) . '</label>';
        echo '<textarea id="tzsem-smart-reply-body" name="body" rows="8" class="large-text" maxlength="' . (int) TZSEM_AI_Smart_Reply::MAX_BODY_CHARS . '">' . esc_textarea( $draft['body'] ) . '</textarea>';
        if ( $can_send ) {
            echo '<p><label><input type="checkbox" name="confirm_send" value="1" required /> ' . esc_html__( 'I have read this reply and want to send it to the customer.', 'titan-zero-scheduling-enquiries-manager' ) . '</label></p>';
            echo '<p><button class="button button-primary" type="submit">' . esc_html__( 'Send reply', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p>';
        } else {
            echo '<p>' . esc_html__( 'This enquiry has no email address, so the reply cannot be sent.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }
        echo '</form></div>';
    }

    /** Local template draft, or hosted draft through the metered client when a hosted connection is available. */
    private static function build_draft( $company, array $row, array $facts, $template ) {
        $hosted = null;
        if ( class_exists( 'TZSEM_Hosted_AI_Connector' ) && TZSEM_Hosted_AI_Connector::is_available() ) {
            $hosted = new TZSEM_AI_Metered_Draft_Client(
                new TZSEM_AI_Hosted_Gateway(),
                new TZSEM_AI_Smart_Reply_Option_Usage_Store(),
                $company,
                TZSEM_AI_Smart_Reply_Meter::monthly_allowance(),
                TZSEM_AI_Smart_Reply_Meter::period()
            );
        }
        return TZSEM_AI_Smart_Reply::build( array( 'name' => (string) $row['name'], 'enquiry' => (string) $row['enquiry'] ), $facts, $template, $hosted );
    }

    private static function render_enquiry( array $row ) {
        echo '<h2>' . esc_html__( 'Enquiry', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p>' . esc_html( (string) $row['name'] ) . ' · ' . esc_html( (string) $row['received_utc'] ) . ' UTC</p>';
        // Customer text is shown as a quote for the owner only. It never goes into the outgoing body.
        echo '<pre class="tzsem-smart-reply-quote" style="white-space:pre-wrap">' . esc_html( TZSEM_AI_Smart_Reply::quote( (string) $row['enquiry'] ) ) . '</pre>';
    }

    private static function render_template_choice( $enquiry_id, $template ) {
        echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" /><input type="hidden" name="enquiry" value="' . (int) $enquiry_id . '" />';
        echo '<label for="tzsem-smart-reply-template">' . esc_html__( 'Template', 'titan-zero-scheduling-enquiries-manager' ) . '</label> <select id="tzsem-smart-reply-template" name="template">';
        foreach ( self::TEMPLATE_KEYS as $key ) {
            echo '<option value="' . esc_attr( $key ) . '"' . selected( $template, $key, false ) . '>' . esc_html( str_replace( '_', ' ', ucfirst( $key ) ) ) . '</option>';
        }
        echo '</select> <button class="button" type="submit">' . esc_html__( 'Show draft', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
    }

    private static function render_notice( $status ) {
        $messages = array(
            'queued'        => array( 'success', __( 'Reply queued. It will be sent on the next outbox run.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'not_confirmed' => array( 'error', __( 'Tick the box to confirm before sending.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'bad_nonce'     => array( 'error', __( 'The form expired. Reload the page and try again.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'forbidden'     => array( 'error', __( 'You are not allowed to send replies.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'no_company'    => array( 'error', __( 'No company is selected.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'not_found'     => array( 'error', __( 'Enquiry not found.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'no_email'      => array( 'error', __( 'This enquiry has no valid email address.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'blocked'       => array( 'error', __( 'Add your business name and opening hours first.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'rejected'      => array( 'error', __( 'The text was not accepted. Remove email addresses, phone numbers, promises or discounts and try again.', 'titan-zero-scheduling-enquiries-manager' ) ),
            'failed'        => array( 'error', __( 'The reply could not be queued. The customer may have opted out.', 'titan-zero-scheduling-enquiries-manager' ) ),
        );
        if ( ! isset( $messages[ $status ] ) ) { return; }
        echo '<div class="notice notice-' . esc_attr( $messages[ $status ][0] ) . ' inline"><p>' . esc_html( $messages[ $status ][1] ) . '</p></div>';
    }
}
