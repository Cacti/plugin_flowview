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

/*
 * Locks on Cacti's process registry.
 *
 * Every lock is a task of the flowview task type in the processes table,
 * which register_process_start() admits one process at a time.  Cacti keeps
 * the registry in the database, so it holds across the nodes of a database
 * cluster and a failover.  GET_LOCK() is not used, as it lives on one database
 * server.
 *
 * register_process_start() reports success without checking its INSERT, and
 * before Cacti serialized admission two contenders could both read an empty
 * registry and both register, as the task key includes the pid.  A lock is
 * therefore held only once the registry shows this process alone on the task.
 *
 * The registry retires, and signals, a holder that outlives its timeout, so
 * each lock is registered with a timeout well beyond the work it guards.
 */

if (!defined('FLOWVIEW_LOCK_WORKER_TTL')) {
	// the NBAR workers stop within their budgets, far inside this
	define('FLOWVIEW_LOCK_WORKER_TTL', 3600);
	// a copying ALTER of a large partition can take hours
	define('FLOWVIEW_LOCK_ALTER_TTL', 86400);
}

/**
 * The registry task name of a lock.  A task name has at most 40 characters,
 * so a longer lock name is shortened to a hash of it.
 *
 * @param string $name The lock
 *
 * @return string
 */
function flowview_lock_task(string $name): string {
	$task = 'lock_' . preg_replace('/^flowview_/', '', $name);

	return strlen($task) <= 40 ? $task : 'lock_' . substr(hash('sha256', $name), 0, 35);
}

/**
 * Take a lock, waiting up to $wait seconds for it.  A process that already
 * holds the lock takes it again, and must release it as often.
 *
 * @param string $name The lock
 * @param int    $ttl  Seconds after which the registry retires the holder
 * @param float  $wait Seconds to wait for it
 *
 * @return bool Whether the lock is held
 */
function flowview_lock_acquire(string $name, int $ttl, float $wait = 0): bool {
	global $flowview_locks_held;

	$flowview_locks_held ??= [];

	if (isset($flowview_locks_held[$name]) && $flowview_locks_held[$name]['pid'] === getmypid()) {
		$flowview_locks_held[$name]['depth']++;

		return true;
	}

	$task  = flowview_lock_task($name);
	$until = microtime(true) + max(0, $wait);
	$pause = 0.1;

	while (!flowview_lock_claim($task, $ttl)) {
		$left = $until - microtime(true);

		if ($left <= 0) {
			return false;
		}

		usleep((int) (min($pause, $left) * 1000000));
		$pause = min(2.0, $pause * 2);
	}

	$flowview_locks_held[$name] = ['task' => $task, 'depth' => 1, 'pid' => getmypid()];

	static $hooked = false;

	if (!$hooked) {
		$hooked = true;

		// a fatal error or an exit still gives the locks back
		register_shutdown_function('flowview_lock_release_all');
	}

	return true;
}

/**
 * Register for a lock's task, and keep the registration only if this process
 * is then the only one on the task.  Two contenders that registered together
 * cannot both see themselves alone, as each reads after its own INSERT; both
 * may give way, and take turns as they retry.
 *
 * @param string $task The registry task
 * @param int    $ttl  Seconds after which the registry retires the holder
 *
 * @return bool Whether this process holds the task
 */
function flowview_lock_claim(string $task, int $ttl): bool {
	if (!register_process_start('flowview', $task, 0, max(1, $ttl))) {
		return false;
	}

	// without a registry, register_process_start() admits every process
	if (!db_table_exists('processes')) {
		return true;
	}

	$rows = db_fetch_assoc_prepared('SELECT pid
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = 0',
		['flowview', $task]);

	if (is_array($rows) && array_map('intval', array_column($rows, 'pid')) === [getmypid()]) {
		return true;
	}

	// a contender registered alongside, the INSERT failed, or the registry could not be read; give way
	unregister_process('flowview', $task, 0, (int) getmypid());

	return false;
}

/**
 * Release a held lock.
 *
 * @param string $name The lock
 *
 * @return void
 */
function flowview_lock_release(string $name): void {
	global $flowview_locks_held;

	if (!isset($flowview_locks_held[$name]) || --$flowview_locks_held[$name]['depth'] > 0) {
		return;
	}

	$task = $flowview_locks_held[$name]['task'];

	unset($flowview_locks_held[$name]);

	// only this process's registration, never one that took the task over after a timeout
	unregister_process('flowview', $task, 0, (int) getmypid());
}

/**
 * Release every lock this process holds, as it ends.
 *
 * @return void
 */
function flowview_lock_release_all(): void {
	global $flowview_locks_held;

	foreach (array_keys($flowview_locks_held ?? []) as $name) {
		if ($flowview_locks_held[$name]['pid'] === getmypid()) {
			$flowview_locks_held[$name]['depth'] = 1;

			flowview_lock_release((string) $name);
		}
	}
}
