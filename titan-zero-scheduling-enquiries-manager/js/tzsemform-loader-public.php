<?php
/* Scheduling & Enquiries Manager: modified inherited file mapped from Appointment Hour Booking 1.5.98, js/fbuilder-loader-public.php. Changes recorded 2026-11-15; this attribution notice added 2026-12-24. See INHERITED-FILE-CHANGES.txt and THIRD-PARTY-NOTICES.txt. */


if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

header('Content-Type: application/javascript; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store'); 

require __DIR__ . '/tzsem-form-json.js';
require __DIR__ . '/jquery.validate.js';


?>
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
        $tzsem_md = dir( dirname( __FILE__ )."/modules" );
		$tzsem_modules_files = array();
        while( false !== ( $tzsem_local_entry = $tzsem_md->read() ) ) 
		{    
            if ( strlen( $tzsem_local_entry ) > 3 && is_dir( $tzsem_md->path.'/'.$tzsem_local_entry ) )
			{
				if ( file_exists( $tzsem_md->path.'/'.$tzsem_local_entry.'/public' ) )
				{
					$m = dir( $tzsem_md->path.'/'.$tzsem_local_entry.'/public' );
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
    require __DIR__ . '/tzsem-public-accessibility.js';
    require __DIR__ . '/tzsem-calendar.js';
    require __DIR__ . '/tzsemform-core-public.jquery.js';
    try {
        $tzsem_d = dir( dirname( __FILE__ )."/tzsemform-public-fields" );
		$tzsem_controls_files = array();
        while (false !== ($tzsem_local_entry = $tzsem_d->read())) {            
            if (strlen($tzsem_local_entry) > 3 && strtolower(substr($tzsem_local_entry,strlen($tzsem_local_entry)-3)) == '.js')
                if ( file_exists( $tzsem_d->path.'/'.$tzsem_local_entry ) )
                    $tzsem_controls_files[] = $tzsem_d->path.'/'.$tzsem_local_entry;
        }
		sort( $tzsem_controls_files );
		foreach( $tzsem_controls_files as $tzsem_file_path )
		{
			require $tzsem_file_path;
		}
    } catch (Exception $e) {
        // ignore the error
    }
?>
        var fcount = 1;
        var fcount_tags = 1;
        var fnum = "_"+fcount; 
        var tz_sem_avoid_hidden = false;
        while (20>fcount || typeof window["tz_sem_scheduling_tz_sem_form_config"+fnum] != "undefined")
        {
            try {
            var tz_sem_scheduling_tz_sem_form_config = window["tz_sem_scheduling_tz_sem_form_config"+fnum];
            while (20>fcount_tags && !$("#tz_sem_form_"+fcount_tags).length)
                fcount_tags++;
            tz_sem_scheduling_tz_sem_form_config = $.parseJSON(tz_sem_scheduling_tz_sem_form_config.obj);
            tz_sem_scheduling_tz_sem_form_config.identifier = "_"+fcount_tags;
            
                var opt_identifier = $("#fieldlist_"+fcount_tags);
                opt_identifier.attr("fcount_tags",fcount_tags); 
                opt_identifier.attr("fnum",fnum); 
                opt_identifier.addClass("tz_sem_avoid_hidden")
                var f = $("#tz_sem_form_"+fcount_tags).tzsemform(tz_sem_scheduling_tz_sem_form_config);
			    f.fBuild.loadData("form_structure_"+fcount_tags);
			    $.tzsemform.configValidate($("#tz_sem_scheduling_pform_"+fcount_tags));   
			    if((typeof opt_identifier.attr("fnum") !== 'undefined') && !opt_identifier.is(':hidden'))
			        $(opt_identifier).addClass("tz_sem_v_v");
			    else
			        tz_sem_avoid_hidden = true;
			            
     		} catch (e) {}
	    	fcount++;
            fcount_tags++;
	    	fnum = "_"+fcount;
	    }
	    
	    if (tz_sem_avoid_hidden)
	        $( document ).each(
	            function()
	            {
	            	(new MutationObserver(
	            		function(mutationsList, observer)
	            		{   
	            			for(let k in mutationsList)
	            			{
	            			    var mutation = mutationsList[k];
	            				if (mutation.type === 'childList')
	            				{
	            					if(mutation.addedNodes.length)
	            					{
	            						try{ 
	            						    $(".tz_sem_avoid_hidden").each(function(){
	            						        var opt_identifier= $("#"+$(this).attr("id"));
	            						        if((typeof opt_identifier.attr("fnum") !== 'undefined') && !opt_identifier.is(':hidden') && !opt_identifier.hasClass("tz_sem_v_v"))
	            						        {
	            						            $(opt_identifier).addClass("tz_sem_v_v");
	            						            var fnum = opt_identifier.attr("fnum");   
                                                    var fcount_tags = opt_identifier.attr("fcount_tags");
	            						            var tz_sem_scheduling_tz_sem_form_config = window["tz_sem_scheduling_tz_sem_form_config"+fnum];
                                                    tz_sem_scheduling_tz_sem_form_config = $.parseJSON(tz_sem_scheduling_tz_sem_form_config.obj);
                                                    tz_sem_scheduling_tz_sem_form_config.identifier = "_"+fcount_tags;
	            						            var f = $("#tz_sem_form_"+fcount_tags).tzsemform(tz_sem_scheduling_tz_sem_form_config);
			                                        f.fBuild.loadData("form_structure_"+fcount_tags);
	            						            $.tzsemform.configValidate(opt_identifier.closest("form"));
	            						        }
	            						    })
	            						}catch(err){}
	            					}
	            				}
	            			}
	            		}
	            	)).observe(this, { childList: true, subtree: true });
	            }
	        );
})(tzsemformjQuery);
});