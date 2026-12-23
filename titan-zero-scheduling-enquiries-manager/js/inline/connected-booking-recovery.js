/* An opaque, per-tab random token only. No contact details or booking information in browser storage. */
(function () {
    'use strict';
    function key(form) { return 'tzsem-booking-recovery-' + form.querySelector('[name="tzsem_recovery_form"]').value; }
    function token(form) { return sessionStorage.getItem(key(form)); }
    window.tzsemPrepareConnectedRecovery = function (form) {
        try {
            if (token(form)) return false;
            var bytes = crypto.getRandomValues(new Uint8Array(32));
            var value = Array.from(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
            sessionStorage.setItem(key(form), value);
            form.querySelector('[name="tzsem_recovery_token"]').value = value;
            return true;
        } catch (e) { return false; }
    };
    function showPending(form) {
        var box = form.querySelector('[data-tzsem-recovery]');
        if (!box) return;
        var pending;
        try { pending = token(form); } catch (e) { if (form.querySelector('[name="tzsem_recovery_token"]')) form.querySelector('[name="tzsem_recovery_token"]').value = ''; return; }
        if (!pending) return;
        // Move outside the form so the normal booking form cannot submit while recovery is unresolved.
        form.parentNode.insertBefore(box, form);
        form.hidden = true;
        form.addEventListener('submit', function (event) { event.preventDefault(); event.stopImmediatePropagation(); }, true);
        form.style.display = 'none';
        box.hidden = false;
        var status = box.querySelector('[role="status"]');
        var retry = box.querySelector('[data-retry]');
        var clear = box.querySelector('[data-clear]');
        retry.addEventListener('click', async function () {
            retry.disabled = true;
            try {
                var body = new URLSearchParams({action:'tzsem_booking_recover', nonce:box.dataset.nonce, token:pending, form:form.querySelector('[name="tzsem_recovery_form"]').value});
                var response = await fetch(box.dataset.url, {method:'POST', credentials:'same-origin', cache:'no-store', body:body});
                var result = await response.json();
                if (response.ok && result.status === 'confirmed' && /^[0-9a-f-]{36}$/.test(result.id)) {
                    status.textContent = box.querySelector('[data-confirmed]').textContent + ' ' + result.id;
                    retry.hidden = true;
                    clear.hidden = false;
                } else if (response.ok && result.status === 'existing') {
                    status.textContent = box.querySelector('[data-existing]').textContent;
                    retry.hidden = true;
                } else { throw new Error('unconfirmed'); }
            } catch (e) { status.textContent = box.querySelector('[data-failure]').textContent; }
            finally { retry.disabled = false; }
        });
        clear.addEventListener('click', function () { sessionStorage.removeItem(key(form)); window.location.reload(); });
    }
    function scan() { document.querySelectorAll('form.tz_sem_p_form').forEach(showPending); }
    scan();
    window.addEventListener('pageshow', function (event) { if (event.persisted) scan(); });
}());
