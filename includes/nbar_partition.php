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
 * The NBAR (application) reports read the raw flow partitions, plugin_flowview_raw_*, that every
 * other FlowView report reads.  The collector stores the application of each flow in their app_id
 * column, so there is one copy of every flow and one template engine: the application history is
 * whatever the raw partitions hold, and the hourly and daily NBAR summaries are materialised from
 * them and can be materialised again at any time while the partitions are retained.
 *
 * The reports see the raw partitions as one relation with the columns of fv_nbar_data_columns():
 * the minute is the end time of the flow, src/dst are the binary addresses and router is the
 * exporter.  Only flows with an application are part of it.
 *
 * Before this, the NBAR records were kept in their own UTC named time slices,
 * plugin_flowview_nbar_data_<year><day>[<hour>].  Those legacy slices are no longer written; the
 * upgrade converts their summaries and can copy their applications onto the raw flows
 * (flowview_applications.php --backfill-from-nbar), and they are dropped once they are older
 * than the NBAR retention.
 */

/**
 * The record columns of the relation, with the observation dates the summaries expect.
 *
 * @return string
 */
function fv_nbar_data_columns(): string {
	return 'listener_id,minute,app_id,src,dst,sport,dport,protocol,bytes,packets,flows,minute first_seen,minute last_seen,router';
}

/**
 * The raw flow partitions that exist, oldest first, with the time each covers.  Only partitions
 * with the app_id column can hold an application.  A flow is stored in the partition of the time
 * it was exported, which is after it ended, so each range starts an hour early.
 *
 * @throws RuntimeException When the database cannot list its tables, so a failure is never mistaken for "no partitions".
 *
 * @return list<array{table: string, start: int, end: int}>
 */
function fv_nbar_data_tables(): array {
	$rows = flowview_db_fetch_assoc("SELECT TABLE_NAME AS `table`
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME LIKE 'plugin\\_flowview\\_raw\\_%'
		AND COLUMN_NAME = 'app_id'");

	if (!is_array($rows)) {
		throw new RuntimeException('Cannot list the raw flow partitions');
	}

	$tables = [];

	foreach ($rows as $row) {
		$name  = (string) ($row['table'] ?? reset($row));
		$start = flowview_table_name_to_time($name, 'start_time');
		$end   = flowview_table_name_to_time($name, 'end_time');

		if ($start !== false && $end !== false) {
			$tables[] = ['table' => $name, 'start' => (int) $start - 3600, 'end' => (int) $end];
		}
	}

	usort($tables, static fn (array $a, array $b): int => [$a['start'], $a['table']] <=> [$b['start'], $b['table']]);

	return $tables;
}

/**
 * The partitions that can hold flows ending in a time range.
 *
 * @param int                                                   $from   Inclusive range start in Unix seconds.
 * @param int                                                   $to     Exclusive range end in Unix seconds.
 * @param list<array{table: string, start: int, end: int}>|null $tables Partitions from fv_nbar_data_tables(), or null to list them.
 *
 * @return list<string>
 */
function fv_nbar_data_slices(int $from, int $to, ?array $tables = null): array {
	$slices = [];

	foreach ($tables ?? fv_nbar_data_tables() as $slice) {
		if ($slice['start'] < $to && $slice['end'] > $from) {
			$slices[] = $slice['table'];
		}
	}

	return $slices;
}

/**
 * The flows with an application of one raw partition that end in a time range, under the
 * column names of the relation.  The end time bounds use the end_time index, so only the
 * flows of the range are read.
 *
 * @param string $table Raw partition.
 * @param int    $from  Inclusive range start in Unix seconds.
 * @param int    $to    Exclusive range end in Unix seconds.
 *
 * @return string
 */
function fv_nbar_data_raw(string $table, int $from, int $to): string {
	return '(SELECT listener_id, FLOOR(UNIX_TIMESTAMP(end_time) / 60) * 60 AS minute, app_id,
		src_addr AS src, dst_addr AS dst, src_port AS sport, dst_port AS dport, protocol,
		bytes, packets, flows, ex_addr AS router
		FROM `' . $table . '`
		WHERE app_id > 0
		AND end_time >= FROM_UNIXTIME(' . $from . ')
		AND end_time < FROM_UNIXTIME(' . $to . '))';
}

/**
 * One SELECT per partition that overlaps the range, each carrying the same filter so no
 * partition is read whole.
 *
 * @param string                                                $columns Select list.
 * @param string                                                $where   Trusted filter.
 * @param int                                                   $from    Inclusive range start in Unix seconds.
 * @param int                                                   $to      Exclusive range end in Unix seconds.
 * @param list<array{table: string, start: int, end: int}>|null $tables  Partitions from fv_nbar_data_tables(), or null to list them.
 *
 * @return list<string>
 */
function fv_nbar_data_parts(string $columns, string $where, int $from, int $to, ?array $tables = null): array {
	return array_map(
		static fn (string $table): string => "SELECT $columns FROM " . fv_nbar_data_raw($table, $from, $to) . " fv_nbar_raw WHERE $where",
		fv_nbar_data_slices($from, $to, $tables)
	);
}

/**
 * A relation over the partitions of a range.  An empty relation with the right columns is
 * returned when no partition has an application yet, so reports on a fresh installation still run.
 *
 * @param string                                                $columns Select list.
 * @param string                                                $where   Trusted filter.
 * @param int                                                   $from    Inclusive range start in Unix seconds.
 * @param int                                                   $to      Exclusive range end in Unix seconds.
 * @param list<array{table: string, start: int, end: int}>|null $tables  Partitions from fv_nbar_data_tables(), or null to list them.
 *
 * @return string
 */
function fv_nbar_data_source(string $columns, string $where, int $from, int $to, ?array $tables = null): string {
	$parts = fv_nbar_data_parts($columns, $where, $from, $to, $tables);

	if (!$parts) {
		$parts[] = "SELECT $columns FROM (SELECT CAST(0 AS UNSIGNED) listener_id,CAST(0 AS UNSIGNED) minute,CAST(0 AS UNSIGNED) app_id,CAST('' AS BINARY(16)) src,CAST('' AS BINARY(16)) dst,CAST(0 AS UNSIGNED) sport,CAST(0 AS UNSIGNED) dport,CAST(0 AS UNSIGNED) protocol,CAST(0 AS UNSIGNED) bytes,CAST(0 AS UNSIGNED) packets,CAST(0 AS UNSIGNED) flows,CAST('' AS CHAR(46)) router) fv_nbar_empty WHERE 1=0";
	}

	return '(' . implode(' UNION ALL ', $parts) . ')';
}

/**
 * The time range [start, end) of a legacy NBAR table, taken from its name.  The first
 * reports (#295) kept every record in one plugin_flowview_nbar_data table, which covers any time.
 *
 * @param string $table Slice table name.
 *
 * @return array{0: int, 1: int}|null null when the name is not a legacy table.
 */
function fv_nbar_legacy_bounds(string $table): ?array {
	if ($table === 'plugin_flowview_nbar_data') {
		return [0, PHP_INT_MAX];
	}

	if (!preg_match('/^plugin_flowview_nbar_data_([0-9]{4})([0-9]{3})([0-9]{2})?$/D', $table, $match)) {
		return null;
	}

	$hourly = isset($match[3]);

	if ((int) $match[2] > 365 || ($hourly && (int) $match[3] > 23)) {
		return null;
	}

	$start = (int) gmmktime($hourly ? (int) $match[3] : 0, 0, 0, 1, 1 + (int) $match[2], (int) $match[1]);

	return [$start, $start + ($hourly ? 3600 : 86400)];
}

/**
 * The legacy NBAR slices that still exist, oldest first.
 *
 * @return list<array{table: string, start: int, end: int}>
 */
function fv_nbar_legacy_tables(): array {
	$rows = flowview_db_fetch_assoc("SHOW TABLES LIKE 'plugin\\_flowview\\_nbar\\_data%'");

	if (!is_array($rows)) {
		return [];
	}

	$tables = [];

	foreach ($rows as $row) {
		$name   = (string) reset($row);
		$bounds = fv_nbar_legacy_bounds($name);

		if ($bounds !== null) {
			$tables[] = ['table' => $name, 'start' => $bounds[0], 'end' => $bounds[1]];
		}
	}

	usort($tables, static fn (array $a, array $b): int => [$a['start'], $a['table']] <=> [$b['start'], $b['table']]);

	return $tables;
}

/**
 * Drop the legacy NBAR slices that ended before the retention cutoff.  The raw flow partitions
 * are expired by FlowView's own retention, not here.
 *
 * @param int        $cutoff   Unix time before which records are no longer retained.
 * @param float|null $deadline Unix time with microseconds after which no further slice is dropped, or null for no limit.
 *
 * @return int The number of slices dropped.
 */
function fv_nbar_data_drop_expired(int $cutoff, ?float $deadline = null): int {
	$slices = fv_nbar_legacy_tables();

	// a backfill or the upgrade may be reading them, the next pass drops them then
	if (!cacti_sizeof($slices) || ($deadline !== null && microtime(true) >= $deadline) || !flowview_lock_acquire('flowview_nbar_legacy', FLOWVIEW_LOCK_ALTER_TTL)) {
		return 0;
	}

	try {
		$dropped = fv_nbar_data_drop_expired_locked($slices, $cutoff, $deadline);
	} finally {
		flowview_lock_release('flowview_nbar_legacy');
	}

	return $dropped;
}

/**
 * The expiry of the legacy slices, under the legacy lock.
 *
 * @param array      $slices   The legacy slices, oldest first.
 * @param int        $cutoff   Unix time before which records are no longer retained.
 * @param float|null $deadline Unix time with microseconds after which no further slice is dropped, or null for no limit.
 *
 * @return int The number of slices dropped.
 */
function fv_nbar_data_drop_expired_locked(array $slices, int $cutoff, ?float $deadline): int {
	$dropped = 0;

	// Oldest slices first, so an interrupted pass leaves only the newest expired slices for the next one.
	foreach ($slices as $slice) {
		if ($deadline !== null && microtime(true) >= $deadline) {
			break;
		}

		// the single table of the first reports is emptied in batches, then dropped
		if ($slice['end'] === PHP_INT_MAX) {
			flowview_db_execute('DELETE FROM `' . $slice['table'] . '` WHERE minute < ' . $cutoff . ' LIMIT 50000');

			if ((int) flowview_db_fetch_cell('SELECT COUNT(*) FROM `' . $slice['table'] . '`') === 0 && flowview_db_execute('DROP TABLE IF EXISTS `' . $slice['table'] . '`') !== false) {
				$dropped++;
			}

			continue;
		}

		if ($slice['end'] <= $cutoff && flowview_db_execute('DROP TABLE IF EXISTS `' . $slice['table'] . '`') !== false) {
			$dropped++;
		}
	}

	return $dropped;
}

/**
 * The oldest or newest retained flow with an application of a capture.
 *
 * The collector records every hour that received such a flow in plugin_flowview_nbar_hours, so
 * the edge hour is found there, and only that hour of the raw partitions is read for the minute.
 *
 * @param int  $listener Capture identifier.
 * @param bool $latest   True for the newest record instead of the oldest.
 *
 * @return array|false A row with the minute, an empty array when the capture has no records, or false when the database cannot be read.
 */
function fv_nbar_data_edge(int $listener, bool $latest = false): array|false {
	$row = flowview_db_fetch_row_prepared('SELECT ' . ($latest ? 'MAX' : 'MIN') . '(hour) AS hour
		FROM plugin_flowview_nbar_hours
		WHERE listener_id = ?
		AND revision > 0',
		[$listener]);

	if (!is_array($row)) {
		return false;
	}

	if (!isset($row['hour'])) {
		return [];
	}

	$hour = (int) $row['hour'];

	try {
		$parts = fv_nbar_data_parts('minute', 'listener_id=' . $listener, $hour, $hour + 3600);
	} catch (RuntimeException $e) {
		return false;
	}

	if (!$parts) {
		return ['minute' => $hour];
	}

	$edge = flowview_db_fetch_row('SELECT ' . ($latest ? 'MAX' : 'MIN') . '(minute) AS minute FROM (' . implode(' UNION ALL ', $parts) . ') edge');

	if (!is_array($edge)) {
		return false;
	}

	return ['minute' => isset($edge['minute']) ? (int) $edge['minute'] : $hour];
}
