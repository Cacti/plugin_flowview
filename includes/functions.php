<?php

/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// The live partition is never materialized.  The workers of one report page
// share a single scan of it for a short time, kept in the shard cache table
// under this marker in map_partition, behind a named lock.
if (!defined('FLOWVIEW_LIVE_SHARD_MARKER')) {
	define('FLOWVIEW_LIVE_SHARD_MARKER', 'live');
	define('FLOWVIEW_LIVE_SHARD_TTL', 60);
	define('FLOWVIEW_LIVE_SHARD_LOCK', 'flowview_live_');
	define('FLOWVIEW_LIVE_SHARD_LOCK_WAIT', 120);
	// the workers of requests that cache the same partition for the same map query take turns on this lock
	define('FLOWVIEW_FULL_SHARD_LOCK', 'flowview_full_');
	/* a request that is not finished and has no runner after this many seconds was abandoned */
	define('FLOWVIEW_ABANDONED_REQUEST_AGE', 120);
	/* every alter of a raw partition holds this lock on it, see flowview_alter_partition() */
	define('FLOWVIEW_ALTER_LOCK', 'flowview_alter_');
	define('FLOWVIEW_ALTER_LOCK_WAIT', 7200);
}

if (!defined('FLOWVIEW_COLD_GRACE')) {
	// a partition is cold, so cached and converted, only this long after its time window ends on this host's clock
	define('FLOWVIEW_COLD_GRACE', 900);
	// a cold partition's bounds are kept in the session for this long
	define('FLOWVIEW_PARTITION_BOUNDS_TTL', 3600);
}

if (!defined('FLOWVIEW_DATA_GAP_LOG_MAX')) {
	// the most gaps in the flows logged one by one at a time, see flowview_log_data_gaps()
	define('FLOWVIEW_DATA_GAP_LOG_MAX', 10);
}

if (!defined('FLOWVIEW_DATA_GAP_FOUND_MAX')) {
	// the most gaps in the flows whose discovery time is kept, the newest, see flowview_data_gap_found()
	define('FLOWVIEW_DATA_GAP_FOUND_MAX', 50);
}

// reports_run()/reports_queue()/reports_log_and_notify() became native in
// Cacti 1.3. Whether core will declare them is fixed by the Cacti version at
// bootstrap, so gate the pre-1.3 shims on that rather than on function_exists():
// this file can be included during plugin init before core loads lib/reports.php,
// so a function_exists() probe misses the now-native functions, declares the
// shims, and core then fatally redeclares them. cacti_version_compare() treats a
// 1.3.0 develop build (CACTI_VERSION '1.3.0') as >= 1.3. Fall back to the
// function_exists() check only when the version helpers are unavailable (e.g.
// including this file outside a full Cacti bootstrap, as the unit tests do).
if (
	(function_exists('cacti_version_compare') && defined('CACTI_VERSION'))
		? cacti_version_compare(CACTI_VERSION, '1.3', '<')
		: !function_exists('reports_run')
) {
	require_once(__DIR__ . '/functions-pre13.php');
}

require_once(__DIR__ . '/interfaces.php');
require_once(__DIR__ . '/applications.php');
require_once(__DIR__ . '/locks.php');
require_once(__DIR__ . '/irr_tables.php');
require_once(__DIR__ . '/irr_routes.php');
require_once(__DIR__ . '/geo.php');
require_once(__DIR__ . '/materialize_queue.php');

/**
 * @param mixed $id
 *
 * @return void
 */
function display_flowview_tabs($id): void {
	global $config;

	$streams = listener_has_templates($id);

	/* present a tabbed interface */
	$tabs['general'] = array('url' => 'flowview_devices.php', 'name' => __('General', 'flowview'));

	if ($streams) {
		$tabs['templates'] = array('url' => 'flowview_devices.php', 'name' => __('Templates', 'flowview'));
	}

	/* if they were redirected to the page, let's set that up */
	if (!isset_request_var('tab')) {
		$current_tab = 'general';
	} else {
		$current_tab = get_nfilter_request_var('tab');
	}

	/* draw the tabs */
	print "<div class='tabs'><nav><ul>";

	if (cacti_sizeof($tabs)) {
		foreach ($tabs as $shortname => $tab) {
			print '<li><a class="tab ' . (($shortname == $current_tab) ? 'selected"':'"') . " href='" . html_escape($config['url_path'] .
				'plugins/flowview/' . $tab['url'] .
				'?action=edit' .
				'&id=' . $id .
				'&tab=' . $shortname) .
				"'>" . $tab['name'] . "</a></li>";
		}
	}

	print "</ul></nav></div>";
}

/**
 * @return void
 */
function display_flowview_db_tabs(): void {
	global $db_tabs, $config;

	$base_url = 'flowview_databases.php';

	/* if they were redirected to the page, let's set that up */
	if (!isset_request_var('tab')) {
		$current_tab = 'dns_cache';
	} else {
		$current_tab = get_nfilter_request_var('tab');
	}

	if (read_config_option('flowview_download_irr') == '') {
		unset($db_tabs['route']);
		unset($db_tabs['aut_num']);
		unset($db_tabs['as_block']);
		unset($db_tabs['as_set']);
		unset($db_tabs['route_set']);
		unset($db_tabs['domain']);
		unset($db_tabs['filter_set']);
		unset($db_tabs['peering_set']);
		unset($db_tabs['inetnum']);
		unset($db_tabs['inet_rtr']);
		unset($db_tabs['irt']);
		unset($db_tabs['mntner']);
		unset($db_tabs['organisation']);
		unset($db_tabs['role']);
		unset($db_tabs['person']);
	}

	/* draw the tabs */
	print "<div class='tabs'><nav><ul>";

	if (cacti_sizeof($db_tabs)) {
		foreach ($db_tabs as $shortname => $tab) {
			print '<li><a class="tab ' . (($shortname == $current_tab) ? 'selected"':'"') . " href='" . html_escape($config['url_path'] .
				'plugins/flowview/' . $base_url .
				'?tab=' . $shortname) .
				"'>" . $tab['name'] . '</a></li>';
		}
	}

	print '</ul></nav></div>';
}

/**
 * @return void
 */
function display_sched_tabs(): void {
	global $config;

	$base_url = 'flowview_schedules.php';

	$tabs = array(
		'general' => __('General', 'flowview'),
		'logs'    => __('Logs', 'flowview')
	);

	if (!isset_request_var('id')) {
		unset($tabs['logs']);
	}

	/* if they were redirected to the page, let's set that up */
	if (!isset_request_var('tab')) {
		$current_tab = 'general';
	} else {
		$current_tab = get_request_var('tab');
	}

	/* draw the tabs */
	print "<div class='tabs'><nav><ul>";

	if (cacti_sizeof($tabs)) {
		foreach ($tabs as $shortname => $tab) {
			print '<li><a class="tab ' . (($shortname == $current_tab) ? 'selected"':'"') .
				" href='" . html_escape($config['url_path'] .
					'plugins/flowview/' . $base_url .
					'?tab=' . $shortname .
					'&action=edit' .
					'&id=' . get_request_var('id')) .
				"'>" . html_escape($tab) . '</a></li>';
		}
	}

	print '</ul></nav></div>';
}

/**
 * @param mixed $id
 *
 * @return mixed
 */
function listener_has_templates($id) {
	$streams = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_flowview_device_streams
		WHERE version != "v5"
		AND device_id = ?',
		[$id]);

	return $streams > 0 ? true:false;
}

/**
 * @return void
 */
function sort_filter(): void {
	global $stat_columns_array, $print_columns_array;

	global $config, $filter_edit, $graph_timespans;

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

	if (isset_request_var('printed') && get_filter_request_var('printed') > 0) {
		foreach($print_columns_array[get_request_var('printed')] as $key => $value) {
			print "<option value='$key'" . (get_request_var('sortfield') == $key ? ' selected':'') . '>' . html_escape($value) . '</option>';
		}
	} elseif (get_filter_request_var('statistics') > 0) {
		foreach($stat_columns_array[get_request_var('statistics')] as $key => $value) {
			print "<option value='$key'" . (get_request_var('sortfield') == $key ? ' selected':'') . '>' . html_escape($value) . '</option>';
		}
	} else {
		print "<option value='0'>" . __('Select a Report Type First', 'flowview') . '</option>';
	}
}

/**
 * flowview_report_sortfield - The sort field a Filter keeps for its report.
 * A sort field the report has no column for, such as the default bytes of a
 * Summary report, becomes bytes when the report has it, otherwise the first
 * column of the report.  Without a known report the sort field is kept.
 *
 * @param int    $statistics The statistical report of the Filter
 * @param int    $printed    The printed report of the Filter
 * @param string $sortfield  The sort field to check
 *
 * @return string
 */
function flowview_report_sortfield(int $statistics, int $printed, string $sortfield): string {
	global $config, $stat_columns_array, $print_columns_array;

	if (!isset($stat_columns_array, $print_columns_array)) {
		require($config['base_path'] . '/plugins/flowview/includes/arrays.php');
	}

	if ($statistics > 0) {
		$columns = $stat_columns_array[$statistics] ?? [];
	} else {
		$columns = $print_columns_array[$printed] ?? [];
	}

	if (!cacti_sizeof($columns) || array_key_exists($sortfield, $columns)) {
		return $sortfield;
	}

	return array_key_exists('bytes', $columns) ? 'bytes' : (string) array_key_first($columns);
}

/**
 * flowview_cacti_uses_select2 - Whether Cacti draws a multi-select as a
 * select2 control itself, which it does from 1.2.32.  Earlier versions leave
 * the page to make it a jquery-multiselect.
 *
 * @return bool
 */
function flowview_cacti_uses_select2(): bool {
	return defined('CACTI_VERSION') && version_compare(CACTI_VERSION, '1.2.32', '>=');
}

/**
 * flowview_filter_protocols_value - The protocols of the Filter form as they
 * are saved: a comma delimited list, each with a dash when they are
 * excluded.
 *
 * @param mixed $protocols The selected protocols
 * @param bool  $exclude   Whether the protocols are excluded
 *
 * @return string
 */
function flowview_filter_protocols_value($protocols, bool $exclude): string {
	if (!is_array($protocols)) {
		return '';
	}

	$ids = [];

	foreach ($protocols as $protocol) {
		if (is_numeric($protocol) && $protocol > 0) {
			$ids[] = ($exclude ? '-' : '') . (int) $protocol;
		}
	}

	return implode(', ', $ids);
}

/**
 * flowview_filter_protocols_form - The protocols of a saved Filter as the
 * form shows them: the protocols selected, and Exclude Protocols checked
 * when they are excluded.
 *
 * @param string $protocols The saved protocols
 *
 * @return array protocols and protocols_exclude
 */
function flowview_filter_protocols_form(string $protocols): array {
	$entries = flowview_filter_entries($protocols);

	return [
		'protocols'         => implode(', ', array_merge($entries['include'], $entries['exclude'])),
		'protocols_exclude' => cacti_sizeof($entries['exclude']) ? 'on' : '',
	];
}

/**
 * @return void
 */
function edit_filter(): void {
	global $stat_columns_array, $print_columns_array;

	global $config, $filter_edit, $graph_timespans;

	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

	if (isset_request_var('return')) {
		$page = flowview_return_page(get_nfilter_request_var('return'));
	} else {
		$page = 'flowview_filters.php';
	}

	$report = [];
	if (!isempty_request_var('id')) {
		$report = flowview_db_fetch_row_prepared('SELECT *
			FROM plugin_flowview_queries
			WHERE id = ?',
			array(get_request_var('id')));

		$header_label = __esc('Filter: [edit: %s]', $report['name'], 'flowview');
	} else {
		$header_label = __('Filter: [new]', 'flowview');
	}

	// a save refused for invalid addresses comes back with what was typed, not what is stored
	if (isset($_SESSION['flowview_filter_form']) && is_array($_SESSION['flowview_filter_form'])) {
		$typed = $_SESSION['flowview_filter_form'];

		unset($_SESSION['flowview_filter_form']);

		if ((int) ($typed['id'] ?? 0) == (int) get_request_var('id')) {
			$report = array_merge($report, $typed);
		}
	}

	if (cacti_sizeof($report)) {
		$found = true;
	} else {
		$found = false;
	}

	if (isset_request_var('rtype')) {
		if (get_filter_request_var('rtype') == 0) {
			if (isset_request_var('statistics')) {
				$report['statistics'] = get_filter_request_var('statistics');
				$report['printed']    = 0;
			}
		} else {
			if (isset_request_var('printed')) {
				$report['printed']    = get_filter_request_var('printed');
				$report['statistics'] = 0;
			}
		}

		$report['rtype'] = get_filter_request_var('rtype');
	}

	/**
	 * remove the option to 'Select a XX' from the printed
	 * or statistical reports.
	 */
	unset($filter_edit['printed']['array'][0]);
	unset($filter_edit['statistics']['array'][0]);

	form_start($page, 'chk');

	html_start_box($header_label, '100%', false, 3, 'center', '');

	$span = [];

	get_timespan($span, time(), get_request_var('predefined_timespan'), read_user_setting('first_weekdayid'));

	// a custom range (timespan 0), saved or typed before a refused save, is kept rather than worked out again
	$custom = (string) ($report['timespan'] ?? '') === '0' && !empty($report['startdate']) && !empty($report['enddate']);

	$filter_edit['date1'] = [
		'value'  => $custom ? $report['startdate'] : $span['current_value_date1'],
		'method' => 'hidden'
	];

	$filter_edit['date2'] = [
		'value'  => $custom ? $report['enddate'] : $span['current_value_date2'],
		'method' => 'hidden'
	];

	if ($found) {
		if (cacti_sizeof($report)) {
			if ($report['statistics'] > 0) {
				$filter_edit['sortfield']['array'] = $stat_columns_array[$report['statistics']] ?? $stat_columns_array[10];
			} else {
				$filter_edit['sortfield']['array'] = $print_columns_array[$report['printed']] ?? $stat_columns_array[10];
			}
		} else {
			$filter_edit['sortfield']['array'] = $stat_columns_array[10];
		}
	} else {
		$filter_edit['sortfield']['array'] = $stat_columns_array[10];
	}

	if (isset_request_var('return')) {
		$filter_edit['return'] = array(
			'value'  => get_nfilter_request_var('return'),
			'method' => 'hidden'
		);
	}

	/* excluded protocols are saved with a dash, and shown as selected with Exclude checked */
	$report = array_merge($report, flowview_filter_protocols_form((string) ($report['protocols'] ?? '')));

	draw_edit_form(
		array(
			'config' => ['no_form_tag' => true],
			'fields' => inject_form_variables($filter_edit, $report)
		)
	);

	html_end_box();

	form_save_button($page, 'return');

	print flowview_if_filter_datalist($report);

	$js = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;

	print "<div id='flowview_save_warning' style='display:none;' title='" . __esc('Cached Results Affected', 'flowview') . "'><p>" .
		__esc('These changes affect the cached results of this Filter.  Saving it starts a materialization in the background to rebuild them.  Press \'Continue\' to save the Filter, or \'Cancel\' to keep editing it.', 'flowview') .
		'</p></div>';

	?>
	<script type='text/javascript' <?php print plugin_flowview_csp_nonce(); ?>>
	var date1Open  = false;
	var date2Open  = false;
	var returnPage = <?php print json_encode($page, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);?>;
	var saveConfirmed = false;
	var useSelect2 = <?php print flowview_cacti_uses_select2() ? 'true' : 'false';?>;
	var keepRange  = <?php print $custom ? 'true' : 'false'; ?>;

	/* Cacti's own form handler posts the form, so this goes through it */
	function saveFilterForm() {
		saveConfirmed = true;
		$('#chk').trigger('submit');
	}

	/* warn before a save that changes what is cached for the Filter */
	function checkFilterSave() {
		var data = $.grep($('#chk').serializeArray(), function(item) {
			return item.name != 'action';
		});

		data.push({ name: 'action', value: 'check_material' });

		$.post(urlPath + 'plugins/flowview/flowview_filters.php', data, null, 'json').done(function(response) {
			if (response && response.material) {
				$('#flowview_save_warning').dialog({
					modal: false,
					resizable: false,
					width: 500,
					buttons: [{
						text: typeof sessionMessageCancel != 'undefined' ? sessionMessageCancel : <?php print json_encode(__('Cancel', 'flowview'), $js);?>,
						click: function() {
							$(this).dialog('close');
						}
					}, {
						text: typeof sessionMessageContinue != 'undefined' ? sessionMessageContinue : <?php print json_encode(__('Continue', 'flowview'), $js);?>,
						'class': 'ui-state-active',
						click: function() {
							$(this).dialog('close');
							saveFilterForm();
						}
					}]
				});
			} else {
				saveFilterForm();
			}
		}).fail(function() {
			saveFilterForm();
		});
	}

	function applyTimespan() {
		$.getJSON(returnPage+'?action=gettimespan&predefined_timespan='+$('#predefined_timespan').val(), function(data) {
			$('#date1').val(data['current_value_date1']);
			$('#date2').val(data['current_value_date2']);
		});
	}

	function applyFilter() {
		if ($('#statistics').val() == null && $('#printed').val() == null) {
			if ($('#rtype').val() == 0) {
				if ($('#statistics').val() == null) {
					$('#statistics').val($('#statistics option:first').val());
					if ($('#statistics').selectmenu('widget')) {
						$('#statistics').selectmenu('refresh');
					}
				}
			} else {
				if ($('#printed').val() == null) {
					$('#printed').val($('#printed option:first').val());
					if ($('#printed').selectmenu('widget')) {
						$('#printed').selectmenu('refresh');
					}
				}
			}
		}

		strURL = returnPage +
			'?header=false' +
			'&action=sort_filter' +
			'&rtype=' + $('#rtype').val() +
			'&statistics=' + ($('#statistics').val() !== null ? $('#statistics').val():0) +
			'&printed=' + ($('#printed').val() !== null ? $('#printed').val():0);

		$.get(strURL, function(data) {
			$('#sortfield').html(data).selectmenu('refresh');
			if ($('#statistics').val() == 99) {
				$('#row_sortfield').hide();
			} else {
				$('#row_sortfield').show();
			}
			Pace.stop();
		});
	}

	$('#date1, #date2').on('change', function() {
		$('#predefined_timespan').val('0');
		<?php if (get_selected_theme() != 'classic') {?>
		$('#predefined_timespan').selectmenu('refresh');
		<?php }?>
	});

	$(function() {
		/* a click on Save, or Enter in a field, comes here before the form is posted */
		$('#chk #submit').off('click.flowview').on('click.flowview', function(event) {
			if (saveConfirmed) {
				return true;
			}

			event.preventDefault();

			checkFilterSave();
		});

		$('#startDate').on('click', function() {
			if (date1Open) {
				date1Open = false;
				$('#date1').datetimepicker('hide');
			} else {
				date1Open = true;
				$('#date1').datetimepicker('show');
			}
		});

		$('#endDate').on('click', function() {
			if (date2Open) {
				date2Open = false;
				$('#date2').datetimepicker('hide');
			} else {
				date2Open = true;
				$('#date2').datetimepicker('show');
			}
		});

		$('#date1').datetimepicker({
			minuteGrid: 10,
			stepMinute: 1,
			showAnim: 'slideDown',
			numberOfMonths: 1,
			timeFormat: 'HH:mm',
			dateFormat: 'yy-mm-dd',
			showButtonPanel: false
		});

		$('#date2').datetimepicker({
			minuteGrid: 10,
			stepMinute: 1,
			showAnim: 'slideDown',
			numberOfMonths: 1,
			timeFormat: 'HH:mm',
			dateFormat: 'yy-mm-dd',
			showButtonPanel: false
		});

		/*
		 * Cacti 1.2.32 and later draw a multi-select as a select2 'N Selected'
		 * control themselves.  Earlier versions leave it to the page, which
		 * uses jquery-multiselect.  Doing both draws two controls.
		 */
		if (!(useSelect2 && $.fn.select2 && $('#protocols').hasClass('select2-multi-count'))) {
			$('#protocols').multiselect();
		}

		function changeRType() {
			if ($('#rtype').val() == 0) {
				$('#printed').val(0);
				$('#row_printed').hide();
				$('#row_statistics').show();
			} else {
				$('#statistics').val(0);
				$('#row_statistics').hide();
				$('#row_printed').show();
			}
		}

		$('#statistics, #printed, #device_id, #ex_addr').on('change', function() {
			applyFilter();
		});

		$('#rtype').on('change', function() {
			changeRType();
			applyFilter();
		});

		changeRType();

		// a custom range is shown as it is, not replaced by the one of the timespan
		if (!keepRange) {
			applyTimespan();
		}

		$('.tablesorter-resizable-container').hide();
	});
	</script>
	<?php

	flowview_geo_asn_autocomplete_js();
}

/**
 * flowview_filter_change_is_material - Decide whether a saved change to a
 * filter alters the data it materializes.  Cached partition results are
 * keyed on the map query, which is built from the report type and the
 * device, exporter, address, port, interface, AS, protocol, flag and TOS
 * restrictions.  Display only settings, the time range, the cutoffs and the
 * NAT mode do not count, as both NAT modes are always materialized.  The
 * sort field counts only for printed reports, where it orders the map query.
 *
 * Only the fields present in $new are compared, so a partial save can be
 * checked against the stored filter.  A filter with no stored version is
 * new and has nothing materialized yet.
 *
 * @param array $old The filter as stored before the save
 * @param array $new The values being saved
 *
 * @return bool
 */
function flowview_filter_change_is_material(array $old, array $new): bool {
	if (!cacti_sizeof($old)) {
		return false;
	}

	$fields = [
		'device_id', 'template_id', 'ex_addr', 'statistics', 'printed',
		'tosfields', 'tcpflags', 'protocols',
		'sourceip', 'sourceport', 'sourceinterface', 'sourceas',
		'destip', 'destport', 'destinterface', 'destas',
		'postnatsourceip', 'postnatsourceport', 'postnatdestip', 'postnatdestport',
		'applications',
	];

	/* these mean no restriction, however they were saved */
	$unrestricted = ['device_id', 'template_id', 'ex_addr', 'statistics', 'printed', 'protocols'];

	$normalize = function ($field, $value) use ($unrestricted) {
		$value = trim((string) $value);

		// a protocol of -1 is ICMP excluded, so only 0 means any protocol
		if (in_array($field, $unrestricted, true) && ($value === '0' || ($value === '-1' && $field != 'protocols'))) {
			return '';
		}

		return $value;
	};

	foreach ($fields as $field) {
		if (!array_key_exists($field, $new)) {
			continue;
		}

		$old_value = $normalize($field, $old[$field] ?? '');
		$new_value = $normalize($field, $new[$field]);

		if ($old_value !== $new_value) {
			return true;
		}
	}

	$printed = $new['printed'] ?? ($old['printed'] ?? 0);

	if ($printed > 0 && array_key_exists('sortfield', $new)) {
		return trim((string) ($old['sortfield'] ?? '')) !== trim((string) $new['sortfield']);
	}

	return false;
}

/**
 * flowview_filter_form_values - The values of the filter form as they are
 * saved.
 *
 * @return array
 */
function flowview_filter_form_values(): array {
	/* ================= input validation ================= */
	get_filter_request_var('id');
	get_filter_request_var('device_id');
	get_filter_request_var('template_id');
	get_filter_request_var('timespan');
	get_filter_request_var('predefined_timespan');
	get_filter_request_var('statistics');
	get_filter_request_var('printed');
	get_filter_request_var('includeif');
	/* ==================================================== */

	$save['id']              = get_nfilter_request_var('id');
	$save['name']            = get_nfilter_request_var('name');
	$save['device_id']       = get_nfilter_request_var('device_id');
	$save['template_id']     = get_nfilter_request_var('template_id');
	$save['ex_addr']         = get_nfilter_request_var('ex_addr');

	/* the editor names the timespan predefined_timespan, as the report page does */
	if (isset_request_var('predefined_timespan')) {
		$save['timespan']    = get_nfilter_request_var('predefined_timespan');
	} else {
		$save['timespan']    = get_nfilter_request_var('timespan');
	}
	$save['startdate']       = get_nfilter_request_var('date1');
	$save['enddate']         = get_nfilter_request_var('date2');

	$save['tosfields']       = get_nfilter_request_var('tosfields');
	$save['tcpflags']        = get_nfilter_request_var('tcpflags');

	$save['protocols']       = flowview_filter_protocols_value(get_nfilter_request_var('protocols'), isset_request_var('protocols_exclude'));

	$save['sourceip']        = get_nfilter_request_var('sourceip');
	$save['sourceport']      = get_nfilter_request_var('sourceport');
	$save['sourceinterface'] = get_nfilter_request_var('sourceinterface');
	$save['sourceas']        = get_nfilter_request_var('sourceas');

	$save['destip']          = get_nfilter_request_var('destip');
	$save['destport']        = get_nfilter_request_var('destport');
	$save['destinterface']   = get_nfilter_request_var('destinterface');
	$save['destas']          = get_nfilter_request_var('destas');

	$save['postnatsourceip']   = get_nfilter_request_var('postnatsourceip');
	$save['postnatsourceport'] = get_nfilter_request_var('postnatsourceport');
	$save['postnatdestip']     = get_nfilter_request_var('postnatdestip');
	$save['postnatdestport']   = get_nfilter_request_var('postnatdestport');

	$save['applications']    = flowview_app_filter_text(get_nfilter_request_var('applications'));

	$save['statistics']      = get_nfilter_request_var('statistics');
	$save['printed']         = get_nfilter_request_var('printed');
	$save['includeif']       = get_nfilter_request_var('includeif');
	$save['sortfield']       = get_nfilter_request_var('sortfield');
	$save['cutofflines']     = (int) get_nfilter_request_var('cutofflines');
	$save['cutoffoctets']    = (int) get_nfilter_request_var('cutoffoctets');
	$save['resolve']         = get_nfilter_request_var('resolve');

	$save['graph_type']      = get_nfilter_request_var('graph_type');
	$save['graph_height']    = get_nfilter_request_var('graph_height');
	$save['panel_table']     = isset_request_var('panel_table') ? 'on':'';
	$save['panel_bytes']     = isset_request_var('panel_bytes') ? 'on':'';
	$save['panel_packets']   = isset_request_var('panel_packets') ? 'on':'';
	$save['panel_flows']     = isset_request_var('panel_flows') ? 'on':'';
	$save['usenat']          = isset_request_var('usenat') ? 'on':'';

	if ($save['panel_table'] == '' && $save['panel_bytes'] == '' && $save['panel_packets'] == '' && $save['panel_flows'] == '') {
		$save['panel_table'] = 'on';
	}

	$save['sortfield'] = flowview_report_sortfield((int) $save['statistics'], (int) $save['printed'], (string) $save['sortfield']);

	return $save;
}

/**
 * flowview_filter_form_is_material - Whether saving the filter form would
 * change what is cached for the filter.  A new filter has nothing cached.
 *
 * @param array $save The values from flowview_filter_form_values()
 *
 * @return bool
 */
function flowview_filter_form_is_material(array $save): bool {
	if (empty($save['id'])) {
		return false;
	}

	$old = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_queries
		WHERE id = ?',
		array($save['id']));

	return flowview_filter_change_is_material(is_array($old) ? $old : [], $save);
}

/**
 * flowview_check_filter_save - Says, as JSON, whether saving the filter form
 * that is posted would change what is cached for the filter, so the form can
 * warn before it is saved.  Nothing is saved.
 *
 * @return void
 */
function flowview_check_filter_save(): void {
	print json_encode(['material' => flowview_filter_form_is_material(flowview_filter_form_values())]);
}

/**
 * @return void
 */
function save_filter_form(): void {
	global $config;

	/* ================= input validation ================= */
	get_filter_request_var('timespan');
	get_filter_request_var('cutofflines');
	get_filter_request_var('cutoffoctets');
	get_filter_request_var('query');
	get_filter_request_var('graph_height');
	/* ==================================================== */

	$report = get_nfilter_request_var('report');

	$printed     = 0;
	$statistical = 0;

	if (substr($report, 0, 1) == 's') {
		$report      = intval(trim($report, 's'));
		$printed     = 0;
		$statistical = $report;
	} elseif (substr($report, 0, 1) == 'p') {
		$report      = intval(trim($report, 'p'));
		$printed     = $report;
		$statistical = 0;
	}

	$old = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_queries
		WHERE id = ?',
		array(get_request_var('query')));

	/* the report of a Filter is not on the page, so it is not changed from here */
	if (is_array($old) && flowview_filter_report_key($old) != '') {
		$statistical = (int) $old['statistics'];
		$printed     = (int) $old['printed'];
	}

	/* a custom timespan is only kept with its dates */
	$startdate = isset_request_var('date1') ? get_nfilter_request_var('date1') : (is_array($old) ? (string) ($old['startdate'] ?? '') : '');
	$enddate   = isset_request_var('date2') ? get_nfilter_request_var('date2') : (is_array($old) ? (string) ($old['enddate'] ?? '') : '');

	$sortfield = flowview_report_sortfield($statistical, $printed, (string) get_nfilter_request_var('sortfield'));

	/* the Listener and Stream are not on this page, so only the sort field of a printed report can change what is cached */
	$material = flowview_filter_change_is_material(
		is_array($old) ? $old : [],
		[
			'statistics' => $statistical,
			'printed'    => $printed,
			'sortfield'  => $sortfield,
		]
	);

	flowview_db_execute_prepared('UPDATE plugin_flowview_queries
		SET timespan = ?,
		startdate = ?,
		enddate = ?,
		statistics = ?,
		printed = ?,
		sortfield = ?,
		cutofflines = ?,
		cutoffoctets = ?,
		graph_type = ?,
		graph_height = ?,
		panel_table = ?,
		panel_bytes = ?,
		panel_packets = ?,
		panel_flows = ?,
		usenat = ?
		WHERE id = ?',
		array(
			get_request_var('timespan'),
			$startdate,
			$enddate,
			$statistical,
			$printed,
			$sortfield,
			get_request_var('cutofflines'),
			get_request_var('cutoffoctets'),
			get_nfilter_request_var('graph_type'),
			get_request_var('graph_height'),
			get_nfilter_request_var('table') == 'true' ? 'on':'',
			get_nfilter_request_var('bytes') == 'true' ? 'on':'',
			get_nfilter_request_var('packets') == 'true' ? 'on':'',
			get_nfilter_request_var('flows') == 'true' ? 'on':'',
			get_nfilter_request_var('usenat') == 'true' ? 'on':'',
			get_request_var('query')
		)
	);

	/* the next visit takes the Filter as it is saved, such as dates saved without pressing Go */
	flowview_reset_filter_session(get_request_var('query'));

	/* a change to what is cached materializes the Filter again, unless it is disabled; a run working from the old settings is stopped and queued again */
	$queued   = false;
	$material = $material && flowview_filter_is_enabled((int) get_request_var('query'));

	if ($material) {
		$outcome = flowview_materialize_request([(int) get_request_var('query')], [], 'restart', 'changed')[(int) get_request_var('query')] ?? '';
		$queued  = $outcome == 'restarting';
	}

	print json_encode(['rematerialize' => $material, 'queued' => $queued]);
}

/**
 * @return void
 */
function save_filter(): void {
	global $config;

	$save = flowview_filter_form_values();

	$id       = (int) ($save['id'] ?? 0);
	$errors   = flowview_filter_ip_errors($save);

	if ($errors) {
		raise_message('flowview_invalid_ip_filter', __('Invalid IP address or CIDR in: %s', implode(', ', $errors), 'flowview'), MESSAGE_LEVEL_ERROR);

		// the editor shows what was typed again, so the rejected save loses nothing
		$_SESSION['flowview_filter_form'] = array_merge($save, ['rtype' => get_nfilter_request_var('rtype')]);
		raise_message(2);

		$return = isset_request_var('return') && get_request_var('return') != '' ? '&return=' . flowview_return_page(get_nfilter_request_var('return')) : '';

		header('Location: flowview_filters.php?header=false&action=edit&id=' . $id . $return);

		flowview_exit();
	}

	// worked out before the save, as it compares with the Filter as it was
	$material = flowview_filter_form_is_material($save);

	$id = flowview_sql_save($save, 'plugin_flowview_queries', 'id', true);

	// its cache keys follow from its settings
	flowview_forget_filter_md5sums((int) $id);

	if (is_error_message()) {
		raise_message(2);

		if (!isset_request_var('return') || get_request_var('return') == '') {
			header('Location: flowview_filters.php?tab=sched&header=false&action=edit&id=' . (empty($id) ? get_filter_request_var('id') : $id));
		} else {
			header('Location: ' . flowview_return_page(get_nfilter_request_var('return')) . '?query=' . (int) (empty($id) ? get_filter_request_var('id') : $id));
		}

		flowview_exit();
	}

	/* a change to what is cached materializes the Filter again, and says so, unless it is disabled */
	if ($material && flowview_filter_is_enabled((int) $id)) {
		$outcome = flowview_materialize_request([(int) $id], [], 'restart', 'changed')[(int) $id] ?? '';

		if ($outcome == 'restarting') {
			raise_message('flowview_materialize_queued', __('The changes to this Filter affect its cached results.  The materialization of it that was running is being stopped, and it is queued again to run under the new settings.  Its progress is shown on the Filters page and its results are reported in the Cacti log.', 'flowview'), MESSAGE_LEVEL_INFO);
		} elseif ($outcome == 'already_queued') {
			raise_message('flowview_materialize_queued', __('The changes to this Filter affect its cached results.  It is already queued for materialization, and will run under the new settings.  Its progress is shown on the Filters page and its results are reported in the Cacti log.', 'flowview'), MESSAGE_LEVEL_INFO);
		} else {
			raise_message('flowview_materialize_started', __('The changes to this Filter affect its cached results, so it has been queued for materialization in the background.  Its progress is shown on the Filters page and its results are reported in the Cacti log.', 'flowview'), MESSAGE_LEVEL_INFO);
		}
	} else {
		raise_message(1);
	}

	/* the report page shows the Filter as it is saved now, not as it was last viewed */
	flowview_reset_filter_session($id);

	if (!isset_request_var('return') || get_request_var('return') == '') {
		header('Location: flowview_filters.php?action=edit&id=' . $id . '&header=false');
	} else {
		header('Location: ' . flowview_return_page(get_nfilter_request_var('return')) . '?query=' . (int) (empty($id) ? get_filter_request_var('id') : $id));
	}

	flowview_exit();
}

/**
 * @param mixed $id
 *
 * @return void
 */
function flowview_purge_query_caches($id): void {
	if (isset($_SESSION['sess_flowdata']) && cacti_sizeof($_SESSION['sess_flowdata'])) {
		foreach($_SESSION['sess_flowdata'] as $key => $data) {
			$parts = explode('_', $key, 2);

			if ($parts[0] == $id) {
				unset($_SESSION['sess_flowdata'][$key]);
			}
		}
	}
}

/**
 * flowview_filter_session_exists - Whether the report page has stored its
 * settings for a Filter in the session yet.  validate_store_request_vars()
 * keeps each setting as its own 'sess_fv_<id>_<name>' entry, so there is
 * no single entry for the Filter to look for.
 *
 * @param mixed $id The Filter id
 *
 * @return bool
 */
function flowview_filter_session_exists($id): bool {
	if (!isset($_SESSION) || !is_array($_SESSION)) {
		return false;
	}

	$prefix = 'sess_fv_' . (int) $id . '_';

	foreach (array_keys($_SESSION) as $key) {
		if (strpos((string) $key, $prefix) === 0) {
			return true;
		}
	}

	return false;
}

/**
 * flowview_reset_filter_session - Forget the report page settings and the
 * cached results that the session holds for a Filter, so the page takes the
 * Filter as it is saved the next time it is shown.
 *
 * @param mixed $id The Filter id
 *
 * @return void
 */
function flowview_reset_filter_session($id): void {
	$id = (int) $id;

	if ($id <= 0 || !isset($_SESSION) || !is_array($_SESSION)) {
		return;
	}

	$prefix = 'sess_fv_' . $id . '_';

	foreach (array_keys($_SESSION) as $key) {
		if (strpos((string) $key, $prefix) === 0) {
			unset($_SESSION[$key]);
		}
	}

	if (isset($_SESSION['sess_last_flowview_filter']['query']) && (int) $_SESSION['sess_last_flowview_filter']['query'] == $id) {
		unset($_SESSION['sess_last_flowview_filter']);
	}

	flowview_purge_query_caches($id);
}

/**
 * flowview_seed_filter_request_vars - Fill the report page settings that
 * the request does not carry from the Filter as it is saved.  It is used
 * when the session holds nothing for the Filter, otherwise the page falls
 * back to its defaults instead of the saved Listener, Stream, Sort Field,
 * cutoffs, timespan and display settings.
 *
 * @param array $filter The Filter row from plugin_flowview_queries
 *
 * @return void
 */
function flowview_seed_filter_request_vars(array $filter): void {
	if (!cacti_sizeof($filter)) {
		return;
	}

	/* the Listener and Stream are read from the saved Filter at query time, so they are not seeded here */
	$columns = [
		'sortfield'    => 'sortfield',
		'cutofflines'  => 'cutofflines',
		'cutoffoctets' => 'cutoffoctets',
		'graph_type'   => 'graph_type',
		'graph_height' => 'graph_height',
	];

	foreach ($columns as $variable => $column) {
		if (isset_request_var($variable) || !isset($filter[$column])) {
			continue;
		}

		$value = $filter[$column];

		if ($value === '') {
			continue;
		}

		set_request_var($variable, $value);
	}

	$switches = [
		'table'   => 'panel_table',
		'bytes'   => 'panel_bytes',
		'packets' => 'panel_packets',
		'flows'   => 'panel_flows',
		'usenat'  => 'usenat',
	];

	foreach ($switches as $variable => $column) {
		if (!isset_request_var($variable) && isset($filter[$column])) {
			set_request_var($variable, $filter[$column] == 'on' ? 'true':'false');
		}
	}

	if (!isset_request_var('predefined_timespan') && isset($filter['timespan']) && $filter['timespan'] !== '') {
		set_request_var('predefined_timespan', $filter['timespan']);

		/**
		 * Only the dates of a custom timespan are taken.  A preset leaves them
		 * empty, so load_data_for_filter() works them out on every visit and
		 * the window moves with the preset instead of being kept in the session.
		 */
		if ($filter['timespan'] == 0) {
			if (!isset_request_var('date1') && !empty($filter['startdate'])) {
				set_request_var('date1', strtoupper($filter['startdate']));
			}

			if (!isset_request_var('date2') && !empty($filter['enddate'])) {
				set_request_var('date2', strtoupper($filter['enddate']));
			}
		}
	}
}

/**
 * Deletes a saved flow query filter, refusing to while a Scheduled Report
 * sends it.
 *
 * @return void
 */
function flowview_delete_filter(): void {
	global $config;

	$query = (int) get_filter_request_var('query');

	if (cacti_sizeof(flowview_filter_schedules([$query]))) {
		raise_message('flow_delete', __('Unable to Delete the Flow Filter, as a Scheduled Report sends it.', 'flowview'), MESSAGE_LEVEL_WARN);
	} else {
		flowview_db_execute_prepared('DELETE FROM plugin_flowview_queries
			WHERE id = ?',
			[$query]);

		flowview_materialize_forget([$query]);

		raise_message('flow_deleted');
	}

	header('Location: flowview.php?header=false');
	flowview_exit();
}

/**
 * @return void
 */
function flowview_gettimespan(): void {
	global $config;

	$timespan = get_filter_request_var('predefined_timespan');
	$date1    = get_nfilter_request_var('date1');
	$date2    = get_nfilter_request_var('date2');
	$span     = [];

	if ($timespan > 0) {
		get_timespan($span, time(), $timespan, read_user_setting('first_weekdayid'));
	} else {
		$span['current_value_date1'] = $date1;
		$span['current_value_date2'] = $date2;
		$span['begin_now']           = strtotime($date1);
		$span['end_now']             = strtotime($date2);
	}

	print json_encode($span);
}

/**
 * Shifts the current date1/date2 range backward or forward by the interval
 * selected in the predefined_timeshift dropdown and returns the new range as
 * JSON.  Uses the same interval strings as Cacti's graph time shifting.
 *
 * @return void
 */
function flowview_timeshift(): void {
	global $graph_timeshifts_vals;

	$direction = get_nfilter_request_var('direction') == 'left' ? '-' : '+';
	$shift     = get_filter_request_var('predefined_timeshift');
	$date1     = strtotime(get_nfilter_request_var('date1'));
	$date2     = strtotime(get_nfilter_request_var('date2'));
	$span      = [];

	if (!isset($graph_timeshifts_vals[$shift])) {
		$shift = GTS_1_DAY;
	}

	if ($date1 !== false && $date2 !== false) {
		$interval = $graph_timeshifts_vals[$shift];

		$span['begin_now']           = strtotime($direction . $interval, $date1);
		$span['end_now']             = strtotime($direction . $interval, $date2);
		$span['current_value_date1'] = date('Y-m-d H:i', $span['begin_now']);
		$span['current_value_date2'] = date('Y-m-d H:i', $span['end_now']);
	}

	print json_encode($span);
}

/**
 * @param mixed $data
 *
 * @return void
 */
function flowview_show_summary(&$data): void {
	print isset($data['table']) ? $data['table'] : '';
}


/**
 * @return void
 */
function flowview_display_filter(): void {
	global $stat_report_array, $stat_columns_array, $print_report_array, $print_columns_array;

	global $config, $graph_timeshifts, $graph_timespans, $graph_heights;

	global $cutoff_lines, $cutoff_octets;

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

	$title  = __esc('Undefined Filter [ Select Filter to get Details ]', 'flowview');

	$report_fixed   = false;
	$report_printed = substr((string) get_nfilter_request_var('report'), 0, 1) == 'p';

	if (get_filter_request_var('query') > 0) {
		$row = flowview_db_fetch_row_prepared('SELECT name, statistics, printed
			FROM plugin_flowview_queries
			WHERE id = ?',
			array(get_request_var('query')));

		if (cacti_sizeof($row)) {
			$report_fixed = flowview_filter_report_key($row) != '';
			if ($row['statistics'] > 0) {
				$title = __esc('Statistical Report: %s [ Including overrides as specified below ]', $stat_report_array[$row['statistics']], 'flowview');
			} elseif ($row['printed'] > 0) {
				$title = __esc('Printed Report: %s [ Including overrides as specified below ]', $print_report_array[$row['printed']], 'flowview');
			}
		}
	}

	html_start_box($title . '&nbsp;<span id="text"></span>', '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
		<form id='flowview_filter' action='flowview.php' method='post'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Filter', 'flowview');?>
					</td>
					<td>
						<select id='query' name='query'>
							<option value='-1'><?php print __('Select a Filter', 'flowview');?></option>
							<?php
							$queries = flowview_get_filter_choices((int) get_request_var('query'));

							foreach($queries as $id => $name) {
								print "<option value='" . $id . "'" . (get_request_var('query') == $id ? ' selected':'') . '>' . html_escape($name) . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<span>
							<button type='submit' id='go' class='ui-button ui-corner-all ui-widget ui-state-active' title='<?php print __esc('Apply Filter', 'flowview');?>'><?php print __esc('Go', 'flowview');?></button>
							<button type='button' id='clear' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Clear Filter', 'flowview');?>'><?php print __esc('Clear', 'flowview');?></button>
							<?php if (flowview_can_manage_filters()) { ?>
							<button type='button' id='edit' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Edit the Flow Filter', 'flowview');?>'><?php print __esc('Edit', 'flowview');?></button>
							<button type='button' id='new' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Create new Flow Filter', 'flowview');?>'><?php print __esc('New', 'flowview');?></button>
							<button type='button' id='save' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Save the Flow Filter', 'flowview');?>'><?php print __esc('Save', 'flowview');?></button>
							<button type='button' id='saveas' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Save the existing Flow Filter as new Filter', 'flowview');?>'><?php print __esc('Save As', 'flowview');?></button>
							<button type='button' id='rename' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Rename the Flow Filter', 'flowview');?>'><?php print __esc('Rename', 'flowview');?></button>
							<button type='button' id='delete' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Delete the Flow Filter', 'flowview');?>'><?php print __esc('Delete', 'flowview');?></button>
							<?php } ?>
						</span>
					</td>
				</tr>
			</table>
			<table class='filterTable'>
				<tr>
					<?php
					/* the Report is part of the Filter and what is cached for it, so it is only on the page when the Filter has none */
					$report_shown = get_request_var('query') > 0 && !$report_fixed;

					if ($report_shown) {
					?>
					<td>
						<?php print __('Report', 'flowview');?>
					</td>
					<td>
						<select id='report' name='report'>
							<?php
							$reports = [];

							if (get_request_var('query') > 0) {
								$reports[0] = __('Select a Report', 'flowview');
								foreach($stat_report_array as $key => $value) {
									if ($key > 0) {
										$reports['s' . $key] = __('Statistical: %s', $value, 'flowview');
									}
								}

								foreach($print_report_array as $key => $value) {
									if ($key > 0) {
										$reports['p' . $key] = __('Printed: %s', $value, 'flowview');
									}
								}
							} else {
								$reports[0] = __('Select a Filter First', 'flowview');
							}

							if (cacti_sizeof($reports)) {
								foreach($reports as $key => $value) {
									print "<option value='" . $key . "'" . (get_nfilter_request_var('report') == $key ? ' selected':'') . '>' . $value . '</option>';
								}
							}
							?>
						</select>
					</td>
					<?php } ?>
					<td>
						<?php print __('Sort Field', 'flowview');?>
					</td>
					<td>
						<select id='sortfield' name='sortfield'>
							<?php
							$columns[0] = __('Select a Filter First', 'flowview');

							if (trim(get_request_var('report'), 'sp') != '0') {
								if (substr(get_request_var('report'), 0, 1) == 's') {
									$report = trim(get_request_var('report'), 's');

									if (isset($stat_columns_array[$report])) {
										$columns = $stat_columns_array[$report];
									}
								} else {
									$report = trim(get_request_var('report'), 'p');

									if (isset($print_columns_array[$report])) {
										$columns = $print_columns_array[$report];
									}
								}

								$sortfield = get_request_var('sortfield');
								if (empty($sortfield) || (is_numeric($sortfield) && $sortfield > 0)) {
									set_request_var('sortfield', 'bytes');
								}
							} elseif (get_request_var('query') > 0) {
								$report = flowview_db_fetch_row_prepared('SELECT printed, statistics, sortfield
									FROM plugin_flowview_queries
									WHERE id = ?',
									array(get_request_var('query')));

								if (cacti_sizeof($report)) {
									if ($report['statistics'] > 0) {
										$columns = $stat_columns_array[$report['statistics']];
									} elseif ($report['printed'] > 0) {
										$columns = $print_columns_array[$report['printed']];
									}

									if (is_numeric($report['sortfield']) && $report['sortfield'] > 0) {
										$report['sortfield'] = 'bytes';
									}

									set_request_var('sortfield', $report['sortfield']);
								}
							}

							if (cacti_sizeof($columns)) {
								foreach($columns as $key => $value) {
									print "<option value='" . $key . "'" . (get_request_var('sortfield') == $key ? ' selected':'') . '>' . html_escape($value) . '</option>';
								}
							}
							?>
						</select>
					<td>
						<?php print __('Lines', 'flowview');?>
					</td>
					<td>
						<select id='cutofflines' name='cutofflines'>
							<?php
							if (cacti_sizeof($cutoff_lines)) {
								if (get_request_var('report') != 's99') {
									foreach($cutoff_lines as $key => $value) {
										print "<option value='" . $key . "'" . (get_request_var('cutofflines') == $key ? ' selected':'') . '>' . html_escape($value) . '</option>';
									}
								} else {
									print "<option value='20' selected>" . __('N/A', 'flowview') . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Exclude', 'flowview');?>
					</td>
					<td>
						<select id='exclude' name='exclude'>
							<option value='0'<?php print (get_request_var('exclude') == 0 ? ' selected':'');?>><?php print __('None', 'flowview');?></option>
							<option value='1'<?php print (get_request_var('exclude') == 1 ? ' selected':'');?>><?php print __('Top Sample', 'flowview');?></option>
							<?php
							$samples = [2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15];

							foreach($samples as $s) {
								print "<option value='$s'" . (get_request_var('exclude') == $s ? ' selected':'') . ">" . __('Top %d Samples', $s, 'flowview') . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Octets', 'flowview');?>
					</td>
					<td>
						<select id='cutoffoctets' name='cutoffoctets'>
							<?php
							if (cacti_sizeof($cutoff_octets)) {
								foreach($cutoff_octets as $key => $value) {
									print "<option value='" . $key . "'" . (get_request_var('cutoffoctets') == $key ? ' selected':'') . '>' . html_escape($value) . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td class='nowrap' title='<?php print __esc('Show only Domains on Charts Below', 'flowview');?>'>
						<span>
							<input type='checkbox' id='domains' name='domains' <?php print (get_request_var('domains') == 'true' ? 'checked':'');?>>
							<label for='domains'><?php print __('Domains/Hostnames Only', 'flowview');?></label>
						</span>
					</td>
					<td class='nowrap' title='<?php print __esc('Show the post-NAT (translated) IP/DNS name instead of the original values', 'flowview');?>'>
						<span>
							<input type='checkbox' id='usenat' name='usenat' <?php print (get_request_var('usenat') == 'true' ? 'checked':'');?>>
							<label for='usenat'><?php print __('Use NAT Data', 'flowview');?></label>
						</span>
					</td>
				</tr>
			</table>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Timespan', 'flowview');?>
					</td>
					<td>
						<select id='predefined_timespan' name='predefined_timespan'>
							<?php
							if (cacti_sizeof($graph_timespans)) {
								foreach($graph_timespans as $key => $value) {
									print "<option value='$key'" . (get_request_var('predefined_timespan') == $key ? ' selected':'') . '>' . $value . '</option>';
								}
								print "<option value='0'" . (get_request_var('predefined_timespan') == '0' ? ' selected':'') . '>' . __('Custom', 'flowview') . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('From', 'flowview');?>
					</td>
					<td>
						<input type='text' id='date1' size='15' value='<?php print html_escape_request_var('date1');?>'>
					</td>
					<td>
						<i title='<?php print __esc('Start Date Selector', 'flowview');?>' class='calendar fa fa-calendar-alt' id='startDate'></i>
					</td>
					<td>
						<?php print __('To', 'flowview');?>
					</td>
					<td>
						<input type='text' id='date2' size='15' value='<?php print html_escape_request_var('date2');?>'>
					</td>
					<td>
						<i title='<?php print __esc('End Date Selector', 'flowview');?>' class='calendar fa fa-calendar-alt' id='endDate'></i>
					</td>
					<td>
						<i title='<?php print __esc('Shift Time Backward', 'flowview');?>' class='shiftArrow fa fa-backward timeshiftBackward'></i>
					</td>
					<td>
						<select id='predefined_timeshift' title='<?php print __esc('Define Shifting Interval', 'flowview');?>'>
							<?php
							$start_val = 1;
							$end_val = cacti_sizeof($graph_timeshifts) + 1;
							if (cacti_sizeof($graph_timeshifts)) {
								for ($shift_value=$start_val; $shift_value < $end_val; $shift_value++) {
									print "<option value='$shift_value'" . (get_request_var('predefined_timeshift') == $shift_value ? ' selected':'') . '>' . title_trim($graph_timeshifts[$shift_value], 40) . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td>
						<i title='<?php print __esc('Shift Time Forward', 'flowview');?>' class='shiftArrow fa fa-forward timeshiftForward'></i>
					</td>
				</tr>
			</table>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Graph', 'flowview');?>
					</td>
					<td>
						<select id='graph_type' name='graph_type'>
						<?php print '<option value="bar"' . (get_request_var('graph_type') == 'bar' ? ' selected':'') . '>' . __('Bar', 'flowview') . '</option>'?>
						<?php print '<option value="pie"' . (get_request_var('graph_type') == 'pie' ? ' selected':'') . '>' . __('Pie', 'flowview') . '</option>'?>
						<?php print '<option value="treemap"' . (get_request_var('graph_type') == 'treemap' ? ' selected':'') . '>' . __('Treemap', 'flowview') . '</option>'?>
						</select>
					</td>
					<td>
						<?php print __('Height', 'flowview');?>
					</td>
					<td>
						<select id='graph_height' name='graph_height'>
							<?php
							foreach($graph_heights as $h => $name) {
								print "<option value='$h'" . (get_request_var('graph_height') == $h ? ' selected':'') . '>' . html_escape($name) . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Show/Hide', 'flowview');?>
					</td>
					<td class='nowrap'>
						<span>
							<input type='checkbox' id='table' name='table' <?php print (get_request_var('table') == 'true' ? 'checked':'');?>>
							<label for='table'><?php print __('Table', 'flowview');?></label>
						</span>
					</td>
					<td class='nowrap'>
						<span>
							<input type='checkbox' id='bytes' name='bytes' <?php print (get_request_var('bytes') == 'true' ? 'checked':'') . ($report_printed ? ' disabled':'');?>>
							<label for='bytes'><?php print __('Bytes', 'flowview');?></label>
						</span>
					</td>
					<td class='nowrap'>
						<span>
							<input type='checkbox' id='packets' name='packets' <?php print (get_request_var('packets') == 'true' ? 'checked':'') . ($report_printed ? ' disabled':'');?>>
							<label for='packets'><?php print __('Packets', 'flowview');?></label>
						</span>
					</td>
					<td class='nowrap'>
						<span>
							<input type='checkbox' id='flows' name='flows' <?php print (get_request_var('flows') == 'true' ? 'checked':'') . ($report_printed ? ' disabled':'');?>>
							<label for='flows'><?php print __('Flows', 'flowview');?></label>
						</span>
					</td>
					<td>
						<span>
							<button type='button' id='export' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Export Raw Data', 'flowview');?>'><?php print __esc('Export', 'flowview');?></button>
						</span>
					</td>
				</tr>
			</table>
		</form>
		</td>
	</tr>
    <tr>
		<td>
			<div id='save_div' style='display:none;' title='<?php print __esc('Save Flow Filter', 'flowview');?>'>
				<form id='save_form' style='padding:3px;margin:3px;' method='post' action='#'>
					<label for='snewname' style='margin:5px;'><?php print __esc('New Name', 'flowview');?></label>
					<input id='snewname' type='text' style='margin:5px;' size='35'>
					<br>
					<button id='ssave' type='submit' class='ui-button ui-corner-all ui-widget ui-state-active' style='float:right;margin:5px;'><?php print __esc('Save', 'flowview');?></button>
					<button id='scancel' type='button' class='ui-button ui-corner-all ui-widget' style='float:right;margin:5px;'><?php print __esc('Cancel', 'flowview');?></button>
					<input id='snew' type='hidden' value='0'>
					<input id='srename' type='hidden' value='0'>
				</form>
			</div>
			<div id='delete_div' style='display:none;' title='<?php print __esc('Delete Flow Filter', 'flowview');?>'>
				<form id='delete_form' style='padding:3px;margin:3px;' method='post' action='#'>
					<p><?php print __('To Delete this Flow Filter, press Continue.  If the Flow Filter is in use in a Scheduled Report, the operation will be blocked.', 'flowview');?></p>
					<br>
					<button id='dsave' type='submit' style='float:right;margin:5px;' class='ui-button ui-corner-all ui-widget ui-state-active'><?php print __esc('Continue', 'flowview');?></button>
					<button id='dcancel' type='button' style='float:right;margin:5px;' class='ui-button ui-corner-all ui-widget'><?php print __esc('Cancel', 'flowview');?></button>
				</form>
			</div>
		</td>
	</tr>
	<tr><td>
	<script type='text/javascript' <?php print plugin_flowview_csp_nonce(); ?>>

	var height    = $(window).height() - 200;
	var date1Open = false;
	var date2Open = false;
	var graphType = <?php print json_encode((string) get_request_var('graph_type'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);?>;

	/* the Filter the page was drawn for, should the Filter select have lost it */
	var flowviewQueryId = <?php print (int) get_request_var('query');?>;

	var byteLabel       = <?php print json_encode(__('Bytes', 'flowview'));?>;
	var byteBarTitle    = <?php print json_encode(__('Top %s Distribution Chart of Bytes', get_request_var('cutofflines'), 'flowview'));?>;
	var bytePieTitle    = <?php print json_encode(__('Top %s Pie Chart of Bytes', get_request_var('cutofflines'), 'flowview'));?>;
	var byteTreeTitle   = <?php print json_encode(__('Top %s Treemap Chart of Bytes', get_request_var('cutofflines'), 'flowview'));?>;

	var packetLabel     = <?php print json_encode(__('Packets', 'flowview'));?>;
	var packetBarTitle  = <?php print json_encode(__('Top %s Distribution Chart of Packets', get_request_var('cutofflines'), 'flowview'));?>;
	var packetPieTitle  = <?php print json_encode(__('Top %s Pie Chart of Packets', get_request_var('cutofflines'), 'flowview'));?>;
	var packetTreeTitle = <?php print json_encode(__('Top %s Treemap Chart of Packets', get_request_var('cutofflines'), 'flowview'));?>;

	var flowLabel       = <?php print json_encode(__('Flows', 'flowview'));?>;
	var flowBarTitle    = <?php print json_encode(__('Top %s Distribution Chart of Flows', get_request_var('cutofflines'), 'flowview'));?>;
	var flowPieTitle    = <?php print json_encode(__('Top %s Pie Chart of Flows', get_request_var('cutofflines'), 'flowview'));?>;
	var flowTreeTitle   = <?php print json_encode(__('Top %s Treemap Chart of Flows', get_request_var('cutofflines'), 'flowview'));?>;

	var pattern = [
		'#1f77b4',
		'#aec7e8',
		'#ff7f0e',
		'#ffbb78',
		'#2ca02c',
		'#98df8a',
		'#d62728',
		'#ff9896',
		'#9467bd',
		'#c5b0d5',
		'#8c564b',
		'#c49c94',
		'#e377c2',
		'#f7b6d2',
		'#7f7f7f',
		'#c7c7c7',
		'#bcbd22',
		'#dbdb8d',
		'#17becf',
		'#9edae5'
	];

	if (height < 300 || height > 400) {
		height = 400;
	}

	$(function() {
		$('#bytes').off('click').on('click', function() {
			updateSession();

			if (!$('#bytes').is(':checked')) {
				$('#wrapperbytes').hide();
			} else {
				$('#wrapperbytes').show();
			}
		});

		$('#packets').off('click').on('click', function() {
			updateSession();

			if (!$('#packets').is(':checked')) {
				$('#wrapperpackets').hide();
			} else {
				$('#wrapperpackets').show();
			}
		});

		$('#flows').off('click').on('click', function() {
			updateSession();

			if (!$('#flows').is(':checked')) {
				$('#wrapperflows').hide();
			} else {
				$('#wrapperflows').show();
			}
		});

		$('#query').off('change').on('change', function() {
			changeQuery(true);
		});

		$('#domains, #usenat, #exclude, #graph_type, #graph_height, #report, #sortfield, #cutofflines, #cutoffoctets').off('change').on('change', function() {
			applyFilter(false);
		});

		$('#predefined_timespan').off('change').on('change', function() {
			applyTimespan();
		});

		$('.timeshiftBackward').off('click').on('click', function() {
			timeshiftFilter('left');
		});

		$('.timeshiftForward').off('click').on('click', function() {
			timeshiftFilter('right');
		});

		$('#flowview_filter').on('submit', function(event) {
			event.preventDefault();
			applyFilter(false);
		});

		$('#export').off('click').on('click', function() {
			exportData();
		});

		$('#clear').off('click').on('click', function() {
			clearFilter();
		});

		$('#save').off('click').on('click', function() {
			saveFilter();
		});

		$('#edit').off('click').on('click', function() {
			var query = $('#query').val() > 0 ? $('#query').val() : flowviewQueryId;

			strURL = urlPath + 'plugins/flowview/flowview_filters.php' +
				'?action=edit&header=false' +
				(query > 0 ? '&id=' + query : '') +
				'&return=flowview.php';

			loadPageNoHeader(strURL);
		});

		$('#new').off('click').on('click', function() {
			strURL = urlPath + 'plugins/flowview/flowview_filters.php' +
				'?action=edit&header=false' +
				'&return=flowview.php';

			loadPageNoHeader(strURL);
		});

		$('#save_div, #delete_div').dialog({
			autoOpen: false,
			autoResize: true,
			modal: true,
			resizable: false,
			minHeight: 80,
			minWidth: 500
		});

		$('#rename').off('click').on('click', function() {
			$('#save_div').dialog('option', 'title', <?php print json_encode(__('Rename Layout', 'flowview'));?>);
			$('#snewname').attr('value', $('#query option:selected').text());
			$('#snew').attr('value', '0');
			$('#srename').attr('value', '1');
			$('#save_div').dialog('open');
		});

		$('#saveas').off('click').on('click', function() {
			$('#snewname').attr('value', $('#query option:selected').text() + <?php print json_encode(__(' <new>', 'flowview'));?>);
			$('#snew').attr('value', '1');
			$('#srename').attr('value', '0');
			$('#save_div').dialog('open');
		});

		$('#delete').off('click').on('click', function() {
			$('#delete_div').dialog('open');
		});

		$('#dcancel').off('click').on('click', function() {
			$('#delete_div').dialog('close');
		});

		$('#delete_form').off('submit').on('submit', function(event) {
			event.preventDefault();
			$('#delete_div').dialog('close');
			deleteFilter();
		});

		$('#dsave').off('click').on('click', function() {
			$('#delete_div').dialog('close');
			deleteFilter();
		});

		$('#scancel').off('click').on('click', function() {
			$('#save_div').dialog('close');
		});

		$('#save_form').off('submit').on('submit', function(event) {
			event.preventDefault();
			$('#save_div').dialog('close');

			if ($('#srename').val() == '1') {
				renameFilter();
			} else {
				saveAsFilter();
			}
		});

		function saveAsFilter() {
			var strURL  = 'flowview.php?action=saveasfilter';
			var postData = $('#flowview_filter').serializeForm();

			strURL += '&sname='+encodeURIComponent($('#snewname').val());

			loadPageUsingPost(strURL, postData);
		}

		function renameFilter() {
			var strURL  = 'flowview.php?action=renamefilter';
			$.post(strURL, {
				__csrf_magic: csrfMagicToken,
				query: $('#query').val(),
				sname: $('#snewname').val()
			}, function(data) {
				var strURL  = 'flowview.php?query='+$('#query').val()+'&header=false';
				loadPageNoHeader(strURL);
			});
		}

		function deleteFilter() {
			var strURL  = 'flowview.php?action=deletefilter';
			$.post(strURL, {
				__csrf_magic: csrfMagicToken,
				query: $('#query').val()
			}, function(data) {
				var strURL  = 'flowview.php?query=-1&header=false';
				loadPageNoHeader(strURL);
			});
		}

		function exportData() {
			var strURL  = 'flowview.php?action=export';
			strURL += '&query='+$('#query').val();
			document.location = strURL;
			Pace.stop();
		}

		if ($('#query').val() == -1) {
			$('#save').prop('disabled', true);
			$('#saveas').prop('disabled', true);
			$('#edit').prop('disabled', true);
			$('#rename').prop('disabled', true);
			$('#delete').prop('disabled', true);

			if ($('#save').button('instance') !== undefined) {
				$('#save').button('disable');
				$('#saveas').button('disable');
				$('#edit').button('disable');
				$('#rename').button('disable');
				$('#delete').button('disable');
			}
		} else {
			$('#save').prop('disabled', false);
			$('#saveas').prop('disabled', false);
			$('#edit').prop('disabled', false);
			$('#rename').prop('disabled', false);
			$('#delete').prop('disabled', false);

			if ($('#save').button('instance') !== undefined) {
				$('#save').button('enable');
				$('#saveas').button('enable');
				$('#edit').button('enable');
				$('#rename').button('enable');
				$('#delete').button('enable');
			}
		}

		$('#table').off('click').on('click', function() {
			updateSession();

			if (!$('#table').is(':checked')) {
				$('#flowcontent').hide();
			} else {
				$('#flowcontent').show();
			}
		});

		if ($('#table').is('checked')) {
			$('#flowcontent').show();
		}

		if ($('#table').is(':checked') || <?php print (isset_request_var('statistics') ? (get_nfilter_request_var('statistics') == 99 ? 'true':'false'):'true');?>) {
			$('#flowcontent').show();
		} else {
			$('#flowcontent').hide();
		}

		if ($('#bytes').is(':checked')) {
			$('#wrapperbytes').show();
		}

		if ($('#packets').is(':checked')) {
			$('#wrapperpackets').show();
		}

		if ($('#flows').is(':checked')) {
			$('#wrapperflows').show();
		}

		$.tablesorter.addParser({
			id: 'bytes',
			is: function(s, table, cell, cellIndex) {
				return false;
			},

			format: function(s, table, cell, cellIndex) {
				if (s.indexOf('MB') > 0) {
					loc=s.indexOf('MB');
					return s.substring(0,loc) * 1024 * 1024;
				} else if (s.indexOf('KB') > 0) {
					loc=s.indexOf('KB');
					return s.substring(0,loc) * 1024;
				} else if (s.indexOf('Bytes') > 0) {
					loc=s.indexOf('Bytes');
					return s.substring(0,loc);
				} else if (s.indexOf('GB') > 0) {
					loc=s.indexOf('GB');
					return s.substring(0,loc) * 1024 * 1024 * 1024;
				} else if (s.indexOf('TB') > 0) {
					loc=s.indexOf('TB');
					return s.substring(0,loc) * 1024 * 1024 * 1024 * 1024;
				} else {
					return s;
				}
			},

			type: 'numeric'
		});

		$('#sorttable').tablesorter({
			widgets: ['zebra', 'resizable'],
			widgetZebra: { css: ['even', 'odd'] },
			headerTemplate: '<div class="textSubHeaderDark">{content} {icon}</div>',
			cssIconAsc: 'fa-sort-up',
			cssIconDesc: 'fa-sort-down',
			cssIconNone: 'fa-sort',
			cssIcon: 'fa'
		});

		$('.tablesorter-resizable-container').hide();

		$('#startDate').on('click', function() {
			if (date1Open) {
				date1Open = false;
				$('#date1').datetimepicker('hide');
			} else {
				date1Open = true;
				$('#date1').datetimepicker('show');
			}
		});

		$('#endDate').on('click', function() {
			if (date2Open) {
				date2Open = false;
				$('#date2').datetimepicker('hide');
			} else {
				date2Open = true;
				$('#date2').datetimepicker('show');
			}
		});

		$('#date1').datetimepicker({
			minuteGrid: 10,
			stepMinute: 1,
			showAnim: 'slideDown',
			numberOfMonths: 1,
			timeFormat: 'HH:mm',
			dateFormat: 'yy-mm-dd',
			showButtonPanel: false
		});

		$('#date2').datetimepicker({
			minuteGrid: 10,
			stepMinute: 1,
			showAnim: 'slideDown',
			numberOfMonths: 1,
			timeFormat: 'HH:mm',
			dateFormat: 'yy-mm-dd',
			showButtonPanel: false
		});

		$('#fdialog').dialog({
			autoOpen: false,
			width: 400,
			height: 120,
			resizable: false,
			modal: true
		});

		$('td').tooltip();

		if ($('#date1').val() == '') {
			initTimespan();
		}

		if ($('#report').length) {
			if ($('#report').val().indexOf('p') >= 0) {
				$('#bytes').prop('disabled', true);
				$('#flows').prop('disabled', true);
				$('#packets').prop('disabled', true);
			} else {
				$('#bytes').prop('disabled', false);
				$('#flows').prop('disabled', false);
				$('#packets').prop('disabled', false);
			}
		}

		// Setup the charts
		var charts = [ 'chartbytes', 'chartpackets', 'chartflows' ];
		var width = $(window).width() - 50;

		$.each(charts, function(key, value) {
			switch(value) {
				case 'chartbytes':
					if ($('#graph_type').val() == 'bar') {
						renderBarChart('bytes', 'chartbytes', byteBarTitle, byteLabel, $('#graph_height').val(), width);
					} else if ($('#graph_type').val() == 'pie') {
						renderPieChart('bytes', 'chartbytes', bytePieTitle, byteLabel, $('#graph_height').val(), width);
					} else {
						renderTreemapChart('bytes', 'chartbytes', byteTreeTitle, byteLabel, $('#graph_height').val(), width);
					}

					break;
				case 'chartflows':
					if ($('#graph_type').val() == 'bar') {
						renderBarChart('flows', 'chartflows', flowBarTitle, flowLabel, $('#graph_height').val(), width);
					} else if ($('#graph_type').val() == 'pie') {
						renderPieChart('flows', 'chartflows', flowPieTitle, flowLabel, $('#graph_height').val(), width);
					} else {
						renderTreemapChart('flows', 'chartflows', flowTreeTitle, flowLabel, $('#graph_height').val(), width);
					}

					break;
				case 'chartpackets':
					if ($('#graph_type').val() == 'bar') {
						renderBarChart('packets', 'chartpackets', packetBarTitle, packetLabel, $('#graph_height').val(), width);
					} else if ($('#graph_type').val() == 'pie') {
						renderPieChart('packets', 'chartpackets', packetPieTitle, packetLabel, $('#graph_height').val(), width);
					} else {
						renderTreemapChart('packets', 'chartpackets', packetTreeTitle, packetLabel, $('#graph_height').val(), width);
					}

					break;
			}
		});
	});

	/* the Report is not on the page when the Filter has one, as the server knows it from the Filter */
	function reportParam() {
		return $('#report').length ? '&report=' + $('#report').val() : '';
	}

	function renderBarChart(type, bindto, title, label, height, width) {
		$.getJSON('flowview.php?action=chartdata&type=' + type +
			'&domains='      + $('#domains').is(':checked') +
			'&usenat='      + $('#usenat').is(':checked') +
			'&query='        + $('#query').val()  +
			reportParam() +
			'&sortfield='    + ($('#sortfield').val() != null ? $('#sortfield').val():'') +
			'&cutofflines='  + $('#cutofflines').val()  +
			'&cutoffoctets=' + $('#cutoffoctets').val() +
			'&exclude='      + $('#exclude').val() +
			'&graph_type='   + $('#graph_type').val() +
			'&graph_height=' + $('#graph_height').val() +
			'&date1='        + $('#date1').val()   +
			'&date2='        + $('#date2').val(), function(data) {

			var chartBar = bb.generate({
				title: { text: title },
				bindto: '#'+bindto,
				size: {
					height: height,
					width: width
				},
				onresize: function() {
					width = $(window).width() - 50;
					this.resize({width:width});
				},
				data: {
					type: 'bar',
					json: data,
					mimeType: 'json',
					keys: {
						x: 'name',
						value: ['value'],
						index: ['index']
					},
					color: function(color, d) {
						return pattern[d.index];
					}
				},
				legend: { hide: true },
				axis: {
					x: {
						type: 'category',
						tick: {
							rotate: 15,
							multiline: false
						},
						height: 80
					},
					y: {
						label: label,
						position: 'outer-middle',
						tick: {
							format: function(d) { return numFormatter(d); }
						}
					}
				}
			});

			Pace.stop();
		});
	}

	function renderTreemapChart(type, bindto, title, label, height, width) {
		$.getJSON('flowview.php?action=chartdata&type=' + type +
			'&domains='      + $('#domains').is(':checked') +
			'&usenat='      + $('#usenat').is(':checked') +
			'&query='        + $('#query').val()  +
			reportParam() +
			'&sortfield='    + ($('#sortfield').val() != null ? $('#sortfield').val():'') +
			'&cutofflines='  + $('#cutofflines').val()  +
			'&cutoffoctets=' + $('#cutoffoctets').val() +
			'&exclude='      + $('#exclude').val() +
			'&graph_type='   + $('#graph_type').val() +
			'&graph_height=' + $('#graph_height').val() +
			'&date1='        + $('#date1').val()   +
			'&date2='        + $('#date2').val(), function(data) {

			var columns = [];

			$.each(data, function(index, value) {
				columns[index] = [value.name, value.value];
			});

			var chartTreemap = bb.generate({
				title: { text: title },
				bindto: '#'+bindto,
				padding: {
					top: 40,
					right: 100,
					bottom: 40,
					left: 100
				},
				size: {
					height: height,
					width: width
				},
				onresize: function() {
					width = $(window).width() - 50;
					this.resize({width:width});
				},
				treemap: {
					tile: 'binary',
					label: {
						threshold: 0.03,
						format: function(value, ratio, id) {
							var ratio = ratio * 100;
							var dvalue = value;
							var dratio = ratio.toLocaleString(undefined, {maximumFractionDigits: 2}) + ' %';

							return id + "\n" + numFormatter(dvalue).toLocaleString(undefined) + ' ' + label + "\n" + dratio;
						}
					}
				},
				data: {
					type: 'treemap',
					columns: columns,
					labels: {
						colors: '#fff'
					}
				},
			});

			Pace.stop();
		});
	}

	function renderPieChart(type, bindto, title, label, height, width) {
		$.getJSON('flowview.php?action=chartdata&type=' + type +
			'&domains='      + $('#domains').is(':checked') +
			'&usenat='      + $('#usenat').is(':checked') +
			'&query='        + $('#query').val()  +
			reportParam() +
			'&sortfield='    + ($('#sortfield').val() != null ? $('#sortfield').val():'') +
			'&cutofflines='  + $('#cutofflines').val()  +
			'&cutoffoctets=' + $('#cutoffoctets').val() +
			'&exclude='      + $('#exclude').val() +
			'&graph_type='   + $('#graph_type').val() +
			'&graph_height=' + $('#graph_height').val() +
			'&date1='        + $('#date1').val()   +
			'&date2='        + $('#date2').val(), function(data) {

			var columns = [];

			$.each(data, function(index, value) {
				columns[index] = [value.name, value.value];
			});

			var chartPie = bb.generate({
				title: { text: title },
				bindto: '#'+bindto,
				padding: {
					top: 40,
					right: 100,
					bottom: 40,
					left: 100
				},
				size: {
					height: height,
					width: width
				},
				onresize: function() {
					width = $(window).width() - 50;
					this.resize({width:width});
				},
				pie: {
					label: {
						format: function(value, ratio, id) {
							var ratio = ratio * 100;
							var dvalue = value;
							var dratio = ratio.toLocaleString(undefined, {maximumFractionDigits: 2}) + ' %';

							return numFormatter(dvalue).toLocaleString(undefined) + "\n" + dratio;
						}
					}
				},
				data: {
					type: 'pie',
					columns: columns,
					labels: {
						colors: '#fff'
					}
				},
			});

			Pace.stop();
		});
	}

	function numFormatter(num) {
		suffix = '';
		if (num >= 1000) {
			num /= 1000;
			suffix = 'K';
		}

		if (num >= 1000) {
			num /= 1000;
			suffix = 'M';
		}

		if (num >= 1000) {
			num /= 1000;
			suffix = 'G';
		}

		if (num >= 1000) {
			num /= 1000;
			suffix = 'T';
		}

		if (num >= 1000) {
			num /= 1000;
			suffix = 'P';
		}

		return num.toFixed(2) + ' ' + suffix;
	}

	function saveFilter() {
		$.post(urlPath + 'plugins/flowview/flowview.php' +
			'?action=savefilter' +
			'&query='        + $('#query').val() +
			'&domains='      + $('#domains').is(':checked') +
			'&usenat='      + $('#usenat').is(':checked') +
			'&timespan='     + $('#predefined_timespan').val() +
			reportParam() +
			'&sortfield='    + ($('#sortfield').val() != null ? $('#sortfield').val():'') +
			'&cutofflines='  + $('#cutofflines').val() +
			'&cutoffoctets=' + $('#cutoffoctets').val() +
			'&date1='        + encodeURIComponent($('#date1').val()) +
			'&date2='        + encodeURIComponent($('#date2').val()) +
			'&table='        + $('#table').is(':checked') +
			'&bytes='        + $('#bytes').is(':checked') +
			'&packets='      + $('#packets').is(':checked') +
			'&flows='        + $('#flows').is(':checked') +
			'&exclude='      + $('#exclude').val() +
			'&graph_type='   + $('#graph_type').val() +
			'&graph_height=' + $('#graph_height').val(), {__csrf_magic: csrfMagicToken}, function(data) {
			Pace.stop();

			if (data['error']) {
				$('#text').show().text('[ ' + data['error'] + ' ]').fadeOut(5000);
				return;
			}

			if (data['rematerialize']) {
				if (data['queued']) {
					$('#text').show().text('[ <?php print __esc('Filter Settings Saved.  The materialization of this Filter that was running is being stopped, and it is queued again under the new settings.', 'flowview');?> ]').fadeOut(10000);
				} else {
					$('#text').show().text('[ <?php print __esc('Filter Settings Saved.  This Filter has been queued for materialization in the background.', 'flowview');?> ]').fadeOut(10000);
				}
			} else {
				$('#text').show().text('[ ' + <?php print json_encode(__('Filter Settings Saved', 'flowview'));?> + ' ]').fadeOut(2000);
			}
		}, 'json');
	}

	function updateSession() {
		$.get(urlPath + 'plugins/flowview/flowview.php' +
			'?action=updatesess' +
			'&query='   + $('#query').val() +
			'&domains=' + $('#domains').is(':checked') +
			'&usenat=' + $('#usenat').is(':checked') +
			'&table='   + $('#table').is(':checked') +
			'&bytes='   + $('#bytes').is(':checked') +
			'&packets=' + $('#packets').is(':checked') +
			'&flows='   + $('#flows').is(':checked'));
	}

	function initTimespan() {
		if ($('#predefined_timespan').val() != '0') {
			$.getJSON(urlPath + 'plugins/flowview/flowview.php' +
				'?action=gettimespan' +
				'&init=true' +
				'&predefined_timespan='+$('#predefined_timespan').val(), function(data) {
				$('#date1').val(data['current_value_date1']);
				$('#date2').val(data['current_value_date2']);
			});
		}
	}

	function applyTimespan() {
		if ($('#predefined_timespan').val() != '0') {
			$.getJSON(urlPath + 'plugins/flowview/flowview.php' +
				'?action=gettimespan' +
				'&init=apply' +
				'&predefined_timespan='+$('#predefined_timespan').val(), function(data) {
				$('#date1').val(data['current_value_date1']);
				$('#date2').val(data['current_value_date2']);
				applyFilter();
			});
		}
	}

	function setCustomTimespan() {
		$('#predefined_timespan').val('0');

		if ($('#predefined_timespan').selectmenu('instance') !== undefined) {
			$('#predefined_timespan').selectmenu('refresh');
		}
	}

	function timeshiftFilter(direction) {
		$.getJSON(urlPath + 'plugins/flowview/flowview.php' +
			'?action=timeshift' +
			'&direction='           + direction +
			'&predefined_timeshift=' + $('#predefined_timeshift').val() +
			'&date1='               + encodeURIComponent($('#date1').val()) +
			'&date2='               + encodeURIComponent($('#date2').val()), function(data) {
			if (data['current_value_date1'] !== undefined) {
				$('#date1').val(data['current_value_date1']);
				$('#date2').val(data['current_value_date2']);
				setCustomTimespan();
				applyFilter();
			}
		});
	}

	/* the Listener, Stream and NAT setting are part of the Filter, so they come from the one selected */
	function changeQuery() {
		loadPageNoHeader(urlPath+'plugins/flowview/flowview.php' +
			'?action=query'         +
			'&domains='             + $('#domains').is(':checked') +
			'&query='               + $('#query').val() +
			'&predefined_timespan=' + $('#predefined_timespan').val() +
			'&date1='               + $('#date1').val() +
			'&date2='               + $('#date2').val() +
			'&header=false');
	}

	function applyFilter(reset) {
		var report = '';
		var extra  = '';

		if (reset) {
			report = '&report=0';
		} else {
			/* only a Filter that has no Report has one on the page */
			report = reportParam();

			if ($('#report').length && $('#report').val().indexOf('p') >= 0) {
				extra = '&table=true&bytes=false&packets=false&flows=false';
			}
		}

		/* the Listener and Stream are part of the Filter, so they are not sent from the page */
		loadPageNoHeader(urlPath+'plugins/flowview/flowview.php' +
			'?action=view'          +
			'&domains='             + $('#domains').is(':checked') +
			'&usenat='             + $('#usenat').is(':checked') +
			'&query='               + $('#query').val() +
			'&predefined_timespan=' + $('#predefined_timespan').val() +
			report +
			'&sortfield='           + ($('#sortfield').val() != null ? $('#sortfield').val():'') +
			'&cutofflines='         + $('#cutofflines').val() +
			'&cutoffoctets='        + $('#cutoffoctets').val() +
			'&exclude='             + $('#exclude').val() +
			'&graph_type='          + $('#graph_type').val() +
			'&graph_height='        + $('#graph_height').val() +
			'&date1='               + $('#date1').val() +
			'&date2='               + $('#date2').val() +
			'&header=false'+extra);
	}

	function clearFilter() {
		loadPageNoHeader('flowview.php?header=false&clear=true');
	}

	$('#date1, #date2').on('change', function() {
		setCustomTimespan();
	});

	</script>
	</td></tr>
	<?php

	html_end_box();
}

/**
 * @param mixed $port_num
 * @param int $port_proto
 *
 * @return mixed
 */
function get_port_name($port_num, int $port_proto = 6) {
	global $config, $graph_timespans;

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

	if (isset($ip_protocols_array[$port_proto])) {
		$port_proto = strtolower($ip_protocols_array[$port_proto]);
	} else {
		$port_proto = '';
	}

	if ($port_num >= 49152) {
		return __('Client/Private (%s)', $port_num, 'flowview');
	} elseif ($port_num == 0) {
		return __('icmp (0)', 'flowview');
	} else {
		$port_name = flowview_db_fetch_cell_prepared('SELECT service
			FROM plugin_flowview_ports
			WHERE port = ?
			AND proto = ?',
			[$port_num, $port_proto]);

		if ($port_name != '') {
			return sprintf('%s (%s)', $port_name, $port_num);
		} else {
			return __esc('Unknown (%s)', $port_num, 'flowview');
		}
	}
}

/**
 * Calculate the lastsent anchor for a schedule saved with base time $start,
 * so the next send lands on the first $start + n * $interval slot at or
 * after $now.
 *
 * @param string $start    the Scheduled Base Time as entered
 * @param int    $interval the send interval in seconds
 * @param int    $now      the current time
 *
 * @return int|false false when the base time or interval is unusable
 */
function flowview_schedule_initial_lastsent(string $start, int $interval, int $now): int|false {
	if ($interval <= 0 || trim($start) === '') {
		return false;
	}

	$base = strtotime($start);

	if ($base === false) {
		return false;
	}

	$steps = 0;

	if ($base < $now) {
		$steps = intdiv($now - $base + $interval - 1, $interval);
	}

	return $base + ($steps - 1) * $interval;
}

/**
 * Advance lastsent to the latest scheduled slot at or before $now, so a
 * late or manual run does not shift the schedule off its base time.
 *
 * @param int $lastsent the stored lastsent anchor
 * @param int $interval the send interval in seconds
 * @param int $now      the time of the run
 *
 * @return int
 */
function flowview_schedule_advance_lastsent(int $lastsent, int $interval, int $now): int {
	if ($interval <= 0 || $lastsent <= 0) {
		return intval($now / 60) * 60;
	}

	// a manual send before the first scheduled slot keeps the future anchor
	if ($now < $lastsent) {
		return $lastsent;
	}

	return $lastsent + intdiv($now - $lastsent, $interval) * $interval;
}

/**
 * Record that a schedule is being sent: move its lastsent anchor on by its
 * interval and note when.  The update only applies while the schedule is as
 * read, so one corrected (flowview_schedule_correct_intervals()) or sent by
 * another run meanwhile is read again and moved on from there, rather than
 * from what it was.
 *
 * @param int $id  The schedule
 * @param int $now
 *
 * @return bool false when the schedule is gone, or kept changing
 */
function flowview_schedule_record_send(int $id, int $now): bool {
	for ($try = 0; $try < 3; $try++) {
		$row = flowview_db_fetch_row_prepared('SELECT sendinterval, lastsent
			FROM plugin_flowview_schedules
			WHERE id = ?',
			[$id]);

		if (!is_array($row) || !cacti_sizeof($row)) {
			return false;
		}

		$next = flowview_schedule_advance_lastsent((int) $row['lastsent'], (int) $row['sendinterval'], $now);

		flowview_db_execute_prepared('UPDATE plugin_flowview_schedules
			SET lastsent = ?, start = ?
			WHERE id = ?
			AND sendinterval = ?
			AND lastsent = ?',
			[$next, date('Y-m-d H:i:s', $now), $id, $row['sendinterval'], $row['lastsent']]);

		if (flowview_db_affected_rows() > 0) {
			return true;
		}

		// no row changed either when it was changed meanwhile, or when it already holds what was written
		$now_row = flowview_db_fetch_row_prepared('SELECT sendinterval, lastsent
			FROM plugin_flowview_schedules
			WHERE id = ?',
			[$id]);

		if (is_array($now_row) && cacti_sizeof($now_row) && (int) $now_row['lastsent'] === $next && (int) $now_row['sendinterval'] === (int) $row['sendinterval']) {
			return true;
		}
	}

	return false;
}

/**
 * Rebase lastsent for a schedule whose send interval is changing, so the
 * next send (lastsent + interval) stays where the old interval put it.
 *
 * @param int $lastsent     the stored lastsent anchor
 * @param int $old_interval the interval the anchor was calculated with
 * @param int $new_interval the interval being stored
 *
 * @return int
 */
function flowview_schedule_rebase_lastsent(int $lastsent, int $old_interval, int $new_interval): int {
	$rebased = $lastsent + $old_interval - $new_interval;

	// without a usable anchor the schedule is already due, keep it that way
	if ($lastsent <= 0 || $rebased <= 0) {
		return $lastsent;
	}

	return $rebased;
}

/**
 * Create the table the Dashboard keeps what is slow to work out in, such as
 * the sizes of the FlowView tables, as JSON by name.
 *
 * @return bool false when it could not be created
 */
function flowview_dashboard_cache_create(): bool {
	return flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_dashboard_cache` (
		name varchar(64) NOT NULL default '',
		data mediumtext NOT NULL,
		last_update int unsigned NOT NULL default '0',
		PRIMARY KEY (name))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - What the Dashboard is slow to work out, kept by the poller'", false) !== false;
}

/**
 * What the Dashboard keeps under a name, while it is recent.
 *
 * @param string $name
 * @param int    $max_age The most seconds since it was kept
 * @param int    $now
 *
 * @return array{data: mixed, last_update: int}|null null when nothing recent is kept
 */
function flowview_dashboard_cache_get(string $name, int $max_age, int $now): ?array {
	$row = flowview_db_fetch_row_prepared('SELECT data, last_update
		FROM plugin_flowview_dashboard_cache
		WHERE name = ?',
		[$name], false);

	if (!is_array($row) || !cacti_sizeof($row) || $now - (int) $row['last_update'] > $max_age) {
		return null;
	}

	$data = json_decode((string) $row['data'], true);

	return $data === null ? null : ['data' => $data, 'last_update' => (int) $row['last_update']];
}

/**
 * Keep what the Dashboard worked out under a name.  The table is created
 * when it is not there yet, as the poller may keep something before the
 * upgrade has run.
 *
 * @param string $name
 * @param mixed  $data Anything json_encode() takes
 * @param int    $now
 *
 * @return bool false when it could not be kept
 */
function flowview_dashboard_cache_set(string $name, mixed $data, int $now): bool {
	// a Cacti log line need not be UTF-8, which would otherwise keep the log from being kept at all
	$json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);

	if ($json === false || !flowview_dashboard_cache_create()) {
		return false;
	}

	return flowview_db_execute_prepared('REPLACE INTO plugin_flowview_dashboard_cache
		(name, data, last_update)
		VALUES (?, ?, ?)',
		[$name, $json, $now], false) !== false;
}

/**
 * The status of a schedule, as a status pill: Disabled, Active, or Stale when
 * it is enabled but its next send is more than 15 minutes overdue, so the
 * poller is not sending it.
 *
 * @param array<string, mixed> $schedule A row of plugin_flowview_schedules
 * @param int                  $now
 *
 * @return string The pill HTML
 */
function flowview_schedule_status_pill(array $schedule, int $now): string {
	$next = (int) $schedule['lastsent'] + (int) $schedule['sendinterval'];

	// the runner skips a Schedule whose Filter is gone or disabled, see plugin_flowview_run_schedule()
	if (array_key_exists('filter_id', $schedule) && empty($schedule['filter_id'])) {
		[$text, $severity, $title] = [__('Error', 'flowview'), 'down', __('Its Filter no longer exists, so it is not sent.  Choose another Filter for it.', 'flowview')];
	} elseif (($schedule['enabled'] ?? '') != 'on') {
		[$text, $severity, $title] = [__('Disabled', 'flowview'), 'none', __('This Schedule is not sent until it is enabled.', 'flowview')];
	} elseif (array_key_exists('filter_enabled', $schedule) && ($schedule['filter_enabled'] ?? 'on') != 'on') {
		[$text, $severity, $title] = [__('Filter Disabled', 'flowview'), 'warn', __('Its Filter is disabled, so it is not sent until the Filter is enabled.', 'flowview')];
	} elseif ($now - $next > 900) {
		[$text, $severity, $title] = [__('Stale', 'flowview'), 'warn', __('It was due at %s but was not sent.  Check that the Cacti poller is running FlowView.', date('Y-m-d H:i', $next), 'flowview')];
	} else {
		[$text, $severity, $title] = [__('Active', 'flowview'), 'up', __('Next sent at %s.', date('Y-m-d H:i', $next), 'flowview')];
	}

	return '<span class="ccPill ccPill--' . $severity . '" title="' . html_escape($title) . '">' . html_escape($text) . '</span>';
}

/**
 * The name of a Schedule's Send Interval: the one it is offered under, or
 * for any other, such as one saved before the intervals were corrected, in
 * the largest whole unit it is a number of.
 *
 * @param int                $seconds
 * @param array<int, string> $intervals The intervals offered, see $sendinterval_arr
 *
 * @return string
 */
function flowview_schedule_interval_label(int $seconds, array $intervals): string {
	if (isset($intervals[$seconds])) {
		return $intervals[$seconds];
	}

	foreach ([604800 => 'Weeks', 86400 => 'Days', 3600 => 'Hours', 60 => 'Minutes'] as $unit => $name) {
		if ($seconds >= $unit && $seconds % $unit === 0) {
			$count = $seconds / $unit;

			switch ($name) {
				case 'Weeks':
					return $count === 1 ? __('Every Week', 'flowview') : __('Every %d Weeks', $count, 'flowview');
				case 'Days':
					return $count === 1 ? __('Every Day', 'flowview') : __('Every %d Days', $count, 'flowview');
				case 'Hours':
					return $count === 1 ? __('Every Hour', 'flowview') : __('Every %d Hours', $count, 'flowview');
				default:
					return $count === 1 ? __('Every Minute', 'flowview') : __('Every %d Minutes', $count, 'flowview');
			}
		}
	}

	return $seconds === 1 ? __('Every Second', 'flowview') : __('Every %s Seconds', number_format_i18n($seconds, 0), 'flowview');
}

/**
 * Correct the Send Intervals of the Schedules saved when the week, two week
 * and month intervals were 5, 10 and 20 days, keeping each one's next send
 * where it is.  Cheap and a no-op once done, so it runs with every poller
 * run, as an install upgraded before the correction was added never ran it.
 *
 * @return int The Schedules corrected
 */
function flowview_schedule_correct_intervals(): int {
	$interval_map = [
		432000  => 604800,
		864000  => 1209600,
		1728000 => 2592000,
	];

	$short = flowview_db_fetch_assoc('SELECT id, sendinterval, lastsent
		FROM plugin_flowview_schedules
		WHERE sendinterval IN (' . implode(', ', array_keys($interval_map)) . ')', false);

	if (!is_array($short) || !cacti_sizeof($short)) {
		return 0;
	}

	cacti_log('Correcting the Week, 2 Week and Month Send Intervals in the plugin_flowview_schedules table.', true, 'FLOWVIEW');

	foreach ($short as $schedule) {
		$old = (int) $schedule['sendinterval'];
		$new = $interval_map[$old];

		// only while it is as read, so a send the runner records meanwhile is kept
		flowview_db_execute_prepared('UPDATE plugin_flowview_schedules
			SET sendinterval = ?, lastsent = ?
			WHERE id = ?
			AND sendinterval = ?
			AND lastsent = ?',
			[$new, flowview_schedule_rebase_lastsent((int) $schedule['lastsent'], $old, $new), $schedule['id'], $old, $schedule['lastsent']]);
	}

	return cacti_sizeof($short);
}

/**
 * The Filters a Schedule can send, keeping its own when it is disabled.  When
 * the Filter of a saved Schedule is gone, or it was saved without one, that
 * is shown first, so the Schedule is not quietly saved with another Filter;
 * save_schedules() refuses it until one is chosen.  A new Schedule is offered
 * the Filters alone.
 *
 * @param int  $query_id The Schedule's Filter
 * @param bool $saved    Whether the Schedule is saved already
 *
 * @return array<int|string, string>
 */
function flowview_schedule_filter_choices(int $query_id, bool $saved = true): array {
	$choices = flowview_get_filter_choices($query_id);

	if ($saved && !isset($choices[$query_id])) {
		$choices = [$query_id => __('Filter Missing - Choose a Filter', 'flowview')] + $choices;
	}

	return $choices;
}

/**
 * The Schedules that send each of some Filters, which may not be deleted
 * while they do.
 *
 * @param array<mixed> $filter_ids
 *
 * @return array<int, string[]> The titles of the Schedules, by Filter
 */
function flowview_filter_schedules(array $filter_ids): array {
	$filter_ids = array_values(array_unique(array_map('intval', $filter_ids)));

	if (!cacti_sizeof($filter_ids)) {
		return [];
	}

	$rows = flowview_db_fetch_assoc_prepared('SELECT query_id, title
		FROM plugin_flowview_schedules
		WHERE query_id IN (' . implode(', ', array_fill(0, cacti_sizeof($filter_ids), '?')) . ')
		ORDER BY title',
		$filter_ids);

	$used = [];

	foreach (is_array($rows) ? $rows : [] as $row) {
		$used[(int) $row['query_id']][] = (string) $row['title'];
	}

	return $used;
}

/**
 * Print the stylesheets of the status pills and the Dashboard cards: the
 * shared one and the one of the Cacti theme.  They are printed with the page,
 * as a page reached through Cacti's ajax navigation keeps the head it had.
 *
 * @return void
 */
function flowview_status_styles(): void {
	global $config;

	print get_md5_include_css('plugins/flowview/css/dashboard.css');

	$theme = preg_replace('/[^a-z0-9_-]/i', '', (string) get_selected_theme());

	if ($theme != '' && file_exists($config['base_path'] . '/plugins/flowview/css/' . $theme . '.css')) {
		print get_md5_include_css('plugins/flowview/css/' . $theme . '.css');
	}
}

/**
 * flowview_schedule_queue_id - The reports_queued entry a scheduled report
 * child is run for.  Cacti 1.3's reports_run() passes the schedule as
 * --report-id and the queue entry as --queue-id, while FlowView's own
 * reports_run() for older Cacti passes the queue entry as --report-id.
 *
 * @param array<string, mixed> $options The options getopt() read
 *
 * @return int The queue entry, or 0 when none was given
 */
function flowview_schedule_queue_id(array $options): int {
	foreach (['queue-id', 'report-id'] as $option) {
		if (isset($options[$option])) {
			$value = is_array($options[$option]) ? end($options[$option]) : $options[$option];

			return max(0, (int) $value);
		}
	}

	return 0;
}

/**
 * Count only live registrations of the report children started by run_schedule.php.
 *
 * @return int|false Number of children, or false if the registry could not be read.
 */
function flowview_schedule_running_children(): int|false {
	$children = db_fetch_assoc_prepared('SELECT pid
		FROM processes
		WHERE tasktype = ?
		AND taskname LIKE ?
		AND UNIX_TIMESTAMP(started) + timeout >= UNIX_TIMESTAMP()',
		['flowsched', 'child_%']);

	if (!is_array($children)) {
		// Do not launch another child if we cannot establish capacity.
		return false;
	}

	$running = 0;

	foreach ($children as $child) {
		if (flowview_pid_state((int) $child['pid'], 'run_schedule.php') !== 'dead') {
			$running++;
		}
	}

	return $running;
}

/**
 * flowview_schedule_clear_stale_runs - Remove the FlowView queue entries a
 * scheduler that ended early left running.  The scheduler runs its reports
 * one at a time and removes each entry when its report ends, so once a new
 * scheduler holds the registration, an entry that is still running belongs
 * to one that is gone.  flowview_process.php does not queue a schedule again
 * while it has an entry, so without this its reports would stop.  The entry
 * is removed rather than run again, as its report may already have been sent.
 *
 * The report child of a scheduler that was killed can still be running, and
 * it reads its recipients from the entry, so an entry is kept while its child
 * holds a registration that has not timed out.  Once that has timed out, or
 * there is none, the entry is removed.
 *
 * @return int The entries removed
 */
function flowview_schedule_clear_stale_runs(): int {
	$stale = db_fetch_assoc_prepared('SELECT id, name, source_id
		FROM reports_queued
		WHERE source = ?
		AND status = ?',
		['flowview', 'running']) ?: [];

	$removed = 0;

	foreach ($stale as $entry) {
		$child = (int) db_fetch_cell_prepared('SELECT COUNT(*)
			FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND UNIX_TIMESTAMP(started) + timeout >= UNIX_TIMESTAMP()',
			['flowsched', 'child_' . $entry['source_id']]);

		if ($child > 0) {
			cacti_log(sprintf("NOTE: Keeping the FlowView Scheduled Report '%s' (Schedule %s) left running by a scheduler that ended, as its report is still running", $entry['name'], $entry['source_id']), false, 'FLOWVIEW', POLLER_VERBOSITY_MEDIUM);

			continue;
		}

		cacti_log(sprintf("WARNING: Removing the FlowView Scheduled Report '%s' (Schedule %s) that a scheduler which ended left running, so the Schedule is queued again", $entry['name'], $entry['source_id']), false, 'FLOWVIEW');

		db_execute_prepared('DELETE FROM reports_queued
			WHERE id = ?
			AND status = ?',
			[$entry['id'], 'running']);

		$removed++;
	}

	return $removed;
}

/**
 * @param mixed $id
 * @param mixed $report_id
 *
 * @return void
 */
function plugin_flowview_run_schedule($id, $report_id): void {
	global $config;

	$start_time = microtime(true);

	$schedule = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_schedules
		WHERE id = ?',
		[$id]);

	if (!cacti_sizeof($schedule)) {
		cacti_log(sprintf('WARNING: Flowview Schedule %s no longer exists.  Skipping report generation.', $id), false, 'FLOWVIEW');
		return;
	}

	$query = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_queries
		WHERE id = ?',
		[$schedule['query_id']]);

	if (!cacti_sizeof($query)) {
		cacti_log(sprintf('WARNING: Flowview Schedule %s references Query %s which no longer exists.  Skipping report generation.', $id, $schedule['query_id']), false, 'FLOWVIEW');
		return;
	}

	if (isset($query['enabled']) && $query['enabled'] != 'on') {
		cacti_log(sprintf('WARNING: Flowview Schedule %s uses Filter %s which is disabled.  Skipping report generation.', $id, $schedule['query_id']), false, 'FLOWVIEW');
		return;
	}

	/* get the timespan from the query */
	$span = [];

	get_timespan($span, time(), $query['timespan'], read_user_setting('first_weekdayid'));

	$start = $span['begin_now'];
	$end   = $span['end_now'];

	$subject = __('Netflow - %s', $schedule['title'], 'flowview');

	/* format the html output raw without format file first */
	$body  = '<center>' . PHP_EOL;
	$body .= '<h1>' . html_escape($schedule['title']) . '</h1>' . PHP_EOL;
	$body .= '<h2>From ' . date('Y-m-d H:i:s', $start) . ' to ' . date('Y-m-d H:i:s', $end) . '</h2>' . PHP_EOL;
	$body .= '<h2>Using Query \'' . html_escape($query['name']) . '\'</h2>' . PHP_EOL;
	$body .= '</center>' . PHP_EOL;

	/* get the data and append to the boby */
	$data = load_data_for_filter($schedule['query_id'], $start, $end);
	if ($data !== false) {
		$body .= $data['table'];
	}

	$body_text = html_escape($schedule['title']) . PHP_EOL . PHP_EOL;
	$body_text .= 'From ' . date('Y-m-d H:i:s', $start) . ' to ' . date('Y-m-d H:i:s', $end) . PHP_EOL;
	$body_text .= 'Using Query \'' . html_escape($query['name']) . '\'' . PHP_EOL . PHP_EOL;

	if ($data !== false && cacti_sizeof($data['data'])) {
		$body_text .= implode(', ', array_keys($data['data'][0])) . PHP_EOL;

		foreach($data['data'] as $row) {
			$body_text .= implode(', ', array_values($row)) . PHP_EOL;
		}
	}

	/* process the format file */
	$report_tag  = false;
	$theme       = 'modern';
	$body_html   = '';
	$format      = $schedule['format_file'] != '' ? $schedule['format_file']:'default';
	$format_ok   = reports_load_format_file($format, $output, $report_tag, $theme);

	if ($format_ok) {
		if ($report_tag) {
			$body_html = str_replace('<REPORT>', $body, $output);
		} else {
			$body_html = $output . PHP_EOL . $body;
		}
	} else {
		$body_html = $body;
	}

	$version = db_fetch_cell("SELECT version
		FROM plugin_config
		WHERE directory='flowview'");

    $headers['X-Mailer']   = 'Cacti-FlowView-v' . $version;
    $headers['User-Agent'] = 'Cacti-FlowView-v' . $version;
	$headers['X-Priority'] = '1';

	if ($data !== false && cacti_sizeof($data['data'])) {
		reports_log_and_notify($report_id, $start_time, 'html', 'flowview', $id, $subject, $data['data'], $body, $body_html, $body_text, [], $headers);
	} else {
		cacti_log(sprintf('WARNING: Running of Flowview Schedule %s Returned not Data.  Please Check your Flowview Schedule', $id), false, 'FLOWVIEW');
	}
}

/**
 * @param mixed $string
 *
 * @return void
 */
function flowview_debug($string): void {
	global $debug;

	if ($debug) {
		print 'DEBUG: ' . trim($string) . PHP_EOL;
	}
}

/**
 * @param mixed $id
 * @param mixed $start
 * @param mixed $end
 *
 * @return mixed
 */
function get_flowview_session_key($id, $start, $end) {
	if (isset_request_var('sortfield')) {
		$key = $id . '_' . $start . '_' . $end . '_' .
			get_request_var('report')        . '_' .
			get_request_var('timespan')      . '_' .
			get_request_var('sortfield')     . '_' .
			get_request_var('cutofflines')   . '_' .
			get_request_var('cutoffoctets')  . '_' .
			get_request_var('exclude');

		return $id . '_' . md5($key);
	} else {
		return $id . '_' . md5($id . '_' . $start . '_' . $end);
	}
}

/**
 * purge_flowview_session - This function manages the Cacti session
 * to prevent it from growing too large with session data
 *
 * @return void
 */
function purge_flowview_sessions(): void {
	$now = time();
	$i   = 0;

	if (isset($_SESSION['sess_flowdata']) && cacti_sizeof($_SESSION['sess_flowdata'])) {
		foreach($_SESSION['sess_flowdata'] as $key => $data) {
			if ($now > $data['timeout']) {
				unset($_SESSION['sess_flowdata'][$key]);
			}

			$i++;
		}
	}
}

/**
 * load_data_for_filter - This function will run the query against the
 * database or pull it from a saved session. $start and $end are Unix
 * timestamps; when false, the time is calculated from the query default
 * or from the results of the query.
 *
 * @param int       $id
 * @param int|false $start
 * @param int|false $end
 *
 * @return mixed
 */
function load_data_for_filter(int $id = 0, int|false $start = false, int|false $end = false) {
	global $config;

	$output    = '';
	$title     = '';
	$time      = time();
	$data      = [];

	/* override for graph drilldowns */
	if (isset_request_var('timespan') && get_nfilter_request_var('timespan') == 'session') {
		if (isset($_SESSION['sess_current_date1'])) {
			$start = strtotime($_SESSION['sess_current_date1']);
            $end   = strtotime($_SESSION['sess_current_date2']);
			set_request_var('date1', date('Y-m-d H:i', $start));
			set_request_var('date2', date('Y-m-d H:i', $end));
		}
	}

	if ($id > 0 && !isset_request_var('timespan')) {
		$session = false;

		if ($start == false || $end == false) {
			$timespan = flowview_db_fetch_cell_prepared('SELECT timespan
				FROM plugin_flowview_queries
				WHERE id = ?',
				[$id]);

			$span = [];
			get_timespan($span, time(), $timespan, read_user_setting('first_weekdayid'));

			$start = strtotime($span['current_value_date1']);
			$end   = strtotime($span['current_value_date2']);
		}
	} elseif (isset_request_var('query') && get_request_var('query') > 0 && $start == false) {
		$id = get_request_var('query');

		if (!isset_request_var('date1') || get_request_var('date1') == '') {
			$timespan = flowview_db_fetch_cell_prepared('SELECT timespan
				FROM plugin_flowview_queries
				WHERE id = ?',
				[$id]);

			$span = [];
			get_timespan($span, time(), $timespan, read_user_setting('first_weekdayid'));
			set_request_var('date1', $span['current_value_date1']);
			set_request_var('date2', $span['current_value_date2']);
		}

		$start = strtotime(get_request_var('date1'));
		$end   = strtotime(get_request_var('date2'));

		$session = true;

		purge_flowview_sessions();
	} else {
		return false;
	}

	if ($id > 0) {
		$data = run_flow_query($session, $id, $start, $end);
	} else {
		$data['id'] = 0;
	}

	return $data;
}

/**
 * flowview_filter_entries - The entries of a comma delimited Filter field,
 * split into the ones to match and the ones to exclude, which start with a
 * dash.  Empty entries are dropped.
 *
 * @param mixed $value The field, or a list of its entries
 *
 * @return array include and exclude, each a list of entries
 */
function flowview_filter_entries($value): array {
	$entries = ['include' => [], 'exclude' => []];

	if (is_array($value)) {
		$value = implode(',', $value);
	}

	foreach (explode(',', (string) $value) as $part) {
		$part = trim($part);

		if ($part === '') {
			continue;
		}

		if ($part[0] === '-') {
			$part = trim(substr($part, 1));

			if ($part !== '') {
				$entries['exclude'][] = $part;
			}
		} else {
			$entries['include'][] = $part;
		}
	}

	return $entries;
}

/**
 * Validate one address or CIDR entry after its exclusion dash is removed.
 * Check the prefix before conversion, as older cacti_pton() implementations
 * can throw on negative prefixes or accept malformed ones.
 *
 * @param string $part An IPv4/IPv6 address with an optional CIDR prefix
 *
 * @return bool
 */
function flowview_ip_filter_entry_is_valid(string $part): bool {
	$parts = explode('/', $part, 2);

	// a flow record has no zone, which Cacti 1.2.31 is_ipaddress() accepts by removing it, but the query can not
	if (strpos($part, '%') !== false || !is_ipaddress($parts[0])) {
		return false;
	}

	return !isset($parts[1]) || (ctype_digit($parts[1])
		&& (int) $parts[1] <= (strpos($parts[0], ':') !== false ? 128 : 32));
}

/**
 * Find invalid saved IP fields without raising interactive report messages.
 *
 * @param array $filter A saved Filter, including its address fields.
 *
 * @return array<string> Labels of fields with invalid addresses or networks.
 */
function flowview_filter_ip_errors(array $filter): array {
	$errors = [];
	$fields = [
		'sourceip'        => __('Source IP', 'flowview'),
		'destip'          => __('Destination IP', 'flowview'),
		'postnatsourceip' => __('Post NAT Source IP', 'flowview'),
		'postnatdestip'   => __('Post NAT Destination IP', 'flowview'),
	];

	foreach ($fields as $field => $label) {
		$entries = flowview_filter_entries((string) ($filter[$field] ?? ''));

		foreach (array_merge($entries['include'], $entries['exclude']) as $part) {
			if (!flowview_ip_filter_entry_is_valid($part)) {
				$errors[] = $label;

				break;
			}
		}
	}

	return $errors;
}

/**
 * get_numeric_filter - This function constructs a $sql_where
 * from a comma delimited list of numbers.  A number with a leading
 * dash is excluded, so '-53' matches everything but 53, and
 * '80,443,-8080' matches 80 and 443 but never 8080.
 *
 * @param mixed $sql_where
 * @param mixed $sql_params
 * @param mixed $value
 * @param mixed $column
 *
 * @return mixed
 */
function get_numeric_filter($sql_where, &$sql_params, $value, $column) {
	$sql_where = trim($sql_where);

	if (is_array($value)) {
		$value = implode(',', $value);
	}

	if ($value == '') {
		return $sql_where;
	}

	$entries    = flowview_filter_entries($value);
	$predicates = [];
	$params     = $sql_params;

	foreach (['include' => 'IN', 'exclude' => 'NOT IN'] as $kind => $operator) {
		$numbers = array_values(array_filter($entries[$kind], 'is_numeric'));

		if (cacti_sizeof($numbers)) {
			$predicates[] = "`$column` $operator (" . implode(', ', array_fill(0, cacti_sizeof($numbers), '?')) . ')';
			$sql_params   = array_merge($sql_params, $numbers);
		} elseif (cacti_sizeof($entries[$kind]) || ($kind == 'include' && !cacti_sizeof($entries['exclude']))) {
			// entries were given, but none of them is a number
			$predicates = ['1 = 0'];
			$sql_params = $params;

			break;
		}
	}

	return $sql_where . ($sql_where != '' ? ' AND ':'WHERE ') . implode(' AND ', $predicates);
}

/**
 * get_ip_filter - This function constructs a sql _where from
 * the ip ranges.  This function accepts ip addresses or ranges
 * using the CIDR format.  An address or range with a leading
 * dash is excluded.
 *
 * @param mixed $sql_where
 * @param mixed $sql_params
 * @param mixed $value
 * @param mixed $column
 * @param bool  $quiet      Leave out invalid entries without raising a message
 *
 * @return mixed
 */
function get_ip_filter($sql_where, &$sql_params, $value, $column, bool $quiet = false) {
	$sql_where = trim($sql_where);

	if ($value == '') {
		return $sql_where;
	}

	$entries = flowview_filter_entries($value);
	$where   = [];
	$params  = $sql_params;

	foreach (['include' => '', 'exclude' => 'NOT '] as $kind => $negate) {
		$predicates = [];

		foreach ($entries[$kind] as $part) {
			if (!flowview_ip_filter_entry_is_valid($part)) {
				if ($quiet) {
					continue;
				}

				if (strpos($part, '/') !== false) {
					raise_message('subnet_filter', __('Subnet Filter: %s is not a valid CIDR format', $part, 'flowview'), MESSAGE_LEVEL_ERROR);
				} else {
					raise_message('ip_filter', __('IP Filter: %s is not a valid IP address', $part, 'flowview'), MESSAGE_LEVEL_ERROR);
				}

				continue;
			}

			if (strpos($part, '/') !== false) {
				// Split to $addr['subnet'], $addr['ip']
				$addr = cacti_pton($part);

				if (isset($addr['subnet'])) {
					$network   = $addr['ip'] & $addr['subnet'];
					$broadcast = $network | ~$addr['subnet'];

					// A bitwise AND against a VARBINARY column is not portable: MySQL 8.0
					// casts it correctly, but MariaDB casts both sides to BIGINT, which
					// always matches. A range comparison works on both, and LENGTH()
					// keeps a 4-byte IPv4 range from reaching 16-byte IPv6 rows.
					$predicates[] = "(LENGTH(`$column`) = ? AND `$column` BETWEEN INET6_ATON(?) AND INET6_ATON(?))";

					$sql_params[] = strlen($network);
					$sql_params[] = inet_ntop($network);
					$sql_params[] = inet_ntop($broadcast);
				} else {
					raise_message('subnet_filter', __('Subnet Filter: %s is not a valid CIDR format', $part, 'flowview'), MESSAGE_LEVEL_ERROR);
				}
			} else {
				$predicates[] = "(`$column` = INET6_ATON(?))";

				$sql_params[] = $part;
			}
		}

		if (!empty($predicates)) {
			$where[] = $negate . '(' . implode(' OR ', $predicates) . ')';
		} elseif (cacti_sizeof($entries[$kind]) || ($kind == 'include' && !cacti_sizeof($entries['exclude']))) {
			// addresses were given, but none of them is valid
			$where      = ['1 = 0'];
			$sql_params = $params;

			break;
		}
	}

	return $sql_where . ($sql_where != '' ? ' AND ':'WHERE ') . implode(' AND ', $where);
}

/**
 * get_date_filter - given the dates and the range type
 * return a well formed sql_range value and it's params.
 *
 * @param mixed $sql_range
 * @param mixed $sql_range_params
 * @param mixed $start
 * @param mixed $end
 * @param int $range_type
 *
 * @return mixed
 */
function get_date_filter($sql_range, &$sql_range_params, $start, $end, int $range_type = 1) {
	$sql_range = trim($sql_range);

	$date1 = date('Y-m-d H:i:s', $start);
	$date2 = date('Y-m-d H:i:s', $end);

	switch($range_type) {
		case 1: // Any part in specified time span
			// Bind the window start first: the run statistics read the stored
			// map_range_params as (start, end) for every range type.
			$sql_range = '(`end_time` >= ? AND `start_time` <= ?)';

			$sql_range_params[] = $date1;
			$sql_range_params[] = $date2;

			break;
		case 2: // End Time in Specified Time Span
			$sql_range = '(`end_time` BETWEEN ? AND ?)';

			$sql_range_params[] = $date1;
			$sql_range_params[] = $date2;

			break;
		case 3: // Start Time in Specified Time Span
			$sql_range = '(`start_time` BETWEEN ? AND ?)';

			$sql_range_params[] = $date1;
			$sql_range_params[] = $date2;

			break;
		case 4: // Entirety in Specitifed Time Span
			$sql_range = '(`start_time` BETWEEN ? AND ? AND `end_time` BETWEEN ? AND ?)';

			$sql_range_params[] = $date1;
			$sql_range_params[] = $date2;
			$sql_range_params[] = $date1;
			$sql_range_params[] = $date2;

			break;
		default:
			break;
	}

	return $sql_range;
}

/**
 * get_tables_for_query - This function creates an array
 * of tables for a query and returns them to the caller.
 * This list of tables depends on the start and end times
 * if the end time is null, it means current time.
 * The table names will be constructed by looking first
 * at the partitioning scheme selected and then constructing
 * the table names.  The tables are constructed through
 * a suffix that includes the YYYYDDDHH or for example:
 * For hourly partitioning we use:
 * plugin_flowview_raw_202416412
 * |   |  |
 * Yr  DoY Hr
 * For daily partitioning we use:
 * plugin_flowview_raw_2024164
 * |   |
 * Yr  DoY
 *
 * @param mixed $start
 * @param mixed $end
 *
 * @return mixed
 */
function get_tables_for_query($start, $end = null) {
	global $config, $graph_timespans;

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

	$inc_tables = [];
	$end        = $end ?? time();

	$tables = flowview_db_fetch_assoc('SELECT TABLE_NAME AS `table`
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME LIKE "plugin_flowview_raw_%"');

	if (cacti_sizeof($tables)) {
		/* a materialization worker scans only the partitions of its batch */
		$allowed = $GLOBALS['flowview_partition_allowlist'] ?? null;
		$cold    = array_flip(flowview_get_cold_partitions(array_column($tables, 'table')));

		foreach($tables as $t) {
			if (is_array($allowed) && !isset($allowed[$t['table']])) {
				continue;
			}

			// Old daily and hourly tables may coexist. Their upper bound is exclusive,
			// while the query includes rows exactly at its end.
			$first = flowview_table_name_to_time($t['table'], 'start_time');

			if ($first !== false && $first <= $end && flowview_table_name_to_time($t['table'], 'end_time') > $start) {
				$inc_tables[$t['table']]['table_name'] = $t['table'];

				$details = flowview_partition_bounds($t['table'], isset($cold[$t['table']]));

				$inc_tables[$t['table']]['table_partition'] = $details['table_partition'];
				$inc_tables[$t['table']]['min_date']        = $details['min_date'];
				$inc_tables[$t['table']]['max_date']        = $details['max_date'];
				$inc_tables[$t['table']]['fresh']           = $details['fresh'];
			}
		}
	}

	return $inc_tables;
}

/**
 * flowview_partition_bounds - The time of the earliest and the latest flow in
 * a raw partition.  A partition still receiving flows is read every time, as
 * its bounds keep moving.  A cold one is kept by the process for
 * FLOWVIEW_PARTITION_BOUNDS_TTL seconds, so planning many filters, or a long
 * running script, does not read them all again.  A report closes the session
 * before it gets here, so they are not kept in the session.
 *
 * Kept bounds are returned with fresh false, as a flow that arrived since may
 * have moved them; they are read again before they are relied on to scan a
 * whole partition.
 *
 * @param string $table   The raw partition table
 * @param bool   $cold    Whether the partition is cold
 * @param bool   $refresh Read them from the partition even when kept
 *
 * @return array min_date, max_date, table_partition and fresh
 */
function flowview_partition_bounds(string $table, bool $cold, bool $refresh = false): array {
	$kept = $GLOBALS['flowview_partition_bounds'][$table] ?? null;

	if (!$refresh && $cold && is_array($kept) && time() - (int) $kept['time'] < FLOWVIEW_PARTITION_BOUNDS_TTL) {
		return array_merge($kept['bounds'], ['fresh' => false]);
	}

	$details = flowview_db_fetch_row("SELECT MIN(start_time) AS min_date, MAX(end_time) AS max_date, '' AS table_partition FROM $table");

	if (!cacti_sizeof($details)) {
		cacti_log("WARNING: No Details for $table returned");

		return ['min_date' => '', 'max_date' => '', 'table_partition' => '', 'fresh' => true];
	}

	if ($cold) {
		$GLOBALS['flowview_partition_bounds'][$table] = ['bounds' => $details, 'time' => time()];
	} else {
		unset($GLOBALS['flowview_partition_bounds'][$table]);
	}

	return array_merge($details, ['fresh' => true]);
}

/**
 * flowview_nat_columns_supported - checks (and caches) whether a raw
 * partition table has been upgraded with the post-NAT columns
 * (issue#110).  Older, not-yet-upgraded partitions won't have them.
 *
 * @param mixed $table
 *
 * @return mixed
 */
function flowview_nat_columns_supported($table) {
	// Deliberately a function-local static, NOT $_SESSION or any other
	// store that would outlive this request/CLI invocation. Each new
	// request/script starts with an empty cache, so it always re-checks
	// the real schema and can never go stale after
	// cli/upgrade_nat_columns.php upgrades a partition -- there is
	// nothing to explicitly invalidate.
	static $cache = [];

	if (!isset($cache[$table])) {
		$cache[$table] = flowview_db_column_exists($table, 'post_nat_src_addr', false);
	}

	return $cache[$table];
}

/**
 * flowview_app_column_supported - checks (and caches for this request)
 * whether a raw partition table has the app_id column.  Partitions created
 * before application support have it only once cli/applications.php
 * --add-column has been run against them.
 *
 * @param mixed $table
 *
 * @return bool
 */
function flowview_app_column_supported($table): bool {
	static $cache = [];

	if (!isset($cache[$table])) {
		$cache[$table] = (bool) flowview_db_column_exists($table, 'app_id', false);
	}

	return $cache[$table];
}

/**
 * flowview_app_safe_sql - make a per-table SQL fragment safe to run against a
 * raw partition that has no app_id column, by reading its flows as having no
 * application (0).  Called from flowview_nat_safe_sql(), so every place that
 * already guards the NAT columns guards the application as well.
 *
 * @param mixed $sql
 * @param mixed $table
 *
 * @return mixed
 */
function flowview_app_safe_sql($sql, $table) {
	if ($sql == '' || stripos($sql, 'app_id') === false || flowview_app_column_supported($table)) {
		return $sql;
	}

	// an alias keeps its name, so the column is still called app_id
	return preg_replace_callback('/(\bAS\s+)?`?\bapp_id\b`?/i', function ($matches) {
		return $matches[1] !== null ? $matches[0] : 'CAST(0 AS UNSIGNED)';
	}, $sql, -1, $count, PREG_UNMATCHED_AS_NULL);
}

/**
 * flowview_nat_safe_sql - given a fragment of a per-table SQL query, make
 * it safe to run against a raw partition table that pre-dates the NAT
 * columns (issue#110) by substituting NULL for any NAT column reference.
 * This lets old and upgraded partitions be UNION'd together without the
 * query erroring on "Unknown column" for the older tables.
 *
 * @param mixed $sql
 * @param mixed $table
 *
 * @return mixed
 */
function flowview_nat_safe_sql($sql, $table) {
	static $nat_columns = [
		'post_nat_src_addr', 'post_nat_src_domain', 'post_nat_src_rdomain', 'post_nat_src_port',
		'post_nat_dst_addr', 'post_nat_dst_domain', 'post_nat_dst_rdomain', 'post_nat_dst_port'
	];

	$sql = flowview_app_safe_sql($sql, $table);

	// Cheap string check first so ordinary fragments with no NAT reference
	// never trigger a per-table schema lookup.
	if ($sql == '' || stripos($sql, 'post_nat') === false) {
		return $sql;
	}

	if (flowview_nat_columns_supported($table)) {
		return $sql;
	}

	foreach ($nat_columns as $column) {
		/* consume a surrounding pair of backticks along with the identifier
		   so a quoted reference (e.g. `post_nat_src_addr`) becomes the
		   unquoted literal NULL, not the still-quoted identifier `NULL` */
		$sql = preg_replace('/`?\b' . preg_quote($column, '/') . '\b`?/i', 'NULL', $sql);
	}

	return $sql;
}

/**
 * flowview_apply_nat_toggle - given the innermost (per-table) SELECT list
 * or GROUP BY fragment of a report query, swap the src/dst address, port,
 * and DNS columns for their post-NAT equivalents (issue#110) when the
 * 'Use NAT Data' filter option is enabled.
 * When $alias_back is true (SELECT list use), each swapped column is
 * aliased back to its original name (e.g. 'post_nat_src_addr AS
 * src_addr'), so the outer query, its own GROUP BY/ORDER BY, and the
 * report table renderer keep working completely unmodified -- they just
 * end up reading NAT data under the usual 'src_addr'/'dst_addr'/etc.
 * names. GROUP BY fragments have no output name to preserve, so
 * $alias_back should be false there.
 * name), false for a GROUP BY fragment (plain swap)
 *
 * @param mixed $sql
 * @param mixed $use_nat
 * @param mixed $alias_back
 *
 * @return mixed
 */
function flowview_apply_nat_toggle($sql, $use_nat, $alias_back) {
	static $columns = [
		'src_addr', 'src_domain', 'src_rdomain', 'src_port',
		'dst_addr', 'dst_domain', 'dst_rdomain', 'dst_port'
	];

	if (!$use_nat || $sql == '') {
		return $sql;
	}

	/* Match every target column in a single combined pass instead of
	   looping the substitution once per column. Looping over the columns
	   let an earlier column's freshly inserted 'post_nat_x AS y' text get
	   re-matched (and re-aliased) by a later column's own pass whenever a
	   column name doubled as another column's alias (e.g. the reverse-
	   direction report's 'dst_addr AS src_addr'), producing invalid
	   double-AS SQL such as 'post_nat_dst_addr AS post_nat_src_addr AS
	   src_addr'. A single pass only ever considers the original text, so
	   each reference is rewritten exactly once. */
	static $pattern = null;

	if ($pattern === null) {
		$pattern = '/\b(' . implode('|', array_map(function ($c) {
			return preg_quote($c, '/');
		}, $columns)) . ')\b(\s+AS\s+(\w+))?/i';
	}

	return preg_replace_callback(
		$pattern,
		function ($matches) use ($alias_back) {
			$column = strtolower($matches[1]);
			$alias  = (isset($matches[3]) && $matches[3] !== '') ? $matches[3] : $column;

			return $alias_back ? ('post_nat_' . $column . ' AS ' . $alias) : ('post_nat_' . $column);
		},
		$sql
	);
}

/**
 * flowview_get_chartdata() - This function returns chart
 * data from the session.
 *
 * @return void
 */
function flowview_get_chartdata(): void {
	$query_id = get_filter_request_var('query');
	$type     = get_nfilter_request_var('type');
	$domains  = get_nfilter_request_var('domains');
	$report   = get_nfilter_request_var('report');
	$start    = strtotime(get_nfilter_request_var('date1'));
	$end      = strtotime(get_nfilter_request_var('date2'));

	/* the report is not sent for a Filter that has one, as it is part of the Filter */
	if ($query_id > 0) {
		$filter_report = flowview_filter_report_key(flowview_db_fetch_row_prepared('SELECT statistics, printed
			FROM plugin_flowview_queries
			WHERE id = ?',
			[$query_id]) ?: []);

		if ($filter_report != '') {
			$report = $filter_report;
		}
	}

	if (!empty($report) && substr($report, 0, 1) == 's') {
		$report = trim($report, 'sp');

		$output = run_flow_query(true, $query_id, $start, $end);

		if ($output !== false && cacti_sizeof($output['data']) && $report > 0 && $report < 99) {
			$columns  = array_keys($output['data'][0]);
			$category = get_category_columns($report, $domains);

			$chartData = [];

			foreach($output['data'] as $index => $row) {
				$catstring = '';

				foreach($category as $c) {
					if ($domains != 'false' && strpos($c, 'domain') !== false) {
						$p = [];

						if (isset($row[$c])) {
							if ($row[$c] != '') {
								$p = explode('.', $row[$c]);
							} else {
								$p[] = __('unresolved', 'flowview');
							}
						} elseif (($c == 'src_domain' || $c == 'dst_domain') && isset($row['domain'])) {
							if ($row['domain'] != '') {
								$p = explode('.', $row['domain']);
							} else {
								$p[] = __('unresolved', 'flowview');
							}
						} elseif (($c == 'src_domain' || $c == 'dst_domain') && isset($row['rdomain'])) {
							if ($row['rdomain'] != '') {
								$p = explode('.', $row['rdomain']);
							} else {
								$p[] = __('unresolved', 'flowview');
							}
						} else {
							$p[] = __('unresolved', 'flowview');
						}

						if (cacti_sizeof($p)) {
							$p = array_reverse($p);

							if (isset($p[1])) {
								$string = $p[1] . '.' . $p[0];
							} else {
								$string = $p[0];
							}

							$catstring .= ($catstring != '' ? ' / ':'') . $string;
						} else {
							cacti_log("ERROR: Unable to process domain column:$c information for report:$report, type:$type.  Please open a ticket on GitHub", false, 'FLOWVIEW');
						}
					} else {
						if (isset($row[$c]) && $c == 'app_id') {
							$catstring .= ($catstring != '' ? ' / ':'') . flowview_app_name($row[$c]);
						} elseif (isset($row[$c])) {
							$catstring .= ($catstring != '' ? ' / ':'') . flowview_if_chart_label($row, $c);
						} else {
							cacti_log("ERROR: Unable to process column:$c information for report:$report, type:$type.  Please open a ticket on GitHub", false, 'FLOWVIEW');
						}
					}
				}

				if ($catstring == '') {
					$catstring = __('unresolved', 'flowview');
				}

				$chartData[] = [
					'name'  => $catstring,
					'value' => $row[$type],
					'index' => $index
				];
			}

			$outputData = [
				$chartData,
			];

			print json_encode($chartData, JSON_NUMERIC_CHECK);
			flowview_exit();
		}
	}

	print json_encode([]);
	flowview_exit();
}

/**
 * get_category_columns - This function helps construct the
 * columns required for a query
 *
 * @param mixed $statistics
 * @param mixed $domain
 *
 * @return mixed
 */
function get_category_columns($statistics, $domain) {
	$category = [];

	if ($statistics > 0) {
		switch($statistics) {
			case 99:
				break;
			case 2:
				$category = ['src_rdomain'];
				break;
			case 3:
				$category = ['dst_rdomain'];
				break;
			case 4:
				$category = ['src_rdomain', 'dst_rdomain'];
				break;
			case 5:
				$category = ['dst_port'];
				break;
			case 6:
				$category = ['src_port'];
				break;
			case 7:
				$category = ['src_port', 'dst_port'];
				break;
			case 8:
				if ($domain == 'false') {
					$category = ['dst_addr'];
				} else {
					$category = ['dst_domain'];
				}
				break;
			case 9:
				if ($domain == 'false') {
					$category = ['src_addr'];
				} else {
					$category = ['src_domain'];
				}
				break;
			case 10:
				if ($domain == 'false') {
					$category = ['src_addr', 'dst_addr'];
				} else {
					$category = ['src_domain', 'dst_domain'];
				}
				break;
			case 11:
				if ($domain == 'false') {
					$category = ['src_addr'];
				} else {
					$category = ['src_rdomain'];
				}
				break;
			case 12:
				$category = ['protocol'];
				break;
			case 17:
				$category = ['src_if'];
				break;
			case 18:
				$category = ['dst_if'];
				break;
			case 23:
				$category = ['src_if', 'dst_if'];
				break;
			case 19:
				$category = ['src_as'];
				break;
			case 20:
				$category = ['dst_as'];
				break;
			case 21:
				$category = ['src_as', 'dst_as'];
				break;
			case 22:
				$category = ['tos'];
				break;
			case 24:
				$category = ['src_prefix'];
				break;
			case 25:
				$category = ['dst_prefix'];
				break;
			case 26:
				$category = ['src_prefix', 'dst_prefix'];
				break;
			case 27:
				$category = ['app_id'];
				break;
		}
	}

	return $category;
}

/**
 * run_flow_query - This function will take the combination of
 * request variables and data stored in the table
 * plugin_flowview_query to gather data for calling function.
 * The current instantiation of the function includes a session
 * cache that was used previously to speed up the gathering
 * of data for the various rendering functions such as bar
 * charts. This legacy functionality is commented out for now
 * as it generates a rather large session file over time.
 * cache.  If true, the cache can be used.
 * filter table
 * an error.
 *
 * When $plan_only is true nothing is run.  The md5sum_tables of each map
 * query the parallel query would cache against, which is how the cached
 * shards of the query are found, are put in $plan, and true is returned.
 * They are not returned, so what this returns is only ever the report.
 * $force_nat then decides the NAT mode instead of the request variables.
 * Use flowview_plan_filter() rather than calling this for a plan.
 *
 * @param mixed      $session
 * @param mixed      $query_id
 * @param mixed      $start
 * @param mixed      $end
 * @param bool       $plan_only
 * @param bool|null  $force_nat
 * @param array|null $plan            Set to the cache keys when $plan_only is true
 * @param bool       $plan_invalid_ip Plan a Filter with invalid addresses as its report runs, without them
 *
 * @return mixed
 */
function run_flow_query($session, $query_id, $start, $end, bool $plan_only = false, ?bool $force_nat = null, ?array &$plan = null, bool $plan_invalid_ip = false) {
	global $stat_columns_array, $print_columns_array;

	global $config, $graph_timespans;

	if (empty($query_id)) {
		return false;
	}

	$time = time();

	$sql_where        = '';
	$sql_params       = [];
	$sql_range        = '';
	$sql_range_params = [];

	$key  = get_flowview_session_key($query_id, $start, $end);
	if ($session && isset($_SESSION['sess_flowdata'][$key])) {
		return $_SESSION['sess_flowdata'][$key]['data'];
	}

	/* close session to allow offpage navigation */
	if (!$plan_only) {
		cacti_session_close();
	}

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

	$data = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_queries
		WHERE id = ?',
		[$query_id]);

	if (!cacti_sizeof($data)) {
		return false;
	}

	// All planning callers skip invalid saved Filters without interactive messages.
	if ($plan_only && !$plan_invalid_ip && flowview_filter_ip_errors($data)) {
		$plan = [];

		return false;
	}

	$title = flowview_db_fetch_cell_prepared('SELECT name
		FROM plugin_flowview_queries
		WHERE id = ?',
		[$query_id]);

	/*-------------------------------------------------------------*/
	/* Overrides - These variables can be overridden by the user   */
	/* in the user interface.                                      */
	/*-------------------------------------------------------------*/

	/* date range override */
	if (isset_request_var('includeif') && get_request_var('includeif') > 0) {
		$sql_range = get_date_filter($sql_range, $sql_range_params, $start, $end, get_request_var('includeif'));
	} elseif (isset($data['includeif']) && $data['includeif'] > 0) {
		$sql_range = get_date_filter($sql_range, $sql_range_params, $start, $end, $data['includeif']);
	} else {
		$sql_range = get_date_filter($sql_range, $sql_range_params, $start, $end);
	}

	[$sql_limit, $sql_having] = flowview_query_limits($data);

	/* the Listener is part of the Filter and what is materialized, so it is taken from the saved Filter, not the page */
	if (isset($data['device_id']) && $data['device_id'] > 0) {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['device_id'], 'listener_id');
	}

	/* the Stream is part of the Filter too, so it is also taken from the saved Filter */
	if (isset($data['ex_addr']) && $data['ex_addr'] != '-1' && $data['ex_addr'] != '' && $data['ex_addr'] != '0') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . 'ex_addr = ?';
		$sql_params[] = $data['ex_addr'];
	}

	/* report override, unless the filter has a report, as it is part of what is cached */
	$report = '';

	if (isset_request_var('report')) {
		if (flowview_filter_report_key($data) == '') {
			$report  = get_nfilter_request_var('report');
			$nreport = trim(get_nfilter_request_var('report'), 'sp');
			if (strpos($report, 's') !== false && is_numeric($nreport)) {
				$data['statistics'] = $nreport;
				$data['printed']    = 0;
			} elseif (strpos($report, 'p') !== false && is_numeric($nreport)) {
				$data['printed']    = $nreport;
				$data['statistics'] = 0;
			}
		}
	} elseif (!cacti_sizeof($data)) {
		return false;
	}

	/* sort field override */
	if (isset_request_var('sortfield')) {
		$data['sortfield'] = get_request_var('sortfield');
	}

	/*-------------------------------------------------------------*/
	/* Non-Overrides - These variables can not be overridden       */
	/* in the user interface.                                      */
	/*-------------------------------------------------------------*/

	/* template id filter */
	if (isset($data['template_id']) && $data['template_id'] >= 0) {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['template_id'], 'template_id');
	}

	/* source ip filter */
	if (isset($data['sourceip']) && $data['sourceip'] != '') {
		$sql_where = get_ip_filter($sql_where, $sql_params, $data['sourceip'], 'src_addr', $plan_only);
	}

	/* source interface filter */
	if (isset($data['sourceinterface']) && $data['sourceinterface'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['sourceinterface'], 'src_if');
	}

	/* source port filter */
	if (isset($data['sourceport']) && $data['sourceport'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['sourceport'], 'src_port');
	}

	/* source as filter */
	if (isset($data['sourceas']) && $data['sourceas'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['sourceas'], 'src_as');
	}

	/* destination ip filter */
	if (isset($data['destip']) && $data['destip'] != '') {
		$sql_where = get_ip_filter($sql_where, $sql_params, $data['destip'], 'dst_addr', $plan_only);
	}

	/* destination interface filter */
	if (isset($data['destinterface']) && $data['destinterface'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['destinterface'], 'dst_if');
	}

	/* destination port filter */
	if (isset($data['destport']) && $data['destport'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['destport'], 'dst_port');
	}

	/* destination as filter */
	if (isset($data['destas']) && $data['destas'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['destas'], 'dst_as');
	}

	/* post-nat source ip filter */
	if (isset($data['postnatsourceip']) && $data['postnatsourceip'] != '') {
		$sql_where = get_ip_filter($sql_where, $sql_params, $data['postnatsourceip'], 'post_nat_src_addr', $plan_only);
	}

	/* post-nat source port filter */
	if (isset($data['postnatsourceport']) && $data['postnatsourceport'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['postnatsourceport'], 'post_nat_src_port');
	}

	/* post-nat destination ip filter */
	if (isset($data['postnatdestip']) && $data['postnatdestip'] != '') {
		$sql_where = get_ip_filter($sql_where, $sql_params, $data['postnatdestip'], 'post_nat_dst_addr', $plan_only);
	}

	/* post-nat destination port filter */
	if (isset($data['postnatdestport']) && $data['postnatdestport'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['postnatdestport'], 'post_nat_dst_port');
	}

	/* application filter, by id or by name, which may use * as a wildcard */
	if (isset($data['applications']) && is_string($data['applications']) && trim($data['applications']) != '') {
		$app_ids   = flowview_app_filter_ids($data['applications']);
		$sql_where = get_numeric_filter($sql_where, $sql_params, cacti_sizeof($app_ids) ? $app_ids : 'none', 'app_id');
	}

	/* protocols filter */
	if (isset($data['protocols']) && $data['protocols'] != '' && $data['protocols'] != '0') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['protocols'], 'protocol');
	}

	/* tcp flags filter */
	if (isset($data['tcpflags']) && $data['tcpflags'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['tcpflags'], 'flags');
	}

	/* tos filter */
	if (isset($data['tosfields']) && $data['tosfields'] != '') {
		$sql_where = get_numeric_filter($sql_where, $sql_params, $data['tosfields'], 'tos');
	}

	/*-------------------------------------------------------------*/
	/* Query construction phase.  For each report, construct the   */
	/* inner query (map phase) and the outer query (reduce phase)  */
	/* the will pull the results from the database, either in      */
	/* parallel (the new default), or as a single union query      */
	/*-------------------------------------------------------------*/

	$sql       = '';
	$sql_outer = '';
	$sql_inner = '';

	$sql_inner1         = '';
	$sql_inner2         = '';
	$sql_groupby        = '';
	$sql_inner_groupby  = '';
	$sql_inner_groupby1 = '';
	$sql_inner_groupby2 = '';
	$sql_order          = '';

	if (cacti_sizeof($data)) {
		if ($data['statistics'] > 0) {
			$request_type = 'statistics';

			if ($data['statistics'] == 99) {
				$data['sortfield'] = '-1';
			} elseif (!isset($stat_columns_array[$data['statistics']][$data['sortfield']])) {
				$data['sortfield'] = 'bytes';
			}

			switch($data['statistics']) {
				case 99:
					$sql_array = array(
						array('name' => 'p0To32',       'min' => 0,    'max' => 32,   'title' => __('%d - %d Bytes', 0, 32, 'flowview')),
						array('name' => 'p32To64',      'min' => 32,   'max' => 64,   'title' => __('%d - %d Bytes', 32, 64, 'flowview')),
						array('name' => 'p64To96',      'min' => 64,   'max' => 96,   'title' => __('%d - %d Bytes', 64, 96, 'flowview')),
						array('name' => 'p96To128',     'min' => 96,   'max' => 128,  'title' => __('%d - %d Bytes', 96, 128, 'flowview')),
						array('name' => 'p128To160',    'min' => 128,  'max' => 160,  'title' => __('%d - %d Bytes', 128, 160, 'flowview')),
						array('name' => 'p160To192',    'min' => 160,  'max' => 192,  'title' => __('%d - %d Bytes', 160, 192, 'flowview')),
						array('name' => 'p192To224',    'min' => 192,  'max' => 224,  'title' => __('%d - %d Bytes', 192, 224, 'flowview')),
						array('name' => 'p224To256',    'min' => 224,  'max' => 256,  'title' => __('%d - %d Bytes', 224, 256, 'flowview')),
						array('name' => 'p256To288',    'min' => 256,  'max' => 288,  'title' => __('%d - %d Bytes', 256, 288, 'flowview')),
						array('name' => 'p288To320',    'min' => 288,  'max' => 320,  'title' => __('%d - %d Bytes', 288, 320, 'flowview')),
						array('name' => 'p320To352',    'min' => 320,  'max' => 352,  'title' => __('%d - %d Bytes', 320, 352, 'flowview')),
						array('name' => 'p352To384',    'min' => 352,  'max' => 384,  'title' => __('%d - %d Bytes', 352, 384, 'flowview')),
						array('name' => 'p384To416',    'min' => 384,  'max' => 416,  'title' => __('%d - %d Bytes', 384, 416, 'flowview')),
						array('name' => 'p416To448',    'min' => 416,  'max' => 448,  'title' => __('%d - %d Bytes', 416, 448, 'flowview')),
						array('name' => 'p448To480',    'min' => 448,  'max' => 480,  'title' => __('%d - %d Bytes', 448, 480, 'flowview')),
						array('name' => 'p480To512',    'min' => 480,  'max' => 512,  'title' => __('%d - %d Bytes', 480, 512, 'flowview')),
						array('name' => 'p512To544',    'min' => 512,  'max' => 544,  'title' => __('%d - %d Bytes', 512, 544, 'flowview')),
						array('name' => 'p544To576',    'min' => 544,  'max' => 576,  'title' => __('%d - %d Bytes', 544, 576, 'flowview')),
						array('name' => 'p576To1024',   'min' => 576,  'max' => 1024, 'title' => __('%d - %d Bytes', 576, 1024, 'flowview')),
						array('name' => 'p1024To1536',  'min' => 1024, 'max' => 1536, 'title' => __('%d - %d Bytes', 1024, 1536, 'flowview')),
						array('name' => 'p1536To2048',  'min' => 1536, 'max' => 2048, 'title' => __('%d - %d Bytes', 1536, 2048, 'flowview')),
						array('name' => 'p2048To2560',  'min' => 2048, 'max' => 2560, 'title' => __('%d - %d Bytes', 2048, 2560, 'flowview')),
						array('name' => 'p2560To3072',  'min' => 2560, 'max' => 3072, 'title' => __('%d - %d Bytes', 2560, 3072, 'flowview')),
						array('name' => 'p3072To3568',  'min' => 3072, 'max' => 3568, 'title' => __('%d - %d Bytes', 3072, 3568, 'flowview')),
						array('name' => 'p3568To4096',  'min' => 3568, 'max' => 4096, 'title' => __('%d - %d Bytes', 3568, 4096, 'flowview')),
						array('name' => 'p4096To4608',  'min' => 4096, 'max' => 4608, 'title' => __('%d - %d Bytes', 4096, 4608, 'flowview')),
						array('name' => 'p4608ToInfin', 'min' => 4608, 'max' => -1,   'title' => __esc('> %d Bytes', 4608, 'flowview'))
					);

					$sql_outer = $sql_inner = '';

					foreach($sql_array as $el) {
						/* each bucket holds its upper bound but not its lower one, so a boundary is counted once; a max of -1 is open ended */
						if ($el['min'] == 0) {
							$range = 'bytes_ppacket BETWEEN 0 AND ' . $el['max'];
						} elseif ($el['max'] < 0) {
							$range = 'bytes_ppacket > ' . $el['min'];
						} else {
							$range = 'bytes_ppacket > ' . $el['min'] . ' AND bytes_ppacket <= ' . $el['max'];
						}

						$sql_outer .= ($sql_outer != '' ? ', ':'SELECT ') . 'SUM(' . $el['name'] . ') AS ' . $el['name'];
						$sql_inner .= ($sql_inner != '' ? ', ':'SELECT ') .
							'SUM(CASE WHEN ' . $range . ' THEN bytes_ppacket ELSE 0 END) AS ' . $el['name'];
					}

					$sql_groupby       = '';
					// an empty partition would give a row of NULL sums, which the NOT NULL map table refuses
					$sql_inner_groupby = 'HAVING COUNT(*) > 0';
					$sql_order         = '';

					break;
				case 2:
					$sql_outer = 'SELECT src_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_rdomain';
					$sql_inner_groupby = 'GROUP BY src_rdomain';

					break;
				case 3:
					$sql_outer = 'SELECT dst_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT dst_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY dst_rdomain';
					$sql_inner_groupby = 'GROUP BY dst_rdomain';

					break;
				case 4:
					$sql_outer = 'SELECT src_rdomain, dst_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_rdomain, dst_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_rdomain, dst_rdomain';
					$sql_inner_groupby = 'GROUP BY src_rdomain, dst_rdomain';

					break;
				case 5:
					$sql_outer = 'SELECT dst_port, protocol,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT dst_port, protocol,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY dst_port, protocol';
					$sql_inner_groupby = 'GROUP BY dst_port, protocol';

					break;
				case 6:
					$sql_outer = 'SELECT src_port, protocol,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_port, protocol,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_port, protocol';
					$sql_inner_groupby = 'GROUP BY src_port, protocol';

					break;
				case 7:
					$sql_outer = 'SELECT src_port, dst_port, protocol,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_port, dst_port, protocol,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_port, dst_port, protocol';
					$sql_inner_groupby = 'GROUP BY src_port, dst_port, protocol';

					break;
				case 8:
					$sql_outer = 'SELECT INET6_NTOA(dst_addr) AS dst_addr, dst_domain, dst_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT dst_addr, dst_domain, dst_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY INET6_NTOA(dst_addr)';
					$sql_inner_groupby = 'GROUP BY dst_addr';

					break;
				case 9:
					$sql_outer = 'SELECT INET6_NTOA(src_addr) AS src_addr, src_domain, src_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_addr, src_domain, src_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY INET6_NTOA(src_addr)';
					$sql_inner_groupby = 'GROUP BY src_addr';

					break;
				case 10:
					$sql_outer = 'SELECT INET6_NTOA(src_addr) AS src_addr, INET6_NTOA(dst_addr) AS dst_addr,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_inner = 'SELECT src_addr, dst_addr,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_groupby       = 'GROUP BY INET6_NTOA(src_addr), INET6_NTOA(dst_addr)';
					$sql_inner_groupby = 'GROUP BY src_addr, dst_addr';

					break;
				case 11:
					$sql_outer  = 'SELECT INET6_NTOA(src_addr) AS src_addr, src_domain, src_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner1 = 'SELECT src_addr, src_domain AS src_domain, src_rdomain AS src_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner2 = 'SELECT dst_addr AS src_addr, dst_domain AS src_domain, dst_rdomain AS src_rdomain,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby        = 'GROUP BY INET6_NTOA(src_addr)';
					$sql_inner_groupby1 = 'GROUP BY src_addr';
					$sql_inner_groupby2 = 'GROUP BY dst_addr';

					break;
				case 12:
					$sql_outer = 'SELECT protocol,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT protocol,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY protocol';
					$sql_inner_groupby = 'GROUP BY protocol';

					break;
				case 17:
					$sql_outer = 'SELECT src_if,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_if,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_if';
					$sql_inner_groupby = 'GROUP BY src_if';

					break;
				case 18:
					$sql_outer = 'SELECT dst_if,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT dst_if,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY dst_if';
					$sql_inner_groupby = 'GROUP BY dst_if';

					break;
				case 23:
					$sql_outer = 'SELECT src_if, dst_if,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_if, dst_if,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_if, dst_if';
					$sql_inner_groupby = 'GROUP BY src_if, dst_if';

					break;
				case 19:
					$sql_outer = 'SELECT src_as,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_as,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_as';
					$sql_inner_groupby = 'GROUP BY src_as';

					break;
				case 20:
					$sql_outer = 'SELECT dst_as,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT dst_as,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY dst_as';
					$sql_inner_groupby = 'GROUP BY dst_as';

					break;
				case 21:
					$sql_outer = 'SELECT src_as, dst_as,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_as, dst_as,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_as, dst_as';
					$sql_inner_groupby = 'GROUP BY src_as, dst_as';

					break;
				case 22:
					$sql_outer = 'SELECT tos,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT tos,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY tos';
					$sql_inner_groupby = 'GROUP BY tos';

					break;
				case 24:
					$sql_outer = 'SELECT src_prefix,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_prefix,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_prefix';
					$sql_inner_groupby = 'GROUP BY src_prefix';

					break;
				case 25:
					$sql_outer = 'SELECT dst_prefix,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT dst_prefix,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY dst_prefix';
					$sql_inner_groupby = 'GROUP BY dst_prefix';

					break;
				case 26:
					$sql_outer = 'SELECT src_prefix, dst_prefix,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_inner = 'SELECT src_prefix, dst_prefix,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY src_prefix, dst_prefix';
					$sql_inner_groupby = 'GROUP BY src_prefix, dst_prefix';

					break;
				case 27:
					$sql_outer = 'SELECT app_id,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					// aliased, so a partition without the column still yields app_id
					$sql_inner = 'SELECT app_id AS app_id,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets';

					$sql_groupby       = 'GROUP BY app_id';
					$sql_inner_groupby = 'GROUP BY app_id';

					break;
			}

			if ($data['statistics'] != 99) {
				if ($data['sortfield'] == 'src_addr' || $data['sortfield'] == 'dst_addr') {
					$sql_order = 'ORDER BY INET6_NTOA(' . $data['sortfield'] . ')';
				} elseif (in_array((int) $data['statistics'], [8, 9], true) && $data['sortfield'] === 'bytes') {
					// Break Destination IP (8) and Source IP (9) ties by the packed address, as FlowviewQuery does.
					$sql_order = 'ORDER BY bytes DESC, MIN(' . ($data['statistics'] == 9 ? 'src_addr' : 'dst_addr') . ')';
				} else {
					$sql_order = 'ORDER BY ' . $data['sortfield'] .
						(preg_match('/^(bytes|packets|flows)$/i', $data['sortfield']) ? ' DESC':' ASC');
				}
			}
		} elseif ($data['printed'] > 0) {
			$request_type = 'printed';

			/**
			 * For printed reports, we have to be careful as they return several million rows.  So, to
			 * to work around this, we will only return the top X matching to reduce the load on the
			 * main database and to reduce the call time.  We will limit to the first 100 which accommodates
			 * the top and lower clip levels.
			 *
			 * Also, since the sort becomes relevant we have to change the table md5sum to include the sort
			 * direction.  So, as a result we will have to include that into the request so that the
			 * caching is enhanced to take into account that attribute.
			 *
			 * So, to do this, we set the $sql_limit and the $sql_order on the $stru_inner attributes
			 * that way we can include that in the table md5sum in order for caching to continue
			 * to work as expected without crashing the server.
			 */
			switch($data['printed']) {
				case '1':
					$sql_outer = 'SELECT src_if, INET6_NTOA(src_addr) AS src_addr, dst_if, INET6_NTOA(dst_addr) AS dst_addr,
						protocol, src_port, dst_port, tos, flags,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_inner = 'SELECT src_if, src_addr, dst_if, dst_addr,
						protocol, src_port, dst_port, tos, flags,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_groupby = 'GROUP BY src_if, INET6_NTOA(src_addr), dst_if,
						INET6_NTOA(dst_addr), protocol, src_port, dst_port, tos, flags';

					$sql_inner_groupby = 'GROUP BY src_if, src_addr, dst_if,
						dst_addr, protocol, src_port, dst_port, tos, flags';

					break;
				case '4':
					$sql_outer = 'SELECT INET6_NTOA(src_addr) AS src_addr, INET6_NTOA(dst_addr) AS dst_addr,
						protocol, src_as, dst_as,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_inner = 'SELECT src_addr, dst_addr,
						protocol, src_as, dst_as,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_groupby       = 'GROUP BY INET6_NTOA(src_addr), INET6_NTOA(dst_addr), protocol, src_as, dst_as';
					$sql_inner_groupby = 'GROUP BY src_addr, dst_addr, protocol, src_as, dst_as';

					break;
				case '5':
					$sql_outer = 'SELECT start_time, end_time,
						src_if, INET6_NTOA(src_addr) AS src_addr, src_port,
						dst_if, INET6_NTOA(dst_addr) AS dst_addr, dst_port,
						protocol, flags,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_inner = 'SELECT start_time, end_time,
						src_if, src_addr, src_port,
						dst_if, dst_addr, dst_port,
						protocol, flags,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_groupby = 'GROUP BY start_time, end_time,
						src_if, INET6_NTOA(src_addr), src_port,
						dst_if, INET6_NTOA(dst_addr), dst_port, protocol, flags';

					$sql_inner_groupby = 'GROUP BY start_time, end_time,
						src_if, src_addr, src_port,
						dst_if, dst_addr, dst_port, protocol, flags';

					break;
				case '6':
					$sql_outer = 'SELECT INET6_NTOA(src_addr) AS src_addr, INET6_NTOA(dst_addr) AS dst_addr,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_inner = 'SELECT src_addr, dst_addr,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_groupby       = 'GROUP BY INET6_NTOA(src_addr), INET6_NTOA(dst_addr)';
					$sql_inner_groupby = 'GROUP BY src_addr, dst_addr';

					break;
				case '7':
					$sql_outer = 'SELECT INET6_NTOA(src_addr) AS src_addr, src_port,
						protocol, INET6_NTOA(dst_addr) AS dst_addr, dst_port,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_inner = 'SELECT src_addr, src_port,
						protocol, dst_addr, dst_port,
						SUM(flows) AS flows, SUM(bytes) AS bytes, SUM(packets) AS packets, src_domain, dst_domain';

					$sql_groupby       = 'GROUP BY INET6_NTOA(src_addr), src_port, protocol, INET6_NTOA(dst_addr), dst_port';
					$sql_inner_groupby = 'GROUP BY src_addr, src_port, protocol, dst_addr, dst_port';

					break;
			}

			/* the sort field goes into the SQL, so only a column of the report is used */
			if (!isset($print_columns_array[$data['printed']][$data['sortfield']])) {
				$data['sortfield'] = 'bytes';
			}

			if ($data['sortfield'] == 'src_addr' || $data['sortfield'] == 'dst_addr') {
				$sql_order = 'ORDER BY INET6_NTOA(' . $data['sortfield'] . ')';
			} else {
				$sql_order = 'ORDER BY ' . $data['sortfield'] .
					(preg_match('/^(bytes|packets|flows)$/i', $data['sortfield']) ? ' DESC':' ASC');
			}
		} else {
			if (!$plan_only) {
				cacti_log(sprintf('WARNING: The Flowview Query %s [%s] does not include either a Statistical or Printed Report.', $data['name'], $data['id']), false, 'FLOWVIEW');
			}

			return false;
		}

		if ($sql_outer == '' || ($sql_inner == '' && $sql_inner1 == '')) {
			if ($plan_only) {
				return false;
			}

			if ($data['statistics'] > 0) {
				$message = __('The Statistical Report %s is not known.  Please open a bug on GitHub', $data['statistics'], 'flowview');
			} else {
				$message = __('The Printed Report %s is not known.  Please open a bug on GitHub', $data['printed'], 'flowview');
			}

			raise_message('bad_report', $message, MESSAGE_LEVEL_ERROR);

			cacti_log(sprintf('WARNING: The Flowview Query %s [%s] contains an invalid Statistical or Printed Report.', $data['name'], $data['id']), false, 'FLOWVIEW');

			return false;
		}

		/* use post-NAT data instead of the original src/dst values - issue#110 */
		if ($force_nat !== null) {
			$use_nat = $force_nat;
		} elseif (isset_request_var('usenat')) {
			$use_nat = (get_request_var('usenat') == 'true');
		} else {
			$use_nat = (isset($data['usenat']) && $data['usenat'] == 'on');
		}

		/* clean up sql formatting */
		if ($sql_inner != '') {
			$sql_outer          = str_replace(["\n", "\t"], [' ', ''], $sql_outer);
			$sql_inner          = str_replace(["\n", "\t"], [' ', ''], $sql_inner);

			$sql_groupby        = str_replace(["\n", "\t"], [' ', ''], $sql_groupby);
			$sql_inner_groupby  = str_replace(["\n", "\t"], [' ', ''], $sql_inner_groupby);

			/**
			 * Only the innermost (per-table) SELECT/GROUP BY need to change
			 * for the NAT toggle - it's aliased back to the original column
			 * name (e.g. 'post_nat_src_addr AS src_addr'), so everything
			 * downstream (the outer query, its GROUP BY/ORDER BY, and the
			 * report table renderer) keeps working unmodified against the
			 * usual 'src_addr'/'dst_addr'/etc. names, just backed by NAT
			 * data instead - issue#110.
			 */
			$sql_inner          = flowview_apply_nat_toggle($sql_inner, $use_nat, true);
			$sql_inner_groupby  = flowview_apply_nat_toggle($sql_inner_groupby, $use_nat, false);
		} else {
			$sql_outer          = str_replace(["\n", "\t"], [' ', ''], $sql_outer);
			$sql_inner1         = str_replace(["\n", "\t"], [' ', ''], $sql_inner1);
			$sql_inner2         = str_replace(["\n", "\t"], [' ', ''], $sql_inner2);

			$sql_groupby        = str_replace(["\n", "\t"], [' ', ''], $sql_groupby);
			$sql_inner_groupby1 = str_replace(["\n", "\t"], [' ', ''], $sql_inner_groupby1);
			$sql_inner_groupby2 = str_replace(["\n", "\t"], [' ', ''], $sql_inner_groupby2);

			$sql_inner1         = flowview_apply_nat_toggle($sql_inner1, $use_nat, true);
			$sql_inner2         = flowview_apply_nat_toggle($sql_inner2, $use_nat, true);
			$sql_inner_groupby1 = flowview_apply_nat_toggle($sql_inner_groupby1, $use_nat, false);
			$sql_inner_groupby2 = flowview_apply_nat_toggle($sql_inner_groupby2, $use_nat, false);
		}

		/**
		 * The map (inner) structures cache their shards by an md5 of the
		 * query without the time range, so they can be built before the
		 * tables are known.
		 */
		if ($sql_inner1 != '') {
			$stru_outer = [
				'sql_query'   => $sql_outer,
				'sql_where'   => '',
				'sql_groupby' => $sql_groupby,
				'sql_having'  => $sql_having,
				'sql_order'   => $sql_order,
				'sql_limit'   => $sql_limit,
				'sql_params'  => []
			];

			$stru_inners = [];

			foreach ([[$sql_inner1, $sql_inner_groupby1], [$sql_inner2, $sql_inner_groupby2]] as $inner) {
				$stru_inner = [
					'sql_query'        => $inner[0],
					'sql_where'        => $sql_where,
					'sql_range'        => $sql_range,
					'sql_groupby'      => $inner[1],
					'sql_having'       => '',
					'sql_order'        => '',
					'sql_limit'        => '',
					'sql_params'       => $sql_params,
					'sql_range_params' => $sql_range_params,
					'sql_start_time'   => $start,
					'sql_end_time'     => $end
				];

				/* only statistical reports have two map queries, so there is no printed limit or order here */
				$stru_inners[] = $stru_inner;
			}
		} else {
			$stru_inner = [
				'sql_query'        => $sql_inner,
				'sql_where'        => $sql_where,
				'sql_range'        => $sql_range,
				'sql_having'       => '',
				'sql_order'        => '',
				'sql_limit'        => '',
				'sql_groupby'      => $sql_inner_groupby,
				'sql_params'       => $sql_params,
				'sql_range_params' => $sql_range_params,
				'sql_start_time'   => $start,
				'sql_end_time'     => $end
			];

			if ($request_type == 'printed') {
				$stru_inner['sql_limit'] = 'LIMIT 100';
				$stru_inner['sql_order'] = $sql_order;
			}

			$stru_outer = [
				'sql_query'        => $sql_outer,
				'sql_where'        => '',
				'sql_having'       => $sql_having,
				'sql_groupby'      => $sql_groupby,
				'sql_order'        => $sql_order,
				'sql_limit'        => $sql_limit,
				'sql_params'       => []
			];

			$stru_inners = [$stru_inner];
		}

		if ($plan_only) {
			$plan = array_map('parallel_database_query_table_md5', $stru_inners);

			return true;
		}

		$span       = (int) $end - (int) $start;
		$tables     = get_tables_for_query($start, $end);
		$sql        = '';
		$all_params = [];
		$results    = [];
		$threads    = read_config_option('flowview_parallel_threads');
		$requests   = [];

		if (cacti_sizeof($tables)) {
			if (empty($threads) || $threads == 1) {
				foreach($tables as $table_name => $details) {
					// nothing is cached here, so the time range is always kept, and a flow arriving past it is left out
					$fsql_where  = $sql_where . ($sql_where != '' ? ' AND ':'WHERE ') . $sql_range;
					$fsql_params = array_merge($sql_params, $sql_range_params);

					if ($sql_inner1 != '') {
						$safe_fsql_where          = flowview_nat_safe_sql($fsql_where, $table_name);
						$safe_sql_inner1          = flowview_nat_safe_sql($sql_inner1, $table_name);
						$safe_sql_inner2          = flowview_nat_safe_sql($sql_inner2, $table_name);
						$safe_sql_inner_groupby1  = flowview_nat_safe_sql($sql_inner_groupby1, $table_name);
						$safe_sql_inner_groupby2  = flowview_nat_safe_sql($sql_inner_groupby2, $table_name);

						$sql .= ($sql != '' ? ' UNION ALL ':'') . "$safe_sql_inner1 FROM $table_name $safe_fsql_where $safe_sql_inner_groupby1";
						$all_params = array_merge($all_params, $fsql_params);

						$sql .= ($sql != '' ? ' UNION ALL ':'') . "$safe_sql_inner2 FROM $table_name $safe_fsql_where $safe_sql_inner_groupby2";
						$all_params = array_merge($all_params, $fsql_params);
					} else {
						$safe_fsql_where         = flowview_nat_safe_sql($fsql_where, $table_name);
						$safe_sql_inner          = flowview_nat_safe_sql($sql_inner, $table_name);
						$safe_sql_inner_groupby  = flowview_nat_safe_sql($sql_inner_groupby, $table_name);

						$sql .= ($sql != '' ? ' UNION ALL ':'') . "$safe_sql_inner FROM $table_name $safe_fsql_where $safe_sql_inner_groupby";
						$all_params = array_merge($all_params, $fsql_params);
					}
				}

				$sql = "$sql_outer FROM ($sql) AS rs $sql_groupby $sql_having $sql_order $sql_limit";

				$start   = microtime(true);
				$threads = 1;
				$shards  = cacti_sizeof($tables);

				if ($data['statistics'] == 99) {
					// the summary is one row; return it in a list, as the parallel query does
					$row     = flowview_db_fetch_row_prepared($sql, $all_params);
					$results = cacti_sizeof($row) ? [$row] : [];
				} else {
					$results = flowview_db_fetch_assoc_prepared($sql, $all_params);
				}

				$end = microtime(true);

				cacti_log(sprintf('PARALLEL STATS: Time:%0.3f Threads:%d Shards:%d', $end - $start, $threads, $shards), false, 'FLOWVIEW');
			} else {
				foreach ($stru_inners as $stru_inner) {
					$requests[] = parallel_database_query_request($tables, $stru_inner, $stru_outer);
				}

				$results = parallel_database_query_run($requests);
			}
		}

		$results = flowview_interfaces_decorate($results, $data, $span);

		$output         = $data;
		$output['data'] = $results;

		$i = 0;
		$table = '';
		if (cacti_sizeof($results)) {
			if ($data['statistics'] != 99) {
				flowview_geo_prefetch($results);

				$table .= '<table id="sorttable" class="cactiTable"><thead>';

				foreach($results as $r) {
					if ($i == 0) {
						$table .= '<tr class="tableHeader">';

						if (isset($r['start_time'])) {
							$table .= '<th class="left">' . __('Start Time', 'flowview') . '</th>';
						}

						if (isset($r['end_time'])) {
							$table .= '<th class="left">' . __('End Time', 'flowview') . '</th>';
						}

						if (isset($r['src_domain'])) {
							$table .= '<th class="left">' . __('Source DNS', 'flowview') . '</th>';
						}

						if (isset($r['src_rdomain'])) {
							$table .= '<th class="left">' . __('Source Root DNS', 'flowview') . '</th>';
						}

						if (isset($r['dst_domain'])) {
							$table .= '<th class="left">' . __('Dest DNS', 'flowview') . '</th>';
						}

						if (isset($r['dst_rdomain'])) {
							$table .= '<th class="left">' . __('Dest Root DNS', 'flowview') . '</th>';
						}

						if (isset($r['domain'])) {
							$table .= '<th class="left">' . __('DNS', 'flowview') . '</th>';
						}

						if (isset($r['rdomain'])) {
							$table .= '<th class="left">' . __('Root DNS', 'flowview') . '</th>';
						}

						if (isset($r['src_addr'])) {
							if ($data['statistics'] == 11) {
								$table .= '<th class="left">' . __('Source/Destination IP', 'flowview') . '</th>';
							} else {
								$table .= '<th class="left">' . __('Source IP', 'flowview') . '</th>';
							}
						}

						if (isset($r['dst_addr'])) {
							$table .= '<th class="left">' . __('Dest IP', 'flowview') . '</th>';
						}

						if (isset($r['src_port'])) {
							$table .= '<th class="left nowrap">' . __('Source Port', 'flowview') . '</th>';
						}

						if (isset($r['dst_port'])) {
							$table .= '<th class="left nowrap">' . __('Dest Port', 'flowview') . '</th>';
						}

						if (isset($r['src_if'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Source IF', 'flowview') . '</th>';
						}

						if (isset($r['dst_if'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Dest IF', 'flowview') . '</th>';
						}

						if (isset($r['src_as'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Source AS', 'flowview') . '</th>';
						}

						if (isset($r['dst_as'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Dest AS', 'flowview') . '</th>';
						}

						if (isset($r['src_prefix'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Source Prefix', 'flowview') . '</th>';
						}

						if (isset($r['dst_prefix'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Dest Prefix', 'flowview') . '</th>';
						}

						if (isset($r['app_id'])) {
							$table .= '<th class="left">' . __('Application', 'flowview') . '</th>';
						}

						if (isset($r['protocol'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Protocol', 'flowview') . '</th>';
						}

						if (isset($r['tos'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Type of Service', 'flowview') . '</th>';
						}

						if (isset($r['flags'])) {
							$table .= '<th class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . __('Flags', 'flowview') . '</th>';
						}

						if (isset($r['flows'])) {
							$table .= '<th class="right">' . __('Flows', 'flowview') . '</th>';
						}

						if (isset($r['bytes'])) {
							$table .= '<th class="right">' . __('Bytes', 'flowview') . '</th>';
						}

						if (isset($r['packets'])) {
							$table .= '<th class="right">' . __('Packets', 'flowview') . '</th>';
						}

						$table .= '<th class="right">' . __('Bytes/Packet', 'flowview') . '</th>';
						$table .= flowview_if_utilisation_header($r);

						$table .= '</tr></thead><tbody>';
					}

					$table .= '<tr class="selectable tableRow">';

					if (isset($r['start_time'])) {
						$table .= '<td class="left nowrap">' . substr($r['start_time'], 0, 19) . '</td>';
					}

					if (isset($r['end_time'])) {
						$table .= '<td class="left nowrap">' . substr($r['end_time'], 0, 19) . '</td>';
					}

					if (isset($r['src_domain'])) {
						$table .= '<td class="left">' . display_domain($r['src_domain']) . '</td>';
					}

					if (isset($r['src_rdomain'])) {
						$table .= '<td class="left">' . display_domain($r['src_rdomain']) . '</td>';
					}

					if (isset($r['dst_domain'])) {
						$table .= '<td class="left">' . display_domain($r['dst_domain']) . '</td>';
					}

					if (isset($r['dst_rdomain'])) {
						$table .= '<td class="left">' . display_domain($r['dst_rdomain']) . '</td>';
					}

					if (isset($r['domain'])) {
						$table .= '<td class="left">' . display_domain($r['domain']) . '</td>';
					}

					if (isset($r['rdomain'])) {
						$table .= '<td class="left">' . display_domain($r['rdomain']) . '</td>';
					}

					if (isset($r['src_addr'])) {
						$table .= '<td class="left">' . flowview_geo_addr_cell($r['src_addr']) . '</td>';
					}

					if (isset($r['dst_addr'])) {
						$table .= '<td class="left">' . flowview_geo_addr_cell($r['dst_addr']) . '</td>';
					}

					if (isset($r['src_port'])) {
						if (isset($r['protocol'])) {
							$table .= '<td class="left nowrap">' . get_port_name($r['src_port'], $r['protocol']) . '</td>';
						} else {
							$table .= '<td class="left nowrap">' . get_port_name($r['src_port'], 6) . '</td>';
						}
					}

					if (isset($r['dst_port'])) {
						if (isset($r['protocol'])) {
							$table .= '<td class="left nowrap">' . get_port_name($r['dst_port'], $r['protocol']) . '</td>';
						} else {
							$table .= '<td class="left nowrap">' . get_port_name($r['dst_port'], 6) . '</td>';
						}
					}

					if (isset($r['src_if'])) {
						$table .= flowview_if_cell($r, 'src_if', $data['statistics'] > 0 ? 'left':'right');
					}

					if (isset($r['dst_if'])) {
						$table .= flowview_if_cell($r, 'dst_if', $data['statistics'] > 0 ? 'left':'right');
					}

					if (isset($r['src_as'])) {
						$table .= '<td class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . flowview_geo_as_cell($r['src_as']) . '</td>';
					}

					if (isset($r['dst_as'])) {
						$table .= '<td class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . flowview_geo_as_cell($r['dst_as']) . '</td>';
					}

					if (isset($r['src_prefix'])) {
						$table .= '<td class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . html_escape($r['src_prefix']) . '</td>';
					}

					if (isset($r['dst_prefix'])) {
						$table .= '<td class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . html_escape($r['dst_prefix']) . '</td>';
					}

					if (isset($r['app_id'])) {
						$table .= '<td class="left">' . html_escape(flowview_app_name($r['app_id'])) . '</td>';
					}

					if (isset($r['protocol'])) {
						$table .= '<td class="left">' . plugin_flowview_get_protocol($r['protocol'], false) . '</td>';
					}

					if (isset($r['tos'])) {
						$table .= parse_type_of_service($r['tos']);
					}

					if (isset($r['flags'])) {
						$table .= '<td class="' . ($data['statistics'] > 0 ? 'left':'right') . '">' . html_escape($r['flags']) . '</td>';
					}

					if (isset($r['flows'])) {
						$table .= '<td class="right">' . number_format_i18n($r['flows'], 0) . '</td>';
					}

					if (isset($r['bytes'])) {
						$table .= '<td class="right">' . number_format_i18n($r['bytes'], 0) . '</td>';
					}

					if (isset($r['packets'])) {
						$table .= '<td class="right">' . number_format_i18n($r['packets'], 0) . '</td>';
					}

					if ($r['packets'] > 0) {
						$table .= '<td class="right">' . number_format_i18n($r['bytes']/$r['packets'], 0) . '</td>';
					} else {
						$table .= '<td class="right">0</td>';
					}

					$table .= flowview_if_utilisation_cell($r);
					$table .= '</tr>';

					$i++;
				}

				$table .= '</tbody></table>';
			} elseif ($data['statistics'] == 99) {
				$total = 0;
				$i = 0;

				/**
				 * the parallel query function returns an associative
				 * array, convert it to a row.
				 */
				$results = $results[0];

				/** @var array<int, array{name: string, min: int, max: int, title: string}> $sql_array */
				foreach($sql_array as $c) {
					$total += $results[$c['name']];
				}

				$table .= '<table class="cactiTable"><tbody>';
				$table .= '<tr class="tableHeader right">';

				for ($i = 0; $i < 14; $i++) {
					$table .= '<th class="right">' . $sql_array[$i]['title'] . '</th>';
				}

				$table .= '</tr>';
				$table .= '<tr>';

				for ($i = 0; $i < 14; $i++) {
					$name   = $sql_array[$i]['name'];

					if ($total > 0) {
						$table .= '<td class="right" style="width:7.14%">' . number_format_i18n(($results[$name] / $total) * 100, 2) . ' %</td>';
					} else {
						$table .= '<td class="right" style="width:7.14%">' . __('N/A', 'flowview') . '</td>';
					}
				}

				$table .= '</tr></tbody></table>';

				$table .= '<table class="cactiTable"><tbody>';
				$table .= '</br>';
				$table .= '<tr class="tableHeader right">';

				for ($i = 14; $i < 27; $i++) {
					$table .= '<th class="right">' . $sql_array[$i]['title'] . '</th>';
				}

				$table .= '<th></th>';
				$table .= '</tr>';

				$table .= '<tr>';

				for ($i = 14; $i < 27; $i++) {
					$name   = $sql_array[$i]['name'];
					if ($total > 0) {
						$table .= '<td class="right" style="width:7.14%">' . number_format_i18n(($results[$name] / $total) * 100, 2) . ' %</td>';
					} else {
						$table .= '<td class="right" style="width:7.14%">' . __('N/A', 'flowview') . '</td>';
					}
				}

				$table .= '<td style="width:7.14%"></td>';
				$table .= '</tr></tbody></table>';
			}

			$output['table'] = $table;
			$output['title'] = $title;

			return $output;
		}
	}

	return false;
}

/**
 * @param mixed $table
 * @param mixed $type
 *
 * @return mixed
 */
function flowview_table_name_to_time($table, $type) {
	if (!preg_match('/^plugin_flowview_raw_([0-9]{7})([0-9]{2})?$/', $table, $matches)) {
		return false;
	}

	$suffix = $matches[1] . (isset($matches[2]) ? $matches[2] : '');

	$year = substr($suffix, 0, 4);
	$day  = substr($suffix, 4, 3);

	if (strlen($suffix) == 7) {
		$gran = 'days';
		$hour = 0;
	} else {
		$gran = 'hours';
		$hour = substr($suffix, 7, 2);
	}

	$dates = flowview_convert_yeardayhour_to_date($gran, $year, $day, (int) $hour);

	return $dates[$type];
}

/**
 * @param mixed $range
 * @param mixed $year
 * @param mixed $day
 * @param int $hour
 *
 * @return array
 */
function flowview_convert_yeardayhour_to_date($range, $year, $day, int $hour = 0): array {
	$datetime = new DateTime();
	$datetime->setDate((int) $year, 1, 1)->setTime(0, 0, 0);
	$datetime->modify('+' . (int) $day . ' days');

	if ($range == 'days') {
		$start_date = $datetime->format('Y-m-d 00:00:00');
		$datetime->modify('+1 day');
		$end_date = $datetime->format('Y-m-d 00:00:00');
	} else {
		$datetime->modify('+' . (int) $hour . ' hours');
		$start_date = $datetime->format('Y-m-d H:00:00');
		$datetime->modify('+1 hour');
		$end_date = $datetime->format('Y-m-d H:00:00');
	}

	$start_time = strtotime($start_date);
	$end_time   = strtotime($end_date);

	return [
		'start_date' => $start_date,
		'start_time' => $start_time,
		'end_date'   => $end_date,
		'end_time'   => $end_time
	];
}

/**
 * flowview_get_materialize_range - Given a list of raw partition table
 * names, return the Unix start and end timestamps spanning every partition.
 * Names that are not partition tables are ignored, and false is returned
 * when none qualify.
 *
 * A shard is only a full scan, and therefore only cached in
 * parallel_database_query_shard_cache, when the requested range lies strictly
 * outside the data in the partition.  Both bounds are padded by a day, as a
 * flow is written to the partition of the time it was captured, but can start
 * before that partition's window and end after it: a flow still open as the
 * partition rotates is captured in it yet ends in the next one, and an
 * exporter whose clock is ahead reports an end time past the window too.  With
 * a tighter end the newest partition that rotated, which is the one most
 * likely to hold such a flow, is never treated as a full scan and so is never
 * cached, leaving its Filter forever Required.  A partition that does not
 * exist in the extra day is simply not there to scan.
 *
 * @param array $tables
 *
 * @return array|false
 */
function flowview_get_materialize_range(array $tables): array|false {
	$start = false;
	$end   = false;

	foreach ($tables as $table) {
		$table_start = flowview_table_name_to_time($table, 'start_time');
		$table_end   = flowview_table_name_to_time($table, 'end_time');

		if ($table_start === false || $table_end === false) {
			continue;
		}

		if ($start === false || $table_start < $start) {
			$start = $table_start;
		}

		if ($end === false || $table_end > $end) {
			$end = $table_end;
		}
	}

	if ($start === false || $end === false) {
		return false;
	}

	return [$start - 86400, $end + 86400];
}

/**
 * flowview_partition_signature - What a cached shard is checked against: the
 * partition's MIN(start_time), MAX(end_time), MAX(sequence) and COUNT(*).  The
 * raw partitions are only ever added to, and sequence is their auto increment
 * key, so a flow added since moves MAX(sequence), even one inside the time
 * bounds.  On InnoDB two collectors can commit their flows out of sequence
 * order, so a flow that commits after a higher one leaves MAX(sequence)
 * alone, and only the count of committed flows shows it.  The bounds and
 * MAX(sequence) are read alone, so the optimizer answers them from the index
 * ends; the count is a separate statement, as with it in the same statement
 * InnoDB scans the whole partition.  The count itself reads an index on
 * InnoDB and is kept in the table on Aria and MyISAM.
 *
 * The count is read first.  A flow that commits between the two reads then
 * shows in the bounds and MAX(sequence), so the range check sees it, but not
 * in the count, so the next read of the shard finds the count changed and
 * scans it again.  Read the other way round, the new flow could be counted
 * with bounds that leave it out, and a range-limited scan be cached as whole.
 *
 * @param string $table The raw partition table
 *
 * @return array min_date, max_date, max_sequence and row_count, or empty when unknown
 */
function flowview_partition_signature(string $table): array {
	$count = flowview_db_fetch_cell("SELECT COUNT(*)
		FROM $table");

	$row = flowview_db_fetch_row("SELECT MIN(start_time) AS min_date, MAX(end_time) AS max_date, MAX(sequence) AS max_sequence
		FROM $table");

	if (!cacti_sizeof($row)) {
		return [];
	}

	$row['row_count'] = $count;

	return $row;
}

/**
 * flowview_partition_within_range - Whether every flow of a partition lies
 * inside the time range of a query, so the scan of the whole partition can be
 * cached and reused by any query that covers it, see flowview_is_full_scan().
 *
 * @param array      $signature The partition's signature
 * @param array|null $range     The start and end of the range, from map_range_params
 *
 * @return bool
 */
function flowview_partition_within_range(array $signature, ?array $range): bool {
	$first = flowview_sql_wall_time((string) ($signature['min_date'] ?? ''));
	$last  = flowview_sql_wall_time((string) ($signature['max_date'] ?? ''));
	$start = flowview_sql_wall_time((string) ($range[0] ?? ''));
	$end   = flowview_sql_wall_time((string) ($range[1] ?? ''));

	return $first !== null && $last !== null && $start !== null && $end !== null && $start < $first && $end > $last;
}

/**
 * flowview_partition_is_empty - Whether a partition holds no flows, from its
 * signature, see flowview_partition_signature().  A partition can be created
 * and stay empty, as for the hours the collector could not store flows.
 *
 * @param array $signature The partition's signature, or what the cache keeps of it
 *
 * @return bool
 */
function flowview_partition_is_empty(array $signature): bool {
	// a first flow committed between the count and the bounds shows in MAX(sequence) alone
	return array_key_exists('row_count', $signature) && (string) $signature['row_count'] === '0' && empty($signature['max_sequence']);
}

/**
 * flowview_partition_cacheable - Whether the scan of a whole partition can be
 * cached.  Its flows have to lie inside the range of the query, see
 * flowview_partition_within_range().  An empty partition has no flows outside
 * any range, so its empty result is cached too, once the shard cache keeps the
 * row count that tells it is still empty, see flowview_shard_cache_is_current().
 * Otherwise it would never be materialized, and its Filters stay Required.
 *
 * @param array      $signature The partition's signature
 * @param array|null $range     The start and end of the range, from map_range_params
 *
 * @return bool
 */
function flowview_partition_cacheable(array $signature, ?array $range): bool {
	if (flowview_partition_is_empty($signature)) {
		return flowview_shard_cache_has_signature();
	}

	return flowview_partition_within_range($signature, $range);
}

/**
 * flowview_sql_wall_time - A database time, which has no zone, as seconds
 * read in UTC.  The database compares such times as they are written, and
 * reading them in a zone with daylight saving would move one that does not
 * exist there, such as 02:15 on the night the clocks go forward.
 *
 * @param string $value The time, with or without fractions of a second
 *
 * @return int|null null when it is not a time
 */
function flowview_sql_wall_time(string $value): ?int {
	if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?$/', $value)) {
		return null;
	}

	$time = date_create_immutable($value, new DateTimeZone('UTC'));

	return $time === false ? null : $time->getTimestamp();
}

/**
 * flowview_shard_cache_has_signature - Whether the shard cache keeps the
 * partition's MAX(sequence) and COUNT(*), which the upgrade adds.
 *
 * @return bool
 */
function flowview_shard_cache_has_signature(): bool {
	return (bool) flowview_db_column_exists('parallel_database_query_shard_cache', 'max_sequence', false)
		&& (bool) flowview_db_column_exists('parallel_database_query_shard_cache', 'row_count', false);
}

/**
 * flowview_shard_cache_schema_upgrade - Give the shard cache the columns that
 * keep each partition's MAX(sequence) and COUNT(*).  The cache is left as it
 * is when it does not exist yet, as it is then created with them.
 *
 * @return bool false when a column could not be added
 */
function flowview_shard_cache_schema_upgrade(): bool {
	if (!flowview_db_table_exists('parallel_database_query_shard_cache', false)) {
		return true;
	}

	$columns = [
		'max_sequence' => "ADD COLUMN max_sequence bigint(20) unsigned NOT NULL default '0' AFTER max_date",
		'row_count'    => "ADD COLUMN row_count bigint(20) unsigned NOT NULL default '0' AFTER max_sequence",
	];

	$changes = [];

	foreach ($columns as $column => $change) {
		if (!flowview_db_column_exists_now('parallel_database_query_shard_cache', $column)) {
			$changes[] = $change;
		}
	}

	if (!cacti_sizeof($changes)) {
		return true;
	}

	cacti_log('Adding the partition signature to the parallel_database_query_shard_cache table, so a cached shard is checked against the flows added since.', true, 'FLOWVIEW');

	return flowview_db_execute('ALTER TABLE parallel_database_query_shard_cache ' . implode(', ', $changes)) !== false;
}

/**
 * flowview_shard_cache_remove_failed_scans - Remove the scans that failed and
 * were once cached as false or null, and the finished CLI requests (user 0)
 * that may have been built from them.  Testing results reads every cached
 * result in full, so it is done by the background upgrade rather than by
 * each materialization.
 *
 * @return int The number of failed scans removed
 */
function flowview_shard_cache_remove_failed_scans(): int {
	if (!flowview_db_table_exists('parallel_database_query_shard_cache', false)) {
		return 0;
	}

	$failed = flowview_db_fetch_assoc_prepared('SELECT md5sum, map_table, map_partition
		FROM parallel_database_query_shard_cache
		WHERE results IN (?, ?)',
		['false', 'null']);

	if (!cacti_sizeof($failed)) {
		return 0;
	}

	// removed by key, so the cache is not locked while every result is read
	foreach ($failed as $entry) {
		flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
			WHERE md5sum = ?
			AND map_table = ?
			AND map_partition = ?',
			[$entry['md5sum'], $entry['map_table'], $entry['map_partition']]);
	}

	$requests = flowview_db_fetch_assoc_prepared('SELECT id
		FROM parallel_database_query
		WHERE user_id = 0
		AND status = ?',
		['complete']) ?: [];

	foreach ($requests as $request) {
		parallel_database_query_cleanup($request['id'], true);
	}

	cacti_log(sprintf('Removed %d failed scan(s) from the parallel_database_query_shard_cache table, so their partitions are scanned again.', cacti_sizeof($failed)), true, 'FLOWVIEW');

	return cacti_sizeof($failed);
}

/**
 * flowview_filter_state_schema_upgrade - Give the Filters the enabled column
 * that the Enable and Disable actions of the Filters page set.  The Filters
 * saved before it are enabled.  The table is left as it is when it does not
 * exist yet, as it is then created with the column.
 *
 * @return bool false when the column could not be added
 */
function flowview_filter_state_schema_upgrade(): bool {
	if (!flowview_db_table_exists('plugin_flowview_queries', false)) {
		return true;
	}

	if (flowview_db_column_exists_now('plugin_flowview_queries', 'enabled')) {
		return true;
	}

	cacti_log('Adding the enabled column to the plugin_flowview_queries table, so Filters can be disabled.', true, 'FLOWVIEW');

	return flowview_db_execute("ALTER TABLE plugin_flowview_queries ADD COLUMN enabled char(2) NOT NULL default 'on' AFTER name") !== false;
}

/**
 * flowview_shard_cache_is_current - Decide whether a cached partition shard
 * still reflects its partition.  The cache stores the partition's
 * MIN(start_time), MAX(end_time) and MAX(sequence) from before it was built,
 * so it is current only while the partition still reports the same.  A shard
 * cached before MAX(sequence) was kept is checked by its bounds alone.
 *
 * The raw tables keep microseconds but the cache keeps whole seconds, which
 * the database either rounds or truncates, so a difference of one second is
 * treated as equal.
 *
 * An empty partition has no bounds.  What is cached for it is current while
 * the partition is still empty, and the cache kept it as empty.
 *
 * @param array $cached  The min_date and max_date stored with the cached shard,
 *                       and its results as stored or decoded, when given
 * @param array $current The min_date and max_date the partition reports now
 *
 * @return bool
 */
function flowview_shard_cache_is_current(array $cached, array $current): bool {
	// a failed scan was once cached as false, which is no result of the partition at all; the caller may have decoded the results already
	if (array_key_exists('results', $cached) && !is_array(is_string($cached['results']) ? json_decode($cached['results'], true) : $cached['results'])) {
		return false;
	}

	// an empty partition has no bounds, so what is cached for it is current while it is still empty
	if (flowview_partition_is_empty($current)) {
		return flowview_partition_is_empty($cached) && array_key_exists('max_sequence', $cached);
	}

	foreach (['min_date', 'max_date'] as $column) {
		if (empty($cached[$column]) || empty($current[$column])) {
			return false;
		}

		$cached_time  = strtotime($cached[$column]);
		$current_time = strtotime($current[$column]);

		if ($cached_time === false || $current_time === false || abs($cached_time - $current_time) > 1) {
			return false;
		}
	}

	// once the cache keeps it, a shard without it was cached before it was kept and may already miss flows
	if (array_key_exists('max_sequence', $cached) && (empty($cached['max_sequence']) || (string) $cached['max_sequence'] !== (string) ($current['max_sequence'] ?? ''))) {
		return false;
	}

	// a flow committed out of sequence order moves the count alone
	if (array_key_exists('row_count', $cached) && (string) $cached['row_count'] !== (string) ($current['row_count'] ?? '')) {
		return false;
	}

	return true;
}

/**
 * flowview_invalidate_stale_shard_cache - Remove cached partition shards that
 * no longer match their partition, either because more flows arrived or
 * because the partition table is gone.  Shards that are still current are
 * left alone so they are never materialized a second time.
 *
 * When anything is removed, the finished CLI requests (user 0) are dropped
 * as well so their results are rebuilt from the refreshed shards.
 *
 * @param array $only Only check the cache of these partition tables, or all
 *                    of it when empty
 *
 * @return array The number of shards kept and removed
 */
function flowview_invalidate_stale_shard_cache(array $only = []): array {
	$kept      = 0;
	$removed   = 0;
	$current   = [];
	$signature = flowview_shard_cache_has_signature();
	// any expression on results, even one guarded by LENGTH(), makes InnoDB read every cached result in full, so it is not selected
	// a failed scan once cached as false is removed by the upgrade, see flowview_shard_cache_remove_failed_scans(), and is never reused
	$columns   = 'md5sum, map_table, map_partition, min_date, max_date' . ($signature ? ', max_sequence, row_count' : '');

	if (cacti_sizeof($only)) {
		$cache = flowview_db_fetch_assoc_prepared('SELECT ' . $columns . '
			FROM parallel_database_query_shard_cache
			WHERE map_table IN (' . implode(', ', array_fill(0, cacti_sizeof($only), '?')) . ')
			AND map_partition != \'' . FLOWVIEW_LIVE_SHARD_MARKER . '\'
			ORDER BY map_table',
			array_values($only));
	} else {
		$cache = flowview_db_fetch_assoc('SELECT ' . $columns . '
			FROM parallel_database_query_shard_cache
			WHERE map_partition != \'' . FLOWVIEW_LIVE_SHARD_MARKER . '\'
			ORDER BY map_table');
	}

	if (cacti_sizeof($cache)) {
		foreach ($cache as $entry) {
			$table = $entry['map_table'];

			if (!isset($current[$table])) {
				if (preg_match('/^plugin_flowview_raw_[0-9]+$/', $table) && flowview_db_table_exists($table)) {
					$current[$table] = flowview_partition_signature($table);
				} else {
					$current[$table] = [];
				}
			}

			if (cacti_sizeof($current[$table]) && flowview_shard_cache_is_current($entry, $current[$table])) {
				$kept++;

				continue;
			}

			flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
				WHERE md5sum = ?
				AND map_table = ?
				AND map_partition = ?',
				[$entry['md5sum'], $entry['map_table'], $entry['map_partition']]);

			$removed++;
		}
	}

	if ($removed > 0) {
		$requests = flowview_db_fetch_assoc_prepared('SELECT id
			FROM parallel_database_query
			WHERE user_id = 0
			AND status = ?',
			['complete']) ?: [];

		foreach ($requests as $request) {
			parallel_database_query_cleanup($request['id'], true);
		}
	}

	return ['kept' => $kept, 'removed' => $removed];
}

/**
 * flowview_graph_button_filter - The saved Filter the NetFlow graph button
 * drills into for a graph host, scoped to both the host's Listener and its
 * Stream.  The report page now reads the Listener and Stream from the Filter
 * itself, so the drilldown has to land on a Filter that is actually scoped to
 * that host rather than any Filter for the right Listener.
 *
 * A Filter matches when its Listener is the host's Listener or the All-listener
 * sentinel (0), and its Stream is the host's Stream or an All-stream sentinel
 * ('-1', '' or '0').  A Filter scoped to a different specific Stream is not a
 * match, so the button no longer silently points at the wrong exporter.  When
 * more than one Filter matches, the most specific one wins deterministically:
 * an exact Listener first, then an exact Stream, then the lowest id.  An empty
 * array is returned when nothing matches, so the caller can omit the link.
 * A disabled Filter is not a match.
 *
 * @param int    $device_id The graph host's Listener (device) id
 * @param string $ex_addr   The graph host's Stream (exporter) address
 *
 * @return array The matching Filter row, or an empty array when none matches
 */
function flowview_graph_button_filter(int $device_id, string $ex_addr): array {
	$enabled = flowview_filter_enabled_sql();

	$filter = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_queries
		WHERE (device_id = ? OR device_id = 0)
		AND (ex_addr = ? OR ex_addr = ? OR ex_addr = ? OR ex_addr = ?)' .
		($enabled != '' ? ' AND ' . $enabled : '') . '
		ORDER BY (device_id = ?) DESC, (ex_addr = ?) DESC, id ASC
		LIMIT 1',
		[$device_id, $ex_addr, '-1', '', '0', $device_id, $ex_addr]);

	return is_array($filter) ? $filter : [];
}

/**
 * parallel_database_query_map_query - The map query of a request as the JSON
 * that is stored and hashed.  The time range is left out, so the same query
 * over a different range shares the same cached partition shards.
 *
 * @param array $stru_inner The map structure of a parallel query request
 *
 * @return string
 */
function parallel_database_query_map_query(array $stru_inner): string {
	unset($stru_inner['sql_range']);
	unset($stru_inner['sql_range_params']);
	unset($stru_inner['sql_start_time']);
	unset($stru_inner['sql_end_time']);

	return (string) json_encode($stru_inner);
}

/**
 * parallel_database_query_table_md5 - The md5sum_tables of a map structure,
 * which is the key the partition shards are cached under.
 *
 * @param array $stru_inner The map structure of a parallel query request
 *
 * @return string
 */
function parallel_database_query_table_md5(array $stru_inner): string {
	return md5(parallel_database_query_map_query($stru_inner));
}

/**
 * flowview_partition_sort_key - The partition of a raw table name as a
 * fixed length key that sorts in time order, whether the partitions are
 * daily or hourly.  An empty key is returned for anything that is not a
 * raw partition table.
 *
 * @param string $table
 *
 * @return string
 */
function flowview_partition_sort_key(string $table): string {
	if (!preg_match('/^plugin_flowview_raw_([0-9]{7})([0-9]{2})?$/', $table, $matches)) {
		return '';
	}

	return $matches[1] . ($matches[2] ?? '00');
}

/**
 * flowview_get_partition_tables - The names of the raw flow partition tables
 * that exist, oldest first.  Anything that merely looks like a partition
 * table, such as plugin_flowview_raw_abc, is left out.
 *
 * @return array
 */
function flowview_get_partition_tables(): array {
	// only this database's partitions, not those of a copy of it on the same server
	$tables = flowview_db_fetch_assoc('SELECT TABLE_NAME AS `table`
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME LIKE "plugin_flowview_raw_%"') ?: [];

	$partitions = [];

	foreach ($tables as $table) {
		if (flowview_partition_sort_key($table['table']) !== '') {
			$partitions[] = $table['table'];
		}
	}

	usort($partitions, function ($a, $b) {
		return strcmp(flowview_partition_sort_key($a), flowview_partition_sort_key($b));
	});

	return $partitions;
}

/**
 * flowview_get_live_partition - The raw partition table that is still
 * receiving flows, which is the newest one.
 *
 * @return string The table, or an empty string when there are no partitions
 */
function flowview_get_live_partition(): string {
	$tables = flowview_get_partition_tables();

	return cacti_sizeof($tables) ? (string) end($tables) : '';
}

/**
 * flowview_is_full_scan - Whether a shard scans the whole of its partition,
 * which is when the range starts before the earliest flow in it and ends
 * after the last.  Such a shard does not depend on the range, so its result
 * is cached and reused by any query that covers the partition.
 *
 * The live partition is never a full scan.  It is still receiving flows, so
 * a result cached for it would be wrong as soon as more arrive.
 *
 * @param int  $start           The start of the range
 * @param int  $end             The end of the range
 * @param int  $partition_start The time of the earliest flow in the partition
 * @param int  $partition_end   The time of the latest flow in the partition
 * @param bool $live            Whether it is the live partition
 *
 * @return bool
 */
function flowview_is_full_scan(int $start, int $end, int $partition_start, int $partition_end, bool $live): bool {
	return !$live && $start < $partition_start && $end > $partition_end;
}

/**
 * flowview_remove_live_partition_cache - Remove anything cached for the hot
 * partitions, see flowview_get_hot_partitions(), such as what was cached
 * before a partition still being written was told apart from a cold one.  It
 * would never be used, as a hot partition is not scanned as a full scan, but
 * it would be counted as materialized.
 *
 * @return int How many cached results were removed
 */
function flowview_remove_live_partition_cache(): int {
	$hot = flowview_get_hot_partitions(flowview_get_partition_tables());

	if (!cacti_sizeof($hot)) {
		return 0;
	}

	$in = implode(', ', array_fill(0, cacti_sizeof($hot), '?'));

	$cached = (int) flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM parallel_database_query_shard_cache
		WHERE map_table IN (' . $in . ')
		AND map_partition != \'' . FLOWVIEW_LIVE_SHARD_MARKER . '\'',
		$hot);

	if ($cached > 0) {
		flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
			WHERE map_table IN (' . $in . ')
			AND map_partition != \'' . FLOWVIEW_LIVE_SHARD_MARKER . '\'',
			$hot);
	}

	return $cached;
}

/**
 * flowview_live_shard_key - The key a live partition shard result is shared
 * under.  Requests that run the same map query, with the same range, against
 * the same partition get the same key, such as the table and the charts of a
 * single report page.  It is derived from the map query, so it never matches
 * the key of a materialized shard.
 *
 * @param array $query The parallel query request
 * @param array $shard The shard of the live partition
 *
 * @return string
 */
function flowview_live_shard_key(array $query, array $shard): string {
	return md5($query['md5sum_tables'] . '|' . $shard['map_table'] . '|' . $shard['map_params']);
}

/**
 * flowview_live_shard_lock - Take the lock that makes the workers of one
 * live shard key run the map query one at a time, so the rest can reuse the
 * result of the first.
 *
 * @param string $key The live shard key
 *
 * @return bool Whether the lock was taken within the wait time
 */
function flowview_live_shard_lock(string $key): bool {
	// a worker runs the map query under the lock for at most the parallel run limit
	$ttl = max(600, 2 * (int) read_config_option('flowview_parallel_runlimit'));

	return flowview_lock_acquire(FLOWVIEW_LIVE_SHARD_LOCK . $key, $ttl, FLOWVIEW_LIVE_SHARD_LOCK_WAIT);
}

/**
 * flowview_live_shard_unlock - Release the lock of flowview_live_shard_lock().
 *
 * @param string $key The live shard key
 *
 * @return void
 */
function flowview_live_shard_unlock(string $key): void {
	flowview_lock_release(FLOWVIEW_LIVE_SHARD_LOCK . $key);
}

/**
 * flowview_live_shard_get - The result of a live shard that was run in the
 * last FLOWVIEW_LIVE_SHARD_TTL seconds.
 *
 * @param string $key   The live shard key
 * @param string $table The live partition table
 *
 * @return array|null null when there is no recent result
 */
function flowview_live_shard_get(string $key, string $table): ?array {
	$row = flowview_db_fetch_row_prepared('SELECT results
		FROM parallel_database_query_shard_cache
		WHERE md5sum = ?
		AND map_table = ?
		AND map_partition = ?
		AND date_created >= DATE_SUB(NOW(), INTERVAL ? SECOND)',
		[$key, $table, FLOWVIEW_LIVE_SHARD_MARKER, FLOWVIEW_LIVE_SHARD_TTL]);

	if (!cacti_sizeof($row)) {
		return null;
	}

	$results = json_decode($row['results'], true);

	return is_array($results) ? $results : null;
}

/**
 * flowview_live_shard_save - Keep the result of a live shard for
 * FLOWVIEW_LIVE_SHARD_TTL seconds.
 *
 * @param string $key     The live shard key
 * @param string $table   The live partition table
 * @param array  $results The result of the map query
 *
 * @return void
 */
function flowview_live_shard_save(string $key, string $table, array $results): void {
	flowview_db_execute_prepared('REPLACE INTO parallel_database_query_shard_cache
		(md5sum, map_table, map_partition, min_date, max_date, results, date_created)
		VALUES (?, ?, ?, NOW(), NOW(), ?, NOW())',
		[$key, $table, FLOWVIEW_LIVE_SHARD_MARKER, json_encode($results)]);
}

/**
 * flowview_live_shard_expire - Remove the live shard results that are no
 * longer reusable.
 *
 * @return void
 */
function flowview_live_shard_expire(): void {
	flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
		WHERE map_partition = ?
		AND date_created < DATE_SUB(NOW(), INTERVAL ? SECOND)',
		[FLOWVIEW_LIVE_SHARD_MARKER, FLOWVIEW_LIVE_SHARD_TTL]);
}

/**
 * flowview_get_cold_partitions - The partitions that have stopped receiving
 * flows.  The collector files a flow under the exporter's clock, so a newer
 * table name alone does not mean an older partition is finished: an exporter
 * whose clock is ahead creates a newer table while the current one is still
 * being written, and one whose clock is behind keeps writing the previous one.
 * A partition is cold once it is not the newest and its time window ended
 * FLOWVIEW_COLD_GRACE seconds ago by this host's clock.
 *
 * @param array    $tables The partition tables
 * @param int|null $now    The time to judge by, now when null
 *
 * @return array
 */
function flowview_get_cold_partitions(array $tables, ?int $now = null): array {
	$keys = array_filter(array_map('flowview_partition_sort_key', $tables));

	if ($keys === []) {
		return [];
	}

	$newest = max($keys);
	$now ??= time();

	return array_values(array_filter($tables, function ($table) use ($newest, $now) {
		$key = flowview_partition_sort_key($table);
		$end = flowview_table_name_to_time($table, 'end_time');

		return $key !== '' && $key < $newest && $end !== false && $end + FLOWVIEW_COLD_GRACE <= $now;
	}));
}

/**
 * flowview_get_hot_partitions - The partitions that may still be receiving
 * flows: the newest, and any whose time window has not ended long enough ago
 * to be cold.  Nothing is cached for them.
 *
 * @param array    $tables The partition tables
 * @param int|null $now    The time to judge by, now when null
 *
 * @return array
 */
function flowview_get_hot_partitions(array $tables, ?int $now = null): array {
	$tables = array_values(array_filter($tables, function ($table) {
		return flowview_partition_sort_key($table) !== '';
	}));

	return array_values(array_diff($tables, flowview_get_cold_partitions($tables, $now)));
}

/**
 * flowview_partition_row_counts - The number of flows of each raw partition,
 * as far as telling an empty one apart.  The estimate of information_schema is
 * used, as it is exact for Aria and MyISAM, but a partition it says is empty
 * is looked at, as InnoDB only estimates it.
 *
 * @param array|null $estimates The TABLE_ROWS of each table by name, when
 *                              they are already read, or null to read them
 *
 * @return array|null The flows of each partition table, by name, or null when
 *                    one of them can not be read, so no gap is reported for it
 */
function flowview_partition_row_counts(?array $estimates = null): ?array {
	if ($estimates === null) {
		$rows = flowview_db_fetch_assoc('SELECT TABLE_NAME AS name, TABLE_ROWS AS `rows`
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME LIKE "plugin_flowview_raw_%"');

		if (!is_array($rows)) {
			return null;
		}

		$estimates = array_column($rows, 'rows', 'name');
	}

	$counts = [];

	foreach ($estimates as $table => $rows) {
		$table = (string) $table;

		if (flowview_partition_sort_key($table) === '') {
			continue;
		}

		if ((int) $rows <= 0) {
			$rows = flowview_db_fetch_cell("SELECT COUNT(*) FROM (SELECT 1 FROM $table LIMIT 1) AS flows");

			if ($rows === false || $rows === null) {
				return null;
			}
		}

		$counts[$table] = (int) $rows;
	}

	return $counts;
}

/**
 * flowview_data_gaps - The times no flows were stored, between times that
 * flows were.  An empty or a missing partition between partitions with flows
 * is a gap, as when the collector was stopped, or the database could not store
 * the flows, such as when its disk was full.  Reports covering a gap are
 * incomplete.  Before the first partition with flows is not a gap, as the
 * retention starts there, and after the last one the flows may still arrive.
 * A partition that starts after now, of an exporter whose clock is ahead, is
 * left out, as the hours before it have not all come yet.
 *
 * @param array    $counts The flows of each partition table, by name, see
 *                         flowview_partition_row_counts()
 * @param int|null $now    The time to judge by, now when null
 *
 * @return array Each gap, oldest first, with its start and end, and the empty
 *               partitions in it
 */
function flowview_data_gaps(array $counts, ?int $now = null): array {
	$now ??= time();
	$windows = [];
	$empty   = [];

	foreach ($counts as $table => $rows) {
		$table = (string) $table;
		$start = flowview_table_name_to_time($table, 'start_time');
		$end   = flowview_table_name_to_time($table, 'end_time');

		if ($start === false || $end === false || $start > $now) {
			continue;
		}

		if ((int) $rows > 0) {
			$windows[] = [(int) $start, (int) $end];
		} else {
			$empty[flowview_partition_sort_key($table)] = ['table' => $table, 'start' => (int) $start, 'end' => (int) $end];
		}
	}

	usort($windows, fn ($a, $b) => $a[0] <=> $b[0]);
	ksort($empty);

	$gaps   = [];
	$cursor = null;

	foreach ($windows as [$start, $end]) {
		if ($cursor !== null && $start > $cursor) {
			$partitions = [];

			foreach ($empty as $partition) {
				if ($partition['start'] < $start && $partition['end'] > $cursor) {
					$partitions[] = $partition['table'];
				}
			}

			$gaps[] = ['start' => $cursor, 'end' => $start, 'partitions' => $partitions];
		}

		$cursor = $cursor === null ? $end : max($cursor, $end);
	}

	return $gaps;
}

/**
 * flowview_data_gap_duration - How long a gap in the flows lasted, in hours,
 * or in days once it is two days or more.
 *
 * @param array $gap A gap, see flowview_data_gaps()
 *
 * @return string
 */
function flowview_data_gap_duration(array $gap): string {
	$hours = (int) round(($gap['end'] - $gap['start']) / 3600);

	if ($hours >= 48) {
		return __('%s Days', round($hours / 24, 1), 'flowview');
	}

	return $hours == 1 ? __('1 Hour', 'flowview') : __('%d Hours', $hours, 'flowview');
}

/**
 * flowview_data_gap_key - What a gap in the flows is known by: its start and
 * end.
 *
 * @param array $gap A gap, see flowview_data_gaps()
 *
 * @return string
 */
function flowview_data_gap_key(array $gap): string {
	return (int) $gap['start'] . ':' . (int) $gap['end'];
}

/**
 * flowview_data_gap_found - When the poller found each gap in the flows, as
 * it logged it, see flowview_log_data_gaps().  A gap logged before the times
 * were kept, or older than the newest FLOWVIEW_DATA_GAP_FOUND_MAX, has none.
 *
 * @return array<string, int> The time each gap was found, by flowview_data_gap_key()
 */
function flowview_data_gap_found(): array {
	$found = json_decode((string) read_config_option('flowview_data_gap_found'), true);

	return is_array($found) ? array_map('intval', array_filter($found, 'is_numeric')) : [];
}

/**
 * flowview_log_data_gaps - Log the gaps in the flows, see flowview_data_gaps(),
 * that are not logged yet, so it is known that the reports of that time are
 * incomplete, and keep when each was found, see flowview_data_gap_found().
 * Called every poller cycle.  A gap is known once the flows after it arrive,
 * and it is logged then, once.  The first cycle logs the gaps in the flows
 * that are kept, up to FLOWVIEW_DATA_GAP_LOG_MAX of the newest.
 *
 * @param array|null $counts The flows of each partition table, by name, or
 *                           null to read them
 *
 * @return int The number of gaps logged
 */
function flowview_log_data_gaps(?array $counts = null): int {
	$counts ??= flowview_partition_row_counts();

	// a partition that could not be read is not taken for an empty one, and is looked at again next cycle
	if ($counts === null) {
		return 0;
	}

	$logged = (int) read_config_option('flowview_data_gap_logged');
	$gaps   = array_values(array_filter(flowview_data_gaps($counts), fn ($gap) => $gap['end'] > $logged));

	if (!cacti_sizeof($gaps)) {
		return 0;
	}

	$skipped = cacti_sizeof($gaps) - FLOWVIEW_DATA_GAP_LOG_MAX;

	if ($skipped > 0) {
		cacti_log(sprintf('WARNING: FlowView has %d older gap(s) in its flows that are not logged one by one.  The FlowView Dashboard shows every gap.', $skipped), false, 'FLOWVIEW');
	}

	foreach (array_slice($gaps, max(0, $skipped)) as $gap) {
		$partitions = $gap['partitions'];

		cacti_log(sprintf('WARNING: FlowView stored no flows from %s to %s (%s), so reports covering that time are incomplete.  The collector was not running, or the database could not store the flows, such as when its disk was full.%s',
			date('Y-m-d H:i', $gap['start']),
			date('Y-m-d H:i', $gap['end']),
			flowview_data_gap_duration($gap),
			cacti_sizeof($partitions) ? sprintf('  Empty partitions: %d (%s%s).', cacti_sizeof($partitions), reset($partitions), cacti_sizeof($partitions) > 1 ? ' to ' . end($partitions) : '') : ''), false, 'FLOWVIEW');
	}

	set_config_option('flowview_data_gap_logged', min(time(), max(array_column($gaps, 'end'))));

	$found = flowview_data_gap_found();

	foreach ($gaps as $gap) {
		$found[flowview_data_gap_key($gap)] ??= time();
	}

	// the newest gaps, by their end, so the setting stays small
	uksort($found, fn ($a, $b) => (int) explode(':', $b)[1] <=> (int) explode(':', $a)[1]);

	set_config_option('flowview_data_gap_found', json_encode(array_slice($found, 0, FLOWVIEW_DATA_GAP_FOUND_MAX, true)));

	return cacti_sizeof($gaps);
}

/**
 * flowview_get_uncached_partitions - The cold partitions that a filter does
 * not have cached yet, with NAT or without.  What a materialization still has
 * to do, so it can be done a part at a time and be continued.
 *
 * @param int    $query_id The FlowView query
 * @param string $mode     on for NAT, off for without
 * @param array  $cold     The cold partitions, oldest first
 *
 * @return array The partitions that are not cached, oldest first
 */
function flowview_get_uncached_partitions(int $query_id, string $mode, array $cold): array {
	$key     = $mode == 'on' ? 'nat' : 'non_nat';
	$md5sums = flowview_get_filter_md5sums($query_id);

	/* without its cache keys all that can be done is to run it for everything */
	if (!cacti_sizeof($md5sums[$key])) {
		return array_values($cold);
	}

	$cached = flowview_get_cached_shard_tables($query_id, $md5sums);

	return array_values(array_diff($cold, $cached[$key]));
}

/**
 * flowview_materialize_batch_size - How many partitions a materialization
 * runs through one parallel query.  The query has to finish within the
 * Maximum Run Time, and every year of partitions can not, so it is run for a
 * part of them at a time.  A batch that did not finish is followed by a
 * smaller one.
 *
 * @param int  $current   The size of the last batch, or 0 for the first
 * @param bool $timed_out Whether the last batch did not finish
 * @param int  $threads   The number of Max Concurrent Threads
 *
 * @return int
 */
function flowview_materialize_batch_size(int $current, bool $timed_out, int $threads): int {
	if ($current <= 0) {
		return max(40, $threads * 25);
	}

	return $timed_out ? max(4, intdiv($current, 2)) : $current;
}

/**
 * flowview_get_rotated_partitions - The partitions that went cold since the
 * oldest hot partition was recorded.  That partition, and every newer one,
 * was still hot then, so what is cold of them now has just gone cold.
 *
 * @param array    $tables   The partition tables
 * @param string   $previous The oldest hot partition recorded by the previous cycle
 * @param int|null $now      The time to judge by, now when null
 *
 * @return array
 */
function flowview_get_rotated_partitions(array $tables, string $previous, ?int $now = null): array {
	$previous_key = flowview_partition_sort_key($previous);

	if ($previous_key === '') {
		return [];
	}

	return array_values(array_filter(flowview_get_cold_partitions($tables, $now), function ($table) use ($previous_key) {
		return flowview_partition_sort_key($table) >= $previous_key;
	}));
}

/**
 * flowview_get_partition_alter - What a raw partition table needs altered to
 * match the current layout: the character set, the keys and columns the
 * queries use, the ex_addr type, and the storage engine.  This is the single
 * definition used by the schema upgrade and by the materializer, so a
 * partition the upgrade has not reached yet is prepared the same way.
 *
 * Keys of $info: collation and engine of the table, has_keycol and
 * has_template_id for those columns, indexes as the names of the indexes
 * it has, and ex_addr_type as the type of the ex_addr column, or null.
 *
 * @param array  $info       What the partition table currently is
 * @param string $raw_engine The engine a partition table that has rotated uses
 *
 * @return array The alter as a string, which is empty when none is needed,
 *               and whether ex_addr has to be rewritten afterwards
 */
function flowview_get_partition_alter(array $info, string $raw_engine): array {
	$alter     = '';
	$ex_change = false;
	$indexes   = $info['indexes'] ?? [];

	if (($info['collation'] ?? '') != 'latin1_swedish_ci') {
		$alter = 'CONVERT TO CHARACTER SET latin1';
	}

	if (!empty($info['has_keycol'])) {
		$alter .= ($alter != '' ? ', ':'') . 'DROP KEY keycol';
	}

	if (empty($info['has_template_id'])) {
		$alter .= ($alter != '' ? ', ':'') . 'ADD COLUMN template_id int(11) unsigned NOT NULL default "0" AFTER listener_id';
	}

	foreach (['template_id', 'start_time', 'end_time'] as $index) {
		if (!in_array($index, $indexes, true)) {
			$alter .= ($alter != '' ? ', ':'') . "ADD INDEX $index ($index)";
		}
	}

	if (isset($info['ex_addr_type']) && stripos($info['ex_addr_type'], 'VARCHAR') === false) {
		$alter .= ($alter != '' ? ', ':'') . 'MODIFY COLUMN ex_addr VARCHAR(46) NOT NULL default ""';
		$ex_change = true;
	}

	if (!in_array('ex_addr', $indexes, true)) {
		$alter .= ($alter != '' ? ', ':'') . 'ADD INDEX ex_addr (ex_addr)';
	}

	if (($info['engine'] ?? '') != $raw_engine) {
		if ($raw_engine == 'Aria') {
			$alter .= ($alter != '' ? ',':'') . " ENGINE=$raw_engine ROW_FORMAT=page";
		} else {
			$alter .= ($alter != '' ? ',':'') . " ENGINE=$raw_engine ROW_FORMAT=Dynamic";
		}
	}

	return ['alter' => $alter, 'ex_change' => $ex_change];
}

/**
 * flowview_apply_partition_alter - Alter a raw partition table as planned by
 * flowview_get_partition_alter().
 *
 * @param string $table The raw partition table
 * @param array  $plan  The plan from flowview_get_partition_alter()
 * @param bool   $print Also show what is being altered, as well as logging it.
 *                      A script that reports it itself passes false.
 *
 * @return void
 */
function flowview_apply_partition_alter(string $table, array $plan, bool $print = true): void {
	cacti_log("Altering Table $table Using this alter " . trim($plan['alter']) . '.', $print, 'FLOWVIEW');

	flowview_db_execute('ALTER TABLE ' . $table . ' ' . $plan['alter']);

	if ($plan['ex_change']) {
		flowview_db_execute('UPDATE ' . $table . ' SET ex_addr = SUBSTRING_INDEX(ex_addr, ":", 1)');
	}
}

/**
 * flowview_get_pending_partition_alters - The partitions that still need
 * altering, looked at all at once so that a long list of partitions does not
 * mean a long list of queries.
 *
 * @param array  $tables     The raw partition tables to look at
 * @param string $raw_engine The engine a partition table that has rotated uses
 *
 * @return array The plan from flowview_get_partition_alter() of each
 *               partition that needs one, by table
 */
function flowview_get_pending_partition_alters(array $tables, string $raw_engine): array {
	if (!cacti_sizeof($tables)) {
		return [];
	}

	$info = [];

	/* when only a few partitions are asked about, only they are read */
	$names = array_values(array_filter($tables, function ($table) {
		return preg_match('/^plugin_flowview_raw_[0-9]+$/', $table) === 1;
	}));

	if (cacti_sizeof($names) && cacti_sizeof($names) <= 100) {
		$which = 'AND TABLE_NAME IN ("' . implode('", "', $names) . '")';
	} else {
		$which = 'AND TABLE_NAME LIKE "plugin_flowview_raw_%"';
	}

	foreach (flowview_db_fetch_assoc('SELECT TABLE_NAME, TABLE_COLLATION, ENGINE
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		' . $which) ?: [] as $row) {
		$info[$row['TABLE_NAME']] = [
			'collation'       => $row['TABLE_COLLATION'],
			'engine'          => $row['ENGINE'],
			'has_keycol'      => false,
			'has_template_id' => false,
			'indexes'         => [],
			'ex_addr_type'    => null,
		];
	}

	foreach (flowview_db_fetch_assoc('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		' . $which . '
		AND COLUMN_NAME IN ("keycol", "template_id", "ex_addr")') ?: [] as $row) {
		if (!isset($info[$row['TABLE_NAME']])) {
			continue;
		}

		if ($row['COLUMN_NAME'] == 'keycol') {
			$info[$row['TABLE_NAME']]['has_keycol'] = true;
		} elseif ($row['COLUMN_NAME'] == 'template_id') {
			$info[$row['TABLE_NAME']]['has_template_id'] = true;
		} else {
			$info[$row['TABLE_NAME']]['ex_addr_type'] = $row['COLUMN_TYPE'];
		}
	}

	foreach (flowview_db_fetch_assoc('SELECT DISTINCT TABLE_NAME, INDEX_NAME
		FROM information_schema.STATISTICS
		WHERE TABLE_SCHEMA = DATABASE()
		' . $which . '
		AND INDEX_NAME IN ("template_id", "start_time", "end_time", "ex_addr")') ?: [] as $row) {
		if (isset($info[$row['TABLE_NAME']])) {
			$info[$row['TABLE_NAME']]['indexes'][] = $row['INDEX_NAME'];
		}
	}

	$pending = [];

	foreach ($tables as $table) {
		if (!isset($info[$table])) {
			continue;
		}

		$plan = flowview_get_partition_alter($info[$table], $raw_engine);

		if ($plan['alter'] != '') {
			$pending[$table] = $plan;
		}
	}

	return $pending;
}

/**
 * flowview_alter_partition - Alter a raw partition table to what it should
 * be, holding a lock on the table while it does.  The plan is worked out
 * after the lock is taken, from the table as it is then, so a table that
 * another materialization, the poller or the schema upgrade altered in the
 * meantime is not altered again with a plan that is out of date.  Every
 * place that alters a partition goes through here.
 *
 * @param string        $table      The raw partition table
 * @param string        $raw_engine The engine a partition table that has rotated uses
 * @param bool          $print      Also show the alter, as well as logging it
 * @param int           $wait       How many seconds to wait for the lock
 * @param callable|null $before     Called with the plan just before it is applied
 *
 * @return string altered, current when there was nothing to do, or busy when
 *                the lock was not had in time
 */
function flowview_alter_partition(string $table, string $raw_engine, bool $print = true, int $wait = FLOWVIEW_ALTER_LOCK_WAIT, ?callable $before = null): string {
	$lock = FLOWVIEW_ALTER_LOCK . $table;

	if (!flowview_lock_acquire($lock, FLOWVIEW_LOCK_ALTER_TTL, $wait)) {
		return 'busy';
	}

	try {
		$pending = flowview_get_pending_partition_alters([$table], $raw_engine);

		if (!isset($pending[$table])) {
			return 'current';
		}

		if ($before !== null) {
			$before($pending[$table]);
		}

		flowview_apply_partition_alter($table, $pending[$table], $print);

		return 'altered';
	} finally {
		flowview_lock_release($lock);
	}
}

/**
 * flowview_get_running_partition_alters - The raw partition tables that an
 * ALTER TABLE is running on right now, other than from this connection.  A
 * query against such a table waits for the alter to finish.
 *
 * The database shows the statements of other sessions only to a user with
 * the PROCESS privilege.  FlowView's own alters are also found from the
 * process registry, where each holds a lock while it runs, so they are seen
 * without the privilege and from any Cacti host.  An alter run outside of
 * FlowView is only seen with it.
 *
 * @param array $tables The raw partition tables to look at
 *
 * @return array How many seconds each alter has been running, by table
 */
function flowview_get_running_partition_alters(array $tables): array {
	$running = flowview_get_registered_partition_alters($tables);

	if (!flowview_db_can_see_all_sessions()) {
		flowview_warn_without_process_privilege();
	}

	$processes = flowview_db_fetch_assoc('SELECT TIME, INFO
		FROM information_schema.PROCESSLIST
		WHERE ID != CONNECTION_ID()
		AND INFO LIKE "ALTER TABLE%plugin_flowview_raw_%"') ?: [];

	foreach ($processes as $process) {
		if (!preg_match('/^\s*ALTER\s+TABLE\s+(?:`?[A-Za-z0-9_]+`?\.)?`?(plugin_flowview_raw_[0-9]+)`?/i', (string) $process['INFO'], $matches)) {
			continue;
		}

		if (in_array($matches[1], $tables, true)) {
			$running[$matches[1]] = max($running[$matches[1]] ?? 0, (int) $process['TIME']);
		}
	}

	return $running;
}

/**
 * flowview_get_registered_partition_alters - The raw partition tables that
 * another FlowView process holds the alter lock of, see
 * flowview_alter_partition(), from the process registry.
 *
 * @param array $tables The raw partition tables to look at
 *
 * @return array How many seconds each lock has been held, by table
 */
function flowview_get_registered_partition_alters(array $tables): array {
	if (!cacti_sizeof($tables) || !db_table_exists('processes')) {
		return [];
	}

	$tasks = [];

	foreach ($tables as $table) {
		$tasks[flowview_lock_task(FLOWVIEW_ALTER_LOCK . $table)] = $table;
	}

	// a registration past its timeout is one the registry takes over, from a holder that is gone
	$rows = db_fetch_assoc_prepared('SELECT taskname, pid, GREATEST(0, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started)) AS age
		FROM processes
		WHERE tasktype = ?
		AND taskname IN (' . implode(', ', array_fill(0, cacti_sizeof($tasks), '?')) . ')
		AND UNIX_TIMESTAMP(started) + timeout >= UNIX_TIMESTAMP()',
		array_merge(['flowview'], array_keys($tasks)));

	$running = [];

	foreach (is_array($rows) ? $rows : [] as $row) {
		// the query asked for these tasks alone
		$table = $tasks[$row['taskname']];

		// its own alter, which it does not wait for, only when it holds that lock; another host can have the same pid
		$held = $GLOBALS['flowview_locks_held'][FLOWVIEW_ALTER_LOCK . $table] ?? null;

		if ((int) $row['pid'] === (int) getmypid() && is_array($held) && $held['pid'] === getmypid()) {
			continue;
		}

		$running[$table] = max($running[$table] ?? 0, (int) $row['age']);
	}

	return $running;
}

/**
 * flowview_db_can_see_all_sessions - Whether the FlowView database user has
 * the PROCESS privilege, without which the process list shows only its own
 * sessions.  A privilege given through a role is not seen, which only leads
 * to the warning of flowview_warn_without_process_privilege().
 *
 * @return bool
 */
function flowview_db_can_see_all_sessions(): bool {
	$user = (string) flowview_db_fetch_cell('SELECT CURRENT_USER()');
	$at   = strrpos($user, '@');

	if ($at === false) {
		return false;
	}

	$grantee = "'" . substr($user, 0, $at) . "'@'" . substr($user, $at + 1) . "'";

	return (int) flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM information_schema.USER_PRIVILEGES
		WHERE GRANTEE = ?
		AND PRIVILEGE_TYPE = ?',
		[$grantee, 'PROCESS']) > 0;
}

/**
 * flowview_warn_without_process_privilege - Say, once a day, that an ALTER
 * TABLE run outside of FlowView can not be seen.
 *
 * @return void
 */
function flowview_warn_without_process_privilege(): void {
	if (read_config_option('flowview_process_privilege_warned', true) == date('Y-m-d')) {
		return;
	}

	set_config_option('flowview_process_privilege_warned', date('Y-m-d'));

	cacti_log('WARNING: The FlowView database user does not have the PROCESS privilege, so an ALTER TABLE on a raw partition run outside of FlowView is not seen, and the materializer and the engine conversion do not wait for it.  Grant it with GRANT PROCESS ON *.* TO the user.', false, 'FLOWVIEW');
}

/**
 * flowview_get_partitions_without_nat_columns - The raw partition tables that
 * pre-date the post-NAT columns.  Queries against them still work, but have
 * no NAT data to show.
 *
 * @param array $tables The raw partition tables to look at
 *
 * @return array
 */
function flowview_get_partitions_without_nat_columns(array $tables): array {
	$with = array_column(flowview_db_fetch_assoc('SELECT TABLE_NAME
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME LIKE "plugin_flowview_raw_%"
		AND COLUMN_NAME = "post_nat_src_addr"') ?: [], 'TABLE_NAME');

	return array_values(array_diff($tables, $with));
}

/**
 * flowview_get_running_requests - The parallel query requests that have a
 * runner or shard worker registered in the process table, as db_query_<id> or
 * db_shard_<id>.  They keep going after the script that started them has
 * ended, for instance when it timed out.
 *
 * A registration counts when it is recent, or when its process is still
 * alive.  A recent one is trusted as the web server may not be able to see
 * the process of another user, and an old one is checked, as a process that
 * was killed can leave its row behind.
 *
 * @return array The cache key (md5sum_tables) of each request, by request id,
 *               which is empty for a request that no longer exists
 */
function flowview_get_running_requests(): array {
	$recent = max(60, (int) read_config_option('flowview_parallel_runlimit'));

	$processes = db_fetch_assoc_prepared('SELECT pid, taskname, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started) AS age
		FROM processes
		WHERE tasktype = ?
		AND (taskname LIKE ? OR taskname LIKE ?)',
		['flowview', 'db\_query\_%', 'db\_shard\_%']) ?: [];

	$ids = [];

	foreach ($processes as $process) {
		if (!preg_match('/^db_(?:query|shard)_([0-9]+)$/', $process['taskname'], $matches)) {
			continue;
		}

		// Cacti's cacti_process_still_running() compares the process with the caller's own script, so any other script would see a runner as gone
		if ((int) $process['age'] <= $recent || flowview_pid_state((int) $process['pid'], 'flowview_runner.php') !== 'dead') {
			$ids[(int) $matches[1]] = true;
		}
	}

	if (!cacti_sizeof($ids)) {
		return [];
	}

	$requests = flowview_db_fetch_assoc_prepared('SELECT id, md5sum_tables
		FROM parallel_database_query
		WHERE id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')',
		array_keys($ids)) ?: [];

	$running = array_fill_keys(array_keys($ids), '');

	foreach ($requests as $request) {
		$running[(int) $request['id']] = (string) $request['md5sum_tables'];
	}

	return $running;
}

/**
 * flowview_materialization_status - The materialization status of a filter.
 * What the queue is doing with it comes first: queued, running, restarting
 * after a change, or cancelling.  Otherwise it is current once every cold
 * partition is cached with NAT and without, and else failed when its last run
 * failed, or required.  The hot partition is not materialized automatically,
 * so it does not count.  A query of the filter that is running, such as one
 * started from the command line, shows it as running too.
 *
 * @param array       $cached_nat     The partitions cached for the filter with NAT
 * @param array       $cached_non_nat The partitions cached for the filter without NAT
 * @param array       $cold           The cold partitions
 * @param string|bool $queue          Its state in the queue, see flowview_mq_state(),
 *                                    or whether a query of it is running outside
 *                                    the queue, which shows only when it is not
 *                                    up to date
 *
 * @return string queued, running, restarting, cancelling, current, failed or required
 */
function flowview_materialization_status(array $cached_nat, array $cached_non_nat, array $cold, string|bool $queue): string {
	if (is_string($queue) && in_array($queue, ['queued', 'running', 'restarting', 'cancelling'], true)) {
		return $queue;
	}

	if (!cacti_sizeof(array_diff($cold, $cached_nat)) && !cacti_sizeof(array_diff($cold, $cached_non_nat))) {
		return 'current';
	}

	if ($queue === true) {
		return 'running';
	}

	return $queue === 'failed' ? 'failed' : 'required';
}

/**
 * flowview_get_colored_materialization_status - The pill for the
 * materialization status of a filter, using the same colors as the device
 * status in Cacti: down when it is required or failed, unknown while it waits
 * in the queue, recovering while it is running and up once it is up to date.
 *
 * @param string     $status  See flowview_materialization_status()
 * @param array|null $missing The partitions not materialized yet
 * @param array|null $row     Its queue row, to say when it was queued, started
 *                            and why it failed
 *
 * @return string
 */
function flowview_get_colored_materialization_status(string $status, ?array $missing = null, ?array $row = null): string {
	$tips = [];

	/* say which partitions are not materialized, when it is not up to date */
	if ($missing !== null && $status != 'current') {
		$tips[] = __('Not materialized yet, with NAT: %s, without NAT: %s.', flowview_describe_partitions($missing['nat'] ?? []), flowview_describe_partitions($missing['non_nat'] ?? []), 'flowview');
	}

	if ($row !== null) {
		if ($status == 'queued' && !empty($row['requested'])) {
			$tips[] = __('Queued at %s.', date('Y-m-d H:i:s', (int) $row['requested']), 'flowview');
		} elseif (in_array($status, ['running', 'restarting', 'cancelling'], true) && !empty($row['started'])) {
			$tips[] = __('Started at %s.', date('Y-m-d H:i:s', (int) $row['started']), 'flowview');
		}

		if ($status == 'restarting') {
			$tips[] = __('The Filter changed, so the run is being stopped and will start again under the new settings.', 'flowview');
		}

		if ($status != 'current' && (string) ($row['message'] ?? '') !== '') {
			$tips[] = (string) $row['message'];
		}
	}

	$tip = cacti_sizeof($tips) ? " title='" . html_escape(implode('  ', $tips)) . "'" : '';

	switch ($status) {
		case 'current':
			return "<span class='deviceStatus deviceUp'$tip>" . __('Up to date', 'flowview') . '</span>';
		case 'queued':
			return "<span class='deviceStatus deviceUnknown'$tip>" . __('Queued', 'flowview') . '</span>';
		case 'running':
			return "<span class='deviceStatus deviceRecovering'$tip>" . __('Running', 'flowview') . '</span>';
		case 'restarting':
			return "<span class='deviceStatus deviceRecovering'$tip>" . __('Restarting', 'flowview') . '</span>';
		case 'cancelling':
			return "<span class='deviceStatus deviceRecovering'$tip>" . __('Cancelling', 'flowview') . '</span>';
		case 'failed':
			return "<span class='deviceStatus deviceDown'$tip>" . __('Failed', 'flowview') . '</span>';
		default:
			return "<span class='deviceStatus deviceDown'$tip>" . __('Required', 'flowview') . '</span>';
	}
}

/**
 * flowview_get_missing_partitions - The cold partitions that a filter is not
 * materialized for, with NAT and without.
 *
 * @param array $cached_nat     The partitions cached for the filter with NAT
 * @param array $cached_non_nat The partitions cached for the filter without NAT
 * @param array $cold           The cold partitions
 *
 * @return array The partitions as nat and non_nat
 */
function flowview_get_missing_partitions(array $cached_nat, array $cached_non_nat, array $cold): array {
	return [
		'nat'     => array_values(array_diff($cold, $cached_nat)),
		'non_nat' => array_values(array_diff($cold, $cached_non_nat)),
	];
}

/**
 * flowview_describe_partitions - How many partitions there are and the first
 * few of them by name, for a tip.
 *
 * @param array $tables The partition tables
 * @param int   $limit  How many to name
 *
 * @return string
 */
function flowview_describe_partitions(array $tables, int $limit = 3): string {
	if (!cacti_sizeof($tables)) {
		return '0';
	}

	return cacti_sizeof($tables) . ' (' . implode(', ', array_slice($tables, 0, $limit)) . (cacti_sizeof($tables) > $limit ? ', ...' : '') . ')';
}

/**
 * flowview_get_colored_running_queries - The pill for the number of queries
 * of a filter that are running now, in the gray of a disabled device.  There
 * is none when nothing is running.
 *
 * @param int        $count   The number of queries running
 * @param array|null $by_mode How many of them are with NAT and without, as
 *                            nat and non_nat, to say so in the tip
 *
 * @return string
 */
function flowview_get_colored_running_queries(int $count, ?array $by_mode = null): string {
	if ($count < 1) {
		return '';
	}

	$tip = __esc('The number of queries of this Filter that are running now.', 'flowview');

	if ($by_mode !== null) {
		$tip .= ' ' . __esc('With NAT: %d, without NAT: %d.', $by_mode['nat'] ?? 0, $by_mode['non_nat'] ?? 0, 'flowview');
	}

	return "<span class='deviceStatus deviceDisabled' title='" . $tip . "'>" . __('Running: %s', number_format_i18n($count, 0), 'flowview') . '</span>';
}

/**
 * flowview_convert_partition_engine - Change a raw partition table that has
 * rotated to the storage engine they use.  Nothing is done while an ALTER
 * TABLE is already running on it.  Until one finishes the table still shows
 * its old engine, so without that check every poller cycle would start
 * another that waits for the first and then rebuilds the table again.
 *
 * @param string $table      The raw partition table
 * @param string $raw_engine The engine a partition table that has rotated uses
 *
 * @return bool false when an alter is already running on it
 */
function flowview_convert_partition_engine(string $table, string $raw_engine): bool {
	if (cacti_sizeof(flowview_get_running_partition_alters([$table]))) {
		return false;
	}

	/* the poller does not wait for another process altering it, and checks it again under the lock */
	$lock = FLOWVIEW_ALTER_LOCK . $table;

	if (!flowview_lock_acquire($lock, FLOWVIEW_LOCK_ALTER_TTL)) {
		return false;
	}

	try {
		$engine = flowview_db_fetch_cell_prepared('SELECT ENGINE
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = ?',
			[$table]);

		if ($engine != '' && $engine != $raw_engine) {
			flowview_db_execute("ALTER TABLE $table ENGINE=$raw_engine");
		}
	} finally {
		flowview_lock_release($lock);
	}

	return true;
}

/**
 * flowview_convert_cold_partitions - Change the raw partition tables that
 * have rotated, and are not yet using the fast engine, to it.  Every
 * partition that has rotated is looked at, not just the last few, so
 * partitions missed while the poller was not running, or while the plugin was
 * disabled, are converted as well, newest first.
 *
 * Only $limit are converted per call, as each ALTER TABLE is run in turn and
 * takes a while.  Nothing is converted while an ALTER TABLE is running on any
 * of them, so the conversions of one poller cycle never pile up on those of
 * the previous one.
 *
 * @param string $raw_engine The engine a partition table that has rotated uses
 * @param int    $limit      The most partitions to convert
 *
 * @return array The partitions that were converted
 */
function flowview_convert_cold_partitions(string $raw_engine, int $limit = 3): array {
	$cold = flowview_get_cold_partitions(flowview_get_partition_tables());

	if (!cacti_sizeof($cold) || cacti_sizeof(flowview_get_running_partition_alters($cold))) {
		return [];
	}

	$engines = [];

	foreach (flowview_db_fetch_assoc('SELECT TABLE_NAME, ENGINE
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME LIKE "plugin_flowview_raw_%"') ?: [] as $row) {
		$engines[$row['TABLE_NAME']] = $row['ENGINE'];
	}

	$converted = [];

	foreach (array_reverse($cold) as $table) {
		if (cacti_sizeof($converted) >= $limit) {
			break;
		}

		if (!isset($engines[$table]) || $engines[$table] == $raw_engine) {
			continue;
		}

		if (flowview_convert_partition_engine($table, $raw_engine)) {
			$converted[] = $table;
		}
	}

	return $converted;
}

/**
 * flowview_materialize_rotated_partitions - Called every poller cycle to
 * materialize the partitions that went cold since the previous cycle, for
 * every filter with NAT and without.  Partitions that are already
 * materialized and still accurate are skipped by the materializer itself.
 *
 * The oldest hot partition is recorded each cycle, see
 * flowview_get_cold_partitions().  The record is left alone while nothing can
 * be queued, so a later cycle picks up what was missed.  The first cycle only
 * records it, as the older partitions are materialized with
 * cli/materialize_queries.php.  A Filter that is queued or running is not
 * queued again, the partitions are added to what it does.
 *
 * @return array The partitions that were queued
 */
function flowview_materialize_rotated_partitions(): array {
	$tables = flowview_get_partition_tables();

	if (!cacti_sizeof($tables)) {
		return [];
	}

	$now      = time();
	$hot      = flowview_get_hot_partitions($tables, $now);
	$newest   = $hot[0];
	$previous = (string) read_config_option('flowview_last_hot_partition');

	if ($previous == '') {
		set_config_option('flowview_last_hot_partition', $newest);

		return [];
	}

	$rotated = flowview_get_rotated_partitions($tables, $previous, $now);

	if (!cacti_sizeof($rotated)) {
		if ($previous != $newest) {
			set_config_option('flowview_last_hot_partition', $newest);
		}

		return [];
	}

	$threads = read_config_option('flowview_parallel_threads');

	if (empty($threads) || $threads == 1) {
		return [];
	}

	$outcomes = flowview_materialize_request([], $rotated, 'normal', 'rotated');

	// a Filter that did not take the partitions has them offered again by the next cycle
	if (!cacti_sizeof($outcomes) || in_array('conflict', $outcomes, true)) {
		return [];
	}

	set_config_option('flowview_last_hot_partition', $newest);

	return $rotated;
}

/**
 * flowview_plan_filter - The cache keys (md5sum_tables) of the map queries a
 * filter runs, with NAT or without.  Nothing is run.
 *
 * @param int  $query_id        The FlowView query
 * @param bool $use_nat         Whether it is with NAT
 * @param bool $plan_invalid_ip Plan it even when a saved address is invalid
 *
 * @return array The cache keys, empty when the filter can not be planned
 */
function flowview_plan_filter(int $query_id, bool $use_nat, bool $plan_invalid_ip = false): array {
	$plan = [];
	$now  = time();

	if (run_flow_query(false, $query_id, $now, $now, true, $use_nat, $plan, $plan_invalid_ip) !== true) {
		return [];
	}

	return $plan;
}

/**
 * flowview_get_filter_md5sums - The cache keys (md5sum_tables) the parallel
 * query stores the partitions of a filter under, with NAT and without.  Some
 * reports use two map queries and so have two.  Nothing is run, they are
 * worked out from the filter.
 *
 * @param int $query_id The FlowView query to work the cache keys out for
 *
 * @return array The cache keys as nat and non_nat
 */
function flowview_get_filter_md5sums(int $query_id): array {
	// planning a filter runs its whole report setup, so a page that needs the keys more than once works them out once
	if (isset($GLOBALS['flowview_filter_md5sums'][$query_id])) {
		return $GLOBALS['flowview_filter_md5sums'][$query_id];
	}

	$md5sums = ['nat' => [], 'non_nat' => []];

	foreach (['nat' => true, 'non_nat' => false] as $mode => $use_nat) {
		$planned = flowview_plan_filter($query_id, $use_nat);

		if (cacti_sizeof($planned)) {
			$md5sums[$mode] = array_values(array_unique($planned));
		}
	}

	$GLOBALS['flowview_filter_md5sums'][$query_id] = $md5sums;

	return $md5sums;
}

/**
 * flowview_forget_filter_md5sums - Forget the cache keys worked out for a
 * filter, or for every filter, such as once a filter has been changed.
 *
 * @param int|null $query_id The FlowView query, or null for all of them
 *
 * @return void
 */
function flowview_forget_filter_md5sums(?int $query_id = null): void {
	if ($query_id === null) {
		unset($GLOBALS['flowview_filter_md5sums']);
	} else {
		unset($GLOBALS['flowview_filter_md5sums'][$query_id]);
	}
}

/**
 * flowview_filter_report_key - The report a filter is for, in the form the
 * Report selector of the report page uses, s<n> for a statistical report and
 * p<n> for a printed one.  The report is part of the cache key of the filter.
 *
 * @param array $filter The filter, with its statistics and printed columns
 *
 * @return string The report, or an empty string when the filter has none
 */
function flowview_filter_report_key(array $filter): string {
	if ((int) ($filter['statistics'] ?? 0) > 0) {
		return 's' . (int) $filter['statistics'];
	}

	if ((int) ($filter['printed'] ?? 0) > 0) {
		return 'p' . (int) $filter['printed'];
	}

	return '';
}

/**
 * flowview_get_filter_shard_keys - Every cache key (md5sum_tables) that a
 * filter, with NAT or without, stores its partitions under.
 *
 * @return array|null The keys as the array keys, or null when the filters could
 *                    not be read, or the keys of a filter that has a report
 *                    could not be worked out, as what belongs to which filter
 *                    is not known then
 */
function flowview_get_filter_shard_keys(): ?array {
	$keys    = [];
	$filters = flowview_db_fetch_assoc('SELECT *
		FROM plugin_flowview_queries');

	if ($filters === false) {
		return null;
	}

	foreach ($filters as $filter) {
		/**
		 * A Filter saved with an invalid address is not materialized, but its
		 * report still runs without that address and caches under these keys,
		 * so they are worked out here only, and never shared with the planners.
		 */
		if (flowview_filter_ip_errors($filter)) {
			$md5sums = ['nat' => [], 'non_nat' => []];

			foreach (['nat' => true, 'non_nat' => false] as $mode => $use_nat) {
				$md5sums[$mode] = array_values(array_unique(flowview_plan_filter((int) $filter['id'], $use_nat, true)));
			}
		} else {
			$md5sums = flowview_get_filter_md5sums((int) $filter['id']);
		}

		foreach (['nat', 'non_nat'] as $mode) {
			if (!cacti_sizeof($md5sums[$mode])) {
				/* a filter with no report has nothing cached */
				if (flowview_filter_report_key($filter) != '') {
					return null;
				}

				continue;
			}

			foreach ($md5sums[$mode] as $key) {
				$keys[$key] = true;
			}
		}
	}

	return $keys;
}

/**
 * flowview_get_shard_cache_summary - What is in the shard cache, told apart
 * by whether it matches a filter.  A cached partition matches when its
 * md5sum is the cache key of a filter, with NAT or without.  The rest comes
 * from queries that no filter has, such as a filter before it was changed, a
 * deleted filter, or a report with settings changed on the report page.  The
 * short lived results of the live partition are not counted.
 *
 * @return array|null matching and other, each with the number of cached
 *                    shards, and the md5sums of the other; null when the
 *                    keys of the filters are not known
 */
function flowview_get_shard_cache_summary(): ?array {
	/* the size of the results is not looked at, as that reads every cached result */
	$cached = flowview_db_fetch_assoc('SELECT md5sum, COUNT(*) AS shards
		FROM parallel_database_query_shard_cache
		WHERE map_partition != \'' . FLOWVIEW_LIVE_SHARD_MARKER . '\'
		GROUP BY md5sum') ?: [];

	$keys = flowview_get_filter_shard_keys();

	if ($keys === null) {
		return null;
	}

	$summary = [
		'matching' => ['shards' => 0],
		'other'    => ['shards' => 0, 'md5sums' => []],
	];

	foreach ($cached as $row) {
		if (isset($keys[$row['md5sum']])) {
			$summary['matching']['shards'] += (int) $row['shards'];
		} else {
			$summary['other']['shards']   += (int) $row['shards'];
			$summary['other']['md5sums'][] = $row['md5sum'];
		}
	}

	return $summary;
}

/**
 * flowview_prune_shard_cache - Remove the cached shards that match no filter.
 * Whatever matches a filter is kept, even when the filter is not materialized
 * for every partition.
 *
 * @return int|null The number of shards removed, or null when nothing was
 *                  removed because the keys of the filters are not known
 */
function flowview_prune_shard_cache(): ?int {
	$summary = flowview_get_shard_cache_summary();

	if ($summary === null) {
		return null;
	}

	foreach ($summary['other']['md5sums'] as $md5sum) {
		flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
			WHERE md5sum = ?
			AND map_partition != \'' . FLOWVIEW_LIVE_SHARD_MARKER . '\'',
			[$md5sum]);
	}

	return $summary['other']['shards'];
}

/**
 * flowview_count_running_queries - How many of the running requests are
 * queries of a filter, with NAT or without.
 *
 * @param array $md5sums The cache keys of the filter from flowview_get_filter_md5sums()
 * @param array $running The running requests from flowview_get_running_requests()
 *
 * @return int
 */
function flowview_count_running_queries(array $md5sums, array $running): int {
	$keys = array_merge($md5sums['nat'] ?? [], $md5sums['non_nat'] ?? []);

	return cacti_sizeof(array_filter($running, function ($md5sum) use ($keys) {
		return in_array($md5sum, $keys, true);
	}));
}

/**
 * flowview_count_running_queries_by_mode - How many of the running requests
 * are queries of a filter with NAT, and how many without.  A request whose
 * cache key is the same in both, as for a report that has no address to
 * translate, is counted in both.
 *
 * @param array $md5sums The cache keys of the filter from flowview_get_filter_md5sums()
 * @param array $running The running requests from flowview_get_running_requests()
 *
 * @return array The counts as nat and non_nat
 */
function flowview_count_running_queries_by_mode(array $md5sums, array $running): array {
	return [
		'nat'     => flowview_count_running_queries(['nat' => $md5sums['nat'] ?? []], $running),
		'non_nat' => flowview_count_running_queries(['non_nat' => $md5sums['non_nat'] ?? []], $running),
	];
}

/**
 * flowview_find_request_filters - The filters a running request belongs to,
 * and whether it is with NAT or without.  The process table only knows the id
 * of the request, so it is the cache key of the request that finds them.
 *
 * @param array  $filter_md5sums The cache keys from flowview_get_filter_md5sums(), by filter id
 * @param string $md5sum         The cache key of the request
 *
 * @return array The id of each filter, with whether it matches as nat and non_nat
 */
function flowview_find_request_filters(array $filter_md5sums, string $md5sum): array {
	$found = [];

	if ($md5sum === '') {
		return $found;
	}

	foreach ($filter_md5sums as $id => $md5sums) {
		$nat     = in_array($md5sum, $md5sums['nat'] ?? [], true);
		$non_nat = in_array($md5sum, $md5sums['non_nat'] ?? [], true);

		if ($nat || $non_nat) {
			$found[] = ['id' => (int) $id, 'nat' => $nat, 'non_nat' => $non_nat];
		}
	}

	return $found;
}

/**
 * flowview_get_cached_shard_tables - The partitions of a filter that are
 * stored in the parallel query cache, with NAT and without.  Some reports
 * use two map queries, and a partition only counts once every one of them is
 * cached.  Nothing is run, the cache keys are worked out from the filter.
 *
 * @param int        $query_id The FlowView query to find the cached shards of
 * @param array|null $md5sums  The cache keys of the filter when they are
 *                             already known, otherwise they are worked out
 *
 * @return array The partition tables cached as nat and non_nat
 */
function flowview_get_cached_shard_tables(int $query_id, ?array $md5sums = null): array {
	$cached = ['nat' => [], 'non_nat' => []];

	if ($md5sums === null) {
		$md5sums = flowview_get_filter_md5sums($query_id);
	}

	foreach (['nat', 'non_nat'] as $mode) {
		$keys = $md5sums[$mode] ?? [];

		if (!cacti_sizeof($keys)) {
			continue;
		}

		$tables = flowview_db_fetch_assoc_prepared('SELECT map_table
			FROM parallel_database_query_shard_cache
			WHERE md5sum IN (' . implode(', ', array_fill(0, cacti_sizeof($keys), '?')) . ')
			GROUP BY map_table, map_partition
			HAVING COUNT(DISTINCT md5sum) = ?',
			array_merge($keys, [cacti_sizeof($keys)])) ?: [];

		$cached[$mode] = array_column($tables, 'map_table');
	}

	return $cached;
}

/**
 * flowview_get_cached_shard_tables_for - flowview_get_cached_shard_tables()
 * for many filters, from a single read of the cache.
 *
 * @param array $md5sums The cache keys of each filter, by filter id, from
 *                       flowview_get_filter_md5sums()
 *
 * @return array The partition tables cached as nat and non_nat, by filter id
 */
function flowview_get_cached_shard_tables_for(array $md5sums): array {
	$cached = [];
	$keys   = [];

	foreach ($md5sums as $query_id => $filter) {
		$cached[$query_id] = ['nat' => [], 'non_nat' => []];

		foreach (['nat', 'non_nat'] as $mode) {
			foreach ($filter[$mode] ?? [] as $key) {
				$keys[$key] = true;
			}
		}
	}

	if (!cacti_sizeof($keys)) {
		return $cached;
	}

	$keys = array_keys($keys);

	// the cache keys each cached partition has, as a partition counts once every map query of a mode is cached
	$partitions = [];

	foreach (flowview_db_fetch_assoc_prepared('SELECT DISTINCT md5sum, map_table, map_partition
		FROM parallel_database_query_shard_cache
		WHERE md5sum IN (' . implode(', ', array_fill(0, cacti_sizeof($keys), '?')) . ')
		ORDER BY map_table, map_partition',
		$keys) ?: [] as $row) {
		$partitions[$row['map_table'] . "\0" . $row['map_partition']]['table']           = $row['map_table'];
		$partitions[$row['map_table'] . "\0" . $row['map_partition']]['keys'][$row['md5sum']] = true;
	}

	foreach ($md5sums as $query_id => $filter) {
		foreach (['nat', 'non_nat'] as $mode) {
			$wanted = $filter[$mode] ?? [];

			if (!cacti_sizeof($wanted)) {
				continue;
			}

			foreach ($partitions as $partition) {
				if (!cacti_sizeof(array_diff($wanted, array_keys($partition['keys'])))) {
					$cached[$query_id][$mode][] = $partition['table'];
				}
			}
		}
	}

	return $cached;
}

/**
 * parallel_database_query_request - Given a series of tables and
 * and inner (map phase) and outer (reduce phase) SQL queries,
 * create a series of shards requests to break the larger query into multiple
 * components to be used as a map reduce construct.
 * Currently, this request design does not work with classic partitioned
 * tables.  In a later version of the parallel query we will support
 * querying from a single table constructed of multiple partitions
 * so long as we can quickly find the range of partitions that need
 * to be queried for data.
 * The $stru_inner and $stru_outer have a very specific layout that follows
 * the pattern below.  The current version of the parallel query is designed
 * primarily for time related event data like syslog, and netflow data.
 * any other Time Series data requests would benefit from this API as the
 * speedups are almost linear.
 * The $stru_inner syntax is as follows and documented on the right
 * $stru_inner = array(
 * 'sql_query'        => $sql_inner,         // The SQL query using prepared format WHERE a = ?
 * 'sql_where'        => $sql_where,         // The SQL where for the query separated from the sql_query
 * 'sql_range'        => $sql_range,         // The SQL where of the query that includes the time range
 * 'sql_having'       => '',                 // Optional - The SQL having clause to apply
 * 'sql_order'        => '',                 // Optional - The SQL order to apply
 * 'sql_limit'        => '',                 // Optional - The SQL limit to apply
 * 'sql_groupby'      => $sql_inner_groupby, // The SQL Group By to apply
 * 'sql_params'       => $sql_params,        // An array of SQL prepared parameters
 * 'sql_range_params' => $sql_range_params,  // An array of SQL range parameters
 * 'sql_start_time'   => $start,             // The start time of the query for table reduction
 * 'sql_end_time'     => $end                // The end time of the query for table reduction
 * The $stru_outer syntax is below.  You will notice that the time dimension is removed here, but
 * much of the other attributes are intact and have the same meanings as above.
 * $stru_outer = array(
 * 'sql_query'        => $sql_outer,
 * 'sql_where'        => '',
 * 'sql_having'       => $sql_having,
 * 'sql_groupby'      => $sql_groupby,
 * 'sql_order'        => $sql_order,
 * 'sql_limit'        => $sql_limit,
 * 'sql_params'       => []
 *
 * @param mixed $tables
 * @param mixed $stru_inner
 * @param mixed $stru_outer
 *
 * @return mixed
 */
function parallel_database_query_request($tables, $stru_inner, $stru_outer) {
	$save = [];

	if (isset($_SESSION['sess_user_id'])) {
		$user_id = $_SESSION['sess_user_id'];
	} else {
		$user_id = 0;
	}

	/**
	 * Prepare the inner SQL for md5sum calculations.  We have two
	 * md5's, one for the query itself, and another for the tables
	 * that match the query criteria without the time range.
	 *
	 * This ensures that if there is a time range that is in scope
	 * and the data has already been cached, for that exact query
	 * we don't have to re-cache the data.
	 */
	$map_range        = $stru_inner['sql_range'];
	$map_range_params = $stru_inner['sql_range_params'];
	$sql_start_time   = $stru_inner['sql_start_time'];
	$sql_end_time     = $stru_inner['sql_end_time'];
	$md5_array        = [$stru_inner, $stru_outer];
	$query_md5        = md5((string) json_encode($md5_array));

	$reduce_query = json_encode($stru_outer);
	$map_query    = parallel_database_query_map_query($stru_inner);

	$table_md5 = md5($map_query);

	/**
	 * Make sure you make the requests per user. The caching
	 * will still work at the md5sum_table level to isolate
	 * individual requests.
	 */
	$request_id = flowview_db_fetch_cell_prepared('SELECT id
		FROM parallel_database_query
		WHERE md5sum = ?
		AND user_id = ?',
		[$query_md5, $user_id]);

	/* a request left over from a query that timed out would be waited on for nothing */
	if (!empty($request_id) && flowview_discard_abandoned_request((int) $request_id)) {
		$request_id = 0;
	}

	/* a materialization has to run the shards, not be given the result of an earlier request */
	if (!empty($request_id) && !empty($GLOBALS['flowview_fresh_requests']) && flowview_discard_completed_request((int) $request_id)) {
		$request_id = 0;
	}
	$time_to_live = read_config_option('flowview_parallel_time_to_live');

	if (empty($time_to_live)) {
		set_config_option('flowview_parallel_time_to_live', 21600);
		$time_to_live = 21600;
	}

	if (empty($request_id)) {
		$save['id']               = 0;
		$save['md5sum']           = $query_md5;
		$save['md5sum_tables']    = $table_md5;
		$save['user_id']          = $user_id;
		$save['total_shards']     = cacti_sizeof($tables);
		$save['map_query']        = $map_query;
		$save['map_range']        = $stru_inner['sql_range'];
		$save['map_range_params'] = json_encode($stru_inner['sql_range_params']);
		$save['reduce_query']     = $reduce_query;
		$save['created']          = date('Y-m-d H:i:s');
		$save['time_to_live']     = time() + $time_to_live;

		$request_id = flowview_sql_save($save, 'parallel_database_query');

		$base_table = '';

		foreach($tables as $table => $details) {
			$base_table = $table;
			break;
		}

		$table_name = parallel_database_query_create_reduce_table($request_id, $stru_inner['sql_query'], $base_table);

		flowview_db_execute_prepared('UPDATE parallel_database_query
			SET map_table = ?
			WHERE id = ?',
			[$table_name, $request_id]);

		$start = $sql_start_time;
		$end   = $sql_end_time;
		$index = 0;
		$hot   = array_flip(flowview_get_hot_partitions(flowview_get_partition_tables()));

		foreach($tables as $table => $details) {
			$live = isset($hot[$table]);

			if (!empty($details['min_date'])) {
				$start_time = strtotime($details['min_date']);
			} else {
				$start_time = flowview_table_name_to_time($table, 'start_time');
			}

			if (!empty($details['max_date'])) {
				$end_time = strtotime($details['max_date']);
			} else {
				$end_time = flowview_table_name_to_time($table, 'end_time');
			}

			$fsql_where  = '';
			$fsql_params = [];

			$full_scan = flowview_is_full_scan($start, $end, $start_time, $end_time, $live);

			// kept bounds may predate a late flow, so they are read again before the shard is cached as the whole partition
			if ($full_scan && isset($details['fresh']) && !$details['fresh']) {
				$details    = array_merge($details, flowview_partition_bounds($table, true, true));
				$start_time = strtotime($details['min_date'] ?? '') ?: $start_time;
				$end_time   = strtotime($details['max_date'] ?? '') ?: $end_time;
				$full_scan  = flowview_is_full_scan($start, $end, $start_time, $end_time, $live);
			}

			/**
			 * A whole partition keeps the time range as well.  It selects every
			 * flow of the partition, so the result is the same, but a flow that
			 * arrives past the range before a worker runs is still left out.
			 * The cache key does not include the range.
			 */
			$fsql_where  = $stru_inner['sql_where'] . ($stru_inner['sql_where'] != '' ? ' AND ':'WHERE ') . $stru_inner['sql_range'];
			$fsql_params = array_merge($stru_inner['sql_params'], $stru_inner['sql_range_params']);

			// Apply the same per-table NAT-column rewrite as the serial
			// path (issue#110) so a shard against a pre-upgrade partition
			// doesn't reference missing post_nat_* columns.
			$safe_sql_query   = flowview_nat_safe_sql($stru_inner['sql_query'], $table);
			$safe_fsql_where  = flowview_nat_safe_sql($fsql_where, $table);
			$safe_sql_groupby = isset($stru_inner['sql_groupby']) ? flowview_nat_safe_sql($stru_inner['sql_groupby'], $table) : '';

			$map_query  = $safe_sql_query;
			$map_query .= " FROM $table";
			$map_query .= ($safe_fsql_where != '' ? ' ' . $safe_fsql_where:'');
			$map_query .= ($safe_sql_groupby != '' ? ' ' . $safe_sql_groupby:'');
			$map_query .= (isset($stru_inner['sql_having'])  ? ' ' . $stru_inner['sql_having']:'');
			$map_query .= (isset($stru_inner['sql_order'])   ? ' ' . $stru_inner['sql_order']:'');
			$map_query .= (isset($stru_inner['sql_limit'])   ? ' ' . $stru_inner['sql_limit']:'');

			flowview_db_execute_prepared('INSERT INTO parallel_database_query_shard
				(query_id, shard_id, full_scan, map_table, map_partition, map_query, map_params)
				VALUES (?, ?, ?, ?, ?, ?, ?)',
				array(
					$request_id,
					$index,
					$full_scan ? '1':'0',
					$details['table_name'],
					($live && !$full_scan) ? FLOWVIEW_LIVE_SHARD_MARKER : $details['table_partition'],
					$map_query,
					json_encode($fsql_params)
				)
			);

			$index++;
		}
	}

	flowview_track_request((int) $request_id);

	return $request_id;
}

/**
 * flowview_discard_abandoned_request - Remove a parallel query request that
 * was started and then abandoned.  When a query reaches the Maximum Run Time
 * its shards and processes are cleaned up, but the request itself stays as
 * scheduled.  As a request is reused for the same query and range, the next
 * run would find it, see it is not pending, start nothing and wait for the
 * Maximum Run Time again, for as long as the request lasts.
 *
 * A request is abandoned when it is not finished, nothing is running it, and
 * it is old enough that a runner would have registered by now.
 *
 * @param int $request_id
 *
 * @return bool Whether it was abandoned and was removed
 */
function flowview_discard_abandoned_request(int $request_id): bool {
	$request = flowview_db_fetch_row_prepared('SELECT status, created
		FROM parallel_database_query
		WHERE id = ?',
		[$request_id]);

	if (!cacti_sizeof($request) || $request['status'] == 'complete') {
		return false;
	}

	// a request whose scans failed is run again, not handed back
	if ($request['status'] == 'failed') {
		parallel_database_query_cleanup($request_id, true);

		return true;
	}

	$created = strtotime((string) $request['created']);

	if ($created === false || time() - $created < FLOWVIEW_ABANDONED_REQUEST_AGE) {
		return false;
	}

	if (array_key_exists($request_id, flowview_get_running_requests())) {
		return false;
	}

	parallel_database_query_cleanup($request_id, true);

	return true;
}

/**
 * flowview_discard_completed_request - Remove a parallel query request that
 * has finished, so the same query is run again.  A request is reused for the
 * same query and range until it expires, and a finished one is never run
 * again, it only hands back its result.  That result does not mean the cached
 * shards are there: they may have been pruned, or removed because the
 * partition changed.  A request that is still running is left alone, as
 * another process is using it.
 *
 * @param int $request_id
 *
 * @return bool Whether it was finished and was removed
 */
function flowview_discard_completed_request(int $request_id): bool {
	$status = flowview_db_fetch_cell_prepared('SELECT status
		FROM parallel_database_query
		WHERE id = ?',
		[$request_id]);

	if ($status != 'complete') {
		return false;
	}

	parallel_database_query_cleanup($request_id, true);

	return true;
}

/**
 * flowview_track_request - Remember a parallel query request this process
 * made and has not cleaned up, so a script that is told to stop can cancel
 * it.  It is forgotten by parallel_database_query_cleanup().
 *
 * @param int $request_id
 *
 * @return void
 */
function flowview_track_request(int $request_id): void {
	$GLOBALS['flowview_requests_in_flight'][$request_id] = $request_id;
	$GLOBALS['flowview_requests_made'][$request_id]      = $request_id;
}

/**
 * flowview_requests_complete - Whether parallel query requests were made and
 * every one of them finished.  A report without rows is not returned, as with
 * one of only empty partitions, so this tells it apart from one that failed.
 *
 * @param array $request_ids
 *
 * @return bool
 */
function flowview_requests_complete(array $request_ids): bool {
	$ids = array_values(array_unique(array_filter(array_map('intval', $request_ids), fn ($id) => $id > 0)));

	if (!cacti_sizeof($ids)) {
		return false;
	}

	$complete = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM parallel_database_query
		WHERE status = ?
		AND id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')',
		array_merge(['complete'], $ids));

	return (int) $complete === cacti_sizeof($ids);
}

/**
 * flowview_cancel_requests_in_flight - Cancel the parallel query requests
 * this process made that are not finished.  The runner and shard workers are
 * told to stop, which unregisters them from the process table, and the request
 * and its tables are removed.  Meant for a signal handler.
 *
 * @return array The requests that were cancelled
 */
function flowview_cancel_requests_in_flight(): array {
	$requests = array_values($GLOBALS['flowview_requests_in_flight'] ?? []);

	foreach ($requests as $request_id) {
		parallel_database_query_cleanup($request_id, true);
	}

	return $requests;
}

/**
 * flowview_parallel_timeout_message - The message for a parallel query that
 * did not finish within the Maximum Run Time, worded for the Cacti log and
 * for a script.
 *
 * @param int $seconds The Maximum Run Time in seconds
 *
 * @return string
 */
function flowview_parallel_timeout_message(int $seconds): string {
	return __('ERROR: The Parallel Query did not finish within the Maximum Run Time of %d seconds.  Check the Maximum Run Time under the FlowView Settings, and that the database is not busy with another operation such as an ALTER TABLE.', $seconds, 'flowview');
}

/**
 * flowview_report_parallel_timeout - Log that a parallel query did not finish
 * within the Maximum Run Time, and say so.  The web page shows the message in
 * the browser, a script has no browser to run it, so it is printed.
 *
 * @param int  $seconds The Maximum Run Time
 * @param bool $web     Whether this is a web request
 *
 * @return void
 */
function flowview_report_parallel_timeout(int $seconds, bool $web): void {
	$timeout_message = flowview_parallel_timeout_message($seconds);

	cacti_log($timeout_message, false, 'FLOWVIEW');

	if ($web) {
		raise_message_javascript('parallel_query_timeout', __('The Parallel Query Timed Out.  Please contact your administrator', 'flowview'), $timeout_message, MESSAGE_LEVEL_ERROR);
	} else {
		print $timeout_message . PHP_EOL;

		$GLOBALS['flowview_error_reported'] = true;
	}
}

/**
 * parallel_database_query_is_running - Checks to see if an existing parallel
 * database query is currently running and return a true of false.  This prevents
 * multiple simultaneouls run requests from polluting the output.
 *
 * @param mixed $request_id
 *
 * @return bool
 */
function parallel_database_query_is_running($request_id): bool {
	$status = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM parallel_database_query
		WHERE id = ?
		AND status NOT IN (?, ?)',
		[$request_id, 'complete', 'failed']);

	if ($status != 0) {
		return true;
	} else {
		return false;
	}
}

/**
 * parallel_database_query_run - Runs a parallel query by calling the flowview_running.php
 * in background.  If the data is already cached, then the number of pending request
 * will be zero and the flowview_runner.php will not be called and the results will
 * be pulled from the parallel_database_query tabbles 'results' column.
 * where it takes multiple requests to form a proper UNION of data
 * there will be more than one request.
 *
 * @param mixed $requests
 *
 * @return mixed
 */
function parallel_database_query_run($requests) {
	global $config, $debug;

	$php      = read_config_option('path_php_binary');
	$redirect = '';

	foreach($requests as $request_id) {
		$pending = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
			FROM parallel_database_query
			WHERE id = ?
			AND status = ?',
			[$request_id, 'pending']);

		if ($pending > 0) {
			/* prime the table to prevent multiple runs */
			flowview_db_execute_prepared('UPDATE parallel_database_query
				SET status = ?
				WHERE id = ?',
				['scheduled', $request_id]);

			db_debug('Launching FlowView Database Query Process ' . $request_id);

			cacti_log('NOTE: Launching FlowView Database Query Process ' . $request_id, false, 'BOOST', POLLER_VERBOSITY_MEDIUM);

			exec_background($php, flowview_runner_arguments($config['base_path'], (int) $request_id, null, (bool) $debug), $redirect);
		} else {
			db_debug('Not Launching FlowView Database Query Process ' . $request_id . ' as it has already completed or is running.');
		}
	}

	$max_time = read_config_option('flowview_parallel_runlimit');

	$start = time();
	$total_time = 0;

	while ($total_time < $max_time) {
		$running = flowview_db_fetch_cell('SELECT COUNT(*)
			FROM parallel_database_query
			WHERE ID IN(' . implode(', ', $requests) . ')
			AND status NOT IN ("complete", "failed")');

		if ($running == 0) {
			break;
		}

		usleep(5000);

		$total_time = time() - $start;
	}

	if ($total_time >= $max_time) {
		$web = defined('CACTI_WEB') && CACTI_WEB;

		flowview_report_parallel_timeout((int) $max_time, $web);

		foreach($requests as $request_id) {
			parallel_database_query_cleanup($request_id);
			flowview_db_execute_prepared('UPDATE parallel_database_query
				SET status = ?
				WHERE id = ? AND status = ?',
				['failed', $request_id, 'scheduled']);
		}

		flowview_exit($web ? 0 : 1);
	}

	if (cacti_sizeof($requests) == 1) {
		$results = json_decode(flowview_db_fetch_cell_prepared('SELECT results
			FROM parallel_database_query
			WHERE id = ?',
			[$requests[0]]), true);
	} else {
		$reduce_query = flowview_db_fetch_cell_prepared('SELECT reduce_query
			FROM parallel_database_query
			WHERE id = ?',
			[$requests[0]]);

		$tables = array_rekey(
			flowview_db_fetch_assoc('SELECT map_table, map_create, results
				FROM parallel_database_query
				WHERE id IN(' . implode(', ', $requests) . ')'),
			'map_table', ['map_create', 'results']
		);

		if ($reduce_query != '' && cacti_sizeof($tables)) {
			$i = 0;
			$temp_table = '';

			foreach($tables as $table => $data) {
				if ($i == 0) {
					$temp_table = 'parallel_database_query_temp_' . time();

					$create = str_replace($table, $temp_table, $data['map_create']);
					$create = str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $create);

					flowview_db_execute($create);
				}

				$results = json_decode($data['results'], true);

				if (cacti_sizeof($results)) {
					$sql     = [];
					$columns = array_keys($results[0]);

					$sql_prefix = "INSERT INTO $temp_table (";
					foreach($columns as $index => $column) {
						$sql_prefix .= ($index == 0 ? '':', ') . '`' . $column . '`';
					}

					$sql_prefix .= ') VALUES ';

					foreach($results as $row) {
						$sql_string = '';

						foreach($columns as $index => $column) {
							if ($column == 'src_addr' || $column == 'dst_addr') {
								$sql_string .= ($index == 0 ? '':', ') . 'INET6_ATON(' . db_qstr($row[$column]) . ')';
							} else {
								$sql_string .= ($index == 0 ? '':', ') . db_qstr($row[$column]);
							}
						}

						$sql[] = '(' . $sql_string . ')';
					}

					//cacti_log($sql_prefix . implode(', ', $sql));

					/* insert entries into the intermediary table */
					flowview_db_execute($sql_prefix . implode(', ', $sql));
				}

				$i++;
			}

			$query = json_decode($reduce_query, true);

			$final_query = "{$query['sql_query']}
				FROM $temp_table
				{$query['sql_where']}
				{$query['sql_groupby']}
				{$query['sql_having']}
				{$query['sql_order']}
				{$query['sql_limit']}";

			//cacti_log($final_query);

			$results = flowview_db_fetch_assoc_prepared($final_query, $query['sql_params']);

			//cacti_log(json_encode($results));

			flowview_db_execute("DROP TEMPORARY TABLE IF EXISTS $temp_table");
		} else {
			$results = [];
		}
	}

	foreach($requests as $request_id) {
		parallel_database_query_cleanup($request_id);
	}

	return $results;
}

/**
 * parallel_database_query_create_reduce_table - Based upon the request ID and the
 * base table as well as the query parameters, construct a valid temporary table
 * to hold the map query results that will be reduced in a subsequent step.
 * This function is pretty simplistic at this point in time.  It assumes that
 * the map query has aliases for all the columns and those aliases should match
 * the names in the base table provided as the third parameter.  With that
 * it will create a table to hold the map data using that structure.
 * This is a rather simplistic approach.  In a future release, we will look
 * both at the base table, but also we will look at the consolidation functions
 * that the user has requested, for example SUM(), MIN(), MAX() can retain
 * the column type of the underlying table, but a AVG() or STDDEV() consolidation
 * functions should always be converted to a float.  This can also be done
 * with a CAST() function call in the reduce phase, but it would be convenient
 * to do this automatically in this function.
 *
 * @param mixed $request_id
 * @param mixed $sql_query
 * @param mixed $table
 *
 * @return mixed
 */
function parallel_database_query_create_reduce_table($request_id, $sql_query, $table) {
	$table_name = "parallel_database_query_map_$request_id";

	$sql_create = "CREATE TABLE IF NOT EXISTS $table_name (";
	$sql_query  = str_replace(["\n", "\t"], [' ', ''], $sql_query);

	/* get the columns from the base table */
	$columns = array_rekey(
		flowview_db_fetch_assoc_prepared('SELECT *
			FROM INFORMATION_SCHEMA.COLUMNS
			WHERE table_name = ?',
			[$table]),
		'COLUMN_NAME', ['DATA_TYPE', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT']
	);

	$raw_engine = get_set_default_fast_engine();

	/* simple tokenization of the SQL query */
	$column_data = explode(',', $sql_query);
	$i = 0;
	foreach($column_data as $c) {
		$parts   = explode(' ', $c);
		$colname = end($parts);

		if (isset($columns[$colname])) {
			$sql_create .= ($i > 0 != '' ? ', ':'') .
				'`' . $colname . '` ' .
				$columns[$colname]['COLUMN_TYPE'] .
				($columns[$colname]['IS_NULLABLE'] == 'NO' ? ' NOT NULL ':'') .
				($columns[$colname]['COLUMN_DEFAULT'] != '' ? ' DEFAULT ' . $columns[$colname]['COLUMN_DEFAULT']:'');
		} else {
			$found = false;

			foreach($columns as $column => $attrib) {
				if (stripos($c, $column) !== false) {
					$sql_create .= ($i > 0 != '' ? ', ':'') .
						'`' . $colname . '` ' .
						$attrib['COLUMN_TYPE'] .
						($attrib['IS_NULLABLE'] == 'NO' ? ' NOT NULL ':'') .
						($attrib['COLUMN_DEFAULT'] != '' ? ' DEFAULT ' . $attrib['COLUMN_DEFAULT']:'');

					$found = true;
					break;
				}
			}

			if (!$found) {
				$sql_create .= ($i > 0 != '' ? ', ':'') .
					'`' . $colname . '` bigint unsigned NOT NULL default "0"';
			}
		}

		$i++;
	}

	if ($raw_engine == 'Aria') {
		$sql_create .= ') ENGINE=Aria ROW_FORMAT=PAGE COMMENT="Holds Parallel Query Results"';
	} else {
		$sql_create .= ") ENGINE=$raw_engine ROW_FORMAT=Dynamic COMMENT='Holds Parallel Query Results'";
	}

	flowview_db_execute($sql_create);

	flowview_db_execute_prepared('UPDATE parallel_database_query
		SET map_create = ?
		WHERE id = ?',
		[$sql_create, $request_id]);

	return $table_name;
}

/**
 * @return void
 */
function parallel_database_query_expire(): void {
	$ttl = read_config_option('flowview_parallel_time_to_live');

	flowview_live_shard_expire();

	if (empty($ttl)) {
		set_config_option('flowview_parallel_time_to_live', '21600');
		$ttl = 21600;
	}

	$expired_queries = flowview_db_fetch_assoc_prepared('SELECT id
		FROM parallel_database_query
		WHERE UNIX_TIMESTAMP()-? > time_to_live', [$ttl]);

	if (cacti_sizeof($expired_queries)) {
		foreach($expired_queries as $q) {
			flowview_debug("Expiring Table for Parallel Query Request {$q['id']}");
			cacti_log("Expiring Table for Parallel Query Request {$q['id']}", false, 'FLOWVIEW');

			parallel_database_query_cleanup($q['id'], true);
		}
	}
}

/**
 * @param mixed $request_id
 * @param bool $remove
 *
 * @return void
 */
function parallel_database_query_cleanup($request_id, bool $remove = false): void {
	unset($GLOBALS['flowview_requests_in_flight'][(int) $request_id]);

	$table = flowview_db_fetch_cell_prepared('SELECT map_table
		FROM parallel_database_query
		WHERE id = ?',
		[$request_id]);

	if ($table != '') {
		flowview_db_execute_prepared("DROP TABLE IF EXISTS $table");
	}

	$shards = flowview_db_fetch_assoc_prepared('SELECT *
		FROM parallel_database_query_shard
		WHERE query_id = ?',
		[$request_id]);

	flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard
		WHERE query_id = ?',
		[$request_id]);

	/* the runner and its shard workers register as db_query_<id> and db_shard_<id> */
	$processes = db_fetch_assoc_prepared('SELECT *
		FROM processes WHERE tasktype = ?
		AND taskname IN (?, ?)',
		['flowview', "db_query_{$request_id}", "db_shard_{$request_id}"]);

	if (cacti_sizeof($processes)) {
		foreach($processes as $p) {
			flowview_signal_process((int) $p['pid'], 'SIGTERM');

			db_execute_prepared('DELETE FROM processes
				WHERE pid = ?',
				[$p['pid']]);
		}
	}

	if ($remove) {
		flowview_db_execute_prepared('DELETE FROM parallel_database_query
			WHERE id = ?',
			[$request_id]);
	}
}

/**
 * flowview_signal_number - The number of a signal.  The SIG constants only
 * exist when the pcntl extension is loaded, which it is not for the web
 * server, so using one there is a fatal error.  The numbers are those of
 * Linux.
 *
 * @param string $signal SIGTERM, SIGKILL or SIGINT
 *
 * @return int
 */
function flowview_signal_number(string $signal): int {
	if (defined($signal)) {
		return (int) constant($signal);
	}

	$numbers = ['SIGHUP' => 1, 'SIGINT' => 2, 'SIGKILL' => 9, 'SIGTERM' => 15];

	return $numbers[$signal] ?? 15;
}

/**
 * flowview_signal_process - Send a signal to a process, from a script or from
 * the web server.  A process of another user can not be signalled from the web
 * server, which is not an error here.
 *
 * @param int    $pid    The process
 * @param string $signal SIGTERM, SIGKILL, SIGINT or SIGHUP
 *
 * @return bool Whether the signal was sent
 */
function flowview_signal_process(int $pid, string $signal = 'SIGTERM'): bool {
	if ($pid <= 0 || !function_exists('posix_kill')) {
		return false;
	}

	return posix_kill($pid, flowview_signal_number($signal));
}

/**
 * @param mixed $query_id
 *
 * @return void
 */
function parallel_database_query_cancel($query_id): void {
	$processes = db_fetch_assoc_prepared('SELECT *
		FROM processes
		WHERE tasktype = ?
		AND (taskname LIKE ? OR taskname LIKE ?)',
		['flowview', 'db_query_' . $query_id, 'db_shard_' . $query_id]);

	if (cacti_sizeof($processes)) {
		foreach($processes as $p) {
			cacti_log("WARNING: Killing FlowView Query Process with Task Name:{$p['taskname']} and PID:{$p['pid']}", false, 'FLOWVIEW');

			flowview_signal_process((int) $p['pid'], 'SIGKILL');

			db_execute_prepared('DELETE FROM processes WHERE id = ?', [$p['id']]);
		}
	}

	/* remove data for query */
	flowview_db_execute_prepared("DROP TABLE IF EXISTS parallel_database_query_map_$query_id");
	flowview_db_execute_prepared("DELETE FROM parallel_database_query_shard
		WHERE query_id = ?",
		[$query_id]);
}

/**
 * Kills the shard workers of a query, leaving the parent runner, which
 * calls this, alive to exit cleanly.
 *
 * @param mixed $query_id
 *
 * @return void
 */
function parallel_database_shard_cancel($query_id): void {
	$processes = db_fetch_assoc_prepared('SELECT *
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?',
		['flowview', 'db_shard_' . $query_id]);

	if (!cacti_sizeof($processes)) {
		return;
	}

	foreach($processes as $p) {
		cacti_log("WARNING: Killing FlowView Shard Process with Task Name:{$p['taskname']} and PID:{$p['pid']}", false, 'FLOWVIEW');

		flowview_signal_process((int) $p['pid'], 'SIGKILL');

		db_execute_prepared('DELETE FROM processes WHERE id = ?', [$p['id']]);
	}
}

/**
 * @param mixed $query_id
 *
 * @return mixed
 */
function parallel_database_parent_runner($query_id) {
	db_debug("Query $query_id started");

	/**
	 * If the query has already started, lets wait for
	 * it to complete first.
	 */
	$status = flowview_db_fetch_cell_prepared('SELECT status
		FROM parallel_database_query
		WHERE id = ?',
		[$query_id]);

	$max_runtime = read_config_option('flowview_parallel_runlimit');

	if ($status != 'scheduled') {
		$start = time();

		while (parallel_database_query_is_running($query_id)) {
			sleep(1);
			$nowtime = time();

			if ($nowtime - $start > $max_runtime) {
				parallel_database_query_cancel($query_id);
				break;
			}
		}
	}

	/**
	 * first get the number of threads from the database settings table
	 * then get the query information from the database.
	 */
	$threads = read_config_option('flowview_parallel_threads');

	$query   = flowview_db_fetch_row_prepared('SELECT *
		FROM parallel_database_query
		WHERE id = ?',
		[$query_id]);

	$shards  = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM parallel_database_query_shard
		WHERE query_id = ?',
		[$query_id]);

	$tables = array_rekey(
		flowview_db_fetch_assoc_prepared('SELECT map_table
			FROM parallel_database_query_shard
			WHERE query_id = ?',
			[$query_id]),
		'map_table', 'map_table'
	);

	if (!is_array($query) || !cacti_sizeof($query)) {
		return [
			'threads'     => 0,
			'shards'      => 0,
			'cached'      => 0,
			'total_size'  => 0,
			'cached_size' => 0
		];
	}

	$map_range = json_decode((string) $query['map_range_params'], true);

	if (!is_array($map_range) || !isset($map_range[0], $map_range[1])) {
		$map_range = [0, 0];
	}

	$cached_tables = array_rekey(
		flowview_db_fetch_assoc_prepared('SELECT map_table
			FROM parallel_database_query_shard_cache
			WHERE md5sum = ?
			AND min_date BETWEEN ? AND ?
			AND max_date BETWEEN ? AND ?',
			[
				$query['md5sum_tables'],
				$map_range[0],
				$map_range[1],
				$map_range[0],
				$map_range[1],
			]
		),
		'map_table', 'map_table'
	);

	if (cacti_sizeof($tables)) {
		$total_size = flowview_db_fetch_cell('SELECT SUM(data_length+index_length)
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME IN ("' . implode('","', $tables) . '")');
	} else {
		$total_size = 0;
	}

	if (cacti_sizeof($cached_tables)) {
		$cached_size = flowview_db_fetch_cell('SELECT SUM(data_length+index_length)
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME IN ("' . implode('","', $cached_tables) . '")');
	} else {
		$cached_size = 0;
	}

	$total_size  = (float) $total_size / (1000 * 1000 * 1000);
	$cached_size = (float) $cached_size / (1000 * 1000 * 1000);

	$running = 0;
	$start   = microtime(true);

	$stats = [
		'threads'     => 0,
		'shards'      => 0,
		'cached'      => 0,
		'total_size'  => 0,
		'cached_size' => 0
	];

	/* a shard worker that dies without finishing must not hang the parent forever */
	$max_wait = (int) $max_runtime > 0 ? (int) $max_runtime : 300;

	if (cacti_sizeof($query)) {
		$finished = $query['finished_shards'];
		$total    = $query['total_shards'];
		$table    = $query['map_table'];

		while (true) {
			$running = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
				FROM parallel_database_query_shard
				WHERE query_id = ?
				AND status = "running"',
				[$query_id]);

			flowview_launch_workers($query_id, $threads, $running);

			usleep(5000);

			$notfinished = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
				FROM parallel_database_query_shard
				WHERE query_id = ?
				AND status NOT IN ("finished", "failed")',
				[$query_id]);

			if ($notfinished == 0) {
				break;
			}

			if (microtime(true) - $start > $max_wait) {
				cacti_log(sprintf('WARNING: FlowView Query %s did not finish its shards within %d seconds, stopping its shard workers', $query_id, $max_wait), false, 'FLOWVIEW');

				parallel_database_shard_cancel($query_id);
				flowview_db_execute_prepared('UPDATE parallel_database_query
					SET status = ?
					WHERE id = ? AND status = ?',
					['failed', $query_id, 'scheduled']);

				return $stats;
			}
		}

		$stru_outer = json_decode($query['reduce_query'], true);

		$reduce_query = $stru_outer['sql_query'];
		$reduce_query .= " FROM $table";
		$reduce_query .= (isset($stru_outer['sql_where'])   ? ' ' . $stru_outer['sql_where']:'');
		$reduce_query .= (isset($stru_outer['sql_groupby']) ? ' ' . $stru_outer['sql_groupby']:'');
		$reduce_query .= (isset($stru_outer['sql_having'])  ? ' ' . $stru_outer['sql_having']:'');
		$reduce_query .= (isset($stru_outer['sql_order'])   ? ' ' . $stru_outer['sql_order']:'');
		$reduce_query .= (isset($stru_outer['sql_limit'])   ? ' ' . $stru_outer['sql_limit']:'');

		$data = flowview_db_fetch_assoc_prepared($reduce_query, $stru_outer['sql_params']);

		$failed = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
			FROM parallel_database_query_shard
			WHERE query_id = ?
			AND status = "failed"',
			[$query_id]);

		// the result is kept as it was, but a request whose scans or reduce failed is failed, so it is not taken for an empty one and not reused
		flowview_db_execute_prepared('UPDATE parallel_database_query
			SET results = ?, status = ?
			WHERE id = ?',
			array(json_encode($data), ($data === false || $failed > 0) ? 'failed' : 'complete', $query_id));

		flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard
			WHERE query_id = ?',
			[$query_id]);

		$cached = flowview_db_fetch_cell_prepared('SELECT cached_shards
			FROM parallel_database_query
			WHERE id = ?',
			[$query_id]);

		db_debug("Query $query_id finished");

		$stats = [
			'threads'     => $threads,
			'shards'      => $shards,
			'cached'      => $cached,
			'total_size'  => $total_size,
			'cached_size' => $cached_size
		];
	}

	return $stats;
}

/**
 * @param mixed $query_id
 * @param mixed $shard_id
 *
 * @return void
 */
function parallel_database_child_runner($query_id, $shard_id): void {
	db_debug(sprintf('Starting Shard Query ID:%s and Shard ID:%s', $query_id, $shard_id));

	if (read_config_option('flowview_use_maxscale') == 'on') {
		$max_cnn = flowview_connect(true);
	} else {
		$max_cnn = false;
	}

	$query = flowview_db_fetch_row_prepared('SELECT *
		FROM parallel_database_query
		WHERE id = ?',
		[$query_id], false, $max_cnn);

	if (cacti_sizeof($query)) {
		$shard = flowview_db_fetch_row_prepared('SELECT *
			FROM parallel_database_query_shard
			WHERE query_id = ?
			AND shard_id = ?',
			[$query_id, $shard_id], false, $max_cnn);

		if (cacti_sizeof($shard)) {
			$table = $query['map_table'];

			flowview_db_execute_prepared('UPDATE parallel_database_query_shard
				SET status = ?
				WHERE query_id = ?
				AND shard_id = ?',
				['running', $query_id, $shard_id]);

			$signature   = [];
			$cacheable   = false;
			$scan_failed = false;

			if ($shard['full_scan']) {
				// read before the map query runs, so a flow added while it runs leaves the cached shard out of date rather than current
				$signature = flowview_partition_signature($shard['map_table']);

				// a flow that arrived since the planning can lie past the range, and the partition is then not cached for it
				$cacheable = flowview_partition_cacheable($signature, json_decode((string) ($query['map_range_params'] ?? ''), true));
			}

			if ($cacheable) {
				$exists = flowview_db_fetch_row_prepared('SELECT *
					FROM parallel_database_query_shard_cache
					WHERE md5sum = ?
					AND map_table = ?
					AND map_partition = ?',
					[
						$query['md5sum_tables'],
						$shard['map_table'],
						$shard['map_partition']
					]
				);

				// decoded once, for the check below and the cache hit; anything but an array is no result of the partition
				if (cacti_sizeof($exists)) {
					$decoded           = json_decode($exists['results'], true);
					$exists['results'] = is_array($decoded) ? $decoded : false;
				}

				if (cacti_sizeof($exists) && !flowview_shard_cache_is_current($exists, $signature)) {
					cacti_log("FLOWVIEW: Cached shard of {$shard['map_table']} is out of date, as flows were added since, scanning it again", false, 'FLOWVIEW', POLLER_VERBOSITY_MEDIUM);

					flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
						WHERE md5sum = ?
						AND map_table = ?
						AND map_partition = ?',
						[$query['md5sum_tables'], $shard['map_table'], $shard['map_partition']]);

					$exists = [];
				}
			} else {
				$exists = [];
			}

			/* requests that run the same map query scan a partition one at a time, so the others reuse what the first cached */
			$full_key    = '';
			$full_locked = false;

			if ($cacheable && !cacti_sizeof($exists)) {
				$full_key    = FLOWVIEW_FULL_SHARD_LOCK . hash('sha256', $query['md5sum_tables'] . '|' . $shard['map_table'] . '|' . $shard['map_partition']);
				// the parent stops waiting for its shards at the Maximum Run Time, so a scan of the partition by another request is waited for as long
				$full_locked = flowview_lock_acquire($full_key, max(600, 2 * (int) read_config_option('flowview_parallel_runlimit')), max(FLOWVIEW_LIVE_SHARD_LOCK_WAIT, (int) read_config_option('flowview_parallel_runlimit')));

				if ($full_locked) {
					// the flows may have changed while it waited, so the partition is read again before it is scanned
					$signature = flowview_partition_signature($shard['map_table']);
					$cacheable = flowview_partition_cacheable($signature, json_decode((string) ($query['map_range_params'] ?? ''), true));

					$exists = $cacheable ? flowview_db_fetch_row_prepared('SELECT *
						FROM parallel_database_query_shard_cache
						WHERE md5sum = ?
						AND map_table = ?
						AND map_partition = ?',
						[
							$query['md5sum_tables'],
							$shard['map_table'],
							$shard['map_partition']
						]
					) : [];

					if (cacti_sizeof($exists)) {
						$decoded           = json_decode($exists['results'], true);
						$exists['results'] = is_array($decoded) ? $decoded : false;
					}

					// what the other request cached is out of date, so it is removed, as the scan below takes its place
					if (cacti_sizeof($exists) && !flowview_shard_cache_is_current($exists, $signature)) {
						flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
							WHERE md5sum = ?
							AND map_table = ?
							AND map_partition = ?',
							[$query['md5sum_tables'], $shard['map_table'], $shard['map_partition']]);

						$exists = [];
					}
				}
			}

			$live_key    = '';
			$live_locked = false;
			$live_reused = false;

			if (!cacti_sizeof($exists) && $shard['map_partition'] == FLOWVIEW_LIVE_SHARD_MARKER) {
				$live_key    = flowview_live_shard_key($query, $shard);
				$live_locked = flowview_live_shard_lock($live_key);
				$results     = flowview_live_shard_get($live_key, $shard['map_table']);
				$live_reused = $results !== null;
			}

			if (!cacti_sizeof($exists) && !$live_reused) {
				// what is cached is scanned where its signature was read, as a replica behind MaxScale may lag; an SQL error is logged, as the warning below points to it
				$results = flowview_db_fetch_assoc_prepared("{$shard['map_query']}", json_decode($shard['map_params']), true, $cacheable ? false : $max_cnn);

				// a scan that failed has no result, which must not be cached as the partition's, and fails its request
				if ($results === false) {
					cacti_log(sprintf('WARNING: FlowView could not scan %s for Parallel Query %s, so it is not cached.  See the SQL error logged before this.', $shard['map_table'], $query_id), false, 'FLOWVIEW');

					$cacheable   = false;
					$results     = [];
					$scan_failed = true;
				}

				// nor kept for the other workers of the live partition, which would take it for one without flows
				if ($live_key != '' && !$scan_failed) {
					if (is_array($results)) {
						flowview_live_shard_save($live_key, $shard['map_table'], $results);
					}
				}
			} elseif (cacti_sizeof($exists)) {
				flowview_db_execute_prepared('UPDATE parallel_database_query
					SET cached_shards = cached_shards + 1
					WHERE id = ?',
					[$query_id]);

				$results = $exists['results'];
			}

			if ($live_locked) {
				flowview_live_shard_unlock($live_key);
			}

			if ($cacheable && !cacti_sizeof($exists)) {
				$details = $signature;

				// an empty partition has no flows to take the bounds from, so it keeps its time window
				if (flowview_partition_is_empty($details)) {
					$details['min_date'] = date('Y-m-d H:i:s', (int) flowview_table_name_to_time($shard['map_table'], 'start_time'));
					$details['max_date'] = date('Y-m-d H:i:s', (int) flowview_table_name_to_time($shard['map_table'], 'end_time'));
				}

				// the shard cache has max_sequence and row_count once the upgrade has run
				$sequence = flowview_shard_cache_has_signature() ? [(int) ($details['max_sequence'] ?? 0), (int) ($details['row_count'] ?? 0)] : [];

				flowview_db_execute_prepared('INSERT INTO parallel_database_query_shard_cache
					(md5sum, map_table, map_partition, min_date, max_date' . (cacti_sizeof($sequence) ? ', max_sequence, row_count' : '') . ', results)
					VALUES (?, ?, ?, ?, ?' . (cacti_sizeof($sequence) ? ', ?, ?' : '') . ', ?)',
					array_merge(
						[
							$query['md5sum_tables'],
							$shard['map_table'],
							$shard['map_partition'],
							$details['min_date'],
							$details['max_date'],
						],
						$sequence,
						[json_encode($results)]
					)
				);
			}

			if ($full_locked) {
				flowview_lock_release($full_key);
			}

			if (read_config_option('flowview_use_maxscale') == 'on') {
				if ($max_cnn !== false) {
					flowview_db_close($max_cnn);
				}
			}

			if (cacti_sizeof($results)) {
				$sql     = [];
				$columns = array_keys($results[0]);

				$sql_prefix = "INSERT INTO $table (";
				foreach($columns as $index => $column) {
					$sql_prefix .= ($index == 0 ? '':', ') . '`' . $column . '`';
				}

				$sql_prefix .= ') VALUES ';

				foreach($results as $row) {
					$sql_string = '';

					foreach($columns as $index => $column) {
						$sql_string .= ($index == 0 ? '':', ') . db_qstr($row[$column]);
					}

					$sql[] = '(' . $sql_string . ')';
				}

				/* insert entries into the intermediary table */
				flowview_db_execute($sql_prefix . implode(', ', $sql));
			}

			/* mark the worker as finished, or failed when its scan did */
			flowview_db_execute_prepared('UPDATE parallel_database_query_shard
				SET status = ?
				WHERE query_id = ?
				AND shard_id = ?',
				[!empty($scan_failed) ? 'failed' : 'finished', $query_id, $shard_id]);
		} else {
			db_debug("Shard $shard_id Not Found");
		}
	} else {
		db_debug("Query $query_id Not Found");
	}

	unregister_process('flowview', "db_shard_{$query_id}", $shard_id);

	flowview_db_execute_prepared('UPDATE parallel_database_query
		SET finished_shards = finished_shards + 1
		WHERE id = ?', [$query_id]);

	db_debug("Query $query_id and Shard $shard_id Complete");
}

/**
 * @param mixed $string
 *
 * @return void
 */
function db_debug($string): void {
	global $debug;

	if ($debug) {
		cacti_log($string, false, 'FLOWVIEW');
	}
}

/**
 * display_domain - A DNS name for the report table.  It comes from reverse
 * lookups of the flow data, which anyone who controls a reverse zone can set,
 * so it is escaped.
 *
 * @param mixed $domain
 *
 * @return string
 */
function display_domain($domain) {
	if ($domain != '') {
		return html_escape($domain);
	} else {
		return __('unresolved', 'flowview');
	}
}

/**
 * @return mixed
 */
function get_json_params() {
	$arr = [];

	foreach($_POST as $var => $val) {
		switch($var) {
			case '__csrf_magic':
			case 'domains':
			case 'table':
			case 'view':
			case 'bytes':
			case 'packets':
			case 'flows':
				break;
			default:
				$arr[$var] = $val;
		}
	}

	return json_encode($arr);
}

/**
 * @param mixed $column
 *
 * @return string
 */
function get_column_alignment($column): string {
	switch($column) {
	case __('Bytes', 'flowview'):
	case __('Packets', 'flowview'):
	case __('Flows', 'flowview'):
		return 'right';
	default:
		return 'left';
	}
}

/**
 * @param mixed $tos
 *
 * @return mixed
 */
function parse_type_of_service($tos) {
	$otosn = $tos;
	$otosx = dechex($tos);

	if ($tos != '') {
		$i = 0;
		$toslen = strlen($otosx);
		$output = '';

		while ($i < $toslen) {
			$value = substr($otosx, $i, 1);
			switch($value) {
				case '0':
					$output .= '0000';
					break;
				case '1':
					$output .= '0001';
					break;
				case '2':
					$output .= '0010';
					break;
				case '3':
					$output .= '0011';
					break;
				case '4':
					$output .= '0100';
					break;
				case '5':
					$output .= '0101';
					break;
				case '6':
					$output .= '0110';
					break;
				case '7':
					$output .= '0111';
					break;
				case '8':
					$output .= '1000';
					break;
				case '9':
					$output .= '1001';
					break;
				case 'a':
					$output .= '1010';
					break;
				case 'b':
					$output .= '1011';
					break;
				case 'c':
					$output .= '1100';
					break;
				case 'd':
					$output .= '1101';
					break;
				case 'e':
					$output .= '1110';
					break;
				case 'f':
					$output .= '1111';
					break;
			}

			$i++;
		}

		$output = str_pad($output, 8, '0', STR_PAD_LEFT);

		return '<td class="left" title="' . __('Boolean: %s, Numeric: %s, Hex: %s', '0b' . $output, $otosn, '0x' . strtoupper($otosx), 'flowview') . '">' . parse_tos($otosn) . '</td>';
	}

	return $tos;
}

/**
 * @param mixed $tos
 *
 * @return mixed
 */
function parse_tos($tos) {
	$iptos_tos_lower_mask = 30;
	$iptos_tos_upper_mask = 224;

	$tos_lower = array(
		16 => __('Low Delay', 'flowview'),
		8  => __('Throughput', 'flowview'),
		4  => __('Reliability', 'flowview'),
		2  => __('Mincost', 'flowview')
	);

	$tos_upper = array(
		224 => __('Net Control', 'flowview'),
		192 => __('Internet Control', 'flowview'),
		160 => __('Critic ECP', 'flowview'),
		128 => __('Flash Override', 'flowview'),
		96  => __('Flash', 'flowview'),
		64  => __('Immediate', 'flowview'),
		32  => __('Priority', 'flowview'),
		00  => __('Routine', 'flowview')
	);

	$output = '';

	foreach($tos_lower as $mask => $name) {
		$ntos = $tos & $iptos_tos_lower_mask;
		if (($ntos & $mask) == $mask) {
			$output .= ($output != '' ? ', ':'') . $name;
			break;
		}
	}

	foreach($tos_upper as $mask => $name) {
		$ntos = $tos & $iptos_tos_upper_mask;
		if (($ntos & $mask) == $mask) {
			$output .= ($output != '' ? ', ':'') . $name;
			break;
		}
	}

	return $output;
}

/**
 * @param mixed $output
 *
 * @return mixed
 */
function parseSummaryReport($output) {
	global $config;

	$output = explode("\n", $output);

	$insummary = true;
	$inippsd   = false;
	$inppfd    = false;
	$inopfd    = false;
	$inftd     = false;
	$section   = 'insummary';
	$i = 0; $j = 0;

	/* do some output buffering */
	ob_start();

	html_start_box(__('Summary Statistics', 'flowview'), '100%', false, 3, 'center', '');

	if (cacti_sizeof($output)) {
		foreach($output as $l) {
			$l = trim($l);
			if (substr($l,0,1) == '#' || strlen($l) == 0) {
				continue;
			}

			if (substr_count($l, 'IP packet size distribution')) {
				html_end_box(false);
				html_start_box(__('IP Packet Size Distribution (%%)', 'flowview'), '100%', false, 3, 'center', '');
				$section = 'inippsd';
				continue;
			} elseif (substr_count($l, 'Packets per flow distribution')) {
				html_end_box(false);
				html_start_box(__('Packets per Flow Distribution (%%)', 'flowview'), '100%', false, 3, 'center', '');
				$section = 'inppfd';
				continue;
			} elseif (substr_count($l, 'Octets per flow distribution')) {
				html_end_box(false);
				html_start_box(__('Octets per Flow Distribution (%%)', 'flowview'), '100%', false, 3, 'center', '');
				$section = 'inopfd';
				continue;
			} elseif (substr_count($l, 'Flow time distribution')) {
				html_end_box(false);
				html_start_box(__('Flow Time Distribution (%%)', 'flowview'), '100%', false, 3, 'center', '');
				$section = 'inftd';
				continue;
			}

			switch($section) {
			case 'insummary':
				if ($i % 2 == 0) {
					if ($i > 0) {
						print '</tr>';
					}
					print "<tr class='" . flowview_altrow($j) . "'>";
					$j++;
				}

				$parts  = explode(':', $l);
				$header = trim($parts[0]);
				$value  = trim($parts[1]);

				print '<td>' . $header . '</td><td>' . number_format_i18n($value) . '</td>';

				break;
			case 'inippsd':
			case 'inppfd':
			case 'inopfd':
			case 'inftd':
				/* Headers have no decimals */
				if (!substr_count($l, '.')) {
					print "<tr class='" . flowview_altrow($i) . "'>";
					$parts = flowview_explode($l);
					$k = 0;
					$l = cacti_sizeof($parts);
					foreach($parts as $p) {
						print "<td class='right'><strong>" . $p . "</strong></td>";
						if ($l < 15 && $k == 10) {
							print "<td colspan='4'></td>";
						}
						$k++;
					}
					print "</tr>";
				} else {
					print "<tr class='" . flowview_altrow($i) . "'>";
					$parts = flowview_explode($l);
					$k = 0;
					$l = cacti_sizeof($parts);
					foreach($parts as $p) {
						print "<td class='right'>" . ($p*100) . "</td>";
						if ($l < 15 && $k == 10) {
							print "<td colspan='4'></td>";
						}
						$k++;
					}
					print '</tr>';
				}
				break;
			}
			$i++;
		}
	}

	html_end_box(false);

	return ob_get_clean();
}

/**
 * @param mixed $string
 *
 * @return mixed
 */
function flowview_explode($string) {
	$string=trim($string);

	if (!strlen($string)) return [];

	$array=explode(' ', $string);
	$newa = [];
	foreach($array as $e) {
		if ($e != '') {
			$newa[] = $e;
		}
	}

	return $newa;
}

/**
 * @param mixed $string
 *
 * @return mixed
 */
function removeWhiteSpace($string) {
	return preg_replace('/\s+/', ' ', $string);
}

/**
 * @param mixed $prot
 * @param mixed $prot_hex
 *
 * @return mixed
 */
function plugin_flowview_get_protocol($prot, $prot_hex) {
	global $config, $graph_timespans;

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

	$prot = ltrim((string) $prot, '0');

	if ($prot == '') {
		$prot = '0';
	}

	$prot = ($prot_hex ? hexdec($prot):$prot);

	if (isset($ip_protocols_array[$prot])) {
		return $ip_protocols_array[$prot] . ' (' . $prot . ')';
	}

	return $prot;
}

/**
 * @param mixed $size
 * @param int $div
 *
 * @return mixed
 */
function plugin_flowview_formatoctet($size, int $div = 1024) {
	$x=0;
	$tag = ['Bytes', 'KB', 'MB', 'GB', 'TB'];
	while ($size > $div && $x < cacti_sizeof($tag) - 1) {
		$size = $size / $div;
		$x++;
	}
	return round($size, 2) . ' ' . $tag[$x];
}

/**
 * @param mixed $i
 *
 * @return string
 */
function flowview_altrow($i): string {
	if ($i/2 == intval($i/2)) {
		return 'even';
	} else {
		return 'odd';
	}
}

/**
 * @param mixed $domain
 *
 * @return mixed
 */
function flowview_get_rdomain_from_domain($domain) {
	$str = '';

	if ($domain != '' && strpos($domain, '.') !== false && filter_var($domain, FILTER_VALIDATE_IP) === false) {
		$parts = explode('.', $domain);
		$size  = cacti_sizeof($parts);
		$str .= $parts[$size - 2] . '.' . $parts[$size - 1];
	}

	return $str;
}

/**
 * @param mixed $port
 * @param mixed $is_hex
 * @param bool $detail
 *
 * @return mixed
 */
function flowview_translate_port($port, $is_hex, bool $detail = true) {
	global $config;

	static $services = [];
	static $services_detail = [];

	if ($is_hex) {
		$port = hexdec($port);
	}

	if ($detail && isset($services_detail[$port])) {
		return $services_detail[$port];
	} elseif (!$detail && isset($services[$port])) {
		return $services[$port];
	}

	$service = flowview_db_fetch_cell_prepared('SELECT service
		FROM plugin_flowview_ports
		WHERE port = ?
		LIMIT 1', [$port]);

	if ($service != '') {
		if (!$detail) {
			$services[$port] = $service;
			return $service;
		} else {
			$services_detail[$port] = $service . '(' . $port . ')';
			return $services_detail[$port];
		}
	} elseif ($port >= 49152) {
		if (!$detail) {
			$services[$port] = 'dynamic';
			return $services[$port];
		} else {
			$services_detail[$port] = 'dynamic (' . $port . ')';
			return $services_detail[$port];
		}
	} elseif (!$detail) {
		$services[$port] = 'unknown';
		return $services[$port];
	} else {
		$services_detail[$port] = 'unknown (' . $port . ')';
		return $services_detail[$port];
	}
}

/**
 * Whether an exploded Filter address entry ([address, prefix]) is a valid
 * IPv6 address with an optional prefix length.  The dash that excludes an
 * entry is taken off by the caller.
 *
 * @param array $parts
 *
 * @return bool
 */
function flowview_is_ipv6_filter_address(array $parts): bool {
	return isset($parts[0]) && filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
		&& flowview_ip_filter_entry_is_valid(implode('/', $parts));
}

/**
 * @return mixed
 */
function flowview_check_fields() {
	global $config, $graph_timespans;

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

	if (get_request_var('statistics') == 0 && get_request_var('printed') == 0) {
		return __('You must select a Statistics Report or Printed Report!', 'flowview');
	}

	if (get_request_var('statistics') > 0 && get_request_var('printed') > 0) {
		return __('You must select only a Statistics Report or a Printed Report (not both)!', 'flowview');
	}

	if (strtotime(get_request_var('date1')) > strtotime(get_request_var('date2'))) {
		return __('Invalid dates, End Date/Time is earlier than Start Date/Time!', 'flowview');
	}

	$errors = flowview_filter_ip_errors([
		'sourceip'        => get_request_var('sourceip'),
		'destip'          => get_request_var('destip'),
		'postnatsourceip' => get_request_var('postnatsourceip'),
		'postnatdestip'   => get_request_var('postnatdestip'),
	]);

	if ($errors) {
		return __('Invalid IP address or CIDR in: %s', implode(', ', $errors), 'flowview');
	}

	if (get_request_var('sourceinterface') != '') {
		$sourceinterface = str_replace(' ', '', get_request_var('sourceinterface'));

		$s_if = explode(',',$sourceinterface);

		foreach ($s_if as $s) {
			if (substr($s, 0,1) == '-') {
				$s = substr($s, 1);
			}

			if ($s > 999 || !is_numeric($s)) {
				return __('Invalid value for Source Interface!', 'flowview');
			}
		}
	}

	if (get_request_var('sourceport') != '') {
		$sourceport = str_replace(' ', '', get_request_var('sourceport'));

		$s_port = explode(',',$sourceport);

		foreach ($s_port as $s) {
			if (substr($s, 0,1) == '-') {
				$s = substr($s, 1);
			}

			if ($s > 65535 || $s < 0 || !is_numeric($s)) {
				return __('Invalid value for Source Port! (0 - 65535)', 'flowview');
			}
		}
	}

	if (get_request_var('sourceas') != '') {
		$sourceas = str_replace(' ', '', get_request_var('sourceas'));

		$s_as = explode(',',$sourceas);

		foreach ($s_as as $s) {
			if (substr($s, 0,1) == '-') {
				$s = substr($s, 1);
			}

			if ($s > 65535 || $s < 0 || !is_numeric($s)) {
				return __('Invalid value for Source AS! (0 - 65535)', 'flowview');
			}
		}
	}

	if (get_request_var('destinterface') != '') {
		$destinterface = str_replace(' ', '', get_request_var('destinterface'));

		$s_if = explode(',', $destinterface);

		foreach ($s_if as $s) {
			if (substr($s, 0,1) == '-') {
				$s = substr($s, 1);
			}

			if ($s > 999 || !is_numeric($s)) {
				return __('Invalid value for Destination Interface!', 'flowview');
			}
		}
	}

	if (get_request_var('destport') != '') {
		$destport = str_replace(' ', '', get_request_var('destport'));

		$s_port = explode(',', $destport);

		foreach ($s_port as $s) {
			if (substr($s, 0,1) == '-') {
				$s = substr($s, 1);
			}

			if ($s > 65535 || $s < 0 || !is_numeric($s)) {
				return __('Invalid value for Destination Port! (0 - 65535)', 'flowview');
			}
		}
	}

	if (get_request_var('destas') != '') {
		$destas = str_replace(' ', '', get_request_var('destas'));

		$s_as = explode(',', $destas);

		foreach ($s_as as $s) {
			if (substr($s, 0,1) == '-') {
				$s = substr($s, 1);
			}

			if ($s > 65535 || $s < 0 || !is_numeric($s)) {
				return __('Invalid value for Destination AS! (0 - 65535)', 'flowview');
			}
		}
	}

	if (get_request_var('protocols') != '') {
		$protocols = str_replace(' ', '', get_request_var('protocols'));

		$s_port = explode(',', $protocols);

		foreach ($s_port as $s) {
			if (substr($s, 0,1) == '-') {
				$s = substr($s, 1);
			}

			if ($s > 255 || $s < 0 || !is_numeric($s)) {
				return __('Invalid value for Protocol! (1 - 255)', 'flowview');
			}
		}
	}

	if (get_request_var('tcpflags') != '') {
		$tcpflags = str_replace(' ', '', get_request_var('tcpflags'));

		$tcp_flag = explode(',', $tcpflags);

		foreach ($tcp_flag as $t) {
			if (!preg_match("/^[-]{0,1}((0x[0-9a-zA-Z]{1,3})|([0-9a-zA-Z]{1,3}))(\/[0-9a-zA-Z]{1,3}){0,1} {0,1}$/", $t)) {
					return __('Invalid value for TCP Flag! (ex: 0x1b or 0x1b/SA or SA/SA)', 'flowview');
			}
		}
	}

	if (get_request_var('cutoffoctets') != '' &&
		(get_request_var('cutoffoctets') < 0 ||
		get_request_var('cutoffoctets') > 99999999999999999 ||
		!is_numeric(get_request_var('cutoffoctets')))) {
		return __('Invalid value for Cutoff Octets!', 'flowview');
	}

	if (get_request_var('cutofflines') != '' &&
		(get_request_var('cutofflines') < 0 ||
		get_request_var('cutofflines') > 999999 ||
		!is_numeric(get_request_var('cutofflines')))) {
		return __('Invalid value for Cutoff Lines!', 'flowview');
	}
}

/**
 * @param mixed $output
 *
 * @return void
 */
function flowview_draw_table(&$output): void {
	print "<div>";
	print "<div id='flowcontent' style='display:none'>";
	if ($output !== false && isset($output['table'])) {
		print $output['table'];
	}
	print "</div>";
	print "</div>";
}

/**
 * @param mixed $output
 *
 * @return void
 */
function flowview_draw_statistics(&$output): void {
	print "<div>";
	print "<div id='data'>";
	print $output;
	print "</div>";
	print "</div>";
}

/**
 * @param mixed $type
 * @param mixed $title
 *
 * @return void
 */
function flowview_draw_chart($type, $title): void {
	global $config;
	static $chartid = 0;

	print "<div id='wrapper" . $type . "' style='display:none;'>";
	html_start_box(__esc('FlowView Chart for %s Type is %s', $title, ucfirst($type), 'flowview'), '100%', true, 3, 'center', '');
	print "<tr><td class='center'>";
	print "<div id='chart$type' class='chart'></div>";
	print "</td></tr>";
	html_end_box(false, true);
	print "</div>";

	$chartid++;
}

/**
 * flowview_get_dns_from_ip - This function provides a good method of performing
 * a rapid lookup of a DNS entry for a host so long as you don't have to look far.
 *
 * @param mixed $ip
 * @param int $timeout
 *
 * @return mixed
 */
function flowview_get_dns_from_ip($ip, int $timeout = 1000) {
	global $config;

	require_once($config['base_path'] . '/plugins/flowview/Net/DNS2.php');

	// First check to see if its in the cache
	$cache = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_dnscache
		WHERE ip = ?',
		[$ip]);

	if (isset($cache['host'])) {
		return $cache['host'];
	}

	$dns1    = read_config_option('settings_dns_primary');
	$dns2    = read_config_option('settings_dns_secondary');
	$timeout = ceil(read_config_option('settings_dns_timeout')/1000);
	$ldomain = read_config_option('flowview_local_domain');

	$time = time();

	$slashpos = strpos($ip, '/');
	if ($slashpos) {
		$suffix = substr($ip, $slashpos);
		$ip = substr($ip, 0, $slashpos);
	} else {
		$suffix = '';
	}

	/* initializae the arin info */
	$arin_id  = 0;
	$arin_ver = 0;

	$dns_method = read_config_option('flowview_dns_method');

	/* check for private ranges first */
	$dns_name = flowview_check_for_private_network($ip);
	if ($ip != $dns_name) {
		$priv_dns_name = ($dns_method == 2 ? false : gethostbyaddr($ip));
		$local_range   = flowview_check_local_iprange($ip);
		$arin_ver      = 1;

		if ($priv_dns_name == $ip || $priv_dns_name === false) {
			if ($local_range) {
				$dns_name = 'ip-' . $ip . '.' . $ldomain;

				flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
					(ip, host, source, arin_verified, arin_id, time)
					VALUES (?, ?, ?, ?, ?, ?)
					ON DUPLICATE KEY UPDATE
						time = VALUES(time),
						source = VALUES(source),
						host = VALUES(host),
						arin_verified = VALUES(arin_verified),
						arin_id = VALUES(arin_id)',
					[$ip, $dns_name, 'Local Domain', $arin_ver, $arin_id, $time]);

				return $dns_name;
			} else {
				flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
					(ip, host, source, arin_verified, arin_id, time)
					VALUES (?, ?, ?, ?, ?, ?)
					ON DUPLICATE KEY UPDATE
						time = VALUES(time),
						source = VALUES(source),
						host = VALUES(host),
						arin_verified = VALUES(arin_verified),
						arin_id = VALUES(arin_id)',
					[$ip, $dns_name, 'Static Private', $arin_ver, $arin_id, $time]);

				return $dns_name;
			}
		} else {
			if (strpos($priv_dns_name, '.') === false) {
				$priv_dns_name .= '.' . read_config_option('flowview_local_domain');
			}

			/* good dns_name */
			flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
				(ip, host, source, arin_verified, arin_id, time)
				VALUES (?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE
					time = VALUES(time),
					source = VALUES(source),
					host = VALUES(host),
					arin_verified = VALUES(arin_verified),
					arin_id = VALUES(arin_id)',
				[$ip, $priv_dns_name, 'Local DNS', $arin_ver, $arin_id, $time]);

			return $priv_dns_name;
		}
	}

	/* "Don't Resolve DNS": leave uncached public addresses unresolved */
	if ($dns_method == 2) {
		return $ip . $suffix;
	}

	/* now let's try our specified DNS if this option is selected */
	if (read_config_option('flowview_dns_method') == 1 && ($dns1 != '' || $dns2 != '')) {
		$nameservers = [];

		if ($dns1 != '') {
			$nameservers[] = $dns1;
		}

		if ($dns2 != '') {
			$nameservers[] = $dns2;
		}

		$resolver = new Net_DNS2_Resolver(
			[
				'nameservers' => $nameservers,
				'timeout'     => $timeout
			]
		);

		try {
			$resp = $resolver->query($ip, 'PTR');

			if (isset($resp->answer[0])) {
				if (property_exists($resp->answer[0], 'ptrdname')) {
					$dns_name = $resp->answer[0]->ptrdname;

					if (read_config_option('flowview_use_arin') == 'on') {
						$data = flowview_get_owner_from_arin($ip);

						if ($data !== false) {
							$arin_id  = $data['arin_id'];
							$arin_ver = 1;
						}
					}

					/* return the hostname, without the trailing '.' */
					flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
						(ip, host, source, arin_verified, arin_id, time)
						VALUES (?, ?, ?, ?, ?, ?)
						ON DUPLICATE KEY UPDATE
							time = VALUES(time),
							source = VALUES(source),
							host = VALUES(host),
							arin_verified = VALUES(arin_verified),
							arin_id = VALUES(arin_id)',
						[$ip, $dns_name, 'Specified DNS', $arin_ver, $arin_id, $time]);

					return $dns_name . $suffix;
				}
			} else {
				cacti_log("WARNING: DNS Lookup for IP $ip Failed. No Response!", false, 'FLOWVIEW', POLLER_VERBOSITY_MEDIUM);
			}
		} catch(Net_DNS2_Exception $e) {
			cacti_log("WARNING: DNS Lookup for IP $ip Failed. Exception Response.", false, 'FLOWVIEW', POLLER_VERBOSITY_MEDIUM);
		}

		/* the resolver did not work, try the old method */
		$dns_name = gethostbyaddr($ip);

		if ($dns_name === false || $dns_name == $ip) {
			if (read_config_option('flowview_use_arin') == 'on') {
				$data = flowview_get_owner_from_arin($ip);

				if ($data !== false) {
					$dns_name = $data['dns_name'];
					$arin_id  = $data['arin_id'];
				} else {
					$dns_name = false;
				}
			} else {
				$dns_name = $ip;
			}

			if ($ip != $dns_name && $dns_name !== false) {
				if (read_config_option('flowview_use_arin') == 'on') {
					$data = flowview_get_owner_from_arin($ip);

					if ($data !== false) {
						$arin_id  = $data['arin_id'];
						$arin_ver = 1;
					}
				}

				flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
					(ip, host, source, arin_verified, arin_id, time)
					VALUES (?, ?, ?, ?, ?, ?)
					ON DUPLICATE KEY UPDATE
						time = VALUES(time),
						source = VALUES(source),
						host = VALUES(host),
						arin_verified = VALUES(arin_verified),
						arin_id = VALUES(arin_id)',
					[$ip, $dns_name, 'ARIN', $arin_ver, $arin_id, $time]);

				return $dns_name;
			} else {
				$dns_name = 'ip-' . str_replace('.', '-', $ip) . '.arin-error.net';

				/* error - return the hostname we constructed (without the . on the end) */
				flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
					(ip, host, source, arin_verified, arin_id, time)
					VALUES (?, ?, ?, ?, ?, ?)
					ON DUPLICATE KEY UPDATE
						time = VALUES(time),
						source = VALUES(source),
						host = VALUES(host),
						arin_verified = VALUES(arin_verified),
						arin_id = VALUES(arin_id)',
					[$ip, $dns_name, 'ARIN Error', $arin_ver, $arin_id, $time]);

				return $dns_name;
			}
		} else {
			if (strpos($dns_name, '.') === false) {
				$dns_name .= '.' . read_config_option('flowview_local_domain');
			}

			/* return the hostname, without the trailing '.' */
			flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
				(ip, host, source, arin_verified, arin_id, time)
				VALUES (?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE
					time = VALUES(time),
					source = VALUES(source),
					host = VALUES(host),
					arin_verified = VALUES(arin_verified),
					arin_id = VALUES(arin_id)',
				[$ip, $dns_name, 'Local DNS', 1, 0, $time]);

			return $dns_name . $suffix;
		}
	} else {
		$address = gethostbyaddr($ip);
		$dns_name = $ip;

		if ($address !== false) {
			$dns_name = $address;
		}

		if ($dns_name != $ip) {
			if (strpos($dns_name, '.') === false) {
				$dns_name .= '.' . read_config_option('flowview_local_domain');
			}

			flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
				(ip, host, source, arin_verified, arin_id, time)
				VALUES (?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE
					time = VALUES(time),
					source = VALUES(source),
					host = VALUES(host),
					arin_verified = VALUES(arin_verified),
					arin_id = VALUES(arin_id)',
				[$ip, $dns_name, 'Local DNS', 1, 0, $time]);

			return $dns_name;
		} else {
			if (read_config_option('flowview_use_arin') == 'on') {
				$data = flowview_get_owner_from_arin($ip);

				if ($data !== false) {
					$dns_name = $data['dns_name'];
					$arin_id  = $data['arin_id'];
				} else {
					$dns_name = false;
				}
			} else {
				$dns_name = $ip;
			}

			if ($dns_name != $ip && $dns_name !== false) {
				flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
					(ip, host, source, arin_verified, arin_id, time)
					VALUES (?, ?, ?, ?, ?, ?)
					ON DUPLICATE KEY UPDATE
						time = VALUES(time),
						source = VALUES(source),
						host = VALUES(host),
						arin_verified = VALUES(arin_verified),
						arin_id = VALUES(arin_id)',
					[$ip, $dns_name, 'ARIN', $arin_ver, $arin_id, $time]);

				return $dns_name;
			} else {
				$dns_name = 'ip-' . str_replace('.', '-', $ip);

				/* error - return the hostname we constructed (without the . on the end) */
				flowview_db_execute_prepared('INSERT INTO plugin_flowview_dnscache
					(ip, host, source, arin_verified, arin_id, time)
					VALUES (?, ?, ?, ?, ?, ?)
					ON DUPLICATE KEY UPDATE
						time = VALUES(time),
						source = VALUES(source),
						host = VALUES(host),
						arin_verified = VALUES(arin_verified),
						arin_id = VALUES(arin_id)',
					[$ip, $ip, 'ARIN Error', $arin_ver, $arin_id, $time]);

				return $dns_name;
			}
		}
	}
}

/**
 * @param bool $as_array
 *
 * @return mixed
 */
function flowview_get_color(bool $as_array = false) {
	static $position = 0;
	$palette = ['#F23C2E', '#32599A', '#F18A47', '#AC9509', '#DAAC10'];

	if ($as_array) {
		$position = 0;
		return $palette;
	} else {
		$color = $palette[$position % cacti_sizeof($palette)];
		$position++;
		return $color;
	}
}

/**
 * get_colored_field_column - given a flow templates field id
 * return a supported or non-supported text with the correct
 * color.
 *
 * @param mixed $field_id
 *
 * @return string
 */
function get_colored_field_column($field_id): string {
	global $flow_fieldids, $flow_fieldids_nat, $flow_fieldids_app;

	if (in_array($field_id, $flow_fieldids_nat, true)) {
		return "<span class='deviceRecovering'>" . __('Supported (NAT)', 'flowview') . "</span>";
	} elseif (in_array($field_id, $flow_fieldids_app ?? [], true)) {
		return "<span class='deviceRecovering'>" . __('Supported (Application)', 'flowview') . "</span>";
	} elseif (is_int($field_id) && isset($flow_fieldids[$field_id])) {
		return "<span class='deviceUp'>" . __('Supported', 'flowview') . "</span>";
	} else {
		return "<span class='deviceDown'>" . __('Not Supported', 'flowview') . "</span>";
	}
}

/**
 * flowview_report_session()
 * This function will update the checkbox
 * session values for page refreshes.
 *
 * @return void
 */
function flowview_report_session(): void {
	/* ================= input validation and session storage ================= */
	$filters = array(
		'exclude' => array(
			'filter' => FILTER_CALLBACK,
			'default' => '0',
			'options' => ['options' => 'sanitize_search_string']
		),
		'domains' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'true',
			'options' => ['options' => 'sanitize_search_string']
		),
		'table' => array(
			'filter' => FILTER_CALLBACK,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		),
		'packets' => array(
			'filter' => FILTER_CALLBACK,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		),
		'bytes' => array(
			'filter' => FILTER_CALLBACK,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		),
		'flows' => array(
			'filter' => FILTER_CALLBACK,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		)
	);

	validate_store_request_vars($filters, 'sess_fvw');
	/* ================= input validation ================= */
}

/**
 * @param mixed $ip
 *
 * @return bool
 */
function flowview_check_local_iprange($ip): bool {
    $local_iprange = read_config_option('flowview_local_iprange');
    $range_parts   = explode('/', $local_iprange);

    if (cacti_sizeof($range_parts) == 1) {
		if (trim($local_iprange) == '') {
			return false;
		}

        /* without a mask we will assume zero's */
		$ip_parts = explode('.', trim($local_iprange));

        for ($i = cacti_count($ip_parts) - 1; $i > 0; $i--) {
            if ($ip_parts[$i] == 0) {
                unset($ip_parts[$i]);
            } else {
                break;
            }
        }

		/* compare whole octets, so 192.168.1 does not match 192.168.10.5 */
		$host_parts = array_slice(explode('.', $ip), 0, cacti_sizeof($ip_parts));

		if ($host_parts === array_values($ip_parts)) {
			return true;
		}
    } else {
        $range = $range_parts[0];
        $cidr  = $range_parts[1];

		$matches = db_fetch_cell_prepared('SELECT
			INET_ATON(?) & -1 << 32 - ? = INET_ATON(?) & -1 << 32 - ? AS matches',
			[$ip, $cidr, $range, $cidr]);

		if ($matches == 1) {
			return true;
		}
    }

	return false;
}


/**
 * The Internet Routing Registries FlowView imports, by source name, with the
 * name of each one's serial file, its database files and where they are
 * downloaded from.  A registry with 'ca' is checked against that certificate
 * chain in includes/certs/ in place of the system CA bundle.
 *
 * @return array
 */
function flowview_irr_databases(): array {
	return array(
		'afrinic' => [
			'serial'  => 'AFRINIC.CURRENTSERIAL',
			'files'   => 'afrinic.db.gz',
			'ftp'     => 'https://ftp.afrinic.net/pub/dbase/'
		],
		'altdb' => [
			'serial'  => 'ALTDB.CURRENTSERIAL',
			'files'   => 'altdb.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		],
		'apnic' => array(
			'serial'  => 'APNIC.CURRENTSERIAL',
			'files' => [
				'apnic.db.as-block.gz',
				'apnic.db.as-set.gz',
				'apnic.db.aut-num.gz',
				'apnic.db.domain.gz',
				'apnic.db.filter-set.gz',
				'apnic.db.inet-rtr.gz',
				'apnic.db.inet6num.gz',
				'apnic.db.inetnum.gz',
				'apnic.db.irt.gz',
				'apnic.db.key-cert.gz',
				'apnic.db.mntner.gz',
				'apnic.db.organisation.gz',
				'apnic.db.peering-set.gz',
				'apnic.db.role.gz',
				'apnic.db.route-set.gz',
				'apnic.db.route.gz',
				'apnic.db.route6.gz',
				'apnic.db.rtr-set.gz'
			],
			'ftp'     => 'https://ftp.apnic.net/apnic/whois/'
		),
		'arin' => [
			'serial'  => 'ARIN.CURRENTSERIAL',
			'files'   => 'arin.db.gz',
			'ftp'     => 'https://ftp.arin.net/pub/rr/'
		],
		'bboi' => [
			'serial'  => 'BBOI.CURRENTSERIAL',
			'files'   => 'bboi.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		],
		'bell' => [
			'serial'  => 'BELL.CURRENTSERIAL',
			'files'   => 'bell.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		],
		'canarie' => [
			'serial'  => 'CURRENTSERIAL',
			'files'   => 'canarie.db.gz',
			'ftp'     => 'https://whois.canarie.ca/dbase/'
		],
		'idnic' => [
			'serial'  => 'IDNIC.CURRENTSERIAL',
			'files'   => 'idnic.db.gz',
			'ftp'     => 'ftp://irr-mirror.idnic.net/'
		],
		'jpirr' => [
			'serial'  => 'JPIRR.CURRENTSERIAL',
			'files'   => 'jpirr.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		],
		'jpnic' => [
			'serial'  => 'JPNIC.CURRENTSERIAL',
			'files'   => 'jpnic.db.gz',
			'ftp'     => 'https://ftp.apnic.net/apnic/dbase/data/'
		],
		'krnic' => [
			'serial'  => 'KRNIC.CURRENTSERIAL',
			'files'   => 'krnic.db.gz',
			'ftp'     => 'https://ftp.apnic.net/apnic/dbase/data/'
		],
		'twnic' => [
			'serial'  => 'TWNIC.CURRENTSERIAL',
			'files'   => 'twnic.db.gz',
			'ftp'     => 'https://ftp.apnic.net/apnic/dbase/data/'
		],
		'lacnic' => [
			'serial'  => 'LACNIC.CURRENTSERIAL',
			'files'   => 'lacnic.db.gz',
			'ftp'     => 'https://irr.lacnic.net/'
		],
		// rrftp.level3.net leaves out its intermediate certificate, so it is checked against includes/certs/level3-ca.pem
		'level3' => [
			'serial'  => 'LEVEL3.CURRENTSERIAL',
			'files'   => 'level3.db.gz',
			'ftp'     => 'https://rrftp.level3.net/',
			'ca'      => 'level3-ca.pem'
		],
		'netegg' => array(
			'serial'  => 'NETEGG.CURRENTSERIAL',
			'files'   => 'nestegg.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		),
		'nttcom' => [
			'serial'  => 'NTTCOM.CURRENTSERIAL',
			'files'   => 'nttcom.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		],
		// PANIX publishes its serial only on its own server, whose HTTPS certificate is for another name and which refuses FTPS
		'panix' => [
			'serial'  => 'PANIX.CURRENTSERIAL',
			'files'   => 'panix.db.gz',
			'ftp'     => 'ftp://rrdb.access.net/' // NOSONAR: no secure transport is offered for this registry
		],
		'radb' => [
			'serial'  => 'RADB.CURRENTSERIAL',
			'files'   => 'radb.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		],
		'reach' => [
			'serial'  => 'REACH.CURRENTSERIAL',
			'files'   => 'reach.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		],
		'ripe' => [
			'serial'  => 'RIPE.CURRENTSERIAL',
			'files'   => 'ripe.db.gz',
			'ftp'     => 'https://ftp.ripe.net/ripe/dbase/'
		],
		'tc' => [
			'serial'  => 'TC.CURRENTSERIAL',
			'files'   => 'tc.db.gz',
			'ftp'     => 'https://whois.radb.net/dbase/'
		]
	);
}

/**
 * The registries FlowView imported before that no longer publish their
 * records.  WCGDB's file on rrftp.level3.net holds none, and the irr.net
 * list of routing registries no longer has it.
 *
 * @return array
 */
function flowview_irr_retired_databases(): array {
	return ['wcgdb'];
}

/**
 * Removes the records of the retired registries from the registry tables.  The
 * serial a registry was last loaded at is kept until every table is cleared,
 * so a failure is retried by the next run, and a registry without one has
 * nothing left to remove.
 *
 * @return bool False when the records of a retired registry could not all be removed
 */
function flowview_irr_prune_retired(): bool {
	$ok = true;

	foreach (flowview_irr_retired_databases() as $source) {
		if (read_config_option("flowview_{$source}_serial", true) == '') {
			continue;
		}

		$cleared = true;
		$removed = 0;

		foreach (array_keys(flowview_irr_tables()) as $table) {
			if (flowview_db_execute_prepared("DELETE FROM plugin_flowview_irr_$table WHERE source = ?", [strtoupper($source)]) === false) {
				$cleared = false;
			} else {
				$removed += (int) flowview_db_affected_rows();
			}
		}

		if ($cleared) {
			// the import row goes before the serial: a registry without a serial is never pruned again
			if (flowview_db_table_exists('plugin_flowview_irr_imports')
				&& flowview_db_execute_prepared('DELETE FROM plugin_flowview_irr_imports WHERE source = ?', [$source], false) === false) {
				$ok = false;

				continue;
			}

			if (!db_execute_prepared('DELETE FROM settings WHERE name = ?', ["flowview_{$source}_serial"])) {
				$ok = false;

				continue;
			}

			cacti_log("IRR UPDATE: NOTE: Removed the $removed records of the retired IRR Source:$source", true, 'FLOWVIEW');
		} else {
			$ok = false;
		}
	}

	return $ok;
}

/**
 * Create the table the last check and import of each registry are kept in,
 * for the IRR cards of the Dashboard, when it is not there yet.  An import
 * can run before the upgrade has, so it is created on first use too.
 *
 * @return bool False when it could not be created
 */
function flowview_irr_imports_create(): bool {
	return flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_irr_imports` (
		`source` varchar(20) NOT NULL default '',
		`serial` varchar(20) NOT NULL default '',
		`status` varchar(12) NOT NULL default '',
		`message` varchar(255) NOT NULL default '',
		`last_check` int unsigned NOT NULL default '0',
		`last_current` int unsigned NOT NULL default '0',
		`last_import` int unsigned NOT NULL default '0',
		`duration` double NOT NULL default '0',
		`records` int unsigned NOT NULL default '0',
		`new_records` int unsigned NOT NULL default '0',
		`updated` int unsigned NOT NULL default '0',
		`removed` int unsigned NOT NULL default '0',
		`undated` int unsigned default NULL,
		`too_long` int unsigned default NULL,
		`unknown` int unsigned default NULL,
		`tables` text NOT NULL,
		PRIMARY KEY (`source`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Plugin Flowview - The last check and import of each Internet Routing Registry'", false) !== false;
}

/**
 * Keep what a check or import of a registry found.  The columns given are
 * set, and the others keep what an earlier run set, so a failed import
 * leaves the counts of the records it kept.
 *
 * @param string               $source The registry
 * @param array<string, mixed> $values By column of plugin_flowview_irr_imports; last_check is now unless given
 *
 * @return bool False when the table could not be created or the row could not be written
 */
function flowview_irr_record(string $source, array $values): bool {
	if (!flowview_irr_imports_create()) {
		return false;
	}

	$values += ['last_check' => time()];

	if (isset($values['message'])) {
		$values['message'] = mb_substr((string) $values['message'], 0, 255);
	}

	$columns = array_keys($values);
	$insert  = array_merge(['source'], isset($values['tables']) ? [] : ['tables'], $columns);
	$params  = array_merge([$source], isset($values['tables']) ? [] : ['[]'], array_values($values));

	return flowview_db_execute_prepared('INSERT INTO plugin_flowview_irr_imports
		(`' . implode('`, `', $insert) . '`)
		VALUES (' . implode(', ', array_fill(0, cacti_sizeof($insert), '?')) . ')
		ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn ($column) => "`$column` = VALUES(`$column`)", $columns)),
		$params, false) !== false;
}

/**
 * Keep a successful import of a registry: its serial, how long it took, the
 * records of each table it stored and what it found wrong with them.
 *
 * @param string $source  The registry
 * @param string $serial  The serial it was loaded at
 * @param array  $stats   Counts by registry table, as flowview_irr_add_counts() keeps them
 * @param array  $quality The records without a date, the values cut short and the attributes without a column
 * @param float  $time    Seconds the import took
 *
 * @return bool False when the table could not be created or the row could not be written
 */
function flowview_irr_record_import(string $source, string $serial, array $stats, array $quality, float $time): bool {
	$totals = flowview_irr_total_counts($stats);
	$tables = [];
	$now    = time();

	ksort($stats);

	foreach ($stats as $table => $counts) {
		if ($counts['records'] > 0) {
			$tables[$table] = $counts['records'];
		}
	}

	return flowview_irr_record($source, [
		'serial'       => $serial,
		'status'       => 'ok',
		'message'      => '',
		'last_check'   => $now,
		'last_current' => $now,
		'last_import'  => $now,
		'duration'     => round($time, 2),
		'records'      => $totals['records'],
		'new_records'  => $totals['new'],
		'updated'      => $totals['updated'],
		'removed'      => $totals['removed'],
		'undated'      => (int) ($quality['undated'] ?? 0),
		'too_long'     => (int) ($quality['too_long'] ?? 0),
		'unknown'      => (int) ($quality['unknown'] ?? 0),
		'tables'       => (string) json_encode($tables),
	]);
}

/**
 * Count the records of the registries loaded before their imports were kept,
 * so the IRR cards of the Dashboard have them from the upgrade on, where they
 * would have them only after the next change of each registry.  Each table is
 * read once, for every registry that needs it, and a registry whose counts are
 * kept is left as it is, so this does nothing once every registry is counted.
 *
 * A check that runs before the upgrade keeps a row with no counts: its counts
 * are filled in here, and its status, message and times are left as they are.
 *
 * @return bool False when an import is running, or the table or the counts could not be read, or a row could not be written
 */
function flowview_irr_imports_seed(): bool {
	if (!flowview_irr_imports_create()) {
		return false;
	}

	// an import finishing between the read and the writes below would have its row overwritten with older counts
	if (!flowview_lock_acquire('flowview_irr_import', FLOWVIEW_LOCK_ALTER_TTL)) {
		return false;
	}

	try {
		return flowview_irr_imports_seed_locked();
	} finally {
		flowview_lock_release('flowview_irr_import');
	}
}

/**
 * The count of flowview_irr_imports_seed(), while it holds the import lock.
 *
 * @return bool False when the table or the counts could not be read, or a row could not be written
 */
function flowview_irr_imports_seed_locked(): bool {
	$held = flowview_db_fetch_assoc('SELECT source, serial, last_check, last_import, undated FROM plugin_flowview_irr_imports', false);

	if (!is_array($held)) {
		return false;
	}

	$held    = array_column($held, null, 'source');
	$missing = [];

	foreach (array_keys(flowview_irr_databases()) as $source) {
		$serial = (string) read_config_option("flowview_{$source}_serial", true);

		if ($serial == '') {
			continue;
		}

		if (!isset($held[$source])) {
			$missing[strtoupper($source)] = ['source' => $source, 'records' => 0, 'undated' => 0, 'tables' => [], 'values' => ['serial' => $serial, 'status' => 'counted', 'last_check' => 0]];
		} elseif ((int) $held[$source]['last_import'] == 0 && $held[$source]['undated'] === null) {
			// an import or this count always sets undated, so only a check has kept this row
			$values = ['last_check' => (int) $held[$source]['last_check']];

			if ((string) $held[$source]['serial'] == '') {
				$values['serial'] = $serial;
			}

			$missing[strtoupper($source)] = ['source' => $source, 'records' => 0, 'undated' => 0, 'tables' => [], 'values' => $values];
		}
	}

	if (!cacti_sizeof($missing)) {
		return true;
	}

	foreach (array_keys(flowview_irr_tables()) as $table) {
		if (!flowview_db_table_exists("plugin_flowview_irr_$table")) {
			continue;
		}

		$rows = flowview_db_fetch_assoc("SELECT source, COUNT(*) AS records, SUM(last_modified < '1971-01-01') AS undated
			FROM plugin_flowview_irr_$table
			GROUP BY source", false);

		if (!is_array($rows)) {
			return false;
		}

		foreach ($rows as $row) {
			$key = strtoupper((string) $row['source']);

			if (isset($missing[$key]) && (int) $row['records'] > 0) {
				$missing[$key]['records']        += (int) $row['records'];
				$missing[$key]['undated']        += (int) $row['undated'];
				$missing[$key]['tables'][$table]  = (int) $row['records'];
			}
		}
	}

	$ok = true;

	foreach ($missing as $count) {
		// a registry written here is counted, so the upgrade run again counts only those that failed
		if (!flowview_irr_record($count['source'], $count['values'] + [
			'records' => $count['records'],
			'undated' => $count['undated'],
			'tables'  => (string) json_encode($count['tables']),
		])) {
			$ok = false;
		}
	}

	return $ok;
}

/**
 * @param string|false $import_only A single source to import
 * @param bool         $force       Import even when the serial has not changed
 * @param string       $mirror      Fetch every source from this location instead of its own site
 *
 * @return bool
 */
function flowview_check_databases($import_only = false, bool $force = false, string $mirror = ''): bool {
	$databases = flowview_irr_databases();

	$supported_tables = [
		'as_block',
		'as_set',
		'aut_num',
		'domain',
		'filter_set',
		'inetnum',
		'inet_rtr',
		'irt',
		'mntner',
		'organisation',
		'peering_set',
		'person',
		'poem',
		'poetic_form',
		'role',
		'route',
		'route_set',
		'rtr_set'
	];

	if (function_exists('curl_init')) {
		$ch = curl_init();
	} else {
		cacti_log('ERROR: Unable to query Databases ensure php-curl is installed', true, 'FLOWVIEW');

		return false;
	}

	// the imports work on the same tables and serials, and one can take hours
	if (!flowview_lock_acquire('flowview_irr_import', FLOWVIEW_LOCK_ALTER_TTL)) {
		cacti_log('IRR UPDATE: WARNING: Not started, another import is still running', true, 'FLOWVIEW');

		return false;
	}

	flowview_irr_remove_old_directories();

	/* other local accounts can write to the shared temporary directory, so a file
	 * already there under the name of a database must not be taken for a download */
	$directory = sys_get_temp_dir() . '/flowview-irr-' . bin2hex(random_bytes(8));

	if (!mkdir($directory, 0700)) {
		cacti_log("ERROR: Unable to create the IRR download directory $directory", true, 'FLOWVIEW');

		flowview_lock_release('flowview_irr_import');

		return false;
	}

	// the registries add attributes and lengthen values, so the tables of an older install are brought up to date first
	if (!flowview_irr_schema_upgrade()) {
		cacti_log('IRR UPDATE: WARNING: Unable to add or widen the columns of the registry tables, so some values will not be stored in full', true, 'FLOWVIEW');
	}

	if (!flowview_irr_prune_retired()) {
		cacti_log('IRR UPDATE: WARNING: Unable to remove all the records of a retired registry, the next import tries again', true, 'FLOWVIEW');
	}

	$proxy          = read_config_option('settings_proxy_server');
	$proxy_user     = read_config_option('settings_proxy_user');
	$proxy_password = read_config_option('settings_proxy_password');

	curl_setopt($ch, CURLOPT_HEADER, false);
	curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept:application/json']);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	flowview_curl_limit_redirects($ch);
	curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 120);
	curl_setopt($ch, CURLOPT_TIMEOUT, 1200);

	if ($proxy != '') {
		curl_setopt($ch, CURLOPT_PROXY, $proxy);

		// cURL decodes the proxy login
		if ($proxy_user != '') {
			curl_setopt($ch, CURLOPT_PROXYUSERPWD, rawurlencode((string) $proxy_user) . ':' . rawurlencode((string) $proxy_password));
		}
	}

	foreach($databases as $source => $details) {
		$ftp_base  = rtrim($mirror != '' ? $mirror : $details['ftp'], '/');

		if ($import_only !== false && $import_only != $source) {
			continue;
		}

		$last_serial = read_config_option("flowview_{$source}_serial");

		$url = $ftp_base . '/' . $details['serial'];

		flowview_debug("Checking the Serial of IRR Source:$source at $url");

		$source_ch = flowview_irr_source_handle($ch, $details, $mirror);

		curl_setopt($source_ch, CURLOPT_URL, $url );

		// a request that fails is made once more
		for ($attempt = 0; $attempt < 2; $attempt++) {
			$response     = curl_exec($source_ch);
			$error_string = flowview_irr_transfer_error($url, curl_errno($source_ch), (int) curl_getinfo($source_ch, CURLINFO_RESPONSE_CODE));

			if ($error_string == '') {
				break;
			}
		}

		$curr_serial  = trim((string) $response);

		if ($error_string != '') {
			cacti_log("ERROR: Unable to Download Databases $source, Error: $error_string", true, 'FLOWVIEW');
			flowview_irr_record($source, ['status' => 'unreachable', 'message' => $error_string]);
			continue;
		}

		if ($curr_serial == '') {
			cacti_log("ERROR: Databases $source, Empty Serial", true, 'FLOWVIEW');
			flowview_irr_record($source, ['status' => 'failed', 'message' => 'The Serial is empty']);
			continue;
		}

		if (!ctype_digit($curr_serial)) {
			cacti_log("ERROR: Databases $source, the Serial is not a number", true, 'FLOWVIEW');
			flowview_irr_record($source, ['status' => 'failed', 'message' => 'The Serial is not a number']);
			continue;
		}

		if ($force) {
			cacti_log("IRR UPDATE: Forced Run, IRR Source:$source, Current Serial:$curr_serial, Last Serial:$last_serial", true, 'FLOWVIEW', POLLER_VERBOSITY_LOW);
		} else {
			cacti_log("IRR UPDATE: IRR Source:$source, Current Serial:$curr_serial, Last Serial:$last_serial", true, 'FLOWVIEW', POLLER_VERBOSITY_LOW);
		}

		if (($force || $import_only !== false) || (($last_serial == '' || $curr_serial != $last_serial) && $curr_serial != '')) {
			if (!is_array($details['files'])) {
				$details['files'] = [$details['files']];
			}

			foreach($supported_tables as $table) {
				flowview_db_execute_prepared("UPDATE plugin_flowview_irr_$table SET present = 0 WHERE source = ?", [$source]);
			}

			$files_broken = false;
			$failure      = '';
			$imported     = 0;
			$stats        = [];
			$quality      = [];
			$source_start = microtime(true);

			foreach($details['files'] as $file) {
				cacti_log("IRR UPDATE: Downloading {$file}", true, 'FLOWVIEW', POLLER_VERBOSITY_MEDIUM);

				$local_file  = "$directory/$file";
				$remote_file = "$ftp_base/$file";

				flowview_debug("Downloading $remote_file");

				/* downloaded with the curl handle, which has the proxy, so nothing goes through a shell */
				$return_var = flowview_irr_download($source_ch, $remote_file, $local_file);

				if ($return_var == 0) {
					flowview_debug(sprintf('Downloaded %s, %d bytes', $file, filesize($local_file)));

					cacti_log("IRR UPDATE: Importing Database File: $file", true, 'FLOWVIEW', POLLER_VERBOSITY_MEDIUM);

					if (filesize($local_file) > 0) {
						if (!flowview_update_database($source, $local_file, $imported, $stats, $quality)) {
							cacti_log("IRR UPDATE: ERROR: Failed to import Database File: $local_file", true, 'FLOWVIEW');
							$files_broken = true;
							$failure      = $failure ?: "Unable to import $file";
						}
					} else {
						cacti_log("IRR UPDATE: WARNING: File: $local_file is empty", true, 'FLOWVIEW');
						$files_broken = true;
						$failure      = $failure ?: "$file is empty";
					}
				} else {
					$files_broken = true;
					$failure      = $failure ?: "Unable to download $file";
				}

				if (file_exists($local_file)) {
					unlink($local_file);
				}
			}

			// a file can hold only sections that are not imported, but a source can not
			if (!$files_broken && $imported == 0) {
				cacti_log("IRR UPDATE: ERROR: No records found for IRR Source:$source, keeping the existing ones", true, 'FLOWVIEW');
				$files_broken = true;
				$failure      = 'No records were found';
			}

			$cleanup_ok = false;

			if (!$files_broken) {
				$cleanup_ok = true;

				foreach($supported_tables as $table) {
					if (flowview_db_execute_prepared("DELETE FROM plugin_flowview_irr_$table WHERE present = 0 AND source = ?", [$source]) === false) {
						$cleanup_ok = false;
					} else {
						$removed = (int) flowview_db_affected_rows();

						if ($removed > 0) {
							flowview_irr_add_counts($stats, $table, 0, 0, $removed);
						}
					}
				}
			}

			flowview_irr_log_counts($source, $stats, microtime(true) - $source_start);

			if ($cleanup_ok) {
				/* advance the serial only after every cleanup query has completed and the import
				 * is kept for the Dashboard, so a failed write (or an interrupted run) retries
				 * next time instead of being skipped */
				if (flowview_irr_record_import($source, $curr_serial, $stats, $quality, microtime(true) - $source_start)) {
					set_config_option("flowview_{$source}_serial", $curr_serial);
				} else {
					cacti_log("IRR UPDATE: WARNING: Unable to keep the import of IRR Source:$source for the Dashboard, the next run imports it again", true, 'FLOWVIEW');
				}
			} else {
				// the duration shown is that of the last successful import, which the counts kept are from
				flowview_irr_record($source, ['status' => 'failed', 'message' => $failure ?: 'Unable to remove the records the registry no longer has']);
			}
		} else {
			flowview_debug("Skipping IRR Source:$source, its Serial $curr_serial did not change");

			$now = time();

			flowview_irr_record($source, ['status' => 'unchanged', 'message' => '', 'serial' => $curr_serial, 'last_check' => $now, 'last_current' => $now]);
		}
	}

	rmdir($directory);

	flowview_lock_release('flowview_irr_import');

	return true;
}

/**
 * @param mixed $source
 * @param string|false $irr_file
 * @param int          $imported Raised by the number of records found in the file
 * @param array        $stats    Raised by the counts of the records stored, by registry table
 * @param array        $quality  Raised by the records without a date (undated), the values cut short (too_long) and the values without a column (unknown)
 *
 * @return bool
 */
function flowview_update_database($source, $irr_file = false, int &$imported = 0, array &$stats = [], array &$quality = []): bool {
	if ($irr_file === false) {
		cacti_log(sprintf('IRR UPDATE: WARNING: Unable to open IRR database file %s as it was not specified', $irr_file), true, 'FLOWVIEW');
		return false;
	}

	/* checked in full first, as a file that is cut off would replace the old records
	 * with a part of the new ones; gzopen() also reads plain text */
	if (!flowview_irr_file_complete($irr_file)) {
		cacti_log(sprintf('IRR UPDATE: WARNING: IRR database file %s is not a complete gzip file', $irr_file), true, 'FLOWVIEW');
		return false;
	}

	$file = gzopen($irr_file, 'r');

	if ($file === false) {
		cacti_log(sprintf('IRR UPDATE: WARNING: Unable to open IRR database file %s', $irr_file), true, 'FLOWVIEW');
		return false;
	}

	$record       = [];
	$prefixes     = [];
	$column       = '';
	$skip         = false;
	$source       = strtoupper($source);
	$records      = [];
	$record_nums  = [];
	$prevc        = '';
	$section      = '';
	$curr_section = '';
	$start        = microtime(true);
	$file_stats   = [];
	$limits       = [];
	$unknown      = [];
	$too_long     = [];
	$undated      = 0;

	$supported_sections = [
		'as-block',
		'as-set',
		'aut-num',
		'domain',
		'filter-set',
		'inetnum',
		'inet6num',
		'inet-rtr',
		'irt',
		'mntner',
		'organisation',
		'peering-set',
		'person',
		'poem',
		'poetic-form',
		'role',
		'route',
		'route6',
		'route-set',
		'rtr-set',
	];

	$unsupported_sections = [
		'key-cert',
	];

	/* prime the template records with base columns */
	foreach($supported_sections as $section) {
		$section    = str_replace('6', '', $section);
		$db_section = str_replace('-', '_', $section);
		$db_table   = "plugin_flowview_irr_$db_section";
		$columns    = flowview_db_get_table_column_types($db_table);
		$i          = 0;

		$prefixes[$section] = '(';

		foreach($columns as $name => $details) {
			// the database works out a generated column, such as the sort key of a route, itself
			if (stripos((string) $details['extra'], 'GENERATED') !== false) {
				continue;
			}

			$prefixes[$section] .= ($i > 0 ? ', ':'') . "`{$name}`";

			if ($name == 'source') {
				$record[$section][$name] = strtoupper($source);
			} else {
				$record[$section][$name] = '';
			}

			$limit = flowview_irr_column_limit((string) $details['type']);

			if ($limit !== null) {
				$limits[$section][$name] = $limit;
			}

			$i++;
		}

		$prefixes[$section] .= ')';
	}

	$i = 0;
	$j = 0;

	$warnings        = 0;
	$section_clue    = '';
	$line_no         = 1;
	$total_count     = 0;
	$skip            = true; // until the first record starts
	$prev_section    = '';
	$prev_db_column  = '';
	$prev_irr_column = '';
	$name_remove_ct  = 1;
	$sections_done   = 0;
	/** @var array<string, int> $record_num */
	$record_num = [];

	$inserted = true;

	while (is_string($line = flowview_irr_read_line($file))) {
		if (substr($line, 0, 1) == '#') {
			// Ignore comment
			$line_no++;
			continue;
		}

		$col_parts = explode(':', $line, 2);

		// Skip section breaks, we are smart enough to handle
		if (trim($line) == '') {
			$line_no++;
			continue;
		}

		if (trim(substr($line, 0, 16)) == '' || substr($line, 0, 1) == '+') {
			if (substr($line, 0, 1) == '+') {
				$line[0] = ' ';
			}

			$irr_column = $prev_irr_column;

			$db_column = $prev_db_column;
			$col_value = trim($line);
		} else {
			if (cacti_sizeof($col_parts) == 2) {
				$irr_column = $col_parts[0];
				$irr_column = str_replace('6', '', $irr_column);

				// We keep IPv4 and IPv6 together
				$db_column  = str_replace('-', '_', $irr_column);

				$col_value  = trim($col_parts[1]);
			} else {
				$irr_column = $prev_irr_column;

				$db_column = $prev_db_column;
				$col_value = trim($line);
			}
		}

		if ($irr_column != '') {
			if ($irr_column != '' && in_array($irr_column, $supported_sections, true)) {
				$prev_section = $section;

				// Let's not eat too much memory
				if ($sections_done > 10000) {
					$sections_done = 0;

					if (!flowview_insert_irr_sections($records, $prefixes, $supported_sections, $file_stats, $limits, $too_long, $undated)) {
						$inserted = false;
					}

					$records    = [];
					$record_num = [];
				} else {
					$sections_done++;
				}

				$skip    = false;
				$section = $irr_column;
				$imported++;

				if (!isset($record_num[$section])) {
					$record_num[$section] = 1;
				} else {
					$record_num[$section]++;
				}

				if ($section == 'person') {
					if ($col_value == 'Name Removed') {
						$col_value = "Name Removed ($name_remove_ct)";
						$name_remove_ct++;
					}
				}

				if (isset($record[$section])) {
					$records[$section][$record_num[$section]] = $record[$section];
				} else {
					$records[$section][$record_num[$section]] = [];
				}

				$records[$section][$record_num[$section]][$db_column] = $col_value;
				$records[$section][$record_num[$section]]['present']  = 1;

				$cur_section  = $section;
			} elseif (in_array($irr_column, $unsupported_sections, true)) {
				$skip = true;
			} elseif (!$skip) {
				if (trim(substr($line, 0, 16)) == '') {
					// the continuation of an attribute without a column was counted with its first line
					if (isset($records[$section][$record_num[$section]][$db_column])) {
						if ($records[$section][$record_num[$section]][$db_column] != '') {
							$records[$section][$record_num[$section]][$db_column] .= PHP_EOL . $col_value;
						} else {
							$records[$section][$record_num[$section]][$db_column]  = $col_value;
						}
					}
				} elseif (substr($line, 0, 1) == '+') {
					if ($records[$section][$record_num[$section]][$db_column] != '') {
						$records[$section][$record_num[$section]][$db_column] .= PHP_EOL . trim(str_replace('+', '', $col_value));
					}
				} elseif (trim($line) == '') {
					// Unreached, or should be
				} else {
					if ($db_column != 'source') {
						if ($db_column == 'last_modified' || $db_column == 'created') {
							$col_value = date('Y-m-d H:i:s', (int) strtotime($col_value));
						}

						if (!isset($records[$section][$record_num[$section]][$db_column])) {
							$unknown[$section][$db_column] = ($unknown[$section][$db_column] ?? 0) + 1;
						} elseif ($records[$section][$record_num[$section]][$db_column] != '') {
							$records[$section][$record_num[$section]][$db_column] .= PHP_EOL . $col_value;
						} else {
							$records[$section][$record_num[$section]][$db_column]  = $col_value;
						}
					}

					$prev_db_column = $db_column;
				}

				if ($irr_column != '') {
					$prev_irr_column = $irr_column;
				}
			}
		}

		$line_no++;

		if ($line_no % 1000000 == 0) {
			$total_count++;

			flowview_debug("Processed {$total_count}M lines");
		}
	}

	gzclose($file);

	if ($line === false) {
		cacti_log(sprintf('IRR UPDATE: ERROR: Unable to read IRR database file %s to its end', $irr_file), true, 'FLOWVIEW');
		$inserted = false;
	}

	if (!flowview_insert_irr_sections($records, $prefixes, $supported_sections, $file_stats, $limits, $too_long, $undated)) {
		$inserted = false;
	}

	$end = microtime(true);

	flowview_irr_log_schema_issues(strtolower($source), basename($irr_file), $unknown, $too_long);

	$quality['undated']  = ($quality['undated'] ?? 0) + $undated;
	$quality['too_long'] = ($quality['too_long'] ?? 0) + array_sum(array_map(fn ($columns) => array_sum(array_column($columns, 'count')), $too_long));
	$quality['unknown']  = ($quality['unknown'] ?? 0) + array_sum(array_map('array_sum', $unknown));

	ksort($file_stats);

	foreach ($file_stats as $category => $counts) {
		flowview_debug(sprintf('File:%s Category:%s Records:%d New:%d Updated:%d', basename($irr_file), $category, $counts['records'], $counts['new'], $counts['updated']));

		flowview_irr_add_counts($stats, $category, $counts['records'], $counts['new']);
	}

	$totals = flowview_irr_total_counts($file_stats);

	cacti_log(sprintf('STATS IRR UPDATE: Time:%0.2f File:%s Source:%s Records:%d New:%d Updated:%d', $end - $start, basename($irr_file), strtolower($source), $totals['records'], $totals['new'], $totals['updated']), true, 'SYSTEM');

	return $inserted;
}

/**
 * @param mixed $records
 * @param mixed $prefixes
 * @param mixed $supported_sections
 * @param array $stats              Counts of the records stored, by registry table
 * @param array $limits             The size of each column, by section, as flowview_irr_column_limit() gives it
 * @param array $too_long           Raised by the values longer than their column, by section and column
 * @param int   $undated            Raised by the records stored without a date of their last change
 *
 * @return bool True when every batch insert succeeded, false if any failed.
 */
function flowview_insert_irr_sections(&$records, &$prefixes, &$supported_sections, array &$stats = [], array $limits = [], array &$too_long = [], int &$undated = 0): bool {
	$ok = true;

	/* do the table inserts now */
	foreach($supported_sections as $section) {
		if (isset($records[$section])) {
			$db_section   = str_replace('-', '_', $section);
			$db_table     = "plugin_flowview_irr_$db_section";
			$sql_prefix   = "INSERT INTO $db_table {$prefixes[$section]} VALUES ";
			$sql_suffix   = flowview_get_upsert_suffix($db_table);
			$section_rows = $records[$section];

			$section_chunks = array_chunk($section_rows, 100);

			foreach($section_chunks as $section_chunk) {
				$sql_params = [];
				$sql_insert = $sql_prefix;

				foreach($section_chunk as $index => $row) {
					// a registry without last-modified dates, such as BELL or AFRINIC, dates its changes in its changed lines
					if (isset($row['last_modified'], $row['changed']) && ($row['last_modified'] == '' || $row['last_modified'] == '0000-00-00 00:00:00')) {
						$row['last_modified'] = flowview_irr_changed_date((string) $row['changed']);
					}

					// empty, the zero date, or a date strtotime() could not read, which became 1970
					if ((string) ($row['last_modified'] ?? '') < '1971') {
						$undated++;
					}

					$columns     = cacti_sizeof($row);
					$sql_insert .= ($index > 0 ? ', ':'') . ' (' . trim(str_repeat('?, ', $columns), ', ') . ')';

					foreach($row as $name => $column) {
						// the database cuts a value that does not fit, without an error unless it is in strict mode
						if (isset($limits[$section][$name])) {
							$length = flowview_irr_oversize((string) $column, $limits[$section][$name]);

							if ($length > 0) {
								$too_long[$section][$name] ??= $limits[$section][$name] + ['count' => 0, 'longest' => 0];
								$too_long[$section][$name]['count']++;
								$too_long[$section][$name]['longest'] = max($too_long[$section][$name]['longest'], $length);
							}
						}

						$sql_params[] = $column;
					}
				}

				if (flowview_db_execute_prepared($sql_insert . $sql_suffix, $sql_params) === false) {
					$ok = false;
				} else {
					/* the import clears the present flag of the registry's records first, so the
					 * upsert changes every record it finds: 2 affected rows, where a new one is 1 */
					$rows     = cacti_sizeof($section_chunk);
					$affected = (int) flowview_db_affected_rows();

					flowview_irr_add_counts($stats, $db_section, $rows, max(0, min($rows, 2 * $rows - $affected)));
				}
			}
		}
	}

	return $ok;
}

/**
 * The date of the latest change of a registry object from its changed
 * attribute, whose lines are an address and a YYYYMMDD date (RFC 2622).
 *
 * @param string $changed The changed lines of the object
 *
 * @return string The date at midnight, or '' when no line has a valid date
 */
function flowview_irr_changed_date(string $changed): string {
	$latest = '';

	// the date follows the address, which may hold eight digits itself
	preg_match_all('/^[ \t]*\S+[ \t]+(\d{4})(\d{2})(\d{2})(?!\S)/m', $changed, $matches, PREG_SET_ORDER);

	foreach ($matches as [, $year, $month, $day]) {
		if (checkdate((int) $month, (int) $day, (int) $year) && "$year$month$day" > $latest) {
			$latest = "$year$month$day";
		}
	}

	return $latest == '' ? '' : substr($latest, 0, 4) . '-' . substr($latest, 4, 2) . '-' . substr($latest, 6, 2) . ' 00:00:00';
}

/**
 * Adds records to the counts of a registry table, creating them when needed.
 *
 * @param array  $stats    Counts of records, new, updated and removed, by table
 * @param string $category The registry table, such as route or aut_num
 * @param int    $records  Records stored
 * @param int    $new      Of the records stored, those that were not in the table
 * @param int    $removed  Records removed as the registry no longer has them
 *
 * @return void
 */
function flowview_irr_add_counts(array &$stats, string $category, int $records, int $new, int $removed = 0): void {
	if (!isset($stats[$category])) {
		$stats[$category] = ['records' => 0, 'new' => 0, 'updated' => 0, 'removed' => 0];
	}

	$stats[$category]['records'] += $records;
	$stats[$category]['new']     += $new;
	$stats[$category]['updated'] += $records - $new;
	$stats[$category]['removed'] += $removed;
}

/**
 * @param array $stats Counts by registry table, as flowview_irr_add_counts() keeps them
 *
 * @return array The counts of every table added together
 */
function flowview_irr_total_counts(array $stats): array {
	$totals = ['records' => 0, 'new' => 0, 'updated' => 0, 'removed' => 0];

	foreach ($stats as $counts) {
		foreach ($totals as $key => $value) {
			$totals[$key] += $counts[$key];
		}
	}

	return $totals;
}

/**
 * Logs, and prints on the command line, the records of each table of a
 * registry that were stored, new, updated and removed, and their totals.
 *
 * @param string $source The registry
 * @param array  $stats  Counts by registry table, as flowview_irr_add_counts() keeps them
 * @param float  $time   Seconds the registry took
 *
 * @return void
 */
function flowview_irr_log_counts(string $source, array $stats, float $time): void {
	ksort($stats);

	foreach ($stats as $category => $counts) {
		cacti_log(sprintf('STATS IRR UPDATE: Source:%s Category:%s Records:%d New:%d Updated:%d Removed:%d', $source, $category, $counts['records'], $counts['new'], $counts['updated'], $counts['removed']), true, 'SYSTEM');
	}

	$totals = flowview_irr_total_counts($stats);

	cacti_log(sprintf('STATS IRR UPDATE: Time:%0.2f Source:%s Records:%d New:%d Updated:%d Removed:%d', $time, $source, $totals['records'], $totals['new'], $totals['updated'], $totals['removed']), true, 'SYSTEM');
}

/**
 * @param string $value A value to store
 * @param array  $limit Its column's size, as flowview_irr_column_limit() gives it
 *
 * @return int The length of the value in the column's unit when it does not fit, else 0
 */
function flowview_irr_oversize(string $value, array $limit): int {
	$bytes = strlen($value);

	// a character takes at least a byte, so a value that fits in bytes fits
	if ($bytes <= $limit['size']) {
		return 0;
	}

	$length = $limit['unit'] == 'bytes' ? $bytes : mb_strlen($value, 'UTF-8');

	return $length > $limit['size'] ? $length : 0;
}

/**
 * Logs, once for each table and column of a registry file, the attributes the
 * tables have no column for and the values longer than their column.
 *
 * @param string $source   The registry
 * @param string $file     The file of the registry
 * @param array  $unknown  The values not stored, by section and attribute
 * @param array  $too_long The values too long, by section and column, with the column's size
 *
 * @return void
 */
function flowview_irr_log_schema_issues(string $source, string $file, array $unknown, array $too_long): void {
	foreach ($unknown as $section => $columns) {
		foreach ($columns as $column => $count) {
			cacti_log(sprintf('IRR UPDATE: WARNING: Source:%s File:%s Table:plugin_flowview_irr_%s has no column for the attribute %s, so its %d values were not stored', $source, $file, str_replace('-', '_', $section), str_replace('_', '-', $column), $count), true, 'FLOWVIEW');
		}
	}

	foreach ($too_long as $section => $columns) {
		foreach ($columns as $column => $issue) {
			cacti_log(sprintf('IRR UPDATE: WARNING: Source:%s File:%s Table:plugin_flowview_irr_%s Column:%s is %s, but %d values were longer, up to %d %s, so the database cut them to fit, or refused them in strict mode', $source, $file, str_replace('-', '_', $section), $column, $issue['type'], $issue['count'], $issue['longest'], $issue['unit']), true, 'FLOWVIEW');
		}
	}
}

/**
 * @param mixed $db_table
 *
 * @return mixed
 */
function flowview_get_upsert_suffix($db_table) {
	static $suffixes = [];

	if (isset($suffixes[$db_table])) {
		return $suffixes[$db_table];
	}

	$suffix = '';

	// a generated column, such as the sort key of a route, is worked out by the database
	$columns = flowview_db_fetch_assoc("SELECT COLUMN_NAME
		FROM `information_schema`.`columns`
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = '$db_table'
		AND COLUMN_KEY != 'PRI'
		AND EXTRA NOT LIKE '%GENERATED%'");

	if (cacti_sizeof($columns)) {
		foreach($columns as $col) {
			$col = $col['COLUMN_NAME'];

			if ($col != 'present') {
				$suffix .= ($suffix == '' ? ' ON DUPLICATE KEY UPDATE ':', ') . " `$col` = VALUES(`$col`)";
			} else {
				$suffix .= ($suffix == '' ? ' ON DUPLICATE KEY UPDATE ':', ') . " `$col` = 1";
			}
		}
	}

	$suffixes[$db_table] = $suffix;

	return $suffix;
}

/**
 * @param mixed $host
 *
 * @return mixed
 */
function flowview_check_for_private_network($host) {
	if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
		$parts = explode('.', $host);

		if ($parts[0] == '172' && $parts[1] >= 16 && $parts[1] <= 31) {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		} elseif ($parts[0] . '.' . $parts[1] == '192.168') {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		} elseif ($parts[0] . '.' . $parts[1] . '.' . $parts[2] == '192.0.0') {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		} elseif ($parts[0] . '.' . $parts[1] == '169.254') {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		} elseif ($parts[0] . '.' . $parts[1] == '198.18') {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		} elseif ($parts[0] . '.' . $parts[1] == '198.19') {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		} elseif ($parts[0] == '10') {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		} elseif ($parts[0] == '127') {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		} elseif ($parts[0] . '.' . $parts[1] . '.' . $parts[2] == '198.51.100') {
			return 'ip-' . str_replace('.', '-', $host) . '.testnet2.private.net';
		} elseif ($parts[0] . '.' . $parts[1] . '.' . $parts[2] == '203.0.113') {
			return 'ip-' . str_replace('.', '-', $host) . '.testnet3.private.net';
		} elseif ($parts[0] >= 224 && $parts[0] <= 239) {
			return 'ip-' . str_replace('.', '-', $host) . '.mcast.net';
		} elseif ($parts[0] >= 240 && $parts[0] <= 255) {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		}
	} elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
		$bin = inet_pton($host);
		$b0  = ord($bin[0]);
		$b1  = ord($bin[1]);

		if ($b0 == 0xff) {
			return 'ip-' . str_replace('.', '-', $host) . '.mcast.net';
		} elseif ($b0 == 0xfe && ($b1 & 0xc0) == 0x80) {
			return 'ip-' . str_replace('.', '-', $host) . '.linklocal.net';
		} elseif (($b0 & 0xfe) == 0xfc || $bin === inet_pton('::1')) {
			return 'ip-' . str_replace('.', '-', $host) . '.private.net';
		}
	}

	return $host;
}

/**
 * Whether a value is an IPv4 or IPv6 address with a prefix length.
 *
 * @param mixed $cidr
 *
 * @return bool
 */
function flowview_is_cidr($cidr): bool {
	if (!is_string($cidr) || substr_count($cidr, '/') != 1) {
		return false;
	}

	[$address, $length] = explode('/', $cidr);

	if (!ctype_digit($length)) {
		return false;
	}

	if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
		return (int) $length <= 32;
	}

	if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
		return (int) $length <= 128;
	}

	return false;
}

/**
 * flowview_curl_limit_redirects - Follow only a few redirects, and only to
 * HTTPS, so a lookup or download cannot be sent somewhere else.
 *
 * @param mixed $ch A curl handle
 *
 * @return void
 */
function flowview_curl_limit_redirects($ch): void {
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
	curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
	curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
}

/**
 * The origin AS a whois provider gives for a network.  whois is run without
 * a shell, with the network after "--" so it can not be read as an option,
 * and only for a well formed CIDR.
 *
 * @param string $whois_path The whois binary
 * @param string $provider   The whois provider, such as whois.radb.net
 * @param string $cidr       The network
 *
 * @return string The origin AS, or '' when there is none
 */
function flowview_whois_origin(string $whois_path, string $provider, string $cidr): string {
	if ($provider == '' || !flowview_is_cidr($cidr) || !file_exists($whois_path) || !is_executable($whois_path)) {
		return '';
	}

	$pipes   = [];
	$process = proc_open([$whois_path, '-h', $provider, '--', $cidr], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

	$output  = '';

	if (is_resource($process)) {
		$output = (string) stream_get_contents($pipes[1]);

		fclose($pipes[1]);
		proc_close($process);
	}

	return flowview_whois_parse_origin($output);
}

/**
 * The first origin of a whois answer.
 *
 * @param string $output The whois answer
 *
 * @return string The origin AS, or '' when there is none
 */
function flowview_whois_parse_origin(string $output): string {
	return preg_match('/^origin:[ \t]*(\S+)/mi', $output, $matches) ? $matches[1] : '';
}

/**
 * @param mixed  $host
 * @param string $base_url Where the ARIN REST whois is
 *
 * @return mixed
 */
function flowview_get_owner_from_arin($host, string $base_url = 'https://whois.arin.net/rest/ip/') {
	static $curlgood = true;

	// only an address is looked up, so nothing else can reach the request path
	if (!is_string($host) || $host == '0.0.0.0' || filter_var($host, FILTER_VALIDATE_IP) === false) {
		return false;
	}

	$whois_provider = read_config_option('flowview_whois_provider');
	$whois_path     = read_config_option('flowview_path_whois');

	if (function_exists('curl_init')) {
		$ch = curl_init();
	} else {
		cacti_log('ERROR: Unable to query Arin ensure php-curl is installed', true, 'FLOWVIEW');

		return false;
	}

	$proxy          = read_config_option('settings_proxy_server');
	$proxy_user     = read_config_option('settings_proxy_user');
	$proxy_password = read_config_option('settings_proxy_password');

	// a colon is valid in a path, and ARIN takes IPv6 addresses with it as they are
	curl_setopt($ch, CURLOPT_URL, $base_url . str_replace('%3A', ':', rawurlencode($host)));
	curl_setopt($ch, CURLOPT_HEADER, false);
	curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept:application/json']);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	flowview_curl_limit_redirects($ch);
	curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 40);
	curl_setopt($ch, CURLOPT_TIMEOUT, 400);

	if ($proxy != '') {
		curl_setopt($ch, CURLOPT_PROXY, $proxy);

		// cURL decodes the proxy login
		if ($proxy_user != '') {
			curl_setopt($ch, CURLOPT_PROXYUSERPWD, rawurlencode((string) $proxy_user) . ':' . rawurlencode((string) $proxy_password));
		}
	}

	$response = curl_exec($ch);

	$curl_errno = curl_errno($ch);
	$curl_error = curl_error($ch);

	if ($curl_errno > 0) {
		$curlgood = false;

		return false;
	} elseif ($response != '') {
		$json = json_decode((string) $response, true);

		if (isset($json['net']) && is_array($json['net'])) {
			$net       = $json['net'];
			$cidr      = '';
			$net_range = '';
			$net_type  = '';

			$block = $net['netBlocks']['netBlock'] ?? [];

			/* only get the first net block */
			if (isset($block[0]) && is_array($block[0])) {
				$block = $block[0];
			}

			if (is_array($block) && isset($block['startAddress']['$'], $block['cidrLength']['$'])) {
				$cidr      = $block['startAddress']['$'] . '/' . $block['cidrLength']['$'];
				$net_range = $cidr . ' - ' . ($block['endAddress']['$'] ?? '');
				$net_type  = $block['description']['$'] ?? '';
			}

			$name = (string) ($net['name']['$'] ?? '');

			if (isset($net['registrationDate']['$'])) {
				$registration = (int) strtotime((string) $net['registrationDate']['$']);
			} else {
				$registration = 0;
			}

			$parent = (string) ($net['parentNetRef']['@name'] ?? '');

			if (isset($net['originASes']['originAS']['$'])) {
				$origin = $net['originASes']['originAS']['$'];
			} else {
				$origin = flowview_db_fetch_cell_prepared('SELECT origin
					FROM plugin_flowview_irr_route
					WHERE route = ?',
					[$cidr]);

				if ($origin == '') {
					$origin = flowview_whois_origin((string) $whois_path, (string) $whois_provider, (string) $cidr);
				}
			}

			if (isset($net['updateDate']['$'])) {
				$last_changed = (int) strtotime((string) $net['updateDate']['$']);
			} else {
				$last_changed = 0;
			}

			if (isset($net['comment']['line']['$'])) {
				$comments = (string) $net['comment']['line']['$'];

				if (strpos($comments, 'BEGIN CERTIFICATE') !== false) {
					$comments = '';
				}
			} else {
				$comments = '';
			}

			$self         = (string) ($net['rdapRef']['$'] ?? '');
			$alternate    = (string) ($net['ref']['$'] ?? '');

			flowview_db_execute_prepared('INSERT INTO plugin_flowview_arin_information
				(cidr, net_range, name, parent, net_type, origin, registration, last_changed, comments, self, alternate, json_data)
				VALUES (?, ?, ?, ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?), ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE
					name = VALUES(name),
					parent = VALUES(parent),
					net_type = VALUES(net_type),
					last_changed = VALUES(last_changed),
					json_data = VALUES(json_data),
					comments = VALUES(comments)',
				[
					$cidr,
					$net_range,
					$name,
					$parent,
					$net_type,
					$origin,
					$registration,
					$last_changed,
					$comments,
					$self,
					$alternate,
					$response
				]
			);

			$arin_id = flowview_db_fetch_cell_prepared('SELECT id
				FROM plugin_flowview_arin_information
				WHERE cidr = ?',
				[$cidr]);

			if (isset($json['net']['name']['$'])) {
				$dns_name = 'ip-' . str_replace('.', '-', $host) . '.' . strtolower($json['net']['name']['$']) . '.net';

				return ['dns_name' => $dns_name, 'arin_id' => $arin_id];
			} else {
				return false;
			}
		} else {
			return false;
		}
	} else {
		return false;
	}
}

/**
 * @param mixed $host
 * @param bool $domain
 *
 * @return mixed
 */
function flowview_get_domain($host, bool $domain = false) {
	if ($domain === false || $domain === 'false') {
		return $host;
	} elseif (is_ipaddress($host)) {
		return $host;
	} else {
		$parts = explode('.', $host);
		$size  = cacti_sizeof($parts);
		if ($size < 2) {
			return $host;
		}
		return $parts[$size - 2] . '.' . $parts[$size - 1];
	}
}

/**
 * @param mixed $value
 *
 * @return mixed
 */
function flowview_getmax($value) {
	$value = round($value * 1.01, 0);

	$length  = strlen((string) $value) - 2;
	if ($length > 0) {
		$divisor = (int) ('1' . str_repeat('0', $length));
	} else {
		$divisor = 1;
	}

	$temp = $value / $divisor;
	$temp = ceil($temp);

	return $temp * $divisor;
}

/**
 * @param mixed $value
 *
 * @return array
 */
function flowview_autoscale($value): array {
	if ($value < 1000) {
		return  [1, ''];
	} elseif ($value < 1000000) {
		return [1000, 'K'];
	} elseif ($value < 1000000000) {
		return [1000000, 'M'];
	} elseif ($value < 1000000000000) {
		return [1000000000, 'G'];
	} else {
		return [1000000000000, 'P'];
	}
}

/**
 * @param mixed $table
 *
 * @return void
 */
function create_raw_partition($table): void {
	global $config;

	$data = [];
	// Auto increment sequence
	$data['columns'][] = array('name' => 'sequence', 'type' => 'bigint(20)', 'unsigned' => true, 'auto_increment' => true);

	// Listener information
	$data['columns'][] = array('name' => 'listener_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false);

	// Template information for v9 and IPFIX
	$data['columns'][] = array('name' => 'template_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false);

	// Engine Information
	$data['columns'][] = array('name' => 'engine_type', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'engine_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'sampling_interval', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');

	// Router information
	$data['columns'][] = array('name' => 'ex_addr', 'type' => 'varchar(46)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'sysuptime', 'type' => 'bigint(20)', 'NULL' => false, 'default' => '0');

	// Source Details
	$data['columns'][] = array('name' => 'src_addr', 'type' => 'varbinary(16)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'src_domain', 'type' => 'varchar(256)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'src_rdomain', 'type' => 'varchar(80)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'src_as', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'src_if', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'src_prefix', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'src_port', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'src_rport', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');

	// Destination Details
	$data['columns'][] = array('name' => 'dst_addr', 'type' => 'varbinary(16)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'dst_domain', 'type' => 'varchar(256)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'dst_rdomain', 'type' => 'varchar(80)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'dst_as', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'dst_if', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'dst_prefix', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'dst_port', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'dst_rport', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');

	// Post-NAT (translated) Details - issue#110.  Populated only when the
	// exporter's template includes postNAT* fields (Cisco ASA/FTD, Juniper
	// SRX, MikroTik, etc); left at defaults otherwise.
	$data['columns'][] = array('name' => 'post_nat_src_addr', 'type' => 'varbinary(16)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'post_nat_src_domain', 'type' => 'varchar(256)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'post_nat_src_rdomain', 'type' => 'varchar(80)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'post_nat_src_port', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'post_nat_dst_addr', 'type' => 'varbinary(16)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'post_nat_dst_domain', 'type' => 'varchar(256)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'post_nat_dst_rdomain', 'type' => 'varchar(80)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'post_nat_dst_port', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');

	// Generic Information for Combo Reports
	$data['columns'][] = array('name' => 'nexthop', 'type' => 'varchar(48)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'protocol', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');

	// Application (NBAR2 or the vendor equivalent), an id in plugin_flowview_applications, with the other metadata ahead of the counters
	$data['columns'][] = array('name' => 'app_id', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0');

	// Timing for flow reports
	$data['columns'][] = array('name' => 'start_time', 'type' => 'timestamp(6)', 'NULL' => false, 'default' => '0000-00-00');
	$data['columns'][] = array('name' => 'end_time', 'type' => 'timestamp(6)', 'NULL' => false, 'default' => '0000-00-00');

	// Key Performance Data
	$data['columns'][] = array('name' => 'flows', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'packets', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'bytes', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0');

	// Calculated field
	$data['columns'][] = ['name' => 'bytes_ppacket', 'type' => 'double', 'unsigned' => true, 'NULL' => false, 'default' => '0'];

	// Type of service and flags
	$data['columns'][] = array('name' => 'tos', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'flags', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0');

	$data['primary']   = 'sequence';
	$data['keys'][]    = ['name' => 'listener_id', 'columns' => 'listener_id'];
	$data['keys'][]    = ['name' => 'template_id', 'columns' => 'template_id'];
	$data['keys'][]    = ['name' => 'ex_addr', 'columns' => 'ex_addr'];
	$data['keys'][]    = ['name' => 'start_time', 'columns' => 'start_time'];
	$data['keys'][]    = ['name' => 'end_time', 'columns' => 'end_time'];

	$data['type']       = 'InnoDB';
	$data['collate']    = 'latin1_swedish_ci';
	$data['charset']    = 'latin1';
	$data['row_format'] = 'Dynamic';
	$data['comment']    = 'Plugin Flowview - Details Report Data';

	flowview_db_table_create($table, $data);

	// Work around for unicode issues
	flowview_fix_collate_issues();
}

/*
 * flowview_ensure_nat_columns - lazily backfills the post-NAT columns
 * (issue#110) onto a single raw partition table that pre-dates the NAT
 * feature. Mirrors cli/upgrade_nat_columns.php's bulk logic, but is
 * scoped to one table so the collector can call it on demand for whichever
 * partition it is about to insert into, instead of requiring the manual
 * bulk utility to be run first. Safe to call repeatedly; already-upgraded
 * tables are left untouched.
 */
/**
 * @param mixed $table
 *
 * @return void
 */
function flowview_ensure_nat_columns($table): void {
	$nat_columns = [
		'post_nat_src_addr'    => "varbinary(16) NOT NULL DEFAULT ''",
		'post_nat_src_domain'  => "varchar(256) NOT NULL DEFAULT ''",
		'post_nat_src_rdomain' => "varchar(80) NOT NULL DEFAULT ''",
		'post_nat_src_port'    => "int(11) unsigned NOT NULL DEFAULT '0'",
		'post_nat_dst_addr'    => "varbinary(16) NOT NULL DEFAULT ''",
		'post_nat_dst_domain'  => "varchar(256) NOT NULL DEFAULT ''",
		'post_nat_dst_rdomain' => "varchar(80) NOT NULL DEFAULT ''",
		'post_nat_dst_port'    => "int(11) unsigned NOT NULL DEFAULT '0'"
	];

	$adding = [];
	$after  = 'dst_rport';

	foreach ($nat_columns as $column => $definition) {
		if (!flowview_db_column_exists($table, $column, false)) {
			$adding[] = "ADD COLUMN `$column` $definition AFTER `$after`";
		}

		$after = $column;
	}

	if (cacti_sizeof($adding)) {
		flowview_db_execute("ALTER TABLE `$table` " . implode(', ', $adding));
	}
}

/**
 * @return bool
 */
function flowview_fix_collate_issues(): bool {
	global $config;

	return false;
}

/**
 * @return void
 */
function import_flows(): void {
	global $config;

	$flow_directory = read_config_option('path_flows_dir');
	$listeners      = flowview_db_fetch_assoc('SELECT * FROM plugin_flowview_devices');
	$last_date      = time();

	if ($listeners === false) {
		print 'Unable to read the Listeners.' . PHP_EOL;

		return;
	}

	if (file_exists($flow_directory)) {
		foreach($listeners as $l) {
			$dir_iterator = new RecursiveDirectoryIterator($flow_directory . '/' . $l['folder']);
			$iterator = new RecursiveIteratorIterator($dir_iterator, RecursiveIteratorIterator::SELF_FIRST);

			foreach($iterator as $file) {
				if (strpos($file, 'ft-') !== false) {
					$rfile = str_replace(rtrim($flow_directory, '/') . '/', '', $file);

					$parts = explode('/', $rfile);

					$listener_id = $l['id'];

					$start = microtime(true);
					print "Processing file: $rfile";
					flowview_load_flow_file_into_database($file, $listener_id);
					$end = microtime(true);
					print ', Total time ' . round($end - $start, 2) . PHP_EOL;
				}
			}
		}

		set_config_option('flowview_legacy_import_completed', 'true');
		set_config_option('flowview_last', $last_date);
	} else {
		print 'Flow directory does not exist.' . PHP_EOL;
	}
}

/**
 * The flow-export command that reads one legacy flow-tools file, with the
 * program and the file escaped for the shell.
 *
 * @param string $flow_export The flow-export program
 * @param string $file        The flow-tools file
 *
 * @return string
 */
function flowview_flow_export_command(string $flow_export, string $file): string {
	return cacti_escapeshellarg($flow_export) . ' -f2 -mUNIX_SECS,UNIX_NSECS,SYSUPTIME,EXADDR,DFLOWS,DPKTS,DOCTETS,FIRST,LAST,ENGINE_TYPE,ENGINE_ID,SRCADDR,DSTADDR,NEXTHOP,INPUT,OUTPUT,SRCPORT,DSTPORT,PROT,TOS,TCP_FLAGS,SRC_MASK,DST_MASK,SRC_AS,DST_AS < ' . cacti_escapeshellarg($file) . ' 2> /dev/null';
}

/**
 * The arguments of a background flowview_runner.php run, for one query or
 * one shard of it, with the script escaped for the shell.
 *
 * @param string   $base_path The Cacti directory
 * @param int      $query_id  The parallel query
 * @param int|null $shard_id  The shard, or null for the whole query
 * @param bool     $debug     Whether the runner logs its queries
 *
 * @return string
 */
function flowview_runner_arguments(string $base_path, int $query_id, ?int $shard_id = null, bool $debug = false): string {
	return cacti_escapeshellarg($base_path . '/plugins/flowview/flowview_runner.php') .
		' --query-id=' . $query_id .
		($shard_id !== null ? ' --shard-id=' . $shard_id : '') .
		($debug ? ' --debug' : '');
}

/**
 * @param mixed $file
 * @param mixed $listener_id
 *
 * @return void
 */
function flowview_load_flow_file_into_database($file, $listener_id): void {
	$flow_export = read_config_option('path_flowtools') . '/flow-export';

	$data = '';

	if (file_exists($flow_export)) {
		if (is_executable($flow_export)) {
			$data = shell_exec(flowview_flow_export_command($flow_export, (string) $file));
		} else {
			cacti_log('Binary flow-export is not executable for import file ' . $file, false, 'FLOWVIEW');
		}
	} else {
		cacti_log('Can not find flow-export binary for import file ' . $file, false, 'FLOWVIEW');
	}

	$sql = [];
	$sql_prefix = '';

	if ($data != '') {
		$data = explode("\n", $data);

		$dflows_exist = false;
		$dflows_check = false;
		$flows = 0;
		$table_created = false;
		$i = 0;

		foreach($data as $row) {
			$row = trim($row);
			if ($row == '') {
				continue;
			} elseif (substr($row, 0, 1) == '#') {
				if (strpos($row, 'dflows') !== false) {
					$dflows_exist = true;
					$dflows_check = true;
				} else {
					$dflows_exist = false;
				}

				continue;
			}

			$cd = explode(',', $row);

			if (!$dflows_check && cacti_sizeof($cd) == 24) {
				$dflows_exists = true;
				$dflows_check = true;
			} else {
				$dflows_exists = false;
			}

			if ($dflows_exist) {
				list($unix_secs, $unix_nsecs, $sysuptime, $ex_addr, $flows, $packets, $bytes, $start_time, $end_time, $engine_type, $engine_id, $src_addr, $dst_addr, $nexthop, $src_if, $dst_if, $src_port, $dst_port, $protocol, $tos, $flags, $src_prefix, $dst_prefix, $src_as, $dst_as) = $cd;
			} else {
				$flows = 1;

				list($unix_secs, $unix_nsecs, $sysuptime, $ex_addr, $packets, $bytes, $start_time, $end_time, $engine_type, $engine_id, $src_addr, $dst_addr, $nexthop, $src_if, $dst_if, $src_port, $dst_port, $protocol, $tos, $flags, $src_prefix, $dst_prefix, $src_as, $dst_as) = $cd;
			}

			$unix_secs  = (int) $unix_secs;
			$unix_nsecs = (int) $unix_nsecs;
			$sysuptime  = (int) $sysuptime;
			$start_time = (int) $start_time;
			$end_time   = (int) $end_time;

			$cap_time = $unix_secs + ($unix_nsecs / 1000000);

			$rstime = ($start_time - $sysuptime) / 1000;
			$rsmsec = substr((string) ($start_time - $sysuptime), -3);
			$retime = ($end_time - $sysuptime) / 1000;
			$remsec = substr((string) ($end_time - $sysuptime), -3);

			$start_time = date('Y-m-d H:i:s', $cap_time + $rstime) . '.' . $rsmsec;
			$end_time   = date('Y-m-d H:i:s', $cap_time + $retime) . '.' . $remsec;

			if (!$table_created) {
				$partition = read_config_option('flowview_partition');

				if ($partition == 0) {
					$suffix = date('Y', $cap_time) . substr('000' . date('z', $cap_time), -3);
				} else {
					$suffix = date('Y', $cap_time) . substr('000' . date('z', $cap_time), -3) . date('H', $cap_time);
				}

				$table  = 'plugin_flowview_raw_' . $suffix;

				create_raw_partition($table);

				$table_created = true;

				$sql_prefix = 'INSERT IGNORE INTO ' . $table . ' (listener_id, engine_type, engine_id, ex_addr, sysuptime, src_addr, src_domain, src_rdomain, src_as, src_if, src_prefix, src_port, src_rport, dst_addr, dst_domain, dst_rdomain, dst_as, dst_if, dst_prefix, dst_port, dst_rport, nexthop, protocol, start_time, end_time, flows, packets, bytes, bytes_ppacket, tos, flags) VALUES ';
			}

			$src_domain  = flowview_get_dns_from_ip($src_addr, 100);
			$src_rdomain = flowview_get_rdomain_from_domain($src_domain);

			$dst_domain  = flowview_get_dns_from_ip($dst_addr, 100);
			$dst_rdomain = flowview_get_rdomain_from_domain($dst_domain);

			$src_rport  = flowview_translate_port($src_port, false, false);
			$dst_rport  = flowview_translate_port($dst_port, false, false);

			$sql[] = '(' .
				$listener_id            . ', ' .
				$engine_type            . ', ' .
				$engine_id              . ', ' .
				db_qstr($ex_addr)       . ', ' .
				$sysuptime              . ', ' .

				'INET6_ATON("' . $src_addr . '")' . ', ' .
				db_qstr($src_domain)    . ', ' .
				db_qstr($src_rdomain)   . ', ' .
				$src_as                 . ', ' .
				$src_if                 . ', ' .
				$src_prefix             . ', ' .
				$src_port               . ', ' .
				db_qstr($src_rport)     . ', ' .

				'INET6_ATON("' . $dst_addr . '")' . ', ' .
				db_qstr($dst_domain)    . ', ' .
				db_qstr($dst_rdomain)   . ', ' .
				$dst_as                 . ', ' .
				$dst_if                 . ', ' .
				$dst_prefix             . ', ' .
				$dst_port               . ', ' .
				db_qstr($dst_rport)     . ', ' .

				db_qstr($nexthop)       . ', ' .
				$protocol               . ', ' .
				db_qstr($start_time)    . ', ' .
				db_qstr($end_time)      . ', ' .
				$flows                  . ', ' .
				$packets                . ', ' .
				$bytes                  . ', ' .
				round((int) $bytes/(int) $packets, 1) . ', ' .
				$tos . ', ' .
				$flags . ')';

			$i++;

			if ($i > 100) {
				flowview_db_execute($sql_prefix . implode(', ', $sql));
				$i = 0;
				$sql = [];
			}
		}

		if ($i > 0) {
			flowview_db_execute($sql_prefix . implode(', ', $sql));
		}
	}
}

/**
 * Whether a raw partition suffix (YYYYDDD daily or YYYYDDDHH hourly) is
 * older than the retention cutoff.  Each table is judged by its own scheme,
 * so a change between daily and hourly partitioning keeps recent tables
 * and still removes old ones.
 *
 * @param string $date_part
 * @param int    $cutoff
 *
 * @return bool
 */
function flowview_partition_expired(string $date_part, int $cutoff): bool {
	if (!ctype_digit($date_part)) {
		return false;
	}

	$day = date('Y', $cutoff) . substr('000' . date('z', $cutoff), -3);

	if (strlen($date_part) == 7) {
		return strcmp($date_part, $day) < 0;
	} elseif (strlen($date_part) == 9) {
		return strcmp($date_part, $day . '00') < 0;
	}

	return false;
}

/**
 * @param mixed $begin
 * @param mixed $end
 *
 * @return mixed
 */
function get_tables_range($begin, $end = null) {
	$tables    = [];
	$partition = read_config_option('flowview_partition');

	if ($end == null) {
		$end = time();
	}

	/**
	 * Walk the range in absolute time, finer than any partition or clock
	 * change, so a repeated or skipped hour, a 23 or 25 hour day, or a half
	 * hour DST shift neither repeats nor drops a partition.  The partition
	 * $end falls in is always included, even when $end is on its boundary.
	 */
	$step = ($partition == 0 ? 3600 : 900);

	if ($begin > $end) {
		return [];
	}

	for ($current = $begin; ; $current = min($current + $step, $end)) {
		if ($partition == 0) {
			$suffix = date('Y', $current) . substr('000' . date('z', $current), -3);
		} else {
			$suffix = date('Y', $current) . substr('000' . date('z', $current), -3) . date('H', $current);
		}

		$table = 'plugin_flowview_raw_' . $suffix;

		if (!isset($tables[$table])) {
			if (!flowview_db_table_exists($table)) {
				create_raw_partition($table);
			}

			$tables[$table] = $table;
		}

		if ($current >= $end) {
			break;
		}
	}

	return array_values($tables);
}

/**
 * @return mixed
 */
function get_set_default_fast_engine() {
	$engines = array(
		'MyISAM' => __('MyISAM (Fast, Non-Crash Safe)', 'flowview'),
		'Aria'   => __('Aria (Fast, Crash Safe)', 'flowview'),
		'InnoDB' => __('InnoDB (Slow, High Concurrency)', 'flowview'),
	);

	$supported_engines = array_rekey(
		flowview_db_fetch_assoc("SELECT ENGINE
			FROM information_schema.ENGINES
			WHERE ENGINE IN ('MyISAM', 'Aria', 'InnoDB')
			AND SUPPORT IN ('YES','DEFAULT')"),
		'ENGINE', 'ENGINE'
	);

	if (!isset($supported_engines['Aria'])) {
		unset($engines['Aria']);
		$default_engine = 'MyISAM';
	} else {
		unset($engines['MyISAM']);
		$default_engine = 'Aria';
	}

	$myengine = read_config_option('flowview_engine');

	if (empty($myengine) || !isset($supported_engines[$myengine])) {
		$myengine = $default_engine;
		set_config_option('flowview_engine', $default_engine);
	}

	return $myengine;
}

/**
 * Read the arguments of a developer tool that only changes data when given
 * --proceed.  --version and --help print and end the run, and anything else,
 * or no --proceed, ends it with an error.
 *
 * @param array    $args    The arguments, without the script name
 * @param string   $warning What the tool does, for the warning shown without --proceed
 * @param callable $version Prints the version banner
 * @param callable $help    Prints the usage
 *
 * @return void
 */
function flowview_cli_proceed(array $args, string $warning, callable $version, callable $help): void {
	$proceed = false;
	$status  = null;

	foreach ($args as $parameter) {
		switch (explode('=', (string) $parameter, 2)[0]) {
			case '--proceed':
				$proceed = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				$version();
				$status = 0;

				break 2;
			case '--help':
			case '-H':
			case '-h':
				$help();
				$status = 0;

				break 2;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;
				$help();
				$status = 1;

				break 2;
		}
	}

	if ($status === null && !$proceed) {
		print 'WARNING: This utility is meant for development purposes only.  ' . $warning . PHP_EOL;
		print 'Use the --proceed option if you wish to do so.' . PHP_EOL;
		$status = 1;
	}

	if ($status !== null) {
		flowview_exit($status);
	}
}

/**
 * The page a saved Filter returns to, only ever a FlowView page.
 *
 * @param mixed $return
 *
 * @return string
 */
function flowview_return_page($return): string {
	return in_array($return, ['flowview.php', 'flowview_filters.php'], true) ? $return : 'flowview.php';
}

/**
 * Whether the current user holds the Filters page's realm, which is needed to
 * create, change, rename or delete a saved Filter.
 *
 * @return bool
 */
function flowview_can_manage_filters(): bool {
	return function_exists('api_user_realm_auth') && api_user_realm_auth('flowview_filters.php');
}

/**
 * Whether a request may change a saved Filter: a POST with a valid CSRF token
 * from a user who may manage Filters.
 *
 * @return bool
 */
function flowview_filter_change_allowed(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
		&& function_exists('csrf_check') && csrf_check(false)
		&& flowview_can_manage_filters();
}

/**
 * Ends a request that changes something unless it was posted, where Cacti
 * checks its CSRF token, and returns to the list of the page.
 *
 * @param string $page The page to return to.
 *
 * @return void
 */
function flowview_require_post(string $page): void {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		// a full page load keeps the header, Cacti's own page loader asks for none
		header('Location: ' . $page . (get_nfilter_request_var('header') === 'false' ? '?header=false' : ''));
		flowview_exit();
	}
}

/**
 * Prints a box saying the record being edited does not exist.
 *
 * @param string $message
 *
 * @return void
 */
function flowview_missing_record_box(string $message): void {
	html_start_box(__('FlowView', 'flowview'), '100%', false, 3, 'center', '');

	print '<tr class="even"><td><em>' . html_escape($message) . '</em></td></tr>';

	html_end_box();
}

/**
 * Neutralizes a CSV cell that a spreadsheet would read as a formula.
 *
 * @param mixed $value
 *
 * @return mixed
 */
function flowview_csv_safe($value) {
	if (is_string($value) && $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false && !is_numeric($value)) {
		return "'" . $value;
	}

	return $value;
}

/**
 * The LIMIT and HAVING of a report, from the page when it sets them and
 * otherwise from the saved Filter.  Both go into the SQL, so they are only
 * ever whole numbers, and a total equal to the Minimum Bytes is kept.
 *
 * @param array $data The saved Filter
 *
 * @return array The LIMIT and the HAVING clause
 */
function flowview_query_limits(array $data): array {
	/* limit override */
	if (isset_request_var('cutofflines') && get_request_var('cutofflines') != 999999) {
		$lines = get_request_var('cutofflines');
	} elseif (isset_request_var('cutofflines') && get_request_var('cutofflines') == 999999) {
		$lines = '9999999999';
	} elseif (isset($data['cutofflines']) && $data['cutofflines'] != 999999) {
		$lines = $data['cutofflines'];
	} elseif (isset($data['cutofflines']) && $data['cutofflines'] == 999999) {
		$lines = '9999999999';
	} else {
		$lines = 20;
	}

	$lines = max(1, (int) $lines);

	/* limits override */
	if (get_request_var('exclude') > 0) {
		$sql_limit = 'LIMIT ' . get_filter_request_var('exclude') .  ',' . $lines;
	} else {
		$sql_limit = 'LIMIT ' . $lines;
	}

	/* octets override, a total equal to the minimum is kept */
	if (isset_request_var('cutoffoctets') && get_filter_request_var('cutoffoctets') > 0) {
		$sql_having = 'HAVING bytes >= ' . (int) get_filter_request_var('cutoffoctets');
	} elseif (isset($data['cutoffoctets']) && $data['cutoffoctets'] > 0) {
		$sql_having = 'HAVING bytes >= ' . (int) $data['cutoffoctets'];
	} else {
		$sql_having = '';
	}

	return [$sql_limit, $sql_having];
}

/**
 * flowview_irr_transfer_error - Says why a transfer did not deliver the file.
 * cURL counts the error page of a web server as a completed transfer, so over
 * HTTP only status 200 is taken as success.
 *
 * @param string $url    The address that was requested
 * @param int    $errno  The cURL error number
 * @param int    $status The last response code
 *
 * @return string The reason, or an empty string on success
 */
function flowview_irr_transfer_error(string $url, int $errno, int $status): string {
	if ($errno > 0) {
		return (string) curl_strerror($errno);
	}

	// an ftp address fetched through a web proxy gets the status of the proxy
	if ((strncasecmp($url, 'http', 4) === 0 && $status !== 200) || $status >= 300) {
		return "status $status";
	}

	return '';
}

/**
 * Downloads an IRR database file with the curl handle the serials are read
 * with, so the proxy and its credentials are used without a shell.
 *
 * @param CurlHandle $ch          The curl handle
 * @param string     $remote_file The URL of the file
 * @param string     $local_file  Where to write it
 *
 * @return int 0 when the file was downloaded
 */
function flowview_irr_download($ch, string $remote_file, string $local_file): int {
	$error = '';

	// a request that fails is made once more, into an empty file
	for ($attempt = 0; $attempt < 2; $attempt++) {
		$fp = is_dir(dirname($local_file)) ? fopen($local_file, 'wb') : false;

		if ($fp === false) {
			return 1;
		}

		// a copy keeps the proxy, and leaves the handle the serials are read with returning bodies
		$download = curl_copy_handle($ch);

		curl_setopt($download, CURLOPT_URL, $remote_file);
		curl_setopt($download, CURLOPT_FILE, $fp);

		curl_exec($download);
		$error = flowview_irr_transfer_error($remote_file, curl_errno($download), (int) curl_getinfo($download, CURLINFO_RESPONSE_CODE));

		fclose($fp);

		if ($error == '') {
			return 0;
		}
	}

	cacti_log("IRR UPDATE: ERROR: Unable to Download $remote_file, Error: $error", true, 'FLOWVIEW');

	return 1;
}

/**
 * The curl handle a registry is downloaded with.  A registry with its own
 * certificate chain, for a server that leaves out its intermediate certificate,
 * gets a copy that checks against that chain alone, so the other registries
 * keep the system CA bundle.  A mirror has its own certificates, so the
 * registry's chain is not used with it.
 *
 * @param CurlHandle $ch      The curl handle with the proxy and timeouts
 * @param array      $details The registry, as flowview_irr_databases() lists it
 * @param string     $mirror  The location every registry is fetched from, if any
 *
 * @return CurlHandle
 */
function flowview_irr_source_handle($ch, array $details, string $mirror) {
	if ($mirror != '' || !isset($details['ca'])) {
		return $ch;
	}

	$source_ch = curl_copy_handle($ch);

	curl_setopt($source_ch, CURLOPT_CAINFO, __DIR__ . '/certs/' . $details['ca']);

	return $source_ch;
}

/**
 * Says whether a file is gzip data that ends where it should, with the right
 * checksums. A server can deliver a file that is cut off with status 200.
 *
 * @param string $irr_file The file
 *
 * @return bool
 */
function flowview_irr_file_complete(string $irr_file): bool {
	$fp = is_file($irr_file) ? fopen($irr_file, 'rb') : false;

	if ($fp === false) {
		return false;
	}

	$context = null;  // the part that is being read
	$parts   = 0;     // the parts read to their end
	$valid   = true;

	// a file that is damaged raises a warning besides the result
	set_error_handler(fn () => true);

	try {
		while ($valid && !feof($fp)) {
			$data = fread($fp, 16384);

			if ($data === false) {
				$valid = false;

				break;
			}

			while ($data !== '') {
				if ($context === null) {
					// zeros can follow a part as padding
					$data = $parts > 0 ? ltrim($data, "\0") : $data;

					if ($data === '') {
						break;
					}

					$context = inflate_init(ZLIB_ENCODING_GZIP);
					$fed     = 0;
				}

				if ($context === false || inflate_add($context, $data) === false) {
					$valid = false;

					break;
				}

				$fed += strlen($data);

				if (inflate_get_status($context) !== ZLIB_STREAM_END) {
					break;
				}

				// what follows the end of this part
				$data    = substr($data, strlen($data) - ($fed - inflate_get_read_len($context)));
				$context = null;
				$parts++;
			}
		}
	} finally {
		restore_error_handler();
		fclose($fp);
	}

	return $valid && $context === null && $parts > 0;
}

/**
 * Reads the next line of an IRR database file. feof() stays false after a
 * read error, so it alone can not end a loop.
 *
 * @param resource $file The file opened by gzopen()
 *
 * @return string|false|null The line, null at the end, or false when the file can not be read
 */
function flowview_irr_read_line($file): string|false|null {
	$line = fgets($file);

	if ($line === false && feof($file)) {
		return null;
	}

	return $line;
}

/**
 * Removes the download directories that imports which were stopped left
 * behind more than a day ago. The temporary directory is shared, so only a
 * real directory of this account is removed, and links in it are not followed.
 *
 * @return void
 */
function flowview_irr_remove_old_directories(): void {
	$directories = function_exists('posix_geteuid') ? glob(sys_get_temp_dir() . '/flowview-irr-*', GLOB_NOSORT) : [];

	foreach ($directories ?: [] as $directory) {
		clearstatcache(true, $directory);

		if (is_link($directory) || !is_dir($directory)
			|| preg_match('/-[0-9a-f]{16}$/D', $directory) !== 1
			|| fileowner($directory) !== posix_geteuid()
			|| filemtime($directory) > time() - 86400) {
			continue;
		}

		foreach (scandir($directory) ?: [] as $name) {
			$file = "$directory/$name";

			// unlink() removes a link, not what it points to
			if (is_link($file) || is_file($file)) {
				unlink($file);
			}
		}

		// an import only leaves files, a directory that holds another one is kept
		if (count(scandir($directory) ?: []) == 2) {
			rmdir($directory);
		}
	}
}

/**
 * Resolves a listener's running status from Cacti's process registry rows,
 * supplementing socket probes with the most recent child heartbeat.
 *
 * @param int                                     $listener_id Listener id.
 * @param array<int|string, array<string, mixed>> $processes   Process rows keyed by taskname.
 * @param int                                     $max_age     Stale heartbeat threshold in seconds.
 *
 * @return array{known:bool, running:bool, pid:int, age:int}
 */
function flowview_listener_process_status(int $listener_id, array $processes, int $max_age = 180): array {
	$process = $processes['child_' . $listener_id] ?? null;

	if ($process !== null && isset($process['age'])) {
		$age = (int) $process['age'];

		return [
			'known'   => true,
			'running' => $age <= $max_age,
			'pid'     => (int) ($process['pid'] ?? 0),
			'age'     => $age,
		];
	}

	return ['known' => false, 'running' => false, 'pid' => 0, 'age' => 0];
}

/**
 * Escapes the LIKE wildcards in a user supplied value so it matches literally.
 * The caller pairs the result with an ESCAPE '!' clause, which behaves the
 * same whatever the NO_BACKSLASH_ESCAPES SQL mode is.
 *
 * @param string $value The text to match
 *
 * @return string The text with '!', '%' and '_' escaped
 */
function flowview_like_escape(string $value): string {
	return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

/**
 * Reads one page of the Listeners list, with the number of listeners that match
 * the filter. Both queries filter on the listener's own name, as the streams
 * table has a name column too, and the stream count only counts joined streams.
 *
 * @param string $filter    Text to find in the listener name, matched literally
 * @param string $sql_order The ORDER BY clause built by Cacti
 * @param string $sql_limit The LIMIT clause for the page
 *
 * @return array{rows:mixed, total:mixed}
 */
function flowview_listener_list(string $filter, string $sql_order, string $sql_limit): array {
	$sql_where = '';
	$params    = [];

	if ($filter != '') {
		$sql_where = "WHERE fd.name LIKE ? ESCAPE '!'";
		$params    = ['%' . flowview_like_escape($filter) . '%'];
	}

	$rows = flowview_db_fetch_assoc_prepared("SELECT fd.*, COUNT(fs.device_id) AS streams, GROUP_CONCAT(DISTINCT version) AS versions, MAX(fs.last_updated) AS last_updated
		FROM plugin_flowview_devices AS fd
		LEFT JOIN plugin_flowview_device_streams AS fs
		ON fd.id = fs.device_id
		$sql_where
		GROUP BY fd.id
		$sql_order
		$sql_limit", $params);

	$total = flowview_db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_flowview_devices AS fd $sql_where", $params);

	return ['rows' => $rows, 'total' => $total];
}

/**
 * Works out what the Listeners list shows for one listener from the output of
 * its socket probe and its registry heartbeat. The socket columns are kept when
 * a heartbeat alone shows the listener is active.
 *
 * @param mixed                $probe    Output of the socket status command, or null/false when it did not run
 * @param array<string, mixed> $activity Result of flowview_listener_process_status()
 * @param int                  $column   Index of the observed value in the probe output
 * @param int                  $scolumn  Index of the backlog value, or 0 or less when the platform has none
 * @param bool                 $disabled Whether the listener is disabled
 *
 * @return array{status:int, observed:string, backlog:string}
 */
function flowview_listener_socket_state(mixed $probe, array $activity, int $column, int $scolumn, bool $disabled): array {
	$parts  = is_string($probe) ? preg_split('/[\s]+/', trim($probe)) : [];
	$status = ($probe != '' || !empty($activity['running'])) ? 3 : 1;

	if ($disabled) {
		return ['status' => $status, 'observed' => __('N/A', 'flowview'), 'backlog' => __('N/A', 'flowview')];
	}

	return [
		'status'   => $status,
		'observed' => isset($parts[$column]) ? (string) $parts[$column] : '-',
		'backlog'  => $scolumn > 0 ? (isset($parts[$scolumn]) ? (string) $parts[$scolumn] : '-') : __('N/A', 'flowview'),
	];
}
