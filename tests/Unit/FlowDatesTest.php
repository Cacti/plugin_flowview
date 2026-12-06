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
		$dates = flowview_flow_dates([160 => 5000000, 22 => 4000000], $GLOBALS['flow_dates_fields'], 1700000000, 3000000);
	} finally {
		restore_error_handler();
	}

	expect($warnings)->toBe([])
		->and($dates)->toBe(['2023-11-14 22:13:21.1000000', '2023-11-14 22:13:20.0', 3000000]);
});

it('uses the record uptime when the end uptime matches it', function () {
	expect(flowview_flow_dates([160 => 5000000, 22 => 3000000, 21 => 5000001], $GLOBALS['flow_dates_fields'], 1700000000, 1))
		->toBe(['2023-11-14 22:13:18.2000000', '2023-11-14 22:13:20.1', 5000000]);
});

it('does not treat a missing end uptime as matching a record uptime near zero', function () {
	expect(flowview_flow_dates([160 => 2, 22 => 4000000], $GLOBALS['flow_dates_fields'], 1700000000, 3000000))
		->toBe(['2023-11-14 22:13:21.1000000', '2023-11-14 22:13:20.0', 3000000]);
});

it('dates a record from its own times when there is no uptime', function () {
	expect(flowview_flow_dates([22 => 1699999990, 21 => 1699999995], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 22:13:15.0', '2023-11-14 22:13:20.000000', 0])
		->and(flowview_flow_dates([], $GLOBALS['flow_dates_fields'], 1700000000, 0))
		->toBe(['2023-11-14 22:13:20.0', '2023-11-14 22:13:20.000000', 0]);
});
