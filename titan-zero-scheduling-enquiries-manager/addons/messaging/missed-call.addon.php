<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once dirname( __DIR__ ) . '/core/base.addon.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-addon-support.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-call-recovery.php';

if ( ! class_exists( 'TZSEM_MissedCall' ) )
{
    /**
     * Missed-call text-back, provider-neutral. Any phone system that can send a webhook posts a
     * missed call to this site. The site then sends one SMS with a booking link through an
     * HTTPS endpoint the administrator enters. Nothing is sent to a vendor by default.
     */
    class TZSEM_MissedCall extends TZSEM_BaseAddon
    {
        protected $addonID = "tzsem-MissedCall";
        protected $name = "Missed-Call Text-Back";
        protected $description;
        public $category = ' Missed-call text-back (included in this plugin version)';
        public $help = '';

        const KEY         = 'missed_call';
        const LOG_OPTION  = 'tz_sem_missed_call_log';
        const OPTOUT_OPTION = 'tz_sem_sms_optout';
        const MAX_PER_NUMBER = 2;     // texts per caller number per window
        const RATE_WINDOW    = 86400; // 24 hours
        const LOG_MAX       = 100;

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
            $this->description = $this->tr_apply( "When a call is missed, text the caller a booking link. Works with any phone system that can send a webhook and any SMS gateway with an HTTPS endpoint.", 'titan-zero-scheduling-enquiries-manager' );
            if ( ! $this->addon_is_active() ) return;

            add_action( 'rest_api_init', array( &$this, 'register_routes' ) );
        }

        /************************ SETTINGS *****************************/

        public static function defaults()
        {
            return array(
                'inbound_secret'  => '',
                'sms_url'         => '',
                'sms_auth_header' => 'Authorization',
                'sms_auth_value'  => '',
                'booking_url'     => '',
                'message'         => __( 'Sorry we missed your call. You can book online here: {link}', 'titan-zero-scheduling-enquiries-manager' ),
                'after_hours_message' => __( 'We are closed right now. Book your next available appointment here: {link}', 'titan-zero-scheduling-enquiries-manager' ),
                'business_hours' => 'mon=09:00-17:00;tue=09:00-17:00;wed=09:00-17:00;thu=09:00-17:00;fri=09:00-17:00',
            );
        }

        /** Translates a built-in default text when it is sent to a customer. Stored values are never changed. */
        public static function sms_template( $key, $template )
        {
            $defaults = self::defaults();
            if ( ! isset( $defaults[ $key ] ) || $defaults[ $key ] !== $template ) { return $template; }
            if ( 'message' === $key ) {
                return __( 'Sorry we missed your call. You can book online here: {link}', 'titan-zero-scheduling-enquiries-manager' );
            }
            return __( 'We are closed right now. Book your next available appointment here: {link}', 'titan-zero-scheduling-enquiries-manager' );
        }

        public static function is_https( $url )
        {
            return (bool) preg_match( '#^https://[^\s/?\#@]+#i', (string) $url );
        }

        /** Returns an error message, or an empty string when the settings are valid. */
        public static function settings_error( array $s )
        {
            if ( '' !== $s['sms_url'] && ! self::is_https( $s['sms_url'] ) ) return __( 'The SMS address must start with https://.', 'titan-zero-scheduling-enquiries-manager' );
            if ( '' !== $s['booking_url'] && ! self::is_https( $s['booking_url'] ) ) return __( 'The booking address must start with https://.', 'titan-zero-scheduling-enquiries-manager' );
            if ( '' !== $s['inbound_secret'] && strlen( $s['inbound_secret'] ) < TZSEM_Signed_Request::MIN_SECRET ) return __( 'The inbound secret is not valid. Generate a new one.', 'titan-zero-scheduling-enquiries-manager' );
            if ( false === strpos( $s['message'], '{link}' ) || false === strpos( $s['after_hours_message'], '{link}' ) ) return __( 'Both text messages must include {link}.', 'titan-zero-scheduling-enquiries-manager' );
            if ( false === self::parse_hours( $s['business_hours'] ) ) return __( 'Invalid business hours; use mon=09:00-17:00;tue=09:00-17:00.', 'titan-zero-scheduling-enquiries-manager' );
            return '';
        }

        public function get_addon_settings()
        {
            require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-signed-request.php';
            $defaults = self::defaults();
            $notice   = '';
            $request  = TZSEM_Addon_Support::global_request( self::KEY );
            if ( null !== $request ) {
                $current = TZSEM_Addon_Support::global_settings( self::KEY, $defaults );
                $new = array();
                foreach ( array_keys( $defaults ) as $tzsem_k ) {
                    $new[ $tzsem_k ] = isset( $request[ $tzsem_k ] ) ? sanitize_text_field( (string) $request[ $tzsem_k ] ) : '';
                }
                // The secret is generated by the plugin, never typed in. Saving keeps it; regenerating replaces it.
                $new['inbound_secret'] = (string) $current['inbound_secret'];
                $regenerated = isset( $request['regenerate'] ) && '1' === $request['regenerate'];
                if ( $regenerated ) $new['inbound_secret'] = TZSEM_Signed_Request::new_secret();
                if ( '' === $new['sms_auth_value'] ) $new['sms_auth_value'] = $current['sms_auth_value'];
                if ( '' === $new['sms_auth_header'] ) $new['sms_auth_header'] = 'Authorization';

                $err = self::settings_error( $new );
                if ( '' !== $err ) {
                    $notice = '<div class="notice notice-error inline"><p>' . esc_html( $err ) . ' ' . esc_html__( 'Nothing was saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
                } else {
                    $new['sms_url']     = esc_url_raw( $new['sms_url'] );
                    $new['booking_url'] = esc_url_raw( $new['booking_url'] );
                    TZSEM_Addon_Support::save_global_settings( self::KEY, $defaults, $new );
                    $notice = '<div class="notice notice-success inline"><p>' . esc_html__( 'Missed-call settings saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
                    if ( $regenerated ) {
                        // Shown once: the plugin keeps only the value, and the old secret stops working now.
                        $notice .= '<div class="notice notice-warning inline"><p>' . esc_html__( 'New inbound secret (shown once; copy it now):', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( $new['inbound_secret'] ) . '</code> ' . esc_html__( 'Update your phone system. The previous secret no longer works.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
                    }
                }
            }

            $stored = TZSEM_Addon_Support::global_settings( self::KEY, $defaults );
            $ready  = '' === self::settings_error( $stored ) && '' !== $stored['sms_url'] && '' !== $stored['inbound_secret'];
            $has_secret = '' !== $stored['inbound_secret'];

            ob_start();
            echo '<div class="tzsem-addons-container"><h2>' . esc_html( $this->name ) . '</h2>';
            echo wp_kses_post( $notice );
            echo '<p>' . esc_html( $ready ? __( 'Status: ready. Missed calls will be texted.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Status: not ready. Enter an SMS address and an inbound secret below.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
            echo '<p>' . esc_html__( 'Your phone system should post missed calls and incoming texts to:', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( rest_url( 'titan-zero-scheduling-enquiries-manager/v1/missed-call' ) ) . '</code></p>';
            echo '<form method="post">';
            wp_nonce_field( 'tz_sem_global_' . self::KEY, '_tz_sem_nonce' );
            echo '<input type="hidden" name="tz_sem_save_' . esc_attr( self::KEY ) . '" value="1" />';
            TZSEM_Addon_Support::render_table( 'tz_sem_global_' . self::KEY . '_', array(
                'sms_url'         => array( 'label' => __( 'SMS endpoint URL', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text',
                                            'help'  => __( 'Your SMS gateway, https:// only. Each text is sent as JSON: {"to": "...", "message": "..."}.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'sms_auth_header' => array( 'label' => __( 'Auth header name', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text',
                                            'help'  => __( 'Usually Authorization. Leave blank for Authorization.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'sms_auth_value'  => array( 'label' => __( 'Auth header value', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'password',
                                            'help'  => __( 'For example: Bearer your-token. Stored encrypted in the site database; leave blank to keep the current value.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'booking_url'     => array( 'label' => __( 'Booking page URL', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text',
                                            'help'  => __( 'Filled in for {link}. Leave blank to use the home page.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'after_hours_message' => array( 'label' => __( 'After-hours text', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text', 'help' => __( 'Used outside configured opening hours; must include {link}.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'business_hours' => array( 'label' => __( 'Business hours', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text', 'help' => __( 'mon=09:00-17:00;tue=09:00-17:00;etc. Omitted days are closed. Uses site timezone.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'message'         => array( 'label' => __( 'Text message', 'titan-zero-scheduling-enquiries-manager' ), 'type' => 'text',
                                            'help'  => __( 'Must include {link}.', 'titan-zero-scheduling-enquiries-manager' ) ),
            ), array(
                'sms_url'         => $stored['sms_url'],
                'sms_auth_header' => $stored['sms_auth_header'],
                'booking_url'     => $stored['booking_url'],
                'message'         => $stored['message'],
                'after_hours_message' => $stored['after_hours_message'],
                'business_hours' => $stored['business_hours'],
            ) );
            submit_button( __( 'Save settings', 'titan-zero-scheduling-enquiries-manager' ), 'secondary', 'submit', false );
            echo ' <button type="submit" class="button" name="tz_sem_global_' . esc_attr( self::KEY ) . '_regenerate" value="1" onclick="return confirm(\'' . esc_js( __( 'Replace the inbound secret? The current one stops working at once.', 'titan-zero-scheduling-enquiries-manager' ) ) . '\');">' . esc_html( $has_secret ? __( 'Generate new secret', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Generate secret', 'titan-zero-scheduling-enquiries-manager' ) ) . '</button>';
            echo '<p class="description">' . esc_html__( 'Each request must be signed with this secret. The secret is generated here and is not shown again after you leave this page.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            echo '</form>';

            $log = get_option( self::LOG_OPTION, array() );
            echo '<h3>' . esc_html__( 'Recent texts', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
            if ( empty( $log ) || ! is_array( $log ) ) {
                echo '<p>' . esc_html__( 'None yet.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            } else {
                echo '<table class="widefat"><thead><tr><th>Time</th><th>Caller</th><th>Result</th></tr></thead><tbody>';
                foreach ( array_slice( array_reverse( $log ), 0, 20 ) as $row ) {
                    echo '<tr><td>' . esc_html( $row['time'] ) . '</td><td>' . esc_html( $row['caller'] ) . '</td><td>' . esc_html( $row['result'] ) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '</div>';
            return ob_get_clean();
        }

        /************************ REST *****************************/

        public function register_routes()
        {
            register_rest_route( 'titan-zero-scheduling-enquiries-manager/v1', '/missed-call', array(
                'methods'             => 'POST',
                'callback'            => array( &$this, 'rest_handle' ),
                'permission_callback' => array( &$this, 'rest_permission' ),
                'args'                => array(
                    'event'  => array( 'sanitize_callback' => 'sanitize_text_field' ),
                    'from'   => array( 'sanitize_callback' => 'sanitize_text_field' ),
                    'status' => array( 'sanitize_callback' => 'sanitize_text_field' ),
                    'body'   => array( 'sanitize_callback' => 'sanitize_textarea_field' ),
                ),
            ) );
        }

        public function rest_permission( $req )
        {
            require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-signed-request.php';
            require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-rest-request-guard.php';
            if ( ! TZSEM_REST_Request_Guard::check( $req, 'POST', 8192, 20 ) ) {
                return new WP_Error( 'tzsem_missed_call_invalid_request', __( 'Invalid call event.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 400 ) );
            }
            $stored    = TZSEM_Addon_Support::global_settings( self::KEY, self::defaults() );
            $secret    = is_array( $stored ) && isset( $stored['inbound_secret'] ) ? $stored['inbound_secret'] : '';
            $body      = $req->get_body();
            $timestamp = $req->get_header( 'x-tzfd-timestamp' );
            $signature = $req->get_header( 'x-tzfd-signature' );
            if ( ! TZSEM_Signed_Request::signature_valid( $secret, $timestamp, $signature, is_string( $body ) ? $body : '', time() ) ) {
                return new WP_Error( 'rest_forbidden', __( 'Invalid or missing signature.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 401 ) );
            }
            // The replay claim is taken in rest_handle(), after the signature has verified, so a replay gets the same
            // 200 "replayed" answer as the other signed endpoints (issue #188). Nothing is written for a replay.
            return true;
        }

        public function rest_handle( $req )
        {
            require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-rest-request-guard.php';
            if ( ! TZSEM_REST_Request_Guard::check( $req, 'POST', 8192, 20 ) ) {
                return new WP_Error( 'tzsem_missed_call_invalid_request', __( 'Invalid call event.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 400 ) );
            }
            $body = $req->get_body();
            if ( ! is_string( $body ) || strlen( $body ) > 8192 ) {
                return new WP_Error( 'tzsem_missed_call_payload', __( 'Invalid call event.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 413 ) );
            }
            $params = $req->get_params();
            if ( ! is_array( $params ) || count( $params ) > 20 ) {
                return new WP_Error( 'tzsem_missed_call_payload', __( 'Invalid call event.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 400 ) );
            }
            foreach ( array( 'event', 'from', 'status', 'body' ) as $field ) {
                if ( isset( $params[ $field ] ) && ( ! is_string( $params[ $field ] ) || strlen( $params[ $field ] ) > ( 'body' === $field ? 512 : 80 ) ) ) {
                    return new WP_Error( 'tzsem_missed_call_payload', __( 'Invalid call event.', 'titan-zero-scheduling-enquiries-manager' ), array( 'status' => 400 ) );
                }
            }
            // Atomic replay claim (one INSERT IGNORE). The signature was verified in rest_permission(). A failed claim is a
            // replay: it is acknowledged with 200 and nothing is written, the same answer as the other signed endpoints.
            require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-signed-request.php';
            if ( ! TZSEM_Signed_Request::claim_signature( (string) $req->get_header( 'x-tzfd-signature' ) ) ) {
                return new WP_REST_Response( array( 'ok' => true, 'replayed' => true ), 200 );
            }
            $result = self::handle( $params );
            if ( 'error' === ( $result['status'] ?? '' ) ) {
                // Nothing was acknowledged, so release the claim and let the phone system retry (issue #188).
                TZSEM_Signed_Request::release_signature( (string) $req->get_header( 'x-tzfd-signature' ) );
                return new WP_REST_Response( $result, 503 );
            }
            return new WP_REST_Response( $result, 200 );
        }

        /************************ HANDLING *****************************/

        /** Handles one event. Returns the result array sent back to the phone system. */
        public static function handle( array $tzsem_local_params )
        {
            foreach ( array( 'event', 'from', 'status', 'body' ) as $field ) {
                if ( isset( $tzsem_local_params[ $field ] ) && ( ! is_string( $tzsem_local_params[ $field ] ) || strlen( $tzsem_local_params[ $field ] ) > ( 'body' === $field ? 512 : 80 ) ) ) {
                    return array( 'status' => 'ignored', 'reason' => 'invalid_input' );
                }
            }
            $event  = strtolower( sanitize_text_field( $tzsem_local_params['event'] ?? '' ) );
            $number = self::normalise_number( $tzsem_local_params['from'] ?? '' );
            if ( '' === $number ) return array( 'status' => 'ignored', 'reason' => 'no_number' );

            if ( 'inbound_sms' === $event ) {
                $word = strtoupper( trim( (string) ( $tzsem_local_params['body'] ?? '' ) ) );
                if ( in_array( $word, array( 'STOP', 'UNSUBSCRIBE', 'END', 'CANCEL', 'QUIT' ), true ) ) {
                    self::set_optout( $number, true );
                    // The shared outbox sends booking texts and replies. A STOP sent here must stop those too (#358).
                    if ( ! self::shared_optout( $tzsem_local_params['from'] ?? '', true ) ) {
                        return array( 'status' => 'error', 'reason' => 'optout_unsaved' );
                    }
                    return array( 'status' => 'ok', 'result' => 'opted_out' );
                }
                if ( 'START' === $word ) {
                    self::set_optout( $number, false );
                    if ( ! self::shared_optout( $tzsem_local_params['from'] ?? '', false ) ) {
                        return array( 'status' => 'error', 'reason' => 'optin_unsaved' );
                    }
                    return array( 'status' => 'ok', 'result' => 'opted_in' );
                }
                return array( 'status' => 'ok', 'result' => 'no_action' );
            }

            if ( 'missed_call' !== $event ) return array( 'status' => 'ignored', 'reason' => 'unknown_event' );
            $status = strtolower( sanitize_text_field( $tzsem_local_params['status'] ?? 'missed' ) );
            if ( ! in_array( $status, array( 'missed', 'no-answer', 'busy' ), true ) ) {
                return array( 'status' => 'ignored', 'reason' => 'not_missed' );
            }

            $stored = TZSEM_Addon_Support::global_settings( self::KEY, self::defaults() );
            $decision = TZSEM_Call_Recovery::outcome( $event, $status, self::is_optout( $number ), self::within_limit( $number ), ! empty( $stored['sms_url'] ) && self::is_https( $stored['sms_url'] ) );
            if ( 'eligible' !== $decision ) { return self::log_and_return( $number, $decision ); }
            if ( '' === $stored['sms_url'] || ! self::is_https( $stored['sms_url'] ) ) {
                return self::log_and_return( $number, 'not_configured' );
            }

            $link    = '' !== $stored['booking_url'] ? $stored['booking_url'] : home_url( '/' );
            $hours = self::parse_hours( $stored['business_hours'] ?? '' );
            $after_hours = false !== $hours && TZSEM_Call_Recovery::is_after_hours( $hours, null, wp_timezone() );
            $template = $after_hours ? self::sms_template( 'after_hours_message', $stored['after_hours_message'] ) : self::sms_template( 'message', $stored['message'] );
            $tzsem_message = str_replace( '{link}', $link, $template );

            $headers = array( 'Content-Type' => 'application/json' );
            if ( '' !== $stored['sms_auth_value'] ) {
                $name = '' !== $stored['sms_auth_header'] ? $stored['sms_auth_header'] : 'Authorization';
                if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9-]{1,64}$/D', $name ) ||
                    ! is_string( $stored['sms_auth_value'] ) || strlen( $stored['sms_auth_value'] ) > 2048 ||
                    preg_match( '/[\r\n]/', $stored['sms_auth_value'] ) ) {
                    return self::log_and_return( $number, 'invalid_gateway_configuration' );
                }
                $headers[ $name ] = $stored['sms_auth_value'];
            }

            $resp = wp_safe_remote_post( $stored['sms_url'], array(
                'headers'  => $headers,
                'body'     => wp_json_encode( array( 'to' => $number, 'message' => $tzsem_message ) ),
                'timeout'  => 10,
                'blocking' => true,
            ) );
            $ok = ! is_wp_error( $resp ) && wp_remote_retrieve_response_code( $resp ) >= 200 && wp_remote_retrieve_response_code( $resp ) < 300;

            self::count_send( $number );
            return self::log_and_return( $number, $ok ? 'sent' : 'failed' );
        }

        /** Strict weekly schedule parser. Invalid schedules fail closed rather than guessing hours. */
        public static function parse_hours( $raw ) {
            if ( ! is_string( $raw ) || strlen( $raw ) > 512 ) return false;
            $result = array();
            if ( trim( $raw ) === '' ) return $result;
            foreach ( explode( ';', strtolower( trim( $raw ) ) ) as $part ) {
                if ( ! preg_match( '/^\s*(mon|tue|wed|thu|fri|sat|sun)=((?:[01][0-9]|2[0-3]):[0-5][0-9])-((?:[01][0-9]|2[0-3]):[0-5][0-9])\s*$/D', $part, $m ) || isset( $result[$m[1]] ) ) return false;
                $result[$m[1]] = array( $m[2], $m[3] );
            }
            return $result;
        }

        public static function normalise_number( $raw )
        {
            if ( ! is_string( $raw ) || strlen( $raw ) > 80 ) return '';
            $raw    = trim( $raw );
            $plus   = ( '+' === substr( $raw, 0, 1 ) ) ? '+' : '';
            $digits = preg_replace( '/\D+/', '', $raw );
            return ( strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ) ? $plus . $digits : '';
        }

        private static function is_optout( $number )
        {
            $list = get_option( self::OPTOUT_OPTION, array() );
            if ( is_array( $list ) && in_array( $number, $list, true ) ) return true;
            // A STOP received through the messaging replies route is stored in the shared outbox only. Honour it here too.
            $e164 = self::shared_number( $number );
            return '' !== $e164 && self::load_shared() && TZSEM_Outbox::is_opted_out( $e164 );
        }

        /** Loads the shared outbox and contact classes. False when they are not available in this build. */
        private static function load_shared()
        {
            $dir = dirname( __DIR__, 2 ) . '/includes/';
            foreach ( array( 'class-tzsem-contact-rules.php', 'class-tzsem-contact-actions.php', 'class-tzsem-outbox.php' ) as $file ) {
                if ( is_readable( $dir . $file ) ) require_once $dir . $file;
            }
            if ( ! class_exists( 'TZSEM_Outbox', false ) || ! class_exists( 'TZSEM_Contact_Rules', false ) || ! class_exists( 'TZSEM_Contact_Actions', false ) ) return false;
            TZSEM_Addon_Records::ensure_schema(); // Idempotent. The outbox table may not exist yet on a site that never queued a text.
            return true;
        }

        /** The E.164 form the messaging replies route stores opt-outs under. '' when the number cannot be trusted. */
        private static function shared_number( $raw )
        {
            if ( ! self::load_shared() ) return '';
            return TZSEM_Contact_Rules::normalise_e164( is_string( $raw ) ? $raw : '' );
        }

        /**
         * Writes a STOP or START to the shared outbox and the reply-route conversation, the same two stores the messaging
         * replies route writes. Returns false only when a write failed. A number that has no E.164 form has nothing to write.
         */
        private static function shared_optout( $raw, $on )
        {
            $e164 = self::shared_number( $raw );
            if ( '' === $e164 ) return true;
            $company = class_exists( 'TZSEM_Scoped_Store', false ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
            if ( $company < 1 ) return false;
            $conv = TZSEM_Contact_Rules::conversation_key( $company, $e164 );
            if ( TZSEM_Contact_Actions::installed() && ! TZSEM_Contact_Actions::set_opt_out( $company, $conv, (bool) $on ) ) return false;
            return $on ? TZSEM_Outbox::opt_out( $e164 ) : TZSEM_Outbox::opt_in( $e164 );
        }

        private static function set_optout( $number, $on )
        {
            $list = get_option( self::OPTOUT_OPTION, array() );
            if ( ! is_array( $list ) ) $list = array();
            $list = array_values( array_diff( $list, array( $number ) ) );
            if ( $on ) $list[] = $number;
            update_option( self::OPTOUT_OPTION, $list, false );
        }

        private static function rate_key( $number ) { return 'tz_sem_mc_' . md5( $number ); }

        private static function within_limit( $number )
        {
            return (int) get_transient( self::rate_key( $number ) ) < self::MAX_PER_NUMBER;
        }

        private static function count_send( $number )
        {
            set_transient( self::rate_key( $number ), (int) get_transient( self::rate_key( $number ) ) + 1, self::RATE_WINDOW );
        }

        private static function log_and_return( $number, $result )
        {
            $log = get_option( self::LOG_OPTION, array() );
            if ( ! is_array( $log ) ) $log = array();
            $log[] = array(
                'time'   => gmdate( 'Y-m-d H:i' ) . ' UTC',
                'caller' => '***' . substr( $number, -4 ),
                'result' => $result,
            );
            if ( count( $log ) > self::LOG_MAX ) $log = array_slice( $log, -self::LOG_MAX );
            update_option( self::LOG_OPTION, $log, false );
            return array( 'status' => 'ok', 'result' => $result );
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $tzsem_missed_call_obj = new TZSEM_MissedCall();

    // Add addon object to the objects list
    global $tzsem_addons_objs_list;
    $tzsem_addons_objs_list[ $tzsem_missed_call_obj->get_addon_id() ] = $tzsem_missed_call_obj;
}
