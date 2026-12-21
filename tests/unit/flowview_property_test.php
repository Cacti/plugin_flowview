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
 * Property-based tests using deterministic seeded generators to verify
 * mathematical, framing, CIDR, and boundary invariants across FlowView.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flowview_security.php');
});

describe('property tests: packet & CIDR invariants', function () {
	it('maintains record count bounds for all packet lengths and header counts', function () {
		$rng = new Random\Randomizer(new Random\Engine\Mt19937(20261219));

		for ($i = 0; $i < 100; $i++) {
			$len   = $rng->getInt(0, 4096);
			$count = $rng->getInt(0, 200);
			$recs  = flowview_v5_record_count($len, $count);

			expect($recs)->toBeGreaterThanOrEqual(0)
				->and($recs)->toBeLessThanOrEqual($count);

			if ($len >= 24) {
				expect(24 + ($recs * 48))->toBeLessThanOrEqual($len);
			} else {
				expect($recs)->toBe(0);
			}
		}
	});

	it('maintains non-negative finite bytes-per-packet across random inputs', function () {
		$rng = new Random\Randomizer(new Random\Engine\Mt19937(20261220));

		for ($i = 0; $i < 100; $i++) {
			$octets  = $rng->getInt(0, 10000000);
			$packets = $rng->getInt(0, 100000);
			$bpp     = flowview_bytes_per_packet($octets, $packets);

			expect($bpp)->toBeFloat()
				->and(is_finite($bpp))->toBeTrue()
				->and($bpp)->toBeGreaterThanOrEqual(0.0);

			if ($packets <= 0) {
				expect($bpp)->toBe(0.0);
			}
		}
	});

	it('satisfies IPv4 and IPv6 CIDR reflexivity and wildcard acceptance in flowview_peer_allowed', function () {
		$rng = new Random\Randomizer(new Random\Engine\Mt19937(20261221));

		for ($i = 0; $i < 60; $i++) {
			$ip4 = $rng->getInt(1, 223) . '.' . $rng->getInt(0, 255) . '.' . $rng->getInt(0, 255) . '.' . $rng->getInt(1, 254);

			expect(flowview_peer_allowed($ip4, '0.0.0.0'))->toBeTrue()
				->and(flowview_peer_allowed($ip4, $ip4))->toBeTrue()
				->and(flowview_peer_allowed($ip4, $ip4 . '/32'))->toBeTrue();

			$hex = sprintf('2001:db8:%x:%x::%x', $rng->getInt(0, 0xffff), $rng->getInt(0, 0xffff), $rng->getInt(1, 0xffff));
			expect(flowview_peer_allowed($hex, $hex))->toBeTrue();
		}
	});

	it('always normalizes listener ports into 1..65535 or false', function () {
		$rng = new Random\Randomizer(new Random\Engine\Mt19937(20261222));

		for ($i = 0; $i < 100; $i++) {
			$raw  = (string) $rng->getInt(-5000, 100000);
			$port = flowview_normalize_listener_port($raw);

			expect($port === false || (is_int($port) && $port >= 1 && $port <= 65535))->toBeTrue();
		}
	});

	it('preserves IPFIX framing invariants in flowview_tcp_split_messages', function () {
		$rng = new Random\Randomizer(new Random\Engine\Mt19937(20261223));

		for ($i = 0; $i < 50; $i++) {
			$payloads = [];
			$wire     = '';
			$n        = $rng->getInt(1, 4);

			for ($j = 0; $j < $n; $j++) {
				$bodyLen    = $rng->getInt(16, 64);
				$msg        = pack('nnNNN', 10, $bodyLen, 1700000000, $j, 0) . str_repeat(chr(65 + ($j % 26)), $bodyLen - 16);
				$payloads[] = $msg;
				$wire .= $msg;
			}

			// Split at an arbitrary offset to verify reassembly across chunks
			$cut    = $rng->getInt(0, strlen($wire));
			$buffer = substr($wire, 0, $cut);
			$first  = flowview_tcp_split_messages($buffer);
			$buffer .= substr($wire, $cut);
			$second = flowview_tcp_split_messages($buffer);

			expect(array_merge($first, $second))->toBe($payloads)
				->and($buffer)->toBe('');
		}
	});
});
