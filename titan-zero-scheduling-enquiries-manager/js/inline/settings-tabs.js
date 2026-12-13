/*
 * Settings page: switches between the section tabs (General, Booking rules, ...).
 * The active section comes from PHP as tzsemSettingsTabs.active (see tzsem-settings.inc.php).
 */
jQuery(function ($) {
	// Old tab hashes (linked from other admin pages) map to the section that now holds them.
	var legacy = { reports: 'notifications', troubleshooting: 'advanced', csv: 'advanced', calendar: 'advanced', other: 'booking', ai: 'integrations' };

	function sectionTab(key) {
		return $('.tzsem-tab').filter(function () { return $(this).attr('data-tab') === key; });
	}

	function navLink(key) {
		return $('.tzsem-set-nav a').filter(function () { return $(this).attr('data-tab') === key; });
	}

	function show(key) {
		if (!sectionTab(key).length) { key = 'general'; }
		$('.tzsem-set-nav a').removeClass('is-active');
		navLink(key).addClass('is-active');
		$('.tzsem-tab').removeClass('tab-active');
		sectionTab(key).addClass('tab-active');
		// The header Save button saves the section only when it has exactly one form.
		$('#tzsem-settings-save').toggle(sectionTab(key).find('form').length === 1);
	}

	$('.tzsem-set-nav a').on('click', function (e) {
		e.preventDefault();
		var key = $(this).attr('data-tab');
		show(key);
		if (window.history && history.replaceState) { history.replaceState(null, '', '#' + key); }
	});

	$('#tzsem-settings-save').on('click', function () {
		var form = $('.tzsem-tab.tab-active form')[0];
		if (form) { form.submit(); }
	});

	var hash = (window.location.hash || '').replace('#', '');
	if (legacy[hash]) { hash = legacy[hash]; }
	var initial = (window.tzsemSettingsTabs && tzsemSettingsTabs.active) || 'general';
	show(hash || initial);
});
