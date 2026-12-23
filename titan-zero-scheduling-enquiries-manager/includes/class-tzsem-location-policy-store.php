<?php
/**
 * Stored location policy rules for one company, and the atomic bulk enable and disable of them (issue #363, T2).
 *
 * The pure rules live in TZSEM_Location_Policy. This class reads and writes them, one option per company with
 * autoload off, so nothing leaks across companies. Rules and their audit are changed by one atomic,
 * revision-checked InnoDB statement; every selected rule validates before either record is changed. The operation log keeps actor, action, time and rule ids only.
 *
 * @package titan-zero-scheduling-enquiries-manager
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-delegated-roles.php';
require_once __DIR__ . '/class-tzsem-location-policy.php';
require_once __DIR__ . '/class-tzsem-transaction-storage.php';
require_once __DIR__ . '/class-tzsem-stored-data.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live revision-checked plugin option records.
final class TZSEM_Location_Policy_Store {

	const RULES_PREFIX = 'tzsem_location_policy_';
	const LOG_PREFIX   = 'tzsem_location_policy_log_';
	const LOG_CAP      = 200;

	/** Stored rules for a company, as saved. Use TZSEM_Location_Policy::validate_rule() before trusting one. */
	public static function rules( $company ) {
		$company = self::company( $company );
		$rules   = get_option( self::RULES_PREFIX . $company, array() );
		return is_array( $rules ) ? array_values( $rules ) : array();
	}

	/**
	 * Replaces the stored rules for a company. Every rule must validate and belong to that company, and ids must be
	 * unique. Any refusal throws and writes nothing.
	 *
	 * @throws InvalidArgumentException
	 */
	public static function save_rules( $company, $rules ) {
		$company = self::company( $company );
		if ( ! is_array( $rules ) ) { throw new InvalidArgumentException( 'invalid_policy_rules' ); }
		$clean = array();
		$seen  = array();
		foreach ( $rules as $raw ) {
			$rule = TZSEM_Location_Policy::validate_rule( $raw );
			if ( $rule['company_id'] !== $company ) { throw new InvalidArgumentException( 'cross_company_rule' ); }
			if ( isset( $seen[ $rule['id'] ] ) ) { throw new InvalidArgumentException( 'duplicate_rule_id' ); }
			$seen[ $rule['id'] ] = true;
			$clean[]             = $rule;
		}
		if ( false === update_option( self::RULES_PREFIX . $company, $clean, false ) && get_option( self::RULES_PREFIX . $company, null ) !== $clean ) { throw new RuntimeException( 'policy_write_failed' ); }
	}

	/**
	 * Enables or disables the selected rules in one atomic write.
	 *
	 * @param string[] $ids Rule ids, 1 to 100 unique ids.
	 * @return array ok (bool), code (string), count (int).
	 */
	public static function bulk_set_enabled( $company, $actor_id, $ids, $enabled, $now ) {
		$company = self::company( $company );
		global $wpdb;
		$rules_key = self::RULES_PREFIX . $company;
		$log_key   = self::LOG_PREFIX . $company;
		if ( ! is_object( $wpdb ) || ! TZSEM_Transaction_Storage::require_innodb( array( $wpdb->options ), $wpdb ) ) {
			return self::result( false, 'policy_storage_unavailable', 0 );
		}
		// The store is one option row per company. Use live values rather than
		// WordPress's potentially stale per-request/object cache.
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			list( $rule_ok, $rule_raw ) = self::stored_option( $rules_key );
			list( $log_ok, $log_raw ) = self::stored_option( $log_key );
			if ( ! $rule_ok || ! $log_ok ) { return self::result( false, 'policy_storage_unavailable', 0 ); }
			$rules = null === $rule_raw ? array() : TZSEM_Stored_Data::decode( $rule_raw );
			try {
				$updated = TZSEM_Location_Policy::bulk_set_enabled( $rules, $ids, $enabled, $company );
			} catch ( InvalidArgumentException $e ) {
				return self::result( false, $e->getMessage(), 0 );
			}
			$rows = null === $log_raw ? array() : TZSEM_Stored_Data::decode( $log_raw );
			if ( ! is_array( $rows ) ) { return self::result( false, 'policy_storage_unavailable', 0 ); }
			if ( null === $log_raw ) {
				// Legacy configurations may not have an audit row yet. Initialise
				// only the empty container; this is not an operation receipt.
				$insert = $wpdb->query( $wpdb->prepare(
					'INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)',
					$wpdb->options, $log_key, maybe_serialize( array() ), 'no'
				) );
				self::flush( $rules_key, $log_key );
				if ( false === $insert || ! empty( $wpdb->last_error ) ) { return self::result( false, 'policy_write_failed', 0 ); }
				// Another writer may have created it first. Re-read both actual revisions.
				continue;
			}
			$rows = array_values( $rows );
			$rows[] = array( 'at' => (int) $now, 'actor_id' => (int) $actor_id,
				'action' => 'policy_bulk_' . ( $enabled ? 'enable' : 'disable' ),
				'rule_ids' => array_values( $ids ) );
			if ( count( $rows ) > self::LOG_CAP ) { $rows = array_slice( $rows, -self::LOG_CAP ); }
			$next_rule = maybe_serialize( $updated );
			$next_log  = maybe_serialize( $rows );
			// One InnoDB statement updates both rows, with exact old revisions in
			// the WHERE clause. No two-write transaction/connection retry can
			// leave a new rule without its audit or vice versa. Concurrent bulk
			// changes retry against the newly committed complete pair.
			$changed = $wpdb->query( $wpdb->prepare(
				"UPDATE %i AS policy JOIN %i AS audit ON audit.option_name=%s
				 SET policy.option_value=%s,policy.autoload='no',audit.option_value=%s,audit.autoload='no'
				 WHERE policy.option_name=%s AND BINARY policy.option_value=BINARY %s AND BINARY audit.option_value=BINARY %s",
				$wpdb->options, $wpdb->options, $log_key, $next_rule, $next_log, $rules_key, $rule_raw, $log_raw
			) );
			$failed = false === $changed || ! empty( $wpdb->last_error );
			self::flush( $rules_key, $log_key );
			if ( $failed ) { return self::result( false, 'policy_write_failed', 0 ); }
			if ( 1 === $changed || 2 === $changed ) {
				$expected = (int) ( $next_rule !== $rule_raw ) + (int) ( $next_log !== $log_raw );
				if ( $changed < $expected ) { return self::result( false, 'policy_write_failed', 0 ); }
				return self::result( true, $enabled ? 'enabled' : 'disabled', count( $ids ) );
			}
			list( $rule_ok, $current_rule ) = self::stored_option( $rules_key );
			list( $log_ok, $current_log ) = self::stored_option( $log_key );
			if ( ! $rule_ok || ! $log_ok ) { return self::result( false, 'policy_storage_unavailable', 0 ); }
			// An identical committed pair may be the same request retried by
			// wpdb after an ambiguous connection acknowledgement. Verify both
			// records; do not append a duplicate identical audit event.
			if ( $current_rule === $next_rule && $current_log === $next_log ) {
				return self::result( true, $enabled ? 'enabled' : 'disabled', count( $ids ) );
			}
			if ( $current_rule === $rule_raw && $current_log === $log_raw ) {
				return self::result( false, 'policy_write_failed', 0 );
			}
		}
		return self::result( false, 'policy_conflict', 0 );
	}

	private static function stored_option( $key ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key ) );
		return array( empty( $wpdb->last_error ), $raw );
	}

	private static function flush( $rules_key, $log_key ) {
		foreach ( array( $rules_key, $log_key, 'alloptions', 'notoptions' ) as $key ) { wp_cache_delete( $key, 'options' ); }
	}

	/** Operation log for a company, newest first. Read-only. */
	public static function log( $company ) {
		$company = self::company( $company );
		$rows    = get_option( self::LOG_PREFIX . $company, array() );
		return array_reverse( is_array( $rows ) ? array_values( $rows ) : array() );
	}

	private static function company( $company ) {
		$company = (string) $company;
		if ( ! preg_match( TZSEM_Delegated_Roles::ID_PATTERN, $company ) ) { throw new InvalidArgumentException( 'invalid_company_id' ); }
		return $company;
	}

	private static function result( $ok, $code, $count ) {
		return array( 'ok' => (bool) $ok, 'code' => (string) $code, 'count' => (int) $count );
	}
}
