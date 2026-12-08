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

/**
 * Render the top application totals for the current report filters.
 *
 * @param string $scope  Trusted capture predicate.
 * @param array  $args   Prepared statement values.
 * @param string $family IP family selection.
 * @param string $host   Optional endpoint IP filter.
 * @param array  $filters Current mode, application, endpoint pair and report base URL.
 *
 * @return void
 */
function fv_nbar_chart(string $scope, array $args, string $family, string $host = '', array $filters = []): void {
	$mode = $filters['mode'] ?? 'apps';
	if ($mode === 'conversations' && empty($GLOBALS['fv_nbar_preferences']['prefixes'])) {
		// The Conversations table already displays the site network configuration hint.
		return;
	}
	$aid = (string) ($filters['app'] ?? '');
	$internal = (string) ($filters['internal'] ?? '');
	$external = (string) ($filters['external'] ?? '');
	$pair = $mode === 'connections' && filter_var($internal, FILTER_VALIDATE_IP) && filter_var($external, FILTER_VALIDATE_IP);
	$where = $scope . ' AND d.minute>=? AND d.minute<?';

	if ($family !== 'all') {
		$where .= ' AND LENGTH(d.src)=' . ($family === '6' ? 16 : 4);
	}
	global $lid, $combined_lids;

	try {
		$source = fv_nbar_summary_source(($mode === 'conversations' || $host !== '' || $pair) ? 'pairs' : 'apps', $lid === 0 ? $combined_lids : [$lid], $args[cacti_sizeof($args) - 2], $args[cacti_sizeof($args) - 1]);
	} catch (RuntimeException $e) {
		cacti_log('NBAR chart: ' . $e->getMessage(), false, 'FLOWVIEW');
		print '<aside class="nbarChart"><p>' . fv_nbar_h(__('Unable to load application chart. Please try again.', 'flowview')) . '</p></aside>';

		return;
	}

	if ($aid !== '') {
		$where .= ' AND d.app_id=?';
		$args[] = $aid;
	}

	if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP)) {
		$where .= ' AND (d.src=INET6_ATON(?) OR d.dst=INET6_ATON(?))';
		array_push($args, $host, $host);
	}
	if ($mode === 'conversations') {
		$where .= ' AND ' . fv_nbar_conversation_sql();
	} elseif ($pair) {
		$where .= ' AND ((d.src=INET6_ATON(?) AND d.dst=INET6_ATON(?)) OR (d.src=INET6_ATON(?) AND d.dst=INET6_ATON(?)))';
		array_push($args, $internal, $external, $external, $internal);
	}

	// only the five largest reach PHP; the window total, taken before the LIMIT, gives Other its share
	$rows = fv_nbar_query_cached(
		"SELECT name,app_id,bytes,SUM(bytes) OVER () total FROM (SELECT COALESCE(NULLIF(n.name,''),CONCAT('Application ',d.app_id)) k,MAX(NULLIF(n.name,'')) name,d.app_id,SUM(d.bytes) bytes FROM (SELECT d.listener_id,d.app_id,d.router,SUM(d.bytes) bytes FROM " . $source . ' d WHERE ' . $where . ' GROUP BY d.listener_id,d.app_id,d.router) d JOIN plugin_flowview_devices l ON l.id=d.listener_id LEFT JOIN plugin_flowview_applications n ON n.id=d.app_id GROUP BY d.app_id,COALESCE(NULLIF(n.name,\'\'),CONCAT(\'Application \',d.app_id))) c ORDER BY bytes DESC,k LIMIT 5',
		$args
	);

	if (!is_array($rows)) {
		print '<aside class="nbarChart"><p>' . fv_nbar_h(__('Unable to load application chart. Please try again.', 'flowview')) . '</p></aside>';

		return;
	}
	// an application without a name is grouped by its id, and labelled in the reader's language
	$items = array_map(static fn (array $row): array => ['name' => ($row['name'] ?? '') !== '' ? $row['name'] : __('Application %s', $row['app_id'] ?? '', 'flowview'), 'bytes' => $row['bytes'], 'app_id' => $row['app_id'] ?? null], $rows);
	$total = max((float) ($rows[0]['total'] ?? 0), (float) array_sum(array_column($items, 'bytes')));
	$other = $total - array_sum(array_column($items, 'bytes'));

	if ($other > 0) {
		$items[] = ['name' => __('Other', 'flowview'), 'bytes' => $other];
	}
	$name_counts = array_count_values(array_column($items, 'name'));
	$colors   = ['#4c9bd6', '#73ae53', '#e2a545', '#a780c5', '#de7970', '#91979d'];
	$stops    = [];
	$legend   = '';
	$position = 0;

	foreach ($items as $i => $item) {
		$bytes = (float) $item['bytes'];

		if ($bytes <= 0) {
			continue;
		}
		$next     = min(100, $position + $bytes / $total * 100);
		$stops[]  = $colors[$i] . ' ' . round($position, 5) . '% ' . round($next, 5) . '%';
		$position = $next;
		$value    = $bytes >= 1000000000 ? number_format($bytes / 1000000000, 2) . ' GB' : number_format($bytes / 1000000, 2) . ' MB';
		$label = $item['name'];
		if ($name_counts[$label] > 1 && isset($item['app_id'])) {
			$label .= ' (' . $item['app_id'] . ')';
		}
		$name = fv_nbar_h($label);

		if ($mode === 'conversations' && !empty($filters['base']) && isset($item['app_id'])) {
			$url = $filters['base'] . '&mode=conversations&app=' . rawurlencode((string) $item['app_id']);
			$name = '<a class="linkEditMain" href="' . fv_nbar_h($url) . '">' . $name . '</a>';
		}
		$legend .= '<li><span class="nbarChartKey" style="background:' . $colors[$i] . '"></span><span class="nbarChartName">' . $name . '</span><span>' . $value . '</span></li>';
	}
	print '<aside class="nbarChart" aria-label="' . fv_nbar_h(__('Top 5 applications by data', 'flowview')) . '"><strong>' . __('Top 5 applications', 'flowview') . '</strong>';

	if ($mode === 'conversations') {
		print '<div class="nbarChartScope">' . fv_nbar_h(__('All matching conversations', 'flowview')) . '</div>';
	}

	if ($total > 0) {
		print '<div class="nbarChartBody"><div class="nbarChartPie" role="img" aria-label="' . fv_nbar_h(__('Application data share for the selected period', 'flowview')) . '" style="background:conic-gradient(' . implode(',', $stops) . ')"></div><ul>' . $legend . '</ul></div>';
	} else {
		print '<p>' . __('No application data in this period', 'flowview') . '</p>';
	}
	print '</aside>';
}
