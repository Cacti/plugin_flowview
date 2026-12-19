<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the background-upgrade launcher in setup.php:
 * flowview_launch_background_upgrade() and flowview_background_upgrade_running().
 *
 * The launcher must start cli/upgrade.php and raise the "upgrading in the
 * background" notice only once, rather than relaunching the CLI and repeating
 * the notice on every page load while the recorded version still lags the code
 * (issue #308). A run that crashed past its process-table timeout is treated as
 * not running so the launcher relaunches it.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	plugin_test_reset();

	$GLOBALS['__original_base_path'] = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path']  = '/var/www/cacti';

	$GLOBALS['__test_config']['path_php_binary'] = '/usr/bin/php';
	$GLOBALS['__test_tables']['processes']       = true;
});

afterEach(function () {
	$GLOBALS['config']['base_path'] = $GLOBALS['__original_base_path'];
});

it('launches the CLI and raises the notice once when no upgrade is running', function () {
	// No process registered.
	plugin_test_queue_db_result('db_fetch_row_prepared', array());

	flowview_launch_background_upgrade();

	expect($GLOBALS['__test_exec'])->toBe(array(
		array('/usr/bin/php', "-q '/var/www/cacti/plugins/flowview/cli/upgrade.php'"),
	));

	expect($GLOBALS['__test_messages'])->toHaveCount(1)
		->and($GLOBALS['__test_messages'][0][0])->toBe('flowview_upgrade');

	expect($GLOBALS['__test_config']['flowview_db_upgrade_notified'])->toBe('on');
});

it('does not relaunch or re-notify while a non-stale run is registered', function () {
	$GLOBALS['__test_config']['flowview_db_upgrade_notified'] = 'on';

	// A registered run that is well within its timeout, owned by a live PID
	// (this test process is guaranteed alive).
	plugin_test_queue_db_result('db_fetch_row_prepared', array(
		'pid'     => getmypid(),
		'started' => 1000,
		'now'     => 1050,
		'timeout' => 86400,
	));

	flowview_launch_background_upgrade();

	expect($GLOBALS['__test_exec'])->toBe(array())
		->and($GLOBALS['__test_messages'])->toBe(array());
});

it('relaunches when the registered run has outlived its timeout', function () {
	// started long enough ago that now - started exceeds timeout => stale.
	plugin_test_queue_db_result('db_fetch_row_prepared', array(
		'started' => 1000,
		'now'     => 1000 + 86400 + 60,
		'timeout' => 86400,
	));

	flowview_launch_background_upgrade();

	expect($GLOBALS['__test_exec'])->toHaveCount(1)
		->and($GLOBALS['__test_exec'][0][1])->toContain('cli/upgrade.php')
		->and($GLOBALS['__test_messages'])->toHaveCount(1);
});

it('force launches even when a non-stale run is registered', function () {
	// A live run is registered, but --force must still relaunch.
	plugin_test_queue_db_result('db_fetch_row_prepared', array(
		'started' => 1000,
		'now'     => 1050,
		'timeout' => 86400,
	));

	flowview_launch_background_upgrade(true);

	expect($GLOBALS['__test_exec'])->toHaveCount(1);
});

it('treats a missing processes table as not running', function () {
	$GLOBALS['__test_tables']['processes'] = false;

	expect(flowview_background_upgrade_running())->toBeFalse();
});

it('reports a non-stale registered run as running', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', array(
		'pid'     => getmypid(),
		'started' => 1000,
		'now'     => 1050,
		'timeout' => 86400,
	));

	expect(flowview_background_upgrade_running())->toBeTrue();
});

it('recovers a non-stale registration whose worker PID has exited', function () {
	if (!function_exists('posix_kill')) {
		$this->markTestSkipped('posix_kill is required to probe PID liveness');
	}

	// A registration well within its timeout but owned by a PID that is not
	// running must be treated as not running so the upgrade is relaunched
	// instead of being blocked for the rest of the 24-hour timeout.
	plugin_test_queue_db_result('db_fetch_row_prepared', array(
		'pid'     => 2147483646,
		'started' => 1000,
		'now'     => 1050,
		'timeout' => 86400,
	));

	expect(flowview_background_upgrade_running())->toBeFalse();
});

it('reserves a launch for five minutes instead of registering the web worker as a process', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', array());
	plugin_test_queue_db_result('db_fetch_row_prepared', array());

	flowview_launch_background_upgrade();
	flowview_launch_background_upgrade();

	// the second request finds the launch reserved, as the CLI has not registered yet
	expect($GLOBALS['__test_exec'])->toHaveCount(1)
		->and((int) $GLOBALS['__test_config']['flowview_upgrade_launched'])->toBeGreaterThanOrEqual(time() - 1)
		->and(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'register_process_start'))->toBe(array());
});

it('launches again once a reservation lapsed, as when the CLI never started', function () {
	$GLOBALS['__test_config']['flowview_upgrade_launched'] = (string) (time() - 301);
	plugin_test_queue_db_result('db_fetch_row_prepared', array());

	flowview_launch_background_upgrade();

	expect($GLOBALS['__test_exec'])->toHaveCount(1);
});

it('stops the upgrade on a failed write and preserves ordinary database return values', function () {
	require_once __DIR__ . '/../../includes/database.php';

	expect(fn () => flowview_db_check_write(false))->toThrow(RuntimeException::class, 'upgrade failed')
		->and(flowview_db_check_write(true))->toBeTrue()
		->and(flowview_db_check_write(0))->toBe(0);

	plugin_test_queue_db_result('db_execute', false);
	plugin_test_queue_db_result('db_execute_prepared', false);

	expect(flowview_db_execute('UPDATE fixture SET n = 1'))->toBeFalse()
		->and(flowview_db_execute_prepared('UPDATE fixture SET n = ?', [1]))->toBeFalse();
});

it('fills missing protocols before enforcing the constraint and registers only a finished upgrade', function () {
	$script = plugin_test_read_source('cli/upgrade.php');

	expect($script)->toContain("define('FLOWVIEW_SCHEMA_UPGRADE', true)", 'if (!is_array($raw_tables))')
		->toMatch('/try \{\s*flowview_upgrade\(.*?\} catch \(RuntimeException \$e\) \{.*?cacti_log\(.*?exit\(1\);.*?flowview_prune_files\(\);/s')
		->not->toContain('MODIFY COLUMN protocols varchar(32)')
		->toMatch('/SET protocols = "" WHERE protocols IS NULL.*MODIFY COLUMN protocols VARCHAR\(255\) NOT NULL.*if \(!flowview_dashboard_cache_create\(\)\).*api_plugin_upgrade_register\(.*UPDATE plugin_config SET.*Flowview Database Upgrade Complete/s');
});

it('allows an optional schema probe to fall back but interrupts a nested migration on a failed write', function () {
	// The upgrade runs in its own PHP process. Its mode must not leak into the other tests.
	$script = <<<'PHP'
		define('FLOWVIEW_SCHEMA_UPGRADE', true);
		require $argv[1];
		function db_execute() { return false; }
		function db_execute_prepared() { return false; }

		if (flowview_db_execute('optional DDL', false) !== false) {
			exit(1);
		}

		try {
			flowview_create_base_tables();
			exit(2);
		} catch (RuntimeException $e) {
		}

		try {
			flowview_db_execute_prepared('UPDATE fixture SET n = ?', [1]);
			exit(3);
		} catch (RuntimeException $e) {
		}
		PHP;

	$proc = proc_open([PHP_BINARY, '-r', $script, __DIR__ . '/../../includes/database.php'], [], $pipes);

	expect(proc_close($proc))->toBe(0);
});
