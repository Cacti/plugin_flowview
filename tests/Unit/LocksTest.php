<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The locks of includes/locks.php, on the process registry the unit bootstrap
 * keeps in $GLOBALS['__test_processes'].
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/locks.php');
});

beforeEach(function () {
	plugin_test_reset();
});

it('registers a lock as a flowview task, and unregisters only its own registration', function () {
	expect(flowview_lock_acquire('flowview_nbar_summary', 3600))->toBeTrue();
	expect($GLOBALS['__test_db_calls'][0])->toMatchArray(['fn' => 'register_process_start', 'sql' => 'flowview', 'params' => ['lock_nbar_summary', 0, 3600]]);
	expect(plugin_test_held_locks())->toBe(['lock_nbar_summary']);

	flowview_lock_release('flowview_nbar_summary');

	expect(end($GLOBALS['__test_db_calls']))->toMatchArray(['fn' => 'unregister_process', 'params' => ['lock_nbar_summary', 0, getmypid()]]);
	expect(plugin_test_held_locks())->toBe([]);
});

it('names a task within the 40 characters of the registry', function ($name, $task) {
	expect(flowview_lock_task($name))->toBe($task);
	expect(strlen(flowview_lock_task($name)))->toBeLessThanOrEqual(40);
})->with([
	'a worker'          => ['flowview_nbar_daily', 'lock_nbar_daily'],
	'an hourly table'   => ['flowview_alter_plugin_flowview_raw_202606512', 'lock_alter_plugin_flowview_raw_202606512'],
	'a live shard key'  => ['flowview_live_' . str_repeat('a', 32), 'lock_' . substr(hash('sha256', 'flowview_live_' . str_repeat('a', 32)), 0, 35)],
]);

it('lets the process that holds a lock take it again, until it releases it as often', function () {
	expect(flowview_lock_acquire('test', 60))->toBeTrue();
	expect(flowview_lock_acquire('test', 60))->toBeTrue();

	flowview_lock_release('test');
	expect(plugin_test_held_locks())->toBe(['lock_test']);

	flowview_lock_release('test');
	expect(plugin_test_held_locks())->toBe([]);

	// releasing a lock it does not hold does nothing
	flowview_lock_release('test');
	expect(plugin_test_lock_events())->toBe(['register lock_test', 'unregister lock_test']);
});

it('does not take a lock another process holds, waiting no longer than it was asked to', function () {
	plugin_test_hold_lock('test');

	$started = microtime(true);

	expect(flowview_lock_acquire('test', 60, 0.3))->toBeFalse();
	expect(microtime(true) - $started)->toBeGreaterThanOrEqual(0.3)->toBeLessThan(2.0);
	expect($GLOBALS['flowview_locks_held'])->toBe([]);
	expect(count(plugin_test_lock_events()))->toBeGreaterThan(1);
});

it('takes a lock once the holder lets it go while it waits', function () {
	plugin_test_queue_db_result('register_process_start', false);
	plugin_test_queue_db_result('register_process_start', true);

	expect(flowview_lock_acquire('test', 60, 5))->toBeTrue();
	expect(plugin_test_lock_events())->toBe(['register lock_test', 'register lock_test']);
});

it('gives back the locks of this process as it ends, but not those a parent process holds', function () {
	expect(flowview_lock_acquire('mine', 60))->toBeTrue();
	expect(flowview_lock_acquire('mine', 60))->toBeTrue();

	$GLOBALS['flowview_locks_held']['parent'] = ['task' => 'lock_parent', 'depth' => 1, 'pid' => getmypid() + 1];
	plugin_test_hold_lock('parent');

	flowview_lock_release_all();

	expect(plugin_test_held_locks())->toBe(['lock_parent']);
	expect(array_keys($GLOBALS['flowview_locks_held']))->toBe(['parent']);
});
