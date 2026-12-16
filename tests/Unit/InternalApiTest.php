<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 2) . '/setup.php';
require_once dirname(__DIR__, 2) . '/includes/api.php';

if (!function_exists('is_device_allowed')) {
	function is_device_allowed($device, $user = 0) {
		return $device === 42 && $user === 25;
	}
}

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($name, $event = null) {
		$GLOBALS['flowview_test_events'][] = [$name, $event];

		return $event;
	}
}

beforeEach(function () {
	$GLOBALS['flowview_test_events'] = [];
	plugin_test_reset();
	$this->oldConnection                                    = $GLOBALS['flowview_cnn'] ?? null;
	$this->db                                               = $db = $GLOBALS['flowview_cnn'] = new PDO('sqlite::memory:');
	$GLOBALS['__test_user_realms']                          = [25 => [101], 26 => [101]];
	$GLOBALS['__test_columns']                              = array_fill_keys(['plugin_flowview_raw_197000000', 'plugin_flowview_raw_197000001'], ['app_id' => true]);
	$GLOBALS['__test_config']                               = ['auth_method' => 1, 'flowview_partition' => 1];
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared'] = array_fill(0, 60, 1);
	$this->caller                                           = ['user_id' => 25, 'source' => 'cli'];
	$this->query                                            = ['device_id' => 42, 'if_index' => 3, 'direction' => 'ingress', 'since' => 1800, 'until' => 5400,
		'group_by'                                                            => 'source_ip', 'order_by' => 'bytes', 'limit' => 10];
	$db->sqliteCreateFunction('DATABASE', static fn () => 'flow');
	$db->exec("ATTACH DATABASE ':memory:' AS information_schema;
		CREATE TABLE information_schema.TABLES(TABLE_NAME TEXT, TABLE_SCHEMA TEXT DEFAULT 'flow');
		INSERT INTO information_schema.TABLES (TABLE_NAME) VALUES ('plugin_flowview_raw_197000000'), ('plugin_flowview_raw_197000001'), ('plugin_flowview_raw_bad');
		CREATE TABLE plugin_flowview_device_streams(device_id INT, ex_addr TEXT, host_id INT, last_packet TEXT);
		INSERT INTO plugin_flowview_device_streams VALUES (7,'192.0.2.1',42,'2020-01-01'),(8,'192.0.2.2',43,NULL);
		CREATE TABLE plugin_flowview_raw_197000000 (listener_id INT, ex_addr TEXT, src_if INT, dst_if INT, end_time TEXT,
			src_addr BLOB, dst_addr BLOB, bytes INT, packets INT, sampling_interval INT, engine_id INT);
		CREATE TABLE plugin_flowview_raw_197000001 AS SELECT * FROM plugin_flowview_raw_197000000;
		INSERT INTO plugin_flowview_raw_197000000 VALUES
			(7,'192.0.2.1',3,4,'1970-01-01 00:30:00',X'C0000203',X'C0000201',8,2,1,0),
			(7,'192.0.2.1',3,4,'1970-01-01 00:29:59',X'C0000203',X'C0000201',50,2,1,0),
			(8,'192.0.2.2',3,4,'1970-01-01 00:31:00',X'C0000203',X'C0000201',500,5,1,0);
		INSERT INTO plugin_flowview_raw_197000001 VALUES
			(7,'192.0.2.1',3,4,'1970-01-01 01:00:00',X'C0000203',X'C0000201',4,1,100,0),
			(7,'192.0.2.1',3,4,'1970-01-01 01:01:00',X'20010DB8000000000000000000000001',X'C0000201',12,4,0,0),
			(7,'192.0.2.1',3,4,'1970-01-01 01:30:00',X'C0000202',X'C0000201',400,1,1,0)");

	foreach (['plugin_flowview_raw_197000000', 'plugin_flowview_raw_197000001'] as $table) {
		foreach (['flows' => 1, 'src_port' => 123, 'dst_port' => 443, 'protocol' => 6, 'app_id' => 7, 'template_id' => 0, 'src_as' => 10, 'dst_as' => 20] as $field => $default) {
			$db->exec("ALTER TABLE $table ADD $field INT DEFAULT $default");
		}
	}

	foreach (['pps', 'rps', 'packets', 'records', 'decode_errors', 'unknown_templates'] as $field) {
		$db->exec("ALTER TABLE plugin_flowview_device_streams ADD $field INT DEFAULT 0");
	}

	$db->sqliteCreateFunction('UNIX_TIMESTAMP', static fn ($timestamp) => strtotime($timestamp . ' UTC'));
	$db->exec("CREATE TABLE plugin_flowview_queries (id INTEGER PRIMARY KEY, device_id INT, ex_addr TEXT, name TEXT,
		template_id INT, enabled TEXT DEFAULT 'on', startdate TEXT, enddate TEXT, tosfields TEXT, tcpflags TEXT, statistics INT,
		printed INT, includeif INT, cutofflines TEXT, cutoffoctets TEXT, resolve TEXT, sourceip TEXT, destip TEXT, sourceport TEXT,
		destport TEXT, sourceas TEXT, destas TEXT, sourceinterface TEXT, destinterface TEXT, protocols TEXT, applications TEXT)");
	$schema = file_get_contents(dirname(__DIR__, 2) . '/includes/api/jobs.sql');
	$db->exec(explode(',' . "\n\tINDEX", $schema)[0] . ')');
});

afterEach(function () {
	$GLOBALS['flowview_cnn'] = $this->oldConnection;
	plugin_test_reset();
});

it('ranks combined partitions, breaks ties by binary IP and keeps stored counters', function () {
	$query  = ['limit' => 1] + $this->query;
	$first  = FlowAggregationApi::topTalkers($this->caller, $query);
	$second = FlowAggregationApi::topTalkers($this->caller, $query, $first['cursor']);
	expect($first['complete'])->toBeTrue()
		->and($second['rows'][0])->toMatchArray(['ip' => '192.0.2.3', 'bytes' => '12', 'packets' => '3', 'sampling' => 'mixed', 'interval' => null])
		->and($first['rows'][0]['ip'])->toBe('2001:db8::1')
		->and($first['rows'][0]['sampling'])->toBe('unknown')->and($second['cursor'])->toBeNull();

	$query = ['direction' => 'egress', 'if_index' => 4, 'group_by' => 'destination_ip'] + $this->query;
	expect(FlowAggregationApi::topTalkers($this->caller, $query)['rows'][0]['bytes'])->toBe('24');
});

it('refuses an account that is disabled in Cacti', function () {
	$GLOBALS['__test_db_results']['db_fetch_cell_prepared'] = [''];
	expect(fn () => FlowAggregationApi::topTalkers($this->caller, $this->query))->toThrow(RuntimeException::class, 'FORBIDDEN');
});

it('reads a partition without application support as application 0', function () {
	// The column check keeps its answer for the process, so these names are used here only.
	$this->db->exec("UPDATE information_schema.TABLES SET TABLE_NAME = 'plugin_flowview_raw_197000002' WHERE TABLE_NAME LIKE '%001';
		UPDATE information_schema.TABLES SET TABLE_NAME = 'plugin_flowview_raw_197000003' WHERE TABLE_NAME LIKE '%000';
		ALTER TABLE plugin_flowview_raw_197000000 RENAME TO plugin_flowview_raw_197000003;
		ALTER TABLE plugin_flowview_raw_197000001 RENAME TO plugin_flowview_raw_197000002;
		ALTER TABLE plugin_flowview_raw_197000002 DROP COLUMN app_id;
		UPDATE plugin_flowview_raw_197000003 SET end_time = '1970-01-01 03:00:00';
		UPDATE plugin_flowview_raw_197000002 SET end_time = '1970-01-01 02:30:00'");
	$GLOBALS['__test_columns']['plugin_flowview_raw_197000003']['app_id'] = true;
	$query = ['since' => 9000, 'until' => 12600, 'group_by' => 'application'] + $this->query;
	expect(array_column(FlowAggregationApi::topTalkers($this->caller, $query)['rows'], 'application'))->toBe([0, 7])
		->and(array_column(FlowAggregationApi::topTalkers($this->caller, ['filters' => ['application' => [7]]] + $query)['rows'], 'application'))->toBe([7]);
});

it('distinguishes empty results, an absent partition and a failed query', function () {
	$empty = FlowAggregationApi::topTalkers($this->caller, ['if_index' => 9] + $this->query);
	expect($empty['rows'])->toBe([])->and($empty['complete'])->toBeTrue();
	$this->db->exec("DELETE FROM information_schema.TABLES WHERE TABLE_NAME LIKE '%001'");
	$result = FlowAggregationApi::topTalkers($this->caller, $this->query);
	expect($result['complete'])->toBeFalse()->and($result['missing'])->toBe([197000001])
		->and($result['rows'][0]['interval'])->toBe(1);
	$this->db->exec('DROP TABLE plugin_flowview_raw_197000000');
	expect(fn () => FlowAggregationApi::topTalkers($this->caller, $this->query))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	$this->db->exec('DELETE FROM information_schema.TABLES');
	expect(FlowAggregationApi::topTalkers($this->caller, $this->query)['complete'])->toBeFalse();
});

it('rejects ambiguous exporter and engine matches until scoped', function () {
	$this->db->exec('UPDATE plugin_flowview_device_streams SET host_id = 42;
		UPDATE plugin_flowview_raw_197000000 SET engine_id = 1');
	$query = ['listener_id' => 7, 'exporter' => '192.0.2.1'] + $this->query;
	expect(fn () => FlowQueryApi::plan($this->caller, $this->query))->toThrow(RuntimeException::class, 'AMBIGUOUS_INTERFACE')
		->and(fn () => FlowAggregationApi::topTalkers($this->caller, $query))->toThrow(RuntimeException::class, 'AMBIGUOUS_INTERFACE')
		->and(FlowAggregationApi::topTalkers($this->caller, ['engine_id' => 1] + $query)['rows'][0]['bytes'])->toBe('8')
		->and(fn () => FlowQueryApi::plan($this->caller, ['listener_id' => 9] + $query))->toThrow(RuntimeException::class, 'NOT_FOUND');
});

it('requires a current realm, device grant and matching poller', function () {
	$plan = fn ($extra) => FlowQueryApi::plan($extra + $this->caller, $this->query);
	expect(fn () => $plan(['user_id' => 26]))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(fn () => $plan(['user_id' => 27]))->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(fn () => $plan(['source' => 'poller', 'poller_id' => 2]))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and($plan(['source' => 'poller', 'poller_id' => 1])['listener_id'])->toBe(7);

	foreach ([['user_id' => -1], ['bypass' => true], ['source' => 'poller']] as $extra) {
		expect(fn () => $plan($extra))->toThrow(InvalidArgumentException::class);
	}
});

it('rejects unsupported fields and over-budget queries without adding jobs', function () {
	$run = fn ($extra) => FlowAggregationApi::topTalkers($this->caller, $extra + $this->query);

	foreach ([['limit' => 0], ['since'   => 5400], ['filter' => 1], ['if_index' => '3'], ['direction' => 'all'],
		['engine_id' => -1], ['listener_id' => 0], ['exporter' => 'invalid'], ['device_id' => 0]] as $extra) {
		expect(fn () => $run($extra))->toThrow(InvalidArgumentException::class);
	}
	expect($run(['limit' => 100])['rows'])->toHaveCount(2)
		->and(fn () => $run(['limit' => 101]))->toThrow(RuntimeException::class, 'QUERY_TOO_LARGE')
		->and(fn () => $run(['until' => 5401]))->toThrow(RuntimeException::class, 'QUERY_TOO_LARGE')
		->and(fn () => FlowAggregationApi::topTalkers($this->caller, $this->query, -1))->toThrow(InvalidArgumentException::class);
	$GLOBALS['__test_config']['flowview_partition'] = 0;
	$this->db->exec("INSERT INTO information_schema.TABLES(TABLE_NAME) VALUES ('plugin_flowview_raw_197000002'), ('plugin_flowview_raw_197000003')");
	expect(fn () => $run([]))->toThrow(RuntimeException::class, 'QUERY_TOO_LARGE')->and(FlowJobApi::work())->toBeFalse();
});

it('enforces server deadlines and reports unavailable connections', function () {
	expect(flowview_api_limit_sql('SELECT 1', 250, 'MariaDB'))->toBe('SET STATEMENT max_statement_time=0.25 FOR SELECT 1')
		->and(fn () => flowview_api_statement('SELECT 1', [], 0))->toThrow(RuntimeException::class, 'TIMEOUT');
	$this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
	expect(fn () => flowview_api_statement('SELECT * FROM absent'))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	$GLOBALS['flowview_cnn'] = null;
	expect(fn () => flowview_api_statement('SELECT 1'))->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('queues a day, paginates the finished result and checks access on every read', function () {
	$id    = FlowJobApi::submit($this->caller, ['since' => 0, 'until' => 86400] + $this->query)->id;
	$other = ['user_id' => 26] + $this->caller;
	expect(FlowJobApi::getStatus($this->caller, $id)['status'])->toBe('queued')
		->and(fn () => FlowJobApi::results($this->caller, $id))->toThrow(RuntimeException::class, 'NOT_READY')
		->and(fn () => FlowJobApi::cancel($other, $id))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(FlowJobApi::work())->toBeTrue()
		->and(FlowJobApi::getStatus($this->caller, $id)['status'])->toBe('complete')
		->and(fn () => FlowJobApi::results($other, $id))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(fn () => FlowJobApi::results($this->caller, $id, -1))->toThrow(InvalidArgumentException::class);
	$first = FlowJobApi::results($this->caller, $id, 0, 1);
	$next  = FlowJobApi::results($this->caller, $id, $first['cursor']);
	expect($first['rows'][0]['ip'])->toBe('192.0.2.2')->and($next['rows'][0]['ip'])->toBe('192.0.2.3')
		->and($next['cursor'])->toBeNull()->and(FlowJobApi::cancel($this->caller, $id))->toBeFalse();
	$GLOBALS['__test_user_realms'] = [];
	expect(fn () => FlowJobApi::results($this->caller, $id))->toThrow(RuntimeException::class, 'FORBIDDEN');
});

it('cancels pending jobs and prunes expired jobs', function () {
	$caller = ['poller_id' => 1] + $this->caller;
	$id     = FlowJobApi::submit($caller, $this->query)->id;
	expect(fn () => FlowJobApi::getStatus(['poller_id' => 2] + $caller, $id))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(FlowJobApi::cancel($caller, $id))->toBeTrue()->and(FlowJobApi::work())->toBeFalse();
	$this->db->exec('UPDATE plugin_flowview_api_jobs SET expires = 0');
	expect(fn () => FlowJobApi::getStatus($caller, $id))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(FlowJobApi::work())->toBeFalse()
		->and($this->db->query('SELECT COUNT(*) FROM plugin_flowview_api_jobs')->fetchColumn())->toBe(0);
});

it('retries one failed scan, abandons expired leases and yields to another claimant', function () {
	$id = FlowJobApi::submit($this->caller, $this->query)->id;
	$this->db->exec('DROP TABLE plugin_flowview_raw_197000000');
	FlowJobApi::work();
	expect(FlowJobApi::getStatus($this->caller, $id)['status'])->toBe('queued');
	FlowJobApi::work();
	expect(FlowJobApi::getStatus($this->caller, $id)['status'])->toBe('failed');
	$this->db->exec("UPDATE plugin_flowview_api_jobs SET status = 'running', lease = 0");
	FlowJobApi::work();
	expect(FlowJobApi::getStatus($this->caller, $id)['error'])->toBe('TIMEOUT');
	$this->db->exec("UPDATE plugin_flowview_api_jobs SET status = 'queued';
		CREATE TRIGGER race BEFORE UPDATE ON plugin_flowview_api_jobs BEGIN SELECT RAISE(IGNORE); END");
	expect(FlowJobApi::work())->toBeFalse();
});

it('separates listener registration, exporter freshness and query service availability', function () {
	$health = fn () => FlowCollectorApi::getHealth($this->caller, ['device_id' => 42]);
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['taskname' => 'child_7', 'pid' => 0]]);
	$state = $health();
	expect($state['listener'])->toBe('stopped')->and($state['activity'])->toBe('idle')
		->and($state['service'])->toBe('disabled')->and($health()['listener'])->toBe('unregistered');
	$GLOBALS['__test_config']['flowview_parallel_backend']  = 'service';
	$GLOBALS['__test_config']['flowview_query_service_url'] = 'invalid';
	expect($health()['service'])->toBe('unknown');
	$GLOBALS['__test_config']['flowview_query_service_url'] = 'http://127.0.0.1:1';
	$this->db->exec('UPDATE plugin_flowview_device_streams SET last_packet = CURRENT_TIMESTAMP');
	expect($health()['service'])->toBe('unavailable')->and($health()['activity'])->toBe('current')
		->and(fn () => FlowCollectorApi::getHealth($this->caller, ['unknown' => 1]))->toThrow(InvalidArgumentException::class);
});

it('reads a daily partition and reports a capped job independently of page length', function () {
	$GLOBALS['__test_config']['flowview_partition'] = 0;
	$this->db->exec("CREATE TABLE plugin_flowview_raw_1970000 AS SELECT * FROM plugin_flowview_raw_197000000
		UNION ALL SELECT * FROM plugin_flowview_raw_197000001;
		DELETE FROM information_schema.TABLES;
		INSERT INTO information_schema.TABLES(TABLE_NAME) VALUES ('plugin_flowview_raw_1970000')");
	$id = FlowJobApi::submit($this->caller, ['limit' => 1] + $this->query)->id;
	FlowJobApi::work();
	$page = FlowJobApi::results($this->caller, $id);
	expect($page['complete'])->toBeTrue()->and($page['truncated'])->toBeTrue()
		->and($page['rows'])->toHaveCount(1)->and($page['cursor'])->toBeNull();
});

it('rechecks the pinned mapping before executing a queued query', function () {
	$id = FlowJobApi::submit($this->caller, $this->query)->id;
	$this->db->exec("UPDATE plugin_flowview_device_streams SET ex_addr = '192.0.2.77' WHERE host_id = 42");
	FlowJobApi::work();
	expect(fn () => FlowJobApi::results($this->caller, $id))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and($this->db->query('SELECT error_code FROM plugin_flowview_api_jobs')->fetchColumn())->toBe('NOT_FOUND');
});

it('dispatches a submitted job from the CLI in a fresh process', function () {
	$dir    = sys_get_temp_dir() . '/flowview-worker-' . bin2hex(random_bytes(8));
	$plugin = $dir . '/plugins/flowview';
	$root   = dirname(__DIR__, 2);
	mkdir($plugin . '/cli', 0700, true);
	mkdir($dir . '/include', 0700);

	try {
		$id = FlowJobApi::submit($this->caller, $this->query)->id;
		$this->db->exec("VACUUM INTO '$dir/jobs.sqlite'");
		$this->db->exec("VACUUM information_schema INTO '$dir/catalog.sqlite'");
		copy($root . '/cli/api_job.php', $plugin . '/cli/api_job.php');
		symlink($root . '/includes', $plugin . '/includes');
		file_put_contents($dir . '/include/cli_check.php', <<<'BOOT'
<?php
function api_plugin_hook_function($name, $event = null) {}
function api_plugin_is_enabled($name) { return $name === 'flowview' && !in_array('--disabled', $GLOBALS['argv'], true); }
function read_config_option($name) { return 1; }
function db_fetch_cell_prepared($sql, $params) { return 1; }
function is_realm_allowed($realm, $user) { return $realm === 101 && $user === 25; }
function is_device_allowed($device, $user) { return $device === 42 && $user === 25; }
date_default_timezone_set('UTC');
BOOT);
		file_put_contents($plugin . '/setup.php', <<<'BOOT'
<?php
function flowview_connect($maxscale, $fatal) {
	global $flowview_cnn;
	if (in_array('--offline', $GLOBALS['argv'], true)) {
		return false;
	}
	$flowview_cnn = new PDO('sqlite:jobs.sqlite');
	$flowview_cnn->sqliteCreateFunction('DATABASE', static fn () => 'flow');
	$flowview_cnn->exec("ATTACH DATABASE 'catalog.sqlite' AS information_schema");
	return $flowview_cnn;
}
BOOT);
		$queue = new PDO('sqlite:' . $dir . '/jobs.sqlite');

		foreach (['--disabled', '--offline'] as $failure) {
			$process = proc_open([PHP_BINARY, $plugin . '/cli/api_job.php', $failure], [], $pipes);
			expect(proc_close($process))->toBe(1)
				->and($queue->query('SELECT status FROM plugin_flowview_api_jobs')->fetchColumn())->toBe('queued');
		}

		$process = proc_open([PHP_BINARY, $plugin . '/cli/api_job.php'], [], $pipes);
		expect(proc_close($process))->toBe(0);
		$GLOBALS['flowview_cnn'] = new PDO('sqlite:' . $dir . '/jobs.sqlite');
		expect(FlowJobApi::results($this->caller, $id)['rows'])->toHaveCount(2);
	} finally {
		foreach ([$plugin . '/includes', $plugin . '/setup.php', $plugin . '/cli/api_job.php',
			$dir . '/jobs.sqlite', $dir . '/catalog.sqlite', $dir . '/include/cli_check.php'] as $file) {
			if (file_exists($file) || is_link($file)) {
				unlink($file);
			}
		}

		foreach ([$dir . '/include', $plugin . '/cli', $plugin, $dir . '/plugins', $dir] as $folder) {
			rmdir($folder);
		}
	}
});

it('intersects saved filters, CIDR, ports and protocol lists and rejects stale results', function () {
	$ctx      = $this->caller;
	$selector = ['device_id' => 42];
	$filters  = ['source_ip' => ['192.0.2.0/24', '2001:db8::/32'], 'destination_port' => 443, 'protocol' => [6, 17]];
	$id       = FlowFilterApi::create($ctx, $selector, 'TLS', $filters);
	$saved    = FlowFilterApi::get($ctx, $selector, $id);
	$query    = $this->query + ['filter_id' => $id, 'filters' => ['source_ip'=>'192.0.2.3']];
	$job      = FlowJobApi::submit($ctx, $query);
	FlowJobApi::work();
	expect(FlowJobApi::results($ctx, $job->id)['rows'])->toHaveCount(1)
		->and(FlowQueryApi::run($ctx, ['filters'=>['protocol'=>17]] + $query)['rows'])->toBe([])
		->and(FlowFilterApi::update($ctx, $selector, $id, $saved['revision'], 'HTTPS', $filters))->toBe($id)
		->and(fn () => FlowJobApi::results($ctx, $job->id))->toThrow(RuntimeException::class, 'STALE_FILTER')
		->and(fn () => FlowFilterApi::update($ctx, $selector, $id, $saved['revision'], 'old', []))->toThrow(RuntimeException::class, 'STALE_FILTER');
	$this->db->exec('UPDATE plugin_flowview_queries SET template_id = 0');
	expect(FlowQueryApi::run($ctx, $query)['rows'][0]['bytes'])->toBe('12');
	$this->db->exec("UPDATE plugin_flowview_queries SET sourceport = '-443'");
	expect(fn () => FlowFilterApi::get($ctx, $selector, $id))->toThrow(RuntimeException::class,'UNSUPPORTED_FILTER');
	$this->db->exec("UPDATE plugin_flowview_queries SET tcpflags = '4'");
	expect(fn () => FlowFilterApi::get($ctx, $selector, $id))->toThrow(RuntimeException::class,'UNSUPPORTED_FILTER');
});

it('guards filter edits, selector ownership and field sizes', function () {
	$c = $this->caller;
	$q = $this->query;

	foreach ([['protocol'=>999], ['source_ip'=>'::/130'], ['source_ip'=>'no'], ['unknown'=>1], ['protocol'=>[]]] as $fields) {
		expect(fn () => FlowFilterApi::validate($fields))->toThrow(InvalidArgumentException::class);
	}

	$this->db->beginTransaction();
	expect(fn () => FlowFilterApi::update($c,$q,1,'x','a',[]))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	$this->db->rollBack();
	expect(fn () => FlowFilterApi::get($c,$q,66))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(fn () => FlowFilterApi::update($c,$q,0,'','a',[]))->toThrow(InvalidArgumentException::class)
		->and(fn () => FlowFilterApi::create($c,$q,'a',['source_as'=>range(1000,1020)]))->toThrow(InvalidArgumentException::class)
		->and(fn () => FlowFilterApi::create($c,$q,'',[]))->toThrow(InvalidArgumentException::class);
	$GLOBALS['__test_user_realms'] = [];
	expect(fn () => FlowFilterApi::create($c,$q,'a',[]))->toThrow(RuntimeException::class,'FORBIDDEN');
});

it('buckets by end time, computes rates and keeps conversation directions separate', function () {
	$q    = ['group_by'=>'protocol'] + $this->query;
	$page = FlowAggregationApi::timeSeries($this->caller,$q,1800);
	expect(array_column($page['rows'],'bytes'))->toBe(['8', '16'])
		->and($page['rows'][1]['bits_per_second'])->toBe(128 / 1800);
	$this->db->exec("INSERT INTO plugin_flowview_raw_197000001 (listener_id,ex_addr,src_if,dst_if,end_time,src_addr,dst_addr,bytes,packets,sampling_interval,engine_id,src_port,dst_port)
		VALUES (7,'192.0.2.1',3,4,'1970-01-01 01:02:00',X'C0000201',X'C0000203',30,3,1,0,443,123)");
	$row = FlowConversationApi::group($this->caller,$q)['rows'][0];
	expect($row)->toMatchArray(['a'=>'192.0.2.1', 'b'=>'192.0.2.3', 'port_a'=>443, 'port_b'=>123, 'a_to_b'=>'30', 'b_to_a'=>'12']);
});

it('distinguishes missing coverage from a quiet baseline and enriches only permitted streams', function () {
	$c = $this->caller;
	$q = ['since'=>3600] + $this->query;
	$this->db->exec("CREATE TABLE plugin_flowview_applications (id INT, namespace TEXT, app_key TEXT, name TEXT);
		INSERT INTO plugin_flowview_applications VALUES (7,'nbar','12','TLS');
		CREATE TABLE parallel_database_query (id INT, user_id INT,status TEXT,total_shards INT,finished_shards INT,cached_shards INT,created TEXT,time_to_live INT);
		INSERT INTO parallel_database_query VALUES (1,25,'done',2,2,1,CURRENT_TIMESTAMP,500);
		CREATE TABLE plugin_flowview_materialize_queue(query_id INT,status TEXT,requested INT,started INT,finished INT,requested_by INT)");
	expect(FlowBaselineApi::compare($c,$q,1)['delta_bytes'])->toBe(8.0)
		->and(fn () => FlowBaselineApi::compare($c,$q,0))->toThrow(InvalidArgumentException::class)
		->and(FlowStorageApi::get($c,$q)['cache'][0]['fresh'])->toBeTrue()
		->and(FlowApplicationApi::resolve($c,$q,7)['classification']['name'])->toBe('TLS')
		->and(FlowApplicationApi::resolve($c,$q,8)['known'])->toBeFalse()
		->and(FlowGeoApi::lookup($c,$q,'198.51.100.90')['network'])->toBeNull()
		->and(fn () => FlowGeoApi::lookup($c,$q,'bad'))->toThrow(InvalidArgumentException::class);
	$this->db->exec('DELETE FROM information_schema.TABLES');
	expect(FlowBaselineApi::compare($c,$q,1)['status'])->toBe('insufficient_coverage');
});

it('resolves a data source without choosing among conflicting interface indexes',function () {
	$c = $this->caller;
	$q = $this->query;

	foreach ([[['idx'=>'3']], [['idx'=>4]], []] as $set) {
		plugin_test_queue_db_result('db_fetch_assoc_prepared',$set);
	}
	expect(FlowInterfaceApi::resolve($c,$q,7)['if_index'])->toBe(3)
		->and(fn () => FlowInterfaceApi::resolve($c,$q,7))->toThrow(RuntimeException::class,'AMBIGUOUS_INTERFACE')
		->and(fn () => FlowInterfaceApi::resolve($c,$q,7))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () => FlowInterfaceApi::resolve($c,['device_id'=>42]))->toThrow(InvalidArgumentException::class);
});

it('emits only observed state changes and returns replayable interval measurements', function () {
	$c     = $this->caller;
	$q     = $this->query;
	$scope = ['device_id'=>42];
	$prior = FlowCollectorApi::getHealth($c,$scope);
	$this->db->exec('UPDATE plugin_flowview_device_streams SET last_packet=CURRENT_TIMESTAMP');
	$now = FlowCollectorApi::observe($c,$scope,$prior);
	FlowCollectorApi::observe($c,$scope,$now);
	$this->db->exec("UPDATE plugin_flowview_device_streams SET last_packet='1970-01-01 00:20:00'");
	FlowCollectorApi::observe($c,$scope,$now);
	expect(array_column($GLOBALS['flowview_test_events'],0))->toBe(['flowview_exporter_online', 'flowview_exporter_offline', 'flowview_collection_gap'])
		->and(FlowCollectorApi::sample($c,$q,'traffic_volume')['value'])->toBe('24')
		->and(FlowCollectorApi::sample($c,$q,'conversations')['value'])->toBe(2)
		->and(FlowCollectorApi::sample($c,$q,'collection_gap')['value'])->toBe(1)
		->and(FlowCollectorApi::sample($c,$q,'exporter_silence')['value'])->toBe(4200)
		->and(fn () => FlowCollectorApi::sample($c,$q,'bad'))->toThrow(InvalidArgumentException::class);
});

it('counts new endpoint pairs only across two complete matching windows',function () {
	$c       = $this->caller;
	$q       = ['since'=>3600, 'until'=>5400] + $this->query;
	$current = FlowCollectorApi::sample($c,$q,'new_conversations');
	expect($current['value'])->toBe(1)
		->and(FlowCollectorApi::sample($c,$q,'new_conversations'))->toBe($current)
		->and(FlowCollectorApi::sample($c,$this->query,'new_conversations')['value'])->toBeNull();
	$this->db->exec("UPDATE plugin_flowview_raw_197000001 SET src_port=124 WHERE src_addr=X'C0000203'");
	expect(FlowCollectorApi::sample($c,$q,'new_conversations')['value'])->toBe(2);
	$this->db->exec("DELETE FROM information_schema.TABLES WHERE TABLE_NAME='plugin_flowview_raw_197000000'");
	expect(FlowCollectorApi::sample($c,$q,'new_conversations')['value'])->toBeNull()
		->and(FlowCollectorApi::sample($c,$q,'conversations')['value'])->toBe(2);
});

it('keeps scoped samples distinct even when their time and device match',function () {
	$c        = $this->caller;
	$q        = $this->query;
	$plain    = FlowCollectorApi::sample($c,$q,'traffic_volume');
	$filtered = FlowCollectorApi::sample($c,$q + ['filters'=>['protocol'=>6]],'traffic_volume');
	$id       = FlowFilterApi::create($c,$q,'subset',['protocol'=>6]);
	$saved    = FlowCollectorApi::sample($c,$q + ['filter_id'=>$id, 'engine_id'=>0],'traffic_volume');
	expect($plain['value'])->toBe($filtered['value'])->and($saved['value'])->toBe($plain['value'])
		->and($plain['sample_id'])->not->toBe($filtered['sample_id'])
		->and($filtered['sample_id'])->not->toBe($saved['sample_id'])
		->and($saved['dimensions']['engine_id'])->toBe(0)
		->and($saved['dimensions']['filter_id'])->toBe($id);
});
