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
 * Evaluation of a Hi / Low threshold (thold_type 0), called by thold_check_threshold().
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_check_threshold_hilow - evaluates one Hi / Low threshold against its current reading:
 * classifies the reading, then hands it to the alert, warning or normal handler.
 *
 * @param array $thold_data The threshold row, updated in place with the new state and counters.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row (or the polling stand-in) from thold_evaluation_device().
 * @param bool  $maint_dev  Whether the device is in a maintenance window: log only, do not count or notify.
 * @param array $overwrite  SNMP trap overrides (the device's SNMP Engine ID).
 *
 * @return void
 */
function thold_check_threshold_hilow(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite) {
	$breach = thold_hilow_classify($thold_data);

	// is in alert status
	if ($breach['breach_up'] || $breach['breach_down']) {
		thold_hilow_alert($thold_data, $context, $h, $maint_dev, $overwrite, $breach);
	} elseif ($breach['warning_breach_up'] || $breach['warning_breach_down']) {
		thold_hilow_warning($thold_data, $context, $h, $maint_dev, $overwrite, $breach);
	} else {
		thold_hilow_normal($thold_data, $context, $h, $maint_dev, $overwrite, $breach);
	}
}

/**
 * thold_hilow_classify - which Hi / Low limits the current reading breaches. Pure: reads only the
 * threshold row. A reading that is not numeric breaches nothing.
 *
 * @param array $thold_data The threshold row (lastread and the four limits).
 *
 * @return array{breach_up: bool, breach_down: bool, warning_breach_up: bool, warning_breach_down: bool}
 */
function thold_hilow_classify(array $thold_data) {
	if (!is_numeric($thold_data['lastread'])) {
		return ['breach_up' => false, 'breach_down' => false, 'warning_breach_up' => false, 'warning_breach_down' => false];
	}

	return [
		'breach_up'           => ($thold_data['thold_hi'] != '' && $thold_data['lastread'] > $thold_data['thold_hi']),
		'breach_down'         => ($thold_data['thold_low'] != '' && $thold_data['lastread'] < $thold_data['thold_low']),
		'warning_breach_up'   => ($thold_data['thold_warning_hi'] != '' && $thold_data['lastread'] > $thold_data['thold_warning_hi']),
		'warning_breach_down' => ($thold_data['thold_warning_low'] != '' && $thold_data['lastread'] < $thold_data['thold_warning_low']),
	];
}

/**
 * thold_hilow_alert - Hi / Low evaluation when the reading breaches an alert limit: counts the
 * breach, and when the trigger count or a re-alert interval is reached marks the alert and sends
 * the alert notification.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_hilow_classify().
 *
 * @return void
 */
function thold_hilow_alert(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach) {
	$syslog                 = $context['syslog'];
	$syslog_priority        = $context['syslog_priority'];
	$syslog_facility        = $context['syslog_facility'];
	$thold_snmp_traps       = $context['thold_snmp_traps'];
	$cacti_polling_interval = $context['cacti_polling_interval'];
	$trigger                = $context['trigger'];
	$notify_different       = $context['notify_different'];
	$file_array             = $context['file_array'];
	$url                    = $context['url'];
	$lastread               = $context['lastread'];
	$alert_emails           = $context['alert_emails'];
	$alert_bcc_emails       = $context['alert_bcc_emails'];
	$warning_emails         = $context['warning_emails'];
	$warning_bcc_emails     = $context['warning_bcc_emails'];
	$breach_up              = $breach['breach_up'];
	$breach_down            = $breach['breach_down'];
	$warning_breach_up      = $breach['warning_breach_up'];
	$warning_breach_down    = $breach['warning_breach_down'];

	thold_debug('Threshold HI / Low check breached HI:' . $thold_data['thold_hi'] . '  LOW:' . $thold_data['thold_low'] . ' VALUE:' . $thold_data['lastread']);

	$step = thold_breach_count_step($thold_data['thold_fail_count'], $trigger, $thold_data['repeat_alert'], $maint_dev);

	$thold_data['thold_fail_count'] = $step['count'];
	$ra                             = $step['ra'];
	$notify                         = $step['notify'];

	$thold_data['thold_alert'] = ($breach_up ? STAT_HI : STAT_LO);

	if ($notify && !$ra) {
		thold_mark_new_breach($thold_data);
	}

	// If this is a realert and the operator has reset the ack, don't notify
	$suspend_notify = $notify && thold_realert_suspended($ra, $thold_data);

	$subject = get_email_subject('ALERT', false, $lastread, $ra, $breach_up, $thold_data);

	if ($notify) {
		if (!$suspend_notify && !$maint_dev) {
			thold_debug('Alerting is necessary');

			$notify_list_id = $thold_data['notify_alert'];
			$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

			if ($syslog) {
				logger($subject, $url, $syslog_priority, $syslog_facility);
			}

			if (trim($alert_emails) != '') {
				$message = get_thold_alert_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

				thold_mail($alert_emails, $alert_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file);
			}

			if ($notify_different) {
				$notify_list_id = $thold_data['notify_warning'];
				$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

				if (trim($warning_emails) != '') {
					thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file);
				}
			}

			thold_command_execution($thold_data, $h, $breach_up, $breach_down);

			$save = [
				'class'               => 'alert',
				'thold_data'          => $thold_data,
				'subject'             => $subject,
				'repeat_alert'        => $ra,
				'host_data'           => $h,
				'breach_up'           => $breach_up,
				'breach_down'         => $breach_down,
				'warning_breach_up'   => $warning_breach_up,
				'warning_breach_down' => $warning_breach_down
			];

			api_plugin_hook_function('thold_action', $save);

			if ($thold_snmp_traps) {
				$thold_snmp_data = get_thold_snmp_data($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread']);

				$thold_snmp_data['eventClass']               = 3;
				$thold_snmp_data['eventSeverity']            = $thold_data['snmp_event_severity'];
				$thold_snmp_data['eventStatus']              = $thold_data['thold_alert'] + 1;
				$thold_snmp_data['eventRealertStatus']       = ($ra ? ($breach_up ? 3 : 2) : 1);
				$thold_snmp_data['eventNotificationType']    = ($ra ? ST_NOTIFYRA : ST_NOTIFYAL) + 1;
				$thold_snmp_data['eventFailCount']           = $thold_data['thold_fail_count'];
				$thold_snmp_data['eventFailDuration']        = $thold_data['thold_fail_count'] * $cacti_polling_interval;
				$thold_snmp_data['eventFailDurationTrigger'] = $trigger * $cacti_polling_interval;
				$thold_snmp_data['eventDeviceIp']            = gethostbyname($h['hostname']);
				$thold_snmp_data['eventDescription']         = str_replace(
					['<FAIL_COUNT>', '<FAIL_DURATION>'],
					[$thold_snmp_data['eventFailCount'], $thold_snmp_data['eventFailDuration']],
					$thold_snmp_data['eventDescription']
				);

				thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
			}
		}

		thold_log([
			'type'            => 0,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($breach_up ? $thold_data['thold_hi'] : $thold_data['thold_low']),
			'current'         => $thold_data['lastread'],
			'status'          => ($ra ? ST_NOTIFYRA : ST_NOTIFYAL),
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $alert_emails,
			'bcc_emails'      => $alert_bcc_emails]
		);
	}

	db_execute_prepared('UPDATE thold_data
	SET thold_alert = ?,
	thold_fail_count = ?,
	thold_warning_fail_count = 0
	WHERE id = ?',
		[$thold_data['thold_alert'], $thold_data['thold_fail_count'], $thold_data['id']]);
}

/**
 * thold_hilow_warning - Hi / Low evaluation when the reading breaches only a warning limit:
 * counts the breach and sends the warning notification, or the alert-to-warning notification when
 * an alert has eased.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_hilow_classify().
 *
 * @return void
 */
function thold_hilow_warning(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach) {
	$syslog                   = $context['syslog'];
	$syslog_priority          = $context['syslog_priority'];
	$syslog_facility          = $context['syslog_facility'];
	$thold_snmp_traps         = $context['thold_snmp_traps'];
	$thold_snmp_warning_traps = $context['thold_snmp_warning_traps'];
	$cacti_polling_interval   = $context['cacti_polling_interval'];
	$trigger                  = $context['trigger'];
	$warning_trigger          = $context['warning_trigger'];
	$file_array               = $context['file_array'];
	$url                      = $context['url'];
	$lastread                 = $context['lastread'];
	$warning_emails           = $context['warning_emails'];
	$warning_bcc_emails       = $context['warning_bcc_emails'];
	$breach_up                = $breach['breach_up'];
	$breach_down              = $breach['breach_down'];
	$warning_breach_up        = $breach['warning_breach_up'];
	$warning_breach_down      = $breach['warning_breach_down'];

	thold_debug('Threshold HI / Low Warning check breached HI:' . $thold_data['thold_warning_hi'] .
		' LOW:' . $thold_data['thold_warning_low'] .
		' VALUE:' . $thold_data['lastread'] .
		' TRIGGER:' . $trigger .
		' WRNCNT:' . $thold_data['thold_warning_fail_count']);

	$step = thold_breach_count_step($thold_data['thold_warning_fail_count'], $warning_trigger, $thold_data['repeat_alert'], $maint_dev);

	$thold_data['thold_warning_fail_count'] = $step['count'];
	$ra                                     = $step['ra'];
	$notify                                 = $step['notify'];

	$thold_data['thold_alert'] = ($warning_breach_up ? STAT_HI : STAT_LO);

	if ($notify && !$ra) {
		thold_mark_new_breach($thold_data);
	}

	// If this is a realert and the operator has reset the ack, don't notify
	$suspend_notify = $notify && thold_realert_suspended($ra, $thold_data);

	if ($notify) {
		$etrigger = false;
	} else {
		$etrigger = true;
	}

	$subject = get_email_subject('WARNING', $etrigger, $lastread, $ra, $warning_breach_up, $thold_data);

	if ($notify) {
		if (!$suspend_notify && !$maint_dev) {
			thold_debug('Alerting is necessary');

			if ($syslog) {
				logger($subject, $url, $syslog_priority, $syslog_facility);
			}

			$message = thold_mail_notification($warning_emails, $warning_bcc_emails, $subject, 'warning', $thold_data['notify_warning'], $file_array, $thold_data, $h, $thold_data['graph_timespan']);

			$save = [
				'class'               => 'warn',
				'thold_data'          => $thold_data,
				'subject'             => $subject,
				'repeat_alert'        => $ra,
				'host_data'           => $h,
				'breach_up'           => $breach_up,
				'breach_down'         => $breach_down,
				'warning_breach_up'   => $warning_breach_up,
				'warning_breach_down' => $warning_breach_down
			];

			api_plugin_hook_function('thold_action', $save);

			if ($thold_snmp_traps && $thold_snmp_warning_traps) {
				$thold_snmp_data = get_thold_snmp_data($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread']);

				$thold_snmp_data['eventClass']               = 2;
				$thold_snmp_data['eventSeverity']            = $thold_data['snmp_event_warning_severity'];
				$thold_snmp_data['eventStatus']              = $thold_data['thold_alert'] + 1;
				$thold_snmp_data['eventRealertStatus']       = ($ra ? ($warning_breach_up ? 3 : 2) : 1);
				$thold_snmp_data['eventNotificationType']    = ($ra ? ST_NOTIFYRAW : ST_NOTIFYWA) + 1;
				$thold_snmp_data['eventFailCount']           = $thold_data['thold_warning_fail_count'];
				$thold_snmp_data['eventFailDuration']        = $thold_data['thold_warning_fail_count'] * $cacti_polling_interval;
				$thold_snmp_data['eventFailDurationTrigger'] = $warning_trigger * $cacti_polling_interval;
				$thold_snmp_data['eventDeviceIp']            = gethostbyname($h['hostname']);
				$thold_snmp_data['eventDescription']         = str_replace(
					['<FAIL_COUNT>', '<FAIL_DURATION>'],
					[$thold_snmp_data['eventFailCount'], $thold_snmp_data['eventFailDuration']],
					$thold_snmp_data['eventDescription']
				);

				thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
			}
		}

		thold_log([
			'type'            => 0,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($warning_breach_up ? $thold_data['thold_warning_hi'] : $thold_data['thold_warning_low']),
			'current'         => $thold_data['lastread'],
			'status'          => ($ra ? ST_NOTIFYRAW : ST_NOTIFYWA),
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $warning_emails,
			'bcc_emails'      => $warning_bcc_emails]
		);
	} elseif (($thold_data['thold_warning_fail_count'] >= $warning_trigger) && ($thold_data['thold_fail_count'] >= $trigger)) {
		thold_hilow_alert_to_warning($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $ra);
	}

	db_execute_prepared('UPDATE thold_data
	SET thold_alert = ?,
	thold_warning_fail_count = ?,
	thold_fail_count = 0
	WHERE id = ?',
		[$thold_data['thold_alert'], $thold_data['thold_warning_fail_count'], $thold_data['id']]);
}

/**
 * thold_hilow_alert_to_warning - Hi / Low evaluation when an alert has eased to a warning: sends
 * the ALERT > WARNING notification and logs it.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_hilow_classify().
 * @param bool  $ra         Whether this is a re-alert.
 *
 * @return void
 */
function thold_hilow_alert_to_warning(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach, $ra) {
	$thold_snmp_traps         = $context['thold_snmp_traps'];
	$thold_snmp_warning_traps = $context['thold_snmp_warning_traps'];
	$cacti_polling_interval   = $context['cacti_polling_interval'];
	$trigger                  = $context['trigger'];
	$notify_different         = $context['notify_different'];
	$file_array               = $context['file_array'];
	$lastread                 = $context['lastread'];
	$alert_emails             = $context['alert_emails'];
	$alert_bcc_emails         = $context['alert_bcc_emails'];
	$warning_emails           = $context['warning_emails'];
	$warning_bcc_emails       = $context['warning_bcc_emails'];
	$breach_up                = $breach['breach_up'];
	$breach_down              = $breach['breach_down'];
	$warning_breach_up        = $breach['warning_breach_up'];
	$warning_breach_down      = $breach['warning_breach_down'];

	$subject = get_email_subject('ALERT > WARNING', false, $lastread, $ra, $warning_breach_up, $thold_data);

	// If this is a realert and the operator has reset the ack, don't notify
	if ($ra && $thold_data['reset_ack'] == 'on' && $thold_data['acknowledgment'] == '') {
		$suspend_notify = true;
	} else {
		$suspend_notify = false;
	}

	if (!$suspend_notify && !$maint_dev) {
		$message = thold_mail_notification($alert_emails, $alert_bcc_emails, $subject, 'warning', $thold_data['notify_alert'], $file_array, $thold_data, $h, $thold_data['graph_timespan']);

		if ($notify_different) {
			$notify_list_id = $thold_data['notify_warning'];
			$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

			if (trim($warning_emails) != '') {
				thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file);
			}
		}

		$save = [
			'class'               => 'alert2warn',
			'thold_data'          => $thold_data,
			'subject'             => $subject,
			'repeat_alert'        => $ra,
			'host_data'           => $h,
			'breach_up'           => $breach_up,
			'breach_down'         => $breach_down,
			'warning_breach_up'   => $warning_breach_up,
			'warning_breach_down' => $warning_breach_down
		];

		api_plugin_hook_function('thold_action', $save);

		if ($thold_snmp_traps && $thold_snmp_warning_traps) {
			$thold_snmp_data = get_thold_snmp_data($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread']);

			$thold_snmp_data['eventClass']               = 2;
			$thold_snmp_data['eventSeverity']            = $thold_data['snmp_event_warning_severity'];
			$thold_snmp_data['eventStatus']              = $thold_data['thold_alert'] + 1;
			$thold_snmp_data['eventNotificationType']    = ST_NOTIFYAW + 1;
			$thold_snmp_data['eventFailCount']           = $thold_data['thold_warning_fail_count'];
			$thold_snmp_data['eventFailDuration']        = $thold_data['thold_warning_fail_count'] * $cacti_polling_interval;
			$thold_snmp_data['eventFailDurationTrigger'] = $trigger * $cacti_polling_interval;
			$thold_snmp_data['eventDeviceIp']            = gethostbyname($h['hostname']);
			$thold_snmp_data['eventDescription']         = str_replace(
				['<FAIL_COUNT>', '<FAIL_DURATION>'],
				[$thold_snmp_data['eventFailCount'], $thold_snmp_data['eventFailDuration']],
				$thold_snmp_data['eventDescription']
			);

			thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
		}
	}

	thold_log([
		'type'            => 0,
		'time'            => time(),
		'host_id'         => $thold_data['host_id'],
		'local_graph_id'  => $thold_data['local_graph_id'],
		'threshold_id'    => $thold_data['id'],
		'threshold_value' => ($warning_breach_up ? $thold_data['thold_warning_hi'] : $thold_data['thold_warning_low']),
		'current'         => $thold_data['lastread'],
		'status'          => ST_NOTIFYAW,
		'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
		'emails'          => $alert_emails,
		'bcc_emails'      => $alert_bcc_emails]
	);
}

/**
 * thold_hilow_normal - Hi / Low evaluation when the reading is back within all limits: resets the
 * alert and, when a warning or alert had been notified, sends the restoral notification.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_hilow_classify().
 *
 * @return void
 */
function thold_hilow_normal(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach) {
	$trigger          = $context['trigger'];
	$warning_trigger  = $context['warning_trigger'];
	$alertstat        = $context['alertstat'];
	$lastread         = $context['lastread'];
	$alert_emails     = $context['alert_emails'];
	$alert_bcc_emails = $context['alert_bcc_emails'];

	thold_debug('Threshold HI / Low check is Normal HI:' . $thold_data['thold_hi'] . '  LOW:' . $thold_data['thold_low'] . ' VALUE:' . $thold_data['lastread']);

	$subject = get_email_subject('NORMAL', false, $lastread, false, false, $thold_data);

	// if we were at an alert status before
	if ($alertstat != 0) {
		db_execute_prepared('UPDATE thold_data
		SET thold_alert = 0,
		thold_fail_count = 0,
		lastchanged = NOW(),
		thold_warning_fail_count=0
		WHERE id = ?',
			[$thold_data['id']]);

		if ($thold_data['reset_ack'] == 'on') {
			db_execute_prepared('UPDATE thold_data
			SET acknowledgment=""
			WHERE id = ?',
				[$thold_data['id']]);
		}

		if ($thold_data['thold_warning_fail_count'] >= $warning_trigger && $thold_data['restored_alert'] != 'on' && !$maint_dev) {
			thold_hilow_restoral_from_warning($thold_data, $context, $h, $overwrite, $breach, $subject);
		} elseif ($thold_data['thold_fail_count'] >= $trigger && $thold_data['restored_alert'] != 'on' && !$maint_dev) {
			thold_hilow_restoral_from_alert($thold_data, $context, $h, $overwrite, $breach, $subject);
		}

		if ($maint_dev) {
			thold_log([
				'type'            => 0,
				'time'            => time(),
				'host_id'         => $thold_data['host_id'],
				'local_graph_id'  => $thold_data['local_graph_id'],
				'threshold_id'    => $thold_data['id'],
				'threshold_value' => '',
				'current'         => $thold_data['lastread'],
				'status'          => ST_NOTIFYRS,
				'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
				'emails'          => $alert_emails,
				'bcc_emails'      => $alert_bcc_emails]
			);
		}
	}
}

/**
 * thold_hilow_restoral_from_warning - Hi / Low evaluation when a notified warning has restored:
 * sends the restoral notification to the warning recipients and logs it.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_hilow_classify().
 * @param string $subject   The restoral subject from get_email_subject().
 *
 * @return void
 */
function thold_hilow_restoral_from_warning(array &$thold_data, array $context, array $h, array $overwrite, array $breach, $subject) {
	$syslog                  = $context['syslog'];
	$syslog_priority         = $context['syslog_priority'];
	$syslog_facility         = $context['syslog_facility'];
	$thold_snmp_traps        = $context['thold_snmp_traps'];
	$thold_snmp_normal_traps = $context['thold_snmp_normal_traps'];
	$file_array              = $context['file_array'];
	$url                     = $context['url'];
	$warning_emails          = $context['warning_emails'];
	$warning_bcc_emails      = $context['warning_bcc_emails'];
	$breach_up               = $breach['breach_up'];
	$breach_down             = $breach['breach_down'];
	$warning_breach_up       = $breach['warning_breach_up'];
	$warning_breach_down     = $breach['warning_breach_down'];

	if ($syslog) {
		logger($subject, $url, $syslog_priority, $syslog_facility);
	}

	$notify_list_id = $thold_data['notify_warning'];
	$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

	if (trim($warning_emails) != '' && $thold_data['restored_alert'] != 'on') {
		$message = get_thold_restoral_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

		thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file, $thold_data['graph_timespan']);
	}

	$save = [
		'class'               => 'warn2normal',
		'thold_data'          => $thold_data,
		'subject'             => $subject,
		'host_data'           => $h,
		'breach_up'           => $breach_up,
		'breach_down'         => $breach_down,
		'warning_breach_up'   => $warning_breach_up,
		'warning_breach_down' => $warning_breach_down
	];

	api_plugin_hook_function('thold_action', $save);

	if ($thold_snmp_traps && $thold_snmp_normal_traps) {
		$thold_snmp_data = get_thold_snmp_data($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread']);

		$thold_snmp_data['eventClass']            = 1;
		$thold_snmp_data['eventSeverity']         = 1;
		$thold_snmp_data['eventStatus']           = 1;
		$thold_snmp_data['eventNotificationType'] = ST_NOTIFYRS + 1;
		$thold_snmp_data['eventDeviceIp']         = gethostbyname($h['hostname']);

		thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
	}

	thold_log([
		'type'            => 0,
		'time'            => time(),
		'host_id'         => $thold_data['host_id'],
		'local_graph_id'  => $thold_data['local_graph_id'],
		'threshold_id'    => $thold_data['id'],
		'threshold_value' => '',
		'current'         => $thold_data['lastread'],
		'status'          => ST_NOTIFYRS,
		'description'     => $subject,
		'emails'          => $warning_emails,
		'bcc_emails'      => $warning_bcc_emails]
	);
}

/**
 * thold_hilow_restoral_from_alert - Hi / Low evaluation when a notified alert has restored: sends
 * the restoral notification to the alert (and, when different, the warning) recipients, runs the
 * restoral command and logs it.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_hilow_classify().
 * @param string $subject   The restoral subject from get_email_subject().
 *
 * @return void
 */
function thold_hilow_restoral_from_alert(array &$thold_data, array $context, array $h, array $overwrite, array $breach, $subject) {
	$syslog                  = $context['syslog'];
	$syslog_priority         = $context['syslog_priority'];
	$syslog_facility         = $context['syslog_facility'];
	$thold_snmp_traps        = $context['thold_snmp_traps'];
	$thold_snmp_normal_traps = $context['thold_snmp_normal_traps'];
	$notify_different        = $context['notify_different'];
	$file_array              = $context['file_array'];
	$url                     = $context['url'];
	$alert_emails            = $context['alert_emails'];
	$alert_bcc_emails        = $context['alert_bcc_emails'];
	$warning_emails          = $context['warning_emails'];
	$warning_bcc_emails      = $context['warning_bcc_emails'];
	$breach_up               = $breach['breach_up'];
	$breach_down             = $breach['breach_down'];
	$warning_breach_up       = $breach['warning_breach_up'];
	$warning_breach_down     = $breach['warning_breach_down'];

	if ($syslog) {
		logger($subject, $url, $syslog_priority, $syslog_facility);
	}

	$notify_list_id = $thold_data['notify_alert'];
	$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

	if (trim($alert_emails) != '' && $thold_data['restored_alert'] != 'on') {
		$message = get_thold_restoral_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

		thold_mail($alert_emails, $alert_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file, $thold_data['graph_timespan']);
	}

	if ($notify_different) {
		$notify_list_id = $thold_data['notify_warning'];
		$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

		if (trim($warning_emails) != '') {
			thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file);
		}
	}

	thold_command_execution($thold_data, $h, false, false, true);

	$save = [
		'class'               => 'alert2normal',
		'thold_data'          => $thold_data,
		'subject'             => $subject,
		'host_data'           => $h,
		'breach_up'           => $breach_up,
		'breach_down'         => $breach_down,
		'warning_breach_up'   => $warning_breach_up,
		'warning_breach_down' => $warning_breach_down
	];

	api_plugin_hook_function('thold_action', $save);

	if ($thold_snmp_traps && $thold_snmp_normal_traps) {
		$thold_snmp_data = get_thold_snmp_data($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread']);

		$thold_snmp_data['eventClass']            = 1;
		$thold_snmp_data['eventSeverity']         = 1;
		$thold_snmp_data['eventStatus']           = 1;
		$thold_snmp_data['eventNotificationType'] = ST_NOTIFYRS + 1;
		$thold_snmp_data['eventDeviceIp']         = gethostbyname($h['hostname']);

		thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
	}

	thold_log([
		'type'            => 0,
		'time'            => time(),
		'host_id'         => $thold_data['host_id'],
		'local_graph_id'  => $thold_data['local_graph_id'],
		'threshold_id'    => $thold_data['id'],
		'threshold_value' => '',
		'current'         => $thold_data['lastread'],
		'status'          => ST_NOTIFYRS,
		'description'     => $subject,
		'emails'          => $alert_emails,
		'bcc_emails'      => $alert_bcc_emails]
	);
}
