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

chdir('../../');
require('./include/auth.php');

global $config;

require_once($config['base_path'] . '/plugins/flowview/setup.php');
require_once($config['base_path'] . '/plugins/flowview/includes/functions.php');
require_once($config['base_path'] . '/plugins/flowview/includes/flowview_security.php');
require_once($config['base_path'] . '/plugins/flowview/includes/collector_stats.php');
require_once($config['base_path'] . '/plugins/flowview/includes/capture.php');
require_once($config['base_path'] . '/plugins/flowview/includes/flowview_enhancements.php');

flowview_connect();

require_once($config['base_path'] . '/plugins/flowview/includes/arrays.php');

$flow_actions = array(
	1 => __('Delete', 'flowview'),
	2 => __('Enable', 'flowview'),
	3 => __('Disable', 'flowview')
);

set_default_action();

$device_edit = array(
	'name' => array(
		'method' => 'textbox',
		'friendly_name' => __('Listener Name', 'flowview'),
		'description' => __('Name of the device to be displayed.', 'flowview'),
		'value' => '|arg1:name|',
		'max_length' => '64',
	),
	'cmethod' => array(
		'friendly_name' => __('Collection Method', 'flowview'),
		'description' => __('There are two support collection methods, the first utilizes the legacy flow-tools binaries and the second leverages Cacti\'s own PHP based flow stream server.', 'flowview'),
		'value' => '1',
		'method' => 'hidden',
		'default' => '1'
	),
	'bind_address' => array(
		'method' => 'textbox',
		'friendly_name' => __('Bind to address', 'flowview'),
		'description' => __('If Cacti server has more IP Addresses, you can specify specific interface. Leave as 0.0.0.0 for primary interface.', 'flowview'),
		'value' => '|arg1:bind_address|',
		'default' => '0.0.0.0',
		'max_length' => '32',
		'size' => '30'
	),
	'allowfrom' => array(
		'method' => 'textbox',
		'friendly_name' => __('Allowed Host Range', 'flowview'),
		'description' => __('IP Address of the device that is allowed to send to this flow collector.  Leave as 0.0.0.0 for any host.  Note that PHP is finicky about what it allows.  CIDR syntax is supported as well as range syntax for example 192.168.1.0 or 192.168.1.0/24.  If you want specific IP addresses, separate them by a comma.', 'flowview'),
		'value' => '|arg1:allowfrom|',
		'default' => '0.0.0.0',
		'max_length' => '256',
		'size' => '30'
	),
	'port' => array(
		'method' => 'textbox',
		'friendly_name' => __('Port', 'flowview'),
		'description' => __('Port this collector will listen on.', 'flowview'),
		'value' => '|arg1:port|',
		'default' => '2055',
		'max_length' => '5',
		'size' => '30'
	),
	'protocol' => array(
		'method' => 'drop_array',
		'friendly_name' => __('Protocol', 'flowview'),
		'description' => __('The IP Protocol to use for this listener.', 'flowview'),
		'value' => '|arg1:protocol|',
		'array' => array('UDP' => __('UDP Protocol', 'flowview')), //'TCP' => __('TCP Protocol', 'flowview')),
		'default' => 'UDP'
	),
	'enabled' => array(
		'method' => 'checkbox',
		'friendly_name' => __('Enabled', 'flowview'),
		'description' => __('If checked, the Listener service will be started and will wait on incoming data.', 'flowview'),
		'value' => '|arg1:enabled|',
		'default' => ''
	),
	'id' => [
		'method' => 'hidden_zero',
		'value' => '|arg1:id|'
	]
);

switch (get_request_var('action')) {
	case 'actions':
		actions_devices();

		break;
	case 'export':
		export_template();

		break;
	case 'app_profile':
		save_stream_app_profile();

		break;
	case 'stream_host':
		save_stream_host();

		break;
	case 'stream_remove':
		remove_stream();

		break;
	case 'save':
		save_device();

		break;
	case 'edit':
		top_header();
		edit_device();
		bottom_footer();

		break;
	default:
		top_header();
		show_devices();
		bottom_footer();

		break;
}

/**
 * Saves the application decoder profile of one inbound stream, sent by the
 * profile selector of the Inbound Streams table.  The listener reads it again
 * within 5 minutes.  Called from this script's main request-dispatch switch
 * when action=app_profile.
 *
 * @return void
 */
function save_stream_app_profile(): void {
	$device_id = get_filter_request_var('id');
	$ex_addr   = get_nfilter_request_var('ex_addr');
	$profile   = get_nfilter_request_var('profile');

	header('Content-Type: application/json');

	// Cacti checks the CSRF token of a POST only, so a change of state is never taken from a GET
	// an array sent for either is refused rather than reaching string-only code
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($ex_addr) || !is_string($profile) || !array_key_exists($profile, flowview_app_profiles()) || !flowview_db_column_exists('plugin_flowview_device_streams', 'app_profile', false)) {
		print json_encode(['saved' => false]);

		exit;
	}

	flowview_db_execute_prepared('UPDATE plugin_flowview_device_streams
		SET app_profile = ?
		WHERE device_id = ?
		AND ex_addr = ?',
		[$profile, $device_id, $ex_addr]);

	print json_encode(['saved' => flowview_db_affected_rows() > 0 || flowview_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_flowview_device_streams
		WHERE device_id = ?
		AND ex_addr = ?
		AND app_profile = ?',
		[$device_id, $ex_addr, $profile]) > 0]);

	exit;
}

/**
 * Saves the Cacti Device an inbound stream is mapped to, for its interface
 * names, sent by the Cacti Device selector of the Inbound Streams table.
 * Called from this script's main request-dispatch switch when
 * action=stream_host.
 *
 * @return void
 */
function save_stream_host(): void {
	header('Content-Type: application/json');

	// Cacti checks the CSRF token of a POST only, so a change of state is never taken from a GET
	$saved = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && flowview_if_save_stream_host((int) get_filter_request_var('id'), get_nfilter_request_var('ex_addr'), get_nfilter_request_var('host_id'));

	print json_encode(['saved' => $saved]);

	exit;
}

/**
 * Removes a stale inbound stream of a listener, with its templates, sampling
 * and interface names, sent by the Remove button of the Inbound Streams
 * table.  A stream that is still sending is kept, as it would come back at
 * the next refresh.  Called from this script's main request-dispatch switch
 * when action=stream_remove.
 *
 * @return void
 */
function remove_stream(): void {
	$device_id = (int) get_filter_request_var('id');
	$ex_addr   = get_nfilter_request_var('ex_addr');

	header('Content-Type: application/json');

	// Cacti checks the CSRF token of a POST only, so a change of state is never taken from a GET
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($ex_addr) || $ex_addr === '') {
		print json_encode(['removed' => false]);

		exit;
	}

	$removed = flowview_stream_forget_stale($device_id, $ex_addr, 600);

	print json_encode(['removed' => $removed]);

	exit;
}

/**
 * Exports a device's detected flow template column spec (with each
 * field flagged supported/unsupported per this plugin's known field
 * ids) as a downloadable YAML (preferred) or JSON file. Called from
 * this script's main request-dispatch switch when action=export.
 * @global array $flow_fieldids Map of known flow field ids, used to
 * flag each template field as
 * supported/unsupported.
 *
 * @return void
 */
function export_template(): void {
	global $flow_fieldids;

	$template_id = get_filter_request_var('template');
	$device_id   = get_filter_request_var('id');
	$ex_addr     = get_nfilter_request_var('ex_addr');

	$domain      = isset_request_var('domain') ? (int) get_filter_request_var('domain') : -1;
	$params      = [$device_id, $template_id, $ex_addr];
	$sql_domain  = '';

	// a template id is only unique within the domain of an exporter, so take the chosen one, or the first
	if (flowview_db_column_exists('plugin_flowview_device_templates', 'domain_id', false)) {
		if ($domain >= 0) {
			$sql_domain = ' AND domain_id = ?';
			$params[]   = $domain;
		}

		$sql_domain .= ' ORDER BY domain_id';
	}

	$data = flowview_db_fetch_cell_prepared('SELECT column_spec
		FROM plugin_flowview_device_templates
		WHERE device_id = ?
		AND template_id = ?
		AND ex_addr = ?' . $sql_domain . '
		LIMIT 1',
		$params);

	if ($data != '') {
		$data = json_decode($data, true);

		foreach($data as $index => $detail) {
			if (isset($flow_fieldids[$detail['field_id']])) {
				$data[$index]['supported'] = 'yes';
			} else {
				$data[$index]['supported'] = 'no';
			}
		}

		if (function_exists('yaml_emit')) {
			$data = yaml_emit($data, JSON_PRETTY_PRINT);
			header('Content-type: application/yaml');
	        header('Content-Disposition: attachment; filename=template_export.yaml');
			print $data;
		} else {
			$data = json_encode($data, JSON_PRETTY_PRINT);
			header('Content-type: application/json');
	        header('Content-Disposition: attachment; filename=template_export.json');
			print $data;
		}

		exit;
	} else {
		raise_message_javascript('notemplate', __('No Flow Template was found for Device ID:%s and Template ID:%s', $device_id, $template_id, 'flowview'), '', MESSAGE_LEVEL_ERROR);

		exit;
	}
}

/**
 * Handles the bulk-action confirmation page/submission for the flow
 * listener devices list: on first display, renders a confirmation box
 * listing the selected devices; on confirmed submission, performs the
 * selected action for each device. Called from this script's main
 * request-dispatch switch when action=actions.
 * @global array $flow_actions Map of drp_action value => action label,
 * used for the bulk-actions confirmation
 * display.
 * @global array $config       Cacti global configuration array
 * (declared but not directly used here).
 *
 * @return void
 */
function actions_devices(): void {
	global $flow_actions, $config;

	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			if (get_nfilter_request_var('drp_action') == '1') {
				foreach ($selected_items as $item) {
					flowview_db_execute_prepared('DELETE FROM plugin_flowview_devices
						WHERE id = ?', [$item]);

					flowview_stream_forget((int) $item);
				}
			} elseif (get_nfilter_request_var('drp_action') == '2') {
				foreach ($selected_items as $item) {
					flowview_db_execute_prepared('UPDATE plugin_flowview_devices
						SET enabled = "on"
						WHERE id = ?', [$item]);
				}
			} elseif (get_nfilter_request_var('drp_action') == '3') {
				foreach ($selected_items as $item) {
					flowview_db_execute_prepared('UPDATE plugin_flowview_devices
						SET enabled = ""
						WHERE id = ?', [$item]);
				}
			}

			$result = restart_services();

			if ($result['service']) {
				raise_message('flow_actions', __('The Listeners have been updated, and the Flow-Capture service has been told to reload them.  Collectors stopped: %d', $result['stopped'], 'flowview'), MESSAGE_LEVEL_INFO);
			} else {
				raise_message('flow_actions', __('The Listeners have been updated.  Collectors stopped: %d.  However, the service flow-capture is not running, so no Listener is started until it is.', $result['stopped'], 'flowview'), MESSAGE_LEVEL_WARN);
			}
		}

		header('Location: flowview_devices.php?header=false');
		exit;
	}


	/* setup some variables */
	$device_list  = '';
	$device_array = [];

	/* loop through each of the devices selected on the previous page and get more info about them */
	foreach($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			/* ================= input validation ================= */
			input_validate_input_number($matches[1]);
			/* ==================================================== */

			$device_list .= '<li>' . html_escape((string) flowview_db_fetch_cell_prepared('SELECT name FROM plugin_flowview_devices WHERE id = ?', [$matches[1]])) . '</li>';

			/* a list, as sanitize_unserialize_selected_items() refuses other keys */
			$device_array[] = $matches[1];
		}
	}

	general_header();

	form_start('flowview_devices.php');

	html_start_box($flow_actions[get_nfilter_request_var('drp_action')], '60%', false, 3, 'center', '');

	if (get_nfilter_request_var('drp_action') == '1') { /* Delete */
		print "<tr>
			<td colspan='2' class='textArea'>
				<p>" . __('Click \'Continue\' to Delete the following NetFlow Listeners.  After which, Cacti will attempt to restart your Flow-Capture Service.', 'flowview') . "</p>
				<div><ul class='itemlist'>$device_list</ul></div>
			</td>
		</tr>";
	} elseif (get_nfilter_request_var('drp_action') == '2') { /* Enable */
		print "<tr>
			<td colspan='2' class='textArea'>
				<p>" . __('Click \'Continue\' to Enable the following NetFlow Listeners.  After which, Cacti will attempt to restart your Flow-Capture Service.', 'flowview') . "</p>
				<div><ul class='itemlist'>$device_list</ul></div>
			</td>
		</tr>";
	} elseif (get_nfilter_request_var('drp_action') == '3') { /* Disable */
		print "<tr>
			<td colspan='2' class='textArea'>
				<p>" . __('Click \'Continue\' to Disable the following NetFlow Listeners.  After which, Cacti will attempt to restart your Flow-Capture Service.', 'flowview') . "</p>
				<div><ul class='itemlist'>$device_list</ul></div>
			</td>
		</tr>";
	}

	if (!cacti_sizeof($device_array)) {
		print "<tr><td class='even'><span class='textError'>" . __('You must select at least one Listener.', 'flowview') . "</span></td></tr>\n";
		$save_html = '';
	} else {
		$save_html = "<input type='submit' value='" . __esc('Continue', 'flowview') . "'>";
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (cacti_sizeof($device_array) ? serialize($device_array) : '') . "'>
			<input type='hidden' name='drp_action' value='" . get_filter_request_var('drp_action') . "'>
			<button type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' data-url='flowview_devices.php'>" . __esc('Cancel', 'flowview') . "</button>
			$save_html
		</td>
	</tr>\n";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Validates and saves a flow listener device's settings (name,
 * collection method, bind address, allowed sources, listener port,
 * protocol, enabled flag), restarting the flow-capture service if it's
 * currently running so the new settings take effect. Called from this
 * script's main request-dispatch switch when action=save.
 *
 * @return void
 */
function save_device(): void {
	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	if (isset_request_var('id')) {
		$save['id'] = get_request_var('id');
	} else {
		$save['id'] = '';
	}

	$save['name']         = get_nfilter_request_var('name');
	$save['cmethod']      = get_nfilter_request_var('cmethod');
	$save['bind_address'] = get_filter_request_var('bind_address', FILTER_VALIDATE_IP);
	$save['allowfrom']    = get_filter_request_var('allowfrom', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9\.\/ ,]+)$/')));
	$save['port']         = flowview_normalize_listener_port(get_nfilter_request_var('port'));
	$save['protocol']     = get_nfilter_request_var('protocol');
	$save['enabled']      = isset_request_var('enabled') ? 'on':'';

	if ($save['port'] === false) {
		raise_message(2, __('The listener port must be a numeric value between 1 and 65535.', 'flowview'), MESSAGE_LEVEL_ERROR);

		header('Location: flowview_devices.php?header=false&action=edit&id=' . get_request_var('id'));
		exit;
	}

	$id = flowview_sql_save($save, 'plugin_flowview_devices', 'id', true);

	if (!$id || is_error_message()) {
		raise_message(2);

		header('Location: flowview_devices.php?header=false&action=edit&id=' . (empty($id) ? get_request_var('id') : $id));
		exit;
	} else {
		if (restart_services()['service']) {
			raise_message('flow_save', __('Save Successful.  The Flowview Listener has been saved, and the service restarted.', 'flowview'), MESSAGE_LEVEL_INFO);
		} else {
			raise_message('flow_save', __('Save Successful.  The Flowview Listener has been saved.  However, the service flow-capture is not running.', 'flowview'), MESSAGE_LEVEL_WARN);
		}
	}

	header("Location: flowview_devices.php?header=false&action=edit&id=$id");
	exit;
}

/**
 * Stops the collectors of disabled or deleted listeners, and signals the
 * running flow-capture master process (via SIGHUP) to reload the rest and
 * launch new ones, pausing briefly to let it.  Called after saving,
 * enabling, disabling or deleting listeners.
 *
 * @return array stopped, the collectors stopped, and service, whether the
 *               service was running and signalled
 */
function restart_services(): array {
	$result = flowview_capture_apply_listener_changes();

	if ($result['service']) {
		sleep(3);
	}

	return $result;
}

/**
 * Renders the add/edit form for a flow listener device (name,
 * collection method, bind address, allowed sources, port, protocol,
 * enabled flag, and detected flow templates), drawing the tab bar
 * first when editing an existing device. Called from this script's
 * main request-dispatch switch when action=edit.
 * @global array $device_edit    The device edit form's field
 * definitions.
 *
 * @return void
 */
function edit_device(): void {
	global $device_edit, $flow_fieldids;

	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	$device = [];

	if (!isempty_request_var('id')) {
		$device = flowview_db_fetch_row_prepared('SELECT *
			FROM plugin_flowview_devices
			WHERE id = ?',
			[get_request_var('id')]);

		if (!is_array($device) || !cacti_sizeof($device)) {
			flowview_missing_record_box(__('The Listener %s does not exist.', get_request_var('id'), 'flowview'));

			return;
		}

		$header_label = __esc('Listener [edit: %s]', $device['name'], 'flowview');

		display_flowview_tabs(get_request_var('id'));
	} else {
		$header_label = __('Listener [new]', 'flowview');
	}

	if (!isset_request_var('tab') || get_request_var('tab') == 'general') {
		form_start('flowview_devices.php', 'flowview');

		html_start_box($header_label, '100%', false, 3, 'center', '');

		draw_edit_form(
			array(
				'config' => ['no_form_tag' => true],
				'fields' => inject_form_variables($device_edit, $device)
			)
		);

		html_end_box();

		form_save_button('flowview_devices.php', 'return');

		if (cacti_sizeof($device)) {
			$streams = flowview_db_fetch_assoc_prepared('SELECT ds.*, UNIX_TIMESTAMP(ds.last_updated) AS updated_at, SUM(dt.templates) AS templates
				FROM plugin_flowview_device_streams AS ds
				LEFT JOIN (
					SELECT device_id, ex_addr, COUNT(*) AS templates
					FROM plugin_flowview_device_templates AS dt
					WHERE device_id = ?
					GROUP BY ex_addr
				) AS dt
				USING (device_id, ex_addr)
				WHERE ds.device_id = ?
				GROUP BY ds.ex_addr',
				[$device['id'], $device['id']]);

			html_start_box('Inbound Streams and Status', '100%', false, 4, 'center', '');

			$display_array = array(
				array(
					'display' => __('Name', 'flowview'),
					'align'   => 'left'
				),
				array(
					'display' => __('Address', 'flowview'),
					'align'   => 'left'
				),
				array(
					'display' => __('Status', 'flowview'),
					'align'   => 'left'
				),
				array(
					'display' => __('Version', 'flowview'),
					'align'   => 'right'
				),
				array(
					'display' => __('Templates', 'flowview'),
					'align'   => 'right'
				),
				array(
					'display' => __('Application Profile', 'flowview'),
					'align'   => 'left',
					'tip'     => __('How the application of each flow is decoded.  Auto Detect works it out from the templates and values the exporter sends.', 'flowview')
				),
				array(
					'display' => __('Cacti Device', 'flowview'),
					'align'   => 'left',
					'tip'     => __('The Cacti Device whose interface data query names the interfaces of this Stream in reports.  Automatic matches the Stream address to a Device hostname.', 'flowview')
				),
				array(
					'display' => __('Last Updated', 'flowview'),
					'align'   => 'right',
					'tip'     => __('Active Streams update every 5 minutes', 'flowview')
				),
				array(
					'display' => __('Actions', 'flowview'),
					'align'   => 'right',
					'tip'     => __('A Stream that has sent nothing for 10 minutes can be removed, with its Templates.  An Exporter that starts sending again comes back.', 'flowview')
				)
			);

			html_header($display_array, 1);

			$profiles     = flowview_app_profiles();
			$has_profiles = flowview_db_column_exists('plugin_flowview_device_streams', 'app_profile', false);
			$has_hosts    = flowview_db_column_exists('plugin_flowview_device_streams', 'host_id', false);
			$hosts        = $has_hosts ? flowview_if_host_descriptions() : [];

			if (cacti_sizeof($streams)) {
				$i = 0;

				foreach ($streams as $row) {
					// the database tells the time it was refreshed, so a timezone PHP and the database differ in does not matter
					if (time() - (int) $row['updated_at'] < 600) {
						$status = 3;
					} else {
						$status = 1;
					}

					if (empty($row['templates'])) {
						$row['templates'] = 0;
					}

					$enabled = flowview_db_fetch_cell_prepared('SELECT enabled
						FROM plugin_flowview_devices
						WHERE id = ?',
						[$device['id']]);

					if ($enabled == 'on') {
						$disabled = false;
					} else {
						$disabled = true;
					}

					form_alternate_row('line' . $i, true);
					form_selectable_cell(html_escape($row['name']), $i);
					form_selectable_cell(html_escape($row['ex_addr']), $i);
					form_selectable_cell(get_colored_device_status($disabled, $status), $i);
					form_selectable_cell(html_escape($row['version']), $i, '', 'right');
					form_selectable_cell($row['templates'], $i, '', 'right');

					if ($has_profiles) {
						$select = '<select class="fvAppProfile" data-ex-addr="' . html_escape($row['ex_addr']) . '">';

						foreach ($profiles as $key => $label) {
							if ($key == 'auto' && !empty($row['app_profile_detected'])) {
								$label = __('Auto Detect (%s)', $profiles[$row['app_profile_detected']] ?? $row['app_profile_detected'], 'flowview');
							}

							$select .= '<option value="' . html_escape($key) . '"' . ($key == ($row['app_profile'] ?? 'auto') ? ' selected' : '') . '>' . html_escape($label) . '</option>';
						}

						$select .= '</select>';

						form_selectable_cell($select, $i);
					} else {
						form_selectable_cell(__('Upgrade Pending', 'flowview'), $i);
					}

					form_selectable_cell($has_hosts ? flowview_if_stream_host_select($row, $hosts) : __('Upgrade Pending', 'flowview'), $i);

					form_selectable_cell($row['last_updated'], $i, '', 'right');

					if ($status == 1) {
						form_selectable_cell('<a class="pic fvStreamRemove" href="#" data-ex-addr="' . html_escape($row['ex_addr']) . '" title="' . __esc('Remove this Stream', 'flowview') . '"><i class="deviceDown fas fa-trash-alt" aria-hidden="true"></i></a>', $i, '', 'right');
					} else {
						form_selectable_cell('', $i, '', 'right');
					}

					form_end_row();

					$i++;
				}
			} else {
				print "<tr class='even'><td colspan='" . cacti_sizeof($display_array) . "'><center>" . __('No Inbound Streams Detected', 'flowview') . '</center></td></tr>';
			}

			html_end_box(false);

			?>
			<script type='text/javascript' <?php print plugin_flowview_csp_nonce(); ?>>
			$(function() {
				$('.fvAppProfile').off('change').on('change', function() {
					$.post('flowview_devices.php?action=app_profile', {
						__csrf_magic: csrfMagicToken,
						id: <?php print (int) $device['id']; ?>,
						ex_addr: $(this).data('ex-addr'),
						profile: $(this).val()
					});
				});

				$('.fvStreamHost').off('change').on('change', function() {
					$.post('flowview_devices.php?action=stream_host', {
						__csrf_magic: csrfMagicToken,
						id: <?php print (int) $device['id']; ?>,
						ex_addr: $(this).data('ex-addr'),
						host_id: $(this).val()
					});
				});

				$('.fvStreamRemove').off('click').on('click', function(event) {
					var row = $(this).closest('tr');

					event.preventDefault();
					event.stopPropagation();

					$.post('flowview_devices.php?action=stream_remove', {
						__csrf_magic: csrfMagicToken,
						id: <?php print (int) $device['id']; ?>,
						ex_addr: $(this).data('ex-addr')
					}, null, 'json').done(function(data) {
						if (data && data.removed) {
							row.remove();
						}
					});
				});

				// the Stream the Dashboard linked to
				var stream = <?php print json_encode((string) get_nfilter_request_var('stream', ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

				if (stream !== '') {
					$('.fvStreamRemove, .fvAppProfile, .fvStreamHost').filter(function() {
						return $(this).data('ex-addr') === stream;
					}).first().closest('tr').addClass('selected').each(function() {
						this.scrollIntoView({block: 'center'});
					});
				}
			});
			</script>
			<?php
		}
	} else {
		if (!isset_request_var('ex_addr')) {
			$ex_addr = flowview_db_fetch_cell_prepared('SELECT ex_addr
				FROM plugin_flowview_device_templates
				WHERE device_id = ?
				LIMIT 1', [$device['id']]);

			set_request_var('ex_addr', $ex_addr);
		}

		if (!isset_request_var('template')) {
			$template_id = flowview_db_fetch_cell_prepared('SELECT template_id
				FROM plugin_flowview_device_templates
				WHERE device_id = ?
				AND ex_addr = ?
				LIMIT 1', array($device['id'], get_request_var('ex_addr')));

			set_request_var('template', $template_id);
		}

		/* ================= input validation and session storage ================= */
		$filters = array(
			'template' => [
				'filter' => FILTER_VALIDATE_INT,
				'default' => '-1'
			],
			'ex_addr' => array(
				'filter' => FILTER_CALLBACK,
				'default' => '-1',
				'options' => ['options' => 'sanitize_search_string']
			),
			'domain' => [
				'filter' => FILTER_VALIDATE_INT,
				'default' => '-1'
			]
		);

		validate_store_request_vars($filters, 'sess_fvdt');
		/* ================= input validation ================= */

		if (isset_request_var('ex_addr') && get_request_var('ex_addr') != 0) {
			$sql_where = ' AND ex_addr = ?';
			$sql_params[] = $device['id'];
			$sql_params[] = get_nfilter_request_var('ex_addr');
		} else {
			$sql_where = '';
			$sql_params[] = $device['id'];
		}

		$has_domain = flowview_db_column_exists('plugin_flowview_device_templates', 'domain_id', false);

		$domains = $has_domain ? (flowview_db_fetch_assoc_prepared("SELECT DISTINCT domain_id
			FROM plugin_flowview_device_templates AS dt
			WHERE dt.device_id = ?
			$sql_where
			ORDER BY domain_id", $sql_params) ?: []) : [];

		if ($has_domain && get_request_var('domain') >= 0) {
			$sql_where   .= ' AND domain_id = ?';
			$sql_params[] = get_request_var('domain');
		}

		$templates = flowview_db_fetch_assoc_prepared("SELECT *
			FROM plugin_flowview_device_templates AS dt
			WHERE dt.device_id = ?
			$sql_where", $sql_params);

		$dtemplates = flowview_db_fetch_assoc_prepared("SELECT DISTINCT template_id
			FROM plugin_flowview_device_templates AS dt
			WHERE dt.device_id = ?
			$sql_where", $sql_params) ?: [];

		$addrs = flowview_db_fetch_assoc_prepared('SELECT DISTINCT ex_addr
			FROM plugin_flowview_device_templates
			WHERE device_id = ?',
			[$device['id']]) ?: [];

		html_start_box(__('Listener Detected Templates', 'flowview'), '100%', false, 4, 'center', '');

		?>
		<tr class='even'>
			<td>
			<form id='listeners' action='flowview_devices.php'>
				<table class='filterTable'>
					<tr>
						<td>
							<?php print __('Ex Addr', 'flowview');?>
						</td>
						<td>
							<select id='ex_addr'>
								<?php
								print "<option value='0' " . (get_request_var('template') == '0' ? 'selected':'') . '>' . __('All', 'flowview') . '</option>';

								foreach($addrs as $a) {
									print "<option value='" . html_escape($a['ex_addr']) . "' " . (get_request_var('ex_addr') == $a['ex_addr'] ? 'selected':'') . '>' . html_escape($a['ex_addr']) . '</option>';
								}
								?>
							</select>
						</td>
						<td>
							<label for='domain'><?php print __('Domain', 'flowview');?></label>
						</td>
						<td>
							<select id='domain'>
								<?php
								print "<option value='-1'" . (get_request_var('domain') == -1 ? ' selected':'') . '>' . __('All', 'flowview') . '</option>';

								foreach($domains as $d) {
									print "<option value='" . (int) $d['domain_id'] . "'" . (get_request_var('domain') == $d['domain_id'] ? ' selected':'') . '>' . (int) $d['domain_id'] . '</option>';
								}
								?>
							</select>
						</td>
						<td>
							<?php print __('Template', 'flowview');?>
						</td>
						<td>
							<select id='template'>
								<?php
								print "<option value='0' " . (get_request_var('template') == '0' ? 'selected':'') . '>' . __('All', 'flowview') . '</option>';

								foreach($dtemplates as $t) {
									print "<option value='{$t['template_id']}' " . (get_request_var('template') == $t['template_id'] ? 'selected':'') . '>' . $t['template_id'] . '</option>';
								}
								?>
							</select>
						</td>
						<td>
							<span>
								<button id='go' type='submit' class='ui-button ui-corner-all ui-widget ui-state-active'><?php print __('Go', 'flowview');?></button>
								<button id='export' type='button' class='ui-button ui-corner-all ui-widget'><?php print __('Export', 'flowview');?></button>
							</span>
						</td>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_flowview_csp_nonce(); ?>>
			function applyFilter() {
				strURL  = 'flowview_devices.php?action=edit&id=<?php print get_filter_request_var('id'); ?>&tab=templates&header=false';
				strURL += '&template=' + $('#template').val();
				strURL += '&ex_addr='  + $('#ex_addr').val();
				strURL += '&domain='   + $('#domain').val();
				loadPageNoHeader(strURL);
			}

			function exportFilter() {
				strURL  = 'flowview_devices.php?action=export&id=<?php print get_filter_request_var('id'); ?>&tab=templates&header=false';
				strURL += '&template=' + $('#template').val();
				strURL += '&ex_addr='  + $('#ex_addr').val();
				strURL += '&domain='   + $('#domain').val();

				document.location = strURL;

				Pace.stop();
			}

			$(function() {
				$('#template, #ex_addr, #domain').on('change', function() {
					applyFilter();
				});

				$('#listeners').on('submit', function(event) {
					event.preventDefault();
					applyFilter();
				});

				$('#export').on('click', function() {
					exportFilter();
				});

				$('#sorttable').tablesorter({
					widgets: ['zebra', 'resizable'],
					sortList: [[6,0]],
					widgetZebra: { css: ['even', 'odd'] },
					headerTemplate: '<div class="textSubHeaderDark">{content} {icon}</div>',
					cssIconAsc: 'fa-sort-up',
					cssIconDesc: 'fa-sort-down',
					cssIconNone: 'fa-sort',
					cssIcon: 'fa'
				});

				$('.tablesorter-resizable-container').hide();
			});
			</script>
			</td>
		</tr>
		<?php

		html_end_box();

		html_start_box('', '100%', false, 4, 'center', '');

		$display_array = array(
			array(
				'display' => __('Address', 'flowview'),
				'align'   => 'left'
			),
			array(
				'display' => __('Domain', 'flowview'),
				'align'   => 'right'
			),
			array(
				'display' => __('Template ID', 'flowview'),
				'align'   => 'left'
			),
			array(
				'display' => __('Type', 'flowview'),
				'align'   => 'left'
			),
			array(
				'display' => __('Field Name', 'flowview'),
				'align'   => 'left'
			),
			array(
				'display' => __('Supported', 'flowview'),
				'align'   => 'left'
			),
			array(
				'display' => __('Field ID', 'flowview'),
				'align'   => 'right'
			),
			array(
				'display' => __('Field Type', 'flowview'),
				'align'   => 'right'
			),
			array(
				'display' => __('Length', 'flowview'),
				'align'   => 'right'
			),
			array(
				'display' => __('Unpack', 'flowview'),
				'align'   => 'right'
			)
		);

		$table  = '<tr><table id="sorttable" class="cactiTable"><thead>';
		$table .= '<tr class="tableHeader">';
		foreach($display_array as $item) {
			$table .= '<th class="' . $item['align'] . '">' . $item['display'] . '</th>';
		}
		$table .= '</tr></thead>';
		$table .= '<tbody>';

		print $table;

		if (cacti_sizeof($templates)) {
			$i = 0;

			foreach ($templates as $row) {
				$items = json_decode($row['column_spec'], true);


				if (get_request_var('template') == 0 || get_request_var('template') == $row['template_id']) {
					if (cacti_sizeof($items)) {
						foreach($items as $ti) {
							print '<tr>';
							form_selectable_cell(html_escape($row['ex_addr']), $i);
							form_selectable_cell((int) ($row['domain_id'] ?? 0), $i, '', 'right');
							form_selectable_cell($row['template_id'], $i);
							form_selectable_cell(!empty($row['options']) ? __('Options', 'flowview') : __('Data', 'flowview'), $i);
							form_selectable_cell(html_escape($ti['name']), $i);
							form_selectable_cell(get_colored_field_column($ti['key'] ?? (int) $ti['field_id']), $i);
							form_selectable_cell($ti['key'] ?? $ti['field_id'], $i, '', 'right');
							form_selectable_cell($ti['pack'], $i, '', 'right');
							form_selectable_cell($ti['length'], $i, '', 'right');
							form_selectable_cell($ti['unpack'], $i, '', 'right');
							print '</tr>';

							$i++;
						}
					}
				}
			}
		} else {
			print "<tr class='even'><td colspan='" . cacti_sizeof($display_array) . "'><center>" . __('No Inbound Stream Templates Detected', 'flowview') . '</center></td></tr>';
		}

		print '</tr></tbody></table></tr>';
	}

	html_end_box();
}

/**
 * Renders the main flow listener devices list page: detects the host
 * OS (for netstat/ss command compatibility), validates/stores this
 * view's filter request variables, then displays a filtered table of
 * configured flow listener devices with their status and the
 * bulk-actions dropdown. Called from this script's main
 * request-dispatch switch as the default view.
 * @global mixed $action        Reserved/declared for parity with other
 * functions in this file; not used
 * directly here.
 * @global array $expire_arr    Data expiration option list used when
 * displaying device settings.
 * @global array $rotation_arr  Rotation option list used when
 * displaying device settings.
 * @global array $version_arr   Flow protocol version option list used
 * when displaying device settings.
 * @global array $nesting_arr   Reserved/declared for parity with other
 * functions in this file; not used
 * directly here.
 * @global array $config        Cacti global configuration array.
 * @global array $flow_actions  Map of drp_action value => action label,
 * used for the bulk-actions dropdown.
 *
 * @return void
 */
function show_devices(): void {
	global $action, $expire_arr, $rotation_arr, $version_arr, $nesting_arr;
	global $config, $flow_actions;

	if (substr_count(strtolower(PHP_OS), 'freebsd')) {
		$os = 'freebsd';
	} else {
		$os = 'linux';
	}

	/* ================= input validation and session storage ================= */
	$filters = array(
		'rows' => [
			'filter' => FILTER_VALIDATE_INT,
			'options' => ['options' => ['min_range' => -1]],
			'pageset' => true,
			'default' => '-1'
		],
		'page' => [
			'filter' => FILTER_VALIDATE_INT,
			'options' => ['options' => ['min_range' => 1]],
			'default' => '1'
		],
		'filter' => [
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
		],
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'name',
			'options' => ['options' => 'sanitize_search_string']
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
		)
	);

	validate_store_request_vars($filters, 'sess_fvd');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1' || isempty_request_var('rows')) {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	$sql_where = (get_request_var('filter') != '' ? 'WHERE fd.name LIKE ' . db_qstr('%' . get_request_var('filter') . '%'):'');

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$sql = "SELECT fd.*, COUNT(fs.device_id) AS streams, GROUP_CONCAT(DISTINCT version) AS versions, MAX(fs.last_updated) AS last_updated
		FROM plugin_flowview_devices AS fd
		LEFT JOIN plugin_flowview_device_streams AS fs
		ON fd.id = fs.device_id
		$sql_where
		GROUP BY fd.id
		$sql_order
		$sql_limit";

	$result = flowview_db_fetch_assoc($sql);

	$total_rows = flowview_db_fetch_cell("SELECT COUNT(*) FROM plugin_flowview_devices AS fd $sql_where");

	html_start_box(__('FlowView Listeners', 'flowview'), '100%', false, 4, 'center', 'flowview_devices.php?action=edit');

	?>
	<tr class='even'>
		<td>
		<form id='listeners' action='flowview_devices.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'flowview');?>
					</td>
					<td>
						<input type='text' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'>
					</td>
					<td>
						<span>
							<button id='refresh' type='submit' class='ui-button ui-corner-all ui-widget ui-state-active' title='<?php print __esc('Set/Refresh Filters', 'flowview');?>'><?php print __esc('Go', 'flowview');?></button>
							<button id='clear' type='button' class='ui-button ui-corner-all ui-widget' title='<?php print __esc('Clear Filters', 'flowview');?>'><?php print __esc('Clear', 'flowview');?></button>
						</span>
					</td>
				</tr>
			</table>
		</form>
		<script type='text/javascript' <?php print plugin_flowview_csp_nonce(); ?>>
		function applyFilter() {
			strURL  = 'flowview_devices.php?header=false';
			strURL += '&filter='+escape($('#filter').val());
			loadPageNoHeader(strURL);
		}

		function clearFilter() {
			strURL  = 'flowview_devices.php?clear=true&header=false';
			loadPageNoHeader(strURL);
		}

		$(function() {
			$('#clear').on('click', function() {
				clearFilter();
			});

			$('#listeners').on('submit', function(event) {
				event.preventDefault();
				applyFilter();
			});
		});
		</script>
		</td>
	</tr>
	<?php

	html_end_box();

	$nav = html_nav_bar('flowview_devices.php', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, 10, __('Listeners', 'flowview'), 'page', 'main');

	form_start('flowview_devices.php', 'chk');

	print $nav;

	html_start_box('', '100%', false, 4, 'center', '');

	$display_array = array(
		'name' => array(
			'display' => __('Name', 'flowview'),
			'sort' => 'ASC'
		),
		'cmethod' => array(
			'display' => __('Method', 'flowview'),
			'sort' => 'ASC'
		),
		'bind_address' => array(
			'display' => __('Bind address', 'flowview'),
			'sort' => 'ASC',
			'align' => 'right'
		),
		'allowfrom' => array(
			'display' => __('Allowed From', 'flowview'),
			'sort' => 'ASC',
			'align' => 'right'
		),
		'port' => array(
			'display' => __('Port', 'flowview'),
			'sort' => 'ASC',
			'align' => 'right'
		),
		'protocol' => array(
			'display' => __('Protocol', 'flowview'),
			'sort' => 'ASC',
			'align' => 'right'
		),
		'nosort0' => array(
			'display' => __('Status', 'flowview'),
			'sort' => 'ASC',
			'align' => 'right'
		),
		'nosort1' => array(
			'display' => __('Observed Listen', 'flowview'),
			'tip'   => __('The port security actually observed on the listeners port.', 'flowview'),
			'align' => 'right'
		),
		'nosort2' => array(
			'display' => __('Backlog', 'flowview'),
			'tip'   => __('The Size of the UDP backlog in bytes.', 'flowview'),
			'align' => 'right'
		),
		'streams' => array(
			'display' => __('Streams', 'flowview'),
			'sort' => 'ASC',
			'tip'   => __('The number of inbound connections from various sources.', 'flowview'),
			'align' => 'right'
		),
		'nosort3' => array(
			'display' => __('Stream Versions', 'flowview'),
			'sort' => 'ASC',
			'tip'   => __('The Traffic Flow versions being observed.', 'flowview'),
			'align' => 'right'
		),
		'last_updated' => array(
			'display' => __('Last Updated', 'flowview'),
			'sort' => 'ASC',
			'tip'   => __('The maximum update time from all streams being collected.  This value is updated every 5 minutes.', 'flowview'),
			'align' => 'right'
		),
	);

	html_header_sort_checkbox($display_array, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($result)) {
		$reg_rows = db_fetch_assoc_prepared(
			'SELECT taskname, pid, TIMESTAMPDIFF(SECOND, last_update, NOW()) AS age
			FROM processes WHERE tasktype = ? AND taskid = ?',
			array('flowview', $config['poller_id'])
		);
		$processes = is_array($reg_rows) ? array_rekey($reg_rows, 'taskname', array('pid', 'age')) : array();

		foreach ($result as $row) {
			$status    = '';
			$parts     = array();
			$column    = -1;
			$scolumn   = -1;

			// Each peer refreshes at most once per five minutes.
			$proc_info = flowview_listener_process_status((int) $row['id'], $processes, 600);

			// An idle listener may receive no traffic for several refresh cycles.
			if ($proc_info['known'] && $proc_info['running']) {
				$status = 3;
			} else {
				if ($os == 'freebsd') {
					$status_cmd = flowview_build_listener_status_command($os, $row['port']);
					$column = 3;
					$scolumn = -1;
				} else {
					$status_cmd = flowview_build_listener_status_command($os, $row['port']);
					$column = 4;
					$scolumn = 2;
				}

				if ($status_cmd !== false) {
					$status = shell_exec($status_cmd);

					if ($os != 'freebsd' && empty($status)) {
						$status_cmd = flowview_build_listener_status_command($os, $row['port'], true);
						if ($status_cmd !== false) {
							$status = shell_exec($status_cmd);
							$column = 3;
							$scolumn = 1;
						}
					}
				}

				if (is_string($status)) {
					$parts = preg_split('/[\s]+/', trim($status));
				}

				if ($status != '') {
					$status = 3;
				} else {
					$status = 1;
				}
			}

			if ($row['versions'] == '') {
				$row['versions'] = __('None', 'flowview');
			}

			if ($row['last_updated'] == '') {
				$row['last_updated'] = __('No Connections', 'flowview');
			}

			if ($row['enabled'] == '') {
				$disabled        = true;
				$row['versions'] = __('N/A', 'flowview');
				$row['streams']  = __('N/A', 'flowview');
				$row['observed'] = __('N/A', 'flowview');
			} else {
				$disabled = false;
				$row['observed'] = isset($parts[$column]) ? $parts[$column]:'-';
			}

			if ($scolumn > 0) {
				if (!$disabled) {
					$row['backlog'] = isset($parts[$scolumn]) ? $parts[$scolumn]:'-';
				} else {
					$row['backlog'] = __('N/A', 'flowview');
				}
			} else {
				$row['backlog'] = __('N/A', 'flowview');
			}

			if ($row['allowfrom'] == '0.0.0.0') {
				$row['allowfrom'] = __('All', 'flowview');
			}

			form_alternate_row('line' . $row['id'], true);
			form_selectable_cell('<a class="linkEditMain" href="flowview_devices.php?action=edit&id=' . $row['id'] . '">' . html_escape($row['name']) . '</a>', $row['id']);
			form_selectable_cell(__('Cacti', 'flowview'), $row['id']);
			form_selectable_cell(html_escape($row['bind_address']), $row['id'], '', 'right');
			form_selectable_cell(html_escape($row['allowfrom']), $row['id'], '', 'right');
			form_selectable_cell($row['port'], $row['id'], '', 'right');
			form_selectable_cell($row['protocol'], $row['id'], '', 'right');
			form_selectable_cell(get_colored_device_status($disabled, $status), $row['id'], '', 'right');
			form_selectable_cell($row['observed'], $row['id'], '', 'right');
			form_selectable_cell($row['backlog'], $row['id'], '', 'right');
			form_selectable_cell($row['streams'], $row['id'], '', 'right');
			form_selectable_cell($row['versions'], $row['id'], '', 'right');
			form_selectable_cell($row['last_updated'], $row['id'], '', 'right');
			form_checkbox_cell($row['name'], $row['id']);
			form_end_row();
		}
	} else {
		print "<tr class='even'><td colspan=10><center>" . __('No Flowview Listeners', 'flowview') . '</center></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($result)) {
		print $nav;
	}

	draw_actions_dropdown($flow_actions);

	form_end();
}
