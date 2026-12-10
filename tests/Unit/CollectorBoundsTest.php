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

describe('the records of a NetFlow v5 packet', function () {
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

describe('the template cache of the collector', function () {
	beforeEach(function () {
		$this->templates = ['a/0' => [256 => [], 257 => []], 'b/0' => [256 => []], 'c/0' => [256 => []]];
		$this->tlengths  = ['a/0' => [256 => 4, 257 => 4], 'b/0' => [256 => 4], 'c/0' => [256 => 4]];
		$this->tmeta     = ['a/0' => [256 => [], 257 => []], 'b/0' => [256 => []], 'c/0' => [256 => []]];
		$this->tseen     = ['a/0' => 30, 'b/0' => 10, 'c/0' => 20];
	});

	it('refuses another template for a domain at its limit, and replaces one it keeps', function () {
		expect(flowview_template_cache_room($this->templates, $this->tlengths, $this->tmeta, $this->tseen, 'a/0', 258, 2, 100))->toBeFalse()
			->and(flowview_template_cache_room($this->templates, $this->tlengths, $this->tmeta, $this->tseen, 'a/0', 257, 2, 100))->toBeTrue()
			->and(flowview_template_cache_room($this->templates, $this->tlengths, $this->tmeta, $this->tseen, 'b/0', 257, 2, 100))->toBeTrue();
	});

	it('refuses a template when the cache is full of the templates of its own domain', function () {
		$templates = ['a/0' => [256 => [], 257 => []]];
		$tlengths  = ['a/0' => [256 => 4, 257 => 4]];
		$tmeta     = ['a/0' => [256 => [], 257 => []]];
		$tseen     = ['a/0' => 30];

		expect(flowview_template_cache_room($templates, $tlengths, $tmeta, $tseen, 'a/0', 258, 10, 2))->toBeFalse()
			->and(array_keys($templates['a/0']))->toBe([256, 257]);
	});

	it('drops the templates of the domain seen longest ago once the cache is full', function () {
		expect(flowview_template_cache_room($this->templates, $this->tlengths, $this->tmeta, $this->tseen, 'd/0', 256, 2, 4))->toBeTrue()
			->and(array_keys($this->templates))->toBe(['a/0', 'c/0'])
			->and(array_keys($this->tlengths))->toBe(['a/0', 'c/0'])
			->and(array_keys($this->tmeta))->toBe(['a/0', 'c/0'])
			->and(array_keys($this->tseen))->toBe(['a/0', 'c/0']);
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
