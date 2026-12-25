<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, cp-addons.inc.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */



if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
require_once __DIR__ . '/includes/class-tzsem-request-scalar.php';

if ( !is_admin() )
{
    echo esc_html__( 'Direct access not allowed.', 'titan-zero-scheduling-enquiries-manager' );
    exit;
}

if ( ! is_user_logged_in() || ! current_user_can( 'tz_sem_access' ) ) {
    wp_die( esc_html__( 'You cannot manage Scheduling & Enquiries Manager add-ons.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
}

global $wpdb, $tzsem_addons_active_list, $tzsem_addons_objs_list;

$tzsem_message = TZSEM_Addon_Loader::selection_saved() ? __( 'Add-on settings updated.', 'titan-zero-scheduling-enquiries-manager' ) : '';

$tzsem_nonce = wp_create_nonce( 'tz_sem_actions_list' );

// Add-on page script: the save button, and the one reload after a save.
wp_enqueue_script( 'tzsem-adminb-addons', plugins_url( 'js/inline/adminb-addons.js', __FILE__ ), array(), '2.0.1', true );
wp_localize_script( 'tzsem-adminb-addons', 'tzsemAdminBAddons', array(
	'page'     => $this->menu_parameter,
	'nonce'    => $tzsem_nonce,
) );

// Only bookable and telephone add-ons are configurable in Scheduling & Enquiries Manager.
// Restore the full bundled inventory as a read-only compatibility catalogue.
// Only audited booking/call modules are switchable; never silently enable legacy modules.
$tzsem_compatibility_inventory = array();
foreach ( TZSEM_Addon_Loader::manifest() as $tzsem_local_file => $tzsem_local_entry ) {
    if ( 'compatibility' === $tzsem_local_entry['policy'] ) {
        $tzsem_compatibility_inventory[] = array( 'name' => basename( $tzsem_local_file, '.addon.php' ), 'domain' => $tzsem_local_entry['domain'] );
    }
}
$tzsem_scheduling_domains = TZSEM_Addon_Loader::domain_ids();
$tzsem_catalog_active = TZSEM_Scoped_Store::get( 'tz_sem_addons_active_list', array() );
// Sort every add-on into one of the page's sections.
// The plugin lists only the add-ons it ships.
$tzsem_included = array();  // switches listed under "Included features"
$tzsem_cards    = array();  // optional add-ons shown as cards
foreach ( (array) $tzsem_addons_objs_list as $tzsem_local_id => $tzsem_obj )
{
	if ( ! isset( $tzsem_scheduling_domains[ $tzsem_local_id ] ) || ! TZSEM_Addon_Loader::selection_allowed( $tzsem_local_id, $tzsem_catalog_active ) ) { continue; }
	$tzsem_cat = (string) $tzsem_obj->category;
	if ( 'Add-ons included in this plugin version' === trim( $tzsem_cat ) )
		$tzsem_included[ $tzsem_local_id ] = $tzsem_obj;
	else
		$tzsem_cards[ $tzsem_local_id ] = $tzsem_obj;
}
$tzsem_by_name = function ( $a, $b ) { return strcasecmp( $a->get_addon_name(), $b->get_addon_name() ); };
uasort( $tzsem_included, $tzsem_by_name );
uasort( $tzsem_cards, $tzsem_by_name );

$tzsem_available = 0;
foreach ( $tzsem_cards as $tzsem_local_id => $tzsem_obj )
	if ( ! $tzsem_obj->addon_is_active() ) $tzsem_available++;

$tzsem_wizard_active = isset( $tzsem_addons_objs_list['tzsemad-Onboarding'] ) && $tzsem_addons_objs_list['tzsemad-Onboarding']->addon_is_active();

?>




<form id="tzsem-addons-save-form" method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . 'tz_sem_addons' ) ); ?>" hidden>
    <input type="hidden" name="tzsem_action" value="save_addons" />
    <input type="hidden" name="anonce" value="<?php echo esc_attr( $tzsem_nonce ); ?>" />
</form>
<div class="tzsemad-ad-page" id="top">

	<div class="tzsemad-ad-head">
		<div>
				<h1><?php echo wp_kses( TZSEM_UI_Graphics::brand_html( 'addons' ), TZSEM_UI_Graphics::allowed_html() ); ?><?php esc_html_e( 'Add-ons', 'titan-zero-scheduling-enquiries-manager' ); ?></h1>
			<p class="tzsemad-ad-sub"><?php esc_html_e( 'Manage Scheduling & Enquiries Manager booking and communication features. Your existing selections are kept.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
		</div>
		<div class="tzsemad-ad-actions">
			<a class="tzsemad-ad-back" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $this->menu_parameter ) ); ?>">&larr; <?php esc_html_e( 'Back to dashboard', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
			<button type="button" class="button button-primary tzsemad-btn-primary" data-tzsem-action="save-addons"><?php esc_html_e( 'Save add-on changes', 'titan-zero-scheduling-enquiries-manager' ); ?></button>
		</div>
	</div>

	<?php if ( $tzsem_message ) : ?>
	<div id="setting-error-settings_updated" class="updated notice" style="margin:0 0 16px 0;"><p><?php echo esc_html( $tzsem_message ); ?></p></div>
	<?php endif; ?>

    <section class="tzsemad-ad-card" aria-label="<?php echo esc_attr__( 'Bundled module inventory', 'titan-zero-scheduling-enquiries-manager' ); ?>">
        <h2><?php esc_html_e( 'Bundled module inventory', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
        <?php /* translators: 1: number of bundled module files, 2: number of registered add-on identifiers. */ ?>
        <p><?php echo esc_html( sprintf( __( '%1$d bundled module files; %2$d registered add-on identifiers.', 'titan-zero-scheduling-enquiries-manager' ), count( TZSEM_Addon_Loader::manifest() ), count( $tzsem_scheduling_domains ) ) ); ?></p>
        <?php if ( ! empty( $tzsem_compatibility_inventory ) ) : ?>
        <details><summary><?php esc_html_e( 'View preserved compatibility modules', 'titan-zero-scheduling-enquiries-manager' ); ?></summary>
            <ul><?php foreach ( $tzsem_compatibility_inventory as $tzsem_local_entry ) : ?><li><?php echo esc_html( ucwords( str_replace( '-', ' ', $tzsem_local_entry['name'] ) ) ); ?> — <?php echo esc_html( $tzsem_local_entry['domain'] ); ?></li><?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
    </section>
	<!-- Optional add-ons -->
	<section class="tzsemad-ad-card" aria-labelledby="tzsemad-ad-optional">
		<div class="tzsemad-ad-sechead">
			<div>
				<h2 id="tzsemad-ad-optional"><?php esc_html_e( 'Booking and communication add-ons', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
				<p><?php esc_html_e( 'Choose optional booking and communication features. Existing missed-call integrations are legacy, not part of Titan Zero hosted services; new activation is not offered.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
			</div>
			<span class="tzsemad-pill"><?php echo esc_html( $tzsem_available . ' ' . __( 'available', 'titan-zero-scheduling-enquiries-manager' ) ); ?></span>
		</div>

		<?php if ( empty( $tzsem_cards ) ) : ?>
		<p class="tzsemad-ad-subnote"><?php esc_html_e( 'No optional add-ons are included in this version.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
		<?php else : ?>
		<div class="tzsemad-ad-grid">
		<?php foreach ( $tzsem_cards as $tzsem_local_id => $tzsem_obj ) :
			$tzsem_on      = (bool) $tzsem_obj->addon_is_active();
			$tzsem_badges  = isset( $tzsem_obj->badges ) && is_array( $tzsem_obj->badges ) ? $tzsem_obj->badges : array();
			$tzsem_is_wiz  = ( 'tzsemad-Onboarding' === $tzsem_local_id );
			$tzsem_help    = (string) $tzsem_obj->help;
			$tzsem_anchor  = '#tzsemad-addon-' . sanitize_html_class( $tzsem_local_id );
				// Connection state: an add-on that is on but has no adapter needs attention; otherwise on is connected and off is disconnected.
				$tzsem_attention = $tzsem_on && method_exists( $tzsem_obj, 'has_adapter' ) && ! $tzsem_obj->has_adapter();
				$tzsem_state_src = plugins_url( 'images/ui-graphics/06-Integrations/Connection-States/' . ( $tzsem_attention ? 'attention' : ( $tzsem_on ? 'connected' : 'disconnected' ) ) . '.svg', __FILE__ );
		?>
			<div class="tzsemad-ad-tile<?php echo $tzsem_on ? '' : ' tzsemad-is-off'; ?>">
				<div class="tzsemad-ad-tile-top">
					<h3><?php echo esc_html( $tzsem_obj->get_addon_name() ); ?></h3>
					<label class="tzsemad-switch" title="<?php echo esc_attr__( 'Turn on or off', 'titan-zero-scheduling-enquiries-manager' ); ?>">
						<input type="checkbox" id="<?php echo esc_attr( $tzsem_local_id ); ?>" name="tz_sem_addons" value="<?php echo esc_attr( $tzsem_local_id ); ?>" aria-label="<?php echo esc_attr( $tzsem_obj->get_addon_name() ); ?>" <?php checked( $tzsem_on ); ?>>
						<span class="tzsemad-slider"></span>
					</label>
				</div>
				<div class="tzsemad-ad-badges">
						<img class="tzsemad-state-icon" src="<?php echo esc_url( $tzsem_state_src ); ?>" alt="" width="18" height="18" loading="lazy" decoding="async" />
						<?php if ( $tzsem_attention ) : ?><span class="tzsemad-pill tzsemad-pill-off"><?php esc_html_e( 'Needs attention', 'titan-zero-scheduling-enquiries-manager' ); ?></span><?php endif; ?>
					<?php foreach ( $tzsem_badges as $tzsem_badge ) : ?>
					<span class="tzsemad-ad-badge"><?php echo esc_html( $tzsem_badge ); ?></span>
					<?php endforeach; ?>
					<span class="tzsemad-pill <?php echo $tzsem_on ? 'tzsemad-pill-on' : 'tzsemad-pill-off'; ?>"><?php echo $tzsem_on ? esc_html__( 'On', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'Off', 'titan-zero-scheduling-enquiries-manager' ); ?></span>
				</div>
				<p><?php echo esc_html( $tzsem_obj->get_addon_description() ); ?></p>
				<div class="tzsemad-ad-tile-foot">
					<?php if ( $tzsem_on ) : ?>
						<a class="button" href="<?php echo esc_url( $tzsem_anchor ); ?>"><?php esc_html_e( 'Configure', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
					<?php elseif ( '' !== $tzsem_help ) : ?>
						<a class="button" target="_blank" rel="noopener" href="<?php echo esc_url( $tzsem_help ); ?>"><?php esc_html_e( 'View details', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
					<?php else : ?>
						<a class="button" href="<?php echo esc_url( $tzsem_anchor ); ?>"><?php esc_html_e( 'View details', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
					<?php endif; ?>
				</div>
			</div>
		<?php endforeach; ?>
		</div>
		<?php endif; ?>
	</section>

	<!-- Included features -->
	<section class="tzsemad-ad-card" aria-labelledby="tzsemad-ad-included">
		<div class="tzsemad-ad-sechead">
			<div>
				<h2 id="tzsemad-ad-included"><?php esc_html_e( 'Included features', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
				<p><?php esc_html_e( 'Turn optional behaviour on or off. Read what each switch changes before you enable it.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
			</div>
		</div>
		<?php foreach ( $tzsem_included as $tzsem_local_id => $tzsem_obj ) :
			$tzsem_on = (bool) $tzsem_obj->addon_is_active();
		?>
		<div class="tzsemad-ad-row">
			<div>
				<h3><?php echo esc_html( $tzsem_obj->get_addon_name() ); ?></h3>
				<p><?php echo esc_html( $tzsem_obj->get_addon_description() ); ?></p>
			</div>
			<div class="tzsemad-ad-row-side">
				<span class="tzsemad-pill <?php echo $tzsem_on ? 'tzsemad-pill-on' : 'tzsemad-pill-off'; ?>"><?php echo $tzsem_on ? esc_html__( 'On', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'Off', 'titan-zero-scheduling-enquiries-manager' ); ?></span>
				<label class="tzsemad-switch" title="<?php echo esc_attr__( 'Turn on or off', 'titan-zero-scheduling-enquiries-manager' ); ?>">
					<input type="checkbox" id="<?php echo esc_attr( $tzsem_local_id ); ?>" name="tz_sem_addons" value="<?php echo esc_attr( $tzsem_local_id ); ?>" aria-label="<?php echo esc_attr( $tzsem_obj->get_addon_name() ); ?>" <?php checked( $tzsem_on ); ?>>
					<span class="tzsemad-slider"></span>
				</label>
			</div>
		</div>
		<?php endforeach; ?>
	</section>


	<!-- Add-on settings -->
	<section class="tzsemad-ad-card" aria-labelledby="tzsemad-ad-settings">
		<h2 id="tzsemad-ad-settings" style="margin:0 0 6px;font-size:18px;"><?php esc_html_e( 'Add-on settings', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
		<p class="tzsemad-ad-subnote"><?php esc_html_e( 'Open an add-on to change its settings. Turn an add-on on first to see its settings.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
		<?php foreach ( (array) $tzsem_addons_objs_list as $tzsem_local_id => $tzsem_settings_obj ) :
            if ( ! isset( $tzsem_scheduling_domains[ $tzsem_local_id ] ) || ! TZSEM_Addon_Loader::selection_allowed( $tzsem_local_id, $tzsem_catalog_active ) ) { continue; } ?>
		<details class="tzsemad-addon-details" id="tzsemad-addon-<?php echo esc_attr( sanitize_html_class( $tzsem_local_id ) ); ?>">
			<summary><?php echo esc_html( $tzsem_settings_obj->get_addon_name() ); ?> <span style="color:#a4acba;font-weight:normal;">&mdash; <?php echo $tzsem_settings_obj->addon_is_active() ? esc_html__( 'on', 'titan-zero-scheduling-enquiries-manager' ) : esc_html__( 'off', 'titan-zero-scheduling-enquiries-manager' ); ?></span></summary>
			<div style="margin-top:10px;">
			<?php if ( $tzsem_settings_obj->addon_is_active() ) {
				$tzsem_settings_html = $tzsem_settings_obj->get_addon_settings();
				if ( is_string( $tzsem_settings_html ) ) { echo wp_kses( $tzsem_settings_html, $this->admin_markup_allowed() ); }
			} else { ?>
				<p><?php esc_html_e( 'Turn this add-on on to change its settings.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>
			<?php } ?>
			</div>
		</details>
		<?php endforeach; ?>
	</section>

	<section class="tzsemad-ad-card" aria-labelledby="tzsemad-ad-concept">
		<h2 id="tzsemad-ad-concept"><?php esc_html_e( 'Concept preview', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
		<div class="tzsemad-concept-grid">
			<figure><img src="<?php echo esc_url( plugins_url( 'images/ui-graphics/08-Mobile-PWA/Concept-App-Icons/light-concept.svg', __FILE__ ) ); ?>" alt="<?php echo esc_attr__( 'Concept app icon, light version', 'titan-zero-scheduling-enquiries-manager' ); ?>" width="160" height="160" loading="lazy" decoding="async" /></figure>
			<figure><img src="<?php echo esc_url( plugins_url( 'images/ui-graphics/08-Mobile-PWA/Concept-App-Icons/dark-concept.svg', __FILE__ ) ); ?>" alt="<?php echo esc_attr__( 'Concept app icon, dark version', 'titan-zero-scheduling-enquiries-manager' ); ?>" width="160" height="160" loading="lazy" decoding="async" /></figure>
			<figure><img src="<?php echo esc_url( plugins_url( 'images/ui-graphics/08-Mobile-PWA/light-splash.png', __FILE__ ) ); ?>" alt="<?php echo esc_attr__( 'Concept splash screen, light version', 'titan-zero-scheduling-enquiries-manager' ); ?>" width="117" height="253" loading="lazy" decoding="async" /></figure>
			<figure><img src="<?php echo esc_url( plugins_url( 'images/ui-graphics/08-Mobile-PWA/dark-splash.png', __FILE__ ) ); ?>" alt="<?php echo esc_attr__( 'Concept splash screen, dark version', 'titan-zero-scheduling-enquiries-manager' ); ?>" width="117" height="253" loading="lazy" decoding="async" /></figure>
			<figure><img src="<?php echo esc_url( plugins_url( 'images/ui-graphics/08-Mobile-PWA/mobile-workspace-concept.png', __FILE__ ) ); ?>" alt="<?php echo esc_attr__( 'Concept mobile workspace with Search, Bookings, Customers, Messages and Services', 'titan-zero-scheduling-enquiries-manager' ); ?>" width="240" height="450" loading="lazy" decoding="async" /></figure>
		</div>
	</section>

	<p class="tzsemad-ad-foot"><?php esc_html_e( 'Local add-ons do not require a subscription. Separately configured third-party integrations need their own service; only already enabled legacy missed-call integrations remain manageable.', 'titan-zero-scheduling-enquiries-manager' ); ?></p>

	<div class="tzsemad-ad-actions">
		<button type="button" class="button button-primary tzsemad-btn-primary" data-tzsem-action="save-addons"><?php esc_html_e( 'Save add-on changes', 'titan-zero-scheduling-enquiries-manager' ); ?></button>
		<a href="#top"><?php esc_html_e( 'Back to top', 'titan-zero-scheduling-enquiries-manager' ); ?></a>
	</div>

</div>
