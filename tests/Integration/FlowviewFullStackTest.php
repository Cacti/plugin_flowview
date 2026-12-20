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
 * Full-stack integration test exercising FlowView's listener validation,
 * NetFlow v9 options + data packet decoding, and the FlowviewQuery permission guard.
 */

require_once dirname(__DIR__) . '/helpers/flowview_packet.php';

beforeEach(function () {
	flowview_test_packet_setup();
});

it('runs the end-to-end listener, template, options-learning, and query guard pipeline', function () {
	// 1. Listener normalization & peer allow-list check
	$port = flowview_normalize_listener_port('2055');
	expect($port)->toBe(2055)
		->and(flowview_peer_allowed('192.0.2.1', '192.0.2.0/24'))->toBeTrue();

	// 2. Options template + data decode learning sampling rate (1:100)
	$optFields = [
		flowview_template_field(34, 4, 0, 9),
		flowview_template_field(35, 1, 0, 9),
	];
	$optData = pack('NC', 100, 1);
	$optRows = flowview_decode_data_set($optData, 0, strlen($optData), $optFields, 5, 9);
	expect($optRows)->toHaveCount(1);

	$sampling = flowview_options_sampling($optRows[0]);
	expect($sampling)->toBe(['selector' => 0, 'interval' => 100, 'algorithm' => 1]);

	// 3. Data template + data record decode
	$parsed  = flowview_test_v9_template();
	$dataBuf = pack('CCCC', 192, 0, 2, 5) . pack('CCCC', 198, 51, 100, 9) . pack('NN', 5000, 10);
	$records = flowview_decode_data_set($dataBuf, 0, strlen($dataBuf), $parsed[0]['fields'], $parsed[0]['length'], 9);

	expect($records)->toHaveCount(1)
		->and($records[0][1])->toBe(5000)
		->and(flowview_bytes_per_packet($records[0][1], $records[0][2]))->toBe(500.0);

	// 4. FlowviewQuery permission check (denies when auth off / realm missing)
	$res = FlowviewQuery::topTalkers(1, 10, 2, 'ingress', 1700000000, 1700000300);
	expect($res->error)->toBe('access_denied');
});
