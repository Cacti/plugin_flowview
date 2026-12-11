<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The Intropage integration (includes/intropage.php): the panel definitions
 * within Intropage's registration limits, the hash checked sync, the alarm of
 * each card severity and the fallback for a card too large to keep.  The
 * Intropage registration API is stubbed, recording what it is given.
 */

if (!function_exists('api_user_realm_auth')) {
	function api_user_realm_auth($file) {
		return !empty($GLOBALS['__test_realm_admin']);
	}
}

if (!function_exists('intropage_register_panel')) {
	function intropage_register_panel(array $panel) {
		$GLOBALS['__test_intropage']['registered'][] = $panel['panel_id'];

		return $GLOBALS['__test_intropage']['result'] ?? true;
	}
}

if (!function_exists('intropage_get_panel_registrations')) {
	function intropage_get_panel_registrations(string $plugin = ''): array {
		return array_map(fn ($id) => ['panel_id' => $id, 'plugin' => $plugin], $GLOBALS['__test_intropage']['existing'] ?? []);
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
	return sha1((string) json_encode(flowview_intropage_panels()) . '|' . flowview_intropage_version());
}

it('defines one system panel per Dashboard card within the registration limits', function () {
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
			->and($panel['level'])->toBe(0)
			->and($panel['request_vars'])->toBe([])
			->and($panel['include_file'])->toBe('plugins/flowview/includes/intropage.php');

		expect(function_exists($panel['update_func']))->toBeTrue();
	}
});

it('maps each card span and height to the Intropage panel size', function () {
	$panels = array_column(flowview_intropage_panels(), null, 'panel_id');

	expect($panels['flowview_fleet_events']['width'])->toBe('full-panel')
		->and($panels['flowview_fleet_events']['height'])->toBe('double')
		->and($panels['flowview_fleet_rates']['width'])->toBe('half-panel')
		->and($panels['flowview_fleet_rates']['height'])->toBe('normal')
		->and($panels['flowview_fleet_partitions']['height'])->toBe('double')
		->and(flowview_intropage_width(2))->toBe('quarter-panel')
		->and(flowview_intropage_width(5))->toBe('half-panel')
		->and(flowview_intropage_width(6))->toBe('full-panel');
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

it('keeps a card that fits and replaces one too large for Intropage with a notice', function () {
	$small = str_repeat('a', FLOWVIEW_INTROPAGE_MAX_BYTES);
	$large = str_repeat('a', FLOWVIEW_INTROPAGE_MAX_BYTES + 1);

	expect(flowview_intropage_fit($small))->toBe($small)
		->and(flowview_intropage_fit($large))->toContain('flowview.php?action=dashboard')
		->and(strlen(flowview_intropage_fit($large)))->toBeLessThan(1000);
});

it('renders an unknown panel as a grey notice', function () {
	$result = flowview_intropage_render('flowview_fleet_retired');

	expect($result['alarm'])->toBe('grey')
		->and($result['data'])->toContain('ccEmpty');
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
		->and($result['data'])->toContain('Showing the first 25 of 900 templates.')
		->and($result['data'])->not->toContain('ccCardHeader')
		->and(plugin_test_db_calls('db_fetch_assoc', 'plugin_flowview_device_templates')[0]['sql'])->toContain('LIMIT 25')
		->and(flowview_dashboard_template_rows())->toBe(200);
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
