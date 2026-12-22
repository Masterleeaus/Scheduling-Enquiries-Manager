<?php
/**
 * Upgrade and downgrade data checks for upgrade-from-3.0.128.sh. Runs on the disposable site via WP-CLI.
 *   TZSEM_RT_PHASE=seed   (on 3.0.128)  creates bookings and settings, writes a fingerprint file
 *   TZSEM_RT_PHASE=verify (after swap)  checks the same bookings and settings survived, with the same content
 * Environment: TZSEM_RT_FINGERPRINT (path of the JSON fingerprint file, outside the plugin folder).
 */
if ( ! defined( 'ABSPATH' ) ) {
	echo "FAIL harness -- run through WP-CLI\n";
	exit( 1 );
}
global $wpdb;
$tzsem_phase = getenv( 'TZSEM_RT_PHASE' ) ?: '';
$tzsem_local_file  = getenv( 'TZSEM_RT_FINGERPRINT' ) ?: '';
$tzsem_table = $wpdb->prefix . 'tz_bookings';
wp_set_current_user( 1 );

if ( 'seed' === $tzsem_phase ) {
	// Runs on the 3.0.128 release, so it loads that release's files and writes its option names (tz_fd_).
	require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzfd-tables.php';
	require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzfd-intake-mode.php';
	require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzfd-final-booking-write.php';
	require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzfd-transaction-storage.php';
	require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzfd-booking-create-transaction.php';
	$tzsem_ids = array();
	for ( $i = 1; $i <= 3; $i++ ) {
		$tzsem_local_params = array( 'formid' => 1, 'name' => 'Upgrade Customer ' . $i, 'email' => "upgrade$i@example.test", 'notes' => 'seeded before upgrade' );
		$tzsem_local_row    = array(
			'formid' => 1, 'time' => current_time( 'mysql' ), 'ipaddr' => '127.0.0.1', 'notifyto' => $tzsem_local_params['email'],
			'posted_data' => serialize( $tzsem_local_params ), 'data' => 'UPGRADE CUSTOMER ' . $i, 'whoadded' => '1', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- posted_data must hold the plugin's own PHP-serialized format
		);
		$tzsem_local_res = TZFD_Booking_Create_Transaction::create( $wpdb, 1, $tzsem_local_row, $tzsem_local_params, TZFD_Intake_Mode::MODE_INSTANT );
		if ( 'success' !== ( $tzsem_local_res['status'] ?? '' ) ) {
			echo esc_html( 'FAIL seed -- booking ' . (int) $i . ' not created on 3.0.128 (' . ( $tzsem_local_res['status'] ?? 'none' ) . ')' ) . "\n";
			exit( 1 );
		}
		$tzsem_ids[] = (int) $tzsem_local_res['id'];
	}
	update_option( 'tz_fd_ai_system_prompt', 'upgrade-sentinel-prompt' );
	update_option( 'tz_fd_ai_services', array( 'basic' => true, 'sentinel' => 'upgrade' ) );
	// Legacy AI state (issue #17): a stored credential and one saved chat must survive the upgrade and the downgrade.
	update_option( 'tz_fd_ai_api_key', 'sk-UPG-sentinel-key', false );
	$tzsem_chat = $wpdb->prefix . 'tz_ai_conversations';
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `$tzsem_chat` ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_email VARCHAR(190) NOT NULL DEFAULT '', messages LONGTEXT NULL, draft LONGTEXT NULL, created DATETIME NULL, PRIMARY KEY (id), KEY user_email (user_email) ) DEFAULT CHARSET=utf8mb4" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable site, legacy table shape
	$wpdb->insert( $tzsem_chat, array( 'user_email' => 'upgrade-chat@example.test', 'messages' => 'seeded chat', 'draft' => '', 'created' => current_time( 'mysql' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable site
	$tzsem_print = array();
	foreach ( $tzsem_ids as $tzsem_local_id ) {
		$tzsem_local_r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, company_id, notifyto, data, posted_data FROM %i WHERE id=%d', $tzsem_table, $tzsem_local_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row read, bypasses the object cache
		$tzsem_print[ $tzsem_local_id ] = md5( wp_json_encode( $tzsem_local_r ) );
	}
	file_put_contents( $tzsem_local_file, wp_json_encode( array( // phpcs:ignore WordPress.WP.AlternativeFunctions -- scratch fingerprint file outside the plugin, written on the disposable site
		'ids' => $tzsem_ids, 'prints' => $tzsem_print,
		'ai_prompt' => get_option( 'tz_fd_ai_system_prompt' ), 'ai_services' => get_option( 'tz_fd_ai_services' ),
		'ai_key' => get_option( 'tz_fd_ai_api_key' ), 'chat_rows' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$tzsem_chat`" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable site
	) ) );
	echo 'PASS seed -- ' . count( $tzsem_ids ) . " bookings and 2 settings written on 3.0.128\n";
	return;
}

if ( 'verify' === $tzsem_phase ) {
	// Builds after the identifier rename keep settings under tz_sem_ and copy the tz_fd_ values on activation; 3.0.128 reads tz_fd_.
	$tzsem_opt = defined( 'TZSEM_VERSION' ) ? 'tz_sem_' : 'tz_fd_';
	ob_start(); // Output is buffered so the exit status can reflect any FAIL line before it is printed.
	$tzsem_saved = json_decode( (string) file_get_contents( $tzsem_local_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- scratch fingerprint file outside the plugin, read on the disposable site
	if ( ! is_array( $tzsem_saved ) ) {
		echo "FAIL verify -- no fingerprint file\n";
		exit( 1 );
	}
	$tzsem_ok = 0; $tzsem_local_bad = array();
	foreach ( $tzsem_saved['ids'] as $tzsem_local_id ) {
		$tzsem_local_r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, company_id, notifyto, data, posted_data FROM %i WHERE id=%d', $tzsem_table, $tzsem_local_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw row read, bypasses the object cache
		if ( is_array( $tzsem_local_r ) && md5( wp_json_encode( $tzsem_local_r ) ) === $tzsem_saved['prints'][ $tzsem_local_id ] ) { $tzsem_ok++; } else { $tzsem_local_bad[] = $tzsem_local_id; }
	}
	echo esc_html( ( empty( $tzsem_local_bad ) ? 'PASS' : 'FAIL' ) . ' bookings survive -- ' . (int) $tzsem_ok . ' of ' . count( $tzsem_saved['ids'] ) . ' byte-identical' . ( $tzsem_local_bad ? ' (changed: ' . implode( ',', array_map( 'intval', $tzsem_local_bad ) ) . ')' : '' ) ) . "\n";
	$tzsem_prompt = get_option( $tzsem_opt . 'ai_system_prompt' );
	echo ( $tzsem_prompt === $tzsem_saved['ai_prompt'] ? 'PASS' : 'FAIL' ) . " AI prompt setting survives\n";
	echo ( get_option( $tzsem_opt . 'ai_services' ) == $tzsem_saved['ai_services'] ? 'PASS' : 'FAIL' ) . " AI services setting survives\n";
	$tzsem_chat = $wpdb->prefix . 'tz_ai_conversations';
	$tzsem_chat_now = $wpdb->get_var( "SHOW TABLES LIKE '" . esc_sql( $tzsem_chat ) . "'" ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$tzsem_chat`" ) : -1; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable site
	echo ( get_option( $tzsem_opt . 'ai_api_key' ) === ( $tzsem_saved['ai_key'] ?? null ) ? 'PASS' : 'FAIL' ) . " AI credential is not removed by activation\n";
	echo ( $tzsem_chat_now === (int) ( $tzsem_saved['chat_rows'] ?? -2 ) ? 'PASS' : 'FAIL' ) . ' saved AI chat rows survive (' . (int) $tzsem_chat_now . " now)\n";
	$tzsem_new = array( 'tz_slot_holds', 'tz_calls', 'tz_call_events' );
	foreach ( $tzsem_new as $tzsem_bare ) {
		$tzsem_has = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $tzsem_bare ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check, must not be cached
		echo ( $tzsem_has ? 'PASS' : 'FAIL' ) . ' table ' . esc_html( $tzsem_bare ) . " present after activation on this version\n";
	}
	$tzsem_local_outbox = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'tz_booking_actions' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check, must not be cached
	echo ( $tzsem_local_outbox ? 'PASS' : 'FAIL' ) . " tz_booking_actions present after activation on this version\n";
	// Both versions may report the same number, so the check is which source folder is actually loaded.
	$tzsem_expect = getenv( 'TZSEM_RT_EXPECT_DIR' ) ?: '';
	$tzsem_active = realpath( WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager' );
	echo ( '' !== $tzsem_expect && realpath( $tzsem_expect ) === $tzsem_active ? 'PASS' : 'FAIL' ) . ' active plugin folder is the expected source (' . esc_html( (string) $tzsem_active ) . ")\n";
	echo 'Version reported: ' . esc_html( defined( 'TZSEM_VERSION' ) ? TZSEM_VERSION : ( defined( 'TZFD_VERSION' ) ? TZFD_VERSION : 'unknown' ) ) . "\n";
	$tzsem_out = (string) ob_get_clean();
	echo $tzsem_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped line by line above
	exit( preg_match( '/^FAIL /m', $tzsem_out ) ? 1 : 0 );
}

if ( 'schema' === $tzsem_phase ) {
	// Version-neutral check for a base release whose booking schema differs (no shared seed data): the active
	// folder, the version in the plugin header, and (TZSEM_RT_CHECK_TABLES=1) the tables the current release creates.
	global $wpdb;
	ob_start();
	$tzsem_expect = getenv( 'TZSEM_RT_EXPECT_DIR' ) ?: '';
	$tzsem_active = realpath( WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager' );
	echo ( '' !== $tzsem_expect && realpath( $tzsem_expect ) === $tzsem_active ? 'PASS' : 'FAIL' ) . ' active plugin folder is the expected source (' . esc_html( (string) $tzsem_active ) . ")\n";
	$tzsem_want = getenv( 'TZSEM_RT_EXPECT_VERSION' ) ?: '';
	$tzsem_read = '';
	// The second name is the main file of releases before the identifier rename (3.0.128 and earlier), split so the rename script keeps it.
	foreach ( array( 'titan-zero-scheduling-enquiries-manager.php', 'titan-zero-' . 'front-desk.php' ) as $tzsem_main ) {
		if ( is_file( (string) $tzsem_active . '/' . $tzsem_main ) ) {
			$tzsem_read = (string) ( get_file_data( (string) $tzsem_active . '/' . $tzsem_main, array( 'Version' => 'Version' ) )['Version'] ?? '' );
			break;
		}
	}
	echo ( '' !== $tzsem_want && $tzsem_want === $tzsem_read ? 'PASS' : 'FAIL' ) . ' plugin header version is ' . esc_html( $tzsem_want ) . ' (read ' . esc_html( $tzsem_read ) . ")\n";
	if ( '1' === getenv( 'TZSEM_RT_CHECK_TABLES' ) ) {
		foreach ( array( 'tz_bookings', 'tz_slot_holds', 'tz_calls', 'tz_call_events', 'tz_booking_actions', 'tz_smart_task_outbox' ) as $tzsem_bare ) {
			$tzsem_has = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $tzsem_bare ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check, must not be cached
			echo ( $tzsem_has ? 'PASS' : 'FAIL' ) . ' table ' . esc_html( $tzsem_bare ) . " present after activation\n";
		}
	}
	$tzsem_out = (string) ob_get_clean();
	echo $tzsem_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped line by line above
	exit( preg_match( '/^FAIL /m', $tzsem_out ) ? 1 : 0 );
}

// Location registry (issue #369, T4). v3.0.128 has no location store, so its site holds no location options. The 3.x
// code writes them after the upgrade, and the same raw options must read back byte-identical after the downgrade.
// Company '1' is used for the seeded registry. Options are read raw, so the check does not depend on the 3.x classes.
$tzsem_loc_fp  = getenv( 'TZSEM_RT_LOC_FINGERPRINT' ) ?: '';
$tzsem_loc_opt = array( 'tzsem_locations_1', 'tzsem_location_log_1' );

if ( 'locbase' === $tzsem_phase ) {
	$tzsem_loc_absent = true;
	foreach ( array_merge( $tzsem_loc_opt, array( 'tzfd_locations_1', 'tzfd_location_log_1' ) ) as $tzsem_loc_name ) {
		if ( false !== get_option( $tzsem_loc_name, false ) ) { $tzsem_loc_absent = false; }
	}
	echo ( $tzsem_loc_absent ? 'PASS' : 'FAIL' ) . " no location registry on the 3.0.128 site before the upgrade (nothing to carry over)\n";
	return;
}

if ( 'locseed' === $tzsem_phase ) {
	require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-location-store.php';
	$tzsem_loc_add  = TZSEM_Location_Store::add( '1', 1, array( 'id' => 'loc-up', 'name' => 'Upgrade Site', 'timezone' => 'Australia/Melbourne' ), time() );
	$tzsem_loc_add2 = TZSEM_Location_Store::add( '1', 1, array( 'id' => 'loc-arch', 'name' => 'Upgrade Archived', 'timezone' => 'UTC' ), time() );
	$tzsem_loc_upd  = TZSEM_Location_Store::update( '1', 1, 'loc-arch', array( 'status' => 'archived' ), time() );
	$tzsem_loc_ok   = ! empty( $tzsem_loc_add['ok'] ) && ! empty( $tzsem_loc_add2['ok'] ) && ! empty( $tzsem_loc_upd['ok'] );
	$tzsem_loc_digest = md5( wp_json_encode( array_map( 'get_option', $tzsem_loc_opt ) ) );
	file_put_contents( $tzsem_loc_fp, wp_json_encode( array( 'digest' => $tzsem_loc_digest ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- scratch fingerprint file outside the plugin, on the disposable site
	echo ( $tzsem_loc_ok ? 'PASS' : 'FAIL' ) . " location registry written on this version (1 active, 1 archived)\n";
	return;
}

if ( 'locverify' === $tzsem_phase ) {
	ob_start();
	$tzsem_loc_saved = json_decode( (string) file_get_contents( $tzsem_loc_fp ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- scratch fingerprint file outside the plugin, read on the disposable site
	if ( ! is_array( $tzsem_loc_saved ) || empty( $tzsem_loc_saved['digest'] ) ) {
		echo "FAIL location verify -- no location fingerprint file\n";
	} else {
		$tzsem_loc_now = md5( wp_json_encode( array_map( 'get_option', $tzsem_loc_opt ) ) );
		echo ( $tzsem_loc_now === $tzsem_loc_saved['digest'] ? 'PASS' : 'FAIL' ) . " location registry and its log are byte-identical after the folder swap\n";
		if ( '1' === getenv( 'TZSEM_RT_LOC_API' ) ) {
			// Only on a 3.x folder: the stored registry is read through the store, so an archived location grants nothing.
			require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-location-store.php';
			$tzsem_loc_usable = TZSEM_Location_Store::has_active( '1', array( 'loc-up' ) );
			$tzsem_loc_gone   = ! TZSEM_Location_Store::has_active( '1', array( 'loc-arch' ) ) && ! TZSEM_Location_Store::has_active( '1', array( 'loc-missing' ) );
			echo ( $tzsem_loc_usable && $tzsem_loc_gone ? 'PASS' : 'FAIL' ) . " active location is usable, archived and unknown locations are refused (fail closed)\n";
		}
	}
	$tzsem_out = (string) ob_get_clean();
	echo $tzsem_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped line by line above
	return;
}

echo "FAIL harness -- set TZSEM_RT_PHASE to seed, verify, schema, locbase, locseed or locverify\n";
exit( 1 );
