<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The capture service launches a collector per enabled listener at startup,
 * and its supervision pass relaunches enabled listeners whose collector is gone.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/capture.php');
});

beforeEach(function () {
	plugin_test_reset();

	$GLOBALS['__test_config']['path_php_binary'] = '/usr/bin/php';

	$GLOBALS['capture_test_devices'] = [
		['id' => 1, 'name' => 'Disabled WAN',   'enabled' => ''],
		['id' => 2, 'name' => 'Enabled LAN',    'enabled' => 'on'],
		['id' => 3, 'name' => 'Disabled WAN 2', 'enabled' => ''],
		['id' => 4, 'name' => 'Enabled LAN 2',  'enabled' => 'on'],
	];

	// Answer the listener query from these rows, honoring an enabled filter only when the SQL asks for one.
	plugin_test_queue_db_result('db_fetch_assoc', function () {
		$sql = end($GLOBALS['__test_db_calls'])['sql'];

		return array_values(array_filter($GLOBALS['capture_test_devices'], function ($device) use ($sql) {
			return !preg_match("/WHERE\s+enabled\s*=\s*'on'/i", $sql) || $device['enabled'] === 'on';
		}));
	});
});

/**
 * The listener ids exec_background() launched a collector for.
 */
function capture_test_launched(): array {
	return array_map(function ($exec) {
		preg_match('/--listener-id=(\d+)/', $exec[1], $match);

		return (int) $match[1];
	}, $GLOBALS['__test_exec']);
}

/**
 * Answer each enabled listener's process table lookup with its registered collector pid, or none.
 */
function capture_test_registered(array $pids): void {
	foreach ($GLOBALS['capture_test_devices'] as $ignored) {
		plugin_test_queue_db_result('db_fetch_cell_prepared', function () use ($pids) {
			$taskname = end($GLOBALS['__test_db_calls'])['params'][0];

			return $pids[(int) substr($taskname, strlen('child_'))] ?? 0;
		});
	}
}

it('starts only enabled listeners at service startup', function () {
	ob_start();
	$launched = flowview_capture_launch_listeners('/cacti', false);
	ob_end_clean();

	expect($launched)->toBe(2)
		->and(capture_test_launched())->toBe([2, 4])
		->and($GLOBALS['__test_exec'][0])->toBe(['/usr/bin/php', " -q '/cacti/plugins/flowview/flow_collector.php' --listener-id=2"]);
});

it('relaunches missing or crashed enabled listeners without starting disabled listeners', function ($pids, $expected) {
	capture_test_registered($pids);

	ob_start();
	flowview_capture_launch_listeners('/cacti', true);
	ob_end_clean();

	expect(capture_test_launched())->toBe($expected);
})->with([
	'one running, one never started' => [[2 => getmypid()], [4]],
	'one running, one crashed'       => [[2 => getmypid(), 4 => 999999999], [4]],
	'both running'                   => [[2 => getmypid(), 4 => getmypid()], []],
]);

it('launches nothing when every listener is disabled', function () {
	foreach ($GLOBALS['capture_test_devices'] as &$device) {
		$device['enabled'] = '';
	}
	unset($device);

	ob_start();
	$launched = flowview_capture_launch_listeners('/cacti', false);
	ob_end_clean();

	expect($launched)->toBe(0)
		->and($GLOBALS['__test_exec'])->toBe([]);
});
