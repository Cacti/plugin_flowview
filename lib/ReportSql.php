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
 * The SQL of one report.
 *
 * A report is a map query, run on each raw partition, and a reduce query
 * run on the union of what the maps return.  Most reports have one map
 * query, in $inner and $innerGroupby.  A report that counts a value from two
 * columns as one, such as an address as the source or the destination, has
 * two, in $inner1/$innerGroupby1 and $inner2/$innerGroupby2, and leaves
 * $inner empty.
 */
final readonly class ReportSql {
	/**
	 * @param string $outer         The reduce query's SELECT.
	 * @param string $inner         The map query's SELECT, for a report with one.
	 * @param string $groupby       The reduce query's GROUP BY.
	 * @param string $innerGroupby  The map query's GROUP BY, for a report with one.
	 * @param string $inner1        The first map query's SELECT, for a report with two.
	 * @param string $inner2        The second map query's SELECT.
	 * @param string $innerGroupby1 The first map query's GROUP BY.
	 * @param string $innerGroupby2 The second map query's GROUP BY.
	 * @param string $order         The ORDER BY, which depends on the sort field.
	 * @param bool   $printed       Whether this is a printed report.
	 */
	public function __construct(
		public string $outer,
		public string $inner = '',
		public string $groupby = '',
		public string $innerGroupby = '',
		public string $inner1 = '',
		public string $inner2 = '',
		public string $innerGroupby1 = '',
		public string $innerGroupby2 = '',
		public string $order = '',
		public bool $printed = false,
	) {
	}

	/**
	 * Whether the report has two map queries.
	 *
	 * @return bool
	 */
	public function hasTwoMaps(): bool {
		return $this->inner1 != '';
	}

	/**
	 * This report as it is run: printed or not, sorted, and reading the
	 * post-NAT columns when $use_nat is set (issue#110).
	 *
	 * Only the map queries change for NAT.  Each swapped column is aliased
	 * back to its own name, so the reduce query, its GROUP BY and ORDER BY,
	 * and the report table keep working on the usual names.
	 *
	 * @param string $order
	 * @param bool   $printed
	 * @param bool   $use_nat
	 *
	 * @return self
	 */
	public function forQuery(string $order, bool $printed, bool $use_nat): self {
		return new self(
			outer: $this->outer,
			inner: flowview_apply_nat_toggle($this->inner, $use_nat, true),
			groupby: $this->groupby,
			innerGroupby: flowview_apply_nat_toggle($this->innerGroupby, $use_nat, false),
			inner1: flowview_apply_nat_toggle($this->inner1, $use_nat, true),
			inner2: flowview_apply_nat_toggle($this->inner2, $use_nat, true),
			innerGroupby1: flowview_apply_nat_toggle($this->innerGroupby1, $use_nat, false),
			innerGroupby2: flowview_apply_nat_toggle($this->innerGroupby2, $use_nat, false),
			order: $order,
			printed: $printed,
		);
	}
}
