<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
// Run only as a child process of the isolated unit test suite.
//
// Loads one FlowView management page as Cacti would, with the given request
// method, and records the writes it makes.  The page's own chdir() and
// require('./include/auth.php') resolve under a stand-in Cacti root in the
// scratch directory, whose include/auth.php and lib/utility.php are empty, so
// the page runs without a session or a database.
if (PHP_SAPI !== 'cli' || count($argv) !== 3) {
	exit(1);
}

/**
 * Record a save, which the bootstrap's stand-in does not.
 *
 * @param array  $array The columns to save.
 * @param string $table The table to save them to.
 * @param mixed  $key   The primary key column.
 *
 * @return int|string
 */
function sql_save($array, $table, $key = 'id') {
	$GLOBALS['__test_db_calls'][] = ['fn' => 'sql_save', 'sql' => $table, 'params' => $array];

	return $array['id'] ?: 7;
}

// the pages load lib/time.php themselves
define('FLOWVIEW_TEST_REAL_TIMESPAN', true);
require(dirname(__DIR__) . '/bootstrap-unit.php');
[$page, $method] = explode(':', $argv[1]);
$directory       = $argv[2];
$driver          = function_exists('pcov\\start') ? 'pcov' : (function_exists('xdebug_start_code_coverage') ? 'xdebug' : '');

if ($driver === 'pcov') {
	\pcov\start();
} elseif ($driver === 'xdebug') {
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
}
register_shutdown_function(static function () use ($directory, $driver) {
	$coverage = [];

	if ($driver === 'pcov') {
		\pcov\stop();
		$coverage = \pcov\collect();
	} elseif ($driver === 'xdebug') {
		$coverage = xdebug_get_code_coverage();
		xdebug_stop_code_coverage();
	}
	file_put_contents($directory . '/result.json', json_encode(['calls' => $GLOBALS['__test_db_calls'], 'messages' => $GLOBALS['__test_messages'], 'footer' => $GLOBALS['__test_footer_rendered'] ?? false, 'coverage' => $coverage]));
});

// the stand-in Cacti root the page changes to
$root = $directory . '/root';
mkdir($root . '/include', 0700, true);
mkdir($root . '/lib', 0700, true);
mkdir($root . '/plugins/flowview', 0700, true);
file_put_contents($root . '/include/auth.php', '<?php');
file_put_contents($root . '/lib/utility.php', '<?php');
file_put_contents($root . '/lib/timespan_settings.php', '<?php');
symlink($config['base_path'] . '/lib/time.php', $root . '/lib/time.php');
symlink(dirname(__DIR__, 2) . '/includes', $root . '/plugins/flowview/includes');
symlink(dirname(__DIR__, 2) . '/setup.php', $root . '/plugins/flowview/setup.php');
chdir($root . '/plugins/flowview');

flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
$config['base_path'] = $root;
$config['poller_id'] = 1;

/**
 * Stand in for Cacti's default action.
 *
 * @return void
 */
function set_default_action(): void {
	if (!isset($_REQUEST['action'])) {
		$_REQUEST['action'] = '';
	}
}

/**
 * Stand in for Cacti's check of the serialized selection of a list page.
 *
 * @param string $items The serialized ids.
 *
 * @return array|false
 */
function sanitize_unserialize_selected_items($items) {
	return unserialize($items, ['allowed_classes' => false]);
}

/**
 * Stand in for Cacti's OR list of ids.
 *
 * @param array  $items  The ids.
 * @param string $column The column.
 *
 * @return string
 */
function array_to_sql_or($items, $column): string {
	return '(' . $column . ' IN (' . implode(',', array_map('intval', $items)) . '))';
}

/**
 * Record that a page was drawn.
 *
 * @return void
 */
function top_header(): void {
	$GLOBALS['__test_header_rendered'] = true;
}

/**
 * Record that a page was finished.
 *
 * @return void
 */
function bottom_footer(): void {
	$GLOBALS['__test_footer_rendered'] = true;
}

/**
 * The report formats of a Schedule.
 *
 * @return array
 */
function reports_get_format_files(): array {
	return [];
}

$_SERVER['REQUEST_METHOD'] = $method;

// each page's request that changes something, as its form posts it
$requests = [
	'filters-actions'   => ['flowview_filters.php', ['action' => 'actions', 'drp_action' => '3', 'selected_items' => serialize([4])]],
	'filters-save'      => ['flowview_filters.php', ['action' => 'save', 'id' => '4', 'name' => 'Top Talkers', 'device_id' => '0', 'template_id' => '-1', 'timespan' => '3', 'date1' => '', 'date2' => '', 'statistics' => '10', 'printed' => '0', 'sortfield' => 'bytes', 'cutofflines' => '20', 'cutoffoctets' => '0', 'includeif' => '0', 'resolve' => 'Y', 'graph_type' => 'bar', 'graph_height' => '400', 'panel_table' => 'on']],
	'schedules-actions' => ['flowview_schedules.php', ['action' => 'actions', 'drp_action' => '1', 'selected_items' => serialize([4])]],
	'schedules-save'    => ['flowview_schedules.php', ['action' => 'save', 'id' => '0', 'title' => 'Daily', 'query_id' => '4', 'sendinterval' => '86400', 'timeout' => '60', 'start' => '2026-01-01 00:00', 'email' => 'noc@example.com', 'notification_list' => '0', 'format_file' => '', 'enabled' => 'on']],
	'devices-actions'   => ['flowview_devices.php', ['action' => 'actions', 'drp_action' => '1', 'selected_items' => serialize([4])]],
	'devices-save'      => ['flowview_devices.php', ['action' => 'save', 'id' => '0', 'name' => 'Edge', 'cmethod' => '1', 'bind_address' => '', 'allowfrom' => '0', 'port' => '2055', 'protocol' => 'UDP', 'enabled' => 'on']],
	'databases-actions' => ['flowview_databases.php', ['action' => 'actions', 'drp_action' => '1', 'selected_items' => serialize([4])]],
];

[$file, $_REQUEST] = $requests[$page];
$_POST             = $method === 'POST' ? $_REQUEST : [];

if ($page === 'schedules-save') {
	// the Filter the Schedule sends exists
	plugin_test_queue_db_result('db_fetch_cell_prepared', '1');
}

try {
	require(dirname(__DIR__, 2) . '/' . $file);
} catch (FlowviewTestExit $e) {
	// the request ended where the page called flowview_exit()
}
