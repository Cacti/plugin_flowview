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

namespace Cacti\Plugin\Flowview;

/**
 * Override optional core capabilities only while the adapter test runs.
 *
 * @param string $name Function to check.
 *
 * @return bool Whether the function is available.
 */
function function_exists(string $name): bool {
	if (isset($GLOBALS['flowview_test_event_bus']) && in_array($name, ['cacti_supports', 'cacti_plugin_event_emit'], true)) {
		return !empty($GLOBALS['flowview_test_event_bus']);
	}

	return \function_exists($name);
}

/**
 * Simulate a core with event bus support.
 *
 * @param string $name Requested capability.
 *
 * @return bool Whether the capability is supported.
 */
function cacti_supports(string $name): bool {
	if (!isset($GLOBALS['flowview_test_event_bus'])) {
		return \cacti_supports($name);
	}

	return $name === 'event_bus';
}

/**
 * Return the emitted event to the test.
 *
 * @param string $event Event name.
 * @param array  $payload Evaluated threshold.
 *
 * @return array Listener results.
 */
function cacti_plugin_event_emit(string $event, array $payload): array {
	if (!isset($GLOBALS['flowview_test_event_bus'])) {
		return \cacti_plugin_event_emit($event, $payload);
	}

	return [[$event, $payload]];
}

/**
 * Simulate a platform conversion failure for the datagram test.
 *
 * @param string $address Binary IP address.
 *
 * @return string|false Printable address or false on failure.
 */
function inet_ntop(string $address): string|false {
	return !empty($GLOBALS['flowview_test_no_conversion']) ? false : \inet_ntop($address);
}

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flowview_enhancements.php');
});

afterEach(function () {
	unset($GLOBALS['flowview_test_event_bus'], $GLOBALS['flowview_test_no_conversion']);
});

it('emits only exceeded thresholds when the core event bus is available', function () {
	$GLOBALS['flowview_test_event_bus'] = false;
	$rule = ['metric' => 'bytes_per_sec', 'warn' => 100];

	expect(flowview_core_supports('event_bus'))->toBeFalse()
		->and(flowview_emit_threshold_event($rule, ['bytes_per_sec' => 101]))->toBe([]);

	$GLOBALS['flowview_test_event_bus'] = true;

	expect(flowview_core_supports('event_bus'))->toBeTrue()
		->and(flowview_core_supports('unknown'))->toBeFalse()
		->and(flowview_emit_threshold_event($rule, ['bytes_per_sec' => 99]))->toBe([])
		->and(flowview_emit_threshold_event($rule, ['bytes_per_sec' => 100]))->toBe([
			['flowview.threshold_exceeded', ['state' => 'warn', 'metric' => 'bytes_per_sec', 'value' => 100.0]],
		]);
});

it('drops a datagram when the platform cannot convert the agent address', function () {
	$GLOBALS['flowview_test_no_conversion'] = true;
	$packet = pack('NN', 5, 1) . inet_pton('192.0.2.10') . pack('NNNN', 0, 42, 9999, 3);

	expect(flowview_parse_sflow_v5_header($packet))->toBeNull();
});
