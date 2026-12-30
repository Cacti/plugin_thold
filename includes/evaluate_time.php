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
function thold_check_threshold_time(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite): void {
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
function thold_time_classify(array $thold_data): array {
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
 * @return array{step: int, trigger: mixed, time: int, failures: int, warning_trigger: mixed, warning_time: int, warning_failures: int}
 */
function thold_time_window_counts(array $thold_data): array {
	$step = (int) db_fetch_cell_prepared('SELECT rrd_step
		FROM data_template_data
		WHERE local_data_id = ?',
		[$thold_data['local_data_id']]);

	// alerts
	$trigger  = $thold_data['time_fail_trigger'];
	$time     = time() - ((int) $thold_data['time_fail_length'] * $step);

	$failures = (int) db_fetch_cell_prepared('SELECT COUNT(id)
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
	$warning_time     = time() - ((int) $thold_data['time_warning_fail_length'] * $step);

	$warning_failures = (int) db_fetch_cell_prepared('SELECT COUNT(id)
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
 * thold_time_realert_due - whether a Time Based threshold is due a re-alert: it repeats, it has
 * notified this breach, its window still holds the trigger count, and the repeat interval has
 * passed since the last notification. Pure.
 *
 * The window can hold exactly the trigger count for as long as a breach lasts, when the window is
 * no longer than the trigger, so the count alone cannot tell a re-alert from a first alert.
 *
 * @param bool  $notified      Whether a notification was sent for the current breach.
 * @param mixed $failures      The breaches in the window, this one included.
 * @param mixed $trigger       The breach count that triggers the first notification.
 * @param mixed $repeat_alert  Re-alert every this many steps; 0 never.
 * @param mixed $lastemailtime When the last notification was logged (Unix time), or empty.
 * @param int|float $realerttime The re-alert interval in seconds.
 * @param int   $now           The current Unix time.
 *
 * @return bool
 */
function thold_time_realert_due(bool $notified, mixed $failures, mixed $trigger, mixed $repeat_alert, mixed $lastemailtime, int|float $realerttime, int $now): bool {
	return ($notified && $failures >= $trigger && $repeat_alert && !empty($lastemailtime) && ($lastemailtime + $realerttime <= $now));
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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 *
 * @return void
 */
function thold_time_alert(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach, array $window): void {
	$syslog             = $context['syslog'];
	$syslog_priority    = $context['syslog_priority'];
	$syslog_facility    = $context['syslog_facility'];
	$thold_snmp_traps   = $context['thold_snmp_traps'];
	$notify_different   = $context['notify_different'];
	$file_array         = $context['file_array'];
	$url                = $context['url'];
	$lastread           = $context['lastread'];
	$alert_emails       = $context['alert_emails'];
	$alert_bcc_emails   = $context['alert_bcc_emails'];
	$warning_emails     = $context['warning_emails'];
	$warning_bcc_emails = $context['warning_bcc_emails'];
	$breach_up          = $breach['breach_up'];
	$breach_down        = $breach['breach_down'];
	$step               = $window['step'];
	$trigger            = $window['trigger'];
	$time               = $window['time'];
	$failures           = $window['failures'];

	thold_debug('Threshold Time Based check breached HI:' . $thold_data['time_hi'] . ' LOW:' . $thold_data['time_low'] . ' VALUE:' . $thold_data['lastread']);

	$thold_data['thold_alert']      = ($breach_up ? STAT_HI : STAT_LO);
	$thold_data['thold_fail_count'] = $failures;

	/**
	 * we should only re-alert X minutes after last email, not every 5 pollings, etc...
	 * re-alert?
	 */
	$realerttime   = ((int) $thold_data['repeat_alert'] - 1) * $step;
	$lastemailtime = db_fetch_cell_prepared('SELECT time
		FROM plugin_thold_log
		WHERE threshold_id = ?
		AND status IN (?, ?)
		ORDER BY time DESC
		LIMIT 1',
		[$thold_data['id'], ST_NOTIFYRA, ST_NOTIFYAL]);

	if (!$maint_dev) {
		$failures++;
	}

	// An alert that eased to a warning is over: the next breach that reaches the trigger is a new one
	$alerted = in_array(thold_time_last_notice($thold_data, [ST_NOTIFYAL, ST_NOTIFYRA, ST_NOTIFYAW]), [ST_NOTIFYAL, ST_NOTIFYRA], true);
	$ra      = thold_time_realert_due($alerted, $failures, $trigger, $thold_data['repeat_alert'], $lastemailtime, $realerttime, time());

	thold_debug("Alert Time:'$time', Alert Trigger:'$trigger', Alert Failures:'$failures', RealertTime:'$realerttime', LastTime:'$lastemailtime', RA:'$ra', Diff:'" . ($realerttime + (int) $lastemailtime) . "'<'" . time() . "'");

	$notify = ($ra || ($failures >= $trigger && !$alerted)) && !$maint_dev;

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
		if (!$suspend_notify) {
			thold_debug('Alerting is necessary');

			if ($syslog) {
				logger($subject, $url, $syslog_priority, $syslog_facility);
			}

			$message = thold_mail_notification($alert_emails, $alert_bcc_emails, $subject, 'alert', $thold_data['notify_alert'], $file_array, $thold_data, $h, $thold_data['graph_timespan']);

			if ($notify_different) {
				$notify_list_id = $thold_data['notify_warning'];
				$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

				if (trim($warning_emails) != '') {
					thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file);
				}
			}

			thold_command_execution($thold_data, $h, $breach_up, $breach_down, false);

			thold_fire_action('alert', $thold_data, $subject, $h, $breach, $ra);

			if ($thold_snmp_traps) {
				thold_send_threshold_trap($thold_data, $h, $overwrite, [
					'eventClass'            => 3,
					'eventSeverity'         => $thold_data['snmp_event_severity'],
					'eventStatus'           => $thold_data['thold_alert'] + 1,
					'eventRealertStatus'    => ($ra ? ($breach_up ? 3 : 2) : 1),
					'eventNotificationType' => ($ra ? ST_NOTIFYRA : ST_NOTIFYAL) + 1,
					'eventFailCount'        => $failures,
					'eventFailCountTrigger' => $trigger
				]);
			}
		}

		thold_record_transition($thold_data, 2, ($breach_up ? $thold_data['time_hi'] : $thold_data['time_low']),
			($ra ? ST_NOTIFYRA : ST_NOTIFYAL), $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
	} else {
		thold_record_transition($thold_data, 2, ($breach_up ? $thold_data['time_hi'] : $thold_data['time_low']),
			ST_TRIGGERA, $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
	}

	db_execute_prepared('UPDATE thold_data
		SET thold_alert = ?,
		thold_fail_count = ?
		WHERE id = ?',
		[$thold_data['thold_alert'], $failures, $thold_data['id']]);
}

/**
 * thold_time_last_notice - the latest of the given log statuses for the current breach of a Time
 * Based threshold, that is since the threshold last changed state. The number of breaches in the
 * window does not tell whether a notification was sent: breaches logged during maintenance count
 * but send nothing, and older breaches leave the window while the breach lasts.
 *
 * @param array<string, mixed> $thold_data The threshold row.
 * @param array<int, int>      $statuses   The ST_* statuses to look for.
 *
 * @return int|null The latest status, or null when none was logged for this breach.
 */
function thold_time_last_notice(array $thold_data, array $statuses): ?int {
	$status = db_fetch_cell_prepared('SELECT tl.status
		FROM plugin_thold_log AS tl
		INNER JOIN thold_data AS td
		ON td.id = tl.threshold_id
		WHERE tl.threshold_id = ?
		AND tl.status IN (' . implode(', ', array_map('intval', $statuses)) . ')
		AND tl.time >= UNIX_TIMESTAMP(td.lastchanged)
		ORDER BY tl.time DESC, tl.id DESC
		LIMIT 1',
		[$thold_data['id']]);

	return is_numeric($status) ? (int) $status : null;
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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 *
 * @return void
 */
function thold_time_warning(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach, array $window): void {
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
	$warning_breach_up        = $breach['warning_breach_up'];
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
	$realerttime   = ((int) $thold_data['repeat_alert'] - 1) * $step;
	$lastemailtime = db_fetch_cell_prepared('SELECT time
		FROM plugin_thold_log
		WHERE threshold_id = ?
		AND status IN (?, ?)
		ORDER BY time DESC
		LIMIT 1',
		[$thold_data['id'], ST_NOTIFYRAW, ST_NOTIFYWA]);

	if (!$maint_dev) {
		$warning_failures++;
	}

	$warned = thold_time_last_notice($thold_data, [ST_NOTIFYWA, ST_NOTIFYRAW]) !== null;
	$ra     = thold_time_realert_due($warned, $warning_failures, $warning_trigger, $thold_data['repeat_alert'], $lastemailtime, $realerttime, time());

	thold_debug("Warn Time:'$warning_time', Warn Trigger:'$warning_trigger', Warn Failures:'$warning_failures', RealertTime:'$realerttime', LastTime:'$lastemailtime', RA:'$ra', Diff:'" . ($realerttime + (int) $lastemailtime) . "'<'" . time() . "'");

	// After an alert for this breach, a warning is due only when the count reaches its trigger again
	$notify = !$maint_dev && ($ra || (!$warned && ($warning_failures == $warning_trigger ||
		($warning_failures > $warning_trigger && thold_time_last_notice($thold_data, [ST_NOTIFYAL, ST_NOTIFYRA]) === null))));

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
		if (!$suspend_notify) {
			if ($syslog) {
				logger($subject, $url, $syslog_priority, $syslog_facility);
			}

			if (trim($warning_emails) != '') {
				$message = get_thold_warning_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

				$notify_list_id = $thold_data['notify_warning'];
				$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

				thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file, $thold_data['graph_timespan']);
			}

			thold_fire_action('warn', $thold_data, $subject, $h, $breach, $ra);

			if ($thold_snmp_traps && $thold_snmp_warning_traps) {
				thold_send_threshold_trap($thold_data, $h, $overwrite, [
					'eventClass'            => 2,
					'eventSeverity'         => $thold_data['snmp_event_warning_severity'],
					'eventStatus'           => $thold_data['thold_alert'] + 1,
					'eventRealertStatus'    => ($ra ? ($warning_breach_up ? 3 : 2) : 1),
					'eventNotificationType' => ($ra ? ST_NOTIFYRAW : ST_NOTIFYWA) + 1,
					'eventFailCount'        => $warning_failures,
					'eventFailCountTrigger' => $warning_trigger
				]);
			}
		}

		thold_record_transition($thold_data, 2, ($warning_breach_up ? $thold_data['time_warning_hi'] : $thold_data['time_warning_low']),
			($ra ? ST_NOTIFYRAW : ST_NOTIFYWA), $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
	} elseif ($alertstat != 0 && $warning_failures < $warning_trigger && $failures < $trigger) {
		$subject = get_email_subject('ALERT > WARNING', false, $lastread, false, $warning_breach_up, $thold_data);

		thold_record_transition($thold_data, 2, ($warning_breach_up ? $thold_data['time_warning_hi'] : $thold_data['time_warning_low']),
			ST_NOTIFYAW, $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
	} else {
		thold_record_transition($thold_data, 2, ($warning_breach_up ? $thold_data['time_warning_hi'] : $thold_data['time_warning_low']),
			ST_TRIGGERW, $subject, $maint_dev, $warning_emails, $warning_bcc_emails);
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
 * window counts. With "Disable Restoration Email" on, an alerting threshold resets without
 * notifying.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 *
 * @return void
 */
function thold_time_normal(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach, array $window): void {
	$alertstat        = $context['alertstat'];
	$lastread         = $context['lastread'];
	$trigger          = $window['trigger'];
	$failures         = $window['failures'];
	$warning_trigger  = $window['warning_trigger'];
	$warning_failures = $window['warning_failures'];

	thold_debug('Threshold Time Based check is Normal HI:' . $thold_data['time_hi'] . ' LOW:' . $thold_data['time_low'] . ' VALUE:' . $thold_data['lastread']);

	$subject  = get_email_subject('NORMAL', false, $lastread, false, false, $thold_data);
	$restores = $alertstat != 0 && $thold_data['restored_alert'] != 'on';

	// The oldest breaches may have left the window by now, so a notification that was sent also counts.
	// The alert restoral is tested first: the warning count includes alert breaches, so an alert that met its trigger also meets the warning one.
	if ($restores && ($failures >= $trigger || thold_time_last_notice($thold_data, [ST_NOTIFYAL, ST_NOTIFYRA]) !== null)) {
		thold_time_restoral_from_alert($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $window, $subject);
	} elseif ($restores && ($warning_failures >= $warning_trigger || thold_time_last_notice($thold_data, [ST_NOTIFYWA, ST_NOTIFYRAW]) !== null)) {
		thold_time_restoral_from_warning($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $window, $subject);
	} elseif ($alertstat != 0) {
		/*
		 * No notification was sent and neither the warning nor the
		 * alert failure counts reached their trigger, but the
		 * threshold was alerting last poll and is normal now: log the restoral so it is visible in
		 * the log, without re-sending a notification for a state
		 * transition that never crossed its own trigger. With
		 * "Disable Restoration Email" on, the state still resets,
		 * silently, as on the Hi / Low path.
		 */
		if ($thold_data['restored_alert'] != 'on') {
			thold_record_transition($thold_data, 2, '', ST_NOTIFYRS, $subject, false, '', '');
		}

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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 * @param string $subject   The restoral subject from get_email_subject().
 *
 * @return void
 */
function thold_time_restoral_from_warning(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach, array $window, string $subject): void {
	$syslog                  = $context['syslog'];
	$syslog_priority         = $context['syslog_priority'];
	$syslog_facility         = $context['syslog_facility'];
	$thold_snmp_traps        = $context['thold_snmp_traps'];
	$thold_snmp_normal_traps = $context['thold_snmp_normal_traps'];
	$file_array              = $context['file_array'];
	$url                     = $context['url'];
	$warning_emails          = $context['warning_emails'];
	$warning_bcc_emails      = $context['warning_bcc_emails'];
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

			thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file, $thold_data['graph_timespan']);
		}

		thold_fire_action('warn2normal', $thold_data, $subject, $h, $breach);

		if ($thold_snmp_traps && $thold_snmp_normal_traps) {
			thold_send_threshold_trap($thold_data, $h, $overwrite, [
				'eventClass'            => 1,
				'eventSeverity'         => 1,
				'eventStatus'           => 1,
				'eventNotificationType' => ST_NOTIFYRS + 1
			]);
		}
	}

	thold_record_transition($thold_data, 2, '', ST_NOTIFYRS, $subject, $maint_dev, $warning_emails, $warning_bcc_emails);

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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_time_classify().
 * @param array $window     The step, triggers and window failure counts from thold_time_window_counts().
 * @param string $subject   The restoral subject from get_email_subject().
 *
 * @return void
 */
function thold_time_restoral_from_alert(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach, array $window, string $subject): void {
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
	$failures                = $window['failures'];
	$warning_failures        = $window['warning_failures'];

	$subject = get_email_subject('NORMAL', false, $lastread, false, false, $thold_data);

	if (!$maint_dev) {
		if ($syslog) {
			logger($subject, $url, $syslog_priority, $syslog_facility);
		}

		$notify_list_id = $thold_data['notify_alert'];
		$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

		// Built outside the recipient guard: the warning list below sends the same body.
		$message = get_thold_restoral_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

		if (trim($alert_emails) != '' && $thold_data['restored_alert'] != 'on') {
			thold_mail($alert_emails, $alert_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file, $thold_data['graph_timespan']);
		}

		if ($notify_different) {
			$notify_list_id = $thold_data['notify_warning'];
			$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

			if (trim($warning_emails) != '') {
				thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file);
			}
		}

		thold_command_execution($thold_data, $h, false, false, true);

		thold_fire_action('alert2normal', $thold_data, $subject, $h, $breach);

		if ($thold_snmp_traps && $thold_snmp_normal_traps) {
			thold_send_threshold_trap($thold_data, $h, $overwrite, [
				'eventClass'            => 1,
				'eventSeverity'         => 1,
				'eventStatus'           => 1,
				'eventNotificationType' => ST_NOTIFYRS + 1
			]);
		}
	}

	thold_record_transition($thold_data, 2, '', ST_NOTIFYRS, $subject, $maint_dev, $alert_emails, $alert_bcc_emails);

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
