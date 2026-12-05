<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_common.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_query.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_connections.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_chart.php');
	$_REQUEST = ['report' => 'nbar'];
	flowview_test_load(dirname(__DIR__, 2) . '/flowview_sections.php');
});

beforeEach(function () {
	plugin_test_reset();
});

it('compares identical connection tuples consistently', function () {
	$row = ['bytes' => '9007199254740993', '_key' => ['7', 1, 'C0000201', 'C6336401', 1000, 443, 6]];
	expect(fv_nbar_connection_compare($row, $row))->toBe(0);
	expect(fv_nbar_connection_compare($row, array_replace($row, ['bytes' => '9007199254740994'])))->toBeGreaterThan(0);
});

it('orders tied connections by application id as numbers, as the SQL fallback does', function () {
	$two = ['bytes' => '100', '_key' => ['2', 0, 'C0000201', 'C6336401', 1000, 443, 6, '192.0.2.1']];
	$ten = ['bytes' => '100', '_key' => ['10', 0, 'C0000201', 'C6336401', 1000, 443, 6, '192.0.2.1']];

	$rows = [$ten, $two];
	usort($rows, 'fv_nbar_connection_compare');

	expect(array_column(array_column($rows, '_key'), 0))->toBe(['2', '10']);

	// the SQL fallback orders by the integer app_id first, so both paths agree on tied rows
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_query.php');
	expect(fv_nbar_connections_sql('t', '1=1', 1))->toEndWith('ORDER BY d.bytes DESC,d.app_id,d.name_id,d.src,d.dst,d.sport,d.dport,d.protocol,d.router');
});

it('normalizes saved navigation fields without restoring NBAR into Flow Reports', function () {
	$GLOBALS['__test_user_settings']['flowview_section_flows'] = json_encode(['report' => 'nbar', 'query' => ['bad'], 'mode' => 'apps']);
	$params                                                    = fv_section_params('flows');
	expect($params)->not->toHaveKey('report')->not->toHaveKey('query');
	expect($params['section'])->toBe('flows');
});

it('does not draw a chart slice for a zero-byte application', function () {
	$GLOBALS['lid'] = 1;
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'Empty app', 'bytes' => 0, 'total' => 0]]);
	ob_start();
	fv_nbar_chart('d.listener_id=?', [1, time() - 1200, time()], 'all');
	$html = ob_get_clean();
	expect($html)->not->toContain('Empty app');
});

it('does not build summaries when transaction creation or commit fails', function ($stage) {
	if ($stage === 'start') {
		$GLOBALS['__test_fail_sql'] = ['START TRANSACTION'];

		expect(fv_nbar_summary_build(1, 1800000000))->toBeFalse();
		$sql = array_column($GLOBALS['__test_db_calls'], 'sql');
		expect($sql)->toContain('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', 'START TRANSACTION');
		expect(implode(' ', $sql))->not->toContain('INSERT INTO', 'COMMIT');

		$GLOBALS['__test_db_calls'] = [];
		expect(fv_nbar_daily_build(1, 1800000000, 1800003600))->toBe(0);
		$sql = array_column($GLOBALS['__test_db_calls'], 'sql');
		expect($sql)->toContain('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', 'START TRANSACTION');
		expect(implode(' ', $sql))->not->toContain('INSERT INTO', 'COMMIT');
	} else {
		$GLOBALS['__test_fail_sql'] = ['COMMIT'];

		plugin_test_queue_db_result('db_fetch_row_prepared', ['revision' => 4]);
		plugin_test_queue_db_result('db_fetch_row_prepared', ['revision' => 4]);

		expect(fv_nbar_summary_build(1, 1800000000))->toBeFalse();

		// every aggregate ran, the commit failed, and nothing was left half done
		$sql = array_column($GLOBALS['__test_db_calls'], 'sql');
		expect(count(array_filter($sql, fn ($s) => str_starts_with($s, 'INSERT INTO plugin_flowview_nbar_'))))->toBe(3);
		expect(array_slice($sql, array_search('COMMIT', $sql, true) + 1, 1))->toBe(['ROLLBACK']);
	}
})->with(['start', 'commit']);

it('does not turn failed name or deep-page queries into an empty report', function ($stage) {
	foreach (range(1, 2) as $unused) {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	}

	if ($stage === 'page') {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	}
	plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
	expect(fn () => fv_nbar_connections_direct([1], 1800000000, 1800001800, '1=1', [], $stage === 'page' ? 500 : 1))->toThrow(RuntimeException::class);
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain('ROLLBACK');
})->with(['names', 'page']);

it('rejects a nonpositive capture identifier inside the snapshot planner', function () {
	expect(fn () => fv_nbar_connections_direct([0], 1800000000, 1800001800, '1=1', [], 1))->toThrow(InvalidArgumentException::class);
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain('ROLLBACK');
});
