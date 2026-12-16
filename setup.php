<?php

/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Reports whether the running PHP meets this plugin's minimum, which INFO
 * declares as `php`. Cacti reads no PHP requirement from INFO, so
 * plugin_flowview_install(), plugin_flowview_upgrade() and
 * plugin_flowview_check_config() enforce it: Cacti leaves a plugin whose
 * install returns false with its hooks disabled and refuses to enable one
 * whose check_config returns false. The includes use the `never` return type,
 * which PHP 8.1 introduced. The supported runtime floor is PHP 8.2.
 *
 * @param int|null $version_id A PHP_VERSION_ID to test; null tests the
 *                             running interpreter.
 *
 * @return bool True when the PHP version is supported.
 */
function flowview_php_supported(?int $version_id = null): bool {
	return ($version_id ?? PHP_VERSION_ID) >= 80200;
}

/**
 * Builds the message logged when the PHP version is not supported.
 *
 * @param int|null $version_id A PHP_VERSION_ID to describe; null describes
 *                             the running interpreter.
 *
 * @return string The translated message naming the required and the running
 *                version.
 */
function flowview_php_unsupported_message(?int $version_id = null): string {
	$version_id ??= PHP_VERSION_ID;

	return __('ERROR: Flowview requires PHP %s or later; this server runs PHP %s. Upgrade PHP before installing or enabling the plugin.', '8.2', sprintf('%d.%d.%d', intdiv($version_id, 10000), intdiv($version_id % 10000, 100), $version_id % 100), 'flowview');
}

/**
 * Report an unsupported interpreter before starting plugin work.
 *
 * @param int|null $php_version_id PHP_VERSION_ID override for tests.
 *
 * @return bool Whether this interpreter can run the plugin.
 */
function flowview_check_php_version(?int $php_version_id = null): bool {
	if (!flowview_php_supported($php_version_id)) {
		$message = flowview_php_unsupported_message($php_version_id);
		cacti_log($message, true, 'FLOWVIEW');

		if (PHP_SAPI !== 'cli') {
			raise_message('flowview_php_version', $message, MESSAGE_LEVEL_ERROR);
		}

		return false;
	}

	return true;
}

// includes/nbar_common.php does not parse before PHP 8.0, so on an older PHP it
// stays unloaded and this file can still report the requirement. PHP 8.0 can
// still load it, so a site already running Flowview on 8.0 keeps its hooks working.
if (PHP_VERSION_ID >= 80000) {
	require_once(__DIR__ . '/includes/nbar_common.php');
}

/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string
 */
function plugin_flowview_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

if (!function_exists('flowview_exit')) {
	/**
	 * Ends the request, with the exit status given.  The places in
	 * includes/functions.php that end a request do it through here, so the
	 * unit tests can stand in for it and see the request end instead of ending.
	 *
	 * @param int $status
	 *
	 * @return void
	 */
	function flowview_exit(int $status = 0): void {
		exit($status);
	}
}

/**
 * Escape an HTML attribute on supported Cacti 1.2 and newer installations.
 *
 * @param mixed $value Attribute value.
 *
 * @return string Escaped attribute value.
 */
function plugin_flowview_escape_attr(mixed $value): string {
	if (function_exists('html_escape_attr')) {
		return html_escape_attr($value);
	}

	return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Registers the plugin's hooks and realms and creates its tables. Refuses, and
 * registers nothing, on a PHP older than the plugin's minimum.
 *
 * @param int|null $php_version_id A PHP_VERSION_ID to test instead of the
 *                                 running interpreter's; for tests.
 *
 * @return bool False when the PHP version is not supported; otherwise true.
 */
function plugin_flowview_install(?int $php_version_id = null): bool {
	if (!flowview_check_php_version($php_version_id)) {
		return false;
	}

	// Setup core hooks for just about every plugin
	api_plugin_register_hook('flowview', 'config_arrays',          'flowview_config_arrays',          'setup.php');
	api_plugin_register_hook('flowview', 'draw_navigation_text',   'flowview_draw_navigation_text',   'setup.php');
	api_plugin_register_hook('flowview', 'config_settings',        'flowview_config_settings',        'setup.php');
	api_plugin_register_hook('flowview', 'poller_bottom',          'flowview_poller_bottom',          'setup.php');
	api_plugin_register_hook('flowview', 'top_header_tabs',        'flowview_show_tab',               'setup.php');
	api_plugin_register_hook('flowview', 'top_graph_header_tabs',  'flowview_show_tab',               'setup.php');

	// Allow the injection of CSS and other components
	api_plugin_register_hook('flowview', 'page_head',              'flowview_page_head',              'setup.php');

	// Allow the flow-capture service to be restart after a key change in settings
	api_plugin_register_hook('flowview', 'global_settings_update', 'flowview_global_settings_update', 'setup.php');

	// Setup buttons on Graph Pages
	api_plugin_register_hook('flowview', 'graph_buttons',            'flowview_graph_button', 'setup.php');
	api_plugin_register_hook('flowview', 'graph_buttons_thumbnails', 'flowview_graph_button', 'setup.php');

	// Setup permissions to Flowview Components
	api_plugin_register_realm('flowview', 'flowview.php', __('NetFlow User', 'flowview'), 1);
	api_plugin_register_realm('flowview', 'flowview_devices.php,flowview_schedules.php,flowview_filters.php,flowview_databases.php', __('NetFlow Admin', 'flowview'), 1);

	flowview_determine_config();

	if (defined('FLOWVIEW_CONFIG')) {
		include(FLOWVIEW_CONFIG);
	} else {
		raise_message('flowview_info', __('Please rename either your config.php.dist or config_local.php.dist files in the flowview directory, and change setup your database before installing.', 'flowview'), MESSAGE_LEVEL_ERROR);
		return false;
	}

	flowview_setup_table();

	include_once(__DIR__ . '/includes/intropage.php');

	flowview_intropage_sync(true);

	return true;
}

/**
 * @return void
 */
function plugin_flowview_uninstall(): void {
	include_once(__DIR__ . '/includes/intropage.php');

	flowview_intropage_unregister();

	flowview_connect();

	$tables = array_rekey(
		flowview_db_fetch_assoc('SELECT TABLE_NAME
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND (TABLE_NAME LIKE "plugin_flowview%" OR TABLE_NAME LIKE "parallel_database%")'),
		'TABLE_NAME', 'TABLE_NAME'
	);

	flowview_drop_table($tables);
}

/**
 * Cacti checks this hook before enabling the plugin. Refuses (false) and logs
 * why when the PHP version is not supported.
 *
 * @param int|null $php_version_id A PHP_VERSION_ID to test instead of the
 *                                 running interpreter's; for tests.
 *
 * @return bool False when the PHP version is not supported or the plugin is
 *              not configured; otherwise true.
 */
function plugin_flowview_check_config(?int $php_version_id = null): bool {
	if (!flowview_check_php_version($php_version_id)) {
		return false;
	}

	// Here we will check to ensure everything is configured
	if (!file_exists(dirname(__FILE__) . '/config_local.php') && !file_exists(dirname(__FILE__) . '/config.php')) {
		raise_message('flowview_info', __('Please rename either your config.php.dist or config_local.php.dist files in the flowview directory, and change setup your database before installing.', 'flowview'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	if (api_plugin_installed('flowview')) {
		plugin_flowview_check_upgrade();
	}

	return true;
}

/**
 * Runs any pending upgrade. Refuses (false) and logs why when the PHP version
 * is not supported.
 *
 * @param int|null $php_version_id A PHP_VERSION_ID to test instead of the
 *                                 running interpreter's; for tests.
 *
 * @return bool Always false.
 */
function plugin_flowview_upgrade(?int $php_version_id = null): bool {
	if (!flowview_check_php_version($php_version_id)) {
		return false;
	}

	// Here we will upgrade to the newest version
	plugin_flowview_check_upgrade();
	return false;
}

/**
 * Check for schema changes from both lifecycle hooks and ordinary page loads.
 *
 * @param bool $force Force the upgrade even when the version is unchanged.
 * @param int|null $php_version_id PHP_VERSION_ID override for tests.
 *
 * @return void
 */
function plugin_flowview_check_upgrade(bool $force = false, ?int $php_version_id = null): void {
	global $config;

	$files = ['plugins.php', 'flowview.php', 'index.php'];
	if (isset($_SERVER['PHP_SELF']) && !in_array(basename($_SERVER['PHP_SELF']), $files)) {
		return;
	}

	if (!flowview_check_php_version($php_version_id)) {
		return;
	}

	/**
	 * Without config.php or config_local.php flowview_connect() falls back to
	 * the Cacti database and cli/upgrade.php refuses to run, so tell the
	 * administrator once rather than launching a CLI that only logs an error.
	 */
	flowview_determine_config();

	if (!defined('FLOWVIEW_CONFIG')) {
		raise_message('flowview_config', __('The Flowview upgrade can not run because neither config.php nor config_local.php exists in the Flowview plugin directory.  Restore the file from your previous installation, or create it from config.php.dist.', 'flowview'), MESSAGE_LEVEL_ERROR);

		return;
	}

	include_once($config['base_path'] . '/lib/poller.php');

	flowview_connect();

	$info    = plugin_flowview_version();
	$current = $info['version'];

	$old = db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?', array('flowview'));

	if ($current != $old || $force || (int) read_config_option('flowview_nbar_schema_version') < FLOWVIEW_NBAR_SCHEMA_VERSION) {
		flowview_launch_background_upgrade($force);
	}
}

/**
 * Launches the background upgrade CLI (cli/upgrade.php) once and raises a
 * single operator notice while it runs, rather than relaunching it and
 * re-raising the notice on every page load. The CLI's register_process_start()
 * is the authoritative double-run guard; this only avoids a needless relaunch
 * and keeps the notice from repeating. The CLI records the new plugin version
 * and clears the notice flag when it finishes, which stops this hook from
 * relaunching it.
 *
 * A launch is reserved for five minutes in a setting rather than registered as
 * a process: the registry signals a registered process that outlives its
 * timeout, and the process here is a web worker that lives on to serve other
 * requests.  A CLI that never starts only delays the next launch.
 *
 * @param bool $force Launch even when an upgrade run is already registered.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to locate the
 *                       CLI script.
 */
function flowview_launch_background_upgrade(bool $force = false): void {
	global $config;

	// Persist the notice flag before spawning the CLI, and raise the notice
	// only once. A fast-finishing child clears this flag when it completes;
	// writing it here first keeps this request from overwriting that completion
	// write, which would leave the next upgrade without its operator notice.
	if (read_config_option('flowview_db_upgrade_notified', true) != 'on') {
		set_config_option('flowview_db_upgrade_notified', 'on');

		raise_message('flowview_upgrade', __('Please be advised the Flowview plugins Tables are being upgraded in the background.  This may take some time. Check the Cacti log for more information', 'flowview'), MESSAGE_LEVEL_INFO);
	}

	if ($force || !flowview_background_upgrade_running()) {
		$php_binary = read_config_option('path_php_binary');

		if ($php_binary != '' && ($force || (int) read_config_option('flowview_upgrade_launched', true) < time() - 300)) {
			set_config_option('flowview_upgrade_launched', (string) time());

			exec_background($php_binary, '-q ' . cacti_escapeshellarg($config['base_path'] . '/plugins/flowview/cli/upgrade.php'));
		}
	}
}

/**
 * Reports whether a background FlowView upgrade process is currently
 * registered and is still alive. The web launcher uses it to avoid spawning a
 * second copy and re-raising the operator notice on every page load. A run
 * that outlived its timeout, or whose recorded PID has exited, is treated as
 * not running so the upgrade is relaunched rather than blocked for the rest of
 * the 4-hour timeout. Matches the registration cli/upgrade.php makes with
 * register_process_start('flowview', 'upgrade', 1, 14400).
 *
 * @return bool True when a non-stale, live upgrade process is registered.
 */
function flowview_background_upgrade_running(): bool {
	if (!db_table_exists('processes')) {
		return false;
	}

	$process = db_fetch_row_prepared('SELECT pid,
		UNIX_TIMESTAMP(started) AS started,
		UNIX_TIMESTAMP() AS `now`,
		timeout
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = 1',
		['flowview', 'upgrade']);

	if (!cacti_sizeof($process)) {
		return false;
	}

	// A registration that has outlived its timeout is stale.
	if (((int) $process['now'] - (int) $process['started']) > (int) $process['timeout']) {
		return false;
	}

	// A crashed CLI can leave a fresh registration for a full day, so probe the
	// recorded PID: a dead worker is recovered immediately. The CLI's own
	// register_process_start() guard replaces the registration, so the web
	// request only decides whether to relaunch and must not delete it.
	$pid = (int) $process['pid'];

	if ($pid <= 0 || $pid > (PHP_OS_FAMILY === 'Windows' ? 4294967295 : 2147483647)) {
		return false;
	}

	if (function_exists('posix_kill') && !posix_kill($pid, 0)) {
		// Only ESRCH proves the process exited. EPERM can mean the web server
		// does not own the CLI process, and an unavailable probe is
		// inconclusive too, so both are treated as still running.
		$esrch = defined('SOCKET_ESRCH') ? SOCKET_ESRCH : 3;

		return !function_exists('posix_get_last_error') || posix_get_last_error() !== $esrch;
	}

	return true;
}

/**
 * @return mixed
 */
function plugin_flowview_version() {
	global $config;
	$info = parse_ini_file($config['base_path'] . '/plugins/flowview/INFO', true);

	if (!is_array($info) || !isset($info['info'])) {
		return [];
	}

	return $info['info'];
}

/**
 * @return void
 */
function flowview_config_arrays(): void {
	global $menu, $menu_glyphs, $messages, $flowview_sighup_settings;

	$messages['flow_deleted'] = array('message' => __('The Filter has been Deleted', 'flowview'), 'type' => 'info');
	$messages['flow_updated'] = array('message' => __('The Filter has been Updated', 'flowview'), 'type' => 'info');

	$menu2 = array ();
	foreach ($menu as $temp => $temp2 ) {
		$menu2[$temp] = $temp2;
		if ($temp == __('Import/Export')) {
			$menu2[__('FlowView', 'flowview')]['plugins/flowview/flowview_devices.php']   = __('Listeners', 'flowview');
			$menu2[__('FlowView', 'flowview')]['plugins/flowview/flowview_filters.php']   = __('Filters', 'flowview');
			$menu2[__('FlowView', 'flowview')]['plugins/flowview/flowview_schedules.php'] = __('Schedules', 'flowview');
			$menu2[__('FlowView', 'flowview')]['plugins/flowview/flowview_databases.php'] = __('Databases', 'flowview');
		}
	}
	$menu = $menu2;

	$menu_glyphs[__('FlowView', 'flowview')] = 'fas fa-crosshairs';

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('Normal User'), ['flowview.php']);
		auth_augment_roles(__('System Administration'), ['flowview_devices.php','flowview_schedules.php','flowview_filters.php']);
	}

	$flowview_sighup_settings = [
		'flowview_partition',
		'settings_from_email',
		'settings_from_name',
		'flowview_use_arin',
		'flowview_dns_method',
		'settings_dns_primary',
		'settings_dns_secondary',
		'settings_dns_timeout',
		'flowview_local_domain',
		'flowview_local_iprange'
	];

	plugin_flowview_check_upgrade();
}

/**
 * @param mixed $nav
 *
 * @return mixed
 */
function flowview_draw_navigation_text($nav) {
	$nav['flowview.php:'] = array(
		'title' => __('Flow Viewer', 'flowview'),
		'mapping' => '',
		'url' => 'flowview.php',
		'level' => '0'
	);

	$nav['flowview.php:applications'] = $nav['flowview.php:'];

	$nav['flowview.php:view'] = array(
		'title' => __('Flow Reports', 'flowview'),
		'mapping' => 'flowview.php:',
		'url' => 'flowview.php',
		'level' => '1'
	);

	$nav['flowview.php:dashboard'] = array(
		'title' => __('Dashboard', 'flowview'),
		'mapping' => 'flowview.php:',
		'url' => 'flowview.php?action=dashboard',
		'level' => '1'
	);

	$nav['flowview.php:save'] = array(
		'title' => __('(save)', 'flowview'),
		'mapping' => 'flowview.php:',
		'url' => 'flowview.php',
		'level' => '1'
	);

	$nav['flowview.php:loadquery'] = array(
		'title' => __('Flow Viewer', 'flowview'),
		'mapping' => 'flowview.php:',
		'url' => 'flowview.php',
		'level' => '1'
	);

	$nav['flowview_devices.php:'] = array(
		'title' => __('Listeners', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_devices.php',
		'level' => '1'
	);

	$nav['flowview_devices.php:edit'] = array(
		'title' => __('(edit)', 'flowview'),
		'mapping' => 'index.php:,flowview_devices.php:',
		'url' => 'flowview_devices.php',
		'level' => '2'
	);

	$nav['flowview_devices.php:save'] = array(
		'title' => __('(save)', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_devices.php',
		'level' => '2'
	);

	$nav['flowview_devices.php:actions'] = array(
		'title' => __('(actions)', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_devices.php',
		'level' => '2'
	);

	$nav['flowview_schedules.php:'] = array(
		'title' => __('Schedules', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_schedules.php',
		'level' => '1'
	);

	$nav['flowview_schedules.php:edit'] = array(
		'title' => __('(edit)', 'flowview'),
		'mapping' => 'index.php:,flowview_schedules.php:',
		'url' => 'flowview_schedules.php',
		'level' => '2'
	);

	$nav['flowview_schedules.php:save'] = array(
		'title' => __('(save)', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_schedules.php',
		'level' => '2'
	);

	$nav['flowview_schedules.php:actions'] = array(
		'title' => __('(actions)', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_schedules.php',
		'level' => '2'
	);

	$nav['flowview_filters.php:'] = array(
		'title' => __('Filters', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_filters.php',
		'level' => '1'
	);

	$nav['flowview_filters.php:edit'] = array(
		'title' => __('(edit)', 'flowview'),
		'mapping' => 'index.php:,flowview_filters.php:',
		'url' => 'flowview_filters.php',
		'level' => '2'
	);

	$nav['flowview_filters.php:save'] = array(
		'title' => __('(save)', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_filters.php',
		'level' => '2'
	);

	$nav['flowview_filters.php:actions'] = array(
		'title' => __('(actions)', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_filters.php',
		'level' => '2'
	);

	$nav['flowview_databases.php:'] = array(
		'title' => __('Databases', 'flowview'),
		'mapping' => 'index.php:',
		'url' => 'flowview_databases.php',
		'level' => '1'
	);

	$nav['flowview_databases.php:actions'] = array(
		'title' => __('(actions)', 'flowview'),
		'mapping' => 'index.php:,flowview_databases.php:',
		'url' => 'flowview_databases.php',
		'level' => '2'
	);

	return $nav;
}

/**
 * @return void
 */
function flowview_show_tab(): void {
	global $config;

	if (api_user_realm_auth('flowview.php')) {
		if (substr_count($_SERVER['REQUEST_URI'], 'flowview')) {
			print '<a href="' . htmlspecialchars($config['url_path'] . 'plugins/flowview/flowview.php') . '"><img src="' . $config['url_path'] . 'plugins/flowview/images/tab_flows_down.gif" alt="' . __('FlowView', 'flowview') . '"></a>';
		} else {
			print '<a href="' . htmlspecialchars($config['url_path'] . 'plugins/flowview/flowview.php') . '"><img src="' . $config['url_path'] . 'plugins/flowview/images/tab_flows.gif" alt="' . __('FlowView', 'flowview') . '"></a>';
		}
	}
}

/**
 * @return void
 */
function flowview_page_head(): void {
	global $config, $colors;

	$theme = get_selected_theme();

	if (file_exists($config['base_path'] . '/plugins/flowview/css/' . $theme . '.css')) {
		print get_md5_include_css('plugins/flowview/css/' . $theme . '.css');
	} else {
		print get_md5_include_css('plugins/flowview/css/default.css');
	}
}

/**
 * @return void
 */
function flowview_global_settings_update(): void {
	global $config, $flowview_sighup_settings;

	$hup_process   = false;

	foreach($flowview_sighup_settings as $setting) {
		$$setting = read_config_option($setting, true);

		if (!isset($_SESSION['sess_flowview_settings'][$setting]) || $$setting != $_SESSION['sess_flowview_settings'][$setting]) {
			$hup_process = true;
		}
	}

	if ($hup_process) {
		$pid = db_fetch_cell_prepared('SELECT pid
			FROM processes
			WHERE tasktype = ?
			AND taskname = ?', array('flowview', 'master'));

		if ($pid > 0 && function_exists('posix_kill')) {
			if (!defined('SIGHUP')) {
				define('SIGHUP', 1);
			}

			posix_kill((int) $pid, SIGHUP);
		}
	}
}

/**
 * @return void
 */
function flowview_config_settings(): void {
	global $config, $settings, $tabs, $flowview_sighup_settings;

	include_once($config['base_path'] . '/lib/reports.php');

	flowview_connect();

	if (cacti_sizeof($flowview_sighup_settings)) {
		foreach($flowview_sighup_settings as $setting) {
			$$setting = read_config_option($setting, true);

			$_SESSION['sess_flowview_settings'][$setting] = $$setting;
		}
	}

	$formats = reports_get_format_files();

	if (!isset($settings['poller']['reports_concurrent'])) {
		$nsettings = [];

		foreach($settings['poller'] as $setting => $data) {
			if ($setting != 'reports_timeout' && $setting != 'scheduler_timeout') {
				$nsettings[$setting] = $data;
			} else {
				$processes = [];

				for($i = 1; $i <= 10; $i++) {
					if ($i == 1) {
						$processes[$i] = __('%d Process', $i, 'flowview');
					} else {
						$processes[$i] = __('%d Processes', $i);
					}
				}

				$nsettings[$setting] = $data;
				$nsettings['reports_concurrent'] = array(
					'friendly_name' => __('Report Concurrent Processes (FlowView Only)', 'flowview'),
					'description'   => __('Select the maximum concurrent reports processes that can be running at any one time.', 'flowview'),
					'default'       => 1,
					'method'        => 'drop_array',
					'array'         => $processes
				);
			}
		}

		$settings['poller'] = $nsettings;
	}

	$settings['mail'] += array(
		'settings_proxy_header' => array(
			'friendly_name' => __('Internet Proxy Settings'),
			'collapsible'   => 'true',
			'method'        => 'spacer',
		),
		'settings_proxy_server' => array(
			'friendly_name' => __('Internet Proxy Address'),
			'description'   => __('For either core Cacti Services or Plugins that require internet access, enter the proxy server and port here in the following format IP:PORT.  For example 192.168.1.1:8080.'),
			'method'        => 'textbox',
			'default'       => '',
			'max_length'    => '30',
			'size'          => '30'
		),
		'settings_proxy_user' => array(
			'friendly_name' => __('Internet Proxy User'),
			'description'   => __('If your Internet Proxy requires a username, enter it here.'),
			'method'        => 'textbox',
			'default'       => '',
			'max_length'    => '30',
			'size'          => '10'
		),
		'settings_proxy_password' => array(
			'friendly_name' => __('Internet Proxy Password'),
			'description'   => __('If your Internet Proxy requires a password, enter it here.'),
			'method'        => 'textbox_password',
			'default'       => '',
			'max_length'    => '30',
			'size'          => '10'
		),
	);

	$engines = array(
		'MyISAM' => __('MyISAM (Fast, Non-Crash Safe)', 'flowview'),
		'Aria'   => __('Aria (Fast, Crash Safe)', 'flowview'),
		'InnoDB' => __('InnoDB (Slow, High Concurrency)', 'flowview'),
	);

	$supported_engines = array_rekey(
		flowview_db_fetch_assoc("SELECT ENGINE
			FROM information_schema.ENGINES
			WHERE ENGINE IN ('MyISAM', 'Aria', 'InnoDB')
			AND SUPPORT IN ('YES','DEFAULT')"),
		'ENGINE', 'ENGINE'
	);

	if (!isset($supported_engines['Aria'])) {
		unset($engines['Aria']);
		$default_engine = 'MyISAM';
	} else {
		unset($engines['MyISAM']);
		$default_engine = 'Aria';
	}

	if (flowview_db_table_exists('plugin_flowview_queries')) {
		$queries = flowview_get_filter_choices((int) read_config_option('flowview_default_filter'));
	} else {
		$queries = [];
	}

	$temp = array(
		'flowview_header' => array(
			'friendly_name' => __('Name Resolution', 'flowview'),
			'method' => 'spacer',
			'collapsible' => 'true'
		),
		'flowview_dns_method' => array(
			'friendly_name' => __('Hostname Resolution', 'flowview'),
			'description' => __('The method by which you wish to resolve hostnames.', 'flowview'),
			'method' => 'drop_array',
			'array' => array(
				0 => __('Use Local Server', 'flowview'),
				1 => __('Use DNS Servers under Mail/Reporting/DNS', 'flowview'),
				2 => __('Don\'t Resolve DNS', 'flowview')
			),
			'default' => 0
		),
		'flowview_download_irr' => array(
			'friendly_name' => __('Download the Internet Registry Daily', 'flowview'),
			'description' => __('If you are interested in the publicly available information about the entire internet, you can select this option.  Cacti will reach out to the Internet Registries throughout the world once a day and check for changes in the routes for the entire internet and load that information into Cacti.  Not that this will create a fairly large database of over 3GBytes of data.', 'flowview'),
			'method' => 'checkbox',
			'default' => ''
		),
		'flowview_local_domain' => array(
			'friendly_name' => __('Local Domain Name', 'flowview'),
			'method' => 'textbox',
			'default' => 'mydomain.net',
			'description' => __('For IPv4 addresses on the local network that do not resolve locally, append this suffix to the resultant ip address.', 'flowview'),
			'max_length' => 30,
			'size' => 30
		),
		'flowview_local_iprange' => array(
			'friendly_name' => __('Local IP Range', 'flowview'),
			'method' => 'textbox',
			'default' => '192.168.1.0/24',
			'description' => __('Provide the IPv4 ip address range for your local network for hosts that may not be registered in DNS.  These hosts will be mapped to the Local Domain Name above.  This more for home users.  You can use either CIDR or non-CIDR formats.  For example: 192.168.11.0 or 192.168.11.0/24', 'flowview'),
			'placeholder' => __('Use CIDR or Non-CIDR', 'flowview'),
			'max_length' => 30,
			'size' => 30
		),
		'flowview_use_arin' => array(
			'friendly_name' => __('Use Arin to find Domains and AS Numbers', 'flowview'),
			'description' => __('Many Big Tech data collection services like to mask their ownership of domains to obfuscate the fact that they are collecting your personal information.  If you are concerned with this and your Cacti install has access to the Internet, you can use Arin to remove the mask from those Big Tech companies.', 'flowview'),
			'method' => 'checkbox',
			'default' => 'on'
		),
		'flowview_whois_provider' => array(
			'friendly_name' => __('Whois Provider Host', 'flowview'),
			'method' => 'textbox',
			'default' => 'whois.radb.net',
			'description' => __('Please provide the hostname for resolving whois calls.  If not null, you must have the whois binary in your system path.', 'flowview'),
			'placeholder' => __('whois.radb.net', 'flowview'),
			'max_length' => 30,
			'size' => 30
		),
		'flowview_path_whois' => array(
			'friendly_name' => __('Whois Binary Path', 'flowview'),
			'method' => 'filepath',
			'default' => '/usr/bin/whois',
			'description' => __('Please provide the pathname for the \'whois\' binary.  The \'whois\' binary will be used to find AS information supplementing Arin.', 'flowview'),
			'placeholder' => __('Enter binary path', 'flowview'),
			'max_length' => 30,
			'size' => 30
		),
		'flowview_geo_header' => array(
			'friendly_name' => __('AS Number and Country Enrichment', 'flowview'),
			'method' => 'spacer',
			'collapsible' => 'true'
		),
		'flowview_geo_fill_as' => array(
			'friendly_name' => __('Fill in Missing AS Numbers', 'flowview'),
			'description' => __('When an exporter sends no Source or Destination AS number for a flow, look the address up in the AS database and store the AS number found.  AS numbers the exporter sends are always kept.  The AS database is loaded with \'php plugins/flowview/cli/geo_import.php --type=asn --file=FILE\', or from the AS Database File below.  See the README for the file formats.', 'flowview'),
			'method' => 'checkbox',
			'default' => ''
		),
		'flowview_geo_show_country' => array(
			'friendly_name' => __('Show the Country of Addresses', 'flowview'),
			'description' => __('In reports that list IP addresses, show the country code of each address found in the Country database.  The Country database is loaded with \'php plugins/flowview/cli/geo_import.php --type=country --file=FILE\', or from the Country Database File below.  AS names are always shown when the AS database or the Internet Registry knows them.', 'flowview'),
			'method' => 'checkbox',
			'default' => ''
		),
		'flowview_geo_asn_file' => array(
			'friendly_name' => __('AS Database File', 'flowview'),
			'description' => __('Optional.  The full path of an IP2Location LITE ASN CSV file, or a CSV file of network/length,asn,as_name lines.  The poller loads it again whenever the file changes.', 'flowview'),
			'method' => 'textbox',
			'default' => '',
			'max_length' => 255,
			'size' => 60
		),
		'flowview_geo_country_file' => array(
			'friendly_name' => __('Country Database File', 'flowview'),
			'description' => __('Optional.  The full path of an IP2Location LITE DB1 CSV file, or a CSV file of network/length,country_code,country_name lines.  The poller loads it again whenever the file changes.', 'flowview'),
			'method' => 'textbox',
			'default' => '',
			'max_length' => 255,
			'size' => 60
		),
		'flowview_dd_header' => array(
			'friendly_name' => __('Graph Drilldown Settings', 'flowview'),
			'method' => 'spacer',
			'collapsible' => 'true'
		),
		'flowview_default_filter' => array(
			'friendly_name' => __('Default Search Filter for Graph Drilldowns', 'flowview'),
			'method' => 'drop_array',
			'default' => '',
			'description' => __('Choose an existing Flowview Search Filter to use for Graph Drilldowns.', 'flowview'),
			'array' => $queries
		),
		'flowview_data_header' => array(
			'friendly_name' => __('Data Retention and Report Generation', 'flowview'),
			'method' => 'spacer',
			'collapsible' => 'true'
		),
		'flowview_format_file' => array(
			'friendly_name' => __('Format File to Use', 'flowview'),
			'method' => 'drop_array',
			'default' => 'default.format',
			'description' => __('Choose the custom html wrapper and CSS file to use.  This file contains both html and CSS to wrap around your report.  If it contains more than simply CSS, you need to place a special <REPORT> tag inside of the file.  This format tag will be replaced by the report content.  These files are located in the \'formats\' directory.', 'flowview'),
			'array' => $formats
		),
		'flowview_retention' => array(
			'friendly_name' => __('Data Retention Policy', 'flowview'),
			'description' => __('The amount of time Cacti will maintain the partitioned Flow tables.', 'flowview'),
			'method' => 'drop_array',
			'array' => array(
				7   => __('%d Week', 1, 'flowview'),
				14  => __('%d Weeks', 2, 'flowview'),
				21  => __('%d Weeks', 3, 'flowview'),
				30  => __('%d Month', 1, 'flowview'),
				60  => __('%d Months', 2, 'flowview'),
				90  => __('%d Months', 3, 'flowview'),
				120 => __('%d Months', 4, 'flowview'),
				183 => __('%d Months', 6, 'flowview'),
				365 => __('%d Year', 1, 'flowview')
			),
			'default' => 30
		),
	'flowview_nbar_retention_days' => array(
        'friendly_name' => __('Cisco Apps (NBAR) History Retention', 'flowview'),
        'description' => __('Days of application history to retain. Reducing this removes older history during scheduled cleanup; increasing it cannot restore expired data.', 'flowview'),
        'method' => 'drop_array', 'default' => '7',
        'array' => array(1 => __('1 Day', 'flowview'), 3 => __('3 Days', 'flowview'), 7 => __('7 Days', 'flowview'), 14 => __('14 Days', 'flowview'), 30 => __('30 Days', 'flowview'))
    ),
		'flowview_partition' => array(
			'friendly_name' => __('Database Partitioning Scheme', 'flowview'),
			'description' => __('Depending on the number of flows per minute, you may require more tables per day.', 'flowview'),
			'method' => 'drop_array',
			'array' => array(
				0 => __('Daily', 'flowview'),
				1 => __('Hourly', 'flowview')
			),
			'default' => 1
		),
		'flowview_engine' => array(
			'friendly_name' => __('Storage Engine for Raw Tables', 'flowview'),
			'description' => __('The Aria Engine is perfect for all but the Live raw table.  The Live raw table will always be InnoDB.  Take your pick.', 'flowview'),
			'method' => 'drop_array',
			'array' => $engines,
			'default' => $default_engine
		),
		'flowview_parallel_header' => array(
			'friendly_name' => __('Parallel Queries', 'flowview'),
			'method' => 'spacer',
			'collapsible' => 'true'
		),
		'flowview_parallel_backend' => array(
			'friendly_name' => __('Parallel Query Backend', 'flowview'),
			'description' => __('Choose how parallel FlowView queries are executed.  The Legacy PHP Runner forks the flowview_runner.php process per query and shard.  The FlowView Query Service dispatches the same map-reduce work to a long-running Go service over localhost, avoiding per-query process startup and database polling latency.  Requires the flowview-query service (see plugins/flowview/service/flowview-query) to be installed and running.', 'flowview'),
			'method' => 'drop_array',
			'array' => array(
				'legacy'  => __('Legacy PHP Runner', 'flowview'),
				'service' => __('FlowView Query Service', 'flowview')
			),
			'default' => 'legacy'
		),
		'flowview_query_service_url' => array(
			'friendly_name' => __('Query Service URL', 'flowview'),
			'description' => __('Base URL of the FlowView Query Service, for example http://127.0.0.1:8699.  Leave blank to discover the address from the service\'s port file.', 'flowview'),
			'method' => 'textbox',
			'default' => '',
			'max_length' => 128,
			'size' => 60
		),
		'flowview_query_service_portfile' => array(
			'friendly_name' => __('Query Service Port File', 'flowview'),
			'description' => __('Path to the port file the FlowView Query Service writes its bound address to.  Used to discover the service endpoint when the Query Service URL above is blank.', 'flowview'),
			'method' => 'textbox',
			'default' => '/var/run/flowview/flowview-query.port',
			'max_length' => 255,
			'size' => 60
		),
		'flowview_query_service_token' => array(
			'friendly_name' => __('Query Service Token', 'flowview'),
			'description' => __('Optional shared secret.  When set, Cacti sends it to the FlowView Query Service as an "Authorization: Bearer" header and the service rejects any state-changing request that does not present the same token.  Set the matching value in the service\'s config file (auth_token) or the FLOWVIEW_QUERY_TOKEN environment variable.  Recommended whenever the service is reachable by anything other than trusted local processes.', 'flowview'),
			'method' => 'textbox',
			'default' => '',
			'max_length' => 255,
			'size' => 60
		),
		'flowview_parallel_threads' => array(
			'friendly_name' => __('Max Concurrent Threads', 'flowview'),
			'description' => __('The maximum number of threads that will be dispatched to run the FlowView queries.  Note that you can have at most 1 thread per database partition, and you should be careful not to overload your database server with having too many concurrent threads running.', 'flowview'),
			'method' => 'drop_array',
			'array' => array(
				1  => __('Disabled', 'flowview'),
				2  => __('%d Threads', 2, 'flowview'),
				3  => __('%d Threads', 3, 'flowview'),
				4  => __('%d Threads', 4, 'flowview'),
				5  => __('%d Threads', 5, 'flowview'),
				6  => __('%d Threads', 6, 'flowview'),
				7  => __('%d Threads', 7, 'flowview'),
				8  => __('%d Threads', 8, 'flowview'),
				9  => __('%d Threads', 9, 'flowview'),
				10 => __('%d Threads', 10, 'flowview'),
				11 => __('%d Threads', 11, 'flowview'),
				12 => __('%d Threads', 12, 'flowview'),
				13 => __('%d Threads', 13, 'flowview'),
				14 => __('%d Threads', 14, 'flowview'),
				15 => __('%d Threads', 15, 'flowview'),
				16 => __('%d Threads', 16, 'flowview'),
				17 => __('%d Threads', 17, 'flowview'),
				18 => __('%d Threads', 18, 'flowview'),
				19 => __('%d Threads', 19, 'flowview'),
				20 => __('%d Threads', 20, 'flowview'),
			),
			'default' => 4
		),
		'flowview_parallel_runlimit' => array(
			'friendly_name' => __('Maximum Run Time', 'flowview'),
			'description' => __('If the Parallel Query does not finish in this time, exit.', 'flowview'),
			'method' => 'drop_array',
			'array' => array(
				60   => __('%d Minute', 1, 'flowview'),
				120  => __('%d Minutes', 2, 'flowview'),
				180  => __('%d Minutes', 3, 'flowview'),
				240  => __('%d Minutes', 4, 'flowview'),
				300  => __('%d Minutes', 5, 'flowview'),
				600  => __('%d Minutes', 10, 'flowview'),
				900 => __('%d Minutes', 15, 'flowview'),
			),
			'default' => 300
		),
		'flowview_parallel_time_to_live' => array(
			'friendly_name' => __('Cached Data Time to Live', 'flowview'),
			'description' => __('How long should FlowView hold onto Cached Query results before purging them?', 'flowview'),
			'method' => 'drop_array',
			'array' => array(
				21600   => __('%d Hours', 6, 'flowview'),
				43200   => __('%d Hours', 12, 'flowview'),
				86400   => __('%d Day', 1, 'flowview'),
				172800  => __('%d Days', 2, 'flowview'),
			),
			'default' => 21600
		),
		'flowview_maxscale_header' => array(
			'friendly_name' => __('MaxScale Sharding', 'flowview'),
			'description' => __('This is only required if your Cacti System\'s Flowview Database connection is not already using a MaxScale enabled Read-Write Split port.', 'flowview'),
			'method' => 'spacer',
			'collapsible' => 'true'
		),
		'flowview_use_maxscale' => array(
			'friendly_name' => __('Leverage MaxScale to Distribute Query Shards', 'flowview'),
			'description' => __('If you have multiple service acting as slaves for MaxScale, you can increase the speed of querying by distributing the parallel queries to multiple MariaDB backend servers.', 'flowview'),
			'method' => 'checkbox',
			'default' => ''
		),
		'flowview_maxscale_port' => array(
			'friendly_name' => __('MaxScale Read-Write Split Port', 'flowview'),
			'method' => 'textbox',
			'default' => '3307',
			'description' => __('This should be the port of the Read-Write-Split-Service (readwrite) service and router.', 'flowview'),
			'max_length' => 30,
			'size' => 30
		),
	);

	$tabs['flowview'] = __('Flowview', 'flowview');

	if (isset($settings['flowview'])) {
		$settings['flowview'] = array_merge($settings['flowview'], $temp);
	} else {
		$settings['flowview'] = $temp;
	}
}

/**
 * @return void
 */
function flowview_poller_bottom(): void {
	global $config;

	include_once($config['base_path'] . '/lib/poller.php');

	flowview_connect();

	if ((int) read_config_option('flowview_nbar_schema_version') >= FLOWVIEW_NBAR_SCHEMA_VERSION) {
		fv_nbar_launch_maintenance();
	}

	$retention_days = read_config_option('flowview_retention');

	if (empty($retention_days)) {
		$retention_days = 30;
		set_config_option('flowview_retention', $retention_days);
	}

	$time = time() - ($retention_days * 86400);

	flowview_db_execute("DELETE FROM plugin_flowview_dnscache
		WHERE time > 0
		AND time < $time");

	$t = time();

	$php = trim(read_config_option('path_php_binary'));

	if ($php == '') {
		$php = 'php';
	}

	exec_background($php, cacti_escapeshellarg($config['base_path'] . '/plugins/flowview/flowview_process.php'));

	require_once($config['base_path'] . '/plugins/flowview/includes/geo.php');

	flowview_geo_poller_reload($php);

	include_once(__DIR__ . '/includes/intropage.php');

	flowview_intropage_sync();
}

/**
 * flowview_query_service_endpoint - Resolve the base URL of the FlowView Query
 * Service, using the configured URL or, when blank, the port file the service
 * writes its bound loopback address to.
 *
 * @return string The base URL without a trailing slash, or '' when unavailable.
 */
function flowview_query_service_endpoint(): string {
	$url = trim((string) read_config_option('flowview_query_service_url'));

	if ($url != '') {
		return flowview_query_service_valid_url($url) ? rtrim($url, '/') : '';
	}

	$portfile = trim((string) read_config_option('flowview_query_service_portfile'));

	if ($portfile == '') {
		$portfile = '/var/run/flowview/flowview-query.port';
	}

	if (is_readable($portfile)) {
		$addr = trim((string) file_get_contents($portfile));

		if ($addr != '' && flowview_query_service_valid_address($addr)) {
			return 'http://' . $addr;
		}
	}

	return '';
}

/**
 * flowview_query_service_valid_address - Whether the address the Query Service
 * wrote to its port file is a host or bracketed IPv6 address and a port.
 *
 * @param string $addr The address of the port file
 *
 * @return bool
 */
function flowview_query_service_valid_address(string $addr): bool {
	return preg_match('/^(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9.-]+):[0-9]{1,5}$/', $addr) === 1;
}

/**
 * flowview_query_service_valid_url - Whether a Query Service address is an
 * http or https URL with a host and nothing after its path, so the bearer
 * token is only ever sent to a web server.
 *
 * @param string $url The configured URL, or the address of the port file
 *
 * @return bool
 */
function flowview_query_service_valid_url(string $url): bool {
	$parts = parse_url($url);

	return is_array($parts)
		&& in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
		&& ($parts['host'] ?? '') !== ''
		&& !isset($parts['user'])
		&& !isset($parts['query'])
		&& !isset($parts['fragment']);
}

/**
 * flowview_query_service_run - Dispatch the given query ids to the FlowView
 * Query Service, which runs the same map-reduce and writes the results back to
 * the parallel_database_query table.
 *
 * @param array $request_ids The parallel_database_query ids to run.
 *
 * @return bool True when the service accepted and completed the queries, false
 *              on any error so the caller can fall back to the legacy runner.
 */
function flowview_query_service_run($request_ids): bool {
	$timeout = (int) read_config_option('flowview_parallel_runlimit');

	return flowview_query_service_dispatch($request_ids, ($timeout > 0 ? $timeout : 300) * 1000);
}

/**
 * Send only the IDs of plans held in FlowView. The API supplies its remaining
 * budget, while existing reports keep the configured service timeout.
 *
 * @param array $request_ids Parallel query IDs.
 * @param int $timeout_ms Remaining request budget in milliseconds.
 * @param bool $report_timeout Distinguish a deadline from other errors for API callers.
 * @return bool Whether the service completed the request.
 * @throws RuntimeException On a deadline when requested by the caller.
 */
function flowview_query_service_dispatch(array $request_ids, int $timeout_ms, bool $report_timeout = false): bool {
	$base = flowview_query_service_endpoint();

	if ($base == '' || !function_exists('curl_init')) {
		return false;
	}

	$payload = (string) json_encode(['query_ids' => array_map('intval', $request_ids)]);

	$headers = array('Content-Type: application/json');

	$token = trim((string) read_config_option('flowview_query_service_token'));

	if ($token != '') {
		$headers[] = 'Authorization: Bearer ' . $token;
	}

	$ch = curl_init($base . '/run');

	curl_setopt_array($ch, array(
		CURLOPT_POST           => true,
		CURLOPT_POSTFIELDS     => $payload,
		CURLOPT_HTTPHEADER     => $headers,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CONNECTTIMEOUT => 2,
		CURLOPT_TIMEOUT_MS     => $timeout_ms,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
	));

	$response = curl_exec($ch);
	$code     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err      = curl_error($ch);

	if ($report_timeout && ($code === 504 || curl_errno($ch) === CURLE_OPERATION_TIMEDOUT)) {
		throw new RuntimeException('TIMEOUT');
	}

	if ($response === false || $code != 200) {
		cacti_log(sprintf('WARNING: FlowView Query Service call failed (code:%d err:%s)', $code, $err), false, 'FLOWVIEW');

		return false;
	}

	return true;
}

/**
 * flowview_parallel_reset_query - Restore a parallel query to a clean, re-runnable
 * state before the Legacy PHP Runner takes over from a failed Query Service
 * attempt.  A partial service run may have staged map rows, advanced the
 * finished/cached counters and left shards in the 'running'/'finished' state;
 * the legacy runner only launches 'pending' shards and loops until every shard
 * is 'finished', so without this reset it could hang or return duplicated data.
 *
 * @param mixed $query_id The parallel_database_query id to reset.
 *
 * @return void
 */
function flowview_parallel_reset_query($query_id): void {
	$map_table = flowview_db_fetch_cell_prepared('SELECT map_table
		FROM parallel_database_query
		WHERE id = ?',
		[$query_id]);

	/* discard any rows the service staged into the intermediary table */
	if ($map_table != '') {
		flowview_db_execute_prepared("TRUNCATE TABLE $map_table");
	}

	/* return every shard to 'pending' so the legacy runner relaunches them all */
	flowview_db_execute_prepared('UPDATE parallel_database_query_shard
		SET status = ?, completed = NULL
		WHERE query_id = ?',
		['pending', $query_id]);

	/* reset the progress counters and mark the query schedulable again */
	flowview_db_execute_prepared('UPDATE parallel_database_query
		SET finished_shards = 0, cached_shards = 0, status = ?
		WHERE id = ?',
		['scheduled', $query_id]);
}

/**
 * @return void
 */
function flowview_determine_config(): void {
	global $config, $flowview_use_cacti_db;

	// Setup the flowview database settings path
	if (!defined('FLOWVIEW_CONFIG')) {
		if (file_exists(dirname(__FILE__) . '/config_local.php')) {
			define('FLOWVIEW_CONFIG', dirname(__FILE__) . '/config_local.php');
			$config['flowview_remote_db'] = true;
		} elseif (file_exists(dirname(__FILE__) . '/config.php')) {
			define('FLOWVIEW_CONFIG', dirname(__FILE__) . '/config.php');
			$config['flowview_remote_db'] = false;
		}
	}
}

/**
 * @param bool $maxscale
 * @param bool $fatal    Whether a FlowView database that can not be reached ends the process, else false is returned
 *
 * @return mixed
 */
function flowview_connect(bool $maxscale = false, bool $fatal = true) {
	global $config, $flowview_cnn, $flowviewdb_default, $local_db_cnn_id, $remote_db_cnn_id, $database_hostname;
	global $flowviewdb_hostname, $flowviewdb_username, $flowviewdb_password, $flowviewdb_type;

	// Assume that you are connecting locally first
	$flowview_use_cacti_db = true;

	$cnn_id = false;

	flowview_determine_config();

	// Handle remote flowview processing
	if (defined('FLOWVIEW_CONFIG')) {
		include(FLOWVIEW_CONFIG);
	}

	include_once(dirname(__FILE__) . '/includes/functions.php');
	include_once(dirname(__FILE__) . '/includes/database.php');

	/**
	 * If connecting to MaxScale, set the port properly
	 */
	if ($maxscale) {
		$maxscale_port = read_config_option('flowview_maxscale_port');

		if ($maxscale_port > 0) {
			$flowviewdb_port = $maxscale_port;
		}
	}

	/**
	 * Boolean that denotes connecting to a database other
	 * than the Cacti database.
	 */
	$connect_remote = false;

	/* Connect to the Flowview Database */
	if (!$maxscale) {
		if ($config['poller_id'] == 1) {
			if ($flowview_use_cacti_db === true) {
				$flowview_cnn = $local_db_cnn_id;
			} else {
				$connect_remote = true;
			}
		} elseif ($flowview_use_cacti_db === true) {
			$flowview_cnn = $remote_db_cnn_id;
		} else {
			$connect_remote = true;
		}
	} else {
		if ($flowview_use_cacti_db === true) {
			/**
			 * We assume, maybe falsely that MaxScale is watching
			 * on the hostname as opposed to 'localhost'.
			 * so we make this change here.
			 *
			 */
			if ($database_hostname == 'localhost' || $database_hostname == '127.0.0.1') {
				$flowviewdb_hostname = gethostbyname((string) gethostname());
			}
		}

		$connect_remote = true;
	}

	if ($maxscale || ($connect_remote && !is_object($flowview_cnn))) {
		if (!isset($flowviewdb_port)) {
			$flowviewdb_port = '3306';
		}

		if (!isset($flowviewdb_retries)) {
			$flowviewdb_retries = '5';
		}

		if (!isset($flowviewdb_ssl)) {
		    $flowviewdb_ssl = false;
		}

		if (!isset($flowviewdb_ssl_key)) {
		    $flowviewdb_ssl_key = '';
		}

		if (!isset($flowviewdb_ssl_cert)) {
		    $flowviewdb_ssl_cert = '';
		}

		if (!isset($flowviewdb_ssl_ca)) {
		    $flowviewdb_ssl_ca = '';
		}

		$cnn_id = flowview_db_connect_real(
			$flowviewdb_hostname,
			$flowviewdb_username,
			$flowviewdb_password,
			$flowviewdb_default,
			$flowviewdb_type,
			$flowviewdb_port,
			$flowviewdb_retries,
			$flowviewdb_ssl,
			$flowviewdb_ssl_key,
			$flowviewdb_ssl_cert,
			$flowviewdb_ssl_ca
		);

		if ($cnn_id === false) {
			cacti_log("FATAL Can not connect to the flowview database", false, 'FLOWVIEW');

			if ($fatal) {
				exit;
			}

			return false;
		}

		// a MaxScale connection is only handed back, so the default one still reaches the FlowView database directly
		// @phpstan-ignore booleanNot.alwaysFalse (FLOWVIEW_CONFIG, included above, can send the default connection to a remote database)
		if (!$maxscale) {
			$flowview_cnn = $cnn_id;
		}
	} else {
		$cnn_id = $flowview_cnn;
	}

	return $cnn_id;
}

/**
 * @return void
 */
function flowview_setup_table(): void {
	global $config, $settings, $flowviewdb_default;

	flowview_connect();

	if (!flowview_db_create_nbar_tables()) {
		throw new RuntimeException('Unable to install NBAR history schema');
	}

	set_config_option('flowview_nbar_schema_version', (string) FLOWVIEW_NBAR_SCHEMA_VERSION);

	flowview_create_base_tables();

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_arin_information` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`cidr` varchar(20) NOT NULL DEFAULT '',
		`net_range` varchar(64) NOT NULL DEFAULT '',
		`name` varchar(64) NOT NULL DEFAULT '',
		`parent` varchar(64) NOT NULL DEFAULT '',
		`net_type` varchar(64) NOT NULL DEFAULT '',
		`origin` varchar(20) NOT NULL DEFAULT '',
		`registration` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
		`last_changed` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
		`comments` varchar(512) NOT NULL DEFAULT '',
		`self` varchar(128) NOT NULL DEFAULT '',
		`alternate` varchar(128) NOT NULL DEFAULT '',
		`json_data` blob NOT NULL DEFAULT '',
		PRIMARY KEY (`id`),
		UNIQUE KEY `cidr` (`cidr`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Holds ARIN Records Downloaded for Caching'");

	require_once($config['base_path'] . '/plugins/flowview/includes/irr_tables.php');

	flowview_create_irr_tables();

	require_once($config['base_path'] . '/plugins/flowview/includes/geo.php');

	flowview_geo_create_tables();

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_device_streams` (
		device_id int(11) unsigned NOT NULL default '0',
		ex_addr varchar(46) NOT NULL default '',
		name varchar(64) NOT NULL default '',
		host_id int(11) unsigned NOT NULL default '0',
		version varchar(5) NOT NULL default '',
		app_profile varchar(12) NOT NULL default 'auto',
		app_profile_detected varchar(12) NOT NULL default '',
		last_updated timestamp NOT NULL default CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		packets bigint unsigned NOT NULL default '0',
		octets bigint unsigned NOT NULL default '0',
		records bigint unsigned NOT NULL default '0',
		decode_errors bigint unsigned NOT NULL default '0',
		unknown_templates bigint unsigned NOT NULL default '0',
		last_packet timestamp NULL default NULL,
		pps float NOT NULL default '0',
		rps float NOT NULL default '0',
		PRIMARY KEY (device_id, ex_addr))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - List of Streams coming into each of the listeners'");

	require_once(__DIR__ . '/includes/flow_templates.php');

	flowview_template_tables_create();

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_ports` (
		id int(11) unsigned NOT NULL AUTO_INCREMENT,
		service varchar(20) NOT NULL default '',
		port int(11) unsigned NOT NULL,
		proto char(4) NOT NULL,
		description varchar(255) NOT NULL default '',
		PRIMARY KEY (`id`))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - Database of well known Ports'");

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `parallel_database_query` (
		`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		`md5sum` varchar(32) NOT NULL DEFAULT '',
		`md5sum_tables` varchar(32) NOT NULL DEFAULT '',
		`status` varchar(10) NOT NULL DEFAULT 'pending',
		`user_id` int(10) unsigned NOT NULL DEFAULT 0,
		`total_shards` int(10) unsigned NOT NULL DEFAULT 0,
		`cached_shards` int(10) unsigned NOT NULL DEFAULT 0,
		`finished_shards` int(10) unsigned NOT NULL DEFAULT 0,
		`map_table` varchar(40) NOT NULL DEFAULT '',
		`map_create` blob NOT NULL DEFAULT '',
		`map_query` blob NOT NULL DEFAULT '',
		`map_range` varchar(128) NOT NULL DEFAULT '',
		`map_range_params` varchar(128) NOT NULL DEFAULT '',
		`reduce_query` blob NOT NULL DEFAULT '',
		`results` longblob NOT NULL DEFAULT '',
		`created` timestamp NOT NULL DEFAULT current_timestamp(),
		`time_to_live` int(10) unsigned NOT NULL DEFAULT 300,
		PRIMARY KEY (`id`),
		KEY `user_id` (`user_id`),
		KEY `md5sum` (`md5sum`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Holds Parallel Query Requests'");

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `parallel_database_query_shard` (
		`query_id` bigint(20) unsigned NOT NULL DEFAULT 0,
		`shard_id` int(10) unsigned NOT NULL DEFAULT 0,
		`full_scan` tinyint(3) unsigned DEFAULT 1,
		`status` varchar(10) NOT NULL DEFAULT 'pending',
		`map_table` varchar(64)  NOT NULL DEFAULT '',
		`map_partition` varchar(20) NOT NULL DEFAULT '',
		`map_query` blob NOT NULL DEFAULT '',
		`map_params` blob NOT NULL DEFAULT '',
		`created` timestamp NULL DEFAULT current_timestamp(),
		`completed` timestamp NULL DEFAULT NULL,
		PRIMARY KEY (`query_id`,`shard_id`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Holds Parallel Query Shard Requests'");

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `parallel_database_query_shard_cache` (
		`md5sum` varchar(32) NOT NULL DEFAULT '',
		`map_table` varchar(64)  NOT NULL DEFAULT '',
		`map_partition` varchar(20) NOT NULL DEFAULT '',
		`min_date` timestamp NOT NULL default '0000-00-00',
		`max_date` timestamp NOT NULL default '0000-00-00',
		`max_sequence` bigint(20) unsigned NOT NULL default '0',
		`row_count` bigint(20) unsigned NOT NULL default '0',
		`results` longblob NOT NULL DEFAULT '',
		`date_created` timestamp DEFAULT current_timestamp(),
		PRIMARY KEY (`md5sum`,`map_table`,`map_partition`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Holds Parallel Query Shard Results for Partition Full Scans based upon the md5sum of the Map Query'");

	flowview_mq_ensure();

	db_execute("CREATE TABLE IF NOT EXISTS `reports_log` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`name` varchar(64) NOT NULL DEFAULT '',
		`source` varchar(20) NOT NULL DEFAULT '',
		`source_id` int(10) unsigned NOT NULL DEFAULT 0,
		`report_output_type` varchar(5) NOT NULL DEFAULT '',
		`report_raw_data` longblob,
		`report_raw_output` longblob,
		`report_txt_output` longblob,
		`report_html_output` longblob,
		`notification` blob NOT NULL DEFAULT '',
		`send_type` int(10) unsigned NOT NULL DEFAULT 0,
		`send_time` timestamp NOT NULL DEFAULT current_timestamp(),
		`run_time` double NOT NULL DEFAULT 0,
		`sent_by` varchar(20) NOT NULL DEFAULT '',
		`sent_id` int(11) NOT NULL DEFAULT -1,
		PRIMARY KEY (`id`),
		KEY `source` (`source`),
		KEY `source_id` (`source_id`))
		ENGINE=InnoDB
		COMMENT='Holds All Cacti Report Output'");

	db_execute("CREATE TABLE IF NOT EXISTS `reports_queued` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`name` varchar(64) NOT NULL DEFAULT '',
		`source` varchar(20) NOT NULL DEFAULT '',
		`source_id` int(10) unsigned NOT NULL DEFAULT 0,
		`status` varchar(10) NOT NULL DEFAULT 'pending',
		`scheduled_time` timestamp NOT NULL DEFAULT '0000-00-00',
		`start_time` timestamp NOT NULL DEFAULT '0000-00-00',
		`run_command` varchar(512) NOT NULL DEFAULT '',
		`run_timeout` int(10) NOT NULL DEFAULT '60',
		`notification` blob NOT NULL DEFAULT '',
		`request_type` int(10) unsigned NOT NULL DEFAULT 0,
		`requested_by` varchar(20) NOT NULL DEFAULT '',
		`requested_id` int(11) NOT NULL DEFAULT -1,
		PRIMARY KEY (`id`),
		KEY `source` (`source`),
		KEY `source_id` (`source_id`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Holds Scheduled Reports'");

	$inserts = file($config['base_path'] . '/plugins/flowview/plugin_flowview_ports.sql') ?: [];

	if (cacti_sizeof($inserts)) {
		flowview_db_execute('TRUNCATE plugin_flowview_ports');
		foreach($inserts as $i) {
			flowview_db_execute($i);
		}
	}
}

/**
 * @param mixed $tables
 *
 * @return void
 */
function flowview_drop_table($tables): void {
	global $config, $flowviewdb_default;

	flowview_connect();

	if (cacti_sizeof($tables)) {
		foreach($tables as $table) {
			flowview_db_execute("DROP TABLE IF EXISTS $table");
		}
	}
}

/**
 * @param mixed $data
 *
 * @return bool
 */
function flowview_graph_button($data): bool {
	global $config, $timespan, $graph_timeshifts;

	static $flow_hosts = [];
	static $flow_hosts_map = [];
	static $flowview_default_filter;

	$flowview_default_filter = read_config_option('flowview_default_filter');

	flowview_connect();

	if (get_current_page() != 'graph_view.php') {
		return false;
	}

	/* set the default filter if the admin had not */
	if (empty($flowview_default_filter)) {
		/* no default filter defined, so use the first enabled one */
		$enabled = flowview_filter_enabled_sql();

		$flowview_default_filter = flowview_db_fetch_cell('SELECT id
			FROM plugin_flowview_queries' .
			($enabled != '' ? ' WHERE ' . $enabled : '') . '
			ORDER BY id
			LIMIT 1');

		if ($flowview_default_filter > 0) {
			set_config_option('flowview_default_filter', $flowview_default_filter);
		} else {
			return false;
		}
	}

	/* from the local graph id, get the host id */
	$local_graph_id = $data[1]['local_graph_id'];

	$host_id = db_fetch_cell_prepared('SELECT host_id
		FROM graph_local
		WHERE id = ?',
		[$local_graph_id]);

	/* get all the IP addresses and hostname for various streams */
	if (!cacti_sizeof($flow_hosts)) {
		$flow_hosts = flowview_db_fetch_assoc('SELECT fvs.device_id AS id, fvs.ex_addr,
			fvq.ex_addr AS qex_addr, SUBSTRING_INDEX(fvs.name, ".", 1) AS name
			FROM plugin_flowview_device_streams AS fvs
			LEFT JOIN plugin_flowview_queries AS fvq
			ON fvs.device_id = fvq.device_id
			ORDER BY qex_addr DESC');
	}

	$sql_where1   = '';
	$sql_where2   = '';
	$sql_params   = [];

	/**
	 * Find an elegant way to match the queries stream clients
	 * with the Cacti hosts by first getting the list of
	 * all the possible combinations for hostname and ip.
	 *
	 * If there are not streams working, just ignore this
	 * and return.
	 */
	if (cacti_sizeof($flow_hosts)) {
		$i = 0;
		$sql_params1 = [];
		$sql_params2 = [];

		foreach($flow_hosts as $id => $host) {
			if ($i == 0) {
				$sql_params1[] = $local_graph_id;
				$sql_where1 .= " AND ((hostname = ? OR hostname = ? OR hostname LIKE ?)";
			} else {
				$sql_where1 .= " OR (hostname = ? OR hostname = ? OR hostname LIKE ?)";
			}


			$sql_params1[] = $host['ex_addr'];
			$sql_params1[] = $host['name'];
			$sql_params1[] = $host['name'] . '.%';

			if ($i == 0) {
				$sql_params2[] = $local_graph_id;
				$sql_where2 .= " AND ((description = ? OR description = ? OR description LIKE ?)";
			} else {
				$sql_where2 .= " OR (description = ? OR description = ? OR description LIKE ?)";
			}


			$sql_params2[] = $host['ex_addr'];
			$sql_params2[] = $host['name'];
			$sql_params2[] = $host['name'] . '.%';

			$i++;
		}

		$sql_where1 .= ')';
		$sql_where2 .= ')';

		$sql_params = array_merge($sql_params1, $sql_params2);
	} else {
		return false;
	}

	/**
	 * Now we will attempt to find a query with a valid stream
	 * or ex_addr in the database and set that.  First we get
	 * a list of all host id's and either the hostname or the
	 * description as the ex_addr.
	 *
	 * We will then try to align on the first matche between
	 * the Cacti host and the ex_addr of the stream.
	 */
	$host_data = array_rekey(
		db_fetch_assoc_prepared("SELECT h.id, h.hostname AS ex_addr
			FROM graph_local AS gl
			INNER JOIN host AS h
			ON h.id = gl.host_id
			WHERE gl.id = ?
			$sql_where1
			UNION
			SELECT h.id, h.description AS ex_addr
			FROM graph_local AS gl
			INNER JOIN host AS h
			ON h.id = gl.host_id
            WHERE gl.id = ?
			$sql_where2",
			$sql_params),
		'ex_addr', 'id'
	);

	/**
	 * If the $host_data array is not empty, then we have
	 * at least one host that matches the ex_addr information
	 * from a filter.  So, let's look for it.
	 */
	if (cacti_sizeof($host_data)) {
		$query_data = false;

		/* if the setting is not already cached, search */
		if (!isset($flow_hosts_map[$host_id])) {
			$flow_hosts_map[$host_id] = false;

			foreach($host_data as $ex_addr => $hd_host_id) {
				/* trim the domains from the ex_addr */
				if (!is_ipaddress($ex_addr)) {
					$ex_addr = explode('.', $ex_addr)[0];
				}

				foreach($flow_hosts as $host) {
					if ($host['ex_addr'] == $ex_addr) {
						/* scope the drilldown to this host's Listener and Stream, not
						 * just any Filter for the Listener, and leave it false when no
						 * scoped Filter matches so the link is omitted below */
						$filter = flowview_graph_button_filter((int) $host['id'], (string) $host['ex_addr']);

						if (cacti_sizeof($filter)) {
							$flow_hosts_map[$host_id] = $filter;
						}

						break;
					}
				}

				if ($flow_hosts_map[$host_id] !== false) {
					break;
				}
			}

			$query_data = $flow_hosts_map[$host_id];
		} else {
			$query_data = $flow_hosts_map[$host_id];
		}

		if ($query_data === false || empty($query_data['id'])) {
			return false;
		}

		/* Link to the saved Filter that is scoped to this graph's exporter.  The
		 * report page now reads the Listener and Stream from the Filter itself,
		 * so the old ex_addr/device_id overrides are no longer sent, and the link
		 * is omitted above when no Filter matches rather than showing every
		 * exporter under the default Filter. */
		$url = $config['url_path'] . "plugins/flowview/flowview.php?action=view&query={$query_data['id']}&timespan=session";

		/* initialize settings from the database if they are not set already */
		if (cacti_sizeof($query_data)) {
			$columns = [
				'includeif',
				'sortfield',
				'cutofflines',
				'cutoffoctets',
				'printed',
				'statistics',
				'resolve',
				'graph_type',
				'graph_height',
				'panel_table',
				'panel_bytes',
				'panel_packets',
				'panel_flows'
			];

			foreach($columns as $c) {
				if (strpos($c, 'panel') !== false) {
					$rv  = str_replace('panel_', '', $c);

					if ($query_data[$c] == 'on') {
						$url .= "&$rv=true";
					} else {
						$url .= "&$rv=false";
					}
				} elseif ($c == 'resolve') {
					if ($query_data[$c] == 'on') {
						$url .= "&domains=true";
					} else {
						$url .= "&domains=false";
					}
				} elseif ($c == 'printed' && $query_data[$c] > 0) {
					$url .= "&report=p{$query_data[$c]}";
				} elseif ($c == 'statistics' && $query_data[$c] > 0) {
					$url .= "&report=s{$query_data[$c]}";
				} else {
					if (!isset($query_data[$c])) {
						return false;
					}
					$url .= "&$c={$query_data[$c]}";
				}
			}

			$url .= "&predefined_timespan=0";
		}

		//cacti_log("The URL is this:" . $url);

		if (api_user_realm_auth('flowview.php') && !empty($host_id)) {
			print '<a class="iconLink flowview" href="' .  html_escape($url) . '" title="' . __esc('NetFlow', 'flowview') . '"><i class="deviceRecovering fas fa-water"></i></a><br>';
		}
	}
	return true;
}

/**
 * Removes files and directories that a previous version of this plugin
 * shipped but that have since moved or been deleted, using the tombstone
 * and whitelist lists in manifest.json. Whitelisted (user-data) paths and
 * any VCS metadata (.git*) are never touched; the dev-only tests/ tree is
 * removed. Any path that resolves outside the plugin directory (a tampered
 * manifest.json) is refused, and any file/directory that cannot be removed
 * (e.g. read-only) is reported to the Cacti log. Any top-level entry that is
 * neither expected nor a tombstone nor whitelisted is logged to the Cacti
 * log and left in place. Called on a plugin version change.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to resolve
 *                       the plugin directory.
 */
function flowview_prune_files(): void {
	global $config;

	$plugin_dir    = $config['base_path'] . '/plugins/flowview';
	$manifest_path = $plugin_dir . '/manifest.json';

	if (!is_readable($manifest_path)) {
		return;
	}

	$manifest = json_decode((string) file_get_contents($manifest_path), true);

	if (!is_array($manifest)) {
		cacti_log('WARNING: flowview manifest.json could not be parsed; skipping file prune', false, 'FLOWVIEW');

		return;
	}

	$tombstones = isset($manifest['tombstones']) && is_array($manifest['tombstones']) ? $manifest['tombstones'] : [];
	$expected   = isset($manifest['expected'])   && is_array($manifest['expected'])   ? $manifest['expected']   : [];
	$whitelist  = isset($manifest['whitelist'])  && is_array($manifest['whitelist'])  ? $manifest['whitelist']  : [];

	$protected = function (string $rel) use ($whitelist): bool {
		if (strncmp($rel, '.git', 4) === 0 || strncmp($rel, '.md', 3) === 0) {
			return true;
		}

		foreach ($whitelist as $entry) {
			$entry = trim((string) $entry, '/');

			if ($entry !== '' && ($rel === $entry
				|| strncmp($rel, $entry . '/', strlen($entry) + 1) === 0
				|| strncmp($entry, $rel . '/', strlen($rel) + 1) === 0)) {
				return true;
			}
		}

		return false;
	};

	// Security: resolve the plugin directory so a tampered manifest.json
	// cannot steer the prune outside of it.
	$plugin_real = realpath($plugin_dir);

	// Remove tombstoned (moved/deleted) paths plus the dev-only tests/
	// tree and the phpunit.xml test configuration.
	$remove   = $tombstones;
	$remove[] = 'tests/';
	$remove[] = 'phpunit.xml';

	foreach ($remove as $rel) {
		$rel = trim((string) $rel, '/');

		if ($rel === '' || $protected($rel)) {
			continue;
		}

		// A tombstone must never contain '.'/'..' segments; a tampered manifest
		// could use them to escape the plugin directory or target its root.
		$segments = explode('/', $rel);

		if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
			cacti_log(sprintf('WARNING: flowview prune refused to remove %s: path contains a traversal segment (tampered manifest.json?)', $rel), false, 'FLOWVIEW');

			continue;
		}

		$path = $plugin_dir . '/' . $rel;

		if (!is_link($path) && !file_exists($path)) {
			continue;
		}

		// Refuse any path that, after resolving symlinks and ../ segments,
		// escapes the plugin directory (protects user data from a tampered
		// manifest.json).
		$anchor = is_link($path) ? dirname($path) : $path;
		$real   = realpath($anchor);

		if ($real === false || ($real !== $plugin_real && strncmp($real, $plugin_real . DIRECTORY_SEPARATOR, strlen((string) $plugin_real) + 1) !== 0)) {
			cacti_log(sprintf('WARNING: flowview prune refused to remove %s: path resolves outside the plugin directory (tampered manifest.json?)', $rel), false, 'FLOWVIEW');

			continue;
		}

		if (is_dir($path) && !is_link($path)) {
			$removed = flowview_rmtree($path);
		} else {
			$removed = @unlink($path);
		}

		if (!$removed) {
			cacti_log(sprintf('WARNING: flowview upgrade could not remove %s (check file/directory permissions)', $rel), false, 'FLOWVIEW');
		}
	}

	// Surface any top-level entry the manifest does not account for.
	$known = [];

	foreach (array_merge($expected, $tombstones) as $entry) {
		$top = explode('/', trim((string) $entry, '/'))[0];

		if ($top !== '') {
			$known[$top] = true;
		}
	}

	$entries = scandir($plugin_dir);

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml' || $protected($entry) || isset($known[$entry])) {
			continue;
		}

		cacti_log(sprintf('WARNING: flowview upgrade found a file/directory not described in manifest.json: %s (left in place)', $entry), false, 'FLOWVIEW');
	}
}

/**
 * Recursively deletes a directory and its contents. Symlinks are removed
 * without being followed. Helper for flowview_prune_files().
 *
 * @param string $dir Absolute path to the directory to remove.
 *
 * @return bool True if the directory and everything under it was removed;
 *              false if any entry could not be deleted.
 */
function flowview_rmtree(string $dir): bool {
	$entries = scandir($dir);
	$ok      = true;

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			if (!flowview_rmtree($path)) {
				$ok = false;
			}
		} elseif (!@unlink($path)) {
			$ok = false;
		}
	}

	if (!@rmdir($dir)) {
		$ok = false;
	}

	return $ok;
}
