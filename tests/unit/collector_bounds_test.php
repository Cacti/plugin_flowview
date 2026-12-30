<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The bounds the collector keeps to whatever an exporter sends: the records a
 * NetFlow v5 packet holds, the partition its time chooses, the peers a
 * Listener accepts and the size of the template cache.  Also the addresses
 * the FlowView Query Service is called at.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
	flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
});

it('accepts only versions with a collector decoder', function () {
	foreach ([5, 9, 10] as $version) {
		expect(flowview_export_version(pack('nn', $version, 7)))->toBe($version);
	}

	expect(flowview_export_version(pack('nn', 8, 7)))->toBeNull()
		->and(flowview_export_version("\x00"))->toBeNull();
});

it('calculates bytes per packet only when both counters are available', function () {
	expect(flowview_bytes_per_packet('101', '3'))->toBe(33.667)
		->and(flowview_bytes_per_packet(null, 2))->toBe(0.0)
		->and(flowview_bytes_per_packet(500, null))->toBe(0.0)
		->and(flowview_bytes_per_packet(500, 0))->toBe(0.0);
});

describe('the records of a NetFlow v5 packet', function () {
	it('reads the sampling interval without the mode that shares its field', function ($field, $interval) {
		$header = flowview_v5_header(pack('nnNNNNCCn', 5, 1, 1000, 1700000000, 5, 9, 1, 7, $field) . str_repeat("\0", 48));
		expect($header)->toMatchArray(['version' => 5, 'count' => 1, 'unix_secs' => 1700000000, 'engine_type' => 1, 'engine_id' => 7, 'sample_int' => $interval]);
	})->with(['no sampling' => [0, 0], 'no mode' => [100, 100], 'deterministic' => [0x4064, 100], 'random' => [0x8064, 100], 'largest' => [0xFFFF, 16383]]);

	it('reads no more than the header counts, a v5 export holds, or the packet carries', function ($length, $count, $records) {
		expect(flowview_v5_record_count($length, $count))->toBe($records);
	})->with([
		'a whole packet'                 => [24 + 3 * 48, 3, 3],
		'a header claiming 65535'        => [24 + 2 * 48, 65535, 2],
		'a part of a record'             => [24 + 47, 1, 0],
		'more than 30 records'           => [24 + 40 * 48, 40, 30],
		'a packet shorter than a header' => [10, 5, 0],
	]);
});

describe('the partition a flow is stored in', function () {
	it('takes the exporter time within the retention period and a day ahead, and the collector time outside it', function ($offset, $kept) {
		$now = 1800000000;

		expect(flowview_partition_time($now + $offset, $now, 30))->toBe($kept ? $now + $offset : $now);
	})->with([
		'an hour ago'             => [-3600, true],
		'29 days ago'             => [-29 * 86400, true],
		'31 days ago'             => [-31 * 86400, false],
		'1970'                    => [-1800000000, false],
		'12 hours ahead'          => [43200, true],
		'two days ahead'          => [2 * 86400, false],
	]);
});

describe('the peers a Listener accepts', function () {
	it('matches an address, a network or a list of them, and 0.0.0.0 as every peer', function ($peer, $range, $allowed) {
		expect(flowview_peer_allowed($peer, $range))->toBe($allowed);
	})->with([
		'every peer'                    => ['198.51.100.7', '0.0.0.0', true],
		'every peer, IPv6'              => ['2001:db8::1', '0.0.0.0', true],
		'an invalid peer, every peer'   => ['bogus', '0.0.0.0', false],
		'an invalid peer, by name'      => ['bogus', 'bogus', false],
		'an empty peer'                 => ['', '0.0.0.0', false],
		'an address'                    => ['198.51.100.7', '198.51.100.7', true],
		'another address'               => ['198.51.100.8', '198.51.100.7', false],
		'a network'                     => ['198.51.100.7', '198.51.100.0/24', true],
		'outside a network'             => ['198.51.101.7', '198.51.100.0/24', false],
		'a network in a list'           => ['10.1.2.3', '198.51.100.7, 10.0.0.0/8', true],
		'an IPv6 peer and a network'    => ['2001:db8::1', '198.51.100.0/24', false],
		'a peer that is not an address' => ['bogus', '0.0.0.1/0', false],
		'a network that is not one'     => ['198.51.100.7', '300.1.1.1/8', false],
		'a prefix past 32'              => ['198.51.100.7', '198.51.100.7/33', false],
		'an empty range'                => ['198.51.100.7', '', false],
	]);
});

describe('the packets and records the collector skips', function () {
	it('logs the first of a source, and the rest in one line for each interval', function () {
		$seen = [];
		$log  = function (string $source, int $now, int $times = 1) use (&$seen): array {
			$lines = [];

			for ($i = 0; $i < $times; $i++) {
				array_push($lines, ...flowview_skipped_messages($seen, 'Skipped a packet from', $source, $now));
			}

			return $lines;
		};

		expect($log('192.0.2.1', 1000, 500))->toBe(['Skipped a packet from 192.0.2.1'])
			->and($log('192.0.2.2', 1100, 3))->toBe(['Skipped a packet from 192.0.2.2'])
			->and($log('192.0.2.3', 1200))->toBe(['Skipped a packet from 192.0.2.3'])
			->and($log('192.0.2.1', 1000 + FLOWVIEW_SKIPPED_INTERVAL))->toBe(['Skipped a packet from 192.0.2.1 (499), 192.0.2.2 (2), 501 more in the last 300 seconds'])
			// 192.0.2.3 sent nothing since, so it is new again, and 192.0.2.1 is not
			->and($log('192.0.2.3', 1310))->toBe(['Skipped a packet from 192.0.2.3'])
			->and($log('192.0.2.1', 1320))->toBe([])
			->and(array_keys($seen['sources']))->toBe(['192.0.2.1', '192.0.2.2', '192.0.2.3']);
	});

	it('keeps a fixed number of sources and logs a fixed number of lines, however many there are', function () {
		$seen  = [];
		$lines = [];

		for ($i = 0; $i < 5000; $i++) {
			array_push($lines, ...flowview_skipped_messages($seen, 'Skipped a packet from', long2ip(ip2long('198.51.0.0') + $i), 1000));
		}

		expect($lines)->toHaveCount(FLOWVIEW_SKIPPED_SOURCES)
			->and($seen['sources'])->toHaveCount(FLOWVIEW_SKIPPED_SOURCES)
			->and($seen['others'])->toBe(5000 - FLOWVIEW_SKIPPED_SOURCES)
			->and(flowview_skipped_messages($seen, 'Skipped a packet from', '192.0.2.1', 1400))->toBe([
				'Skipped a packet from other sources (4980), 4980 more in the last 400 seconds',
				'Skipped a packet from 192.0.2.1',
			]);
	});

	it('does not report an interval in which every packet was logged', function () {
		$seen = [];

		flowview_skipped_messages($seen, 'Skipped a packet from', '192.0.2.1', 1000);

		expect(flowview_skipped_messages($seen, 'Skipped a packet from', '192.0.2.2', 1400))->toBe(['Skipped a packet from 192.0.2.2']);
	});

	it('counts each kind of message on its own', function () {
		$GLOBALS['__test_cacti_log'] = [];

		foreach (['Skipped one kind from', 'Skipped one kind from', 'Skipped another kind from'] as $what) {
			flowview_log_skipped($what, '192.0.2.1');
		}

		expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('WARNING: Skipped one kind from 192.0.2.1')
			->toContain('WARNING: Skipped another kind from 192.0.2.1')
			->and($GLOBALS['__test_cacti_log'])->toHaveCount(2);
	});
});

describe('the template cache of the collector', function () {
	beforeEach(function () {
		// each template holds as many fields as its value has entries
		$this->templates = ['a/0' => [256 => [1, 2], 257 => [1]], 'b/0' => [256 => [1, 2, 3]], 'c/0' => [256 => [1]]];
		$this->tlengths  = ['a/0' => [256 => 4, 257 => 4], 'b/0' => [256 => 4], 'c/0' => [256 => 4]];
		$this->tmeta     = ['a/0' => [256 => [], 257 => []], 'b/0' => [256 => []], 'c/0' => [256 => []]];
		$this->tseen     = ['a/0' => 30, 'b/0' => 10, 'c/0' => 20];
		$this->tfields   = ['a/0' => 3, 'b/0' => 3, 'c/0' => 1];

		$this->room = function (string $tkey, int $tid, int $fields, int $per_key = 100, int $total = 100, int $field_total = 100): bool {
			return flowview_template_cache_room($this->templates, $this->tlengths, $this->tmeta, $this->tseen, $this->tfields, $tkey, $tid, $fields, $per_key, $total, $field_total);
		};
	});

	it('refuses another template for a domain at its limit, and replaces one it keeps', function () {
		expect(($this->room)('a/0', 258, 1, 2))->toBeFalse()
			->and(($this->room)('a/0', 257, 4, 2))->toBeTrue()
			->and($this->tfields['a/0'])->toBe(6)
			->and(($this->room)('b/0', 257, 1, 2))->toBeTrue()
			->and($this->tfields['b/0'])->toBe(4);
	});

	it('refuses a template when the cache is full of the templates of its own domain', function () {
		expect(($this->room)('a/0', 258, 1, 10, 3))->toBeTrue()
			->and(array_keys($this->templates))->toBe(['a/0']);

		$this->templates['a/0'][258] = [1];

		expect(($this->room)('a/0', 259, 1, 10, 3))->toBeFalse()
			->and(array_keys($this->templates['a/0']))->toBe([256, 257, 258]);
	});

	it('drops the templates of the domain seen longest ago once the cache is full', function () {
		expect(($this->room)('d/0', 256, 1, 2, 4))->toBeTrue()
			->and(array_keys($this->templates))->toBe(['a/0', 'c/0'])
			->and(array_keys($this->tlengths))->toBe(['a/0', 'c/0'])
			->and(array_keys($this->tmeta))->toBe(['a/0', 'c/0'])
			->and(array_keys($this->tseen))->toBe(['a/0', 'c/0'])
			->and($this->tfields)->toBe(['a/0' => 3, 'c/0' => 1, 'd/0' => 1]);
	});

	it('drops the domains seen longest ago until the fields of a large template fit', function () {
		expect(($this->room)('d/0', 256, 5, 100, 100, 8))->toBeTrue()
			->and(array_keys($this->templates))->toBe(['a/0'])
			->and($this->tfields)->toBe(['a/0' => 3, 'd/0' => 5]);
	});

	it('refuses a template with more fields than the whole cache keeps, or a larger replacement that does not fit', function () {
		expect(($this->room)('d/0', 256, 11, 100, 100, 10))->toBeFalse()
			->and(array_keys($this->templates))->toBe(['a/0', 'b/0', 'c/0']);

		unset($this->templates['b/0'], $this->templates['c/0'], $this->tfields['b/0'], $this->tfields['c/0']);

		expect(($this->room)('a/0', 256, 9, 100, 100, 9))->toBeFalse()
			->and($this->tfields)->toBe(['a/0' => 3]);
	});
});

describe('the address of the FlowView Query Service', function () {
	it('is an http or https URL with a host and no credentials, query or fragment', function ($url, $valid) {
		expect(flowview_query_service_valid_url($url))->toBe($valid);
	})->with([
		'http on loopback'  => ['http://127.0.0.1:8471', true],
		'https'             => ['https://flowview-query.example:8471/', true],
		'file'              => ['file:///etc/passwd', false],
		'gopher'            => ['gopher://127.0.0.1:8471', false],
		'no host'           => ['https:///run', false],
		'credentials'       => ['http://user@127.0.0.1:8471', false],
		'a query'           => ['http://127.0.0.1:8471/?x=1', false],
		'not a URL'         => ['127.0.0.1:8471', false],
	]);
});

describe('the address the FlowView Query Service writes to its port file', function () {
	it('is a host or bracketed IPv6 address and a port', function ($addr, $valid) {
		expect(flowview_query_service_valid_address($addr))->toBe($valid);
	})->with([
		'IPv4'            => ['127.0.0.1:8471', true],
		'IPv6'            => ['[::1]:8471', true],
		'a path'          => ['127.0.0.1:8471/run', false],
		'credentials'     => ['user@127.0.0.1:8471', false],
		'no port'         => ['127.0.0.1', false],
	]);
});

describe('the origin AS of a whois answer', function () {
	it('reads the first origin line, or nothing', function ($output, $origin) {
		expect(flowview_whois_parse_origin($output))->toBe($origin);
	})->with([
		'an answer'    => ["route: 192.0.2.0/24\norigin:     AS64500\norigin: AS64501\n", 'AS64500'],
		'no origin'    => ["route: 192.0.2.0/24\n", ''],
	]);

	it('does not run whois for a network that is not a CIDR', function () {
		expect(flowview_whois_origin('/bin/echo', 'whois.example', '-h 192.0.2.0/24'))->toBe('');
	});
});
