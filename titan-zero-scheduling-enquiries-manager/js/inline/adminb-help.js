/*
 * Scheduling & Enquiries Manager, Help and FAQ (tzsem-help.inc.php). Filters the help items as the visitor types.
 */
(function () {
    'use strict';

    function filterHelp() {
        var q = document.getElementById('tzsem-help-search-input').value.trim().toLowerCase();
        var shown = 0;
        document.querySelectorAll('#tzsem-help-content .tzsem-help-item').forEach(function (el) {
            var match = q === '' || el.textContent.toLowerCase().indexOf(q) !== -1;
            el.classList.toggle('tzsem-help-hidden', !match);
            if (match) { shown++; }
            if (q !== '' && match && el.tagName === 'DETAILS') { el.open = true; }
        });
        document.querySelectorAll('#tzsem-help-content .tzsem-help-section').forEach(function (sec) {
            var visible = sec.querySelectorAll('.tzsem-help-item:not(.tzsem-help-hidden)').length > 0;
            sec.classList.toggle('tzsem-help-hidden', !visible);
            var heading = sec.previousElementSibling;
            if (heading && heading.tagName === 'H2') { heading.classList.toggle('tzsem-help-hidden', !visible); }
        });
        var empty = document.getElementById('tzsem-help-empty');
        if (empty) { empty.classList.toggle('tzsem-help-hidden', q === '' || shown > 0); }
    }

    var input = document.getElementById('tzsem-help-search-input');
    if (input) { input.addEventListener('input', filterHelp); }
})();
