<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The queries of the CIDR/Routes page, each answered from an index of the
 * route table.
 */

beforeAll(function () {
	flowview_test_load(dirname(__DIR__, 2) . '/includes/database.php');
	flowview_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
});

beforeEach(function () {
	plugin_test_reset();
});

it('sorts by the columns of the index that keeps the routes in order', function () {
	expect(flowview_irr_route_order('route', 'asc'))->toBe('`family` ASC, `route_start` ASC, `prefix_len` ASC, `source` ASC, `origin` ASC')
		->and(flowview_irr_route_order('origin', 'DESC'))->toBe('`origin_asn` DESC, `family` DESC, `route_start` DESC, `prefix_len` DESC, `source` DESC')
		->and(flowview_irr_route_order('descr', 'sideways'))->toBe(flowview_irr_route_order('route', 'ASC'));
});

it('cuts an address to a prefix length, or fills in the rest for the last address', function () {
	expect(flowview_irr_route_prefix(inet_pton('192.0.2.77'), 24))->toBe('c0000200')
		->and(flowview_irr_route_prefix(inet_pton('192.0.2.77'), 24, true))->toBe('c00002ff')
		->and(flowview_irr_route_prefix(inet_pton('192.0.2.77'), 0))->toBe('00000000')
		->and(flowview_irr_route_prefix(inet_pton('192.0.2.77'), 27))->toBe('c0000240')
		->and(flowview_irr_route_prefix(inet_pton('2001:db8::1'), 32, true))->toBe('20010db8ffffffffffffffffffffffff');
});

describe('a search', function () {
	it('is nothing when empty', function () {
		expect(flowview_irr_route_search('  '))->toBe(['', []]);
	});

	it('finds the routes of an AS number, with or without AS', function () {
		expect(flowview_irr_route_search('AS3356'))->toBe(['`origin_asn` = ?', [3356]])
			->and(flowview_irr_route_search('as4294967295'))->toBe(['`origin_asn` = ?', [4294967295]])
			->and(flowview_irr_route_search('13335'))->toBe(['`origin_asn` = ?', [13335]]);
	});

	it('finds the routes that hold an address, one of each length', function () {
		[$where, $params] = flowview_irr_route_search('192.0.2.77');

		expect(substr_count($where, '(`route_start` = ? AND `prefix_len` = ?)'))->toBe(33)
			->and($where)->toStartWith('`family` = ? AND (')->not->toContain('BETWEEN')
			->and($params[0])->toBe(4)
			->and(array_slice($params, 1, 2))->toBe(['00000000', 0])
			->and(array_slice($params, 49, 2))->toBe(['c0000200', 24])
			->and(array_slice($params, -2))->toBe(['c000024d', 32]);
	});

	it('finds the routes that hold a network and those inside it', function () {
		[$where, $params] = flowview_irr_route_search('2001:db8::/32');

		expect(substr_count($where, '(`route_start` = ? AND `prefix_len` = ?)'))->toBe(33)
			->and($where)->toEndWith(' OR (`route_start` BETWEEN ? AND ? AND `prefix_len` > ?))')
			->and($params[0])->toBe(6)
			->and(array_slice($params, -3))->toBe(['20010db8000000000000000000000000', '20010db8ffffffffffffffffffffffff', 32]);
	});

	it('finds the routes that start with the start of an address', function () {
		expect(flowview_irr_route_search('192.0.2'))->toBe(['`route` LIKE ?', ['192.0.2%']])
			->and(flowview_irr_route_search('2001:DB8:'))->toBe(['`route` LIKE ?', ['2001:DB8:%']]);
	});

	it('finds the words of 4 letters or more in the full text index', function () {
		expect(flowview_irr_route_search('Google, LLC-cloud'))->toBe(['(`descr` LIKE ? OR `mnt_by` LIKE ?)', ['%Google, LLC-cloud%', '%Google, LLC-cloud%']])
			->and(flowview_irr_route_search('Google cloud_edge'))->toBe(['MATCH(`descr`, `mnt_by`) AGAINST (? IN BOOLEAN MODE)', ['+Google* +cloud_edge*']]);
	});

	it('looks for shorter text, or a network longer than an address can be, anywhere in the description or maintainer', function () {
		expect(flowview_irr_route_search('IBM 50%_off\\'))->toBe(['(`descr` LIKE ? OR `mnt_by` LIKE ?)', ['%IBM 50\\%\\_off\\\\%', '%IBM 50\\%\\_off\\\\%']])
			->and(flowview_irr_route_search('10.0.0.0/33')[0])->toBe('(`descr` LIKE ? OR `mnt_by` LIKE ?)');
	});
});

it('adds the version and the registry to a search', function () {
	expect(flowview_irr_route_where('', '-1', '-1'))->toBe(['', []])
		->and(flowview_irr_route_where('AS1', '1', 'RIPE'))->toBe(['WHERE (`origin_asn` = ?) AND `family` = ? AND `source` = ?', [1, 6, 'RIPE']])
		->and(flowview_irr_route_where('', '0', '-1'))->toBe(['WHERE `family` = ?', [4]]);
});

describe('a page of routes', function () {
	it('reads in full only the routes it shows, in their order, and tells whether more follow', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [
			['route' => '192.0.2.0/24', 'source' => 'RADB', 'origin' => 'AS1'],
			['route' => '192.0.2.0/24', 'source' => 'RIPE', 'origin' => 'AS1'],
			['route' => '198.51.100.0/24', 'source' => 'ARIN', 'origin' => 'AS2'],
		]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [
			['route' => '192.0.2.0/24', 'source' => 'RIPE', 'origin' => 'AS1', 'descr' => 'b'],
			['route' => '192.0.2.0/24', 'source' => 'RADB', 'origin' => 'AS1', 'descr' => 'a'],
		]);

		$page  = flowview_irr_route_page('WHERE `family` = ?', [4], '`family` ASC', 3, 2);
		$calls = plugin_test_db_calls('db_fetch_assoc_prepared', 'plugin_flowview_irr_route');

		expect($page)->toBe(['rows' => [
				['route' => '192.0.2.0/24', 'source' => 'RADB', 'origin' => 'AS1', 'descr' => 'a'],
				['route' => '192.0.2.0/24', 'source' => 'RIPE', 'origin' => 'AS1', 'descr' => 'b'],
			], 'more' => true])
			->and($calls[0]['sql'])->toContain('WHERE `family` = ?', 'ORDER BY `family` ASC', 'LIMIT 4, 3')
			->and($calls[1]['params'])->toBe(['192.0.2.0/24', 'RADB', 'AS1', '192.0.2.0/24', 'RIPE', 'AS1']);
	});

	it('is empty after the last route, without reading any in full', function () {
		expect(flowview_irr_route_page('', [], '`family` ASC', 9, 30))->toBe(['rows' => [], 'more' => false])
			->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'plugin_flowview_irr_route'))->toHaveCount(1);
	});

	it('leaves out a route the import removed between its two reads', function () {
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [
			['route' => '192.0.2.0/24', 'source' => 'RADB', 'origin' => 'AS1'],
			['route' => '198.51.100.0/24', 'source' => 'ARIN', 'origin' => 'AS2'],
		]);
		plugin_test_queue_db_result('db_fetch_assoc_prepared', [
			['route' => '198.51.100.0/24', 'source' => 'ARIN', 'origin' => 'AS2', 'descr' => 'kept'],
		]);

		expect(flowview_irr_route_page('', [], '`family` ASC', 1, 30))->toBe(['rows' => [
			['route' => '198.51.100.0/24', 'source' => 'ARIN', 'origin' => 'AS2', 'descr' => 'kept'],
		], 'more' => false]);
	});
});

it('never counts the routes: the bar offers Next only when another route follows', function () {
	expect(flowview_irr_route_nav(3, 30, 30, true))->toBe([30, false])
		->and(flowview_irr_route_nav(4, 30, 30, false))->toBe([29, false])
		->and(flowview_irr_route_nav(4, 30, 7, false))->toBe([7, false])
		->and(flowview_irr_route_nav(1, 30, 30, false))->toBe([30, true])
		->and(flowview_irr_route_nav(1, 30, 12, false))->toBe([12, true]);
});

it('lists the registries that publish each route of a page', function () {
	plugin_test_queue_db_result('db_fetch_assoc_prepared', [
		['route' => '192.0.2.0/24', 'source' => 'RADB'],
		['route' => '198.51.100.0/24', 'source' => 'RADB'],
		['route' => '192.0.2.0/24', 'source' => 'RIPE'],
	]);

	expect(flowview_irr_route_sources([['route' => '192.0.2.0/24'], ['route' => '198.51.100.0/24'], ['route' => '192.0.2.0/24']]))
		->toBe(['192.0.2.0/24' => ['RADB', 'RIPE'], '198.51.100.0/24' => ['RADB']])
		->and(plugin_test_db_calls('db_fetch_assoc_prepared', 'plugin_flowview_irr_route')[0]['params'])->toBe(['192.0.2.0/24', '198.51.100.0/24'])
		->and(flowview_irr_route_sources([]))->toBe([]);
});
