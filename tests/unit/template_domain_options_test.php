<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Templates kept per exporter, observation domain and template id (#338),
 * the options records of exporters (#339), and the shell commands built for
 * the legacy flow-tools import and the parallel query runner (#249).
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
});

beforeEach(function () {
	plugin_test_reset();

	$GLOBALS['allfields'] = [
		1   => ['name' => 'octetDeltaCount',        'pack' => 'unsigned64'],
		8   => ['name' => 'sourceIPv4Address',      'pack' => 'ipv4Address'],
		10  => ['name' => 'ingressInterface',       'pack' => 'unsigned32'],
		12  => ['name' => 'destinationIPv4Address', 'pack' => 'ipv4Address'],
		14  => ['name' => 'egressInterface',        'pack' => 'unsigned32'],
		34  => ['name' => 'samplingInterval',       'pack' => 'unsigned32'],
		35  => ['name' => 'samplingAlgorithm',      'pack' => 'unsigned8'],
		48  => ['name' => 'samplerId',              'pack' => 'unsigned8'],
		49  => ['name' => 'samplerMode',            'pack' => 'unsigned8'],
		50  => ['name' => 'samplerRandomInterval',  'pack' => 'unsigned32'],
		82  => ['name' => 'interfaceName',          'pack' => 'string'],
		83  => ['name' => 'interfaceDescription',   'pack' => 'string'],
		95  => ['name' => 'applicationId',          'pack' => 'octetArray'],
		96  => ['name' => 'applicationName',        'pack' => 'string'],
		302 => ['name' => 'selectorId',             'pack' => 'unsigned64'],
		304 => ['name' => 'selectorAlgorithm',      'pack' => 'unsigned16'],
		305 => ['name' => 'samplingPacketInterval', 'pack' => 'unsigned32'],
		306 => ['name' => 'samplingPacketSpace',    'pack' => 'unsigned32'],
	];
});

/**
 * Fields as flowview_parse_template_set() describes them, by key.
 */
function fv_test_fields(array $keys): array {
	return array_map(fn ($key) => ['key' => $key, 'field_id' => is_int($key) ? $key : 0], $keys);
}

describe('templates keyed by exporter and observation domain (#338)', function () {
	it('keys templates by the exporter and its domain, and splits the key again', function () {
		expect(flowview_template_key('192.0.2.1', 7))->toBe('192.0.2.1/7')
			->and(flowview_template_key_parts('192.0.2.1/7'))->toBe(['192.0.2.1', 7])
			->and(flowview_template_key_parts(flowview_template_key('2001:db8::1', 4294967295)))->toBe(['2001:db8::1', 4294967295])
			->and(flowview_template_key_parts('192.0.2.1'))->toBe(['192.0.2.1', 0]);
	});

	it('creates the templates table keyed by domain, and the tables of the options data', function () {
		expect(flowview_template_tables_create())->toBeTrue();

		$sql = array_column(plugin_test_db_calls('db_execute', 'CREATE TABLE IF NOT EXISTS'), 'sql');

		expect($sql)->toHaveCount(3)
			->and($sql[0])->toContain('`plugin_flowview_device_templates`')
			->and($sql[0])->toContain('options tinyint unsigned')
			->and($sql[0])->toContain('PRIMARY KEY (device_id, ex_addr, domain_id, template_id)')
			->and($sql[1])->toContain('PRIMARY KEY (device_id, ex_addr, domain_id, selector_id)')
			->and($sql[2])->toContain('PRIMARY KEY (device_id, ex_addr, domain_id, if_index)');

		plugin_test_reset();
		plugin_test_queue_db_result('db_execute', false);

		expect(flowview_template_tables_create())->toBeFalse();
	});

	it('replaces a templates table without the domain or options columns, and leaves a current one', function () {
		// the table exists
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_columns']['plugin_flowview_device_templates'] = ['has_app' => true];

		expect(flowview_template_schema_upgrade())->toBeTrue()
			->and(array_column(plugin_test_db_calls('db_execute', 'DROP TABLE'), 'sql'))->toBe(['DROP TABLE plugin_flowview_device_templates'])
			->and(plugin_test_db_calls('db_execute', 'CREATE TABLE'))->toHaveCount(3);

		// one with only the domain still lacks the options column
		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_columns']['plugin_flowview_device_templates'] = ['domain_id' => true];

		expect(flowview_template_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'DROP TABLE'))->toHaveCount(1);

		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_columns']['plugin_flowview_device_templates'] = ['domain_id' => true, 'options' => true];

		expect(flowview_template_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'DROP TABLE'))->toBeEmpty();

		// not there yet: created
		plugin_test_reset();

		expect(flowview_template_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'DROP TABLE'))->toBeEmpty()
			->and(plugin_test_db_calls('db_execute', 'CREATE TABLE'))->toHaveCount(3);

		// a failed drop runs the upgrade again
		plugin_test_reset();
		plugin_test_queue_db_result('db_fetch_cell', 1);
		$GLOBALS['__test_fail_sql'] = ['DROP TABLE plugin_flowview_device_templates'];

		expect(flowview_template_schema_upgrade())->toBeFalse()
			->and(plugin_test_db_calls('db_execute', 'CREATE TABLE'))->toBeEmpty();
	});

	it('records a template under its domain, once until it changes or is touched', function () {
		$GLOBALS['__test_columns']['plugin_flowview_device_templates'] = ['domain_id' => true, 'has_app' => true, 'options' => true];
		flowview_template_columns(true);

		$fields = [['key' => 8, 'field_id' => 8, 'length' => 4]];

		expect(flowview_template_record(3, '192.0.2.1', 5, 256, $fields, true, false, false))->toBeTrue();

		$call = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_device_templates')[0];

		expect($call['sql'])->toContain('(device_id, ex_addr, domain_id, template_id, supported, has_app, options, column_spec)')
			->and($call['sql'])->toContain('ON DUPLICATE KEY UPDATE supported = VALUES(supported), has_app = VALUES(has_app), options = VALUES(options), column_spec = VALUES(column_spec), last_updated = NOW()')
			->and($call['params'])->toBe([3, '192.0.2.1', 5, 256, 1, 0, 0, json_encode($fields)]);

		// resent unchanged: nothing written
		expect(flowview_template_record(3, '192.0.2.1', 5, 256, $fields, true, false, false))->toBeFalse()
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO'))->toHaveCount(1);

		// the same template id in another domain is its own template
		expect(flowview_template_record(3, '192.0.2.1', 6, 256, $fields, true, false, false))->toBeTrue()
			// the periodic refresh writes it anyway
			->and(flowview_template_record(3, '192.0.2.1', 5, 256, $fields, true, false, false, true))->toBeTrue()
			// and so does a change
			->and(flowview_template_record(3, '192.0.2.1', 5, 256, $fields, false, false, true))->toBeTrue()
			->and(plugin_test_db_calls('db_execute_prepared', 'INSERT INTO'))->toHaveCount(4);
	});

	it('remembers what it wrote for the templates written most recently only', function () {
		$GLOBALS['__test_columns']['plugin_flowview_device_templates'] = ['domain_id' => true, 'has_app' => true, 'options' => true];
		flowview_template_columns(true);

		$fields = [['key' => 8, 'field_id' => 8, 'length' => 4]];

		for ($domain = 0; $domain <= FLOWVIEW_TEMPLATE_RECORD_STATE; $domain++) {
			flowview_template_record(4, '192.0.2.9', $domain, 256, $fields, true, false, false);
		}

		// the first domain was forgotten when the last was written, so it is written again
		expect(flowview_template_record(4, '192.0.2.9', FLOWVIEW_TEMPLATE_RECORD_STATE, 256, $fields, true, false, false))->toBeFalse()
			->and(flowview_template_record(4, '192.0.2.9', 0, 256, $fields, true, false, false))->toBeTrue();
	});

	it('records a template without the columns an older table lacks', function () {
		$GLOBALS['__test_columns']['plugin_flowview_device_templates'] = [];
		flowview_template_columns(true);

		flowview_template_record(4, '192.0.2.9', 1, 300, [], true, true, true);

		$call = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_device_templates')[0];

		expect($call['sql'])->toContain('(device_id, ex_addr, template_id, supported, column_spec)')
			->and($call['sql'])->not->toContain('domain_id')
			->and($call['params'])->toBe([4, '192.0.2.9', 300, 1, '[]']);

		// a running listener reads the columns again once the upgrade adds them
		$GLOBALS['__test_columns']['plugin_flowview_device_templates'] = ['domain_id' => true, 'has_app' => true, 'options' => true];

		expect(flowview_template_columns())->toBe(['domain_id' => false, 'has_app' => false, 'options' => false])
			->and(flowview_template_columns(true))->toBe(['domain_id' => true, 'has_app' => true, 'options' => true]);
	});
});

describe('options records (#339)', function () {
	it('tells what an options template describes', function () {
		expect(flowview_options_template_kinds(fv_test_fields([95, 96])))->toBe(['application'])
			->and(flowview_options_template_kinds(fv_test_fields(['scope:1', 96])))->toBe(['application'])
			->and(flowview_options_template_kinds(fv_test_fields([302, 305, 306])))->toBe(['sampling'])
			->and(flowview_options_template_kinds(fv_test_fields(['scope:1', 48, 49, 50])))->toBe(['sampling'])
			->and(flowview_options_template_kinds(fv_test_fields(['scope:2', 82, 83])))->toBe(['interface'])
			->and(flowview_options_template_kinds(fv_test_fields([10, 82, 34])))->toBe(['sampling', 'interface'])
			// a name without the interface it belongs to says nothing
			->and(flowview_options_template_kinds(fv_test_fields([82, 83])))->toBe([])
			->and(flowview_options_template_kinds(fv_test_fields([144, 149])))->toBe([]);
	});

	it('reads numbers as integers, as v9 digits, or as the bytes of a scope', function () {
		expect(flowview_options_number(7))->toBe(7)
			->and(flowview_options_number('12'))->toBe(12)
			->and(flowview_options_number('abc'))->toBeNull()
			->and(flowview_options_number(null))->toBeNull()
			->and(flowview_options_number("\x00\x00\x01\x02", true))->toBe(258)
			->and(flowview_options_number('', true))->toBeNull()
			->and(flowview_options_number(5, true))->toBeNull()
			->and(flowview_options_number(str_repeat("\x01", 9), true))->toBeNull();
	});

	it('reads the sampling rate of IPFIX, NetFlow v9 samplers and the sampling interval', function () {
		// 1 packet sampled out of every 100
		expect(flowview_options_sampling([302 => 9, 304 => 1, 305 => 1, 306 => 99]))->toBe(['selector' => 9, 'interval' => 100, 'algorithm' => 1])
			->and(flowview_options_sampling(['scope:1' => "\0\0\0\1", 48 => '3', 49 => '2', 50 => 1000]))->toBe(['selector' => 3, 'interval' => 1000, 'algorithm' => 2])
			->and(flowview_options_sampling([34 => 512, 35 => '1']))->toBe(['selector' => 0, 'interval' => 512, 'algorithm' => 1])
			->and(flowview_options_sampling([305 => 4]))->toBe(['selector' => 0, 'interval' => 1, 'algorithm' => 0])
			->and(flowview_options_sampling([34 => 0, 50 => 0, 305 => 0]))->toBeNull()
			->and(flowview_options_sampling([82 => 'Gi0/1']))->toBeNull();
	});

	it('reads the interface name of an ingress or egress interface, or of a v9 interface scope', function () {
		expect(flowview_options_interface([10 => 3, 82 => 'Gi0/3', 83 => ' Uplink ']))->toBe(['index' => 3, 'name' => 'Gi0/3', 'descr' => 'Uplink'])
			->and(flowview_options_interface([14 => 4, 83 => 'Core']))->toBe(['index' => 4, 'name' => '', 'descr' => 'Core'])
			->and(flowview_options_interface(['scope:2' => "\0\0\0\x05", 82 => 'Te1/1']))->toBe(['index' => 5, 'name' => 'Te1/1', 'descr' => ''])
			->and(flowview_options_interface([10 => 3]))->toBeNull()
			->and(flowview_options_interface([82 => 'Gi0/3']))->toBeNull()
			->and(mb_strlen(flowview_options_interface([10 => 1, 82 => str_repeat('x', 80), 83 => str_repeat('y', 300)])['name']))->toBe(64);
	});

	it('learns sampling and interface names from parsed v9 and IPFIX options records', function () {
		// NetFlow v9 options template 300: scope interface (2) of 4 bytes, interfaceName and interfaceDescription
		$body     = pack('nnn', 300, 4, 8) . pack('nn', 2, 4) . pack('nnnn', 82, 16, 83, 16);
		$template = pack('nn', 1, 4 + strlen($body)) . $body;
		$parsed   = flowview_parse_template_set($template, 4, strlen($template), 9, true);

		expect(flowview_options_template_kinds($parsed[0]['fields']))->toBe(['interface']);

		$record  = pack('N', 7) . str_pad('Gi0/7', 16, "\0") . str_pad('To core', 16, "\0");
		$set     = pack('nn', 300, 4 + strlen($record)) . $record;
		$records = flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 9);

		expect(flowview_options_interface($records[0]))->toBe(['index' => 7, 'name' => 'Gi0/7', 'descr' => 'To core']);

		// IPFIX options template 400, scoped on selectorId, with 1 out of 1000 packets sampled
		$body     = pack('nnn', 400, 4, 1) . pack('nnnnnnnn', 302, 8, 304, 2, 305, 4, 306, 4);
		$template = pack('nn', 3, 4 + strlen($body)) . $body;
		$parsed   = flowview_parse_template_set($template, 4, strlen($template), 10, true);

		$record  = pack('J', 11) . pack('nNN', 1, 1, 999);
		$set     = pack('nn', 400, 4 + strlen($record)) . $record;
		$records = flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 10);

		expect(flowview_options_template_kinds($parsed[0]['fields']))->toBe(['sampling'])
			->and(flowview_options_sampling($records[0]))->toBe(['selector' => 11, 'interval' => 1000, 'algorithm' => 1]);
	});

	it('writes what it learns, again only when it changes or once an hour', function () {
		$record = [302 => 1, 305 => 1, 306 => 63, 10 => 2, 82 => 'eth2', 83 => 'LAN'];

		expect(flowview_options_learn_record(8, '198.51.100.1', 256, $record, 1000))->toBe(['sampling', 'interface']);

		$sampling  = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_exporter_sampling')[0];
		$interface = plugin_test_db_calls('db_execute_prepared', 'INSERT INTO plugin_flowview_exporter_interfaces')[0];

		expect($sampling['params'])->toBe([8, '198.51.100.1', 256, 1, 64, 0])
			->and($interface['params'])->toBe([8, '198.51.100.1', 256, 2, 'eth2', 'LAN']);

		expect(flowview_options_learn_record(8, '198.51.100.1', 256, $record, 1100))->toBe([])
			->and(flowview_options_learn_record(8, '198.51.100.1', 256, $record, 1000 + 3600))->toBe(['sampling', 'interface'])
			->and(flowview_options_learn_record(8, '198.51.100.1', 256, [10 => 2, 82 => 'eth2', 83 => 'WAN'], 4700))->toBe(['interface'])
			// another domain of the exporter is its own
			->and(flowview_options_learn_record(8, '198.51.100.1', 257, $record, 4700))->toBe(['sampling', 'interface'])
			->and(flowview_options_learn_record(8, '198.51.100.1', 256, [144 => 1], 4700))->toBe([]);
	});
});

describe('shell commands (#249)', function () {
	it('escapes the flow-export program and the flow file', function () {
		$command = flowview_flow_export_command('/usr/bin/flow-export', "/var/flows/ft-v05.2026-12-06; rm -rf '");

		expect($command)->toStartWith("'/usr/bin/flow-export' -f2 -mUNIX_SECS,")
			->and($command)->toEndWith(" < '/var/flows/ft-v05.2026-12-06; rm -rf '\\'''" . ' 2> /dev/null')
			// a program path with a space stays one word
			->and(flowview_flow_export_command('/opt/flow tools;id/flow-export', 'f'))->toStartWith("'/opt/flow tools;id/flow-export' ");
	});

	it('launches the runner of a pending query through the escaped command', function () {
		$GLOBALS['__test_config']['flowview_parallel_runlimit'] = 60;
		$GLOBALS['__test_config']['path_php_binary']            = '/usr/bin/php';

		// pending, then complete, then its results
		plugin_test_queue_db_result('db_fetch_cell_prepared', '1');
		plugin_test_queue_db_result('db_fetch_cell', '0');
		plugin_test_queue_db_result('db_fetch_cell_prepared', '[]');

		parallel_database_query_run(array(5));

		expect($GLOBALS['__test_exec'])->toHaveCount(1)
			->and($GLOBALS['__test_exec'][0][0])->toBe('/usr/bin/php')
			->and($GLOBALS['__test_exec'][0][1])->toEndWith("/plugins/flowview/flowview_runner.php' --query-id=5");
	});

	it('imports a flow-tools file whose name the shell would otherwise split', function () {
		$dir = sys_get_temp_dir() . '/fv-flowtools-' . getmypid();

		@mkdir($dir);

		// a flow-export that keeps what it was given on its standard input
		file_put_contents("$dir/flow-export", "#!/bin/sh\ncat > \"\$(dirname \"\$0\")/seen\"\n");
		chmod("$dir/flow-export", 0700);

		$file = "$dir/ft-v05 it's; here";

		file_put_contents($file, "# no flows\n");

		$GLOBALS['__test_config']['path_flowtools'] = $dir;

		flowview_load_flow_file_into_database($file, 1);

		expect(file_get_contents("$dir/seen"))->toBe("# no flows\n");

		array_map('unlink', glob("$dir/*") ?: []);
		rmdir($dir);
	});

	it('escapes the runner script and passes its ids as numbers', function () {
		expect(flowview_runner_arguments('/var/www/html/cacti', 12))->toBe("'/var/www/html/cacti/plugins/flowview/flowview_runner.php' --query-id=12")
			->and(flowview_runner_arguments("/srv/cacti's", 12, 3, true))->toBe("'/srv/cacti'\\''s/plugins/flowview/flowview_runner.php' --query-id=12 --shard-id=3 --debug")
			->and(flowview_runner_arguments('/c', 1, 0))->toBe("'/c/plugins/flowview/flowview_runner.php' --query-id=1 --shard-id=0");
	});
});
