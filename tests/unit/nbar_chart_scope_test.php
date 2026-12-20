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


beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_common.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_query.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_preferences.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_chart.php');
});

beforeEach(function () {
	plugin_test_reset();
	$GLOBALS['flowview_cnn'] = 'chart-scope-test';
	$GLOBALS['lid'] = 0;
	$GLOBALS['combined_lids'] = [1, 2, 3];
	$GLOBALS['fv_nbar_preferences'] = ['prefixes' => ['192.0.2.0/24', '2001:db8:1::/64'], 'dns' => '0'];
});

it('applies the same conversation eligibility to the chart and table for three captures', function () {
	$listener_scope = 'd.listener_id IN (1,2,3)';
	$lid = 0;
	$combined_lids = [1, 2, 3];
	$start = 1800000000;
	$end = 1800001800;
	$seconds = 1800;
	$family = '6';
	$aid = '7';
	$host = '2001:db8:1::10';
	$base = 'flowview.php?report=nbar';
	$nbar_preferences = $GLOBALS['fv_nbar_preferences'];
	plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	ob_start();
	fv_nbar_chart($listener_scope, [$start, $end], $family, $host, ['mode' => 'conversations', 'app' => $aid]);
	$chart_html = ob_get_clean();
	$chart = end($GLOBALS['__test_db_calls']);
	plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	ob_start();
	include dirname(__DIR__, 2) . '/nbar_conversations.php';
	$table_html = ob_get_clean();
	$table = end($GLOBALS['__test_db_calls']);
	expect($chart['params'])->toBe($table['params'])->toBe([$start, $end, $aid, $host, $host]);
	foreach ([$chart, $table] as $call) {
		expect($call['sql'])->toContain($listener_scope, 'LENGTH(d.src)=16', 'd.app_id=?', 'd.src=INET6_ATON(?) OR d.dst=INET6_ATON(?)', fv_nbar_conversation_sql());
	}
	expect($chart['sql'])->toContain('SUM(bytes) OVER () total', 'LIMIT 5')->not->toContain('LIMIT 100');
	expect($table['sql'])->toContain('ORDER BY total DESC LIMIT 100');
	expect($chart_html)->toContain('All matching conversations');
	expect($table_html)->toContain('Top 100 conversations by total data. The chart includes all matching conversations.');
});

it('links each conversation chart application to the same locked report range', function () {
	$base = 'flowview.php?action=view&report=nbar&listener=0&family=all&host=192.0.2.10&lock_range=1&date1=2026-12-06+22%3A59&date2=2026-12-07+22%3A59';
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [
		['app_id' => 7, 'name' => '<bittorrent>', 'bytes' => 17000000000, 'total' => 18000000000],
	]);
	ob_start();
	fv_nbar_chart('d.listener_id IN (1,2,3)', [1800000000, 1800001800], 'all', '192.0.2.10', ['mode' => 'conversations', 'base' => $base]);
	$html = ob_get_clean();
	expect($html)->toContain('mode=conversations&amp;app=7', 'lock_range=1', 'date1=2026-12-06+22%3A59', 'host=192.0.2.10', '&lt;bittorrent&gt;', 'Other', '1.00 GB')->not->toContain('<bittorrent>');
	expect(substr_count($html, '<a '))->toBe(1); // Other has no application to drill into.
});

it('filters connection drilldown chart totals by application and both endpoint directions', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	ob_start();
	fv_nbar_chart('d.listener_id IN (1,2,3)', [1800000000, 1800001800], '4', '', [
		'mode' => 'connections', 'app' => '7', 'internal' => '192.0.2.10', 'external' => '198.51.100.20',
	]);
	ob_end_clean();
	$call = end($GLOBALS['__test_db_calls']);
	expect($call['params'])->toBe([1800000000, 1800001800, '7', '192.0.2.10', '198.51.100.20', '198.51.100.20', '192.0.2.10']);
	expect($call['sql'])->toContain('d.app_id=?', 'd.src=INET6_ATON(?) AND d.dst=INET6_ATON(?)');
});

it('keeps all-application chart traffic independent of internal networks', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	ob_start();
	fv_nbar_chart('d.listener_id IN (1,2,3)', [1800000000, 1800001800], 'all');
	ob_end_clean();
	$call = end($GLOBALS['__test_db_calls']);
	expect($call['sql'])->not->toContain(fv_nbar_conversation_sql());
});

it('skips the conversation chart query when there are no site networks', function () {
	$GLOBALS['fv_nbar_preferences']['prefixes'] = [];
	ob_start();
	fv_nbar_chart('d.listener_id IN (1,2,3)', [1800000000, 1800001800], 'all', '', ['mode' => 'conversations']);
	expect(ob_get_clean())->toBe('');
	expect($GLOBALS['__test_db_calls'])->toBe([]);
});

it('distinguishes identically named applications in the legend', function ($mode) {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [
		['app_id' => 7, 'name' => 'bittorrent', 'bytes' => 7000000, 'total' => 10000000],
		['app_id' => 8, 'name' => 'bittorrent', 'bytes' => 3000000, 'total' => 10000000],
	]);
	ob_start();
	fv_nbar_chart('d.listener_id IN (1,2,3)', [1800000000, 1800001800], 'all', '', ['mode' => $mode, 'base' => 'flowview.php?report=nbar']);
	$html = ob_get_clean();
	$call = end($GLOBALS['__test_db_calls']);
	expect($html)->toContain('bittorrent (7)', 'bittorrent (8)', '7.00 MB', '3.00 MB');
	if ($mode === 'conversations') {
		expect($html)->toContain('app=7', 'app=8');
	} else {
		expect($html)->not->toContain('<a ');
	}
	expect($call['sql'])->toContain('GROUP BY d.app_id,COALESCE');
})->with(['apps', 'conversations']);

it('selects the correct chart summary for a completed hour without a host filter', function ($mode, $kind) {
	$start = strtotime('yesterday noon');
	$end = $start + 3600;

	// No daily checkpoints: the completed hour must use the hourly summaries.
	foreach ($GLOBALS['combined_lids'] as $listener) {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	}
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [
		['app_id' => 7, 'name' => 'bittorrent', 'bytes' => 7000000, 'total' => 7000000],
	]);
	ob_start();
	fv_nbar_chart('d.listener_id IN (1,2,3)', [$start, $end], 'all', '', ['mode' => $mode]);
	$html = ob_get_clean();
	$call = end($GLOBALS['__test_db_calls']);

	expect($call['params'])->toBe([$start, $end]);
	expect($call['sql'])->toContain('FROM plugin_flowview_nbar_' . $kind . ' WHERE', 'hour>=' . $start, 'hour<' . $end);
	foreach ($GLOBALS['combined_lids'] as $listener) {
		expect($call['sql'])->toContain('listener_id=' . $listener);
	}
	if ($mode === 'conversations') {
		expect($call['sql'])->toContain(fv_nbar_conversation_sql())->not->toContain('FROM plugin_flowview_nbar_apps WHERE', 'REPEAT(CHAR(0),family)');
	} else {
		expect($call['sql'])->toContain('REPEAT(CHAR(0),family)')->not->toContain('FROM plugin_flowview_nbar_pairs WHERE', fv_nbar_conversation_sql());
	}
	expect($html)->toContain('bittorrent', '7.00 MB');
})->with([
	'conversation endpoint summaries' => ['conversations', 'pairs'],
	'application totals summaries' => ['apps', 'apps'],
]);
