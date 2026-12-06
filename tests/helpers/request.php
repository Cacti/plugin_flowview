<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/** Execute an isolated request and merge endpoint coverage into the parent run. */
function flowview_test_request(string $fixture, string $scenario, string $directory): array {
	$command   = [PHP_BINARY, '-d', 'xdebug.mode=coverage'];
	$extension = getenv('FLOWVIEW_TEST_COVERAGE_EXTENSION');

	if ($extension !== false && $extension !== '') {
		array_push($command, '-d', 'extension=' . $extension, '-d', 'pcov.directory=' . dirname(__DIR__, 2));
	}
	$zendExtension = getenv('FLOWVIEW_TEST_COVERAGE_ZEND_EXTENSION');

	if ($zendExtension !== false && $zendExtension !== '') {
		array_push($command, '-d', 'zend_extension=' . $zendExtension);
	}
	array_push($command, $fixture, $scenario, $directory);
	// stderr goes to a file, so a fixture that writes a lot to it can never block while stdout is read
	$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $directory . '/stderr.txt', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	expect(proc_close($process))->toBe(0);
	expect(file_get_contents($directory . '/stderr.txt'))->toBe('');
	$result   = json_decode(file_get_contents($directory . '/result.json'), true, 512, JSON_THROW_ON_ERROR);
	$coverage = \PHPUnit\Runner\CodeCoverage::instance();

	if ($result['coverage'] && $coverage->isActive()) {
		$coverage->codeCoverage()->append(\SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::fromXdebugWithoutPathCoverage($result['coverage']));
	}

	return [$stdout, $result];
}
