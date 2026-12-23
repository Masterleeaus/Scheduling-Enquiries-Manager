<?php
/**
 * Titan Zero addresses the plugin shows or calls, kept in one place (issue #584, plugin side; trials #597).
 *
 * The site owner subscribes to Assistant or Agent Team, starts a trial and manages billing in Titan Zero, not in
 * WordPress: there is no billing engine and no trial logic or counter in the plugin (owner decision 2026-12-23 on
 * #597). The plan card links to Titan Zero and then reads the plan with the signed plan check
 * (TZSEM_Central_Entitlements, contract tzfd-entitlements/1).
 *
 * Addresses and where they come from:
 * - Sign-in (TZSEM_AI_Pairing::central_url()): https://titanzero.pro, owner decision 2026-12-13 (#533).
 * - Pairing (TZSEM_AI_Pairing::endpoint()): <sign-in>/api/tzfd/pair, owner decision on #456.
 * - Plan check (TZSEM_Central_Entitlements::endpoint()): <sign-in>/api/tzfd/entitlements.
 * - Upgrade: <sign-in>/app/front-desk/upgrade, with ?plan=assistant or ?plan=agent_team.
 * - Trial: <sign-in>/app/front-desk/trial, with ?plan=assistant or ?plan=agent_team.
 * - Connect: <sign-in>/app/front-desk/connect, which opens Settings > Front Desk in Titan Zero.
 *   These three are planned in Titan Zero PR 1301 (2026-12-23, not merged yet). Only these exact forms survive
 *   Titan Zero's sign-in, so no other query parameter is added.
 * - Manage subscription: NOT CONFIRMED by Titan Zero. Until it is, it opens the upgrade page without a plan.
 *
 * Each address can be replaced without a code change: the constants TZSEM_TITAN_ZERO_UPGRADE_URL,
 * TZSEM_TITAN_ZERO_TRIAL_URL, TZSEM_TITAN_ZERO_CONNECT_URL and TZSEM_TITAN_ZERO_BILLING_URL, or the filters
 * tzsem_titan_zero_upgrade_url, tzsem_titan_zero_trial_url, tzsem_titan_zero_connect_url and
 * tzsem_titan_zero_billing_url. Only https addresses with a host and no user name or password are used.
 *
 * Links are plain links the owner opens in their browser. Building them sends nothing from the site, and nothing
 * about the site (no site ID, company or plan state) is added to them, so a Free site still sends nothing.
 *
 * @package TZSEMScheduling
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-ai-pairing.php';

final class TZSEM_Titan_Zero_Links {
    const UPGRADE_PATH = '/app/front-desk/upgrade';
    const TRIAL_PATH   = '/app/front-desk/trial';
    const CONNECT_PATH = '/app/front-desk/connect';
    const PLANS        = array( 'assistant', 'agent_team' );

    /** Trial allowances Titan Zero gives and counts (owner decision 2026-12-23 on #597). Shown, never counted here. */
    const TRIAL_ASSISTANT_REQUESTS = 25;
    const TRIAL_TEAM_WORKFLOWS     = 10;

    /** Connected WordPress sites per business (Titan Zero decision 2026-12-23): before buying, Assistant, Agent Team. */
    const SITES_UNPAID     = 1;
    const SITES_ASSISTANT  = 3;
    const SITES_AGENT_TEAM = 10;

    private static $links = array(
        'upgrade' => array( 'TZSEM_TITAN_ZERO_UPGRADE_URL', 'tzsem_titan_zero_upgrade_url', self::UPGRADE_PATH ),
        'trial'   => array( 'TZSEM_TITAN_ZERO_TRIAL_URL', 'tzsem_titan_zero_trial_url', self::TRIAL_PATH ),
        'connect' => array( 'TZSEM_TITAN_ZERO_CONNECT_URL', 'tzsem_titan_zero_connect_url', self::CONNECT_PATH ),
        'billing' => array( 'TZSEM_TITAN_ZERO_BILLING_URL', 'tzsem_titan_zero_billing_url', '' ),
    );

    /** Titan Zero's sign-in address, or '' when the configured address is not valid. */
    public static function sign_in_url() {
        return TZSEM_AI_Pairing::central_url();
    }

    /** Subscribe or upgrade page, for one plan ('assistant' or 'agent_team') or none. */
    public static function upgrade_url( $plan = '' ) {
        return self::with_plan( self::base( 'upgrade' ), $plan );
    }

    /** Trial page, for one plan or none. Titan Zero runs and counts the trial. */
    public static function trial_url( $plan = '' ) {
        return self::with_plan( self::base( 'trial' ), $plan );
    }

    /** Titan Zero's Settings > Front Desk, where an owner or admin creates the site connection. */
    public static function connect_url() {
        return self::base( 'connect' );
    }

    /** Manage subscription. Not confirmed by Titan Zero: the upgrade page without a plan until it is. */
    public static function billing_url() {
        $own = self::own_value( 'billing' );
        return '' !== $own ? $own : self::upgrade_url();
    }

    /**
     * Every Titan Zero address the plugin uses, for the inventory and the issue. Each item: key, label, url, status
     * (confirmed, planned or not_confirmed).
     */
    public static function all() {
        return array(
            array( 'key' => 'sign_in', 'label' => 'Sign-in', 'url' => self::sign_in_url(), 'status' => 'confirmed' ),
            array( 'key' => 'pairing', 'label' => 'Pairing', 'url' => TZSEM_AI_Pairing::endpoint(), 'status' => 'confirmed' ),
            array( 'key' => 'plan_check', 'label' => 'Plan check', 'url' => class_exists( 'TZSEM_Central_Entitlements' ) ? TZSEM_Central_Entitlements::endpoint() : '', 'status' => 'confirmed' ),
            array( 'key' => 'upgrade', 'label' => 'Subscribe or upgrade', 'url' => self::upgrade_url(), 'status' => 'planned' ),
            array( 'key' => 'trial', 'label' => 'Free trial', 'url' => self::trial_url(), 'status' => 'planned' ),
            array( 'key' => 'connect', 'label' => 'Connect a site', 'url' => self::connect_url(), 'status' => 'planned' ),
            array( 'key' => 'billing', 'label' => 'Manage subscription', 'url' => self::billing_url(), 'status' => '' !== self::own_value( 'billing' ) ? 'confirmed' : 'not_confirmed' ),
        );
    }

    /** The configured address for a link, else sign-in plus its planned path; '' when sign-in is not valid. */
    private static function base( $which ) {
        $own = self::own_value( $which );
        if ( '' !== $own ) { return $own; }
        $sign_in = self::sign_in_url();
        return '' === $sign_in ? '' : $sign_in . self::$links[ $which ][2];
    }

    /** Adds ?plan= for a known plan when the address has no query of its own. */
    private static function with_plan( $url, $plan ) {
        if ( '' === $url || ! in_array( $plan, self::PLANS, true ) || false !== strpos( $url, '?' ) ) { return $url; }
        return $url . '?plan=' . $plan;
    }

    /** The constant, else the filter (given ''), when it is a valid https address; else ''. */
    private static function own_value( $which ) {
        list( $const, $hook ) = self::$links[ $which ];
        $raw = '';
        if ( defined( $const ) ) {
            $raw = constant( $const );
        } elseif ( function_exists( 'apply_filters' ) ) {
            $raw = apply_filters( $hook, '' );
        }
        if ( ! is_string( $raw ) || ! TZSEM_AI_Pairing::valid_https_url( $raw ) ) { return ''; }
        return rtrim( $raw, '/' );
    }
}
