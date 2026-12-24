<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, js/fbuilder-loader-admin.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

header('Content-Type: application/javascript; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store'); 

require __DIR__ . '/tzsem-form-json.js';

?>

$tzsemformloadedflag = true;

tzsemformjQuery = (typeof tzsemformjQuery != 'undefined' ) ? tzsemformjQuery : jQuery;
tzsemformjQuery(function(){
(function($) {
	// Namespace of tzsemform
	$.tzsemform = $.tzsemform || {};
	$.tzsemform[ 'objName' ] = 'tzsemformjQuery';
	
<?php
	// Load Module files
	try 
	{
        $tzsem_md = dir( dirname( __FILE__ )."/modules");
		$tzsem_modules_files = array();
        while( false !== ( $tzsem_local_entry = $tzsem_md->read() ) ) 
		{    
            if ( strlen( $tzsem_local_entry ) > 3 && is_dir( $tzsem_md->path.'/'.$tzsem_local_entry ) )
			{
				if ( file_exists( $tzsem_md->path.'/'.$tzsem_local_entry.'/admin' ) )
				{
					$m = dir( $tzsem_md->path.'/'.$tzsem_local_entry.'/admin' );
					while( false !== ( $tzsem_mentry = $m->read() ) )
					{	
						if( strlen( $tzsem_mentry ) > 3 && strtolower( substr( $tzsem_mentry, strlen( $tzsem_mentry ) - 3 ) ) == '.js' )
						{
							$tzsem_modules_files[] = $m->path.'/'.$tzsem_mentry;
						}
					}
				}	
						
			}			
        }
		sort( $tzsem_modules_files );
		foreach( $tzsem_modules_files as $tzsem_file_path )
		{
			require $tzsem_file_path;
		}
	} 
	catch (Exception $e) 
	{
        // ignore the error
    }

	// Load Control files
    require __DIR__ . '/tzsemform-core-admin.jquery.js';
    try 
	{
        $tzsem_d = dir( dirname( __FILE__ )."/tzsemform-admin-fields" );
		$tzsem_controls_files = array();
		while (false !== ($tzsem_local_entry = $tzsem_d->read())) 
		{            
            if (strlen($tzsem_local_entry) > 3 && strtolower(substr($tzsem_local_entry,strlen($tzsem_local_entry)-3)) == '.js')
			{
				if (file_exists( $tzsem_d->path.'/'.$tzsem_local_entry ) )
				{
                    $tzsem_controls_files[] =  $tzsem_d->path.'/'.$tzsem_local_entry;
				}
			}	
        }
		sort( $tzsem_controls_files );
		foreach( $tzsem_controls_files as $tzsem_file_path )
		{
			require $tzsem_file_path;
		}
	} 
	catch (Exception $e) 
	{
        // ignore the error
    }

?>
	// Global events
	$('[name="paypal_recurrent"]').change( function(){
		if( $( this ).val() == 'field' ) $( '[name="paypal_recurrent_field"]' ).show();
		else $( '[name="paypal_recurrent_field"]' ).hide();
	} );
})(tzsemformjQuery);
});
