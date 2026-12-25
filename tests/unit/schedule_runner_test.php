<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression guards for plugin_flowview_run_schedule(), the daily scheduled
 * report runner. When a schedule points at a query that has since been
 * deleted, the runner used to read $query['timespan'], $query['name'] and
 * run the empty result through run_flow_query(), emitting a burst of
 * "Undefined array key" / "array offset on bool" wanings into the PHP log
 * on every scheduled run. The runner now logs a single explanatory waning
 * and retuns before touching the missing row.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/database.php';
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	plugin_test_reset();
	$GLOBALS['__test_cacti_log'] = array();
});

it('skips a schedule whose query was deleted and logs why', function () {
	/* the schedule still exists, but the query it points at is gone */
	plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 5, 'title' => 'Nightly', 'query_id' => 42));
	plugin_test_queue_db_result('db_fetch_row_prepared', array());

	plugin_flowview_run_schedule(5, 11);

	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('references Query 42 which no longer exists');
});

it('skips a schedule that no longer exists and logs why', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', array());

	plugin_flowview_run_schedule(7, 11);

	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Flowview Schedule 7 no longer exists');
});

it('skips a schedule whose Filter is disabled before running it', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 5, 'title' => 'Nightly', 'query_id' => 42));
	plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 42, 'name' => 'Top Talkers', 'enabled' => '', 'timespan' => 0));

	plugin_flowview_run_schedule(5, 11);

	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('uses Filter 42 which is disabled')
		->and(plugin_test_db_calls('db_fetch_cell', 'FROM plugin_config'))->toBeEmpty();
});

it('logs a schedule whose report has no rows, without reading a result it does not have', function () {
	if (!function_exists('cacti_session_close')) {
		function cacti_session_close(): void {
		}
	}

	plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 5, 'title' => 'Nightly', 'query_id' => 42, 'format_file' => ''));
	plugin_test_queue_db_result('db_fetch_row_prepared', array('id' => 42, 'name' => 'Top Talkers', 'timespan' => 0));

	// the report finds no Filter row, so it has no result
	plugin_flowview_run_schedule(5, 11);

	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Returned not Data');
});

it('runs the queue entry Cacti passes, whichever Cacti starts it', function ($options, $expected) {
	expect(flowview_schedule_queue_id($options))->toBe($expected);
})->with(array(
	'Cacti 1.3, with the schedule and the queue entry' => array(array('report-id' => '7', 'queue-id' => '42'), 42),
	'Cacti 1.2, with the queue entry alone'            => array(array('report-id' => '42'), 42),
	'a repeated option'                                => array(array('report-id' => array('1', '42')), 42),
	'neither'                                          => array(array('scheduled' => false), 0),
));

it('removes the entries a scheduler that ended left running, so their schedules are queued again', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
		array('id' => 31, 'name' => 'Nightly', 'source_id' => 5),
	));

	// no report child holds a registration for the schedule
	plugin_test_queue_db_result('db_fetch_cell_prepared', '0');

	expect(flowview_schedule_clear_stale_runs())->toBe(1)
		->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM reports_queued')[0]['params'])->toBe(array('flowview', 'running'))
		->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM processes')[0]['params'])->toBe(array('flowsched', 'child_5'))
		->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM reports_queued'), 'params'))->toBe(array(array(31, 'running')))
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain("'Nightly' (Schedule 5)");
});

it('keeps the entry of a report still running after its scheduler was killed', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', array(
		array('id' => 31, 'name' => 'Nightly', 'source_id' => 5),
		array('id' => 32, 'name' => 'Weekly', 'source_id' => 6),
	));

	// the Nightly child is still registered and within its timeout, the Weekly one is gone
	plugin_test_queue_db_result('db_fetch_cell_prepared', '1');
	plugin_test_queue_db_result('db_fetch_cell_prepared', '0');

	expect(flowview_schedule_clear_stale_runs())->toBe(1)
		->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM processes')[0]['sql'])->toContain('UNIX_TIMESTAMP(started) + timeout >= UNIX_TIMESTAMP()')
		->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM reports_queued'), 'params'))->toBe(array(array(32, 'running')))
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain("Keeping the FlowView Scheduled Report 'Nightly'");
});

it('removes no entries, rather than failing, when the queued reports can not be read', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', false);

	expect(flowview_schedule_clear_stale_runs())->toBe(0)
		->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM reports_queued'))->toBeEmpty();
});

/*
 * Schedule anchoring, kept in step with Cacti core's api_scheduler fixes: a
 * zero interval or unparsable base time is refused instead of looping or
 * counting from 1970, and runs advance in whole intervals from the base
 * time rather than drifting to whenever the poller picked them up.
 */
it('anchors a past base time to the slot before the next send', function () {
	$base = strtotime('2026-01-01 08:00:00');
	$now  = $base + 3 * 86400 + 3600;

	expect(flowview_schedule_initial_lastsent('2026-01-01 08:00:00', 86400, $now))->toBe($base + 3 * 86400);
});

it('anchors a future base time one interval before it', function () {
	$base = strtotime('2026-01-10 08:00:00');

	expect(flowview_schedule_initial_lastsent('2026-01-10 08:00:00', 3600, $base - 60))->toBe($base - 3600);
});

it('refuses a zero interval or an unusable base time', function () {
	expect(flowview_schedule_initial_lastsent('2026-01-01 08:00:00', 0, time()))->toBeFalse()
		->and(flowview_schedule_initial_lastsent('', 3600, time()))->toBeFalse()
		->and(flowview_schedule_initial_lastsent('not a date', 3600, time()))->toBeFalse();
});

it('advances lastsent in whole intervals from the schedule', function () {
	$lastsent = strtotime('2026-01-01 08:00:00');

	// picked up late, and after several missed slots
	expect(flowview_schedule_advance_lastsent($lastsent, 3600, $lastsent + 3600 + 290))->toBe($lastsent + 3600)
		->and(flowview_schedule_advance_lastsent($lastsent, 3600, $lastsent + 5 * 3600 + 10))->toBe($lastsent + 5 * 3600);
});

it('leaves lastsent alone for a manual send between slots', function () {
	$lastsent = strtotime('2026-01-01 08:00:00');

	expect(flowview_schedule_advance_lastsent($lastsent, 86400, $lastsent + 3600))->toBe($lastsent);
});

it('keeps a future anchor for a manual send before the first slot', function () {
	$lastsent = strtotime('2026-01-10 07:00:00');

	expect(flowview_schedule_advance_lastsent($lastsent, 3600, strtotime('2026-01-01 12:00:00')))->toBe($lastsent);
});

it('rebases lastsent so a corrected interval keeps the next send', function () {
	$base = strtotime('2026-01-10 08:00:00');

	// a weekly schedule saved under the old 5 day week still sends at its base time
	expect(flowview_schedule_rebase_lastsent($base - 432000, 432000, 604800))->toBe($base - 604800)
		->and(flowview_schedule_rebase_lastsent(0, 432000, 604800))->toBe(0)
		->and(flowview_schedule_rebase_lastsent(100000, 432000, 604800))->toBe(100000);
});

it('marks a schedule Stale once its send is over 15 minutes overdue, unless it is disabled', function () {
	$now = strtotime('2026-01-10 08:00:00');
	$row = ['enabled' => 'on', 'lastsent' => $now - 3600, 'sendinterval' => 3600];

	expect(flowview_schedule_status_pill($row, $now + 900))->toContain('ccPill--up')->toContain('>Active<')
		->and(flowview_schedule_status_pill($row, $now + 901))->toContain('ccPill--warn')->toContain('>Stale<')->toContain('due at 2026-01-10 08:00')
		->and(flowview_schedule_status_pill(['enabled' => ''] + $row, $now + 86400))->toContain('ccPill--none')->toContain('>Disabled<');
});

it('marks a schedule whose Filter is gone an Error, and one whose Filter is disabled, as neither is sent', function () {
	$now = strtotime('2026-01-10 08:00:00');
	$row = ['enabled' => 'on', 'lastsent' => $now - 3600, 'sendinterval' => 3600, 'filter_id' => 4, 'filter_enabled' => 'on'];

	expect(flowview_schedule_status_pill($row, $now))->toContain('>Active<')
		->and(flowview_schedule_status_pill(['filter_id' => null] + $row, $now))->toContain('ccPill--down')->toContain('>Error<')->toContain('Its Filter no longer exists')
		->and(flowview_schedule_status_pill(['filter_id' => null, 'enabled' => ''] + $row, $now))->toContain('>Error<')
		->and(flowview_schedule_status_pill(['filter_enabled' => ''] + $row, $now))->toContain('ccPill--warn')->toContain('>Filter Disabled<')
		->and(flowview_schedule_status_pill(['filter_enabled' => '', 'enabled' => ''] + $row, $now))->toContain('>Disabled<');
});

it('names an interval as it is offered, and any other in its largest whole unit', function () {
	$offered = [86400 => 'Every Day', 604800 => 'Every Week'];

	expect(flowview_schedule_interval_label(604800, $offered))->toBe('Every Week')
		->and(flowview_schedule_interval_label(432000, $offered))->toBe('Every 5 Days')
		->and(flowview_schedule_interval_label(1209600, $offered))->toBe('Every 2 Weeks')
		->and(flowview_schedule_interval_label(604800 * 3, []))->toBe('Every 3 Weeks')
		->and(flowview_schedule_interval_label(604800, []))->toBe('Every Week')
		->and(flowview_schedule_interval_label(86400, []))->toBe('Every Day')
		->and(flowview_schedule_interval_label(3600, []))->toBe('Every Hour')
		->and(flowview_schedule_interval_label(10800, []))->toBe('Every 3 Hours')
		->and(flowview_schedule_interval_label(300, []))->toBe('Every 5 Minutes')
		->and(flowview_schedule_interval_label(60, []))->toBe('Every Minute')
		->and(flowview_schedule_interval_label(1, []))->toBe('Every Second')
		->and(flowview_schedule_interval_label(45, []))->toBe('Every 45 Seconds');
});

it('corrects the intervals saved when a week was 5 days, keeping the next send, and does nothing once done', function () {
	$base = strtotime('2026-01-10 08:00:00');

	plugin_test_queue_db_result('db_fetch_assoc', [['id' => 7, 'sendinterval' => 432000, 'lastsent' => $base - 432000], ['id' => 8, 'sendinterval' => 1728000, 'lastsent' => $base - 1728000]]);

	expect(flowview_schedule_correct_intervals())->toBe(2);

	$updates = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_schedules');

	expect(array_column($updates, 'params'))->toBe([[604800, $base - 604800, 7, 432000, $base - 432000], [2592000, $base - 2592000, 8, 1728000, $base - 1728000]])
		->and($updates[0]['sql'])->toContain('AND sendinterval = ?')->toContain('AND lastsent = ?');

	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_assoc', []);

	expect(flowview_schedule_correct_intervals())->toBe(0)
		->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE'))->toBeEmpty();
});

it('records a send from the schedule as it is, reading it again when it changed meanwhile', function () {
	$base = strtotime('2026-01-10 08:00:00');
	$now  = $base + 3600 + 120;

	// recorded at once
	plugin_test_queue_db_result('db_fetch_row_prepared', ['sendinterval' => 3600, 'lastsent' => $base]);
	plugin_test_queue_db_result('db_affected_rows', 1);

	expect(flowview_schedule_record_send(5, $now))->toBeTrue();

	$update = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_schedules');

	expect($update[0]['sql'])->toContain('AND sendinterval = ?')->toContain('AND lastsent = ?')
		->and($update[0]['params'])->toBe([$base + 3600, date('Y-m-d H:i:s', $now), 5, 3600, $base]);

	// the poller corrected the interval meanwhile, so it is moved on from the corrected schedule
	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_row_prepared', ['sendinterval' => 432000, 'lastsent' => $base]);
	plugin_test_queue_db_result('db_affected_rows', 0);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['sendinterval' => 604800, 'lastsent' => $base - 172800]);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['sendinterval' => 604800, 'lastsent' => $base - 172800]);
	plugin_test_queue_db_result('db_affected_rows', 1);

	expect(flowview_schedule_record_send(5, $base + 432000))->toBeTrue()
		->and(array_column(plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_schedules'), 'params')[1])->toBe([$base - 172800 + 604800, date('Y-m-d H:i:s', $base + 432000), 5, 604800, $base - 172800]);

	// nothing changed, as it already held what was written, such as a manual send before its first slot in the same second
	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_row_prepared', ['sendinterval' => 3600, 'lastsent' => $now + 60]);
	plugin_test_queue_db_result('db_affected_rows', 0);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['sendinterval' => 3600, 'lastsent' => $now + 60]);

	expect(flowview_schedule_record_send(5, $now))->toBeTrue()
		->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE'))->toHaveCount(1);

	// gone
	plugin_test_reset();
	plugin_test_queue_db_result('db_fetch_row_prepared', []);

	expect(flowview_schedule_record_send(5, $now))->toBeFalse();

	// it kept changing
	plugin_test_reset();

	for ($i = 0; $i < 3; $i++) {
		plugin_test_queue_db_result('db_fetch_row_prepared', ['sendinterval' => 3600, 'lastsent' => $base + $i]);
		plugin_test_queue_db_result('db_affected_rows', 0);
		plugin_test_queue_db_result('db_fetch_row_prepared', ['sendinterval' => 3600, 'lastsent' => $base + 100 + $i]);
	}

	expect(flowview_schedule_record_send(5, $now))->toBeFalse()
		->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE'))->toHaveCount(3);
});

it('tells which Schedules send each Filter', function () {
	expect(flowview_filter_schedules([]))->toBe([]);

	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['query_id' => '4', 'title' => 'Daily'], ['query_id' => '4', 'title' => 'Weekly'], ['query_id' => '9', 'title' => 'Hourly']]);

	expect(flowview_filter_schedules(['4', 9, 4, 12]))->toBe([4 => ['Daily', 'Weekly'], 9 => ['Hourly']])
		->and(end($GLOBALS['__test_db_calls'])['params'])->toBe([4, 9, 12]);
});

it('falls back to the run minute without a usable anchor', function () {
	$now = strtotime('2026-01-01 08:07:42');

	expect(flowview_schedule_advance_lastsent(0, 3600, $now))->toBe(strtotime('2026-01-01 08:07:00'))
		->and(flowview_schedule_advance_lastsent(strtotime('2026-01-01 07:00:00'), 0, $now))->toBe(strtotime('2026-01-01 08:07:00'));
});

it('counts live schedule children using the registration columns', function () {
	$child = proc_open([PHP_BINARY, '-r', 'echo "ready\n"; sleep(10);', '--', 'run_schedule.php'], [1 => ['pipe', 'w']], $pipes);

	try {
		expect(fgets($pipes[1]))->toBe("ready\n");
		$pid = proc_get_status($child)['pid'];
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [['pid' => $pid], ['pid' => 0]]);
		expect(flowview_schedule_running_children())->toBe(1);
	} finally {
		fclose($pipes[1]);
		proc_terminate($child);
		proc_close($child);
	}

	plugin_test_queue_db_result('db_fetch_assoc_prepared', false);
	expect(flowview_schedule_running_children())->toBeFalse();

	$query = plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM processes')[0];

	expect($query['sql'])->toContain('tasktype = ?', 'taskname LIKE ?', 'UNIX_TIMESTAMP(started) + timeout >= UNIX_TIMESTAMP()')
		->and($query['params'])->toBe(['flowsched', 'child_%'])
		->and(plugin_test_read_source('run_schedule.php'))->toMatch('/if \(\$running < \$concurrent_processes\).*?\n\t\t\}\s*sleep\(1\);/s');
});

it('reads the previous schedule only on edits and reports failed device and schedule writes', function () {
	$schedule = plugin_test_read_source('flowview_schedules.php');

	expect($schedule)->toContain("\$schedule_id = get_filter_request_var('id')", "\$save['id'] ? flowview_db_fetch_row_prepared", "WHERE id = ?', [\$save['id']])")
		->and($schedule)->toContain('if (!$id || is_error_message())')
		->and(plugin_test_read_source('flowview_devices.php'))->toContain('if (!$id || is_error_message())');
});
