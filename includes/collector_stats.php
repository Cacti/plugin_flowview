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
 * Per exporter counters of the collector (flow_collector.php), shown on the
 * Dashboard.  They are counted in memory, a packet or a set at a time, and
 * written to plugin_flowview_device_streams when the collector refreshes the
 * stream, so nothing is written per packet.
 */

/**
 * The columns the counters are kept in, with their definitions.
 *
 * @return array<string, string>
 */
function flowview_stream_stats_columns(): array {
	return [
		'packets'           => "bigint unsigned NOT NULL default '0'",
		'octets'            => "bigint unsigned NOT NULL default '0'",
		'records'           => "bigint unsigned NOT NULL default '0'",
		'decode_errors'     => "bigint unsigned NOT NULL default '0'",
		'unknown_templates' => "bigint unsigned NOT NULL default '0'",
		'last_packet'       => 'timestamp NULL default NULL',
		'pps'               => "float NOT NULL default '0'",
		'rps'               => "float NOT NULL default '0'",
	];
}

/**
 * Add the counter columns to plugin_flowview_device_streams, those it does
 * not have yet.  A table that does not exist yet is created with them.
 *
 * @return bool false when the columns could not be added
 */
function flowview_stream_stats_schema_upgrade(): bool {
	if (!flowview_db_table_exists('plugin_flowview_device_streams', false)) {
		return true;
	}

	$add = [];

	foreach (flowview_stream_stats_columns() as $column => $definition) {
		if (!flowview_db_column_exists_now('plugin_flowview_device_streams', $column)) {
			$add[] = 'ADD COLUMN ' . $column . ' ' . $definition;
		}
	}

	if (!cacti_sizeof($add)) {
		return true;
	}

	cacti_log('Adding the collector counter columns to the plugin_flowview_device_streams table.', true, 'FLOWVIEW');

	return flowview_db_execute('ALTER TABLE plugin_flowview_device_streams ' . implode(', ', $add)) !== false;
}

/**
 * A fresh set of counters for an exporter.
 *
 * @param int $now When counting starts
 *
 * @return array<mixed>
 */
function flowview_stream_stats_blank(int $now): array {
	return [
		'packets'           => 0,
		'octets'            => 0,
		'records'           => 0,
		'decode_errors'     => 0,
		'unknown_templates' => 0,
		'last_packet'       => 0,
		'since'             => $now,
	];
}

/**
 * Count an event of an exporter: a decoded record, a decode error or a data
 * set whose template is not known yet.
 *
 * @param string $ex_addr The exporter
 * @param string $counter records, decode_errors or unknown_templates
 * @param int    $amount  How many
 *
 * @return void
 */
function flowview_stream_stats_count(string $ex_addr, string $counter, int $amount = 1): void {
	global $flowview_stream_stats;

	if (!isset($flowview_stream_stats[$ex_addr])) {
		$flowview_stream_stats[$ex_addr] = flowview_stream_stats_blank(time());
	}

	$flowview_stream_stats[$ex_addr][$counter] += $amount;
}

/**
 * Count a packet received from an exporter.
 *
 * @param string   $ex_addr The exporter
 * @param int      $octets  The length of the packet
 * @param int|null $now     When it was received, now when null
 *
 * @return void
 */
function flowview_stream_stats_packet(string $ex_addr, int $octets, ?int $now = null): void {
	global $flowview_stream_stats;

	$now ??= time();

	flowview_stream_stats_count($ex_addr, 'packets');
	flowview_stream_stats_count($ex_addr, 'octets', $octets);

	$flowview_stream_stats[$ex_addr]['last_packet'] = $now;
}

/**
 * Whether plugin_flowview_device_streams has the counter columns yet, which
 * the upgrade adds.  The server is asked again every 5 minutes, so a
 * collector started before the upgrade starts writing once it has run.
 *
 * @param bool $reset Ask again now
 *
 * @return bool
 */
function flowview_stream_stats_enabled(bool $reset = false): bool {
	static $enabled = null;
	static $asked   = 0;

	if ($enabled === null || $reset || time() - $asked >= 300) {
		$asked   = time();
		$enabled = flowview_db_column_exists_now('plugin_flowview_device_streams', 'rps');
	}

	return $enabled;
}

/**
 * Write the counters of an exporter to its stream, adding them to the totals
 * and setting the rates to those since the last write, then start counting
 * again.  While the stream does not have the columns the counters are
 * dropped, and when the write fails they are kept for the next one.
 *
 * @param int      $listener_id The listener
 * @param string   $ex_addr     The exporter
 * @param int|null $now         Now, when null
 *
 * @return bool Whether the counters were written
 */
function flowview_stream_stats_flush(int $listener_id, string $ex_addr, ?int $now = null): bool {
	global $flowview_stream_stats;

	$now ??= time();

	if (!isset($flowview_stream_stats[$ex_addr])) {
		return false;
	}

	$stats = $flowview_stream_stats[$ex_addr];

	if (!flowview_stream_stats_enabled()) {
		$flowview_stream_stats[$ex_addr] = flowview_stream_stats_blank($now);

		return false;
	}

	$elapsed = $now - $stats['since'];
	$pps     = $elapsed > 0 ? round($stats['packets'] / $elapsed, 3) : 0;
	$rps     = $elapsed > 0 ? round($stats['records'] / $elapsed, 3) : 0;

	$written = flowview_db_execute_prepared('UPDATE plugin_flowview_device_streams
		SET packets = packets + ?,
		octets = octets + ?,
		records = records + ?,
		decode_errors = decode_errors + ?,
		unknown_templates = unknown_templates + ?,
		last_packet = IF(? > 0, FROM_UNIXTIME(?), last_packet),
		pps = ?,
		rps = ?
		WHERE device_id = ?
		AND ex_addr = ?',
		[
			$stats['packets'],
			$stats['octets'],
			$stats['records'],
			$stats['decode_errors'],
			$stats['unknown_templates'],
			$stats['last_packet'],
			$stats['last_packet'],
			$pps,
			$rps,
			$listener_id,
			$ex_addr
		]);

	if ($written === false) {
		return false;
	}

	$flowview_stream_stats[$ex_addr] = flowview_stream_stats_blank($now);

	return true;
}

/**
 * Forget what a listener knows of exporters it has not heard from: streams
 * idle for a day, unless a Cacti Device was chosen for them, and the sampling
 * and interface names of options records not resent for a week.
 *
 * @param int  $listener_id The listener
 * @param bool $reset       Ask again now whether streams can have a Cacti Device
 *
 * @return void
 */
function flowview_stream_prune(int $listener_id, bool $reset = false): void {
	static $mapped = null;
	static $asked  = 0;

	if ($mapped === null || $reset || time() - $asked >= 300) {
		$asked  = time();
		$mapped = flowview_db_column_exists_now('plugin_flowview_device_streams', 'host_id');
	}

	flowview_db_execute_prepared('DELETE FROM plugin_flowview_device_streams
		WHERE device_id = ?
		AND last_updated < FROM_UNIXTIME(UNIX_TIMESTAMP()-86400)' . ($mapped ? '
		AND host_id = 0' : ''),
		[$listener_id]);

	foreach (['plugin_flowview_exporter_sampling', 'plugin_flowview_exporter_interfaces'] as $table) {
		flowview_db_execute_prepared("DELETE FROM $table
			WHERE device_id = ?
			AND last_seen < FROM_UNIXTIME(UNIX_TIMESTAMP()-604800)",
			[$listener_id], false);
	}
}

/**
 * The tables that keep what a listener knows of each of its exporters.
 *
 * @return string[]
 */
function flowview_stream_tables(): array {
	return ['plugin_flowview_device_streams', 'plugin_flowview_device_templates', 'plugin_flowview_exporter_sampling', 'plugin_flowview_exporter_interfaces'];
}

/**
 * Forget an exporter of a listener, or every exporter of it: the stream, its
 * templates, sampling and interface names.  An exporter that is still sending
 * comes back at the next refresh of the listener.
 *
 * @param int         $listener_id The listener
 * @param string|null $ex_addr     The exporter, or null for all of them
 *
 * @return void
 */
function flowview_stream_forget(int $listener_id, ?string $ex_addr = null): void {
	foreach (flowview_stream_tables() as $table) {
		flowview_db_execute_prepared("DELETE FROM $table
			WHERE device_id = ?" . ($ex_addr !== null ? '
			AND ex_addr = ?' : ''),
			$ex_addr !== null ? [$listener_id, $ex_addr] : [$listener_id], false);
	}
}

/**
 * Forget an exporter of a listener only when its stream has not been
 * refreshed for a while.  The check is part of the delete of the stream, so
 * a refresh by the collector at the same time can not have an active stream
 * removed, and what else is known of it is forgotten only once its stream is.
 *
 * @param int    $listener_id The listener
 * @param string $ex_addr     The exporter
 * @param int    $idle        The seconds since the last refresh of a stale stream
 *
 * @return bool Whether the stream was stale and forgotten
 */
function flowview_stream_forget_stale(int $listener_id, string $ex_addr, int $idle): bool {
	flowview_db_execute_prepared('DELETE FROM plugin_flowview_device_streams
		WHERE device_id = ?
		AND ex_addr = ?
		AND last_updated < FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)',
		[$listener_id, $ex_addr, $idle]);

	if (flowview_db_affected_rows() < 1) {
		return false;
	}

	foreach (array_slice(flowview_stream_tables(), 1) as $table) {
		flowview_db_execute_prepared("DELETE FROM $table
			WHERE device_id = ?
			AND ex_addr = ?",
			[$listener_id, $ex_addr], false);
	}

	return true;
}

/**
 * Forget the exporters of listeners that were deleted, which no listener
 * prunes, so they would show as stale for ever.
 *
 * @return void
 */
function flowview_stream_prune_orphans(): void {
	if (!flowview_db_table_exists('plugin_flowview_devices', false)) {
		return;
	}

	foreach (flowview_stream_tables() as $table) {
		flowview_db_execute("DELETE FROM $table
			WHERE device_id NOT IN (SELECT id FROM plugin_flowview_devices)", false);
	}
}
