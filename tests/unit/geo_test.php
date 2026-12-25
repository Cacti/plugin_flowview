<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The AS number and country enrichment of includes/geo.php: reading the
 * IP2Location and CIDR files, loading them, looking addresses up for the
 * collector and the reports, and the AS auto-complete of the Filter editor.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	plugin_test_reset();
	flowview_geo_cache_reset();
	unset($GLOBALS['flowview_geo_cache_size']);
	$GLOBALS['__test_cacti_log'] = [];
	$GLOBALS['__test_exec']      = [];
});

/* a CSV file for an import, removed again after the test */
function plugin_test_geo_file(string $contents): string {
	$file = __DIR__ . '/../fixtures/geo-' . getmypid() . '-' . uniqid() . '.csv';

	file_put_contents($file, $contents);

	$GLOBALS['__test_geo_files'][] = $file;

	return $file;
}

afterEach(function () {
	foreach ($GLOBALS['__test_geo_files'] ?? [] as $file) {
		@unlink($file);
	}

	$GLOBALS['__test_geo_files'] = [];
});

/* the SQL of the calls made so far, in order */
function plugin_test_geo_sql(): array {
	return array_map(fn ($call) => preg_replace('/\s+/', ' ', $call['sql']), array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['fn'], 'db_'))));
}

describe('converting addresses', function () {
	it('converts decimal numbers of up to 128 bits without GMP', function () {
		expect(flowview_geo_dec_to_bin('0'))->toBe(str_repeat("\0", 16))
			->and(flowview_geo_dec_to_bin(' 16777216 '))->toBe(str_repeat("\0", 12) . "\x01\x00\x00\x00")
			->and(flowview_geo_dec_to_bin('42540766411282592856903984951653826560'))->toBe(inet_pton('2001:db8::'))
			->and(flowview_geo_dec_to_bin('340282366920938463463374607431768211455'))->toBe(str_repeat("\xff", 16))
			->and(flowview_geo_dec_to_bin('340282366920938463463374607431768211456'))->toBeFalse()
			->and(flowview_geo_dec_to_bin('1.5'))->toBeFalse()
			->and(flowview_geo_dec_to_bin(''))->toBeFalse();
	});

	it('stores IPv4, IPv4-mapped and IPv6 ranges as INET6_ATON does', function () {
		expect(flowview_geo_decimal_range('16777216', '16777471'))->toBe([inet_pton('1.0.0.0'), inet_pton('1.0.0.255')])
			->and(flowview_geo_decimal_range('281470698520576', '281470698520831'))->toBe([inet_pton('1.0.0.0'), inet_pton('1.0.0.255')])
			->and(flowview_geo_decimal_range('0', '281470681743359'))->toBe([str_repeat("\0", 16), inet_pton('::fffe:ffff:ffff')])
			->and(flowview_geo_decimal_range('42540766411282592856903984951653826560', '42540766490510755371168322545197776895'))->toBe([inet_pton('2001:db8::'), inet_pton('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff')])
			->and(flowview_geo_decimal_range('16777471', '16777216'))->toBeNull()
			->and(flowview_geo_decimal_range('x', '1'))->toBeNull();
	});

	it('works out the range of a CIDR network', function () {
		expect(flowview_geo_cidr_range('192.0.2.0/24'))->toBe([inet_pton('192.0.2.0'), inet_pton('192.0.2.255')])
			->and(flowview_geo_cidr_range('10.200.1.1/9'))->toBe([inet_pton('10.128.0.0'), inet_pton('10.255.255.255')])
			->and(flowview_geo_cidr_range('192.0.2.7'))->toBe([inet_pton('192.0.2.7'), inet_pton('192.0.2.7')])
			->and(flowview_geo_cidr_range('2001:db8::/32'))->toBe([inet_pton('2001:db8::'), inet_pton('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff')])
			->and(flowview_geo_cidr_range('::ffff:192.0.2.0/120'))->toBe([inet_pton('192.0.2.0'), inet_pton('192.0.2.255')])
			->and(flowview_geo_cidr_range('::/100'))->toBe([str_repeat("\0", 16), inet_pton('::fff:ffff')])
			->and(flowview_geo_cidr_range('192.0.2.0/33'))->toBeNull()
			->and(flowview_geo_cidr_range('192.0.2.0/x'))->toBeNull()
			->and(flowview_geo_cidr_range('bogus/8'))->toBeNull();
	});

	it('looks an IPv4-mapped address up as IPv4', function () {
		expect(flowview_geo_addr_bin('::ffff:192.0.2.1'))->toBe(inet_pton('192.0.2.1'))
			->and(flowview_geo_addr_bin(' 192.0.2.1 '))->toBe(inet_pton('192.0.2.1'))
			->and(flowview_geo_addr_bin('2001:db8::1'))->toBe(inet_pton('2001:db8::1'))
			->and(flowview_geo_addr_bin('not an address'))->toBeNull();
	});
});

describe('reading the import files', function () {
	it('reads the IP2Location LITE ASN file and AS lines in CIDR notation', function () {
		expect(flowview_geo_parse_row(['16777216', '16777471', '1.0.0.0/24', '13335', 'CloudFlare Inc'], 'asn'))->toBe([inet_pton('1.0.0.0'), inet_pton('1.0.0.255'), 13335, 'CloudFlare Inc'])
			->and(flowview_geo_parse_row(['192.0.2.0/24', 'AS64500', ' Example '], 'asn'))->toBe([inet_pton('192.0.2.0'), inet_pton('192.0.2.255'), 64500, 'Example'])
			->and(flowview_geo_parse_row(['2001:db8::/32', '64501'], 'asn'))->toBe([inet_pton('2001:db8::'), inet_pton('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'), 64501, ''])
			->and(flowview_geo_parse_row(['192.0.2.0/24', '1', str_repeat('n', 200)], 'asn')[3])->toBe(str_repeat('n', 128));
	});

	it('reads the IP2Location LITE DB1 file and country lines in CIDR notation', function () {
		expect(flowview_geo_parse_row(['16777216', '16777471', 'US', 'United States of America'], 'country'))->toBe([inet_pton('1.0.0.0'), inet_pton('1.0.0.255'), 'US', 'United States of America'])
			->and(flowview_geo_parse_row(['281470698520576', '281470698520831', 'au', 'Australia'], 'country'))->toBe([inet_pton('1.0.0.0'), inet_pton('1.0.0.255'), 'AU', 'Australia'])
			->and(flowview_geo_parse_row(['198.51.100.0/24', 'nl'], 'country'))->toBe([inet_pton('198.51.100.0'), inet_pton('198.51.100.255'), 'NL', '']);
	});

	it('skips headers, comments, unassigned ranges and unusable lines', function ($fields, $type) {
		expect(flowview_geo_parse_row($fields, $type))->toBeNull();
	})->with([
		'a header'                => [['ip_from', 'ip_to', 'country_code', 'country_name'], 'country'],
		'a comment'               => [['# networks'], 'asn'],
		'an unassigned country'   => [['0', '16777215', '-', '-'], 'country'],
		'an unassigned AS'        => [['0', '16777215', '-', '-', '-'], 'asn'],
		'AS number 0'             => [['192.0.2.0/24', '0', 'x'], 'asn'],
		'a 33 bit AS number'      => [['192.0.2.0/24', '4294967296', 'x'], 'asn'],
		'a range without data'    => [['1', '2'], 'country'],
		'a reversed range'        => [['2', '1', 'US'], 'country'],
		'a bad network'           => [['192.0.2.0/40', 'US'], 'country'],
		'a bad country code'      => [['192.0.2.0/24', 'USA'], 'country'],
	]);
});

describe('loading a file', function () {
	it('creates the tables keyed by address family, and the AS names', function () {
		expect(flowview_geo_create_tables())->toBeTrue();

		$sql = plugin_test_geo_sql();

		expect($sql)->toHaveCount(3)
			->and($sql[0])->toContain('CREATE TABLE IF NOT EXISTS `plugin_flowview_geo_asn`', '`family` tinyint(3) unsigned NOT NULL', '`ip_from` varbinary(16) NOT NULL', '`asn` int(10) unsigned', '`as_name` varchar(128)', 'PRIMARY KEY (`family`, `ip_from`)')
			->and($sql[1])->toContain('CREATE TABLE IF NOT EXISTS `plugin_flowview_geo_country`', '`ip_to` varbinary(16) NOT NULL', '`country_code` char(2)', '`country_name` varchar(64)', 'PRIMARY KEY (`family`, `ip_from`)')
			->and($sql[2])->toContain('CREATE TABLE IF NOT EXISTS `plugin_flowview_geo_as_names`', 'PRIMARY KEY (`asn`)');

		plugin_test_reset();
		plugin_test_queue_db_result('db_execute', false);

		expect(flowview_geo_create_tables())->toBeFalse();
	});

	it('replaces a table made before the family led its key, to be loaded again', function () {
		// the AS table exists without the family column, the country table does not exist
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_config']['flowview_geo_asn_loaded'] = '1:2';

		expect(flowview_geo_schema_upgrade())->toBeTrue()
			->and(plugin_test_geo_sql())->toContain('DROP TABLE `plugin_flowview_geo_asn`')
			->and($GLOBALS['__test_config']['flowview_geo_asn_loaded'])->toBe('');

		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_fail_sql'] = ['DROP TABLE `plugin_flowview_geo_asn`'];

		expect(flowview_geo_schema_upgrade())->toBeFalse();

		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_columns']['plugin_flowview_geo_asn']['family']     = true;
		$GLOBALS['__test_columns']['plugin_flowview_geo_country']['family'] = true;

		expect(flowview_geo_schema_upgrade())->toBeTrue()
			->and(implode("\n", plugin_test_geo_sql()))->not->toContain('DROP TABLE');
	});

	it('loads a sorted file into a staging table and swaps it in with the AS names in one RENAME TABLE', function () {
		$GLOBALS['flowview_geo_cache'] = ['asn:x' => null];

		$file = plugin_test_geo_file("\"ip_from\",\"ip_to\",\"cidr\",\"asn\",\"as\"\n\"16777216\",\"16777471\",\"1.0.0.0/24\",\"13335\",\"CloudFlare, Inc\"\n\n\"0\",\"16777215\",\"-\",\"-\",\"-\"\n192.0.2.0/24,64500,Example\n2001:db8::/32,64501,Six\n");

		expect(flowview_geo_import('asn', $file))->toBe(['rows' => 3, 'skipped' => 3, 'overlaps' => 0]);

		$sql = array_map(fn ($statement) => preg_replace('/\s+/', ' ', $statement), plugin_test_geo_sql());

		// after the two table checks and the three CREATE TABLE IF NOT EXISTS of the schema
		expect(array_slice($sql, 5))->toBe([
			'DROP TABLE IF EXISTS `plugin_flowview_geo_asn_load`',
			'CREATE TABLE `plugin_flowview_geo_asn_load` LIKE `plugin_flowview_geo_asn`',
			'INSERT INTO `plugin_flowview_geo_asn_load` (family, ip_from, ip_to, asn, as_name) VALUES (?, ?, ?, ?, ?), (?, ?, ?, ?, ?), (?, ?, ?, ?, ?)',
			'DROP TABLE IF EXISTS `plugin_flowview_geo_as_names_load`',
			'CREATE TABLE `plugin_flowview_geo_as_names_load` LIKE `plugin_flowview_geo_as_names`',
			'INSERT INTO `plugin_flowview_geo_as_names_load` (asn, as_name) SELECT asn, MAX(as_name) FROM `plugin_flowview_geo_asn_load` GROUP BY asn',
			'DROP TABLE IF EXISTS `plugin_flowview_geo_asn_old`',
			'DROP TABLE IF EXISTS `plugin_flowview_geo_as_names_old`',
			'RENAME TABLE `plugin_flowview_geo_asn` TO `plugin_flowview_geo_asn_old`, `plugin_flowview_geo_asn_load` TO `plugin_flowview_geo_asn`, `plugin_flowview_geo_as_names` TO `plugin_flowview_geo_as_names_old`, `plugin_flowview_geo_as_names_load` TO `plugin_flowview_geo_as_names`',
			'DROP TABLE IF EXISTS `plugin_flowview_geo_asn_old`',
			'DROP TABLE IF EXISTS `plugin_flowview_geo_as_names_old`',
		]);

		expect(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO')[0]['params'])->toBe([
			4, inet_pton('1.0.0.0'), inet_pton('1.0.0.255'), 13335, 'CloudFlare, Inc',
			4, inet_pton('192.0.2.0'), inet_pton('192.0.2.255'), 64500, 'Example',
			6, inet_pton('2001:db8::'), inet_pton('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'), 64501, 'Six',
		])->and($GLOBALS['flowview_geo_cache'])->toBe([]);
	});

	it('flattens the overlapping ranges of a routing table dump, the most specific winning', function () {
		$file = plugin_test_geo_file("network,asn,as_name\n10.1.0.0/16,64502,Inner\n10.0.0.0/8,64501,Outer\n10.1.2.0/24,64503,Innermost\n10.0.0.0/8,64504,Same start\n");

		ob_start();
		expect(flowview_geo_import('asn', $file))->toBe(['rows' => 5, 'skipped' => 1, 'overlaps' => 3]);
		ob_end_clean();

		$params = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO `plugin_flowview_geo_asn_load`')[0]['params'];
		$rows   = array_map(fn ($row) => [inet_ntop($row[1]), inet_ntop($row[2]), $row[3]], array_chunk($params, 5));

		expect($rows)->toBe([
			['10.0.0.0', '10.0.255.255', 64504],
			['10.1.0.0', '10.1.1.255', 64502],
			['10.1.2.0', '10.1.2.255', 64503],
			['10.1.3.0', '10.1.255.255', 64502],
			['10.2.0.0', '10.255.255.255', 64504],
		])->and(plugin_test_db_calls('db_execute', 'TRUNCATE TABLE `plugin_flowview_geo_asn_load`'))->toHaveCount(1)
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('3 ranges of the asn file');
	});

	it('stores a large file in batches', function () {
		$lines = '';

		for ($i = 0; $i < FLOWVIEW_GEO_BATCH + 1; $i++) {
			$lines .= sprintf("10.%d.%d.0/24,NL,Netherlands\n", intdiv($i, 256), $i % 256);
		}

		expect(flowview_geo_import('country', plugin_test_geo_file($lines)))->toBe(['rows' => FLOWVIEW_GEO_BATCH + 1, 'skipped' => 0, 'overlaps' => 0]);

		$inserts = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO `plugin_flowview_geo_country_load`');

		expect($inserts)->toHaveCount(2)
			->and($inserts[0]['params'])->toHaveCount(FLOWVIEW_GEO_BATCH * 5)
			->and($inserts[1]['params'])->toHaveCount(5);

		// out of order, so flattened, in batches as well
		plugin_test_reset();

		expect(flowview_geo_import('country', plugin_test_geo_file("192.0.2.0/24,NL\n" . $lines)))->toBe(['rows' => FLOWVIEW_GEO_BATCH + 2, 'skipped' => 0, 'overlaps' => 0])
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO `plugin_flowview_geo_country_load`'))->toHaveCount(2);
	});

	it('keeps the loaded data when the file can not be used', function ($contents, $fail_insert) {
		if ($fail_insert) {
			plugin_test_queue_db_result('db_execute_prepared', false);
		}

		$lines = match ($contents) {
			'many'     => implode('', array_map(fn ($i) => sprintf("10.%d.%d.0/24,NL\n", intdiv($i, 256), $i % 256), range(0, FLOWVIEW_GEO_BATCH + 4))),
			'unsorted' => implode('', array_map(fn ($i) => sprintf("10.%d.%d.0/24,NL\n", intdiv($i, 256), $i % 256), range(FLOWVIEW_GEO_BATCH + 4, 0, -1))),
			default    => $contents,
		};

		expect(flowview_geo_import('country', plugin_test_geo_file($lines)))->toBeFalse();

		$sql = plugin_test_geo_sql();

		expect(end($sql))->toBe('DROP TABLE IF EXISTS `plugin_flowview_geo_as_names_load`')
			->and(implode("\n", $sql))->not->toContain('RENAME TABLE')
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO'))->toHaveCount($fail_insert ? 1 : 0);
	})->with([
		'no usable rows'                         => ["ip_from,ip_to\n", false],
		'the last rows fail to store'            => ["192.0.2.0/24,NL\n", true],
		'a full batch fails to store'            => ['many', true],
		'a full flattened batch fails to store'  => ['unsorted', true],
	]);

	it('keeps the loaded data when the AS names can not be built', function () {
		$GLOBALS['__test_fail_sql'] = ["INSERT INTO `plugin_flowview_geo_as_names_load`\n\t\t\t(asn, as_name)\n\t\t\tSELECT asn, MAX(as_name)\n\t\t\tFROM `plugin_flowview_geo_asn_load`\n\t\t\tGROUP BY asn"];

		expect(flowview_geo_import('asn', plugin_test_geo_file("192.0.2.0/24,64500,Example\n")))->toBeFalse()
			->and(implode("\n", plugin_test_geo_sql()))->not->toContain('RENAME TABLE');
	});

	it('leaves the table in place when it can not be swapped', function () {
		$GLOBALS['__test_fail_sql'][] = 'RENAME TABLE `plugin_flowview_geo_country` TO `plugin_flowview_geo_country_old`, `plugin_flowview_geo_country_load` TO `plugin_flowview_geo_country`';

		expect(flowview_geo_import('country', plugin_test_geo_file("192.0.2.0/24,NL\n")))->toBeFalse();

		$sql = plugin_test_geo_sql();

		expect(end($sql))->toBe('DROP TABLE IF EXISTS `plugin_flowview_geo_as_names_load`');
	});

	it('steps an address forwards and backwards, across bytes and not past the ends', function () {
		expect(inet_ntop((string) flowview_geo_bin_step(inet_pton('10.0.0.255'), 1)))->toBe('10.0.1.0')
			->and(inet_ntop((string) flowview_geo_bin_step(inet_pton('10.1.0.0'), -1)))->toBe('10.0.255.255')
			->and(flowview_geo_bin_step(inet_pton('255.255.255.255'), 1))->toBeNull()
			->and(flowview_geo_bin_step(inet_pton('0.0.0.0'), -1))->toBeNull()
			->and(flowview_geo_family(inet_pton('192.0.2.1')))->toBe(4)
			->and(flowview_geo_family(inet_pton('2001:db8::1')))->toBe(6);
	});

	it('flattens partly overlapping ranges and ranges that reach the last address', function () {
		$range = fn ($from, $to, $asn) => [inet_pton($from), inet_pton($to), $asn, ''];
		$flat  = flowview_geo_flatten([
			$range('10.0.0.1', '10.0.0.10', 1),
			$range('10.0.0.5', '10.0.0.15', 2),
			$range('10.0.0.20', '10.0.0.30', 3),
			$range('255.255.255.0', '255.255.255.255', 4),
			$range('255.255.255.128', '255.255.255.255', 5),
		]);

		expect(array_map(fn ($row) => [inet_ntop($row[0]), inet_ntop($row[1]), $row[2]], $flat['rows']))->toBe([
			['10.0.0.1', '10.0.0.4', 1],
			['10.0.0.5', '10.0.0.15', 2],
			['10.0.0.20', '10.0.0.30', 3],
			['255.255.255.0', '255.255.255.127', 4],
			['255.255.255.128', '255.255.255.255', 5],
		])->and($flat['overlaps'])->toBe(2);
	});
	it('refuses an unknown type and a file it can not read', function () {
		expect(flowview_geo_import('city', __FILE__))->toBeFalse()
			->and(flowview_geo_import('asn', __DIR__ . '/missing-geo.csv'))->toBeFalse()
			->and($GLOBALS['__test_db_calls'])->toBe([]);
	});
});

describe('the import command', function () {
	it('reads the type and the file', function () {
		expect(flowview_geo_cli_args(['--type=ASN', '--file= /data/asn.csv']))->toBe(['type' => 'asn', 'file' => '/data/asn.csv', 'reload' => false, 'show' => '', 'status' => null])
			->and(flowview_geo_cli_args(['--reload']))->toBe(['type' => '', 'file' => '', 'reload' => true, 'show' => '', 'status' => null]);
	});

	it('prints the version or the help', function ($arg, $show) {
		expect(flowview_geo_cli_args(['--type=asn', $arg]))->toMatchArray(['show' => $show, 'status' => 0]);
	})->with([
		['--version', 'version'], ['-V', 'version'], ['-v', 'version'],
		['--help', 'help'], ['-H', 'help'], ['-h', 'help'],
	]);

	it('refuses an unknown option or a missing type or file', function ($args, $error) {
		ob_start();
		$options = flowview_geo_cli_args($args);
		$output  = ob_get_clean();

		expect($options)->toMatchArray(['show' => 'help', 'status' => 1])
			->and($output)->toContain($error);
	})->with([
		'an unknown option' => [['--proceed'], 'ERROR: Invalid Parameter --proceed'],
		'no type'           => [['--file=x.csv'], 'ERROR: You must provide'],
		'an unknown type'   => [['--type=city', '--file=x.csv'], 'ERROR: You must provide'],
		'no file'           => [['--type=asn'], 'ERROR: You must provide'],
	]);

	it('imports under a lock and reports the result', function () {
		ob_start();
		$status = flowview_geo_cli_run('country', plugin_test_geo_file("192.0.2.0/24,NL\n"));
		$output = ob_get_clean();

		expect($status)->toBe(0)
			->and($output)->toMatch('/GEO IMPORT: Time:[\d.]+ Type:country Rows:1 Skipped:0 Overlaps:0 File:geo-/')
			->and(plugin_test_lock_events())->toBe(['register lock_geo_import', 'unregister lock_geo_import']);
	});

	it('fails when the file is not loaded', function () {
		ob_start();
		$status = flowview_geo_cli_run('country', __DIR__ . '/missing-geo.csv');
		$output = ob_get_clean();

		expect($status)->toBe(1)
			->and($output)->toContain('ERROR: The country file')
			->and(plugin_test_held_locks())->toBe([]);
	});

	it('does not run beside another import', function () {
		plugin_test_hold_lock('flowview_geo_import');

		ob_start();
		$status = flowview_geo_cli_run('asn', 'x.csv', 0);
		$output = ob_get_clean();

		expect($status)->toBe(1)
			->and($output)->toContain('Another import')
			->and(end($GLOBALS['__test_cacti_log']))->toContain('as another import is still running')
			->and(plugin_test_db_calls('db_execute', 'DROP TABLE'))->toBe([]);
	});

	it('starts one reload from the poller when a configured file changed, and leaves marking it loaded to the reload', function () {
		$file = plugin_test_geo_file("192.0.2.0/24,64500\n");

		$GLOBALS['__test_config']['flowview_geo_asn_file']     = $file;
		$GLOBALS['__test_config']['flowview_geo_country_file'] = __DIR__ . '/missing-geo.csv';

		expect(flowview_geo_poller_reload('/usr/bin/php'))->toBe(['asn'])
			->and($GLOBALS['__test_exec'])->toHaveCount(1)
			->and($GLOBALS['__test_exec'][0][0])->toBe('/usr/bin/php')
			->and($GLOBALS['__test_exec'][0][1])->toContain('/plugins/flowview/cli/geo_import.php', '--reload')
			->and($GLOBALS['__test_config'])->not->toHaveKey('flowview_geo_asn_loaded');

		$GLOBALS['__test_config']['flowview_geo_asn_loaded'] = filemtime($file) . ':' . filesize($file);

		expect(flowview_geo_poller_reload('/usr/bin/php'))->toBe([])
			->and($GLOBALS['__test_exec'])->toHaveCount(1);
	});

	it('loads both changed files one after the other, and marks only a loaded one', function () {
		$asn     = plugin_test_geo_file("192.0.2.0/24,64500\n");
		$country = plugin_test_geo_file("no usable line\n");

		$GLOBALS['__test_config']['flowview_geo_asn_file']     = $asn;
		$GLOBALS['__test_config']['flowview_geo_country_file'] = $country;

		ob_start();
		$status = flowview_geo_cli_reload();
		ob_end_clean();

		expect($status)->toBe(1)
			->and($GLOBALS['__test_config']['flowview_geo_asn_loaded'])->toBe(filemtime($asn) . ':' . filesize($asn))
			->and($GLOBALS['__test_config'])->not->toHaveKey('flowview_geo_country_loaded')
			->and(plugin_test_lock_events())->toBe(['register lock_geo_import', 'unregister lock_geo_import'])
			// the country file is tried again
			->and(flowview_geo_changed_files())->toBe(['country' => $country]);
	});

	it('leaves the files to the next poller run while another import runs', function () {
		$GLOBALS['__test_config']['flowview_geo_asn_file'] = plugin_test_geo_file("192.0.2.0/24,64500\n");

		plugin_test_hold_lock('flowview_geo_import');

		expect(flowview_geo_cli_reload())->toBe(0)
			->and(plugin_test_db_calls('db_execute', 'CREATE TABLE'))->toBe([])
			->and($GLOBALS['__test_config'])->not->toHaveKey('flowview_geo_asn_loaded');
	});
});

describe('looking addresses up', function () {
	it('finds the range below the address and checks its end', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', ['ip_to' => inet_pton('192.0.2.255'), 'asn' => '64500', 'as_name' => 'Example']);

		expect(flowview_geo_lookup('asn', '192.0.2.10'))->toBe(['asn' => '64500', 'as_name' => 'Example']);

		$call = $GLOBALS['__test_db_calls'][0];

		expect(preg_replace('/\s+/', ' ', $call['sql']))->toBe('SELECT ip_to, asn, as_name FROM plugin_flowview_geo_asn WHERE family = ? AND ip_from <= ? ORDER BY ip_from DESC LIMIT 1')
			->and($call['params'])->toBe([4, inet_pton('192.0.2.10')]);

		plugin_test_queue_db_result('db_fetch_row_prepared', ['ip_to' => inet_pton('2001:db8::ff'), 'country_code' => 'NL', 'country_name' => 'Netherlands']);

		expect(flowview_geo_lookup('country', '2001:db8::1:0'))->toBeNull()
			->and($GLOBALS['__test_db_calls'][1]['params'])->toBe([6, inet_pton('2001:db8::1:0')])
			->and(flowview_geo_lookup('country', '2001:db8::1:0'))->toBeNull()
			->and(flowview_geo_lookup('asn', '192.0.2.10'))->toBe(['asn' => '64500', 'as_name' => 'Example'])
			->and($GLOBALS['__test_db_calls'])->toHaveCount(2);
	});

	it('looks nothing up for a bad address or type', function () {
		expect(flowview_geo_lookup('asn', 'bogus'))->toBeNull()
			->and(flowview_geo_lookup('city', '192.0.2.1'))->toBeNull()
			->and($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('forgets the least recently used address when the cache is full', function () {
		$GLOBALS['flowview_geo_cache_size'] = 2;

		flowview_geo_lookup('asn', '192.0.2.1');
		flowview_geo_lookup('asn', '192.0.2.2');
		flowview_geo_lookup('asn', '192.0.2.1');
		flowview_geo_lookup('asn', '192.0.2.3');

		expect(array_keys($GLOBALS['flowview_geo_cache']))->toBe(['asn:' . inet_pton('192.0.2.1'), 'asn:' . inet_pton('192.0.2.3')])
			->and($GLOBALS['__test_db_calls'])->toHaveCount(3);
	});

	it('fills in the AS number of a flow only when the exporter sent none and the setting is on', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', ['ip_to' => inet_pton('192.0.2.255'), 'asn' => '64500', 'as_name' => 'Example']);
		plugin_test_queue_db_result('db_fetch_row_prepared', ['ip_to' => inet_pton('192.0.2.255'), 'asn' => '64500', 'as_name' => 'Example']);

		expect(flowview_geo_fill_as(0, '192.0.2.1'))->toBe(0)
			->and($GLOBALS['__test_db_calls'])->toBe([]);

		$GLOBALS['__test_config']['flowview_geo_fill_as'] = 'on';

		expect(flowview_geo_fill_as(65000, '192.0.2.1'))->toBe(65000)
			->and($GLOBALS['__test_db_calls'])->toBe([])
			->and(flowview_geo_fill_as(0, '192.0.2.1'))->toBe(64500)
			->and(flowview_geo_fill_as('0', '192.0.2.2'))->toBe(64500)
			->and(flowview_geo_fill_as(0, '198.51.100.1'))->toBe(0)
			->and($GLOBALS['__test_db_calls'])->toHaveCount(3);
	});
});

describe('showing AS names and countries in reports', function () {
	it('names AS numbers from the AS table, then the routing registry, once per request', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['asn' => '64500', 'as_name' => 'EXAMPLE'], ['asn' => '64502', 'as_name' => '']]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['aut_num' => 'AS64501', 'as_name' => 'REGISTRY-NET']]);

		expect(flowview_geo_as_names([64500, '64501', 64502, 0, 64500]))->toBe([64500 => 'EXAMPLE', 64501 => 'REGISTRY-NET', 64502 => '']);

		$calls = $GLOBALS['__test_db_calls'];

		expect($calls)->toHaveCount(2)
			->and($calls[0]['params'])->toBe([64500, 64501, 64502])
			->and($calls[0]['sql'])->toContain('FROM plugin_flowview_geo_as_names', 'WHERE asn IN (?, ?, ?)')
			->and($calls[1]['params'])->toBe(['AS64501', 'AS64502'])
			->and($calls[1]['sql'])->toContain('FROM plugin_flowview_irr_aut_num', 'WHERE aut_num IN (?, ?)')
			->and(flowview_geo_as_names([64502]))->toBe([64502 => ''])
			->and($GLOBALS['__test_db_calls'])->toHaveCount(2);
	});

	it('takes a failed query as no names', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		expect(flowview_geo_as_names([64500]))->toBe([64500 => '']);
	});

	it('looks the AS names of a page up together', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['asn' => '64500', 'as_name' => 'A'], ['asn' => '64501', 'as_name' => 'B']]);

		flowview_geo_prefetch([['src_as' => 64500, 'bytes' => 1], ['dst_as' => 64501], ['flows' => 1]]);

		expect(flowview_geo_as_cell(64500))->toBe('64500 (A)')
			->and(flowview_geo_as_cell('64501'))->toBe('64501 (B)')
			->and($GLOBALS['__test_db_calls'])->toHaveCount(1);
	});

	it('escapes the AS cell and shows a number without a name alone', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['asn' => '64500', 'as_name' => '<b>"Evil" & Co</b>']]);

		expect(flowview_geo_as_cell(64500))->toBe('64500 (&lt;b&gt;&quot;Evil&quot; &amp; Co&lt;/b&gt;)')
			->and(flowview_geo_as_cell(0))->toBe('0');
	});

	it('shows the country of an address only when the setting is on', function () {
		expect(flowview_geo_addr_cell('192.0.2.1'))->toBe('192.0.2.1')
			->and($GLOBALS['__test_db_calls'])->toBe([]);

		$GLOBALS['__test_config']['flowview_geo_show_country'] = 'on';

		plugin_test_queue_db_result('db_fetch_row_prepared', ['ip_to' => inet_pton('192.0.2.255'), 'country_code' => 'NL', 'country_name' => '<Netherlands>']);

		expect(flowview_geo_addr_cell('192.0.2.1'))->toBe('192.0.2.1 <span class="flowviewCountry" title="&lt;Netherlands&gt;">[NL]</span>')
			->and(flowview_geo_addr_cell('<198.51.100.1>'))->toBe('&lt;198.51.100.1&gt;');
	});
});

describe('the AS auto-complete', function () {
	it('validates the term', function ($term, $expected) {
		expect(flowview_geo_asn_term($term))->toBe($expected);
	})->with([
		'a number'            => ['133', ['number' => true, 'value' => '133']],
		'an AS number'        => [' as13335 ', ['number' => true, 'value' => '13335']],
		'a name'              => ['Cloud', ['number' => false, 'value' => 'Cloud']],
		'one letter'          => ['C', null],
		'nothing'             => ['  ', null],
		'too long'            => [str_repeat('a', 65), null],
		'a control character' => ["Clo\x01ud", null],
	]);

	it('matches AS numbers by prefix and names by substring, then the routing registry', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['asn' => '13335', 'as_name' => 'CLOUDFLARENET'], ['asn' => '133', 'as_name' => '']]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['aut_num' => 'AS13335', 'as_name' => 'DUPLICATE'], ['aut_num' => 'AS1330', 'as_name' => 'REG'], ['aut_num' => 'AS-SET', 'as_name' => 'X']]);

		expect(flowview_geo_asn_suggestions('133'))->toBe([
			['value' => '13335', 'label' => '13335 - CLOUDFLARENET'],
			['value' => '133', 'label' => '133'],
			['value' => '1330', 'label' => '1330 - REG'],
		]);

		$calls = $GLOBALS['__test_db_calls'];

		expect(preg_replace('/\s+/', ' ', $calls[0]['sql']))->toBe('SELECT asn, as_name FROM plugin_flowview_geo_as_names WHERE CAST(asn AS CHAR) LIKE ? OR as_name LIKE ? ORDER BY asn LIMIT 20')
			->and($calls[0]['params'])->toBe(['133%', '%133%'])
			->and($calls[1]['sql'])->toContain('FROM plugin_flowview_irr_aut_num', 'WHERE aut_num LIKE ? OR as_name LIKE ?')
			->and($calls[1]['params'])->toBe(['AS133%', '%133%']);
	});

	it('escapes the LIKE wildcards of a name', function () {
		flowview_geo_asn_suggestions('50%_off\\');

		expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(['%50\\%\\_off\\\\%'])
			->and($GLOBALS['__test_db_calls'][0]['sql'])->toContain('WHERE as_name LIKE ?')
			->and($GLOBALS['__test_db_calls'][1]['params'])->toBe(['%50\\%\\_off\\\\%'])
			->and($GLOBALS['__test_db_calls'][1]['sql'])->toContain('WHERE as_name LIKE ?');
	});

	it('returns at most the limit, without asking the registry when the AS table has enough', function () {
		$rows = array_map(fn ($n) => ['asn' => (string) $n, 'as_name' => "NET$n"], range(1, 30));

		plugin_test_queue_db_result('db_fetch_assoc_prepared', $rows);

		expect(flowview_geo_asn_suggestions('NET'))->toHaveCount(20)
			->and($GLOBALS['__test_db_calls'])->toHaveCount(1);

		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		expect(flowview_geo_asn_suggestions('NET', 500))->toBe([])
			->and($GLOBALS['__test_db_calls'][1]['sql'])->toContain('LIMIT 20');
	});

	it('asks nothing for an invalid term', function () {
		expect(flowview_geo_asn_suggestions('x'))->toBe([])
			->and($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('answers with JSON that can not end a script', function () {
		$_REQUEST['term'] = 'evil';

		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['asn' => '64500', 'as_name' => "</script><b>'&\""]]);

		ob_start();
		flowview_geo_ajax_asn();
		$output = ob_get_clean();

		expect($output)->toBe('[{"value":"64500","label":"64500 - \u003C\/script\u003E\u003Cb\u003E\u0027\u0026\u0022"}]')
			->and(json_decode($output, true)[0]['label'])->toBe("64500 - </script><b>'&\"");
	});

	it('adds the auto-complete to the AS fields of the Filter editor in a script with the nonce', function () {
		ob_start();
		flowview_geo_asn_autocomplete_js();
		$output = ob_get_clean();

		expect($output)->toStartWith("<script type='text/javascript' " . plugin_flowview_csp_nonce() . '>')
			->and($output)->toContain("$('#sourceas, #destas').autocomplete(", "action: 'ajax_asn'", "terms.join(',')")
			->and($output)->toEndWith("</script>")
			->and($output)->not->toMatch('/\son[a-z]+=/');
	});
});
