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

function flowview_test_packet_setup(): void {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flowview_security.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/FlowviewQuery.php');

	plugin_test_reset();

	$GLOBALS['allfields'] = [
		1   => ['name' => 'octetDeltaCount',        'pack' => 'unsigned64'],
		2   => ['name' => 'packetDeltaCount',       'pack' => 'unsigned64'],
		8   => ['name' => 'sourceIPv4Address',      'pack' => 'ipv4Address'],
		12  => ['name' => 'destinationIPv4Address', 'pack' => 'ipv4Address'],
		34  => ['name' => 'samplingInterval',       'pack' => 'unsigned32'],
		35  => ['name' => 'samplingAlgorithm',      'pack' => 'unsigned8'],
	];
}

/** NetFlow v9 template 256 contains two addresses, an octet count and a packet count. */
function flowview_test_v9_template(): array {
	$body = pack('n*', 256, 4, 8, 4, 12, 4, 1, 4, 2, 4);

	return flowview_parse_template_set($body, 0, strlen($body), 9, false);
}
