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

it('prints the stylesheets of the status pills, with that of the theme', function () {
	global $config;

	$theme = sys_get_temp_dir() . '/fv-styles-' . getmypid();
	@mkdir($theme . '/plugins/flowview/css', 0777, true);
	touch($theme . '/plugins/flowview/css/modern.css');

	$saved               = $config['base_path'] ?? null;
	$config['base_path'] = $theme;

	ob_start();
	flowview_status_styles();
	$html = (string) ob_get_clean();

	$config['base_path'] = $saved;

	expect($html)->toContain('plugins/flowview/css/dashboard.css')->toContain('plugins/flowview/css/modern.css');
});

it('falls back to the run minute without a usable anchor', function () {
	$now = strtotime('2026-01-01 08:07:42');

	expect(flowview_schedule_advance_lastsent(0, 3600, $now))->toBe(strtotime('2026-01-01 08:07:00'))
		->and(flowview_schedule_advance_lastsent(strtotime('2026-01-01 07:00:00'), 0, $now))->toBe(strtotime('2026-01-01 08:07:00'));
});
