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
final class DeviceNotificationFormatFileTest extends TestCase {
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
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	private function device(array $overrides) {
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

	/**
	 * Run one host status pass with queued notifications and return the
	 * queued mail bodies.
	 *
	 * @param array<int, array<string, mixed>> $down   Devices that are down.
	 * @param array<int, array<string, mixed>> $failed Failed-host rows.
	 * @param array<string, mixed>             $up     The device each failed row resolves to.
	 * @param string                           $format The notification list's format file.
	 *
	 * @return array<int, string>
	 */
	private function queuedMailBodies(array $down, array $failed = [], array $up = [], string $format = 'noc.format') {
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

	/**
	 * @return void
	 */
	public function testADownNoticeToADeviceListUsesTheListFormat(): void {
		$bodies = $this->queuedMailBodies([$this->device(['status' => HOST_DOWN])]);

		$this->assertCount(1, $bodies);
		$this->assertStringContainsString('data-format="noc.format"', $bodies[0]);
	}

	/**
	 * @return void
	 */
	public function testAnUpNoticeToADeviceListUsesTheListFormat(): void {
		$bodies = $this->queuedMailBodies([], [['id' => 5, 'poller_id' => 1, 'host_id' => 42]], $this->device(['status' => HOST_UP]));

		$this->assertCount(1, $bodies);
		$this->assertStringContainsString('data-format="noc.format"', $bodies[0]);
	}

	/**
	 * Cacti before 1.2.31 joins the name to formats/ unchecked, so only the
	 * file name of a stored format may reach it.
	 *
	 * @return void
	 */
	public function testAFormatOutsideTheFormatsDirectoryIsReducedToItsFileName(): void {
		$bodies = $this->queuedMailBodies([$this->device(['status' => HOST_DOWN])], [], [], '../include/config.php');

		$this->assertCount(1, $bodies);
		$this->assertStringContainsString('data-format="config.php"', $bodies[0]);
	}

	/**
	 * A format name that reduces to a directory reference loads no format.
	 *
	 * @return void
	 */
	public function testAFormatNameThatIsADirectoryLoadsNoFormat(): void {
		$bodies = $this->queuedMailBodies([$this->device(['status' => HOST_DOWN])], [], [], 'formats/..');

		$this->assertCount(1, $bodies);
		$this->assertStringNotContainsString('data-format=', $bodies[0]);
	}

	/**
	 * A device that mails only the global list has no list format to use.
	 *
	 * @return void
	 */
	public function testANoticeToTheGlobalListUsesNoFormat(): void {
		$bodies = $this->queuedMailBodies([$this->device(['status' => HOST_DOWN, 'thold_send_email' => '1'])]);

		$this->assertCount(1, $bodies);
		$this->assertStringNotContainsString('data-format=', $bodies[0]);
	}

	/**
	 * Device columns and the poller's last error are put in an HTML body, so
	 * they must arrive as text.
	 *
	 * @return void
	 */
	public function testADownNoticeEscapesTheDeviceValues(): void {
		$bodies = $this->queuedMailBodies([$this->device([
			'status'            => HOST_DOWN,
			'description'       => '<script>alert(1)</script>',
			'notes'             => '<img src=x onerror=alert(2)>',
			'status_last_error' => '<b>timeout</b>',
		])]);

		$this->assertCount(1, $bodies);
		$this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $bodies[0]);
		$this->assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $bodies[0]);
		$this->assertStringContainsString('&lt;b&gt;timeout&lt;/b&gt;', $bodies[0]);
		$this->assertStringNotContainsString('<script>', $bodies[0]);
		$this->assertStringNotContainsString('<img', $bodies[0]);
	}

	/**
	 * @return void
	 */
	public function testAnUpNoticeEscapesTheDeviceValues(): void {
		$bodies = $this->queuedMailBodies([], [['id' => 5, 'poller_id' => 1, 'host_id' => 42]], $this->device([
			'status'      => HOST_UP,
			'description' => '<script>alert(1)</script>',
			'location'    => '<i>rack</i>',
		]));

		$this->assertCount(1, $bodies);
		$this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $bodies[0]);
		$this->assertStringContainsString('&lt;i&gt;rack&lt;/i&gt;', $bodies[0]);
		$this->assertStringNotContainsString('<script>', $bodies[0]);
	}
}
