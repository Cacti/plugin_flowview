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

/**
 * The column definitions of the Internet Routing Registry tables.  A column
 * has the same definition in every table, except where a table overrides it.
 *
 * @return array<string, string>
 */
function flowview_irr_columns(): array {
	return [
		'abuse_c'          => 'varchar(128) NOT NULL DEFAULT \'\'',
		'abuse_mailbox'    => 'varchar(128) NOT NULL DEFAULT \'\'',
		'address'          => 'text NOT NULL DEFAULT \'\'',
		'admin_c'          => 'varchar(255) NOT NULL DEFAULT \'\'',
		'aggr_bndry'       => 'varchar(64) NOT NULL DEFAULT \'\'',
		'aggr_mtd'         => 'varchar(64) NOT NULL DEFAULT \'\'',
		'alias'            => 'varchar(64) NOT NULL DEFAULT \'\'',
		'as_block'         => 'varchar(32) NOT NULL DEFAULT \'\'',
		'as_name'          => 'varchar(128) NOT NULL DEFAULT \'\'',
		'as_set'           => 'varchar(128) NOT NULL DEFAULT \'\'',
		'assignment_size'  => 'int unsigned NOT NULL DEFAULT \'0\'',
		'aut_num'          => 'varchar(20) NOT NULL DEFAULT \'\'',
		'auth'             => 'text NOT NULL DEFAULT \'\'',
		'author'           => 'varchar(64) NOT NULL DEFAULT \'\'',
		'changed'          => 'text NOT NULL DEFAULT \'\'',
		'components'       => 'text NOT NULL DEFAULT \'\'',
		'contact'          => 'varchar(255) NOT NULL DEFAULT \'\'',
		'country'          => 'text NOT NULL DEFAULT \'\'',
		'created'          => 'timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\'',
		'default'          => 'text NOT NULL DEFAULT \'\'',
		'descr'            => 'mediumtext NOT NULL DEFAULT \'\'',
		'dom_net'          => 'varchar(32) NOT NULL DEFAULT \'\'',
		'domain'           => 'varchar(128) NOT NULL DEFAULT \'\'',
		'ds_rdata'         => 'text NOT NULL DEFAULT \'\'',
		'e_mail'           => 'varchar(255) NOT NULL DEFAULT \'\'',
		'encryption'       => 'varchar(255) NOT NULL DEFAULT \'\'',
		'export'           => 'mediumtext NOT NULL DEFAULT \'\'',
		'export_comps'     => 'varchar(128) NOT NULL DEFAULT \'\'',
		'export_via'       => 'text NOT NULL DEFAULT \'\'',
		'family'           => 'tinyint unsigned AS (IF(LOCATE(\':\', `route`) > 0, 6, 4)) STORED',
		'fax_no'           => 'varchar(64) NOT NULL DEFAULT \'\'',
		'filter'           => 'text NOT NULL DEFAULT \'\'',
		'filter_set'       => 'varchar(64) NOT NULL DEFAULT \'\'',
		'form'             => 'varchar(128) NOT NULL DEFAULT \'\'',
		'geofeed'          => 'varchar(255) NOT NULL DEFAULT \'\'',
		'geoidx'           => 'varchar(255) NOT NULL DEFAULT \'\'',
		'geoloc'           => 'varchar(64) NOT NULL DEFAULT \'\'',
		'holes'            => 'text NOT NULL DEFAULT \'\'',
		'ifaddr'           => 'text NOT NULL DEFAULT \'\'',
		'import'           => 'mediumtext NOT NULL DEFAULT \'\'',
		'import_via'       => 'text NOT NULL DEFAULT \'\'',
		'inet_rtr'         => 'varchar(64) NOT NULL DEFAULT \'\'',
		'inetnum'          => 'varchar(64) NOT NULL DEFAULT \'\'',
		'inject'           => 'varchar(32) NOT NULL DEFAULT \'\'',
		'interface'        => 'text NOT NULL DEFAULT \'\'',
		'irt'              => 'varchar(64) NOT NULL DEFAULT \'\'',
		'irt_nfy'          => 'varchar(128) NOT NULL DEFAULT \'\'',
		'language'         => 'varchar(16) NOT NULL DEFAULT \'\'',
		'last_modified'    => 'timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\'',
		'local_as'         => 'varchar(20) NOT NULL DEFAULT \'\'',
		'mbrs_by_ref'      => 'varchar(255) NOT NULL DEFAULT \'\'',
		'member_of'        => 'text NOT NULL DEFAULT \'\'',
		'members'          => 'longtext NOT NULL DEFAULT \'\'',
		'mnt_by'           => 'text NOT NULL DEFAULT \'\'',
		'mnt_domains'      => 'varchar(128) NOT NULL DEFAULT \'\'',
		'mnt_irt'          => 'varchar(128) NOT NULL DEFAULT \'\'',
		'mnt_lower'        => 'varchar(255) NOT NULL DEFAULT \'\'',
		'mnt_nfy'          => 'text NOT NULL DEFAULT \'\'',
		'mnt_ref'          => 'text NOT NULL DEFAULT \'\'',
		'mnt_routes'       => 'text NOT NULL DEFAULT \'\'',
		'mntner'           => 'varchar(128) NOT NULL DEFAULT \'\'',
		'mp_default'       => 'text NOT NULL DEFAULT \'\'',
		'mp_export'        => 'mediumtext NOT NULL DEFAULT \'\'',
		'mp_filter'        => 'mediumtext NOT NULL DEFAULT \'\'',
		'mp_import'        => 'mediumtext NOT NULL DEFAULT \'\'',
		'mp_members'       => 'longtext NOT NULL DEFAULT \'\'',
		'mp_peer'          => 'text NOT NULL DEFAULT \'\'',
		'mp_peering'       => 'text NOT NULL DEFAULT \'\'',
		'netname'          => 'varchar(128) NOT NULL DEFAULT \'\'',
		'nic_hdl'          => 'varchar(64) NOT NULL DEFAULT \'\'',
		'notify'           => 'text NOT NULL DEFAULT \'\'',
		'nserver'          => 'text NOT NULL DEFAULT \'\'',
		'org'              => 'varchar(128) NOT NULL DEFAULT \'\'',
		'org_name'         => 'varchar(255) NOT NULL DEFAULT \'\'',
		'org_type'         => 'varchar(20) NOT NULL DEFAULT \'\'',
		'organisation'     => 'varchar(32) NOT NULL DEFAULT \'\'',
		'origin'           => 'varchar(20) NOT NULL DEFAULT \'\'',
		'origin_asn'       => 'bigint unsigned AS (IF(`origin` REGEXP \'^AS[0-9]{1,10}$\', CAST(SUBSTRING(`origin`, 3) AS UNSIGNED), 0)) STORED',
		'peer'             => 'text NOT NULL DEFAULT \'\'',
		'peering'          => 'text NOT NULL DEFAULT \'\'',
		'peering_set'      => 'varchar(64) NOT NULL DEFAULT \'\'',
		'person'           => 'varchar(96) NOT NULL DEFAULT \'\'',
		'phone'            => 'varchar(255) NOT NULL DEFAULT \'\'',
		'ping_hdl'         => 'varchar(20) NOT NULL DEFAULT \'\'',
		'pingable'         => 'text NOT NULL DEFAULT \'\'',
		'poem'             => 'varchar(64) NOT NULL DEFAULT \'\'',
		'poetic_form'      => 'varchar(64) NOT NULL DEFAULT \'\'',
		'prefix_len'       => 'smallint unsigned AS (IF(`route` REGEXP \'/[0-9]{1,3}$\', CAST(SUBSTRING_INDEX(`route`, \'/\', -1) AS UNSIGNED), IF(LOCATE(\':\', `route`) > 0, 128, 32))) STORED',
		'prefixlen'        => 'varchar(255) NOT NULL DEFAULT \'\'',
		'present'          => 'tinyint(3) unsigned not null default \'1\'',
		'refer'            => 'varchar(32) NOT NULL DEFAULT \'\'',
		'referral_by'      => 'varchar(32) NOT NULL DEFAULT \'\'',
		'reg_nr'           => 'varchar(128) NOT NULL DEFAULT \'\'',
		'remarks'          => 'mediumtext NOT NULL DEFAULT \'\'',
		'roa_uri'          => 'varchar(255) NOT NULL DEFAULT \'\'',
		'role'             => 'varchar(192) NOT NULL DEFAULT \'\'',
		'route'            => 'varchar(64) NOT NULL DEFAULT \'\'',
		'route_set'        => 'varchar(128) NOT NULL DEFAULT \'\'',
		'route_start'      => 'char(32) CHARACTER SET ascii AS (IF(LOCATE(\':\', `route`) > 0, COALESCE(LOWER(HEX(INET6_ATON(SUBSTRING_INDEX(`route`, \'/\', 1)))), \'\'), COALESCE(LPAD(LOWER(HEX(INET_ATON(SUBSTRING_INDEX(`route`, \'/\', 1)))), 8, \'0\'), \'\'))) STORED',
		'rs_in'            => 'varchar(64) NOT NULL DEFAULT \'\'',
		'rs_out'           => 'varchar(64) NOT NULL DEFAULT \'\'',
		'rtr_set'          => 'varchar(64) NOT NULL DEFAULT \'\'',
		'signature'        => 'varchar(255) NOT NULL DEFAULT \'\'',
		'source'           => 'varchar(20) NOT NULL DEFAULT \'\'',
		'sponsoring_org'   => 'varchar(20) NOT NULL DEFAULT \'\'',
		'status'           => 'varchar(128) NOT NULL DEFAULT \'\'',
		'sub_dom'          => 'varchar(64) NOT NULL DEFAULT \'\'',
		'tech_c'           => 'varchar(255) NOT NULL DEFAULT \'\'',
		'text'             => 'text NOT NULL DEFAULT \'\'',
		'trouble'          => 'text NOT NULL DEFAULT \'\'',
		'type'             => 'varchar(20) NOT NULL DEFAULT \'\'',
		'upd_to'           => 'text NOT NULL DEFAULT \'\'',
		'zone_c'           => 'varchar(128) NOT NULL DEFAULT \'\'',
	];
}

/**
 * The Internet Routing Registry tables: their columns in order, their keys,
 * any column whose definition differs from flowview_irr_columns(), and their
 * comment.
 *
 * @return array<string, array{columns: string, keys: list<string>, override?: array<string, string>, comment: string}>
 */
function flowview_irr_tables(): array {
	return [
		'route' => [
			'columns'  => 'route source descr remarks origin mnt_by mnt_lower mnt_routes aggr_bndry aggr_mtd holes status org country admin_c tech_c member_of notify geoidx roa_uri export_comps components pingable ping_hdl inject changed created present last_modified family route_start prefix_len origin_asn',
			'keys'     => [
				'PRIMARY KEY (`route`,`source`,`origin`)', 'KEY `route` (`route`)', 'KEY `source` (`source`)', 'KEY `origin` (`origin`)',
				// the CIDR/Routes page sorts and filters by these, and searches the text; each holds a sort of flowview_irr_route_sorts() in full,
				// and the key of the route, so the keys of a page are read from the index alone, as Aria and MyISAM keep no key in an index
				'KEY `route_sort` (`family`,`route_start`,`prefix_len`,`source`,`origin`,`route`)', 'KEY `source_route` (`source`,`family`,`route_start`,`prefix_len`,`origin`,`route`)',
				'KEY `origin_asn` (`origin_asn`,`family`,`route_start`,`prefix_len`,`source`,`origin`,`route`)', 'FULLTEXT KEY `descr_mnt_by` (`descr`,`mnt_by`)',
			],
			'comment'  => 'Holds the basic whois database from RADB',
		],
		'as_block' => [
			'columns' => 'as_block source type descr remarks org country admin_c tech_c mnt_by mnt_lower notify changed created present last_modified',
			'keys'    => ['PRIMARY KEY (`as_block`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'aut_num' => [
			'columns' => 'aut_num source as_name descr status admin_c tech_c org mnt_by remarks notify changed mnt_lower mnt_routes export import mnt_irt mp_export mp_import member_of default mp_default upd_to mnt_nfy country auth import_via export_via sponsoring_org abuse_c created present last_modified',
			'keys'    => ['PRIMARY KEY (`aut_num`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'inetnum' => [
			'columns' => 'inetnum source netname descr country org admin_c tech_c mnt_by mnt_lower status remarks changed mnt_routes notify mnt_domains mnt_irt abuse_c sponsoring_org geoloc geofeed prefixlen language assignment_size created present last_modified',
			'keys'    => ['PRIMARY KEY (`inetnum`,`source`)', 'KEY `inetnum` (`inetnum`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'mntner' => [
			'columns' => 'mntner source descr admin_c upd_to auth mnt_by changed tech_c mnt_nfy notify remarks abuse_mailbox org referral_by country created present last_modified',
			'keys'    => ['PRIMARY KEY (`mntner`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'organisation' => [
			'columns' => 'organisation source org_name org_type country address remarks e_mail admin_c tech_c mnt_ref mnt_by changed phone notify fax_no descr abuse_mailbox org abuse_c reg_nr created present last_modified',
			'keys'    => ['PRIMARY KEY (`organisation`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'person' => [
			'columns' => 'person source address phone e_mail nic_hdl mnt_by changed remarks fax_no notify org abuse_mailbox created present last_modified',
			'keys'    => ['PRIMARY KEY (`person`,`source`,`nic_hdl`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'role' => [
			'columns'  => 'role source address country phone fax_no e_mail admin_c tech_c nic_hdl mnt_by changed remarks notify org abuse_mailbox trouble mnt_ref contact created present last_modified',
			'keys'     => ['PRIMARY KEY (`role`,`source`,`address`,`nic_hdl`)', 'KEY `source` (`source`)'],
			// address is part of the key, which must fit the engine's key length
			'override' => ['address' => 'varchar(255) NOT NULL DEFAULT \'\''],
			'comment'  => 'Contains information from variout internet registries',
		],
		'domain' => [
			'columns' => 'domain source sub_dom descr nserver org country admin_c tech_c zone_c mnt_by mnt_lower changed remarks notify ds_rdata dom_net refer created present last_modified',
			'keys'    => ['PRIMARY KEY (`domain`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'as_set' => [
			'columns' => 'as_set source descr members tech_c admin_c mnt_by changed notify org mnt_lower remarks mbrs_by_ref upd_to mnt_nfy country created present last_modified',
			'keys'    => ['PRIMARY KEY (`as_set`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'irt' => [
			'columns' => 'irt source address e_mail abuse_mailbox org admin_c tech_c auth mnt_by changed phone irt_nfy notify fax_no remarks signature encryption mnt_ref created present last_modified',
			'keys'    => ['PRIMARY KEY (`irt`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'route_set' => [
			'columns' => 'route_set source descr members mbrs_by_ref tech_c admin_c notify mnt_by changed mnt_lower remarks mp_members org created present last_modified',
			'keys'    => ['PRIMARY KEY (`route_set`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'filter_set' => [
			'columns' => 'filter_set source descr tech_c admin_c mnt_by changed filter remarks notify last_modified mp_filter created org present mnt_lower',
			'keys'    => ['PRIMARY KEY (`filter_set`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'peering_set' => [
			'columns' => 'peering_set source descr tech_c peering admin_c mnt_by changed notify mp_peering remarks mnt_lower org created present last_modified',
			'keys'    => ['PRIMARY KEY (`peering_set`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'inet_rtr' => [
			'columns' => 'inet_rtr source descr local_as ifaddr admin_c tech_c mnt_by changed org notify peer rs_in rs_out remarks alias member_of interface mp_peer last_modified present created',
			'keys'    => ['PRIMARY KEY (`inet_rtr`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'rtr_set' => [
			'columns' => 'rtr_set source descr tech_c admin_c mnt_by changed notify mbrs_by_ref mp_members members org mnt_lower remarks created present last_modified',
			'keys'    => ['PRIMARY KEY (`rtr_set`,`source`)', 'KEY `source` (`source`)'],
			'comment' => 'Contains information from variout internet registries',
		],
		'poetic_form' => [
			'columns' => 'poetic_form source descr admin_c mnt_by remarks created present last_modified',
			'keys'    => ['PRIMARY KEY (`poetic_form`,`source`)'],
			'comment' => 'Contains information from ripe',
		],
		'poem' => [
			'columns' => 'poem source descr text form admin_c author remarks mnt_by notify created present last_modified',
			'keys'    => ['PRIMARY KEY (`poem`,`source`)'],
			'comment' => 'Contains information from ripe',
		],
	];
}

/**
 * Create the Internet Routing Registry tables, in the fast engine of the raw
 * partitions.  Every table is created only when it does not exist yet.
 *
 * @return void
 */
function flowview_create_irr_tables(): void {
	$raw_engine = get_set_default_fast_engine();
	$row_format = $raw_engine == 'Aria' ? 'ROW_FORMAT=Page' : 'ROW_FORMAT=Dynamic';
	$catalog    = flowview_irr_columns();

	foreach (flowview_irr_tables() as $name => $table) {
		// The full utf8mb4 role key exceeds MyISAM's 1000-byte limit.
		$engine = $name === 'role' && $raw_engine === 'MyISAM' ? 'InnoDB' : $raw_engine;
		$lines  = [];

		foreach (explode(' ', $table['columns']) as $column) {
			$lines[] = '`' . $column . '` ' . ($table['override'][$column] ?? $catalog[$column]);
		}

		$lines = array_merge($lines, $table['keys']);

		flowview_db_execute('CREATE TABLE IF NOT EXISTS `plugin_flowview_irr_' . $name . '` (
			' . implode(",\n\t\t\t", $lines) . ')
			ENGINE=' . $engine . '
			' . $row_format . '
			COMMENT=\'' . $table['comment'] . '\'');
	}
}

/**
 * Adds the columns the registry tables are missing, widens those that are
 * smaller than flowview_irr_columns() defines them and adds the keys they are
 * missing, so the tables of an install created before a change hold what the
 * registries publish.  A column is never narrowed, and each table is altered
 * once with all its changes.
 *
 * @return bool False when a table could not be altered
 */
function flowview_irr_schema_upgrade(): bool {
	$catalog = flowview_irr_columns();
	$ok      = true;

	foreach (flowview_irr_tables() as $name => $table) {
		$db_table = 'plugin_flowview_irr_' . $name;
		$existing = flowview_db_get_table_column_types($db_table);

		// a table that does not exist yet is created in full by flowview_create_irr_tables()
		if (!cacti_sizeof($existing)) {
			continue;
		}

		$changes  = [];
		$previous = '';

		foreach (explode(' ', $table['columns']) as $column) {
			$definition = $table['override'][$column] ?? $catalog[$column];

			if (!isset($existing[$column])) {
				$changes[] = "ADD COLUMN `$column` $definition " . ($previous == '' ? 'FIRST' : "AFTER `$previous`");
			} elseif (flowview_irr_column_capacity($definition) > flowview_irr_column_capacity($existing[$column]['type'])) {
				$changes[] = "MODIFY COLUMN `$column` $definition";
			}

			$previous = $column;
		}

		$indexes = [];

		foreach (flowview_db_fetch_assoc("SHOW INDEX FROM `$db_table`") ?: [] as $index) {
			$indexes[$index['Key_name']][(int) $index['Seq_in_index']] = $index['Column_name'];
		}

		foreach ($table['keys'] as $key) {
			if (!preg_match('/KEY `(\w+)` \(([^)]+)\)/', $key, $matches)) {
				continue;
			}

			if (!isset($indexes[$matches[1]])) {
				$changes[] = "ADD $key";

				continue;
			}

			ksort($indexes[$matches[1]]);

			// a key of an older release that holds other columns is made again
			if (array_values($indexes[$matches[1]]) !== array_map(fn ($column) => trim($column, ' `'), explode(',', $matches[2]))) {
				$changes[] = "DROP KEY `{$matches[1]}`";
				$changes[] = "ADD $key";
			}
		}

		if (cacti_sizeof($changes)) {
			cacti_log("NOTE: Upgrading $db_table: " . implode(', ', $changes), false, 'FLOWVIEW');

			if (flowview_db_execute("ALTER TABLE `$db_table` " . implode(', ', $changes)) === false) {
				$ok = false;
			}
		}
	}

	return $ok;
}

/**
 * @param string $type A column type, or a column definition starting with one
 *
 * @return int How much a string column holds, to compare one with another; 0 for any other type
 */
function flowview_irr_column_capacity(string $type): int {
	return flowview_irr_column_limit($type)['size'] ?? 0;
}

/**
 * The size of a registry table column of a string type.
 *
 * @param string $type A column type, as SHOW COLUMNS gives it, or a column definition starting with one
 *
 * @return array{size: int, unit: string, type: string}|null Null for a type that is not a string
 */
function flowview_irr_column_limit(string $type): ?array {
	if (preg_match('/^(?:var)?char\((\d+)\)/i', $type, $matches)) {
		return ['size' => (int) $matches[1], 'unit' => 'characters', 'type' => strtolower($matches[0])];
	}

	$sizes = ['tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295];
	$base  = strtolower((string) strtok($type, ' ('));

	if (isset($sizes[$base])) {
		return ['size' => $sizes[$base], 'unit' => 'bytes', 'type' => $base];
	}

	return null;
}
