<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * The paths a report takes through run_flow_query() and the Parallel Query:
 * planning a Filter's cache keys, running a report through the parallel
 * query, the request and its shards, a query that times out, a shard worker
 * sharing a scan of the live partition, and the bookkeeping around them.
 * The database is the unit bootstrap's fake, whose results are queued in
 * the order each kind of call is made.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';

	if (!function_exists('cacti_session_close')) { function cacti_session_close() {} }
	if (!function_exists('db_qstr'))             { function db_qstr($value) { return "'" . addslashes((string) $value) . "'"; } }
	if (!function_exists('number_format_i18n'))  { function number_format_i18n($number, $decimals = 0) { return number_format($number, $decimals); } }

	if (!function_exists('raise_message_javascript')) {
		function raise_message_javascript($title, $header, $message, $level = null) {
			$GLOBALS['__test_javascript_messages'][] = array($title, $header, $message, $level);
		}
	}

	if (!function_exists('unregister_process')) {
		function unregister_process($tasktype, $taskname, $taskid = 0, $pid = 0) {
			$GLOBALS['__test_unregistered'][] = array($tasktype, $taskname, $taskid);
		}
	}

	if (!function_exists('array_rekey')) {
		function array_rekey($array, $key, $value) {
			$ret = array();

			foreach ((array) $array as $item) {
				$ret[$item[$key]] = is_array($value) ? array_intersect_key($item, array_flip($value)) : $item[$value];
			}

			return $ret;
		}
	}
});

beforeEach(function () {
	plugin_test_reset();
	$GLOBALS['__test_cacti_log']           = array();
	$GLOBALS['__test_unregistered']        = array();
	$GLOBALS['flowview_requests_in_flight'] = array();
	unset($GLOBALS['flowview_fresh_requests'], $GLOBALS['flowview_partition_allowlist'], $GLOBALS['flowview_error_reported']);
});

function plugin_test_query_filter(array $override = array()): array {
	return array_merge(array(
		'id' => 4, 'name' => 'Top Talkers', 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1,
		'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
		'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
	), $override);
}

/* the partitions of a report, read after includes/arrays.php by run_flow_query() and get_tables_for_query() */
function plugin_test_queue_partitions(array $tables): void {
	foreach ($tables as $table) {
		$GLOBALS['flowview_partition_bounds'][$table] = array('bounds' => array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'table_partition' => ''), 'time' => time());
	}

	$list = array_map(fn ($table) => array('table' => $table), $tables);

	foreach (range(1, 6) as $unused) {
		plugin_test_queue_db_result('db_fetch_assoc', array());
	}

	/* the partitions, their engines, then the newest partition */
	plugin_test_queue_db_result('db_fetch_assoc', $list);
	plugin_test_queue_db_result('db_fetch_assoc', array());
	plugin_test_queue_db_result('db_fetch_assoc', $list);
}

/* runs the packet size summary through the parallel query, with each size seen $packets times */
function plugin_test_run_packet_summary(int $packets): array {
	$names = array(
		'p0To32', 'p32To64', 'p64To96', 'p96To128', 'p128To160', 'p160To192', 'p192To224', 'p224To256', 'p256To288',
		'p288To320', 'p320To352', 'p352To384', 'p384To416', 'p416To448', 'p448To480', 'p480To512', 'p512To544',
		'p544To576', 'p576To1024', 'p1024To1536', 'p1536To2048', 'p2048To2560', 'p2560To3072', 'p3072To3568',
		'p3568To4096', 'p4096To4608', 'p4608ToInfin',
	);

	$GLOBALS['__test_config']['flowview_parallel_threads']      = 4;
	$GLOBALS['__test_config']['flowview_parallel_runlimit']     = 60;
	$GLOBALS['__test_config']['flowview_parallel_time_to_live'] = 21600;

	plugin_test_queue_partitions(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003'));
	plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 99)));

	/* the title, no earlier request, nothing pending, the result, and the map table */
	plugin_test_queue_db_result('db_fetch_cell_prepared', 'Top Talkers');
	plugin_test_queue_db_result('db_fetch_cell_prepared', '');
	plugin_test_queue_db_result('db_fetch_cell_prepared', '0');
	plugin_test_queue_db_result('db_fetch_cell_prepared', json_encode(array(array_fill_keys($names, $packets))));
	plugin_test_queue_db_result('db_fetch_cell_prepared', '');

	/* nothing is still running */
	plugin_test_queue_db_result('db_fetch_cell', '0');

	$output = run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-05 00:00:00'));

	return array($output, plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard'));
}

describe('planning the cache keys of a Filter', function () {
	it('skips invalid saved IP fields quietly in both planning modes', function ($field, $value) {
		foreach ([true, false] as $nat) {
			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter([$field => $value]));

			expect(flowview_plan_filter(4, $nat))->toBe([]);
		}

		expect($GLOBALS['__test_messages'])->toBe([])
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'SELECT name'))->toBe([])
			->and(plugin_test_db_calls('db_execute_prepared', ''))->toBe([]);
	})->with([
		['sourceip', 'ipv6'], ['destip', '192.0.2.1/-1'],
		['postnatsourceip', '192.0.2.1,-invalid'], ['postnatdestip', '2001:db8::/129'],
	]);

	it('memoizes an invalid Filter without messages for callers that need its hashes repeatedly', function () {
		foreach ([true, false] as $nat) {
			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(['sourceip' => 'ipv6']));
		}

		expect(flowview_get_filter_md5sums(4))->toBe(['nat' => [], 'non_nat' => []])
			->and(flowview_get_filter_md5sums(4))->toBe(['nat' => [], 'non_nat' => []])
			->and(plugin_test_db_calls('db_fetch_row_prepared', 'FROM plugin_flowview_queries'))->toHaveCount(2)
			->and($GLOBALS['__test_messages'])->toBe([]);
	});

	it('has a cache key for each map query of a report that has two', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 11)));

		$plan = flowview_plan_filter(4, false);

		expect($plan)->toHaveCount(2)
			->and($plan[0])->not->toBe($plan[1]);
	});

	it('plans a printed report', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 0, 'printed' => 1, 'sortfield' => 'start_time')));

		expect(flowview_plan_filter(4, false))->toHaveCount(1);
	});

	it('takes a printed report from the request for a Filter that has none', function () {
		$_REQUEST['report'] = 'p1';

		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 0)));

		expect(flowview_plan_filter(4, false))->toHaveCount(1);
	});

	it('has no plan for a report that does not exist', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 98)));

		expect(flowview_plan_filter(4, false))->toBe(array());
	});

	it('follows the NAT mode of the request when none is forced', function () {
		$plans = array();

		foreach (array('true', 'false') as $nat) {
			$_REQUEST['usenat'] = $nat;

			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter());

			$plan = array();
			run_flow_query(false, 4, 1704067200, 1704153600, true, null, $plan);
			$plans[$nat] = $plan;
		}

		expect($plans['true'])->toHaveCount(1)
			->and($plans['true'])->not->toBe($plans['false']);
	});
});

describe('running a report', function () {
	it('says when a Filter has no report, and has nothing to show', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 0)));

		expect(run_flow_query(false, 4, 1704067200, 1704153600))->toBeFalse()
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('does not include either a Statistical or Printed Report');
	});

	it('runs the packet size summary through the parallel query and shows it as a table', function () {
		list($output, $shards) = plugin_test_run_packet_summary(4);

		expect($output)->toBeArray()
			->and($output['table'])->toContain('cactiTable')
			->and(substr_count($output['table'], '3.70 %'))->toBe(27)
			->and($shards)->toHaveCount(3)
			->and($shards[0]['params'][2])->toBe('1')
			->and($shards[2]['params'][4])->toBe(FLOWVIEW_LIVE_SHARD_MARKER);
	});

	it('shows the packet size summary as not applicable when no packets were counted', function () {
		list($output) = plugin_test_run_packet_summary(0);

		expect(substr_count($output['table'], 'N/A'))->toBe(27);
	});

	it('keeps the time range in the query of a whole partition, which its cache key leaves out', function () {
		list(, $shards) = plugin_test_run_packet_summary(3);

		$whole = array_values(array_filter($shards, fn ($call) => $call['params'][2] === '1'));

		expect($whole)->not->toBeEmpty()
			->and($whole[0]['params'][5])->toContain('start_time')
			->and(json_decode($whole[0]['params'][6], true))->toContain('2024-01-05 00:00:00');
	});

	it('keeps the time range of every partition in the query without the parallel query', function () {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter());

		run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-05 00:00:00'));

		$parts = explode('UNION ALL', plugin_test_db_calls('db_fetch_assoc_prepared', 'UNION ALL')[0]['sql']);

		// both partitions lie inside the range, and a flow arriving past it before the query runs is still left out
		expect($parts)->toHaveCount(2)
			->and($parts[0])->toContain('start_time')
			->and($parts[1])->toContain('start_time');
	});

	it('reads the bounds of a cold partition again before it leaves out the time range', function () {
		$kept = array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'table_partition' => '');

		// the newest is read as it is hot, then the two cold ones the session bounds made full scans
		plugin_test_queue_db_result('db_fetch_row', $kept);
		plugin_test_queue_db_result('db_fetch_row', array_merge($kept, array('max_date' => '2024-01-06 00:00:00')));
		plugin_test_queue_db_result('db_fetch_row', $kept);

		list(, $shards) = plugin_test_run_packet_summary(3);

		$full = array_column(array_map(fn ($call) => array('table' => $call['params'][3], 'full' => $call['params'][2]), $shards), 'full', 'table');

		// a flow arrived in 2024001 after its bounds were kept, past the end of the range
		expect($full)->toBe(array(
			'plugin_flowview_raw_2024001' => '0',
			'plugin_flowview_raw_2024002' => '1',
			'plugin_flowview_raw_2024003' => '0',
		));
	});

	it('orders equally busy addresses by packed IP before applying the report limit', function (int $statistics, string $column) {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;
		$db = class_exists(Pdo\Sqlite::class) ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
		$register = $db instanceof Pdo\Sqlite ? $db->createFunction(...) : $db->sqliteCreateFunction(...);
		$register('INET6_NTOA', 'inet_ntop', 1);
		$db->exec("CREATE TABLE plugin_flowview_raw_2024001 ({$column}_addr BLOB, {$column}_domain TEXT, {$column}_rdomain TEXT,
			end_time TEXT, bytes INTEGER, flows INTEGER DEFAULT 1, packets INTEGER DEFAULT 1);
			INSERT INTO plugin_flowview_raw_2024001 ({$column}_addr, end_time, bytes) VALUES
			(X'C0000203', '2024-01-02 00:00:00', 12),
			(X'20010DB8000000000000000000000001', '2024-01-02 00:00:01', 12),
			(X'C0000201', '2024-01-02 00:00:02', 40)");
		plugin_test_queue_partitions(['plugin_flowview_raw_2024001']);
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter([
			'statistics' => $statistics, 'includeif' => 2, 'cutofflines' => 2,
		]));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', static function () use ($db) {
			$call      = end($GLOBALS['__test_db_calls']);
			$statement = $db->prepare($call['sql']);
			$statement->execute($call['params']);

			return $statement->fetchAll(PDO::FETCH_ASSOC);
		});

		$output = run_flow_query(false, 4, strtotime('2024-01-02 00:00:00'), strtotime('2024-01-02 00:00:02'));
		expect(array_column($output['data'], $column . '_addr'))->toBe(['192.0.2.1', '2001:db8::1'])
			->and(array_column($output['data'], 'bytes'))->toBe([40, 12]);
	})->with(['Source IP' => [9, 'src'], 'Destination IP' => [8, 'dst']]);

	it('runs a report as one query over the partitions without the parallel query', function () {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter());

		$output = run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-05 00:00:00'));

		$query = plugin_test_db_calls('db_fetch_assoc_prepared', 'UNION ALL');

		expect($output)->toBeFalse()
			->and($query)->toHaveCount(1)
			->and($query[0]['sql'])->toContain('FROM plugin_flowview_raw_2024001')
			->and($query[0]['sql'])->toContain('FROM plugin_flowview_raw_2024002')
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard'))->toBeEmpty();
	});

	it('applies the filter and the date range to every partition without the parallel query', function ($statistics, $maps) {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024002'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => $statistics, 'protocols' => '6')));

		run_flow_query(false, 4, strtotime('2024-01-03 00:00:00'), strtotime('2024-01-03 12:00:00'));

		$query = plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM plugin_flowview_raw_2024002');

		expect($query)->toHaveCount(1);

		preg_match_all('/FROM plugin_flowview_raw_2024002\s+(WHERE .*?)\s+GROUP BY/', $query[0]['sql'], $wheres);

		expect($wheres[1])->toHaveCount($maps);

		foreach ($wheres[1] as $where) {
			expect($where)->toContain('protocol')->toContain('end_time')->not->toContain('WHERE  AND')->not->toContain('WHERE AND');
		}

		expect(cacti_sizeof($query[0]['params']))->toBe(substr_count($query[0]['sql'], '?'));
	})->with(array(
		'a report with one map query'  => array(10, 1),
		'a report with two map queries' => array(11, 2),
	));

	it('applies the Applications filter to every partition, threaded or not', function ($threads) {
		$GLOBALS['__test_config']['flowview_parallel_threads']           = $threads;
		$GLOBALS['__test_config']['flowview_parallel_runlimit']          = 60;
		$GLOBALS['__test_columns']['plugin_flowview_raw_2024002']['app_id'] = true;

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024002'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 27, 'applications' => '*webex*')));

		// the dictionary has one matching application
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 61)));

		if ($threads > 1) {
			foreach (array('Applications', '', '0', json_encode(array()), '') as $value) {
				plugin_test_queue_db_result('db_fetch_cell_prepared', $value);
			}

			plugin_test_queue_db_result('db_fetch_cell', '0');
		}

		run_flow_query(false, 4, strtotime('2024-01-03 00:00:00'), strtotime('2024-01-03 12:00:00'));

		$single = plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM plugin_flowview_raw_2024002');
		$shards = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard');
		$sql    = $threads > 1 ? implode(' ', array_map(fn ($c) => json_encode($c['params']), $shards)) : $single[0]['sql'];
		$params = $threads > 1 ? $sql : $single[0]['params'];

		expect($sql)->toContain('`app_id` IN (?)');
		expect($threads > 1 ? $params : json_encode($params))->toContain('61');
	})->with(array('without the parallel query' => 1, 'with the parallel query' => 4));

	it('starts the filter with the Stream when the Filter is for every Listener', function ($threads) {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = $threads;

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024002'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('device_id' => 0, 'ex_addr' => '192.0.2.1')));

		if ($threads > 1) {
			$GLOBALS['__test_config']['flowview_parallel_runlimit'] = 60;

			/* the title, no earlier request, nothing pending, the result, and the map table, then nothing still running */
			foreach (array('Top Talkers', '', '0', json_encode(array()), '') as $value) {
				plugin_test_queue_db_result('db_fetch_cell_prepared', $value);
			}

			plugin_test_queue_db_result('db_fetch_cell', '0');
		}

		run_flow_query(false, 4, strtotime('2024-01-03 00:00:00'), strtotime('2024-01-03 12:00:00'));

		$sql = implode("\n", array_merge(array_column(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM plugin_flowview_raw_2024002'), 'sql'), array_column(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard'), 'params')[0] ?? array()));

		expect($sql)->toContain('FROM plugin_flowview_raw_2024002 WHERE ex_addr = ?')->not->toMatch('/raw_2024002\s+ex_addr/');
	})->with(array('without the parallel query' => 1, 'with the parallel query' => 4));

	it('shows the packet size summary as a table without the parallel query', function () {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024001'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 99)));
		plugin_test_queue_db_result('db_fetch_row_prepared', array_fill_keys(array(
			'p0To32', 'p32To64', 'p64To96', 'p96To128', 'p128To160', 'p160To192', 'p192To224', 'p224To256', 'p256To288',
			'p288To320', 'p320To352', 'p352To384', 'p384To416', 'p416To448', 'p448To480', 'p480To512', 'p512To544',
			'p544To576', 'p576To1024', 'p1024To1536', 'p1536To2048', 'p2048To2560', 'p2560To3072', 'p3072To3568',
			'p3568To4096', 'p4096To4608', 'p4608ToInfin',
		), 4));

		$output = run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-05 00:00:00'));

		expect($output)->toBeArray()
			->and(substr_count($output['table'], '3.70 %'))->toBe(27)
			->and($output['table'])->not->toContain('N/A');
	});

	it('heads the merged address column of the Source or Destination IP report', function ($statistics) {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024001'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => $statistics)));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('src_addr' => '192.0.2.1', 'flows' => 2, 'bytes' => 200, 'packets' => 4),
		));

		$output = run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-05 00:00:00'));

		expect($output)->toBeArray();

		if ($statistics == 11) {
			expect($output['table'])->toContain('Source/Destination IP');
		} else {
			expect($output['table'])->toContain('>Source IP<')->not->toContain('Source/Destination IP');
		}
	})->with(array('the Source or Destination IP report' => 11, 'the Source IP report' => 9));

	it('shows the AS names and the address countries in a report', function () {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;
		$GLOBALS['__test_config']['flowview_geo_show_country'] = 'on';

		flowview_geo_cache_reset();

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024001'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 21)));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('src_addr' => '192.0.2.1', 'dst_addr' => '198.51.100.1', 'src_as' => 64500, 'dst_as' => 64501, 'flows' => 2, 'bytes' => 200, 'packets' => 4),
		));

		// the AS names of the page together, then the countries of its addresses
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('asn' => 64500, 'as_name' => 'EXAMPLE-NET')));
		plugin_test_queue_db_result('db_fetch_row_prepared', array('ip_to' => inet_pton('192.0.2.255'), 'country_code' => 'NL', 'country_name' => 'Netherlands'));

		$output = run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-05 00:00:00'));

		expect($output['table'])->toContain('64500 (EXAMPLE-NET)', '>64501<', '192.0.2.1 <span class="flowviewCountry" title="Netherlands">[NL]</span>', '>198.51.100.1<')
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM plugin_flowview_geo_as_names'))->toHaveCount(1);
	});

	it('renders the Bytes/Packet column header for non-summary statistical reports', function () {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;

		plugin_test_queue_partitions(array('plugin_flowview_raw_2024001'));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter());
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('flows' => 2, 'bytes' => 200, 'packets' => 4),
		));

		$output = run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-05 00:00:00'));

		expect($output)->toBeArray()
			->and($output['table'])->toContain('Bytes/Packet');
	});

	it('renders an Application report, filtered by application name, with the names of its applications', function () {
		$GLOBALS['__test_config']['flowview_parallel_threads']              = 1;
		$GLOBALS['__test_columns']['plugin_flowview_raw_2024001']['app_id'] = true;
		$GLOBALS['__test_columns']['plugin_flowview_raw_2024002']['app_id'] = true;

		plugin_test_queue_partitions(['plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002']);
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(['statistics' => 27, 'applications' => 'webex*']));

		// the applications the Filter names, the report, then the names of its applications
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['id' => 501]]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['app_id' => 501, 'flows' => 2, 'bytes' => 200, 'packets' => 4]]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['id' => 501, 'namespace' => 'cisco', 'app_key' => '13:453', 'name' => 'webex-meeting']]);

		$output = run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-05 00:00:00'));
		$query  = plugin_test_db_calls('db_fetch_assoc_prepared', 'UNION ALL');
		$lookup = plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM plugin_flowview_applications');

		expect($output)->toBeArray()
			->and($output['table'])->toContain('<th class="left">Application</th>', 'webex-meeting')
			->and($query)->toHaveCount(1)
			->and($query[0]['sql'])->toContain('SELECT app_id AS app_id', 'GROUP BY app_id')
			->and($lookup[0]['params'])->toBe(['webex%']);
	});

	it('plans its own cache for an Application report that names applications', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(['statistics' => 27]));
		$all = flowview_plan_filter(4, false);

		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(['statistics' => 27, 'applications' => '7, 9']));
		$some = flowview_plan_filter(4, false);

		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(['statistics' => 27, 'applications' => 'no-such-app']));
		$none = flowview_plan_filter(4, false);

		// the report before it in the list still plans its own query
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(['statistics' => 26]));
		$prefixes = flowview_plan_filter(4, false);

		expect($all)->toHaveCount(1)
			->and($some)->toHaveCount(1)
			->and($some)->not->toBe($all)
			->and($none)->not->toBe($some)
			->and($prefixes)->toHaveCount(1)
			->and($prefixes)->not->toBe($all);
	});

	it('says a report it does not know is a bug, and has nothing to show', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 98)));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter(array('statistics' => 0, 'printed' => 98)));

		expect(run_flow_query(false, 4, 1704067200, 1704153600))->toBeFalse()
			->and(run_flow_query(false, 4, 1704067200, 1704153600))->toBeFalse()
			->and(array_column($GLOBALS['__test_messages'], 0))->toBe(array('bad_report', 'bad_report'))
			->and($GLOBALS['__test_messages'][0][1])->toContain('Statistical Report 98')
			->and($GLOBALS['__test_messages'][1][1])->toContain('Printed Report 98')
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('contains an invalid Statistical or Printed Report');
	});

	it('has nothing to show for a Filter that is gone', function () {
		$_REQUEST['cutofflines'] = 20;

		expect(run_flow_query(false, 99, 1704067200, 1704153600))->toBeFalse();
	});

	it('bails out for a gone Filter before touching any of its columns', function () {
		// Regression guard: a deleted Filter returns an empty row, so reading
		// $data['cutofflines'] (and friends) warned with "Undefined array key".
		// Daily scheduled reports referencing a removed query hit this path.
		expect(run_flow_query(false, 99, 1704067200, 1704153600))->toBeFalse()
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'SELECT name'))->toBeEmpty();
	});

	it('plans the exporter of the Filter, and the same cache whatever the sort order of the request', function () {
		$plan_for = function (array $filter, array $request) {
			$_REQUEST = $request;

			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_query_filter($filter));

			return flowview_plan_filter(4, false);
		};

		$plain = $plan_for(array(), array());

		expect($plan_for(array('ex_addr' => '10.0.0.5'), array()))->not->toBe($plain)
			->and($plan_for(array(), array('sortfield' => 'packets')))->toBe($plain);
	});
});

describe('a parallel query request', function () {
	$stru = function () {
		$inner = array(
			'sql_query' => 'SELECT src_addr, SUM(bytes) AS bytes', 'sql_where' => '', 'sql_range' => '(`start_time` BETWEEN ? AND ?)',
			'sql_groupby' => 'GROUP BY src_addr', 'sql_having' => '', 'sql_order' => '', 'sql_limit' => '',
			'sql_params' => array(), 'sql_range_params' => array('2024-01-01 00:00:00', '2024-01-05 00:00:00'),
			'sql_start_time' => strtotime('2024-01-01 00:00:00'), 'sql_end_time' => strtotime('2024-01-05 00:00:00'),
		);

		$outer = array('sql_query' => 'SELECT INET6_NTOA(src_addr) AS src_addr, SUM(bytes) AS bytes', 'sql_where' => '', 'sql_groupby' => 'GROUP BY src_addr',
			'sql_having' => '', 'sql_order' => '', 'sql_limit' => 'LIMIT 20', 'sql_params' => array());

		return array($inner, $outer);
	};

	$tables = array(
		'plugin_flowview_raw_2024001' => array('table_name' => 'plugin_flowview_raw_2024001', 'table_partition' => '', 'min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'),
		'plugin_flowview_raw_2024002' => array('table_name' => 'plugin_flowview_raw_2024002', 'table_partition' => '', 'min_date' => '2024-01-03 00:00:00', 'max_date' => '2024-01-03 23:00:00'),
	);

	it('replaces a request a query that timed out left behind', function () use ($stru, $tables) {
		list($inner, $outer) = $stru();

		plugin_test_queue_db_result('db_fetch_cell_prepared', '77');
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'scheduled', 'created' => date('Y-m-d H:i:s', time() - 600)));

		parallel_database_query_request($tables, $inner, $outer);

		$removed = plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query');

		expect(array_filter($removed, fn ($call) => $call['params'] == array('77')))->not->toBeEmpty()
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard'))->toHaveCount(2);
	});

	it('runs the shards again for a materialization instead of reusing a finished request', function () use ($stru, $tables) {
		list($inner, $outer) = $stru();

		$GLOBALS['flowview_fresh_requests'] = true;

		plugin_test_queue_db_result('db_fetch_cell_prepared', '78');
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'complete', 'created' => date('Y-m-d H:i:s')));
		plugin_test_queue_db_result('db_fetch_cell_prepared', 'complete');

		parallel_database_query_request($tables, $inner, $outer);

		expect(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard'))->toHaveCount(2)
			->and($GLOBALS['flowview_requests_made'])->toHaveKey(0);
	});

	it('uses the end of the partition when only its minimum is known', function () use ($stru, $tables) {
		[$inner, $outer]       = $stru();
		$inner['sql_end_time'] = strtotime('2024-01-02 12:00:00');
		unset($tables['plugin_flowview_raw_2024001']['max_date']);

		parallel_database_query_request($tables, $inner, $outer);

		$shards = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard');
		expect($shards[0]['params'][2])->toBe('0');
	});

	it('marks the shard of the live partition so its scan is shared', function () use ($stru, $tables) {
		list($inner, $outer) = $stru();

		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', array(array('table' => 'plugin_flowview_raw_2024001'), array('table' => 'plugin_flowview_raw_2024002')));

		parallel_database_query_request($tables, $inner, $outer);

		$shards = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard');

		expect($shards[0]['params'][2])->toBe('1')
			->and($shards[0]['params'][4])->toBe('')
			->and($shards[1]['params'][2])->toBe('0')
			->and($shards[1]['params'][4])->toBe(FLOWVIEW_LIVE_SHARD_MARKER);
	});

	it('says whether a request is still running', function () {
		plugin_test_queue_db_result('db_fetch_cell_prepared', '2');
		plugin_test_queue_db_result('db_fetch_cell_prepared', '0');

		expect(parallel_database_query_is_running(5))->toBeTrue()
			->and(parallel_database_query_is_running(5))->toBeFalse();
	});

	it('has nothing from the requests of a report with two map queries when there is nothing to reduce', function () {
		$GLOBALS['__test_config']['flowview_parallel_runlimit'] = 60;

		plugin_test_queue_db_result('db_fetch_cell_prepared', '0');
		plugin_test_queue_db_result('db_fetch_cell_prepared', '0');
		plugin_test_queue_db_result('db_fetch_cell', '0');

		expect(parallel_database_query_run(array(5, 6)))->toBe(array())
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'SELECT reduce_query'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_fetch_assoc', 'SELECT map_table, map_create, results'))->toHaveCount(1);
	});

	it('drops the table a request reduced its shards into when it is cleaned up', function () {
		plugin_test_queue_db_result('db_fetch_cell_prepared', 'parallel_database_query_map_5');

		parallel_database_query_cleanup(5, true);

		expect(plugin_test_db_calls('db_execute_prepared', 'DROP TABLE IF EXISTS parallel_database_query_map_5'))->toHaveCount(1);
	});

	it('logs the progress of a shard only when debugging', function () {
		global $debug;

		$saved = $debug;

		$debug = false;
		db_debug('Query 5 and Shard 2 Complete');

		$debug = true;
		db_debug('Query 6 and Shard 1 Complete');

		$debug = $saved;

		expect($GLOBALS['__test_cacti_log'])->toHaveCount(1)
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Query 6 and Shard 1 Complete');
	});

	it('removes the requests that have expired', function () {
		$GLOBALS['__test_config']['flowview_parallel_time_to_live'] = 21600;

		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 7)));

		parallel_database_query_expire();

		expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Expiring Table for Parallel Query Request 7')
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query_shard_cache'))->not->toBeEmpty();
	});
});

describe('the summary of a report', function () {
	it('shows the table of the report, or nothing', function () {
		$report = array('table' => '<table class="cactiTable"></table>');
		$none   = array();

		ob_start();
		flowview_show_summary($report);
		flowview_show_summary($none);

		expect(ob_get_clean())->toBe('<table class="cactiTable"></table>');
	});
});

describe('a parallel query that does not finish in time', function () {
	it('says so in the browser of a web page, and logs it', function () {
		$GLOBALS['__test_javascript_messages'] = array();

		ob_start();
		flowview_report_parallel_timeout(30, true);
		$printed = ob_get_clean();

		expect($printed)->toBe('')
			->and($GLOBALS['__test_javascript_messages'])->toHaveCount(1)
			->and($GLOBALS['__test_javascript_messages'][0][0])->toBe('parallel_query_timeout')
			->and($GLOBALS['__test_javascript_messages'][0][2])->toBe($GLOBALS['__test_cacti_log'][0])
			->and($GLOBALS['__test_javascript_messages'][0][3])->toBe(MESSAGE_LEVEL_ERROR)
			->and(isset($GLOBALS['flowview_error_reported']))->toBeFalse()
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Maximum Run Time of 30 seconds');
	});
	it('says so in words from a script, cleans up, and ends with a failure', function () {
		$GLOBALS['__test_config']['flowview_parallel_runlimit'] = 0;
		$GLOBALS['flowview_requests_in_flight'] = array(5 => 5);

		ob_start();

		try {
			parallel_database_query_run(array(5));
			$status = null;
		} catch (FlowviewTestExit $e) {
			$status = $e->getCode();
		}

		$printed = ob_get_clean();

		expect($status)->toBe(1)
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE parallel_database_query')[0]['params'])->toBe(['failed', 5, 'scheduled'])
			->and($printed)->toContain('did not finish within the Maximum Run Time')
			->and($printed)->not->toContain('<script')
			->and($GLOBALS['flowview_error_reported'])->toBeTrue()
			->and($GLOBALS['flowview_requests_in_flight'])->toBe(array());

		unset($GLOBALS['flowview_error_reported']);
	});
});

describe('cancelling a parallel query', function () {
	it('kills its runner and shard workers and removes them', function () {
		if (!function_exists('posix_kill')) {
			$this->markTestSkipped('The posix extension is not available.');
		}

		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 9, 'pid' => 4999999, 'taskname' => 'db_shard_5')));

		parallel_database_query_cancel(5);

		expect(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM processes'))->toHaveCount(1)
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Killing FlowView Query Process with Task Name:db_shard_5');
	});
});

describe('a shard worker on the live partition', function () {
	$query = array('id' => 5, 'map_table' => 'parallel_database_query_map_5', 'md5sum_tables' => 'abc', 'map_range_params' => json_encode(array('2024-01-01 00:00:00', '2024-01-05 00:00:00')));
	$shard = array('shard_id' => 2, 'full_scan' => 0, 'map_table' => 'plugin_flowview_raw_2024002', 'map_partition' => 'live', 'map_query' => 'SELECT 1', 'map_params' => '[]');

	/* the partition's signature, with its flows inside the range of the query */
	$inside = array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'max_sequence' => 10);

	it('runs the scan once and keeps it for the other panels', function () use ($query, $shard) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', $shard);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('src_addr' => '10.0.0.1', 'bytes' => 5)));

		parallel_database_child_runner(5, 2);

		$task = flowview_lock_task(FLOWVIEW_LIVE_SHARD_LOCK . flowview_live_shard_key($query, $shard));

		expect(plugin_test_db_calls('db_execute_prepared', 'REPLACE INTO parallel_database_query_shard_cache'))->toHaveCount(1)
			->and(plugin_test_lock_events())->toBe(array('register ' . $task, 'unregister ' . $task))
			->and(plugin_test_db_calls('db_execute', 'INSERT INTO parallel_database_query_map_5'))->toHaveCount(1)
			->and($GLOBALS['__test_unregistered'])->toBe(array(array('flowview', $task, 0), array('flowview', 'db_shard_5', 2)));
	});

	it('reuses the scan another worker just ran', function () use ($query, $shard) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', $shard);
		plugin_test_queue_db_result('db_fetch_row_prepared', array('results' => json_encode(array(array('src_addr' => '10.0.0.1', 'bytes' => 5)))));

		parallel_database_child_runner(5, 2);

		expect(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT 1'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute_prepared', 'REPLACE INTO parallel_database_query_shard_cache'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute', 'INSERT INTO parallel_database_query_map_5'))->toHaveCount(1);
	});

	it('serves a cold partition from its cached shard', function () use ($query, $shard, $inside) {
		plugin_test_queue_db_result('db_fetch_row', $inside);
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		plugin_test_queue_db_result('db_fetch_row_prepared', array('min_date' => $inside['min_date'], 'max_date' => $inside['max_date'], 'results' => json_encode(array(array('src_addr' => '10.0.0.1', 'bytes' => 5)))));

		parallel_database_child_runner(5, 2);

		expect(plugin_test_db_calls('db_execute_prepared', 'SET cached_shards = cached_shards + 1'))->toHaveCount(1)
			->and(plugin_test_lock_events())->toBeEmpty()
			->and(plugin_test_db_calls('db_execute', 'INSERT INTO parallel_database_query_map_5'))->toHaveCount(1);
	});

	it('scans a cold partition again when what is cached for it is no result, such as a failed scan once cached as false', function ($cached) use ($query, $shard, $inside) {
		plugin_test_queue_db_result('db_fetch_row', $inside);
		plugin_test_queue_db_result('db_fetch_row', $inside);
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		plugin_test_queue_db_result('db_fetch_row_prepared', array('min_date' => $inside['min_date'], 'max_date' => $inside['max_date'], 'results' => $cached));
		plugin_test_queue_db_result('db_fetch_row_prepared', array());
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('src_addr' => '10.0.0.1', 'bytes' => 5)));

		parallel_database_child_runner(5, 2);

		expect(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query_shard_cache')[0]['params'])->toBe(array('abc', 'plugin_flowview_raw_2024002', ''))
			->and(plugin_test_db_calls('db_execute_prepared', 'SET cached_shards = cached_shards + 1'))->toBeEmpty()
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT 1'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache'))->toHaveCount(1);
	})->with(array('false', 'null', '"[1]"'));

	it('scans a whole cold partition and caches it for the next report', function () use ($query, $shard, $inside) {
		// read before it waits for the partition, and again once it holds it
		plugin_test_queue_db_result('db_fetch_row', $inside);
		plugin_test_queue_db_result('db_fetch_row', $inside);
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		plugin_test_queue_db_result('db_fetch_row_prepared', array());
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('src_addr' => '10.0.0.1', 'bytes' => 5)));

		parallel_database_child_runner(5, 2);

		$cached = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache');

		expect($cached)->toHaveCount(1)
			->and($cached[0]['params'][3])->toBe('2024-01-02 00:00:00')
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT 1'))->toHaveCount(1);
	});

	it('neither uses nor fills the cache once a flow past the range of the query has arrived', function () use ($query, $shard, $inside) {
		plugin_test_queue_db_result('db_fetch_row', array_merge($inside, array('max_date' => '2024-01-06 00:00:00')));
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('src_addr' => '10.0.0.1', 'bytes' => 5)));

		parallel_database_child_runner(5, 2);

		// the map query keeps the range of the query, so the late flow is left out of this report
		expect(plugin_test_db_calls('db_fetch_row_prepared', 'FROM parallel_database_query_shard_cache'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache'))->toBeEmpty()
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT 1'))->toHaveCount(1);
	});

	it('scans a cold partition again when flows were added since its shard was cached', function () use ($query, $shard) {
		plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'max_sequence' => 12));
		plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'max_sequence' => 12));
		$bounds = array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00');

		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($bounds, array('max_sequence' => 10, 'results' => '[]')));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('src_addr' => '10.0.0.1', 'bytes' => 5)));

		parallel_database_child_runner(5, 2);

		expect(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query_shard_cache')[0]['params'])->toBe(array('abc', 'plugin_flowview_raw_2024002', ''))
			->and(plugin_test_db_calls('db_execute_prepared', 'SET cached_shards = cached_shards + 1'))->toBeEmpty()
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT 1'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache'))->toHaveCount(1);
	});

	it('reuses what another request cached while it waited for the partition, rather than scanning it again', function () use ($query, $shard, $inside) {
		plugin_test_queue_db_result('db_fetch_row', $inside);
		plugin_test_queue_db_result('db_fetch_row', $inside);
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		// not cached when it looked, cached by the time it held the partition
		plugin_test_queue_db_result('db_fetch_row_prepared', array());
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($inside, array('results' => json_encode(array(array('src_addr' => '10.0.0.1', 'bytes' => 5))))));

		parallel_database_child_runner(5, 2);

		$task = flowview_lock_task(FLOWVIEW_FULL_SHARD_LOCK . hash('sha256', 'abc|plugin_flowview_raw_2024002|'));

		expect(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT 1'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute_prepared', 'SET cached_shards = cached_shards + 1'))->toHaveCount(1)
			->and(plugin_test_lock_events())->toBe(array('register ' . $task, 'unregister ' . $task));
	});

	it('neither uses nor fills the cache when a flow past the range arrived while it waited for the partition', function () use ($query, $shard, $inside) {
		plugin_test_queue_db_result('db_fetch_row', $inside);
		plugin_test_queue_db_result('db_fetch_row', array_merge($inside, array('max_date' => '2024-01-06 00:00:00')));
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		plugin_test_queue_db_result('db_fetch_row_prepared', array());
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('src_addr' => '10.0.0.1', 'bytes' => 5)));

		parallel_database_child_runner(5, 2);

		expect(plugin_test_db_calls('db_fetch_row_prepared', 'FROM parallel_database_query_shard_cache'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache'))->toBeEmpty()
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT 1'))->toHaveCount(1);
	});

	it('removes what another request cached while it waited when flows were added since, and caches its own scan', function () use ($query, $shard, $inside) {
		plugin_test_queue_db_result('db_fetch_row', array_merge($inside, array('max_sequence' => 12)));
		plugin_test_queue_db_result('db_fetch_row', array_merge($inside, array('max_sequence' => 12)));
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		plugin_test_queue_db_result('db_fetch_row_prepared', array());
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($inside, array('max_sequence' => 10, 'results' => '[]')));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('src_addr' => '10.0.0.1', 'bytes' => 5)));

		parallel_database_child_runner(5, 2);

		// without the removal its own INSERT would fail on the key of the row that is out of date
		expect(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query_shard_cache')[0]['params'])->toBe(array('abc', 'plugin_flowview_raw_2024002', ''))
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT 1'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache'))->toHaveCount(1);
	});

	it('caches a shard with the newest flow read before the scan', function () use ($query, $shard) {
		$GLOBALS['__test_columns']['parallel_database_query_shard_cache'] = array('max_sequence' => true, 'row_count' => true);

		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 1, 'map_partition' => '')));
		plugin_test_queue_db_result('db_fetch_row_prepared', array());
		plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'max_sequence' => 41));
		plugin_test_queue_db_result('db_fetch_cell', 39);
		// a flow arrived while it waited for the partition, and the signature read once it holds it is the one kept
		plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'max_sequence' => 42));
		plugin_test_queue_db_result('db_fetch_cell', 40);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('src_addr' => '10.0.0.1', 'bytes' => 5)));

		parallel_database_child_runner(5, 2);

		$calls     = array_column($GLOBALS['__test_db_calls'], 'sql');
		$signature = array_key_first(array_filter($calls, fn ($sql) => str_contains($sql, 'MAX(sequence)')));
		$scan      = array_key_first(array_filter($calls, fn ($sql) => $sql === 'SELECT 1'));

		$params = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache')[0]['params'];

		// the count is its own statement, so InnoDB still answers the bounds from the index ends
		expect(array_slice($params, 5, 2))->toBe(array(42, 40))
			->and($signature)->toBeLessThan($scan)
			->and($calls[$signature])->not->toContain('COUNT(*)')
			->and(plugin_test_db_calls('db_fetch_cell', 'COUNT(*)'))->toHaveCount(2)
			// the count is read first, so a flow committed between the reads makes the next read scan again
			->and(array_key_first(array_filter($calls, fn ($sql) => str_contains($sql, 'COUNT(*)'))))->toBeLessThan($signature);
	});
});

describe('a shard worker on a partition without flows, or whose scan fails', function () {
	$query = array('id' => 5, 'map_table' => 'parallel_database_query_map_5', 'md5sum_tables' => 'abc', 'map_range_params' => json_encode(array('2024-01-01 00:00:00', '2024-01-05 00:00:00')));
	$shard = array('shard_id' => 2, 'full_scan' => 1, 'map_table' => 'plugin_flowview_raw_2024002', 'map_partition' => '', 'map_query' => 'SELECT 1', 'map_params' => '[]');

	it('caches the empty result of an empty cold partition, with its time window as the bounds', function () use ($query, $shard) {
		$GLOBALS['__test_columns']['parallel_database_query_shard_cache'] = array('max_sequence' => true, 'row_count' => true);
		$empty = array('min_date' => null, 'max_date' => null, 'max_sequence' => null);

		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', $shard);
		plugin_test_queue_db_result('db_fetch_row_prepared', array());
		// read before it waits for the partition, and again once it holds it
		plugin_test_queue_db_result('db_fetch_cell', '0');
		plugin_test_queue_db_result('db_fetch_row', $empty);
		plugin_test_queue_db_result('db_fetch_cell', '0');
		plugin_test_queue_db_result('db_fetch_row', $empty);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array());

		parallel_database_child_runner(5, 2);

		$params = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache')[0]['params'] ?? array();

		expect(array_slice($params, 3, 4))->toBe(array('2024-01-03 00:00:00', '2024-01-04 00:00:00', 0, 0))
			->and(end($params))->toBe('[]')
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE parallel_database_query_shard')[1]['params'][0])->toBe('finished');
	});

	it('neither caches nor finishes a shard whose scan failed, so its request fails', function () use ($query, $shard) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 0)));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		parallel_database_child_runner(5, 2);

		expect(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO parallel_database_query_shard_cache'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute', 'INSERT INTO parallel_database_query_map_5'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE parallel_database_query_shard')[1]['params'][0])->toBe('failed')
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('could not scan plugin_flowview_raw_2024002 for Parallel Query 5');
	});

	it('does not keep a failed scan of the live partition for its other workers', function () use ($query, $shard) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $query);
		plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($shard, array('full_scan' => 0, 'map_partition' => 'live')));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		parallel_database_child_runner(5, 2);

		expect(plugin_test_db_calls('db_execute_prepared', 'REPLACE INTO parallel_database_query_shard_cache'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE parallel_database_query_shard')[1]['params'][0])->toBe('failed');
	});
});

describe('the rest of the partition bookkeeping', function () {
	it('reads every partition when it is asked about many, and notes the old key column', function () {
		$tables = array_map(fn ($i) => sprintf('plugin_flowview_raw_2024%03d', $i), range(1, 101));

		plugin_test_queue_db_result('db_fetch_assoc', array(array('TABLE_NAME' => $tables[0], 'TABLE_COLLATION' => 'latin1_swedish_ci', 'ENGINE' => 'Aria')));
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('TABLE_NAME' => $tables[0], 'COLUMN_NAME' => 'keycol', 'COLUMN_TYPE' => 'int(11)'),
			array('TABLE_NAME' => 'plugin_flowview_raw_2099001', 'COLUMN_NAME' => 'template_id', 'COLUMN_TYPE' => 'int(11)'),
		));

		$pending = flowview_get_pending_partition_alters($tables, 'Aria');

		expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('TABLE_NAME LIKE "plugin_flowview_raw_%"')
			->and($pending[$tables[0]]['alter'])->toContain('DROP KEY keycol');
	});

	it('records the newest partition when nothing rotated but it is not the one recorded', function () {
		$GLOBALS['__test_config']['flowview_last_hot_partition'] = 'plugin_flowview_raw_2024009';

		plugin_test_queue_db_result('db_fetch_assoc', array(array('table' => 'plugin_flowview_raw_2024001'), array('table' => 'plugin_flowview_raw_2024003')));

		expect(flowview_materialize_rotated_partitions())->toBe(array())
			->and($GLOBALS['__test_config']['flowview_last_hot_partition'])->toBe('plugin_flowview_raw_2024003');
	});

	it('keeps the record when there is no Filter to materialize the rotated partitions for', function () {
		$GLOBALS['__test_config']['flowview_parallel_threads']   = 4;
		$GLOBALS['__test_config']['flowview_last_hot_partition'] = 'plugin_flowview_raw_2024001';

		plugin_test_queue_db_result('db_fetch_assoc', array(array('table' => 'plugin_flowview_raw_2024001'), array('table' => 'plugin_flowview_raw_2024003')));

		expect(flowview_materialize_rotated_partitions())->toBe(array())
			->and($GLOBALS['__test_config']['flowview_last_hot_partition'])->toBe('plugin_flowview_raw_2024001');
	});
});
