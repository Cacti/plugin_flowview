<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
});

beforeEach(function () {
	// Other suites may already have require_once'd arrays.php inside a function, so read its lists afresh.
	[$GLOBALS['required_fields_v4'], $GLOBALS['required_fields_v6']] = (function () {
		global $config;

		include dirname(__DIR__, 2) . '/includes/arrays.php';

		return [$required_fields_v4, $required_fields_v6];
	})();
});

it('accepts an unsampled IPv6 template without optional exporter metadata', function () {
	$fields = array_map(static fn($key) => ['key' => $key], [1, 2, 4, 7, 11, 27, 28, 95]);
	expect(flowview_template_supported($fields, 256))->toBeTrue();
});

it('still requires each IPv6 flow identity and counter field', function ($missing) {
	$keys = array_values(array_diff([1, 2, 4, 7, 11, 27, 28], [$missing]));
	$fields = array_map(static fn($key) => ['key' => $key], $keys);
	expect(flowview_template_supported($fields, 256))->toBeFalse();
})->with([1, 2, 4, 7, 11, 27, 28]);

it('does not count an enterprise field as its IANA counterpart', function () {
	$fields = array_map(static fn($key) => ['key' => $key], [1, 2, 4, 7, 11, '9:27', 28]);
	expect(flowview_template_supported($fields, 256))->toBeFalse();
});

it('continues accepting IPv4 flow templates with the equivalent minimum fields', function () {
	$fields = array_map(static fn($key) => ['key' => $key], [1, 2, 4, 7, 8, 11, 12]);
	expect(flowview_template_supported($fields, 256))->toBeTrue();
});

// #326
it('refuses every incomplete IPv4 template, not only the first one logged', function () {
	$fields = array_map(static fn($key) => ['key' => $key], [1, 2, 8, 12]);

	expect(flowview_template_supported($fields, 256))->toBeFalse()
		->and(flowview_template_supported($fields, 257))->toBeFalse();
});