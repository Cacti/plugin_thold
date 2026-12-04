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
 * thold_upgrade_database() builds the schema twice, before and after its version-gated
 * migrations (#933). Core's db_column_exists() and db_table_exists() remember a negative
 * answer for the rest of the request unless IN_PLUGIN_INSTALL is defined, so the second pass
 * would add a column the first pass had already added and fail the whole ALTER.
 *
 * The constant cannot be undefined, so this is the only test that may define it.
 */
final class UpgradeSchemaCacheTest extends TestCase {
	/**
	 * Declare the core schema helpers the upgrade calls (tests/Fixtures/upgrade-schema-helpers.php). Each one records whether core's
	 * schema cache was bypassed at the time, which is what decides whether it can be stale.
	 *
	 * @return void
	 */
	private static function declareSchemaHelpers(): void {
		$GLOBALS['schema_calls'] = [];

		require_once dirname(__DIR__) . '/Fixtures/upgrade-schema-helpers.php';
	}

	/**
	 * @return void
	 */
	public function testEveryTablePassRunsWithCoresSchemaCacheBypassed(): void {
		$this->assertFalse(defined('IN_PLUGIN_INSTALL'), 'another test defined the constant');

		self::declareSchemaHelpers();
		self::loadPluginSource('setup.php');
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/database.php');

		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.8.2');

		$this->assertNotFalse(thold_upgrade_database());

		$creates = array_values(array_filter($GLOBALS['schema_calls'], static fn ($call) => $call[0] === 'api_plugin_db_table_create'));

		$this->assertNotEmpty($creates);

		foreach ($creates as $call) {
			$this->assertTrue($call[1], 'a table was reconciled while core could still answer from its column cache');
		}
	}
}
