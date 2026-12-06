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
 * The start and end date of a flow record, from its flow uptimes relative to
 * the exporter uptime, or from its start and end times when there is none.
 *
 * @param array     $data        - the decoded record, keyed by field key
 * @param array     $flow_fields - the field key of each flow column
 * @param int|float $flowtime    - the export time of the packet
 * @param int|float $sysuptime   - the exporter uptime from the packet header
 *
 * @return array - the start date, the end date and the exporter uptime used
 */
function flowview_flow_dates(array $data, array $flow_fields, int|float $flowtime, int|float $sysuptime): array {
	$start_time = $data[$flow_fields['start_time']] ?? null;
	$end_time   = $data[$flow_fields['end_time']] ?? null;

	/* a record uptime only applies when the record also carries its end uptime */
	if (isset($data[$flow_fields['sysuptime']]) && isset($end_time) && abs($end_time - $data[$flow_fields['sysuptime']]) < 3) {
		$sysuptime = $data[$flow_fields['sysuptime']];
	} elseif ($sysuptime <= 0) {
		if (isset($start_time) && isset($end_time)) {
			$delta_micro = intval(($end_time - $start_time) / 1000000);
			$delta_sec   = floor($end_time - $start_time);
		} else {
			$delta_micro = $delta_sec = 0;
		}

		$start_date = date('Y-m-d H:i:s', intval($flowtime - $delta_sec)) . '.' . abs((int) substr("{$delta_micro}000000", 0, 6));
		$end_date   = date('Y-m-d H:i:s', intval($flowtime)) . '.' . '000000';

		return [$start_date, $end_date, $sysuptime];
	}

	$delta_start = isset($start_time) ? ($start_time - $sysuptime) / 1000000 : 0;
	$delta_end   = isset($end_time) ? ($end_time - $sysuptime) / 1000000 : 0;

	$start_date = date('Y-m-d H:i:s', intval($flowtime + $delta_start)) . '.' . abs(intval($delta_start*1000000));
	$end_date   = date('Y-m-d H:i:s', intval($flowtime + $delta_end))   . '.' . abs(intval($delta_end*1000000));

	return [$start_date, $end_date, $sysuptime];
}
