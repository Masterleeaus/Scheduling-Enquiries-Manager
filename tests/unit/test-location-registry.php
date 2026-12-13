<?php
function tzsem_test_location_registry() {
	$R   = 'TZSEM_Location_Registry';
	$loc = function ( $id, $extra = array() ) {
		return array_merge( array( 'id' => $id, 'name' => 'Site ' . $id, 'timezone' => 'Australia/Melbourne', 'status' => 'active' ), $extra );
	};

	// Validation: a well-formed location is normalised; the name is trimmed and status defaults to active.
	$ok = $R::validate( array( 'id' => 'loc-a', 'name' => '  Richmond  ', 'timezone' => 'Australia/Melbourne' ) );
	tzsem_assert_same( array( 'id' => 'loc-a', 'name' => 'Richmond', 'timezone' => 'Australia/Melbourne', 'status' => 'active' ), $ok, 'valid location is normalised with trimmed name and active status' );
	tzsem_assert( 'UTC' === $R::validate( $loc( 'loc-u', array( 'timezone' => 'UTC' ) ) )['timezone'], 'UTC is an accepted time zone' );

	// Malformed input throws.
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc a' ) ); }, 'id with a space is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( str_repeat( 'x', 65 ) ) ); }, 'id longer than 64 characters is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-b', array( 'id' => 42 ) ) ); }, 'non-string id is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-b', array( 'name' => '   ' ) ) ); }, 'blank name is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-b', array( 'name' => str_repeat( 'n', 121 ) ) ) ); }, 'name over 120 bytes is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-b', array( 'name' => "Bad\x07name" ) ) ); }, 'name with a control character is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-b', array( 'timezone' => 'Mars/Olympus' ) ) ); }, 'unknown time zone is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-b', array( 'timezone' => '+10:00' ) ) ); }, 'offset-style time zone is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-b', array( 'status' => 'deleted' ) ) ); }, 'unknown status is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-b', array( 'address' => '1 Main St' ) ) ); }, 'unknown key is refused (no free-form data)' );
	tzsem_throws( function () use ( $R ) { $R::validate( 'loc-a' ); }, 'a bare string is not a location' );

	// Add: new locations are active, ids are unique, and the list is capped.
	$list = $R::add( array(), $loc( 'loc-a' ) );
	tzsem_assert( 1 === count( $list ) && 'loc-a' === $list[0]['id'], 'add appends a new location' );
	tzsem_throws( function () use ( $R, $list, $loc ) { $R::add( $list, $loc( 'loc-a', array( 'name' => 'Copy' ) ) ); }, 'duplicate id is refused on add' );
	tzsem_throws( function () use ( $R, $loc ) { $R::add( array(), $loc( 'loc-z', array( 'status' => 'archived' ) ) ); }, 'a new location cannot start archived' );
	$full = array();
	for ( $i = 0; $i < $R::MAX_LOCATIONS; $i++ ) { $full[] = $loc( 'full-' . $i ); }
	tzsem_throws( function () use ( $R, $full, $loc ) { $R::add( $full, $loc( 'one-more' ) ); }, 'location limit is enforced' );

	// Update: name, time zone and status can change; the id cannot; unknown ids throw.
	$two    = $R::add( $R::add( array(), $loc( 'loc-a' ) ), $loc( 'loc-b' ) );
	$renamed = $R::update( $two, 'loc-a', array( 'name' => 'Renamed', 'timezone' => 'UTC' ) );
	tzsem_assert( 'Renamed' === $R::find( $renamed, 'loc-a' )['name'] && 'UTC' === $R::find( $renamed, 'loc-a' )['timezone'], 'update changes name and time zone' );
	tzsem_assert( 'Site loc-b' === $R::find( $renamed, 'loc-b' )['name'], 'update leaves other locations unchanged' );
	tzsem_assert( $two !== $renamed && 'Site loc-a' === $R::find( $two, 'loc-a' )['name'], 'update returns a new list and does not mutate the input' );
	tzsem_throws( function () use ( $R, $two ) { $R::update( $two, 'loc-a', array( 'id' => 'other' ) ); }, 'update cannot change the id' );
	tzsem_throws( function () use ( $R, $two ) { $R::update( $two, 'loc-a', array( 'name' => '' ) ); }, 'update re-validates the name' );
	tzsem_throws( function () use ( $R, $two ) { $R::update( $two, 'missing', array( 'name' => 'X' ) ); }, 'update of an unknown location throws' );

	// Archive and restore keep the record. An archived location is not active.
	$archived = $R::update( $two, 'loc-b', array( 'status' => 'archived' ) );
	tzsem_assert( ! $R::is_active( $archived, 'loc-b' ) && $R::is_active( $archived, 'loc-a' ), 'archived location is not active; others are' );
	tzsem_assert( 2 === count( $archived ), 'archive keeps the record (nothing is deleted)' );
	tzsem_assert( array( 'loc-a' ) === $R::active_ids( $archived ), 'active_ids lists only active locations' );
	$restored = $R::update( $archived, 'loc-b', array( 'status' => 'active' ) );
	tzsem_assert( $R::is_active( $restored, 'loc-b' ), 'restore makes the location active again' );
	tzsem_assert( ! $R::is_active( $two, 'unregistered-id' ) && null === $R::find( $two, 'unregistered-id' ), 'an unregistered id is never active' );

	// Stored lists: malformed and duplicate records are skipped and counted, never repaired.
	$raw    = array( $loc( 'st-1' ), 'junk', $loc( 'st-1', array( 'name' => 'Dup' ) ), $loc( 'st-2', array( 'timezone' => 'Nope/Zone' ) ), $loc( 'st-3', array( 'status' => 'archived' ) ) );
	$stored = $R::stored( $raw );
	tzsem_assert( 3 === $stored['skipped'], 'stored list skips a non-location string, a bad time zone and a duplicate id (3 skipped)' );
	tzsem_assert_same( array( 'st-1', 'st-3' ), array_column( $stored['locations'], 'id' ), 'stored list keeps only the valid, first-seen records' );
	tzsem_assert( array() === $R::stored( 'not-an-array' )['locations'] && 0 === $R::stored( null )['skipped'], 'non-array stored value yields an empty list' );

	// Optional bookable hours per week (owner decision, issue #533): a whole number from 1 to 168; 0 or empty means not set.
	tzsem_assert_same( 38, $R::validate( $loc( 'loc-h', array( 'weekly_hours' => 38 ) ) )['weekly_hours'], 'weekly hours are kept when set' );
	tzsem_assert( ! array_key_exists( 'weekly_hours', $R::validate( $loc( 'loc-h', array( 'weekly_hours' => 0 ) ) ) ), 'zero weekly hours means not set' );
	tzsem_assert( ! array_key_exists( 'weekly_hours', $R::validate( $loc( 'loc-h', array( 'weekly_hours' => '' ) ) ) ), 'empty weekly hours means not set' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-h', array( 'weekly_hours' => 169 ) ) ); }, 'more than 168 weekly hours is refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-h', array( 'weekly_hours' => -1 ) ) ); }, 'negative weekly hours are refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-h', array( 'weekly_hours' => '38; drop' ) ) ); }, 'non-numeric weekly hours are refused' );
	tzsem_throws( function () use ( $R, $loc ) { $R::validate( $loc( 'loc-h', array( 'weekly_hours' => 7.5 ) ) ); }, 'fractional weekly hours are refused' );
	$list = $R::update( array( $R::validate( $loc( 'loc-h', array( 'weekly_hours' => 40 ) ) ) ), 'loc-h', array( 'weekly_hours' => 0 ) );
	tzsem_assert( ! array_key_exists( 'weekly_hours', $list[0] ), 'an update can clear weekly hours' );
	$cap = $R::capacity_minutes( array(
		$R::validate( $loc( 'c1', array( 'weekly_hours' => 35 ) ) ),
		$R::validate( $loc( 'c2' ) ),
		$R::validate( $loc( 'c3', array( 'weekly_hours' => 70, 'status' => 'archived' ) ) ),
	), 14 );
	tzsem_assert_same( array( 'c1' => 4200 ), $cap, 'capacity counts only active locations with weekly hours (35 h x 2 weeks = 4200 min)' );
	tzsem_assert_same( array(), $R::capacity_minutes( array( $R::validate( $loc( 'c1', array( 'weekly_hours' => 35 ) ) ) ), 0 ), 'no capacity for a range of no days' );
}

// Run on its own (php tests/unit/<this file>): one PASS or FAIL line per assertion, exit 1 on failure (issue #192).
if ( ! defined( 'TZSEM_UNIT_FILE_RUNNER' ) && realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	require_once __DIR__ . '/tzsem-standalone-runner.php';
	exit( tzsem_standalone_run( __FILE__ ) );
}
