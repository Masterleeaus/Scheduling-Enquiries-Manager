<?php
/**
 * Partial: dashboard. Counts as tiles, then recent items as tables. Read-only.
 * Expects $tzsem_app (label, domain) and $tzsem_dash = array('stats' => [...], 'tables' => [...]).
 * A stat with value null is shown as unavailable, never as zero.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_domain = isset( $tzsem_app['domain'] ) ? (string) $tzsem_app['domain'] : 'default';
$tzsem_dash   = isset( $tzsem_dash ) && is_array( $tzsem_dash ) ? $tzsem_dash : array();
$tzsem_stats  = isset( $tzsem_dash['stats'] ) && is_array( $tzsem_dash['stats'] ) ? $tzsem_dash['stats'] : array();
$tzsem_tables = isset( $tzsem_dash['tables'] ) && is_array( $tzsem_dash['tables'] ) ? $tzsem_dash['tables'] : array();
$tzsem_tone_ok = array( 'ink', 'info', 'ok', 'warn', 'bad', 'neutral', 'accent' );
?>
<section class="tz-app-dash" aria-labelledby="tz-app-dash-title">
	<h2 id="tz-app-dash-title"><?php esc_html_e( 'Overview', 'titan-zero-scheduling-enquiries-manager' ); ?></h2>
	<?php if ( empty( $tzsem_stats ) && empty( $tzsem_tables ) ) :
		$tzsem_empty_title = __( 'Figures unavailable', 'titan-zero-scheduling-enquiries-manager' );
		$tzsem_empty_text  = __( 'This dashboard could not read its data. Check that the plugin is active and its database tables are in place.', 'titan-zero-scheduling-enquiries-manager' );
		include __DIR__ . '/empty-state.php';
	endif; ?>
	<?php if ( ! empty( $tzsem_stats ) ) : ?>
		<ul class="tz-app-stats" role="list">
			<?php foreach ( $tzsem_stats as $tzsem_stat ) :
				$tzsem_value  = isset( $tzsem_stat['value'] ) ? $tzsem_stat['value'] : null;
				$tzsem_tone   = isset( $tzsem_stat['tone'] ) ? sanitize_key( (string) $tzsem_stat['tone'] ) : 'accent';
				$tzsem_tone   = in_array( $tzsem_tone, $tzsem_tone_ok, true ) ? $tzsem_tone : 'accent';
				$tzsem_url    = isset( $tzsem_stat['url'] ) ? (string) $tzsem_stat['url'] : '';
				$tzsem_local_sub    = isset( $tzsem_stat['sub'] ) ? (string) $tzsem_stat['sub'] : '';
				$tzsem_unavail = null === $tzsem_value;
				?>
				<li class="tz-app-stat tz-tone-<?php echo esc_attr( $tzsem_tone ); ?><?php echo $tzsem_unavail ? ' is-unavailable' : ''; ?>">
					<?php if ( '' !== $tzsem_url ) : ?><a href="<?php echo esc_url( $tzsem_url ); ?>"><?php endif; ?>
					<span class="tz-app-stat-value"><?php echo $tzsem_unavail ? '&ndash;' : esc_html( (string) $tzsem_value ); ?></span>
					<span class="tz-app-stat-label"><?php echo esc_html( isset( $tzsem_stat['label'] ) ? (string) $tzsem_stat['label'] : '' ); ?></span>
					<span class="tz-app-stat-sub"><?php echo esc_html( $tzsem_unavail ? __( 'Could not be read. Check the database before relying on this figure.', 'titan-zero-scheduling-enquiries-manager' ) : $tzsem_local_sub ); ?></span>
					<?php if ( '' !== $tzsem_url ) : ?></a><?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php foreach ( $tzsem_tables as $tzsem_block ) :
		$tzsem_table = isset( $tzsem_block['table'] ) && is_array( $tzsem_block['table'] ) ? $tzsem_block['table'] : array();
		$tzsem_link  = isset( $tzsem_block['link'] ) && is_array( $tzsem_block['link'] ) ? $tzsem_block['link'] : array();
		?>
		<section class="tz-app-card" aria-label="<?php echo esc_attr( isset( $tzsem_block['title'] ) ? (string) $tzsem_block['title'] : '' ); ?>">
			<div class="tz-app-card-head">
				<h3><?php echo esc_html( isset( $tzsem_block['title'] ) ? (string) $tzsem_block['title'] : '' ); ?></h3>
				<?php if ( ! empty( $tzsem_link['url'] ) ) : ?>
					<a class="button button-secondary" href="<?php echo esc_url( (string) $tzsem_link['url'] ); ?>"><?php echo esc_html( isset( $tzsem_link['label'] ) ? (string) $tzsem_link['label'] : __( 'Open', 'titan-zero-scheduling-enquiries-manager' ) ); ?> &rarr;</a>
				<?php endif; ?>
			</div>
			<?php include __DIR__ . '/list-table.php'; ?>
		</section>
	<?php endforeach; ?>
</section>
