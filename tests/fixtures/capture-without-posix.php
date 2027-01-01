<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
// Probe collectors as a web server without the posix extension does: run with posix_kill() disabled.
if (PHP_SAPI !== 'cli' || count($argv) !== 3) {
	exit(1);
}
error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});
require dirname(__DIR__) . '/bootstrap-unit.php';

// The command line names the live collector. The second listener has no PID.
plugin_test_queue_db_result('db_fetch_assoc', []);
plugin_test_queue_db_result('db_fetch_assoc_prepared', [
	['taskname' => 'child_1', 'taskid' => 1, 'pid' => getmypid()],
	['taskname' => 'child_2', 'taskid' => 1, 'pid' => 0],
]);

$driver = function_exists('xdebug_start_code_coverage');

if ($driver) {
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
}
require dirname(__DIR__, 2) . '/includes/capture.php';
$result = [
	'posix'        => function_exists('posix_kill'),
	'running'      => flowview_capture_process_state(getmypid()),
	'reused'       => flowview_capture_process_state(getmypid(), 'flow-capture'),
	'missing'      => flowview_capture_process_state(999999999),
	'changes'      => flowview_capture_apply_listener_changes(),
	'unregistered' => $GLOBALS['__test_unregistered'],
	'coverage'     => [],
];

if ($driver) {
	$result['coverage'] = xdebug_get_code_coverage();
	xdebug_stop_code_coverage();
}
file_put_contents($argv[1], json_encode($result, JSON_THROW_ON_ERROR));
