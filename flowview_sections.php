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
 * Read scalar report-navigation fields through Cacti request helpers.
 *
 * @return array
 */
function fv_section_request_params(): array {
	$params = [];

	foreach (['action', 'section', 'report', 'query', 'device_id', 'listener', 'mode', 'family', 'predefined_timespan', 'period', 'date1', 'date2', 'context', 'sortfield', 'cutofflines', 'cutoffoctets', 'exclude', 'ex_addr', 'graph_type', 'graph_height', 'domains', 'headercontent'] as $key) {
		$value = get_nfilter_request_var($key, null);

		if (is_scalar($value)) {
			$params[$key] = $value;
		}
	}

	return $params;
}
/**
 * Restore a report section with a fresh half-hour time window.
 *
 * @param string $section Report section identifier.
 *
 * @return array
 */
function fv_section_params(string $section): array {
	$p = json_decode((string) read_user_setting('flowview_section_' . $section, '', true), true);

	if (!is_array($p)) {
		$p = [];
	}
	$keys = ['report', 'query', 'device_id', 'listener', 'mode', 'family', 'predefined_timespan', 'period', 'date1', 'date2', 'context', 'sortfield', 'cutofflines', 'cutoffoctets', 'exclude', 'ex_addr', 'graph_type', 'graph_height', 'domains'];
	$p    = array_intersect_key($p, array_flip($keys));

	foreach ($p as $k => $v) {
		if (!is_scalar($v)) {
			unset($p[$k]);
		}
	}
	$p['predefined_timespan'] = 1; // Re-enter reports with a fresh half-hour window.

	unset($p['date1'],$p['date2']);
	$c = json_decode($p['context'] ?? '', true);

	if (is_array($c)) {
		unset($c['date1'],$c['date2']);
		$p['context'] = json_encode($c);
	}
	$p['action']  = 'view';
	$p['section'] = $section;

	if ($section === 'nbar') {
		$p['report'] = 'nbar';
	} elseif (($p['report'] ?? '') === 'nbar') {
		unset($p['report']);
	}

	return $p;
}
/**
 * Build a local URL restoring one report section.
 *
 * @param string $section Report section identifier.
 *
 * @return string
 */
function fv_section_url(string $section): string {
	if ($section === 'dashboard') {
		return 'flowview.php?action=dashboard';
	}

	return 'flowview.php?' . http_build_query(fv_section_params($section));
}
/**
 * Persist account-specific section navigation without drilldown addresses.
 *
 * @param string $section Report section identifier.
 * @param array  $params  Scalar navigation fields.
 *
 * @return void
 */
function fv_section_save(string $section, array $params): void {
	unset($params['app'],$params['internal'],$params['external'],$params['section']);
	$value = json_encode($params);

	if (read_user_setting('flowview_last_section', '', true) !== $section) {
		set_user_setting('flowview_last_section', $section);
	}

	if (read_user_setting('flowview_section_' . $section, '', true) !== $value) {
		set_user_setting('flowview_section_' . $section, $value);
	}
}
/**
 * Whether FlowView tracks the use of applications: the collector stored a
 * flow with an application, or an exporter sends a template that carries one.
 *
 * @return bool
 */
function fv_section_apps_tracked(): bool {
	if (flowview_db_table_exists('plugin_flowview_nbar_hours', false) && flowview_db_fetch_cell('SELECT 1 FROM plugin_flowview_nbar_hours LIMIT 1', '', false)) {
		return true;
	}

	return flowview_db_column_exists('plugin_flowview_device_templates', 'has_app', false)
		&& (bool) flowview_db_fetch_cell('SELECT 1 FROM plugin_flowview_device_templates WHERE has_app = 1 LIMIT 1', '', false);
}
/**
 * Render theme-aware navigation between the Dashboard, Flow Reports and
 * Application Usage.  The Dashboard comes first, as it is where FlowView
 * opens.  Application Usage shows only when applications are tracked, or
 * when it is the page shown.
 *
 * @param string $selected Currently selected report section.
 *
 * @return void
 */
function fv_section_navigation(string $selected): void {
	global $config;
	print '<link rel="stylesheet" href="' . plugin_flowview_escape_attr($config['url_path'] . 'plugins/flowview/css/nbar.css') . '">';
	print '<nav id="fv_section_tabs" class="tabs" aria-label="' . plugin_flowview_escape_attr(__('FlowView sections', 'flowview')) . '" style="display:flex;flex-wrap:wrap;gap:6px;margin:8px 0 0;border:0;background:none"><ul style="display:flex;flex-wrap:wrap;gap:6px;list-style:none;margin:0;padding:0;border:0">';

	$sections = ['dashboard' => __('Dashboard', 'flowview'), 'flows' => __('Flow Reports', 'flowview')];

	if ($selected === 'nbar' || fv_section_apps_tracked()) {
		$sections['nbar'] = __('Application Usage', 'flowview');
	}

	// pic, so Cacti's own ajax page loader follows them, see ajaxAnchors() in include/layout.js
	foreach ($sections as $key => $label) {
		print '<li><a class="pic' . ($key === $selected ? ' selected' : '') . '"' . ($key === $selected ? ' aria-current="page"' : '') . ' href="' . htmlspecialchars(fv_section_url($key), ENT_QUOTES, 'UTF-8') . '">' . html_escape($label) . '</a></li>';
	}
	print '</ul></nav>';

	// the helpers the Dashboard follows the links of its cards with
	print '<script type="text/javascript" ' . plugin_flowview_csp_nonce() . ' src="' . plugin_flowview_escape_attr($config['url_path'] . 'plugins/flowview/js/flowview_nav.js?v=' . (int) @filemtime(__DIR__ . '/js/flowview_nav.js')) . '"></script>';
}
/**
 * Where a request without report fields goes: a bare GET, as from the
 * FlowView tab, opens the Dashboard, and a GET of only action=view restores
 * the report section used last.
 *
 * @param array<string, mixed> $entry The navigation fields of the request, from fv_section_request_params()
 * @param string $method The request method
 * @param string $last   The report section used last
 *
 * @return string dashboard, the section to restore, or '' to carry on
 */
function fv_section_entry(array $entry, string $method, string $last): string {
	if ($method !== 'GET') {
		return '';
	}

	if (!$entry) {
		return 'dashboard';
	}

	if (cacti_sizeof($entry) === 1 && ($entry['action'] ?? '') === 'view' && in_array($last, ['flows', 'nbar'], true)) {
		return $last;
	}

	return '';
}
$section_entry = array_diff_key(fv_section_request_params(), array_flip(['headercontent']));
$section_last  = (string) read_user_setting('flowview_last_section', '', true);

// Application Usage is not offered while no application is tracked, so it is not restored either
if ($section_last === 'nbar' && !fv_section_apps_tracked()) {
	$section_last = 'flows';
}

$section_route = fv_section_entry($section_entry, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $section_last);

if ($section_route === 'dashboard' || get_nfilter_request_var('section') === 'dashboard') {
	set_request_var('action', 'dashboard');
} elseif ($section_route !== '') {
	$restore = fv_section_url($section_route);

	if (get_nfilter_request_var('header') === 'false') {
		$restore .= '&header=false';
	}

	if (isset_request_var('headercontent')) {
		$restore .= '&headercontent=true';
	}
	header('Location: ' . $restore);
	exit;
}

if (get_nfilter_request_var('section') === 'nbar') {
	set_request_var('action', 'view');
	set_request_var('report', 'nbar');
}
