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

/*
 * The upgrade to application support in the raw flow partitions.
 *
 * Installations that ran the first Cisco Apps (NBAR) reports (pull requests
 * #295/#297) kept a second copy of the application flows in UTC time slices,
 * plugin_flowview_nbar_data_*, keyed by the hexadecimal applicationId, with
 * the names in plugin_flowview_nbar_names.  The upgrade:
 *
 *  - moves the names into plugin_flowview_applications,
 *  - converts the hexadecimal ids of the hourly and daily summaries to the
 *    application ids, so the history that was already summarised is kept,
 *  - copies the applications of the hours that were not summarised yet onto
 *    the raw flows, which the summaries are built from from now on,
 *  - and leaves the legacy slices to expire with the NBAR retention.
 *
 * cli/applications.php --backfill-from-nbar copies the applications of
 * the legacy slices onto all of the retained raw flows, so FlowView Filters
 * can report on them as well.
 */

require_once(__DIR__ . '/applications.php');
require_once(__DIR__ . '/nbar_common.php');

if (!defined('FLOWVIEW_NBAR_LEGACY_LOCK')) {
	/* the upgrade, the backfill and the drops of the legacy NBAR tables take turns under this lock */
	define('FLOWVIEW_NBAR_LEGACY_LOCK', 'flowview_nbar_legacy');
}

/**
 * Add the application columns of the console tables.
 *
 * @return bool false when a column could not be added or moved, so the upgrade runs again
 */
function flowview_app_schema_upgrade(): bool {
	$ok = true;

	// where a fresh install has it: after the post-NAT filters, once an older install has those
	if (flowview_db_table_exists('plugin_flowview_queries', false)) {
		$after = flowview_db_column_exists_now('plugin_flowview_queries', 'postnatdestport') ? ' AFTER postnatdestport' : '';

		if (!flowview_db_column_exists_now('plugin_flowview_queries', 'applications')) {
			cacti_log('Adding the applications filter column to plugin_flowview_queries table.', true, 'FLOWVIEW');

			$ok = flowview_db_execute("ALTER TABLE plugin_flowview_queries
				ADD COLUMN applications VARCHAR(255) NOT NULL DEFAULT ''$after") !== false && $ok;
		} elseif ($after !== '' && flowview_db_fetch_cell("SELECT p.COLUMN_NAME
			FROM information_schema.COLUMNS AS a
			INNER JOIN information_schema.COLUMNS AS p
			ON p.TABLE_SCHEMA = a.TABLE_SCHEMA
			AND p.TABLE_NAME = a.TABLE_NAME
			AND p.ORDINAL_POSITION = a.ORDINAL_POSITION - 1
			WHERE a.TABLE_SCHEMA = DATABASE()
			AND a.TABLE_NAME = 'plugin_flowview_queries'
			AND a.COLUMN_NAME = 'applications'") !== 'postnatdestport') {
			// added at the end by an earlier build, or before the post-NAT filters existed
			$ok = flowview_db_execute("ALTER TABLE plugin_flowview_queries
				MODIFY COLUMN applications VARCHAR(255) NOT NULL DEFAULT ''$after") !== false && $ok;
		}
	}

	// when each application was last seen, for the retention of the learned ones; existing ones count as seen now
	if (flowview_db_table_exists('plugin_flowview_applications', false) && !flowview_db_column_exists_now('plugin_flowview_applications', 'last_seen')) {
		$ok = flowview_db_execute("ALTER TABLE plugin_flowview_applications
			ADD COLUMN last_seen date NOT NULL DEFAULT '1970-01-01' AFTER last_updated,
			ADD KEY learned (source, last_seen)") !== false && $ok;

		$ok = flowview_db_execute('UPDATE plugin_flowview_applications SET last_seen = CURDATE()') !== false && $ok;
	}

	if (flowview_db_table_exists('plugin_flowview_device_streams', false) && !flowview_db_column_exists_now('plugin_flowview_device_streams', 'app_profile')) {
		$ok = flowview_db_execute("ALTER TABLE plugin_flowview_device_streams
			ADD COLUMN app_profile VARCHAR(12) NOT NULL DEFAULT 'auto' AFTER version,
			ADD COLUMN app_profile_detected VARCHAR(12) NOT NULL DEFAULT '' AFTER app_profile") !== false && $ok;
	}

	if (flowview_db_table_exists('plugin_flowview_device_templates', false) && !flowview_db_column_exists_now('plugin_flowview_device_templates', 'has_app')) {
		$ok = flowview_db_execute("ALTER TABLE plugin_flowview_device_templates
			ADD COLUMN has_app TINYINT UNSIGNED NOT NULL DEFAULT '0' AFTER supported") !== false && $ok;
	}

	return $ok;
}

/**
 * Add the app_id column to one raw flow partition, after protocol with the
 * other metadata, where a new partition has it.  InnoDB on MariaDB 10.4+ and
 * MySQL 8.0.29+ adds it there instantly; other engines and versions copy the
 * table, which is why only the live partition is altered by the upgrade, and
 * older partitions only on request.
 *
 * @param string $table
 * @param float  $wait  Seconds to wait for another process altering it
 *
 * @return bool Whether the partition has the column
 */
function flowview_app_add_column(string $table, float $wait = 600): bool {
	if (!preg_match('/^plugin_flowview_raw_[0-9]+$/', $table) || !flowview_db_table_exists($table, false)) {
		return false;
	}

	if (flowview_db_column_exists_now($table, 'app_id')) {
		return true;
	}

	$lock = FLOWVIEW_ALTER_LOCK . $table;

	if (!flowview_lock_acquire($lock, FLOWVIEW_LOCK_ALTER_TTL, $wait)) {
		return false;
	}

	try {
		if (!flowview_db_column_exists_now($table, 'app_id')) {
			cacti_log("Adding the app_id column to $table.", false, 'FLOWVIEW');

			if (flowview_db_execute("ALTER TABLE `$table` ADD COLUMN app_id int(10) unsigned NOT NULL DEFAULT '0' AFTER protocol, ALGORITHM=INSTANT", false) === false) {
				flowview_db_execute("ALTER TABLE `$table` ADD COLUMN app_id int(10) unsigned NOT NULL DEFAULT '0' AFTER protocol");
			}
		}

		return flowview_db_column_exists_now($table, 'app_id');
	} finally {
		flowview_lock_release($lock);
	}
}

/**
 * The table mapping the hexadecimal ids of the legacy NBAR tables to
 * application ids.  It is kept while legacy slices remain, for the backfill.
 *
 * @return void
 */
function flowview_nbar_legacy_map_create(): void {
	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_app_migrate` (
		`hex` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		`app_id` int(10) unsigned NOT NULL,
		PRIMARY KEY (`hex`))
		ENGINE=InnoDB
		COMMENT='Plugin Flowview - Legacy NBAR applicationId to application id map'");
}

/**
 * Map legacy hexadecimal applicationIds to application ids, adding the
 * applications to the dictionary with any name the legacy names table had.
 *
 * @param array $hexes The hexadecimal ids
 * @param array $names hex => [name, router] from plugin_flowview_nbar_names
 *
 * @return int The number of ids mapped
 */
function flowview_nbar_legacy_map(array $hexes, array $names = []): int {
	$mapped = 0;

	flowview_nbar_legacy_map_create();

	foreach (array_unique(array_map('strtolower', $hexes)) as $hex) {
		if (!preg_match('/^([0-9a-f]{2}){1,16}$/', $hex)) {
			continue;
		}

		if (flowview_db_fetch_cell_prepared('SELECT app_id FROM plugin_flowview_app_migrate WHERE hex = ?', [$hex]) > 0) {
			continue;
		}

		$identity = flowview_app_decode_ie95((string) hex2bin($hex), (string) ($names[$hex]['router'] ?? ''), 'auto');

		if ($identity === null) {
			continue;
		}

		if (isset($names[$hex])) {
			$identity['name'] = flowview_app_text($names[$hex]['name']);
		}

		$id = flowview_app_lookup($identity, 'migrated');

		if ($id > 0) {
			flowview_db_execute_prepared('INSERT IGNORE INTO plugin_flowview_app_migrate (hex, app_id) VALUES (?, ?)', [$hex, $id]);
			$mapped++;
		}
	}

	return $mapped;
}

/**
 * Convert the legacy NBAR names and summaries to application ids.  Every
 * step can be run again, so an interrupted upgrade simply continues.
 *
 * @param callable|null $say Progress reporter
 *
 * @return bool
 */
function flowview_nbar_legacy_migrate(?callable $say = null): bool {
	$say ??= static function (string $text): void {
		cacti_log($text, false, 'FLOWVIEW');
	};

	$summaries = [];

	foreach (['apps', 'pairs', 'connections', 'daily_apps', 'daily_pairs', 'daily_connections'] as $kind) {
		$table  = "plugin_flowview_nbar_$kind";
		$column = flowview_db_fetch_row("SHOW COLUMNS FROM `$table` LIKE 'app_id'");

		if (is_array($column) && stripos((string) ($column['Type'] ?? ''), 'char') !== false) {
			$summaries[] = $table;
		}
	}

	$has_names = (bool) flowview_db_table_exists('plugin_flowview_nbar_names', false);

	if (!$summaries && !$has_names) {
		return true;
	}

	$names = [];

	if ($has_names) {
		foreach ((array) flowview_db_fetch_assoc('SELECT router, app_id, name FROM plugin_flowview_nbar_names') as $row) {
			$names[strtolower((string) $row['app_id'])] = ['name' => $row['name'], 'router' => $row['router']];
		}
	}

	// a table whose rows all carry the '#' marker must never be read as hexadecimal ids again
	$marked = [];

	if ($summaries) {
		flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_app_migrate_tables` (
			`table_name` varchar(64) NOT NULL,
			PRIMARY KEY (`table_name`))
			ENGINE=InnoDB
			COMMENT='Plugin Flowview - Legacy NBAR summaries whose rows are marked'");

		$marked = array_column((array) flowview_db_fetch_assoc('SELECT table_name FROM plugin_flowview_app_migrate_tables'), 'table_name', 'table_name');
	}

	$hexes = array_keys($names);

	foreach ($summaries as $table) {
		if (!isset($marked[$table])) {
			$hexes = array_merge($hexes, array_column((array) flowview_db_fetch_assoc("SELECT DISTINCT app_id FROM `$table`"), 'app_id'));
		}
	}

	$say(sprintf('NBAR upgrade: mapped %d legacy application ids to the application dictionary', flowview_nbar_legacy_map($hexes, $names)));

	foreach ($summaries as $table) {
		$say("NBAR upgrade: converting the applications of $table");

		// the '#' marks a converted row, so no converted id can equal a hexadecimal id still to convert
		$steps = [];

		if (!isset($marked[$table])) {
			$steps[] = "UPDATE IGNORE `$table` s
				INNER JOIN plugin_flowview_app_migrate m
				ON m.hex = CONVERT(s.app_id USING ascii) COLLATE ascii_bin
				SET s.app_id = CONCAT('#', m.app_id)";
			$steps[] = "DELETE FROM `$table` WHERE app_id NOT LIKE '#%'";
			$steps[] = "INSERT IGNORE INTO plugin_flowview_app_migrate_tables (table_name) VALUES ('$table')";
		}

		$steps[] = "UPDATE `$table` SET app_id = SUBSTRING(app_id, 2) WHERE app_id LIKE '#%'";
		$steps[] = "ALTER TABLE `$table` MODIFY COLUMN app_id int(10) unsigned NOT NULL";

		foreach ($steps as $sql) {
			if (flowview_db_execute($sql) === false) {
				$say("NBAR upgrade: unable to convert $table, the upgrade will try again");

				return false;
			}
		}
	}

	if (flowview_db_table_exists('plugin_flowview_nbar_seen_upgrade', false)) {
		flowview_db_execute('UPDATE plugin_flowview_nbar_seen_upgrade SET app_cursor = NULL WHERE done = 0');
	}

	if ($summaries) {
		flowview_db_execute('DROP TABLE IF EXISTS plugin_flowview_app_migrate_tables');
	}

	if ($has_names) {
		flowview_db_execute('DROP TABLE IF EXISTS plugin_flowview_nbar_names');
	}

	return true;
}

/**
 * Copy the applications of the legacy NBAR slices onto the raw flows they
 * were decoded from.  The legacy records are per minute, so each is matched
 * to the raw flows of the same capture, exporter and connection that ended
 * within a minute of it.  Only flows without an application are updated.
 *
 * @param int           $from        Inclusive start in Unix seconds
 * @param int           $to          Exclusive end in Unix seconds
 * @param callable|null $say         Progress reporter
 * @param bool          $add_columns Add app_id to partitions that do not have it yet
 *
 * A legacy table is complete when the range covered all of its records and
 * every partition they could belong to was updated, so it can be dropped.
 *
 * @return array slices, rows, partitions (that were updated), skipped (partitions without app_id),
 *               complete (the legacy tables fully copied) and busy (another process holds the legacy tables)
 */
function flowview_nbar_backfill(int $from, int $to, ?callable $say = null, bool $add_columns = false): array {
	$say ??= static function (string $text): void {
		cacti_log($text, false, 'FLOWVIEW');
	};

	$result = ['slices' => 0, 'rows' => 0, 'partitions' => [], 'skipped' => [], 'complete' => [], 'busy' => false];

	if (!flowview_lock_acquire(FLOWVIEW_NBAR_LEGACY_LOCK, FLOWVIEW_LOCK_ALTER_TTL)) {
		$result['busy'] = true;

		return $result;
	}

	try {
		return flowview_nbar_backfill_locked($from, $to, $say, $add_columns, $result);
	} finally {
		flowview_lock_release(FLOWVIEW_NBAR_LEGACY_LOCK);
	}
}

/**
 * The backfill, under the legacy lock.
 *
 * @param int      $from        Inclusive start in Unix seconds
 * @param int      $to          Exclusive end in Unix seconds
 * @param callable $say         Progress reporter
 * @param bool     $add_columns Add app_id to partitions that do not have it yet
 * @param array    $result      The empty result
 *
 * @return array
 */
function flowview_nbar_backfill_locked(int $from, int $to, callable $say, bool $add_columns, array $result): array {
	$raw = [];

	foreach (flowview_get_partition_tables() as $table) {
		$start = flowview_table_name_to_time($table, 'start_time');
		$end   = flowview_table_name_to_time($table, 'end_time');

		if ($start !== false && $end !== false) {
			$raw[] = [$table, (int) $start, (int) $end];
		}
	}

	foreach (fv_nbar_legacy_tables() as $slice) {
		if ($slice['end'] <= $from || $slice['start'] >= $to) {
			continue;
		}

		$hexes = array_column((array) flowview_db_fetch_assoc('SELECT DISTINCT app_id FROM `' . $slice['table'] . '`'), 'app_id');

		flowview_nbar_legacy_map($hexes);

		$low      = max($slice['start'], $from);
		$high     = min($slice['end'], $to);
		$complete = flowview_nbar_legacy_covered($slice, $from, $to);

		foreach ($raw as [$table, $start, $end]) {
			if ($end + 3600 <= $low || $start - 3600 >= $high) {
				continue;
			}

			if (!flowview_db_column_exists_now($table, 'app_id') && (!$add_columns || !flowview_app_add_column($table))) {
				$result['skipped'][$table] = true;
				$complete                  = false;

				continue;
			}

			// only the records of this partition's window, which matters for the unsliced table of #295
			$part_low  = max($low, $start - 3600);
			$part_high = min($high, $end + 3600);

			$updated = flowview_db_execute('UPDATE `' . $table . '` r
				INNER JOIN `' . $slice['table'] . '` s
				ON r.listener_id = s.listener_id
				AND r.ex_addr = s.router
				AND r.src_addr = s.src
				AND r.dst_addr = s.dst
				AND r.src_port = s.sport
				AND r.dst_port = s.dport
				AND r.protocol = s.protocol
				AND r.end_time >= FROM_UNIXTIME(s.minute - 60)
				AND r.end_time < FROM_UNIXTIME(s.minute + 120)
				INNER JOIN plugin_flowview_app_migrate m
				ON m.hex = CONVERT(s.app_id USING ascii) COLLATE ascii_bin
				SET r.app_id = m.app_id
				WHERE r.app_id = 0
				AND s.minute >= ' . $part_low . '
				AND s.minute < ' . $part_high . '
				AND r.end_time >= FROM_UNIXTIME(' . ($part_low - 60) . ')
				AND r.end_time < FROM_UNIXTIME(' . ($part_high + 120) . ')');

			if ($updated === false) {
				$complete = false;

				continue;
			}

			$rows = (int) flowview_db_affected_rows();

			if ($rows > 0) {
				$result['partitions'][$table] = true;
				$result['rows'] += $rows;
			}
		}

		$result['slices']++;

		if ($complete) {
			$result['complete'][] = $slice['table'];
		}

		$say(sprintf('NBAR backfill: %s, %d flow(s) given their application so far', $slice['table'], $result['rows']));
	}

	$result['partitions'] = array_keys($result['partitions']);
	$result['skipped']    = array_keys($result['skipped']);

	return $result;
}

/**
 * Whether a backfill range covers every record of a legacy table.  The single
 * table of #295 covers any time, so its records are looked at.
 *
 * @param array $slice table, start and end
 * @param int   $from  Inclusive start in Unix seconds
 * @param int   $to    Exclusive end in Unix seconds
 *
 * @return bool
 */
function flowview_nbar_legacy_covered(array $slice, int $from, int $to): bool {
	if ($slice['end'] !== PHP_INT_MAX) {
		return $slice['start'] >= $from && $slice['end'] <= $to;
	}

	$bounds = flowview_db_fetch_row('SELECT MIN(minute) AS first, MAX(minute) AS last FROM `' . $slice['table'] . '`');

	if (!is_array($bounds)) {
		return false;
	}

	return !isset($bounds['first']) || ((int) $bounds['first'] >= $from && (int) $bounds['last'] < $to);
}

/**
 * Drop legacy NBAR tables, and the map of their ids once none is left.
 *
 * @param array         $tables The legacy tables
 * @param callable|null $say    Progress reporter
 *
 * @return int|false The number dropped, or false when another process holds the legacy tables
 */
function flowview_nbar_drop_legacy(array $tables, ?callable $say = null): int|false {
	$say ??= static function (string $text): void {
		cacti_log($text, false, 'FLOWVIEW');
	};

	if (!flowview_lock_acquire(FLOWVIEW_NBAR_LEGACY_LOCK, FLOWVIEW_LOCK_ALTER_TTL)) {
		return false;
	}

	try {
		$dropped = 0;

		foreach ($tables as $table) {
			if (fv_nbar_legacy_bounds((string) $table) !== null && flowview_db_execute('DROP TABLE IF EXISTS `' . $table . '`') !== false) {
				$say("NBAR legacy: dropped $table");
				$dropped++;
			}
		}

		if (!cacti_sizeof(fv_nbar_legacy_tables())) {
			flowview_db_execute('DROP TABLE IF EXISTS plugin_flowview_app_migrate');
		}

		return $dropped;
	} finally {
		flowview_lock_release(FLOWVIEW_NBAR_LEGACY_LOCK);
	}
}

/**
 * Drop every table of the first NBAR reports, whether or not its records were
 * copied onto the raw flows yet: the slices, the single table of #295, the
 * names and the id map.  The NBAR summaries are kept, and their conversion
 * still finishes, without the names it had not moved into the dictionary yet.
 *
 * @param callable|null $say Progress reporter
 *
 * @return int|false The number of tables dropped, or false when another process holds the legacy tables
 */
function flowview_nbar_purge_legacy(?callable $say = null): int|false {
	$say ??= static function (string $text): void {
		cacti_log($text, false, 'FLOWVIEW');
	};

	if (!flowview_lock_acquire(FLOWVIEW_NBAR_LEGACY_LOCK, FLOWVIEW_LOCK_ALTER_TTL)) {
		return false;
	}

	try {
		// the legacy lock is held, so the drop can not be refused
		$dropped = (int) flowview_nbar_drop_legacy(array_column(fv_nbar_legacy_tables(), 'table'), $say);

		foreach (['plugin_flowview_nbar_names', 'plugin_flowview_app_migrate'] as $table) {
			if (flowview_db_table_exists($table, false) && flowview_db_execute("DROP TABLE IF EXISTS `$table`") !== false) {
				$say("NBAR legacy: dropped $table");
				$dropped++;
			}
		}

		return $dropped;
	} finally {
		flowview_lock_release(FLOWVIEW_NBAR_LEGACY_LOCK);
	}
}

/**
 * Materialize the Filters of partitions again after their applications
 * changed.  A cached shard is only checked against the times of its
 * partition, which do not change when app_id does, so the shards of those
 * partitions are dropped and every Filter is materialized for them anew.
 *
 * @param array $partitions The raw partitions that changed
 *
 * @return array The Filters that were queued for it
 */
function flowview_app_rematerialize(array $partitions): array {
	$partitions = array_values(array_filter($partitions, function ($table) {
		return flowview_partition_sort_key((string) $table) !== '';
	}));

	if (!cacti_sizeof($partitions)) {
		return [];
	}

	if (flowview_db_table_exists('parallel_database_query_shard_cache', false)) {
		flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
			WHERE map_table IN (' . implode(', ', array_fill(0, cacti_sizeof($partitions), '?')) . ')',
			$partitions);
	}

	if (read_config_option('flowview_parallel_threads') > 1 && read_config_option('path_php_binary') != '') {
		$cold = array_values(array_intersect($partitions, flowview_get_cold_partitions(flowview_get_partition_tables())));

		if (!cacti_sizeof($cold)) {
			return [];
		}

		// a run may already have cached these partitions before they changed, so they are done again after it, and what it cached is removed first
		return array_keys(array_intersect(flowview_materialize_request([], $cold, 'followup', 'nbar', null, true, $cold), ['queued', 'already_queued', 'followup']));
	}

	return [];
}

/**
 * Upgrade to application support in the raw flow partitions.
 *
 * @param callable|null $say Progress reporter
 *
 * @return bool
 */
function flowview_nbar_upgrade(?callable $say = null): bool {
	// the locks moved to Cacti's process registry, from a table of an early build of this change
	flowview_db_execute('DROP TABLE IF EXISTS plugin_flowview_locks');

	if (!flowview_db_create_nbar_tables()) {
		return false;
	}

	if (!flowview_app_schema_upgrade()) {
		return false;
	}

	// not a failure: the next partition is created with the column, and the flows until then have no application
	$live = flowview_get_live_partition();

	if ($live !== '' && !flowview_app_add_column($live)) {
		cacti_log("NBAR upgrade: unable to add app_id to the live partition $live now, its flows are stored without an application until the next partition", false, 'FLOWVIEW');
	}

	if (!flowview_lock_acquire(FLOWVIEW_NBAR_LEGACY_LOCK, FLOWVIEW_LOCK_ALTER_TTL)) {
		cacti_log('NBAR upgrade: another process is working on the legacy NBAR tables, the upgrade will try again', false, 'FLOWVIEW');

		return false;
	}

	try {
		return flowview_nbar_upgrade_legacy($say);
	} finally {
		flowview_lock_release(FLOWVIEW_NBAR_LEGACY_LOCK);
	}
}

/**
 * The conversion of the legacy NBAR history, under the legacy lock.
 *
 * @param callable|null $say Progress reporter
 *
 * @return bool
 */
function flowview_nbar_upgrade_legacy(?callable $say): bool {
	if (!flowview_nbar_legacy_migrate($say)) {
		return false;
	}

	// the hours not summarised yet are only in the legacy slices, so give the raw flows their applications first
	if (cacti_sizeof(fv_nbar_legacy_tables())) {
		$pending = flowview_db_fetch_row('SELECT MIN(hour) AS first, MAX(hour) AS last
			FROM plugin_flowview_nbar_hours
			WHERE revision > 0
			AND (built < 0 OR built <> revision)');

		if (is_array($pending) && isset($pending['first'])) {
			flowview_nbar_backfill((int) $pending['first'], (int) $pending['last'] + 3600, $say, true);
		}
	}

	flowview_nbar_keep_unbuildable_hours();

	return true;
}

/**
 * Keep the converted legacy summaries of the pending hours that can not be
 * rebuilt with their applications: those without a legacy slice to give
 * their raw flows applications, or whose partition has no app_id.  They are
 * marked built, so the maintenance does not rebuild them without applications.
 *
 * @return int The number of hours kept
 */
function flowview_nbar_keep_unbuildable_hours(): int {
	$pending = flowview_db_fetch_assoc('SELECT DISTINCT hour
		FROM plugin_flowview_nbar_hours
		WHERE revision > 0
		AND (built < 0 OR built <> revision OR connection_built < 0 OR connection_built <> revision)');

	if (!cacti_sizeof($pending)) {
		return 0;
	}

	$slices     = fv_nbar_legacy_tables();
	$partitions = [];

	foreach (flowview_get_partition_tables() as $table) {
		$start = flowview_table_name_to_time($table, 'start_time');
		$end   = flowview_table_name_to_time($table, 'end_time');

		if ($start !== false && $end !== false) {
			$partitions[] = [$table, (int) $start, (int) $end];
		}
	}

	$kept = 0;

	foreach (array_column($pending, 'hour') as $hour) {
		$hour      = (int) $hour;
		$buildable = false;

		foreach ($slices as $slice) {
			if ($slice['start'] < $hour + 3600 && $slice['end'] > $hour) {
				$buildable = true;

				break;
			}
		}

		if ($buildable) {
			$buildable = false;

			foreach ($partitions as [$table, $start, $end]) {
				if ($start <= $hour && $end > $hour) {
					$buildable = flowview_db_column_exists_now($table, 'app_id');

					break;
				}
			}
		}

		if ($buildable) {
			continue;
		}

		flowview_db_execute_prepared('UPDATE plugin_flowview_nbar_hours
			SET built = revision, connection_built = revision
			WHERE revision > 0
			AND hour = ?', [$hour]);

		$kept++;
	}

	return $kept;
}
