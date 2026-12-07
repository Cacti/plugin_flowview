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
