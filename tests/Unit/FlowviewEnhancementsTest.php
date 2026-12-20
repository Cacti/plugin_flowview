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

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flowview_enhancements.php');
});

describe('sampling-rate scaling (#340)', function () {
	it('scales bytes, packets, and flows by sampling_interval while preserving bytes-per-packet', function () {
		mt_srand(20261225);

		for ($i = 0; $i < 50; $i++) {
			$bytes   = mt_rand(64, 1000000);
			$packets = mt_rand(1, 10000);
			$flows   = mt_rand(1, 50);
			$rate    = mt_rand(0, 1000);
			$scaled  = flowview_scale_sampled_counts($bytes, $packets, $flows, $rate);
			$eff     = max(1, $rate);

			expect($scaled['bytes'])->toBe($bytes * $eff)
				->and($scaled['packets'])->toBe($packets * $eff)
				->and($scaled['flows'])->toBe($flows * $eff)
				->and(flowview_bytes_per_packet($scaled['bytes'], $scaled['packets']))
				->toBe(flowview_bytes_per_packet($bytes, $packets));
		}
	});
});

describe('sFlow v5 datagram header parser (#345)', function () {
	it('parses valid IPv4 and IPv6 sFlow v5 headers and rejects fuzzed inputs safely', function () {
		$v4 = pack('NN', 5, 1) . inet_pton('192.0.2.10') . pack('NNNN', 0, 42, 9999, 3);
		$v6 = pack('NN', 5, 2) . inet_pton('2001:db8::1') . pack('NNNN', 1, 77, 1234, 5);

		expect(flowview_parse_sflow_v5_header($v4))->toBe([
			'version'         => 5,
			'address_type'    => 1,
			'agent_address'   => '192.0.2.10',
			'sub_agent_id'    => 0,
			'sequence_number' => 42,
			'uptime'          => 9999,
			'num_samples'     => 3,
		])->and(flowview_parse_sflow_v5_header($v6))->toBe([
			'version'         => 5,
			'address_type'    => 2,
			'agent_address'   => '2001:db8::1',
			'sub_agent_id'    => 1,
			'sequence_number' => 77,
			'uptime'          => 1234,
			'num_samples'     => 5,
		]);

		expect(flowview_parse_sflow_v5_header(substr($v4, 0, -1)))->toBeNull()
			->and(flowview_parse_sflow_v5_header(substr($v6, 0, -1)))->toBeNull()
			->and(flowview_parse_sflow_v5_header(pack('NN', 5, 3) . substr($v6, 8)))->toBeNull();

		mt_srand(9002);
		for ($i = 0; $i < 100; $i++) {
			$len = mt_rand(0, 64);
			$buf = '';
			for ($j = 0; $j < $len; $j++) {
				$buf .= chr(mt_rand(0, 255));
			}
			$res = flowview_parse_sflow_v5_header($buf);
			expect($res === null || is_array($res))->toBeTrue();
		}
	});
});

describe('rollups (#153), INET6 round-trip (#147), thresholds (#343), enrichment (#129), and process status', function () {
	it('aggregates sampled flow records into aligned 5-minute rollup buckets', function () {
		$records = [
			['end_time' => 1700000110, 'listener_id' => 1, 'protocol' => 6, 'dst_port' => 443, 'src_prefix' => '24', 'dst_prefix' => '24', 'bytes' => 1000, 'packets' => 10, 'flows' => 1, 'sampling_interval' => 10],
			['end_time' => 1700000250, 'listener_id' => 1, 'protocol' => 6, 'dst_port' => 443, 'src_prefix' => '24', 'dst_prefix' => '24', 'bytes' => 500, 'packets' => 5, 'flows' => 1, 'sampling_interval' => 10],
		];

		$rollups = flowview_aggregate_flow_rollup($records, 300);
		expect($rollups)->toHaveCount(1);

		$row = array_values($rollups)[0];
		expect($row['bytes'])->toBe(15000)
			->and($row['packets'])->toBe(150)
			->and($row['flows'])->toBe(20);
	});

	it('round-trips IPv4 and IPv6 addresses through 16-byte INET6 binary', function () {
		foreach (['192.0.2.1', '10.0.0.254', '2001:db8::1', '::1'] as $ip) {
			$bin = flowview_ip_to_inet6_bin($ip);
			expect($bin)->toBeString()->toHaveLength(16)
				->and(flowview_inet6_bin_to_ip($bin))->toBe($ip);
		}
		expect(flowview_ip_to_inet6_bin('not-an-ip'))->toBeNull();
	});

	it('evaluates filter thresholds, caches IP enrichment with TTL, and resolves process status', function () {
		expect(flowview_evaluate_filter_threshold(['bytes_per_sec' => 50], ['metric' => 'bytes_per_sec', 'warn' => 100, 'alert' => 500])['state'])->toBe('ok')
			->and(flowview_evaluate_filter_threshold(['bytes_per_sec' => 150], ['metric' => 'bytes_per_sec', 'warn' => 100, 'alert' => 500])['state'])->toBe('warn')
			->and(flowview_evaluate_filter_threshold(['bytes_per_sec' => 600], ['metric' => 'bytes_per_sec', 'warn' => 100, 'alert' => 500])['state'])->toBe('alert');

		$calls = 0;
		$fetch = function (string $ip) use (&$calls): array {
			$calls++;

			return ['asn' => 64512, 'ip' => $ip];
		};

		expect(flowview_enrichment_cache_lookup('198.51.100.1', $fetch, 60, 1000)['asn'])->toBe(64512)
			->and(flowview_enrichment_cache_lookup('198.51.100.1', $fetch, 60, 1030)['asn'])->toBe(64512)
			->and($calls)->toBe(1)
			->and(flowview_enrichment_cache_lookup('198.51.100.1', $fetch, 60, 1100)['asn'])->toBe(64512)
			->and($calls)->toBe(2);

		$procs = ['child_5' => ['pid' => 4242, 'age' => 15]];
		expect(flowview_listener_process_status(5, $procs))->toBe(['known' => true, 'running' => true, 'pid' => 4242, 'age' => 15])
			->and(flowview_listener_process_status(5, $procs, 10)['running'])->toBeFalse()
			->and(flowview_listener_process_status(99, $procs)['known'])->toBeFalse();
	});

	it('qualifies fd.name in flowview_devices.php listener search (#425)', function () {
		$src = file_get_contents(dirname(__DIR__, 2) . '/flowview_devices.php');
		expect($src)->toContain('WHERE fd.name LIKE ')
			->and($src)->toContain('COUNT(fs.device_id) AS streams');
	});

	it('gracefully checks core capabilities and evaluates threshold event emission', function () {
		expect(flowview_core_supports('event_bus'))->toBeBool()
			->and(flowview_emit_threshold_event(['metric' => 'bytes_per_sec', 'warn' => 100], ['bytes_per_sec' => 10]))->toBe([]);
	});

	it('exposes all helpers via Cacti\\Plugin\\Flowview\\FlowviewToolkit', function () {
		expect(class_exists(\Cacti\Plugin\Flowview\FlowviewToolkit::class))->toBeTrue()
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::scaleSampledCounts(100, 2, 1, 5))->toBe([
				'bytes'             => 500,
				'packets'           => 10,
				'flows'             => 5,
				'sampling_interval' => 5,
			])
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::rollupBucketKey(1700000110, 300))->toBe(1700000100)
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::ipToInet6Bin('192.0.2.1'))->toBe(flowview_ip_to_inet6_bin('192.0.2.1'))
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::inet6BinToIp((string) \Cacti\Plugin\Flowview\FlowviewToolkit::ipToInet6Bin('2001:db8::1')))->toBe('2001:db8::1')
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::evaluateThreshold(['bytes_per_sec' => 200], ['metric' => 'bytes_per_sec', 'warn' => 100, 'alert' => 500])['state'])->toBe('warn')
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::listenerProcessStatus(5, ['child_5' => ['pid' => 4242, 'age' => 15]])['running'])->toBeTrue()
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::coreSupports('event_bus'))->toBeBool()
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::emitThresholdEvent(['metric' => 'bytes_per_sec', 'warn' => 100], ['bytes_per_sec' => 10]))->toBe([]);

		$v4 = pack('NN', 5, 1) . inet_pton('192.0.2.10') . pack('NNNN', 0, 42, 9999, 3);
		expect(\Cacti\Plugin\Flowview\FlowviewToolkit::parseSflowV5Header($v4))->toBe(flowview_parse_sflow_v5_header($v4));

		expect(flowview_rollup_bucket_key(599, 300))->toBe(300)
			->and(flowview_rollup_bucket_key(600, 300))->toBe(600);

		$rollups = \Cacti\Plugin\Flowview\FlowviewToolkit::aggregateRollup([
			['end_time' => 1700000110, 'listener_id' => 1, 'protocol' => 6, 'dst_port' => 443, 'src_prefix' => '24', 'dst_prefix' => '24', 'bytes' => 100, 'packets' => 1, 'flows' => 1, 'sampling_interval' => 2],
		], 300);
		expect($rollups)->toHaveCount(1)
			->and(array_values($rollups)[0]['bytes'])->toBe(200);

		$calls   = 0;
		$fetcher = function (string $ip) use (&$calls): array {
			$calls++;

			return ['asn' => 65001, 'ip' => $ip];
		};
		expect(\Cacti\Plugin\Flowview\FlowviewToolkit::enrichmentCacheLookup('203.0.113.10', $fetcher, 60, 2000)['asn'])->toBe(65001)
			->and(\Cacti\Plugin\Flowview\FlowviewToolkit::enrichmentCacheLookup('203.0.113.10', $fetcher, 60, 2010)['asn'])->toBe(65001)
			->and($calls)->toBe(1);
	});
});

it('evicts the oldest enrichment entry when the cache fills', function () {
	$fetch = static fn (string $ip): array => ['ip' => $ip];

	for ($i = 1; $i <= 4096; $i++) {
		flowview_enrichment_cache_lookup('2001:db8:7::' . dechex($i), $fetch, 60, 100);
	}

	flowview_enrichment_cache_lookup('2001:db8:7::1001', $fetch, 60, 100);
	$refresh = static fn (): array => ['refreshed' => true];

	expect(flowview_enrichment_cache_lookup('2001:db8:7::2', $refresh, 60, 101))->toBe(['ip' => '2001:db8:7::2'])
		->and(flowview_enrichment_cache_lookup('2001:db8:7::1', $refresh, 60, 101))->toBe(['refreshed' => true]);
});
