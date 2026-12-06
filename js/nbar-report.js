/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
$(function () {
	$('#nbarSetupLink').on('click', function (e) {
		e.preventDefault();
		var guide = document.getElementById('nbarSetupGuide');
		if (!guide.open) guide.showModal();
	});
});
$(function () {
	$('#nbar_filter [name=mode]').on('change', function () {
		$('#nbar_filter [name=app],#nbar_filter [name=internal],#nbar_filter [name=external]').remove();
	});
});

$(function () {
	// a themed menu is a jQuery UI selectmenu, or a Select2 on newer Cacti; a plain select needs nothing
	function refreshMenu(menu) {
		if (menu.data('select2')) {
			menu.trigger('change.select2');
		} else if (typeof menu.selectmenu === 'function' && menu.selectmenu('instance')) {
			menu.selectmenu('refresh');
		}
	}

	// only the answer to the latest choice fills the dates, as an earlier request can answer last
	var timespanRequest = 0;

	function refreshTimespan() {
		var v = $('#nbar_period').val(), request = ++timespanRequest;
		if (v !== '0')
			$.getJSON('flowview.php', { action: 'gettimespan', report: 'nbar', predefined_timespan: v }, function (d) {
				if (request !== timespanRequest || $('#nbar_period').val() !== v) return;
				$('#nbar_date1').val(d.current_value_date1);
				$('#nbar_date2').val(d.current_value_date2);
			});
	}
	$('#nbar_period').on('change', refreshTimespan);
	$('#nbar_date1,#nbar_date2').on('change', function () {
		$('#nbar_period').val('0');
		refreshMenu($('#nbar_period'));
	});
});
