#!/usr/bin/env php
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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

chdir(__DIR__ . '/../../../');
require('./include/cli_check.php');

global $config;
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/time.php');
require_once($config['base_path'] . '/plugins/flowview/includes/database.php');
require_once($config['base_path'] . '/plugins/flowview/setup.php');
require_once($config['base_path'] . '/plugins/flowview/includes/functions.php');

ini_set('max_execution_time', 0);
ini_set('memory_limit', '-1');

/* signals are handled as they arrive, not when the script next ticks */
if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
}

flowview_connect();

/* a worker stopped because its Filter was cancelled, changed or deleted */
const MATERIALIZE_CANCELLED = 130;

$debug     = false;
$force     = false;
$dry_run   = false;
$status    = false;
$worker    = false;
$run_queue = false;

/* what the signal handler has to clean up: the runner lease, the Filter being run, and the worker being run */
$materialize_token   = '';
$materialize_current = 0;
$materialize_child   = null;
/* the last error the worker being run printed, which says why it failed */
$materialize_child_error = '';
// the database could not be reached again after it went away, so the Filter being run is stopped
$materialize_db_lost = false;
$query_ids = [];
$partitions = [];
$nat       = false;
$start     = false;
$end       = false;

$shortopts = 'VvHh';
$longopts  = [
	'query-id:',
	'partitions:',
	'nat:',
	'start:',
	'end:',
	'debug',
	'force',
	'dry-run',
	'status',
	'worker',
	'run-queue',
	'version',
	'help',
];

$options = getopt($shortopts, $longopts);

if (!is_array($options)) {
	print 'ERROR: The options could not be read' . PHP_EOL;
	exit(1);
}

foreach ($options as $arg => $value) {
	$value = is_array($value) ? end($value) : $value;

	switch ($arg) {
		case 'query-id':
			$query_ids = [];

			foreach (explode(',', (string) $value) as $id) {
				if (!ctype_digit($id) || $id < 1) {
					print 'ERROR: --query-id must be a positive integer or a comma separated list of them' . PHP_EOL;
					exit(1);
				}

				$query_ids[(int) $id] = (int) $id;
			}

			$query_ids = array_values($query_ids);

			break;
		case 'partitions':
			$partitions = [];

			foreach (explode(',', (string) $value) as $table) {
				if (flowview_partition_sort_key($table) === '') {
					print 'ERROR: --partitions must be a comma separated list of raw partition tables' . PHP_EOL;
					exit(1);
				}

				$partitions[$table] = $table;
			}

			$partitions = array_values($partitions);

			break;
		case 'nat':
			$nat = strtolower((string) $value);

			if ($nat != 'on' && $nat != 'off') {
				print 'ERROR: --nat must be either on or off' . PHP_EOL;
				exit(1);
			}

			break;
		case 'start':
			$start = ctype_digit((string) $value) ? (int) $value : false;

			break;
		case 'end':
			$end = ctype_digit((string) $value) ? (int) $value : false;

			break;
		case 'debug':
			$debug = true;

			break;
		case 'force':
			$force = true;

			break;
		case 'dry-run':
			$dry_run = true;

			break;
		case 'status':
			$status = true;

			break;
		case 'worker':
			$worker = true;

			break;
		case 'run-queue':
			$run_queue = true;

			break;
		case 'V':
		case 'v':
		case 'version':
			display_version();
			exit(0);
		case 'H':
		case 'h':
		case 'help':
			display_help();
			exit(0);
		default:
			print 'ERROR: Invalid option ' . $arg . PHP_EOL;
			display_help();
			exit(1);
	}
}

if ($status) {
	materialize_show_status();

	exit(0);
}

/* a worker materializes exactly one query and NAT mode for the range its parent chose */
if ($worker) {
	if (cacti_sizeof($query_ids) != 1 || $nat === false || $start === false || $end === false) {
		print 'ERROR: --worker requires one --query-id, --nat, --start and --end' . PHP_EOL;
		exit(1);
	}

	materialize_install_signal_handlers();

	/* only the partitions of the batch are scanned, not every partition in its padded range */
	if (cacti_sizeof($partitions)) {
		$GLOBALS['flowview_partition_allowlist'] = array_fill_keys($partitions, true);
	}

	exit(materialize_run_worker($query_ids[0], $nat, $start, $end));
}

if ($dry_run) {
	exit(materialize_dry_run($query_ids, $partitions, $nat));
}

/*
 * Without --run-queue the Filters asked for, or every enabled one, are queued,
 * as from the Filters page.  A Filter that is already queued or running is not
 * queued again.  This script then works through the queue, unless another
 * runner already is, which then runs them.
 */
if (!$run_queue) {
	$outcomes = flowview_materialize_request($query_ids, $partitions, $force ? 'restart' : 'normal', 'cli', $nat === false ? null : [$nat], false);

	materialize_report_requests($outcomes);
}

exit(materialize_run_queue($debug));

/**
 * Shows the materialization queue, the runner working through it, and the
 * parallel queries that are running and the Filter each one is for.  The
 * process table only has the id of the request, so the Filter is found from
 * the cache key of the request.
 *
 * @return void
 */
function materialize_show_status(): void {
	$runner = flowview_mq_runner();

	if (flowview_mq_runner_alive($runner, time())) {
		print sprintf('Runner: PID %d on %s, started %s, last heartbeat %s, working on Query %d', $runner['pid'], $runner['host'], date('Y-m-d H:i:s', (int) $runner['started']), date('Y-m-d H:i:s', (int) $runner['heartbeat']), $runner['query_id']) . PHP_EOL;
	} else {
		print 'No materialization runner is working.' . PHP_EOL;
	}

	$rows = flowview_mq_rows();

	if (cacti_sizeof($rows)) {
		print 'Queue:' . PHP_EOL;

		foreach ($rows as $row) {
			print sprintf('  Query:%d State:%s Reason:%s Requested:%s Started:%s Finished:%s Attempts:%d%s%s',
				$row['query_id'],
				flowview_mq_state($row),
				$row['reason'] != '' ? $row['reason'] : '-',
				$row['requested'] ? date('Y-m-d H:i:s', (int) $row['requested']) : '-',
				$row['started'] ? date('Y-m-d H:i:s', (int) $row['started']) : '-',
				$row['finished'] ? date('Y-m-d H:i:s', (int) $row['finished']) : '-',
				$row['attempts'],
				$row['requeue'] ? ' Runs again after this run' : '',
				$row['message'] != '' ? ' Message:' . $row['message'] : '') . PHP_EOL;
		}
	} else {
		print 'The materialization queue is empty.' . PHP_EOL;
	}

	$running = flowview_get_running_requests();

	if (!cacti_sizeof($running)) {
		print 'No parallel queries are running.' . PHP_EOL;

		return;
	}

	$names   = [];
	$md5sums = [];

	foreach (flowview_db_fetch_assoc('SELECT id, name FROM plugin_flowview_queries ORDER BY id') ?: [] as $filter) {
		$names[(int) $filter['id']]   = $filter['name'];
		$md5sums[(int) $filter['id']] = flowview_get_filter_md5sums((int) $filter['id']);
	}

	$requests = array_column(flowview_db_fetch_assoc_prepared('SELECT id, status, total_shards, finished_shards, cached_shards
		FROM parallel_database_query
		WHERE id IN (' . implode(', ', array_fill(0, cacti_sizeof($running), '?')) . ')',
		array_keys($running)) ?: [], null, 'id');

	print sprintf('%d parallel queries are running:', cacti_sizeof($running)) . PHP_EOL;

	foreach ($running as $id => $md5sum) {
		$for = [];

		foreach (flowview_find_request_filters($md5sums, $md5sum) as $match) {
			$mode  = $match['nat'] && $match['non_nat'] ? 'on/off' : ($match['nat'] ? 'on' : 'off');
			$for[] = sprintf('Query:%d [%s] NAT:%s', $match['id'], $names[$match['id']], $mode);
		}

		if (isset($requests[$id])) {
			$progress = sprintf('Shards:%d of %d, Already Materialized:%d, State:%s', $requests[$id]['finished_shards'], $requests[$id]['total_shards'], $requests[$id]['cached_shards'], $requests[$id]['status']);
		} else {
			$progress = 'The request no longer exists, its processes are still registered';
		}

		print sprintf('Request:%d %s  %s', $id, cacti_sizeof($for) ? implode(', ', $for) : 'No Filter matches it, it may be an ad hoc report or a Filter that has changed', $progress) . PHP_EOL;
	}
}

/**
 * Lists what a materialization of the Filters would do, without queueing or
 * changing anything.
 *
 * @param array        $query_ids  The Filters, or every enabled one when empty
 * @param array        $partitions The partitions, or every cold one when empty
 * @param string|false $nat        The NAT mode, or false for both
 *
 * @return int The exit status
 */
function materialize_dry_run(array $query_ids, array $partitions, string|false $nat): int {
	$invalid = [];
	$ids     = flowview_mq_valid_filters(cacti_sizeof($query_ids) ? $query_ids : null, $invalid);
	$skipped = array_diff($query_ids, $ids, $invalid);

	if (cacti_sizeof($invalid)) {
		materialize_report_requests(array_fill_keys($invalid, 'invalid'));
	}

	if (cacti_sizeof($skipped)) {
		materialize_say(sprintf('NOTE: Query(s) %s are disabled or do not exist, so they are skipped.', implode(', ', $skipped)));
	}

	if (!cacti_sizeof($ids)) {
		print 'NOTE: There are no FlowView queries to materialize.' . PHP_EOL;

		return 0;
	}

	$cold = flowview_get_cold_partitions(flowview_get_partition_tables());

	if (cacti_sizeof($partitions)) {
		$cold = array_values(array_intersect($cold, $partitions));
	}

	if (flowview_get_materialize_range($cold) === false) {
		print 'NOTE: There are no flow partitions to materialize.' . PHP_EOL;

		return 0;
	}

	$modes = $nat !== false ? [$nat] : ['on', 'off'];

	materialize_prepare_partitions($cold, $modes, true);

	foreach (flowview_db_fetch_assoc_prepared('SELECT id, name
		FROM plugin_flowview_queries
		WHERE id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')
		ORDER BY id',
		$ids) ?: [] as $query) {
		foreach ($modes as $mode) {
			$todo = flowview_get_uncached_partitions((int) $query['id'], $mode, $cold);

			print sprintf('DRY RUN: Would materialize Query:%d [%s] NAT:%s, %d of %d partition(s) are not cached', $query['id'], $query['name'], $mode, cacti_sizeof($todo), cacti_sizeof($cold)) . PHP_EOL;
		}
	}

	return 0;
}

/**
 * Says what became of each Filter asked for on the command line.
 *
 * @param array $outcomes The outcome of each Filter, by id, see
 *                        flowview_materialize_request()
 *
 * @return void
 */
function materialize_report_requests(array $outcomes): void {
	$texts = [
		'queued'          => 'Query(s) %s are queued.',
		'already_queued'  => 'Query(s) %s are already queued, they are not queued again.',
		'already_running' => 'Query(s) %s are already being materialized, they are not queued again.  To restart them use --force',
		'followup'        => 'Query(s) %s are being materialized, they run again for the rest once that run ends.',
		'restarting'      => 'Query(s) %s are being materialized, that run is stopped and they are queued again.',
		'disabled'        => 'Query(s) %s are disabled or do not exist, so they are skipped.  Enable them to materialize them.',
		'invalid'         => __('Query(s) %s have invalid IP fields and were not queued. Correct the Filters before materializing them.', '%s', 'flowview'),
	];

	$by = [];

	foreach ($outcomes as $id => $outcome) {
		$by[$outcome][] = $id;
	}

	foreach ($texts as $outcome => $text) {
		if (isset($by[$outcome])) {
			materialize_say('NOTE: ' . sprintf($text, implode(', ', $by[$outcome])));
		}
	}

	if (!cacti_sizeof($outcomes)) {
		materialize_say('NOTE: There are no FlowView queries to materialize.');
	}
}

/**
 * Works through the materialization queue, one Filter at a time, as the only
 * runner.  When another runner holds the lease, it is left to that one.  The
 * queue is looked at once more after the lease is given back, so a Filter
 * queued just then is not left waiting for the poller.
 *
 * @param bool $debug
 *
 * @return int The exit status, 1 when a Filter failed
 */
function materialize_run_queue(bool $debug): int {
	global $materialize_token, $materialize_current;

	$materialize_token = bin2hex(random_bytes(16));

	if (!flowview_mq_runner_acquire($materialize_token)) {
		$runner = flowview_mq_runner();

		materialize_say(sprintf('NOTE: A materialization runner is already working, PID %d on %s, it runs the queued Filters.  See --status', $runner['pid'], $runner['host']));

		$materialize_token = '';

		return 0;
	}

	materialize_install_signal_handlers();

	register_shutdown_function('materialize_release');

	$threads = (int) read_config_option('flowview_parallel_threads');
	$began   = microtime(true);
	$total   = 0;
	$failed  = 0;

	while (true) {
		// every read would fail and look like an empty queue, so no Filter is claimed while the database can not be reached
		if (!flowview_db_ensure_connected()) {
			materialize_stop_runner();

			$failed++;

			break;
		}

		$row = flowview_mq_claim_next($materialize_token);

		if ($row === null) {
			flowview_mq_runner_release($materialize_token);

			if (flowview_mq_queued_count() > 0 && flowview_mq_runner_acquire($materialize_token)) {
				continue;
			}

			break;
		}

		$materialize_current = (int) $row['query_id'];

		flowview_mq_runner_heartbeat($materialize_token, $materialize_current);

		$total++;

		if ($threads < 2) {
			[$result, $message] = ['failed', 'Materialization requires the Parallel Query.  Set Max Concurrent Threads to 2 or more under the FlowView Settings.'];
		} else {
			[$result, $message] = materialize_run_filter($row, $threads, $debug);
		}

		$stop = materialize_finish_filter($result, $message);

		$failed += $result == 'failed' ? 1 : 0;

		if ($stop) {
			break;
		}
	}

	$materialize_token = '';

	if ($total > 0) {
		$time = microtime(true) - $began;

		materialize_say(sprintf('FlowView Materialization Complete: Time:%0.2f Runs:%d Failed:%d', $time, $total, $failed));

		cacti_log(sprintf('FLOWVIEW MATERIALIZE STATS: Time:%0.2f Runs:%d Failed:%d', $time, $total, $failed), false, 'SYSTEM');
	}

	return $failed > 0 ? 1 : 0;
}

/**
 * Records how the run of the Filter being worked on ended.  The connection is
 * checked first, as it may have dropped since the last check.  A run stopped
 * as the database went away, or ending while it can not be reached, is queued
 * again, as a run that did not end on its own, with the partitions it cached
 * kept, and the runner then stops.  Should
 * that not reach the database either, the Filter is still claimed by this
 * runner, and only the poller can take it back, once this runner is gone, so
 * no other Filter may be claimed.
 *
 * @param string $result  complete, failed or cancelled, set to failed when the database went away
 * @param string $message Why, when there is something to say
 *
 * @return bool Whether the runner has to stop
 */
function materialize_finish_filter(string &$result, string $message): bool {
	global $materialize_token, $materialize_current, $materialize_db_lost;

	// opened again first, so a short outage still queues the Filter again and gives the lease back now, not when it runs out
	$connected = flowview_db_ensure_connected();
	$lost      = !$connected || !empty($materialize_db_lost);
	$event     = 'finish';

	if ($lost) {
		[$event, $result, $message] = ['abandon', 'failed', 'The database could not be reached.'];

		$materialize_db_lost = false;
	}

	$outcome = flowview_mq_apply($materialize_current, $event, ['token' => $materialize_token, 'result' => $result, 'message' => $message]);

	materialize_say(sprintf('Query:%d Materialization %s%s', $materialize_current, $outcome == 'requeued' || $outcome == 'retry' ? 'ended, and is queued again' : $outcome, $message != '' ? ': ' . $message : ''));

	$materialize_current = 0;

	if ($lost) {
		materialize_stop_runner();
	}

	return $lost;
}

/**
 * Says the runner stops as the database can not be reached, and gives its
 * lease back.  When that does not reach the database either, the lease runs
 * out once this runner is gone.
 *
 * @return void
 */
function materialize_stop_runner(): void {
	materialize_say('ERROR: The database could not be reached, so the materialization runner stops.  The poller starts a runner again for the queued Filters.');

	flowview_mq_runner_release($GLOBALS['materialize_token']);
}

/**
 * Materializes the Filter of a queue row, for its partitions and NAT modes.
 * It stops as soon as the Filter is cancelled, changed or deleted.
 *
 * @param array $row     The claimed queue row
 * @param int   $threads The number of Max Concurrent Threads
 * @param bool  $debug
 *
 * @return array The result, complete, failed or cancelled, and a message
 */
function materialize_run_filter(array $row, int $threads, bool $debug): array {
	global $materialize_token;

	$id    = (int) $row['query_id'];
	$want  = flowview_mq_decode_set((string) $row['partitions']);
	$modes = flowview_mq_decode_set((string) $row['modes']) ?? ['on', 'off'];

	$query = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_queries
		WHERE id = ?',
		[$id]);

	if (!is_array($query) || !cacti_sizeof($query)) {
		return ['cancelled', 'The Filter no longer exists.'];
	}

	// Recheck existing queue rows and Filters changed after they were queued.
	$errors = flowview_filter_ip_errors($query);

	if ($errors) {
		return ['failed', __('Invalid IP address or CIDR in: %s', implode(', ', $errors), 'flowview')];
	}

	// a run before a restart cached under the settings the Filter had then
	flowview_forget_filter_md5sums($id);

	/* what a run before this one may still have cached after the data of these partitions changed is removed, now that it has stopped */
	$purge = array_values(array_filter(explode(',', (string) ($row['purge_partitions'] ?? '')), 'strlen'));

	if (cacti_sizeof($purge)) {
		flowview_db_execute_prepared('DELETE FROM parallel_database_query_shard_cache
			WHERE map_table IN (' . implode(', ', array_fill(0, cacti_sizeof($purge), '?')) . ')',
			$purge);

		materialize_say(sprintf('Query:%d Removed the cache of %d partition(s) whose data changed', $id, cacti_sizeof($purge)));
	}

	/* the live partition is still receiving flows, so it is never materialized */
	$cold = flowview_get_cold_partitions(flowview_get_partition_tables());

	if ($want !== null) {
		$cold = array_values(array_intersect($cold, $want));
	}

	// the partitions are kept, so a request for one of them while this runs is known to be covered
	flowview_mq_apply($id, 'resolve', ['token' => $materialize_token, 'partitions' => $cold]);

	if (flowview_get_materialize_range($cold) === false) {
		return ['complete', 'There are no flow partitions to materialize.'];
	}

	$first_time = flowview_table_name_to_time(reset($cold), 'start_time');
	$last_time  = flowview_table_name_to_time(end($cold), 'end_time');

	materialize_say(sprintf('FlowView Materialization: Query:%d [%s] Partitions:%d From:%s To:%s NAT:%s',
		$id,
		$query['name'],
		cacti_sizeof($cold),
		$first_time !== false ? date('Y-m-d H:i:s', $first_time) : '?',
		$last_time !== false ? date('Y-m-d H:i:s', $last_time) : '?',
		implode('/', $modes)));

	/**
	 * Any alter that is due has to be done before the parallel query starts.  A
	 * query waits for an alter running on the partition it scans, and a long one
	 * ends the query at the Maximum Run Time.
	 */
	if (materialize_prepare_partitions($cold, $modes, false)) {
		return ['cancelled', ''];
	}

	if (materialize_poll(true)) {
		return ['cancelled', ''];
	}

	/* partitions that are still accurate keep their cache, everything else is rebuilt below */
	$live = flowview_remove_live_partition_cache();

	if ($live > 0) {
		materialize_say(sprintf('Removed %d cached result(s) of the live partition, as it is still receiving flows', $live));
	}

	$cache = flowview_invalidate_stale_shard_cache($cold);

	materialize_say(sprintf('Cached Partitions Still Accurate:%d, Stale Partitions Removed:%d', $cache['kept'], $cache['removed']));

	foreach ($modes as $mode) {
		$reason = '';
		$result = materialize_query_mode($query, $mode, $cold, $threads, $debug, $reason);

		if ($result == 'cancelled') {
			return ['cancelled', ''];
		}

		if ($result == 'failed') {
			return ['failed', sprintf('NAT:%s did not finish%s.  The partitions that finished are kept, so it continues from them when it is queued again.', $mode, $reason != '' ? ' ' . $reason : '')];
		}
	}

	return ['complete', ''];
}

/**
 * Called while the runner works: refreshes its heartbeat, and says whether it
 * has to stop the Filter it works on, as it was cancelled, changed or deleted.
 * The database is only asked every few seconds.
 *
 * @param bool $now Ask now, whenever it was last asked
 *
 * @return bool Whether to stop
 */
function materialize_poll(bool $now = false): bool {
	global $materialize_token, $materialize_current;

	static $beat  = 0;
	static $check = 0;

	if ($materialize_token === '' || $materialize_current < 1) {
		return false;
	}

	$time      = microtime(true);
	$beat_due  = $now || $time - $beat >= FLOWVIEW_MQ_HEARTBEAT;
	$check_due = $now || $time - $check >= 2;

	/**
	 * The database server may drop the connection while a worker runs.  It is
	 * opened again before it is used, else every read below fails as if there
	 * were nothing to do.  When it can not be, the Filter is stopped.
	 */
	if (($beat_due || $check_due) && !flowview_db_ensure_connected()) {
		materialize_say(sprintf('ERROR: Query:%d The database could not be reached, so its materialization is stopped', $materialize_current));

		$GLOBALS['materialize_db_lost'] = true;

		return true;
	}

	if ($beat_due) {
		$beat = $time;

		flowview_mq_runner_heartbeat($materialize_token, $materialize_current);
	}

	if ($check_due) {
		$check = $time;

		return flowview_mq_should_stop($materialize_current, $materialize_token);
	}

	return false;
}

/**
 * Waits until no ALTER TABLE is running on any of the partitions.  A query
 * waits for an alter on the partition it scans, so the parallel query must
 * not start while one is running.
 *
 * @param array $tables The partitions to wait for
 *
 * @return bool Whether the Filter was cancelled, changed or deleted while it waited
 */
function materialize_wait_for_alters(array $tables): bool {
	$last_report = 0;

	while (cacti_sizeof($running = flowview_get_running_partition_alters($tables))) {
		if (time() - $last_report >= 30) {
			$last_report = time();

			arsort($running);

			materialize_say(sprintf('Waiting for an ALTER TABLE to finish on %d partition(s), the longest %s for %d seconds', cacti_sizeof($running), array_key_first($running), reset($running)));
		}

		sleep(5);

		// a Filter cancelled while it waits does not wait any longer
		if (materialize_poll()) {
			return true;
		}
	}

	return false;
}

/**
 * Materializes one query for one NAT mode, a batch of the partitions that are
 * not cached yet at a time.  One parallel query for every partition can not
 * finish within the Maximum Run Time, and what it did not finish would be lost
 * with it, so each batch is its own query, and the next one follows from what
 * is cached after it.  A batch that did not finish is followed by a smaller
 * one, and the work is given up when a small one gets nowhere.  It stops when
 * the Filter is cancelled, changed or deleted.
 *
 * @param array  $query   The FlowView query, with its id and name
 * @param string $mode    on for NAT, off for without
 * @param array  $cold    The partitions to materialize, oldest first
 * @param int    $threads The number of Max Concurrent Threads
 * @param bool   $debug   Whether to pass --debug on
 * @param string $reason  Set to why it failed, when it did
 *
 * @return string complete when everything that can be cached is, cancelled or failed
 */
function materialize_query_mode(array $query, string $mode, array $cold, int $threads, bool $debug, string &$reason = ''): string {
	$id          = (int) $query['id'];
	$size        = 0;
	$timed_out   = false;
	$uncacheable = [];

	$missing = flowview_get_uncached_partitions($id, $mode, $cold);

	if (!cacti_sizeof($missing)) {
		materialize_say(sprintf('Query:%d NAT:%s Already Materialized and Accurate', $id, $mode));

		return 'complete';
	}

	materialize_say(sprintf('Query:%d NAT:%s has %d of %d partition(s) to materialize', $id, $mode, cacti_sizeof($missing), cacti_sizeof($cold)));

	while (cacti_sizeof($missing)) {
		if (materialize_poll(true)) {
			return 'cancelled';
		}

		$size  = flowview_materialize_batch_size($size, $timed_out, $threads);
		$batch = array_slice($missing, 0, $size);
		$range = flowview_get_materialize_range($batch);

		if ($range === false) {
			$reason = 'as its partitions are not flow partitions';

			return 'failed';
		}

		/* a separate process keeps a batch that hits the run limit from ending the rest */
		$command = [
			PHP_BINARY,
			__FILE__,
			'--worker',
			'--query-id=' . $id,
			'--nat=' . $mode,
			'--start=' . $range[0],
			'--end=' . $range[1],
			/* the range is padded so the batch is covered, only the batch's own partitions are scanned */
			'--partitions=' . implode(',', $batch),
		];

		if ($debug) {
			$command[] = '--debug';
		}

		$status = materialize_run_command($command);

		// the connection may have dropped after the last check while the worker ran, and what it cached would then read as missing
		if ($status == MATERIALIZE_CANCELLED || materialize_poll(true)) {
			if (empty($GLOBALS['materialize_db_lost'])) {
				materialize_say(sprintf('Query:%d NAT:%s was cancelled, changed or deleted, so it is stopped', $id, $mode));
			}

			return 'cancelled';
		}

		$timed_out = $status != 0;
		$remaining = flowview_get_uncached_partitions($id, $mode, array_values(array_diff($cold, $uncacheable)));
		$progress  = cacti_sizeof($missing) - cacti_sizeof($remaining);

		materialize_say(sprintf('Query:%d NAT:%s Batch:%d Cached:%d Remaining:%d', $id, $mode, cacti_sizeof($batch), $progress, cacti_sizeof($remaining)));

		if ($timed_out && $progress <= 0 && $size <= 4) {
			// where it failed, then the worker's own error, such as the Maximum Run Time, as the message is cut at 255 characters
			$reason = sprintf('at %s: %s', reset($batch) . (cacti_sizeof($batch) > 1 ? ' to ' . end($batch) : ''), $GLOBALS['materialize_child_error'] != '' ? rtrim($GLOBALS['materialize_child_error'], '.') : sprintf('the worker exited with status %d', $status));

			return 'failed';
		}

		/* a batch that ran and still did not cache a partition has one that can not be cached */
		if (!$timed_out) {
			foreach (array_intersect($batch, $remaining) as $partition) {
				$uncacheable[] = $partition;
			}

			$remaining = array_values(array_diff($remaining, $uncacheable));
		}

		$missing = $remaining;
	}

	if (cacti_sizeof($uncacheable)) {
		materialize_say(sprintf('NOTE: Query:%d NAT:%s %d partition(s) could not be cached, as their flows are not all within their range, such as %s', $id, $mode, cacti_sizeof($uncacheable), reset($uncacheable)));
	}

	return 'complete';
}

/**
 * Gets the partitions ready to be scanned.  It waits for an alter that is
 * already running on one of them, for instance from the schema upgrade, and
 * then does the alters that are still due itself, so nothing is altered while
 * the parallel query runs.  The partition still receiving flows is left alone.
 *
 * A partition is looked at again just before it is altered, under a lock on
 * it that every process altering a partition takes, so a partition that
 * another materialization, the poller or the schema upgrade altered in the
 * meantime is never rebuilt with a plan that is out of date.
 *
 * @param array $cold    The partitions to prepare
 * @param array $modes   The NAT modes being materialized, on and off
 * @param bool  $dry_run Only say what would be done
 *
 * An alter that has started is left to finish, as stopping it would only
 * roll it back, but the Filter being cancelled, changed or deleted is checked
 * before each one, so no further alter is started for it.
 *
 * @return bool Whether the Filter was cancelled, changed or deleted
 */
function materialize_prepare_partitions(array $cold, array $modes, bool $dry_run): bool {
	if (!cacti_sizeof($cold)) {
		return false;
	}

	$raw_engine = get_set_default_fast_engine();

	if (!$dry_run && materialize_wait_for_alters($cold)) {
		return true;
	}

	$pending = flowview_get_pending_partition_alters($cold, $raw_engine);

	if (cacti_sizeof($pending)) {
		materialize_say(sprintf('%s %d partition(s) that still need an ALTER TABLE', $dry_run ? 'DRY RUN: Would alter' : 'Altering', cacti_sizeof($pending)));

		$i = 0;

		foreach ($pending as $table => $plan) {
			$i++;

			if ($dry_run) {
				materialize_say(sprintf('DRY RUN: Would alter Table %s (%d of %d): %s', $table, $i, cacti_sizeof($pending), trim($plan['alter'])));

				continue;
			}

			if (materialize_poll(true)) {
				materialize_say(sprintf('Query:%d was cancelled, changed or deleted, so the %d partition(s) still to alter are left', $GLOBALS['materialize_current'], cacti_sizeof($pending) - $i + 1));

				return true;
			}

			$began = microtime(true);
			$count = cacti_sizeof($pending);

			/* the plan is worked out again under the table's lock, as another process may have altered it since */
			$result = flowview_alter_partition($table, $raw_engine, false, FLOWVIEW_ALTER_LOCK_WAIT, function ($plan) use ($table, $i, $count) {
				materialize_say(sprintf('Altering Table %s (%d of %d): %s', $table, $i, $count, trim($plan['alter'])));
			});

			if ($result == 'altered') {
				materialize_say(sprintf('Altered Table %s in %0.2f seconds', $table, microtime(true) - $began));
			} elseif ($result == 'current') {
				materialize_say(sprintf('Table %s (%d of %d) was altered by another process', $table, $i, $count));
			} else {
				materialize_say(sprintf('WARNING: Table %s (%d of %d) is still being altered by another process, it is left to it', $table, $i, $count));
			}
		}
	}

	$no_nat = in_array('on', $modes, true) ? flowview_get_partitions_without_nat_columns($cold) : [];

	if (cacti_sizeof($no_nat)) {
		materialize_say(sprintf('NOTE: %d partition(s) have no NAT columns, so they have no NAT data.  Run cli/upgrade_nat_columns.php before materializing if they should.', cacti_sizeof($no_nat)));
	}

	return false;
}

/**
 * Makes SIGTERM and SIGINT end the script through materialize_sig_handler(),
 * so what it registered is cleaned up, as the flow collector does.
 *
 * @return void
 */
function materialize_install_signal_handlers(): void {
	if (function_exists('pcntl_signal')) {
		pcntl_signal(SIGTERM, 'materialize_sig_handler');
		pcntl_signal(SIGINT, 'materialize_sig_handler');
	}
}

/**
 * Cleans up on SIGTERM and SIGINT and exits.  The runner stops the worker it
 * started, puts the Filter it was working on back in the queue, and gives its
 * lease back.  To stop a Filter for good, use Cancel Materialization on the
 * Filters page.  A worker cancels the parallel queries it started, which stops
 * their runner and shard workers and removes their registrations.
 *
 * @param int $signo
 *
 * @return void
 */
function materialize_sig_handler($signo): void {
	global $worker;

	static $handling = false;

	switch ($signo) {
		case SIGTERM:
		case SIGINT:
			if ($handling) {
				return;
			}

			$handling = true;

			if ($worker) {
				cacti_log('WARNING: FlowView Materialization worker is shutting down by signal!', false, 'FLOWVIEW');

				flowview_cancel_requests_in_flight();

				/* the shutdown function must not report this as a failure to finish */
				$GLOBALS['flowview_error_reported'] = true;
			} else {
				cacti_log('WARNING: FlowView Materialization is shutting down by signal!', false, 'FLOWVIEW');

				materialize_stop_child();

				if ($GLOBALS['materialize_current'] > 0) {
					flowview_mq_stop_filter_requests($GLOBALS['materialize_current']);
				}

				materialize_release();
			}

			exit(1);
		default:
			/* ignore all other signals */
	}
}

/**
 * Puts the Filter the runner was working on back in the queue, and gives the
 * lease back, when the runner ends without finishing it, by a signal or an
 * error.  It does nothing the second time it is called.
 *
 * @return void
 */
function materialize_release(): void {
	global $materialize_token, $materialize_current;

	if ($materialize_token === '') {
		return;
	}

	if ($materialize_current > 0) {
		flowview_mq_apply($materialize_current, 'abandon', ['token' => $materialize_token, 'message' => 'The materialization runner was stopped.']);
	}

	flowview_mq_runner_release($materialize_token);

	$materialize_token   = '';
	$materialize_current = 0;
}

/**
 * Says something, on the screen, and also in the Cacti log when the output is
 * not a terminal.  A materialization started from the Filters page, or by the
 * poller, has nowhere to show it otherwise.
 *
 * @param string $text
 *
 * @return void
 */
function materialize_say(string $text): void {
	print $text . PHP_EOL;

	if (!function_exists('posix_isatty') || !posix_isatty(STDOUT)) {
		cacti_log($text, false, 'FLOWVIEW');
	}
}

/**
 * Runs a worker and waits for it, with its output shown as it is written.
 * The worker is kept so a signal can stop it.  It is started directly, not
 * through a shell, so a signal sent to it reaches the worker itself.  While it
 * runs the runner keeps its heartbeat, and stops the worker when its Filter is
 * cancelled, changed or deleted.  The last error the worker prints is kept in
 * $materialize_child_error, to say why it failed.
 *
 * @param array $command The program and its arguments
 *
 * @return int The exit status, 0 on success, MATERIALIZE_CANCELLED when stopped
 */
function materialize_run_command(array $command): int {
	global $materialize_child, $materialize_child_error;

	$materialize_child_error = '';

	$process = proc_open($command, [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes);

	if (!is_resource($process)) {
		return 1;
	}

	stream_set_blocking($pipes[1], false);

	$materialize_child = $process;
	$status            = 1;
	$buffer            = '';

	// kept with the Filter, so the worker can be stopped should this runner be killed outright
	if ($GLOBALS['materialize_current'] > 0) {
		flowview_mq_record_worker($GLOBALS['materialize_current'], $GLOBALS['materialize_token'], (int) proc_get_status($process)['pid']);
	}

	while (true) {
		materialize_relay_output($pipes[1], $buffer);

		$info = proc_get_status($process);

		if (!$info['running']) {
			/* the exit status can only be read the first time it is asked for */
			$status = $info['exitcode'] >= 0 ? $info['exitcode'] : 1;

			break;
		}

		if (materialize_poll()) {
			materialize_stop_child();

			// a worker killed after it did not stop in time leaves its parallel queries running
			flowview_mq_stop_filter_requests($GLOBALS['materialize_current']);

			$materialize_child = null;

			fclose($pipes[1]);
			proc_close($process);

			return MATERIALIZE_CANCELLED;
		}

		usleep(100000);
	}

	materialize_relay_output($pipes[1], $buffer, true);

	$materialize_child = null;

	fclose($pipes[1]);
	proc_close($process);

	return $status;
}

/**
 * Prints what a worker has written so far, a whole line at a time, and keeps
 * the last error it printed in $materialize_child_error.
 *
 * @param resource $pipe   The worker's output
 * @param string   $buffer What was read of a line that is not complete yet
 * @param bool     $final  Whether the worker has ended, so the rest is read
 *
 * @return void
 */
function materialize_relay_output($pipe, string &$buffer, bool $final = false): void {
	if ($final) {
		stream_set_blocking($pipe, true);

		$buffer .= (string) stream_get_contents($pipe);
	} else {
		while (($chunk = fread($pipe, 8192)) !== false && $chunk !== '') {
			$buffer .= $chunk;
		}
	}

	$lines  = explode("\n", $buffer);
	$buffer = $final ? '' : (string) array_pop($lines);

	foreach ($lines as $index => $line) {
		if ($final && $line === '' && $index == cacti_sizeof($lines) - 1) {
			continue;
		}

		print $line . PHP_EOL;

		if (str_starts_with($line, 'ERROR:')) {
			$GLOBALS['materialize_child_error'] = trim(substr($line, 6));
		}
	}
}

/**
 * Stops the worker being run, giving it time to cancel its queries first.
 *
 * @return void
 */
function materialize_stop_child(): void {
	global $materialize_child;

	if (!is_resource($materialize_child)) {
		return;
	}

	proc_terminate($materialize_child, SIGTERM);

	$deadline = microtime(true) + 15;

	while (microtime(true) < $deadline) {
		$info = proc_get_status($materialize_child);

		if (!$info['running']) {
			return;
		}

		usleep(100000);
	}

	proc_terminate($materialize_child, SIGKILL);
}

/**
 * Materializes one query for one NAT mode across the given range.  The query
 * runs through the normal parallel query path, so each partition that is
 * already cached and still accurate is reused instead of being scanned again.
 *
 * @param int    $query_id The FlowView query to run
 * @param string $nat      Either on or off
 * @param int    $start    The Unix start time of the range
 * @param int    $end      The Unix end time of the range
 *
 * @return int The exit status, 0 on success
 */
function materialize_run_worker(int $query_id, string $nat, int $start, int $end): int {
	// A direct worker invocation must not bypass the queue/runner checks.
	$query = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_queries
		WHERE id = ?',
		[$query_id]);
	$errors = flowview_filter_ip_errors(is_array($query) ? $query : []);

	if ($errors) {
		materialize_say(__('Invalid IP address or CIDR in: %s', implode(', ', $errors), 'flowview'));

		return 1;
	}

	$finished = false;

	/* the parallel query ends the process on a timeout, after it has said why */
	register_shutdown_function(function () use (&$finished) {
		if (!$finished) {
			if (empty($GLOBALS['flowview_error_reported'])) {
				print 'ERROR: The materialization ended before it finished.  See the Cacti log for details.' . PHP_EOL;
			}

			exit(1);
		}
	});

	set_request_var('usenat', $nat == 'on' ? 'true' : 'false');

	/* run the shards, even if the same query was run before, as it is the cached shards that are wanted */
	$GLOBALS['flowview_fresh_requests'] = true;
	$GLOBALS['flowview_requests_made']  = [];

	materialize_say(sprintf('Materializing Query:%d NAT:%s', $query_id, $nat));

	$began = microtime(true);

	$data = load_data_for_filter($query_id, $start, $end);

	$finished = true;

	/* only the requests of this worker, as the workers of other filters can run at the same time */
	$made     = array_map('intval', array_values($GLOBALS['flowview_requests_made']));
	$complete = flowview_requests_complete($made);

	// a request whose scans failed is retried as a smaller batch, and its partitions are not cached
	if (!$complete && cacti_sizeof($made)) {
		materialize_say(sprintf('ERROR: Query:%d NAT:%s could not scan all of its partitions.  See the Cacti log for the SQL error.', $query_id, $nat));

		return 1;
	}

	// a report without rows is not returned either, as for partitions without flows, which is not a failure
	if ($data === false && !$complete) {
		materialize_say(sprintf('ERROR: Query:%d NAT:%s did not return a report.  See the Cacti log for details.', $query_id, $nat));

		return 1;
	}

	if ($data === false) {
		materialize_say(sprintf('Query:%d NAT:%s No flows match in these partitions', $query_id, $nat));
	}

	$stats = cacti_sizeof($made) ? flowview_db_fetch_row_prepared('SELECT COUNT(*) AS requests,
		COALESCE(SUM(total_shards), 0) AS shards,
		COALESCE(SUM(cached_shards), 0) AS cached
		FROM parallel_database_query
		WHERE id IN (' . implode(', ', array_fill(0, cacti_sizeof($made), '?')) . ')',
		$made) : [];

	if (cacti_sizeof($stats) && $stats['requests'] > 0) {
		materialize_say(sprintf('Query:%d NAT:%s Partitions:%d AlreadyMaterialized:%d Materialized:%d Time:%0.2f',
			$query_id,
			$nat,
			$stats['shards'],
			$stats['cached'],
			$stats['shards'] - $stats['cached'],
			microtime(true) - $began));
	} else {
		materialize_say(sprintf('Query:%d NAT:%s Already Materialized and Accurate Time:%0.2f', $query_id, $nat, microtime(true) - $began));
	}

	return 0;
}

/**
 * Prints this script's version and copyright banner. Called from
 * display_help() and when invoked with '--version'.
 *
 * @return void
 */
function display_version(): void {
	$version = get_cacti_cli_version();
	print "Cacti FlowView Query Materializer, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Prints the version banner followed by this script's command-line
 * usage summary. Called when invoked with '--help' or with invalid
 * arguments.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print PHP_EOL . 'usage: materialize_queries.php [--query-id=ID[,ID...]] [--partitions=TABLE[,TABLE...]] [--nat=on|off] [--run-queue] [--dry-run] [--status] [--force] [--debug]' . PHP_EOL . PHP_EOL;

	print 'Materializes each FlowView query into the parallel query cache for every' . PHP_EOL;
	print 'flow partition that has rotated, once with NAT on and once with NAT off.' . PHP_EOL;
	print 'The partition still receiving flows is never cached.  Partitions that are' . PHP_EOL;
	print 'already materialized and still accurate are skipped.' . PHP_EOL . PHP_EOL;
	print 'The Filters are queued in plugin_flowview_materialize_queue, as from the Filters page,' . PHP_EOL;
	print 'and one runner at a time materializes them, one Filter after another.  A Filter that is' . PHP_EOL;
	print 'already queued or being materialized is not queued again.  This script works through the' . PHP_EOL;
	print 'queue itself, unless another runner already is, which then runs them.' . PHP_EOL . PHP_EOL;

	print 'Options:' . PHP_EOL;
	print '    --query-id=ID       Only materialize this query, or a comma separated list of them.' . PHP_EOL;
	print '    --partitions=TABLE  Only materialize these partition tables, as the poller does for the' . PHP_EOL;
	print '                        partitions that have rotated.' . PHP_EOL;
	print '    --nat=on|off        Only materialize this NAT mode.' . PHP_EOL;
	print '    --run-queue         Queue nothing, only work through the queue.' . PHP_EOL;
	print '    --dry-run           List what would be materialized and exit.' . PHP_EOL;
	print '    --status            List the queue, the runner, and the parallel queries that are running.' . PHP_EOL;
	print '    --force             Stop a run of the Filters that is working, and queue them again.' . PHP_EOL;
	print '    --debug             Provide some debug output during the run.' . PHP_EOL . PHP_EOL;
}
