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

$guest_account = true;

chdir('../../');
require('./include/auth.php');

global $config;
require_once($config['base_path'] . '/plugins/flowview/setup.php');
require_once($config['base_path'] . '/plugins/flowview/includes/functions.php');
require_once($config['base_path'] . '/plugins/flowview/includes/nbar_common.php');
require_once($config['base_path'] . '/plugins/flowview/includes/nbar_count.php');
require_once($config['base_path'] . '/plugins/flowview/includes/nbar_timespan.php');
require_once($config['base_path'] . '/plugins/flowview/flowview_sections.php');
require_once($config['base_path'] . '/plugins/flowview/includes/dashboard.php');
require_once($config['base_path'] . '/lib/time.php');

flowview_connect();

$dashboard_actions = [
	'dashboard_card'    => 'flowview_dashboard_card_ajax',
	'dashboard_layout'  => 'flowview_dashboard_layout_save',
	'dashboard_refresh' => 'flowview_dashboard_refresh_save',
];

$dashboard_action = get_nfilter_request_var('action');

if (is_string($dashboard_action) && isset($dashboard_actions[$dashboard_action])) {
	header('Content-Type: application/json; charset=UTF-8');
	print $dashboard_actions[$dashboard_action]();
	exit;
}

if ($dashboard_action === 'dashboard') {
	general_header();
	fv_section_navigation('dashboard');
	flowview_dashboard();
	bottom_footer();
	exit;
}

if (get_nfilter_request_var('action') === 'nbar_count') {
	fv_nbar_count_request();
}

if (get_nfilter_request_var('action') === 'applications' ||
	(get_nfilter_request_var('action') === 'view' && get_nfilter_request_var('report') === 'nbar')) {
	general_header();
	include($config['base_path'] . '/plugins/flowview/nbar_report.php');
	exit;
}

set_default_action();

ini_set('max_execution_time', 240);
ini_set('memory_limit', '-1');

if (in_array(get_request_var('action'), ['save', 'savefilter', 'saveasfilter', 'renamefilter', 'deletefilter'], true) && !flowview_filter_change_allowed()) {
	if (get_request_var('action') == 'savefilter') {
		print json_encode(['error' => __('You are not allowed to change Flow Filters.', 'flowview')]);
	} else {
		raise_message('flowview_filter_denied', __('You are not allowed to change Flow Filters.', 'flowview'), MESSAGE_LEVEL_ERROR);
		header('Location: flowview.php?header=false');
	}

	exit;
}

switch(get_request_var('action')) {
	case 'save':
		save_filter();

		break;
	case 'savefilter':
		save_filter_form();
		break;
	case 'saveasfilter':
		save_filter_as();

		break;
	case 'renamefilter':
		rename_filter();

		break;
	case 'deletefilter':
		delete_filter();

		break;
	case 'sort_filter':
		sort_filter();

		break;
	case 'updatesess':
		flowview_request_vars();

		break;
	case 'export':
		flowview_export_data();

		break;
	case 'chartdata':
		flowview_request_vars();
		flowview_get_chartdata();

		break;
	case 'gettimespan':
		if (fv_nbar_timespan_request()) {
			break;
		}

		flowview_request_vars();
		flowview_gettimespan();

		break;
	case 'timeshift':
		flowview_timeshift();

		break;
	case 'query':
		load_session_for_filter();

	default:
		general_header();

		fv_section_save('flows', fv_section_request_params());
		fv_section_navigation('flows');
		flowview_request_vars();

		$title = load_session_for_filter();
		$data  = load_data_for_filter();

		flowview_display_filter();

		if (get_request_var('statistics') != 99) {
			flowview_draw_table($data);
			flowview_draw_chart('bytes', $title);
			flowview_draw_chart('packets', $title);
			flowview_draw_chart('flows', $title);
		} else {
			flowview_show_summary($data);
		}

		bottom_footer();
}

exit;

/**
 * Exports the current filter's flow data as a downloadable CSV file.
 * Called from this script's main request-dispatch switch when
 * action=export.
 *
 * @return void
 */
function flowview_export_data(): void {
	flowview_request_vars();
	$data  = load_data_for_filter();

	if ($data !== false && cacti_sizeof($data['data'])) {
		$columns = array_keys(reset($data['data']));

		header('Content-type: application/csv');
		header('Content-Disposition: attachment; filename=flowview_data.csv');

		$out = fopen('php://output', 'w');

		fputcsv($out, $columns, ',', '"', '');

		foreach($data['data'] as $row) {
			fputcsv($out, array_map('flowview_csv_safe', array_values($row)), ',', '"', '');
		}

		fclose($out);
	} else {
		raise_message('no_export_data', __('Unable to find Raw Data for to Export', 'flowview'), MESSAGE_LEVEL_ERROR);
	}
}

/**
 * Saves the current view's filter settings as a new named saved query,
 * copying the source query's base settings and applying any overridden
 * request-variable values (device, timespan, sort field, cutoffs,
 * graph options, display panels) before redirecting to view the new
 * filter. Called from this script's main request-dispatch switch when
 * action=save_as.
 *
 * @return void
 */
function save_filter_as(): void {
	if (isset_request_var('query') && get_filter_request_var('query') > 0) {
		$save = flowview_db_fetch_row_prepared('SELECT *
			FROM plugin_flowview_queries
			WHERE id = ?',
			array(get_request_var('query')));

		if (is_array($save) && cacti_sizeof($save)) {
			$save['name'] = get_request_var('sname');

			// a new Filter starts enabled, even when it is copied from a disabled one
			if (isset($save['enabled'])) {
				$save['enabled'] = 'on';
			}

			if (isset_request_var('report')) {
				$report = get_request_var('report');

				if (strpos($report, 's') !== false) {
					$report = trim($report, "s \n\t\r");

					$save['printed']    = 0;
					$save['statistics'] = $report;
				} else {
					$report = trim($report, "p \n\t\r");

					$save['printed']    = $report;
					$save['statistics'] = 0;
				}
			}

			/* the Listener and Stream stay as the source Filter has them, they are not on the page */
			$overrides = [
				'sortfield',
				'cutofflines',
				'cutoffoctets',
				'predefined_timespan',
				'graph_type',
				'graph_height',
			];

			foreach($overrides as $variable) {
				if (isset_request_var($variable)) {
					if ($variable == 'predefined_timespan') {
						$save['timespan'] = get_request_var($variable);
					} else {
						$save[$variable]  = get_request_var($variable);
					}
				}
			}

			$checkbox_overrides = [
				'table',
				'bytes',
				'packets',
				'flows'
			];

			foreach($checkbox_overrides as $variable) {
				if (isset_request_var($variable)) {
					$save["panel_$variable"] = 'on';
				} else {
					$save["panel_$variable"] = '';
				}
			}

			$save['id'] = 0;

			$save['sortfield'] = flowview_report_sortfield((int) $save['statistics'], (int) $save['printed'], (string) $save['sortfield']);

			$new_id = flowview_sql_save($save, 'plugin_flowview_queries');

			if ($new_id > 0) {
				raise_message(1);
				header("Location: flowview.php?action=view&header=false&query=$new_id");
				exit;
			} else {
				raise_message(2);
				header("Location: flowview.php?action=view&header=false");
				exit;
			}
		} else {
			raise_message('bad_query', __('Flowview Query provided does not exist.  Please submit with a valid query.', 'flowview'), MESSAGE_LEVEL_ERROR);
			header('Location: flowview.php?action=view&header=false');
			exit;
		}
	} else {
		raise_message('bad_query', __('Invalid source Query provided.  Please submit with a valid query.', 'flowview'), MESSAGE_LEVEL_ERROR);
		header('Location: flowview.php?action=view&header=false');
		exit;
	}
}

/**
 * Renames a saved flow query filter. Called from this script's main
 * request-dispatch switch when action=rename_filter.
 *
 * @return void
 */
function rename_filter(): void {
	$name  = get_nfilter_request_var('sname');
	$query = get_filter_request_var('query');

	flowview_db_execute_prepared('UPDATE plugin_flowview_queries
		SET name = ?
		WHERE id = ?',
		[$name, $query]);
}

/**
 * Deletes a saved flow query filter, refusing to delete it if it's
 * still referenced by a scheduled report. Called from this script's
 * main request-dispatch switch when action=delete_filter.
 *
 * @return void
 */
function delete_filter(): void {
	$query = get_nfilter_request_var('query');

	$exists = flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_flowview_schedules
		WHERE query_id = ?',
		[$query]);

	$name = flowview_db_fetch_cell_prepared('SELECT name
		FROM plugin_flowview_queries
		WHERE id = ?',
		[$query]);

	if ($exists) {
		raise_message('flow_delete', __esc('Unable to Delete Flow Filter \'%s\' as its in use in a Scheduled Report.', $name, 'flowview'), MESSAGE_LEVEL_WARN);
	} else {
		flowview_db_execute_prepared('DELETE FROM plugin_flowview_queries WHERE id = ?', [$query]);
		flowview_materialize_forget([(int) $query]);
		raise_message('flow_delete', __esc('Flow Filter \'%s\' Deleted.', $name, 'flowview'), MESSAGE_LEVEL_INFO);
	}
}

/**
 * Restores the user's last-used filter request variables from the
 * session when no explicit query is requested, or loads a saved
 * query's settings into the request when one is. Called from this
 * script's main flow before rendering the flow filter form, to
 * persist/restore filter state across requests.
 * an empty string.
 *
 * @return mixed
 */
function load_session_for_filter() {
	/**
	 * Take the last session filter settings
	 * only when the user not changes the session.
	 */
	if (!isset_request_var('query')) {
		if (isset($_SESSION['sess_last_flowview_filter'])) {
			$_REQUEST = $_SESSION['sess_last_flowview_filter'];
		}
	}

	/**
	 * If the query request variable is set, we will take from the database
	 * settings first, and then overlay others only if they are set
	 */
	if (isset_request_var('query') && get_filter_request_var('query') > 0) {
		$query = flowview_db_fetch_row_prepared('SELECT *
			FROM plugin_flowview_queries
			WHERE id = ?',
			array(get_request_var('query')));

		/**
		 * The report of a filter can not be changed here, as it is part of
		 * what is cached for it.  It is changed by editing the filter.
		 */
		$report = cacti_sizeof($query) ? flowview_filter_report_key($query) : '';

		if ($report != '') {
			set_request_var('report', $report);

			/* a printed report is a table, there is nothing to chart */
			if (substr($report, 0, 1) == 'p') {
				set_request_var('table', 'true');
				set_request_var('bytes', 'false');
				set_request_var('packets', 'false');
				set_request_var('flows', 'false');

				/* the saved panels are merged in below, so they have to say the same */
				$query['panel_table']   = 'on';
				$query['panel_bytes']   = '';
				$query['panel_packets'] = '';
				$query['panel_flows']   = '';
			}
		}

		// Handle Report Column
		if (isset_request_var('report')) {
			if (get_nfilter_request_var('report') != '0' && trim(get_nfilter_request_var('report'), 'sp') != '0') {
				if (substr(get_nfilter_request_var('report'), 0, 1) == 's') {
					set_request_var('statistics', trim(get_nfilter_request_var('report'), 'sp'));
					set_request_var('printed', 0);
				} else {
					set_request_var('printed', trim(get_nfilter_request_var('report'), 'sp'));
					set_request_var('statistics', 0);
				}
			}
		}

		if (cacti_sizeof($query)) {
			foreach($query as $column => $value) {
				switch($column) {
					case 'name':
						break;
					case 'timespan':
						if (!isset_request_var('predefined_timespan')) {
							set_request_var('predefined_timespan', $query['timespan']);

							if ($query['timespan'] == 0) {
								set_request_var('date1', strtoupper($query['startdate']));
								set_request_var('date2', strtoupper($query['enddate']));
							} else {
								$span = [];
								get_timespan($span, time(), get_request_var('predefined_timespan'), read_user_setting('first_weekdayid'));
								set_request_var('date1', $span['current_value_date1']);
								set_request_var('date2', $span['current_value_date2']);
							}
						}

						break;
					case 'statistics':
						if ($value > 0) {
							if (!isset_request_var('report') || trim(get_nfilter_request_var('report'), 'sp') == '0') {
								set_request_var('report', 's' . $value);
								set_request_var('statistics', $value);
								set_request_var('printed', 0);
							} elseif (trim(get_nfilter_request_var('report'), 'sp') != '0') {
								$value = trim(get_nfilter_request_var('report'), 'sp');
								if (substr(get_request_var('report'), 0, 1) == 's') {
									set_request_var('report', 's' . $value);
									set_request_var('statistics', $value);
								} else {
									set_request_var('report', 'p' . $value);
									set_request_var('printed', $value);
								}
							}
						}

						break;
					case 'printed':
						if ($value > 0) {
							if (!isset_request_var('report') || trim(get_nfilter_request_var('report'), 'sp') == '0') {
								set_request_var('report', 'p' . $value);
								set_request_var('printed', $value);
								set_request_var('statistics', 0);
							} elseif (trim(get_nfilter_request_var('report'), 'sp') != '0') {
								$value = trim(get_nfilter_request_var('report'), 'sp');
								if (substr(get_request_var('report'), 0, 1) == 's') {
									set_request_var('report', 's' . $value);
									set_request_var('statistics', $value);
									set_request_var('printed', 0);
								} else {
									set_request_var('report', 'p' . $value);
									set_request_var('printed', $value);
									set_request_var('statistics', 0);
								}
							}
						}

						break;
					case 'device_id':
					case 'ex_addr':
						/* the Listener and Stream are read straight from the saved Filter, not the page */
						break;
					case 'panel_table':
					case 'panel_bytes':
					case 'panel_packets':
					case 'panel_flows':
					case 'usenat':
						if (!isset_request_var($column)) {
							$column = str_replace('panel_', '', $column);

							if ($value == 'on') {
								set_request_var($column, 'true');
							} else {
								set_request_var($column, 'false');
							}
						}

						break;
					default:
						// cacti_log('The column is : ' . $column . ', Value is: ' . $value);
						if (!isset_request_var($column)) {
							if ($column == 'protocols' && $value != '') {
								set_request_var($column, explode(',', $value));
							} else {
								set_request_var($column, $value);
							}
						} elseif ($value != '' && get_nfilter_request_var($column) == '') {
							set_request_var($column, $value);
						}

						break;
				}
			}
		}

		$_SESSION['sess_last_flowview_filter'] = $_REQUEST;
	} elseif (isset_request_var('report')) {
		set_request_var('printed', 0);
		set_request_var('statistics', 0);
	}

	return isset($query['name']) ? $query['name']:'';
}

/**
 * Validates and stores this view's filter request variables, restoring
 * the last-used query from the session when none is explicitly
 * requested, and seeding the session's per-query settings from the
 * saved query's database row on first access. Called from this
 * script's main flow before rendering the flow view.
 *
 * @return void
 */
function flowview_request_vars(): void {
	/* restore the last session just in case */
	if (!isset_request_var('query')) {
		if (isset($_SESSION['sess_fview_query_last'])) {
			set_request_var('query', $_SESSION['sess_fview_query_last']);
		}
	} else {
		$_SESSION['sess_fview_query_last'] = get_filter_request_var('query');
	}

	/**
	 * Take the settings from the Filter as it is saved when the session holds
	 * none for it yet, such as the first time it is shown or after it was
	 * edited.  Otherwise validate_store_request_vars() would fall back to its
	 * defaults below, and the saved settings would never be shown.
	 */
	if (isset_request_var('query') && get_filter_request_var('query') > 0 && !flowview_filter_session_exists(get_request_var('query'))) {
		$listener = flowview_db_fetch_row_prepared('SELECT *
			FROM plugin_flowview_queries
			WHERE id = ?',
			array(get_request_var('query')));

		if (cacti_sizeof($listener)) {
			flowview_seed_filter_request_vars($listener);

			if (isset_request_var('graph_link')) {
				set_request_var('predefined_timespan', '0');
			}
		}
	}

	/* the report is not sent for a Filter that has one, as it is part of the Filter */
	if (isset_request_var('query') && get_filter_request_var('query') > 0) {
		$filter_report = flowview_filter_report_key(flowview_db_fetch_row_prepared('SELECT statistics, printed
			FROM plugin_flowview_queries
			WHERE id = ?',
			array(get_request_var('query'))) ?: []);

		if ($filter_report != '') {
			set_request_var('report', $filter_report);
		}
	}

    /* ================= input validation and session storage ================= */
    /* the Listener and Stream are part of the Filter, so the report page neither shows nor sends them */
    $filters = array(
		'sortfield' => array(
			'filter' => FILTER_CALLBACK,
			'options' => ['options' => 'sanitize_search_string'],
			'default' => 'bytes'
		),
		'report' => array(
			'filter' => FILTER_CALLBACK,
			'options' => ['options' => 'sanitize_search_string'],
			'default' => 0
		),
		'cutofflines' => [
			'filter' => FILTER_VALIDATE_INT,
			'options' => ['options' => ['min_range' => 1]],
			'default' => '20'
		],
		'cutoffoctets' => [
			'filter' => FILTER_VALIDATE_INT,
			'options' => ['options' => ['min_range' => 0]],
			'default' => '1000000'
		],
		'predefined_timespan' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => read_user_setting('default_timespan')
		),
		'exclude' => [
			'filter' => FILTER_VALIDATE_INT,
			'default' => '0'
		],
		'date1' => array(
			'filter' => FILTER_CALLBACK,
			'options' => ['options' => 'sanitize_search_string'],
			'default' => ''
		),
		'date2' => array(
			'filter' => FILTER_CALLBACK,
			'options' => ['options' => 'sanitize_search_string'],
			'default' => ''
		),
		'domains' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(true|false)')),
			'default' => 'true'
		),
		'usenat' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(true|false)')),
			'default' => 'false'
		),
		'table' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(true|false)')),
			'default' => 'false'
		),
		'bytes' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(true|false)')),
			'default' => 'false'
		),
		'packets' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(true|false)')),
			'default' => 'false'
		),
		'flows' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(true|false)')),
			'default' => 'false'
		),
		'graph_type' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(bar|pie|treemap)')),
			'default' => 'bar'
		),
		'graph_height' => [
			'filter' => FILTER_VALIDATE_INT,
			'default' => '400'
		]
	);

	validate_store_request_vars($filters, 'sess_fv_' . get_filter_request_var('query'));
	/* ================= input validation ================= */
}

