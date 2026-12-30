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

it('relaunches only missing, crashed or replaced collectors of this poller', function () {
	[$process, $pid] = capture_test_collector();

	try {
		$GLOBALS['config']['poller_id'] = 17;
		capture_test_registered([2 => $pid, 4 => getmypid()]);

		ob_start();
		flowview_capture_launch_listeners('/cacti', true);
		ob_end_clean();

		$lookups = plugin_test_db_calls('db_fetch_cell_prepared', 'FROM processes');

		expect(capture_test_launched())->toBe([4])
			->and($lookups[0]['sql'])->toContain('AND taskid = ?')
			->and(array_column($lookups, 'params'))->toBe([['child_2', 17], ['child_4', 17]]);
	} finally {
		unset($GLOBALS['config']['poller_id']);
		proc_terminate($process, SIGKILL);
		proc_close($process);
	}
});

it('relaunches missing and crashed enabled listeners', function () {
	capture_test_registered([4 => 999999999]);

	ob_start();
	flowview_capture_launch_listeners('/cacti', true);
	ob_end_clean();

	expect(capture_test_launched())->toBe([2, 4]);
});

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

/**
 * Start a process that looks like a collector, or the service, as its command
 * line names what it runs, and return its handle and pid.
 */
function capture_test_collector(string $program = 'flow_collector.php', bool $reloadable = false): array {
	$code = $reloadable
		? 'pcntl_async_signals(true); pcntl_signal(SIGHUP, function () { print "reload\n"; }); print "ready\n"; for ($i = 0; $i < 300; $i++) { usleep(100000); }'
		: 'print "ready\n"; sleep(30);';

	$process = proc_open([PHP_BINARY, '-r', $code, '--', $program], [1 => ['pipe', 'w']], $pipes);
	$pid     = proc_get_status($process)['pid'];

	// A reloadable collector must handle SIGHUP before the service sends it.
	stream_set_timeout($pipes[1], 3);
	expect(fgets($pipes[1]))->toBe("ready\n");

	return [$process, $pid, $pipes[1]];
}

/**
 * Whether a process from capture_test_collector() ended, and by which signal.
 *
 * @param mixed $process
 */
function capture_test_signal($process): ?int {
	for ($i = 0; $i < 100; $i++) {
		$status = proc_get_status($process);

		if (!$status['running']) {
			return $status['signaled'] ? $status['termsig'] : 0;
		}

		usleep(10000);
	}

	return null;
}

/**
 * Answer the lookup of the registered collectors.
 */
function capture_test_collectors(array $pids): void {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array_map(fn ($id, $pid) => ['taskname' => "child_$id", 'taskid' => 1, 'pid' => $pid], array_keys($pids), $pids));
}

// #380
describe('the collectors of disabled or deleted listeners', function () {
	beforeEach(function () {
		if (!is_dir('/proc/' . getmypid())) {
			$this->markTestSkipped('procfs is required to inspect collector command lines.');
		}

		$GLOBALS['__test_unregistered'] = [];
	});

	afterEach(function () {
		foreach ($GLOBALS['capture_test_processes'] ?? [] as [$process, , $pipe]) {
			fclose($pipe);
			proc_terminate($process, SIGKILL);
			proc_close($process);
		}

		$GLOBALS['capture_test_processes'] = [];
	});

	it('are stopped and unregistered, while those of enabled listeners keep running', function () {
		[$disabled, $disabled_pid] = $GLOBALS['capture_test_processes'][] = capture_test_collector();
		[$enabled, $enabled_pid]   = $GLOBALS['capture_test_processes'][] = capture_test_collector();

		// 1 is disabled, 2 enabled, 3 disabled with its pid now another program, 9 deleted and gone, and 10 deleted before it registered a pid
		capture_test_collectors([1 => $disabled_pid, 2 => $enabled_pid, 3 => getmypid(), 9 => 999999999, 10 => 0]);

		expect(flowview_capture_stop_retired_listeners())->toBe(1)
			->and(capture_test_signal($disabled))->toBe(SIGTERM)
			->and(proc_get_status($enabled)['running'])->toBeTrue()
			->and($GLOBALS['__test_unregistered'])->toBe([['flowview', 'child_1', 1], ['flowview', 'child_3', 1], ['flowview', 'child_9', 1], ['flowview', 'child_10', 1]])
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM processes')[0]['params'])->toBe([1]);
	});

	it('are left alone when the enabled listeners can not be read', function () {
		// replace the listener rows the setup queued with a failed read
		$GLOBALS['__test_db_results']['db_fetch_assoc'] = [false];
		capture_test_collectors([1 => 999999999]);

		expect(flowview_capture_stop_retired_listeners())->toBe(0)
			->and($GLOBALS['__test_unregistered'])->toBe([]);
	});

	it('are left registered for the service when they run as another user', function () {
		if (posix_kill(1, 0) || posix_get_last_error() != 1) {
			$this->markTestSkipped('This test needs PID 1 to belong to another user');
		}

		capture_test_registered([2 => 1, 4 => 1]);

		ob_start();
		$launched = flowview_capture_launch_listeners('/cacti', true);
		ob_end_clean();

		plugin_test_queue_db_result('db_fetch_assoc', []);
		capture_test_collectors([1 => 1]);
		capture_test_collectors([1 => 1]);

		expect($launched)->toBe(0)
			->and(flowview_capture_stop_retired_listeners())->toBe(0)
			->and(flowview_capture_stop_collectors())->toBeFalse()
			->and($GLOBALS['__test_unregistered'])->toBe([]);
	});

	it('stops local collectors at shutdown and drops only stale registrations for reused pids', function () {
		[$child, $pid]    = $GLOBALS['capture_test_processes'][] = capture_test_collector();
		[$other, $reused] = $GLOBALS['capture_test_processes'][] = capture_test_collector('another-program.php');

		capture_test_collectors([1 => $pid, 2 => $reused, 3 => 999999999]);

		expect(flowview_capture_stop_collectors())->toBeTrue()
			->and(capture_test_signal($child))->toBe(SIGTERM)
			->and(proc_get_status($other)['running'])->toBeTrue()
			->and($GLOBALS['__test_unregistered'])->toBe([['flowview', 'child_1', 1], ['flowview', 'child_2', 1], ['flowview', 'child_3', 1]]);
	});

	it('are stopped from the Listeners page, which tells the service to reload the rest', function ($master) {
		[$service, $service_pid] = $GLOBALS['capture_test_processes'][] = capture_test_collector('/cacti/plugins/flowview/service/flow-capture');

		$pids = ['running' => $service_pid, 'stopped' => 0, 'pid used again' => getmypid()];

		capture_test_collectors([]);
		plugin_test_queue_db_result('db_fetch_cell_prepared', $pids[$master]);

		expect(flowview_capture_apply_listener_changes())->toBe(['stopped' => 0, 'service' => $master == 'running'])
			->and(capture_test_signal($service))->toBe($master == 'running' ? SIGHUP : null);
	})->with(['running', 'stopped', 'pid used again']);

	it('finds the service only while it runs', function () {
		[$service, $service_pid] = $GLOBALS['capture_test_processes'][] = capture_test_collector('/cacti/plugins/flowview/service/flow-capture');

		plugin_test_queue_db_result('db_fetch_cell_prepared', $service_pid);
		plugin_test_queue_db_result('db_fetch_cell_prepared', 999999999);
		plugin_test_queue_db_result('db_fetch_cell_prepared', getmypid());

		expect(flowview_capture_master_pid())->toBe($service_pid)
			->and(flowview_capture_master_pid())->toBe(0)
			->and(flowview_capture_master_pid())->toBe(0)
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM processes')[0]['params'])->toBe(['flowview', 'master', 1]);
	});

	it('are stopped when the service reloads, which reloads the others and launches the new ones', function () {
		[$disabled, $disabled_pid]      = $GLOBALS['capture_test_processes'][] = capture_test_collector();
		[$enabled, $enabled_pid, $pipe] = $GLOBALS['capture_test_processes'][] = capture_test_collector('flow_collector.php', true);

		capture_test_collectors([1 => $disabled_pid, 2 => $enabled_pid]);
		capture_test_collectors([2 => $enabled_pid, 4 => 999999999]);
		plugin_test_queue_db_result('db_fetch_assoc', $GLOBALS['__test_db_results']['db_fetch_assoc'][0]);
		capture_test_registered([2 => $enabled_pid]);

		ob_start();
		$result = flowview_capture_reload_listeners('/cacti');
		ob_end_clean();

		expect($result)->toBe(['stopped' => 1, 'reloaded' => 1, 'launched' => 1])
			->and(capture_test_signal($disabled))->toBe(SIGTERM)
			->and(fgets($pipe))->toBe("reload\n")
			->and(proc_get_status($enabled)['running'])->toBeTrue()
			->and(capture_test_launched())->toBe([4]);
	});
});

describe('without the posix extension', function () {
	beforeEach(function () {
		$this->proc = sys_get_temp_dir() . '/flowview-proc-' . getmypid();

		mkdir($this->proc . '/self', 0700, true);
		mkdir($this->proc . '/101');
		mkdir($this->proc . '/102');
		file_put_contents($this->proc . '/self/mounts', "proc {$this->proc} proc rw,nosuid,nodev,noexec 0 0\n");
		file_put_contents($this->proc . '/101/cmdline', "/usr/bin/php\0/cacti/plugins/flowview/flow_collector.php\0");
		file_put_contents($this->proc . '/102/cmdline', "/usr/sbin/sshd\0");
	});

	afterEach(function () {
		array_map('unlink', glob($this->proc . '/self/mounts'));
		array_map('unlink', glob($this->proc . '/*/cmdline'));
		array_map('rmdir', glob($this->proc . '/*'));
		rmdir($this->proc);
	});

	it('leaves a process that still runs registered, as it can not be signalled', function () {
		expect(flowview_capture_unsignalled_process_state(101, 'flow_collector.php', $this->proc))->toBe('foreign')
			->and(flowview_capture_unsignalled_process_state(102, 'flow_collector.php', $this->proc))->toBe('gone')
			->and(flowview_capture_unsignalled_process_state(103, 'flow_collector.php', $this->proc))->toBe('gone')
			->and(flowview_capture_unsignalled_process_state(0, 'flow_collector.php', $this->proc))->toBe('gone');
	});

	it('checks whether the proc mount can hide a missing collector even when PID 1 is visible', function ($options, $state) {
		mkdir($this->proc . '/1');
		file_put_contents($this->proc . '/self/mounts', "proc /other proc rw 0 0\nnone {$this->proc} proc $options 0 0\n");

		expect(flowview_capture_unsignalled_process_state(103, 'flow_collector.php', $this->proc))->toBe($state);
	})->with([
		['rw,hidepid=2,gid=100', 'foreign'],
		['rw,hidepid=invisible', 'foreign'],
		['rw,hidepid=4', 'foreign'],
		['rw,hidepid=ptraceable', 'foreign'],
		['rw,hidepid=0', 'gone'],
		['rw,hidepid=off', 'gone'],
		['rw,hidepid=1', 'foreign'],
		['rw,hidepid=noaccess', 'foreign'],
	]);

	it('keeps a missing collector registered when the proc mount can not be checked', function () {
		file_put_contents($this->proc . '/self/mounts', "proc {$this->proc} proc rw,hidepid=2 0 0\n", FILE_APPEND);

		expect(flowview_capture_unsignalled_process_state(103, 'flow_collector.php', $this->proc))->toBe('foreign');

		file_put_contents($this->proc . '/self/mounts', "proc /other proc rw 0 0\n");

		expect(flowview_capture_unsignalled_process_state(103, 'flow_collector.php', $this->proc))->toBe('foreign');

		unlink($this->proc . '/self/mounts');

		expect(flowview_capture_unsignalled_process_state(103, 'flow_collector.php', $this->proc))->toBe('foreign');
	});

	it('treats a process as running where there is no proc file system', function () {
		expect(flowview_capture_unsignalled_process_state(101, 'flow_collector.php', $this->proc . '/none'))->toBe('foreign');
	});

	it('probes collectors through /proc, without a fatal error, where posix_kill() is missing', function () {
		$command   = [PHP_BINARY, '-d', 'xdebug.mode=coverage', '-d', 'disable_functions=posix_kill,posix_get_last_error'];
		$extension = getenv('FLOWVIEW_TEST_COVERAGE_ZEND_EXTENSION');

		if ($extension !== false && $extension !== '') {
			array_push($command, '-d', 'zend_extension=' . $extension);
		}

		array_push($command, dirname(__DIR__) . '/fixtures/capture-without-posix.php', $this->proc . '/result.json', 'flow_collector.php');

		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		fclose($pipes[0]);
		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		expect(proc_close($process))->toBe(0, $stderr)
			->and($stdout . $stderr)->toBe('');

		$result = json_decode(file_get_contents($this->proc . '/result.json'), true, 512, JSON_THROW_ON_ERROR);
		unlink($this->proc . '/result.json');

		expect($result)->toMatchArray(['posix' => false, 'running' => 'foreign', 'reused' => 'gone'])
			->and($result['missing'])->toBeIn(['gone', 'foreign'])
			->and($result['changes'])->toBe(['stopped' => 0, 'service' => false])
			->and($result['unregistered'])->toBe([['flowview', 'child_2', 1]]);

		$coverage = \PHPUnit\Runner\CodeCoverage::instance();

		if ($result['coverage'] && $coverage->isActive()) {
			$coverage->codeCoverage()->append(\SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::fromXdebugWithoutPathCoverage($result['coverage']));
		}
	});
});
