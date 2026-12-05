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
final class DeviceDownCommandEnvironmentTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/polling.php');
		self::loadPluginSourceAlways('includes/arrays.php');
		self::loadPluginConstants();
	}

	/**
	 * @return void
	 */
	public function testDownCommandEnvironmentCarriesThePreviousStateDuration(): void {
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

		$this->assertSame('THOLD_DOWNTIME=1d 2h 3m', end($downtime));
	}

	/**
	 * Each queued Device Down Command carries only its own device's
	 * environment, as each queued Device Up Command does.
	 *
	 * @return void
	 */
	public function testEachQueuedDownCommandHoldsOnlyItsOwnDevice(): void {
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

		$this->assertSame([['THOLD_HOSTNAME=dev77'], ['THOLD_HOSTNAME=dev78']], $hostnames);
	}
}
