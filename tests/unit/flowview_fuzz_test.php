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
 * Deterministic fuzz tests for binary packet parsers, TCP framing, CIDR
 * matching, and listener input sanitizers.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flowview_security.php');
});

beforeEach(function () {
	plugin_test_reset();
});

describe('fuzz tests: binary parsers and untrusted inputs', function () {
	it('survives 200 fuzzed binary payloads across v5, v9, and IPFIX parsers without throwing', function () {
		$GLOBALS['allfields'] = [
			1 => ['name' => 'octetDeltaCount',   'pack' => 'unsigned64'],
			8 => ['name' => 'sourceIPv4Address', 'pack' => 'ipv4Address'],
		];

		$rng = new Random\Randomizer(new Random\Engine\Mt19937(9001));

		for ($i = 0; $i < 200; $i++) {
			$len     = $rng->getInt(0, 256);
			$payload = '';

			for ($j = 0; $j < $len; $j++) {
				$payload .= chr($rng->getInt(0, 255));
			}

			$ver = flowview_export_version($payload);
			expect($ver === null || is_int($ver))->toBeTrue();

			if (strlen($payload) >= 24) {
				$hdr = flowview_v5_header($payload);
				expect($hdr)->toBeArray()->toHaveKey('version');
			}

			$t9  = flowview_parse_template_set($payload, 0, strlen($payload), 9, ($i % 2) === 0);
			$t10 = flowview_parse_template_set($payload, 0, strlen($payload), 10, ($i % 2) === 1);
			expect($t9)->toBeArray()
				->and($t10)->toBeArray();

			$decoded = flowview_decode_data_set($payload, 0, strlen($payload), [
				flowview_template_field(8, 4, 0, 9),
				flowview_template_field(1, 4, 0, 9),
			], 8, 9);
			expect($decoded)->toBeArray();
		}
	});

	it('survives malformed TCP frame lengths and peer/port fuzz strings', function () {
		$fuzzBuffers = [
			'',
			"\x00",
			"\x00\x00",
			"\x00\x00\x00\x01",
			"\xff\xff" . str_repeat('A', 32),
			pack('n', 0) . pack('n', 4) . 'abcd',
		];

		foreach ($fuzzBuffers as $buf) {
			$copy = $buf;
			$msgs = flowview_tcp_split_messages($copy);
			expect($msgs)->toBeArray();
		}

		$fuzzStrings = ['', 'not-an-ip', "127.0.0.1\n;id", '2001:db8::/999', '0.0.0.0/-1', str_repeat('9', 200)];

		foreach ($fuzzStrings as $s) {
			$port = flowview_normalize_listener_port($s);
			expect(flowview_peer_allowed($s, $s))->toBeBool()
				->and($port === false || is_int($port))->toBeTrue();
		}
	});
});
