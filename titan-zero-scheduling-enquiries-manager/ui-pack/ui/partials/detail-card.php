<?php
/**
 * Partial: read-only summary of one record, shown above the existing editor.
 * Expects $tzsem_detail = array('title', 'rows' => [array(label, value)], 'back' => array('url', 'label')).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_domain = isset( $tzsem_app['domain'] ) ? (string) $tzsem_app['domain'] : 'default';
$tzsem_detail = isset( $tzsem_detail ) && is_array( $tzsem_detail ) ? $tzsem_detail : array();
$tzsem_local_rows   = isset( $tzsem_detail['rows'] ) && is_array( $tzsem_detail['rows'] ) ? $tzsem_detail['rows'] : array();
$tzsem_back   = isset( $tzsem_detail['back'] ) && is_array( $tzsem_detail['back'] ) ? $tzsem_detail['back'] : array();
?>
<section class="tz-app-card tz-app-detail" aria-labelledby="tz-app-detail-title">
	<div class="tz-app-card-head">
		<h2 id="tz-app-detail-title"><?php echo esc_html( isset( $tzsem_detail['title'] ) ? (string) $tzsem_detail['title'] : '' ); ?></h2>
		<?php if ( ! empty( $tzsem_back['url'] ) ) : ?>
			<a class="button button-secondary" href="<?php echo esc_url( (string) $tzsem_back['url'] ); ?>">&larr; <?php echo esc_html( isset( $tzsem_back['label'] ) ? (string) $tzsem_back['label'] : __( 'Back', 'titan-zero-scheduling-enquiries-manager' ) ); ?></a>
		<?php endif; ?>
	</div>
	<dl>
		<?php foreach ( $tzsem_local_rows as $tzsem_pair ) : ?>
			<div class="tz-app-dl-row">
				<dt><?php echo esc_html( (string) ( $tzsem_pair[0] ?? '' ) ); ?></dt>
				<dd><?php echo esc_html( (string) ( $tzsem_pair[1] ?? '' ) ); ?></dd>
			</div>
		<?php endforeach; ?>
	</dl>
</section>
