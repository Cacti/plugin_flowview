#!/usr/bin/env php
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

chdir(__DIR__ . '/../../../');
require('./include/cli_check.php');
require_once('./plugins/flowview/includes/functions.php');
require_once('./plugins/flowview/setup.php');
require_once('./plugins/flowview/includes/database.php');

flowview_connect();

ini_set('max_execution_time', '0');
ini_set('memory_limit', '-1');

$options = flowview_geo_cli_args(array_slice($_SERVER['argv'], 1));

if ($options['show'] == 'version') {
	display_version();
} elseif ($options['show'] == 'help') {
	display_help();
}

if ($options['status'] !== null) {
	exit($options['status']);
}

if ($options['reload']) {
	exit(flowview_geo_cli_reload());
}

exit(flowview_geo_cli_run($options['type'], $options['file']));

/**
 * Prints this script's version and copyright banner. Called from
 * display_help() and when invoked with '--version'.
 *
 * @return void
 */
function display_version(): void {
	$info    = plugin_flowview_version();
	$version = $info['version'];

	print "Cacti Flowview AS Number and Country Import, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Prints the version banner followed by this script's command-line
 * usage summary. Called when invoked with '--help' or with invalid/
 * missing arguments.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print PHP_EOL . 'usage: geo_import.php --type=asn|country --file=FILE' . PHP_EOL;
	print '       geo_import.php --reload' . PHP_EOL . PHP_EOL;
	print 'Loads the AS number or country database FlowView enriches addresses from.' . PHP_EOL . PHP_EOL;
	print '--type=asn      FILE is an IP2Location LITE ASN CSV file (IPv4 or IPv6), or' . PHP_EOL;
	print '                lines of network/length,asn,as_name' . PHP_EOL;
	print '--type=country  FILE is an IP2Location LITE DB1 CSV file (IPv4 or IPv6), or' . PHP_EOL;
	print '                lines of network/length,country_code[,country_name]' . PHP_EOL . PHP_EOL;
	print 'The file replaces the data loaded before in one step.  Lines that can not be' . PHP_EOL;
	print 'read, such as a header line, are skipped.' . PHP_EOL;
	print 'Overlapping ranges, as in a routing table dump, are flattened so the most' . PHP_EOL;
	print 'specific range of each address wins.  An import waits for one already running.' . PHP_EOL . PHP_EOL;
	print '--reload        Load the files set under Settings that changed since they' . PHP_EOL;
	print '                were loaded, one after the other.  The poller runs this.' . PHP_EOL;
}
