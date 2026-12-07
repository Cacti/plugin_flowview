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
		if (!flowview_db_column_exists('plugin_flowview_device_streams', $column, false)) {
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
 * the upgrade adds.  Asked once per process.
 *
 * @param bool $reset Ask again
 *
 * @return bool
 */
function flowview_stream_stats_enabled(bool $reset = false): bool {
	static $enabled = null;

	if ($enabled === null || $reset) {
		$enabled = (bool) flowview_db_column_exists('plugin_flowview_device_streams', 'rps', false);
	}

	return $enabled;
}

/**
 * Write the counters of an exporter to its stream, adding them to the totals
 * and setting the rates to those since the last write, then start counting
 * again.  Nothing is written while the stream does not have the columns.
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

	$flowview_stream_stats[$ex_addr] = flowview_stream_stats_blank($now);

	if (!flowview_stream_stats_enabled()) {
		return false;
	}

	$elapsed = $now - $stats['since'];
	$pps     = $elapsed > 0 ? round($stats['packets'] / $elapsed, 3) : 0;
	$rps     = $elapsed > 0 ? round($stats['records'] / $elapsed, 3) : 0;

	flowview_db_execute_prepared('UPDATE plugin_flowview_device_streams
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

	return true;
}
