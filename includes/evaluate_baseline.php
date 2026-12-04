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
 * Evaluation of a Baseline threshold (thold_type 1), called by thold_check_threshold().
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_check_threshold_baseline - evaluates one Baseline threshold against its current reading:
 * thold_check_baseline() compares it with the reference statistics, then the restored or
 * breached handler runs, and the baseline state is stored. An active exception (-2) or a
 * missing reference (-1) changes nothing but the stored state.
 *
 * @param array $thold_data The threshold row, updated in place with the new state and counters.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row (or the polling stand-in) from thold_evaluation_device().
 * @param bool  $maint_dev  Whether the device is in a maintenance window: log only, do not count or notify.
 * @param array $overwrite  SNMP trap overrides (the device's SNMP Engine ID).
 *
 * @return void
 */
function thold_check_threshold_baseline(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite) {
	$state = [
		'bl_alert_prev'   => $thold_data['bl_alert'],
		'bl_fail_trigger' => ($thold_data['bl_fail_trigger'] == '' ? $context['alert_bl_trigger'] : $thold_data['bl_fail_trigger']),
	];

	$thold_data['bl_alert'] = thold_check_baseline($thold_data['local_data_id'], $thold_data['data_source_name'], $thold_data['lastread'], $thold_data);

	switch($thold_data['bl_alert']) {
		case -2:	// exception is active, Future Release 'todo'
			break;
		case -1:	// reference value not available, Future Release 'todo'
			break;
		case 0:		// all clear
			thold_baseline_restored($thold_data, $context, $h, $maint_dev, $overwrite, $state);

			break;
		case 1: // value is below calculated threshold
		case 2: // value is above calculated threshold
			thold_baseline_breached($thold_data, $context, $h, $maint_dev, $overwrite, $state);

			break;
	}

	db_execute_prepared('UPDATE thold_data
	SET thold_alert = 0,
	thold_fail_count = 0,
	bl_alert = ?,
	bl_fail_count = ?,
	thold_low = ?,
	thold_hi = ?,
	bl_thold_valid = ?
	WHERE id = ?',
		[
			$thold_data['bl_alert'],
			$thold_data['bl_fail_count'],
			$thold_data['thold_low'],
			$thold_data['thold_hi'],
			$thold_data['bl_thold_valid'],
			$thold_data['id']
		]
	);
}

/**
 * thold_baseline_realert_due - whether a Baseline breach past its trigger is due a re-alert: the
 * breach count is a multiple of the threshold's repeat interval, or of the global re-alert setting
 * when the threshold has none. Pure.
 *
 * @param mixed $count        The breach count after this reading.
 * @param mixed $trigger      The effective fail trigger.
 * @param mixed $repeat_alert The threshold's repeat interval, or '' to use $realert.
 * @param mixed $realert      The global re-alert setting.
 *
 * @return bool
 */
function thold_baseline_realert_due($count, $trigger, $repeat_alert, $realert) {
	$ra_modulo = ($repeat_alert == '' ? $realert : $repeat_alert);

	return ($count > $trigger && !empty($ra_modulo) && ($count % $ra_modulo) == 0);
}

/**
 * thold_baseline_restored - Baseline evaluation when the reading is back within the baseline:
 * when the threshold had alerted, sends the restoral notification (once the breach count reached
 * the trigger) and logs it, then resets the breach count.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $state      The previous alert state and the effective fail trigger.
 *
 * @return void
 */
function thold_baseline_restored(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $state) {
	$syslog                  = $context['syslog'];
	$syslog_priority         = $context['syslog_priority'];
	$syslog_facility         = $context['syslog_facility'];
	$thold_snmp_traps        = $context['thold_snmp_traps'];
	$thold_snmp_normal_traps = $context['thold_snmp_normal_traps'];
	$notify_different        = $context['notify_different'];
	$file_array              = $context['file_array'];
	$url                     = $context['url'];
	$lastread                = $context['lastread'];
	$alert_emails            = $context['alert_emails'];
	$alert_bcc_emails        = $context['alert_bcc_emails'];
	$warning_emails          = $context['warning_emails'];
	$warning_bcc_emails      = $context['warning_bcc_emails'];
	$bl_alert_prev           = $state['bl_alert_prev'];
	$bl_fail_trigger         = $state['bl_fail_trigger'];

	// if we were at an alert status before
	if ($bl_alert_prev != 0) {
		thold_debug('Threshold Baseline check is Normal');

		$subject = get_email_subject('NORMAL', false, $lastread, false, false, $thold_data);

		if ($thold_data['bl_fail_count'] >= $bl_fail_trigger && $thold_data['restored_alert'] != 'on' && !$maint_dev) {
			thold_debug('Threshold Baseline check returned to normal');

			if ($syslog) {
				logger($subject, $url, $syslog_priority, $syslog_facility);
			}

			$message = thold_mail_notification($alert_emails, $alert_bcc_emails, $subject, 'restoral', $thold_data['notify_alert'], $file_array, $thold_data, $h, $thold_data['graph_timespan']);

			if ($notify_different) {
				$notify_list_id = $thold_data['notify_warning'];
				$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

				if (trim($warning_emails) != '') {
					thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file);
				}
			}

			thold_command_execution($thold_data, $h, false, false, true);

			$save = [
				'class'      => 'blnormal',
				'thold_data' => $thold_data,
				'subject'    => $subject,
				'host_data'  => $h
			];

			api_plugin_hook_function('thold_action', $save);

			if ($thold_snmp_traps && $thold_snmp_normal_traps) {
				$thold_snmp_data = get_thold_snmp_data($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread']);

				$thold_snmp_data['eventClass']    = 1;
				$thold_snmp_data['eventSeverity'] = 1;
				$thold_snmp_data['eventStatus']   = 1;
				$thold_snmp_data['eventDeviceIp'] = gethostbyname($h['hostname']);

				$thold_snmp_data['eventNotificationType'] = ST_NOTIFYRS + 1;

				thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
			}

			if ($thold_data['reset_ack'] == 'on') {
				db_execute_prepared('UPDATE thold_data
				SET acknowledgment = ""
				WHERE id = ?',
					[$thold_data['id']]);
			}

			// Set the return to normal time
			db_execute_prepared('UPDATE thold_data SET lastchanged = NOW() WHERE id = ?', [$thold_data['id']]);

			thold_log([
				'type'            => 1,
				'time'            => time(),
				'host_id'         => $thold_data['host_id'],
				'local_graph_id'  => $thold_data['local_graph_id'],
				'threshold_id'    => $thold_data['id'],
				'threshold_value' => '',
				'current'         => $thold_data['lastread'],
				'status'          => ST_RESTORAL,
				'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
				'emails'          => $alert_emails,
				'bcc_emails'      => $alert_bcc_emails]
			);
		}
	}

	$thold_data['bl_fail_count'] = 0;
}

/**
 * thold_baseline_breached - Baseline evaluation when the reading is outside the baseline: counts
 * the breach and, at the trigger or a re-alert, marks the alert and sends the alert notification;
 * otherwise logs the breach.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $state      The previous alert state and the effective fail trigger.
 *
 * @return void
 */
function thold_baseline_breached(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $state) {
	$syslog                 = $context['syslog'];
	$syslog_priority        = $context['syslog_priority'];
	$syslog_facility        = $context['syslog_facility'];
	$realert                = $context['realert'];
	$thold_snmp_traps       = $context['thold_snmp_traps'];
	$cacti_polling_interval = $context['cacti_polling_interval'];
	$notify_different       = $context['notify_different'];
	$file_array             = $context['file_array'];
	$url                    = $context['url'];
	$lastread               = $context['lastread'];
	$alert_emails           = $context['alert_emails'];
	$alert_bcc_emails       = $context['alert_bcc_emails'];
	$warning_emails         = $context['warning_emails'];
	$warning_bcc_emails     = $context['warning_bcc_emails'];
	$bl_fail_trigger        = $state['bl_fail_trigger'];

	if (!$maint_dev) {
		$thold_data['bl_fail_count']++;
	}

	$breach_up   = ($thold_data['bl_alert'] == STAT_HI);
	$breach_down = ($thold_data['bl_alert'] == STAT_LO);

	thold_debug('Threshold Baseline check breached');

	// re-alert?
	$ra = thold_baseline_realert_due($thold_data['bl_fail_count'], $bl_fail_trigger, $thold_data['repeat_alert'], $realert);

	if ($thold_data['bl_fail_count'] == $bl_fail_trigger || $ra) {
		if (!$ra) {
			db_execute_prepared('UPDATE thold_data
			SET lastchanged = NOW()
			WHERE id = ?',
				[$thold_data['id']]);

			if ($thold_data['persist_ack'] == 'on' || $thold_data['reset_ack'] == 'on') {
				db_execute_prepared('UPDATE thold_data
				SET acknowledgment = "on"
				WHERE id = ?',
					[$thold_data['id']]);
			}
		}

		// If this is a realert and the operator has reset the ack, don't notify
		if ($ra && $thold_data['reset_ack'] == 'on' && $thold_data['acknowledgment'] == '') {
			$suspend_notify = true;
		} else {
			$suspend_notify = false;
		}

		$subject = get_email_subject('ALERT', false, $lastread, $ra, $breach_up, $thold_data);

		if (!$suspend_notify && !$maint_dev) {
			thold_debug('Alerting is necessary');

			if ($syslog) {
				logger($subject, $url, $syslog_priority, $syslog_facility);
			}

			$message = thold_mail_notification($alert_emails, $alert_bcc_emails, $subject, 'alert', $thold_data['notify_alert'], $file_array, $thold_data, $h, $thold_data['graph_timespan']);

			if ($notify_different) {
				$notify_list_id = $thold_data['notify_warning'];
				$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

				if (trim($warning_emails) != '') {
					thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file);
				}
			}

			thold_command_execution($thold_data, $h, $breach_up, $breach_down, false);

			$save = [
				'class'               => 'blalert',
				'thold_data'          => $thold_data,
				'subject'             => $subject,
				'repeat_alert'        => $ra,
				'host_data'           => $h,
				'breach_up'           => $breach_up,
				'breach_down'         => $breach_down
			];

			api_plugin_hook_function('thold_action', $save);

			if ($thold_snmp_traps) {
				$thold_snmp_data = get_thold_snmp_data($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread']);

				$thold_snmp_data['eventClass']            = 3;
				$thold_snmp_data['eventSeverity']         = $thold_data['snmp_event_severity'];
				$thold_snmp_data['eventStatus']           = $thold_data['bl_alert'] + 1;
				$thold_snmp_data['eventRealertStatus']    = ($ra ? ($breach_up ? 3 : 2) : 1);
				$thold_snmp_data['eventNotificationType'] = ($ra ? ST_NOTIFYRA : ST_NOTIFYAL) + 1;
				$thold_snmp_data['eventFailCount']        = $thold_data['bl_fail_count'];
				$thold_snmp_data['eventFailDuration']     = $thold_data['bl_fail_count'] * $cacti_polling_interval;
				$thold_snmp_data['eventFailCountTrigger'] = $bl_fail_trigger;
				$thold_snmp_data['eventDeviceIp']         = gethostbyname($h['hostname']);
				$thold_snmp_data['eventDescription']      = str_replace(
					['<FAIL_COUNT>', '<FAIL_DURATION>'],
					[$thold_snmp_data['eventFailCount'], $thold_snmp_data['eventFailDuration']],
					$thold_snmp_data['eventDescription']
				);

				thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
			}
		}

		thold_log([
			'type'            => 1,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($breach_up ? $thold_data['bl_pct_up'] : $thold_data['bl_pct_down']),
			'current'         => $thold_data['lastread'],
			'status'          => ($ra ? ST_NOTIFYRA : ST_NOTIFYAL),
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $alert_emails,
			'bcc_emails'      => $alert_bcc_emails]
		);
	} else {
		$subject = 'Thold Baseline Cache Log';

		thold_log([
			'type'            => 1,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($breach_up ? $thold_data['bl_pct_up'] : $thold_data['bl_pct_down']),
			'current'         => $thold_data['lastread'],
			'status'          => ST_TRIGGERA,
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $alert_emails,
			'bcc_emails'      => $alert_bcc_emails]
		);
	}
}
