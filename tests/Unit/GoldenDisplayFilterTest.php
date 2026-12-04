<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Characterisation tests for flowview_display_filter().
 *
 * Each case draws the report page's filter for one request and compares the
 * HTML and script it printed, the database calls it made and the request
 * variables it changed with the trace recorded before the function was split
 * up.  See tests/helpers/golden.php.
 *
 * The matrix covers no Filter, a Filter with a statistical, a printed, an
 * unknown or no report, a Filter that is gone, each way the Report and Sort
 * Field selects are filled, the summary report, every select and checkbox
 * selected, and no timespans or time shifts.
 */

require_once __DIR__ . '/../helpers/golden.php';

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/functions.php';
});

/**
 * Draw the filter for one case and record what it did.
 *
 * @param array<string, mixed> $o request, rows (db_fetch_row_prepared results), timespans, timeshifts
 *
 * @return array<string, mixed>
 */
function fv_golden_display(array $o): array {
	plugin_test_reset();

	$_REQUEST = $o['request'] ?? array();

	$GLOBALS['graph_timespans'] = $o['timespans'] ?? array(1 => 'Last Half Hour', 2 => 'Last Hour', 7 => 'Last Day');
	$GLOBALS['graph_timeshifts'] = $o['timeshifts'] ?? array(1 => '30 Min', 2 => '1 Hour', 3 => '2 Hours');

	/* includes/arrays.php (devices, templates, streams), then the Filters */
	foreach (range(1, 3) as $unused) {
		plugin_test_queue_db_result('db_fetch_assoc', array());
	}

	plugin_test_queue_db_result('db_fetch_assoc', $o['queries'] ?? array(
		array('id' => '4', 'name' => 'Top <Talkers>'),
		array('id' => '5', 'name' => 'Other'),
	));

	foreach ($o['rows'] ?? array() as $row) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $row);
	}

	return flowview_golden_capture(function () {
		flowview_display_filter();

		return null;
	});
}

/**
 * @return array<string, array<string, mixed>>
 */
function fv_golden_display_cases(): array {
	$stat  = array('name' => 'Top Talkers', 'statistics' => '10', 'printed' => '0');
	$print = array('name' => 'Flow Times', 'statistics' => '0', 'printed' => '1');
	$none  = array('name' => 'Empty', 'statistics' => '0', 'printed' => '0');

	return array(
		'an empty request'                   => array(),
		'no Filter selected'                 => array('request' => array('query' => '-1', 'report' => '0')),
		'no Filter selected, a report asked for' => array('request' => array('query' => '-1', 'report' => 's10')),
		'a statistical Filter'               => array('request' => array('query' => '4'), 'rows' => array($stat)),
		'a printed Filter'                   => array('request' => array('query' => '4', 'report' => 'p1'), 'rows' => array($print)),
		'a Filter with an unknown report'    => array('request' => array('query' => '4'), 'rows' => array(array('name' => 'Odd', 'statistics' => '13', 'printed' => '0'))),
		'a Filter that is gone'              => array('request' => array('query' => '4', 'report' => '0'), 'rows' => array(array(), array())),
		'a statistical report asked for'     => array('request' => array('query' => '4', 'report' => 's10', 'sortfield' => 'src_addr'), 'rows' => array($none)),
		'a printed report asked for'         => array('request' => array('query' => '4', 'report' => 'p7', 'sortfield' => 'dst_port'), 'rows' => array($none)),
		'the summary report asked for'       => array('request' => array('query' => '4', 'report' => 's99', 'cutofflines' => '50'), 'rows' => array($none)),
		'an unknown report asked for'        => array('request' => array('query' => '4', 'report' => 's55'), 'rows' => array($none)),
		'an unknown printed report asked for'=> array('request' => array('query' => '4', 'report' => 'p55'), 'rows' => array($none)),
		'a numeric sort field'               => array('request' => array('query' => '4', 'report' => 's10', 'sortfield' => '5'), 'rows' => array($none)),
		'a zero sort field'                  => array('request' => array('query' => '4', 'report' => 's10', 'sortfield' => '0'), 'rows' => array($none)),
		'no report, a statistical Filter'    => array('request' => array('query' => '4', 'report' => '0'), 'rows' => array($none, array('statistics' => '10', 'printed' => '0', 'sortfield' => '3'))),
		'no report, a printed Filter'        => array('request' => array('query' => '4', 'report' => 'p0'), 'rows' => array($none, array('statistics' => '0', 'printed' => '1', 'sortfield' => 'start_time'))),
		'no report, a Filter without one'    => array('request' => array('query' => '4', 'report' => 's0'), 'rows' => array($none, array('statistics' => '0', 'printed' => '0', 'sortfield' => 'bytes'))),
		'no report, the Filter is gone'      => array('request' => array('query' => '4', 'report' => '0'), 'rows' => array($none, array())),
		'every option chosen'                => array('request' => array(
			'query'                => '5',
			'report'               => 's10',
			'sortfield'            => 'flows',
			'cutofflines'          => '50',
			'cutoffoctets'         => '1024',
			'exclude'              => '3',
			'domains'              => 'true',
			'usenat'               => 'true',
			'predefined_timespan'  => '0',
			'predefined_timeshift' => '2',
			'graph_type'           => 'pie',
			'graph_height'         => '500',
			'table'                => 'true',
			'bytes'                => 'true',
			'packets'              => 'true',
			'flows'                => 'true',
			'statistics'           => '99',
			'date1'                => "2024-01-01 00:00'\"<x>",
			'date2'                => '2024-01-02 00:00',
		), 'rows' => array($none)),
		'the top sample excluded'            => array('request' => array('query' => '-1', 'exclude' => '1', 'statistics' => '10', 'graph_type' => 'treemap', 'predefined_timespan' => '7')),
		'no timespans or time shifts'        => array('request' => array('query' => '-1'), 'timespans' => array(), 'timeshifts' => array()),
		'no Filters'                         => array('request' => array('query' => '-1'), 'queries' => array()),
		'a graph type with a quote'          => array('request' => array('query' => '-1', 'graph_type' => "bar';x='")),
	);
}

it('does what it did before the refactor', function (string $case) {
	$cases = fv_golden_display_cases();

	flowview_golden_assert('flowview_display_filter', $case, fv_golden_display($cases[$case]));
})->with(array_keys(fv_golden_display_cases()));

it('labels the save and rename dialog buttons with their text only', function () {
	$output = fv_golden_display(array('request' => array('query' => '-1')))['output'];

	foreach (array('ssave' => 'Save', 'scancel' => 'Cancel', 'dsave' => 'Continue', 'dcancel' => 'Cancel') as $id => $label) {
		expect($output)->toMatch("/<button id='$id' [^>]*>$label<\\/button>/");
	}
});

it('writes the graph type into the filter page script as a string literal', function (string $graph_type) {
	$output = fv_golden_display(array('request' => array('query' => '-1', 'graph_type' => $graph_type)))['output'];

	expect(preg_match('/var graphType = (.*);\n/', $output, $match))->toBe(1);
	expect($match[1])->not->toMatch('/[\'<>&]/');
	expect(json_decode($match[1]))->toBe($graph_type);
})->with(array(
	'a chart type'   => array('bar'),
	'a quote'        => array("bar';x='"),
	'markup'         => array('</script><b>'),
	'an ampersand'   => array('bar&lt;x'),
));
