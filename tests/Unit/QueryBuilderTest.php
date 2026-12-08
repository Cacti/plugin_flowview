<?php

beforeEach(function () {
	plugin_test_reset();
	date_default_timezone_set('UTC');
});

it('binds every numeric filter value instead of interpolating it', function () {
	$params = array('existing');
	$where = get_numeric_filter('WHERE `listener_id` = ?', $params, array('6', ' 17 ', 'invalid'), 'protocol');

	expect($where)->toBe('WHERE `listener_id` = ? AND `protocol` IN (?, ?)')
		->and($params)->toBe(array('existing', '6', '17'))
		->and($where)->not->toContain('17');
});

it('does not modify an empty numeric filter and fails closed on invalid input', function () {
	$params = array();
	expect(get_numeric_filter('', $params, '', 'protocol'))->toBe('')
		->and(get_numeric_filter('', $params, 'invalid,also-invalid', 'protocol'))->toBe('WHERE 1 = 0')
		->and(get_numeric_filter('WHERE `listener_id` = ?', $params, 'invalid', 'protocol'))->toBe('WHERE `listener_id` = ? AND 1 = 0')
		->and($params)->toBe(array());
});

it('builds address predicates with bound IPv4 and IPv6 values', function () {
	$params = array();
	$where = get_ip_filter('', $params, '192.0.2.1,2001:db8::1', 'src_addr');

	expect($where)->toBe('WHERE ((`src_addr` = INET6_ATON(?)) OR (`src_addr` = INET6_ATON(?)))')
		->and($params)->toBe(array('192.0.2.1', '2001:db8::1'));
});

it('rejects invalid addresses with a fail-closed predicate', function () {
	$params = array();
	expect(get_ip_filter('', $params, 'not-an-address', 'src_addr'))->toBe('WHERE 1 = 0')
		->and(get_ip_filter('WHERE `listener_id` = ?', $params, 'also-invalid', 'src_addr'))->toBe('WHERE `listener_id` = ? AND 1 = 0')
		->and($params)->toBe(array())
		->and($GLOBALS['__test_messages'])->toHaveCount(2);
});

it('keeps valid addresses when another list entry is invalid', function () {
	$params = array();
	$where = get_ip_filter('', $params, '192.0.2.1,bogus', 'src_addr');

	expect($where)->toBe('WHERE ((`src_addr` = INET6_ATON(?)))')
		->and($params)->toBe(array('192.0.2.1'))
		->and($GLOBALS['__test_messages'])->toHaveCount(1);
});

it('fails closed when a CIDR prefix is invalid', function () {
	$params = array();

	expect(get_ip_filter('', $params, '192.0.2.0/99', 'src_addr'))->toBe('WHERE 1 = 0')
		->and($params)->toBe(array())
		->and($GLOBALS['__test_messages'])->toHaveCount(1);
});

it('rejects malformed CIDRs before conversion in report queries', function ($value) {
	$params = ['existing'];

	expect(get_ip_filter('WHERE listener_id = ?', $params, $value, 'src_addr'))->toBe('WHERE listener_id = ? AND 1 = 0')
		->and($params)->toBe(['existing'])
		->and($GLOBALS['__test_messages'])->toHaveCount(1);
})->with([
	'192.0.2.1/-1', '-2001:db8::/-1', '192.0.2.1/', '192.0.2.1/1.5',
	'192.0.2.1/24/1', '2001:db8::/129', 'invalid/24', '192.0.2.0/255.255.255.0',
]);

it('binds CIDR masks and network addresses', function () {
	$params = array();
	$where = get_ip_filter('', $params, '192.0.2.0/24', 'dst_addr');

	expect($where)->toContain('LENGTH(`dst_addr`) = ?')
		->and($where)->toContain('`dst_addr` BETWEEN INET6_ATON(?) AND INET6_ATON(?)')
		->and($params)->toBe(array(4, '192.0.2.0', '192.0.2.255'));
});

it('computes the full IPv6 CIDR range', function () {
	$params = array();
	get_ip_filter('', $params, '2001:db8::/64', 'dst_addr');

	expect($params)->toBe(array(16, '2001:db8::', '2001:db8::ffff:ffff:ffff:ffff'));
});

// #213
it('splits Filter entries into the ones to match and the ones to exclude', function () {
	expect(flowview_filter_entries(' 80, -443 ,, - , -8080'))->toBe(['include' => ['80'], 'exclude' => ['443', '8080']])
		->and(flowview_filter_entries(array('6', '-17')))->toBe(['include' => ['6'], 'exclude' => ['17']])
		->and(flowview_filter_entries(''))->toBe(['include' => [], 'exclude' => []]);
});

it('excludes numbers with a leading dash', function () {
	$params = array();

	expect(get_numeric_filter('', $params, '-53', 'dst_port'))->toBe('WHERE `dst_port` NOT IN (?)')
		->and(get_numeric_filter('WHERE `listener_id` = ?', $params, '80, 443, -8080', 'dst_port'))->toBe('WHERE `listener_id` = ? AND `dst_port` IN (?, ?) AND `dst_port` NOT IN (?)')
		->and($params)->toBe(array('53', '80', '443', '8080'));

	// excluded entries that are not numbers match nothing, as included ones do
	$params = array();

	expect(get_numeric_filter('', $params, '-abc', 'dst_port'))->toBe('WHERE 1 = 0')
		->and(get_numeric_filter('', $params, '80,-abc', 'dst_port'))->toBe('WHERE 1 = 0')
		->and(get_numeric_filter('', $params, ',', 'dst_port'))->toBe('WHERE 1 = 0');
});

it('does not filter on an empty address list', function () {
	$params = array();

	expect(get_ip_filter('WHERE `listener_id` = ?', $params, '', 'src_addr'))->toBe('WHERE `listener_id` = ?')
		->and($params)->toBe(array());
});

it('excludes addresses and ranges with a leading dash', function () {
	$params = array();

	expect(get_ip_filter('', $params, '-192.0.2.1', 'src_addr'))->toBe('WHERE NOT ((`src_addr` = INET6_ATON(?)))')
		->and($params)->toBe(array('192.0.2.1'));

	$params = array();
	$where  = get_ip_filter('WHERE `listener_id` = ?', $params, '192.0.2.0/24, -192.0.2.10, -2001:db8::/32', 'dst_addr');

	expect($where)->toBe('WHERE `listener_id` = ? AND ((LENGTH(`dst_addr`) = ? AND `dst_addr` BETWEEN INET6_ATON(?) AND INET6_ATON(?))) AND NOT ((`dst_addr` = INET6_ATON(?)) OR (LENGTH(`dst_addr`) = ? AND `dst_addr` BETWEEN INET6_ATON(?) AND INET6_ATON(?)))')
		->and($params)->toBe(array(4, '192.0.2.0', '192.0.2.255', '192.0.2.10', 16, '2001:db8::', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'));

	// an invalid exclusion matches nothing rather than everything
	$params = array();

	expect(get_ip_filter('', $params, '192.0.2.1,-bogus', 'src_addr'))->toBe('WHERE 1 = 0')
		->and(get_ip_filter('', $params, ' , ', 'src_addr'))->toBe('WHERE 1 = 0');
});

it('binds no parameters for a field that matches nothing, so the placeholders and parameters agree', function () {
	$params = array('existing');

	expect(get_numeric_filter('WHERE `listener_id` = ?', $params, '80,-abc', 'dst_port'))->toBe('WHERE `listener_id` = ? AND 1 = 0')
		->and($params)->toBe(array('existing'));

	$params = array('existing');

	expect(get_ip_filter('WHERE `listener_id` = ?', $params, '192.0.2.1,-bogus', 'src_addr'))->toBe('WHERE `listener_id` = ? AND 1 = 0')
		->and($params)->toBe(array('existing'));
});

it('treats excluding ICMP (-1) as a change of the protocols, as only 0 means any', function () {
	expect(flowview_filter_change_is_material(array('id' => 1, 'protocols' => ''), array('protocols' => '-1')))->toBeTrue()
		->and(flowview_filter_change_is_material(array('id' => 1, 'protocols' => '0'), array('protocols' => '')))->toBeFalse()
		->and(flowview_filter_change_is_material(array('id' => 1, 'device_id' => '-1'), array('device_id' => '0')))->toBeFalse();
});

it('saves excluded protocols with a dash and shows them as selected with Exclude checked', function () {
	expect(flowview_filter_protocols_value(array('6', '17', '0', 'x'), false))->toBe('6, 17')
		->and(flowview_filter_protocols_value(array('1', '50'), true))->toBe('-1, -50')
		->and(flowview_filter_protocols_value('6', true))->toBe('')
		->and(flowview_filter_protocols_form('-1, -50'))->toBe(['protocols' => '1, 50', 'protocols_exclude' => 'on'])
		->and(flowview_filter_protocols_form('6, 17'))->toBe(['protocols' => '6, 17', 'protocols_exclude' => ''])
		->and(flowview_filter_protocols_form(''))->toBe(['protocols' => '', 'protocols_exclude' => '']);

	$params = array();

	expect(get_numeric_filter('', $params, '-1, -50', 'protocol'))->toBe('WHERE `protocol` NOT IN (?, ?)');
});

it('builds each supported temporal filter contract', function ($rangeType, $expectedSql, $expectedParams) {
	$params = array();
	$sql = get_date_filter('', $params, 1704067200, 1704070800, $rangeType);

	expect($sql)->toBe($expectedSql)
		->and($params)->toBe($expectedParams);
})->with(array(
	array(1, '(`end_time` >= ? AND `start_time` <= ?)', array('2024-01-01 00:00:00', '2024-01-01 01:00:00')),
	array(2, '(`end_time` BETWEEN ? AND ?)', array('2024-01-01 00:00:00', '2024-01-01 01:00:00')),
	array(3, '(`start_time` BETWEEN ? AND ?)', array('2024-01-01 00:00:00', '2024-01-01 01:00:00')),
	array(4, '(`start_time` BETWEEN ? AND ? AND `end_time` BETWEEN ? AND ?)', array('2024-01-01 00:00:00', '2024-01-01 01:00:00', '2024-01-01 00:00:00', '2024-01-01 01:00:00')),
));

it('stores every temporal filter with the window start and end first', function ($rangeType) {
	// The run statistics query reads map_range_params[0] and [1] as the
	// window bounds for the shard cache lookup.
	$params = array();
	get_date_filter('', $params, 1704067200, 1704070800, $rangeType);

	expect(array_slice($params, 0, 2))->toBe(array('2024-01-01 00:00:00', '2024-01-01 01:00:00'));
})->with(array(1, 2, 3, 4));
