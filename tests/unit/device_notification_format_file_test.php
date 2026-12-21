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
 * A device down or up notification sent to a notification list is built with
 * that list's format file, as threshold notifications are.
 */

function thold_test_device_notification_format_file_device(array $overrides) {
		return $overrides + [
			'id'                => 42,
			'hostname'          => 'core-rtr.example.org',
			'description'       => 'Core Router',
			'site_id'           => 0,
			'location'          => '',
			'notes'             => '',
			'snmp_community'    => '',
			'snmp_username'     => '',
			'snmp_version'      => 0,
			'snmp_sysName'      => '',
			'snmp_sysLocation'  => '',
			'snmp_sysContact'   => '',
			'status_fail_date'  => '0000-00-00 00:00:00',
			'status_rec_date'   => '0000-00-00 00:00:00',
			'status_last_error' => 'timeout',
			'availability'      => 99.5,
			'total_polls'       => 10,
			'failed_polls'      => 1,
			'cur_time'          => 1.5,
			'avg_time'          => 1.25,
			'thold_send_email'  => '2',
			'thold_host_email'  => 9,
		];

}

function thold_test_device_notification_format_file_queuedMailBodies(array $down, array $failed = [], array $up = [], string $format = 'noc.format') {
		CactiStubs::$configOptions['alert_deadnotify']         = 'on';
		CactiStubs::$configOptions['alert_email']              = 'ops@example.org';
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
	
		// The failed-host rebuild at the end of the pass is not under test.
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id, status, hostname', []);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'availability_method', $down);
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM plugin_thold_host_failed', $failed);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host WHERE id', $up);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails', 'noc@example.org');
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT format_file FROM plugin_notification_lists', $format);
	
		ob_start();
	
		try {
			thold_update_host_status();
		} finally {
			ob_end_clean();
		}
	
		$bodies = [];
	
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
				$bodies[] = json_decode($call['params'][7], true)['body'];
			}
		}
	
		return $bodies;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/polling.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

it('a down notice to a device list uses the list format', function () {
		$bodies = thold_test_device_notification_format_file_queuedMailBodies([thold_test_device_notification_format_file_device(['status' => HOST_DOWN])]);

		expect($bodies)->toHaveCount(1);
		expect($bodies[0])->toContain('data-format="noc.format"');
	
});

it('an up notice to a device list uses the list format', function () {
		$bodies = thold_test_device_notification_format_file_queuedMailBodies([], [['id' => 5, 'poller_id' => 1, 'host_id' => 42]], thold_test_device_notification_format_file_device(['status' => HOST_UP]));

		expect($bodies)->toHaveCount(1);
		expect($bodies[0])->toContain('data-format="noc.format"');
	
});

it('a format outside the formats directory is reduced to its file name', function () {
		$bodies = thold_test_device_notification_format_file_queuedMailBodies([thold_test_device_notification_format_file_device(['status' => HOST_DOWN])], [], [], '../include/config.php');

		expect($bodies)->toHaveCount(1);
		expect($bodies[0])->toContain('data-format="config.php"');
	
});

it('a format name that is a directory loads no format', function () {
		$bodies = thold_test_device_notification_format_file_queuedMailBodies([thold_test_device_notification_format_file_device(['status' => HOST_DOWN])], [], [], 'formats/..');

		expect($bodies)->toHaveCount(1);
		expect($bodies[0])->not->toContain('data-format=');
	
});

it('a notice to the global list uses no format', function () {
		$bodies = thold_test_device_notification_format_file_queuedMailBodies([thold_test_device_notification_format_file_device(['status' => HOST_DOWN, 'thold_send_email' => '1'])]);

		expect($bodies)->toHaveCount(1);
		expect($bodies[0])->not->toContain('data-format=');
	
});

it('a down notice escapes the device values', function () {
		$bodies = thold_test_device_notification_format_file_queuedMailBodies([thold_test_device_notification_format_file_device([
			'status'            => HOST_DOWN,
			'description'       => '<script>alert(1)</script>',
			'notes'             => '<img src=x onerror=alert(2)>',
			'status_last_error' => '<b>timeout</b>',
		])]);

		expect($bodies)->toHaveCount(1);
		expect($bodies[0])->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
		expect($bodies[0])->toContain('&lt;img src=x onerror=alert(2)&gt;');
		expect($bodies[0])->toContain('&lt;b&gt;timeout&lt;/b&gt;');
		expect($bodies[0])->not->toContain('<script>');
		expect($bodies[0])->not->toContain('<img');
	
});

it('an up notice escapes the device values', function () {
		$bodies = thold_test_device_notification_format_file_queuedMailBodies([], [['id' => 5, 'poller_id' => 1, 'host_id' => 42]], thold_test_device_notification_format_file_device([
			'status'      => HOST_UP,
			'description' => '<script>alert(1)</script>',
			'location'    => '<i>rack</i>',
		]));

		expect($bodies)->toHaveCount(1);
		expect($bodies[0])->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
		expect($bodies[0])->toContain('&lt;i&gt;rack&lt;/i&gt;');
		expect($bodies[0])->not->toContain('<script>');
	
});
