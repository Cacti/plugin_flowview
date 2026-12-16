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

/** @param array<string,mixed> $context */
function flowview_api_admin(array $context): int {
	$user = flowview_api_user($context);
	$id   = (int) db_fetch_cell_prepared('SELECT id FROM plugin_realms WHERE plugin = ?
		AND FIND_IN_SET(?, file) > 0', ['flowview', 'flowview_filters.php']);

	if (!$id || !(int) read_config_option('auth_method') || !is_realm_allowed($id + 100, $user)) {
		throw new RuntimeException('FORBIDDEN');
	}

	return $user;
}

final class FlowFilterApi {
	private const FIELDS = [
		'source_ip'        => ['sourceip', 'src_addr', 0], 'destination_ip' => ['destip', 'dst_addr', 0],
		'source_port'      => ['sourceport', 'src_port', 65535], 'destination_port' => ['destport', 'dst_port', 65535],
		'protocol'         => ['protocols', 'protocol', 255], 'application' => ['applications', 'app_id', 4294967295],
		'source_as'        => ['sourceas', 'src_as', 4294967295], 'destination_as' => ['destas', 'dst_as', 4294967295],
		'source_interface' => ['sourceinterface', 'src_if', 4294967295], 'destination_interface' => ['destinterface', 'dst_if', 4294967295]
	];

	/**
	 * @param  array<string,mixed>            $filters
	 * @return array<string,list<int|string>>
	 */
	public static function validate(array $filters): array {
		$result = [];

		foreach ($filters as $key => $values) {
			$values = is_array($values) ? $values : [$values];

			if (!isset(self::FIELDS[$key]) || !array_is_list($values) || !$values || count($values) > 32) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$max = self::FIELDS[$key][2];

			foreach ($values as $value) {
				if ($max ? (!is_int($value) || $value < 0 || $value > $max)
					: (!is_string($value) || !flowview_geo_cidr_range($value))) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}
			}

			$result[$key] = array_values(array_unique($values));
		}

		return $result;
	}

	/**
	 * @internal
	 * @param array<string,mixed> $filters
	 * @param list<mixed>         $params
	 */
	public static function predicates(array $filters, array &$params): string {
		$sql = '';

		foreach (self::validate($filters) as $field => $values) {
			[, $column, $max] = self::FIELDS[$field];
			$terms            = [];

			foreach ($values as $value) {
				if ($max) {
					$terms[]  = "$column = ?";
					$params[] = $value;
				} else {
					[$lo, $hi] = flowview_geo_cidr_range((string) $value);
					$terms[]   = "(LENGTH($column) = " . strlen($lo) . " AND HEX($column) BETWEEN ? AND ?)";
					array_push($params, strtoupper(bin2hex($lo)), strtoupper(bin2hex($hi)));
				}
			}

			$sql .= ' AND (' . implode(' OR ', $terms) . ')';
		}

		return $sql;
	}

	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $selector
	 * @return array<string,mixed>
	 */
	public static function get(array $context, array $selector, int $id): array {
		$stream = flowview_api_stream($context, $selector);
		$row    = flowview_api_statement('SELECT * FROM plugin_flowview_queries WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);

		if (!$row || ((int) $row['device_id'] && (int) $row['device_id'] !== $stream['listener_id'])
			|| (!in_array($row['ex_addr'], ['', '0', '-1', $stream['exporter']], true))) {
			throw new RuntimeException('NOT_FOUND');
		}

		// Never widen a saved expression by ignoring an unsupported condition.
		foreach (['postnatsourceip', 'postnatsourceport', 'postnatdestip', 'postnatdestport', 'tosfields', 'tcpflags', 'usenat'] as $field) {
			if (!empty($row[$field])) {
				throw new RuntimeException('UNSUPPORTED_FILTER');
			}
		}

		$filters = [];

		foreach (self::FIELDS as $key => [$field, , $max]) {
			$raw = trim((string) $row[$field]);

			if ($raw === '' || ($field === 'protocols' && $raw === '0')) {
				continue;
			}

			foreach (explode(',', $raw) as $part) {
				$part = trim($part);

				if ($max && !ctype_digit($part)) {
					throw new RuntimeException('UNSUPPORTED_FILTER');
				}

				$filters[$key][] = $max ? (int) $part : $part;
			}
		}

		return ['id' => $id, 'name' => $row['name'], 'enabled' => $row['enabled'] === 'on',
			'filters'   => self::validate($filters), 'template' => (int) $row['template_id'],
			'revision'  => hash('sha256', serialize($row))];
	}

	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $selector
	 * @param array<string,mixed> $filters
	 */
	public static function create(array $context, array $selector, string $name, array $filters): int {
		return self::save($context, $selector, $name, $filters, 0, '');
	}

	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $selector
	 * @param array<string,mixed> $filters
	 */
	public static function update(array $context, array $selector, int $id, string $revision, string $name, array $filters): int {
		if ($id < 1) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return self::save($context, $selector, $name, $filters, $id, $revision);
	}

	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $selector
	 * @param array<string,mixed> $filters
	 */
	private static function save(array $context, array $selector, string $name, array $filters, int $id, string $revision): int {
		global $flowview_cnn;

		$user    = flowview_api_admin($context);
		$stream  = flowview_api_stream($context, $selector);
		$filters = self::validate($filters);

		if (trim($name) === '' || strlen($name) > 255 || in_array(0, $filters['protocol'] ?? [], true)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$fields = ['name' => trim($name), 'device_id' => $stream['listener_id'], 'ex_addr' => $stream['exporter']];

		foreach (self::FIELDS as $key => [$column, , $max]) {
			$fields[$column] = implode(',', $filters[$key] ?? []);

			if (strlen($fields[$column]) > ($max === 4294967295 ? 64 : 255)) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		if ($id) {
			// Compare the original row under a write lock so a concurrent edit wins.
			if ($flowview_cnn->inTransaction()) {
				throw new RuntimeException('UNAVAILABLE');
			}

			$flowview_cnn->beginTransaction();

			try {
				flowview_api_statement('UPDATE plugin_flowview_queries SET id = id WHERE id = ?', [$id]);
				$old = self::get($context, $selector, $id);

				if ($old['revision'] !== $revision) {
					throw new RuntimeException('STALE_FILTER');
				}

				$set = implode(' = ?, ', array_keys($fields)) . ' = ?';
				flowview_api_statement("UPDATE plugin_flowview_queries SET $set WHERE id = ?", [...array_values($fields), $id]);
				$flowview_cnn->commit();
			} catch (Throwable $error) {
				$flowview_cnn->rollBack();

				throw $error;
			}
		} else {
			$fields += ['template_id' => -1, 'startdate' => '', 'enddate' => '', 'tosfields' => '', 'tcpflags' => '',
				'statistics'             => 1, 'printed' => 0, 'includeif' => 0, 'cutofflines' => '10', 'cutoffoctets' => '0', 'resolve' => ''];
			$columns = implode(',', array_keys($fields));
			$bind    = implode(',', array_fill(0, count($fields), '?'));
			flowview_api_statement("INSERT INTO plugin_flowview_queries ($columns) VALUES ($bind)", array_values($fields));
			$id = (int) $flowview_cnn->lastInsertId();
		}

		flowview_api_event('flowview_filter_changed', $id, $user, serialize($fields) . $revision);

		return $id;
	}
}
