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

$thold_log_retention = [
	'-1'  => __('Indefinitely', 'thold'),
	'31'  => __('%d Month', 1, 'thold'),
	'62'  => __('%d Months', 2, 'thold'),
	'93'  => __('%d Months', 3, 'thold'),
	'124' => __('%d Months', 4, 'thold'),
	'186' => __('%d Months', 6, 'thold'),
	'365' => __('%d Year', 1, 'thold')
];

$thold_timespans = [
	3600      => __('From %d Hour Ago', 1, 'thold'),
	7200      => __('From %d Hours Ago', 2, 'thold'),
	14400     => __('From %d Hours Ago', 4, 'thold'),
	21600     => __('From %d Hours Ago', 6, 'thold'),
	43200     => __('From %d Hours Ago', 12, 'thold'),
	86400     => __('From %d Day Ago', 1, 'thold'),
	172800    => __('From %d Days Ago', 2, 'thold'),
	345600    => __('From %d Days Ago', 4, 'thold'),
	604800    => __('From %d Week Ago', 1, 'thold'),
	1209600   => __('From %d Weeks Ago', 2, 'thold'),
	1814400   => __('From %d Weeks Ago', 3, 'thold'),
	2618784   => __('From %d Month Ago', 1, 'thold'),
	5237568   => __('From %d Months Ago', 2, 'thold'),
	7856352   => __('From %d Months Ago', 3, 'thold'),
	10475136  => __('From %d Months Ago', 4, 'thold'),
	15712704  => __('From %d Months Ago', 6, 'thold'),
	31536000  => __('From %d Year Ago', 1, 'thold'),
	63072000  => __('From %d Years Ago', 2, 'thold')
];

$thold_host_states = [
	HOST_DOWN => [
		'display' => __('Down', 'thold'),
		'class'   => 'deviceDownFull'
	],
	HOST_ERROR => [
		'display' => __('Error', 'thold'),
		'class'   => 'deviceErrorFull'
	],
	HOST_RECOVERING => [
		'display' => __('Recovering', 'thold'),
		'class'   => 'deviceRecoveringFull'
	],
	HOST_UP => [
		'display' => __('Up', 'thold'),
		'class'   => 'deviceUpFull'
	],
	HOST_UNKNOWN => [
		'display' => __('Unknown', 'thold'),
		'class'   => 'deviceUnknownFull'
	],
	'disabled' => [
		'display' => __('Disabled', 'thold'),
		'class'   => 'deviceDisabledFull'
	],
	'notmon' => [
		'display' => __('Not Monitored', 'thold'),
		'class'   => 'deviceNotMonFull'
	]
];

$thold_log_states = [
	'4' => [
		'index'         => 'alarm',
		'display'       => __('Notify - Alert', 'thold'),
		'display_short' => __('Alert', 'thold'),
		'class'         => 'tholdAlertNotify'
	],
	'7' => [
		'index'         => 'alarm',
		'display'       => __('Notify - Alert2Warning', 'thold'),
		'display_short' => __('Alert2Warn', 'thold'),
		'class'         => 'tholdAlert2Warn'
	],
	'3' => [
		'index'         => 'warning',
		'display'       => __('Notify - Warning', 'thold'),
		'display_short' => __('Warning', 'thold'),
		'class'         => 'tholdWarningNotify'
	],
	'2' => [
		'index'         => 'retrigger',
		'display'       => __('Notify - Re-Trigger', 'thold'),
		'display_short' => __('Re-Trigger', 'thold'),
		'class'         => 'tholdReTriggerEvent'
	],
	'5' => [
		'index'         => 'restoral',
		'display'       => __('Notify - Restoral', 'thold'),
		'display_short' => __('Restoral', 'thold'),
		'class'         => 'tholdRestoralNotify'
	],
	'1' => [
		'index'         => 'trigger',
		'display'       => __('Event - Alert Trigger', 'thold'),
		'display_short' => __('Alert Event', 'thold'),
		'class'         => 'tholdTriggerEvent'
	],
	'6' => [
		'index'         => 'restoral',
		'display'       => __('Event - Warning Trigger', 'thold'),
		'display_short' => __('Warning Event', 'thold'),
		'class'         => 'tholdWarnTrigger'
	],
	'0' => [
		'index'         => 'restore',
		'display'       => __('Event - Restoral', 'thold'),
		'display_short' => __('Restoral Event', 'thold'),
		'class'         => 'tholdRestoralEvent'
	],
	'99' => [
		'index'         => 'acknowledgment',
		'display'       => __('Event - Acknowledge', 'thold'),
		'display_short' => __('Acknowledge Event', 'thold'),
		'class'         => 'tholdAcknowledgment'
	]
];

$thold_status_list = [
	'0' => [
		'index'   => 'restore',
		'display' => __('Restore', 'thold'),
		'class'   => 'tholdRestore'
	],
	'1' => [
		'index'   => 'trigger',
		'display' => __('Alert Trigger', 'thold'),
		'class'   => 'tholdAlertTrigger'
	],
	'2' => [
		'index'   => 'retrigger',
		'display' => __('Re-Trigger', 'thold'),
		'class'   => 'tholdReTrigger'
	],
	'3' => [
		'index'   => 'warning',
		'display' => __('Warning', 'thold'),
		'class'   => 'tholdWarning'
	],
	'4' => [
		'index'   => 'alarm',
		'display' => __('Alert', 'thold'),
		'class'   => 'tholdAlert'
	],
	'5' => [
		'index'   => 'restoral',
		'display' => __('Restoral', 'thold'),
		'class'   => 'tholdRestoral'
	],
	'6' => [
		'index'   => 'wtrigger',
		'display' => __('Warn Trigger', 'thold'),
		'class'   => 'tholdWarnTrigger'
	],
	'7' => [
		'index'   => 'alarmwarn',
		'display' => __('Alert-Warn', 'thold'),
		'class'   => 'tholdAlert2Warn'
	],
	'8' => [
		'index'   => 'acknowledgment',
		'display' => __('Acknowledgment', 'thold'),
		'class'   => 'tholdAcknowledgment'
	]
];

$thold_states = [
	'red' => [
		'class'   => 'tholdAlert',
		'display' => __('Alert', 'thold')
	],
	'orange' => [
		'class'   => 'tholdBaseAlert',
		'display' => __('Baseline Alert', 'thold')
	],
	'warning' => [
		'class'   => 'tholdWarning',
		'display' => __('Warning', 'thold')
	],
	'yellow' => [
		'class'   => 'tholdNotice',
		'display' => __('Notice', 'thold')
	],
	'green' => [
		'class'   => 'tholdOk',
		'display' => __('Ok', 'thold')
	],
	'recovered' => [
		'class'   => 'tholdRecovered',
		'display' => __('Recovered', 'thold')
	],
	'purple' => [
		'class'   => 'tholdAcknowledgment',
		'display' => __('Acknowledgment', 'thold')
	],
	'grey' => [
		'class'   => 'tholdDisabled',
		'display' => __('Disabled', 'thold')
	]
];

global $config;

if ($config['cacti_server_os'] == 'unix') {
	$syslog_facil_array = [
		LOG_AUTH     => 'Auth',
		LOG_AUTHPRIV => 'Auth Private',
		LOG_CRON     => 'Cron',
		LOG_DAEMON   => 'Daemon',
		LOG_KERN     => 'Kernel',
		LOG_LOCAL0   => 'Local 0',
		LOG_LOCAL1   => 'Local 1',
		LOG_LOCAL2   => 'Local 2',
		LOG_LOCAL3   => 'Local 3',
		LOG_LOCAL4   => 'Local 4',
		LOG_LOCAL5   => 'Local 5',
		LOG_LOCAL6   => 'Local 6',
		LOG_LOCAL7   => 'Local 7',
		LOG_SYSLOG   => 'Syslog',
		LOG_USER     => 'User',
	];

	$default_facility = LOG_DAEMON;

	$syslog_priority_array = [
		LOG_EMERG   => __('Emergency', 'thold'),
		LOG_ALERT   => __('Alert', 'thold'),
		LOG_CRIT    => __('Critical', 'thold'),
		LOG_ERR     => __('Error', 'thold'),
		LOG_WARNING => __('Warning', 'thold'),
		LOG_NOTICE  => __('Notice', 'thold'),
		LOG_INFO    => __('Info', 'thold'),
		LOG_DEBUG   => __('Debug', 'thold')
	];

	$default_priority = LOG_WARNING;
} else {
	$syslog_facil_array = [
		LOG_USER => 'User'
	];

	$default_facility = LOG_USER;

	$syslog_priority_array = [
		LOG_ERR     => __('Error', 'thold'),
		LOG_INFO    => __('Info', 'thold'),
	];

	$default_priority = LOG_WARNING;
}

if (!isset($step)) {
	$step = read_config_option('poller_interval');
}

switch($step) {
	case '10':
	case '20':
	case '30':
	case '60':
		if ($step == 10) {
			$factor = 6;
		} elseif ($step == 20) {
			$factor = 3;
		} elseif ($step == 30) {
			$factor = 2;
		} else {
			$factor = 1;
		}

		$repeatarray = [
			0               => __('Never', 'thold'),
			1 * $factor     => __('Every Minute', 'thold'),
			2 * $factor     => __('Every %d Minutes', 2, 'thold'),
			3 * $factor     => __('Every %d Minutes', 3, 'thold'),
			4 * $factor     => __('Every %d Minutes', 4, 'thold'),
			5 * $factor     => __('Every %d Minutes', 5, 'thold'),
			10 * $factor    => __('Every %d Minutes', 10, 'thold'),
			15 * $factor    => __('Every %d Minutes', 15, 'thold'),
			20 * $factor    => __('Every %d Minutes', 20, 'thold'),
			30 * $factor    => __('Every %d Minutes', 30, 'thold'),
			45 * $factor    => __('Every %d Minutes', 45, 'thold'),
			60 * $factor    => __('Every Hour', 'thold'),
			120 * $factor   => __('Every %d Hours', 2, 'thold'),
			180 * $factor   => __('Every %d Hours', 3, 'thold'),
			240 * $factor   => __('Every %d Hours', 4, 'thold'),
			360 * $factor   => __('Every %d Hours', 6, 'thold'),
			480 * $factor   => __('Every %d Hours', 8, 'thold'),
			720 * $factor   => __('Every %d Hours', 12, 'thold'),
			1440 * $factor  => __('Every Day', 'thold'),
			2880 * $factor  => __('Every %d Days', 2, 'thold'),
			10080 * $factor => __('Every Week', 'thold'),
			20160 * $factor => __('Every %d Weeks', 2, 'thold'),
			43200 * $factor => __('Every Month', 'thold')
		];

		$alertarray  = [
			1 * $factor     => __('%d Minute', 1, 'thold'),
			2 * $factor     => __('%d Minutes', 2, 'thold'),
			3 * $factor     => __('%d Minutes', 3, 'thold'),
			4 * $factor     => __('%d Minutes', 4, 'thold'),
			5 * $factor     => __('%d Minutes', 5, 'thold'),
			10 * $factor    => __('%d Minutes', 10, 'thold'),
			15 * $factor    => __('%d Minutes', 15, 'thold'),
			20 * $factor    => __('%d Minutes', 20, 'thold'),
			30 * $factor    => __('%d Minutes', 30, 'thold'),
			45 * $factor    => __('%d Minutes', 45, 'thold'),
			60 * $factor    => __('%d Hour', 1, 'thold'),
			120 * $factor   => __('%d Hours', 2, 'thold'),
			180 * $factor   => __('%d Hours', 3, 'thold'),
			240 * $factor   => __('%d Hours', 4, 'thold'),
			360 * $factor   => __('%d Hours', 6, 'thold'),
			480 * $factor   => __('%d Hours', 8, 'thold'),
			720 * $factor   => __('%d Hours', 12, 'thold'),
			1440 * $factor  => __('%d Day', 1, 'thold'),
			2880 * $factor  => __('%d Days', 2, 'thold'),
			10080 * $factor => __('%d Week', 1, 'thold'),
			20160 * $factor => __('%d Weeks', 2, 'thold'),
			43200 * $factor => __('%d Month', 1, 'thold')
		];

		$timearray   = [
			1 * $factor     => __('%d Minute', 1, 'thold'),
			2 * $factor     => __('%d Minutes', 2, 'thold'),
			3 * $factor     => __('%d Minutes', 3, 'thold'),
			4 * $factor     => __('%d Minutes', 4, 'thold'),
			5 * $factor     => __('%d Minutes', 5, 'thold'),
			6 * $factor     => __('%d Minutes', 6, 'thold'),
			7 * $factor     => __('%d Minutes', 7, 'thold'),
			8 * $factor     => __('%d Minutes', 8, 'thold'),
			9 * $factor     => __('%d Minutes', 9, 'thold'),
			10 * $factor    => __('%d Minutes', 10, 'thold'),
			12 * $factor    => __('%d Minutes', 12, 'thold'),
			15 * $factor    => __('%d Minutes', 15, 'thold'),
			20 * $factor    => __('%d Minutes', 20, 'thold'),
			24 * $factor    => __('%d Minutes', 24, 'thold'),
			30 * $factor    => __('%d Minutes', 30, 'thold'),
			45 * $factor    => __('%d Minutes', 45, 'thold'),
			60 * $factor    => __('%d Hour', 1, 'thold'),
			120 * $factor   => __('%d Hours', 2, 'thold'),
			180 * $factor   => __('%d Hours', 3, 'thold'),
			240 * $factor   => __('%d Hours', 4, 'thold'),
			288 * $factor   => __('%0.1f Hours', 4.8, 'thold'),
			360 * $factor   => __('%d Hours', 6, 'thold'),
			480 * $factor   => __('%d Hours', 8, 'thold'),
			720 * $factor   => __('%d Hours', 12, 'thold'),
			1440 * $factor  => __('%d Day', 1, 'thold'),
			2880 * $factor  => __('%d Days', 2, 'thold'),
			10080 * $factor => __('%d Week', 1, 'thold'),
			20160 * $factor => __('%d Weeks', 2, 'thold'),
			43200 * $factor => __('%d Month', 1, 'thold')
		];

		break;
	case '300':
		$repeatarray = [
			0    => __('Never', 'thold'),
			1    => __('Every %d Minutes', 5, 'thold'),
			2    => __('Every %d Minutes', 10, 'thold'),
			3    => __('Every %d Minutes', 15, 'thold'),
			4    => __('Every %d Minutes', 20, 'thold'),
			6    => __('Every %d Minutes', 30, 'thold'),
			8    => __('Every %d Minutes', 40, 'thold'),
			12   => __('Every Hour', 'thold'),
			24   => __('Every %d Hours', 2, 'thold'),
			36   => __('Every %d Hours', 3, 'thold'),
			48   => __('Every %d Hours', 4, 'thold'),
			72   => __('Every %d Hours', 6, 'thold'),
			96   => __('Every %d Hours', 8, 'thold'),
			144  => __('Every %d Hours', 12, 'thold'),
			288  => __('Every Day', 'thold'),
			576  => __('Every %d Days', 2, 'thold'),
			2016 => __('Every Week', 'thold'),
			4032 => __('Every %d Weeks', 2, 'thold'),
			8640 => __('Every Month', 'thold')
		];

		$alertarray  = [
			1    => __('%d Minutes', 5, 'thold'),
			2    => __('%d Minutes', 10, 'thold'),
			3    => __('%d Minutes', 15, 'thold'),
			4    => __('%d Minutes', 20, 'thold'),
			6    => __('%d Minutes', 30, 'thold'),
			8    => __('%d Minutes', 40, 'thold'),
			12   => __('%d Hour', 1, 'thold'),
			24   => __('%d Hours', 2, 'thold'),
			36   => __('%d Hours', 3, 'thold'),
			48   => __('%d Hours', 4, 'thold'),
			72   => __('%d Hours', 6, 'thold'),
			96   => __('%d Hours', 8, 'thold'),
			144  => __('%d Hours', 12, 'thold'),
			288  => __('%d Day', 1, 'thold'),
			576  => __('%d Days', 2, 'thold'),
			2016 => __('%d Week', 1, 'thold'),
			4032 => __('%d Weeks', 2, 'thold'),
			8640 => __('%d Month', 1, 'thold')
		];

		$timearray   = [
			1    => __('%d Minutes', 5, 'thold'),
			2    => __('%d Minutes', 10, 'thold'),
			3    => __('%d Minutes', 15, 'thold'),
			4    => __('%d Minutes', 20, 'thold'),
			6    => __('%d Minutes', 30, 'thold'),
			8    => __('%d Minutes', 40, 'thold'),
			12   => __('%d Hour', 1, 'thold'),
			24   => __('%d Hours', 2, 'thold'),
			36   => __('%d Hours', 3, 'thold'),
			48   => __('%d Hours', 4, 'thold'),
			72   => __('%d Hours', 6, 'thold'),
			96   => __('%d Hours', 8, 'thold'),
			144  => __('%d Hours', 12, 'thold'),
			288  => __('%d Day', 1, 'thold'),
			576  => __('%d Days', 2, 'thold'),
			2016 => __('%d Week', 1, 'thold'),
			4032 => __('%d Weeks', 2, 'thold'),
			8640 => __('%d Month', 1, 'thold')
		];

		break;
	default:
		$repeatarray = [
			0    => __('Never', 'thold'),
			1    => __('Every Polling', 'thold'),
			2    => __('Every %d Pollings', 2, 'thold'),
			3    => __('Every %d Pollings', 3, 'thold'),
			4    => __('Every %d Pollings', 4, 'thold'),
			6    => __('Every %d Pollings', 6, 'thold'),
			8    => __('Every %d Pollings', 8, 'thold'),
			12   => __('Every %d Pollings', 12, 'thold'),
			24   => __('Every %d Pollings', 24, 'thold'),
			36   => __('Every %d Pollings', 36, 'thold'),
			48   => __('Every %d Pollings', 48, 'thold'),
			72   => __('Every %d Pollings', 72, 'thold'),
			96   => __('Every %d Pollings', 96, 'thold'),
			144  => __('Every %d Pollings', 144, 'thold'),
			288  => __('Every %d Pollings', 288, 'thold'),
			576  => __('Every %d Pollings', 576, 'thold'),
			2016 => __('Every %d Pollings', 2016, 'thold')
		];

		$alertarray  = [
			1    => __('%d Polling', 1, 'thold'),
			2    => __('%d Pollings', 2, 'thold'),
			3    => __('%d Pollings', 3, 'thold'),
			4    => __('%d Pollings', 4, 'thold'),
			6    => __('%d Pollings', 6, 'thold'),
			8    => __('%d Pollings', 8, 'thold'),
			12   => __('%d Pollings', 12, 'thold'),
			24   => __('%d Pollings', 24, 'thold'),
			36   => __('%d Pollings', 36, 'thold'),
			48   => __('%d Pollings', 48, 'thold'),
			72   => __('%d Pollings', 72, 'thold'),
			96   => __('%d Pollings', 96, 'thold'),
			144  => __('%d Pollings', 144, 'thold'),
			288  => __('%d Pollings', 288, 'thold'),
			576  => __('%d Pollings', 576, 'thold'),
			2016 => __('%d Pollings', 2016, 'thold')
		];

		$timearray   = [
			1    => __('%d Polling', 1, 'thold'),
			2    => __('%d Pollings', 2, 'thold'),
			3    => __('%d Pollings', 3, 'thold'),
			4    => __('%d Pollings', 4, 'thold'),
			6    => __('%d Pollings', 6, 'thold'),
			8    => __('%d Pollings', 8, 'thold'),
			12   => __('%d Pollings', 12, 'thold'),
			24   => __('%d Pollings', 24, 'thold'),
			36   => __('%d Pollings', 36, 'thold'),
			48   => __('%d Pollings', 48, 'thold'),
			72   => __('%d Pollings', 72, 'thold'),
			96   => __('%d Pollings', 96, 'thold'),
			144  => __('%d Pollings', 144, 'thold'),
			288  => __('%d Pollings', 288, 'thold'),
			576  => __('%d Pollings', 576, 'thold'),
			2016 => __('%d Pollings', 2016, 'thold')
		];

		break;
}

$thold_types =  [
	0 => __('High / Low', 'thold'),
	1 => __('Baseline Deviation', 'thold'),
	2 => __('Time Based', 'thold')
];

$bl_types = [
	0 => __('%% Deviation Min/Max [TIP]', 'thold'),
	1 => __('%% Deviation CF [TIP]', 'thold'),
	2 => __('Absolute Val Min/Max [TIP]', 'thold'),
	3 => __('Absolute Val of CF [TIP]', 'thold'),
	4 => __('%% Deviation Avg [AOT]', 'thold'),
	5 => __('%% Deviation Avg of CF [AOT]', 'thold'),
	6 => __('Absolute Val Avg [AOT]', 'thold'),
	7 => __('Absolute Val Avg of CF [AOT]', 'thold'),
];

$data_types =  [
	0 => __('Exact Value', 'thold'),
	1 => __('CDEF', 'thold'),
	2 => __('Percentage', 'thold'),
	3 => __('RPN Expression', 'thold'),
	4 => __('Upper + Lower bytes', 'thold'),
];

$thold_actions = [
	6 => __('Acknowledge', 'thold'),
	8 => __('Suspend Notifications', 'thold'),
	7 => __('Resume Notifications', 'thold'),
	1 => __('Delete', 'thold'),
	2 => __('Enable', 'thold'),
	3 => __('Disable', 'thold'),
	4 => __('Reapply Suggested Names', 'thold'),
	5 => __('Propagate Template', 'thold'),
];

$thold_template_actions = [
	1 => __('Export', 'thold'),
	2 => __('Delete', 'thold'),
	4 => __('Enable', 'thold'),
	5 => __('Disable', 'thold'),
	3 => __('Reapply Suggested Names', 'thold')
];

$thold_notification_topics = [
	'thold_mail'       => __('Threshold Mail', 'thold'),
	'thold_dhost_mail' => __('Down Host Mail', 'thold'),
	'thold_uhost_mail' => __('Up Host Mail', 'thold'),
	'thold_cmd'        => __('Threshold Cmd', 'thold'),
	'thold_dhost_cmd'  => __('Down Host Cmd', 'thold'),
	'thold_uhost_cmd'  => __('Up Host Cmd', 'thold')
];

$thold_units_convert_array = [
	'thold_hi',
	'thold_low',
	'time_hi',
	'time_low',
	'thold_warning_hi',
	'thold_warning_low',
	'time_warning_hi',
	'time_warning_low',
	'bl_pct_down',
	'bl_pct_up'
];

$thold_decimal_digits = [
	-1 => __('Auto', 'thold'),
	0  => __('0 Digits', 'thold'),
	1  => __('1 Digit', 'thold'),
	2  => __('%d Digits', 2, 'thold'),
	3  => __('%d Digits', 3, 'thold'),
	4  => __('%d Digits', 4, 'thold'),
	5  => __('%d Digits', 5, 'thold'),
	6  => __('%d Digits', 6, 'thold'),
	7  => __('%d Digits', 7, 'thold'),
	8  => __('%d Digits', 8, 'thold'),
	9  => __('%d Digits', 9, 'thold'),
	10 => __('%d Digits', 10, 'thold'),
];

/**
 * Notification Pause Settings come in three varieties
 *
 * 1 - Global number of notifications
 * 2 - X% from a Site
 * 3 - X% globally
 *
 */
$devices_down     = [10, 30, 50, 100, 1000, 2000, 3000];
$percentiles_down = [10, 20, 30, 40, 50];

$notification_pause_values[-1] = __('Disabled', 'thold');

foreach ($devices_down as $d) {
	$notification_pause_values["$d|eg"] = __('> %d Devices', $d, 'thold');
}

foreach ($percentiles_down as $p) {
	$notification_pause_values["$p|peg"] = __('> %d %% of Devices Globally', $p, 'thold');
}

foreach ($devices_down as $d) {
	$notification_pause_values["$d|es"] = __('> %d Devices in a Site', $d, 'thold');
}

foreach ($percentiles_down as $p) {
	$notification_pause_values["$p|pes"] = __('> %d %% of Devices in a Site', $p, 'thold');
}

$notification_delay_values = [
	5  => __('%d Minutes', '5', 'thold'),
	10 => __('%d Minutes', '10', 'thold'),
	15 => __('%d Minutes', '15', 'thold'),
	20 => __('%d Minutes', '20', 'thold')
];
