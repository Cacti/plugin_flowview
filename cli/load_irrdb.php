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

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

$force   = false;
$list    = false;
$debug   = false;
$sources = [];
$mirror  = '';

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter, 2);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '--force':
			case '-f':
				$force = true;

				break;
			case '--source':
				// each --source must name a registry, however many came before it
				$named = array_filter(array_map('trim', explode(',', strtolower($value))), 'strlen');

				if (!cacti_sizeof($named)) {
					print 'ERROR: The --source option needs the name of a registry' . PHP_EOL . PHP_EOL;
					display_help();

					exit(1);
				}

				$sources = array_merge($sources, $named);

				break;
			case '--mirror':
				$mirror = trim($value);

				if ($mirror == '') {
					print 'ERROR: The --mirror option needs a URL' . PHP_EOL . PHP_EOL;
					display_help();

					exit(1);
				}

				break;
			case '--list':
			case '-l':
				$list = true;

				break;
			case '--debug':
			case '-d':
				$debug = true;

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

$databases = array_keys(flowview_irr_databases());
$sources   = array_values(array_unique($sources));
$unknown   = array_diff($sources, $databases);

if (cacti_sizeof($unknown)) {
	print 'ERROR: Unknown IRR Source: ' . implode(', ', $unknown) . PHP_EOL;
	print 'Valid Sources are: ' . implode(', ', $databases) . PHP_EOL;

	exit(1);
}

$named = cacti_sizeof($sources) > 0;

if (!$named) {
	$sources = $databases;
}

if ($list) {
	display_serials($sources);

	exit(0);
}

if (read_config_option('flowview_download_irr') != 'on') {
	print 'NOTE: The daily download of the Internet Registry is disabled in the FlowView Settings, so the poller will not keep it current' . PHP_EOL;
}

$before  = get_serials($sources);
$success = true;

if ($named) {
	foreach ($sources as $source) {
		print "NOTE: Reloading IRR Source $source" . PHP_EOL;

		if (!flowview_check_databases($source, $force, $mirror)) {
			$success = false;
		}
	}
} else {
	if ($force) {
		print 'NOTE: Reloading every IRR Source' . PHP_EOL;
	} else {
		print 'NOTE: Loading the IRR Sources whose Serial changed since they were last loaded' . PHP_EOL;
	}

	$success = flowview_check_databases(false, $force, $mirror);
}

$after = get_serials($sources);

print PHP_EOL;
printf('%-10s %-20s %s' . PHP_EOL, 'Source', 'Previous Serial', 'Current Serial');

foreach ($sources as $source) {
	printf('%-10s %-20s %s' . PHP_EOL, $source, $before[$source], $after[$source]);
}

if (!$success) {
	print PHP_EOL . 'ERROR: The IRR import did not run, see the messages above' . PHP_EOL;

	exit(1);
}

print PHP_EOL . 'NOTE: The IRR import finished.  A Source that could not be loaded keeps its previous records and Serial, see the messages above' . PHP_EOL;

exit(0);

/**
 * Reads the serial each registry was last loaded at from the database, not
 * from the settings cache, as the import changes them.
 *
 * @param array $sources The registry names
 *
 * @return array The serial by registry name, 'Never Loaded' when there is none
 */
function get_serials(array $sources): array {
	$serials = [];

	foreach ($sources as $source) {
		$serial = read_config_option("flowview_{$source}_serial", true);

		$serials[$source] = $serial == '' ? 'Never Loaded' : $serial;
	}

	return $serials;
}

/**
 * Prints each registry with the serial it was last loaded at.
 *
 * @param array $sources The registry names
 *
 * @return void
 */
function display_serials(array $sources): void {
	printf('%-10s %s' . PHP_EOL, 'Source', 'Serial');

	foreach (get_serials($sources) as $source => $serial) {
		printf('%-10s %s' . PHP_EOL, $source, $serial);
	}
}

/**
 * Prints this script's version and copyright banner. Called from
 * display_help() and when invoked with '--version'.
 *
 * @return void
 */
function display_version(): void {
	$info    = plugin_flowview_version();
	$version = $info['version'];

	print "Cacti FlowView Internet Routing Registry Loader, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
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

	print PHP_EOL . 'usage: load_irrdb.php [--force] [--source=NAME[,NAME...]] [--mirror=URL] [--debug]' . PHP_EOL;
	print '       load_irrdb.php --list [--source=NAME[,NAME...]]' . PHP_EOL . PHP_EOL;
	print 'Downloads the Internet Routing Registry (IRR) databases and loads them into' . PHP_EOL;
	print 'the FlowView registry tables now, as the poller does once a day when the' . PHP_EOL;
	print 'Internet Registry download is enabled in the FlowView Settings.  A registry' . PHP_EOL;
	print 'is loaded only when its Serial changed since it was last loaded, unless' . PHP_EOL;
	print '--force or --source is given.  A registry that can not be downloaded or read' . PHP_EOL;
	print 'in full keeps its previous records and Serial.  Only one import runs at a time.' . PHP_EOL . PHP_EOL;
	print 'Options:' . PHP_EOL;
	print '    --force, -f      Reload each registry even when its Serial did not change.' . PHP_EOL;
	print '    --source=NAME    Load only these registries, separated by commas.  A named' . PHP_EOL;
	print '                     registry is always reloaded.' . PHP_EOL;
	print '    --mirror=URL     Download the Serial and database files of each registry' . PHP_EOL;
	print '                     from URL, for example file:///var/tmp/irr, in place of' . PHP_EOL;
	print '                     the registry\'s own site.' . PHP_EOL;
	print '    --list, -l       List each registry and the Serial it was last loaded at.' . PHP_EOL;
	print '    --debug, -d      Show each Serial check, download and record count, and the' . PHP_EOL;
	print '                     progress of large files.' . PHP_EOL;
	print '    --version, -V    Show the version.' . PHP_EOL;
	print '    --help, -H       Show this help.' . PHP_EOL . PHP_EOL;
	print 'Registries:' . PHP_EOL;
	print '    ' . wordwrap(implode(', ', array_keys(flowview_irr_databases())), 72, PHP_EOL . '    ') . PHP_EOL;
}
