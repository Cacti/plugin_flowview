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
 * The HTML of the summary report: the share of the bytes seen in each
 * packet size range, in two tables of fourteen and thirteen ranges.
 */
final class PacketSizeTable {
	/**
	 * @param array<int, array{name: string, min: int, max: int, title: string}> $buckets
	 */
	public function __construct(
		private readonly array $buckets,
	) {
	}

	/**
	 * @param array<string, mixed>|null $row The bytes seen in each range, by its name.
	 *
	 * @return string
	 */
	public function render(?array $row): string {
		$total = 0;

		foreach ($this->buckets as $c) {
			$total += $row[$c['name']];
		}

		$table = '<table class="cactiTable"><tbody>';
		$table .= '<tr class="tableHeader right">';
		$table .= $this->titles(0, 14);
		$table .= '</tr>';
		$table .= '<tr>';
		$table .= $this->shares($row, $total, 0, 14);
		$table .= '</tr></tbody></table>';

		$table .= '<table class="cactiTable"><tbody>';
		$table .= '</br>';
		$table .= '<tr class="tableHeader right">';
		$table .= $this->titles(14, 27);
		$table .= '<th></th>';
		$table .= '</tr>';

		$table .= '<tr>';
		$table .= $this->shares($row, $total, 14, 27);
		$table .= '<td style="width:7.14%"></td>';
		$table .= '</tr></tbody></table>';

		return $table;
	}

	/**
	 * @param int $from
	 * @param int $to
	 *
	 * @return string
	 */
	private function titles(int $from, int $to): string {
		$html = '';

		for ($i = $from; $i < $to; $i++) {
			$html .= '<th class="right">' . $this->buckets[$i]['title'] . '</th>';
		}

		return $html;
	}

	/**
	 * @param array<string, mixed>|null $row
	 * @param int|float                 $total
	 * @param int                       $from
	 * @param int                       $to
	 *
	 * @return string
	 */
	private function shares(?array $row, int|float $total, int $from, int $to): string {
		$html = '';

		for ($i = $from; $i < $to; $i++) {
			$name = $this->buckets[$i]['name'];

			if ($total > 0) {
				$html .= '<td class="right" style="width:7.14%">' . number_format_i18n(($row[$name] / $total) * 100, 2) . ' %</td>';
			} else {
				$html .= '<td class="right" style="width:7.14%">' . __('N/A', 'flowview') . '</td>';
			}
		}

		return $html;
	}
}
