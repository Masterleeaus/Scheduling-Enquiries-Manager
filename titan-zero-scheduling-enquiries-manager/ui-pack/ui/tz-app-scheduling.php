<?php
/**
 * Titan Zero UI pack: Scheduling & Enquiries Manager. Dashboard, bookings, enquiries and the schedule screens. Read-only wiring.
 * Bookings and enquiries have no single-record screen in the plugin, so their list is the record view.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( class_exists( 'TZSEM_UI_Scheduling', false ) ) { return; }

final class TZSEM_UI_Scheduling extends TZSEM_UI_Core {
	public static function slug() { return 'scheduling'; }
	public static function label() { return 'Scheduling & Enquiries Manager'; }
	public static function domain() { return 'titan-zero-scheduling-enquiries-manager'; }
	public static function logo() { return 'scheduling'; }
	public static function view_cap() { return 'tz_sem_access'; }

	public static function options_for( $page ) {
		// The native Scheduling & Enquiries Manager dashboard is authoritative; the UI shell must not render a second dashboard.
		return array();
	}

	public static function nav_items() {
		return class_exists( 'TZSEM_Admin_Menu', false ) ? TZSEM_Admin_Menu::primary_navigation() : array();
	}

	public static function dashboard_data() { return TZSEM_UI_Scheduling_Reads::dashboard(); }

	/** No single-record screen exists for Scheduling & Enquiries Manager records in the plugin. */
	public static function detail_data( $id ) { return null; }
}
