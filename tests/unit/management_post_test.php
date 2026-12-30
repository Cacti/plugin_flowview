<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The management pages change Filters, Schedules, Listeners and the DNS cache
 * only when the change is posted, where Cacti checks its CSRF token.  Each
 * page is loaded in a child process, as it ends the request itself.
 */

require_once(dirname(__DIR__) . '/helpers/request.php');

/**
 * Load a management page with the given request method.
 *
 * @param string $page   The request of the fixture.
 * @param string $method The request method.
 *
 * @return array The page's output and what it did.
 */
function flowview_test_management_post(string $page, string $method): array {
	$directory = sys_get_temp_dir() . '/flowview-post-guard-' . bin2hex(random_bytes(8));
	mkdir($directory, 0700);

	try {
		return flowview_test_request(dirname(__DIR__) . '/fixtures/page-post-guard-request.php', $page . ':' . $method, $directory);
	} finally {
		exec('rm -rf ' . escapeshellarg($directory));
	}
}

/**
 * The writes a request made.
 *
 * @param array $result What the request did.
 *
 * @return array
 */
function flowview_test_management_post_writes(array $result): array {
	return array_values(array_filter($result['calls'], fn ($call) => $call['fn'] === 'sql_save' || preg_match('/^\s*(DELETE|UPDATE|INSERT|REPLACE|TRUNCATE)\b/i', (string) $call['sql'])));
}

describe('the management pages', function () {
	it('make the change when it is posted', function ($page, $write) {
		[, $result] = flowview_test_management_post($page, 'POST');

		expect(implode("\n", array_column(flowview_test_management_post_writes($result), 'sql')))->toMatch($write);
	})->with('flowview management page requests');

	it('change nothing and draw nothing when the same request is not posted', function ($page) {
		[$stdout, $result] = flowview_test_management_post($page, 'GET');

		expect(flowview_test_management_post_writes($result))->toBe([])
			->and($stdout)->toBe('')
			->and($result['footer'])->toBeFalse();
	})->with('flowview management page requests');
});

dataset('flowview management page requests', [
	'Filter actions'    => ['filters-actions', '/^UPDATE plugin_flowview_queries SET enabled=\'\' WHERE id = \?/m'],
	'Filter save'       => ['filters-save', '/^plugin_flowview_queries$/m'],
	'Schedule actions'  => ['schedules-actions', '/^DELETE FROM plugin_flowview_schedules\s+WHERE id = \?/m'],
	'Schedule save'     => ['schedules-save', '/^plugin_flowview_schedules$/m'],
	'Listener actions'  => ['devices-actions', '/^DELETE FROM plugin_flowview_devices\s+WHERE id = \?/m'],
	'Listener save'     => ['devices-save', '/^plugin_flowview_devices$/m'],
	'DNS cache actions' => ['databases-actions', '/^DELETE FROM plugin_flowview_dnscache WHERE \(id IN \(4\)\)/m'],
]);
