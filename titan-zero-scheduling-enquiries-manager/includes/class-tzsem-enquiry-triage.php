<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom tables. Live transactional data must not be served from cache; values are bound with prepare() or %i placeholders.
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-enquiry-triage-rules.php';
require_once __DIR__ . '/class-tzsem-request-value.php';
require_once __DIR__ . '/class-tzsem-transaction-storage.php';
require_once __DIR__ . '/class-tzsem-local-audit.php';

/**
 * Stores and shows the deterministic triage result for each enquiry (tz_enquiry_triage).
 *
 * The enquiry row itself is never changed or deleted by triage. A spam hold is a review flag: the enquiry keeps its
 * status and stays in the Enquiries list. Admins restore or confirm it there. Every write is company scoped, and the
 * admin changes are audited in the same transaction. Failures to triage never block an enquiry from being saved.
 */
final class TZSEM_Enquiry_Triage {

    const ACTION      = 'tz_sem_enquiry_triage';
    const NONCE       = 'tz_sem_enquiry_triage';
    const NONCE_FIELD = 'tz_sem_enquiry_triage_nonce';
    const SCHEMA_OPTION = 'tzsem_enquiry_triage_schema';
    const SCHEMA_VERSION = '1';
    const OPS         = array( 'restore_spam', 'confirm_spam', 'override_urgent', 'override_normal', 'clear_override' );

    const SETTING_ACTION      = 'tz_sem_urgent_alert_setting';
    const SETTING_NONCE       = 'tz_sem_urgent_alert_setting';
    const SETTING_NONCE_FIELD = 'tz_sem_urgent_alert_setting_nonce';

    public static function register() {
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_action' ) );
        add_action( 'admin_post_' . self::SETTING_ACTION, array( __CLASS__, 'handle_alert_setting' ) );
    }

    /** Site-wide mail opt-in belongs to the WordPress administrator, not a generic operational staff role. */
    public static function can_manage_alert_setting() {
        return current_user_can( 'manage_options' ) && current_user_can( 'tz_sem_access' );
    }

    /** Admin-post: saves the administrator's urgent-alert opt-in. Exact POST, POST nonce and value. */
    public static function handle_alert_setting() {
        if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/' ) ) ) : false ) ) {
            wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! self::can_manage_alert_setting() ) { wp_die( esc_html__( 'You do not have permission to do this.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        $nonce = isset( $_POST[self::SETTING_NONCE_FIELD] ) && is_string( $_POST[self::SETTING_NONCE_FIELD] ) ? filter_var( wp_unslash( $_POST[self::SETTING_NONCE_FIELD] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[a-f0-9]{10}\z/' ) ) ) : false; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately below.
        if ( false === $nonce || ! wp_verify_nonce( $nonce, self::SETTING_NONCE ) ) {
            wp_die( esc_html__( 'This settings form expired. Reload the Enquiries page.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        $posted = isset( $_POST['urgent_alert'] ) && is_string( $_POST['urgent_alert'] ) ? filter_var( wp_unslash( $_POST['urgent_alert'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[01]\z/' ) ) ) : false;
        if ( false === $posted ) { wp_die( esc_html__( 'Invalid alert setting.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) ); }
        $value = TZSEM_Enquiry_Triage_Rules::alert_setting_from_request( $posted );
        $actor = (int) get_current_user_id();
        try { $revision = bin2hex( random_bytes( 16 ) ); } catch ( Throwable $e ) { $revision = ''; }
        $record = $actor > 0 && '' !== $revision ? wp_json_encode( array( 'version' => 1, 'enabled' => $value, 'administrator_id' => $actor, 'confirmed_at' => time(), 'revision' => $revision ) ) : false;
        // One authoritative marker contains both consent and enabled state. The old scalar is never consent.
        if ( ! is_string( $record ) ) { wp_die( esc_html__( 'The alert setting could not be saved. Reload the Enquiries page and try again.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) ); }
        update_option( self::ALERT_ADMIN_OPTION, $record, false );
        $saved = $record === self::fresh_alert_option( self::ALERT_ADMIN_OPTION );
        if ( $saved && '0' === $value ) {
            // A disabled marker takes effect first. Clear the old setting only on this explicit administrator action,
            // so rollback to an older plugin cannot unknowingly restart the previous scalar opt-in.
            update_option( self::ALERT_OPTION, '0', false );
            $saved = '0' === self::fresh_alert_option( self::ALERT_OPTION ) && $record === self::fresh_alert_option( self::ALERT_ADMIN_OPTION );
        }
        if ( ! $saved ) { wp_die( esc_html__( 'The alert setting could not be saved. Reload the Enquiries page and try again.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 503 ) ); }
        // Show the actual current confirmation state after redirect, not a forgeable success query flag.
        wp_safe_redirect( admin_url( 'admin.php?page=' . TZSEM_Admin_Menu::ENQUIRIES ) );
        exit;
    }

    /** Checkbox form for the administrator's urgent-alert opt-in; no staff control or sitewide setting read. */
    public static function alert_setting_html() {
        if ( ! self::can_manage_alert_setting() ) { return ''; }
        $on = false !== self::alert_consent_snapshot();
        $notice = ! $on && '1' === get_option( self::ALERT_OPTION, '0' ) ? '<p class="description">' . esc_html__( 'Previous alert settings could not be verified as administrator consent. Urgent email alerts are paused until a site administrator confirms this setting again.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>' : '';
        return $notice . '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tzsem-urgent-alert-setting">'
            . '<input type="hidden" name="action" value="' . esc_attr( self::SETTING_ACTION ) . '" />'
            . wp_nonce_field( self::SETTING_NONCE, self::SETTING_NONCE_FIELD, true, false )
            . '<input type="hidden" name="urgent_alert" value="0" />'
            . '<label><input type="checkbox" name="urgent_alert" value="1"' . checked( $on, true, false ) . ' /> '
            . esc_html__( 'Email the site admin when an enquiry is marked urgent by rule (at most one email every 15 minutes). The email gives the enquiry id and reasons only.', 'titan-zero-scheduling-enquiries-manager' )
            . '</label> <button class="button" type="submit">' . esc_html__( 'Save alert setting', 'titan-zero-scheduling-enquiries-manager' ) . '</button></form>';
    }

    private static function table() {
        return TZSEM_Tables::name( TZSEM_Tables::ENQUIRY_TRIAGE );
    }

    private static function enquiries_table() {
        return TZSEM_Tables::name( TZSEM_Tables::ENQUIRIES );
    }

    /** Creates tz_enquiry_triage once per site. Idempotent, so it also covers installs that predate this version. */
    public static function ensure_table() {
        if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION ) ) { return true; }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $table   = self::table();
        dbDelta( "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            company_id bigint(20) unsigned NOT NULL DEFAULT 0,
            enquiry_id bigint(20) unsigned NOT NULL DEFAULT 0,
            primary_intent varchar(20) NOT NULL DEFAULT 'general',
            intents varchar(190) NOT NULL DEFAULT '',
            urgency varchar(10) NOT NULL DEFAULT 'normal',
            urgency_reasons varchar(190) NOT NULL DEFAULT '',
            urgency_override varchar(10) NOT NULL DEFAULT '',
            spam_state varchar(12) NOT NULL DEFAULT 'none',
            spam_score smallint(5) unsigned NOT NULL DEFAULT 0,
            spam_signals varchar(190) NOT NULL DEFAULT '',
            duplicate_of varchar(20) NOT NULL DEFAULT '',
            signature char(64) NOT NULL DEFAULT '',
            ip_hash char(64) NOT NULL DEFAULT '',
            route varchar(30) NOT NULL DEFAULT '',
            quote_draft text NULL,
            state_by bigint(20) unsigned NOT NULL DEFAULT 0,
            state_at datetime NULL,
            created datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY company_enquiry (company_id, enquiry_id),
            KEY company_signature (company_id, signature),
            KEY company_ip (company_id, ip_hash)
        ) {$charset};" );
        update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
        return true;
    }

    /**
     * Triage one newly stored enquiry. Never throws. Returns the triage array, or false when triage was not stored.
     * The enquiry row is already saved, so a failure here only leaves the enquiry untriaged.
     */
    public static function record_safely( $company_id, $enquiry_id, $text, $email, $ip_hash ) {
        try {
            return self::record( $company_id, $enquiry_id, $text, $email, $ip_hash );
        } catch ( Throwable $e ) {
            return false;
        }
    }

    /** Option holding one company's intent => queue map. Empty by default, so routing is unchanged until it is set. */
    const ROUTE_RULES_OPTION = 'tz_sem_enquiry_route_rules';

    /**
     * Returns the company's saved intent => queue map. Only a plain array is used; the rules class drops any intent or
     * queue outside its allowlists, so a malformed saved value can only fall back to the default routes.
     */
    public static function route_rules( $company_id ) {
        if ( ! class_exists( 'TZSEM_Scoped_Store', false ) ) { return array(); }
        $saved = TZSEM_Scoped_Store::get( self::ROUTE_RULES_OPTION, array(), $company_id );
        return is_array( $saved ) ? $saved : array();
    }

    public static function record( $company_id, $enquiry_id, $text, $email, $ip_hash ) {
        global $wpdb;
        $company_id = TZSEM_Request_Value::id( $company_id );
        $enquiry_id = TZSEM_Request_Value::id( $enquiry_id );
        if ( ! $company_id || ! $enquiry_id ) { return false; }
        self::ensure_table();
        $now = time();
        $ip_hash = preg_match( '/^[a-f0-9]{64}$/D', (string) $ip_hash ) ? (string) $ip_hash : '';

        // Priors: this company's enquiries in the last 24 hours, excluding this one. Tenant scope is in the WHERE clause.
        $since = wp_date( 'Y-m-d H:i:s', $now - TZSEM_Enquiry_Triage_Rules::DUPLICATE_WINDOW );
        $rows  = $wpdb->get_results( $wpdb->prepare(
            'SELECT e.id, e.email, e.enquiry, e.created, t.ip_hash FROM %i e LEFT JOIN %i t ON t.enquiry_id = e.id AND t.company_id = e.company_id WHERE e.company_id = %d AND e.id <> %d AND e.created >= %s ORDER BY e.id DESC LIMIT %d',
            self::enquiries_table(), self::table(), $company_id, $enquiry_id, $since, TZSEM_Enquiry_Triage_Rules::MAX_PRIORS
        ) );
        $tz     = wp_timezone();
        $priors = array();
        foreach ( (array) $rows as $r ) {
            $dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $r->created, $tz );
            $priors[] = array(
                'signature' => TZSEM_Enquiry_Triage_Rules::signature( (string) $r->enquiry ),
                'tokens'    => TZSEM_Enquiry_Triage_Rules::tokens( (string) $r->enquiry ),
                'email'     => (string) $r->email,
                'ip_hash'   => (string) $r->ip_hash,
                'ts'        => $dt ? $dt->getTimestamp() : 0,
            );
        }

        $result = TZSEM_Enquiry_Triage_Rules::evaluate( (string) $text, (string) $email, $ip_hash, $now, $priors, null, (int) wp_date( 'Y', $now ), self::route_rules( $company_id ) );
        $draft  = $result['quote_draft'];
        $spam   = $result['spam'];

        $ok = $wpdb->insert( self::table(), array(
            'company_id'       => $company_id,
            'enquiry_id'       => $enquiry_id,
            'primary_intent'   => $result['primary_intent'],
            'intents'          => substr( implode( ',', $result['intents'] ), 0, 190 ),
            'urgency'          => $result['urgency'],
            'urgency_reasons'  => substr( implode( ',', $result['urgency_reasons'] ), 0, 190 ),
            'urgency_override' => '',
            'spam_state'       => $spam['hold'] ? 'held' : 'none',
            'spam_score'       => (int) $spam['score'],
            'spam_signals'     => substr( implode( ',', $spam['signals'] ), 0, 190 ),
            'duplicate_of'     => (string) $spam['duplicate_of'],
            'signature'        => (string) $result['signature'],
            'ip_hash'          => $ip_hash,
            'route'            => $result['route'],
            'quote_draft'      => null === $draft ? null : wp_json_encode( $draft ),
            'state_by'         => 0,
            'state_at'         => null,
            'created'          => current_time( 'mysql' ),
        ) );
        if ( ! $ok ) { return false; }

        // Audit trace for rule outcomes that change what an admin sees. The system is the actor; no text is written.
        if ( $spam['hold'] ) { self::audit( $company_id, $enquiry_id, 0, 'system', 'enquiry.spam_held', 'Held for spam review: ' . implode( ', ', $spam['signals'] ) ); }
        if ( 'urgent' === $result['urgency'] ) { self::audit( $company_id, $enquiry_id, 0, 'system', 'enquiry.urgent', 'Urgent by rule: ' . implode( ', ', $result['urgency_reasons'] ) ); }
        self::maybe_alert( $company_id, $enquiry_id, $result['urgency'], $result['urgency_reasons'], $now );
        return $result;
    }

    /** Legacy setting retained for compatibility, never accepted as administrator consent by this version. */
    const ALERT_OPTION = 'tz_sem_urgent_alert_enabled';
    const ALERT_ADMIN_OPTION = 'tzsem_urgent_alert_admin_consent_v1';

    /** Fresh exact option bytes, not persistent/request-cache data or option filters. Null absent; false read failure. */
    private static function fresh_alert_option( $name ) {
        if ( ! in_array( $name, array( self::ALERT_ADMIN_OPTION, self::ALERT_OPTION ), true ) ) { return false; }
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) { return false; }
        // The current blog's options table is a trusted identifier bound via %i; the name is allowlisted above
        // and bound via %s. A fresh DB read is required: stale object-cache state must never authorize mail.
        try { $raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $name ) ); }
        catch ( Throwable $e ) { return false; }
        return empty( $wpdb->last_error ) && ( null === $raw || is_string( $raw ) ) ? $raw : false;
    }

    /** Active administrator consent is exactly the new individual JSON marker, never an old scalar or truthy cast. */
    private static function alert_consent_snapshot() {
        $raw = self::fresh_alert_option( self::ALERT_ADMIN_OPTION );
        if ( ! is_string( $raw ) || strlen( $raw ) > 512 ) { return false; }
        $record = json_decode( $raw, true );
        if ( ! is_array( $record ) || count( $record ) !== 5 || 1 !== ( $record['version'] ?? null ) || '1' !== ( $record['enabled'] ?? null ) ||
            ! is_int( $record['administrator_id'] ?? null ) || $record['administrator_id'] < 1 || ! is_int( $record['confirmed_at'] ?? null ) ||
            $record['confirmed_at'] < 1 || $record['confirmed_at'] > time() || ! is_string( $record['revision'] ?? null ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $record['revision'] ) ) { return false; }
        // Only our canonical encoder output is consent; duplicate JSON keys or alternate encodings are not.
        if ( wp_json_encode( $record ) !== $raw ) { return false; }
        return $raw;
    }

    /**
     * Sends one admin email for an urgent enquiry when the administrator has opted in and the window allows it.
     * The email names the enquiry id and reasons only. It never repeats the enquiry text or contact details.
     */
    private static function maybe_alert( $company_id, $enquiry_id, $urgency, array $reasons, $now ) {
        $option_key = 'tz_sem_urgent_alert_last_' . (int) $company_id;
        $last       = get_option( $option_key, null );
        $consent = self::alert_consent_snapshot();
        $decision   = TZSEM_Enquiry_Triage_Rules::alert_decision( false !== $consent, $urgency, null === $last ? null : (int) $last, $now );
        if ( ! $decision['send'] ) { return false; }
        $to = sanitize_email( (string) get_option( 'admin_email', '' ) );
        if ( '' === $to || ! is_email( $to ) ) { return false; }
        // Reserve the attempt before handing off to mail. A successful or uncertain handoff
        // must not let another concurrent enquiry repeat the attempt inside this window.
        // The accepted legacy timestamp remains a guard across upgrades.
        require_once __DIR__ . '/class-tzsem-rate-limit.php';
        if ( ! TZSEM_Rate_Limit::allow( 'urgent-enquiry-alert|' . (int) $company_id, 1, TZSEM_Enquiry_Triage_Rules::ALERT_WINDOW ) ) {
            return false;
        }
        $subject = __( 'Urgent enquiry received', 'titan-zero-scheduling-enquiries-manager' );
        $body    = sprintf(
            /* translators: 1: enquiry id, 2: comma separated reasons. */
            __( "An enquiry (id %1\$d) was marked urgent by rule: %2\$s.\nOpen the Enquiries screen to review it.", 'titan-zero-scheduling-enquiries-manager' ),
            (int) $enquiry_id,
            implode( ', ', $reasons )
        );
        // Consent may have been revoked or replaced while preparing the notice. Re-read the exact live marker
        // after reservation, immediately before handoff; a changed marker consumes the attempt but sends nothing.
        // Already-admitted mail racing a subsequent administrator change cannot be recalled; never auto-retry.
        $fresh = self::alert_consent_snapshot();
        if ( false === $fresh || ! hash_equals( $consent, $fresh ) ) { return false; }
        $sent = wp_mail( $to, $subject, $body );
        if ( $sent ) { update_option( $option_key, (int) $now, false ); }
        return (bool) $sent;
    }

    /** Writes one audit row. Returns false when the audit could not be written. */
    private static function audit( $company_id, $enquiry_id, $actor, $actor_type, $action, $summary ) {
        if ( ! class_exists( 'TZSEM_Local_Audit' ) || ! method_exists( 'TZSEM_Local_Audit', 'insert' ) ) { return false; }
        try {
            return true === TZSEM_Local_Audit::insert( (int) $company_id, (int) $actor, $actor_type, array(
                'plugin' => 'titan-zero-scheduling-enquiries-manager', 'action' => $action, 'entity' => 'enquiry', 'entity_id' => (int) $enquiry_id,
                'summary' => substr( $summary, 0, 250 ),
            ) );
        } catch ( Throwable $e ) {
            return false;
        }
    }

    /** Triage rows for the given enquiries, keyed by enquiry id. Company scoped; empty on failure. */
    public static function map_for_company( $company_id, array $enquiry_ids ) {
        global $wpdb;
        $company_id = TZSEM_Request_Value::id( $company_id );
        $ids = array_values( array_filter( array_map( array( 'TZSEM_Request_Value', 'id' ), $enquiry_ids ) ) );
        if ( ! $company_id || ! $ids ) { return array(); }
        self::ensure_table();
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders holds only '%d' tokens, one per id, so the IN list stays prepared.
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the sniff cannot see the array_merge() replacement list; %i (table) and one %d per id match the arguments exactly.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM %i WHERE company_id = %d AND enquiry_id IN ({$placeholders})",
            array_merge( array( self::table(), $company_id ), $ids )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $map = array();
        foreach ( (array) $rows as $r ) { $map[ (int) $r->enquiry_id ] = $r; }
        return $map;
    }

    /** Human label for the primary intent. */
    public static function intent_label( $intent ) {
        $labels = array(
            'spam'            => __( 'Possible spam', 'titan-zero-scheduling-enquiries-manager' ),
            'complaint'       => __( 'Complaint', 'titan-zero-scheduling-enquiries-manager' ),
            'cancel'          => __( 'Cancellation', 'titan-zero-scheduling-enquiries-manager' ),
            'quote'           => __( 'Quote request', 'titan-zero-scheduling-enquiries-manager' ),
            'booking'         => __( 'Booking', 'titan-zero-scheduling-enquiries-manager' ),
            'service_request' => __( 'Service request', 'titan-zero-scheduling-enquiries-manager' ),
            'general'         => __( 'General', 'titan-zero-scheduling-enquiries-manager' ),
        );
        return isset( $labels[ $intent ] ) ? $labels[ $intent ] : $labels['general'];
    }

    /**
     * Triage summary and admin actions for one enquiry row, for the existing Enquiries list.
     * Returns HTML that is already escaped. Empty string when the enquiry has no triage row.
     */
    public static function row_html( $enquiry_id, $triage ) {
        if ( ! $triage ) { return '<div class="tzsem-triage"><small>' . esc_html__( 'Not triaged', 'titan-zero-scheduling-enquiries-manager' ) . '</small></div>'; }
        $override  = (string) $triage->urgency_override;
        $effective = TZSEM_Enquiry_Triage_Rules::effective_urgency( (string) $triage->urgency, $override );
        $out = '<div class="tzsem-triage"><strong>' . esc_html( self::intent_label( (string) $triage->primary_intent ) ) . '</strong>';
        if ( 'urgent' === $effective ) {
            $reasons = array_filter( explode( ',', (string) $triage->urgency_reasons ) );
            $out .= ' <span class="tzsem-urgent">' . esc_html__( 'Urgent', 'titan-zero-scheduling-enquiries-manager' ) . '</span>';
            if ( $reasons ) { $out .= ' <small>' . esc_html( implode( ', ', $reasons ) ) . '</small>'; }
        }
        if ( '' !== $override ) { $out .= ' <small>' . esc_html__( 'set by admin', 'titan-zero-scheduling-enquiries-manager' ) . '</small>'; }
        if ( 'held' === $triage->spam_state ) {
            $out .= '<div class="notice notice-warning inline"><p>' . esc_html__( 'Held for spam review. Nothing is deleted. Restore it or confirm spam.', 'titan-zero-scheduling-enquiries-manager' ) . ' <small>' . esc_html( (string) $triage->spam_signals ) . '</small></p></div>';
        } elseif ( 'restored' === $triage->spam_state ) {
            $out .= ' <small>' . esc_html__( 'Spam hold restored by admin', 'titan-zero-scheduling-enquiries-manager' ) . '</small>';
        } elseif ( 'confirmed' === $triage->spam_state ) {
            $out .= ' <small>' . esc_html__( 'Confirmed as spam by admin', 'titan-zero-scheduling-enquiries-manager' ) . '</small>';
        }
        if ( '' !== (string) $triage->duplicate_of ) { $out .= ' <small>' . esc_html__( 'Repeats an earlier message', 'titan-zero-scheduling-enquiries-manager' ) . '</small>'; }
        $draft = null !== $triage->quote_draft ? json_decode( (string) $triage->quote_draft, true ) : null;
        if ( is_array( $draft ) ) {
            $missing = empty( $draft['missing'] ) ? '' : implode( ', ', array_map( 'sanitize_key', (array) $draft['missing'] ) );
            $out .= '<details><summary>' . esc_html__( 'Quote draft (no prices)', 'titan-zero-scheduling-enquiries-manager' ) . '</summary><ul>';
            $out .= '<li>' . esc_html__( 'Service', 'titan-zero-scheduling-enquiries-manager' ) . ': ' . esc_html( (string) ( $draft['service_type'] ?? '' ) ) . '</li>';
            $out .= '<li>' . esc_html__( 'Requested date', 'titan-zero-scheduling-enquiries-manager' ) . ': ' . esc_html( (string) ( $draft['requested_date'] ?? '' ) ) . '</li>';
            $out .= '<li>' . esc_html__( 'Site', 'titan-zero-scheduling-enquiries-manager' ) . ': ' . esc_html( (string) ( $draft['site'] ?? '' ) ) . '</li>';
            if ( in_array( 'contradictory_dates', (array) ( $draft['flags'] ?? array() ), true ) ) { $out .= '<li>' . esc_html__( 'Two different dates were named. Correct the date before quoting.', 'titan-zero-scheduling-enquiries-manager' ) . '</li>'; }
            if ( '' !== $missing ) { $out .= '<li>' . esc_html__( 'Missing', 'titan-zero-scheduling-enquiries-manager' ) . ': ' . esc_html( $missing ) . '</li>'; }
            $out .= '</ul></details>';
        }
        $out .= '</div>';
        $out .= self::action_forms_html( (int) $enquiry_id, $triage, $effective );
        return $out;
    }

    /** Admin forms for restore, confirm and urgency override. Each POST has its own nonce and enquiry id. */
    private static function action_forms_html( $enquiry_id, $triage, $effective ) {
        $buttons = array();
        if ( 'held' === $triage->spam_state ) {
            $buttons[] = array( 'restore_spam', __( 'Restore (not spam)', 'titan-zero-scheduling-enquiries-manager' ) );
            $buttons[] = array( 'confirm_spam', __( 'Confirm spam', 'titan-zero-scheduling-enquiries-manager' ) );
        } elseif ( 'confirmed' === $triage->spam_state ) {
            $buttons[] = array( 'restore_spam', __( 'Restore (not spam)', 'titan-zero-scheduling-enquiries-manager' ) );
        }
        if ( 'urgent' === $effective ) { $buttons[] = array( 'override_normal', __( 'Mark not urgent', 'titan-zero-scheduling-enquiries-manager' ) ); }
        else { $buttons[] = array( 'override_urgent', __( 'Mark urgent', 'titan-zero-scheduling-enquiries-manager' ) ); }
        if ( '' !== (string) $triage->urgency_override ) { $buttons[] = array( 'clear_override', __( 'Use rule result', 'titan-zero-scheduling-enquiries-manager' ) ); }
        $out = '';
        foreach ( $buttons as $b ) {
            $out .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tzsem-triage-action" style="display:inline">';
            $out .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
            $out .= '<input type="hidden" name="enquiry" value="' . (int) $enquiry_id . '" />';
            $out .= '<input type="hidden" name="op" value="' . esc_attr( $b[0] ) . '" />';
            wp_nonce_field( self::NONCE, self::NONCE_FIELD );
            $out .= '<button class="button" type="submit">' . esc_html( $b[1] ) . '</button></form> ';
        }
        return $out;
    }

    /** Admin-post: applies one review action. Capability, nonce, company and state are all checked. */
    public static function handle_action() {
        if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
            wp_die( esc_html__( 'POST request required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
        }
        if ( ! current_user_can( 'tz_sem_access' ) ) { wp_die( esc_html__( 'You do not have permission to do this.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) ); }
        check_admin_referer( self::NONCE, self::NONCE_FIELD );
        $id = TZSEM_Request_Value::id( sanitize_text_field( wp_unslash( $_POST['enquiry'] ?? '' ) ) );
        $op = TZSEM_Request_Value::key( sanitize_text_field( wp_unslash( $_POST['op'] ?? '' ) ) );
        $result = self::apply( $id, $op, (int) TZSEM_Scoped_Store::company_id(), (int) get_current_user_id() );
        $args = is_wp_error( $result ) ? array( 'triage_error' => 1 ) : array( 'triage_saved' => 1 );
        wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . TZSEM_Admin_Menu::ENQUIRIES ) ) );
        exit;
    }

    /**
     * Applies one review action in one transaction with its audit row. Returns true or WP_Error.
     */
    public static function apply( $enquiry_id, $op, $company_id, $actor ) {
        global $wpdb;
        $enquiry_id = TZSEM_Request_Value::id( $enquiry_id );
        $company_id = TZSEM_Request_Value::id( $company_id );
        if ( ! $enquiry_id || ! $company_id || ! in_array( $op, self::OPS, true ) ) {
            return new WP_Error( 'tzsem_bad_input', __( 'Choose a valid enquiry and action.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 400 ) );
        }
        self::ensure_table();
        $table = self::table();
        if ( ! TZSEM_Transaction_Storage::require_innodb( array( $table, TZSEM_Local_Audit::table_name() ) ) ) {
            return new WP_Error( 'tzsem_transaction_storage_required', __( 'Triage and audit tables must use InnoDB.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 503 ) );
        }
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'tzsem_db', __( 'The enquiry could not be updated.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 500 ) );
        }
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE company_id = %d AND enquiry_id = %d FOR UPDATE', $table, $company_id, $enquiry_id ) );
        if ( ! $row ) { $wpdb->query( 'ROLLBACK' ); return new WP_Error( 'tzsem_not_found', __( 'Enquiry not found.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 404 ) ); }

        $set = array();
        $summary = '';
        switch ( $op ) {
            case 'restore_spam':
                if ( ! in_array( (string) $row->spam_state, array( 'held', 'confirmed' ), true ) ) { $wpdb->query( 'ROLLBACK' ); return new WP_Error( 'tzsem_state', __( 'This enquiry is not held for spam.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 409 ) ); }
                $set = array( 'spam_state' => 'restored' );
                $summary = 'Spam hold restored by admin';
                break;
            case 'confirm_spam':
                if ( 'held' !== (string) $row->spam_state ) { $wpdb->query( 'ROLLBACK' ); return new WP_Error( 'tzsem_state', __( 'Only a held enquiry can be confirmed as spam.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 409 ) ); }
                $set = array( 'spam_state' => 'confirmed' );
                $summary = 'Confirmed as spam by admin. Not deleted';
                break;
            case 'override_urgent':
                $set = array( 'urgency_override' => 'urgent' );
                $summary = 'Urgency set to urgent by admin';
                break;
            case 'override_normal':
                $set = array( 'urgency_override' => 'normal' );
                $summary = 'Urgency set to not urgent by admin';
                break;
            case 'clear_override':
                $set = array( 'urgency_override' => '' );
                $summary = 'Urgency override cleared; rule result shown';
                break;
        }
        $set['state_by'] = $actor;
        $set['state_at'] = current_time( 'mysql' );
        try {
            $update = $wpdb->update( $table, $set, array( 'id' => (int) $row->id, 'company_id' => $company_id ) );
        } catch ( Throwable $e ) {
            $update = false;
        }
        if ( false === $update ) { $wpdb->query( 'ROLLBACK' ); return new WP_Error( 'tzsem_db', __( 'The enquiry could not be updated.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 500 ) ); }
        if ( ! self::audit( $company_id, $enquiry_id, $actor, $actor ? 'user' : 'system', 'enquiry.triage.' . $op, $summary ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'tzsem_audit', __( 'The change could not be recorded, so it was not saved.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 500 ) );
        }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            return new WP_Error( 'tzsem_commit_outcome_unknown', __( 'Enquiry update outcome is uncertain. Refresh the enquiry before retrying.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 503 ) );
        }
        return true;
    }
}
