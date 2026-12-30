<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * The Device Down Command receives the previous up-time in THOLD_DOWNTIME.
 *
 * The down branch of thold_update_host_status() exported an undefined
 * variable there, so the command always saw an empty value and the poller
 * logged an undefined-variable warning for every down device.
 */

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/polling.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

it('down command environment carries the previous state duration', function () {
		CactiStubs::$configOptions['alert_deadnotify']         = 'on';
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
		CactiStubs::$configOptions['thold_device_command']     = '/nonexistent/thold-device-down';

		// The failed-host rebuild at the end of the pass is not under test.
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id, status, hostname', []);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'status_event_count', [[
			'id'                 => 77,
			'hostname'           => 'dev77',
			'status'             => HOST_DOWN,
			'description'        => 'Device 77',
			'site_id'            => 0,
			'location'           => '',
			'notes'              => '',
			'status_fail_date'   => '2026-01-02 03:04:05',
			'status_rec_date'    => '2026-01-01 00:00:00',
			'status_last_error'  => 'timeout',
			'availability'       => 99.5,
			'cur_time'           => 1.5,
			'avg_time'           => 1.25,
			'total_polls'        => 10,
			'failed_polls'       => 1,
			'thold_send_email'   => '0',
			'thold_host_email'   => 0,
			'snmp_sysName'       => '',
			'snmp_sysLocation'   => '',
			'snmp_sysContact'    => '',
		]]);
		// One day, two hours and three minutes between recovery and failure.
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'unix_timestamp(status_rec_date)', 86400 + 7200 + 180);

		ob_start();

		try {
			thold_update_host_status();
		} finally {
			ob_end_clean();
		}

		// thold_putenv() hands back everything it has queued so far.
		$downtime = array_values(array_filter(thold_putenv('THOLD_PROBE=1'), static function ($pair) {
			return strpos($pair, 'THOLD_DOWNTIME=') === 0;
		}));

		expect(end($downtime))->toBe('THOLD_DOWNTIME=1d 2h 3m');
	
});

it('text from a device reaches the device command unchanged', function (string $queue) {
		$text    = 'It\'s "5" $(printf no) `printf no` $HOME \\ * ; | %PATH%';
		$command = tempnam(sys_get_temp_dir(), 'thold_down_cmd_');
		$output  = $command . '.txt';

		file_put_contents($command, "#!/bin/sh\nprintf '%s,%s,%s' \"\$THOLD_DESCRIPTION\" \"\$THOLD_MESSAGE\" \"\$THOLD_NOTES\" > " . $output . "\n");
		chmod($command, 0700);

		CactiStubs::$configOptions['alert_deadnotify']         = 'on';
		CactiStubs::$configOptions['thold_notification_queue'] = $queue;
		CactiStubs::$configOptions['thold_device_command']     = $command;

		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id, status, hostname', []);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'status_event_count', [[
			'id'                => 77,
			'hostname'          => 'dev77',
			'description'       => $text,
			'status'            => HOST_DOWN,
			'site_id'           => 0,
			'location'          => '',
			'notes'             => "a\nb\0c",
			'status_fail_date'  => '0000-00-00 00:00:00',
			'status_rec_date'   => '0000-00-00 00:00:00',
			'status_last_error' => $text,
			'availability'      => 99.5,
			'cur_time'          => 1.5,
			'avg_time'          => 1.25,
			'total_polls'       => 10,
			'failed_polls'      => 1,
			'thold_send_email'  => '0',
			'thold_host_email'  => 0,
			'snmp_sysName'      => '',
			'snmp_sysLocation'  => '',
			'snmp_sysContact'   => '',
		]]);

		ob_start();

		try {
			thold_update_host_status();
		} finally {
			ob_end_clean();
		}

		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (($call['params'][0] ?? '') === 'thold_dhost_cmd') {
				thold_notification_run_command(['id' => 9, 'event_data' => $call['params'][7]], 1, 'thold_dhost_cmd', microtime(true));
			}
		}

		$result = file_get_contents($output);

		unlink($output);
		unlink($command);
		thold_clear_environ();

		expect($result)->toBe($text . ',' . $text . ",a\nbc");

})->with([
		'run at once' => [''],
		'queued'      => ['on'],
]);

it('each queued down command holds only its own device', function () {
		$command = tempnam(sys_get_temp_dir(), 'thold_down_cmd_');
		chmod($command, 0700);

		CactiStubs::$configOptions['alert_deadnotify']         = 'on';
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
		CactiStubs::$configOptions['thold_device_command']     = $command;

		$device = [
			'status'            => HOST_DOWN,
			'site_id'           => 0,
			'location'          => '',
			'notes'             => '',
			'status_fail_date'  => '0000-00-00 00:00:00',
			'status_rec_date'   => '0000-00-00 00:00:00',
			'status_last_error' => 'timeout',
			'availability'      => 99.5,
			'cur_time'          => 1.5,
			'avg_time'          => 1.25,
			'total_polls'       => 10,
			'failed_polls'      => 1,
			'thold_send_email'  => '0',
			'thold_host_email'  => 0,
			'snmp_sysName'      => '',
			'snmp_sysLocation'  => '',
			'snmp_sysContact'   => '',
		];

		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id, status, hostname', []);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'status_event_count', [
			['id' => 77, 'hostname' => 'dev77', 'description' => 'Device 77'] + $device,
			['id' => 78, 'hostname' => 'dev78', 'description' => 'Device 78'] + $device,
		]);

		ob_start();

		try {
			thold_update_host_status();
		} finally {
			ob_end_clean();
			unlink($command);
		}

		$hostnames = [];

		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false && $call['params'][0] == 'thold_dhost_cmd') {
				$environment = json_decode($call['params'][7], true)['environment'];

				$hostnames[] = array_values(array_filter($environment, static function ($pair) {
					return strpos($pair, 'THOLD_HOSTNAME=') === 0;
				}));
			}
		}

		expect($hostnames)->toBe([['THOLD_HOSTNAME=dev77'], ['THOLD_HOSTNAME=dev78']]);
	
});
