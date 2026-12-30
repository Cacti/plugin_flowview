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

/**
 * Run the actual materializer functions in an isolated CLI process. A copied
 * CLI and fake cli_check.php prevent any real Cacti initialization or writes.
 *
 * @param string $mode   runner, on, off, dry-run or requests
 * @param array  $filter The saved row seen at execution time
 *
 * @return array The process status, captured stdout and stderr
 */
function plugin_test_materializer_boundary(string $mode, array $filter): array {
	$root  = sys_get_temp_dir() . '/flowview-materialize-boundary-' . bin2hex(random_bytes(8));
	$cli   = $root . '/plugins/flowview/cli/materialize_queries.php';
	$check = $root . '/include/cli_check.php';

	mkdir(dirname($cli), 0700, true);
	mkdir(dirname($check), 0700, true);
	copy(__DIR__ . '/../../cli/materialize_queries.php', $cli);
	copy(__DIR__ . '/../fixtures/materialize_boundary_cli_check.php', $check);

	try {
		$process = proc_open([
			PHP_BINARY, $cli, realpath(__DIR__ . '/../bootstrap-unit.php'),
			$mode, json_encode($filter, JSON_THROW_ON_ERROR),
		], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error  = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		return [proc_close($process), $output, $error];
	} finally {
		unlink($cli);
		unlink($check);
		rmdir(dirname($cli));
		rmdir($root . '/plugins/flowview');
		rmdir($root . '/plugins');
		rmdir($root . '/include');
		rmdir($root);
	}
}

describe('the materializer execution boundaries', function () {
	it('rejects invalid stored Filters before cache purges or shard work', function ($mode, $field, $value) {
		[$status, $output, $error] = plugin_test_materializer_boundary($mode, [
			'id' => 4, 'name' => 'Existing invalid Filter', $field => $value,
		]);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		if ($mode == 'runner') {
			expect($result['result'][0])->toBe('failed')
				->and($result['result'][1])->toContain('Invalid IP address or CIDR in:');
		} else {
			expect($result['result'])->toBe(1)
				->and($result['output'])->toContain('Invalid IP address or CIDR in:');
		}

		// Only the saved Filter was read. No partition/cache/queue SQL or child launch occurred.
		expect($result['calls'])->toHaveCount(1)
			->and($result['calls'][0]['sql'])->toContain('FROM plugin_flowview_queries')
			->and($result['messages'])->toBe([])
			->and($result['exec'])->toBe([]);
	})->with(['runner', 'on', 'off'])->with([
		['sourceip', 'ipv6'], ['destip', '192.0.2.1/-1'],
		['postnatsourceip', '192.0.2.1,-invalid'], ['postnatdestip', '2001:db8::/129'],
	]);

	it('identifies invalid Filter ids in normal CLI output with or without a registered domain', function ($translations, $expected) {
		[$status, $output, $error] = plugin_test_materializer_boundary('requests', [
			'outcomes'     => [4 => 'invalid', 9 => 'invalid', 12 => 'queued'],
			'translations' => $translations,
		]);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($result['output'])->toContain($expected, 'Query(s) 12 are queued.')
			->not->toContain('Query(s) flowview')
			->and($result['calls'])->toBe([])
			->and($result['messages'])->toBe([])
			->and($result['exec'])->toBe([]);
	})->with([
		'unregistered domain' => [[], 'Query(s) 4, 9 have invalid IP fields'],
		'registered domain'   => [['flowview' => []], 'Query(s) 4, 9 have invalid IP fields'],
		'translated message'  => [['flowview' => [
			'Query(s) %s have invalid IP fields and were not queued. Correct the Filters before materializing them.' => 'Invalid captures %s',
		]], 'Invalid captures 4, 9'],
	]);

	it('excludes invalid Filters from the dry run before inspecting partitions', function () {
		[$status, $output, $error] = plugin_test_materializer_boundary('dry-run', [
			'id' => 4, 'sourceip' => 'ipv6',
		]);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($result['result'])->toBe(0)
			->and($result['output'])->toContain('Query(s) 4 have invalid IP fields')
			->not->toContain('Would materialize')
			->and($result['calls'])->toHaveCount(1)
			->and($result['messages'])->toBe([])
			->and($result['exec'])->toBe([]);
	});

	it('relays what a worker prints a whole line at a time and keeps its last error for the Failed message', function () {
		[$status, $output, $error] = plugin_test_materializer_boundary('relay', [
			'first' => "Materializing Query:4 NAT:on\nERROR: The Parallel Query did not",
			'rest'  => " finish within the Maximum Run Time of 3 seconds.\nERROR: Query:4 NAT:on did not return a report.\n",
		]);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($result['result']['partial'])->toBe('ERROR: The Parallel Query did not')
			->and($result['result']['error'])->toBe('Query:4 NAT:on did not return a report.')
			->and($result['output'])->toBe("Materializing Query:4 NAT:on\nERROR: The Parallel Query did not finish within the Maximum Run Time of 3 seconds.\nERROR: Query:4 NAT:on did not return a report.\n");
	});

	it('stops the Filter before its heartbeat or stop check when the database can not be reached again', function () {
		[$status, $output, $error] = plugin_test_materializer_boundary('db-lost-poll', []);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($result['result'])->toBe(['stop' => true, 'lost' => true])
			->and($result['output'])->toContain('ERROR: Query:4 The database could not be reached, so its materialization is stopped')
			->and(array_column($result['calls'], 'fn'))->each->toBe('db_check_reconnect');
	});

	it('stops the worker it runs when the database can not be reached again', function () {
		[$status, $output, $error] = plugin_test_materializer_boundary('db-lost-worker', []);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['result'];

		expect($result['status'])->toBe(130)
			->and($result['lost'])->toBeTrue()
			->and($result['pid'])->toBeGreaterThan(0)
			->and($result['alive'])->toBeFalse()
			->and($result['seconds'])->toBeLessThan(15);
	});

	it('queues the Filter again and stops the runner when the database went away', function ($flagged, $reached, $outcome) {
		[$status, $output, $error] = plugin_test_materializer_boundary('db-lost-finish', ['flagged' => $flagged, 'reached' => $reached]);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result  = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
		$updates = fn ($table) => array_values(array_filter($result['calls'], fn ($call) => str_starts_with($call['sql'] ?? '', "UPDATE $table\n")));

		expect($result['result'])->toBe(['stop' => true, 'result' => 'failed', 'lost' => false, 'current' => 0])
			->and($result['output'])->toContain("Query:4 Materialization $outcome: The database could not be reached.", 'ERROR: The database could not be reached, so the materialization runner stops.')
			->and($updates('plugin_flowview_materialize_runner'))->toHaveCount(1)
			->and($updates('plugin_flowview_materialize_runner')[0]['params'])->toBe(['runner-token']);

		if ($reached) {
			expect($updates('plugin_flowview_materialize_queue'))->toHaveCount(1)
				->and($updates('plugin_flowview_materialize_queue')[0]['params'])->toContain('queued', 'The database could not be reached.');
		} else {
			expect($updates('plugin_flowview_materialize_queue'))->toBe([]);
		}
	})->with([
		'the queue is reached'                         => [true, true, 'ended, and is queued again'],
		'the queue is not reached'                     => [true, false, 'stale'],
		'the connection is only found gone at the end' => [false, false, 'stale'],
	]);

	it('stops the Filter rather than reading its cache when the connection went away as its worker ended', function () {
		[$status, $output, $error] = plugin_test_materializer_boundary('db-lost-after-worker', []);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
		$worker = array_key_last(array_filter($result['calls'], fn ($call) => str_contains($call['sql'] ?? '', 'SET pid = ?')));

		expect($worker)->not->toBeNull()
			->and($result['result'])->toBe(['mode' => 'cancelled', 'lost' => true])
			->and($result['output'])->toContain('ERROR: Query:4 The database could not be reached, so its materialization is stopped')
			->not->toContain('Cached:', 'was cancelled, changed or deleted')
			->and(array_column(array_slice($result['calls'], $worker + 1), 'fn'))->toBe(['db_check_reconnect', 'db_check_reconnect']);
	});

	it('claims no further Filter once a Filter ended with the database gone', function () {
		[$status, $output, $error] = plugin_test_materializer_boundary('db-lost-claimed', []);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
		$claims = array_filter($result['calls'], fn ($call) => str_starts_with($call['sql'] ?? '', 'SELECT query_id') && str_contains($call['sql'], 'FROM plugin_flowview_materialize_queue'));

		expect($result['result'])->toBe(1)
			->and($result['output'])->toContain('Query:4 Materialization stale: The database could not be reached.', 'ERROR: The database could not be reached, so the materialization runner stops.')
			->and($claims)->toHaveCount(1);
	});

	it('claims no Filter while the database can not be reached', function () {
		[$status, $output, $error] = plugin_test_materializer_boundary('db-lost-queue', []);

		expect($status)->toBe(0)->and($error)->toBe('');

		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($result['result'])->toBe(1)
			->and($result['output'])->toContain('ERROR: The database could not be reached, so the materialization runner stops.')
			->and(array_filter($result['calls'], fn ($call) => str_contains($call['sql'] ?? '', 'FROM plugin_flowview_materialize_queue')))->toBe([]);
	});
});
