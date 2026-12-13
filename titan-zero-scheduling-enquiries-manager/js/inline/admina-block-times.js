/*
 * Scheduling & Enquiries Manager, block times screen (admin only).
 * Moved out of the inline <script> block in tzsem-admin-int-block-times.inc.php (review item R2).
 * Server strings come from tzsemBlockTimesData, set with wp_localize_script().
 */

function validateblockedmultiple() {
    if (document.getElementById("bdate").value == '')
    {
        alert(tzsemBlockTimesData.selectDateMessage);
        return false;
    }
    else
        return true;
}

jQuery(function(){
    var $ = jQuery;
    $(document).on('click', '.tzsem-step', function(){
        var s = $(this).data('step');
        tzsemGoToStep(s);
    });

    window['tzsemGoToStep'] = function(s){
        $('.tzsem-step.tzsem-step-active').removeClass('tzsem-step-active');
        $('.tzsem-step[data-step="'+s+'"]').addClass('tzsem-step-active');
        $('.tzsem-adintsection.tzsem-adintsection-active').removeClass('tzsem-adintsection-active');
        $('.tzsem-adintsection[data-step="'+s+'"]').addClass('tzsem-adintsection-active');
        $(window).scrollTop( $("#topadminsection").offset().top );
    };

    // Formerly onsubmit="return validateblockedmultiple();" on the form.
    $('#tz_sem_scheduling_pform_2').on('submit', function(){
        return validateblockedmultiple();
    });

    var dates = [];
    $("#tz_sem_bt_datepicker").datepicker({
        dateFormat: 'yy-mm-dd',
        firstDay: 0,
        beforeShowDay: function(d) {
            var dd = $.datepicker.formatDate("yy-mm-dd", d);
            for (var i = 0; i < dates.length; i++)
            {
                if (dates[i] == dd) {
                    return [true, 'tz_sem_bt_selected'];
                }
            }
            setTimeout(function () {
                $(".ui-state-active").removeClass("ui-state-active");
            },20);
            return [true, ''];
        },
        onSelect: function(selectedDate) {
            if ($.inArray(selectedDate,dates) > -1)
                dates.splice($.inArray(selectedDate,dates), 1);
            else
                dates[dates.length] = selectedDate;
            $("#bdate").val(dates.join(","));
            $(".ui-state-active").removeClass("ui-state-active");
        }
    });
});

jQuery( function() {
    jQuery( "#admin-tabs" ).tabs();
} );
