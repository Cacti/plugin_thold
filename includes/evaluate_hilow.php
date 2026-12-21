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
function thold_check_threshold_hilow(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite): void {
	$step                = thold_hilow_decision($thold_data, $context['trigger'], $context['warning_trigger'], $maint_dev);
	$context['decision'] = $step;

	if ($step['level'] == 'alert') {
		thold_hilow_alert($thold_data, $context, $h, $maint_dev, $overwrite, $step['breach']);
	} elseif ($step['level'] == 'warning') {
		thold_hilow_warning($thold_data, $context, $h, $maint_dev, $overwrite, $step['breach']);
	} else {
		thold_hilow_normal($thold_data, $context, $h, $maint_dev, $overwrite, $step['breach']);
	}
}

/**
 * thold_hilow_decision - what one reading does to a Hi / Low threshold: its level, the counters to
 * store and the notification that is due. Pure, so that a live poll and TholdThreshold::replay()
 * share it. It leaves the row alone, because a restoral message still needs the previous counts.
 *
 * The returned level is alert, warning or normal. notify says whether that level's own notification
 * or re-alert (ra) is due, eased whether the ALERT > WARNING one is, and restoral which notified
 * level (alert or warning) has returned to normal, or ''.
 *
 * @param array $thold_data      The threshold row (lastread, the four limits, thold_alert, the two
 *                               fail counts and repeat_alert).
 * @param mixed $trigger         The fail count that triggers the alert (threshold row or setting).
 * @param mixed $warning_trigger The fail count that triggers the warning (threshold row or setting).
 * @param bool  $maint_dev       Whether the device is in a maintenance window.
 *
 * @return array{level: string, breach: array, state: array{thold_alert: int, thold_fail_count: int, thold_warning_fail_count: int}, notify: bool, ra: bool, eased: bool, restoral: string}
 */
function thold_hilow_decision(array $thold_data, mixed $trigger, mixed $warning_trigger, bool $maint_dev): array {
	$breach        = thold_hilow_classify($thold_data);
	$alertstat     = (int) $thold_data['thold_alert'];
	$alert_count   = (int) $thold_data['thold_fail_count'];
	$warning_count = (int) $thold_data['thold_warning_fail_count'];
	$step          = ['ra' => false, 'notify' => false];
	$eased         = false;
	$restoral      = '';

	if ($breach['breach_up'] || $breach['breach_down']) {
		$level = 'alert';
		$step  = thold_breach_count_step($alert_count, $trigger, $thold_data['repeat_alert'], $maint_dev);
		$state = [
			'thold_alert'              => $breach['breach_up'] ? STAT_HI : STAT_LO,
			'thold_fail_count'         => $step['count'],
			'thold_warning_fail_count' => 0
		];
	} elseif ($breach['warning_breach_up'] || $breach['warning_breach_down']) {
		$level = 'warning';
		$step  = thold_breach_count_step($warning_count, $warning_trigger, $thold_data['repeat_alert'], $maint_dev);
		$eased = !$step['notify'] && $step['count'] >= $warning_trigger && $alert_count >= $trigger;

		/*
		 * A notified alert keeps its count while the reading waits in the warning
		 * band, so a return to normal before the warning notifies still restores
		 * it. A warning notification, or the ALERT > WARNING change, takes over
		 * from the alert.
		 */
		$state = [
			'thold_alert'              => $breach['warning_breach_up'] ? STAT_HI : STAT_LO,
			'thold_fail_count'         => !$step['notify'] && !$eased && $alertstat != STAT_NORMAL && $alert_count >= $trigger ? $alert_count : 0,
			'thold_warning_fail_count' => $step['count']
		];
	} else {
		$level = 'normal';
		$state = [
			'thold_alert'              => STAT_NORMAL,
			'thold_fail_count'         => $alertstat == STAT_NORMAL ? $alert_count : 0,
			'thold_warning_fail_count' => $alertstat == STAT_NORMAL ? $warning_count : 0
		];

		if ($alertstat != STAT_NORMAL && !$maint_dev) {
			if ($warning_count >= $warning_trigger) {
				$restoral = 'warning';
			} elseif ($alert_count >= $trigger) {
				$restoral = 'alert';
			}
		}
	}

	return [
		'level'    => $level,
		'breach'   => $breach,
		'state'    => $state,
		'notify'   => $step['notify'],
		'ra'       => $step['ra'],
		'eased'    => $eased,
		'restoral' => $restoral
	];
}

/**
 * thold_hilow_step - the decision for the current reading: the one thold_check_threshold_hilow()
 * stored in the context, or, for a caller that runs a handler on its own, a fresh one computed
 * from the threshold row before the handler changes it.
 *
 * @param array $thold_data The threshold row.
 * @param array $context    The shared settings from thold_evaluation_context(), with the decision when set.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 *
 * @return array The result of thold_hilow_decision().
 */
function thold_hilow_step(array $thold_data, array $context, bool $maint_dev): array {
	return $context['decision'] ?? thold_hilow_decision($thold_data, $context['trigger'], $context['warning_trigger'], $maint_dev);
}

/**
 * thold_hilow_classify - which Hi / Low limits the current reading breaches. Pure: reads only the
 * threshold row. A reading that is not numeric breaches nothing.
 *
 * @param array $thold_data The threshold row (lastread and the four limits).
 *
 * @return array{breach_up: bool, breach_down: bool, warning_breach_up: bool, warning_breach_down: bool}
 */
function thold_hilow_classify(array $thold_data): array {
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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_hilow_classify().
 *
 * @return void
 */
function thold_hilow_alert(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach): void {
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

	thold_debug('Threshold HI / Low check breached HI:' . $thold_data['thold_hi'] . '  LOW:' . $thold_data['thold_low'] . ' VALUE:' . $thold_data['lastread']);

	$step   = thold_hilow_step($thold_data, $context, $maint_dev);
	$ra     = $step['ra'];
	$notify = $step['notify'];

	$thold_data['thold_fail_count'] = $step['state']['thold_fail_count'];
	$thold_data['thold_alert']      = $step['state']['thold_alert'];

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

			// Built outside the recipient guard: the warning list below sends the same body.
			$message = get_thold_alert_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

			if (trim($alert_emails) != '') {
				thold_mail($alert_emails, $alert_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file);
			}

			if ($notify_different) {
				$notify_list_id = $thold_data['notify_warning'];
				$format_file    = thold_get_thold_notification_format_file($thold_data['id'], $notify_list_id);

				if (trim($warning_emails) != '') {
					thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file);
				}
			}

			thold_command_execution($thold_data, $h, $breach_up, $breach_down);

			thold_fire_action('alert', $thold_data, $subject, $h, $breach, $ra);

			if ($thold_snmp_traps) {
				thold_send_threshold_trap($thold_data, $h, $overwrite, [
					'eventClass'               => 3,
					'eventSeverity'            => $thold_data['snmp_event_severity'],
					'eventStatus'              => $thold_data['thold_alert'] + 1,
					'eventRealertStatus'       => ($ra ? ($breach_up ? 3 : 2) : 1),
					'eventNotificationType'    => ($ra ? ST_NOTIFYRA : ST_NOTIFYAL) + 1,
					'eventFailCount'           => $thold_data['thold_fail_count'],
					'eventFailDuration'        => $thold_data['thold_fail_count'] * $cacti_polling_interval,
					'eventFailDurationTrigger' => $trigger * $cacti_polling_interval
				]);
			}
		}

		thold_record_transition($thold_data, 0, ($breach_up ? $thold_data['thold_hi'] : $thold_data['thold_low']),
			($ra ? ST_NOTIFYRA : ST_NOTIFYAL), $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_hilow_classify().
 *
 * @return void
 */
function thold_hilow_warning(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach): void {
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
	$warning_breach_up        = $breach['warning_breach_up'];

	thold_debug('Threshold HI / Low Warning check breached HI:' . $thold_data['thold_warning_hi'] .
		' LOW:' . $thold_data['thold_warning_low'] .
		' VALUE:' . $thold_data['lastread'] .
		' TRIGGER:' . $trigger .
		' WRNCNT:' . $thold_data['thold_warning_fail_count']);

	$step   = thold_hilow_step($thold_data, $context, $maint_dev);
	$ra     = $step['ra'];
	$notify = $step['notify'];

	$thold_data['thold_warning_fail_count'] = $step['state']['thold_warning_fail_count'];
	$thold_data['thold_alert']              = $step['state']['thold_alert'];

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

			thold_fire_action('warn', $thold_data, $subject, $h, $breach, $ra);

			if ($thold_snmp_traps && $thold_snmp_warning_traps) {
				thold_send_threshold_trap($thold_data, $h, $overwrite, [
					'eventClass'               => 2,
					'eventSeverity'            => $thold_data['snmp_event_warning_severity'],
					'eventStatus'              => $thold_data['thold_alert'] + 1,
					'eventRealertStatus'       => ($ra ? ($warning_breach_up ? 3 : 2) : 1),
					'eventNotificationType'    => ($ra ? ST_NOTIFYRAW : ST_NOTIFYWA) + 1,
					'eventFailCount'           => $thold_data['thold_warning_fail_count'],
					'eventFailDuration'        => $thold_data['thold_warning_fail_count'] * $cacti_polling_interval,
					'eventFailDurationTrigger' => $warning_trigger * $cacti_polling_interval
				]);
			}
		}

		thold_record_transition($thold_data, 0, ($warning_breach_up ? $thold_data['thold_warning_hi'] : $thold_data['thold_warning_low']),
			($ra ? ST_NOTIFYRAW : ST_NOTIFYWA), $subject, $maint_dev, $warning_emails, $warning_bcc_emails);
	} elseif ($step['eased']) {
		thold_hilow_alert_to_warning($thold_data, $context, $h, $maint_dev, $overwrite, $breach, $ra);
	}

	db_execute_prepared('UPDATE thold_data
		SET thold_alert = ?,
		thold_warning_fail_count = ?,
		thold_fail_count = ?
		WHERE id = ?',
		[$thold_data['thold_alert'], $thold_data['thold_warning_fail_count'], $step['state']['thold_fail_count'], $thold_data['id']]);
}

/**
 * thold_hilow_alert_to_warning - Hi / Low evaluation when an alert has eased to a warning: sends
 * the ALERT > WARNING notification and logs it.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_hilow_classify().
 * @param bool  $ra         Whether this is a re-alert.
 *
 * @return void
 */
function thold_hilow_alert_to_warning(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach, bool $ra): void {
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
	$warning_breach_up        = $breach['warning_breach_up'];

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
				thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file);
			}
		}

		thold_fire_action('alert2warn', $thold_data, $subject, $h, $breach, $ra);

		if ($thold_snmp_traps && $thold_snmp_warning_traps) {
			thold_send_threshold_trap($thold_data, $h, $overwrite, [
				'eventClass'               => 2,
				'eventSeverity'            => $thold_data['snmp_event_warning_severity'],
				'eventStatus'              => $thold_data['thold_alert'] + 1,
				'eventNotificationType'    => ST_NOTIFYAW + 1,
				'eventFailCount'           => $thold_data['thold_warning_fail_count'],
				'eventFailDuration'        => $thold_data['thold_warning_fail_count'] * $cacti_polling_interval,
				'eventFailDurationTrigger' => $trigger * $cacti_polling_interval
			]);
		}
	}

	thold_record_transition($thold_data, 0, ($warning_breach_up ? $thold_data['thold_warning_hi'] : $thold_data['thold_warning_low']),
		ST_NOTIFYAW, $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
}

/**
 * thold_hilow_normal - Hi / Low evaluation when the reading is back within all limits: resets the
 * alert and, when a warning or alert had been notified, sends the restoral notification.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param bool  $maint_dev  Whether the device is in a maintenance window.
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_hilow_classify().
 *
 * @return void
 */
function thold_hilow_normal(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $breach): void {
	$restoral         = thold_hilow_step($thold_data, $context, $maint_dev)['restoral'];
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

		if ($restoral == 'warning' && $thold_data['restored_alert'] != 'on') {
			thold_hilow_restoral_from_warning($thold_data, $context, $h, $overwrite, $breach, $subject);
		} elseif ($restoral == 'alert' && $thold_data['restored_alert'] != 'on') {
			thold_hilow_restoral_from_alert($thold_data, $context, $h, $overwrite, $breach, $subject);
		}

		if ($maint_dev) {
			thold_record_transition($thold_data, 0, '', ST_NOTIFYRS, $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_hilow_classify().
 * @param string $subject   The restoral subject from get_email_subject().
 *
 * @return void
 */
function thold_hilow_restoral_from_warning(array &$thold_data, array $context, array $h, array $overwrite, array $breach, string $subject): void {
	$syslog                  = $context['syslog'];
	$syslog_priority         = $context['syslog_priority'];
	$syslog_facility         = $context['syslog_facility'];
	$thold_snmp_traps        = $context['thold_snmp_traps'];
	$thold_snmp_normal_traps = $context['thold_snmp_normal_traps'];
	$file_array              = $context['file_array'];
	$url                     = $context['url'];
	$warning_emails          = $context['warning_emails'];
	$warning_bcc_emails      = $context['warning_bcc_emails'];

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

	thold_record_transition($thold_data, 0, '', ST_NOTIFYRS, $subject, false, $warning_emails, $warning_bcc_emails);
}

/**
 * thold_hilow_restoral_from_alert - Hi / Low evaluation when a notified alert has restored: sends
 * the restoral notification to the alert (and, when different, the warning) recipients, runs the
 * restoral command and logs it.
 *
 * @param array $thold_data The threshold row, updated in place.
 * @param array $context    The shared settings and recipients from thold_evaluation_context().
 * @param array $h          The device row.
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $breach     The breach flags from thold_hilow_classify().
 * @param string $subject   The restoral subject from get_email_subject().
 *
 * @return void
 */
function thold_hilow_restoral_from_alert(array &$thold_data, array $context, array $h, array $overwrite, array $breach, string $subject): void {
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

	thold_record_transition($thold_data, 0, '', ST_NOTIFYRS, $subject, false, $alert_emails, $alert_bcc_emails);
}
