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
 * The Ack History tooltip renders its table as HTML, so the operator comment
 * taken from the acknowledgement log must reach it escaped.
 */
final class AckHistoryTableTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return void
	 */
	public function testOperatorCommentIsEscaped(): void {
		$html = thold_ack_history_table([
			[
				'description' => 'Threshold Name CPU has been acknowledged. Additional Comments: "<img src=x onerror=alert(1)> & co"',
				'time'        => 1700000000,
			],
		]);

		$this->assertStringContainsString('<td>&lt;img src=x onerror=alert(1)&gt; &amp; co</td>', $html);
		$this->assertStringNotContainsString('<img', $html);
		$this->assertStringContainsString('<td>' . date('Y-m-d H:i:s', 1700000000) . '</td>', $html);
	}

	/**
	 * @return void
	 */
	public function testRowWithoutCommentShowsTheFallback(): void {
		$html = thold_ack_history_table([
			[
				'description' => 'Threshold Name CPU has been acknowledged.',
				'time'        => 1700000000,
			],
		]);

		$this->assertStringContainsString('<td>Comment Not Found</td>', $html);
	}
}
