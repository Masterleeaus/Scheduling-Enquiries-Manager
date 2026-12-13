<?php
/**
 * Standalone check that each plugin hook fires once, under its current name (issue #455, PR #468, and the identifier rename of 2026-12-13).
 * Not shipped in the plugin. Run: php tests/unit/legacy-hook-alias-tests.php   (exit 0 = all pass)
 *
 * 3.1.0 fired each renamed hook twice: the new name, then its pre-rename alias. Since the identifier rename every hook uses the
 * tzsem prefix and the aliases are removed, because no site runs an earlier build. Plain PHP, no WordPress. It checks that:
 *  1. no hook fire carries the "legacy alias" annotation, except the suite-wide titan_zero_suite_owner_request_v1 filter;
 *  2. no hook name is fired twice within three lines (the shape the alias pairs had);
 *  3. no hook is fired under an earlier plugin prefix;
 *  4. the booking hooks other plugins listen to are still fired, and the outbox checks listeners on them.
 */
$plugin = dirname( __DIR__, 2 ) . '/titan-zero-scheduling-enquiries-manager';

$GLOBALS['t_pass'] = 0;
$GLOBALS['t_fail'] = array();
function t_ok( $cond, $msg ) {
	if ( $cond ) { $GLOBALS['t_pass']++; } else { $GLOBALS['t_fail'][] = $msg; }
}

$files = array();
$iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin, FilesystemIterator::SKIP_DOTS ) );
foreach ( $iter as $file ) {
	$path = (string) $file;
	if ( substr( $path, -4 ) === '.php' && strpos( $path, '/vendor/' ) === false ) {
		$files[ $path ] = file( $path, FILE_IGNORE_NEW_LINES );
	}
}
t_ok( count( $files ) > 50, 'plugin PHP files were found (' . count( $files ) . ')' );

// Earlier prefixes, written in pieces so the rename script leaves this list as it is.
$old_prefixes = array( 'tz' . 'fd_', 'tz' . '_fd_', 'titan_zero_' . 'front' . '_desk_', 'titan_zero_trades_' . 'front' . '_desk_' );
$fire_re      = '/\b(do_action|do_action_ref_array|apply_filters|apply_filters_ref_array)\s*\(\s*[\'"]([A-Za-z0-9_]+)[\'"]/';

$annotated  = array();
$doubled    = array();
$old_prefix = array();
$fired      = array();
foreach ( $files as $path => $lines ) {
	$rel = substr( $path, strlen( $plugin ) + 1 );
	foreach ( $lines as $i => $line ) {
		if ( ! preg_match_all( $fire_re, $line, $all, PREG_SET_ORDER ) ) {
			continue;
		}
		foreach ( $all as $m ) {
			$name           = $m[2];
			$fired[ $name ] = true;
			if ( strpos( $line, 'legacy alias' ) !== false && 'titan_zero_suite_owner_request_v1' !== $name ) {
				$annotated[] = $rel . ':' . ( $i + 1 ) . ' ' . $name;
			}
			foreach ( $old_prefixes as $prefix ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$old_prefix[] = $rel . ':' . ( $i + 1 ) . ' ' . $name;
				}
			}
			for ( $j = max( 0, $i - 3 ); $j < $i; $j++ ) {
				if ( preg_match_all( $fire_re, $lines[ $j ], $prev, PREG_SET_ORDER ) ) {
					foreach ( $prev as $p ) {
						if ( $p[2] === $name ) {
							$doubled[] = $rel . ':' . ( $i + 1 ) . ' ' . $name;
						}
					}
				}
			}
		}
	}
}
t_ok( $annotated === array(), 'no hook fire is a legacy alias: ' . implode( '; ', array_slice( $annotated, 0, 5 ) ) );
t_ok( $doubled === array(), 'no hook name is fired twice within three lines: ' . implode( '; ', array_slice( $doubled, 0, 5 ) ) );
t_ok( $old_prefix === array(), 'no hook is fired under an earlier plugin prefix: ' . implode( '; ', array_slice( $old_prefix, 0, 5 ) ) );

foreach ( array( 'tzsem_update_status', 'tzsem_booking_status_persisted', 'tzsem_booking_rescheduled', 'tzsem_booking_created', 'tzsem_booking_event', 'tzsem_cache_store', 'tzsem_process_data_insert_failed', 'tzsem_process_data', 'tzsem_suite_owner_request_v1' ) as $hook ) {
	t_ok( isset( $fired[ $hook ] ), "hook $hook is still fired" );
}

$outbox = $plugin . '/includes/class-tzsem-customer-event-outbox.php';
$src    = is_file( $outbox ) ? file_get_contents( $outbox ) : '';
t_ok( strpos( $src, "has_action( 'tzsem_update_status' )" ) !== false, 'cancel path checks listeners on tzsem_update_status' );
t_ok( strpos( $src, "has_action( 'tzsem_booking_rescheduled' )" ) !== false, 'reschedule path checks listeners on tzsem_booking_rescheduled' );

$fail = $GLOBALS['t_fail'];
foreach ( $fail as $f ) { echo 'FAIL ' . $f . "\n"; }
echo 'Hook names: passed ' . $GLOBALS['t_pass'] . ', failed ' . count( $fail ) . "\n";
exit( $fail ? 1 : 0 );
