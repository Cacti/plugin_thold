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
 * A recovered device's failed-host row is dropped once its recovery has been
 * handled (#737).
 *
 * thold_update_host_status() announces every device in plugin_thold_host_failed
 * that is up again, and used to clear and rebuild the table only after all of
 * them were handled. Each device can block on SNMP gets, an up command and
 * mail, so a run cut short before the rebuild left every row in place and the
 * next cycle announced the same recoveries again.
 */

function thold_test_recovery_notice_repeat_recoveredDevice($id) {
		return [
			'id'                => $id,
			'hostname'          => 'dev' . $id,
			'description'       => 'Device ' . $id,
			'status'            => HOST_UP,
			'snmp_community'    => '',
			'snmp_username'     => '',
			'snmp_version'      => 0,
			'site_id'           => 0,
			'location'          => '',
			'notes'             => '',
			'status_fail_date'  => '0000-00-00 00:00:00',
			'status_rec_date'   => '0000-00-00 00:00:00',
			'status_last_error' => '',
			'availability'      => 100,
			'total_polls'       => 1,
			'failed_polls'      => 0,
			'cur_time'          => 0,
			'avg_time'          => 0,
			'thold_send_email'  => '1',
			'thold_host_email'  => 0,
		];

}

function thold_test_recovery_notice_repeat_runHostStatus(array $devices) {
		CactiStubs::$configOptions['alert_deadnotify'] = 'on';
		CactiStubs::$configOptions['alert_email']      = 'ops@example.org';
	
		CactiStubs::willReturnFor('db_fetch_assoc', 'plugin_thold_host_failed', [
			['id' => 5, 'poller_id' => 1, 'host_id' => 42],
			['id' => 6, 'poller_id' => 1, 'host_id' => 43],
		]);
	
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host WHERE id', function () use (&$devices) {
			$device = array_shift($devices);
	
			if ($device instanceof Throwable) {
				throw $device;
			}
	
			return $device;
		});
	
		set_error_handler(static fn (): bool => true);
		ob_start();
	
		try {
			thold_update_host_status();
		} finally {
			ob_end_clean();
			restore_error_handler();
		}

}

function thold_test_recovery_notice_repeat_rowsDeleted() {
		$ids = [];
	
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (preg_match('/DELETE\s+FROM plugin_thold_host_failed\s+WHERE id = \?/', $call['sql'])) {
				$ids[] = $call['params'][0];
			}
		}
	
		return $ids;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/polling.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

it('a handled recovery is cleared before the next device', function () {
		try {
			thold_test_recovery_notice_repeat_runHostStatus([thold_test_recovery_notice_repeat_recoveredDevice(42), new RuntimeException('poller run cut short')]);

			$this->fail('the run was expected to stop at the second device');
		} catch (RuntimeException $e) {
			expect($e->getMessage())->toBe('poller run cut short');
		}

		expect(CactiStubs::$mail)->toHaveCount(1);
		expect(thold_test_recovery_notice_repeat_rowsDeleted())->toBe([5]);
	
});

it('a run that dies in the up command does not repeat the notice', function () {
		CactiStubs::$configOptions['thold_device_command']     = '/bin/true';
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';

		// With the queue on, the recovery mail is queued first; the second
		// insert is the up command.
		$queued = 0;

		CactiStubs::willReturnFor('db_execute_prepared', 'INSERT INTO notification_queue', function () use (&$queued) {
			if (++$queued == 2) {
				throw new RuntimeException('poller run cut short in the up command');
			}

			return true;
		});

		try {
			thold_test_recovery_notice_repeat_runHostStatus([thold_test_recovery_notice_repeat_recoveredDevice(42), thold_test_recovery_notice_repeat_recoveredDevice(43)]);

			$this->fail('the run was expected to stop in the first up command');
		} catch (RuntimeException $e) {
			expect($e->getMessage())->toBe('poller run cut short in the up command');
		}

		expect($queued)->toBe(2);
		expect(thold_test_recovery_notice_repeat_rowsDeleted())->toBe([5]);
	
});

it('every handled recovery is cleared', function () {
		thold_test_recovery_notice_repeat_runHostStatus([thold_test_recovery_notice_repeat_recoveredDevice(42), thold_test_recovery_notice_repeat_recoveredDevice(43)]);

		expect(CactiStubs::$mail)->toHaveCount(2);
		expect(thold_test_recovery_notice_repeat_rowsDeleted())->toBe([5, 6]);
	
});
