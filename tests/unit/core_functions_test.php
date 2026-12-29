<?php

beforeEach(function () {
	plugin_test_reset();
	date_default_timezone_set('UTC');
});

afterEach(function () {
	date_default_timezone_set('UTC');
});

it('normalizes whitespace and tokenizes flow output', function () {
	expect(removeWhiteSpace("  alpha\t beta   gamma  "))->toBe(' alpha beta gamma ')
		->and(flowview_explode('  alpha   beta  gamma '))->toBe(array('alpha', 'beta', 'gamma'))
		->and(flowview_explode('   '))->toBe(array());
});

it('maps type-of-service bits to their precedence and service labels', function ($tos, $expected) {
	expect(parse_tos($tos))->toBe($expected);
})->with(array(
	array(0, 'Routine'),
	array(16, 'Low Delay, Routine'),
	array(40, 'Throughput, Priority'),
	array(224, 'Net Control'),
));

it('formats display helpers deterministically', function () {
	expect(display_domain(''))->toBe('unresolved')
		->and(display_domain('example.net'))->toBe('example.net')
		->and(display_domain('<img src=x onerror=alert(1)>.example.net'))->toBe('&lt;img src=x onerror=alert(1)&gt;.example.net')
		->and(display_domain("it's\".example.net"))->not->toContain("'")
		->and(get_column_alignment('Bytes'))->toBe('right')
		->and(get_column_alignment('Source'))->toBe('left')
		->and(flowview_altrow(0))->toBe('even')
		->and(flowview_altrow(3))->toBe('odd');
});

it('serializes only report parameters', function () {
	$_POST = array(
		'__csrf_magic' => 'secret',
		'domains' => 'ignored',
		'table' => 'ignored',
		'view' => 'ignored',
		'bytes' => 'ignored',
		'packets' => 'ignored',
		'flows' => 'ignored',
		'sourceip' => '192.0.2.1',
		'protocols' => array('6', '17'),
	);

	expect(json_decode(get_json_params(), true))->toBe(array(
		'sourceip' => '192.0.2.1',
		'protocols' => array('6', '17'),
	));
});

it('derives domains without rewriting IP addresses', function () {
	expect(flowview_get_rdomain_from_domain('host.eu.example.net'))->toBe('example.net')
		->and(flowview_get_rdomain_from_domain('localhost'))->toBe('')
		->and(flowview_get_domain('host.eu.example.net', true))->toBe('example.net')
		->and(flowview_get_domain('192.0.2.5', true))->toBe('192.0.2.5')
		->and(flowview_get_domain('host.eu.example.net'))->toBe('host.eu.example.net');
});

it('chooses chart scale boundaries', function ($value, $expected) {
	expect(flowview_autoscale($value))->toBe($expected);
})->with(array(
	array(999, array(1, '')),
	array(1000, array(1000, 'K')),
	array(1000000, array(1000000, 'M')),
	array(1000000000, array(1000000000, 'G')),
	array(1000000000000, array(1000000000000, 'P')),
));

it('produces stable cache keys and expires only stale sessions', function () {
	$key = get_flowview_session_key(7, 100, 200);
	expect($key)->toMatch('/^7_[a-f0-9]{32}$/');

	$_SESSION['sess_flowdata'] = array(
		'fresh' => array('timeout' => time() + 60),
		'stale' => array('timeout' => time() - 1),
	);
	purge_flowview_sessions();

	expect($_SESSION['sess_flowdata'])->toHaveKey('fresh')
		->and($_SESSION['sess_flowdata'])->not->toHaveKey('stale');
});

it('converts daily partition names into exact UTC bounds', function () {
	expect(flowview_table_name_to_time('plugin_flowview_raw_2024000', 'start_time'))->toBe(strtotime('2024-01-01 00:00:00 UTC'))
		->and(flowview_table_name_to_time('plugin_flowview_raw_2024000', 'end_time'))->toBe(strtotime('2024-01-02 00:00:00 UTC'))
		->and(flowview_table_name_to_time('invalid_table', 'start_time'))->toBeFalse();
});

it('converts hourly partition names into one-hour bounds', function () {
	expect(flowview_table_name_to_time('plugin_flowview_raw_202416412', 'start_time'))->toBe(strtotime('2024-06-13 12:00:00 UTC'))
		->and(flowview_table_name_to_time('plugin_flowview_raw_202416412', 'end_time'))->toBe(strtotime('2024-06-13 13:00:00 UTC'));
});

it('uses local calendar boundaries across daylight-saving changes', function ($timezone, $table, $expectedStart, $expectedEnd) {
	date_default_timezone_set($timezone);

	expect(flowview_table_name_to_time($table, 'start_time'))->toBe(strtotime($expectedStart))
		->and(flowview_table_name_to_time($table, 'end_time'))->toBe(strtotime($expectedEnd));
})->with(array(
	array('America/New_York', 'plugin_flowview_raw_202406901', '2024-03-10 01:00:00', '2024-03-10 03:00:00'),
	array('America/New_York', 'plugin_flowview_raw_202430701', '2024-11-03 01:00:00 EDT', '2024-11-03 02:00:00 EST'),
	array('Europe/Berlin', 'plugin_flowview_raw_202409001', '2024-03-31 01:00:00', '2024-03-31 03:00:00'),
));

it('declares load_data_for_filter start/end as int|false rather than bool', function () {
	// Regression guard: a bool hint silently coerced the nonzero Unix timestamps
	// plugin_flowview_run_schedule() passes into true, so scheduled reports queried
	// epoch second 1. This exact change passed syntax and static-analysis checks.
	$types = array();
	foreach ((new ReflectionFunction('load_data_for_filter'))->getParameters() as $param) {
		$types[$param->getName()] = (string) $param->getType();
	}

	expect($types['start'])->toBe('int|false')
		->and($types['end'])->toBe('int|false');
});

it('carries nonzero epoch timestamps through load_data_for_filter to the query path', function () {
	// Drive the request-var path so $session is true, then confirm run_flow_query()
	// recomputes the session cache key from the real timestamps (not a coerced 1)
	// by returning the entry seeded under that exact key.
	$_REQUEST['query'] = 7;
	$_REQUEST['date1'] = '2024-01-01 00:00:00';
	$_REQUEST['date2'] = '2024-01-02 00:00:00';

	$key      = get_flowview_session_key(7, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-02 00:00:00'));
	$sentinel = array('id' => 7, 'table' => 'sentinel-rows');

	$_SESSION['sess_flowdata'] = array(
		$key => array('data' => $sentinel, 'timeout' => time() + 60),
	);

	expect(load_data_for_filter())->toBe($sentinel);
});

it('formats nonzero epoch bounds into the flow date range filter', function () {
	// get_date_filter() is run_flow_query()'s consumer of the timestamps; a coerced
	// value of 1 would render 1970-01-01 00:00:01 instead of the real window.
	$params = array();
	$sql    = get_date_filter('', $params, strtotime('2024-01-01 00:00:00 UTC'), strtotime('2024-01-02 00:00:00 UTC'), 3);

	expect($sql)->toBe('(`start_time` BETWEEN ? AND ?)')
		->and($params)->toBe(array('2024-01-01 00:00:00', '2024-01-02 00:00:00'));
});

it('shifts the date range backward and forward by the selected interval', function ($direction, $shift, $date1, $date2, $expected1, $expected2) {
	if (!defined('GTS_1_DAY')) {
		define('GTS_1_DAY', 7);
	}

	$GLOBALS['graph_timeshifts_vals'] = array(7 => '1 Day', 11 => '1 Week', 13 => '1 Month');

	$_REQUEST['direction']            = $direction;
	$_REQUEST['predefined_timeshift'] = $shift;
	$_REQUEST['date1']                = $date1;
	$_REQUEST['date2']                = $date2;

	ob_start();
	flowview_timeshift();
	$span = json_decode(ob_get_clean(), true);

	expect($span['current_value_date1'])->toBe($expected1)
		->and($span['current_value_date2'])->toBe($expected2);
})->with(array(
	'left one week'            => array('left',  11, '2026-10-13 12:02', '2026-10-20 12:02', '2026-10-06 12:02', '2026-10-13 12:02'),
	'right one week'           => array('right', 11, '2026-10-13 12:02', '2026-10-20 12:02', '2026-10-20 12:02', '2026-10-27 12:02'),
	'right one month'          => array('right', 13, '2026-09-01 00:00', '2026-09-30 23:59', '2026-10-01 00:00', '2026-10-30 23:59'),
	'unknown interval is 1day' => array('left',  99, '2026-10-13 12:02', '2026-10-20 12:02', '2026-10-12 12:02', '2026-10-19 12:02'),
));

it('returns an empty range when the time shift dates cannot be parsed', function () {
	$_REQUEST['direction']            = 'left';
	$_REQUEST['predefined_timeshift'] = 7;
	$_REQUEST['date1']                = 'not a date';
	$_REQUEST['date2']                = '';

	ob_start();
	flowview_timeshift();

	expect(json_decode(ob_get_clean(), true))->toBe(array());
});

it('spans every partition when materializing and pads the bounds so shards are full scans', function () {
	$range = flowview_get_materialize_range(array(
		'plugin_flowview_raw_2024003',
		'not_a_partition_table',
		'plugin_flowview_raw_2024001',
		'plugin_flowview_raw_202400105',
	));

	// A flow is written to the partition of its capture time but can start before
	// and end after that window, so both bounds have a day of room.  A tighter end
	// left the newest rotated partition, the one most likely to hold such a flow,
	// perpetually uncached and its Filter forever Required.
	expect($range)->toBe(array(
		strtotime('2024-01-02 00:00:00 UTC') - 86400,
		strtotime('2024-01-05 00:00:00 UTC') + 86400,
	));
});

it('covers a partition whose newest flow ends after its window as a full scan', function () {
	// The newest cold partition held a flow captured near the boundary that ends
	// in the next partition's window.  With the old one second end pad its max_date
	// fell outside the range, so it was never a full scan and never cached.
	$table = 'plugin_flowview_raw_2024001';
	$range = flowview_get_materialize_range(array($table));

	$partition_start = strtotime('2024-01-02 00:00:00 UTC');
	$partition_end   = strtotime('2024-01-03 00:05:00 UTC'); // five minutes into the next day

	expect(flowview_is_full_scan($range[0], $range[1], $partition_start, $partition_end, false))->toBeTrue()
		// the live partition is never a full scan, however wide the range
		->and(flowview_is_full_scan($range[0], $range[1], $partition_start, $partition_end, true))->toBeFalse();
});

it('has no materialization range without a valid partition table', function ($tables) {
	expect(flowview_get_materialize_range($tables))->toBeFalse();
})->with(array(
	'no tables'        => array(array()),
	'not partitions'   => array(array('plugin_flowview_queries', 'plugin_flowview_raw_abc')),
));

it('treats a cached partition shard as current only while the partition bounds match', function ($cached, $current, $expected) {
	expect(flowview_shard_cache_is_current($cached, $current))->toBe($expected);
})->with(array(
	'identical bounds'          => array(
		array('min_date' => '2026-10-20 12:00:00', 'max_date' => '2026-10-20 12:59:59'),
		array('min_date' => '2026-10-20 12:00:00', 'max_date' => '2026-10-20 12:59:59'),
		true,
	),
	'microsecond precision'     => array(
		array('min_date' => '2026-10-20 12:00:00', 'max_date' => '2026-10-20 12:59:59'),
		array('min_date' => '2026-10-20 12:00:00.400000', 'max_date' => '2026-10-20 12:59:59.900000'),
		true,
	),
	'partition has more data'   => array(
		array('min_date' => '2026-10-20 12:00:00', 'max_date' => '2026-10-20 12:30:00'),
		array('min_date' => '2026-10-20 12:00:00', 'max_date' => '2026-10-20 12:45:00'),
		false,
	),
	'partition starts earlier'  => array(
		array('min_date' => '2026-10-20 12:05:00', 'max_date' => '2026-10-20 12:30:00'),
		array('min_date' => '2026-10-20 12:00:00', 'max_date' => '2026-10-20 12:30:00'),
		false,
	),
	'empty partition'           => array(
		array('min_date' => '2026-10-20 12:00:00', 'max_date' => '2026-10-20 12:30:00'),
		array('min_date' => null, 'max_date' => null),
		false,
	),
	'unset cached bounds'       => array(
		array('min_date' => '0000-00-00', 'max_date' => '0000-00-00'),
		array('min_date' => '2026-10-20 12:00:00', 'max_date' => '2026-10-20 12:30:00'),
		false,
	),
));

it('keeps accurate cached partitions and removes ones that changed or were dropped', function () {
	plugin_test_queue_db_result('db_fetch_assoc', array(
		array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => '', 'min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'),
		array('md5sum' => 'bbb', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => '', 'min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'),
		array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024002', 'map_partition' => '', 'min_date' => '2024-01-03 00:00:00', 'max_date' => '2024-01-03 12:00:00'),
		array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024009', 'map_partition' => '', 'min_date' => '2024-01-10 00:00:00', 'max_date' => '2024-01-10 23:00:00'),
	));

	// Each distinct partition table is checked once: it exists, then its current bounds.
	plugin_test_queue_db_result('db_fetch_cell', 1);
	plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00.120000', 'max_date' => '2024-01-02 23:00:00.480000'));
	plugin_test_queue_db_result('db_fetch_cell', 1);
	plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-03 00:00:00', 'max_date' => '2024-01-03 20:00:00'));
	plugin_test_queue_db_result('db_fetch_cell', 0);

	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 9)));

	expect(flowview_invalidate_stale_shard_cache())->toBe(array('kept' => 2, 'removed' => 2));

	$deleted = array();
	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] == 'db_execute_prepared' && strpos($call['sql'], 'DELETE FROM parallel_database_query_shard_cache') === 0) {
			$deleted[] = $call['params'];
		}
	}

	expect($deleted)->toBe(array(
		array('aaa', 'plugin_flowview_raw_2024002', ''),
		array('aaa', 'plugin_flowview_raw_2024009', ''),
	));

	$requests = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] == 'db_execute_prepared' && preg_match('/^DELETE FROM parallel_database_query\s+WHERE id = \?/', $call['sql']) === 1;
	}));

	expect($requests)->toHaveCount(1)
		->and($requests[0]['params'])->toBe(array(9));
});

it('checks the cached partitions without reading their results', function () {
	plugin_test_queue_db_result('db_fetch_assoc', array(
		array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => '', 'min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'),
	));
	plugin_test_queue_db_result('db_fetch_cell', 1);
	plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'));

	expect(flowview_invalidate_stale_shard_cache())->toBe(array('kept' => 1, 'removed' => 0))
		->and(plugin_test_db_calls('db_fetch_assoc', 'FROM parallel_database_query_shard_cache')[0]['sql'])->not->toContain('results');

	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
		array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => '', 'min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'),
	));
	plugin_test_queue_db_result('db_fetch_cell', 1);
	plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'));

	expect(flowview_invalidate_stale_shard_cache(array('plugin_flowview_raw_2024001')))->toBe(array('kept' => 1, 'removed' => 0))
		->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM parallel_database_query_shard_cache')[0]['sql'])->not->toContain('results');
});

it('removes the failed scans that were cached as false or null in the upgrade', function () {
	// the cache table exists, two failed scans, then one finished CLI request
	plugin_test_queue_db_result('db_fetch_cell', 1);
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
		array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => ''),
		array('md5sum' => 'bbb', 'map_table' => 'plugin_flowview_raw_2024002', 'map_partition' => ''),
	));
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 9)));

	expect(flowview_shard_cache_remove_failed_scans())->toBe(2)
		->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM parallel_database_query_shard_cache')[0]['params'])->toBe(array('false', 'null'))
		->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query_shard_cache'), 'params'))->toBe(array(
			array('aaa', 'plugin_flowview_raw_2024001', ''),
			array('bbb', 'plugin_flowview_raw_2024002', ''),
		))
		->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query'), 'params'))->toContain(array(9))
		->and(plugin_test_read_source('cli/upgrade.php'))->toMatch('/flowview_shard_cache_schema_upgrade\(\).*?flowview_shard_cache_remove_failed_scans\(\);/s');

	// nothing failed, so the finished requests are kept
	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_cell', 1);

	expect(flowview_shard_cache_remove_failed_scans())->toBe(0)
		->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM'))->toBeEmpty();

	// a cache table that is not there yet has none
	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_cell', 0);

	expect(flowview_shard_cache_remove_failed_scans())->toBe(0)
		->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM parallel_database_query_shard_cache'))->toBeEmpty();
});

it('does not reuse a failed scan that was cached as false, but keeps a cached empty result', function () {
	$bounds = array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00');

	expect(flowview_shard_cache_is_current(array_merge($bounds, array('results' => 'false')), $bounds))->toBeFalse()
		->and(flowview_shard_cache_is_current(array_merge($bounds, array('results' => '[]')), $bounds))->toBeTrue()
		// the child runner passes the results it decoded once
		->and(flowview_shard_cache_is_current(array_merge($bounds, array('results' => false)), $bounds))->toBeFalse()
		->and(flowview_shard_cache_is_current(array_merge($bounds, array('results' => null)), $bounds))->toBeFalse()
		->and(flowview_shard_cache_is_current(array_merge($bounds, array('results' => array())), $bounds))->toBeTrue();
});

it('leaves finished requests alone when every cached partition is still accurate', function () {
	plugin_test_queue_db_result('db_fetch_assoc', array(
		array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => '', 'min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'),
	));
	plugin_test_queue_db_result('db_fetch_cell', 1);
	plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'));

	expect(flowview_invalidate_stale_shard_cache())->toBe(array('kept' => 1, 'removed' => 0));

	$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['fn'], 'db_execute') === 0;
	});

	expect($writes)->toBeEmpty();
});

it('flags only changes that alter what a filter materializes', function ($old, $new, $expected) {
	expect(flowview_filter_change_is_material($old, $new))->toBe($expected);
})->with(array(
	'new filter'                   => array(
		array(),
		array('sourceip' => '10.0.0.1', 'statistics' => 10),
		false,
	),
	'nothing changed'              => array(
		array('device_id' => '3', 'sourceip' => '10.0.0.1', 'statistics' => '10', 'printed' => '0'),
		array('device_id' => '3', 'sourceip' => '10.0.0.1', 'statistics' => '10', 'printed' => '0'),
		false,
	),
	'display and time settings'    => array(
		array('name' => 'Top Talkers', 'timespan' => '3', 'graph_type' => 'bar', 'cutofflines' => '20', 'usenat' => '', 'statistics' => '10'),
		array('name' => 'Renamed', 'timespan' => '5', 'graph_type' => 'pie', 'cutofflines' => '50', 'usenat' => 'on', 'statistics' => '10'),
		false,
	),
	'source address changed'       => array(
		array('sourceip' => '10.0.0.1'),
		array('sourceip' => '10.0.0.2'),
		true,
	),
	'protocol added'               => array(
		array('protocols' => ''),
		array('protocols' => '6, 17'),
		true,
	),
	'report type changed'          => array(
		array('statistics' => '10', 'printed' => '0'),
		array('statistics' => '11', 'printed' => '0'),
		true,
	),
	'device restricted'            => array(
		array('device_id' => '0'),
		array('device_id' => '3'),
		true,
	),
	'unrestricted saved differently' => array(
		array('device_id' => '0', 'ex_addr' => '-1', 'protocols' => '0', 'template_id' => ''),
		array('device_id' => '', 'ex_addr' => '', 'protocols' => '', 'template_id' => '0'),
		false,
	),
	'sort field on printed report' => array(
		array('printed' => '2', 'statistics' => '0', 'sortfield' => 'bytes'),
		array('printed' => '2', 'statistics' => '0', 'sortfield' => 'packets'),
		true,
	),
	'sort field on statistics report' => array(
		array('printed' => '0', 'statistics' => '10', 'sortfield' => 'bytes'),
		array('printed' => '0', 'statistics' => '10', 'sortfield' => 'packets'),
		false,
	),
	'partial save only compares what it carries' => array(
		array('device_id' => '3', 'sourceip' => '10.0.0.1', 'statistics' => '10'),
		array('device_id' => '3'),
		false,
	),
));

describe('warning before a Filter is saved with a change to what is cached', function () {
	beforeEach(function () {
		plugin_test_reset();

		/* the dialog uses the CSP nonce of setup.php */
		require_once __DIR__ . '/../../setup.php';
	});

	it('does not warn for a new Filter, as it has nothing cached', function () {
		expect(flowview_filter_form_is_material(array('id' => '', 'sourceip' => '10.0.0.1')))->toBeFalse()
			->and($GLOBALS['__test_db_calls'])->toBe(array());
	});

	it('warns when the change alters what is cached', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 4, 'sourceip' => '10.0.0.1', 'statistics' => '10', 'printed' => '0'));

		expect(flowview_filter_form_is_material(array('id' => '4', 'sourceip' => '10.0.0.2', 'statistics' => '10', 'printed' => '0')))->toBeTrue();
	});

	it('does not warn for a change of how it is shown', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 4, 'name' => 'Old', 'sourceip' => '10.0.0.1', 'statistics' => '10', 'printed' => '0', 'graph_type' => 'bar'));

		expect(flowview_filter_form_is_material(array('id' => '4', 'name' => 'New', 'sourceip' => '10.0.0.1', 'statistics' => '10', 'printed' => '0', 'graph_type' => 'pie')))->toBeFalse();
	});

	it('answers the form with JSON, without saving anything', function () {
		$_REQUEST = array('id' => '4', 'name' => 'Top', 'sourceip' => '10.0.0.2', 'statistics' => '10', 'printed' => '0');

		plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 4, 'sourceip' => '10.0.0.1', 'statistics' => '10', 'printed' => '0'));

		ob_start();
		flowview_check_filter_save();
		$output = ob_get_clean();

		expect(json_decode($output, true))->toBe(array('material' => true))
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['fn'], 'db_execute') === 0;
			}))->toBeEmpty();
	});

	it('warns from the Save button with Cancel and Continue, and no longer raises a warning message', function () {
		$source = plugin_test_read_source('includes/functions.php');

		expect($source)->toContain("id='flowview_save_warning'")
			->and($source)->toContain("\$('#chk #submit').off('click.flowview').on('click.flowview'")
			->and($source)->toContain("{ name: 'action', value: 'check_material' }")
			->and($source)->toContain("\$('#flowview_save_warning').dialog(")
			->and($source)->toContain('sessionMessageCancel')
			->and($source)->toContain('sessionMessageContinue')
			->and($source)->not->toContain("raise_message('flowview_rematerialize'")
			->and(plugin_test_read_source('flowview_filters.php'))->toContain("case 'check_material':");
	});
});

it('scopes the graph drilldown Filter to both the listener and the exporter', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 9, 'device_id' => 3, 'ex_addr' => '10.1.1.1'));

	$filter = flowview_graph_button_filter(3, '10.1.1.1');

	$call = $GLOBALS['__test_db_calls'][0];

	/* the match is on both the listener and the exporter (plus the All-stream
	 * sentinels), and is deterministic, so a second Filter on the same listener
	 * for a different stream is never chosen, and the exact exporter wins */
	expect($filter)->toBe(array('id' => 9, 'device_id' => 3, 'ex_addr' => '10.1.1.1'))
		->and($call['fn'])->toBe('db_fetch_row_prepared')
		->and($call['sql'])->toContain('(device_id = ? OR device_id = 0)')
		->and($call['sql'])->toContain('(ex_addr = ? OR ex_addr = ? OR ex_addr = ? OR ex_addr = ?)')
		->and($call['sql'])->toContain('ORDER BY (device_id = ?) DESC, (ex_addr = ?) DESC, id ASC')
		->and($call['sql'])->toContain('LIMIT 1')
		->and($call['params'])->toBe(array(3, '10.1.1.1', '-1', '', '0', 3, '10.1.1.1'));
});

it('omits the graph drilldown when no Filter is scoped to the host', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', array());

	expect(flowview_graph_button_filter(3, '10.1.1.1'))->toBe(array());
});

it('leaves a disabled Filter out of the graph drilldown, keeping its scoping', function () {
	$GLOBALS['__test_columns']['plugin_flowview_queries']['enabled'] = true;

	plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 2, 'device_id' => 0, 'ex_addr' => '-1'));

	expect(flowview_graph_button_filter(3, '10.1.1.1'))->toBe(array('id' => 2, 'device_id' => 0, 'ex_addr' => '-1'));

	$call = plugin_test_db_calls('db_fetch_row_prepared', 'FROM plugin_flowview_queries')[0];

	expect($call['sql'])->toContain("AND (ex_addr = ? OR ex_addr = ? OR ex_addr = ? OR ex_addr = ?) AND enabled = 'on'")
		->and($call['sql'])->toContain('ORDER BY (device_id = ?) DESC, (ex_addr = ?) DESC, id ASC')
		->and($call['params'])->toBe(array(3, '10.1.1.1', '-1', '', '0', 3, '10.1.1.1'));
});

it('tells whether a Filter is enabled, and takes every Filter as enabled before the upgrade', function () {
	expect(flowview_filter_is_enabled(4))->toBeTrue()
		->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM plugin_flowview_queries'))->toBeEmpty();

	$GLOBALS['__test_columns']['plugin_flowview_queries']['enabled'] = true;

	plugin_test_queue_db_result('db_fetch_cell_prepared', '0');
	plugin_test_queue_db_result('db_fetch_cell_prepared', '1');

	expect(flowview_filter_is_enabled(4))->toBeFalse()
		->and(flowview_filter_is_enabled(5))->toBeTrue()
		->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM plugin_flowview_queries')[0]['params'])->toBe(array(4));
});

it('keys the cached shards on the map query without the time range', function () {
	$inner = array(
		'sql_query'        => 'SELECT src_addr, SUM(bytes) AS bytes',
		'sql_where'        => 'WHERE protocol IN (?)',
		'sql_range'        => '(`start_time` BETWEEN ? AND ?)',
		'sql_groupby'      => 'GROUP BY src_addr',
		'sql_params'       => array(6),
		'sql_range_params' => array('2024-01-01 00:00:00', '2024-01-02 00:00:00'),
		'sql_start_time'   => 1704067200,
		'sql_end_time'     => 1704153600,
	);

	$later = $inner;
	$later['sql_range_params'] = array('2024-02-01 00:00:00', '2024-02-02 00:00:00');
	$later['sql_start_time']   = 1706745600;
	$later['sql_end_time']     = 1706832000;

	$other = $inner;
	$other['sql_where'] = 'WHERE protocol IN (?, ?)';

	expect(parallel_database_query_table_md5($inner))->toBe(md5(parallel_database_query_map_query($inner)))
		->and(parallel_database_query_table_md5($later))->toBe(parallel_database_query_table_md5($inner))
		->and(parallel_database_query_table_md5($other))->not->toBe(parallel_database_query_table_md5($inner))
		->and(parallel_database_query_map_query($inner))->not->toContain('sql_range');
});

it('plans the cache keys of a filter for each NAT mode without running it', function () {
	if (!function_exists('array_rekey')) {
		function array_rekey($array, $key, $value) {
			return array();
		}
	}

	$filter = array(
		'id' => 4, 'name' => 'Top Talkers', 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1,
		'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
		'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
	);

	$plan = function ($nat) use ($filter) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

		return flowview_plan_filter(4, $nat);
	};

	$nat     = $plan(true);
	$non_nat = $plan(false);

	expect($nat)->toBeArray()->toHaveCount(1)
		->and($nat[0])->toMatch('/^[0-9a-f]{32}$/')
		->and($non_nat[0])->toMatch('/^[0-9a-f]{32}$/')
		->and($nat[0])->not->toBe($non_nat[0])
		->and($plan(true))->toBe($nat);

	$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['fn'], 'db_execute') === 0;
	});

	expect($writes)->toBeEmpty();
});

it('gives the plan of a filter only through its out parameter, never as what the report returns', function () {
	$filter = array(
		'id' => 4, 'name' => 'Top Talkers', 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1,
		'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
		'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
	);

	plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

	$plan   = array();
	$result = run_flow_query(false, 4, 1704067200, 1704153600, true, true, $plan);

	expect($result)->toBeTrue()
		->and($plan)->toHaveCount(1)
		->and($plan[0])->toMatch('/^[0-9a-f]{32}$/');
});

it('has no plan for a filter that can not be planned', function () {
	expect(flowview_plan_filter(99, true))->toBe(array());
});

it('takes the exporter address from the saved Filter, not the page', function () {
	$base = array(
		'id' => 4, 'name' => 'Top Talkers', 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1,
		'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
		'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
	);

	plugin_test_reset();

	plugin_test_queue_db_result('db_fetch_row_prepared', $base);
	$none = flowview_plan_filter(4, true);

	/* a Stream on the page is ignored, it is no longer a filter field */
	$_REQUEST['ex_addr'] = '10.1.2.3';
	plugin_test_queue_db_result('db_fetch_row_prepared', $base);
	$ignored = flowview_plan_filter(4, true);

	plugin_test_reset();

	/* the Stream saved on the Filter does change the plan */
	plugin_test_queue_db_result('db_fetch_row_prepared', array_merge($base, array('ex_addr' => '10.1.2.3')));
	$with = flowview_plan_filter(4, true);

	plugin_test_reset();

	expect($none)->toHaveCount(1)
		->and($ignored)->toBe($none)
		->and($with != $none)->toBeTrue();
});

it('finds the partitions of a filter that are cached with and without NAT', function () {
	if (!function_exists('array_rekey')) {
		function array_rekey($array, $key, $value) {
			return array();
		}
	}

	$filter = array(
		'id' => 4, 'name' => 'Top Talkers', 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1,
		'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
		'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
	);

	// Each mode plans the filter (a row and the name) and then looks up its cache rows.
	plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
	plugin_test_queue_db_result('db_fetch_cell_prepared', 'Top Talkers');
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
		array('map_table' => 'plugin_flowview_raw_2024001'),
		array('map_table' => 'plugin_flowview_raw_2024002'),
	));
	plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
	plugin_test_queue_db_result('db_fetch_cell_prepared', 'Top Talkers');
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
		array('map_table' => 'plugin_flowview_raw_2024001'),
	));

	expect(flowview_get_cached_shard_tables(4))->toBe(array(
		'nat'     => array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'),
		'non_nat' => array('plugin_flowview_raw_2024001'),
	));

	$lookups = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'] ?? '', 'FROM parallel_database_query_shard_cache') !== false;
	}));

	expect($lookups)->toHaveCount(2)
		->and($lookups[0]['params'])->toHaveCount(2)
		->and($lookups[0]['params'][1])->toBe(1)
		->and($lookups[0]['params'][0])->not->toBe($lookups[1]['params'][0]);
});

it('finds nothing cached for a filter that cannot be planned', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', array());
	plugin_test_queue_db_result('db_fetch_row_prepared', array());

	expect(flowview_get_cached_shard_tables(99))->toBe(array('nat' => array(), 'non_nat' => array()));
});

it('lists only genuine raw partition tables, oldest first', function () {
	plugin_test_queue_db_result('db_fetch_assoc', array(
		array('table' => 'plugin_flowview_raw_202400105'),
		array('table' => 'plugin_flowview_raw_2024001'),
		array('table' => 'plugin_flowview_raw_abc'),
		array('table' => 'plugin_flowview_rawX2024001'),
		array('table' => 'plugin_flowview_raw_2024001_bak'),
		array('table' => 'plugin_flowview_raw_2023364'),
	));

	expect(flowview_get_partition_tables())->toBe(array(
		'plugin_flowview_raw_2023364',
		'plugin_flowview_raw_2024001',
		'plugin_flowview_raw_202400105',
	));
});

it('lists no partition tables when none exist', function () {
	expect(flowview_get_partition_tables())->toBe(array());
});

it('keys daily and hourly partitions so they sort in time order', function () {
	expect(flowview_partition_sort_key('plugin_flowview_raw_2024001'))->toBe('202400100')
		->and(flowview_partition_sort_key('plugin_flowview_raw_202400105'))->toBe('202400105')
		->and(flowview_partition_sort_key('plugin_flowview_raw_abc'))->toBe('')
		->and(flowview_partition_sort_key('plugin_flowview_queries'))->toBe('');
});

it('treats every partition but the newest as cold', function ($tables, $expected) {
	expect(flowview_get_cold_partitions($tables))->toBe($expected);
})->with(array(
	'none'            => array(array(), array()),
	'only the hot one' => array(array('plugin_flowview_raw_2024003'), array()),
	'several'         => array(
		array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003'),
		array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'),
	),
	'hourly'          => array(
		array('plugin_flowview_raw_202400105', 'plugin_flowview_raw_202400106'),
		array('plugin_flowview_raw_202400105'),
	),
));

it('finds the partitions that rotated since the previous newest one', function ($previous, $expected) {
	$tables = array(
		'plugin_flowview_raw_2024001',
		'plugin_flowview_raw_2024002',
		'plugin_flowview_raw_2024003',
		'plugin_flowview_raw_2024004',
	);

	expect(flowview_get_rotated_partitions($tables, $previous))->toBe($expected);
})->with(array(
	'nothing recorded'      => array('', array()),
	'not a partition'       => array('whatever', array()),
	'newest is unchanged'   => array('plugin_flowview_raw_2024004', array()),
	'one rotated'           => array('plugin_flowview_raw_2024003', array('plugin_flowview_raw_2024003')),
	'several rotated'       => array('plugin_flowview_raw_2024002', array('plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003')),
	'previous is gone'      => array('plugin_flowview_raw_2024002_old', array()),
	'recorded is ahead'     => array('plugin_flowview_raw_2024009', array()),
));

it('reports the automatic materialization status of a filter', function ($nat, $non_nat, $running, $expected) {
	$cold = array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002');

	expect(flowview_materialization_status($nat, $non_nat, $cold, $running))->toBe($expected);
})->with(array(
	'both complete'         => array(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'), array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'), false, 'current'),
	'complete while running' => array(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'), array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'), true, 'current'),
	'hot one cached too'    => array(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003'), array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'), false, 'current'),
	'nat missing one'       => array(array('plugin_flowview_raw_2024001'), array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'), false, 'required'),
	'non nat missing'       => array(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'), array(), false, 'required'),
	'incomplete and running' => array(array(), array(), true, 'running'),
	'nothing cached'        => array(array(), array(), false, 'required'),
));

it('is up to date when there are no cold partitions to materialize', function () {
	expect(flowview_materialization_status(array(), array(), array(), false))->toBe('current');
});

it('is required when the live partition is cached but an older one is not, and names it', function () {
	$tables = array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003', 'plugin_flowview_raw_2024004');
	$cold   = flowview_get_cold_partitions($tables);

	// every partition but the oldest is cached, and that includes the live one
	$cached = array('plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003', 'plugin_flowview_raw_2024004');

	expect(flowview_materialization_status($cached, $cached, $cold, false))->toBe('required')
		->and(flowview_get_missing_partitions($cached, $cached, $cold))->toBe(array(
			'nat'     => array('plugin_flowview_raw_2024001'),
			'non_nat' => array('plugin_flowview_raw_2024001'),
		));
});

it('is up to date when every older partition is cached and only the live one is not', function () {
	$tables = array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003');
	$cold   = flowview_get_cold_partitions($tables);
	$cached = array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002');

	expect(flowview_materialization_status($cached, $cached, $cold, false))->toBe('current')
		->and(flowview_get_missing_partitions($cached, $cached, $cold))->toBe(array('nat' => array(), 'non_nat' => array()));
});

it('describes the partitions that are missing in a tip', function ($tables, $expected) {
	expect(flowview_describe_partitions($tables))->toBe($expected);
})->with(array(
	'none'      => array(array(), '0'),
	'one'       => array(array('plugin_flowview_raw_2024001'), '1 (plugin_flowview_raw_2024001)'),
	'three'     => array(array('a', 'b', 'c'), '3 (a, b, c)'),
	'too many'  => array(array('a', 'b', 'c', 'd', 'e'), '5 (a, b, c, ...)'),
));

it('says which partitions are missing in the tip of a pill that is not up to date', function () {
	$missing = array('nat' => array('plugin_flowview_raw_2024001'), 'non_nat' => array());

	expect(flowview_get_colored_materialization_status('required', $missing))
		->toContain("deviceDown' title='Not materialized yet, with NAT: 1 (plugin_flowview_raw_2024001), without NAT: 0.'")
		->and(flowview_get_colored_materialization_status('running', $missing))->toContain('deviceRecovering\' title=')
		->and(flowview_get_colored_materialization_status('current', $missing))->not->toContain('title=');
});

it('shows the status pills in the form of the device status', function ($status, $class, $label) {
	expect(flowview_get_colored_materialization_status($status))->toBe("<span class='deviceStatus " . $class . "'>" . $label . '</span>');
})->with(array(
	'current'  => array('current', 'deviceUp', 'Up to date'),
	'running'  => array('running', 'deviceRecovering', 'Running'),
	'required' => array('required', 'deviceDown', 'Required'),
	'unknown'  => array('anything', 'deviceDown', 'Required'),
));

it('words the parallel query timeout for the log and a script, not the browser', function () {
	$message = flowview_parallel_timeout_message(300);

	expect($message)->toStartWith('ERROR: ')
		->and($message)->toContain('300 seconds')
		->and($message)->toContain('Maximum Run Time')
		->and($message)->not->toContain('<script')
		->and($message)->not->toContain('DOMPurify');
});

it('only checks the cache of the partitions it is limited to', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
		array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => '', 'min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'),
	));
	plugin_test_queue_db_result('db_fetch_cell', 1);
	plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'));

	expect(flowview_invalidate_stale_shard_cache(array('plugin_flowview_raw_2024001')))->toBe(array('kept' => 1, 'removed' => 0));

	$lookups = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] == 'db_fetch_assoc_prepared' && strpos($call['sql'], 'map_table IN (?)') !== false;
	}));

	expect($lookups)->toHaveCount(1)
		->and($lookups[0]['params'])->toBe(array('plugin_flowview_raw_2024001'));
});

describe('materializing the partitions that rotated', function () {
	beforeEach(function () {
		if (!function_exists('exec_background')) {
			function exec_background($filename, $args = '', $redirect_args = '') {
				$GLOBALS['__test_exec'][] = array($filename, $args);
			}
		}

		if (!function_exists('cacti_escapeshellarg')) {
			function cacti_escapeshellarg($string) {
				return escapeshellarg($string);
			}
		}

		$GLOBALS['__test_exec']                          = array();
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 4;
		$GLOBALS['__test_config']['path_php_binary']     = '/usr/bin/php';

		$this->tables = array(
			array('table' => 'plugin_flowview_raw_2024001'),
			array('table' => 'plugin_flowview_raw_2024002'),
			array('table' => 'plugin_flowview_raw_2024003'),
		);
	});

	it('only records the newest partition on the first cycle', function () {
		plugin_test_queue_db_result('db_fetch_assoc', $this->tables);

		expect(flowview_materialize_rotated_partitions())->toBe(array())
			->and($GLOBALS['__test_config']['flowview_last_hot_partition'])->toBe('plugin_flowview_raw_2024003')
			->and($GLOBALS['__test_exec'])->toBe(array());
	});

	it('does nothing when no partition has rotated', function () {
		$GLOBALS['__test_config']['flowview_last_hot_partition'] = 'plugin_flowview_raw_2024003';
		plugin_test_queue_db_result('db_fetch_assoc', $this->tables);

		expect(flowview_materialize_rotated_partitions())->toBe(array())
			->and($GLOBALS['__test_config']['flowview_last_hot_partition'])->toBe('plugin_flowview_raw_2024003')
			->and($GLOBALS['__test_exec'])->toBe(array());
	});

	it('queues every filter for the partitions that rotated and records the newest', function () {
		$GLOBALS['__test_config']['flowview_last_hot_partition'] = 'plugin_flowview_raw_2024002';
		plugin_test_queue_db_result('db_fetch_assoc', $this->tables);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 1), array('id' => 2)));
		plugin_test_queue_db_result('db_affected_rows', 1);
		plugin_test_queue_db_result('db_affected_rows', 1);

		$queued = flowview_materialize_rotated_partitions();

		$inserts = plugin_test_db_calls('db_execute_prepared', 'INSERT IGNORE INTO plugin_flowview_materialize_queue');

		expect($queued)->toBe(array('plugin_flowview_raw_2024002'))
			->and($GLOBALS['__test_config']['flowview_last_hot_partition'])->toBe('plugin_flowview_raw_2024003')
			->and(array_column($inserts, 'params'))->toHaveCount(2)
			->and($inserts[0]['params'][0])->toBe(1)
			->and($inserts[1]['params'][0])->toBe(2)
			->and($inserts[0]['params'])->toContain('plugin_flowview_raw_2024002')
			->and($inserts[0]['params'])->toContain('rotated');
	});

	it('leaves the record alone when a Filter did not take the partitions, so the next cycle offers them again', function () {
		$GLOBALS['__test_config']['flowview_last_hot_partition'] = 'plugin_flowview_raw_2024002';
		plugin_test_queue_db_result('db_fetch_assoc', $this->tables);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 1)));

		// the row of Filter 1 keeps changing under it
		foreach (range(1, FLOWVIEW_MQ_CAS_TRIES) as $try) {
			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('query_id' => '1', 'status' => 'complete')));
		}

		expect(flowview_materialize_rotated_partitions())->toBe(array())
			->and($GLOBALS['__test_config']['flowview_last_hot_partition'])->toBe('plugin_flowview_raw_2024002');
	});

	it('leaves the record alone when the parallel query is not enabled', function () {
		$GLOBALS['__test_config']['flowview_parallel_threads']   = 1;
		$GLOBALS['__test_config']['flowview_last_hot_partition'] = 'plugin_flowview_raw_2024001';
		plugin_test_queue_db_result('db_fetch_assoc', $this->tables);

		expect(flowview_materialize_rotated_partitions())->toBe(array())
			->and($GLOBALS['__test_config']['flowview_last_hot_partition'])->toBe('plugin_flowview_raw_2024001')
			->and($GLOBALS['__test_exec'])->toBe(array());
	});

	it('does nothing without any partitions', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array());

		expect(flowview_materialize_rotated_partitions())->toBe(array())
			->and($GLOBALS['__test_config'])->not->toHaveKey('flowview_last_hot_partition');
	});
});

describe('preparing the partitions before they are scanned', function () {
	$current = array(
		'collation'       => 'latin1_swedish_ci',
		'engine'          => 'Aria',
		'has_keycol'      => false,
		'has_template_id' => true,
		'indexes'         => array('template_id', 'start_time', 'end_time', 'ex_addr'),
		'ex_addr_type'    => 'varchar(46)',
	);

	it('needs no alter for a partition that is already current', function () use ($current) {
		expect(flowview_get_partition_alter($current, 'Aria'))->toBe(array('alter' => '', 'ex_change' => false));
	});

	it('alters only the engine of a partition that has rotated but kept the live engine', function ($raw_engine, $expected) use ($current) {
		$info           = $current;
		$info['engine'] = 'InnoDB';

		expect(flowview_get_partition_alter($info, $raw_engine))->toBe(array('alter' => $expected, 'ex_change' => false));
	})->with(array(
		'aria'   => array('Aria', ' ENGINE=Aria ROW_FORMAT=page'),
		'myisam' => array('MyISAM', ' ENGINE=MyISAM ROW_FORMAT=Dynamic'),
	));

	it('plans every alter a partition from an old version needs, as the schema upgrade always did', function () {
		$info = array(
			'collation'       => 'utf8mb4_general_ci',
			'engine'          => 'InnoDB',
			'has_keycol'      => true,
			'has_template_id' => false,
			'indexes'         => array(),
			'ex_addr_type'    => 'varbinary(16)',
		);

		expect(flowview_get_partition_alter($info, 'Aria'))->toBe(array(
			'alter'     => 'CONVERT TO CHARACTER SET latin1, DROP KEY keycol, ADD COLUMN template_id int(11) unsigned NOT NULL default "0" AFTER listener_id, ' .
				'ADD INDEX template_id (template_id), ADD INDEX start_time (start_time), ADD INDEX end_time (end_time), ' .
				'MODIFY COLUMN ex_addr VARCHAR(46) NOT NULL default "", ADD INDEX ex_addr (ex_addr), ENGINE=Aria ROW_FORMAT=page',
			'ex_change' => true,
		));
	});

	it('leaves ex_addr alone when it is a varchar in any case or is missing', function ($type) use ($current) {
		$info                 = $current;
		$info['ex_addr_type'] = $type;

		expect(flowview_get_partition_alter($info, 'Aria'))->toBe(array('alter' => '', 'ex_change' => false));
	})->with(array('VARCHAR(46)', 'varchar(20)', null));

	it('adds only the index a partition is missing', function () use ($current) {
		$info            = $current;
		$info['indexes'] = array('template_id', 'start_time', 'ex_addr');

		expect(flowview_get_partition_alter($info, 'Aria')['alter'])->toBe('ADD INDEX end_time (end_time)');
	});

	it('alters a partition and rewrites ex_addr afterwards when it was converted', function () {
		flowview_apply_partition_alter('plugin_flowview_raw_2024001', array('alter' => 'MODIFY COLUMN ex_addr VARCHAR(46) NOT NULL default ""', 'ex_change' => true));

		$sql = array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute';
		}), 'sql');

		expect(array_values($sql))->toBe(array(
			'ALTER TABLE plugin_flowview_raw_2024001 MODIFY COLUMN ex_addr VARCHAR(46) NOT NULL default ""',
			'UPDATE plugin_flowview_raw_2024001 SET ex_addr = SUBSTRING_INDEX(ex_addr, ":", 1)',
		));
	});

	it('does not rewrite ex_addr when it was not converted', function () {
		flowview_apply_partition_alter('plugin_flowview_raw_2024001', array('alter' => 'ADD INDEX end_time (end_time)', 'ex_change' => false));

		$sql = array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute';
		}), 'sql');

		expect(array_values($sql))->toBe(array('ALTER TABLE plugin_flowview_raw_2024001 ADD INDEX end_time (end_time)'));
	});

	it('logs an alter and shows it too, as the schema upgrade always did', function () {
		$GLOBALS['__test_cacti_log']       = array();
		$GLOBALS['__test_cacti_log_print'] = array();

		flowview_apply_partition_alter('plugin_flowview_raw_2024001', array('alter' => 'ADD INDEX end_time (end_time)', 'ex_change' => false));

		expect($GLOBALS['__test_cacti_log'])->toBe(array('Altering Table plugin_flowview_raw_2024001 Using this alter ADD INDEX end_time (end_time).'))
			->and($GLOBALS['__test_cacti_log_print'])->toBe(array(true));
	});

	it('only logs an alter when the caller reports it itself, so it is not said twice', function () {
		$GLOBALS['__test_cacti_log']       = array();
		$GLOBALS['__test_cacti_log_print'] = array();

		flowview_apply_partition_alter('plugin_flowview_raw_2024001', array('alter' => ' ENGINE=Aria ROW_FORMAT=page', 'ex_change' => false), false);

		expect($GLOBALS['__test_cacti_log'])->toBe(array('Altering Table plugin_flowview_raw_2024001 Using this alter ENGINE=Aria ROW_FORMAT=page.'))
			->and($GLOBALS['__test_cacti_log_print'])->toBe(array(false));
	});

	it('finds the partitions that still need an alter in a single pass', function () {
		$table = function ($name, $engine) {
			return array('TABLE_NAME' => $name, 'TABLE_COLLATION' => 'latin1_swedish_ci', 'ENGINE' => $engine);
		};

		$columns = function ($name) {
			return array(
				array('TABLE_NAME' => $name, 'COLUMN_NAME' => 'template_id', 'COLUMN_TYPE' => 'int(11) unsigned'),
				array('TABLE_NAME' => $name, 'COLUMN_NAME' => 'ex_addr', 'COLUMN_TYPE' => 'varchar(46)'),
			);
		};

		$indexes = function ($name, $names) {
			return array_map(function ($index) use ($name) {
				return array('TABLE_NAME' => $name, 'INDEX_NAME' => $index);
			}, $names);
		};

		$all = array('template_id', 'start_time', 'end_time', 'ex_addr');

		plugin_test_queue_db_result('db_fetch_assoc', array(
			$table('plugin_flowview_raw_2024001', 'Aria'),
			$table('plugin_flowview_raw_2024002', 'InnoDB'),
			$table('plugin_flowview_raw_2024003', 'Aria'),
		));
		plugin_test_queue_db_result('db_fetch_assoc', array_merge(
			$columns('plugin_flowview_raw_2024001'),
			$columns('plugin_flowview_raw_2024002'),
			$columns('plugin_flowview_raw_2024003')
		));
		plugin_test_queue_db_result('db_fetch_assoc', array_merge(
			$indexes('plugin_flowview_raw_2024001', $all),
			$indexes('plugin_flowview_raw_2024002', $all),
			$indexes('plugin_flowview_raw_2024003', array('template_id', 'start_time', 'ex_addr'))
		));

		$pending = flowview_get_pending_partition_alters(
			array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003', 'plugin_flowview_raw_2024009'),
			'Aria'
		);

		expect(array_keys($pending))->toBe(array('plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003'))
			->and($pending['plugin_flowview_raw_2024002']['alter'])->toBe(' ENGINE=Aria ROW_FORMAT=page')
			->and($pending['plugin_flowview_raw_2024003']['alter'])->toBe('ADD INDEX end_time (end_time)')
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return $call['fn'] == 'db_fetch_assoc';
			}))->toHaveCount(3);
	});

	it('looks at nothing when there are no partitions', function () {
		expect(flowview_get_pending_partition_alters(array(), 'Aria'))->toBe(array())
			->and($GLOBALS['__test_db_calls'])->toBe(array());
	});

	it('finds the alters running on the partitions it needs', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('TIME' => 120, 'INFO' => 'ALTER TABLE plugin_flowview_raw_2024001 ADD INDEX end_time (end_time)'),
			array('TIME' => 5, 'INFO' => 'alter table `plugin_flowview_raw_2024002` ENGINE=Aria'),
			array('TIME' => 300, 'INFO' => 'ALTER TABLE `flowview`.`plugin_flowview_raw_2024001` ENGINE=Aria'),
			array('TIME' => 9, 'INFO' => 'ALTER TABLE plugin_flowview_raw_2024099 ENGINE=Aria'),
			array('TIME' => 3, 'INFO' => 'ALTER TABLE plugin_flowview_arin_information MODIFY COLUMN comments VARCHAR(512)'),
			array('TIME' => 1, 'INFO' => null),
		));

		expect(flowview_get_running_partition_alters(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002')))->toBe(array(
			'plugin_flowview_raw_2024001' => 300,
			'plugin_flowview_raw_2024002' => 5,
		));
	});

	it('finds no running alters when there are none', function () {
		expect(flowview_get_running_partition_alters(array('plugin_flowview_raw_2024001')))->toBe(array());
	});

	it('converts the engine of a partition when no alter is running on it', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_cell_prepared', 'InnoDB');

		expect(flowview_convert_partition_engine('plugin_flowview_raw_202629214', 'Aria'))->toBeTrue();

		$sql = array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute';
		}), 'sql');

		expect(array_values($sql))->toBe(array('ALTER TABLE plugin_flowview_raw_202629214 ENGINE=Aria'))
			->and(plugin_test_lock_events())->toBe(array('register lock_alter_plugin_flowview_raw_202629214', 'unregister lock_alter_plugin_flowview_raw_202629214'))
			->and(plugin_test_held_locks())->toBe(array());
	});

	it('does not wait for, or repeat, an alter another process holds the lock for', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_hold_lock('flowview_alter_plugin_flowview_raw_202629214');

		expect(flowview_convert_partition_engine('plugin_flowview_raw_202629214', 'Aria'))->toBeFalse()
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return $call['fn'] == 'db_execute';
			}))->toBeEmpty();
	});

	it('does not convert a partition that was converted while it waited for the lock', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_cell_prepared', 'Aria');

		expect(flowview_convert_partition_engine('plugin_flowview_raw_202629214', 'Aria'))->toBeTrue()
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return $call['fn'] == 'db_execute';
			}))->toBeEmpty();
	});

	it('does not start the same engine conversion again while one is running', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('TIME' => 1605, 'INFO' => 'ALTER TABLE plugin_flowview_raw_202629214 ENGINE=Aria'),
		));

		expect(flowview_convert_partition_engine('plugin_flowview_raw_202629214', 'Aria'))->toBeFalse();

		$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return strpos($call['fn'], 'db_execute') === 0;
		});

		expect($writes)->toBeEmpty();
	});

	it('still converts a partition when the alter running is on another one', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('TIME' => 12, 'INFO' => 'ALTER TABLE plugin_flowview_raw_202629213 ENGINE=Aria'),
		));
		plugin_test_queue_db_result('db_fetch_cell_prepared', '1');
		plugin_test_queue_db_result('db_fetch_cell_prepared', 'InnoDB');
		plugin_test_queue_db_result('db_fetch_cell_prepared', '1');

		expect(flowview_convert_partition_engine('plugin_flowview_raw_202629214', 'Aria'))->toBeTrue();
	});

	it('finds the partitions that have no NAT columns', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('TABLE_NAME' => 'plugin_flowview_raw_2024001'),
			array('TABLE_NAME' => 'plugin_flowview_raw_2024003'),
		));

		expect(flowview_get_partitions_without_nat_columns(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003')))
			->toBe(array('plugin_flowview_raw_2024002'));
	});
});

describe('finding a materialization that is still running', function () {
	beforeEach(function () {
		if (!function_exists('cacti_process_still_running')) {
			function cacti_process_still_running($pid) {
				return in_array($pid, $GLOBALS['__test_live_pids'], true);
			}
		}

		$GLOBALS['__test_live_pids'] = array();
	});

	it('finds the runner and shard workers of a request by the names they register', function () {
		if (!function_exists('posix_kill')) {
			$this->markTestSkipped('The posix extension is not available.');
		}

		// A pid that cannot be a live process, so nothing is signalled.
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array());
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('pid' => 4999999, 'taskname' => 'db_query_991'),
			array('pid' => 4999998, 'taskname' => 'db_shard_991'),
		));

		parallel_database_query_cleanup(991);

		$lookup = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_fetch_assoc_prepared' && strpos($call['sql'], 'FROM processes') !== false;
		}));

		$removed = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute_prepared' && strpos($call['sql'], 'DELETE FROM processes') === 0;
		}));

		expect($lookup)->toHaveCount(1)
			->and($lookup[0]['params'])->toBe(array('flowview', 'db_query_991', 'db_shard_991'))
			->and(array_column($removed, 'params'))->toBe(array(array(4999999), array(4999998)));
	});

	it('finds the running requests from the process table', function () {
		// a live process whose command line names the runner, as cacti_process_still_running() would call it gone from another script
		[$runner, $pid] = plugin_test_spawn(array(PHP_BINARY, '-r', 'sleep(30);', 'flowview_runner.php'), 'flowview_runner.php');

		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			// old, and the process is gone
			array('pid' => 4999999, 'taskname' => 'db_query_990', 'age' => 5000),
			// old, but the process is alive
			array('pid' => $pid, 'taskname' => 'db_shard_991', 'age' => 5000),
			// old, and the pid is now another program
			array('pid' => getmypid(), 'taskname' => 'db_shard_993', 'age' => 5000),
			// recent, so it is trusted even though the process cannot be seen
			array('pid' => 4999998, 'taskname' => 'db_shard_992', 'age' => 10),
			array('pid' => 4999997, 'taskname' => 'db_shard_abc', 'age' => 10),
		));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('id' => 991, 'md5sum_tables' => 'aaaa'),
			array('id' => 992, 'md5sum_tables' => 'bbbb'),
		));

		try {
			$running = flowview_get_running_requests();
		} finally {
			proc_terminate($runner, 9);
			proc_close($runner);
		}

		expect($running)->toBe(array(991 => 'aaaa', 992 => 'bbbb'));

		$lookup = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return strpos($call['sql'], 'FROM parallel_database_query') !== false;
		}));

		// it is not limited to the requests of one user
		expect($lookup[0]['sql'])->not->toContain('user_id')
			->and($lookup[0]['params'])->toBe(array(991, 992));
	});

	it('keeps a running request whose row is gone, without a cache key', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('pid' => 111, 'taskname' => 'db_query_991', 'age' => 5)));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array());

		expect(flowview_get_running_requests())->toBe(array(991 => ''));
	});

	it('ignores the rows left behind by processes that are gone', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('pid' => 4999999, 'taskname' => 'db_query_991', 'age' => 9000),
			array('pid' => 4999998, 'taskname' => 'db_shard_991', 'age' => 9000),
		));

		expect(flowview_get_running_requests())->toBe(array())
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['sql'], 'FROM parallel_database_query') !== false;
			}))->toBeEmpty();
	});

	it('finds nothing without any runner processes', function () {
		expect(flowview_get_running_requests())->toBe(array())
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['sql'], 'FROM parallel_database_query') !== false;
			}))->toBeEmpty();
	});

	it('looks for the runner and shard worker names in the process table', function () {
		flowview_get_running_requests();

		$lookup = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return strpos($call['sql'], 'FROM processes') !== false;
		}));

		expect($lookup)->toHaveCount(1)
			->and($lookup[0]['params'])->toBe(array('flowview', 'db\_query\_%', 'db\_shard\_%'));
	});

});

describe('showing the queries of a filter that are running', function () {
	$filter = array(
		'id' => 4, 'name' => 'Top Talkers', 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1,
		'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
		'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
	);

	beforeEach(function () {
		if (!function_exists('array_rekey')) {
			function array_rekey($array, $key, $value) {
				return array();
			}
		}

		if (!function_exists('number_format_i18n')) {
			function number_format_i18n($number, $decimals = 0) {
				return number_format($number, $decimals);
			}
		}
	});

	it('works out the cache keys of a filter for each NAT mode', function () use ($filter) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

		$md5sums = flowview_get_filter_md5sums(4);

		expect($md5sums['nat'])->toHaveCount(1)
			->and($md5sums['non_nat'])->toHaveCount(1)
			->and($md5sums['nat'][0])->toMatch('/^[0-9a-f]{32}$/')
			->and($md5sums['nat'][0])->not->toBe($md5sums['non_nat'][0]);
	});

	it('has no cache keys for a filter that cannot be planned', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array());
		plugin_test_queue_db_result('db_fetch_row_prepared', array());

		expect(flowview_get_filter_md5sums(99))->toBe(array('nat' => array(), 'non_nat' => array()));
	});

	it('uses the cache keys it is given instead of planning the filter again', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('map_table' => 'plugin_flowview_raw_2024001')));

		$cached = flowview_get_cached_shard_tables(4, array('nat' => array('aaaa'), 'non_nat' => array()));

		expect($cached)->toBe(array('nat' => array('plugin_flowview_raw_2024001'), 'non_nat' => array()))
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return $call['fn'] == 'db_fetch_row_prepared';
			}))->toBeEmpty();
	});

	it('counts the running requests that are queries of a filter', function ($running, $expected) {
		$md5sums = array('nat' => array('aaaa'), 'non_nat' => array('bbbb', 'cccc'));

		expect(flowview_count_running_queries($md5sums, $running))->toBe($expected);
	})->with(array(
		'none running'        => array(array(), 0),
		'one with nat'        => array(array(991 => 'aaaa'), 1),
		'both modes'          => array(array(991 => 'aaaa', 992 => 'bbbb'), 2),
		'two of the report'   => array(array(991 => 'bbbb', 992 => 'cccc'), 2),
		'someone elses'       => array(array(991 => 'zzzz'), 0),
		'mixed'               => array(array(991 => 'aaaa', 992 => 'zzzz', 993 => 'cccc'), 2),
	));

	it('counts nothing for a filter that has no cache keys', function () {
		expect(flowview_count_running_queries(array('nat' => array(), 'non_nat' => array()), array(991 => 'aaaa')))->toBe(0);
	});

	it('counts the running queries of a filter with NAT and without', function () {
		$md5sums = array('nat' => array('aaaa'), 'non_nat' => array('bbbb'));

		expect(flowview_count_running_queries_by_mode($md5sums, array(991 => 'aaaa', 992 => 'bbbb', 993 => 'bbbb', 994 => 'zzzz')))
			->toBe(array('nat' => 1, 'non_nat' => 2));
	});

	it('finds the filter a running request belongs to, by its cache key', function () {
		$filters = array(
			1  => array('nat' => array('aaaa'), 'non_nat' => array('bbbb')),
			15 => array('nat' => array('cccc'), 'non_nat' => array('cccc', 'dddd')),
			16 => array('nat' => array(), 'non_nat' => array()),
		);

		expect(flowview_find_request_filters($filters, 'aaaa'))->toBe(array(array('id' => 1, 'nat' => true, 'non_nat' => false)))
			->and(flowview_find_request_filters($filters, 'bbbb'))->toBe(array(array('id' => 1, 'nat' => false, 'non_nat' => true)))
			->and(flowview_find_request_filters($filters, 'cccc'))->toBe(array(array('id' => 15, 'nat' => true, 'non_nat' => true)))
			->and(flowview_find_request_filters($filters, 'zzzz'))->toBe(array())
			->and(flowview_find_request_filters($filters, ''))->toBe(array());
	});

	it('says how many running queries are with NAT and without in the tip', function () {
		$pill = flowview_get_colored_running_queries(3, array('nat' => 1, 'non_nat' => 2));

		expect($pill)->toContain('Running: 3')
			->and($pill)->toContain('With NAT: 1, without NAT: 2.');
	});

	it('shows the number of running queries in a pill like a disabled device', function () {
		$pill = flowview_get_colored_running_queries(1234);

		expect($pill)->toStartWith("<span class='deviceStatus deviceDisabled'")
			->and($pill)->toContain('Running: 1,234')
			->and($pill)->toContain('title=');
	});

	it('shows no pill when nothing is running', function ($count) {
		expect(flowview_get_colored_running_queries($count))->toBe('');
	})->with(array(0, -1));
});

describe('keeping the live partition out of the cache', function () {
	it('scans the whole of a partition only when the range covers all of it', function ($start, $end, $live, $expected) {
		// the partition holds flows from 1000 to 2000
		expect(flowview_is_full_scan($start, $end, 1000, 2000, $live))->toBe($expected);
	})->with(array(
		'covers it'                  => array(500, 3000, false, true),
		'starts after its first flow' => array(1500, 3000, false, false),
		'ends before its last flow'  => array(500, 1500, false, false),
		'starts at its first flow'   => array(1000, 3000, false, false),
		'ends at its last flow'      => array(500, 2000, false, false),
		'covers it but is live'      => array(500, 3000, true, false),
	));

	it('finds the live partition as the newest one', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('table' => 'plugin_flowview_raw_202400105'),
			array('table' => 'plugin_flowview_raw_202400107'),
			array('table' => 'plugin_flowview_raw_202400106'),
			array('table' => 'plugin_flowview_raw_abc'),
		));

		expect(flowview_get_live_partition())->toBe('plugin_flowview_raw_202400107');
	});

	it('has no live partition when there are no partitions', function () {
		expect(flowview_get_live_partition())->toBe('');
	});

	it('removes what was cached for the live partition', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('table' => 'plugin_flowview_raw_2024001'),
			array('table' => 'plugin_flowview_raw_2024002'),
		));
		plugin_test_queue_db_result('db_fetch_cell_prepared', 3);

		expect(flowview_remove_live_partition_cache())->toBe(3);

		$deleted = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute_prepared' && strpos($call['sql'], 'DELETE FROM parallel_database_query_shard_cache') === 0;
		}));

		expect($deleted)->toHaveCount(1)
			->and($deleted[0]['params'])->toBe(array('plugin_flowview_raw_2024002'));
	});

	it('removes nothing when the live partition has nothing cached', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('table' => 'plugin_flowview_raw_2024001')));
		plugin_test_queue_db_result('db_fetch_cell_prepared', 0);

		expect(flowview_remove_live_partition_cache())->toBe(0)
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['fn'], 'db_execute') === 0;
			}))->toBeEmpty();
	});

	it('does nothing without any partitions', function () {
		expect(flowview_remove_live_partition_cache())->toBe(0)
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['sql'] ?? '', 'parallel_database_query_shard_cache') !== false;
			}))->toBeEmpty();
	});

	it('keeps the short lived live shard results out of the removal and the staleness checks', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('table' => 'plugin_flowview_raw_2024001')));
		plugin_test_queue_db_result('db_fetch_cell_prepared', 1);

		flowview_remove_live_partition_cache();
		flowview_invalidate_stale_shard_cache();
		flowview_invalidate_stale_shard_cache(array('plugin_flowview_raw_2024001'));

		$selects = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return strpos($call['sql'] ?? '', 'FROM parallel_database_query_shard_cache') !== false;
		}));

		expect($selects)->not->toBeEmpty();

		foreach ($selects as $call) {
			expect($call['sql'])->toContain("map_partition != 'live'");
		}
	});
});

describe('sharing one scan of the live partition', function () {
	beforeEach(function () {
		plugin_test_reset();
	});

	$query = array('md5sum_tables' => 'abc');
	$shard = array('map_table' => 'plugin_flowview_raw_2024001', 'map_params' => '["x"]');

	it('derives one key for the same map query, table and range', function () use ($query, $shard) {
		$key = flowview_live_shard_key($query, $shard);

		expect($key)->toHaveLength(32)
			->and(flowview_live_shard_key($query, $shard))->toBe($key)
			->and(flowview_live_shard_key(array('md5sum_tables' => 'def'), $shard))->not->toBe($key)
			->and(flowview_live_shard_key($query, array_merge($shard, array('map_params' => '["y"]'))))->not->toBe($key)
			->and(flowview_live_shard_key($query, array_merge($shard, array('map_table' => 'plugin_flowview_raw_2024002'))))->not->toBe($key)
			->and($key)->not->toBe('abc');
	});

	it('takes and releases a lock on that key that outlives the parallel run limit', function () {
		$GLOBALS['__test_config']['flowview_parallel_runlimit'] = 900;

		expect(flowview_live_shard_lock('k1'))->toBeTrue()
			->and($GLOBALS['__test_db_calls'][0]['params'])->toBe(array('lock_live_k1', 0, 1800));

		flowview_live_shard_unlock('k1');

		expect(plugin_test_lock_events())->toBe(array('register lock_live_k1', 'unregister lock_live_k1'))
			->and(plugin_test_held_locks())->toBe(array());
	});

	it('reports a lock another worker holds as not obtained', function () {
		plugin_test_hold_lock('flowview_live_k1');

		expect(flowview_lock_acquire('flowview_live_k1', 600, 0))->toBeFalse();
	});

	it('reuses a recent live result', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('results' => json_encode(array(array('bytes' => 5)))));

		expect(flowview_live_shard_get('k1', 'plugin_flowview_raw_2024001'))->toBe(array(array('bytes' => 5)));

		$call = $GLOBALS['__test_db_calls'][0];

		expect($call['params'])->toBe(array('k1', 'plugin_flowview_raw_2024001', 'live', FLOWVIEW_LIVE_SHARD_TTL))
			->and($call['sql'])->toContain('date_created >= DATE_SUB(NOW(), INTERVAL ? SECOND)');
	});

	it('reuses an empty live result', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('results' => '[]'));

		expect(flowview_live_shard_get('k1', 'plugin_flowview_raw_2024001'))->toBe(array());
	});

	it('has nothing to reuse without a recent live result', function () {
		expect(flowview_live_shard_get('k1', 'plugin_flowview_raw_2024001'))->toBeNull();
	});

	it('has nothing to reuse when the stored result is unreadable', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('results' => 'not json'));

		expect(flowview_live_shard_get('k1', 'plugin_flowview_raw_2024001'))->toBeNull();
	});

	it('keeps a live result under the live marker', function () {
		flowview_live_shard_save('k1', 'plugin_flowview_raw_2024001', array(array('bytes' => 5)));

		$call = $GLOBALS['__test_db_calls'][0];

		expect($call['sql'])->toStartWith('REPLACE INTO parallel_database_query_shard_cache')
			->and($call['params'])->toBe(array('k1', 'plugin_flowview_raw_2024001', 'live', json_encode(array(array('bytes' => 5)))));
	});

	it('removes only expired live results', function () {
		flowview_live_shard_expire();

		$call = $GLOBALS['__test_db_calls'][0];

		expect($call['sql'])->toContain('map_partition = ?')
			->and($call['sql'])->toContain('date_created < DATE_SUB(NOW(), INTERVAL ? SECOND)')
			->and($call['params'])->toBe(array('live', FLOWVIEW_LIVE_SHARD_TTL));
	});

	it('expires them with the poller clean up of parallel queries', function () {
		parallel_database_query_expire();

		$sql = array_column($GLOBALS['__test_db_calls'], 'sql');

		expect(array_filter($sql, fn ($s) => strpos($s, "DELETE FROM parallel_database_query_shard_cache") === 0))->toHaveCount(1);
	});
});

describe('converting the partitions that have rotated', function () {
	beforeEach(function () {
		plugin_test_reset();

		/* each conversion takes the table's alter lock, checks its engine and releases the lock */
		$this->granted = function (int $conversions) {
			for ($i = 0; $i < $conversions; $i++) {
				plugin_test_queue_db_result('db_fetch_cell_prepared', '1');
				plugin_test_queue_db_result('db_fetch_cell_prepared', 'InnoDB');
				plugin_test_queue_db_result('db_fetch_cell_prepared', '1');
			}
		};

		$this->partitions = function (array $engines) {
			plugin_test_queue_db_result('db_fetch_assoc', array_map(function ($table) {
				return array('table' => $table);
			}, array_keys($engines)));
		};

		$this->alters = function () {
			return array_values(array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return $call['fn'] == 'db_execute';
			}), 'sql'));
		};
	});

	it('converts every cold partition that is not on the fast engine, newest first, and never the live one', function () {
		$engines = array(
			'plugin_flowview_raw_202629214' => 'InnoDB',
			'plugin_flowview_raw_202629215' => 'Aria',
			'plugin_flowview_raw_202629216' => 'InnoDB',
			'plugin_flowview_raw_202629217' => 'InnoDB',
		);

		($this->partitions)($engines);
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', array_map(function ($table, $engine) {
			return array('TABLE_NAME' => $table, 'ENGINE' => $engine);
		}, array_keys($engines), $engines));
		($this->granted)(2);

		expect(flowview_convert_cold_partitions('Aria'))->toBe(array('plugin_flowview_raw_202629216', 'plugin_flowview_raw_202629214'))
			->and(($this->alters)())->toBe(array(
				'ALTER TABLE plugin_flowview_raw_202629216 ENGINE=Aria',
				'ALTER TABLE plugin_flowview_raw_202629214 ENGINE=Aria',
			));
	});

	it('catches up on partitions that were missed for more than a few hours', function () {
		$engines = array();

		foreach (range(10, 20) as $hour) {
			$engines['plugin_flowview_raw_2026292' . $hour] = 'InnoDB';
		}

		($this->partitions)($engines);
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', array_map(function ($table, $engine) {
			return array('TABLE_NAME' => $table, 'ENGINE' => $engine);
		}, array_keys($engines), $engines));
		($this->granted)(10);

		expect(flowview_convert_cold_partitions('Aria', 100))->toHaveCount(10);
	});

	it('converts only as many as it is allowed to in one go', function () {
		$engines = array(
			'plugin_flowview_raw_202629214' => 'InnoDB',
			'plugin_flowview_raw_202629215' => 'InnoDB',
			'plugin_flowview_raw_202629216' => 'InnoDB',
			'plugin_flowview_raw_202629217' => 'InnoDB',
			'plugin_flowview_raw_202629218' => 'InnoDB',
		);

		($this->partitions)($engines);
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', array_map(function ($table, $engine) {
			return array('TABLE_NAME' => $table, 'ENGINE' => $engine);
		}, array_keys($engines), $engines));
		($this->granted)(2);

		expect(flowview_convert_cold_partitions('Aria', 2))->toBe(array('plugin_flowview_raw_202629217', 'plugin_flowview_raw_202629216'));
	});

	it('does nothing while an alter is running on any cold partition', function () {
		($this->partitions)(array(
			'plugin_flowview_raw_202629214' => 'InnoDB',
			'plugin_flowview_raw_202629215' => 'InnoDB',
			'plugin_flowview_raw_202629216' => 'InnoDB',
		));
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('TIME' => 14, 'INFO' => 'ALTER TABLE plugin_flowview_raw_202629214 ENGINE=Aria ROW_FORMAT=page'),
		));

		expect(flowview_convert_cold_partitions('Aria'))->toBe(array())
			->and(($this->alters)())->toBe(array());
	});

	it('does nothing when the cold partitions are all on the fast engine', function () {
		$engines = array(
			'plugin_flowview_raw_202629214' => 'Aria',
			'plugin_flowview_raw_202629215' => 'Aria',
			'plugin_flowview_raw_202629216' => 'InnoDB',
		);

		($this->partitions)($engines);
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', array_map(function ($table, $engine) {
			return array('TABLE_NAME' => $table, 'ENGINE' => $engine);
		}, array_keys($engines), $engines));

		expect(flowview_convert_cold_partitions('Aria'))->toBe(array())
			->and(($this->alters)())->toBe(array());
	});

	it('does nothing when there is no cold partition', function () {
		($this->partitions)(array('plugin_flowview_raw_202629216' => 'InnoDB'));

		expect(flowview_convert_cold_partitions('Aria'))->toBe(array());
	});
});

describe('altering a partition under its lock, from the table as it is then', function () {
	beforeEach(function () {
		plugin_test_reset();

		/* the schema of one partition, read after the lock is taken */
		$this->schema = function (string $table, string $engine) {
			plugin_test_queue_db_result('db_fetch_assoc', array(array('TABLE_NAME' => $table, 'TABLE_COLLATION' => 'latin1_swedish_ci', 'ENGINE' => $engine)));
			plugin_test_queue_db_result('db_fetch_assoc', array(
				array('TABLE_NAME' => $table, 'COLUMN_NAME' => 'template_id', 'COLUMN_TYPE' => 'int(11) unsigned'),
				array('TABLE_NAME' => $table, 'COLUMN_NAME' => 'ex_addr', 'COLUMN_TYPE' => 'varchar(46)'),
			));
			plugin_test_queue_db_result('db_fetch_assoc', array_map(function ($index) use ($table) {
				return array('TABLE_NAME' => $table, 'INDEX_NAME' => $index);
			}, array('template_id', 'start_time', 'end_time', 'ex_addr')));
		};

		$this->alters = function () {
			return array_values(array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return $call['fn'] == 'db_execute';
			}), 'sql'));
		};
	});

	it('applies the plan it works out after it has the lock, and releases the lock', function () {
		$table = 'plugin_flowview_raw_202629214';
		$seen  = array();

		($this->schema)($table, 'InnoDB');

		$result = flowview_alter_partition($table, 'Aria', false, 60, function ($plan) use (&$seen) {
			$seen[] = trim($plan['alter']);
		});

		$lock = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'register_process_start';
		}));

		expect($result)->toBe('altered')
			->and($seen)->toBe(array('ENGINE=Aria ROW_FORMAT=page'))
			->and(($this->alters)())->toBe(array("ALTER TABLE $table  ENGINE=Aria ROW_FORMAT=page"))
			->and($lock[0]['params'])->toBe(array("lock_alter_$table", 0, FLOWVIEW_LOCK_ALTER_TTL))
			->and(plugin_test_lock_events())->toBe(array("register lock_alter_$table", "unregister lock_alter_$table"));
	});

	it('does not alter a table another process already altered', function () {
		$table = 'plugin_flowview_raw_202629214';

		($this->schema)($table, 'Aria');

		expect(flowview_alter_partition($table, 'Aria', false, 60))->toBe('current')
			->and(($this->alters)())->toBe(array())
			->and(plugin_test_held_locks())->toBe(array());
	});

	it('leaves a table alone when the lock is not had in time', function () {
		plugin_test_hold_lock('flowview_alter_plugin_flowview_raw_202629214');

		expect(flowview_alter_partition('plugin_flowview_raw_202629214', 'Aria', false, 1))->toBe('busy')
			->and(($this->alters)())->toBe(array())
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['sql'], 'information_schema') !== false;
			}))->toBeEmpty();
	});

	it('reads only the partitions it is asked about, when there are few', function () {
		flowview_get_pending_partition_alters(array('plugin_flowview_raw_202629214', 'plugin_flowview_raw_202629215'), 'Aria');

		$reads = array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return strpos($call['sql'], 'information_schema') !== false;
		}), 'sql');

		expect($reads)->toHaveCount(3);

		foreach ($reads as $sql) {
			expect($sql)->toContain('AND TABLE_NAME IN ("plugin_flowview_raw_202629214", "plugin_flowview_raw_202629215")')
				->and($sql)->not->toContain('LIKE');
		}
	});

	it('is how the materializer, the poller and the schema upgrade alter a partition', function () {
		expect(plugin_test_read_source('cli/materialize_queries.php'))->toContain('flowview_alter_partition($table, $raw_engine, false, FLOWVIEW_ALTER_LOCK_WAIT')
			->and(plugin_test_read_source('cli/materialize_queries.php'))->not->toContain('flowview_apply_partition_alter(')
			->and(plugin_test_read_source('cli/upgrade.php'))->toContain("flowview_alter_partition(\$t['TABLE_NAME'], \$raw_engine)")
			->and(plugin_test_read_source('cli/upgrade.php'))->not->toContain('flowview_apply_partition_alter(')
			->and(plugin_test_read_source('includes/functions.php'))->toMatch('/function flowview_convert_partition_engine.*?flowview_lock_acquire\(\$lock, FLOWVIEW_LOCK_ALTER_TTL\)\)/s');
	});
});

describe('materializing only the partitions of a batch', function () {
	beforeEach(function () {
		plugin_test_reset();

		if (!function_exists('array_rekey')) {
			function array_rekey($array, $key, $value) {
				return array();
			}
		}

		unset($GLOBALS['flowview_partition_allowlist']);
	});

	afterEach(function () {
		unset($GLOBALS['flowview_partition_allowlist']);
	});

	$tables = function () {
		/* includes/arrays.php reads three lists first */
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', array());
		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('table' => 'plugin_flowview_raw_2024001'),
			array('table' => 'plugin_flowview_raw_2024002'),
			array('table' => 'plugin_flowview_raw_2024003'),
		));

		foreach (range(1, 3) as $unused) {
			plugin_test_queue_db_result('db_fetch_row', array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'table_partition' => ''));
		}

		return get_tables_for_query(strtotime('2024-01-01 00:00:00'), strtotime('2024-01-10 00:00:00'));
	};

	it('reads overlapping daily and hourly tables across a partition setting change', function ($mode) {
		$GLOBALS['__test_config']['flowview_partition'] = $mode;

		foreach (range(1, 3) as $unused) {
			plugin_test_queue_db_result('db_fetch_assoc', []);
		}

		$names = ['2024000', '2024001', '202400108', '202400109', '202400110', '202400111', '2024002', 'old'];
		plugin_test_queue_db_result('db_fetch_assoc', array_map(fn ($suffix) => ['table' => 'plugin_flowview_raw_' . $suffix], $names));

		$tables = get_tables_for_query(strtotime('2024-01-02 09:00:00'), strtotime('2024-01-02 10:00:00'));

		expect(array_keys($tables))->toBe(['plugin_flowview_raw_2024001', 'plugin_flowview_raw_202400109', 'plugin_flowview_raw_202400110']);
	})->with([0, 1]);

	it('scans every partition in the range for a report', function () use ($tables) {
		expect(array_keys($tables()))->toBe(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003'));
	});

	it('scans only the partitions of the batch for a materialization worker', function () use ($tables) {
		$GLOBALS['flowview_partition_allowlist'] = array('plugin_flowview_raw_2024002' => true);

		expect(array_keys($tables()))->toBe(array('plugin_flowview_raw_2024002'));
	});

	it('passes the batch to the worker, which starts without a shell', function () {
		$source = plugin_test_read_source('cli/materialize_queries.php');

		expect($source)->toContain("'--partitions=' . implode(',', \$batch),")
			->and($source)->toContain("\$GLOBALS['flowview_partition_allowlist'] = array_fill_keys(\$partitions, true);")
			->and($source)->toContain('function materialize_run_command(array $command): int {')
			->and($source)->not->toContain('escapeshellarg(PHP_BINARY)');
	});

	it('opens a connection the database dropped again before the runner uses it, and stops when it can not', function () {
		$source = plugin_test_read_source('cli/materialize_queries.php');

		expect($source)->toMatch('/while \\(true\\) \\{\\s*\\/\\/[^\\n]*\\n\\s*if \\(!flowview_db_ensure_connected\\(\\)\\) \\{.*?\\$row = flowview_mq_claim_next\\(/s')
			->and($source)->toContain('if (($beat_due || $check_due) && !flowview_db_ensure_connected()) {')
			->and($source)->toContain("[\$event, \$result, \$message] = ['abandon', 'failed', 'The database could not be reached.'];");
	});
});

describe('showing a printed report as a table', function () {
	it('makes the saved panels agree before they are merged into the request', function () {
		expect(plugin_test_read_source('flowview.php'))->toMatch("/set_request_var\('flows', 'false'\);\s*\n(\s*\/\*[^\n]*\*\/\n)?\s*\\\$query\['panel_table'\]\s*= 'on';\s*\n\s*\\\$query\['panel_bytes'\]\s*= '';\s*\n\s*\\\$query\['panel_packets'\] = '';\s*\n\s*\\\$query\['panel_flows'\]\s*= '';/");
	});
});

describe('keeping the report of a filter fixed and pruning what no filter caches', function () {
	$filter = array(
		'id' => 4, 'name' => 'Top Talkers', 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1,
		'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
		'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
	);

	beforeEach(function () {
		plugin_test_reset();
	});

	/* queue the lookups of one filter for each NAT mode, and return its cache keys */
	$keys_of = function (array $filter) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

		$keys = flowview_get_filter_md5sums((int) $filter['id']);

		plugin_test_reset();

		return $keys;
	};

	it('names the report of a filter the way the report selector does', function ($filter, $expected) {
		expect(flowview_filter_report_key($filter))->toBe($expected);
	})->with(array(
		'statistical' => array(array('statistics' => 10, 'printed' => 0), 's10'),
		'printed'     => array(array('statistics' => '0', 'printed' => '2'), 'p2'),
		'none'        => array(array('statistics' => 0, 'printed' => 0), ''),
		'missing'     => array(array(), ''),
	));

	it('does not let the request change the report of a filter', function () use ($filter) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		$plain = flowview_plan_filter(4, true);

		$_REQUEST['report'] = 's11';

		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

		expect(flowview_plan_filter(4, true))->toBe($plain);
	});

	it('still lets the request pick the report of a filter that has none', function () use ($filter) {
		$none = array_merge($filter, array('statistics' => 0, 'printed' => 0));

		plugin_test_queue_db_result('db_fetch_row_prepared', $none);

		expect(flowview_plan_filter(4, true))->toBe(array());

		$_REQUEST['report'] = 's10';

		plugin_test_queue_db_result('db_fetch_row_prepared', $none);

		expect(flowview_plan_filter(4, true))->toBeArray()->toHaveCount(1);
	});

	it('knows the cache keys of every filter', function () use ($filter, $keys_of) {
		$keys = $keys_of($filter);

		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('id' => 4, 'statistics' => 10, 'printed' => 0),
			array('id' => 5, 'statistics' => 10, 'printed' => 0),
		));

		foreach (range(1, 4) as $unused) {
			plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		}

		expect(flowview_get_filter_shard_keys())->toBe(array(
			$keys['nat'][0] => true,
			$keys['non_nat'][0] => true,
		));
	});

	it('keeps the cache of a saved Filter with an invalid IP field out of what Prune removes', function () use ($filter) {
		$valid = array_merge($filter, [
			'sourceip'        => '192.0.2.1',
			'destip'          => '192.0.2.2',
			'postnatsourceip' => '192.0.2.3,-192.0.2.9',
			'postnatdestip'   => '192.0.2.4',
		]);

		$invalid = array_merge($valid, [
			'id'              => 5,
			'sourceip'        => '192.0.2.1,192.0.2.1/-1',
			'destip'          => '192.0.2.2,bogus',
			'postnatsourceip' => '192.0.2.3,-192.0.2.9,-bogus',
			'postnatdestip'   => '192.0.2.4,2001:db8::/129',
		]);

		// the report of the invalid Filter runs without the invalid entry, so it caches as the valid one does
		plugin_test_queue_db_result('db_fetch_row_prepared', $valid);
		$keys = flowview_plan_filter(4, true);
		plugin_test_reset();

		plugin_test_queue_db_result('db_fetch_assoc', [
			['md5sum' => $keys[0], 'shards' => 3],
			['md5sum' => 'old-key', 'shards' => 2],
		]);
		plugin_test_queue_db_result('db_fetch_assoc', [$invalid]);
		plugin_test_queue_db_result('db_fetch_row_prepared', $invalid);
		plugin_test_queue_db_result('db_fetch_row_prepared', $invalid);

		expect(flowview_get_shard_cache_summary())->toBe([
			'matching' => ['shards' => 3],
			'other'    => ['shards' => 2, 'md5sums' => ['old-key']],
		])
			->and($GLOBALS['__test_messages'])->toBe([])
			->and($GLOBALS['flowview_filter_md5sums'] ?? [])->not->toHaveKey(5);
	});

	it('does not know the cache keys when a filter that has a report cannot be planned', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 4, 'statistics' => 10, 'printed' => 0)));

		expect(flowview_get_filter_shard_keys())->toBeNull();
	});

	it('knows the cache keys when only a filter that has no report cannot be planned', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 4, 'statistics' => 0, 'printed' => 0)));

		expect(flowview_get_filter_shard_keys())->toBe(array());
	});

	it('tells the cached shards of the filters from the others', function () use ($filter, $keys_of) {
		$keys = $keys_of($filter);

		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('md5sum' => $keys['nat'][0], 'shards' => 40),
			array('md5sum' => $keys['non_nat'][0], 'shards' => 38),
			array('md5sum' => 'old1', 'shards' => 12),
			array('md5sum' => 'old2', 'shards' => 3),
		));
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 4, 'statistics' => 10, 'printed' => 0)));
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

		expect(flowview_get_shard_cache_summary())->toBe(array(
			'matching' => array('shards' => 78),
			'other'    => array('shards' => 15, 'md5sums' => array('old1', 'old2')),
		));

		$lookup = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return strpos($call['sql'], 'FROM parallel_database_query_shard_cache') !== false;
		}));

		expect($lookup[0]['sql'])->toContain("map_partition != 'live'");
	});

	it('removes only the cached shards that match no filter', function () use ($filter, $keys_of) {
		$keys = $keys_of($filter);

		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('md5sum' => $keys['nat'][0], 'shards' => 40),
			array('md5sum' => 'old1', 'shards' => 12),
			array('md5sum' => 'old2', 'shards' => 3),
		));
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 4, 'statistics' => 10, 'printed' => 0)));
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

		expect(flowview_prune_shard_cache())->toBe(15);

		$deleted = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute_prepared';
		}));

		expect($deleted)->toHaveCount(2)
			->and($deleted[0]['params'])->toBe(array('old1'))
			->and($deleted[1]['params'])->toBe(array('old2'))
			->and($deleted[0]['sql'])->toContain('DELETE FROM parallel_database_query_shard_cache')
			->and($deleted[0]['sql'])->toContain("map_partition != 'live'");
	});

	it('removes nothing when there is nothing to prune', function () use ($filter, $keys_of) {
		$keys = $keys_of($filter);

		plugin_test_queue_db_result('db_fetch_assoc', array(array('md5sum' => $keys['nat'][0], 'shards' => 40)));
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 4, 'statistics' => 10, 'printed' => 0)));
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

		expect(flowview_prune_shard_cache())->toBe(0)
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['fn'], 'db_execute') === 0;
			}))->toBeEmpty();
	});

	it('removes nothing when the cache keys of the filters are not known', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('md5sum' => 'old1', 'shards' => 12)));
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 4, 'statistics' => 10, 'printed' => 0)));

		expect(flowview_prune_shard_cache())->toBeNull()
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['fn'], 'db_execute') === 0;
			}))->toBeEmpty();
	});

	it('removes nothing when the filters can not be read', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('md5sum' => 'old1', 'shards' => 12)));
		plugin_test_queue_db_result('db_fetch_assoc', false);

		expect(flowview_prune_shard_cache())->toBeNull()
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['fn'], 'db_execute') === 0;
			}))->toBeEmpty();
	});
});

describe('stopping the processes of a parallel query', function () {
	beforeEach(function () {
		plugin_test_reset();
		$GLOBALS['flowview_requests_in_flight'] = array();
	});

	it('names signals without needing the pcntl constants', function () {
		expect(flowview_signal_number('SIGTERM'))->toBe(15)
			->and(flowview_signal_number('SIGKILL'))->toBe(9)
			->and(flowview_signal_number('SIGINT'))->toBe(2)
			->and(flowview_signal_number('SIGHUP'))->toBe(1)
			->and(flowview_signal_number('SIGNOTREAL'))->toBe(15);
	});

	it('does not signal something that is not a process', function () {
		if (!function_exists('posix_kill')) {
			$this->markTestSkipped('The posix extension is not available.');
		}

		expect(flowview_signal_process(0))->toBeFalse()
			->and(flowview_signal_process(-5))->toBeFalse()
			->and(flowview_signal_process(4999999))->toBeFalse();
	});

	it('does not use a signal constant that the web server does not have in the clean up', function () {
		$source = plugin_test_read_source('includes/functions.php');

		expect($source)->not->toMatch('/posix_kill\([^)]*\bSIG[A-Z]+\b/');
	});

	it('remembers a request until it is cleaned up', function () {
		flowview_track_request(991);
		flowview_track_request(992);

		parallel_database_query_cleanup(991);

		expect($GLOBALS['flowview_requests_in_flight'])->toBe(array(992 => 992));
	});

	it('cancels the requests that are not finished, removing their rows', function () {
		flowview_track_request(991);
		flowview_track_request(992);

		expect(flowview_cancel_requests_in_flight())->toBe(array(991, 992))
			->and($GLOBALS['flowview_requests_in_flight'])->toBe(array());

		$removed = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute_prepared' && preg_match('/^DELETE FROM parallel_database_query\s+WHERE id = \?/', $call['sql']) === 1;
		}));

		expect(array_column($removed, 'params'))->toBe(array(array(991), array(992)));
	});

	it('cancels nothing when no request is in flight', function () {
		expect(flowview_cancel_requests_in_flight())->toBe(array());
	});

	it('removes a finished request so the same query is run again', function () {
		plugin_test_queue_db_result('db_fetch_cell_prepared', 'complete');

		expect(flowview_discard_completed_request(991))->toBeTrue();

		$removed = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute_prepared' && preg_match('/^DELETE FROM parallel_database_query\s+WHERE id = \?/', $call['sql']) === 1;
		}));

		expect(array_column($removed, 'params'))->toBe(array(array(991)));
	});

	it('leaves a request that is still being run, as another process is using it', function ($status) {
		plugin_test_queue_db_result('db_fetch_cell_prepared', $status);

		expect(flowview_discard_completed_request(991))->toBeFalse()
			->and(array_filter($GLOBALS['__test_db_calls'], function ($call) {
				return strpos($call['fn'], 'db_execute') === 0;
			}))->toBeEmpty();
	})->with(array('pending', 'scheduled', 'running', ''));

	it('prunes from a button with a confirmation dialog and a post, not from the actions', function () {
		$source = plugin_test_read_source('flowview_filters.php');

		expect($source)->not->toContain("6 => __('Prune Cached Shards'")
			->and($source)->not->toContain("drp_action') == '6'")
			->and($source)->not->toContain('function confirm_prune_shards')
			->and($source)->toContain("id='prune_dialog'")
			->and($source)->toContain("\$('#prune_dialog').dialog(")
			->and($source)->toMatch("/\\\$\('#prune_dialog'\)\.dialog\(\{\s*modal: false,/")
			->and($source)->toContain("\$.post('flowview_filters.php', data)")
			->and($source)->toMatch("/function prune_shards\(\): void \{.*?REQUEST_METHOD'\] \?\? 'GET'\) !== 'POST'/s")
			->and($source)->toMatch("/id='clear'[^\n]*\n\s*<button type='button' id='prune'/");
	});

	it('still opens the Filter editor from the Filters page', function () {
		expect(plugin_test_read_source('flowview_filters.php'))->toMatch("/case 'edit':\s*\n\s*if \(!isset_request_var\('embed'\)\)/");
	});

	it('does not hold the web request after starting a materialization', function () {
		expect(plugin_test_read_source('flowview_filters.php'))->not->toContain('sleep(');
	});

	it('uses select2 for the Protocols from Cacti 1.2.32 and jquery-multiselect before it', function () {
		expect(flowview_cacti_uses_select2())->toBe(version_compare(CACTI_VERSION, '1.2.32', '>='));

		$source = plugin_test_read_source('includes/functions.php');

		expect($source)->toContain("var useSelect2 = <?php print flowview_cacti_uses_select2() ? 'true' : 'false';?>;")
			->and($source)->toMatch("/if \(!\(useSelect2 && \\\$\.fn\.select2 && \\\$\('#protocols'\)\.hasClass\('select2-multi-count'\)\)\) \{\s*\\\$\('#protocols'\)\.multiselect\(\);\s*\}/")
			->and(substr_count($source, ".multiselect("))->toBe(1)
			->and(plugin_test_read_source('includes/arrays.php'))->toContain("'select_all_text' => __('All Protocols', 'flowview')");
	});

	it('runs the shards of a materialization instead of reusing an earlier request', function () {
		expect(plugin_test_read_source('cli/materialize_queries.php'))->toContain("\$GLOBALS['flowview_fresh_requests'] = true")
			->and(plugin_test_read_source('includes/functions.php'))->toContain("!empty(\$GLOBALS['flowview_fresh_requests']) && flowview_discard_completed_request");
	});
});

describe('materializing a part of the partitions at a time', function () {
	$filter = array(
		'id' => 4, 'name' => 'Top Talkers', 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1,
		'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
		'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
	);

	beforeEach(function () {
		plugin_test_reset();

		if (!function_exists('cacti_process_still_running')) {
			function cacti_process_still_running($pid) {
				return in_array($pid, $GLOBALS['__test_live_pids'], true);
			}
		}

		$GLOBALS['__test_live_pids'] = array();
	});

	it('finds the partitions a filter has not cached with NAT', function () use ($filter) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('map_table' => 'plugin_flowview_raw_2024001'), array('map_table' => 'plugin_flowview_raw_2024003')));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('map_table' => 'plugin_flowview_raw_2024002')));

		$cold = array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003', 'plugin_flowview_raw_2024004');

		expect(flowview_get_uncached_partitions(4, 'on', $cold))->toBe(array('plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024004'));
	});

	it('finds the partitions a filter has not cached without NAT', function () use ($filter) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('map_table' => 'plugin_flowview_raw_2024001'), array('map_table' => 'plugin_flowview_raw_2024003')));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('map_table' => 'plugin_flowview_raw_2024002')));

		$cold = array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003');

		expect(flowview_get_uncached_partitions(4, 'off', $cold))->toBe(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024003'));
	});

	it('runs a filter for everything when its cache keys are not known', function () {
		$cold = array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002');

		expect(flowview_get_uncached_partitions(99, 'on', $cold))->toBe($cold);
	});

	it('sizes the batches by the threads, and halves one that did not finish', function ($current, $timed_out, $threads, $expected) {
		expect(flowview_materialize_batch_size($current, $timed_out, $threads))->toBe($expected);
	})->with(array(
		'first with the default threads' => array(0, false, 4, 100),
		'first with few threads'         => array(0, false, 1, 40),
		'first with many threads'        => array(0, false, 20, 500),
		'that finished'                  => array(100, false, 4, 100),
		'that did not finish'            => array(100, true, 4, 50),
		'that did not finish again'      => array(9, true, 4, 4),
		'at the least'                   => array(4, true, 4, 4),
	));

	it('does not remove a request that is finished, or that does not exist', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'complete', 'created' => date('Y-m-d H:i:s', time() - 9999)));

		expect(flowview_discard_abandoned_request(991))->toBeFalse()
			->and(flowview_discard_abandoned_request(992))->toBeFalse();
	});

	it('does not remove a request that was only just made, as its runner has not registered yet', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'scheduled', 'created' => date('Y-m-d H:i:s', time() - 5)));

		expect(flowview_discard_abandoned_request(991))->toBeFalse();
	});

	it('does not remove a request that a runner is working on', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'scheduled', 'created' => date('Y-m-d H:i:s', time() - 600)));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('pid' => 222, 'taskname' => 'db_query_991', 'age' => 5)));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 991, 'md5sum_tables' => 'aaaa')));

		expect(flowview_discard_abandoned_request(991))->toBeFalse();
	});

	it('removes a request that was left behind by a query that timed out', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'scheduled', 'created' => date('Y-m-d H:i:s', time() - 600)));

		expect(flowview_discard_abandoned_request(991))->toBeTrue();

		$removed = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] == 'db_execute_prepared' && preg_match('/^DELETE FROM parallel_database_query\s+WHERE id = \?/', $call['sql']) === 1;
		}));

		expect(array_column($removed, 'params'))->toBe(array(array(991)));
	});

	it('runs a part of the partitions at a time in the materializer', function () {
		$source = plugin_test_read_source('cli/materialize_queries.php');

		expect($source)->toContain('function materialize_query_mode(')
			->and($source)->toContain('flowview_materialize_batch_size(')
			->and($source)->toContain('flowview_get_uncached_partitions(');
	});
});

/* a raw partition table named for the hour, or the day, holding $time */
function plugin_test_partition_at(int $time, bool $hourly = true): string {
	return 'plugin_flowview_raw_' . date('Y', $time) . substr('000' . date('z', $time), -3) . ($hourly ? date('H', $time) : '');
}

describe('telling a partition still being written from a cold one', function () {
	it('keeps a partition hot until its window ended the grace period ago, even behind a newer one', function ($hourly) {
		$base   = mktime(10, 0, 0, 6, 10, 2026);
		$tables = array(plugin_test_partition_at($base, $hourly), plugin_test_partition_at($base + ($hourly ? 3600 : 86400), $hourly));
		$end    = flowview_table_name_to_time($tables[0], 'end_time');

		// an exporter whose clock is ahead created the newer table before this one's window ended
		expect(flowview_get_cold_partitions($tables, $end - 60))->toBe(array())
			->and(flowview_get_cold_partitions($tables, $end + FLOWVIEW_COLD_GRACE - 1))->toBe(array())
			->and(flowview_get_hot_partitions($tables, $end + FLOWVIEW_COLD_GRACE - 1))->toBe($tables)
			->and(flowview_get_cold_partitions($tables, $end + FLOWVIEW_COLD_GRACE))->toBe(array($tables[0]))
			->and(flowview_get_hot_partitions(array_merge($tables, array('plugin_flowview_raw_abc')), $end + FLOWVIEW_COLD_GRACE))->toBe(array($tables[1]));
	})->with(array('hourly' => array(true), 'daily' => array(false)));

	it('never treats the newest partition as cold, however old its window', function () {
		$table = plugin_test_partition_at(mktime(10, 0, 0, 6, 10, 2026));

		expect(flowview_get_cold_partitions(array($table), time()))->toBe(array())
			->and(flowview_get_hot_partitions(array($table), time()))->toBe(array($table));
	});

	it('finds a partition rotated only once it is cold', function () {
		$base   = mktime(10, 0, 0, 6, 10, 2026);
		$tables = array(plugin_test_partition_at($base), plugin_test_partition_at($base + 3600), plugin_test_partition_at($base + 7200));
		$end    = flowview_table_name_to_time($tables[0], 'end_time');

		expect(flowview_get_rotated_partitions($tables, $tables[0], $end + FLOWVIEW_COLD_GRACE - 1))->toBe(array())
			->and(flowview_get_rotated_partitions($tables, $tables[0], $end + FLOWVIEW_COLD_GRACE))->toBe(array($tables[0]));
	});

	it('records the oldest hot partition, not a newer table an exporter with a clock ahead made', function () {
		$now     = time();
		$current = plugin_test_partition_at($now);

		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('table' => plugin_test_partition_at($now - 3 * 3600)),
			array('table' => $current),
			array('table' => plugin_test_partition_at($now + 2 * 3600)),
		));

		expect(flowview_materialize_rotated_partitions())->toBe(array())
			->and($GLOBALS['__test_config']['flowview_last_hot_partition'])->toBe($current);
	});

	it('removes what was cached for every hot partition, not only the newest', function () {
		$now = time();
		$hot = array(plugin_test_partition_at($now), plugin_test_partition_at($now + 2 * 3600));

		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('table' => plugin_test_partition_at($now - 3 * 3600)),
			array('table' => $hot[0]),
			array('table' => $hot[1]),
		));
		plugin_test_queue_db_result('db_fetch_cell_prepared', 2);

		expect(flowview_remove_live_partition_cache())->toBe(2)
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query_shard_cache')[0]['params'])->toBe($hot);
	});
});

describe('checking a cached shard against the flows of its partition', function () {
	$bounds = array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00');

	it('is current only while the partition has the same newest flow', function ($cached, $current, $expected) use ($bounds) {
		expect(flowview_shard_cache_is_current(array_merge($bounds, $cached), array_merge($bounds, $current)))->toBe($expected);
	})->with(array(
		'nothing added'                     => array(array('max_sequence' => '10'), array('max_sequence' => 10), true),
		'a flow added inside the bounds'    => array(array('max_sequence' => '10'), array('max_sequence' => 12), false),
		'cached before it was kept'         => array(array('max_sequence' => '0'), array('max_sequence' => 12), false),
		'a cache that does not keep it yet' => array(array(), array('max_sequence' => 12), true),
		'a flow committed out of order'     => array(array('max_sequence' => '10', 'row_count' => '4'), array('max_sequence' => 10, 'row_count' => 5), false),
		'every flow counted'                => array(array('max_sequence' => '10', 'row_count' => '5'), array('max_sequence' => 10, 'row_count' => 5), true),
	));

	it('removes a shard cached before MAX(sequence) was kept, and one flows were added to', function () use ($bounds) {
		$GLOBALS['__test_columns']['parallel_database_query_shard_cache'] = array('max_sequence' => true, 'row_count' => true);

		plugin_test_queue_db_result('db_fetch_assoc', array(
			array_merge($bounds, array('md5sum' => 'aaa', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => '', 'max_sequence' => 0)),
			array_merge($bounds, array('md5sum' => 'bbb', 'map_table' => 'plugin_flowview_raw_2024002', 'map_partition' => '', 'max_sequence' => 10)),
		));
		plugin_test_queue_db_result('db_fetch_cell', 1);
		plugin_test_queue_db_result('db_fetch_row', array_merge($bounds, array('max_sequence' => 7)));
		plugin_test_queue_db_result('db_fetch_cell', 1);
		plugin_test_queue_db_result('db_fetch_row', array_merge($bounds, array('max_sequence' => 12)));

		// what was cached before may already miss a flow that left the bounds alone, so it is built again
		expect(flowview_invalidate_stale_shard_cache())->toBe(array('kept' => 0, 'removed' => 2))
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE parallel_database_query_shard_cache'))->toBeEmpty()
			->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query_shard_cache'), 'params'))->toBe(array(
				array('aaa', 'plugin_flowview_raw_2024001', ''),
				array('bbb', 'plugin_flowview_raw_2024002', ''),
			));
	});

	it('adds the signature to the shard cache once, and reports a failure', function () {
		$alter = "ALTER TABLE parallel_database_query_shard_cache ADD COLUMN max_sequence bigint(20) unsigned NOT NULL default '0' AFTER max_date, ADD COLUMN row_count bigint(20) unsigned NOT NULL default '0' AFTER max_sequence";

		// the cache table exists
		plugin_test_queue_db_result('db_fetch_cell', 1);

		expect(flowview_shard_cache_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'ADD COLUMN max_sequence'))->toHaveCount(1);

		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_fail_sql'] = array($alter);

		expect(flowview_shard_cache_schema_upgrade())->toBeFalse();

		// a cache that has max_sequence alone is given row_count
		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_columns']['parallel_database_query_shard_cache']['max_sequence'] = true;

		expect(flowview_shard_cache_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'ADD COLUMN max_sequence'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute', 'ADD COLUMN row_count'))->toHaveCount(1);

		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_columns']['parallel_database_query_shard_cache'] = array('max_sequence' => true, 'row_count' => true);

		expect(flowview_shard_cache_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'ALTER TABLE'))->toBeEmpty();

		// a cache table that is not there yet is created with them
		plugin_test_reset();

		expect(flowview_shard_cache_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'ALTER TABLE'))->toBeEmpty();
	});
});

describe('the enabled state of a Filter', function () {
	it('adds the enabled column to the Filters once, and reports a failure', function () {
		$alter = "ALTER TABLE plugin_flowview_queries ADD COLUMN enabled char(2) NOT NULL default 'on' AFTER name";

		// the Filters table exists
		plugin_test_queue_db_result('db_fetch_cell', 1);

		expect(flowview_filter_state_schema_upgrade())->toBeTrue()
			->and(array_column(plugin_test_db_calls('db_execute', 'ALTER TABLE'), 'sql'))->toBe(array($alter));

		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_fail_sql'] = array($alter);

		expect(flowview_filter_state_schema_upgrade())->toBeFalse();

		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_columns']['plugin_flowview_queries']['enabled'] = true;

		expect(flowview_filter_state_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'ALTER TABLE'))->toBeEmpty();

		// a Filters table that is not there yet is created with it
		plugin_test_reset();

		expect(flowview_filter_state_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'ALTER TABLE'))->toBeEmpty();
	});

	it('offers every Filter until the upgrade has added the enabled column', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 3, 'name' => 'Top Talkers')));

		expect(flowview_get_filter_choices(3))->toBe(array(3 => 'Top Talkers'))
			->and(flowview_filter_enabled_sql())->toBe('')
			->and(plugin_test_db_calls('db_fetch_assoc', 'FROM plugin_flowview_queries')[0]['sql'])->not->toContain('WHERE');
	});

	it('offers the enabled Filters, and the one in use labelled when it is disabled', function () {
		$GLOBALS['__test_columns']['plugin_flowview_queries']['enabled'] = true;

		plugin_test_queue_db_result('db_fetch_assoc', array(
			array('id' => 3, 'name' => 'Top Talkers', 'enabled' => 'on'),
			array('id' => 7, 'name' => 'Old Ports', 'enabled' => ''),
		));

		expect(flowview_get_filter_choices(7))->toBe(array(3 => 'Top Talkers', 7 => 'Old Ports (Disabled)'))
			->and(plugin_test_db_calls('db_fetch_assoc', 'FROM plugin_flowview_queries')[0]['sql'])->toContain("WHERE (enabled = 'on' OR id = 7)")
			->and(flowview_filter_enabled_sql('fq'))->toBe("fq.enabled = 'on'");
	});

	it('shows a Schedule whose Filter is gone that it is, first, so another is not saved for it unseen', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 3, 'name' => 'Top Talkers')));

		expect(flowview_schedule_filter_choices(9))->toBe(array(9 => 'Filter Missing - Choose a Filter', 3 => 'Top Talkers'));

		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 3, 'name' => 'Top Talkers')));

		expect(flowview_schedule_filter_choices(3))->toBe(array(3 => 'Top Talkers'));

		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 3, 'name' => 'Top Talkers')));

		expect(flowview_schedule_filter_choices(0))->toBe(array(0 => 'Filter Missing - Choose a Filter', 3 => 'Top Talkers'));

		// a new Schedule is offered the Filters alone
		plugin_test_queue_db_result('db_fetch_assoc', array(array('id' => 3, 'name' => 'Top Talkers')));

		expect(flowview_schedule_filter_choices(0, false))->toBe(array(3 => 'Top Talkers'));
	});
});

it('caches a whole partition only while all of its flows lie inside the range of the query', function ($signature, $expected) {
	expect(flowview_partition_within_range($signature, array('2024-01-01 00:00:00', '2024-01-05 00:00:00')))->toBe($expected);
})->with(array(
	'inside'            => array(array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00'), true),
	'a flow past it'    => array(array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-06 00:00:00'), false),
	'a flow before it'  => array(array('min_date' => '2023-12-31 00:00:00', 'max_date' => '2024-01-02 23:00:00'), false),
	'an empty partition' => array(array('min_date' => null, 'max_date' => null), false),
	'unknown'           => array(array(), false),
));

it('hands back a MaxScale connection without replacing the default one', function () {
	if (!function_exists('db_connect_real')) {
		function db_connect_real(...$args) {
			return $GLOBALS['__test_connection'];
		}
	}

	require_once dirname(__DIR__, 2) . '/setup.php';

	$default                       = new stdClass();
	$GLOBALS['flowview_cnn']       = $default;
	$GLOBALS['__test_connection']  = new stdClass();

	try {
		expect(flowview_connect(true))->toBe($GLOBALS['__test_connection'])
			->and($GLOBALS['flowview_cnn'])->toBe($default);
	} finally {
		unset($GLOBALS['flowview_cnn'], $GLOBALS['__test_connection']);
	}
});

it('compares database times as they are written, whatever daylight saving does to them here', function () {
	$zone = date_default_timezone_get();
	date_default_timezone_set('America/New_York');

	try {
		// 02:15 does not exist in New York that night; read here it moved to 03:15, past a 03:05 flow the database puts after the range
		expect(flowview_partition_within_range(array('min_date' => '2026-03-08 01:00:00', 'max_date' => '2026-03-08 03:05:00'), array('2026-03-08 00:00:00', '2026-03-08 02:15:00')))->toBeFalse()
			->and(flowview_sql_wall_time('2026-03-08 02:15:00.500000'))->toBe(gmmktime(2, 15, 0, 3, 8, 2026))
			->and(flowview_sql_wall_time('soon'))->toBeNull();
	} finally {
		date_default_timezone_set($zone);
	}
});

describe('reading the time bounds of a partition', function () {
	$bounds = array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'table_partition' => '');

	it('reads a hot partition every time, as its bounds keep moving', function () use ($bounds) {
		plugin_test_queue_db_result('db_fetch_row', $bounds);
		plugin_test_queue_db_result('db_fetch_row', array_merge($bounds, array('max_date' => '2024-01-02 23:30:00')));

		flowview_partition_bounds('plugin_flowview_raw_2024002', false);

		expect(flowview_partition_bounds('plugin_flowview_raw_2024002', false)['max_date'])->toBe('2024-01-02 23:30:00')
			->and($GLOBALS['flowview_partition_bounds'] ?? array())->toBe(array());
	});

	it('keeps a cold partition for a while, then reads it again', function () use ($bounds) {
		plugin_test_queue_db_result('db_fetch_row', $bounds);

		flowview_partition_bounds('plugin_flowview_raw_2024001', true);
		flowview_partition_bounds('plugin_flowview_raw_2024001', true);

		expect(plugin_test_db_calls('db_fetch_row', 'FROM plugin_flowview_raw_2024001'))->toHaveCount(1);

		$GLOBALS['flowview_partition_bounds']['plugin_flowview_raw_2024001']['time'] = time() - FLOWVIEW_PARTITION_BOUNDS_TTL;

		plugin_test_queue_db_result('db_fetch_row', $bounds);
		flowview_partition_bounds('plugin_flowview_raw_2024001', true);

		expect(plugin_test_db_calls('db_fetch_row', 'FROM plugin_flowview_raw_2024001'))->toHaveCount(2)
			->and(flowview_partition_bounds('plugin_flowview_raw_2024001', true)['fresh'])->toBeFalse()
			->and(flowview_partition_bounds('plugin_flowview_raw_2024001', true, true)['fresh'])->toBeTrue();
	});
});

it('lists only the tables of its own database from information_schema', function () {
	$unscoped = array();

	foreach (array_merge(glob(dirname(__DIR__, 2) . '/*.php'), glob(dirname(__DIR__, 2) . '/{cli,includes}/*.php', GLOB_BRACE)) as $file) {
		$source = file_get_contents($file);
		$offset = 0;

		while (($at = stripos($source, 'FROM information_schema.TABLES', $offset)) !== false) {
			$statement = substr($source, $at, strcspn($source, ';', $at));

			if (stripos($statement, 'TABLE_SCHEMA') === false) {
				$unscoped[] = basename($file) . ':' . (substr_count(substr($source, 0, $at), "\n") + 1);
			}

			$offset = $at + 1;
		}
	}

	expect($unscoped)->toBe(array());
});

describe('working out the cache state of the Filters page', function () {
	it('plans a filter once per request until it is forgotten', function () {
		$filter = array('id' => 4, 'statistics' => 10, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0, 'device_id' => 0, 'ex_addr' => '', 'template_id' => -1, 'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '');

		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
		plugin_test_queue_db_result('db_fetch_row_prepared', $filter);

		$keys  = flowview_get_filter_md5sums(4);
		$calls = count($GLOBALS['__test_db_calls']);

		expect(flowview_get_filter_md5sums(4))->toBe($keys)
			->and(count($GLOBALS['__test_db_calls']))->toBe($calls);

		flowview_forget_filter_md5sums(4);
		flowview_get_filter_md5sums(4);

		expect(count($GLOBALS['__test_db_calls']))->toBeGreaterThan($calls);

		flowview_forget_filter_md5sums();

		expect($GLOBALS)->not->toHaveKey('flowview_filter_md5sums');
	});

	it('finds the cached partitions of every filter in one read', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('md5sum' => 'a', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => ''),
			array('md5sum' => 'b', 'map_table' => 'plugin_flowview_raw_2024001', 'map_partition' => ''),
			array('md5sum' => 'a', 'map_table' => 'plugin_flowview_raw_2024002', 'map_partition' => ''),
			array('md5sum' => 'c', 'map_table' => 'plugin_flowview_raw_2024002', 'map_partition' => ''),
		));

		$cached = flowview_get_cached_shard_tables_for(array(
			1 => array('nat' => array('a', 'b'), 'non_nat' => array('c')),
			2 => array('nat' => array('a'), 'non_nat' => array()),
		));

		// a partition counts for a mode only once every map query of the mode is cached
		expect($cached)->toBe(array(
			1 => array('nat' => array('plugin_flowview_raw_2024001'), 'non_nat' => array('plugin_flowview_raw_2024002')),
			2 => array('nat' => array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002'), 'non_nat' => array()),
		))->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'parallel_database_query_shard_cache'))->toHaveCount(1);
	});

	it('reads nothing when no filter has cache keys', function () {
		expect(flowview_get_cached_shard_tables_for(array(3 => array('nat' => array(), 'non_nat' => array()))))->toBe(array(3 => array('nat' => array(), 'non_nat' => array())))
			->and($GLOBALS['__test_db_calls'])->toBe(array());
	});

});

it('sizes the partitions of a parallel query from its own database alone', function () {
	if (!function_exists('flowview_launch_workers')) {
		function flowview_launch_workers($query_id, $threads, $running): void {
		}
	}

	plugin_test_queue_db_result('db_fetch_cell_prepared', 'scheduled');
	plugin_test_queue_db_result('db_fetch_row_prepared', array(
		'map_range_params' => json_encode(array('2024-01-01 00:00:00', '2024-01-02 00:00:00')),
		'finished_shards'  => 0,
		'total_shards'     => 1,
		'map_table'        => 'parallel_database_query_map_5',
		'md5sum_tables'    => 'abc',
		'reduce_query'     => json_encode(array('sql_query' => 'SELECT 1', 'sql_params' => array())),
	));
	plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('map_table' => 'plugin_flowview_raw_2024001')));
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('map_table' => 'plugin_flowview_raw_2024001')));
	plugin_test_queue_db_result('db_fetch_cell', 2000000000);
	plugin_test_queue_db_result('db_fetch_cell', 1000000000);
	plugin_test_queue_db_result('db_fetch_cell_prepared', 0);
	plugin_test_queue_db_result('db_fetch_cell_prepared', 0);

	$stats = parallel_database_parent_runner(5);
	$sizes = plugin_test_db_calls('db_fetch_cell', 'FROM information_schema.TABLES');

	expect($stats['total_size'])->toEqual(2)
		->and($stats['cached_size'])->toEqual(1)
		->and($sizes)->toHaveCount(2)
		->and($sizes[0]['sql'])->toContain('TABLE_SCHEMA = DATABASE()')
		->and($sizes[1]['sql'])->toContain('TABLE_SCHEMA = DATABASE()');
});

describe('finding an alter running on a partition', function () {
	it('finds the alters other FlowView processes hold the lock for, not one it holds itself', function () {
		$GLOBALS['flowview_locks_held'][FLOWVIEW_ALTER_LOCK . 'plugin_flowview_raw_2024002'] = array('task' => 'x', 'depth' => 1, 'pid' => getmypid());

		// a process on another Cacti host can have the same pid, and holds 2024003 here
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('taskname' => flowview_lock_task(FLOWVIEW_ALTER_LOCK . 'plugin_flowview_raw_2024001'), 'pid' => getmypid() + 1, 'age' => 40),
			array('taskname' => flowview_lock_task(FLOWVIEW_ALTER_LOCK . 'plugin_flowview_raw_2024002'), 'pid' => getmypid(), 'age' => 5),
			array('taskname' => flowview_lock_task(FLOWVIEW_ALTER_LOCK . 'plugin_flowview_raw_2024003'), 'pid' => getmypid(), 'age' => 7),
		));

		expect(flowview_get_running_partition_alters(array('plugin_flowview_raw_2024001', 'plugin_flowview_raw_2024002', 'plugin_flowview_raw_2024003')))->toBe(array(
			'plugin_flowview_raw_2024001' => 40,
			'plugin_flowview_raw_2024003' => 7,
		));
	});

	it('does not count an alter lock its holder left past its timeout', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array());

		flowview_get_registered_partition_alters(array('plugin_flowview_raw_2024001'));

		expect(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM processes')[0]['sql'])->toContain('UNIX_TIMESTAMP(started) + timeout >= UNIX_TIMESTAMP()');
	});

	it('finds no FlowView alter without a process registry', function () {
		$GLOBALS['__test_tables']['processes'] = false;

		expect(flowview_get_registered_partition_alters(array('plugin_flowview_raw_2024001')))->toBe(array())
			->and(flowview_get_registered_partition_alters(array()))->toBe(array());
	});

	it('knows whether the database user can see the sessions of others', function () {
		plugin_test_queue_db_result('db_fetch_cell', 'cacti@%');
		plugin_test_queue_db_result('db_fetch_cell_prepared', 1);

		expect(flowview_db_can_see_all_sessions())->toBeTrue()
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'USER_PRIVILEGES')[0]['params'])->toBe(array("'cacti'@'%'", 'PROCESS'));

		plugin_test_queue_db_result('db_fetch_cell', 'cacti@localhost');
		plugin_test_queue_db_result('db_fetch_cell_prepared', 0);

		expect(flowview_db_can_see_all_sessions())->toBeFalse();
	});

	it('warns once a day that an alter run outside of FlowView can not be seen without PROCESS', function () {
		$GLOBALS['__test_cacti_log'] = array();

		flowview_get_running_partition_alters(array('plugin_flowview_raw_2024001'));
		flowview_get_running_partition_alters(array('plugin_flowview_raw_2024001'));

		$warnings = array_filter($GLOBALS['__test_cacti_log'] ?? array(), fn ($line) => str_contains($line, 'PROCESS privilege'));

		expect($warnings)->toHaveCount(1)
			->and($GLOBALS['__test_config']['flowview_process_privilege_warned'])->toBe(date('Y-m-d'));
	});
});

it('only passes a well formed CIDR from an ARIN response to the shell', function () {
	expect(flowview_is_cidr('192.0.2.0/24'))->toBeTrue()
		->and(flowview_is_cidr('2001:db8::/32'))->toBeTrue()
		->and(flowview_is_cidr('192.0.2.0/33'))->toBeFalse()
		->and(flowview_is_cidr('192.0.2.0/24;id'))->toBeFalse()
		->and(flowview_is_cidr('$(id)/24'))->toBeFalse()
		->and(flowview_is_cidr(''))->toBeFalse();
});

it('neutralizes CSV cells a spreadsheet would run as formulas', function () {
	expect(flowview_csv_safe('=HYPERLINK("x")'))->toBe("'=HYPERLINK(\"x\")")
		->and(flowview_csv_safe('@SUM(A1)'))->toBe("'@SUM(A1)")
		->and(flowview_csv_safe('-5'))->toBe('-5')
		->and(flowview_csv_safe('host.example.net'))->toBe('host.example.net')
		->and(flowview_csv_safe(42))->toBe(42);
});

it('returns a saved Filter only to a FlowView page', function () {
	expect(flowview_return_page('flowview.php'))->toBe('flowview.php')
		->and(flowview_return_page('https://evil.example/'))->toBe('flowview.php')
		->and(flowview_return_page(null))->toBe('flowview.php');
});

it('cancels only the processes of the query it is given', function () {
	parallel_database_query_cancel(7);

	expect(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM processes')[0]['sql'])->toContain('AND (taskname LIKE ? OR taskname LIKE ?)');
});

describe('the LIMIT and HAVING of a report', function () {
	afterEach(function () {
		$_REQUEST = array();
	});

	it('takes them from the page, keeping a total equal to the Minimum Bytes', function () {
		$_REQUEST = array('cutofflines' => '50', 'exclude' => '5', 'cutoffoctets' => '100');

		expect(flowview_query_limits(array('cutofflines' => '30', 'cutoffoctets' => '200')))->toBe(array('LIMIT 5,50', 'HAVING bytes >= 100'));

		$_REQUEST = array('cutofflines' => '999999');

		expect(flowview_query_limits(array()))->toBe(array('LIMIT 9999999999', ''));
	});

	it('takes them from the saved Filter, only ever as whole numbers', function () {
		expect(flowview_query_limits(array('cutofflines' => '30', 'cutoffoctets' => '200')))->toBe(array('LIMIT 30', 'HAVING bytes >= 200'))
			->and(flowview_query_limits(array('cutofflines' => '999999')))->toBe(array('LIMIT 9999999999', ''))
			->and(flowview_query_limits(array('cutofflines' => '1;DROP', 'cutoffoctets' => '5 OR 1')))->toBe(array('LIMIT 1', 'HAVING bytes >= 5'))
			->and(flowview_query_limits(array('cutofflines' => '-4')))->toBe(array('LIMIT 1', ''))
			->and(flowview_query_limits(array()))->toBe(array('LIMIT 20', ''));
	});
});

describe('the parallel runner', function () {
	it('stops the shard workers of a query, and only those', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 3, 'taskname' => 'db_shard_7', 'pid' => 0)));

		parallel_database_shard_cancel(7);

		expect(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM processes')[0]['params'])->toBe(array('flowview', 'db_shard_7'))
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM processes')[0]['params'])->toBe(array(3));

		plugin_test_reset();
		parallel_database_shard_cancel(8);

		expect(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM processes'))->toBeEmpty();
	});

	it('stops waiting on shards that never finish, and stops their workers', function () {
		if (!function_exists('flowview_launch_workers')) {
			function flowview_launch_workers($query_id, $threads, $running): void {
			}
		}

		$GLOBALS['__test_config']['flowview_parallel_runlimit'] = 1;

		plugin_test_queue_db_result('db_fetch_cell_prepared', 'scheduled');
		plugin_test_queue_db_result('db_fetch_row_prepared', array('map_range_params' => 'not json', 'finished_shards' => 0, 'total_shards' => 1, 'map_table' => 'map_9', 'md5sum_tables' => 'abc'));

		// the running and unfinished counts never fall to zero
		for ($i = 0; $i < 5000; $i++) {
			plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
		}

		$started = microtime(true);
		$stats   = parallel_database_parent_runner(9);

		expect(microtime(true) - $started)->toBeLessThan(10)
			->and($stats['shards'])->toBe(0)
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'parallel_database_query_shard_cache')[0]['params'])->toBe(array('abc', 0, 0, 0, 0))
			->and(implode("\n", $GLOBALS['__test_cacti_log'] ?? array()))->toContain('did not finish its shards within 1 seconds')
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM processes')[0]['params'])->toBe(array('flowview', 'db_shard_9'))
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE parallel_database_query')[0]['params'])->toBe(['failed', 9, 'scheduled']);
	});

	it('has no signature for a partition it can not read', function () {
		plugin_test_queue_db_result('db_fetch_row', array());

		expect(flowview_partition_signature('plugin_flowview_raw_2024001'))->toBe(array());
	});

	it('returns empty stats for a query that no longer exists', function () {
		$GLOBALS['__test_config']['flowview_parallel_runlimit'] = 0;

		expect(parallel_database_parent_runner(9))->toBe(array('threads' => 0, 'shards' => 0, 'cached' => 0, 'total_size' => 0, 'cached_size' => 0))
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'parallel_database_query_shard_cache'))->toBeEmpty();
	});
});

it('says that a record being edited does not exist', function () {
	if (!function_exists('html_start_box')) {
		function html_start_box($title) {
			print "<table title='$title'>";
		}

		function html_end_box() {
			print '</table>';
		}
	}

	ob_start();
	flowview_missing_record_box('The Schedule <5> does not exist.');

	expect(ob_get_clean())->toContain('<em>The Schedule &lt;5&gt; does not exist.</em>');
});

describe('the IRR and ARIN downloads', function () {
	beforeEach(function () {
		$this->dir = sys_get_temp_dir() . '/fv-test-' . bin2hex(random_bytes(8));
		mkdir($this->dir, 0700);
	});

	afterEach(function () {
		foreach (glob($this->dir . '/*') ?: array() as $file) {
			unlink($file);
		}

		rmdir($this->dir);
	});

	it('downloads a file with the curl handle, and says when it can not', function () {
		file_put_contents($this->dir . '/remote.db.gz', 'payload');

		$ch = curl_init();
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

		expect(flowview_irr_download($ch, 'file://' . $this->dir . '/remote.db.gz', $this->dir . '/local.db.gz'))->toBe(0)
			->and(file_get_contents($this->dir . '/local.db.gz'))->toBe('payload')
			->and(flowview_irr_download($ch, 'file://' . $this->dir . '/missing.db.gz', $this->dir . '/other.db.gz'))->toBe(1)
			->and(flowview_irr_download($ch, 'file://' . $this->dir . '/remote.db.gz', $this->dir . '/no/such/dir.gz'))->toBe(1);

		// the handle returns bodies again afterwards, for the next serial
		curl_setopt($ch, CURLOPT_URL, 'file://' . $this->dir . '/remote.db.gz');

		expect(curl_exec($ch))->toBe('payload');
	});

	it('imports an IRR source from a mirror without a shell', function () {
		file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "42\n");
		file_put_contents($this->dir . '/altdb.db.gz', gzencode("route: 192.0.2.0/24\norigin: AS64500\nsource: ALTDB\n\n"));

		expect(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeTrue()
			->and($GLOBALS['__test_config']['flowview_altdb_serial'] ?? null)->toBe('42');
	});

	it('does not import a file that was already in the shared temporary directory', function () {
		$planted = sys_get_temp_dir() . '/altdb.db.gz';

		if (file_exists($planted)) {
			$this->markTestSkipped('The temporary directory already holds an altdb.db.gz.');
		}

		$before = glob(sys_get_temp_dir() . '/flowview-irr-*') ?: [];

		file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "42\n");
		file_put_contents($this->dir . '/altdb.db.gz', gzencode("route: 192.0.2.0/24\norigin: AS64500\nsource: ALTDB\n\n"));
		file_put_contents($planted, 'not ours');

		try {
			expect(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeTrue()
				->and(file_get_contents($planted))->toBe('not ours')
				->and($GLOBALS['__test_config']['flowview_altdb_serial'] ?? null)->toBe('42')
				->and(glob(sys_get_temp_dir() . '/flowview-irr-*') ?: [])->toBe($before);
		} finally {
			unlink($planted);
		}
	});

	it('keeps the records and the serial unless the answer is a registry file', function ($serial, $data) {
		file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', $serial);
		file_put_contents($this->dir . '/altdb.db.gz', $data);

		$GLOBALS['__test_config']['flowview_altdb_serial'] = '42';

		expect(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeTrue()
			->and($GLOBALS['__test_config']['flowview_altdb_serial'])->toBe('42')
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_irr_'))->toBe([]);
	})->with([
		'a page as the serial'           => ["<html>\nNot found</html>\n", gzencode("route: 192.0.2.0/24\norigin: AS64500\n\n")],
		'a page as the file'             => ["43\n", "<html>\n<title>Error: 404</title></html>\n"],
		'a compressed page as the file'  => ["43\n", gzencode("<html>\n<title>Error: 404</title></html>\n")],
		'a compressed file with nothing' => ["43\n", gzencode('')],
	]);

	it('accepts only status 200 from a web server', function ($url, $status, $accepted) {
		expect(flowview_irr_transfer_error($url, 0, $status) === '')->toBe($accepted);
	})->with([
		['https://registry.example/file', 200, true],
		['https://registry.example/file', 204, false],
		['https://registry.example/file', 404, false],
		['https://registry.example/file', 503, false],
		['ftp://registry.example/file', 226, true],
		['ftp://registry.example/file', 502, false],
	]);

	it('reports a transfer that cURL could not complete', function () {
		expect(flowview_irr_transfer_error('ftp://registry.example/file', CURLE_OPERATION_TIMEDOUT, 0))->toContain('imeout');
	});

	it('leaves nothing in the temporary directory when a download fails', function () {
		$before = glob(sys_get_temp_dir() . '/flowview-irr-*') ?: [];

		file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "43\n");

		expect(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeTrue()
			->and($GLOBALS['__test_config']['flowview_altdb_serial'] ?? null)->not->toBe('43')
			->and(glob(sys_get_temp_dir() . '/flowview-irr-*') ?: [])->toBe($before);
	});

	it('reads the owner of an address from ARIN, and its origin from whois with every argument quoted', function () {
		$whois = $this->dir . '/whois';
		file_put_contents($whois, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($this->dir . '/args') . "\necho 'origin:   AS64500'\n");
		chmod($whois, 0700);

		$GLOBALS['__test_config']['flowview_path_whois']     = $whois;
		$GLOBALS['__test_config']['flowview_whois_provider'] = 'whois.example;touch ' . $this->dir . '/pwned';

		file_put_contents($this->dir . '/192.0.2.1', json_encode(array('net' => array(
			'name'      => array('$' => 'EXAMPLE-NET'),
			'netBlocks' => array('netBlock' => array('startAddress' => array('$' => '192.0.2.0'), 'cidrLength' => array('$' => '24'), 'endAddress' => array('$' => '192.0.2.255'), 'description' => array('$' => 'Direct Allocation'))),
		))));

		plugin_test_queue_db_result('db_fetch_cell_prepared', '');
		plugin_test_queue_db_result('db_fetch_cell_prepared', 11);

		$owner = flowview_get_owner_from_arin('192.0.2.1', 'file://' . $this->dir . '/');
		$saved = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_arin_information')[0]['params'];

		expect($owner)->toBe(array('dns_name' => 'ip-192-0-2-1.example-net.net', 'arin_id' => 11))
			->and(array_slice($saved, 0, 6))->toBe(array('192.0.2.0/24', '192.0.2.0/24 - 192.0.2.255', 'EXAMPLE-NET', '', 'Direct Allocation', 'AS64500'))
			->and(array_slice($saved, 6, 5))->toBe(array(0, 0, '', '', ''))
			->and(file($this->dir . '/args', FILE_IGNORE_NEW_LINES))->toBe(array('-h', 'whois.example;touch ' . $this->dir . '/pwned', '--', '192.0.2.0/24'))
			->and(file_exists($this->dir . '/pwned'))->toBeFalse();
	});

	it('reads the first of several ARIN net blocks with every optional key', function () {
		file_put_contents($this->dir . '/198.51.100.1', json_encode(array('net' => array(
			'name'             => array('$' => 'LIST-NET'),
			'registrationDate' => array('$' => '2020-01-02T00:00:00-05:00'),
			'updateDate'       => array('$' => '2021-01-02T00:00:00-05:00'),
			'parentNetRef'     => array('@name' => 'PARENT'),
			'originASes'       => array('originAS' => array('$' => 'AS64501')),
			'comment'          => array('line' => array('$' => 'BEGIN CERTIFICATE')),
			'rdapRef'          => array('$' => 'https://rdap.example/1'),
			'ref'              => array('$' => 'https://whois.example/1'),
			'netBlocks'        => array('netBlock' => array(
				array('startAddress' => array('$' => '198.51.100.0'), 'cidrLength' => array('$' => '25'), 'endAddress' => array('$' => '198.51.100.127')),
				array('startAddress' => array('$' => '198.51.100.128'), 'cidrLength' => array('$' => '25')),
			)),
		))));

		flowview_get_owner_from_arin('198.51.100.1', 'file://' . $this->dir . '/');

		$saved = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_arin_information')[0]['params'];

		expect(array_slice($saved, 0, 6))->toBe(array('198.51.100.0/25', '198.51.100.0/25 - 198.51.100.127', 'LIST-NET', 'PARENT', '', 'AS64501'))
			->and($saved[6])->toBe(strtotime('2020-01-02T00:00:00-05:00'))
			->and($saved[7])->toBe(strtotime('2021-01-02T00:00:00-05:00'))
			->and(array_slice($saved, 8, 3))->toBe(array('', 'https://rdap.example/1', 'https://whois.example/1'));
	});

	it('looks up only an IP address at ARIN', function ($host) {
		file_put_contents($this->dir . '/secret', json_encode(['net' => ['name' => ['$' => 'LEAKED']]]));

		expect(flowview_get_owner_from_arin($host, 'file://' . $this->dir . '/rest/'))->toBeFalse()
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_arin_information'))->toBe([]);
	})->with(['../secret', 'example.com', '192.0.2.1/24', '', '0.0.0.0', [['192.0.2.1']]]);
});

it('escapes the Filter name in a chart title', function () {
	if (!function_exists('html_start_box')) {
		function html_start_box($title) {
			print "<table title='$title'>";
		}

		function html_end_box() {
			print '</table>';
		}
	}

	ob_start();
	flowview_draw_chart('bytes', '<img src=x onerror=alert(1)>');
	$html = ob_get_clean();

	expect($html)->not->toContain('<img')
		->and($html)->toContain('&lt;img src=x onerror=alert(1)&gt;');
});

// #335
it('formats type of service, protocol 0, very large sizes and cached ports', function () {
	$warnings = [];
	set_error_handler(function ($errno, $message) use (&$warnings) {
		$warnings[] = $message;

		return true;
	});

	try {
		$size = plugin_flowview_formatoctet(2 ** 60);
	} finally {
		restore_error_handler();
	}

	expect(parse_type_of_service(8))->toContain('Boolean: 0b00001000,')
		->and(parse_type_of_service(0x28))->toContain('Boolean: 0b00101000,')
		->and(plugin_flowview_get_protocol('0', false))->toBe(plugin_flowview_get_protocol('00', true))
		->and(plugin_flowview_get_protocol('0', false))->not->toBe('')
		->and($warnings)->toBe([])
		->and($size)->toEndWith(' TB');

	plugin_test_queue_db_result('db_fetch_cell_prepared', 'svc-335');

	expect(flowview_translate_port(33535, false))->toBe('svc-335(33535)')
		->and(flowview_translate_port(33535, false))->toBe('svc-335(33535)')
		->and(plugin_test_db_calls('db_fetch_cell_prepared', 'plugin_flowview_ports'))->toHaveCount(1);
});

// #333
it('gives an address no registered domain', function () {
	expect(flowview_get_rdomain_from_domain('203.0.113.9'))->toBe('')
		->and(flowview_get_rdomain_from_domain('2001:db8::1'))->toBe('');
});

it('classifies link local, private and multicast addresses', function ($host, $suffix) {
	$warnings = [];
	set_error_handler(function ($errno, $message) use (&$warnings) {
		$warnings[] = $message;

		return true;
	});

	try {
		$name = flowview_check_for_private_network($host);
	} finally {
		restore_error_handler();
	}

	expect($warnings)->toBe([]);

	if ($suffix === null) {
		expect($name)->toBe($host);
	} else {
		expect($name)->toEndWith($suffix);
	}
})->with([
	'169.254 is link local'     => ['169.254.1.1', '.private.net'],
	'168.254 is public'         => ['168.254.1.1', null],
	'fe80 is link local'        => ['fe80::1', '.linklocal.net'],
	'FE80 is link local'        => ['FE80::1', '.linklocal.net'],
	'fd12 is private'           => ['fd12::1', '.private.net'],
	'ff02 is multicast'         => ['ff02::1', '.mcast.net'],
	'::1 is private'            => ['::1', '.private.net'],
	'a global address is public' => ['2001:db8::1', null],
]);

it('matches a local range without a mask by whole octets, and an empty range never', function ($range, $ip, $expected) {
	$GLOBALS['__test_config']['flowview_local_iprange'] = $range;

	expect(flowview_check_local_iprange($ip))->toBe($expected);
})->with([
	['192.168.1.0', '192.168.1.5', true],
	['192.168.1.0', '192.168.10.5', false],
	['192.168.1.0', '192.168.100.9', false],
	['10.0.0.0', '10.1.2.3', true],
	['10.0.0.0', '100.1.1.1', false],
	['', '192.0.2.1', false],
]);

it('leaves an uncached public address unresolved with Don\'t Resolve DNS', function () {
	$GLOBALS['__test_config']['flowview_dns_method']   = 2;
	$GLOBALS['__test_config']['settings_dns_timeout'] = 1000;

	expect(flowview_get_dns_from_ip('192.0.2.200'))->toBe('192.0.2.200')
		->and(plugin_test_db_calls('db_execute_prepared', 'plugin_flowview_dnscache'))->toBe([]);

	// a private address is named statically, without asking the resolver
	expect(flowview_get_dns_from_ip('10.9.8.7'))->toBe('ip-10-9-8-7.private.net');
});

// #334
it('charts the Destination IP report by destination only', function () {
	expect(get_category_columns(8, 'false'))->toBe(['dst_addr'])
		->and(get_category_columns(8, 'true'))->toBe(['dst_domain']);
});

// #336
it('accepts IPv6 source and destination addresses in a Filter', function ($field, $value, $valid) {
	set_request_var('statistics', 10);
	set_request_var('printed', 0);
	set_request_var('date1', '2026-01-01 00:00:00');
	set_request_var('date2', '2026-01-02 00:00:00');
	set_request_var('sourceip', '');
	set_request_var('destip', '');
	set_request_var($field, $value);

	$result = (string) flowview_check_fields();

	if ($valid) {
		expect($result)->not->toContain('Invalid IP')->not->toContain('Invalid subnet');
	} else {
		expect($result)->toContain('Invalid');
	}
})->with([
	['sourceip', '2001:db8::1', true],
	['sourceip', '2001:db8::/32,192.0.2.1/24', true],
	['destip', 'fe80::1/64', true],
	['sourceip', '2001:db8::1/129', false],
	['sourceip', 'not-an-address', false],
	// a dash excludes the address, which get_ip_filter() builds a NOT from
	['sourceip', '-2001:db8::/32', true],
	['destip', '-192.0.2.1', true],
	['destip', '-not-an-address', false],
	['sourceip', '192.0.2.1/-1', false],
	['destip', '192.0.2.1/24/1', false],
	['sourceip', '192.0.2.0/255.255.255.0', false],
	['postnatsourceip', '2001:db8::1/128', true],
	['postnatsourceip', '192.0.2.1,-invalid', false],
	['postnatdestip', '-192.0.2.0/24', true],
	['postnatdestip', '2001:db8::/129', false],
]);

// #332
it('judges a partition by its own daily or hourly scheme', function ($suffix, $expected) {
	// the cutoff is day 150 (0 based) of 2026
	$cutoff = mktime(12, 0, 0, 5, 31, 2026);

	expect(flowview_partition_expired($suffix, $cutoff))->toBe($expected);
})->with([
	'an old daily table'    => ['2026149', true],
	'a recent daily table'  => ['2026150', false],
	'an old hourly table'   => ['202614923', true],
	'a recent hourly table' => ['202615000', false],
	'not a partition'       => ['2026149_old', false],
	'an unknown length'     => ['20261', false],
]);

it('lists the partitions of a range, including the one it ends in, once each', function ($tz, $mode, $begin, $end, $expected) {
	date_default_timezone_set($tz);

	$GLOBALS['__test_config']['flowview_partition'] = $mode;

	$tables = get_tables_range(strtotime($begin), strtotime($end));

	expect(array_map(fn ($t) => substr($t, strlen('plugin_flowview_raw_')), $tables))->toBe($expected);
})->with([
	'daily, evening to morning'         => ['UTC', 0, '2026-01-01 18:00', '2026-01-02 06:00', ['2026000', '2026001']],
	'hourly, ending later in the hour'  => ['UTC', 1, '2026-01-01 10:30', '2026-01-01 11:45', ['202600010', '202600011']],
	'daily, into a 23 hour day'         => ['America/New_York', 0, '2026-03-07 23:30', '2026-03-08 23:30', ['2026065', '2026066']],
	'daily, over a 25 hour day'         => ['America/New_York', 0, '2026-10-31 12:00', '2026-11-02 01:00', ['2026303', '2026304', '2026305']],
	'hourly, over the repeated hour'    => ['America/New_York', 1, '2026-11-01 00:30', '2026-11-01 02:30', ['202630400', '202630401', '202630402']],
	'daily, ending on a midnight'       => ['UTC', 0, '2026-01-01 18:00', '2026-01-02 00:00', ['2026000', '2026001']],
	'hourly, ending on the hour'        => ['UTC', 1, '2026-01-01 10:30', '2026-01-01 11:00', ['202600010', '202600011']],
	'hourly, within the first repeated hour' => ['Europe/Berlin', 1, '2026-10-25T02:15:00+02:00', '2026-10-25T02:45:00+02:00', ['202629702']],
	'hourly, over a half hour rollback' => ['Australia/Lord_Howe', 1, '2026-04-05T01:30:00+11:00', '2026-04-05T03:05:00+10:30', ['202609401', '202609402', '202609403']],
	'a range ending before it begins'   => ['UTC', 1, '2026-01-01 11:00', '2026-01-01 10:00', []],
]);

describe('materializing a partition without flows', function () {
	beforeEach(function () {
		plugin_test_reset();
	});

	$empty = array('min_date' => null, 'max_date' => null, 'max_sequence' => null, 'row_count' => '0');

	it('caches an empty partition, as it has no flow outside any range, once the cache can tell it is still empty', function ($has_signature, $expected) use ($empty) {
		$GLOBALS['__test_columns']['parallel_database_query_shard_cache'] = array('max_sequence' => $has_signature, 'row_count' => $has_signature);

		expect(flowview_partition_is_empty($empty))->toBeTrue()
			->and(flowview_partition_cacheable($empty, array('2024-01-01 00:00:00', '2024-01-05 00:00:00')))->toBe($expected);
	})->with(array(
		'the cache keeps the row count'   => array(true, true),
		'the upgrade has not added it yet' => array(false, false),
	));

	it('still caches a partition with flows only while they lie inside the range', function () {
		$GLOBALS['__test_columns']['parallel_database_query_shard_cache'] = array('max_sequence' => true, 'row_count' => true);

		$signature = array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-06 00:00:00', 'max_sequence' => 9, 'row_count' => '4');

		expect(flowview_partition_is_empty($signature))->toBeFalse()
			->and(flowview_partition_cacheable($signature, array('2024-01-01 00:00:00', '2024-01-05 00:00:00')))->toBeFalse();
	});

	it('keeps what is cached for an empty partition current only while it stays empty', function ($cached, $current, $expected) use ($empty) {
		expect(flowview_shard_cache_is_current($cached, $current === 'empty' ? $empty : $current))->toBe($expected);
	})->with(array(
		'still empty'                  => array(array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 01:00:00', 'max_sequence' => '0', 'row_count' => '0'), 'empty', true),
		'a flow arrived since'         => array(array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 01:00:00', 'max_sequence' => '0', 'row_count' => '0'), array('min_date' => '2024-01-02 00:10:00', 'max_date' => '2024-01-02 00:11:00', 'max_sequence' => 1, 'row_count' => 1), false),
		'cached with flows, now empty' => array(array('min_date' => '2024-01-02 00:10:00', 'max_date' => '2024-01-02 00:11:00', 'max_sequence' => '5', 'row_count' => '5'), 'empty', false),
		'cached before the count kept' => array(array('min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 01:00:00'), 'empty', false),
	));

	it('does not take a partition for empty when a first flow shows in MAX(sequence) alone', function () {
		expect(flowview_partition_is_empty(array('min_date' => null, 'max_date' => null, 'max_sequence' => 1, 'row_count' => '0')))->toBeFalse();
	});

	it('tells a report without rows from one that failed by whether its requests finished', function ($complete, $expected) {
		plugin_test_queue_db_result('db_fetch_cell_prepared', $complete);

		expect(flowview_requests_complete(array(7, 9)))->toBe($expected)
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM parallel_database_query')[0]['params'])->toBe(array('complete', 7, 9));
	})->with(array(
		'both finished'      => array('2', true),
		'one did not finish' => array('1', false),
	));

	it('runs a request whose scans failed again, rather than handing back its result', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'failed', 'created' => date('Y-m-d H:i:s')));

		expect(flowview_discard_abandoned_request(12))->toBeTrue()
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query')[0]['params'] ?? null)->not->toBeNull();
	});

	it('has no finished report when no request was made', function () {
		expect(flowview_requests_complete(array()))->toBeFalse()
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'parallel_database_query'))->toBe(array());
	});
});

describe('finding the gaps in the flows', function () {
	$base = mktime(8, 0, 0, 6, 10, 2026);
	$at   = fn (int $hour) => plugin_test_partition_at($base + $hour * 3600);

	beforeEach(function () {
		plugin_test_reset();
		$GLOBALS['__test_cacti_log'] = array();
	});

	it('finds empty and missing partitions between partitions with flows', function () use ($base, $at) {
		$gaps = flowview_data_gaps(array(
			$at(0) => 10, $at(1) => 0, $at(2) => 0, $at(3) => 12,
			// hours 4 and 5 have no partition at all
			$at(6) => 4,
			'plugin_flowview_queries' => 0,
		));

		expect($gaps)->toBe(array(
			array('start' => $base + 3600, 'end' => $base + 3 * 3600, 'partitions' => array($at(1), $at(2))),
			array('start' => $base + 4 * 3600, 'end' => $base + 6 * 3600, 'partitions' => array()),
		));
	});

	it('is no gap before the first or after the last partition with flows', function () use ($at) {
		expect(flowview_data_gaps(array($at(0) => 0, $at(1) => 5, $at(2) => 7, $at(3) => 0)))->toBe(array())
			->and(flowview_data_gaps(array()))->toBe(array());
	});

	it('leaves out a partition that starts after now, of an exporter whose clock is ahead', function () use ($base, $at) {
		$counts = array($at(0) => 10, $at(1) => 12, $at(5) => 3);

		expect(flowview_data_gaps($counts, $base + 2 * 3600))->toBe(array())
			->and(flowview_data_gaps($counts, $base + 5 * 3600))->toHaveCount(1);
	});

	it('logs each gap once, with its time and empty partitions', function () use ($base, $at) {
		$counts = array($at(0) => 10, $at(1) => 0, $at(2) => 0, $at(3) => 12);

		expect(flowview_log_data_gaps($counts))->toBe(1)
			->and($GLOBALS['__test_cacti_log'])->toHaveCount(1)
			->and($GLOBALS['__test_cacti_log'][0])->toContain('stored no flows from ' . date('Y-m-d H:i', $base + 3600) . ' to ' . date('Y-m-d H:i', $base + 3 * 3600) . ' (2 Hours)')
			->toContain('disk was full')->toContain('Empty partitions: 2 (' . $at(1) . ' to ' . $at(2) . ')')
			->and(read_config_option('flowview_data_gap_logged'))->toBe($base + 3 * 3600);

		// a later gap is logged once the flows after it arrive, the earlier one is not logged again
		$counts += array($at(5) => 3);

		expect(flowview_log_data_gaps($counts))->toBe(1)
			->and(flowview_log_data_gaps($counts))->toBe(0)
			->and($GLOBALS['__test_cacti_log'])->toHaveCount(2)
			->and($GLOBALS['__test_cacti_log'][1])->toContain('(1 Hour)')->not->toContain('Empty partitions');
	});

	it('logs only the newest gaps one by one the first time, and says how many more there are', function () use ($at) {
		$counts = array();

		for ($hour = 0; $hour <= 2 * (FLOWVIEW_DATA_GAP_LOG_MAX + 2); $hour += 2) {
			$counts[$at($hour)] = 1;
		}

		expect(flowview_log_data_gaps($counts))->toBe(FLOWVIEW_DATA_GAP_LOG_MAX + 2)
			->and($GLOBALS['__test_cacti_log'])->toHaveCount(FLOWVIEW_DATA_GAP_LOG_MAX + 1)
			->and($GLOBALS['__test_cacti_log'][0])->toContain('2 older gap(s)');
	});

	it('keeps when the poller found each gap, the newest only, and not again once logged', function () use ($base, $at) {
		$counts = [$at(0) => 10, $at(1) => 0, $at(2) => 12];
		$before = time();

		flowview_log_data_gaps($counts);

		$found = flowview_data_gap_found();
		$key   = ($base + 3600) . ':' . ($base + 2 * 3600);

		expect(array_keys($found))->toBe([$key])
			->and($found[$key])->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual(time());

		// a gap found earlier keeps its time
		$GLOBALS['__test_config']['flowview_data_gap_found']  = json_encode([$key => 5, 'junk' => 'x']);
		$GLOBALS['__test_config']['flowview_data_gap_logged'] = 0;

		flowview_log_data_gaps($counts);

		expect(flowview_data_gap_found())->toBe([$key => 5]);

		$counts                                               = [];
		$GLOBALS['__test_config']['flowview_data_gap_logged'] = 0;

		for ($hour = 0; $hour <= 2 * (FLOWVIEW_DATA_GAP_FOUND_MAX + 5); $hour += 2) {
			$counts[$at($hour)] = 1;
		}

		flowview_log_data_gaps($counts);

		$found = flowview_data_gap_found();

		expect($found)->toHaveCount(FLOWVIEW_DATA_GAP_FOUND_MAX)
			->and(array_key_first($found))->toBe(($base + (2 * (FLOWVIEW_DATA_GAP_FOUND_MAX + 5) - 1) * 3600) . ':' . ($base + 2 * (FLOWVIEW_DATA_GAP_FOUND_MAX + 5) * 3600));
	});

	it('reads the estimates from information_schema when it is not given them', function () use ($at) {
		plugin_test_queue_db_result('db_fetch_assoc', array(array('name' => $at(0), 'rows' => '40'), array('name' => 'plugin_flowview_queries', 'rows' => '3')));

		expect(flowview_partition_row_counts())->toBe(array($at(0) => 40))
			->and(plugin_test_db_calls('db_fetch_assoc', 'information_schema.TABLES')[0]['sql'])->toContain('plugin_flowview_raw_%');
	});

	it('reports no gap, and does not move what was logged, when a partition can not be read', function () use ($at) {
		plugin_test_queue_db_result('db_fetch_cell', false);
		$GLOBALS['__test_config']['flowview_data_gap_logged'] = 7;

		expect(flowview_partition_row_counts(array($at(0) => 4, $at(1) => 0, $at(2) => 3)))->toBeNull();

		plugin_test_queue_db_result('db_fetch_assoc', false);

		expect(flowview_log_data_gaps())->toBe(0)
			->and($GLOBALS['__test_cacti_log'])->toBe(array())
			->and(read_config_option('flowview_data_gap_logged'))->toBe(7);
	});

	it('looks at a partition information_schema says is empty, as InnoDB only estimates it', function () use ($at) {
		plugin_test_queue_db_result('db_fetch_cell', '1');

		expect(flowview_partition_row_counts(array($at(0) => 40, $at(1) => 0, 'plugin_flowview_queries' => 0)))->toBe(array($at(0) => 40, $at(1) => 1))
			->and(plugin_test_db_calls('db_fetch_cell', 'LIMIT 1'))->toHaveCount(1);
	});
});
