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

	// the answer is kept for the life of the collector
	$GLOBALS['__test_columns']['plugin_flowview_device_streams']['rps'] = true;

	expect(flowview_stream_stats_enabled())->toBeFalse()
		->and(flowview_stream_stats_enabled(true))->toBeTrue();
});
