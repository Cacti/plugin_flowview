<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The Intropage integration (includes/intropage.php): the panel definitions
 * within Intropage's registration limits, the hash checked sync, the alarm of
 * each card severity and the fallback for a card too large to keep.  The
 * Intropage registration API is stubbed, recording what it is given.
 */

if (!function_exists('api_user_realm_auth')) {
	function api_user_realm_auth($file = '') {
		return !empty($GLOBALS['__test_realm_admin']);
	}
}

if (!function_exists('save_panel_result')) {
	function save_panel_result(array $panel, int $user_id = 0): void {
		$GLOBALS['__test_saved_panels'][] = ['panel' => $panel, 'user_id' => $user_id];
	}
}

if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id($db_conn = false) {
		return plugin_test_db_result('db_fetch_insert_id', 0);
	}
}

if (!function_exists('intropage_register_panel')) {
	function intropage_register_panel(array $panel) {
		$GLOBALS['__test_intropage']['registered'][] = $panel['panel_id'];
		$GLOBALS['__test_intropage']['enabled'][$panel['panel_id']] = $panel['enabled'];

		return $GLOBALS['__test_intropage']['result'] ?? true;
	}
}

if (!function_exists('intropage_get_panel_registrations')) {
	function intropage_get_panel_registrations(string $plugin = ''): array {
		return array_map(fn ($id) => ['panel_id' => $id, 'plugin' => $plugin, 'enabled' => in_array($id, $GLOBALS['__test_intropage']['disabled'] ?? [], true) ? 0 : 1, 'level' => $GLOBALS['__test_intropage']['level'] ?? 1], $GLOBALS['__test_intropage']['existing'] ?? []);
	}
}

if (!function_exists('intropage_unregister_panel')) {
	function intropage_unregister_panel(string $panel_id): bool {
		$GLOBALS['__test_intropage']['unregistered'][] = $panel_id;

		return true;
	}
}

if (!function_exists('intropage_unregister_plugin_panels')) {
	function intropage_unregister_plugin_panels(string $plugin): int {
		$GLOBALS['__test_intropage']['unregistered_plugin'][] = $plugin;

		return 0;
	}
}

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/setup.php';
	require_once dirname(__DIR__, 2) . '/includes/intropage.php';
});

beforeEach(function () {
	plugin_test_reset();
	flowview_dashboard_reset();

	$GLOBALS['__test_intropage']    = [];
	$GLOBALS['__test_realm_admin'] = false;
	$GLOBALS['__test_cacti_log']   = [];
});

/* the hash the sync keeps for the current definitions */
function fv_intropage_hash(): string {
	return hash('sha256', (string) json_encode(flowview_intropage_panels()) . '|' . flowview_intropage_version());
}

it('defines one user panel per Dashboard card within the registration limits', function () {
	$panels = flowview_intropage_panels();
	$ids    = array_column($panels, 'panel_id');

	expect($panels)->toHaveCount(cacti_sizeof(flowview_dashboard_available_cards()));
	expect(array_unique($ids))->toHaveCount(cacti_sizeof($ids));

	foreach ($panels as $panel) {
		expect($panel['panel_id'])->toMatch('/^[a-z0-9_]{1,50}$/')
			->and(is_numeric($panel['panel_id']))->toBeFalse()
			->and(strlen($panel['name']))->toBeLessThanOrEqual(30)
			->and(strlen($panel['description']))->toBeGreaterThan(0)->toBeLessThanOrEqual(200)
			->and(strlen($panel['class']))->toBeLessThanOrEqual(30)
			->and(strlen($panel['update_func']))->toBeLessThanOrEqual(30)
			->and(strlen($panel['width']))->toBeLessThanOrEqual(20)
			->and($panel['level'])->toBe(1)
			->and($panel['request_vars'])->toBe([])
			->and($panel['include_file'])->toBe('plugins/flowview/includes/intropage.php');

		expect(function_exists($panel['update_func']))->toBeTrue();
	}
});

it('makes only the Listeners, Templates and IRR Collection panels two columns wide, and every panel of the normal height', function () {
	$GLOBALS['__test_config']['flowview_download_irr'] = 'on';

	$widths = array_column(flowview_intropage_panels(), 'width', 'panel_id');
	$panels = array_column(flowview_intropage_panels(), null, 'panel_id');

	expect(array_keys(array_filter($widths, fn ($width) => $width !== 'quarter-panel')))->toBe(['flowview_fleet_listeners', 'flowview_fleet_templates', 'flowview_fleet_irr_collection'])
		->and($widths['flowview_fleet_listeners'])->toBe('half-panel')
		->and($widths['flowview_fleet_templates'])->toBe('half-panel')
		->and($widths['flowview_fleet_events'])->toBe('quarter-panel')
		->and(array_unique(array_column($panels, 'height')))->toBe(['normal']);
});

it('maps a panel id back to its card and rejects ids that are not FlowView cards', function () {
	expect(flowview_intropage_card_key('flowview_fleet_templates'))->toBe('templates')
		->and(flowview_intropage_card_key('flowview_fleet_nope'))->toBe('')
		->and(flowview_intropage_card_key('templates'))->toBe('');
});

it('registers every panel and keeps the hash when forced', function () {
	$GLOBALS['__test_config']['flowview_intropage_sync'] = fv_intropage_hash();
	$GLOBALS['__test_intropage']['existing']             = array_column(flowview_intropage_panels(), 'panel_id');

	flowview_intropage_sync(true);

	expect($GLOBALS['__test_intropage']['registered'])->toBe(array_column(flowview_intropage_panels(), 'panel_id'))
		->and($GLOBALS['__test_config']['flowview_intropage_sync'])->toBe(fv_intropage_hash());
});

it('skips the sync while the definitions and the registrations are unchanged', function () {
	$GLOBALS['__test_config']['flowview_intropage_sync'] = fv_intropage_hash();
	$GLOBALS['__test_intropage']['existing']             = array_column(flowview_intropage_panels(), 'panel_id');

	flowview_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'] ?? [])->toBe([]);
});

it('syncs again when Intropage lost a registration or the hash changed', function () {
	$ids = array_column(flowview_intropage_panels(), 'panel_id');

	$GLOBALS['__test_config']['flowview_intropage_sync'] = fv_intropage_hash();
	$GLOBALS['__test_intropage']['existing']             = array_slice($ids, 1);

	flowview_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(cacti_sizeof($ids));

	$GLOBALS['__test_intropage']['registered']           = [];
	$GLOBALS['__test_config']['flowview_intropage_sync'] = 'stale';
	$GLOBALS['__test_intropage']['existing']             = $ids;

	flowview_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(cacti_sizeof($ids))
		->and($GLOBALS['__test_config']['flowview_intropage_sync'])->toBe(fv_intropage_hash());
});

it('syncs again when a retired panel takes the place of a missing one, though the count is the same', function () {
	$ids = array_column(flowview_intropage_panels(), 'panel_id');

	$GLOBALS['__test_config']['flowview_intropage_sync'] = fv_intropage_hash();
	$GLOBALS['__test_intropage']['existing']             = array_merge(array_slice($ids, 1), ['flowview_fleet_retired']);

	flowview_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'])->toBe($ids)
		->and($GLOBALS['__test_intropage']['unregistered'])->toBe(['flowview_fleet_retired']);
});

it('keeps a panel an administrator disabled in Intropage disabled when it registers it again', function () {
	$ids = array_column(flowview_intropage_panels(), 'panel_id');

	$GLOBALS['__test_intropage']['existing'] = array_slice($ids, 0, 3);
	$GLOBALS['__test_intropage']['disabled'] = [$ids[1]];

	flowview_intropage_sync(true);

	expect($GLOBALS['__test_intropage']['enabled'][$ids[0]])->toBeTrue()
		->and($GLOBALS['__test_intropage']['enabled'][$ids[1]])->toBeFalse()
		->and($GLOBALS['__test_intropage']['enabled'][$ids[5]])->toBeTrue();
});

it('defines the IRR panels only while the registries are downloaded, so turning that off unregisters them', function () {
	$GLOBALS['__test_config']['flowview_download_irr'] = 'on';

	$ids = array_column(flowview_intropage_panels(), 'panel_id');
	$irr = ['flowview_fleet_irr_collection', 'flowview_fleet_irr_quality', 'flowview_fleet_irr_size'];

	expect(array_values(array_intersect($ids, $irr)))->toBe($irr);

	$GLOBALS['__test_config']['flowview_intropage_sync'] = fv_intropage_hash();
	$GLOBALS['__test_config']['flowview_download_irr']   = '';
	$GLOBALS['__test_intropage']['existing']             = $ids;

	flowview_intropage_sync();

	expect($GLOBALS['__test_intropage']['unregistered'])->toBe($irr)
		->and($GLOBALS['__test_intropage']['registered'])->toBe(array_values(array_diff($ids, $irr)))
		->and(flowview_intropage_card_key('flowview_fleet_irr_size'))->toBe('');
});

it('unregisters a panel no longer defined', function () {
	$GLOBALS['__test_intropage']['existing'] = ['flowview_fleet_events', 'flowview_fleet_retired'];

	flowview_intropage_sync();

	expect($GLOBALS['__test_intropage']['unregistered'])->toBe(['flowview_fleet_retired']);
});

it('logs a failed registration and does not keep the hash', function () {
	$GLOBALS['__test_intropage']['result'] = ["The 'name' must be 30 characters or fewer."];

	flowview_intropage_sync(true);

	expect($GLOBALS['__test_config']['flowview_intropage_sync'] ?? null)->toBeNull()
		->and($GLOBALS['__test_cacti_log'][0])->toContain('flowview_fleet_events')
		->and($GLOBALS['__test_cacti_log'][0])->toContain('30 characters');
});

it('unregisters the plugin panels and forgets the sync hash', function () {
	flowview_intropage_unregister();

	$deletes = plugin_test_db_calls('db_execute_prepared', 'DELETE FROM settings');

	expect($GLOBALS['__test_intropage']['unregistered_plugin'])->toBe(['flowview'])
		->and($deletes)->toHaveCount(1)
		->and($deletes[0]['params'])->toBe(['flowview_intropage_sync']);
});

it('maps each card severity to an Intropage alarm', function (string $state, string $alarm) {
	expect(flowview_intropage_alarm($state))->toBe($alarm);
})->with([
	['down', 'red'],
	['error', 'red'],
	['crit', 'red'],
	['warn', 'yellow'],
	['up', 'green'],
	['ok', 'green'],
	['none', 'grey'],
	['unknown', 'grey'],
]);

it('links the panel stylesheet under the Cacti URL path with the FlowView version', function () {
	$path = $GLOBALS['config']['url_path'];

	$GLOBALS['config']['url_path'] = '/';
	$root = flowview_intropage_css_link();

	$GLOBALS['config']['url_path'] = $path;

	expect(flowview_intropage_version())->toBe(plugin_flowview_version()['version'])->not->toBe('')
		->and(flowview_intropage_css_link())->toBe("<link rel='stylesheet' href='/cacti/plugins/flowview/css/intropage.css?v=" . rawurlencode(flowview_intropage_version()) . "'>")
		->and($root)->toStartWith("<link rel='stylesheet' href='/plugins/flowview/css/intropage.css?v=")
		->and(flowview_intropage_wrap('x'))->toBe(flowview_intropage_css_link() . '<div class="flowviewPanel">x</div>');
});

it('scopes every rule of the panel stylesheet to the panel wrapper', function () {
	$css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__, 2) . '/css/intropage.css'));

	preg_match_all('/([^{}]+)\{/', $css, $matches);

	expect($matches[1])->not->toBeEmpty();

	foreach ($matches[1] as $selectors) {
		foreach (preg_split('/,(?![^(]*\))/', $selectors) as $selector) {
			expect(trim($selector))->toStartWith('.flowviewPanel ');
		}
	}
});

it('keeps a card that fits and replaces one too large for Intropage with a notice', function () {
	$room  = FLOWVIEW_INTROPAGE_MAX_BYTES - strlen(flowview_intropage_wrap(''));
	$small = str_repeat('a', $room);
	$large = str_repeat('a', $room + 1);

	expect(flowview_intropage_fit($small))->toBe($small)
		->and(strlen(flowview_intropage_wrap($small)))->toBe(FLOWVIEW_INTROPAGE_MAX_BYTES)
		->and(flowview_intropage_fit($large))->toContain('flowview.php?action=dashboard')
		->and(strlen(flowview_intropage_fit($large)))->toBeLessThan(1000);
});

it('renders an unknown panel as a grey notice with the one stylesheet link', function () {
	$result = flowview_intropage_render('flowview_fleet_retired');

	expect($result['alarm'])->toBe('grey')
		->and($result['data'])->toContain('ccEmpty')
		->and(substr_count($result['data'], '<link'))->toBe(1)
		->and($result['data'])->toStartWith(flowview_intropage_css_link());
});

it('renders the Templates panel collapsed to fewer templates, then restores the Dashboard limit', function () {
	foreach (['has_app', 'domain_id', 'options'] as $column) {
		$GLOBALS['__test_columns']['plugin_flowview_device_templates'][$column] = true;
	}

	$template = ['device_id' => 1, 'ex_addr' => '192.0.2.1', 'template_id' => 256, 'supported' => 1, 'column_spec' => '[]', 'last_updated' => 0, 'has_app' => 0, 'domain_id' => 0, 'options' => 0];

	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'plugin_flowview_device_templates']]);
	plugin_test_queue_db_result('db_fetch_assoc', array_fill(0, FLOWVIEW_INTROPAGE_TEMPLATE_ROWS, $template));
	plugin_test_queue_db_result('db_fetch_row', ['total' => 900, 'unsupported' => 2]);

	$result = flowview_intropage_render('flowview_fleet_templates');

	expect($result['alarm'])->toBe('yellow')
		->and($result['data'])->not->toContain('Showing the first')
		->and(substr_count($result['data'], '<tr class="even">') + substr_count($result['data'], '<tr class="odd">'))->toBe(3)
		->and($result['data'])->toContain('+897 more')
		->and($result['data'])->toContain('<div class="flowviewPanel">')
		->and(substr_count($result['data'], '<link'))->toBe(1)
		->and($result['data'])->not->toContain('ccCardHeader')
		->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_device_templates')[0]['sql'])->toContain('LIMIT 25')
		->and(flowview_dashboard_template_rows())->toBe(200);

	$GLOBALS['flowview_dashboard_template_rows'] = 7;

	flowview_intropage_card('nope');

	expect(flowview_dashboard_template_rows())->toBe(7);

	unset($GLOBALS['flowview_dashboard_template_rows']);
});

it('renders a card that fails as a grey notice and logs why', function () {
	$template = ['device_id' => 1, 'ex_addr' => ['not text'], 'template_id' => 256, 'supported' => 1, 'column_spec' => '[]', 'last_updated' => 0];

	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'plugin_flowview_device_templates']]);
	plugin_test_queue_db_result('db_fetch_assoc', [$template]);

	$result = flowview_intropage_render('flowview_fleet_templates');

	expect($result['alarm'])->toBe('grey')
		->and($result['data'])->toContain('could not be read')
		->and(substr_count($result['data'], '<link'))->toBe(1)
		->and($GLOBALS['__test_cacti_log'][0])->toContain('flowview_fleet_templates')
		->and(isset($GLOBALS['flowview_dashboard_embed']))->toBeFalse();
});

/* render a panel for a user through Intropage's update_func, as the poller does, and hand back what it saved */
function fv_intropage_update(string $panel_id, int $user_id): array {
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['__test_saved_panels'] = [];

	flowview_intropage_update(['id' => 12, 'panel_id' => $panel_id], $user_id);

	unset($GLOBALS['config']['poller_id']);

	expect($GLOBALS['__test_saved_panels'])->toHaveCount(1)
		->and($GLOBALS['__test_saved_panels'][0]['user_id'])->toBe($user_id)
		->and($GLOBALS['__test_saved_panels'][0]['panel']['id'])->toBe(12);

	return $GLOBALS['__test_saved_panels'][0]['panel'];
}

it('checks the NetFlow User realm of the user, offset as plugin realms are, without a session', function () {
	$GLOBALS['__test_user_realms'] = [5 => [107], 6 => [7]];

	plugin_test_queue_db_result('db_fetch_cell_prepared', '7');
	plugin_test_queue_db_result('db_fetch_cell_prepared', '7');
	plugin_test_queue_db_result('db_fetch_cell_prepared', '7');
	plugin_test_queue_db_result('db_fetch_cell_prepared', '');

	expect(flowview_intropage_realm_allowed(5))->toBeTrue()
		->and(flowview_intropage_realm_allowed(6))->toBeFalse()
		->and(flowview_intropage_realm_allowed(0))->toBeFalse()
		->and(flowview_intropage_realm_allowed(5))->toBeFalse()
		->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM plugin_realms')[0]['params'])->toBe(['flowview', 'flowview.php']);
});

it('shows a user without the NetFlow User realm a grey notice and no FlowView data', function () {
	$GLOBALS['__test_user_realms'] = [5 => []];

	plugin_test_queue_db_result('db_fetch_cell_prepared', '7');

	$panel = fv_intropage_update('flowview_fleet_templates', 5);

	expect($panel['alarm'])->toBe('grey')
		->and($panel['data'])->toStartWith(flowview_intropage_css_link())
		->and($panel['data'])->toContain('You do not have permission to view FlowView.')
		->and($panel['data'])->not->toContain('flowviewDashTable')
		->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_device_templates'))->toBe([]);
});

it('renders the panel for a user with the NetFlow User realm', function () {
	$GLOBALS['__test_user_realms'] = [5 => [107]];

	$template = ['device_id' => 1, 'ex_addr' => '192.0.2.1', 'template_id' => 256, 'supported' => 0, 'column_spec' => '[]', 'last_updated' => 0];

	plugin_test_queue_db_result('db_fetch_cell_prepared', '7');
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['name' => 'plugin_flowview_device_templates']]);
	plugin_test_queue_db_result('db_fetch_assoc', [$template]);

	$panel = fv_intropage_update('flowview_fleet_templates', 5);

	expect($panel['alarm'])->toBe('yellow')
		->and($panel['data'])->toContain('flowviewDashTable')
		->and($panel['data'])->toContain('192.0.2.1')
		->and($panel['data'])->not->toContain('permission');
});

it('says so in a grey panel when the FlowView database can not be reached', function () {
	$GLOBALS['__test_user_realms'] = [5 => [107]];
	$GLOBALS['local_db_cnn_id']    = false;

	plugin_test_queue_db_result('db_fetch_cell_prepared', '7');

	$panel = fv_intropage_update('flowview_fleet_templates', 5);

	unset($GLOBALS['local_db_cnn_id']);

	expect($panel['alarm'])->toBe('grey')
		->and($panel['data'])->toStartWith(flowview_intropage_css_link())
		->and($panel['data'])->toContain('can not be reached');
});

/* the params of each call of a database function whose SQL holds some text */
function fv_intropage_params(string $fn, string $like): array {
	return array_column(plugin_test_db_calls($fn, $like), 'params');
}

/* the shared user 0 row of a former system panel, placed by users 5 and 7, of whom 7 already has a row of their own */
function fv_intropage_queue_shared(): void {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['id' => 31, 'priority' => 40, 'refresh_interval' => 300, 'trend_interval' => 3600, 'height' => 'double']]);
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['id' => 50, 'user_id' => 7]]);
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['user_id' => 5], ['user_id' => 7]]);
	plugin_test_queue_db_result('db_fetch_insert_id', 61);
}

it('moves the dashboard places of a former system panel to rows of each user, then drops the shared row', function () {
	$ids = array_column(flowview_intropage_panels(), 'panel_id');

	$GLOBALS['__test_intropage']['existing']                      = [$ids[0]];
	$GLOBALS['__test_intropage']['level']                         = 0;
	$GLOBALS['__test_columns']['plugin_intropage_panel_data']['height'] = true;

	fv_intropage_queue_shared();

	flowview_intropage_sync(true);

	// user 5 gets a row of their own, due at once, at the height of the shared one; user 7 keeps theirs
	$inserts = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_intropage_panel_data');

	expect($inserts)->toHaveCount(1)
		->and($inserts[0]['sql'])->toContain('trend_interval, height, last_update')
		->and($inserts[0]['params'])->toBe([$ids[0], 5, '', 40, 'grey', 300, 3600, 'double', 301])
		// only the panel id of each place changes, so its dashboard, position and height stay
		->and(fv_intropage_params('db_execute_prepared', 'UPDATE IGNORE plugin_intropage_panel_dashboard'))->toBe([[61, 31, 5], [50, 31, 7]])
		->and(fv_intropage_params('db_execute_prepared', 'DELETE FROM plugin_intropage_panel_dashboard'))->toBe([[31]])
		->and(fv_intropage_params('db_execute_prepared', 'DELETE FROM plugin_intropage_panel_render_cache'))->toBe([[31]])
		->and(fv_intropage_params('db_execute_prepared', 'DELETE FROM plugin_intropage_panel_data'))->toBe([[31]])
		->and($GLOBALS['__test_intropage']['registered'])->toBe($ids);

	// run again, once it is a user panel: nothing more to move
	$GLOBALS['__test_db_calls']           = [];
	$GLOBALS['__test_intropage']['level'] = 1;

	flowview_intropage_sync(true);

	expect(plugin_test_db_calls('db_fetch_assoc_prepared', 'plugin_intropage_panel_data'))->toBe([])
		->and(plugin_test_db_calls('db_execute_prepared', 'plugin_intropage_panel'))->toBe([]);

	// and with no shared row left, moving it again changes nothing
	$GLOBALS['__test_db_calls'] = [];

	flowview_intropage_migrate_system_rows($ids[0]);

	expect(plugin_test_db_calls('db_execute_prepared', 'plugin_intropage_panel'))->toBe([]);
});

it('moves the places of a former system panel on an Intropage without its height column or render cache', function () {
	$GLOBALS['__test_tables']['plugin_intropage_panel_render_cache'] = false;

	fv_intropage_queue_shared();

	flowview_intropage_migrate_system_rows('flowview_fleet_events');

	$inserts = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_intropage_panel_data');

	expect(plugin_test_db_calls('db_fetch_assoc_prepared', 'SELECT id, priority')[0]['sql'])->not->toContain('height')
		->and($inserts[0]['sql'])->toContain('trend_interval, last_update')
		->and($inserts[0]['params'])->toBe(['flowview_fleet_events', 5, '', 40, 'grey', 300, 3600, 301])
		->and(plugin_test_db_calls('db_execute_prepared', 'plugin_intropage_panel_render_cache'))->toBe([])
		->and(fv_intropage_params('db_execute_prepared', 'DELETE FROM plugin_intropage_panel_data'))->toBe([[31]]);
});

it('leaves the panel rows alone on an Intropage without the dashboard tables', function () {
	$GLOBALS['__test_tables']['plugin_intropage_panel_dashboard'] = false;

	flowview_intropage_migrate_system_rows('flowview_fleet_events');

	expect(plugin_test_db_calls('db_fetch_assoc_prepared', 'plugin_intropage'))->toBe([])
		->and(plugin_test_db_calls('db_execute_prepared', 'plugin_intropage'))->toBe([]);
});
it('shows 5 lines a panel without Intropage counting them', function () {
	expect(function_exists('get_panel_lines_count'))->toBeFalse()
		->and(flowview_intropage_lines(['height' => 'double'], 3))->toBe(5);
});

it('counts the lines of a panel as Intropage does, by its height', function () {
	if (!function_exists('get_panel_lines_count')) {
		function get_panel_lines_count(string $height, int $user_id): int {
			$GLOBALS['__test_lines_users'][] = $user_id;

			return 7 * ($height === 'double' ? 2 : ($height === 'triple' ? 3 : 1));
		}
	}

	$GLOBALS['__test_lines_users'] = [];

	expect(flowview_intropage_lines([], 4))->toBe(7)
		->and(flowview_intropage_lines(['height' => 'normal'], 4))->toBe(7)
		->and(flowview_intropage_lines(['height' => 'double'], 4))->toBe(14)
		->and(flowview_intropage_lines(['height' => 'triple'], 4))->toBe(21)
		->and($GLOBALS['__test_lines_users'])->toBe([4, 4, 4, 4]);
});

/* the Table Sizes card of 12 tables, as flowview_dashboard_tables() keeps them */
function fv_intropage_tables(): void {
	$tables = [];

	for ($i = 1; $i <= 12; $i++) {
		$tables['plugin_flowview_t' . $i] = ['name' => 'plugin_flowview_t' . $i, 'engine' => 'InnoDB', 'rows' => $i, 'data_length' => $i * 1000, 'index_length' => 0, 'data_free' => 0];
	}

	$GLOBALS['flowview_dashboard_cache']['tables'] = $tables;
	$GLOBALS['flowview_dashboard_cache']['names']  = array_fill_keys(array_keys($tables), true);
}

/* the data rows of the tables in some HTML */
function fv_intropage_data_rows(string $html): int {
	return substr_count($html, '<tr class="even">') + substr_count($html, '<tr class="odd">');
}

it('fits the Table Sizes card in the lines of a panel, with a "+N more" line, and leaves the Dashboard card whole', function () {
	fv_intropage_tables();

	$full = flowview_dashboard_card_tables(false)['body'];

	// the 4 groups, then the header and 10 rows of the largest tables
	expect(substr_count($full, 'ccDistRow'))->toBe(4)
		->and(fv_intropage_data_rows($full))->toBe(10)
		->and($full)->not->toContain('more</a>');

	fv_intropage_tables();

	// 5 lines: the 4 groups, and the largest tables left out for the "+10 more" line
	$normal = flowview_dashboard_card_tables(false, ['lines' => 5, 'tiles' => 2])['body'];

	expect(substr_count($normal, 'ccDistRow'))->toBe(4)
		->and(fv_intropage_data_rows($normal))->toBe(0)
		->and($normal)->toContain('+10 more')
		->and($normal)->toContain('flowview.php?action=dashboard');

	fv_intropage_tables();

	// 10 lines: the 4 groups, the header, 4 rows and the "+6 more" line
	$double = flowview_dashboard_card_tables(false, ['lines' => 10, 'tiles' => 2])['body'];

	expect(substr_count($double, 'ccDistRow'))->toBe(4)
		->and(fv_intropage_data_rows($double))->toBe(4)
		->and($double)->toContain('+6 more');
});

it('fits the parts of a card body to its lines, leaving out the parts that may go first', function () {
	$rows  = fn (int $count) => array_fill(0, $count, ['x']);
	$table = fn (int $count, int $drop = 0) => flowview_dashboard_table_part(['H'], $rows($count), 'none', $drop);
	$parts = [
		flowview_dashboard_part('<i>tiles</i>', 2, 4, 1),
		$table(8),
		flowview_dashboard_part('<i>note</i>', 1, 1, 2),
	];

	$full = flowview_dashboard_fit($parts, null);

	expect($full)->toBe('<i>tiles</i>' . flowview_dashboard_table(['H'], $rows(8), 'none') . '<i>note</i>');

	// 5 lines: the note goes, the tiles stay, one row and the "+N more" line
	$five = flowview_dashboard_fit($parts, ['lines' => 5]);

	expect($five)->toContain('<i>tiles</i>')->not->toContain('<i>note</i>')
		->and(fv_intropage_data_rows($five))->toBe(1)
		->and($five)->toContain('+8 more');

	// 3 lines: the tiles go too, still one row
	$three = flowview_dashboard_fit($parts, ['lines' => 3]);

	expect($three)->not->toContain('<i>tiles</i>')
		->and(fv_intropage_data_rows($three))->toBe(1)
		->and($three)->toContain('+12 more');

	// everything fits: no line added
	expect(flowview_dashboard_fit([$table(3)], ['lines' => 4]))->toBe(flowview_dashboard_table(['H'], $rows(3), 'none'))
		// what is not even read counts too
		->and(flowview_dashboard_fit([$table(3)], ['lines' => 5, 'hidden' => 20]))->toContain('+20 more')
		// one row however few lines
		->and(fv_intropage_data_rows(flowview_dashboard_fit([$table(3)], ['lines' => 1])))->toBe(1)
		->and(flowview_dashboard_tile_lines(3, ['tiles' => 2]))->toBe(2)
		->and(flowview_dashboard_tile_lines(4, ['tiles' => 4]))->toBe(1)
		->and(flowview_dashboard_text_lines('<p>' . str_repeat('a', 61) . '</p>'))->toBe(2);
});

it('renders the cards as a viewer without the management links or the Cacti log', function () {
	$GLOBALS['__test_realm_admin'] = true;

	expect(flowview_dashboard_is_admin())->toBeTrue()
		->and(flowview_dashboard_can_read_log())->toBeTrue();

	$GLOBALS['flowview_dashboard_embed'] = true;

	expect(flowview_dashboard_is_admin())->toBeFalse()
		->and(flowview_dashboard_can_read_log())->toBeFalse();

	unset($GLOBALS['flowview_dashboard_embed']);

	expect(flowview_intropage_card('nope'))->toBeNull()
		->and(isset($GLOBALS['flowview_dashboard_embed']))->toBeFalse();
});
