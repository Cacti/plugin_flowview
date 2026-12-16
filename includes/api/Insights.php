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

final class FlowInterfaceApi {
	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $selector
	 * @return array<string,mixed>
	 */
	public static function resolve(array $context, array $selector, int $dataSource = 0): array {
		$stream = flowview_api_stream($context, $selector);
		$index  = $selector['if_index'] ?? null;

		if ($dataSource > 0) {
			$indexes = db_fetch_assoc_prepared("SELECT DISTINCT sc.field_value AS idx FROM data_local AS dl
				INNER JOIN host_snmp_cache AS sc ON sc.host_id = dl.host_id AND sc.snmp_query_id = dl.snmp_query_id
				AND sc.snmp_index = dl.snmp_index AND sc.field_name = 'ifIndex'
				WHERE dl.id = ? AND dl.host_id = ?", [$dataSource, $selector['device_id']]);

			if (!$indexes) {
				throw new RuntimeException('NOT_FOUND');
			}

			if (count($indexes) !== 1 || ($index !== null && (int) $indexes[0]['idx'] !== $index)) {
				throw new RuntimeException('AMBIGUOUS_INTERFACE');
			}

			$index = (int) $indexes[0]['idx'];
		}

		if (!is_int($index) || $index < 1 || $dataSource < 0) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return $stream + ['device_id' => $selector['device_id'], 'if_index' => $index, 'data_source_id' => $dataSource ?: null];
	}
}

final class FlowConversationApi {
	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $query
	 * @return array<string,mixed>
	 */
	public static function group(array $context, array $query, int $cursor = 0): array {
		return FlowQueryApi::run($context, ['group_by' => 'conversation'] + $query, $cursor);
	}
}

final class FlowApplicationApi {
	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $selector
	 * @return array<string,mixed>
	 */
	public static function resolve(array $context, array $selector, int $id): array {
		flowview_api_stream($context, $selector);
		$row = flowview_api_statement('SELECT namespace, app_key, name FROM plugin_flowview_applications WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);

		return ['id' => $id, 'known' => (bool) $row, 'classification' => $row ?: null];
	}
}

final class FlowGeoApi {
	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $selector
	 * @return array<string,mixed>
	 */
	public static function lookup(array $context, array $selector, string $ip): array {
		flowview_api_stream($context, $selector);

		if (!filter_var($ip, FILTER_VALIDATE_IP)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return ['address' => $ip, 'network' => flowview_geo_lookup('asn', $ip), 'country' => flowview_geo_lookup('country', $ip)];
	}
}

final class FlowStorageApi {
	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $query
	 * @return array<string,mixed>
	 */
	public static function get(array $context, array $query): array {
		$plan = FlowQueryApi::plan($context, $query, true);
		$user = flowview_api_user($context);
		$jobs = flowview_api_statement('SELECT status, total_shards, finished_shards, cached_shards, created, time_to_live
			FROM parallel_database_query WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$user])->fetchAll(PDO::FETCH_ASSOC);

		foreach ($jobs as &$job) {
			$job['fresh'] = strtotime($job['created']) + (int) $job['time_to_live'] > time();
		}
		unset($job);

		$progress = flowview_api_statement('SELECT query_id, status, requested, started, finished FROM plugin_flowview_materialize_queue
			WHERE requested_by = ? ORDER BY requested DESC LIMIT 20', [$user])->fetchAll(PDO::FETCH_ASSOC);

		return ['partitions' => $plan['tables'], 'missing' => $plan['missing'], 'retention' => read_config_option('flowview_retention'),
			'materialization'   => $progress, 'cache' => $jobs];
	}
}

final class FlowBaselineApi {
	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $query
	 * @return array<string,mixed>
	 */
	public static function compare(array $context, array $query, int $windows = 3): array {
		if ($windows < 1 || $windows > 12 || isset($query['interval'])) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$values            = [];
		$query['group_by'] = 'total';
		$query['limit']    = 1;

		for ($i = 0; $i <= $windows; $i++) {
			$page = FlowQueryApi::run($context, $query);

			if (!$page['complete']) {
				return ['status' => 'insufficient_coverage', 'windows' => $i, 'mean_bytes' => null];
			}

			$values[]       = (float) ($page['rows'][0]['bytes'] ?? 0);
			$length         = $query['until'] - $query['since'];
			$query['until'] = $query['since'];
			$query['since'] -= $length;
		}

		$current = array_shift($values);
		$mean    = array_sum($values) / $windows;

		return ['status' => 'ok', 'windows' => $windows, 'mean_bytes' => $mean, 'bytes' => $current, 'delta_bytes' => $current - $mean];
	}
}
