<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The cli/load_irrdb.php command: its options, the registries it accepts and
 * what it asks the import for.  The real command runs beside stand-ins for
 * Cacti and for the import, which prints what it was asked.
 */

beforeEach(function () {
	$this->root  = sys_get_temp_dir() . '/flowview-irrdb-' . bin2hex(random_bytes(4));
	$this->files = [
		'include/cli_check.php' => "<?php const COPYRIGHT_YEARS = '2026';
			function cacti_sizeof(\$value) { return is_countable(\$value) ? count(\$value) : 0; }
			function read_config_option(\$name, \$force = false) { return (json_decode((string) getenv('FV_SETTINGS'), true) ?: [])[\$name] ?? ''; }",
		'plugins/flowview/setup.php' => "<?php function flowview_connect() {}
			function plugin_flowview_version() { return ['version' => '9.9']; }",
		'plugins/flowview/includes/database.php'  => '<?php',
		'plugins/flowview/includes/functions.php' => "<?php function flowview_irr_databases() { return ['altdb' => [], 'canarie' => [], 'ripe' => []]; }
			function flowview_check_databases(\$only = false, bool \$force = false, string \$mirror = ''): bool {
				global \$debug;
				print 'CHECK ' . json_encode([\$only, \$force, \$mirror, (bool) \$debug]) . PHP_EOL;
				return !getenv('FV_FAIL');
			}",
		'plugins/flowview/cli/load_irrdb.php' => file_get_contents(dirname(__DIR__, 2) . '/cli/load_irrdb.php'),
	];

	foreach ($this->files as $name => $source) {
		if (!is_dir(dirname($this->root . '/' . $name))) {
			mkdir(dirname($this->root . '/' . $name), 0700, true);
		}

		file_put_contents($this->root . '/' . $name, $source);
	}

	// the settings, with the daily download on unless a test says otherwise
	$this->run = function (array $arguments, array $settings = ['flowview_download_irr' => 'on'], bool $fail = false): array {
		$env = getenv() + ['FV_SETTINGS' => json_encode($settings)];

		if ($fail) {
			$env['FV_FAIL'] = '1';
		}

		$process = proc_open([PHP_BINARY, $this->root . '/plugins/flowview/cli/load_irrdb.php', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
		$output  = stream_get_contents($pipes[1]);

		stream_get_contents($pipes[2]);

		return [proc_close($process), $output];
	};
});

afterEach(function () {
	foreach (array_keys($this->files) as $name) {
		unlink($this->root . '/' . $name);
	}

	foreach (['plugins/flowview/cli', 'plugins/flowview/includes', 'plugins/flowview', 'plugins', 'include', ''] as $directory) {
		rmdir($this->root . '/' . $directory);
	}
});

it('prints its usage, with the registries, and its version', function () {
	[$status, $output] = ($this->run)(['--help']);

	expect($status)->toBe(0)
		->and($output)->toContain('usage: load_irrdb.php [--force] [--source=NAME[,NAME...]] [--mirror=URL] [--debug]', '    altdb, canarie, ripe')
		->and(($this->run)(['-v']))->toBe([0, 'Cacti FlowView Internet Routing Registry Loader, Version 9.9, 2026' . PHP_EOL]);
});

it('stops on a mistake before it imports anything', function (array $arguments, string $error) {
	[$status, $output] = ($this->run)($arguments);

	expect($status)->toBe(1)
		->and($output)->toContain($error)
		->and($output)->not->toContain('CHECK');
})->with([
	'an unknown option'               => [['--bogus'], 'ERROR: Invalid Parameter --bogus'],
	'a source without a name'         => [['--source='], 'ERROR: The --source option needs the name of a registry'],
	'a later source without a name'   => [['--source=canarie', '--source=,'], 'ERROR: The --source option needs the name of a registry'],
	'a mirror without a URL'          => [['--mirror= '], 'ERROR: The --mirror option needs a URL'],
	'an unknown registry'             => [['--source=bogus,altdb'], "ERROR: Unknown IRR Source: bogus\nValid Sources are: altdb, canarie, ripe"],
]);

it('lists the serial each registry was last loaded at, without importing', function () {
	[$status, $output] = ($this->run)(['--list', '--source=ripe,altdb'], ['flowview_altdb_serial' => '42']);

	expect($status)->toBe(0)
		->and($output)->toBe("Source     Serial\nripe       Never Loaded\naltdb      42\n");
});

it('loads the registries whose serial changed, and says when the daily download is off', function () {
	[$status, $output] = ($this->run)([], ['flowview_ripe_serial' => '7']);

	expect($status)->toBe(0)
		->and($output)->toContain(
			'NOTE: The daily download of the Internet Registry is disabled',
			"NOTE: Loading the IRR Sources whose Serial changed since they were last loaded\nCHECK [false,false,\"\",false]",
			'ripe       7                    7',
			'NOTE: The IRR import finished.'
		);
});

it('reloads every registry when forced, from a mirror and with debug output', function () {
	[$status, $output] = ($this->run)(['-f', '--mirror=file:///var/tmp/irr', '-d']);

	expect($status)->toBe(0)
		->and($output)->toContain("NOTE: Reloading every IRR Source\nCHECK [false,true,\"file:\\/\\/\\/var\\/tmp\\/irr\",true]")
		->and($output)->not->toContain('disabled');
});

it('reloads each named registry once', function () {
	[$status, $output] = ($this->run)(['--source=Canarie,altdb', '--source=canarie']);

	expect($status)->toBe(0)
		->and(substr_count($output, 'CHECK'))->toBe(2)
		->and($output)->toContain("NOTE: Reloading IRR Source canarie\nCHECK [\"canarie\",false,\"\",false]", "NOTE: Reloading IRR Source altdb\nCHECK [\"altdb\",false,\"\",false]");
});

it('ends with an error when the import did not run', function () {
	[$status, $output] = ($this->run)(['--source=altdb'], ['flowview_download_irr' => 'on'], true);

	expect($status)->toBe(1)
		->and($output)->toContain('ERROR: The IRR import did not run, see the messages above');
});
