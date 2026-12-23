<?php
/**
 * "Your plan" summary on the Intelligence screen (issue #558, plugin side of #584).
 *
 * Shows the site's plan and, for a paid plan, how the AI is paid for, this month's usage, the renewal date and
 * any add-ons. It reads only what is already stored on the site: the cached entitlement payload
 * (TZSEM_AI_Services::OPTION) and the last plan check (TZSEM_Central_Entitlements::last_check()). It never makes a
 * network call, so a Free site still sends nothing off the site.
 *
 * Titan Zero's plan reply (tzfd-entitlements/1) carries only the plan level today. The other fields show
 * "Not available yet" until a verified signed reply stores them in the cached payload under these keys:
 *   key_mode   'managed' | 'own_key'
 *   renews_at  Unix seconds
 *   addons     list of { id: string, label: string }
 *   usage      list of { label: string, used: int, limit: int|null }, plus usage_period 'YYYY-MM'
 * Anything missing, malformed or present on a Free payload is shown as not available, never guessed.
 *
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-titan-zero-links.php';

final class TZSEM_Plan_Summary {
    const MAX_ITEMS = 12;

    /**
     * Rows for the summary table. Pure function: no options, no network, no time except $now.
     *
     * @param mixed  $payload The cached entitlement payload, or null.
     * @param array  $resolved Output of TZSEM_AI_Services::resolve() for that payload.
     * @param array  $check    Output of TZSEM_Central_Entitlements::last_check().
     * @param bool   $paired   Whether the site holds a Titan Zero pairing.
     * @param int    $now      Unix seconds.
     * @return array List of array( 'key', 'label', 'value', 'available' ).
     */
    public static function rows( $payload, array $resolved, array $check, $paired, $now ) {
        $level = isset( $resolved['level'] ) ? (string) $resolved['level'] : TZSEM_AI_Services::LEVEL_FREE;
        $paid  = in_array( $level, array( TZSEM_AI_Services::LEVEL_ASSISTANT, TZSEM_AI_Services::LEVEL_AGENT_TEAM ), true );
        $data  = $paid && is_array( $payload ) ? $payload : array();
        $na    = __( 'Not available yet. Titan Zero does not send this to the plugin yet.', 'titan-zero-scheduling-enquiries-manager' );
        $rows  = array();

        $rows[] = self::row( 'plan', __( 'Plan', 'titan-zero-scheduling-enquiries-manager' ), self::plan_name( $level ), true );

        if ( ! $paid ) {
            $rows[] = self::row( 'included', __( 'Included', 'titan-zero-scheduling-enquiries-manager' ),
                __( 'Bookings, enquiries, customers, calendars, approved FAQ answers and Smart Tasks, all on this site with no limits. Nothing is counted or sent off the site.', 'titan-zero-scheduling-enquiries-manager' ), true );
            $rows[] = self::row( 'paid_plans', __( 'Paid plans', 'titan-zero-scheduling-enquiries-manager' ),
                ( $paired
                    ? __( 'Assistant and Agent Team are optional. Subscribe in Titan Zero, then check your plan again here.', 'titan-zero-scheduling-enquiries-manager' )
                    : __( 'Assistant and Agent Team are optional. Subscribe in Titan Zero, then connect this site below so it can read your plan.', 'titan-zero-scheduling-enquiries-manager' ) )
                . "\n" . self::plan_scope_text(), true );
            $rows[] = self::row( 'trials', __( 'Free trials', 'titan-zero-scheduling-enquiries-manager' ),
                /* translators: 1: number of Assistant requests, 2: number of Agent Team workflows */
                sprintf( __( 'Assistant: %1$d requests. Agent Team: %2$d workflows. Titan Zero runs and counts the trial; nothing on this site changes when it ends.', 'titan-zero-scheduling-enquiries-manager' ),
                    TZSEM_Titan_Zero_Links::TRIAL_ASSISTANT_REQUESTS, TZSEM_Titan_Zero_Links::TRIAL_TEAM_WORKFLOWS ), true );
            return $rows;
        }

        $sites = TZSEM_AI_Services::LEVEL_AGENT_TEAM === $level ? TZSEM_Titan_Zero_Links::SITES_AGENT_TEAM : TZSEM_Titan_Zero_Links::SITES_ASSISTANT;
        /* translators: %d: number of WordPress sites */
        $rows[] = self::row( 'sites', __( 'Connected sites', 'titan-zero-scheduling-enquiries-manager' ), sprintf( __( 'Up to %d WordPress sites', 'titan-zero-scheduling-enquiries-manager' ), $sites ) . "\n" . self::plan_scope_text( false ), true );

        $mode = self::key_mode( $data );
        $rows[] = self::row( 'key_mode', __( 'How AI is paid for', 'titan-zero-scheduling-enquiries-manager' ), '' !== $mode ? $mode : $na, '' !== $mode );

        $usage = self::usage_lines( $data );
        $rows[] = self::row( 'usage', __( 'Usage this month', 'titan-zero-scheduling-enquiries-manager' ), $usage ? implode( "\n", $usage ) : $na, (bool) $usage );

        $renews = self::renewal( $data, $now );
        $rows[] = self::row( 'renews', __( 'Renews on', 'titan-zero-scheduling-enquiries-manager' ), '' !== $renews ? $renews : $na, '' !== $renews );

        $addons = self::addons( $data );
        $rows[] = self::row( 'addons', __( 'Add-ons', 'titan-zero-scheduling-enquiries-manager' ), null === $addons ? $na : ( $addons ? implode( ', ', $addons ) : __( 'None', 'titan-zero-scheduling-enquiries-manager' ) ), null !== $addons );

        $when = isset( $check['checked_at'] ) && (int) $check['checked_at'] > 0 ? gmdate( 'Y-m-d H:i', (int) $check['checked_at'] ) . ' UTC' : '';
        if ( '' !== $when ) {
            /* translators: %s: date and time in UTC */
            $rows[] = self::row( 'checked', __( 'Last confirmed', 'titan-zero-scheduling-enquiries-manager' ), sprintf( __( 'Confirmed by Titan Zero at %s.', 'titan-zero-scheduling-enquiries-manager' ), $when ), true );
        }
        if ( isset( $resolved['reason'] ) && 'grace' === $resolved['reason'] ) {
            $rows[] = self::row( 'grace', __( 'Payment', 'titan-zero-scheduling-enquiries-manager' ), __( 'In a grace period. Hosted features keep working for now; check billing in Titan Zero.', 'titan-zero-scheduling-enquiries-manager' ), true );
        }
        return $rows;
    }

    /** What one paid plan covers (Titan Zero decisions of 2026-12-23). $limits adds the site limits per plan. */
    public static function plan_scope_text( $limits = true ) {
        $text = __( 'One plan covers AI in the Titan Zero app and on this site, from one budget. Phone and voice are not included.', 'titan-zero-scheduling-enquiries-manager' );
        if ( $limits ) {
            /* translators: 1: sites on Assistant, 2: sites on Agent Team */
            $text = sprintf( __( 'Assistant connects up to %1$d WordPress sites and Agent Team up to %2$d.', 'titan-zero-scheduling-enquiries-manager' ), TZSEM_Titan_Zero_Links::SITES_ASSISTANT, TZSEM_Titan_Zero_Links::SITES_AGENT_TEAM ) . ' ' . $text;
        }
        return $text;
    }

    public static function plan_name( $level ) {
        $names = array(
            TZSEM_AI_Services::LEVEL_ASSISTANT  => __( 'Assistant', 'titan-zero-scheduling-enquiries-manager' ),
            TZSEM_AI_Services::LEVEL_AGENT_TEAM => __( 'Agent Team', 'titan-zero-scheduling-enquiries-manager' ),
        );
        return isset( $names[ $level ] ) ? $names[ $level ] : __( 'Free', 'titan-zero-scheduling-enquiries-manager' );
    }

    private static function row( $key, $label, $value, $available ) {
        return array( 'key' => $key, 'label' => $label, 'value' => (string) $value, 'available' => (bool) $available );
    }

    private static function key_mode( array $data ) {
        $mode = isset( $data['key_mode'] ) && is_string( $data['key_mode'] ) ? $data['key_mode'] : '';
        if ( 'managed' === $mode ) { return __( 'Managed AI, included in your plan', 'titan-zero-scheduling-enquiries-manager' ); }
        if ( 'own_key' === $mode ) { return __( 'Your own AI provider key', 'titan-zero-scheduling-enquiries-manager' ); }
        return '';
    }

    /** One line per counted allowance, or array() when the payload has no valid usage. */
    private static function usage_lines( array $data ) {
        if ( empty( $data['usage'] ) || ! is_array( $data['usage'] ) ) { return array(); }
        $lines = array();
        foreach ( array_slice( $data['usage'], 0, self::MAX_ITEMS ) as $item ) {
            if ( ! is_array( $item ) || ! isset( $item['label'], $item['used'] ) || ! is_string( $item['label'] ) || '' === trim( $item['label'] ) ) { continue; }
            if ( ! is_int( $item['used'] ) || $item['used'] < 0 ) { continue; }
            $label = wp_strip_all_tags( $item['label'] );
            $limit = isset( $item['limit'] ) && is_int( $item['limit'] ) && $item['limit'] > 0 ? $item['limit'] : null;
            $lines[] = null === $limit
                /* translators: 1: allowance name, 2: number used */
                ? sprintf( __( '%1$s: %2$s used, no plan limit', 'titan-zero-scheduling-enquiries-manager' ), $label, number_format_i18n( $item['used'] ) )
                /* translators: 1: allowance name, 2: number used, 3: monthly limit */
                : sprintf( __( '%1$s: %2$s of %3$s', 'titan-zero-scheduling-enquiries-manager' ), $label, number_format_i18n( $item['used'] ), number_format_i18n( $limit ) );
        }
        return $lines;
    }

    private static function renewal( array $data, $now ) {
        if ( ! isset( $data['renews_at'] ) || ! is_int( $data['renews_at'] ) || $data['renews_at'] <= (int) $now ) { return ''; }
        return gmdate( 'j M Y', $data['renews_at'] );
    }

    /** Add-on names, array() for "none", or null when the payload does not say. */
    private static function addons( array $data ) {
        if ( ! array_key_exists( 'addons', $data ) || ! is_array( $data['addons'] ) ) { return null; }
        $names = array();
        foreach ( array_slice( $data['addons'], 0, self::MAX_ITEMS ) as $addon ) {
            if ( is_array( $addon ) && isset( $addon['label'] ) && is_string( $addon['label'] ) && '' !== trim( $addon['label'] ) ) {
                $names[] = wp_strip_all_tags( $addon['label'] );
            }
        }
        return $names;
    }

    /**
     * The buttons under the card. Pure function. Buying is for administrators ($can_buy); checking the plan again
     * is for anyone who may use the screen ($can_check), and only on a paired site.
     *
     * @param string $level     Resolved level.
     * @param bool   $paired    Whether the site holds a Titan Zero pairing.
     * @param bool   $can_buy   Whether the user may subscribe or manage billing (manage_options).
     * @param bool   $can_check Whether the user may ask for the plan again.
     * @param array  $urls      Addresses from TZSEM_Titan_Zero_Links: upgrade_assistant, upgrade_agent_team,
     *                          trial_assistant, trial_agent_team, billing. A missing or '' address hides its button.
     * @return array List of array( 'type' => link|check|anchor, 'label', 'url', 'primary' ).
     */
    public static function actions( $level, $paired, $can_buy, $can_check, array $urls ) {
        $out  = array();
        $team = TZSEM_AI_Services::LEVEL_AGENT_TEAM === $level;
        $asst = TZSEM_AI_Services::LEVEL_ASSISTANT === $level;
        $link = static function ( $key, $label, $primary ) use ( $urls, &$out ) {
            if ( ! empty( $urls[ $key ] ) && is_string( $urls[ $key ] ) ) {
                $out[] = array( 'type' => 'link', 'label' => $label, 'url' => $urls[ $key ], 'primary' => $primary );
            }
        };
        if ( $can_buy ) {
            if ( ! $team && ! $asst ) {
                $link( 'upgrade_assistant', __( 'Subscribe to Assistant', 'titan-zero-scheduling-enquiries-manager' ), true );
                $link( 'upgrade_agent_team', __( 'Subscribe to Agent Team', 'titan-zero-scheduling-enquiries-manager' ), false );
                /* translators: %d: number of requests in the trial */
                $link( 'trial_assistant', sprintf( __( 'Try Assistant free (%d requests)', 'titan-zero-scheduling-enquiries-manager' ), TZSEM_Titan_Zero_Links::TRIAL_ASSISTANT_REQUESTS ), false );
                /* translators: %d: number of workflows in the trial */
                $link( 'trial_agent_team', sprintf( __( 'Try Agent Team free (%d workflows)', 'titan-zero-scheduling-enquiries-manager' ), TZSEM_Titan_Zero_Links::TRIAL_TEAM_WORKFLOWS ), false );
            }
            if ( $asst ) {
                $link( 'upgrade_agent_team', __( 'Upgrade to Agent Team', 'titan-zero-scheduling-enquiries-manager' ), true );
            }
            if ( $asst || $team ) {
                $link( 'billing', __( 'Manage subscription', 'titan-zero-scheduling-enquiries-manager' ), false );
            }
        }
        if ( $paired && $can_check ) {
            $out[] = array( 'type' => 'check', 'label' => __( 'Check my plan again', 'titan-zero-scheduling-enquiries-manager' ), 'url' => '', 'primary' => false );
        } elseif ( ! $paired && $can_buy ) {
            $out[] = array( 'type' => 'anchor', 'label' => __( 'Connect this site', 'titan-zero-scheduling-enquiries-manager' ), 'url' => '#tzsem-intelligence-connection', 'primary' => false );
        }
        return $out;
    }

    /** The addresses actions() needs, from TZSEM_Titan_Zero_Links. */
    public static function action_urls() {
        if ( ! class_exists( 'TZSEM_Titan_Zero_Links' ) ) { return array(); }
        $L = 'TZSEM_Titan_Zero_Links';
        return array(
            'upgrade_assistant'  => $L::upgrade_url( 'assistant' ),
            'upgrade_agent_team' => $L::upgrade_url( 'agent_team' ),
            'trial_assistant'    => $L::trial_url( 'assistant' ),
            'trial_agent_team'   => $L::trial_url( 'agent_team' ),
            'billing'            => $L::billing_url(),
        );
    }

    /**
     * Prints the summary card. Reads stored options only; the links are plain links and nothing is sent until the
     * user presses Check my plan again on a paired site.
     *
     * @param mixed $payload  The cached entitlement payload.
     * @param array $resolved Output of TZSEM_AI_Services::resolve().
     * @param bool  $paired   Whether the site holds a Titan Zero pairing.
     * @param array $form     array( 'action' => admin-post action, 'nonce' => nonce action ) for Check my plan again.
     */
    public static function render( $payload, array $resolved, $paired, array $form = array() ) {
        $check = class_exists( 'TZSEM_Central_Entitlements' ) ? TZSEM_Central_Entitlements::last_check() : array();
        $rows  = self::rows( $payload, $resolved, $check, (bool) $paired, time() );
        echo '<section class="tzsem-card tzsem-plan-summary" aria-labelledby="tzsem-plan-summary-title">';
        echo '<h2 id="tzsem-plan-summary-title">' . esc_html__( 'Your plan', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<table class="widefat striped tzsem-plan-table"><tbody>';
        foreach ( $rows as $row ) {
            $value = esc_html( $row['value'] );
            $value = nl2br( $value );
            echo '<tr class="tzsem-plan-row tzsem-plan-' . esc_attr( $row['key'] ) . ( $row['available'] ? '' : ' tzsem-plan-unavailable' ) . '">';
            echo '<th scope="row">' . esc_html( $row['label'] ) . '</th><td>' . $value . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped with esc_html, then nl2br
        }
        echo '</tbody></table>';
        $level   = isset( $resolved['level'] ) ? (string) $resolved['level'] : '';
        $actions = self::actions( $level, (bool) $paired, current_user_can( 'manage_options' ), current_user_can( 'tz_sem_access' ) && ! empty( $form['action'] ), self::action_urls() );
        if ( $actions ) {
            echo '<div class="tzsem-plan-actions tzsem-actions">';
            foreach ( $actions as $a ) {
                $class = 'button ' . ( $a['primary'] ? 'button-primary' : 'button-secondary' );
                if ( 'link' === $a['type'] ) {
                    echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $a['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $a['label'] )
                        . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'titan-zero-scheduling-enquiries-manager' ) . '</span></a> ';
                } elseif ( 'anchor' === $a['type'] ) {
                    echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $a['url'] ) . '">' . esc_html( $a['label'] ) . '</a> ';
                } else {
                    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tzsem-plan-check">';
                    echo '<input type="hidden" name="action" value="' . esc_attr( $form['action'] ) . '" />';
                    wp_nonce_field( isset( $form['nonce'] ) ? (string) $form['nonce'] : '' );
                    echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $a['label'] ) . '</button></form> ';
                }
            }
            echo '</div>';
            if ( current_user_can( 'manage_options' ) ) {
                echo '<p class="description">' . esc_html( $paired
                    ? __( 'You subscribe, upgrade and pay in Titan Zero, not in WordPress. After you pay, press Check my plan again. The plan is also checked every hour.', 'titan-zero-scheduling-enquiries-manager' )
                    : __( 'You subscribe and pay in Titan Zero, not in WordPress. After you subscribe, connect this site below so it can read your plan.', 'titan-zero-scheduling-enquiries-manager' ) ) . '</p>';
            }
        }
        echo '</section>';
    }
}
