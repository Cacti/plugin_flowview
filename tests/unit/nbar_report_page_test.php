<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

it('renders combined IPv6 reports with protected controls and escaped rows', function ($view) {
	global $config, $graph_timespans, $lid, $combined_lids;
	plugin_test_reset();
	flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
	// Import only time constants; the unit harness already defines poller constants.
	$constants = file_get_contents($config['base_path'] . '/include/global_constants.php');
	preg_match_all("/define\('((?:GT_|GTS_)[A-Z0-9_]+)', ([0-9]+)\);/", $constants, $matches, PREG_SET_ORDER);

	foreach ($matches as $match) {
		if (!defined($match[1])) {
			define($match[1], (int) $match[2]);
		}
	}

	if (!function_exists('csrf_get_tokens')) {
		function csrf_get_tokens(): string {
			return 'unit-csrf-token';
		}
	}

	if (!function_exists('html_start_box')) {
		function html_start_box(mixed ...$args): void {
			print '<table>';
		}
	}

	if (!function_exists('html_end_box')) {
		function html_end_box(mixed ...$args): void {
			print '</table>';
		}
	}

	if (!function_exists('bottom_footer')) {
		function bottom_footer(): void {
			$GLOBALS['__test_footer_rendered'] = true;
		}
	}
	$empty                                                        = $view === 'no-devices';
	$GLOBALS['__test_config']['flowview_nbar_schema_version']     = (string) FLOWVIEW_NBAR_SCHEMA_VERSION;
	$GLOBALS['__test_user_settings']['flowview_nbar_preferences'] = json_encode(['listeners' => $empty ? [] : [1, 2, 3], 'prefixes' => ['2001:db8::/64'], 'dns' => '0']);
	$graph_timespans                                              = [GT_LAST_HALF_HOUR => 'Last Half Hour', GT_LAST_HOUR => 'Last Hour', GT_LAST_DAY => 'Last Day', GT_LAST_WEEK => 'Last Week'];
	$now                                                          = (int) floor(time() / 60) * 60;
	$_REQUEST                                                     = ['mode' => in_array($view, ['no-devices', 'listing-failed', 'apps-late-failed'], true) ? 'apps' : $view, 'page' => '500', 'listener' => '0', 'family' => '6', 'host' => '2001:db8::10', 'app' => '7', 'predefined_timespan' => '0', 'date1' => date('Y-m-d H:i', $now - 1200), 'date2' => date('Y-m-d H:i', $now), 'lock_range' => '1', 'context' => json_encode(['report' => 's10', 'unexpected' => ['nested']])];
	$_SERVER['REQUEST_METHOD']                                    = 'GET';

	if ($empty) {
		// No capture device exists: the report must still build valid SQL instead of IN ().
		ob_start();
		require_once(dirname(__DIR__, 2) . '/flowview_sections.php');
		require(dirname(__DIR__, 2) . '/nbar_report.php');
		ob_end_clean();
		$sql = implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql'));
		expect($lid)->toBe(0);
		expect($sql)->not->toContain('IN ()');
		expect(implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql')))->toContain('d.listener_id IN (0)');

		return;
	}

	for ($i = 0; $i < 3; $i++) {
		plugin_test_queue_db_result('db_fetch_assoc', []);
	}
	plugin_test_queue_db_result('db_fetch_assoc', [['id' => 1, 'name' => '<router>'], ['id' => 2, 'name' => 'Second'], ['id' => 3, 'name' => 'Third']]);

	for ($i = 0; $i < 3; $i++) {
		// A failed history read must stop the page instead of reading as an empty history.
		$view === 'listing-failed' ? plugin_test_queue_db_result('db_fetch_row_prepared', false) : plugin_test_queue_slices([fv_nbar_data_table($now - 60)]);
	}

	for ($i = 0; $i < 6; $i++) {
		plugin_test_queue_db_result('db_fetch_row_prepared', ['hour' => (int) (floor(($now - 60) / 3600) * 3600)]);
		plugin_test_queue_db_result('db_fetch_row', ['minute' => $now - 60]);
	}
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => '<app>', 'bytes' => 1000000]]);

	if ($view === 'listing-failed') {
		$GLOBALS['__test_footer_rendered'] = false;
		ob_start();
		require_once(dirname(__DIR__, 2) . '/flowview_sections.php');
		require(dirname(__DIR__, 2) . '/nbar_report.php');
		$html = ob_get_clean();
		expect($html)->toContain('Unable to read the NBAR records. Please try again.', 'Setup guide');
		expect($html)->not->toContain('&lt;app&gt;', 'nbarPageNumber');
		expect($GLOBALS['__test_footer_rendered'])->toBeTrue();
		$sql = implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql'));
		expect($sql)->not->toContain('UNION ALL', 'GROUP BY d.app_id');

		return;
	}

	if ($view === 'apps-late-failed') {
		// The record checks and the feed status succeed, then the chart and the applications table each fail to list the slices.
		for ($i = 0; $i < 3; $i++) {
			plugin_test_queue_slices([fv_nbar_data_table($now - 60)]);
		}
		plugin_test_queue_db_result('db_fetch_assoc', false);
		plugin_test_queue_db_result('db_fetch_assoc', false);
		$GLOBALS['__test_footer_rendered'] = false;
		ob_start();
		require_once(dirname(__DIR__, 2) . '/flowview_sections.php');
		require(dirname(__DIR__, 2) . '/nbar_report.php');
		$html = ob_get_clean();
		expect($html)->toContain('Unable to load application chart. Please try again.', 'Unable to load applications. Please try again.');
		expect($html)->not->toContain('&lt;app&gt;', 'Unable to read the NBAR records', 'Unable to load NBAR status');
		expect($GLOBALS['__test_footer_rendered'])->toBeTrue();
		expect(implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql')))->not->toContain('GROUP BY d.app_id');

		return;
	}

	if ($view === 'connections') {
		for ($i = 0; $i < 7; $i++) {
			plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
		}

		// the grouped fallback runs bounded on MariaDB
		plugin_test_queue_db_result('db_fetch_cell', '11.8.9-MariaDB');
	}
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['src' => '2001:db8::10', 'dst' => '2001:db8::20', 'sport' => 12345, 'dport' => 443, 'protocol' => 6, 'app_id' => '7', 'name' => '<app>', 'bytes' => 1000000, 'packets' => 20, 'records' => 2, 'first_seen' => $now - 600, 'last_seen' => $now - 60]]);
	ob_start();
	require_once(dirname(__DIR__, 2) . '/flowview_sections.php');
	require(dirname(__DIR__, 2) . '/nbar_report.php');
	$html = ob_get_clean();
	expect($html)->toContain('unit-csrf-token', 'method="post"', '&lt;router&gt;', '&lt;app&gt;', '2001:db8::10', 'First seen', 'Last seen', 'Setup guide', 'flowviewNbarInitTable');
	expect($html)->not->toContain('<app>', '<router>', 'unexpected', '<scriptnonce');
	expect($lid)->toBe(0);
	expect($combined_lids)->toBe([1, 2, 3]);
	expect($GLOBALS['__test_footer_rendered'])->toBeTrue();
	$sql = implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql'));
	expect($sql)->toContain('LENGTH(d.src)=16', 'd.app_id=?', 'INET6_ATON(?)');

	if ($view === 'connections') {
		expect($html)->toContain('Source IP', 'Destination IP', 'TCP', 'Counting total pages', 'Previous', 'nbarPageNumber', 'Back to top applications');
		expect($html)->not->toContain('All conversations');
	}
})->with(['apps', 'connections', 'no-devices', 'listing-failed', 'apps-late-failed']);
