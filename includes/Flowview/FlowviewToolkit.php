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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

namespace Cacti\Plugin\Flowview;

/**
 * Stateless utility helpers for FlowView sampling, sFlow header parsing,
 * rollups, IPv6 binary encoding, threshold evaluation, enrichment caching,
 * process status resolution, and core capability/event-bus integration.
 */
final class FlowviewToolkit {
	/**
	 * Scales raw flow counters by the exporter's sampling interval (>= 1)
	 * while keeping bytes-per-packet invariant.
	 *
	 * @param int $bytes             Raw octet count.
	 * @param int $packets           Raw packet count.
	 * @param int $flows             Raw flow count.
	 * @param int $sampling_interval Sampling interval (1 = unsampled).
	 *
	 * @return array{bytes:int, packets:int, flows:int, sampling_interval:int}
	 */
	public static function scaleSampledCounts(int $bytes, int $packets, int $flows, int $sampling_interval): array {
		$rate = max(1, $sampling_interval);

		return [
			'bytes'             => max(0, $bytes) * $rate,
			'packets'           => max(0, $packets) * $rate,
			'flows'             => max(0, $flows) * $rate,
			'sampling_interval' => $rate,
		];
	}

	/**
	 * Parses an sFlow v5 datagram header into structured metadata, or returns
	 * null when the packet is truncated or not sFlow v5.
	 *
	 * @param string $packet Raw UDP payload.
	 *
	 * @return array{version:int, address_type:int, agent_address:string, sub_agent_id:int, sequence_number:int, uptime:int, num_samples:int}|null
	 */
	public static function parseSflowV5Header(string $packet): ?array {
		// Read only the version and address type before checking the family-specific length.
		if (strlen($packet) < 8) {
			return null;
		}

		$head = unpack('Nversion/Naddress_type', substr($packet, 0, 8));

		if (!is_array($head) || (int) $head['version'] !== 5) {
			return null;
		}

		$addr_type = (int) $head['address_type'];

		if ($addr_type === 1) {
			if (strlen($packet) < 28) {
				return null;
			}
			$agent = inet_ntop(substr($packet, 8, 4));
			$tail  = unpack('Nsub_agent_id/Nsequence_number/Nuptime/Nnum_samples', substr($packet, 12, 16));
		} elseif ($addr_type === 2) {
			if (strlen($packet) < 40) {
				return null;
			}
			$agent = inet_ntop(substr($packet, 8, 16));
			$tail  = unpack('Nsub_agent_id/Nsequence_number/Nuptime/Nnum_samples', substr($packet, 24, 16));
		} else {
			return null;
		}

		if ($agent === false || !is_array($tail)) {
			return null;
		}

		return [
			'version'         => 5,
			'address_type'    => $addr_type,
			'agent_address'   => $agent,
			'sub_agent_id'    => (int) $tail['sub_agent_id'],
			'sequence_number' => (int) $tail['sequence_number'],
			'uptime'          => (int) $tail['uptime'],
			'num_samples'     => (int) $tail['num_samples'],
		];
	}

	/**
	 * Aligns a Unix timestamp to the start of its rollup bucket.
	 *
	 * @param int $timestamp        Unix timestamp.
	 * @param int $interval_seconds Rollup bucket width in seconds (default 300).
	 *
	 * @return int Bucket start Unix timestamp.
	 */
	public static function rollupBucketKey(int $timestamp, int $interval_seconds = 300): int {
		$step = max(1, $interval_seconds);

		return (int) (floor($timestamp / $step) * $step);
	}

	/**
	 * Aggregates raw flow records into time-bucketed rollup rows.
	 *
	 * @param array<int, array<string, mixed>> $records          Raw flow records.
	 * @param int                              $interval_seconds Bucket width in seconds.
	 *
	 * @return array<string, array<string, mixed>> Keyed by composite bucket key.
	 */
	public static function aggregateRollup(array $records, int $interval_seconds = 300): array {
		$rollups = [];

		foreach ($records as $rec) {
			$bucket   = self::rollupBucketKey((int) ($rec['end_time'] ?? $rec['start_time'] ?? 0), $interval_seconds);
			$listener = (int) ($rec['listener_id'] ?? 0);
			$proto    = (int) ($rec['protocol'] ?? 0);
			$dport    = (int) ($rec['dst_port'] ?? 0);
			$src_pfx  = (string) ($rec['src_prefix'] ?? '');
			$dst_pfx  = (string) ($rec['dst_prefix'] ?? '');
			$key      = $bucket . '|' . $listener . '|' . $proto . '|' . $dport . '|' . $src_pfx . '|' . $dst_pfx;

			if (!isset($rollups[$key])) {
				$rollups[$key] = [
					'bucket'      => $bucket,
					'listener_id' => $listener,
					'protocol'    => $proto,
					'dst_port'    => $dport,
					'src_prefix'  => $src_pfx,
					'dst_prefix'  => $dst_pfx,
					'bytes'       => 0,
					'packets'     => 0,
					'flows'       => 0,
				];
			}

			$scaled = self::scaleSampledCounts(
				(int) ($rec['bytes'] ?? 0),
				(int) ($rec['packets'] ?? 0),
				(int) ($rec['flows'] ?? 1),
				(int) ($rec['sampling_interval'] ?? 1)
			);

			$rollups[$key]['bytes']   += $scaled['bytes'];
			$rollups[$key]['packets'] += $scaled['packets'];
			$rollups[$key]['flows']   += $scaled['flows'];
		}

		return $rollups;
	}

	/**
	 * Converts an IPv4 or IPv6 address into a 16-byte INET6 binary representation
	 * (IPv4 addresses are stored as IPv4-mapped IPv6 ::ffff:a.b.c.d).
	 *
	 * @param string $ip IPv4 or IPv6 address string.
	 *
	 * @return string|null 16-byte binary string, or null if invalid.
	 */
	public static function ipToInet6Bin(string $ip): ?string {
		$packed = @inet_pton(trim($ip));

		if ($packed === false) {
			return null;
		}

		if (strlen($packed) === 4) {
			return str_repeat("\x00", 10) . "\xff\xff" . $packed;
		}

		return strlen($packed) === 16 ? $packed : null;
	}

	/**
	 * Converts a 16-byte INET6 binary representation back to a readable IPv4 or IPv6 string.
	 *
	 * @param string $bin 16-byte (or 4-byte) binary address.
	 *
	 * @return string|null Normalized IP string, or null if invalid.
	 */
	public static function inet6BinToIp(string $bin): ?string {
		if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
			$ip = @inet_ntop(substr($bin, 12, 4));

			return $ip === false ? null : $ip;
		}

		$ip = @inet_ntop($bin);

		return $ip === false ? null : $ip;
	}

	/**
	 * Evaluates flow metrics against warning/alert threshold bounds.
	 *
	 * @param array<string, int|float> $metrics Measured rates/counts (e.g. bytes_per_sec, unique_dst).
	 * @param array<string, mixed>     $rule    Rule with 'metric', 'warn', 'alert'.
	 *
	 * @return array{state:string, metric:string, value:float}
	 */
	public static function evaluateThreshold(array $metrics, array $rule): array {
		$metric = (string) ($rule['metric'] ?? 'bytes_per_sec');
		$value  = (float) ($metrics[$metric] ?? 0.0);
		$alert  = isset($rule['alert']) ? (float) $rule['alert'] : null;
		$warn   = isset($rule['warn']) ? (float) $rule['warn'] : null;

		$state = 'ok';
		if ($alert !== null && $value >= $alert) {
			$state = 'alert';
		} elseif ($warn !== null && $value >= $warn) {
			$state = 'warn';
		}

		return [
			'state'  => $state,
			'metric' => $metric,
			'value'  => $value,
		];
	}

	/**
	 * Looks up IP/ASN/threat-intel enrichment through an in-memory TTL cache.
	 *
	 * @param string   $ip      IPv4 or IPv6 address.
	 * @param callable $fetcher Callback fn(string $ip): array invoked on cache miss.
	 * @param int      $ttl     Cache lifetime in seconds.
	 * @param int|null $now     Optional Unix timestamp for deterministic testing.
	 *
	 * @return array<string, mixed>
	 */
	public static function enrichmentCacheLookup(string $ip, callable $fetcher, int $ttl = 3600, ?int $now = null): array {
		static $cache = [];

		$ts  = $now ?? time();
		$key = trim($ip);

		if (isset($cache[$key]) && $ts >= $cache[$key]['stored_at'] && ($ts - $cache[$key]['stored_at']) < max(1, $ttl)) {
			return $cache[$key]['data'];
		}

		if (count($cache) >= 4096) {
			array_shift($cache);
		}

		$data        = $fetcher($key);
		$cache[$key] = [
			'stored_at' => $ts,
			'data'      => is_array($data) ? $data : [],
		];

		return $cache[$key]['data'];
	}

	/**
	 * Resolves a listener's running status from Cacti's process registry rows,
	 * avoiding shell_exec() probes when process telemetry is available.
	 *
	 * @param int                                     $listener_id Listener id.
	 * @param array<int|string, array<string, mixed>> $processes   Process rows keyed by taskname.
	 * @param int                                     $max_age     Stale heartbeat threshold in seconds.
	 *
	 * @return array{known:bool, running:bool, pid:int, age:int}
	 */
	public static function listenerProcessStatus(int $listener_id, array $processes, int $max_age = 180): array {
		$process = $processes['child_' . $listener_id] ?? null;

		if ($process !== null && isset($process['age'])) {
			$age = (int) $process['age'];

			return [
				'known'   => true,
				'running' => $age <= $max_age,
				'pid'     => (int) ($process['pid'] ?? 0),
				'age'     => $age,
			];
		}

		return ['known' => false, 'running' => false, 'pid' => 0, 'age' => 0];
	}

	/**
	 * Checks whether Cacti core advertises a plugin decoupling capability,
	 * falling back cleanly on Cacti 1.2.x releases without lib/plugin_api.php.
	 */
	public static function coreSupports(string $capability): bool {
		if (function_exists('cacti_supports')) {
			return cacti_supports($capability);
		}

		return false;
	}

	/**
	 * Emits a FlowView threshold event onto Cacti's inter-plugin event bus when
	 * core's event bus is available.
	 *
	 * @param array<string, mixed> $rule    Threshold rule.
	 * @param array<string, mixed> $metrics Measured flow metrics.
	 *
	 * @return array<int, mixed>
	 */
	public static function emitThresholdEvent(array $rule, array $metrics): array {
		$eval = self::evaluateThreshold($metrics, $rule);

		if ($eval['state'] !== 'ok' && function_exists('cacti_plugin_event_emit')) {
			return cacti_plugin_event_emit('flowview.threshold_exceeded', $eval);
		}

		return [];
	}
}
