<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The HA safe leases of includes/locks.php, against the lease table the unit
 * bootstrap keeps in $GLOBALS['__test_locks'].
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/locks.php');
});

beforeEach(function () {
	plugin_test_reset();
});

/**
 * The lock statements made so far, as their first word and the lock name.
 */
function flowview_test_lock_calls(): array {
	return array_map(function ($call) {
		$name = $call['params'][0] ?? '';

		return strtok(ltrim($call['sql']), ' ') . ' ' . $name;
	}, array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => str_contains($c['sql'], 'plugin_flowview_locks'))));
}

it('takes a free lock with one insert and gives it back with one delete', function () {
	expect(flowview_lock_acquire('test', 60))->toBeTrue();
	expect($GLOBALS['__test_locks']['test']['owner'])->toBe(gethostname() . ':' . getmypid());
	expect($GLOBALS['__test_locks']['test']['expires'])->toBeGreaterThanOrEqual(time() + 59);

	flowview_lock_release('test');

	expect($GLOBALS['__test_locks'])->toBe([]);
	expect(flowview_test_lock_calls())->toBe(['INSERT test', 'DELETE test']);
});

it('lets the process that holds a lock take it again, until it releases it as often', function () {
	expect(flowview_lock_acquire('test', 60))->toBeTrue();
	expect(flowview_lock_acquire('test', 60))->toBeTrue();

	flowview_lock_release('test');
	expect($GLOBALS['__test_locks'])->toHaveKey('test');

	flowview_lock_release('test');
	expect($GLOBALS['__test_locks'])->toBe([]);

	// releasing a lock it does not hold does nothing
	flowview_lock_release('test');
	expect(flowview_test_lock_calls())->toBe(['INSERT test', 'DELETE test']);
});

it('does not take the live lease of another host, waiting no longer than it was asked to', function () {
	plugin_test_hold_lock('test');

	$started = microtime(true);

	expect(flowview_lock_acquire('test', 60, 0.3))->toBeFalse();
	expect(microtime(true) - $started)->toBeGreaterThanOrEqual(0.3)->toBeLessThan(2.0);
	expect($GLOBALS['__test_locks']['test']['owner'])->toBe('another-host:1');
	expect($GLOBALS['flowview_locks_held'])->toBe([]);
});

it('takes over a lease that expired, as its holder is gone from every host', function () {
	plugin_test_hold_lock('test', -5);

	expect(flowview_lock_acquire('test', 60))->toBeTrue();
	expect($GLOBALS['__test_locks']['test']['owner'])->toBe(gethostname() . ':' . getmypid());
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Took over the expired FlowView lock test');
});

it('takes over at once the lease of a process of this host that has exited', function () {
	if (!function_exists('posix_kill') || !function_exists('posix_get_last_error')) {
		$this->markTestSkipped('The posix extension is not available.');
	}

	$GLOBALS['__test_locks']['test'] = ['token' => str_repeat('a', 32), 'owner' => gethostname() . ':4999999', 'expires' => time() + 600];

	expect(flowview_lock_acquire('test', 60))->toBeTrue();
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('from the exited process ' . gethostname() . ':4999999');
});

it('does not take over a lease that changed hands after it was read', function () {
	$GLOBALS['__test_locks']['test'] = ['token' => str_repeat('a', 32), 'owner' => 'another-host:1', 'expires' => time() + 600];
	$GLOBALS['__test_lock_read']     = ['token' => str_repeat('d', 32), 'owner' => gethostname() . ':4999999'];

	expect(flowview_lock_acquire('test', 60))->toBeFalse();
	expect($GLOBALS['__test_locks']['test']['token'])->toBe(str_repeat('a', 32));
})->skip(!function_exists('posix_kill') || !function_exists('posix_get_last_error'), 'The posix extension is not available.');

it('never takes the lease of a running process of this host, nor guesses about another host', function ($owner) {
	$GLOBALS['__test_locks']['test'] = ['token' => str_repeat('a', 32), 'owner' => $owner, 'expires' => time() + 600];

	expect(flowview_lock_acquire('test', 60))->toBeFalse();
	expect($GLOBALS['__test_locks']['test']['owner'])->toBe($owner);
})->with([
	'this process'        => fn () => gethostname() . ':' . getmypid(),
	'its parent'          => fn () => gethostname() . ':' . (function_exists('posix_getppid') ? posix_getppid() : 1),
	'an exited pid there' => fn () => 'another-host:4999999',
	'no pid'              => fn () => 'garbage',
]);

it('creates the lease table the first time it is missing', function () {
	$GLOBALS['__test_lock_table_missing'] = true;

	expect(flowview_lock_acquire('test', 60))->toBeTrue();
	expect(flowview_test_lock_calls())->toBe(['INSERT test', 'CREATE ', 'INSERT test']);
});

it('renews the lease it holds, and reports one it lost', function () {
	expect(flowview_lock_renew('test', 60))->toBeFalse();

	expect(flowview_lock_acquire('test', 10))->toBeTrue();
	expect(flowview_lock_renew('test', 600))->toBeTrue();
	expect($GLOBALS['__test_locks']['test']['expires'])->toBeGreaterThanOrEqual(time() + 599);

	// another process took it over after it expired
	$GLOBALS['__test_locks']['test']['token'] = str_repeat('b', 32);

	expect(flowview_lock_renew('test', 600))->toBeFalse();
});

it('gives back the locks of this process as it ends, but not those a parent process holds', function () {
	expect(flowview_lock_acquire('mine', 60))->toBeTrue();
	expect(flowview_lock_acquire('mine', 60))->toBeTrue();

	$GLOBALS['flowview_locks_held']['parent'] = ['token' => str_repeat('c', 32), 'depth' => 1, 'pid' => getmypid() + 1];
	$GLOBALS['__test_locks']['parent']        = ['token' => str_repeat('c', 32), 'owner' => 'x', 'expires' => time() + 60];

	flowview_lock_release_all();

	expect(array_keys($GLOBALS['__test_locks']))->toBe(['parent']);
	expect(array_keys($GLOBALS['flowview_locks_held']))->toBe(['parent']);
});

it('creates its table in InnoDB, which every node of a cluster replicates', function () {
	expect(flowview_lock_create_table())->toBeTrue();
	expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('CREATE TABLE IF NOT EXISTS `plugin_flowview_locks`', 'ENGINE=InnoDB', 'PRIMARY KEY (`name`)');
});
