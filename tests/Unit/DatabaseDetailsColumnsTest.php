<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* tests/ ships inside the plugin directory, so this file does nothing outside the test runner */
if (!function_exists('beforeAll')) {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
	}

	exit;
}

/*
 * flowview_get_item_details() in flowview_databases.php builds its WHERE
 * clause from the keys of the row id that the Databases page sends back.  The
 * keys are column names, which can not be bound, so only the columns of the
 * table are accepted.
 *
 * flowview_databases.php is a web entry point that includes auth.php when it
 * is loaded, so the functions under test are read out of the file and defined
 * on their own, against the Cacti doubles of the unit bootstrap.
 */

/**
 * Defines the named functions of a plugin source file without running the
 * rest of the file.
 *
 * @param string   $relative_file The file, relative to the plugin directory
 * @param string[] $names         The functions to define
 *
 * @return void
 */
function flowview_test_define_functions(string $relative_file, array $names): void {
	$tokens = token_get_all(plugin_test_read_source($relative_file));
	$count  = count($tokens);

	for ($i = 0; $i < $count; $i++) {
		if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
			continue;
		}

		$j = $i + 1;

		while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
			$j++;
		}

		if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || !in_array($tokens[$j][1], $names, true) || function_exists($tokens[$j][1])) {
			continue;
		}

		$code  = '';
		$depth = 0;
		$open  = false;

		for ($k = $i; $k < $count; $k++) {
			$text  = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
			$code .= $text;

			if ($text === '{' || (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
				$depth++;
				$open = true;
			} elseif ($text === '}') {
				$depth--;

				if ($open && $depth === 0) {
					break;
				}
			}
		}

		/* the code is the plugin's own source, read from the repository */
		eval($code);
	}
}

beforeAll(function () {
	if (!function_exists('html_start_box')) { function html_start_box(...$args) {} }
	if (!function_exists('html_end_box'))   { function html_end_box(...$args) {} }

	if (!function_exists('array_rekey')) {
		function array_rekey($array, $key, $value) {
			$ret = [];

			foreach ((array) $array as $item) {
				$ret[$item[$key]] = is_array($value) ? array_intersect_key($item, array_flip($value)) : $item[$value];
			}

			return $ret;
		}
	}

	flowview_test_define_functions('flowview_databases.php', ['flowview_get_item_details', 'flowview_print_details', 'get_all_columns']);
});

beforeEach(function () {
	plugin_test_reset();
});

/**
 * Queues the database answers of one details request and runs it.
 *
 * @param array $ids The row id the page sends, as column => value
 *
 * @return array{result: bool, output: string}
 */
function flowview_test_item_details(array $ids): array {
	set_request_var('tab', 'aut_num');
	set_request_var('id', 'line_' . base64_encode((string) json_encode($ids)));

	/* SHOW TABLES LIKE, for flowview_db_table_exists() */
	plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_aut_num');

	/* includes/arrays.php reads three lists, then SHOW COLUMNS is read */
	plugin_test_queue_db_result('db_fetch_assoc', []);
	plugin_test_queue_db_result('db_fetch_assoc', []);
	plugin_test_queue_db_result('db_fetch_assoc', []);
	plugin_test_queue_db_result('db_fetch_assoc', [
		['Field' => 'aut_num', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
		['Field' => 'source',  'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
		['Field' => 'descr',   'Type' => 'varchar(128)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
	]);

	plugin_test_queue_db_result('db_fetch_row_prepared', ['aut_num' => 'AS64500', 'source' => 'TEST', 'descr' => 'Example <b>network</b>']);

	ob_start();
	$result = flowview_get_item_details();
	$output = (string) ob_get_clean();

	return ['result' => $result, 'output' => $output];
}

/**
 * @return array<int, array> The prepared row reads that were made
 */
function flowview_test_row_reads(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_fetch_row_prepared';
	}));
}

it('reads the row by the columns of the table it was sent', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64500', 'source' => 'TEST']);
	$reads   = flowview_test_row_reads();

	expect($details['result'])->toBeTrue()
		->and($reads)->toHaveCount(1)
		->and($reads[0]['sql'])->toContain('FROM plugin_flowview_irr_aut_num')
		->and($reads[0]['sql'])->toContain('WHERE aut_num = ? AND source = ?')
		->and($reads[0]['params'])->toBe(['AS64500', 'TEST']);
});

it('escapes the values of the row it shows', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64500', 'source' => 'TEST']);

	expect($details['output'])->toContain('Example &lt;b&gt;network&lt;/b&gt;')
		->and($details['output'])->not->toContain('<b>network</b>');
});

it('reads nothing when a key is not a column of the table', function () {
	$details = flowview_test_item_details(['aut_num' => 'AS64501', 'aut_num OR source' => 'TEST']);

	expect($details['result'])->toBeFalse()
		->and(flowview_test_row_reads())->toBe([])
		->and($details['output'])->toBe('');
});

it('reads nothing when a key is a column of another table', function () {
	$details = flowview_test_item_details(['route' => '192.0.2.0/24']);

	expect($details['result'])->toBeFalse()
		->and(flowview_test_row_reads())->toBe([]);
});
