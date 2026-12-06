<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace FlowviewSupervisorTests {
	class LoopComplete extends \RuntimeException {}

	class State {
		public static array $devices = [];
		public static array $launched = [];
		public static array $running = [];
	}

	function flowview_connect() {}
	function register_process_start(...$args) { return true; }
	function read_config_option($name) { return '/usr/bin/php'; }
	function cacti_log(...$args) {}
	function sleep($seconds) { throw new LoopComplete(); }
	function flowview_db_fetch_assoc($sql) {
		return array_values(array_filter(State::$devices, static function ($device) use ($sql) {
			return !preg_match('/WHERE\s+enabled\s*=\s*[\'"]on[\'"]/i', $sql) || $device['enabled'] === 'on';
		}));
	}
	function exec_background($binary, $args) {
		preg_match('/--listener-id=(\d+)/', $args, $match);
		State::$launched[] = (int) $match[1];
	}
	function db_fetch_cell_prepared($sql, $params) {
		return State::$running[$params[0]] ?? 0;
	}
	function posix_kill($pid, $signal) { return in_array($pid, State::$running, true); }
}

namespace {
	beforeAll(function () {
		// Exercise the service functions without running its CLI dispatch or real processes.
		$source = file_get_contents(dirname(__DIR__, 2) . '/service/flow-capture');
		$start  = strpos($source, 'function start(');
		$end    = strpos($source, 'function stop(', $start);
		eval('namespace FlowviewSupervisorTests; ' . substr($source, $start, $end - $start));
	});

	beforeEach(function () {
		\FlowviewSupervisorTests\State::$devices = [
			['id' => 1, 'name' => 'Disabled WAN', 'enabled' => ''],
			['id' => 2, 'name' => 'Enabled LAN', 'enabled' => 'on'],
			['id' => 3, 'name' => 'Disabled WAN 2', 'enabled' => ''],
			['id' => 4, 'name' => 'Enabled LAN 2', 'enabled' => 'on'],
		];
		\FlowviewSupervisorTests\State::$launched = [];
		\FlowviewSupervisorTests\State::$running = [];
		$GLOBALS['config']['poller_id'] = 1;
		$GLOBALS['cacti_base'] = '/cacti';
	});

	it('starts only enabled listeners at service startup', function () {
		try {
			\FlowviewSupervisorTests\start(true);
		} catch (\FlowviewSupervisorTests\LoopComplete $e) {
			// Stop at the first supervision sleep.
		}
		expect(\FlowviewSupervisorTests\State::$launched)->toBe([2, 4]);
	});

	it('respawns missing enabled listeners without starting disabled listeners', function () {
		\FlowviewSupervisorTests\State::$running = ['child_2' => 123];
		\FlowviewSupervisorTests\check_processes();
		expect(\FlowviewSupervisorTests\State::$launched)->toBe([4]);
	});

	it('launches nothing when all listeners are disabled', function () {
		foreach (\FlowviewSupervisorTests\State::$devices as &$device) {
			$device['enabled'] = '';
		}
		unset($device);
		\FlowviewSupervisorTests\check_processes();
		expect(\FlowviewSupervisorTests\State::$launched)->toBe([]);
	});
}
