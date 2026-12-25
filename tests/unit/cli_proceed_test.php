<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The arguments of the developer tools in cli/ that change data only with
 * --proceed (cleanup.php and drop_raw_tables.php).
 */

beforeEach(function () {
	plugin_test_reset();
});

/**
 * Run flowview_cli_proceed() and return what it printed and the exit status, or null when it carried on.
 */
function flowview_test_cli_proceed(array $args): array {
	ob_start();

	try {
		flowview_cli_proceed($args, 'It will drop all FlowView raw tables.', fn () => print ('VERSION'), fn () => print ('USAGE'));
		$status = null;
	} catch (FlowviewTestExit $e) {
		$status = $e->getCode();
	}

	return [ob_get_clean(), $status];
}

it('carries on only with --proceed', function () {
	expect(flowview_test_cli_proceed(['--proceed']))->toBe(['', null]);
	expect(flowview_test_cli_proceed([]))->toBe(["WARNING: This utility is meant for development purposes only.  It will drop all FlowView raw tables.\nUse the --proceed option if you wish to do so.\n", 1]);
});

it('prints the version or the usage and ends, and rejects anything else', function ($args, $output, $status) {
	expect(flowview_test_cli_proceed($args))->toBe([$output, $status]);
})->with([
	'--version'         => [['--version', '--proceed'], 'VERSION', 0],
	'-v'                => [['-v'], 'VERSION', 0],
	'--help'            => [['--help'], 'USAGE', 0],
	'-H'                => [['-H'], 'USAGE', 0],
	'an unknown option' => [['--proceed', '--force=1'], "ERROR: Invalid Parameter --force=1\n\nUSAGE", 1],
]);
