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
 * Debug, Cacti and threshold log writers, change auditing and resource usage reporting.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_debug - logs a message via thold_cacti_log() only when the 'thold_log_debug' setting or
 * the global debug flag is enabled.
 *
 * @param string $txt The message to log.
 * @param string $thread An optional thread/context identifier passed through to the logger.
 *
 * @global bool $debug Whether debug logging is enabled for this request.
 *
 * @return void
 */
function thold_debug($txt, $thread = '') {
	global $debug;

	if (read_config_option('thold_log_debug') == 'on' || $debug) {
		thold_cacti_log($txt, $thread, true);
	}
}

/**
 * thold_initialize_rusage - captures a baseline resource-usage snapshot (and start time) into a
 * global, for later comparison by thold_display_rusage().
 *
 * @global array $thold_start_rusage The captured baseline getrusage() data plus start microtime.
 *
 * @return void
 */
function thold_initialize_rusage() {
	global $thold_start_rusage;

	if (function_exists('getrusage')) {
		$thold_start_rusage = getrusage();
	}

	$thold_start_rusage['microtime'] = microtime(true);
}

/**
 * thold_display_rusage - prints a one-row table of elapsed wall-clock time, user/system CPU time,
 * swaps, and page faults since thold_initialize_rusage() was last called.
 *
 * @global array $thold_start_rusage The baseline captured by thold_initialize_rusage().
 *
 * @return void
 */
function thold_display_rusage() {
	global $thold_start_rusage;

	if (function_exists('getrusage')) {
		$dat = getrusage();

		html_start_box('', '100%', false, '3', 'left', '');
		print '<tr>';

		if (!isset($thold_start_rusage)) {
			print "<td colspan='10'>ERROR: Can not display RUSAGE please call thold_initialize_rusage first</td>";
		} else {
			$i_u_time = $thold_start_rusage['ru_utime.tv_sec'] + ($thold_start_rusage['ru_utime.tv_usec'] * 1E-6);
			$i_s_time = $thold_start_rusage['ru_stime.tv_sec'] + ($thold_start_rusage['ru_stime.tv_usec'] * 1E-6);
			$s_s      = $thold_start_rusage['ru_nswap'];
			$s_pf     = $thold_start_rusage['ru_majflt'];

			$start_time = $thold_start_rusage['microtime'];
			$end_time   = microtime(true);

			$utime    = ($dat['ru_utime.tv_sec'] + ($dat['ru_utime.tv_usec'] * 1E-6)) - $i_u_time;
			$stime    = ($dat['ru_stime.tv_sec'] + ($dat['ru_stime.tv_usec'] * 1E-6)) - $i_s_time;
			$swaps    = $dat['ru_nswap'] - $s_s;
			$pages    = $dat['ru_majflt'] - $s_pf;

			print "<td colspan='10' width='1%' style='text-align:left;'>";
			print '<b>' . __('Time:', 'thold') . '</b>&nbsp;' . round($end_time - $start_time,2) . ' seconds, ';
			print '<b>' . __('User:', 'thold') . '</b>&nbsp;' . round($utime,2) . ' seconds, ';
			print '<b>' . __('System:', 'thold') . '</b>&nbsp;' . round($stime,2) . ' seconds, ';
			print '<b>' . __('Swaps:', 'thold') . '</b>&nbsp;' . ($swaps) . ' swaps, ';
			print '<b>' . __('Pages:', 'thold') . '</b>&nbsp;' . ($pages) . ' pages';
			print '</td>';
		}

		print '</tr>';
		html_end_box(false);
	}
}

/**
 * thold_log - records a threshold breach/restoral (or acknowledgment/custom description) event
 * into plugin_thold_log, optionally also writing a formatted summary line to the Cacti log, and
 * refreshes the thold change-tracking timestamps.
 *
 * @param array $save The plugin_thold_log row to save (threshold_id/type/status/current/etc.,
 *   plus optional 'emails'/'bcc_emails' for the Cacti-log summary line only).
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return void
 */
function thold_log($save) {
	global $config;

	include($config['base_path'] . '/plugins/thold/includes/arrays.php');

	if ($save['current'] == null) {
		$save['current'] = '';
	}

	$save['id'] = 0;

	if (read_config_option('thold_log_cacti') == 'on') {
		$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
			[$save['threshold_id']]);

		$dt = db_fetch_cell_prepared('SELECT data_template_id
			FROM data_template_data
			WHERE local_data_id = ?',
			[$thold['local_data_id']]);

		$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
			[$dt]);

		if ($save['type'] != 99) {
			if ($save['status'] == 0) {
				$desc = 'Threshold Restored  ID: ' . $save['threshold_id'];
			} else {
				$desc = 'Threshold Breached  ID: ' . $save['threshold_id'];
			}

			$desc .= '  DataTemplate: ' . $tname;
			$desc .= '  DataSource: ' . $thold['data_source_name'];

			if (isset($thold_types[$thold['thold_type']])) {
				$desc .= '  Type: ' . $thold_types[$thold['thold_type']];
			}

			$desc .= '  Enabled: ' . ($thold['thold_enabled'] == 'on' && $thold['thold_per_enabled'] == 'on' ? 'on' : 'off');

			switch ($thold['thold_type']) {
				case 0:
					$desc .= '  Current: ' . $save['current'];
					$desc .= '  High: ' . $thold['thold_hi'];
					$desc .= '  Low: ' . $thold['thold_low'];
					$desc .= '  Trigger: ' . plugin_thold_duration_convert($thold['local_data_id'], $thold['thold_fail_trigger'], 'alert');
					$desc .= '  Warning High: ' . $thold['thold_warning_hi'];
					$desc .= '  Warning Low: ' . $thold['thold_warning_low'];
					$desc .= '  Warning Trigger: ' . plugin_thold_duration_convert($thold['local_data_id'], $thold['thold_warning_fail_trigger'], 'alert');

					break;
				case 1:
					$desc .= '  Current: ' . $save['current'];

					break;
				case 2:
					$desc .= '  Current: ' . $save['current'];
					$desc .= '  High: ' . $thold['time_hi'];
					$desc .= '  Low: ' . $thold['time_low'];
					$desc .= '  Trigger: ' . $thold['time_fail_trigger'];
					$desc .= '  Time: ' . plugin_thold_duration_convert($thold['local_data_id'], $thold['time_fail_length'], 'time');
					$desc .= '  Warning High: ' . $thold['time_warning_hi'];
					$desc .= '  Warning Low: ' . $thold['time_warning_low'];
					$desc .= '  Warning Trigger: ' . $thold['time_warning_fail_trigger'];
					$desc .= '  Warning Time: ' . plugin_thold_duration_convert($thold['local_data_id'], $thold['time_warning_fail_length'], 'time');

					break;
			}

			$desc .= ' SentTo: ' . (isset($save['emails']) && $save['emails'] != '' ? $save['emails'] : 'None');
			$desc .= ' SendBCC: ' . (isset($save['bcc_emails']) && $save['bcc_emails'] != '' ? $save['bcc_emails'] : 'None');
		} elseif (isset($save['description'])) {
			$desc = $save['description'];
		} else {
			$desc = 'Threshold Acknowledgment';
		}

		if ($save['status'] == ST_RESTORAL || $save['status'] == ST_NOTIFYRS) {
			thold_cacti_log($desc);
		}
	}

	unset($save['emails']);
	unset($save['bcc_emails']);

	$id = sql_save($save, 'plugin_thold_log');

	set_config_option('time_last_change_thold_log', time());
	set_config_option('time_last_change_thold', time());
}

/**
 * plugin_thold_log_changes - writes a human-readable audit-log line to the Cacti log describing
 * an administrative change (acknowledge/enable/disable a threshold or device, reapply a
 * suggested name, template auto-creation, etc.), when the 'thold_log_changes' setting is enabled.
 *
 * @param int $id The affected threshold or device id (meaning depends on $changed).
 * @param string $changed The change type being logged (e.g. 'acknowledge_threshold',
 *   'enabled_host', 'auto_created').
 * @param array $message Additional context used by some change types to enrich the log line.
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return void
 */
function plugin_thold_log_changes($id, $changed, $message = []) {
	global $config;

	include($config['base_path'] . '/plugins/thold/includes/arrays.php');

	$desc = '';

	if (read_config_option('thold_log_changes') != 'on') {
		return;
	}

	if (!$config['is_web']) {
		$user = 'poller';
	} elseif (isset($_SESSION['sess_user_id'])) {
		$user = $_SESSION['sess_user_id'];
	} else {
		$user = 'unknown';
	}

	switch ($changed) {
		case 'acknowledge_threshold':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
				[$id]);

			$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
				[$thold['data_template_id']]);

			$desc  = "Threshold Acknowledged by User[$user] TH[$id]";

			$desc .= ' DataTemplate[' . $tname . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			break;
		case 'enabled_threshold':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
				[$id]);

			$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
				[$thold['data_template_id']]);

			$desc  = "Threshold Enabled by User[$user] TH[$id]";

			$desc .= ' DataTemplate[' . $tname . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			break;
		case 'disabled_threshold':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
				[$id]);

			$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
				[$thold['data_template_id']]);

			$desc  = "Threshold Disabled by User[$user] TH[$id]";

			$desc .= ' DataTemplate[' . $tname . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			break;
		case 'reapply_name':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
				[$id]);

			$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
				[$thold['data_template_id']]);

			$desc  = "Threshold Reapply Suggested Name by User[$user] TH[$id]";

			$desc .= ' DataTemplate[' . $tname . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			break;
		case 'enabled_host':
			$host = db_fetch_row_prepared('SELECT *
			FROM host
			WHERE id = ?',
				[$id]);

			$desc = "Device Enabled by User[$user] Device[$id]";

			break;
		case 'disabled_host':
			$host = db_fetch_row_prepared('SELECT *
			FROM host
			WHERE id = ?',
				[$id]);

			$desc = "Device Disabled by User[$user] Device[$id]";

			break;
		case 'auto_created':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
				[$id]);

			$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
				[$thold['data_template_id']]);

			$desc  = "Threshold Auto-created by User[$user] TH[$id]";

			$desc .= ' DataTemplate[' . $tname . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			break;
		case 'created':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
				[$id]);

			$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
				[$thold['data_template_id']]);

			$desc  = "Threshold Created by User[$user] TH[$id]";

			$desc .= ' DataTemplate[' . $tname . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			break;
		case 'deleted':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
				[$id]);

			$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
				[$thold['data_template_id']]);

			$desc  = "Threshold Deleted by User[$user] TH[$id]";

			$desc .= ' DataTemplate[' . $tname . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			if (cacti_sizeof($message)) {
				$desc .= ' Note[' . implode(', ', $message) . ']';
			}

			break;
		case 'deleted_template':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_template
			WHERE id = ?',
				[$id]);

			$desc  = "Template Deleted by User[$user] TH[$id]";
			$desc .= ' DataTemplate[' . $thold['data_template_name'] . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			break;
		case 'modified':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_data
			WHERE id = ?',
				[$id]);

			$rows  = db_fetch_assoc_prepared('SELECT ptc.data
			FROM plugin_thold_contacts AS ptc
			INNER JOIN plugin_thold_threshold_contact AS pttc
			WHERE ptc.id=pttc.contact_id
			AND pttc.thold_id = ?',
				[$id]);

			$alert_emails = '';

			if (read_config_option('thold_disable_legacy') != 'on') {
				$alert_emails = [];

				if (count($rows)) {
					foreach ($rows as $row) {
						$alert_emails[] = $row['data'];
					}
				}

				$alert_emails = implode(',', $alert_emails);

				if ($alert_emails != '') {
					$alert_emails .= ',' . $thold['notify_extra'];
				} else {
					$alert_emails = $thold['notify_extra'];
				}
			}

			$list = get_thold_notification_emails($thold['notify_alert']);

			if ($list != '') {
				if ($alert_emails != '') {
					$alert_emails .= ',' . $list;
				} else {
					$alert_emails .= $list;
				}
			}

			$warning_emails = '';

			if (read_config_option('thold_disable_legacy') != 'on') {
				$warning_emails = $thold['notify_warning_extra'];
			}

			$list = get_thold_notification_emails($thold['notify_warning']);

			if ($list != '') {
				if ($warning_emails != '') {
					$warning_emails .= ',' . $list;
				} else {
					$warning_emails .= $list;
				}
			}

			if ($message['id'] > 0) {
				$desc = "Threshold Modified by User[$user] TH[$id]";
			} else {
				$desc = "Threshold Created by User[$user] TH[$id]";
			}

			$tname = db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE id = ?',
				[$thold['data_template_id']]);

			$desc .= ' DataTemplate[' . $tname . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			if ($message['template_enabled'] == 'on') {
				$desc .= ' Use Template[On]';
			} else {
				if (isset($thold_types[$thold['thold_type']])) {
					$desc .= ' Type Type[' . $thold_types[$thold['thold_type']] . ']';
				}

				$desc .= ' Enabled: ' . ($thold['thold_enabled'] == 'on' && $thold['thold_per_enabled'] == 'on' ? 'on' : 'off');

				switch ($message['thold_type']) {
					case 0:
						$desc .= ' High[' . $message['thold_hi'] . ']';
						$desc .= ' Low[' . $message['thold_low'] . ']';
						$desc .= ' Trigger[' . plugin_thold_duration_convert($thold['local_data_id'], $message['thold_fail_trigger'], 'alert') . ']';
						$desc .= ' WarnHigh[' . $message['thold_warning_hi'] . ']';
						$desc .= ' WarnLow[' . $message['thold_warning_low'] . ']';
						$desc .= ' WarnTrigger[' . plugin_thold_duration_convert($thold['local_data_id'], $message['thold_warning_fail_trigger'], 'alert') . ']';

						break;
					case 1:
						$desc .= ' BL Type[' . (!isset($message['bl_type']) ? 0 : $message['bl_type']) . ']';

						if ($message['bl_type'] == 1) {
							$desc .= ' BL CF[' . (!isset($message['bl_cf']) ? 'AVG' : $message['bl_cf']) . ']';
						}

						$desc .= ' Range[' . $message['bl_ref_time_range'] . ']';
						$desc .= ' DevUp[' . $message['bl_pct_up'] . ']';
						$desc .= ' DevDown[' . $message['bl_pct_down'] . ']';
						$desc .= ' Trigger[' . $message['bl_fail_trigger'] . ']';

						break;
					case 2:
						$desc .= ' High[' . $message['time_hi'] . ']';
						$desc .= ' Low[' . $message['time_low'] . ']';
						$desc .= ' Trigger[' . $message['time_fail_trigger'] . ']';
						$desc .= ' Time: ' . plugin_thold_duration_convert($thold['local_data_id'], $message['time_fail_length'], 'time') . ']';
						$desc .= ' WarnHigh[' . $message['time_warning_hi'] . ']';
						$desc .= ' WarnLow[' . $message['time_warning_low'] . ']';
						$desc .= ' WarnTrigger[' . $message['time_warning_fail_trigger'] . ']';
						$desc .= ' WarnTime[' . plugin_thold_duration_convert($thold['local_data_id'], $message['time_warning_fail_length'], 'time') . ']';

						break;
				}

				$desc .= ' CDEF[' . $message['cdef'] . ']';
				$desc .= ' ReAlert[' . plugin_thold_duration_convert($thold['local_data_id'], $message['repeat_alert'], 'alert') . ']';
				$desc .= ' AlertEmails[' . $alert_emails . ']';
				$desc .= ' WarnEmails[' . $warning_emails . ']';
			}

			break;
		case 'modified_template':
			$thold = db_fetch_row_prepared('SELECT *
			FROM thold_template
			WHERE id = ?',
				[$id]);

			$rows = db_fetch_assoc_prepared('SELECT ptc.data
			FROM plugin_thold_contacts AS ptc
			INNER JOIN plugin_thold_template_contact AS pttc
			ON ptc.id=pttc.contact_id
			WHERE pttc.template_id = ?',
				[$id]);

			$alert_emails = '';

			if (read_config_option('thold_disable_legacy') != 'on') {
				$alert_emails = [];

				if (count($rows)) {
					foreach ($rows as $row) {
						$alert_emails[] = $row['data'];
					}
				}

				$alert_emails = implode(',', $alert_emails);

				if ($alert_emails != '') {
					$alert_emails .= ',' . $thold['notify_extra'];
				} else {
					$alert_emails = $thold['notify_extra'];
				}
			}

			$list = get_thold_notification_emails($thold['notify_alert']);

			if ($list != '') {
				if ($alert_emails != '') {
					$alert_emails .= ',' . $list;
				} else {
					$alert_emails .= $list;
				}
			}

			$warning_emails = '';

			if (read_config_option('thold_disable_legacy') != 'on') {
				$warning_emails = $thold['notify_warning_extra'];
			}

			$list = get_thold_notification_emails($thold['notify_warning']);

			if ($list != '') {
				if ($warning_emails != '') {
					$warning_emails .= ',' . $list;
				} else {
					$warning_emails .= $list;
				}
			}

			if ($message['id'] > 0) {
				$desc = "Template Modified by User[$user] TT[$id]";
			} else {
				$desc = "Template Created by User[$user] TT[$id]";
			}

			$desc .= ' DataTemplate[' . $thold['data_template_name'] . ']';
			$desc .= ' DataSource[' . $thold['data_source_name'] . ']';

			if (isset($thold_types[$thold['thold_type']])) {
				$desc .= ' Thold Type[' . $thold_types[$message['thold_type']] . ']';
			}

			$desc .= ' Enabled: ' . ($thold['thold_enabled'] == 'on' ? 'on' : 'off');

			switch ($message['thold_type']) {
				case 0:
					$desc .= ' High[' . (isset($message['thold_hi']) ? $message['thold_hi'] : '') . ']';
					$desc .= ' Low[' . (isset($message['thold_low']) ? $message['thold_low'] : '') . ']';
					$desc .= ' Trigger[' . plugin_thold_duration_convert($thold['data_template_id'], (isset($message['thold_fail_trigger']) ? $message['thold_fail_trigger'] : ''), 'alert', 'data_template_id') . ']';
					$desc .= ' WarnHigh[' . (isset($message['thold_warning_hi']) ? $message['thold_warning_hi'] : '') . ']';
					$desc .= ' WarnLow[' . (isset($message['thold_warning_low']) ? $message['thold_warning_low'] : '') . ']';
					$desc .= ' WarnTrigger[' . plugin_thold_duration_convert($thold['data_template_id'], (isset($message['thold_warning_fail_trigger']) ? $message['thold_warning_fail_trigger'] : ''), 'alert', 'data_template_id') . ']';

					break;
				case 1:
					$desc .= ' BL Type[' . (!isset($message['bl_type']) ? 0 : $message['bl_type']) . ']';

					if ($message['bl_type'] == 1) {
						$desc .= ' BL CF[' . (!isset($message['bl_cf']) ? 'AVG' : $message['bl_cf']) . ']';
					}

					$desc .= ' Range[' . $message['bl_ref_time_range'] . ']';
					$desc .= ' DevUp[' . (isset($message['bl_pct_up']) ? $message['bl_pct_up'] : '') . ']';
					$desc .= ' DevDown[' . (isset($message['bl_pct_down']) ? $message['bl_pct_down'] : '') . ']';
					$desc .= ' Trigger[' . $message['bl_fail_trigger'] . ']';

					break;
				case 2:
					$desc .= ' High[' . $message['time_hi'] . ']';
					$desc .= ' Low[' . $message['time_low'] . ']';
					$desc .= ' Trigger[' . $message['time_fail_trigger'] . ']';
					$desc .= ' Time[' . plugin_thold_duration_convert($thold['data_template_id'], $message['time_fail_length'], 'alert', 'data_template_id') . ']';
					$desc .= ' WarnHigh[' . $message['time_warning_hi'] . ']';
					$desc .= ' WarnLow[' . $message['time_warning_low'] . ']';
					$desc .= ' WarnTrigger[' . $message['time_warning_fail_trigger'] . ']';
					$desc .= ' WarnTime[' . plugin_thold_duration_convert($thold['data_template_id'], $message['time_warning_fail_length'], 'alert', 'data_template_id') . ']';

					break;
			}

			$desc .= ' CDEF[' . (isset($message['cdef']) ? $message['cdef'] : '') . ']';
			$desc .= ' ReAlert[' . plugin_thold_duration_convert($thold['data_template_id'], $message['repeat_alert'], 'alert', 'data_template_id') . ']';
			$desc .= ' AlertEmails[' . $alert_emails . ']';
			$desc .= ' WarnEmails[' . $warning_emails . ']';

			break;
	}

	if ($desc != '') {
		thold_cacti_log($desc);
	}
}

/**
 * logger - sends a message to syslog at the configured (or overridden) priority/facility, used for
 * threshold breach/restoral syslog notifications.
 *
 * @param string $subject The message subject/summary text.
 * @param string $urlbreach Additional detail text appended to the syslog message.
 * @param int|string $syslog_priority The syslog priority to use; falls back to the
 *   'thold_syslog_priority' setting (or LOG_WARNING if that's invalid).
 * @param int|string $syslog_facility The syslog facility to use; falls back to the
 *   'thold_syslog_facility' setting (or LOG_DAEMON if unset).
 *
 * @return void
 */
function logger($subject, $urlbreach, $syslog_priority = '', $syslog_facility = '') {
	if ($syslog_priority == '') {
		$syslog_priority = read_config_option('thold_syslog_priority');
	}

	if ($syslog_facility == '') {
		$syslog_facility = read_config_option('thold_syslog_facility');
	}

	if ($syslog_priority > 7 || $syslog_priority < 0 || $syslog_priority == '') {
		$syslog_priority = LOG_WARNING;
		set_config_option('thold_syslog_priority', $syslog_priority);
	}

	if ($syslog_facility == '') {
		$syslog_facility = LOG_DAEMON;
		set_config_option('thold_syslog_facility', $syslog_facility);
	}

	openlog('CactiTholdLog', LOG_PID | LOG_PERROR, $syslog_facility);

	syslog($syslog_priority, $subject . ' - ' . $urlbreach);

	if (function_exists('closelog')) {
		closelog();
	}
}

/**
 * ack_logging - records a threshold acknowledgment: optionally sends a syslog notice, writes a
 * plugin_thold_log entry, and writes a Cacti log line, all noting any operator comments.
 *
 * @param int $thold_id The threshold id being acknowledged.
 * @param string $desc Optional operator comment to include in the log entries.
 *
 * @return void
 */
function ack_logging($thold_id, $desc = '') {
	$thold_data = db_fetch_row_prepared('SELECT name_cache, host_id, thold_hi, thold_low,
		syslog_enabled, syslog_facility, syslog_priority, lastread, local_graph_id
		FROM thold_data
		WHERE id = ?',
		[$thold_id]);

	if ($thold_data['syslog_enabled']) {
		openlog('CactiTholdLog', LOG_PID | LOG_PERROR, $thold_data['syslog_facility']);

		syslog($thold_data['syslog_priority'], 'Threshold ' . $thold_id . ' has been acknowledged. Additional Comments: ' . $desc);
	}

	$status = 99;

	thold_log(
		[
			'type'            => 99,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_id,
			'threshold_value' => '',
			'current'         => $thold_data['lastread'],
			'status'          => $status,
			'description'     => 'Threshold Name ' . $thold_data['name_cache'] . ' has been acknowledged. Additional Comments: "' . $desc . '"',
			'emails'          => '',
			'bcc_emails'      => ''
		]
	);

	cacti_log('Threshold TH[' . $thold_id . '] has been acknowledged. Additional Comments: ' . $desc);
}

/**
 * thold_cacti_log - writes a thold-prefixed message to the Cacti log file and/or syslog per the
 * 'log_destination' setting, optionally also echoing a running-elapsed-time-prefixed line to
 * stdout.
 *
 * @param string $string The message to log.
 * @param string $thread Optional thread/context identifier included in the log prefix.
 * @param bool $stdout Whether to also print the message (with elapsed time) to stdout.
 *
 * @global array $config Cacti's global configuration array.
 * @global bool $debug Whether debug logging is enabled for this request.
 *
 * @return void
 */
function thold_cacti_log($string, $thread = '', $stdout = false) {
	global $config, $debug;
	static $start = null;

	$environ = 'THOLD' . ($thread != '' ? ' THREAD[' . $thread . ']' : '');

	// fill in the current date for printing in the log
	if (defined('CACTI_DATE_TIME_FORMAT')) {
		$date = date(CACTI_DATE_TIME_FORMAT);
	} else {
		$date = date('Y-m-d H:i:s');
	}

	// determine how to log data
	$logdestination = read_config_option('log_destination');
	$logfile        = read_config_option('path_cactilog');

	// format the message
	if ($stdout) {
		if ($start == null) {
			$start = microtime(true);
			$total = 0.00;
		} else {
			$total = microtime(true) - $start;
		}

		if (!$debug) {
			printf('Total[%0.4f] - %s: %s' . PHP_EOL, $total, $environ, trim($string));
		} else {
			printf('Total[%0.4f] DEBUG: %s' . PHP_EOL, $total, trim($string));
		}
	}

	$message = "$date - " . $environ . ': ' . trim($string) . "\n";

	// Log to Logfile
	if ((($logdestination == 1) || ($logdestination == 2)) && (read_config_option('log_verbosity') != POLLER_VERBOSITY_NONE)) {
		if ($logfile == '') {
			$logfile = $config['base_path'] . '/log/cacti.log';
		}

		// print the data to the log (append)
		$fp = @fopen($logfile, 'a');

		if ($fp) {
			@fwrite($fp, $message);
			fclose($fp);
		}
	}

	// Log to Syslog/Eventlog
	// Syslog is currently Unstable in Win32
	if (($logdestination == 2) || ($logdestination == 3)) {
		$string   = strip_tags($string);
		$log_type = '';

		if (substr_count($string,'ERROR:')) {
			$log_type = 'err';
		} elseif (substr_count($string,'WARNING:')) {
			$log_type = 'warn';
		} elseif (substr_count($string,'STATS:')) {
			$log_type = 'stat';
		} elseif (substr_count($string,'NOTICE:')) {
			$log_type = 'note';
		}

		if (strlen($log_type)) {
			if ($config['cacti_server_os'] == 'win32') {
				openlog('Cacti', LOG_NDELAY | LOG_PID, LOG_USER);
			} else {
				openlog('Cacti', LOG_NDELAY | LOG_PID, LOG_SYSLOG);
			}

			if (($log_type == 'err') && (read_config_option('log_perror'))) {
				syslog(LOG_CRIT, $environ . ': ' . $string);
			}

			if (($log_type == 'warn') && (read_config_option('log_pwarn'))) {
				syslog(LOG_WARNING, $environ . ': ' . $string);
			}

			if ((($log_type == 'stat') || ($log_type == 'note')) && (read_config_option('log_pstats'))) {
				syslog(LOG_INFO, $environ . ': ' . $string);
			}

			closelog();
		}
	}
}

/**
 * thold_error_handler - a PHP error handler that logs errors to the Cacti log (at debug
 * verbosity), suppressing a couple of known-benign notices (timezone/reference-related).
 *
 * @param int $errno The PHP error level constant.
 * @param string $errmsg The error message text.
 * @param string $filename The file the error occurred in.
 * @param int $linenum The line number the error occurred on.
 * @param array $vars Unused; retained for compatibility with PHP's error handler signature.
 *
 * @return void
 */
function thold_error_handler($errno, $errmsg, $filename, $linenum, $vars = []) {
	if (read_config_option('log_verbosity') >= POLLER_VERBOSITY_DEBUG) {
		// define all error types
		$errortype = [
			E_ERROR             => 'Error',
			E_WARNING           => 'Warning',
			E_PARSE             => 'Parsing Error',
			E_NOTICE            => 'Notice',
			E_CORE_ERROR        => 'Core Error',
			E_CORE_WARNING      => 'Core Warning',
			E_COMPILE_ERROR     => 'Compile Error',
			E_COMPILE_WARNING   => 'Compile Warning',
			E_USER_ERROR        => 'User Error',
			E_USER_WARNING      => 'User Warning',
			E_USER_NOTICE       => 'User Notice',
			E_STRICT            => 'Runtime Notice'
		];

		if (defined('E_RECOVERABLE_ERROR')) {
			$errortype[E_RECOVERABLE_ERROR] = 'Catchable Fatal Error';
		}

		if (defined('E_DEPRECATED')) {
			$errortype[E_DEPRECATED] = 'Deprecated Warning';
		}

		// create an error string for the log
		$err = "ERRNO:'" . $errno . "' TYPE:'" . $errortype[$errno] .
			"' MESSAGE:'" . $errmsg . "' IN FILE:'" . $filename .
			"' LINE NO:'" . $linenum . "'";

		// let's ignore some lesser issues
		if (substr_count($errmsg, 'date_default_timezone')) {
			return;
		}

		if (substr_count($errmsg, 'Only variables')) {
			return;
		}

		// log the error to the Cacti log
		cacti_log('PROGERR: ' . $err, false, 'THOLD');
	}

	return;
}
