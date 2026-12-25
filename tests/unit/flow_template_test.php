<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The one NetFlow v9 / IPFIX template engine of the collector: templates,
 * options templates, enterprise elements and the records they describe.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/flow_templates.php');
});

beforeEach(function () {
	plugin_test_reset();

	$GLOBALS['allfields'] = [
		1   => ['name' => 'octetDeltaCount',        'pack' => 'unsigned64'],
		2   => ['name' => 'packetDeltaCount',       'pack' => 'unsigned64'],
		4   => ['name' => 'protocolIdentifier',     'pack' => 'unsigned8'],
		7   => ['name' => 'sourceTransportPort',    'pack' => 'unsigned16'],
		8   => ['name' => 'sourceIPv4Address',      'pack' => 'ipv4Address'],
		10  => ['name' => 'ingressInterface',       'pack' => 'unsigned32'],
		12  => ['name' => 'destinationIPv4Address', 'pack' => 'ipv4Address'],
		27  => ['name' => 'sourceIPv6Address',      'pack' => 'ipv6Address'],
		56  => ['name' => 'sourceMacAddress',       'pack' => 'macAddress'],
		94  => ['name' => 'applicationDescription', 'pack' => 'string'],
		95  => ['name' => 'applicationId',          'pack' => 'octetArray'],
		96  => ['name' => 'applicationName',        'pack' => 'string'],
		150 => ['name' => 'flowStartSeconds',      'pack' => 'dateTimeSeconds'],
		152 => ['name' => 'flowStartMilliseconds', 'pack' => 'dateTimeMilliseconds'],
	];
});

/**
 * A NetFlow v9 / IPFIX set: id, length and body.
 */
function flowview_test_set(int $id, string $body): string {
	return pack('nn', $id, 4 + strlen($body)) . $body;
}

it('parses a v9 template and decodes its records, ignoring the padding after them', function () {
	$template = flowview_test_set(0, pack('nn', 260, 5) . pack('nnnnnnnnnn', 8, 4, 12, 4, 7, 2, 4, 1, 95, 4));
	$parsed   = flowview_parse_template_set($template, 4, strlen($template), 9, false);

	expect($parsed)->toHaveCount(1);
	expect($parsed[0])->toMatchArray(['id' => 260, 'length' => 15, 'options' => false, 'withdraw' => false]);
	expect(array_column($parsed[0]['fields'], 'key'))->toBe([8, 12, 7, 4, 95]);

	$record  = inet_pton('192.0.2.10') . inet_pton('198.51.100.20') . pack('nC', 443, 6) . hex2bin('0d0001c5');
	$set     = flowview_test_set(260, $record . $record . "\0\0");
	$records = flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 9);

	expect($records)->toHaveCount(2);

	// NetFlow v9 keeps decoding single bytes as it always has, as the digits of the value
	expect($records[0])->toBe([8 => '192.0.2.10', 12 => '198.51.100.20', 7 => 443, 4 => '6', 95 => hex2bin('0d0001c5')]);
});

it('treats v9 field types above 32767 as plain vendor fields, not as an IPFIX enterprise bit', function () {
	// Palo Alto App-ID: field type 56701, 32 bytes of name, with no enterprise number following
	$body     = pack('nn', 257, 3) . pack('nnnnnn', 8, 4, 56701, 32, 12, 4);
	$template = flowview_test_set(0, $body);
	$parsed   = flowview_parse_template_set($template, 4, strlen($template), 9, false);

	expect(array_column($parsed[0]['fields'], 'key'))->toBe([8, 56701, 12]);
	expect($parsed[0]['fields'][1])->toMatchArray(['enterprise' => 0, 'pack' => 'string', 'name' => 'panosAppId']);
	expect($parsed[0]['length'])->toBe(40);

	$record  = inet_pton('192.0.2.1') . str_pad('ms-office365', 32, "\0") . inet_pton('192.0.2.2');
	$set     = flowview_test_set(257, $record);
	$records = flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 9);

	expect($records[0])->toBe([8 => '192.0.2.1', 56701 => 'ms-office365', 12 => '192.0.2.2']);
});

it('reads the IPFIX enterprise number after the field, and keys the element by it', function () {
	// NetScaler AppName id (5951.151) next to octetDeltaCount (1), which share no meaning
	$template = flowview_test_set(2, pack('nn', 300, 2) . pack('nnN', 0x8000 | 151, 4, 5951) . pack('nn', 1, 8));
	$parsed   = flowview_parse_template_set($template, 4, strlen($template), 10, false);

	expect(array_column($parsed[0]['fields'], 'key'))->toBe(['5951:151', 1]);
	expect($parsed[0]['fields'][0])->toMatchArray(['field_id' => 151, 'enterprise' => 1, 'enterprise_number' => 5951]);

	$set     = flowview_test_set(300, pack('N', 42) . pack('J', 1500));
	$records = flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 10);

	expect($records[0])->toBe(['5951:151' => 42, 1 => 1500]);
});

it('parses v9 options templates with their scope fields, and IPFIX options templates', function () {
	// Cisco application table: scope System (4 bytes), then applicationId and applicationName
	$v9     = flowview_test_set(1, pack('nnn', 265, 4, 8) . pack('nn', 1, 4) . pack('nnnn', 95, 4, 96, 24) . "\0\0\0\0");
	$parsed = flowview_parse_template_set($v9, 4, strlen($v9), 9, true);

	expect($parsed[0])->toMatchArray(['id' => 265, 'options' => true, 'length' => 32]);
	expect(array_column($parsed[0]['fields'], 'key'))->toBe(['scope:1', 95, 96]);

	$set     = flowview_test_set(265, pack('N', 0) . hex2bin('0d0001c5') . str_pad('webex-meeting', 24, "\0"));
	$records = flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 9);

	expect($records[0][95])->toBe(hex2bin('0d0001c5'));
	expect($records[0][96])->toBe('webex-meeting');

	// IPFIX: field count 2, scope count 1
	$ipfix  = flowview_test_set(3, pack('nnn', 270, 2, 1) . pack('nnnn', 95, 4, 96, 32));
	$parsed = flowview_parse_template_set($ipfix, 4, strlen($ipfix), 10, true);

	expect(array_column($parsed[0]['fields'], 'key'))->toBe([95, 96]);
	expect($parsed[0]['options'])->toBeTrue();
});

it('decodes IPFIX variable length fields with the short and the long length prefix', function () {
	$template = flowview_test_set(2, pack('nn', 280, 2) . pack('nnnn', 95, 4, 96, 65535));
	$parsed   = flowview_parse_template_set($template, 4, strlen($template), 10, false);

	expect($parsed[0])->toMatchArray(['varlen' => true, 'length' => 5]);

	$long    = str_repeat('a', 300);
	$set     = flowview_test_set(280, hex2bin('0d000001') . chr(5) . 'teams' . hex2bin('0d000002') . chr(255) . pack('n', 300) . $long);
	$records = flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 10);

	expect($records)->toHaveCount(2);
	expect($records[0][96])->toBe('teams');
	expect($records[1][96])->toBe(substr($long, 0, 128));
});

it('decodes numbers sent in fewer bytes than their type for any width', function () {
	foreach ([1 => 'C', 2 => 'n', 3 => 'uint', 4 => 'N', 5 => 'uint', 8 => 'J'] as $length => $unpack) {
		$field = flowview_template_field(1, $length, 0, 10);

		expect($field['unpack'])->toBe($unpack);
		expect(flowview_decode_field(substr(pack('J', 0x0102030405060708), 8 - $length), $field, 10))->toBe(0x0102030405060708 & ((1 << ($length * 8)) - 1 ?: -1));
	}
});

it('keeps the address formats the raw partitions store', function () {
	expect(flowview_decode_field(inet_pton('2001:db8::10'), flowview_template_field(27, 16, 0, 9), 9))->toBe('2001:0DB8:0000:0000:0000:0000:0000:0010');
	expect(flowview_decode_field(inet_pton('192.0.2.1'), flowview_template_field(8, 4, 0, 10), 10))->toBe('192.0.2.1');
});

// #381
it('decodes an address field whose template length is not the width of an address to nothing, without a warning', function ($id, $length) {
	$parsed = flowview_parse_template_set($template = flowview_test_set(2, pack('nn', 300, 2) . pack('nnnn', $id, $length, 12, 4)), 4, strlen($template), 10, false);
	$record = str_repeat("\x0a", $length) . inet_pton('198.51.100.20');
	$set    = flowview_test_set(300, $record . $record);

	expect(flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 10))->toBe([
		[$id => '', 12 => '198.51.100.20'],
		[$id => '', 12 => '198.51.100.20'],
	]);
})->with([
	'IPv6 in 4 bytes'  => [27, 4],
	'IPv4 in 2 bytes'  => [8, 2],
	'IPv4 in 8 bytes'  => [8, 8],
	'MAC in 4 bytes'   => [56, 4],
]);

it('forgets a withdrawn IPFIX template and skips a template that describes no data', function () {
	$withdraw = flowview_test_set(2, pack('nn', 290, 0));
	expect(flowview_parse_template_set($withdraw, 4, strlen($withdraw), 10, false))->toBe([['id' => 290, 'fields' => [], 'length' => 0, 'varlen' => false, 'options' => false, 'withdraw' => true]]);

	$empty = flowview_test_set(0, pack('nn', 291, 1) . pack('nn', 8, 0));
	expect(flowview_parse_template_set($empty, 4, strlen($empty), 9, false))->toBe([]);
	expect(flowview_decode_data_set(str_repeat("\0", 64), 0, 64, [], 0, 9))->toBe([]);
});

it('stops at a truncated template instead of reading past the set', function () {
	$truncated = flowview_test_set(0, pack('nn', 292, 3) . pack('nn', 8, 4));
	expect(flowview_parse_template_set($truncated, 4, strlen($truncated), 9, false))->toBe([]);
});

it('recognises a template that carries an application, for every vendor', function ($key) {
	expect(flowview_template_has_application([['key' => 8], ['key' => $key]]))->toBeTrue();
})->with([95, 56701, 57590, '35632:118', '5951:151', '8741:22']);

it('does not mistake other templates for application templates', function () {
	expect(flowview_template_has_application([['key' => 8], ['key' => 12], ['key' => '9:95']]))->toBeFalse();
});

it('keeps the other value formats, and decodes nothing it can not', function () {
	expect(flowview_decode_field(hex2bin('0011223344aa'), flowview_template_field(56, 6, 0, 10), 10))->toBe('00:11:22:33:44:AA');
	expect(flowview_template_field(152, 8, 0, 10)['unpack'])->toBe('J');
	expect(flowview_decode_field(hex2bin('000102030405'), flowview_template_field(152, 6, 0, 10), 10))->toBe(0x000102030405);

	// seconds are a 32 bit number in both v9 and IPFIX
	expect(flowview_decode_field(hex2bin('00000102'), flowview_template_field(150, 4, 0, 10), 10))->toBe(258);
	expect(flowview_decode_field(hex2bin('00000102'), flowview_template_field(150, 4, 0, 9), 9))->toBe(258);

	expect(flowview_decode_field(str_repeat("\1", 9), flowview_template_field(1, 9, 0, 10), 10))->toBe(0);
	expect(flowview_decode_field('', flowview_template_field(150, 0, 0, 10), 10))->toBe(0);
});

it('stops at malformed options templates', function ($version, $body) {
	$set = flowview_test_set($version == 9 ? 1 : 3, $body);

	expect(flowview_parse_template_set($set, 4, strlen($set), $version, true))->toBe([]);
})->with([
	'v9 header cut short'             => [9, pack('nn', 266, 4)],
	'v9 scope length not whole'       => [9, pack('nnn', 267, 3, 4) . pack('nn', 1, 4)],
	'ipfix header cut short'          => [10, pack('nn', 271, 2)],
	'ipfix enterprise number missing' => [10, pack('nnn', 272, 1, 0) . pack('nn', 0x8000 | 151, 4)],
]);

it('stops at a record that runs past the end of its set', function ($fields, $record) {
	$template = flowview_test_set(2, pack('nn', 281, cacti_sizeof($fields) / 2) . pack(str_repeat('n', cacti_sizeof($fields)), ...$fields));
	$parsed   = flowview_parse_template_set($template, 4, strlen($template), 10, false);
	$set      = flowview_test_set(281, $record);

	expect(flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 10))->toBe([]);
})->with([
	'a second variable field with no bytes left' => [[96, 65535, 94, 65535], chr(1) . 'a'],
	'a long length prefix cut short'             => [[96, 65535], chr(255) . 'x'],
	'a variable field longer than its set'       => [[96, 65535], chr(9) . 'abc'],
]);

it('decodes the application name and description of an options record with the collector\'s own field table', function () {
	preg_match('/\\$allfields = array\\((.*?)\\n\\);/s', file_get_contents(dirname(__DIR__, 2) . '/flow_collector.php'), $table);
	preg_match_all("/^\\s*(\\d+)\\s*=>\\s*\\['name'\\s*=>\\s*'([^']*)',\\s*'pack'\\s*=>\\s*'([^']*)'\\],/m", $table[1], $entries, PREG_SET_ORDER);

	$GLOBALS['allfields'] = [];

	foreach ($entries as [, $id, $name, $pack]) {
		$GLOBALS['allfields'][(int) $id] = ['name' => $name, 'pack' => $pack];
	}

	expect($GLOBALS['allfields'])->toHaveKeys([94, 95, 96]);

	$v9      = flowview_test_set(1, pack('nnn', 265, 4, 12) . pack('nn', 1, 4) . pack('nnnnnn', 95, 4, 96, 24, 94, 32));
	$parsed  = flowview_parse_template_set($v9, 4, strlen($v9), 9, true);
	$set     = flowview_test_set(265, pack('N', 0) . hex2bin('0d0001c5') . str_pad('webex-meeting', 24, "\0") . str_pad('Cisco Webex Meetings', 32, "\0"));
	$records = flowview_decode_data_set($set, 4, strlen($set), $parsed[0]['fields'], $parsed[0]['length'], 9);

	expect($records[0][96])->toBe('webex-meeting');
	expect($records[0][94])->toBe('Cisco Webex Meetings');
});
