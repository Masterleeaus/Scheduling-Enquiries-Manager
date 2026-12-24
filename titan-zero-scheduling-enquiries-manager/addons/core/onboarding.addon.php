<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom tables. Live transactional data must not be served from cache; values are bound with prepare() or %i placeholders.

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/../../includes/class-tzsem-request-scalar.php';
require_once __DIR__ . '/../../includes/class-tzsem-admin-write-guard.php';
require_once __DIR__.'/base.addon.php';

if ( ! class_exists( 'TZSEM_Onboarding' ) )
{
    /**
     * Setup wizard: vertical, services, details, and missed-call text-back in one guided flow.
     * Services can come from the vertical pack, this site's booking calendars, other booking
     * plugins' service tables, a CSV file, or a web page the administrator names.
     */
    class TZSEM_Onboarding extends TZSEM_BaseAddon
    {
        public function get_addon_settings()
        {
            return TZSEM_Addon_Support::info_block( __( 'Start from an industry preset with Smart setup, then add optional business details.', 'titan-zero-scheduling-enquiries-manager' ), array( __( 'Open Smart setup', 'titan-zero-scheduling-enquiries-manager' ) => admin_url( 'admin.php?page=tzsem-setup&step=quick' ) ) );
        }

        
        protected $addonID = "tzsem-Onboarding";
        protected $name = "Preset Setup";
        protected $description;
        public $category = ' Setup wizard (included in this plugin version)';
        public $help = '';

        const DRAFT    = 'tz_sem_setup_draft';
        const QUICK_DRAFT = 'tzsem_quick_setup_v1';
        const DONE     = 'tz_sem_setup_done';
        const MAX_CSV  = 262144;   // 256 KB
        const MAX_HTML = 1000000;  // 1 MB read from a web page
        const MAX_ITEMS = 60;      // list items taken from a web page
        const MAX_SERVICES = 500;
        const MAX_HOURS    = 300;  // characters of opening-hours text the setup wizard keeps
        const HOURS_KEY    = 'tz_sem_ai_opening_hours'; // company-scoped; written only when the administrator enters hours

        /** Booking plugins whose service tables can be read. Column names are for the current releases. */
        const PLUGIN_TABLES = array(
            array( 'bookly_services',    'name', 'price',         'Bookly' ),
            array( 'amelia_services',    'name', 'price',         'Amelia' ),
            array( 'latepoint_services', 'name', 'charge_amount', 'LatePoint' ),
            array( 'bkntc_services',     'name', 'price',         'Booknetic' ),
        );

        /************************ CONSTRUCT *****************************/
        function __construct()
        {
            $this->description = $this->tr_apply( "Guided setup: choose your vertical, pick services from your vertical pack, your calendars, other booking plugins, a CSV file or a web page, then enter your details.", 'titan-zero-scheduling-enquiries-manager' );
            // The setup wizard is always available to administrators. Its menu page and form handler
            // must not depend on the Addons switch, or Start setup leads to a 'not allowed' page.
            add_action( 'admin_menu', array( &$this, 'add_menu' ), 117 );
            add_action( 'admin_init', array( &$this, 'handle_post' ) );
            add_action( 'admin_enqueue_scripts', array( &$this, 'enqueue_picker_assets' ) );
        }

        /** The vertical picker stylesheet is loaded only on the Preset Setup screen. */
        public function enqueue_picker_assets( $hook_suffix )
        {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route check to select assets; no state change.
            $page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
            if ( 'tzsem-setup' !== $page || ! current_user_can( 'tz_sem_access' ) ) { return; }
            $main = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager.php';
            wp_enqueue_style( 'tzsem-vertical-picker', plugin_dir_url( $main ) . 'css/tzsem-vertical-picker.css', array(), defined( 'TZSEM_VERSION' ) ? TZSEM_VERSION : null );
        }

        public function add_menu()
        {
            add_submenu_page(
                '',
                __( 'Setup', 'titan-zero-scheduling-enquiries-manager' ),
                __( 'Setup', 'titan-zero-scheduling-enquiries-manager' ),
                'tz_sem_access',
                'tzsem-setup',
                array( &$this, 'render' )
            );
        }

        /************************ PURE HELPERS (tested) *****************************/

        /** Services from CSV text: name, price (optional header row). */
        public static function candidates_from_csv( $csv )
        {
            $out   = array();
            $first = true;
            foreach ( preg_split( '/\r\n|\r|\n/', (string) $csv ) as $line ) {
                if ( count( $out ) >= self::MAX_SERVICES ) break;
                if ( '' === trim( $line ) ) continue;
                $row  = str_getcsv( $line );
                $name = trim( (string) ( $row[0] ?? '' ) );
                if ( $first ) {
                    $first = false;
                    if ( 'name' === strtolower( $name ) ) continue; // header row
                }
                if ( '' === $name ) continue;
                $out[] = array( 'name' => self::clean_name( $name ), 'price' => self::clean_price( $row[1] ?? '' ), 'source' => 'csv' );
            }
            return $out;
        }

        /** Services from list items on a web page. Prices are read when a currency sign is present. */
        public static function candidates_from_html( $html )
        {
            $out = array();
            if ( ! preg_match_all( '#<li\b[^>]*>(.*?)</li>#is', (string) $html, $m ) ) return $out;
            foreach ( $m[1] as $inner ) {
                if ( count( $out ) >= self::MAX_ITEMS ) break;
                $text = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $inner ), ENT_QUOTES, 'UTF-8' ) ) );
                if ( strlen( $text ) < 3 || strlen( $text ) > 120 ) continue;
                $price = '';
                if ( preg_match( '/([$£€]\s?\d[\d,]*(?:\.\d{1,2})?)/u', $text, $pm ) ) {
                    $price = $pm[1];
                    $text  = str_replace( $pm[1], '', $text );
                }
                $text = trim( preg_replace( '/^[\s\-:|·–—]+|[\s\-:|·–—]+$/u', '', $text ) );
                if ( strlen( $text ) < 3 ) continue;
                $out[] = array( 'name' => self::clean_name( $text ), 'price' => $price, 'source' => 'web' );
            }
            return $out;
        }

        /** Services from booking calendars. Each form is array( 'name' => ..., 'structure' => JSON ). */
        public static function candidates_from_forms( array $forms )
        {
            $out = array();
            foreach ( $forms as $f ) {
                $data = json_decode( (string) ( $f['structure'] ?? '' ), true );
                if ( ! is_array( $data ) ) continue;
                self::walk_services( $data, 'calendar: ' . (string) ( $f['name'] ?? '' ), $out );
            }
            return $out;
        }

        private static function walk_services( $node, $label, array &$out )
        {
            if ( ! is_array( $node ) ) return;
            foreach ( $node as $key => $value ) {
                if ( 'services' === $key && is_array( $value ) ) {
                    foreach ( $value as $svc ) {
                        if ( ! is_array( $svc ) || empty( $svc['name'] ) ) continue;
                        $name = self::clean_name( $svc['name'] );
                        if ( preg_match( '/^Service \d+$/', $name ) ) continue; // the plugin's placeholder service
                        $out[] = array( 'name' => $name, 'price' => isset( $svc['price'] ) && is_numeric( $svc['price'] ) ? (string) $svc['price'] : '', 'source' => $label );
                    }
                } else {
                    self::walk_services( $value, $label, $out );
                }
            }
        }

        /** Services from other booking plugins' tables. $db is a wpdb-compatible object. */
        public static function candidates_from_tables( $db, $company_id = 0 )
        {
            $out = array();
            $company_id = absint( $company_id );
            if ( $company_id < 1 ) { return $out; }
            foreach ( self::PLUGIN_TABLES as $spec ) {
                list( $suffix, $name_col, $price_col, $label ) = $spec;
                $table = $db->prefix . $suffix;
                if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) continue;
                // Only integrate third-party records with an explicit, verifiable
                // company_id column. Never import an unscoped provider catalogue.
                $owner_col = $db->get_var( $db->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'company_id' ) );
                if ( 'company_id' !== $owner_col ) { continue; }
                $rows = $db->get_results( $db->prepare(
                    'SELECT %i AS name, %i AS price FROM %i WHERE company_id = %d LIMIT 200',
                    $name_col, $price_col, $table, $company_id
                ), ARRAY_A );
                foreach ( (array) $rows as $r ) {
                    if ( empty( $r['name'] ) ) continue;
                    $out[] = array( 'name' => self::clean_name( $r['name'] ), 'price' => (string) ( $r['price'] ?? '' ), 'source' => 'plugin: ' . $label );
                }
            }
            return $out;
        }

        /** Removes repeats (ignoring case and extra spaces). The first occurrence wins, so source order matters. */
        public static function merge_candidates( array $items )
        {
            $seen = array(); $out = array();
            foreach ( $items as $it ) {
                $key = strtolower( preg_replace( '/\s+/', ' ', trim( (string) $it['name'] ) ) );
                if ( '' === $key || isset( $seen[ $key ] ) ) continue;
                $seen[ $key ] = true;
                $out[] = $it;
            }
            return $out;
        }

        /** Typed services, one per line. */
        public static function parse_services_text( $text )
        {
            $out = array();
            foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
                $name = self::clean_name( $line );
                if ( '' !== $name ) $out[] = array( 'name' => $name, 'price' => '', 'source' => 'typed' );
                if ( count( $out ) >= self::MAX_SERVICES ) break;
            }
            return $out;
        }

        private static function clean_name( $name )
        {
            return substr( trim( sanitize_text_field( (string) $name ) ), 0, 120 );
        }

        private static function clean_price( $price )
        {
            return substr( trim( sanitize_text_field( (string) $price ) ), 0, 20 );
        }

        /** Missed-call settings for the wizard, or an error message. */
        public static function missed_call_settings( array $d, $inbound_secret = '' )
        {
            $defaults = TZSEM_MissedCall::defaults();
            $current  = TZSEM_Addon_Support::global_settings( 'missed_call', $defaults );
            $auth_value = trim( (string) ( $d['sms_auth_value'] ?? '' ) );
            $auth_header = trim( (string) ( $d['sms_auth_header'] ?? '' ) );
            // Start from every key the validator reads (stored value or default), then overwrite
            // the fields the wizard asks for. Keys the wizard does not ask for must not be missing,
            // or settings_error() reads null and rejects every save.
            $new = array_merge( $defaults, $current );
            $new['inbound_secret']  = '' !== $inbound_secret ? $inbound_secret : (string) $current['inbound_secret'];
            $new['sms_url']         = trim( (string) ( $d['sms_url'] ?? '' ) );
            $new['sms_auth_header'] = '' !== $auth_header ? $auth_header : 'Authorization';
            $new['sms_auth_value']  = '' !== $auth_value ? $auth_value : (string) $current['sms_auth_value'];
            $new['booking_url']     = trim( (string) ( $d['booking_url'] ?? '' ) );
            $new['message']         = $defaults['message'];
            return array_intersect_key( $new, $defaults );
        }

        /**
         * Writes the business profile, the pack details, and (if chosen) the missed-call settings.
         * Returns '' on success or an error message; nothing is written when the settings are invalid.
         */
        public static function apply_details( array $d, array $services, $inbound_secret = '' )
        {
            $on = ! empty( $d['missed_call_on'] );
            if ( $on ) {
                $settings = self::missed_call_settings( $d, $inbound_secret );
                $err = TZSEM_MissedCall::settings_error( $settings );
                if ( '' !== $err ) return $err;
            }

            $result = TZSEM_Pack_Mutation::run( 'setup_details', '', static function ( $ctx ) use ( $d, $services ) {
                return self::apply_pack_details( $ctx, $d, $services );
            } );
            if ( is_wp_error( $result ) ) { return $result->get_error_message(); }
            return self::apply_nonpack_details( $d, $result, $inbound_secret );
        }

        /** Must execute only inside the company-wide pack mutation claim. */
        private static function apply_pack_details( $ctx, array $d, array $services ) {
            $biz = $ctx->read( 'tz_sem_business_profile', array() );
            if ( ! is_array( $biz ) || ( isset( $biz['services'] ) && ! is_string( $biz['services'] ) ) ) { return TZSEM_Pack_Mutation::error(); }
            $biz['name'] = sanitize_text_field( (string) ( $d['business_name'] ?? ( $biz['name'] ?? '' ) ) );
            // A setup draft is not ownership evidence for removing another installed pack's or owner's saved services.
            $existing = empty( $biz['services'] ) ? array() : array_map( 'trim', explode( ',', $biz['services'] ) );
            $selected = array_map( function ( $s ) { return $s['name']; }, $services );
            $biz['services'] = implode( ', ', array_values( array_unique( array_filter( array_merge( $existing, $selected ), 'strlen' ) ) ) );
            $biz['area'] = sanitize_text_field( (string) ( $d['service_area'] ?? ( $biz['area'] ?? '' ) ) );
            $ctx->write( 'tz_sem_business_profile', $biz );
            $ctx->write( 'tz_sem_ai_services', $biz['services'] );
            $ctx->write( TZSEM_Vertical_Packs::VARS_OPTION, self::pack_vars_from( $d, $ctx ) );
            return $biz;
        }

        private static function apply_nonpack_details( array $d, array $biz, $inbound_secret ) {
            $on = ! empty( $d['missed_call_on'] );
            if ( $on ) { $settings = self::missed_call_settings( $d, $inbound_secret ); }
            TZSEM_Scoped_Store::update( 'tz_sem_ai_service_area', $biz['area'] );

            // Opening hours: stored only when entered. A blank answer keeps the saved value and never invents hours.
            $hours = trim( (string) ( $d['opening_hours'] ?? '' ) );
            if ( '' !== $hours ) {
                TZSEM_Scoped_Store::update( self::HOURS_KEY, mb_substr( $hours, 0, self::MAX_HOURS, 'UTF-8' ) );
            }

            if ( $on ) {
                if ( ! class_exists( 'TZSEM_Addon_Support' ) ) return __( 'Missed-call settings are not available in this build.', 'titan-zero-scheduling-enquiries-manager' );
                TZSEM_Addon_Support::save_global_settings( 'missed_call', TZSEM_MissedCall::defaults(), $settings );
            }
            return '';
        }

        /**
         * Pack variables from the details step. A blank submitted value keeps the stored value,
         * so an incomplete form never overwrites saved answers with empty strings.
         */
        private static function pack_vars_from( array $d, $ctx )
        {
            $stored = $ctx->read( TZSEM_Vertical_Packs::VARS_OPTION, array() );
            $stored = is_array( $stored ) ? $stored : array();
            $vars   = array();
            foreach ( array_keys( TZSEM_Vertical_Packs::default_vars() ) as $key ) {
                $value        = isset( $d[$key] ) && is_string( $d[$key] ) ? sanitize_text_field( $d[$key] ) : '';
                $vars[ $key ] = '' !== $value ? $value : ( isset( $stored[$key] ) && is_string( $stored[$key] ) ? $stored[$key] : '' );
            }
            return $vars;
        }

        /************************ DRAFT STATE *****************************/

        public static function draft()
        {
            $d = TZSEM_Scoped_Store::get( self::DRAFT, array() );
            $draft = array_merge( array( 'vertical' => '', 'trades' => array(), 'candidates' => array(), 'services' => array(), 'details' => array() ), is_array( $d ) ? $d : array() );
            $draft['trades'] = array_values( array_filter( array_map( 'sanitize_key', (array) $draft['trades'] ), 'strlen' ) );
            // A draft saved with an id from the older vertical list reads as its new id. An id that does not resolve is
            // kept as saved, so nothing the owner picked is lost.
            if ( class_exists( 'TZSEM_Builtin_Verticals' ) ) {
                $resolve = function ( $id ) {
                    $new = is_scalar( $id ) ? TZSEM_Builtin_Verticals::resolve( $id ) : '';
                    return '' !== $new ? $new : $id;
                };
                if ( is_scalar( $draft['vertical'] ) && '' !== (string) $draft['vertical'] && 'other' !== $draft['vertical'] ) {
                    $draft['vertical'] = $resolve( sanitize_key( (string) $draft['vertical'] ) );
                }
                $draft['trades'] = array_values( array_unique( array_map( $resolve, $draft['trades'] ) ) );
            }
            // The company's saved selection (Workspace, or the local one when Workspace is absent) is the default pick.
            if ( '' === $draft['vertical'] && TZSEM_Vertical_Registry::available() ) {
                $sel = TZSEM_Vertical_Registry::selection();
                if ( 'ok' === $sel['status'] && $sel['primary'] ) {
                    $draft['vertical'] = $sel['primary'];
                    $draft['trades']   = array_slice( array_values( array_unique( array_merge( array( $sel['primary'] ), (array) $sel['trades'] ) ) ), 0, TZSEM_Vertical_Registry::MAX_TRADES );
                }
            }
            return $draft;
        }

        /** Every vertical id the picker may accept: installed packs plus the built-in catalogue. */
        private static function allowed_vertical_ids( array $packs )
        {
            $ids = array_map( 'strval', array_keys( $packs ) );
            if ( class_exists( 'TZSEM_Builtin_Verticals' ) ) {
                foreach ( (array) TZSEM_Builtin_Verticals::ids_by_category() as $group ) {
                    $ids = array_merge( $ids, array_map( 'strval', (array) $group ) );
                }
            }
            return array_flip( array_values( array_unique( $ids ) ) );
        }

        /**
         * Picker groups: category id => array( 'label', 'items' => array( id, name, icon, tagline ) ).
         * Installed packs that the built-in catalogue does not list go in a final group, so none are hidden.
         */
        private static function picker_groups( array $packs )
        {
            $groups  = array();
            $listed  = array();
            if ( class_exists( 'TZSEM_Builtin_Verticals' ) && class_exists( 'TZSEM_Vertical_Registry' ) ) {
                $labels = (array) TZSEM_Builtin_Verticals::categories();
                $lists  = (array) TZSEM_Vertical_Registry::builtin_list_for_ui();
                foreach ( array_unique( array_merge( array_keys( $labels ), array_keys( $lists ) ) ) as $category ) {
                    $items = array();
                    foreach ( (array) ( $lists[ $category ] ?? array() ) as $v ) {
                        if ( empty( $v['id'] ) ) { continue; }
                        $items[]              = array(
                            'id'      => (string) $v['id'],
                            'name'    => (string) ( $v['name'] ?? $v['id'] ),
                            'icon'    => (string) ( $v['icon'] ?? '' ),
                            'tagline' => (string) ( $v['tagline'] ?? '' ),
                        );
                        $listed[ (string) $v['id'] ] = true;
                    }
                    if ( array() !== $items ) {
                        $groups[ (string) $category ] = array( 'label' => (string) ( $labels[ $category ] ?? $category ), 'items' => $items );
                    }
                }
            }
            $extra = array();
            foreach ( $packs as $id => $p ) {
                // A renamed pack is already listed under its new id, so its old id is not offered twice.
                if ( isset( $listed[ (string) $id ] ) || ! empty( $p['alias_of'] ) ) { continue; }
                $extra[] = array(
                    'id'      => (string) $id,
                    'name'    => (string) ( $p['name'] ?? $id ),
                    'icon'    => (string) ( $p['icon'] ?? '' ),
                    'tagline' => (string) ( $p['tagline'] ?? '' ),
                );
            }
            if ( array() !== $extra ) {
                $groups['installed-packs'] = array( 'label' => __( 'Other installed packs', 'titan-zero-scheduling-enquiries-manager' ), 'items' => $extra );
            }
            return $groups;
        }

        private static function save_draft( array $d )
        {
            TZSEM_Scoped_Store::update( self::DRAFT, $d );
        }

        /************************ POST HANDLING *****************************/

        /** Tags and attributes the wizard's form openers and hidden fields use. Everything else is stripped. */
        private static function form_allowed_html()
        {
            return array(
                'form'  => array( 'method' => true, 'action' => true, 'enctype' => true ),
                'input' => array( 'type' => true, 'id' => true, 'name' => true, 'value' => true ),
            );
        }

        public function handle_post()
        {
            if ( ! isset( $_POST['tz_sem_setup_action'] ) ) return;
            // Setup mutates company settings and must never be invoked with a mixed-method request.
            TZSEM_Admin_Write_Guard::enforce( 400, 1048576 );
            if ( ! current_user_can( 'tz_sem_access' ) ) {
                wp_die( esc_html__( 'You are not allowed to change setup settings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            // Setup is tenant-owned: a WordPress capability alone never authorizes
            // changing another company's calendars or importing their services.
            if ( ! class_exists( 'TZSEM_Scoped_Store', false ) || TZSEM_Scoped_Store::company_id() < 1 ) {
                wp_die( esc_html__( 'Select a company before running setup.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
            }
            check_admin_referer( 'tz_sem_setup', 'tz_sem_setup_nonce' );

            $action = sanitize_key( tzsem_request_text( 'post', 'tz_sem_setup_action' ) );
            $draft  = self::draft();
            $packs  = TZSEM_Vertical_Packs::available();

            if ( in_array( $action, array( 'quick_start', 'quick_review', 'quick_finish' ), true ) ) {
                if ( ! current_user_can( 'manage_options' ) ) {
                    wp_die( esc_html__( 'Administrator access required.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                }
                $this->handle_quick( $action, $packs );
                return;
            }

            if ( 'vertical' === $action ) {
                $picked = sanitize_key( tzsem_request_text( 'post', 'vertical' ) );
                if ( 'other' === $picked ) {
                    $draft['vertical'] = 'other';
                    $draft['trades']   = array();
                    self::save_draft( $draft );
                    return self::go( 2 );
                }
                // trades[] is an array of ids: each entry is unslashed and sanitised. Unknown ids are dropped below.
                $raw_trades = isset( $_POST['trades'] ) ? map_deep( wp_unslash( $_POST['trades'] ), 'sanitize_key' ) : array();
                $raw_trades = is_array( $raw_trades ) ? $raw_trades : array();
                $allowed    = self::allowed_vertical_ids( $packs );
                $primary    = isset( $allowed[ $picked ] ) ? $picked : '';
                $trades     = array();
                if ( '' !== $primary ) {
                    // The primary goes first, then the other trades in the order posted. Dedupe, then cap at MAX_TRADES.
                    $extra = array();
                    foreach ( $raw_trades as $t ) {
                        if ( is_string( $t ) && '' !== $t && isset( $allowed[ $t ] ) && $t !== $primary ) { $extra[] = $t; }
                    }
                    $trades = array_slice( array_values( array_unique( array_merge( array( $primary ), $extra ) ) ), 0, TZSEM_Vertical_Registry::MAX_TRADES );
                    // The full list goes to the local selection. If it refuses, the user stays on this step.
                    $saved = TZSEM_Vertical_Registry::save_local_selection( array( 'primary' => $primary, 'trades' => $trades ) );
                    if ( true !== $saved ) {
                        return self::go( 1, TZSEM_Vertical_Registry::message( $saved ) );
                    }
                }
                $draft['vertical'] = $primary;
                $draft['trades']   = $trades;
                self::save_draft( $draft );
                return self::go( 2 );
            }

            if ( 'sources' === $action ) {
                $raw_sources = isset( $_POST['sources'] ) ? map_deep( wp_unslash( $_POST['sources'] ), 'sanitize_text_field' ) : array();
                if ( ! is_array( $raw_sources ) || count( $raw_sources ) > 5 ) {
                    wp_die( esc_html__( 'Invalid service sources.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                }
                $sources = array();
                foreach ( $raw_sources as $source ) {
                    if ( ! is_string( $source ) || ! in_array( $source, array( 'pack', 'site', 'plugins', 'csv', 'url' ), true ) ) {
                        wp_die( esc_html__( 'Invalid service source.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                    }
                    $sources[] = $source;
                }
                $sources = array_unique( $sources );
                $items = array();
                if ( in_array( 'pack', $sources, true ) && isset( $packs[ $draft['vertical'] ] ) ) {
                    $pack = $packs[ $draft['vertical'] ];
                    foreach ( (array) $pack['service_types'] as $s ) {
                        $items[] = array( 'name' => self::clean_name( $s ), 'price' => '', 'source' => 'pack: ' . $pack['name'] );
                    }
                }
                global $wpdb;
                if ( in_array( 'site', $sources, true ) ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time read of the site's form definitions while the wizard builds its candidate list; caching would only risk stale data.
                    $forms = $wpdb->get_results( $wpdb->prepare(
                        'SELECT form_name AS name, form_structure AS structure FROM %i WHERE company_id = %d LIMIT 500',
                        $wpdb->prefix . TZSEM_Tables::FORMS,
                        TZSEM_Scoped_Store::company_id()
                    ), ARRAY_A );
                    if ( ! is_array( $forms ) || ! empty( $wpdb->last_error ) ) {
                        return self::go( 2, __( 'Calendar services could not be loaded. Please retry.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    $items = array_merge( $items, self::candidates_from_forms( $forms ) );
                }
                if ( in_array( 'plugins', $sources, true ) ) {
                    $items = array_merge( $items, self::candidates_from_tables( $wpdb, TZSEM_Scoped_Store::company_id() ) );
                }
                // The upload is checked with is_uploaded_file(), its size and its extension, then parsed as data.
                if ( in_array( 'csv', $sources, true ) ) {
                    $upload = isset( $_FILES['services_csv'] ) && is_array( $_FILES['services_csv'] ) ? array(
                        'error'    => isset( $_FILES['services_csv']['error'] ) ? intval( $_FILES['services_csv']['error'] ) : null,
                        'tmp_name' => isset( $_FILES['services_csv']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['services_csv']['tmp_name'] ) ) : null,
                        'size'     => isset( $_FILES['services_csv']['size'] ) ? intval( $_FILES['services_csv']['size'] ) : null,
                        'name'     => isset( $_FILES['services_csv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['services_csv']['name'] ) ) : null,
                    ) : null;
                    if ( ! is_array( $upload ) || ! isset( $upload['error'], $upload['tmp_name'], $upload['size'], $upload['name'] ) ||
                         ! is_int( $upload['error'] ) || UPLOAD_ERR_OK !== $upload['error'] ||
                         ! is_int( $upload['size'] ) || $upload['size'] < 1 || $upload['size'] > self::MAX_CSV ||
                         ! is_string( $upload['tmp_name'] ) || ! is_string( $upload['name'] ) ||
                         'csv' !== strtolower( pathinfo( sanitize_file_name( $upload['name'] ), PATHINFO_EXTENSION ) ) ||
                         ! is_uploaded_file( $upload['tmp_name'] ) ) {
                        return self::go( 2, __( 'Invalid CSV upload. Select a CSV file up to 256 KB.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    require_once ABSPATH . 'wp-admin/includes/file.php';
                    if ( ! WP_Filesystem() || ! isset( $GLOBALS['wp_filesystem'] ) ) {
                        return self::go( 2, __( 'File storage is unavailable.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    $csv_text = $GLOBALS['wp_filesystem']->get_contents( $upload['tmp_name'] );
                    if ( ! is_string( $csv_text ) || strlen( $csv_text ) > self::MAX_CSV ) {
                        return self::go( 2, __( 'CSV file could not be read.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    $items = array_merge( $items, self::candidates_from_csv( $csv_text ) );
                }
                $url = trim( esc_url_raw( tzsem_request_text( 'post', 'web_url' ) ) );
                if ( in_array( 'url', $sources, true ) && 0 === stripos( $url, 'https://' ) && TZSEM_MissedCall::is_https( $url ) ) {
                    // wp_safe_remote_get() refuses private and loopback hosts. The page is read once and only parsed as text.
                    // The read limit is one byte above MAX_HTML: a transport that cuts the body at the limit then leaves
                    // more than MAX_HTML bytes, so the length check below refuses an oversized page instead of parsing a cut-off one.
                    $resp = wp_safe_remote_get( $url, array( 'timeout' => 10, 'redirection' => 3, 'limit_response_size' => self::MAX_HTML + 1 ) );
                    if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
                        return self::go( 2, __( 'The service web page could not be fetched safely.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    $body = wp_remote_retrieve_body( $resp );
                    if ( ! is_string( $body ) || strlen( $body ) > self::MAX_HTML ) {
                        return self::go( 2, __( 'Invalid service web page response.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    $items = array_merge( $items, self::candidates_from_html( $body ) );
                }
                $draft['candidates'] = self::merge_candidates( $items );
                self::save_draft( $draft );
                return self::go( 3 );
            }

            if ( 'services' === $action ) {
                $selected = isset( $_POST['services'] ) ? map_deep( wp_unslash( $_POST['services'] ), 'sanitize_text_field' ) : array();
                if ( ! is_array( $selected ) || count( $selected ) > self::MAX_SERVICES ) {
                    wp_die( esc_html__( 'Invalid service selection.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                }
                $chosen = array();
                foreach ( $selected as $value ) {
                    if ( ! is_string( $value ) && ! is_int( $value ) ) {
                        wp_die( esc_html__( 'Invalid service identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                    }
                    $index = (string) $value;
                    if ( ! preg_match( '/^(?:0|[1-9][0-9]{0,5})$/D', $index ) || ! isset( $draft['candidates'][ (int) $index ] ) ) {
                        wp_die( esc_html__( 'Unknown service identifier.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                    }
                    $chosen[ (int) $index ] = $draft['candidates'][ (int) $index ];
                }
                $typed = self::parse_services_text( sanitize_textarea_field( tzsem_request_text( 'post', 'extra_services' ) ) );
                $draft['services'] = self::merge_candidates( array_merge( $chosen, $typed ) );
                self::save_draft( $draft );
                return self::go( 4 );
            }

            if ( 'answers' === $action ) {
                $pack = $packs[ $draft['vertical'] ] ?? null;
                if ( $pack ) {
                    $pack_count = count( (array) $pack['kb'] );
                    $kq  = (array) map_deep( wp_unslash( $_POST['kb_q'] ?? array() ), 'sanitize_text_field' );
                    $ka  = (array) map_deep( wp_unslash( $_POST['kb_a'] ?? array() ), 'sanitize_textarea_field' );
                    $kd  = (array) map_deep( wp_unslash( $_POST['kb_del'] ?? array() ), 'sanitize_text_field' );
                    $nq  = (array) map_deep( wp_unslash( $_POST['kb_nq'] ?? array() ), 'sanitize_text_field' );
                    $na  = (array) map_deep( wp_unslash( $_POST['kb_na'] ?? array() ), 'sanitize_textarea_field' );
                    $raw = array( 'kb' => array(), 'catalog' => array(), 'kb_removed' => array(), 'kb_added' => array() );
                    foreach ( $kq as $i => $q ) {
                        $i       = (int) $i;
                        $deleted = array_key_exists( $i, $kd );
                        if ( $i < $pack_count ) {
                            if ( $deleted ) {
                                $raw['kb_removed'][] = $i;
                            } else {
                                $raw['kb'][ $i ] = array( 'q' => $q, 'a' => $ka[ $i ] ?? '' );
                            }
                        } elseif ( ! $deleted ) {
                            // Questions the site added earlier, shown again on this page.
                            $raw['kb_added'][] = array( 'q' => $q, 'a' => $ka[ $i ] ?? '' );
                        }
                    }
                    foreach ( array_keys( $nq ) as $k ) {
                        $raw['kb_added'][] = array( 'q' => $nq[ $k ] ?? '', 'a' => $na[ $k ] ?? '' );
                    }
                    $cl = (array) map_deep( wp_unslash( $_POST['cat_label'] ?? array() ), 'sanitize_text_field' );
                    $cp = (array) map_deep( wp_unslash( $_POST['cat_price'] ?? array() ), 'sanitize_text_field' );
                    foreach ( (array) $pack['catalog'] as $i => $item ) {
                        $raw['catalog'][ $i ] = array( 'label' => $cl[ $i ] ?? '', 'unit_price' => $cp[ $i ] ?? '' );
                    }
                    $draft['answers'] = array(
                        'vertical' => $draft['vertical'],
                        'edits'    => TZSEM_Vertical_Packs::clean_edits( $raw, $pack ),
                    );
                    self::save_draft( $draft );
                }
                return self::go( 5 );
            }

            if ( 'business' === $action ) {
                $choice = sanitize_key( tzsem_request_text( 'post', 'booking_choice' ) );
                if ( ! in_array( $choice, array( 'new', 'page', 'link' ), true ) ) {
                    $choice = 'new';
                }
                $page_id = absint( tzsem_request_text( 'post', 'booking_page_id' ) );
                $link    = esc_url_raw( trim( (string) tzsem_request_text( 'post', 'booking_link' ) ) );
                // The calendar select: 0 is the default calendar. Any other ID must belong to this company.
                $calendar_id = absint( tzsem_request_text( 'post', 'booking_calendar_id' ) );
                if ( ! TZSEM_Booking_Page::is_valid_calendar( $calendar_id ) ) {
                    wp_die( esc_html__( 'Unknown calendar.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                }
                $fields  = array(
                    'business_name'       => tzsem_request_text( 'post', 'business_name' ),
                    'service_area'        => tzsem_request_text( 'post', 'service_area' ),
                    'booking_choice'      => $choice,
                    'booking_page_id'     => 0,
                    'booking_url'         => '',
                    'booking_calendar_id' => 'new' === $choice ? $calendar_id : 0,
                );
                if ( 'page' === $choice ) {
                    if ( ! TZSEM_Booking_Page::is_valid_choice( $page_id ) ) {
                        return self::go( 5, __( 'Choose a page for your booking form, or pick another option.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    $fields['booking_page_id'] = $page_id;
                    $fields['booking_url']     = TZSEM_Booking_Page::url_for( $page_id );
                } elseif ( 'link' === $choice ) {
                    if ( ! preg_match( '#^https://#i', $link ) ) {
                        return self::go( 5, __( 'Paste a booking address that starts with https://.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    $fields['booking_url'] = $link;
                }
                self::merge_details( $draft, $fields );
                return self::go( 'hours' );
            }

            if ( 'hours' === $action ) {
                // Optional. Blank stays blank: no hours are ever assumed (owner-approved default on #400).
                $hours  = sanitize_textarea_field( wp_unslash( (string) ( $_POST['opening_hours'] ?? '' ) ) );
                $fields = array( 'opening_hours' => mb_substr( trim( $hours ), 0, self::MAX_HOURS, 'UTF-8' ) );
                self::merge_details( $draft, $fields );
                return self::go( 6 );
            }

            if ( 'pricing' === $action ) {
                $fields = array();
                foreach ( self::policy_fields( 'price' ) as $k => $spec ) {
                    $fields[ $k ] = tzsem_request_text( 'post', $k );
                }
                self::merge_details( $draft, $fields );
                return self::go( 7 );
            }

            if ( 'policies' === $action ) {
                $fields = array();
                foreach ( self::policy_fields( 'other' ) as $k => $spec ) {
                    $fields[ $k ] = tzsem_request_text( 'post', $k );
                }
                self::merge_details( $draft, $fields );
                return self::go( 8 );
            }

            if ( 'confirm' === $action ) {
                $fields = array(
                    'sms_url'         => tzsem_request_text( 'post', 'sms_url' ),
                    'sms_auth_header' => tzsem_request_text( 'post', 'sms_auth_header' ),
                    'sms_auth_value'  => tzsem_request_text( 'post', 'sms_auth_value' ),
                    'missed_call_on'  => ! empty( $_POST['missed_call_on'] ) ? '1' : '',
                    'intake_mode'     => TZSEM_Intake_Mode::normalize( sanitize_key( tzsem_request_text( 'post', 'intake_mode' ) ) ),
                );
                self::merge_details( $draft, $fields );
                return self::go( 9 );
            }

            if ( 'ai_setup' === $action ) {
                $raw_picks = isset( $_POST['ai_pick'] ) ? map_deep( wp_unslash( $_POST['ai_pick'] ), 'sanitize_key' ) : array();
                $picks     = is_array( $raw_picks ) ? array_slice( array_values( array_filter( $raw_picks, 'is_string' ) ), 0, 20 ) : array();
                $written   = self::apply_ai_setup( $draft, $picks );
                wp_safe_redirect( add_query_arg( array( 'page' => 'tzsem-setup', 'step' => '9', 'ai_saved' => (string) $written ), admin_url( 'admin.php' ) ) );
                exit;
            }

            if ( 'finish' === $action ) {
                $d = $draft['details'];
                // Finish needs the details step: without it there is nothing valid to install or to write.
                if ( ! is_array( $d ) || ! array_key_exists( 'intake_mode', $d ) || ! array_key_exists( 'business_name', $d ) ) {
                    return self::go( 5, __( 'Complete the details step before finishing setup.', 'titan-zero-scheduling-enquiries-manager' ) );
                }
                $secret = '';
                $current = TZSEM_Addon_Support::global_settings( 'missed_call', TZSEM_MissedCall::defaults() );
                if ( ! empty( $d['missed_call_on'] ) && '' === $current['inbound_secret'] ) {
                    require_once dirname( __DIR__, 2 ) . '/includes/class-tzsem-signed-request.php';
                    $secret = TZSEM_Signed_Request::new_secret();
                }
                // Check the missed-call settings before anything is written.
                if ( ! empty( $d['missed_call_on'] ) ) {
                    $err = TZSEM_MissedCall::settings_error( self::missed_call_settings( $d, $secret ) );
                    if ( '' !== $err ) return self::go( 8, $err );
                }
                // Resolve the booking page now, so a page is only created when setup finishes.
                if ( 'new' === ( $d['booking_choice'] ?? 'new' ) ) {
                    if ( empty( $d['booking_page_id'] ) ) {
                        $created = TZSEM_Booking_Page::create( '', (int) ( $d['booking_calendar_id'] ?? 0 ) );
                        if ( is_wp_error( $created ) ) return self::go( 5, __( 'The booking page could not be created. Try again, or choose a page you already have.', 'titan-zero-scheduling-enquiries-manager' ) );
                        $d['booking_page_id'] = (int) $created;
                        $draft['details']['booking_page_id'] = (int) $created;
                        self::save_draft( $draft );
                    }
                    $d['booking_url'] = TZSEM_Booking_Page::url_for( (int) $d['booking_page_id'] );
                }
                // Save details and edits with the first installation under one company-wide claim.
                $answers = $draft['answers'] ?? array();
                $edits = isset( $packs[ $draft['vertical'] ] ) && ! empty( $answers ) && ( $answers['vertical'] ?? '' ) === $draft['vertical']
                    ? (array) ( $answers['edits'] ?? array() ) : null;
                $result = TZSEM_Vertical_Packs::prepare_install( $draft['vertical'], $edits, static function ( $ctx ) use ( $d, $draft ) {
                    return self::apply_pack_details( $ctx, $d, $draft['services'] );
                } );
                if ( is_wp_error( $result ) || false === $result ) {
                    // Redirect only trusted local translated text, not an arbitrary extension-provided error message.
                    $code = is_wp_error( $result ) ? $result->get_error_code() : '';
                    if ( 'pack_ownership_conflict' === $code ) {
                        return self::go( 8, __( 'Pack ownership is ambiguous. Ask the site owner to review the saved pack, prompt and catalogue before changing it.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    if ( 'tzsem_pack_state_invalid' === $code ) {
                        return self::go( 8, __( 'Stored pack settings have an invalid format. No pack changes were made. Ask the site owner to review the saved settings.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    if ( 'tzsem_pack_mutation_blocked' === $code ) {
                        return self::go( 8, __( 'Pack changes are blocked or may be incomplete. Refresh and check the recovery notice before retrying.', 'titan-zero-scheduling-enquiries-manager' ) );
                    }
                    return self::go( 8, __( 'The pack could not be prepared. Check the saved pack and try again only if no recovery is required.', 'titan-zero-scheduling-enquiries-manager' ) );
                }
                $err = self::apply_nonpack_details( $d, $result, $secret );
                if ( '' !== $err ) return self::go( 8, $err );

                // Enquiry tags: only the suggested tags the administrator left ticked are stored, in the per-site list.
                $ticked = isset( $_POST['ai_tags'] ) ? array_map( 'sanitize_text_field', (array) map_deep( wp_unslash( $_POST['ai_tags'] ), 'sanitize_text_field' ) ) : array();
                self::save_ticked_tags( $draft, $ticked );

                // Booking intake: the chosen mode becomes the site default and applies to every calendar in the setup.
                $tzsem_intake = TZSEM_Intake_Mode::normalize( $d['intake_mode'] ?? '' );
                TZSEM_Intake_Mode::set_default( $tzsem_intake );
                global $wpdb;
                $tzsem_intake_ids = $wpdb->get_col( $wpdb->prepare(
                    'SELECT id FROM %i WHERE company_id = %d',
                    $wpdb->prefix . TZSEM_Tables::FORMS,
                    TZSEM_Scoped_Store::company_id()
                ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table name, bound with %i.
                foreach ( (array) $tzsem_intake_ids as $tzsem_intake_id ) {
                    TZSEM_Intake_Mode::set_for_form( (int) $tzsem_intake_id, $tzsem_intake );
                }

                TZSEM_Scoped_Store::update( self::DONE, gmdate( 'Y-m-d H:i' ) . ' UTC' );
                TZSEM_Scoped_Store::delete( self::DRAFT );
                if ( '' !== $secret ) set_transient( 'tz_sem_setup_secret_' . TZSEM_Scoped_Store::company_id() . '_' . get_current_user_id(), $secret, 600 );
                return self::go( 'done' );
            }
        }

        private static function go( $step, $error = '' )
        {
            $args = array( 'page' => 'tzsem-setup', 'step' => (string) $step );
            if ( '' !== $error ) $args['error'] = rawurlencode( $error );
            wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
            exit;
        }

        /************************ SCREENS *****************************/

        /** Policy fields on the pricing page. Everything else from default_vars() goes to the optional page. */
        const PRICE_FIELDS = array( 'price_note', 'callout_note', 'deposit_note', 'payment_note', 'minimum_note', 'discount_note', 'cancellation_notice', 'warranty_note', 'guarantee_note' );

        /** @return array key => spec for the policy group: 'price' or 'other'. */
        private static function policy_fields( $group )
        {
            $all = TZSEM_Vertical_Packs::default_vars();
            if ( 'price' === $group ) {
                return array_intersect_key( $all, array_flip( self::PRICE_FIELDS ) );
            }
            return array_diff_key( $all, array_flip( self::PRICE_FIELDS ) );
        }

        /** Shows each policy as a plain question, with its current wording and an example. */
        private static function render_policy_fields( array $fields, array $d )
        {
            $current = TZSEM_Vertical_Packs::vars();
            foreach ( $fields as $key => $spec ) {
                $value = ( isset( $d[ $key ] ) && '' !== $d[ $key ] ) ? $d[ $key ] : ( $current[ $key ] ?? '' );
                echo '<p><label><strong>' . esc_html( $spec['label'] ) . '</strong><br>';
                echo '<textarea class="large-text" rows="2" name="' . esc_attr( $key ) . '">' . esc_textarea( $value ) . '</textarea></label>';
                if ( ! empty( $spec['help'] ) ) {
                    echo '<br><span class="description">' . esc_html( $spec['help'] ) . '</span>';
                }
                echo '</p>';
            }
        }

        /** The booking page choice: create one, use an existing page, or paste a link. */
        private static function render_booking_choice( array $d )
        {
            $choice = in_array( $d['booking_choice'] ?? '', array( 'new', 'page', 'link' ), true ) ? $d['booking_choice'] : 'new';
            $chosen_page     = absint( $d['booking_page_id'] ?? 0 );
            $chosen_calendar = absint( $d['booking_calendar_id'] ?? 0 );
            echo '<fieldset><legend><strong>' . esc_html__( 'Where do customers book?', 'titan-zero-scheduling-enquiries-manager' ) . '</strong></legend>';
            echo '<p><label><input type="radio" name="booking_choice" value="new" ' . checked( $choice, 'new', false ) . ' /> ' . esc_html__( 'Create a booking page for me. It will be published as "Book an appointment". (Recommended)', 'titan-zero-scheduling-enquiries-manager' ) . '</label></p>';
            echo '<p><label><input type="radio" name="booking_choice" value="page" ' . checked( $choice, 'page', false ) . ' /> ' . esc_html__( 'Use a page I already have on this website:', 'titan-zero-scheduling-enquiries-manager' ) . '</label><br>';
            echo '<select name="booking_page_id" aria-label="' . esc_attr__( 'Use a page I already have on this website:', 'titan-zero-scheduling-enquiries-manager' ) . '"><option value="0">' . esc_html__( 'Choose a page', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
            foreach ( TZSEM_Booking_Page::choices() as $page ) {
                echo '<option value="' . (int) $page['id'] . '" ' . selected( $chosen_page, (int) $page['id'], false ) . '>' . esc_html( $page['title'] ) . '</option>';
            }
            echo '</select></p>';
            echo '<p><label><strong>' . esc_html__( 'Calendar for the booking form:', 'titan-zero-scheduling-enquiries-manager' ) . '</strong><br>';
            echo '<select name="booking_calendar_id"><option value="0" ' . selected( $chosen_calendar, 0, false ) . '>' . esc_html__( 'Default calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
            foreach ( TZSEM_Booking_Page::calendar_choices() as $calendar_id => $calendar_name ) {
                echo '<option value="' . (int) $calendar_id . '" ' . selected( $chosen_calendar, (int) $calendar_id, false ) . '>' . esc_html( $calendar_name ) . '</option>';
            }
            echo '</select></label><br><span class="description">' . esc_html__( 'Only used when the booking page is created. For a page you already have, set the calendar in that page.', 'titan-zero-scheduling-enquiries-manager' ) . '</span></p>';
            echo '<p><label><input type="radio" name="booking_choice" value="link" ' . checked( $choice, 'link', false ) . ' /> ' . esc_html__( 'My booking page is somewhere else. Paste its web address:', 'titan-zero-scheduling-enquiries-manager' ) . '</label><br>';
            echo '<input type="url" class="large-text" name="booking_link" placeholder="https://" aria-label="' . esc_attr__( 'My booking page is somewhere else. Paste its web address:', 'titan-zero-scheduling-enquiries-manager' ) . '" value="' . esc_attr( $d['booking_url'] ?? '' ) . '" /></p>';
            echo '</fieldset>';
        }

        /**
         * Read-only AI setup check (issue #40). Lists what is missing before AI can be turned on, and the suggestions
         * that a later confirmation step could apply. Setup never applies them here, and booking never needs AI.
         */
        private static function render_ai_setup_review( array $draft )
        {
            if ( ! class_exists( 'TZSEM_Ai_Setup_Check' ) ) return;
            $review = TZSEM_Ai_Setup_Check::review( self::ai_setup_state( $draft ) );

            echo '<h3>' . esc_html__( 'AI setup check', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
            echo '<p class="description">' . esc_html__( 'AI stays off. Setup does not change anything listed below, and booking works without AI.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';

            if ( empty( $review['missing'] ) ) {
                echo '<p>' . esc_html__( 'Nothing is missing for AI.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            } else {
                echo '<p><strong>' . esc_html__( 'Missing configuration:', 'titan-zero-scheduling-enquiries-manager' ) . '</strong></p><ul>';
                foreach ( $review['missing'] as $item ) {
                    $note = $item['required'] ? __( '(needed before AI can be turned on)', 'titan-zero-scheduling-enquiries-manager' ) : __( '(optional)', 'titan-zero-scheduling-enquiries-manager' );
                    echo '<li>' . esc_html( $item['label'] . ' ' . $note . ': ' . $item['hint'] ) . '</li>';
                }
                echo '</ul>';
            }

            // The gate is shown, not changed here: AI stays off until every required item is in place (opening hours are not collected by this wizard yet).
            if ( ! $review['gate']['allowed'] ) {
                echo '<p class="description">' . esc_html__( 'AI stays off. Turn it on from the AI services screen once every item above is in place.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            }

            if ( ! empty( $review['suggestions'] ) ) {
                echo '<p><strong>' . esc_html__( 'Suggestions for you to review:', 'titan-zero-scheduling-enquiries-manager' ) . '</strong></p>';
                echo wp_kses( '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=9' ) ) . '">' . wp_nonce_field( 'tz_sem_setup', 'tz_sem_setup_nonce', true, false ), self::form_allowed_html() );
                echo '<input type="hidden" name="tz_sem_setup_action" value="ai_setup" />';
                echo '<ul>';
                foreach ( $review['suggestions'] as $suggestion ) {
                    $text = TZSEM_Ai_Setup_Check::describe( $suggestion );
                    if ( 'tags' === $suggestion['type'] ) {
                        // Tags have no saved place yet, so they are listed but never ticked.
                        $not_saved = __( 'not saved by this step', 'titan-zero-scheduling-enquiries-manager' );
                        echo '<li>' . esc_html( $text . ' (' . $not_saved . ')' ) . '</li>';
                        continue;
                    }
                    echo '<li><label><input type="checkbox" name="ai_pick[]" value="' . esc_attr( $suggestion['id'] ) . '" /> ' . esc_html( $text ) . '</label></li>';
                }
                echo '</ul>';
                echo '<p class="description">' . esc_html__( 'Ticked FAQs are saved as not approved, so they are not answered from until you approve them in the FAQ screen. Nothing is added unless you tick it.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo '<p><button class="button" type="submit">' . esc_html__( 'Save the ticked suggestions', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            }
        }

        /**
         * Writes the ticked AI setup suggestions (issue #450). Only ids the current review still offers are written.
         * FAQs go to the FAQ index unapproved. Tags are not written. The greeting is not offered here (written at first contact, #400).
         */
        private static function apply_ai_setup( array $draft, array $picks )
        {
            // Issue #558: suggestions go to the FAQ answers store that FAQ search and the Answer Box read
            // (TZSEM_Knowledge_Store), as drafts. The earlier store (TZSEM_Faq_Retrieval) was never loaded at boot,
            // so ticked suggestions were silently not saved.
            if ( ! class_exists( 'TZSEM_Ai_Setup_Check' ) || ! class_exists( 'TZSEM_FAQ_Answers_Admin' ) ) return 0;
            $state = self::ai_setup_state( $draft );
            $plan  = TZSEM_Ai_Setup_Check::plan_apply( $state, $picks );
            $written = 0;
            if ( ! empty( $plan['faqs'] ) ) {
                $store = TZSEM_FAQ_Answers_Admin::store();
                foreach ( $plan['faqs'] as $faq ) {
                    $result = $store->save_entry( array( 'question' => $faq['question'], 'answer' => $faq['answer'], 'keywords' => array(), 'lang' => 'en', 'status' => TZSEM_Knowledge_Store::STATUS_DRAFT ) );
                    if ( ! empty( $result['ok'] ) ) { $written++; }
                }
            }
            return $written;
        }

        /** Setup values for the AI check, read from the draft and the saved business profile. */
        private static function ai_setup_state( array $draft )
        {
            $profile = TZSEM_Scoped_Store::get( 'tz_sem_business_profile', array() );
            if ( ! is_array( $profile ) ) $profile = array();
            $name = (string) ( $draft['details']['business_name'] ?? ( $profile['name'] ?? '' ) );
            $services = array();
            foreach ( (array) ( $draft['services'] ?? array() ) as $service ) {
                if ( is_array( $service ) && isset( $service['name'] ) ) $services[] = (string) $service['name'];
            }
            $greeting = TZSEM_Scoped_Store::get( 'tz_sem_ai_greeting', '' );
            // Saved FAQ questions, so an existing FAQ is not suggested again on an upgraded site.
            $faq_questions = array();
            $company = TZSEM_Scoped_Store::company_id();
            if ( $company > 0 && class_exists( 'TZSEM_FAQ_Answers_Admin' ) && class_exists( 'TZSEM_Ai_Setup_Check' ) ) {
                $faq_questions = TZSEM_Ai_Setup_Check::faq_questions_from_entries( array_values( TZSEM_FAQ_Answers_Admin::store()->entries( true ) ) );
            }
            return array(
                'business_name'       => $name,
                'services'            => $services,
                'greeting'            => is_string( $greeting ) ? $greeting : '',
                'hours_configured'    => '' !== trim( self::hours_text( $draft ) ),
                'faq_questions'       => $faq_questions,
                'tags'                => class_exists( 'TZSEM_Ai_Setup_Check' ) ? TZSEM_Ai_Setup_Check::saved_tags() : array(),
                'connector_available' => function_exists( 'has_filter' ) && has_filter( TZSEM_Ai_Free_Core::HOSTED_FILTER ),
            );
        }

        /** Opening hours: the answer typed in this wizard, else the saved value. Empty means missing. */
        private static function hours_text( array $draft )
        {
            $typed = trim( (string) ( $draft['details']['opening_hours'] ?? '' ) );
            if ( '' !== $typed ) { return $typed; }
            $saved = TZSEM_Scoped_Store::get( self::HOURS_KEY, '' );
            return is_string( $saved ) ? $saved : '';
        }

        /**
         * Stores the enquiry tags the administrator ticked on the finish step (#400 T5). Only tags the setup still offers
         * are kept, so a tag typed in by hand or one already saved is ignored. Writes the one per-site list through
         * TZSEM_Ai_Setup_Check::store_confirmed_tags(). Returns the tags added by this call (empty when nothing was stored).
         */
        public static function save_ticked_tags( array $draft, array $ticked )
        {
            if ( ! class_exists( 'TZSEM_Ai_Setup_Check' ) ) return array();
            $offered = self::offered_tags( $draft );
            $chosen  = array_values( array_intersect( $offered, array_map( 'strval', $ticked ) ) );
            if ( empty( $chosen ) ) return array();
            $tag_suggestion = array( 'type' => 'tags', 'value' => $offered, 'source' => 'services' );
            $done = TZSEM_Ai_Setup_Check::store_confirmed_tags( $tag_suggestion, array( 'confirmed' => true, 'value' => $chosen ) );
            return empty( $done['ok'] ) ? array() : $chosen;
        }

        /** Tags suggested for this site (not yet saved), from the setup check. */
        private static function offered_tags( array $draft )
        {
            if ( ! class_exists( 'TZSEM_Ai_Setup_Check' ) ) return array();
            foreach ( TZSEM_Ai_Setup_Check::suggestions( self::ai_setup_state( $draft ) ) as $suggestion ) {
                if ( 'tags' === $suggestion['type'] && is_array( $suggestion['value'] ) ) return array_values( $suggestion['value'] );
            }
            return array();
        }

        /** Tick boxes for the suggested enquiry tags, inside the finish form. None is ticked by default (off by default). */
        private static function render_tag_confirmation( array $draft )
        {
            $tags = self::offered_tags( $draft );
            if ( empty( $tags ) ) return;
            echo '<fieldset><legend><strong>' . esc_html__( 'Enquiry tags (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '</strong></legend>';
            echo '<p class="description">' . esc_html__( 'Tick each tag you want. Nothing is saved unless you tick it. The ticked tags are saved when you finish setup.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            foreach ( $tags as $tag ) {
                echo '<p><label><input type="checkbox" name="ai_tags[]" value="' . esc_attr( $tag ) . '" /> ' . esc_html( $tag ) . '</label></p>';
            }
            echo '</fieldset>';
        }

        /** Short text for the review page. */
        private static function booking_summary( array $d )
        {
            $choice = $d['booking_choice'] ?? 'new';
            if ( 'page' === $choice && ! empty( $d['booking_page_id'] ) ) {
                return __( 'An existing page', 'titan-zero-scheduling-enquiries-manager' );
            }
            if ( 'link' === $choice ) {
                return __( 'Your own link', 'titan-zero-scheduling-enquiries-manager' );
            }
            return __( 'A new page will be created', 'titan-zero-scheduling-enquiries-manager' );
        }

        /** Merges fields from one wizard page into the saved draft details. */
        private static function merge_details( array $draft, array $fields )
        {
            $draft['details'] = array_merge( is_array( $draft['details'] ?? null ) ? $draft['details'] : array(), $fields );
            self::save_draft( $draft );
        }

        /** Separate local draft; the detailed wizard's state and existing site options remain intact. */
        private static function quick_draft() {
            $stored = TZSEM_Scoped_Store::get( self::QUICK_DRAFT, array() );
            return is_array( $stored ) ? $stored : array();
        }

        private static function quick_save( array $draft ) {
            TZSEM_Scoped_Store::update( self::QUICK_DRAFT, $draft );
            return self::quick_draft() === $draft;
        }

        /** Resume is derived from saved state, not an untrusted query parameter. */
        public static function quick_step( array $draft ) {
            if ( ! empty( $draft['saved'] ) ) { return 'quick-launch'; }
            if ( ! empty( $draft['reviewed'] ) ) { return 'quick-launch'; }
            return ! empty( $draft['name'] ) ? 'quick-review' : 'quick-start';
        }

        private function handle_quick( $action, array $packs ) {
            $draft = self::quick_draft();
            if ( 'quick_start' === $action ) {
                $name = trim( sanitize_text_field( tzsem_request_text( 'post', 'business_name' ) ) );
                $vertical = sanitize_key( tzsem_request_text( 'post', 'vertical' ) );
                if ( '' === $name || strlen( $name ) > 190 || ( 'other' !== $vertical && ! isset( self::allowed_vertical_ids( $packs )[$vertical] ) ) ) {
                    self::go( 'quick-start', __( 'Enter a business name and choose your industry.', 'titan-zero-scheduling-enquiries-manager' ) );
                }
                $profile = TZSEM_Scoped_Store::get( 'tz_sem_business_profile', array() );
                $profile = is_array( $profile ) ? $profile : array();
                $names = array();
                if ( class_exists( 'TZSEM_Local_Services' ) ) {
                    foreach ( TZSEM_Local_Services::list( array( 'limit' => 200 ) ) as $service ) { $names[] = (string) $service['name']; }
                }
                foreach ( explode( ',', (string) ( $profile['services'] ?? '' ) ) as $service ) { $names[] = trim( $service ); }
                foreach ( (array) ( $packs[$vertical]['service_types'] ?? array() ) as $service ) { $names[] = (string) $service; }
                // Suggestions are names only. Never assume prices, duration or operating hours.
                $services = self::merge_candidates( self::parse_services_text( implode( "\n", $names ) ) );
                $draft = array(
                    'name' => $name, 'vertical' => $vertical,
                    'area' => sanitize_text_field( tzsem_request_text( 'post', 'service_area' ) ),
                    'services' => array_column( $services, 'name' ),
                    'hours' => (string) TZSEM_Scoped_Store::get( self::HOURS_KEY, '' ),
                    'calendar' => 0, 'mode' => TZSEM_Intake_Mode::default_mode(),
                );
                if ( ! self::quick_save( $draft ) ) { self::go( 'quick-start', __( 'Setup could not be saved. Please retry.', 'titan-zero-scheduling-enquiries-manager' ) ); }
                self::go( 'quick-review' );
            }
            if ( empty( $draft['name'] ) ) { self::go( 'quick-start' ); }
            if ( 'quick_review' === $action ) {
                $calendar = absint( tzsem_request_text( 'post', 'calendar' ) );
                $mode = sanitize_key( tzsem_request_text( 'post', 'intake_mode' ) );
                if ( ! TZSEM_Booking_Page::is_valid_calendar( $calendar ) || ! TZSEM_Intake_Mode::is_valid( $mode ) ) {
                    self::go( 'quick-review', __( 'Choose a valid calendar and confirmation mode.', 'titan-zero-scheduling-enquiries-manager' ) );
                }
                $draft['services'] = array_column( self::merge_candidates( self::parse_services_text( sanitize_textarea_field( tzsem_request_text( 'post', 'services' ) ) ) ), 'name' );
                $draft['hours'] = mb_substr( sanitize_textarea_field( tzsem_request_text( 'post', 'opening_hours' ) ), 0, self::MAX_HOURS, 'UTF-8' );
                $draft['calendar'] = $calendar;
                $draft['mode'] = $mode;
                $draft['reviewed'] = true;
                unset( $draft['saved'] );
                if ( ! self::quick_save( $draft ) ) { self::go( 'quick-review', __( 'Setup could not be saved. Please retry.', 'titan-zero-scheduling-enquiries-manager' ) ); }
                self::go( 'quick-launch' );
            }
            if ( empty( $draft['reviewed'] ) ) { self::go( 'quick-review' ); }
            // Reject stale review forms; replay of an already saved configuration is harmless.
            if ( ! empty( $draft['saved'] ) ) { self::go( 'quick-launch' ); }
            $revision = hash( 'sha256', wp_json_encode( $draft ) );
            if ( ! hash_equals( $revision, tzsem_request_text( 'post', 'revision' ) ) ) { self::go( 'quick-launch', __( 'Setup changed. Review the current details before saving.', 'titan-zero-scheduling-enquiries-manager' ) ); }
            $calendar = (int) $draft['calendar'];
            if ( ! TZSEM_Booking_Page::is_valid_calendar( $calendar ) ) { self::go( 'quick-review', __( 'Choose a valid calendar and confirmation mode.', 'titan-zero-scheduling-enquiries-manager' ) ); }
            // Use existing profile writer, without enabling hosted services, SMS or installing example prices.
            $details = array( 'business_name' => $draft['name'], 'service_area' => $draft['area'], 'opening_hours' => $draft['hours'] );
            $services = array_map( static function ( $name ) { return array( 'name' => $name ); }, $draft['services'] );
            $error = self::apply_details( $details, $services );
            $profile = TZSEM_Scoped_Store::get( 'tz_sem_business_profile', array() );
            if ( '' !== $error || ! is_array( $profile ) || ( $profile['name'] ?? '' ) !== $draft['name'] || ( $profile['area'] ?? '' ) !== $draft['area'] || ( $profile['services'] ?? '' ) !== implode( ', ', $draft['services'] ) || ( '' !== $draft['hours'] && TZSEM_Scoped_Store::get( self::HOURS_KEY, '' ) !== $draft['hours'] ) ) {
                self::go( 'quick-launch', __( 'Business details could not be verified. Please retry.', 'titan-zero-scheduling-enquiries-manager' ) );
            }
            if ( 'other' !== $draft['vertical'] ) {
                $existing = TZSEM_Vertical_Registry::selection();
                $trades = array_slice( array_values( array_unique( array_merge( array( $draft['vertical'] ), (array) ( $existing['trades'] ?? array() ) ) ) ), 0, TZSEM_Vertical_Registry::MAX_TRADES );
                $result = TZSEM_Vertical_Registry::save_local_selection( array( 'primary' => $draft['vertical'], 'trades' => $trades ) );
                if ( true !== $result ) { self::go( 'quick-launch', TZSEM_Vertical_Registry::message( $result ) ); }
            }
            // Only the selected calendar is changed; zero means the default for new calendars.
            $result = $calendar > 0 ? TZSEM_Intake_Mode::set_for_form( $calendar, $draft['mode'] ) : TZSEM_Intake_Mode::set_default( $draft['mode'] );
            if ( true !== $result ) { self::go( 'quick-launch', __( 'Booking confirmation settings could not be saved. Please retry.', 'titan-zero-scheduling-enquiries-manager' ) ); }
            $draft['saved'] = true;
            if ( ! self::quick_save( $draft ) ) { self::go( 'quick-launch', __( 'Setup could not be saved. Please retry.', 'titan-zero-scheduling-enquiries-manager' ) ); }
            self::go( 'quick-launch' );
        }

        /** Provision through the existing native calendar and service handlers, never a second write path. */
        private static function render_quick_provisioning( array $draft ) {
            global $wpdb;
            $company = TZSEM_Scoped_Store::company_id();
            if ( $company < 1 ) { return; }
            $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, form_name, form_structure FROM %i WHERE company_id = %d ORDER BY id', $wpdb->prefix . TZSEM_Tables::FORMS, $company ) );
            if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
                echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Calendar records could not be loaded. Please retry.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
                return;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only outcome; actual state is read below.
            $error = sanitize_key( tzsem_request_text( 'get', 'error' ) );
            $errors = array( 'fields' => __( 'Enter a valid price, duration and capacity.', 'titan-zero-scheduling-enquiries-manager' ), 'duplicate' => __( 'That service already exists in the selected appointment field.', 'titan-zero-scheduling-enquiries-manager' ), 'busy' => __( 'The calendar is busy. Please retry.', 'titan-zero-scheduling-enquiries-manager' ), 'changed' => __( 'The calendar changed. Please review it and retry.', 'titan-zero-scheduling-enquiries-manager' ), 'target' => __( 'Choose a valid appointment field.', 'titan-zero-scheduling-enquiries-manager' ) );
            if ( isset( $errors[$error] ) ) {
                echo '<div class="notice notice-error inline"><p>' . esc_html( $errors[$error] ) . '</p></div>';
            }
            echo '<h3>' . esc_html__( 'Create bookable services', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
            if ( ! $rows ) {
                echo '<p>' . esc_html__( 'Create your first calendar. Review its opening hours before publishing any booking form.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=tzsem' ) ) . '"><input type="hidden" name="a" value="1"><input type="hidden" name="tzsem_return_setup" value="1">';
                wp_nonce_field( 'tz_sem_actions_list', 'anonce' );
                echo '<p><label>' . esc_html__( 'Calendar name', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input name="name" type="text" required maxlength="200" value="' . esc_attr( $draft['name'] ) . '"></label></p><p><button class="button button-primary" type="submit">' . esc_html__( 'Create calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
                return;
            }
            $targets = array(); $names = array(); $selected = '';
            foreach ( $rows as $row ) {
                $id = (int) $row->id;
                if ( ! TZSEM_Admin_Menu::can_manage_calendar( $id ) ) { continue; }
                foreach ( TZSEM_Admin_Menu::services_in( (string) $row->form_structure ) as $service ) { $names[] = strtolower( trim( $service['name'] ) ); }
                foreach ( TZSEM_Admin_Menu::service_fields_in( (string) $row->form_structure ) as $field ) {
                    $target = $id . ':' . bin2hex( $field['name'] );
                    $targets[$target] = $row->form_name . ' — ' . ( $field['title'] ?: $field['name'] );
                    if ( $id === (int) ( $draft['calendar'] ?? 0 ) && '' === $selected ) { $selected = $target; }
                }
            }
            $missing = array_values( array_filter( $draft['services'], static function ( $name ) use ( $names ) { return ! in_array( strtolower( trim( $name ) ), $names, true ); } ) );
            if ( $missing ) {
                echo '<p>' . esc_html__( 'Suggested services not yet found in your accessible calendars:', 'titan-zero-scheduling-enquiries-manager' ) . ' ' . esc_html( implode( ', ', $missing ) ) . '</p>';
            } else {
                echo '<p>' . esc_html__( 'No missing suggested service names were found in your accessible calendars. Check the prices, duration and availability before publishing.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            }
            if ( $targets ) {
                if ( 1 === count( $targets ) ) { $selected = (string) key( $targets ); }
                TZSEM_Admin_Menu::render_service_create_form( $targets, true, $missing[0] ?? '', $selected );
            } else {
                echo '<p>' . esc_html__( 'Add an appointment field to an accessible calendar before creating services.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            }
        }

        /** Same checklist used by Get started; reported facts are not end-to-end verification. */
        private static function render_quick_readiness() {
            $manual = get_option( TZSEM_Setup_Checklist::MANUAL_OPTION, array() );
            $facts  = TZSEM_Setup_Checklist::facts();
            $state  = TZSEM_Setup_Checklist::evaluate( $facts, is_array( $manual ) ? $manual : array() );
            echo '<h3>' . esc_html__( 'Setup checklist', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
            // Issue #558: the same Configured, Published and Tested groups as Get started and the dashboard.
            foreach ( TZSEM_Setup_Checklist::by_stage( $state['steps'] ) as $stage => $group ) {
                if ( 0 === $group['total'] ) { continue; }
                echo '<p class="tzsem-setup-stage tzsem-setup-stage-' . esc_attr( $stage ) . '"><strong>' . esc_html( sprintf(
                    /* translators: 1: stage name (Configured, Published or Tested), 2: steps done in the stage, 3: steps in the stage. */
                    __( '%1$s: %2$d of %3$d', 'titan-zero-scheduling-enquiries-manager' ),
                    $group['label'], $group['done'], $group['total']
                ) ) . '</strong></p><ul>';
                foreach ( $group['steps'] as $key => $step ) {
                    $source = 'self' === $step['source'] ? __( 'you mark this', 'titan-zero-scheduling-enquiries-manager' ) : '';
                    if ( ! empty( $step['detect'] ) ) {
                        $source = ! empty( $facts[ $key ] ) ? __( 'found automatically', 'titan-zero-scheduling-enquiries-manager' ) : __( 'found automatically, or you mark this', 'titan-zero-scheduling-enquiries-manager' );
                    }
                    echo '<li>' . esc_html( $step['label'] ) . ' — ' . esc_html( $step['done'] ? __( 'Done', 'titan-zero-scheduling-enquiries-manager' ) : __( 'To do', 'titan-zero-scheduling-enquiries-manager' ) ) . ( '' !== $source ? ' (' . esc_html( $source ) . ')' : '' ) . '</li>';
                }
                echo '</ul>';
            }
            echo '<p class="description">' . esc_html__( 'Checklist completion does not certify that the public booking journey works.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }

        private function render_quick( $step, array $packs ) {
            if ( ! current_user_can( 'manage_options' ) ) {
                // Issue #558: a staff member who reaches Smart setup sees why and where to go, not a blank page.
                echo '<div class="wrap tzsem-admin-page tzsem-quick-setup"><h1>' . esc_html__( 'Smart setup', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
                echo '<p>' . esc_html__( 'An administrator runs Smart setup. You can still add business details, questions and policies.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=1' ) ) . '">' . esc_html__( 'Add more business details', 'titan-zero-scheduling-enquiries-manager' ) . '</a> <a class="button" href="' . esc_url( admin_url( 'admin.php?page=tzsem' ) ) . '">' . esc_html__( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p></div>';
                return;
            }
            $draft = self::quick_draft();
            if ( 'quick' === $step ) { $step = self::quick_step( $draft ); }
            if ( empty( $draft['name'] ) ) { $step = 'quick-start'; }
            if ( 'quick-launch' === $step && empty( $draft['reviewed'] ) ) { $step = 'quick-review'; }
            $steps = array( 'quick-start' => __( 'Your business', 'titan-zero-scheduling-enquiries-manager' ), 'quick-review' => __( 'Review configuration', 'titan-zero-scheduling-enquiries-manager' ), 'quick-launch' => __( 'Preview and launch', 'titan-zero-scheduling-enquiries-manager' ) );
            echo '<div class="wrap tzsem-admin-page tzsem-quick-setup"><h1>' . esc_html__( 'Smart setup', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
            echo '<p>' . esc_html__( 'Start with your business details. Review local suggestions, then check your booking page. No account or AI connection is required.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            echo '<ol class="tzsem-quick-steps">';
            foreach ( $steps as $key => $label ) { echo '<li' . ( $key === $step ? ' aria-current="step" class="is-current"' : '' ) . '>' . esc_html( $label ) . '</li>'; }
            echo '</ol>';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only error.
            $error = isset( $_GET['error'] ) ? tzsem_request_text( 'get', 'error' ) : '';
            if ( '' !== $error ) { echo '<div class="notice notice-error inline"><p>' . esc_html( rawurldecode( $error ) ) . '</p></div>'; }
            echo '<section class="tzsem-card"><h2>' . esc_html( $steps[$step] ) . '</h2>';
            if ( 'quick-launch' === $step && ! empty( $draft['saved'] ) ) {
                echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Business details and booking confirmation settings saved.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
                echo '<p>' . esc_html__( 'Before going live, configure real services, prices and calendar availability, publish your form and make a test booking. Saving setup does not publish a page or prove booking works.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                self::render_quick_provisioning( $draft );
                self::render_quick_readiness();
                foreach ( array(
                    'tz_sem_services' => __( 'Review services and prices', 'titan-zero-scheduling-enquiries-manager' ),
                    'tz_sem_calendar&manage=1' => __( 'Review calendar availability', 'titan-zero-scheduling-enquiries-manager' ),
                    'tzsem-customer-portal-manager' => __( 'Preview and publish booking portal', 'titan-zero-scheduling-enquiries-manager' ),
                    'tzsem-get-started' => __( 'Verify setup and test booking', 'titan-zero-scheduling-enquiries-manager' ),
                    'tzsem' => __( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ),
                ) as $page => $label ) {
                    echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . $page ) ) . '">' . esc_html( $label ) . '</a></p>';
                }
            } else {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=' . $step ) ) . '">';
                wp_nonce_field( 'tz_sem_setup', 'tz_sem_setup_nonce' );
                if ( 'quick-start' === $step ) {
                    $profile = TZSEM_Scoped_Store::get( 'tz_sem_business_profile', array() );
                    $profile = is_array( $profile ) ? $profile : array();
                    echo '<input type="hidden" name="tz_sem_setup_action" value="quick_start">';
                    echo '<p><label>' . esc_html__( 'Business name', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input class="large-text" name="business_name" required maxlength="190" value="' . esc_attr( $draft['name'] ?? ( $profile['name'] ?? get_bloginfo( 'name' ) ) ) . '"></label></p>';
                    echo '<p><label>' . esc_html__( 'Industry', 'titan-zero-scheduling-enquiries-manager' ) . '<br><select name="vertical" required><option value="">' . esc_html__( 'Choose your industry', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
                    foreach ( self::picker_groups( $packs ) as $group ) {
                        echo '<optgroup label="' . esc_attr( $group['label'] ) . '">';
                        foreach ( $group['items'] as $item ) { echo '<option value="' . esc_attr( $item['id'] ) . '"' . selected( $draft['vertical'] ?? '', $item['id'], false ) . '>' . esc_html( $item['name'] ) . '</option>'; }
                        echo '</optgroup>';
                    }
                    echo '<option value="other"' . selected( $draft['vertical'] ?? '', 'other', false ) . '>' . esc_html__( 'Other vertical (no pack)', 'titan-zero-scheduling-enquiries-manager' ) . '</option></select></label></p>';
                    echo '<p><label>' . esc_html__( 'Service area (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input class="large-text" name="service_area" value="' . esc_attr( $draft['area'] ?? ( $profile['area'] ?? '' ) ) . '"></label></p>';
                } elseif ( 'quick-review' === $step ) {
                    echo '<input type="hidden" name="tz_sem_setup_action" value="quick_review">';
                    echo '<p><label>' . esc_html__( 'Suggested service names — edit or remove any that do not apply', 'titan-zero-scheduling-enquiries-manager' ) . '<br><textarea class="large-text" rows="6" name="services">' . esc_textarea( implode( "\n", $draft['services'] ?? array() ) ) . '</textarea></label></p>';
                    echo '<p class="description">' . esc_html__( 'Review the suggested names here. Add real bookable services with confirmed prices and durations on the next screen.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                    echo '<p><label>' . esc_html__( 'Opening hours (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '<br><textarea class="large-text" rows="3" name="opening_hours">' . esc_textarea( $draft['hours'] ?? '' ) . '</textarea></label></p>';
                    echo '<p><label>' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '<br><select name="calendar"><option value="0">' . esc_html__( 'Default for new calendars', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
                    foreach ( TZSEM_Booking_Page::calendar_choices() as $id => $name ) { echo '<option value="' . (int) $id . '"' . selected( (int) ( $draft['calendar'] ?? 0 ), (int) $id, false ) . '>' . esc_html( $name ) . '</option>'; }
                    echo '</select></label></p><p><label>' . esc_html__( 'Booking confirmation:', 'titan-zero-scheduling-enquiries-manager' ) . '<br><select name="intake_mode">';
                    foreach ( array( 'request' => __( 'After I approve it', 'titan-zero-scheduling-enquiries-manager' ), 'instant' => __( 'Straight away', 'titan-zero-scheduling-enquiries-manager' ) ) as $mode => $label ) { echo '<option value="' . esc_attr( $mode ) . '"' . selected( $draft['mode'] ?? '', $mode, false ) . '>' . esc_html( $label ) . '</option>'; }
                    echo '</select></label></p>';
                } else {
                    echo '<input type="hidden" name="tz_sem_setup_action" value="quick_finish"><input type="hidden" name="revision" value="' . esc_attr( hash( 'sha256', wp_json_encode( $draft ) ) ) . '">';
                    echo '<p><strong>' . esc_html( $draft['name'] ) . '</strong> — ' . esc_html( $draft['area'] ) . '</p><ul>';
                    foreach ( $draft['services'] as $name ) { echo '<li>' . esc_html( $name ) . '</li>'; }
                    echo '</ul><p>' . esc_html( $draft['hours'] ) . '</p>';
                    echo '<p>' . esc_html__( 'Save these business details and the chosen confirmation setting. No pages are published, no example prices are installed, and no external service is enabled.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                }
                echo '<p><button class="button button-primary" type="submit">' . esc_html( 'quick-launch' === $step ? __( 'Save configuration', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Continue', 'titan-zero-scheduling-enquiries-manager' ) ) . '</button></p></form>';
            }
            echo '</section><p>';
            if ( 'quick-start' !== $step ) { echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=' . ( 'quick-review' === $step ? 'quick-start' : 'quick-review' ) ) ) . '">' . esc_html__( 'Back', 'titan-zero-scheduling-enquiries-manager' ) . '</a> '; }
            // Issue #558: the nine detailed steps are optional extras after these three screens, not a second setup.
            echo '<a href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=1' ) ) . '">' . esc_html__( 'Add more business details (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p></div>';
        }

        public function render()
        {
            if ( ! current_user_can( 'tz_sem_access' ) ) return;
            TZSEM_Admin_Menu::render_settings_tabs( 'presets' );
            // Issue #558: a link with no step opens Smart setup for administrators; explicit step URLs are unchanged.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only step selector for display; each step's save is nonce-protected.
            $step  = sanitize_key( sanitize_text_field( wp_unslash( $_GET['step'] ?? ( current_user_can( 'manage_options' ) ? 'quick' : '1' ) ) ) );
            $draft = self::draft();
            $packs = TZSEM_Vertical_Packs::available();
            if ( in_array( $step, array( 'quick', 'quick-start', 'quick-review', 'quick-launch' ), true ) ) {
                $this->render_quick( $step, $packs );
                return;
            }

            // Issue #558: Smart setup (three screens) is the setup path. These steps are optional details on top of it.
            echo '<div class="wrap"><h1>' . esc_html__( 'More business details (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
            if ( current_user_can( 'manage_options' ) ) {
                echo '<p class="description">' . esc_html__( 'Smart setup covers what you need to take bookings, in three screens. These steps are optional: trade questions, example prices, policies and missed-call text-back.', 'titan-zero-scheduling-enquiries-manager' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=quick' ) ) . '">' . esc_html__( 'Back to Smart setup', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
            } else {
                echo '<p class="description">' . esc_html__( 'These steps add trade questions, example prices, policies and missed-call text-back. An administrator runs Smart setup.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
            }
            // Setup-flow banner (Scheduling & Enquiries Manager brand code).
            echo wp_kses( TZSEM_Local_Brand::setup_flow( $step ), TZSEM_Local_Brand::allowed_html() );
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only error text from a redirect; it is sanitized, escaped and changes no state.
            $setup_error = isset( $_GET['error'] ) ? tzsem_request_text( 'get', 'error' ) : '';
            if ( '' !== $setup_error ) {
                echo '<div class="notice notice-error"><p>' . esc_html( rawurldecode( $setup_error ) ) . '</p></div>';
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only count from a redirect; no state change.
            $ai_saved = isset( $_GET['ai_saved'] ) ? absint( wp_unslash( $_GET['ai_saved'] ) ) : null;
            if ( null !== $ai_saved ) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf(
                    /* translators: %d: number of AI setup suggestions saved. */
                    _n( '%d AI setup suggestion saved.', '%d AI setup suggestions saved.', $ai_saved, 'titan-zero-scheduling-enquiries-manager' ),
                    $ai_saved
                ) ) . '</p></div>';
            }

            if ( 'done' === $step ) {
                $key = 'tz_sem_setup_secret_' . TZSEM_Scoped_Store::company_id() . '_' . get_current_user_id();
                $secret = get_transient( $key );
                delete_transient( $key );
                echo '<h2>' . esc_html__( 'Setup complete', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo '<p>' . esc_html__( 'Your phone system should post missed calls to:', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( rest_url( 'titan-zero-scheduling-enquiries-manager/v1/missed-call' ) ) . '</code></p>';
                if ( $secret ) {
                    echo '<p>' . esc_html__( 'Inbound secret (shown once; use it to sign each request, see Help):', 'titan-zero-scheduling-enquiries-manager' ) . ' <code>' . esc_html( $secret ) . '</code></p>';
                }
                // Issue #558: finishing leads on to the launch checklist, not back to step 1.
                $next = current_user_can( 'manage_options' ) ? array( 'tzsem-get-started', __( 'Review the launch checklist', 'titan-zero-scheduling-enquiries-manager' ) ) : array( 'tzsem', __( 'Dashboard', 'titan-zero-scheduling-enquiries-manager' ) );
                echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . $next[0] ) ) . '">' . esc_html( $next[1] ) . '</a></p>';
                echo '</div>';
                return;
            }

            $form_open = '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=' . $step ) ) . '">' . wp_nonce_field( 'tz_sem_setup', 'tz_sem_setup_nonce', true, false );

            if ( '1' === $step ) {
                echo '<h2>' . esc_html__( '1. Your trade', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo '<p class="description tzsem-vp-intro">' . esc_html__( 'Your main trade sets the default services and answers for the steps that follow. You can also pick up to five trades in total; the main trade is always used first.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo wp_kses( $form_open, self::form_allowed_html() );
                echo '<input type="hidden" name="tz_sem_setup_action" value="vertical" />';

                $groups  = self::picker_groups( $packs );
                $current = (string) $draft['vertical'];
                $trades  = array_values( array_map( 'strval', (array) $draft['trades'] ) );
                $max     = TZSEM_Vertical_Registry::MAX_TRADES;
                $count   = array();
                if ( '' !== $current && 'other' !== $current ) { $count[] = $current; }
                foreach ( $trades as $t ) { if ( '' !== $t && 'other' !== $t && ! in_array( $t, $count, true ) ) { $count[] = $t; } }
                /* translators: 1: number of verticals selected, 2: maximum verticals allowed. */
                echo '<p class="tzsem-vp-count" aria-live="polite"><strong>' . esc_html( sprintf( __( '%1$d of %2$d selected', 'titan-zero-scheduling-enquiries-manager' ), min( count( $count ), $max ), $max ) ) . '</strong></p>';

                if ( array() === $groups ) {
                    echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'No trades are available on this site yet. Choose Other vertical (no pack) and press Next to enter your services by hand.', 'titan-zero-scheduling-enquiries-manager' ) . '</p></div>';
                }

                if ( array() !== $groups ) {
                    echo '<fieldset class="tzsem-vp-picker"><legend>' . esc_html__( 'Main trade (radio) and other trades (tick boxes)', 'titan-zero-scheduling-enquiries-manager' ) . '</legend>';
                    foreach ( $groups as $gid => $group ) {
                        $ids_in_group = wp_list_pluck( $group['items'], 'id' );
                        $open         = (bool) array_intersect( $ids_in_group, $count );
                        echo '<details class="tzsem-vp-group"' . ( $open ? ' open' : '' ) . '>';
                        echo '<summary>' . esc_html( $group['label'] ) . ' <span class="tzsem-vp-group-count">(' . count( $group['items'] ) . ')</span></summary>';
                        echo '<div class="tzsem-vp-list">';
                        foreach ( $group['items'] as $item ) {
                            $id      = $item['id'];
                            $is_main = ( $id === $current );
                            echo '<div class="tzsem-vp-row' . ( $is_main ? ' is-main' : '' ) . '">';
                            echo '<div class="tzsem-vp-info"><span class="tzsem-vp-icon" aria-hidden="true">' . esc_html( $item['icon'] ) . '</span><span class="tzsem-vp-text"><span class="tzsem-vp-name">' . esc_html( $item['name'] ) . '</span>';
                            if ( '' !== $item['tagline'] ) { echo '<span class="tzsem-vp-tagline">' . esc_html( $item['tagline'] ) . '</span>'; }
                            echo '</span></div>';
                            echo '<label class="tzsem-vp-main"><input type="radio" name="vertical" value="' . esc_attr( $id ) . '"' . checked( $current, $id, false ) . ' /> <span>' . esc_html__( 'Main', 'titan-zero-scheduling-enquiries-manager' ) . '</span></label>';
                            // The main trade is always selected: its box is shown ticked and cannot be cleared.
                            echo '<label class="tzsem-vp-also"><input type="checkbox" name="trades[]" value="' . esc_attr( $id ) . '"' . ( $is_main ? ' checked disabled' : checked( in_array( $id, $trades, true ), true, false ) ) . ' /> <span>' . esc_html__( 'Also', 'titan-zero-scheduling-enquiries-manager' ) . '</span></label>';
                            echo '</div>';
                        }
                        echo '</div></details>';
                    }
                    echo '</fieldset>';
                }

                echo '<fieldset class="tzsem-vp-picker tzsem-vp-picker-other"><legend>' . esc_html__( 'No trade in the list', 'titan-zero-scheduling-enquiries-manager' ) . '</legend>';
                echo '<div class="tzsem-vp-row"><label class="tzsem-vp-main tzsem-vp-wide"><input type="radio" name="vertical" value="other"' . checked( $current, 'other', false ) . ' /> <span>' . esc_html__( 'Other vertical (no pack)', 'titan-zero-scheduling-enquiries-manager' ) . '</span></label></div>';
                echo '</fieldset>';
                echo '<p><button class="button button-primary">' . esc_html__( 'Next', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } elseif ( '2' === $step ) {
                echo '<h2>' . esc_html__( '2. Where should services come from?', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo wp_kses( $form_open, self::form_allowed_html() );
                echo '<input type="hidden" name="tz_sem_setup_action" value="sources" />';
                $opts = array(
                    'pack'    => __( 'Your vertical pack', 'titan-zero-scheduling-enquiries-manager' ),
                    'site'    => __( 'This site\'s booking calendars', 'titan-zero-scheduling-enquiries-manager' ),
                    'plugins' => __( 'Other booking plugins on this site (Bookly, Amelia, LatePoint, Booknetic)', 'titan-zero-scheduling-enquiries-manager' ),
                    'csv'     => __( 'A CSV file (name, price)', 'titan-zero-scheduling-enquiries-manager' ),
                    'url'     => __( 'A web page (list items are read)', 'titan-zero-scheduling-enquiries-manager' ),
                );
                foreach ( $opts as $key => $label ) {
                    echo '<p><label><input type="checkbox" name="sources[]" value="' . esc_attr( $key ) . '" ' . checked( 'pack' === $key && isset( $packs[ $draft['vertical'] ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
                }
                echo '<p><input type="file" name="services_csv" accept=".csv,text/csv" aria-label="' . esc_attr__( 'A CSV file (name, price)', 'titan-zero-scheduling-enquiries-manager' ) . '" /></p>';
                echo '<p><input type="url" name="web_url" class="regular-text" placeholder="https://" aria-label="' . esc_attr__( 'A web page (list items are read)', 'titan-zero-scheduling-enquiries-manager' ) . '" /> <span class="description">' . esc_html__( 'Must start with https://. Read once, when you press Next. Nothing is sent.', 'titan-zero-scheduling-enquiries-manager' ) . '</span></p>';
                echo '<p><button class="button button-primary">' . esc_html__( 'Find services', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } elseif ( '3' === $step ) {
                echo '<h2>' . wp_kses( TZSEM_UI_Graphics::brand_html( 'services', 32 ), TZSEM_UI_Graphics::allowed_html() ) . esc_html__( '3. Choose your services', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                if ( empty( $draft['candidates'] ) ) {
                    echo '<p>' . esc_html__( 'No services were found. Go back and try another source, or add them below.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                }
                echo wp_kses( $form_open . '<input type="hidden" name="tz_sem_setup_action" value="services" />', self::form_allowed_html() );
                foreach ( $draft['candidates'] as $i => $c ) {
                    echo '<p><label><input type="checkbox" name="services[]" value="' . esc_attr( $i ) . '" checked /> ' . wp_kses( TZSEM_UI_Graphics::service_html( $c['name'] ), TZSEM_UI_Graphics::allowed_html() ) . esc_html( $c['name'] ) . ( '' !== $c['price'] ? ' — ' . esc_html( $c['price'] ) : '' ) . ' <span class="description">(' . esc_html( $c['source'] ) . ')</span></label></p>';
                }
                echo '<p><label>' . esc_html__( 'Add services, one per line', 'titan-zero-scheduling-enquiries-manager' ) . '<br><textarea name="extra_services" rows="4" class="large-text"></textarea></label></p>';
                echo '<p><button class="button button-primary">' . esc_html__( 'Next', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } elseif ( '4' === $step ) {
                $answers = $draft['answers'] ?? array();
                echo '<h2>' . esc_html__( '4. Questions and prices', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo '<p class="description">' . esc_html__( 'These questions and answers come from your trade pack. Change any answer, tick Remove to drop a question, or add your own questions at the bottom. Customers see them on your booking page.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo wp_kses( $form_open . '<input type="hidden" name="tz_sem_setup_action" value="answers" />', self::form_allowed_html() );
                $pack = $packs[ $draft['vertical'] ] ?? null;
                if ( ! $pack ) {
                    echo '<p>' . esc_html__( 'No trade pack was chosen, so there are no questions or prices to review. Press Next to continue.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                } else {
                    $edits      = ( ( $answers['vertical'] ?? '' ) === $draft['vertical'] ) ? (array) ( $answers['edits'] ?? array() ) : TZSEM_Vertical_Packs::edits( $draft['vertical'] );
                    $pack_count = count( (array) $pack['kb'] );
                    $removed    = array_map( 'intval', (array) ( $edits['kb_removed'] ?? array() ) );
                    // Removed questions stay visible (ticked) so the owner can restore them.
                    $shown_edits = $edits;
                    unset( $shown_edits['kb_removed'] );
                    $view = TZSEM_Vertical_Packs::apply_edits( TZSEM_Vertical_Packs::apply_vars( $pack ), $shown_edits );
                    echo '<h3>' . esc_html__( 'Questions customers ask', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
                    foreach ( (array) $view['kb'] as $i => $qa ) {
                        $i = (int) $i;
                        echo '<div class="tzsem-qa-row"><p><label>' . esc_html__( 'Question', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input type="text" class="large-text" name="kb_q[' . (int) $i . ']" value="' . esc_attr( $qa['q'] ?? '' ) . '" /></label></p>';
                        echo '<p><label>' . esc_html__( 'Answer', 'titan-zero-scheduling-enquiries-manager' ) . '<br><textarea class="large-text" rows="3" name="kb_a[' . (int) $i . ']">' . esc_textarea( $qa['a'] ?? '' ) . '</textarea></label></p>';
                        echo '<p><label><input type="checkbox" name="kb_del[' . (int) $i . ']" value="1" ' . checked( in_array( $i, $removed, true ), true, false ) . ' /> ' . esc_html__( 'Remove this question', 'titan-zero-scheduling-enquiries-manager' ) . '</label></p></div>';
                    }
                    echo '<h3>' . esc_html__( 'Add your own questions (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
                    echo '<p class="description">' . esc_html__( 'Write a question a customer often asks, and the answer you would give. Leave a row empty to skip it.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                    for ( $k = 0; $k < 3; $k++ ) {
                        echo '<div class="tzsem-qa-row"><p><label>' . esc_html__( 'New question', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input type="text" class="large-text" name="kb_nq[' . (int) $k . ']" value="" /></label></p>';
                        echo '<p><label>' . esc_html__( 'Your answer', 'titan-zero-scheduling-enquiries-manager' ) . '<br><textarea class="large-text" rows="2" name="kb_na[' . (int) $k . ']"></textarea></label></p></div>';
                    }
                    echo '<h3>' . esc_html__( 'Prices', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
                    echo '<p class="description">' . esc_html__( 'Example prices from the trade pack, per unit. Enter numbers only. You can set your own full price list later in Titan Zero Quotes.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                    echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Item', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Price per unit', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
                    foreach ( (array) $view['catalog'] as $i => $item ) {
                        echo '<tr><td><input type="text" class="regular-text" name="cat_label[' . (int) $i . ']" aria-label="' . esc_attr__( 'Item', 'titan-zero-scheduling-enquiries-manager' ) . '" value="' . esc_attr( $item['label'] ?? '' ) . '" /></td>';
                        echo '<td><input type="number" min="0" step="0.01" name="cat_price[' . (int) $i . ']" aria-label="' . esc_attr__( 'Price per unit', 'titan-zero-scheduling-enquiries-manager' ) . '" value="' . esc_attr( number_format( (float) ( $item['unit_price'] ?? 0 ), 2, '.', '' ) ) . '" /> <span class="description">' . esc_html( $item['unit'] ?? '' ) . '</span></td></tr>';
                    }
                    echo '</tbody></table>';
                }
                echo '<p><button class="button button-primary">' . esc_html__( 'Next', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } elseif ( '5' === $step ) {
                $d = $draft['details'];
                echo '<h2>' . esc_html__( '5. Your business', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo '<p class="description">' . esc_html__( 'Your business name, the area you work in, and where customers book.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo wp_kses( $form_open, self::form_allowed_html() );
                echo '<input type="hidden" name="tz_sem_setup_action" value="business" />';
                echo '<p><label>' . esc_html__( 'What is your business called?', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input type="text" class="large-text" name="business_name" value="' . esc_attr( $d['business_name'] ?? '' ) . '" /></label></p>';
                echo '<p><label>' . esc_html__( 'Which suburbs or towns do you work in?', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input type="text" class="large-text" name="service_area" value="' . esc_attr( $d['service_area'] ?? '' ) . '" /></label></p>';
                self::render_booking_choice( $d );
                echo '<p><button class="button button-primary">' . esc_html__( 'Next', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } elseif ( 'hours' === $step ) {
                $d = $draft['details'];
                echo '<h2>' . esc_html__( 'Opening hours (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo '<p class="description">' . esc_html__( 'Enter your hours in your own words, for example "Mon to Fri 8am to 5pm". Leave this blank to add them later. No hours are assumed.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo wp_kses( $form_open, self::form_allowed_html() );
                echo '<input type="hidden" name="tz_sem_setup_action" value="hours" />';
                echo '<p><label>' . esc_html__( 'When are you open?', 'titan-zero-scheduling-enquiries-manager' ) . '<br><textarea class="large-text" rows="3" name="opening_hours">' . esc_textarea( self::hours_text( $draft ) ) . '</textarea></label></p>';
                echo '<p><button class="button button-primary">' . esc_html__( 'Next', 'titan-zero-scheduling-enquiries-manager' ) . '</button> <a class="button" href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=6' ) ) . '">' . esc_html__( 'Skip', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p></form>';
            } elseif ( '6' === $step ) {
                $d = $draft['details'];
                echo '<h2>' . esc_html__( '6. Pricing and payment', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo '<p class="description">' . esc_html__( 'Answer in your own words. Customers read these on your booking page. Leave a question as it is if the wording suits you.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo wp_kses( $form_open, self::form_allowed_html() );
                echo '<input type="hidden" name="tz_sem_setup_action" value="pricing" />';
                self::render_policy_fields( self::policy_fields( 'price' ), $d );
                echo '<p><button class="button button-primary">' . esc_html__( 'Next', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } elseif ( '7' === $step ) {
                $d = $draft['details'];
                echo '<h2>' . esc_html__( '7. Other policies', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo '<p class="description">' . esc_html__( 'Everything here is optional. Open a question to answer it, or leave it as it is.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo wp_kses( $form_open, self::form_allowed_html() );
                echo '<input type="hidden" name="tz_sem_setup_action" value="policies" />';
                echo '<details class="tzsem-policy-group"><summary>' . esc_html__( 'Other policies and questions', 'titan-zero-scheduling-enquiries-manager' ) . '</summary>';
                self::render_policy_fields( self::policy_fields( 'other' ), $d );
                echo '</details>';
                echo '<p><button class="button button-primary">' . esc_html__( 'Next', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } elseif ( '8' === $step ) {
                $d = $draft['details'];
                echo '<h2>' . esc_html__( '8. Booking confirmation and text-back', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo wp_kses( $form_open, self::form_allowed_html() );
                echo '<input type="hidden" name="tz_sem_setup_action" value="confirm" />';
                $tzsem_intake_now = isset( $d['intake_mode'] ) ? $d['intake_mode'] : TZSEM_Intake_Mode::default_mode();
                echo '<p><label>' . esc_html__( 'When a customer books online, how should it be confirmed?', 'titan-zero-scheduling-enquiries-manager' ) . '<br><select name="intake_mode">';
                echo '<option value="instant"' . selected( $tzsem_intake_now, TZSEM_Intake_Mode::MODE_INSTANT, false ) . '>' . esc_html__( 'Straight away. The booking is confirmed at once.', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
                echo '<option value="request"' . selected( $tzsem_intake_now, TZSEM_Intake_Mode::MODE_REQUEST, false ) . '>' . esc_html__( 'After I approve it. The booking waits as Pending until you approve it.', 'titan-zero-scheduling-enquiries-manager' ) . '</option>';
                echo '</select></label></p>';
                echo '<p class="description">' . esc_html__( 'Choose "After I approve it" if you check every job before you accept it. You can change this for each calendar later in Settings.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo '<h3>' . esc_html__( 'Text back missed calls (optional)', 'titan-zero-scheduling-enquiries-manager' ) . '</h3>';
                echo '<p><label><input type="checkbox" name="missed_call_on" value="1" ' . checked( ! empty( $d['missed_call_on'] ), true, false ) . ' /> ' . esc_html__( 'When I miss a call, send the caller a text with a booking link', 'titan-zero-scheduling-enquiries-manager' ) . '</label></p>';
                echo '<p class="description">' . esc_html__( 'This needs an SMS service that you already pay for. Leave it off if you do not have one.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
                echo '<p><label>' . esc_html__( 'SMS service address (starts with https://)', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input type="url" class="large-text" name="sms_url" value="' . esc_attr( $d['sms_url'] ?? '' ) . '" /></label></p>';
                echo '<p><label>' . esc_html__( 'Name of the login header your SMS service asks for (leave blank for Authorization)', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input type="text" name="sms_auth_header" value="' . esc_attr( $d['sms_auth_header'] ?? '' ) . '" /></label></p>';
                echo '<p><label>' . esc_html__( 'Login key for your SMS service (leave blank to keep the current one)', 'titan-zero-scheduling-enquiries-manager' ) . '<br><input type="password" class="large-text" name="sms_auth_value" value="" /></label></p>';
                echo '<p><button class="button button-primary">' . esc_html__( 'Next', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } elseif ( '9' === $step ) {
                echo '<h2>' . esc_html__( '9. Review and finish', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
                echo '<p>' . esc_html__( 'Trade:', 'titan-zero-scheduling-enquiries-manager' ) . ' <strong>' . esc_html( $draft['vertical'] ?: '—' ) . '</strong></p>';
                echo '<p>' . esc_html__( 'Services:', 'titan-zero-scheduling-enquiries-manager' ) . ' <strong>' . count( $draft['services'] ) . '</strong></p>';
                $tzsem_review_mode = TZSEM_Intake_Mode::normalize( $draft['details']['intake_mode'] ?? '' );
                echo '<p>' . esc_html__( 'Booking confirmation:', 'titan-zero-scheduling-enquiries-manager' ) . ' <strong>' . ( TZSEM_Intake_Mode::MODE_REQUEST === $tzsem_review_mode ? esc_html__( 'after you approve it', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'straight away', 'titan-zero-scheduling-enquiries-manager' ) ) . '</strong></p>';
                echo '<p>' . esc_html__( 'Booking page:', 'titan-zero-scheduling-enquiries-manager' ) . ' <strong>' . esc_html( self::booking_summary( $draft['details'] ) ) . '</strong></p>';
                echo '<p>' . esc_html__( 'Text back missed calls:', 'titan-zero-scheduling-enquiries-manager' ) . ' <strong>' . ( ! empty( $draft['details']['missed_call_on'] ) ? esc_html__( 'on', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'off', 'titan-zero-scheduling-enquiries-manager' ) ) . '</strong></p>';
                self::render_ai_setup_review( $draft );
                echo wp_kses( $form_open . '<input type="hidden" name="tz_sem_setup_action" value="finish" />', self::form_allowed_html() );
                self::render_tag_confirmation( $draft );
                echo '<p><button class="button button-primary">' . esc_html__( 'Finish setup', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
            } else {
                echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=tzsem-setup&step=1' ) ) . '">' . esc_html__( 'Start the business details', 'titan-zero-scheduling-enquiries-manager' ) . '</a></p>';
            }
            echo '</div>';
        }

        /************************ ADDON OBJECT *****************************/

    } // End Class

    // Main add-on code
    $tzsem_onboarding_obj = new TZSEM_Onboarding();

    // Add addon object to the objects list
    global $tzsem_addons_objs_list;
    $tzsem_addons_objs_list[ $tzsem_onboarding_obj->get_addon_id() ] = $tzsem_onboarding_obj;
}
