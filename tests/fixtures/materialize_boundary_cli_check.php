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

/*
 * Stand in for cli_check.php in a temporary Cacti tree. The actual copied CLI
 * has already declared its functions, but no real Cacti bootstrap or database
 * is opened. Every database result comes from the existing unit bootstrap.
 */
require $argv[1];

plugin_test_reset();

$mode   = $argv[2];
$filter = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['__test_translations'] = $filter['translations'] ?? [];

if ($mode == 'dry-run') {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [$filter]);
} elseif ($mode != 'requests' && $mode != 'relay') {
	plugin_test_queue_db_result('db_fetch_row_prepared', $filter);
}

ob_start();

if ($mode == 'requests') {
	materialize_report_requests($filter['outcomes']);
	$result = 0;
} elseif ($mode == 'relay') {
	$pipe   = fopen('php://memory', 'w+');
	$buffer = '';

	fwrite($pipe, $filter['first']);
	rewind($pipe);
	materialize_relay_output($pipe, $buffer);

	$partial = $buffer;

	ftruncate($pipe, 0);
	rewind($pipe);
	fwrite($pipe, $filter['rest']);
	rewind($pipe);
	materialize_relay_output($pipe, $buffer, true);

	$result = ['partial' => $partial, 'error' => $GLOBALS['materialize_child_error'] ?? ''];
} elseif ($mode == 'runner') {
	$result = materialize_run_filter([
		'query_id'         => 4, 'partitions' => '', 'modes' => 'on,off',
		'purge_partitions' => 'plugin_flowview_raw_2024001',
	], 4, false);
} elseif ($mode == 'dry-run') {
	$result = materialize_dry_run([4], [], false);
} else {
	$result = materialize_run_worker(4, $mode, 1704067200, 1704153600);
}

$output = ob_get_clean();

print json_encode([
	'result'   => $result, 'output' => $output,
	'calls'    => $GLOBALS['__test_db_calls'],
	'messages' => $GLOBALS['__test_messages'], 'exec' => $GLOBALS['__test_exec'],
], JSON_THROW_ON_ERROR);

exit(0);
