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

function thold_test_upgrade_schema_cache_declareSchemaHelpers(): void {
		$GLOBALS['schema_calls'] = [];
	
		require_once dirname(__DIR__) . '/fixtures/upgrade-schema-helpers.php';

}

function thold_test_upgrade_schema_cache_executedStatements(): array {
		return array_map(static fn ($call) => preg_replace('/\s+/', ' ', $call['sql']), CactiStubs::callsTo('db_execute'));

}

it('every table pass runs with cores schema cache bypassed', function () {
		expect(defined('IN_PLUGIN_INSTALL'))->toBeFalse();

		thold_test_upgrade_schema_cache_declareSchemaHelpers();
		thold_load_source('setup.php');
		thold_load_source('includes/functions.php');
		thold_load_source('includes/database.php');

		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.8.2');

		expect(thold_upgrade_database())->not->toBeFalse();

		$creates = array_values(array_filter($GLOBALS['schema_calls'], static fn ($call) => $call[0] === 'api_plugin_db_table_create'));

		expect($creates)->not->toBeEmpty();

		foreach ($creates as $call) {
			expect($call[1])->toBeTrue();
		}
	
});

it('repair rechecks the column and releases the lock', function () {
		thold_test_upgrade_schema_cache_declareSchemaHelpers();
		thold_load_source('setup.php');
		thold_load_source('includes/functions.php');
		thold_load_source('includes/database.php');

		CactiStubs::willReturnFor('db_fetch_cell', 'GET_LOCK', 1);
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '2.0');
		CactiStubs::willReturn('db_column_exists', true);
		expect(thold_repair_schema('name_cache'))->toBeNull();
		expect($GLOBALS['schema_calls'])->toBe([]);
		expect(CactiStubs::callsTo('db_column_exists')[0]['params'])->toBe(['name_cache']);

		CactiStubs::willReturn('db_column_exists', false);
		expect(thold_repair_schema('local_graph_id'))->toBeNull();
		expect($GLOBALS['schema_calls'])->not->toBeEmpty();

		$locks = array_values(array_filter(CactiStubs::callsTo('db_fetch_cell'), static fn ($call) => str_contains($call['sql'], '_LOCK(')));
		expect($locks)->toHaveCount(4);
		expect($locks[1]['sql'])->toContain('RELEASE_LOCK');
		expect($locks[3]['sql'])->toContain('RELEASE_LOCK');
	
});

it('a forced upgrade does not repeat the one time data changes', function () {
		thold_test_upgrade_schema_cache_declareSchemaHelpers();
		thold_load_source('setup.php');
		thold_load_source('includes/functions.php');
		thold_load_source('includes/database.php');

		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '2.0');

		expect(thold_upgrade_database(true))->not->toBeFalse();

		$statements = thold_test_upgrade_schema_cache_executedStatements();
		$inserts    = array_values(array_filter($statements, static fn ($sql) => str_contains($sql, 'INSERT INTO plugin_thold_host ')));

		expect($inserts)->toBe([]);
		expect($statements)->not->toContain('UPDATE plugin_notification_lists SET enabled = "on"');
	
});

it('an upgrade from before18 enables the existing lists', function () {
		thold_test_upgrade_schema_cache_declareSchemaHelpers();
		thold_load_source('setup.php');
		thold_load_source('includes/functions.php');
		thold_load_source('includes/database.php');

		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '1.7');

		expect(thold_upgrade_database())->not->toBeFalse();

		$statements = thold_test_upgrade_schema_cache_executedStatements();
		$inserts    = array_values(array_filter($statements, static fn ($sql) => str_contains($sql, 'INSERT INTO plugin_thold_host ')));

		expect($statements)->toContain('UPDATE plugin_notification_lists SET enabled = "on"');
		expect($inserts)->toHaveCount(1);
		expect($inserts[0])->toContain('WHERE NOT EXISTS ( SELECT 1 FROM plugin_thold_host AS pth WHERE pth.host_id = h.id AND pth.thold_template_id = ptht.thold_template_id )');
	
});
