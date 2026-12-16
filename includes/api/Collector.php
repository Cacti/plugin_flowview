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

		return $stream + ['poller_id' => $poller, 'listener' => $listener, 'activity' => $exporter, 'service' => self::service()];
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
