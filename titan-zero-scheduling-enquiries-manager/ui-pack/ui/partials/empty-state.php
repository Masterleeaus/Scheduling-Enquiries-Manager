<?php
/** Partial: honest empty or unavailable state. Expects $tzsem_empty_title and $tzsem_empty_text. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
?>
<div class="tz-app-empty" role="status">
	<?php if ( ! empty( $tzsem_empty_title ) ) : ?>
		<strong><?php echo esc_html( (string) $tzsem_empty_title ); ?></strong>
	<?php endif; ?>
	<span><?php echo esc_html( isset( $tzsem_empty_text ) ? (string) $tzsem_empty_text : '' ); ?></span>
</div>
