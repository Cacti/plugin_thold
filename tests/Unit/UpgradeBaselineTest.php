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
 * thold_upgrade_database() migrates only from the 1.5 baseline; older installs
 * are refused until cli/upgrade_legacy.php has run (#839).
 */
final class UpgradeBaselineTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('setup.php');
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/database.php');
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function versionProvider(): array {
		return [
			'fresh install' => ['', false],
			'1.0'           => ['1.0', true],
			'1.2.4'         => ['1.2.4', true],
			'1.4.9'         => ['1.4.9', true],
			'baseline'      => ['1.5', false],
			'1.8.3'         => ['1.8.3', false],
		];
	}

	/**
	 * @dataProvider versionProvider
	 *
	 * @param string $version
	 * @param bool   $expected
	 *
	 * @return void
	 */
	public function testOnlyInstallsBelowTheBaselineNeedTheLegacyUpgrade(string $version, bool $expected): void {
		$this->assertSame($expected, thold_upgrade_needs_legacy($version));
	}

	/**
	 * @return void
	 */
	public function testAPreBaselineInstallIsRefusedWithoutChanges(): void {
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.2.4');

		$this->assertFalse(thold_upgrade_database());

		$this->assertSame([], CactiStubs::callsTo('db_execute'));
		$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
		$this->assertStringContainsString('cli/upgrade_legacy.php', implode("\n", CactiStubs::$log));
	}

	/**
	 * A forced repair (poller_thold.php forces one when a column is missing) must not mark a legacy
	 * install current without its legacy migrations.
	 *
	 * @return void
	 */
	public function testAForcedRepairIsRefusedForAPreBaselineInstall(): void {
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.1');

		$this->assertFalse(thold_upgrade_database(true));
		$this->assertSame([], CactiStubs::callsTo('db_execute'));
		$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
	}

	/**
	 * @return void
	 */
	public function testACurrentInstallIsNotBlocked(): void {
		$this->assertFalse(thold_upgrade_blocked_by_legacy('1.8.3'));
		$this->assertSame([], CactiStubs::$log);
	}

	/**
	 * @return void
	 */
	public function testDatabasePhpNoLongerCarriesPreBaselineMigrations(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/database.php');

		preg_match_all("/cacti_version_compare\\(\\\$oldv, '([0-9.]+)', '<'\\)/", $source, $matches);

		$this->assertNotEmpty($matches[1]);

		foreach ($matches[1] as $gate) {
			$this->assertTrue(version_compare($gate, '1.5', '>'), "includes/database.php still migrates to $gate, which is below the 1.5 baseline");
		}
	}

	/**
	 * @return void
	 */
	public function testLegacyCliCarriesTheRetiredMigrations(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/cli/upgrade_legacy.php');

		foreach (['1.0.1', '1.0.2', '1.0.3', '1.0.4', '1.0.5', '1.2', '1.2.1', '1.2.3', '1.2.4'] as $gate) {
			$this->assertStringContainsString("cacti_version_compare(\$oldv, '$gate', '<')", $source);
		}

		$this->assertStringNotContainsString("cacti_version_compare(\$oldv, '1.0', '<')", $source);
		$this->assertStringNotContainsString("cacti_version_compare(\$oldv, '0.", $source);
	}
}
