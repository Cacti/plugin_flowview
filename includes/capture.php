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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * flowview_capture_launch_listeners - launch a flow collector for each
 *   enabled listener.  Disabled listeners are never launched.
 *
 * @param string $cacti_base   - the Cacti install directory
 * @param bool   $missing_only - only launch listeners without a live collector
 *
 * @return int - the number of collectors launched
 */
function flowview_capture_launch_listeners(string $cacti_base, bool $missing_only): int {
	global $config;

	$devices    = flowview_db_fetch_assoc("SELECT * FROM plugin_flowview_devices WHERE enabled = 'on'");
	$php_binary = read_config_option('path_php_binary');
	$launched   = 0;

	if (!cacti_sizeof($devices)) {
		return 0;
	}

	foreach ($devices as $device) {
		$collector = cacti_escapeshellarg($cacti_base . '/plugins/flowview/flow_collector.php') . ' --listener-id=' . (int) $device['id'];

		if ($missing_only) {
			$registered = db_fetch_cell_prepared('SELECT pid
				FROM processes
				WHERE tasktype = "flowview"
				AND taskname = ?
				AND taskid = ?',
				['child_' . $device['id'], $config['poller_id'] ?? 1]);

			if (flowview_capture_process_state((int) $registered) != 'gone') {
				continue;
			}

			cacti_log(sprintf("Detecting a new or crashed flow collector with name '%s' with the id:%s.  Relaunching!", $device['name'], $device['id']), false, 'FLOWVIEW');

			print "NOTE: Launching crashed or new cacti-flow-capture as '" . $collector . "'" . PHP_EOL;
		} else {
			print "NOTE: Launching cacti-flow-capture as '" . $collector . "'" . PHP_EOL;
		}

		exec_background($php_binary, ' -q ' . $collector);

		$launched++;
	}

	return $launched;
}

/**
 * flowview_capture_collectors - The collectors registered for this poller,
 *   by the id of their listener.
 *
 * @return array - each the taskname, taskid and pid of its process
 */
function flowview_capture_collectors(): array {
	global $config;

	$collectors = [];

	$processes = db_fetch_assoc_prepared('SELECT taskname, taskid, pid
		FROM processes
		WHERE tasktype = "flowview"
		AND taskname LIKE "child\_%"
		AND taskid = ?',
		[$config['poller_id'] ?? 1]) ?: [];

	foreach ($processes as $process) {
		$collectors[(int) substr($process['taskname'], strlen('child_'))] = $process;
	}

	return $collectors;
}

/**
 * flowview_capture_process_state - Whether a registered collector, or the
 *   service, is still running.  A pid that now belongs to another program,
 *   as after the process died and the pid was used again, is not it.
 *
 * @param int    $pid     - the registered pid
 * @param string $program - what its command line runs
 *
 * @return string - 'running', 'gone', or 'foreign' when it can not be signalled from here
 */
function flowview_capture_process_state(int $pid, string $program = 'flow_collector.php'): string {
	if ($pid <= 0) {
		return 'gone';
	}

	if (!function_exists('posix_kill')) {
		return flowview_capture_unsignalled_process_state($pid, $program);
	}

	if (!posix_kill($pid, 0)) {
		// EPERM: it runs, as another user
		return posix_get_last_error() == 1 ? 'foreign' : 'gone';
	}

	$cmdline = @file_get_contents("/proc/$pid/cmdline");

	return $cmdline === false || strpos($cmdline, $program) !== false ? 'running' : 'gone';
}

/**
 * flowview_capture_unsignalled_process_state - The state of a process where
 *   PHP has no posix extension, as for a web server built without it.  No
 *   signal can be sent from here, so a process that may still run is
 *   'foreign' and is left registered; only one proven gone through /proc is
 *   'gone'.
 *
 * @param int    $pid     - the registered pid
 * @param string $program - what its command line runs
 * @param string $proc    - the proc file system
 *
 * @return string - 'gone' or 'foreign'
 */
function flowview_capture_unsignalled_process_state(int $pid, string $program, string $proc = '/proc'): string {
	if ($pid <= 0) {
		return 'gone';
	}

	// without /proc, as on a BSD, whether it runs is unknown
	if (!is_dir("$proc/self")) {
		return 'foreign';
	}

	if (!file_exists("$proc/$pid")) {
		// hidepid can hide a live collector owned by the service from the web server.
		if (!is_readable("$proc/self/mounts")) {
			return 'foreign';
		}

		// Mounts can be stacked at the same path. Check all matching entries.
		$visible = false;

		foreach (@file("$proc/self/mounts", FILE_IGNORE_NEW_LINES) ?: [] as $mount) {
			$fields = explode(' ', $mount);

			if (count($fields) != 6 || $fields[1] !== $proc || $fields[2] !== 'proc') {
				continue;
			}

			foreach (explode(',', $fields[3]) as $option) {
				if (strpos($option, 'hidepid=') === 0 && !in_array($option, ['hidepid=0', 'hidepid=off'], true)) {
					return 'foreign';
				}
			}

			$visible = true;
		}

		return $visible ? 'gone' : 'foreign';
	}

	$cmdline = @file_get_contents("$proc/$pid/cmdline");

	return $cmdline === false || strpos($cmdline, $program) !== false ? 'foreign' : 'gone';
}

/**
 * flowview_capture_stop_retired_listeners - Stop the collector of every
 *   listener that is disabled or deleted, so it no longer stores flows and
 *   releases its port.  A collector that runs as another user is left
 *   registered for the service, which runs as that user, to stop.
 *
 * @return int - the number of collectors stopped
 */
function flowview_capture_stop_retired_listeners(): int {
	$listeners = flowview_db_fetch_assoc("SELECT id FROM plugin_flowview_devices WHERE enabled = 'on'");

	// a failed read must not make every collector look retired, so nothing is stopped
	if ($listeners === false) {
		return 0;
	}

	$enabled = array_flip(array_map('intval', array_column($listeners, 'id')));
	$stopped = 0;

	foreach (flowview_capture_collectors() as $id => $process) {
		if (isset($enabled[$id])) {
			continue;
		}

		$pid   = (int) $process['pid'];
		$state = flowview_capture_process_state($pid);

		if ($state == 'foreign') {
			continue;
		}

		if ($state == 'running') {
			// the Listeners page calls this, where the web server may have no pcntl signal constants
			flowview_signal_process($pid, 'SIGTERM');

			cacti_log(sprintf('NOTE: FlowView stopped the collector of Listener %d, as the Listener is disabled or deleted', $id), false, 'FLOWVIEW');

			$stopped++;
		}

		unregister_process('flowview', $process['taskname'], $process['taskid'], $pid);
	}

	return $stopped;
}

/**
 * flowview_capture_reload_listeners - Signal the collector of every enabled
 *   listener to read its listener again, so a changed address or port is
 *   bound, after stopping those of the listeners that are disabled or
 *   deleted and launching those of the listeners that are new.
 *
 * @param string $cacti_base - the Cacti install directory
 *
 * @return array - the number of collectors stopped, reloaded and launched
 */
function flowview_capture_reload_listeners(string $cacti_base): array {
	$stopped  = flowview_capture_stop_retired_listeners();
	$reloaded = 0;

	foreach (flowview_capture_collectors() as $process) {
		if (flowview_capture_process_state((int) $process['pid']) == 'running') {
			flowview_signal_process((int) $process['pid'], 'SIGHUP');

			$reloaded++;
		}
	}

	return [
		'stopped'  => $stopped,
		'reloaded' => $reloaded,
		'launched' => flowview_capture_launch_listeners($cacti_base, true),
	];
}

/**
 * flowview_capture_apply_listener_changes - Act on listeners that were just
 *   saved, enabled, disabled or deleted.  The collectors of the disabled or
 *   deleted ones are stopped here, and the service is told to reload the
 *   rest and launch the new ones.
 *
 * @return array - stopped, the number of collectors stopped, and service,
 *               whether the service was signalled
 */
function flowview_capture_apply_listener_changes(): array {
	$stopped = flowview_capture_stop_retired_listeners();
	$pid     = flowview_capture_master_pid();

	return [
		'stopped' => $stopped,
		'service' => flowview_signal_process($pid, 'SIGHUP'),
	];
}

/**
 * flowview_capture_master_pid - The pid of the flow-capture service, when it
 *   runs.  The service registers itself as the master of the flowview tasks.
 *
 * @return int - its pid, or 0 when it does not run
 */
function flowview_capture_master_pid(): int {
	global $config;

	$pid = (int) db_fetch_cell_prepared('SELECT pid
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?', ['flowview', 'master', $config['poller_id'] ?? 1]);

	return flowview_capture_process_state($pid, 'flow-capture') == 'gone' ? 0 : $pid;
}

/**
 * Stop the local collectors and leave any process we cannot signal registered.
 *
 * @return bool Whether all collectors have stopped or been asked to stop
 */
function flowview_capture_stop_collectors(): bool {
	$success = true;

	foreach (flowview_capture_collectors() as $process) {
		$pid   = (int) $process['pid'];
		$state = flowview_capture_process_state($pid);

		if ($state == 'foreign' || ($state == 'running' && !flowview_signal_process($pid, 'SIGTERM'))) {
			$success = false;

			continue;
		}

		unregister_process('flowview', $process['taskname'], $process['taskid'], $pid);
	}

	return $success;
}
