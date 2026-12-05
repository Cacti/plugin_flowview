<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The NBAR reports read the applications of the raw flow partitions
 * (plugin_flowview_raw_*) as one relation, and only the legacy NBAR slices of
 * the first reports (#295/#297) are handled separately, to be expired.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_partition.php');
});

beforeEach(function () {
	plugin_test_reset();
	$GLOBALS['flowview_cnn'] = 'nbar-partition-test';
});

it('lists only the raw partitions that can hold an application, oldest first, from an hour before each', function () {
	$hour = strtotime('2026-03-01 05:00:00');

	plugin_test_queue_slices([fv_nbar_data_table($hour + 7200), 'plugin_flowview_raw_garbage', fv_nbar_data_table($hour)]);

	$tables = fv_nbar_data_tables();

	expect($tables)->toBe([
		['table' => fv_nbar_data_table($hour), 'start' => $hour - 3600, 'end' => $hour + 3600],
		['table' => fv_nbar_data_table($hour + 7200), 'start' => $hour + 3600, 'end' => $hour + 10800],
	]);

	$sql = $GLOBALS['__test_db_calls'][0]['sql'];
	expect($sql)->toContain('information_schema.COLUMNS', "COLUMN_NAME = 'app_id'", 'plugin\\_flowview\\_raw\\_%');
	expect($GLOBALS['__test_db_calls'][0]['conn'])->toBe('nbar-partition-test');
});

it('throws when the partitions cannot be listed so no reader sees an empty relation', function () {
	plugin_test_queue_db_result('db_fetch_assoc', false);
	expect(fn () => fv_nbar_data_tables())->toThrow(RuntimeException::class, 'Cannot list the raw flow partitions');
	plugin_test_queue_db_result('db_fetch_assoc', false);
	expect(fn () => fv_nbar_data_source('minute', '1=1', 0, 3600))->toThrow(RuntimeException::class);
});

it('reads only the flows with an application, ending in the range, under the relation column names', function () {
	$hour = strtotime('2026-03-01 05:00:00');

	plugin_test_queue_slices([fv_nbar_data_table($hour - 3600), fv_nbar_data_table($hour), fv_nbar_data_table($hour + 3600), fv_nbar_data_table($hour + 7200)]);

	$parts = fv_nbar_data_parts('listener_id,minute', 'listener_id=3', $hour, $hour + 3600);

	// a flow ending in the hour is stored with that hour's exports or the next hour's
	expect($parts)->toHaveCount(2);
	expect($parts[0])->toContain('`' . fv_nbar_data_table($hour) . '`');
	expect($parts[1])->toContain('`' . fv_nbar_data_table($hour + 3600) . '`');

	foreach ($parts as $part) {
		expect($part)->toStartWith('SELECT listener_id,minute FROM (SELECT')
			->toContain('FLOOR(UNIX_TIMESTAMP(end_time) / 60) * 60 AS minute', 'src_addr AS src', 'dst_addr AS dst', 'src_port AS sport', 'dst_port AS dport', 'ex_addr AS router')
			->toContain('WHERE app_id > 0', 'end_time >= FROM_UNIXTIME(' . $hour . ')', 'end_time < FROM_UNIXTIME(' . ($hour + 3600) . ')')
			->toEndWith(') fv_nbar_raw WHERE listener_id=3');
	}
});

it('returns an empty relation with integer application ids when no partition has an application', function () {
	plugin_test_queue_slices([]);

	$source = fv_nbar_data_source(fv_nbar_data_columns(), '1=1', 0, 3600);

	expect($source)->toContain('CAST(0 AS UNSIGNED) app_id', 'WHERE 1=0')->not->toContain('CHAR(32)');
});

it('finds the oldest and newest application hour from the recorded hours, then its minute', function ($latest) {
	$hour = strtotime('2026-03-01 05:00:00');

	plugin_test_queue_db_result('db_fetch_row_prepared', ['hour' => $hour]);
	plugin_test_queue_slices([fv_nbar_data_table($hour)]);
	plugin_test_queue_db_result('db_fetch_row', ['minute' => $hour + 1500]);

	expect(fv_nbar_data_edge(3, $latest))->toBe(['minute' => $hour + 1500]);

	$calls = $GLOBALS['__test_db_calls'];
	expect($calls[0]['sql'])->toContain(($latest ? 'MAX' : 'MIN') . '(hour)', 'plugin_flowview_nbar_hours', 'revision > 0');
	expect($calls[0]['params'])->toBe([3]);
	expect(end($calls)['sql'])->toStartWith('SELECT ' . ($latest ? 'MAX' : 'MIN') . '(minute) AS minute FROM (')->toContain(fv_nbar_data_table($hour));
})->with([false, true]);

it('reports no history, the hour alone, or a failure as such', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	expect(fv_nbar_data_edge(3))->toBe([]);

	plugin_test_queue_db_result('db_fetch_row_prepared', false);
	expect(fv_nbar_data_edge(3))->toBeFalse();

	// the partitions of that hour were already dropped by the FlowView retention
	plugin_test_queue_db_result('db_fetch_row_prepared', ['hour' => 7200]);
	plugin_test_queue_slices([]);
	expect(fv_nbar_data_edge(3))->toBe(['minute' => 7200]);

	plugin_test_queue_db_result('db_fetch_row_prepared', ['hour' => 7200]);
	plugin_test_queue_db_result('db_fetch_assoc', false);
	expect(fv_nbar_data_edge(3))->toBeFalse();

	plugin_test_queue_db_result('db_fetch_row_prepared', ['hour' => 7200]);
	plugin_test_queue_slices([fv_nbar_data_table(7200)]);
	plugin_test_queue_db_result('db_fetch_row', false);
	expect(fv_nbar_data_edge(3))->toBeFalse();
});

it('has no legacy slices to expire when they can not be listed', function () {
	plugin_test_queue_db_result('db_fetch_assoc', false);
	expect(fv_nbar_legacy_tables())->toBe([]);
});

it('reads the time range of a legacy slice from its name, and the unsliced table of #295 as all time', function () {
	$hour = gmmktime(5, 0, 0, 3, 1, 2026);
	expect(fv_nbar_legacy_bounds('plugin_flowview_nbar_data_202605905'))->toBe([$hour, $hour + 3600]);
	$day = gmmktime(0, 0, 0, 3, 1, 2026);
	expect(fv_nbar_legacy_bounds('plugin_flowview_nbar_data_2026059'))->toBe([$day, $day + 86400]);
	expect(fv_nbar_legacy_bounds('plugin_flowview_nbar_data'))->toBe([0, PHP_INT_MAX]);

	foreach (['plugin_flowview_nbar_data_x', 'plugin_flowview_nbar_data_2026366', 'plugin_flowview_nbar_data_202605924', "plugin_flowview_nbar_data_2026059\n", 'plugin_flowview_nbar_daily_apps', 'plugin_flowview_raw_202605905'] as $name) {
		expect(fv_nbar_legacy_bounds($name))->toBeNull();
	}
});

it('drops only the legacy slices that ended before the retention cutoff', function () {
	$old = gmmktime(0, 0, 0, 1, 1, 2026);

	plugin_test_queue_slices(['plugin_flowview_nbar_data_202600000', 'plugin_flowview_nbar_data_202600001', 'plugin_flowview_nbar_data_garbage']);

	expect(fv_nbar_data_drop_expired($old + 3600))->toBe(1);
	expect(array_values(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => !str_contains($sql, 'plugin_flowview_locks'))))->toBe([
		"SHOW TABLES LIKE 'plugin\\_flowview\\_nbar\\_data%'",
		'DROP TABLE IF EXISTS `plugin_flowview_nbar_data_202600000`',
	]);

	// under the legacy lock, which is given back
	expect($GLOBALS['__test_locks'])->toBe([]);
	expect(array_column(array_column(array_filter($GLOBALS['__test_db_calls'], fn ($c) => str_contains($c['sql'], 'INSERT IGNORE INTO plugin_flowview_locks')), 'params'), 0))->toBe(['flowview_nbar_legacy']);
});

it('stops dropping slices when the deadline passes during a pass', function () {
	plugin_test_queue_slices(['plugin_flowview_nbar_data_202600000', 'plugin_flowview_nbar_data_202600001']);
	plugin_test_queue_db_result('db_execute', static function () {
		usleep(200000);

		return true;
	});

	expect(fv_nbar_data_drop_expired(gmmktime(0, 0, 0, 1, 2, 2026), microtime(true) + 0.1))->toBe(1);
	expect($GLOBALS['__test_locks'])->toBe([]);
});

it('leaves the legacy slices to the next pass while another process holds them', function () {
	plugin_test_hold_lock('flowview_nbar_legacy');
	plugin_test_queue_slices(['plugin_flowview_nbar_data_202600000']);

	expect(fv_nbar_data_drop_expired(time()))->toBe(0);
	expect(implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql')))->not->toContain('DROP TABLE');
});

it('empties the unsliced table of #295 in batches and drops it once nothing is retained', function ($left) {
	plugin_test_queue_slices(['plugin_flowview_nbar_data']);
	plugin_test_queue_db_result('db_fetch_cell', $left);

	expect(fv_nbar_data_drop_expired(1800000000))->toBe($left ? 0 : 1);

	$sql = array_column($GLOBALS['__test_db_calls'], 'sql');
	expect($sql)->toContain('DELETE FROM `plugin_flowview_nbar_data` WHERE minute < 1800000000 LIMIT 50000');
	expect(in_array('DROP TABLE IF EXISTS `plugin_flowview_nbar_data`', $sql, true))->toBe(!$left);
})->with([0, 12]);
