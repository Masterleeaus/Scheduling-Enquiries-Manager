<?php
/**
 * Partial: navigation built from this plugin's registered admin pages.
 * Expects $tzsem_app (label), $tzsem_nav (array of page, label, url) and $tzsem_current (page slug).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_nav     = isset( $tzsem_nav ) && is_array( $tzsem_nav ) ? $tzsem_nav : array();
$tzsem_current = isset( $tzsem_current ) ? (string) $tzsem_current : '';
$tzsem_label   = isset( $tzsem_app['label'] ) ? (string) $tzsem_app['label'] : '';
$tzsem_domain  = isset( $tzsem_app['domain'] ) ? (string) $tzsem_app['domain'] : 'default';
if ( ! empty( $tzsem_nav ) ) :
?>
<nav class="tz-app-nav" aria-label="<?php echo esc_attr( $tzsem_label . ' ' . __( 'pages', 'titan-zero-scheduling-enquiries-manager' ) ); ?>">
	<ul>
		<?php foreach ( $tzsem_nav as $tzsem_item ) :
			$tzsem_is_here = isset( $tzsem_item['page'] ) && $tzsem_item['page'] === $tzsem_current;
			?>
			<li>
				<a href="<?php echo esc_url( (string) $tzsem_item['url'] ); ?>"<?php echo $tzsem_is_here ? ' class="is-current" aria-current="page"' : ''; ?>><?php echo esc_html( (string) $tzsem_item['label'] ); ?></a>
			</li>
		<?php endforeach; ?>
	</ul>
</nav>
<?php endif; ?>
