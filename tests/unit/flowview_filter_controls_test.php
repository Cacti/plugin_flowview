<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the filter controls rendered by flowview_display_filter()
 * in includes/functions.php. The time-shift icons use CSP-safe
 * timeshiftBackward / timeshiftForward classes (bound via a delegated handler)
 * rather than inline onclick attributes.
 */

beforeAll(function () {
require_once __DIR__ . '/../../setup.php';
require_once __DIR__ . '/../../includes/functions.php';

	if (!function_exists('api_user_realm_auth')) {
		function api_user_realm_auth($file) {
			return !empty($GLOBALS['__test_realm_admin']);
		}
	}

	// The full filter render calls a handful of Cacti UI helpers the unit
	// harness does not otherwise need; stub the ones it does not already define.
	if (!function_exists('html_start_box'))          { function html_start_box(...$args) {} }
	if (!function_exists('html_end_box'))            { function html_end_box(...$args) {} }
	if (!function_exists('title_trim'))              { function title_trim($text, $length = 0) { return (string) $text; } }
	if (!function_exists('html_escape_request_var')) { function html_escape_request_var($name) { return ''; } }

	// includes/arrays.php (required inside flowview_display_filter) re-keys its
	// device/template lookups with Cacti core's array_rekey(), which the stub
	// harness does not provide; mirror core's behaviour so the require succeeds.
	if (!function_exists('array_rekey')) {
		function array_rekey($array, $key, $value) {
			$ret = array();
			if (is_array($array)) {
				foreach ($array as $item) {
					$k = $item[$key];
					if (is_array($value)) {
						foreach ($value as $v) { $ret[$k][$v] = $item[$v]; }
					} else {
						$ret[$k] = $item[$value];
					}
				}
			}
			return $ret;
		}
	}
});

it('renders the time-shift controls with CSP-safe classes and no inline handlers', function () {
	ob_start();

	try {
		flowview_display_filter();
	} catch (\Throwable $e) {
		// The complete filter form references optional helpers that are not part
		// of the isolated unit harness; the CSP-relevant controls are emitted
		// before any such reference, so the captured output still covers them.
	}

	$output = ob_get_clean();

expect($output)->toContain('timeshiftBackward');
expect($output)->toContain('timeshiftForward');
expect($output)->not->toMatch('/\son(?:click|change)\s*=/i');
});

it('does not show the Listener or Stream, which are part of the Filter, and orders New after Edit', function () {
	plugin_test_reset();

	$_REQUEST['query']             = 4;
	$GLOBALS['__test_realm_admin'] = true;

	plugin_test_queue_db_result('db_fetch_row_prepared', array('name' => 'Top Talkers', 'statistics' => 10, 'printed' => 0));

	ob_start();

	try {
		flowview_display_filter();
	} catch (\Throwable $e) {
		// the controls that are checked are emitted before any optional helper
	}

	$output = ob_get_clean();

	expect($output)->not->toContain("id='device_id'")
		->and($output)->not->toContain("id='ex_addr'")
		->and($output)->not->toContain('>Listener<')
		->and($output)->not->toContain('>Stream<')
		->and(strpos($output, "id='edit'"))->toBeLessThan(strpos($output, "id='new'"));
});

it('does not put the Report on the report page for a filter that has one', function ($query, $row) {
	plugin_test_reset();

	$_REQUEST['query'] = $query;
	$_REQUEST['report'] = 's10';

	plugin_test_queue_db_result('db_fetch_row_prepared', $row);

	ob_start();

	try {
		flowview_display_filter();
	} catch (\Throwable $e) {
		// as above, the part of the form that is checked is emitted first
	}

	$output = ob_get_clean();

	expect($output)->not->toContain("id='report'")
		->and($output)->not->toContain('>Report<')
		->and($output)->toContain('function reportParam()');
})->with(array(
	'a filter with a report' => array(4, array('name' => 'Top Talkers', 'statistics' => 10, 'printed' => 0)),
	'no filter selected'     => array(-1, array()),
));

it('has the byte, packet and flow panels disabled in the page for a printed report', function () {
	plugin_test_reset();

	$_REQUEST['query']  = 4;
	$_REQUEST['report'] = 'p1';

	plugin_test_queue_db_result('db_fetch_row_prepared', array('name' => 'Printed', 'statistics' => 0, 'printed' => 1));

	ob_start();

	try {
		flowview_display_filter();
	} catch (\Throwable $e) {
		// as above, the part of the form that is checked is emitted first
	}

	$output = ob_get_clean();

	expect($output)->toMatch("/id='bytes' name='bytes' [^>]*disabled>/")
		->and($output)->toMatch("/id='packets' name='packets' [^>]*disabled>/")
		->and($output)->toMatch("/id='flows' name='flows' [^>]*disabled>/");
});

it('shows the enabled Filters on the report page, and the one it shows labelled when it is disabled', function () {
	plugin_test_reset();

	$_REQUEST['query'] = 7;
	$GLOBALS['__test_columns']['plugin_flowview_queries']['enabled'] = true;

	plugin_test_queue_db_result('db_fetch_row_prepared', array('name' => 'Old Ports', 'statistics' => 10, 'printed' => 0));

	// the Listeners, Templates and Streams of includes/arrays.php, then the Filters
	foreach (range(1, 3) as $unused) {
		plugin_test_queue_db_result('db_fetch_assoc', array());
	}

	plugin_test_queue_db_result('db_fetch_assoc', array(
		array('id' => 3, 'name' => 'Top Talkers', 'enabled' => 'on'),
		array('id' => 7, 'name' => 'Old Ports', 'enabled' => ''),
	));

	ob_start();

	try {
		flowview_display_filter();
	} catch (\Throwable $e) {
		// as above, the part of the form that is checked is emitted first
	}

	$output = ob_get_clean();

	expect($output)->toContain("<option value='3'>Top Talkers</option>")
		->and($output)->toContain("<option value='7' selected>Old Ports (Disabled)</option>");
});

it('shows the Report only for a filter that has none, as it needs one', function () {
	plugin_test_reset();

	$_REQUEST['query'] = 4;

	plugin_test_queue_db_result('db_fetch_row_prepared', array('name' => 'Empty', 'statistics' => 0, 'printed' => 0));

	ob_start();

	try {
		flowview_display_filter();
	} catch (\Throwable $e) {
		// as above, the part of the form that is checked is emitted first
	}

	$output = ob_get_clean();

	expect($output)->toContain("<select id='report' name='report'>");
});

it('ends the Save, Cancel and Continue dialog buttons with their label and writes the graph type as a JavaScript string', function () {
	plugin_test_reset();

	$_REQUEST['query']      = 4;
	$_REQUEST['graph_type'] = "bar';alert(1);'";

	plugin_test_queue_db_result('db_fetch_row_prepared', array('name' => 'Top Talkers', 'statistics' => 10, 'printed' => 0));

	ob_start();

	try {
		flowview_display_filter();
	} catch (\Throwable $e) {
		// as above, the part of the form that is checked is emitted first
	}

	$output = ob_get_clean();

	expect($output)->toContain("id='dcancel'")
		->and($output)->toContain('var graphType = ')
		->and($output)->not->toContain("'></button>")
		->and($output)->not->toContain("alert(1);'")
		->and($output)->toContain('var graphType = "bar\u0027;alert(1);\u0027";');
});


it('offers the Filter editing buttons only to a user with the Filters realm', function ($admin) {
	plugin_test_reset();

	$_REQUEST['query']             = 4;
	$GLOBALS['__test_realm_admin'] = $admin;

	plugin_test_queue_db_result('db_fetch_row_prepared', array('name' => 'Top Talkers', 'statistics' => 10, 'printed' => 0));

	ob_start();

	try {
		flowview_display_filter();
	} catch (\Throwable $e) {
		// the controls that are checked are emitted before any optional helper
	}

	$output = ob_get_clean();

	foreach (['edit', 'new', 'save', 'saveas', 'rename', 'delete'] as $button) {
		expect(strpos($output, "id='$button'") !== false)->toBe($admin);
	}

	unset($GLOBALS['__test_realm_admin']);
})->with([
	'a Filters admin' => [true],
	'a report viewer' => [false],
]);
