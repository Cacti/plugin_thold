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

/**
 * Registers this plugin's pages (thresholds, threshold graphs/failure
 * views, templates, notification lists/queue) and their sub-
 * actions/edit views into Cacti's breadcrumb navigation array.
 * Registered as the 'draw_navigation_text' Cacti hook.
 *
 * @param array $nav The existing navigation entries array, keyed by
 *                   "file.php:action".
 *
 * @return array The navigation entries array with this plugin's pages
 *               added.
 *
 * @global array $config Cacti global configuration array (declared but
 *                       not used directly here).
 */
function thold_draw_navigation_text($nav) {
	global $config;

	// Pages that share a breadcrumb mapping and level are registered together, in their original order
	thold_navigation_add($nav, 'thold.php', 'index.php:', '1', ['' => __('Thresholds', 'thold')]);
	thold_navigation_add($nav, 'thold.php', 'index.php:,thold.php:', '2', [
		'actions' => __('(actions)', 'thold'),
		'edit'    => __('(edit)', 'thold'),
		'save'    => __('(save)', 'thold'),
		'add'     => __('(add)', 'thold')
	]);
	thold_navigation_add($nav, 'thold.php', 'index.php:', '2', ['autocreate' => __('Thresholds', 'thold')]);
	thold_navigation_add($nav, 'thold_graph.php', '', '0', ['' => __('Thresholds', 'thold'), 'thold' => __('Thresholds', 'thold')]);
	thold_navigation_add($nav, 'thold_graph.php', '', '0', ['log' => __('Threshold Logs', 'thold'), 'hoststat' => __('Device Status', 'thold')]);
	thold_navigation_add($nav, 'thold_view_failures.php', 'index.php:', '1', ['' => __('Thresholds - Failures', 'thold')]);
	thold_navigation_add($nav, 'thold_view_normal.php', 'index.php:', '1', ['' => __('Thresholds - Normal', 'thold')]);
	thold_navigation_add($nav, 'thold_view_recover.php', 'index.php:', '1', ['' => __('Thresholds - Recovering', 'thold')]);
	thold_navigation_add($nav, 'thold_view_recent.php', 'index.php:', '1', ['' => __('Recent Thresholds', 'thold')]);
	thold_navigation_add($nav, 'thold_view_host.php', 'index.php:', '1', ['' => __('Recent Device Failures', 'thold')]);
	thold_navigation_add($nav, 'thold_templates.php', 'index.php:', '1', [
		''        => __('Threshold Templates', 'thold'),
		'edit'    => __('Threshold Templates', 'thold'),
		'save'    => __('Threshold Templates', 'thold'),
		'add'     => __('Threshold Templates', 'thold'),
		'actions' => __('Threshold Templates', 'thold')
	]);
	thold_navigation_add($nav, 'thold_templates.php', 'index.php:', '2', ['import' => __('Threshold Template Import', 'thold')]);
	thold_navigation_add($nav, 'notify_lists.php', 'index.php:', '1', [
		''        => __('Notification Lists', 'thold'),
		'edit'    => __('Notification Lists (edit)', 'thold'),
		'save'    => __('Notification Lists', 'thold'),
		'actions' => __('Notification Lists', 'thold')
	]);
	thold_navigation_add($nav, 'notify_queue.php', 'index.php:', '1', [
		''        => __('Notification Queue', 'thold'),
		'actions' => __('Notification Queue', 'thold')
	]);

	return $nav;
}

/**
 * Adds breadcrumb navigation entries for actions of one page that share the
 * same parent mapping and level.
 *
 * @param array  $nav     The navigation entries array, updated in place.
 * @param string $url     The page file name, e.g. 'thold.php'.
 * @param string $mapping The comma separated parent entries.
 * @param string $level   The breadcrumb level.
 * @param array  $titles  Entry titles keyed by action ('' for the page itself).
 *
 * @return void
 */
function thold_navigation_add(&$nav, $url, $mapping, $level, $titles) {
	foreach ($titles as $action => $title) {
		$nav[$url . ':' . $action] = [
			'title'   => $title,
			'mapping' => $mapping,
			'url'     => $url,
			'level'   => $level
		];
	}
}

/**
 * Registers this plugin's Console menu entries, applies the current
 * session's threshold-vertical-rule display preference (and
 * corresponding BoostFS PNG cache trade-off), and defines this
 * plugin's global status/severity/message-level constants (guarded so
 * they're only defined once). Invoked early in plugin initialization.
 *
 * @return void
 *
 * @global array $menu Cacti Console menu registry; this plugin's
 *                     entries are added.
 */
function thold_config_insert() {
	global $menu;

	$menu[__('Management')]['plugins/thold/notify_lists.php']   = __('Notification Lists', 'thold');
	$menu[__('Management')]['plugins/thold/notify_queue.php']   = __('Notification Queue', 'thold');
	$menu[__('Management')]['plugins/thold/thold.php']          = __('Thresholds', 'thold');
	$menu[__('Templates')]['plugins/thold/thold_templates.php'] = __('Threshold', 'thold');

	if (isset_request_var('thold_vrule')) {
		if (get_nfilter_request_var('thold_vrule') == 'on') {
			$_SESSION['sess_config_array']['thold_draw_vrules']      = 'on';
			$_SESSION['sess_config_array']['boost_png_cache_enable'] = false;
		} elseif (get_nfilter_request_var('thold_vrule') == '') {
			$_SESSION['sess_config_array']['thold_draw_vrules'] = '';
		}
	}

	// The threshold constants live in one file, so every entry point and static analysis see the same definitions
	include_once(__DIR__ . '/constants.php');
}

/**
 * Registers this plugin's flash-message templates, surfaces any
 * pending session-stored message, and (when installed as a fresh
 * plugin) augments Cacti's built-in user roles with permissions for
 * this plugin's pages. Registered as the 'config_arrays' Cacti hook.
 *
 * @return void
 *
 * @global array $config                Cacti global configuration
 *                                      array.
 * @global array $messages              Cacti flash-message registry;
 *                                      this plugin's messages are
 *                                      added.
 * @global array $device_change_fields  Registry of per-device change
 *                                      tracking fields; this plugin's
 *                                      fields are appended to
 *                                      'match_field'.
 */
function thold_config_arrays() {
	global $config, $messages, $device_change_fields;

	$messages['thold_save'] = [
		'message' => __('A template with that Data Source already exists!', 'thold'),
		'type'    => 'error'
	];

	if (isset($_SESSION['thold_message']) && $_SESSION['thold_message'] != '') {
		$messages['thold_message'] = [
			'message' => $_SESSION['thold_message'],
			'type'    => 'info'
		];
	}

	$device_change_fields['match_field'][] = 'thold_send_email';
	$device_change_fields['match_field'][] = 'thold_host_email';
	$device_change_fields['match_field'][] = 'thold_failure_count';

	$realm_array = [
		__('Configure Thresholds', 'thold'),
		__('Configure Threshold Templates', 'thold'),
		__('Manage Notification Lists', 'thold'),
		__('View Thresholds', 'thold')
	];

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('Normal User'), ['thold_graph.php']);
		auth_augment_roles(__('Template Editor'), ['thold_templates.php']);
		auth_augment_roles(__('General Administration'), ['thold.php']);
		auth_augment_roles(__('General Administration'), ['notify_lists.php', 'notify_queue.php']);
	}

	kill_session_var('thold_message');
}

/**
 * Injects this plugin's device up/down notification settings fields
 * (notification list selection, email notification mode, failure
 * count threshold) into the Cacti device edit form's field list,
 * positioned after the bulk walk size (or disabled) field. Registered
 * as the 'config_form' Cacti hook.
 *
 * @return void
 *
 * @global array $fields_host_edit The Cacti device edit form's field
 *                                definitions; updated in place with
 *                                this plugin's fields inserted.
 */
function thold_config_form() {
	global $fields_host_edit;

	$fields_host_edit2 = $fields_host_edit;
	$fields_host_edit3 = [];

	if (array_key_exists('bulk_walk_size', $fields_host_edit2)) {
		$insert_field = 'bulk_walk_size';
	} else {
		$insert_field = 'disabled';
	}

	foreach ($fields_host_edit2 as $f => $a) {
		$fields_host_edit3[$f] = $a;

		if ($f == $insert_field) {
			$fields_host_edit3['thold_mail_spacer'] = [
				'friendly_name' => __('Device Up/Down Notification Settings', 'thold'),
				'method'        => 'spacer',
				'collapsible'   => true
			];

			$fields_host_edit3['thold_send_email'] = [
				'friendly_name' => __('Threshold Up/Down Email Notification', 'thold'),
				'method'        => 'drop_array',
				'array'         => [
					'0' => __('Disabled', 'thold'),
					'1' => __('Global List', 'thold'),
					'2' => __('List Below', 'thold'),
					'3' => __('Global and List Below', 'thold')
				],
				'description' => __('Which Type of Notification List(s) should be used for Device Up/Down events?', 'thold'),
				'value'       => '|arg1:thold_send_email|',
				'on_change'   => 'changeNotify()',
				'default'     => '1',
				'form_id'     => false
			];

			$fields_host_edit3['thold_host_email'] = [
				'friendly_name' => __('Notification List', 'thold'),
				'description'   => __('Which Notification List(s) of should be notified about Device Up/Down events?', 'thold'),
				'method'        => 'drop_sql',
				'sql'           => 'SELECT id,name FROM plugin_notification_lists ORDER BY name',
				'value'         => '|arg1:thold_host_email|',
				'default'       => '',
				'none_value'    => 'None'
			];

			$fields_host_edit3['thold_failure_count'] = [
				'friendly_name' => __('Host Failure Count', 'thold'),
				'description'   => __('The number of Polling Intervals at this Host must be Down before Thold logging an error and reporting Host as Down. Default is 0 (use Cacti setting)', 'thold'),
				'method'        => 'drop_array',
				'value'         => '|arg1:thold_failure_count|',
				'default'       => '0',
				'array'         => [
					0 => __('Use Cacti Setting', 'thold'),
					1 => __('%d Polling Interval', 1, 'thold'),
					2 => __('%d Polling Intervals', 2, 'thold'),
					3 => __('%d Polling Intervals', 3, 'thold'),
					4 => __('%d Polling Intervals', 4, 'thold'),
					5 => __('%d Polling Intervals', 5, 'thold')
				]
			];
		}
	}

	$fields_host_edit = $fields_host_edit3;
}

/**
 * Builds this plugin's Console "Settings > Alerting/Thold" tab's field
 * definitions (thresholds behavior, notification settings, syslog
 * options, etc.), running any pending plugin upgrade first. Registered
 * as the 'config_settings' Cacti hook; a no-op outside of settings.php.
 *
 * @return void
 *
 * @global array $tabs                   Cacti settings tabs registry;
 *                                       an 'alerts' entry is added.
 * @global array $settings               Cacti settings field registry;
 *                                       an 'alerts' section is added.
 * @global array $item_rows              Reserved/declared for parity
 *                                       with other functions in this
 *                                       file; not used directly here.
 * @global array $config                 Cacti global configuration
 *                                       array; used to locate library
 *                                       files to include.
 * @global array $syslog_facil_array     Syslog facility option list
 *                                       used by syslog-related settings
 *                                       fields.
 * @global array $syslog_priority_array  Syslog priority option list
 *                                       used by syslog-related settings
 *                                       fields.
 */
function thold_config_settings() {
	global $tabs, $settings, $item_rows, $config, $syslog_facil_array, $syslog_priority_array;
	global $thold_log_retention, $default_priority, $default_facility, $notification_pause_values, $notification_delay_values;

	if (get_current_page() != 'settings.php') {
		return;
	}

	include($config['base_path'] . '/plugins/thold/includes/arrays.php');
	include_once($config['base_path'] . '/plugins/thold/setup.php');
	include_once($config['base_path'] . '/plugins/thold/includes/functions.php');
	include_once($config['base_path'] . '/plugins/thold/includes/database.php');

	// check to see if there is an upgrade required
	plugin_thold_upgrade();

	$tabs['alerts'] = __('Alerting/Thold', 'thold');

	if (isset($settings['alerts'])) {
		$temp = $settings['alerts'];
	}

	$settings['alerts'] = [
		'general_header'              => thold_settings_spacer(__('General', 'thold')),
		'thold_disable_all'           => thold_settings_checkbox(__('Disable All Thresholds', 'thold'), __('Checking this box will disable Alerting on all Thresholds.  This can be used when it is necessary to perform maintenance on your network.', 'thold')),
		'thold_autocreate'            => thold_settings_checkbox(__('Auto Create Thresholds', 'thold'), __('If selected, when running either automation, or when creating/saving a Device, all Thresholds associated with the Device Template will be created.', 'thold')),
		'thold_consider_unknown_zero' => thold_settings_checkbox(__('Consider Unknown Data as Zero', 'thold'), __('When checking Thresholds, if a Data Source returns Unknown Data (\'U\'), consider the value as zero for the Threshold check. You can also enable log this issue.', 'thold')),
		'thold_filter_default'        => [
			'friendly_name' => __('Default Management Status', 'thold'),
			'description'   => __('Default Threshold management filter status.', 'thold'),
			'method'        => 'drop_array',
			'array'         => [
				'-1' => __('Any', 'thold'),
				'0'  => __('Breached or Triggered', 'thold'),
				'8'  => __('Breached, Triggered or Recovered', 'thold'),
				'1'  => __('Breached', 'thold'),
				'3'  => __('Triggered', 'thold'),
				'6'  => __('Disabled', 'thold'),
				'2'  => __('Enabled', 'thold'),
			],
			'default' => -1
		],
		'thold_recent_time' => [
			'friendly_name' => __('Recent Time', 'thold'),
			'description'   => __('How long a Threshold that has restored stays marked as Recovered on the Threshold Status page, and is kept in the \'Breached, Triggered or Recovered\' filter.', 'thold'),
			'method'        => 'drop_array',
			'array'         => thold_recent_times(),
			'default'       => 1800
		],
		'thold_empty_if_speed_default' => thold_settings_textbox(__('Empty ifHighSpeed Default', 'thold'), __('When calculating Expression Thresholds, if the ifHighSpeed and ifSpeed come back as zero, use the following ifHighSpeed setting instead.  Default ifHighSpeed will be 10000 for 10GE interfaces.', 'thold'), 6, 6, '10000'),
		'notification_header'          => thold_settings_spacer(__('Notification Preferences', 'thold')),
		'thold_disable_legacy'         => thold_settings_checkbox(__('Disable Legacy Notifications', 'thold'), __('Checking this box will disable Legacy Alerting on all Thresholds.  Legacy Alerting is defined as any Specific Email Alerts not associated with a Notification List.', 'thold')),
		'notify_templated'             => [
			'friendly_name' => __('Threshold Notification Templated', 'thold'),
			'description'   => __('If checked, when creating at Threshold Template, its Notification Settings will, by default be owned by the Threshold Template.', 'thold'),
			'method'        => 'checkbox'
		],
		'thold_enable_scripts'                      => thold_settings_checkbox(__('Enable Command Execution', 'thold'), __('Checking this box will enable the ability to run commands on Threshold breach and restoral events.', 'thold')),
		'thold_enable_per_thold_body'               => thold_settings_checkbox(__('Enable Per Thold Notification', 'thold'), __('Checking this box will enable the ability to maintain custom Email bodies for Thresholds.', 'thold')),
		'thold_notification_queue'                  => thold_settings_checkbox(__('Enable Notification Queue', 'thold'), __('Checking this box will switch Thold from performing inline Notification to using either the Notification Daemon, or notifications performed out of band by the Notification poller.', 'thold')),
		'thold_notify_alerts_to_warning_recipients' => thold_settings_checkbox(__('Enable Sending Alert Emails to Warning Notification Lists', 'thold'), __('Check this box if you wish Warning Notification List recipients to receive Alert Emails in addition to the Alert Notification list receivers.  This case is applicable when Warning Notifications goes to Administrators and Alert Notifications go to Management.', 'thold')),
		'daemon_header'                             => thold_settings_spacer(__('Threshold Daemon', 'thold')),
		'thold_daemon_enable'                       => thold_settings_checkbox(__('Enable Threshold Daemon', 'thold'), __('Checking this box will enable the use of a dedicated Threshold daemon. This can be used to increase system performance and/or to distribute Threshold monitoring to a separate server.', 'thold')),
		'thold_daemon_debug'                        => thold_settings_checkbox(__('Force Threshold Daemon Debug', 'thold'), __('Checking this box will enable Threshold Daemon debug when operating from SystemD or through the command line.  This change is dynamic and will take effect as soon as the next Threshold loop commences.', 'thold')),
		'thold_daemon_dead_notification'            => [
			'friendly_name' => __('Daemon Down Notification Frequency', 'thold'),
			'description'   => __('If the Thold Daemon is found to be down, send out an Email notification at this frequency.', 'thold'),
			'method'        => 'drop_array',
			'array'         => [
				'-1'    => __('Disabled', 'thold'),
				'600'   => __('Every %d Minutes', 10, 'thold'),
				'1200'  => __('Every %d Minutes', 20, 'thold'),
				'2400'  => __('Every %d Minutes', 40, 'thold'),
				'3600'  => __('Every %d Hour', 1, 'thold'),
				'7200'  => __('Every %d Hours', 2, 'thold')
			],
			'default' => 7200
		],
		'thold_max_concurrent_processes' => [
			'friendly_name' => __('Daemon Threads', 'thold'),
			'description'   => __('The number of daemon threads to be handled by the Threshold Daemon.', 'thold'),
			'method'        => 'drop_array',
			'array'         => [
				'1'  => __('1 Process', 'thold'),
				'2'  => __('%d Processes', 2, 'thold'),
				'3'  => __('%d Processes', 3, 'thold'),
				'4'  => __('%d Processes', 4, 'thold'),
				'5'  => __('%d Processes', 5, 'thold'),
				'6'  => __('%d Processes', 6, 'thold'),
				'7'  => __('%d Processes', 7, 'thold'),
				'8'  => __('%d Processes', 8, 'thold'),
				'9'  => __('%d Processes', 9, 'thold'),
				'10' => __('%d Processes', 10, 'thold')
			],
			'default' => read_config_option('concurrent_processes')
		],
		'logging_header'        => thold_settings_spacer(__('Logging', 'thold')),
		'thold_log_cacti'       => thold_settings_checkbox(__('Log Threshold Breaches', 'thold'), __('Enable logging of all Threshold failures to the Cacti Log.', 'thold')),
		'thold_show_datasource' => thold_settings_checkbox(__('Show Data Source in Log', 'thold'), __('Show the Data Source name in the Log if not present.', 'thold')),
		'thold_log_changes'     => thold_settings_checkbox(__('Log Threshold Changes', 'thold'), __('Enable logging of all Threshold changes to the Cacti Log.', 'thold')),
		'thold_log_debug'       => thold_settings_checkbox(__('Debug Log', 'thold'), __('Enable logging of debug messages with Threshold', 'thold')),
		'thold_log_storage'     => [
			'friendly_name' => __('Alert Log Retention', 'thold'),
			'description'   => __('Keep Threshold Logs for this number of days.', 'thold'),
			'method'        => 'drop_array',
			'default'       => '31',
			'array'         => $thold_log_retention
		],
		'thold_log_unknown_to_zero' => thold_settings_checkbox(__('Log action Consider Unknown Data as Zero', 'thold'), __('When \'Consider Unknown Data as Zero\' is enabled, log when it occurs', 'thold')),
		'syslog_header'             => thold_settings_spacer(__('Syslog Settings', 'thold')),
		'alert_syslog'              => [
			'friendly_name' => __('Syslog Enabled', 'thold'),
			'description'   => __('If checked, when creating a new Threshold, by default new Threshold events will be sent to your local syslog.  This setting is a preset.  Threshold settings dictate actual syslog control.', 'thold'),
			'method'        => 'checkbox'
		],
		'thold_syslog_priority' => [
			'friendly_name' => __('Default Priority/Level', 'thold'),
			'description'   => __('This is the default Priority/Level that Thold will use to send syslog messages.  This setting is a preset.  Threshold settings dictate actual syslog control.', 'thold'),
			'method'        => 'drop_array',
			'default'       => $default_priority,
			'array'         => $syslog_priority_array,
		],
		'thold_syslog_facility' => [
			'friendly_name' => __('Default Facility', 'thold'),
			'description'   => __('This is the default Facility that Thold will use to send syslog messages.  This setting is a preset.  Threshold settings dictate actual syslog control.', 'thold'),
			'method'        => 'drop_array',
			'default'       => $default_facility,
			'array'         => $syslog_facil_array,
		],
		'thold_alerting_header' => thold_settings_spacer(__('Alert Presets', 'thold')),
		'alert_exempt'          => [
			'friendly_name' => __('Weekend exemptions', 'thold'),
			'description'   => __('If this is checked, Thold will not run on weekends.', 'thold'),
			'method'        => 'checkbox',
		],
		'alert_trigger'          => thold_settings_textbox(__('Default Trigger Count', 'thold'), __('Default number of consecutive times the Data Source must be in breach of the Threshold for an Alert to be raised.', 'thold'), 4, 4, 1),
		'alert_repeat'           => thold_settings_textbox(__('Re-Alerting', 'thold'), __('Repeat Alert after specified number of poller cycles.', 'thold'), 4, 4, 12),
		'thold_baseline_header'  => thold_settings_spacer(__('Baseline Presets', 'thold')),
		'alert_bl_timerange_def' => [
			'friendly_name' => __('Baseline Time Range Default', 'thold'),
			'description'   => __('This is the default value used in creating Thresholds or templates.', 'thold'),
			'method'        => 'drop_array',
			'array'         => get_reference_types(),
			'size'          => 12,
			'max_length'    => 12,
			'default'       => 86400
		],
		'alert_bl_trigger'         => thold_settings_textbox(__('Baseline Trigger Count', 'thold'), __('Default number of consecutive times the Data Source must be in breach of the calculated Baseline Threshold for an Alert to be raised.', 'thold'), 4, 4, 2),
		'alert_bl_percent_def'     => thold_settings_textbox(__('Baseline Deviation Percentage', 'thold'), __('This is the default value used in creating Thresholds or templates.', 'thold'), 3, 3, 20),
		'thold_alerting_header3'   => thold_settings_spacer(__('SNMP Notification Options', 'thold')),
		'thold_alert_snmp'         => thold_settings_checkbox(__('SNMP Notifications', 'thold'), __('Threshold status messages (informs/traps) will be sent to SNMP notification receivers. This includes Alerts, Warnings and Restoration traps per default. Note: This feature requires the Cacti SNMPAgent plugin.', 'thold'), '0'),
		'thold_alert_snmp_warning' => [
			'friendly_name' => __('Disable Warning Notifications', 'thold'),
			'description'   => __('If this is checked, Threshold will not send a notification when a warning Threshold has been breached.', 'thold'),
			'method'        => 'checkbox'
		],
		'thold_alert_snmp_normal' => [
			'friendly_name' => __('Disable Restoration Notifications', 'thold'),
			'description'   => __('If this is checked, Threshold will not send a notification when the Threshold has returned to normal status.', 'thold'),
			'method'        => 'checkbox'
		],
		'thold_email_header'          => thold_settings_spacer(__('Emailing Options', 'thold')),
		'thold_email_prio'            => thold_settings_checkbox(__('Send Emails with Urgent Priority', 'thold'), __('Allows you to set Emails with urgent priority', 'thold')),
		'thold_send_text_only'        => thold_settings_checkbox(__('Send Alerts as Text', 'thold'), __('If checked, this will cause all Alerts to be sent as plain text Emails with no graph.  The default is HTML Emails with the graph embedded in the Email.', 'thold')),
		'thold_send_email_separately' => thold_settings_checkbox(__('Send Email separately for each address', 'thold'), __('If checked, this will cause all Emails to be sent separately for each address.', 'thold')),
		'thold_from_email'            => [
			'friendly_name' => __('From Email Address', 'thold'),
			'description'   => __('This is the Email address that the Threshold will appear from.', 'thold'),
			'method'        => 'textbox',
			'default'       => read_config_option('settings_from_email'),
			'max_length'    => 255,
		],
		'thold_from_name' => [
			'friendly_name' => __('From Name', 'thold'),
			'description'   => __('This is the actual name that the Threshold will appear from.', 'thold'),
			'method'        => 'textbox',
			'default'       => read_config_option('settings_from_name'),
			'max_length'    => 255,
		],
		'thold_device_header'       => thold_settings_spacer(__('Device Notification Options', 'thold')),
		'alert_deadnotify'          => thold_settings_checkbox(__('Enable Notifications', 'thold'), __('Enable Dead/Recovering host notification', 'thold'), 'on'),
		'alert_deadnotify_one_mail' => thold_settings_checkbox(__('Single Email Notification', 'thold'), __('Supported for Notification Lists and the Notification Queue only.  If there are Down Device Notifications in a single processing cycle.  Send only one Email to Notification List repipients for all Devices.', 'thold'), 'on'),
		'alert_deadnotify_subject'  => [
			'friendly_name' => __('Single Email Notification Subject', 'thold'),
			'description'   => __('This is the Email Subject to be used for all Single Email Notification Emails for both Up and Down Devices.', 'thold'),
			'method'        => 'textbox',
			'default'       => 'Thold Device Notification: Up/Down Devices Found',
			'size'          => 80,
			'max_length'    => 255,
		],
		'thold_notification_delay' => [
			'friendly_name' => __('Device Notification Delay Options', 'thold'),
			'description'   => __('Device Notification Delay Options', 'thold'),
			'method'        => 'hidden',
			// 'method' => 'spacer',
		],
		'alert_notification_pause' => [
			'friendly_name' => __('Notification Delay', 'thold'),
			'description'   => __('If a large influx of Down Device Notifications come in, Cacti can pause sending out those Notifications for a certain period of time to see if the issue is transient before sending them out.  Select the threshold Down Device Notifications before the Pause is Triggered.', 'thold'),
			'array'         => $notification_pause_values,
			'method'        => 'hidden',
			// 'method' => 'drop_multi',
			'default' => '-1'
		],
		'alert_notification_delay' => [
			'friendly_name' => __('Notification Delay', 'thold'),
			'description'   => __('If you choose to delay Notifications for a large Down Devices Notification inrush, how long are you willing to wait before allowing the notifications to be processed?', 'thold'),
			'array'         => $notification_delay_values,
			'method'        => 'hidden',
			// 'method' => 'drop_array',
			'default' => '-1'
		],
		'thold_device_email' => thold_settings_spacer(__('Device Notification Email Options', 'thold')),
		'alert_email'        => [
			'friendly_name' => __('Global Notification Email', 'thold'),
			'description'   => __('This is the Email Address that the Dead Device Notifications will be sent to if the Global Notification List is selected.', 'thold'),
			'method'        => 'textbox',
			'size'          => 80,
			'max_length'    => 255,
		],
		'thold_down_subject'   => thold_settings_textbox(__('Down Subject', 'thold'), __('This is the Email subject that will be used for Down Device Messages. There are several common replacement tags that may be used in include:<br>&#060HOSTNAME&#062 &#060DESCRIPTION&#062 &#060SITE&#062 &#060LOCATION&#062 &#060DOWN/UP&#062 &#060DOWNTIME&#062 (last state up duration in case down message) &#060NOTES&#062', 'thold'), 100, 255, __('Device Error: <DESCRIPTION> (<HOSTNAME>) is DOWN', 'thold')),
		'thold_down_text'      => thold_settings_textarea(__('Down Message', 'thold'), __('This is the message that will be displayed as the message body of all UP / Down Device Messages (1024 Char MAX).  HTML is allowed, but will be removed for text only Emails.  There are several common replacement tags that may be used in include:<br>&#060HOSTNAME&#062 &#060HOST_ID&#062 &#060DESCRIPTION&#062 &#060SITE&#062 &#060LOCATION&#062 &#060UPTIME&#062 &#060UPTIMETEXT&#062 &#060DOWNTIME&#062 (last state up duration in case down message) &#060TIME&#062 &#060DATE&#062 &#060DATE_RFC822&#062 &#060BREACHED_ITEMS&#062 &#060MESSAGE&#062 &#060SUBJECT&#062 &#060DOWN/UP&#062 &#060SNMP_HOSTNAME&#062 &#060SNMP_LOCATION&#062 &#060SNMP_CONTACT&#062 &#060SNMP_SYSTEM&#062 &#060LAST_FAIL&#062 &#060AVAILABILITY&#062 &#060TOT_POLL&#062 &#060FAIL_POLL&#062 &#060CUR_TIME&#062 &#060AVG_TIME&#062 &#060NOTES&#062', 'thold'), '7', __('System Error : <DESCRIPTION> (<HOSTNAME>) is <DOWN/UP><br><br>Site: <SITE><br>Location: <LOCATION><br>Reason: <MESSAGE><br>Average system response: <AVG_TIME> ms<br>System availability: <AVAILABILITY><br>Total Checks Since Clear: <TOT_POLL><br>Total Failed Checks: <FAIL_POLL><br>Last Date Checked DOWN : <LAST_FAIL><br>Device Previously UP for: <DOWNTIME><br>NOTES: <NOTES><br>Device NOTES: <DNOTES>', 'thold')),
		'thold_up_subject'     => thold_settings_textbox(__('Recovering Subject', 'thold'), __('This is the Email subject that will be used for Recovering Device Messages. There are several common replacement tags that may be used in include:<br>&#060HOSTNAME&#062 &#060DESCRIPTION&#062 &#060SITE&#062 &#060LOCATION&#062 &#060DOWN/UP&#062 &#060DOWNTIME&#062 &#060NOTES&#062', 'thold'), 100, 255, __('Device Notice: <DESCRIPTION> (<HOSTNAME>) returned from DOWN state', 'thold')),
		'thold_up_text'        => thold_settings_textarea(__('Recovering Message', 'thold'), __('This is the message that will be displayed as the message body of all UP / Down Device Messages (1024 Char MAX).  HTML is allowed, but will be removed for text only Emails.  There are several common replacement tags that may be used in include:<br>&#060HOSTNAME&#062 &#060HOST_ID&#062 &#060DESCRIPTION&#062 &#060SITE&#062 &#060LOCATION&#062 &#060UPTIME&#062 &#060UPTIMETEXT&#062 &#060DOWNTIME&#062 &#060TIME&#062 &#060DATE&#062 &#060DATE_RFC822&#062 &#060BREACHED_ITEMS&#062  &#060MESSAGE&#062 &#060SUBJECT&#062 &#060DOWN/UP&#062 &#060SNMP_HOSTNAME&#062 &#060SNMP_LOCATION&#062 &#060SNMP_CONTACT&#062 &#060SNMP_SYSTEM&#062 &#060LAST_FAIL&#062 &#060AVAILABILITY&#062 &#060TOT_POLL&#062 &#060FAIL_POLL&#062 &#060CUR_TIME&#062 &#060AVG_TIME&#062 &#060NOTES&#062', 'thold'), '7', __('<br>System <DESCRIPTION> (<HOSTNAME>) status: <DOWN/UP><br><br>Site: <SITE><br>Location: <LOCATION><br>Current ping response: <CUR_TIME> ms<br>Average system response: <AVG_TIME> ms<br>System availability: <AVAILABILITY><br>Total Checks Since Clear: <TOT_POLL><br>Total Failed Checks: <FAIL_POLL><br>Last Date Checked UP: <LAST_FAIL><br>Device Previously DOWN for: <DOWNTIME><br><br>Snmp Info:<br>Name - <SNMP_HOSTNAME><br>Location - <SNMP_LOCATION><br>Uptime - <UPTIMETEXT> (<UPTIME> ms)<br>System - <SNMP_SYSTEM><br><br>NOTE: <NOTES><br>Device Notes: <DNOTES>', 'thold')),
		'thold_device_command' => [
			'friendly_name' => __('Status Change Command', 'thold'),
			'description'   => __('When a Device changes state from a Cacti perspective (UP to DOWN or DOWN to RECOVERING/UP), run the following command.  This command must NOT include command line arguments.  However, the following variables can be pulled from the environment of the script:<br>&#060THOLD_HOSTNAME&#062 &#060THOLD_SITE&#062 &#060THOLD_LOCATION&#062 &#060THOLD_HOST_ID&#062 &#060THOLD_DESCRIPTION&#062 &#060THOLD_UPTIME&#062 &#060THOLD_UPTIMETEXT&#062 &#060THOLD_DOWNTIME&#062 &#060THOLD_TIME&#062 &#060THOLD_DATE&#062 &#060THOLD_DATE_RFC822&#062 &#060THOLD_BREACHED_ITEMS&#062 &#060THOLD_MESSAGE&#062 &#060THOLD_SUBJECT&#062 &#060THOLD_DOWNUP&#062 &#060THOLD_SNMP_HOSTNAME&#062 &#060THOLD_SNMP_LOCATION&#062 &#060THOLD_SNMP_CONTACT&#062 &#060THOLD_SNMP_SYSTEM&#062 &#060THOLD_LAST_FAIL&#062 &#060THOLD_AVAILABILITY&#062 &#060THOLD_TOT_POLL&#062 &#060THOLD_FAIL_POLL&#062 &#060THOLD_CUR_TIME&#062 &#060THOLD_AVG_TIME&#062 &#060THOLD_NOTES&#062', 'thold'),
			'method'        => 'filepath',
			'file_type'     => 'binary',
			'size'          => '100',
			'max_length'    => '100',
			'default'       => ''
		],
		'thold_notify_header' => thold_settings_spacer(__('Alert/Warning Message Defaults', 'thold')),
		'thold_alert_text'    => thold_settings_textarea(__('Threshold Alert Message', 'thold'), __('This is the message that will be displayed at the top of all Threshold Alerts (1024 Char MAX).  HTML is allowed, but will be removed for text only Emails.  There are several common replacement tags that may be used in include:<br>&#060DESCRIPTION&#062 &#060HOSTNAME&#062 &#060HOST_ID&#062 &#060SITE&#062 &#060LOCATION&#062 &#060TIME&#062 &#060DATE&#062 &#060DATE_RFC822&#062 &#060BREACHED_ITEMS&#062  &#060URL&#062 &#060GRAPHID&#062 &#060THOLD_ID&#062 &#060CURRENTVALUE&#062 &#060THRESHOLDNAME&#062  &#060DSNAME&#062 &#060SUBJECT&#062 &#060GRAPH&#062 &#60NOTES&#62 &#060DNOTES&#062', 'thold'), '5', __('An Alert has been issued that requires your attention. <br><br><strong>Device</strong>: <DESCRIPTION> (<HOSTNAME>)<br><strong>URL</strong>: <URL><br><strong>Message</strong>: <SUBJECT><br><br><GRAPH>', 'thold')),
		'thold_warning_text'  => thold_settings_textarea(__('Threshold Warning Message', 'thold'), __('This is the message that will be displayed at the top of all Threshold warnings (1024 Char MAX).  HTML is allowed, but will be removed for text only Emails.  There are several common replacement tags that may be used in include:<br>&#060DESCRIPTION&#062 &#060HOSTNAME&#062 &#060HOST_ID&#062 &#060SITE&#062 &#060LOCATION&#062 &#060TIME&#062 &#060DATE&#062 &#060DATE_RFC822&#062 &#060BREACHED_ITEMS&#062  &#060URL&#062 &#060GRAPHID&#062 &#060THOLD_ID&#062 &#060CURRENTVALUE&#062 &#060THRESHOLDNAME&#062  &#060DSNAME&#062 &#060SUBJECT&#062 &#060GRAPH&#062 &#60NOTES&#62 &#060DNOTES&#062', 'thold'), '5', __('A Warning has been issued that requires your attention. <br><br><strong>Device</strong>: <DESCRIPTION> (<HOSTNAME>)<br><strong>URL</strong>: <URL><br><strong>Message</strong>: <SUBJECT><br><br><GRAPH>', 'thold')),
		'thold_restoral_text' => thold_settings_textarea(__('Threshold Restoral Message', 'thold'), __('This is the message that will be displayed at the top of all Threshold restoral notifications (1024 Chars MAX).  HTML is allowed, but will be removed for text only Emails.  There are several common replacement tags that may be used in include:<br>&#060DESCRIPTION&#062 &#060HOSTNAME&#062 &#060HOST_ID&#062 &#060SITE&#062 &#060LOCATION&#062 &#060TIME&#062 &#060DATE&#062 &#060DATE_RFC822&#062 &#060BREACHED_ITEMS&#062  &#060URL&#062 &#060GRAPHID&#062 &#060THOLD_ID&#062 &#060CURRENTVALUE&#062 &#060THRESHOLDNAME&#062  &#060DSNAME&#062 &#060SUBJECT&#062 &#060GRAPH&#062 &#60NOTES&#62 &#060DNOTES&#062', 'thold'), '5', __('A Threshold has returned to normal status. <br><br><strong>Device</strong>: <DESCRIPTION> (<HOSTNAME>)<br><strong>URL</strong>: <URL><br><strong>Message</strong>: <SUBJECT><br><br><GRAPH>', 'thold')),
	];

	if (isset($temp)) {
		$settings['alerts'] = array_merge($settings['alerts'], $temp);
	}
}

/**
 * Builds a section header field for the Alerting/Thold settings tab.
 *
 * @param string $title The translated section title.
 *
 * @return array The settings field definition.
 */
function thold_settings_spacer($title) {
	return [
		'friendly_name' => $title,
		'method'        => 'spacer',
	];
}

/**
 * Builds a checkbox field for the Alerting/Thold settings tab.
 *
 * @param string $title       The translated field name.
 * @param string $description The translated field description.
 * @param string $default     The default value ('' for unchecked).
 *
 * @return array The settings field definition.
 */
function thold_settings_checkbox($title, $description, $default = '') {
	return [
		'friendly_name' => $title,
		'description'   => $description,
		'method'        => 'checkbox',
		'default'       => $default
	];
}

/**
 * Builds a sized textbox field for the Alerting/Thold settings tab.
 *
 * @param string     $title       The translated field name.
 * @param string     $description The translated field description.
 * @param int        $size        The visible width of the textbox.
 * @param int        $max_length  The maximum input length.
 * @param int|string $default     The default value.
 *
 * @return array The settings field definition.
 */
function thold_settings_textbox($title, $description, $size, $max_length, $default) {
	return [
		'friendly_name' => $title,
		'description'   => $description,
		'method'        => 'textbox',
		'size'          => $size,
		'max_length'    => $max_length,
		'default'       => $default
	];
}

/**
 * Builds a notification message textarea field for the Alerting/Thold
 * settings tab.
 *
 * @param string $title       The translated field name.
 * @param string $description The translated field description.
 * @param string $rows        The number of visible text rows.
 * @param string $default     The translated default message.
 *
 * @return array The settings field definition.
 */
function thold_settings_textarea($title, $description, $rows, $default) {
	return [
		'friendly_name' => $title,
		'description'   => $description,
		'method'        => 'textarea',
		'class'         => 'textAreaNotes',
		'textarea_rows' => $rows,
		'textarea_cols' => '80',
		'default'       => $default
	];
}
