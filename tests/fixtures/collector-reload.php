<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
// Stand-in for include/cli_check.php, so flow_collector.php runs with the reads of its Listener row scripted.
if (PHP_SAPI !== 'cli' || !getenv('FLOWVIEW_TEST_ROOT')) {
	exit(1);
}

$listener = ['id' => 7, 'enabled' => 'on', 'protocol' => 'UDP', 'bind_address' => '127.0.0.1', 'port' => 0, 'allowfrom' => ''];

// the read at start up, then the reload: one that fails, and the one that follows it
$GLOBALS['reads'] = [$listener, false, getenv('FLOWVIEW_TEST_SCENARIO') === 'deleted' ? [] : array_merge($listener, ['enabled' => ''])];

// declared ahead of the bootstrap's stub, which hands back an array for any row
function db_fetch_row_prepared($sql, $params = [], $log = true, $conn = false) {
	$GLOBALS['__test_db_calls'][] = ['fn' => 'db_fetch_row_prepared', 'sql' => $sql, 'params' => $params];

	return array_shift($GLOBALS['reads']);
}

require dirname(__DIR__) . '/bootstrap-unit.php';

$config['base_path'] = getenv('FLOWVIEW_TEST_ROOT');
$config['poller_id'] = 1;

register_shutdown_function(static function () {
	$calls = [];

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (in_array($call['fn'], ['db_check_reconnect', 'db_fetch_row_prepared', 'unregister_process'], true)) {
			$calls[] = $call['fn'];
		}
	}

	file_put_contents(getenv('FLOWVIEW_TEST_ROOT') . '/result.json', json_encode(['calls' => $calls, 'log' => $GLOBALS['__test_cacti_log'] ?? []]));
});

// a collector that wrongly keeps running would wait for a packet for ever
pcntl_alarm(30);
