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
 * Evaluation of a Time Based threshold (thold_type 2), called by thold_check_threshold().
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_check_threshold_time - evaluates one Time Based threshold against its current reading:
 * classifies the reading, counts the breaches logged in the alert and warning windows, then hands
 * it to the alert, warning or normal handler. Every logged breach in the window counts.
 *
 * @param array $thold_data The threshold row, updated in place with the new state and counters.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row (or the polling stand-in) from thold_evaluation_device().
 * @param bool  $maint_dev  Whether the device is in a maintenance window: log only, do not count or notify.
 * @param array $overwrite  SNMP trap overrides (the device's SNMP Engine ID).
 *
 * @return void
 */
function thold_check_threshold_time(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite) {
	$breach = thold_time_classify($thold_data);
	$window = thold_time_window_counts($thold_data);

	if ($breach['breach_up'] || $breach['breach_down']) {
		thold_time_alert($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $window);
	} elseif ($breach['warning_breach_up'] || $breach['warning_breach_down']) {
		thold_time_warning($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $window);
	} else {
		thold_time_normal($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $window);
	}
}

/**
 * thold_time_classify - which Time Based limits the current reading breaches. Pure: reads only the
 * threshold row. A reading that is not numeric breaches nothing.
 *
 * @param array $thold_data The threshold row (lastread and the four time_* limits).
 *
 * @return array{breach_up: bool, breach_down: bool, warning_breach_up: bool, warning_breach_down: bool}
 */
function thold_time_classify(array $thold_data) {
	if (!is_numeric($thold_data['lastread'])) {
		return ['breach_up' => false, 'breach_down' => false, 'warning_breach_up' => false, 'warning_breach_down' => false];
	}

	return [
		'breach_up'           => ($thold_data['time_hi']          != '' && $thold_data['lastread'] > $thold_data['time_hi']),
		'breach_down'         => ($thold_data['time_low']         != '' && $thold_data['lastread'] < $thold_data['time_low']),
		'warning_breach_up'   => ($thold_data['time_warning_hi']  != '' && $thold_data['lastread'] > $thold_data['time_warning_hi']),
		'warning_breach_down' => ($thold_data['time_warning_low'] != '' && $thold_data['lastread'] < $thold_data['time_warning_low']),
	];
}

/**
 * thold_time_window_counts - the data source step and the number of alert and warning breaches
 * logged in each window. The warning count includes the alert breaches.
 *
 * @param array $thold_data The threshold row.
 *
 * @return array{step: mixed, trigger: mixed, time: int, failures: mixed, warning_trigger: mixed, warning_time: int, warning_failures: mixed}
 */
function thold_time_window_counts(array $thold_data) {
	$step = db_fetch_cell_prepared('SELECT rrd_step
	FROM data_template_data
	WHERE local_data_id = ?',
		[$thold_data['local_data_id']]);

	// alerts
	$trigger  = $thold_data['time_fail_trigger'];
	$time     = time() - ($thold_data['time_fail_length'] * $step);

	$failures = db_fetch_cell_prepared('SELECT COUNT(id)
	FROM plugin_thold_log
	WHERE threshold_id = ?
	AND status IN (?, ?, ?)
	AND time > ?',
		[
			$thold_data['id'],
			ST_TRIGGERA,
			ST_NOTIFYRA,
			ST_NOTIFYAL,
			$time
		]
	);

	// warnings
	$warning_trigger  = $thold_data['time_warning_fail_trigger'];
	$warning_time     = time() - ($thold_data['time_warning_fail_length'] * $step);

	$warning_failures = db_fetch_cell_prepared('SELECT COUNT(id)
	FROM plugin_thold_log
	WHERE threshold_id = ?
	AND status IN (?, ?, ?)
	AND time > ?',
		[
			$thold_data['id'],
			ST_NOTIFYWA,
			ST_TRIGGERW,
			ST_NOTIFYRAW,
			$warning_time
		]
	) + $failures;

	return [
		'step'             => $step,
		'trigger'          => $trigger,
		'time'             => $time,
		'failures'         => $failures,
		'warning_trigger'  => $warning_trigger,
		'warning_time'     => $warning_time,
		'warning_failures' => $warning_failures,
	];
}

/**
 * thold_time_realert_due - whether a Time Based threshold past its trigger is due a re-alert: it
 * repeats, it has notified before, and the repeat interval has passed since that notification.
 * Pure.
 *
 * @param mixed $failures      The breaches logged in the window.
 * @param mixed $trigger       The breach count that triggers the first notification.
 * @param mixed $repeat_alert  Re-alert every this many steps; 0 never.
 * @param mixed $lastemailtime When the last notification was logged (Unix time), or empty.
 * @param mixed $realerttime   The re-alert interval in seconds.
 * @param int   $now           The current Unix time.
 *
 * @return bool
 */
function thold_time_realert_due($failures, $trigger, $repeat_alert, $lastemailtime, $realerttime, $now) {
	return ($failures > $trigger && $repeat_alert && !empty($lastemailtime) && ($lastemailtime + $realerttime <= $now));
}

/**
 * thold_time_alert - Time Based evaluation when the reading breaches an alert limit: logs the
 * breach and, when the breaches in the alert window reach the trigger or a re-alert is due, marks
 * the alert and sends the alert notification.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 *
 * @return void
 */
function thold_time_alert(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach, array $window) {
	$syslog              = $context['syslog'];
	$syslog_priority     = $context['syslog_priority'];
	$syslog_facility     = $context['syslog_facility'];
	$thold_snmp_traps    = $context['thold_snmp_traps'];
	$notify_different    = $context['notify_different'];
	$file_array          = $context['file_array'];
	$url                 = $context['url'];
	$lastread            = $context['lastread'];
	$alert_emails        = $context['alert_emails'];
	$alert_bcc_emails    = $context['alert_bcc_emails'];
	$warning_emails      = $context['warning_emails'];
	$warning_bcc_emails  = $context['warning_bcc_emails'];
	$breach_up           = $breach['breach_up'];
	$breach_down         = $breach['breach_down'];
	$warning_breach_up   = $breach['warning_breach_up'];
	$warning_breach_down = $breach['warning_breach_down'];
	$step                = $window['step'];
	$trigger             = $window['trigger'];
	$time                = $window['time'];
	$failures            = $window['failures'];

	thold_debug('Threshold Time Based check breached HI:' . $thold_data['time_hi'] . ' LOW:' . $thold_data['time_low'] . ' VALUE:' . $thold_data['lastread']);

	$thold_data['thold_alert']      = ($breach_up ? STAT_HI : STAT_LO);
	$thold_data['thold_fail_count'] = $failures;

	/**
	 * we should only re-alert X minutes after last email, not every 5 pollings, etc...
	 * re-alert?
	 */
	$realerttime   = ($thold_data['repeat_alert'] - 1) * $step;
	$lastemailtime = db_fetch_cell_prepared('SELECT time
	FROM plugin_thold_log
	WHERE threshold_id = ?
	AND status IN (?, ?)
	ORDER BY time DESC
	LIMIT 1',
		[$thold_data['id'], ST_NOTIFYRA, ST_NOTIFYAL]);

	$ra = thold_time_realert_due($failures, $trigger, $thold_data['repeat_alert'], $lastemailtime, $realerttime, time());

	if (!$maint_dev) {
		$failures++;
	}

	thold_debug("Alert Time:'$time', Alert Trigger:'$trigger', Alert Failures:'$failures', RealertTime:'$realerttime', LastTime:'$lastemailtime', RA:'$ra', Diff:'" . ($realerttime + $lastemailtime) . "'<'" . time() . "'");

	$notify = ($failures == $trigger || $ra) && !$maint_dev;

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

	$subject = get_email_subject('ALERT', $etrigger, $lastread, $ra, $breach_up, $thold_data);

	if ($notify) {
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

				$thold_snmp_data['eventClass']            = 3;
				$thold_snmp_data['eventSeverity']         = $thold_data['snmp_event_severity'];
				$thold_snmp_data['eventStatus']           = $thold_data['thold_alert'] + 1;
				$thold_snmp_data['eventRealertStatus']    = ($ra ? ($breach_up ? 3 : 2) : 1);
				$thold_snmp_data['eventNotificationType'] = ($ra ? ST_NOTIFYRA : ST_NOTIFYAL) + 1;
				$thold_snmp_data['eventFailCount']        = $failures;
				$thold_snmp_data['eventFailCountTrigger'] = $trigger;
				$thold_snmp_data['eventDeviceIp']         = gethostbyname($h['hostname']);
				$thold_snmp_data['eventDescription']      = str_replace('<FAIL_COUNT>', $thold_snmp_data['eventFailCount'], $thold_snmp_data['eventDescription']);

				thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
			}
		}

		thold_log([
			'type'            => 2,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($breach_up ? $thold_data['time_hi'] : $thold_data['time_low']),
			'current'         => $thold_data['lastread'],
			'status'          => ($ra ? ST_NOTIFYRA : ST_NOTIFYAL),
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $alert_emails,
			'bcc_emails'      => $alert_bcc_emails]
		);
	} else {
		thold_log([
			'type'            => 2,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($breach_up ? $thold_data['time_hi'] : $thold_data['time_low']),
			'current'         => $thold_data['lastread'],
			'status'          => ST_TRIGGERA,
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $alert_emails,
			'bcc_emails'      => $alert_bcc_emails]
		);
	}

	db_execute_prepared('UPDATE thold_data
	SET thold_alert = ?,
	thold_fail_count = ?
	WHERE id = ?',
		[$thold_data['thold_alert'], $failures, $thold_data['id']]);
}

/**
 * thold_time_warning - Time Based evaluation when the reading breaches only a warning limit: logs
 * the breach and sends the warning notification, or logs the alert-to-warning change when an
 * alert has eased.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 *
 * @return void
 */
function thold_time_warning(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach, array $window) {
	$syslog                   = $context['syslog'];
	$syslog_priority          = $context['syslog_priority'];
	$syslog_facility          = $context['syslog_facility'];
	$thold_snmp_traps         = $context['thold_snmp_traps'];
	$thold_snmp_warning_traps = $context['thold_snmp_warning_traps'];
	$alertstat                = $context['alertstat'];
	$file_array               = $context['file_array'];
	$url                      = $context['url'];
	$lastread                 = $context['lastread'];
	$alert_emails             = $context['alert_emails'];
	$alert_bcc_emails         = $context['alert_bcc_emails'];
	$warning_emails           = $context['warning_emails'];
	$warning_bcc_emails       = $context['warning_bcc_emails'];
	$breach_up                = $breach['breach_up'];
	$breach_down              = $breach['breach_down'];
	$warning_breach_up        = $breach['warning_breach_up'];
	$warning_breach_down      = $breach['warning_breach_down'];
	$step                     = $window['step'];
	$trigger                  = $window['trigger'];
	$failures                 = $window['failures'];
	$warning_trigger          = $window['warning_trigger'];
	$warning_time             = $window['warning_time'];
	$warning_failures         = $window['warning_failures'];

	$thold_data['thold_alert']              = ($warning_breach_up ? STAT_HI : STAT_LO);
	$thold_data['thold_warning_fail_count'] = $warning_failures;

	/**
	 * we should only re-alert X minutes after last email, not every 5 pollings, etc...
	 * re-alert?
	 */
	$realerttime   = ($thold_data['repeat_alert'] - 1) * $step;
	$lastemailtime = db_fetch_cell_prepared('SELECT time
	FROM plugin_thold_log
	WHERE threshold_id = ?
	AND status IN (?, ?)
	ORDER BY time DESC
	LIMIT 1',
		[$thold_data['id'], ST_NOTIFYRAW, ST_NOTIFYWA]);

	$ra = thold_time_realert_due($warning_failures, $warning_trigger, $thold_data['repeat_alert'], $lastemailtime, $realerttime, time());

	if (!$maint_dev) {
		$warning_failures++;
	}

	thold_debug("Warn Time:'$warning_time', Warn Trigger:'$warning_trigger', Warn Failures:'$warning_failures', RealertTime:'$realerttime', LastTime:'$lastemailtime', RA:'$ra', Diff:'" . ($realerttime + $lastemailtime) . "'<'" . time() . "'");

	$notify = ($warning_failures == $warning_trigger || $ra) && !$maint_dev;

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
			if ($syslog) {
				logger($subject, $url, $syslog_priority, $syslog_facility);
			}

			if (trim($warning_emails) != '') {
				$message = get_thold_warning_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

				$notify_list_id = $thold_data['notify_warning'];
				$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

				thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, '', $notify_list_id, $h, $format_file, $thold_data['graph_timespan']);
			}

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

				$thold_snmp_data['eventClass']            = 2;
				$thold_snmp_data['eventSeverity']         = $thold_data['snmp_event_warning_severity'];
				$thold_snmp_data['eventStatus']           = $thold_data['thold_alert'] + 1;
				$thold_snmp_data['eventRealertStatus']    = ($ra ? ($warning_breach_up ? 3 : 2) : 1);
				$thold_snmp_data['eventNotificationType'] = ($ra ? ST_NOTIFYRAW : ST_NOTIFYWA) + 1;
				$thold_snmp_data['eventFailCount']        = $warning_failures;
				$thold_snmp_data['eventFailCountTrigger'] = $warning_trigger;
				$thold_snmp_data['eventDeviceIp']         = gethostbyname($h['hostname']);
				$thold_snmp_data['eventDescription']      = str_replace('<FAIL_COUNT>', $thold_snmp_data['eventFailCount'], $thold_snmp_data['eventDescription']);

				thold_snmptrap($thold_snmp_data, SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
			}
		}

		thold_log([
			'type'            => 2,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($warning_breach_up ? $thold_data['time_warning_hi'] : $thold_data['time_warning_low']),
			'current'         => $thold_data['lastread'],
			'status'          => ($ra ? ST_NOTIFYRAW : ST_NOTIFYWA),
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $alert_emails,
			'bcc_emails'      => $alert_bcc_emails]
		);
	} elseif ($alertstat != 0 && $warning_failures < $warning_trigger && $failures < $trigger) {
		$subject = get_email_subject('ALERT > WARNING', false, $lastread, false, $warning_breach_up, $thold_data);

		thold_log([
			'type'            => 2,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($warning_breach_up ? $thold_data['time_warning_hi'] : $thold_data['time_warning_low']),
			'current'         => $thold_data['lastread'],
			'status'          => ST_NOTIFYRAW,
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $alert_emails,
			'bcc_emails'      => $alert_bcc_emails]
		);
	} else {
		thold_log([
			'type'            => 2,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => ($warning_breach_up ? $thold_data['time_warning_hi'] : $thold_data['time_warning_low']),
			'current'         => $thold_data['lastread'],
			'status'          => ST_TRIGGERW,
			'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
			'emails'          => $warning_emails,
			'bcc_emails'      => $warning_bcc_emails]
		);
	}

	db_execute_prepared('UPDATE thold_data
	SET thold_alert = ?,
	thold_warning_fail_count = ?,
	thold_fail_count = ?
	WHERE id = ?',
		[$thold_data['thold_alert'], $warning_failures, $failures, $thold_data['id']]);
}

/**
 * thold_time_normal - Time Based evaluation when the reading is back within all limits: picks the
 * warning or alert restoral, or logs a restoral that never reached its trigger, and stores the
 * window counts.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 *
 * @return void
 */
function thold_time_normal(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach, array $window) {
	$alertstat        = $context['alertstat'];
	$lastread         = $context['lastread'];
	$trigger          = $window['trigger'];
	$failures         = $window['failures'];
	$warning_trigger  = $window['warning_trigger'];
	$warning_failures = $window['warning_failures'];

	thold_debug('Threshold Time Based check is Normal HI:' . $thold_data['time_hi'] . ' LOW:' . $thold_data['time_low'] . ' VALUE:' . $thold_data['lastread']);

	$subject = get_email_subject('NORMAL', false, $lastread, false, false, $thold_data);

	if ($alertstat != 0 && $warning_failures >= $warning_trigger && $thold_data['restored_alert'] != 'on') {
		thold_time_restoral_from_warning($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $window, $subject);
	} elseif ($alertstat != 0 && $failures >= $trigger && $thold_data['restored_alert'] != 'on') {
		thold_time_restoral_from_alert($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $window, $subject);
	} elseif ($alertstat != 0 && $thold_data['restored_alert'] != 'on') {
		/*
		 * Neither the warning nor the alert failure counts reached
		 * their trigger, but the threshold was alerting last poll
		 * and is normal now: log the restoral so it is visible in
		 * the log, without re-sending a notification for a state
		 * transition that never crossed its own trigger.
		 */
		thold_log([
			'type'            => 2,
			'time'            => time(),
			'host_id'         => $thold_data['host_id'],
			'local_graph_id'  => $thold_data['local_graph_id'],
			'threshold_id'    => $thold_data['id'],
			'threshold_value' => '',
			'current'         => $thold_data['lastread'],
			'status'          => ST_NOTIFYRS,
			'description'     => $subject,
			'emails'          => '',
			'bcc_emails'      => '']
		);

		db_execute_prepared('UPDATE thold_data
		SET thold_alert = 0,
		lastchanged = NOW(),
		thold_warning_fail_count = ?,
		thold_fail_count = ?
		WHERE id = ?',
			[$warning_failures, $failures, $thold_data['id']]);

		if ($thold_data['reset_ack'] == 'on') {
			db_execute_prepared('UPDATE thold_data
			SET acknowledgment = ""
			WHERE id = ?',
				[$thold_data['id']]);
		}
	} else {
		db_execute_prepared('UPDATE thold_data
		SET thold_fail_count = ?,
		thold_warning_fail_count = ?
		WHERE id = ?',
			[$failures, $warning_failures, $thold_data['id']]);
	}
}

/**
 * thold_time_restoral_from_warning - Time Based evaluation when a warning that reached its
 * trigger has restored: sends the restoral notification to the warning recipients, logs it and
 * resets the alert.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 * @param string $subject   The restoral subject from get_email_subject().
 *
 * @return void
 */
function thold_time_restoral_from_warning(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach, array $window, $subject) {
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
	$failures                = $window['failures'];
	$warning_failures        = $window['warning_failures'];

	if (!$maint_dev) {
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
	}

	thold_log([
		'type'            => 2,
		'time'            => time(),
		'host_id'         => $thold_data['host_id'],
		'local_graph_id'  => $thold_data['local_graph_id'],
		'threshold_id'    => $thold_data['id'],
		'threshold_value' => '',
		'current'         => $thold_data['lastread'],
		'status'          => ST_NOTIFYRS,
		'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
		'emails'          => $warning_emails,
		'bcc_emails'      => $warning_bcc_emails]
	);

	db_execute_prepared('UPDATE thold_data
	SET thold_alert = 0,
	lastchanged = NOW(),
	thold_warning_fail_count = ?,
	thold_fail_count = ?
	WHERE id = ?',
		[$warning_failures, $failures, $thold_data['id']]);

	if ($thold_data['reset_ack'] == 'on') {
		db_execute_prepared('UPDATE thold_data
		SET acknowledgment = ""
		WHERE id = ?',
			[$thold_data['id']]);
	}
}

/**
 * thold_time_restoral_from_alert - Time Based evaluation when an alert that reached its trigger
 * has restored: sends the restoral notification to the alert (and, when different, the warning)
 * recipients, runs the restoral command, logs it and resets the alert.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP trap overrides.
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 * @param string $subject   The restoral subject from get_email_subject().
 *
 * @return void
 */
function thold_time_restoral_from_alert(array &$thold_data, array $context, array $h, $maint_dev, array $overwrite, array $breach, array $window, $subject) {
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
	$breach_up               = $breach['breach_up'];
	$breach_down             = $breach['breach_down'];
	$warning_breach_up       = $breach['warning_breach_up'];
	$warning_breach_down     = $breach['warning_breach_down'];
	$failures                = $window['failures'];
	$warning_failures        = $window['warning_failures'];

	$subject = get_email_subject('NORMAL', false, $lastread, false, false, $thold_data);

	if (!$maint_dev) {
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
	}

	thold_log([
		'type'            => 2,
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

	db_execute_prepared('UPDATE thold_data
	SET thold_alert = 0,
	lastchanged = NOW(),
	thold_warning_fail_count = ?,
	thold_fail_count = ?
	WHERE id = ?',
		[$warning_failures, $failures, $thold_data['id']]);

	if ($thold_data['reset_ack'] == 'on') {
		db_execute_prepared('UPDATE thold_data
		SET acknowledgment=""
		WHERE id = ?',
			[$thold_data['id']]);
	}
}
