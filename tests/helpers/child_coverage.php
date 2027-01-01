<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Line coverage of a child process of the unit suite.  The child hands what it
 * collected back to flowview_test_request(), which adds it to the parent run.
 */

/**
 * Start collecting with whichever coverage driver is loaded, pcov first.
 *
 * @return callable Stops the collection and returns the covered lines, which
 *                  are none when no driver is loaded.
 */
function flowview_child_coverage_start(): callable {
	if (function_exists('pcov\\start')) {
		\pcov\start();

		return 'flowview_child_coverage_stop_pcov';
	}

	if (function_exists('xdebug_start_code_coverage')) {
		xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);

		return 'flowview_child_coverage_stop_xdebug';
	}

	return static fn (): array => [];
}

/**
 * Stop pcov and return what it collected.
 *
 * @return array
 */
function flowview_child_coverage_stop_pcov(): array {
	\pcov\stop();

	return \pcov\collect();
}

/**
 * Stop Xdebug and return what it collected.
 *
 * @return array
 */
function flowview_child_coverage_stop_xdebug(): array {
	$lines = xdebug_get_code_coverage();
	xdebug_stop_code_coverage();

	return $lines;
}
