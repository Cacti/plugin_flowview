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
 * FlowView Dashboard: a draggable grid of cards showing the state of the
 * collectors, the exporters and their templates, the data rates and the
 * storage the flows take.  It uses the shared card API (js/cards.js,
 * css/cards.css and css/card-widgets.css, which Cacti ships from 1.2.32 and
 * this plugin bundles for older releases).  Card order, expanded state and
 * the auto-refresh interval persist per user.
 *
 * The FlowView tables may live in a database of their own, which may be
 * remote, and may be older than this release, so every card checks that what
 * it reads exists and says so when it does not.
 */

/* An exporter that has sent nothing for this long is stale, and so is a listener without data */
if (!defined('FLOWVIEW_DASHBOARD_STALE')) {
	define('FLOWVIEW_DASHBOARD_STALE', 900);
}

// the days a registry may go without its data confirmed current before it is stale
if (!defined('FLOWVIEW_DASHBOARD_IRR_STALE_DAYS')) {
	define('FLOWVIEW_DASHBOARD_IRR_STALE_DAYS', 7);
}

/* the most what the poller kept for the Dashboard may be behind before it is worked out on the page instead */
if (!defined('FLOWVIEW_DASHBOARD_CACHE_AGE')) {
	define('FLOWVIEW_DASHBOARD_CACHE_AGE', 900);
}

/* the largest layout a user can save */
if (!defined('FLOWVIEW_DASHBOARD_LAYOUT_MAX')) {
	define('FLOWVIEW_DASHBOARD_LAYOUT_MAX', 4096);
}

/* how far back the Events card looks in the Cacti log, and the most of its end it reads */
if (!defined('FLOWVIEW_DASHBOARD_LOG_WINDOW')) {
	define('FLOWVIEW_DASHBOARD_LOG_WINDOW', 86400);
}

if (!defined('FLOWVIEW_DASHBOARD_LOG_BYTES')) {
	define('FLOWVIEW_DASHBOARD_LOG_BYTES', 4194304);
}

/**
 * Forget what this request read for the Dashboard.
 *
 * @return void
 */
function flowview_dashboard_reset(): void {
	unset($GLOBALS['flowview_dashboard_cache'], $GLOBALS['flowview_dashboard_timing'], $GLOBALS['flowview_dashboard_refresh']);
}

/**
 * What is slow to work out, kept by the poller (flowview_dashboard_cache_refresh())
 * and read from there while it is recent.  When it is not, or a card is
 * refreshed by hand, it is worked out now and kept for the next page.
 *
 * @param string        $name    What it is kept under, a Server-Timing token
 * @param callable      $compute Works it out, null when it can not be
 * @param callable|null $usable  Whether what is kept still answers, given it
 *
 * @return mixed What was worked out, or null when it can not be
 */
function flowview_dashboard_cached(string $name, callable $compute, ?callable $usable = null): mixed {
	$now = time();

	if (empty($GLOBALS['flowview_dashboard_refresh'])) {
		$start = microtime(true);
		$kept  = flowview_dashboard_cache_get($name, FLOWVIEW_DASHBOARD_CACHE_AGE, $now);

		flowview_dashboard_time($name . '_cached', $start);

		if ($kept !== null && ($usable === null || $usable($kept['data']))) {
			return $kept['data'];
		}
	}

	$start = microtime(true);
	$data  = $compute();

	flowview_dashboard_time($name . '_live', $start);

	if ($data !== null) {
		flowview_dashboard_cache_set($name, $data, $now);
	}

	return $data;
}

/**
 * Work out again what the Dashboard keeps, for the poller: the sizes of the
 * FlowView tables, the FlowView events of the Cacti log and how far each
 * Filter is materialized.
 *
 * @return void
 */
function flowview_dashboard_cache_refresh(): void {
	flowview_dashboard_reset();

	$GLOBALS['flowview_dashboard_refresh'] = true;

	flowview_dashboard_tables();
	flowview_dashboard_log_cached();
	flowview_dashboard_card_filters(false);

	flowview_dashboard_reset();
}

/**
 * The sizes of the FlowView tables, from information_schema, which opens
 * every table to tell them, so takes seconds with a partition an hour.
 *
 * @return array<mixed>|null The tables by name, or null when they can not be read
 */
function flowview_dashboard_table_sizes(): ?array {
	$rows = flowview_db_fetch_assoc_prepared('SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS `rows`,
		DATA_LENGTH AS data_length, INDEX_LENGTH AS index_length, DATA_FREE AS data_free
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND (TABLE_NAME LIKE ? OR TABLE_NAME LIKE ?)',
		['plugin\_flowview\_%', 'parallel\_database\_query%'], false);

	return is_array($rows) ? array_column($rows, null, 'name') : null;
}

/**
 * The FlowView tables with their sizes, read once per request.  The tables
 * are read live, which is quick, so one created or dropped since the sizes
 * were kept is shown as it is; the sizes are kept, see flowview_dashboard_cached().
 *
 * @return array<mixed>|null The tables by name, or null when they can not be read
 */
function flowview_dashboard_tables(): ?array {
	if (!array_key_exists('tables', $GLOBALS['flowview_dashboard_cache'] ?? [])) {
		$names  = flowview_dashboard_table_names();
		$sizes  = $names === null ? null : flowview_dashboard_cached('tables', 'flowview_dashboard_table_sizes');
		$tables = null;

		if (is_array($sizes)) {
			$tables = [];

			foreach (array_keys($names) as $name) {
				// a table created since the sizes were kept has none yet
				$tables[$name] = $sizes[$name] ?? ['name' => $name, 'engine' => '', 'rows' => 0, 'data_length' => 0, 'index_length' => 0, 'data_free' => 0];
			}
		}

		$GLOBALS['flowview_dashboard_cache']['tables'] = $tables;
	}

	return $GLOBALS['flowview_dashboard_cache']['tables'];
}

/**
 * The names of the FlowView tables, read once per request.  Only the names
 * are read, which information_schema answers without opening the tables.
 *
 * @return array<string, true>|null The names, or null when they can not be read
 */
function flowview_dashboard_table_names(): ?array {
	if (!array_key_exists('names', $GLOBALS['flowview_dashboard_cache'] ?? [])) {
		$start = microtime(true);
		$rows  = flowview_db_fetch_assoc_prepared('SELECT TABLE_NAME AS name
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND (TABLE_NAME LIKE ? OR TABLE_NAME LIKE ?)',
			['plugin\_flowview\_%', 'parallel\_database\_query%'], false);

		$GLOBALS['flowview_dashboard_cache']['names'] = is_array($rows) ? array_fill_keys(array_column($rows, 'name'), true) : null;

		flowview_dashboard_time('names', $start);
	}

	return $GLOBALS['flowview_dashboard_cache']['names'];
}

/**
 * Whether a FlowView table exists.
 *
 * @param string $table
 *
 * @return bool
 */
function flowview_dashboard_has_table(string $table): bool {
	return isset(flowview_dashboard_table_names()[$table]);
}

/**
 * Whether the cards are rendered for another page, an Intropage panel, which
 * the Intropage poller renders without the user's session, so they show only
 * what any FlowView user may see.
 *
 * @return bool
 */
function flowview_dashboard_is_embedded(): bool {
	return !empty($GLOBALS['flowview_dashboard_embed']);
}

/**
 * Whether the user may manage FlowView, and so gets links to its pages.
 *
 * @return bool
 */
function flowview_dashboard_is_admin(): bool {
	return !flowview_dashboard_is_embedded() && function_exists('api_user_realm_auth') && api_user_realm_auth('flowview_devices.php');
}

/**
 * The Listeners, read once per request.
 *
 * @return array<mixed>|null null when the table does not exist
 */
function flowview_dashboard_listeners(): ?array {
	if (!array_key_exists('listeners', $GLOBALS['flowview_dashboard_cache'] ?? [])) {
		$listeners = null;

		if (flowview_dashboard_has_table('plugin_flowview_devices')) {
			$listeners = flowview_db_fetch_assoc('SELECT id, name, enabled, protocol, port
				FROM plugin_flowview_devices
				ORDER BY name');

			$listeners = is_array($listeners) ? $listeners : null;
		}

		$GLOBALS['flowview_dashboard_cache']['listeners'] = $listeners;
	}

	return $GLOBALS['flowview_dashboard_cache']['listeners'];
}

/**
 * The Streams (exporters) of every Listener with their counters, read once
 * per request.  The counters are null until the upgrade has added them.
 *
 * @return array<mixed>|null null when the table does not exist
 */
function flowview_dashboard_streams(): ?array {
	if (!array_key_exists('streams', $GLOBALS['flowview_dashboard_cache'] ?? [])) {
		$streams = null;

		if (flowview_dashboard_has_table('plugin_flowview_device_streams')) {
			$stats = (bool) flowview_db_column_exists('plugin_flowview_device_streams', 'rps', false);

			$streams = flowview_db_fetch_assoc('SELECT device_id, ex_addr, name, version, UNIX_TIMESTAMP(last_updated) AS last_updated' .
				($stats ? ', packets, octets, records, decode_errors, unknown_templates, UNIX_TIMESTAMP(last_packet) AS last_packet, pps, rps' : '') . '
				FROM plugin_flowview_device_streams
				ORDER BY device_id, ex_addr');

			if (is_array($streams)) {
				foreach ($streams as &$stream) {
					$stream += array_fill_keys(['packets', 'octets', 'records', 'decode_errors', 'unknown_templates', 'last_packet', 'pps', 'rps'], null);
					$stream['has_stats'] = $stats;
				}

				unset($stream);
			} else {
				$streams = null;
			}
		}

		$GLOBALS['flowview_dashboard_cache']['streams'] = $streams;
	}

	return $GLOBALS['flowview_dashboard_cache']['streams'];
}

/**
 * The FlowView processes that are running, by task name.
 *
 * @return array<int, string>
 */
function flowview_dashboard_collectors(): array {
	$rows = db_fetch_assoc_prepared('SELECT taskname
		FROM processes
		WHERE tasktype = ?',
		['flowview'], false);

	return is_array($rows) ? array_map('strval', array_column($rows, 'taskname')) : [];
}

/**
 * When an exporter last sent something.
 *
 * @param array<mixed> $stream
 *
 * @return int
 */
function flowview_dashboard_last_seen(array $stream): int {
	return max((int) ($stream['last_packet'] ?? 0), (int) ($stream['last_updated'] ?? 0));
}

/**
 * Whether an exporter sent something recently.
 *
 * @param array<mixed> $stream
 * @param int   $now
 *
 * @return bool
 */
function flowview_dashboard_is_fresh(array $stream, int $now): bool {
	$last = flowview_dashboard_last_seen($stream);

	return $last > 0 && $now - $last <= FLOWVIEW_DASHBOARD_STALE;
}

/**
 * The rates of an exporter now: none once it went stale.
 *
 * @param array<mixed> $stream
 * @param int   $now
 *
 * @return array{pps: float, rps: float, bps: float}
 */
function flowview_dashboard_stream_rates(array $stream, int $now): array {
	if (!flowview_dashboard_is_fresh($stream, $now)) {
		return ['pps' => 0.0, 'rps' => 0.0, 'bps' => 0.0];
	}

	$pps     = (float) ($stream['pps'] ?? 0);
	$packets = (float) ($stream['packets'] ?? 0);

	// the bytes per second follow from the average packet size
	$bps = $packets > 0 ? $pps * (float) $stream['octets'] / $packets : 0.0;

	return ['pps' => $pps, 'rps' => (float) ($stream['rps'] ?? 0), 'bps' => $bps];
}

/**
 * Warn when the decode errors are more than 1% of the records decoded.
 *
 * @param int $errors
 * @param int $records
 *
 * @return string up or warn
 */
function flowview_dashboard_error_severity(int $errors, int $records): string {
	return $errors > 0 && $errors * 100 > $records ? 'warn' : 'up';
}

/**
 * The severity of a Listener: none while disabled, down when it has had no
 * data for 15 minutes, warn when its collector is not running or too many
 * records fail to decode, and up otherwise.
 *
 * @param array<mixed> $row From flowview_dashboard_listener_rows()
 * @param int   $now
 *
 * @return string
 */
function flowview_dashboard_listener_severity(array $row, int $now): string {
	if (!$row['enabled']) {
		return 'none';
	}

	if ($row['last_data'] <= 0 || $now - $row['last_data'] > FLOWVIEW_DASHBOARD_STALE) {
		return 'down';
	}

	if (!$row['running'] || flowview_dashboard_error_severity($row['errors'], $row['records']) === 'warn') {
		return 'warn';
	}

	return 'up';
}

/**
 * The worst of several severities.
 *
 * @param array<mixed> $severities
 *
 * @return string down, warn, up or none
 */
function flowview_dashboard_worst(array $severities): string {
	foreach (['down', 'warn', 'up'] as $severity) {
		if (in_array($severity, $severities, true)) {
			return $severity;
		}
	}

	return 'none';
}

/**
 * Each Listener with its exporters, collector process and counters.
 *
 * @param array<mixed> $listeners From flowview_dashboard_listeners()
 * @param array<mixed> $streams   From flowview_dashboard_streams()
 * @param array<mixed> $tasks     From flowview_dashboard_collectors()
 * @param int   $now
 *
 * @return array<mixed>
 */
function flowview_dashboard_listener_rows(array $listeners, array $streams, array $tasks, int $now): array {
	$rows = [];

	foreach ($listeners as $listener) {
		$row = [
			'id'        => (int) $listener['id'],
			'name'      => (string) $listener['name'],
			'enabled'   => $listener['enabled'] == 'on',
			'protocol'  => strtoupper((string) $listener['protocol']),
			'port'      => (int) $listener['port'],
			'running'   => in_array('child_' . $listener['id'], $tasks, true),
			'exporters' => 0,
			'last_data' => 0,
			'pps'       => 0.0,
			'rps'       => 0.0,
			'records'   => 0,
			'errors'    => 0,
			'unknown'   => 0,
			'has_stats' => false,
		];

		foreach ($streams as $stream) {
			if ((int) $stream['device_id'] !== $row['id']) {
				continue;
			}

			$rates = flowview_dashboard_stream_rates($stream, $now);

			$row['exporters']++;
			$row['last_data']  = max($row['last_data'], flowview_dashboard_last_seen($stream));
			$row['pps']       += $rates['pps'];
			$row['rps']       += $rates['rps'];
			$row['records']   += (int) $stream['records'];
			$row['errors']    += (int) $stream['decode_errors'];
			$row['unknown']   += (int) $stream['unknown_templates'];
			$row['has_stats']  = $stream['has_stats'];
		}

		$row['severity'] = flowview_dashboard_listener_severity($row, $now);

		$rows[] = $row;
	}

	return $rows;
}

/* ---- formatting and widgets ---- */

/**
 * A number, localized when Cacti can.
 *
 * @param float|int $value
 * @param int       $decimals
 *
 * @return string
 */
function flowview_dashboard_num($value, int $decimals = 0): string {
	return function_exists('number_format_i18n') ? (string) number_format_i18n($value, $decimals) : number_format((float) $value, $decimals);
}

/**
 * A rate, with decimals only while it is small.
 *
 * @param float $value
 *
 * @return string
 */
function flowview_dashboard_rate(float $value): string {
	return flowview_dashboard_num($value, $value < 10 ? 2 : 0);
}

/**
 * A size in bytes, in the largest unit it fills.
 *
 * @param float $bytes
 *
 * @return string
 */
function flowview_dashboard_bytes(float $bytes): string {
	$units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
	$unit  = 0;

	while ($bytes >= 1024 && $unit < cacti_sizeof($units) - 1) {
		$bytes /= 1024;
		$unit++;
	}

	return flowview_dashboard_num($bytes, $unit == 0 ? 0 : 1) . ' ' . $units[$unit];
}

/**
 * How long ago something happened.
 *
 * @param int $time
 * @param int $now
 *
 * @return string
 */
function flowview_dashboard_age(int $time, int $now): string {
	if ($time <= 0) {
		return __('Never', 'flowview');
	}

	$age = max(0, $now - $time);

	if ($age < 60) {
		return __('%d sec ago', $age, 'flowview');
	} elseif ($age < 3600) {
		return __('%d min ago', intdiv($age, 60), 'flowview');
	} elseif ($age < 86400) {
		return __('%d hours ago', intdiv($age, 3600), 'flowview');
	}

	return __('%d days ago', intdiv($age, 86400), 'flowview');
}

/**
 * A severity the card widgets know.
 *
 * @param string $severity
 *
 * @return string
 */
function flowview_dashboard_severity(string $severity): string {
	return in_array($severity, ['up', 'warn', 'down'], true) ? $severity : 'none';
}

/**
 * A status pill.
 *
 * @param string $text
 * @param string $severity
 *
 * @return string
 */
function flowview_dashboard_pill(string $text, string $severity): string {
	return '<span class="ccPill ccPill--' . flowview_dashboard_severity($severity) . '">' . html_escape($text) . '</span>';
}

/**
 * A grid of stat tiles, each of value, label and an optional severity,
 * title and href.  A tile with an href opens the list behind its number.
 *
 * @param array<mixed> $tiles
 *
 * @return string
 */
function flowview_dashboard_tiles(array $tiles): string {
	$html = '<div class="ccTiles">';

	foreach ($tiles as $tile) {
		$class = 'ccTile ccTile--' . flowview_dashboard_severity($tile['severity'] ?? 'none');
		$title = isset($tile['title']) ? ' title="' . html_escape((string) $tile['title']) . '"' : '';
		$body  = '<span class="ccTileValue">' . html_escape((string) $tile['value']) . '</span>'
			. '<span class="ccTileLabel">' . html_escape((string) $tile['label']) . '</span>';

		if (!empty($tile['href'])) {
			$html .= '<a class="' . $class . ' flowviewDashTileLink" href="' . html_escape((string) $tile['href']) . '"' . $title . '>' . $body . '</a>';
		} else {
			$html .= '<div class="' . $class . '"' . $title . '>' . $body . '</div>';
		}
	}

	return $html . '</div>';
}

/**
 * The address of a FlowView management page with every filter of its list
 * set, so that a filter the user left set cannot hide the rows a tile counts,
 * or null for those who may not manage FlowView.
 *
 * @param string               $page The page, such as flowview_filters.php
 * @param array<string, mixed> $vars The filters to set besides the defaults
 *
 * @return string|null
 */
function flowview_dashboard_tile_href(string $page, array $vars = []): ?string {
	global $config;

	if (!flowview_dashboard_is_admin()) {
		return null;
	}

	return $config['url_path'] . 'plugins/flowview/' . $page . '?' . http_build_query($vars + ['filter' => '', 'rows' => -1, 'page' => 1], '', '&');
}

/**
 * A horizontal usage bar with a caption.
 *
 * @param float  $percent
 * @param string $label
 * @param string $severity
 *
 * @return string
 */
function flowview_dashboard_bar(float $percent, string $label, string $severity): string {
	$percent = max(0.0, min(100.0, $percent));

	return '<div class="ccBar"><span class="ccBarFill ccBarFill--' . flowview_dashboard_severity($severity) . '" style="width:' . number_format($percent, 2, '.', '') . '%"></span></div>'
		. '<span class="ccBarLabel">' . html_escape($label) . '</span>';
}

/**
 * A column chart of values, oldest first.
 *
 * @param array<mixed>  $values
 * @param string $label  The accessible name of the chart
 *
 * @return string
 */
function flowview_dashboard_cols(array $values, string $label): string {
	$count = cacti_sizeof($values);
	$max   = $count ? max($values) : 0;

	if ($max <= 0) {
		return '<div class="ccCols ccCols--empty" role="img" aria-label="' . html_escape($label) . '"></div>';
	}

	$slot = 100 / $count;
	$bars = '';

	foreach (array_values($values) as $index => $value) {
		$height = ($value / $max) * 27;

		$bars .= '<rect class="ccColsBar ccColsBar--none" x="' . number_format(($index + 0.15) * $slot, 2, '.', '') . '" y="' . number_format(28 - $height, 2, '.', '') . '"'
			. ' width="' . number_format($slot * 0.7, 2, '.', '') . '" height="' . number_format($height, 2, '.', '') . '" />';
	}

	return '<div class="ccCols"><svg class="ccColsSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="' . html_escape($label) . '">'
		. $bars . '<line class="ccColsBase" x1="0" y1="28" x2="100" y2="28" vector-effect="non-scaling-stroke" /></svg></div>';
}

/**
 * Ranked distribution rows, each of label, value and the text to show.
 *
 * @param array<mixed> $rows
 *
 * @return string
 */
function flowview_dashboard_dist(array $rows): string {
	$max  = max(1.0, (float) max(array_column($rows, 'value') ?: [0]));
	$html = '';

	foreach ($rows as $row) {
		$html .= '<div class="ccDistRow"><span class="ccDistLabel">' . html_escape($row['label']) . '</span>'
			. '<span class="ccDistTrack"><span class="ccDistFill ccDistFill--up" style="width:' . number_format($row['value'] / $max * 100, 2, '.', '') . '%"></span></span>'
			. '<span class="ccDistValue">' . html_escape($row['display']) . '</span></div>';
	}

	return $html;
}

/**
 * A table.  The cells are HTML, their text escaped by the caller.
 *
 * @param array<mixed>  $headers Each a label, right aligned when it starts with '>'
 * @param array<mixed>  $rows    Each a list of cells
 * @param string $empty   What to say when there are no rows
 *
 * @return string
 */
function flowview_dashboard_table(array $headers, array $rows, string $empty): string {
	if (!cacti_sizeof($rows)) {
		return flowview_dashboard_empty($empty);
	}

	$align = [];
	$html  = '<table class="cactiTable flowviewDashTable"><thead><tr class="tableHeader">';

	foreach ($headers as $index => $header) {
		$align[$index] = str_starts_with($header, '>') ? ' class="right"' : ' class="left"';

		$html .= '<th' . $align[$index] . '>' . html_escape(ltrim($header, '>')) . '</th>';
	}

	$html .= '</tr></thead><tbody>';

	foreach ($rows as $number => $row) {
		$html .= '<tr class="' . ($number % 2 ? 'odd' : 'even') . '">';

		foreach (array_values($row) as $index => $cell) {
			$html .= '<td' . ($align[$index] ?? '') . '>' . $cell . '</td>';
		}

		$html .= '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Label and value pairs, in as many pairs per row as asked for, filled row
 * by row.  The values are HTML, escaped by the caller.
 *
 * @param array<string, string> $pairs
 * @param int                   $columns The pairs per row
 *
 * @return string
 */
function flowview_dashboard_kv(array $pairs, int $columns = 1): string {
	$columns = max(1, $columns);
	$html    = '<table class="cactiTable flowviewDashKv' . ($columns > 1 ? ' flowviewDashKvCols' : '') . '"><tbody>';

	foreach (array_chunk($pairs, $columns, true) as $chunk) {
		$html .= '<tr>';

		foreach ($chunk as $label => $value) {
			$html .= '<th class="left">' . html_escape((string) $label) . '</th><td class="right">' . $value . '</td>';
		}

		$html .= str_repeat('<th></th><td></td>', $columns - cacti_sizeof($chunk)) . '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * An empty state message.
 *
 * @param string $text
 *
 * @return string
 */
function flowview_dashboard_empty(string $text): string {
	return '<div class="ccEmpty">' . html_escape($text) . '</div>';
}

/**
 * A card saying that what it shows can not be read yet, as when the tables
 * are not created or upgraded yet.
 *
 * @param string $what
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_unavailable(string $what): array {
	return ['state' => 'none', 'body' => flowview_dashboard_empty(__('%s is not available yet.', $what, 'flowview'))];
}

/**
 * A link to a FlowView management page for those who may manage it, or just
 * the text.
 *
 * @param string $text
 * @param string $url
 *
 * @return string
 */
function flowview_dashboard_admin_link(string $text, string $url): string {
	if (!flowview_dashboard_is_admin()) {
		return html_escape($text);
	}

	return '<a class="linkEditMain" href="' . html_escape($url) . '">' . html_escape($text) . '</a>';
}

/* ---- fitting a card into a number of lines, for an Intropage panel ---- */

/**
 * A part of a card body of a set height, see flowview_dashboard_fit().
 *
 * @param string $html
 * @param int    $lines The lines it takes
 * @param int    $items What it counts for in "+N more" when it is left out
 * @param int    $drop  0 when it is always shown, else the higher the sooner it is left out
 *
 * @return array<string, mixed>
 */
function flowview_dashboard_part(string $html, int $lines, int $items = 1, int $drop = 0): array {
	return ['html' => $html, 'lines' => $lines, 'items' => $items, 'drop' => $drop];
}

/**
 * A part of a card body that lists rows, a line each, under a heading of
 * $head lines, see flowview_dashboard_fit().
 *
 * @param array<mixed> $rows
 * @param callable     $render Renders the rows given
 * @param int          $head
 * @param int          $drop   0 when it is always shown, else the higher the sooner it is left out
 *
 * @return array<string, mixed>
 */
function flowview_dashboard_rows_part(array $rows, callable $render, int $head = 0, int $drop = 0): array {
	return ['rows' => $rows, 'render' => $render, 'head' => $head, 'drop' => $drop];
}

/**
 * A table as a part of a card body: its header row, then a line a row.
 *
 * @param array<mixed> $headers See flowview_dashboard_table()
 * @param array<mixed> $rows
 * @param string       $empty
 * @param int          $drop
 *
 * @return array<string, mixed>
 */
function flowview_dashboard_table_part(array $headers, array $rows, string $empty, int $drop = 0): array {
	return flowview_dashboard_rows_part($rows, fn (array $shown) => flowview_dashboard_table($headers, $shown, $empty), 1, $drop);
}

/**
 * The lines a grid of tiles takes, at the tiles a line of the budget.
 *
 * @param int                        $tiles
 * @param array<string, int>|null    $fit
 *
 * @return int
 */
function flowview_dashboard_tile_lines(int $tiles, ?array $fit): int {
	return (int) ceil($tiles / max(1, (int) ($fit['tiles'] ?? 2)));
}

/**
 * About the lines a text takes in a narrow panel.
 *
 * @param string $html
 *
 * @return int
 */
function flowview_dashboard_text_lines(string $html): int {
	return max(1, (int) ceil(strlen(trim(strip_tags($html))) / 60));
}

/**
 * A muted "+N more" line, linking to the Dashboard.
 *
 * @param int $count
 *
 * @return string
 */
function flowview_dashboard_more(int $count): string {
	global $config;

	return '<p class="fvDashNote"><a class="linkEditMain" href="' . html_escape(($config['url_path'] ?? '/') . 'plugins/flowview/flowview.php?action=dashboard') . '">'
		. __esc('+%s more', number_format($count), 'flowview') . '</a></p>';
}

/**
 * Put a card body together from its parts, in order.  Without a budget every
 * part is shown in full, as the Dashboard shows it.  With one, $fit['lines']
 * lines and $fit['tiles'] tiles a line, the body takes no more lines than
 * that: the parts that may be left out go first, highest 'drop' first, then
 * each list shows at least one row and as many more as there is room for, in
 * order.  When anything is left out, a "+N more" line, which counts towards
 * the lines, tells how much.
 *
 * @param array<int, array<string, mixed>> $parts From flowview_dashboard_part() and flowview_dashboard_rows_part()
 * @param array<string, int>|null          $fit
 *
 * @return string
 */
function flowview_dashboard_fit(array $parts, ?array $fit): string {
	$html = '';

	if ($fit === null) {
		foreach ($parts as $part) {
			$html .= isset($part['rows']) ? $part['render']($part['rows']) : $part['html'];
		}

		return $html;
	}

	$lines  = max(1, (int) $fit['lines']);
	$hidden = (int) ($fit['hidden'] ?? 0);
	$need   = 0;
	$cut    = false;

	while (true) {
		$need = 0;
		$full = 0;

		foreach ($parts as $part) {
			$size  = isset($part['rows']) ? cacti_sizeof($part['rows']) : 0;
			$need += isset($part['rows']) ? $part['head'] + min($size, 1) : $part['lines'];
			$full += isset($part['rows']) ? $part['head'] + $size : $part['lines'];
		}

		$cut  = $hidden > 0 || $full > $lines;
		$drop = null;

		foreach ($parts as $index => $part) {
			if ($part['drop'] > 0 && ($drop === null || $part['drop'] > $parts[$drop]['drop'])) {
				$drop = $index;
			}
		}

		if ($need + ($cut ? 1 : 0) <= $lines || $drop === null) {
			break;
		}

		$hidden += isset($parts[$drop]['rows']) ? cacti_sizeof($parts[$drop]['rows']) : $parts[$drop]['items'];

		unset($parts[$drop]);
	}

	$room = $lines - $need - ($cut ? 1 : 0);

	foreach ($parts as $part) {
		if (!isset($part['rows'])) {
			$html .= $part['html'];

			continue;
		}

		$size   = cacti_sizeof($part['rows']);
		$extra  = max(0, min($size - min($size, 1), $room));
		$shown  = min($size, 1) + $extra;
		$room  -= $extra;
		$hidden += $size - $shown;
		$html  .= $part['render'](array_slice($part['rows'], 0, $shown, true));
	}

	return $hidden > 0 ? $html . flowview_dashboard_more($hidden) : $html;
}

/* ---- cards ---- */

/**
 * The Collection / Listeners card.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_listeners(bool $expanded, ?array $fit = null): array {
	$listeners = flowview_dashboard_listeners();

	if ($listeners === null) {
		return flowview_dashboard_unavailable(__('Listener information', 'flowview'));
	}

	$now  = time();
	$rows = flowview_dashboard_listener_rows($listeners, flowview_dashboard_streams() ?? [], flowview_dashboard_collectors(), $now);

	return ['state' => flowview_dashboard_worst(array_column($rows, 'severity')), 'body' => flowview_dashboard_listeners_html($rows, $now, $fit)];
}

/**
 * The body of the Collection / Listeners card.
 *
 * @param array<mixed>            $rows From flowview_dashboard_listener_rows()
 * @param int                     $now
 * @param array<string, int>|null $fit  The lines to fit in, see flowview_dashboard_fit()
 *
 * @return string
 */
function flowview_dashboard_listeners_html(array $rows, int $now, ?array $fit = null): string {
	$status = [
		'up'   => __('Receiving', 'flowview'),
		'warn' => __('Degraded', 'flowview'),
		'down' => __('No Data', 'flowview'),
		'none' => __('Disabled', 'flowview'),
	];

	$enabled = array_filter($rows, fn ($row) => $row['enabled']);
	$table   = [];

	foreach ($rows as $row) {
		$stats = $row['has_stats'];

		$table[] = [
			flowview_dashboard_admin_link($row['name'], 'flowview_devices.php?action=edit&id=' . $row['id']),
			flowview_dashboard_pill($status[$row['severity']], $row['severity']),
			html_escape($row['protocol'] . '/' . $row['port']),
			$row['running'] ? flowview_dashboard_pill(__('Running', 'flowview'), 'up') : flowview_dashboard_pill(__('Stopped', 'flowview'), $row['enabled'] ? 'warn' : 'none'),
			flowview_dashboard_num($row['exporters']),
			html_escape(flowview_dashboard_age($row['last_data'], $now)),
			$stats ? flowview_dashboard_rate($row['rps']) : '-',
			$stats ? flowview_dashboard_rate($row['pps']) : '-',
			$stats ? flowview_dashboard_num($row['errors']) : '-',
			$stats ? flowview_dashboard_num($row['unknown']) : '-',
		];
	}

	return flowview_dashboard_fit([
		flowview_dashboard_part(flowview_dashboard_tiles([
			['value' => cacti_sizeof($enabled) . ' / ' . cacti_sizeof($rows), 'label' => __('Listeners Enabled', 'flowview'), 'href' => flowview_dashboard_tile_href('flowview_devices.php'), 'title' => __('List all the Listeners', 'flowview')],
			['value' => cacti_sizeof(array_filter($enabled, fn ($row) => $row['running'])), 'label' => __('Collectors Running', 'flowview'), 'severity' => cacti_sizeof(array_filter($enabled, fn ($row) => !$row['running'])) ? 'warn' : 'up'],
			['value' => flowview_dashboard_num(array_sum(array_column($rows, 'exporters'))), 'label' => __('Exporters', 'flowview')],
			['value' => flowview_dashboard_rate(array_sum(array_column($rows, 'rps'))), 'label' => __('Records/s', 'flowview')],
		]), flowview_dashboard_tile_lines(4, $fit), 4, 1),
		flowview_dashboard_table_part(
			[__('Listener', 'flowview'), __('Status', 'flowview'), __('Protocol/Port', 'flowview'), __('Collector', 'flowview'), '>' . __('Exporters', 'flowview'), '>' . __('Last Data', 'flowview'), '>' . __('Records/s', 'flowview'), '>' . __('Packets/s', 'flowview'), '>' . __('Decode Errors', 'flowview'), '>' . __('Unknown Templates', 'flowview')],
			$table,
			__('No Listeners are defined yet.', 'flowview')
		),
	], $fit);
}

/**
 * The Exporters card: every stream with its rates.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_streams(bool $expanded, ?array $fit = null): array {
	$streams = flowview_dashboard_streams();

	if ($streams === null) {
		return flowview_dashboard_unavailable(__('Exporter information', 'flowview'));
	}

	$names = array_column(flowview_dashboard_listeners() ?? [], 'name', 'id');
	$now   = time();
	$rows  = [];
	$sevs  = [];

	foreach ($streams as $stream) {
		$fresh    = flowview_dashboard_is_fresh($stream, $now);
		$rates    = flowview_dashboard_stream_rates($stream, $now);
		$stats    = $stream['has_stats'];
		$listener = isset($names[$stream['device_id']]);
		$severity = $fresh && $listener ? flowview_dashboard_error_severity((int) $stream['decode_errors'], (int) $stream['records']) : 'warn';
		$sevs[]   = $severity;
		$url      = 'flowview_devices.php?action=edit&id=' . (int) $stream['device_id'];

		if (!$listener) {
			// the poller forgets the exporters of a deleted listener
			$status = '<span title="' . __esc('Its Listener was deleted, so it is removed at the next poller run.', 'flowview') . '">' . flowview_dashboard_pill(__('Orphaned', 'flowview'), $severity) . '</span>';
		} elseif ($fresh) {
			$status = flowview_dashboard_pill(__('Active', 'flowview'), $severity);
		} elseif (flowview_dashboard_is_admin()) {
			$status = '<a class="fvDashPillLink" href="' . html_escape($url . '&stream=' . rawurlencode((string) $stream['ex_addr'])) . '" title="' . __esc('Nothing received for over %d minutes.  Open its Listener to remove it.', FLOWVIEW_DASHBOARD_STALE / 60, 'flowview') . '">' . flowview_dashboard_pill(__('Stale', 'flowview'), $severity) . '</a>';
		} else {
			$status = '<span title="' . __esc('Nothing received for over %d minutes.', FLOWVIEW_DASHBOARD_STALE / 60, 'flowview') . '">' . flowview_dashboard_pill(__('Stale', 'flowview'), $severity) . '</span>';
		}

		$rows[] = [
			html_escape($stream['name'] != '' && $stream['name'] != $stream['ex_addr'] ? $stream['name'] . ' [' . $stream['ex_addr'] . ']' : $stream['ex_addr']),
			$listener ? flowview_dashboard_admin_link($names[$stream['device_id']], $url) : html_escape(__('Deleted (#%d)', (int) $stream['device_id'], 'flowview')),
			html_escape($stream['version']),
			$status,
			$stats ? flowview_dashboard_rate($rates['rps']) : '-',
			$stats ? flowview_dashboard_rate($rates['pps']) : '-',
			$stats ? html_escape(flowview_dashboard_bytes($rates['bps']) . '/s') : '-',
			$stats ? flowview_dashboard_num((int) $stream['decode_errors']) : '-',
			$stats ? flowview_dashboard_num((int) $stream['unknown_templates']) : '-',
			html_escape(flowview_dashboard_age(flowview_dashboard_last_seen($stream), $now)),
		];
	}

	return [
		'state' => flowview_dashboard_worst($sevs),
		'body'  => flowview_dashboard_fit([flowview_dashboard_table_part(
			[__('Exporter', 'flowview'), __('Listener', 'flowview'), __('Version', 'flowview'), __('Status', 'flowview'), '>' . __('Records/s', 'flowview'), '>' . __('Packets/s', 'flowview'), '>' . __('Bytes/s', 'flowview'), '>' . __('Decode Errors', 'flowview'), '>' . __('Unknown Templates', 'flowview'), '>' . __('Last Seen', 'flowview')],
			$rows,
			__('No Exporters have sent flows yet.', 'flowview')
		)], $fit),
	];
}

/**
 * Whether the raw flows are partitioned by the hour, the default, or by the
 * day.
 *
 * @return bool
 */
function flowview_dashboard_hourly(): bool {
	return (string) read_config_option('flowview_partition') !== '0';
}

/**
 * The raw partition that holds flows exported at a time.
 *
 * @param int  $time
 * @param bool $hourly
 *
 * @return string
 */
function flowview_dashboard_partition_name(int $time, bool $hourly): string {
	return 'plugin_flowview_raw_' . date('Y', $time) . substr('000' . date('z', $time), -3) . ($hourly ? date('H', $time) : '');
}

/**
 * The (estimated) rows of the raw partitions of the last 24 hours, or of the
 * last 7 days when they are daily, oldest first.
 *
 * @param array<mixed> $tables From flowview_dashboard_tables()
 * @param bool  $hourly
 * @param int   $now
 *
 * @return array<int, int>
 */
function flowview_dashboard_partition_series(array $tables, bool $hourly, int $now): array {
	$slots  = $hourly ? 24 : 7;
	$step   = $hourly ? 3600 : 86400;
	$series = [];

	for ($slot = $slots - 1; $slot >= 0; $slot--) {
		$series[] = (int) ($tables[flowview_dashboard_partition_name($now - $slot * $step, $hourly)]['rows'] ?? 0);
	}

	return $series;
}

/**
 * The Data Rates card: the rates of every exporter together, and the flows
 * stored per hour (or day).
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_rates(bool $expanded, ?array $fit = null): array {
	$streams = flowview_dashboard_streams();
	$tables  = flowview_dashboard_tables();

	if ($streams === null || $tables === null) {
		return flowview_dashboard_unavailable(__('Rate information', 'flowview'));
	}

	$now    = time();
	$totals = ['pps' => 0.0, 'rps' => 0.0, 'bps' => 0.0];
	$active = 0;
	$stats  = false;

	foreach ($streams as $stream) {
		$stats = $stats || $stream['has_stats'];

		foreach (flowview_dashboard_stream_rates($stream, $now) as $key => $value) {
			$totals[$key] += $value;
		}

		$active += flowview_dashboard_is_fresh($stream, $now) ? 1 : 0;
	}

	$hourly = flowview_dashboard_hourly();
	$label  = $hourly ? __('Flows stored per hour, last 24 hours (estimated)', 'flowview') : __('Flows stored per day, last 7 days (estimated)', 'flowview');

	if ($stats) {
		$summary = flowview_dashboard_part(flowview_dashboard_tiles([
			['value' => flowview_dashboard_rate($totals['rps']), 'label' => __('Flows/s', 'flowview')],
			['value' => flowview_dashboard_rate($totals['pps']), 'label' => __('Packets/s', 'flowview')],
			['value' => flowview_dashboard_bytes($totals['bps']) . '/s', 'label' => __('Bytes/s', 'flowview')],
			['value' => $active, 'label' => __('Active Exporters', 'flowview')],
		]), flowview_dashboard_tile_lines(4, $fit), 4, 1);
	} else {
		$empty   = flowview_dashboard_empty(__('The collector statistics are not available until the FlowView upgrade has added them.', 'flowview'));
		$summary = flowview_dashboard_part($empty, flowview_dashboard_text_lines($empty), 1, 1);
	}

	// the chart and its caption take three lines
	$chart = flowview_dashboard_part(flowview_dashboard_cols(flowview_dashboard_partition_series($tables, $hourly, $now), $label) . '<span class="ccBarLabel">' . html_escape($label) . '</span>', 3, 1, 2);

	return ['state' => 'none', 'body' => flowview_dashboard_fit([$summary, $chart], $fit)];
}

/**
 * The raw partitions with their sizes, oldest first.
 *
 * @param array<mixed> $tables From flowview_dashboard_tables()
 *
 * @return array<mixed>
 */
function flowview_dashboard_partitions(array $tables): array {
	$partitions = [];

	foreach ($tables as $name => $table) {
		$key = flowview_partition_sort_key((string) $name);

		if ($key !== '') {
			$partitions[$key] = [
				'name' => (string) $name,
				'rows' => (int) $table['rows'],
				'size' => (float) $table['data_length'] + (float) $table['index_length'],
			];
		}
	}

	ksort($partitions);

	return array_values($partitions);
}

/**
 * The gaps in the flows, see flowview_data_gaps(), of the tables this request read.
 *
 * @return array<mixed>|null null when the tables can not be read
 */
function flowview_dashboard_data_gaps(): ?array {
	$tables = flowview_dashboard_tables();

	if ($tables === null) {
		return null;
	}

	$counts = flowview_partition_row_counts(array_map(fn ($table) => (int) $table['rows'], $tables));

	return $counts === null ? null : flowview_data_gaps($counts);
}

/**
 * The time a gap in the flows covers, as start to end.
 *
 * @param array<mixed> $gap
 *
 * @return string
 */
function flowview_dashboard_gap_range(array $gap): string {
	return __('%s to %s', date('Y-m-d H:i', $gap['start']), date('Y-m-d H:i', $gap['end']), 'flowview');
}

/**
 * The Cacti log file, as Cacti itself names it.
 *
 * @return string
 */
function flowview_dashboard_log_file(): string {
	return (string) cacti_log_file();
}

/**
 * The timezone Cacti writes its log in: the system's, which Cacti switches to
 * while it logs, where a request may be in the browser's.
 *
 * @return DateTimeZone
 */
function flowview_dashboard_log_zone(): DateTimeZone {
	cacti_system_zone_set();

	$zone = new DateTimeZone(date_default_timezone_get());

	cacti_browser_zone_set();

	return $zone;
}

/**
 * The time of a Cacti log line, in the date format and timezone Cacti writes
 * it in.
 *
 * @param string       $stamp
 * @param DateTimeZone $zone  The timezone of the log, see flowview_dashboard_log_zone()
 *
 * @return int|null null when it is not a time
 */
function flowview_dashboard_log_time(string $stamp, DateTimeZone $zone): ?int {
	$date = DateTime::createFromFormat('!' . (defined('CACTI_DATE_TIME_FORMAT') ? CACTI_DATE_TIME_FORMAT : 'Y-m-d H:i:s'), $stamp, $zone);

	if ($date !== false) {
		return $date->getTimestamp();
	}

	try {
		return (new DateTime($stamp, $zone))->getTimestamp();
	} catch (Exception $e) {
		return null;
	}
}

/**
 * The FlowView problems the Cacti log tells of since a time: its FLOWVIEW
 * lines, and the lines naming a FlowView file, that are a FATAL, an ERROR or a
 * WARNING.  A message repeated is one event, with how often and when it was
 * first and last seen.  The gaps in the flows the poller logs are left out, as
 * the Events card lists them itself.  Only the end of the log is read, up to
 * FLOWVIEW_DASHBOARD_LOG_BYTES, so a large log can not slow the Dashboard;
 * when that end starts after the time asked for, partial says so, with the
 * time of the oldest line read.
 *
 * @param string            $file
 * @param int               $since
 * @param DateTimeZone|null $zone  The timezone of the log, see flowview_dashboard_log_zone()
 *
 * @return array{events: array<mixed>, partial: bool, oldest: int|null}|null null when the log can not be read
 */
function flowview_dashboard_log_events(string $file, int $since, ?DateTimeZone $zone = null): ?array {
	$handle = $file !== '' && is_file($file) && is_readable($file) ? fopen($file, 'rb') : false;

	if ($handle === false) {
		return null;
	}

	$zone ??= flowview_dashboard_log_zone();
	$offset = max(0, (int) filesize($file) - FLOWVIEW_DASHBOARD_LOG_BYTES);

	fseek($handle, $offset);

	$lines = explode("\n", (string) stream_get_contents($handle));

	fclose($handle);

	// the read started inside a line
	if ($offset > 0) {
		array_shift($lines);
	}

	$events = [];
	$oldest = null;

	// the time of the oldest line read, for when the end read starts after the time asked for
	foreach ($lines as $line) {
		if (preg_match('/^(.+?) - /', $line, $parts) && ($oldest = flowview_dashboard_log_time($parts[1], $zone)) !== null) {
			break;
		}
	}

	// only the lines that can be events are parsed, as parsing every time of a large log takes seconds
	foreach (preg_grep('/(?:\bFLOWVIEW\b|plugins\/flowview\/).*\b(?:FATAL|ERROR|WARNING)\b|\b(?:FATAL|ERROR|WARNING)\b.*(?:\bFLOWVIEW\b|plugins\/flowview\/)/i', $lines) as $line) {
		if (!preg_match('/^(.+?) - (.+)$/', rtrim($line, "\r"), $parts)) {
			continue;
		}

		$time = flowview_dashboard_log_time($parts[1], $zone);

		if ($time === null) {
			continue;
		}

		$text = trim($parts[2]);

		if ($time < $since || (!preg_match('/^FLOWVIEW\b/', $text) && stripos($text, 'plugins/flowview/') === false)) {
			continue;
		}

		if (!preg_match('/\b(FATAL|ERROR|WARNING)\b/', $text, $level) || preg_match('/stored no flows from|gap\(s\) in its flows/', $text)) {
			continue;
		}

		$message = (string) preg_replace('/^FLOWVIEW:?\s+/', '', $text);

		if (isset($events[$message])) {
			$events[$message]['count']++;
			$events[$message]['first'] = min($events[$message]['first'], $time);
			$events[$message]['last']  = max($events[$message]['last'], $time);
		} else {
			$events[$message] = ['first' => $time, 'last' => $time, 'count' => 1, 'severity' => $level[1] === 'WARNING' ? 'warn' : 'down', 'message' => $message];
		}
	}

	return ['events' => array_values($events), 'partial' => $offset > 0 && ($oldest === null || $oldest > $since), 'oldest' => $oldest];
}

/**
 * Whether the user may read the Cacti log, and so sees what it tells of
 * FlowView on the Events card.
 *
 * @return bool
 */
function flowview_dashboard_can_read_log(): bool {
	return !flowview_dashboard_is_embedded() && function_exists('api_user_realm_auth') && api_user_realm_auth('clog.php');
}

/**
 * The FlowView events of the Cacti log of the last day, see
 * flowview_dashboard_log_events(), as kept, see flowview_dashboard_cached().
 * Each host keeps those of its own log, as a remote poller sharing the
 * FlowView database has a log of its own.  Who may read them is left to the
 * card.
 *
 * @return array{events: array<mixed>, partial: bool, oldest: int|null}|null null when the log can not be read
 */
function flowview_dashboard_log_cached(): ?array {
	$file = flowview_dashboard_log_file();

	return flowview_dashboard_cached('log_' . substr(md5(php_uname('n') . '|' . $file), 0, 12), fn () => flowview_dashboard_log_events($file, time() - FLOWVIEW_DASHBOARD_LOG_WINDOW));
}

/**
 * The Events card: each gap in the flows, with when the poller found it, and
 * the FlowView problems of the last day the Cacti log tells of, newest first.
 * A gap found before the times were kept is listed by when it ended.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_events(bool $expanded, ?array $fit = null): array {
	$now    = time();
	$events = [];
	$notes  = '';
	$gaps   = flowview_dashboard_data_gaps() ?? [];
	$found  = cacti_sizeof($gaps) ? flowview_data_gap_found() : [];

	foreach ($gaps as $gap) {
		$time = $found[flowview_data_gap_key($gap)] ?? null;

		$events[] = [
			'first'    => $time,
			'last'     => $time,
			'order'    => $time ?? (int) $gap['end'],
			'count'    => 1,
			'severity' => 'warn',
			'source'   => __('Flow Gap', 'flowview'),
			'message'  => __('No flows were stored from %s (%s), so reports covering that time are incomplete.', flowview_dashboard_gap_range($gap), flowview_data_gap_duration($gap), 'flowview'),
		];
	}

	if (cacti_sizeof($gaps)) {
		$notes .= '<p class="fvDashNote">' . __esc('A Flow Gap is a time no flows were stored: the collector was not running, or the database could not store the flows, such as when its disk was full.  The poller finds it once flows arrive again, and logs it in the Cacti log.  A gap found before this was kept is Unknown.', 'flowview') . '</p>';
	}

	if (flowview_dashboard_can_read_log()) {
		$logged = flowview_dashboard_log_cached();

		if ($logged === null) {
			$notes .= '<p class="fvDashNote">' . __esc('The Cacti log could not be read, so its FlowView events are not shown.', 'flowview') . '</p>';
		} elseif ($logged['partial']) {
			$notes .= '<p class="fvDashNote">' . __esc('Only the last %s of the Cacti log were read, back to %s, so older FlowView events of the last day are not shown.', flowview_dashboard_bytes(FLOWVIEW_DASHBOARD_LOG_BYTES), $logged['oldest'] === null ? __('no whole line', 'flowview') : date('Y-m-d H:i:s', $logged['oldest']), 'flowview') . '</p>';
		}

		foreach ($logged['events'] ?? [] as $event) {
			$events[] = $event + ['order' => $event['last'], 'source' => __('Cacti Log', 'flowview')];
		}
	}

	usort($events, fn ($a, $b) => $b['order'] <=> $a['order']);

	$rows = [];

	foreach ($events as $event) {
		$rows[] = [
			flowview_dashboard_pill($event['severity'] === 'down' ? __('Error', 'flowview') : __('Warning', 'flowview'), $event['severity']),
			html_escape($event['source']),
			html_escape($event['message']),
			html_escape($event['first'] === null ? __('Unknown', 'flowview') : date('Y-m-d H:i:s', $event['first'])),
			html_escape($event['last'] === null ? '-' : flowview_dashboard_age($event['last'], $now)),
			flowview_dashboard_num($event['count']),
		];
	}

	return [
		'state' => cacti_sizeof($events) ? flowview_dashboard_worst(array_column($events, 'severity')) : 'up',
		'body'  => flowview_dashboard_fit([
			flowview_dashboard_table_part(
				[__('Severity', 'flowview'), __('Source', 'flowview'), __('Event', 'flowview'), '>' . __('Discovered', 'flowview'), '>' . __('Last Seen', 'flowview'), '>' . __('Count', 'flowview')],
				$rows,
				__('No FlowView events in the last day.', 'flowview')
			),
			flowview_dashboard_part($notes, $notes === '' ? 0 : flowview_dashboard_text_lines($notes), $notes === '' ? 0 : 1, 1),
		], $fit),
	];
}

/**
 * The Raw Partitions card.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_partitions(bool $expanded, ?array $fit = null): array {
	$tables = flowview_dashboard_tables();

	if ($tables === null) {
		return flowview_dashboard_unavailable(__('Partition information', 'flowview'));
	}

	$partitions = flowview_dashboard_partitions($tables);
	$retention  = (int) read_config_option('flowview_retention');
	$retention  = $retention > 0 ? $retention : 30;
	$hourly     = flowview_dashboard_hourly();

	if (!cacti_sizeof($partitions)) {
		return ['state' => 'none', 'body' => flowview_dashboard_empty(__('There are no raw flow partitions yet.', 'flowview'))];
	}

	$oldest = reset($partitions);
	$newest = end($partitions);
	$start  = (int) flowview_table_name_to_time($oldest['name'], 'start_time');

	// cleanup keeps the retention, so partitions much older than it mean it is not running
	$state = time() - $start > ($retention + 2) * 86400 ? 'warn' : 'up';
	$gaps  = flowview_dashboard_data_gaps() ?? [];

	if (cacti_sizeof($gaps)) {
		$state = 'warn';
	}

	$largest = $partitions;

	usort($largest, fn ($a, $b) => $b['size'] <=> $a['size']);

	$rows = [];

	foreach (array_slice($largest, 0, 10) as $partition) {
		$rows[] = [html_escape($partition['name']), flowview_dashboard_num($partition['rows']), html_escape(flowview_dashboard_bytes($partition['size']))];
	}

	$parts = [
		flowview_dashboard_part(flowview_dashboard_tiles([
			['value' => flowview_dashboard_num(cacti_sizeof($partitions)), 'label' => __('Partitions', 'flowview')],
			['value' => flowview_dashboard_bytes(array_sum(array_column($partitions, 'size'))), 'label' => __('Data and Index', 'flowview')],
			['value' => flowview_dashboard_num(array_sum(array_column($partitions, 'rows'))), 'label' => __('Rows (estimated)', 'flowview')],
		]), flowview_dashboard_tile_lines(3, $fit), 3, 2),
		flowview_dashboard_rows_part([
			__('Oldest', 'flowview')       => html_escape($oldest['name'] . ' (' . date('Y-m-d H:i', $start) . ')'),
			__('Newest', 'flowview')       => html_escape($newest['name']),
			__('Retention', 'flowview')    => html_escape(__('%d Days', $retention, 'flowview')),
			__('Partitioning', 'flowview') => html_escape($hourly ? __('Hourly', 'flowview') : __('Daily', 'flowview')),
		], fn (array $pairs) => flowview_dashboard_kv($pairs)),
		flowview_dashboard_table_part([__('Largest Partitions', 'flowview'), '>' . __('Rows', 'flowview'), '>' . __('Size', 'flowview')], $rows, '', 3),
	];

	if (cacti_sizeof($gaps)) {
		$gap_rows = [];

		foreach (array_reverse($gaps) as $gap) {
			$gap_rows[] = [html_escape(flowview_dashboard_gap_range($gap)), html_escape(flowview_data_gap_duration($gap)), flowview_dashboard_num(cacti_sizeof($gap['partitions']))];
		}

		$parts[] = flowview_dashboard_table_part([__('Gaps in the Flows', 'flowview'), '>' . __('Duration', 'flowview'), '>' . __('Empty Partitions', 'flowview')], $gap_rows, '', 1);
	}

	return ['state' => $state, 'body' => flowview_dashboard_fit($parts, $fit)];
}

/**
 * The group a FlowView table belongs to.
 *
 * @param string $table
 *
 * @return string raw, cache, registry or other
 */
function flowview_dashboard_table_group(string $table): string {
	if (flowview_partition_sort_key($table) !== '') {
		return 'raw';
	}

	if (preg_match('/^(parallel_database_query|plugin_flowview_nbar_|plugin_flowview_dnscache)/', $table)) {
		return 'cache';
	}

	if (preg_match('/^plugin_flowview_(irr_|arin_|ports$|applications)/', $table)) {
		return 'registry';
	}

	return 'other';
}

/**
 * The size and number of the tables of each group.
 *
 * @param array<mixed> $tables From flowview_dashboard_tables()
 *
 * @return array<string, array{size: float, count: int}>
 */
function flowview_dashboard_table_groups(array $tables): array {
	$groups = array_fill_keys(['raw', 'cache', 'registry', 'other'], ['size' => 0.0, 'count' => 0]);

	foreach ($tables as $name => $table) {
		$group = flowview_dashboard_table_group((string) $name);

		$groups[$group]['size'] += (float) $table['data_length'] + (float) $table['index_length'];
		$groups[$group]['count']++;
	}

	return $groups;
}

/**
 * The Table Sizes card.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_tables(bool $expanded, ?array $fit = null): array {
	$tables = flowview_dashboard_tables();

	if ($tables === null) {
		return flowview_dashboard_unavailable(__('Table information', 'flowview'));
	}

	$labels = [
		'raw'      => __('Raw Partitions', 'flowview'),
		'cache'    => __('Materialized and Cache', 'flowview'),
		'registry' => __('IRR and Registries', 'flowview'),
		'other'    => __('Other', 'flowview'),
	];

	$dist = [];

	foreach (flowview_dashboard_table_groups($tables) as $group => $totals) {
		$dist[] = ['label' => $labels[$group] . ' (' . $totals['count'] . ')', 'value' => $totals['size'], 'display' => flowview_dashboard_bytes($totals['size'])];
	}

	$sizes = [];

	foreach ($tables as $name => $table) {
		$sizes[$name] = (float) $table['data_length'] + (float) $table['index_length'];
	}

	arsort($sizes);

	$rows = [];

	foreach (array_slice($sizes, 0, 10, true) as $name => $size) {
		$rows[] = [html_escape((string) $name), flowview_dashboard_num((int) $tables[$name]['rows']), html_escape(flowview_dashboard_bytes($size))];
	}

	return [
		'state' => 'none',
		'body'  => flowview_dashboard_fit([
			flowview_dashboard_part(flowview_dashboard_dist($dist), cacti_sizeof($dist), cacti_sizeof($dist)),
			flowview_dashboard_table_part([__('Largest Tables', 'flowview'), '>' . __('Rows', 'flowview'), '>' . __('Size', 'flowview')], $rows, __('There are no FlowView tables yet.', 'flowview'), 1),
		], $fit),
	];
}

/**
 * The host the FlowView database is reached on.
 *
 * @return string
 */
function flowview_dashboard_db_host(): string {
	return (string) ($GLOBALS['flowviewdb_hostname'] ?? $GLOBALS['database_hostname'] ?? '');
}

/**
 * Whether the database server runs on this host, so its data directory can
 * be looked at here.
 *
 * @param string $host        The host the database is reached on
 * @param string $server_host The host name the server reports
 * @param string $local_host  The host name of this host
 *
 * @return bool
 */
function flowview_dashboard_host_is_local(string $host, string $server_host = '', string $local_host = ''): bool {
	$host = strtolower(trim($host));

	if (in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true) || str_starts_with($host, '/') || str_starts_with($host, 'localhost:')) {
		return true;
	}

	return $server_host !== '' && strcasecmp($server_host, $local_host) === 0;
}

/**
 * How to find the free space of the database: from the DISKS table of
 * MariaDB, from the file system when the server is local, or not at all.
 *
 * @param bool $has_disks
 * @param bool $is_local
 *
 * @return string disks, local or none
 */
function flowview_dashboard_disk_strategy(bool $has_disks, bool $is_local): string {
	if ($has_disks) {
		return 'disks';
	}

	return $is_local ? 'local' : 'none';
}

/**
 * The disk of the DISKS table that holds the data directory: the one with the
 * longest mount path that the directory is in.
 *
 * @param array<mixed>  $disks   Rows of information_schema.DISKS, in KiB
 * @param string $datadir
 *
 * @return array<mixed>|null
 */
function flowview_dashboard_pick_disk(array $disks, string $datadir): ?array {
	$best = null;

	foreach ($disks as $disk) {
		$path = rtrim((string) $disk['Path'], '/') . '/';

		if (str_starts_with(rtrim($datadir, '/') . '/', $path) && ($best === null || strlen($path) > strlen(rtrim((string) $best['Path'], '/') . '/'))) {
			$best = $disk;
		}
	}

	if ($best === null || (float) $best['Total'] <= 0) {
		return null;
	}

	return ['source' => 'disks', 'path' => (string) $best['Path'], 'total' => (float) $best['Total'] * 1024, 'free' => (float) $best['Available'] * 1024];
}

/**
 * Whether open_basedir lets this process look at a path.
 *
 * @param string      $path
 * @param string|null $basedir open_basedir, read when null
 *
 * @return bool
 */
function flowview_dashboard_path_allowed(string $path, ?string $basedir = null): bool {
	$basedir ??= (string) ini_get('open_basedir');

	if ($basedir === '') {
		return true;
	}

	foreach (explode(PATH_SEPARATOR, $basedir) as $allowed) {
		if ($allowed !== '' && str_starts_with($path, $allowed)) {
			return true;
		}
	}

	return false;
}

/**
 * The free space of the file system holding a local data directory.
 *
 * @param string $datadir
 *
 * @return array<mixed>|null
 */
function flowview_dashboard_local_disk(string $datadir): ?array {
	if ($datadir === '' || !flowview_dashboard_path_allowed($datadir) || !is_dir($datadir)) {
		return null;
	}

	$free  = @disk_free_space($datadir);
	$total = @disk_total_space($datadir);

	return is_float($free) && is_float($total) && $total > 0 ? ['source' => 'local', 'path' => $datadir, 'total' => $total, 'free' => $free] : null;
}

/**
 * The size and free space of the disk holding the FlowView database.
 *
 * @return array<mixed> source (disks, local or none), path, total and free
 */
function flowview_dashboard_disk(): array {
	$server    = flowview_db_fetch_row('SELECT @@datadir AS datadir, @@hostname AS hostname', false);
	$datadir   = (string) ($server['datadir'] ?? '');
	$is_local  = flowview_dashboard_host_is_local(flowview_dashboard_db_host(), (string) ($server['hostname'] ?? ''), (string) gethostname());
	$has_disks = (int) flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = ?
		AND TABLE_NAME = ?',
		['information_schema', 'DISKS'], '', false) > 0;

	$strategy = flowview_dashboard_disk_strategy($has_disks, $is_local);

	if ($strategy === 'disks') {
		$disks = flowview_db_fetch_assoc('SELECT Disk, Path, Total, Used, Available
			FROM information_schema.DISKS', false);

		$disk = flowview_dashboard_pick_disk(is_array($disks) ? $disks : [], $datadir);

		if ($disk !== null) {
			return $disk;
		}

		$strategy = flowview_dashboard_disk_strategy(false, $is_local);
	}

	if ($strategy === 'local') {
		$disk = flowview_dashboard_local_disk($datadir);

		if ($disk !== null) {
			return $disk;
		}
	}

	return ['source' => 'none', 'path' => $datadir, 'total' => 0.0, 'free' => 0.0];
}

/**
 * The severity of a disk by how full it is.
 *
 * @param float $used_percent
 *
 * @return string
 */
function flowview_dashboard_disk_severity(float $used_percent): string {
	if ($used_percent > 90) {
		return 'down';
	}

	return $used_percent > 80 ? 'warn' : 'up';
}

/**
 * The Database Storage card.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_storage(bool $expanded, ?array $fit = null): array {
	$tables = flowview_dashboard_tables() ?? [];
	$start  = microtime(true);
	$disk   = flowview_dashboard_disk();

	flowview_dashboard_time('disk', $start);

	$state  = 'none';
	$size   = 0.0;
	$free   = 0.0;

	foreach ($tables as $table) {
		$size += (float) $table['data_length'] + (float) $table['index_length'];
		$free += strcasecmp((string) $table['engine'], 'InnoDB') === 0 ? (float) $table['data_free'] : 0.0;
	}

	$pairs = [];

	if ($disk['source'] === 'none') {
		$html = flowview_dashboard_empty(__('The free space of the database server is not available.  It is read from information_schema.DISKS (MariaDB Disks plugin), or from the file system when the database runs on this host.', 'flowview'));
	} else {
		$used  = ($disk['total'] - $disk['free']) / $disk['total'] * 100;
		$state = flowview_dashboard_disk_severity($used);
		$html  = flowview_dashboard_bar($used, __('%s used of %s, %s free', flowview_dashboard_num($used, 1) . '%', flowview_dashboard_bytes($disk['total']), flowview_dashboard_bytes($disk['free']), 'flowview'), $state);

		$pairs[__('Volume Free', 'flowview')] = flowview_dashboard_pill(flowview_dashboard_bytes($disk['free']), $state);
		$pairs[__('Volume Used', 'flowview')] = html_escape(flowview_dashboard_num($used, 1) . '%');
		$pairs[__('Volume Size', 'flowview')] = html_escape(flowview_dashboard_bytes($disk['total']));
	}

	$pairs[__('FlowView Data and Index', 'flowview')] = html_escape(flowview_dashboard_bytes($size));
	$pairs[__('InnoDB Free (data_free)', 'flowview')] = html_escape(flowview_dashboard_bytes($free));
	$pairs[__('Source', 'flowview')]                  = html_escape($disk['source'] === 'disks' ? 'information_schema.DISKS' : ($disk['source'] === 'local' ? __('Local file system', 'flowview') : __('None', 'flowview')));

	if (flowview_dashboard_is_admin() && $disk['path'] !== '') {
		$pairs[__('Data Directory', 'flowview')] = html_escape($disk['path']);
	}

	return ['state' => $state, 'body' => flowview_dashboard_fit([
		flowview_dashboard_part($html, $disk['source'] === 'none' ? flowview_dashboard_text_lines($html) : 1, 1, 1),
		flowview_dashboard_rows_part(array_chunk($pairs, 2, true), fn (array $lines) => flowview_dashboard_kv(array_merge(...array_values($lines)), 2)),
	], $fit)];
}

/**
 * How many of the Filters are materialized up to date, are queued, are being
 * materialized, restarted or cancelled, failed and need it, as the Filters
 * page shows them.
 *
 * @param array<mixed> $ids The enabled Filters
 *
 * @return array{current: int, queued: int, running: int, failed: int, required: int}
 */
function flowview_dashboard_materialization(array $ids): array {
	$counts = ['current' => 0, 'queued' => 0, 'running' => 0, 'failed' => 0, 'required' => 0];

	if (!cacti_sizeof($ids)) {
		return $counts;
	}

	$start    = microtime(true);
	$cold     = flowview_get_cold_partitions(flowview_get_partition_tables());
	$rows     = flowview_mq_rows();
	$requests = flowview_get_running_requests();
	$md5sums  = [];

	flowview_dashboard_time('queue', $start);

	$start = microtime(true);

	foreach ($ids as $id) {
		$md5sums[$id] = flowview_get_filter_md5sums($id);
	}

	flowview_dashboard_time('plan', $start);

	$start  = microtime(true);
	$cached = flowview_get_cached_shard_tables_for($md5sums);

	flowview_dashboard_time('cache', $start);

	foreach ($ids as $id) {
		$row   = $rows[$id] ?? null;
		$queue = flowview_mq_state($row);

		if ($row === null || !flowview_mq_is_active((string) $row['status'])) {
			$queue = flowview_count_running_queries($md5sums[$id], $requests) > 0 ? true : $queue;
		}

		$status = flowview_materialization_status($cached[$id]['nat'], $cached[$id]['non_nat'], $cold, $queue);

		// restarting and cancelling are runs that are still going
		$counts[in_array($status, ['restarting', 'cancelling'], true) ? 'running' : $status]++;
	}

	return $counts;
}

/**
 * The Filters card.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_filters(bool $expanded, ?array $fit = null): array {
	if (!flowview_dashboard_has_table('plugin_flowview_queries')) {
		return flowview_dashboard_unavailable(__('Filter information', 'flowview'));
	}

	// Read optional enabled/NAT fields when present, including during legacy schema upgrades.
	$filters = flowview_db_fetch_assoc('SELECT * FROM plugin_flowview_queries');

	$filters = is_array($filters) ? $filters : [];
	$enabled = [];
	$valid   = [];
	$invalid = [];

	foreach ($filters as $filter) {
		$errors = flowview_filter_ip_errors($filter);

		if ($errors) {
			$invalid[] = flowview_dashboard_admin_link((string) ($filter['name'] ?? $filter['id']), 'flowview_filters.php?action=edit&id=' . (int) $filter['id']) . ': ' . html_escape(implode(', ', $errors))
				. (($filter['enabled'] ?? 'on') == 'on' ? '' : ' (' . html_escape(__('Disabled', 'flowview')) . ')');
		}

		if (($filter['enabled'] ?? 'on') == 'on') {
			$enabled[] = (int) $filter['id'];

			if (!$errors) {
				$valid[] = (int) $filter['id'];
			}
		}
	}

	$tiles = [
		['value' => flowview_dashboard_num(cacti_sizeof($filters)), 'label' => __('Filters', 'flowview'), 'href' => flowview_dashboard_tile_href('flowview_filters.php', ['status' => -1]), 'title' => __('List all the Filters', 'flowview')],
		['value' => flowview_dashboard_num(cacti_sizeof($enabled)), 'label' => __('Enabled', 'flowview'), 'href' => flowview_dashboard_tile_href('flowview_filters.php', ['status' => 1]), 'title' => __('List the enabled Filters', 'flowview')],
	];

	$pairs = [];

	if (flowview_dashboard_has_table('plugin_flowview_schedules')) {
		$schedules = flowview_db_fetch_row("SELECT COUNT(*) AS total, SUM(enabled = 'on') AS enabled
			FROM plugin_flowview_schedules");

		$tiles[] = ['value' => (int) ($schedules['enabled'] ?? 0) . ' / ' . (int) ($schedules['total'] ?? 0), 'label' => __('Scheduled Reports', 'flowview'), 'href' => flowview_dashboard_tile_href('flowview_schedules.php'), 'title' => __('List all the Scheduled Reports', 'flowview')];

		$last = flowview_db_fetch_row('SELECT s.title, s.lastsent, q.name
			FROM plugin_flowview_schedules AS s
			LEFT JOIN plugin_flowview_queries AS q
			ON q.id = s.query_id
			WHERE s.lastsent > 0
			ORDER BY s.lastsent DESC
			LIMIT 1');

		$pairs[__('Last Report Sent', 'flowview')] = cacti_sizeof($last) ? html_escape($last['title'] . ' (' . ($last['name'] ?? '') . '), ' . flowview_dashboard_age((int) $last['lastsent'], time())) : html_escape(__('Never', 'flowview'));
	}

	$state = cacti_sizeof($filters) ? 'up' : 'none';

	if (flowview_dashboard_has_table('parallel_database_query_shard_cache')) {
		// kept for the Filters it was worked out for, so adding or removing one works it out again
		$counts = flowview_dashboard_cached('materialization', fn () => ['ids' => $valid, 'counts' => flowview_dashboard_materialization($valid)], fn ($kept) => ($kept['ids'] ?? null) === $valid)['counts'];
		$state  = $counts['required'] + $counts['failed'] > 0 ? 'warn' : $state;

		$pairs[__('Materialization', 'flowview')] = flowview_dashboard_pill(__('Up to date: %d', $counts['current'], 'flowview'), 'up') . ' '
			. flowview_dashboard_pill(__('Queued: %d', $counts['queued'], 'flowview'), $counts['queued'] ? 'warn' : 'none') . ' '
			. flowview_dashboard_pill(__('Running: %d', $counts['running'], 'flowview'), $counts['running'] ? 'warn' : 'none') . ' '
			. flowview_dashboard_pill(__('Failed: %d', $counts['failed'], 'flowview'), $counts['failed'] ? 'down' : 'none') . ' '
			. flowview_dashboard_pill(__('Required: %d', $counts['required'], 'flowview'), $counts['required'] ? 'down' : 'none');
	}

	if ($invalid) {
		$state = 'warn';

		$pairs[__('Invalid IP filters', 'flowview')] = implode('<br>', $invalid);
	}

	$pairs[__('Manage', 'flowview')] = flowview_dashboard_admin_link(__('Filters', 'flowview'), 'flowview_filters.php');

	return ['state' => $state, 'body' => flowview_dashboard_fit([
		flowview_dashboard_part(flowview_dashboard_tiles($tiles), flowview_dashboard_tile_lines(cacti_sizeof($tiles), $fit), cacti_sizeof($tiles), 1),
		flowview_dashboard_rows_part($pairs, fn (array $shown) => flowview_dashboard_kv($shown)),
	], $fit)];
}

/**
 * Load the field lists that tell which template fields FlowView supports,
 * when this request has not loaded them yet.
 *
 * @return void
 */
function flowview_dashboard_field_arrays(): void {
	global $config, $flow_fieldids, $flow_fieldids_nat, $flow_fieldids_app;

	if (!isset($flow_fieldids)) {
		require($config['base_path'] . '/plugins/flowview/includes/arrays.php');
	}
}

/**
 * The fields of a template, for its details.
 *
 * @param string $spec The column_spec of the template
 *
 * @return string
 */
function flowview_dashboard_template_fields(string $spec): string {
	$fields = json_decode($spec, true);
	$rows   = [];

	foreach (is_array($fields) ? $fields : [] as $field) {
		$key = $field['key'] ?? (int) ($field['field_id'] ?? 0);

		$rows[] = [
			html_escape((string) ($field['name'] ?? '')),
			get_colored_field_column($key),
			html_escape((string) ($field['field_id'] ?? $key)),
			html_escape((string) ($field['enterprise_number'] ?? 0)),
			html_escape((string) ($field['length'] ?? '')),
		];
	}

	return flowview_dashboard_table([__('Name', 'flowview'), __('Supported', 'flowview'), '>' . __('Field ID', 'flowview'), '>' . __('Enterprise', 'flowview'), '>' . __('Length', 'flowview')], $rows, __('No fields', 'flowview'));
}

/**
 * The status of a template: whether FlowView stores the records of a data
 * template, or learns from an options template (application names, sampling
 * or interface names).  An options template it does not use is no problem.
 *
 * @param bool $options   Whether it is an options template
 * @param bool $supported Whether it is supported
 *
 * @return string
 */
function flowview_dashboard_template_status(bool $options, bool $supported): string {
	if ($options) {
		return $supported ? flowview_dashboard_pill(__('Learned', 'flowview'), 'up') : flowview_dashboard_pill(__('Not Used', 'flowview'), 'none');
	}

	return $supported ? flowview_dashboard_pill(__('Supported', 'flowview'), 'up') : flowview_dashboard_pill(__('Not Supported', 'flowview'), 'warn');
}

/**
 * The most templates the Templates card lists.
 *
 * @return int
 */
function flowview_dashboard_template_rows(): int {
	return (int) ($GLOBALS['flowview_dashboard_template_rows'] ?? 200);
}

/**
 * The Templates card: the templates each exporter sent, with their fields.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_templates(bool $expanded, ?array $fit = null): array {
	if (!flowview_dashboard_has_table('plugin_flowview_device_templates')) {
		return flowview_dashboard_unavailable(__('Template information', 'flowview'));
	}

	$columns = ['device_id', 'ex_addr', 'template_id', 'supported', 'column_spec', 'UNIX_TIMESTAMP(last_updated) AS last_updated'];
	$order   = ['ex_addr', 'template_id'];

	foreach (['has_app', 'domain_id', 'options'] as $column) {
		if (flowview_db_column_exists('plugin_flowview_device_templates', $column, false)) {
			$columns[] = $column;
		}
	}

	if (in_array('domain_id', $columns, true)) {
		$order = ['ex_addr', 'domain_id', 'template_id'];
	}

	$limit     = flowview_dashboard_template_rows();
	$templates = flowview_db_fetch_assoc('SELECT ' . implode(', ', $columns) . '
		FROM plugin_flowview_device_templates
		ORDER BY ' . implode(', ', $order) . '
		LIMIT ' . $limit);
	$templates = is_array($templates) ? $templates : [];
	$more      = '';
	$unlisted  = 0;

	flowview_dashboard_field_arrays();

	$now  = time();
	$rows = [];
	$sevs = [];

	foreach ($templates as $template) {
		$options   = !empty($template['options']);
		$supported = $options || !empty($template['supported']);
		$fields    = json_decode((string) $template['column_spec'], true);
		$sevs[]    = $supported ? 'up' : 'warn';

		$rows[] = [
			html_escape($template['ex_addr']),
			html_escape($options ? __('Options', 'flowview') : __('Data', 'flowview')),
			flowview_dashboard_template_status($options, !empty($template['supported'])),
			isset($template['has_app']) ? html_escape($template['has_app'] ? __('Yes', 'flowview') : __('No', 'flowview')) : '-',
			isset($template['domain_id']) ? flowview_dashboard_num((int) $template['domain_id']) : '-',
			flowview_dashboard_num((int) $template['template_id']),
			'<details><summary>' . flowview_dashboard_num(is_array($fields) ? cacti_sizeof($fields) : 0) . '</summary>' . flowview_dashboard_template_fields((string) $template['column_spec']) . '</details>',
			html_escape(flowview_dashboard_age((int) $template['last_updated'], $now)),
		];
	}

	// only the first rows are listed, but every template counts towards the state
	if (cacti_sizeof($templates) >= $limit) {
		$all = flowview_db_fetch_row('SELECT COUNT(*) AS total, SUM(supported = 0' . (in_array('options', $columns, true) ? ' AND options = 0' : '') . ') AS unsupported
			FROM plugin_flowview_device_templates');

		if (!empty($all['unsupported'])) {
			$sevs[] = 'warn';
		}

		$unlisted = max(0, (int) ($all['total'] ?? $limit) - cacti_sizeof($templates));

		$more = '<p class="fvDashNote">' . __esc('Showing the first %s of %s templates.  The Templates tab of each Listener lists them all.', number_format($limit), number_format((int) ($all['total'] ?? $limit)), 'flowview') . '</p>';
	}

	return [
		'state' => flowview_dashboard_worst($sevs),
		// a panel says how many templates it leaves out in its "+N more" line instead
		'body'  => ($fit === null ? $more : '') . flowview_dashboard_fit([flowview_dashboard_table_part(
			[__('Exporter', 'flowview'), __('Type', 'flowview'), __('Supported', 'flowview'), __('Application', 'flowview'), '>' . __('Domain', 'flowview'), '>' . __('Template', 'flowview'), '>' . __('Fields', 'flowview'), '>' . __('Updated', 'flowview')],
			$rows,
			__('No templates have been received yet.', 'flowview')
		)], $fit === null ? null : $fit + ['hidden' => $unlisted]),
	];
}

/**
 * The sampling and interface names each exporter told about in its options
 * records, by exporter.
 *
 * @param array<mixed> $sampling   Rows of plugin_flowview_exporter_sampling
 * @param array<mixed> $interfaces Interface counts of plugin_flowview_exporter_interfaces
 *
 * @return array<mixed>
 */
function flowview_dashboard_options_rows(array $sampling, array $interfaces): array {
	$rows = [];

	foreach (array_merge($sampling, $interfaces) as $row) {
		$key = $row['device_id'] . '|' . $row['ex_addr'];

		$rows[$key] ??= ['ex_addr' => (string) $row['ex_addr'], 'sampling' => [], 'interfaces' => 0, 'last_seen' => 0];

		if (isset($row['sampling_interval'])) {
			$algorithm = match ((int) $row['sampling_algorithm']) {
				1       => ' ' . __('deterministic', 'flowview'),
				2       => ' ' . __('random', 'flowview'),
				default => '',
			};

			$rows[$key]['sampling'][] = '1:' . (int) $row['sampling_interval'] . $algorithm;
		} else {
			$rows[$key]['interfaces'] = (int) $row['interfaces'];
		}

		$rows[$key]['last_seen'] = max($rows[$key]['last_seen'], (int) $row['last_seen']);
	}

	return array_values($rows);
}

/**
 * The Exporter Options card.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_options(bool $expanded, ?array $fit = null): array {
	$has_sampling   = flowview_dashboard_has_table('plugin_flowview_exporter_sampling');
	$has_interfaces = flowview_dashboard_has_table('plugin_flowview_exporter_interfaces');

	if (!$has_sampling && !$has_interfaces) {
		return flowview_dashboard_unavailable(__('Exporter options information', 'flowview'));
	}

	$sampling   = [];
	$interfaces = [];

	if ($has_sampling) {
		$sampling = flowview_db_fetch_assoc('SELECT device_id, ex_addr, sampling_interval, sampling_algorithm, UNIX_TIMESTAMP(last_seen) AS last_seen
			FROM plugin_flowview_exporter_sampling
			ORDER BY ex_addr, domain_id, selector_id');
	}

	if ($has_interfaces) {
		$interfaces = flowview_db_fetch_assoc('SELECT device_id, ex_addr, COUNT(*) AS interfaces, MAX(UNIX_TIMESTAMP(last_seen)) AS last_seen
			FROM plugin_flowview_exporter_interfaces
			GROUP BY device_id, ex_addr');
	}

	$now  = time();
	$rows = [];

	foreach (flowview_dashboard_options_rows(is_array($sampling) ? $sampling : [], is_array($interfaces) ? $interfaces : []) as $row) {
		$rows[] = [
			html_escape($row['ex_addr']),
			cacti_sizeof($row['sampling']) ? html_escape(implode(', ', array_unique($row['sampling']))) : html_escape(__('Unsampled', 'flowview')),
			flowview_dashboard_num($row['interfaces']),
			html_escape(flowview_dashboard_age($row['last_seen'], $now)),
		];
	}

	return [
		'state' => 'none',
		'body'  => flowview_dashboard_fit([flowview_dashboard_table_part([__('Exporter', 'flowview'), __('Sampling', 'flowview'), '>' . __('Interface Names', 'flowview'), '>' . __('Last Seen', 'flowview')], $rows, __('No exporter options have been learned yet.', 'flowview'))], $fit),
	];
}

// ---- the Internet Routing Registry cards ----

/**
 * The last check and import of each registry FlowView imports, read once
 * per request, with the registries never checked yet as null.
 *
 * @return array<string, array<string, mixed>|null>|null By registry, or null when the table is not there
 */
function flowview_dashboard_irr_imports(): ?array {
	if (!array_key_exists('irr_imports', $GLOBALS['flowview_dashboard_cache'] ?? [])) {
		$imports = null;

		if (flowview_dashboard_has_table('plugin_flowview_irr_imports')) {
			$rows = flowview_db_fetch_assoc('SELECT *
				FROM plugin_flowview_irr_imports', false);

			if (is_array($rows)) {
				$rows    = array_column($rows, null, 'source');
				$imports = [];

				foreach (array_keys(flowview_irr_databases()) as $source) {
					$imports[$source] = $rows[$source] ?? null;
				}

				ksort($imports);
			}
		}

		$GLOBALS['flowview_dashboard_cache']['irr_imports'] = $imports;
	}

	return $GLOBALS['flowview_dashboard_cache']['irr_imports'];
}

/**
 * The status of a registry: its label, severity and what it means.
 *
 * @param array<string, mixed>|null $import Its row of plugin_flowview_irr_imports, null when it was never checked
 * @param int                       $now
 *
 * @return array{0: string, 1: string, 2: string}
 */
function flowview_dashboard_irr_status(?array $import, int $now): array {
	if ($import === null) {
		return [__('Not Checked', 'flowview'), 'none', __('This registry has not been checked since FlowView began keeping its imports.', 'flowview')];
	}

	$message = (string) $import['message'];

	switch ($import['status']) {
		case 'unreachable':
			return [__('Unreachable', 'flowview'), 'down', __('Its Serial could not be read, so its records are those of its last import: %s', $message, 'flowview')];
		case 'failed':
			return [__('Failed', 'flowview'), 'down', __('Its last import failed, so its records are those of the import before: %s', $message, 'flowview')];
		case 'counted':
			return [__('Counted', 'flowview'), 'none', __('Its records were counted by the upgrade; its next check tells whether they are current.', 'flowview')];
	}

	$days = intdiv(max(0, $now - (int) $import['last_current']), 86400);

	if ($days >= FLOWVIEW_DASHBOARD_IRR_STALE_DAYS) {
		return [__('Stale', 'flowview'), 'warn', __('It has not been confirmed current for %d days.', $days, 'flowview')];
	}

	if ($import['status'] == 'unchanged') {
		return [__('Current', 'flowview'), 'up', __('Its Serial has not changed since its last import.', 'flowview')];
	}

	return [__('Imported', 'flowview'), 'up', __('Its last change was imported.', 'flowview')];
}

/**
 * A length of time in seconds, in the largest unit it fills.
 *
 * @param float $seconds
 *
 * @return string
 */
function flowview_dashboard_duration(float $seconds): string {
	if ($seconds < 60) {
		return __('%s sec', flowview_dashboard_num($seconds, $seconds < 10 ? 1 : 0), 'flowview');
	}

	if ($seconds < 3600) {
		return __('%s min', flowview_dashboard_num($seconds / 60, 1), 'flowview');
	}

	return __('%s hours', flowview_dashboard_num($seconds / 3600, 1), 'flowview');
}

/**
 * A card saying the registries are not imported, or not yet.
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_irr_off(): array {
	if (read_config_option('flowview_download_irr') != 'on') {
		return ['state' => 'none', 'body' => flowview_dashboard_empty(__('The Internet Routing Registries are not downloaded.  Turn on Download IRR Databases in the FlowView settings, or load them with cli/load_irrdb.php.', 'flowview'))];
	}

	return flowview_dashboard_unavailable(__('Registry import information', 'flowview'));
}

/**
 * The IRR Collection card: the last check and import of each registry.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_irr_collection(bool $expanded, ?array $fit = null): array {
	$imports = flowview_dashboard_irr_imports();

	if ($imports === null || !cacti_sizeof(array_filter($imports))) {
		return flowview_dashboard_irr_off();
	}

	$now      = time();
	$rows     = [];
	$counts   = ['up' => 0, 'warn' => 0, 'down' => 0];
	$records  = 0;
	$order    = ['down' => 0, 'warn' => 1, 'none' => 2, 'up' => 3];
	$severity = [];

	foreach ($imports as $source => $import) {
		[$label, $state, $title] = flowview_dashboard_irr_status($import, $now);

		$severity[] = $state;
		$records   += (int) ($import['records'] ?? 0);

		if (isset($counts[$state])) {
			$counts[$state]++;
		}

		$imported = $import !== null && (int) $import['last_import'] > 0;

		$rows[] = [
			'order' => $order[$state] . strtoupper($source),
			'cells' => [
				html_escape(strtoupper($source)),
				'<span title="' . html_escape($title) . '">' . flowview_dashboard_pill($label, $state) . '</span>',
				html_escape((string) ($import['serial'] ?? '')),
				html_escape($import === null ? '-' : flowview_dashboard_age((int) $import['last_check'], $now)),
				html_escape($imported ? flowview_dashboard_age((int) $import['last_import'], $now) : '-'),
				html_escape($imported ? flowview_dashboard_duration((float) $import['duration']) : '-'),
				flowview_dashboard_num((int) ($import['records'] ?? 0)),
				$imported ? html_escape('+' . flowview_dashboard_num((int) $import['new_records']) . ' / ' . flowview_dashboard_num((int) $import['updated']) . ' / -' . flowview_dashboard_num((int) $import['removed'])) : '-',
			],
		];
	}

	usort($rows, fn ($a, $b) => strcmp($a['order'], $b['order']));

	$tiles = [
		['value' => flowview_dashboard_num(cacti_sizeof($imports)), 'label' => __('Registries', 'flowview')],
		['value' => flowview_dashboard_num($counts['up']), 'label' => __('Current', 'flowview'), 'severity' => $counts['up'] ? 'up' : 'none'],
		['value' => flowview_dashboard_num($counts['down']), 'label' => __('Failing', 'flowview'), 'severity' => $counts['down'] ? 'down' : 'none'],
		['value' => flowview_dashboard_num($counts['warn']), 'label' => __('Stale', 'flowview'), 'severity' => $counts['warn'] ? 'warn' : 'none', 'title' => __('Not confirmed current for %d days or more', FLOWVIEW_DASHBOARD_IRR_STALE_DAYS, 'flowview')],
		['value' => flowview_dashboard_num($records), 'label' => __('Records', 'flowview')],
	];

	$parts = [flowview_dashboard_part(flowview_dashboard_tiles($tiles), flowview_dashboard_tile_lines(cacti_sizeof($tiles), $fit), cacti_sizeof($tiles), 1)];
	$state = flowview_dashboard_worst($severity);

	if (read_config_option('flowview_download_irr') != 'on') {
		$note    = '<p class="fvDashNote">' . __esc('Download IRR Databases is off, so the registries are only loaded by cli/load_irrdb.php.', 'flowview') . '</p>';
		$parts[] = flowview_dashboard_part($note, flowview_dashboard_text_lines($note));
		$state   = 'none';
	}

	$parts[] = flowview_dashboard_table_part(
		[__('Registry', 'flowview'), __('Status', 'flowview'), '>' . __('Serial', 'flowview'), '>' . __('Checked', 'flowview'), '>' . __('Imported', 'flowview'), '>' . __('Took', 'flowview'), '>' . __('Records', 'flowview'), '>' . __('New / Updated / Removed', 'flowview')],
		array_column($rows, 'cells'),
		__('No registries are imported.', 'flowview')
	);

	return ['state' => $state, 'body' => flowview_dashboard_fit($parts, $fit)];
}

/**
 * The IRR Data Quality card: the records without a date, the values the
 * database cut short and the attributes without a column, as the last import
 * of each registry found them.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_irr_quality(bool $expanded, ?array $fit = null): array {
	$imports = array_filter(flowview_dashboard_irr_imports() ?? [], fn ($import) => $import !== null && (int) $import['records'] > 0);

	if (!cacti_sizeof($imports)) {
		return flowview_dashboard_irr_off();
	}

	$totals     = ['records' => 0, 'undated' => 0, 'too_long' => 0, 'unknown' => 0];
	$unmeasured = 0;
	$rows       = [];

	foreach ($imports as $source => $import) {
		$records  = (int) $import['records'];
		$measured = $import['too_long'] !== null;

		$totals['records']  += $records;
		$totals['undated']  += (int) $import['undated'];
		$totals['too_long'] += (int) $import['too_long'];
		$totals['unknown']  += (int) $import['unknown'];
		$unmeasured         += $measured ? 0 : 1;

		$rows[] = [
			'rank'  => [(int) $import['too_long'], (int) $import['undated'] / $records],
			'cells' => [
				html_escape(strtoupper($source)),
				flowview_dashboard_num($records),
				flowview_dashboard_num((int) $import['undated']),
				html_escape(flowview_dashboard_num((int) $import['undated'] / $records * 100, 1) . '%'),
				$measured ? (string) ((int) $import['too_long'] > 0 ? flowview_dashboard_pill(flowview_dashboard_num((int) $import['too_long']), 'warn') : flowview_dashboard_num(0)) : '-',
				$measured ? flowview_dashboard_num((int) $import['unknown']) : '-',
			],
		];
	}

	usort($rows, fn ($a, $b) => $b['rank'] <=> $a['rank']);

	$tiles = [
		['value' => flowview_dashboard_num($totals['undated'] / max(1, $totals['records']) * 100, 1) . '%', 'label' => __('Undated', 'flowview'), 'title' => __('%s records have no date of their last change, in their last-modified or changed attributes', flowview_dashboard_num($totals['undated']), 'flowview')],
		['value' => flowview_dashboard_num($totals['too_long']), 'label' => __('Values Cut Short', 'flowview'), 'severity' => $totals['too_long'] ? 'warn' : 'none', 'title' => __('Values longer than their column, which the database cut short; the Cacti log names the columns', 'flowview')],
		['value' => flowview_dashboard_num($totals['unknown']), 'label' => __('Not Stored', 'flowview'), 'title' => __('Values of attributes the registry tables have no column for; the Cacti log names the attributes', 'flowview')],
		['value' => flowview_dashboard_num($unmeasured), 'label' => __('Not Measured', 'flowview'), 'title' => __('Registries whose records were counted by the upgrade, and are measured by their next import', 'flowview')],
	];

	return [
		'state' => $totals['too_long'] ? 'warn' : 'up',
		'body'  => flowview_dashboard_fit([
			flowview_dashboard_part(flowview_dashboard_tiles($tiles), flowview_dashboard_tile_lines(cacti_sizeof($tiles), $fit), cacti_sizeof($tiles), 1),
			flowview_dashboard_table_part([__('Registry', 'flowview'), '>' . __('Records', 'flowview'), '>' . __('Undated', 'flowview'), '>' . '%', '>' . __('Cut Short', 'flowview'), '>' . __('Not Stored', 'flowview')], array_column($rows, 'cells'), __('No registries are imported.', 'flowview')),
		], $fit),
	];
}

/**
 * The IRR Size by Registry card: the records of each registry and the space
 * they take, which is each table's size shared out by the registry's part of
 * its records, and the records and size of each kind of object.
 *
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}
 */
function flowview_dashboard_card_irr_size(bool $expanded, ?array $fit = null): array {
	$imports = array_filter(flowview_dashboard_irr_imports() ?? [], fn ($import) => $import !== null && (int) $import['records'] > 0);
	$tables  = flowview_dashboard_tables();

	if ($tables === null) {
		return flowview_dashboard_unavailable(__('Table information', 'flowview'));
	}

	if (!cacti_sizeof($imports)) {
		return flowview_dashboard_irr_off();
	}

	$counts = [];

	foreach ($imports as $source => $import) {
		foreach (json_decode((string) $import['tables'], true) ?: [] as $table => $records) {
			$counts[(string) $table][$source] = (int) $records;
		}
	}

	$sources = array_fill_keys(array_keys($imports), 0.0);
	$types   = [];
	$total   = 0.0;

	foreach (array_keys(flowview_irr_tables()) as $table) {
		$info    = $tables["plugin_flowview_irr_$table"] ?? null;
		$size    = $info === null ? 0.0 : (float) $info['data_length'] + (float) $info['index_length'];
		$records = array_sum($counts[$table] ?? []);
		$total  += $size;

		foreach ($counts[$table] ?? [] as $source => $count) {
			$sources[$source] += $records > 0 ? $size * $count / $records : 0.0;
		}

		if ($size > 0 || $records > 0) {
			$types[] = ['name' => str_replace('_', '-', $table), 'records' => $records ?: (int) ($info['rows'] ?? 0), 'size' => $size];
		}
	}

	arsort($sources);
	usort($types, fn ($a, $b) => $b['size'] <=> $a['size']);

	$dist = [];

	foreach ($sources as $source => $size) {
		$dist[] = ['label' => strtoupper($source) . ' (' . flowview_dashboard_num((int) $imports[$source]['records']) . ')', 'value' => $size, 'display' => flowview_dashboard_bytes($size)];
	}

	$rows = [];

	foreach ($types as $type) {
		$rows[] = [html_escape($type['name']), flowview_dashboard_num($type['records']), html_escape(flowview_dashboard_bytes($type['size']))];
	}

	$tiles = [
		['value' => flowview_dashboard_bytes($total), 'label' => __('Registry Tables', 'flowview')],
		['value' => flowview_dashboard_num(array_sum(array_column($imports, 'records'))), 'label' => __('Records', 'flowview')],
	];

	return [
		'state' => 'none',
		'body'  => flowview_dashboard_fit([
			flowview_dashboard_part(flowview_dashboard_tiles($tiles), flowview_dashboard_tile_lines(cacti_sizeof($tiles), $fit), cacti_sizeof($tiles), 2),
			flowview_dashboard_rows_part($dist, fn (array $shown) => flowview_dashboard_dist($shown)),
			flowview_dashboard_table_part([__('Object Type', 'flowview'), '>' . __('Records', 'flowview'), '>' . __('Size', 'flowview')], $rows, __('There are no registry tables yet.', 'flowview'), 1),
		], $fit),
	];
}

/* ---- registry, chrome and layout ---- */

/**
 * The card registry: title, column span (out of 8) and whether the card
 * clips with a "show more" control, in the default order: full width cards
 * on what is collected, then the half width ones in pairs, so every row is
 * filled.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function flowview_dashboard_card_meta(): array {
	return [
		'events'         => ['title' => __('Events', 'flowview'),                  'span' => 8, 'expandable' => true],
		'listeners'      => ['title' => __('Collection / Listeners', 'flowview'),  'span' => 8, 'expandable' => true],
		'streams'        => ['title' => __('Exporters', 'flowview'),               'span' => 8, 'expandable' => true],
		'rates'          => ['title' => __('Data Rates', 'flowview'),              'span' => 4, 'expandable' => false],
		'storage'        => ['title' => __('Database Storage', 'flowview'),        'span' => 4, 'expandable' => false],
		'partitions'     => ['title' => __('Raw Partitions', 'flowview'),          'span' => 4, 'expandable' => true],
		'tables'         => ['title' => __('Table Sizes', 'flowview'),             'span' => 4, 'expandable' => true],
		'filters'        => ['title' => __('Filters', 'flowview'),                 'span' => 4, 'expandable' => false],
		'options'        => ['title' => __('Exporter Options', 'flowview'),        'span' => 4, 'expandable' => true],
		'templates'      => ['title' => __('Templates', 'flowview'),               'span' => 8, 'expandable' => true],
		'irr_collection' => ['title' => __('IRR Collection', 'flowview'),          'span' => 8, 'expandable' => true],
		'irr_quality'    => ['title' => __('IRR Data Quality', 'flowview'),        'span' => 4, 'expandable' => true],
		'irr_size'       => ['title' => __('IRR Size by Registry', 'flowview'),    'span' => 4, 'expandable' => true],
	];
}

/**
 * The card keys, in the default order.
 *
 * @return string[]
 */
function flowview_dashboard_available_cards(): array {
	return array_keys(flowview_dashboard_card_meta());
}

/**
 * Render the shared card chrome around a body: the drag handle, the title,
 * the tools and the severity accent, the .cc* contract of js/cards.js.
 *
 * @param string $key        The card identifier
 * @param string $title      The card title
 * @param int    $span       The column span (out of 8)
 * @param bool   $expandable Whether the card clips with a "show more" control
 * @param bool   $expanded   Whether it opens expanded
 * @param string $state      Header severity accent (up, warn, down or none)
 * @param string $body       The card body HTML
 *
 * @return string
 */
function flowview_dashboard_card_chrome(string $key, string $title, int $span, bool $expandable, bool $expanded, string $state, string $body): string {
	$tools = '';

	if ($expandable) {
		$tools .= '<button type="button" class="ccTool" data-tool="expand" aria-label="' . __esc('Show more', 'flowview') . '" title="' . __esc('Show more', 'flowview') . '"><i class="fas fa-chevron-down" aria-hidden="true"></i></button>';
		$tools .= '<button type="button" class="ccTool" data-tool="collapse" aria-label="' . __esc('Show less', 'flowview') . '" title="' . __esc('Show less', 'flowview') . '"><i class="fas fa-chevron-up" aria-hidden="true"></i></button>';
	}

	$tools .= '<button type="button" class="ccTool" data-tool="maximize" aria-label="' . __esc('Open in a dialog', 'flowview') . '" title="' . __esc('Open in a dialog', 'flowview') . '"><i class="fas fa-window-maximize" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="refresh" aria-label="' . __esc('Refresh', 'flowview') . '" title="' . __esc('Refresh', 'flowview') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="remove" aria-label="' . __esc('Remove from page', 'flowview') . '" title="' . __esc('Remove from page', 'flowview') . '"><i class="fas fa-times" aria-hidden="true"></i></button>';

	$classes = 'ccCard ccW' . $span . ($expandable ? ' ccCardExpandable' : '') . ($expanded ? ' ccCardExpanded' : '');

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . flowview_dashboard_severity($state) . '"'
		. ($expandable ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'flowview') . '"><i class="fas fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle">' . html_escape($title) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">' . $body . '</div>'
		. ($expandable ? '<button type="button" class="ccTool fvDashMore" data-tool="expand">' . __esc('Show more', 'flowview') . ' <i class="fas fa-chevron-down" aria-hidden="true"></i></button>' : '')
		. '</section>';
}

/**
 * Work out a card: its severity and its body, without the chrome.
 *
 * @param string                  $key
 * @param bool                    $expanded
 * @param array<string, int>|null $fit      The lines to fit the body in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}|null null for an unknown key
 */
function flowview_dashboard_card_body(string $key, bool $expanded = false, ?array $fit = null): ?array {
	if (!in_array($key, flowview_dashboard_available_cards(), true)) {
		return null;
	}

	return call_user_func('flowview_dashboard_card_' . $key, $expanded, $fit);
}

/**
 * Render a complete card.
 *
 * @param string $key
 * @param bool   $expanded
 *
 * @return string The card HTML, or '' for an unknown key
 */
function flowview_dashboard_render_card(string $key, bool $expanded = false): string {
	$meta = flowview_dashboard_card_meta();
	$card = flowview_dashboard_card_body($key, $expanded);

	if ($card === null) {
		return '';
	}

	return flowview_dashboard_card_chrome($key, $meta[$key]['title'], $meta[$key]['span'], $meta[$key]['expandable'], $expanded, $card['state'], $card['body']);
}

/**
 * Keep the known cards of a layout, each once, and their expanded state.
 *
 * @param mixed $layout The decoded layout
 *
 * @return array{order: string[], expanded: array<string, bool>}|null null when it is not a layout
 */
function flowview_dashboard_layout_normalize(mixed $layout): ?array {
	if (!is_array($layout) || !isset($layout['order']) || !is_array($layout['order'])) {
		return null;
	}

	$available = flowview_dashboard_available_cards();
	$order     = [];
	$expanded  = [];

	foreach ($layout['order'] as $key) {
		if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	foreach (is_array($layout['expanded'] ?? null) ? $layout['expanded'] : [] as $key => $on) {
		if ($on && is_string($key) && in_array($key, $available, true)) {
			$expanded[$key] = true;
		}
	}

	return ['order' => $order, 'expanded' => $expanded];
}

/**
 * The current user's layout.  Without a saved one every card shows, in the
 * default order.  A card added to FlowView since the layout was saved shows
 * first, once, so it is seen; a layout saved before the cards it knew were
 * kept knew every card but the Events card.
 *
 * @return array{order: string[], expanded: array<string, bool>}
 */
function flowview_dashboard_layout(): array {
	$saved  = json_decode((string) read_user_setting('flowview_dashboard_layout', '', true), true);
	$layout = flowview_dashboard_layout_normalize($saved);

	if ($layout === null) {
		return ['order' => flowview_dashboard_available_cards(), 'expanded' => []];
	}

	$available = flowview_dashboard_available_cards();
	$known     = is_array($saved['known'] ?? null) ? $saved['known'] : array_diff($available, ['events']);
	$added     = array_values(array_diff($available, $known, $layout['order']));

	$layout['order'] = array_merge($added, $layout['order']);

	return $layout;
}

/**
 * Whether a request may change something: a POST with a valid CSRF token.
 *
 * @return bool
 */
function flowview_dashboard_valid_post(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && function_exists('csrf_check') && csrf_check(false);
}

/**
 * AJAX: save the posted layout for the current user, kept to the known cards.
 *
 * @return string A JSON status document
 */
function flowview_dashboard_layout_save(): string {
	if (!flowview_dashboard_valid_post()) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'flowview')]);
	}

	$posted = isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '';

	if (strlen($posted) > FLOWVIEW_DASHBOARD_LAYOUT_MAX) {
		return (string) json_encode(['error' => __('The layout is too large to save.', 'flowview')]);
	}

	$layout = flowview_dashboard_layout_normalize(json_decode($posted, true)) ?? ['order' => [], 'expanded' => []];

	// the cards there were, so a card added later is shown once, see flowview_dashboard_layout()
	$layout['known'] = flowview_dashboard_available_cards();

	set_user_setting('flowview_dashboard_layout', json_encode($layout));

	return (string) json_encode(['ok' => true]);
}

/**
 * The refresh intervals offered, in seconds, with their names.
 *
 * @return array<int, string>
 */
function flowview_dashboard_refresh_intervals(): array {
	global $page_refresh_interval;

	if (is_array($page_refresh_interval) && cacti_sizeof($page_refresh_interval)) {
		return $page_refresh_interval;
	}

	return [30 => __('30 Seconds', 'flowview'), 60 => __('1 Minute', 'flowview'), 300 => __('5 Minutes', 'flowview')];
}

/**
 * AJAX: save the posted auto-refresh interval for the current user, one that
 * is offered (0 is off).
 *
 * @return string A JSON status document
 */
function flowview_dashboard_refresh_save(): string {
	if (!flowview_dashboard_valid_post()) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'flowview')]);
	}

	$posted    = isset_request_var('refresh') ? (string) get_nfilter_request_var('refresh') : '';
	$allowed   = array_map('intval', array_keys(flowview_dashboard_refresh_intervals()));
	$allowed[] = 0;

	if (!preg_match('/^[0-9]+$/', $posted) || !in_array((int) $posted, $allowed, true)) {
		return (string) json_encode(['error' => __('Invalid refresh interval.', 'flowview')]);
	}

	set_user_setting('flowview_dashboard_refresh', (int) $posted);

	return (string) json_encode(['ok' => true]);
}

/**
 * AJAX: render one card, to add it from the catalogue or refresh it.
 *
 * @return string A JSON document with the card key and its HTML
 */
function flowview_dashboard_card_ajax(): string {
	if (!flowview_dashboard_valid_post()) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'flowview')]);
	}

	$key = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!in_array($key, flowview_dashboard_available_cards(), true)) {
		return (string) json_encode(['error' => __('Unknown card.', 'flowview')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';
	$start    = microtime(true);

	// a card refreshed by hand works out again what the poller kept for it
	$GLOBALS['flowview_dashboard_refresh'] = isset_request_var('refresh') && get_nfilter_request_var('refresh') === '1';

	$html = flowview_dashboard_render_card($key, $expanded);

	flowview_dashboard_time('total', $start);

	// where the time of the card went, shown under Timing in the browser's network tools
	if (!headers_sent()) {
		header('Server-Timing: ' . flowview_dashboard_server_timing());
	}

	return (string) json_encode(['card' => $key, 'html' => $html]);
}

/**
 * Count the time since a start against a part of rendering a card.
 *
 * @param string $part  A name as Server-Timing takes it, a token
 * @param float  $start From microtime(true)
 *
 * @return void
 */
function flowview_dashboard_time(string $part, float $start): void {
	$GLOBALS['flowview_dashboard_timing'][$part] = ($GLOBALS['flowview_dashboard_timing'][$part] ?? 0.0) + (microtime(true) - $start) * 1000;
}

/**
 * The parts timed of this request, as a Server-Timing header value.
 *
 * @return string
 */
function flowview_dashboard_server_timing(): string {
	$parts = [];

	foreach ($GLOBALS['flowview_dashboard_timing'] ?? [] as $part => $ms) {
		$parts[] = $part . ';dur=' . number_format($ms, 1, '.', '');
	}

	return implode(', ', $parts);
}

/**
 * Return the page timer Cacti's footer arms when no page refresh is set.
 *
 * @return array{seconds: int, page: string, logout: bool}
 */
function flowview_dashboard_core_timer(): array {
	global $config;

	// Mirrors include/global_session.php: remembered sessions, the guest user
	// and Basic authentication never time out, a console user's own auto
	// logout time applies, and otherwise the session lifetime.
	// flowviewDashGuardPageTimer() restores it once the Dashboard has left the
	// screen, so the Dashboard's refresh cannot outlive it.

	$never  = ['seconds' => 99999999, 'page' => '', 'logout' => false];
	$logout = $config['url_path'] . 'logout.php?action=timeout';

	if (read_config_option('auth_cache_enabled') == 'on' && !empty($_SESSION['cacti_remembers'])) {
		$timer = $never;
	} elseif (read_user_setting('user_auto_logout_time') > 0 && is_realm_allowed(8)) {
		$timer = ['seconds' => (int) read_user_setting('user_auto_logout_time'), 'page' => $logout, 'logout' => true];
	} else {
		$timer = ['seconds' => (int) ini_get('session.gc_maxlifetime'), 'page' => $logout, 'logout' => true];
	}

	$guest = isset($_SESSION['sess_user_id']) && $_SESSION['sess_user_id'] == read_config_option('guest_user');

	if ($guest || read_config_option('auth_method') == 2) {
		$timer = $never;
	}

	return $timer;
}

/**
 * Render the Dashboard: the toolbar, the cards of the user's layout, the
 * dialog the cards maximize into and the catalogue of cards to add.
 *
 * @return void
 */
function flowview_dashboard(): void {
	global $config;

	$current = (int) read_user_setting('flowview_dashboard_refresh', 0);
	$page    = $config['url_path'] . 'plugins/flowview/flowview.php?action=dashboard&header=false';
	$meta    = flowview_dashboard_card_meta();
	$layout  = flowview_dashboard_layout();
	$absent  = array_values(array_diff(flowview_dashboard_available_cards(), $layout['order']));

	// Cacti 1.2.32 and later ship the card API and load it with every page
	// @codeCoverageIgnoreStart
	if (!file_exists($config['base_path'] . '/include/css/cards.css')) {
		print get_md5_include_css('plugins/flowview/css/cards.css');
	}

	if (!file_exists($config['base_path'] . '/include/css/card-widgets.css')) {
		print get_md5_include_css('plugins/flowview/css/card-widgets.css');
	}

	if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
		print '<script type="text/javascript" ' . plugin_flowview_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/flowview/js/cards.js?v=' . filemtime($config['base_path'] . '/plugins/flowview/js/cards.js') . '"></script>';
	}
	// @codeCoverageIgnoreEnd

	print '<script type="text/javascript" ' . plugin_flowview_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/flowview/js/flowview_dashboard.js?v=' . filemtime($config['base_path'] . '/plugins/flowview/js/flowview_dashboard.js') . '"></script>';

	// the cards follow the theme through its stylesheet, loaded here as well, as a page reached through Cacti's ajax navigation keeps the head it had
	flowview_status_styles();

	// Cacti's footer turns this into the page timer globals, which outlive its
	// ajax navigation; flowviewDashGuardPageTimer() resets them once the
	// Dashboard has left the screen.
	if ($current > 0 && function_exists('set_page_refresh')) {
		set_page_refresh(['seconds' => $current, 'page' => $page, 'logout' => 'false']);
	}

	print '<div class="flowviewDash">';
	print '<div class="ccToolbar">';
	print '<label class="ccToolbarLabel" for="flowview_dashboard_add">' . __esc('Add card', 'flowview') . '</label>';
	print '<select id="flowview_dashboard_add" class="ccAdd"><option value="">' . __esc('Add a card…', 'flowview') . '</option>';

	foreach ($absent as $key) {
		print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
	}

	print '</select>';
	print '<div class="ccRefresh">';
	print '<label class="ccToolbarLabel" for="flowview_dashboard_refresh">' . __esc('Refresh', 'flowview') . '</label>';
	print '<select id="flowview_dashboard_refresh" class="ccRefreshInterval">';
	print '<option value="0"' . ($current == 0 ? ' selected' : '') . '>' . __esc('No Refresh', 'flowview') . '</option>';

	foreach (flowview_dashboard_refresh_intervals() as $seconds => $name) {
		if ((int) $seconds > 0) {
			print '<option value="' . (int) $seconds . '"' . ($current == $seconds ? ' selected' : '') . '>' . html_escape($name) . '</option>';
		}
	}

	print '</select>';
	print '<button type="button" id="flowview_dashboard_refresh_now" class="ccTool" aria-label="' . __esc('Refresh', 'flowview') . '" title="' . __esc('Refresh', 'flowview') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	print '</div>';
	print '<span class="flowviewDashSaveStatus" role="status" aria-live="polite" hidden></span>';
	print '</div>';

	print '<div id="flowview_dashboard" class="ccGrid" data-page="flowview.php" data-reload="flowview.php?action=dashboard" data-core-timer="' . html_escape((string) json_encode(flowview_dashboard_core_timer())) . '">';

	foreach ($layout['order'] as $key) {
		print flowview_dashboard_render_card($key, !empty($layout['expanded'][$key]));
	}

	print '</div>';
	print '</div>';
	print '<div id="flowview_dashboard_dialog" style="display:none"></div>';

	// JSON_HEX_* keeps a card title from breaking out of the inline script
	print '<script type="text/javascript" ' . plugin_flowview_csp_nonce() . '>var flowviewDashCatalog = ' . json_encode(array_map(fn ($card) => $card['title'], $meta), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; initFlowviewDashboard();</script>';
}
