<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

describe('output escaping in flowview', function () {
	it('does not interpolate raw variables into HTML attributes', function () {
		$uiFiles = array(
		'flowview_devices.php',
		);

		foreach ($uiFiles as $relativeFile) {
			$path = realpath(__DIR__ . '/../../' . $relativeFile);
			if ($path === false) continue;
			$contents = file_get_contents($path);
			if ($contents === false) continue;

			$lines = explode("\n", $contents);
			$dangerous = 0;

			foreach ($lines as $line) {
				$trimmed = ltrim($line);
				if (strpos($trimmed, '//') === 0 || strpos($trimmed, '*') === 0) continue;

				// value="$row[...] without html_escape wrapping
				if (preg_match('/value\s*=\s*["\'"]\s*<\?php\s+echo\s+\$/', $line)) {
					$dangerous++;
				}
				// title="<?php print $something without escaping
				if (preg_match('/(?:title|alt|placeholder)\s*=.*print\s+\$(?!_|config)/', $line)) {
					if (strpos($line, 'html_escape') === false && strpos($line, '__esc') === false && strpos($line, 'htmlspecialchars') === false) {
						$dangerous++;
					}
				}
			}

			expect($dangerous)->toBe(0,
				"File {$relativeFile} has unescaped variables in HTML attributes"
			);
		}
	});

	it('uses html_escape or __esc for user-controlled output', function () {
		$uiFiles = array(
		'flowview_devices.php',
		);

		$totalEscapeCalls = 0;

		foreach ($uiFiles as $relativeFile) {
			$path = realpath(__DIR__ . '/../../' . $relativeFile);
			if ($path === false) continue;
			$contents = file_get_contents($path);
			if ($contents === false) continue;

			$totalEscapeCalls += preg_match_all('/html_escape|__esc\(|htmlspecialchars/', $contents);
		}

		// At least some escaping should be present in UI files
		expect($totalEscapeCalls)->toBeGreaterThan(0,
			'UI files should contain at least one html_escape/__esc call'
		);
	});

	it('gives every script tag the CSP nonce, so the core nonce policy does not block it', function () {
		$root    = realpath(__DIR__ . '/../..');
		$missing = array();

		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
			$relative = substr($file->getPathname(), strlen($root) + 1);

			if ($file->getExtension() !== 'php' || preg_match('#^(tests|Net|vendor)/#', $relative)) {
				continue;
			}

			foreach (explode("\n", (string) file_get_contents($file->getPathname())) as $number => $line) {
				if (preg_match('/<script\b/', $line) && !str_contains($line, 'plugin_flowview_csp_nonce') && !preg_match('/^\s*(\*|\/\/)/', $line)) {
					$missing[] = $relative . ':' . ($number + 1);
				}
			}
		}

		expect($missing)->toBe(array());
	});

	it('changes a stream application profile only from a POST, which Cacti checks for its CSRF token', function () {
		$source = (string) file_get_contents(__DIR__ . '/../../flowview_devices.php');

		preg_match('/function save_stream_app_profile\(\): void \{(.*?)\n\}/s', $source, $body);

		expect($body[1] ?? '')->toMatch("/REQUEST_METHOD'\] \?\? ''\) !== 'POST'.*?UPDATE plugin_flowview_device_streams/s");
		expect($body[1] ?? '')->toContain('!is_string($ex_addr) || !is_string($profile)');
	});
});
