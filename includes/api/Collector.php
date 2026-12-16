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

final class FlowCollectorApi {
	/**
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $selector
	 * @return array<string, mixed>
	 */
	public static function getHealth(array $context, array $selector): array {
		global $config;

		if (array_diff_key($selector, array_flip(['device_id', 'listener_id', 'exporter']))) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$poller   = (int) ($config['poller_id'] ?? 1);
		$stream   = flowview_api_stream($context, $selector);
		$listener = 'unknown';

		if (($context['poller_id'] ?? $poller) === $poller) {
			$child    = flowview_capture_collectors()[$stream['listener_id']] ?? null;
			$listener = !$child ? 'unregistered' : 'unknown';

			if ($child && function_exists('posix_kill')) {
				$state    = flowview_capture_process_state((int) $child['pid']);
				$listener = ['running' => 'running', 'gone' => 'stopped'][$state] ?? 'unknown';
			}
		}

		$last     = strtotime((string) $stream['last_packet']);
		$exporter = !$last ? 'unknown' : (time() - $last > 300 ? 'idle' : 'current');

		$counters = flowview_api_statement('SELECT pps, rps, packets, records, decode_errors, unknown_templates
			FROM plugin_flowview_device_streams WHERE host_id = ? AND device_id = ? AND ex_addr = ?',
			[$selector['device_id'], $stream['listener_id'], $stream['exporter']])->fetch(PDO::FETCH_ASSOC);

		return $stream + ['counters' => $counters ?: null, 'silence_seconds' => $last ? max(0, time() - $last) : null,
			'gap'                       => $last ? $exporter === 'idle' : null, 'poller_id' => $poller, 'listener' => $listener, 'activity' => $exporter, 'service' => self::service()];
	}

	/**
	 * Compare two observations explicitly so a status read never fires hooks.
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $selector
	 * @param  array<string,mixed> $previous
	 * @return array<string,mixed>
	 */
	public static function observe(array $context, array $selector, array $previous): array {
		$current = self::getHealth($context, $selector);

		if (($previous['listener_id'] ?? null) === $current['listener_id'] && ($previous['exporter'] ?? null) === $current['exporter']
			&& in_array($previous['activity'] ?? null, ['idle', 'current'], true) && $current['activity'] !== 'unknown'
			&& $current['activity'] !== $previous['activity']) {
			$events = $current['gap'] ? ['flowview_exporter_offline', 'flowview_collection_gap'] : ['flowview_exporter_online'];

			foreach ($events as $event) {
				flowview_api_event($event, $current['listener_id'], $context['user_id'], $current['exporter'] . ':' . $current['last_packet']);
			}
		}

		return $current;
	}

	/**
	 * Produce a completed interval for an optional metric consumer.
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $query
	 * @return array<string,mixed>
	 */
	public static function sample(array $context, array $query, string $metric): array {
		$units = ['traffic_volume'=>'bytes', 'conversations'=>'pairs', 'exporter_silence'=>'seconds', 'collection_gap'=>'boolean'];

		if (!isset($units[$metric]) || ($query['until'] ?? PHP_INT_MAX) > time() || isset($query['interval'])) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$query['group_by'] = $metric === 'conversations' ? 'conversation' : 'total';
		$query['limit']    = 100;
		$plan              = FlowQueryApi::plan($context, $query);
		$dimensions        = ['exporter' => $plan['exporter'], 'listener_id' => $plan['listener_id'],
			'if_index'                      => $query['if_index'], 'direction' => $query['direction']];
		$value = null;

		if (in_array($metric, ['exporter_silence', 'collection_gap'], true)) {
			$stream = flowview_api_stream($context, $query);
			$last   = strtotime((string) $stream['last_packet']);

			if ($last && $last <= $query['until']) {
				$value = $metric === 'collection_gap' ? (int) ($last < $query['since']) : $query['until'] - $last;
			}
		} elseif (!$plan['missing']) {
			$page = FlowQueryApi::run($context, $query);

			if ($page['complete'] && $page['cursor'] === null) {
				$value = $metric === 'conversations' ? count($page['rows']) : ($page['rows'][0]['bytes'] ?? 0);
			}
		}

		return ['provider'=> 'flowview', 'metric'=>$metric, 'device_id'=>$query['device_id'], 'dimensions'=>$dimensions,
			'units'          => $units[$metric], 'timestamp'=>$query['until'], 'interval'=>$query['until'] - $query['since'], 'value'=>$value,
			'sample_id'      => hash('sha256', serialize([$metric, $query['device_id'], $dimensions, $query['since'], $query['until']]))];
	}

	private static function service(): string {
		if (read_config_option('flowview_parallel_backend') !== 'service') {
			return 'disabled';
		}

		$url = flowview_query_service_endpoint();

		if ($url === '' || !function_exists('curl_init')) {
			return 'unknown';
		}

		$handle = curl_init($url . '/health');
		curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 1000,
			CURLOPT_FAILONERROR                               => true, CURLOPT_MAXFILESIZE => 4096]);
		$reply = curl_exec($handle);

		return is_string($reply) && (json_decode($reply, true)['status'] ?? '') === 'ok' ? 'healthy' : 'unavailable';
	}
}
