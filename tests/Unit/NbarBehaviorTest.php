<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_connections.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_query.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_preferences.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_timespan.php');
});

beforeEach(function () {
	plugin_test_reset();
	$GLOBALS['flowview_cnn'] = 'nbar-test-connection';
});

it('adds and compares byte totals without floating point rounding', function () {
	expect(fv_nbar_decimal_add('18446744073709551615', '99'))->toBe('18446744073709551714');
	expect(fv_nbar_decimal_add('000', '0'))->toBe('0');
	expect(fv_nbar_decimal_compare('099', '100'))->toBeLessThan(0);
	expect(fv_nbar_decimal_compare('000123', '123'))->toBe(0);
});

it('clips requested dates to retention without changing a valid selection', function () {
	$now = 1800000000;
	expect(fv_nbar_bound_dates($now - 7200, $now - 60, $now, 7))->toBe([$now - 7200, $now - 60, false]);
	expect(fv_nbar_bound_dates($now - 9 * 86400, $now + 60, $now, 7))->toBe([$now - 7 * 86400, $now, true]);
	expect(fv_nbar_bound_dates($now - 9 * 86400, $now - 8 * 86400, $now, 7))->toBe([$now - 1800, $now, true]);
});

it('uses local calendar days across daylight saving changes', function () {
	$old = date_default_timezone_get();

	try {
		date_default_timezone_set('Australia/Adelaide');
		[$from, $to] = fv_nbar_daily_bounds(strtotime('2026-10-04 12:00'));
		expect(date('Y-m-d H:i', $from))->toBe('2026-10-04 00:00');
		expect(date('Y-m-d H:i', $to))->toBe('2026-10-05 00:00');
		expect($to - $from)->toBe(23 * 3600);
	} finally {
		date_default_timezone_set($old);
	}
});

it('validates internal IPv4 and IPv6 prefixes and rejects invalid masks', function () {
	expect(fv_nbar_cidrs("192.0.2.0/24\n2001:db8::/64"))->toBe(['192.0.2.0/24', '2001:db8::/64']);
	expect(fv_nbar_cidrs('192.0.2.0/33'))->toBeFalse();
	expect(fv_nbar_cidrs('2001:db8::/129'))->toBeFalse();
	expect(fv_nbar_cidrs('example.com/24'))->toBeFalse();
	expect(fv_nbar_cidrs(''))->toBe([]);
});

it('saves two or three combined captures without depending on a success message', function () {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_REQUEST                  = ['prefs_apply' => '1', 'combine_apply' => '1', 'local_prefixes' => '192.0.2.0/24', 'site_listeners' => ['1', '2']];
	$devices                   = [['id' => 1], ['id' => 2], ['id' => 3]];
	$saved                     = fv_nbar_preferences_init($devices);
	expect($GLOBALS['fv_nbar_preferences_saved'])->toBeTrue();
	expect($saved['listeners'])->toBe([1, 2]);
	expect($GLOBALS['fv_nbar_preferences_message'])->toBe('');
	$_REQUEST['site_listeners'] = ['1', '2', '3'];
	expect(fv_nbar_preferences_init($devices)['listeners'])->toBe([1, 2, 3]);
	$_SERVER['REQUEST_METHOD'] = 'GET';
});

it('rejects a single combined capture but permits saving networks with none selected', function () {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_REQUEST                  = ['prefs_apply' => '1', 'combine_apply' => '1', 'local_prefixes' => '2001:db8::/64', 'site_listeners' => ['1']];
	$devices                   = [['id' => 1], ['id' => 2]];
	fv_nbar_preferences_init($devices);
	expect($GLOBALS['fv_nbar_preferences_saved'])->toBeFalse();
	$_REQUEST['site_listeners'] = [];
	$saved                      = fv_nbar_preferences_init($devices);
	expect($GLOBALS['fv_nbar_preferences_saved'])->toBeTrue();
	expect($saved['listeners'])->toBe([]);
	expect($saved['prefixes'])->toBe(['2001:db8::/64']);
	$_SERVER['REQUEST_METHOD'] = 'GET';
});

it('escapes quotes and markup in attributes on Cacti 1.2', function () {
	expect(plugin_flowview_escape_attr('"<host>&'))->toBe('&quot;&lt;host&gt;&amp;');
});

it('reports a grouped fallback the server could not read', function () {
	foreach (range(1, 3) as $unused) {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	}

	for ($segment = 0; $segment < 4; $segment++) {
		$rows = [];

		for ($i = 0; $i < 257; $i++) {
			$rows[] = ['app_id' => '7', 'src_hex' => 'C000020A', 'dst_hex' => strtoupper(bin2hex(inet_pton('198.18.0.' . ($segment + 1)))), 'sport' => $i, 'dport' => 443, 'protocol' => 6, 'bytes' => '100', 'packets' => '1', 'records' => '1', 'first_seen' => 1800000000, 'last_seen' => 1800000000];
		}
		plugin_test_queue_db_result('db_fetch_assoc_prepared', $rows);
	}
	plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
	plugin_test_queue_db_result('db_fetch_cell', '11.8.9-MariaDB');
	expect(fn () => fv_nbar_connections_direct([1], 1799971200, 1799985600, '1=1', [], 1))->toThrow(RuntimeException::class, 'Cannot read connection page');
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain('ROLLBACK');
});

it('reports the grouped fallback as unavailable where the server can not bound it, rather than run it unbounded', function () {
	foreach (range(1, 3) as $unused) {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	}

	for ($segment = 0; $segment < 4; $segment++) {
		$rows = [];

		for ($i = 0; $i < 257; $i++) {
			$rows[] = ['app_id' => '7', 'src_hex' => 'C000020A', 'dst_hex' => strtoupper(bin2hex(inet_pton('198.18.0.' . ($segment + 1)))), 'sport' => $i, 'dport' => 443, 'protocol' => 6, 'bytes' => '100', 'packets' => '1', 'records' => '1', 'first_seen' => 1800000000, 'last_seen' => 1800000000];
		}
		plugin_test_queue_db_result('db_fetch_assoc_prepared', $rows);
	}
	plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	expect(fn () => fv_nbar_connections_direct([1], 1799971200, 1799985600, '1=1', [], 1))->toThrow(RuntimeException::class, 'Cannot bound the connection page query');
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain('ROLLBACK');
	expect(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_fetch_assoc_prepared' && str_contains($c['sql'], 'UNION ALL')))->toBe([]);
});

it('uses a single grouped fallback before probing a sparse history across every segment', function () {
	foreach (range(1, 3) as $unused) {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	}

	for ($segment = 0; $segment < 4; $segment++) {
		$rows = [];

		for ($i = 0; $i < 257; $i++) {
			$rows[] = ['app_id' => '7', 'src_hex' => 'C000020A', 'dst_hex' => strtoupper(bin2hex(inet_pton('198.18.0.' . ($segment + 1)))), 'sport' => $i, 'dport' => 443, 'protocol' => 6, 'bytes' => '100', 'packets' => '1', 'records' => '1', 'first_seen' => 1800000000, 'last_seen' => 1800000000];
		}
		plugin_test_queue_db_result('db_fetch_assoc_prepared', $rows);
	}
	plugin_test_queue_db_result('db_fetch_assoc_prepared', []);
	plugin_test_queue_db_result('db_fetch_cell', '11.8.9-MariaDB');
	expect(fv_nbar_connections_direct([1], 1799971200, 1799985600, '1=1', [], 1))->toBe([]);
	$calls = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_fetch_assoc_prepared'));
	expect($calls)->toHaveCount(8);
	expect(end($calls)['sql'])->toStartWith('SET STATEMENT max_statement_time=30 FOR SELECT')->toContain('UNION ALL');
});
