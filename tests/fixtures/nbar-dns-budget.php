<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
// Run only as a child process of the isolated unit test suite.
if (PHP_SAPI !== 'cli' || count($argv) !== 3) {
	exit(1);
}
require(dirname(__DIR__) . '/bootstrap-unit.php');
$scenario  = $argv[1];
$directory = $argv[2];
$driver    = function_exists('pcov\\start') ? 'pcov' : (function_exists('xdebug_start_code_coverage') ? 'xdebug' : '');

if ($driver === 'pcov') {
	\pcov\start();
} elseif ($driver === 'xdebug') {
	xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
}
register_shutdown_function(static function () use ($directory, $driver) {
	$coverage = [];

	if ($driver === 'pcov') {
		\pcov\stop();
		$coverage = \pcov\collect();
	} elseif ($driver === 'xdebug') {
		$coverage = xdebug_get_code_coverage();
		xdebug_stop_code_coverage();
	}
	file_put_contents($directory . '/result.json', json_encode(['session' => $_SESSION ?? [], 'calls' => $GLOBALS['__test_db_calls'] ?? [], 'coverage' => $coverage, 'status' => http_response_code()]));
});

class Net_DNS2_Resolver {
	public $timeout;
	public static int $queries = 0;
	public static array $options = [];
	public function __construct(array $options) {
		if (($options['nameservers'][0] ?? '') === 'not-an-address') {
			throw new Exception('invalid nameserver entry: not-an-address');
		}

		self::$options = $options;
	}
	public function query(string $ip, string $type): object {
		self::$queries++;

		return (object) ['answer' => $type === 'PTR' && $ip === '192.0.2.251' ? [(object) ['ptrdname' => 'host.example.']] : []];
	}
}
flowview_test_load(dirname(__DIR__, 2) . '/setup.php');
flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_common.php');
flowview_test_load(dirname(__DIR__, 2) . '/includes/nbar_dns.php');
$GLOBALS['fv_nbar_preferences'] = ['dns' => '1'];

if ($scenario === 'budget') {
	fv_nbar_dns('192.0.2.249');
	usleep(1100000);
	print json_encode(['name' => fv_nbar_dns('192.0.2.250'), 'queries' => Net_DNS2_Resolver::$queries]);
} elseif ($scenario === 'bad-server') {
	$GLOBALS['__test_config']['flowview_dns_method']  = 1;
	$GLOBALS['__test_config']['settings_dns_primary'] = 'not-an-address';

	print json_encode(['names' => [fv_nbar_dns('192.0.2.251'), fv_nbar_dns('192.0.2.252')], 'queries' => Net_DNS2_Resolver::$queries, 'log' => $GLOBALS['__test_cacti_log'] ?? []]);
} else {
	// Hostname Resolution 0, 1 or 2, with the Mail/Reporting/DNS servers and a 2.5 second timeout set
	$GLOBALS['__test_config']['flowview_dns_method']    = (int) substr($scenario, -1);
	$GLOBALS['__test_config']['settings_dns_primary']   = '198.51.100.53';
	$GLOBALS['__test_config']['settings_dns_secondary'] = '';
	$GLOBALS['__test_config']['settings_dns_timeout']   = 2500;

	$name     = fv_nbar_dns('192.0.2.251');
	$resolver = (new ReflectionFunction('fv_nbar_dns'))->getStaticVariables()['resolver'];

	print json_encode(['name' => $name, 'queries' => Net_DNS2_Resolver::$queries, 'options' => Net_DNS2_Resolver::$options, 'timeout' => $resolver->timeout ?? null]);
}
