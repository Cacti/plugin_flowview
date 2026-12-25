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

include(__DIR__ . '/../../../include/cli_check.php');
require_once(dirname(__DIR__) . '/setup.php');
require_once(dirname(__DIR__) . '/includes/FlowviewQuery.php');

$names   = ['user-id', 'device-id', 'if-index', 'direction', 'since', 'until', 'group-by', 'limit', 'listener-id', 'exporter', 'engine-type', 'engine-id'];
$options = [];

foreach (array_slice($_SERVER['argv'], 1) as $argument) {
	if (in_array($argument, ['--help', '-H', '-h'], true)) {
		flowview_talkers_display_help();
		exit(0);
	}

	if (in_array($argument, ['--version', '-V', '-v'], true)) {
		flowview_talkers_display_version();
		exit(0);
	}

	[$name, $value] = explode('=', $argument, 2) + [1 => null];
	$name           = substr($name, 2);

	// A mistyped option must stop the command. Ignoring it would count other flows than asked for.
	if (!str_starts_with($argument, '--') || $value === null || isset($options[$name]) || !in_array($name, $names, true)) {
		fwrite(STDERR, "ERROR: Unknown, repeated or incomplete argument: $argument" . PHP_EOL);
		exit(1);
	}

	if (!in_array($name, ['direction', 'group-by', 'exporter'], true)) {
		$value = filter_var($value, FILTER_VALIDATE_INT);

		if ($value === false) {
			fwrite(STDERR, "ERROR: --$name needs a whole number." . PHP_EOL);
			exit(1);
		}
	}

	$options[$name] = $value;
}

if (!isset($options['user-id'], $options['device-id'], $options['if-index'], $options['direction'])) {
	fwrite(STDERR, 'ERROR: --user-id, --device-id, --if-index and --direction are required.' . PHP_EOL);
	exit(1);
}

$until  = $options['until'] ?? time();
$since  = $options['since'] ?? $until - 900;
$choice = [];

foreach (['group-by' => 'group_by', 'limit' => 'limit', 'listener-id' => 'listener_id', 'exporter' => 'exporter', 'engine-type' => 'engine_type', 'engine-id' => 'engine_id'] as $name => $key) {
	if (isset($options[$name])) {
		$choice[$key] = $options[$name];
	}
}

// Only false is a failure. The connection is null when FlowView shares Cacti's default one.
if (flowview_connect(false, false) === false) {
	fwrite(STDERR, 'ERROR: Unable to connect to the FlowView database.' . PHP_EOL);
	exit(1);
}

$result = FlowviewQuery::topTalkers($options['user-id'], $options['device-id'], $options['if-index'], $options['direction'], $since, $until, $choice);

if ($result->error !== null) {
	$reasons = [
		'invalid_request'     => 'An ID, the time window or an option is not valid.',
		'access_denied'       => 'The user is missing, disabled or has no NetFlow User permission, or Cacti authentication is off.',
		'not_found'           => 'The device does not exist, the user may not view it, or FlowView has no matching stream from it.',
		'ambiguous_interface' => 'The device has more than one stream, or more than one engine uses this interface number. Choose one with --listener-id, --exporter, --engine-type or --engine-id.',
		'query_too_large'     => 'The time window is longer than an hour or covers too many partitions.',
		'timeout'             => 'The query took too long. Try a shorter time window.',
		'read_failed'         => 'The flows could not be read. See the Cacti log.'
	];

	fwrite(STDERR, "ERROR: $result->error: " . $reasons[$result->error] . PHP_EOL);
	exit(1);
}

print json_encode(['since' => $since, 'until' => $until, 'talkers' => $result->talkers, 'missing' => $result->missing], JSON_PRETTY_PRINT) . PHP_EOL;

/**
 * flowview_talkers_display_version - print the command's name and the plugin version.
 *
 * @return void
 */
function flowview_talkers_display_version(): void {
	print 'FlowView Top Talkers Utility, Version ' . plugin_flowview_version()['version'] . ', ' . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * flowview_talkers_display_help - print the options.
 *
 * @return void
 */
function flowview_talkers_display_help(): void {
	flowview_talkers_display_version();

	print PHP_EOL . 'usage: top_talkers.php --user-id=<id> --device-id=<id> --if-index=<index> --direction=ingress|egress' . PHP_EOL;
	print '    [--since=<time>] [--until=<time>] [--group-by=source_ip|destination_ip] [--limit=<rows>]' . PHP_EOL;
	print '    [--listener-id=<id>] [--exporter=<address>] [--engine-type=<type>] [--engine-id=<id>]' . PHP_EOL . PHP_EOL;
	print 'Prints the addresses that moved the most bytes through an interface as JSON. Changes nothing.' . PHP_EOL . PHP_EOL;
	print 'Required:' . PHP_EOL;
	print '    --user-id     - The Cacti user whose permissions apply.' . PHP_EOL;
	print '    --device-id   - The Cacti device that exports the flows.' . PHP_EOL;
	print '    --if-index    - The SNMP index of the interface.' . PHP_EOL;
	print '    --direction   - ingress for flows that entered the interface, egress for flows that left it.' . PHP_EOL . PHP_EOL;
	print 'Optional:' . PHP_EOL;
	print '    --since       - First Unix time to include. Defaults to 15 minutes before --until.' . PHP_EOL;
	print '    --until       - Last Unix time to include. Defaults to now.' . PHP_EOL;
	print '    --group-by    - Count per source_ip or per destination_ip. Defaults to source_ip.' . PHP_EOL;
	print '    --limit       - Addresses to print, from 1 to ' . FlowviewQuery::MAX_LIMIT . '. Defaults to 10.' . PHP_EOL;
	print '    --listener-id - Only the flows of this FlowView listener.' . PHP_EOL;
	print '    --exporter    - Only the flows sent from this address.' . PHP_EOL;
	print '    --engine-type - Only the flows of engines of this type.' . PHP_EOL;
	print '    --engine-id   - Only the flows of the engine with this number.' . PHP_EOL;
	print '    --version     - Display version information.' . PHP_EOL;
	print '    --help        - Display this help.' . PHP_EOL . PHP_EOL;
}
