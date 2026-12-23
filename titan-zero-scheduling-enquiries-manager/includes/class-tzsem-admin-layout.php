<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-request-value.php';


/**
 * Standalone Scheduling & Enquiries Manager administration presentation.
 * Native WordPress menus and page rendering need no other plugin.
 */
final class TZSEM_Admin_Layout {
    /** Versioned contract for optional Workspace companion plugins. */
    const EXTENSION_API_VERSION = 1;

    public static function register() {
        add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
        add_action( 'all_admin_notices', array( __CLASS__, 'official_brand_header' ), 0 );
        // Independent Scheduling & Enquiries Manager navigation is registered by TZSEM_Admin_Menu.
        // Do not duplicate its links in Workspace's module menu.
    }

    /** One official brand banner for all Scheduling & Enquiries Manager administration routes. */
    public static function official_brand_header() {
        static $rendered = false;
        if ( $rendered || ! self::is_scheduling_screen() || ! current_user_can( 'tz_sem_access' ) ) { return; }
        $rendered = true;
        $url = plugin_dir_url( dirname( __FILE__ ) ) . 'images/brand/branding/titan-zero-official-transparent.png';
        echo '<div class="tzsem-global-brand" role="banner"><img src="' . esc_url( $url ) . '" alt="' . esc_attr__( 'Titan Zero — Business Operating System', 'titan-zero-scheduling-enquiries-manager' ) . '" width="290" height="97" decoding="async"></div>';
    }

    /** True on any Scheduling & Enquiries Manager admin screen (the menu slug starts with tzsem, or is the Scheduling & Enquiries Manager slug). */
    public static function is_scheduling_screen() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( '' === $page ) { return false; }
        // The native Customers route is intentionally not prefixed tzsem.
        // Keep this explicit: do not apply Scheduling & Enquiries Manager branding to other plugins.
        if ( 'tz-customers' === $page ) { return true; }
        if ( 'tz_pipeline' === $page ) { return true; }
        return 0 === strpos( $page, 'tzsem' ) || 0 === strpos( $page, 'tz_sem_' ) || 0 === strpos( $page, 'titan-zero-scheduling-enquiries-manager' );
    }

    public static function body_class( $classes ) {
        return self::is_scheduling_screen() ? $classes . ' tzsem-screen' : $classes;
    }

    public static function enqueue() {
        if ( ! self::is_scheduling_screen() ) { return; }
        wp_register_style( 'tzsem-standalone-admin', false, array(), defined( 'TZSEM_VERSION' ) ? TZSEM_VERSION : null );
        wp_enqueue_style( 'tzsem-standalone-admin' );
        wp_add_inline_style( 'tzsem-standalone-admin', self::css() . "\n" . self::screen_css() );
        wp_enqueue_style( 'tzsem-admin-consolidated', plugin_dir_url( dirname( __FILE__ ) ) . 'css/tzsem-admin-consolidated.css', array( 'tzsem-standalone-admin' ), defined( 'TZSEM_VERSION' ) ? TZSEM_VERSION : null );
    }

    /** The sidebar section for the current screen. */
    /**
     * Page header for Scheduling & Enquiries Manager screens. Drawn by the shell: title, a one-line lead and the page actions.
     * $actions is trusted HTML built with esc_* functions by the caller, and is filtered here.
     */
    public static function header( $title, $lead = '', $actions = '', $brand = '' ) {
        echo '<div class="tzsem-page-head"><div><h1>';
        if ( class_exists( 'TZSEM_UI_Graphics' ) && '' !== TZSEM_UI_Graphics::brand_icon( $brand ) ) {
            echo wp_kses( TZSEM_UI_Graphics::icon_html( TZSEM_UI_Graphics::brand_icon( $brand ), 32 ), TZSEM_UI_Graphics::allowed_html() );
        }
        echo esc_html( $title ) . '</h1>';
        if ( '' !== $lead ) { echo '<p class="tzsem-lead">' . esc_html( $lead ) . '</p>'; }
        echo '</div>';
        if ( '' !== $actions ) { echo '<div class="tzsem-page-actions">' . wp_kses( $actions, self::allowed_actions() ) . '</div>'; }
        echo '</div>';
    }

    /** Tags allowed in the page-action HTML passed to header(): buttons and links only. */
    public static function allowed_actions() {
        $common = array( 'class' => true, 'id' => true, 'title' => true, 'role' => true, 'aria-label' => true, 'aria-hidden' => true, 'aria-current' => true );
        return array(
            'a'      => $common + array( 'href' => true, 'target' => true, 'rel' => true ),
            'button' => $common + array( 'type' => true, 'name' => true, 'value' => true, 'disabled' => true ),
            'span'   => $common,
        );
    }

    /**
     * Stat tile for a page, drawn by the shell. $accent is red, blue, amber, green or ink.
     * $sub is folded into the label, because the shell tile has one caption. $href may be '' for a plain tile.
     */
    public static function stat( $value, $label, $sub = '', $accent = 'red', $href = '' ) {
        $caption = trim( $label . ( '' !== $sub ? ' · ' . $sub : '' ) );
        $tile = '<span class="tzsem-stat-l">' . esc_html( $caption ) . '</span> <span class="tzsem-stat-n">' . esc_html( (string) $value ) . '</span>';
        if ( '' !== $href ) { echo '<a class="tzsem-stat-link" href="' . esc_url( $href ) . '">' . wp_kses_post( $tile ) . '</a>'; }
        else { echo '<div class="tzsem-stat-tile">' . wp_kses_post( $tile ) . '</div>'; }
    }

    /** Notice by key. Does nothing: notices stay WordPress-owned. */
    public static function notice( $key ) {
        // Notices remain WordPress-owned; do not depend on the suite shell.
    }

    /* ---------------------------------------------------------------
     * Shared stylesheet
     * ------------------------------------------------------------- */

    /** Scheduling & Enquiries Manager screen styles. Colours are the shared tokens from the shell (--tz-*); fallbacks are the dark palette. */
    public static function css() {
        return '/* Page header */
.tzsem-screen .tzsem-page { max-width:1180px; }
.tzsem-screen .tzsem-page > h1, .tzsem-screen .tzsem-page-head h1 { font-size:26px; font-weight:700; color:var(--tz-text,#f2f4f8); margin:0; padding:0; line-height:1.2; }
.tzsem-screen .tzsem-page-head { display:flex; flex-wrap:wrap; align-items:flex-start; justify-content:space-between; gap:12px 16px; margin:14px 0 18px; }
.tzsem-screen .tzsem-page-actions { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
.tzsem-screen .tzsem-lead { color:var(--tz-muted,#e0e6ef); font-size:14px; margin:4px 0 0; }

/* Cards and sections */
.tzsem-screen .tzsem-card { background:var(--tz-panel,#232834); border:1px solid var(--tz-border,#333a48); border-radius:10px; padding:18px 20px; margin:0 0 16px; box-shadow:0 1px 2px rgba(16,24,40,.04); }
.tzsem-screen .tzsem-card h2, .tzsem-screen .tzsem-card h3 { margin-top:0; }
.tzsem-screen .tzsem-card-head { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px 16px; margin:0 0 12px; }
.tzsem-screen .tzsem-card-head h2, .tzsem-screen .tzsem-card-head h3 { margin:0; font-size:16px; font-weight:600; color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-section-title { font-size:16px; font-weight:600; color:var(--tz-text,#f2f4f8); margin:20px 0 8px; }
.tzsem-screen .tzsem-muted { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-foot-card { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:12px 16px; }
.tzsem-screen .tzsem-foot-card p { margin:0; color:var(--tz-muted,#e0e6ef); }

/* Buttons: primary is brand red, secondary is white with a light border */
.tzsem-screen .tzsem-btn { display:inline-flex; align-items:center; gap:6px; min-height:34px; line-height:32px; padding:0 14px; border-radius:8px; border:1px solid var(--tz-border,#333a48); background:var(--tz-panel,#232834); color:var(--tz-text,#f2f4f8); text-decoration:none; font-size:13px; font-weight:500; cursor:pointer; vertical-align:middle; box-sizing:border-box; }
.tzsem-screen .tzsem-btn:hover, .tzsem-screen .tzsem-btn:focus { border-color:var(--tz-accent,#E31B23); color:var(--tz-accent,#E31B23); }
.tzsem-screen .tzsem-btn-primary, .tzsem-screen .button-primary, .tzsem-screen input[type="submit"].button-primary { background:var(--tz-accent,#E31B23) !important; border-color:var(--tz-accent,#E31B23) !important; color:var(--tz-on-accent,#fff) !important; box-shadow:none !important; text-shadow:none; }
.tzsem-screen .tzsem-btn-primary:hover, .tzsem-screen .tzsem-btn-primary:focus, .tzsem-screen .button-primary:hover, .tzsem-screen .button-primary:focus { background:var(--tz-accent-hover,#B81219) !important; border-color:var(--tz-accent-hover,#B81219) !important; color:var(--tz-on-accent,#fff) !important; }
.tzsem-screen .tzsem-btn-secondary { background:var(--tz-panel,#232834); }
.tzsem-screen .tzsem-btn-danger { color:var(--tz-accent,#E31B23); border-color:var(--tz-accent,#E31B23); background:var(--tz-panel,#232834); }
.tzsem-screen .tzsem-btn-danger:hover { background:var(--tz-accent,#E31B23); color:var(--tz-on-accent,#fff); }
.tzsem-screen .tzsem-btn[aria-current="page"] { background:var(--tz-accent,#E31B23); border-color:var(--tz-accent,#E31B23); color:var(--tz-on-accent,#fff); }
.tzsem-screen .tzsem-actions { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin:12px 0; }

/* Forms: two columns on wide screens, one column on phones */
.tzsem-screen .tzsem-form-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px 18px; }
.tzsem-screen .tzsem-form-grid .tzsem-full { grid-column:1 / -1; }
.tzsem-screen .tzsem-form-grid label { display:block; font-weight:600; margin:0 0 4px; color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-form-grid input[type="text"], .tzsem-screen .tzsem-form-grid input[type="email"], .tzsem-screen .tzsem-form-grid input[type="tel"],
.tzsem-screen .tzsem-form-grid input[type="number"], .tzsem-screen .tzsem-form-grid select, .tzsem-screen .tzsem-form-grid textarea { width:100%; max-width:none; }
.tzsem-screen .tzsem-form-grid .description { color:var(--tz-muted,#e0e6ef); margin:4px 0 0; }
@media screen and (max-width:782px) { .tzsem-screen .tzsem-form-grid { grid-template-columns:1fr; } }

/* Legacy and native controls need explicit high-contrast colors on the dark Scheduling & Enquiries Manager canvas. */
.tzsem-screen #wpbody-content .wrap { color:var(--tz-text,#f2f4f8); }
.tzsem-screen #wpbody-content .wrap label, .tzsem-screen #wpbody-content .wrap legend { color:var(--tz-text,#f2f4f8) !important; opacity:1 !important; }
.tzsem-screen #wpbody-content .wrap p, .tzsem-screen #wpbody-content .wrap .description { color:#d4d9e2 !important; opacity:1 !important; }
.tzsem-screen #wpbody-content .wrap small, .tzsem-screen #wpbody-content .wrap .tzsemappsoft, .tzsem-screen #wpbody-content .wrap .tzsem-step *:not(i) { color:var(--tz-muted,#e0e6ef) !important; opacity:1 !important; }
.tzsem-screen #wpbody-content .wrap .notice-success p, .tzsem-screen #wpbody-content .wrap .notice-error p, .tzsem-screen #wpbody-content .wrap .notice-warning p { color:var(--tz-text,#edf7ff) !important; }
.tzsem-screen #wpbody-content .wrap .notice-info p { color:var(--tz-text,#f2f4f8) !important; }
.tzsem-screen #wpbody-content .wrap fieldset { border-color:#737e92 !important; }
.tzsem-screen #wpbody-content .wrap input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not([type="submit"]):not([type="button"]),
.tzsem-screen #wpbody-content .wrap select, .tzsem-screen #wpbody-content .wrap textarea {
    background:var(--tz-field,#10294b) !important; color:var(--tz-text,#edf7ff) !important; border-color:var(--tz-border,#284867) !important; opacity:1 !important; color-scheme:dark;
}
.tzsem-screen #wpbody-content .wrap select option { background:var(--tz-field,#10294b) !important; color:var(--tz-text,#edf7ff) !important; }
.tzsem-screen #wpbody-content .wrap input::placeholder, .tzsem-screen #wpbody-content .wrap textarea::placeholder { color:var(--tz-muted,#b5c8dc) !important; opacity:1 !important; }
.tzsem-screen #wpbody-content .wrap input:disabled, .tzsem-screen #wpbody-content .wrap select:disabled, .tzsem-screen #wpbody-content .wrap textarea:disabled {
    background:#f0f0f1 !important; color:#50575e !important; border-color:#8c8f94 !important; opacity:1 !important;
}

/* Filter bar: search, selects and buttons on one row */
.tzsem-screen .tzsem-filters { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin:0 0 12px; }
.tzsem-screen .tzsem-filters input[type="search"], .tzsem-screen .tzsem-filters select { border:1px solid var(--tz-border,#333a48); border-radius:8px; min-height:34px; background:var(--tz-panel,#232834); font-size:13px; box-sizing:border-box; }
.tzsem-screen .tzsem-filters input[type="search"] { min-width:min(280px,100%); }
.tzsem-screen .tzsem-filters .tzsem-filter-spacer { flex:1; }

/* Tabs: underlined, active tab in brand red */
.tzsem-screen .nav-tab-wrapper, .tzsem-screen .tzsem-tabs { border-bottom:1px solid var(--tz-border,#333a48); margin:0 0 16px; padding:0; display:flex; flex-wrap:wrap; gap:4px 22px; }
.tzsem-screen .nav-tab-wrapper .nav-tab, .tzsem-screen .tzsem-tabs a { color:var(--tz-muted,#e0e6ef); background:transparent; border:0; border-bottom:2px solid transparent; margin:0 0 -1px; padding:8px 2px 10px; font-size:14px; text-decoration:none; }
.tzsem-screen .nav-tab-wrapper .nav-tab:hover, .tzsem-screen .tzsem-tabs a:hover { color:var(--tz-accent,#E31B23); }
.tzsem-screen .nav-tab-wrapper .nav-tab-active, .tzsem-screen .nav-tab-wrapper .nav-tab-active:hover, .tzsem-screen .tzsem-tabs a.is-active { color:var(--tz-accent,#E31B23); border-bottom-color:var(--tz-accent,#E31B23); font-weight:600; background:transparent; }

/* Tables: scroll sideways on small screens rather than squashing */
.tzsem-screen .tzsem-table-wrap { overflow-x:auto; padding:0; }
.tzsem-screen .tzsem-table { border:0; box-shadow:none; width:100%; margin:0; }
.tzsem-screen .tzsem-table th, .tzsem-screen .tzsem-table td { text-align:left; }
.tzsem-screen .tzsem-cell-clip { display:inline-block; max-width:200px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; vertical-align:middle; }
.tzsem-screen .tzsem-table thead th { font-size:11px; letter-spacing:.06em; text-transform:uppercase; color:var(--tz-muted,#e0e6ef); font-weight:600; background:var(--tz-panel,#232834); border-bottom:1px solid var(--tz-border,#333a48); padding:10px 12px; }
.tzsem-screen .tzsem-table td { padding:12px; vertical-align:middle; }
.tzsem-screen .tzsem-table tbody tr:nth-child(odd) td { background:var(--tz-panel,#232834); }
.tzsem-screen .tzsem-table tbody tr:nth-child(even) td { background:var(--tz-field,#1f232d); }
.tzsem-screen .tzsem-table a.tzsem-open { color:var(--tz-accent,#E31B23); font-weight:500; text-decoration:none; }
.tzsem-screen .tzsem-pager { display:flex; justify-content:flex-end; gap:6px; align-items:center; margin:12px 0 0; color:var(--tz-muted,#e0e6ef); font-size:13px; }

/* Status badges and booking chips */
.tzsem-screen .tzsem-badge, .tzsem-screen .tzsem-chip { display:inline-block; border-radius:999px; padding:1px 9px; font-size:12px; line-height:19px; font-weight:500; white-space:nowrap; text-decoration:none; background:var(--tz-field,#1f232d); color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-badge-confirmed, .tzsem-screen .tzsem-chip-confirmed, .tzsem-screen .tzsem-badge-accepted, .tzsem-screen .tzsem-badge-active, .tzsem-screen .tzsem-badge-published, .tzsem-screen .tzsem-badge-available { background:#e6f6ec; color:#17693a; }
.tzsem-screen .tzsem-badge-pending, .tzsem-screen .tzsem-chip-pending, .tzsem-screen .tzsem-badge-awaiting, .tzsem-screen .tzsem-badge-followup, .tzsem-screen .tzsem-badge-warn { background:#fff4dc; color:#8a5300; }
.tzsem-screen .tzsem-badge-sent, .tzsem-screen .tzsem-badge-attended, .tzsem-screen .tzsem-chip-attended, .tzsem-screen .tzsem-badge-admin { background:#e8f0fb; color:#1f4f8f; }
.tzsem-screen .tzsem-badge-declined, .tzsem-screen .tzsem-badge-cancelled-red, .tzsem-screen .tzsem-badge-live { background:#fde8e9; color:#b3202a; }
.tzsem-screen .tzsem-badge-draft, .tzsem-screen .tzsem-badge-cancelled, .tzsem-screen .tzsem-chip-cancelled, .tzsem-screen .tzsem-badge-expired, .tzsem-screen .tzsem-badge-other, .tzsem-screen .tzsem-chip-other { background:var(--tz-field,#1f232d); color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-badge-cancelled, .tzsem-screen .tzsem-chip-cancelled { text-decoration:line-through; }
.tzsem-screen .tzsem-badge-live { font-weight:700; letter-spacing:.04em; }

/* Calendar */
.tzsem-screen .tzsem-cal-toolbar { display:flex; flex-wrap:wrap; gap:10px 16px; align-items:center; margin:0 0 14px; min-width:0; max-width:100%; }
.tzsem-screen .tzsem-cal-nav { display:flex; flex-wrap:wrap; gap:6px; align-items:center; min-width:0; max-width:100%; }
.tzsem-screen .tzsem-cal-title { margin-left:8px; font-size:16px; font-weight:600; color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-cal-views { display:flex; flex-wrap:wrap; gap:0; max-width:100%; }
.tzsem-screen .tzsem-cal-views .tzsem-btn { border-radius:0; margin-left:-1px; }
.tzsem-screen .tzsem-cal-views .tzsem-btn:first-child { border-radius:8px 0 0 8px; margin-left:0; }
.tzsem-screen .tzsem-cal-views .tzsem-btn:last-child { border-radius:0 8px 8px 0; }
.tzsem-screen .tzsem-cal-filter { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin:0; }
.tzsem-screen .tzsem-cal-scroll { overflow-x:auto; padding:0; background:var(--tz-panel,#232834); border:1px solid var(--tz-border,#333a48); border-radius:10px; }
.tzsem-screen .tzsem-cal-grid { border-collapse:collapse; width:100%; min-width:640px; table-layout:fixed; }
.tzsem-screen .tzsem-cal-grid th, .tzsem-screen .tzsem-cal-grid td { border:1px solid #eef0f3; vertical-align:top; padding:6px; text-align:left; }
.tzsem-screen .tzsem-cal-grid th { background:var(--tz-field,#1f232d); font-size:12px; color:var(--tz-muted,#e0e6ef); font-weight:600; }
.tzsem-screen .tzsem-cal-grid th a { color:inherit; text-decoration:none; }
.tzsem-screen .tzsem-cal-week td { height:180px; }
.tzsem-screen .tzsem-cal-month td { height:104px; }
.tzsem-screen .tzsem-cal-out { background:var(--tz-field,#1f232d); }
.tzsem-screen .tzsem-cal-out .tzsem-cal-daynum { color:var(--tz-muted,#e0e6ef); }
/* Today uses the brand cyan, not the old dark red (issue #179). */
.tzsem-screen .tzsem-cal-today { background:#0c2c3c; }
.tzsem-screen .tzsem-cal-today .tzsem-cal-daynum, .tzsem-screen th.tzsem-cal-today a { color:var(--tz-accent,#00cfe8); font-weight:700; }
.tzsem-screen .tzsem-cal-daynum { display:inline-block; font-weight:600; color:var(--tz-text,#f2f4f8); text-decoration:none; margin-bottom:4px; }
.tzsem-screen .tzsem-cal-grid .tzsem-chip { display:block; max-width:100%; overflow:hidden; text-overflow:ellipsis; margin:0 0 4px; border-radius:6px; padding:3px 8px; }
.tzsem-screen .tzsem-cal-more { display:block; font-size:12px; color:var(--tz-accent,#00cfe8); }
/* Service-type colours: one slot per TZSEM_Booking_View::service_colour_slot() value (eight slots). Each pair meets 4.5:1. */
.tzsem-screen .tzsem-svc-1 { background:#e8f0fb !important; color:#1f4f8f !important; }
.tzsem-screen .tzsem-svc-2 { background:#e6f6ec !important; color:#17693a !important; }
.tzsem-screen .tzsem-svc-3 { background:#fff4dc !important; color:#8a5300 !important; }
.tzsem-screen .tzsem-svc-4 { background:#f1e9fb !important; color:#5b2d9b !important; }
.tzsem-screen .tzsem-svc-5 { background:#fde8ec !important; color:#9b1c3a !important; }
.tzsem-screen .tzsem-svc-6 { background:#e3f7f9 !important; color:#0e5f6b !important; }
.tzsem-screen .tzsem-svc-7 { background:#fdeee3 !important; color:#8f3f0f !important; }
.tzsem-screen .tzsem-svc-8 { background:#eceff3 !important; color:#374151 !important; }
/* Narrow screens: the grid keeps its width and scrolls sideways, so a hint says so. */
.tzsem-screen .tzsem-cal-hint { display:none; font-size:12px; color:var(--tz-muted,#e0e6ef); margin:0 0 8px; }
@media screen and (max-width:782px) {
  .tzsem-screen .tzsem-cal-title { margin-left:0; width:100%; }
  .tzsem-screen .tzsem-cal-hint { display:block; }
  .tzsem-screen .tzsem-cal-toolbar, .tzsem-screen .tzsem-cal-right { width:100%; }
  .tzsem-screen .tzsem-cal-filter select { max-width:100%; }
}

/* Customer details and search */
.tzsem-screen .tzsem-dl { display:grid; grid-template-columns:minmax(120px,max-content) 1fr; gap:8px 18px; margin:0; }
.tzsem-screen .tzsem-dl > span:nth-child(odd) { color:var(--tz-muted,#e0e6ef); font-size:13px; padding-top:2px; }
.tzsem-screen .tzsem-dl > span:nth-child(even) { color:var(--tz-text,#f2f4f8); word-break:break-word; }
.tzsem-screen .tzsem-search { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin:0; }
.tzsem-screen .tzsem-search input[type="search"] { min-width:min(320px,100%); }
.tzsem-screen .tzsem-actions form { margin:0; }
@media screen and (max-width:782px) { .tzsem-screen .tzsem-dl { grid-template-columns:1fr; gap:2px 0; } .tzsem-screen .tzsem-dl > span:nth-child(odd) { padding-top:8px; } }

/* Stat tiles: label, number, then a short line. Accent colour on the left edge. */
.tzsem-screen .tzsem-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:12px; margin:0 0 16px; }
.tzsem-screen .tzsem-stat { display:flex; flex-direction:column; background:var(--tz-panel,#232834); border:1px solid var(--tz-border,#333a48); border-left:4px solid var(--tz-accent,#E31B23); border-radius:10px; padding:14px 16px; color:inherit; text-decoration:none; transition:border-color .15s, box-shadow .15s; }
.tzsem-screen .tzsem-stat--blue { border-left-color:#2563eb; }
.tzsem-screen .tzsem-stat--amber { border-left-color:#d97706; }
.tzsem-screen .tzsem-stat--green { border-left-color:#16a34a; }
.tzsem-screen .tzsem-stat--ink { border-left-color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-stat-l { order:0; font-size:12px; color:var(--tz-muted,#e0e6ef); text-transform:uppercase; letter-spacing:.05em; font-weight:600; }
.tzsem-screen .tzsem-stat-n { order:1; font-size:28px; font-weight:700; line-height:1.2; color:var(--tz-text,#f2f4f8); margin:6px 0 2px; }
.tzsem-screen .tzsem-stat-s { order:2; font-size:12px; color:var(--tz-muted,#e0e6ef); }
.tzsem-screen a.tzsem-stat:hover, .tzsem-screen a.tzsem-stat:focus { border-color:var(--tz-accent,#E31B23); box-shadow:0 2px 8px rgba(227,27,35,.12); color:inherit; }
.tzsem-screen a.tzsem-stat:hover .tzsem-stat-n { color:var(--tz-accent,#E31B23); }

/* Dashboard notices: one button per line on phones and in a row on wider screens */
.tzsem-screen .tzsem-notice-actions { display:flex; flex-wrap:wrap; gap:8px; margin:8px 0 4px; }
.tzsem-screen .tzsem-notice-actions .button { margin:0; }
.tzsem-screen .tzsem-notice p { margin:6px 0; }
.tzsem-screen .tzsem-live { display:inline-block; background:#fde8e9; color:#b3202a; font-size:11px; font-weight:700; letter-spacing:.06em; border-radius:999px; padding:1px 8px; }
.tzsem-screen .tzsem-bar { height:6px; background:var(--tz-field,#1f232d); border-radius:999px; overflow:hidden; }
.tzsem-screen .tzsem-bar > span { display:block; height:100%; background:var(--tz-accent,#E31B23); border-radius:999px; }

/* Dashboard: welcome card, two columns, activity and quick actions */
.tzsem-screen .tzsem-welcome { display:flex; flex-wrap:wrap; align-items:flex-start; justify-content:space-between; gap:12px 20px; }
.tzsem-screen .tzsem-welcome-main { flex:1 1 360px; min-width:0; }
.tzsem-screen .tzsem-welcome h2 { font-size:20px; font-weight:700; color:var(--tz-text,#f2f4f8); margin:0 0 4px; }
.tzsem-screen .tzsem-welcome .tzsem-bar { max-width:520px; margin:12px 0 4px; }
.tzsem-screen .tzsem-progress-text { margin:0 0 10px; font-size:13px; }
.tzsem-screen .tzsem-steps { list-style:none; margin:0; padding:0; display:grid; grid-template-columns:repeat(auto-fill,minmax(230px,1fr)); gap:6px 16px; font-size:13px; color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-steps li { padding-left:22px; position:relative; }
.tzsem-screen .tzsem-steps li::before { content:""; position:absolute; left:0; top:5px; width:12px; height:12px; border-radius:50%; border:1.5px solid #c3c6cc; box-sizing:border-box; }
.tzsem-screen .tzsem-steps li.is-done { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-steps li.is-done::before { background:#16a34a; border-color:#16a34a; }
.tzsem-screen .tzsem-welcome-action { flex:0 0 auto; }
.tzsem-screen .tzsem-dash-grid { display:grid; grid-template-columns:minmax(0,1fr) 320px; gap:16px; align-items:start; }
.tzsem-screen .tzsem-dash-grid > .tzsem-card { margin:0; }
.tzsem-screen .tzsem-side-col { display:flex; flex-direction:column; gap:16px; }
.tzsem-screen .tzsem-side-col > .tzsem-card { margin:0; }
@media screen and (max-width:960px) { .tzsem-screen .tzsem-dash-grid { grid-template-columns:minmax(0,1fr); } .tzsem-screen .tzsem-dash-grid > * { min-width:0; } }
.tzsem-screen .tzsem-activity { list-style:none; margin:0 0 6px; padding:0; }
.tzsem-screen .tzsem-activity li { padding:10px 0; border-bottom:1px solid #eef0f3; display:flex; flex-direction:column; gap:1px; font-size:13px; }
.tzsem-screen .tzsem-activity li:last-child { border-bottom:0; }
.tzsem-screen .tzsem-activity span, .tzsem-screen .tzsem-activity small { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-activity small { font-size:12px; }
.tzsem-screen .tzsem-quick { display:flex; flex-wrap:wrap; gap:8px; margin-top:12px; }

/* Shared card pieces */
.tzsem-screen .tzsem-card-title { font-size:16px; font-weight:600; color:var(--tz-text,#f2f4f8); margin:0 0 4px; }
.tzsem-screen .tzsem-card-title .tzsem-badge { margin-left:6px; vertical-align:middle; }
.tzsem-screen .tzsem-tip { margin:0; color:var(--tz-muted,#e0e6ef); font-size:13px; }
.tzsem-screen .tzsem-tip strong { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-list-head { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px 16px; }
.tzsem-screen .tzsem-banner { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:12px 16px; margin-bottom:16px; }
.tzsem-screen .tzsem-banner p { margin:4px 0 0; }
.tzsem-screen .tzsem-banner-warn { border-left:4px solid #d97706; background:#fffaf0; }

/* Calendar toolbar: navigation on the left, filter, views and manage on the right */
.tzsem-screen .tzsem-cal-toolbar { justify-content:space-between; }
.tzsem-screen .tzsem-cal-right { display:flex; flex-wrap:wrap; gap:10px; align-items:center; }
.tzsem-screen .tzsem-cal-step { min-width:34px; text-align:center; font-size:16px; line-height:30px; padding:0; }
.tzsem-screen .tzsem-cal-filter select { min-height:34px; border:1px solid var(--tz-border,#333a48); border-radius:8px; background:var(--tz-panel,#232834); }
.tzsem-screen .tzsem-cal-more { border-style:dashed; }
/* Dark content area: the page, top bar and banner use the sidebar colour; cards and fields sit one step lighter */
.tzsem-screen .tzsem-card, .tzsem-screen .tzsem-stat, .tzsem-screen .tzsem-cal-scroll { background:var(--tz-panel,#232834); }
.tzsem-screen input[type="text"], .tzsem-screen input[type="search"], .tzsem-screen input[type="email"], .tzsem-screen input[type="tel"],
.tzsem-screen input[type="number"], .tzsem-screen input[type="date"], .tzsem-screen input[type="time"], .tzsem-screen input[type="password"],
.tzsem-screen select, .tzsem-screen textarea { background:var(--tz-field,#1f232d); color:var(--tz-text,#f2f4f8); border-color:var(--tz-border,#333a48); }
.tzsem-screen input::placeholder, .tzsem-screen textarea::placeholder { color:var(--tz-muted,#e0e6ef); opacity:1; }
.tzsem-screen .description, .tzsem-screen .tzsem-muted, .tzsem-screen .tzsem-lead { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-btn-secondary { background:var(--tz-panel,#232834); color:var(--tz-text,#f2f4f8); border-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-round { background:var(--tz-panel,#232834); color:var(--tz-text,#f2f4f8); border-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-table thead th { background:var(--tz-field,#1f232d); color:var(--tz-muted,#e0e6ef); border-bottom-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-table td, .tzsem-screen .tzsem-table th { border-color:var(--tz-border,#333a48); }
/* Add-ons, Help and the publish wizard: the same dark surfaces as the rest of Scheduling & Enquiries Manager */
.tzsem-screen .tzsemad-ad-page { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsemad-ad-sub, .tzsem-screen .tzsemad-ad-sechead p, .tzsem-screen .tzsemad-ad-tile p, .tzsem-screen .tzsemad-ad-row p, .tzsem-screen .tzsemad-ad-foot, .tzsem-screen .tzsemad-ad-subnote { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsemad-ad-head h1, .tzsem-screen .tzsemad-ad-sechead h2, .tzsem-screen .tzsemad-ad-tile h3, .tzsem-screen .tzsemad-ad-row h3 { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsemad-ad-card, .tzsem-screen .tzsemad-ad-tile, .tzsem-screen .tzsemad-addon-details { background:var(--tz-panel,#232834); border-color:var(--tz-border,#333a48); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsemad-ad-tile.tzsemad-is-off { background:var(--tz-field,#1f232d); }
.tzsem-screen .tzsemad-ad-row { border-top-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsemad-pill { background:rgba(59,130,246,.18); color:#93c5fd; }
.tzsem-screen .tzsemad-pill-on { background:rgba(34,197,94,.16); color:#86efac; }
.tzsem-screen .tzsemad-pill-off, .tzsem-screen .tzsemad-pill-muted, .tzsem-screen .tzsemad-ad-badge { background:var(--tz-field,#1f232d); color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsemad-slider { background:#4a5366; }
.tzsem-screen .tzsemad-ad-back { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsemad-addon-details summary { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-help-wrap h2 { color:var(--tz-text,#f2f4f8); border-bottom-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-help-search, .tzsem-screen .tzsem-help-section { background:var(--tz-panel,#232834); border-color:var(--tz-border,#333a48); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-help-search label, .tzsem-screen .tzsem-help-item summary { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-help-empty { color:#fca5a5; }
.tzsem-screen .tzsem-help-item { border-bottom-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-help-item code { background:var(--tz-field,#1f232d); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-help-footer { border-top-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-pwizard .tzsem-section-container { background:var(--tz-panel,#232834); border-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-wp-pagination { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-wp-pagination .pagination-links .button { background:var(--tz-panel,#232834); border-color:var(--tz-border,#333a48); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-wp-pagination .pagination-links .button.disabled { background:var(--tz-field,#1f232d); color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-wp-pagination .pagination-links .button:hover:not(.disabled) { background:var(--tz-field,#1f232d); border-color:var(--tz-accent,#E31B23); color:var(--tz-accent,#E31B23); }
.tzsem-screen .tzsem-wp-pagination .paging-input input { background:var(--tz-field,#1f232d); color:var(--tz-text,#f2f4f8); border-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-banner-warn { background:rgba(217,119,6,.12); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-activity li { border-bottom-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-steps li::before { border-color:#4a5366; }
.tzsem-screen .tzsem-statssection-container, .tzsem-screen .tzsem-orderssection-container, .tzsem-screen .tzsem-graphs { background:var(--tz-panel,#232834); border-color:var(--tz-border,#333a48); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-statssection-header, .tzsem-screen .tz_sem_field_header, .tzsem-screen .tzsem-breadcrumb { background:var(--tz-field,#1f232d); color:var(--tz-text,#f2f4f8); border-color:var(--tz-border,#333a48); }
.tzsem-screen .tzsem-orders-list thead { background:var(--tz-field,#1f232d); }
.tzsem-screen #tzsem_table_form tr, .tzsem-screen #tzsem_table_form td.tzsemmessage { background:var(--tz-panel,#232834); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .widefat, .tzsem-screen .wp-list-table { background:var(--tz-panel,#232834); color:var(--tz-text,#f2f4f8); border-color:var(--tz-border,#333a48); }
.tzsem-screen .widefat th, .tzsem-screen .widefat td { border-color:var(--tz-border,#333a48); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .widefat thead th, .tzsem-screen .widefat tfoot th { background:var(--tz-field,#1f232d); color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .widefat tr.alternate, .tzsem-screen .widefat tr.alternate td, .tzsem-screen .widefat tr:hover td { background:var(--tz-field,#1f232d); }
.tzsem-screen .notice:not(.notice-error):not(.notice-success), .tzsem-screen .notice-info { background:var(--tz-panel,#232834); color:var(--tz-text,#f2f4f8); }
.tzsem-screen .notice-info p { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-wizard-body { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-wizard-body h2, .tzsem-screen .tzsem-wizard-body h3, .tzsem-screen .tzsem-wizard-body label { color:var(--tz-text,#f2f4f8); }
.tzsem-screen .tzsem-wizard-body p, .tzsem-screen .tzsem-wizard-body .description { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-setup-flow { background:transparent; }
.tzsem-screen h1, .tzsem-screen h2, .tzsem-screen h3, .tzsem-screen h4, .tzsem-screen .wrap h2, .tzsem-screen .form-table th, .tzsem-screen label { color:var(--tz-text,#f2f4f8); }
.tzsem-screen p { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .wp-admin table.wp-list-table, .tzsem-screen table.wp-list-table.widefat, .tzsem-screen table.widefat.tzsem-orders-list { background:var(--tz-panel,#232834); color:var(--tz-text,#f2f4f8); }
.tzsem-screen table.widefat.striped > tbody > tr:nth-child(odd), .tzsem-screen table.widefat.striped > tbody > tr:nth-child(odd) > th { background:var(--tz-field,#1f232d); }
.tzsem-screen table.widefat.striped > tbody > tr:nth-child(even) > td, .tzsem-screen table.widefat.striped > tbody > tr:nth-child(even) > th { background:var(--tz-panel,#232834); }
.tzsem-screen table.widefat tbody tr.tz_sem_cancelled td { color:var(--tz-muted,#e0e6ef); }
.tzsem-screen #wpbody-content table.widefat, .tzsem-screen #wpbody-content table.wp-list-table { background-color:var(--tz-panel,#232834) !important; color:var(--tz-text,#f2f4f8); }
.tzsem-screen #wpbody-content table.widefat thead th, .tzsem-screen #wpbody-content table.widefat tfoot th { background-color:var(--tz-field,#1f232d) !important; color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tablenav, .tzsem-screen .tablenav .tablenav-pages { background:transparent; color:var(--tz-muted,#e0e6ef); }
.tzsem-screen .tzsem-adintsection-container, .tzsem-screen .tzsemnoprint.tablenav { background:var(--tz-panel,#232834) !important; color:var(--tz-text,#f2f4f8); border-color:var(--tz-border,#333a48); }
.tzsem-screen #wpbody-content table.widefat tbody + tfoot td, .tzsem-screen #wpbody-content .tzsem-orders-list td[colspan] { background-color:var(--tz-panel,#232834) !important; }
.tzsem-screen #wpbody-content table.widefat tr.tzsem-orders-empty td, .tzsem-screen #wpbody-content .tzsem-orders-list tr.no-items td { background-color:var(--tz-panel,#232834) !important; }
.tzsem-screen .tzsem-setup-flow img, .tzsem-screen .tzsem-workflow img { border:1px solid var(--tz-border,#333a48); }
/* Narrow screens (#558 screen check): long button labels wrap instead of running off the page, and wide
   report tables scroll sideways inside the page. WordPress list tables keep their own stacked layout. */
@media screen and (max-width:600px) {
  .tzsem-screen #wpbody-content .button { white-space:normal; height:auto; max-width:100%; text-align:center; }
  .tzsem-screen #wpbody-content table.widefat:not(.wp-list-table) { display:block; max-width:100%; overflow-x:auto; }
}';
    }


    /**
     * Styles for individual Workspace screens (publish wizard, bookings list, add-ons, help). They are added
     * to the admin stylesheet with the shared styles, so no style element is printed in a page body.
     */
    public static function screen_css() {
        return <<<'CSS'
/* Publish a booking form (scoped to the wrapper in tzsem-publish-wizzard.inc.php) */
.tzsem-pwizard .tzsem-buttons-container{margin:1em 1em 1em 0;}
.tzsem-pwizard .tzsem-return-link{float:right;}
.tzsem-pwizard .tzsem-mssg{margin-left:0 !important; }
.tzsem-pwizard .tzsem-section-container {
	border: 1px solid #e6e6e6;
	padding:0px;
	border-radius: 3px;
	-webkit-box-flex: 1;
	flex: 1;
	margin: 1em 1em 1em 0;
	min-width: 200px;
	background: #ffffff;
	position:relative;
}
.tzsem-pwizard .tzsem-section{padding:20px;display:none;}
.tzsem-pwizard .tzsem-section label{font-weight:600;}
.tzsem-pwizard .tzsem-section-active{display:block;}

.tzsem-pwizard .tzsem-row{display:none;}
.tzsem-pwizard .tzsem-section table td,
.tzsem-pwizard .tzsem-section table th{padding-left:0;padding-right:0;}
.tzsem-pwizard .tzsem-section select,
.tzsem-pwizard .tzsem-section input[type="text"]{width:100%;}

.tzsem-pwizard .tzsemmvcontainer { font-size:16px !important; }
/* Bookings list pagination */
            /* Force exact standard WordPress List Table pagination styling to override plugin conflicts */
            .tzsem-wp-pagination { float: right; display: flex; align-items: center; margin-top: 3px; color: #3c434a; font-size: 13px; }
            .tzsem-wp-pagination .displaying-num { margin-right: 7px; }
            .tzsem-wp-pagination .pagination-links { display: flex; align-items: center; }
            .tzsem-wp-pagination .pagination-links .button { 
                margin: 0 2px; 
                padding: 0 4px; 
                min-width: 30px; 
                min-height: 30px; 
                line-height: 28px; 
                text-align: center; 
                display: inline-block;
                box-sizing: border-box;
                border: 1px solid #8c8f94;
                border-radius: 3px;
                background: #f6f7f7;
                color: #2271b1;
                text-decoration: none;
                font-weight: normal;
            }
            .tzsem-wp-pagination .pagination-links .button.disabled { border-color: #dcdcde; color: #a7aaad; background: #f6f7f7; cursor: default; }
            .tzsem-wp-pagination .pagination-links .button:hover:not(.disabled) { background: #f0f0f1; border-color: #0a4b78; color: #0a4b78; }
            .tzsem-wp-pagination .paging-input { margin: 0 4px; display: inline-flex; align-items: center; }
            .tzsem-wp-pagination .paging-input input { width: 40px !important; margin: 0 4px; text-align: center; border: 1px solid #8c8f94; border-radius: 3px; line-height: 2; min-height: 30px; padding: 0 4px; color: #2c3338; }
        
/* Add-ons */
	.tzsemad-ad-page { max-width: 1100px; margin: 12px 20px 40px 0; color: #1d2327; }
	.tzsemad-ad-head { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
	.tzsemad-ad-head h1 { margin: 0 0 4px; font-size: 26px; }
	.tzsemad-ad-sub { margin: 0; color: #50575e; }
	.tzsemad-ad-card { background: #fff; border: 1px solid #dcdcde; border-radius: 10px; padding: 20px; margin: 0 0 18px; }
	.tzsemad-ad-sechead { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 10px; margin-bottom: 14px; }
	.tzsemad-ad-sechead h2 { margin: 0 0 4px; font-size: 18px; }
	.tzsemad-ad-sechead p { margin: 0; color: #50575e; }
	.tzsemad-pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; background: #e8f0fe; color: #1a4fa0; white-space: nowrap; }
	.tzsemad-pill-on { background: #e7f6ec; color: #17653a; }
	.tzsemad-pill-off { background: #f0f0f1; color: #50575e; }
	.tzsemad-pill-muted { background: #f0f0f1; color: #646970; }
	.tzsemad-ad-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 14px; }
	.tzsemad-ad-tile { border: 1px solid #dcdcde; border-radius: 10px; padding: 16px; display: flex; flex-direction: column; gap: 10px; background: #fff; }
	.tzsemad-ad-tile.tzsemad-is-off { background: #fafafa; }
	.tzsemad-ad-tile-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
	.tzsemad-ad-tile h3 { margin: 0; font-size: 15px; line-height: 1.3; }
	.tzsemad-ad-tile p { margin: 0; color: #50575e; font-size: 13px; line-height: 1.5; }
	.tzsemad-ad-badges { display: flex; flex-wrap: wrap; gap: 6px; }
	.tzsemad-ad-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 10px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; background: #f0f0f1; color: #3c434a; }
	.tzsemad-ad-tile-foot { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-top: auto; }
	.tzsemad-ad-row { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 14px 0; border-top: 1px solid #f0f0f1; }
	.tzsemad-ad-row:first-child { border-top: 0; }
	.tzsemad-ad-row h3 { margin: 0 0 4px; font-size: 14px; }
	.tzsemad-ad-row p { margin: 0; color: #50575e; font-size: 13px; }
	.tzsemad-ad-row-side { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
	.tzsemad-switch { position: relative; display: inline-block; width: 42px; height: 24px; flex-shrink: 0; }
	.tzsemad-switch input { opacity: 0; width: 0; height: 0; position: absolute; }
	.tzsemad-slider { position: absolute; inset: 0; background: #c3c4c7; border-radius: 24px; cursor: pointer; transition: background .15s; }
	.tzsemad-slider:before { content: ""; position: absolute; height: 18px; width: 18px; left: 3px; top: 3px; background: #fff; border-radius: 50%; transition: transform .15s; box-shadow: 0 1px 2px rgba(0,0,0,.2); }
	.tzsemad-switch input:checked + .tzsemad-slider { background: #2271b1; }
	.tzsemad-switch input:checked + .tzsemad-slider:before { transform: translateX(18px); }
	.tzsemad-switch input:focus-visible + .tzsemad-slider { outline: 2px solid #2271b1; outline-offset: 2px; }
	.tzsemad-switch input:disabled + .tzsemad-slider { opacity: .45; cursor: not-allowed; }
	.tzsemad-btn-primary { background: #d63638 !important; border-color: #b32d2e !important; color: #fff !important; box-shadow: none !important; text-shadow: none !important; }
	.tzsemad-btn-primary:hover { background: #b32d2e !important; }
	.tzsemad-ad-foot { color: #646970; font-size: 12px; margin: 6px 0 14px; }
	.tzsemad-ad-actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
	.tzsemad-ad-back { text-decoration: none; }
	.tzsemad-addon-details { margin: 8px 0; border: 1px solid #e2e2e2; padding: 8px 12px; background: #fff; border-radius: 6px; max-width: 900px; }
	.tzsemad-addon-details summary { cursor: pointer; font-weight: 600; }
	.tzsemad-ad-subnote { color: #646970; font-size: 12px; margin: 0 0 8px; }
	@media (max-width: 782px) { .tzsemad-ad-page { margin-right: 16px; } .tzsemad-ad-row { flex-direction: column; align-items: flex-start; } }
/* Help and FAQ */
    .tzsem-help-wrap { max-width: 900px; }
    .tzsem-help-wrap h2 { margin-top: 1.6em; padding-bottom: 8px; border-bottom: 1px solid #ccd0d4; }
    .tzsem-help-search { padding: 16px 20px; margin-top: 20px; max-width: 900px; }
    .tzsem-help-search label { display: block; font-weight: 600; margin-bottom: 8px; }
    .tzsem-help-search input[type=search] { width: 100%; max-width: 420px; }
    .tzsem-help-empty { font-weight: 600; color: #8a2424; }
    .tzsem-help-toc ul { display: flex; flex-wrap: wrap; gap: 8px 16px; margin: 16px 0; }
    .tzsem-help-toc li { margin: 0; }
    .tzsem-help-section { background: #fff; border: 1px solid #ccd0d4; border-radius: 4px; padding: 8px 20px; margin-bottom: 16px; }
    .tzsem-help-item { border-bottom: 1px solid #f0f0f1; padding: 10px 0; }
    .tzsem-help-item:last-child { border-bottom: 0; }
    .tzsem-help-item summary { cursor: pointer; font-weight: 600; line-height: 1.5; font-size: 15px; }
    .tzsem-help-answer, .tzsem-help-item ol { margin: 8px 0 4px 18px; line-height: 1.6; }
    .tzsem-help-item code { background: #f6f7f7; padding: 1px 4px; border-radius: 3px; word-break: break-word; }
    .tzsem-help-table td, .tzsem-help-table th { vertical-align: top; }
    .tzsem-help-table tr.tzsem-help-item { border-bottom: 0; padding: 0; }
    .tzsem-help-hidden { display: none !important; }
    .tzsem-help-footer { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-top: 24px; padding-top: 16px; border-top: 1px solid #ccd0d4; }
    @media (max-width: 782px) { .tzsem-help-wrap { padding-right: 8px; } .tzsem-help-search input[type=search] { max-width: 100%; } }
CSS;
    }
}
