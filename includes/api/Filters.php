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
					: !is_string($value)) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}

				if (!$max) {
					self::range($value);
				}
			}

			$result[$key] = array_values(array_unique($values));
		}

		return $result;
	}

	/** @return list<string> */
	private static function range(string $value): array {
		return flowview_geo_cidr_range($value) ?? throw new InvalidArgumentException('INVALID_ARGUMENT');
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
					[$lo, $hi] = self::range((string) $value);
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
	 * Compare a previous authorized read to the current saved filter. The
	 * observer persists the returned revision between polling intervals.
	 *
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $selector
	 * @return string              Current revision for the next observation.
	 */
	public static function observe(array $context, array $selector, int $id, ?string $previous): string {
		$current = self::get($context, $selector, $id)['revision'];

		if ($previous !== null && $previous !== $current) {
			flowview_api_event('flowview_filter_changed', $id, $context['user_id'], $previous . ':' . $current);
		}

		return $current;
	}
}
