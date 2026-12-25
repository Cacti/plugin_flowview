<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
// Probe collectors as a web server without the posix extension does: run with posix_kill() disabled.
if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
	exit(1);
}
error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});
$driver = function_exists('xdebug_start_code_coverage');
if ($driver) {
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
}
require dirname(__DIR__, 2) . '/includes/capture.php';
$result = [
	'posix'    => function_exists('posix_kill'),
	// this script still runs, but can not be signalled from here
	'running'  => flowview_capture_process_state(getmypid(), 'capture-without-posix.php'),
	'reused'   => flowview_capture_process_state(getmypid(), 'flow_collector.php'),
	'gone'     => flowview_capture_process_state(999999999),
	'coverage' => [],
];
if ($driver) {
	$result['coverage'] = xdebug_get_code_coverage();
	xdebug_stop_code_coverage();
}
file_put_contents($argv[1], json_encode($result, JSON_THROW_ON_ERROR));
