<?php
/**
 * Titan Zero addresses the plugin shows or calls, kept in one place (issue #584, plugin side).
 *
 * The site owner subscribes to Assistant or Agent Team in Titan Zero, not in WordPress: there is no billing engine
 * in the plugin. The plan card links to Titan Zero to subscribe, upgrade or manage the subscription, and then reads
 * the plan with the signed plan check (TZSEM_Central_Entitlements, contract tzfd-entitlements/1).
 *
 * Addresses and who decided them:
 * - Sign-in (TZSEM_AI_Pairing::central_url()): https://titanzero.pro, owner decision 2026-12-13 (#533).
 * - Pairing (TZSEM_AI_Pairing::endpoint()): <sign-in>/api/tzfd/pair, owner decision on #456.
 * - Plan check (TZSEM_Central_Entitlements::endpoint()): <sign-in>/api/tzfd/entitlements, Titan Zero's route.
 * - Subscribe or upgrade page, and manage subscription page: NOT CONFIRMED by Titan Zero yet. Until they are, both
 *   open the sign-in address. A confirmed page can be set without a code change with the constants
 *   TZSEM_TITAN_ZERO_UPGRADE_URL and TZSEM_TITAN_ZERO_BILLING_URL, or the filters tzsem_titan_zero_upgrade_url and
 *   tzsem_titan_zero_billing_url. Only https addresses with a host and no user name or password are used.
 *
 * Links are plain links the owner opens in their browser. Building them sends nothing from the site, and nothing
 * about the site (no site ID, company or plan) is added to them, so a Free site still sends nothing.
 *
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-ai-pairing.php';

final class TZSEM_Titan_Zero_Links {
    const UPGRADE_CONST  = 'TZSEM_TITAN_ZERO_UPGRADE_URL';
    const UPGRADE_FILTER = 'tzsem_titan_zero_upgrade_url';
    const BILLING_CONST  = 'TZSEM_TITAN_ZERO_BILLING_URL';
    const BILLING_FILTER = 'tzsem_titan_zero_billing_url';

    /** Titan Zero's sign-in address, or '' when the configured address is not valid. */
    public static function sign_in_url() {
        return TZSEM_AI_Pairing::central_url();
    }

    /** Where the owner subscribes to or upgrades a paid plan. Falls back to sign-in until Titan Zero confirms one. */
    public static function upgrade_url() {
        return self::configured( self::UPGRADE_CONST, self::UPGRADE_FILTER );
    }

    /** Where the owner manages or cancels a paid plan. Falls back to sign-in until Titan Zero confirms one. */
    public static function billing_url() {
        return self::configured( self::BILLING_CONST, self::BILLING_FILTER );
    }

    /** Whether a dedicated page is set for the given link ('upgrade' or 'billing'), rather than the sign-in fallback. */
    public static function is_dedicated( $which ) {
        $const = 'billing' === $which ? self::BILLING_CONST : self::UPGRADE_CONST;
        $hook  = 'billing' === $which ? self::BILLING_FILTER : self::UPGRADE_FILTER;
        return '' !== self::own_value( $const, $hook );
    }

    /**
     * Every Titan Zero address the plugin uses, for the inventory and the issue. Pure apart from reading the
     * configured addresses. Each item: key, label, url, confirmed (bool).
     */
    public static function all() {
        return array(
            array( 'key' => 'sign_in', 'label' => 'Sign-in', 'url' => self::sign_in_url(), 'confirmed' => true ),
            array( 'key' => 'pairing', 'label' => 'Pairing', 'url' => TZSEM_AI_Pairing::endpoint(), 'confirmed' => true ),
            array( 'key' => 'plan_check', 'label' => 'Plan check', 'url' => class_exists( 'TZSEM_Central_Entitlements' ) ? TZSEM_Central_Entitlements::endpoint() : '', 'confirmed' => true ),
            array( 'key' => 'upgrade', 'label' => 'Subscribe or upgrade', 'url' => self::upgrade_url(), 'confirmed' => self::is_dedicated( 'upgrade' ) ),
            array( 'key' => 'billing', 'label' => 'Manage subscription', 'url' => self::billing_url(), 'confirmed' => self::is_dedicated( 'billing' ) ),
        );
    }

    private static function configured( $const, $hook ) {
        $own = self::own_value( $const, $hook );
        return '' !== $own ? $own : self::sign_in_url();
    }

    /** The constant, else the filter (given ''), when it is a valid https address; else ''. */
    private static function own_value( $const, $hook ) {
        $raw = '';
        if ( defined( $const ) ) {
            $raw = constant( $const );
        } elseif ( function_exists( 'apply_filters' ) ) {
            $raw = apply_filters( $hook, '' );
        }
        if ( ! is_string( $raw ) || ! TZSEM_AI_Pairing::valid_https_url( $raw ) ) { return ''; }
        return $raw;
    }
}
