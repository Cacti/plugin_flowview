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

namespace Cacti\Flowview;

/**
 * The HTML table of a report's result rows.
 *
 * The columns are those of the first row, in a fixed order.  Interfaces, AS
 * numbers, prefixes, protocols, ToS and flags are aligned left in a
 * statistical report and right in a printed one.
 */
final class ReportTable {
	/**
	 * @param bool $statistical     Whether the report is statistical.
	 * @param bool $mergedAddresses Whether the source address column holds
	 *                              the source and the destination addresses.
	 */
	public function __construct(
		private readonly bool $statistical,
		private readonly bool $mergedAddresses,
	) {
	}

	/**
	 * @param array<int, array<string, mixed>> $results
	 *
	 * @return string
	 */
	public function render(array $results): string {
		$table = '<table id="sorttable" class="cactiTable"><thead>';
		$first = true;

		foreach ($results as $row) {
			if ($first) {
				$table .= $this->header($row);
				$first = false;
			}

			$table .= $this->row($row);
		}

		return $table . '</tbody></table>';
	}

	/**
	 * Each column: its CSS class and its heading.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private function columns(): array {
		$aligned = $this->statistical ? 'left' : 'right';

		return [
			'start_time'  => ['left', __('Start Time', 'flowview')],
			'end_time'    => ['left', __('End Time', 'flowview')],
			'src_domain'  => ['left', __('Source DNS', 'flowview')],
			'src_rdomain' => ['left', __('Source Root DNS', 'flowview')],
			'dst_domain'  => ['left', __('Dest DNS', 'flowview')],
			'dst_rdomain' => ['left', __('Dest Root DNS', 'flowview')],
			'domain'      => ['left', __('DNS', 'flowview')],
			'rdomain'     => ['left', __('Root DNS', 'flowview')],
			'src_addr'    => ['left', $this->mergedAddresses ? __('Source/Destination IP', 'flowview') : __('Source IP', 'flowview')],
			'dst_addr'    => ['left', __('Dest IP', 'flowview')],
			'src_port'    => ['left nowrap', __('Source Port', 'flowview')],
			'dst_port'    => ['left nowrap', __('Dest Port', 'flowview')],
			'src_if'      => [$aligned, __('Source IF', 'flowview')],
			'dst_if'      => [$aligned, __('Dest IF', 'flowview')],
			'src_as'      => [$aligned, __('Source AS', 'flowview')],
			'dst_as'      => [$aligned, __('Dest AS', 'flowview')],
			'src_prefix'  => [$aligned, __('Source Prefix', 'flowview')],
			'dst_prefix'  => [$aligned, __('Dest Prefix', 'flowview')],
			'protocol'    => [$aligned, __('Protocol', 'flowview')],
			'tos'         => [$aligned, __('Type of Service', 'flowview')],
			'flags'       => [$aligned, __('Flags', 'flowview')],
			'flows'       => ['right', __('Flows', 'flowview')],
			'bytes'       => ['right', __('Bytes', 'flowview')],
			'packets'     => ['right', __('Packets', 'flowview')],
		];
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return string
	 */
	private function header(array $row): string {
		$html = '<tr class="tableHeader">';

		foreach ($this->columns() as $column => [$class, $title]) {
			if (isset($row[$column])) {
				$html .= '<th class="' . $class . '">' . $title . '</th>';
			}
		}

		$html .= '<th class="right">' . __('Bytes/Packet', 'flowview') . '</th>';

		return $html . '</tr></thead><tbody>';
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return string
	 */
	private function row(array $row): string {
		$html = '<tr class="selectable tableRow">';

		foreach ($this->columns() as $column => [$class]) {
			if (isset($row[$column])) {
				$html .= $this->cell($column, $class, $row);
			}
		}

		if ($row['packets'] > 0) {
			$html .= '<td class="right">' . number_format_i18n($row['bytes'] / $row['packets'], 0) . '</td>';
		} else {
			$html .= '<td class="right">0</td>';
		}

		return $html . '</tr>';
	}

	/**
	 * One column of a row.  Times are cut to the second, names that are not
	 * resolved say so, ports are named for their protocol, or TCP when the
	 * report has none, and counts are formatted.
	 *
	 * @param string               $column
	 * @param string               $class
	 * @param array<string, mixed> $row
	 *
	 * @return string
	 */
	private function cell(string $column, string $class, array $row): string {
		$value = $row[$column];

		// the source and destination names and root domains, and the name and root domain
		if (str_contains($column, 'domain')) {
			return '<td class="left">' . display_domain($value) . '</td>';
		}

		return match ($column) {
			'start_time', 'end_time'    => '<td class="left nowrap">' . substr($value, 0, 19) . '</td>',
			'src_port', 'dst_port'      => '<td class="left nowrap">' . get_port_name($value, $row['protocol'] ?? 6) . '</td>',
			'protocol'                  => '<td class="left">' . plugin_flowview_get_protocol($value, false) . '</td>',
			'tos'                       => parse_type_of_service($value),
			'flows', 'bytes', 'packets' => '<td class="right">' . number_format_i18n($value, 0) . '</td>',
			default                     => '<td class="' . $class . '">' . html_escape($value) . '</td>',
		};
	}
}
