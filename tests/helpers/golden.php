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
 * Characterisation ("golden") test support.
 *
 * A golden test runs a function against the unit bootstrap's fake database
 * and records everything it did: what it returned, what it printed, every
 * database call with its SQL text and parameters, what it logged, the
 * messages it raised, the PHP notices and warnings it caused, and the request
 * and session state it left behind.  The trace is compared with one recorded
 * from the code before it was refactored, in tests/fixtures/golden/.
 *
 * Re-record a trace only in a commit that means to change behaviour, with
 * FLOWVIEW_GOLDEN_UPDATE=1 in the environment, and check that its diff
 * touches only the cases that change.
 */

/**
 * Run a callable and record what it did.
 *
 * @param callable $fn Called with no arguments; its return value is recorded.
 *
 * @return array<string, mixed>
 */
function flowview_golden_capture(callable $fn): array {
	$GLOBALS['__test_db_calls']            = array();
	$GLOBALS['__test_cacti_log']           = array();
	$GLOBALS['__test_cacti_log_print']     = array();
	$GLOBALS['__test_messages']            = array();
	$GLOBALS['__test_html']                = array();
	$GLOBALS['__test_exec']                = array();
	$GLOBALS['__test_javascript_messages'] = array();

	$notices = array();

	set_error_handler(function ($errno, $errstr) use (&$notices) {
		$notices[] = array($errno, $errstr);

		return true;
	});

	$exception = null;
	$return    = null;

	ob_start();

	try {
		$return = $fn();
	} catch (Throwable $e) {
		$exception = get_class($e) . ': ' . $e->getMessage();
	} finally {
		$output = ob_get_clean();

		restore_error_handler();
	}

	$db = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		$db[] = array(
			'fn'     => $call['fn'],
			'sql'    => $call['sql'] ?? null,
			'params' => $call['params'] ?? null,
		);
	}

	$trace = array(
		'return'    => $return,
		'output'    => $output,
		'exception' => $exception,
		'db'        => $db,
		'log'       => $GLOBALS['__test_cacti_log'],
		'messages'  => $GLOBALS['__test_messages'],
		'html'      => $GLOBALS['__test_html'],
		'exec'      => $GLOBALS['__test_exec'],
		'js'        => $GLOBALS['__test_javascript_messages'],
		'notices'   => $notices,
		'request'   => $_REQUEST,
		'session'   => $_SESSION ?? null,
	);

	return flowview_golden_normalise($trace);
}

/**
 * Replace what changes from run to run (wall-clock timings and times) and
 * round-trip the trace through JSON, so a recorded and a live trace compare
 * like with like.
 *
 * @param array<string, mixed> $trace
 *
 * @return array<string, mixed>
 */
function flowview_golden_normalise(array $trace): array {
	$json = json_encode($trace, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);

	$json = preg_replace('/Time:[0-9]+\.[0-9]+/', 'Time:<elapsed>', $json);
	$json = preg_replace('/parallel_database_query_temp_[0-9]+/', 'parallel_database_query_temp_<now>', $json);

	return json_decode($json, true);
}

/**
 * Compare a trace with the recorded one, or record it.
 *
 * @param string               $suite File name, under tests/fixtures/golden, without .json.
 * @param string               $case  The case within the suite.
 * @param array<string, mixed> $trace From flowview_golden_capture().
 *
 * @return void
 */
function flowview_golden_assert(string $suite, string $case, array $trace): void {
	$path = __DIR__ . '/../fixtures/golden/' . $suite . '.json';

	if (getenv('FLOWVIEW_GOLDEN_UPDATE') === '1') {
		$recorded = is_readable($path) ? json_decode((string) file_get_contents($path), true) : array();

		$recorded[$case] = $trace;

		ksort($recorded);

		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0775, true);
		}

		file_put_contents($path, json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n");
	}

	$recorded = json_decode((string) file_get_contents($path), true);

	expect($recorded)->toHaveKey($case);
	expect($trace)->toBe($recorded[$case]);
}
