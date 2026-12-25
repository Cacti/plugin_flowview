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

/**
 * The details of a registry record for the details flyout of the Databases
 * tabs.  The record is found by the key the page sends, as JSON, whose names
 * must be columns of the table and whose values are bound.
 *
 * @param array $cols The labels of the columns, as get_all_columns() gives them
 *
 * @return array|false The title, subtitle and sections of the record (none when
 *                     it is gone), or false when it can not be looked up
 */
function flowview_item_details(array $cols): array|false {
	$tab = get_nfilter_request_var('tab');
	// the key of the row, as JSON; each of its names is checked against the columns of the table and its values are bound
	$ids   = json_decode(base64_decode(str_replace('line_', '', get_nfilter_request_var('id')), true), true);
	$table = "plugin_flowview_irr_$tab";

	$sql_where  = '';
	$sql_params = [];

	if (!cacti_sizeof($ids) || !flowview_db_table_exists($table)) {
		return false;
	}

	$columns = flowview_db_get_table_column_types($table);

	foreach ($ids as $col => $value) {
		if (!isset($columns[$col])) {
			return false;
		}

		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . "$col = ?";
		$sql_params[] = $value;
	}

	$details = flowview_db_fetch_row_prepared("SELECT *
		FROM $table
		$sql_where
		LIMIT 1", $sql_params);

	if (!cacti_sizeof($details)) {
		return ['title' => '', 'subtitle' => '', 'sections' => [], 'record' => []];
	}

	// a generated column, such as the sort key of a route, says nothing the record does not
	$hidden = array_keys(array_filter($columns, fn ($column) => stripos((string) ($column['extra'] ?? ''), 'GENERATED') !== false));

	// the record as the registry gave it, for the flyout to copy as JSON
	$record = [];

	foreach ($details as $column => $value) {
		if ($column != 'present' && !in_array($column, $hidden, true)) {
			$record[$column] = $value === '0000-00-00 00:00:00' ? null : $value;
		}
	}

	$title = (string) ($details[$tab] ?? reset($details));

	if (in_array($tab, ['as_set', 'route_set', 'filter_set', 'peering_set', 'rtr_set'], true)) {
		$title = strtoupper($title);
	}

	$subtitle = array_filter([
		$details['origin'] ?? '',
		$details['source'] ?? '',
		($details['last_modified'] ?? '') == '0000-00-00 00:00:00' ? '' : ($details['last_modified'] ?? ''),
	], 'strlen');

	$shown    = flowview_details_fields($cols, $details, $hidden);
	$sections = [['title' => __('General', 'flowview'), 'fields' => $shown['fields']]];

	foreach ($shown['text'] as [$label, $text]) {
		$sections[] = ['title' => $label, 'text' => $text];
	}

	// the maintainers of the record, as their registry describes them
	$maintainers = array_slice(preg_split('/\s+/', trim((string) ($details['mnt_by'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 10);

	foreach ($maintainers as $maintainer) {
		$mntner = flowview_db_fetch_row_prepared('SELECT *
			FROM plugin_flowview_irr_mntner
			WHERE mntner = ?
			AND source = ?
			LIMIT 1', [$maintainer, $details['source'] ?? '']);

		if (cacti_sizeof($mntner)) {
			$fields = flowview_details_fields($cols, $mntner, ['mntner', 'source']);

			$sections[] = ['title' => __('Maintainer %s', $maintainer, 'flowview'), 'fields' => array_merge($fields['fields'], $fields['text'])];
		}
	}

	return ['title' => $title, 'subtitle' => implode(' · ', $subtitle), 'sections' => $sections, 'record' => $record];
}

/**
 * The fields of a registry record with a value, labelled: the short ones, and
 * the free text and routing policy, which are shown as blocks of text.
 *
 * @param array $cols    The labels of the columns, as get_all_columns() gives them
 * @param array $details The record
 * @param array $hidden  The columns left out
 *
 * @return array{fields: list<array{0: string, 1: string}>, text: list<array{0: string, 1: string}>}
 */
function flowview_details_fields(array $cols, array $details, array $hidden = []): array {
	$blocks = ['remarks', 'members', 'mp_members', 'import', 'export', 'mp_import', 'mp_export', 'default', 'mp_default', 'filter', 'mp_filter', 'peering', 'mp_peering', 'text', 'address', 'trouble'];
	$fields = [];
	$text   = [];

	foreach ($details as $column => $value) {
		// get rid of some nagging hyphens
		$value = str_replace("------------------------------------------\n", '', (string) $value);

		if ($value == '' || $value == '0000-00-00 00:00:00' || $column == 'present' || in_array($column, $hidden, true)) {
			continue;
		}

		// the labels are escaped for HTML, and the flyout shows them as text
		$label = isset($cols[$column]) ? html_entity_decode((string) $cols[$column]['display'], ENT_QUOTES, 'UTF-8') : ucfirst(str_replace('_', ' ', (string) $column));

		if (in_array($column, $blocks, true) || strlen($value) > 160) {
			$text[] = [$label, $value];
		} else {
			$fields[] = [$label, $value];
		}
	}

	return ['fields' => $fields, 'text' => $text];
}
