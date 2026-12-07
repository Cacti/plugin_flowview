<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * The materialization queue: one entry per Filter, one runner, and what a
 * request, a change, a cancel and a runner that dies do to an entry.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';

	if (!function_exists('exec_background')) {
		function exec_background($filename, $args = '', $redirect_args = '') {
			$GLOBALS['__test_exec'][] = array($filename, $args);
		}
	}

	if (!function_exists('cacti_escapeshellarg')) {
		function cacti_escapeshellarg($string) {
			return escapeshellarg($string);
		}
	}
});

beforeEach(function () {
	plugin_test_reset();

	$GLOBALS['__test_exec']      = array();
	$GLOBALS['__test_cacti_log'] = array();
});

/* a transition's changes applied to the row it was made from */
function plugin_test_mq(?array $row, string $event, array $args = array(), int $now = 1700000100): array {
	[$fields, $outcome] = flowview_mq_transition($row, $event, $args, $now);

	return array($fields === null ? null : array_merge($row ?? array(), $fields), $outcome);
}

describe('a request to materialize a Filter', function () {
	it('queues a Filter that has never been queued, or whose last run ended', function ($status) {
		[$row, $outcome] = plugin_test_mq($status === null ? null : plugin_test_queue_row(array('status' => $status)), 'request', array('reason' => 'user', 'user' => 5));

		expect($outcome)->toBe('queued')
			->and($row['status'])->toBe('queued')
			->and($row['partitions'])->toBe('')
			->and($row['requested_by'])->toBe(5)
			->and($row['attempts'])->toBe(0);
	})->with(array('none' => null, 'complete' => 'complete', 'failed' => 'failed', 'cancelled' => 'cancelled'));

	it('does not queue a Filter again however often it is asked for', function () {
		[$row, $outcome] = plugin_test_mq(null, 'request');

		foreach (range(1, 3) as $click) {
			[$again, $outcome] = plugin_test_mq($row, 'request');

			expect($again)->toBeNull()
				->and($outcome)->toBe('already_queued');
		}

		[$running] = plugin_test_mq($row, 'claim', array('token' => 'abc', 'pid' => 1));

		foreach (range(1, 3) as $click) {
			[$again, $outcome] = plugin_test_mq($running, 'request');

			expect($again)->toBeNull()
				->and($outcome)->toBe('already_running');
		}
	});

	it('adds the partitions of a request to a Filter that waits, and all of them win', function () {
		[$row] = plugin_test_mq(plugin_test_queue_row(array('partitions' => 'plugin_flowview_raw_2024002')), 'request', array('partitions' => array('plugin_flowview_raw_2024001')));

		expect($row['partitions'])->toBe('plugin_flowview_raw_2024001,plugin_flowview_raw_2024002');

		[$row] = plugin_test_mq($row, 'request', array('partitions' => null));

		expect($row['partitions'])->toBe('');
	});

	it('runs the partitions a running Filter does not have once that run ends', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc', 'partitions' => 'plugin_flowview_raw_2024001'));

		[$row, $outcome] = plugin_test_mq($running, 'request', array('partitions' => array('plugin_flowview_raw_2024002')));

		expect($outcome)->toBe('followup')
			->and($row['status'])->toBe('running')
			->and($row['requeue'])->toBe(1)
			->and($row['next_partitions'])->toBe('plugin_flowview_raw_2024002');

		[$row, $outcome] = plugin_test_mq($row, 'finish', array('token' => 'abc', 'result' => 'complete'));

		expect($outcome)->toBe('requeued')
			->and($row['status'])->toBe('queued')
			->and($row['partitions'])->toBe('plugin_flowview_raw_2024002')
			->and($row['requeue'])->toBe(0);
	});

	it('takes a run of every partition as covering a request for every partition, once it knows which they are', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc', 'run_partitions' => 'plugin_flowview_raw_2024001,plugin_flowview_raw_2024002'));

		expect(plugin_test_mq($running, 'request')[1])->toBe('already_running')
			->and(plugin_test_mq($running, 'request', array('partitions' => array('plugin_flowview_raw_2024002')))[1])->toBe('already_running')
			// a partition that went cold after the run started
			->and(plugin_test_mq($running, 'request', array('partitions' => array('plugin_flowview_raw_2024003')))[1])->toBe('followup')
			// a run of some partitions does not cover every partition
			->and(plugin_test_mq(array_merge($running, array('partitions' => 'plugin_flowview_raw_2024001')), 'request')[1])->toBe('followup');
	});

	it('runs partitions again after a run that has them when they changed', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc', 'partitions' => 'plugin_flowview_raw_2024001'));

		[$row, $outcome] = plugin_test_mq($running, 'request', array('partitions' => array('plugin_flowview_raw_2024001'), 'mode' => 'followup'));

		expect($outcome)->toBe('followup')
			->and($row['next_partitions'])->toBe('plugin_flowview_raw_2024001');
	});
});

describe('a Filter that changes', function () {
	it('stops its run and queues it again for what that run did not finish', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc', 'partitions' => 'plugin_flowview_raw_2024001'));

		[$row, $outcome] = plugin_test_mq($running, 'request', array('mode' => 'restart', 'partitions' => array('plugin_flowview_raw_2024002'), 'reason' => 'changed'));

		expect($outcome)->toBe('restarting')
			->and($row['status'])->toBe('cancel')
			->and($row['requeue'])->toBe(1)
			->and($row['next_partitions'])->toBe('plugin_flowview_raw_2024001,plugin_flowview_raw_2024002')
			->and(flowview_mq_state($row))->toBe('restarting');

		[$row, $outcome] = plugin_test_mq($row, 'finish', array('token' => 'abc', 'result' => 'cancelled'));

		expect($outcome)->toBe('requeued')
			->and($row['status'])->toBe('queued')
			->and($row['token'])->toBe('');
	});

	it('leaves a Filter that waits in the queue, as it runs under the settings it has then', function () {
		[$row, $outcome] = plugin_test_mq(plugin_test_queue_row(), 'request', array('mode' => 'restart'));

		expect($row)->toBeNull()
			->and($outcome)->toBe('already_queued');
	});
});

describe('cancelling a Filter', function () {
	it('takes a Filter that waits off the queue', function () {
		[$row, $outcome] = plugin_test_mq(plugin_test_queue_row(), 'cancel', array('message' => 'Cancelled by admin.'));

		expect($outcome)->toBe('cancelled')
			->and($row['status'])->toBe('cancelled')
			->and($row['message'])->toBe('Cancelled by admin.');
	});

	it('stops a running Filter, and does not run it again even when it was to be restarted', function () {
		$restarting = plugin_test_queue_row(array('status' => 'cancel', 'requeue' => '1', 'token' => 'abc', 'next_partitions' => 'plugin_flowview_raw_2024001'));

		[$row, $outcome] = plugin_test_mq($restarting, 'cancel');

		expect($outcome)->toBe('cancelling')
			->and($row['requeue'])->toBe(0)
			->and(flowview_mq_state($row))->toBe('cancelling');

		[$row, $outcome] = plugin_test_mq($row, 'finish', array('token' => 'abc', 'result' => 'cancelled'));

		expect($outcome)->toBe('cancelled')
			->and($row['status'])->toBe('cancelled');

		[$row] = plugin_test_mq(plugin_test_queue_row(array('status' => 'running', 'token' => 'abc')), 'cancel', array('message' => 'Cancelled by admin.'));
		[$row] = plugin_test_mq($row, 'finish', array('token' => 'abc', 'result' => 'cancelled', 'message' => ''));

		// the page still says who cancelled it once the run has stopped
		expect($row['message'])->toBe('Cancelled by admin.');
	});

	it('does nothing to a Filter that is not queued or running', function () {
		[$row, $outcome] = plugin_test_mq(plugin_test_queue_row(array('status' => 'complete')), 'cancel');

		expect($row)->toBeNull()
			->and($outcome)->toBe('idle');
	});
});

describe('the runner', function () {
	it('only claims a Filter that waits, and only finishes the Filter it claimed', function () {
		[$row, $outcome] = plugin_test_mq(plugin_test_queue_row(array('attempts' => '1')), 'claim', array('token' => 'abc', 'pid' => 77, 'host' => 'web1'));

		expect($outcome)->toBe('claimed')
			->and($row['status'])->toBe('running')
			->and($row['attempts'])->toBe(2);

		expect(plugin_test_mq($row, 'claim', array('token' => 'def', 'pid' => 78))[1])->toBe('busy')
			->and(plugin_test_mq($row, 'finish', array('token' => 'def', 'result' => 'complete'))[1])->toBe('stale');
	});

	it('queues the Filter of a runner that died again, and fails it after too many tries', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc', 'attempts' => '1'));

		[$row, $outcome] = plugin_test_mq($running, 'abandon', array('message' => 'gone'));

		expect($outcome)->toBe('retry')
			->and($row['status'])->toBe('queued')
			->and($row['attempts'])->toBe('1');

		[$row, $outcome] = plugin_test_mq(array_merge($running, array('attempts' => (string) FLOWVIEW_MQ_MAX_ATTEMPTS)), 'abandon');

		expect($outcome)->toBe('failed')
			->and($row['status'])->toBe('failed');
	});

	it('changes a row only when no one else changed it since it was read', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('revision' => '3')));
		plugin_test_queue_db_result('db_affected_rows', 0);
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('revision' => '4')));
		plugin_test_queue_db_result('db_affected_rows', 1);

		expect(flowview_mq_apply(4, 'claim', array('token' => 'abc', 'pid' => 1)))->toBe('claimed');

		$updates = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue');

		expect($updates)->toHaveCount(2)
			->and($updates[0]['sql'])->toContain('revision = revision + 1')
			->and($updates[0]['sql'])->toContain('AND revision = ?')
			->and(array_slice($updates[0]['params'], -2))->toBe(array(4, '3'))
			->and(array_slice($updates[1]['params'], -2))->toBe(array(4, '4'));
	});

	it('is alive while it beats, and while its process lives when it does not', function () {
		$now    = 1700001000;
		$runner = array('token' => 'abc', 'pid' => 4999999, 'host' => flowview_mq_host(), 'heartbeat' => $now - 10);

		expect(flowview_mq_runner_alive($runner, $now))->toBeTrue()
			// its process is gone
			->and(flowview_mq_runner_alive(array_merge($runner, array('heartbeat' => $now - FLOWVIEW_MQ_STALE)), $now))->toBeFalse()
			// it can not be seen from this host, as a long ALTER TABLE can keep it from beating
			->and(flowview_mq_runner_alive(array_merge($runner, array('heartbeat' => $now - FLOWVIEW_MQ_STALE, 'host' => 'elsewhere')), $now))->toBeTrue()
			->and(flowview_mq_runner_alive(array_merge($runner, array('heartbeat' => $now - FLOWVIEW_MQ_REMOTE_STALE, 'host' => 'elsewhere')), $now))->toBeFalse()
			->and(flowview_mq_runner_alive(array_merge($runner, array('token' => '')), $now))->toBeFalse();
	});

	it('tells a process by the script it runs, not by the script that asks', function () {
		$cmdline = (string) @file_get_contents('/proc/' . getmypid() . '/cmdline');

		if ($cmdline === '') {
			$this->markTestSkipped('procfs is not available.');
		}

		expect(flowview_pid_state(getmypid(), basename(explode("\0", $cmdline)[1] ?? 'php')))->toBe('alive')
			->and(flowview_pid_state(getmypid(), 'materialize_queries.php'))->toBe('dead')
			->and(flowview_pid_state(4999999, 'materialize_queries.php'))->toBe('dead');
	});
});

describe('asking for Filters to be materialized', function () {
	it('queues the enabled Filters, skips the disabled ones, and starts one runner', function () {
		$original_base_path                          = $GLOBALS['config']['base_path'];
		$GLOBALS['config']['base_path']              = '/var/www/cacti';
		$GLOBALS['__test_config']['path_php_binary'] = '/usr/bin/php';

		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 3)));
		plugin_test_queue_db_result('db_affected_rows', 1);
		// one Filter is queued, no runner works and none was launched just now
		plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
		plugin_test_queue_db_result('db_fetch_row', array('token' => '', 'pid' => 0, 'host' => '', 'heartbeat' => 0, 'launched' => 0));
		plugin_test_queue_db_result('db_affected_rows', 1);

		try {
			$outcomes = flowview_materialize_request(array(3, 5));
		} finally {
			$GLOBALS['config']['base_path'] = $original_base_path;
		}

		expect($outcomes)->toBe(array(3 => 'queued', 5 => 'disabled'))
			->and($GLOBALS['__test_exec'])->toBe(array(
				array('/usr/bin/php', "'/var/www/cacti/plugins/flowview/cli/materialize_queries.php' --run-queue"),
			))
			->and(plugin_test_db_calls('db_execute_prepared', 'SET launched = ?')[0]['sql'])->toContain('AND launched = ?');
	});

	it('starts no runner while one is working', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 3)));
		plugin_test_queue_db_result('db_affected_rows', 1);
		plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
		plugin_test_queue_db_result('db_fetch_row', array('token' => 'abc', 'pid' => 9, 'host' => 'web1', 'heartbeat' => time(), 'launched' => 0));

		expect(flowview_materialize_request(array(3)))->toBe(array(3 => 'queued'))
			->and($GLOBALS['__test_exec'])->toBe(array());
	});

	it('takes back the lease of a runner that died and queues its Filter again', function () {
		$dead = array('token' => 'abc', 'pid' => 4999999, 'host' => flowview_mq_host(), 'heartbeat' => time() - FLOWVIEW_MQ_STALE - 1, 'launched' => 0);

		plugin_test_queue_db_result('db_fetch_row', $dead);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('query_id' => 4, 'token' => 'abc')));
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('status' => 'running', 'token' => 'abc', 'attempts' => '1')));
		plugin_test_queue_db_result('db_affected_rows', 1);

		expect(flowview_materialize_reap())->toBe(array('reclaimed' => 1, 'cancelled' => 0));

		$release = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_runner');
		$requeue = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue');

		expect($release[0]['params'])->toBe(array('abc'))
			->and($requeue[0]['params'])->toContain('queued')
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('stopped without finishing');
	});
});

describe('the materialization status on the Filters page', function () {
	it('shows what the queue does with a Filter before what is cached', function ($queue, $expected) {
		$all = array('plugin_flowview_raw_2024001');

		expect(flowview_materialization_status($all, $all, $all, $queue))->toBe($expected);
	})->with(array(
		'queued'                 => array('queued', 'queued'),
		'restarting'             => array('restarting', 'restarting'),
		'failed but caught up'   => array('failed', 'current'),
		'an outside query'       => array(true, 'current'),
	));

	it('shows a Filter whose last run failed as failed, with why', function () {
		$row  = plugin_test_queue_row(array('status' => 'failed', 'message' => 'NAT:on did not finish.'));
		$pill = flowview_get_colored_materialization_status(flowview_materialization_status(array(), array(), array('plugin_flowview_raw_2024001'), flowview_mq_state($row)), null, $row);

		expect($pill)->toContain('deviceDown')
			->and($pill)->toContain('Failed')
			->and($pill)->toContain('NAT:on did not finish.');
	});

	it('says when a queued Filter was queued', function () {
		$pill = flowview_get_colored_materialization_status('queued', null, plugin_test_queue_row(array('requested' => '1700000000')));

		expect($pill)->toContain('deviceUnknown')
			->and($pill)->toContain('Queued at ' . date('Y-m-d H:i:s', 1700000000));
	});
});