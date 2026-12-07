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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Interface names and link utilisation for the SNMP ifIndex numbers that
 * flows carry.  An exporter (Stream) address is matched to a Cacti Device,
 * and the ifIndex is looked up in the interface data query Cacti already
 * polls for it (host_snmp_cache).  When Cacti knows nothing about an
 * interface, the names the exporter sent in its own NetFlow/IPFIX options
 * records are used instead.
 *
 * The Cacti tables are read with Cacti's db_* functions and the FlowView
 * tables with the flowview_db_* ones, never joined, as the flow database
 * may be a separate one.  Everything is cached for the request.
 */

/* the most hostnames resolved in DNS in one request when matching a Stream to a Device */
if (!defined('FLOWVIEW_IF_DNS_LIMIT')) {
	define('FLOWVIEW_IF_DNS_LIMIT', 20);
}

/* the most Streams a report without one is looked up in for names */
if (!defined('FLOWVIEW_IF_EXPORTER_LIMIT')) {
	define('FLOWVIEW_IF_EXPORTER_LIMIT', 32);
}

/**
 * flowview_interfaces_reset - Empty the request cache of the interface
 * lookups.
 *
 * @return void
 */
function flowview_interfaces_reset(): void {
	$GLOBALS['flowview_if_cache'] = [
		'streams'   => null,
		'hosts'     => null,
		'host_for'  => [],
		'snmp'      => [],
		'learned'   => [],
		'has_learn' => null,
		'dns'       => [],
		'dns_count' => 0,
	];
}

/**
 * flowview_if_cache_init - Make sure the request cache exists.
 *
 * @return void
 */
function flowview_if_cache_init(): void {
	if (!isset($GLOBALS['flowview_if_cache']) || !is_array($GLOBALS['flowview_if_cache'])) {
		flowview_interfaces_reset();
	}
}

/**
 * flowview_if_streams - The Streams of every Listener, with the Cacti Device
 * each one was mapped to by hand, or 0 when it is matched automatically.
 *
 * @return array<int, array{device_id: int, ex_addr: string, host_id: int}>
 */
function flowview_if_streams(): array {
	flowview_if_cache_init();

	if ($GLOBALS['flowview_if_cache']['streams'] === null) {
		$host_id = flowview_db_column_exists('plugin_flowview_device_streams', 'host_id', false) ? 'host_id' : '0 AS host_id';

		$rows = flowview_db_fetch_assoc("SELECT device_id, ex_addr, $host_id
			FROM plugin_flowview_device_streams
			ORDER BY device_id, ex_addr");

		$streams = [];

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$streams[] = [
				'device_id' => (int) $row['device_id'],
				'ex_addr'   => (string) $row['ex_addr'],
				'host_id'   => (int) $row['host_id'],
			];
		}

		$GLOBALS['flowview_if_cache']['streams'] = $streams;
	}

	return $GLOBALS['flowview_if_cache']['streams'];
}

/**
 * flowview_if_host_address - The address part of a Cacti Device hostname,
 * without a transport prefix (udp:, tcp6:, ...), brackets or a port.
 *
 * @param string $hostname
 *
 * @return string
 */
function flowview_if_host_address(string $hostname): string {
	$host = (string) preg_replace('/^(?:udp|tcp)6?:/i', '', trim($hostname));

	if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $host, $matches)) {
		return $matches[1];
	}

	if (substr_count($host, ':') == 1) {
		return explode(':', $host)[0];
	}

	return $host;
}

/**
 * flowview_if_ip - An IP address in its canonical text form, so two ways of
 * writing an IPv6 address compare equal, or '' when it is not an address.
 *
 * @param string $address
 *
 * @return string
 */
function flowview_if_ip(string $address): string {
	if (filter_var($address, FILTER_VALIDATE_IP) === false) {
		return '';
	}

	return (string) inet_ntop((string) inet_pton($address));
}

/**
 * flowview_if_resolve_name - The IPv4 addresses a hostname resolves to,
 * cached for the request.  At most FLOWVIEW_IF_DNS_LIMIT names are looked
 * up in one request, so a large Device list never stalls a report.
 *
 * @param string $name
 *
 * @return array<int, string>
 */
function flowview_if_resolve_name(string $name): array {
	flowview_if_cache_init();

	if (!isset($GLOBALS['flowview_if_cache']['dns'][$name])) {
		if ($GLOBALS['flowview_if_cache']['dns_count'] >= FLOWVIEW_IF_DNS_LIMIT) {
			return [];
		}

		$GLOBALS['flowview_if_cache']['dns_count']++;
		$GLOBALS['flowview_if_cache']['dns'][$name] = gethostbynamel($name) ?: [];
	}

	return $GLOBALS['flowview_if_cache']['dns'][$name];
}

/**
 * flowview_if_host_for_exporter - The Cacti Device of a Stream address.  A
 * Device chosen for the Stream on the Listener page wins.  Otherwise a
 * Device whose hostname is the address, then one whose hostname is the same
 * IP address written another way, then one whose hostname resolves to it.
 *
 * @param string $ex_addr
 *
 * @return int The Device id, or 0 when there is none
 */
function flowview_if_host_for_exporter(string $ex_addr): int {
	flowview_if_cache_init();

	if (isset($GLOBALS['flowview_if_cache']['host_for'][$ex_addr])) {
		return $GLOBALS['flowview_if_cache']['host_for'][$ex_addr];
	}

	$host_id = 0;

	foreach (flowview_if_streams() as $stream) {
		if ($stream['ex_addr'] === $ex_addr && $stream['host_id'] > 0) {
			$host_id = $stream['host_id'];

			break;
		}
	}

	if ($host_id == 0) {
		$host_id = (int) db_fetch_cell_prepared('SELECT id
			FROM host
			WHERE hostname = ?
			ORDER BY id
			LIMIT 1',
			[$ex_addr]);
	}

	$address = flowview_if_ip($ex_addr);

	if ($host_id == 0 && $address != '') {
		$host_id = flowview_if_match_host_list($address);
	}

	$GLOBALS['flowview_if_cache']['host_for'][$ex_addr] = $host_id;

	return $host_id;
}

/**
 * flowview_if_match_host_list - Find the Device for an address among all
 * the Devices, first those whose hostname is an IP address, then those
 * whose hostname resolves to it.
 *
 * @param string $address A canonical IP address
 *
 * @return int
 */
function flowview_if_match_host_list(string $address): int {
	if ($GLOBALS['flowview_if_cache']['hosts'] === null) {
		$hosts = db_fetch_assoc('SELECT id, hostname
			FROM host
			ORDER BY id');

		$GLOBALS['flowview_if_cache']['hosts'] = is_array($hosts) ? $hosts : [];
	}

	$names = [];

	foreach ($GLOBALS['flowview_if_cache']['hosts'] as $host) {
		$hostname = flowview_if_host_address((string) $host['hostname']);
		$ip       = flowview_if_ip($hostname);

		if ($ip == $address) {
			return (int) $host['id'];
		}

		if ($ip == '' && $hostname != '') {
			$names[(int) $host['id']] = $hostname;
		}
	}

	foreach ($names as $id => $hostname) {
		if (in_array($address, flowview_if_resolve_name($hostname), true)) {
			return $id;
		}
	}

	return 0;
}

/**
 * flowview_if_parse_snmp_cache - Turn the interface rows of host_snmp_cache
 * into the interfaces of a Device, by ifIndex.  The speed is from ifHighSpeed
 * (Mbps) when the Device reports it, else from ifSpeed (bps).  Where more
 * than one data query has a field, the lowest data query id wins.
 *
 * @param array $rows Rows of snmp_query_id, field_name, field_value and snmp_index
 *
 * @return array<int, array{name: string, alias: string, descr: string, speed: int}>
 */
function flowview_if_parse_snmp_cache(array $rows): array {
	$by_index = [];

	foreach ($rows as $row) {
		$index = (string) $row['snmp_index'];
		$field = (string) $row['field_name'];

		if (!isset($by_index[$index][$field])) {
			$by_index[$index][$field] = trim((string) $row['field_value']);
		}
	}

	$interfaces = [];

	foreach ($by_index as $index => $fields) {
		$if_index = $fields['ifIndex'] ?? $index;

		if (!ctype_digit((string) $if_index)) {
			continue;
		}

		$high  = $fields['ifHighSpeed'] ?? '';
		$speed = $fields['ifSpeed'] ?? '';

		if (is_numeric($high) && $high > 0) {
			$bps = (int) $high * 1000000;
		} elseif (is_numeric($speed) && $speed > 0) {
			$bps = (int) $speed;
		} else {
			$bps = 0;
		}

		$interfaces[(int) $if_index] = [
			'name'  => $fields['ifName'] ?? '',
			'alias' => $fields['ifAlias'] ?? '',
			'descr' => $fields['ifDescr'] ?? '',
			'speed' => $bps,
		];
	}

	return $interfaces;
}

/**
 * flowview_if_snmp_interfaces - The interfaces Cacti knows for a Device,
 * read once a request.
 *
 * @param int $host_id
 *
 * @return array<int, array{name: string, alias: string, descr: string, speed: int}>
 */
function flowview_if_snmp_interfaces(int $host_id): array {
	flowview_if_cache_init();

	if (!isset($GLOBALS['flowview_if_cache']['snmp'][$host_id])) {
		$rows = db_fetch_assoc_prepared('SELECT snmp_query_id, field_name, field_value, snmp_index
			FROM host_snmp_cache
			WHERE host_id = ?
			AND field_name IN (?, ?, ?, ?, ?, ?)
			ORDER BY snmp_query_id, snmp_index',
			[$host_id, 'ifIndex', 'ifName', 'ifAlias', 'ifDescr', 'ifHighSpeed', 'ifSpeed']);

		$GLOBALS['flowview_if_cache']['snmp'][$host_id] = flowview_if_parse_snmp_cache(is_array($rows) ? $rows : []);
	}

	return $GLOBALS['flowview_if_cache']['snmp'][$host_id];
}

/**
 * flowview_if_learned_interfaces - The interface names an exporter sent in
 * its own options records, when the table that keeps them exists.  The
 * newest one of an ifIndex wins.
 *
 * @param string $ex_addr
 *
 * @return array<int, array{name: string, alias: string, descr: string, speed: int}>
 */
function flowview_if_learned_interfaces(string $ex_addr): array {
	flowview_if_cache_init();

	if ($GLOBALS['flowview_if_cache']['has_learn'] === null) {
		$GLOBALS['flowview_if_cache']['has_learn'] = (bool) flowview_db_table_exists('plugin_flowview_exporter_interfaces', false);
	}

	if (!$GLOBALS['flowview_if_cache']['has_learn']) {
		return [];
	}

	if (!isset($GLOBALS['flowview_if_cache']['learned'][$ex_addr])) {
		$rows = flowview_db_fetch_assoc_prepared('SELECT if_index, if_name, if_descr
			FROM plugin_flowview_exporter_interfaces
			WHERE ex_addr = ?
			ORDER BY last_seen, device_id, domain_id',
			[$ex_addr]);

		$learned = [];

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$learned[(int) $row['if_index']] = [
				'name'  => trim((string) $row['if_name']),
				'alias' => '',
				'descr' => trim((string) $row['if_descr']),
				'speed' => 0,
			];
		}

		$GLOBALS['flowview_if_cache']['learned'][$ex_addr] = $learned;
	}

	return $GLOBALS['flowview_if_cache']['learned'][$ex_addr];
}

/**
 * flowview_if_exporter_interface - What is known of one interface of one
 * exporter: Cacti's data query first, the exporter's own options records
 * for a name Cacti does not have.
 *
 * @param string $ex_addr
 * @param int    $index
 *
 * @return array{name: string, alias: string, descr: string, speed: int}
 */
function flowview_if_exporter_interface(string $ex_addr, int $index): array {
	$info    = ['name' => '', 'alias' => '', 'descr' => '', 'speed' => 0];
	$host_id = flowview_if_host_for_exporter($ex_addr);

	if ($host_id > 0) {
		$info = flowview_if_snmp_interfaces($host_id)[$index] ?? $info;
	}

	if (flowview_if_label($info) == '') {
		$learned = flowview_if_learned_interfaces($ex_addr)[$index] ?? null;

		if ($learned !== null) {
			$info['name']  = $learned['name'];
			$info['descr'] = $learned['descr'];
		}
	}

	return $info;
}

/**
 * flowview_if_label - The display name of an interface, "ifName (ifAlias)",
 * ifDescr when there is no ifName, or '' when nothing is known.
 *
 * @param array $info
 *
 * @return string
 */
function flowview_if_label(array $info): string {
	$name  = $info['name'] != '' ? $info['name'] : $info['descr'];
	$alias = $info['alias'];

	if ($name == '') {
		return $alias;
	}

	return $alias != '' && $alias != $name ? "$name ($alias)" : $name;
}

/**
 * flowview_if_report_exporters - The Stream addresses the flows of a Filter
 * can come from: its Stream, else the Streams of its Listener, else every
 * Stream.  None are returned when there are more than
 * FLOWVIEW_IF_EXPORTER_LIMIT, so a large report never looks up them all.
 *
 * @param array $data The Filter
 *
 * @return array<int, string>
 */
function flowview_if_report_exporters(array $data): array {
	$ex_addr = (string) ($data['ex_addr'] ?? '');

	if (!in_array($ex_addr, ['', '-1', '0'], true)) {
		return [$ex_addr];
	}

	$device_id = (int) ($data['device_id'] ?? 0);
	$exporters = [];

	foreach (flowview_if_streams() as $stream) {
		if ($device_id <= 0 || $stream['device_id'] == $device_id) {
			$exporters[$stream['ex_addr']] = $stream['ex_addr'];
		}
	}

	return count($exporters) <= FLOWVIEW_IF_EXPORTER_LIMIT ? array_values($exporters) : [];
}

/**
 * flowview_if_resolve - The name of an ifIndex across the exporters of a
 * report.  As the rows of a report do not say which exporter they are from,
 * a name is only given when every exporter has the same one for the index.
 * The speed is only given for a single exporter, as the traffic of the same
 * ifIndex on several exporters is not the traffic of one link.
 *
 * @param array<int, string> $exporters
 * @param int                $index
 *
 * @return array{label: string, speed: int}
 */
function flowview_if_resolve(array $exporters, int $index): array {
	$labels = [];
	$speed  = 0;

	foreach ($exporters as $ex_addr) {
		$info = flowview_if_exporter_interface($ex_addr, $index);

		$labels[flowview_if_label($info)] = true;
		$speed = $info['speed'];
	}

	return [
		'label' => count($labels) == 1 ? (string) array_key_first($labels) : '',
		'speed' => count($exporters) == 1 ? $speed : 0,
	];
}

/**
 * flowview_if_utilisation - The share of a link's capacity the bytes of a
 * report used over its timespan, in percent, or null when the timespan or
 * the speed is not known.
 *
 * @param mixed $bytes
 * @param int   $span  Seconds
 * @param int   $speed Bits per second
 *
 * @return float|null
 */
function flowview_if_utilisation(mixed $bytes, int $span, int $speed): ?float {
	if ($span <= 0 || $speed <= 0 || !is_numeric($bytes)) {
		return null;
	}

	return round(($bytes * 8) / $span / $speed * 100, 2);
}

/**
 * flowview_interfaces_decorate - Add the interface names, as src_if_name and
 * dst_if_name, to the rows of a report that has interface columns, and the
 * utilisation of each interface to the Input and Output Interface reports.
 * Every row gets the same columns, as the CSV export and the e-mailed text
 * take the columns of the first row.  Rows without interface columns, or
 * whose interfaces are all unknown, are returned as they are.
 *
 * @param mixed $rows The rows of the report
 * @param array $data The Filter
 * @param int   $span The seconds the report spans
 *
 * @return mixed
 */
function flowview_interfaces_decorate(mixed $rows, array $data, int $span): mixed {
	$first = is_array($rows) ? reset($rows) : false;

	if (!is_array($first)) {
		return $rows;
	}

	$columns = array_values(array_intersect(['src_if', 'dst_if'], array_keys($first)));

	if (!cacti_sizeof($columns)) {
		return $rows;
	}

	$exporters = flowview_if_report_exporters($data);

	if (!cacti_sizeof($exporters)) {
		return $rows;
	}

	$resolved = [];

	foreach ($rows as $row) {
		foreach ($columns as $column) {
			$index = (int) $row[$column];

			if (!isset($resolved[$index])) {
				$resolved[$index] = flowview_if_resolve($exporters, $index);
			}
		}
	}

	$named = cacti_sizeof(array_filter(array_column($resolved, 'label'))) > 0;
	$timed = in_array((int) ($data['statistics'] ?? 0), [17, 18], true) && cacti_sizeof(array_filter(array_column($resolved, 'speed'))) > 0;

	foreach ($rows as $key => $row) {
		if ($named) {
			foreach ($columns as $column) {
				$rows[$key][$column . '_name'] = $resolved[(int) $row[$column]]['label'];
			}
		}

		if ($timed) {
			$rows[$key]['utilisation'] = flowview_if_utilisation($row['bytes'] ?? 0, $span, $resolved[(int) $row[$columns[0]]]['speed']);
		}
	}

	return $rows;
}

/**
 * flowview_if_cell - The table cell of an interface column, its name and the
 * ifIndex in brackets, or the ifIndex alone when the name is not known.
 *
 * @param array  $row
 * @param string $column src_if or dst_if
 * @param string $class  The alignment class of the cell
 *
 * @return string
 */
function flowview_if_cell(array $row, string $column, string $class): string {
	$index = html_escape((string) $row[$column]);
	$name  = (string) ($row[$column . '_name'] ?? '');

	if ($name == '') {
		return '<td class="' . $class . '">' . $index . '</td>';
	}

	return '<td class="' . $class . '" title="' . __esc('ifIndex %s', $index, 'flowview') . '">' . html_escape($name) . ' [' . $index . ']</td>';
}

/**
 * flowview_if_utilisation_header - The Utilisation column heading, when the
 * report has the column.
 *
 * @param array $row The first row of the report
 *
 * @return string
 */
function flowview_if_utilisation_header(array $row): string {
	if (!array_key_exists('utilisation', $row)) {
		return '';
	}

	return '<th class="right" title="' . __esc('The share of the interface speed the bytes used over the timespan of the report.', 'flowview') . '">' . __('Utilisation', 'flowview') . '</th>';
}

/**
 * flowview_if_utilisation_cell - The Utilisation cell of a row, when the
 * report has the column.
 *
 * @param array $row
 *
 * @return string
 */
function flowview_if_utilisation_cell(array $row): string {
	if (!array_key_exists('utilisation', $row)) {
		return '';
	}

	if ($row['utilisation'] === null) {
		return '<td class="right">' . __('N/A', 'flowview') . '</td>';
	}

	return '<td class="right">' . number_format_i18n($row['utilisation'], 2) . ' %</td>';
}

/**
 * flowview_if_chart_label - The chart label of a report column: the name and
 * ifIndex of an interface column whose name is known, else the value itself.
 *
 * @param array  $row
 * @param string $column
 *
 * @return string
 */
function flowview_if_chart_label(array $row, string $column): string {
	$name = (string) ($row[$column . '_name'] ?? '');

	if ($name == '') {
		return (string) $row[$column];
	}

	return str_replace(['<', '>'], '', $name) . ' [' . $row[$column] . ']';
}

/**
 * flowview_if_known_interfaces - The interfaces of the exporters of a Filter
 * whose names are known, by ifIndex, for the interface filters to suggest.
 *
 * @param array $data The Filter
 *
 * @return array<int, string>
 */
function flowview_if_known_interfaces(array $data): array {
	$exporters = flowview_if_report_exporters($data);
	$indexes   = [];

	foreach ($exporters as $ex_addr) {
		$host_id = flowview_if_host_for_exporter($ex_addr);
		$indexes += array_flip(array_keys($host_id > 0 ? flowview_if_snmp_interfaces($host_id) : []));
		$indexes += array_flip(array_keys(flowview_if_learned_interfaces($ex_addr)));
	}

	ksort($indexes);

	$known = [];

	foreach (array_keys($indexes) as $index) {
		$label = flowview_if_resolve($exporters, $index)['label'];

		if ($label != '') {
			$known[$index] = $label;
		}
	}

	return $known;
}

/**
 * flowview_if_filter_datalist - The suggestions of the Source and Dest
 * Interface filters of the Filter edit page: a datalist of the known
 * interfaces of the Filter's exporters, attached to both inputs by a script
 * that carries the page's CSP nonce.  Nothing when no interface is known.
 *
 * @param array $data The Filter
 *
 * @return string
 */
function flowview_if_filter_datalist(array $data): string {
	$known = array_slice(flowview_if_known_interfaces($data), 0, 500, true);

	if (!cacti_sizeof($known)) {
		return '';
	}

	$html = '<datalist id="flowview_interfaces">';

	foreach ($known as $index => $label) {
		$html .= '<option value="' . $index . '" label="' . html_escape($index . ' - ' . $label) . '">' . html_escape($index . ' - ' . $label) . '</option>';
	}

	$html .= '</datalist>';
	$html .= '<script type="text/javascript" ' . plugin_flowview_csp_nonce() . '>' .
		'$(function() { $("#sourceinterface, #destinterface").attr("list", "flowview_interfaces").attr("title", ' .
		json_encode(__('Known interfaces of the Stream are suggested as you type.', 'flowview'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) .
		'); });</script>';

	return $html;
}

/**
 * flowview_if_host_descriptions - The Cacti Devices a Stream can be mapped
 * to, their descriptions by id.
 *
 * @return array<int, string>
 */
function flowview_if_host_descriptions(): array {
	$hosts = db_fetch_assoc('SELECT id, description
		FROM host
		ORDER BY description');

	return array_rekey(is_array($hosts) ? $hosts : [], 'id', 'description');
}

/**
 * flowview_if_stream_host_schema_upgrade - Add the host_id column, the Cacti
 * Device a Stream is mapped to by hand, to the Streams table.
 *
 * @return bool Whether the column is there
 */
function flowview_if_stream_host_schema_upgrade(): bool {
	if (!flowview_db_table_exists('plugin_flowview_device_streams', false) || flowview_db_column_exists_now('plugin_flowview_device_streams', 'host_id')) {
		return true;
	}

	return flowview_db_execute('ALTER TABLE plugin_flowview_device_streams
		ADD COLUMN host_id int(11) unsigned NOT NULL default "0" AFTER name') !== false;
}

/**
 * flowview_if_stream_host_select - The Cacti Device selector of a Stream on
 * the Listener page.  Automatic shows the Device the Stream is matched to.
 *
 * @param array $stream A row of plugin_flowview_device_streams
 * @param array $hosts  Device descriptions by id
 *
 * @return string
 */
function flowview_if_stream_host_select(array $stream, array $hosts): string {
	$host_id = (int) ($stream['host_id'] ?? 0);
	$matched = $host_id == 0 ? flowview_if_host_for_exporter((string) $stream['ex_addr']) : 0;
	$auto    = $matched > 0 && isset($hosts[$matched]) ? __('Automatic (%s)', $hosts[$matched], 'flowview') : __('Automatic', 'flowview');

	$select = '<select class="fvStreamHost" data-ex-addr="' . html_escape((string) $stream['ex_addr']) . '">';
	$select .= '<option value="0"' . ($host_id == 0 ? ' selected' : '') . '>' . html_escape($auto) . '</option>';

	foreach ($hosts as $id => $description) {
		$select .= '<option value="' . (int) $id . '"' . ($host_id == $id ? ' selected' : '') . '>' . html_escape((string) $description) . '</option>';
	}

	return $select . '</select>';
}

/**
 * flowview_if_save_stream_host - Map a Stream to a Cacti Device, or back to
 * the automatic match with 0.  Values that are not a Stream address and a
 * Device id that exists are refused.
 *
 * @param int   $device_id The Listener
 * @param mixed $ex_addr   The Stream address
 * @param mixed $host_id   The Cacti Device id, or 0
 *
 * @return bool Whether it was saved
 */
function flowview_if_save_stream_host(int $device_id, mixed $ex_addr, mixed $host_id): bool {
	if (!is_string($ex_addr) || !is_string($host_id) || !ctype_digit($host_id) || !flowview_db_column_exists('plugin_flowview_device_streams', 'host_id', false)) {
		return false;
	}

	if ($host_id > 0 && !db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', [$host_id])) {
		return false;
	}

	flowview_db_execute_prepared('UPDATE plugin_flowview_device_streams
		SET host_id = ?
		WHERE device_id = ?
		AND ex_addr = ?',
		[(int) $host_id, $device_id, $ex_addr]);

	return true;
}
