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
 * THOLD_URL is a plain URL in the environment of a command, not HTML.
 */
final class TholdEnvironUrlTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return void
	 */
	public function testTheGraphUrlIsExportedWithoutHtmlEntities(): void {
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
		CactiStubs::$configOptions['base_url']                 = 'http://cacti.example.org/r&d';

		$thold = ['id' => 3, 'local_data_id' => 4, 'local_graph_id' => 7, 'name_cache' => 'CPU', 'notes' => '', 'dnotes' => '', 'external_id' => '', 'thold_type' => 0, 'thold_hi' => 90, 'thold_low' => 10, 'thold_fail_trigger' => 3];
		$host  = ['description' => 'router1', 'hostname' => '10.0.0.1', 'location' => '', 'site_id' => 1, 'status' => 3, 'status_fail_date' => '', 'status_rec_date' => '', 'status_last_error' => ''];
		$url   = '';

		foreach (thold_set_environ('', $thold, $host, 42, 7, 'traffic_in') as $pair) {
			if (strpos($pair, 'THOLD_URL=') === 0) {
				$url = substr($pair, strlen('THOLD_URL='));
			}
		}

		$this->assertSame('http://cacti.example.org/r&d/graph.php?local_graph_id=7', $url);
	}
}
