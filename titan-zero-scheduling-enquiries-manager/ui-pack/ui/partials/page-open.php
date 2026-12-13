<?php
/**
 * Partial: page wrapper, opening half. Prints header, navigation and an optional title and lead.
 * Expects $tzsem_app, $tzsem_nav, $tzsem_current; optional $tzsem_title and $tzsem_lead. Close with page-close.php.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_title = isset( $tzsem_title ) ? (string) $tzsem_title : '';
$tzsem_lead  = isset( $tzsem_lead ) ? (string) $tzsem_lead : '';
$tzsem_slug  = isset( $tzsem_app['slug'] ) ? sanitize_key( (string) $tzsem_app['slug'] ) : '';
?>
<div class="tz-app" data-tz-app="<?php echo esc_attr( $tzsem_slug ); ?>">
	<?php include __DIR__ . '/header.php'; ?>
	<?php include __DIR__ . '/nav.php'; ?>
	<main class="tz-app-main" id="tz-app-main">
	<?php if ( '' !== $tzsem_title ) : ?>
		<div class="tz-app-page-head">
			<h1><?php echo esc_html( $tzsem_title ); ?></h1>
			<?php if ( '' !== $tzsem_lead ) : ?>
				<p class="tz-app-lead"><?php echo esc_html( $tzsem_lead ); ?></p>
			<?php endif; ?>
		</div>
	<?php endif; ?>
