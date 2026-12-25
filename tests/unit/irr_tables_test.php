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

	expect($creates[0])->toContain('`plugin_flowview_irr_route`', "`route` varchar(64) NOT NULL DEFAULT ''", "`member_of` text NOT NULL DEFAULT ''", 'PRIMARY KEY (`route`,`source`,`origin`)', "COMMENT='Holds the basic whois database from RADB'");

	// the address of a role is part of its key, so it keeps a length the key can hold
	$role = array_values(array_filter($creates, fn ($sql) => str_contains($sql, '`plugin_flowview_irr_role`')))[0];

	expect($role)->toContain("`address` varchar(255) NOT NULL DEFAULT ''", "`contact` varchar(255) NOT NULL DEFAULT ''")
		->and(implode("\n", $creates))->toContain("`address` text NOT NULL DEFAULT ''", "`reg_nr` varchar(128) NOT NULL DEFAULT ''", "`prefixlen` varchar(255) NOT NULL DEFAULT ''");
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

/**
 * The SHOW COLUMNS rows of a registry table with the columns it defines, less
 * some, and with the types of some changed.
 */
function irr_test_existing_columns(string $table, array $drop = [], array $types = []): array {
	$catalog = flowview_irr_columns();
	$rows    = [];

	foreach (explode(' ', flowview_irr_tables()[$table]['columns']) as $column) {
		if (!in_array($column, $drop, true)) {
			$rows[] = ['Field' => $column, 'Type' => $types[$column] ?? strtok($catalog[$column], ' '), 'Null' => 'NO', 'Default' => '', 'Extra' => ''];
		}
	}

	return $rows;
}

it('reads the size of a string column from its type or its definition', function () {
	expect(flowview_irr_column_limit('varchar(30)'))->toBe(['size' => 30, 'unit' => 'characters', 'type' => 'varchar(30)'])
		->and(flowview_irr_column_limit("varchar(128) NOT NULL DEFAULT ''"))->toBe(['size' => 128, 'unit' => 'characters', 'type' => 'varchar(128)'])
		->and(flowview_irr_column_limit("text NOT NULL DEFAULT ''"))->toBe(['size' => 65535, 'unit' => 'bytes', 'type' => 'text'])
		->and(flowview_irr_column_capacity('longtext'))->toBe(4294967295)
		->and(flowview_irr_column_limit('int unsigned'))->toBeNull()
		->and(flowview_irr_column_capacity('timestamp'))->toBe(0);
});

/**
 * The rows SHOW INDEX gives for keys, listed in reverse to show their order is read from Seq_in_index.
 *
 * @param array<string, list<string>> $keys The columns of each key, in order
 */
function irr_test_existing_keys(array $keys): array {
	$rows = [];

	foreach ($keys as $name => $columns) {
		foreach ($columns as $index => $column) {
			$rows[] = ['Key_name' => $name, 'Seq_in_index' => $index + 1, 'Column_name' => $column];
		}
	}

	return array_reverse($rows);
}

it('adds the missing columns, keys and widths of the existing tables, and narrows none', function () {
	// route and as_block exist, the other tables do not yet; a wider column than defined is left alone
	plugin_test_queue_db_result('db_fetch_assoc', irr_test_existing_columns('route', ['geoidx'], ['route' => 'varchar(20)', 'descr' => 'longtext']));
	// route_sort is the key of an older release, which held fewer columns
	plugin_test_queue_db_result('db_fetch_assoc', irr_test_existing_keys([
		'PRIMARY'      => ['route', 'source', 'origin'],
		'route'        => ['route'],
		'source'       => ['source'],
		'origin'       => ['origin'],
		'route_sort'   => ['family', 'route_start', 'prefix_len', 'source', 'origin'],
		'source_route' => ['source', 'family', 'route_start', 'prefix_len', 'origin', 'route'],
		'origin_asn'   => ['origin_asn', 'family', 'route_start', 'prefix_len', 'source', 'origin', 'route'],
	]));
	plugin_test_queue_db_result('db_fetch_assoc', irr_test_existing_columns('as_block', ['as_block']));
	plugin_test_queue_db_result('db_fetch_assoc', irr_test_existing_keys(['PRIMARY' => ['as_block', 'source'], 'source' => ['source']]));

	expect(flowview_irr_schema_upgrade())->toBeTrue();

	$alters = array_values(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_starts_with($sql, 'ALTER TABLE')));

	expect($alters)->toBe([
		"ALTER TABLE `plugin_flowview_irr_route` MODIFY COLUMN `route` varchar(64) NOT NULL DEFAULT '', ADD COLUMN `geoidx` varchar(255) NOT NULL DEFAULT '' AFTER `notify`, DROP KEY `route_sort`, ADD KEY `route_sort` (`family`,`route_start`,`prefix_len`,`source`,`origin`,`route`), ADD FULLTEXT KEY `descr_mnt_by` (`descr`,`mnt_by`)",
		"ALTER TABLE `plugin_flowview_irr_as_block` ADD COLUMN `as_block` varchar(32) NOT NULL DEFAULT '' FIRST",
	]);
});

it('reports a table it could not alter', function () {
	plugin_test_queue_db_result('db_fetch_assoc', irr_test_existing_columns('route', ['geoidx']));
	plugin_test_queue_db_result('db_execute', false);

	expect(flowview_irr_schema_upgrade())->toBeFalse();
});
