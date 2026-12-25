<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The import of the registry files keeps the old records and the serial until
 * every file has been read and stored in full.
 */

require_once(dirname(__DIR__) . '/helpers/request.php');

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/database.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
});

beforeEach(function () {
	plugin_test_reset();

	$this->dir    = sys_get_temp_dir() . '/fv-test-' . bin2hex(random_bytes(8));
	$this->server = null;
	mkdir($this->dir, 0700);

	$GLOBALS['__test_config']['flowview_altdb_serial'] = '42';
});

afterEach(function () {
	if ($this->server !== null) {
		proc_terminate($this->server);
		proc_close($this->server);
	}

	foreach (glob($this->dir . '/*') ?: [] as $file) {
		unlink($file);
	}

	rmdir($this->dir);
});

/**
 * Registry records, large enough to be compressed into several reads.
 */
function irr_test_records(int $count = 1): string {
	$text = '';

	for ($i = 0; $i < $count; $i++) {
		$text .= 'route: 10.' . intdiv($i, 256) . '.' . $i % 256 . ".0/24\norigin: AS" . (64500 + $i) . "\ndescr: " . hash('sha256', (string) $i) . "\nsource: ALTDB\n\n";
	}

	return $text;
}

/**
 * Starts a web server in $dir that answers each request for a path with the
 * next of its answers, and repeats the last. It keeps the requests it got.
 *
 * @param array $answers By path, a list of status and body.
 *
 * @return array The process and the address.
 */
function irr_test_server(string $dir, array $answers): array {
	file_put_contents($dir . '/answers', serialize($answers));
	file_put_contents($dir . '/requests', '');
	file_put_contents($dir . '/router.php', <<<'PHP'
		<?php
		$path    = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
		$answers = unserialize(file_get_contents(__DIR__ . '/answers'))[$path] ?? [[404, '']];
		$seen    = substr_count(file_get_contents(__DIR__ . '/requests'), "$path ");
		[$status, $body] = $answers[min($seen, count($answers) - 1)];
		file_put_contents(__DIR__ . '/requests', $path . ' ' . ($_SERVER['HTTP_PROXY_AUTHORIZATION'] ?? '') . "\n", FILE_APPEND);
		http_response_code($status);
		header('Content-Length: ' . strlen($body));
		print $body;
		PHP);

	$socket  = stream_socket_server('tcp://127.0.0.1:0');
	$address = stream_socket_get_name($socket, false);
	fclose($socket);

	$process = proc_open([PHP_BINARY, '-S', $address, $dir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
	$until   = microtime(true) + 5;

	// refused until the server listens
	set_error_handler(fn () => true);

	while (microtime(true) < $until && !stream_socket_client('tcp://' . $address)) {
		usleep(20000);
	}

	restore_error_handler();

	return [$process, 'http://127.0.0.1:' . substr(strrchr($address, ':'), 1)];
}

function irr_test_kept(): void {
	expect($GLOBALS['__test_config']['flowview_altdb_serial'])->toBe('42')
		->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_irr_'))->toBe([]);
}

/**
 * Fail every write to the table the imports are kept in for the Dashboard, and no other.
 */
function irr_test_fail_imports_writes(): void {
	for ($i = 0; $i < 60; $i++) {
		plugin_test_queue_db_result('db_execute_prepared', fn () => !str_contains(end($GLOBALS['__test_db_calls'])['sql'], 'plugin_flowview_irr_imports'));
	}
}

describe('a registry file', function () {
	it('is imported when it is complete, in one part or several', function (string $data) {
		file_put_contents($this->dir . '/altdb.db.gz', $data);

		expect(flowview_irr_file_complete($this->dir . '/altdb.db.gz'))->toBeTrue();
	})->with([
		'one part'           => [fn () => gzencode(irr_test_records())],
		'several reads'      => [fn () => gzencode(irr_test_records(2000))],
		'several parts'      => [fn () => gzencode(irr_test_records(700)) . gzencode(irr_test_records(700)) . gzencode(irr_test_records())],
		'padded with zeros'  => [fn () => gzencode(irr_test_records()) . str_repeat("\0", 20000)],
		'an exact read long' => [fn () => str_pad(gzencode(irr_test_records()), 16384, "\0") . gzencode(irr_test_records())],
	]);

	it('is refused when it is damaged', function (string $data) {
		file_put_contents($this->dir . '/altdb.db.gz', $data);

		expect(flowview_irr_file_complete($this->dir . '/altdb.db.gz'))->toBeFalse();
	})->with([
		'empty'                 => [''],
		'plain text'            => ['route: 192.0.2.0/24'],
		'cut off'               => [fn () => substr(gzencode(irr_test_records(2000)), 0, 30000)],
		'without its checksum'  => [fn () => substr(gzencode(irr_test_records()), 0, -8)],
		'with a wrong checksum' => [fn () => substr(gzencode(irr_test_records()), 0, -8) . str_repeat("\1", 8)],
		'changed inside'        => [fn () => substr_replace(gzencode(irr_test_records(2000)), str_repeat("\xff", 64), 30000, 64)],
		'a second part cut off' => [fn () => gzencode(irr_test_records()) . substr(gzencode(irr_test_records(700)), 0, 5000)],
		'text after it'         => [fn () => gzencode(irr_test_records()) . 'not compressed'],
	]);

	it('is refused when it is missing', function () {
		expect(flowview_irr_file_complete($this->dir . '/missing.gz'))->toBeFalse();
	});

	it('is refused when it can not be read', function () {
		// opens, but the first page of a process is never mapped
		expect(flowview_irr_file_complete('/proc/self/mem'))->toBeFalse();
	})->skip(!is_readable('/proc/self/mem'), 'Needs the proc file system of Linux.');

	it('leaves the records and the serial alone when it is cut off although the server said 200', function () {
		$file = substr(gzencode(irr_test_records(2000)), 0, 30000);

		[$this->server, $url] = irr_test_server($this->dir, ['ALTDB.CURRENTSERIAL' => [[200, "43\n"]], 'altdb.db.gz' => [[200, $file]]]);

		expect(flowview_check_databases('altdb', false, $url))->toBeTrue();
		irr_test_kept();
		expect(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_irr_route'))->toBe([]);
	});

	it('ends the import, without success, when it can no longer be read', function () {
		$file = $this->dir . '/altdb.db.gz';

		file_put_contents($file, gzencode(irr_test_records(2000)));

		// damaged in place after the check, as the import prepares the tables
		plugin_test_queue_db_result('db_fetch_assoc', function () use ($file) {
			$handle = fopen($file, 'r+');
			fseek($handle, 30000);
			fwrite($handle, str_repeat("\xff", 64));
			fclose($handle);

			return [];
		});

		$imported = 0;

		expect(flowview_update_database('altdb', $file, $imported))->toBeFalse()
			->and($imported)->toBeGreaterThan(0)->toBeLessThan(2000);
	});
});

it('skips a registry whose serial did not change unless forced, and tells why with debug output', function () {
	file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "42\n");
	file_put_contents($this->dir . '/altdb.db.gz', gzencode(irr_test_records()));

	$GLOBALS['debug'] = true;

	try {
		ob_start();
		$unforced = flowview_check_databases(false, false, 'file://' . $this->dir);
		$skipped  = ob_get_clean();
		$updates  = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_irr_');

		ob_start();
		$forced = flowview_check_databases(false, true, 'file://' . $this->dir);
		$loaded = ob_get_clean();
	} finally {
		$GLOBALS['debug'] = false;
	}

	expect($unforced)->toBeTrue()
		->and($skipped)->toContain('DEBUG: Skipping IRR Source:altdb, its Serial 42 did not change')
		->and($updates)->toBe([])
		->and($forced)->toBeTrue()
		->and($loaded)->toContain('DEBUG: Downloading file://' . $this->dir . '/altdb.db.gz')
		->and($loaded)->toContain('DEBUG: File:altdb.db.gz Category:route Records:1 New:1 Updated:0')
		->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_irr_route'))->toHaveCount(1);
});

it('counts the lines of a large file with debug output, and prints nothing for each batch it stores', function () {
	$file = $this->dir . '/altdb.db.gz';
	file_put_contents($file, gzencode("route: 10.0.0.0/24\n" . str_repeat("+\n", 1000000) . "origin: AS64500\nsource: ALTDB\n\n"));

	$GLOBALS['debug'] = true;

	try {
		ob_start();
		$stored = flowview_update_database('altdb', $file);
		$output = ob_get_clean();
	} finally {
		$GLOBALS['debug'] = false;
	}

	expect($stored)->toBeTrue()
		->and($output)->toBe("DEBUG: Processed 1M lines\nDEBUG: File:altdb.db.gz Category:route Records:1 New:1 Updated:0\n");
});

it('counts the records of each table that are new, updated and removed, for each file and registry', function () {
	file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "43\n");
	file_put_contents($this->dir . '/altdb.db.gz', gzencode(irr_test_records(3)));

	// the 3 routes upserted in one batch, 1 of them new; then 4 old as-blocks deleted
	plugin_test_queue_db_result('db_affected_rows', 5);
	plugin_test_queue_db_result('db_affected_rows', 4);

	$GLOBALS['debug'] = true;

	try {
		ob_start();
		$imported = flowview_check_databases('altdb', false, 'file://' . $this->dir);
		$output   = ob_get_clean();
	} finally {
		$GLOBALS['debug'] = false;
	}

	expect($imported)->toBeTrue()
		->and($output)->toContain('DEBUG: File:altdb.db.gz Category:route Records:3 New:1 Updated:2')
		->and($GLOBALS['__test_cacti_log'])->toContain('STATS IRR UPDATE: Source:altdb Category:as_block Records:0 New:0 Updated:0 Removed:4')
		->and($GLOBALS['__test_cacti_log'])->toContain('STATS IRR UPDATE: Source:altdb Category:route Records:3 New:1 Updated:2 Removed:0')
		->and(preg_grep('/^STATS IRR UPDATE: Time:[0-9.]+ File:altdb\.db\.gz Source:altdb Records:3 New:1 Updated:2$/', $GLOBALS['__test_cacti_log']))->toHaveCount(1)
		->and(preg_grep('/^STATS IRR UPDATE: Time:[0-9.]+ Source:altdb Records:3 New:1 Updated:2 Removed:4$/', $GLOBALS['__test_cacti_log']))->toHaveCount(1);
});

it('keeps the old records and the serial when an earlier part could not be stored', function () {
	file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "43\n");
	file_put_contents($this->dir . '/altdb.db.gz', gzencode(irr_test_records(10100)));

	// the old records of each of the tables are marked first, then the first rows are refused
	$tables = 18;

	for ($i = 0; $i < $tables; $i++) {
		plugin_test_queue_db_result('db_execute_prepared', true);
	}

	plugin_test_queue_db_result('db_execute_prepared', false);

	expect(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeTrue();

	$calls = plugin_test_db_calls('db_execute_prepared', '');

	expect($calls[$tables - 1]['sql'])->toStartWith('UPDATE plugin_flowview_irr_')
		->and($calls[$tables]['sql'])->toStartWith('INSERT INTO plugin_flowview_irr_route')
		->and(count($calls))->toBeGreaterThan($tables + 100);

	irr_test_kept();
});

it('keeps the old records and the serial when the last part could not be stored', function () {
	file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "43\n");
	file_put_contents($this->dir . '/altdb.db.gz', gzencode(irr_test_records()));

	for ($i = 0; $i < 18; $i++) {
		plugin_test_queue_db_result('db_execute_prepared', true);
	}

	plugin_test_queue_db_result('db_execute_prepared', false);

	expect(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeTrue()
		->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_irr_route'))->toHaveCount(1);

	irr_test_kept();
});

it('does nothing, and can be started again, when the download directory can not be created', function () {
	$before = getenv('TMPDIR');

	putenv('TMPDIR=' . $this->dir . '/missing');

	try {
		[$stdout, $result] = flowview_test_request(dirname(__DIR__) . '/fixtures/irr-import-request.php', 'no-directory', $this->dir);
	} finally {
		putenv($before === false ? 'TMPDIR' : 'TMPDIR=' . $before);
	}

	expect($result['imported'])->toBeFalse()
		->and($result['log'][0])->toContain('Unable to create the IRR download directory')
		->and($result['locks'])->toBe([])
		->and(json_encode($result['calls']))->not->toContain('plugin_flowview_irr_');
});

describe('two imports', function () {
	beforeEach(function () {
		file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "43\n");
		file_put_contents($this->dir . '/altdb.db.gz', gzencode(irr_test_records()));
	});

	it('do not run together', function () {
		plugin_test_hold_lock('flowview_irr_import');

		expect(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeFalse()
			->and(plugin_test_db_calls('db_execute_prepared', 'plugin_flowview_irr_'))->toBe([]);

		irr_test_kept();
	});

	it('can follow each other', function () {
		expect(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeTrue()
			->and(plugin_test_held_locks())->toBe([])
			->and(flowview_check_databases('altdb', true, 'file://' . $this->dir))->toBeTrue()
			->and($GLOBALS['__test_config']['flowview_altdb_serial'])->toBe('43');
	});
});

describe('a request that fails', function () {
	it('is made a second time', function (array $answers) {
		$answers += ['ALTDB.CURRENTSERIAL' => [[200, "43\n"]], 'altdb.db.gz' => [[200, gzencode(irr_test_records())]]];

		[$this->server, $url] = irr_test_server($this->dir, $answers);

		expect(flowview_check_databases('altdb', false, $url))->toBeTrue()
			->and($GLOBALS['__test_config']['flowview_altdb_serial'])->toBe('43');
	})->with([
		'the serial' => [['ALTDB.CURRENTSERIAL' => [[503, 'busy'], [200, "43\n"]]]],
		'the file'   => [fn () => ['altdb.db.gz' => [[503, 'a longer answer than the file that follows' . str_repeat('.', 5000)], [200, gzencode(irr_test_records())]]]],
	]);

	it('is not made a third time', function (array $answers, int $serials, int $files) {
		[$this->server, $url] = irr_test_server($this->dir, $answers);

		expect(flowview_check_databases('altdb', false, $url))->toBeTrue();
		irr_test_kept();

		$requests = (string) file_get_contents($this->dir . '/requests');

		expect(substr_count($requests, 'CURRENTSERIAL'))->toBe($serials)
			->and(substr_count($requests, 'altdb.db.gz'))->toBe($files);
	})->with([
		'the serial' => [['ALTDB.CURRENTSERIAL' => [[503, 'busy'], [503, 'busy'], [200, '43']]], 2, 0],
		'the file'   => [['ALTDB.CURRENTSERIAL' => [[200, '43']], 'altdb.db.gz' => [[503, 'busy'], [503, 'busy'], [200, '']]], 1, 2],
	]);
});

describe('the download folders of earlier runs', function () {
	beforeEach(function () {
		$this->old    = sys_get_temp_dir() . '/flowview-irr-' . bin2hex(random_bytes(8));
		$this->target = sys_get_temp_dir() . '/fv-target-' . bin2hex(random_bytes(8));
	});

	afterEach(function () {
		if (is_link($this->old)) {
			unlink($this->old);
		} elseif (is_dir($this->old)) {
			array_map('unlink', glob($this->old . '/*') ?: []);
			rmdir($this->old);
		}

		if (is_dir($this->target)) {
			array_map('unlink', glob($this->target . '/*') ?: []);
			rmdir($this->target);
		}
	});

	it('are removed after a day, with the files in them but not what a link points to', function () {
		mkdir($this->old, 0700);
		mkdir($this->target, 0700);
		file_put_contents($this->target . '/keep', 'keep');
		file_put_contents($this->old . '/altdb.db.gz', 'left');
		symlink($this->target, $this->old . '/link');
		symlink($this->target . '/keep', $this->old . '/filelink');
		touch($this->old, time() - 90000);

		flowview_irr_remove_old_directories();

		expect(file_exists($this->old))->toBeFalse()
			->and(file_get_contents($this->target . '/keep'))->toBe('keep');
	});

	it('are kept within a day', function () {
		mkdir($this->old, 0700);
		touch($this->old, time() - 80000);

		flowview_irr_remove_old_directories();

		expect(is_dir($this->old))->toBeTrue();
	});

	it('are kept when they are a link', function () {
		mkdir($this->target, 0700);
		file_put_contents($this->target . '/keep', 'keep');
		touch($this->target, time() - 90000);
		symlink($this->target, $this->old);

		flowview_irr_remove_old_directories();

		expect(is_link($this->old))->toBeTrue()
			->and(file_get_contents($this->target . '/keep'))->toBe('keep');
	});

	it('are kept when they belong to another account', function () {
		if (posix_geteuid() !== 0) {
			$this->markTestSkipped('Only root can give a folder to another account.');
		}

		mkdir($this->old, 0700);
		chown($this->old, 65534);
		touch($this->old, time() - 90000);

		flowview_irr_remove_old_directories();

		expect(is_dir($this->old))->toBeTrue();
	});

	it('are removed when an import starts', function () {
		mkdir($this->old, 0700);
		touch($this->old, time() - 90000);

		flowview_check_databases('altdb', true, 'file://' . $this->dir);

		expect(file_exists($this->old))->toBeFalse();
	});
});

it('sends the proxy login unchanged', function (string $user, string $password) {
	[$this->server, $url] = irr_test_server($this->dir, []);

	$GLOBALS['__test_config']['settings_proxy_server']   = $url;
	$GLOBALS['__test_config']['settings_proxy_user']     = $user;
	$GLOBALS['__test_config']['settings_proxy_password'] = $password;

	flowview_check_databases('altdb', true, 'http://registry.example');
	flowview_get_owner_from_arin('192.0.2.1', 'http://registry.example/rest/');

	$requests = array_filter(explode("\n", (string) file_get_contents($this->dir . '/requests')));
	$login    = 'Basic ' . base64_encode("$user:$password");

	expect(array_values(array_unique($requests)))->toBe(["ALTDB.CURRENTSERIAL $login", "192.0.2.1 $login"]);
})->with([
	'plain'   => ['user', 'secret'],
	'percent' => ['us%41er', 'p%2Fw%'],
	'others'  => ['us@er/x', 'p:w+ #?&'],
]);

it('ships a chain for each registry that has one, from a self-signed root to an intermediate that root signed', function () {
	$chains = array_filter(array_column(flowview_irr_databases(), 'ca'));

	expect($chains)->not->toBe([]);

	foreach (array_unique($chains) as $chain) {
		preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', (string) file_get_contents(dirname(__DIR__, 2) . '/includes/certs/' . $chain), $pems);

		expect($pems[0])->toHaveCount(2);

		[$intermediate, $root] = $pems[0];

		expect(openssl_x509_verify($root, $root))->toBe(1)
			->and(openssl_x509_verify($intermediate, $root))->toBe(1)
			->and(openssl_x509_parse($intermediate)['validTo_time_t'])->toBeGreaterThan(time());
	}
});

it('gives only a registry with its own chain a handle of its own, and not when a mirror is used', function () {
	$ch = curl_init();

	expect(flowview_irr_source_handle($ch, ['ftp' => 'https://registry.example/'], ''))->toBe($ch)
		->and(flowview_irr_source_handle($ch, ['ftp' => 'https://registry.example/', 'ca' => 'level3-ca.pem'], 'https://mirror.example'))->toBe($ch)
		->and(flowview_irr_source_handle($ch, ['ftp' => 'https://registry.example/', 'ca' => 'level3-ca.pem'], ''))->not->toBe($ch);
});

it('joins a location that ends with a slash to the file names with a single slash', function () {
	file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "42\n");

	$GLOBALS['debug'] = true;

	try {
		ob_start();
		flowview_check_databases('altdb', false, 'file://' . $this->dir . '/');
		$output = ob_get_clean();
	} finally {
		$GLOBALS['debug'] = false;
	}

	expect($output)->toContain('DEBUG: Checking the Serial of IRR Source:altdb at file://' . $this->dir . "/ALTDB.CURRENTSERIAL\n")
		->and($output)->toContain('DEBUG: Downloading file://' . $this->dir . "/altdb.db.gz\n");
});

it('measures a value against its column in characters, or in bytes for text', function () {
	$varchar = flowview_irr_column_limit('varchar(4)');
	$text    = ['size' => 4, 'unit' => 'bytes', 'type' => 'text'];

	expect(flowview_irr_oversize('abcd', $varchar))->toBe(0)
		->and(flowview_irr_oversize('ÄÄÄÄ', $varchar))->toBe(0)
		->and(flowview_irr_oversize('abcde', $varchar))->toBe(5)
		->and(flowview_irr_oversize('ÄÄÄ', $text))->toBe(6);
});

it('warns once for each attribute without a column and each column too small for its values', function () {
	$route = array_map(fn ($field, $type) => ['Field' => $field, 'Type' => $type, 'Null' => 'NO', 'Default' => '', 'Extra' => ''],
		['route', 'source', 'descr', 'origin', 'present'], ['varchar(40)', 'varchar(20)', 'varchar(10)', 'varchar(20)', 'tinyint(3) unsigned']);

	// the database works out a generated column, so it is left out of the insert
	$route[] = ['Field' => 'family', 'Type' => 'tinyint(3) unsigned', 'Null' => 'YES', 'Default' => null, 'Extra' => 'STORED GENERATED'];

	// the sections from as-block to role have no table here; route and route6 share one
	for ($i = 0; $i < 16; $i++) {
		plugin_test_queue_db_result('db_fetch_assoc', []);
	}

	plugin_test_queue_db_result('db_fetch_assoc', $route);
	plugin_test_queue_db_result('db_fetch_assoc', $route);

	$file = $this->dir . '/altdb.db.gz';
	file_put_contents($file, gzencode(
		"route: 10.0.0.0/24\ndescr: short\n                more\norigin: AS1\nreg-nr: 123\n                continued\nsource: ALTDB\n\n" .
		"route: 10.0.1.0/24\ndescr: ÄÄÄÄÄÄÄÄÄÄ\norigin: AS2\nsource: ALTDB\n\n" .
		"route: 10.0.2.0/24\ndescr: eleven char\nreg-nr: 456\norigin: AS3\nsource: ALTDB\n\n" .
		"route: 10.0.3.0/24\ndescr:\n                twelve chars\norigin: AS4\nsource: ALTDB\n\n"));

	$logged = count($GLOBALS['__test_cacti_log'] ?? []);

	expect(flowview_update_database('altdb', $file))->toBeTrue()
		->and(array_values(preg_grep('/WARNING/', array_slice($GLOBALS['__test_cacti_log'], $logged))))->toBe([
			'IRR UPDATE: WARNING: Source:altdb File:altdb.db.gz Table:plugin_flowview_irr_route has no column for the attribute reg-nr, so its 2 values were not stored',
			'IRR UPDATE: WARNING: Source:altdb File:altdb.db.gz Table:plugin_flowview_irr_route Column:descr is varchar(10), but 2 values were longer, up to 12 characters, so the database cut them to fit, or refused them in strict mode',
		])
		// a continuation line adds to its attribute, or fills it when it was empty
		->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_irr_route')[0]['params'])->toContain('short' . PHP_EOL . 'more', 'twelve chars')
		->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_irr_route')[0]['sql'])->toStartWith('INSERT INTO plugin_flowview_irr_route (`route`, `source`, `descr`, `origin`, `present`) VALUES');
});

it('imports what fits when the columns of the registry tables could not be brought up to date', function () {
	plugin_test_queue_db_result('db_fetch_assoc', array_map(fn ($field) => ['Field' => $field, 'Type' => 'varchar(1)', 'Null' => 'NO', 'Default' => '', 'Extra' => ''], ['route']));
	plugin_test_queue_db_result('db_execute', false);

	flowview_check_databases('altdb', false, 'file://' . $this->dir);

	expect($GLOBALS['__test_cacti_log'])->toContain('IRR UPDATE: WARNING: Unable to add or widen the columns of the registry tables, so some values will not be stored in full');
});

describe('a retired registry', function () {
	beforeEach(function () {
		$GLOBALS['__test_config']['flowview_wcgdb_serial'] = '28000';
	});

	it('has its records removed from every table, and then its serial', function () {
		plugin_test_queue_db_result('db_affected_rows', 5);
		plugin_test_queue_db_result('db_affected_rows', 7);

		expect(flowview_irr_prune_retired())->toBeTrue()
			->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_irr_'), 'params'))->toBe(array_fill(0, 18, ['WCGDB']))
			->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM settings'), 'params'))->toBe([['flowview_wcgdb_serial']])
			->and($GLOBALS['__test_cacti_log'])->toContain('IRR UPDATE: NOTE: Removed the 12 records of the retired IRR Source:wcgdb')
			->and(array_keys(flowview_irr_databases()))->not->toContain('wcgdb');
	});

	it('is left alone once its serial is gone', function () {
		unset($GLOBALS['__test_config']['flowview_wcgdb_serial']);

		expect(flowview_irr_prune_retired())->toBeTrue()
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE'))->toBe([]);
	});

	it('keeps its serial when a table could not be cleared, so the next import tries again', function () {
		plugin_test_queue_db_result('db_execute_prepared', false);

		expect(flowview_irr_prune_retired())->toBeFalse()
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM settings'))->toBe([]);

		plugin_test_queue_db_result('db_execute_prepared', false);

		flowview_check_databases('altdb', false, 'file://' . $this->dir);

		expect($GLOBALS['__test_cacti_log'])->toContain('IRR UPDATE: WARNING: Unable to remove all the records of a retired registry, the next import tries again');
	});

	it('keeps its serial when its Dashboard record could not be removed, so the next run tries again', function () {
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_imports');
		irr_test_fail_imports_writes();

		expect(flowview_irr_prune_retired())->toBeFalse()
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_irr_imports'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM settings'))->toBe([])
			->and($GLOBALS['__test_cacti_log'])->not->toContain('IRR UPDATE: NOTE: Removed the 0 records of the retired IRR Source:wcgdb');
	});

	it('reports failure when its serial cannot be removed, so the next run tries again', function () {
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_imports');

		for ($i = 0; $i < 20; $i++) {
			plugin_test_queue_db_result('db_execute_prepared', fn () => !str_contains(end($GLOBALS['__test_db_calls'])['sql'], 'DELETE FROM settings'));
		}

		expect(flowview_irr_prune_retired())->toBeFalse()
			->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_irr_imports'), 'params'))->toBe([['wcgdb']])
			->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM settings'), 'params'))->toBe([['flowview_wcgdb_serial']])
			->and($GLOBALS['__test_cacti_log'])->not->toContain('IRR UPDATE: NOTE: Removed the 0 records of the retired IRR Source:wcgdb');
	});
});

it('dates a record without a last-modified date by the latest valid date of its changed lines', function () {
	expect(flowview_irr_changed_date("adminp@bellglobal.com 19951206\nhostmaster@example.net 20010102\nnot a date 20011399"))->toBe('2001-01-02 00:00:00')
		->and(flowview_irr_changed_date('no dates here'))->toBe('')
		->and(flowview_irr_changed_date("20251201@example.net 20000101\n  19990101@example.net 19980101"))->toBe('2000-01-01 00:00:00')
		->and(flowview_irr_changed_date('20251201@example.net'))->toBe('');

	$records  = ['route' => [
		1 => ['route' => '192.0.2.0/24', 'source' => 'BELL', 'changed' => "a@example.net 19951206\nb@example.net 20010102", 'last_modified' => '', 'present' => 1],
		2 => ['route' => '198.51.100.0/24', 'source' => 'RADB', 'changed' => 'a@example.net 19951206', 'last_modified' => '2026-12-18 13:51:26', 'present' => 1],
	]];
	$prefixes = ['route' => '(`route`, `source`, `changed`, `last_modified`, `present`)'];
	$sections = ['route'];

	expect(flowview_insert_irr_sections($records, $prefixes, $sections))->toBeTrue()
		->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_irr_route')[0]['params'])->toBe([
			'192.0.2.0/24', 'BELL', "a@example.net 19951206\nb@example.net 20010102", '2001-01-02 00:00:00', 1,
			'198.51.100.0/24', 'RADB', 'a@example.net 19951206', '2026-12-18 13:51:26', 1,
		]);
});

/**
 * The records of registries kept for the Dashboard, each as its columns and values.
 *
 * @return array<int, array<string, mixed>>
 */
function irr_test_imports(): array {
	return array_map(function ($call) {
		preg_match('/\(([^)]*)\)\s*VALUES/', $call['sql'], $matches);

		return array_combine(array_map(fn ($column) => trim($column, " `\n\t"), explode(',', $matches[1])), $call['params']) + ['sql' => $call['sql']];
	}, plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_irr_imports'));
}

describe('the record of each registry for the Dashboard', function () {
	it('keeps a successful import: its serial, its counts, the records of each table and what is wrong with them', function () {
		file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "43\n");
		file_put_contents($this->dir . '/altdb.db.gz', gzencode(irr_test_records(3)));

		// the 3 routes upserted in one batch, 1 of them new; then 4 old as-blocks deleted
		plugin_test_queue_db_result('db_affected_rows', 5);
		plugin_test_queue_db_result('db_affected_rows', 4);

		expect(flowview_check_databases('altdb', false, 'file://' . $this->dir))->toBeTrue();

		$record = irr_test_imports()[0];

		// the tables have no columns here, so each route's origin and descr have none, and no route has a date
		expect($record)->toMatchArray([
			'source'      => 'altdb',
			'serial'      => '43',
			'status'      => 'ok',
			'message'     => '',
			'records'     => 3,
			'new_records' => 1,
			'updated'     => 2,
			'removed'     => 4,
			'undated'     => 3,
			'too_long'    => 0,
			'unknown'     => 6,
			'tables'      => '{"route":3}',
		])->and($record['last_import'])->toBe($record['last_check'])->toBe($record['last_current'])->toBeGreaterThan(0)
			->and(plugin_test_db_calls('db_execute', 'CREATE TABLE IF NOT EXISTS `plugin_flowview_irr_imports`'))->not->toBe([]);
	});

	it('keeps the serial when the import could not be kept, so the next run imports it again', function () {
		file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "43\n");
		file_put_contents($this->dir . '/altdb.db.gz', gzencode(irr_test_records(3)));

		irr_test_fail_imports_writes();

		expect(flowview_check_databases('altdb', false, 'file://' . $this->dir))->toBeTrue()
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_irr_imports'))->toHaveCount(1)
			->and($GLOBALS['__test_config']['flowview_altdb_serial'])->toBe('42')
			->and($GLOBALS['__test_cacti_log'])->toContain('IRR UPDATE: WARNING: Unable to keep the import of IRR Source:altdb for the Dashboard, the next run imports it again');
	});

	it('keeps a registry whose serial did not change as current, and leaves its counts', function () {
		file_put_contents($this->dir . '/ALTDB.CURRENTSERIAL', "42\n");

		flowview_check_databases(false, false, 'file://' . $this->dir);

		$record = array_column(irr_test_imports(), null, 'source')['altdb'];

		expect(array_keys($record))->toBe(['source', 'tables', 'status', 'message', 'serial', 'last_check', 'last_current', 'sql'])
			->and($record)->toMatchArray(['source' => 'altdb', 'tables' => '[]', 'status' => 'unchanged', 'serial' => '42'])
			->and($record['last_current'])->toBe($record['last_check'])
			->and($record['sql'])->not->toContain('`tables` = VALUES')->not->toContain('`records` = VALUES');
	});

	it('keeps why a registry could not be checked or imported, and the counts of the records it kept', function (array $files, string $status, string $message) {
		foreach ($files as $name => $data) {
			file_put_contents($this->dir . '/' . $name, $data);
		}

		flowview_check_databases('altdb', false, 'file://' . $this->dir);

		$record = irr_test_imports()[0];

		expect($record)->toMatchArray(['source' => 'altdb', 'status' => $status])
			->and($record['message'])->toContain($message)
			->and($record)->not->toHaveKey('records')
			->and($record)->not->toHaveKey('serial')
			// the duration shown beside the last successful import stays that import's
			->and($record)->not->toHaveKey('duration');
	})->with([
		'its Serial can not be read' => [[], 'unreachable', "Couldn't read"],
		'its Serial is empty'        => [['ALTDB.CURRENTSERIAL' => "\n"], 'failed', 'The Serial is empty'],
		'its Serial is not a number' => [['ALTDB.CURRENTSERIAL' => "43a\n"], 'failed', 'The Serial is not a number'],
		'its file is missing'        => [['ALTDB.CURRENTSERIAL' => "43\n"], 'failed', 'Unable to download altdb.db.gz'],
		'its file is empty'          => [['ALTDB.CURRENTSERIAL' => "43\n", 'altdb.db.gz' => ''], 'failed', 'altdb.db.gz is empty'],
		'its file is cut off'        => [['ALTDB.CURRENTSERIAL' => "43\n", 'altdb.db.gz' => 'route: 192.0.2.0/24'], 'failed', 'Unable to import altdb.db.gz'],
		'its file has no records'    => [fn () => ['ALTDB.CURRENTSERIAL' => "43\n", 'altdb.db.gz' => gzencode("key-cert: X\n\n")], 'failed', 'No records were found'],
	]);

	it('cuts a long message to its column, and keeps nothing when its table can not be created', function () {
		flowview_irr_record('altdb', ['status' => 'failed', 'message' => str_repeat('é', 300)]);

		expect(mb_strlen(irr_test_imports()[0]['message']))->toBe(255);

		plugin_test_reset();
		plugin_test_queue_db_result('db_execute', false);

		expect(flowview_irr_record('altdb', ['status' => 'failed']))->toBeFalse()
			->and(irr_test_imports())->toBe([]);
	});

	it('forgets a retired registry with its records', function () {
		$GLOBALS['__test_config']['flowview_wcgdb_serial'] = '28000';

		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_imports');

		expect(flowview_irr_prune_retired())->toBeTrue()
			->and(array_column(plugin_test_db_calls('db_execute_prepared', 'DELETE FROM plugin_flowview_irr_imports'), 'params'))->toBe([['wcgdb']]);
	});
});

describe('the records of the registries loaded before their imports were kept', function () {
	it('are counted once, a table at a time, for the registries not kept yet', function () {
		$GLOBALS['__test_config']['flowview_radb_serial'] = '7';
		$GLOBALS['__test_config']['flowview_ripe_serial'] = '9';

		plugin_test_queue_db_result('db_fetch_assoc', [['source' => 'radb', 'serial' => '7', 'last_check' => 0, 'last_import' => 0, 'undated' => 0]]);
		// the route table exists, the others are not created yet
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_route');
		plugin_test_queue_db_result('db_fetch_assoc', [['source' => 'ALTDB', 'records' => 3, 'undated' => 1], ['source' => 'RADB', 'records' => 9, 'undated' => 0], ['source' => 'OTHER', 'records' => 2, 'undated' => 2]]);

		expect(flowview_irr_imports_seed())->toBeTrue()
			->and(plugin_test_db_calls('db_fetch_assoc', 'GROUP BY source'))->toHaveCount(1)
			->and(plugin_test_lock_events())->toBe(['register lock_irr_import', 'unregister lock_irr_import'])
			->and(array_map(fn ($record) => array_diff_key($record, ['sql' => 1]), irr_test_imports()))->toBe([
				['source' => 'altdb', 'serial' => '42', 'status' => 'counted', 'last_check' => 0, 'records' => 3, 'undated' => 1, 'tables' => '{"route":3}'],
				['source' => 'ripe', 'serial' => '9', 'status' => 'counted', 'last_check' => 0, 'records' => 0, 'undated' => 0, 'tables' => '[]'],
			]);
	});

	it('wait for an import that is running, so it is not overwritten with older counts, and are counted by the next upgrade', function () {
		plugin_test_hold_lock('flowview_irr_import');

		expect(flowview_irr_imports_seed())->toBeFalse()
			->and(plugin_test_db_calls('db_fetch_assoc', 'FROM plugin_flowview_irr_imports'))->toBe([])
			->and(irr_test_imports())->toBe([]);
	});

	it('are not counted again once every registry is kept', function () {
		plugin_test_queue_db_result('db_fetch_assoc', [['source' => 'altdb', 'serial' => '42', 'last_check' => 0, 'last_import' => 1700000000, 'undated' => null]]);

		expect(flowview_irr_imports_seed())->toBeTrue()
			->and(plugin_test_db_calls('db_fetch_assoc', 'GROUP BY source'))->toBe([])
			->and(irr_test_imports())->toBe([]);
	});

	it('are counted for a registry only checked before the upgrade, leaving its check as it is', function () {
		$GLOBALS['__test_config']['flowview_radb_serial'] = '7';

		// altdb was found unchanged and radb unreachable before the upgrade, so neither has counts
		plugin_test_queue_db_result('db_fetch_assoc', [
			['source' => 'altdb', 'serial' => '42', 'last_check' => 1700000100, 'last_import' => 0, 'undated' => null],
			['source' => 'radb', 'serial' => '', 'last_check' => 1700000200, 'last_import' => 0, 'undated' => null],
		]);
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_route');
		plugin_test_queue_db_result('db_fetch_assoc', [['source' => 'ALTDB', 'records' => 3, 'undated' => 1], ['source' => 'RADB', 'records' => 9, 'undated' => 0]]);

		expect(flowview_irr_imports_seed())->toBeTrue()
			->and(array_map(fn ($record) => array_diff_key($record, ['sql' => 1]), irr_test_imports()))->toBe([
				['source' => 'altdb', 'last_check' => 1700000100, 'records' => 3, 'undated' => 1, 'tables' => '{"route":3}'],
				['source' => 'radb', 'last_check' => 1700000200, 'serial' => '7', 'records' => 9, 'undated' => 0, 'tables' => '{"route":9}'],
			])
			->and(irr_test_imports()[0]['sql'])->not->toContain('`status` = VALUES')->not->toContain('`message` = VALUES');
	});

	it('fail the upgrade when a count can not be written, and are written by the next one', function () {
		$GLOBALS['__test_config']['flowview_radb_serial'] = '7';

		plugin_test_queue_db_result('db_fetch_assoc', []);
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_route');
		plugin_test_queue_db_result('db_fetch_assoc', [['source' => 'ALTDB', 'records' => 3, 'undated' => 1], ['source' => 'RADB', 'records' => 9, 'undated' => 0]]);
		plugin_test_queue_db_result('db_execute_prepared', false);

		expect(flowview_irr_imports_seed())->toBeFalse()
			->and(array_column(irr_test_imports(), 'source'))->toBe(['altdb', 'radb']);

		plugin_test_reset();
		$GLOBALS['__test_config']['flowview_altdb_serial'] = '42';
		$GLOBALS['__test_config']['flowview_radb_serial']  = '7';

		// radb was written; altdb was not, so it is counted again
		plugin_test_queue_db_result('db_fetch_assoc', [['source' => 'radb', 'serial' => '7', 'last_check' => 0, 'last_import' => 0, 'undated' => 0]]);
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_route');
		plugin_test_queue_db_result('db_fetch_assoc', [['source' => 'ALTDB', 'records' => 3, 'undated' => 1], ['source' => 'RADB', 'records' => 9, 'undated' => 0]]);

		expect(flowview_irr_imports_seed())->toBeTrue()
			->and(array_map(fn ($record) => array_diff_key($record, ['sql' => 1]), irr_test_imports()))->toBe([
				['source' => 'altdb', 'serial' => '42', 'status' => 'counted', 'last_check' => 0, 'records' => 3, 'undated' => 1, 'tables' => '{"route":3}'],
			]);
	});

	it('are counted again by the next upgrade when they can not be read', function (string $fails) {
		if ($fails == 'create') {
			plugin_test_queue_db_result('db_execute', false);
		} elseif ($fails == 'kept') {
			plugin_test_queue_db_result('db_fetch_assoc', false);
		} else {
			plugin_test_queue_db_result('db_fetch_assoc', []);
			plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_irr_route');
			plugin_test_queue_db_result('db_fetch_assoc', false);
		}

		expect(flowview_irr_imports_seed())->toBeFalse()
			->and(plugin_test_held_locks())->toBe([])
			->and(irr_test_imports())->toBe([]);
	})->with(['create', 'kept', 'counts']);
});
