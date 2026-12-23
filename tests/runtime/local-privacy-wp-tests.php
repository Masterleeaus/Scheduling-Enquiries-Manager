<?php
/**
 * Privacy export and erase on an installed site (issue #581): WordPress's own exporter and eraser lists, run against the
 * real MySQL or MariaDB tables that activation created. One customer has a booking, a website enquiry (with its triage
 * note), a local customer record and an open client-portal session; a second customer has the same kinds of record.
 * The checks prove that the export finds the first customer's records by any letter case, shows nothing of the second,
 * that the erase tool removes every one of the first customer's records and only those, and that nothing is sent off
 * the site while either tool runs.
 *   wp eval-file tests/runtime/local-privacy-wp-tests.php --user=1
 * Output: PASS/FAIL lines and a summary; exits normally so the CI step gates on the log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- not running inside WordPress (use wp eval-file)\n";
	exit( 1 );
}

$GLOBALS['tzsem_lp'] = array( 'PASS' => 0, 'FAIL' => 0 );
function tzsem_lp_check( $name, $ok, $detail = '' ) {
	$GLOBALS['tzsem_lp'][ $ok ? 'PASS' : 'FAIL' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ' ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}
function tzsem_lp_summary() {
	echo 'Summary (local-privacy-wp): ' . $GLOBALS['tzsem_lp']['PASS'] . ' passed, ' . $GLOBALS['tzsem_lp']['FAIL'] . " failed\n";
}

foreach ( array( 'TZSEM_Privacy_Exporter', 'TZSEM_Lead_Intake', 'TZSEM_Local_Customers', 'TZSEM_Client_Portal', 'TZSEM_Scoped_Store', 'TZSEM_Tables' ) as $lp_class ) {
	if ( ! class_exists( $lp_class ) ) {
		tzsem_lp_check( 'harness: ' . $lp_class . ' is loaded', false );
		tzsem_lp_summary();
		return;
	}
}

global $wpdb;
wp_set_current_user( 1 );
$lp_company = (int) TZSEM_Scoped_Store::company_id();
tzsem_lp_check( 'P0 the site has a company for its records', $lp_company > 0, 'company=' . $lp_company );
if ( $lp_company < 1 ) {
	tzsem_lp_summary();
	return;
}

// Any outside request while the tools run is a failure; record the address and refuse it.
$lp_outside = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$lp_outside ) {
		$lp_outside[] = (string) $url;
		return new WP_Error( 'tzsem_lp_blocked', 'blocked by the privacy test' );
	},
	PHP_INT_MAX,
	3
);

$lp_run      = substr( md5( uniqid( '', true ) ), 0, 10 );
$lp_email    = 'privacy-a-' . $lp_run . '@example.test';
$lp_other    = 'privacy-b-' . $lp_run . '@example.test';
$lp_bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$lp_enq      = $wpdb->prefix . TZSEM_Tables::ENQUIRIES;
$lp_triage   = $wpdb->prefix . TZSEM_Tables::ENQUIRY_TRIAGE;
$lp_cust     = $wpdb->prefix . TZSEM_Privacy_Exporter::LOCAL_CUSTOMERS;

$lp_booking = static function ( $email, $note ) use ( $wpdb, $lp_bookings, $lp_company ) {
	$data = array( 'email' => $email, 'fieldname1' => $note, 'apps' => array() );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture row in the plugin's own table.
	$wpdb->insert( $lp_bookings, array( 'formid' => 0, 'time' => current_time( 'mysql' ), 'ipaddr' => '203.0.113.9', 'notifyto' => $email,
		'posted_data' => serialize( $data ), 'data' => $note, 'whoadded' => '1', 'company_id' => $lp_company ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the plugin's own stored format.
	return (int) $wpdb->insert_id;
};
$lp_count = static function ( $table, $column, $value ) use ( $wpdb ) {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE LOWER(' . $column . ') = %s', $table, strtolower( $value ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed column names from this file.
};
$lp_triage_count = static function ( $enquiry_id ) use ( $wpdb, $lp_triage ) {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE enquiry_id = %d', $lp_triage, $enquiry_id ) );
};

/* ---- Records for two customers, made through the plugin's own code where it has a public path ---- */
$lp_b1 = $lp_booking( $lp_email, 'Bond clean, 2 bedrooms ' . $lp_run );
$lp_b2 = $lp_booking( $lp_other, 'Regular clean ' . $lp_run );
// The first customer's address is stored in mixed case on the enquiry, as a visitor might type it.
$lp_e1 = TZSEM_Lead_Intake::receive( array( 'company_id' => $lp_company, 'name' => 'Pat Privacy', 'email' => strtoupper( substr( $lp_email, 0, 1 ) ) . substr( $lp_email, 1 ), 'phone' => '0400 000 111', 'enquiry' => 'Please quote an end of lease clean ' . $lp_run, 'source' => 'website-form', 'privacy_consent_utc' => gmdate( 'Y-m-d H:i:s' ) ) );
$lp_e2 = TZSEM_Lead_Intake::receive( array( 'company_id' => $lp_company, 'name' => 'Other Person', 'email' => $lp_other, 'phone' => '0400 000 222', 'enquiry' => 'Weekly clean please ' . $lp_run, 'source' => 'website-form', 'privacy_consent_utc' => gmdate( 'Y-m-d H:i:s' ) ) );
$lp_c1 = TZSEM_Local_Customers::create( array( 'name' => 'Pat Privacy', 'email' => $lp_email, 'phone' => '0400 000 111', 'address' => '1 Test Street', 'notes' => 'Has a dog ' . $lp_run ) );
$lp_c2 = TZSEM_Local_Customers::create( array( 'name' => 'Other Person', 'email' => $lp_other, 'phone' => '0400 000 222', 'address' => '2 Test Street', 'notes' => 'Side gate ' . $lp_run ) );
$lp_s1 = TZSEM_Client_Portal::open_session( array( 'email' => $lp_email, 'company_id' => $lp_company ) );
$lp_s2 = TZSEM_Client_Portal::open_session( array( 'email' => $lp_other, 'company_id' => $lp_company ) );
$lp_s1_key = TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::SESSION_PREFIX, $lp_s1 );
$lp_s2_key = TZSEM_Client_Portal::token_key( TZSEM_Client_Portal::SESSION_PREFIX, $lp_s2 );

tzsem_lp_check( 'P1 both customers have a booking, an enquiry, a customer record and a portal session', $lp_b1 > 0 && $lp_b2 > 0 && $lp_e1 > 0 && $lp_e2 > 0 && $lp_c1 > 0 && $lp_c2 > 0 && false !== get_transient( $lp_s1_key ) && false !== get_transient( $lp_s2_key ),
	"b=$lp_b1/$lp_b2 e=$lp_e1/$lp_e2 c=" . var_export( $lp_c1, true ) . '/' . var_export( $lp_c2, true ) );
tzsem_lp_check( 'P1 the enquiry got its triage note on save', 1 === $lp_triage_count( $lp_e1 ) && 1 === $lp_triage_count( $lp_e2 ) );

/* ---- Export through WordPress's own exporter list ---- */
$lp_exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
$lp_erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
tzsem_lp_check( 'X1 WordPress lists the plugin exporters for bookings, enquiries, triage notes and customers',
	isset( $lp_exporters['tzsem-bookings'], $lp_exporters['tzsem-enquiries'], $lp_exporters['tzsem-enquiry_triage'], $lp_exporters['tzsem-local_customers'] ) );
$lp_eraser_keys = array();
foreach ( $lp_erasers as $lp_key => $lp_eraser ) {
	if ( 0 === strpos( (string) $lp_key, 'tzsem' ) ) {
		$lp_eraser_keys[] = $lp_key;
	}
}
tzsem_lp_check( 'X1 WordPress lists the plugin eraser', array() !== $lp_eraser_keys, implode( ',', $lp_eraser_keys ) );

$lp_export_all = static function ( $email ) use ( $lp_exporters ) {
	$groups = array();
	$text   = '';
	$errors = array();
	foreach ( $lp_exporters as $key => $exporter ) {
		if ( 0 !== strpos( (string) $key, 'tzsem' ) || ! isset( $exporter['callback'] ) || ! is_callable( $exporter['callback'] ) ) {
			continue;
		}
		for ( $page = 1; $page <= 20; $page++ ) {
			$result = call_user_func( $exporter['callback'], $email, $page );
			if ( is_wp_error( $result ) ) {
				$errors[] = $key . ': ' . $result->get_error_message();
				break;
			}
			foreach ( (array) ( $result['data'] ?? array() ) as $item ) {
				$groups[ (string) ( $item['group_id'] ?? '' ) ] = true;
				foreach ( (array) ( $item['data'] ?? array() ) as $pair ) {
					$text .= ' ' . (string) ( $pair['value'] ?? '' );
				}
			}
			if ( ! empty( $result['done'] ) ) {
				break;
			}
		}
	}
	return array( 'groups' => array_keys( $groups ), 'text' => $text, 'errors' => $errors );
};

$lp_x = $lp_export_all( strtoupper( $lp_email ) );
tzsem_lp_check( 'X2 the export runs without a storage error', array() === $lp_x['errors'], implode( '; ', $lp_x['errors'] ) );
tzsem_lp_check( 'X3 the export finds the booking, the enquiry, its triage note and the customer record, whatever the letter case',
	! array_diff( array( 'tzsem-bookings', 'tzsem-enquiries', 'tzsem-enquiry_triage', 'tzsem-local_customers' ), $lp_x['groups'] ), implode( ',', $lp_x['groups'] ) );
tzsem_lp_check( 'X4 the export holds what the customer entered', false !== strpos( $lp_x['text'], 'Bond clean, 2 bedrooms ' . $lp_run ) && false !== strpos( $lp_x['text'], 'end of lease clean ' . $lp_run ) && false !== strpos( $lp_x['text'], 'Has a dog ' . $lp_run ) );
tzsem_lp_check( 'X5 the export shows nothing of the other customer', false === strpos( $lp_x['text'], $lp_other ) && false === strpos( $lp_x['text'], 'Regular clean ' . $lp_run ) && false === strpos( $lp_x['text'], 'Side gate ' . $lp_run ) && false === strpos( $lp_x['text'], 'Weekly clean please ' . $lp_run ) );
$lp_bad = $lp_export_all( 'privacy-a-' . $lp_run . '@example.test<script>' );
tzsem_lp_check( 'X6 an address that is not a clean email address exports nothing', array() === $lp_bad['groups'] && array() === $lp_bad['errors'] );
$lp_near = $lp_export_all( 'rivacy-a-' . $lp_run . '@example.test' );
tzsem_lp_check( 'X6 part of an address matches nothing', array() === $lp_near['groups'] );

/* ---- Erase through WordPress's own eraser list ---- */
$lp_removed  = false;
$lp_messages = array();
$lp_done     = false;
foreach ( $lp_eraser_keys as $lp_key ) {
	for ( $page = 1; $page <= 20; $page++ ) {
		$result = call_user_func( $lp_erasers[ $lp_key ]['callback'], $lp_email, $page );
		$lp_removed  = $lp_removed || ! empty( $result['items_removed'] );
		$lp_messages = array_merge( $lp_messages, (array) ( $result['messages'] ?? array() ) );
		if ( ! empty( $result['done'] ) ) {
			$lp_done = true;
			break;
		}
	}
}
tzsem_lp_check( 'R1 the erase tool finishes and reports what it removed', $lp_done && $lp_removed && array() !== $lp_messages, implode( ' | ', $lp_messages ) );
tzsem_lp_check( 'R2 the first customer\'s booking is gone', 0 === $lp_count( $lp_bookings, 'notifyto', $lp_email ) );
tzsem_lp_check( 'R3 the first customer\'s enquiry and its triage note are gone', 0 === $lp_count( $lp_enq, 'email', $lp_email ) && 0 === $lp_triage_count( $lp_e1 ) );
tzsem_lp_check( 'R4 the first customer\'s customer record is gone', 0 === $lp_count( $lp_cust, 'email', $lp_email ) );
tzsem_lp_check( 'R5 the first customer\'s portal session no longer works', false === get_transient( $lp_s1_key ) );
tzsem_lp_check( 'R6 the other customer\'s booking, enquiry, triage note, customer record and session are untouched',
	1 === $lp_count( $lp_bookings, 'notifyto', $lp_other ) && 1 === $lp_count( $lp_enq, 'email', $lp_other ) && 1 === $lp_triage_count( $lp_e2 ) &&
	1 === $lp_count( $lp_cust, 'email', $lp_other ) && false !== get_transient( $lp_s2_key ) );
$lp_after = $lp_export_all( $lp_email );
tzsem_lp_check( 'R7 exporting the erased address afterwards finds nothing', array() === $lp_after['groups'] && array() === $lp_after['errors'] );
$lp_again = TZSEM_Privacy_Exporter::erase( $lp_email, 1 );
tzsem_lp_check( 'R8 erasing again is safe and removes nothing more', ! empty( $lp_again['done'] ) && empty( $lp_again['items_removed'] ) );

tzsem_lp_check( 'N1 neither tool made an outside request', array() === $lp_outside, implode( ', ', $lp_outside ) );

/* ---- Clean up the second customer's fixtures ---- */
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- removing this file's own fixture rows.
$wpdb->delete( $lp_bookings, array( 'id' => $lp_b2 ), array( '%d' ) );
$wpdb->delete( $lp_triage, array( 'enquiry_id' => $lp_e2 ), array( '%d' ) );
$wpdb->delete( $lp_enq, array( 'id' => $lp_e2 ), array( '%d' ) );
if ( $lp_c2 ) {
	$wpdb->delete( $lp_cust, array( 'id' => (int) $lp_c2 ), array( '%d' ) );
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery
delete_transient( $lp_s2_key );

tzsem_lp_summary();
