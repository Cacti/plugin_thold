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
 * Threshold Templates: creating thresholds from them, updating, autocreate and import.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_save_template_contacts - replaces a threshold template's notification contact
 * assignments with the given list.
 *
 * @param int|string $id The threshold template id to update contacts for.
 * @param array $contacts The contact ids to assign to the template.
 *
 * @return void
 */
function thold_save_template_contacts(int|string $id, array $contacts): void {
	db_execute_prepared('DELETE
		FROM plugin_thold_template_contact
		WHERE template_id = ?',
		[$id]);

	if (!empty($contacts)) {
		foreach ($contacts as $contact) {
			db_execute_prepared('INSERT INTO plugin_thold_template_contact
				(template_id, contact_id)
				VALUES (?, ?)',
				[$id, $contact]);
		}
	}
}

// populate the save structure from a thold template
/**
 * thold_create_thold_save_from_template - copies a threshold template's settings (bounds,
 * triggers, notification, CDEF, syslog, commands, acknowledgment, subjects/bodies, SNMP, notes)
 * into a threshold save array as the starting point for a template-derived threshold.
 *
 * @param array $save The in-progress threshold save array to populate.
 * @param array $template The threshold template row to copy settings from.
 *
 * @return array The populated threshold save array.
 */
function thold_create_thold_save_from_template(array $save, array $template): array {
	// General Settings
	$save['name']              = $template['suggested_name'];
	$save['data_template_id']  = $template['data_template_id'];
	$save['data_source_name']  = $template['data_source_name'];
	$save['thold_template_id'] = $template['id'];
	$save['template_enabled']  = 'on';
	$save['thold_enabled']     = $template['thold_enabled'];
	$save['thold_type']        = $template['thold_type'];

	// Additional General
	$save['thold_alert']    = 0;
	$save['restored_alert'] = $template['restored_alert'];
	$save['repeat_alert']   = $template['repeat_alert'];
	$save['exempt']         = $template['exempt'];

	// Alert High/Low
	$save['thold_hi']           = $template['thold_hi'];
	$save['thold_low']          = $template['thold_low'];
	$save['thold_fail_trigger'] = $template['thold_fail_trigger'];

	// Warning High/Low
	$save['thold_warning_hi']           = $template['thold_warning_hi'];
	$save['thold_warning_low']          = $template['thold_warning_low'];
	$save['thold_warning_fail_trigger'] = $template['thold_warning_fail_trigger'];
	$save['thold_warning_fail_count']   = $template['thold_warning_fail_count'];

	// Alert Time Based
	$save['time_hi']                    = $template['time_hi'];
	$save['time_low']                   = $template['time_low'];
	$save['time_fail_trigger']          = $template['time_fail_trigger'];
	$save['time_fail_length']           = $template['time_fail_length'];

	// Warning Time Based
	$save['time_warning_hi']            = $template['time_warning_hi'];
	$save['time_warning_low']           = $template['time_warning_low'];
	$save['time_warning_fail_trigger']  = $template['time_warning_fail_trigger'];
	$save['time_warning_fail_length']   = $template['time_warning_fail_length'];

	// Baseline
	$save['bl_type']           = $template['bl_type'];
	$save['bl_cf']             = $template['bl_cf'];
	$save['bl_ref_time_range'] = $template['bl_ref_time_range'];
	$save['bl_pct_down']       = $template['bl_pct_down'];
	$save['bl_pct_up']         = $template['bl_pct_up'];
	$save['bl_fail_trigger']   = $template['bl_fail_trigger'];
	$save['bl_fail_count']     = $template['bl_fail_count'];
	$save['bl_alert']          = $template['bl_alert'];

	// Notification
	$save['notify_alert']         = $template['notify_alert'];
	$save['notify_warning']       = $template['notify_warning'];
	$save['notify_extra']         = $template['notify_extra'];
	$save['notify_warning_extra'] = $template['notify_warning_extra'];

	// Data Manipulation
	$save['data_type']    = $template['data_type'];
	$save['cdef']         = $template['cdef'];
	$save['percent_ds']   = $template['percent_ds'];
	$save['expression']   = $template['expression'];
	$save['upper_ds']     = $template['upper_ds'];
	$save['decimals']     = $template['decimals'];
	$save['units_suffix'] = $template['units_suffix'];
	$save['show_units']   = $template['show_units'];

	// Hrules
	$save['thold_hrule_alert']   = $template['thold_hrule_alert'];
	$save['thold_hrule_warning'] = $template['thold_hrule_warning'];
	$save['skipscale']           = $template['skipscale'];

	// Syslog
	$save['syslog_enabled']  = $template['syslog_enabled'];
	$save['syslog_priority'] = $template['syslog_priority'];
	$save['syslog_facility'] = $template['syslog_facility'];

	// Command execution
	$save['trigger_cmd_high'] = $template['trigger_cmd_high'];
	$save['trigger_cmd_low']  = $template['trigger_cmd_low'];
	$save['trigger_cmd_norm'] = $template['trigger_cmd_norm'];

	// Acknowledgment
	$save['reset_ack']      = $template['reset_ack'];
	$save['persist_ack']    = $template['persist_ack'];

	// Email Subjects
	$save['email_subject']          = $template['email_subject'];
	$save['email_subject_warn']     = $template['email_subject_warn'];
	$save['email_subject_restoral'] = $template['email_subject_restoral'];

	// Email Bodies
	$save['email_body']          = $template['email_body'];
	$save['email_body_warn']     = $template['email_body_warn'];
	$save['email_body_restoral'] = $template['email_body_restoral'];

	// SNMP
	$save['snmp_event_category']         = $template['snmp_event_category'];
	$save['snmp_event_description']      = $template['snmp_event_description'];
	$save['snmp_event_severity']         = $template['snmp_event_severity'];
	$save['snmp_event_warning_severity'] = $template['snmp_event_warning_severity'];

	// Other
	$save['notes']            = $template['notes'];
	$save['external_id']      = $template['external_id'];
	$save['format_file']      = $template['format_file'];
	$save['graph_timespan']   = $template['graph_timespan'];

	return $save;
}

// Create tholds for all possible data elements for a host
/**
 * autocreate - creates thresholds from their associated templates for every eligible data source
 * on the given device(s)/graph(s)/graph template/threshold template, skipping data sources that
 * already have a threshold from that template.
 *
 * @param array|int|string|null $device_ids A single device id, or an array of device ids to scope to.
 * @param array|string $graph_ids Optional array of local graph ids to further scope to.
 * @param int|string $graph_template_id Optional graph template id to further scope to.
 * @param int|string $thold_template_id Optional threshold template id to restrict creation to.
 * @param bool $log Whether to raise a UI message when no matching templates are found for a
 *   single device.
 *
 * @return int|null The number of thresholds created.
 */
function autocreate(array|int|string|null $device_ids, array|string $graph_ids = '', int|string $graph_template_id = '', int|string $thold_template_id = '', bool $log = false): ?int {
	$created   = 0;
	$message   = '';
	$device_id = 0;

	// Don't autocreate if not asked to
	if (isset_request_var('save_autocreate') && get_filter_request_var('save_autocreate') == 0) {
		return null;
	}

	$sql_where = '';

	if (!empty($thold_template_id) && is_numeric($thold_template_id)) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'tt.id = ' . $thold_template_id;

		if (empty($graph_template_id)) {
			$data_template_id = db_fetch_cell_prepared('SELECT data_template_id
				FROM thold_template
				WHERE id = ?',
				[$thold_template_id]);

			if ($data_template_id > 0) {
				$graph_template_ids = array_rekey(
					db_fetch_assoc_prepared('SELECT DISTINCT gti.graph_template_id
						FROM graph_templates_item AS gti
						INNER JOIN data_template_rrd AS dtr
						ON gti.task_item_id = dtr.id
						AND gti.local_graph_id = 0
						AND dtr.data_template_id = ?',
						[$data_template_id]),
					'graph_template_id', 'graph_template_id'
				);

				if (cacti_sizeof($graph_template_ids)) {
					$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'gl.graph_template_id IN (' . implode(', ', $graph_template_ids) . ')';
				}
			}
		}
	}

	if (!empty($graph_template_id) && is_numeric($graph_template_id)) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'gl.graph_template_id = ' . $graph_template_id;
	}

	if (is_array($graph_ids) && cacti_sizeof($graph_ids)) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'gti.local_graph_id IN(' . implode(', ', $graph_ids) . ')';
	}

	if (is_array($device_ids)) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'gl.host_id IN(' . implode(', ', array_map('intval', $device_ids)) . ')';
	} elseif ($device_ids > 0) {
		$device_id = $device_ids;
	}

	if ($device_id > 0) {
		$host_template_id = db_fetch_cell_prepared('SELECT host_template_id
			FROM host
			WHERE id = ?',
			[$device_id]);

		$templates = db_fetch_assoc_prepared('SELECT tt.*
			FROM thold_template AS tt
			INNER JOIN plugin_thold_host AS pth
			ON tt.id = pth.thold_template_id
			WHERE pth.host_id = ?',
			[$device_id]);

		if (!cacti_sizeof($templates)) {
			if ($log) {
				thold_raise_message(__('No Thresholds Templates associated with the Device\'s Template.', 'thold'), MESSAGE_LEVEL_ERROR);
			}

			return 0;
		} else {
			$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'gl.host_id = ' . $device_id;
			$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'dtr.data_source_name = ?';

			foreach ($templates as $template) {
				$new_where = $sql_where . ' AND tt.id = ' . $template['id'];

				$data_sources = db_fetch_assoc_prepared("SELECT DISTINCT
					dtr.id, gti.local_graph_id, local_data_id, gl.snmp_query_id
					FROM data_template_rrd AS dtr
					INNER JOIN thold_template AS tt
					ON tt.data_template_id = dtr.data_template_id
					AND tt.data_source_name = dtr.data_source_name
					INNER JOIN graph_templates_item AS gti
					ON gti.task_item_id = dtr.id
					INNER JOIN graph_local AS gl
					ON gl.id = gti.local_graph_id
					$new_where",
					[$template['data_source_name']]);

				if (cacti_sizeof($data_sources)) {
					foreach ($data_sources as $data_source) {
						$local_data_id        = $data_source['local_data_id'];
						$local_graph_id       = $data_source['local_graph_id'];
						$data_template_rrd_id = $data_source['id'];

						// Don't create a second threshold for a data source that already has a threshold
						if ($data_source['snmp_query_id'] > 0) {
							$exists = db_fetch_cell_prepared('SELECT id
								FROM thold_data
								WHERE local_data_id = ?
								AND thold_template_id = ?
								AND data_template_rrd_id = ?',
								[$local_data_id, $template['id'], $data_template_rrd_id]);
						} else {
							$exists = false;
						}

						if (!$exists && thold_create_from_template($local_data_id, $local_graph_id, $data_template_rrd_id, $template, $message)) {
							$created++;
						}
					}
				}
			}
		}
	} else {
		$data_sources = db_fetch_assoc("SELECT DISTINCT
			dtr.id, gl.id AS local_graph_id, local_data_id, tt.id AS thold_template_id, gl.snmp_query_id
			FROM data_template_rrd AS dtr
			INNER JOIN thold_template AS tt
			ON tt.data_template_id = dtr.data_template_id
			AND tt.data_source_name = dtr.data_source_name
			INNER JOIN graph_templates_item AS gti
			ON gti.task_item_id = dtr.id
			INNER JOIN graph_local AS gl
			ON gl.id = gti.local_graph_id
			$sql_where");

		if (cacti_sizeof($data_sources)) {
			foreach ($data_sources as $data_source) {
				$local_data_id        = $data_source['local_data_id'];
				$local_graph_id       = $data_source['local_graph_id'];
				$data_template_rrd_id = $data_source['id'];

				$template  = db_fetch_row_prepared('SELECT *
					FROM thold_template
					WHERE id = ?',
					[$data_source['thold_template_id']]);

				if (cacti_sizeof($template)) {
					// Don't create a second threshold for a data source that already has a threshold
					if ($data_source['snmp_query_id'] > 0) {
						$exists = db_fetch_cell_prepared('SELECT id
							FROM thold_data
							WHERE local_data_id = ?
							AND thold_template_id = ?
							AND data_template_rrd_id = ?',
							[$local_data_id, $template['id'], $data_template_rrd_id]);
					} else {
						$exists = false;
					}

					if (!$exists && thold_create_from_template($local_data_id, $local_graph_id, $data_template_rrd_id, $template, $message)) {
						$created++;
					}
				}
			}
		}
	}

	if (strlen($message)) {
		thold_raise_message($message, MESSAGE_LEVEL_INFO);
	} else {
		thold_raise_message(__('No Threshold(s) Created.  Either they already exist, or no suitable matches found.', 'thold'), MESSAGE_LEVEL_INFO);
	}

	return $created;
}

/**
 * thold_create_from_template - creates a single threshold for a data source from a threshold
 * template, provided the data source name matches the template and no matching threshold already
 * exists.
 *
 * @param int|string $local_data_id The local data source id to create the threshold for.
 * @param int|string $local_graph_id The local graph id the data source belongs to.
 * @param int|string $data_template_rrd_id The data_template_rrd id backing the data source.
 * @param array|int|string $template_or_id The threshold template row, or its id to look one up.
 * @param string|null &$message Appended with a created-threshold summary line on success.
 *
 * @return bool True when a new threshold was created; false when it already existed, the data
 *   source didn't match the template, the logged in user may not view the graph, or the save
 *   failed.
 */
function thold_create_from_template(int|string $local_data_id, int|string $local_graph_id, int|string $data_template_rrd_id, array|int|string $template_or_id, ?string &$message): bool {
	// A logged in user may only create a threshold on a graph they are
	// permitted to view, as when saving one from the edit form. Device
	// automation, the poller and the command line run with no logged in user,
	// for whom Cacti reports every graph as not allowed, so they are not
	// checked. The fixed message id keeps a multi-graph run to one message.
	if (isset($_SESSION['sess_user_id']) && !is_thold_allowed_graph($local_graph_id)) {
		raise_message('thold_denied', __('Permission Denied', 'thold'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	if (is_array($template_or_id)) {
		$template = $template_or_id;
	} else {
		$template = db_fetch_row_prepared('SELECT *
			FROM thold_template
			WHERE id = ?',
			[$template_or_id]);
	}

	$data_source_name = db_fetch_cell_prepared('SELECT data_source_name
		FROM data_template_rrd
		WHERE id = ?',
		[$data_template_rrd_id]);

	// Don't create the threshold if the dtr data source
	// does not match the templates
	if ($data_source_name != $template['data_source_name']) {
		return false;
	}

	$exists = db_fetch_cell_prepared('SELECT id
		FROM thold_data
		WHERE local_graph_id = ?
		AND local_data_id = ?
		AND data_template_rrd_id = ?
		AND data_source_name = ?
		AND thold_template_id = ?',
		[
			$local_graph_id,
			$local_data_id,
			$data_template_rrd_id,
			$template['data_source_name'],
			$template['id']
		]
	);

	if (!$exists) {
		$graph = db_fetch_row_prepared('SELECT gtg.local_graph_id, gtg.title_cache,
			gtg.graph_template_id, gl.host_id
			FROM graph_templates_graph AS gtg
			INNER JOIN graph_local AS gl
			ON gl.id = gtg.local_graph_id
			WHERE gtg.local_graph_id = ?',
			[$local_graph_id]);

		if (cacti_sizeof($template) && cacti_sizeof($graph)) {
			$save                         = [];
			$save['id']                   = 0;
			$save['local_data_id']        = $local_data_id;
			$save['data_template_rrd_id'] = $data_template_rrd_id;
			$save['local_graph_id']       = $graph['local_graph_id'];
			$save['graph_template_id']    = $graph['graph_template_id'];
			$save['host_id']              = $graph['host_id'];

			$save = thold_create_thold_save_from_template($save, $template);

			$save['name_cache'] = thold_expand_string($save, $save['name']);

			$save = api_plugin_hook_function('thold_edit_save_thold', $save);

			/**
			 * Not validated again here: the values come from the Threshold
			 * Template, which was validated when it was saved, and this runs
			 * from device automation and the CLI, where a redirect is useless.
			 */
			$id = sql_save($save, 'thold_data');

			set_config_option('time_last_change_thold', time());

			if ($id) {
				thold_template_update_threshold($id, $save['thold_template_id']);
				plugin_thold_log_changes($id, 'auto_created', $save['name_cache']);

				$message .= __esc('Created Threshold: %s', $save['name_cache'], 'thold') . '<br>';

				return true;
			}
		}
	}

	return false;
}

/**
 * thold_template_update_threshold - re-applies a threshold template's settings, contact
 * assignments, notification list, and suggested name to a single templated threshold.
 *
 * @param int|string|null $id The threshold id to update.
 * @param int|string|null $template The threshold template id to copy settings from.
 *
 * @return void
 */
function thold_template_update_threshold(int|string|null $id, int|string|null $template): void {
	db_execute_prepared("UPDATE thold_data AS td, thold_template AS tt
		SET
		td.name = tt.suggested_name, td.thold_hi = tt.thold_hi,
		td.data_source_name = tt.data_source_name, td.data_template_hash = tt.data_template_hash,
		td.data_template_id = tt.data_template_id, td.thold_low = tt.thold_low,
		td.thold_fail_trigger = tt.thold_fail_trigger, td.time_hi = tt.time_hi, td.time_low = tt.time_low,
		td.time_fail_trigger = tt.time_fail_trigger, td.time_fail_length = tt.time_fail_length,
		td.thold_warning_hi = tt.thold_warning_hi, td.thold_warning_low = tt.thold_warning_low,
		td.thold_warning_fail_trigger = tt.thold_warning_fail_trigger, td.time_warning_hi = tt.time_warning_hi,
		td.time_warning_low = tt.time_warning_low, td.time_warning_fail_trigger = tt.time_warning_fail_trigger,
		td.time_warning_fail_length = tt.time_warning_fail_length, td.thold_enabled = tt.thold_enabled,
		td.thold_type = tt.thold_type, td.bl_type = tt.bl_type, td.bl_cf = tt.bl_cf, td.bl_ref_time_range = tt.bl_ref_time_range,
		td.bl_pct_up = tt.bl_pct_up, td.bl_pct_down = tt.bl_pct_down, td.bl_pct_up = tt.bl_pct_up,
		td.bl_fail_trigger = tt.bl_fail_trigger, td.bl_alert = tt.bl_alert, td.bl_thold_valid = 0,
		td.repeat_alert = tt.repeat_alert, td.data_type = tt.data_type, td.cdef = tt.cdef,
		td.percent_ds = tt.percent_ds, td.expression = tt.expression, td.upper_ds = tt.upper_ds,
		td.show_units = tt.show_units, td.units_suffix = tt.units_suffix, td.decimals = tt.decimals,
		td.exempt = tt.exempt, td.reset_ack = tt.reset_ack, td.persist_ack = tt.persist_ack,
		td.thold_hrule_alert = tt.thold_hrule_alert, td.thold_hrule_warning = tt.thold_hrule_warning,
		td.skipscale = tt.skipscale, td.restored_alert = tt.restored_alert,
		td.email_subject = tt.email_subject, td.email_subject_warn = tt.email_subject_warn,
		td.email_subject_restoral = tt.email_subject_restoral, td.email_body = tt.email_body,
		td.email_body_warn = tt.email_body_warn, td.email_body_restoral = tt.email_body_restoral,
		td.trigger_cmd_high = tt.trigger_cmd_high, td.trigger_cmd_low = tt.trigger_cmd_low,
		td.trigger_cmd_norm = tt.trigger_cmd_norm, td.syslog_enabled = tt.syslog_enabled,
		td.syslog_priority = tt.syslog_priority, td.syslog_facility = tt.syslog_facility,
		td.snmp_event_category = tt.snmp_event_category, td.snmp_event_description = tt.snmp_event_description,
		td.snmp_event_severity = tt.snmp_event_severity, td.snmp_event_warning_severity = tt.snmp_event_warning_severity,
		td.notes = tt.notes, td.external_id = tt.external_id, td.format_file = tt.format_file,
		td.graph_timespan = tt.graph_timespan
		WHERE td.id = ?
		AND td.template_enabled = 'on'
		AND tt.id = ?",
		[$id, $template]);

	db_execute_prepared('DELETE FROM plugin_thold_threshold_contact
		WHERE thold_id = ?',
		[$id]);

	db_execute_prepared('INSERT INTO plugin_thold_threshold_contact
		(thold_id, contact_id)
		SELECT ?, contact_id
		FROM plugin_thold_template_contact
		WHERE template_id = ?',
		[$id, $template]);

	update_notification_list_from_template($template, $id);

	update_suggested_names_from_template($template, $id);
}

/**
 * thold_template_update_thresholds - re-applies a threshold template's settings and contact
 * assignments to every enabled templated threshold, then refreshes their notification lists and
 * suggested names.
 *
 * @param int|string $id The threshold template id whose thresholds should be resynced.
 *
 * @return void
 */
function thold_template_update_thresholds(int|string $id): void {
	db_execute_prepared("UPDATE thold_data AS td, thold_template AS tt
		SET
		td.name = tt.suggested_name, td.thold_hi = tt.thold_hi, td.data_source_name = tt.data_source_name,
		td.data_template_hash = tt.data_template_hash, td.data_template_id = tt.data_template_id,
		td.thold_low = tt.thold_low, td.thold_fail_trigger = tt.thold_fail_trigger, td.time_hi = tt.time_hi,
		td.time_low = tt.time_low, td.time_fail_trigger = tt.time_fail_trigger,
		td.time_fail_length = tt.time_fail_length, td.thold_warning_hi = tt.thold_warning_hi,
		td.thold_warning_low = tt.thold_warning_low, td.thold_warning_fail_trigger = tt.thold_warning_fail_trigger,
		td.time_warning_hi = tt.time_warning_hi, td.time_warning_low = tt.time_warning_low,
		td.time_warning_fail_trigger = tt.time_warning_fail_trigger, td.time_warning_fail_length = tt.time_warning_fail_length,
		td.thold_enabled = tt.thold_enabled, td.thold_type = tt.thold_type,
		td.bl_type = tt.bl_type, td.bl_cf = tt.bl_cf, td.bl_ref_time_range = tt.bl_ref_time_range,
		td.bl_pct_up = tt.bl_pct_up, td.bl_pct_down = tt.bl_pct_down, td.bl_pct_up = tt.bl_pct_up,
		td.bl_fail_trigger = tt.bl_fail_trigger, td.bl_alert = tt.bl_alert, td.bl_thold_valid = 0,
		td.repeat_alert = tt.repeat_alert, td.data_type = tt.data_type, td.cdef = tt.cdef,
		td.percent_ds = tt.percent_ds, td.expression = tt.expression, td.upper_ds = tt.upper_ds, td.show_units = tt.show_units,
		td.units_suffix = tt.units_suffix, td.decimals = tt.decimals, td.exempt = tt.exempt,
		td.reset_ack = tt.reset_ack, td.persist_ack = tt.persist_ack,
		td.thold_hrule_alert = tt.thold_hrule_alert, td.thold_hrule_warning = tt.thold_hrule_warning,
		td.skipscale = tt.skipscale, td.restored_alert = tt.restored_alert,
		td.email_subject = tt.email_subject, td.email_subject_warn = tt.email_subject_warn,
		td.email_subject_restoral = tt.email_subject_restoral, td.email_body = tt.email_body,
		td.email_body_warn = tt.email_body_warn, td.email_body_restoral = tt.email_body_restoral,
		td.trigger_cmd_high = tt.trigger_cmd_high, td.trigger_cmd_low = tt.trigger_cmd_low, td.trigger_cmd_norm = tt.trigger_cmd_norm,
		td.syslog_enabled = tt.syslog_enabled, td.syslog_priority = tt.syslog_priority,
		td.syslog_facility = tt.syslog_facility,
		td.snmp_event_category = tt.snmp_event_category, td.snmp_event_description = tt.snmp_event_description,
		td.snmp_event_severity = tt.snmp_event_severity, td.snmp_event_warning_severity = tt.snmp_event_warning_severity,
		td.notes = tt.notes, td.external_id = tt.external_id, td.format_file = tt.format_file,
		td.graph_timespan = tt.graph_timespan
		WHERE td.thold_template_id = ?
		AND td.template_enabled = 'on'
		AND tt.id = ?",
		[$id, $id]);

	$rows = db_fetch_assoc_prepared("SELECT id, thold_template_id
		FROM thold_data
		WHERE thold_data.thold_template_id = ?
		AND thold_data.template_enabled = 'on'",
		[$id]);

	if (cacti_sizeof($rows)) {
		foreach ($rows as $row) {
			db_execute_prepared('DELETE FROM plugin_thold_threshold_contact
				WHERE thold_id = ?',
				[$row['id']]);

			db_execute_prepared('INSERT INTO plugin_thold_threshold_contact
				(thold_id, contact_id)
				SELECT ?, contact_id
				FROM plugin_thold_template_contact
				WHERE template_id = ?',
				[$row['id'], $row['thold_template_id']]);
		}
	}

	update_notification_list_from_template($id);

	update_suggested_names_from_template($id);
}

/**
 * update_notification_list_from_template - copies a threshold template's notification list
 * settings onto its templated threshold(s), when the template is configured to enforce them.
 *
 * @param int|string|null $id The threshold template id to copy notification settings from.
 * @param int|string|null $thold_id Optional single threshold id to restrict the update to; -1 updates all
 *   thresholds using the template.
 *
 * @return void
 */
function update_notification_list_from_template(int|string|null $id, int|string|null $thold_id = -1): void {
	$templated = db_fetch_cell_prepared('SELECT notify_templated
		FROM thold_template
		WHERE id = ?',
		[$id]);

	if ($thold_id > 0) {
		$sql_where = ' AND td.id = ' . $thold_id;
	} else {
		$sql_where = '';
	}

	if ($templated == 'on') {
		db_execute_prepared("UPDATE thold_data AS td, thold_template AS tt
			SET
			td.notify_warning = tt.notify_warning, td.notify_alert = tt.notify_alert,
			td.notify_extra = tt.notify_extra, td.notify_warning_extra = tt.notify_warning_extra
			WHERE td.thold_template_id = ?
			AND td.template_enabled = 'on'
			AND tt.id = ?" . $sql_where,
			[$id, $id]);
	}
}

/**
 * update_suggested_names_from_template - recomputes and persists the cached display name
 * (name_cache) for a threshold template's threshold(s) from its suggested_name pattern.
 *
 * @param int|string|null $id The threshold template id providing the suggested_name pattern.
 * @param int|string|null $thold_id Optional single threshold id to restrict the update to; -1 updates all
 *   thresholds using the template.
 *
 * @return void
 */
function update_suggested_names_from_template(int|string|null $id, int|string|null $thold_id = -1): void {
	$suggested_name = db_fetch_cell_prepared('SELECT suggested_name
		FROM thold_template
		WHERE id = ?',
		[$id]);

	if ($thold_id > 0) {
		$sql_where = ' AND id = ' . $thold_id;
	} else {
		$sql_where = '';
	}

	$tholds = db_fetch_assoc_prepared('SELECT *
		FROM thold_data
		WHERE template_enabled = "on"
		AND thold_template_id = ?' . $sql_where,
		[$id]);

	if (cacti_sizeof($tholds)) {
		foreach ($tholds as $thold_data) {
			$name_cache = thold_expand_string($thold_data, $suggested_name);

			db_execute_prepared('UPDATE thold_data
				SET name_cache = ?
				WHERE id = ?',
				[$name_cache, $thold_data['id']]);
		}
	}
}

/**
 * get_hash_thold_template - returns the current unique hash for a thold_template
 *
 * @param int|string|null $id The ID of the thold template to return a hash for.
 *
 * @return string A 128-bit, hexadecimal hash.
 */
function get_hash_thold_template(int|string|null $id): string {
	$hash = db_fetch_cell_prepared('SELECT hash
		FROM thold_template
		WHERE id = ?',
		[$id]);

	if (preg_match('/[a-fA-F0-9]{32}/', $hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * ia2xml - recursively renders an associative array as XML elements, HTML-escaping scalar values.
 *
 * @param array $array The array to render, with keys used as element names.
 *
 * @return string The rendered XML fragment (without a root wrapper element).
 */
function ia2xml(array $array): string {
	$xml = '';

	if (cacti_sizeof($array)) {
		foreach ($array as $key=>$value) {
			if (is_array($value)) {
				$xml .= "\t<$key>" . ia2xml($value) . "</$key>\n";
			} else {
				$xml .= "\t<$key>" . html_escape($value) . "</$key>\n";
			}
		}
	}

	return $xml;
}

/**
 * array2xml - wraps an array's rendered XML (via ia2xml()) in a uniquely-numbered root element,
 * used when exporting multiple threshold templates in one XML document.
 *
 * @param array $array The array to render.
 * @param string $tag The root element name prefix; suffixed with an incrementing index.
 *
 * @return string The rendered XML document fragment.
 */
function array2xml(array $array, string $tag = 'template'): string {
	static $index = 1;

	$xml = "<$tag$index>\n" . ia2xml($array) . "</$tag$index>\n";

	$index++;

	return $xml;
}

/**
 * thold_get_default_template_name - builds a threshold template's default display name from its
 * data template and data source names.
 *
 * @param array $thold_data The threshold row/template providing the name parts.
 *
 * @return string The composed default name.
 */
function thold_get_default_template_name(array $thold_data): string {
	return $thold_data['data_template_name'] . ' [' . $thold_data['data_source_name'] . ']';
}

/**
 * thold_get_default_suggested_name - resolves the suggested-name token pattern to use for a
 * threshold, preferring an explicitly configured one over the built-in
 * `|data_source_description| [|data_source_name|]` default.
 *
 * @param array $thold_data The threshold/template row providing a 'suggested_name', if set.
 * @param int|string $id Optional threshold template id to look up 'suggested_name' from when
 *   $thold_data is empty.
 *
 * @return string The suggested-name token pattern (not yet expanded).
 */
function thold_get_default_suggested_name(array $thold_data, int|string $id = 0): string {
	if (empty($thold_data) && $id) {
		$thold_data = db_fetch_row_prepared('SELECT suggested_name
			FROM thold_template
			WHERE id = ?',
			[$id]);
	}

	$desc = '|data_source_description| [|data_source_name|]';

	if (isset($thold_data['suggested_name']) && !empty($thold_data['suggested_name'])) {
		$desc = $thold_data['suggested_name'];
	}

	return $desc;
}

/**
 * thold_get_cached_name - resolves and caches a threshold's display name, substituting the
 * `|data_source_description|` token if the cached name isn't already set.
 *
 * @param array &$thold_data The threshold row, updated in place with 'name_cache' if it was empty.
 *
 * @return string|null The threshold's cached display name.
 */
function thold_get_cached_name(array &$thold_data): ?string {
	if (empty($thold_data['name_cache'])) {
		$thold_data['name_cache'] = thold_substitute_data_source_description($thold_data['name'], $thold_data['local_data_id']);
	}

	return $thold_data['name_cache'];
}

/**
 * thold_template_import - imports one or more threshold templates from an XML export, resolving
 * the referenced data template/data source by hash, creating or updating the matching
 * thold_template row(s) accordingly.
 *
 * @param string|false $xml_data The raw XML export data to import.
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return array A debug_data array with 'success'/'failure'/'errors' message lists describing the
 *   outcome of each template processed.
 */
function thold_template_import(string|false $xml_data): array {
	global $config;

	$debug_data = [];

	if ($xml_data != '') {
		// obtain debug information if it's set
		$xml_array = xml2array($xml_data);

		if (cacti_sizeof($xml_array)) {
			foreach ($xml_array as $template => $contents) {
				$error = false;
				$save  = [];
				$tname = '';

				if (cacti_sizeof($contents)) {
					$can_manage_commands = thold_user_can_manage_commands();
					$dropped_commands    = false;

					foreach ($contents as $name => $value) {
						switch($name) {
							case 'data_template_id':
							case 'data_template_hash':
								// See if the hash exists, if it doesn't, Error Out
								$found = db_fetch_cell_prepared('SELECT id
									FROM data_template
									WHERE hash = ?',
									[$value]);

								if (!empty($found)) {
									$save['data_template_id']   = $found;
									$save['data_template_hash'] = $value;
								} else {
									$error                  = true;
									$debug_data['errors'][] = __('Threshold Template Subordinate Data Template Not Found!', 'thold');
								}

								break;
							case 'data_source_id':
								// See if the hash exists, if it doesn't, Error Out
								$found = db_fetch_cell_prepared('SELECT id
									FROM data_template_rrd
									WHERE hash = ?',
									[$value]);

								if (!empty($found)) {
									$save['data_source_id'] = $found;
								} else {
									$error                  = true;
									$debug_data['errors'][] = __('Threshold Template Subordinate Data Source Not Found!', 'thold');
								}

								break;
							case 'hash':
								// See if the hash exists, if it does, update the thold
								$found = db_fetch_cell_prepared('SELECT id
									FROM thold_template
									WHERE hash = ?',
									[$value]);

								if (!empty($found)) {
									$save['hash'] = $value;
									$save['id']   = $found;
								} else {
									$save['hash'] = $value;
									$save['id']   = 0;
								}

								break;
							case 'name':
								$tname        = $value;
								$save['name'] = $value;

								break;
							default:
								if (in_array($name, thold_command_columns(), true) && !$can_manage_commands) {
									// Only a user who may manage commands can import them; the stored commands stay as they are.
									$dropped_commands = $dropped_commands || $value != '';

									break;
								}

								if (in_array($name, thold_command_columns(), true)) {
									$problem = thold_check_command((string) $value)->problem();

									if ($problem != '') {
										$debug_data['errors'][] = __esc('The command \'%s\' was not saved: %s', $value, thold_command_problem_text($problem), 'thold');

										break;
									}
								}

								if (db_column_exists('thold_template', $name)) {
									$save[$name] = $value;
								}

								break;
						}
					}

					if ($dropped_commands) {
						cacti_log(sprintf('WARNING: The commands of Threshold Template \'%s\' were not imported, the user may not manage Threshold commands', $tname), false, 'THOLD');

						$debug_data['errors'][] = __esc('The commands of Threshold Template \'%s\' were not imported.  Only a user who can change Settings may import commands, and Command Execution must be enabled.', $tname, 'thold');
					}
				}

				if (!validate_template_import_columns($save)) {
					$debug_data['errors'][] = __('Threshold Template import columns do not match the database schema', 'thold');
					$error                  = true;
				}

				// Without a hash the template is always imported as a new one.
				$is_update = ($save['id'] ?? 0) > 0;

				if (!$error) {
					$id = sql_save($save, 'thold_template');

					if ($id) {
						if ($config['is_web']) {
							$debug_data['success'][] = __esc('Threshold Template \'%s\' %s!', $tname, ($is_update ? __('Updated', 'thold') : __('Imported', 'thold')), 'thold');
						} else {
							$debug_data['success'][] = __('Threshold Template \'%s\' %s!', $tname, ($is_update ? __('Updated', 'thold') : __('Imported', 'thold')), 'thold');
						}
					} else {
						if ($config['is_web']) {
							$debug_data['failure'][] = __esc('Threshold Template \'%s\' %s Failed!', $tname, ($is_update ? __('Update', 'thold') : __('Import', 'thold')), 'thold');
						} else {
							$debug_data['failure'][] = __('Threshold Template \'%s\' %s Failed!', $tname, ($is_update ? __('Update', 'thold') : __('Import', 'thold')), 'thold');
						}
					}
				} else {
					$debug_data['failure'][] = __('Errors encountered while attempting to import Threshold Template data.', 'thold');
				}
			}
		} else {
			$debug_data['failure'][] = __('Threshold Template Import data was not found to be XML data.', 'thold');
		}
	} else {
		$debug_data['failure'][] = __('Threshold Template Import data was not correct while importing Threshold Template.', 'thold');
	}

	return $debug_data;
}

/**
 * validate_template_import_columns - verifies every key in an imported threshold template's save
 * array corresponds to a real thold_template column.
 *
 * @param array $template The threshold template save array to validate.
 *
 * @return bool True when every column exists (and the array is non-empty); false otherwise.
 */
function validate_template_import_columns(array $template): bool {
	if (cacti_sizeof($template)) {
		foreach ($template as $column => $data) {
			if (!db_column_exists('thold_template', $column)) {
				cacti_log('Template column \'' . $column . '\' is not valid for a threshold template.', false, 'THOLD');

				return false;
			}
		}
	} else {
		return false;
	}

	return true;
}

/**
 * thold_template_host_add - associates a threshold template with a device. The request must be a
 * POST, so that Cacti's CSRF guard has validated its token, and the user must be permitted to
 * manage the device.
 *
 * @param int|string|null $host_id           The device id.
 * @param int|string|null $thold_template_id The threshold template id.
 *
 * @return bool True when the association was written.
 */
function thold_template_host_add(int|string|null $host_id, int|string|null $thold_template_id): bool {
	if (!thold_request_is_post() || !thold_device_allowed($host_id)) {
		return false;
	}

	db_execute_prepared('REPLACE INTO plugin_thold_host
		(host_id, thold_template_id)
		VALUES (?, ?)',
		[$host_id, $thold_template_id]);

	return true;
}

/**
 * thold_template_host_remove - removes the association between a threshold template and a
 * device. The request must be a POST, so that Cacti's CSRF guard has validated its token, and
 * the user must be permitted to manage the device.
 *
 * @param int|string|null $host_id           The device id.
 * @param int|string|null $thold_template_id The threshold template id.
 *
 * @return bool True when the association was removed.
 */
function thold_template_host_remove(int|string|null $host_id, int|string|null $thold_template_id): bool {
	if (!thold_request_is_post() || !thold_device_allowed($host_id)) {
		return false;
	}

	db_execute_prepared('DELETE FROM plugin_thold_host
		WHERE host_id = ?
		AND thold_template_id = ?',
		[$host_id, $thold_template_id]);

	return true;
}

/**
 * thold_template_host_template_add - associates a threshold template with a device template. The
 * request must be a POST, so that Cacti's CSRF guard has validated its token.
 *
 * @param int|string|null $host_template_id  The device template id.
 * @param int|string|null $thold_template_id The threshold template id.
 *
 * @return bool True when the association was written.
 */
function thold_template_host_template_add(int|string|null $host_template_id, int|string|null $thold_template_id): bool {
	if (!thold_request_is_post()) {
		return false;
	}

	db_execute_prepared('REPLACE INTO plugin_thold_host_template
		(host_template_id, thold_template_id)
		VALUES (?, ?)',
		[$host_template_id, $thold_template_id]);

	return true;
}

/**
 * thold_template_host_template_remove - removes the association between a threshold template and
 * a device template. The request must be a POST, so that Cacti's CSRF guard has validated its
 * token.
 *
 * @param int|string|null $host_template_id  The device template id.
 * @param int|string|null $thold_template_id The threshold template id.
 *
 * @return bool True when the association was removed.
 */
function thold_template_host_template_remove(int|string|null $host_template_id, int|string|null $thold_template_id): bool {
	if (!thold_request_is_post()) {
		return false;
	}

	db_execute_prepared('DELETE FROM plugin_thold_host_template
		WHERE thold_template_id = ?
		AND host_template_id = ?',
		[$thold_template_id, $host_template_id]);

	return true;
}
