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

/*
 * Golden-record characterization tests locking down the exact contracts of
 * FlowView's monolithic modules before extracting/splitting helpers:
 *   - NetFlow v5 / v9 / IPFIX parsing in includes/flow_templates.php
 *   - Listener security & port normalization in includes/flowview_security.php
 *   - FlowviewQuery validation & error codes in includes/FlowviewQuery.php
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flowview_security.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/FlowviewQuery.php');
});

beforeEach(function () {
	plugin_test_reset();

	$GLOBALS['allfields'] = [
		1   => ['name' => 'octetDeltaCount',        'pack' => 'unsigned64'],
		2   => ['name' => 'packetDeltaCount',       'pack' => 'unsigned64'],
		4   => ['name' => 'protocolIdentifier',     'pack' => 'unsigned8'],
		7   => ['name' => 'sourceTransportPort',    'pack' => 'unsigned16'],
		8   => ['name' => 'sourceIPv4Address',      'pack' => 'ipv4Address'],
		10  => ['name' => 'ingressInterface',       'pack' => 'unsigned32'],
		12  => ['name' => 'destinationIPv4Address', 'pack' => 'ipv4Address'],
		11  => ['name' => 'destinationTransportPort', 'pack' => 'unsigned16'],
	];
});

describe('golden records: NetFlow v5 & template unpacking', function () {
	it('matches the golden v5 header, record count, dates, and bytes-per-packet', function () {
		$packet = pack('nnNNNNCCn', 5, 2, 120000, 1700000120, 0, 42, 1, 2, 100)
			. str_repeat("\x00", 96);

		expect(flowview_export_version($packet))->toBe(5)
			->and(flowview_v5_header($packet))->toBe([
				'version'       => 5,
				'count'         => 2,
				'sysuptime'     => 120000,
				'unix_secs'     => 1700000120,
				'unix_nsecs'    => 0,
				'flow_sequence' => 42,
				'engine_type'   => 1,
				'engine_id'     => 2,
				'sample_int'    => 100,
			])
			->and(flowview_v5_record_count(strlen($packet), 2))->toBe(2)
			->and(flowview_v5_flow_dates(110000, 115000, 120000, 1700000120))->toBe([
				'2023-11-14 22:15:10.000000',
				'2023-11-14 22:15:15.000000',
			])
			->and(flowview_bytes_per_packet(1500, 3))->toBe(500.0);
	});

	it('matches the golden NetFlow v9 template and data set decode', function () {
		// Template ID 256 with 4 fields: srcIP(8,4), dstIP(12,4), octets(1,4), packets(2,4)
		$templateBody = pack('nn', 256, 4)
			. pack('nn', 8, 4)
			. pack('nn', 12, 4)
			. pack('nn', 1, 4)
			. pack('nn', 2, 4);
		$parsed = flowview_parse_template_set($templateBody, 0, strlen($templateBody), 9, false);

		expect($parsed)->toHaveCount(1)
			->and($parsed[0]['id'])->toBe(256)
			->and($parsed[0]['length'])->toBe(16)
			->and(array_column($parsed[0]['fields'], 'name'))->toBe([
				'sourceIPv4Address',
				'destinationIPv4Address',
				'octetDeltaCount',
				'packetDeltaCount',
			]);

		$dataBody = pack('CCCC', 192, 0, 2, 10)
			. pack('CCCC', 198, 51, 100, 20)
			. pack('N', 4096)
			. pack('N', 8);

		$rows = flowview_decode_data_set($dataBody, 0, strlen($dataBody), $parsed[0]['fields'], $parsed[0]['length'], 9);

		expect($rows)->toHaveCount(1)
			->and($rows[0])->toBe([
				8  => '192.0.2.10',
				12 => '198.51.100.20',
				1  => 4096,
				2  => 8,
			]);
	});
});

describe('golden records: listener security & FlowviewQuery contracts', function () {
	it('matches the golden listener port normalization and status command shape', function () {
		expect(flowview_normalize_listener_port('2055'))->toBe(2055)
			->and(flowview_normalize_listener_port('0'))->toBeFalse()
			->and(flowview_normalize_listener_port('99999'))->toBeFalse()
			->and(flowview_build_listener_status_command('linux', 2055))->toBeString()->toContain('2055')
			->and(flowview_build_listener_status_command('freebsd', 2055))->toBeString()->toContain('2055');
	});

	it('matches the golden FlowviewQuery validation errors before refactoring', function () {
		expect(FlowviewQuery::topTalkers(0, 1, 1, 'ingress', 100, 200)->error)->toBe('invalid_request')
			->and(FlowviewQuery::topTalkers(1, 1, 1, 'sideways', 100, 200)->error)->toBe('invalid_request')
			->and(FlowviewQuery::topTalkers(1, 1, 1, 'ingress', 200, 100)->error)->toBe('invalid_request')
			->and(FlowviewQuery::topTalkers(1, 1, 1, 'ingress', 100, 100 + FlowviewQuery::MAX_SECONDS + 1)->error)->toBe('query_too_large');
	});
});
