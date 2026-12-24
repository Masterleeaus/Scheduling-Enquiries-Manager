<?php
/**
 * "Your plan" summary on the Intelligence screen (issue #558, plugin side of #584).
 *
 * Shows the site's plan and, for a paid plan, how the AI is paid for, this month's usage, the renewal date and
 * any add-ons. It reads only what is already stored on the site: the cached entitlement payload
 * (TZSEM_AI_Services::OPTION) and the last plan check (TZSEM_Central_Entitlements::last_check()). It never makes a
 * network call, so a Free site still sends nothing off the site.
 *
 * The signed tzfd-entitlements/1 contract currently contains only contract, site and plan_level.
 * No funding, usage, renewal or add-on fields are authenticated by this contract. Such values in a legacy
 * or locally modified cache are never presented as verified billing facts. Local Free has no hosted AI meter.
 *
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class TZSEM_Plan_Summary {
    /**
     * Rows for the summary table. Pure function: no options, no network, no time except $now.
     *
     * @param mixed  $payload The cached entitlement payload, or null.
     * @param array  $resolved Output of TZSEM_AI_Services::resolve() for that payload.
     * @param array  $check    Output of TZSEM_Central_Entitlements::last_check().
     * @param bool   $paired   Whether the site holds a Titan Zero pairing.
     * @param int    $now      Unix seconds.
     * @param bool   $verified Current signed site/company plan binding verified by the caller.
     * @return array List of array( 'key', 'label', 'value', 'available' ).
     */
    public static function rows( $payload, array $resolved, array $check, $paired, $now, $verified = false ) {
        $level = isset( $resolved['level'] ) ? (string) $resolved['level'] : TZSEM_AI_Services::LEVEL_FREE;
        $cached_paid = in_array( $level, array( TZSEM_AI_Services::LEVEL_ASSISTANT, TZSEM_AI_Services::LEVEL_AGENT_TEAM ), true );
        $signed = true === $verified && true === $paired;
        $paid  = $cached_paid && $signed;
        // checked_at is locally recorded when the current signed tier is stored; other extras are not in the wire contract.
        $confirmed_at = $paid && is_array( $payload ) && is_int( $payload['checked_at'] ?? null ) ? $payload['checked_at'] : 0;
        $na    = __( 'Not available yet. This detail has not been confirmed for this site.', 'titan-zero-scheduling-enquiries-manager' );
        $rows  = array();

        $rows[] = self::row( 'plan', __( 'Signed capability', 'titan-zero-scheduling-enquiries-manager' ), self::plan_name( $paid ? $level : TZSEM_AI_Services::LEVEL_FREE ), true );

        if ( ! $paid ) {
            if ( $cached_paid ) {
                $rows[] = self::row( 'cached', __( 'Cached hosted level', 'titan-zero-scheduling-enquiries-manager' ),
                    /* translators: %s: cached hosted plan name */
                    sprintf( __( '%s (not confirmed for this site). Hosted access is not established by this display.', 'titan-zero-scheduling-enquiries-manager' ), self::plan_name( $level ) ), false );
            }
            $rows[] = self::row( 'included', __( 'Included', 'titan-zero-scheduling-enquiries-manager' ),
                __( 'Bookings, enquiries, customers, calendars, approved FAQ answers and Smart Tasks remain available locally without a subscription or hosted AI usage. Local records and receipts are separate from hosted AI metering.', 'titan-zero-scheduling-enquiries-manager' ), true );
            $rows[] = self::row( 'paid_plans', __( 'Hosted capabilities', 'titan-zero-scheduling-enquiries-manager' ),
                $paired
                    ? __( 'This site is connected to Titan Zero. A hosted capability appears here once Titan Zero confirms it.', 'titan-zero-scheduling-enquiries-manager' )
                    : __( 'Assistant and Agent Team are optional hosted capabilities, not separate subscriptions. Connect this site only when you are ready to use verified hosted access.', 'titan-zero-scheduling-enquiries-manager' ), true );
            return $rows;
        }

        // The native tier response does not carry a signed key, monthly usage, renewal or add-on snapshot.
        // Do not derive commercial details from arbitrary cached extras. Native billing shows the current terms.
        $rows[] = self::row( 'key_mode', __( 'Provider key status', 'titan-zero-scheduling-enquiries-manager' ), $na, false );
        $rows[] = self::row( 'usage', __( 'Usage this month', 'titan-zero-scheduling-enquiries-manager' ), $na, false );
        $rows[] = self::row( 'renews', __( 'Renews on', 'titan-zero-scheduling-enquiries-manager' ), $na, false );
        $rows[] = self::row( 'addons', __( 'Add-ons', 'titan-zero-scheduling-enquiries-manager' ), $na, false );

        $checked_at = isset( $check['checked_at'] ) && is_int( $check['checked_at'] ) ? $check['checked_at'] : 0;
        if ( true === ( $check['signature_verified'] ?? false ) && 'ok' === ( $check['status'] ?? '' ) &&
             $level === ( $check['plan_level'] ?? '' ) && $checked_at > $confirmed_at && $checked_at <= (int) $now ) {
            $confirmed_at = $checked_at;
        }
        if ( $confirmed_at > 0 && $confirmed_at <= (int) $now ) {
            $rows[] = self::row( 'checked', __( 'Last confirmed', 'titan-zero-scheduling-enquiries-manager' ),
                /* translators: %s: date and time in UTC */
                sprintf( __( 'Signed plan confirmed by Titan Zero at %s.', 'titan-zero-scheduling-enquiries-manager' ), gmdate( 'Y-m-d H:i', $confirmed_at ) . ' UTC' ), true );
        }
        if ( $checked_at > 0 && $checked_at <= (int) $now &&
             ( true !== ( $check['signature_verified'] ?? false ) || 'ok' !== ( $check['status'] ?? '' ) ||
               $level !== ( $check['plan_level'] ?? '' ) ) ) {
            $rows[] = self::row( 'attempt', __( 'Last plan check', 'titan-zero-scheduling-enquiries-manager' ),
                /* translators: %s: date and time in UTC */
                sprintf( __( 'Last check attempted at %s. Current plan confirmation was not established by that check.', 'titan-zero-scheduling-enquiries-manager' ), gmdate( 'Y-m-d H:i', $checked_at ) . ' UTC' ), false );
        }
        if ( isset( $resolved['reason'] ) && 'grace' === $resolved['reason'] ) {
            $rows[] = self::row( 'grace', __( 'Payment', 'titan-zero-scheduling-enquiries-manager' ), __( 'The cached plan reports a grace period. Check billing and access in Titan Zero; this summary does not grant hosted access.', 'titan-zero-scheduling-enquiries-manager' ), true );
        }
        return $rows;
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

    /** Prints the summary card. Reads stored options only. */
    public static function render( $payload, array $resolved, $paired, $verified = false ) {
        $check = class_exists( 'TZSEM_Central_Entitlements' ) ? TZSEM_Central_Entitlements::last_check() : array();
        $rows  = self::rows( $payload, $resolved, $check, (bool) $paired, time(), $verified );
        echo '<section class="tzsem-card tzsem-plan-summary" aria-labelledby="tzsem-plan-summary-title">';
        echo '<h2 id="tzsem-plan-summary-title">' . esc_html__( 'Your plan', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<table class="widefat striped tzsem-plan-table"><tbody>';
        foreach ( $rows as $row ) {
            $value = esc_html( $row['value'] );
            $value = nl2br( $value );
            echo '<tr class="tzsem-plan-row tzsem-plan-' . esc_attr( $row['key'] ) . ( $row['available'] ? '' : ' tzsem-plan-unavailable' ) . '">';
            echo '<th scope="row">' . esc_html( $row['label'] ) . '</th><td>' . $value . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped with esc_html, then nl2br
        }
        echo '</tbody></table></section>';
    }
}
