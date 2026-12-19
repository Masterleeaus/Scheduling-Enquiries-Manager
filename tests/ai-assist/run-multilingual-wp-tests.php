<?php
/**
 * Tests for issue #26 wiring: administrator-configured languages, the capability check on saving them, consent-gated
 * hosted translation and payload minimisation. Issue #402: the language list is kept per company (TZSEM_Scoped_Store),
 * so tenant isolation of the language option is tested here too.
 *
 * Runs in two modes:
 * - Standalone (php tests/ai-assist/run-multilingual-wp-tests.php): WordPress stand-ins below hold options, users and filters.
 * - Inside WordPress (tests/runtime/run-wp-runtime.sh, via wp eval-file): the real option, user and filter APIs are used,
 *   and state is cleaned up at the end.
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }

$GLOBALS['mt_pass'] = 0;
$GLOBALS['mt_fail'] = 0;
function mt( $name, $ok ) {
    if ( $ok ) { $GLOBALS['mt_pass']++; } else { $GLOBALS['mt_fail']++; echo 'FAIL ' . $name . "\n"; }
}

// ---- WordPress stand-ins (declared only when WordPress has not already loaded them) -------------------------------
if ( ! function_exists( '__' ) ) { function __( $text, $domain = '' ) { return $text; } }
if ( ! function_exists( 'absint' ) ) { function absint( $value ) { return abs( (int) $value ); } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); } }
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $thing ) { return $thing instanceof WP_Error; } }
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        public function __construct( $code = '', $message = '' ) { $this->code = $code; }
        public function get_error_code() { return $this->code; }
    }
}
$GLOBALS['mt_options'] = array();
$GLOBALS['mt_caps']    = array();
$GLOBALS['mt_filters'] = array();
$GLOBALS['mt_previous_options'] = array();
if ( ! function_exists( 'get_option' ) ) {
    function get_option( $name, $default = false ) {
        return array_key_exists( $name, $GLOBALS['mt_options'] ) ? $GLOBALS['mt_options'][ $name ] : $default;
    }
}
if ( ! function_exists( 'update_option' ) ) {
    function update_option( $name, $value, $autoload = null ) { $GLOBALS['mt_options'][ $name ] = $value; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
    function delete_option( $name ) { unset( $GLOBALS['mt_options'][ $name ] ); return true; }
}
if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability ) { return ! empty( $GLOBALS['mt_caps'][ $capability ] ); }
}
if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( $tag, $callback ) { $GLOBALS['mt_filters'][ $tag ] = $callback; }
}
if ( ! function_exists( 'remove_all_filters' ) ) {
    function remove_all_filters( $tag ) { unset( $GLOBALS['mt_filters'][ $tag ] ); }
}
if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $tag, $value, ...$args ) {
        if ( ! isset( $GLOBALS['mt_filters'][ $tag ] ) ) { return $value; }
        return call_user_func( $GLOBALS['mt_filters'][ $tag ], $value, ...$args );
    }
}
if ( ! function_exists( 'do_action' ) ) { function do_action( $tag, ...$args ) { return null; } }

$inside_wp = function_exists( 'wp_set_current_user' );

// Standalone only: a company context, so the request-company code paths run. Company 1 owns the legacy site values,
// company 2 is the tenant that acts in these tests. Inside WordPress the real company is used.
if ( ! $inside_wp && ! class_exists( 'TZSEM_Local_Business', false ) ) {
    class TZSEM_Local_Business {
        public static function id() { return (int) $GLOBALS['mt_company']; }
        public static function default_id() { return 1; }
    }
    $GLOBALS['mt_company'] = 2;
}

/** Sets or clears an option through the API the plugin reads from. */
function mt_option( $name, $value = null ) {
    if ( null === $value ) { delete_option( $name ); } else { update_option( $name, $value ); }
}

/** Saves a test-only option while preserving any pre-existing value for the cleanup below. */
function mt_test_option( $name, $value ) {
    if ( ! array_key_exists( $name, $GLOBALS['mt_previous_options'] ) ) {
        $missing = '__tzsem_multilingual_test_option_missing__';
        $current = get_option( $name, $missing );
        $GLOBALS['mt_previous_options'][ $name ] = $missing === $current
            ? array( 'exists' => false )
            : array( 'exists' => true, 'value' => $current );
    }
    update_option( $name, $value );
}

/** Sets or clears one company's reply-language list through the scoped store (null clears it). */
function mt_locales( $company, $value = null ) {
    if ( null === $value ) { TZSEM_Scoped_Store::delete( TZSEM_AI_Multilingual::OPTION, $company ); } else { TZSEM_Scoped_Store::update( TZSEM_AI_Multilingual::OPTION, $value, $company ); }
}

/** Grants or removes the administrator capability for the next call. */
function mt_as_admin( $admin ) {
    if ( function_exists( 'wp_set_current_user' ) ) {
        $ids = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
        wp_set_current_user( $admin && ! empty( $ids ) ? (int) $ids[0] : 0 );
    } else {
        $GLOBALS['mt_caps'] = $admin ? array( 'manage_options' => true ) : array();
    }
}

$dir = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager/includes/';
if ( ! class_exists( 'TZSEM_Hosted_AI_Connector' ) ) { require_once $dir . 'class-tzsem-hosted-ai-connector.php'; }
if ( ! class_exists( 'TZSEM_AI_Multilingual' ) ) { require_once $dir . 'ai-assist/class-tzsem-ai-multilingual.php'; }
if ( ! class_exists( 'TZSEM_Scoped_Store' ) ) { require_once $dir . 'class-tzsem-scoped-store.php'; }
if ( ! class_exists( 'TZSEM_AI_Services' ) ) { require_once $dir . 'class-tzsem-ai-services.php'; }
if ( ! class_exists( 'TZSEM_Central_Tenant' ) ) { require_once $dir . 'class-tzsem-central-tenant.php'; }
if ( ! class_exists( 'TZSEM_Central_Entitlements' ) ) { require_once $dir . 'class-tzsem-central-entitlements.php'; }

/** The request's company: standalone 2 (stand-in), inside WordPress the real company, which must be non-zero. */
$co = (int) TZSEM_Scoped_Store::company_id();
mt( 'a request company is available for the tests', $co > 0 );

/** Records every payload it receives and returns the response chosen by the test. */
function mt_connector( $response ) {
    return new class( $response ) {
        public $calls = array();
        private $response;
        public function __construct( $response ) { $this->response = $response; }
        public function send( $capability, $payload ) {
            $this->calls[] = array( 'capability' => $capability, 'payload' => $payload );
            return $this->response;
        }
    };
}

function mt_set_connector( $connector ) {
    remove_all_filters( TZSEM_Hosted_AI_Connector::FILTER );
    add_filter( TZSEM_Hosted_AI_Connector::FILTER, function () use ( $connector ) { return $connector; } );
}

/** Synthetic, company-scoped plan used only when testing the hosted translation gate. */
function mt_set_plan( $plan_level = 'assistant', $verified_site_pin = true ) {
    global $co;
    $site_id = 'multilingual-test-site';
    mt_test_option( TZSEM_Central_Tenant::OPTION, array(
        'v' => TZSEM_Central_Tenant::RECORD_VERSION,
        'site_id' => $site_id,
        'company_uuid' => '11111111-1111-4111-8111-111111111111',
        'expires_at' => time() + 3600,
        'operations' => array( TZSEM_Central_Tenant::OPERATION_HOSTED ),
    ) );
    mt_test_option( TZSEM_Central_Tenant::SECRET_OPTION, str_repeat( 'a', 64 ) );
    mt_test_option( TZSEM_AI_Services::OPTION, array(
        'schema_version' => TZSEM_AI_Services::SCHEMA_VERSION,
        'company_id' => (int) $co,
        'state' => TZSEM_AI_Services::STATE_ACTIVE,
        'entitlements' => 'assistant' === $plan_level ? array( TZSEM_AI_Services::LEVEL_ASSISTANT ) : array(),
        'expires_at' => time() + 3600,
        'source' => 'central',
        'contract' => TZSEM_Central_Entitlements::CONTRACT,
        'plan_level' => $plan_level,
    ) );
    if ( $verified_site_pin ) {
        mt_test_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, $site_id );
    } else {
        if ( ! array_key_exists( TZSEM_Central_Entitlements::SIGNATURE_OPTION, $GLOBALS['mt_previous_options'] ) ) {
            $missing = '__tzsem_multilingual_test_option_missing__';
            $current = get_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, $missing );
            $GLOBALS['mt_previous_options'][ TZSEM_Central_Entitlements::SIGNATURE_OPTION ] = $missing === $current
                ? array( 'exists' => false )
                : array( 'exists' => true, 'value' => $current );
        }
        delete_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION );
    }
}

// Start from a clean state.
mt_option( TZSEM_AI_Multilingual::OPTION );
mt_locales( $co );
mt_locales( 901 );
mt_locales( 902 );
mt_option( TZSEM_Hosted_AI_Connector::CONSENT );
$vars = array( 'service' => 'Deep Clean', 'date' => '2026-11-20' );

// ---- Administrator-configured languages (per company) ---------------------------------------------------------------
mt_as_admin( false );
$saved = TZSEM_AI_Multilingual::save_configured_locales( array( 'es-MX', 'fr' ), $co );
mt( 'non-admin cannot save languages', false === $saved && array() === TZSEM_AI_Multilingual::configured_locales( $co ) );

mt_as_admin( true );
$saved = TZSEM_AI_Multilingual::save_configured_locales( array( 'en_au', '<script>', 'es-MX', 'es-MX', 'fr', 'de', 'it', 'pt', 'nl' ), $co );
mt( 'admin save drops invalid, dedupes and caps at five', $saved === array( 'en-AU', 'es-MX', 'fr', 'de', 'it' ) );
mt( 'configured_locales reads the saved list for that company', TZSEM_AI_Multilingual::configured_locales( $co ) === array( 'en-AU', 'es-MX', 'fr', 'de', 'it' ) );
mt( 'save with unchanged value still reports success', TZSEM_AI_Multilingual::save_configured_locales( array( 'en-AU', 'es-MX', 'fr', 'de', 'it' ), $co ) === array( 'en-AU', 'es-MX', 'fr', 'de', 'it' ) );
mt( 'save with no company is refused and writes no site-wide option', false === TZSEM_AI_Multilingual::save_configured_locales( array( 'fr' ), 0 ) && null === get_option( TZSEM_AI_Multilingual::OPTION, null ) );

mt_locales( $co, array( '<b>', 'ar', 'not a tag!' ) );
mt( 'corrupt stored value is sanitised on read', TZSEM_AI_Multilingual::configured_locales( $co ) === array( 'ar' ) );
mt_locales( $co, 'garbage' );
mt( 'non-array stored value reads as empty', TZSEM_AI_Multilingual::configured_locales( $co ) === array() );
mt_as_admin( false );

// ---- Tenant isolation of the language option (issue #402) -----------------------------------------------------------
mt_as_admin( true );
TZSEM_AI_Multilingual::save_configured_locales( array( 'es' ), 901 );
mt( 'tenant A list is saved for tenant A', TZSEM_AI_Multilingual::configured_locales( 901 ) === array( 'es' ) );
mt( 'tenant B cannot read tenant A languages', TZSEM_AI_Multilingual::configured_locales( 902 ) === array() );
TZSEM_AI_Multilingual::save_configured_locales( array( 'fr' ), 902 );
mt( 'tenant B save does not change tenant A list', TZSEM_AI_Multilingual::configured_locales( 901 ) === array( 'es' ) && TZSEM_AI_Multilingual::configured_locales( 902 ) === array( 'fr' ) );
mt_option( TZSEM_AI_Multilingual::OPTION, array( 'de' ) );
mt( 'a raw site-wide value is not read by tenant A or B', TZSEM_AI_Multilingual::configured_locales( 901 ) === array( 'es' ) && TZSEM_AI_Multilingual::configured_locales( 902 ) === array( 'fr' ) );
mt( 'a raw site-wide value is not read with no company', TZSEM_AI_Multilingual::configured_locales( 0 ) === array() );
mt_as_admin( false );
if ( ! $inside_wp ) {
    // Standalone stand-in: company 1 is the legacy owner, so a site-wide value saved before scoping moves to it only.
    // Forget the migration marker and cache first, so this check runs the one-time copy.
    mt_option( TZSEM_AI_Multilingual::OPTION );
    delete_option( 'tzsem_c1_scope_migrated' );
    delete_option( TZSEM_Scoped_Store::option_name( TZSEM_AI_Multilingual::OPTION, 1 ) );
    TZSEM_Scoped_Store::reset_cache();
    mt_option( TZSEM_AI_Multilingual::OPTION, array( 'de' ) );
    mt( 'legacy site-wide value is inherited by the default company only', TZSEM_AI_Multilingual::configured_locales( 1 ) === array( 'de' ) && TZSEM_AI_Multilingual::configured_locales( 2 ) === array() );
    delete_option( 'tzsem_c1_scope_migrated' );
    delete_option( TZSEM_Scoped_Store::option_name( TZSEM_AI_Multilingual::OPTION, 1 ) );
    TZSEM_Scoped_Store::reset_cache();
}
mt_option( TZSEM_AI_Multilingual::OPTION );

// ---- Fixed texts first, no hosted call -----------------------------------------------------------------------------
mt_locales( $co, array( 'en-AU', 'es' ) );
mt_option( TZSEM_Hosted_AI_Connector::CONSENT, 'granted' );
$connector = mt_connector( array( 'ok' => true, 'text' => 'should not be used' ) );
mt_set_connector( $connector );
$r = TZSEM_AI_Multilingual::reply_configured( 'booking_confirm_request', 'es-MX', $vars );
mt( 'fixed translation used before hosted', $r['source'] === 'fixed' && $r['text'] === 'Responda para confirmar su cita de Deep Clean el 2026-11-20.' );
mt( 'fixed translation makes no hosted call', count( $connector->calls ) === 0 );

// ---- Consent gate: hosted translation is refused without consent --------------------------------------------------
mt_locales( $co, array( 'en-AU', 'ar' ) );
mt_option( TZSEM_Hosted_AI_Connector::CONSENT );
$connector = mt_connector( array( 'ok' => true, 'text' => 'مرحبا Deep Clean 2026-11-20' ) );
mt_set_connector( $connector );
$r = TZSEM_AI_Multilingual::reply_configured( 'contact_human', 'ar', $vars );
mt( 'without consent no hosted call is made', count( $connector->calls ) === 0 );
mt( 'without consent English is returned with handoff', $r['action'] === 'handoff' && $r['source'] === 'english' && $r['reason'] === 'hosted_no_consent' );

// ---- With consent and a connector: accepted hosted translation, minimal payload ------------------------------------
mt_option( TZSEM_Hosted_AI_Connector::CONSENT, 'granted' );
$connector = mt_connector( array( 'ok' => true, 'text' => 'should not be used for Free' ) );
mt_set_connector( $connector );
mt_set_plan( 'free' );
$r = TZSEM_AI_Multilingual::reply_configured( 'booking_confirm_request', 'ar', $vars );
mt( 'paired Free translation remains local', count( $connector->calls ) === 0 && $r['source'] === 'english' && $r['action'] === 'handoff' );

mt_set_plan( 'assistant', false );
$r = TZSEM_AI_Multilingual::reply_configured( 'booking_confirm_request', 'ar', $vars );
mt( 'paid translation without a verified site pin remains local', count( $connector->calls ) === 0 && $r['source'] === 'english' && $r['action'] === 'handoff' );

mt_set_plan();
$connector = mt_connector( array( 'ok' => true, 'text' => 'يرجى الرد لتأكيد موعد Deep Clean في 2026-11-20.' ) );
mt_set_connector( $connector );
$r = TZSEM_AI_Multilingual::reply_configured( 'booking_confirm_request', 'ar', $vars );
$translation_debug = wp_json_encode( array(
    'result' => $r,
    'calls' => $connector->calls,
    'company_context' => $co,
    'local_company' => TZSEM_Local_Business::id(),
    'paired_site' => TZSEM_Central_Entitlements::paired_site_id(),
    'site_pin' => get_option( TZSEM_Central_Entitlements::SIGNATURE_OPTION, '' ),
    'resolved' => TZSEM_AI_Services::resolve( get_option( TZSEM_AI_Services::OPTION, null ), $co ),
) );
mt( 'consented hosted translation accepted and RTL ' . $translation_debug, $r['source'] === 'hosted' && $r['action'] === 'use' && $r['dir'] === 'rtl' );
mt( 'paid hosted translation keeps the legacy free_ai wire label with task translate ' . $translation_debug, count( $connector->calls ) === 1 && $connector->calls[0]['capability'] === 'free_ai' && $connector->calls[0]['payload']['task'] === 'translate' );
$payload = count( $connector->calls ) ? $connector->calls[0]['payload'] : array();
mt( 'payload holds only the task, approved text and language tags ' . $translation_debug, array_keys( $payload ) === array( 'task', 'text', 'from_locale', 'to_locale' ) );
mt( 'payload carries the service name and date verbatim ' . $translation_debug, strpos( $payload['text'] ?? '', 'Deep Clean' ) !== false && strpos( $payload['text'] ?? '', '2026-11-20' ) !== false );
mt( 'payload has no customer contact details', strpos( json_encode( $payload ), '@' ) === false );

// ---- Hosted output that is unsafe or mistranslated is refused ------------------------------------------------------
$bad = array(
    'drops the service name' => array( 'ok' => true, 'text' => 'يرجى الرد لتأكيد موعدكم.' ),
    'contains markup'        => array( 'ok' => true, 'text' => '<b>Deep Clean</b> 2026-11-20' ),
    'not ok'                 => array( 'ok' => false, 'reason' => 'budget_exhausted' ),
    'bad shape'              => 'plain string',
);
foreach ( $bad as $label => $response ) {
    mt_set_connector( mt_connector( $response ) );
    $r = TZSEM_AI_Multilingual::reply_configured( 'booking_confirm_request', 'ar', $vars );
    mt( 'hosted output refused: ' . $label, $r['source'] === 'english' && $r['action'] === 'handoff' );
}

// ---- Connector error codes are reported, never fatal -------------------------------------------------------------
mt_set_connector( new WP_Error( 'tzsem_hosted_ai_not_connected' ) );
$r = TZSEM_AI_Multilingual::reply_configured( 'contact_human', 'ar', $vars );
mt( 'connector error reported as reason', $r['reason'] === 'hosted_not_connected' && $r['action'] === 'handoff' );

// ---- Invalid input never reaches the connector --------------------------------------------------------------------
$probe = mt_connector( array( 'ok' => true, 'text' => 'x' ) );
mt_set_connector( $probe );
$client = new TZSEM_AI_Hosted_Gateway();
$out = $client->translate( "bad \xC3\x28 text", 'en-AU', 'ar' );
mt( 'invalid UTF-8 text refused before the connector', $out['ok'] === false && $out['reason'] === 'invalid_input' && count( $probe->calls ) === 0 );
$out = $client->translate( 'Hello', 'en-AU', '<script>' );
mt( 'invalid target tag refused before the connector', $out['ok'] === false && count( $probe->calls ) === 0 );

// ---- Leave no state behind ------------------------------------------------------------------------------------------
mt_option( TZSEM_AI_Multilingual::OPTION );
mt_locales( $co );
mt_locales( 901 );
mt_locales( 902 );
mt_option( TZSEM_Hosted_AI_Connector::CONSENT );
foreach ( $GLOBALS['mt_previous_options'] as $name => $previous ) {
    if ( ! empty( $previous['exists'] ) ) {
        update_option( $name, $previous['value'] );
    } else {
        delete_option( $name );
    }
}
remove_all_filters( TZSEM_Hosted_AI_Connector::FILTER );
if ( $inside_wp ) { wp_set_current_user( 0 ); }

echo "{$GLOBALS['mt_pass']} passed, {$GLOBALS['mt_fail']} failed\n";
exit( $GLOBALS['mt_fail'] > 0 ? 1 : 0 );
