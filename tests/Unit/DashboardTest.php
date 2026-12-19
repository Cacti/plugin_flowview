<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The FlowView Dashboard (includes/dashboard.php): its cards, the guards that
 * keep a missing table or column from breaking them, the layout and refresh
 * preferences, its CSRF checked endpoints and the Dashboard section tab.
 */

if (!function_exists('api_user_realm_auth')) {
	function api_user_realm_auth($file = '') {
		return !empty($GLOBALS['__test_realm_admin']);
	}
}

if (!function_exists('get_md5_include_css')) {
	function get_md5_include_css($path) {
		return '<link href="' . $path . '">';
	}
}

if (!function_exists('set_page_refresh')) {
	function set_page_refresh($refresh) {
		$GLOBALS['__test_page_refresh'] = $refresh;
	}
}

if (!function_exists('get_selected_theme')) {
	function get_selected_theme() {
		return $GLOBALS['__test_theme'] ?? 'modern';
	}
}

// Cacti's log file and timezone switches, as lib/functions.php has them from 1.2.19
if (!function_exists('cacti_log_file')) {
	function cacti_log_file() {
		return read_config_option('path_cactilog');
	}
}

if (!function_exists('cacti_system_zone_set')) {
	function cacti_system_zone_set() {
		$GLOBALS['__test_zone_calls'][] = 'system';

		if (isset($GLOBALS['__test_system_tz'])) {
			date_default_timezone_set($GLOBALS['__test_system_tz']);
		}
	}
}

if (!function_exists('cacti_browser_zone_set')) {
	function cacti_browser_zone_set() {
		$GLOBALS['__test_zone_calls'][] = 'browser';

		if (isset($GLOBALS['__test_browser_tz'])) {
			date_default_timezone_set($GLOBALS['__test_browser_tz']);
		}
	}
}

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/setup.php';
	require_once dirname(__DIR__, 2) . '/includes/dashboard.php';
	require_once dirname(__DIR__, 2) . '/flowview_sections.php';
});

beforeEach(function () {
	plugin_test_reset();
	flowview_dashboard_reset();

	$GLOBALS['__test_realm_admin'] = false;
	$_SERVER['REQUEST_METHOD']     = 'POST';

	unset($GLOBALS['__test_page_refresh'], $GLOBALS['page_refresh_interval'], $GLOBALS['flowviewdb_hostname'], $GLOBALS['database_hostname']);
});

/* a row of information_schema.TABLES as flowview_dashboard_tables() reads it */
function fv_dash_table(string $name, int $rows = 0, int $data = 0, int $index = 0, int $free = 0, string $engine = 'InnoDB'): array {
	return ['name' => $name, 'engine' => $engine, 'rows' => $rows, 'data_length' => $data, 'index_length' => $index, 'data_free' => $free];
}

/* the tables the Dashboard sees, as if read from information_schema */
function fv_dash_tables(array $names): void {
	$tables = [];

	foreach ($names as $name => $row) {
		$tables[is_int($name) ? $row : $name] = is_array($row) ? $row : fv_dash_table($row);
	}

	$GLOBALS['flowview_dashboard_cache']['tables'] = $tables;
	$GLOBALS['flowview_dashboard_cache']['names']  = array_fill_keys(array_keys($tables), true);
}

/* a stream row as flowview_dashboard_streams() returns it */
function fv_dash_stream(array $values = []): array {
	return $values + [
		'device_id' => 1, 'ex_addr' => '192.0.2.1', 'name' => 'router', 'version' => 'v9', 'last_updated' => time() - 30,
		'packets' => 100, 'octets' => 150000, 'records' => 1000, 'decode_errors' => 0, 'unknown_templates' => 2,
		'last_packet' => time() - 10, 'pps' => 10.0, 'rps' => 100.0, 'has_stats' => true,
	];
}

describe('reading what the cards show', function () {
	it('checks which tables exist from their names alone, and copes with information_schema failing', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'plugin_flowview_devices']]);

		expect(flowview_dashboard_has_table('plugin_flowview_devices'))->toBeTrue()
			->and(flowview_dashboard_has_table('plugin_flowview_queries'))->toBeFalse()
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'information_schema.TABLES'))->toHaveCount(1);

		$call = plugin_test_db_calls('db_fetch_assoc_prepared', 'information_schema.TABLES')[0];

		// the sizes would have every table opened
		expect($call['sql'])->toContain('TABLE_SCHEMA = DATABASE()')->not->toContain('DATA_LENGTH')
			->and($call['params'])->toBe(['plugin\_flowview\_%', 'parallel\_database\_query%']);

		flowview_dashboard_reset();
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		expect(flowview_dashboard_has_table('plugin_flowview_devices'))->toBeFalse();
	});

	it('takes what is slow from what the poller kept, and works it out when that is old or a card is refreshed', function () {
		$kept = fn (int $age) => ['data' => json_encode(['plugin_flowview_devices' => fv_dash_table('plugin_flowview_devices', 3), 'plugin_flowview_dropped' => fv_dash_table('plugin_flowview_dropped', 9)]), 'last_update' => time() - $age];

		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'plugin_flowview_devices'], ['name' => 'plugin_flowview_raw_202634300']]);
		plugin_test_queue_db_result('db_fetch_row_prepared', $kept(60));

		// a table dropped since is left out, one created since has no sizes yet
		expect(flowview_dashboard_tables())->toBe([
			'plugin_flowview_devices'       => fv_dash_table('plugin_flowview_devices', 3),
			'plugin_flowview_raw_202634300' => ['name' => 'plugin_flowview_raw_202634300', 'engine' => '', 'rows' => 0, 'data_length' => 0, 'index_length' => 0, 'data_free' => 0],
		])->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'DATA_LENGTH'))->toBeEmpty()
			->and(flowview_dashboard_server_timing())->toContain('names;dur=')->toContain('tables_cached;dur=')->not->toContain('tables_live');

		// kept too long ago, so read and kept again
		plugin_test_reset();
		flowview_dashboard_reset();
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'plugin_flowview_devices']]);
		plugin_test_queue_db_result('db_fetch_row_prepared', $kept(FLOWVIEW_DASHBOARD_CACHE_AGE + 1));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [fv_dash_table('plugin_flowview_devices', 7)]);

		expect(flowview_dashboard_tables())->toBe(['plugin_flowview_devices' => fv_dash_table('plugin_flowview_devices', 7)])
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'DATA_LENGTH'))->toHaveCount(1)
			->and($replace = plugin_test_db_calls('db_execute_prepared', 'REPLACE INTO plugin_flowview_dashboard_cache'))->toHaveCount(1)
			->and($replace[0]['params'][0])->toBe('tables')
			->and(json_decode($replace[0]['params'][1], true))->toBe(['plugin_flowview_devices' => fv_dash_table('plugin_flowview_devices', 7)]);

		// a card refreshed by hand does not look at what was kept
		plugin_test_reset();
		flowview_dashboard_reset();
		$GLOBALS['flowview_dashboard_refresh'] = true;
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'plugin_flowview_devices']]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [fv_dash_table('plugin_flowview_devices', 8)]);

		expect(flowview_dashboard_tables()['plugin_flowview_devices']['rows'])->toBe(8)
			->and(plugin_test_db_calls('db_fetch_row_prepared', 'plugin_flowview_dashboard_cache'))->toBeEmpty();

		// the sizes can not be read, and nothing is kept
		plugin_test_reset();
		flowview_dashboard_reset();
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'plugin_flowview_devices']]);
		plugin_test_queue_db_result('db_fetch_row_prepared', []);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		expect(flowview_dashboard_tables())->toBeNull()
			->and(plugin_test_db_calls('db_execute_prepared', 'REPLACE INTO'))->toBeEmpty();
	});

	it('works out again what was kept when it no longer answers, such as for other Filters', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', ['data' => json_encode(['ids' => [1], 'counts' => 'old']), 'last_update' => time()]);

		expect(flowview_dashboard_cached('materialization', fn () => ['ids' => [1, 2], 'counts' => 'new'], fn ($kept) => $kept['ids'] === [1, 2]))->toBe(['ids' => [1, 2], 'counts' => 'new']);

		plugin_test_queue_db_result('db_fetch_row_prepared', ['data' => json_encode(['ids' => [1, 2], 'counts' => 'kept']), 'last_update' => time()]);

		expect(flowview_dashboard_cached('materialization', fn () => ['ids' => [1, 2], 'counts' => 'new'], fn ($kept) => $kept['ids'] === [1, 2]))->toBe(['ids' => [1, 2], 'counts' => 'kept']);

		// what can not be decoded is worked out again
		plugin_test_queue_db_result('db_fetch_row_prepared', ['data' => '{', 'last_update' => time()]);

		expect(flowview_dashboard_cached('log', fn () => ['events' => []]))->toBe(['events' => []]);

		// what can not be encoded is not kept
		plugin_test_reset();

		expect(flowview_dashboard_cache_set('log', NAN, time()))->toBeFalse()
			->and(plugin_test_db_calls('db_execute_prepared', 'REPLACE INTO'))->toBeEmpty();

		// a log line that is not UTF-8 is still kept, so the log is not read again on every view
		expect(flowview_dashboard_cache_set('log', ['events' => [['message' => "bad \xC3\x28 byte"]]], time()))->toBeTrue()
			->and(json_decode(plugin_test_db_calls('db_execute_prepared', 'REPLACE INTO')[0]['params'][1], true))->toBe(['events' => [['message' => "bad \u{FFFD}( byte"]]]);
	});

	it('keeps the events of each log under its own host and path, as a remote poller has a log of its own', function () {
		$key = function (string $path): string {
			plugin_test_reset();
			flowview_dashboard_reset();

			$GLOBALS['__test_config']['path_cactilog'] = $path;
			$GLOBALS['flowview_dashboard_refresh']     = true;

			flowview_dashboard_log_cached();

			return (string) (plugin_test_db_calls('db_execute_prepared', 'REPLACE INTO plugin_flowview_dashboard_cache')[0]['params'][0] ?? '');
		};

		$log   = tempnam(sys_get_temp_dir(), 'fvlog');
		$other = tempnam(sys_get_temp_dir(), 'fvlog');
		$own   = $key($log);

		expect($own)->toBe('log_' . substr(md5(php_uname('n') . '|' . $log), 0, 12))
			->and($key($other))->toStartWith('log_')->not->toBe($own)
			->and($key($log))->toBe($own);

		unlink($log);
		unlink($other);
		unset($GLOBALS['__test_config']['path_cactilog']);
	});

	it('keeps the Dashboard data in the poller after the maintenance, and never lets it stop the poller', function () {
		$source  = (string) file_get_contents(dirname(__DIR__, 2) . '/flowview_process.php');
		$refresh = strpos($source, "try {\n\tflowview_dashboard_cache_refresh();\n} catch (Throwable \$e) {");

		expect($refresh)->not->toBeFalse()
			->and($refresh)->toBeGreaterThan((int) strpos($source, 'if ($maint) {'))
			->and(substr_count($source, 'flowview_dashboard_cache_refresh();'))->toBe(1);
	});

	it('works out again for the poller what the Dashboard keeps', function () {
		flowview_dashboard_cache_refresh();

		expect(plugin_test_db_calls('db_fetch_row_prepared', 'plugin_flowview_dashboard_cache'))->toBeEmpty()
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'DATA_LENGTH'))->toHaveCount(1)
			->and($GLOBALS)->not->toHaveKey('flowview_dashboard_refresh');
	});

	it('reads the Listeners only when their table exists', function () {
		fv_dash_tables([]);

		expect(flowview_dashboard_listeners())->toBeNull();

		flowview_dashboard_reset();
		fv_dash_tables(['plugin_flowview_devices']);
		plugin_test_queue_db_result('db_fetch_assoc', [['id' => 1, 'name' => 'Edge', 'enabled' => 'on', 'protocol' => 'udp', 'port' => 2055]]);

		expect(flowview_dashboard_listeners())->toHaveCount(1);

		flowview_dashboard_reset();
		fv_dash_tables(['plugin_flowview_devices']);
		plugin_test_queue_db_result('db_fetch_assoc', false);

		expect(flowview_dashboard_listeners())->toBeNull();
	});

	it('reads the counters of the Streams only once the upgrade has added them', function () {
		fv_dash_tables(['plugin_flowview_device_streams']);
		plugin_test_queue_db_result('db_fetch_assoc', [['device_id' => 1, 'ex_addr' => '192.0.2.1', 'name' => 'r', 'version' => 'v9', 'last_updated' => 5]]);

		$streams = flowview_dashboard_streams();

		expect($streams[0]['has_stats'])->toBeFalse()
			->and($streams[0]['pps'])->toBeNull()
			->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_device_streams')[0]['sql'])->not->toContain('pps');

		flowview_dashboard_reset();
		fv_dash_tables(['plugin_flowview_device_streams']);
		$GLOBALS['__test_columns']['plugin_flowview_device_streams']['rps'] = true;
		plugin_test_queue_db_result('db_fetch_assoc', [fv_dash_stream()]);

		expect(flowview_dashboard_streams()[0]['has_stats'])->toBeTrue()
			->and(end($GLOBALS['__test_db_calls'])['sql'])->toContain('decode_errors, unknown_templates');

		flowview_dashboard_reset();
		fv_dash_tables(['plugin_flowview_device_streams']);
		plugin_test_queue_db_result('db_fetch_assoc', false);

		expect(flowview_dashboard_streams())->toBeNull();

		flowview_dashboard_reset();
		fv_dash_tables([]);

		expect(flowview_dashboard_streams())->toBeNull();
	});

	it('lists the FlowView processes that are running', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['taskname' => 'child_1'], ['taskname' => 'master']]);

		expect(flowview_dashboard_collectors())->toBe(['child_1', 'master'])
			->and(end($GLOBALS['__test_db_calls'])['params'])->toBe(['flowview']);

		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		expect(flowview_dashboard_collectors())->toBe([]);
	});
});

describe('the severity rules', function () {
	it('rates a Listener by its data, its collector and its decode errors', function () {
		$now = time();
		$row = ['enabled' => true, 'last_data' => $now - 60, 'running' => true, 'errors' => 0, 'records' => 1000];

		expect(flowview_dashboard_listener_severity($row, $now))->toBe('up')
			->and(flowview_dashboard_listener_severity(['enabled' => false] + $row, $now))->toBe('none')
			->and(flowview_dashboard_listener_severity(['last_data' => 0] + $row, $now))->toBe('down')
			->and(flowview_dashboard_listener_severity(['last_data' => $now - 901] + $row, $now))->toBe('down')
			->and(flowview_dashboard_listener_severity(['last_data' => $now - 900] + $row, $now))->toBe('up')
			->and(flowview_dashboard_listener_severity(['running' => false] + $row, $now))->toBe('warn')
			->and(flowview_dashboard_listener_severity(['errors' => 11] + $row, $now))->toBe('warn')
			->and(flowview_dashboard_listener_severity(['errors' => 10] + $row, $now))->toBe('up');
	});

	it('warns on decode errors above 1% of the records', function () {
		expect(flowview_dashboard_error_severity(0, 0))->toBe('up')
			->and(flowview_dashboard_error_severity(1, 0))->toBe('warn')
			->and(flowview_dashboard_error_severity(1, 100))->toBe('up')
			->and(flowview_dashboard_error_severity(2, 100))->toBe('warn');
	});

	it('takes the worst severity', function () {
		expect(flowview_dashboard_worst(['up', 'down', 'warn']))->toBe('down')
			->and(flowview_dashboard_worst(['up', 'warn']))->toBe('warn')
			->and(flowview_dashboard_worst(['none', 'up']))->toBe('up')
			->and(flowview_dashboard_worst([]))->toBe('none');
	});

	it('rates a disk by how full it is', function () {
		expect(flowview_dashboard_disk_severity(80.0))->toBe('up')
			->and(flowview_dashboard_disk_severity(80.1))->toBe('warn')
			->and(flowview_dashboard_disk_severity(90.0))->toBe('warn')
			->and(flowview_dashboard_disk_severity(90.1))->toBe('down');
	});

	it('gives a stale exporter no rate, and works out its bytes from the packet size', function () {
		$now = time();

		expect(flowview_dashboard_stream_rates(fv_dash_stream(), $now))->toBe(['pps' => 10.0, 'rps' => 100.0, 'bps' => 15000.0])
			->and(flowview_dashboard_stream_rates(fv_dash_stream(['packets' => 0]), $now)['bps'])->toBe(0.0)
			->and(flowview_dashboard_stream_rates(fv_dash_stream(['last_packet' => 0, 'last_updated' => $now - 1000]), $now))->toBe(['pps' => 0.0, 'rps' => 0.0, 'bps' => 0.0])
			->and(flowview_dashboard_is_fresh(['last_packet' => null, 'last_updated' => 0], $now))->toBeFalse();
	});

	it('adds up the exporters of each Listener', function () {
		$now       = time();
		$listeners = [
			['id' => 1, 'name' => 'Edge', 'enabled' => 'on', 'protocol' => 'udp', 'port' => 2055],
			['id' => 2, 'name' => 'Lab', 'enabled' => '', 'protocol' => 'tcp', 'port' => 4739],
		];
		$streams = [fv_dash_stream(), fv_dash_stream(['ex_addr' => '192.0.2.2', 'decode_errors' => 3]), fv_dash_stream(['device_id' => 3])];

		$rows = flowview_dashboard_listener_rows($listeners, $streams, ['child_1'], $now);

		expect($rows[0])->toMatchArray(['protocol' => 'UDP', 'running' => true, 'exporters' => 2, 'pps' => 20.0, 'rps' => 200.0, 'records' => 2000, 'errors' => 3, 'unknown' => 4, 'has_stats' => true, 'severity' => 'up'])
			->and($rows[1])->toMatchArray(['enabled' => false, 'running' => false, 'exporters' => 0, 'severity' => 'none']);
	});
});

describe('formatting and widgets', function () {
	it('formats sizes, rates and ages', function () {
		$now = time();

		expect(flowview_dashboard_bytes(512))->toBe('512 B')
			->and(flowview_dashboard_bytes(1536))->toBe('1.5 KB')
			->and(flowview_dashboard_bytes(3 * 1024 ** 3))->toBe('3.0 GB')
			->and(flowview_dashboard_rate(2.5))->toBe('2.50')
			->and(flowview_dashboard_rate(1234.4))->toBe('1,234')
			->and(flowview_dashboard_age(0, $now))->toBe('Never')
			->and(flowview_dashboard_age($now - 5, $now))->toBe('5 sec ago')
			->and(flowview_dashboard_age($now - 120, $now))->toBe('2 min ago')
			->and(flowview_dashboard_age($now - 7200, $now))->toBe('2 hours ago')
			->and(flowview_dashboard_age($now - 3 * 86400, $now))->toBe('3 days ago');
	});

	it('renders the card widgets with known severities only', function () {
		expect(flowview_dashboard_pill('<b>', 'bogus'))->toBe('<span class="ccPill ccPill--none">&lt;b&gt;</span>')
			->and(flowview_dashboard_bar(150, 'full', 'down'))->toContain('width:100.00%')->toContain('ccBarFill--down')
			->and(flowview_dashboard_cols([], 'none'))->toContain('ccCols--empty')
			->and(flowview_dashboard_cols([0, 0], 'zero'))->toContain('ccCols--empty')
			->and(flowview_dashboard_cols([1, 2], 'two'))->toContain('height="27.00"')->toContain('aria-label="two"')
			->and(flowview_dashboard_dist([['label' => 'a', 'value' => 2.0, 'display' => '2'], ['label' => 'b', 'value' => 1.0, 'display' => '1']]))->toContain('width:50.00%')
			->and(flowview_dashboard_table(['x'], [], 'Nothing'))->toBe('<div class="ccEmpty">Nothing</div>')
			->and(flowview_dashboard_table(['x', '>y'], [['1', '2'], ['3', '4']], ''))->toContain('<th class="right">y</th>')->toContain('<tr class="odd">');
	});

	it('links to the management pages only for those who may manage FlowView', function () {
		expect(flowview_dashboard_admin_link('Edge', 'flowview_devices.php?action=edit&id=1'))->toBe('Edge');

		$GLOBALS['__test_realm_admin'] = true;

		expect(flowview_dashboard_admin_link('Edge', 'flowview_devices.php?action=edit&id=1'))->toContain('href="flowview_devices.php?action=edit&amp;id=1"');
	});

	it('makes a tile with an href a link to its list, with every filter of the list set', function () {
		expect(flowview_dashboard_tile_href('flowview_filters.php', ['status' => 1]))->toBeNull();

		$GLOBALS['__test_realm_admin'] = true;

		$href = flowview_dashboard_tile_href('flowview_filters.php', ['status' => 1]);

		expect($href)->toBe('/cacti/plugins/flowview/flowview_filters.php?status=1&filter=&rows=-1&page=1')
			->and(flowview_dashboard_tiles([['value' => 3, 'label' => 'Enabled', 'severity' => 'up', 'href' => $href, 'title' => 'List "these"']]))
			->toBe('<div class="ccTiles"><a class="ccTile ccTile--up flowviewDashTileLink" href="/cacti/plugins/flowview/flowview_filters.php?status=1&amp;filter=&amp;rows=-1&amp;page=1" title="List &quot;these&quot;"><span class="ccTileValue">3</span><span class="ccTileLabel">Enabled</span></a></div>')
			->and(flowview_dashboard_tiles([['value' => 1, 'label' => 'Rate', 'href' => null]]))
			->toBe('<div class="ccTiles"><div class="ccTile ccTile--none"><span class="ccTileValue">1</span><span class="ccTileLabel">Rate</span></div></div>');

		$GLOBALS['flowview_dashboard_embed'] = true;

		expect(flowview_dashboard_tile_href('flowview_devices.php'))->toBeNull();

		unset($GLOBALS['flowview_dashboard_embed']);
	});
});

describe('the cards', function () {
	it('says what is not available yet rather than failing', function () {
		fv_dash_tables([]);

		foreach (['listeners', 'streams', 'partitions', 'tables', 'filters', 'templates', 'options'] as $card) {
			$GLOBALS['flowview_dashboard_cache']['tables'] = $card == 'partitions' || $card == 'tables' ? null : [];

			expect(call_user_func('flowview_dashboard_card_' . $card, false))->toMatchArray(['state' => 'none'])
				->and(call_user_func('flowview_dashboard_card_' . $card, false)['body'])->toContain('is not available yet');
		}

		flowview_dashboard_reset();
		$GLOBALS['flowview_dashboard_cache']['tables'] = null;

		expect(flowview_dashboard_card_rates(false)['body'])->toContain('Rate information is not available yet');
	});

	it('shows each Listener with its collector and exporters', function () {
		fv_dash_tables(['plugin_flowview_devices', 'plugin_flowview_device_streams']);
		$GLOBALS['__test_columns']['plugin_flowview_device_streams']['rps'] = true;
		$GLOBALS['__test_realm_admin'] = true;

		plugin_test_queue_db_result('db_fetch_assoc', [['id' => 1, 'name' => 'Edge', 'enabled' => 'on', 'protocol' => 'udp', 'port' => 2055], ['id' => 2, 'name' => 'Quiet', 'enabled' => 'on', 'protocol' => 'udp', 'port' => 2056]]);
		plugin_test_queue_db_result('db_fetch_assoc', [fv_dash_stream()]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['taskname' => 'child_1']]);

		$card = flowview_dashboard_card_listeners(false);

		expect($card['state'])->toBe('down')
			->and($card['body'])->toContain('flowview_devices.php?action=edit&amp;id=1')
			->toContain('Receiving')->toContain('No Data')->toContain('Stopped')->toContain('UDP/2055')->toContain('2 / 2')
			->toContain('href="/cacti/plugins/flowview/flowview_devices.php?filter=&amp;rows=-1&amp;page=1"');

		expect(flowview_dashboard_listeners_html([], time()))->toContain('No Listeners are defined yet.');

		$row = flowview_dashboard_listener_rows([['id' => 1, 'name' => 'Old', 'enabled' => 'on', 'protocol' => 'udp', 'port' => 1]], [fv_dash_stream(['has_stats' => false])], ['child_1'], time());

		expect(flowview_dashboard_listeners_html($row, time()))->toContain('<td class="right">-</td>');
	});

	it('shows each exporter with its rates, and warns of stale ones', function () {
		fv_dash_tables(['plugin_flowview_devices', 'plugin_flowview_device_streams']);
		$GLOBALS['__test_realm_admin'] = true;
		$GLOBALS['flowview_dashboard_cache']['listeners'] = [['id' => 1, 'name' => 'Edge']];
		$GLOBALS['flowview_dashboard_cache']['streams']   = [
			fv_dash_stream(),
			fv_dash_stream(['device_id' => 9, 'name' => '', 'ex_addr' => '192.0.2.9', 'last_packet' => 0, 'last_updated' => time() - 3600]),
			fv_dash_stream(['ex_addr' => '192.0.2.3', 'has_stats' => false]),
			fv_dash_stream(['name' => 'old', 'ex_addr' => '192.0.2.4', 'last_packet' => 0, 'last_updated' => time() - 3600]),
			fv_dash_stream(['device_id' => 8, 'ex_addr' => '192.0.2.8']),
		];

		$card = flowview_dashboard_card_streams(true);

		// an exporter of a deleted listener is Orphaned however recently it was heard from
		expect(substr_count($card['body'], '>Orphaned<'))->toBe(2)
			->and($card['body'])->toContain('Deleted (#8)');

		// one line per exporter, its address in brackets, a stale one linked to its Listener to remove it
		expect($card['state'])->toBe('warn')
			->and($card['body'])->toContain('<td class="left">router [192.0.2.1]</td>')->toContain('<td class="left">192.0.2.9</td>')->not->toContain('<br>')
			->toContain('Deleted (#9)')->toContain('Orphaned')->toContain('flowview_devices.php?action=edit&amp;id=1">Edge</a>')
			->toContain('href="flowview_devices.php?action=edit&amp;id=1&amp;stream=192.0.2.4"')->toContain('Stale')->toContain('14.6 KB/s');

		$GLOBALS['__test_realm_admin'] = false;

		expect(flowview_dashboard_card_streams(true)['body'])->not->toContain('href=')->toContain('Stale');

		$GLOBALS['flowview_dashboard_cache']['streams'] = [];

		expect(flowview_dashboard_card_streams(false))->toBe(['state' => 'none', 'body' => '<div class="ccEmpty">No Exporters have sent flows yet.</div>']);
	});

	it('adds up the rates of every exporter, and charts the flows stored per hour or day', function () {
		$now = time();

		fv_dash_tables([flowview_dashboard_partition_name($now, true) => fv_dash_table(flowview_dashboard_partition_name($now, true), 500)]);
		$GLOBALS['flowview_dashboard_cache']['streams'] = [fv_dash_stream(), fv_dash_stream(['last_packet' => 0, 'last_updated' => 0])];

		$card = flowview_dashboard_card_rates(false);

		expect($card['body'])->toContain('100')->toContain('Flows/s')->toContain('Active Exporters')->toContain('per hour, last 24 hours')->toContain('<rect');

		expect(flowview_dashboard_partition_series([], true, $now))->toHaveCount(24)
			->and(flowview_dashboard_partition_series([], false, $now))->toHaveCount(7);

		$GLOBALS['__test_config']['flowview_partition']   = '0';
		$GLOBALS['flowview_dashboard_cache']['streams'] = [fv_dash_stream(['has_stats' => false])];

		expect(flowview_dashboard_card_rates(false)['body'])->toContain('not available until the FlowView upgrade')->toContain('per day, last 7 days');
	});

	it('names the partitions as the collector does', function () {
		$time = mktime(13, 0, 0, 2, 3, 2026);

		expect(flowview_dashboard_partition_name($time, true))->toBe('plugin_flowview_raw_202603313')
			->and(flowview_dashboard_partition_name($time, false))->toBe('plugin_flowview_raw_2026033');
	});

	it('shows the raw partitions, and warns when they outlive the retention', function () {
		fv_dash_tables([]);

		expect(flowview_dashboard_card_partitions(false)['body'])->toContain('no raw flow partitions');

		$recent = flowview_dashboard_partition_name(time(), true);

		fv_dash_tables([
			'plugin_flowview_raw_202000101' => fv_dash_table('plugin_flowview_raw_202000101', 10, 1000, 0),
			$recent                         => fv_dash_table($recent, 20, 4096, 1024),
			'plugin_flowview_queries'       => fv_dash_table('plugin_flowview_queries'),
		]);

		$card = flowview_dashboard_card_partitions(true);

		expect($card['state'])->toBe('warn')
			->and($card['body'])->toContain('plugin_flowview_raw_202000101 (2020-01-02 01:00)')->toContain('30 Days')->toContain('Hourly')->toContain('5.0 KB')
			->and(strpos($card['body'], $recent . '</td>'))->toBeLessThan(strpos($card['body'], 'plugin_flowview_raw_202000101</td>'));

		fv_dash_tables([$recent => fv_dash_table($recent)]);
		$GLOBALS['__test_config']['flowview_retention'] = '7';
		$GLOBALS['__test_config']['flowview_partition'] = '0';

		expect(flowview_dashboard_card_partitions(false))->toMatchArray(['state' => 'up'])
			->and(flowview_dashboard_card_partitions(false)['body'])->toContain('7 Days')->toContain('Daily');
	});

	it('groups the table sizes', function () {
		expect(flowview_dashboard_table_group('plugin_flowview_raw_2026001'))->toBe('raw')
			->and(flowview_dashboard_table_group('parallel_database_query_shard_cache'))->toBe('cache')
			->and(flowview_dashboard_table_group('plugin_flowview_nbar_hours'))->toBe('cache')
			->and(flowview_dashboard_table_group('plugin_flowview_dnscache'))->toBe('cache')
			->and(flowview_dashboard_table_group('plugin_flowview_irr_route'))->toBe('registry')
			->and(flowview_dashboard_table_group('plugin_flowview_arin_information'))->toBe('registry')
			->and(flowview_dashboard_table_group('plugin_flowview_ports'))->toBe('registry')
			->and(flowview_dashboard_table_group('plugin_flowview_raw_abc'))->toBe('other')
			->and(flowview_dashboard_table_group('plugin_flowview_queries'))->toBe('other');

		$tables = [
			'plugin_flowview_raw_2026001' => fv_dash_table('plugin_flowview_raw_2026001', 5, 2048, 2048),
			'plugin_flowview_irr_route'   => fv_dash_table('plugin_flowview_irr_route', 1, 1024),
		];

		expect(flowview_dashboard_table_groups($tables))->toBe([
			'raw'      => ['size' => 4096.0, 'count' => 1],
			'cache'    => ['size' => 0.0, 'count' => 0],
			'registry' => ['size' => 1024.0, 'count' => 1],
			'other'    => ['size' => 0.0, 'count' => 0],
		]);

		fv_dash_tables($tables);

		$body = flowview_dashboard_card_tables(true)['body'];

		expect($body)->toContain('Raw Partitions (1)')->toContain('4.0 KB')
			->and(strpos($body, 'plugin_flowview_raw_2026001</td>'))->toBeLessThan(strpos($body, 'plugin_flowview_irr_route</td>'));
	});
});

describe('the free space of the database', function () {
	it('tells a local database server from a remote one', function () {
		expect(flowview_dashboard_host_is_local(''))->toBeTrue()
			->and(flowview_dashboard_host_is_local('LocalHost'))->toBeTrue()
			->and(flowview_dashboard_host_is_local('127.0.0.1'))->toBeTrue()
			->and(flowview_dashboard_host_is_local('::1'))->toBeTrue()
			->and(flowview_dashboard_host_is_local('/var/lib/mysql/mysql.sock'))->toBeTrue()
			->and(flowview_dashboard_host_is_local('localhost:/run/mysqld.sock'))->toBeTrue()
			->and(flowview_dashboard_host_is_local('db.example.net'))->toBeFalse()
			->and(flowview_dashboard_host_is_local('db.example.net', 'web1', 'WEB1'))->toBeTrue()
			->and(flowview_dashboard_host_is_local('db.example.net', 'db1', 'web1'))->toBeFalse();
	});

	it('prefers the DISKS table, then the local file system', function () {
		expect(flowview_dashboard_disk_strategy(true, true))->toBe('disks')
			->and(flowview_dashboard_disk_strategy(true, false))->toBe('disks')
			->and(flowview_dashboard_disk_strategy(false, true))->toBe('local')
			->and(flowview_dashboard_disk_strategy(false, false))->toBe('none');
	});

	it('picks the disk the data directory is on', function () {
		$disks = [
			['Disk' => '/dev/sda1', 'Path' => '/', 'Total' => 100, 'Used' => 50, 'Available' => 50],
			['Disk' => '/dev/sdb1', 'Path' => '/var/lib/mysql', 'Total' => 1000, 'Used' => 950, 'Available' => 50],
			['Disk' => '/dev/sdc1', 'Path' => '/var/lib/mysql2', 'Total' => 10, 'Used' => 5, 'Available' => 5],
		];

		expect(flowview_dashboard_pick_disk($disks, '/var/lib/mysql/'))->toBe(['source' => 'disks', 'path' => '/var/lib/mysql', 'total' => 1024000.0, 'free' => 51200.0])
			->and(flowview_dashboard_pick_disk($disks, '/data/mysql')['path'])->toBe('/')
			->and(flowview_dashboard_pick_disk(array_slice($disks, 1), '/data/mysql'))->toBeNull()
			->and(flowview_dashboard_pick_disk([['Path' => '/', 'Total' => 0, 'Available' => 0]], '/data'))->toBeNull();
	});

	it('only looks at paths open_basedir allows', function () {
		expect(flowview_dashboard_path_allowed('/var/lib/mysql', ''))->toBeTrue()
			->and(flowview_dashboard_path_allowed('/var/lib/mysql', '/srv' . PATH_SEPARATOR . '/var/lib'))->toBeTrue()
			->and(flowview_dashboard_path_allowed('/var/lib/mysql', '/srv' . PATH_SEPARATOR))->toBeFalse()
			->and(flowview_dashboard_path_allowed('/tmp'))->toBe(ini_get('open_basedir') == '' || str_starts_with('/tmp', (string) ini_get('open_basedir')));
	});

	it('reads the local file system quietly', function () {
		expect(flowview_dashboard_local_disk(''))->toBeNull()
			->and(flowview_dashboard_local_disk('/no/such/flowview/dir'))->toBeNull()
			->and(flowview_dashboard_local_disk('/'))->toMatchArray(['source' => 'local', 'path' => '/']);
	});

	it('reads the DISKS table when MariaDB has it', function () {
		plugin_test_queue_db_result('db_fetch_row', ['datadir' => '/var/lib/mysql/', 'hostname' => 'db1']);
		plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
		plugin_test_queue_db_result('db_fetch_assoc', [['Disk' => 'sdb', 'Path' => '/var/lib/mysql', 'Total' => 100, 'Used' => 95, 'Available' => 5]]);
		$GLOBALS['flowviewdb_hostname'] = 'db.example.net';

		expect(flowview_dashboard_disk())->toMatchArray(['source' => 'disks', 'total' => 102400.0])
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'information_schema.TABLES')[0]['params'])->toBe(['information_schema', 'DISKS']);
	});

	it('falls back to the local file system, and to nothing for a remote server', function () {
		plugin_test_queue_db_result('db_fetch_row', ['datadir' => '/', 'hostname' => 'db1']);
		plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
		plugin_test_queue_db_result('db_fetch_assoc', false);
		$GLOBALS['database_hostname'] = 'localhost';

		expect(flowview_dashboard_disk()['source'])->toBe('local');

		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_row', ['datadir' => '/no/such/flowview/dir', 'hostname' => 'db1']);
		$GLOBALS['database_hostname'] = 'localhost';

		expect(flowview_dashboard_disk())->toBe(['source' => 'none', 'path' => '/no/such/flowview/dir', 'total' => 0.0, 'free' => 0.0]);

		plugin_test_reset();
		$GLOBALS['flowviewdb_hostname'] = 'db.example.net';

		expect(flowview_dashboard_disk()['source'])->toBe('none')
			->and(plugin_test_db_calls('db_fetch_assoc', 'DISKS'))->toBeEmpty();
	});

	it('shows how full the disk is and the space FlowView takes', function () {
		fv_dash_tables(['plugin_flowview_queries' => fv_dash_table('plugin_flowview_queries', 1, 1024, 1024, 4096), 'plugin_flowview_irr_route' => fv_dash_table('plugin_flowview_irr_route', 1, 1024, 0, 2048, 'Aria')]);
		plugin_test_queue_db_result('db_fetch_row', ['datadir' => '/var/lib/mysql/', 'hostname' => 'db1']);
		plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
		plugin_test_queue_db_result('db_fetch_assoc', [['Disk' => 'sdb', 'Path' => '/var/lib/mysql', 'Total' => 100, 'Used' => 95, 'Available' => 5]]);
		$GLOBALS['__test_realm_admin'] = true;

		$card = flowview_dashboard_card_storage(false);

		expect($card['state'])->toBe('down')
			->and($card['body'])->toContain('95.0% used of 100.0 KB, 5.0 KB free')->toContain('3.0 KB')->toContain('4.0 KB')
			->toContain('information_schema.DISKS')->toContain('/var/lib/mysql')
			// two pairs a row, the free space of the volume first
			->toContain('flowviewDashKvCols')->toContain('<tr><th class="left">Volume Free</th><td class="right"><span class="ccPill ccPill--down">5.0 KB</span></td><th class="left">Volume Used</th><td class="right">95.0%</td></tr>')
			->toContain('<tr><th class="left">Data Directory</th><td class="right">/var/lib/mysql</td><th></th><td></td></tr>');

		plugin_test_reset();
		flowview_dashboard_reset();
		$GLOBALS['__test_realm_admin'] = false;
		$GLOBALS['flowviewdb_hostname'] = 'db.example.net';
		$GLOBALS['flowview_dashboard_cache']['tables'] = null;

		$card = flowview_dashboard_card_storage(false);

		expect($card['state'])->toBe('none')
			->and($card['body'])->toContain('is not available')->toContain('None');

		plugin_test_queue_db_result('db_fetch_row', ['datadir' => '/', 'hostname' => 'db1']);
		$GLOBALS['flowviewdb_hostname'] = 'localhost';

		expect(flowview_dashboard_card_storage(false)['body'])->toContain('Local file system');
	});
});

describe('the Filters card', function () {
	it('reports invalid saved IP fields without planning them or raising popups', function () {
		fv_dash_tables(['plugin_flowview_queries', 'parallel_database_query_shard_cache']);
		$GLOBALS['flowview_filter_md5sums'] = [1 => ['nat' => [], 'non_nat' => []]];
		$GLOBALS['__test_realm_admin'] = true;
		plugin_test_queue_db_result('db_fetch_assoc', [
			['id' => 1, 'name' => 'Valid', 'enabled' => 'on', 'sourceip' => '0.0.0.0/0'],
			['id' => 17, 'name' => '<broken>', 'enabled' => 'on', 'sourceip' => 'ipv6'],
			['id' => 18, 'name' => 'Disabled', 'enabled' => '', 'destip' => '192.0.2.1/-1'],
		]);
		plugin_test_queue_db_result('db_fetch_assoc', []);
		plugin_test_queue_db_result('db_fetch_assoc', []);

		$card = flowview_dashboard_card_filters(false);

		expect($card['state'])->toBe('warn')
			->and($card['body'])->toContain('Invalid IP filters', '&lt;broken&gt;', 'Source IP', 'Destination IP', 'action=edit&amp;id=17', 'Up to date: 1', '(Disabled)')
			->not->toContain('<broken>')
			->and($GLOBALS['flowview_filter_md5sums'])->not->toHaveKey(17)
			->and($GLOBALS['__test_messages'])->toBe([]);

		// Viewing or editing the invalid filter still receives report validation.
		$params = [];
		expect(get_ip_filter('', $params, 'ipv6', 'src_addr'))->toContain('1 = 0')
			->and($GLOBALS['__test_messages'])->not->toBeEmpty();
	});

	it('checks includes, exclusions and NAT addresses without interactive messages', function ($field, $value) {
		expect(flowview_filter_ip_errors([$field => $value]))->toHaveCount(1)
			->and($GLOBALS['__test_messages'])->toBe([]);
	})->with([
		['sourceip', 'ipv4'], ['destip', '-ipv6'],
		['postnatsourceip', '192.0.2.1,-invalid'], ['postnatdestip', '2001:db8::/129'],
		['sourceip', '192.0.2.1/-1'], ['destip', '-2001:db8::/-1'],
		['sourceip', '192.0.2.1/33'], ['sourceip', '192.0.2.1/'],
		['sourceip', '192.0.2.1/1.5'], ['sourceip', '192.0.2.1/24/1'],
		['sourceip', 'invalid/24'], ['destip', '2001:db8::/999999999999999999999999'],
		['sourceip', 'fe80::1%eth0'], ['destip', '-fe80::1%eth0/64'], ['postnatsourceip', '192.0.2.1%1'],
	]);

	it('refuses an IPv6 zone in a report, which no flow record has', function ($value) {
		$params = [];

		expect(get_ip_filter('', $params, $value, 'src_addr'))->toContain('1 = 0')
			->and($params)->toBe([])
			->and($GLOBALS['__test_messages'])->not->toBeEmpty()
			->and(flowview_is_ipv6_filter_address(explode('/', ltrim($value, '-'), 2)))->toBeFalse();
	})->with(['fe80::1%eth0', 'fe80::1%eth0/64', '-fe80::1%25']);

	it('accepts valid IPv4 and IPv6 addresses, networks and exclusions', function () {
		expect(flowview_filter_ip_errors([
			'sourceip'        => '0.0.0.0/0,-192.0.2.1', 'destip' => '::/0,-2001:db8::/32',
			'postnatsourceip' => '2001:db8::1/128', 'postnatdestip' => '198.51.100.1/32',
		]))->toBe([]);
	});

	it('counts the Filters and their materialization', function () {
		fv_dash_tables(['plugin_flowview_queries', 'plugin_flowview_schedules', 'parallel_database_query_shard_cache']);
		$GLOBALS['__test_columns']['plugin_flowview_queries']['enabled'] = true;
		$GLOBALS['flowview_filter_md5sums'] = [1 => ['nat' => ['a'], 'non_nat' => ['b']], 2 => ['nat' => [], 'non_nat' => []], 4 => ['nat' => [], 'non_nat' => []], 5 => ['nat' => [], 'non_nat' => []]];
		$GLOBALS['__test_realm_admin'] = true;

		plugin_test_queue_db_result('db_fetch_assoc', [['id' => 1, 'enabled' => 'on'], ['id' => 2, 'enabled' => 'on'], ['id' => 3, 'enabled' => ''], ['id' => 4, 'enabled' => 'on'], ['id' => 5, 'enabled' => 'on']]);
		plugin_test_queue_db_result('db_fetch_row', ['total' => 2, 'enabled' => 1]);
		plugin_test_queue_db_result('db_fetch_row', ['title' => 'Daily', 'lastsent' => time() - 120, 'name' => 'Top Talkers']);
		plugin_test_queue_db_result('db_fetch_assoc', [['table' => 'plugin_flowview_raw_2020001'], ['table' => 'plugin_flowview_raw_2020002']]);
		plugin_test_queue_db_result('db_fetch_assoc', [
			plugin_test_queue_row(['query_id' => '2', 'status' => 'queued']),
			plugin_test_queue_row(['query_id' => '4', 'status' => 'cancel', 'requeue' => '1']),
			plugin_test_queue_row(['query_id' => '5', 'status' => 'failed']),
		]);

		$card = flowview_dashboard_card_filters(false);

		expect($card['state'])->toBe('warn')
			->and($card['body'])->toContain('1 / 2')->toContain('Daily (Top Talkers), 2 min ago')
			->toContain('Up to date: 0')->toContain('Queued: 1')->toContain('Running: 1')->toContain('Failed: 1')->toContain('Required: 1')
			->toContain('href="flowview_filters.php"')
			->toContain('flowview_filters.php?status=-1&amp;filter=')->toContain('flowview_filters.php?status=1&amp;filter=')
			->toContain('href="/cacti/plugins/flowview/flowview_schedules.php?filter=&amp;rows=-1&amp;page=1"');
	});

	it('counts every Filter as enabled before the upgrade, without schedules or a cache', function () {
		fv_dash_tables(['plugin_flowview_queries']);
		plugin_test_queue_db_result('db_fetch_assoc', [['id' => 1]]);

		$card = flowview_dashboard_card_filters(false);

		expect($card['state'])->toBe('up')
			->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_queries')[0]['sql'])->not->toContain('enabled')
			->and($card['body'])->not->toContain('Scheduled Reports')->not->toContain('Materialization');

		fv_dash_tables(['plugin_flowview_queries', 'plugin_flowview_schedules', 'parallel_database_query_shard_cache']);
		plugin_test_queue_db_result('db_fetch_assoc', false);

		$card = flowview_dashboard_card_filters(false);

		expect($card['state'])->toBe('none')
			->and($card['body'])->toContain('0 / 0')->toContain('Never')->toContain('Up to date: 0');
	});
});

describe('the Templates and Exporter Options cards', function () {
	it('lists the templates with their fields, reading the new columns only when they exist', function () {
		fv_dash_tables(['plugin_flowview_device_templates']);
		$spec = json_encode([['field_id' => 8, 'key' => 8, 'name' => 'sourceIPv4Address', 'length' => 4, 'enterprise_number' => 0], ['field_id' => 151, 'key' => '5951:151', 'name' => 'appName', 'length' => 4, 'enterprise_number' => 5951]]);

		plugin_test_queue_db_result('db_fetch_assoc', [['device_id' => 1, 'ex_addr' => '192.0.2.1', 'template_id' => 256, 'supported' => 0, 'column_spec' => $spec, 'last_updated' => time() - 60]]);
		unset($GLOBALS['flow_fieldids']);

		$card = flowview_dashboard_card_templates(true);

		expect($card['state'])->toBe('warn')
			->and($card['body'])->toContain('Not Supported')->toContain('<details><summary>2</summary>')->toContain('sourceIPv4Address')->toContain('5951')
			// the left aligned columns first, then the right aligned ones, in the card and in a template's fields
			->and($card['body'])->toMatch('/>Exporter<.*>Type<.*>Supported<.*>Application<.*>Domain<.*>Template<.*>Fields<.*>Updated</s')
			->and($card['body'])->toMatch('/>Name<.*>Supported<.*>Field ID<.*>Enterprise<.*>Length</s')
			->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_device_templates')[0]['sql'])->not->toContain('domain_id')
			->and($GLOBALS['flow_fieldids'])->toBeArray();

		plugin_test_reset();
		flowview_dashboard_reset();
		fv_dash_tables(['plugin_flowview_device_templates']);

		foreach (['has_app', 'domain_id', 'options'] as $column) {
			$GLOBALS['__test_columns']['plugin_flowview_device_templates'][$column] = true;
		}

		plugin_test_queue_db_result('db_fetch_assoc', [
			['device_id' => 1, 'ex_addr' => '192.0.2.1', 'template_id' => 256, 'supported' => 1, 'column_spec' => '[]', 'last_updated' => 0, 'has_app' => 1, 'domain_id' => 7, 'options' => 0],
			['device_id' => 1, 'ex_addr' => '192.0.2.1', 'template_id' => 257, 'supported' => 0, 'column_spec' => 'bad', 'last_updated' => 0, 'has_app' => 0, 'domain_id' => 7, 'options' => 1],
		]);

		$card = flowview_dashboard_card_templates(false);

		expect($card['state'])->toBe('up')
			->and($card['body'])->toContain('Options')->toContain('Not Used')->toContain('Yes')->toContain('No fields')
			->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_device_templates')[0]['sql'])->toContain('ORDER BY ex_addr, domain_id, template_id');

		plugin_test_queue_db_result('db_fetch_assoc', false);

		expect(flowview_dashboard_card_templates(false)['body'])->toContain('No templates have been received yet.');
	});

	it('lists the first templates only, and still warns of an unsupported one past them', function () {
		fv_dash_tables(['plugin_flowview_device_templates']);

		foreach (['has_app', 'domain_id', 'options'] as $column) {
			$GLOBALS['__test_columns']['plugin_flowview_device_templates'][$column] = true;
		}

		$GLOBALS['flowview_dashboard_template_rows'] = 2;

		plugin_test_queue_db_result('db_fetch_assoc', [
			['device_id' => 1, 'ex_addr' => '192.0.2.1', 'template_id' => 256, 'supported' => 1, 'column_spec' => '[]', 'last_updated' => 0, 'has_app' => 0, 'domain_id' => 0, 'options' => 0],
			['device_id' => 1, 'ex_addr' => '192.0.2.1', 'template_id' => 257, 'supported' => 1, 'column_spec' => '[]', 'last_updated' => 0, 'has_app' => 0, 'domain_id' => 0, 'options' => 0],
		]);
		plugin_test_queue_db_result('db_fetch_row', ['total' => 1500, 'unsupported' => 3]);

		$card = flowview_dashboard_card_templates(false);

		unset($GLOBALS['flowview_dashboard_template_rows']);

		expect($card['state'])->toBe('warn')
			->and($card['body'])->toContain('Showing the first 2 of 1,500 templates.')
			->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_device_templates')[0]['sql'])->toContain('LIMIT 2')
			->and(plugin_test_db_calls('db_fetch_row', 'COUNT(*) AS total')[0]['sql'])->toContain('SUM(supported = 0 AND options = 0)')
			->and(flowview_dashboard_template_rows())->toBe(200);
	});
	it('shows an options template FlowView learns from as Learned, and one it does not use as Not Used', function () {
		expect(flowview_dashboard_template_status(true, true))->toContain('Learned')->toContain('up')
			->and(flowview_dashboard_template_status(true, false))->toContain('Not Used')->toContain('none')
			->and(flowview_dashboard_template_status(false, true))->toContain('Supported')
			->and(flowview_dashboard_template_status(false, false))->toContain('Not Supported')->toContain('warn');
	});

	it('merges the sampling and interface names each exporter told about', function () {
		$rows = flowview_dashboard_options_rows(
			[
				['device_id' => 1, 'ex_addr' => '192.0.2.1', 'sampling_interval' => 100, 'sampling_algorithm' => 1, 'last_seen' => 5],
				['device_id' => 1, 'ex_addr' => '192.0.2.1', 'sampling_interval' => 10, 'sampling_algorithm' => 2, 'last_seen' => 9],
				['device_id' => 2, 'ex_addr' => '192.0.2.2', 'sampling_interval' => 1, 'sampling_algorithm' => 0, 'last_seen' => 1],
			],
			[['device_id' => 1, 'ex_addr' => '192.0.2.1', 'interfaces' => 12, 'last_seen' => 7], ['device_id' => 3, 'ex_addr' => '192.0.2.3', 'interfaces' => 4, 'last_seen' => 3]]
		);

		expect($rows)->toBe([
			['ex_addr' => '192.0.2.1', 'sampling' => ['1:100 deterministic', '1:10 random'], 'interfaces' => 12, 'last_seen' => 9],
			['ex_addr' => '192.0.2.2', 'sampling' => ['1:1'], 'interfaces' => 0, 'last_seen' => 1],
			['ex_addr' => '192.0.2.3', 'sampling' => [], 'interfaces' => 4, 'last_seen' => 3],
		]);
	});

	it('shows the exporter options from whichever table exists', function () {
		fv_dash_tables(['plugin_flowview_exporter_sampling', 'plugin_flowview_exporter_interfaces']);
		plugin_test_queue_db_result('db_fetch_assoc', [['device_id' => 1, 'ex_addr' => '192.0.2.1', 'sampling_interval' => 100, 'sampling_algorithm' => 1, 'last_seen' => time()]]);
		plugin_test_queue_db_result('db_fetch_assoc', [['device_id' => 2, 'ex_addr' => '192.0.2.2', 'interfaces' => 3, 'last_seen' => time()]]);

		expect(flowview_dashboard_card_options(false)['body'])->toContain('1:100 deterministic')->toContain('Unsampled');

		fv_dash_tables(['plugin_flowview_exporter_interfaces']);
		plugin_test_queue_db_result('db_fetch_assoc', false);

		expect(flowview_dashboard_card_options(false)['body'])->toContain('No exporter options have been learned yet.')
			->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_exporter_sampling'))->toHaveCount(1);
	});
});

describe('the card chrome, layout and endpoints', function () {
	it('renders the shared card chrome', function () {
		$html = flowview_dashboard_card_chrome('tables', 'Table <Sizes>', 4, true, true, 'recovering', '<p>x</p>');

		expect($html)->toStartWith('<section class="ccCard ccW4 ccCardExpandable ccCardExpanded" data-card="tables" data-severity="none" data-expandable="1" data-expanded="1">')
			->toContain('data-tool="expand"')->toContain('data-tool="maximize"')->toContain('Table &lt;Sizes&gt;')->toContain('<div class="ccCardBody"><p>x</p></div><button type="button" class="ccTool fvDashMore" data-tool="expand">Show more');

		expect(flowview_dashboard_card_chrome('rates', 'Rates', 4, false, false, 'down', ''))->not->toContain('data-tool="expand"')->not->toContain('fvDashMore')->toContain('data-severity="down"');

		expect(flowview_dashboard_render_card('bogus'))->toBe('');

		fv_dash_tables([]);

		expect(flowview_dashboard_render_card('options', true))->toContain('data-card="options"')->toContain('ccW4');
	});

	it('keeps a layout to the known cards, each once', function () {
		expect(flowview_dashboard_layout_normalize('x'))->toBeNull()
			->and(flowview_dashboard_layout_normalize(['order' => 'x']))->toBeNull()
			->and(flowview_dashboard_layout_normalize(['order' => ['rates', 'bogus', 'rates', 7, 'tables'], 'expanded' => ['tables' => true, 'rates' => false, 'bogus' => true, 3 => true]]))
			->toBe(['order' => ['rates', 'tables'], 'expanded' => ['tables' => true]])
			->and(flowview_dashboard_layout_normalize(['order' => [], 'expanded' => 'x']))->toBe(['order' => [], 'expanded' => []]);

		expect(flowview_dashboard_layout()['order'])->toBe(flowview_dashboard_available_cards());

		// a layout saved before the Events card shows it first, until a save knows of it
		$GLOBALS['__test_user_settings']['flowview_dashboard_layout'] = json_encode(['order' => ['storage']]);

		expect(flowview_dashboard_layout())->toBe(['order' => ['events', 'storage'], 'expanded' => []]);

		$GLOBALS['__test_user_settings']['flowview_dashboard_layout'] = json_encode(['order' => ['storage'], 'known' => flowview_dashboard_available_cards()]);

		expect(flowview_dashboard_layout())->toBe(['order' => ['storage'], 'expanded' => []]);
	});

	it('saves the layout only from a POST with a valid CSRF token', function () {
		$_REQUEST['layout'] = json_encode(['order' => ['tables', 'bogus'], 'expanded' => ['tables' => true]]);
		$GLOBALS['__test_csrf_valid'] = false;

		expect(json_decode(flowview_dashboard_layout_save(), true))->toHaveKey('error')
			->and($GLOBALS['__test_user_settings'])->not->toHaveKey('flowview_dashboard_layout');

		$GLOBALS['__test_csrf_valid'] = true;
		$_SERVER['REQUEST_METHOD']    = 'GET';

		expect(json_decode(flowview_dashboard_layout_save(), true))->toHaveKey('error');

		$_SERVER['REQUEST_METHOD'] = 'POST';

		expect(json_decode(flowview_dashboard_layout_save(), true))->toBe(['ok' => true])
			->and(json_decode($GLOBALS['__test_user_settings']['flowview_dashboard_layout'], true))->toBe(['order' => ['tables'], 'expanded' => ['tables' => true], 'known' => flowview_dashboard_available_cards()]);

		$_REQUEST['layout'] = str_repeat('x', 4097);

		expect(json_decode(flowview_dashboard_layout_save(), true)['error'])->toContain('too large');

		$_REQUEST['layout'] = 'not json';

		flowview_dashboard_layout_save();

		expect(json_decode($GLOBALS['__test_user_settings']['flowview_dashboard_layout'], true))->toMatchArray(['order' => [], 'expanded' => []]);
	});

	it('saves only an offered refresh interval', function () {
		$_REQUEST['refresh'] = '60';
		$GLOBALS['__test_csrf_valid'] = false;

		expect(json_decode(flowview_dashboard_refresh_save(), true))->toHaveKey('error');

		$GLOBALS['__test_csrf_valid'] = true;

		expect(json_decode(flowview_dashboard_refresh_save(), true))->toBe(['ok' => true])
			->and($GLOBALS['__test_user_settings']['flowview_dashboard_refresh'])->toBe(60);

		foreach (['61', '-1', 'x', ''] as $bad) {
			$_REQUEST['refresh'] = $bad;

			expect(json_decode(flowview_dashboard_refresh_save(), true)['error'])->toBe('Invalid refresh interval.');
		}

		$GLOBALS['page_refresh_interval'] = [5 => '5 Seconds'];
		$_REQUEST['refresh']              = '5';

		expect(json_decode(flowview_dashboard_refresh_save(), true))->toBe(['ok' => true]);

		$_REQUEST['refresh'] = '0';

		expect(json_decode(flowview_dashboard_refresh_save(), true))->toBe(['ok' => true]);
	});

	it('renders one card for a POST with a valid CSRF token', function () {
		$_REQUEST = ['card' => 'options', 'expanded' => '1'];
		$GLOBALS['__test_csrf_valid'] = false;

		expect(json_decode(flowview_dashboard_card_ajax(), true))->toBe(['error' => 'Invalid request. Please try again.'])
			->and($GLOBALS['__test_db_calls'])->toBeEmpty();

		$GLOBALS['__test_csrf_valid'] = true;
		$_SERVER['REQUEST_METHOD']    = 'GET';

		expect(json_decode(flowview_dashboard_card_ajax(), true))->toHaveKey('error');

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_REQUEST['card']          = 'bogus';

		expect(json_decode(flowview_dashboard_card_ajax(), true))->toBe(['error' => 'Unknown card.']);

		$_REQUEST['card'] = 'options';
		fv_dash_tables([]);

		$reply = json_decode(flowview_dashboard_card_ajax(), true);

		expect($reply['card'])->toBe('options')
			->and($reply['html'])->toContain('ccCardExpanded');
	});

	it('renders the Dashboard page with the cards of the layout', function () {
		$GLOBALS['__test_user_settings']['flowview_dashboard_layout']  = json_encode(['order' => ['options'], 'expanded' => ['options' => true]]);
		$GLOBALS['__test_user_settings']['flowview_dashboard_refresh'] = 60;
		$GLOBALS['page_refresh_interval'] = [0 => 'Never', 60 => '1 Minute'];
		fv_dash_tables([]);

		ob_start();
		flowview_dashboard();
		$html = ob_get_clean();

		expect($html)->toContain('js/flowview_dashboard.js?v=')
			->toContain('<option value="tables">Table Sizes</option>')->not->toContain('<option value="options">')
			->toContain('<option value="60" selected>1 Minute</option>')->not->toContain('Never')
			->toContain('id="flowview_dashboard" class="ccGrid"')->toContain('data-card="options"')
			->toContain('"listeners":"Collection \/ Listeners"')->toContain('initFlowviewDashboard();')
			->toMatch('/id="flowview_dashboard" class="ccGrid"[^>]* data-core-timer="\\{&quot;seconds&quot;:\\d+,/')
			->and($GLOBALS['__test_page_refresh'])->toBe(['seconds' => 60, 'page' => '/cacti/plugins/flowview/flowview.php?action=dashboard&header=false', 'logout' => 'false']);

		unset($GLOBALS['__test_page_refresh']);
		$GLOBALS['__test_user_settings']['flowview_dashboard_refresh'] = 0;

		ob_start();
		flowview_dashboard();
		ob_end_clean();

		expect($GLOBALS)->not->toHaveKey('__test_page_refresh');
	});
});

describe('the Dashboard page timer', function () {
	$read = function (string $relative): string {
		return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
	};

	it('watches for the grid leaving with an observer and restores Cacti\'s timer policy', function () use ($read) {
		$js    = $read('js/flowview_dashboard.js');
		$start = strpos($js, 'function flowviewDashGuardPageTimer(grid, gridSelector, match) {');
		$guard = substr($js, (int) $start, (int) strpos($js, "\n}\n", (int) $start) - (int) $start);

		expect($start)->toBeGreaterThan(0);
		expect($js)->toContain("flowviewDashGuardPageTimer(grid, '#flowview_dashboard', /plugins\\/flowview\\/flowview\\.php\\?action=dashboard\\b/);");
		expect($guard)->toContain('var timer  = $(grid).data(\'coreTimer\');');
		expect($guard)->toContain('var observer = new MutationObserver(function() {');
		expect($guard)->toContain('if ($(gridSelector).length || typeof window.refreshPage !== \'string\' || !match.test(window.refreshPage)) {');
		expect($guard)->toContain('window.refreshMSeconds = timer.seconds * 1000 <= 2147483647 ? timer.seconds * 1000 : undefined;');
		expect($guard)->not->toContain('setInterval');
		expect($guard)->not->toContain('document.');
		expect(substr_count($read('includes/dashboard.php'), "data-core-timer=\"' . html_escape((string) json_encode(flowview_dashboard_core_timer())) . '\""))->toBe(1);
	});

	it('computes the timer Cacti\'s footer arms without a page refresh', function () use ($read) {
		$php = $read('includes/dashboard.php');

		expect($php)->toContain('function flowview_dashboard_core_timer(): array {');
		expect($php)->toContain('read_config_option(\'auth_cache_enabled\') == \'on\' && !empty($_SESSION[\'cacti_remembers\'])');
		expect($php)->toContain("read_user_setting('user_auto_logout_time') > 0 && is_realm_allowed(8)");
		expect($php)->toContain("(int) ini_get('session.gc_maxlifetime')");
		expect($php)->toContain('if ($guest || read_config_option(\'auth_method\') == 2) {');
	});

	it('restores Cacti\'s own page timer after ajax navigation clears every timer', function () {
		$node = trim((string) shell_exec('command -v node 2>/dev/null'));

		if ($node === '') {
			$this->markTestSkipped('Node.js is not installed');
		}

		exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/../js/page_timer_guard.cjs') . ' 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output));
	});

	it('loads the FlowView pages through Cacti\'s ajax page loader', function () {
		$node = trim((string) shell_exec('command -v node 2>/dev/null'));

		if ($node === '') {
			$this->markTestSkipped('Node.js is not installed');
		}

		exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/../js/flowview_nav.cjs') . ' 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output));
	});
});

describe('the Dashboard section', function () {
	it('puts the Dashboard tab first', function () {
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_nbar_hours');
		plugin_test_queue_db_result('db_fetch_cell', '1');

		ob_start();
		fv_section_navigation('dashboard');
		$html = ob_get_clean();

		expect($html)->toContain('<li><a class="pic selected" aria-current="page" href="flowview.php?action=dashboard">Dashboard</a></li>')
			->and(strpos($html, 'Dashboard'))->toBeLessThan(strpos($html, 'Flow Reports'))
			->and(strpos($html, 'Flow Reports'))->toBeLessThan((int) strpos($html, 'Application Usage'))
			->and($html)->not->toContain('Cisco Apps');

		expect(fv_section_url('dashboard'))->toBe('flowview.php?action=dashboard');
	});

	it('offers Application Usage only while applications are tracked, or while it is shown', function () {
		$tab = function (string $selected): string {
			ob_start();
			fv_section_navigation($selected);

			return (string) ob_get_clean();
		};

		// no hour with an application, and no template that carries one
		$GLOBALS['__test_columns']['plugin_flowview_device_templates']['has_app'] = true;
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_nbar_hours');
		plugin_test_queue_db_result('db_fetch_cell', '');
		plugin_test_queue_db_result('db_fetch_cell', '');

		expect($tab('flows'))->not->toContain('Application Usage')
			->and($tab('nbar'))->toContain('aria-current="page"')->toContain('Application Usage');

		// an exporter sends an application template, before any flow with one is stored
		plugin_test_queue_db_result('db_fetch_cell', '');
		plugin_test_queue_db_result('db_fetch_cell', '1');

		expect($tab('flows'))->toContain('Application Usage')
			->and(plugin_test_db_calls('db_fetch_cell', 'has_app = 1'))->not->toBeEmpty();

		// before the upgrade, without the tables or the column
		unset($GLOBALS['__test_columns']['plugin_flowview_device_templates']);
		plugin_test_queue_db_result('db_fetch_cell', '');

		expect(fv_section_apps_tracked())->toBeFalse();
	});

	it('opens the Dashboard on a bare entry, and restores a report section for action=view', function () {
		expect(fv_section_entry([], 'GET', 'nbar'))->toBe('dashboard')
			->and(fv_section_entry([], 'GET', ''))->toBe('dashboard')
			->and(fv_section_entry([], 'POST', 'nbar'))->toBe('')
			->and(fv_section_entry(['action' => 'view'], 'GET', 'flows'))->toBe('flows')
			->and(fv_section_entry(['action' => 'view'], 'GET', 'dashboard'))->toBe('')
			->and(fv_section_entry(['action' => 'view'], 'GET', ''))->toBe('')
			->and(fv_section_entry(['action' => 'view', 'query' => '3'], 'GET', 'flows'))->toBe('');
	});

	it('gives the Dashboard a breadcrumb', function () {
		$nav = flowview_draw_navigation_text([]);

		expect($nav['flowview.php:dashboard']['url'])->toBe('flowview.php?action=dashboard')
			->and($nav['flowview.php:view']['title'])->toBe('Flow Reports');
	});
});

describe('the Events card', function () {
	$base = mktime(8, 0, 0, 6, 10, 2026);
	$at   = fn (int $hour) => flowview_dashboard_partition_name($base + $hour * 3600, true);

	$log = function (array $lines): string {
		$file = tempnam(sys_get_temp_dir(), 'fvlog');

		file_put_contents($file, implode("\n", $lines) . "\n");

		return $file;
	};

	it('lists a gap in the flows as an event, with when the poller found it, and it on the Raw Partitions card', function () use ($base, $at) {
		fv_dash_tables([
			$at(0) => fv_dash_table($at(0), 40),
			$at(1) => fv_dash_table($at(1), 0),
			$at(2) => fv_dash_table($at(2), 0),
			$at(3) => fv_dash_table($at(3), 25),
		]);

		$events = flowview_dashboard_card_events(false);
		$card   = flowview_dashboard_card_partitions(true);
		$range  = date('Y-m-d H:i', $base + 3600) . ' to ' . date('Y-m-d H:i', $base + 3 * 3600);

		// found before the times were kept, so not taken for the partition boundary
		expect($events['state'])->toBe('warn')
			->and($events['body'])->toContain('Flow Gap')->toContain($range . ' (2 Hours)')->toContain('>Unknown</td>')->toContain('disk was full')
			->not->toContain(date('Y-m-d H:i:s', $base + 3 * 3600))
			->and($card['state'])->toBe('warn')
			->and($card['body'])->toContain('Gaps in the Flows')->toContain($range);

		$found = $base + 3 * 3600 + 37 * 60;

		$GLOBALS['__test_config']['flowview_data_gap_found'] = json_encode([($base + 3600) . ':' . ($base + 3 * 3600) => $found]);

		expect(flowview_dashboard_card_events(false)['body'])->toContain(date('Y-m-d H:i:s', $found))->not->toContain('>Unknown</td>');

		expect(flowview_dashboard_render_card('events'))->toContain('data-card="events"')->toContain('ccW8')->toContain('data-tool="remove"');
	});

	it('is up and empty without a gap or a logged problem, and when the partitions can not be read', function () use ($at) {
		fv_dash_tables([$at(0) => fv_dash_table($at(0), 40), $at(1) => fv_dash_table($at(1), 30)]);

		expect(flowview_dashboard_card_events(false))->toBe(['state' => 'up', 'body' => '<div class="ccEmpty">No FlowView events in the last day.</div>']);

		flowview_dashboard_reset();
		$GLOBALS['flowview_dashboard_cache']['tables'] = null;

		expect(flowview_dashboard_card_events(false)['state'])->toBe('up');
	});

	it('reads the FlowView problems of the last day from the Cacti log, counting a repeat once', function () use ($log) {
		$now  = time();
		$file = $log([
			date('Y-m-d H:i:s', $now - 90000) . ' - FLOWVIEW FATAL: Flowview Listener unable to open port 2055!',
			date('Y-m-d H:i:s', $now - 600) . ' - FLOWVIEW FATAL: Flowview Listener unable to open port 2055!',
			date('Y-m-d H:i:s', $now - 300) . ' - FLOWVIEW FATAL: Flowview Listener unable to open port 2055!',
			date('Y-m-d H:i:s', $now - 200) . ' - FLOWVIEW WARNING: FlowView stored no flows from 2026-06-10 09:00 to 2026-06-10 11:00 (2 Hours)',
			date('Y-m-d H:i:s', $now - 120) . ' - FLOWVIEW WARNING: FlowView Query Service unavailable',
			date('Y-m-d H:i:s', $now - 100) . ' - CMDPHP PHP ERROR: Undefined index in file: /var/www/cacti/plugins/flowview/flowview.php',
			date('Y-m-d H:i:s', $now - 60) . ' - SYSTEM STATS: Time:1.2 Method:spine',
			date('Y-m-d H:i:s', $now - 50) . ' - THOLD ERROR: not FlowView',
			date('Y-m-d H:i:s', $now - 40) . ' - FLOWVIEW STATS: no problem',
			'not a log line',
		]);

		$read   = flowview_dashboard_log_events($file, $now - 86400);
		$events = $read['events'];

		expect($read['partial'])->toBeFalse()
			->and($read['oldest'])->toBe($now - 90000)
			->and($events)->toHaveCount(3)
			->and($events[0])->toBe(['first' => $now - 600, 'last' => $now - 300, 'count' => 2, 'severity' => 'down', 'message' => 'FATAL: Flowview Listener unable to open port 2055!'])
			->and($events[1]['severity'])->toBe('warn')->and($events[1]['message'])->toBe('WARNING: FlowView Query Service unavailable')
			->and($events[2]['message'])->toStartWith('CMDPHP PHP ERROR')
			->and(flowview_dashboard_log_events($file . '.missing', 0))->toBeNull();

		// only those who may read the Cacti log see it on the card
		$GLOBALS['__test_config']['path_cactilog'] = $file;
		fv_dash_tables([]);

		expect(flowview_dashboard_card_events(false)['body'])->not->toContain('Cacti Log');

		$GLOBALS['__test_realm_admin'] = true;
		$card                          = flowview_dashboard_card_events(false);

		expect($card['state'])->toBe('down')
			->and($card['body'])->toContain('Cacti Log')->toContain('unable to open port 2055!')->toContain('>2</td>')->not->toContain('were read')
			->and(strpos($card['body'], 'PHP ERROR'))->toBeLessThan(strpos($card['body'], 'open port'));

		$GLOBALS['__test_config']['path_cactilog'] = $file . '.missing';

		expect(flowview_dashboard_card_events(false)['body'])->toContain('The Cacti log could not be read');

		unlink($file);
	});

	it('reads the log in the timezone Cacti writes it in, not the one of the request', function () use ($log) {
		$now   = time();
		$zone  = new DateTimeZone('Pacific/Kiritimati');
		$stamp = (new DateTime('@' . ($now - 120)))->setTimezone($zone)->format('Y-m-d H:i:s');
		$file  = $log([$stamp . ' - FLOWVIEW ERROR: Unable to query Databases', 'not a time - FLOWVIEW ERROR: no time']);

		expect(flowview_dashboard_log_time($stamp, $zone))->toBe($now - 120)
			->and(flowview_dashboard_log_time('not a time', $zone))->toBeNull()
			->and(flowview_dashboard_log_events($file, $now - 86400, $zone)['events'])->toHaveCount(1)
			->and(flowview_dashboard_log_events($file, $now - 86400, $zone)['events'][0]['first'])->toBe($now - 120);

		// the zone is the system's, Cacti switches to while it logs, and the request goes back to the browser's
		$request = date_default_timezone_get();

		$GLOBALS['__test_zone_calls'] = [];
		$GLOBALS['__test_system_tz']  = 'Pacific/Kiritimati';
		$GLOBALS['__test_browser_tz'] = 'America/New_York';

		try {
			expect(flowview_dashboard_log_zone()->getName())->toBe('Pacific/Kiritimati')
				->and(date_default_timezone_get())->toBe('America/New_York')
				->and($GLOBALS['__test_zone_calls'])->toBe(['system', 'browser'])
				->and(flowview_dashboard_log_events($file, $now - 86400)['events'][0]['first'])->toBe($now - 120);
		} finally {
			unset($GLOBALS['__test_system_tz'], $GLOBALS['__test_browser_tz']);
			date_default_timezone_set($request);
			unlink($file);
		}
	});

	it('reads only the end of a large log, from the first whole line, and says when that end is not the whole day', function () use ($log) {
		$now  = time();
		$line = date('Y-m-d H:i:s', $now - 60) . ' - FLOWVIEW ERROR: Unable to query Databases';
		$file = $log([str_repeat('x', FLOWVIEW_DASHBOARD_LOG_BYTES), $line]);
		$read = flowview_dashboard_log_events($file, $now - 86400);

		expect($read['events'])->toHaveCount(1)
			->and($read['partial'])->toBeTrue()
			->and($read['oldest'])->toBe($now - 60);

		$GLOBALS['__test_config']['path_cactilog'] = $file;
		$GLOBALS['__test_realm_admin']             = true;
		fv_dash_tables([]);

		expect(flowview_dashboard_card_events(false)['body'])->toContain('Only the last 4.0 MB of the Cacti log were read, back to ' . date('Y-m-d H:i:s', $now - 60));

		unlink($file);

		// the end read reaches back past the day asked for
		$file = $log([str_repeat('x', FLOWVIEW_DASHBOARD_LOG_BYTES), date('Y-m-d H:i:s', $now - 90000) . ' - SYSTEM STATS: x', $line]);

		expect(flowview_dashboard_log_events($file, $now - 86400)['partial'])->toBeFalse();

		unlink($file);
	});
});

describe('the Dashboard following the Cacti theme', function () {
	$root = dirname(__DIR__, 2);

	it('loads its stylesheet and the one of the theme, and keeps its cards inside .flowviewDash', function () {
		$GLOBALS['__test_theme'] = 'deepness';
		fv_dash_tables([]);

		ob_start();
		flowview_dashboard();
		$html = ob_get_clean();

		unset($GLOBALS['__test_theme']);

		expect($html)->toContain('plugins/flowview/css/dashboard.css')->toContain('plugins/flowview/css/deepness.css')
			->toMatch('/<div class="flowviewDash"><div class="ccToolbar">.*<\\/div><div id="flowview_dashboard" class="ccGrid"/s');
	});

	// the themes Cacti develop publishes, include/themes/
	it('has a stylesheet for every published theme that sets the card surfaces and status colours', function ($theme) use ($root) {
		$css = (string) @file_get_contents($root . '/css/' . $theme . '.css');

		expect($css)->toContain('.flowviewDash,')->toContain('#flowview_dashboard_dialog,')->toContain('.fvPills {');

		foreach (['--cc-card', '--cc-text', '--cc-border', '--cc-header-bg', '--cc-header-fg', '--fv-up-fg', '--fv-warn-fg', '--fv-down-fg', '--fv-none-fg', '--fv-up-wash', '--fv-warn-wash', '--fv-down-wash'] as $variable) {
			expect($css)->toContain($variable . ':');
		}
	})->with(['cacti', 'dark', 'deepness', 'emerald', 'midwinter', 'modern', 'paper-plane', 'paw', 'raspberry', 'sunrise']);
});

// a row of plugin_flowview_irr_imports as the database returns it
function fv_irr_import(array $values = []): array {
	return $values + [
		'source'       => 'radb',
		'serial'       => '7',
		'status'       => 'ok',
		'message'      => '',
		'last_check'   => time() - 60,
		'last_current' => time() - 60,
		'last_import'  => time() - 60,
		'duration'     => 7.5,
		'records'      => 100,
		'new_records'  => 1,
		'updated'      => 2,
		'removed'      => 3,
		'undated'      => 0,
		'too_long'     => 0,
		'unknown'      => 0,
		'tables'       => '{"route":100}',
	];
}

describe('the Internet Routing Registry cards', function () {
	beforeEach(function () {
		$GLOBALS['__test_config']['flowview_download_irr'] = 'on';
	});

	it('reads the record of every registry imported, with those never checked as null', function () {
		fv_dash_tables(['plugin_flowview_irr_imports']);
		plugin_test_queue_db_result('db_fetch_assoc', [fv_irr_import(), fv_irr_import(['source' => 'wcgdb'])]);

		$imports = flowview_dashboard_irr_imports();
		$sources = array_keys(flowview_irr_databases());

		sort($sources);

		expect(array_keys($imports))->toBe($sources)
			->and($imports['radb']['serial'])->toBe('7')
			->and($imports['ripe'])->toBeNull()
			->and($imports)->not->toHaveKey('wcgdb');

		flowview_dashboard_reset();
		fv_dash_tables([]);

		expect(flowview_dashboard_irr_imports())->toBeNull();
	});

	it('shows each registry with its status, the failing and stale first', function () {
		$GLOBALS['flowview_dashboard_cache']['irr_imports'] = [
			'afrinic' => null,
			'altdb'   => fv_irr_import(['source' => 'altdb', 'status' => 'unchanged', 'duration' => 125]),
			'apnic'   => fv_irr_import(['source' => 'apnic', 'status' => 'counted', 'last_check' => 0, 'last_current' => 0, 'last_import' => 0, 'too_long' => null]),
			'idnic'   => fv_irr_import(['source' => 'idnic', 'status' => 'unreachable', 'message' => "Couldn't connect to server"]),
			'radb'    => fv_irr_import(['duration' => 7200]),
			'ripe'    => fv_irr_import(['source' => 'ripe', 'last_current' => time() - 8 * 86400, 'last_import' => time() - 8 * 86400]),
			'tc'      => fv_irr_import(['source' => 'tc', 'status' => 'failed', 'message' => 'Unable to import tc.db.gz']),
		];

		$card = flowview_dashboard_card_irr_collection(false);
		$body = $card['body'];

		expect($card['state'])->toBe('down')
			->and($body)->toContain('<span class="ccTileValue">7</span><span class="ccTileLabel">Registries</span>')
			->toContain('<span class="ccTileValue">2</span><span class="ccTileLabel">Current</span>')
			->toContain('<span class="ccTileValue">2</span><span class="ccTileLabel">Failing</span>')
			->toContain('<span class="ccTileValue">1</span><span class="ccTileLabel">Stale</span>')
			->toContain('Couldn&apos;t connect to server')->toContain('It has not been confirmed current for 8 days.')
			->toContain('+1 / 2 / -3')->toContain('7.5 sec')->toContain('2.1 min')->toContain('2.0 hours')
			->and(strpos($body, 'IDNIC'))->toBeLessThan(strpos($body, 'TC<'))
			->and(strpos($body, 'TC<'))->toBeLessThan(strpos($body, 'RIPE'))
			->and(strpos($body, 'RIPE'))->toBeLessThan(strpos($body, 'AFRINIC'))
			->and(strpos($body, 'APNIC'))->toBeLessThan(strpos($body, 'ALTDB'))
			->and($body)->toContain('>Not Checked<')->toContain('>Counted<')->toContain('>Current<')->toContain('>Imported<')
			->not->toContain('Download IRR Databases is off');

		// loaded by hand, so nothing is due
		$GLOBALS['__test_config']['flowview_download_irr'] = '';

		$card = flowview_dashboard_card_irr_collection(false, ['lines' => 5, 'tiles' => 4]);

		expect($card['state'])->toBe('none')
			->and($card['body'])->toContain('Download IRR Databases is off')->toContain('more');
	});

	it('says when the registries are not imported, or not yet', function () {
		$GLOBALS['flowview_dashboard_cache']['irr_imports'] = null;
		$GLOBALS['flowview_dashboard_cache']['tables']      = [];

		foreach (['irr_collection', 'irr_quality', 'irr_size'] as $card) {
			expect(call_user_func('flowview_dashboard_card_' . $card, false)['body'])->toContain('Registry import information is not available yet');
		}

		$GLOBALS['__test_config']['flowview_download_irr']  = '';
		$GLOBALS['flowview_dashboard_cache']['irr_imports'] = ['radb' => null];

		expect(flowview_dashboard_card_irr_collection(false)['body'])->toContain('The Internet Routing Registries are not downloaded.')
			->and(flowview_dashboard_card_irr_quality(false)['body'])->toContain('The Internet Routing Registries are not downloaded.');

		$GLOBALS['flowview_dashboard_cache']['tables'] = null;

		expect(flowview_dashboard_card_irr_size(false)['body'])->toContain('Table information is not available yet');
	});

	it('shows what is wrong with the records of each registry, the values cut short first', function () {
		$GLOBALS['flowview_dashboard_cache']['irr_imports'] = [
			'afrinic' => null,
			'apnic'   => fv_irr_import(['source' => 'apnic', 'status' => 'counted', 'records' => 20, 'undated' => 0, 'too_long' => null, 'unknown' => null]),
			'radb'    => fv_irr_import(['undated' => 10, 'too_long' => 2, 'unknown' => 5]),
			'ripe'    => fv_irr_import(['source' => 'ripe', 'records' => 50, 'undated' => 50]),
			'tc'      => fv_irr_import(['source' => 'tc', 'records' => 0]),
		];

		$card = flowview_dashboard_card_irr_quality(false);
		$body = $card['body'];

		expect($card['state'])->toBe('warn')
			->and($body)->toContain('<span class="ccTileValue">35.3%</span><span class="ccTileLabel">Undated</span>')
			->toContain('<span class="ccTileValue">2</span><span class="ccTileLabel">Values Cut Short</span>')
			->toContain('<span class="ccTileValue">1</span><span class="ccTileLabel">Not Measured</span>')
			->toContain('100.0%')->toContain('<td class="right">-</td>')->not->toContain('AFRINIC')->not->toContain('TC<')
			->and(strpos($body, 'RADB'))->toBeLessThan(strpos($body, 'RIPE'))
			->and(strpos($body, 'RIPE'))->toBeLessThan(strpos($body, 'APNIC'));

		unset($GLOBALS['flowview_dashboard_cache']['irr_imports']['radb']);

		expect(flowview_dashboard_card_irr_quality(false)['state'])->toBe('up');
	});

	it('shares the size of each table out to the registries by their records in it', function () {
		fv_dash_tables([
			'plugin_flowview_irr_route'   => fv_dash_table('plugin_flowview_irr_route', 4, 600, 400),
			'plugin_flowview_irr_inetnum' => fv_dash_table('plugin_flowview_irr_inetnum', 10, 2000, 1000),
			'plugin_flowview_irr_as_set'  => fv_dash_table('plugin_flowview_irr_as_set', 5, 100, 0),
		]);

		$GLOBALS['flowview_dashboard_cache']['irr_imports'] = [
			'afrinic' => null,
			'radb'    => fv_irr_import(['records' => 3, 'tables' => '{"route":3}']),
			'ripe'    => fv_irr_import(['source' => 'ripe', 'records' => 11, 'tables' => '{"route":1,"inetnum":10}']),
		];

		$card = flowview_dashboard_card_irr_size(false);
		$body = $card['body'];

		// RIPE: 1 of the 4 routes and every inetnum; the as-set table is not shared out, as no registry counted its records
		expect($card['state'])->toBe('none')
			->and($body)->toContain('RIPE (11)')->toContain('3.2 KB')->toContain('RADB (3)')->toContain('750 B')
			->toContain('<span class="ccTileValue">4.0 KB</span><span class="ccTileLabel">Registry Tables</span>')
			->toContain('<span class="ccTileValue">14</span><span class="ccTileLabel">Records</span>')
			->toContain('<td class="left">as-set</td><td class="right">5</td>')
			->and(strpos($body, 'RIPE (11)'))->toBeLessThan(strpos($body, 'RADB (3)'))
			->and(strpos($body, '>inetnum<'))->toBeLessThan(strpos($body, '>route<'));
	});
});
