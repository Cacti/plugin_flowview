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

if (!function_exists('beforeAll')) {
	exit;
}

require_once dirname(__DIR__, 2) . '/setup.php';
require_once dirname(__DIR__, 2) . '/includes/api.php';

if (!function_exists('cacti_session_close')) {
	function cacti_session_close() {
	}
}

if (!function_exists('number_format_i18n')) {
	function number_format_i18n($number, $decimals = 0) {
		return number_format($number, $decimals);
	}
}

if (!function_exists('is_device_allowed')) {
	function is_device_allowed($device, $user = 0) {
		return ($device === 42 && $user === 25) || ($device === 43 && $user === 26);
	}
}

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($name, $event = null) {
		return $event;
	}
}

it('uses one scoped plan in the PHP and Go runners on a disposable flow database', function () {
	if (getenv('FLOWVIEW_API_DISPOSABLE') !== '1') {
		throw new RuntimeException('Start the isolated API runner fixture first.');
	}

	plugin_test_reset();
	$previous = $GLOBALS['flowview_cnn'] ?? null;
	$db       = $GLOBALS['flowview_cnn'] = new PDO('mysql:host=127.0.0.1;dbname=flowview', 'flowview', getenv('MYSQL_PASSWORD'), [
		PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
	]);
	$GLOBALS['__test_user_realms'] = [25 => [101], 26 => [101]];
	$GLOBALS['__test_config']      = ['auth_method' => 1, 'flowview_partition' => 1,
		'flowview_query_service_url'                   => 'http://127.0.0.1:8699', 'flowview_query_service_token' => getenv('FLOWVIEW_QUERY_TOKEN')];
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared'] = array_fill(0, 500, 1);
	$web                                                    = ['user_id' => 25, 'source' => 'web'];
	$cli                                                    = ['user_id' => 25, 'source' => 'cli'];
	$query                                                  = ['device_id' => 42, 'if_index' => 3, 'direction' => 'ingress', 'since' => 1704069000,
		'until'                                                               => 1704072600, 'group_by' => 'source_ip', 'order_by' => 'bytes', 'limit' => 100];
	$tables = [];

	try {
		if ((int) $db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() !== 0) {
			throw new RuntimeException('The runner fixture requires an empty database.');
		}

		// Refuse to reuse any existing tables. Both processes need to see the same rows.
		$create = static function ($name, $definition) use ($db, &$tables) {
			$db->exec("CREATE TABLE $name ($definition)");
			$tables[] = $name;
		};
		$create('parallel_database_query', 'id BIGINT AUTO_INCREMENT PRIMARY KEY, user_id INT, status VARCHAR(10),
			time_to_live BIGINT, map_table VARCHAR(40) DEFAULT "", md5sum_tables VARCHAR(32) DEFAULT "",
			map_range_params VARCHAR(128) DEFAULT "", map_create BLOB, map_query BLOB, reduce_query BLOB, results LONGBLOB');
		$create('parallel_database_query_shard', 'query_id BIGINT, shard_id INT, full_scan INT, map_table VARCHAR(64),
			map_partition VARCHAR(20), map_query BLOB, map_params BLOB');
		$create('plugin_flowview_queries', 'id INT PRIMARY KEY, name VARCHAR(64), enabled VARCHAR(3) DEFAULT "on",
			device_id INT, ex_addr VARCHAR(46), template_id INT DEFAULT -1, statistics INT DEFAULT 9, printed INT DEFAULT 0,
			sortfield VARCHAR(16) DEFAULT "bytes", includeif INT DEFAULT 2, cutofflines INT DEFAULT 100,
			sourceip VARCHAR(64), destip VARCHAR(64), sourceport VARCHAR(32), destport VARCHAR(32),
			sourceas VARCHAR(32), destas VARCHAR(32), sourceinterface VARCHAR(32), destinterface VARCHAR(32),
			protocols VARCHAR(32), applications VARCHAR(32)');
		$db->exec("INSERT INTO plugin_flowview_queries (id, name, device_id, ex_addr, sourceinterface, protocols) VALUES
			(1, 'Web by interface', 0, '-1', '3', '6'), (2, 'Source IP', 7, '192.0.2.1', '3', '6')");
		$create('plugin_flowview_devices', 'id INT, name VARCHAR(64)');
		$create('plugin_flowview_device_templates', 'template_id INT');
		$create('plugin_flowview_device_streams', 'name VARCHAR(64), device_id INT, ex_addr VARCHAR(46), host_id INT, last_packet DATETIME,
			pps INT, rps INT, packets INT, records INT, decode_errors INT, unknown_templates INT');
		$db->exec("INSERT INTO plugin_flowview_device_streams (device_id,ex_addr,host_id,last_packet) VALUES
			(7,'192.0.2.1',42,NOW()), (8,'192.0.2.2',43,NOW())");

		foreach (['plugin_flowview_raw_202400000', 'plugin_flowview_raw_202400001'] as $name) {
			$create($name, 'listener_id INT, ex_addr VARCHAR(46), src_if INT, dst_if INT, start_time DATETIME, end_time TIMESTAMP(6),
				src_domain VARCHAR(64), src_rdomain VARCHAR(64),
				src_addr VARBINARY(16), dst_addr VARBINARY(16), bytes BIGINT, packets BIGINT, flows INT DEFAULT 1,
				sampling_interval INT, engine_id INT, src_port INT DEFAULT 80, dst_port INT DEFAULT 443, protocol INT DEFAULT 6');
		}

		$insert = '(listener_id, ex_addr, src_if, dst_if, end_time, src_addr, dst_addr, bytes, packets, sampling_interval, engine_id)';
		$db->exec("INSERT INTO plugin_flowview_raw_202400000 $insert VALUES
			(7,'192.0.2.1',3,4,'2024-01-01 00:30:00',INET6_ATON('192.0.2.3'),INET6_ATON('192.0.2.1'),8,2,1,0),
			(8,'192.0.2.2',3,4,'2024-01-01 00:31:00',INET6_ATON('192.0.2.4'),INET6_ATON('192.0.2.2'),500,5,1,0)");
		$db->exec("INSERT INTO plugin_flowview_raw_202400001 $insert VALUES
			(7,'192.0.2.1',3,4,'2024-01-01 01:00:00.000001',INET6_ATON('192.0.2.3'),INET6_ATON('192.0.2.1'),4,1,100,0),
			(7,'192.0.2.1',3,4,'2024-01-01 01:29:59.999999',INET6_ATON('2001:db8::1'),INET6_ATON('192.0.2.1'),12,4,0,0),
			(7,'192.0.2.1',3,4,'2024-01-01 01:30:00',INET6_ATON('192.0.2.5'),INET6_ATON('192.0.2.1'),1000,1,1,0)");

		$db->exec(file_get_contents(dirname(__DIR__, 2) . '/includes/api/jobs.sql'));
		$tables[] = 'plugin_flowview_api_jobs';
		expect(fn () => flowview_api_statement('SELECT 1 WHERE SLEEP(1) = 0', [], microtime(true) + 0.05))
			->toThrow(RuntimeException::class, 'TIMEOUT');
		expect((int) flowview_api_statement('SELECT 1')->fetchColumn())->toBe(1);

		foreach (['php', 'service'] as $runner) {
			$GLOBALS['__test_config']['flowview_parallel_backend'] = $runner;
			$page                                                  = FlowAggregationApi::topTalkers($web, $query);
			expect($page)->toBe(FlowQueryApi::run($cli, $query))
				->and(array_column($page['rows'], 'ip'))->toBe(['2001:db8::1', '192.0.2.3'])
				->and(array_column($page['rows'], 'bytes'))->toBe(['12', '12'])
				->and(array_column($page['rows'], 'packets'))->toBe(['4', '3'])
				->and(array_column($page['rows'], 'sampling'))->toBe(['unknown', 'mixed'])
				->and(FlowQueryApi::run(['user_id' => 26] + $cli, ['device_id' => 43] + $query)['rows'][0]['bytes'])->toBe('500')
				->and(FlowQueryApi::run($cli, ['if_index' => 5] + $query)['rows'])->toBe([]);
			$traffic = FlowConversationApi::group($cli, $query);
			expect(array_column($traffic['rows'], 'a_to_b'))->toBe(['12', '0'])
				->and(array_column($traffic['rows'], 'b_to_a'))->toBe(['0', '12'])
				->and(array_column($traffic['rows'], 'a_to_b_packets'))->toBe(['4', '0'])
				->and(array_column($traffic['rows'], 'b_to_a_packets'))->toBe(['0', '3']);
			$shared = ['filter_id' => 1] + $query;
			$other  = ['user_id' => 26] + $cli;
			expect(FlowQueryApi::run($cli, $shared))->toBe($page)
				->and(FlowQueryApi::run($other, ['device_id' => 43] + $shared)['rows'][0]['bytes'])->toBe('500')
				->and(fn () => FlowQueryApi::run($other, $shared))->toThrow(RuntimeException::class, 'NOT_FOUND')
				->and(FlowQueryApi::run($cli, $shared))->toBe($page);
			$job = FlowJobApi::submit($cli, $query);
			expect(FlowJobApi::work())->toBeTrue()
				->and(FlowJobApi::results($cli, $job->id)['rows'])->toEqual($page['rows'])
				->and(FlowCollectorApi::getHealth($cli, ['device_id' => 42])['service'])->toBe($runner === 'php' ? 'disabled' : 'healthy');
			$pages[$runner] = $page;
		}
		expect($pages['service'])->toBe($pages['php'])
			->and((int) $db->query('SELECT COUNT(*) FROM parallel_database_query')->fetchColumn())->toBe(0);

		// Compare the viewer's inclusive End Time filter without changing the fixture.
		$query['inclusive_end'] = true;

		foreach (['php', 'service'] as $runner) {
			$GLOBALS['__test_config']['flowview_parallel_backend'] = $runner;
			$pages[$runner]                                        = FlowQueryApi::run($cli, ['filter_id' => 2] + $query);
			expect(array_column($pages[$runner]['rows'], 'bytes'))->toBe(['1000', '12', '12']);
		}
		expect($pages['service'])->toBe($pages['php']);

		// Match the Cacti connection mode for the legacy report.
		$db->exec("SET SESSION sql_mode = REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', '')");
		$_SESSION['sess_user_id']                              = $web['user_id'];
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;

		// Forward the existing bootstrap's report reads to the same live PDO
		// connection, including the saved Filter, catalogue and aggregation.
		$read = static function () {
			$call      = end($GLOBALS['__test_db_calls']);
			$statement = $call['conn']->prepare($call['sql']);
			$statement->execute($call['params']);

			return match ($call['fn']) {
				'db_fetch_cell_prepared'                => $statement->fetchColumn(),
				'db_fetch_row_prepared', 'db_fetch_row' => $statement->fetch(PDO::FETCH_ASSOC),
				default                                 => $statement->fetchAll(PDO::FETCH_ASSOC)
			};
		};

		foreach (['db_fetch_assoc', 'db_fetch_assoc_prepared', 'db_fetch_cell_prepared', 'db_fetch_row', 'db_fetch_row_prepared'] as $method) {
			$GLOBALS['__test_db_results'][$method] = array_fill(0, 16, $read);
		}

		$report = run_flow_query(false, 2, $query['since'], $query['until']);
		expect(array_column($report['data'], 'src_addr'))->toBe(array_column($pages['php']['rows'], 'ip'));

		foreach (['bytes', 'packets', 'flows'] as $counter) {
			expect(array_column($report['data'], $counter))->toBe(array_column($pages['php']['rows'], $counter));
		}

		if (getenv('FLOWVIEW_BENCHMARK') === '1') {
			// Exactly 10,000 additional records with the same scope and known totals.
			$db->exec('CREATE TEMPORARY TABLE digit (n INT PRIMARY KEY)');
			$db->exec('INSERT INTO digit VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
			$digits = '(SELECT 0 UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
			$db->exec("INSERT INTO plugin_flowview_raw_202400000 $insert
				SELECT 7, '192.0.2.1', 3, 4, '2024-01-01 00:59:59', INET6_ATON('192.0.2.3'), INET6_ATON('192.0.2.1'), 1, 1, 1, 0
				FROM digit a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d");

			// Global counters include service SQL. Only the two runners share this disposable server.
			$questions = static fn () => (int) $db->query("SHOW GLOBAL STATUS LIKE 'Questions'")->fetchColumn(1);

			foreach (['report', 'php', 'service'] as $runner) {
				$counts                                                = [];
				$GLOBALS['__test_config']['flowview_parallel_backend'] = $runner === 'service' ? 'service' : 'php';
				$times                                                 = [];
				$peak                                                  = 0;

				for ($i = -2; $i < 11; $i++) {
					$GLOBALS['__test_db_calls'] = [];

					foreach (['db_fetch_assoc', 'db_fetch_assoc_prepared', 'db_fetch_cell_prepared', 'db_fetch_row', 'db_fetch_row_prepared'] as $method) {
						$GLOBALS['__test_db_results'][$method] = array_fill(0, 16, $runner === 'report' ? $read : 1);
					}

					$before = $questions();
					memory_reset_peak_usage();
					$base  = memory_get_usage();
					$start = hrtime(true);
					$data  = $runner === 'report' ? run_flow_query(false, 2, $query['since'], $query['until'])['data']
						: FlowQueryApi::run($cli, ['filter_id' => 2] + $query)['rows'];
					$elapsed = (hrtime(true) - $start) / 1e6;
					$peak    = max($peak, memory_get_peak_usage() - $base);
					expect(array_column($data, 'bytes'))->toBe(['10012', '1000', '12']);

					if ($i >= 0) {
						$times[]  = $elapsed;
						$counts[] = $questions() - $before - 1;
					}
				}

				sort($times);
				sort($counts);
				fprintf(STDERR, "%s n=11 median=%.3fms p95=%.3fms PHP peak delta=%d bytes SQL questions=%d\n", $runner, $times[5], $times[10], $peak, $counts[5]);
			}
		}
	} finally {
		foreach ($tables as $table) {
			$db->exec("DROP TABLE $table");
		}
		$GLOBALS['flowview_cnn'] = $previous;
		plugin_test_reset();
	}
});
