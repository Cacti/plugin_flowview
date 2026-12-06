<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/arrays.php');
	// Load the actual acceptance function without starting the collector CLI.
	if (!function_exists('flowview_template_supported')) {
		$source = file_get_contents(dirname(__DIR__, 2) . '/flow_collector.php');
		$start = strpos($source, 'function flowview_template_supported(');
		$end = strpos($source, "\n/**", $start);
		eval(substr($source, $start, $end - $start));
	}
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
