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
	$_SERVER['PHP_SELF']         = '/graphs.php';
});

it('reports every PHP release below 8.1 as unsupported', function (int $version_id) {
	expect(flowview_php_supported($version_id))->toBeFalse();
})->with([
	'PHP 7.4.33' => [70433],
	'PHP 8.0.30' => [80030],
	'PHP 8.0.99' => [80099],
]);

it('reports PHP 8.1 and later as supported', function (int $version_id) {
	expect(flowview_php_supported($version_id))->toBeTrue();
})->with([
	'PHP 8.1.0'  => [80100],
	'PHP 8.2.36' => [80236],
	'PHP 8.6.0'  => [80600],
]);

it('checks the running interpreter when no version is given', function () {
	expect(flowview_php_supported())->toBe(PHP_VERSION_ID >= 80100);
});

it('names the required and running versions in the message', function () {
	$message = flowview_php_unsupported_message(80030);

	expect($message)->toContain('8.1')->toContain('8.0.30');
	expect(flowview_php_unsupported_message())->toContain(PHP_VERSION);
});

it('declares the same minimum in INFO as the code enforces', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['php'] ?? null)->toBe('8.1');
	expect(flowview_php_supported(80100))->toBeTrue();
	expect(flowview_php_supported(80099))->toBeFalse();
});

it('keeps the Cacti floor unchanged', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['compat'])->toBe('1.2.29');
});

it('refuses to install on an unsupported PHP before touching anything', function () {
	expect(plugin_flowview_install(80030))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('8.0.30');
});

it('refuses to be enabled on an unsupported PHP and logs why', function () {
	expect(plugin_flowview_check_config(70433))->toBeFalse();
	expect($GLOBALS['__test_cacti_log'][0])->toContain('7.4.33');
	expect($GLOBALS['__test_messages'])->toBeEmpty();
});

it('refuses to upgrade on an unsupported PHP before touching anything', function () {
	expect(plugin_flowview_upgrade(80030))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('does not refuse a supported PHP', function () {
	expect(plugin_flowview_upgrade(80100))->toBeFalse();
	expect($GLOBALS['__test_cacti_log'])->toBeEmpty();
});

it('loads setup.php on PHP 7.4 and 8.0 without the includes that need PHP 8.1', function () {
	$source = file_get_contents(dirname(__DIR__, 2) . '/setup.php');

	// The includes use syntax older interpreters cannot parse, so the guard
	// must wrap the only top level require.
	expect($source)->toMatch('/if \(flowview_php_supported\(\)\) \{\s+require_once\(__DIR__ \. \'\/includes\/nbar_common\.php\'\);\s+\}/');
	expect(preg_match_all('/^require_once/m', $source))->toBe(0);
});
