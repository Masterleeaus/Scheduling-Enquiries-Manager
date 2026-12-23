<?php
/** Disposable installed WordPress race fixture. Operates only synthetic marked calendars. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
global $wpdb;
foreach ( array( 'class-tzsem-intake-mode.php', 'class-tzsem-transaction-storage.php', 'class-tzsem-final-booking-write.php', 'class-tzsem-booking-create-transaction.php' ) as $file ) { require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/' . $file; }
$mode = getenv( 'TZSEM_AUTHORITY_MODE' ); $id = (int) getenv( 'TZSEM_AUTHORITY_FORM' );
$marker = getenv( 'TZSEM_AUTHORITY_MARKER' );
$forms = $wpdb->prefix . TZSEM_Tables::FORMS; $bookings = $wpdb->prefix . TZSEM_Tables::BOOKINGS;
$company = (int) TZSEM_Scoped_Store::company_for_form( 1 );
function authority_assert( $ok, $message ) { if ( ! $ok ) { WP_CLI::error( $message ); } }
if ( 'setup' === $mode ) {
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=1', $forms ), ARRAY_A );
    authority_assert( is_array( $row ) && $company > 0, 'fixture source unavailable' );
    unset( $row['id'] ); $row['form_name'] = 'TZSEM synthetic authority race ' . bin2hex( random_bytes( 8 ) );
    $row['form_structure'] = wp_json_encode( array( array(
        array( 'ftype'=>'fapp','name'=>'fieldname1','services'=>array(array('idx'=>'test','name'=>'Synthetic service','duration'=>60,'capacity'=>1)) ),
        array( 'ftype'=>'ftext','name'=>'name','title'=>'Name' ),
    ), array() ) );
    authority_assert( false !== $wpdb->insert( $forms, $row ), 'fixture insert failed' );
    echo 'TZSEM_AUTHORITY_FORM=' . (int) $wpdb->insert_id . "\n"; exit;
}
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=%d AND company_id=%d', $forms, $id, $company ), ARRAY_A );
authority_assert( is_array( $row ) && 0 === strpos( $row['form_name'], 'TZSEM synthetic authority race ' ), 'not a synthetic fixture' );
$mapping = array( 'local_company_id'=>$company,'company_uuid'=>'11111111-1111-4111-8111-111111111111','calendar_id'=>'22222222-2222-4222-8222-222222222222','timezone'=>'UTC','field'=>'fieldname1','name_field'=>'name','phone_field'=>'','services'=>array('test'=>'33333333-3333-4333-8333-333333333333'),'form_revision'=>TZSEM_Connected_Booking::form_revision( $row ) );
$reflect = new ReflectionMethod( 'TZSEM_Connected_Booking_Admin', 'form' ); $reflect->setAccessible( true ); $expected = $reflect->invoke( null, $row );
authority_assert( is_array( $expected ), 'invalid fixture form' );
$key = TZSEM_Connected_Booking::MAP_PREFIX . $id;
if ( 'pin' === $mode ) {
    authority_assert( is_array( TZSEM_Connected_Booking::validated_mapping( $wpdb, $id ) ), 'reviewed pin unavailable' );
    $wpdb->update( $forms, array( 'cu_user_email_field'=>'unreviewed_field' ), array( 'id'=>$id, 'company_id'=>$company ) );
    authority_assert( false === TZSEM_Connected_Booking::validated_mapping( $wpdb, $id ) && ! TZSEM_Connected_Booking::local_write_allowed( $id ), 'email source drift accepted or fell back' );
    $wpdb->update( $forms, array( 'cu_user_email_field'=>$row['cu_user_email_field'], 'form_structure'=>$row['form_structure'] . ' ' ), array( 'id'=>$id, 'company_id'=>$company ) );
    authority_assert( false === TZSEM_Connected_Booking::validated_mapping( $wpdb, $id ) && ! TZSEM_Connected_Booking::local_write_allowed( $id ), 'shape drift accepted or fell back' );
    $wpdb->update( $forms, array( 'form_structure'=>$row['form_structure'] ), array( 'id'=>$id, 'company_id'=>$company ) );
    authority_assert( is_array( TZSEM_Connected_Booking::validated_mapping( $wpdb, $id ) ), 'restored exact reviewed structure refused' );
    echo "TZSEM_AUTHORITY_PIN=verified\n"; exit;
}
if ( 'cleanup' === $mode ) { delete_option( $key ); $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE formid=%d AND company_id=%d', $bookings, $id, $company ) ); foreach ( $ids as $booking_id ) { $wpdb->delete( $wpdb->prefix . TZSEM_Tables::PIPELINE_EVENTS, array( 'booking_id'=>(int)$booking_id, 'company_id'=>$company ) ); $wpdb->delete( $wpdb->prefix . TZSEM_Tables::PIPELINE, array( 'booking_id'=>(int)$booking_id, 'company_id'=>$company ) ); } $wpdb->delete( $bookings, array( 'formid'=>$id, 'company_id'=>$company ) ); $wpdb->delete( $forms, array( 'id'=>$id, 'company_id'=>$company ) ); exit; }
if ( 'count' === $mode ) { echo 'TZSEM_AUTHORITY_ROWS=' . (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE formid=%d', $bookings, $id ) ) . "\n"; exit; }
if ( 'map' === $mode || 'map_hold' === $mode || 'rebind' === $mode ) {
    if ( 'map_hold' === $mode ) {
        add_action( 'add_option', static function( $name ) use ( $key, $marker ) { if ( $name === $key ) { file_put_contents( $marker, 'locked' ); usleep( 2000000 ); } }, 10, 1 );
    }
    if ( 'rebind' === $mode ) { $mapping['calendar_id'] = '44444444-4444-4444-8444-444444444444'; }
    $ok = TZSEM_Connected_Booking_Admin::save_initial( $wpdb, $id, $company, $expected, $mapping );
    echo 'TZSEM_AUTHORITY_MAP=' . ( $ok ? 'saved' : 'refused' ) . "\n"; exit;
}
if ( 'pipeline_hold' === $mode || 'pipeline' === $mode ) {
    if ( 'pipeline_hold' === $mode ) {
        add_filter( 'query', static function( $query ) use ( $marker, $bookings ) {
            if ( 0 === strpos( $query, 'INSERT INTO `' . $bookings . '`' ) ) { file_put_contents( $marker, 'locked' ); usleep( 2000000 ); }
            return $query;
        } );
    }
    $res = TZSEM_Pipeline::intake( $id, array( 'slot'=>gmdate( 'Y-m-d', time()+30*DAY_IN_SECONDS ) . ' 09:00', 'name'=>'Synthetic pipeline race', 'email'=>'pipeline-race@example.test', 'service_type'=>'test' ), 'scheduling' );
    echo 'TZSEM_AUTHORITY_PIPELINE=' . ( ! empty( $res['ok'] ) ? 'success' : ( $res['error'] ?? 'failed' ) ) . "\n"; exit;
}
$booking = array( 'formid'=>$id,'time'=>current_time('mysql'),'ipaddr'=>'','notifyto'=>'','posted_data'=>'x','data'=>'synthetic authority race','whoadded'=>'1' );
$params = array( 'name'=>'Synthetic fixture' );
if ( 'local_hold' === $mode ) {
    $res = TZSEM_Booking_Create_Transaction::create_series( $wpdb, $company, array( array( 'initial_row'=>$booking,'params'=>$params ) ), 'instant', static function() use ( $marker ) { file_put_contents( $marker, 'locked' ); usleep( 2000000 ); return true; } );
} elseif ( 'local' === $mode ) {
    $res = TZSEM_Booking_Create_Transaction::create( $wpdb, $company, $booking, $params, 'instant' );
} else { WP_CLI::error( 'unknown fixture mode' ); }
echo 'TZSEM_AUTHORITY_LOCAL=' . $res['status'] . "\n";
