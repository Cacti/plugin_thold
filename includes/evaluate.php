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
 * The main threshold evaluation loop, thold_check_threshold(), and its context.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_datasource_required - checks whether a data source name already embeds its own
 * `[data_source]` suffix, when the 'show_datasource' setting is enabled.
 *
 * @param string $name The label/name string to check for an existing `[data_source]` suffix.
 * @param string $data_source The data source name to check for.
 *
 * @return bool True when the data source suffix still needs to be appended by the caller.
 */
function thold_datasource_required($name, $data_source) {
	$show_datasource = read_config_option('show_datasource');

	if ($show_datasource == 'on') {
		if (strstr($name, "[$data_source]") !== false) {
			return false;
		}
	} else {
		return false;
	}

	return true;
}

/**
 * Deliver one notification to one recipient list.
 *
 * The eighteen send sites in thold_check_threshold() all resolve the list's
 * format file, then mail the list unless it is empty. The message body is
 * built inside that guard rather than by the caller, because building it
 * queries and an empty recipient list should not pay for a message nobody
 * receives.
 *
 * Nothing here looks at the acknowledgment flag: acknowledgment = "on" means
 * the breach is still waiting for the operator, suspending re-alerts once
 * acknowledged is the caller's $suspend_notify decision (#729), and whether a
 * restoral is mailed is decided by the "Disable Restoration Email" option
 * alone (#747).
 *
 * @param string               $recipients Comma separated addresses, possibly empty.
 * @param string               $bcc        Comma separated blind addresses.
 * @param string               $subject    Subject line, already composed.
 * @param string               $text_type  alert, warning or restoral.
 * @param int                  $list_id    Notification list supplying the format.
 * @param array<string, mixed> $file_array Graph attachment, or empty for none.
 * @param array<string, mixed> $thold_data Threshold row.
 * @param array<string, mixed> $h          Device row.
 * @param int                  $timespan   Graph timespan for the attachment.
 *
 * @return string The message that was sent, or '' when nothing was.
 */
function thold_mail_notification($recipients, $bcc, $subject, $text_type, $list_id, $file_array, &$thold_data, &$h, $timespan = 7) {
	$format_file = thold_get_thold_notification_format_file($thold_data['id'], $list_id);

	if (trim($recipients) == '') {
		return '';
	}

	switch ($text_type) {
		case 'alert':
			$message = get_thold_alert_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

			break;
		case 'warning':
			$message = get_thold_warning_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

			break;
		default:
			$message = get_thold_restoral_text($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id']);

			break;
	}

	thold_mail($recipients, $bcc, '', $subject, $message, $file_array, '', $list_id, $h, $format_file, $timespan);

	return $message;
}

/**
 * thold_evaluation_context - assembles the shared settings/notification-address/graph-attachment
 * context thold_check_threshold() needs once per threshold evaluation (syslog/SNMP-trap toggles,
 * alert/warning trigger overrides, resolved alert/warning recipient lists, and an optional graph
 * image attachment array).
 *
 * @param array $thold_data The threshold row being evaluated.
 *
 * @return array The assembled evaluation context, keyed by setting/recipient-list name.
 */
function thold_evaluation_context(array $thold_data) {
	$alert_trigger        = read_config_option('alert_trigger');
	$httpurl              = read_config_option('base_url');
	$thold_send_text_only = read_config_option('thold_send_text_only');

	// see if we have two notification lists or one
	$notify_different = $thold_data['notify_warning'] > 0
		&& $thold_data['notify_warning'] != $thold_data['notify_alert']
		&& read_config_option('thold_notify_alerts_to_warning_recipients') == 'on';

	$file_array = [];

	if ($thold_send_text_only != 'on' && !empty($thold_data['local_graph_id'])) {
		$file_array = [
			'local_graph_id' => $thold_data['local_graph_id'],
			'local_data_id'  => $thold_data['local_data_id'],
			'rra_id'         => 0,
			'file'           => "$httpurl/graph_image.php?local_graph_id=" . $thold_data['local_graph_id'] . '&rra_id=0&view_type=tree',
			'mimetype'       => 'image/png',
			'filename'       => clean_up_name(thold_get_cached_name($thold_data))
		];
	}

	return [
		// Settings for syslogging
		'syslog'                   => $thold_data['syslog_enabled'] == 'on',
		'syslog_priority'          => $thold_data['syslog_priority'],
		'syslog_facility'          => $thold_data['syslog_facility'],

		'realert'                  => read_config_option('alert_repeat'),
		'alert_bl_trigger'         => read_config_option('alert_bl_trigger'),

		'thold_snmp_traps'         => read_config_option('thold_alert_snmp') == 'on',
		'thold_snmp_warning_traps' => read_config_option('thold_alert_snmp_warning') == 'on',
		'thold_snmp_normal_traps'  => read_config_option('thold_alert_snmp_normal') == 'on',
		'cacti_polling_interval'   => read_config_option('poller_interval'),

		// An unset trigger on the threshold falls back to the global default.
		'trigger'                  => $thold_data['thold_fail_trigger'] == '' ? $alert_trigger : $thold_data['thold_fail_trigger'],
		'warning_trigger'          => $thold_data['thold_warning_fail_trigger'] == '' ? $alert_trigger : $thold_data['thold_warning_fail_trigger'],
		'alertstat'                => $thold_data['thold_alert'],

		'notify_different'         => $notify_different,
		'file_array'               => $file_array,
		'url'                      => $httpurl . '/graph.php?local_graph_id=' . $thold_data['local_graph_id'] . '&rra_id=all',
		'lastread'                 => $thold_data['lastread'],

		'alert_emails'             => get_thold_emails($thold_data, 'alert', 'to'),
		'alert_bcc_emails'         => get_thold_emails($thold_data, 'alert', 'bcc'),
		'warning_emails'           => get_thold_emails($thold_data, 'warning', 'to'),
		'warning_bcc_emails'       => get_thold_emails($thold_data, 'warning', 'bcc'),
	];
}

/**
 * thold_check_threshold - the core per-poll-cycle threshold evaluator. Applies any configured
 * CDEF value modification, evaluates the threshold's hi/lo, time-based, or baseline condition
 * against the current sample, advances/resets its fail and warning-fail counters, and on a state
 * transition updates thold_data's alert state, sends alert/warning/restoral notifications (email,
 * SNMP trap, syslog) via thold_mail_notification(), and records the transition via thold_log()/
 * plugin_thold_log_changes().
 *
 * @param array &$thold_data The threshold row to evaluate, updated in place with the new alert
 *   state and fail counters.
 *
 * @global array $config Cacti's global configuration array.
 * @global array $plugins The list of currently-enabled plugins.
 * @global bool $debug Whether debug logging is enabled for this request.
 *
 * @return void
 */
function thold_check_threshold(&$thold_data) {
	global $config, $plugins, $debug;

	// Modify critical thold values based upon a cdef if present
	thold_modify_values_by_cdef($thold_data);

	thold_debug('Checking Threshold:' .
		' id: ' . var_export($thold_data['id'], true) .
		', name: ' . var_export($thold_data['name_cache'], true) .
		', data source: ' . var_export($thold_data['data_source_name'], true) .
		', local_data_id: ' . var_export($thold_data['local_data_id'], true) .
		', data_template_rrd_id: ' . var_export($thold_data['data_template_rrd_id'], true) .
		', value: ' . var_export($thold_data['lastread'], true));

	// Do not proceed if we have chosen to globally disable all alerts
	if (read_config_option('thold_disable_all') == 'on') {
		thold_debug('Threshold checking is disabled globally');

		return;
	}

	// An unavailable sample is not evidence that an active alert recovered.
	if (!is_numeric($thold_data['lastread'])) {
		return;
	}

	$alert_exempt = read_config_option('alert_exempt');
	// check for exemptions
	$weekday = date('l');

	if (($weekday == 'Saturday' || $weekday == 'Sunday') && $alert_exempt == 'on') {
		thold_debug('Threshold checking is disabled by global weekend exemption');

		return;
	}

	// check for the weekend exemption on the threshold level
	if (($weekday == 'Saturday' || $weekday == 'Sunday') && $thold_data['exempt'] == 'on') {
		thold_debug('Threshold checking is disabled by global weekend exemption');

		return;
	}

	// don't alert for this host if it's selected for maintenance
	if (api_plugin_is_enabled('maint') || in_array('maint', $plugins, true)) {
		if (file_exists($config['base_path'] . '/plugins/maint/functions.php')) {
			require_once($config['base_path'] . '/plugins/maint/functions.php');
		} else if (file_exists($config['base_path'] . '/plugins/maint/includes/functions.php')) {
			require_once($config['base_path'] . '/plugins/maint/includes/functions.php');
		} else {
			cacti_log('ERROR: cannot include maint functions', false, 'THOLD');
		}
	}

	if (api_plugin_is_enabled('maint') && function_exists('plugin_maint_check_cacti_host') && plugin_maint_check_cacti_host($thold_data['host_id'])) {
		$maint_dev = true;
	} else {
		$maint_dev = false;
	}

	$local_graph_id = $thold_data['local_graph_id'];

	$h = [];

	if (isset($thold_data['host_id']) && $thold_data['host_id'] > 0) {
		// only alert if Device is in UP mode (not down, unknown, or recovering)
		$h = db_fetch_row_prepared('SELECT *
			FROM host
			WHERE id = ?',
			[$thold_data['host_id']]);

		if (cacti_sizeof($h) && $h['status'] != 3) {
			thold_debug('Threshold checking halted by Device Status (' . $h['status'] . ')');

			return;
		}

		$h['thold_id'] = $thold_data['id'];
	} else {
		// function called during polling
		$h['id']             = $thold_data['host_id'];
		$h['snmp_engine_id'] = $thold_data['snmp_engine_id'];
		$h['description']    = $thold_data['description'];
		$h['hostname']       = $thold_data['hostname'];
		$h['thold_id']       = $thold_data['id'];
	}

	// ensure that Cacti will make of individual defined SNMP Engine IDs
	$overwrite['snmp_engine_id'] = $h['snmp_engine_id'];

	$context = thold_evaluation_context($thold_data);

	$syslog                   = $context['syslog'];
	$syslog_priority          = $context['syslog_priority'];
	$syslog_facility          = $context['syslog_facility'];
	$realert                  = $context['realert'];
	$alert_bl_trigger         = $context['alert_bl_trigger'];
	$thold_snmp_traps         = $context['thold_snmp_traps'];
	$thold_snmp_warning_traps = $context['thold_snmp_warning_traps'];
	$thold_snmp_normal_traps  = $context['thold_snmp_normal_traps'];
	$cacti_polling_interval   = $context['cacti_polling_interval'];
	$trigger                  = $context['trigger'];
	$warning_trigger          = $context['warning_trigger'];
	$alertstat                = $context['alertstat'];
	$notify_different         = $context['notify_different'];
	$file_array               = $context['file_array'];
	$url                      = $context['url'];
	$lastread                 = $context['lastread'];
	$alert_emails             = $context['alert_emails'];
	$alert_bcc_emails         = $context['alert_bcc_emails'];
	$warning_emails           = $context['warning_emails'];
	$warning_bcc_emails       = $context['warning_bcc_emails'];

	switch ($thold_data['thold_type']) {
		case 0:	// hi/low
			if (is_numeric($thold_data['lastread'])) {
				$breach_up           = ($thold_data['thold_hi'] != '' && $thold_data['lastread'] > $thold_data['thold_hi']);
				$breach_down         = ($thold_data['thold_low'] != '' && $thold_data['lastread'] < $thold_data['thold_low']);
				$warning_breach_up   = ($thold_data['thold_warning_hi'] != '' && $thold_data['lastread'] > $thold_data['thold_warning_hi']);
				$warning_breach_down = ($thold_data['thold_warning_low'] != '' && $thold_data['lastread'] < $thold_data['thold_warning_low']);
			} else {
				$breach_up           = $breach_down = $warning_breach_up = $warning_breach_down = false;
			}

			// is in alert status
			if ($breach_up || $breach_down) {
				$notify = false;

				thold_debug('Threshold HI / Low check breached HI:' . $thold_data['thold_hi'] . '  LOW:' . $thold_data['thold_low'] . ' VALUE:' . $thold_data['lastread']);

				if (!$maint_dev) {
					$thold_data['thold_fail_count']++;
				}

				$thold_data['thold_alert'] = ($breach_up ? STAT_HI : STAT_LO);

				// Re-Alert?
				$ra = ($thold_data['thold_fail_count'] > $trigger && $thold_data['repeat_alert'] != 0 && $thold_data['thold_fail_count'] % $thold_data['repeat_alert'] == 0);

				if (($thold_data['thold_fail_count'] == $trigger || $ra) && !$maint_dev) {
					$notify = true;
				}

				if ($notify && !$ra) {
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
				if ($notify && $ra && $thold_data['reset_ack'] == 'on' && $thold_data['acknowledgment'] == '') {
					$suspend_notify = true;
				} else {
					$suspend_notify = false;
				}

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
			} elseif ($warning_breach_up || $warning_breach_down) {
				$notify = false;

				thold_debug('Threshold HI / Low Warning check breached HI:' . $thold_data['thold_warning_hi'] .
					' LOW:' . $thold_data['thold_warning_low'] .
					' VALUE:' . $thold_data['lastread'] .
					' TRIGGER:' . $trigger .
					' WRNCNT:' . $thold_data['thold_warning_fail_count']);

				if (!$maint_dev) {
					$thold_data['thold_warning_fail_count']++;
				}

				$thold_data['thold_alert'] = ($warning_breach_up ? STAT_HI : STAT_LO);

				// re-alert?
				$ra = ($thold_data['thold_warning_fail_count'] > $warning_trigger && $thold_data['repeat_alert'] != 0 && $thold_data['thold_warning_fail_count'] % $thold_data['repeat_alert'] == 0);

				if (($thold_data['thold_warning_fail_count'] == $warning_trigger || $ra) && !$maint_dev) {
					$notify = true;
				}

				if ($notify && !$ra) {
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
				if ($notify && $ra && $thold_data['reset_ack'] == 'on' && $thold_data['acknowledgment'] == '') {
					$suspend_notify = true;
				} else {
					$suspend_notify = false;
				}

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

				db_execute_prepared('UPDATE thold_data
				SET thold_alert = ?,
				thold_warning_fail_count = ?,
				thold_fail_count = 0
				WHERE id = ?',
					[$thold_data['thold_alert'], $thold_data['thold_warning_fail_count'], $thold_data['id']]);
			} else {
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
					} elseif ($thold_data['thold_fail_count'] >= $trigger && $thold_data['restored_alert'] != 'on' && !$maint_dev) {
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

			break;
		case 1:	// baseline
			$bl_alert_prev   = $thold_data['bl_alert'];
			$bl_count_prev   = $thold_data['bl_fail_count'];
			$bl_fail_trigger = ($thold_data['bl_fail_trigger'] == '' ? $alert_bl_trigger : $thold_data['bl_fail_trigger']);

			$thold_data['bl_alert'] = thold_check_baseline($thold_data['local_data_id'], $thold_data['data_source_name'], $thold_data['lastread'], $thold_data);

			switch($thold_data['bl_alert']) {
				case -2:	// exception is active, Future Release 'todo'
					break;
				case -1:	// reference value not available, Future Release 'todo'
					break;
				case 0:		// all clear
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

					break;
				case 1: // value is below calculated threshold
				case 2: // value is above calculated threshold
					if (!$maint_dev) {
						$thold_data['bl_fail_count']++;
					}

					$breach_up   = ($thold_data['bl_alert'] == STAT_HI);
					$breach_down = ($thold_data['bl_alert'] == STAT_LO);

					thold_debug('Threshold Baseline check breached');

					// re-alert?
					$ra_modulo = ($thold_data['repeat_alert'] == '' ? $realert : $thold_data['repeat_alert']);

					$ra = ($thold_data['bl_fail_count'] > $bl_fail_trigger && !empty($ra_modulo) && ($thold_data['bl_fail_count'] % $ra_modulo) == 0);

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

			break;
		case 2:	// time based
			if (is_numeric($thold_data['lastread'])) {
				$breach_up           = ($thold_data['time_hi']          != '' && $thold_data['lastread'] > $thold_data['time_hi']);
				$breach_down         = ($thold_data['time_low']         != '' && $thold_data['lastread'] < $thold_data['time_low']);
				$warning_breach_up   = ($thold_data['time_warning_hi']  != '' && $thold_data['lastread'] > $thold_data['time_warning_hi']);
				$warning_breach_down = ($thold_data['time_warning_low'] != '' && $thold_data['lastread'] < $thold_data['time_warning_low']);
			} else {
				$breach_up = $breach_down = $warning_breach_up = $warning_breach_down = false;
			}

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

			if ($breach_up || $breach_down) {
				$notify = false;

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

				$ra = ($failures > $trigger && $thold_data['repeat_alert'] && !empty($lastemailtime) && ($lastemailtime + $realerttime <= time()));

				if (!$maint_dev) {
					$failures++;
				}

				thold_debug("Alert Time:'$time', Alert Trigger:'$trigger', Alert Failures:'$failures', RealertTime:'$realerttime', LastTime:'$lastemailtime', RA:'$ra', Diff:'" . ($realerttime + $lastemailtime) . "'<'" . time() . "'");

				if (($failures == $trigger || $ra) && !$maint_dev) {
					$notify = true;
				}

				if ($notify && !$ra) {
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
				if ($notify && $ra && $thold_data['reset_ack'] == 'on' && $thold_data['acknowledgment'] == '') {
					$suspend_notify = true;
				} else {
					$suspend_notify = false;
				}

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
			} elseif ($warning_breach_up || $warning_breach_down) {
				$notify = false;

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

				$ra = ($warning_failures > $warning_trigger && $thold_data['repeat_alert'] && !empty($lastemailtime) && ($lastemailtime + $realerttime <= time()));

				if (!$maint_dev) {
					$warning_failures++;
				}

				thold_debug("Warn Time:'$warning_time', Warn Trigger:'$warning_trigger', Warn Failures:'$warning_failures', RealertTime:'$realerttime', LastTime:'$lastemailtime', RA:'$ra', Diff:'" . ($realerttime + $lastemailtime) . "'<'" . time() . "'");

				if (($warning_failures == $warning_trigger || $ra) && !$maint_dev) {
					$notify = true;
				}

				if ($notify && !$ra) {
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
				if ($notify && $ra && $thold_data['reset_ack'] == 'on' && $thold_data['acknowledgment'] == '') {
					$suspend_notify = true;
				} else {
					$suspend_notify = false;
				}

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
			} else {
				thold_debug('Threshold Time Based check is Normal HI:' . $thold_data['time_hi'] . ' LOW:' . $thold_data['time_low'] . ' VALUE:' . $thold_data['lastread']);

				$subject = get_email_subject('NORMAL', false, $lastread, false, false, $thold_data);

				if ($alertstat != 0 && $warning_failures >= $warning_trigger && $thold_data['restored_alert'] != 'on') {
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
				} elseif ($alertstat != 0 && $failures >= $trigger && $thold_data['restored_alert'] != 'on') {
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

			break;
	}
}
