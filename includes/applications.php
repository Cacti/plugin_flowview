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
 * Application visibility (Cisco NBAR2 and the vendor equivalents).
 *
 * Every vendor reports the application of a flow differently.  This file
 * turns whatever a record carries into one identity, namespace + scope +
 * key, and maps that identity to a small integer id in
 * plugin_flowview_applications.  The raw partitions only store that id in
 * their app_id column, so names, descriptions and categories can arrive
 * later (or be imported) without rewriting any flow rows.
 *
 *   namespace  Whose application registry the key belongs to (cisco,
 *              fortinet, juniper, paloalto, sonicwall, ntop, citrix, iana,
 *              or penNNN for any other RFC 6759 PANA-L7-PEN enterprise).
 *   scope      '' when the key means the same on every exporter of that
 *              vendor, otherwise the exporter address, for registries that
 *              are local to one device (custom applications, NetScaler
 *              AppName ids, RFC 6759 USER-Defined selectors).
 *   key        The vendor's own identifier for the application.
 */

// Private Enterprise Numbers of the vendors with application decoders
const FLOWVIEW_PEN_CISCO     = 9;
const FLOWVIEW_PEN_JUNIPER   = 2636;
const FLOWVIEW_PEN_CITRIX    = 5951;
const FLOWVIEW_PEN_SONICWALL = 8741;
const FLOWVIEW_PEN_FORTINET  = 12356;
const FLOWVIEW_PEN_PALOALTO  = 25461;
const FLOWVIEW_PEN_NTOP      = 35632;

// Juniper custom application ids start here and are local to the device
const FLOWVIEW_JUNIPER_CUSTOM_APP = 16777216;

// the learned applications kept at most, far beyond the catalogs of every vendor together
const FLOWVIEW_APP_LEARN_LIMIT = 100000;

/**
 * The vendor specific fields FlowView decodes.  NetFlow v9 has no enterprise
 * bit, so vendors use plain field types above 32767 there, while IPFIX
 * carries the enterprise number, which is the 'pen:id' form.
 *
 * @return array
 */
function flowview_app_vendor_fields(): array {
	return [
		// Cisco NetFlow v9 field types, and the same elements under PEN 9 in IPFIX
		12232       => ['name' => 'ciscoApplicationCategoryName',    'pack' => 'string'],
		12233       => ['name' => 'ciscoApplicationSubCategoryName', 'pack' => 'string'],
		12234       => ['name' => 'ciscoApplicationGroupName',       'pack' => 'string'],
		'9:12232'   => ['name' => 'ciscoApplicationCategoryName',    'pack' => 'string'],
		'9:12233'   => ['name' => 'ciscoApplicationSubCategoryName', 'pack' => 'string'],
		'9:12234'   => ['name' => 'ciscoApplicationGroupName',       'pack' => 'string'],

		// Palo Alto Networks PAN-OS NetFlow v9 enterprise templates
		56701       => ['name' => 'panosAppId',                      'pack' => 'string'],
		56702       => ['name' => 'panosUserId',                     'pack' => 'string'],

		// ntop nProbe, NetFlow v9 (57472 + n) and IPFIX (PEN 35632)
		57590       => ['name' => 'ntopL7Proto',                     'pack' => 'unsigned32'],
		57591       => ['name' => 'ntopL7ProtoName',                 'pack' => 'string'],
		'35632:118' => ['name' => 'ntopL7Proto',                     'pack' => 'unsigned32'],
		'35632:119' => ['name' => 'ntopL7ProtoName',                 'pack' => 'string'],

		// Citrix NetScaler AppFlow AppName map and flow records
		'5951:150'  => ['name' => 'netscalerAppNameIncarnation',     'pack' => 'unsigned32'],
		'5951:151'  => ['name' => 'netscalerAppNameAppId',           'pack' => 'unsigned32'],
		'5951:152'  => ['name' => 'netscalerAppName',                'pack' => 'string'],

		// SonicWall IPFIX with extensions
		'8741:22'   => ['name' => 'sonicwallFlowToApplicationId',    'pack' => 'unsigned32'],
		'8741:28'   => ['name' => 'sonicwallTableMapTemplateId',     'pack' => 'unsigned32'],
		'8741:29'   => ['name' => 'sonicwallTableMapName',           'pack' => 'string'],
		'8741:30'   => ['name' => 'sonicwallColumnMapId',            'pack' => 'unsigned32'],
		'8741:31'   => ['name' => 'sonicwallColumnMapName',          'pack' => 'string'],
		'8741:32'   => ['name' => 'sonicwallColumnMapType',          'pack' => 'unsigned32'],
		'8741:33'   => ['name' => 'sonicwallColumnMapStandardId',    'pack' => 'unsigned32'],
	];
}

/**
 * The template fields that carry an application, used to recognise a
 * template as application bearing and to colour it in the template viewer.
 *
 * @return array
 */
function flowview_app_field_keys(): array {
	return [95, 56701, 57590, 57591, '35632:118', '35632:119', '5951:151', '8741:22'];
}

/**
 * The template fields that describe an application rather than identify it.
 *
 * @return array
 */
function flowview_app_metadata_keys(): array {
	return [94, 96, 372, 373, 374, 12232, 12233, 12234, '9:12232', '9:12233', '9:12234', '5951:150', '5951:152'];
}

/**
 * The decoder profiles that can be set on a stream.  Auto works out the
 * vendor from the template and the values themselves.
 *
 * @return array
 */
function flowview_app_profiles(): array {
	return [
		'auto'      => __('Auto Detect', 'flowview'),
		'cisco'     => __('Cisco NBAR2 / RFC 6759', 'flowview'),
		'fortinet'  => __('Fortinet FortiGate', 'flowview'),
		'juniper'   => __('Juniper SRX (AppID)', 'flowview'),
		'paloalto'  => __('Palo Alto Networks (App-ID)', 'flowview'),
		'sonicwall' => __('SonicWall (IPFIX with Extensions)', 'flowview'),
		'ntop'      => __('ntop nProbe (nDPI)', 'flowview'),
		'citrix'    => __('Citrix NetScaler / SD-WAN', 'flowview'),
		'none'      => __('Ignore Application Data', 'flowview'),
	];
}

/**
 * The namespace of a Private Enterprise Number.
 *
 * @param int $pen
 *
 * @return string
 */
function flowview_app_pen_namespace(int $pen): string {
	$known = [
		FLOWVIEW_PEN_CISCO     => 'cisco',
		FLOWVIEW_PEN_JUNIPER   => 'juniper',
		FLOWVIEW_PEN_CITRIX    => 'citrix',
		FLOWVIEW_PEN_SONICWALL => 'sonicwall',
		FLOWVIEW_PEN_FORTINET  => 'fortinet',
		FLOWVIEW_PEN_PALOALTO  => 'paloalto',
		FLOWVIEW_PEN_NTOP      => 'ntop',
	];

	return $known[$pen] ?? 'pen' . $pen;
}

/**
 * A network order unsigned integer of up to 8 bytes.  Values that do not fit
 * a PHP integer are returned as their hexadecimal digits so that they still
 * make a stable key.
 *
 * @param string $bytes
 *
 * @return int|string
 */
function flowview_app_uint(string $bytes): int|string {
	$bytes = ltrim($bytes, "\0");

	if ($bytes === '') {
		return 0;
	}

	if (strlen($bytes) > 8 || (strlen($bytes) == 8 && ord($bytes[0]) > 0x7f)) {
		return bin2hex($bytes);
	}

	$value = 0;

	foreach (str_split($bytes) as $byte) {
		$value = ($value << 8) | ord($byte);
	}

	return $value;
}

/**
 * A printable name from a fixed or variable length string field.  Exporters
 * pad with NUL bytes, and anything that is not printable UTF-8 is dropped
 * rather than stored.
 *
 * @param mixed $value
 *
 * @return string
 */
function flowview_app_text(mixed $value): string {
	if (!is_string($value)) {
		return '';
	}

	$nul = strpos($value, "\0");

	if ($nul !== false) {
		$value = substr($value, 0, $nul);
	}

	$value = trim($value);

	if ($value === '' || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value)) {
		return '';
	}

	return mb_substr($value, 0, 128);
}

/**
 * Whether a 4 byte applicationId (IE 95) is a plain Juniper AppID rather
 * than an RFC 6759 classification engine and selector.  Juniper AppIDs
 * 1-32767 start with a zero byte, which is the invalid engine in RFC 6759,
 * and custom AppIDs (16777216 and up) start with 1, which is IANA-L3 whose
 * selector is a single protocol byte, so a protocol above 255 is impossible.
 *
 * @param string $bytes
 * @param bool   $known Whether this stream was already seen sending Juniper ids
 *
 * @return bool
 */
function flowview_app_is_juniper_id(string $bytes, bool $known = false): bool {
	if (strlen($bytes) != 4) {
		return false;
	}

	$engine = ord($bytes[0]);

	if ($engine == 0) {
		return true;
	}

	if ($engine == 1) {
		return $known || (int) flowview_app_uint(substr($bytes, 1)) > 255;
	}

	return false;
}

/**
 * Decode an applicationId (IE 95) into an identity.
 *
 * @param string $bytes   The raw IE 95 value
 * @param string $ex_addr The exporter, for device local registries
 * @param string $profile The decoder profile of the stream
 * @param bool   $juniper Whether this stream was already seen sending Juniper ids
 *
 * @return array|null namespace, scope and key, or null when there is no application
 */
function flowview_app_decode_ie95(string $bytes, string $ex_addr, string $profile = 'auto', bool $juniper = false): ?array {
	// RFC 6759 ids are a few bytes; a longer value is not an application id, and would not fit the dictionary key
	if ($bytes === '' || strlen($bytes) > 32 || trim($bytes, "\0") === '') {
		return null;
	}

	if ($profile == 'juniper' || (($profile == 'auto' || $profile == 'cisco') && flowview_app_is_juniper_id($bytes, $juniper && $profile == 'auto'))) {
		$id = flowview_app_uint($bytes);

		return [
			'namespace' => 'juniper',
			'scope'     => is_int($id) && $id >= FLOWVIEW_JUNIPER_CUSTOM_APP ? $ex_addr : '',
			'key'       => (string) $id,
		];
	}

	$engine   = ord($bytes[0]);
	$selector = substr($bytes, 1);

	// PANA-L7-PEN, the enterprise number of the registry follows the engine
	if ($engine == 20 && strlen($selector) >= 5) {
		return [
			'namespace' => flowview_app_pen_namespace((int) flowview_app_uint(substr($selector, 0, 4))),
			'scope'     => '',
			'key'       => (string) flowview_app_uint(substr($selector, 4)),
		];
	}

	$key = $engine . ':' . flowview_app_uint($selector);

	switch ($engine) {
		case 1:  // IANA-L3, the IP protocol number
		case 3:  // IANA-L4, the well known port
		case 18: // ETHERTYPE
		case 19: // LLC
			return ['namespace' => 'iana', 'scope' => '', 'key' => $key];
		case 6:  // USER-Defined, local to the exporter
			return ['namespace' => flowview_app_profile_namespace($profile), 'scope' => $ex_addr, 'key' => $key];
		default: // PANA-L2/L3/L4/L7, the registry of the exporter's manufacturer
			return ['namespace' => flowview_app_profile_namespace($profile), 'scope' => '', 'key' => $key];
	}
}

/**
 * The namespace an RFC 6759 proprietary (PANA) selector belongs to, which is
 * the manufacturer of the exporter.  Auto assumes Cisco, which is the only
 * vendor known to use these engines without a PEN, apart from Citrix SD-WAN
 * and Fortinet, which a stream profile selects.
 *
 * @param string $profile
 *
 * @return string
 */
function flowview_app_profile_namespace(string $profile): string {
	return in_array($profile, ['fortinet', 'citrix'], true) ? $profile : 'cisco';
}

/**
 * The application identity of a decoded flow or options record, with any
 * name, description and category it carries.
 *
 * @param array  $data    The decoded record, keyed by field key
 * @param string $ex_addr The exporter
 * @param string $profile The decoder profile of the stream
 * @param bool   $juniper Whether this stream was already seen sending Juniper ids
 *
 * @return array|null
 */
function flowview_app_identity(array $data, string $ex_addr, string $profile = 'auto', bool $juniper = false): ?array {
	if ($profile == 'none') {
		return null;
	}

	$identity = null;
	$name     = '';

	if (isset($data[56701])) {
		// Palo Alto exports the App-ID name only, there is no numeric id
		$name = flowview_app_text($data[56701]);

		if ($name !== '') {
			$identity = ['namespace' => 'paloalto', 'scope' => '', 'key' => 'name:' . strtolower($name)];
		}
	} elseif (isset($data[57590]) || isset($data['35632:118']) || isset($data[57591]) || isset($data['35632:119'])) {
		$name = flowview_app_text($data[57591] ?? $data['35632:119'] ?? '');
		$id   = $data[57590] ?? $data['35632:118'] ?? '';

		if (is_numeric($id) && (int) $id > 0) {
			$identity = ['namespace' => 'ntop', 'scope' => '', 'key' => (string) (int) $id];
		} elseif ($name !== '') {
			$identity = ['namespace' => 'ntop', 'scope' => '', 'key' => 'name:' . strtolower($name)];
		}
	} elseif (isset($data['5951:151'])) {
		// NetScaler AppName ids are assigned by each appliance
		if ((int) $data['5951:151'] > 0) {
			$identity = ['namespace' => 'citrix', 'scope' => $ex_addr, 'key' => (int) ($data['5951:150'] ?? 0) . ':' . (int) $data['5951:151']];
			$name     = flowview_app_text($data['5951:152'] ?? '');
		}
	} elseif (isset($data['8741:22'])) {
		if ((int) $data['8741:22'] > 0) {
			$identity = ['namespace' => 'sonicwall', 'scope' => '', 'key' => (string) (int) $data['8741:22']];
		}
	} elseif (isset($data[95]) && is_string($data[95])) {
		$identity = flowview_app_decode_ie95($data[95], $ex_addr, $profile, $juniper);
	}

	if ($identity === null) {
		return null;
	}

	if ($name === '') {
		$name = flowview_app_text($data[96] ?? '');
	}

	$identity['name']         = $name;
	$identity['description']  = flowview_app_text($data[94] ?? '');
	$identity['category']     = flowview_app_text($data[372] ?? $data[12232] ?? $data['9:12232'] ?? '');
	$identity['sub_category'] = flowview_app_text($data[373] ?? $data[12233] ?? $data['9:12233'] ?? '');
	$identity['app_group']    = flowview_app_text($data[374] ?? $data[12234] ?? $data['9:12234'] ?? '');

	return $identity;
}

/**
 * Work out the decoder profile of a stream from one of its templates.  Only
 * the signals that are unambiguous are used, anything else stays auto.
 *
 * @param array $fields The template fields, each with its key and length
 *
 * @return string
 */
function flowview_app_detect_profile(array $fields): string {
	foreach ($fields as $field) {
		$key = $field['key'] ?? $field['field_id'] ?? '';

		if ($key === 56701 || $key === 56702) {
			return 'paloalto';
		}

		if (in_array($key, [57590, 57591, '35632:118', '35632:119'], true)) {
			return 'ntop';
		}

		if (is_string($key)) {
			if (strncmp($key, FLOWVIEW_PEN_SONICWALL . ':', 5) === 0) {
				return 'sonicwall';
			}

			if (strncmp($key, FLOWVIEW_PEN_CITRIX . ':', 5) === 0) {
				return 'citrix';
			}
		}
	}

	return 'auto';
}

/**
 * The name to use for an application that only has an IANA identity: the
 * IP protocol, port service or frame type.  These registries are public, so
 * nothing needs importing for them.
 *
 * @param string $key engine:selector
 *
 * @return string
 */
function flowview_app_iana_name(string $key): string {
	if (!preg_match('/^([0-9]+):([0-9]+)$/', $key, $matches)) {
		return '';
	}

	$selector = (int) $matches[2];

	switch ((int) $matches[1]) {
		case 1:
			$name = function_exists('getprotobynumber') ? getprotobynumber($selector) : false;

			return $name !== false ? strtolower($name) : 'ip-proto-' . $selector;
		case 3:
			$name = function_exists('getservbyport') ? (getservbyport($selector, 'tcp') ?: getservbyport($selector, 'udp')) : false;

			return $name !== false ? $name : 'port-' . $selector;
		case 18:
			return sprintf('ethertype-0x%04x', $selector);
		case 19:
			return sprintf('llc-0x%02x', $selector);
	}

	return '';
}

/**
 * The id of an application in plugin_flowview_applications, adding it the
 * first time it is seen.  Any name or category the identity carries is
 * stored when it is new or has changed.  Ids are cached, so a collector only
 * goes to the database for applications it has not seen yet.
 *
 * @param array       $identity From flowview_app_identity() or an import
 * @param string      $source   learned, imported or migrated
 * @param string|null $today    The date, Y-m-d, or null for today
 *
 * @return int The id, or 0 when it could not be stored
 */
function flowview_app_lookup(array $identity, string $source = 'learned', ?string $today = null): int {
	static $cache = [];

	$today ??= date('Y-m-d');

	if (!isset($identity['namespace'], $identity['key'])) {
		return 0;
	}

	$namespace = substr((string) $identity['namespace'], 0, 20);
	$scope     = substr((string) ($identity['scope'] ?? ''), 0, 46);
	$key       = substr((string) $identity['key'], 0, 80);
	$cache_key = $namespace . '|' . $scope . '|' . $key;

	$meta = [];

	foreach (['name', 'description', 'category', 'sub_category', 'app_group'] as $column) {
		if (isset($identity[$column]) && $identity[$column] !== '') {
			$meta[$column] = (string) $identity[$column];
		}
	}

	if (isset($cache[$cache_key])) {
		$entry = $cache[$cache_key];

		if (!cacti_sizeof($meta) || $entry['meta'] === serialize($meta)) {
			// seen today, recorded once a day so the retention keeps every application a retained flow uses
			if ($entry['seen'] === $today) {
				return $entry['id'];
			}

			flowview_app_mark_seen($entry['id']);

			/*
			 * The retention can have removed the row.  The update does not tell,
			 * as it changes nothing when another collector marked it today.  A
			 * failed read is false, not the empty row, and keeps the id.
			 */
			$row = flowview_db_fetch_row_prepared('SELECT id
				FROM plugin_flowview_applications
				WHERE id = ?',
				[$entry['id']]);

			if ($row !== []) {
				$cache[$cache_key]['seen'] = $today;

				return $entry['id'];
			}

			unset($cache[$cache_key]);
		}
	}

	if (cacti_sizeof($cache) > 20000) {
		$cache = [];
	}

	$row = flowview_db_fetch_row_prepared('SELECT id, name, description, category, sub_category, app_group
		FROM plugin_flowview_applications
		WHERE namespace = ?
		AND scope = ?
		AND app_key = ?',
		[$namespace, $scope, $key]);

	if (!is_array($row) || !cacti_sizeof($row)) {
		if ($source == 'learned' && !flowview_app_learn_room()) {
			return 0;
		}

		if (!isset($meta['name']) && $namespace == 'iana') {
			$meta['name'] = flowview_app_iana_name($key);
		}

		flowview_db_execute_prepared('INSERT IGNORE INTO plugin_flowview_applications
			(namespace, scope, app_key, name, description, category, sub_category, app_group, source, first_seen, last_updated, last_seen)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), CURDATE())',
			[$namespace, $scope, $key, $meta['name'] ?? '', $meta['description'] ?? '', $meta['category'] ?? '',
				$meta['sub_category'] ?? '', $meta['app_group'] ?? '', $source]);

		$row = flowview_db_fetch_row_prepared('SELECT id, name, description, category, sub_category, app_group
			FROM plugin_flowview_applications
			WHERE namespace = ?
			AND scope = ?
			AND app_key = ?',
			[$namespace, $scope, $key]);

		if (!is_array($row) || !isset($row['id'])) {
			return 0;
		}
	} else {
		flowview_app_mark_seen((int) $row['id']);

		$changed = [];

		foreach ($meta as $column => $value) {
			if ((string) ($row[$column] ?? '') !== $value) {
				$changed[$column] = $value;
			}
		}

		if (cacti_sizeof($changed)) {
			$set = implode(', ', array_map(function ($column) {
				return "$column = ?";
			}, array_keys($changed)));

			flowview_db_execute_prepared("UPDATE plugin_flowview_applications
				SET $set, source = IF(source = 'imported' AND ? = 'learned', source, ?), last_updated = NOW()
				WHERE id = ?",
				array_merge(array_values($changed), [$source, $source, $row['id']]));
		}
	}

	$cache[$cache_key] = ['id' => (int) $row['id'], 'meta' => serialize($meta), 'seen' => $today];

	return (int) $row['id'];
}

/**
 * Record that an application was seen today.
 *
 * @param int $id The application id
 *
 * @return void
 */
function flowview_app_mark_seen(int $id): void {
	flowview_db_execute_prepared('UPDATE plugin_flowview_applications
		SET last_seen = CURDATE()
		WHERE id = ?
		AND last_seen < CURDATE()',
		[$id]);
}

/**
 * Whether another learned application may be added.  Exporters add an
 * application for every identity they send, so the learned applications are
 * capped, in case an exporter sends identities without end.  The count is read
 * again every five minutes.
 *
 * @param bool $refresh Read the count again now
 *
 * @return bool
 */
function flowview_app_learn_room(bool $refresh = false): bool {
	static $count = 0, $checked = 0, $warned = 0;

	if ($refresh || time() - $checked >= 300) {
		$count   = (int) flowview_db_fetch_cell("SELECT COUNT(*) FROM plugin_flowview_applications WHERE source = 'learned'");
		$checked = time();
	}

	if ($count < FLOWVIEW_APP_LEARN_LIMIT) {
		$count++;

		return true;
	}

	if (time() - $warned >= 3600) {
		cacti_log('WARNING: FlowView has learned ' . FLOWVIEW_APP_LEARN_LIMIT . ' applications, and stores the flows of new ones without an application until the retention removes unused ones', false, 'FLOWVIEW');
		$warned = time();
	}

	return false;
}

/**
 * The cleanup of the learned applications that no retained flow or summary
 * can use: those not seen for longer than both retentions.  Imported and
 * migrated applications are kept.
 *
 * @return array{0: string, 1: int} The bounded DELETE and its batch size
 */
function flowview_app_cleanup_query(): array {
	$keep = max((int) read_config_option('flowview_retention'), fv_nbar_retention_days()) + 2;

	return ["DELETE FROM plugin_flowview_applications WHERE source = 'learned' AND last_seen < CURDATE() - INTERVAL $keep DAY LIMIT 10000", 10000];
}

/**
 * Set an entry of a per-exporter map, keeping at most 64 exporters and 1024
 * entries for each, the oldest going first.  A SonicWall describes a few
 * dozen tables and columns, so the bound only stops a stream that does not.
 *
 * @param array  $map     The map, by exporter
 * @param string $ex_addr The exporter
 * @param int    $id      The entry
 * @param string $value   Its value
 *
 * @return void
 */
function flowview_app_bounded_map(array &$map, string $ex_addr, int $id, string $value): void {
	// unset rather than array_shift(), which would renumber the integer ids
	if (!isset($map[$ex_addr]) && cacti_sizeof($map) >= 64) {
		unset($map[array_key_first($map)]);
	}

	if (!isset($map[$ex_addr][$id]) && cacti_sizeof($map[$ex_addr] ?? []) >= 1024) {
		unset($map[$ex_addr][array_key_first($map[$ex_addr])]);
	}

	$map[$ex_addr][$id] = $value;
}

/**
 * Learn the SonicWall table map, column map and Applications table.  The
 * firewall describes its own enterprise templates through the Table Map
 * (template id to table name) and Column Map (column id to column name), so
 * the Applications table is found by its name rather than a fixed id.
 *
 * @param array  $data    The decoded record
 * @param int    $tid     The template the record used
 * @param string $ex_addr The exporter
 *
 * @return bool Whether the record was SonicWall metadata
 */
function flowview_app_learn_sonicwall(array $data, int $tid, string $ex_addr): bool {
	static $tables  = [];
	static $columns = [];

	if (isset($data['8741:28'], $data['8741:29'])) {
		flowview_app_bounded_map($tables, $ex_addr, (int) $data['8741:28'], strtolower(flowview_app_text($data['8741:29'])));

		return true;
	}

	if (isset($data['8741:30'], $data['8741:31'])) {
		flowview_app_bounded_map($columns, $ex_addr, (int) $data['8741:30'], strtolower(flowview_app_text($data['8741:31'])));

		return true;
	}

	if (strpos($tables[$ex_addr][$tid] ?? '', 'app') !== 0) {
		return false;
	}

	$id       = $data['8741:22'] ?? null;
	$name     = '';
	$category = '';

	foreach ($data as $key => $value) {
		if (!is_string($key) || strncmp($key, '8741:', 5) !== 0) {
			continue;
		}

		$column = $columns[$ex_addr][(int) substr($key, 5)] ?? '';

		if ($id === null && preg_match('/(^|[^a-z])(app|application)[ _]?id$|^id$/', $column)) {
			$id = is_string($value) ? flowview_app_uint($value) : $value;
		} elseif ($name === '' && preg_match('/name/', $column) && strpos($column, 'cat') === false) {
			$name = flowview_app_text($value);
		} elseif ($category === '' && preg_match('/cat.*name|category/', $column)) {
			$category = flowview_app_text($value);
		}
	}

	if (is_numeric($id) && (int) $id > 0 && $name !== '') {
		flowview_app_lookup([
			'namespace' => 'sonicwall',
			'scope'     => '',
			'key'       => (string) (int) $id,
			'name'      => $name,
			'category'  => $category,
		]);
	}

	return true;
}

/**
 * Store whatever an options or mapping record says about an application.
 *
 * @param array  $data    The decoded record
 * @param int    $tid     The template the record used
 * @param string $ex_addr The exporter
 * @param string $profile The decoder profile of the stream
 * @param bool   $juniper Whether this stream was already seen sending Juniper ids
 *
 * @return int The application id, or 0 when the record named none
 */
function flowview_app_learn_record(array $data, int $tid, string $ex_addr, string $profile = 'auto', bool $juniper = false): int {
	if ($profile == 'none') {
		return 0;
	}

	if (flowview_app_learn_sonicwall($data, $tid, $ex_addr)) {
		return 0;
	}

	$identity = flowview_app_identity($data, $ex_addr, $profile, $juniper);

	if ($identity === null || ($identity['name'] === '' && $identity['description'] === '' && $identity['category'] === '')) {
		return 0;
	}

	return flowview_app_lookup($identity);
}

/**
 * Parse an application catalog for flowview_app_import.php.  Only catalogs
 * the operator produces from their own devices or software are read, so
 * nothing proprietary needs to ship with FlowView.
 *
 *   cisco    Output of 'show ip nbar protocol-id' (name, id, type)
 *   juniper  Output of 'show services application-identification application summary'
 *   ndpi     The ndpi_protocol_ids.h header of an nDPI source tree
 *   csv      namespace,key,name[,description,category,sub_category,app_group[,scope]]
 *
 * @param string $format
 * @param string $text
 *
 * @return array The identities found
 */
function flowview_app_parse_catalog(string $format, string $text): array {
	$found = [];

	foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
		if (trim($line) === '' || preg_match('/^\s*(#|-{3,})/', $line)) {
			continue;
		}

		switch ($format) {
			case 'cisco':
				if (preg_match('/^\s*([A-Za-z0-9][\w.\-]*)\s+([0-9]+)\s+(L[2347])\b/i', $line, $m)) {
					$engines = ['L2' => 12, 'L3' => 1, 'L4' => 3, 'L7' => 13];
					$engine  = $engines[strtoupper($m[3])];

					$found[] = [
						'namespace' => in_array($engine, [1, 3], true) ? 'iana' : 'cisco',
						'scope'     => '',
						'key'       => $engine . ':' . (int) $m[2],
						'name'      => $m[1],
					];
				}

				break;
			case 'juniper':
				if (preg_match('/^\s*([A-Za-z0-9][\w:.\-]*)\s+(?:Yes|No)\s+([0-9]+)\b/i', $line, $m)) {
					$found[] = [
						'namespace' => 'juniper',
						'scope'     => '',
						'key'       => (string) (int) $m[2],
						'name'      => $m[1],
					];
				}

				break;
			case 'ndpi':
				if (preg_match('/^\s*NDPI_PROTOCOL_([A-Z0-9_]+)\s*=\s*([0-9]+)/', $line, $m) && $m[1] != 'UNKNOWN') {
					$found[] = [
						'namespace' => 'ntop',
						'scope'     => '',
						'key'       => (string) (int) $m[2],
						'name'      => $m[1],
					];
				}

				break;
			case 'csv':
				$cols = array_map('strval', str_getcsv($line, ',', '"', ''));

				if (cacti_sizeof($cols) >= 3 && preg_match('/^[a-z][a-z0-9]{1,19}$/', trim($cols[0])) && trim($cols[1]) !== '' && strtolower(trim($cols[0])) != 'namespace') {
					$found[] = [
						'namespace'    => trim($cols[0]),
						'scope'        => trim($cols[7] ?? ''),
						'key'          => trim($cols[1]),
						'name'         => flowview_app_text($cols[2]),
						'description'  => flowview_app_text($cols[3] ?? ''),
						'category'     => flowview_app_text($cols[4] ?? ''),
						'sub_category' => flowview_app_text($cols[5] ?? ''),
						'app_group'    => flowview_app_text($cols[6] ?? ''),
					];
				}

				break;
		}
	}

	return $found;
}

/**
 * The display names of a set of application ids, falling back to the
 * namespace and key while the exporter has not sent a name yet.
 *
 * @param array $ids
 *
 * @return array id => name
 */
function flowview_app_names(array $ids): array {
	static $cache = [];

	$ids     = array_values(array_unique(array_filter(array_map('intval', $ids))));
	$missing = array_values(array_diff($ids, array_keys($cache)));

	if (cacti_sizeof($missing)) {
		foreach (array_chunk($missing, 500) as $chunk) {
			$rows = flowview_db_fetch_assoc_prepared('SELECT id, namespace, app_key, name
				FROM plugin_flowview_applications
				WHERE id IN (' . implode(', ', array_fill(0, cacti_sizeof($chunk), '?')) . ')',
				$chunk);

			foreach ((array) $rows as $row) {
				$cache[(int) $row['id']] = $row['name'] != '' ? $row['name'] : $row['namespace'] . ' ' . $row['app_key'];
			}
		}

		foreach ($missing as $id) {
			if (!isset($cache[$id])) {
				$cache[$id] = '#' . $id;
			}
		}
	}

	$names = [];

	foreach ($ids as $id) {
		$names[$id] = $cache[$id];
	}

	return $names;
}

/**
 * The display name of one application id.
 *
 * @param mixed $id
 *
 * @return string
 */
function flowview_app_name(mixed $id): string {
	if ((int) $id <= 0) {
		return __('Unclassified', 'flowview');
	}

	return flowview_app_names([(int) $id])[(int) $id];
}

/**
 * The Applications criteria of a Filter as saved: text only, trimmed and cut
 * to the column, so an array or anything else sent for it saves as nothing.
 *
 * @param mixed $value The submitted value
 *
 * @return string
 */
function flowview_app_filter_text(mixed $value): string {
	return is_string($value) ? mb_substr(trim($value), 0, 255) : '';
}

/**
 * The application ids a Filter's Application criteria select.  Each comma
 * separated term is an application id, or a name that may use * as a
 * wildcard, matched without regard to case.
 *
 * @param string $filter
 *
 * @return array
 */
function flowview_app_filter_ids(string $filter): array {
	$ids  = [];
	$like = [];

	foreach (explode(',', $filter) as $term) {
		$term = trim($term);

		if ($term === '') {
			continue;
		}

		if (ctype_digit($term)) {
			$ids[] = (int) $term;
		} else {
			$like[] = str_replace('*', '%', addcslashes(strtolower($term), '%_\\'));
		}
	}

	if (cacti_sizeof($like)) {
		$rows = flowview_db_fetch_assoc_prepared('SELECT id
			FROM plugin_flowview_applications
			WHERE ' . implode(' OR ', array_fill(0, cacti_sizeof($like), 'LOWER(name) LIKE ?')),
			$like);

		foreach ((array) $rows as $row) {
			$ids[] = (int) $row['id'];
		}
	}

	return array_values(array_unique($ids));
}

/**
 * Create the application dictionary.
 *
 * @return void
 */
function flowview_app_create_tables(): void {
	flowview_db_execute("CREATE TABLE IF NOT EXISTS `plugin_flowview_applications` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`namespace` varchar(20) NOT NULL DEFAULT '',
		`scope` varchar(46) NOT NULL DEFAULT '',
		`app_key` varchar(80) NOT NULL DEFAULT '',
		`name` varchar(128) NOT NULL DEFAULT '',
		`description` varchar(255) NOT NULL DEFAULT '',
		`category` varchar(64) NOT NULL DEFAULT '',
		`sub_category` varchar(64) NOT NULL DEFAULT '',
		`app_group` varchar(64) NOT NULL DEFAULT '',
		`source` varchar(10) NOT NULL DEFAULT 'learned',
		`first_seen` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
		`last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
		`last_seen` date NOT NULL DEFAULT '1970-01-01',
		PRIMARY KEY (`id`),
		UNIQUE KEY `identity` (`namespace`, `scope`, `app_key`),
		KEY `name` (`name`),
		KEY `learned` (`source`, `last_seen`))
		ENGINE=InnoDB
		ROW_FORMAT=DYNAMIC
		COMMENT='Plugin Flowview - Applications reported by exporters (NBAR2 and vendor equivalents)'");
}
