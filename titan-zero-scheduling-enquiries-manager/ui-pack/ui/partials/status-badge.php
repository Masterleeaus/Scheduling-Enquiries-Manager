<?php
/** Partial: one status badge. Expects $tzsem_badge_text and $tzsem_badge_tone (ink, info, ok, warn, bad, neutral). */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$tzsem_allowed = array( 'ink', 'info', 'ok', 'warn', 'bad', 'neutral' );
$tzsem_tone    = isset( $tzsem_badge_tone ) ? sanitize_key( (string) $tzsem_badge_tone ) : 'neutral';
if ( ! in_array( $tzsem_tone, $tzsem_allowed, true ) ) { $tzsem_tone = 'neutral'; }
?>
<span class="tz-app-badge tz-app-badge--<?php echo esc_attr( $tzsem_tone ); ?>"><?php echo esc_html( isset( $tzsem_badge_text ) ? (string) $tzsem_badge_text : '' ); ?></span>
