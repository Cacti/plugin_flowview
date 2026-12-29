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
 * Stand in for cli_check.php in a temporary Cacti tree. The actual copied CLI
 * has already declared its functions, but no real Cacti bootstrap or database
 * is opened. Every database result comes from the existing unit bootstrap.
 */
require $argv[1];

plugin_test_reset();

$mode   = $argv[2];
$filter = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['__test_translations'] = $filter['translations'] ?? [];

// the database went away: the runner's poll, a worker it runs, the end of its Filter, and the queue
$db_lost = ['db-lost-poll', 'db-lost-worker', 'db-lost-finish', 'db-lost-queue'];

if (in_array($mode, $db_lost, true)) {
	// the CLI's own top level, which defines it, does not run here
	if (!defined('MATERIALIZE_CANCELLED')) {
		define('MATERIALIZE_CANCELLED', 130);
	}

	$GLOBALS['materialize_token']   = 'runner-token';
	$GLOBALS['materialize_current'] = 4;
} elseif ($mode == 'dry-run') {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [$filter]);
} elseif ($mode != 'requests' && $mode != 'relay') {
	plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
}

ob_start();

if ($mode == 'db-lost-poll') {
	plugin_test_queue_db_result('db_check_reconnect_status', false);

	$result = ['stop' => materialize_poll(true), 'lost' => $GLOBALS['materialize_db_lost'] ?? false];
} elseif ($mode == 'db-lost-worker') {
	plugin_test_queue_db_result('db_check_reconnect_status', false);

	$began  = microtime(true);
	$status = materialize_run_command([PHP_BINARY, '-r', 'sleep(30);']);
	$pid    = 0;

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_contains($call['sql'] ?? '', 'SET pid = ?')) {
			$pid = (int) $call['params'][0];
		}
	}

	$result = [
		'status'  => $status,
		'seconds' => microtime(true) - $began,
		'lost'    => $GLOBALS['materialize_db_lost'] ?? false,
		'pid'     => $pid,
		'alive'   => $pid > 0 && posix_kill($pid, 0),
	];
} elseif ($mode == 'db-lost-finish') {
	$GLOBALS['materialize_db_lost'] = true;

	if ($filter['reached']) {
		plugin_test_queue_db_result('db_fetch_row_prepared', [
			'query_id'   => 4, 'status' => 'running', 'token' => 'runner-token', 'revision' => 3, 'requeue' => 0,
			'partitions' => '', 'modes' => '', 'next_partitions' => '', 'next_modes' => '', 'attempts' => 1, 'message' => '',
		]);
		plugin_test_queue_db_result('db_affected_rows', 1);
	} else {
		plugin_test_queue_db_result('db_fetch_row_prepared', false);
	}

	$run    = 'cancelled';
	$stop   = materialize_finish_filter($run, '');
	$result = ['stop' => $stop, 'result' => $run, 'lost' => $GLOBALS['materialize_db_lost'], 'current' => $GLOBALS['materialize_current']];
} elseif ($mode == 'db-lost-queue') {
	// the lease is taken, then the database is found gone before a Filter is claimed
	plugin_test_queue_db_result('db_affected_rows', 1);
	plugin_test_queue_db_result('db_check_reconnect_status', false);

	$result = materialize_run_queue(false);
} elseif ($mode == 'requests') {
	materialize_report_requests($filter['outcomes']);
	$result = 0;
} elseif ($mode == 'relay') {
	$pipe   = fopen('php://memory', 'w+');
	$buffer = '';

	fwrite($pipe, $filter['first']);
	rewind($pipe);
	materialize_relay_output($pipe, $buffer);

	$partial = $buffer;

	ftruncate($pipe, 0);
	rewind($pipe);
	fwrite($pipe, $filter['rest']);
	rewind($pipe);
	materialize_relay_output($pipe, $buffer, true);

	$result = ['partial' => $partial, 'error' => $GLOBALS['materialize_child_error'] ?? ''];
} elseif ($mode == 'runner') {
	$result = materialize_run_filter([
		'query_id'         => 4, 'partitions' => '', 'modes' => 'on,off',
		'purge_partitions' => 'plugin_flowview_raw_2024001',
	], 4, false);
} elseif ($mode == 'dry-run') {
	$result = materialize_dry_run([4], [], false);
} else {
	$result = materialize_run_worker(4, $mode, 1704067200, 1704153600);
}

$output = ob_get_clean();

print json_encode([
	'result'   => $result, 'output' => $output,
	'calls'    => $GLOBALS['__test_db_calls'],
	'messages' => $GLOBALS['__test_messages'], 'exec' => $GLOBALS['__test_exec'],
], JSON_THROW_ON_ERROR);

exit(0);
