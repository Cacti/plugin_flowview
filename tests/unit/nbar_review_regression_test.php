<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
beforeEach(function () {
	plugin_test_reset();
	flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_common.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_count.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_connections.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_query.php');
	$GLOBALS['flowview_cnn'] = 'review-database';
});
it('selects an exact count deadline for the actual flow database', function ($version, $fragment) {
	plugin_test_queue_db_result('db_fetch_cell', $version);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['total' => 17]);
	expect(fv_nbar_count_query('SELECT COUNT(*) total FROM fixture', [3]))->toBe(['total' => 17]);
	$call = end($GLOBALS['__test_db_calls']);
	expect($call['sql'])->toContain($fragment)->and($call['params'])->toBe([3])->and($call['conn'])->toBe('review-database');
})->with([['11.8.9-MariaDB', 'SET STATEMENT max_statement_time=90 FOR SELECT'], ['8.0.44', 'SELECT /*+ MAX_EXECUTION_TIME(90000) */']]);
it('bounds a SELECT on MariaDB and on every MySQL from 8.0, and refuses where it can not', function ($version, $expected) {
	plugin_test_queue_db_result('db_fetch_cell', $version);
	expect(fv_nbar_bounded_select('SELECT 1', 30))->toBe($expected);
})->with([
	'MariaDB'            => ['11.8.9-MariaDB', 'SET STATEMENT max_statement_time=30 FOR SELECT 1'],
	'MySQL 8'            => ['8.0.44', 'SELECT /*+ MAX_EXECUTION_TIME(30000) */ 1'],
	'MySQL 9'            => ['9.1.0', 'SELECT /*+ MAX_EXECUTION_TIME(30000) */ 1'],
	'MySQL 5.7'          => ['5.7.44', null],
	'an unreadable server' => [false, null],
]);

it('does not execute an unbounded count when the backend is unknown', function () {
	expect(fv_nbar_count_query('SELECT 1', []))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
});
it('defers DML when a deadline is unsupported or cannot be set', function ($value) {
	plugin_test_queue_db_result('db_fetch_cell', $value);
	plugin_test_queue_db_result('db_execute', false);
	expect(fv_nbar_worker_timeout(20))->toBeNull();
})->with([false, '-1', '4.5']);
it('does not mutate daily data without a verified statement deadline', function () {
	plugin_test_queue_db_result('db_fetch_cell', false);
	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['n' => 1, 'ready' => 1, 'rev' => '1']);
	expect(fv_nbar_daily_build(1, 1800000000, 1800003600))->toBe(0);
	$sql = implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql'));
	expect($sql)->toContain('ROLLBACK')->not->toContain('INSERT INTO', 'DELETE FROM');
});
it('does not merge matching connection tuples from distinct exporters', function () {
	$row           = ['app_id' => 'a1', 'src_hex' => 'C0000201', 'dst_hex' => 'C6336401', 'sport' => 10, 'dport' => 443, 'protocol' => 6, 'router' => '192.0.2.1'];
	$names         = [1 => ['192.0.2.1:a1' => ['name_id' => 1], '192.0.2.2:a1' => ['name_id' => 2]]];
	$key           = fv_nbar_connection_key($row, $names, 1);
	$row['router'] = '192.0.2.2';
	expect($key)->not->toBe(fv_nbar_connection_key($row, $names, 1));
});
it('renders a chart failure without aborting the report', function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_chart.php');
	$GLOBALS['lid'] = 1;
	plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
	ob_start();
	fv_nbar_chart('d.listener_id=?', [1, 100, 200], 'all');
	expect(ob_get_clean())->toContain('Unable to load application chart');
});
it('does not change session isolation when its original value is unavailable', function () {
	foreach ([false, false] as $value) {
		plugin_test_queue_db_result('db_fetch_cell', $value);
	}
	expect(fv_nbar_seen_backfill())->toBe(0);
	$sql = implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql'));
	expect($sql)->toContain('transaction_isolation', 'tx_isolation')->not->toContain('SET SESSION');
	expect(plugin_test_held_locks())->toBe([]);
});
it('defers date backfill when DML limits are unsupported', function () {
	foreach (['REPEATABLE-READ', false] as $value) {
		plugin_test_queue_db_result('db_fetch_cell', $value);
	}
	expect(fv_nbar_seen_backfill())->toBe(0);
	$sql = implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql'));
	expect($sql)->not->toContain('READ COMMITTED', 'UPDATE plugin_flowview');
});
