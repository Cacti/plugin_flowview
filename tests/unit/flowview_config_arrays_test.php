<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for flowview_config_arrays() in setup.php - wires up the
 * plugin's menu entries. It also calls plugin_flowview_check_upgrade() at
 * the end, so PHP_SELF is set to a page outside that function's guard
 * list to keep it from touching lib/poller.php or the flowview database
 * connection.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	plugin_test_reset();
	$_SERVER['PHP_SELF'] = '/graphs.php';
	$GLOBALS['menu'] = array('Import/Export' => array());
});

it('adds the FlowView menu entries under Import/Export', function () {
	global $menu;

	flowview_config_arrays();

	expect($menu)->toHaveKey('FlowView');
	expect($menu['FlowView'])->toHaveKey('plugins/flowview/flowview_devices.php');
	expect($menu['FlowView'])->toHaveKey('plugins/flowview/flowview_filters.php');
	expect($menu['FlowView'])->toHaveKey('plugins/flowview/flowview_schedules.php');
	expect($menu['FlowView'])->toHaveKey('plugins/flowview/flowview_databases.php');
});

it('takes the Query Service token in a password field, which Cacti saves unchanged when it is left alone', function () {
	global $config, $settings;

	// the test bootstrap declares the rest of what lib/reports.php of Cacti does
	$base = sys_get_temp_dir() . '/flowview-settings-' . getmypid();
	mkdir($base . '/lib', 0700, true);
	file_put_contents($base . '/lib/reports.php', '<?php function reports_get_format_files() { return []; }');

	$kept     = [$config, $settings];
	$config   = ['base_path' => $base, 'poller_id' => 1] + $config;
	$settings = ['poller' => ['reports_concurrent' => []], 'mail' => []];

	try {
		flowview_config_settings();

		$field = $settings['flowview']['flowview_query_service_token'];
	} finally {
		[$config, $settings] = $kept;

		unlink($base . '/lib/reports.php');
		rmdir($base . '/lib');
		rmdir($base);
	}

	expect($field['method'])->toBe('textbox_password')
		->and($field['default'])->toBe('');
});
