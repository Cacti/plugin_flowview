<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The plugin's minimum PHP version is declared as `php` in INFO and enforced
 * by setup.php. Cacti reads no PHP requirement from INFO, but it honours a
 * false return from plugin_flowview_install() (the plugin is left needing
 * configuration with its hooks disabled) and from
 * plugin_flowview_check_config() (enable is refused).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	plugin_test_reset();
	$GLOBALS['__test_cacti_log'] = [];
	$GLOBALS['__test_cacti_log_print'] = [];
	$GLOBALS['__test_messages'] = [];
	$_SERVER['PHP_SELF']         = '/graphs.php';
});

it('reports every PHP release below 8.2 as unsupported', function (int $version_id) {
	expect(flowview_php_supported($version_id))->toBeFalse();
})->with([
	'PHP 7.4.33' => [70433],
	'PHP 8.0.30' => [80030],
	'PHP 8.0.99' => [80099],
	'PHP 8.1.99' => [80199],
]);

it('reports PHP 8.2 and later as supported', function (int $version_id) {
	expect(flowview_php_supported($version_id))->toBeTrue();
})->with([
	'PHP 8.2.0'  => [80200],
	'PHP 8.2.36' => [80236],
	'PHP 8.6.0'  => [80600],
]);

it('checks the running interpreter when no version is given', function () {
	expect(flowview_php_supported())->toBe(PHP_VERSION_ID >= 80200);
});

it('names the required and running versions in the message', function () {
	$message = flowview_php_unsupported_message(80030);

	expect($message)->toContain('8.2')->toContain('8.0.30');
	expect(flowview_php_unsupported_message())->toContain(PHP_VERSION);
});

it('declares the same minimum in INFO as the code enforces', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['php'] ?? null)->toBe('8.2');
	expect(flowview_php_supported(80200))->toBeTrue();
	expect(flowview_php_supported(80199))->toBeFalse();
});

it('keeps the Cacti floor unchanged', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['compat'])->toBe('1.2.29');
});

it('refuses to install on an unsupported PHP before touching anything', function () {
	expect(plugin_flowview_install(80030))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log_print'])->toBe([true]);
	expect($GLOBALS['__test_messages'])->toBeEmpty();
	expect($GLOBALS['__test_cacti_log'][0])->toContain('8.0.30');
});

it('refuses to be enabled on an unsupported PHP and logs why', function () {
	expect(plugin_flowview_check_config(70433))->toBeFalse();
	expect($GLOBALS['__test_cacti_log_print'])->toBe([true]);
	expect($GLOBALS['__test_messages'])->toBeEmpty();
	expect($GLOBALS['__test_cacti_log'][0])->toContain('7.4.33');
});

it('refuses to upgrade on an unsupported PHP before touching anything', function () {
	expect(plugin_flowview_upgrade(80030))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log_print'])->toBe([true]);
	expect($GLOBALS['__test_messages'])->toBeEmpty();
});

it('stops automatic upgrades on unsupported PHP before checking database configuration', function () {
	$_SERVER['PHP_SELF'] = '/plugins.php';

	plugin_flowview_check_upgrade(false, 80134);

	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('8.1.34');
	expect($GLOBALS['__test_messages'])->toBeEmpty();
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_exec'] ?? [])->toBeEmpty();
});

it('does not refuse a supported PHP', function () {
	expect(plugin_flowview_upgrade(80200))->toBeFalse();
	expect($GLOBALS['__test_cacti_log'])->toBeEmpty();
});

it('loads setup.php on PHP 7.4 without the include that needs PHP 8.0', function () {
	$source = file_get_contents(dirname(__DIR__, 2) . '/setup.php');

	// The include uses syntax PHP 7.4 cannot parse, so the guard must wrap the
	// only top level require.
	expect($source)->toMatch('/if \(PHP_VERSION_ID >= 80000\) \{\s+require_once\(__DIR__ \. \'\/includes\/nbar_common\.php\'\);\s+\}/');
	expect(preg_match_all('/^require_once/m', $source))->toBe(0);
});
