<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Test bootstrap.
 *
 * FlowView's sources expect to be included by Cacti, which has already
 * defined the db_*, request-variable, and logging helpers as plain global
 * functions. Nothing here talks to a database or a network: each Cacti
 * function is declared as a stub that records the call in
 * $GLOBALS['__test_db_calls'] and hands back a safe (optionally queued)
 * default via plugin_test_queue_db_result()/plugin_test_db_result().
 *
 * The CI workflow checks out a pinned Cacti release next to this plugin so
 * Pest runs against Cacti's own Composer-managed vendor tree (Pest/PHPUnit)
 * instead of a vendor tree local to this plugin. The version check below
 * makes sure that checkout actually matches what tests/.cacti-version
 * expects before any plugin source is loaded.
 *
 * Guarding every declaration with function_exists() keeps this file usable
 * if a future integration suite loads real Cacti first.
 */

$cacti_root = dirname(__DIR__, 3);
$autoload   = $cacti_root . '/include/vendor/autoload.php';
$version    = $cacti_root . '/include/cacti_version';
$expected   = __DIR__ . '/.cacti-version';

if (!is_readable($autoload)) {
	throw new RuntimeException("Cacti Composer autoloader is not readable: $autoload");
}

if (!is_readable($version)) {
	throw new RuntimeException("Cacti version file is not readable: $version");
}

if (!is_readable($expected)) {
	throw new RuntimeException("Expected Cacti version file is not readable: $expected");
}

$cacti_version    = trim((string) file_get_contents($version));
$expected_version = trim((string) file_get_contents($expected));

if ($cacti_version === '') {
	throw new RuntimeException("Cacti version file is empty: $version");
}

if ($expected_version === '') {
	throw new RuntimeException("Expected Cacti version file is empty: $expected");
}

// The CI workflow tracks a moving branch (1.2.x or develop) rather than a pinned release, so any actual version is accepted.
if (!in_array($expected_version, array('1.2.x', 'develop'), true) && $cacti_version !== $expected_version) {
	throw new RuntimeException("Expected Cacti $expected_version, found $cacti_version in $version");
}

require_once $autoload;

if (!defined('CACTI_VERSION')) {
	define('CACTI_VERSION', $cacti_version);
}

/*
 * base_path has to point at the Cacti root two levels above this plugin:
 * flowview's source files build include paths from it at runtime.
 */
$GLOBALS['config'] = array(
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => $cacti_version,
	'cacti_server_os' => 'unix',
);

$GLOBALS['__test_db_calls']   = array();
$GLOBALS['__test_db_results'] = array();
$GLOBALS['__test_config']     = array();
$GLOBALS['__test_messages']   = array();
$GLOBALS['__test_tables']     = array();

if (!function_exists('plugin_test_reset')) {
	function plugin_test_reset() {
		$GLOBALS['__test_db_calls']   = array();
		$GLOBALS['__test_db_results'] = array();
		$GLOBALS['__test_config']     = array();
		$GLOBALS['__test_messages']   = array();
		$GLOBALS['__test_user_settings'] = array();
		$GLOBALS['__test_csrf_valid'] = true;
		$GLOBALS['__test_translations'] = array();
		$GLOBALS['__test_columns']    = array();
		$GLOBALS['__test_exec']       = array();
		$GLOBALS['__test_get_timespan'] = null;
		$GLOBALS['__test_report_format_loader'] = null;
		$GLOBALS['__test_tables']     = array();
		$GLOBALS['__test_processes']  = array();
		$GLOBALS['__test_process_rivals']        = array();
		$GLOBALS['__test_registry_insert_fails'] = false;
		$GLOBALS['__test_registry_read_fails']   = false;
		$GLOBALS['__test_fail_sql']   = array();
		$GLOBALS['__test_user_realms'] = null;
		$GLOBALS['flowview_locks_held'] = array();
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		$_SESSION = array();
		unset($GLOBALS['flowview_filter_md5sums'], $GLOBALS['flowview_partition_bounds']);
	}
}

if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['__test_exec'][]     = array($filename, $args);
		$GLOBALS['__test_db_calls'][] = ['fn' => 'exec_background', 'sql' => $filename, 'params' => [$args]];
	}
}

if (!function_exists('cacti_escapeshellarg')) {
	function cacti_escapeshellarg($string) {
		return "'" . str_replace("'", "'\\''", (string) $string) . "'";
	}
}

if (!function_exists('cacti_escapeshellcmd')) {
	function cacti_escapeshellcmd($string) {
		return escapeshellcmd((string) $string);
	}
}

if (!function_exists('plugin_test_queue_db_result')) {
	function plugin_test_queue_db_result($function, $result) {
		if (!isset($GLOBALS['__test_db_results'][$function])) {
			$GLOBALS['__test_db_results'][$function] = array();
		}
		$GLOBALS['__test_db_results'][$function][] = $result;
	}
}

if (!function_exists('plugin_test_db_calls')) {
	/* the database calls of one function whose SQL contains $like */
	function plugin_test_db_calls(string $fn, string $like): array {
		return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) use ($fn, $like) {
			return $call['fn'] == $fn && strpos($call['sql'], $like) !== false;
		}));
	}
}

if (!function_exists('plugin_test_queue_slices')) {
	// Queue the answer to the query that lists the raw partitions with an app_id column (or the legacy NBAR slices).
	function plugin_test_queue_slices(array $tables) {
		plugin_test_queue_db_result('db_fetch_assoc', array_map(fn ($table) => array('Tables_in_cacti (plugin_flowview_nbar_data_%)' => $table), $tables));
	}
}

if (!function_exists('fv_nbar_data_table')) {
	/* the raw flow partition the collector stores flows exported at a time in, as get_sql_prefix() names it */
	function fv_nbar_data_table(int $time): string {
		$suffix = date('Y', $time) . substr('000' . date('z', $time), -3);

		if ((string) read_config_option('flowview_partition') !== '0') {
			$suffix .= date('H', $time);
		}

		return 'plugin_flowview_raw_' . $suffix;
	}
}

if (!function_exists('plugin_test_db_result')) {
	function plugin_test_db_result($function, $default) {
		if (!empty($GLOBALS['__test_db_results'][$function])) {
			$result = array_shift($GLOBALS['__test_db_results'][$function]);
			return $result instanceof Closure ? $result() : $result;
		}
		return $default;
	}
}

if (!function_exists('plugin_test_lock_events')) {
	/* the FlowView locks registered and unregistered so far, as 'register lock_x' and 'unregister lock_x' */
	function plugin_test_lock_events(): array {
		$events = array();

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if (in_array($call['fn'], array('register_process_start', 'unregister_process'), true) && $call['sql'] === 'flowview' && str_starts_with((string) $call['params'][0], 'lock_')) {
				$events[] = ($call['fn'] === 'register_process_start' ? 'register ' : 'unregister ') . $call['params'][0];
			}
		}

		return $events;
	}

	/* the FlowView locks the registry holds now */
	function plugin_test_held_locks(): array {
		$held = array();

		foreach (array_keys($GLOBALS['__test_processes']) as $key) {
			[$type, $task] = explode('|', $key);

			if ($type === 'flowview' && str_starts_with($task, 'lock_')) {
				$held[] = $task;
			}
		}

		return $held;
	}

	/* the calls that are not a lock */
	function plugin_test_unlocked_calls(): array {
		return array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => !in_array($call['fn'], array('register_process_start', 'unregister_process'), true)));
	}
}

if (!function_exists('plugin_test_hold_lock')) {
	/* a FlowView lock another process holds in the process registry */
	function plugin_test_hold_lock(string $name) {
		$GLOBALS['__test_processes']['flowview|' . flowview_lock_task($name) . '|0'] = 1;
	}
}

if (!function_exists('plugin_test_queue_row')) {
	/* a process running the given arguments, once /proc shows them, as proc_open() returns before the child has run them */
	function plugin_test_spawn(array $argv, string $marker) {
		$process = proc_open($argv, array(), $pipes);
		$pid     = proc_get_status($process)['pid'];
		$until   = microtime(true) + 5;

		while (microtime(true) < $until && !str_contains((string) @file_get_contents('/proc/' . $pid . '/cmdline'), $marker)) {
			usleep(10000);
		}

		return array($process, $pid);
	}

	/* a row of the materialization queue, of Filter 4, as the database returns it */
	function plugin_test_queue_row(array $override = array()): array {
		return array_merge(array(
			'query_id' => '4', 'status' => 'queued', 'partitions' => '', 'run_partitions' => '', 'modes' => '', 'requeue' => '0',
			'next_partitions' => '', 'next_modes' => '', 'reason' => 'user', 'requested_by' => '1',
			'requested' => '1700000000', 'started' => '0', 'finished' => '0', 'heartbeat' => '0',
			'token' => '', 'pid' => '0', 'host' => '', 'attempts' => '0', 'message' => '', 'revision' => '3',
		), $override);
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql, $log = true, $conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute', 'sql' => $sql, 'params' => array(), 'conn' => $conn);
		/* a test can fail one statement by its text, whatever runs before it */
		if (in_array(trim($sql), $GLOBALS['__test_fail_sql'] ?? array(), true)) {
			return false;
		}
		return plugin_test_db_result('db_execute', true);
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array(), $log = true, $conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute_prepared', 'sql' => $sql, 'params' => $params, 'conn' => $conn);
		return plugin_test_db_result('db_execute_prepared', true);
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql, $log = true, $conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_assoc', 'sql' => $sql, 'params' => array(), 'conn' => $conn);
		return plugin_test_db_result('db_fetch_assoc', array());
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $conn = false) {
		/* the registry read-back of a lock: the registered pid, and any rival that registered alongside */
		if (str_starts_with($sql, 'SELECT pid') && str_contains($sql, 'FROM processes') && !str_contains($sql, 'taskname LIKE') && count($params) == 2) {
			if (!empty($GLOBALS['__test_registry_read_fails'])) {
				return false;
			}

			$key  = "{$params[0]}|{$params[1]}|0";
			$pids = array_merge(isset($GLOBALS['__test_processes'][$key]) ? array($GLOBALS['__test_processes'][$key]) : array(), $GLOBALS['__test_process_rivals'][$key] ?? array());

			return array_map(fn ($pid) => array('pid' => $pid), $pids);
		}

		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_assoc_prepared', 'sql' => $sql, 'params' => $params, 'conn' => $conn);
		return plugin_test_db_result('db_fetch_assoc_prepared', array());
	}
}

if (!function_exists('db_fetch_row')) {
	function db_fetch_row($sql, $log = true, $conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_row', 'sql' => $sql, 'params' => array(), 'conn' => $conn);
		return plugin_test_db_result('db_fetch_row', array());
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array(), $log = true, $conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_row_prepared', 'sql' => $sql, 'params' => $params, 'conn' => $conn);
		return plugin_test_db_result('db_fetch_row_prepared', array());
	}
}

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql, $column = '', $log = true, $conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_cell', 'sql' => $sql, 'params' => array(), 'conn' => $conn);
		return plugin_test_db_result('db_fetch_cell', str_contains($sql, '@@session.max_statement_time') ? '0' : '');
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array(), $column = '', $log = true, $conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_cell_prepared', 'sql' => $sql, 'params' => $params, 'conn' => $conn);
		/* flowview_db_column_exists_now(), answered from the same columns as db_column_exists() */
		if (str_contains($sql, 'FROM information_schema.COLUMNS') && str_contains($sql, 'AND COLUMN_NAME = ?') && count($params) == 2) {
			return db_column_exists($params[0], $params[1]) ? 1 : 0;
		}
		return plugin_test_db_result('db_fetch_cell_prepared', '');
	}
}

// $replacement mirrors core's real reconnect: false means the connection was
// still alive and $conn is left untouched; anything else is queued via
// plugin_test_queue_db_result('db_check_reconnect', ...) and written back.
// Queue false on 'db_check_reconnect_status' for a database that can not be reached.
if (!function_exists('db_check_reconnect')) {
	function db_check_reconnect(&$conn, $log = true) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_check_reconnect', 'conn' => $conn, 'log' => $log);

		$replacement = plugin_test_db_result('db_check_reconnect', false);

		if ($replacement !== false) {
			$conn = $replacement;
		}

		return plugin_test_db_result('db_check_reconnect_status', true);
	}
}

if (!function_exists('db_connect_real')) {
	function db_connect_real(...$args) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_connect_real', 'sql' => '', 'params' => $args, 'conn' => false);

		return plugin_test_db_result('db_connect_real', $GLOBALS['__test_connection'] ?? false);
	}
}

if (!function_exists('db_index_exists')) {
	function db_index_exists($table, $index) {
		return false;
	}
}

if (!function_exists('db_add_column')) {
	function db_add_column($table, $column, $log = true, $conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_add_column', 'sql' => $table, 'params' => $column, 'conn' => $conn);
		return plugin_test_db_result('db_add_column', true);
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column) {
		$exists = $GLOBALS['__test_columns'][$table][$column] ?? false;

		return $exists instanceof Closure ? $exists() : $exists;
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $data) {
		return true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'api_plugin_db_table_create', 'sql' => $table, 'params' => $data);
		return true;
	}
}

$GLOBALS['__test_registered_hooks'] = array();

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $subtype = '') {
		$GLOBALS['__test_registered_hooks'][] = array(
			'name'     => $plugin,
			'hook'     => $hook,
			'function' => $function,
			'file'     => $file,
		);

		return true;
	}
}

$GLOBALS['__test_registered_realms'] = array();

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($plugin, $file, $description, $enabled) {
		$GLOBALS['__test_registered_realms'][] = array(
			'name'        => $plugin,
			'file'        => $file,
			'description' => $description,
			'enabled'     => $enabled,
		);

		return true;
	}
}

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		return isset($GLOBALS['__test_config'][$name]) ? $GLOBALS['__test_config'][$name] : '';
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists($table, $log = true, $conn = false) {
		return isset($GLOBALS['__test_tables'][$table]) ? (bool) $GLOBALS['__test_tables'][$table] : true;
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
		$GLOBALS['__test_config'][$name] = $value;
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

/*
 * Like Cacti's __(), every argument after the text is a sprintf() argument
 * unless the last one is a registered text domain.  The plugin's domain is
 * not, so a text with placeholders and only a domain fails in Cacti, and the
 * stub must fail the same way.
 */
if (!function_exists('__')) {
	function __($text, ...$args) {
		if ($args) {
			$maybe_domain = end($args);
			// Cacti passes the text domain last; treat it as a domain only
			// when the test has registered translations for it, otherwise it
			// is a sprintf() argument like any other.
			if (is_string($maybe_domain) && isset($GLOBALS['__test_translations'][$maybe_domain])) {
				array_pop($args);
				$text = $GLOBALS['__test_translations'][$maybe_domain][$text] ?? $text;
			}
		}
		return $args ? vsprintf($text, $args) : $text;
	}
}

if (!function_exists('__esc')) {
	function __esc($text, ...$args) {
		return htmlspecialchars(__($text, ...$args), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

/*
 * Deterministic stand-in for Cacti's lib/time.php get_timespan().  In-process
 * tests only care that the span is populated (current_value_date1/2 for the
 * Filter editor, begin_now/end_now for the NBAR JSON responses), not the real
 * relative-window arithmetic, so a fixed window keeps those tests deterministic
 * and lets the Filter-editor and NBAR suites share one definition instead of
 * colliding over lib/time.php.  Isolated request fixtures that render real
 * pages need the genuine relative-window labels, so they define
 * FLOWVIEW_TEST_REAL_TIMESPAN before loading this bootstrap to opt out of the
 * stub and let nbar_report.php pull in the real lib/time.php.  A test that needs
 * to drive a specific window (for example to exercise the retention-boundary
 * branches of fv_nbar_timespan_options) can assign a callable to
 * $GLOBALS['__test_get_timespan'] to compute the span itself.
 */
if (!defined('FLOWVIEW_TEST_REAL_TIMESPAN') && !function_exists('get_timespan')) {
	function get_timespan(&$span, $now, $timespan, $first_weekdayid) {
		if (isset($GLOBALS['__test_get_timespan']) && is_callable($GLOBALS['__test_get_timespan'])) {
			($GLOBALS['__test_get_timespan'])($span, $now, $timespan, $first_weekdayid);
			return;
		}
		$span['current_value_date1'] = '2026-10-22 00:00';
		$span['current_value_date2'] = '2026-10-22 01:00';
		$span['begin_now']           = strtotime('2026-10-22 00:00');
		$span['end_now']             = strtotime('2026-10-22 01:00');
	}
}

/*
 * Stand-in for core's reports_load_format_file(), which a scheduled report
 * reaches.  It finds no format file unless a test sets
 * $GLOBALS['__test_report_format_loader'] to a callable to answer instead.
 */
if (!function_exists('reports_load_format_file')) {
	function reports_load_format_file($format_file, &$output, &$report_tag_included, &$theme): bool {
		if (isset($GLOBALS['__test_report_format_loader']) && is_callable($GLOBALS['__test_report_format_loader'])) {
			return ($GLOBALS['__test_report_format_loader'])($format_file, $output, $report_tag_included, $theme);
		}

		return false;
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$args = func_get_args();
		$GLOBALS["__test_cacti_log"][] = isset($args[0]) ? (string) $args[0] : "";
		$GLOBALS["__test_cacti_log_print"][] = (bool) $also_print;
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('cacti_count')) {
	function cacti_count($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('is_realm_allowed')) {
	// the signature of Cacti core (1.2.x and develop); every realm is allowed, unless a test names the realms of the user checked
	function is_realm_allowed($realm, $check_user = false) {
		if ($check_user !== false && isset($GLOBALS['__test_user_realms'])) {
			return in_array((int) $realm, $GLOBALS['__test_user_realms'][(int) $check_user] ?? array(), true);
		}

		return true;
	}
}

if (!function_exists('raise_message')) {
	function raise_message($id, $text = '', $level = 0) {
		$GLOBALS['__test_messages'][] = array($id, $text, $level);
	}
}

// the levels of raise_message(), as include/global_constants.php has them
foreach (['MESSAGE_LEVEL_NONE' => 0, 'MESSAGE_LEVEL_INFO' => 1, 'MESSAGE_LEVEL_WARN' => 2, 'MESSAGE_LEVEL_ERROR' => 3] as $level => $value) {
	if (!defined($level)) {
		define($level, $value);
	}
}

if (!function_exists('get_request_var')) {
	function get_request_var($name, $default = '') {
		return isset($_REQUEST[$name]) ? $_REQUEST[$name] : $default;
	}
}

if (!function_exists('get_nfilter_request_var')) {
	function get_nfilter_request_var($name, $default = '') {
		return get_request_var($name, $default);
	}
}

if (!function_exists('get_filter_request_var')) {
	// the signature of Cacti core (1.2.x and develop); the value is handed back as it was given, unfiltered
	function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
		return get_request_var($name);
	}
}

if (!function_exists('isset_request_var')) {
	function isset_request_var($name) {
		return isset($_REQUEST[$name]);
	}
}

if (!function_exists('set_request_var')) {
	function set_request_var($name, $value) {
		$_REQUEST[$name] = $value;
	}
}

if (!function_exists('is_ipaddress')) {
	// as Cacti 1.2.31 does, an IPv6 zone index is stripped before validating
	function is_ipaddress($value) {
		return filter_var(explode('%', (string) $value, 2)[0], FILTER_VALIDATE_IP) !== false;
	}
}

if (!function_exists('cacti_pton')) {
	function cacti_pton($cidr) {
		$parts = explode('/', $cidr, 2);
		if (count($parts) !== 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
			return array();
		}
		$ip   = inet_pton($parts[0]);
		$bits = (int) $parts[1];
		$max  = strlen($ip) * 8;
		if ($bits < 0 || $bits > $max) {
			return array();
		}
		$mask = str_repeat("\xff", intdiv($bits, 8));
		if ($bits % 8) {
			$mask .= chr((0xff << (8 - ($bits % 8))) & 0xff);
		}
		$mask = str_pad($mask, strlen($ip), "\0");
		return array('ip' => $ip, 'subnet' => $mask);
	}
}

if (!function_exists('array_rekey')) {
	function array_rekey($array, $key, $value) {
		$out = [];
		foreach (is_array($array) ? $array : [] as $row) {
			$out[$row[$key]] = is_array($value) ? array_intersect_key($row, array_flip($value)) : $row[$value];
		}
		return $out;
	}
}

if (!function_exists('db_format_index_create')) {
	function db_format_index_create($columns) {
		return implode(', ', array_map(function ($column) {
			return '`' . $column . '`';
		}, (array) $columns));
	}
}

if (!function_exists('db_get_global_variable')) {
	function db_get_global_variable($name) {
		return 'Barracuda';
	}
}

if (!function_exists('form_input_validate')) {
	function form_input_validate($value, $name, $regex, $optional, $error) {
		return $value;
	}
}

if (!function_exists('is_error_message')) {
	function is_error_message() {
		return !empty($GLOBALS['__test_error_message']);
	}
}

if (!function_exists('sql_save')) {
	function sql_save($array, $table, $key = 'id') {
		return isset($array['id']) ? $array['id'] : 1;
	}
}

if (!class_exists('FlowviewTestExit')) {
	/* thrown by the flowview_exit() stand in, so a test sees where a request ends */
	class FlowviewTestExit extends RuntimeException {
	}
}

if (!function_exists('flowview_exit')) {
	function flowview_exit(int $status = 0): void {
		throw new FlowviewTestExit('flowview_exit', $status);
	}
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', $GLOBALS['config']['base_path']);
}

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 6);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 1);
}

if (!defined('MESSAGE_LEVEL_INFO')) {
	define('MESSAGE_LEVEL_INFO', 0);
}

if (!function_exists('plugin_test_read_source')) {
	function plugin_test_read_source($relative_file) {
		$path = realpath(__DIR__ . '/../' . $relative_file);
		if ($path === false) {
			throw new RuntimeException("Unable to resolve required file: {$relative_file}");
		}

		$contents = file_get_contents($path);
		if ($contents === false) {
			throw new RuntimeException("Unable to read required file: {$relative_file}");
		}

		return $contents;
	}
}

/**
 * Load a plugin source file at global scope.
 *
 * Some plugin files define data as file-scope variables that the rest of
 * the plugin reads as globals, and they read $config while doing so.
 * Requiring them from inside a method would make both halves of that
 * method-local, so the require happens here and any variable the file
 * introduced is published to $GLOBALS.
 *
 * @param string $path Absolute path to the file.
 *
 * @return void
 */
function flowview_test_load($path) {
	global $config;

	$__before = get_defined_vars();

	require_once $path;

	foreach (get_defined_vars() as $__name => $__value) {
		if (!array_key_exists($__name, $__before) && strncmp($__name, '__', 2) !== 0) {
			$GLOBALS[$__name] = $__value;
		}
	}
}

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/database.php';

// Account preferences and CSRF use configurable fixtures, never a real account.
if (!function_exists('read_user_setting')) {
    function read_user_setting($name, $default = '', $force = false) {
        return $GLOBALS['__test_user_settings'][$name] ?? $default;
    }
}
if (!function_exists('set_user_setting')) {
    function set_user_setting($name, $value) {
        $GLOBALS['__test_user_settings'][$name] = $value;
    }
}
if (!function_exists('csrf_check')) {
    function csrf_check($fatal = true) {
        return $GLOBALS['__test_csrf_valid'] ?? true;
    }
}

if (!function_exists('register_process_start')) {
	function register_process_start($name, $type, $id = 0, $timeout = 300) {
		$GLOBALS['__test_db_calls'][] = ['fn' => 'register_process_start', 'sql' => $name, 'params' => [$type, $id, $timeout]];

		$key = "$name|$type|$id";

		if (!empty($GLOBALS['__test_db_results']['register_process_start'])) {
			$started = plugin_test_db_result('register_process_start', true);

			if ($started) {
				$GLOBALS['__test_processes'][$key] = getmypid();
			}

			return $started;
		}

		/* a registry: a task another process holds is refused */

		if (isset($GLOBALS['__test_processes'][$key])) {
			return false;
		}

		if (empty($GLOBALS['__test_registry_insert_fails'])) {
			$GLOBALS['__test_processes'][$key] = getmypid();
		}

		return true;
	}
}
if (!function_exists('unregister_process')) {
	function unregister_process($name, $type, $id = 0, $pid = -1) {
		$GLOBALS['__test_db_calls'][]     = ['fn' => 'unregister_process', 'sql' => $name, 'params' => [$type, $id, $pid]];
		$GLOBALS['__test_unregistered'][] = array($name, $type, $id);

		if (in_array($pid, array(-1, $GLOBALS['__test_processes']["$name|$type|$id"] ?? null), true)) {
			unset($GLOBALS['__test_processes']["$name|$type|$id"]);
		}
	}
}
if (!function_exists('exec_with_timeout')) {
	function exec_with_timeout($command, &$output, &$status, $timeout = 5) {
		$GLOBALS['__test_db_calls'][] = ['fn' => 'exec_with_timeout', 'sql' => '', 'params' => [$command, $timeout]];
		$status = plugin_test_db_result('exec_with_timeout', 0);
		return plugin_test_db_result('exec_with_timeout_result', null);
	}
}

if (!function_exists('db_affected_rows')) {
	function db_affected_rows($conn = false) {
		return plugin_test_db_result('db_affected_rows', 0);
	}
}
