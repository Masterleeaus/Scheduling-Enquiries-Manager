<?php
/**
 * Read-only data for the Scheduling & Enquiries Manager UI pack. Uses the plugin's own read functions for headline figures,
 * bookings in a date window, and enquiries for the current company. Missing sources show as unavailable.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( class_exists( 'TZSEM_UI_Scheduling_Reads', false ) ) { return; }

final class TZSEM_UI_Scheduling_Reads {
	const DOMAIN = 'titan-zero-scheduling-enquiries-manager';

	public static function company() {
		return class_exists( 'TZSEM_Scoped_Store', false ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
	}

	public static function dashboard() {
		if ( ! class_exists( 'TZSEM_Booking_View', false ) || ! class_exists( 'TZSEM_Dashboard_Figures', false ) ) {
			return null;
		}
		$today = TZSEM_Booking_View::today();
		$head  = TZSEM_Dashboard_Figures::headline( $today );
		$fig   = TZSEM_Dashboard_Figures::figures( $today );
		$stats = array(
			array( 'value' => ! empty( $head['enquiries_available'] ) ? (string) $head['enquiries'] : null, 'label' => __( 'New bookings', 'titan-zero-scheduling-enquiries-manager' ), 'sub' => __( 'From today onward', 'titan-zero-scheduling-enquiries-manager' ), 'tone' => 'info', 'url' => admin_url( 'admin.php?page=tz_sem_bookings' ) ),
			array( 'value' => ! empty( $head['upcoming_available'] ) ? (string) $head['upcoming'] : null, 'label' => __( 'Upcoming bookings', 'titan-zero-scheduling-enquiries-manager' ), 'sub' => __( 'Next 7 days, not cancelled', 'titan-zero-scheduling-enquiries-manager' ), 'tone' => 'accent', 'url' => admin_url( 'admin.php?page=tz_sem_bookings' ) ),
			array( 'value' => ! empty( $head['attention_available'] ) ? (string) $head['attention'] : null, 'label' => __( 'Needs attention', 'titan-zero-scheduling-enquiries-manager' ), 'sub' => __( 'Awaiting approval, next 7 days', 'titan-zero-scheduling-enquiries-manager' ), 'tone' => 'warn', 'url' => admin_url( 'admin.php?page=tz_sem_bookings' ) ),
			array( 'value' => ! empty( $fig['bookings_available'] ) ? (string) $fig['bookings'] : null, 'label' => __( 'Bookings today', 'titan-zero-scheduling-enquiries-manager' ), 'sub' => __( 'Not cancelled', 'titan-zero-scheduling-enquiries-manager' ), 'tone' => 'ink', 'url' => admin_url( 'admin.php?page=tz_sem_calendar' ) ),
		);
		return array( 'stats' => $stats, 'tables' => array( self::upcoming( $today ), self::enquiries() ) );
	}

	/** Bookings for the next seven days, not cancelled, earliest first, five at most. */
	private static function upcoming( $today ) {
		$found = TZSEM_Booking_View::fetch( $today, TZSEM_Booking_View::add_days( $today, 6 ) );
		$ok    = ! empty( $found['available'] ) && ! empty( $found['calendar_names_available'] );
		$items = array();
		foreach ( (array) $found['items'] as $item ) {
			if ( 'cancelled' !== $item['status_class'] ) { $items[] = $item; }
		}
		usort( $items, static function ( $a, $b ) {
			return array( $a['date'], $a['start'] ) <=> array( $b['date'], $b['start'] );
		} );
		$rows = array();
		foreach ( array_slice( $items, 0, 5 ) as $item ) {
			$rows[] = array(
				'url'   => admin_url( 'admin.php?page=tz_sem_bookings' ),
				'cells' => array(
					trim( date_i18n( 'D j M', strtotime( $item['date'] . ' 12:00:00 UTC' ) ) . ' ' . (string) $item['start'] ),
					(string) $item['customer'],
					(string) $item['service'],
					array( 'text' => (string) $item['status'], 'badge' => true, 'tone' => self::booking_tone( (string) $item['status_class'] ) ),
				),
			);
		}
		return array(
			'title' => __( 'Upcoming bookings', 'titan-zero-scheduling-enquiries-manager' ),
			'link'  => array( 'url' => admin_url( 'admin.php?page=tz_sem_bookings' ), 'label' => __( 'All bookings', 'titan-zero-scheduling-enquiries-manager' ) ),
			'table' => array(
				'caption' => __( 'Upcoming bookings', 'titan-zero-scheduling-enquiries-manager' ),
				'columns' => array( __( 'Date and time', 'titan-zero-scheduling-enquiries-manager' ), __( 'Customer', 'titan-zero-scheduling-enquiries-manager' ), __( 'Service', 'titan-zero-scheduling-enquiries-manager' ), __( 'Status', 'titan-zero-scheduling-enquiries-manager' ) ),
				'rows'    => $rows,
				'empty'   => $ok ? __( 'No bookings in the next 7 days.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Bookings could not be read. Check the calendar data before relying on this list.', 'titan-zero-scheduling-enquiries-manager' ),
			),
		);
	}

	/** Latest enquiries for the current company. */
	private static function enquiries() {
		$company = self::company();
		$rows    = array();
		if ( $company > 0 && class_exists( 'TZSEM_Enquiry_Review', false ) ) {
			foreach ( (array) TZSEM_Enquiry_Review::list_for_company( $company, '', 5 ) as $r ) {
				$rows[] = array(
					'url'   => admin_url( 'admin.php?page=tz_sem_enquiries' ),
					'cells' => array(
						(string) $r->received_utc,
						(string) $r->name,
						wp_trim_words( (string) $r->enquiry, 12 ),
						(string) $r->source,
						array( 'text' => ucfirst( (string) $r->status ), 'badge' => true, 'tone' => self::enquiry_tone( (string) $r->status ) ),
					),
				);
			}
		}
		return array(
			'title' => __( 'Latest enquiries', 'titan-zero-scheduling-enquiries-manager' ),
			'link'  => array( 'url' => admin_url( 'admin.php?page=tz_sem_enquiries' ), 'label' => __( 'All enquiries', 'titan-zero-scheduling-enquiries-manager' ) ),
			'table' => array(
				'caption' => __( 'Latest enquiries', 'titan-zero-scheduling-enquiries-manager' ),
				'columns' => array( __( 'Received (UTC)', 'titan-zero-scheduling-enquiries-manager' ), __( 'Name', 'titan-zero-scheduling-enquiries-manager' ), __( 'Enquiry', 'titan-zero-scheduling-enquiries-manager' ), __( 'Source', 'titan-zero-scheduling-enquiries-manager' ), __( 'Status', 'titan-zero-scheduling-enquiries-manager' ) ),
				'rows'    => $rows,
				'empty'   => $company > 0 ? __( 'No enquiries yet.', 'titan-zero-scheduling-enquiries-manager' ) : __( 'No company is selected, so no enquiries can be shown.', 'titan-zero-scheduling-enquiries-manager' ),
			),
		);
	}

	private static function booking_tone( $class ) {
		$map = array( 'confirmed' => 'ok', 'pending' => 'warn', 'attended' => 'info', 'cancelled' => 'bad' );
		return isset( $map[ $class ] ) ? $map[ $class ] : 'neutral';
	}

	private static function enquiry_tone( $status ) {
		$map = array( 'new' => 'info', 'reviewed' => 'ok', 'closed' => 'neutral' );
		return isset( $map[ $status ] ) ? $map[ $status ] : 'neutral';
	}
}
