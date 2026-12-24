/*
 * Scheduling & Enquiries Manager, calendar edit screen (admin only).
 * Moved out of the inline <script> blocks in tzsem-admin-int.inc.php (review item R2).
 * Server values are read from tzsemAdminIntData, set with wp_localize_script():
 *   builderUrl  - builder fallback script URL
 *   captchaUrl  - captcha image base URL
 */

function update_tz_sem_option()
{
    var seloption = document.tzsemformconf.fp_emailtomethod.selectedIndex;
    if (seloption == 0)
    {
        document.getElementById("tz_sem_destemails").style.display = '';
        document.getElementById("tz_sem_dropemails").style.display = 'none';
    }
    else
    {
        document.getElementById("tz_sem_destemails").style.display = 'none';
        document.getElementById("tz_sem_dropemails").style.display = '';
    }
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

    // "Next Step" buttons: formerly onclick="tzsemGoToStep(N);".
    $(document).on('click', '[data-tzsem-goto]', function(){
        tzsemGoToStep(parseInt(this.getAttribute('data-tzsem-goto'), 10));
    });
});

if (typeof jQuery === "undefined") {
    throw new Error("Scheduling & Enquiries Manager admin dependencies failed to load WordPress jQuery.");
}
window.$easyFormQuery = jQuery.noConflict();
if (typeof $tzsemformloadedflag == 'undefined')
{
    // Same-origin builder fallback, kept from the original template.
    document.write ("<"+"script type='text/javascript' src='" + tzsemAdminIntData.builderUrl + "'></"+"script>");
}

$easyFormQuery(document).ready(function() {
    var f = $easyFormQuery("#tzsemform").tzsemform();
    window['cff_form'] = f;
    f.fBuild.loadData("form_structure", "templates");

    $easyFormQuery("#saveForm").click(function() {
        return f.fBuild.saveData("form_structure");
    });
    $easyFormQuery("#form_structure").closest("form").on("submit", function(event) {
        if (!f.fBuild.saveData("form_structure")) { event.preventDefault(); return false; }
    });

    $easyFormQuery(".itemForm").click(function() {
        f.fBuild.addItem($easyFormQuery(this).attr("id"));
    });

    $easyFormQuery( ".itemForm" ).draggable({revert1: "invalid",helper: "clone",cursor: "move"});
    $easyFormQuery( "#tzsemform" ).droppable({
        accept: ".button",
        drop: function( event, ui ) {
            f.fBuild.addItem(ui.draggable.attr("id"));
        }
    });
});

var randcaptcha = 1;
function generateCaptcha()
{
    try
    {
        var d=new Date();
        var f = document.tzsemformconf;
        var qs = "&width="+f.cv_width.value;
        qs += "&height="+f.cv_height.value;
        qs += "&letter_count="+f.cv_chars.value;
        qs += "&min_size="+f.cv_min_font_size.value;
        qs += "&max_size="+f.cv_max_font_size.value;
        qs += "&noise="+f.cv_noise.value;
        qs += "&noiselength="+f.cv_noise_length.value;
        qs += "&bcolor="+f.cv_background.value.replace('#','');
        qs += "&border="+f.cv_border.value.replace('#','');
        qs += "&font="+f.cv_font.options[f.cv_font.selectedIndex].value;
        qs += "&r="+(randcaptcha++);

        document.getElementById("captchaimg").src = tzsemAdminIntData.captchaUrl + qs;
    } catch (e) {}
}

// Shows a warning under the "from" email field. Text only (no markup): the message is set with textContent.
function tz_sem_setEmailWarning(tagName, style, text)
{
    var box = document.getElementById("tz_sem_email_warning");
    box.textContent = "";
    if (text === "") return;
    var el = document.createElement(tagName);
    if (style !== "") el.setAttribute("style", style);
    el.textContent = text;
    box.appendChild(el);
}
function tz_sem_checkfromemail ()
{
    var em = document.getElementById("fp_from_email").value;
    var emtr = em.trim();
    if (em != emtr)
        document.getElementById("fp_from_email").value = emtr;
    if (em == '')
    {
        tz_sem_setEmailWarning("span", "color:red;font-weight:bold;", "Warning! This field is required and must contain a valid email address.");
    }
    else
    {
        emtr = emtr.toLowerCase();
        var idvalid = emtr.match(
          /^(([^<>()[\]\\.,;:\s@"]+(\.[^<>()[\]\\.,;:\s@"]+)*)|(".+"))@((\[[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\])|(([a-zA-Z\-0-9]+\.)+[a-zA-Z]{2,}))$/
        );
        if (!idvalid)
            tz_sem_setEmailWarning("span", "color:red", "Please be sure that this field contains a valid email address.");
        else
        {
            if (emtr.match(
                  /^(.*?(\bgmail\.com\b))$/
            ) || emtr.match(/^(.*?(\baol\.com\b))$/) || emtr.match(/^(.*?(\bhotmail\.com\b))$/) || emtr.match(/^(.*?(\byahoo\.com\b))$/) || emtr.match(/^(.*?(\boutlook\.com\b))$/))
            {
                tz_sem_setEmailWarning("div", "color:#006699;max-width:500px;border:1px dotted gray;padding:10px;", 'Note that if you use a "from" email from a public email service like "@hotmail.com", "@aol.com", "@outlook.com", "@gmail.com", ... it will be filtered by most antispam systems since the email will be identified as "not originated at the expected server". It is strongly recommended to use a "from" address that belongs to the website domain.');
            }
            else
                tz_sem_setEmailWarning("span", "", "");
        }
    }
}

// Event bindings that used to be onkeyup / onchange / onblur attributes in the template.
jQuery(function(){
    var $ = jQuery;
    $('#fp_from_email').on('keyup', function(){ tz_sem_checkfromemail(); });
    $('select[name="fp_emailtomethod"]').on('change', function(){ update_tz_sem_option(); });
    $('.tzsem-captcha-field').on('blur', function(){ generateCaptcha(); });
    $('select[name="cv_font"]').on('change', function(){ generateCaptcha(); });
});

jQuery( function() {
    jQuery( "#admin-tabs" ).tabs();
} );

generateCaptcha();
tz_sem_checkfromemail();
