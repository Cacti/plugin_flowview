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
 * The queries of the CIDR/Routes page of the Databases.  The route table holds
 * millions of routes, so each query is answered from an index: the page is
 * sorted by the address of the route (family, route_start and prefix_len, which
 * the database works out from the route), its AS number or its registry, and a
 * search finds the routes holding an address or network, those of an AS number,
 * or those whose description or maintainer has its words.
 */

/**
 * The columns the routes can be sorted by, each with the columns of the index
 * that keeps the routes in that order.
 *
 * @return array<string, list<string>>
 */
function flowview_irr_route_sorts(): array {
	return [
		'route'  => ['family', 'route_start', 'prefix_len', 'source', 'origin'],
		'origin' => ['origin_asn', 'family', 'route_start', 'prefix_len', 'source'],
		'source' => ['source', 'family', 'route_start', 'prefix_len', 'origin'],
	];
}

/**
 * @param string $column    The column the page is sorted by
 * @param string $direction ASC or DESC
 *
 * @return string The ORDER BY clause, without the words ORDER BY
 */
function flowview_irr_route_order(string $column, string $direction): string {
	$sorts     = flowview_irr_route_sorts();
	$direction = strtoupper($direction) == 'DESC' ? 'DESC' : 'ASC';

	return implode(', ', array_map(fn ($column) => "`$column` $direction", $sorts[$column] ?? $sorts['route']));
}

/**
 * The bits of an address up to a prefix length, with the rest cleared or, for
 * the last address of the network, set.
 *
 * @param string $address An address as inet_pton() gives it
 * @param int    $length  The prefix length
 * @param bool   $last    Whether to set the bits after the prefix
 *
 * @return string The address as the route_start column holds it, in hexadecimal
 */
function flowview_irr_route_prefix(string $address, int $length, bool $last = false): string {
	$prefix = '';

	foreach (str_split($address) as $index => $byte) {
		$kept = max(0, min(8, $length - $index * 8));
		$mask = (0xFF << (8 - $kept)) & 0xFF;

		$prefix .= chr((ord($byte) & $mask) | ($last ? ~$mask & 0xFF : 0));
	}

	return bin2hex($prefix);
}

/**
 * The condition and parameters of a search on the routes:
 *
 * - an IP address finds the routes that hold it
 * - a network in CIDR notation finds the routes that hold it and those inside it
 * - an AS number, with or without AS before it, finds the routes it originates
 * - other text finds the routes whose description or maintainer has all its
 *   words, from the start of a word, or the text itself when a word is shorter
 *   than the full text index holds
 *
 * @param string $term What was searched for
 *
 * @return array{0: string, 1: array} The condition, empty for no search, and its parameters
 */
function flowview_irr_route_search(string $term): array {
	$term = trim($term);

	if ($term == '') {
		return ['', []];
	}

	if (preg_match('/^(?:AS)?(\d{1,10})$/i', $term, $matches)) {
		return ['`origin_asn` = ?', [(int) $matches[1]]];
	}

	$parts = explode('/', $term, 2);

	if (filter_var($parts[0], FILTER_VALIDATE_IP) !== false && (!isset($parts[1]) || ctype_digit($parts[1]))) {
		$address = (string) inet_pton($parts[0]);
		$bits    = strlen($address) * 8;
		$length  = isset($parts[1]) ? (int) $parts[1] : $bits;

		if ($length <= $bits) {
			$holding = [];
			$params  = [$bits == 32 ? 4 : 6];

			// a route holds the network when its start is the network cut to the route's length
			for ($prefix = 0; $prefix <= $length; $prefix++) {
				$holding[] = '(`route_start` = ? AND `prefix_len` = ?)';
				$params[]  = flowview_irr_route_prefix($address, $prefix);
				$params[]  = $prefix;
			}

			$where = implode(' OR ', $holding);

			// a network also holds the longer routes inside it
			if ($length < $bits) {
				$where .= ' OR (`route_start` BETWEEN ? AND ? AND `prefix_len` > ?)';
				$params[] = flowview_irr_route_prefix($address, $length);
				$params[] = flowview_irr_route_prefix($address, $length, true);
				$params[] = $length;
			}

			return ["`family` = ? AND ($where)", $params];
		}
	}

	$words = preg_split('/[^\p{L}\p{N}_]+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];

	// the start of an address, such as 192.0.2 or 2001:db8:, finds the routes that start with it
	if (preg_match('/^[0-9a-f:.]+$/i', $term) && preg_match('/[.:]/', $term)) {
		return ['`route` LIKE ?', [$term . '%']];
	}

	// Aria and MyISAM index words of 4 characters or more
	if (cacti_sizeof($words) && min(array_map('mb_strlen', $words)) >= 4) {
		return ['MATCH(`descr`, `mnt_by`) AGAINST (? IN BOOLEAN MODE)', [implode(' ', array_map(fn ($word) => "+$word*", $words))]];
	}

	$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';

	return ['(`descr` LIKE ? OR `mnt_by` LIKE ?)', [$like, $like]];
}

/**
 * The condition and parameters of the filters of the page.
 *
 * @param string $search  What was searched for
 * @param string $version -1 for any, 0 for IPv4 or 1 for IPv6
 * @param string $source  The registry, or -1 for any
 *
 * @return array{0: string, 1: array} The WHERE clause, empty without a filter, and its parameters
 */
function flowview_irr_route_where(string $search, string $version, string $source): array {
	[$where, $params] = flowview_irr_route_search($search);

	$conditions = $where != '' ? ["($where)"] : [];

	if ($version == '0' || $version == '1') {
		$conditions[] = '`family` = ?';
		$params[]     = $version == '1' ? 6 : 4;
	}

	if ($source != '-1') {
		$conditions[] = '`source` = ?';
		$params[]     = $source;
	}

	return [cacti_sizeof($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '', $params];
}

/**
 * A page of the routes.  The keys of the page are found from the index first,
 * so only the routes shown are read in full, and one more is looked for to
 * know whether there is a next page without counting them all.
 *
 * @param string $where  The WHERE clause of the filters
 * @param array  $params Its parameters
 * @param string $order  The ORDER BY clause, without the words ORDER BY
 * @param int    $page   The page, from 1
 * @param int    $rows   The routes on a page
 *
 * @return array{rows: array, more: bool} The routes of the page in order, and whether more follow
 */
function flowview_irr_route_page(string $where, array $params, string $order, int $page, int $rows): array {
	$keys = flowview_db_fetch_assoc_prepared("SELECT `route`, `source`, `origin`
		FROM plugin_flowview_irr_route
		$where
		ORDER BY $order
		LIMIT " . (($page - 1) * $rows) . ', ' . ($rows + 1), $params) ?: [];

	$more = cacti_sizeof($keys) > $rows;
	$keys = array_slice($keys, 0, $rows);

	if (!cacti_sizeof($keys)) {
		return ['rows' => [], 'more' => false];
	}

	$found = flowview_db_fetch_assoc_prepared('SELECT `route`, `source`, `origin`, `descr`, `mnt_by`, `last_modified`
		FROM plugin_flowview_irr_route
		WHERE ' . implode(' OR ', array_fill(0, cacti_sizeof($keys), '(`route` = ? AND `source` = ? AND `origin` = ?)')),
		array_merge(...array_map('array_values', $keys))) ?: [];

	$by_key = [];

	foreach ($found as $row) {
		$by_key[$row['route'] . "\0" . $row['source'] . "\0" . $row['origin']] = $row;
	}

	$page_rows = [];

	foreach ($keys as $key) {
		$row = $by_key[$key['route'] . "\0" . $key['source'] . "\0" . $key['origin']] ?? null;

		// a route the import removed between the two reads is left out
		if ($row !== null) {
			$page_rows[] = $row;
		}
	}

	return ['rows' => $page_rows, 'more' => $more];
}

/**
 * The total and the kind of page bar html_nav_bar() is given for a page of
 * routes, which are never counted: the bar offers Previous and Next, and Next
 * only when another route follows.  Only when every route fits on the first
 * page is their number shown, as it is the number of rows read.
 *
 * @param int  $page  The page, from 1
 * @param int  $rows  The routes on a page
 * @param int  $shown The routes on this page
 * @param bool $more  Whether another route follows
 *
 * @return array{0: int, 1: bool} The total rows and the page count argument of html_nav_bar()
 */
function flowview_irr_route_nav(int $page, int $rows, int $shown, bool $more): array {
	if ($more) {
		return [$rows, false];
	}

	if ($page == 1) {
		return [$shown, true];
	}

	// fewer than a page, so the bar offers no Next
	return [min($shown, $rows - 1), false];
}

/**
 * The registries that publish each of some routes, from the index of the route.
 *
 * @param array $rows The routes of a page
 *
 * @return array<string, list<string>> The registries of each route, in name order
 */
function flowview_irr_route_sources(array $rows): array {
	$routes = array_values(array_unique(array_column($rows, 'route')));

	if (!cacti_sizeof($routes)) {
		return [];
	}

	$found = flowview_db_fetch_assoc_prepared('SELECT DISTINCT `route`, `source`
		FROM plugin_flowview_irr_route
		WHERE `route` IN (' . implode(', ', array_fill(0, cacti_sizeof($routes), '?')) . ')
		ORDER BY `source`', $routes) ?: [];

	$sources = [];

	foreach ($found as $row) {
		$sources[$row['route']][] = $row['source'];
	}

	return $sources;
}
