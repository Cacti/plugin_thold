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

	/**
	 * @return void
	 */
	public function testRepairRechecksTheColumnAndReleasesTheLock(): void {
		self::declareSchemaHelpers();
		self::loadPluginSource('setup.php');
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/database.php');

		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '2.0');
		CactiStubs::willReturn('db_column_exists', true);
		$this->assertNull(thold_repair_schema('name_cache'));
		$this->assertSame([], $GLOBALS['schema_calls']);
		$this->assertSame(['name_cache'], CactiStubs::callsTo('db_column_exists')[0]['params']);

		CactiStubs::willReturn('db_column_exists', false);
		$this->assertNull(thold_repair_schema('local_graph_id'));
		$this->assertNotEmpty($GLOBALS['schema_calls']);

		$locks = array_values(array_filter(CactiStubs::callsTo('db_fetch_cell'), static fn ($call) => str_contains($call['sql'], '_LOCK(')));
		$this->assertCount(4, $locks);
		$this->assertStringContainsString('RELEASE_LOCK', $locks[1]['sql']);
		$this->assertStringContainsString('RELEASE_LOCK', $locks[3]['sql']);
	}

	/**
	 * The statements the upgrade ran through db_execute(), whitespace collapsed.
	 *
	 * @return array<int, string>
	 */
	private static function executedStatements(): array {
		return array_map(static fn ($call) => preg_replace('/\s+/', ' ', $call['sql']), CactiStubs::callsTo('db_execute'));
	}

	/**
	 * cli/upgrade.php always forces the upgrade, which re-runs the 1.8 migration. It must not
	 * switch disabled notification lists back on or copy the device template pairs again.
	 *
	 * @return void
	 */
	public function testAForcedUpgradeDoesNotRepeatTheOneTimeDataChanges(): void {
		self::declareSchemaHelpers();
		self::loadPluginSource('setup.php');
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/database.php');

		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '2.0');

		$this->assertNotFalse(thold_upgrade_database(true));

		$statements = self::executedStatements();
		$inserts    = array_values(array_filter($statements, static fn ($sql) => str_contains($sql, 'INSERT INTO plugin_thold_host ')));

		$this->assertSame([], $inserts);
		$this->assertNotContains('UPDATE plugin_notification_lists SET enabled = "on"', $statements);
	}

	/**
	 * The real upgrade from before 1.8 enables the existing lists and copies
	 * the device template pairs once, skipping pairs already present.
	 *
	 * @return void
	 */
	public function testAnUpgradeFromBefore18EnablesTheExistingLists(): void {
		self::declareSchemaHelpers();
		self::loadPluginSource('setup.php');
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/database.php');

		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.7');

		$this->assertNotFalse(thold_upgrade_database());

		$statements = self::executedStatements();
		$inserts    = array_values(array_filter($statements, static fn ($sql) => str_contains($sql, 'INSERT INTO plugin_thold_host ')));

		$this->assertContains('UPDATE plugin_notification_lists SET enabled = "on"', $statements);
		$this->assertCount(1, $inserts);
		$this->assertStringContainsString('WHERE NOT EXISTS ( SELECT 1 FROM plugin_thold_host AS pth WHERE pth.host_id = h.id AND pth.thold_template_id = ptht.thold_template_id )', $inserts[0]);
	}
}
