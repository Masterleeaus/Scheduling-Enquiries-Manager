<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/../../includes/class-tzsem-request-scalar.php';
require_once __DIR__ . '/../../includes/class-tzsem-pack-import-guard.php';
require_once __DIR__ . '/../../includes/class-tzsem-admin-write-guard.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
/**
 * Vertical Packs — industry presets
 *
 * Workspace owns the canonical vertical pack JSON. Scheduling & Enquiries Manager uses that shared
 * manifest to seed the receptionist's knowledge base,
 * the price catalogue (handed to Titan Zero Quotes through a hook), service types, staff skills, urgency signals, and
 * extra AI instructions for a specific vertical. Install a pack and the AI
 * immediately knows how to talk to a plumber's customer.
 *
 * The built-in packs (the Titan Zero cleaning service list) are read from data/verticals/ through
 * TZSEM_Vertical_Registry. A pack saved under an id from the older vertical list (installed, edited or selected)
 * stays listed so it keeps working and can still be removed. Site owners
 * can register or upload custom packs; they cannot replace a canonical
 * Workspace pack with the same id. No remote fetching or executable pack code.
 */
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __FILE__ ).'/base.addon.php';

if ( ! class_exists( 'TZSEM_Vertical_Packs' ) ) {

    class TZSEM_Vertical_Packs extends TZSEM_BaseAddon
    {
        public function get_addon_settings()
        {
            return TZSEM_Addon_Support::info_block( __( 'Choose and install the industry packs for your business on the Industry packs page.', 'titan-zero-scheduling-enquiries-manager' ), array( __( 'Open Industry packs', 'titan-zero-scheduling-enquiries-manager' ) => admin_url( 'admin.php?page=tzsem-packs' ) ) );
        }

        
        protected $addonID = "tzsem-VerticalPacks";
        protected $name = "Vertical Packs (industry presets)";
        protected $description;
        public $category = ' Vertical packs (included in this plugin version)';
        public $help = '';

        const STATE_OPTION = 'tz_sem_installed_packs';

        private static $mutation_context = null;

        private static function mutation_error() { return TZSEM_Pack_Mutation::error(); }

        private static function read_value( $key, $default = array() ) {
            return null === self::$mutation_context || ! in_array( $key, TZSEM_Pack_Mutation::KEYS, true ) ? TZSEM_Scoped_Store::get( $key, $default ) : self::$mutation_context->read( $key, $default );
        }
        private static function write_value( $key, $value ) {
            if ( null === self::$mutation_context ) { throw new RuntimeException( 'pack_context_required' ); }
            return self::$mutation_context->write( $key, $value );
        }
        private static function mutate( $op, $id, callable $work ) {
            return TZSEM_Pack_Mutation::run( $op, $id, static function ( $ctx ) use ( $work ) {
                self::$mutation_context = $ctx;
                try { return $work(); }
                finally { self::$mutation_context = null; }
            } );
        }

        private static function equivalents( $id ) {
            $id = (string) $id;
            $aliases = TZSEM_Builtin_Verticals::aliases();
            $canonical = isset( $aliases[$id] ) ? $aliases[$id] : $id;
            return array_values( array_unique( array_merge( array( $canonical ), array_keys( $aliases, $canonical, true ) ) ) );
        }

        /** Divergent saved edits for equivalent IDs must never be silently selected for a mutation. */
        private static function equivalent_edits_conflict( $id, array $all ) {
            $existing = array_intersect_key( $all, array_fill_keys( self::equivalents( $id ), true ) );
            return count( array_unique( array_map( 'serialize', $existing ) ) ) > 1;
        }

        private static function installed_owners( $id ) {
            return array_values( array_intersect( self::equivalents( $id ), array_keys( self::installed() ) ) );
        }

        private static function collision( $id ) {
            $uploaded = self::read_value( 'tz_sem_user_packs', array() );
            if ( array_intersect( self::equivalents( $id ), array_intersect( array_keys( (array) $uploaded ), self::reserved_ids() ) ) ) { return true; }
            $packs = self::available();
            foreach ( self::equivalents( $id ) as $key ) { if ( ! empty( $packs[$key]['ownership_conflict'] ) ) { return true; } }
            return false;
        }

        private static function collision_error() {
            return new WP_Error( 'pack_ownership_conflict', __( 'Pack ownership is ambiguous. The owner must review the original installed or uploaded pack, prompt and catalogue before changing it.', 'titan-zero-scheduling-enquiries-manager' ) );
        }

        public static function save_pack_vars( array $clean ) {
            return self::mutate( 'vars', '', static function () use ( $clean ) { return self::write_value( self::VARS_OPTION, $clean ); } );
        }

        /** Wizard prep and first installation are one claimed operation; no destructive reinstall. */
        public static function prepare_install( $id, $edits, callable $details ) {
            return self::mutate( 'setup_install', $id, static function () use ( $id, $edits, $details ) {
                if ( self::collision( $id ) || self::equivalent_edits_conflict( $id, self::edits() ) || count( self::installed_owners( $id ) ) > 1 ) { return self::collision_error(); }
                if ( null !== $edits ) {
                    $result = self::save_edits_claimed( $id, $edits );
                    if ( is_wp_error( $result ) || false === $result ) { return $result; }
                }
                $profile = $details( self::$mutation_context );
                if ( is_wp_error( $profile ) || ! is_array( $profile ) ) { return is_wp_error( $profile ) ? $profile : self::mutation_error(); }
                if ( ! self::is_installed( $id ) && isset( self::available()[$id] ) ) {
                    $installed = self::install_pack_claimed( $id, false );
                    if ( is_wp_error( $installed ) || false === $installed ) { return $installed; }
                }
                return $profile;
            } );
        }




        function __construct() {
            $this->description = $this->tr_apply(
                "Scheduling & Enquiries Manager presets for the Titan Zero cleaning services. Install one to set your service types and reference answers. Review every answer and price before installing it.",
                'titan-zero-scheduling-enquiries-manager'
            );
            if ( ! $this->addon_is_active() ) return;

            add_action( 'admin_menu', array( &$this, 'add_menu' ), 116 );
            add_action( 'admin_init', array( &$this, 'handle_actions' ) );
            add_action( 'admin_init', array( &$this, 'save_vars' ) );
            add_action( 'admin_enqueue_scripts', array( &$this, 'enqueue_packs_assets' ) );
        }

        /** Loads the confirm-before-remove script on the packs page. Replaces the inline onclick (R2). */
        public function enqueue_packs_assets( $hook_suffix ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check, no change is made.
            $tzsem_page = isset( $_GET['page'] ) ? sanitize_key( tzsem_request_text( 'get', 'page' ) ) : '';
            if ( 'tzsem-packs' !== $tzsem_page ) return;

            wp_enqueue_script(
                'tzsem-core-addons-packs',
                plugins_url( 'js/inline/core-addons-packs.js', dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager.php' ),
                array(),
                '2.0.1',
                true
            );
        }

        /* ============================================================
         *  Pack discovery
         * ============================================================ */

        /** @return array{id:string, ...}[] */
        /** Pack IDs that have a bundled trade banner (images/brand/marketing/trade-banners). */
        const TRADE_BANNER_IDS = array( 'cleaning', 'electrical', 'handyman', 'hvac', 'landscaping', 'plumbing' );

        /** Renamed pack IDs that reuse a bundled banner: new ID => banner ID. */
        const TRADE_BANNER_ALIASES = array( 'residential' => 'cleaning', 'garden-maintenance' => 'landscaping' );

        /** The banner file ID for a pack, or an empty string when the pack has none. */
        private static function banner_file_id( $pack_id ) {
            $pack_id = (string) $pack_id;
            if ( isset( self::TRADE_BANNER_ALIASES[ $pack_id ] ) ) { $pack_id = self::TRADE_BANNER_ALIASES[ $pack_id ]; }
            return in_array( $pack_id, self::TRADE_BANNER_IDS, true ) ? $pack_id : '';
        }

        /**
         * URL of a pack's full-width trade banner, or an empty string when the pack has none.
         *
         * @param string $pack_id Pack ID.
         * @return string
         */
        public static function trade_banner_url( $pack_id ) {
            $pack_id = self::banner_file_id( $pack_id );
            if ( '' === $pack_id ) {
                return '';
            }
            return plugins_url(
                'images/brand/marketing/trade-banners/' . $pack_id . '-1544x500.png',
                dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager.php'
            );
        }

        /** URL of a pack's slim (1440 by 220) trade banner, or an empty string when the pack has none. */
        public static function slim_banner_url( $pack_id ) {
            $pack_id = self::banner_file_id( $pack_id );
            if ( '' === $pack_id ) {
                return '';
            }
            return plugins_url(
                'images/brand/marketing/trade-banners/slim/' . $pack_id . '-1440x220.png',
                dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager.php'
            );
        }

        /** Slim banner URL for the pack with this display name, or an empty string. */
        public static function slim_banner_url_for_name( $name, array $packs ) {
            foreach ( $packs as $pack_id => $pack ) {
                if ( isset( $pack['name'] ) && (string) $pack['name'] === (string) $name ) {
                    return self::slim_banner_url( $pack_id );
                }
            }
            return '';
        }

        public static function available() {
            $packs = array();

            // Validate registered data, retain the first valid identity, and mark duplicates rather than shadow it.
            $extra = apply_filters( 'tzsem_vertical_packs_register', array() );
            $conflicts = array();
            foreach ( (array) $extra as $entry ) {
                $data = is_string( $entry ) && is_file( $entry ) ? self::read_pack( $entry ) : $entry;
                if ( ! TZSEM_Pack_Mutation::valid_pack( $data ) ) {
                    if ( is_array( $data ) && isset( $data['id'] ) && is_string( $data['id'] ) && sanitize_key( $data['id'] ) === $data['id'] ) { $conflicts[$data['id']] = true; }
                    continue;
                }
                $key = $data['id'];
                if ( isset( $packs[$key] ) ) { $conflicts[$key] = true; continue; }
                $packs[$key] = $data;
            }

            // Stored identity remains reserved even if its existing payload is malformed.
            $uploaded = self::read_value( 'tz_sem_user_packs', array() );
            foreach ( (array) $uploaded as $stored_id => $data ) {
                if ( ! TZSEM_Pack_Mutation::valid_pack( $data ) || $stored_id !== ( $data['id'] ?? null ) ) {
                    if ( is_string( $stored_id ) && '' !== $stored_id && sanitize_key( $stored_id ) === $stored_id ) { $conflicts[$stored_id] = true; }
                    if ( is_array( $data ) && isset( $data['id'] ) && is_string( $data['id'] ) && sanitize_key( $data['id'] ) === $data['id'] ) { $conflicts[$data['id']] = true; }
                    continue;
                }
                if ( isset( $packs[$stored_id] ) ) { $data['ownership_conflict'] = true; }
                $packs[$stored_id] = $data;
            }

            // 3. The built-in vertical list and packs: Workspace's when Workspace is present, otherwise the packs bundled
            // in data/verticals/. Either way they win duplicate IDs.
            foreach ( TZSEM_Vertical_Registry::ids() as $tzsem_registry_id ) {
                $tzsem_registry_pack = TZSEM_Vertical_Registry::pack( $tzsem_registry_id );
                if ( ! TZSEM_Pack_Mutation::valid_pack( $tzsem_registry_pack ) ) { continue; }
                if ( isset( $packs[ $tzsem_registry_pack['id'] ] ) ) {
                    $packs[ $tzsem_registry_pack['id'] ]['ownership_conflict'] = true;
                } elseif ( $tzsem_registry_pack ) { $packs[ $tzsem_registry_pack['id'] ] = $tzsem_registry_pack; }
            }

            // Registered or uploaded legacy alias IDs cannot silently shadow their canonical owner.
            foreach ( array_intersect( array_keys( $packs ), array_keys( TZSEM_Builtin_Verticals::aliases() ) ) as $legacy_conflict ) { $packs[$legacy_conflict]['ownership_conflict'] = true; }

            // 4. Packs saved under an id from the older vertical list. They are not offered to new sites, but a pack this
            // company installed, edited or selected stays listed so its answers keep working and it can still be removed.
            foreach ( self::saved_pack_ids() as $tzsem_saved_id ) {
                if ( isset( $packs[ $tzsem_saved_id ] ) || ! TZSEM_Builtin_Verticals::is_legacy( $tzsem_saved_id ) ) continue;
                $tzsem_saved_pack = TZSEM_Builtin_Verticals::pack( $tzsem_saved_id );
                if ( TZSEM_Pack_Mutation::valid_pack( $tzsem_saved_pack ) ) { $packs[ $tzsem_saved_id ] = $tzsem_saved_pack; }
            }

            foreach ( array_keys( $conflicts ) as $key ) { if ( isset( $packs[$key] ) ) { $packs[$key]['ownership_conflict'] = true; } }
            return $packs;
        }

        /**
         * Pack ids this company has saved: installed packs, edited packs and the stored vertical selection. Read straight
         * from the company-scoped options (not through TZSEM_Vertical_Registry::selection(), which reads available()).
         */
        private static function saved_pack_ids() {
            $ids = array_merge( array_keys( self::installed() ), array_keys( self::edits() ) );
            $sel = self::read_value( TZSEM_Vertical_Registry::LOCAL_OPTION, array() );
            if ( is_array( $sel ) ) {
                $ids[] = $sel['primary'] ?? '';
                $ids   = array_merge( $ids, (array) ( $sel['trades'] ?? array() ) );
            }
            $out = array();
            foreach ( $ids as $id ) {
                $key = is_scalar( $id ) ? sanitize_key( (string) $id ) : '';
                if ( '' !== $key ) { $out[ $key ] = true; }
            }
            return array_keys( $out );
        }

        /** Built-in ids a custom pack may not use: offered, renamed and removed built-in ids. */
        private static function reserved_ids() {
            return array_merge( TZSEM_Vertical_Registry::ids(), array_keys( TZSEM_Builtin_Verticals::aliases() ), TZSEM_Builtin_Verticals::legacy_ids() );
        }

        private static function read_pack( $tzsem_file_path ) {
            // The file is only read and parsed as JSON data. Nothing in it is executed.
            if ( ! is_string( $tzsem_file_path ) || ! is_readable( $tzsem_file_path ) ||
                 ! is_file( $tzsem_file_path ) || filesize( $tzsem_file_path ) > TZSEM_Pack_Import_Guard::MAX_BYTES ) return null;
            require_once ABSPATH . 'wp-admin/includes/file.php';
            if ( ! WP_Filesystem() || ! isset( $GLOBALS['wp_filesystem'] ) ) return null;
            $raw = $GLOBALS['wp_filesystem']->get_contents( $tzsem_file_path );
            if ( ! is_string( $raw ) || strlen( $raw ) > TZSEM_Pack_Import_Guard::MAX_BYTES ) return null;
            $tzsem_data = json_decode( $raw, true, 32 );
            if ( ! TZSEM_Pack_Mutation::valid_pack( $tzsem_data ) ) return null;
            // Sanitize every field we will use
            $tzsem_data['id']   = sanitize_key( $tzsem_data['id'] );
            $tzsem_data['name'] = sanitize_text_field( $tzsem_data['name'] ?? $tzsem_data['id'] );
            $tzsem_data['icon'] = sanitize_text_field( $tzsem_data['icon'] ?? '📦' );
            $tzsem_data['service_types'] = (array) map_deep( $tzsem_data['service_types'] ?? array(), 'sanitize_text_field' );
            $tzsem_data['staff_skills']  = (array) map_deep( $tzsem_data['staff_skills'] ?? array(), 'sanitize_text_field' );
            return $tzsem_data;
        }

        public static function installed() {
            $installed = self::read_value( self::STATE_OPTION, array() );
            return is_array( $installed ) ? $installed : array();
        }

        public static function is_installed( $id ) {
            return ! empty( self::installed_owners( $id ) );
        }

        /* ============================================================
         *  Site details used in pack answers
         * ============================================================ */

        const VARS_OPTION = 'tz_sem_pack_vars';

        /** Placeholders used in pack answers. The site enters its own values on this page. */
        public static function default_vars() {
            return array(
                'price_note' => array( 'label' => __( 'How do you explain your prices to customers?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm the exact price with you before any work starts.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write one or two sentences about how you quote. Example: We confirm the exact price with you before any work starts.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'cancellation_notice' => array( 'label' => __( 'How much notice must customers give to cancel?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( "Customers need to give us [number] hours' notice to cancel a booking.", 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( "Write the notice time in hours. Example: [number] hours' notice before the booked time.", 'titan-zero-scheduling-enquiries-manager' ) ),
                'callout_note' => array( 'label' => __( 'Do you charge a callout or travel fee?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm any callout or travel fee with you when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then the fee and what it covers. Example: Yes, the callout fee is [amount] and covers [what it covers].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'deposit_note' => array( 'label' => __( 'Do you take a deposit when someone books?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'First-time bookings may require a deposit, and we tell you the amount when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then what the deposit covers. Example: Yes, a deposit of [amount] is due when you book.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'guarantee_note' => array( 'label' => __( 'What happens if a customer is not happy with the work?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We explain how we handle any problem with the work when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write how you handle complaints about the work. Example: Tell us what is not right, and we will [what you will do].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'warranty_note' => array( 'label' => __( 'Do you give a warranty on your work?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm our warranty terms with you before you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then how long the warranty lasts. Example: Yes, our work is covered for [number] months.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'emergency_note' => array( 'label' => __( 'Do you take emergency or after-hours calls?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm whether we take emergency calls outside business hours when you get in touch.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then when emergency calls are taken. Example: Yes, emergency calls are taken [days and hours].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'discount_note' => array( 'label' => __( 'Do you offer discounts or packages?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We may offer discounts and package pricing, and we explain any options when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then what discounts or packages you offer. Example: Yes, we offer [discount or package] for [who it is for].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'consult_note' => array( 'label' => __( 'Do you offer a first consultation?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We may offer a first consultation, and we explain what it includes when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then what a first consultation includes. Example: Yes, a first consultation lasts [length] and includes [what it includes].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'trial_note' => array( 'label' => __( 'Do you offer trial sessions?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We may offer trial sessions, and we explain the options when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then what a trial session includes. Example: Yes, a trial session lasts [length] and includes [what it includes].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'delivery_time' => array( 'label' => __( 'How long does a job usually take to finish?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm the usual completion time with you when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write the usual time a job takes. Example: Most jobs take [number] working days.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'raw_note' => array( 'label' => __( 'Do customers get raw or original files?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm whether raw or original files are included when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then how raw files are delivered. Example: Yes, raw files are delivered [how].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'minimum_note' => array( 'label' => __( 'Is there a minimum job size or fee?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm any minimum project fee with you when you enquire.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then the minimum fee. Example: Yes, the minimum fee is [amount].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'payment_note' => array( 'label' => __( 'When and how do customers pay?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm our payment terms and any deposit with you when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write when payment is due and how customers can pay. Example: Payment is due [when], by [payment methods].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'afterhours_note' => array( 'label' => __( 'When are you available outside normal hours?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm our after-hours availability when you get in touch.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write the days and hours you are available outside normal hours. Example: We are available [days and hours].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'appraisal_note' => array( 'label' => __( 'Do you offer appraisals and listings?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm the appraisal and listing options available when you call.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then what an appraisal includes. Example: Yes, an appraisal includes [what it includes].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'management_note' => array( 'label' => __( 'Do you offer property management?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm the property management options available when you call.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then the management services you offer. Example: Yes, we offer [services].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'rate_review_note' => array( 'label' => __( 'Do you offer rate reviews?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm the rate review process with you when you get in touch.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then how often rates are reviewed. Example: Yes, rates are reviewed [how often].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'audit_note' => array( 'label' => __( 'Do you offer audits or reviews?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm the audit and review options with you when you enquire.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then what an audit covers. Example: Yes, an audit covers [what it covers].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'contract_note' => array( 'label' => __( 'What are your contract terms and notice periods?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm our contract terms and notice periods with you when you enquire.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write the contract length and the notice needed to end it. Example: Contracts run for [period], with [notice] to end.', 'titan-zero-scheduling-enquiries-manager' ) ),
                'partner_note' => array( 'label' => __( 'Do you offer partner programs?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm the partner programs we offer when you enquire.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then what the program offers. Example: Yes, our partner program offers [what it offers].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'certification_note' => array( 'label' => __( 'What qualifications and certifications do you hold?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We share our qualifications and certifications when you enquire.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'List your qualifications and licences. Example: We hold [qualifications or licences].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'discovery_note' => array( 'label' => __( 'Do you offer a discovery session?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm whether a discovery session is available when you enquire.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then what the session covers. Example: Yes, a discovery session covers [what it covers].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'waitlist_note' => array( 'label' => __( 'Do you keep a waitlist for bookings?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm our waitlist options with you when you enquire.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then how the waitlist works. Example: Yes, customers join the waitlist by [how].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'bulk_bill_note' => array( 'label' => __( 'Do you bill insurers or offer rebates?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm our billing and rebate options with you when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write yes or no, then which billing options you offer. Example: Yes, we bill [insurer or rebate option].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'health_plan_note' => array( 'label' => __( 'Do you accept health plans?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm which health plans we accept when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'List the health plans you accept. Example: We accept [list of health plans].', 'titan-zero-scheduling-enquiries-manager' ) ),
                'touchup_window' => array( 'label' => __( 'How long after a job can a customer ask for a touch-up?', 'titan-zero-scheduling-enquiries-manager' ), 'default' => __( 'We confirm the touch-up window for each job when you book.', 'titan-zero-scheduling-enquiries-manager' ), 'help' => __( 'Write how long customers have to ask for a touch-up. Example: Customers can ask for a touch-up within [period] of finishing.', 'titan-zero-scheduling-enquiries-manager' ) ),
            );
        }

        /** The values in effect for this site: the saved value, or the default when blank. */
        public static function vars() {
            $saved = self::read_value( self::VARS_OPTION, array() );
            $saved = is_array( $saved ) ? $saved : array();
            $out = array();
            foreach ( self::default_vars() as $key => $spec ) {
                $val = isset( $saved[ $key ] ) && is_string( $saved[ $key ] ) ? trim( $saved[ $key ] ) : '';
                $out[ $key ] = ( '' !== $val ) ? $val : $spec['default'];
            }
            return $out;
        }

        /** Replaces {placeholders} in a pack's text. Unknown placeholders are left as they are. */
        public static function fill( $text, array $vars )
        {
            if ( ! is_string( $text ) ) { return ''; }
            return preg_replace_callback( '/\{([a-z_]+)\}/', function ( $m ) use ( $vars ) {
                return isset( $vars[ $m[1] ] ) && is_string( $vars[ $m[1] ] ) ? $vars[ $m[1] ] : $m[0];
            }, $text );
        }

        /** The pack as it will be installed, with the site's details filled in. */
        public static function apply_vars( array $pack )
        {
            if ( ! TZSEM_Pack_Mutation::valid_pack( $pack ) ) {
                if ( null !== self::$mutation_context ) { throw new RuntimeException( 'pack_invalid_shape' ); }
                return array();
            }
            $vars = self::vars();
            if ( ! empty( $pack['extra_prompt'] ) ) $pack['extra_prompt'] = self::fill( $pack['extra_prompt'], $vars );
            foreach ( (array) ( $pack['kb'] ?? array() ) as $i => $qa ) {
                $pack['kb'][ $i ]['q'] = self::fill( $qa['q'] ?? '', $vars );
                $pack['kb'][ $i ]['a'] = self::fill( $qa['a'] ?? '', $vars );
            }
            return $pack;
        }

        /* ---------- Site edits to a pack's answers and prices ---------- */

        const EDITS_OPTION = 'tz_sem_pack_edits';

        /** Saved edits for one pack, or for all packs when no id is given. */
        public static function edits( $id = null ) {
            $all = self::read_value( self::EDITS_OPTION, array() );
            $all = is_array( $all ) ? $all : array();
            if ( null === $id ) return $all;
            if ( isset( $all[ $id ] ) && is_array( $all[ $id ] ) ) return $all[ $id ];
            // Preserve historical ownership on direct lookup; canonical and legacy IDs share a fallback only when unambiguous.
            if ( self::collision( $id ) || self::equivalent_edits_conflict( $id, $all ) ) { return array(); }
            foreach ( self::equivalents( $id ) as $alias ) {
                if ( isset( $all[$alias] ) && is_array( $all[$alias] ) ) { return $all[$alias]; }
            }
            return array();
        }

        /** Stores one pack's edits, or removes them when none are left. */
        public static function save_edits( $id, array $edits ) {
            return self::mutate( 'edits', $id, static function () use ( $id, $edits ) { return self::save_edits_claimed( $id, $edits ); } );
        }

        private static function save_edits_claimed( $id, array $edits ) {
            if ( ! TZSEM_Pack_Mutation::valid_edits( $edits ) || self::collision( $id ) || count( self::installed_owners( $id ) ) > 1 ) { return self::collision_error(); }
            $all = self::edits();
            $equivalent = self::equivalents( $id );
            $id = $equivalent[0];
            if ( self::equivalent_edits_conflict( $id, $all ) ) { return self::collision_error(); }
            if ( empty( $edits['kb'] ) && empty( $edits['catalog'] ) && empty( $edits['kb_removed'] ) && empty( $edits['kb_added'] ) ) {
                foreach ( $equivalent as $key ) { unset( $all[$key] ); }
            } else {
                foreach ( $equivalent as $key ) { unset( $all[$key] ); }
                $all[ $id ] = $edits;
            }
            return self::write_value( self::EDITS_OPTION, $all );
        }

        /**
         * Keeps only what the site changed. $raw has the form values keyed by the pack's own
         * positions: kb[i] = array(q, a), catalog[i] = array(label, unit_price).
         * Text that still matches the filled-in default is not stored, so placeholders such as
         * {price_note} keep following the site details. Prices must be numbers of zero or more.
         */
        public static function clean_edits( array $raw, array $pack ) {
            $out    = array( 'kb' => array(), 'catalog' => array() );
            if ( ! TZSEM_Pack_Mutation::valid_pack( $pack ) ) { return $out; }
            $filled = self::apply_vars( $pack );

            foreach ( (array) ( $pack['kb'] ?? array() ) as $i => $qa ) {
                $row = $raw['kb'][ $i ] ?? null;
                if ( ! is_array( $row ) ) continue;
                $change = array();
                $q = trim( sanitize_text_field( ( is_string( $row['q'] ?? null ) ? $row['q'] : '' ) ) );
                $a = trim( sanitize_textarea_field( ( is_string( $row['a'] ?? null ) ? $row['a'] : '' ) ) ); // Answers are plain text from a textarea.
                if ( '' !== $q && $q !== ( $filled['kb'][ $i ]['q'] ?? '' ) ) $change['q'] = $q;
                if ( '' !== $a && $a !== ( $filled['kb'][ $i ]['a'] ?? '' ) ) $change['a'] = $a;
                if ( $change ) $out['kb'][ $i ] = $change;
            }

            // Questions the site removed from the pack, by pack position.
            $pack_kb_count = count( (array) ( $pack['kb'] ?? array() ) );
            $removed = array();
            foreach ( (array) ( $raw['kb_removed'] ?? array() ) as $i ) {
                if ( ! is_int( $i ) && ( ! is_string( $i ) || ! ctype_digit( $i ) ) ) { continue; }
                $i = (int) $i;
                if ( $i >= 0 && $i < $pack_kb_count ) { $removed[] = $i; }
            }
            $out['kb_removed'] = array_values( array_unique( $removed ) );

            // Questions the site added. Each needs both a question and an answer; capped at 20.
            $added = array();
            foreach ( array_slice( (array) ( $raw['kb_added'] ?? array() ), 0, 20 ) as $row ) {
                if ( ! is_array( $row ) ) continue;
                $q = trim( sanitize_text_field( ( is_string( $row['q'] ?? null ) ? $row['q'] : '' ) ) );
                $a = trim( sanitize_textarea_field( ( is_string( $row['a'] ?? null ) ? $row['a'] : '' ) ) );
                if ( '' !== $q && '' !== $a ) { $added[] = array( 'q' => $q, 'a' => $a ); }
            }
            $out['kb_added'] = $added;

            foreach ( (array) ( $pack['catalog'] ?? array() ) as $i => $item ) {
                $sku = (string) ( $item['sku'] ?? '' );
                $row = $raw['catalog'][ $i ] ?? null;
                if ( '' === $sku || ! is_array( $row ) ) continue;
                $change = array();
                $label = trim( sanitize_text_field( ( is_string( $row['label'] ?? null ) ? $row['label'] : '' ) ) );
                if ( '' !== $label && $label !== (string) ( $item['label'] ?? '' ) ) $change['label'] = $label;
                $price = str_replace( array( '$', ',', ' ' ), '', ( is_scalar( $row['unit_price'] ?? null ) ? (string) $row['unit_price'] : '' ) );
                if ( '' !== $price && is_numeric( $price ) && (float) $price >= 0 && (float) $price !== (float) ( $item['unit_price'] ?? 0 ) ) {
                    $change['unit_price'] = round( (float) $price, 2 );
                }
                if ( $change ) $out['catalog'][ $sku ] = $change;
            }
            return $out;
        }

        /** The pack with the site's answer and price edits applied. */
        public static function apply_edits( array $pack, array $edits ) {
            if ( ! TZSEM_Pack_Mutation::valid_pack( $pack ) || ! TZSEM_Pack_Mutation::valid_edits( $edits ) ) {
                if ( null !== self::$mutation_context ) { throw new RuntimeException( 'pack_invalid_shape' ); }
                return TZSEM_Pack_Mutation::valid_pack( $pack ) ? $pack : array();
            }
            foreach ( (array) ( $edits['kb'] ?? array() ) as $i => $change ) {
                if ( ! isset( $pack['kb'][ $i ] ) ) continue;
                foreach ( array( 'q', 'a' ) as $f ) {
                    if ( isset( $change[ $f ] ) ) $pack['kb'][ $i ][ $f ] = $change[ $f ];
                }
            }
            // Added questions follow the pack's own positions, so their indexes never clash with pack rows.
            $pack_kb_count = count( (array) ( $pack['kb'] ?? array() ) );
            foreach ( (array) ( $edits['kb_removed'] ?? array() ) as $i ) {
                unset( $pack['kb'][ (int) $i ] );
            }
            $n = $pack_kb_count;
            foreach ( array_slice( (array) ( $edits['kb_added'] ?? array() ), 0, 20 ) as $row ) {
                if ( ! is_array( $row ) || '' === ( is_string( $row['q'] ?? null ) ? $row['q'] : '' ) ) continue;
                $pack['kb'][ $n++ ] = array( 'q' => (string) $row['q'], 'a' => ( is_string( $row['a'] ?? null ) ? $row['a'] : '' ), 'keywords' => '', 'priority' => 0 );
            }
            foreach ( (array) ( $pack['catalog'] ?? array() ) as $i => $item ) {
                $sku = (string) ( $item['sku'] ?? '' );
                if ( '' === $sku || empty( $edits['catalog'][ $sku ] ) ) continue;
                foreach ( array( 'label', 'unit_price' ) as $f ) {
                    if ( isset( $edits['catalog'][ $sku ][ $f ] ) ) $pack['catalog'][ $i ][ $f ] = $edits['catalog'][ $sku ][ $f ];
                }
            }
            return $pack;
        }

        /** Saves the site details from the Vertical Packs page. */
        public function save_vars()
        {
            if ( ! isset( $_POST['tz_sem_pack_vars_save'] ) ) return;
            TZSEM_Admin_Write_Guard::enforce( 150, 65536 );
            if ( ! current_user_can( 'tz_sem_access' ) || TZSEM_Scoped_Store::company_id() < 1 ) return;
            $nonce = isset( $_POST['tz_sem_pack_vars_nonce'] ) && is_string( $_POST['tz_sem_pack_vars_nonce'] ) ? tzsem_request_text( 'post', 'tz_sem_pack_vars_nonce' ) : '';
            if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'tz_sem_pack_vars' ) ) return;

            $in    = isset( $_POST['pack_vars'] ) && is_array( $_POST['pack_vars'] ) ? map_deep( wp_unslash( $_POST['pack_vars'] ), 'sanitize_text_field' ) : array();
            if ( count( $in ) > count( self::default_vars() ) + 5 ) { return; }
            $clean = array();
            foreach ( self::default_vars() as $key => $spec ) {
                $clean[ $key ] = isset( $in[ $key ] ) && is_string( $in[ $key ] ) && strlen( $in[ $key ] ) <= 1500 ? sanitize_text_field( $in[ $key ] ) : ''; // Reject nested values; never store the string 'Array'.
            }
            $result = self::save_pack_vars( $clean );
            if ( is_wp_error( $result ) ) { self::upload_failed( $result->get_error_message() ); }
        }

        /* ============================================================
         *  Install / uninstall
         * ============================================================ */

        public static function install_pack( $id ) {
            return self::mutate( 'install', $id, static function () use ( $id ) { return self::install_pack_claimed( $id ); } );
        }

        private static function install_pack_claimed( $id, $seed_services = true ) {
            if ( self::collision( $id ) || self::equivalent_edits_conflict( $id, self::edits() ) ) { return self::collision_error(); }
            if ( self::is_installed( $id ) ) { return new WP_Error( 'already_installed', __( 'An equivalent pack is already installed.', 'titan-zero-scheduling-enquiries-manager' ) ); }
            $packs = self::available();
            if ( ! isset( $packs[$id] ) ) { return new WP_Error( 'not_found', __( 'That pack could not be found. Refresh the page and try again.', 'titan-zero-scheduling-enquiries-manager' ) ); }
            $pack = self::apply_edits( self::apply_vars( $packs[$id] ), self::edits( $id ) );
            $biz = self::read_value( 'tz_sem_business_profile', array() );
            $prompt = self::read_value( 'tz_sem_ai_system_prompt', '' );
            $catalog = $pack['catalog'] ?? array();
            $extra = $pack['extra_prompt'] ?? '';
            if ( ! TZSEM_Pack_Mutation::valid_pack( $pack ) || ( $pack['id'] ?? null ) !== $id || ! is_array( $biz ) || ( isset( $biz['services'] ) && ! is_string( $biz['services'] ) ) ||
                 ! is_string( $prompt ) || ! is_string( $extra ) || ! is_array( $catalog ) ||
                 false !== strpos( $extra, '<!-- pack:' ) || false !== strpos( $extra, '<!-- /pack:' ) ) {
                return self::collision_error();
            }
            foreach ( self::equivalents( $id ) as $raw_id ) {
                if ( false !== strpos( $prompt, '<!-- pack:' . $raw_id . ' -->' ) || false !== strpos( $prompt, '<!-- /pack:' . $raw_id . ' -->' ) ) {
                    return self::collision_error(); // Orphaned/legacy block must not trigger another catalogue dispatch.
                }
            }
            foreach ( (array) ( $pack['service_types'] ?? array() ) as $service_type ) { if ( ! is_string( $service_type ) || '' === trim( $service_type ) ) { return self::collision_error(); } }
            if ( $seed_services && ! empty( $pack['service_types'] ) ) {
                $existing = ! empty( $biz['services'] ) ? array_map( 'trim', explode( ',', $biz['services'] ) ) : array();
                $biz['services'] = implode( ', ', array_values( array_unique( array_merge( $existing, $pack['service_types'] ) ) ) );
            }
            $block = '' === $extra ? '' : "\n\n<!-- pack:{$id} -->\n" . $extra . "\n<!-- /pack:{$id} -->";
            $installed = self::installed();
            $installed[$id] = array(
                'id' => $id, 'name' => $pack['name'], 'installed' => current_time( 'mysql' ),
                'kb' => 0, 'catalog' => count( $catalog ), 'ownership_version' => 1,
                'prompt_block' => $block, 'pack_snapshot' => $pack,
            );

            // All local ownership writes precede any external hook. No retry after unknown hook outcome.
            self::write_value( 'tz_sem_business_profile', $biz );
            self::write_value( 'tz_sem_ai_services', $biz['services'] ?? '' );
            if ( '' !== $block ) { self::write_value( 'tz_sem_ai_system_prompt', $prompt . $block ); }
            self::write_value( self::STATE_OPTION, $installed );
            if ( $catalog ) { self::$mutation_context->dispatch( 'tzsem_pack_catalog_items', $catalog, $id ); }
            self::$mutation_context->dispatch( 'tzsem_vertical_pack_installed', $id, $pack );
            return array( 'ok' => true, 'kb' => 0, 'catalog' => count( $catalog ), 'pack' => $pack );
        }

        public static function uninstall_pack( $id ) {
            $result = self::mutate( 'uninstall', $id, static function () use ( $id ) { return self::uninstall_pack_claimed( $id ); } );
            return true === $result;
        }

        private static function uninstall_pack_claimed( $id ) {
            if ( self::collision( $id ) ) { return self::collision_error(); }
            $owners = self::installed_owners( $id );
            if ( 1 !== count( $owners ) ) { return self::collision_error(); }
            $id = $owners[0];
            $installed = self::installed();
            $meta = $installed[$id];
            if ( ! is_array( $meta ) || 1 !== ( $meta['ownership_version'] ?? null ) || $id !== ( $meta['id'] ?? null ) ||
                 ! is_string( $meta['prompt_block'] ?? null ) || ! TZSEM_Pack_Mutation::valid_pack( $meta['pack_snapshot'] ?? null ) ||
                 $id !== ( $meta['pack_snapshot']['id'] ?? null ) || ! is_array( $meta['pack_snapshot']['catalog'] ?? array() ) ) {
                return self::collision_error(); // Legacy install has no immutable dispatch/ownership evidence: never guess removal.
            }
            $pack = $meta['pack_snapshot'];
            $block = $meta['prompt_block'];
            $prompt = self::read_value( 'tz_sem_ai_system_prompt', '' );
            if ( ! is_string( $prompt ) ) { return self::collision_error(); }
            if ( '' !== $block ) {
                $expected = "\n\n<!-- pack:{$id} -->\n" . ( $pack['extra_prompt'] ?? '' ) . "\n<!-- /pack:{$id} -->";
                if ( $block !== $expected || 1 !== substr_count( $prompt, $block ) ) { return self::collision_error(); }
                $prompt = str_replace( $block, '', $prompt );
            }
            foreach ( self::equivalents( $id ) as $raw_id ) {
                if ( false !== strpos( $prompt, '<!-- pack:' . $raw_id . ' -->' ) || false !== strpos( $prompt, '<!-- /pack:' . $raw_id . ' -->' ) ) {
                    return self::collision_error();
                }
            }
            if ( '' !== $block ) { self::write_value( 'tz_sem_ai_system_prompt', $prompt ); }
            // Installation does not write KB records; never remove historical or owner-entered KB bytes.
            unset( $installed[$id] );
            self::write_value( self::STATE_OPTION, $installed );
            if ( ! empty( $pack['catalog'] ) ) { self::$mutation_context->dispatch( 'tzsem_pack_catalog_items_removed', $pack['catalog'], $id ); }
            self::$mutation_context->dispatch( 'tzsem_vertical_pack_uninstalled', $id, $pack );
            return true;
        }

        /* ============================================================
         *  Urgency signals (quotes read them through their own hooks)
         * ============================================================ */

        /** Merge all installed packs' urgency signals into one combined map. */
        public static function merged_urgency_signals() {
            $packs = self::available();
            $signals = array( 'emergency'=>array(), 'urgent'=>array(), 'routine'=>array() );
            foreach ( self::installed() as $id => $meta ) {
                if ( empty($packs[$id]['urgency_signals']) ) continue;
                foreach ( $signals as $level => $list ) {
                    if ( ! empty($packs[$id]['urgency_signals'][$level]) ) {
                        $signals[$level] = array_values( array_unique( array_merge(
                            $signals[$level],
                            (array)$packs[$id]['urgency_signals'][$level]
                        ) ) );
                    }
                }
            }
            return $signals;
        }

        /* ============================================================
         *  Admin UI
         * ============================================================ */

        public function add_menu() {
            add_submenu_page(
                '',
                __( 'Industry packs', 'titan-zero-scheduling-enquiries-manager' ),
                __( 'Industry packs', 'titan-zero-scheduling-enquiries-manager' ),
                'tz_sem_access',
                'tzsem-packs',
                array( &$this, 'render' )
            );
        }

        public function handle_actions() {
            if ( ! current_user_can('tz_sem_access') ) return;
            // Restrict mutation handling to the actual packs screen. The
            // installer must not execute on unrelated admin requests.
            $page = isset( $_REQUEST['page'] ) ? sanitize_key( tzsem_request_text( 'request', 'page' ) ) : '';
            if ( 'tzsem-packs' !== $page ) { return; }
            // Mutations must never be performed by a link or a prefetchable GET.
            if ( isset( $_GET['pack_install'] ) || isset( $_GET['pack_uninstall'] ) ) {
                wp_die( esc_html__( 'Pack changes require a POST request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
                return;
            }
            if ( isset( $_POST['pack_reconcile'] ) ) {
                TZSEM_Admin_Write_Guard::enforce( 20, 8192 );
                $fingerprint = isset( $_POST['pack_reconcile'] ) && is_string( $_POST['pack_reconcile'] ) ? sanitize_text_field( wp_unslash( $_POST['pack_reconcile'] ) ) : '';
                $nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
                if ( ! current_user_can( 'manage_options' ) || 'POST' !== strtoupper( tzsem_request_text( 'server', 'REQUEST_METHOD' ) ) ||
                    ! preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) || ! wp_verify_nonce( $nonce, 'pack_reconcile_' . $fingerprint ) ||
                    '1' !== tzsem_request_text( 'post', 'pack_reconciled' ) || isset( $_POST['pack_install'] ) || isset( $_POST['pack_uninstall'] ) || isset( $_POST['pack_delete'] ) ) {
                    wp_die( esc_html__( 'Invalid or unauthorized pack recovery request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                    return;
                }
                $result = TZSEM_Pack_Mutation::reconcile( $fingerprint, $nonce, true );
                wp_safe_redirect( is_wp_error( $result ) ? add_query_arg( 'pack_error', $result->get_error_message(), admin_url( 'admin.php?page=tzsem-packs' ) ) : admin_url( 'admin.php?page=tzsem-packs' ) );
                exit;
            }
            $has_install   = isset( $_POST['pack_install'] );
            $has_uninstall = isset( $_POST['pack_uninstall'] );
            $has_delete    = isset( $_POST['pack_delete'] );
            if ( $has_install || $has_uninstall || $has_delete ) {
                TZSEM_Admin_Write_Guard::enforce( 50, 16384 );
                if ( TZSEM_Scoped_Store::company_id() < 1 ) {
                    wp_die( esc_html__( 'Select a company first.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                    return;
                }
                if ( 'POST' !== strtoupper( tzsem_request_text( 'server', 'REQUEST_METHOD' ) ) ) {
                    wp_die( esc_html__( 'Pack changes require a POST request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
                    return;
                }
                if ( 1 < (int) $has_install + (int) $has_uninstall + (int) $has_delete ) {
                    wp_die( esc_html__( 'Conflicting pack actions.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                    return;
                }
                $operation = $has_install ? 'pack_install' : ( $has_delete ? 'pack_delete' : 'pack_uninstall' );
                $pack = isset( $_POST[ $operation ] ) && is_string( $_POST[ $operation ] ) ? sanitize_key( wp_unslash( $_POST[ $operation ] ) ) : '';
                $nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] )
                    ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
                if ( '' === $pack || ! wp_verify_nonce( $nonce, $operation . '_' . $pack ) ) {
                    wp_die( esc_html__( 'Invalid or expired pack action.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                    return;
                }
                if ( $has_install ) {
                    $res = self::install_pack( $pack );
                    if ( is_wp_error( $res ) ) {
                        wp_safe_redirect( add_query_arg( 'pack_error', $res->get_error_message(), admin_url( 'admin.php?page=tzsem-packs' ) ) );
                    } else {
                        wp_safe_redirect( add_query_arg( array(
                            'pack_installed' => $res['pack']['name'],
                            'kb'             => intval( $res['kb'] ),
                            'catalog'        => intval( $res['catalog'] ),
                        ), admin_url( 'admin.php?page=tzsem-packs' ) ) );
                    }
                    exit;
                }
                if ( $has_delete ) {
                    $deleted = self::delete_uploaded_pack( $pack );
                    wp_safe_redirect( $deleted
                        ? add_query_arg( 'pack_deleted', '1', admin_url( 'admin.php?page=tzsem-packs' ) )
                        : add_query_arg( 'pack_error', __( 'The uploaded pack could not be deleted.', 'titan-zero-scheduling-enquiries-manager' ), admin_url( 'admin.php?page=tzsem-packs' ) ) );
                    exit;
                }
                $removed = self::uninstall_pack( $pack );
                wp_safe_redirect( $removed ? admin_url( 'admin.php?page=tzsem-packs' ) : add_query_arg( 'pack_error', self::mutation_error()->get_error_message(), admin_url( 'admin.php?page=tzsem-packs' ) ) );
                exit;
            }
            // Reject malformed upload requests before attempting to process uploaded files.
            if ( ! empty( $_FILES ) && 'POST' !== strtoupper( tzsem_request_text( 'server', 'REQUEST_METHOD' ) ) ) {
                wp_die( esc_html__( 'Uploads require a POST request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
                return;
            }
            if ( isset( $_POST['tz_sem_pack_upload_nonce'] ) || ! empty( $_FILES ) ) {
                $nonce = tzsem_request_text( 'post', 'tz_sem_pack_upload_nonce' );
                if ( ! wp_verify_nonce( $nonce, 'tz_sem_pack_upload' ) ) {
                    wp_die( esc_html__( 'Invalid or expired upload request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                }
            }

            // Only POST requests may mutate industry-pack state. A valid nonce is
            // mandatory even for malformed upload attempts.
            if ( isset( $_POST['tz_sem_pack_upload_nonce'] ) || ! empty( $_FILES ) ) {
                if ( 'POST' !== strtoupper( tzsem_request_text( 'server', 'REQUEST_METHOD' ) ) ) {
                    wp_die( esc_html__( 'Uploads require a POST request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 405 ) );
                    return;
                }
                if ( $has_install || $has_uninstall ) {
                    wp_die( esc_html__( 'Conflicting pack actions.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 400 ) );
                    return;
                }
                if ( ! isset( $_POST['tz_sem_pack_upload_nonce'] ) || ! is_string( $_POST['tz_sem_pack_upload_nonce'] ) ||
                     ! wp_verify_nonce( tzsem_request_text( 'post', 'tz_sem_pack_upload_nonce' ), 'tz_sem_pack_upload' ) ) {
                    wp_die( esc_html__( 'Invalid or expired upload request.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                    return;
                }
                TZSEM_Admin_Write_Guard::enforce( 50, 16384 );
                if ( TZSEM_Scoped_Store::company_id() < 1 ) {
                    wp_die( esc_html__( 'Select a company first.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
                    return;
                }
                $this->handle_upload();
            }
        }

        public function render() {
            if ( ! current_user_can('tz_sem_access') ) return;
            TZSEM_Admin_Menu::render_settings_tabs( 'packs' );
            $packs     = self::available();
            $installed = self::installed();
            $recovery = TZSEM_Pack_Mutation::recovery_status();
            if ( null !== $recovery ) {
                echo '<div class="notice notice-error"><p>' . esc_html( self::mutation_error()->get_error_message() ) . '</p>';
                if ( current_user_can( 'manage_options' ) && '' !== $recovery['fingerprint'] ) {
                    $fingerprint = $recovery['fingerprint'];
                    echo '<p>' . esc_html( $recovery['operation'] . ' ' . $recovery['id'] ) . '</p>';
                    echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=tzsem-packs' ) ) . '">';
                    wp_nonce_field( 'pack_reconcile_' . $fingerprint );
                    echo '<p><label><input type="checkbox" name="pack_reconciled" value="1" required> ' . esc_html__( 'I checked the installed pack, profile, services, prompt and catalogue side effects and reconciled any partial changes. Do not automatically repeat the previous operation.', 'titan-zero-scheduling-enquiries-manager' ) . '</label></p>';
                    echo '<p><button type="submit" class="button" name="pack_reconcile" value="' . esc_attr( $fingerprint ) . '">' . esc_html__( 'Clear reconciled operation', 'titan-zero-scheduling-enquiries-manager' ) . '</button></p></form>';
                }
                echo '</div>';
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
            if ( isset($_GET['pack_installed']) ):
                ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php printf(
                        /* translators: 1: industry pack name, 2: number of questions and answers added, 3: number of price list items added. */
                        esc_html__('Installed "%1$s". Added %2$d questions and answers, and %3$d price list items.', 'titan-zero-scheduling-enquiries-manager'),
                        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
                        esc_html( tzsem_request_text( 'get', 'pack_installed' ) ),
                        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
                        intval( tzsem_request_text( 'get', 'kb', 0 ) ),
                        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state.
                        intval( tzsem_request_text( 'get', 'catalog', 0 ) )
                    ); ?></p>
                    <?php
                    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display value.
                    $tzsem_installed_pack = tzsem_request_text( 'get', 'pack_installed' );
                    // Slim trade banner for the pack just installed. This page has no pack rows, so the banner shows in this notice.
                    $tzsem_slim_url = self::slim_banner_url_for_name( $tzsem_installed_pack, $packs );
                    if ( '' !== $tzsem_slim_url ) { ?>
                        <img class="tzsem-packs-banner" src="<?php echo esc_url( $tzsem_slim_url ); ?>" alt="<?php echo esc_attr( sprintf( /* translators: %s: name of an industry pack, such as Plumbing. */ __( 'Banner for the %s pack', 'titan-zero-scheduling-enquiries-manager' ), $tzsem_installed_pack ) ); ?>" width="1440" height="220" loading="lazy" decoding="async" />
                    <?php }
                    ?>
                </div>
            <?php endif; ?>
            <?php /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state. */ ?>
            <?php if ( isset($_GET['pack_error']) ): ?>
                <?php /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state. */ ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html( tzsem_request_text( 'get', 'pack_error' ) ); ?></p></div>
            <?php endif; ?>
            <?php /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state. */ ?>
            <?php if ( isset($_GET['pack_uploaded']) || isset($_GET['pack_deleted']) ): ?>
                <?php /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request value used for display or routing; this code path changes no state. */ ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html( isset($_GET['pack_deleted']) ?__( 'The uploaded pack was deleted.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Pack uploaded. You can install it from the list below.', 'titan-zero-scheduling-enquiries-manager' ) ); ?></p></div>
            <?php endif; ?>

            <div class="wrap">
                <h1>📦 <?php echo wp_kses( TZSEM_UI_Graphics::brand_html( 'services' ), TZSEM_UI_Graphics::allowed_html() ); ?><?php esc_html_e('Industry packs','titan-zero-scheduling-enquiries-manager'); ?></h1>
                <p style="max-width:780px;font-size:14px;line-height:1.6;">
                    <?php esc_html_e('A pack provides reference answers, service types and catalogue input for your industry. Installing records its local settings and offers catalogue items to the connected Quotes integration, if present. Removing a verified pack removes its owned prompt and sends its saved catalogue input for removal; it does not remove your service list or unrelated text. Older or conflicting pack ownership must be reviewed manually.', 'titan-zero-scheduling-enquiries-manager'); ?>
                </p>

                <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(320px, 1fr));gap:16px;margin-top:20px;">
                    <?php $uploaded_packs = self::read_value( 'tz_sem_user_packs', array() );
                    foreach ( $packs as $id => $pack ):
                        $is_in       = self::is_installed( $id );
                        $is_uploaded = is_array( $uploaded_packs ) && isset( $uploaded_packs[ $id ] );
                        $owners = self::installed_owners( $id );
                        $blocked = self::collision( $id ) || count( $owners ) > 1 || ( $is_in && 1 !== ( $installed[$owners[0]]['ownership_version'] ?? null ) );
                        ?>
                        <div style="border:1px solid #333a48;border-radius:12px;background:#232834;overflow:hidden;display:flex;flex-direction:column;">
                            <?php if ( '' !== self::trade_banner_url( $id ) ) { ?>
                            <img src="<?php echo esc_url( self::trade_banner_url( $id ) ); ?>" alt="<?php echo esc_attr( sprintf( /* translators: %s: name of an industry pack, such as Plumbing. */ __( 'Banner for the %s pack', 'titan-zero-scheduling-enquiries-manager' ), $pack['name'] ) ); ?>" width="1544" height="500" loading="lazy" style="display:block;width:100%;max-width:100%;height:auto;" />
                            <?php } ?>
                        <div style="background:linear-gradient(135deg,#0f172a,#1e293b);color:#fff;padding:20px;">
                                <div style="font-size:36px;line-height:1;"><?php echo esc_html( $pack['icon'] ?? '📦' ); ?></div>
                                <h3 style="margin:10px 0 4px;color:#fff;"><?php echo esc_html( $pack['name'] ); ?></h3>
                                <p style="margin:0;font-size:12px;color:#a4acba;"><?php echo esc_html( $pack['tagline'] ?? $pack['description'] ?? '' ); ?></p>
                                <?php if ( ! empty( $pack['legacy'] ) ) { ?>
                                <p style="margin:8px 0 0;font-size:12px;color:#fbbf24;"><?php esc_html_e( 'Older vertical. Kept because this site uses it. It is no longer offered to new sites.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                                <?php } ?>
                            </div>
                            <div style="padding:16px;flex:1;display:flex;flex-direction:column;">
                                <ul style="list-style:none;padding:0;margin:0 0 12px;font-size:13px;color:#a4acba;line-height:1.7;">
                                    <li>💰 <?php echo count( $pack['catalog'] ?? array() ); ?> <?php esc_html_e('price list items','titan-zero-scheduling-enquiries-manager'); ?></li>
                                    <li>🔧 <?php echo count( $pack['service_types'] ?? array() ); ?> <?php esc_html_e('service types','titan-zero-scheduling-enquiries-manager'); ?></li>
                                    <?php if ( ! empty($pack['urgency_signals']['emergency']) ): ?>
                                        <li>🚨 <?php esc_html_e('Spots emergency wording','titan-zero-scheduling-enquiries-manager'); ?></li>
                                    <?php endif; ?>
                                </ul>
                                <?php if ( ! empty($pack['service_types']) ): ?>
                                    <div style="font-size:11px;color:#a4acba;margin-bottom:12px;">
                                        <?php echo esc_html( implode(' · ', array_slice( $pack['service_types'], 0, 4 ) ) ); ?>
                                    </div>
                                <?php endif; ?>
                                <div style="margin-top:auto;">
                                    <?php if ( $blocked ): ?>
                                        <p><?php esc_html_e( 'Pack changes are blocked because ownership cannot be verified. Review the original installed or uploaded pack, prompt and catalogue with the site owner. No automatic removal or repeat installation is performed.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
                                    <?php else: ?>
                                    <form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=tzsem-packs' ) ); ?>"<?php echo $is_in ? ' data-tzsem-confirm="' . esc_attr__( 'Remove this verified pack? Its owned prompt is removed and the connected catalogue integration is notified. Your service list stays unchanged.', 'titan-zero-scheduling-enquiries-manager' ) . '"' : ''; ?>>
                                        <?php wp_nonce_field( ( $is_in ? 'pack_uninstall_' : 'pack_install_' ) . $id ); ?>
                                        <?php if ( $is_in ): ?>
                                            <button type="submit" class="button" name="pack_uninstall" value="<?php echo esc_attr( $id ); ?>">
                                                <?php esc_html_e( 'Remove pack (installed)', 'titan-zero-scheduling-enquiries-manager' ); ?>
                                            </button>
                                        <?php else: ?>
                                            <button type="submit" class="button button-primary" name="pack_install" value="<?php echo esc_attr( $id ); ?>">
                                                <?php esc_html_e( 'Install this pack', 'titan-zero-scheduling-enquiries-manager' ); ?>
                                            </button>
                                        <?php endif; ?>
                                    </form>
                                    <?php if ( $is_uploaded && ! $is_in ): ?>
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=tzsem-packs' ) ); ?>" style="margin-top:8px;" data-tzsem-confirm="<?php echo esc_attr__( 'Delete this uninstalled uploaded pack from this site?', 'titan-zero-scheduling-enquiries-manager' ); ?>">
                                            <?php wp_nonce_field( 'pack_delete_' . $id ); ?>
                                            <button type="submit" class="button" name="pack_delete" value="<?php echo esc_attr( $id ); ?>">
                                                <?php esc_html_e( 'Delete uploaded pack', 'titan-zero-scheduling-enquiries-manager' ); ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <?php endif; // Verified ownership. ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <hr style="margin:40px 0 20px;" />

                <h2><?php esc_html_e('Your details and policies','titan-zero-scheduling-enquiries-manager'); ?></h2>
                <p style="max-width:780px;">
                    <?php esc_html_e('These details fill in the answers from your packs. Enter your own policies, notice periods and prices. Your changes apply only to this site. They do not change the packs that came with the plugin. A pack keeps the details captured when installed. Only a pack with verified ownership can be removed for a new installation. Any text in [square brackets] is a fill-in: replace it with your own details before your site goes live. Check every answer before customers see it.', 'titan-zero-scheduling-enquiries-manager'); ?>
                </p>
                <form method="post">
                    <?php wp_nonce_field('tz_sem_pack_vars','tz_sem_pack_vars_nonce'); ?>
                    <table class="form-table">
                        <?php $current_vars = self::vars(); foreach ( self::default_vars() as $key => $spec ): ?>
                            <tr>
                                <th scope="row"><label for="pv_<?php echo esc_attr($key); ?>"><?php echo esc_html($spec['label']); ?></label></th>
                                <td><input type="text" class="large-text" id="pv_<?php echo esc_attr($key); ?>" name="pack_vars[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr( $current_vars[ $key ] ); ?>" /></td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                    <p><button class="button button-primary" name="tz_sem_pack_vars_save" value="1"><?php esc_html_e('Save my details','titan-zero-scheduling-enquiries-manager'); ?></button></p>
                </form>

                <h2><?php esc_html_e('Upload your own pack','titan-zero-scheduling-enquiries-manager'); ?></h2>
                <p><?php esc_html_e('Got a pack from someone else? Upload its JSON file here. The pack is saved in your WordPress database, and no files are saved to your server.', 'titan-zero-scheduling-enquiries-manager'); ?></p>
                <form method="post" enctype="multipart/form-data">
                    <?php wp_nonce_field('tz_sem_pack_upload','tz_sem_pack_upload_nonce'); ?>
                    <p>
                        <input type="file" name="pack_file" accept="application/json,.json" required />
                        <button class="button"><?php esc_html_e('Upload pack','titan-zero-scheduling-enquiries-manager'); ?></button>
                    </p>
                    <p style="color:#92400e;font-size:12px;">
                        <?php esc_html_e('Only upload packs from people you trust. A pack can add questions and answers, price list items and instructions for your AI receptionist on this site.', 'titan-zero-scheduling-enquiries-manager'); ?>
                    </p>
                </form>
            </div>
            <?php
        }

        const MAX_UPLOAD_BYTES = 524288;

        /** Sends the admin back to the packs screen with an error notice. The message is encoded once, by add_query_arg(). */
        private static function upload_failed( $message ) {
            wp_safe_redirect( add_query_arg( 'pack_error', $message, admin_url( 'admin.php?page=tzsem-packs' ) ) );
            exit;
        }

        /** Removes an uploaded pack from the same option it was stored in. Installed packs are uninstalled first. */
        private static function delete_uploaded_pack( $id ) {
            return true === self::mutate( 'delete', $id, static function () use ( $id ) { return self::delete_uploaded_pack_claimed( $id ); } );
        }

        private static function delete_uploaded_pack_claimed( $id ) {
            $user_packs = self::read_value( 'tz_sem_user_packs', array() );
            if ( self::collision( $id ) || ! is_array( $user_packs ) || ! isset( $user_packs[ $id ] ) ) { return false; }
            if ( self::is_installed( $id ) ) { return false; }
            unset( $user_packs[ $id ] );
            if ( ! self::write_value( 'tz_sem_user_packs', $user_packs ) ) { return false; }
            return true;
        }

        private function handle_upload() {
            if ( ! current_user_can( 'tz_sem_access' ) || TZSEM_Scoped_Store::company_id() < 1 ||
                 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) { return; }
            if ( ! wp_verify_nonce( tzsem_request_text( 'post', 'tz_sem_pack_upload_nonce' ), 'tz_sem_pack_upload' ) ) { return; }
            // The temporary path is a server path: it is sanitised here, checked with is_uploaded_file(), and never output.
            $tmp_path = isset( $_FILES['pack_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['pack_file']['tmp_name'] ) ) : '';
            $file_size = isset( $_FILES['pack_file']['size'] ) && is_int( $_FILES['pack_file']['size'] ) ? intval( $_FILES['pack_file']['size'] ) : 0;
            if ( ! isset( $_FILES['pack_file']['error'] ) || ! is_int( $_FILES['pack_file']['error'] ) ||
                 UPLOAD_ERR_OK !== $_FILES['pack_file']['error'] || $file_size < 1 ) {
                self::upload_failed( __( 'The file could not be uploaded. Check the file and try again.', 'titan-zero-scheduling-enquiries-manager' ) );
            }
            if ( $file_size > self::MAX_UPLOAD_BYTES ) {
                self::upload_failed( __( 'The file is too large. The limit is 512 KB.', 'titan-zero-scheduling-enquiries-manager' ) );
            }
            if ( '' === $tmp_path || ! is_uploaded_file( $tmp_path ) ) {
                self::upload_failed( __( 'The file could not be uploaded. Check the file and try again.', 'titan-zero-scheduling-enquiries-manager' ) );
            }
            // Only a .json file is accepted. The file is parsed as data and never stored or served.
            $tmp_name = isset( $_FILES['pack_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['pack_file']['name'] ) ) : '';
            if ( 'json' !== strtolower( pathinfo( $tmp_name, PATHINFO_EXTENSION ) ) ) {
                self::upload_failed( __( 'Only .json pack files can be uploaded.', 'titan-zero-scheduling-enquiries-manager' ) );
            }
            $raw      = false;
            if ( is_readable( $tmp_path ) ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
                if ( WP_Filesystem() && isset( $GLOBALS['wp_filesystem'] ) ) $raw = $GLOBALS['wp_filesystem']->get_contents( $tmp_path );
            }
            if ( ! $raw || strlen( $raw ) > self::MAX_UPLOAD_BYTES ) {
                self::upload_failed( __( 'The file could not be read. Check the file and try again.', 'titan-zero-scheduling-enquiries-manager' ) );
            }
            $tzsem_data = json_decode( $raw, true, 32 );
            if ( ! TZSEM_Pack_Import_Guard::validate( $tzsem_data ) ) {
                self::upload_failed( __( 'This is not a valid pack file. Check the file and try again.', 'titan-zero-scheduling-enquiries-manager' ) );
            }
            $tzsem_data = self::sanitize_pack_data( $tzsem_data );
            $tzsem_data['id'] = sanitize_key( $tzsem_data['id'] );
            $result = self::mutate( 'upload', $tzsem_data['id'], static function () use ( $tzsem_data ) {
                $user_packs = self::read_value( 'tz_sem_user_packs', array() );
                if ( ! is_array( $user_packs ) || count( $user_packs ) > 200 || in_array( $tzsem_data['id'], self::reserved_ids(), true ) || self::is_installed( $tzsem_data['id'] ) || self::collision( $tzsem_data['id'] ) ) {
                    return self::collision_error();
                }
                $available = self::available();
                if ( isset( $available[ $tzsem_data['id'] ] ) && ! isset( $user_packs[ $tzsem_data['id'] ] ) ) { return self::collision_error(); }
                $user_packs[ $tzsem_data['id'] ] = $tzsem_data;
                return self::write_value( 'tz_sem_user_packs', $user_packs );
            } );
            if ( is_wp_error( $result ) ) { self::upload_failed( $result->get_error_message() ); }

            wp_safe_redirect( add_query_arg('pack_uploaded', '1', admin_url('admin.php?page=tzsem-packs') ) );
            exit;
        }

        /** Cleans every text value of an uploaded pack. Keys and structure are kept. Other scalar types pass through. */
        private static function sanitize_pack_data( $node ) {
            if ( is_array( $node ) ) {
                $clean = array();
                foreach ( $node as $key => $value ) {
                    $clean[ $key ] = self::sanitize_pack_data( $value );
                }
                return $clean;
            }
            if ( is_string( $node ) ) {
                return sanitize_textarea_field( $node );
            }
            return ( is_int( $node ) || is_float( $node ) || is_bool( $node ) || null === $node ) ? $node : null;
        }
    }

    $TZSEM_Vertical_Packs_obj = new TZSEM_Vertical_Packs();
    global $tzsem_addons_objs_list;
    $tzsem_addons_objs_list[ $TZSEM_Vertical_Packs_obj->get_addon_id() ] = $TZSEM_Vertical_Packs_obj;
}
