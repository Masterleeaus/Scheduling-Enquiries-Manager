<?php
/**
 * Reads a WordPress debug.log and reports the PHP fatals, warnings, notices and deprecations that come from this
 * plugin, grouped by message and place. A line counts as the plugin's when it names the plugin folder, or when a
 * WordPress "called incorrectly" or deprecation notice names one of the plugin's own functions, hooks or text domain.
 *   php tests/runtime/debug-log-report.php <debug.log> [--fail-on=warning|notice|none] [--label=<job name>]
 * Default --fail-on=none: the report never fails the job. --fail-on=warning fails on a fatal or warning from the
 * plugin; --fail-on=notice also fails on a notice or deprecation from the plugin.
 * Output: "Summary (debug-log <label>): <n> distinct, <m> total (fatal f, warning w, notice n, deprecated d)".
 */
$args  = array_slice( $argv, 1 );
$log   = '';
$fail  = 'none';
$label = 'plugin';
foreach ( $args as $a ) {
	if ( 0 === strpos( $a, '--fail-on=' ) ) { $fail = substr( $a, 10 ); continue; }
	if ( 0 === strpos( $a, '--label=' ) ) { $label = substr( $a, 8 ); continue; }
	$log = $a;
}
if ( '' === $log ) { fwrite( STDERR, "usage: debug-log-report.php <debug.log> [--fail-on=warning|notice|none]\n" ); exit( 2 ); }
if ( ! is_file( $log ) ) {
	echo "Summary (debug-log $label): 0 distinct, 0 total (no debug.log was written)\n";
	exit( 0 );
}

$slug   = 'titan-zero-scheduling-enquiries-manager';
$ours   = '~(/' . preg_quote( $slug, '~' ) . '/|\btzsem_|\btz_sem_|\bTZSEM_|\bTZ_Scheduling_Enquiries\b|text domain <code>' . preg_quote( $slug, '~' ) . ')~';
$groups = array();
$totals = array( 'fatal' => 0, 'warning' => 0, 'notice' => 0, 'deprecated' => 0 );
$entry  = null;

$flush = static function ( $e ) use ( &$groups, &$totals, $ours, $slug ) {
	if ( null === $e || ! preg_match( $ours, $e['text'] ) ) { return; }
	$type = $e['type'];
	$totals[ $type ]++;
	$msg = preg_replace( '~\s+~', ' ', strip_tags( $e['first'] ) );
	// Keep paths short and stable: everything after the plugin folder, or after wp-content / ABSPATH.
	$msg = preg_replace( '~\S*/' . preg_quote( $slug, '~' ) . '/~', '', $msg );
	$msg = preg_replace( '~\S*/(wp-includes|wp-admin)/~', '$1/', $msg );
	$key = $type . '|' . $msg;
	if ( ! isset( $groups[ $key ] ) ) { $groups[ $key ] = array( 'type' => $type, 'msg' => $msg, 'count' => 0, 'frame' => '' ); }
	$groups[ $key ]['count']++;
	// For a fatal or a WordPress notice raised in core, show the first stack frame inside the plugin.
	if ( '' === $groups[ $key ]['frame'] && preg_match( '~#\d+ \S*/' . preg_quote( $slug, '~' ) . '/(\S+?)\((\d+)\)~', $e['text'], $m ) ) {
		$groups[ $key ]['frame'] = $m[1] . ':' . $m[2];
	}
};

$fh = fopen( $log, 'r' );
while ( false !== ( $line = fgets( $fh ) ) ) {
	$line = rtrim( $line, "\r\n" );
	if ( preg_match( '~^\[[^\]]+\] PHP (Fatal error|Parse error|Warning|Notice|Deprecated|Strict Standards|Recoverable fatal error|User Warning|User Notice|User Deprecated):\s+(.*)$~', $line, $m ) ) {
		$flush( $entry );
		$kind = strtolower( $m[1] );
		$type = false !== strpos( $kind, 'fatal' ) || false !== strpos( $kind, 'parse' ) ? 'fatal'
			: ( false !== strpos( $kind, 'warning' ) ? 'warning' : ( false !== strpos( $kind, 'deprecated' ) ? 'deprecated' : 'notice' ) );
		$entry = array( 'type' => $type, 'first' => $m[2], 'text' => $m[2] );
		continue;
	}
	if ( null !== $entry && ( preg_match( '~^(Stack trace:|#\d+ |\s+thrown in )~', $line ) || ( '' !== $line && '[' !== $line[0] ) ) ) {
		$entry['text'] .= "\n" . $line;
		continue;
	}
	$flush( $entry );
	$entry = null;
}
$flush( $entry );
fclose( $fh );

uasort( $groups, static function ( $a, $b ) {
	$rank = array( 'fatal' => 0, 'warning' => 1, 'notice' => 2, 'deprecated' => 3 );
	return array( $rank[ $a['type'] ], -$a['count'] ) <=> array( $rank[ $b['type'] ], -$b['count'] );
} );
foreach ( $groups as $g ) {
	echo strtoupper( $g['type'] ) . ' x' . $g['count'] . ' ' . substr( $g['msg'], 0, 400 ) . ( '' !== $g['frame'] ? ' [from ' . $g['frame'] . ']' : '' ) . "\n";
}
$total = array_sum( $totals );
echo "Summary (debug-log $label): " . count( $groups ) . " distinct, $total total (fatal {$totals['fatal']}, warning {$totals['warning']}, notice {$totals['notice']}, deprecated {$totals['deprecated']})\n";

$bad = $totals['fatal'] + $totals['warning'] + ( 'notice' === $fail ? $totals['notice'] + $totals['deprecated'] : 0 );
exit( 'none' !== $fail && $bad > 0 ? 1 : 0 );
