<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
// Run only as a child process of the isolated unit test suite, whose TMPDIR is the
// temporary directory of the import. PHP looks that directory up once per process.
if (PHP_SAPI !== 'cli' || count($argv) !== 3) {
	exit(1);
}
require(dirname(__DIR__) . '/bootstrap-unit.php');
$directory = $argv[2];
$driver    = function_exists('pcov\\start') ? 'pcov' : (function_exists('xdebug_start_code_coverage') ? 'xdebug' : '');

if ($driver === 'pcov') {
	\pcov\start();
} elseif ($driver === 'xdebug') {
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
}
flowview_test_load(dirname(__DIR__, 2) . '/includes/database.php');
flowview_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

// the failed mkdir() raises a warning besides the result
set_error_handler(static fn () => true);

$imported = flowview_check_databases('altdb', true, 'file://' . $directory);

$coverage = [];

if ($driver === 'pcov') {
	\pcov\stop();
	$coverage = \pcov\collect();
} elseif ($driver === 'xdebug') {
	$coverage = xdebug_get_code_coverage();
	xdebug_stop_code_coverage();
}
file_put_contents($directory . '/result.json', json_encode(['imported' => $imported, 'locks' => $GLOBALS['__test_processes'], 'log' => $GLOBALS['__test_cacti_log'], 'calls' => $GLOBALS['__test_db_calls'], 'coverage' => $coverage]));
