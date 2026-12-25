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

require_once dirname(__DIR__, 2) . '/setup.php';
require_once dirname(__DIR__, 2) . '/includes/FlowviewQuery.php';

if (!function_exists('is_device_allowed')) {
	function is_device_allowed($device, $user = 0) {
		return $device === 42 && $user === 25;
	}
}

beforeEach(function () {
	plugin_test_reset();

	// every FlowView query runs on a real SQLite database; the hours are in 1970, day 000
	$this->db = class_exists(Pdo\Sqlite::class) ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
	$register = $this->db instanceof Pdo\Sqlite ? $this->db->createFunction(...) : $this->db->sqliteCreateFunction(...);
	$register('DATABASE', static fn () => 'flow');
	$this->db->exec("ATTACH DATABASE ':memory:' AS information_schema;
		CREATE TABLE information_schema.TABLES (TABLE_NAME TEXT, TABLE_SCHEMA TEXT DEFAULT 'flow');
		CREATE TABLE plugin_flowview_device_streams (device_id INT, ex_addr TEXT, host_id INT);
		INSERT INTO plugin_flowview_device_streams VALUES (7, '192.0.2.1', 42), (8, '192.0.2.2', 43)");

	$this->partition = function (string $name, string $rows = ''): void {
		$this->db->exec("CREATE TABLE plugin_flowview_raw_$name (listener_id INT, ex_addr TEXT, src_if INT, dst_if INT, end_time TEXT,
			src_addr BLOB, dst_addr BLOB, bytes INT, packets INT, flows INT, sampling_interval INT, engine_id INT, engine_type INT DEFAULT 0);
			INSERT INTO information_schema.TABLES (TABLE_NAME) VALUES ('plugin_flowview_raw_$name')");

		if ($rows !== '') {
			$this->db->exec("INSERT INTO plugin_flowview_raw_$name (listener_id, ex_addr, src_if, dst_if, end_time, src_addr, dst_addr, bytes, packets, flows, sampling_interval, engine_id) VALUES $rows");
		}
	};
	($this->partition)('197000000', "
		(7, '192.0.2.1', 3, 4, '1970-01-01 00:29:59', X'C0000203', X'C0000201', 50, 2, 1, 1, 0),
		(7, '192.0.2.1', 3, 4, '1970-01-01 00:30:00', X'C0000203', X'C0000201', 8, 2, 1, 1, 0),
		(8, '192.0.2.2', 3, 4, '1970-01-01 00:31:00', X'C0000203', X'C0000201', 500, 5, 1, 1, 0)");
	($this->partition)('197000001', "
		(7, '192.0.2.1', 3, 4, '1970-01-01 01:00:00', X'C0000203', X'C0000201', 4, 1, 1, 100, 0),
		(7, '192.0.2.1', 3, 4, '1970-01-01 01:01:00', X'20010DB8000000000000000000000001', X'C0000201', 12, 4, 2, 0, 0),
		(7, '192.0.2.1', 3, 5, '1970-01-01 01:30:00', X'C0000202', X'C0000209', 400, 1, 1, 10, 0),
		(7, '192.0.2.1', 3, 4, '1970-01-01 01:30:01', X'C0000202', X'C0000201', 9000, 1, 1, 10, 0)");

	$GLOBALS['__test_user_realms']                           = [25 => [101], 26 => [101]];
	$GLOBALS['__test_config']                                = ['auth_method' => 1, 'flowview_partition' => 1];
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared']  = array_fill(0, 100, 1);
	$GLOBALS['__test_db_results']['db_fetch_cell']           = array_fill(0, 100, '8.4.6');
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared'] = array_fill(0, 100, function () {
		$call = end($GLOBALS['__test_db_calls']);

		try {
			$statement = $this->db->prepare($call['sql']);
			$statement->execute($call['params']);

			return $statement->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException) {
			return false;
		}
	});

	$this->talkers = fn (array $options = [], int $since = 1800, int $until = 5400, string $direction = 'ingress', int $if_index = 3, int $user = 25, int $device = 42) => FlowviewQuery::topTalkers($user, $device, $if_index, $direction, $since, $until, $options);
});

afterEach(function () {
	plugin_test_reset();
});

it('merges the partitions, includes both ends of the window and ranks ties by address', function () {
	$result = ($this->talkers)();
	expect($result->error)->toBeNull()->and($result->missing)->toBe([])->and($result->talkers)->toBe([
		['ip' => '192.0.2.2', 'bytes' => 400, 'packets' => 1, 'flows' => 1, 'sampling' => 'known', 'sampling_interval' => 10],
		['ip' => '2001:db8::1', 'bytes' => 12, 'packets' => 4, 'flows' => 2, 'sampling' => 'unknown', 'sampling_interval' => null],
		['ip' => '192.0.2.3', 'bytes' => 12, 'packets' => 3, 'flows' => 2, 'sampling' => 'mixed', 'sampling_interval' => null]
	]);
	expect(array_column(($this->talkers)(['limit' => 2])->talkers, 'bytes'))->toBe([400, 12]);
});

it('groups by destination and follows the direction', function () {
	$result = ($this->talkers)(['group_by' => 'destination_ip'], direction: 'egress', if_index: 4);
	expect(array_column($result->talkers, 'bytes', 'ip'))->toBe(['192.0.2.1' => 24])
		->and(array_column(($this->talkers)(['group_by' => 'destination_ip'])->talkers, 'bytes', 'ip'))->toBe(['192.0.2.9' => 400, '192.0.2.1' => 24]);
});

it('keeps the traffic of a flow without a usable address', function () {
	$this->db->exec("UPDATE plugin_flowview_raw_197000001 SET src_addr = X'' WHERE bytes = 400");
	expect(($this->talkers)(['limit' => 1])->talkers[0])->toMatchArray(['ip' => null, 'bytes' => 400]);
});

it('tells an idle interface from a missing partition and from a failed query', function () {
	$idle = ($this->talkers)(if_index: 9);
	expect([$idle->talkers, $idle->missing, $idle->error])->toBe([[], [], null]);

	$partial = ($this->talkers)(until: 7200 + 60, since: 3660);
	expect($partial->missing)->toBe(['197000002'])->and($partial->talkers[0]['bytes'])->toBe(9400);

	$none = ($this->talkers)(since: 9000, until: 9060);
	expect([$none->talkers, $none->missing, $none->error])->toBe([[], ['197000002'], null]);

	$this->db->exec('DROP TABLE plugin_flowview_raw_197000000');
	$failed = ($this->talkers)();
	expect($failed->error)->toBe('read_failed')->and($failed->talkers)->toBe([]);

	$GLOBALS['__test_db_results']['db_fetch_cell'] = [false];
	expect(($this->talkers)()->error)->toBe('read_failed');
});

it('reads daily partitions, and both kinds around a change of the setting', function () {
	$GLOBALS['__test_config']['flowview_partition'] = 0;
	($this->partition)('1970000', "(7, '192.0.2.1', 3, 4, '1970-01-01 23:45:00', X'C0000204', X'C0000201', 6, 1, 1, 1, 0)");
	expect(($this->talkers)(since: 84600, until: 86399)->talkers[0]['bytes'])->toBe(6)
		->and(($this->talkers)(since: 84600, until: 88200)->missing)->toBe(['1970001'])
		->and(array_column(($this->talkers)()->talkers, 'bytes'))->toBe([400, 12, 12]);

	($this->partition)('1970001');
	($this->partition)('197000023');
	expect(($this->talkers)(since: 84600, until: 88200)->error)->toBeNull();
	($this->partition)('197000100');
	expect(($this->talkers)(since: 84600, until: 88200)->error)->toBe('query_too_large');
});

it('finds the hours of a time zone whose offset has minutes', function () {
	$zone = date_default_timezone_get();

	try {
		date_default_timezone_set('Asia/Kolkata');
		// 01:45 to 02:05 local time touches two hours, though it is within one hour of UTC
		$since = strtotime('1970-01-02 01:45:00');
		expect(($this->talkers)(since: $since, until: $since + 1200)->missing)->toBe(['197000101', '197000102']);
	} finally {
		date_default_timezone_set($zone);
	}
});

it('asks for a choice when two exporters or engines use the interface number', function () {
	$this->db->exec('UPDATE plugin_flowview_device_streams SET host_id = 42');
	expect(($this->talkers)()->error)->toBe('ambiguous_interface')
		->and(($this->talkers)(['listener_id' => 7])->error)->toBeNull()
		->and(($this->talkers)(['exporter' => '192.0.2.2'])->talkers[0]['bytes'])->toBe(500)
		->and(($this->talkers)(['listener_id' => 7, 'exporter' => '192.0.2.2'])->error)->toBe('not_found');

	// the second engine is below the limit, so only the window functions see it
	$this->db->exec('UPDATE plugin_flowview_raw_197000000 SET engine_id = 1');
	expect(($this->talkers)(['listener_id' => 7, 'limit' => 1])->error)->toBe('ambiguous_interface')
		->and(array_column(($this->talkers)(['listener_id' => 7, 'engine_id' => 1])->talkers, 'bytes'))->toBe([8]);

	// engines of two types can have the same number
	$this->db->exec('UPDATE plugin_flowview_raw_197000000 SET engine_id = 0, engine_type = 1');
	expect(($this->talkers)(['listener_id' => 7, 'limit' => 1])->error)->toBe('ambiguous_interface')
		->and(($this->talkers)(['listener_id' => 7, 'engine_id' => 0])->error)->toBe('ambiguous_interface')
		->and(array_column(($this->talkers)(['listener_id' => 7, 'engine_type' => 1, 'engine_id' => 0])->talkers, 'bytes'))->toBe([8])
		->and(array_column(($this->talkers)(['listener_id' => 7, 'engine_type' => 0])->talkers, 'bytes'))->toBe([400, 12, 4]);
});

it('checks the account before it reads any flows', function () {
	expect(($this->talkers)(user: 26)->error)->toBe('not_found')
		->and(($this->talkers)(device: 43)->error)->toBe('not_found')
		->and(($this->talkers)(user: 27)->error)->toBe('access_denied');

	$GLOBALS['__test_config']['auth_method'] = 0;
	expect(($this->talkers)()->error)->toBe('access_denied');

	$GLOBALS['__test_config']['auth_method']                = 1;
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared'] = [''];
	expect(($this->talkers)()->error)->toBe('access_denied');

	$GLOBALS['__test_db_results']['db_fetch_cell_prepared'] = [1, ''];
	expect(($this->talkers)()->error)->toBe('access_denied');
});

it('rejects what it cannot answer', function (array $call, string $error) {
	$result = ($this->talkers)(...$call);
	expect($result->error)->toBe($error)->and($result->talkers)->toBe([]);
})->with([
	'no user'            => [['user' => 0], 'invalid_request'],
	'no device'          => [['device' => 0], 'invalid_request'],
	'no interface'       => [['if_index' => 0], 'invalid_request'],
	'other direction'    => [['direction' => 'both'], 'invalid_request'],
	'empty window'       => [['since' => 5400], 'invalid_request'],
	'negative time'      => [['since' => -1, 'until' => 10], 'invalid_request'],
	'year 10000'         => [['since' => 253402300799, 'until' => 253402300800], 'invalid_request'],
	'mistyped option'    => [[['limits' => 5]], 'invalid_request'],
	'other grouping'     => [[['group_by' => 'protocol']], 'invalid_request'],
	'no rows'            => [[['limit' => 0]], 'invalid_request'],
	'too many rows'      => [[['limit' => 101]], 'invalid_request'],
	'limit as text'      => [[['limit' => '5']], 'invalid_request'],
	'listener 0'         => [[['listener_id' => 0]], 'invalid_request'],
	'exporter host name' => [[['exporter' => 'router']], 'invalid_request'],
	'negative engine'    => [[['engine_id' => -1]], 'invalid_request'],
	'negative type'      => [[['engine_type' => -1]], 'invalid_request'],
	'over an hour'       => [['until' => 5401], 'query_too_large']
]);

it('limits every statement in the way each server understands', function (string $version, string $limit) {
	$GLOBALS['__test_db_results']['db_fetch_cell']           = array_fill(0, 3, $version);
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared'] = [[['device_id' => 7, 'ex_addr' => '192.0.2.1']], [['name' => 'plugin_flowview_raw_197000000']], []];
	expect(($this->talkers)()->error)->toBeNull();
	$reads = array_filter($GLOBALS['__test_db_calls'], static fn ($call) => $call['fn'] === 'db_fetch_assoc_prepared');
	expect($reads)->toHaveCount(3)->each(fn ($read) => $read->sql->toStartWith($limit));
})->with([
	'MariaDB' => ['11.8.3-MariaDB', 'SET STATEMENT max_statement_time=5 FOR SELECT '],
	'MySQL'   => ['8.4.6', 'SELECT /*+ MAX_EXECUTION_TIME(5000) */ ']
]);

it('tells a statement that ran out of time from one that failed, and starts no other', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared'] = [static function () {
		usleep(FlowviewQuery::TIMEOUT * 1000000);

		return false;
	}];
	expect(($this->talkers)()->error)->toBe('timeout');

	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared'] = [static function () {
		usleep(FlowviewQuery::TIMEOUT * 1000000);

		return [['device_id' => 7, 'ex_addr' => '192.0.2.1']];
	}];
	expect(($this->talkers)()->error)->toBe('timeout');
});

describe('the top_talkers.php command', function () {
	beforeEach(function () {
		// the real command runs beside stand-ins for Cacti and for the query, which prints what it was asked
		$this->root  = sys_get_temp_dir() . '/flowview-talkers-' . bin2hex(random_bytes(4));
		$this->files = [
			'include/cli_check.php'                      => "<?php const COPYRIGHT_YEARS = '2026';",
			'plugins/flowview/setup.php'                 => "<?php function flowview_connect(\$maxscale, \$fatal) { return \$maxscale || \$fatal || getenv('FLOWVIEW_DOWN') ? false : null; }
				function plugin_flowview_version() { return ['version' => '9.9']; }",
			'plugins/flowview/includes/FlowviewQuery.php' => "<?php class FlowviewQuery {
				const MAX_LIMIT = 100;
				static function topTalkers(...\$call) {
					return (object) ['talkers' => \$call, 'missing' => [], 'error' => \$call[0] === 9 ? 'access_denied' : null];
				}
			}",
			'plugins/flowview/cli/top_talkers.php'       => file_get_contents(dirname(__DIR__, 2) . '/cli/top_talkers.php')
		];

		foreach ($this->files as $name => $source) {
			@mkdir(dirname($this->root . '/' . $name), 0700, true);
			file_put_contents($this->root . '/' . $name, $source);
		}

		$this->run = function (string ...$arguments): array {
			$process = proc_open([PHP_BINARY, $this->root . '/plugins/flowview/cli/top_talkers.php', ...$arguments],
				[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			$output = stream_get_contents($pipes[1]);
			$errors = stream_get_contents($pipes[2]);

			return [proc_close($process), $output, $errors];
		};
	});

	afterEach(function () {
		foreach (array_keys($this->files) as $name) {
			unlink($this->root . '/' . $name);
		}

		foreach (['plugins/flowview/cli', 'plugins/flowview/includes', 'plugins/flowview', 'plugins', 'include', ''] as $directory) {
			rmdir($this->root . '/' . $directory);
		}
	});

	it('passes every option on and prints JSON', function () {
		[$status, $output] = ($this->run)('--user-id=25', '--device-id=42', '--if-index=3', '--direction=egress', '--since=100', '--until=200',
			'--group-by=destination_ip', '--limit=5', '--listener-id=7', '--exporter=192.0.2.1', '--engine-type=1', '--engine-id=0');
		expect($status)->toBe(0)->and(json_decode($output, true))->toBe(['since' => 100, 'until' => 200, 'talkers' => [25, 42, 3, 'egress', 100, 200,
			['group_by' => 'destination_ip', 'limit' => 5, 'listener_id' => 7, 'exporter' => '192.0.2.1', 'engine_type' => 1, 'engine_id' => 0]], 'missing' => []]);

		$until = json_decode(($this->run)('--user-id=25', '--device-id=42', '--if-index=3', '--direction=egress')[1], true);
		expect($until['until'] - $until['since'])->toBe(900)->and($until['until'])->toBeGreaterThan(time() - 60);
	});

	it('stops on a mistake or an error', function (array $arguments, string $error) {
		[$status, $output, $errors] = ($this->run)(...$arguments);
		expect($status)->toBe(1)->and($output)->toBe('')->and($errors)->toContain($error);
	})->with([
		'nothing'         => [[], 'are required'],
		'mistyped option' => [['--user-id=25', '--interface=3'], '--interface=3'],
		'repeated option' => [['--user-id=25', '--user-id=1'], '--user-id=1'],
		'no value'        => [['--user-id'], '--user-id'],
		'text as number'  => [['--limit=many'], '--limit needs a whole number'],
		'refused'         => [['--user-id=9', '--device-id=42', '--if-index=3', '--direction=egress'], 'access_denied: The user is missing']
	]);

	it('reports a FlowView database it cannot reach', function () {
		putenv('FLOWVIEW_DOWN=1');

		try {
			$result = ($this->run)('--user-id=25', '--device-id=42', '--if-index=3', '--direction=egress');
		} finally {
			putenv('FLOWVIEW_DOWN');
		}
		expect($result[0])->toBe(1)->and($result[2])->toContain('Unable to connect');
	});

	it('prints its usage and version', function () {
		expect(($this->run)('--help')[1])->toContain('usage: top_talkers.php')
			->and(($this->run)('--version')[1])->toBe('FlowView Top Talkers Utility, Version 9.9, 2026' . PHP_EOL);
	});
});
