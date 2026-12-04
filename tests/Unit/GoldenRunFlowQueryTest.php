<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Characterisation tests for run_flow_query().
 *
 * Each case runs a saved Filter through run_flow_query() against the unit
 * bootstrap's fake database and compares everything it did with the trace
 * recorded from the code before it was split up: the value returned, every
 * SQL statement with its parameters, the log, raised messages and notices.
 * See tests/helpers/golden.php.
 *
 * The matrix covers each statistical and printed report, the reports that
 * are not known, planning, each request override, each filter column, the
 * NAT toggle, full and partial partition scans, the serial and the parallel
 * query, and the rendering of every result column.
 */

require_once __DIR__ . '/../helpers/golden.php';

const FV_GOLDEN_T0   = 1704067200; /* 2024-01-01 00:00:00 UTC */
const FV_GOLDEN_T1   = 1704196800; /* 2024-01-02 12:00:00 UTC, inside the partitions */
const FV_GOLDEN_TEND = 1704412800; /* 2024-01-05 00:00:00 UTC */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

/**
 * A saved Filter as the database returns it, with the given columns changed.
 *
 * @param array<string, mixed> $override
 *
 * @return array<string, mixed>
 */
function fv_golden_filter(array $override = array()): array {
	return array_merge(array(
		'id'                => '4',
		'name'              => 'Top Talkers',
		'device_id'         => '0',
		'ex_addr'           => '',
		'template_id'       => '-1',
		'statistics'        => '10',
		'printed'           => '0',
		'sortfield'         => 'bytes',
		'cutofflines'       => '20',
		'cutoffoctets'      => '0',
		'includeif'         => '0',
		'usenat'            => '',
		'sourceip'          => '',
		'sourceinterface'   => '',
		'sourceport'        => '',
		'sourceas'          => '',
		'destip'            => '',
		'destinterface'     => '',
		'destport'          => '',
		'destas'            => '',
		'postnatsourceip'   => '',
		'postnatsourceport' => '',
		'postnatdestip'     => '',
		'postnatdestport'   => '',
		'protocols'         => '',
		'tcpflags'          => '',
		'tosfields'         => '',
	), $override);
}

/**
 * One result row holding every column the report table knows.
 *
 * @return array<string, string>
 */
function fv_golden_full_row(): array {
	return array(
		'start_time'  => '2024-01-02 01:02:03.000000',
		'end_time'    => '2024-01-02 01:02:09.000000',
		'src_domain'  => 'a.example.com',
		'src_rdomain' => 'example.com',
		'dst_domain'  => '',
		'dst_rdomain' => 'example.org',
		'domain'      => '<b>d</b>',
		'rdomain'     => 'r.example',
		'src_addr'    => '10.0.0.1',
		'dst_addr'    => '2001:db8::1',
		'src_port'    => '50000',
		'dst_port'    => '80',
		'src_if'      => '1',
		'dst_if'      => '2',
		'src_as'      => '64512',
		'dst_as'      => '64513',
		'src_prefix'  => '24',
		'dst_prefix'  => '16',
		'protocol'    => '6',
		'tos'         => '16',
		'flags'       => '0x1b',
		'flows'       => '12',
		'bytes'       => '123456',
		'packets'     => '100',
	);
}

/**
 * The packet size buckets of the summary report, each seen $count times.
 *
 * @param int $count
 *
 * @return array<string, int>
 */
function fv_golden_buckets(int $count): array {
	$names = array(
		'p0To32', 'p32To64', 'p64To96', 'p96To128', 'p128To160', 'p160To192', 'p192To224', 'p224To256', 'p256To288',
		'p288To320', 'p320To352', 'p352To384', 'p384To416', 'p416To448', 'p448To480', 'p480To512', 'p512To544',
		'p544To576', 'p576To1024', 'p1024To1536', 'p1536To2048', 'p2048To2560', 'p2560To3072', 'p3072To3568',
		'p3568To4096', 'p4096To4608', 'p4608ToInfin',
	);

	$buckets = array();

	foreach ($names as $index => $name) {
		$buckets[$name] = $count * ($index + 1);
	}

	return $buckets;
}

/**
 * Run run_flow_query() for one case and record what it did.
 *
 * Options:
 *  filter    the saved Filter row, or false when the Filter is gone
 *  request   request variables
 *  args      [session, query id, start, end, plan only, force nat]
 *  threads   flowview_parallel_threads, 1 for the serial query
 *  tables    the raw partitions there are
 *  details   whether each partition's time range is already in the session
 *  ranges    [min date, max date] of named partitions, replacing those of details
 *  results   what the serial query returns (db_fetch_assoc_prepared)
 *  row       what the serial summary query returns (db_fetch_row_prepared)
 *  cells     further db_fetch_cell_prepared results, after the title
 *  running   db_fetch_cell results for the parallel query's wait
 *  cached    a session cache entry for the report
 *
 * @param array<string, mixed> $o
 *
 * @return array<string, mixed>
 */
function fv_golden_run(array $o): array {
	plugin_test_reset();

	$GLOBALS['__test_config']['flowview_parallel_threads']      = $o['threads'] ?? 1;
	$GLOBALS['__test_config']['flowview_parallel_runlimit']     = 60;
	$GLOBALS['__test_config']['flowview_parallel_time_to_live'] = 21600;
	$GLOBALS['flowview_requests_in_flight']                     = array();

	unset($GLOBALS['flowview_fresh_requests'], $GLOBALS['flowview_partition_allowlist'], $GLOBALS['flowview_error_reported']);

	$_REQUEST = $o['request'] ?? array();

	$args = ($o['args'] ?? array()) + array(false, 4, FV_GOLDEN_T0, FV_GOLDEN_TEND, false, null);

	if (isset($o['cached'])) {
		$key = get_flowview_session_key($args[1], $args[2], $args[3]);

		$_SESSION['sess_flowdata'][$key]['data'] = $o['cached'];
	}

	$tables = $o['tables'] ?? array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003');

	if ($o['details'] ?? true) {
		foreach ($tables as $table) {
			$_SESSION['sess_flowview_table_details'][$table] = array(
				'min_date'        => '2024-01-02 00:00:00',
				'max_date'        => '2024-01-02 23:00:00',
				'table_partition' => '',
			);
		}
	} else {
		foreach ($tables as $table) {
			plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-03 00:00:00', 'max_date' => '2024-01-03 23:00:00', 'table_partition' => ''));
		}
	}

	foreach ($o['ranges'] ?? array() as $table => $range) {
		$_SESSION['sess_flowview_table_details'][$table] = array('min_date' => $range[0], 'max_date' => $range[1], 'table_partition' => '');
	}

	$list = array_map(fn ($table) => array('table' => $table), $tables);

	/* includes/arrays.php twice (devices, templates, streams), then the partitions */
	foreach (range(1, 6) as $unused) {
		plugin_test_queue_db_result('db_fetch_assoc', array());
	}

	plugin_test_queue_db_result('db_fetch_assoc', $list);

	if (($o['threads'] ?? 1) > 1) {
		/* the partition engines, then the newest partition */
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', $list);
	}

	$filter = $o['filter'] ?? array();

	plugin_test_queue_db_result('db_fetch_row_prepared', $filter === false ? array() : fv_golden_filter($filter));
	plugin_test_queue_db_result('db_fetch_cell_prepared', 'Top Talkers');

	foreach ($o['cells'] ?? array() as $cell) {
		plugin_test_queue_db_result('db_fetch_cell_prepared', $cell);
	}

	foreach ($o['running'] ?? array() as $cell) {
		plugin_test_queue_db_result('db_fetch_cell', $cell);
	}

	if (isset($o['results'])) {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', $o['results']);
	}

	if (isset($o['row'])) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $o['row']);
	}

	$plan = null;

	$trace = flowview_golden_capture(function () use ($args, &$plan) {
		return run_flow_query($args[0], $args[1], $args[2], $args[3], $args[4], $args[5], $plan);
	});

	$trace['plan'] = $plan;

	return flowview_golden_normalise($trace);
}

/**
 * @return array<string, array<string, mixed>>
 */
function fv_golden_run_flow_query_cases(): array {
	$talkers = array(
		array('src_addr' => '10.0.0.1', 'dst_addr' => '10.0.0.2', 'src_domain' => 'a.example', 'dst_domain' => '', 'flows' => '3', 'bytes' => '3000', 'packets' => '30'),
		array('src_addr' => '10.0.0.3', 'dst_addr' => '10.0.0.4', 'src_domain' => '', 'dst_domain' => 'b.example', 'flows' => '1', 'bytes' => '64', 'packets' => '1'),
	);

	$cases = array(
		'no query id'                         => array('args' => array(false, 0)),
		'a cached report'                     => array('args' => array(true), 'cached' => array('from' => 'the session')),
		'the session asked for but not cached'=> array('args' => array(true), 'results' => $talkers),
		'a Filter that is gone'               => array('filter' => false),
		'a Filter with no report'             => array('filter' => array('statistics' => '0', 'printed' => '0')),
		'a Filter with no report, planned'    => array('filter' => array('statistics' => '0', 'printed' => '0'), 'args' => array(false, 4, FV_GOLDEN_T0, FV_GOLDEN_TEND, true)),
		'an unknown statistical report'       => array('filter' => array('statistics' => '13')),
		'an unknown statistical report, planned' => array('filter' => array('statistics' => '13'), 'args' => array(false, 4, FV_GOLDEN_T0, FV_GOLDEN_TEND, true)),
		'an unknown printed report'           => array('filter' => array('statistics' => '0', 'printed' => '3')),
		'no partitions'                       => array('tables' => array(), 'results' => $talkers),
		'partition ranges read from the database' => array('details' => false, 'results' => $talkers),
		'a partial scan'                      => array('args' => array(false, 4, FV_GOLDEN_T1), 'results' => $talkers),
		'a partial scan with a filter'        => array('args' => array(false, 4, FV_GOLDEN_T1), 'filter' => array('protocols' => '6'), 'results' => $talkers),
		'a partial scan of a two map report'  => array('args' => array(false, 4, FV_GOLDEN_T1), 'filter' => array('statistics' => '11'), 'results' => $talkers),
		'a partial scan of a two map report with a filter' => array('args' => array(false, 4, FV_GOLDEN_T1), 'filter' => array('statistics' => '11', 'protocols' => '6'), 'results' => $talkers),
		'a full scan of a two map report with a filter' => array('filter' => array('statistics' => '11', 'protocols' => '6'), 'results' => $talkers),
		'the summary report, serial'          => array('filter' => array('statistics' => '99'), 'row' => fv_golden_buckets(2)),
		'the summary report, parallel'        => array(
			'filter'  => array('statistics' => '99'),
			'threads' => 4,
			'cells'   => array('', '0', json_encode(array(fv_golden_buckets(3))), ''),
			'running' => array('0'),
		),
		'the summary report, parallel, nothing seen' => array(
			'filter'  => array('statistics' => '99'),
			'threads' => 4,
			'cells'   => array('', '0', json_encode(array(fv_golden_buckets(0))), ''),
			'running' => array('0'),
		),
		'a statistical report, parallel'      => array(
			'threads' => 4,
			'cells'   => array('', '0', json_encode($talkers), ''),
			'running' => array('0'),
		),
		'a two map report, parallel'          => array(
			'filter'  => array('statistics' => '11'),
			'threads' => 4,
			'cells'   => array('', '', '0', '0', '{"sql_query":"SELECT 1","sql_where":"","sql_groupby":"","sql_having":"","sql_order":"","sql_limit":"","sql_params":[]}'),
			'running' => array('0'),
		),
		'a planned statistical report'        => array('args' => array(false, 4, FV_GOLDEN_T0, FV_GOLDEN_TEND, true)),
		'a planned two map report'            => array('filter' => array('statistics' => '11'), 'args' => array(false, 4, FV_GOLDEN_T0, FV_GOLDEN_TEND, true)),
		'a planned printed report'            => array('filter' => array('statistics' => '0', 'printed' => '1', 'sortfield' => 'start_time'), 'args' => array(false, 4, FV_GOLDEN_T0, FV_GOLDEN_TEND, true)),
		'a planned report forced to NAT'      => array('args' => array(false, 4, FV_GOLDEN_T0, FV_GOLDEN_TEND, true, true), 'request' => array('usenat' => 'false')),
		'a planned report forced off NAT'     => array('filter' => array('usenat' => 'on'), 'args' => array(false, 4, FV_GOLDEN_T0, FV_GOLDEN_TEND, true, false)),
		'NAT from the Filter'                 => array('filter' => array('usenat' => 'on'), 'results' => $talkers),
		'NAT from the request'                => array('request' => array('usenat' => 'true'), 'results' => $talkers),
		'NAT turned off by the request'       => array('filter' => array('usenat' => 'on'), 'request' => array('usenat' => 'false'), 'results' => $talkers),
		'NAT on a two map report'             => array('filter' => array('statistics' => '11', 'usenat' => 'on'), 'results' => $talkers),
		'NAT on a printed report'             => array('filter' => array('statistics' => '0', 'printed' => '7', 'usenat' => 'on', 'sortfield' => 'src_port'), 'results' => array(fv_golden_full_row())),
		'the range from the request'          => array('request' => array('includeif' => '2'), 'results' => $talkers),
		'the range from the Filter'           => array('filter' => array('includeif' => '3'), 'results' => $talkers),
		'the whole range from the Filter'     => array('filter' => array('includeif' => '4'), 'results' => $talkers),
		'an unknown range'                    => array('filter' => array('includeif' => '9'), 'results' => $talkers),
		'a zero range in the request'         => array('filter' => array('includeif' => '3'), 'request' => array('includeif' => '0'), 'results' => $talkers),
		'lines from the request'              => array('request' => array('cutofflines' => '50'), 'results' => $talkers),
		'all lines from the request'          => array('request' => array('cutofflines' => '999999'), 'results' => $talkers),
		'all lines from the Filter'           => array('filter' => array('cutofflines' => '999999'), 'results' => $talkers),
		'excluded samples'                    => array('request' => array('exclude' => '2'), 'results' => $talkers),
		'octets from the request'             => array('request' => array('cutoffoctets' => '1024'), 'results' => $talkers),
		'octets from the Filter'              => array('filter' => array('cutoffoctets' => '2048'), 'results' => $talkers),
		'zero octets in the request'          => array('filter' => array('cutoffoctets' => '2048'), 'request' => array('cutoffoctets' => '0'), 'results' => $talkers),
		'a Listener and a Stream'             => array('filter' => array('device_id' => '3', 'ex_addr' => '192.0.2.9'), 'results' => $talkers),
		'a Stream of all'                     => array('filter' => array('ex_addr' => '-1'), 'results' => $talkers),
		'a Stream of zero'                    => array('filter' => array('ex_addr' => '0'), 'results' => $talkers),
		'a statistical report from the request' => array('filter' => array('statistics' => '0'), 'request' => array('report' => 's12'), 'results' => array(array('protocol' => '17', 'flows' => '1', 'bytes' => '10', 'packets' => '1'))),
		'a printed report from the request'   => array('filter' => array('statistics' => '0'), 'request' => array('report' => 'p6'), 'results' => $talkers),
		'a report from the request that is not a number' => array('filter' => array('statistics' => '0'), 'request' => array('report' => 'sx')),
		'a report from the request with no kind' => array('filter' => array('statistics' => '0'), 'request' => array('report' => '11')),
		'a report from the request the Filter overrides' => array('request' => array('report' => 'p1'), 'results' => $talkers),
		'a sort field from the request'       => array('request' => array('sortfield' => 'packets'), 'results' => $talkers),
		'an address sort field'              => array('request' => array('sortfield' => 'src_addr'), 'results' => $talkers),
		'a sort field the report does not have' => array('request' => array('sortfield' => 'tos'), 'results' => $talkers),
		'a column sort field'                 => array('filter' => array('statistics' => '7', 'sortfield' => 'dst_port'), 'results' => array(array('src_port' => '1', 'dst_port' => '2', 'protocol' => '6', 'flows' => '1', 'bytes' => '2', 'packets' => '1'))),
		'a printed report sorted by address'  => array('filter' => array('statistics' => '0', 'printed' => '1', 'sortfield' => 'dst_addr'), 'results' => array(fv_golden_full_row())),
		'a printed report sorted by bytes'    => array('filter' => array('statistics' => '0', 'printed' => '4', 'sortfield' => 'bytes'), 'results' => array(fv_golden_full_row())),
		'every filter column'                 => array(
			'filter' => array(
				'template_id'       => '0',
				'sourceip'          => '10.0.0.0/8, 192.168.1.1, 10.0.0.300/40, nope',
				'sourceinterface'   => '1,2',
				'sourceport'        => '80, 443',
				'sourceas'          => '64512',
				'destip'            => '2001:db8::/32',
				'destinterface'     => '3',
				'destport'          => 'x',
				'destas'            => '64513',
				'postnatsourceip'   => '198.51.100.1',
				'postnatsourceport' => '8080',
				'postnatdestip'     => '203.0.113.0/24',
				'postnatdestport'   => '53',
				'protocols'         => '6,17',
				'tcpflags'          => '2',
				'tosfields'         => '16',
			),
			'results' => $talkers,
		),
		'a protocol of zero'                  => array('filter' => array('protocols' => '0'), 'results' => $talkers),
		'every column, statistical'           => array('results' => array(fv_golden_full_row(), array('src_port' => '443', 'dst_port' => '0', 'flows' => '1', 'bytes' => '10', 'packets' => '0'))),
		'every column, printed'               => array('filter' => array('statistics' => '0', 'printed' => '5', 'sortfield' => 'start_time'), 'results' => array(fv_golden_full_row())),
	);

	foreach (array(2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26) as $statistics) {
		$cases['statistical report ' . $statistics] = array('filter' => array('statistics' => (string) $statistics), 'results' => $talkers);
	}

	foreach (array(1, 4, 5, 6, 7) as $printed) {
		$cases['printed report ' . $printed] = array('filter' => array('statistics' => '0', 'printed' => (string) $printed, 'sortfield' => 'flows'), 'results' => $talkers);
	}

	return $cases;
}

it('does what it did before the refactor', function (string $case) {
	$cases = fv_golden_run_flow_query_cases();

	flowview_golden_assert('run_flow_query', $case, fv_golden_run($cases[$case]));
})->with(array_keys(fv_golden_run_flow_query_cases()));

/**
 * The report query of a serial run: the one that reads the map queries as rs.
 *
 * @param array<string, mixed> $trace From fv_golden_run().
 *
 * @return array{sql: string, params: array<int, mixed>, maps: array<int, string>}
 */
function fv_golden_report_query(array $trace): array {
	foreach ($trace['db'] as $call) {
		if (is_string($call['sql']) && str_contains($call['sql'], ') AS rs ')) {
			$open  = strpos($call['sql'], 'FROM (') + 6;
			$inner = substr($call['sql'], $open, strrpos($call['sql'], ') AS rs ') - $open);

			return array('sql' => $call['sql'], 'params' => $call['params'], 'maps' => explode(' UNION ALL ', $inner));
		}
	}

	throw new RuntimeException('The run did not query the partitions');
}

it('reads each map of a partial two map scan with the Filter and the time range', function () {
	$cases = fv_golden_run_flow_query_cases();
	$query = fv_golden_report_query(fv_golden_run($cases['a partial scan of a two map report with a filter']));

	expect(substr_count($query['sql'], '?'))->toBe(count($query['params']));
	expect($query['maps'])->toHaveCount(4);

	foreach ($query['maps'] as $map) {
		expect($map)->toMatch('/ FROM plugin_flowview_raw_\d+ WHERE `protocol` IN \(\?\) AND \(`end_time` >= \? AND `start_time` <= \?\) GROUP BY /');
	}
});

it('reads a partial one map scan with the Filter and the time range', function () {
	$cases = fv_golden_run_flow_query_cases();
	$query = fv_golden_report_query(fv_golden_run($cases['a partial scan with a filter']));

	expect($query['params'])->toBe(array('6', '2024-01-02 12:00:00', '2024-01-05 00:00:00', '6', '2024-01-02 12:00:00', '2024-01-05 00:00:00'));
	expect($query['maps'])->toHaveCount(2);

	foreach ($query['maps'] as $map) {
		expect($map)->toMatch('/ FROM plugin_flowview_raw_\d+ WHERE `protocol` IN \(\?\) AND \(`end_time` >= \? AND `start_time` <= \?\) GROUP BY /');
	}
});

it('reads a full one map scan with the Filter only', function () {
	$query = fv_golden_report_query(fv_golden_run(array('filter' => array('protocols' => '6'), 'results' => array())));

	expect($query['params'])->toBe(array('6', '6', '6'));

	foreach ($query['maps'] as $map) {
		expect($map)->toMatch('/ FROM plugin_flowview_raw_\d+ WHERE `protocol` IN \(\?\) GROUP BY /');
	}
});

it('shows the summary report read in one thread as the parallel query does', function () {
	$cases = fv_golden_run_flow_query_cases();

	$serial   = fv_golden_run(array('filter' => array('statistics' => '99'), 'row' => fv_golden_buckets(3)));
	$parallel = fv_golden_run($cases['the summary report, parallel']);

	expect($serial['notices'])->toBe(array());
	expect($serial['return']['data'])->toBe($parallel['return']['data']);
});

it('heads the merged address column of the Source/Destination IP report', function (array $case) {
	$trace = fv_golden_run($case);

	expect($trace['return']['table'])->toContain('Source/Destination IP');
	expect($trace['return']['table'])->not->toContain('>' . 'Source IP');
})->with(array(
	'from the Filter'  => array(array('filter' => array('statistics' => '11'), 'results' => array(array('src_addr' => '10.0.0.1', 'flows' => '1', 'bytes' => '2', 'packets' => '1')))),
	'from the request' => array(array('filter' => array('statistics' => '0'), 'request' => array('report' => 's11'), 'results' => array(array('src_addr' => '10.0.0.1', 'flows' => '1', 'bytes' => '2', 'packets' => '1')))),
));

/**
 * The map queries a parallel run stores as shards, each with its parameters.
 *
 * @param array<string, mixed> $trace From fv_golden_run().
 *
 * @return array<int, array{sql: string, params: array<int, mixed>}>
 */
function fv_golden_shard_queries(array $trace): array {
	$shards = array();

	foreach ($trace['db'] as $call) {
		if (is_string($call['sql']) && str_contains($call['sql'], 'INSERT INTO parallel_database_query_shard')) {
			$shards[] = array('sql' => $call['params'][5], 'params' => json_decode($call['params'][6], true));
		}
	}

	return $shards;
}

it('reads a Stream with no Listener in one thread with a WHERE', function (int $start, string $pattern, array $params) {
	$query = fv_golden_report_query(fv_golden_run(array(
		'args'    => array(false, 4, $start),
		'filter'  => array('ex_addr' => '192.0.2.9'),
		'results' => array(),
	)));

	expect($query['params'])->toBe($params);
	expect(substr_count($query['sql'], '?'))->toBe(count($query['params']));

	foreach ($query['maps'] as $map) {
		expect($map)->toMatch($pattern);
	}
})->with(array(
	'a full scan'    => array(FV_GOLDEN_T0, '/ FROM plugin_flowview_raw_\d+ WHERE ex_addr = \? GROUP BY /', array('192.0.2.9', '192.0.2.9', '192.0.2.9')),
	'a partial scan' => array(FV_GOLDEN_T1, '/ FROM plugin_flowview_raw_\d+ WHERE ex_addr = \? AND \(`end_time` >= \? AND `start_time` <= \?\) GROUP BY /', array('192.0.2.9', '2024-01-02 12:00:00', '2024-01-05 00:00:00', '192.0.2.9', '2024-01-02 12:00:00', '2024-01-05 00:00:00')),
));

it('reads a Stream with no Listener in parallel with a WHERE', function () {
	$shards = fv_golden_shard_queries(fv_golden_run(array(
		'filter'  => array('ex_addr' => '192.0.2.9'),
		'threads' => 4,
		'cells'   => array('', '0', '[]', ''),
		'running' => array('0'),
	)));

	expect($shards)->toHaveCount(3);

	foreach ($shards as $shard) {
		expect($shard['sql'])->toMatch('/ FROM plugin_flowview_raw_\d+ WHERE ex_addr = \?( AND \(`end_time` >= \? AND `start_time` <= \?\))? GROUP BY /');
		expect($shard['params'][0])->toBe('192.0.2.9');
		expect(substr_count($shard['sql'], '?'))->toBe(count($shard['params']));
	}
});

it('checks the sort field against the columns it is given, not a global', function () {
	$saved = $GLOBALS['stat_columns_array'] ?? null;

	unset($GLOBALS['stat_columns_array']);

	try {
		$data = fv_golden_filter(array('sortfield' => 'packets'));

		expect(flowview_query_report($data, true, array(10 => array('packets' => 'Packets'))))->not->toBeNull();
		expect($data['sortfield'])->toBe('packets');

		$data = fv_golden_filter(array('sortfield' => 'packets'));

		flowview_query_report($data, true, array(10 => array('flows' => 'Flows')));

		expect($data['sortfield'])->toBe('bytes');
	} finally {
		if ($saved !== null) {
			$GLOBALS['stat_columns_array'] = $saved;
		}
	}
});

it('returns nothing for a summary report read in one thread that saw no flows', function () {
	$trace = fv_golden_run(array('filter' => array('statistics' => '99'), 'row' => array()));

	expect($trace['return'])->toBeFalse();
	expect($trace['notices'])->toBe(array());
});

it('binds the parameters of each partition in the order of its map query', function () {
	$trace = fv_golden_run(array(
		'filter' => array('protocols' => '6'),
		'tables' => array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'),
		'ranges' => array(
			'plugin_flowview_raw_2024001' => array('2024-01-02 00:00:00', '2024-01-02 23:00:00'),
			'plugin_flowview_raw_2024002' => array('2023-12-31 00:00:00', '2024-01-02 23:00:00'),
		),
		'results' => array(),
	));
	$query = fv_golden_report_query($trace);

	// the first partition is wholly in the time range, the second only partly
	expect($query['maps'][0])->not->toContain('`end_time`');
	expect($query['maps'][1])->toContain('`end_time` >= ?');
	expect($query['params'])->toBe(array('6', '6', '2024-01-01 00:00:00', '2024-01-05 00:00:00'));
});

it('takes the part of a flow that must be in the time range from the request, else the Filter', function (array $case, string $range) {
	$query = fv_golden_report_query(fv_golden_run($case + array('args' => array(false, 4, FV_GOLDEN_T1), 'results' => array())));

	expect($query['maps'][0])->toContain(" WHERE $range GROUP BY ");
})->with(array(
	'the request'                     => array(array('request' => array('includeif' => '2')), '(`end_time` BETWEEN ? AND ?)'),
	'the Filter'                      => array(array('filter' => array('includeif' => '3')), '(`start_time` BETWEEN ? AND ?)'),
	'the Filter, the request is zero' => array(array('filter' => array('includeif' => '3'), 'request' => array('includeif' => '0')), '(`start_time` BETWEEN ? AND ?)'),
	'any part, as neither says'       => array(array(), '(`end_time` >= ? AND `start_time` <= ?)'),
));

it('gives both map queries of a two map report the Filter and its reduce query the cut-off', function () {
	flowview_require_report_classes();

	$sql    = Cacti\Flowview\ReportCatalog::statistical(11)->forQuery('ORDER BY bytes DESC', false, false);
	$filter = array(
		'where'        => 'WHERE `protocol` IN (?)',
		'params'       => array('6'),
		'range'        => '(`end_time` >= ? AND `start_time` <= ?)',
		'range_params' => array('2024-01-01 00:00:00', '2024-01-05 00:00:00'),
		'limit'        => 'LIMIT 20',
		'having'       => 'HAVING bytes > 1024',
	);

	[$inners, $outer] = flowview_query_structures($sql, $filter, 100, 200);

	expect($inners)->toHaveCount(2);

	foreach ($inners as $inner) {
		expect($inner['sql_where'])->toBe('WHERE `protocol` IN (?)');
		expect($inner['sql_range'])->toBe('(`end_time` >= ? AND `start_time` <= ?)');
		expect($inner['sql_params'])->toBe(array('6'));
		expect($inner['sql_range_params'])->toBe(array('2024-01-01 00:00:00', '2024-01-05 00:00:00'));
		expect($inner['sql_having'])->toBe('');
		expect($inner['sql_limit'])->toBe('');
		expect(array($inner['sql_start_time'], $inner['sql_end_time']))->toBe(array(100, 200));
	}

	expect($outer['sql_where'])->toBe('');
	expect($outer['sql_having'])->toBe('HAVING bytes > 1024');
	expect($outer['sql_limit'])->toBe('LIMIT 20');
	expect($outer['sql_order'])->toBe('ORDER BY bytes DESC');
});

it('keeps whether a report is printed when it is made ready to run', function (bool $printed) {
	flowview_require_report_classes();

	$sql = new Cacti\Flowview\ReportSql(outer: 'SELECT 1');

	expect($sql->forQuery('', $printed, false)->printed)->toBe($printed);
})->with(array(true, false));
