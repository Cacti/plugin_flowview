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

final class FlowQueryApi {
	public const DIMENSIONS = ['source_ip' => 'src_addr', 'destination_ip' => 'dst_addr', 'source_port' => 'src_port',
		'destination_port'                    => 'dst_port', 'source_as' => 'src_as', 'destination_as' => 'dst_as', 'protocol' => 'protocol',
		'application'                         => 'app_id', 'source_interface' => 'src_if', 'destination_interface' => 'dst_if',
		'conversation'                        => 'src_addr', 'total' => '1'];

	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $query
	 * @return array<string,mixed>
	 */
	public static function run(array $context, array $query, int $cursor = 0): array {
		return FlowAggregationApi::topTalkers($context, $query, $cursor);
	}

	/**
	 * @internal
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $query
	 * @return array<string,mixed>
	 */
	public static function saved(array $context, array $query): array {
		if (!isset($query['filter_id'])) {
			return [];
		}

		$saved = FlowFilterApi::get($context, $query, $query['filter_id']);

		if (!$saved['enabled'] || ($query['revision'] ?? $saved['revision']) !== $saved['revision']) {
			throw new RuntimeException('STALE_FILTER');
		}

		return $saved;
	}

	/**
	 * Resolve access before inspecting the partition catalogue. The window
	 * bounds the number of candidate slots. Only existing tables cost reads.
	 *
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	public static function plan(array $context, array $query, bool $job = false): array {
		$fields = ['device_id', 'listener_id', 'exporter', 'if_index', 'direction', 'since', 'until', 'group_by', 'order_by', 'limit', 'engine_id', 'filters', 'filter_id', 'revision', 'interval', 'inclusive_end'];
		$budget = flowview_api_capabilities()[$job ? 'job' : 'sync'];

		if (array_diff_key($query, array_flip($fields)) || !is_int($query['if_index'] ?? null) || $query['if_index'] < 1
			|| !in_array($query['direction'] ?? '', ['ingress', 'egress'], true)
			|| !is_string($query['group_by'] ?? null) || !isset(self::DIMENSIONS[$query['group_by']])
			|| (array_key_exists('inclusive_end', $query) && !is_bool($query['inclusive_end']))
			|| (!empty($query['inclusive_end']) && (isset($query['interval']) || $query['group_by'] !== 'source_ip'))
			|| !is_array($query['filters'] ?? [])
			|| (array_key_exists('filter_id', $query) && (!is_int($query['filter_id']) || $query['filter_id'] < 1))
			|| (isset($query['interval']) && (!is_int($query['interval']) || $query['interval'] < 1 || $query['interval'] > 86400))
			|| ($query['order_by'] ?? '') !== 'bytes'
			|| !is_int($query['since'] ?? null) || !is_int($query['until'] ?? null)
			|| $query['since'] < 0 || $query['until'] > 253402300799 || $query['until'] <= $query['since']
			|| !is_int($query['limit'] ?? null) || $query['limit'] < 1
			|| (array_key_exists('engine_id', $query) && (!is_int($query['engine_id']) || $query['engine_id'] < 0))) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		if ($query['limit'] > $budget['rows'] || $query['until'] - $query['since'] > $budget['seconds']) {
			throw new RuntimeException('QUERY_TOO_LARGE');
		}

		$filters  = FlowFilterApi::validate($query['filters'] ?? []);
		$saved    = self::saved($context, $query);
		$deadline = microtime(true) + $budget['timeout'];
		$stream   = flowview_api_stream($context, $query, $deadline);
		$hourly   = (int) read_config_option('flowview_partition') !== 0;
		$hours    = [];
		$names    = [];

		// Include both cadences during a partition configuration change. Align
		// the next iteration to local time, including fractional UTC offsets.
		$end = $query['until'] + (int) ($query['inclusive_end'] ?? false);

		for ($time = $query['since']; $time < $end;) {
			$day  = date('Y', $time) . sprintf('%03d', date('z', $time));
			$hour = $day . date('H', $time);

			$hours[$hour]                          = $day;
			$names['plugin_flowview_raw_' . $day]  = true;
			$names['plugin_flowview_raw_' . $hour] = true;
			$time += 3600 - (int) date('i', $time) * 60 - (int) date('s', $time);
		}

		$marks   = implode(',', array_fill(0, count($names), '?'));
		$catalog = flowview_api_statement("SELECT TABLE_NAME FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($marks)", array_keys($names), $deadline)->fetchAll(PDO::FETCH_COLUMN);
		$tables  = array_intersect_key($names, array_flip($catalog));
		$missing = [];

		foreach ($hours as $hour => $day) {
			if (!isset($tables['plugin_flowview_raw_' . $day]) && !isset($tables['plugin_flowview_raw_' . $hour])) {
				$missing[$hourly ? $hour : $day] = true;
			}
		}

		if (count($tables) > $budget['partitions']) {
			throw new RuntimeException('QUERY_TOO_LARGE');
		}

		return ['filters'     => $filters, 'saved' => $saved, 'listener_id' => $stream['listener_id'], 'exporter' => $stream['exporter'],
			'tables'             => array_keys($tables), 'missing' => array_keys($missing)];
	}
}

final class FlowAggregationApi {
	use FlowTalkerQuery;

	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $query
	 * @return array<string,mixed>
	 */
	public static function timeSeries(array $context, array $query, int $interval, int $cursor = 0): array {
		return self::topTalkers($context, ['interval' => $interval] + $query, $cursor);
	}

	/**
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	public static function topTalkers(array $context, array $query, int $cursor = 0): array {
		return self::execute($context, $query, $cursor, false);
	}
}

trait FlowTalkerQuery {
	/**
	 * @internal The queue calls this with a pinned listener and exporter.
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	private static function execute(array $context, array $query, int $cursor, bool $job): array {
		$budget   = flowview_api_capabilities()[$job ? 'job' : 'sync'];
		$deadline = microtime(true) + $budget['timeout'];
		$plan     = FlowQueryApi::plan($context, $query, $job);

		if ($cursor < 0 || $cursor >= 10000) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$dimension    = $query['group_by'];
		$column       = FlowQueryApi::DIMENSIONS[$dimension];
		$interface    = $query['direction'] === 'ingress' ? 'src_if' : 'dst_if';
		$conversation = $dimension          === 'conversation';
		$period       = $query['interval'] ?? ($query['until'] - $query['since']);
		$since        = $query['since'];
		$bucket       = isset($query['interval']) ? "FLOOR((UNIX_TIMESTAMP(end_time) - $since) / $period)" : '0';
		$projection   = "$column AS item";

		if ($conversation) {
			$forward    = '(src_addr < dst_addr OR (src_addr = dst_addr AND src_port <= dst_port))';
			$projection = "CASE WHEN $forward THEN src_addr ELSE dst_addr END AS item,
				CASE WHEN $forward THEN dst_addr ELSE src_addr END AS peer,
				CASE WHEN $forward THEN src_port ELSE dst_port END AS port_a,
				CASE WHEN $forward THEN dst_port ELSE src_port END AS port_b, protocol AS transport,
				CASE WHEN $forward THEN bytes ELSE 0 END AS forward_bytes,
				CASE WHEN $forward THEN packets ELSE 0 END AS forward_packets";
		}

		$parts     = [];
		$params    = [];

		foreach ($plan['tables'] as $table) {
			$part = "SELECT $projection, $bucket AS slot, bytes, packets, flows, sampling_interval, engine_id
				FROM `$table` WHERE listener_id = ? AND ex_addr = ? AND $interface = ? AND ";
			array_push($params, $plan['listener_id'], $plan['exporter'], $query['if_index']);

			if (!empty($query['inclusive_end'])) {
				// Use the viewer's End Time filter for a single Source IP report.
				$part .= get_date_filter('', $params, $query['since'], $query['until'], 2);
			} else {
				$part .= 'end_time >= ? AND end_time < ?';
				array_push($params, date('Y-m-d H:i:s', $query['since']), date('Y-m-d H:i:s', $query['until']));
			}

			if (isset($query['engine_id'])) {
				$part .= ' AND engine_id = ?';
				$params[] = $query['engine_id'];
			}

			$part .= FlowFilterApi::predicates($plan['filters'], $params);
			$part .= FlowFilterApi::predicates($plan['saved']['filters'] ?? [], $params);

			if (($plan['saved']['template'] ?? -1) >= 0) {
				$part .= ' AND template_id = ?';
				$params[] = $plan['saved']['template'];
			}

			// A partition from before application support reads as application 0.
			$parts[] = flowview_app_safe_sql($part, $table);
		}

		$rows      = [];
		$next      = null;
		$limit     = min(10000 - $cursor, $query['limit']);
		$truncated = false;

		if ($parts) {
			// Rank after merging all partitions. A shard-local LIMIT can lose the busiest talker.
			$service   = read_config_option('flowview_parallel_backend') === 'service';
			$addresses = $conversation || in_array($dimension, ['source_ip', 'destination_ip'], true);
			// JSON cannot carry arbitrary packed addresses. Group and sort on the original binary columns.
			$identity = $conversation ? 'item, peer' : 'item';
			$keys     = $conversation ? 'item, peer, port_a, port_b, transport' : 'item';

			if ($service && $addresses) {
				$identity = $conversation ? 'HEX(item) AS packed_item, HEX(peer) AS packed_peer' : 'HEX(item) AS packed_item';
			}

			if ($conversation) {
				$identity .= ', port_a, port_b, transport, SUM(forward_bytes) AS forward_bytes, SUM(bytes - forward_bytes) AS reverse_bytes,
					SUM(forward_packets) AS forward_packets, SUM(packets - forward_packets) AS reverse_packets';
			}

			$sql = 'SELECT slot, ' . $identity . ', SUM(bytes) AS bytes, SUM(packets) AS packets, SUM(flows) AS flow_count,
				MIN(COALESCE(sampling_interval, 0)) AS lo, MAX(COALESCE(sampling_interval, 0)) AS hi,
				MIN(MIN(COALESCE(engine_id, -1))) OVER () AS first_engine, MAX(MAX(COALESCE(engine_id, -1))) OVER () AS last_engine
				FROM (' . implode(' UNION ALL ', $parts) . ') AS flows
				GROUP BY slot, ' . $keys . ' ORDER BY slot, bytes DESC, ' . $keys . ' LIMIT ' . ($limit + 1) . " OFFSET $cursor";
			$groups = $service
				? self::serviceRead($context['user_id'], $sql, $params, $deadline)
				: flowview_api_statement($sql, $params, $deadline)->fetchAll(PDO::FETCH_ASSOC);

			if (count($groups) > $limit) {
				array_pop($groups);
				$truncated = $cursor + $limit >= 10000;
				$next      = $truncated ? null : $cursor + $limit;
			}

			$numeric = ['slot', 'bytes', 'packets', 'flow_count', 'first_engine', 'last_engine', 'lo', 'hi'];

			if ($conversation) {
				array_push($numeric, 'port_a', 'port_b', 'transport', 'forward_bytes', 'reverse_bytes', 'forward_packets', 'reverse_packets');
			}

			foreach ($groups as $group) {
				foreach ($numeric as $field) {
					if (!is_numeric($group[$field] ?? null)) {
						throw new RuntimeException('UNAVAILABLE');
					}
				}

				if ($group['first_engine'] !== $group['last_engine']) {
					throw new RuntimeException('AMBIGUOUS_INTERFACE');
				}

				$interval = (int) $group['lo'];
				$mode     = $interval !== (int) $group['hi'] ? 'mixed' : ($interval > 0 ? 'known' : 'unknown');
				$start    = $since + (int) $group['slot'] * $period;
				$duration = min($query['until'] - $start, $period);

				if ($duration < 1 || $start < $since || (!$addresses && !is_numeric($group['item'] ?? null))) {
					throw new RuntimeException('UNAVAILABLE');
				}

				if ($addresses) {
					foreach ($conversation ? ['item', 'peer'] : ['item'] as $field) {
						if ($service) {
							$hex = $group['packed_' . $field] ?? null;

							if (!is_string($hex) || !in_array(strlen($hex), [8, 32], true) || !ctype_xdigit($hex)) {
								throw new RuntimeException('UNAVAILABLE');
							}

							$group[$field] = pack('H*', $hex);
						} elseif (!is_string($group[$field] ?? null) || !in_array(strlen($group[$field]), [4, 16], true)) {
							throw new RuntimeException('UNAVAILABLE');
						}
					}
				}

				$identity = match ($dimension) {
					'source_ip', 'destination_ip' => ['ip' => inet_ntop($group['item'])],
					'conversation'                => ['a' => inet_ntop($group['item']), 'b' => inet_ntop($group['peer']),
						'port_a'                             => (int) $group['port_a'], 'port_b' => (int) $group['port_b'], 'protocol' => (int) $group['transport'],
						'a_to_b'                             => (string) $group['forward_bytes'], 'b_to_a' => (string) $group['reverse_bytes'],
						'a_to_b_packets'                     => (string) $group['forward_packets'], 'b_to_a_packets' => (string) $group['reverse_packets']],
					default => [$dimension => (int) $group['item']]
				};
				$rows[] = $identity + ['bytes' => (string) $group['bytes'], 'packets' => (string) $group['packets'],
					'flows'                       => (string) $group['flow_count'], 'since' => $start, 'until' => $start + $duration,
					'bits_per_second'             => 8 * (float) $group['bytes'] / $duration,
					'packets_per_second'          => (float) $group['packets'] / $duration, 'flows_per_second' => (float) $group['flow_count'] / $duration,
					'sampling'                    => $mode, 'interval' => $mode === 'known' ? $interval : null];
			}
		}

		return ['rows' => $rows, 'cursor' => $next, 'truncated' => $truncated, 'since' => $query['since'], 'until' => $query['until'],
			'complete'    => !$plan['missing'], 'missing' => $plan['missing'], 'units' => 'stored bytes and packets'];
	}

	/**
	 * Store a short-lived private plan for the configured service. A failed
	 * dispatch may already have executed, so never retry it in PHP.
	 *
	 * @param  list<mixed>               $params
	 * @return list<array<string,mixed>>
	 */
	private static function serviceRead(int $user, string $sql, array $params, float $deadline): array {
		global $flowview_cnn;

		$plan = json_encode(['scoped_read' => true, 'sql_query' => $sql, 'sql_params' => $params], JSON_THROW_ON_ERROR);

		if (strlen($plan) > flowview_api_capabilities()['service_plan_bytes']) {
			throw new RuntimeException('QUERY_TOO_LARGE');
		}

		flowview_api_statement("INSERT INTO parallel_database_query
			(user_id, status, map_create, map_query, reduce_query, results, time_to_live)
			VALUES (?, 'running', '', '', ?, '', ?)", [$user, $plan, time() + 120]);
		$id = (int) $flowview_cnn->lastInsertId();

		try {
			$ms = (int) (($deadline - microtime(true)) * 1000);
			$ok = $ms > 0 && flowview_query_service_dispatch([$id], $ms, true);

			if ($ms < 1 || microtime(true) >= $deadline) {
				throw new RuntimeException('TIMEOUT');
			}

			$json = $ok ? flowview_api_statement("SELECT results FROM parallel_database_query
				WHERE id = ? AND user_id = ? AND status = 'complete'", [$id, $user], $deadline)->fetchColumn() : false;
			$rows = json_decode((string) $json, true);

			if (!is_array($rows) || !array_is_list($rows) || count($rows) > 1001) {
				throw new RuntimeException('UNAVAILABLE');
			}

			return $rows;
		} finally {
			flowview_api_statement('DELETE FROM parallel_database_query WHERE id = ? AND user_id = ?', [$id, $user]);
		}
	}
}
