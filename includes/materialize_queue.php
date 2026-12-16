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
 * The materialization queue.
 *
 * Every request to materialize a Filter, from the Filters page, a Filter that
 * was changed, the poller for the partitions that rotated, or the command
 * line, is recorded in plugin_flowview_materialize_queue, one row per Filter.
 * A Filter that is already queued or running is never queued a second time:
 * the request is merged into the row that is there.  One runner at a time,
 * cli/materialize_queries.php holding the lease in
 * plugin_flowview_materialize_runner, works through the queue one Filter
 * after another, so materializations never stack up and load the database.
 *
 * A row goes through these states:
 *
 *   queued    waiting for the runner
 *   running   the runner is working on it
 *   cancel    the runner was asked to stop it, and stops at its next check
 *   complete, failed, cancelled
 *             the last run ended so; the Filter can be queued again
 *
 * A request for a Filter that is running sets requeue, so the Filter is queued
 * again with next_partitions once the run ends.  A changed Filter is restarted:
 * the run is told to stop and the Filter is queued again under its new
 * settings.  Every change of a row is a compare-and-swap on its revision, so
 * two requests, or a request and the runner, can never overwrite each other.
 *
 * The runner keeps a heartbeat in its lease and in the row it works on.  The
 * poller takes back the lease of a runner whose heartbeat stopped and whose
 * process is gone, and puts the Filter it had back in the queue, failing it
 * after FLOWVIEW_MQ_MAX_ATTEMPTS tries.
 */

if (!defined('FLOWVIEW_MQ_HEARTBEAT')) {
	// the runner refreshes its heartbeat this often
	define('FLOWVIEW_MQ_HEARTBEAT', 15);
	// a runner whose heartbeat is older is looked at, and taken over when its process is gone
	define('FLOWVIEW_MQ_STALE', 300);
	// a runner whose process can not be seen, such as on another host, is only taken over after this long, as a copying ALTER of a partition can take hours
	define('FLOWVIEW_MQ_REMOTE_STALE', 86400);
	// a runner launched this recently is given time to start before another is launched
	define('FLOWVIEW_MQ_LAUNCH_GRACE', 60);
	// a Filter whose runner died this many times is failed rather than retried
	define('FLOWVIEW_MQ_MAX_ATTEMPTS', 3);
	// a change of a queue row is read and tried again this often when other requests keep changing it
	define('FLOWVIEW_MQ_CAS_TRIES', 10);
}

/**
 * flowview_mq_ensure - Create the queue and the runner lease when they do not
 * exist, once per process.  They are created here, as well as on install and
 * upgrade, so a queue request never fails on an install that has not run the
 * upgrade yet.
 *
 * @return void
 */
function flowview_mq_ensure(): void {
	static $done = false;

	if ($done) {
		return;
	}

	$done = true;

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_materialize_queue` (
		`query_id` int(10) unsigned NOT NULL,
		`status` varchar(10) NOT NULL default 'queued',
		`partitions` mediumtext NOT NULL,
		`run_partitions` mediumtext NOT NULL,
		`modes` varchar(10) NOT NULL default '',
		`requeue` tinyint(3) unsigned NOT NULL default '0',
		`next_partitions` mediumtext NOT NULL,
		`next_modes` varchar(10) NOT NULL default '',
		`purge_partitions` mediumtext NOT NULL,
		`reason` varchar(20) NOT NULL default '',
		`requested_by` int(10) unsigned NOT NULL default '0',
		`requested` int(10) unsigned NOT NULL default '0',
		`started` int(10) unsigned NOT NULL default '0',
		`finished` int(10) unsigned NOT NULL default '0',
		`heartbeat` int(10) unsigned NOT NULL default '0',
		`token` varchar(32) NOT NULL default '',
		`pid` int(10) unsigned NOT NULL default '0',
		`host` varchar(64) NOT NULL default '',
		`attempts` int(10) unsigned NOT NULL default '0',
		`message` varchar(255) NOT NULL default '',
		`revision` bigint(20) unsigned NOT NULL default '0',
		PRIMARY KEY (`query_id`),
		KEY `status` (`status`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Plugin Flowview - The Filters queued for materialization, one row each'");

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_materialize_runner` (
		`id` tinyint(3) unsigned NOT NULL,
		`token` varchar(32) NOT NULL default '',
		`pid` int(10) unsigned NOT NULL default '0',
		`host` varchar(64) NOT NULL default '',
		`query_id` int(10) unsigned NOT NULL default '0',
		`started` int(10) unsigned NOT NULL default '0',
		`heartbeat` int(10) unsigned NOT NULL default '0',
		`launched` int(10) unsigned NOT NULL default '0',
		PRIMARY KEY (`id`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Plugin Flowview - The lease of the one materialization runner'");

	flowview_db_execute("INSERT IGNORE INTO plugin_flowview_materialize_runner (id) VALUES (1)");
}

/**
 * flowview_mq_host - The name of this host, as kept with a runner, so its
 * process is only looked for on the host it runs on.
 *
 * @return string
 */
function flowview_mq_host(): string {
	return substr((string) php_uname('n'), 0, 64);
}

/**
 * flowview_mq_decode_set - A set of partitions or NAT modes as it is kept.
 *
 * @param string $value Comma separated, or empty for all of them
 *
 * @return array|null The members, or null for all of them
 */
function flowview_mq_decode_set(string $value): ?array {
	return $value === '' ? null : array_values(array_filter(explode(',', $value), 'strlen'));
}

/**
 * flowview_mq_encode_set - Keep a set of partitions or NAT modes.
 *
 * @param array|null $set The members, or null for all of them
 *
 * @return string
 */
function flowview_mq_encode_set(?array $set): string {
	return $set === null ? '' : implode(',', $set);
}

/**
 * flowview_mq_merge_set - Two sets together.  false is the empty set, null
 * is all of them.  Partitions keep their time order.
 *
 * @param array|false|null $a
 * @param array|false|null $b
 *
 * @return array|false|null
 */
function flowview_mq_merge_set(array|false|null $a, array|false|null $b): array|false|null {
	if ($a === false) {
		return $b;
	}

	if ($b === false) {
		return $a;
	}

	if ($a === null || $b === null) {
		return null;
	}

	$merged = array_values(array_unique(array_merge($a, $b)));

	usort($merged, fn ($x, $y) => strcmp(flowview_partition_sort_key($x) . $x, flowview_partition_sort_key($y) . $y));

	return $merged;
}

/**
 * flowview_mq_covers - Whether a run of $run covers a request for $want.  A
 * run of all partitions that has not worked out which ones yet covers any,
 * as it takes every partition that is cold when it does.
 *
 * @param array|null $want
 * @param array|null $run
 *
 * @return bool
 */
function flowview_mq_covers(?array $want, ?array $run): bool {
	if ($run === null) {
		return true;
	}

	if ($want === null) {
		return false;
	}

	return !cacti_sizeof(array_diff($want, $run));
}

/**
 * flowview_mq_is_active - Whether a queue state is one a Filter can not be
 * queued again in.
 *
 * @param string $status
 *
 * @return bool
 */
function flowview_mq_is_active(string $status): bool {
	return in_array($status, ['queued', 'running', 'cancel'], true);
}

/**
 * flowview_mq_transition - The change an event makes to the queue row of a
 * Filter.  Nothing is read or written here, so every rule of the queue is in
 * one place.
 *
 * Events and their arguments:
 *   request  partitions (array|null), modes (array|null), mode (normal,
 *            followup or restart), reason, user, purge (array): the
 *            partitions whose cache is removed before its next run
 *            normal   queue it, or leave it to a run that covers it
 *            followup also run it again once the current run ends
 *            restart  stop the current run and queue it again, as the
 *                     Filter changed
 *   cancel   message
 *   claim    token, pid, host
 *   resolve  token, partitions: the partitions the run works on
 *   finish   token, result (complete, failed or cancelled), message
 *   abandon  token (optional), message: its runner is gone
 *
 * @param array|null $row   The row, or null when the Filter has none
 * @param string     $event
 * @param array      $args
 * @param int        $now
 *
 * @return array The fields to change, or null for none, and the outcome
 */
function flowview_mq_transition(?array $row, string $event, array $args, int $now): array {
	$status = $row === null ? '' : (string) $row['status'];

	switch ($event) {
		case 'request':
			return flowview_mq_with_purge($row, $args, flowview_mq_request_transition($row, $args, $now));
		case 'cancel':
			$message = substr((string) ($args['message'] ?? ''), 0, 255);

			if ($status == 'queued') {
				return [[
					'status'   => 'cancelled',
					'finished' => $now,
					'message'  => $message,
				], 'cancelled'];
			}

			if ($status == 'running' || ($status == 'cancel' && $row['requeue'])) {
				return [[
					'status'          => 'cancel',
					'requeue'         => 0,
					'next_partitions' => '',
					'next_modes'      => '',
					'message'         => $message,
				], 'cancelling'];
			}

			return [null, $status == 'cancel' ? 'cancelling' : 'idle'];
		case 'claim':
			if ($status != 'queued') {
				return [null, 'busy'];
			}

			return [[
				'status'           => 'running',
				'run_partitions'   => '',
				'purge_partitions' => '',
				'token'            => (string) $args['token'],
				'pid'              => (int) $args['pid'],
				'host'             => substr((string) ($args['host'] ?? ''), 0, 64),
				'started'          => $now,
				'heartbeat'        => $now,
				'finished'         => 0,
				'attempts'         => (int) $row['attempts'] + 1,
				'message'          => '',
			], 'claimed'];
		case 'resolve':
			if (($status != 'running' && $status != 'cancel') || (string) $row['token'] !== (string) $args['token']) {
				return [null, 'stale'];
			}

			return [['run_partitions' => implode(',', $args['partitions'] ?? [])], 'resolved'];
		case 'finish':
		case 'abandon':
			if ($status != 'running' && $status != 'cancel') {
				return [null, 'stale'];
			}

			if (isset($args['token']) && (string) $row['token'] !== (string) $args['token']) {
				return [null, 'stale'];
			}

			$message = substr((string) ($args['message'] ?? ''), 0, 255);

			// a cancelled run keeps the reason it was cancelled for, such as who cancelled it
			if ($message === '' && $status == 'cancel') {
				$message = (string) $row['message'];
			}

			$cleared = [
				'token'     => '',
				'heartbeat' => 0,
				'message'   => $message,
			];

			if ($row['requeue']) {
				$next_p = flowview_mq_decode_set((string) $row['next_partitions']);
				$next_m = flowview_mq_decode_set((string) $row['next_modes']);

				// a run that did not end on its own, or failed, still has its own partitions to do
				if ($event == 'abandon' || ($args['result'] ?? '') == 'failed') {
					$next_p = flowview_mq_merge_set($next_p, flowview_mq_decode_set((string) $row['partitions']));
					$next_m = flowview_mq_merge_set($next_m, flowview_mq_decode_set((string) $row['modes']));
				}

				return [$cleared + [
					'status'          => 'queued',
					'partitions'      => flowview_mq_encode_set($next_p),
					'run_partitions'  => '',
					'modes'           => flowview_mq_encode_set($next_m),
					'requeue'         => 0,
					'next_partitions' => '',
					'next_modes'      => '',
					'requested'       => $now,
					'started'         => 0,
					'finished'        => 0,
					'pid'             => 0,
					'host'            => '',
					'attempts'        => 0,
				], 'requeued'];
			}

			if ($status == 'cancel') {
				return [$cleared + ['status' => 'cancelled', 'finished' => $now], 'cancelled'];
			}

			if ($event == 'finish') {
				$result = in_array($args['result'] ?? '', ['complete', 'failed', 'cancelled'], true) ? $args['result'] : 'failed';

				return [$cleared + ['status' => $result, 'finished' => $now], $result];
			}

			if ((int) $row['attempts'] >= FLOWVIEW_MQ_MAX_ATTEMPTS) {
				return [$cleared + ['status' => 'failed', 'finished' => $now], 'failed'];
			}

			// it is tried again from the start, the partitions it cached are kept and skipped
			return [$cleared + [
				'status'  => 'queued',
				'started' => 0,
				'pid'     => 0,
				'host'    => '',
			], 'retry'];
	}

	return [null, 'unknown'];
}

/**
 * flowview_mq_request_transition - The change a request makes to the queue
 * row of a Filter, see flowview_mq_transition().
 *
 * @param array|null $row
 * @param array      $args
 * @param int        $now
 *
 * @return array The fields to change, or null for none, and the outcome
 */
function flowview_mq_request_transition(?array $row, array $args, int $now): array {
	$status = $row === null ? '' : (string) $row['status'];

		$want_p = $args['partitions'] ?? null;
		$want_m = $args['modes'] ?? null;
		$mode   = $args['mode'] ?? 'normal';
		$reason = substr((string) ($args['reason'] ?? ''), 0, 20);

		if (!flowview_mq_is_active($status)) {
			return [[
				'status'          => 'queued',
				'partitions'      => flowview_mq_encode_set($want_p),
				'run_partitions'  => '',
				'modes'           => flowview_mq_encode_set($want_m),
				'requeue'         => 0,
				'next_partitions' => '',
				'next_modes'      => '',
				'reason'          => $reason,
				'requested_by'    => (int) ($args['user'] ?? 0),
				'requested'       => $now,
				'started'         => 0,
				'finished'        => 0,
				'heartbeat'       => 0,
				'token'           => '',
				'pid'             => 0,
				'host'            => '',
				'attempts'        => 0,
				'message'         => '',
			], 'queued'];
		}

		$run_p = flowview_mq_decode_set((string) $row['partitions']);
		$run_m = flowview_mq_decode_set((string) $row['modes']);

		if ($status == 'queued') {
			// it has not started, so it runs with the settings of the Filter as they are when it does
			$fields = [
				'partitions' => flowview_mq_encode_set(flowview_mq_merge_set($run_p, $want_p)),
				'modes'      => flowview_mq_encode_set(flowview_mq_merge_set($run_m, $want_m)),
			];

			if ($fields['partitions'] === (string) $row['partitions'] && $fields['modes'] === (string) $row['modes']) {
				return [null, 'already_queued'];
			}

			return [$fields, 'already_queued'];
		}

		$prior_p = $row['requeue'] ? flowview_mq_decode_set((string) $row['next_partitions']) : false;
		$prior_m = $row['requeue'] ? flowview_mq_decode_set((string) $row['next_modes']) : false;

		if ($mode == 'restart' || $status == 'cancel') {
			// a run that is stopped for a change has to be done again, one cancelled by a user does not
			$carry = $mode == 'restart' && $status == 'running';

			$next_p = flowview_mq_merge_set(flowview_mq_merge_set($prior_p, $carry ? $run_p : false), $want_p);
			$next_m = flowview_mq_merge_set(flowview_mq_merge_set($prior_m, $carry ? $run_m : false), $want_m);

			return [[
				'status'          => 'cancel',
				'requeue'         => 1,
				'next_partitions' => flowview_mq_encode_set($next_p),
				'next_modes'      => flowview_mq_encode_set($next_m),
				'reason'          => $reason,
			], 'restarting'];
		}

		// a run asked for every partition works on those that were cold when it started, kept in run_partitions
		$resolved = (string) ($row['run_partitions'] ?? '') !== '' ? flowview_mq_decode_set((string) $row['run_partitions']) : $run_p;
		$covered  = $want_p === null ? $run_p === null : flowview_mq_covers($want_p, $resolved);

		if ($mode == 'normal' && $covered && flowview_mq_covers($want_m, $run_m)) {
			return [null, 'already_running'];
		}

		return [[
			'requeue'         => 1,
			'next_partitions' => flowview_mq_encode_set(flowview_mq_merge_set($prior_p, $want_p)),
			'next_modes'      => flowview_mq_encode_set(flowview_mq_merge_set($prior_m, $want_m)),
		], 'followup'];
}

/**
 * flowview_mq_with_purge - Add the partitions whose cache a request wants
 * removed to the row of a Filter.  They are removed when the next run of it
 * starts, once a run that may still be caching them has stopped.
 *
 * @param array|null $row
 * @param array      $args   purge: the partitions
 * @param array      $result The change and outcome of the request
 *
 * @return array The change, with the partitions to remove, and the outcome
 */
function flowview_mq_with_purge(?array $row, array $args, array $result): array {
	[$fields, $outcome] = $result;

	$current = array_filter(explode(',', (string) ($row['purge_partitions'] ?? '')), 'strlen');
	$merged  = implode(',', flowview_mq_merge_set(array_values($current), array_values($args['purge'] ?? [])));

	// a new row is written whole
	if ($row === null || $merged !== implode(',', $current)) {
		$fields = ($fields ?? []) + ['purge_partitions' => $merged];
	}

	return [$fields, $outcome];
}

/**
 * flowview_mq_row - The queue row of a Filter.
 *
 * @param int $query_id
 *
 * @return array|null
 */
function flowview_mq_row(int $query_id): ?array {
	$row = flowview_db_fetch_row_prepared('SELECT *
		FROM plugin_flowview_materialize_queue
		WHERE query_id = ?',
		[$query_id]);

	return is_array($row) && cacti_sizeof($row) ? $row : null;
}

/**
 * flowview_mq_apply - Apply an event to the queue row of a Filter, see
 * flowview_mq_transition().  The row is changed only if no one else changed it
 * since it was read, and read again and retried when someone did.
 *
 * @param int        $query_id
 * @param string     $event
 * @param array      $args
 * @param array|null $before   Set to the row as it was when it was changed
 *
 * @return string The outcome, or conflict when the row kept changing
 */
function flowview_mq_apply(int $query_id, string $event, array $args = [], ?array &$before = null): string {
	flowview_mq_ensure();

	for ($try = 0; $try < FLOWVIEW_MQ_CAS_TRIES; $try++) {
		// another request changed the row since it was read, so they are spread apart before it is read again
		if ($try > 0) {
			usleep(random_int(1000, 20000));
		}

		$row = flowview_mq_row($query_id);

		[$fields, $outcome] = flowview_mq_transition($row, $event, $args, time());

		if ($fields === null) {
			return $outcome;
		}

		if ($row === null) {
			$columns = array_keys($fields);

			flowview_db_execute_prepared('INSERT IGNORE INTO plugin_flowview_materialize_queue
				(query_id, revision, ' . implode(', ', $columns) . ')
				VALUES (?, 1' . str_repeat(', ?', cacti_sizeof($columns)) . ')',
				array_merge([$query_id], array_values($fields)));
		} else {
			$set = [];

			foreach (array_keys($fields) as $column) {
				$set[] = "$column = ?";
			}

			flowview_db_execute_prepared('UPDATE plugin_flowview_materialize_queue
				SET ' . implode(', ', $set) . ', revision = revision + 1
				WHERE query_id = ?
				AND revision = ?',
				array_merge(array_values($fields), [$query_id, $row['revision']]));
		}

		if ((int) flowview_db_affected_rows() == 1) {
			$before = $row;

			return $outcome;
		}
	}

	return 'conflict';
}

/**
 * Read enabled Filter rows, including their saved IP fields.
 * Optional legacy columns are read only when present.
 *
 * @param array|null $ids
 *
 * @return array|null The enabled Filter rows, or null when they can not be read
 */
function flowview_mq_enabled_filter_rows(?array $ids = null): ?array {
	$enabled = flowview_filter_enabled_sql();
	$where   = [];
	$params  = [];

	if ($ids !== null) {
		if (!cacti_sizeof($ids)) {
			return [];
		}

		$where[] = 'id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')';
		$params  = array_values($ids);
	}

	if ($enabled != '') {
		$where[] = $enabled;
	}

	$rows = flowview_db_fetch_assoc_prepared('SELECT *
		FROM plugin_flowview_queries' .
		(cacti_sizeof($where) ? ' WHERE ' . implode(' AND ', $where) : '') . '
		ORDER BY id',
		$params);

	return $rows === false ? null : $rows;
}

/**
 * The enabled Filter ids, including Filters needing configuration repair.
 *
 * @param array|null $ids The requested ids, or null for all enabled Filters
 *
 * @return array|null The enabled ids, or null when they can not be read
 */
function flowview_mq_enabled_filters(?array $ids = null): ?array {
	$rows = flowview_mq_enabled_filter_rows($ids);

	return $rows === null ? null : array_map('intval', array_column($rows, 'id'));
}

/**
 * The enabled Filters that may be materialized, excluding invalid IP fields.
 * This is shared by queue requests and the materializer's dry run.
 *
 * @param array|null $ids         The requested ids, or null for all enabled Filters
 * @param array      $invalid     Set to the enabled ids with invalid IP fields
 * @param bool       $read_failed Whether the enabled Filters could not be read
 *
 * @return array The valid enabled ids
 */
function flowview_mq_valid_filters(?array $ids, array &$invalid, bool &$read_failed = false): array {
	$valid       = [];
	$invalid     = [];
	$rows        = flowview_mq_enabled_filter_rows($ids);
	$read_failed = $rows === null;

	foreach ($rows ?? [] as $filter) {
		if (flowview_filter_ip_errors($filter)) {
			$invalid[] = (int) $filter['id'];
		} else {
			$valid[] = (int) $filter['id'];
		}
	}

	return $valid;
}

/**
 * flowview_materialize_request - Ask for Filters to be materialized.  Each
 * Filter is queued, or the request is merged into the run that has it, and a
 * runner is started when none is working.  Asking again for a Filter that is
 * queued or running starts nothing more.
 *
 * @param array      $query_ids  The Filters, or every enabled one when empty
 * @param array      $partitions The partitions, or every cold one when empty
 * @param string     $mode       normal, followup or restart, see
 *                               flowview_mq_transition()
 * @param string     $reason     Why, as shown on the Filters page
 * @param array|null $modes      The NAT modes, on and off, or null for both
 * @param bool       $dispatch   Whether to start a runner
 * @param array      $purge      The partitions whose cache is removed before
 *                               the next run of each Filter, once a run that
 *                               may still be caching them has stopped
 *
 * @return array The outcome of each Filter, by id: queued, already_queued,
 *               already_running, followup, restarting, invalid for invalid IP fields,
 *               conflict for a failed read or concurrent change, or disabled
 *               for one that does not exist or is disabled
 */
function flowview_materialize_request(array $query_ids = [], array $partitions = [], string $mode = 'normal', string $reason = 'user', ?array $modes = null, bool $dispatch = true, array $purge = []): array {
	$ids = array_values(array_unique(array_filter(array_map('intval', $query_ids), fn ($id) => $id > 0)));

	if (cacti_sizeof($query_ids) && !cacti_sizeof($ids)) {
		return [];
	}

	$invalid     = [];
	$read_failed = false;
	$enabled     = flowview_mq_valid_filters(cacti_sizeof($ids) ? $ids : null, $invalid, $read_failed);

	// A failed read must leave legacy queue entries in settings for the next poller cycle.
	if ($read_failed) {
		return array_fill_keys($ids, 'conflict');
	}

	$outcomes = array_fill_keys($invalid, 'invalid');

	foreach ($ids as $id) {
		if (!isset($outcomes[$id]) && !in_array($id, $enabled, true)) {
			$outcomes[$id] = 'disabled';
		}
	}

	$partitions = array_values(array_filter($partitions, fn ($table) => flowview_partition_sort_key((string) $table) !== ''));

	$args = [
		'partitions' => cacti_sizeof($partitions) ? flowview_mq_merge_set([], $partitions) : null,
		'modes'      => $modes === null ? null : array_values(array_intersect(['on', 'off'], $modes)),
		'mode'       => $mode,
		'reason'     => $reason,
		'user'       => (int) ($_SESSION['sess_user_id'] ?? 0),
		'purge'      => array_values(array_filter($purge, fn ($table) => flowview_partition_sort_key((string) $table) !== '')),
	];

	foreach ($enabled as $id) {
		$outcomes[$id] = flowview_mq_apply($id, 'request', $args);
	}

	ksort($outcomes);

	if ($dispatch && cacti_sizeof(array_intersect($outcomes, ['queued', 'already_queued', 'followup', 'restarting']))) {
		flowview_mq_dispatch();
	}

	return $outcomes;
}

/**
 * flowview_materialize_cancel - Cancel the materialization of Filters.  A
 * queued one is taken off the queue, a running one is stopped by the runner at
 * its next check, and neither runs again until it is asked for.
 *
 * @param array  $query_ids
 * @param string $message   Why, as shown on the Filters page
 *
 * @return array The outcome of each Filter, by id: cancelled, cancelling or idle
 */
function flowview_materialize_cancel(array $query_ids, string $message = ''): array {
	$outcomes = [];

	foreach (array_unique(array_filter(array_map('intval', $query_ids), fn ($id) => $id > 0)) as $id) {
		$outcomes[$id] = flowview_mq_apply($id, 'cancel', ['message' => $message]);
	}

	return $outcomes;
}

/**
 * flowview_materialize_forget - Remove the queue rows of Filters that were
 * deleted.  A runner working on one sees its row is gone and stops.
 *
 * @param array $query_ids
 *
 * @return void
 */
function flowview_materialize_forget(array $query_ids): void {
	$ids = array_values(array_unique(array_filter(array_map('intval', $query_ids), fn ($id) => $id > 0)));

	if (!cacti_sizeof($ids)) {
		return;
	}

	flowview_mq_ensure();

	flowview_db_execute_prepared('DELETE FROM plugin_flowview_materialize_queue
		WHERE query_id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')',
		$ids);
}

/**
 * flowview_mq_rows - Every queue row, by Filter id.
 *
 * @return array
 */
function flowview_mq_rows(): array {
	flowview_mq_ensure();

	$rows = flowview_db_fetch_assoc('SELECT *
		FROM plugin_flowview_materialize_queue
		ORDER BY query_id');

	return is_array($rows) ? array_column($rows, null, 'query_id') : [];
}

/**
 * flowview_mq_state - What the Filters page shows of a queue row.
 *
 * @param array|null $row
 *
 * @return string queued, running, restarting, cancelling, failed, cancelled,
 *                complete, or empty when it has never been queued
 */
function flowview_mq_state(?array $row): string {
	if ($row === null) {
		return '';
	}

	if ($row['status'] == 'cancel') {
		return $row['requeue'] ? 'restarting' : 'cancelling';
	}

	return (string) $row['status'];
}

/**
 * flowview_pid_state - Whether a process is running a script, from this
 * host.  It is alive when its command line names the script, dead when it does
 * not or there is no such process, and unknown when that can not be told.
 *
 * Cacti's cacti_process_still_running() is not used, as it compares the
 * process with the one calling it, and so reports every other script's
 * process as gone.
 *
 * @param int    $pid
 * @param string $script The script the process runs, such as
 *                       materialize_queries.php
 *
 * @return string alive, dead or unknown
 */
function flowview_pid_state(int $pid, string $script = ''): string {
	if ($pid <= 0) {
		return 'dead';
	}

	$proc    = '/proc/' . $pid . '/cmdline';
	$cmdline = is_readable($proc) ? @file_get_contents($proc) : false;

	if ($cmdline !== false && $cmdline !== '') {
		return $script === '' || str_contains($cmdline, $script) ? 'alive' : 'dead';
	}

	if (function_exists('posix_kill') && posix_kill($pid, 0)) {
		return 'alive';
	}

	// only no such process proves it is gone, another user's process can not be signalled, and without posix nothing can be told
	$esrch = defined('SOCKET_ESRCH') ? SOCKET_ESRCH : 3;

	return function_exists('posix_get_last_error') && posix_get_last_error() === $esrch ? 'dead' : 'unknown';
}

/**
 * flowview_mq_runner - The lease of the runner.
 *
 * @return array
 */
function flowview_mq_runner(): array {
	flowview_mq_ensure();

	$row = flowview_db_fetch_row('SELECT *
		FROM plugin_flowview_materialize_runner
		WHERE id = 1');

	return is_array($row) && cacti_sizeof($row) ? $row : ['token' => '', 'pid' => 0, 'host' => '', 'query_id' => 0, 'started' => 0, 'heartbeat' => 0, 'launched' => 0];
}

/**
 * flowview_mq_runner_alive - Whether the runner of a lease is still working.
 * A recent heartbeat says so.  Without one, a runner on this host is alive while
 * its process is, however long it has not beaten, as a long ALTER TABLE keeps it
 * from beating.  One whose process can not be seen, as it is on another host or
 * can not be told, is given FLOWVIEW_MQ_REMOTE_STALE.
 *
 * @param array $runner The lease
 * @param int   $now
 *
 * @return bool
 */
function flowview_mq_runner_alive(array $runner, int $now): bool {
	if ((string) $runner['token'] === '') {
		return false;
	}

	$age = $now - (int) $runner['heartbeat'];

	if ($age < FLOWVIEW_MQ_STALE) {
		return true;
	}

	$state = (string) $runner['host'] === flowview_mq_host() ? flowview_pid_state((int) $runner['pid'], 'materialize_queries.php') : 'unknown';

	if ($state != 'unknown') {
		return $state == 'alive';
	}

	return $age < FLOWVIEW_MQ_REMOTE_STALE;
}

/**
 * flowview_mq_runner_acquire - Take the lease of the runner, when no other
 * runner is working.
 *
 * @param string $token This runner
 *
 * @return bool Whether this runner holds it
 */
function flowview_mq_runner_acquire(string $token): bool {
	$runner = flowview_mq_runner();
	$now    = time();

	if ((string) $runner['token'] === $token) {
		return true;
	}

	if (flowview_mq_runner_alive($runner, $now)) {
		return false;
	}

	flowview_db_execute_prepared('UPDATE plugin_flowview_materialize_runner
		SET token = ?, pid = ?, host = ?, query_id = 0, started = ?, heartbeat = ?
		WHERE id = 1
		AND token = ?
		AND heartbeat = ?',
		[$token, (int) getmypid(), flowview_mq_host(), $now, $now, (string) $runner['token'], (int) $runner['heartbeat']]);

	return (int) flowview_db_affected_rows() == 1;
}

/**
 * flowview_mq_runner_heartbeat - Say the runner is still working, on the
 * Filter it is working on.
 *
 * @param string $token
 * @param int    $query_id
 *
 * @return void
 */
function flowview_mq_runner_heartbeat(string $token, int $query_id): void {
	$now = time();

	flowview_db_execute_prepared('UPDATE plugin_flowview_materialize_runner
		SET heartbeat = ?, query_id = ?
		WHERE id = 1
		AND token = ?',
		[$now, $query_id, $token]);

	if ($query_id > 0) {
		flowview_db_execute_prepared('UPDATE plugin_flowview_materialize_queue
			SET heartbeat = ?
			WHERE query_id = ?
			AND token = ?',
			[$now, $query_id, $token]);
	}
}

/**
 * flowview_mq_record_worker - Keep the process of the worker the runner
 * started for a Filter, so the worker can be stopped when the runner is killed
 * outright and it lives on.
 *
 * @param int    $query_id
 * @param string $token    The runner
 * @param int    $pid      The worker
 *
 * @return void
 */
function flowview_mq_record_worker(int $query_id, string $token, int $pid): void {
	flowview_db_execute_prepared('UPDATE plugin_flowview_materialize_queue
		SET pid = ?
		WHERE query_id = ?
		AND token = ?',
		[$pid, $query_id, $token]);
}

/**
 * flowview_mq_runner_release - Give the lease back.
 *
 * @param string $token
 *
 * @return void
 */
function flowview_mq_runner_release(string $token): void {
	flowview_db_execute_prepared('UPDATE plugin_flowview_materialize_runner
		SET token = \'\', pid = 0, query_id = 0, heartbeat = 0
		WHERE id = 1
		AND token = ?',
		[$token]);
}

/**
 * flowview_mq_queued_count - How many Filters wait for the runner.
 *
 * @return int
 */
function flowview_mq_queued_count(): int {
	flowview_mq_ensure();

	return (int) flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_flowview_materialize_queue
		WHERE status = ?',
		['queued']);
}

/**
 * flowview_mq_dispatch - Start a runner in the background when Filters are
 * queued and no runner is working, or was started just now.  Two callers that
 * get here together start one runner between them.
 *
 * @return bool Whether one was started
 */
function flowview_mq_dispatch(): bool {
	global $config;

	if (flowview_mq_queued_count() < 1) {
		return false;
	}

	$runner = flowview_mq_runner();
	$now    = time();

	if (flowview_mq_runner_alive($runner, $now) || (int) $runner['launched'] > $now - FLOWVIEW_MQ_LAUNCH_GRACE) {
		return false;
	}

	$php = trim((string) read_config_option('path_php_binary'));

	// exec_background() starts nothing without the binary, so the queue would never be worked through
	if ($php == '' || !file_exists($php)) {
		cacti_log('WARNING: FlowView Filters are queued for materialization, but no runner can be started, as the PHP Binary Path under Settings > Paths is not set or does not exist', false, 'FLOWVIEW');

		return false;
	}

	flowview_db_execute_prepared('UPDATE plugin_flowview_materialize_runner
		SET launched = ?
		WHERE id = 1
		AND launched = ?',
		[$now, (int) $runner['launched']]);

	if ((int) flowview_db_affected_rows() != 1) {
		return false;
	}

	exec_background($php, cacti_escapeshellarg($config['base_path'] . '/plugins/flowview/cli/materialize_queries.php') . ' --run-queue');

	return true;
}

/**
 * flowview_mq_claim_next - Take the Filter that has waited longest.
 *
 * @param string $token The runner
 *
 * @return array|null Its row, with the partitions whose cache it has to remove
 *                    before it runs, or null when nothing is queued
 */
function flowview_mq_claim_next(string $token): ?array {
	for ($try = 0; $try < 10; $try++) {
		$id = (int) flowview_db_fetch_cell_prepared('SELECT query_id
			FROM plugin_flowview_materialize_queue
			WHERE status = ?
			ORDER BY requested, query_id
			LIMIT 1',
			['queued']);

		if ($id < 1) {
			return null;
		}

		$before = null;

		if (flowview_mq_apply($id, 'claim', ['token' => $token, 'pid' => (int) getmypid(), 'host' => flowview_mq_host()], $before) == 'claimed') {
			return array_merge((array) flowview_mq_row($id), ['purge_partitions' => (string) ($before['purge_partitions'] ?? '')]);
		}
	}

	return null;
}

/**
 * flowview_mq_should_stop - Whether the runner has to stop working on a
 * Filter: it was cancelled, changed, deleted, or taken over.
 *
 * @param int    $query_id
 * @param string $token
 *
 * @return bool
 */
function flowview_mq_should_stop(int $query_id, string $token): bool {
	$row = flowview_db_fetch_row_prepared('SELECT status, token
		FROM plugin_flowview_materialize_queue
		WHERE query_id = ?',
		[$query_id]);

	return !is_array($row) || !cacti_sizeof($row) || (string) $row['token'] !== $token || $row['status'] == 'cancel';
}

/**
 * flowview_get_materializing_filters - The Filters the runner is working on.
 *
 * @return array The Filter ids
 */
function flowview_get_materializing_filters(): array {
	flowview_mq_ensure();

	return array_map('intval', array_column(flowview_db_fetch_assoc_prepared('SELECT query_id
		FROM plugin_flowview_materialize_queue
		WHERE status IN (?, ?)
		ORDER BY query_id',
		['running', 'cancel']) ?: [], 'query_id'));
}

/**
 * flowview_materialize_reap - Called every poller cycle.  Takes back the lease
 * of a runner that is gone and puts the Filters it had back in the queue,
 * removes the rows of Filters that were deleted, cancels the Filters that were
 * disabled, moves what the earlier releases queued in the settings table into
 * the queue, and starts a runner when Filters are queued.
 *
 * @return array How many runs were taken back and Filters cancelled
 */
function flowview_materialize_reap(): array {
	flowview_mq_ensure();

	$now      = time();
	$runner   = flowview_mq_runner();
	$alive    = flowview_mq_runner_alive($runner, $now);
	$reclaimed = 0;
	$cancelled = 0;

	if (!$alive && (string) $runner['token'] !== '') {
		cacti_log(sprintf('WARNING: FlowView materialization runner PID %d on %s stopped without finishing, its Filter is queued again', $runner['pid'], $runner['host']), false, 'FLOWVIEW');

		flowview_mq_runner_release((string) $runner['token']);
	}

	foreach (flowview_db_fetch_assoc_prepared('SELECT query_id, token, pid, host, heartbeat
		FROM plugin_flowview_materialize_queue
		WHERE status IN (?, ?)',
		['running', 'cancel']) ?: [] as $row) {
		// read again after the row, as a runner takes the lease before it claims, so a claim made since is never taken for an old one
		$lease = flowview_mq_runner();

		if ((flowview_mq_runner_alive($lease, $now) && (string) $row['token'] === (string) $lease['token']) || $now - (int) ($row['heartbeat'] ?? 0) < FLOWVIEW_MQ_STALE) {
			continue;
		}

		// the worker of a runner that was killed outright lives on, so it is stopped before the Filter is run again
		if ((string) $row['host'] === flowview_mq_host() && flowview_pid_state((int) $row['pid'], "materialize_queries.php\0--worker") == 'alive') {
			cacti_log(sprintf('WARNING: FlowView materialization worker PID %d of Query %d outlived its runner, stopping it', $row['pid'], $row['query_id']), false, 'FLOWVIEW');

			flowview_signal_process((int) $row['pid'], 'SIGTERM');

			continue;
		}

		// the parallel queries of a worker that was killed outright keep running in their own processes
		flowview_mq_stop_filter_requests((int) $row['query_id']);

		$outcome = flowview_mq_apply((int) $row['query_id'], 'abandon', ['token' => (string) $row['token'], 'message' => __('The materialization stopped without finishing.', 'flowview')]);

		$reclaimed += in_array($outcome, ['retry', 'requeued', 'failed', 'cancelled'], true) ? 1 : 0;
	}

	flowview_db_execute('DELETE FROM plugin_flowview_materialize_queue
		WHERE query_id NOT IN (SELECT id FROM plugin_flowview_queries)');

	$active = array_map('intval', array_column(flowview_db_fetch_assoc_prepared('SELECT query_id
		FROM plugin_flowview_materialize_queue
		WHERE status IN (?, ?, ?)',
		['queued', 'running', 'cancel']) ?: [], 'query_id'));

	$enabled = cacti_sizeof($active) ? flowview_mq_enabled_filters($active) : null;

	// when the Filters can not be read, none is known to be disabled, so nothing is cancelled
	if ($enabled !== null) {
		$disabled = array_diff($active, $enabled);

		foreach (flowview_materialize_cancel($disabled, __('The Filter was disabled.', 'flowview')) as $outcome) {
			$cancelled += $outcome != 'idle' ? 1 : 0;
		}
	}

	flowview_mq_migrate_settings_queue();

	flowview_mq_dispatch();

	return ['reclaimed' => $reclaimed, 'cancelled' => $cancelled];
}

/**
 * flowview_mq_stop_filter_requests - Stop the parallel queries a
 * materialization of a Filter left running.  They run in processes of their
 * own, so they live on when the worker that started them is killed outright.
 * A materialization runs as no user, so a report a user runs of the same
 * Filter is left alone.
 *
 * @param int $query_id The Filter
 *
 * @return array The requests stopped
 */
function flowview_mq_stop_filter_requests(int $query_id): array {
	$running = flowview_get_running_requests();

	if (!cacti_sizeof($running)) {
		return [];
	}

	$md5sums = [$query_id => flowview_get_filter_md5sums($query_id)];
	$mine    = [];

	foreach ($running as $id => $md5sum) {
		if ($md5sum !== '' && cacti_sizeof(flowview_find_request_filters($md5sums, $md5sum))) {
			$mine[] = (int) $id;
		}
	}

	if (!cacti_sizeof($mine)) {
		return [];
	}

	$stopped = array_map('intval', array_column(flowview_db_fetch_assoc_prepared('SELECT id
		FROM parallel_database_query
		WHERE user_id = 0
		AND id IN (' . implode(', ', array_fill(0, cacti_sizeof($mine), '?')) . ')',
		$mine) ?: [], 'id'));

	foreach ($stopped as $id) {
		parallel_database_query_cleanup($id, true);
	}

	return $stopped;
}

/**
 * flowview_mq_retire_legacy_runs - Stop the materializations an earlier
 * release started, which registered each Filter as materialize in the process
 * table and know nothing of the queue, and remove their registrations.  Their
 * SIGTERM handler stops their workers and parallel queries.  The Filters they
 * had are queued again, so they are run by the queue.
 *
 * @return array The Filters they had
 */
function flowview_mq_retire_legacy_runs(): array {
	$rows = db_fetch_assoc_prepared('SELECT id, pid, taskid
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?',
		['flowview', 'materialize']);

	$filters = [];

	foreach (is_array($rows) ? $rows : [] as $row) {
		if (flowview_pid_state((int) $row['pid'], 'materialize_queries.php') == 'alive') {
			flowview_signal_process((int) $row['pid'], 'SIGTERM');
		}

		db_execute_prepared('DELETE FROM processes
			WHERE id = ?',
			[$row['id']]);

		if ((int) $row['taskid'] > 0) {
			$filters[] = (int) $row['taskid'];
		}
	}

	$filters = array_values(array_unique($filters));

	if (cacti_sizeof($filters)) {
		cacti_log(sprintf('NOTE: Stopped the materialization of Filter(s) %s an earlier release started, they are queued again', implode(', ', $filters)), false, 'FLOWVIEW');

		flowview_materialize_request($filters, [], 'normal', 'upgrade', null, false);
	}

	return $filters;
}

/**
 * flowview_mq_migrate_settings_queue - Move the Filters that an earlier
 * release queued for a fresh materialization in the settings table into the
 * queue.  They were queued as their settings changed, so they are restarted.
 *
 * @return array The Filter ids moved
 */
function flowview_mq_migrate_settings_queue(): array {
	$rows = db_fetch_assoc_prepared('SELECT name, value
		FROM settings
		WHERE name LIKE ?',
		['flowview\_rematerialize\_queue\_%']);

	$ids = [];

	foreach (is_array($rows) ? $rows : [] as $row) {
		// the LIKE is not case sensitive, the names are
		if (strncmp($row['name'], 'flowview_rematerialize_queue_', 29) !== 0) {
			continue;
		}

		$id = (int) substr($row['name'], 29);

		// the entry is removed only once the queue has it, so a failure keeps it for the next cycle
		$outcome = $id > 0 ? (flowview_materialize_request([$id], [], 'restart', 'changed', null, false)[$id] ?? 'disabled') : 'disabled';

		if ($outcome == 'conflict') {
			continue;
		}

		if ($outcome != 'disabled') {
			$ids[] = $id;
		}

		db_execute_prepared('DELETE FROM settings
			WHERE name = ?
			AND value = ?',
			[$row['name'], $row['value']]);
	}

	return $ids;
}
