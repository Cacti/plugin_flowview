<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The start and end date the collector stores for a NetFlow v9 / IPFIX record.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
});

beforeEach(function () {
	date_default_timezone_set('UTC');

	$GLOBALS['flow_dates_fields'] = ['sysuptime' => 160, 'start_time' => 22, 'end_time' => 21];
});

it('dates a record without an end uptime from the header uptime, without a warning', function () {
	$warnings = [];
	set_error_handler(function ($errno, $message) use (&$warnings) {
		$warnings[] = $message;

		return true;
	});

	try {
		$dates = flowview_flow_dates([22 => 4000], $GLOBALS['flow_dates_fields'], 1700000000, 10000);
	} finally {
		restore_error_handler();
	}

	// a missing end is the export time, and the start is never after it
	expect($warnings)->toBe([])
		->and($dates)->toBe(['2023-11-14 22:13:14.000000', '2023-11-14 22:13:20.000000', 10000]);
});

it('dates a record from the header uptime in milliseconds', function () {
	expect(flowview_flow_dates([22 => 4000, 21 => 9000], $GLOBALS['flow_dates_fields'], 1700000000, 10000))
		->toBe(['2023-11-14 22:13:14.000000', '2023-11-14 22:13:19.000000', 10000]);
});

it('dates a record across a 32 bit uptime wrap in the past', function () {
	expect(flowview_flow_dates([22 => 4294967000, 21 => 500], $GLOBALS['flow_dates_fields'], 1700000000, 1000))
		->toBe(['2023-11-14 22:13:18.704000', '2023-11-14 22:13:19.500000', 1000]);
});

it('prefers the absolute times in the record', function (array $record, array $expected) {
	expect(flowview_flow_dates($record + [22 => 1, 21 => 2], $GLOBALS['flow_dates_fields'], 1700000000, 10000))
		->toBe([$expected[0], $expected[1], 10000]);
})->with([
	'milliseconds' => [[152 => 1699999990500, 153 => 1699999995250], ['2023-11-14 22:13:10.500000', '2023-11-14 22:13:15.250000']],
	'microseconds' => [[154 => pack('NN', 1699999990 + 2208988800, 2147483648), 155 => pack('NN', 1699999995 + 2208988800, 0)], ['2023-11-14 22:13:10.500000', '2023-11-14 22:13:15.000000']],
	'seconds'      => [[150 => 1699999990, 151 => 1699999995], ['2023-11-14 22:13:10.000000', '2023-11-14 22:13:15.000000']],
]);

it('dates a record from the exporter boot time in field 160', function () {
	expect(flowview_flow_dates([160 => 1699990000000, 22 => 1000, 21 => 3500], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 19:26:41.000000', '2023-11-14 19:26:43.500000', 1699990000000]);
});

it('does not take a small field 160 as a boot time', function () {
	expect(flowview_flow_dates([160 => 5000000, 22 => 4000, 21 => 9000], $GLOBALS['flow_dates_fields'], 1700000000, 10000))
		->toBe(['2023-11-14 22:13:14.000000', '2023-11-14 22:13:19.000000', 10000]);
});

it('starts a record at its end when the start is missing or later', function () {
	expect(flowview_flow_dates([21 => 9000], $GLOBALS['flow_dates_fields'], 1700000000, 10000))
		->toBe(['2023-11-14 22:13:19.000000', '2023-11-14 22:13:19.000000', 10000])
		->and(flowview_flow_dates([152 => 1699999995000, 153 => 1699999990000], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 22:13:10.000000', '2023-11-14 22:13:10.000000', 0]);
});

it('dates a record from its duration in milliseconds when there is no uptime', function () {
	expect(flowview_flow_dates([22 => 1000, 21 => 3000], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 22:13:18.000000', '2023-11-14 22:13:20.000000', 0])
		->and(flowview_flow_dates([], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 22:13:20.000000', '2023-11-14 22:13:20.000000', 0]);
});

it('splits a TCP stream into IPFIX messages on their length', function () {
	$first  = pack('nnNNN', 10, 20, 1, 2, 3) . 'abcd';
	$second = pack('nnNNN', 10, 16, 4, 5, 6);
	$buffer = $first . $second . substr($first, 0, 6);

	expect(flowview_tcp_split_messages($buffer))->toBe([$first, $second])
		->and($buffer)->toBe(substr($first, 0, 6));

	$garbage = pack('nn', 10, 3) . 'xxxx';

	expect(flowview_tcp_split_messages($garbage))->toBe([])
		->and($garbage)->toBe('');
});

it('resolves each end of a flow on its own', function () {
	// an absolute start keeps the end from the header uptime, and the other way round
	expect(flowview_flow_dates([152 => 1699999990000, 21 => 9000], $GLOBALS['flow_dates_fields'], 1700000000, 10000))
		->toBe(['2023-11-14 22:13:10.000000', '2023-11-14 22:13:19.000000', 10000])
		// without an uptime the known end and the duration give the other
		->and(flowview_flow_dates([152 => 1699999990000, 22 => 1000, 21 => 3000], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 22:13:10.000000', '2023-11-14 22:13:12.000000', 0])
		->and(flowview_flow_dates([153 => 1699999990000, 22 => 1000, 21 => 3000], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 22:13:08.000000', '2023-11-14 22:13:10.000000', 0]);
});

it('dates wrapped counters against the uptime at export when the record has the boot time', function () {
	// booted 2^32 + 5 seconds before export, so the counters have wrapped once
	$boot = 1700000000000 - (4294967296 + 5000);

	expect(flowview_flow_dates([160 => $boot, 22 => 1000, 21 => 4000], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 22:13:16.000000', '2023-11-14 22:13:19.000000', $boot]);
});

it('reads only well formed NTP timestamps, and rounds a date up to the next second', function () {
	expect(flowview_ntp_seconds(12))->toBeNull()
		->and(flowview_ntp_seconds(pack('NN', 0, 5)))->toBeNull()
		->and(flowview_template_unpack('dateTimeMicroseconds', 8))->toBe('')
		->and(flowview_flow_date(0.9999996))->toBe('1970-01-01 00:00:01.000000');
});

it('splits NetFlow v5 on its record count, and v9 once its header is in', function () {
	$v5     = pack('nn', 5, 2) . str_repeat("\0", 20 + 96);
	$buffer = $v5 . substr($v5, 0, 30);

	expect(flowview_tcp_split_messages($buffer))->toBe([$v5])
		->and(strlen($buffer))->toBe(30);

	$v9 = pack('nn', 9, 1) . str_repeat("\0", 10);

	expect(flowview_tcp_split_messages($v9))->toBe([])
		->and(strlen($v9))->toBe(14);

	$v9 .= str_repeat("\0", 30);

	expect(flowview_tcp_split_messages($v9))->toHaveCount(1)
		->and($v9)->toBe('');

	$bad = pack('nn', 5, 0) . 'xxxx';
	$odd = pack('nn', 7, 1) . 'xxxx';

	expect(flowview_tcp_split_messages($bad))->toBe([])
		->and($bad)->toBe('')
		->and(flowview_tcp_split_messages($odd))->toBe([])
		->and($odd)->toBe('');
});

// #328
it('dates a NetFlow v5 record from its uptimes in milliseconds', function () {
	// First is 60 s and Last 2 s before the header uptime, exported 5 ms past the second
	expect(flowview_v5_flow_dates(940000, 998000, 1000000, 1700000000.005))
		->toBe(['2023-11-14 22:12:20.005000', '2023-11-14 22:13:18.005000']);
});

it('dates a NetFlow v5 record across a 32 bit uptime wrap', function () {
	expect(flowview_v5_flow_dates(4294966796, 500, 1500, 1700000000))
		->toBe(['2023-11-14 22:13:18.000000', '2023-11-14 22:13:19.000000']);
});

it('never dates a NetFlow v5 start after its end', function () {
	expect(flowview_v5_flow_dates(999000, 998000, 1000000, 1700000000))
		->toBe(['2023-11-14 22:13:18.000000', '2023-11-14 22:13:18.000000']);
});

// #329
it('returns the exporter address without brackets or port', function ($peer, $expected) {
	expect(get_peer_address($peer))->toBe($expected);
})->with([
	['[2001:db8::1]:2055', '2001:db8::1'],
	['[2001:db8::1]', '2001:db8::1'],
	['2001:db8::1', '2001:db8::1'],
	['192.0.2.1:2055', '192.0.2.1'],
	['192.0.2.1', '192.0.2.1'],
	['exporter.example.net', 'exporter.example.net'],
]);