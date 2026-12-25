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
 * Intropage integration: each card of the FlowView Dashboard is registered
 * as an Intropage panel through Intropage's registration API, when Intropage
 * is installed.  The panels are user panels: Intropage renders each for every
 * user who has it, from the same card functions the Dashboard uses, without the
 * card chrome, and only for a user with the NetFlow User realm.  Intropage loads only the
 * shared card stylesheet, so each panel links css/intropage.css, which styles
 * the FlowView tables and notes inside .flowviewPanel and nothing else.
 */

require_once(dirname(__DIR__) . '/setup.php');
require_once(__DIR__ . '/dashboard.php');

/* the most panel HTML Intropage can keep, as its data column is a TEXT */
if (!defined('FLOWVIEW_INTROPAGE_MAX_BYTES')) {
	define('FLOWVIEW_INTROPAGE_MAX_BYTES', 60000);
}

/* the most templates the Templates panel lists, as each holds its fields */
if (!defined('FLOWVIEW_INTROPAGE_TEMPLATE_ROWS')) {
	define('FLOWVIEW_INTROPAGE_TEMPLATE_ROWS', 25);
}

/**
 * The Intropage panel id of a Dashboard card.
 *
 * @param string $key The card key
 *
 * @return string
 */
function flowview_intropage_panel_id(string $key): string {
	return 'flowview_fleet_' . $key;
}

/**
 * The Dashboard card key of an Intropage panel id.
 *
 * @param string $panel_id
 *
 * @return string The card key, or '' when the panel is not one of FlowView's
 */
function flowview_intropage_card_key(string $panel_id): string {
	foreach (flowview_dashboard_available_cards() as $key) {
		if (flowview_intropage_panel_id($key) === $panel_id) {
			return $key;
		}
	}

	return '';
}

/**
 * The Intropage panel width of a card.  Intropage lays panels out on three
 * columns: a quarter-panel takes one, as every core panel does, and any other
 * width two.  Only the wide tables of the Listeners, Templates and IRR
 * Collection take two.
 *
 * @param string $key The card key
 *
 * @return string
 */
function flowview_intropage_width(string $key): string {
	return in_array($key, ['listeners', 'templates', 'irr_collection'], true) ? 'half-panel' : 'quarter-panel';
}

/**
 * What each panel shows.
 *
 * @return array<string, string>
 */
function flowview_intropage_descriptions(): array {
	return [
		'events'         => __('Gaps in the stored flows of the last day, newest first.', 'flowview'),
		'listeners'      => __('Each FlowView Listener with its collector, exporters and counters.', 'flowview'),
		'streams'        => __('The exporters sending flows, their rates and whether they are stale.', 'flowview'),
		'rates'          => __('The rates FlowView receives and stores flows at.', 'flowview'),
		'storage'        => __('The size of the FlowView database and the disk it is on.', 'flowview'),
		'partitions'     => __('The raw flow partitions, the largest of them and any gaps in the flows.', 'flowview'),
		'tables'         => __('The size of the FlowView tables by group, and the largest of them.', 'flowview'),
		'filters'        => __('The FlowView Filters and how far they are materialized.', 'flowview'),
		'options'        => __('The sampling and interface names each exporter has sent.', 'flowview'),
		'templates'      => __('The flow templates the exporters have sent, and whether they are supported.', 'flowview'),
		'irr_collection' => __('The last check and import of each Internet Routing Registry, and whether its records are current.', 'flowview'),
		'irr_quality'    => __('The registry records without a date, and the values cut short or not stored, by registry.', 'flowview'),
		'irr_size'       => __('The records and space of each Internet Routing Registry, and of each kind of object.', 'flowview'),
	];
}

/**
 * The Intropage panel definitions, one per Dashboard card available.  Each is of the
 * normal height, which a user can grow, and fits its card to it, see
 * flowview_intropage_lines().
 *
 * @return array<int, array<string, mixed>>
 */
function flowview_intropage_panels(): array {
	$descriptions = flowview_intropage_descriptions();
	$meta         = flowview_dashboard_card_meta();
	$panels       = [];

	// only the cards available now, so flowview_intropage_sync() unregisters a card that is not, such as the IRR cards while the registries are not downloaded
	foreach (flowview_dashboard_available_cards() as $key) {
		$panels[] = [
			'panel_id'     => flowview_intropage_panel_id($key),
			'plugin'       => 'flowview',
			'name'         => $meta[$key]['title'],
			'description'  => $descriptions[$key] ?? '',
			'class'        => 'flowview',
			'level'        => defined('PANEL_USER') ? PANEL_USER : 1,
			'width'        => flowview_intropage_width($key),
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'include_file' => 'plugins/flowview/includes/intropage.php',
			'update_func'  => 'flowview_intropage_update',
			'details_func' => '',
			'trends_func'  => '',
			'enabled'      => true,
			'request_vars' => [],
		];
	}

	return $panels;
}

/**
 * The FlowView version, part of the registration hash.
 *
 * @return string
 */
function flowview_intropage_version(): string {
	$info = plugin_flowview_version();

	return (string) ($info['version'] ?? '');
}

/**
 * Register the panels with Intropage, when it is installed.  Unless forced,
 * this does nothing while the definitions are those last registered and
 * Intropage still holds each of them, so it is cheap to call every poller run.
 * A panel this plugin registered before that is no longer defined is removed,
 * and one an administrator disabled in Intropage stays disabled.
 *
 * @param bool $force Register again even when nothing changed
 *
 * @return void
 */
function flowview_intropage_sync(bool $force = false): void {
	$available  = function_exists('intropage_register_panel');
	$panels     = flowview_intropage_panels();
	$hash       = hash('sha256', (string) json_encode($panels) . '|' . flowview_intropage_version());
	$registered = $available && function_exists('intropage_get_panel_registrations') ? array_column(intropage_get_panel_registrations('flowview'), null, 'panel_id') : [];
	$defined    = array_column($panels, 'panel_id');
	$held       = array_keys($registered);

	sort($defined);
	sort($held);

	$unchanged = !$force && read_config_option('flowview_intropage_sync') === $hash && $held === $defined;

	if (!$available || $unchanged) {
		return;
	}

	foreach (array_diff($held, $defined) as $panel_id) {
		if (function_exists('intropage_unregister_panel')) {
			intropage_unregister_panel((string) $panel_id);
		}
	}

	$ok = true;

	foreach ($panels as $panel) {
		if (isset($registered[$panel['panel_id']]['enabled'])) {
			$panel['enabled'] = !empty($registered[$panel['panel_id']]['enabled']);
		}

		$result = intropage_register_panel($panel);

		// Intropage keeps the shared user 0 result of a former system panel, which would go on showing it to everyone
		if ($result === true && (int) ($registered[$panel['panel_id']]['level'] ?? 1) === 0 && (int) $panel['level'] !== 0) {
			flowview_intropage_migrate_system_rows($panel['panel_id']);
		}

		if ($result !== true) {
			$ok = false;

			cacti_log('WARNING: Unable to register the Intropage panel ' . $panel['panel_id'] . ': ' . (is_array($result) ? implode(' ', $result) : 'unknown error'), false, 'FLOWVIEW');
		}
	}

	if ($ok) {
		set_config_option('flowview_intropage_sync', $hash);
	}
}

/**
 * Move a former system panel to results of each user.  Its shared user 0
 * row would go on showing every viewer the render made without the realm
 * check, but users' dashboards place the panel by that row's id.  So each
 * user who placed it gets a row of their own (or keeps the one they have),
 * due at once so the next poller run fills it through the realm check, their
 * placements move to it keeping their place and height, and the shared row
 * goes, with what Intropage cached of its renders.  Running it again finds no
 * shared row and does nothing.
 *
 * @param string $panel_id
 *
 * @return void
 */
function flowview_intropage_migrate_system_rows(string $panel_id): void {
	if (!db_table_exists('plugin_intropage_panel_data') || !db_table_exists('plugin_intropage_panel_dashboard')) {
		return;
	}

	$height = db_column_exists('plugin_intropage_panel_data', 'height') ? ', height' : '';
	$cache  = db_table_exists('plugin_intropage_panel_render_cache');

	$shared = db_fetch_assoc_prepared('SELECT id, priority, refresh_interval, trend_interval' . $height . '
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id = 0',
		[$panel_id]);

	$own = db_fetch_assoc_prepared('SELECT id, user_id
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id > 0',
		[$panel_id]);

	$own = array_column(is_array($own) ? $own : [], 'id', 'user_id');

	foreach (is_array($shared) ? $shared : [] as $row) {
		$users = db_fetch_assoc_prepared('SELECT DISTINCT user_id
			FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?
			AND user_id > 0',
			[$row['id']]);

		foreach (is_array($users) ? $users : [] as $user) {
			$user_id = (int) $user['user_id'];

			if (!isset($own[$user_id])) {
				$params = array_merge(
					[$panel_id, $user_id, '', $row['priority'], 'grey', $row['refresh_interval'], $row['trend_interval']],
					$height !== '' ? [$row['height']] : [],
					[(int) $row['refresh_interval'] + 1]
				);

				db_execute_prepared('INSERT INTO plugin_intropage_panel_data
					(panel_id, user_id, data, priority, alarm, refresh_interval, trend_interval' . $height . ', last_update)
					VALUES (?, ?, ?, ?, ?, ?, ?' . ($height !== '' ? ', ?' : '') . ', DATE_SUB(NOW(), INTERVAL ? SECOND))',
					$params);

				$own[$user_id] = (int) db_fetch_insert_id();
			}

			// IGNORE: the user may already place their own row on that dashboard
			db_execute_prepared('UPDATE IGNORE plugin_intropage_panel_dashboard
				SET panel_id = ?
				WHERE panel_id = ?
				AND user_id = ?',
				[$own[$user_id], $row['id'], $user_id]);
		}

		db_execute_prepared('DELETE FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?',
			[$row['id']]);

		if ($cache) {
			db_execute_prepared('DELETE FROM plugin_intropage_panel_render_cache
				WHERE panel_data_id = ?',
				[$row['id']]);
		}

		db_execute_prepared('DELETE FROM plugin_intropage_panel_data
			WHERE id = ?',
			[$row['id']]);
	}
}
/**
 * Remove the panels from Intropage, and forget they were registered.
 *
 * @return void
 */
function flowview_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('flowview');
	}

	db_execute_prepared('DELETE FROM settings
		WHERE name = ?',
		['flowview_intropage_sync']);
}

/**
 * The Intropage alarm of a card severity.
 *
 * @param string $state
 *
 * @return string red, yellow, green or grey
 */
function flowview_intropage_alarm(string $state): string {
	switch (strtolower($state)) {
		case 'down':
		case 'crit':
		case 'critical':
		case 'error':
			return 'red';
		case 'warn':
		case 'warning':
			return 'yellow';
		case 'up':
		case 'ok':
			return 'green';
		default:
			return 'grey';
	}
}

/**
 * The stylesheet of the panels, css/intropage.css, as a link Intropage keeps
 * in the panel, with the FlowView version so a new release is fetched again.
 *
 * @return string
 */
function flowview_intropage_css_link(): string {
	global $config;

	$url = ($config['url_path'] ?? '/') . 'plugins/flowview/css/intropage.css?v=' . rawurlencode(flowview_intropage_version());

	return "<link rel='stylesheet' href='" . html_escape($url) . "'>";
}

/**
 * Panel HTML: the stylesheet link and the body inside .flowviewPanel, which
 * every rule of css/intropage.css is scoped to.
 *
 * @param string $body
 *
 * @return string
 */
function flowview_intropage_wrap(string $body): string {
	return flowview_intropage_css_link() . '<div class="flowviewPanel">' . $body . '</div>';
}

/**
 * A card body as it fits an Intropage panel: one that would make the panel
 * too large for Intropage to keep is replaced by a notice pointing to the
 * Dashboard.
 *
 * @param string $html
 *
 * @return string
 */
function flowview_intropage_fit(string $html): string {
	global $config;

	if (strlen(flowview_intropage_wrap($html)) <= FLOWVIEW_INTROPAGE_MAX_BYTES) {
		return $html;
	}

	$url = ($config['url_path'] ?? '/') . 'plugins/flowview/flowview.php?action=dashboard';

	return '<div class="ccEmpty">' . __esc('This card has too much to show here.', 'flowview')
		. ' <a class="linkEditMain" href="' . html_escape($url) . '">' . __esc('Open the FlowView Dashboard', 'flowview') . '</a></div>';
}

/**
 * Render a card for an Intropage panel: its body only, collapsed, as any
 * FlowView user may see it, listing fewer templates than the Dashboard.
 *
 * @param string                  $key
 * @param array<string, int>|null $fit  The lines to fit the body in, see flowview_dashboard_fit()
 *
 * @return array{state: string, body: string}|null null for an unknown key
 */
function flowview_intropage_card(string $key, ?array $fit = null): ?array {
	flowview_dashboard_reset();

	$rows = $GLOBALS['flowview_dashboard_template_rows'] ?? null;

	$GLOBALS['flowview_dashboard_embed']         = true;
	$GLOBALS['flowview_dashboard_template_rows'] = FLOWVIEW_INTROPAGE_TEMPLATE_ROWS;

	try {
		return flowview_dashboard_card_body($key, false, $fit);
	} finally {
		unset($GLOBALS['flowview_dashboard_embed']);

		if ($rows === null) {
			unset($GLOBALS['flowview_dashboard_template_rows']);
		} else {
			$GLOBALS['flowview_dashboard_template_rows'] = $rows;
		}

		flowview_dashboard_reset();
	}
}

/**
 * The data and alarm of a panel, for its card, fitted to the lines of the panel.
 *
 * @param string $panel_id
 * @param int    $lines    See flowview_intropage_lines()
 *
 * @return array{data: string, alarm: string}
 */
function flowview_intropage_render(string $panel_id, int $lines = 5): array {
	$key = flowview_intropage_card_key($panel_id);

	if ($key === '') {
		return ['data' => flowview_intropage_wrap(flowview_dashboard_empty(__('This panel is no longer part of FlowView.', 'flowview'))), 'alarm' => 'grey'];
	}

	try {
		// a two column panel shows four tiles a line, a one column panel two
		$card = flowview_intropage_card($key, ['lines' => $lines, 'tiles' => flowview_intropage_width($key) === 'quarter-panel' ? 2 : 4]);
	} catch (Throwable $e) {
		cacti_log('WARNING: Unable to render the Intropage panel ' . $panel_id . ': ' . $e->getMessage(), false, 'FLOWVIEW');

		$card = null;
	}

	if ($card === null) {
		return ['data' => flowview_intropage_wrap(flowview_dashboard_empty(__('The FlowView information could not be read.', 'flowview'))), 'alarm' => 'grey'];
	}

	return ['data' => flowview_intropage_wrap(flowview_intropage_fit($card['body'])), 'alarm' => flowview_intropage_alarm($card['state'])];
}

/**
 * The lines a panel shows, as Intropage's own panels count them: the user's
 * Number of Lines, 5 by default, twice that for a double height panel and
 * three times for a triple one.
 *
 * @param array<string, mixed> $panel
 * @param int                  $user_id
 *
 * @return int
 */
function flowview_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? (int) get_panel_lines_count((string) ($panel['height'] ?? 'normal'), $user_id) : 5;
}

/**
 * Whether a user has the NetFlow User realm (flowview.php), directly or
 * through a group.  It needs no session, so the poller can check any user.
 *
 * @param int $user_id
 *
 * @return bool
 */
function flowview_intropage_realm_allowed(int $user_id): bool {
	$realm = (int) db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND file = ?',
		['flowview', 'flowview.php']);

	if ($realm <= 0 || $user_id <= 0) {
		return false;
	}

	// the auth tables hold a plugin realm offset by 100
	return (bool) is_realm_allowed($realm + 100, $user_id);
}

/**
 * The data and alarm of a panel shown to a user without the NetFlow User realm.
 *
 * @return array{data: string, alarm: string}
 */
function flowview_intropage_denied(): array {
	return ['data' => flowview_intropage_wrap(flowview_dashboard_empty(__('You do not have permission to view FlowView.', 'flowview'))), 'alarm' => 'grey'];
}

/**
 * The data and alarm of a panel whose FlowView database can not be reached.
 *
 * @return array{data: string, alarm: string}
 */
function flowview_intropage_unreachable(): array {
	return ['data' => flowview_intropage_wrap(flowview_dashboard_empty(__('The FlowView database can not be reached.', 'flowview'))), 'alarm' => 'grey'];
}

/**
 * Intropage update_func of every FlowView panel.
 *
 * @param array<string, mixed> $panel   The panel data row with its definition
 * @param int                  $user_id The user the panel is rendered for
 *
 * @return void
 */
function flowview_intropage_update(array $panel, int $user_id): void {
	if (!flowview_intropage_realm_allowed($user_id)) {
		$result = flowview_intropage_denied();
	} elseif (flowview_connect(false, false) === false) {
		// a remote FlowView database that is down must not end Intropage's poller, which updates the other panels too
		$result = flowview_intropage_unreachable();
	} else {
		$result = flowview_intropage_render((string) ($panel['panel_id'] ?? ''), flowview_intropage_lines($panel, $user_id));
	}

	$panel['data']  = $result['data'];
	$panel['alarm'] = $result['alarm'];

	save_panel_result($panel, $user_id);
}
