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

require_once(__DIR__ . '/functions.php');
require_once(__DIR__ . '/database.php');
require_once(__DIR__ . '/nbar_common.php');

/**
 * Read the traffic of one device interface from the collected flows.
 *
 * The class checks the account you pass: it must be enabled, hold the NetFlow
 * User realm and be allowed to view the device. Call flowview_connect() first.
 * Nothing is stored and no Query Service is needed.
 *
 * No method throws for a problem a caller can meet. The result's $error is null
 * on success, or one of these codes:
 *
 * - invalid_request:     an ID, the window or an option is not usable
 * - access_denied:       the account is missing, disabled or has no NetFlow User
 *                        realm, or Cacti authentication is off
 * - not_found:           the device does not exist, the user may not view it, or
 *                        FlowView has no stream from it that matches listener_id
 *                        and exporter
 * - ambiguous_interface: the device has more than one stream, or more than one
 *                        engine uses this interface number; choose one with
 *                        listener_id, exporter, engine_type or engine_id
 * - query_too_large:     the window is longer than MAX_SECONDS or touches more
 *                        than MAX_PARTITIONS partitions
 * - timeout:             the queries took longer than TIMEOUT seconds
 * - read_failed:         a query failed; the Cacti log has the details
 */
final class FlowviewQuery {
	/** The longest window, in seconds. */
	public const MAX_SECONDS = 3600;

	/** The most raw flow partitions one query reads. */
	public const MAX_PARTITIONS = 3;

	/** The most talkers one query returns. */
	public const MAX_LIMIT = 100;

	/** About how long one call may spend in the FlowView database, in seconds. */
	public const TIMEOUT = 5;

	/**
	 * Find the addresses that moved the most bytes through an interface.
	 *
	 * Counts the flows whose End Time is in the window, like a report with the
	 * End Time range type, and orders ties by address like the Source IP and Destination IP reports.
	 *
	 * @param int    $user_id   The account whose permissions apply.
	 * @param int    $device_id The Cacti device that exports the flows.
	 * @param int    $if_index  The SNMP index of the interface.
	 * @param string $direction ingress for flows that entered the interface, egress for flows that left it.
	 * @param int    $since     First Unix time to include.
	 * @param int    $until     Last Unix time to include, at most MAX_SECONDS later.
	 * @param array  $options   Any of these:
	 *                          - group_by: source_ip (the default) or destination_ip
	 *                          - limit: 1 to MAX_LIMIT, 10 by default
	 *                          - listener_id: the FlowView listener that receives the flows
	 *                          - exporter: the address that sends the flows
	 *                          - engine_type: the type of the engine within the exporter
	 *                          - engine_id: the number of the engine, which another type can use too
	 *
	 * @return FlowviewTopTalkersResult
	 */
	public static function topTalkers(int $user_id, int $device_id, int $if_index, string $direction, int $since, int $until, array $options = []): FlowviewTopTalkersResult {
		$deadline = microtime(true) + self::TIMEOUT;
		$options += ['group_by' => 'source_ip', 'limit' => 10, 'listener_id' => null, 'exporter' => null, 'engine_type' => null, 'engine_id' => null];

		if ($user_id < 1 || $device_id < 1 || $if_index < 1 || !in_array($direction, ['ingress', 'egress'], true)
			|| $since < 0 || $until <= $since || $until > 253402300799 || !self::areOptionsValid($options)) {
			return new FlowviewTopTalkersResult(error: 'invalid_request');
		}

		if ($until - $since > self::MAX_SECONDS) {
			return new FlowviewTopTalkersResult(error: 'query_too_large');
		}

		if (!self::canViewFlows($user_id)) {
			return new FlowviewTopTalkersResult(error: 'access_denied');
		}

		if (!is_device_allowed($device_id, $user_id)) {
			return new FlowviewTopTalkersResult(error: 'not_found');
		}

		$stream = self::findStream($device_id, $options['listener_id'], $options['exporter'], $deadline);

		if (is_string($stream)) {
			return new FlowviewTopTalkersResult(error: $stream);
		}

		$partitions = self::findPartitions($since, $until, $deadline);

		if (is_string($partitions)) {
			return new FlowviewTopTalkersResult(error: $partitions);
		}

		if (!$partitions['tables']) {
			return new FlowviewTopTalkersResult([], $partitions['missing']);
		}

		$address   = $options['group_by'] === 'source_ip' ? 'src_addr' : 'dst_addr';
		$interface = $direction           === 'ingress' ? 'src_if' : 'dst_if';
		$parts     = [];
		$params    = [];

		foreach ($partitions['tables'] as $table) {
			$part = "SELECT $address AS address, bytes, packets, flows, sampling_interval, engine_type, engine_id
				FROM `$table`
				WHERE listener_id = ? AND ex_addr = ? AND $interface = ? AND ";
			array_push($params, $stream['device_id'], $stream['ex_addr'], $if_index);
			$part .= get_date_filter('', $params, $since, $until, 2);

			foreach (['engine_type', 'engine_id'] as $engine) {
				if ($options[$engine] !== null) {
					$part .= " AND $engine = ?";
					$params[] = $options[$engine];
				}
			}

			$parts[] = $part;
		}

		// Rank after merging the partitions, because a LIMIT on each could lose the busiest address. The
		// window functions see every address, so a second engine is found even when its traffic is below the limit.
		$rows = self::read('SELECT address, SUM(bytes) AS bytes, SUM(packets) AS packets, SUM(flows) AS flow_count,
			MIN(COALESCE(sampling_interval, 0)) AS lowest_sampling, MAX(COALESCE(sampling_interval, 0)) AS highest_sampling,
			MIN(MIN(COALESCE(engine_type, 0))) OVER () AS first_type, MAX(MAX(COALESCE(engine_type, 0))) OVER () AS last_type,
			MIN(MIN(COALESCE(engine_id, 0))) OVER () AS first_engine, MAX(MAX(COALESCE(engine_id, 0))) OVER () AS last_engine
			FROM (' . implode(' UNION ALL ', $parts) . ') AS flow_rows
			GROUP BY address
			ORDER BY bytes DESC, address
			LIMIT ' . $options['limit'], $params, $deadline);

		if (is_string($rows)) {
			return new FlowviewTopTalkersResult(error: $rows);
		}

		if ($rows && ($rows[0]['first_type'] != $rows[0]['last_type'] || $rows[0]['first_engine'] != $rows[0]['last_engine'])) {
			return new FlowviewTopTalkersResult(error: 'ambiguous_interface');
		}

		$talkers = [];

		foreach ($rows as $row) {
			$sampling = match (true) {
				$row['lowest_sampling'] != $row['highest_sampling'] => 'mixed',
				$row['lowest_sampling'] > 0                         => 'known',
				default                                             => 'unknown'
			};

			$talkers[] = [
				// A flow without a usable address is still traffic, so it keeps its place with a null.
				'ip'                => in_array(strlen((string) $row['address']), [4, 16], true) ? inet_ntop($row['address']) : null,
				'bytes'             => (int) $row['bytes'],
				'packets'           => (int) $row['packets'],
				'flows'             => (int) $row['flow_count'],
				'sampling'          => $sampling,
				'sampling_interval' => $sampling === 'known' ? (int) $row['lowest_sampling'] : null
			];
		}

		return new FlowviewTopTalkersResult($talkers, $partitions['missing']);
	}

	/**
	 * Check the options of topTalkers().
	 *
	 * @param array $options The options, with every key filled in.
	 *
	 * @return bool
	 */
	private static function areOptionsValid(array $options): bool {
		return count($options) === 6
			&& in_array($options['group_by'], ['source_ip', 'destination_ip'], true)
			&& is_int($options['limit']) && $options['limit'] >= 1 && $options['limit'] <= self::MAX_LIMIT
			&& ($options['listener_id'] === null || (is_int($options['listener_id']) && $options['listener_id'] > 0))
			&& ($options['exporter'] === null || (is_string($options['exporter']) && filter_var($options['exporter'], FILTER_VALIDATE_IP)))
			&& ($options['engine_type'] === null || (is_int($options['engine_type']) && $options['engine_type'] >= 0))
			&& ($options['engine_id'] === null || (is_int($options['engine_id']) && $options['engine_id'] >= 0));
	}

	/**
	 * Check that an account is enabled and holds the NetFlow User realm.
	 *
	 * @param int $user_id The account.
	 *
	 * @return bool
	 */
	private static function canViewFlows(int $user_id): bool {
		// Cacti allows every realm when authentication is off.
		if (!(int) read_config_option('auth_method')) {
			return false;
		}

		// Cacti keeps a disabled account's realms, so check the account too.
		if (!db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id = ? AND enabled = 'on'", [$user_id])) {
			return false;
		}

		$realm = (int) db_fetch_cell_prepared("SELECT id
			FROM plugin_realms
			WHERE plugin = 'flowview'
			AND file = 'flowview.php'");

		return $realm > 0 && is_realm_allowed($realm + 100, $user_id);
	}

	/**
	 * Find the listener and exporter address that a device's flows arrive on.
	 *
	 * @param int         $device_id   The Cacti device, stored as host_id. FlowView's device_id is a listener.
	 * @param int|null    $listener_id Only this listener, or null for any.
	 * @param string|null $exporter    Only this address, or null for any.
	 * @param float       $deadline    The time to stop.
	 *
	 * @return array|string The stream's device_id and ex_addr, or an error code.
	 */
	private static function findStream(int $device_id, ?int $listener_id, ?string $exporter, float $deadline): array|string {
		$sql    = 'SELECT DISTINCT device_id, ex_addr FROM plugin_flowview_device_streams WHERE host_id = ?';
		$params = [$device_id];

		if ($listener_id !== null) {
			$sql .= ' AND device_id = ?';
			$params[] = $listener_id;
		}

		if ($exporter !== null) {
			$sql .= ' AND ex_addr = ?';
			$params[] = $exporter;
		}

		$streams = self::read($sql . ' LIMIT 2', $params, $deadline);

		if (is_string($streams)) {
			return $streams;
		}

		return match (count($streams)) {
			0       => 'not_found',
			1       => $streams[0],
			default => 'ambiguous_interface'
		};
	}

	/**
	 * Find the raw partitions that cover a window.
	 *
	 * @param int   $since    First Unix time.
	 * @param int   $until    Last Unix time.
	 * @param float $deadline The time to stop.
	 *
	 * @return array|string The tables and the missing partition suffixes, or an error code.
	 */
	private static function findPartitions(int $since, int $until, float $deadline): array|string {
		$prefix = 'plugin_flowview_raw_';
		$hours  = [];

		// Step from one local hour to the next, also where the UTC offset has minutes.
		for ($time = $since; $time <= $until; $time += 3600 - (int) date('i', $time) * 60 - (int) date('s', $time)) {
			$day                              = date('Y', $time) . sprintf('%03d', date('z', $time));
			$hours[$day . date('H', $time)]   = $day;
		}

		// Look for both kinds, because the partition setting can change within the window.
		$names = [];

		foreach ($hours as $hour => $day) {
			$names[$prefix . $day]  = true;
			$names[$prefix . $hour] = true;
		}

		$rows = self::read('SELECT TABLE_NAME AS name FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME IN (' . implode(',', array_fill(0, count($names), '?')) . ')
			ORDER BY TABLE_NAME', array_keys($names), $deadline);

		if (is_string($rows)) {
			return $rows;
		}

		$tables = array_column($rows, 'name');

		if (count($tables) > self::MAX_PARTITIONS) {
			return 'query_too_large';
		}

		$hourly  = (int) read_config_option('flowview_partition') !== 0;
		$missing = [];

		foreach ($hours as $hour => $day) {
			if (!in_array($prefix . $day, $tables, true) && !in_array($prefix . $hour, $tables, true)) {
				$missing[] = (string) ($hourly ? $hour : $day);
			}
		}

		return ['tables' => $tables, 'missing' => array_values(array_unique($missing))];
	}

	/**
	 * Run one SELECT in the FlowView database, stopped by the server when the time is up.
	 *
	 * @param string $sql      The statement, which starts with SELECT.
	 * @param array  $params   Its parameters.
	 * @param float  $deadline The time to stop.
	 *
	 * @return array|string The rows, or an error code.
	 */
	private static function read(string $sql, array $params, float $deadline): array|string {
		$seconds = (int) ceil($deadline - microtime(true));

		if ($seconds < 1) {
			return 'timeout';
		}

		$sql = fv_nbar_bounded_select($sql, $seconds);

		if ($sql === null) {
			cacti_log('ERROR: FlowView cannot limit the time of a query on this database server, so it did not run it', false, 'FLOWVIEW');

			return 'read_failed';
		}

		$rows = flowview_db_fetch_assoc_prepared($sql, $params);

		if (is_array($rows)) {
			return $rows;
		}

		// Cacti has logged the reason. A statement the server stopped ends at the deadline or later.
		return microtime(true) >= $deadline ? 'timeout' : 'read_failed';
	}
}

/** The outcome of FlowviewQuery::topTalkers(). */
final readonly class FlowviewTopTalkersResult {
	/**
	 * @param array       $talkers Busiest first. Each has ip (null when the flow has no usable address),
	 *                             bytes, packets and flows as the exporter counted them, sampling (known,
	 *                             unknown or mixed) and sampling_interval, which is null unless sampling is
	 *                             known. Counters are never scaled up by the interval.
	 * @param array       $missing The partitions in the window that do not exist, as YYYYDDD or YYYYDDDHH with
	 *                             days counted from 000. The counters leave out their flows. Empty when
	 *                             the window is complete.
	 * @param string|null $error   Null on success, or a code listed on FlowviewQuery.
	 */
	public function __construct(
		public array $talkers = [],
		public array $missing = [],
		public ?string $error = null
	) {
	}
}
