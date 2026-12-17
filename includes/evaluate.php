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
 * @param string|null $name The label/name string to check for an existing `[data_source]` suffix.
 * @param string|null $data_source The data source name to check for.
 *
 * @return bool True when the data source suffix still needs to be appended by the caller.
 */
function thold_datasource_required(?string $name, ?string $data_source): bool {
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
 * @param int|string|null      $list_id    Notification list supplying the format.
 * @param array<string, mixed> $file_array Graph attachment, or empty for none.
 * @param array<string, mixed> $thold_data Threshold row.
 * @param array                $h          Device row.
 * @param int|string           $timespan   Graph timespan for the attachment.
 *
 * @return string The message that was sent, or '' when nothing was.
 */
function thold_mail_notification(string $recipients, string $bcc, string $subject, string $text_type, int|string|null $list_id, array $file_array, array &$thold_data, array &$h, int|string $timespan = 7): string {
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

	thold_mail($recipients, $bcc, '', $subject, $message, $file_array, [], $list_id, $h, $format_file, $timespan);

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
function thold_evaluation_context(array $thold_data): array {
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
 * thold_evaluation_skip_reason - why a threshold must not be evaluated this cycle, checking the
 * global disable switch, an unavailable reading, and the global and per-threshold weekend
 * exemptions, in that order.
 *
 * @param array       $thold_data The threshold row being evaluated.
 * @param string|null $weekday    The day name to test the weekend exemptions against; today when null.
 *
 * @return string|null The reason to log and skip, or null to go ahead.
 */
function thold_evaluation_skip_reason(array $thold_data, ?string $weekday = null): ?string {
	// Do not proceed if we have chosen to globally disable all alerts
	if (read_config_option('thold_disable_all') == 'on') {
		return 'Threshold checking is disabled globally';
	}

	// An unavailable sample is not evidence that an active alert recovered.
	if (!is_numeric($thold_data['lastread'])) {
		return 'Threshold checking skipped, the current value is not numeric';
	}

	$alert_exempt = read_config_option('alert_exempt');
	// check for exemptions
	$weekday = $weekday ?? date('l');

	if (($weekday == 'Saturday' || $weekday == 'Sunday') && $alert_exempt == 'on') {
		return 'Threshold checking is disabled by global weekend exemption';
	}

	// check for the weekend exemption on the threshold level
	if (($weekday == 'Saturday' || $weekday == 'Sunday') && $thold_data['exempt'] == 'on') {
		return 'Threshold checking is disabled by global weekend exemption';
	}

	return null;
}

/**
 * thold_evaluation_in_maintenance - whether the threshold's device is in a maint plugin
 * maintenance window, loading the maint plugin's functions when it is enabled. A device in
 * maintenance is still evaluated and logged, but its fail counters do not advance and it is not
 * notified.
 *
 * @param array $thold_data The threshold row being evaluated.
 *
 * @global array $config  Cacti's global configuration array.
 * @global array $plugins The list of currently-enabled plugins.
 *
 * @return bool
 */
function thold_evaluation_in_maintenance(array $thold_data): bool {
	global $config, $plugins;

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
		return true;
	}

	return false;
}

/**
 * thold_evaluation_device - the device the threshold belongs to, or null when the device no longer
 * exists or is not up (down, unknown or recovering) and the threshold must not be evaluated.
 * Without a device id (called during polling) a stand-in is built from the threshold row.
 *
 * @param array $thold_data The threshold row being evaluated.
 *
 * @return array|null The device row with 'thold_id' set, or null to skip.
 */
function thold_evaluation_device(array $thold_data): ?array {
	$h = [];

	if (isset($thold_data['host_id']) && $thold_data['host_id'] > 0) {
		// Poller and daemon threshold queries join host status. Reuse those
		// columns instead of looking up the same host for every threshold.
		if (array_key_exists('status', $thold_data)) {
			if ((int) $thold_data['status'] != 3) {
				thold_debug('Threshold checking halted by Device Status (' . $thold_data['status'] . ')');

				return null;
			}

			// Every host column that notifications, trigger commands and Cacti's get_timeinstate() read.
			$h = [
				'id'                     => (int) $thold_data['host_id'],
				'status'                 => (int) $thold_data['status'],
				'hostname'               => $thold_data['hostname'] ?? '',
				'description'            => $thold_data['description'] ?? '',
				'site_id'                => (int) ($thold_data['site_id'] ?? 0),
				'location'               => $thold_data['location'] ?? '',
				'notes'                  => $thold_data['dnotes'] ?? '',
				'snmp_engine_id'         => $thold_data['snmp_engine_id'] ?? '',
				'availability_method'    => (int) ($thold_data['availability_method'] ?? 0),
				'status_event_count'     => (int) ($thold_data['status_event_count'] ?? 0),
				'status_fail_date'       => $thold_data['status_fail_date'] ?? '',
				'status_rec_date'        => $thold_data['status_rec_date'] ?? '',
				'status_last_error'      => $thold_data['status_last_error'] ?? '',
				'total_polls'            => (int) ($thold_data['total_polls'] ?? 0),
				'snmp_sysUpTimeInstance' => (int) ($thold_data['snmp_sysUpTimeInstance'] ?? 0),
				'thold_id'               => $thold_data['id'],
			];

			return $h;
		}

		// only alert if Device is in UP mode (not down, unknown, or recovering)
		$h = db_fetch_row_prepared('SELECT *
			FROM host
			WHERE id = ?',
			[$thold_data['host_id']]);

		if (!cacti_sizeof($h)) {
			thold_debug('Threshold checking halted, Device ' . $thold_data['host_id'] . ' not found');

			return null;
		}

		if ($h['status'] != 3) {
			thold_debug('Threshold checking halted by Device Status (' . $h['status'] . ')');

			return null;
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

	return $h;
}

/**
 * thold_check_threshold - the core per-poll-cycle threshold evaluator. Applies any configured
 * CDEF value modification, stops when thold_evaluation_skip_reason() or the device status say
 * so, then hands the threshold to the evaluator for its type: thold_check_threshold_hilow(),
 * thold_check_threshold_baseline() or thold_check_threshold_time(). Those advance or reset the
 * fail counters and, on a state change, update thold_data, send the alert / warning / restoral
 * notification (email, SNMP trap, syslog) and log the transition.
 *
 * @param array &$thold_data The threshold row to evaluate, updated in place with the new alert
 *   state and fail counters.
 *
 * @return void
 */
function thold_check_threshold(array &$thold_data): void {
	// Modify critical thold values based upon a cdef if present
	thold_modify_values_by_cdef($thold_data);

	thold_debug('Checking Threshold:' .
		' id: ' . var_export($thold_data['id'], true) .
		', name: ' . var_export($thold_data['name_cache'], true) .
		', data source: ' . var_export($thold_data['data_source_name'], true) .
		', local_data_id: ' . var_export($thold_data['local_data_id'], true) .
		', data_template_rrd_id: ' . var_export($thold_data['data_template_rrd_id'], true) .
		', value: ' . var_export($thold_data['lastread'], true));

	$skip = thold_evaluation_skip_reason($thold_data);

	if ($skip !== null) {
		thold_debug($skip);

		return;
	}

	// A normal Hi / Low threshold has no state or restoral work to prepare.
	if ($thold_data['thold_type'] == 0 && $thold_data['thold_alert'] == 0
		&& !in_array(true, thold_hilow_classify($thold_data), true)) {
		thold_debug('Threshold HI / Low check remains normal');

		return;
	}

	$maint_dev = thold_evaluation_in_maintenance($thold_data);

	$h = thold_evaluation_device($thold_data);

	if ($h === null) {
		return;
	}

	// ensure that Cacti will make of individual defined SNMP Engine IDs
	$overwrite['snmp_engine_id'] = $h['snmp_engine_id'];

	$context = thold_evaluation_context($thold_data);

	switch ($thold_data['thold_type']) {
		case 0:	// hi/low
			thold_check_threshold_hilow($thold_data, $context, $h, $maint_dev, $overwrite);

			break;
		case 1:	// baseline
			thold_check_threshold_baseline($thold_data, $context, $h, $maint_dev, $overwrite);

			break;
		case 2:	// time based
			thold_check_threshold_time($thold_data, $context, $h, $maint_dev, $overwrite);

			break;
	}
}

/**
 * thold_breach_count_step - advances a breach counter for one breaching reading and decides
 * whether to notify. Pure. A device in maintenance does not count. A re-alert is due when the
 * count is past the trigger and on a multiple of the repeat interval.
 *
 * @param int|string|null $count        The current fail count.
 * @param mixed           $trigger      The fail count that triggers the first notification (threshold row or setting).
 * @param int|string|null $repeat_alert Re-alert every this many breaches past the trigger; 0 never.
 * @param bool            $maint_dev    Whether the device is in a maintenance window.
 *
 * @return array{count: int, ra: bool, notify: bool}
 */
function thold_breach_count_step(int|string|null $count, mixed $trigger, int|string|null $repeat_alert, bool $maint_dev): array {
	// Empty columns count as 0: '' would make the modulo below a TypeError.
	$count        = (int) $count;
	$repeat_alert = (int) $repeat_alert;

	if (!$maint_dev) {
		$count++;
	}

	// Re-Alert?
	$ra = ($count > $trigger && $repeat_alert != 0 && $count % $repeat_alert == 0);

	return [
		'count'  => $count,
		'ra'     => $ra,
		'notify' => ($count == $trigger || $ra) && !$maint_dev,
	];
}

/**
 * thold_realert_suspended - whether a re-alert must be held back because the threshold resets
 * its acknowledgment and the operator has cleared it. Pure.
 *
 * @param bool  $ra         Whether this is a re-alert.
 * @param array $thold_data The threshold row (reset_ack and acknowledgment).
 *
 * @return bool
 */
function thold_realert_suspended(bool $ra, array $thold_data): bool {
	return $ra && $thold_data['reset_ack'] == 'on' && $thold_data['acknowledgment'] == '';
}

/**
 * thold_mark_new_breach - records that a threshold has newly breached: stamps lastchanged and,
 * when the threshold persists or resets acknowledgments, sets it to require one.
 *
 * @param array $thold_data The threshold row.
 *
 * @return void
 */
function thold_mark_new_breach(array $thold_data): void {
	// The PHP clock, as the log rows of the same poll use it: thold_time_breach_alerted() compares them.
	db_execute_prepared('UPDATE thold_data
		SET lastchanged = FROM_UNIXTIME(?)
		WHERE id = ?',
		[time(), $thold_data['id']]);

	if ($thold_data['persist_ack'] == 'on' || $thold_data['reset_ack'] == 'on') {
		db_execute_prepared('UPDATE thold_data
			SET acknowledgment = "on"
			WHERE id = ?',
			[$thold_data['id']]);
	}
}

/**
 * thold_record_transition - writes one row to the threshold log for a state change or notification.
 *
 * @param array  $thold_data      The threshold row (host_id, local_graph_id, id, lastread).
 * @param int    $type            0 Hi / Low, 1 Baseline, 2 Time Based.
 * @param int|float|string|null $threshold_value The limit that was crossed, or '' for a restoral.
 * @param int    $status          One of the ST_* constants.
 * @param string $subject         The notification subject.
 * @param bool   $maint_dev       Whether the device is in maintenance; notes that only logging happened.
 * @param string $emails          The recipients.
 * @param string $bcc_emails      The BCC recipients.
 *
 * @return void
 */
function thold_record_transition(array $thold_data, int $type, int|float|string|null $threshold_value, int $status, string $subject, bool $maint_dev, string $emails, string $bcc_emails): void {
	thold_log([
		'type'            => $type,
		'time'            => time(),
		'host_id'         => $thold_data['host_id'],
		'local_graph_id'  => $thold_data['local_graph_id'],
		'threshold_id'    => $thold_data['id'],
		'threshold_value' => $threshold_value,
		'current'         => $thold_data['lastread'],
		'status'          => $status,
		'description'     => ($maint_dev ? $subject . '. ' . __('Only logging, maint device', 'thold') : $subject),
		'emails'          => $emails,
		'bcc_emails'      => $bcc_emails]
	);
}

/**
 * thold_fire_action - calls the thold_action hook so other plugins can act on a notification.
 *
 * @param string    $class      The action class: alert, warn, alert2warn, warn2normal, alert2normal,
 *                              blalert or blnormal.
 * @param array     $thold_data The threshold row.
 * @param string    $subject    The notification subject.
 * @param array     $h          The device row.
 * @param array     $breach     The breach flags to pass on, in order.
 * @param bool|null $ra         Whether this is a re-alert; null for classes that do not report it.
 *
 * @return void
 */
function thold_fire_action(string $class, array $thold_data, string $subject, array $h, array $breach = [], ?bool $ra = null): void {
	$save = [
		'class'      => $class,
		'thold_data' => $thold_data,
		'subject'    => $subject,
	];

	if ($ra !== null) {
		$save['repeat_alert'] = $ra;
	}

	$save['host_data'] = $h;

	api_plugin_hook_function('thold_action', $save + $breach);
}

/**
 * thold_threshold_trap_varbinds - the varbinds for a threshold SNMP notification. Pure. Applies the
 * event fields over the threshold's base data, sets the device address and fills the fail count
 * and duration tags in the description when the event reports them.
 *
 * @param array  $thold_snmp_data The base data from get_thold_snmp_data().
 * @param array  $event           The event fields, such as eventClass and eventStatus.
 * @param string $device_ip       The device address.
 *
 * @return array
 */
function thold_threshold_trap_varbinds(array $thold_snmp_data, array $event, string $device_ip): array {
	foreach ($event as $name => $value) {
		$thold_snmp_data[$name] = $value;
	}

	$thold_snmp_data['eventDeviceIp'] = $device_ip;

	if (array_key_exists('eventFailDuration', $event)) {
		$thold_snmp_data['eventDescription'] = str_replace(
			['<FAIL_COUNT>', '<FAIL_DURATION>'],
			[$thold_snmp_data['eventFailCount'], $thold_snmp_data['eventFailDuration']],
			$thold_snmp_data['eventDescription']
		);
	} elseif (array_key_exists('eventFailCount', $event)) {
		$thold_snmp_data['eventDescription'] = str_replace('<FAIL_COUNT>', $thold_snmp_data['eventFailCount'], $thold_snmp_data['eventDescription']);
	}

	return $thold_snmp_data;
}

/**
 * thold_send_threshold_trap - sends the SNMP notification for a threshold event.
 *
 * @param array $thold_data The threshold row.
 * @param array $h          The device row.
 * @param array $overwrite  SNMP manager overrides for thold_snmptrap().
 * @param array $event      The event fields; see thold_threshold_trap_varbinds().
 *
 * @return void
 */
function thold_send_threshold_trap(array $thold_data, array $h, array $overwrite, array $event): void {
	$thold_snmp_data = get_thold_snmp_data($thold_data['data_source_name'], $thold_data, $h, $thold_data['lastread']);

	thold_snmptrap(thold_threshold_trap_varbinds($thold_snmp_data, $event, gethostbyname($h['hostname'])), SNMPAGENT_EVENT_SEVERITY_MEDIUM, $overwrite);
}