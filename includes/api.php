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

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/capture.php';
require_once __DIR__ . '/api/Filters.php';
require_once __DIR__ . '/api/Query.php';
require_once __DIR__ . '/api/Insights.php';
require_once __DIR__ . '/api/Jobs.php';
require_once __DIR__ . '/api/Collector.php';

/** @return array<string, mixed> */
function flowview_api_capabilities(): array {
	return [
		'version'            => 1,
		'service_plan_bytes' => 65535,
		'operations'         => ['query.plan', 'aggregation.topTalkers', 'jobs.submit', 'jobs.status', 'jobs.results', 'jobs.cancel', 'collector.health',
			'query.run', 'aggregation.timeSeries', 'interface.resolve', 'filters.get', 'filters.validate', 'filters.observe',
			'conversations.group', 'applications.resolve', 'geo.lookup', 'storage.get', 'baseline.compare', 'metrics.sample'],
		'sync'       => ['partitions' => 3, 'seconds' => 3600, 'rows' => 100, 'timeout' => 5],
		'job'        => ['partitions' => 25, 'seconds' => 86400, 'rows' => 1000, 'timeout' => 60]
	];
}

/**
 * Validate the identity supplied by a trusted Cacti adapter. The source
 * describes the caller and never increases the user's permissions.
 *
 * @param array<string, mixed> $context
 */
function flowview_api_user(array $context): int {
	if (array_diff_key($context, ['user_id' => true, 'source' => true, 'poller_id' => true])
		|| !is_int($context['user_id'] ?? null) || $context['user_id'] < 1
		|| !in_array($context['source'] ?? null, ['web', 'cli', 'poller'], true)
		|| (($context['source'] === 'poller' || array_key_exists('poller_id', $context))
			&& (!is_int($context['poller_id'] ?? null) || $context['poller_id'] < 1))) {
		throw new InvalidArgumentException('INVALID_ARGUMENT');
	}

	// Cacti keeps a disabled account's realms, so is_realm_allowed() alone still accepts it.
	if (!db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id = ? AND enabled = 'on'", [$context['user_id']])) {
		throw new RuntimeException('FORBIDDEN');
	}

	return $context['user_id'];
}

/**
 * @internal
 * Use the configured FlowView connection, including for the optional queue.
 *
 * @param list<mixed> $params
 */
function flowview_api_statement(string $sql, array $params = [], ?float $deadline = null): PDOStatement {
	global $flowview_cnn;

	if (!$flowview_cnn instanceof PDO) {
		throw new RuntimeException('UNAVAILABLE');
	}

	try {
		if ($deadline !== null) {
			$ms = (int) (($deadline - microtime(true)) * 1000);

			if ($ms < 1) {
				throw new RuntimeException('TIMEOUT');
			}

			$sql = flowview_api_limit_sql($sql, $ms, (string) $flowview_cnn->getAttribute(PDO::ATTR_SERVER_VERSION));
		}

		$statement = $flowview_cnn->prepare($sql);

		if (!$statement || !$statement->execute($params)) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return $statement;
	} catch (PDOException $error) {
		throw new RuntimeException(in_array($error->errorInfo[1] ?? null, [1969, 3024], true) ? 'TIMEOUT' : 'UNAVAILABLE');
	}
}

/** Apply the deadline to this SELECT only, leaving the shared session unchanged. */
function flowview_api_limit_sql(string $sql, int $ms, string $server): string {
	if (stripos($server, 'MariaDB') !== false) {
		return 'SET STATEMENT max_statement_time=' . ($ms / 1000) . ' FOR ' . $sql;
	}

	return "SELECT /*+ MAX_EXECUTION_TIME($ms) */ " . substr($sql, 7);
}

/**
 * A stream's device_id is a listener, while host_id is a Cacti device.
 *
 * @param  array<string, mixed>                                            $context
 * @param  array<string, mixed>                                            $selector
 * @return array{listener_id: int, exporter: string, last_packet: ?string}
 */
function flowview_api_stream(array $context, array $selector, ?float $deadline = null): array {
	$user   = flowview_api_user($context);
	$device = $selector['device_id'] ?? 0;

	if (!is_int($device) || $device < 1 || (array_key_exists('listener_id', $selector)
		&& (!is_int($selector['listener_id']) || $selector['listener_id'] < 1))
		|| (array_key_exists('exporter', $selector) && (!is_string($selector['exporter']) || !filter_var($selector['exporter'], FILTER_VALIDATE_IP)))) {
		throw new InvalidArgumentException('INVALID_ARGUMENT');
	}

	$realm = (int) db_fetch_cell_prepared('SELECT id FROM plugin_realms WHERE plugin = ? AND file = ?', ['flowview', 'flowview.php']);

	if (!$realm || !(int) read_config_option('auth_method') || !is_realm_allowed($realm + 100, $user)) {
		throw new RuntimeException('FORBIDDEN');
	}

	if (!is_device_allowed($device, $user) || (isset($context['poller_id'])
		&& (int) db_fetch_cell_prepared('SELECT poller_id FROM host WHERE id = ?', [$device]) !== $context['poller_id'])) {
		throw new RuntimeException('NOT_FOUND');
	}

	$sql    = 'SELECT device_id, ex_addr, last_packet FROM plugin_flowview_device_streams WHERE host_id = ?';
	$params = [$device];

	foreach (['listener_id' => 'device_id', 'exporter' => 'ex_addr'] as $key => $column) {
		if (isset($selector[$key])) {
			$sql .= " AND $column = ?";
			$params[] = $selector[$key];
		}
	}

	$streams = flowview_api_statement($sql . ' LIMIT 2', $params, $deadline)->fetchAll(PDO::FETCH_ASSOC);

	if (!$streams || !filter_var($streams[0]['ex_addr'], FILTER_VALIDATE_IP) || (int) $streams[0]['device_id'] < 1) {
		throw new RuntimeException('NOT_FOUND');
	}

	if (count($streams) > 1) {
		throw new RuntimeException('AMBIGUOUS_INTERFACE');
	}

	return ['listener_id' => (int) $streams[0]['device_id'], 'exporter' => $streams[0]['ex_addr'], 'last_packet' => $streams[0]['last_packet']];
}

/** @internal */
function flowview_api_event(string $name, string|int $id, int $user, string $revision): void {
	api_plugin_hook_function($name, ['event_id' => hash('sha256', "$name:$id:$revision"), 'time' => time(),
		'id'                                       => $id, 'user_id' => $user]);
}
