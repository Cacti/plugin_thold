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
 * A threshold whose notify_alert/notify_warning is NULL must still queue its
 * alert; notification_queue.notification_list_id is NOT NULL (#895).
 */
final class NotificationQueueNullListTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return void
	 */
	public function testNullListIdIsQueuedAsNoList(): void {
		$data = ['subject' => 'Threshold alert', 'data' => ['id' => 7]];
		$host = [];

		thold_notification_add('thold_mail', $data, 'id', null, $host);

		$calls = CactiStubs::callsTo('db_execute_prepared');

		$this->assertCount(1, $calls);
		$this->assertStringContainsString('INSERT INTO notification_queue', $calls[0]['sql']);
		$this->assertSame(0, $calls[0]['params'][1]);
		$this->assertSame(7, $calls[0]['params'][2]);
	}
}
