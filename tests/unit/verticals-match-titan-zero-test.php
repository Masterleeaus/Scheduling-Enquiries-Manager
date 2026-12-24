<?php
/**
 * Standalone checks that the built-in verticals match the Titan Zero app's vertical list, that every id from the older
 * 65-vertical list still resolves, and that no pack loses its services. Not shipped in the plugin package.
 * Run: php -l and php <this file>. Exit code 0 means all checks passed.
 */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

/* ---- Minimal WordPress doubles (only what the two classes under test call) ---- */
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
    function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $text ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( $text ) ) ); }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
    function sanitize_textarea_field( $text ) { return wp_strip_all_tags( $text ); }
}
if ( ! function_exists( 'wp_kses_post' ) ) {
    function wp_kses_post( $text ) { return (string) $text; }
}
if ( ! function_exists( 'absint' ) ) {
    function absint( $n ) { return abs( (int) $n ); }
}
if ( ! function_exists( 'plugin_dir_path' ) ) {
    function plugin_dir_path( $file ) { return rtrim( dirname( $file ), '/' ) . '/'; }
}
if ( ! class_exists( 'TZSEM_Scoped_Store' ) ) {
    /** In-memory company-scoped store: get() and update() as the real store, one company. */
    final class TZSEM_Scoped_Store {
        public static $data = array();
        public static function get( $key, $default = null, $company_id = null ) {
            return array_key_exists( $key, self::$data ) ? self::$data[ $key ] : $default;
        }
        public static function update( $key, $value ) {
            if ( array_key_exists( $key, self::$data ) && self::$data[ $key ] === $value ) { return false; }
            self::$data[ $key ] = $value;
            return true;
        }
    }
}

$tzsem_plugin = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager';
require_once $tzsem_plugin . '/includes/class-tzsem-vertical-registry.php';
require_once $tzsem_plugin . '/includes/class-tzsem-builtin-verticals.php';

$GLOBALS['tzsem_vm_pass'] = 0;
$GLOBALS['tzsem_vm_fail'] = 0;
function tzsem_vm_check( $label, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['tzsem_vm_pass']++; echo "PASS: $label\n"; return; }
    $GLOBALS['tzsem_vm_fail']++;
    echo "FAIL: $label" . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

/*
 * Dated copy of the Titan Zero vertical list, copied 2026-12-23.
 * Source: Masterleeaus/Titan-Zero, client/src/pages/CleaningTools.tsx lines 19 to 41 (export const cleaningServices),
 * commit b186f3dc44d495377844848176a6af0416a87fe4. Slug => name, in the app's order.
 * When Titan Zero changes its list, update this copy, data/verticals/ and the registry "source" together.
 */
const TZSEM_VM_TZ_COMMIT = 'b186f3dc44d495377844848176a6af0416a87fe4';
$tzsem_tz = array(
    'residential'                => 'Residential cleaning',
    'commercial-office'          => 'Commercial and office cleaning',
    'bond-end-of-lease'          => 'Bond and end-of-lease cleaning',
    'post-construction'          => 'Post-construction cleaning',
    'construction-site-clean-up' => 'Construction-site clean-up',
    'strata-common-areas'        => 'Strata and common-area cleaning',
    'hard-floor-care'            => 'Hard-floor care',
    'carpet-upholstery'          => 'Carpet and upholstery cleaning',
    'window-cleaning'            => 'Window cleaning',
    'pressure-cleaning'          => 'Pressure cleaning',
    'roof-soft-washing'          => 'Roof soft washing',
    'solar-panel-cleaning'       => 'Solar-panel cleaning',
    'healthcare-ndis-cleaning'   => 'Healthcare cleaning, including NDIS homes',
    'medical-equipment-external' => 'Medical-equipment cleaning (external surfaces)',
    'short-stay-turnover'        => 'Short-stay turnover cleaning',
    'car-detailing'              => 'Car detailing',
    'appliance-cleaning'         => 'Appliance cleaning (external and accessible parts)',
    'stone-terrazzo-care'        => 'Stone and terrazzo care and restoration',
    'garden-maintenance'         => 'Garden maintenance and clean-ups',
    'real-estate-portfolio'      => 'Real-estate portfolio management',
    'pool-spa-servicing'         => 'Pool and spa servicing',
    'pond-water-feature'         => 'Pond and water-feature maintenance',
    'aquarium-maintenance'       => 'Aquarium maintenance',
);

/* The older 65-vertical list (main 776e391): id => number of service types its pack had. */
$tzsem_old = array(
    'accounting' => 18, 'appliance' => 14, 'barbershop' => 14, 'cardetailing' => 14, 'catering' => 16, 'celebrant' => 14,
    'childcare' => 16, 'cleaning' => 16, 'coaching' => 18, 'concrete' => 14, 'dancemusic' => 20, 'dental' => 16,
    'drivinginstructor' => 16, 'electrical' => 20, 'eventplanner' => 16, 'fencing' => 14, 'flooring' => 16, 'florist' => 16,
    'funeral' => 15, 'garagedoors' => 17, 'hairsalon' => 17, 'handyman' => 22, 'homecare' => 15, 'hvac' => 18,
    'interiordesign' => 16, 'itsupport' => 17, 'junkremoval' => 15, 'landscaping' => 20, 'legal' => 15, 'locksmith' => 20,
    'makeupartist' => 17, 'marketing' => 13, 'massagespa' => 16, 'mobilenails' => 14, 'mortgagebroker' => 16, 'moving' => 14,
    'nailsbeauty' => 18, 'optometry' => 14, 'painting' => 15, 'personaltraining' => 18, 'pestcontrol' => 19, 'petcare' => 13,
    'petgrooming' => 16, 'photography' => 17, 'physiotherapy' => 19, 'plastering' => 15, 'plumbing' => 17, 'podiatry' => 15,
    'poolcleaning' => 20, 'pressurewashing' => 17, 'realestate' => 18, 'roofing' => 21, 'security' => 15,
    'seniortransport' => 15, 'solar' => 15, 'speechot' => 17, 'tattoo' => 15, 'tiling' => 14, 'travelagent' => 15,
    'treeservices' => 15, 'tutoring' => 15, 'veterinary' => 16, 'virtualassistant' => 16, 'webdesign' => 15, 'yogapilates' => 18,
);
$tzsem_renamed = array(
    'cleaning'        => 'residential',
    'cardetailing'    => 'car-detailing',
    'poolcleaning'    => 'pool-spa-servicing',
    'pressurewashing' => 'pressure-cleaning',
    'landscaping'     => 'garden-maintenance',
);

$B = 'TZSEM_Builtin_Verticals';
$R = 'TZSEM_Vertical_Registry';

/* ---- 1. The offered list equals the Titan Zero list ---- */
$tzsem_registry = $B::registry();
tzsem_vm_check( 'registry loads', array() !== $tzsem_registry && $B::available() );
tzsem_vm_check( 'registry names the Titan Zero source file and commit',
    'client/src/pages/CleaningTools.tsx' === ( $tzsem_registry['source']['file'] ?? '' ) && TZSEM_VM_TZ_COMMIT === ( $tzsem_registry['source']['commit'] ?? '' ) );
$tzsem_expected_ids = array_keys( $tzsem_tz );
$tzsem_sorted       = $tzsem_expected_ids;
sort( $tzsem_sorted, SORT_STRING );
tzsem_vm_check( 'offered ids equal the Titan Zero ids (23)', $tzsem_sorted === $B::ids() && 23 === count( $B::ids() ), implode( ',', $B::ids() ) );
tzsem_vm_check( 'registry vertical_count is 23', 23 === (int) ( $tzsem_registry['vertical_count'] ?? 0 ) );
$tzsem_by_cat  = $B::ids_by_category();
$tzsem_ordered = array();
foreach ( $tzsem_by_cat as $tzsem_list ) { $tzsem_ordered = array_merge( $tzsem_ordered, $tzsem_list ); }
tzsem_vm_check( 'picker order is the Titan Zero order', $tzsem_expected_ids === $tzsem_ordered, implode( ',', $tzsem_ordered ) );
$tzsem_names_ok = true;
foreach ( $tzsem_tz as $tzsem_id => $tzsem_name ) {
    $tzsem_pack = $B::pack( $tzsem_id );
    if ( ! $tzsem_pack || $tzsem_name !== $tzsem_pack['name'] || $tzsem_id !== $tzsem_pack['id'] || ! empty( $tzsem_pack['legacy'] ) ) {
        $tzsem_names_ok = false;
        echo "  mismatch: $tzsem_id\n";
    }
}
tzsem_vm_check( 'every offered pack loads with the Titan Zero label', $tzsem_names_ok );
$tzsem_ui = $R::builtin_list_for_ui();
$tzsem_ui_ids = array();
foreach ( $tzsem_ui as $tzsem_items ) { foreach ( $tzsem_items as $tzsem_item ) { $tzsem_ui_ids[] = $tzsem_item['id']; } }
tzsem_vm_check( 'setup wizard lists only the 23 Titan Zero verticals', $tzsem_expected_ids === $tzsem_ui_ids );

/* ---- 2. Every older id resolves; nothing is lost ---- */
tzsem_vm_check( 'aliases are exactly the five renamed ids', $tzsem_renamed === $B::aliases(), json_encode( $B::aliases() ) );
$tzsem_unresolved = array();
$tzsem_lost       = array();
foreach ( $tzsem_old as $tzsem_id => $tzsem_count ) {
    $tzsem_to = $B::resolve( $tzsem_id );
    if ( '' === $tzsem_to ) { $tzsem_unresolved[] = $tzsem_id; continue; }
    if ( isset( $tzsem_renamed[ $tzsem_id ] ) && $tzsem_renamed[ $tzsem_id ] !== $tzsem_to ) { $tzsem_unresolved[] = $tzsem_id . '->' . $tzsem_to; }
    if ( ! isset( $tzsem_renamed[ $tzsem_id ] ) && $tzsem_id !== $tzsem_to ) { $tzsem_unresolved[] = $tzsem_id . '->' . $tzsem_to; }
    if ( ! $B::is_legacy( $tzsem_id ) ) { $tzsem_unresolved[] = $tzsem_id . ' not legacy'; }
    // The pack under the old id and the pack it resolves to both keep every service type the old pack had.
    foreach ( array( $tzsem_id, $tzsem_to ) as $tzsem_look ) {
        $tzsem_pack = $B::pack( $tzsem_look );
        if ( ! $tzsem_pack || count( $tzsem_pack['service_types'] ) < $tzsem_count ) { $tzsem_lost[] = $tzsem_look; }
    }
    $tzsem_old_pack = $B::pack( $tzsem_id );
    if ( $tzsem_old_pack && ( $tzsem_id !== $tzsem_old_pack['id'] || empty( $tzsem_old_pack['legacy'] ) ) ) { $tzsem_unresolved[] = $tzsem_id . ' pack id'; }
}
tzsem_vm_check( 'every one of the 65 older ids resolves (5 renamed, 60 kept as legacy)', array() === $tzsem_unresolved && 65 === count( $tzsem_old ), implode( ',', $tzsem_unresolved ) );
tzsem_vm_check( 'no pack loses its service types', array() === $tzsem_lost, implode( ',', array_unique( $tzsem_lost ) ) );
tzsem_vm_check( '60 removed ids stay readable as legacy packs', 60 === count( $B::legacy_ids() ) && ! array_intersect( $B::legacy_ids(), $B::ids() ) );
foreach ( $tzsem_renamed as $tzsem_from => $tzsem_to ) {
    $tzsem_a = $B::pack( $tzsem_from );
    $tzsem_b = $B::pack( $tzsem_to );
    tzsem_vm_check( "renamed $tzsem_from keeps the same services and answers as $tzsem_to",
        $tzsem_a && $tzsem_b && $tzsem_a['service_types'] === $tzsem_b['service_types'] && $tzsem_a['kb'] === $tzsem_b['kb'] && $tzsem_to === ( $tzsem_a['alias_of'] ?? '' ) );
}
tzsem_vm_check( 'an unknown id resolves to nothing and never fatals', '' === $B::resolve( 'not-a-vertical' ) && null === $B::pack( 'not-a-vertical' ) && '' === $B::resolve( array( 'x' ) ) );

/* ---- 3. New packs: editable defaults, no prices ---- */
$tzsem_new_ok = true;
foreach ( $tzsem_expected_ids as $tzsem_id ) {
    if ( in_array( $tzsem_id, $tzsem_renamed, true ) ) { continue; }
    $tzsem_pack = $B::pack( $tzsem_id );
    if ( ! $tzsem_pack || count( $tzsem_pack['service_types'] ) < 3 || array() !== $tzsem_pack['catalog'] || count( $tzsem_pack['kb'] ) < 1 || '' === $tzsem_pack['extra_prompt'] ) {
        $tzsem_new_ok = false;
        echo "  new pack problem: $tzsem_id\n";
    }
}
tzsem_vm_check( '18 new packs have service names, answers and no price list', $tzsem_new_ok );

/* ---- 4. Saved settings from the older list keep working ---- */
TZSEM_Scoped_Store::$data = array(
    $R::LOCAL_OPTION => array( 'primary' => 'cleaning', 'trades' => array( 'cleaning', 'dental', 'cardetailing', 'bogus' ) ),
);
$tzsem_before = TZSEM_Scoped_Store::$data;
$tzsem_sel    = $R::selection();
tzsem_vm_check( 'a saved renamed primary reads as its new id', 'ok' === $tzsem_sel['status'] && 'residential' === $tzsem_sel['primary'], json_encode( $tzsem_sel ) );
tzsem_vm_check( 'saved trades resolve: renamed to new, removed kept, unknown dropped as before',
    array( 'residential', 'dental', 'car-detailing' ) === $tzsem_sel['trades'], json_encode( $tzsem_sel['trades'] ) );
tzsem_vm_check( 'reading the selection does not change what is stored', $tzsem_before === TZSEM_Scoped_Store::$data );
tzsem_vm_check( 'saving an older id stores the new id', true === $R::save_local_selection( array( 'primary' => 'poolcleaning', 'trades' => array( 'landscaping', 'dental' ) ) )
    && array( 'primary' => 'pool-spa-servicing', 'trades' => array( 'pool-spa-servicing', 'garden-maintenance', 'dental' ) ) === TZSEM_Scoped_Store::$data[ $R::LOCAL_OPTION ],
    json_encode( TZSEM_Scoped_Store::$data[ $R::LOCAL_OPTION ] ) );
tzsem_vm_check( 'choosing an older id records the new id', true === $R::choose_primary( 'landscaping' )
    && 'garden-maintenance' === TZSEM_Scoped_Store::$data[ $R::LOCAL_OPTION ]['primary'] );
tzsem_vm_check( 'a removed id can still be saved by a site that uses it', true === $R::save_local_selection( array( 'primary' => 'dental', 'trades' => array() ) )
    && 'dental' === $R::selection()['primary'] );
tzsem_vm_check( 'an unknown id is refused, not fatal', 'tz_vertical_unknown' === $R::save_local_selection( array( 'primary' => 'not-a-vertical' ) ) );
tzsem_vm_check( 'removed id urgency signals still load', is_array( $R::urgency_signals( array( 'dental' ) )['emergency'] ) && array() !== $R::staff_skills( array( 'dental' ) ) );

/* ---- 5. Callers resolve saved ids (source checks; these files need WordPress to run) ---- */
$tzsem_onboarding = (string) file_get_contents( $tzsem_plugin . '/addons/core/onboarding.addon.php' );
$tzsem_packs_src  = (string) file_get_contents( $tzsem_plugin . '/addons/core/vertical-packs.addon.php' );
tzsem_vm_check( 'onboarding draft reads older ids through TZSEM_Builtin_Verticals::resolve()', false !== strpos( $tzsem_onboarding, 'TZSEM_Builtin_Verticals::resolve( $id )' ) );
tzsem_vm_check( 'onboarding does not offer a renamed id twice', false !== strpos( $tzsem_onboarding, "! empty( \$p['alias_of'] )" ) );
tzsem_vm_check( 'packs page keeps installed, edited or selected older packs', false !== strpos( $tzsem_packs_src, 'self::saved_pack_ids()' ) && false !== strpos( $tzsem_packs_src, 'TZSEM_Builtin_Verticals::is_legacy( $tzsem_saved_id )' ) );
tzsem_vm_check( 'edits saved under a renamed id still apply to the new id when ownership is unambiguous',
    false !== strpos( $tzsem_packs_src, 'TZSEM_Builtin_Verticals::aliases()' )
    && false !== strpos( $tzsem_packs_src, 'array_keys( $aliases, $canonical, true )' )
    && false !== strpos( $tzsem_packs_src, 'foreach ( self::equivalents( $id ) as $alias )' )
    && false !== strpos( $tzsem_packs_src, 'self::equivalent_edits_conflict( $id, $all )' )
    && false !== strpos( $tzsem_packs_src, 'self::equivalent_edits_conflict( $id, self::edits() )' ) );
tzsem_vm_check( 'uploads cannot reuse a renamed or removed built-in id', false !== strpos( $tzsem_packs_src, 'in_array( $tzsem_data[\'id\'], self::reserved_ids(), true )' ) );
tzsem_vm_check( 'option names are unchanged', 'tz_sem_vertical_selection' === $R::LOCAL_OPTION && false !== strpos( $tzsem_packs_src, "const STATE_OPTION = 'tz_sem_installed_packs';" ) );

$tzsem_total = $GLOBALS['tzsem_vm_pass'] + $GLOBALS['tzsem_vm_fail'];
echo "verticals-match-titan-zero: {$GLOBALS['tzsem_vm_pass']}/$tzsem_total passed\n";
exit( $GLOBALS['tzsem_vm_fail'] > 0 ? 1 : 0 );
