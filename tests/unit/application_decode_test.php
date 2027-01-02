<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * How each vendor's application field becomes one identity, and how that
 * identity becomes an application id of plugin_flowview_applications.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/applications.php');
});

beforeEach(function () {
	plugin_test_reset();

	// room to learn, whatever an earlier test left in the cap's count
	plugin_test_queue_db_result('db_fetch_cell', 0);
	flowview_app_learn_room(true);
	plugin_test_reset();

	$GLOBALS['flowview_cnn'] = 'applications-test';
});

it('decodes Cisco NBAR2 applicationIds as RFC 6759 engine and selector', function () {
	expect(flowview_app_decode_ie95(hex2bin('0d0001c5'), '192.0.2.1'))->toBe(['namespace' => 'cisco', 'scope' => '', 'key' => '13:453']);
	expect(flowview_app_decode_ie95(hex2bin('0d0001c5'), '192.0.2.1', 'cisco'))->toBe(['namespace' => 'cisco', 'scope' => '', 'key' => '13:453']);

	// a user defined application only means something on its own exporter
	expect(flowview_app_decode_ie95(hex2bin('06000001'), '192.0.2.1'))->toBe(['namespace' => 'cisco', 'scope' => '192.0.2.1', 'key' => '6:1']);
});

it('places the public IANA engines in one namespace that names itself', function () {
	expect(flowview_app_decode_ie95(hex2bin('03000050'), '192.0.2.1'))->toBe(['namespace' => 'iana', 'scope' => '', 'key' => '3:80']);
	expect(flowview_app_decode_ie95(hex2bin('01000006'), '192.0.2.1'))->toBe(['namespace' => 'iana', 'scope' => '', 'key' => '1:6']);
	// named from the host's protocol and service databases, or by number on a host without them
	expect(flowview_app_iana_name('1:6'))->toBe(getprotobynumber(6) !== false ? strtolower(getprotobynumber(6)) : 'ip-proto-6');
	expect(flowview_app_iana_name('18:2048'))->toBe('ethertype-0x0800');
	expect(flowview_app_iana_name('19:170'))->toBe('llc-0xaa');
	expect(flowview_app_iana_name('13:1'))->toBe('');
	expect(flowview_app_iana_name('nonsense'))->toBe('');
});

it('reads the registry enterprise of PANA-L7-PEN application ids, as FortiGate sends them', function () {
	// engine 20, PEN 12356 (Fortinet), FortiGuard application 15832
	expect(flowview_app_decode_ie95(chr(20) . pack('NN', 12356, 15832), '192.0.2.1'))->toBe(['namespace' => 'fortinet', 'scope' => '', 'key' => '15832']);
	expect(flowview_app_decode_ie95(chr(20) . pack('NN', 99999, 5), '192.0.2.1'))->toBe(['namespace' => 'pen99999', 'scope' => '', 'key' => '5']);
});

it('recognises Juniper AppIDs, which are not RFC 6759 encoded', function () {
	// AppID 45 (FTP): the zero engine byte is invalid in RFC 6759
	expect(flowview_app_decode_ie95(pack('N', 45), '192.0.2.9'))->toBe(['namespace' => 'juniper', 'scope' => '', 'key' => '45']);

	// a custom AppID is local to the device, and would be IANA-L3 protocol 1027 otherwise
	expect(flowview_app_decode_ie95(pack('N', 16777216 + 1027), '192.0.2.9'))->toBe(['namespace' => 'juniper', 'scope' => '192.0.2.9', 'key' => '16778243']);

	// a custom AppID below 256 can only be told apart once the stream is known to be Juniper
	expect(flowview_app_decode_ie95(pack('N', 16777216 + 6), '192.0.2.9')['namespace'])->toBe('iana');
	expect(flowview_app_decode_ie95(pack('N', 16777216 + 6), '192.0.2.9', 'auto', true)['namespace'])->toBe('juniper');
	// the Juniper profile reads every id as an AppID, here one in the device local custom range
	expect(flowview_app_decode_ie95(hex2bin('0d0001c5'), '192.0.2.9', 'juniper'))->toBe(['namespace' => 'juniper', 'scope' => '192.0.2.9', 'key' => '218104261']);
	expect(flowview_app_decode_ie95(pack('N', 1022), '192.0.2.9', 'juniper'))->toBe(['namespace' => 'juniper', 'scope' => '', 'key' => '1022']);
});

it('lets a stream profile place proprietary selectors in its vendor namespace', function ($profile) {
	expect(flowview_app_decode_ie95(hex2bin('0d0001c5'), '192.0.2.1', $profile)['namespace'])->toBe($profile);
})->with(['fortinet', 'citrix']);

it('has no application for an empty or zero applicationId, or when the stream ignores them', function () {
	expect(flowview_app_decode_ie95('', '192.0.2.1'))->toBeNull();
	expect(flowview_app_decode_ie95("\0\0\0\0", '192.0.2.1'))->toBeNull();
	// a value longer than any application id is not stored, so its key can never be cut short and collide
	expect(flowview_app_decode_ie95("\x0d" . str_repeat("\x01", 32), '192.0.2.1'))->toBeNull();
	expect(flowview_app_decode_ie95("\x0d" . str_repeat("\x01", 31), '192.0.2.1')['key'])->toBe('13:' . str_repeat('01', 31));
	expect(flowview_app_identity([95 => hex2bin('0d0001c5')], '192.0.2.1', 'none'))->toBeNull();
	expect(flowview_app_identity([8 => '192.0.2.1', 12 => '192.0.2.2'], '192.0.2.1'))->toBeNull();
});

it('keeps vendor ids that do not fit an integer as their hexadecimal digits', function () {
	expect(flowview_app_uint("\0\0"))->toBe(0);
	expect(flowview_app_uint(hex2bin('7fffffffffffffff')))->toBe(PHP_INT_MAX);
	expect(flowview_app_uint(hex2bin('8000000000000000')))->toBe('8000000000000000');
	expect(flowview_app_uint(hex2bin('010000000000000000')))->toBe('010000000000000000');
});

it('maps every vendor field to an identity with whatever names the record carries', function ($data, $expected) {
	$identity = flowview_app_identity($data, '192.0.2.7');

	expect(array_intersect_key($identity, $expected))->toBe($expected);
})->with([
	'cisco options record' => [
		[95 => hex2bin('0d0001c5'), 96 => "webex-meeting\0\0", 94 => 'Cisco Webex', 12232 => 'voice-and-video', 12233 => 'conferencing', 12234 => 'webex-group'],
		['namespace' => 'cisco', 'key' => '13:453', 'name' => 'webex-meeting', 'description' => 'Cisco Webex', 'category' => 'voice-and-video', 'sub_category' => 'conferencing', 'app_group' => 'webex-group'],
	],
	'cisco ipfix enterprise categories' => [
		[95 => hex2bin('0d0001c5'), '9:12232' => 'voice-and-video'],
		['namespace' => 'cisco', 'category' => 'voice-and-video'],
	],
	'fortinet options record' => [
		[95 => chr(20) . pack('NN', 12356, 15832), 96 => 'Microsoft.Teams', 372 => 'Collaboration'],
		['namespace' => 'fortinet', 'key' => '15832', 'name' => 'Microsoft.Teams', 'category' => 'Collaboration'],
	],
	'palo alto app-id name' => [
		[56701 => 'ms-office365'],
		['namespace' => 'paloalto', 'scope' => '', 'key' => 'name:ms-office365', 'name' => 'ms-office365'],
	],
	'ntop v9' => [
		[57590 => 7, 57591 => 'HTTP'],
		['namespace' => 'ntop', 'key' => '7', 'name' => 'HTTP'],
	],
	'ntop ipfix name only' => [
		['35632:119' => 'TLS.YouTube'],
		['namespace' => 'ntop', 'key' => 'name:tls.youtube', 'name' => 'TLS.YouTube'],
	],
	'netscaler appname' => [
		['5951:150' => 3, '5951:151' => 17, '5951:152' => 'vs_portal'],
		['namespace' => 'citrix', 'scope' => '192.0.2.7', 'key' => '3:17', 'name' => 'vs_portal'],
	],
	'sonicwall flow' => [
		['8741:22' => 1234],
		['namespace' => 'sonicwall', 'scope' => '', 'key' => '1234', 'name' => ''],
	],
]);

it('drops names that are not printable text', function () {
	expect(flowview_app_text("bad\x01name"))->toBe('');
	expect(flowview_app_text("\xff\xfe"))->toBe('');
	expect(flowview_app_text(42))->toBe('');
	expect(flowview_app_text("  spaced\0junk"))->toBe('spaced');
});

it('detects the vendors whose templates identify them, as profiles a stream can be set to', function ($keys, $profile) {
	expect(flowview_app_detect_profile(array_map(fn ($key) => ['key' => $key], $keys)))->toBe($profile);
	expect(array_keys(flowview_app_profiles()))->toContain($profile);
})->with([
	[[8, 12, 56701], 'paloalto'],
	[[8, 12, 57590], 'ntop'],
	[[8, '35632:119'], 'ntop'],
	[['8741:22', '8741:5'], 'sonicwall'],
	[['5951:151'], 'citrix'],
	[[8, 12, 95], 'auto'],
]);

it('adds an application the first time, with its IANA name, then answers from the cache', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 41, 'name' => 'http']);

	$identity = ['namespace' => 'iana', 'scope' => '', 'key' => '3:80'];

	expect(flowview_app_lookup($identity))->toBe(41);
	expect(flowview_app_lookup($identity))->toBe(41);

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => str_contains($c['sql'], 'INSERT IGNORE INTO plugin_flowview_applications')));
	expect($inserts)->toHaveCount(1);
	expect($inserts[0]['params'][0])->toBe('iana');
	expect($inserts[0]['params'][3])->toBe(getservbyport(80, 'tcp') ?: (getservbyport(80, 'udp') ?: 'port-80'));
	expect($inserts[0]['conn'])->toBe('applications-test');

	// read, added and read back; the cap's count was read just before, so it is not read again
	expect(array_column($GLOBALS['__test_db_calls'], 'fn'))->toBe(['db_fetch_row_prepared', 'db_execute_prepared', 'db_fetch_row_prepared']);
});

it('does not store an identity without a namespace, or one the database did not keep', function () {
	expect(flowview_app_lookup(['key' => '1']))->toBe(0);

	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	expect(flowview_app_lookup(['namespace' => 'cisco', 'scope' => '', 'key' => '13:77777']))->toBe(0);
});

it('bounds the id cache of a long running collector', function () {
	for ($i = 1; $i <= 20002; $i++) {
		plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 900000 + $i]);
	}

	for ($i = 1; $i <= 20001; $i++) {
		flowview_app_lookup(['namespace' => 'pen4242', 'scope' => '', 'key' => (string) $i]);
	}

	$GLOBALS['__test_db_calls'] = [];

	// the cache was full, so it starts again and the first id is read once more, and marked seen
	expect(flowview_app_lookup(['namespace' => 'pen4242', 'scope' => '', 'key' => '1']))->toBe(920002);
	expect(array_column($GLOBALS['__test_db_calls'], 'fn'))->toBe(['db_fetch_row_prepared', 'db_execute_prepared']);
	expect($GLOBALS['__test_db_calls'][1]['sql'])->toContain('SET last_seen = CURDATE()', 'AND last_seen < CURDATE()');
});

it('stores a name that arrives after the application, without rewriting flows', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 52, 'name' => '', 'description' => '', 'category' => '', 'sub_category' => '', 'app_group' => '']);

	expect(flowview_app_lookup(['namespace' => 'cisco', 'scope' => '', 'key' => '13:999', 'name' => 'late-name']))->toBe(52);

	$update = end($GLOBALS['__test_db_calls']);
	expect($update['sql'])->toContain('UPDATE plugin_flowview_applications', 'SET name = ?');
	expect($update['params'])->toBe(['late-name', 'learned', 'learned', 52]);
});

it('learns the SonicWall Applications table through its table and column maps', function () {
	expect(flowview_app_learn_sonicwall(['8741:28' => 261, '8741:29' => 'Application'], 400, '192.0.2.50'))->toBeTrue();
	expect(flowview_app_learn_sonicwall(['8741:30' => 41, '8741:31' => 'App Name'], 401, '192.0.2.50'))->toBeTrue();
	expect(flowview_app_learn_sonicwall(['8741:30' => 43, '8741:31' => 'App Cat Name'], 401, '192.0.2.50'))->toBeTrue();

	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 77, 'name' => '', 'description' => '', 'category' => '', 'sub_category' => '', 'app_group' => '']);

	expect(flowview_app_learn_sonicwall(['8741:22' => 9001, 1 => 100, '8741:41' => 'Zoom', '8741:43' => 'Video'], 261, '192.0.2.50'))->toBeTrue();

	$update = end($GLOBALS['__test_db_calls']);
	expect($update['params'])->toBe(['Zoom', 'Video', 'learned', 'learned', 77]);

	// a flow record of another template is not metadata
	expect(flowview_app_learn_sonicwall(['8741:22' => 9001], 256, '192.0.2.50'))->toBeFalse();
});

it('finds the SonicWall application id through the column map when the record has no flow id', function () {
	flowview_app_learn_sonicwall(['8741:28' => 262, '8741:29' => 'Applications'], 400, '192.0.2.51');
	flowview_app_learn_sonicwall(['8741:30' => 50, '8741:31' => 'App ID'], 401, '192.0.2.51');
	flowview_app_learn_sonicwall(['8741:30' => 51, '8741:31' => 'Name'], 401, '192.0.2.51');

	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 78, 'name' => '', 'description' => '', 'category' => '', 'sub_category' => '', 'app_group' => '']);

	expect(flowview_app_learn_sonicwall(['8741:50' => pack('N', 9002), '8741:51' => "Slack\0"], 262, '192.0.2.51'))->toBeTrue();
	expect(end($GLOBALS['__test_db_calls'])['params'])->toBe(['Slack', 'learned', 'learned', 78]);
});

it('only learns options records that name or describe their application', function () {
	expect(flowview_app_learn_record([95 => hex2bin('0d0001c5')], 300, '192.0.2.1'))->toBe(0);
	expect(flowview_app_learn_record([95 => hex2bin('0d0001c5'), 96 => 'webex'], 300, '192.0.2.1', 'none'))->toBe(0);
	expect(flowview_app_learn_record(['8741:28' => 263, '8741:29' => 'Users'], 400, '192.0.2.52'))->toBe(0);
	expect($GLOBALS['__test_db_calls'])->toBe([]);

	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 88, 'name' => 'google-services', 'description' => '', 'category' => '', 'sub_category' => '', 'app_group' => '']);
	expect(flowview_app_learn_record([95 => hex2bin('0d000300'), 96 => 'google-services'], 300, '192.0.2.1'))->toBe(88);
});

it('parses the catalogs operators produce from their own devices', function ($format, $text, $expected) {
	$found = flowview_app_parse_catalog($format, $text);

	expect(array_map(fn ($i) => [$i['namespace'], $i['key'], $i['name']], $found))->toBe($expected);
})->with([
	'cisco show ip nbar protocol-id' => ['cisco', "Protocol Name                 id          type\n----------------------------------------------\n3com-amp3                     538         L7 STANDARD\nhttp                          80          L4 STANDARD\nwebex-meeting                 453         L7 STANDARD\n", [['cisco', '13:538', '3com-amp3'], ['iana', '3:80', 'http'], ['cisco', '13:453', 'webex-meeting']]],
	'juniper application summary'    => ['juniper', "Application(s): 2\nApplications                                 Disabled         ID      Order\njunos:FTP                                    No               45      33\nmy-custom-app                                No               16777216 65500\n", [['juniper', '45', 'junos:FTP'], ['juniper', '16777216', 'my-custom-app']]],
	'ndpi header'                    => ['ndpi', "typedef enum {\n  NDPI_PROTOCOL_UNKNOWN = 0,\n  NDPI_PROTOCOL_HTTP = 7,\n  NDPI_PROTOCOL_TLS = 91,\n", [['ntop', '7', 'HTTP'], ['ntop', '91', 'TLS']]],
	'csv'                            => ['csv', "namespace,key,name,description\nsonicwall,1234,Zoom,Video conferencing\n\"bad ns\",1,x\n", [['sonicwall', '1234', 'Zoom']]],
]);

it('selects applications by id or by name with a wildcard', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['id' => 5], ['id' => 9]]);

	expect(flowview_app_filter_ids('12, webex*, 100%_x'))->toBe([12, 5, 9]);

	$call = end($GLOBALS['__test_db_calls']);
	expect($call['sql'])->toContain('LOWER(name) LIKE ? OR LOWER(name) LIKE ?');
	expect($call['params'])->toBe(['webex%', '100\\%\\_x']);
	expect(flowview_app_filter_ids(' , '))->toBe([]);
});

it('names an application by its id, falling back to its vendor key', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [['id' => 3, 'namespace' => 'cisco', 'app_key' => '13:1', 'name' => ''], ['id' => 4, 'namespace' => 'cisco', 'app_key' => '13:2', 'name' => 'dns']]);

	expect(flowview_app_names([3, 4, 1234567]))->toBe([3 => 'cisco 13:1', 4 => 'dns', 1234567 => '#1234567']);
	expect(flowview_app_name(4))->toBe('dns');
	expect(flowview_app_name(0))->toBe('Unclassified');
});

it('stops learning applications at the cap, still storing imported ones, and warns once an hour', function () {
	plugin_test_queue_db_result('db_fetch_cell', FLOWVIEW_APP_LEARN_LIMIT - 1);
	expect(flowview_app_learn_room(true))->toBeTrue();
	expect(flowview_app_learn_room())->toBeFalse();
	expect(flowview_app_learn_room())->toBeFalse();
	expect(array_values(array_filter($GLOBALS['__test_cacti_log'], fn ($l) => str_contains($l, 'learned ' . FLOWVIEW_APP_LEARN_LIMIT . ' applications'))))->toHaveCount(1);

	// a learned identity is refused, an imported one is not
	expect(flowview_app_lookup(['namespace' => 'pen4243', 'scope' => '', 'key' => '1']))->toBe(0);

	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 77, 'name' => 'imported']);
	expect(flowview_app_lookup(['namespace' => 'pen4243', 'scope' => '', 'key' => '2', 'name' => 'imported'], 'imported'))->toBe(77);

});

it('keeps learned applications as long as either retention can still use them', function ($raw) {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_common.php');

	$GLOBALS['__test_config']['flowview_retention'] = $raw;
	$days                                           = max($raw, fv_nbar_retention_days()) + 2;

	[$sql, $limit] = flowview_app_cleanup_query();

	expect($sql)->toBe("DELETE FROM plugin_flowview_applications WHERE source = 'learned' AND last_seen < CURDATE() - INTERVAL $days DAY LIMIT 10000")
		->and($limit)->toBe(10000);
})->with([
	'the raw retention is longer'  => [90],
	'the NBAR retention is longer' => [0],
]);

it('bounds the SonicWall maps by exporter and by entry, dropping the oldest', function () {
	$map = [];

	for ($e = 0; $e < 70; $e++) {
		flowview_app_bounded_map($map, "192.0.2.$e", 1, 'applications');
	}

	expect($map)->toHaveCount(64)->not->toHaveKey('192.0.2.0')->toHaveKey('192.0.2.69');

	for ($i = 0; $i < 1030; $i++) {
		flowview_app_bounded_map($map, '192.0.2.69', 1000 + $i, "column $i");
	}

	expect($map['192.0.2.69'])->toHaveCount(1024)->not->toHaveKey(1)->not->toHaveKey(1005)->toHaveKey(1006)->toHaveKey(2029);
	expect($map['192.0.2.69'][2029])->toBe('column 1029');
});

it('records once a day that a cached application was seen', function () {
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 93, 'name' => 'seen']);

	$identity = ['namespace' => 'pen4244', 'scope' => '', 'key' => '1'];

	expect(flowview_app_lookup($identity, 'learned', '2026-12-05'))->toBe(93);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-05'))->toBe(93);

	// the row is still there on the next day
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 93]);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-06'))->toBe(93);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-06'))->toBe(93);

	// read and marked seen on the first day, then marked and checked once on the next, from the cache
	expect(array_column($GLOBALS['__test_db_calls'], 'fn'))->toBe(['db_fetch_row_prepared', 'db_execute_prepared', 'db_execute_prepared', 'db_fetch_row_prepared']);
	expect($GLOBALS['__test_db_calls'][2]['params'])->toBe([93]);
});

it('learns an application again when the retention removed the row of its cached id', function () {
	$identity = ['namespace' => 'pen4245', 'scope' => '', 'key' => '1'];

	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 94, 'name' => 'gone']);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-05'))->toBe(94);

	$GLOBALS['__test_db_calls'] = [];

	// the check and the lookup find no row, then the added one is read back
	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	plugin_test_queue_db_result('db_fetch_row_prepared', []);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 95]);
	expect(flowview_app_lookup($identity, 'learned', '2027-03-01'))->toBe(95);
	expect(plugin_test_db_calls('db_execute_prepared', 'INSERT IGNORE INTO plugin_flowview_applications'))->toHaveCount(1);

	$GLOBALS['__test_db_calls'] = [];

	expect(flowview_app_lookup($identity, 'learned', '2027-03-01'))->toBe(95)
		->and($GLOBALS['__test_db_calls'])->toBe([]);
});

it('keeps a cached id when another collector marked the application seen today', function () {
	$identity = ['namespace' => 'pen4246', 'scope' => '', 'key' => '1'];

	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 96, 'name' => 'shared']);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-05'))->toBe(96);

	$GLOBALS['__test_db_calls'] = [];

	// the update changes no row, and the row is there
	plugin_test_queue_db_result('db_affected_rows', 0);
	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 96]);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-06'))->toBe(96);
	expect(array_column($GLOBALS['__test_db_calls'], 'fn'))->toBe(['db_execute_prepared', 'db_fetch_row_prepared']);
});

it('keeps a cached id when the check for its row fails', function () {
	$identity = ['namespace' => 'pen4247', 'scope' => '', 'key' => '1'];

	plugin_test_queue_db_result('db_fetch_row_prepared', ['id' => 97, 'name' => 'kept']);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-05'))->toBe(97);

	$GLOBALS['__test_db_calls'] = [];

	plugin_test_queue_db_result('db_execute_prepared', false);
	plugin_test_queue_db_result('db_fetch_row_prepared', false);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-06'))->toBe(97);
	expect(flowview_app_lookup($identity, 'learned', '2026-12-06'))->toBe(97);

	// no lookup or insert, and no further query that day
	expect(array_column($GLOBALS['__test_db_calls'], 'fn'))->toBe(['db_execute_prepared', 'db_fetch_row_prepared']);
});
