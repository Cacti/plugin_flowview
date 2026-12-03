<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* tests/ ships inside the plugin directory, so this file does nothing outside the test runner */
if (!function_exists('beforeAll')) {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
	}

	exit;
}

require_once dirname(__DIR__, 2) . '/includes/database_details.php';

beforeAll(function () {
	if (!function_exists('html_start_box')) { function html_start_box(...$args) {} }
	if (!function_exists('html_end_box'))   { function html_end_box(...$args) {} }
});

beforeEach(function () {
	plugin_test_reset();
});

/**
 * Queues the database answers of one details request and runs it.
 *
 * @param array $ids The row id the page sends, as column => value
 *
 * @return array{result: bool, output: string}
 */
function flowview_test_item_details(array $ids, ?array $row = null): array {
	set_request_var('tab', 'aut_num');
	set_request_var('id', 'line_' . base64_encode((string) json_encode($ids)));

	/* SHOW TABLES LIKE, for flowview_db_table_exists() */
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_aut_num');

	plugin_test_queue_db_result('db_fetch_assoc', [
		['Field' => 'aut_num', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
		['Field' => 'source',  'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
		['Field' => 'descr',   'Type' => 'varchar(128)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
	]);

	plugin_test_queue_db_result('db_fetch_row_prepared', $row ?? ['aut_num' => 'AS64500', 'source' => 'TEST', 'descr' => 'Example <b>network</b>']);

	ob_start();
	$result = flowview_render_item_details(['descr' => ['display' => 'Description']]);
	$output = (string) ob_get_clean();

	return ['result' => $result, 'output' => $output];
}

/**
 * @return array<int, array> The prepared row reads that were made
 */
function flowview_test_row_reads(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_fetch_row_prepared';
	}));
}

it('reads the row by the columns of the table it was sent', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64500', 'source' => 'TEST']);
	$reads   = flowview_test_row_reads();

	expect($details['result'])->toBeTrue()
		->and($reads)->toHaveCount(1)
		->and($reads[0]['sql'])->toContain('FROM plugin_flowview_irr_aut_num')
		->and($reads[0]['sql'])->toContain('WHERE aut_num = ? AND source = ?')
		->and($reads[0]['params'])->toBe(['AS64500', 'TEST']);
});

it('escapes the values of the row it shows', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64500', 'source' => 'TEST']);

	expect($details['output'])->toContain('Example &lt;b&gt;network&lt;/b&gt;')
		->and($details['output'])->not->toContain('<b>network</b>');
});

it('reads nothing when a key is not a column of the table', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64501', 'aut_num OR source' => 'TEST']);

	expect($details['result'])->toBeFalse()
		->and(flowview_test_row_reads())->toBe([])
		->and($details['output'])->toBe('');
});

it('reads nothing when a key is a column of another table', function () {
	$details = flowview_test_item_details(['route' => '192.0.2.0/24']);

	expect($details['result'])->toBeFalse()
		->and(flowview_test_row_reads())->toBe([]);
});

it('renders the registry maintainer referenced by an item', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', ['mnt_by' => 'TEST-MNT', 'source' => 'TEST']);
	$details = flowview_test_item_details(['aut_num' => 'AS64500'], ['as_set' => 'as-example', 'remarks' => 'Test maintainer']);

	expect($details['output'])->toContain('AS-EXAMPLE', 'Test maintainer')
		->and(flowview_test_row_reads()[1]['params'])->toBe(['TEST-MNT', 'TEST']);
});

it('handles empty row identifiers and missing rows', function () {
	expect(flowview_test_item_details([])['result'])->toBeFalse();
	plugin_test_reset();
	expect(flowview_test_item_details(['aut_num' => 'AS64500'], [])['output'])->toContain('No Details Found');
});
