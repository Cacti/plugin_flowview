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

chdir('../../');

require('./include/auth.php');

global $config;
require_once($config['base_path'] . '/plugins/flowview/setup.php');
require_once($config['base_path'] . '/plugins/flowview/includes/functions.php');
require_once($config['base_path'] . '/lib/time.php');
require_once($config['base_path'] . '/lib/timespan_settings.php');

flowview_connect();

set_default_action();

$sched_actions = array(
/*	2 => __('Send Now', 'flowview'), */
	1 => __('Delete', 'flowview'),
	3 => __('Disable', 'flowview'),
	4 => __('Enable', 'flowview'),
	5 => __('Materialize', 'flowview'),
	7 => __('Cancel Materialization', 'flowview')
);

// Filters are only changed by a posted request
if (in_array(get_request_var('action'), ['actions', 'save'], true)) {
	flowview_require_post('flowview_filters.php');
}

switch (get_request_var('action')) {
	case 'actions':
		actions_filters();
		break;
	case 'save':
		save_filter();
		break;
	case 'sort_filter':
		sort_filter();
		break;
	case 'check_material':
		flowview_check_filter_save();
		break;
	case 'ajax_asn':
		flowview_geo_ajax_asn();
		break;
	case 'prune_shards':
		prune_shards();
		break;
	case 'edit':
		if (!isset_request_var('embed')) {
			top_header();
		}

		edit_filter();

		if (!isset_request_var('embed')) {
			bottom_footer();
		}

		break;
	default:
		top_header();
		show_filters();
		bottom_footer();
		break;
}

/**
 * Removes the cached shards that match no Filter and returns to the Filters
 * page.  It is posted by the confirmation dialog of the Prune button.  Called
 * from this script's main request-dispatch switch when action=prune_shards.
 *
 * @return void
 */
function prune_shards(): void {
	/* it removes data, so it is only done when posted from the dialog */
	if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
		header('Location: flowview_filters.php?header=false');
		exit;
	}

	$pruned = flowview_prune_shard_cache();

	if ($pruned === null) {
		raise_message('flowview_prune', __('The cache keys of the Filters could not be worked out, so nothing was pruned.', 'flowview'), MESSAGE_LEVEL_ERROR);
	} else {
		raise_message('flowview_prune', __('Pruned %s cached shard(s) that did not match any Filter.', number_format_i18n($pruned, 0), 'flowview'), MESSAGE_LEVEL_INFO);
	}

	header('Location: flowview_filters.php?header=false');
	exit;
}

/**
 * Handles the bulk-action confirmation page/submission for the saved
 * filters list: on first display, renders a confirmation box listing
 * the selected filters; on confirmed submission, performs the selected
 * action (delete, disable, enable) for each selected filter. Called
 * from this script's main request-dispatch switch when action=actions.
 * @global array $sched_actions Map of drp_action value => action
 * label, used to populate the
 * confirmation box title.
 * @global array $config        Cacti global configuration array
 * (declared but not directly used here).
 *
 * @return void
 */
function actions_filters(): void {
	global $sched_actions, $config;

	/* ================= input validation ================= */
	get_filter_request_var('drp_action');
	/* ==================================================== */

	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			if (get_nfilter_request_var('drp_action') == '1') {
				// a Filter a Schedule sends is kept, as the Schedule could not be sent without it
				$used    = flowview_filter_schedules($selected_items);
				$deleted = [];

				for ($i=0; $i<cacti_count($selected_items); $i++) {
					if (isset($used[(int) $selected_items[$i]])) {
						continue;
					}

					flowview_db_execute_prepared('DELETE FROM plugin_flowview_queries WHERE id = ?', [$selected_items[$i]]);

					$deleted[] = $selected_items[$i];
				}

				if (cacti_sizeof($used)) {
					raise_message('flowview_filter_in_use', __('%d Filter(s) were not deleted, as Scheduled Reports send them.  Choose other Filters for those Schedules, or delete them, first.', cacti_sizeof($used), 'flowview'), MESSAGE_LEVEL_WARN);
				}

				// a run working on one of them sees its queue row is gone and stops
				if (cacti_sizeof($deleted)) {
					flowview_materialize_forget($deleted);
				}
			} elseif (get_nfilter_request_var('drp_action') == '3') {
				for ($i=0; $i<cacti_count($selected_items); $i++) {
					flowview_db_execute_prepared("UPDATE plugin_flowview_queries SET enabled='' WHERE id = ?", [$selected_items[$i]]);
				}

				flowview_materialize_cancel($selected_items, __('The Filter was disabled.', 'flowview'));
			} elseif (get_nfilter_request_var('drp_action') == '4') {
				for ($i=0; $i<cacti_count($selected_items); $i++) {
					flowview_db_execute_prepared("UPDATE plugin_flowview_queries SET enabled='on' WHERE id = ?", [$selected_items[$i]]);
				}

				// a Filter is not materialized while it is disabled, so it catches up now
				$outcomes = flowview_materialize_request($selected_items, [], 'normal', 'enabled');

				if (cacti_sizeof(array_intersect($outcomes, ['queued', 'already_queued', 'already_running', 'followup']))) {
					raise_message('flowview_materialize', __('The Filter(s) are enabled, and queued for materialization in the background to catch up on the partitions that rotated while they were disabled.  Its results are reported in the Cacti log.', 'flowview'), MESSAGE_LEVEL_INFO);
				}

				if (in_array('invalid', $outcomes, true)) {
					raise_message('flowview_materialize_invalid', __('Filters with invalid IP fields were not queued. Correct their IP fields before materializing them.', 'flowview'), MESSAGE_LEVEL_WARN);
				}
			} elseif (get_nfilter_request_var('drp_action') == '5') {
				$outcomes = flowview_materialize_request($selected_items, [], 'normal', 'user');
				$counts   = array_count_values($outcomes);
				$queued   = $counts['queued'] ?? 0;
				$waiting  = $counts['already_queued'] ?? 0;
				$running  = ($counts['already_running'] ?? 0) + ($counts['followup'] ?? 0) + ($counts['restarting'] ?? 0);
				$disabled = $counts['disabled'] ?? 0;

				if ($queued > 0) {
					raise_message('flowview_materialize', __('%d Filter(s) were queued for materialization in the background.  The Filters are materialized one at a time, and their progress is shown on this page.  Its results are reported in the Cacti log.', $queued, 'flowview'), MESSAGE_LEVEL_INFO);
				}

				// asking again does not start another run of the same Filter
				if ($waiting + $running > 0) {
					raise_message('flowview_materialize_busy', __('%d Filter(s) are already queued and %d are already being materialized, so they were not queued again.  Use Cancel Materialization to stop a run.', $waiting, $running, 'flowview'), MESSAGE_LEVEL_WARN);
				}

				if ($disabled > 0) {
					raise_message('flowview_materialize_disabled', __('%d disabled Filter(s) were not materialized.  Enable them to materialize them.', $disabled, 'flowview'), MESSAGE_LEVEL_WARN);
				}

				if (($counts['invalid'] ?? 0) > 0) {
					raise_message('flowview_materialize_invalid', __('Filters with invalid IP fields were not queued. Correct their IP fields before materializing them.', 'flowview'), MESSAGE_LEVEL_WARN);
				}
			} elseif (get_nfilter_request_var('drp_action') == '7') {
				$counts = array_count_values(flowview_materialize_cancel($selected_items, __('Cancelled by %s.', get_username($_SESSION['sess_user_id'] ?? 0), 'flowview')));

				if (($counts['cancelled'] ?? 0) + ($counts['cancelling'] ?? 0) > 0) {
					raise_message('flowview_materialize_cancel', __('%d queued Filter(s) were taken off the queue, and %d running materialization(s) are being stopped.  The partitions that were already materialized are kept.', $counts['cancelled'] ?? 0, $counts['cancelling'] ?? 0, 'flowview'), MESSAGE_LEVEL_INFO);
				} else {
					raise_message('flowview_materialize_cancel', __('None of the selected Filter(s) are queued or being materialized.', 'flowview'), MESSAGE_LEVEL_WARN);
				}
/*			} elseif (get_nfilter_request_var('drp_action') == '2') {
				for ($i=0; $i<cacti_count($selected_items); $i++) {
					plugin_flowview_run_schedule($selected_items[$i]);
				} */
			}
		}

		header('Location: flowview_filters.php?header=false');
		exit;
	}

	/* setup some variables */
	$filter_list = '';
	$in_use      = '';
	$checked     = [];

	/* loop through each of the devices selected on the previous page and get more info about them */
	foreach($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			/* ================= input validation ================= */
			input_validate_input_number($matches[1]);
			/* ==================================================== */

			$checked[] = (int) $matches[1];
		}
	}

	// a Filter a Schedule sends can not be deleted, so it is named apart and left out
	$used = get_nfilter_request_var('drp_action') == '1' ? flowview_filter_schedules($checked) : [];

	foreach ($checked as $id) {
		$name = html_escape((string) flowview_db_fetch_cell_prepared('SELECT name FROM plugin_flowview_queries
			WHERE id = ?', [$id]));

		if (isset($used[$id])) {
			$in_use .= '<li>' . $name . ' (' . html_escape(implode(', ', $used[$id])) . ')</li>';
		} else {
			$filter_list .= '<li>' . $name . '</li>';
			$filter_array[] = $id;
		}
	}

	general_header();

	form_start('flowview_filters.php');

	html_start_box($sched_actions[get_nfilter_request_var('drp_action')], '60%', false, 3, 'center', '');

	if (get_nfilter_request_var('drp_action') == '1') { /* Delete */
		if ($filter_list != '') {
			print "<tr>
				<td colspan='2' class='textArea'>
					<p>" . __('Click \'Continue\' to delete the following Filter(s).', 'flowview') . "</p>
					<ul>$filter_list</ul>
				</td>
			</tr>";
		}

		if ($in_use != '') {
			print "<tr>
				<td colspan='2' class='textArea'>
					<p><span class='textError'>" . __('The following Filter(s) can not be deleted, as the Scheduled Reports named with them send them.  Choose other Filters for those Schedules, or delete them, first.', 'flowview') . "</span></p>
					<ul>$in_use</ul>
				</td>
			</tr>";
		}
	} elseif (get_nfilter_request_var('drp_action') == '3') { /* Disable */
		print "<tr>
			<td colspan='2' class='textArea'>
				<p>" . __('Click \'Continue\' to Disable the following Filters(s) and all matching Filter.', 'flowview') . "</p>
				<ul>$filter_list</ul>
			</td>
		</tr>";
	} elseif (get_nfilter_request_var('drp_action') == '4') { /* Enable */
		print "<tr>
			<td colspan='2' class='textArea'>
				<p>" . __('Click \'Continue\' to Enable the following Filters(s).', 'flowview') . "</p>
				<ul>$filter_list</ul>
			</td>
		</tr>";
	} elseif (get_nfilter_request_var('drp_action') == '5') { /* Materialize */
		print "<tr>
			<td colspan='2' class='textArea'>
				<p>" . __('Click \'Continue\' to queue the following Filter(s) for Materialization in the background, with NAT on and off, for the entire range of flow data.  Filters are materialized one at a time.  Partitions that are already materialized and accurate are skipped.  This can take a long time on large data sets.  A Filter that is already queued or being materialized is not queued again.', 'flowview') . "</p>
				<ul>$filter_list</ul>
			</td>
		</tr>";
	} elseif (get_nfilter_request_var('drp_action') == '7') { /* Cancel Materialization */
		print "<tr>
			<td colspan='2' class='textArea'>
				<p>" . __('Click \'Continue\' to cancel the Materialization of the following Filter(s).  A queued Filter is taken off the queue.  A running one is stopped at its next check, usually within seconds, but an ALTER TABLE it has already started on a partition is left to finish first, which can take a long time on a large partition.  The partitions that were already materialized are kept.', 'flowview') . "</p>
				<ul>$filter_list</ul>
			</td>
		</tr>";
	}

	if (!isset($filter_array)) {
		// the Filters chosen to delete are all in use, which is said above
		if ($in_use == '') {
			print "<tr><td><span class='textError'>" . __('You must select at least one Filter.', 'flowview') . "</span></td></tr>\n";
		}

		$save_html = '';
	} else {
		$save_html = "<button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active'>" . __esc('Continue', 'flowview') . '</button>';
	}

	print "<tr>
		<td colspan='2' class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (isset($filter_array) ? serialize($filter_array) : '') . "'>
			<input type='hidden' name='drp_action' value='" . get_nfilter_request_var('drp_action') . "'>
			<button type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo'>" . __esc('Cancel', 'flowview') . "</button>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Renders the main saved filters list page: validates/stores this
 * view's filter request variables, then displays a sortable/paginated
 * table of saved flow query filters along with the bulk-actions
 * dropdown. Called from this script's main request-dispatch switch as
 * the default view.
 * @global array $config          Cacti global configuration array;
 * used to include the arrays library.
 * @global array $sched_actions   Map of drp_action value => action
 * label, used for the bulk-actions
 * dropdown.
 * @global array $graph_timespans Reserved/declared for parity with
 * other functions in this file; not
 * used directly here.
 * @global array $item_rows       Cacti's standard row-count option
 * list, used to populate the rows
 * dropdown.
 *
 * @return void
 */
function show_filters(): void {
	global $stat_report_array, $stat_columns_array, $print_report_array, $print_columns_array;

	global $config, $sched_actions, $graph_timespans, $item_rows;

	require($config['base_path'] . '/plugins/flowview/includes/arrays.php');

    /* ================= input validation and session storage ================= */
    $filters = array(
		'rows' => [
			'filter' => FILTER_VALIDATE_INT,
			'options' => ['options' => ['min_range' => -1]],
			'pageset' => true,
			'default' => '-1'
			],
		'page' => [
			'filter' => FILTER_VALIDATE_INT,
			'options' => ['options' => ['min_range' => 1]],
			'default' => '1'
			],
		'filter' => [
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
			],
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'fq.name',
			'options' => ['options' => 'sanitize_search_string']
			),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
			),
		'status' => [
			'filter' => FILTER_VALIDATE_INT,
			'options' => ['options' => ['min_range' => -1, 'max_range' => 1]],
			'pageset' => true,
			'default' => '-1'
			]
	);

	validate_store_request_vars($filters, 'sess_fvf');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1' || isempty_request_var('rows')) {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	$listeners = flowview_db_fetch_cell('SELECT COUNT(*) FROM plugin_flowview_devices');

	if ($listeners) {
		html_start_box(__('FlowView Filters', 'flowview'), '100%', false, 3, 'center', 'flowview_filters.php?action=edit');
	} else {
		html_start_box(__('FlowView Filters [ Add Devices before Filters ]', 'flowview'), '100%', false, 3, 'center', '');
	}

	?>
	<tr class='even'>
		<td>
		<form id='form_filter' action='flowview_filters.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'flowview');?>
					</td>
					<td>
						<input type='text' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'>
					</td>
					<td>
						<label for='status'><?php print __('Status', 'flowview'); ?></label>
					</td>
					<td>
						<select id='status'>
							<?php
							foreach (['-1' => __('All', 'flowview'), '1' => __('Enabled', 'flowview'), '0' => __('Disabled', 'flowview')] as $value => $label) {
								print "<option value='" . $value . "'" . (get_request_var('status') == $value ? ' selected' : '') . '>' . html_escape($label) . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Filters', 'flowview');?>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php print (get_request_var('rows') == '-1' ? ' selected>':'>') . __('Default', 'flowview');?></option>
							<?php
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . $key . "'"; if (get_request_var('rows') == $key) { print ' selected'; } print '>' . $value . "</option>\n";
								}
							}
							?>
						</select>
					</td>
					<td>
						<span>
							<button type='submit' id='go' class='ui-button ui-corner-all ui-widget ui-state-active' title='<?php print __esc('Set/Refresh Filters', 'flowview');?>'><?php print __esc('Go', 'flowview');?></button>
							<button type='button' id='clear' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Clear Filters', 'flowview');?>'><?php print __esc('Clear', 'flowview');?></button>
							<button type='button' id='prune' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Remove the cached shards that do not match any Filter', 'flowview');?>'><?php print __esc('Prune', 'flowview');?></button>
						</span>
					</td>
				</tr>
			</table>
		</form>
		<script type='text/javascript' <?php print plugin_flowview_csp_nonce(); ?>>
		function applyFilter() {
			strURL  = 'flowview_filters.php?header=false';
			strURL += '&filter='+escape($('#filter').val());
			strURL += '&status='+$('#status').val();
			strURL += '&rows='+$('#rows').val();
			loadPageNoHeader(strURL);
		}

		function clearFilter() {
			strURL  = 'flowview_filters.php?clear=true&header=false';
			loadPageNoHeader(strURL);
		}

		$(function() {
			$('#clear').on('click', function() {
				clearFilter();
			});

			$('#rows, #status').on('change', function() {
				applyFilter();
			});

			$('#form_filter').on('submit', function(event) {
				event.preventDefault();
				applyFilter();
			});
		});
		</script>
		</td>
	</tr>
	<?php
	html_end_box();

	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE fq.name LIKE ' . db_qstr('%' . get_request_var('filter') . '%');
	} else {
		$sql_where = '';
	}

	// until the background upgrade adds the column, every Filter is enabled
	$enabled_sql = flowview_filter_enabled_sql('fq');
	$state_known = $enabled_sql != '';

	if (get_request_var('status') == '1' && $state_known) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . $enabled_sql;
	} elseif (get_request_var('status') == '0') {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . ($state_known ? 'NOT (' . $enabled_sql . ')' : '1 = 0');
	}

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$sql = "SELECT fq.*, fd.name AS device
		FROM plugin_flowview_queries AS fq
		LEFT JOIN plugin_flowview_devices AS fd
		ON fq.device_id = fd.id
		$sql_where
		$sql_order
		$sql_limit";

	$filters = flowview_db_fetch_assoc($sql);

	$total_rows = flowview_db_fetch_cell("SELECT COUNT(*)
		FROM plugin_flowview_queries AS fq
		LEFT JOIN plugin_flowview_devices AS fd
		ON fq.device_id = fd.id
		$sql_where");

	$display_array = array(
		'name' => array(
			'display' => __('Filter Name', 'flowview'),
			'align' => 'left',
			'sort' => 'ASC'
		),
		'id' => array(
			'display' => __('ID', 'flowview'),
			'align' => 'right',
			'sort' => 'ASC'
		),
		$state_known ? 'enabled' : 'nosort6' => array(
			'display' => __('Enabled', 'flowview'),
			'align' => 'right',
			'sort' => 'ASC',
			'tip' => __('A disabled Filter is not offered for reports or new Scheduled Reports, its Scheduled Reports are not sent, and it is not materialized.  Enabling it starts a materialization to catch up.', 'flowview')
		),
		'nosort5' => array(
			'display' => __('Materialization', 'flowview'),
			'align' => 'center',
			'tip' => __('Materialization pre-computes the results of a Filter for each flow partition, with NAT on and off, and stores them in the Parallel Query cache, so reports over older data open quickly.  New partitions are materialized automatically once they stop receiving flows.  Required means partitions that have rotated are not materialized yet, Running means a materialization is in progress, and Up to date means every rotated partition is materialized.  Running: N is how many queries of the Filter are working now.  The partition still receiving flows is not materialized, so it does not count.', 'flowview')
		),
		'device' => array(
			'display' => __('Listener', 'flowview'),
			'align' => 'left',
			'sort' => 'ASC'
		),
		'nosort0' => array(
			'display' => __('Report Type', 'flowview'),
			'align' => 'left',
			'sort' => 'ASC'
		),
		'nosort2' => array(
			'display' => __('NAT Shards', 'flowview'),
			'align' => 'right',
			'tip' => __('The number of partitions of this Filter that are stored in the Parallel Query cache with NAT on.', 'flowview')
		),
		'nosort3' => array(
			'display' => __('Non-NAT Shards', 'flowview'),
			'align' => 'right',
			'tip' => __('The number of partitions of this Filter that are stored in the Parallel Query cache with NAT off.', 'flowview')
		),
		'nosort4' => array(
			'display' => __('Partitions', 'flowview'),
			'align' => 'right',
			'tip' => __('The total number of flow partitions, which is the most shards a Filter can have cached with or without NAT.', 'flowview')
		),
		'sortfield' => array(
			'display' => __('Sort Field', 'flowview'),
			'align' => 'right',
			'sort' => 'ASC'
		),
		'nosort1' => array(
			'display' => __('Resolution', 'flowview'),
			'align' => 'right',
			'sort' => 'ASC'
		)
	);

	$nav = html_nav_bar('flowview_filters.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, cacti_sizeof($display_array), __('Filters', 'flowview'), 'page', 'main');

	form_start('flowview_filters.php', 'chk');

    print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort_checkbox($display_array, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($filters)) {
		$tables     = flowview_get_partition_tables();
		$cold       = flowview_get_cold_partitions($tables);
		$partitions = cacti_sizeof($tables);
		$materializing = flowview_mq_rows();
		$requests   = flowview_get_running_requests();
		$md5sums_by = [];

		foreach ($filters as $filter) {
			$md5sums_by[(int) $filter['id']] = flowview_get_filter_md5sums((int) $filter['id']);
		}

		$cached_by = flowview_get_cached_shard_tables_for($md5sums_by);

		foreach ($filters as $filter) {
			$md5sums = $md5sums_by[(int) $filter['id']];
			$cached  = $cached_by[(int) $filter['id']];
			$queries = flowview_count_running_queries($md5sums, $requests);
			$row     = $materializing[(int) $filter['id']] ?? null;
			$queue   = flowview_mq_state($row);

			/* a query of the filter run from outside the queue, such as from the command line, shows it as running when it is not up to date */
			if ($row === null || !flowview_mq_is_active((string) $row['status'])) {
				$queue = $queries > 0 ? true : $queue;
			}

			$status  = flowview_materialization_status($cached['nat'], $cached['non_nat'], $cold, $queue);
			$missing = flowview_get_missing_partitions($cached['nat'], $cached['non_nat'], $cold);

			form_alternate_row('line' . $filter['id'], true);
			form_selectable_cell('<a class="linkEditMain" href="' . html_escape('flowview_filters.php?action=edit&id=' . $filter['id']) . '">' . html_escape($filter['name']) . '</a>', $filter['id']);
			form_selectable_cell($filter['id'], $filter['id'], '', 'right');

			if (($filter['enabled'] ?? 'on') == 'on') {
				form_selectable_cell("<span class='deviceUp'><b>" . __('Yes', 'flowview') . '</b></span>', $filter['id'], '', 'right');
			} else {
				form_selectable_cell("<span class='deviceDisabled'><b>" . __('No', 'flowview') . '</b></span>', $filter['id'], '', 'right');
			}
			form_selectable_cell(trim(flowview_get_colored_materialization_status($status, $missing, $row) . ' ' . flowview_get_colored_running_queries($queries, flowview_count_running_queries_by_mode($md5sums, $requests))), $filter['id'], '', 'center');

			if (empty($filter['device'])) {
				form_selectable_cell(__('All', 'flowview'), $filter['id']);
			} else {
				form_selectable_cell(html_escape($filter['device']), $filter['id']);
			}

			$sortfield = flowview_report_sortfield((int) $filter['statistics'], (int) $filter['printed'], (string) $filter['sortfield']);

			if ($filter['statistics'] > 0) {
				$type = $stat_report_array[$filter['statistics']];
				$sort = $stat_columns_array[$filter['statistics']][$sortfield] ?? '';
			} else {
				$type = $print_report_array[$filter['printed']];
				$sort = $print_columns_array[$filter['printed']][$sortfield] ?? '';
			}

			form_selectable_cell($type, $filter['id']);

			form_selectable_cell(number_format_i18n(cacti_sizeof($cached['nat']), 0), $filter['id'], '', 'right');
			form_selectable_cell(number_format_i18n(cacti_sizeof($cached['non_nat']), 0), $filter['id'], '', 'right');
			form_selectable_cell(number_format_i18n($partitions, 0), $filter['id'], '', 'right');
			form_selectable_cell($sort, $filter['id'], '', 'right');
			form_selectable_cell($filter['resolve'], $filter['id'], '', 'right');
			form_checkbox_cell($filter['name'], $filter['id']);

			form_end_row();
		}
	}

	html_end_box(false);

	if (cacti_sizeof($filters)) {
		print $nav;
	}

	draw_actions_dropdown($sched_actions);

	form_end();

	show_shard_cache_summary();
}

/**
 * Shows how much of the Parallel Query cache matches a Filter and how much
 * does not, which is what the Prune button removes.
 *
 * @return void
 */
function show_shard_cache_summary(): void {
	$summary = flowview_get_shard_cache_summary();
	$prune   = false;

	html_start_box('', '100%', false, 3, 'center', '');

	if ($summary === null) {
		$text   = __('The cached shards of the Filters could not be told apart from the others, as the cache keys of a Filter could not be worked out.', 'flowview');
		$dialog = __('The cache keys of the Filters could not be worked out, so nothing can be pruned right now.  Check that each Filter has a valid Report.', 'flowview');
	} else {
		$text = __('Cached Shards: %s matching a Filter.  %s not matching any Filter, which Prune removes.', number_format_i18n($summary['matching']['shards'], 0), number_format_i18n($summary['other']['shards'], 0), 'flowview');

		if ($summary['other']['shards'] > 0) {
			$prune  = true;
			$dialog = __('This removes %s cached shard(s) that do not match any Filter, for every Filter and every user.  They come from Filters that were changed or deleted, and from reports with settings changed on the report page.  The %s cached shard(s) of the Filters are kept.  This can not be undone.', number_format_i18n($summary['other']['shards'], 0), number_format_i18n($summary['matching']['shards'], 0), 'flowview');
		} else {
			$dialog = __('Every cached shard matches a Filter.  There is nothing to prune.', 'flowview');
		}
	}

	print "<tr class='even'><td>" . html_escape($text) . '</td></tr>';

	html_end_box();

	$js = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;

	print "<div id='prune_dialog' style='display:none;' title='" . __esc('Prune Cached Shards', 'flowview') . "'><p>" . html_escape($dialog) . '</p></div>';

	?>
	<script type='text/javascript' <?php print plugin_flowview_csp_nonce(); ?>>
	$(function() {
		var canPrune = <?php print $prune ? 'true' : 'false';?>;

		function pruneShards() {
			var data = { action: 'prune_shards' };

			if (typeof csrfMagicToken != 'undefined') {
				data['__csrf_magic'] = csrfMagicToken;
			}

			$.post('flowview_filters.php', data).always(function() {
				loadPageNoHeader('flowview_filters.php?header=false');
			});
		}

		$('#prune').off('click').on('click', function() {
			var buttons = [{
				text: <?php print json_encode($prune ? __('Cancel', 'flowview') : __('Close', 'flowview'), $js);?>,
				click: function() {
					$(this).dialog('close');
				}
			}];

			if (canPrune) {
				buttons.push({
					text: <?php print json_encode(__('Prune', 'flowview'), $js);?>,
					'class': 'ui-state-active',
					click: function() {
						$(this).dialog('close');
						pruneShards();
					}
				});
			}

			$('#prune_dialog').dialog({
				modal: false,
				resizable: false,
				width: 500,
				buttons: buttons
			});
		});
	});
	</script>
	<?php
}

