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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

it('uses a fresh child heartbeat and falls back for stale or unknown listeners', function () {
	$procs = ['child_5' => ['pid' => 4242, 'age' => 600]];

	expect(flowview_listener_process_status(5, $procs, 600))->toBe(['known' => true, 'running' => true, 'pid' => 4242, 'age' => 600])
		->and(flowview_listener_process_status(5, $procs, 599)['running'])->toBeFalse()
		->and(flowview_listener_process_status(99, $procs)['known'])->toBeFalse()
		->and(flowview_listener_process_status(5, ['child_5' => ['age' => null]])['known'])->toBeFalse();
});

it('uses the listener alias for both filtered queries and counts only joined streams', function () {
	$src = file_get_contents(dirname(__DIR__, 2) . '/flowview_devices.php');

	expect($src)->toContain('WHERE fd.name LIKE ?')
		->and($src)->toContain('flowview_db_fetch_assoc_prepared($sql, $params)')
		->and($src)->toContain('COUNT(fs.device_id) AS streams')
		->and($src)->toContain('SELECT COUNT(*) FROM plugin_flowview_devices AS fd $sql_where');
});

it('collects socket details before checking the child heartbeat', function () {
	$src      = file_get_contents(dirname(__DIR__, 2) . '/flowview_devices.php');
	$probe    = strpos($src, '$status = shell_exec($status_cmd)');
	$activity = strpos($src, '$activity = flowview_listener_process_status(');

	expect($probe)->not->toBeFalse()
		->and($activity)->not->toBeFalse()
		->and($probe)->toBeLessThan($activity);
});
