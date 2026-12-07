<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The upgrade from the first NBAR reports (#295/#297) to applications in the
 * raw flow partitions, and the operator tools of cli/applications.php.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_upgrade.php');
});

beforeEach(function () {
	plugin_test_reset();
	$GLOBALS['flowview_cnn'] = 'nbar-upgrade-test';
});

/**
 * The SQL of the calls made so far, of one function or all.
 */
function flowview_test_sql(?string $fn = null): array {
	return array_column(array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $fn === null || $c['fn'] === $fn)), 'sql');
}

it('adds app_id to a partition as its last column, instantly where the database can, under the alter lock', function ($instant) {
	$table = 'plugin_flowview_raw_202606512';

	$GLOBALS['__test_columns'][$table]['app_id'] = fn () => cacti_sizeof(array_filter(flowview_test_sql('db_execute'), fn ($sql) => str_starts_with($sql, 'ALTER TABLE'))) > ($instant ? 0 : 1);

	plugin_test_queue_db_result('db_fetch_cell', $table);
	plugin_test_queue_db_result('db_execute', $instant);

	expect(flowview_app_add_column($table))->toBeTrue();

	$alters = array_values(array_filter(flowview_test_sql('db_execute'), fn ($sql) => str_starts_with($sql, 'ALTER TABLE')));
	expect($alters[0])->toBe("ALTER TABLE `$table` ADD COLUMN app_id int(10) unsigned NOT NULL DEFAULT '0' AFTER protocol, ALGORITHM=INSTANT");
	expect($alters)->toHaveCount($instant ? 1 : 2);

	expect(plugin_test_lock_events())->toBe(["register lock_alter_$table", "unregister lock_alter_$table"]);
})->with([true, false]);

it('leaves a partition that has app_id alone and refuses anything that is not a partition', function () {
	$GLOBALS['__test_columns']['plugin_flowview_raw_2026065']['app_id'] = true;
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_raw_2026065');
	expect(flowview_app_add_column('plugin_flowview_raw_2026065'))->toBeTrue();

	expect(flowview_app_add_column('plugin_flowview_queries'))->toBeFalse();
	expect(flowview_app_add_column('plugin_flowview_raw_1; DROP TABLE x'))->toBeFalse();
	expect(flowview_test_sql('db_execute'))->toBe([]);
});

it('does nothing when the NBAR history has no legacy ids', function () {
	for ($i = 0; $i < 6; $i++) {
		plugin_test_queue_db_result('db_fetch_row', ['Field' => 'app_id', 'Type' => 'int(10) unsigned']);
	}

	expect(flowview_nbar_legacy_migrate(fn () => null))->toBeTrue();
	expect(flowview_test_sql('db_execute'))->toBe([]);
});

it('moves the legacy names into the dictionary and converts the summaries to application ids', function () {
	plugin_test_queue_db_result('db_fetch_row', ['Field' => 'app_id', 'Type' => 'varchar(32)']);

	for ($i = 0; $i < 5; $i++) {
		plugin_test_queue_db_result('db_fetch_row', ['Field' => 'app_id', 'Type' => 'int(10) unsigned']);
	}

	// the names table and the observation backfill table exist
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_nbar_names');
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_nbar_seen_upgrade');

	plugin_test_queue_db_result('db_fetch_assoc', [['router' => '192.0.2.1', 'app_id' => '0D0001C6', 'name' => 'webex-teams']]);
	plugin_test_queue_db_result('db_fetch_assoc', []);
	plugin_test_queue_db_result('db_fetch_assoc', [['app_id' => '0d0001c6'], ['app_id' => '03000016']]);

	// neither id is mapped yet, and neither application is in the dictionary yet
	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 61, 'name' => 'webex-teams']);
	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 62, 'name' => 'ssh']);

	$said = [];
	expect(flowview_nbar_legacy_migrate(function ($text) use (&$said) {
		$said[] = $text;
	}))->toBeTrue();

	$maps = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => str_contains($c['sql'], 'INSERT IGNORE INTO plugin_flowview_app_migrate (')));
	expect(array_column($maps, 'params'))->toBe([['0d0001c6', 61], ['03000016', 62]]);

	$dictionary = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => str_contains($c['sql'], 'INSERT IGNORE INTO plugin_flowview_applications')));
	expect(array_slice($dictionary[0]['params'], 0, 4))->toBe(['cisco', '', '13:454', 'webex-teams']);
	expect($dictionary[0]['params'][8])->toBe('migrated');

	$sql = implode("\n", flowview_test_sql('db_execute'));
	expect($sql)->toContain(
		'UPDATE IGNORE `plugin_flowview_nbar_apps` s',
		"SET s.app_id = CONCAT('#', m.app_id)",
		"DELETE FROM `plugin_flowview_nbar_apps` WHERE app_id NOT LIKE '#%'",
		"INSERT IGNORE INTO plugin_flowview_app_migrate_tables (table_name) VALUES ('plugin_flowview_nbar_apps')",
		"UPDATE `plugin_flowview_nbar_apps` SET app_id = SUBSTRING(app_id, 2) WHERE app_id LIKE '#%'",
		'ALTER TABLE `plugin_flowview_nbar_apps` MODIFY COLUMN app_id int(10) unsigned NOT NULL',
		'DROP TABLE IF EXISTS plugin_flowview_app_migrate_tables',
		'DROP TABLE IF EXISTS plugin_flowview_nbar_names',
		'UPDATE plugin_flowview_nbar_seen_upgrade SET app_cursor = NULL WHERE done = 0'
	)->not->toContain('plugin_flowview_nbar_pairs');

	expect($said[0])->toContain('mapped 2 legacy application ids');
});

it('keeps the legacy history when a summary can not be converted, so the upgrade runs again', function () {
	plugin_test_queue_db_result('db_fetch_row', ['Field' => 'app_id', 'Type' => 'varchar(32)']);
	plugin_test_queue_db_result('db_fetch_cell', '');
	plugin_test_queue_db_result('db_fetch_assoc', []);

	// the progress and map tables are created, then the first conversion step fails
	plugin_test_queue_db_result('db_execute', true);
	plugin_test_queue_db_result('db_execute', true);
	plugin_test_queue_db_result('db_execute', false);

	expect(flowview_nbar_legacy_migrate())->toBeFalse();
	expect(implode(' ', flowview_test_sql('db_execute')))->not->toContain('MODIFY COLUMN', 'DROP TABLE');
	expect(end($GLOBALS['__test_cacti_log']))->toContain('unable to convert plugin_flowview_nbar_apps');
});

it('never reads the marked ids of a summary as hexadecimal again when its conversion was interrupted', function () {
	plugin_test_queue_db_result('db_fetch_row', ['Field' => 'app_id', 'Type' => 'varchar(32)']);

	for ($i = 0; $i < 5; $i++) {
		plugin_test_queue_db_result('db_fetch_row', ['Field' => 'app_id', 'Type' => 'int(10) unsigned']);
	}

	plugin_test_queue_db_result('db_fetch_cell', '');
	plugin_test_queue_db_result('db_fetch_assoc', [['table_name' => 'plugin_flowview_nbar_apps']]);

	expect(flowview_nbar_legacy_migrate(fn () => null))->toBeTrue();

	$sql = implode("\n", flowview_test_sql());
	expect($sql)->not->toContain('SELECT DISTINCT app_id', 'UPDATE IGNORE', 'DELETE FROM')
		->toContain(
			"UPDATE `plugin_flowview_nbar_apps` SET app_id = SUBSTRING(app_id, 2) WHERE app_id LIKE '#%'",
			'ALTER TABLE `plugin_flowview_nbar_apps` MODIFY COLUMN app_id int(10) unsigned NOT NULL'
		);
});

it('copies the applications of a legacy slice onto the matching raw flows of the overlapping partitions', function () {
	$hour  = strtotime('2026-03-06 12:00:00');
	$slice = 'plugin_flowview_nbar_data_' . gmdate('Y', $hour) . substr('000' . gmdate('z', $hour), -3) . gmdate('H', $hour);
	$raw   = [fv_nbar_data_table($hour - 7200), fv_nbar_data_table($hour), fv_nbar_data_table($hour + 3600), fv_nbar_data_table($hour + 10800)];

	foreach ($raw as $table) {
		$GLOBALS['__test_columns'][$table]['app_id'] = $table !== $raw[2];
	}

	plugin_test_queue_db_result('db_fetch_assoc', array_map(fn ($t) => ['table' => $t], $raw));
	plugin_test_queue_slices(['plugin_flowview_nbar_data_2020001', $slice]);
	plugin_test_queue_db_result('db_fetch_assoc', []);
	plugin_test_queue_db_result('db_affected_rows', 40);

	$result = flowview_nbar_backfill($hour, $hour + 3600);

	// a partition of the slice was skipped, so the slice is kept for a later backfill
	expect($result)->toMatchArray(['slices' => 1, 'rows' => 40, 'partitions' => [$raw[1]], 'skipped' => [$raw[2]], 'complete' => [], 'busy' => false]);

	$updates = array_values(array_filter(flowview_test_sql('db_execute'), fn ($sql) => str_starts_with($sql, 'UPDATE')));
	expect($updates)->toHaveCount(1);
	expect(end($GLOBALS['__test_cacti_log']))->toContain($slice, '40 flow(s)');
	expect($updates[0])->toStartWith('UPDATE `' . $raw[1] . '` r')
		->toContain(
			'INNER JOIN `' . $slice . '` s',
			'r.listener_id = s.listener_id', 'r.ex_addr = s.router', 'r.src_addr = s.src', 'r.dst_addr = s.dst',
			'r.src_port = s.sport', 'r.dst_port = s.dport', 'r.protocol = s.protocol',
			'r.end_time >= FROM_UNIXTIME(s.minute - 60)', 'r.end_time < FROM_UNIXTIME(s.minute + 120)',
			'SET r.app_id = m.app_id', 'WHERE r.app_id = 0',
			's.minute >= ' . $hour, 's.minute < ' . ($hour + 3600)
		);
});

it('materializes every Filter again for the partitions whose applications changed', function () {
	$GLOBALS['__test_config']['flowview_parallel_threads'] = '1';
	plugin_test_queue_db_result('db_fetch_cell', 'parallel_database_query_shard_cache');

	expect(flowview_app_rematerialize(['plugin_flowview_raw_2026065', 'plugin_flowview_queries']))->toBe([]);

	$delete = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => str_starts_with($c['sql'], 'DELETE FROM parallel_database_query_shard_cache')));
	expect($delete)->toHaveCount(1);
	expect($delete[0]['params'])->toBe(['plugin_flowview_raw_2026065']);
	expect(flowview_app_rematerialize([]))->toBe([]);
});

it('reads a partition without app_id as flows without an application, keeping the column name', function () {
	$sql = 'SELECT app_id AS app_id, SUM(bytes) AS bytes FROM t WHERE `app_id` IN (?, ?) GROUP BY app_id';

	expect(flowview_app_safe_sql($sql, 'plugin_flowview_raw_2026001'))->toBe('SELECT CAST(0 AS UNSIGNED) AS app_id, SUM(bytes) AS bytes FROM t WHERE CAST(0 AS UNSIGNED) IN (?, ?) GROUP BY CAST(0 AS UNSIGNED)');
	expect(flowview_nat_safe_sql($sql, 'plugin_flowview_raw_2026001'))->toContain('CAST(0 AS UNSIGNED) AS app_id');

	$GLOBALS['__test_columns']['plugin_flowview_raw_2026002']['app_id'] = true;
	expect(flowview_app_safe_sql($sql, 'plugin_flowview_raw_2026002'))->toBe($sql);
	expect(flowview_app_safe_sql('SELECT bytes FROM t', 'plugin_flowview_raw_2026003'))->toBe('SELECT bytes FROM t');
});

it('colours application fields in the template viewer, and only IANA ids as plain supported', function () {
	$GLOBALS['flow_fieldids']     = [1 => ['column' => 'dOctets']];
	$GLOBALS['flow_fieldids_nat'] = [225];
	$GLOBALS['flow_fieldids_app'] = array_merge(flowview_app_field_keys(), flowview_app_metadata_keys());

	expect(get_colored_field_column(95))->toContain('Supported (Application)');
	expect(get_colored_field_column('5951:151'))->toContain('Supported (Application)');
	expect(get_colored_field_column(1))->toContain('>Supported<');
	expect(get_colored_field_column('5951:1'))->toContain('Not Supported');
});

it('carries on with the other partitions when one can not be backfilled', function () {
	$hour  = strtotime('2026-03-07 12:00:00');
	$slice = 'plugin_flowview_nbar_data_' . gmdate('Y', $hour) . substr('000' . gmdate('z', $hour), -3) . gmdate('H', $hour);
	$raw   = [fv_nbar_data_table($hour), fv_nbar_data_table($hour + 3600)];

	$GLOBALS['__test_columns'][$raw[0]]['app_id'] = true;
	$GLOBALS['__test_columns'][$raw[1]]['app_id'] = true;

	plugin_test_queue_db_result('db_fetch_assoc', array_map(fn ($t) => ['table' => $t], $raw));
	plugin_test_queue_slices([$slice]);
	plugin_test_queue_db_result('db_fetch_assoc', []);

	// the map table, then the update of the first partition fails
	plugin_test_queue_db_result('db_execute', true);
	plugin_test_queue_db_result('db_execute', false);
	plugin_test_queue_db_result('db_execute', true);
	plugin_test_queue_db_result('db_affected_rows', 3);

	expect(flowview_nbar_backfill($hour, $hour + 3600, fn () => null))->toMatchArray(['rows' => 3, 'partitions' => [$raw[1]], 'complete' => []]);
});

it('reports the legacy tables it copied completely, the single table of #295 by its records', function ($first, $last, $complete) {
	$hour  = strtotime('2026-03-07 12:00:00');
	$slice = 'plugin_flowview_nbar_data_' . gmdate('Y', $hour) . substr('000' . gmdate('z', $hour), -3) . gmdate('H', $hour);
	$early = 'plugin_flowview_nbar_data_' . gmdate('Y', $hour - 7200) . substr('000' . gmdate('z', $hour - 7200), -3) . gmdate('H', $hour - 7200);
	$raw   = fv_nbar_data_table($hour);

	$GLOBALS['__test_columns'][$raw]['app_id'] = true;

	plugin_test_queue_db_result('db_fetch_assoc', [['table' => $raw]]);
	plugin_test_queue_slices(['plugin_flowview_nbar_data', $early, $slice]);

	// the ids of the #295 table and its records, the ids of the slice before the range, and of the slice in it
	plugin_test_queue_db_result('db_fetch_assoc', []);
	plugin_test_queue_db_result('db_fetch_row', $first === false ? false : ['first' => $first, 'last' => $last]);
	plugin_test_queue_db_result('db_fetch_assoc', []);

	$result = flowview_nbar_backfill($hour, $hour + 3600, fn () => null);

	expect($result['complete'])->toBe($complete ? ['plugin_flowview_nbar_data', $slice] : [$slice]);
	expect($result['slices'])->toBe(2);
	expect(plugin_test_held_locks())->toBe([]);
})->with([
	'#295 records inside the range'      => [strtotime('2026-03-07 12:00:00'), strtotime('2026-03-07 12:59:00'), true],
	'#295 records before the range'      => [strtotime('2026-03-07 10:00:00'), strtotime('2026-03-07 12:59:00'), false],
	'#295 table that is already empty'   => [null, null, true],
	'#295 records that can not be read'  => [false, null, false],
]);

it('leaves the legacy tables alone while another process works on them', function () {
	plugin_test_hold_lock('flowview_nbar_legacy');

	expect(flowview_nbar_backfill(0, PHP_INT_MAX, fn () => null))->toMatchArray(['busy' => true, 'slices' => 0, 'complete' => []]);
	expect(flowview_nbar_drop_legacy(['plugin_flowview_nbar_data_2026066']))->toBeFalse();
	expect(flowview_nbar_purge_legacy(fn () => null))->toBeFalse();
	expect(implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql')))->not->toContain('DROP TABLE', 'UPDATE `');
});

it('drops only legacy tables, and the id map once none is left', function ($left, $map_dropped) {
	$said = [];

	plugin_test_queue_slices($left);

	expect(flowview_nbar_drop_legacy(['plugin_flowview_nbar_data_202606612', 'plugin_flowview_queries', 'plugin_flowview_nbar_data'], function ($text) use (&$said) {
		$said[] = $text;
	}))->toBe(2);

	$drops = array_values(array_filter(flowview_test_sql('db_execute'), fn ($sql) => str_starts_with($sql, 'DROP')));
	expect($drops)->toBe(array_merge(['DROP TABLE IF EXISTS `plugin_flowview_nbar_data_202606612`', 'DROP TABLE IF EXISTS `plugin_flowview_nbar_data`'], $map_dropped ? ['DROP TABLE IF EXISTS plugin_flowview_app_migrate'] : []));
	expect($said)->toBe(['NBAR legacy: dropped plugin_flowview_nbar_data_202606612', 'NBAR legacy: dropped plugin_flowview_nbar_data']);
})->with([
	'none left'    => [[], true],
	'others left'  => [['plugin_flowview_nbar_data_202606613'], false],
]);

it('drops every legacy table on request, whatever was copied, but keeps the summaries', function () {
	plugin_test_queue_slices(['plugin_flowview_nbar_data', 'plugin_flowview_nbar_data_202606612']);
	plugin_test_queue_slices([]);
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_nbar_names');
	plugin_test_queue_db_result('db_fetch_cell', '');

	expect(flowview_nbar_purge_legacy(fn () => null))->toBe(3);

	$sql = implode("\n", flowview_test_sql('db_execute'));
	expect($sql)->toContain(
		'DROP TABLE IF EXISTS `plugin_flowview_nbar_data`',
		'DROP TABLE IF EXISTS `plugin_flowview_nbar_data_202606612`',
		'DROP TABLE IF EXISTS `plugin_flowview_nbar_names`'
	)->not->toContain('plugin_flowview_nbar_apps', 'plugin_flowview_app_migrate_tables');
	expect(plugin_test_held_locks())->toBe([]);

	// without a reporter, both log what they drop
	plugin_test_reset();
	plugin_test_queue_slices([]);
	flowview_nbar_drop_legacy(['plugin_flowview_nbar_data_202606612']);
	plugin_test_queue_slices([]);
	plugin_test_queue_slices([]);
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_nbar_names');
	flowview_nbar_purge_legacy();

	expect(array_slice($GLOBALS['__test_cacti_log'], -2))->toBe(['NBAR legacy: dropped plugin_flowview_nbar_data_202606612', 'NBAR legacy: dropped plugin_flowview_nbar_names']);
});

it('adds the application columns of the console tables once', function () {
	$GLOBALS['__test_columns']['plugin_flowview_queries']['postnatdestport'] = true;

	foreach (['plugin_flowview_queries', 'plugin_flowview_applications', 'plugin_flowview_device_streams', 'plugin_flowview_device_templates'] as $table) {
		plugin_test_queue_db_result('db_fetch_cell', $table);
	}

	flowview_app_schema_upgrade();

	$sql = implode("\n", flowview_test_sql('db_execute'));
	expect($sql)->toContain(
		"ALTER TABLE plugin_flowview_queries\n\t\t\t\tADD COLUMN applications VARCHAR(255) NOT NULL DEFAULT '' AFTER postnatdestport",
		"ADD COLUMN app_profile VARCHAR(12) NOT NULL DEFAULT 'auto' AFTER version",
		"ADD COLUMN app_profile_detected VARCHAR(12) NOT NULL DEFAULT '' AFTER app_profile",
		"ADD COLUMN has_app TINYINT UNSIGNED NOT NULL DEFAULT '0' AFTER supported",
		"ADD COLUMN last_seen date NOT NULL DEFAULT '1970-01-01' AFTER last_updated",
		'UPDATE plugin_flowview_applications SET last_seen = CURDATE()'
	);

	plugin_test_reset();
	$GLOBALS['__test_columns']['plugin_flowview_queries']['applications']        = true;
	$GLOBALS['__test_columns']['plugin_flowview_queries']['postnatdestport']     = true;
	$GLOBALS['__test_columns']['plugin_flowview_device_streams']['app_profile']  = true;
	$GLOBALS['__test_columns']['plugin_flowview_device_templates']['has_app']    = true;

	// already after the post-NAT filters
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_queries');
	plugin_test_queue_db_result('db_fetch_cell', 'postnatdestport');

	flowview_app_schema_upgrade();
	expect(flowview_test_sql('db_execute'))->toBe([]);
});

it('reports a column it could not add, so the upgrade is not recorded as done', function () {
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_queries');
	plugin_test_queue_db_result('db_execute', false);

	expect(flowview_app_schema_upgrade())->toBeFalse();
	expect(plugin_test_read_source('cli/upgrade.php'))->toMatch("/if \\(!flowview_app_schema_upgrade\\(\\)\\) \\{\\s*throw new RuntimeException.*?\\}\\s*set_config_option\\('flowview_nbar_schema_version'/s");
});

it('keeps only text for the Applications criteria of a Filter', function ($value, $saved) {
	expect(flowview_app_filter_text($value))->toBe($saved);
})->with([
	'names and ids'   => ['  *webex*, 61 ', '*webex*, 61'],
	'an array'        => [['*webex*'], ''],
	'too long'        => [str_repeat('a', 300), str_repeat('a', 255)],
]);

it('moves an applications column an earlier build added at the end to where a fresh install has it', function () {
	$GLOBALS['__test_columns']['plugin_flowview_queries']['applications']    = true;
	$GLOBALS['__test_columns']['plugin_flowview_queries']['postnatdestport'] = true;

	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_queries');
	plugin_test_queue_db_result('db_fetch_cell', 'cutoffoctets');

	flowview_app_schema_upgrade();

	expect(flowview_test_sql('db_execute'))->toBe(["ALTER TABLE plugin_flowview_queries\n\t\t\t\tMODIFY COLUMN applications VARCHAR(255) NOT NULL DEFAULT '' AFTER postnatdestport"]);
});

it('puts app_id with the flow metadata in a new partition, ahead of the counters', function () {
	create_raw_partition('plugin_flowview_raw_2026065');

	$create = array_values(array_filter(flowview_test_sql('db_execute'), fn ($sql) => str_starts_with($sql, 'CREATE TABLE')));

	expect($create)->toHaveCount(1);
	expect($create[0])->toMatch('/`protocol`[^,]*,\s*`app_id`[^,]*,\s*`start_time`.*`flows`/s');
});

it('leaves a partition another process is altering', function () {
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_raw_2026066');
	plugin_test_hold_lock('flowview_alter_plugin_flowview_raw_2026066');

	expect(flowview_app_add_column('plugin_flowview_raw_2026066', 0))->toBeFalse();
	expect(flowview_test_sql('db_execute'))->toBe([]);
});

it('maps only well formed legacy ids that have an application and are not mapped yet', function () {
	plugin_test_queue_db_result('db_fetch_cell_prepared', 9);

	expect(flowview_nbar_legacy_map(['0d0001c7', 'xyz', '0d0', '00000000']))->toBe(0);
	expect(flowview_test_sql('db_execute_prepared'))->toBe([]);
});

it('creates new raw partitions with the application column', function () {
	create_raw_partition('plugin_flowview_raw_2026067');

	expect(implode(' ', flowview_test_sql('db_execute')))->toContain('`app_id` int(10) unsigned');
});

it('queues nothing when none of the partitions whose applications changed is cold', function () {
	$GLOBALS['__test_config']['flowview_parallel_threads'] = '4';
	$GLOBALS['__test_config']['path_php_binary']           = '/usr/bin/php';
	plugin_test_queue_db_result('db_fetch_cell', 'parallel_database_query_shard_cache');

	expect(flowview_app_rematerialize(['plugin_flowview_raw_2026065']))->toBe([])
		->and(flowview_test_sql('db_execute_prepared'))->not->toContain('INSERT IGNORE INTO plugin_flowview_materialize_queue');
});

it('queues every Filter again for the cold partitions whose applications changed, after a run that has them', function () {
	$GLOBALS['__test_config']['flowview_parallel_threads'] = '4';
	$GLOBALS['__test_config']['path_php_binary']           = '/usr/bin/php';
	plugin_test_queue_db_result('db_fetch_cell', 'parallel_database_query_shard_cache');
	plugin_test_queue_db_result('db_fetch_assoc', [['table' => 'plugin_flowview_raw_2026065'], ['table' => 'plugin_flowview_raw_2026340']]);
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['id' => 4]]);
	plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(['status' => 'running', 'partitions' => 'plugin_flowview_raw_2026065']));
	plugin_test_queue_db_result('db_affected_rows', 1);

	expect(flowview_app_rematerialize(['plugin_flowview_raw_2026065']))->toBe([4]);

	// the run already has the partition, but may have cached it before it changed
	$update = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue');

	expect($update)->toHaveCount(1)
		->and(array_slice($update[0]['params'], 0, 2))->toBe([1, 'plugin_flowview_raw_2026065']);
});

describe('the upgrade to applications in the raw partitions', function () {
	// the NBAR tables verify, then the console tables are current
	function flowview_test_upgrade_tables(): void {
		foreach (['plugin_flowview_applications', 'plugin_flowview_nbar_hours', 'plugin_flowview_nbar_apps', 'plugin_flowview_nbar_pairs', 'plugin_flowview_nbar_connections', 'plugin_flowview_nbar_daily_apps', 'plugin_flowview_nbar_daily_pairs', 'plugin_flowview_nbar_daily_connections', 'plugin_flowview_nbar_days', 'plugin_flowview_nbar_seen_upgrade'] as $table) {
			plugin_test_queue_db_result('db_fetch_cell', $table);
		}

		foreach (range(1, 3) as $unused) {
			plugin_test_queue_db_result('db_fetch_cell', '');
		}
	}

	it('gives the live partition its column and backfills the hours not summarised yet', function () {
		$hour = strtotime('2026-03-08 12:00:00');
		$live = fv_nbar_data_table($hour);

		flowview_test_upgrade_tables();

		$GLOBALS['__test_columns'][$live]['app_id'] = true;
		plugin_test_queue_db_result('db_fetch_assoc', [['table' => $live]]);
		plugin_test_queue_db_result('db_fetch_cell', $live);

		for ($i = 0; $i < 6; $i++) {
			plugin_test_queue_db_result('db_fetch_row', ['Field' => 'app_id', 'Type' => 'int(10) unsigned']);
		}

		plugin_test_queue_slices(['plugin_flowview_nbar_data']);
		plugin_test_queue_db_result('db_fetch_row', ['first' => $hour, 'last' => $hour]);
		plugin_test_queue_db_result('db_fetch_assoc', [['table' => $live]]);
		plugin_test_queue_slices(['plugin_flowview_nbar_data']);

		expect(flowview_nbar_upgrade(fn () => null))->toBeTrue();

		$sql = implode("\n", flowview_test_sql());
		expect($sql)->toContain('built < 0 OR built <> revision', 'INNER JOIN `plugin_flowview_nbar_data` s', 's.minute >= ' . $hour);
	});

	it('keeps the summaries of the pending hours without a legacy slice or a partition with app_id', function () {
		$hour   = strtotime('2026-03-08 12:00:00');
		$raw    = [fv_nbar_data_table($hour - 3600), fv_nbar_data_table($hour), fv_nbar_data_table($hour + 3600)];
		$legacy = fn ($t) => 'plugin_flowview_nbar_data_' . gmdate('Y', $t) . substr('000' . gmdate('z', $t), -3) . gmdate('H', $t);

		$GLOBALS['__test_columns'][$raw[0]]['app_id'] = true;
		$GLOBALS['__test_columns'][$raw[1]]['app_id'] = true;
		$GLOBALS['__test_columns'][$raw[2]]['app_id'] = false;

		plugin_test_queue_db_result('db_fetch_assoc', [['hour' => $hour - 3600], ['hour' => $hour], ['hour' => $hour + 3600]]);
		plugin_test_queue_slices([$legacy($hour), $legacy($hour + 3600)]);
		plugin_test_queue_db_result('db_fetch_assoc', array_map(fn ($t) => ['table' => $t], $raw));

		expect(flowview_nbar_keep_unbuildable_hours())->toBe(2);

		$kept = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'));
		expect(array_column($kept, 'params'))->toBe([[$hour - 3600], [$hour + 3600]]);
		expect($kept[0]['sql'])->toContain('SET built = revision, connection_built = revision');

		plugin_test_reset();
		expect(flowview_nbar_keep_unbuildable_hours())->toBe(0);
	});

	it('tries again later while another process works on the legacy tables', function () {
		flowview_test_upgrade_tables();
		plugin_test_hold_lock('flowview_nbar_legacy');

		expect(flowview_nbar_upgrade(fn () => null))->toBeFalse();
		expect(end($GLOBALS['__test_cacti_log']))->toContain('another process is working on the legacy NBAR tables');
	});

	it('stops when the NBAR tables can not be created or the history can not be converted', function () {
		plugin_test_queue_db_result('db_fetch_cell', '');
		expect(flowview_nbar_upgrade())->toBeFalse();

		plugin_test_reset();
		flowview_test_upgrade_tables();
		plugin_test_queue_db_result('db_fetch_row', ['Field' => 'app_id', 'Type' => 'varchar(32)']);

		// the drop of the old lock table and the twelve CREATE TABLE statements succeed, then the first conversion step fails
		foreach (range(1, 13) as $unused) {
			plugin_test_queue_db_result('db_execute', true);
		}
		plugin_test_queue_db_result('db_execute', false);

		expect(flowview_nbar_upgrade(fn () => null))->toBeFalse();

		// the tables are created, but the templates table can not get its application column
		plugin_test_reset();
		flowview_test_upgrade_tables();
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_device_templates');

		foreach (range(1, 11) as $unused) {
			plugin_test_queue_db_result('db_execute', true);
		}
		plugin_test_queue_db_result('db_execute', false);

		expect(flowview_nbar_upgrade(fn () => null))->toBeFalse();
		expect(implode(' ', flowview_test_sql('db_execute')))->not->toContain('ADD COLUMN app_id');
	});
});
