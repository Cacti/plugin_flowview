<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

it('reads its Listener again after a failed read, and stops only for a deleted or disabled one', function (string $scenario) {
	// a stand in Cacti root, as the collector includes its files relative to where it is
	$root   = sys_get_temp_dir() . '/flowview-collector-' . getmypid() . '-' . $scenario;
	$plugin = dirname(__DIR__, 2);

	mkdir("$root/plugins/flowview", 0700, true);
	mkdir("$root/include");
	mkdir("$root/lib");
	file_put_contents("$root/lib/poller.php", "<?php\n");
	file_put_contents("$root/include/cli_check.php", '<?php require ' . var_export(dirname(__DIR__) . '/fixtures/collector-reload.php', true) . ';');
	copy("$plugin/flow_collector.php", "$root/plugins/flowview/flow_collector.php");
	symlink("$plugin/setup.php", "$root/plugins/flowview/setup.php");
	symlink("$plugin/includes", "$root/plugins/flowview/includes");

	try {
		$process = proc_open(
			[PHP_BINARY, "$root/plugins/flowview/flow_collector.php", '--listener-id=7'],
			[1 => ['file', "$root/stdout.txt", 'w'], 2 => ['file', "$root/stderr.txt", 'w']],
			$pipes,
			null,
			array_merge(getenv(), ['FLOWVIEW_TEST_ROOT' => $root, 'FLOWVIEW_TEST_SCENARIO' => $scenario])
		);

		expect(proc_close($process))->toBe(0, file_get_contents("$root/stdout.txt") . file_get_contents("$root/stderr.txt"));

		$result = json_decode(file_get_contents("$root/result.json"), true, 512, JSON_THROW_ON_ERROR);
	} finally {
		exec('rm -rf ' . escapeshellarg($root));
	}

	// the start up read, then a check of the FlowView and Cacti connections ahead of each reload read, and one stop after the read that worked
	expect($result['calls'])->toBe([
		'db_fetch_row_prepared',
		'db_check_reconnect', 'db_check_reconnect', 'db_fetch_row_prepared',
		'db_check_reconnect', 'db_check_reconnect', 'db_fetch_row_prepared',
		'unregister_process',
	]);

	$log = implode("\n", $result['log']);

	expect(substr_count($log, 'could not read its Listener'))->toBe(1)
		->and(substr_count($log, 'is shutting down, as its Listener is disabled or deleted'))->toBe(1)
		->and(strpos($log, 'could not read'))->toBeLessThan(strpos($log, 'is shutting down'));
})->with(['deleted', 'disabled'])->skip(!function_exists('pcntl_alarm'), 'needs pcntl');
