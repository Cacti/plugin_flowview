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
 * HA safe locks.
 *
 * GET_LOCK() lives on one database server, so a Galera cluster, a proxy that
 * spreads connections over nodes, or a failover gives every node its own copy,
 * and Cacti's processes table is a MEMORY table that Galera does not replicate.
 * These locks are leases in an InnoDB table of the FlowView database instead.
 * Each attempt is one conditional write, and its affected row count decides the
 * winner, so replication and certification settle a race between nodes, and a
 * read replica can never make two processes think they hold the same lock.
 * A lease that is not released ends on the database clock when it expires, or
 * at once when its holder was a process of this host that has exited.
 */

if (!defined('FLOWVIEW_LOCK_WORKER_TTL')) {
	// the NBAR workers stop within their budgets, far inside this
	define('FLOWVIEW_LOCK_WORKER_TTL', 3600);
	// a copying ALTER of a large partition can take hours, and can not renew its lease while it runs
	define('FLOWVIEW_LOCK_ALTER_TTL', 86400);
}

/**
 * Create the lease table.  The install and the upgrade create it, and a lock
 * creates it the first time the table is missing.
 *
 * @return bool
 */
function flowview_lock_create_table(): bool {
	return flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_locks` (
		`name` varchar(191) NOT NULL,
		`token` char(32) NOT NULL,
		`owner` varchar(128) NOT NULL DEFAULT '',
		`expires` int(10) unsigned NOT NULL,
		`beats` int(10) unsigned NOT NULL DEFAULT '0',
		`acquired` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY (`name`))
		ENGINE=InnoDB
		COMMENT='Plugin Flowview - HA safe locks'") !== false;
}

/**
 * The host and process a lease is held by.
 *
 * @return string
 */
function flowview_lock_owner(): string {
	return substr((string) gethostname(), 0, 100) . ':' . getmypid();
}

/**
 * Take a lock, waiting up to $wait seconds for it.  A process that already
 * holds the lock takes it again, and must release it as often.
 *
 * @param string $name The lock
 * @param int    $ttl  Seconds the lease lasts without being renewed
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

	$token = bin2hex(random_bytes(16));
	$until = microtime(true) + max(0, $wait);
	$pause = 0.1;

	while (!flowview_lock_try($name, $token, max(1, $ttl))) {
		$left = $until - microtime(true);

		if ($left <= 0) {
			return false;
		}

		usleep((int) (min($pause, $left) * 1000000));
		$pause = min(2.0, $pause * 2);
	}

	$flowview_locks_held[$name] = ['token' => $token, 'depth' => 1, 'pid' => getmypid()];

	static $hooked = false;

	if (!$hooked) {
		$hooked = true;

		// a fatal error or an exit still gives the locks back
		register_shutdown_function('flowview_lock_release_all');
	}

	return true;
}

/**
 * One attempt at a lock: a new lease, an expired one, or one of a process of
 * this host that has exited.
 *
 * @param string $name  The lock
 * @param string $token This attempt's token
 * @param int    $ttl   Seconds the lease lasts
 *
 * @return bool
 */
function flowview_lock_try(string $name, string $token, int $ttl): bool {
	$owner = flowview_lock_owner();

	$inserted = flowview_db_execute_prepared('INSERT IGNORE INTO plugin_flowview_locks
		(name, token, owner, expires)
		VALUES (?, ?, ?, UNIX_TIMESTAMP() + ?)',
		[$name, $token, $owner, $ttl], false);

	if ($inserted === false && flowview_lock_create_table()) {
		$inserted = flowview_db_execute_prepared('INSERT IGNORE INTO plugin_flowview_locks
			(name, token, owner, expires)
			VALUES (?, ?, ?, UNIX_TIMESTAMP() + ?)',
			[$name, $token, $owner, $ttl], false);
	}

	if ($inserted !== false && (int) flowview_db_affected_rows() === 1) {
		return true;
	}

	$taken = flowview_db_execute_prepared('UPDATE plugin_flowview_locks
		SET token = ?, owner = ?, expires = UNIX_TIMESTAMP() + ?, beats = 0, acquired = NOW()
		WHERE name = ?
		AND expires < UNIX_TIMESTAMP()',
		[$token, $owner, $ttl, $name], false);

	if ($taken !== false && (int) flowview_db_affected_rows() === 1) {
		cacti_log("NOTE: Took over the expired FlowView lock $name", false, 'FLOWVIEW');

		return true;
	}

	$holder = flowview_db_fetch_row_prepared('SELECT token, owner
		FROM plugin_flowview_locks
		WHERE name = ?',
		[$name], false);

	if (!is_array($holder) || !isset($holder['token']) || !flowview_lock_owner_exited((string) $holder['owner'])) {
		return false;
	}

	// the token of the lease read is checked again, so a stale read can never take a live lease
	$taken = flowview_db_execute_prepared('UPDATE plugin_flowview_locks
		SET token = ?, owner = ?, expires = UNIX_TIMESTAMP() + ?, beats = 0, acquired = NOW()
		WHERE name = ?
		AND token = ?',
		[$token, $owner, $ttl, $name, $holder['token']], false);

	if ($taken !== false && (int) flowview_db_affected_rows() === 1) {
		cacti_log("NOTE: Took over the FlowView lock $name from the exited process " . $holder['owner'], false, 'FLOWVIEW');

		return true;
	}

	return false;
}

/**
 * Whether the holder of a lease is a process of this host that has exited.  The
 * processes of other hosts can not be seen, so their leases only expire.
 *
 * @param string $owner host:pid
 *
 * @return bool
 */
function flowview_lock_owner_exited(string $owner): bool {
	$split = strrpos($owner, ':');

	if ($split === false || substr($owner, 0, $split) !== substr((string) gethostname(), 0, 100)) {
		return false;
	}

	$pid = (int) substr($owner, $split + 1);

	if ($pid <= 0 || $pid === getmypid() || !function_exists('posix_kill') || !function_exists('posix_get_last_error')) {
		return false;
	}

	// only ESRCH proves it exited, EPERM is a process of another user
	return !posix_kill($pid, 0) && posix_get_last_error() === (defined('SOCKET_ESRCH') ? SOCKET_ESRCH : 3);
}

/**
 * Renew a held lock for another $ttl seconds.
 *
 * @param string $name The lock
 * @param int    $ttl  Seconds the lease lasts from now
 *
 * @return bool false when the lease was lost
 */
function flowview_lock_renew(string $name, int $ttl): bool {
	global $flowview_locks_held;

	if (!isset($flowview_locks_held[$name])) {
		return false;
	}

	$renewed = flowview_db_execute_prepared('UPDATE plugin_flowview_locks
		SET expires = UNIX_TIMESTAMP() + ?, beats = beats + 1
		WHERE name = ?
		AND token = ?',
		[max(1, $ttl), $name, $flowview_locks_held[$name]['token']], false);

	return $renewed !== false && (int) flowview_db_affected_rows() === 1;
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

	$token = $flowview_locks_held[$name]['token'];

	unset($flowview_locks_held[$name]);

	flowview_db_execute_prepared('DELETE FROM plugin_flowview_locks
		WHERE name = ?
		AND token = ?',
		[$name, $token], false);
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
