<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Interface names and utilisation (includes/interfaces.php): matching a
 * Stream to a Cacti Device, reading its interface data query, the names an
 * exporter sent itself, reports that span several exporters, and the hooks
 * of the report table, its chart and the Filter page.  The database is the
 * unit bootstrap's fake, whose results are queued per kind of call.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../setup.php';

	if (!function_exists('cacti_session_close')) { function cacti_session_close(): void {} }
	if (!function_exists('number_format_i18n'))  { function number_format_i18n(mixed $number, int $decimals = 0): string { return number_format((float) $number, $decimals); } }
});

beforeEach(function () {
	plugin_test_reset();
	flowview_interfaces_reset();
	unset($GLOBALS['flowview_fresh_requests'], $GLOBALS['flowview_partition_allowlist'], $GLOBALS['flowview_error_reported']);
});

afterEach(function () {
	flowview_interfaces_reset();
});

/* a Device's interface data query rows, as host_snmp_cache holds them */
function plugin_test_if_snmp_rows(array $interfaces, int $query_id = 1): array {
	$rows = [];

	foreach ($interfaces as $index => $fields) {
		foreach ($fields as $field => $value) {
			$rows[] = ['snmp_query_id' => $query_id, 'field_name' => $field, 'field_value' => $value, 'snmp_index' => (string) $index];
		}
	}

	return $rows;
}

/* prime the request cache, so a test runs without any lookup */
function plugin_test_if_seed(array $streams, array $host_for, array $snmp, bool $learned = false): void {
	$GLOBALS['flowview_if_cache']['streams']   = $streams;
	$GLOBALS['flowview_if_cache']['host_for']  = $host_for;
	$GLOBALS['flowview_if_cache']['snmp']      = $snmp;
	$GLOBALS['flowview_if_cache']['has_learn'] = $learned;
}

function plugin_test_if(string $name, string $alias = '', int $speed = 0, string $descr = ''): array {
	return ['name' => $name, 'alias' => $alias, 'descr' => $descr, 'speed' => $speed];
}

describe('matching a Stream to a Cacti Device', function () {
	it('takes the Device chosen for the Stream before any match', function () {
		$GLOBALS['__test_columns']['plugin_flowview_device_streams']['host_id'] = true;

		plugin_test_queue_db_result('db_fetch_assoc', [['device_id' => 1, 'ex_addr' => '192.0.2.1', 'host_id' => 7]]);

		expect(flowview_if_host_for_exporter('192.0.2.1'))->toBe(7)
			->and(plugin_test_db_calls('db_fetch_assoc', 'host_id'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'FROM host'))->toBe([]);
	});

	it('reads the Streams without host_id before the upgrade adds it', function () {
		plugin_test_queue_db_result('db_fetch_assoc', [['device_id' => 1, 'ex_addr' => '192.0.2.1', 'host_id' => 0]]);

		expect(flowview_if_streams())->toBe([['device_id' => 1, 'ex_addr' => '192.0.2.1', 'host_id' => 0]])
			->and($GLOBALS['__test_db_calls'][0]['sql'])->toContain('0 AS host_id');
	});

	it('matches a hostname that is the address first, once a request', function () {
		plugin_test_queue_db_result('db_fetch_cell_prepared', '5');

		expect(flowview_if_host_for_exporter('192.0.2.1'))->toBe(5)
			->and(flowview_if_host_for_exporter('192.0.2.1'))->toBe(5)
			->and(plugin_test_db_calls('db_fetch_cell_prepared', 'WHERE hostname = ?'))->toHaveCount(1)
			->and(plugin_test_db_calls('db_fetch_assoc', 'FROM host'))->toBe([]);
	});

	it('matches a hostname that is the same address written another way', function () {
		plugin_test_queue_db_result('db_fetch_assoc', []);
		plugin_test_queue_db_result('db_fetch_assoc', [
			['id' => 2, 'hostname' => 'tcp:192.0.2.8:161'],
			['id' => 3, 'hostname' => 'udp6:[2001:0db8:0:0:0:0:0:1]:161'],
		]);

		expect(flowview_if_host_for_exporter('2001:db8::1'))->toBe(3)
			->and($GLOBALS['flowview_if_cache']['dns'])->toBe([]);
	});

	it('resolves the hostnames that are not addresses only after the addresses', function () {
		$GLOBALS['flowview_if_cache']['dns']['router.example'] = ['192.0.2.9'];

		plugin_test_queue_db_result('db_fetch_assoc', []);
		plugin_test_queue_db_result('db_fetch_assoc', [
			['id' => 4, 'hostname' => 'router.example'],
			['id' => 6, 'hostname' => ''],
		]);

		expect(flowview_if_host_for_exporter('192.0.2.9'))->toBe(4);
	});

	it('finds no Device for an address no hostname is or resolves to', function () {
		$GLOBALS['flowview_if_cache']['dns']['other.example'] = [];

		plugin_test_queue_db_result('db_fetch_assoc', []);
		plugin_test_queue_db_result('db_fetch_assoc', [['id' => 4, 'hostname' => 'other.example']]);

		expect(flowview_if_host_for_exporter('192.0.2.9'))->toBe(0)
			->and(flowview_if_host_for_exporter('not-an-address'))->toBe(0);
	});

	it('resolves a hostname in DNS once, and no more than the limit a request', function () {
		expect(flowview_if_resolve_name('localhost'))->toContain('127.0.0.1')
			->and($GLOBALS['flowview_if_cache']['dns_count'])->toBe(1)
			->and(flowview_if_resolve_name('localhost'))->toContain('127.0.0.1')
			->and($GLOBALS['flowview_if_cache']['dns_count'])->toBe(1);

		$GLOBALS['flowview_if_cache']['dns_count'] = FLOWVIEW_IF_DNS_LIMIT;

		expect(flowview_if_resolve_name('elsewhere.example'))->toBe([])
			->and($GLOBALS['flowview_if_cache']['dns'])->not->toHaveKey('elsewhere.example');
	});

	it('takes the address out of a Device hostname', function (string $hostname, string $address) {
		expect(flowview_if_host_address($hostname))->toBe($address);
	})->with([
		['192.0.2.1', '192.0.2.1'],
		['udp:192.0.2.1:161', '192.0.2.1'],
		['TCP6:[2001:db8::1]', '2001:db8::1'],
		['router.example:1161', 'router.example'],
		['2001:db8::1', '2001:db8::1'],
	]);
});

describe('reading the interface data query', function () {
	it('takes the speed from ifHighSpeed, else ifSpeed, and skips what is not an ifIndex', function () {
		$rows = array_merge(plugin_test_if_snmp_rows([
			1   => ['ifIndex' => '1', 'ifName' => 'Gi0/1', 'ifAlias' => 'Uplink', 'ifDescr' => 'GigabitEthernet0/1', 'ifHighSpeed' => '10000', 'ifSpeed' => '4294967295'],
			2   => ['ifName' => 'Gi0/2', 'ifSpeed' => '100000000'],
			3   => ['ifName' => 'Lo0', 'ifHighSpeed' => '0', 'ifSpeed' => ''],
			'x' => ['ifName' => 'bogus'],
		]), plugin_test_if_snmp_rows([2 => ['ifName' => 'other query']], 9));

		expect(flowview_if_parse_snmp_cache($rows))->toBe([
			1 => ['name' => 'Gi0/1', 'alias' => 'Uplink', 'descr' => 'GigabitEthernet0/1', 'speed' => 10000000000],
			2 => ['name' => 'Gi0/2', 'alias' => '', 'descr' => '', 'speed' => 100000000],
			3 => ['name' => 'Lo0', 'alias' => '', 'descr' => '', 'speed' => 0],
		]);
	});

	it('keys an interface by its ifIndex value rather than the snmp index', function () {
		expect(flowview_if_parse_snmp_cache(plugin_test_if_snmp_rows(['1.5' => ['ifIndex' => '5', 'ifName' => 'Te1/5']])))->toHaveKey(5);
	});

	it('reads a Device once a request with bound field names', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', plugin_test_if_snmp_rows([3 => ['ifName' => 'Gi0/3']]));

		flowview_if_snmp_interfaces(12);
		$interfaces = flowview_if_snmp_interfaces(12);
		$calls      = plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM host_snmp_cache');

		expect($interfaces[3]['name'])->toBe('Gi0/3')
			->and($calls)->toHaveCount(1)
			->and($calls[0]['params'])->toBe([12, 'ifIndex', 'ifName', 'ifAlias', 'ifDescr', 'ifHighSpeed', 'ifSpeed']);
	});
});

describe('the names an exporter sent itself', function () {
	it('names an interface Cacti does not know from the options records, keeping the speed Cacti has', function () {
		plugin_test_if_seed([], ['192.0.2.1' => 7], [7 => [4 => plugin_test_if('', '', 1000)]]);
		$GLOBALS['flowview_if_cache']['has_learn'] = null;

		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_exporter_interfaces');
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [
			['if_index' => 4, 'if_name' => 'old', 'if_descr' => ''],
			['if_index' => 4, 'if_name' => 'ge-0/0/4', 'if_descr' => 'ge-0/0/4 to core'],
		]);

		$info = flowview_if_exporter_interface('192.0.2.1', 4);

		expect($info)->toBe(['name' => 'ge-0/0/4', 'alias' => '', 'descr' => 'ge-0/0/4 to core', 'speed' => 1000])
			->and(flowview_if_exporter_interface('192.0.2.1', 4))->toBe($info)
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'FROM plugin_flowview_exporter_interfaces'))->toHaveCount(1)
			->and(flowview_if_exporter_interface('192.0.2.1', 5))->toBe(plugin_test_if(''));
	});

	it('uses the options records for an exporter with no Cacti Device', function () {
		plugin_test_if_seed([], ['192.0.2.2' => 0], [], true);
		$GLOBALS['flowview_if_cache']['learned']['192.0.2.2'] = [8 => plugin_test_if('eth8')];

		expect(flowview_if_label(flowview_if_exporter_interface('192.0.2.2', 8)))->toBe('eth8');
	});

	it('has no names when the table of the options records is not there', function () {
		plugin_test_if_seed([], ['192.0.2.2' => 0], []);
		$GLOBALS['flowview_if_cache']['has_learn'] = null;

		expect(flowview_if_learned_interfaces('192.0.2.2'))->toBe([])
			->and(flowview_if_label(flowview_if_exporter_interface('192.0.2.2', 8)))->toBe('')
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'plugin_flowview_exporter_interfaces'))->toBe([]);
	});
});

describe('labels', function () {
	it('formats the name of an interface', function (array $info, string $label) {
		expect(flowview_if_label($info))->toBe($label);
	})->with([
		'name and alias'      => [plugin_test_if('Gi0/1', 'Uplink'), 'Gi0/1 (Uplink)'],
		'alias is the name'   => [plugin_test_if('Gi0/1', 'Gi0/1'), 'Gi0/1'],
		'descr without name'  => [plugin_test_if('', '', 0, 'GigabitEthernet0/1'), 'GigabitEthernet0/1'],
		'alias alone'         => [plugin_test_if('', 'Uplink'), 'Uplink'],
		'nothing'             => [plugin_test_if(''), ''],
	]);

	it('escapes the name in the table and keeps the ifIndex', function () {
		expect(flowview_if_cell(['src_if' => 3, 'src_if_name' => '<b>Gi0/1</b> (A&B)'], 'src_if', 'left'))
			->toBe('<td class="left" title="ifIndex 3">&lt;b&gt;Gi0/1&lt;/b&gt; (A&amp;B) [3]</td>')
			->and(flowview_if_cell(['dst_if' => 4, 'dst_if_name' => ''], 'dst_if', 'right'))->toBe('<td class="right">4</td>')
			->and(flowview_if_cell(['dst_if' => 4], 'dst_if', 'right'))->toBe('<td class="right">4</td>');
	});

	it('labels the chart with the name and the ifIndex', function () {
		expect(flowview_if_chart_label(['src_if' => 3, 'src_if_name' => '<i>Gi0/1</i>'], 'src_if'))->toBe('iGi0/1/i [3]')
			->and(flowview_if_chart_label(['src_if' => 3], 'src_if'))->toBe('3')
			->and(flowview_if_chart_label(['protocol' => 6], 'protocol'))->toBe('6');
	});

	it('shows the utilisation column only when the report has it', function () {
		expect(flowview_if_utilisation_header(['bytes' => 1]))->toBe('')
			->and(flowview_if_utilisation_header(['utilisation' => null]))->toContain('>Utilisation</th>')
			->and(flowview_if_utilisation_cell(['bytes' => 1]))->toBe('')
			->and(flowview_if_utilisation_cell(['utilisation' => null]))->toBe('<td class="right">N/A</td>')
			->and(flowview_if_utilisation_cell(['utilisation' => 12.5]))->toBe('<td class="right">12.50 %</td>');
	});
});

describe('reports that span several exporters', function () {
	it('takes the exporters from the Stream, the Listener, or every Stream', function () {
		plugin_test_if_seed([
			['device_id' => 1, 'ex_addr' => '192.0.2.1', 'host_id' => 0],
			['device_id' => 1, 'ex_addr' => '192.0.2.2', 'host_id' => 0],
			['device_id' => 2, 'ex_addr' => '192.0.2.1', 'host_id' => 0],
			['device_id' => 2, 'ex_addr' => '192.0.2.3', 'host_id' => 0],
		], [], []);

		expect(flowview_if_report_exporters(['ex_addr' => '192.0.2.9', 'device_id' => 1]))->toBe(['192.0.2.9'])
			->and(flowview_if_report_exporters(['ex_addr' => '-1', 'device_id' => 1]))->toBe(['192.0.2.1', '192.0.2.2'])
			->and(flowview_if_report_exporters(['ex_addr' => '0', 'device_id' => 0]))->toBe(['192.0.2.1', '192.0.2.2', '192.0.2.3'])
			->and(flowview_if_report_exporters([]))->toBe(['192.0.2.1', '192.0.2.2', '192.0.2.3']);
	});

	it('looks up no exporter when there are too many of them', function () {
		$streams = [];

		for ($i = 1; $i <= FLOWVIEW_IF_EXPORTER_LIMIT + 1; $i++) {
			$streams[] = ['device_id' => 1, 'ex_addr' => "192.0.2.$i", 'host_id' => 0];
		}

		plugin_test_if_seed($streams, [], []);

		expect(flowview_if_report_exporters(['device_id' => 1]))->toBe([]);
	});

	it('names an index only when every exporter has the same name, with a speed for one exporter only', function () {
		plugin_test_if_seed([], ['192.0.2.1' => 1, '192.0.2.2' => 2, '192.0.2.3' => 3], [
			1 => [1 => plugin_test_if('Gi0/1', 'Uplink', 1000000000), 2 => plugin_test_if('Gi0/2')],
			2 => [1 => plugin_test_if('Gi0/1', 'Uplink', 1000000000), 2 => plugin_test_if('Te0/2')],
			3 => [],
		]);

		expect(flowview_if_resolve(['192.0.2.1'], 1))->toBe(['label' => 'Gi0/1 (Uplink)', 'speed' => 1000000000])
			->and(flowview_if_resolve(['192.0.2.1', '192.0.2.2'], 1))->toBe(['label' => 'Gi0/1 (Uplink)', 'speed' => 0])
			->and(flowview_if_resolve(['192.0.2.1', '192.0.2.2'], 2))->toBe(['label' => '', 'speed' => 0])
			->and(flowview_if_resolve(['192.0.2.1', '192.0.2.3'], 1))->toBe(['label' => '', 'speed' => 0]);
	});
});

describe('utilisation', function () {
	it('is the bits over the timespan as a share of the speed', function () {
		/* 450 MB in an hour on a 1 Gbps link is 1 %, 3600 seconds at 1 Mbps */
		expect(flowview_if_utilisation(450000000, 3600, 1000000000))->toBe(0.1)
			->and(flowview_if_utilisation('45000000000', 3600, 1000000000))->toBe(10.0)
			->and(flowview_if_utilisation(1, 3, 1000000))->toBe(0.0);
	});

	it('is not known without a timespan, a speed, or bytes', function () {
		expect(flowview_if_utilisation(1000, 0, 1000))->toBeNull()
			->and(flowview_if_utilisation(1000, -60, 1000))->toBeNull()
			->and(flowview_if_utilisation(1000, 60, 0))->toBeNull()
			->and(flowview_if_utilisation('n/a', 60, 1000))->toBeNull();
	});
});

describe('decorating the rows of a report', function () {
	it('leaves rows without interfaces, or without exporters, alone', function () {
		plugin_test_if_seed([], [], []);

		expect(flowview_interfaces_decorate(false, [], 60))->toBeFalse()
			->and(flowview_interfaces_decorate([], [], 60))->toBe([])
			->and(flowview_interfaces_decorate([['protocol' => 6]], ['ex_addr' => '192.0.2.1'], 60))->toBe([['protocol' => 6]])
			->and(flowview_interfaces_decorate([['src_if' => 1]], [], 60))->toBe([['src_if' => 1]]);
	});

	it('adds the names and the utilisation to every row of the Input Interface report', function () {
		plugin_test_if_seed([], ['192.0.2.1' => 1], [1 => [1 => plugin_test_if('Gi0/1', 'Uplink', 1000000)]]);

		$rows = flowview_interfaces_decorate([
			['src_if' => 1, 'bytes' => 45000000],
			['src_if' => 9, 'bytes' => 100],
		], ['ex_addr' => '192.0.2.1', 'statistics' => 17], 3600);

		expect($rows)->toBe([
			['src_if' => 1, 'bytes' => 45000000, 'src_if_name' => 'Gi0/1 (Uplink)', 'utilisation' => 10.0],
			['src_if' => 9, 'bytes' => 100, 'src_if_name' => '', 'utilisation' => null],
		]);
	});

	it('adds the names but no utilisation to the interface pairs report', function () {
		plugin_test_if_seed([], ['192.0.2.1' => 1], [1 => [1 => plugin_test_if('Gi0/1', '', 1000000), 2 => plugin_test_if('Gi0/2')]]);

		$rows = flowview_interfaces_decorate([['src_if' => 1, 'dst_if' => 2, 'bytes' => 1]], ['ex_addr' => '192.0.2.1', 'statistics' => 23], 60);

		expect($rows)->toBe([['src_if' => 1, 'dst_if' => 2, 'bytes' => 1, 'src_if_name' => 'Gi0/1', 'dst_if_name' => 'Gi0/2']]);
	});

	it('adds the utilisation even when the interface has a speed but no name', function () {
		plugin_test_if_seed([], ['192.0.2.1' => 1], [1 => [1 => plugin_test_if('', '', 1000)]]);

		$rows = flowview_interfaces_decorate([['dst_if' => 1, 'bytes' => 125]], ['ex_addr' => '192.0.2.1', 'statistics' => 18], 1);

		expect($rows)->toBe([['dst_if' => 1, 'bytes' => 125, 'utilisation' => 100.0]]);
	});

	it('adds nothing when no interface is known', function () {
		plugin_test_if_seed([], ['192.0.2.1' => 1], [1 => []]);

		expect(flowview_interfaces_decorate([['src_if' => 1, 'bytes' => 1]], ['ex_addr' => '192.0.2.1', 'statistics' => 17], 60))
			->toBe([['src_if' => 1, 'bytes' => 1]]);
	});
});

describe('the report hook', function () {
	/* runs a statistical report of one Stream through run_flow_query() without the parallel query */
	function plugin_test_if_run_report(int $statistics, array $row): array {
		$GLOBALS['__test_config']['flowview_parallel_threads'] = 1;
		$GLOBALS['flowview_partition_bounds']['plugin_flowview_raw_2024001'] = ['bounds' => ['min_date' => '2024-01-02 00:00:00', 'max_date' => '2024-01-02 23:00:00', 'table_partition' => ''], 'time' => time()];

		foreach (range(1, 6) as $unused) {
			plugin_test_queue_db_result('db_fetch_assoc', []);
		}

		plugin_test_queue_db_result('db_fetch_assoc', [['table' => 'plugin_flowview_raw_2024001']]);
		plugin_test_queue_db_result('db_fetch_assoc', []);
		plugin_test_queue_db_result('db_fetch_assoc', [['table' => 'plugin_flowview_raw_2024001']]);

		plugin_test_queue_db_result('db_fetch_row_prepared', [
			'id' => 4, 'name' => 'Interfaces', 'device_id' => 0, 'ex_addr' => '192.0.2.1', 'template_id' => -1,
			'statistics' => $statistics, 'printed' => 0, 'sortfield' => 'bytes', 'cutofflines' => 20, 'cutoffoctets' => 0,
			'includeif' => 0, 'usenat' => '', 'protocols' => '', 'tosfields' => '', 'tcpflags' => '',
		]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [$row]);

		plugin_test_if_seed([], ['192.0.2.1' => 1], [1 => [3 => plugin_test_if('Gi0/3', 'Uplink', 1000000), 4 => plugin_test_if('Gi0/4')]]);

		return run_flow_query(false, 4, strtotime('2024-01-01 00:00:00'), strtotime('2024-01-02 00:00:00'));
	}

	it('shows the interface names and their utilisation in the Input Interface report', function () {
		$output = plugin_test_if_run_report(17, ['src_if' => 3, 'flows' => 2, 'bytes' => 43200000000, 'packets' => 4]);

		expect($output['data'][0]['src_if_name'])->toBe('Gi0/3 (Uplink)')
			->and($output['data'][0]['utilisation'])->toBe(400.0)
			->and($output['table'])->toContain('Gi0/3 (Uplink) [3]', '>Utilisation</th>', '400.00 %');
	});

	it('shows both interface names in the interface pairs report, without a utilisation', function () {
		$output = plugin_test_if_run_report(23, ['src_if' => 3, 'dst_if' => 4, 'flows' => 2, 'bytes' => 100, 'packets' => 4]);

		expect($output['table'])->toContain('Gi0/3 (Uplink) [3]', 'Gi0/4 [4]')
			->and($output['table'])->not->toContain('Utilisation');
	});
});

describe('the Filter page', function () {
	it('suggests the known interfaces of the Filter\'s exporters', function () {
		plugin_test_if_seed([], ['192.0.2.1' => 1], [1 => [2 => plugin_test_if('Gi0/2', 'A&B'), 1 => plugin_test_if('Gi0/1'), 3 => plugin_test_if('')]], true);
		$GLOBALS['flowview_if_cache']['learned']['192.0.2.1'] = [7 => plugin_test_if('learned7')];

		$html = flowview_if_filter_datalist(['ex_addr' => '192.0.2.1']);

		expect($html)->toContain('<datalist id="flowview_interfaces">')
			->and($html)->toContain('<option value="1" label="1 - Gi0/1">1 - Gi0/1</option><option value="2" label="2 - Gi0/2 (A&amp;B)">')
			->and($html)->toContain('value="7"')
			->and($html)->not->toContain('value="3"')
			->and($html)->toContain('$("#sourceinterface, #destinterface").attr("list", "flowview_interfaces")')
			->and($html)->not->toContain('onclick');
	});

	it('suggests nothing when no interface is known', function () {
		plugin_test_if_seed([], ['192.0.2.1' => 0], []);

		expect(flowview_if_filter_datalist(['ex_addr' => '192.0.2.1']))->toBe('');
	});
});

describe('mapping a Stream to a Device on the Listener page', function () {
	it('lists the Devices and shows the automatic match', function () {
		plugin_test_queue_db_result('db_fetch_assoc', [['id' => 3, 'description' => 'core'], ['id' => 4, 'description' => '<edge>']]);

		$hosts = flowview_if_host_descriptions();

		plugin_test_if_seed([], ['192.0.2.1' => 3, '192.0.2.2' => 0], []);

		$auto   = flowview_if_stream_host_select(['ex_addr' => '192.0.2.1', 'host_id' => 0], $hosts);
		$none   = flowview_if_stream_host_select(['ex_addr' => '192.0.2.2', 'host_id' => 0], $hosts);
		$chosen = flowview_if_stream_host_select(['ex_addr' => '"192.0.2.3', 'host_id' => 4], $hosts);

		expect($hosts)->toBe([3 => 'core', 4 => '<edge>'])
			->and($auto)->toContain('<option value="0" selected>Automatic (core)</option>')
			->and($none)->toContain('<option value="0" selected>Automatic</option>')
			->and($chosen)->toContain('data-ex-addr="&quot;192.0.2.3"', '<option value="4" selected>&lt;edge&gt;</option>')
			->and($chosen)->toContain('<option value="0">Automatic</option>');
	});

	it('saves the Device of a Stream', function () {
		$GLOBALS['__test_columns']['plugin_flowview_device_streams']['host_id'] = true;

		plugin_test_queue_db_result('db_fetch_cell_prepared', '4');

		expect(flowview_if_save_stream_host(2, '192.0.2.1', '4'))->toBeTrue()
			->and(flowview_if_save_stream_host(2, '192.0.2.1', '0'))->toBeTrue();

		$updates = plugin_test_db_calls('db_execute_prepared', 'UPDATE plugin_flowview_device_streams');

		expect($updates)->toHaveCount(2)
			->and($updates[0]['params'])->toBe([4, 2, '192.0.2.1'])
			->and($updates[1]['params'])->toBe([0, 2, '192.0.2.1']);
	});

	it('refuses a Device that is not there, or values that are not a Stream and a Device', function () {
		expect(flowview_if_save_stream_host(2, '192.0.2.1', '4'))->toBeFalse();

		$GLOBALS['__test_columns']['plugin_flowview_device_streams']['host_id'] = true;

		expect(flowview_if_save_stream_host(2, ['192.0.2.1'], '4'))->toBeFalse()
			->and(flowview_if_save_stream_host(2, '192.0.2.1', '-1'))->toBeFalse()
			->and(flowview_if_save_stream_host(2, '192.0.2.1', ['4']))->toBeFalse()
			->and(flowview_if_save_stream_host(2, '192.0.2.1', '99'))->toBeFalse()
			->and(plugin_test_db_calls('db_execute_prepared', 'UPDATE'))->toBe([]);
	});

	it('adds the host_id column to the Streams once', function () {
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_device_streams');

		expect(flowview_if_stream_host_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'ADD COLUMN host_id'))->toHaveCount(1);

		$GLOBALS['__test_columns']['plugin_flowview_device_streams']['host_id'] = true;
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_device_streams');

		expect(flowview_if_stream_host_schema_upgrade())->toBeTrue()
			->and(flowview_if_stream_host_schema_upgrade())->toBeTrue()
			->and(plugin_test_db_calls('db_execute', 'ADD COLUMN host_id'))->toHaveCount(1);
	});

	it('reports a failed upgrade', function () {
		plugin_test_queue_db_result('db_fetch_cell', 'plugin_flowview_device_streams');
		plugin_test_queue_db_result('db_execute', false);

		expect(flowview_if_stream_host_schema_upgrade())->toBeFalse();
	});
});
