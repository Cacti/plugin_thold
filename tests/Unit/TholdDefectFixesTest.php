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
 * Display and log text defects reported in #945 and #947: an unscaled value
 * must not carry a binary 'i', the 300 second interval options must be
 * labelled with the minutes they stand for, and a restoral must be logged as
 * one.
 */
final class TholdDefectFixesTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginConstants();
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		CactiStubs::reset();
	}

	/**
	 * @return void
	 */
	public function testAnUnscaledValueHasNoBinaryPrefix(): void {
		$this->assertStringNotContainsString('i', thold_format_number(5, 2, 1024, true, true, 'b'));
	}

	/**
	 * @return void
	 */
	public function testIntervalOptionsAreLabelledWithTheirMinutes(): void {
		global $thold_types, $repeatarray, $alertarray, $timearray;

		self::loadPluginSourceAlways('includes/arrays.php');

		$this->assertSame(__('Every %d Pollings', 2, 'thold'), $repeatarray[2]);
		$this->assertSame(__('%d Pollings', 48, 'thold'), $alertarray[48]);
	}

	/**
	 * @return void
	 */
	public function testARestoralIsLoggedAsRestored(): void {
		$logfile = tempnam(sys_get_temp_dir(), 'thold-log');

		CactiStubs::$configOptions['thold_log_cacti']   = 'on';
		CactiStubs::$configOptions['log_destination']   = 1;
		CactiStubs::$configOptions['log_verbosity']     = 3;
		CactiStubs::$configOptions['path_cactilog']     = $logfile;
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data', ['local_data_id' => 9, 'data_source_name' => 'traffic_in', 'thold_type' => 99, 'thold_enabled' => 'on', 'thold_per_enabled' => 'on']);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT', 'Interface Traffic');

		$save = ['threshold_id' => 5, 'status' => ST_NOTIFYRS, 'type' => 1, 'time' => 1, 'description' => 'x'];

		thold_log($save);

		$line = (string) file_get_contents($logfile);
		unlink($logfile);

		$this->assertStringContainsString('Threshold Restored', $line);
	}
}
