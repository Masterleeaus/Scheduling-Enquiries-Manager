<?php
/**
 * Partial: app header with the app icon and wordmark (light and dark variants).
 * Expects $tzsem_app (slug, label, logo, base, site). Read-only output, all escaped.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_app   = isset( $tzsem_app ) && is_array( $tzsem_app ) ? $tzsem_app : array();
$tzsem_label = isset( $tzsem_app['label'] ) ? (string) $tzsem_app['label'] : '';
$tzsem_logo  = isset( $tzsem_app['logo'] ) ? sanitize_key( (string) $tzsem_app['logo'] ) : '';
$tzsem_base  = isset( $tzsem_app['base'] ) ? (string) $tzsem_app['base'] : '';
$tzsem_site  = isset( $tzsem_app['site'] ) ? (string) $tzsem_app['site'] : '';
$tzsem_brand = plugin_dir_url( dirname( __DIR__, 3 ) . '/titan-zero-scheduling-enquiries-manager.php' ) . 'images/brand/branding/';
?>
<header class="tz-app-head">
	<?php if ( '' !== $tzsem_site ) : ?>
		<p class="tz-app-site"><?php echo esc_html( $tzsem_site ); ?></p>
	<?php endif; ?>
</header>
