/*
 * Scheduling & Enquiries Manager, calendars list (admin only).
 * Moved out of the inline <script> block in tzsem-admin-int-list.inc.php (review item R2).
 * Server values come from tzsemListData, set with wp_localize_script():
 *   page     - admin menu slug
 *   nonce    - list nonce for POST-only calendar mutations
 *   redirect - set after a new calendar is created; empty otherwise
 * Buttons carry data-tzsem-action (function name) and data-tzsem-id (calendar id).
 */

// Submit state-changing operations as POST, never through navigable GET URLs.
function tz_sem_submitMutation(action, id, name) {
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = 'admin.php?page=' + encodeURIComponent(tzsemListData.page);
    function field(key, value) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = key;
        input.value = String(value);
        form.appendChild(input);
    }
    field('anonce', tzsemListData.nonce);
    field(action, action === 'a' ? '1' : id);
    if (action === 'a' || action === 'u') field('name', name);
    document.body.appendChild(form);
    form.submit();
}

function tz_sem_addItem() {
    var input = document.getElementById('tz_sem_itemname');
    if (!input || !input.value.trim()) return false;
    tz_sem_submitMutation('a', 0, input.value);
    return false;
}

function tz_sem_updateItem(id) {
    var input = document.getElementById('calname_' + id);
    if (!input || !input.value.trim()) return false;
    tz_sem_submitMutation('u', id, input.value);
    return false;
}

function tz_sem_cloneItem(id) {
    tz_sem_submitMutation('c', id, '');
}

function tz_sem_manageSettings(id)
{
    document.location = 'admin.php?page=' + tzsemListData.page + '&cal=' + id + '&r=' + Math.random();
}

function tz_sem_publish(id)
{
    document.location = 'admin.php?page=' + tzsemListData.page + '&pwizard=1&cal=' + id + '&r=' + Math.random();
}

function tz_sem_addbk(id)
{
    document.location = 'admin.php?page=' + tzsemListData.page + '&addbk=1&cal=' + id + '&r=' + Math.random();
}

function tz_sem_blocktimes(id)
{
    document.location = 'admin.php?page=' + tzsemListData.page + '&blocktimes=1&cal=' + id + '&r=' + Math.random();
}

function tz_sem_viewMessages(id)
{
    document.location = 'admin.php?page=' + tzsemListData.page + '&cal=' + id + '&list=1&r=' + Math.random();
}

function tz_sem_viewSchedule(id)
{
    document.location = 'admin.php?page=' + tzsemListData.page + '&cal=' + id + '&schedule=1&calendarview=1&r=' + Math.random();
}

function tz_sem_viewReport(id)
{
    document.location = 'admin.php?page=' + tzsemListData.page + '&cal=' + id + '&report=1&r=' + Math.random();
}

function tz_sem_deleteItem(id) {
    if (confirm('Are you sure that you want to delete this item?')) {
        tz_sem_submitMutation('d', id, '');
    }
}

(function () {
    var handlers = {
        tz_sem_addItem: tz_sem_addItem,
        tz_sem_updateItem: tz_sem_updateItem,
        tz_sem_cloneItem: tz_sem_cloneItem,
        tz_sem_manageSettings: tz_sem_manageSettings,
        tz_sem_publish: tz_sem_publish,
        tz_sem_addbk: tz_sem_addbk,
        tz_sem_blocktimes: tz_sem_blocktimes,
        tz_sem_viewMessages: tz_sem_viewMessages,
        tz_sem_viewSchedule: tz_sem_viewSchedule,
        tz_sem_viewReport: tz_sem_viewReport,
        tz_sem_deleteItem: tz_sem_deleteItem
    };

    // Replaces the former onclick="tz_sem_xxx(id);" attributes.
    document.addEventListener('click', function (event) {
        if (!event.target || !event.target.closest) return;
        var button = event.target.closest('[data-tzsem-action]');
        if (!button) return;
        var handler = handlers[button.getAttribute('data-tzsem-action')];
        if (handler) handler(button.getAttribute('data-tzsem-id'));
    });

    // Set after a new calendar is created (formerly an inline redirect script).
    if (tzsemListData.redirect) {
        document.location = tzsemListData.redirect;
    }
})();
