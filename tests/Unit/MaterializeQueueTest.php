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
		$GLOBALS['__test_config']['path_php_binary'] = PHP_BINARY;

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
				array(PHP_BINARY, "'/var/www/cacti/plugins/flowview/cli/materialize_queries.php' --run-queue"),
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
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('query_id' => 4, 'token' => 'abc', 'pid' => 4999999, 'host' => flowview_mq_host())));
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
describe('the pills of a Filter being worked on', function () {
	it('says when a running Filter started, and that a changed one restarts or a cancelled one stops', function () {
		$row = plugin_test_queue_row(array('started' => '1700000000'));

		expect(flowview_get_colored_materialization_status('running', null, $row))->toContain('Started at ' . date('Y-m-d H:i:s', 1700000000))
			->and(flowview_get_colored_materialization_status('restarting', null, $row))->toContain('Restarting')
			->and(flowview_get_colored_materialization_status('restarting', null, $row))->toContain('start again under the new settings')
			->and(flowview_get_colored_materialization_status('cancelling', null, $row))->toContain('Cancelling');
	});
});
describe('the rest of the state machine', function () {
	it('merges and compares sets of partitions', function () {
		expect(flowview_mq_merge_set(array('plugin_flowview_raw_2024001'), false))->toBe(array('plugin_flowview_raw_2024001'))
			->and(flowview_mq_covers(null, array('plugin_flowview_raw_2024001')))->toBeFalse()
			->and(flowview_mq_state(null))->toBe('');
	});

	it('keeps the partitions a run works on only for the run that has them', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc'));

		[$row, $outcome] = plugin_test_mq($running, 'resolve', array('token' => 'abc', 'partitions' => array('plugin_flowview_raw_2024001')));

		expect($outcome)->toBe('resolved')
			->and($row['run_partitions'])->toBe('plugin_flowview_raw_2024001')
			->and(plugin_test_mq($running, 'resolve', array('token' => 'def'))[1])->toBe('stale')
			->and(plugin_test_mq(plugin_test_queue_row(), 'finish', array('token' => 'abc'))[1])->toBe('stale')
			->and(plugin_test_mq($running, 'nothing')[1])->toBe('unknown');
	});

	it('ends a run as it says, and as failed when it says nothing that is known', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc'));

		[$row, $outcome] = plugin_test_mq($running, 'finish', array('token' => 'abc', 'result' => 'complete'));

		expect($outcome)->toBe('complete')
			->and($row['status'])->toBe('complete')
			->and($row['finished'])->toBe(1700000100)
			->and(plugin_test_mq($running, 'finish', array('token' => 'abc', 'result' => 'bogus'))[1])->toBe('failed');
	});

	it('still runs the partitions of a run that died along with its follow-up', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc', 'partitions' => 'plugin_flowview_raw_2024001', 'requeue' => '1', 'next_partitions' => 'plugin_flowview_raw_2024002'));

		[$row, $outcome] = plugin_test_mq($running, 'abandon', array('token' => 'abc'));

		expect($outcome)->toBe('requeued')
			->and($row['partitions'])->toBe('plugin_flowview_raw_2024001,plugin_flowview_raw_2024002');
	});
});

describe('the queue in the database', function () {
	it('writes nothing when a request changes nothing, and gives up when the row keeps changing', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row());

		expect(flowview_mq_apply(4, 'request'))->toBe('already_queued')
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue'))->toBeEmpty();

		foreach (range(1, FLOWVIEW_MQ_CAS_TRIES) as $try) {
			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row());
		}

		expect(flowview_mq_apply(4, 'claim', array('token' => 'abc', 'pid' => 1)))->toBe('conflict')
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue'))->toHaveCount(FLOWVIEW_MQ_CAS_TRIES);
	});

	it('rejects invalid enabled Filters before writing or dispatching a queue request', function ($ids) {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [
			['id' => 4, 'sourceip' => '192.0.2.1/-1'],
		]);

		expect(flowview_materialize_request($ids))->toBe([4 => 'invalid'])
			->and(plugin_test_db_calls('db_execute_prepared', ''))->toBe([])
			->and($GLOBALS['__test_exec'])->toBe([])
			->and($GLOBALS['__test_messages'])->toBe([]);
	})->with(['one Filter' => [[4]], 'every enabled Filter' => [[]]]);

	it('queues valid Filters while distinguishing invalid and disabled selections', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [
			['id' => 3, 'sourceip' => '192.0.2.0/24', 'postnatdestip' => '2001:db8::/32'],
			['id' => 5, 'postnatsourceip' => '192.0.2.1,-invalid'],
		]);
		plugin_test_queue_db_result('db_affected_rows', 1);

		expect(flowview_materialize_request([3, 5, 7], [], 'normal', 'user', null, false))->toBe([
			3 => 'queued', 5 => 'invalid', 7 => 'disabled',
		])
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT IGNORE INTO plugin_flowview_materialize_queue'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT IGNORE INTO plugin_flowview_materialize_queue')[0]['params'][0])->toBe(3)
			->and($GLOBALS['__test_messages'])->toBe([]);
	});

	it('finds only the enabled Filters, and none of no ids', function () {
		$GLOBALS['__test_columns']['plugin_flowview_queries']['enabled'] = true;

		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => '3')));

		expect(flowview_mq_enabled_filters(array()))->toBe(array())
			->and(flowview_mq_enabled_filters(array(3, 5)))->toBe(array(3))
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM plugin_flowview_queries')[0]['sql'])->toContain("WHERE id IN (?, ?) AND enabled = 'on'")
			->and(flowview_materialize_request(array(0, -1)))->toBe(array());
	});

	it('tells a failed read of the Filters apart from no enabled Filters', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		$invalid = array();

		expect(flowview_mq_enabled_filters([3, 5]))->toBeNull()
			->and(flowview_mq_valid_filters([3, 5], $invalid))->toBe([]);
	});

	it('cancels the Filters it is given', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row());
		plugin_test_queue_db_result('db_affected_rows', 1);

		expect(flowview_materialize_cancel(array(4, 0, 4), 'why'))->toBe(array(4 => 'cancelled'))
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue')[0]['params'])->toContain('why');
	});

	it('forgets the Filters that were deleted', function () {
		flowview_materialize_forget(array(0));

		expect(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_materialize_queue'))->toBeEmpty();

		flowview_materialize_forget(array(4, '7', 4));

		expect(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_materialize_queue')[0]['params'])->toBe(array(4, 7));
	});

	it('lists the queue by Filter, and the Filters being worked on', function () {
		plugin_test_queue_db_result('db_fetch_assoc', array(plugin_test_queue_row(), plugin_test_queue_row(array('query_id' => '7'))));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('query_id' => '7')));

		expect(array_keys(flowview_mq_rows()))->toBe(array(4, 7))
			->and(flowview_get_materializing_filters())->toBe(array(7))
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM plugin_flowview_materialize_queue')[0]['params'])->toBe(array('running', 'cancel'));
	});

	it('tells a pid that can not be a process as dead, and a process with no command line by whether it can be signalled', function () {
		expect(flowview_pid_state(0))->toBe('dead');

		if (!function_exists('posix_kill') || !is_dir('/proc/' . getmypid())) {
			$this->markTestSkipped('procfs and posix are not available.');
		}

		// a child that has exited and is not reaped yet has no command line, but can still be signalled
		$child = proc_open(array(PHP_BINARY, '-r', 'usleep(100000);'), array(), $pipes);
		$pid   = proc_get_status($child)['pid'];

		usleep(600000);

		try {
			expect(flowview_pid_state($pid, 'materialize_queries.php'))->toBe('alive');
		} finally {
			proc_close($child);
		}
	});
});

describe('the runner lease', function () {
	$idle = array('token' => '', 'pid' => 0, 'host' => '', 'query_id' => 0, 'started' => 0, 'heartbeat' => 0, 'launched' => 0);

	it('is taken when no runner works, kept by the runner that has it, and refused while another works', function () use ($idle) {
		plugin_test_queue_db_result('db_fetch_row', $idle);
		plugin_test_queue_db_result('db_affected_rows', 1);

		expect(flowview_mq_runner_acquire('abc'))->toBeTrue();

		$take = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_runner')[0];

		expect($take['sql'])->toContain('AND token = ?')
			->and($take['params'][0])->toBe('abc');

		plugin_test_queue_db_result('db_fetch_row', array_merge($idle, array('token' => 'abc', 'heartbeat' => time())));
		plugin_test_queue_db_result('db_fetch_row', array_merge($idle, array('token' => 'def', 'heartbeat' => time())));

		expect(flowview_mq_runner_acquire('abc'))->toBeTrue()
			->and(flowview_mq_runner_acquire('abc'))->toBeFalse();
	});

	it('beats in the lease and in the row of the Filter it works on', function () {
		flowview_mq_runner_heartbeat('abc', 4);
		flowview_mq_runner_heartbeat('abc', 0);

		expect(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_runner'))->toHaveCount(2)
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue'))->toHaveCount(1);
	});

	it('starts no runner when another request started one at the same moment', function () use ($idle) {
		$GLOBALS['__test_config']['path_php_binary'] = PHP_BINARY;

		plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
		plugin_test_queue_db_result('db_fetch_row', $idle);
		plugin_test_queue_db_result('db_affected_rows', 0);

		expect(flowview_mq_dispatch())->toBeFalse()
			->and($GLOBALS['__test_exec'])->toBe(array());
	});

	it('claims the Filter that waited longest, and nothing when none waits or every claim is lost', function () {
		plugin_test_queue_db_result('db_fetch_cell_prepared', '4');
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row());
		plugin_test_queue_db_result('db_affected_rows', 1);
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('status' => 'running', 'token' => 'abc')));

		expect(flowview_mq_claim_next('abc')['status'])->toBe('running')
			->and(flowview_mq_claim_next('abc'))->toBeNull();

		foreach (range(1, 10) as $try) {
			plugin_test_queue_db_result('db_fetch_cell_prepared', '4');
			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('status' => 'running')));
		}

		expect(flowview_mq_claim_next('abc'))->toBeNull();
	});

	it('stops a Filter that was cancelled, taken over or deleted', function () {
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'running', 'token' => 'abc'));
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'cancel', 'token' => 'abc'));
		plugin_test_queue_db_result('db_fetch_row_prepared', array('status' => 'running', 'token' => 'def'));

		expect(flowview_mq_should_stop(4, 'abc'))->toBeFalse()
			->and(flowview_mq_should_stop(4, 'abc'))->toBeTrue()
			->and(flowview_mq_should_stop(4, 'abc'))->toBeTrue()
			->and(flowview_mq_should_stop(4, 'abc'))->toBeTrue();
	});

	it('cancels a disabled Filter and moves the queue of the earlier releases in, on a poller cycle', function () {
		// no runner, nothing running, Filter 4 queued but no longer enabled
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array());
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('query_id' => '4')));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array());
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row());
		plugin_test_queue_db_result('db_affected_rows', 1);
		// the settings queue of an earlier release, and a setting that only looks like it
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('name' => 'FLOWVIEW_REMATERIALIZE_QUEUE_8', 'value' => 'x'),
			array('name' => 'flowview_rematerialize_queue_9', 'value' => 'tok9'),
		));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => '9')));
		plugin_test_queue_db_result('db_affected_rows', 1);

		expect(flowview_materialize_reap())->toBe(array('reclaimed' => 0, 'cancelled' => 1));

		$deleted = plugin_test_db_calls('db_execute_prepared', 'DELETE FROM settings');
		$queued  = plugin_test_db_calls('db_execute_prepared', 'INSERT IGNORE INTO plugin_flowview_materialize_queue');

		expect(array_column($deleted, 'params'))->toBe(array(array('flowview_rematerialize_queue_9', 'tok9')))
			->and($queued[0]['params'][0])->toBe(9)
			->and($queued[0]['params'])->toContain('changed');
	});

	it('cancels no Filter on a poller cycle when the enabled Filters can not be read', function () {
		// no runner, nothing running, Filter 4 queued, and the read of the enabled Filters fails
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array());
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('query_id' => '4')));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
		// what a cancel of Filter 4 would read and change, were one made
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row());
		plugin_test_queue_db_result('db_affected_rows', 1);

		expect(flowview_materialize_reap())->toBe(array('reclaimed' => 0, 'cancelled' => 0))
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue'))->toBeEmpty();
	});
});
describe('what the review of the queue found', function () {
	it('still runs the partitions of a run that failed along with its follow-up', function () {
		$running = plugin_test_queue_row(array('status' => 'running', 'token' => 'abc', 'partitions' => '', 'requeue' => '1', 'next_partitions' => 'plugin_flowview_raw_2024002'));

		[$row, $outcome] = plugin_test_mq($running, 'finish', array('token' => 'abc', 'result' => 'failed'));

		// every partition, as the run that failed was for every partition
		expect($outcome)->toBe('requeued')
			->and($row['partitions'])->toBe('');

		[$row] = plugin_test_mq(array_merge($running, array('partitions' => 'plugin_flowview_raw_2024001')), 'finish', array('token' => 'abc', 'result' => 'complete'));

		expect($row['partitions'])->toBe('plugin_flowview_raw_2024002');
	});

	it('keeps the lease of a runner on this host whose process lives, however long it has not beaten', function () {
		if (!is_dir('/proc/' . getmypid())) {
			$this->markTestSkipped('procfs is not available.');
		}

		[$runner, $pid] = plugin_test_spawn(array(PHP_BINARY, '-r', 'sleep(30);', 'materialize_queries.php'), 'materialize_queries.php');
		$now    = 1700001000;

		try {
			expect(flowview_mq_runner_alive(array('token' => 'abc', 'pid' => $pid, 'host' => flowview_mq_host(), 'heartbeat' => $now - FLOWVIEW_MQ_REMOTE_STALE - 1), $now))->toBeTrue();
		} finally {
			proc_terminate($runner, 9);
			proc_close($runner);
		}
	});

	it('leaves a Filter a runner claimed after the lease was first read to that runner', function () {
		// the lease was free when the poller looked, then a runner took it and claimed Filter 4
		plugin_test_queue_db_result('db_fetch_row', array('token' => '', 'pid' => 0, 'host' => '', 'heartbeat' => 0, 'launched' => 0));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('query_id' => 4, 'token' => 'new', 'pid' => getmypid(), 'host' => flowview_mq_host())));
		plugin_test_queue_db_result('db_fetch_row', array('token' => 'new', 'pid' => getmypid(), 'host' => flowview_mq_host(), 'heartbeat' => time(), 'launched' => 0));

		expect(flowview_materialize_reap()['reclaimed'])->toBe(0)
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue'))->toBeEmpty();
	});

	it('stops the worker of a runner that was killed outright before it runs the Filter again', function () {
		if (!function_exists('posix_kill') || !is_dir('/proc/' . getmypid())) {
			$this->markTestSkipped('procfs and posix are not available.');
		}

		[$worker, $pid] = plugin_test_spawn(array(PHP_BINARY, '-r', 'sleep(30);', 'materialize_queries.php', '--worker'), '--worker');

		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('query_id' => 4, 'token' => 'old', 'pid' => $pid, 'host' => flowview_mq_host())));

		try {
			expect(flowview_materialize_reap()['reclaimed'])->toBe(0)
				->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_materialize_queue'))->toBeEmpty()
				->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('outlived its runner');

			usleep(300000);

			expect(proc_get_status($worker)['running'])->toBeFalse();
		} finally {
			proc_terminate($worker, 9);
			proc_close($worker);
		}
	});

	it('keeps the partitions whose cache is to be removed until the next run claims the Filter', function () {
		[$row, $outcome] = plugin_test_mq(null, 'request', array('purge' => array('plugin_flowview_raw_2024002')));

		expect($outcome)->toBe('queued')
			->and($row['purge_partitions'])->toBe('plugin_flowview_raw_2024002');

		[$running] = plugin_test_mq($row, 'claim', array('token' => 'abc', 'pid' => 1));

		expect($running['purge_partitions'])->toBe('');

		[$row, $outcome] = plugin_test_mq($running, 'request', array('mode' => 'followup', 'partitions' => array('plugin_flowview_raw_2024001'), 'purge' => array('plugin_flowview_raw_2024001')));

		expect($outcome)->toBe('followup')
			->and($row['purge_partitions'])->toBe('plugin_flowview_raw_2024001');

		// a request that changes nothing else still keeps them
		[$row] = plugin_test_mq(plugin_test_queue_row(), 'request', array('purge' => array('plugin_flowview_raw_2024003')));

		expect($row['purge_partitions'])->toBe('plugin_flowview_raw_2024003');
	});

	it('hands the partitions to remove to the runner that claims the Filter', function () {
		plugin_test_queue_db_result('db_fetch_cell_prepared', '4');
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('purge_partitions' => 'plugin_flowview_raw_2024002')));
		plugin_test_queue_db_result('db_affected_rows', 1);
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('status' => 'running', 'token' => 'abc')));

		expect(flowview_mq_claim_next('abc')['purge_partitions'])->toBe('plugin_flowview_raw_2024002');
	});

	it('keeps the process of the worker with the Filter', function () {
		flowview_mq_record_worker(4, 'abc', 77);

		expect(plugin_test_db_calls('db_execute_prepared', 'SET pid = ?')[0]['params'])->toBe(array(77, 4, 'abc'));
	});

	it('keeps the earlier queue for retry when the enabled Filters cannot be read', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [
			['name' => 'flowview_rematerialize_queue_9', 'value' => 'tok9'],
		]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

		expect(flowview_materialize_request([3, 5]))->toBe([3 => 'conflict', 5 => 'conflict'])
			->and(flowview_mq_migrate_settings_queue())->toBe([])
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM settings'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT IGNORE INTO plugin_flowview_materialize_queue'))->toBeEmpty();
	});

	it('removes an entry of the earlier queue only once the queue has it', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('name' => 'flowview_rematerialize_queue_9', 'value' => 'tok9'),
			array('name' => 'flowview_rematerialize_queue_0', 'value' => 'tok0'),
		));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => '9')));

		// the row of Filter 9 keeps changing
		foreach (range(1, 5) as $try) {
			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('query_id' => '9', 'status' => 'complete')));
		}

		expect(flowview_mq_migrate_settings_queue())->toBe(array())
			->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM settings'), 'params'))->toBe(array(array('flowview_rematerialize_queue_0', 'tok0')));
	});
});

describe('what the second review of the queue found', function () {
	$idle = array('token' => '', 'pid' => 0, 'host' => '', 'query_id' => 0, 'started' => 0, 'heartbeat' => 0, 'launched' => 0);

	it('starts no runner, and says why, without the PHP binary, leaving the launch to a later cycle', function () use ($idle) {
		foreach (array('', '/nonexistent/php') as $php) {
			$GLOBALS['__test_config']['path_php_binary'] = $php;

			plugin_test_queue_db_result('db_fetch_cell_prepared', 1);
			plugin_test_queue_db_result('db_fetch_row', $idle);

			expect(flowview_mq_dispatch())->toBeFalse();
		}

		expect($GLOBALS['__test_exec'])->toBe(array())
			->and(plugin_test_db_calls('db_execute_prepared', 'SET launched = ?'))->toBeEmpty()
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('PHP Binary Path');
	});

	it('leaves a running Filter whose own heartbeat is recent, and counts only what it took back', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('query_id' => 4, 'token' => 'abc', 'pid' => 0, 'host' => '', 'heartbeat' => time() - 5),
			array('query_id' => 5, 'token' => 'def', 'pid' => 0, 'host' => '', 'heartbeat' => 0),
		));
		// Filter 5 was finished by its runner before it could be taken back
		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row(array('query_id' => '5', 'status' => 'complete')));

		expect(flowview_materialize_reap()['reclaimed'])->toBe(0)
			->and(plugin_test_db_calls('db_fetch_row_prepared', 'FROM plugin_flowview_materialize_queue'))->toHaveCount(1);
	});

	it('tries a change again a little later when other requests keep changing the row', function () {
		foreach (range(1, FLOWVIEW_MQ_CAS_TRIES - 1) as $try) {
			plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row());
			plugin_test_queue_db_result('db_affected_rows', 0);
		}

		plugin_test_queue_db_result('db_fetch_row_prepared', plugin_test_queue_row());
		plugin_test_queue_db_result('db_affected_rows', 1);

		expect(flowview_mq_apply(4, 'claim', array('token' => 'abc', 'pid' => 1)))->toBe('claimed');
	});

	it('stops the parallel queries of a materialization of the Filter that live on, but not the reports of users', function () {
		$GLOBALS['flowview_filter_md5sums'][4] = array('nat' => array('aaaa'), 'non_nat' => array('bbbb'));

		expect(flowview_mq_stop_filter_requests(4))->toBe(array());

		// the runners of requests 990 to 992, and request 990 is someone else's Filter
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('pid' => 4999999, 'taskname' => 'db_query_990', 'age' => 5),
			array('pid' => 4999998, 'taskname' => 'db_query_991', 'age' => 5),
			array('pid' => 4999997, 'taskname' => 'db_query_992', 'age' => 5),
		));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('id' => 990, 'md5sum_tables' => 'zzzz'),
			array('id' => 991, 'md5sum_tables' => 'aaaa'),
			array('id' => 992, 'md5sum_tables' => 'bbbb'),
		));
		// only 991 was started by a materialization
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => '991')));

		try {
			expect(flowview_mq_stop_filter_requests(4))->toBe(array(991));
		} finally {
			unset($GLOBALS['flowview_filter_md5sums']);
		}

		$lookup = plugin_test_db_calls('db_fetch_assoc_prepared', 'WHERE user_id = 0')[0];

		expect($lookup['params'])->toBe(array(991, 992))
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM parallel_database_query')[1]['params'])->toBe(array(991));

		$GLOBALS['flowview_filter_md5sums'][4] = array('nat' => array('aaaa'), 'non_nat' => array());
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('pid' => 4999999, 'taskname' => 'db_query_990', 'age' => 5)));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => 990, 'md5sum_tables' => 'zzzz')));

		try {
			expect(flowview_mq_stop_filter_requests(4))->toBe(array());
		} finally {
			unset($GLOBALS['flowview_filter_md5sums']);
		}
	});

	it('stops a materialization of an earlier release on upgrade and queues its Filters again', function () {
		[$old, $pid] = plugin_test_spawn(array(PHP_BINARY, '-r', 'sleep(30);', 'materialize_queries.php', '--query-id=15'), 'materialize_queries.php');

		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
			array('id' => 10, 'pid' => $pid, 'taskid' => 15),
			array('id' => 11, 'pid' => 4999999, 'taskid' => 15),
			array('id' => 12, 'pid' => 4999998, 'taskid' => 0),
		));
		plugin_test_queue_db_result('db_fetch_assoc_prepared', array(array('id' => '15')));
		plugin_test_queue_db_result('db_affected_rows', 1);

		try {
			expect(flowview_mq_retire_legacy_runs())->toBe(array(15));

			usleep(300000);

			expect(proc_get_status($old)['running'])->toBeFalse();
		} finally {
			proc_terminate($old, 9);
			proc_close($old);
		}

		expect(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM processes'), 'params'))->toBe(array(array(10), array(11), array(12)))
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT IGNORE INTO plugin_flowview_materialize_queue')[0]['params'])->toContain('upgrade')
			->and(flowview_mq_retire_legacy_runs())->toBe(array());
	});
});
