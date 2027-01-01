<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * tests/ ships inside the plugin directory, so this file must do nothing when
 * a web server is asked for it, or when PHP runs it outside the test runner.
 * It reads no request data and takes every setting from the environment.
 */
if (!function_exists('beforeAll')) {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
	}

	exit;
}

/*
 * End-to-end coverage against a running Cacti with this plugin installed:
 * real login, real CSRF token, real requests to the FlowView pages, the real
 * CLI scripts and the real database.  It needs a web server and the Cacti
 * database, so it is skipped unless these environment variables are set:
 *
 *   FLOWVIEW_E2E_HOST     host and port the web server listens on
 *   FLOWVIEW_E2E_SCHEME   scheme for that host, defaults to http
 *   FLOWVIEW_E2E_DB_HOST  database host
 *   FLOWVIEW_E2E_DB_NAME  database name
 *   FLOWVIEW_E2E_DB_USER  database user
 *   FLOWVIEW_E2E_DB_PASS  database password
 *   FLOWVIEW_E2E_CACTI    Cacti root directory (for the CLI scripts and
 *                         cacti.log); defaults to two levels above the plugin
 *
 * The plugin keeps its data in the Cacti database, as it does when it has no
 * config.php of its own.  The test creates local users named e2e_fv_* and rows
 * marked e2e, and removes them again.  Do not run it against a production
 * installation.
 */

const FLOWVIEW_E2E_PASS = 'e2e-pass-1';

/* the Console Access realm in user_auth_realm */
const FLOWVIEW_E2E_REALM_CONSOLE = 8;

/**
 * Reads the environment configuration for the end-to-end tests.
 *
 * @return array|null The settings, or null when the stack is not configured.
 */
function flowview_e2e_config(): ?array {
	$host = getenv('FLOWVIEW_E2E_HOST');
	$db   = getenv('FLOWVIEW_E2E_DB_NAME');

	if ($host === false || $host === '' || $db === false || $db === '') {
		return null;
	}

	return [
		'base'  => (getenv('FLOWVIEW_E2E_SCHEME') ?: 'http') . '://' . $host,
		'dsn'   => 'mysql:host=' . (getenv('FLOWVIEW_E2E_DB_HOST') ?: '127.0.0.1') . ';dbname=' . $db,
		'user'  => (string) getenv('FLOWVIEW_E2E_DB_USER'),
		'pass'  => (string) getenv('FLOWVIEW_E2E_DB_PASS'),
		'cacti' => getenv('FLOWVIEW_E2E_CACTI') ?: dirname(__DIR__, 4),
	];
}

/**
 * Minimal cookie-keeping HTTP client; redirects are reported, not followed.
 */
final class FlowviewE2eClient {
	/** @var array<string, string> */
	private array $cookies = [];

	private string $base;

	public function __construct(string $base) {
		$this->base = $base;
	}

	/**
	 * @param array<string, mixed> $fields
	 *
	 * @return array{status: int, location: string, body: string}
	 */
	public function request(string $method, string $path, array $fields = []): array {
		$header = "User-Agent: flowview-e2e\r\n";

		foreach ($this->cookies as $name => $value) {
			$header .= "Cookie: $name=$value\r\n";
		}

		$http = [
			'method'          => $method,
			'ignore_errors'   => true,
			'follow_location' => 0,
			'timeout'         => 120,
		];

		if ($method === 'POST') {
			$header .= "Content-Type: application/x-www-form-urlencoded\r\n";
			$http['content'] = http_build_query($fields);
		}

		$http['header'] = $header;

		$body = file_get_contents($this->base . $path, false, stream_context_create(['http' => $http]));

		$status   = 0;
		$location = '';

		$headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
		foreach ($headers ?? [] as $line) {
			if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
				$status = (int) $m[1];
			} elseif (stripos($line, 'Location:') === 0) {
				$location = trim(substr($line, 9));
			} elseif (stripos($line, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) {
				$this->cookies[$m[1]] = $m[2];
			}
		}

		return ['status' => $status, 'location' => $location, 'body' => (string) $body];
	}

	public function login(string $user, string $pass): bool {
		$page = $this->request('GET', '/index.php');

		if (!preg_match('/name=.__csrf_magic. value="([^"]+)"/', $page['body'], $m)) {
			return false;
		}

		$result = $this->request('POST', '/index.php', [
			'__csrf_magic'   => $m[1],
			'action'         => 'login',
			'login_username' => $user,
			'login_password' => $pass,
		]);

		return $result['status'] === 302;
	}

	/**
	 * Sends a POST that carries the CSRF token of the page it is sent to.
	 *
	 * @param array<string, mixed> $fields
	 *
	 * @return array{status: int, location: string, body: string}
	 */
	public function post(string $path, array $fields): array {
		$page = $this->request('GET', $path);

		preg_match('/csrfMagicToken\s*=\s*[\'"]([^\'"]+)[\'"]/', $page['body'], $m);

		$fields['__csrf_magic'] = $m[1] ?? '';

		return $this->request('POST', $path, $fields);
	}

	public function get(string $path): array {
		return $this->request('GET', $path);
	}
}

/* ------------------------------------------------------------------ */
/* database helpers                                                    */
/* ------------------------------------------------------------------ */

function flowview_e2e_db(): PDO {
	static $pdo = null;

	if ($pdo === null) {
		$config = flowview_e2e_config();

		$pdo = new PDO($config['dsn'], $config['user'], $config['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}

	return $pdo;
}

function flowview_e2e_cell(string $sql, array $params = []) {
	$stmt = flowview_e2e_db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}

function flowview_e2e_exec(string $sql, array $params = []): void {
	flowview_e2e_db()->prepare($sql)->execute($params);
}

function flowview_e2e_insert(string $sql, array $params = []): int {
	flowview_e2e_exec($sql, $params);

	return (int) flowview_e2e_db()->lastInsertId();
}

/**
 * The user_auth_realm id of the plugin realm that covers a page.
 */
function flowview_e2e_realm(string $file): int {
	return 100 + (int) flowview_e2e_cell('SELECT id FROM plugin_realms WHERE FIND_IN_SET(?, file) > 0', [$file]);
}

/**
 * Creates (or recreates) a local user with exactly the given realms.
 *
 * @param int[] $realms
 */
function flowview_e2e_make_user(string $name, array $realms): void {
	flowview_e2e_drop_user($name);

	$id = flowview_e2e_insert(
		'INSERT INTO user_auth (username, password, realm, full_name, must_change_password, enabled, login_opts) VALUES (?, ?, 0, ?, ?, ?, 1)',
		[$name, password_hash(FLOWVIEW_E2E_PASS, PASSWORD_DEFAULT), $name, '', 'on']
	);

	foreach ($realms as $realm) {
		flowview_e2e_exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)', [$id, $realm]);
	}
}

function flowview_e2e_drop_user(string $name): void {
	$id = (int) flowview_e2e_cell('SELECT id FROM user_auth WHERE username = ?', [$name]);

	if ($id === 0) {
		return;
	}

	foreach (['user_auth_realm', 'user_auth_perms', 'settings_user'] as $table) {
		flowview_e2e_exec("DELETE FROM $table WHERE user_id = ?", [$id]);
	}

	flowview_e2e_exec('DELETE FROM user_auth WHERE id = ?', [$id]);
}

/**
 * Returns the logged-in client for a fixture user, logging in on first use.
 */
function flowview_e2e_client(string $user): FlowviewE2eClient {
	static $clients = [];

	if (!isset($clients[$user])) {
		$client = new FlowviewE2eClient(flowview_e2e_config()['base']);

		expect($client->login($user, FLOWVIEW_E2E_PASS))->toBeTrue("login as $user failed");

		$clients[$user] = $client;
	}

	return $clients[$user];
}

/**
 * Stores a global setting and returns the value it replaced.
 */
function flowview_e2e_setting(string $name, ?string $value): ?string {
	$old = flowview_e2e_cell('SELECT value FROM settings WHERE name = ?', [$name]);

	if ($value === null) {
		flowview_e2e_exec('DELETE FROM settings WHERE name = ?', [$name]);
	} else {
		flowview_e2e_exec('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
	}

	return $old === false ? null : (string) $old;
}

/**
 * Runs a plugin CLI script as a subprocess.
 *
 * @param string[] $args
 *
 * @return array{status: int, output: string}
 */
function flowview_e2e_cli(string $script, array $args): array {
	$plugin = flowview_e2e_config()['cacti'] . '/plugins/flowview';

	/* some of the scripts find Cacti relative to the working directory */
	$command = 'cd ' . escapeshellarg($plugin) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);

	foreach ($args as $arg) {
		$command .= ' ' . escapeshellarg($arg);
	}

	exec($command . ' 2>&1', $output, $status);

	return ['status' => $status, 'output' => implode("\n", $output)];
}

/**
 * The text appended to cacti.log since a size returned by flowview_e2e_log_size().
 */
function flowview_e2e_log_since(int $mark): string {
	$log = flowview_e2e_config()['cacti'] . '/log/cacti.log';

	clearstatcache();

	return is_readable($log) ? (string) file_get_contents($log, false, null, $mark) : '';
}

function flowview_e2e_log_size(): int {
	$log = flowview_e2e_config()['cacti'] . '/log/cacti.log';

	clearstatcache();

	return is_readable($log) ? (int) filesize($log) : 0;
}

/**
 * The details of a registry row, as the Databases page asks for them.
 */
function flowview_e2e_details(string $user, array $ids): array {
	$id = 'line_' . base64_encode((string) json_encode($ids));

	return flowview_e2e_client($user)->get('/plugins/flowview/flowview_databases.php?action=database_details&tab=aut_num&id=' . urlencode($id));
}

/* ------------------------------------------------------------------ */
/* fixture                                                             */
/* ------------------------------------------------------------------ */

function flowview_e2e_cleanup(): void {
	flowview_e2e_exec("DELETE FROM plugin_flowview_irr_aut_num WHERE aut_num LIKE 'AS6450%'");
	flowview_e2e_exec("DELETE FROM plugin_flowview_dnscache WHERE host LIKE 'e2e-%'");
	flowview_e2e_exec("DELETE FROM plugin_flowview_queries WHERE name LIKE 'e2e %'");
	flowview_e2e_exec("DELETE FROM plugin_flowview_devices WHERE name LIKE '%e2e%'");
	flowview_e2e_exec("DELETE FROM plugin_flowview_arin_information WHERE name = 'e2e'");
	flowview_e2e_exec("DELETE FROM reports_queued WHERE source = 'flowview' AND name LIKE 'e2e %'");
	flowview_e2e_exec("DELETE FROM plugin_flowview_schedules WHERE title LIKE 'e2e %'");
	flowview_e2e_exec("DELETE FROM plugin_flowview_device_streams WHERE ex_addr LIKE '192.0.2.5_'");
	flowview_e2e_exec("DELETE FROM plugin_flowview_device_templates WHERE ex_addr LIKE '192.0.2.5_'");
	flowview_e2e_exec("DELETE FROM host WHERE description = 'e2e top talkers'");
	flowview_e2e_exec('DROP TABLE IF EXISTS plugin_flowview_raw_200100010, plugin_flowview_raw_200100011');
}

beforeAll(function () {
	if (flowview_e2e_config() === null) {
		return;
	}

	flowview_e2e_cleanup();

	flowview_e2e_make_user('e2e_fv_admin', [FLOWVIEW_E2E_REALM_CONSOLE, flowview_e2e_realm('flowview_databases.php')]);
	flowview_e2e_make_user('e2e_fv_user', [FLOWVIEW_E2E_REALM_CONSOLE, flowview_e2e_realm('flowview.php')]);
});

afterAll(function () {
	if (flowview_e2e_config() === null) {
		return;
	}

	flowview_e2e_drop_user('e2e_fv_admin');
	flowview_e2e_drop_user('e2e_fv_user');
	flowview_e2e_cleanup();
});

beforeEach(function () {
	if (flowview_e2e_config() === null) {
		$this->markTestSkipped('Set FLOWVIEW_E2E_HOST and FLOWVIEW_E2E_DB_NAME to run the end-to-end tests.');
	}
});

/* ------------------------------------------------------------------ */
/* Databases page                                                      */
/* ------------------------------------------------------------------ */

describe('the Databases page', function () {
	beforeEach(function () {
		flowview_e2e_cleanup();

		/* the registry tables are only listed when they are downloaded */
		$this->irr = flowview_e2e_setting('flowview_download_irr', 'on');

		flowview_e2e_exec('INSERT INTO plugin_flowview_irr_aut_num (aut_num, source, as_name, descr) VALUES (?, ?, ?, ?)', ['AS64500', '<i>e2e</i>', 'E2E-NET', 'e2e network']);
		flowview_e2e_exec('INSERT INTO plugin_flowview_irr_aut_num (aut_num, source, as_name, descr) VALUES (?, ?, ?, ?)', ['AS64501', 'E2E', 'E2E-OTHER', 'e2e other network']);
	});

	afterEach(function () {
		if (flowview_e2e_config() === null) {
			return;
		}

		flowview_e2e_setting('flowview_download_irr', $this->irr);
	});

	it('shows the details of the row the id names', function () {
		$page = flowview_e2e_details('e2e_fv_admin', ['aut_num' => 'AS64501', 'source' => 'E2E']);

		expect($page['status'])->toBe(200)
			->and($page['body'])->toContain('E2E-OTHER')
			->and($page['body'])->not->toContain('E2E-NET');
	});

	it('shows no row when a key of the id is not a column', function () {
		$page = flowview_e2e_details('e2e_fv_admin', ['aut_num' => 'AS64509', 'aut_num OR source' => 'E2E']);

		expect($page['body'])->not->toContain('E2E-OTHER')
			->and($page['body'])->not->toContain('E2E-NET')
			->and($page['body'])->not->toContain('Internet Route Registry Details');
	});

	it('does not show the details to a user without the NetFlow Admin realm', function () {
		$page = flowview_e2e_details('e2e_fv_user', ['aut_num' => 'AS64501', 'source' => 'E2E']);

		expect($page['body'])->not->toContain('E2E-OTHER');
	});

	it('escapes the registry values of a table it lists', function () {
		$page = flowview_e2e_client('e2e_fv_admin')->get('/plugins/flowview/flowview_databases.php?tab=aut_num&header=false&rows=-1&filter=&source=-1');

		expect($page['status'])->toBe(200)
			->and($page['body'])->toContain('E2E-NET')
			->and($page['body'])->toContain('&lt;i&gt;e2e&lt;/i&gt;')
			->and($page['body'])->not->toContain('<i>e2e</i>');
	});

	it('escapes the values of the DNS cache', function () {
		$arin = flowview_e2e_insert("INSERT INTO plugin_flowview_arin_information (cidr, name, origin) VALUES ('192.0.2.0/24', 'e2e', ?)", ['<i>e2e-as</i>']);

		flowview_e2e_exec('INSERT INTO plugin_flowview_dnscache (ip, host, source, arin_verified, arin_id, time) VALUES (?, ?, ?, 1, ?, UNIX_TIMESTAMP())', ['192.0.2.10', 'e2e-host.example', '<i>e2e-dns</i>', $arin]);

		$page = flowview_e2e_client('e2e_fv_admin')->get('/plugins/flowview/flowview_databases.php?tab=dns_cache&header=false&rows=-1&filter=&source=-1&verified=-1');

		expect($page['status'])->toBe(200)
			->and($page['body'])->toContain('e2e-host.example')
			->and($page['body'])->toContain('&lt;i&gt;e2e-dns&lt;/i&gt;')
			->and($page['body'])->not->toContain('<i>e2e-dns</i>')
			->and($page['body'])->toContain('&lt;i&gt;e2e-as&lt;/i&gt;')
			->and($page['body'])->not->toContain('<i>e2e-as</i>');
	});
});

/* ------------------------------------------------------------------ */
/* Filters page                                                        */
/* ------------------------------------------------------------------ */

describe('the Filters page', function () {
	beforeEach(function () {
		flowview_e2e_cleanup();

		$device = flowview_e2e_insert('INSERT INTO plugin_flowview_devices (name, port) VALUES (?, ?)', ['<i>e2e-listener</i>', 2055]);

		$filter = 'INSERT INTO plugin_flowview_queries (name, device_id, startdate, enddate, tosfields, tcpflags, sourceip, sourceport, sourceinterface, sourceas, destip, destport, destinterface, destas, statistics, printed, includeif, sortfield, cutofflines, cutoffoctets, resolve)
			VALUES (?, ?, "", "", "", "", "", "", "", "", "", "", "", "", 2, 0, 0, "bytes", "20", "", "N")';

		$this->filter = flowview_e2e_insert($filter, ['e2e <i>first</i> filter', $device]);
		$this->other  = flowview_e2e_insert($filter, ['e2e other filter', $device]);
	});

	it('escapes the listener name in the list', function () {
		$page = flowview_e2e_client('e2e_fv_admin')->get('/plugins/flowview/flowview_filters.php?header=false&filter=e2e&rows=-1');

		expect($page['status'])->toBe(200)
			->and($page['body'])->toContain('&lt;i&gt;e2e-listener&lt;/i&gt;')
			->and($page['body'])->not->toContain('<i>e2e-listener</i>');
	});

	it('escapes the Filter names it asks to confirm', function () {
		$page = flowview_e2e_client('e2e_fv_admin')->post('/plugins/flowview/flowview_filters.php', [
			'action'               => 'actions',
			'drp_action'           => '1',
			'chk_' . $this->filter => 'on',
		]);

		expect($page['status'])->toBe(200)
			->and($page['body'])->toContain('<li>e2e &lt;i&gt;first&lt;/i&gt; filter</li>')
			->and($page['body'])->not->toContain('<i>first</i>');
	});

	it('keeps a Filter a Scheduled Report sends, and the Schedule, and names it apart on the confirmation', function () {
		$schedule = flowview_e2e_insert('INSERT INTO plugin_flowview_schedules (title, enabled, sendinterval, lastsent, email, query_id) VALUES (?, ?, 86400, 0, ?, ?)', ['e2e kept schedule', 'on', 'e2e@example.invalid', $this->filter]);

		$confirm = flowview_e2e_client('e2e_fv_admin')->post('/plugins/flowview/flowview_filters.php', [
			'action'               => 'actions',
			'drp_action'           => '1',
			'chk_' . $this->filter => 'on',
			'chk_' . $this->other  => 'on',
		]);

		expect($confirm['body'])->toContain('can not be deleted')->toContain('e2e kept schedule');

		flowview_e2e_client('e2e_fv_admin')->post('/plugins/flowview/flowview_filters.php', [
			'action'         => 'actions',
			'drp_action'     => '1',
			'selected_items' => serialize([(string) $this->filter, (string) $this->other]),
		]);

		expect(flowview_e2e_cell('SELECT COUNT(*) FROM plugin_flowview_queries WHERE id = ?', [$this->filter]))->toBe(1)
			->and(flowview_e2e_cell('SELECT COUNT(*) FROM plugin_flowview_schedules WHERE id = ?', [$schedule]))->toBe(1)
			->and(flowview_e2e_cell('SELECT COUNT(*) FROM plugin_flowview_queries WHERE id = ?', [$this->other]))->toBe(0);
	});

	it('deletes only the selected Filter', function () {
		flowview_e2e_client('e2e_fv_admin')->post('/plugins/flowview/flowview_filters.php', [
			'action'         => 'actions',
			'drp_action'     => '1',
			'selected_items' => serialize([(string) $this->filter]),
		]);

		expect(flowview_e2e_cell('SELECT COUNT(*) FROM plugin_flowview_queries WHERE id = ?', [$this->filter]))->toBe(0)
			->and(flowview_e2e_cell('SELECT COUNT(*) FROM plugin_flowview_queries WHERE id = ?', [$this->other]))->toBe(1);
	});

	it('deletes nothing on a GET, and returns to the list', function () {
		$query = http_build_query([
			'action'         => 'actions',
			'drp_action'     => '1',
			'selected_items' => serialize([(string) $this->filter]),
		]);

		$full = flowview_e2e_client('e2e_fv_admin')->get('/plugins/flowview/flowview_filters.php?' . $query);
		$ajax = flowview_e2e_client('e2e_fv_admin')->get('/plugins/flowview/flowview_filters.php?header=false&' . $query);

		expect($full['status'])->toBe(302)
			->and($full['location'])->toBe('flowview_filters.php')
			->and($ajax['status'])->toBe(302)
			->and($ajax['location'])->toBe('flowview_filters.php?header=false')
			->and(flowview_e2e_cell('SELECT COUNT(*) FROM plugin_flowview_queries WHERE id = ?', [$this->filter]))->toBe(1);
	});
});

/* ------------------------------------------------------------------ */
/* Top talkers command                                                 */
/* ------------------------------------------------------------------ */

describe('the top talkers command', function () {
	beforeEach(function () {
		flowview_e2e_cleanup();

		$this->device = flowview_e2e_insert("INSERT INTO host (description, hostname) VALUES ('e2e top talkers', '192.0.2.52')");

		foreach (['192.0.2.52', '192.0.2.53'] as $exporter) {
			flowview_e2e_exec('INSERT INTO plugin_flowview_device_streams (device_id, ex_addr, name, version, host_id) VALUES (1, ?, ?, ?, ?)',
				[$exporter, 'e2e', 'v9', $exporter === '192.0.2.52' ? $this->device : 0]);
		}

		/* 1 January 2001, 10:30 to 11:30. FlowView names partitions and stores times in PHP's time zone. Ask a new
		   process for it, as the command is one: this one and the database can each have another. */
		$this->since = (int) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("echo strtotime('2001-01-01 10:30:00');"));
		$this->flows = [
			['10', '10:29:59.999999', '192.0.2.60', 9000, '192.0.2.52'],
			['10', '10:30:00.000000', '192.0.2.61', 8, '192.0.2.52'],
			['10', '10:45:00.000000', '192.0.2.62', 500, '192.0.2.53'],
			['11', '11:00:00.000001', '192.0.2.61', 4, '192.0.2.52'],
			['11', '11:29:59.999999', '2001:db8::1', 12, '192.0.2.52'],
			['11', '11:30:00.000000', '192.0.2.63', 1000, '192.0.2.52'],
			['11', '11:30:00.000001', '192.0.2.64', 9000, '192.0.2.52']
		];

		foreach (['10', '11'] as $hour) {
			flowview_e2e_exec("CREATE TABLE plugin_flowview_raw_2001000$hour (
				listener_id INT UNSIGNED, ex_addr VARCHAR(46), engine_type INT UNSIGNED DEFAULT 0, engine_id INT UNSIGNED DEFAULT 0, sampling_interval INT UNSIGNED DEFAULT 0,
				src_addr VARBINARY(16), dst_addr VARBINARY(16), src_if INT UNSIGNED, dst_if INT UNSIGNED,
				end_time TIMESTAMP(6) NOT NULL DEFAULT '2001-01-01 00:00:00', flows INT UNSIGNED, packets BIGINT UNSIGNED, bytes BIGINT UNSIGNED)");
		}

		foreach ($this->flows as [$hour, $time, $address, $bytes, $exporter]) {
			flowview_e2e_exec("INSERT INTO plugin_flowview_raw_2001000$hour (listener_id, ex_addr, src_addr, dst_addr, src_if, dst_if, end_time, flows, packets, bytes)
				VALUES (1, ?, INET6_ATON(?), INET6_ATON('192.0.2.99'), 3, 4, ?, 1, 2, ?)", [$exporter, $address, '2001-01-01 ' . $time, $bytes]);
		}

		$this->run = fn (string $user, string ...$extra) => flowview_e2e_cli('cli/top_talkers.php', array_merge([
			'--user-id=' . flowview_e2e_cell('SELECT id FROM user_auth WHERE username = ?', [$user]), "--device-id=$this->device",
			'--if-index=3', '--direction=ingress', "--since=$this->since", '--until=' . ($this->since + 3600)
		], $extra));
	});

	it('ranks the addresses of one exporter over two partitions', function () {
		$run = ($this->run)('e2e_fv_user');
		expect($run['status'])->toBe(0, $run['output']);

		$result = json_decode($run['output'], true);
		expect($result['missing'])->toBe([])
			->and(array_column($result['talkers'], 'bytes', 'ip'))->toBe(['192.0.2.63' => 1000, '2001:db8::1' => 12, '192.0.2.61' => 12]);

		$run = ($this->run)('e2e_fv_user', '--group-by=destination_ip', '--limit=1');
		expect(json_decode($run['output'], true)['talkers'][0])->toMatchArray(['ip' => '192.0.2.99', 'bytes' => 1024, 'packets' => 8, 'flows' => 4]);
	});

	it('names a partition that is gone', function () {
		flowview_e2e_exec('DROP TABLE plugin_flowview_raw_200100010');
		$result = json_decode(($this->run)('e2e_fv_user')['output'], true);
		expect($result['missing'])->toHaveCount(1)->and($result['missing'][0])->toStartWith('2001000')
			->and(array_column($result['talkers'], 'bytes'))->toBe([1000, 12, 4]);
	});

	it('refuses a user without the realm, and one who may not view the device', function () {
		flowview_e2e_make_user('e2e_fv_none', [FLOWVIEW_E2E_REALM_CONSOLE]);

		try {
			expect(($this->run)('e2e_fv_none'))->toMatchArray(['status' => 1])
				->and(($this->run)('e2e_fv_none')['output'])->toContain('access_denied');

			/* by default Cacti shows a device that any one of these policies allows */
			flowview_e2e_exec("UPDATE user_auth SET policy_hosts = 2, policy_graphs = 2, policy_graph_templates = 2 WHERE username = 'e2e_fv_user'");
			$run = ($this->run)('e2e_fv_user');
			expect($run['status'])->toBe(1)->and($run['output'])->toContain('not_found');
		} finally {
			flowview_e2e_drop_user('e2e_fv_none');
			flowview_e2e_exec("UPDATE user_auth SET policy_hosts = 1, policy_graphs = 1, policy_graph_templates = 1 WHERE username = 'e2e_fv_user'");
		}
	});
});

/* ------------------------------------------------------------------ */
/* Inbound Streams of a Listener                                       */
/* ------------------------------------------------------------------ */

describe('removing an Inbound Stream', function () {
	beforeEach(function () {
		flowview_e2e_cleanup();

		$this->listener = flowview_e2e_insert('INSERT INTO plugin_flowview_devices (name, port) VALUES (?, ?)', ['e2e-streams', 2056]);
		$this->other    = flowview_e2e_insert('INSERT INTO plugin_flowview_devices (name, port) VALUES (?, ?)', ['e2e-streams-other', 2057]);

		$stream   = 'INSERT INTO plugin_flowview_device_streams (device_id, ex_addr, name, version, last_updated) VALUES (?, ?, ?, ?, FROM_UNIXTIME(?))';
		$template = 'INSERT INTO plugin_flowview_device_templates (device_id, ex_addr, template_id) VALUES (?, ?, 256)';

		// a stale and an active stream, and a stale stream of the same exporter on another listener
		foreach ([[$this->listener, '192.0.2.50', time() - 3600], [$this->listener, '192.0.2.51', time()], [$this->other, '192.0.2.50', time() - 3600]] as [$device, $addr, $seen]) {
			flowview_e2e_exec($stream, [$device, $addr, 'e2e', 'v9', $seen]);
			flowview_e2e_exec($template, [$device, $addr]);
		}
	});

	$remove = function (string $user, int $listener, string $addr, ?string $token = null, string $method = 'POST'): array {
		$client = flowview_e2e_client($user);

		// the token of a page the user may open, so a refusal is for the realm, not the token
		$page = $client->get($user === 'e2e_fv_admin' ? '/plugins/flowview/flowview_devices.php?action=edit&id=' . $listener : '/plugins/flowview/flowview.php');

		preg_match('/csrfMagicToken\s*=\s*[\'"]([^\'"]+)[\'"]/', $page['body'], $m);

		$fields = ['id' => $listener, 'ex_addr' => $addr, '__csrf_magic' => $token ?? ($m[1] ?? '')];

		if ($method === 'GET') {
			return $client->get('/plugins/flowview/flowview_devices.php?action=stream_remove&' . http_build_query($fields));
		}

		return $client->request('POST', '/plugins/flowview/flowview_devices.php?action=stream_remove', $fields);
	};

	$count = fn (int $device, string $addr, string $table = 'plugin_flowview_device_streams') => (int) flowview_e2e_cell("SELECT COUNT(*) FROM $table WHERE device_id = ? AND ex_addr = ?", [$device, $addr]);

	it('removes a stale stream and its templates, of that listener only', function () use ($remove, $count) {
		$result = $remove('e2e_fv_admin', $this->listener, '192.0.2.50');

		expect(json_decode($result['body'], true))->toBe(['removed' => true])
			->and($count($this->listener, '192.0.2.50'))->toBe(0)
			->and($count($this->listener, '192.0.2.50', 'plugin_flowview_device_templates'))->toBe(0)
			->and($count($this->other, '192.0.2.50'))->toBe(1)
			->and($count($this->other, '192.0.2.50', 'plugin_flowview_device_templates'))->toBe(1)
			->and($count($this->listener, '192.0.2.51'))->toBe(1);
	});

	it('keeps a stream that is still sending', function () use ($remove, $count) {
		expect(json_decode($remove('e2e_fv_admin', $this->listener, '192.0.2.51')['body'], true))->toBe(['removed' => false])
			->and($count($this->listener, '192.0.2.51'))->toBe(1)
			->and($count($this->listener, '192.0.2.51', 'plugin_flowview_device_templates'))->toBe(1);
	});

	it('removes nothing on a GET, a bad CSRF token, or for a user without the NetFlow Admin realm', function () use ($remove, $count) {
		$remove('e2e_fv_admin', $this->listener, '192.0.2.50', null, 'GET');
		$remove('e2e_fv_admin', $this->listener, '192.0.2.50', 'sid:bogus,0');
		$remove('e2e_fv_user', $this->listener, '192.0.2.50');

		expect($count($this->listener, '192.0.2.50'))->toBe(1)
			->and($count($this->listener, '192.0.2.50', 'plugin_flowview_device_templates'))->toBe(1);
	});
});

/* ------------------------------------------------------------------ */
/* Dashboard page timer                                                */
/* ------------------------------------------------------------------ */

describe('the Dashboard page timer', function () {
	afterEach(function () {
		if (flowview_e2e_config() === null) {
			return;
		}

		flowview_e2e_client('e2e_fv_user')->post('/plugins/flowview/flowview.php', ['action' => 'dashboard_refresh', 'refresh' => '0']);
	});

	// the page Cacti's timer reloads, as global_session.php prints it
	$timer = function (string $body): string {
		return preg_match("/refreshPage\s*=\s*'([^']*)'/", $body, $m) ? $m[1] : '';
	};

	it('points the timer at the Dashboard on the Dashboard only, never on a page shown after it', function () use ($timer) {
		$client = flowview_e2e_client('e2e_fv_user');

		expect(json_decode($client->post('/plugins/flowview/flowview.php', ['action' => 'dashboard_refresh', 'refresh' => '60'])['body'], true))->toBe(['ok' => true]);

		$dashboard = $client->get('/plugins/flowview/flowview.php?action=dashboard&header=false');

		// a card refreshed by hand on the way, which arms no timer of its own
		$card = $client->post('/plugins/flowview/flowview.php', ['action' => 'dashboard_card', 'card' => 'storage', 'refresh' => '1']);

		$reports = $client->get('/plugins/flowview/flowview.php?action=view&section=flows&header=false');
		$console = $client->get('/index.php');

		expect($timer($dashboard['body']))->toContain('flowview.php?action=dashboard')
			->and($card['body'])->not->toContain('refreshPage')
			->and($timer($reports['body']))->not->toContain('action=dashboard')
			->and($timer($console['body']))->not->toContain('action=dashboard');
	});
});

/* ------------------------------------------------------------------ */
/* CLI scripts                                                         */
/* ------------------------------------------------------------------ */

describe('the bulk ARIN loader', function () {
	beforeEach(function () {
		flowview_e2e_cleanup();

		$this->dir = sys_get_temp_dir() . '/flowview-e2e-' . getmypid();

		if (!is_dir($this->dir)) {
			mkdir($this->dir, 0700, true);
		}

		/* a whois that records the arguments it was given, one per line */
		$this->whois = $this->dir . '/whois';
		$this->args  = $this->dir . '/args';

		file_put_contents($this->whois, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($this->args) . "\nprintf 'origin:  AS64500\\n'\n");
		chmod($this->whois, 0700);

		$this->settings = [
			'flowview_use_arin'       => flowview_e2e_setting('flowview_use_arin', 'on'),
			'flowview_whois_provider' => flowview_e2e_setting('flowview_whois_provider', 'whois.example.invalid'),
			'flowview_path_whois'     => flowview_e2e_setting('flowview_path_whois', $this->whois),
		];
	});

	afterEach(function () {
		if (flowview_e2e_config() === null) {
			return;
		}

		foreach ($this->settings ?? [] as $name => $value) {
			flowview_e2e_setting($name, $value);
		}

		foreach ([$this->whois ?? null, $this->args ?? null] as $file) {
			if (is_string($file) && is_file($file)) {
				unlink($file);
			}
		}

		if (isset($this->dir) && is_dir($this->dir)) {
			rmdir($this->dir);
		}
	});

	it('passes the network to whois as one argument, after "--"', function () {
		$id = flowview_e2e_insert("INSERT INTO plugin_flowview_arin_information (cidr, name, origin) VALUES (?, 'e2e', '')", ['192.0.2.0/24']);

		$run = flowview_e2e_cli('cli/bulkarin.php', ['--proceed', '--origins']);

		expect($run['status'])->toBe(0, $run['output'])
			->and(file($this->args, FILE_IGNORE_NEW_LINES))->toBe(['-h', 'whois.example.invalid', '--', '192.0.2.0/24'])
			->and(flowview_e2e_cell('SELECT origin FROM plugin_flowview_arin_information WHERE id = ?', [$id]))->toBe('AS64500');
	});

	it('does not run whois for a network that is not a CIDR', function () {
		$id = flowview_e2e_insert("INSERT INTO plugin_flowview_arin_information (cidr, name, origin) VALUES (?, 'e2e', '')", ['192.0.2.0/24 -e2e']);

		$run = flowview_e2e_cli('cli/bulkarin.php', ['--proceed', '--origins']);

		expect($run['status'])->toBe(0, $run['output'])
			->and(is_file($this->args))->toBeFalse()
			->and(flowview_e2e_cell('SELECT origin FROM plugin_flowview_arin_information WHERE id = ?', [$id]))->toBe('');
	});
});

describe('the FlowView poller', function () {
	beforeEach(function () {
		flowview_e2e_cleanup();
	});

	it('queues the schedules that are due and not already queued, and not those whose Filter is gone', function () {
		$filter = flowview_e2e_insert('INSERT INTO plugin_flowview_queries (name, device_id, startdate, enddate, tosfields, tcpflags, sourceip, sourceport, sourceinterface, sourceas, destip, destport, destinterface, destas, statistics, printed, includeif, sortfield, cutofflines, cutoffoctets, resolve)
			VALUES (?, 0, "", "", "", "", "", "", "", "", "", "", "", "", 2, 0, 0, "bytes", "20", "", "N")', ['e2e schedule filter']);

		$schedule = 'INSERT INTO plugin_flowview_schedules (title, enabled, sendinterval, lastsent, email, query_id) VALUES (?, ?, 60, 0, ?, ?)';

		$queued = flowview_e2e_insert($schedule, ['e2e queued schedule', 'on', 'e2e@example.invalid', $filter]);
		$due    = flowview_e2e_insert($schedule, ['e2e due schedule', 'on', 'e2e@example.invalid', $filter]);
		$orphan = flowview_e2e_insert($schedule, ['e2e orphaned schedule', 'on', 'e2e@example.invalid', $filter + 100000]);

		flowview_e2e_exec("INSERT INTO reports_queued (name, source, source_id, status, run_command) VALUES ('e2e queued schedule', 'flowview', ?, 'pending', '')", [$queued]);

		/* keep the maintenance of the poller for another run */
		$last = flowview_e2e_setting('flowview_last_change', (string) time());
		$mark = flowview_e2e_log_size();

		$run = flowview_e2e_cli('flowview_process.php', []);

		flowview_e2e_setting('flowview_last_change', $last);

		$log = flowview_e2e_log_since($mark);

		expect($run['status'])->toBe(0, $run['output'])
			->and($log)->toContain("The Report 'e2e due schedule' from source flowview with id $due is scheduled to run!")
			->and($log)->not->toContain("The Report 'e2e queued schedule' from source flowview with id $queued is scheduled to run!")
			->and($log)->not->toContain("with id $orphan is scheduled to run!");
	});
});

describe('the collector of a Listener', function () {
	beforeEach(function () {
		flowview_e2e_cleanup();

		// the collector says it starts as a WARNING, which does not belong in the log of the Cacti under test
		$this->log = tempnam(sys_get_temp_dir(), 'flowview-e2e-log');
		$this->old = flowview_e2e_setting('path_cactilog', $this->log);
	});

	afterEach(function () {
		if (flowview_e2e_config() === null) {
			return;
		}

		if (is_resource($this->collector ?? null)) {
			proc_terminate($this->collector);
			proc_close($this->collector);
		}

		flowview_e2e_setting('path_cactilog', $this->old);
		flowview_e2e_cleanup();
		unlink($this->log);
	});

	it('logs one line for the packets of an address that is not in Allow From', function () {
		$free = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
		$port = (int) substr(strrchr((string) stream_socket_get_name($free, false), ':'), 1);
		fclose($free);

		$id = flowview_e2e_insert(
			"INSERT INTO plugin_flowview_devices (name, cmethod, bind_address, allowfrom, port, protocol) VALUES ('e2e collector', 0, '127.0.0.1', '192.0.2.0/24', ?, 'UDP')",
			[$port]
		);

		$script          = flowview_e2e_config()['cacti'] . '/plugins/flowview/flow_collector.php';
		$this->collector = proc_open([PHP_BINARY, $script, "--listener-id=$id", '--force'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

		$send = function (string $from) use ($port): void {
			$socket = stream_socket_client("udp://127.0.0.1:$port", $errno, $error, 5, STREAM_CLIENT_CONNECT, stream_context_create(['socket' => ['bindto' => "$from:0"]]));

			// a packet sent before the collector listens is refused, and the caller sends another one
			@fwrite($socket, 'e2e');
			fclose($socket);
		};

		$lines = fn (string $from): int => substr_count((string) file_get_contents($this->log), "unregistered peer $from");

		$send_until_logged = function (string $from) use ($send, $lines): void {
			for ($i = 0; $i < 150 && $lines($from) === 0; $i++) {
				$send($from);
				usleep(100000);
			}

			expect($lines($from))->toBeGreaterThan(0, (string) file_get_contents($this->log));
		};

		$send_until_logged('127.0.0.2');

		for ($i = 0; $i < 50; $i++) {
			$send('127.0.0.2');
		}

		// the packets are read in order, so those before the first of another address are done
		$send_until_logged('127.0.0.3');

		expect($lines('127.0.0.2'))->toBe(1);
	});
});
