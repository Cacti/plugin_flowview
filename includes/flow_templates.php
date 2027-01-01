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
 * NetFlow v9 and IPFIX template and record decoding for flow_collector.php.
 *
 * Fields are keyed by their information element id, or by 'pen:id' for an
 * IPFIX enterprise specific element, so a vendor element can never be
 * mistaken for the IANA element with the same number.  NetFlow v9 has no
 * enterprise bit: field types above 32767 (Palo Alto 56701, nProbe 57590,
 * Cisco ASA 40001, ...) are plain field types there.
 */

require_once(__DIR__ . '/applications.php');

/* the most templates flowview_template_record() remembers writing, which saves rewriting them */
if (!defined('FLOWVIEW_TEMPLATE_RECORD_STATE')) {
	define('FLOWVIEW_TEMPLATE_RECORD_STATE', 16384);
}

if (!defined('FLOWVIEW_SKIPPED_SOURCES')) {
	// the most sources named, and the seconds between two reports, for the packets the collector skips, see flowview_skipped_messages()
	define('FLOWVIEW_SKIPPED_SOURCES', 20);
	define('FLOWVIEW_SKIPPED_INTERVAL', 300);
}

/**
 * Read only the NetFlow and IPFIX versions the collector can decode.
 *
 * @param string $packet The message received from the exporter
 *
 * @return int|null
 */
function flowview_export_version(string $packet): ?int {
	if (strlen($packet) < 2) {
		return null;
	}

	$version = unpack('n', $packet)[1];

	return in_array($version, [5, 9, 10], true) ? $version : null;
}

/**
 * Templates can omit either counter independently.
 *
 * @param mixed $octets  The exported octet count
 * @param mixed $packets The exported packet count
 *
 * @return float
 */
function flowview_bytes_per_packet(mixed $octets, mixed $packets): float {
	return is_numeric($octets) && is_numeric($packets) && $packets > 0 ? round($octets / $packets, 3) : 0.0;
}

/**
 * The key a field is stored under in a decoded record.
 *
 * @param int $id  The information element id
 * @param int $pen The enterprise number, or 0
 *
 * @return int|string
 */
function flowview_template_field_key(int $id, int $pen = 0): int|string {
	return $pen > 0 ? $pen . ':' . $id : $id;
}

/**
 * Describe one template field: its key, name, abstract type and the unpack
 * format used to decode it.
 *
 * @param int  $id      The information element id, or the v9 scope type
 * @param int  $length  The field length, 65535 for IPFIX variable length
 * @param int  $pen     The enterprise number, or 0
 * @param int  $version 9 or 10
 * @param bool $scope   Whether this is a NetFlow v9 options scope field
 *
 * @return array
 */
function flowview_template_field(int $id, int $length, int $pen, int $version, bool $scope = false): array {
	global $allfields;

	$key = $scope ? 'scope:' . $id : flowview_template_field_key($id, $pen);

	$field = [
		'field_id'          => $id,
		'key'               => $key,
		'length'            => $length,
		'enterprise'        => $pen > 0 ? 1 : 0,
		'enterprise_number' => $pen,
		'scope'             => $scope,
	];

	$vendor = flowview_app_vendor_fields();

	if (!$scope && $pen == 0 && isset($allfields[$id])) {
		$field['name'] = $allfields[$id]['name'];
		$field['pack'] = $allfields[$id]['pack'];
	} elseif (!$scope && isset($vendor[$key])) {
		$field['name'] = $vendor[$key]['name'];
		$field['pack'] = $vendor[$key]['pack'];
	} else {
		$field['name'] = $scope ? 'scope' . $id : 'Unknown';
		$field['pack'] = 'octetArray';
	}

	$field['unpack'] = flowview_template_unpack($field['pack'], $length);

	return $field;
}

/**
 * The unpack format of a field.  Exporters may send numbers in fewer bytes
 * than their abstract type (reduced size encoding, RFC 7011 section 6.2),
 * which flowview_decode_field() handles for any width, so only the natural
 * widths are listed here.  An empty format means the bytes are kept as they
 * are, for strings and octet arrays.
 *
 * @param string $pack   The abstract data type
 * @param int    $length The field length
 *
 * @return string
 */
function flowview_template_unpack(string $pack, int $length): string {
	switch ($pack) {
		case 'unsigned8':
		case 'unsigned16':
		case 'unsigned32':
		case 'unsigned64':
			$natural = [1 => 'C', 2 => 'n', 4 => 'N', 8 => 'J'];

			return $natural[$length] ?? 'uint';
		case 'ipv4Address':
			return 'C4';
		case 'ipv6Address':
			return 'n8';
		case 'macAddress':
			return 'C6';
		case 'dateTimeMilliseconds':
			return $length == 8 ? 'J' : 'uint';
		case 'dateTimeSeconds':
			return $length == 4 ? 'N' : 'uint';
		case 'dateTimeMicroseconds':
		case 'dateTimeNanoseconds':
			// an NTP timestamp, which does not fit a signed 64 bit integer, so flowview_ntp_seconds() reads it
			return '';
		case 'string':
		case 'octetArray':
			return '';
	}

	return 'C' . $length;
}

/**
 * Parse the templates in a Template Set or Options Template Set.
 *
 * @param string $p       The packet
 * @param int    $start   The offset of the first template in the set
 * @param int    $end     The offset the set ends at
 * @param int    $version 9 or 10
 * @param bool   $options Whether this is an options template set
 *
 * @return array Each template as id, fields, length (the shortest record),
 *               varlen, options and withdraw
 */
function flowview_parse_template_set(string $p, int $start, int $end, int $version, bool $options): array {
	$end       = min($end, strlen($p));
	$o         = $start;
	$templates = [];

	while ($o + 4 <= $end) {
		$tid = flowview_u16($p, $o);

		// anything below 256 is padding at the end of the set
		if ($tid < 256) {
			break;
		}

		$scope_count = 0;

		if (!$options) {
			$count = flowview_u16($p, $o + 2);
			$o    += 4;
		} elseif ($version == 9) {
			if ($o + 6 > $end) {
				break;
			}

			$scope_length  = flowview_u16($p, $o + 2);
			$option_length = flowview_u16($p, $o + 4);
			$o            += 6;

			if ($scope_length % 4 || $option_length % 4) {
				break;
			}

			$scope_count = $scope_length / 4;
			$count       = $scope_count + $option_length / 4;
		} else {
			if ($o + 6 > $end) {
				break;
			}

			$count       = flowview_u16($p, $o + 2);
			$scope_count = flowview_u16($p, $o + 4);
			$o          += 6;
		}

		if ($version == 10 && $count == 0) {
			$templates[] = ['id' => $tid, 'fields' => [], 'length' => 0, 'varlen' => false, 'options' => $options, 'withdraw' => true];

			continue;
		}

		$fields   = [];
		$length   = 0;
		$varlen   = false;
		$complete = true;

		for ($a = 0; $a < $count; $a++) {
			if ($o + 4 > $end) {
				$complete = false;

				break;
			}

			$id  = flowview_u16($p, $o);
			$len = flowview_u16($p, $o + 2);
			$pen = 0;
			$o  += 4;

			if ($version == 10 && ($id & 0x8000)) {
				if ($o + 4 > $end) {
					$complete = false;

					break;
				}

				$id &= 0x7fff;
				$pen  = flowview_u32($p, $o);
				$o   += 4;
			}

			$fields[] = flowview_template_field($id, $len, $pen, $version, $options && $version == 9 && $a < $scope_count);

			if ($version == 10 && $len == 65535) {
				$varlen  = true;
				$length += 1;
			} else {
				$length += $len;
			}
		}

		if (!$complete) {
			break;
		}

		// a template that describes no data can not be stepped through
		if ($length == 0) {
			continue;
		}

		$templates[] = ['id' => $tid, 'fields' => $fields, 'length' => $length, 'varlen' => $varlen, 'options' => $options, 'withdraw' => false];
	}

	return $templates;
}

/**
 * Decode the records of a Data Set.
 *
 * @param string $p       The packet
 * @param int    $start   The offset of the first record
 * @param int    $end     The offset the set ends at
 * @param array  $fields  The template fields
 * @param int    $length  The shortest record the template allows
 * @param int    $version 9 or 10
 *
 * @return array The records, each keyed by field key
 */
function flowview_decode_data_set(string $p, int $start, int $end, array $fields, int $length, int $version): array {
	$end     = min($end, strlen($p));
	$o       = $start;
	$records = [];

	if ($length <= 0) {
		return $records;
	}

	// a remainder shorter than a record is padding
	while ($o + $length <= $end) {
		$data = [];

		foreach ($fields as $t) {
			$len = $t['length'];

			if ($version == 10 && $len == 65535) {
				if ($o >= $end) {
					break 2;
				}

				$len = ord($p[$o]);
				$o++;

				if ($len == 255) {
					if ($o + 2 > $end) {
						break 2;
					}

					$len = flowview_u16($p, $o);
					$o  += 2;
				}
			}

			if ($o + $len > $end) {
				break 2;
			}

			$data[$t['key']] = flowview_decode_field(substr($p, $o, $len), $t, $version);
			$o += $len;
		}

		$records[] = $data;
	}

	return $records;
}

/**
 * Decode one field.  Addresses and numbers are decoded as they always have
 * been, as they are stored in the raw partitions.  Numbers sent in fewer
 * bytes than their natural width are decoded whatever that width is.
 * Strings are decoded as text and octet arrays, including the
 * applicationId, are kept as their bytes.
 *
 * @param string $bytes   The field value
 * @param array  $t       The template field
 * @param int    $version 9 or 10
 *
 * @return mixed
 */
function flowview_decode_field(string $bytes, array $t, int $version): mixed {
	$unpack = $t['unpack'] ?? '';
	$pack   = $t['pack'] ?? '';

	if ($pack == 'string') {
		return flowview_app_text($bytes);
	}

	if ($unpack === '') {
		return $bytes;
	}

	if ($unpack === 'uint') {
		if (strlen($bytes) > 8) {
			return 0;
		}

		$value = 0;

		foreach (str_split($bytes) as $byte) {
			$value = ($value << 8) | ord($byte);
		}

		return $value;
	}

	// an address only has its natural width, so another length decodes to nothing rather than to part of one
	$widths = ['ipv4Address' => 4, 'ipv6Address' => 16, 'macAddress' => 6];

	if (isset($widths[$pack]) && strlen($bytes) != $widths[$pack]) {
		return '';
	}

	$field = unpack($unpack, $bytes) ?: [];

	if ($pack == 'ipv4Address') {
		return implode('.', $field);
	}

	if ($pack == 'ipv6Address') {
		$ofield = '';

		foreach ($field as $v) {
			$ofield .= ($ofield != '' ? ':' : '') . substr('0000' . dechex($v), -4);
		}

		return strtoupper($ofield);
	}

	if ($pack == 'macAddress') {
		$ofield = '';

		foreach ($field as $v) {
			$ofield .= ($ofield != '' ? ':' : '') . substr('00' . dechex($v), -2);
		}

		return strtoupper($ofield);
	}

	if ($version == 9 && substr($unpack, 0, 1) == 'C') {
		return implode('', $field);
	}

	if (cacti_count($field) > 1) {
		$c = 0;
		$d = 1;

		for ($b = cacti_count($field); $b > 0; $b--) {
			$c += $field[$b] * $d;
			$d = $d * 256;
		}

		return $c;
	}

	return $field[1] ?? 0;
}

/**
 * A network order 16 bit unsigned integer at an offset.
 *
 * @param string $p
 * @param int    $o
 *
 * @return int
 */
function flowview_u16(string $p, int $o): int {
	return (ord($p[$o]) << 8) | ord($p[$o + 1]);
}

/**
 * A network order 32 bit unsigned integer at an offset.
 *
 * @param string $p
 * @param int    $o
 *
 * @return int
 */
function flowview_u32(string $p, int $o): int {
	return (ord($p[$o]) << 24) | (ord($p[$o + 1]) << 16) | (ord($p[$o + 2]) << 8) | ord($p[$o + 3]);
}

/**
 * Whether a template carries an application: the IE 95 applicationId or one
 * of the vendor equivalents.
 *
 * @param array $fields
 *
 * @return bool
 */
function flowview_template_has_application(array $fields): bool {
	$keys = flowview_app_field_keys();

	foreach ($fields as $field) {
		if (in_array($field['key'] ?? $field['field_id'] ?? null, $keys, true)) {
			return true;
		}
	}

	return false;
}

/**
 * @param mixed $template
 * @param mixed $tid
 *
 * @return bool
 */
function flowview_template_supported($template, $tid): bool {
	global $required_fields_v4, $required_fields_v6;

	static $logged_ipv4_errors = false;
	static $logged_ipv6_errors = false;

	$columns = [];

	/* keyed by field key, so an enterprise element never counts as the IANA element with its number */
	foreach($template as $index => $field) {
		$columns[$field['key'] ?? $field['field_id']] = true;
	}

	if (isset($columns[12])) {
		foreach($required_fields_v4 as $columnName => $field_id) {
			if (!isset($columns[$field_id])) {
				if (!$logged_ipv4_errors) {
					cacti_log('Column with field id ' . $field_id . ' does not exist for ipv4 flow template.');

					$logged_ipv4_errors = true;
				}

				return false;
			}
		}
	} elseif (isset($columns[28])) {
		foreach($required_fields_v6 as $columnName => $field_id) {
			if (!isset($columns[$field_id])) {
				if (!$logged_ipv6_errors) {
					cacti_log('Column with field id ' . $field_id . ' does not exist for ipv6 flow template.');

					$logged_ipv6_errors = true;
				}

				return false;
			}
		}
	} else {
		return false;
	}

	return true;
}

/**
 * An NTP timestamp (RFC 7011 dateTimeMicroseconds and dateTimeNanoseconds)
 * as Unix seconds.
 *
 * @param mixed $value The 8 bytes of the timestamp
 *
 * @return float|null
 */
function flowview_ntp_seconds($value): ?float {
	if (!is_string($value) || strlen($value) != 8) {
		return null;
	}

	$parts = unpack('Nseconds/Nfraction', $value);

	if ($parts === false || $parts['seconds'] == 0) {
		return null;
	}

	return $parts['seconds'] - 2208988800 + $parts['fraction'] / 4294967296;
}

/**
 * A Unix time with microseconds, as stored in the flow tables.
 *
 * @param float $time
 *
 * @return string
 */
function flowview_flow_date(float $time): string {
	$seconds = (int) floor($time);
	$micro   = (int) round(($time - $seconds) * 1000000);

	if ($micro >= 1000000) {
		$seconds++;
		$micro -= 1000000;
	}

	return date('Y-m-d H:i:s', $seconds) . '.' . sprintf('%06d', $micro);
}

/**
 * The start and end date of a flow record.  Each end of the flow is resolved
 * on its own: from an absolute time in the record (fields 152/153 in
 * milliseconds, 154/155 in microseconds, 150/151 in seconds) when it has one,
 * otherwise from its flow uptime (fields 22/21) against the exporter uptime
 * at export, worked out from the exporter boot time in the record (field 160)
 * or taken from the header.  Uptimes are in milliseconds and wrap at 2^32, so
 * the difference is taken modulo 2^32.  Without any uptime the flow lasts as
 * long as its uptimes say, and without anything else it is dated at export.
 *
 * @param array     $data        - the decoded record, keyed by field key
 * @param array     $flow_fields - the field key of each flow column
 * @param int|float $flowtime    - the export time of the packet
 * @param int|float $sysuptime   - the exporter uptime from the packet header, in milliseconds
 *
 * @return array - the start date, the end date and the exporter uptime used
 */
function flowview_flow_dates(array $data, array $flow_fields, int|float $flowtime, int|float $sysuptime): array {
	$start_up = isset($data[$flow_fields['start_time']]) && is_numeric($data[$flow_fields['start_time']]) ? (int) $data[$flow_fields['start_time']] : null;
	$end_up   = isset($data[$flow_fields['end_time']]) && is_numeric($data[$flow_fields['end_time']]) ? (int) $data[$flow_fields['end_time']] : null;
	$boot     = isset($data[$flow_fields['sysuptime']]) && is_numeric($data[$flow_fields['sysuptime']]) ? (int) $data[$flow_fields['sysuptime']] : 0;

	$absolute = function (int $ms, int $us, int $s) use ($data): ?float {
		if (isset($data[$ms]) && is_numeric($data[$ms]) && $data[$ms] > 0) {
			return $data[$ms] / 1000;
		}

		if (isset($data[$us]) && ($value = flowview_ntp_seconds($data[$us])) !== null) {
			return $value;
		}

		if (isset($data[$s]) && is_numeric($data[$s]) && $data[$s] > 0) {
			return (float) $data[$s];
		}

		return null;
	};

	$start = $absolute(152, 154, 150);
	$end   = $absolute(153, 155, 151);

	/* an uptime difference, modulo 2^32 so a wrapped uptime is still in the past */
	$since = function (int $later, int $earlier): float {
		return (($later - $earlier) & 0xFFFFFFFF) / 1000;
	};

	// field 160 is the exporter boot time in epoch milliseconds, anything earlier than 2000 is not one
	$uptime = null;

	if ($boot >= 946684800000 && $boot <= $flowtime * 1000) {
		$uptime    = (int) round($flowtime * 1000) - $boot;
		$sysuptime = $boot;
	} elseif ($sysuptime > 0) {
		$uptime = (int) $sysuptime;
	}

	if ($uptime !== null) {
		if ($start === null && $start_up !== null) {
			$start = $flowtime - $since($uptime, $start_up);
		}

		if ($end === null && $end_up !== null) {
			$end = $flowtime - $since($uptime, $end_up);
		}
	} elseif ($start_up !== null && $end_up !== null) {
		/* without an uptime, the flow lasts as long as its uptimes say, and ends at export unless one end is known */
		$duration = $since($end_up, $start_up);

		if ($start === null && $end === null) {
			$end = (float) $flowtime;
		}

		if ($start === null) {
			$start = $end - $duration;
		} elseif ($end === null) {
			$end = $start + $duration;
		}
	}

	if ($end === null) {
		$end = $start !== null && $start > $flowtime ? $start : (float) $flowtime;
	}

	if ($start === null || $start > $end) {
		$start = $end;
	}

	return [flowview_flow_date($start), flowview_flow_date($end), $sysuptime];
}

/**
 * The start and end date of a NetFlow v5 record.  First and Last are the
 * exporter uptime in milliseconds when the flow started and ended, so each
 * is dated the uptime difference to the header uptime before the export.
 * Uptimes wrap at 2^32, so the difference is taken modulo 2^32.
 *
 * @param int|float $first     - the record First, in milliseconds of uptime
 * @param int|float $last      - the record Last, in milliseconds of uptime
 * @param int|float $sysuptime - the header uptime, in milliseconds
 * @param int|float $flowtime  - the export time, unix_secs plus unix_nsecs
 *
 * @return array - the start date and the end date
 */
function flowview_v5_flow_dates(int|float $first, int|float $last, int|float $sysuptime, int|float $flowtime): array {
	$start = $flowtime - ((((int) $sysuptime - (int) $first) & 0xFFFFFFFF) / 1000);
	$end   = $flowtime - ((((int) $sysuptime - (int) $last) & 0xFFFFFFFF) / 1000);

	if ($start > $end) {
		$start = $end;
	}

	return [flowview_flow_date($start), flowview_flow_date($end)];
}

/**
 * The fields of a NetFlow v5 packet header.  The exporter sends its sampling
 * mode in the upper two bits of sample_int, so only the interval in the other
 * 14 bits is kept.
 *
 * @param string $packet The packet, with a complete 24 byte header
 *
 * @return array
 */
function flowview_v5_header(string $packet): array {
	$header = unpack('nversion/ncount/Nsysuptime/Nunix_secs/Nunix_nsecs/Nflow_sequence/Cengine_type/Cengine_id/nsample_int', $packet);

	$header['sample_int'] &= 0x3FFF;

	return $header;
}

/**
 * The number of NetFlow v5 records to read from a packet: no more than its
 * header counts, the 30 a v5 export can hold, or the whole 48 byte records
 * the packet carries after its 24 byte header.
 *
 * @param int $length The length of the packet
 * @param int $count  The record count of its header
 *
 * @return int
 */
function flowview_v5_record_count(int $length, int $count): int {
	if ($length < 24) {
		return 0;
	}

	return max(0, min($count, 30, intdiv($length - 24, 48)));
}

/**
 * The time to choose a raw partition by.  An exporter's clock decides the
 * partition while it lies within the retention period and a day ahead of the
 * collector's clock; outside that, the collector's clock decides it, so a
 * packet can not create a partition the retention drops at once or one far
 * in the future.
 *
 * @param int $flowtime       The time the exporter gives
 * @param int $now            The collector's time
 * @param int $retention_days The Data Retention Policy, in days
 *
 * @return int
 */
function flowview_partition_time(int $flowtime, int $now, int $retention_days): int {
	$earliest = $now - max(1, $retention_days) * 86400;
	$latest   = $now + 86400;

	return ($flowtime < $earliest || $flowtime > $latest) ? $now : $flowtime;
}

/**
 * What to log about a packet or a record that the collector skipped.  The
 * first of a source is logged at once.  The rest are counted, and reported in
 * one line when FLOWVIEW_SKIPPED_INTERVAL seconds have passed.  At most
 * FLOWVIEW_SKIPPED_SOURCES sources are kept, those past that are counted
 * together.
 *
 * @param array  $seen   What was counted since the last report, for this kind of message
 * @param string $what   The message, which the source is added to
 * @param string $source The exporter it came from
 * @param int    $now
 *
 * @return array The lines to log
 */
function flowview_skipped_messages(array &$seen, string $what, string $source, int $now): array {
	$seen += ['since' => $now, 'sources' => [], 'others' => 0];
	$lines = [];

	if ($now - $seen['since'] >= FLOWVIEW_SKIPPED_INTERVAL) {
		// a source without another one since is forgotten, which makes room for a new one
		$repeated = array_filter($seen['sources']);
		$total    = array_sum($repeated) + $seen['others'];

		if ($total > 0) {
			$parts = array_map(fn ($address, $count) => "$address ($count)", array_keys($repeated), $repeated);

			if ($seen['others'] > 0) {
				$parts[] = "other sources ({$seen['others']})";
			}

			$lines[] = sprintf('%s %s, %d more in the last %d seconds', $what, implode(', ', $parts), $total, $now - $seen['since']);
		}

		$seen = ['since' => $now, 'sources' => array_fill_keys(array_keys($repeated), 0), 'others' => 0];
	}

	if (isset($seen['sources'][$source])) {
		$seen['sources'][$source]++;
	} elseif (cacti_sizeof($seen['sources']) < FLOWVIEW_SKIPPED_SOURCES) {
		$seen['sources'][$source] = 0;

		$lines[] = "$what $source";
	} else {
		$seen['others']++;
	}

	return $lines;
}

/**
 * Log a packet or a record that the collector skipped, with a limit on the
 * number of lines, see flowview_skipped_messages().
 *
 * @param string $what   The message, which the source is added to
 * @param string $source The exporter it came from
 *
 * @return void
 */
function flowview_log_skipped(string $what, string $source): void {
	static $seen = [];

	$seen[$what] ??= [];

	foreach (flowview_skipped_messages($seen[$what], $what, $source, time()) as $line) {
		cacti_log('WARNING: ' . $line, false, 'FLOWVIEW');
	}
}

/**
 * Whether a Listener accepts flows from a peer.  The range is a comma
 * separated list of IPv4 addresses and IPv4 networks in CIDR form, where
 * 0.0.0.0 allows every peer.  A peer that is not a valid address is never
 * allowed, and an entry that is not a valid address, or a prefix length
 * outside 0 to 32, matches nothing.
 *
 * @param string $peer  The exporter address
 * @param string $range The Listener's Allowed From
 *
 * @return bool
 */
function flowview_peer_allowed(string $peer, string $range): bool {
	$peer = trim($peer);

	if (filter_var($peer, FILTER_VALIDATE_IP) === false) {
		return false;
	}

	foreach (explode(',', $range) as $entry) {
		$entry = trim($entry);

		if ($entry === '0.0.0.0' || $entry === '0.0.0.0/0') {
			return true;
		}

		if ($entry === '') {
			continue;
		}

		if (strpos($entry, '/') === false) {
			if ($entry === $peer) {
				return true;
			}

			$entry .= '/32';
		}

		[$network, $bits] = explode('/', $entry, 2);

		if (!ctype_digit($bits) || (int) $bits > 32) {
			continue;
		}

		$network_long = ip2long($network);
		$peer_long    = ip2long($peer);

		if ($network_long === false || $peer_long === false) {
			continue;
		}

		$mask = (int) $bits == 0 ? 0 : (~0 << (32 - (int) $bits)) & 0xFFFFFFFF;

		if (($peer_long & $mask) == ($network_long & $mask)) {
			return true;
		}
	}

	return false;
}

/**
 * Make room in the collector's template cache before a template is stored.
 * An exporter domain keeps at most $per_key templates, and the cache at most
 * $total templates and $field_total fields, as the fields of a template are
 * what takes its memory.  Once the cache is full, the templates of the
 * domain seen longest ago are dropped, which an exporter sends again with its
 * next template refresh.  A domain at its own limit, or a template the cache
 * can not hold without dropping its own domain, is refused.
 *
 * @param array  $templates   The templates by key and template id
 * @param array  $tlengths    Their record lengths
 * @param array  $tmeta       What each template describes
 * @param array  $tseen       When each key last stored a template or sent a packet
 * @param array  $tfields     The number of fields each key keeps
 * @param string $tkey        The key the template is stored under
 * @param int    $tid         The template id
 * @param int    $fields      The number of fields of the template
 * @param int    $per_key     The most templates a key keeps
 * @param int    $total       The most templates the cache keeps
 * @param int    $field_total The most fields the cache keeps
 *
 * @return bool Whether the template may be stored, with $tfields counting it
 */
function flowview_template_cache_room(array &$templates, array &$tlengths, array &$tmeta, array &$tseen, array &$tfields, string $tkey, int $tid, int $fields, int $per_key, int $total, int $field_total): bool {
	$replaced = isset($templates[$tkey][$tid]);
	$old      = $replaced ? cacti_sizeof($templates[$tkey][$tid]) : 0;

	if ((!$replaced && isset($templates[$tkey]) && cacti_sizeof($templates[$tkey]) >= $per_key) || $fields > $field_total) {
		return false;
	}

	$stored = $replaced ? 0 : 1;

	foreach ($templates as $key_templates) {
		$stored += cacti_sizeof($key_templates);
	}

	$stored_fields = array_sum($tfields) - $old + $fields;

	while ($stored > $total || $stored_fields > $field_total) {
		$oldest = null;

		foreach (array_keys($templates) as $key) {
			if ($key !== $tkey && cacti_sizeof($templates[$key]) && ($oldest === null || ($tseen[$key] ?? 0) < ($tseen[$oldest] ?? 0))) {
				$oldest = $key;
			}
		}

		if ($oldest === null) {
			return false;
		}

		$stored        -= cacti_sizeof($templates[$oldest]);
		$stored_fields -= $tfields[$oldest] ?? 0;

		unset($templates[$oldest], $tlengths[$oldest], $tmeta[$oldest], $tseen[$oldest], $tfields[$oldest]);
	}

	$tfields[$tkey] = ($tfields[$tkey] ?? 0) - $old + $fields;

	return true;
}

/**
 * The exporter address of a peer, without the brackets and port of
 * '[addr]:port' or the port of 'a.b.c.d:port'.  A bare address, IPv4 or
 * IPv6, is returned whole.
 *
 * @param mixed $peer
 *
 * @return mixed
 */
function get_peer_address($peer) {
	$peer = trim((string) $peer);

	if (preg_match('/^\[([^\]]+)\](?::[0-9]+)?$/', $peer, $matches)) {
		return $matches[1];
	}

	if (filter_var($peer, FILTER_VALIDATE_IP) !== false) {
		return $peer;
	}

	/* only an IPv4 address carries a single colon, before its port */
	if (substr_count($peer, ':') == 1) {
		return substr($peer, 0, strpos($peer, ':'));
	}

	return $peer;
}

/**
 * Take the complete export messages off the front of a TCP stream buffer.
 * IPFIX carries its message length in the header (RFC 7011 section 10.4),
 * and a NetFlow v5 export is its 24 byte header and a 48 byte record for
 * each the header counts, so both are split on their length.  NetFlow v9
 * carries no length, so what has arrived past its header is taken as one
 * export.  Anything else means the stream is out of step and is dropped.
 *
 * @param string $buffer The bytes read so far, left with any partial message
 *
 * @return array The complete messages
 */
function flowview_tcp_split_messages(string &$buffer): array {
	$messages = [];

	while (strlen($buffer) >= 4) {
		$version = (ord($buffer[0]) << 8) | ord($buffer[1]);
		$field   = (ord($buffer[2]) << 8) | ord($buffer[3]);

		if ($version == 10) {
			// shorter than an IPFIX header
			$length = $field >= 16 ? $field : 0;
		} elseif ($version == 5) {
			// a v5 export holds 1 to 30 records
			$length = $field >= 1 && $field <= 30 ? 24 + $field * 48 : 0;
		} elseif ($version == 9) {
			if (strlen($buffer) < 20) {
				break;
			}

			$messages[] = $buffer;
			$buffer     = '';

			break;
		} else {
			$length = 0;
		}

		if ($length == 0) {
			$buffer = '';

			break;
		}

		if (strlen($buffer) < $length) {
			break;
		}

		$messages[] = substr($buffer, 0, $length);
		$buffer     = (string) substr($buffer, $length);
	}

	return $messages;
}

/**
 * The key the collector keeps an exporter's templates under.  Template ids
 * are only unique within an exporter's source id (NetFlow v9, RFC 3954
 * section 5.1) or observation domain (IPFIX, RFC 7011 section 8), so two
 * line cards or VRFs behind one address keep their own templates.
 *
 * @param string $ex_addr The exporter
 * @param int    $domain  The source id or observation domain
 *
 * @return string
 */
function flowview_template_key(string $ex_addr, int $domain): string {
	return $ex_addr . '/' . $domain;
}

/**
 * The exporter and domain of a template key.
 *
 * @param string $tkey From flowview_template_key()
 *
 * @return array The exporter and the domain
 */
function flowview_template_key_parts(string $tkey): array {
	$pos = strrpos($tkey, '/');

	if ($pos === false) {
		return [$tkey, 0];
	}

	return [substr($tkey, 0, $pos), (int) substr($tkey, $pos + 1)];
}

/**
 * Create the tables the collector records templates and options data in,
 * when they do not exist yet.  Every listener runs this as it starts, so it
 * only creates and never alters; flowview_template_schema_upgrade() brings
 * an older plugin_flowview_device_templates up to date.
 *
 * @return bool false when a table could not be created
 */
function flowview_template_tables_create(): bool {
	$ok = flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_device_templates` (
		device_id int(11) unsigned NOT NULL default '0',
		ex_addr varchar(46) NOT NULL default '',
		domain_id int(10) unsigned NOT NULL default '0',
		template_id int(11) unsigned NOT NULL default '0',
		supported tinyint unsigned NOT NULL default '0',
		has_app tinyint unsigned NOT NULL default '0',
		options tinyint unsigned NOT NULL default '0',
		column_spec blob default '',
		last_updated timestamp NOT NULL default CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		PRIMARY KEY (device_id, ex_addr, domain_id, template_id))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - List of Stream Templates coming into each of the listeners'") !== false;

	$ok = flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_exporter_sampling` (
		device_id int(11) unsigned NOT NULL default '0',
		ex_addr varchar(46) NOT NULL default '',
		domain_id int(10) unsigned NOT NULL default '0',
		selector_id bigint(20) unsigned NOT NULL default '0',
		sampling_interval int(10) unsigned NOT NULL default '0',
		sampling_algorithm smallint(5) unsigned NOT NULL default '0',
		last_seen timestamp NOT NULL default CURRENT_TIMESTAMP,
		PRIMARY KEY (device_id, ex_addr, domain_id, selector_id))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - Sampling each exporter reports in its options data'") !== false && $ok;

	$ok = flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_exporter_interfaces` (
		device_id int(11) unsigned NOT NULL default '0',
		ex_addr varchar(46) NOT NULL default '',
		domain_id int(10) unsigned NOT NULL default '0',
		if_index int(10) unsigned NOT NULL default '0',
		if_name varchar(64) NOT NULL default '',
		if_descr varchar(255) NOT NULL default '',
		last_seen timestamp NOT NULL default CURRENT_TIMESTAMP,
		PRIMARY KEY (device_id, ex_addr, domain_id, if_index))
		ENGINE=InnoDB,
		ROW_FORMAT=DYNAMIC,
		COMMENT='Plugin Flowview - Interface names each exporter reports in its options data'") !== false && $ok;

	return $ok;
}

/**
 * Key the recorded templates by the exporter's domain as well, record
 * options templates, and create the tables of the options data.  The table
 * of templates only holds what exporters send again within minutes, so an
 * older one is replaced rather than converted.
 *
 * @return bool false when a change could not be made, so the upgrade runs again
 */
function flowview_template_schema_upgrade(): bool {
	$table = 'plugin_flowview_device_templates';

	if (flowview_db_table_exists($table, false) && (!flowview_db_column_exists_now($table, 'domain_id') || !flowview_db_column_exists_now($table, 'options'))) {
		cacti_log('Keying the FlowView templates by exporter, observation domain and template id, and recording options templates.', true, 'FLOWVIEW');

		if (flowview_db_execute("DROP TABLE $table") === false) {
			return false;
		}
	}

	return flowview_template_tables_create();
}

/**
 * Which columns plugin_flowview_device_templates has, as a listener may run
 * before the upgrade has added them.  They are read again every 5 minutes,
 * so a running listener picks them up once the upgrade adds them.
 *
 * @param bool $refresh Read them again
 *
 * @return array domain_id, has_app and options, each true or false
 */
function flowview_template_columns(bool $refresh = false): array {
	static $columns = null;
	static $read    = 0;

	if ($columns === null || $refresh || time() - $read >= 300) {
		$read    = time();
		$columns = [];

		foreach (['domain_id', 'has_app', 'options'] as $column) {
			$columns[$column] = flowview_db_column_exists_now('plugin_flowview_device_templates', $column);
		}
	}

	return $columns;
}

/**
 * Record a template of an exporter's domain.  Exporters resend their
 * templates every few seconds, so it is only written when it changed, when
 * $touch asks for its time to be updated, or when it was last written 5
 * minutes ago, which restores a template the upgrade removed and records the
 * columns it added.
 *
 * @param int    $device_id The listener
 * @param string $ex_addr   The exporter
 * @param int    $domain    The source id or observation domain
 * @param int    $tid       The template id
 * @param array  $fields    The template fields
 * @param bool   $supported Whether FlowView stores its records
 * @param bool   $app       Whether it carries an application
 * @param bool   $options   Whether it is an options template
 * @param bool   $touch     Write it even when it did not change
 *
 * @return bool Whether it was written
 */
function flowview_template_record(int $device_id, string $ex_addr, int $domain, int $tid, array $fields, bool $supported, bool $app, bool $options, bool $touch = false): bool {
	static $state = [];

	$spec  = (string) json_encode($fields);
	$value = hash('sha256', ($supported ? '1' : '0') . ($app ? '1' : '0') . ($options ? '1' : '0') . $spec);
	$key   = $device_id . '|' . flowview_template_key($ex_addr, $domain) . '|' . $tid;

	$now = time();

	if (!$touch && ($state[$key][0] ?? '') === $value && $now - $state[$key][1] < 300) {
		return false;
	}

	/* keep a digest of what was last written, for the templates written most recently */
	unset($state[$key]);

	if (cacti_sizeof($state) >= FLOWVIEW_TEMPLATE_RECORD_STATE) {
		unset($state[array_key_first($state)]);
	}

	$state[$key] = [$value, $now];

	$have    = flowview_template_columns();
	$columns = ['device_id' => $device_id, 'ex_addr' => $ex_addr];

	if ($have['domain_id']) {
		$columns['domain_id'] = $domain;
	}

	$columns['template_id'] = $tid;
	$columns['supported']   = $supported ? 1 : 0;

	if ($have['has_app']) {
		$columns['has_app'] = $app ? 1 : 0;
	}

	if ($have['options']) {
		$columns['options'] = $options ? 1 : 0;
	}

	$columns['column_spec'] = $spec;

	$updates = [];

	foreach (array_keys($columns) as $column) {
		if (!in_array($column, ['device_id', 'ex_addr', 'domain_id', 'template_id'], true)) {
			$updates[] = "$column = VALUES($column)";
		}
	}

	$updates[] = 'last_updated = NOW()';

	flowview_db_execute_prepared('INSERT INTO plugin_flowview_device_templates
		(' . implode(', ', array_keys($columns)) . ')
		VALUES (' . implode(', ', array_fill(0, cacti_sizeof($columns), '?')) . ')
		ON DUPLICATE KEY UPDATE ' . implode(', ', $updates),
		array_values($columns));

	return true;
}

/**
 * What an options template tells the collector about its exporter.
 *
 * @param array $fields The template fields
 *
 * @return array Any of application, sampling and interface
 */
function flowview_options_template_kinds(array $fields): array {
	$keys  = array_column($fields, 'key');
	$kinds = [];

	if (flowview_template_has_application($fields) || in_array(96, $keys, true)) {
		$kinds[] = 'application';
	}

	if (array_intersect([34, 50, 305], $keys)) {
		$kinds[] = 'sampling';
	}

	if (array_intersect([82, 83], $keys) && array_intersect([10, 14, 'scope:2'], $keys)) {
		$kinds[] = 'interface';
	}

	return $kinds;
}

/**
 * A number from an options record.  Numbers are decoded as integers, or as
 * their digits for single bytes in NetFlow v9; a v9 scope field is kept as
 * its bytes, which are read as an unsigned big endian number.
 *
 * @param mixed $value
 * @param bool  $bytes Whether the value is the raw bytes of a scope field
 *
 * @return int|null
 */
function flowview_options_number($value, bool $bytes = false): ?int {
	if ($bytes) {
		if (!is_string($value) || $value === '' || strlen($value) > 8) {
			return null;
		}

		$number = 0;

		foreach (str_split($value) as $byte) {
			$number = ($number << 8) | ord($byte);
		}

		return $number;
	}

	if (is_int($value)) {
		return $value;
	}

	if (is_string($value) && ctype_digit($value)) {
		return (int) $value;
	}

	return null;
}

/**
 * The sampling of an options record: the sampler or selector it describes,
 * the one in N packets it samples and the algorithm.  IPFIX describes
 * systematic sampling as N packets sampled out of N + M (IEs 305 and 306),
 * NetFlow v9 as a sampling interval (IE 34) or a sampler's random interval
 * (IE 50).
 *
 * @param array $data The record
 *
 * @return array|null selector, interval and algorithm, or null when it carries no sampling
 */
function flowview_options_sampling(array $data): ?array {
	$packets  = flowview_options_number($data[305] ?? null);
	$space    = flowview_options_number($data[306] ?? null) ?? 0;
	$random   = flowview_options_number($data[50] ?? null);
	$interval = flowview_options_number($data[34] ?? null);

	if ($packets !== null && $packets > 0) {
		$rate      = (int) round(($packets + $space) / $packets);
		$algorithm = $data[304] ?? $data[35] ?? 0;
	} elseif ($random !== null && $random > 0) {
		$rate      = $random;
		$algorithm = $data[49] ?? $data[35] ?? 0;
	} elseif ($interval !== null && $interval > 0) {
		$rate      = $interval;
		$algorithm = $data[35] ?? 0;
	} else {
		return null;
	}

	return [
		'selector'  => flowview_options_number($data[302] ?? $data[48] ?? 0) ?? 0,
		'interval'  => $rate,
		'algorithm' => flowview_options_number($algorithm) ?? 0,
	];
}

/**
 * The interface name and description of an options record, for the ifIndex
 * of its ingress or egress interface, or of a NetFlow v9 interface scope.
 *
 * @param array $data The record
 *
 * @return array|null index, name and description, or null when it names no interface
 */
function flowview_options_interface(array $data): ?array {
	if (isset($data[10])) {
		$index = flowview_options_number($data[10]);
	} elseif (isset($data[14])) {
		$index = flowview_options_number($data[14]);
	} else {
		$index = flowview_options_number($data['scope:2'] ?? null, true);
	}

	$name  = mb_substr(trim((string) ($data[82] ?? '')), 0, 64);
	$descr = mb_substr(trim((string) ($data[83] ?? '')), 0, 255);

	if ($index === null || ($name === '' && $descr === '')) {
		return null;
	}

	return ['index' => $index, 'name' => $name, 'descr' => $descr];
}

/**
 * Keep what an options record says about its exporter: its sampling and
 * the names of its interfaces.  Exporters resend their options data every
 * few minutes, so a row is only written when it changed, or every hour to
 * show it is still sent.
 *
 * @param int    $device_id The listener
 * @param string $ex_addr   The exporter
 * @param int    $domain    The source id or observation domain
 * @param array  $data      The record
 * @param int    $now       The time
 *
 * @return array What was written, as sampling and interface
 */
function flowview_options_learn_record(int $device_id, string $ex_addr, int $domain, array $data, int $now = 0): array {
	static $seen = [];

	$now     = $now ?: time();
	$written = [];
	$prefix  = $device_id . '|' . flowview_template_key($ex_addr, $domain);

	// an exporter can name many interfaces, but not without end
	$seen = cacti_sizeof($seen) > 100000 ? [] : $seen;

	$sampling = flowview_options_sampling($data);

	if ($sampling !== null) {
		$key   = $prefix . '|s' . $sampling['selector'];
		$value = $sampling['interval'] . '/' . $sampling['algorithm'];

		if (($seen[$key][0] ?? null) !== $value || $now - $seen[$key][1] >= 3600) {
			$seen[$key] = [$value, $now];

			flowview_db_execute_prepared('INSERT INTO plugin_flowview_exporter_sampling
				(device_id, ex_addr, domain_id, selector_id, sampling_interval, sampling_algorithm, last_seen)
				VALUES (?, ?, ?, ?, ?, ?, NOW())
				ON DUPLICATE KEY UPDATE sampling_interval = VALUES(sampling_interval), sampling_algorithm = VALUES(sampling_algorithm), last_seen = NOW()',
				[$device_id, $ex_addr, $domain, $sampling['selector'], $sampling['interval'], $sampling['algorithm']]);

			$written[] = 'sampling';
		}
	}

	$interface = flowview_options_interface($data);

	if ($interface !== null) {
		$key   = $prefix . '|i' . $interface['index'];
		$value = $interface['name'] . "\0" . $interface['descr'];

		if (($seen[$key][0] ?? null) !== $value || $now - $seen[$key][1] >= 3600) {
			$seen[$key] = [$value, $now];

			flowview_db_execute_prepared('INSERT INTO plugin_flowview_exporter_interfaces
				(device_id, ex_addr, domain_id, if_index, if_name, if_descr, last_seen)
				VALUES (?, ?, ?, ?, ?, ?, NOW())
				ON DUPLICATE KEY UPDATE if_name = VALUES(if_name), if_descr = VALUES(if_descr), last_seen = NOW()',
				[$device_id, $ex_addr, $domain, $interface['index'], $interface['name'], $interface['descr']]);

			$written[] = 'interface';
		}
	}

	return $written;
}