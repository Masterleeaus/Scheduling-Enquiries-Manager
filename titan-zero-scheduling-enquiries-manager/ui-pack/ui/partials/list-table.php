<?php
/**
 * Partial: list table for one set of records. Read-only.
 * Expects $tzsem_table = array('caption', 'columns' => [label...], 'rows' => [array('url', 'cells' => [...])], 'empty').
 * A cell is a string, or array('text', 'badge' => true, 'tone'). The first cell links to 'url' when given.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_domain  = isset( $tzsem_app['domain'] ) ? (string) $tzsem_app['domain'] : 'default';
$tzsem_table   = isset( $tzsem_table ) && is_array( $tzsem_table ) ? $tzsem_table : array();
$tzsem_columns = isset( $tzsem_table['columns'] ) && is_array( $tzsem_table['columns'] ) ? array_values( $tzsem_table['columns'] ) : array();
$tzsem_local_rows    = isset( $tzsem_table['rows'] ) && is_array( $tzsem_table['rows'] ) ? $tzsem_table['rows'] : array();
$tzsem_caption = isset( $tzsem_table['caption'] ) ? (string) $tzsem_table['caption'] : '';
$tzsem_allowed_tones = array( 'ink', 'info', 'ok', 'warn', 'bad', 'neutral' );
if ( empty( $tzsem_local_rows ) ) :
	$tzsem_empty_title = '';
	$tzsem_empty_text  = isset( $tzsem_table['empty'] ) ? (string) $tzsem_table['empty'] : __( 'Nothing to show yet.', 'titan-zero-scheduling-enquiries-manager' );
	include __DIR__ . '/empty-state.php';
else :
?>
<div class="tz-app-table-wrap" role="region" tabindex="0" aria-label="<?php echo esc_attr( $tzsem_caption ); ?>">
	<table class="tz-app-table">
		<?php if ( '' !== $tzsem_caption ) : ?><caption class="screen-reader-text"><?php echo esc_html( $tzsem_caption ); ?></caption><?php endif; ?>
		<thead>
			<tr>
				<?php foreach ( $tzsem_columns as $tzsem_col ) : ?>
					<th scope="col"><?php echo esc_html( (string) $tzsem_col ); ?></th>
				<?php endforeach; ?>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $tzsem_local_rows as $tzsem_local_row ) :
				$tzsem_url   = isset( $tzsem_local_row['url'] ) ? (string) $tzsem_local_row['url'] : '';
				$tzsem_cells = isset( $tzsem_local_row['cells'] ) && is_array( $tzsem_local_row['cells'] ) ? array_values( $tzsem_local_row['cells'] ) : array();
				?>
				<tr>
					<?php foreach ( $tzsem_cells as $tzsem_i => $tzsem_cell ) :
						$tzsem_is_arr = is_array( $tzsem_cell );
						$tzsem_text   = $tzsem_is_arr ? (string) ( $tzsem_cell['text'] ?? '' ) : (string) $tzsem_cell;
						$tzsem_label  = isset( $tzsem_columns[ $tzsem_i ] ) ? (string) $tzsem_columns[ $tzsem_i ] : '';
						?>
						<td data-label="<?php echo esc_attr( $tzsem_label ); ?>">
							<?php if ( $tzsem_is_arr && ! empty( $tzsem_cell['badge'] ) ) :
								$tzsem_badge_text = $tzsem_text;
								$tzsem_badge_tone = in_array( (string) ( $tzsem_cell['tone'] ?? '' ), $tzsem_allowed_tones, true ) ? (string) $tzsem_cell['tone'] : 'neutral';
								include __DIR__ . '/status-badge.php';
							elseif ( 0 === $tzsem_i && '' !== $tzsem_url ) : ?>
								<a href="<?php echo esc_url( $tzsem_url ); ?>"><?php echo esc_html( $tzsem_text ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $tzsem_text ); ?>
							<?php endif; ?>
						</td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
<?php endif; ?>
