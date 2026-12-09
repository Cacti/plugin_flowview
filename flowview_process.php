#!/usr/bin/env php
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

chdir(__DIR__ . '/../../');
require('./include/cli_check.php');

global $config;
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/plugins/flowview/setup.php');
require_once($config['base_path'] . '/plugins/flowview/includes/functions.php');
require_once($config['base_path'] . '/plugins/flowview/includes/collector_stats.php');
require_once($config['base_path'] . '/plugins/flowview/includes/dashboard.php');

flowview_connect();

ini_set('max_execution_time', 0);
ini_set('memory_limit', '-1');

$debug = false;
$maint = false;

$shortopts = 'VvHh';
$longopts = [
	'maint',
	'debug',
	'version',
	'help',
];

$options = getopt($shortopts, $longopts);

foreach($options as $arg => $value) {
	switch($arg) {
		case 'maint':
			$maint = true;

			break;
		case 'debug':
			$debug = true;

			break;
		case 'version':
			display_version();
			exit(0);
		case 'help':
			display_help();
			exit(0);
		default:
			print 'ERROR: Invalid options' . PHP_EOL;
			exit(1);
	}
}

$templates = [];

$t = time();
$r = intval($t / 60) * 60;
$start = microtime(true);

$last = read_config_option('flowview_last_change');
if (empty($last)) {
	$last = $t - read_config_option('poller_interval');
	set_config_option('flowview_last_change', $last);
} else {
	set_config_option('flowview_last_change', $t);
}

// Maintenance is at midnight
if (date('z', $last) != date('z', time())) {
	$maint = true;
}

/* the Send Intervals of Schedules saved when a week was 5 days, before they are queued */
flowview_schedule_correct_intervals();

$queued_reports = array_rekey(
	db_fetch_assoc('SELECT rq.source_id
 		FROM reports_queued AS rq
   		WHERE rq.source = "flowview"'),
	'source_id', 'source_id'
);

if (cacti_sizeof($queued_reports)) {
	$sql_where  = ' AND fs.id NOT IN (' . implode(', ', array_fill(0, cacti_sizeof($queued_reports), '?')) . ')';
	$sql_params = array_values($queued_reports);
} else {
	$sql_where  = '';
	$sql_params = [];
}

$sql_params[] = $t;

/* a Schedule whose Filter is gone or disabled is not queued, it would only be skipped; until the upgrade adds the column every Filter is enabled */
$filter_enabled = flowview_filter_enabled_sql('fq');

$schedules = flowview_db_fetch_assoc_prepared("SELECT fs.*
	FROM plugin_flowview_schedules AS fs
	INNER JOIN plugin_flowview_queries AS fq
	ON fq.id = fs.query_id
	WHERE fs.enabled = 'on'
	" . ($filter_enabled != '' ? "AND $filter_enabled" : '') . "
	$sql_where
	AND (? - fs.sendinterval > fs.lastsent)",
	$sql_params);

$php = read_config_option('path_php_binary');

if (cacti_sizeof($schedules)) {
	foreach ($schedules as $s) {
		$command   = "$php {$config['base_path']}/plugins/flowview/run_schedule.php";
		$name      = $s['title'];
		$source    = 'flowview';
		$source_id = $s['id'];

		$notification = [];

		if ($s['email'] != '') {
			$notification['email']['to_email'] = $s['email'];
		}

		if ($s['notification_list'] > 0) {
			$notification['notification_list']['id'] = $s['notification_list'];
		}

		reports_queue($name, 1, $source, $source_id, $command, $notification);
	}
}

/* run all scheduled reports */
exec_background($php, cacti_escapeshellarg($config['base_path'] . '/plugins/flowview/run_schedule.php') . ' --scheduled');

$total = flowview_db_fetch_cell('SELECT COUNT(*) FROM plugin_flowview_devices');

/* determine how many records were inserted */
$last_sequence = read_config_option('flowview_last_sequence');
$last_table    = read_config_option('flowview_last_table');

$tables      = get_tables_range($last, $t);
$records     = 0;
$sequence    = 0;
$nlast_table = '';

foreach($tables as $table) {
	if (empty($last_sequence)) {
		$data = flowview_db_fetch_row_prepared("SELECT COUNT(*) AS totals, MAX(sequence) AS sequence
			FROM $table
			WHERE end_time >= ?",
			array(date('Y-m-d H:i:s', $last)));

		$nlast_table = $table;
	} elseif ($last_table == $table) {
		$data = flowview_db_fetch_row_prepared("SELECT COUNT(*) AS totals, MAX(sequence) AS sequence
			FROM $table
			WHERE sequence > ?",
			[$last_sequence]);

		$nlast_table = $table;
	} else {
		$data = flowview_db_fetch_row("SELECT COUNT(*) AS totals, MAX(sequence) AS sequence
			FROM $table");

		$nlast_table = $table;
	}

	if (cacti_sizeof($data)) {
		$sequence = intval($data['sequence']);
		$records += $data['totals'];
	}
}

$raw_engine = get_set_default_fast_engine();

/*
 * A materialization gets the partitions ready itself, and waits for any alter
 * that is running on them, so it is left to do that, rather than starting more.
 * A runner that stopped without finishing is taken back first, and its Filter
 * queued again.
 */
flowview_materialize_reap();

if (!cacti_sizeof(flowview_get_materializing_filters())) {
	/* every partition that has rotated, so ones missed while the poller was not running are caught up */
	foreach (flowview_convert_cold_partitions($raw_engine) as $table) {
		flowview_debug("Converted partition {$table} to {$raw_engine}");
	}
}

set_config_option('flowview_last_sequence', $sequence);
set_config_option('flowview_last_table', $nlast_table);

/* prune expired query results */
parallel_database_query_expire();

/* partitions that went cold this cycle are queued for every filter */
flowview_materialize_rotated_partitions();

/* a time without flows between flows means the reports of it are incomplete, so it is logged once */
flowview_log_data_gaps();

/* the exporters of deleted listeners, which no listener prunes */
flowview_stream_prune_orphans();

if ($maint) {
	flowview_debug('Performing Table Maintenance');

	// 0 - Daily, 1 - Hourly
	$partition_mode = read_config_option('flowview_partition');

	$retention_days = (int) read_config_option('flowview_retention');

	if ($retention_days > 0) {
		/* dated from the calendar, so leap years and year boundaries are right */
		$cutoff  = strtotime('-' . $retention_days . ' days');

		$remove_lessthan = date('Y', $cutoff) . substr('000' . date('z', $cutoff), -3) . ($partition_mode == 0 ? '' : '00');

		flowview_debug('Removing partitioned tables with suffix less than ' . $remove_lessthan);
	} else {
		$cutoff          = 0;
		$remove_lessthan = '';

		cacti_log('WARNING: FlowView Data Retention Policy is not set, no partitioned tables are removed', false, 'FLOWVIEW');
	}

	// only this database's partitions, so a copy of it on the same server is never read for what to drop
	$tables = flowview_db_fetch_assoc("SELECT TABLE_NAME
		FROM INFORMATION_SCHEMA.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME LIKE 'plugin_flowview_raw_%'
		ORDER BY TABLE_NAME");

	$dropped = 0;

	if ($remove_lessthan != '' && cacti_sizeof($tables)) {
		foreach($tables as $t) {
			$date_part = str_replace('plugin_flowview_raw_', '', $t['TABLE_NAME']);

			if (flowview_partition_expired($date_part, $cutoff)) {
				$dropped++;
				flowview_debug("Removing partitioned table 'plugin_flowview_raw_" . $date_part . "'");
				flowview_db_execute('DROP TABLE plugin_flowview_raw_' . $date_part);
			}
		}
	}

	flowview_debug('Total number of partition tables dropped is ' . $dropped);

	$cache = flowview_db_fetch_assoc('SELECT * FROM parallel_database_query_shard_cache');

	$dropped = 0;

	if (cacti_sizeof($cache)) {
		foreach($cache as $entry) {
			if ($entry['map_partition'] == '') {
				if (!flowview_db_table_exists($entry['map_table'])) {
					flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
						WHERE md5sum = ?
						AND map_table = ?
						AND map_partition = ?',
						[$entry['md5sum'], $entry['map_table'], $entry['map_partition']]);

					$dropped++;
				}
			}
		}
	}

	flowview_debug('Total number of cached shards dropped is ' . $dropped);

	if ($retention_days > 0) {
		db_execute_prepared('DELETE FROM reports_log
			WHERE send_time < FROM_UNIXTIME(UNIX_TIMESTAMP() - (? * 86400))
			AND source = "flowview"',
			[$retention_days]);
	}

	/* download a fresh copy of the radb.db.gz and load it */
	if (read_config_option('flowview_download_irr') == 'on') {
		flowview_check_databases();
	}
}

/*
 * What the Dashboard is slow to work out, such as the sizes of the FlowView
 * tables, kept for its pages.  After the maintenance, so the sizes leave out
 * the partitions it dropped, and so a failure here can never keep it from
 * running.
 */
try {
	flowview_dashboard_cache_refresh();
} catch (Throwable $e) {
	cacti_log('WARNING: The FlowView Dashboard data could not be kept for its pages: ' . $e->getMessage(), false, 'FLOWVIEW');
}

$end = microtime(true);

$cacti_stats = sprintf(
	'Time:%0.2f ' .
	'Listeners:%s ' .
	'Newrecs:%s ' .
	'Schedules:%s',
	round($end-$start,2),
	$total,
	$records,
	cacti_sizeof($schedules)
);

set_config_option('flowview_stats', $cacti_stats);

/* log to the logfile */
cacti_log('FLOWVIEW STATS: ' . $cacti_stats , true, 'SYSTEM');

/**
 * Prints this script's version and copyright banner. Called from
 * display_help() and when invoked with '--version'.
 *
 * @return void
 */
function display_version(): void {
	$version = get_cacti_cli_version();
	print "Cacti Flow Poller, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Prints the version banner followed by this script's command-line
 * usage summary. Called when invoked with '--help' or with invalid/
 * missing arguments.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print PHP_EOL . 'usage: flowview_process.php [--debug]' . PHP_EOL . PHP_EOL;

	print 'Cacti poller processes reports and imports latest legacy data into' . PHP_EOL;
	print 'the Cacti database.' . PHP_EOL . PHP_EOL;

	print 'Options:' . PHP_EOL;
	print '    --maint Force table maintenance immediately.' . PHP_EOL . PHP_EOL;
	print '    --debug Provide some debug output during collection.' . PHP_EOL . PHP_EOL;
}


