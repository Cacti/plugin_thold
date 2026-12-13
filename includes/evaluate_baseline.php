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
function thold_check_threshold_baseline(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite): void {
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
 * @param int|string|null $count The breach count after this reading.
 * @param mixed $trigger      The effective fail trigger.
 * @param int|string|null $repeat_alert The threshold's repeat interval, or '' to use $realert.
 * @param mixed $realert      The global re-alert setting.
 *
 * @return bool
 */
function thold_baseline_realert_due(int|string|null $count, mixed $trigger, int|string|null $repeat_alert, mixed $realert): bool {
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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $state      The previous alert state and the effective fail trigger.
 *
 * @return void
 */
function thold_baseline_restored(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $state): void {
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
					thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file);
				}
			}

			thold_command_execution($thold_data, $h, false, false, true);

			thold_fire_action('blnormal', $thold_data, $subject, $h);

			if ($thold_snmp_traps && $thold_snmp_normal_traps) {
				thold_send_threshold_trap($thold_data, $h, $overwrite, [
					'eventClass'            => 1,
					'eventSeverity'         => 1,
					'eventStatus'           => 1,
					'eventNotificationType' => ST_NOTIFYRS + 1
				]);
			}

			if ($thold_data['reset_ack'] == 'on') {
				db_execute_prepared('UPDATE thold_data
					SET acknowledgment = ""
					WHERE id = ?',
					[$thold_data['id']]);
			}

			// Set the return to normal time
			db_execute_prepared('UPDATE thold_data SET lastchanged = NOW() WHERE id = ?', [$thold_data['id']]);

			thold_record_transition($thold_data, 1, '', ST_RESTORAL, $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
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
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $state      The previous alert state and the effective fail trigger.
 *
 * @return void
 */
function thold_baseline_breached(array &$thold_data, array $context, array $h, bool $maint_dev, array $overwrite, array $state): void {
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
		// The count stays at the trigger during maintenance; do not re-arm the acknowledgment each poll
		if (!$ra && !$maint_dev) {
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
					thold_mail($warning_emails, $warning_bcc_emails, '', $subject, $message, $file_array, [], $notify_list_id, $h, $format_file);
				}
			}

			thold_command_execution($thold_data, $h, $breach_up, $breach_down, false);

			thold_fire_action('blalert', $thold_data, $subject, $h, ['breach_up' => $breach_up, 'breach_down' => $breach_down], $ra);

			if ($thold_snmp_traps) {
				thold_send_threshold_trap($thold_data, $h, $overwrite, [
					'eventClass'            => 3,
					'eventSeverity'         => $thold_data['snmp_event_severity'],
					'eventStatus'           => $thold_data['bl_alert'] + 1,
					'eventRealertStatus'    => ($ra ? ($breach_up ? 3 : 2) : 1),
					'eventNotificationType' => ($ra ? ST_NOTIFYRA : ST_NOTIFYAL) + 1,
					'eventFailCount'        => $thold_data['bl_fail_count'],
					'eventFailDuration'     => $thold_data['bl_fail_count'] * $cacti_polling_interval,
					'eventFailCountTrigger' => $bl_fail_trigger
				]);
			}
		}

		thold_record_transition($thold_data, 1, ($breach_up ? $thold_data['bl_pct_up'] : $thold_data['bl_pct_down']),
			($ra ? ST_NOTIFYRA : ST_NOTIFYAL), $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
	} else {
		$subject = 'Thold Baseline Cache Log';

		thold_record_transition($thold_data, 1, ($breach_up ? $thold_data['bl_pct_up'] : $thold_data['bl_pct_down']),
			ST_TRIGGERA, $subject, $maint_dev, $alert_emails, $alert_bcc_emails);
	}
}
