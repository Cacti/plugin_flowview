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

function flowview_render_item_details(array $cols): bool {
	$tab   = get_nfilter_request_var('tab');
	// the key of the row, as JSON; each of its names is checked against the columns of the table and its values are bound
	$ids   = json_decode(base64_decode(str_replace('line_', '', get_nfilter_request_var('id'))), true);
	$table = "plugin_flowview_irr_$tab";

	$sql_where  = '';
	$sql_params = [];

	if (cacti_sizeof($ids) && flowview_db_table_exists($table)) {
		// the keys are column names, which can not be bound, so only columns of the table are accepted
		$columns = flowview_db_get_table_column_types($table);

		foreach($ids as $col => $value) {
			if (!isset($columns[$col])) {
				return false;
			}

			$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . "$col = ?";
			$sql_params[] = $value;
		}
	} else {
		return false;
	}

	$details = flowview_db_fetch_row_prepared("SELECT *
		FROM $table
		$sql_where
		LIMIT 1", $sql_params);

	ob_start();

	$mnt_by_present = false;

	print "<div style='height:350px;overflow-y:scroll'>";

	html_start_box(__('Internet Route Registry Details', 'flowview'), '100%', false, 3, 'center', '');

	$response = flowview_print_details($cols, $details);

	html_end_box();

	if ($response['mnt_by_present'] == true) {
		$maintainers = preg_split('/[\s]+/', trim($response['mnt_by'])) ?: [];

		foreach($maintainers as $m) {
			$sql_params   = [];
			$sql_params[] = $m;
			$sql_params[] = $response['mnt_by_source'];

			$details = flowview_db_fetch_row_prepared("SELECT *
				FROM plugin_flowview_irr_mntner
				WHERE mntner = ?
				AND source = ?
				LIMIT 1", $sql_params);

			if (cacti_sizeof($details)) {
				html_start_box(__('Authorized Agent Details', 'flowview'), '100%', false, 3, 'center', '');

				flowview_print_details($cols, $details);

				html_end_box();
			}
		}
	}

	print "</div>";

	ob_get_flush();
	return true;
}

/**
 * @param mixed $cols
 * @param mixed $details
 *
 * @return array
 */
function flowview_print_details(&$cols, &$details): array {
	$mnt_by_present = false;
	$mnt_by         = '';
	$mnt_by_source  = '';

	if (cacti_sizeof($details)) {
		foreach($details as $column => $value) {
			if ($column == 'mnt_by' && $value != '') {
				$mnt_by_present = true;
				$mnt_by = $value;
			}

			if ($column == 'source') {
				$mnt_by_source = $value;
			}

			/* get rid of some nagging hyphens */
			$value = str_replace("------------------------------------------\n", '', $value);

			if ($value != '' && $value != '0000-00-00 00:00:00' && $column != 'present') {
				print '<tr>';

				if ($column == 'as_set') {
					$value = strtoupper($value);
				}

				if (isset($cols[$column])) {
					print '<td style="width:18%;font-weight:bold;vertical-align:text-top">' . html_escape($cols[$column]['display']) . ':</td>';
				} else {
					print '<td style="width:18%;font-weight:bold;vertical-align:text-top">' . html_escape(ucfirst(str_replace('_', ' ', $column))) . ':</td>';
				}

				if ($column == 'remarks' ||
					$column == 'import' ||
					$column == 'export' ||
					$column == 'mp_import' ||
					$column == 'mp_export') {
					print '<td style="width:82%">' . str_replace("\n", '<br>', html_escape($value)) . '</td>';
				} else {
					print '<td style="width:82%;white-space:pre-wrap">' . str_replace("\n", ', ', html_escape($value)) . '</td>';
				}

				print '</tr>';
			}
		}
	} else {
		print '<tr><td><em>' . __('No Details Found', 'flowview') . '</em></td></tr>';
	}

	return ['mnt_by_present' => $mnt_by_present, 'mnt_by' => $mnt_by, 'mnt_by_source' => $mnt_by_source];
}
