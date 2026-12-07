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
 * flowview_capture_launch_listeners - launch a flow collector for each
 *   enabled listener.  Disabled listeners are never launched.
 *
 * @param string $cacti_base   - the Cacti install directory
 * @param bool   $missing_only - only launch listeners without a live collector
 *
 * @return int - the number of collectors launched
 */
function flowview_capture_launch_listeners(string $cacti_base, bool $missing_only): int {
	$devices    = flowview_db_fetch_assoc("SELECT * FROM plugin_flowview_devices WHERE enabled = 'on'");
	$php_binary = read_config_option('path_php_binary');
	$launched   = 0;

	if (!cacti_sizeof($devices)) {
		return 0;
	}

	foreach ($devices as $device) {
		$collector = cacti_escapeshellarg($cacti_base . '/plugins/flowview/flow_collector.php') . ' --listener-id=' . (int) $device['id'];

		if ($missing_only) {
			$registered = db_fetch_cell_prepared('SELECT pid
				FROM processes
				WHERE tasktype = "flowview"
				AND taskname = ?',
				array('child_' . $device['id']));

			/* signal 0 only succeeds while the registered collector is still running */
			if ($registered > 0 && posix_kill($registered, 0)) {
				continue;
			}

			cacti_log(sprintf("Detecting a new or crashed flow collector with name '%s' with the id:%s.  Relaunching!", $device['name'], $device['id']), false, 'FLOWVIEW');

			print "NOTE: Launching crashed or new cacti-flow-capture as '" . $collector . "'" . PHP_EOL;
		} else {
			print "NOTE: Launching cacti-flow-capture as '" . $collector . "'" . PHP_EOL;
		}

		exec_background($php_binary, ' -q ' . $collector);

		$launched++;
	}

	return $launched;
}
