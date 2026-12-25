<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// tests/ ships inside the plugin directory, so this file does nothing outside the test runner
if (!function_exists('beforeAll')) {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
	}

	exit;
}

require_once dirname(__DIR__, 2) . '/includes/database_details.php';

beforeEach(function () {
	plugin_test_reset();
});

/**
 * Queues the database answers of one details request and runs it.
 *
 * @param array      $ids  The row id the page sends, as column => value
 * @param array|null $row  The record the table holds, or null for an AS number
 * @param array      $then The rows read after the record, such as its maintainers
 *
 * @return array|false What the details flyout is sent
 */
function flowview_test_item_details(array $ids, ?array $row = null, array $then = []): array|false {
	set_request_var('tab', 'aut_num');
	set_request_var('id', 'line_' . base64_encode((string) json_encode($ids)));

	// SHOW TABLES LIKE, for flowview_db_table_exists()
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_aut_num');

	plugin_test_queue_db_result('db_fetch_assoc', [
		['Field' => 'aut_num', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
		['Field' => 'source',  'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
		['Field' => 'descr',   'Type' => 'mediumtext', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
		['Field' => 'origin_asn', 'Type' => 'bigint(20) unsigned', 'Null' => 'YES', 'Default' => null, 'Extra' => 'STORED GENERATED'],
	]);

	plugin_test_queue_db_result('db_fetch_row_prepared', $row ?? ['aut_num' => 'AS64500', 'source' => 'TEST', 'descr' => 'Example <b>network</b>']);

	foreach ($then as $next) {
		plugin_test_queue_db_result('db_fetch_row_prepared', $next);
	}

	return flowview_item_details(['descr' => ['display' => 'Description &amp; Notes']]);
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

	expect($details)->toBeArray()
		->and($reads)->toHaveCount(1)
		->and($reads[0]['sql'])->toContain('FROM plugin_flowview_irr_aut_num')
		->and($reads[0]['sql'])->toContain('WHERE aut_num = ? AND source = ?')
		->and($reads[0]['params'])->toBe(['AS64500', 'TEST']);
});

it('sends the record as text, with its labels decoded, for the flyout to insert as text', function () {
	expect(flowview_test_item_details(['aut_num' => 'AS64500', 'source' => 'TEST']))->toBe([
		'title'    => 'AS64500',
		'subtitle' => 'TEST',
		'sections' => [['title' => 'General', 'fields' => [['Aut num', 'AS64500'], ['Source', 'TEST'], ['Description & Notes', 'Example <b>network</b>']]]],
		'record'   => ['aut_num' => 'AS64500', 'source' => 'TEST', 'descr' => 'Example <b>network</b>'],
	]);
});

it('sends the record to copy without its generated columns, and an unset date as null', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64500'], [
		'aut_num' => 'AS64500', 'source' => 'TEST', 'country' => '', 'origin_asn' => 64500, 'present' => 1, 'last_modified' => '0000-00-00 00:00:00',
	]);

	expect($details['record'])->toBe(['aut_num' => 'AS64500', 'source' => 'TEST', 'country' => '', 'last_modified' => null]);
});

it('leaves out generated and empty columns, and shows free text and long values as blocks', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64500'], [
		'aut_num'    => 'AS64500', 'source' => 'TEST', 'descr' => str_repeat('x', 161), 'remarks' => "line one\nline two",
		'origin_asn' => 64500, 'present' => 1, 'last_modified' => '0000-00-00 00:00:00', 'country' => '',
	]);

	expect($details['sections'])->toBe([
		['title' => 'General', 'fields' => [['Aut num', 'AS64500'], ['Source', 'TEST']]],
		['title' => 'Description & Notes', 'text' => str_repeat('x', 161)],
		['title' => 'Remarks', 'text' => "line one\nline two"],
	]);
});

it('reads nothing when a key is not a column of the table', function () {
	expect(flowview_test_item_details(['aut_num' => 'AS64501', 'aut_num OR source' => 'TEST']))->toBeFalse()
		->and(flowview_test_row_reads())->toBe([]);
});

it('reads nothing when a key is a column of another table', function () {
	expect(flowview_test_item_details(['route' => '192.0.2.0/24']))->toBeFalse()
		->and(flowview_test_row_reads())->toBe([]);
});

it('adds the maintainers of the record, as their registry describes them', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64500'], ['aut_num' => 'AS64500', 'source' => 'TEST', 'mnt_by' => "TEST-MNT\nGONE-MNT", 'last_modified' => '2026-12-18 13:51:26'],
		[['mntner' => 'TEST-MNT', 'source' => 'TEST', 'descr' => 'Test maintainer', 'auth' => str_repeat('k', 200)]]);

	expect($details['subtitle'])->toBe('TEST · 2026-12-18 13:51:26')
		->and(end($details['sections']))->toBe(['title' => 'Maintainer TEST-MNT', 'fields' => [['Description & Notes', 'Test maintainer'], ['Auth', str_repeat('k', 200)]]])
		->and(array_column(flowview_test_row_reads(), 'params'))->toBe([['AS64500'], ['TEST-MNT', 'TEST'], ['GONE-MNT', 'TEST']]);
});

it('titles a set in capitals and a route with its origin', function () {
	set_request_var('tab', 'as_set');
	set_request_var('id', 'line_' . base64_encode((string) json_encode(['as_set' => 'as-example'])));
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_as_set');
	plugin_test_queue_db_result('db_fetch_assoc', [['Field' => 'as_set', 'Type' => 'varchar(128)', 'Null' => 'NO', 'Default' => '', 'Extra' => '']]);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['as_set' => 'as-example', 'source' => 'RADB']);

	expect(flowview_item_details([])['title'])->toBe('AS-EXAMPLE');

	set_request_var('tab', 'route');
	set_request_var('id', 'line_' . base64_encode((string) json_encode(['route' => '192.0.2.0/24'])));
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_route');
	plugin_test_queue_db_result('db_fetch_assoc', [['Field' => 'route', 'Type' => 'varchar(64)', 'Null' => 'NO', 'Default' => '', 'Extra' => '']]);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['route' => '192.0.2.0/24', 'source' => 'RADB', 'origin' => 'AS64500']);

	expect(flowview_item_details([]))->toMatchArray(['title' => '192.0.2.0/24', 'subtitle' => 'AS64500 · RADB']);
});

it('handles empty row identifiers and missing rows', function () {
	expect(flowview_test_item_details([]))->toBeFalse();
	plugin_test_reset();
	expect(flowview_test_item_details(['aut_num' => 'AS64500'], []))->toBe(['title' => '', 'subtitle' => '', 'sections' => [], 'record' => []]);
});
