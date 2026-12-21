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

beforeEach(function () {
	$GLOBALS['__test_db_calls']   = [];
	$GLOBALS['__test_db_results'] = [];
});

it('lists every listener with its own stream count and total when there is no filter', function () {
	$GLOBALS['__test_db_results']['db_fetch_assoc_prepared'] = [[['id' => 1, 'name' => 'edge', 'streams' => 0]]];
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared']  = [7];

	$list = flowview_listener_list('', 'ORDER BY name ASC', ' LIMIT 0,30');

	expect($list)->toBe(['rows' => [['id' => 1, 'name' => 'edge', 'streams' => 0]], 'total' => 7]);

	[$rows, $total] = $GLOBALS['__test_db_calls'];

	expect($rows['params'])->toBe([])
		->and($rows['sql'])->not->toContain('WHERE')
		->and($rows['sql'])->toContain('COUNT(fs.device_id) AS streams')
		->and($rows['sql'])->toContain('ORDER BY name ASC')
		->and($rows['sql'])->toContain('LIMIT 0,30')
		->and($total['params'])->toBe([])
		->and($total['sql'])->not->toContain('WHERE');
});

it('filters the rows and the count on the listener name with one bound parameter', function () {
	flowview_listener_list('edge', 'ORDER BY name ASC', ' LIMIT 0,30');

	[$rows, $total] = $GLOBALS['__test_db_calls'];

	expect($rows['fn'])->toBe('db_fetch_assoc_prepared')
		->and($rows['params'])->toBe(['%edge%'])
		->and($rows['sql'])->toContain("WHERE fd.name LIKE ? ESCAPE '!'")
		->and($rows['sql'])->not->toContain('edge')
		->and($total['fn'])->toBe('db_fetch_cell_prepared')
		->and($total['params'])->toBe(['%edge%'])
		->and($total['sql'])->toContain("FROM plugin_flowview_devices AS fd WHERE fd.name LIKE ? ESCAPE '!'");
});

it('matches the LIKE wildcards in the filter literally', function () {
	expect(flowview_like_escape('50%_off!'))->toBe('50!%!_off!!')
		->and(flowview_like_escape('plain'))->toBe('plain');

	flowview_listener_list('a_b%', '', '');

	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(['%a!_b!%%'])
		->and($GLOBALS['__test_db_calls'][1]['params'])->toBe(['%a!_b!%%']);
});

it('keeps the socket details when only the heartbeat shows the listener is active', function () {
	$socket = 'udp 0 12 0.0.0.0:2055 0.0.0.0:*';
	$parts  = preg_split('/\s+/', $socket);

	$seen = flowview_listener_socket_state($socket, ['running' => false], 4, 2, false);
	$beat = flowview_listener_socket_state('', ['running' => true], 4, 2, false);
	$none = flowview_listener_socket_state('', ['running' => false], 4, 2, false);
	$both = flowview_listener_socket_state($socket, ['running' => true], 4, 2, false);

	expect($seen)->toBe(['status' => 3, 'observed' => $parts[4], 'backlog' => $parts[2]])
		->and($both)->toBe($seen)
		->and($beat)->toBe(['status' => 3, 'observed' => '-', 'backlog' => '-'])
		->and($none)->toBe(['status' => 1, 'observed' => '-', 'backlog' => '-']);
});

it('shows N/A for a disabled listener and for a backlog the platform does not report', function () {
	$socket = 'tcp 0 0 0.0.0.0:2055';

	expect(flowview_listener_socket_state($socket, ['running' => false], 3, -1, false)['backlog'])->toBe('N/A')
		->and(flowview_listener_socket_state(false, ['running' => true], 3, -1, true))
		->toBe(['status' => 3, 'observed' => 'N/A', 'backlog' => 'N/A']);
});
