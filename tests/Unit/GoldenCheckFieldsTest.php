<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Characterisation tests for flowview_check_fields().
 *
 * Each case validates one set of report request variables and compares the
 * message returned, and anything else the function did, with the trace
 * recorded before the function was split up.  See tests/helpers/golden.php.
 *
 * The matrix covers the report choice, the dates, valid and invalid source
 * and destination addresses and subnets in both forms, each numeric list
 * (interfaces, ports, AS numbers, protocols) with negation, bounds and
 * non-numbers, the TCP flags, and the octet and line cut-offs.
 */

require_once __DIR__ . '/../helpers/golden.php';

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

/**
 * @return array<string, array<string, string>>
 */
function fv_golden_check_fields_cases(): array {
	$ok = array('statistics' => '10', 'printed' => '0', 'date1' => '2024-01-01 00:00', 'date2' => '2024-01-02 00:00');

	$cases = array(
		'no report'                 => array('statistics' => '0', 'printed' => '0'),
		'both reports'              => array('statistics' => '10', 'printed' => '1'),
		'dates the wrong way round' => array('statistics' => '10', 'printed' => '0', 'date1' => '2024-01-02 00:00', 'date2' => '2024-01-01 00:00'),
		'a valid request'           => $ok,
		'a printed report'          => array('statistics' => '0', 'printed' => '1') + $ok,
		'an unparseable date'       => array('date1' => 'never') + $ok,
		'cut-offs at their limits'  => array('cutoffoctets' => '99999999999999999', 'cutofflines' => '999999') + $ok,
		'every list valid'          => array(
			'sourceip'        => '10.0.0.1,-10.0.0.0/8,192.168.1.0/255.255.255.0',
			'destip'          => '10.0.0.2/32,-172.16.0.0/12',
			'sourceinterface' => '1, -2,999',
			'sourceport'      => '0,-80,65535',
			'sourceas'        => '64512, -1',
			'destinterface'   => '3',
			'destport'        => '443',
			'destas'          => '0',
			'protocols'       => '6, 17,-1',
			'tcpflags'        => '0x1b,0x1b/SA,SA/SA,-SA ',
			'cutoffoctets'    => '1024',
			'cutofflines'     => '20',
		) + $ok,
	);

	foreach (array('sourceip' => 'source', 'destip' => 'destination') as $field => $name) {
		$cases["a $name address that is not one"]           = array($field => '10.0.0') + $ok;
		$cases["a $name address with a word"]               = array($field => 'host.example') + $ok;
		$cases["a $name address out of range"]              = array($field => '10.0.0.256') + $ok;
		$cases["a $name address first octet out of range"]  = array($field => '300.0.0.1') + $ok;
		$cases["a $name address, the second one bad"]       = array($field => '10.0.0.1,10.0.0') + $ok;
		$cases["a $name subnet bit count too large"]        = array($field => '10.0.0.0/33') + $ok;
		$cases["a $name subnet of zero bits"]               = array($field => '10.0.0.0/0') + $ok;
		$cases["a $name subnet mask that is not one"]       = array($field => '10.0.0.0/255.255.0') + $ok;
		$cases["a $name subnet mask out of range"]          = array($field => '10.0.0.0/255.255.256.0') + $ok;
		$cases["a $name subnet mask first octet too large"] = array($field => '10.0.0.0/256.0.0.0') + $ok;
		$cases["a $name subnet that is a word"]             = array($field => '10.0.0.0/abc') + $ok;
		$cases["a $name address with a second slash"]       = array($field => '10.0.0.0/8/9') + $ok;
	}

	$lists = array(
		'sourceinterface' => array('1000', '-1000', 'a', '1.5', ''),
		'destinterface'   => array('1000', 'x'),
		'sourceport'      => array('65536', '--1', '1e3', 'abc'),
		'destport'        => array('65536', ' 5 , y'),
		'sourceas'        => array('65536', 'z'),
		'destas'          => array('70000', 'q'),
		'protocols'       => array('256', '-256', 'tcp'),
	);

	foreach ($lists as $field => $values) {
		foreach ($values as $value) {
			$cases["$field of '$value'"] = array($field => $value) + $ok;
		}
	}

	foreach (array('0x1bb/SA', 'SAFE', '0x1b/', '-', ',') as $value) {
		$cases["tcpflags of '$value'"] = array('tcpflags' => $value) + $ok;
	}

	foreach (array('-1', '100000000000000000', 'lots') as $value) {
		$cases["cutoffoctets of '$value'"] = array('cutoffoctets' => $value) + $ok;
	}

	foreach (array('-1', '1000000', 'lots') as $value) {
		$cases["cutofflines of '$value'"] = array('cutofflines' => $value) + $ok;
	}

	return $cases;
}

it('does what it did before the refactor', function (string $case) {
	$cases = fv_golden_check_fields_cases();

	plugin_test_reset();

	$_REQUEST = $cases[$case];

	flowview_golden_assert('flowview_check_fields', $case, flowview_golden_capture(function () {
		return flowview_check_fields();
	}));
})->with(array_keys(fv_golden_check_fields_cases()));

it('accepts a report whose start and end dates are the same', function () {
	plugin_test_reset();

	$_REQUEST = array('statistics' => '10', 'printed' => '0', 'date1' => '2024-01-01 00:00', 'date2' => '2024-01-01 00:00');

	expect(flowview_check_fields())->toBeNull();
});
