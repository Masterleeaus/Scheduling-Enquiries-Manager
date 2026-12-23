<?php
/**
 * Installed Free zero-egress check for local operations (issues #580 and #542).
 *
 * Runs on the archive install from clean-install-zip.sh, after clean-install-ai-check.php, on an unpaired Free site.
 * In CI that script runs inside the private egress-denied network namespace of private-fresh-wp-candidate.py, which
 * also asserts zero DNS and zero non-loopback OS-level attempts for the whole run, so raw socket paths are covered
 * there. This file counts the PHP-level paths: WordPress HTTP (pre_http_request), the hosted AI connector, pairing,
 * plan check and suite-owner transports.
 *
 * Under that denial it exercises:
 * - the local Smart Task completion outbox: enqueue, duplicate enqueue (dedupe), dispatch to a terminal local record,
 *   and a second dispatch that sends nothing (no retry of a local-only outcome);
 * - a direct Smart Task completion report, which must stay local;
 * - every plugin cron event that is scheduled on the site, run with its stored arguments, twice, the way WP-Cron
 *   would (queues, reminders, recovery and report jobs);
 * - WordPress privacy export and erase for a local enquiry's email address.
 *
 *   wp --allow-root --path=<wp> eval-file tests/runtime/free-local-ops-egress-check.php
 *
 * Not shipped in the plugin. Prints PASS/FAIL lines and exits non-zero if any check fails.
 */
if ( ! defined( 'WP_PLUGIN_DIR' ) ) { echo "FAIL harness -- run through WP-CLI\n"; exit( 1 ); }

$GLOBALS['fe_pass'] = 0;
$GLOBALS['fe_fail'] = 0;
function fe_check( $name, $ok, $detail = '' ) {
	if ( $ok ) { $GLOBALS['fe_pass']++; } else { $GLOBALS['fe_fail']++; }
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . 'free-local-egress: ' . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

global $wpdb;
$fe_counts = array( 'http' => 0, 'connector' => 0, 'pairing' => 0, 'entitlements' => 0, 'suite_owner' => 0 );
$fe_hosts  = array();
$fe_http = static function ( $pre, $args, $url ) use ( &$fe_counts, &$fe_hosts ) {
	$fe_counts['http']++;
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	$fe_hosts[ $host ] = true; // host only: never the path, query or body
	return new WP_Error( 'tzsem_free_egress_denied', 'Outbound HTTP is denied by the Free zero-egress harness.' );
};
$fe_count = static function ( $key, $reply ) use ( &$fe_counts ) {
	return static function () use ( $key, $reply, &$fe_counts ) {
		$fe_counts[ $key ]++;
		return $reply;
	};
};
$fe_filters = array(
	array( 'pre_http_request', $fe_http, 3 ),
	array( 'tzsem_ai_connector_transport', $fe_count( 'connector', array( 'error' => 'offline' ) ), 2 ),
	array( 'tzsem_ai_pairing_transport', $fe_count( 'pairing', array( 'error' => 'offline' ) ), 2 ),
	array( 'tzsem_central_entitlements_transport', $fe_count( 'entitlements', array( 'error' => 'offline' ) ), 2 ),
	array( 'tzsem_suite_owner_request_v1', $fe_count( 'suite_owner', array( 'ok' => false, 'error' => 'denied_by_harness' ) ), 2 ),
	array( 'titan_zero_suite_owner_request_v1', $fe_count( 'suite_owner', array( 'ok' => false, 'error' => 'denied_by_harness' ) ), 2 ),
	array( 'pre_wp_mail', static function () { return false; }, 1 ), // site mail is not Titan egress; keep it off the runner
);
foreach ( $fe_filters as $f ) { add_filter( $f[0], $f[1], PHP_INT_MAX, $f[2] ); }

try {
	// 0. The site is standalone Free: not paired, no paid level.
	$fe_paired = class_exists( 'TZSEM_Central_Entitlements' ) ? TZSEM_Central_Entitlements::paired_site_id() : '';
	$fe_level  = class_exists( 'TZSEM_AI_Services' ) ? TZSEM_AI_Services::resolve( get_option( TZSEM_AI_Services::OPTION, null ), 1 )['level'] : '';
	fe_check( 'the archive install is unpaired standalone Free', '' === $fe_paired && 'free_ai' === $fe_level, 'level=' . $fe_level );
	$fe_company = class_exists( 'TZSEM_Scoped_Store' ) ? (int) TZSEM_Scoped_Store::company_id() : 0;
	fe_check( 'the local company scope is available', $fe_company > 0 );

	// 1. Smart Task completion outbox: enqueue, dedupe, local terminal record, no retry.
	// Activation creates the outbox like the other plugin tables, so the archive install must already have it.
	$fe_outbox_ready = class_exists( 'TZSEM_Smart_Task_Outbox' ) && TZSEM_Smart_Task_Outbox::schema_ready();
	fe_check( 'the Smart Task outbox table was created by activation', $fe_outbox_ready );
	if ( $fe_outbox_ready && $fe_company > 0 ) {
		$fe_key   = 'free-egress-' . wp_generate_password( 12, false, false );
		$fe_at    = gmdate( 'Y-m-d\TH:i:s\Z' );
		$fe_table = TZSEM_Smart_Task_Outbox::table();
		$fe_first  = TZSEM_Smart_Task_Outbox::enqueue( $fe_company, 'booking.confirmed', $fe_key, 300, 60, $fe_at, false );
		$fe_second = TZSEM_Smart_Task_Outbox::enqueue( $fe_company, 'booking.confirmed', $fe_key, 300, 60, $fe_at, false );
		$fe_rows   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d AND task_key = %s', $fe_table, $fe_company, $fe_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness read
		fe_check( 'a repeated completion is stored once (dedupe)', true === $fe_first && true === $fe_second && 1 === $fe_rows, 'rows=' . $fe_rows );
		$fe_run   = TZSEM_Smart_Task_Outbox::dispatch( 50 );
		$fe_state = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i WHERE company_id = %d AND task_key = %s', $fe_table, $fe_company, $fe_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness read
		fe_check( 'dispatch settles the completion as a terminal local record', 'local' === $fe_state && 0 === (int) $fe_run['accepted'], 'state=' . $fe_state . ' local=' . (int) $fe_run['local'] . ' accepted=' . (int) $fe_run['accepted'] );
		$fe_again = TZSEM_Smart_Task_Outbox::dispatch( 50 );
		$fe_state = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i WHERE company_id = %d AND task_key = %s', $fe_table, $fe_company, $fe_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness read
		fe_check( 'a second dispatch does not retry the local record', 'local' === $fe_state && 0 === (int) $fe_again['retried'] && 0 === (int) $fe_again['accepted'], 'state=' . $fe_state );
		$wpdb->delete( $fe_table, array( 'company_id' => $fe_company, 'task_key' => $fe_key ), array( '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness cleanup
	}

	// 1b. Local receipts, payload-checked dedupe, retry with backoff, and recovery of a crashed worker (#580 box 2).
	if ( $fe_outbox_ready && $fe_company > 0 ) {
		$fe_table  = TZSEM_Smart_Task_Outbox::table();
		$fe_rkey   = 'free-receipt-' . wp_generate_password( 12, false, false );
		$fe_at     = gmdate( 'Y-m-d\TH:i:s\Z' );
		$fe_state_of = static function ( $key ) use ( $wpdb, $fe_table, $fe_company ) {
			return $wpdb->get_row( $wpdb->prepare( 'SELECT state, attempts, last_error, available_at > UTC_TIMESTAMP() AS later FROM %i WHERE company_id = %d AND task_key = %s', $fe_table, $fe_company, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness read
		};
		TZSEM_Smart_Task_Outbox::enqueue( $fe_company, 'booking.cancelled', $fe_rkey, 240, 30, $fe_at, false );
		$fe_changed = TZSEM_Smart_Task_Outbox::enqueue( $fe_company, 'booking.cancelled', $fe_rkey, 241, 30, $fe_at, false );
		$fe_rows    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d AND task_key = %s', $fe_table, $fe_company, $fe_rkey ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness read
		fe_check( 'a repeated completion with a different payload is refused, not double counted', false === $fe_changed && 1 === $fe_rows, 'rows=' . $fe_rows );
		TZSEM_Smart_Task_Outbox::dispatch( 50 );

		// Receipt: the owner's delivery summary shows the outcome as a local record.
		$fe_saved_user = get_current_user_id();
		$fe_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		if ( ! empty( $fe_admins ) ) { wp_set_current_user( (int) $fe_admins[0] ); }
		$fe_summary = TZSEM_Smart_Task_Outbox::delivery_summary( $fe_company );
		wp_set_current_user( $fe_saved_user );
		fe_check( 'the owner sees the cancelled-booking outcome as a local receipt',
			! empty( $fe_summary['available'] ) && (int) $fe_summary['local'] >= 1 && (int) ( $fe_summary['types']['booking.cancelled']['local'] ?? 0 ) >= 1 && 0 === (int) $fe_summary['accepted'],
			'available=' . ( empty( $fe_summary['available'] ) ? 0 : 1 ) . ' local=' . (int) ( $fe_summary['local'] ?? 0 ) . ' accepted=' . (int) ( $fe_summary['accepted'] ?? 0 ) );

		// Retry: a row the reporter refuses (malformed completion time) goes back to pending with a backoff delay.
		$fe_bad = 'free-retry-' . wp_generate_password( 12, false, false );
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (company_id,identity_hash,task_type,task_key,manual_seconds,human_seconds,completed_at,state,available_at) VALUES (%d,%s,'booking.confirmed',%s,60,0,'not-a-time','pending',UTC_TIMESTAMP())", $fe_table, $fe_company, hash( 'sha256', $fe_bad ), $fe_bad ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness fixture
		wp_clear_scheduled_hook( TZSEM_Smart_Task_Outbox::HOOK );
		$fe_retry = TZSEM_Smart_Task_Outbox::dispatch( 50 );
		$fe_row   = $fe_state_of( $fe_bad );
		fe_check( 'a refused completion is retried later with a backoff, not dropped or sent',
			(int) $fe_retry['retried'] >= 1 && is_array( $fe_row ) && 'pending' === $fe_row['state'] && 1 === (int) $fe_row['attempts'] && 1 === (int) $fe_row['later'] && 'invalid_completion_time' === $fe_row['last_error'],
			is_array( $fe_row ) ? 'state=' . $fe_row['state'] . ' attempts=' . $fe_row['attempts'] . ' later=' . $fe_row['later'] . ' error=' . $fe_row['last_error'] : 'missing' );
		fe_check( 'dispatch re-arms its cron event while work is pending', false !== wp_next_scheduled( TZSEM_Smart_Task_Outbox::HOOK ) );
		TZSEM_Smart_Task_Outbox::dispatch( 50 );
		$fe_row = $fe_state_of( $fe_bad );
		fe_check( 'a delayed retry is not claimed again before its time', is_array( $fe_row ) && 1 === (int) $fe_row['attempts'], is_array( $fe_row ) ? 'attempts=' . $fe_row['attempts'] : 'missing' );

		// Cron recovery: the health check flags pending work with no scheduled run, and scheduling clears it.
		if ( class_exists( 'TZSEM_Operations_Monitor' ) ) {
			wp_clear_scheduled_hook( TZSEM_Smart_Task_Outbox::HOOK );
			$fe_snap = TZSEM_Operations_Monitor::snapshot();
			$fe_flag = TZSEM_Operations_Monitor::needs_attention( $fe_snap, time() );
			TZSEM_Smart_Task_Outbox::schedule_dispatch();
			$fe_clear = ! TZSEM_Operations_Monitor::needs_attention( TZSEM_Operations_Monitor::snapshot(), time() );
			fe_check( 'Smart Tasks health flags pending work with no scheduled run, and re-arming clears it', true === $fe_flag && $fe_clear, 'pending=' . (int) ( $fe_snap['pending'] ?? 0 ) );
		}

		// Crashed worker: a lease that expired is claimed again and settled as a local record.
		$fe_crash = 'free-crash-' . wp_generate_password( 12, false, false );
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (company_id,identity_hash,task_type,task_key,manual_seconds,human_seconds,completed_at,state,attempts,available_at,locked_until,lease_token) VALUES (%d,%s,'booking.rescheduled',%s,90,0,%s,'leased',1,DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE),DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE),%s)", $fe_table, $fe_company, hash( 'sha256', $fe_crash ), $fe_crash, $fe_at, str_repeat( 'a', 64 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness fixture
		$fe_recover = TZSEM_Smart_Task_Outbox::dispatch( 50 );
		$fe_row     = $fe_state_of( $fe_crash );
		fe_check( 'an expired lease from a crashed worker is recovered and settled locally',
			is_array( $fe_row ) && 'local' === $fe_row['state'] && 2 === (int) $fe_row['attempts'] && (int) $fe_recover['accepted'] === 0,
			is_array( $fe_row ) ? 'state=' . $fe_row['state'] . ' attempts=' . $fe_row['attempts'] : 'missing' );

		foreach ( array( $fe_rkey, $fe_bad, $fe_crash ) as $fe_k ) {
			$wpdb->delete( $fe_table, array( 'company_id' => $fe_company, 'task_key' => $fe_k ), array( '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness cleanup
		}
		wp_clear_scheduled_hook( TZSEM_Smart_Task_Outbox::HOOK );
	}

	// 1c. No hosted metering on Free (#542): every hosted feature and the legacy connector leave the usage
	// ledger, budget lock, rate window and server hold exactly as they were. The local refusal log
	// (TZSEM_AI_Connector::EVENT_OPTION) is a site-only record of each refused call, not metering, so it is left out.
	$fe_meter_snapshot = static function () use ( $wpdb ) {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $wpdb->esc_like( 'tzsem_ai' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness read
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( TZSEM_AI_Connector::EVENT_OPTION === $row['option_name'] ) { continue; }
			$out[ $row['option_name'] ] = hash( 'sha256', (string) $row['option_value'] );
		}
		return $out;
	};
	if ( class_exists( 'TZSEM_AI_Connector' ) ) {
		wp_cache_flush();
		$fe_meter_before = $fe_meter_snapshot();
		$fe_usage_before = TZSEM_AI_Connector::usage();
		$fe_probe_statuses = array();
		foreach ( array_keys( TZSEM_AI_Connector::features() ) as $fe_feature ) {
			$fe_res = TZSEM_AI_Connector::request( $fe_feature, array( 'question' => 'free metering probe' ) );
			$fe_probe_statuses[ (string) ( $fe_res['status'] ?? '' ) ] = true;
		}
		if ( class_exists( 'TZSEM_Hosted_AI_Connector' ) ) {
			foreach ( array( 'assistant', 'agent_team' ) as $fe_cap ) { TZSEM_Hosted_AI_Connector::request( $fe_cap, array( 'question' => 'free metering probe' ) ); }
		}
		wp_cache_flush();
		$fe_meter_after = $fe_meter_snapshot();
		fe_check( 'no hosted feature reserves or counts usage on Free', $fe_usage_before === TZSEM_AI_Connector::usage(), 'statuses=' . implode( ',', array_keys( $fe_probe_statuses ) ) );
		fe_check( 'no hosted AI ledger, lock, rate or hold option changes on Free', $fe_meter_before === $fe_meter_after,
			implode( ',', array_keys( array_diff_assoc( $fe_meter_after, $fe_meter_before ) + array_diff_key( $fe_meter_before, $fe_meter_after ) ) ) );
	}
	if ( class_exists( 'TZSEM_Smart_Tasks' ) && $fe_company > 0 ) {
		$fe_report = TZSEM_Smart_Tasks::report_completed( $fe_company, 'booking.reminder_delivered', 'free-egress-direct-' . wp_generate_password( 10, false, false ), 120 );
		fe_check( 'a direct Smart Task completion report stays local', is_array( $fe_report ) && true === ( $fe_report['local_only'] ?? false ) );
	}

	// 2. Every plugin cron event scheduled on the site, with its stored arguments, run twice as WP-Cron would.
	$fe_hooks_file = WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/tzsem-cron-hooks.php';
	$fe_hooks = is_readable( $fe_hooks_file ) ? (array) include $fe_hooks_file : array();
	fe_check( 'the plugin cron hook list is readable', count( $fe_hooks ) > 0, 'hooks=' . count( $fe_hooks ) );
	$fe_ran = array();
	$fe_errors = array();
	for ( $fe_round = 0; $fe_round < 2; $fe_round++ ) {
		foreach ( (array) _get_cron_array() as $fe_events ) {
			foreach ( (array) $fe_events as $fe_hook => $fe_instances ) {
				if ( ! in_array( $fe_hook, $fe_hooks, true ) ) { continue; }
				foreach ( (array) $fe_instances as $fe_event ) {
					try {
						do_action_ref_array( $fe_hook, isset( $fe_event['args'] ) ? (array) $fe_event['args'] : array() );
						$fe_ran[ $fe_hook ] = true;
					} catch ( Throwable $e ) {
						$fe_errors[ $fe_hook ] = get_class( $e );
					}
				}
			}
		}
	}
	ksort( $fe_ran );
	fe_check( 'scheduled plugin cron events run without an exception', array() === $fe_errors, implode( ',', array_map( static function ( $h, $c ) { return $h . ':' . $c; }, array_keys( $fe_errors ), $fe_errors ) ) );
	fe_check( 'at least one scheduled plugin cron event ran', count( $fe_ran ) > 0, implode( ',', array_keys( $fe_ran ) ) );

	// 3. Privacy export and erase for a local enquiry, with every registered exporter and eraser.
	$fe_email = 'free-egress-' . wp_generate_password( 10, false, false ) . '@example.test';
	$fe_enquiries = class_exists( 'TZSEM_Tables' ) ? $wpdb->prefix . TZSEM_Tables::ENQUIRIES : '';
	$fe_now = gmdate( 'Y-m-d H:i:s' );
	$fe_inserted = '' !== $fe_enquiries && $fe_company > 0 && false !== $wpdb->insert( $fe_enquiries, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness fixture
		'company_id' => $fe_company, 'name' => 'Free Egress Visitor', 'email' => $fe_email, 'enquiry' => 'Privacy export probe',
		'source' => 'harness', 'received_utc' => $fe_now, 'created' => $fe_now,
	) );
	fe_check( 'a local enquiry fixture is stored for the privacy check', $fe_inserted, $wpdb->last_error );
	$fe_exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
	$fe_erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
	$fe_plugin_exporters = array_filter( array_keys( $fe_exporters ), static function ( $k ) { return 0 === strpos( (string) $k, 'tzsem' ); } );
	fe_check( 'the plugin registers privacy exporters', count( $fe_plugin_exporters ) > 0, implode( ',', $fe_plugin_exporters ) );
	$fe_items = 0;
	$fe_export_errors = array();
	foreach ( $fe_exporters as $fe_key => $fe_exporter ) {
		if ( ! isset( $fe_exporter['callback'] ) || ! is_callable( $fe_exporter['callback'] ) ) { continue; }
		try {
			$fe_page = 1;
			do {
				$fe_out = call_user_func( $fe_exporter['callback'], $fe_email, $fe_page );
				if ( ! is_array( $fe_out ) ) { $fe_export_errors[ $fe_key ] = 'not_array'; break; }
				if ( 0 === strpos( (string) $fe_key, 'tzsem' ) ) { $fe_items += count( (array) ( $fe_out['data'] ?? array() ) ); }
				$fe_page++;
			} while ( empty( $fe_out['done'] ) && $fe_page < 20 );
		} catch ( Throwable $e ) {
			$fe_export_errors[ $fe_key ] = get_class( $e );
		}
	}
	fe_check( 'privacy export runs every exporter without an error', array() === $fe_export_errors, implode( ',', array_keys( $fe_export_errors ) ) );
	fe_check( 'privacy export returns the local enquiry', ! $fe_inserted || $fe_items > 0, 'items=' . $fe_items );
	$fe_removed = false;
	$fe_erase_errors = array();
	foreach ( $fe_erasers as $fe_key => $fe_eraser ) {
		if ( ! isset( $fe_eraser['callback'] ) || ! is_callable( $fe_eraser['callback'] ) ) { continue; }
		try {
			$fe_page = 1;
			do {
				$fe_out = call_user_func( $fe_eraser['callback'], $fe_email, $fe_page );
				if ( ! is_array( $fe_out ) ) { $fe_erase_errors[ $fe_key ] = 'not_array'; break; }
				if ( ! empty( $fe_out['items_removed'] ) && 0 === strpos( (string) $fe_key, 'tzsem' ) ) { $fe_removed = true; }
				$fe_page++;
			} while ( empty( $fe_out['done'] ) && $fe_page < 20 );
		} catch ( Throwable $e ) {
			$fe_erase_errors[ $fe_key ] = get_class( $e );
		}
	}
	fe_check( 'privacy erase runs every eraser without an error', array() === $fe_erase_errors, implode( ',', array_keys( $fe_erase_errors ) ) );
	$fe_left = '' === $fe_enquiries ? -1 : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE email = %s', $fe_enquiries, $fe_email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness read
	fe_check( 'privacy erase removes the local enquiry', ! $fe_inserted || ( $fe_removed && 0 === $fe_left ), 'left=' . $fe_left );
	if ( '' !== $fe_enquiries ) { $wpdb->delete( $fe_enquiries, array( 'email' => $fe_email ), array( '%s' ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable harness cleanup
} finally {
	foreach ( $fe_filters as $f ) { remove_filter( $f[0], $f[1], PHP_INT_MAX ); }
}

// 4. Nothing above tried to leave the site.
ksort( $fe_hosts );
fe_check( 'no WordPress HTTP attempt', 0 === $fe_counts['http'], 'hosts=' . implode( ',', array_keys( $fe_hosts ) ) );
fe_check( 'no hosted AI, pairing, plan check or suite-owner transport attempt', 0 === $fe_counts['connector'] + $fe_counts['pairing'] + $fe_counts['entitlements'] + $fe_counts['suite_owner'],
	'connector=' . $fe_counts['connector'] . ' pairing=' . $fe_counts['pairing'] . ' entitlements=' . $fe_counts['entitlements'] . ' suite_owner=' . $fe_counts['suite_owner'] );

echo 'Summary: ' . $GLOBALS['fe_pass'] . ' passed, ' . $GLOBALS['fe_fail'] . " failed\n";
if ( $GLOBALS['fe_fail'] > 0 ) { exit( 1 ); }
