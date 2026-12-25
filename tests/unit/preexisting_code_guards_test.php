<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Regression coverage for the PHPStan level 8 and cacti_sizeof() fixes in pre-existing code.

beforeEach(function () {
	plugin_test_reset();
	date_default_timezone_set('UTC');
	$GLOBALS['__test_db_calls'] = [];
});

it('maps table column definitions and tolerates a failed column lookup', function () {
	plugin_test_queue_db_result('db_fetch_assoc', [
		['Field' => 'id', 'Type' => 'int(11)', 'Null' => 'NO', 'Default' => null, 'Extra' => 'auto_increment'],
		['Field' => 'name', 'Type' => 'varchar(64)', 'Null' => 'YES', 'Default' => '', 'Extra' => ''],
	]);

	expect(flowview_db_get_table_column_types('plugin_flowview_devices'))->toBe([
		'id'   => ['type' => 'int(11)', 'null' => 'NO', 'default' => null, 'extra' => 'auto_increment'],
		'name' => ['type' => 'varchar(64)', 'null' => 'YES', 'default' => '', 'extra' => ''],
	]);

	plugin_test_queue_db_result('db_fetch_assoc', false);

	expect(flowview_db_get_table_column_types('plugin_flowview_devices'))->toBe([]);
});

it('does not mark the legacy import done when the Listeners can not be read', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	$GLOBALS['__test_config']['path_flows_dir'] = __DIR__;
	plugin_test_queue_db_result('db_fetch_assoc', false);

	ob_start();
	import_flows();
	$output = ob_get_clean();

	expect($GLOBALS['__test_config'])->not->toHaveKey('flowview_legacy_import_completed')
		->and($GLOBALS['__test_config'])->not->toHaveKey('flowview_last')
		->and($output)->toContain('Unable to read the Listeners');
});

it('marks the legacy import done when there are no Listeners', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	$GLOBALS['__test_config']['path_flows_dir'] = __DIR__;
	plugin_test_queue_db_result('db_fetch_assoc', []);

	import_flows();

	expect($GLOBALS['__test_config']['flowview_legacy_import_completed'])->toBe('true');
});

it('passes the report format loader a boolean report tag', function () {
	global $config;

	$constants = file_get_contents($config['base_path'] . '/include/global_constants.php');
	preg_match_all("/define\\('((?:GT_|GTS_)[A-Z0-9_]+)', ([0-9]+)\\);/", $constants, $matches, PREG_SET_ORDER);

	foreach ($matches as $match) {
		if (!defined($match[1])) {
			define($match[1], (int) $match[2]);
		}
	}

	if (!defined('DEFAULT_TIMESPAN')) {
		define('DEFAULT_TIMESPAN', 1800);
	}

	$GLOBALS['__test_report_format_loader'] = function ($format_file, &$output, &$report_tag_included, &$theme): bool {
		$GLOBALS['__test_report_tag_argument'] = $report_tag_included;

		throw new RuntimeException('format loader reached');
	};
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 1, 'title' => 'Nightly', 'query_id' => 0, 'format_file' => '']);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 1, 'name' => 'Top talkers', 'timespan' => GT_LAST_HOUR]);

	expect(fn () => plugin_flowview_run_schedule(1, 1))->toThrow(RuntimeException::class, 'format loader reached');
	expect($GLOBALS['__test_report_tag_argument'])->toBeFalse();
});

it('returns no data for a saved query that does not exist and no report was requested', function () {
	if (!function_exists('cacti_session_close')) {
		function cacti_session_close(): void {
		}
	}
	$_REQUEST = ['cutofflines' => '999999'];

	expect(run_flow_query(false, 1, 1000, 2000))->toBeFalse();
});
