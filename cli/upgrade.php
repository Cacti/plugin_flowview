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
require_once('./plugins/flowview/setup.php');

// The configured CLI interpreter can differ from the web server's PHP.
if (!flowview_check_php_version()) {
	exit(1);
}

require_once('./lib/poller.php');
require_once('./plugins/flowview/includes/functions.php');
require_once('./plugins/flowview/includes/database.php');
require_once('./plugins/flowview/includes/nbar_common.php');
require_once('./plugins/flowview/includes/nbar_upgrade.php');
require_once('./plugins/flowview/includes/flow_templates.php');
require_once('./plugins/flowview/includes/collector_stats.php');

flowview_connect();

ini_set('max_execution_time', '0');

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

$forcever    = '';
$nbar_worker = '';

if (cacti_sizeof($parms)) {
	foreach($parms as $parameter) {
		if (strpos($parameter, '=')) {
			list($arg, $value) = explode('=', $parameter, 2);
		} else {
			$arg = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '--nbar-worker':
				if (!in_array($value, ['supervise', 'build'], true)) {
					exit(1);
				}
				$nbar_worker = $value;

				break;
			case '--forcever':
				$forcever = $value;
				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit(0);
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit(0);
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;
				display_help();
				exit(1);
		}
	}
}


// Internal maintenance modes never enter the schema-upgrade path.
if ($nbar_worker !== '') {
	if ($nbar_worker === 'supervise') {
		fv_nbar_supervise_maintenance();
	} elseif ((int) read_config_option('flowview_nbar_schema_version') >= FLOWVIEW_NBAR_SCHEMA_VERSION) {
		fv_nbar_cleanup();
		fv_nbar_summary_refresh(20, true);
	}
	exit(0);
}

/* we need to rerun the upgrade, force the current version */
if ($forcever == '') {
	$old_version = db_fetch_cell('SELECT version FROM plugin_config WHERE directory = "flowview"');
} else {
	$old_version = $forcever;
}

$info            = plugin_flowview_version();
$current_version = $info['version'];

/* do a version check */
if ($forcever == '' && $old_version == $current_version && (int) read_config_option('flowview_nbar_schema_version') >= FLOWVIEW_NBAR_SCHEMA_VERSION) {
	cacti_log('Your Flowview is already up to date (v' . $current_version . ' vs v' . $old_version . ') not upgrading.  Use --forcever to override', true, 'FLOWVIEW');

	exit(0);
}

/**
 * Without config.php or config_local.php flowview_connect() falls back to the
 * Cacti database, which does not hold the tables of a dedicated Flowview
 * database. Upgrading there would fail on every table, so stop until the
 * configuration is restored, as plugin_flowview_install() does.
 */
if (!defined('FLOWVIEW_CONFIG')) {
	cacti_log('ERROR: Flowview upgrade skipped: neither config.php nor config_local.php exists in the Flowview plugin directory.  Restore the file from the previous installation, or create it from config.php.dist, and the upgrade will run again', true, 'FLOWVIEW');

	exit(1);
}

$registered = register_process_start('flowview', 'upgrade', 1, 14400);

if (!$registered) {
	if (empty($forcever)) {
		print 'WARNING: Running process detected.  To override use --forcever' . PHP_EOL;
		exit(1);
	}

	print 'WARNING: Running process detected, continuing as --forcever was given' . PHP_EOL;
}

// a launch registration an earlier build left for a web worker is not needed any more, and must not be signalled
unregister_process('flowview', 'upgrade_launch', 0);

// release this run however the script ends, including a fatal error, but never the lock of the run --forcever overrode
if ($registered) {
	register_shutdown_function(static function (): void {
		unregister_process('flowview', 'upgrade', 1);
	});
}

cacti_log('Upgrading from v' . $old_version . ' to ' . $current_version, true, 'FLOWVIEW');

// Fail on failed FlowView writes throughout the upgrade, including nested DDL.
define('FLOWVIEW_SCHEMA_UPGRADE', true);

try {
	flowview_upgrade($current_version, $old_version);
} catch (RuntimeException $e) {
	// An uncaught exception makes Cacti disable the plugin, preventing a retry.
	cacti_log('ERROR: ' . $e->getMessage(), true, 'FLOWVIEW');
	exit(1);
}

// Remove files tombstoned in manifest.json plus the dev-only tests/ tree.
flowview_prune_files();

// Clear the operator notice flag so a later upgrade can raise it again. The
// web hook (flowview_launch_background_upgrade()) stops relaunching this CLI
// once flowview_upgrade() records the new version in plugin_config.
set_config_option('flowview_db_upgrade_notified', 'off');

exit(0);

/**
 * @param string $sql
 *
 * @return mixed
 */
function flowview_upgrade_cell(string $sql): mixed {
	$value = flowview_db_fetch_cell($sql);

	if ($value === false) {
		throw new RuntimeException('Unable to read FlowView schema information');
	}

	return $value;
}

/**
 * Performs the plugin's version upgrade steps: re-registers its hooks
 * and updates the plugin_config record when the recorded version
 * differs from the current one. Called from this script's main flow
 * after determining the old/current versions.
 * @global array $config Cacti global configuration array; used to
 * locate and include includes/irr_tables.php during the
 * schema upgrade steps.
 * @global array $info   The plugin's INFO metadata, used to update the
 * plugin_config record.
 *
 * @param mixed $current
 * @param mixed $old
 *
 * @return void
 */
function flowview_upgrade($current, $old): void {
	// the queue migration and the version steps below read and alter these tables, so create any that are missing first
	$missing = flowview_upgrade_missing_tables();

	if (cacti_sizeof($missing)) {
		cacti_log('Creating missing Flowview tables: ' . implode(', ', $missing), true, 'FLOWVIEW');

		flowview_create_base_tables();
	}

	// applications in the raw flow partitions, converting the history of the first NBAR reports
	if (!flowview_nbar_upgrade()) {
		throw new RuntimeException('Unable to upgrade NBAR history schema');
	}

	if (!flowview_shard_cache_schema_upgrade()) {
		throw new RuntimeException('Unable to upgrade the shard cache schema');
	}

	flowview_shard_cache_remove_failed_scans();

	if (!flowview_filter_state_schema_upgrade()) {
		throw new RuntimeException('Unable to add the enabled column to the Filters');
	}

	// the materialization queue replaces the per-Filter process registrations and the settings queue
	flowview_mq_ensure();
	flowview_mq_migrate_settings_queue();
	flowview_mq_retire_legacy_runs();
	set_config_option('flowview_materialize_launched', '');

	global $config, $info;

	if ($current != $old) {

		api_plugin_register_hook('flowview', 'global_settings_update', 'flowview_global_settings_update', 'setup.php', true);

		api_plugin_register_hook('flowview', 'graph_buttons',            'flowview_graph_button', 'setup.php', true);
		api_plugin_register_hook('flowview', 'graph_buttons_thumbnails', 'flowview_graph_button', 'setup.php', true);

		$bad_titles = flowview_upgrade_cell('SELECT COUNT(*)
			FROM plugin_flowview_schedules
			WHERE title=""');

		if (!flowview_db_column_exists('plugin_flowview_devices', 'cmethod', false)) {
			cacti_log("Adding column cmethod to plugin_flowview_devices table.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_devices ADD COLUMN cmethod int unsigned default "0" AFTER name');

			flowview_db_execute('UPDATE plugin_flowview_devices SET cmethod=1');
		}

		if (flowview_db_column_exists('plugin_flowview_devices', 'nesting', false)) {
			cacti_log("Removing nesting columns from plugin_flowview_devices table.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_devices
				DROP COLUMN nesting,
				DROP COLUMN version,
				DROP COLUMN rotation,
				DROP COLUMN expire,
				DROP COLUMN compression'
			);
		}

		if (!flowview_db_column_exists('plugin_flowview_devices', 'protocol', false)) {
			flowview_db_execute('ALTER TABLE plugin_flowview_devices ADD COLUMN protocol char(3) NOT NULL default "UDP" AFTER port');
		}

		if (!flowview_db_column_exists('plugin_flowview_devices', 'enabled', false)) {
			flowview_db_execute('ALTER TABLE plugin_flowview_devices ADD COLUMN enabled char(2) NOT NULL default "on" AFTER name');
		}

		if (flowview_db_column_exists('plugin_flowview_schedules', 'savedquery', false)) {
			cacti_log("Adding savedquery column to plugin_flowview_schedules table.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_schedules CHANGE COLUMN savedquery query_id INT unsigned NOT NULL default "0"');
		}

		if (!flowview_db_column_exists('plugin_flowview_schedules', 'format_file', false)) {
			cacti_log("Adding format_file column to plugin_flowview_schedules table.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_schedules ADD COLUMN format_file VARCHAR(128) DEFAULT "" AFTER email');
		}

		if (!flowview_db_column_exists('plugin_flowview_schedules', 'timeout', false)) {
			cacti_log("Adding timeout and notification_list columns to plugin_flowview_schedules table.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_schedules
				ADD COLUMN timeout int(10) unsigned NOT NULL default 60 AFTER sendinterval,
				ADD COLUMN notification_list int(10) unsigned NOT NULL default 0 AFTER start,
				MODIFY COLUMN start timestamp NOT NULL default "0000-00-00"');
		}

		flowview_db_execute('DROP TABLE IF EXISTS plugin_flowview_session_cache');
		flowview_db_execute('DROP TABLE IF EXISTS plugin_flowview_session_cache_flow_stats');
		flowview_db_execute('DROP TABLE IF EXISTS plugin_flowview_session_cache_details');

		flowview_db_execute('ALTER TABLE plugin_flowview_queries MODIFY COLUMN sortfield varchar(15) default "bytes"');

		if (!flowview_db_column_exists('plugin_flowview_queries', 'device_id', false)) {
			cacti_log("Adding device_id column to plugin_flowview_queries table.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_queries ADD COLUMN device_id int(11) unsigned NOT NULL default "0" AFTER name');
		}

		if (!flowview_db_column_exists('plugin_flowview_queries', 'template_id', false)) {
			cacti_log("Adding template_id column to plugin_flowview_queries table.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_queries ADD COLUMN template_id int(10) NOT NULL default "-1" AFTER device_id');
		} else {
			$col_type = (string) flowview_upgrade_cell('SELECT COLUMN_TYPE
				FROM information_schema.COLUMNS
				WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME = "plugin_flowview_queries"
				AND COLUMN_NAME = "template_id"
				LIMIT 1');

			if (strpos($col_type, 'unsigned') !== false) {
				cacti_log("Updating template_id column to plugin_flowview_queries table to signed.", true, 'FLOWVIEW');

				flowview_db_execute('ALTER TABLE plugin_flowview_queries MODIFY COLUMN template_id int(10) NOT NULL default "-1" AFTER device_id');
			}
		}

		/* check the lastsent default and fix it if required */
		$col_default = (string) flowview_upgrade_cell('SELECT COLUMN_DEFAULT
			FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = "plugin_flowview_schedules"
			AND COLUMN_NAME = "lastsent"
			LIMIT 1');

		if ($col_default == '' || stripos($col_default, 'null') !== false) {
			cacti_log("Updating lastsent column to plugin_flowview_schedules table to have a default.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_schedules MODIFY COLUMN lastsent bigint UNSIGNED NOT NULL default "0"');
		}

		if (!flowview_db_column_exists('plugin_flowview_queries', 'ex_addr', false)) {
			cacti_log("Adding ex_addr column to plugin_flowview_queries table.", true, 'FLOWVIEW');

			flowview_db_execute('ALTER TABLE plugin_flowview_queries ADD COLUMN ex_addr varchar(46) NOT NULL default "" AFTER template_id');
		}

		flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_arin_information` (
			`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			`cidr` varchar(20) NOT NULL DEFAULT '',
			`net_range` varchar(64) NOT NULL DEFAULT '',
			`name` varchar(64) NOT NULL DEFAULT '',
			`parent` varchar(64) NOT NULL DEFAULT '',
			`net_type` varchar(64) NOT NULL DEFAULT '',
			`origin` varchar(64) NOT NULL DEFAULT '',
			`registration` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
			`last_changed` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
			`comments` varchar(128) NOT NULL DEFAULT '',
			`self` varchar(128) NOT NULL DEFAULT '',
			`alternate` varchar(128) NOT NULL DEFAULT '',
			`json_data` blob NOT NULL DEFAULT '',
			PRIMARY KEY (`id`),
			UNIQUE KEY `cidr` (`cidr`))
			ENGINE=InnoDB
			ROW_FORMAT=DYNAMIC
			COMMENT='Holds ARIN Records Downloaded for Caching'");

		// the table, then the column: swapped, this dropped the report log on every upgrade
		if (!db_column_exists('reports_log', 'sent_by')) {
			flowview_db_check_write(db_execute('DROP TABLE IF EXISTS reports_log'));
		}

		flowview_db_check_write(db_execute("CREATE TABLE IF NOT EXISTS `reports_log` (
			`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			`name` varchar(64) NOT NULL DEFAULT '',
			`source` varchar(20) NOT NULL DEFAULT '',
			`source_id` int(10) unsigned NOT NULL DEFAULT 0,
			`report_output_type` varchar(5) NOT NULL DEFAULT '',
			`report_raw_data` longblob,
			`report_raw_output` longblob,
			`report_txt_output` longblob,
			`report_html_output` longblob,
			`notification` blob NOT NULL DEFAULT '',
			`send_type` int(10) unsigned NOT NULL DEFAULT 0,
			`send_time` timestamp NOT NULL DEFAULT current_timestamp(),
			`run_time` double NOT NULL DEFAULT 0,
			`sent_by` varchar(20) NOT NULL DEFAULT '',
			`sent_id` int(11) NOT NULL DEFAULT -1,
			PRIMARY KEY (`id`),
			KEY `source` (`source`),
			KEY `source_id` (`source_id`))
			ENGINE=InnoDB
			COMMENT='Holds All Cacti Report Output'"));

		flowview_db_check_write(db_execute("CREATE TABLE IF NOT EXISTS `reports_queued` (
			`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			`name` varchar(64) NOT NULL DEFAULT '',
			`source` varchar(20) NOT NULL DEFAULT '',
			`source_id` int(10) unsigned NOT NULL DEFAULT 0,
			`status` varchar(10) NOT NULL DEFAULT 'pending',
			`scheduled_time` timestamp NOT NULL DEFAULT '0000-00-00',
			`start_time` timestamp NOT NULL DEFAULT '0000-00-00',
			`run_command` varchar(512) NOT NULL DEFAULT '',
			`run_timeout` int(10) NOT NULL DEFAULT '60',
			`notification` blob NOT NULL DEFAULT '',
			`request_type` int(10) unsigned NOT NULL DEFAULT 0,
			`requested_by` varchar(20) NOT NULL DEFAULT '',
			`requested_id` int(11) NOT NULL DEFAULT -1,
			PRIMARY KEY (`id`),
			KEY `source` (`source`),
			KEY `source_id` (`source_id`))
			ENGINE=InnoDB
			ROW_FORMAT=DYNAMIC
			COMMENT='Holds Scheduled Reports'"));

		if (db_column_exists('reports_queued', 'requeste_type')) {
			flowview_db_check_write(db_execute('ALTER TABLE reports_queued
				CHANGE COLUMN requeste_type request_type int(10) unsigned NOT NULL DEFAULT 0'));
		}

		if (!flowview_db_column_exists('plugin_flowview_queries', 'graph_type', false)) {
			cacti_log("Adding charting columns to the plugin_flowview_queries table.", true, 'FLOWVIEW');

			flowview_db_execute("ALTER TABLE plugin_flowview_queries
				ADD COLUMN graph_type varchar(10) NOT NULL default 'bar' AFTER resolve,
				ADD COLUMN graph_height int unsigned NOT NULL default '400' AFTER graph_type,
				ADD COLUMN panel_table char(2) NOT NULL default 'on' AFTER graph_height,
				ADD COLUMN panel_bytes char(2) NOT NULL default 'on' AFTER panel_table,
				ADD COLUMN panel_packets char(2) NOT NULL default 'on' AFTER panel_bytes,
				ADD COLUMN panel_flows char(2) NOT NULL default 'on' AFTER panel_packets");
		}

		if (!flowview_db_column_exists('plugin_flowview_dnscache', 'id', false)) {
			flowview_db_execute('ALTER TABLE plugin_flowview_dnscache
				ADD COLUMN id int(11) unsigned AUTO_INCREMENT FIRST,
				DROP PRIMARY KEY,
				ADD PRIMARY KEY(id),
				ADD UNIQUE KEY ip(ip),
				ADD COLUMN source VARCHAR(40) NOT NULL default "" AFTER host');
		}

		if (!flowview_db_column_exists('plugin_flowview_dnscache', 'arin_verified', false)) {
			flowview_db_execute('ALTER TABLE plugin_flowview_dnscache
				ADD COLUMN arin_verified tinyint(3) unsigned DEFAULT 0 AFTER source,
				ADD COLUMN arin_id int(11) unsigned DEFAULT 0 AFTER arin_verified,
				ADD KEY `arin_id` (`arin_id`)');
		}

		flowview_db_execute('ALTER TABLE plugin_flowview_dnscache ENGINE=InnoDB');

		if ($bad_titles) {
			cacti_log("Fixing Bad Titles in the plugin_flowview_schedules table.", true, 'FLOWVIEW');

			/* update titles for those that don't have them */
			flowview_db_execute("UPDATE plugin_flowview_schedules SET title='Ugraded Schedule' WHERE title=''");

			flowview_db_execute('ALTER TABLE plugin_flowview_devices ENGINE=InnoDB');
		}

		// the week, two week and month intervals used to be 5, 10 and 20 days
		flowview_schedule_correct_intervals();

		flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_device_streams` (
			device_id int(11) unsigned NOT NULL default '0',
			ex_addr varchar(46) NOT NULL default '',
			name varchar(64) NOT NULL default '',
			version varchar(5) NOT NULL default '',
			last_updated timestamp NOT NULL default CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (device_id, ex_addr))
			ENGINE=InnoDB,
			ROW_FORMAT=DYNAMIC,
			COMMENT='Plugin Flowview - List of Streams coming into each of the listeners'");


		if (!flowview_db_column_exists('plugin_flowview_device_streams', 'version', false)) {
			flowview_db_execute('ALTER TABLE plugin_flowview_device_streams
				ADD COLUMN version varchar(5) NOT NULL default "" AFTER name');
		}

		if (!flowview_db_column_exists('plugin_flowview_devices', 'last_updated', false)) {
			flowview_db_execute('ALTER TABLE plugin_flowview_devices ADD COLUMN last_updated TIMESTAMP NOT NULL default CURRENT_TIMESTAMP');
		}

		if (flowview_db_column_exists('plugin_flowview_device_streams', 'ext_addr', false)) {
			flowview_db_execute('TRUNCATE plugin_flowview_device_streams');

			flowview_db_execute('ALTER TABLE plugin_flowview_device_streams
				DROP PRIMARY KEY,
				CHANGE COLUMN ext_addr ex_addr varchar(46) NOT NULL default "",
				ADD PRIMARY KEY (device_id, ex_addr)');
		}


		flowview_db_execute("CREATE TABLE IF NOT EXISTS `parallel_database_query` (
			`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			`md5sum` varchar(32) NOT NULL DEFAULT '',
			`md5sum_tables` varchar(32) NOT NULL DEFAULT '',
			`status` varchar(10) NOT NULL DEFAULT 'pending',
			`user_id` int(10) unsigned NOT NULL DEFAULT 0,
			`total_shards` int(10) unsigned NOT NULL DEFAULT 0,
			`cached_shards` int(10) unsigned NOT NULL DEFAULT 0,
			`finished_shards` int(10) unsigned NOT NULL DEFAULT 0,
			`map_table` varchar(40) NOT NULL DEFAULT '',
			`map_create` blob NOT NULL DEFAULT '',
			`map_query` blob NOT NULL DEFAULT '',
			`map_range` varchar(128) NOT NULL DEFAULT '',
			`map_range_params` varchar(128) NOT NULL DEFAULT '',
			`reduce_query` blob NOT NULL DEFAULT '',
			`results` longblob NOT NULL DEFAULT '',
			`created` timestamp NOT NULL DEFAULT current_timestamp(),
			`time_to_live` int(10) unsigned NOT NULL DEFAULT 300,
			PRIMARY KEY (`id`),
			KEY `user_id` (`user_id`),
			KEY `md5sum` (`md5sum`))
			ENGINE=InnoDB
			ROW_FORMAT=DYNAMIC
			COMMENT='Holds Parallel Query Requests'");

		if (flowview_db_table_exists('parallel_database_query_shards') && !flowview_db_table_exists('parallel_database_query_shard')) {
			flowview_db_execute('RENAME TABLE parallel_database_query_shards TO parallel_database_query_shard');
		}

		flowview_db_execute("CREATE TABLE IF NOT EXISTS `parallel_database_query_shard` (
			`query_id` bigint(20) unsigned NOT NULL DEFAULT 0,
			`shard_id` int(10) unsigned NOT NULL DEFAULT 0,
			`full_scan` tinyint(3) unsigned DEFAULT 1,
			`status` varchar(10) NOT NULL DEFAULT 'pending',
			`map_table` varchar(64) NOT NULL DEFAULT '',
			`map_partition` varchar(20) NOT NULL DEFAULT '',
			`map_query` blob NOT NULL DEFAULT '',
			`map_params` blob NOT NULL DEFAULT '',
			`created` timestamp NULL DEFAULT current_timestamp(),
			`completed` timestamp NULL DEFAULT NULL,
			PRIMARY KEY (`query_id`,`shard_id`))
			ENGINE=InnoDB
			ROW_FORMAT=DYNAMIC
			COMMENT='Holds Parallel Query Shard Requests'");

		if (!flowview_db_column_exists('parallel_database_query', 'map_range', false)) {
			flowview_db_execute("ALTER TABLE `parallel_database_query`
				ADD COLUMN map_range VARCHAR(128) NOT NULL default '' AFTER map_query,
				ADD COLUMN map_range_params VARCHAR(128) NOT NULL default '' AFTER map_range");
		}

		if (!flowview_db_column_exists('parallel_database_query', 'md5sum_tables', false)) {
			flowview_db_execute("ALTER TABLE `parallel_database_query`
				ADD COLUMN md5sum_tables VARCHAR(32) NOT NULL default '' AFTER md5sum");
		}

		if (!flowview_db_column_exists('parallel_database_query', 'cached_shards', false)) {
			flowview_db_execute("ALTER TABLE `parallel_database_query`
				ADD COLUMN cached_shards int(10) unsigned NOT NULL DEFAULT 0 AFTER total_shards");
		}

		if (!flowview_db_column_exists('parallel_database_query', 'map_create', false)) {
			flowview_db_execute("ALTER TABLE `parallel_database_query`
				ADD COLUMN map_create blob NOT NULL DEFAULT '' AFTER map_table");
		} else {
			flowview_db_execute("ALTER TABLE `parallel_database_query`
				MODIFY COLUMN map_create blob NOT NULL DEFAULT ''");
		}

		if (!flowview_db_column_exists('parallel_database_query_shard', 'full_scan', false)) {
			flowview_db_execute("ALTER TABLE `parallel_database_query_shard`
				ADD COLUMN full_scan tinyint(3) unsigned NOT NULL DEFAULT 1 AFTER shard_id");
		}

		flowview_db_execute("CREATE TABLE IF NOT EXISTS `parallel_database_query_shard_cache` (
			`md5sum` varchar(32) NOT NULL DEFAULT '',
			`map_table` varchar(64) NOT NULL DEFAULT '',
			`map_partition` varchar(20) NOT NULL DEFAULT '',
			`min_date` timestamp(6) NOT NULL default '0000-00-00',
			`max_date` timestamp(6) NOT NULL default '0000-00-00',
			`max_sequence` bigint(20) unsigned NOT NULL default '0',
			`row_count` bigint(20) unsigned NOT NULL default '0',
			`results` longblob NOT NULL DEFAULT '',
			`date_created` timestamp DEFAULT current_timestamp(),
			PRIMARY KEY (`md5sum`,`map_table`,`map_partition`))
			ENGINE=InnoDB
			ROW_FORMAT=DYNAMIC
			COMMENT='Holds Parallel Query Shard Results for Partition Full Scans based upon the md5sum of the Map Query'");

		/* going through a learning curve here */
		if (flowview_db_table_exists('plugin_flowivew_radb_routes')) {
			flowview_db_execute('DROP TABLE IF EXISTS plugin_flowivew_radb_routes');
		}

		if (flowview_db_table_exists('plugin_flowivew_routes')) {
			flowview_db_execute('DROP TABLE IF EXISTS plugin_flowivew_routes');
		}

		if (!flowview_db_column_exists('plugin_flowview_irr_route', 'country', false)) {
			flowview_db_execute('DROP TABLE IF EXISTS plugin_flowview_irr_route');
		}

		require_once($config['base_path'] . '/plugins/flowview/includes/irr_tables.php');

		flowview_create_irr_tables();

		if (flowview_db_column_exists('plugin_flowview_arin_information', 'origin_as', false)) {
			flowview_db_execute("ALTER TABLE plugin_flowview_arin_information CHANGE COLUMN origin_as origin varchar(20) NOT NULL DEFAULT ''");
		}

		flowview_db_check_write(db_execute("UPDATE plugin_realms
			SET file='flowview_devices.php,flowview_schedules.php,flowview_filters.php,flowview_databases.php'
			WHERE plugin='flowview'
			AND file LIKE '%devices%'"));

		$raw_tables = flowview_db_fetch_assoc('SELECT TABLE_NAME, TABLE_COLLATION, ENGINE
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME LIKE "plugin_flowview_raw_%"
			ORDER BY TABLE_NAME DESC');

		if (!is_array($raw_tables)) {
			throw new RuntimeException('Unable to list FlowView raw partitions');
		}

		$raw_engine = get_set_default_fast_engine();

		foreach($raw_tables as $t) {
			/* the same locked plan the materializer and poller use, worked out from the table as it is now */
			if (flowview_alter_partition($t['TABLE_NAME'], $raw_engine) === 'busy') {
				// the materializer or the poller is altering it, and brings it up to date itself
				cacti_log('WARNING: Partition ' . $t['TABLE_NAME'] . ' was left as it is, as another process held it for ' . FLOWVIEW_ALTER_LOCK_WAIT . ' seconds', false, 'FLOWVIEW');
			}
		}

		flowview_db_execute('ALTER TABLE plugin_flowview_arin_information
			MODIFY COLUMN comments VARCHAR(512) NOT NULL default ""');

		flowview_db_execute('UPDATE plugin_flowview_queries SET protocols = "" WHERE protocols IS NULL');
		flowview_db_execute('ALTER TABLE plugin_flowview_queries
			MODIFY COLUMN protocols VARCHAR(255) NOT NULL default ""');

		if (!flowview_db_column_exists('plugin_flowview_devices', 'bind_address', false)) {
			flowview_db_execute("ALTER TABLE `plugin_flowview_devices`
				ADD COLUMN bind_address VARCHAR(32) NOT NULL default '0.0.0.0' AFTER cmethod");
		}

		if (flowview_db_column_exists('plugin_flowview_devices', 'allowfrom', false)) {
			flowview_db_execute("ALTER TABLE plugin_flowview_devices MODIFY COLUMN allowfrom varchar(256) NOT NULL DEFAULT '0.0.0.0'");
		}

		flowview_db_execute('UPDATE plugin_flowview_devices SET bind_address = "0.0.0.0" WHERE bind_address = "0"');
		flowview_db_execute('UPDATE plugin_flowview_devices SET allowfrom = "0.0.0.0" WHERE allowfrom = "0"');

		if (!flowview_db_column_exists('plugin_flowview_queries', 'postnatsourceip', false)) {
			cacti_log('Adding post-NAT filter columns to plugin_flowview_queries table.', true, 'FLOWVIEW');

			flowview_db_execute("ALTER TABLE plugin_flowview_queries
				ADD COLUMN postnatsourceip VARCHAR(255) NOT NULL DEFAULT '' AFTER destas,
				ADD COLUMN postnatsourceport VARCHAR(255) NOT NULL DEFAULT '' AFTER postnatsourceip,
				ADD COLUMN postnatdestip VARCHAR(255) NOT NULL DEFAULT '' AFTER postnatsourceport,
				ADD COLUMN postnatdestport VARCHAR(255) NOT NULL DEFAULT '' AFTER postnatdestip");
		}

		if (!flowview_db_column_exists('plugin_flowview_queries', 'usenat', false)) {
			cacti_log('Adding usenat column to plugin_flowview_queries table.', true, 'FLOWVIEW');

			flowview_db_execute("ALTER TABLE plugin_flowview_queries
				ADD COLUMN usenat CHAR(2) NOT NULL DEFAULT '' AFTER panel_flows");
		}

		/**
		 * The post-NAT columns on the (much larger) plugin_flowview_raw_*
		 * partition tables are intentionally NOT altered here -- a busy
		 * install can have hundreds of large partitions, and this
		 * background upgrade needs to stay fast.  Run
		 * cli/upgrade_nat_columns.php manually to backfill existing
		 * partitions; new partitions already include the columns.  See
		 * flowview_nat_safe_sql() in functions.php for how queries degrade
		 * gracefully against partitions that haven't been backfilled yet.
		 *
		 * The same holds for the app_id column: flowview_nbar_upgrade()
		 * adds it to the live partition only, and cli/applications.php
		 * --add-column adds it to older partitions on request.
		 */
	}

	// the tables the steps above may just have created get their application columns too, and the upgrade
	// only counts as done once every one of them has them, so a failed step makes the next page load run it again
	if (!flowview_app_schema_upgrade()) {
		throw new RuntimeException('Unable to add the application columns, the upgrade will run again');
	}
	// after the steps above, which create the streams table of an older install without these columns
	if (!flowview_template_schema_upgrade()) {
		throw new RuntimeException('Unable to upgrade the template schema, the upgrade will run again');
	}

	if (!flowview_geo_schema_upgrade()) {
		throw new RuntimeException('Unable to upgrade the AS number and country tables, the upgrade will run again');
	}

	if (!flowview_irr_schema_upgrade()) {
		throw new RuntimeException('Unable to add or widen the columns of the Internet Routing Registry tables, the upgrade will run again');
	}

	if (!flowview_irr_prune_retired()) {
		throw new RuntimeException('Unable to remove the records of a retired Internet Routing Registry, the upgrade will run again');
	}

	// after the prune, so a retired registry is not counted
	if (!flowview_irr_imports_seed()) {
		throw new RuntimeException('Unable to count the records of the Internet Routing Registries for the Dashboard, the upgrade will run again');
	}

	if (!flowview_if_stream_host_schema_upgrade()) {
		throw new RuntimeException('Unable to add the host_id column to the Streams, the upgrade will run again');
	}

	if (!flowview_stream_stats_schema_upgrade()) {
		throw new RuntimeException('Unable to add the collector counter columns to the Streams, the upgrade will run again');
	}

	if (!flowview_dashboard_cache_create()) {
		throw new RuntimeException('Unable to create the table the Dashboard keeps what is slow to work out in, the upgrade will run again');
	}

	set_config_option('flowview_nbar_schema_version', (string) FLOWVIEW_NBAR_SCHEMA_VERSION);

	// The web launcher retries while the installed version lags the code.
	if ($current != $old) {
		if (function_exists('api_plugin_upgrade_register')) {
			api_plugin_upgrade_register('flowview');
		} else {
			flowview_db_check_write(db_execute_prepared('UPDATE plugin_config SET
				version = ?, name = ?, author = ?, webpage = ?
				WHERE directory = ?',
				[
					$info['version'],
					$info['longname'],
					$info['author'],
					$info['homepage'],
					$info['name']
				]
			));
		}

		// The core registration helper does not report a failed version write.
		if (db_fetch_cell_prepared('SELECT version FROM plugin_config WHERE directory = ?', ['flowview']) !== $current) {
			throw new RuntimeException('Unable to record the FlowView version');
		}

		set_config_option('plugin_flowview_version', $current);
	}

	cacti_log('Flowview Database Upgrade Complete', true, 'FLOWVIEW');
}

/**
 * Prints this script's version and copyright banner. Called from
 * display_help() and when invoked with '--version'.
 *
 * @return void
 */
function display_version(): void {
	$info    = plugin_flowview_version();
	$version = $info['version'];

	print "Cacti Flowview Database Upgrade Utility, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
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

	print PHP_EOL . 'usage: upgrade.php [--forcever=VERSION]' . PHP_EOL . PHP_EOL;
	print 'A command line version of the Cacti Flowview database upgrade tool.  You must execute' . PHP_EOL;
	print 'this command as a super user, or someone who can write a PHP session file.' . PHP_EOL;
	print 'Typically, this user account will be apache, www-run, or root.' . PHP_EOL . PHP_EOL;
	print 'If you are running a beta or alpha version of Cacti and need to rerun' . PHP_EOL;
	print 'the upgrade script, simply set the forcever to the previous release.' . PHP_EOL . PHP_EOL;
	print '--forcever - Force the starting version, say ' . CACTI_VERSION . PHP_EOL;
}
