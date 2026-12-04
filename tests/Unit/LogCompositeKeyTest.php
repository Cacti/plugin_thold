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
 * The Recovered status looks up a threshold's recent restoral rows in plugin_thold_log.
 * A new install and an upgraded one must both carry the key that lookup uses (#910).
 */
final class LogCompositeKeyTest extends TestCase {
	private const KEY     = 'threshold_status_time';
	private const COLUMNS = ['threshold_id', 'status', 'time'];

	/**
	 * @return string
	 */
	private static function source(): string {
		return (string) file_get_contents(dirname(__DIR__, 2) . '/includes/database.php');
	}

	/**
	 * @return void
	 */
	public function testANewInstallCreatesTheKey(): void {
		$found = preg_match(
			"/\\['name' => '" . self::KEY . "', 'columns' => '([^']+)'\\];(?:(?!api_plugin_db_table_create).)*api_plugin_db_table_create\\('thold', '(\\w+)'/s",
			self::source(),
			$match
		);

		$this->assertSame(1, $found, 'thold_setup_database() does not define the key');
		$this->assertSame('plugin_thold_log', $match[2]);
		$this->assertSame(self::COLUMNS, array_map('trim', explode('`,', str_replace('`, `', '`,', $match[1]))));
	}

	/**
	 * @return void
	 */
	public function testAnUpgradeAddsTheSameKeyOnceWhateverTheOldVersion(): void {
		$source = self::source();
		$guard  = "if (!db_index_exists('plugin_thold_log', '" . self::KEY . "')) {";
		$add    = "db_add_index('plugin_thold_log', 'INDEX', '" . self::KEY . "', ['" . implode("', '", self::COLUMNS) . "']);";

		$this->assertSame(1, substr_count($source, $guard));
		$this->assertSame(1, substr_count($source, $add));

		$upgrade = substr($source, (int) strpos($source, 'function thold_upgrade_database('));
		$guardAt = strpos($upgrade, $guard);
		$addAt   = strpos($upgrade, $add);

		$this->assertNotFalse($guardAt);
		$this->assertGreaterThan($guardAt, $addAt);

		// Not inside a version gate: develop installs already at the current version need it too
		$before = substr($upgrade, 0, (int) $guardAt);
		$this->assertSame(substr_count($before, '{') - 1, substr_count($before, '}'), 'the key is added inside a version gate');
	}

	/**
	 * @return void
	 */
	public function testTheRestoralLookupFiltersOnTheKeyColumns(): void {
		$this->loadPluginSource('includes/functions.php');

		$sql = thold_recent_restoral_sql();

		foreach (self::COLUMNS as $column) {
			$this->assertStringContainsString('tl.' . $column, $sql);
		}
	}
}
