<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The Internet Routing Registry tables, created by setup.php and the upgrade
 * through includes/irr_tables.php.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/irr_tables.php');
});

beforeEach(function () {
	plugin_test_reset();
});

it('creates every registry table in the fast engine of the raw partitions', function ($engine, $row_format) {
	plugin_test_queue_db_result('db_fetch_assoc', [['ENGINE' => 'Aria'], ['ENGINE' => 'InnoDB']]);
	$GLOBALS['__test_config']['flowview_engine'] = $engine;

	flowview_create_irr_tables();

	$creates = array_values(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_starts_with($sql, 'CREATE TABLE IF NOT EXISTS')));

	expect($creates)->toHaveCount(18);

	foreach ($creates as $sql) {
		expect($sql)->toContain("ENGINE=$engine", $row_format);
	}

	expect($creates[0])->toContain('`plugin_flowview_irr_route`', "`member_of` varchar(30) NOT NULL DEFAULT ''", 'PRIMARY KEY (`route`,`source`,`origin`)', "COMMENT='Holds the basic whois database from RADB'");
	expect(implode("\n", $creates))->toContain("`member_of` varchar(64) NOT NULL DEFAULT ''");
})->with([
	'Aria'   => ['Aria', 'ROW_FORMAT=Page'],
	'InnoDB' => ['InnoDB', 'ROW_FORMAT=Dynamic'],
]);

it('keeps the full role key when the other registry tables use MyISAM', function () {
	plugin_test_queue_db_result('db_fetch_assoc', [['ENGINE' => 'MyISAM'], ['ENGINE' => 'InnoDB']]);
	$GLOBALS['__test_config']['flowview_engine'] = 'MyISAM';

	flowview_create_irr_tables();

	$creates = array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_starts_with($sql, 'CREATE TABLE IF NOT EXISTS'));

	expect($creates)->toHaveCount(18);

	foreach ($creates as $sql) {
		if (str_contains($sql, '`plugin_flowview_irr_role`')) {
			expect($sql)->toContain('ENGINE=InnoDB', 'PRIMARY KEY (`role`,`source`,`address`,`nic_hdl`)');
		} else {
			expect($sql)->toContain('ENGINE=MyISAM');
		}
	}
});
