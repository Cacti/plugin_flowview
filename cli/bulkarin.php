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

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

$proceed = false;
$origins = false;
$ips     = false;

if (cacti_sizeof($parms)) {
	foreach($parms as $parameter) {
		if (strpos($parameter, '=')) {
			list($arg, $value) = explode('=', $parameter, 2);
		} else {
			$arg = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '--proceed':
				$proceed = true;

				break;
			case '--origins':
				$origins = true;

				break;
			case '--ips':
				$ips = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();

				exit(0);
			case '--help':
			case '-H':
			case '-h':
				display_help();

				exit(0);
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;
				display_help();

				exit(1);
		}
	}
}

if ($proceed == false) {
	print "WARNING: This utility is meant for development purposes only.  It will kill and cleanup parallel queries." . PHP_EOL;
	print "Use the --proceed option if you wish to do so.". PHP_EOL;
	exit(1);
}

if (read_config_option('flowview_use_arin') == 'on') {
	print "NOTE: Check for Unverified Arin Addresses" . PHP_EOL;
} else {
	print "WARNING: Arin Address Verification Disabled." . PHP_EOL;
	exit(1);
}

$time      = time();
$addresses = [];
$cidrs     = [];

$whois_provider = read_config_option('flowview_whois_provider');
$whois_path     = read_config_option('flowview_path_whois');

if ($origins) {
	$cidrs = flowview_db_fetch_assoc('SELECT *
		FROM plugin_flowview_arin_information
		WHERE origin = ""');
}

if (cacti_sizeof($cidrs)) {
	foreach($cidrs as $row) {
		$cidr    = $row['cidr'];
		$arin_id = $row['id'];

		$return_var = 0;
		$output = [];
		$origin = flowview_db_fetch_cell_prepared('SELECT origin
			FROM plugin_flowview_irr_route
			WHERE route = ?',
			[$cidr]);

		if ($origin == '') {
			if (file_exists($whois_path) && is_executable($whois_path) && $whois_provider != '') {
				$last_line = exec(cacti_escapeshellcmd($whois_path) . ' -h ' . cacti_escapeshellarg($whois_provider) . ' ' . cacti_escapeshellarg($cidr) . " | grep 'origin:' | head -1 | awk -F':' '{print \$2}'", $output, $return_var);

				/* attempt to prevent rate limiting */
				sleep(1);

				if (cacti_sizeof($output)) {
					$origin = trim($output[0]);

					print "NOTE: Origin AS Verified for CIDR Address:$cidr and Origin AS:$origin." . PHP_EOL;

					flowview_db_execute_prepared('UPDATE plugin_flowview_arin_information
						SET origin = ?
						WHERE id = ?',
						[$origin, $arin_id]);
				} else {
					print "WARNING: Origin AS Not Verified for CIDR Address:$cidr." . PHP_EOL;
				}
			} else {
				print "FATAL: Whois binary path not provided or no whois provider specified." . PHP_EOL;
				exit(1);
			}
		} else {
			print "NOTE: Origin AS Verified for CIDR Address:$cidr and Origin AS:$origin." . PHP_EOL;

			flowview_db_execute_prepared('UPDATE plugin_flowview_arin_information
				SET origin = ?
				WHERE id = ?',
				[$origin, $arin_id]);
		}
	}
}

if ($ips) {
	$addresses = flowview_db_fetch_assoc('SELECT *
		FROM plugin_flowview_dnscache
		WHERE arin_verified = 0');
}

if (cacti_sizeof($addresses)) {
	foreach($addresses as $p) {
		$arin_id  = 0;
		$arin_ver = 0;

		$data = flowview_get_owner_from_arin($p['ip']);

		if ($data !== false) {
			$arin_id  = $data['arin_id'];
			$arin_ver = 1;
		}

		if ($arin_ver == 1) {
			print "NOTE: Arin Verified for IP Address:{$p['ip']} and DNS Name:{$p['host']}" . PHP_EOL;
			/* return the hostname, without the trailing '.' */
			flowview_db_execute_prepared('UPDATE plugin_flowview_dnscache
				SET `arin_verified` = ?, `arin_id` = ?, `time` = ?
				WHERE `ip` = ?',
				[$arin_ver, $arin_id, $time, $p['ip']]);
		} else {
			print "WARNING: Arin Not Verified for IP Address:{$p['ip']} and DNS Name:{$p['host']}" . PHP_EOL;
		}
	}
}

exit(0);

/**
 * Prints this script's version and copyright banner. Called from
 * display_help() and when invoked with '--version'/'-v'/'-V'.
 *
 * @return void
 */
function display_version(): void {
	$info    = plugin_flowview_version();
	$version = $info['version'];

	print "Cacti Flowview Arin Bulk Loader, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Prints the version banner followed by this script's command-line
 * usage summary. Called when invoked with '--help'/'-h'/'-H' or with
 * invalid/missing arguments.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print PHP_EOL . 'usage: bulkarin.php [--proceed] [--ips] [--origins]' . PHP_EOL . PHP_EOL;
	print 'A command line version of the Cacti Flowview Arin bulk loader.' . PHP_EOL;
	print 'To perform a bulk resolution of unverified Arin details and to' . PHP_EOL;
	print 'locate Origin AS via whois when Arin does not do this directly.' . PHP_EOL;
	print 'You must use the --proceed option to actually run the script.' . PHP_EOL . PHP_EOL;
}
