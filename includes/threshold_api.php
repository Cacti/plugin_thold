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
 * Saving, validating, enabling, disabling, acknowledging and removing thresholds.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * delete_old_thresholds - removes thresholds whose backing data source no longer exists (an
 * orphaned data_template_rrd_id), logging each auto-delete before removing it.
 *
 * @return void
 */
function delete_old_thresholds(): void {
	$tholds = db_fetch_assoc('SELECT td.id, td.data_template_rrd_id, td.local_data_id
		FROM thold_data AS td
		LEFT JOIN data_template_rrd AS dtr
		ON dtr.id=td.data_template_rrd_id
		WHERE dtr.local_data_id IS NULL');

	if (cacti_sizeof($tholds)) {
		foreach ($tholds as $thold_data) {
			plugin_thold_log_changes($thold_data['id'], 'deleted', ['message' => 'Auto-delete due to Data Source removal']);

			thold_api_thold_remove($thold_data['id']);
		}
	}
}

/**
 * thold_api_thold_remove - deletes a threshold and its associated contact/daemon-data rows.
 *
 * @param int|string $id The threshold id to remove.
 *
 * @return void
 */
function thold_api_thold_remove(int|string $id): void {
	db_execute_prepared('DELETE FROM thold_data
		WHERE id = ?',
		[$id]);

	db_execute_prepared('DELETE FROM plugin_thold_threshold_contact
		WHERE thold_id = ?',
		[$id]);

	db_execute_prepared('DELETE FROM plugin_thold_daemon_data
		WHERE id = ?',
		[$id]);
}

/**
 * thold_api_thold_template_remove - deletes a threshold template and its contact rows, and
 * detaches any thresholds still referencing it.
 *
 * @param int|string $id The threshold template id to remove.
 *
 * @return void
 */
function thold_api_thold_template_remove(int|string $id): void {
	db_execute_prepared('DELETE FROM thold_template
		WHERE id = ?',
		[$id]);

	db_execute_prepared('DELETE FROM plugin_thold_template_contact
		WHERE template_id = ?',
		[$id]);

	db_execute_prepared('UPDATE thold_data
		SET thold_template_id = 0, template_enabled = "off"
		WHERE thold_template_id = ?',
		[$id]);
}

/**
 * thold_create_new_graph_from_template - handles the "create graph from host template/SNMP index"
 * form submission on the threshold graph-creation page, either delegating to Cacti core's new-
 * graphs UI (to collect the graph selections) or saving the selected graphs once confirmed.
 *
 * @return void
 */
function thold_create_new_graph_from_template(): void {
	if (!isset_request_var('host_id')) {
		$device_id = 0;
	} else {
		$device_id = get_filter_request_var('host_id');
	}

	if (isset_request_var('save_component_graph')) {
		// summarize the 'create graph from host template/snmp index' stuff into an array
		foreach ($_POST as $var => $val) {
			if (preg_match('/^cg_(\d+)$/', $var, $matches)) {
				$selected_graphs['cg'][$matches[1]][$matches[1]] = true;
			} elseif (preg_match('/^cg_g$/', $var)) {
				if (get_request_var('cg_g') > 0) {
					$selected_graphs['cg'][get_request_var('cg_g')][get_request_var('cg_g')] = true;
				}
			} elseif (preg_match('/^sg_(\d+)_([a-f0-9]{32})$/', $var, $matches)) {
				$selected_graphs['sg'][$matches[1]][get_nfilter_request_var('sgg_' . $matches[1])][$matches[2]] = true;
			}
		}

		if (!isset_request_var('host_template_id')) {
			$host_template_id = 0;
		} else {
			$host_template_id = get_filter_request_var('host_template_id');
		}

		if (isset($selected_graphs)) {
			html_graph_new_graphs('thold.php', $device_id, $host_template_id, $selected_graphs);
			exit;
		}
	} elseif (isset_request_var('save_component_new_graphs')) {
		thold_new_graphs_save($device_id);
	}
}

/**
 * save_thold - handles the threshold add/edit form submission: validates and normalizes every
 * submitted field (bounds, triggers, notification lists, CDEF, contacts), then inserts or updates
 * the thold_data row and its associated contact assignments.
 *
 * @global array $banner Used by the underlying save/validation helpers for form messaging.
 *
 * @param string|null $return_url Set, when the submitted values fail validation, to the edit
 *   form the caller should send the browser back to.
 *
 * @return int|string|false|null The saved threshold's id, or false when nothing was saved.
 */
function save_thold(?string &$return_url = null): int|string|false|null {
	global $banner;

	$data_query_id     = get_filter_request_var('data_query_id');
	$data_template_id  = get_filter_request_var('data_template_id');
	$graph_template_id = get_filter_request_var('graph_template_id');
	$host_template_id  = get_filter_request_var('host_template_id');
	$thold_template_id = get_filter_request_var('thold_template_id');
	$template          = null;

	if (isset_request_var('save_component_new_graphs')) {
		// Correct issue where host_id variables comes back as an array
		if (isset_request_var('host_id')) {
			if (is_array(get_nfilter_request_var('host_id'))) {
				$temp = get_nfilter_request_var('host_id');

				foreach ($temp as $t) {
					set_request_var('host_id', input_validate_input_number($t));
				}
			}
		} else {
			$banner = __('The Device ID was not set while trying to create Graph and Threshold', 'thold');
			thold_raise_message($banner, MESSAGE_LEVEL_ERROR);

			return false;
		}

		$device_id = get_filter_request_var('host_id');

		if (!thold_device_allowed($device_id)) {
			$banner = __('Permission Denied', 'thold');
			thold_raise_message($banner, MESSAGE_LEVEL_ERROR);

			return false;
		}

		if (isset_request_var('thold_template_id')) {
			$template = db_fetch_row_prepared('SELECT *
				FROM thold_template
				WHERE id = ?',
				[get_filter_request_var('thold_template_id')]);

			if (!cacti_sizeof($template)) {
				$banner = __('The Threshold Template ID was not found while trying to create Graph and Threshold', 'thold');
				thold_raise_message($banner, MESSAGE_LEVEL_ERROR);
				cacti_log('ERROR: The Threshold Template ID was not found', false, 'THOLD');

				return false;
			}
		} else {
			$banner = __('The Threshold Template ID was not set while trying to create Graph and Threshold', 'thold');
			thold_raise_message($banner, MESSAGE_LEVEL_ERROR);
			cacti_log('ERROR: The Threshold Template ID not set for save', false, 'THOLD');

			return false;
		}

		/**
		 * attempt to see if the graph already exists for this thold
		 * if it's template based.
		 */
		if (isset_request_var('type_id') && get_nfilter_request_var('type_id') == 'template') {
			if (get_filter_request_var('data_query_id') > 0) {
				$local_graph_id = db_fetch_cell_prepared('SELECT gl.id
					FROM graph_local AS gl
					INNER JOIN snmp_query_graph AS sqg
					ON sqg.snmp_query_id = gl.snmp_query_id
					AND sqg.graph_template_id = gl.graph_template_id
					WHERE sqg.id = ?
					AND gl.host_id = ?
					AND gl.snmp_query_id = ?
					AND gl.snmp_index = ?
					ORDER BY id ASC
					LIMIT 1',
					[
						get_filter_request_var('graph_template_id'),
						get_filter_request_var('host_id'),
						get_filter_request_var('data_query_id'),
						get_request_var('snmp_index')
					]
				);

				if ($local_graph_id > 0) {
					$graph_template_id = db_fetch_cell_prepared('SELECT graph_template_id
						FROM graph_local
						WHERE id = ?',
						[$local_graph_id]);

					set_request_var('graph_template_id', $graph_template_id);
				}
			} else {
				$local_graph_id = db_fetch_cell_prepared('SELECT id
					FROM graph_local
					WHERE graph_template_id = ?
					AND host_id = ?
					AND snmp_query_id = ?
					AND snmp_index = ?
					ORDER BY id ASC
					LIMIT 1',
					[
						get_filter_request_var('graph_template_id'),
						get_filter_request_var('host_id'),
						get_filter_request_var('data_query_id'),
						get_request_var('snmp_index')
					]
				);
			}

			if ($local_graph_id > 0) {
				$local_data = db_fetch_row_prepared('SELECT dtr.id, dtr.local_data_id
					FROM data_template_rrd AS dtr
					INNER JOIN graph_templates_item AS gti
					ON gti.task_item_id = dtr.id
					AND gti.local_graph_id = ?',
					[$local_graph_id]);

				if (isset($local_data['local_data_id']) && $local_data['local_data_id'] > 0) {
					set_request_var('local_graph_id', $local_graph_id);
					set_request_var('local_data_id', $local_data['local_data_id']);
					set_request_var('data_template_rrd_id', $local_data['id']);
				}
			}

			set_request_var('thold_per_enabled', 'on');
		}

		if (!isset_request_var('local_graph_id')) {
			$graph_array = thold_new_graphs_save($device_id);

			if ($graph_array !== false) {
				if (isset($graph_array['local_graph_id'])) {
					set_request_var('local_graph_id', $graph_array['local_graph_id']);
				}

				if (empty($data_template_id)) {
					$data_template_id = db_fetch_cell_prepared('SELECT data_template_id
						FROM thold_template
						WHERE id = ?',
						[$thold_template_id]);
				}

				if (isset($graph_array['local_data_id'][$data_template_id])) {
					set_request_var('local_data_id', $graph_array['local_data_id'][$data_template_id]);
				}

				$temp = db_fetch_cell_prepared('SELECT dtr.id
					FROM data_template_rrd AS dtr
					WHERE local_data_id = ?
					AND data_source_name = ?',
					[get_request_var('local_data_id'), $template['data_source_name']]);

				set_request_var('data_template_rrd_id', $temp);
			} else {
				$banner = __('The Graph Creation failed for Threshold Template', 'thold');
				thold_raise_message($banner, MESSAGE_LEVEL_ERROR);
				cacti_log('ERROR: Graph Creation failed for Threshold Template', false, 'THOLD');

				return false;
			}

			set_request_var('thold_per_enabled', 'on');
		}

		if (!isset_request_var('save_autocreate') || get_filter_request_var('save_autocreate') == 1) {
			$autocreated = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM plugin_thold_host
				WHERE host_id = ?
				AND thold_template_id = ?',
				[$device_id, $thold_template_id]);

			if ($autocreated) {
				$thold = db_fetch_cell_prepared('SELECT id
					FROM thold_data
					WHERE local_data_id = ?
					AND local_graph_id = ?
					AND data_template_rrd_id = ?
					AND data_source_name = ?',
					[
						get_request_var('local_data_id'),
						get_request_var('local_graph_id'),
						get_request_var('data_template_rrd_id'),
						$template['data_source_name']
					]
				);

				if ($thold > 0) {
					$banner = __('Threshold was Autocreated due to Device Template mapping', 'thold');
					thold_raise_message($banner, MESSAGE_LEVEL_INFO);

					return $thold;
				}
			}

			set_request_var('thold_enabled', 'on');
		}
	}

	if (isset_request_var('my_host_id')) {
		$device_id = get_filter_request_var('my_host_id');
	} else {
		$device_id = get_filter_request_var('host_id');
	}

	$local_data_id        = get_filter_request_var('local_data_id');
	$local_graph_id       = get_filter_request_var('local_graph_id');
	$data_template_rrd_id = get_filter_request_var('data_template_rrd_id');

	// In cases where a Graph can have multiple RRDtool data sources
	// coming from different RRDfiles, we have to reset the local
	// local_data_id to match the data_template_rrd_id
	if (!empty($data_template_rrd_id)) {
		$local_data_id = db_fetch_cell_prepared('SELECT local_data_id
			FROM data_template_rrd
			WHERE id = ?',
			[$data_template_rrd_id]);
	}

	// Graph permission checks before anything is written:
	//
	//   1. An existing threshold is checked against the graph stored on its row
	//      (or, when the row has none, the graph of its data source), not the
	//      graph in the request.
	//   2. The chosen data source must be on a graph the user may view, and a
	//      graph in the request must be one that data source is on. This applies
	//      to new and existing thresholds. A data source on no graph is refused.
	$posted_id = isset_request_var('id') ? get_filter_request_var('id') : 0;

	if ($posted_id > 0 && !is_thold_allowed($posted_id)) {
		thold_raise_message(__('Permission Denied', 'thold'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	// A data source posted without its data_template_rrd_id is checked the same way
	if (!empty($data_template_rrd_id) || !empty($local_data_id)) {
		// The graphs the edit form offers: every graph that draws any item of the data source.
		$owner_graphs = thold_data_source_graph_ids($local_data_id);

		if ($local_graph_id > 0) {
			// A posted graph must be one the data source lives on, and one the user may view;
			// the threshold is saved against it.
			$owner_allowed = in_array((int) $local_graph_id, $owner_graphs, true) && is_thold_allowed_graph($local_graph_id);
		} else {
			$owner_allowed = false;

			foreach ($owner_graphs as $owner_graph) {
				if (is_thold_allowed_graph($owner_graph)) {
					$owner_allowed = true;

					break;
				}
			}
		}

		if (!cacti_sizeof($owner_graphs) || !$owner_allowed) {
			thold_raise_message(__('Permission Denied', 'thold'), MESSAGE_LEVEL_ERROR);

			return false;
		}
	}

	$template_enabled  = isset_request_var('template_enabled') && get_nfilter_request_var('template_enabled') == 'on' ? 'on' : 'off';
	$thold_per_enabled = isset_request_var('thold_per_enabled') && get_nfilter_request_var('thold_per_enabled') == 'on' ? 'on' : '';

	if ($template_enabled == 'on') {
		if ($local_graph_id > 0 && !is_thold_allowed_graph($local_graph_id)) {
			$banner = __('Permission Denied', 'thold');
			thold_raise_message($banner, MESSAGE_LEVEL_ERROR);

			return false;
		}

		// Another threshold may watch the same data source, so an edited threshold is found by its id
		$data = db_fetch_row_prepared('SELECT id, thold_template_id
			FROM thold_data
			WHERE local_data_id = ?
			AND data_template_rrd_id = ?' . ($posted_id > 0 ? '
			AND id = ?' : ''),
			$posted_id > 0 ? [$local_data_id, $data_template_rrd_id, $posted_id] : [$local_data_id, $data_template_rrd_id]);

		if (empty($data['id']) || empty($data['thold_template_id'])) {
			thold_raise_message(__('The Threshold could not be saved', 'thold'), MESSAGE_LEVEL_ERROR);

			return false;
		}

		if ($posted_id > 0) {
			db_execute_prepared('UPDATE thold_data
				SET template_enabled = "on", thold_per_enabled = ?
				WHERE id = ?',
				[$thold_per_enabled, $posted_id]);
		}

		thold_template_update_threshold($data['id'], $data['thold_template_id']);

		$banner = __('Record Updated', 'thold');

		plugin_thold_log_changes($data['id'], 'modified', ['id' => $data['id'], 'template_enabled' => 'on']);

		thold_raise_message($banner, MESSAGE_LEVEL_INFO);

		return get_filter_request_var('id');
	}

	get_filter_request_var('thold_fail_trigger');
	get_filter_request_var('thold_warning_fail_trigger');

	get_filter_request_var('repeat_alert');

	get_filter_request_var('thold_type');

	get_filter_request_var('time_fail_trigger');
	get_filter_request_var('time_fail_length');
	get_filter_request_var('time_warning_fail_trigger');
	get_filter_request_var('time_warning_fail_length');

	get_filter_request_var('data_type');
	get_filter_request_var('cdef');

	get_filter_request_var('notify_warning');
	get_filter_request_var('notify_alert');

	get_filter_request_var('bl_type');
	get_filter_request_var('bl_ref_time_range');
	get_filter_request_var('bl_fail_trigger');

	get_filter_request_var('syslog_facility');
	get_filter_request_var('syslog_priority');

	$save = [];

	if ($thold_template_id > 0 && !isset_request_var('id')) {
		$save = $template;

		unset($save['id']);
		unset($save['hash']);
		unset($save['suggested_name']);
		unset($save['data_source_id']);
		unset($save['data_template_name']);
		unset($save['data_source_friendly']);
		unset($save['notify_templated']);

		set_request_var('thold_enabled', 'on');
		set_request_var('template_enabled', 'on');
	}

	if (isset_request_var('id')) {
		$save['id'] = get_request_var('id');
	} else {
		$save['id'] = '0';
	}

	if (isset_request_var('snmp_event_category')) {
		set_request_var('snmp_event_category', trim(str_replace(['\\', "'", '"'], '', get_nfilter_request_var('snmp_event_category'))));
	}

	if (isset_request_var('snmp_event_description')) {
		set_request_var('snmp_event_description', trim(str_replace(['\\', "'", '"'], '', get_nfilter_request_var('snmp_event_description'))));
	}

	if (isset_request_var('snmp_event_severity')) {
		get_filter_request_var('snmp_event_severity');
	}

	if (isset_request_var('snmp_event_warning_severity')) {
		get_filter_request_var('snmp_event_warning_severity');
	}

	$data_source_info = ['data_template_id' => null, 'data_source_name' => null];

	if (!empty($data_template_rrd_id)) {
		$data_source_name = db_fetch_cell_prepared('SELECT data_source_name
			FROM data_template_rrd
			WHERE id = ?',
			[$data_template_rrd_id]);

		$data_source_info = db_fetch_row_prepared('SELECT data_template_id, data_source_name
			FROM data_template_rrd
			WHERE id = ?',
			[$data_template_rrd_id]);
	}

	if (!empty($local_graph_id) && empty($graph_template_id)) {
		$graph_template_id = db_fetch_cell_prepared('SELECT graph_template_id
			FROM graph_local
			WHERE id = ?',
			[$local_graph_id]);
	}

	// Take the device from the checked data source (or its graph) rather than
	// from the request: the threshold's host_id is the device used when alerts
	// are evaluated and notifications and commands are built, so it must match
	// the data the threshold watches.
	$resolved_host_id = 0;

	if (!empty($local_data_id)) {
		$resolved_host_id = (int) db_fetch_cell_prepared('SELECT host_id
			FROM data_local
			WHERE id = ?',
			[$local_data_id]);
	}

	if (empty($resolved_host_id) && !empty($local_graph_id)) {
		$resolved_host_id = (int) db_fetch_cell_prepared('SELECT host_id
			FROM graph_local
			WHERE id = ?',
			[$local_graph_id]);
	}

	$save['host_id']              = $resolved_host_id > 0 ? $resolved_host_id : $device_id;
	$save['data_template_rrd_id'] = $data_template_rrd_id;
	$save['local_data_id']        = $local_data_id;

	if ($thold_template_id == 0) {
		$save['thold_enabled'] = 'on';
	} else {
		$save['thold_enabled'] = isset_request_var('thold_enabled') && get_request_var('thold_enabled') == 'on' ? 'on' : 'off';
	}

	$save['thold_per_enabled'] = isset_request_var('thold_per_enabled') && get_request_var('thold_per_enabled') == 'on' ? 'on' : '';

	if ($thold_template_id > 0) {
		$save['thold_template_id'] = $thold_template_id;
	}

	$save['exempt']               = isset_request_var('exempt') ? 'on' : '';
	$save['repeat_alert']         = get_filter_request_var('repeat_alert');
	$save['data_template_id']     = $data_source_info['data_template_id'];
	$save['data_source_name']     = $data_source_info['data_source_name'];

	// Acknowledgment
	if (isset_request_var('acknowledgment')) {
		switch(get_nfilter_request_var('acknowledgment')) {
			case 'none':
				$save['reset_ack']   = '';
				$save['persist_ack'] = '';

				break;
			case 'reset_ack':
				$save['reset_ack']   = 'on';
				$save['persist_ack'] = '';

				break;
			case 'persist_ack':
				$save['reset_ack']   = '';
				$save['persist_ack'] = 'on';

				break;
		}
	} else {
		$save['reset_ack']   = '';
		$save['persist_ack'] = '';
	}

	// Syslog Settings
	$save['syslog_enabled']       = isset_request_var('syslog_enabled') ? 'on' : '';
	$save['syslog_priority']      = get_request_var('syslog_priority');
	$save['syslog_facility']      = get_request_var('syslog_facility');

	// HRULE Settings
	$save['thold_hrule_warning']  = get_nfilter_request_var('thold_hrule_warning');
	$save['thold_hrule_alert']    = get_nfilter_request_var('thold_hrule_alert');
	$save['skipscale']            = isset_request_var('skipscale') ? 'on' : '';

	$save['restored_alert']       = isset_request_var('restored_alert') ? 'on' : '';
	$save['thold_type']           = get_request_var('thold_type');
	$save['template_enabled']     = isset_request_var('template_enabled') && get_nfilter_request_var('template_enabled') == 'on' ? 'on' : 'off';

	// High / Low
	$save['thold_hi']             = trim_round_request_var('thold_hi', 4, 'thold_hi');
	$save['thold_low']            = trim_round_request_var('thold_low', 4, 'thold_low');
	$save['thold_fail_trigger']   = isempty_request_var('thold_fail_trigger') ? read_config_option('alert_trigger') : get_nfilter_request_var('thold_fail_trigger');

	// Time Based
	$save['time_hi']              = trim_round_request_var('time_hi', 4, 'time_hi');
	$save['time_low']             = trim_round_request_var('time_low', 4, 'time_low');
	$save['time_fail_trigger']    = isempty_request_var('time_fail_trigger') ? read_config_option('thold_warning_time_fail_trigger') : get_nfilter_request_var('time_fail_trigger');

	$save['time_fail_length']     = isempty_request_var('time_fail_length') ? (read_config_option('thold_warning_time_fail_length') > 0 ?
		read_config_option('thold_warning_time_fail_length') : 1) : get_nfilter_request_var('time_fail_length');

	// Warning High / Low
	$save['thold_warning_hi']           = trim_round_request_var('thold_warning_hi', 4, 'thold_warning_hi');
	$save['thold_warning_low']          = trim_round_request_var('thold_warning_low', 4, 'thold_warning_low');
	$save['thold_warning_fail_trigger'] = isempty_request_var('thold_warning_fail_trigger') ? read_config_option('alert_trigger') : get_nfilter_request_var('thold_warning_fail_trigger');

	// Warning Time Based
	$save['time_warning_hi']             = trim_round_request_var('time_warning_hi', 4, 'time_warning_hi');
	$save['time_warning_low']            = trim_round_request_var('time_warning_low', 4, 'time_warning_low');
	$save['time_warning_fail_trigger']   = isempty_request_var('time_warning_fail_trigger') ?
		read_config_option('thold_warning_time_fail_trigger') : get_nfilter_request_var('time_warning_fail_trigger');

	$save['time_warning_fail_length']    = isempty_request_var('time_warning_fail_length') ?
		(read_config_option('thold_warning_time_fail_length') > 0 ?
		read_config_option('thold_warning_time_fail_length') : 1) : get_nfilter_request_var('time_warning_fail_length');

	// Baseline
	$save['bl_thold_valid']    = '0';
	$save['bl_type']           = get_filter_request_var('bl_type');
	$save['bl_cf']             = get_nfilter_request_var('bl_cf');
	$save['bl_ref_time_range'] = isempty_request_var('bl_ref_time_range') ? read_config_option('alert_bl_timerange_def') : get_nfilter_request_var('bl_ref_time_range');
	$save['bl_pct_down']       = trim_round_request_var('bl_pct_down', 4, 'bl_pct_down');
	$save['bl_pct_up']         = trim_round_request_var('bl_pct_up', 4, 'bl_pct_up');
	$save['bl_fail_trigger']   = isempty_request_var('bl_fail_trigger') ? read_config_option('alert_bl_trigger') : get_nfilter_request_var('bl_fail_trigger');

	// Notification
	$save['notify_extra']         = get_nfilter_request_var('notify_extra');
	$save['notify_warning_extra'] = get_nfilter_request_var('notify_warning_extra');
	$save['notify_warning']       = get_filter_request_var('notify_warning');
	$save['notify_alert']         = get_filter_request_var('notify_alert');

	// Notes
	$save['notes']          = get_nfilter_request_var('notes');
	$save['external_id']    = get_nfilter_request_var('external_id');
	$save['format_file']    = get_nfilter_request_var('format_file');
	$save['graph_timespan'] = get_nfilter_request_var('graph_timespan');

	// Data Manipulation
	$save['data_type']    = get_nfilter_request_var('data_type');
	$save['percent_ds']   = (isset_request_var('percent_ds')) ? get_nfilter_request_var('percent_ds') : '';
	$save['cdef']         = get_filter_request_var('cdef');
	$save['expression']   = (isset_request_var('expression')) ? get_nfilter_request_var('expression') : '';
	$save['upper_ds']     = (isset_request_var('upper_ds')) ? get_nfilter_request_var('upper_ds') : '';
	$save['show_units']   = isset_request_var('show_units') && get_request_var('show_units') == 'on' ? 'on' : 'off';
	$save['units_suffix'] = get_nfilter_request_var('units_suffix');
	$save['decimals']     = get_nfilter_request_var('decimals');

	// Email Subjects
	$save['email_subject']          = get_nfilter_request_var('email_subject');
	$save['email_subject_warn']     = get_nfilter_request_var('email_subject_warn');
	$save['email_subject_restoral'] = get_nfilter_request_var('email_subject_restoral');

	// Email Bodies
	$save['email_body']          = get_nfilter_request_var('email_body');
	$save['email_body_warn']     = get_nfilter_request_var('email_body_warn');
	$save['email_body_restoral'] = get_nfilter_request_var('email_body_restoral');

	// Command execution
	$save = thold_apply_command_columns($save, 'thold_data');

	// SNMP Information
	$save['snmp_event_category']         = get_nfilter_request_var('snmp_event_category');
	$save['snmp_event_description']      = get_nfilter_request_var('snmp_event_description');
	$save['snmp_event_severity']         = isset_request_var('snmp_event_severity') ? get_nfilter_request_var('snmp_event_severity') : 4;
	$save['snmp_event_warning_severity'] = isset_request_var('snmp_event_warning_severity') ? get_nfilter_request_var('snmp_event_warning_severity') : 3;

	if ($local_graph_id > 0 && $graph_template_id > 0) {
		$save['local_graph_id']    = $local_graph_id;
		$save['graph_template_id'] = $graph_template_id;
	} elseif ($local_graph_id > 0) {
		$save['local_graph_id']    = $local_graph_id;
		$save['graph_template_id'] = $graph_template_id;
	} else {
		$grapharr = db_fetch_row_prepared('SELECT DISTINCT local_graph_id, graph_template_id
			FROM graph_templates_item
			WHERE task_item_id = ?',
			[$save['data_template_rrd_id']]);

		if ($grapharr === false || cacti_count($grapharr) == 0) {
			thold_raise_message(__('Failed to find linked Graph Template Item \'%d\' on Threshold \'%d\'', $save['data_template_rrd_id'], $save['id'], 'thold'), MESSAGE_LEVEL_ERROR);

			return false;
		}

		$save['local_graph_id']    = $grapharr['local_graph_id'];
		$save['graph_template_id'] = $grapharr['graph_template_id'];
	}

	if ($save['local_graph_id'] > 0 && !is_thold_allowed_graph($save['local_graph_id'])) {
		thold_raise_message(__('Permission Denied', 'thold'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	if (isset_request_var('name') && get_nfilter_request_var('name') != '') {
		$name = get_nfilter_request_var('name');
	} else {
		$name = '|data_source_description| [|data_source_name|]';
	}

	$name_cache = thold_expand_string($save, $name);

	$save['name']       = $name;
	$save['name_cache'] = $name_cache;

	$save = api_plugin_hook_function('thold_edit_save_thold', $save);

	if (!thold_validate_save($save, 'thold', thold_request_is_value_free())) {
		$return_url = thold_edit_url($save);

		return false;
	}

	$id = sql_save($save , 'thold_data');

	if (isempty_request_var('id')) {
		set_config_option('time_last_change_thold', time());
	}

	if ($id) {
		if (isset_request_var('notify_accounts') && is_array(get_nfilter_request_var('notify_accounts'))) {
			thold_save_threshold_contacts($id, get_nfilter_request_var('notify_accounts'));
		} elseif (!isset_request_var('notify_accounts')) {
			thold_save_threshold_contacts($id, []);
		}

		if ($thold_template_id > 0 && $save['template_enabled'] == 'on') {
			thold_template_update_threshold($id, $thold_template_id);
		}

		plugin_thold_log_changes($id, 'modified', $save);

		$thold_sql = "SELECT
			td.*, dtd.rrd_step, tt.name AS template_name,
			dtr.data_source_name as data_source, h.hostname,
			h.description, h.notes AS dnotes, h.snmp_engine_id,
			IF(IFNULL(td.`lastread`,'')='',NULL,(td.`lastread` + 0.0)) as `flastread`, td.`lasttime`,
			IF(IFNULL(td.`oldvalue`,'')='',NULL,(td.`oldvalue` + 0.0)) as `foldvalue`, td.`repeat_alert`,
			UNIX_TIMESTAMP() - UNIX_TIMESTAMP(lastchanged) AS `instate`
			FROM thold_data AS td
			INNER JOIN graph_local AS gl
			ON gl.id = td.local_graph_id
			LEFT JOIN graph_templates AS gt
			ON gt.id = gl.graph_template_id
			LEFT JOIN host AS h
			ON h.id = gl.host_id
			LEFT JOIN thold_template AS tt
			ON tt.id = td.thold_template_id
			LEFT JOIN data_template_data AS dtd
			ON dtd.local_data_id = td.local_data_id
			LEFT JOIN data_template_rrd AS dtr
			ON dtr.id = td.data_template_rrd_id
			WHERE td.id = ?";

		$thold = db_fetch_row_prepared($thold_sql, [$id]);

		if ($save['thold_type'] == 1) {
			thold_check_threshold($thold);
		}

		set_request_var('id', $id);
	} else {
		set_request_var('id', '0');

		thold_raise_message(__('The Threshold could not be saved', 'thold'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	if ($save['id'] == 0) {
		$banner = __esc('Created Threshold: %s', $save['name_cache'], 'thold');
	} else {
		$banner = __('Record Updated', 'thold');
	}

	thold_raise_message($banner, MESSAGE_LEVEL_INFO);

	return $id;
}

/**
 * trim_round_request_var - reads a request variable, converts it from its displayed (optionally
 * unit-suffixed) form to a raw numeric value, and rounds it to the given precision.
 *
 * @param string $variable The request variable name to read.
 * @param int $digits The number of decimal digits to round to; 0 skips rounding.
 * @param string $field_name The form field name, passed through to thold_display_to_raw() for
 *   error tracking.
 *
 * @return string|float The rounded raw value, '0' for a literal zero, or an empty string when unset.
 */
function trim_round_request_var(string $variable, int $digits = 0, string $field_name = ''): string|float {
	$variable = trim(get_nfilter_request_var($variable));

	if (!empty($variable)) {
		$variable = thold_display_to_raw($variable, $field_name);
	}

	if ($variable == '0') {
		return '0';
	}

	if (empty($variable)) {
		return '';
	}

	if ($digits > 0) {
		return round($variable, $digits);
	} else {
		return $variable;
	}
}

/**
 * thold_save_threshold_contacts - replaces a threshold's notification contact assignments with
 * the given list.
 *
 * @param int|string $id The threshold id to update contacts for.
 * @param array $contacts The contact ids to assign to the threshold.
 *
 * @return void
 */
function thold_save_threshold_contacts(int|string $id, array $contacts): void {
	db_execute_prepared('DELETE
		FROM plugin_thold_threshold_contact
		WHERE thold_id = ?',
		[$id]);

	foreach ($contacts as $contact) {
		db_execute_prepared('INSERT INTO plugin_thold_threshold_contact
			(thold_id, contact_id)
			VALUES (?, ?)',
			[$id, $contact]);
	}
}

/**
 * thold_validation_error - appends one validation message to the banner and marks the form fields
 * it concerns as being in error.
 *
 * @param string $banner The accumulated validation messages, separated by '<br>'; updated in place.
 * @param string $message The translated message to append.
 * @param array $fields The names of the form fields to highlight.
 *
 * @return void
 */
function thold_validation_error(string &$banner, string $message, array $fields): void {
	$banner .= ($banner != '' ? '<br>' : '') . $message;

	foreach ($fields as $field) {
		$_SESSION['sess_error_fields'][$field] = $field;
	}
}

/**
 * thold_validate_save - validates a submitted threshold/template save against its type's rules
 * (hi/lo, baseline deviation, or time-based bound/trigger consistency), raising a UI error
 * message and flagging the offending fields when invalid.
 *
 * @param array $save The submitted threshold/template data to validate.
 * @param string $type Which entity is being validated: 'thold_template' or 'thold'.
 * @param bool $skip_new Let a new threshold (empty id) through unvalidated. Only for the
 *   wizard's empty first save, which carries no values of the user's.
 *
 * @return bool True when valid (or when validation is skipped for a new threshold);
 *   false when one or more rules failed.
 */
function thold_validate_save(array $save, string $type = 'thold_template', bool $skip_new = false): bool {
	/**
	 * Type Types:
	 * 0 - Hi / Low
	 * 1 - Baseline Deviation
	 * 2 - Time Based
	 */
	$banner = '';

	/**
	 * The non-templated wizard's 'Create' step posts only the device, graph
	 * and data source, saves an empty threshold, and then opens it in the
	 * edit form, so that first save carries no values to validate. Every
	 * other new threshold, such as one created from Console > Data Sources,
	 * is validated like an edit (#691).
	 */
	if ($type == 'thold' && empty($save['id']) && $skip_new) {
		return true;
	}

	if (!isset($save['thold_type']) || $save['thold_type'] === '') {
		thold_raise_message(__('Unknown Threshold Type!', 'thold'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	if ($save['thold_type'] == 0) {
		/**
		 * Hi / Low Checks
		 *
		 * Alert must always be set except when first creating a thold!
		 */
		if (isset($save['thold_hi'])) {
			if ($save['thold_hi'] == '' && $save['thold_low'] == '') {
				thold_validation_error($banner, __('You must specify either \'High Alert Threshold\' or \'Low Alert Threshold\' or both!', 'thold'), ['thold_hi', 'thold_low']);
			}

			if ($save['thold_hi'] != '' && $save['thold_low'] != '' && $save['thold_low'] >= $save['thold_hi']) {
				thold_validation_error($banner, __('Impossible threshold: \'High Alert Threshold\' smaller than the \'Low Alert Threshold\'!', 'thold'), ['thold_hi', 'thold_low']);
			}

			// Warning is optional.  Check if set!
			if ($save['thold_warning_hi'] != '' || $save['thold_warning_low'] != '') {
				if ($save['thold_warning_hi'] != '' && $save['thold_warning_low'] != '' && $save['thold_warning_low'] >= $save['thold_warning_hi']) {
					thold_validation_error($banner, __('Impossible threshold: \'High Warning Threshold\' smaller than the \'Low Warning Threshold\'!', 'thold'), ['thold_warning_hi', 'thold_warning_low']);
				}

				if (!empty($save['thold_warning_hi']) && $save['thold_hi'] <= $save['thold_warning_hi']) {
					thold_validation_error($banner, __('Impossible threshold: \'High Warning Threshold\' larger than the \'High Alert Threshold\'!', 'thold'), ['thold_hi', 'thold_warning_hi']);
				}

				if (!empty($save['thold_warning_low']) && $save['thold_low'] >= $save['thold_warning_low']) {
					thold_validation_error($banner, __('Impossible threshold: \'Low Alert Threshold\' larger than the \'Low Warning Threshold\'!', 'thold'), ['thold_low', 'thold_warning_low']);
				}
			}
		}
	} elseif ($save['thold_type'] == 1) {
		/**
		 * Baseline Deviation Checks
		 *
		 * The initial template creation is always hi/low.  So, we
		 * do not require an isset in this section.
		 */

		if (empty($save['bl_ref_time_range']) || $save['bl_ref_time_range'] <= 0) {
			thold_validation_error($banner, __('Time reference in the past must be set to positive integer value!', 'thold'), ['bl_ref_time_range']);
		}

		if (empty($save['bl_pct_down']) && empty($save['bl_pct_up'])) {
			thold_validation_error($banner, __('You must specify either \'Baseline Deviation UP\' or \'Baseline Deviation DOWN\' or both!', 'thold'), ['bl_pct_up', 'bl_pct_down']);
		}
	} elseif ($save['thold_type'] == 2) {
		/**
		 * Time Based Checks
		 *
		 * The initial template creation is always hi/low.  So, we
		 * do not require an isset in this section.
		 */
		if ($save['time_hi'] == '' && $save['time_low'] == '') {
			thold_validation_error($banner, __('You must specify either \'High Alert Threshold\' or \'Low Alert Threshold\' or both!', 'thold'), ['time_hi', 'time_low']);
		}

		if ($save['time_hi'] != '' && $save['time_low'] != '' && $save['time_low'] >= $save['time_hi']) {
			thold_validation_error($banner, __('Impossible threshold: \'High Alert Threshold\' smaller than the \'Low Alert Threshold\'', 'thold'), ['time_hi', 'time_low']);
		}

		if (empty($save['time_fail_trigger']) || $save['time_fail_trigger'] <= 0) {
			thold_validation_error($banner, __('Impossible threshold: The Alert Trigger Count must be greater or eval to 1!', 'thold'), ['time_fail_trigger']);
		}

		if ($save['time_fail_length'] < $save['time_fail_trigger']) {
			thold_validation_error($banner, __('Impossible threshold: The Alert Trigger Count must be less than or equal to the Trigger Count or eval to 1!', 'thold'), ['time_fail_length', 'time_fail_trigger']);
		}

		// Warning is optional.  Check if set!
		if ($save['time_warning_hi'] != '' || $save['time_warning_low'] != '') {
			if ($save['time_warning_hi'] != '' && $save['time_warning_low'] != '' && $save['time_warning_low'] >= $save['time_warning_hi']) {
				thold_validation_error($banner, __('Impossible threshold: \'High Warning Threshold\' smaller than the \'Low Warning Threshold\'!', 'thold'), ['time_warning_hi', 'time_warning_low']);
			}

			if (empty($save['time_warning_fail_trigger']) || $save['time_warning_fail_trigger'] <= 0) {
				thold_validation_error($banner, __('Impossible threshold: The Warning Trigger Count must be greater or eval to 1!', 'thold'), ['time_warning_fail_trigger']);
			}

			if ($save['time_warning_fail_length'] < $save['time_warning_fail_trigger']) {
				thold_validation_error($banner, __('Impossible threshold: The Warning Trigger Count must be less than or equal to the Trigger Count or eval to 1!', 'thold'), ['time_warning_fail_trigger', 'time_warning_fail_length']);
			}

			if (!empty($save['time_warning_hi']) && $save['time_hi'] <= $save['time_warning_hi']) {
				thold_validation_error($banner, __('Impossible threshold: \'High Warning Threshold\' larger than the \'High Alert Threshold\'!', 'thold'), ['time_hi', 'time_warning_hi']);
			}

			if (!empty($save['time_warning_low']) && $save['time_low'] >= $save['time_warning_low']) {
				thold_validation_error($banner, __('Impossible threshold: \'Low Warning Threshold\' smaller than the \'Low Alert Threshold\'!', 'thold'), ['time_low', 'time_warning_low']);
			}
		}
	} else {
		$banner .= ($banner != '' ? '<br>' : '') . __('Unknown Threshold Type!', 'thold');
	}

	if ($banner != '') {
		thold_raise_message($banner, MESSAGE_LEVEL_ERROR);

		return false;
	}

	return true;
}

/**
 * thold_request_is_value_free - whether a threshold save request carries no threshold values.
 *
 * The non-templated wizard's 'Create' step posts only the device, graph and data source.
 * Any request that submits a threshold type or a limit, trigger or baseline value came from
 * the edit form (or was crafted) and must be validated, even when thold_type was dropped.
 *
 * @return bool True when none of the threshold value fields were submitted with a value.
 */
function thold_request_is_value_free(): bool {
	$fields = [
		'thold_type',
		'thold_hi', 'thold_low', 'thold_fail_trigger',
		'thold_warning_hi', 'thold_warning_low', 'thold_warning_fail_trigger',
		'time_hi', 'time_low', 'time_fail_trigger', 'time_fail_length',
		'time_warning_hi', 'time_warning_low', 'time_warning_fail_trigger', 'time_warning_fail_length',
		'bl_pct_up', 'bl_pct_down', 'bl_ref_time_range', 'bl_fail_trigger',
	];

	foreach ($fields as $field) {
		if (isset_request_var($field) && trim((string) get_nfilter_request_var($field)) !== '') {
			return false;
		}
	}

	return true;
}

/**
 * thold_edit_url - the edit form a threshold save is sent back to when it fails validation.
 *
 * A saved threshold reopens by id. A new one has no id yet, so it reopens from the data
 * source, graph and device it was being created for: thold_edit() needs all five to draw
 * an empty form, and "&id=" alone gives a blank page.
 *
 * @param array $save The threshold save array that failed validation.
 *
 * @return string A thold.php URL relative to the plugin directory.
 */
function thold_edit_url(array $save): string {
	if (!empty($save['id'])) {
		return 'thold.php?action=edit&header=false&id=' . (int) $save['id'];
	}

	$url = 'thold.php?action=edit&header=false';

	foreach (['local_data_id', 'local_graph_id', 'host_id', 'data_template_id', 'data_template_rrd_id', 'thold_template_id'] as $column) {
		$url .= '&' . $column . '=' . (isset($save[$column]) ? (int) $save[$column] : 0);
	}

	return $url;
}

/**
 * thold_safe_redirect_target - vets a session- or referrer-supplied return URL
 * before it is used in a Location header. Only relative URLs and http(s) URLs
 * for the current host are accepted; anything else, including any URL that
 * contains a backslash, yields the fallback.
 *
 * @param mixed  $url      The candidate return URL.
 * @param string $fallback The URL to use when the candidate is empty or unsafe.
 *
 * @return string The URL to redirect to.
 */
function thold_safe_redirect_target(mixed $url, string $fallback): string {
	$url = (string) $url;

	// Browsers treat a backslash as a slash, so "/\host" would become "//host".
	if (str_contains($url, '\\') || stripos($url, '%5c') !== false) {
		return $fallback;
	}

	$url = trim(sanitize_uri($url));

	if ($url === '' || str_contains($url, '\\') || stripos($url, '%5c') !== false) {
		return $fallback;
	}

	// Browsers drop tabs and other control characters inside a URL, so "/\t/host" would become "//host".
	if (preg_match('/[\x00-\x1f\x7f]/', $url)) {
		return $fallback;
	}

	$parts = parse_url($url);

	if ($parts === false) {
		return $fallback;
	}

	if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
		return $fallback;
	}

	if (isset($parts['host'])) {
		$host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

		if (!isset($_SERVER['HTTP_HOST']) || strcasecmp($host, $_SERVER['HTTP_HOST']) !== 0) {
			return $fallback;
		}
	} elseif (isset($parts['scheme']) || str_starts_with($url, '//')) {
		return $fallback;
	}

	return $url;
}

/**
 * thold_request_is_post - reports whether the current request was submitted with the POST method.
 * Cacti's CSRF guard only validates the token on POST requests, so every state-changing action
 * must refuse to run on any other method.
 *
 * @return bool True when the request method is POST.
 */
function thold_request_is_post(): bool {
	return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
}

/**
 * thold_state_change_blocked - reports whether a requested action changes state but did not arrive
 * by POST, so that the caller must refuse it rather than run it without a CSRF token check.
 *
 * @param mixed $action        The requested action.
 * @param array $state_actions The actions of the page that change state.
 *
 * @return bool True when the action changes state and the request is not a POST.
 */
function thold_state_change_blocked(mixed $action, array $state_actions): bool {
	if (!is_string($action) || !in_array($action, $state_actions, true)) {
		return false;
	}

	return !thold_request_is_post();
}

/**
 * thold_bulk_action_blocked - reports whether a list page's bulk action (a drp_action submit) did
 * not arrive by POST, so that the page must refuse it rather than run it without a CSRF token
 * check.
 *
 * @return bool True when a bulk action was requested and the request is not a POST.
 */
function thold_bulk_action_blocked(): bool {
	return isset_request_var('drp_action') && !thold_request_is_post();
}

/**
 * thold_device_allowed - reports whether the current user may manage the given device, using
 * Cacti's per-device permission check. Fails closed when the core check is unavailable.
 *
 * @param mixed $host_id The device id.
 *
 * @return bool True when the device exists in the user's permitted device set.
 */
function thold_device_allowed(mixed $host_id): bool {
	if (!is_numeric($host_id) || (int) $host_id <= 0 || !function_exists('is_device_allowed')) {
		return false;
	}

	return (bool) is_device_allowed((int) $host_id);
}

/**
 * thold_notify_list_device_thresholds - returns the thresholds on a device whose notification
 * lists a notification list change may set: those not notified by their template, and only those
 * the user may view, in one query through get_allowed_thresholds().
 *
 * @param int $host_id The device id.
 *
 * @return array<int, int> The threshold ids.
 */
function thold_notify_list_device_thresholds(int $host_id): array {
	$total = 0;
	$rows  = get_allowed_thresholds('td.host_id = ? AND (tt.notify_templated = "" OR tt.notify_templated IS NULL)', 'td.id', '', $total, 0, 0, [$host_id]);

	return array_map('intval', array_column($rows, 'id'));
}

/**
 * thold_notify_list_set_device - associates a notification list with a device, or removes it,
 * as the Devices tab of a notification list does. The device's own settings are always changed;
 * its thresholds are changed only where the user may view them.
 *
 * @param int  $list_id        The notification list id.
 * @param int  $host_id        The device id, already checked with thold_device_allowed().
 * @param bool $associate      True to associate the list, false to remove it.
 * @param int  $send_email     The device's global/list election (thold_send_email).
 * @param int  $warning_action 0 leaves warning lists alone, 1 sets the list and clears the extra
 *                             warning addresses, 2 sets the list only. On removal, any non-zero
 *                             value clears thresholds that use this list.
 * @param int  $alert_action   As $warning_action, for alert lists; 1 also removes the legacy
 *                             threshold contacts.
 *
 * @return bool Whether every statement succeeded.
 */
function thold_notify_list_set_device(int $list_id, int $host_id, bool $associate, int $send_email, int $warning_action, int $alert_action): bool {
	$ok = (bool) db_execute_prepared('UPDATE host
		SET thold_host_email = ?
		WHERE id = ?
		AND deleted = ""',
		[($associate ? $list_id : 0), $host_id]);

	$ok = db_execute_prepared('UPDATE host
		SET thold_send_email = ?
		WHERE id = ?
		AND deleted = ""',
		[$send_email, $host_id]) && $ok;

	$ids = thold_notify_list_device_thresholds($host_id);

	if (!cacti_sizeof($ids)) {
		return $ok;
	}

	$marks = implode(', ', array_fill(0, cacti_sizeof($ids), '?'));
	$in    = "id IN ($marks)";

	if ($warning_action > 0) {
		if ($associate) {
			$ok = db_execute_prepared("UPDATE thold_data SET notify_warning = ? WHERE $in", array_merge([$list_id], $ids)) && $ok;

			if ($warning_action == 1) {
				$ok = db_execute_prepared("UPDATE thold_data SET notify_warning_extra = '' WHERE $in", $ids) && $ok;
			}
		} else {
			$ok = db_execute_prepared("UPDATE thold_data SET notify_warning = 0 WHERE $in AND notify_warning = ?", array_merge($ids, [$list_id])) && $ok;
		}
	}

	if ($alert_action > 0) {
		if ($associate) {
			$ok = db_execute_prepared("UPDATE thold_data SET notify_alert = ? WHERE $in", array_merge([$list_id], $ids)) && $ok;

			if ($alert_action == 1) {
				$ok = db_execute_prepared("UPDATE thold_data SET notify_extra = '' WHERE $in", $ids) && $ok;

				// remove legacy contacts
				$ok = db_execute_prepared("DELETE FROM plugin_thold_threshold_contact WHERE thold_id IN ($marks)", $ids) && $ok;
			}
		} else {
			$ok = db_execute_prepared("UPDATE thold_data SET notify_alert = 0 WHERE $in AND notify_alert = ?", array_merge($ids, [$list_id])) && $ok;
		}
	}

	return $ok;
}

/**
 * thold_notify_list_devices - returns one page of the devices the Devices tab of a notification
 * list shows, through Cacti's get_allowed_devices() so that only devices the user may view are
 * listed and counted.
 *
 * @param array<string, mixed> $filter     The tab's filter: rfilter, site_id, host_template_id
 *                                         and associated, as the request validation stored them.
 * @param int                  $list_id    The notification list id.
 * @param string               $sql_order  The order from thold_get_order_by(), without ORDER BY,
 *                                         over description, site_name, id, status and hostname.
 * @param int                  $rows       Rows per page.
 * @param int                  $page       The page number, from 1.
 * @param int                  $total_rows Set to the number of matching devices.
 *
 * @return array<int, array<string, mixed>> The device rows, each with its site_name.
 */
function thold_notify_list_devices(array $filter, int $list_id, string $sql_order, int $rows, int $page, int &$total_rows): array {
	$where = [];

	if (strlen((string) $filter['rfilter'])) {
		$where[] = '(h.hostname ' . thold_rlike_clause((string) $filter['rfilter']) . ' OR h.description ' . thold_rlike_clause((string) $filter['rfilter']) . ')';
	}

	foreach (['site_id', 'host_template_id'] as $column) {
		if ($filter[$column] != '-1' && $filter[$column] != '') {
			$where[] = 'h.' . $column . ' = ' . (int) $filter[$column];
		}
	}

	if ($filter['associated'] != 'false') {
		$where[] = '(h.thold_send_email > 1 AND h.thold_host_email = ' . $list_id . ')';
	}

	// get_allowed_devices() returns host rows only, so sort by the site name through a subquery
	$sql_order = str_replace('`site_name`', '(SELECT s.name FROM sites AS s WHERE s.id = h1.site_id)', $sql_order);

	$total_rows = 0;
	$hosts      = get_allowed_devices(implode(' AND ', $where), $sql_order, ($rows * (max(1, $page) - 1)) . ',' . $rows, $total_rows);

	if (!is_array($hosts) || !cacti_sizeof($hosts)) {
		return [];
	}

	$sites = array_rekey(db_fetch_assoc('SELECT id, name FROM sites'), 'id', 'name');

	foreach ($hosts as &$host) {
		$host['site_name'] = $sites[$host['site_id']] ?? '';
	}

	return $hosts;
}

/**
 * thold_command_columns - returns the threshold and threshold template columns holding the
 * commands that are run on a high breach, a low breach and a restoral.
 *
 * @return array<int, string> The command column names.
 */
function thold_command_columns(): array {
	return ['trigger_cmd_high', 'trigger_cmd_low', 'trigger_cmd_norm'];
}

/**
 * thold_user_can_manage_commands - reports whether the current user may set the commands that a
 * threshold runs. The commands run on the Cacti server, so on the web they are reserved to users
 * who hold Cacti's Settings realm, and only while command execution is enabled. The command line
 * runs as the Cacti administrator and is always allowed.
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return bool True when the user may add or change threshold commands.
 */
function thold_user_can_manage_commands(): bool {
	global $config;

	if (is_array($config) && array_key_exists('is_web', $config) && !$config['is_web']) {
		return true;
	}

	if (read_config_option('thold_enable_scripts') != 'on') {
		return false;
	}

	return function_exists('api_user_realm_auth') && (bool) api_user_realm_auth('settings.php');
}

/**
 * thold_apply_command_columns - sets the command columns of a threshold or threshold template
 * being saved. A user who may manage commands saves the submitted commands; for anyone else the
 * submitted commands are ignored, an existing row keeps its stored commands, and a new row keeps
 * the commands it was seeded with (from its template), or none. The same holds for a submitted
 * command that has a replacement tag where its value cannot be passed as text.
 *
 * @param array  $save  The row being saved, with its 'id' (0 or empty for a new row).
 * @param string $table The table being saved: 'thold_data' or 'thold_template'.
 *
 * @return array The row with its command columns set.
 */
function thold_apply_command_columns(array $save, string $table): array {
	$columns = thold_command_columns();
	$refused = [];

	if (thold_user_can_manage_commands()) {
		foreach ($columns as $column) {
			$command = (string) get_nfilter_request_var($column);
			$problem = thold_check_command($command)->problem();

			if ($problem == '') {
				$save[$column] = $command;
			} else {
				$refused[] = $column;

				raise_message('thold_' . $column, __esc('The command \'%s\' was not saved: %s', $command, thold_command_problem_text($problem), 'thold'), MESSAGE_LEVEL_ERROR);
			}
		}

		if (!cacti_sizeof($refused)) {
			return $save;
		}

		$columns = $refused;
	}

	$stored = [];

	if (in_array($table, ['thold_data', 'thold_template'], true) && !empty($save['id'])) {
		$stored = db_fetch_row_prepared('SELECT trigger_cmd_high, trigger_cmd_low, trigger_cmd_norm
			FROM ' . $table . '
			WHERE id = ?',
			[$save['id']]);
	}

	foreach ($columns as $column) {
		if (is_array($stored) && array_key_exists($column, $stored)) {
			$save[$column] = $stored[$column];
		} elseif (!isset($save[$column])) {
			$save[$column] = '';
		}
	}

	return $save;
}

/**
 * thold_post_action_script - returns the JavaScript that defines tholdPostAction(url), which
 * submits a state-changing action as a POST form carrying Cacti's CSRF token instead of
 * following a GET link. The query string of the URL becomes the form fields.
 *
 * @return string JavaScript source to embed in a nonce-bearing script element.
 */
function thold_post_action_script(): string {
	return "function tholdPostAction(url) {
		var parts = String(url).split('?');
		var form  = $('<form>', {method: 'post', action: parts[0]});
		var name  = (typeof csrfMagicName !== 'undefined' ? csrfMagicName : '__csrf_magic');

		form.append($('<input>', {type: 'hidden', name: name, value: csrfMagicToken}));

		if (parts.length > 1) {
			new URLSearchParams(parts.slice(1).join('?')).forEach(function(value, key) {
				form.append($('<input>', {type: 'hidden', name: key, value: value}));
			});
		}

		form.appendTo('body');
		form[0].submit();
	}";
}

/**
 * thold_threshold_enable - enables a threshold (per-threshold enable flag) and resets its fail
 * counters/alert state, subject to the caller's realm authorization.
 *
 * @param int|string|null $id The threshold id to enable.
 *
 * @return void
 */
function thold_threshold_enable(int|string|null $id): void {
	if (api_user_realm_auth('thold.php') && is_thold_allowed($id)) {
		db_execute_prepared("UPDATE thold_data
			SET thold_per_enabled = 'on',
			thold_fail_count = 0,
			thold_warning_fail_count = 0,
			bl_fail_count = 0,
			thold_alert = 0,
			bl_alert = 0
			WHERE id = ?",
			[$id]);
	}
}

/**
 * thold_threshold_disable - disables a threshold (per-threshold enable flag) and resets its fail
 * counters/alert state, subject to the caller's realm authorization.
 *
 * @param int|string|null $id The threshold id to disable.
 *
 * @return void
 */
function thold_threshold_disable(int|string|null $id): void {
	if (api_user_realm_auth('thold.php') && is_thold_allowed($id)) {
		db_execute_prepared("UPDATE thold_data
			SET thold_per_enabled = '',
			thold_fail_count = 0,
			thold_warning_fail_count = 0,
			bl_fail_count = 0,
			thold_alert = 0,
			bl_alert = 0
			WHERE id = ?",
			[$id]);
	}
}

/**
 * thold_threshold_ack_prompt - renders the confirmation form (with an optional operator comment
 * field) shown before acknowledging a threshold.
 *
 * @param int|string|null $id The threshold id being acknowledged.
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return void
 */
function thold_threshold_ack_prompt(int|string|null $id): void {
	global $config;

	$name = null;

	if (api_user_realm_auth('thold.php') && is_thold_allowed($id)) {
		$name = db_fetch_cell_prepared('SELECT name_cache FROM thold_data WHERE id = ?', [$id]);
	}

	general_header();
	thold_tabs();

	if ($name === false || $name === null) {
		html_start_box(__('Acknowledge Threshold', 'thold'), '60%', '', '3', 'center', '');
		print '<tr><td>' . __esc('Threshold unavailable.', 'thold') . '</td></tr>';
		html_end_box();
		bottom_footer();

		return;
	}

	form_start($config['url_path'] . 'plugins/thold/thold_graph.php');

	html_start_box(__('Acknowledge Threshold', 'thold'), '60%', '', '3', 'center', '');

	$message = __('Click \'Continue\' to Acknowledge the following Threshold(s).', 'thold');
	$button  = __esc('Acknowledge Threshold(s)', 'thold');

	print "<tr>
		<td colspan='2'>
			<p>$message</p>
			<ul><li>" . html_escape($name) . "</li></ul>
		</td>
	</tr>";

	print "<tr><td colspan='2'><p><label for='message'>" . __esc('Operator Message:', 'thold') . "</label><br><textarea class='tholdOperatorMessage ui-state-default ui-corner-all' aria-multiline='true' rows='2' id='message' name='message'></textarea></p></td></tr>";

	$save_html = "<input type='button' id='thold_ack_cancel' class='ui-button ui-corner-all ui-widget' value='" . __esc('Cancel', 'thold') . "'>";

	if (!empty($button)) {
		$save_html .= "&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue', 'thold') . "' title='$button'>";
	}

	print "<tr>
		<td colspan='2' class='saveRow'>
			<input type='hidden' name='action' value='ack_confirm'>
			<input type='hidden' name='threshold_id' value='$id'>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	print "<script type='text/javascript' " . plugin_thold_csp_nonce() . ">
		$('#thold_ack_cancel').on('click', function() {
			cactiReturnTo();
		});
	</script>";

	bottom_footer();
}

/**
 * thold_threshold_ack - acknowledges a threshold (clearing its acknowledgment flag) and records
 * the acknowledgment, subject to the caller's realm authorization and graph permissions.
 *
 * @param int|string|null $id The threshold id to acknowledge.
 *
 * @return bool True when the caller may change the threshold and the change ran.
 */
function thold_threshold_ack(int|string|null $id): bool {
	if (api_user_realm_auth('thold.php')) {
		if (is_thold_allowed($id)) {
			plugin_thold_log_changes($id, 'acknowledge_threshold', ['id' => $id]);

			db_execute_prepared('UPDATE thold_data
				SET acknowledgment = ""
				WHERE id = ?',
				[$id]);

			ack_logging($id, get_request_var('message'));

			return true;
		}
	}

	return false;
}

/**
 * thold_threshold_suspend_ack - clears a threshold's acknowledgment flag (only when the threshold
 * is configured to auto-reset acknowledgment), subject to the caller's realm authorization and
 * graph permissions.
 *
 * @param int|string|null $id The threshold id to update.
 *
 * @return bool True when the caller may change the threshold and the change ran.
 */
function thold_threshold_suspend_ack(int|string|null $id): bool {
	if (api_user_realm_auth('thold.php')) {
		if (is_thold_allowed($id)) {
			plugin_thold_log_changes($id, 'suspend_acknowledge_threshold', ['id' => $id]);

			db_execute_prepared('UPDATE thold_data
				SET acknowledgment=""
				WHERE id = ?
				AND reset_ack = "on"',
				[$id]);

			return true;
		}
	}

	return false;
}

/**
 * thold_threshold_resume_ack - re-applies acknowledgment to a still-alerting threshold configured
 * to auto-reset acknowledgment, subject to the caller's realm authorization and graph permissions.
 *
 * @param int|string|null $id The threshold id to update.
 *
 * @return bool True when the caller may change the threshold and the change ran.
 */
function thold_threshold_resume_ack(int|string|null $id): bool {
	if (api_user_realm_auth('thold.php')) {
		if (is_thold_allowed($id)) {
			plugin_thold_log_changes($id, 'resume_acknowledge_threshold', ['id' => $id]);

			db_execute_prepared('UPDATE thold_data
				SET acknowledgment="on"
				WHERE id = ?
				AND thold_alert > 0
				AND reset_ack = "on"',
				[$id]);

			return true;
		}
	}

	return false;
}

/**
 * thold_prune_old_data - removes thresholds, logs, and failed-host records left orphaned by
 * deleted devices/graphs, and purges old processed notification_queue entries.
 *
 * @return void
 */
function thold_prune_old_data(): void {
	// Remove failed entries from removed devices
	db_execute('DELETE pthf
		FROM plugin_thold_host_failed AS pthf
		LEFT JOIN host AS h
		ON pthf.host_id = h.id
		WHERE h.id IS NULL');

	if (db_affected_rows() > 0) {
		set_config_option('time_last_change_thold_device', time());
	}

	$queue = read_config_option('thold_notification_queue');

	// Remove log entries from removed devices
	db_execute('DELETE ptl
		FROM plugin_thold_log AS ptl
		LEFT JOIN host AS h
		ON ptl.host_id = h.id
		WHERE h.id IS NULL');

	if (db_affected_rows() > 0) {
		set_config_option('time_last_change_thold_log', time());
		set_config_option('time_last_change_thold', time());
	}

	// Remove thresholds from removed devices
	db_execute('DELETE td
		FROM thold_data AS td
		LEFT JOIN host AS h
		ON td.host_id = h.id
		WHERE h.id IS NULL');

	if (db_affected_rows() > 0) {
		set_config_option('time_last_change_thold', time());
	}

	// Remove thresholds from removed graphs
	db_execute('DELETE td
		FROM thold_data AS td
		LEFT JOIN graph_local AS gl
		ON td.local_graph_id = gl.id
		WHERE gl.id IS NULL');

	if (db_affected_rows() > 0) {
		set_config_option('time_last_change_thold', time());
	}

	if ($queue == 'on') {
		db_execute('DELETE FROM notification_queue
			WHERE event_processed = 1
			AND event_processed_time < FROM_UNIXTIME(UNIX_TIMESTAMP()-3600)');

		if (db_affected_rows() > 0) {
			db_execute('OPTIMIZE TABLE notification_queue');
		}
	}
}
