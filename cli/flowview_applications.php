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

chdir(__DIR__ . '/../../../');
require('./include/cli_check.php');

global $config;
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/plugins/flowview/includes/database.php');
require_once($config['base_path'] . '/plugins/flowview/setup.php');
require_once($config['base_path'] . '/plugins/flowview/includes/functions.php');
require_once($config['base_path'] . '/plugins/flowview/includes/nbar_upgrade.php');

ini_set('max_execution_time', '0');
ini_set('memory_limit', '-1');

flowview_connect();

$shortopts = 'VvHh';
$longopts  = [
	'list',
	'namespace:',
	'import',
	'format:',
	'file:',
	'scope:',
	'add-column',
	'backfill-from-nbar',
	'no-rematerialize',
	'keep-legacy',
	'drop-legacy',
	'rebuild-summaries',
	'start:',
	'end:',
	'profile:',
	'listener-id:',
	'version',
	'help',
];

$options = getopt($shortopts, $longopts);

if (!is_array($options) || !cacti_sizeof($options)) {
	display_help();
	exit(1);
}

// the value of an option given once, or ''
$option = function (string $name) use ($options): string {
	return isset($options[$name]) && is_string($options[$name]) ? $options[$name] : '';
};

$start = $option('start') !== '' ? strtotime($option('start')) : 0;
$end   = $option('end') !== '' ? strtotime($option('end')) : time() + 3600;

if ($start === false || $end === false || $end <= $start) {
	print 'ERROR: --start and --end must be dates, and --end must be after --start' . PHP_EOL;
	exit(1);
}

$say = function (string $text): void {
	print $text . PHP_EOL;
};

if (isset($options['V']) || isset($options['v']) || isset($options['version'])) {
	display_version();
	exit(0);
}

if (isset($options['H']) || isset($options['h']) || isset($options['help'])) {
	display_help();
	exit(0);
}

flowview_app_create_tables();

if (isset($options['import'])) {
	$format = $option('format');
	$file   = $option('file');

	if (!in_array($format, ['cisco', 'juniper', 'ndpi', 'csv'], true) || !is_readable($file)) {
		print 'ERROR: --import needs --format=cisco|juniper|ndpi|csv and a readable --file' . PHP_EOL;
		exit(1);
	}

	$imported = 0;

	foreach (flowview_app_parse_catalog($format, (string) file_get_contents($file)) as $identity) {
		if ($option('scope') !== '' && $identity['scope'] === '') {
			$identity['scope'] = $option('scope');
		}

		if (flowview_app_lookup($identity, 'imported') > 0) {
			$imported++;
		}
	}

	$say(sprintf('Imported %d application(s) from %s', $imported, $file));
}

if (isset($options['list'])) {
	$where  = $option('namespace') !== '' ? 'WHERE namespace = ?' : '';
	$params = $option('namespace') !== '' ? [$option('namespace')] : [];

	$rows = flowview_db_fetch_assoc_prepared("SELECT id, namespace, scope, app_key, name, category, source
		FROM plugin_flowview_applications
		$where
		ORDER BY namespace, name, app_key",
		$params);

	printf('%-8s %-10s %-16s %-20s %-32s %-20s %s' . PHP_EOL, 'Id', 'Namespace', 'Scope', 'Key', 'Name', 'Category', 'Source');

	foreach ((array) $rows as $row) {
		printf('%-8s %-10s %-16s %-20s %-32s %-20s %s' . PHP_EOL, $row['id'], $row['namespace'], $row['scope'], $row['app_key'], $row['name'], $row['category'], $row['source']);
	}
}

if (isset($options['profile'])) {
	$listener = (int) $option('listener-id');

	if (!preg_match('/^(.+)=([a-z]+)$/', $option('profile'), $matches) || !array_key_exists($matches[2], flowview_app_profiles()) || $listener <= 0) {
		print 'ERROR: --profile=EXPORTER=PROFILE needs --listener-id, PROFILE is one of ' . implode(', ', array_keys(flowview_app_profiles())) . PHP_EOL;
		exit(1);
	}

	flowview_app_schema_upgrade();

	flowview_db_execute_prepared('UPDATE plugin_flowview_device_streams
		SET app_profile = ?
		WHERE device_id = ?
		AND ex_addr = ?',
		[$matches[2], $listener, $matches[1]]);

	$say(sprintf('Stream %s of Listener %d now uses the %s profile, which the listener picks up within 5 minutes', $matches[1], $listener, $matches[2]));
}

if (isset($options['add-column'])) {
	$added = 0;

	foreach (flowview_get_partition_tables() as $table) {
		$time = flowview_table_name_to_time($table, 'end_time');

		if ($time === false || $time < $start || flowview_table_name_to_time($table, 'start_time') >= $end) {
			continue;
		}

		if (!flowview_db_column_exists($table, 'app_id', false)) {
			$say("Adding app_id to $table");

			if (flowview_app_add_column($table)) {
				$added++;
			}
		}
	}

	$say(sprintf('Added app_id to %d partition(s)', $added));
}

if (isset($options['backfill-from-nbar'])) {
	$result = flowview_nbar_backfill((int) $start, (int) $end, $say, isset($options['add-column']));

	if ($result['busy']) {
		print 'ERROR: Another process, such as the upgrade, is working on the legacy NBAR tables, try again later' . PHP_EOL;
		exit(1);
	}

	$say(sprintf('Backfill complete: %d legacy slice(s), %d flow(s) given their application, %d partition(s) changed', $result['slices'], $result['rows'], cacti_sizeof($result['partitions'])));

	if (cacti_sizeof($result['skipped'])) {
		$say(sprintf('NOTE: %d partition(s) have no app_id column and were skipped, use --add-column to include them', cacti_sizeof($result['skipped'])));
	}

	if (!isset($options['no-rematerialize']) && cacti_sizeof($result['partitions'])) {
		$filters = flowview_app_rematerialize($result['partitions']);

		$say(sprintf('Dropped the cached results of the changed partitions, and started materializing %d Filter(s) for them', cacti_sizeof($filters)));
	}

	if (isset($options['keep-legacy'])) {
		$say(sprintf('Kept the %d legacy table(s) that were copied completely, as --keep-legacy asked', cacti_sizeof($result['complete'])));
	} elseif (cacti_sizeof($result['complete'])) {
		$say(sprintf('Dropped %d legacy table(s) that were copied completely', (int) flowview_nbar_drop_legacy($result['complete'], $say)));
	}

	$left = cacti_sizeof(fv_nbar_legacy_tables());

	if ($left) {
		$say(sprintf('%d legacy table(s) remain, as their range was not covered or a partition of theirs was skipped.  The NBAR retention drops them, or use --drop-legacy', $left));
	}
}

if (isset($options['drop-legacy'])) {
	$say('Dropping every table of the first NBAR reports, whether or not their applications were copied onto the raw flows');

	$dropped = flowview_nbar_purge_legacy($say);

	if ($dropped === false) {
		print 'ERROR: Another process, such as the upgrade or a backfill, is working on the legacy NBAR tables, try again later' . PHP_EOL;
		exit(1);
	}

	$say(sprintf('Dropped %d legacy table(s).  The NBAR summaries are kept', $dropped));
}

if (isset($options['rebuild-summaries'])) {
	// only hours whose flows are still retained, so a summary is never rebuilt from nothing
	$tables = fv_nbar_data_tables();
	$first  = cacti_sizeof($tables) ? max((int) $start, $tables[0]['start'] + 3600) : 0;
	$last   = cacti_sizeof($tables) ? min((int) $end, $tables[cacti_sizeof($tables) - 1]['end'] - 3600) : 0;

	if ($last > $first) {
		flowview_db_execute_prepared('UPDATE plugin_flowview_nbar_hours
			SET revision = revision + 1
			WHERE hour >= ?
			AND hour < ?',
			[(int) (floor($first / 3600) * 3600), (int) $last]);

		// the daily summaries check the revisions of their hours, so they follow on their own
		$say(sprintf('Marked %d hour(s) to be summarised again by the next poller cycles', flowview_db_affected_rows()));
	} else {
		$say('There are no retained flows with an application in that range');
	}
}

exit(0);

/**
 * Prints this script's version banner.
 *
 * @return void
 */
function display_version(): void {
	$info = plugin_flowview_version();

	print 'Cacti FlowView Application Utility, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Prints this script's usage.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print PHP_EOL . 'usage: flowview_applications.php [options]' . PHP_EOL . PHP_EOL;
	print 'Manage the applications (Cisco NBAR2 and the vendor equivalents) FlowView stores' . PHP_EOL . PHP_EOL;
	print '--list [--namespace=NS]            List the known applications' . PHP_EOL;
	print '--import --format=FMT --file=PATH  Name applications from a catalog you produced:' . PHP_EOL;
	print '                                     cisco   show ip nbar protocol-id' . PHP_EOL;
	print '                                     juniper show services application-identification application summary' . PHP_EOL;
	print '                                     ndpi    ndpi_protocol_ids.h of an nDPI source tree' . PHP_EOL;
	print '                                     csv     namespace,key,name[,description,category,sub_category,app_group[,scope]]' . PHP_EOL;
	print '         [--scope=EXPORTER]        Apply device local ids (e.g. Juniper custom applications) to one exporter' . PHP_EOL;
	print '--profile=EXPORTER=PROFILE --listener-id=N' . PHP_EOL;
	print '                                   Set the application decoder of a stream: ' . implode(', ', array_keys(flowview_app_profiles())) . PHP_EOL;
	print '--add-column [--start --end]       Add app_id to raw partitions created before application support' . PHP_EOL;
	print '--backfill-from-nbar [--start --end] [--add-column] [--no-rematerialize] [--keep-legacy]' . PHP_EOL;
	print '                                   Copy the applications of the legacy NBAR slices onto the raw flows,' . PHP_EOL;
	print '                                   materialize the Filters of the changed partitions again, and drop' . PHP_EOL;
	print '                                   the legacy tables that were copied completely unless --keep-legacy' . PHP_EOL;
	print '--drop-legacy                      Drop every table of the first NBAR reports (#295/#297) now, copied or' . PHP_EOL;
	print '                                   not.  Their applications are lost for the flows not backfilled yet,' . PHP_EOL;
	print '                                   and their names if the upgrade has not moved them yet' . PHP_EOL;
	print '--rebuild-summaries [--start --end]' . PHP_EOL;
	print '                                   Summarise the retained hours again, for instance after a backfill' . PHP_EOL . PHP_EOL;
}
