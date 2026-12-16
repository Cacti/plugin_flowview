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

/** A job is visible only to its owner while the original mapping still holds. */
final class FlowJobApi {
	use FlowTalkerQuery;

	/**
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $query
	 * @return object{id: string}
	 */
	public static function submit(array $context, array $query): object {
		$plan                 = FlowQueryApi::plan($context, $query, true);
		$query['listener_id'] = $plan['listener_id'];
		$query['exporter']    = $plan['exporter'];

		if ($plan['saved']) {
			$query['revision'] = $plan['saved']['revision'];
		}

		$id                   = bin2hex(random_bytes(16));
		$now                  = time();

		flowview_api_statement("INSERT INTO plugin_flowview_api_jobs
			(id, owner_id, caller, request, status, created, expires) VALUES (?, ?, ?, ?, 'queued', ?, ?)",
			[$id, $context['user_id'], json_encode($context), json_encode($query), $now, $now + 3600]);

		return (object) ['id' => $id];
	}

	/**
	 * @param  array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	private static function owned(array $context, string $id): array {
		$user = flowview_api_user($context);
		$job  = flowview_api_statement('SELECT * FROM plugin_flowview_api_jobs
			WHERE id = ? AND owner_id = ? AND expires > ?', [$id, $user, time()])->fetch(PDO::FETCH_ASSOC);

		if (!$job) {
			throw new RuntimeException('NOT_FOUND');
		}

		$query    = json_decode($job['request'], true);
		$original = json_decode($job['caller'], true);

		if (!is_array($query) || !is_array($original) || ($original['user_id'] ?? null) !== $user) {
			throw new RuntimeException('UNAVAILABLE');
		}

		if (isset($original['poller_id']) && ($context['poller_id'] ?? $original['poller_id']) !== $original['poller_id']) {
			throw new RuntimeException('NOT_FOUND');
		}

		flowview_api_stream($context + $original, $query);
		FlowQueryApi::saved($context + $original, $query);

		return $job;
	}

	/**
	 * @param  array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function getStatus(array $context, string $id): array {
		$job = self::owned($context, $id);

		return ['status' => $job['status'], 'error' => $job['error_code'], 'expires' => (int) $job['expires'],
			'attempts'      => (int) $job['attempts']];
	}

	/**
	 * @param  array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function results(array $context, string $id, int $offset = 0, int $limit = 100): array {
		$job = self::owned($context, $id);

		if ($offset < 0 || $limit < 1 || $limit > 100) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		if ($job['status'] !== 'complete') {
			throw new RuntimeException('NOT_READY');
		}

		$page = json_decode((string) $job['result'], true);

		if (!is_array($page['rows'] ?? null) || !array_key_exists('cursor', $page)) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$page['truncated'] = $page['cursor'] !== null;
		$page['cursor']    = $offset + $limit < count($page['rows']) ? $offset + $limit : null;
		$page['rows']      = array_slice($page['rows'], $offset, $limit);

		return $page;
	}

	/** @param array<string, mixed> $context */
	public static function cancel(array $context, string $id): bool {
		self::owned($context, $id);

		return flowview_api_statement("UPDATE plugin_flowview_api_jobs SET status = 'cancelled'
			WHERE id = ? AND owner_id = ? AND status IN ('queued', 'running')", [$id, $context['user_id']])->rowCount() === 1;
	}

	/**
	 * Claim one job. A worker that outlives its lease cannot replace a later
	 * worker's result or publish a result after the caller cancels.
	 */
	public static function work(): bool {
		$now = time();
		flowview_api_statement('DELETE FROM plugin_flowview_api_jobs WHERE id IN (
			SELECT id FROM (SELECT id FROM plugin_flowview_api_jobs WHERE expires <= ? ORDER BY expires, id LIMIT 100) AS expired
		)', [$now]);
		$ready = "expires > ? AND (status = 'queued' OR (status = 'running' AND lease <= ?))";
		$job   = flowview_api_statement("SELECT * FROM plugin_flowview_api_jobs WHERE $ready ORDER BY created, id LIMIT 1",
			[$now, $now])->fetch(PDO::FETCH_ASSOC);

		if (!$job) {
			return false;
		}

		$attempt = (int) $job['attempts'] + 1;
		$claim   = flowview_api_statement("UPDATE plugin_flowview_api_jobs SET status = 'running', attempts = ?, lease = ?
			WHERE id = ? AND attempts = ? AND $ready", [$attempt, $now + 90, $job['id'], $attempt - 1, $now, $now]);

		if (!$claim->rowCount()) {
			return false;
		}

		$result = null;
		$error  = null;

		try {
			if ($attempt > 2) {
				throw new RuntimeException('TIMEOUT');
			}

			$context = json_decode($job['caller'], true);
			$query   = json_decode($job['request'], true);

			if (($context['user_id'] ?? null) !== (int) $job['owner_id'] || !is_array($query)) {
				throw new RuntimeException('UNAVAILABLE');
			}

			$result  = json_encode(self::execute($context, $query, 0, true), JSON_THROW_ON_ERROR);
			$status  = 'complete';
		} catch (Throwable $failure) {
			$error = in_array($failure->getMessage(), ['TIMEOUT', 'STALE_FILTER', 'NOT_FOUND', 'FORBIDDEN', 'AMBIGUOUS_INTERFACE', 'QUERY_TOO_LARGE'], true)
				? $failure->getMessage() : 'UNAVAILABLE';
			$status = $attempt === 1 && in_array($error, ['UNAVAILABLE', 'TIMEOUT'], true) ? 'queued' : 'failed';
		}

		$published = flowview_api_statement("UPDATE plugin_flowview_api_jobs SET status = ?, error_code = ?, result = ?
			WHERE id = ? AND attempts = ? AND status = 'running' AND expires > ?",
			[$status, $error, $result, $job['id'], $attempt, time()]);

		if ($status === 'complete' && $published->rowCount()) {
			flowview_api_event('flowview_query_completed', $job['id'], (int) $job['owner_id'], (string) $attempt);
		}

		return true;
	}
}
