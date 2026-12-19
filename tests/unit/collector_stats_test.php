<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The per exporter counters of the collector (includes/collector_stats.php):
 * counted in memory and written to the stream at its refresh, never per
 * packet, and only once the upgrade has added their columns.
 */

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/includes/collector_stats.php';
});

beforeEach(function () {
	plugin_test_reset();

	$GLOBALS['flowview_stream_stats'] = [];
});

it('adds the counter columns the streams do not have yet', function () {
	// the streams table exists
	plugin_test_queue_db_result('db_fetch_cell', 1);
	$GLOBALS['__test_columns']['plugin_flowview_device_streams'] = ['packets' => true, 'octets' => true, 'records' => true, 'decode_errors' => true, 'unknown_templates' => true];

	expect(flowview_stream_stats_schema_upgrade())->toBeTrue()
		->and(array_column(plugin_test_db_calls('db_execute', 'ALTER TABLE'), 'sql'))->toBe([
			"ALTER TABLE plugin_flowview_device_streams ADD COLUMN last_packet timestamp NULL default NULL, ADD COLUMN pps float NOT NULL default '0', ADD COLUMN rps float NOT NULL default '0'",
		]);

	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_cell', 1);
	$alter = 'ALTER TABLE plugin_flowview_device_streams ' . implode(', ', array_map(fn ($column, $definition) => "ADD COLUMN $column $definition", array_keys(flowview_stream_stats_columns()), flowview_stream_stats_columns()));
	$GLOBALS['__test_fail_sql'] = [$alter];

	expect(flowview_stream_stats_schema_upgrade())->toBeFalse();

	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_cell', 1);
	$GLOBALS['__test_columns']['plugin_flowview_device_streams'] = array_fill_keys(array_keys(flowview_stream_stats_columns()), true);

	expect(flowview_stream_stats_schema_upgrade())->toBeTrue()
		->and(plugin_test_db_calls('db_execute', 'ALTER TABLE'))->toBeEmpty();

	// a streams table that is not there yet is created with them
	plugin_test_reset();

	expect(flowview_stream_stats_schema_upgrade())->toBeTrue()
		->and(plugin_test_db_calls('db_execute', 'ALTER TABLE'))->toBeEmpty();
});

it('counts in memory, per exporter', function () {
	flowview_stream_stats_packet('192.0.2.1', 1400, 1000);
	flowview_stream_stats_packet('192.0.2.1', 600, 1005);
	flowview_stream_stats_count('192.0.2.1', 'records', 30);
	flowview_stream_stats_count('192.0.2.1', 'decode_errors');
	flowview_stream_stats_count('192.0.2.2', 'unknown_templates', 2);

	expect($GLOBALS['flowview_stream_stats']['192.0.2.1'])->toMatchArray(['packets' => 2, 'octets' => 2000, 'records' => 30, 'decode_errors' => 1, 'unknown_templates' => 0, 'last_packet' => 1005])
		->and($GLOBALS['flowview_stream_stats']['192.0.2.2'])->toMatchArray(['packets' => 0, 'unknown_templates' => 2, 'last_packet' => 0])
		->and($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('writes the totals and the rates since the last write at the refresh, then counts afresh', function () {
	$GLOBALS['__test_columns']['plugin_flowview_device_streams']['rps'] = true;
	flowview_stream_stats_enabled(true);

	$GLOBALS['flowview_stream_stats']['192.0.2.1'] = ['since' => 1000] + flowview_stream_stats_blank(0);

	flowview_stream_stats_packet('192.0.2.1', 1000, 1100);
	flowview_stream_stats_count('192.0.2.1', 'records', 600);

	expect(flowview_stream_stats_flush(4, '192.0.2.1', 1300))->toBeTrue();

	$update = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_device_streams');

	expect($update)->toHaveCount(1)
		->and($update[0]['sql'])->toContain('packets = packets + ?')->toContain('WHERE device_id = ?')
		->and($update[0]['params'])->toBe([1, 1000, 600, 0, 0, 1100, 1100, 0.003, 2.0, 4, '192.0.2.1'])
		->and($GLOBALS['flowview_stream_stats']['192.0.2.1'])->toBe(flowview_stream_stats_blank(1300));

	// at the first refresh nothing has elapsed yet, so there is no rate
	expect(flowview_stream_stats_flush(4, '192.0.2.1', 1300))->toBeTrue()
		->and(end($GLOBALS['__test_db_calls'])['params'])->toBe([0, 0, 0, 0, 0, 0, 0, 0, 0, 4, '192.0.2.1']);

	// an exporter nothing was counted for
	expect(flowview_stream_stats_flush(4, '192.0.2.9', 1300))->toBeFalse();
});

it('only counts while the streams have no counter columns', function () {
	flowview_stream_stats_enabled(true);

	flowview_stream_stats_packet('192.0.2.1', 100, 1100);

	expect(flowview_stream_stats_flush(4, '192.0.2.1', 1300))->toBeFalse()
		->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE'))->toBeEmpty()
		->and($GLOBALS['flowview_stream_stats']['192.0.2.1']['packets'])->toBe(0);

	// the answer is kept for 5 minutes, then the server is asked again
	$GLOBALS['__test_columns']['plugin_flowview_device_streams']['rps'] = true;

	expect(flowview_stream_stats_enabled())->toBeFalse()
		->and(flowview_stream_stats_enabled(true))->toBeTrue()
		->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM information_schema.COLUMNS'))->not->toBeEmpty();
});

it('keeps the counters for the next write when a write fails', function () {
	$GLOBALS['__test_columns']['plugin_flowview_device_streams']['rps'] = true;
	flowview_stream_stats_enabled(true);

	$GLOBALS['flowview_stream_stats']['192.0.2.1'] = ['since' => 1000] + flowview_stream_stats_blank(0);

	flowview_stream_stats_count('192.0.2.1', 'records', 50);

	plugin_test_queue_db_result('db_execute_prepared', false);

	expect(flowview_stream_stats_flush(4, '192.0.2.1', 1300))->toBeFalse()
		->and($GLOBALS['flowview_stream_stats']['192.0.2.1'])->toMatchArray(['records' => 50, 'since' => 1000]);

	expect(flowview_stream_stats_flush(4, '192.0.2.1', 1600))->toBeTrue()
		->and(end($GLOBALS['__test_db_calls'])['params'][2])->toBe(50)
		->and($GLOBALS['flowview_stream_stats']['192.0.2.1'])->toBe(flowview_stream_stats_blank(1600));
});

it('keeps the streams a Cacti Device was chosen for, and forgets options data not resent for a week', function () {
	flowview_stream_prune(4, true);

	$calls = array_map(fn ($call) => preg_replace('/\s+/', ' ', $call['sql']), plugin_test_db_calls('db_execute_prepared', 'DELETE FROM'));

	expect($calls)->toBe([
		'DELETE FROM plugin_flowview_device_streams WHERE device_id = ? AND last_updated < FROM_UNIXTIME(UNIX_TIMESTAMP()-86400)',
		'DELETE FROM plugin_flowview_exporter_sampling WHERE device_id = ? AND last_seen < FROM_UNIXTIME(UNIX_TIMESTAMP()-604800)',
		'DELETE FROM plugin_flowview_exporter_interfaces WHERE device_id = ? AND last_seen < FROM_UNIXTIME(UNIX_TIMESTAMP()-604800)',
	]);

	plugin_test_reset();
	$GLOBALS['__test_columns']['plugin_flowview_device_streams']['host_id'] = true;

	flowview_stream_prune(4, true);

	expect(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_device_streams')[0]['sql'])->toContain('AND host_id = 0');
});

it('forgets one exporter of a listener, or all of them, and those of deleted listeners', function () {
	$sql = fn (string $function) => array_map(fn ($call) => [preg_replace('/\s+/', ' ', $call['sql']), $call['params'] ?? null], plugin_test_db_calls($function, 'DELETE FROM'));

	flowview_stream_forget(4, '192.0.2.1');
	flowview_stream_forget(5);

	expect($sql('db_execute_prepared'))->toBe([
		['DELETE FROM plugin_flowview_device_streams WHERE device_id = ? AND ex_addr = ?', [4, '192.0.2.1']],
		['DELETE FROM plugin_flowview_device_templates WHERE device_id = ? AND ex_addr = ?', [4, '192.0.2.1']],
		['DELETE FROM plugin_flowview_exporter_sampling WHERE device_id = ? AND ex_addr = ?', [4, '192.0.2.1']],
		['DELETE FROM plugin_flowview_exporter_interfaces WHERE device_id = ? AND ex_addr = ?', [4, '192.0.2.1']],
		['DELETE FROM plugin_flowview_device_streams WHERE device_id = ?', [5]],
		['DELETE FROM plugin_flowview_device_templates WHERE device_id = ?', [5]],
		['DELETE FROM plugin_flowview_exporter_sampling WHERE device_id = ?', [5]],
		['DELETE FROM plugin_flowview_exporter_interfaces WHERE device_id = ?', [5]],
	]);

	// nothing is forgotten while the listeners can not be read
	plugin_test_reset();
	flowview_stream_prune_orphans();

	expect(plugin_test_db_calls('db_execute', 'DELETE FROM'))->toBeEmpty();

	plugin_test_queue_db_result('db_fetch_cell', 1);
	flowview_stream_prune_orphans();

	expect(array_column($sql('db_execute'), 0))->toBe(array_map(fn ($table) => "DELETE FROM $table WHERE device_id NOT IN (SELECT id FROM plugin_flowview_devices)", flowview_stream_tables()));
});

it('forgets an exporter only when the delete of its stream finds it stale', function () {
	$sql = fn () => array_map(fn ($call) => [preg_replace('/\s+/', ' ', $call['sql']), $call['params']], plugin_test_db_calls('db_execute_prepared', 'DELETE FROM'));

	// refreshed since it was shown stale, so the delete removed nothing and nothing else is touched
	plugin_test_queue_db_result('db_affected_rows', 0);

	expect(flowview_stream_forget_stale(4, '192.0.2.1', 600))->toBeFalse()
		->and($sql())->toBe([['DELETE FROM plugin_flowview_device_streams WHERE device_id = ? AND ex_addr = ? AND last_updated < FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)', [4, '192.0.2.1', 600]]]);

	plugin_test_reset();
	plugin_test_queue_db_result('db_affected_rows', 1);

	expect(flowview_stream_forget_stale(4, '192.0.2.1', 600))->toBeTrue()
		->and(array_column($sql(), 0))->toBe([
			'DELETE FROM plugin_flowview_device_streams WHERE device_id = ? AND ex_addr = ? AND last_updated < FROM_UNIXTIME(UNIX_TIMESTAMP() - ?)',
			'DELETE FROM plugin_flowview_device_templates WHERE device_id = ? AND ex_addr = ?',
			'DELETE FROM plugin_flowview_exporter_sampling WHERE device_id = ? AND ex_addr = ?',
			'DELETE FROM plugin_flowview_exporter_interfaces WHERE device_id = ? AND ex_addr = ?',
		]);
});
