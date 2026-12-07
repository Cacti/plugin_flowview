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

/*
 * Address enrichment from local databases the administrator provides.
 *
 * plugin_flowview_geo_asn maps address ranges to an AS number and name, and
 * plugin_flowview_geo_country maps them to a country.  Both are loaded by
 * cli/geo_import.php from IP2Location LITE CSV files (DB1 and ASN, IPv4 or
 * IPv6) or from a generic CIDR CSV file.  Addresses are kept in INET6_ATON()
 * form, as the raw flow partitions keep src_addr and dst_addr: 4 bytes for
 * IPv4, and 16 bytes for IPv6.
 *
 * The collector fills in the AS number of a flow its exporter left at 0, and
 * the reports show the AS name and the country of the addresses they list.
 */

if (!defined('FLOWVIEW_GEO_CACHE_SIZE')) {
	// the addresses the collector keeps the answer for, so it does not query per flow
	define('FLOWVIEW_GEO_CACHE_SIZE', 50000);
	// the rows of one INSERT while loading a file
	define('FLOWVIEW_GEO_BATCH', 1000);
	// the matches the AS number auto-complete returns
	define('FLOWVIEW_GEO_SUGGEST_LIMIT', 20);
	// the lock that admits one import at a time
	define('FLOWVIEW_GEO_LOCK_TTL', 7200);
}

/**
 * The enrichment tables, by the type of data they hold.
 *
 * @return array<string, array{table: string, columns: array<int, string>}>
 */
function flowview_geo_tables(): array {
	return [
		'asn'     => ['table' => 'plugin_flowview_geo_asn',     'columns' => ['asn', 'as_name']],
		'country' => ['table' => 'plugin_flowview_geo_country', 'columns' => ['country_code', 'country_name']],
	];
}

/**
 * Create the enrichment tables in the FlowView database.
 *
 * @return void
 */
function flowview_geo_create_tables(): void {
	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_geo_asn` (
		`ip_from` varbinary(16) NOT NULL,
		`ip_to` varbinary(16) NOT NULL,
		`asn` int(10) unsigned NOT NULL DEFAULT '0',
		`as_name` varchar(128) NOT NULL DEFAULT '',
		PRIMARY KEY (`ip_from`),
		KEY `asn` (`asn`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Plugin Flowview - AS Number and Name of Address Ranges'");

	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_geo_country` (
		`ip_from` varbinary(16) NOT NULL,
		`ip_to` varbinary(16) NOT NULL,
		`country_code` char(2) NOT NULL DEFAULT '',
		`country_name` varchar(64) NOT NULL DEFAULT '',
		PRIMARY KEY (`ip_from`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Plugin Flowview - Country of Address Ranges'");
}

/**
 * Convert an unsigned decimal integer of up to 128 bits, as the IP2Location
 * files write addresses, to 16 big-endian bytes.  It needs neither GMP nor
 * bcmath: the number is read 9 digits at a time into four 32 bit limbs.
 *
 * @param string $decimal The number
 *
 * @return string|false The 16 bytes, or false when it is not such a number
 */
function flowview_geo_dec_to_bin(string $decimal): string|false {
	$decimal = trim($decimal);

	if (!preg_match('/^\d{1,40}$/', $decimal)) {
		return false;
	}

	// least significant limb first
	$limbs = [0, 0, 0, 0];

	foreach (str_split(str_pad($decimal, (int) ceil(strlen($decimal) / 9) * 9, '0', STR_PAD_LEFT), 9) as $chunk) {
		$carry = (int) $chunk;

		for ($i = 0; $i < 4; $i++) {
			$value     = $limbs[$i] * 1000000000 + $carry;
			$limbs[$i] = $value & 0xFFFFFFFF;
			$carry     = $value >> 32;
		}

		if ($carry > 0) {
			return false;
		}
	}

	return pack('N4', $limbs[3], $limbs[2], $limbs[1], $limbs[0]);
}

/**
 * Store a range in INET6_ATON() form.  A range inside the IPv4-mapped
 * ::ffff:0:0/96 block becomes 4 byte IPv4, as do the plain 32 bit numbers of
 * an IPv4 file when $small_is_ipv4 is set.
 *
 * @param string $from          16 bytes
 * @param string $to            16 bytes
 * @param bool   $small_is_ipv4 Whether a range below 2^32 is IPv4
 *
 * @return array{0: string, 1: string}|null The range, or null when it is reversed
 */
function flowview_geo_normalize_range(string $from, string $to, bool $small_is_ipv4): ?array {
	$mapped = str_repeat("\0", 10) . "\xff\xff";
	$zero   = str_repeat("\0", 12);

	$from_prefix = substr($from, 0, 12);
	$to_prefix   = substr($to, 0, 12);

	if (($from_prefix === $mapped && $to_prefix === $mapped) || ($small_is_ipv4 && $from_prefix === $zero && $to_prefix === $zero)) {
		$from = substr($from, 12);
		$to   = substr($to, 12);
	}

	return strcmp($from, $to) <= 0 ? [$from, $to] : null;
}

/**
 * The range of two decimal addresses, as the IP2Location files have them.
 *
 * @param string $from
 * @param string $to
 *
 * @return array{0: string, 1: string}|null
 */
function flowview_geo_decimal_range(string $from, string $to): ?array {
	$from = flowview_geo_dec_to_bin($from);
	$to   = flowview_geo_dec_to_bin($to);

	if ($from === false || $to === false) {
		return null;
	}

	return flowview_geo_normalize_range($from, $to, true);
}

/**
 * The range of a network in CIDR notation, such as 192.0.2.0/24 or
 * 2001:db8::/32.  A network without a length is the one address.
 *
 * @param string $cidr
 *
 * @return array{0: string, 1: string}|null
 */
function flowview_geo_cidr_range(string $cidr): ?array {
	$parts   = explode('/', trim($cidr), 2);
	$address = trim($parts[0]);

	if (filter_var($address, FILTER_VALIDATE_IP) === false) {
		return null;
	}

	$ip   = (string) inet_pton($address);
	$max  = strlen($ip) * 8;
	$bits = isset($parts[1]) ? trim($parts[1]) : (string) $max;

	if (!ctype_digit($bits) || (int) $bits > $max) {
		return null;
	}

	$bits = (int) $bits;
	$mask = str_repeat("\xff", intdiv($bits, 8));

	if ($bits % 8) {
		$mask .= chr((0xff << (8 - ($bits % 8))) & 0xff);
	}

	$mask = str_pad($mask, strlen($ip), "\0");

	$from = $ip & $mask;
	$to   = $ip | ~$mask;

	if (strlen($ip) == 4) {
		return [$from, $to];
	}

	return flowview_geo_normalize_range($from, $to, false);
}

/**
 * An address in INET6_ATON() form, with an IPv4-mapped IPv6 address as IPv4.
 *
 * @param string $address
 *
 * @return string|null
 */
function flowview_geo_addr_bin(string $address): ?string {
	$address = trim($address);

	if (filter_var($address, FILTER_VALIDATE_IP) === false) {
		return null;
	}

	$ip = (string) inet_pton($address);

	if (strlen($ip) == 16 && substr($ip, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
		return substr($ip, 12);
	}

	return $ip;
}

/**
 * Parse one line of an import file into the row to store.
 *
 * The line is a range of two decimal addresses (IP2Location LITE), or one
 * network in CIDR notation, followed by the data:
 *
 *   asn:     ip_from,ip_to,cidr,asn,as_name    or  network/len,asn,as_name
 *   country: ip_from,ip_to,code,country_name   or  network/len,code[,country_name]
 *
 * A header line, a comment, and a range IP2Location has no data for ('-')
 * give null.
 *
 * @param array<int, string|null> $fields The fields of the line
 * @param string                  $type   asn or country
 *
 * @return array{0: string, 1: string, 2: string|int, 3: string}|null
 */
function flowview_geo_parse_row(array $fields, string $type): ?array {
	$fields = array_map(fn ($field) => trim((string) $field), $fields);

	if (count($fields) < 2) {
		return null;
	}

	if (strpos($fields[0], '/') !== false) {
		$range = flowview_geo_cidr_range($fields[0]);
		$rest  = array_slice($fields, 1);
	} elseif (ctype_digit($fields[0]) && ctype_digit($fields[1])) {
		$range = flowview_geo_decimal_range($fields[0], $fields[1]);
		$rest  = array_slice($fields, 2);

		// the cidr column of the IP2Location ASN file
		if ($type == 'asn' && count($rest) >= 3 && strpos($rest[0], '/') !== false) {
			$rest = array_slice($rest, 1);
		}
	} else {
		return null;
	}

	if ($range === null || !isset($rest[0])) {
		return null;
	}

	$name = $rest[1] ?? '';

	if ($type == 'asn') {
		$asn = preg_replace('/^AS/i', '', $rest[0]);

		if (!ctype_digit($asn) || (int) $asn < 1 || (int) $asn > 4294967295) {
			return null;
		}

		return [$range[0], $range[1], (int) $asn, mb_substr($name, 0, 128)];
	}

	$code = strtoupper($rest[0]);

	if (!preg_match('/^[A-Z]{2}$/', $code)) {
		return null;
	}

	return [$range[0], $range[1], $code, mb_substr($name, 0, 64)];
}

/**
 * Insert parsed rows into a table, in one statement.
 *
 * @param string                                           $table
 * @param array<int, string>                               $columns
 * @param array<int, array{0: string, 1: string, 2: string|int, 3: string}> $rows
 *
 * @return bool
 */
function flowview_geo_insert_rows(string $table, array $columns, array $rows): bool {
	$params = [];

	foreach ($rows as $row) {
		array_push($params, ...$row);
	}

	$values = implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?)'));

	return flowview_db_execute_prepared("INSERT IGNORE INTO `$table`
		(ip_from, ip_to, " . implode(', ', $columns) . ")
		VALUES $values",
		$params) !== false;
}

/**
 * Load a file into an enrichment table.  The rows go into a staging table
 * first, which then replaces the table with one RENAME TABLE, so a lookup
 * never sees a half loaded table.  A file without any usable row leaves the
 * table as it was.
 *
 * @param string $type asn or country
 * @param string $file The CSV file
 *
 * @return array{rows: int, skipped: int}|false
 */
function flowview_geo_import(string $type, string $file): array|false {
	$tables = flowview_geo_tables();

	if (!isset($tables[$type])) {
		return false;
	}

	$handle = is_readable($file) ? fopen($file, 'r') : false;

	if ($handle === false) {
		cacti_log(sprintf('GEO IMPORT: ERROR: Unable to open the %s file %s', $type, $file), false, 'FLOWVIEW');

		return false;
	}

	$table   = $tables[$type]['table'];
	$columns = $tables[$type]['columns'];
	$stage   = $table . '_load';
	$old     = $table . '_old';

	flowview_geo_create_tables();

	flowview_db_execute("DROP TABLE IF EXISTS `$stage`");
	flowview_db_execute("CREATE TABLE `$stage` LIKE `$table`");

	$rows    = 0;
	$skipped = 0;
	$batch   = [];
	$failed  = false;

	while (!$failed && ($fields = fgetcsv($handle, 0, ',', '"', '')) !== false) {
		$row = flowview_geo_parse_row($fields, $type);

		if ($row === null) {
			$skipped++;

			continue;
		}

		$batch[] = $row;
		$rows++;

		if (count($batch) >= FLOWVIEW_GEO_BATCH) {
			$failed = !flowview_geo_insert_rows($stage, $columns, $batch);
			$batch  = [];
		}
	}

	fclose($handle);

	if (!$failed && count($batch)) {
		$failed = !flowview_geo_insert_rows($stage, $columns, $batch);
	}

	if ($failed || $rows == 0) {
		flowview_db_execute("DROP TABLE IF EXISTS `$stage`");

		cacti_log(sprintf('GEO IMPORT: ERROR: The %s file %s was not loaded, %s', $type, $file, $failed ? 'as storing its rows failed' : 'as it has no usable rows'), false, 'FLOWVIEW');

		return false;
	}

	flowview_db_execute("DROP TABLE IF EXISTS `$old`");

	if (flowview_db_execute("RENAME TABLE `$table` TO `$old`, `$stage` TO `$table`") === false) {
		flowview_db_execute("DROP TABLE IF EXISTS `$stage`");

		return false;
	}

	flowview_db_execute("DROP TABLE IF EXISTS `$old`");

	flowview_geo_cache_reset();

	return ['rows' => $rows, 'skipped' => $skipped];
}

/**
 * Read the arguments of cli/geo_import.php.
 *
 * @param array<int, string> $args The arguments, without the script name
 *
 * @return array{type: string, file: string, show: string, status: int|null}
 *   show is version or help when that is to be printed, and status the exit
 *   status when the run ends without an import
 */
function flowview_geo_cli_args(array $args): array {
	$options = ['type' => '', 'file' => '', 'show' => '', 'status' => null];

	foreach ($args as $parameter) {
		$parts = explode('=', (string) $parameter, 2);
		$value = $parts[1] ?? '';

		switch ($parts[0]) {
			case '--type':
				$options['type'] = strtolower(trim($value));

				break;
			case '--file':
				$options['file'] = trim($value);

				break;
			case '--version':
			case '-V':
			case '-v':
				$options['show']   = 'version';
				$options['status'] = 0;

				break 2;
			case '--help':
			case '-H':
			case '-h':
				$options['show']   = 'help';
				$options['status'] = 0;

				break 2;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;

				$options['show']   = 'help';
				$options['status'] = 1;

				break 2;
		}
	}

	if ($options['status'] === null && (!isset(flowview_geo_tables()[$options['type']]) || $options['file'] === '')) {
		print 'ERROR: You must provide --type=asn or --type=country, and --file' . PHP_EOL . PHP_EOL;

		$options['show']   = 'help';
		$options['status'] = 1;
	}

	return $options;
}

/**
 * Import a file, one import at a time, reporting the result.
 *
 * @param string $type asn or country
 * @param string $file
 *
 * @return int The exit status
 */
function flowview_geo_cli_run(string $type, string $file): int {
	if (!flowview_lock_acquire('flowview_geo_import', FLOWVIEW_GEO_LOCK_TTL)) {
		print 'ERROR: Another import of the enrichment data is running' . PHP_EOL;

		return 1;
	}

	$start  = microtime(true);
	$result = flowview_geo_import($type, $file);

	flowview_lock_release('flowview_geo_import');

	if ($result === false) {
		print "ERROR: The $type file $file was not loaded, see the Cacti log" . PHP_EOL;

		return 1;
	}

	$message = sprintf('GEO IMPORT: Time:%0.2f Type:%s Rows:%d Skipped:%d File:%s', microtime(true) - $start, $type, $result['rows'], $result['skipped'], basename($file));

	print $message . PHP_EOL;

	cacti_log('STATS ' . $message, false, 'SYSTEM');

	return 0;
}

/**
 * Start an import of each file configured under Settings whose contents
 * changed since it was last loaded.  Called by the poller.
 *
 * @param string $php The PHP binary
 *
 * @return array<int, string> The types an import was started for
 */
function flowview_geo_poller_reload(string $php): array {
	global $config;

	$started = [];

	foreach (array_keys(flowview_geo_tables()) as $type) {
		$file = trim((string) read_config_option("flowview_geo_{$type}_file"));

		if ($file === '' || !is_readable($file)) {
			continue;
		}

		$stamp = filemtime($file) . ':' . filesize($file);

		if ($stamp === (string) read_config_option("flowview_geo_{$type}_loaded")) {
			continue;
		}

		// once per change of the file, even when the import fails
		set_config_option("flowview_geo_{$type}_loaded", $stamp);

		exec_background($php, '-q ' . cacti_escapeshellarg($config['base_path'] . '/plugins/flowview/cli/geo_import.php') . ' --type=' . $type . ' --file=' . cacti_escapeshellarg($file));

		$started[] = $type;
	}

	return $started;
}

/**
 * Forget the looked up addresses and AS names, as after an import.
 *
 * @return void
 */
function flowview_geo_cache_reset(): void {
	$GLOBALS['flowview_geo_cache'] = [];
	$GLOBALS['flowview_geo_names'] = [];
}

/**
 * Look up the enrichment data of an address.  The answers, found or not, are
 * kept for the most recently used FLOWVIEW_GEO_CACHE_SIZE addresses.
 *
 * @param string $type    asn or country
 * @param string $address
 *
 * @return array<string, mixed>|null The data columns, or null when there is none
 */
function flowview_geo_lookup(string $type, string $address): ?array {
	$tables = flowview_geo_tables();
	$bin    = flowview_geo_addr_bin($address);

	if ($bin === null || !isset($tables[$type])) {
		return null;
	}

	$GLOBALS['flowview_geo_cache'] ??= [];

	$cache = &$GLOBALS['flowview_geo_cache'];
	$key   = $type . ':' . $bin;

	if (array_key_exists($key, $cache)) {
		$hit = $cache[$key];

		// the most recently used go last, so the least recently used leave first
		unset($cache[$key]);
		$cache[$key] = $hit;

		return $hit;
	}

	// a missing table, before the upgrade made it, is no data
	$row = flowview_db_fetch_row_prepared('SELECT ip_to, ' . implode(', ', $tables[$type]['columns']) . '
		FROM ' . $tables[$type]['table'] . '
		WHERE ip_from <= ?
		AND LENGTH(ip_from) = ?
		ORDER BY ip_from DESC
		LIMIT 1',
		[$bin, strlen($bin)], false);

	$result = null;

	if (is_array($row) && isset($row['ip_to']) && strcmp((string) $row['ip_to'], $bin) >= 0) {
		unset($row['ip_to']);

		$result = $row;
	}

	if (count($cache) >= ($GLOBALS['flowview_geo_cache_size'] ?? FLOWVIEW_GEO_CACHE_SIZE)) {
		unset($cache[array_key_first($cache)]);
	}

	$cache[$key] = $result;

	return $result;
}

/**
 * The AS number of a flow, filled in from the AS table when the exporter
 * sent none and the 'flowview_geo_fill_as' setting is on.  An AS number the
 * exporter sent is always kept.
 *
 * @param mixed  $as      The AS number the exporter sent
 * @param mixed  $address The address of that side of the flow
 *
 * @return mixed
 */
function flowview_geo_fill_as($as, $address) {
	if (!empty($as) || read_config_option('flowview_geo_fill_as') != 'on') {
		return $as;
	}

	$found = flowview_geo_lookup('asn', (string) $address);

	return $found === null ? $as : (int) $found['asn'];
}

/**
 * The names of AS numbers, from the AS table, or else the aut-num objects of
 * the Internet Routing Registry.  Those not known yet are looked up together,
 * and every answer is kept for the request.
 *
 * @param array<int, mixed> $numbers
 *
 * @return array<int, string> The name of each number, '' when there is none
 */
function flowview_geo_as_names(array $numbers): array {
	$GLOBALS['flowview_geo_names'] ??= [];

	$names   = &$GLOBALS['flowview_geo_names'];
	$numbers = array_unique(array_filter(array_map('intval', $numbers), fn ($number) => $number > 0));
	$missing = array_values(array_filter($numbers, fn ($number) => !isset($names[$number])));

	if (count($missing)) {
		$found = [];

		$rows = flowview_db_fetch_assoc_prepared('SELECT asn, MAX(as_name) AS as_name
			FROM plugin_flowview_geo_asn
			WHERE asn IN (' . implode(', ', array_fill(0, count($missing), '?')) . ')
			GROUP BY asn',
			$missing, false);

		foreach (is_array($rows) ? $rows : [] as $row) {
			$found[(int) $row['asn']] = (string) $row['as_name'];
		}

		$unnamed = array_values(array_filter($missing, fn ($number) => ($found[$number] ?? '') === ''));

		if (count($unnamed)) {
			$rows = flowview_db_fetch_assoc_prepared('SELECT aut_num, MAX(as_name) AS as_name
				FROM plugin_flowview_irr_aut_num
				WHERE aut_num IN (' . implode(', ', array_fill(0, count($unnamed), '?')) . ')
				GROUP BY aut_num',
				array_map(fn ($number) => 'AS' . $number, $unnamed), false);

			foreach (is_array($rows) ? $rows : [] as $row) {
				$found[(int) substr((string) $row['aut_num'], 2)] = (string) $row['as_name'];
			}
		}

		foreach ($missing as $number) {
			$names[$number] = $found[$number] ?? '';
		}
	}

	$result = [];

	foreach ($numbers as $number) {
		$result[$number] = $names[$number];
	}

	return $result;
}

/**
 * Look up the AS names of the rows of a report together, before they are
 * drawn one by one.
 *
 * @param array<int, array<string, mixed>> $rows
 *
 * @return void
 */
function flowview_geo_prefetch(array $rows): void {
	$numbers = [];

	foreach ($rows as $row) {
		foreach (['src_as', 'dst_as'] as $column) {
			if (isset($row[$column])) {
				$numbers[] = $row[$column];
			}
		}
	}

	flowview_geo_as_names($numbers);
}

/**
 * The HTML of a report cell with an AS number, and its name when known.
 *
 * @param mixed $as
 *
 * @return string
 */
function flowview_geo_as_cell($as): string {
	$name = flowview_geo_as_names([$as])[(int) $as] ?? '';

	return html_escape((string) $as) . ($name !== '' ? ' (' . html_escape($name) . ')' : '');
}

/**
 * The HTML of a report cell with an address, and its country when the
 * 'flowview_geo_show_country' setting is on and it is known.
 *
 * @param mixed $address
 *
 * @return string
 */
function flowview_geo_addr_cell($address): string {
	$html = html_escape((string) $address);

	if (read_config_option('flowview_geo_show_country') != 'on') {
		return $html;
	}

	$country = flowview_geo_lookup('country', (string) $address);

	if ($country === null) {
		return $html;
	}

	return $html . ' <span class="flowviewCountry" title="' . html_escape((string) $country['country_name']) . '">[' . html_escape((string) $country['country_code']) . ']</span>';
}

/**
 * Validate an AS auto-complete term.  'AS13335' is the number 13335, and a
 * name has to have at least 2 characters.
 *
 * @param string $term
 *
 * @return array{number: bool, value: string}|null
 */
function flowview_geo_asn_term(string $term): ?array {
	$term = trim($term);

	if (preg_match('/^AS(\d+)$/i', $term, $match)) {
		$term = $match[1];
	}

	if ($term === '' || mb_strlen($term) > 64 || preg_match('/[\x00-\x1f\x7f]/', $term)) {
		return null;
	}

	if (ctype_digit($term)) {
		return ['number' => true, 'value' => $term];
	}

	return mb_strlen($term) >= 2 ? ['number' => false, 'value' => $term] : null;
}

/**
 * The AS numbers that start with the term, or whose name contains it, from
 * the AS table and then the aut-num objects of the Internet Routing Registry.
 *
 * @param string $term
 * @param int    $limit
 *
 * @return array<int, array{value: string, label: string}>
 */
function flowview_geo_asn_suggestions(string $term, int $limit = FLOWVIEW_GEO_SUGGEST_LIMIT): array {
	$valid = flowview_geo_asn_term($term);

	if ($valid === null) {
		return [];
	}

	$limit  = max(1, min(FLOWVIEW_GEO_SUGGEST_LIMIT, $limit));
	$escape = addcslashes($valid['value'], '\\%_');
	$name   = '%' . $escape . '%';
	$found  = [];

	if ($valid['number']) {
		$where  = 'CAST(asn AS CHAR) LIKE ? OR as_name LIKE ?';
		$params = [$escape . '%', $name];
	} else {
		$where  = 'as_name LIKE ?';
		$params = [$name];
	}

	$rows = flowview_db_fetch_assoc_prepared('SELECT asn, MAX(as_name) AS as_name
		FROM plugin_flowview_geo_asn
		WHERE ' . $where . '
		GROUP BY asn
		ORDER BY asn
		LIMIT ' . $limit,
		$params, false);

	foreach (is_array($rows) ? $rows : [] as $row) {
		$found[(int) $row['asn']] = (string) $row['as_name'];
	}

	if (count($found) < $limit) {
		if ($valid['number']) {
			$where  = 'aut_num LIKE ? OR as_name LIKE ?';
			$params = ['AS' . $escape . '%', $name];
		} else {
			$where  = 'as_name LIKE ?';
			$params = [$name];
		}

		$rows = flowview_db_fetch_assoc_prepared('SELECT aut_num, MAX(as_name) AS as_name
			FROM plugin_flowview_irr_aut_num
			WHERE ' . $where . '
			GROUP BY aut_num
			ORDER BY aut_num
			LIMIT ' . $limit,
			$params, false);

		foreach (is_array($rows) ? $rows : [] as $row) {
			if (preg_match('/^AS(\d+)$/i', (string) $row['aut_num'], $match) && !isset($found[(int) $match[1]])) {
				$found[(int) $match[1]] = (string) $row['as_name'];
			}
		}
	}

	$suggestions = [];

	foreach (array_slice($found, 0, $limit, true) as $number => $as_name) {
		$suggestions[] = [
			'value' => (string) $number,
			'label' => $number . ($as_name !== '' ? ' - ' . $as_name : ''),
		];
	}

	return $suggestions;
}

/**
 * Answer the AS auto-complete of the Filter editor with JSON.  It only reads,
 * so it is a GET, and the JSON is escaped so it can not end a script.
 *
 * @return void
 */
function flowview_geo_ajax_asn(): void {
	header('Content-Type: application/json; charset=utf-8');

	print json_encode(flowview_geo_asn_suggestions((string) get_nfilter_request_var('term')), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
}

/**
 * Print the auto-complete of the Source AS and Dest AS fields of the Filter
 * editor.  A chosen AS number is added to the comma separated list.
 *
 * @return void
 */
function flowview_geo_asn_autocomplete_js(): void {
	print "<script type='text/javascript' " . plugin_flowview_csp_nonce() . '>';

	print <<<'JS'

	$(function() {
		if (!$.fn.autocomplete) {
			return;
		}

		function asnTerms(value) {
			return value.split(/\s*,\s*/);
		}

		$('#sourceas, #destas').autocomplete({
			minLength: 1,
			source: function(request, response) {
				$.getJSON(urlPath + 'plugins/flowview/flowview_filters.php', {
					action: 'ajax_asn',
					term: asnTerms(request.term).pop()
				}, response).fail(function() {
					response([]);
				});
			},
			search: function() {
				return asnTerms(this.value).pop() !== '';
			},
			focus: function() {
				return false;
			},
			select: function(event, ui) {
				var terms = asnTerms(this.value);

				terms.pop();
				terms.push(ui.item.value);

				this.value = terms.join(',');

				return false;
			}
		});
	});
	</script>
JS;
}
