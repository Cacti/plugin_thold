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
 * Every Location: redirect names a page that exists, in the plugin or in
 * Cacti. thold.php once sent an empty selection to tholds.php, which is not
 * a page, so the user landed on a 404.
 */
final class RedirectTargetTest extends TestCase {
	/**
	 * @return void
	 */
	public function testEveryRedirectTargetExists(): void {
		$plugin = dirname(__DIR__, 2);
		$cacti  = dirname($plugin, 2);
		$found  = 0;

		foreach (glob($plugin . '/*.php') ?: [] as $file) {
			preg_match_all("/header\\('Location: *([A-Za-z0-9_]+\\.php)/", (string) file_get_contents($file), $matches);

			foreach ($matches[1] as $target) {
				$found++;

				$this->assertTrue(
					is_file($plugin . '/' . $target) || is_file($cacti . '/' . $target),
					basename($file) . " redirects to $target, which does not exist"
				);
			}
		}

		$this->assertGreaterThan(0, $found);
	}
}
