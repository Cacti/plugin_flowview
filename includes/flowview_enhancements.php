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

require_once __DIR__ . '/Flowview/FlowviewToolkit.php';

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
function flowview_scale_sampled_counts(int $bytes, int $packets, int $flows, int $sampling_interval): array {
	return Cacti\Plugin\Flowview\FlowviewToolkit::scaleSampledCounts($bytes, $packets, $flows, $sampling_interval);
}

/**
 * Parses an sFlow v5 datagram header into structured metadata, or returns
 * null when the packet is truncated or not sFlow v5.
 *
 * @param string $packet Raw UDP payload.
 *
 * @return array{version:int, address_type:int, agent_address:string, sub_agent_id:int, sequence_number:int, uptime:int, num_samples:int}|null
 */
function flowview_parse_sflow_v5_header(string $packet): ?array {
	return Cacti\Plugin\Flowview\FlowviewToolkit::parseSflowV5Header($packet);
}

/**
 * Aligns a Unix timestamp to the start of its rollup bucket.
 *
 * @param int $timestamp        Unix timestamp.
 * @param int $interval_seconds Rollup bucket width in seconds (default 300).
 *
 * @return int Bucket start Unix timestamp.
 */
function flowview_rollup_bucket_key(int $timestamp, int $interval_seconds = 300): int {
	return Cacti\Plugin\Flowview\FlowviewToolkit::rollupBucketKey($timestamp, $interval_seconds);
}

/**
 * Aggregates raw flow records into time-bucketed rollup rows.
 *
 * @param array<int, array<string, mixed>> $records          Raw flow records.
 * @param int                              $interval_seconds Bucket width in seconds.
 *
 * @return array<string, array<string, mixed>> Keyed by composite bucket key.
 */
function flowview_aggregate_flow_rollup(array $records, int $interval_seconds = 300): array {
	return Cacti\Plugin\Flowview\FlowviewToolkit::aggregateRollup($records, $interval_seconds);
}

/**
 * Converts an IPv4 or IPv6 address into a 16-byte INET6 binary representation
 * (IPv4 addresses are stored as IPv4-mapped IPv6 ::ffff:a.b.c.d).
 *
 * @param string $ip IPv4 or IPv6 address string.
 *
 * @return string|null 16-byte binary string, or null if invalid.
 */
function flowview_ip_to_inet6_bin(string $ip): ?string {
	return Cacti\Plugin\Flowview\FlowviewToolkit::ipToInet6Bin($ip);
}

/**
 * Converts a 16-byte INET6 binary representation back to a readable IPv4 or IPv6 string.
 *
 * @param string $bin 16-byte (or 4-byte) binary address.
 *
 * @return string|null Normalized IP string, or null if invalid.
 */
function flowview_inet6_bin_to_ip(string $bin): ?string {
	return Cacti\Plugin\Flowview\FlowviewToolkit::inet6BinToIp($bin);
}

/**
 * Evaluates flow metrics against warning/alert threshold bounds.
 *
 * @param array<string, int|float> $metrics Measured rates/counts (e.g. bytes_per_sec, unique_dst).
 * @param array<string, mixed>     $rule    Rule with 'metric', 'warn', 'alert'.
 *
 * @return array{state:string, metric:string, value:float}
 */
function flowview_evaluate_filter_threshold(array $metrics, array $rule): array {
	return Cacti\Plugin\Flowview\FlowviewToolkit::evaluateThreshold($metrics, $rule);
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
function flowview_enrichment_cache_lookup(string $ip, callable $fetcher, int $ttl = 3600, ?int $now = null): array {
	return Cacti\Plugin\Flowview\FlowviewToolkit::enrichmentCacheLookup($ip, $fetcher, $ttl, $now);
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
function flowview_listener_process_status(int $listener_id, array $processes, int $max_age = 180): array {
	return Cacti\Plugin\Flowview\FlowviewToolkit::listenerProcessStatus($listener_id, $processes, $max_age);
}

/**
 * Checks whether Cacti core advertises a plugin decoupling capability,
 * falling back cleanly on Cacti 1.2.x releases without lib/plugin_api.php.
 */
function flowview_core_supports(string $capability): bool {
	return Cacti\Plugin\Flowview\FlowviewToolkit::coreSupports($capability);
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
function flowview_emit_threshold_event(array $rule, array $metrics): array {
	return Cacti\Plugin\Flowview\FlowviewToolkit::emitThresholdEvent($rule, $metrics);
}
