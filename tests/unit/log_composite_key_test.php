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

uses(TestCase::class);

/**
 * The Recovered status looks up a threshold's recent restoral rows in plugin_thold_log.
 * A new install and an upgraded one must both carry the key that lookup uses (#910).
 */

if (!defined('LOG_COMPOSITE_KEY_KEY')) {
	define('LOG_COMPOSITE_KEY_KEY', 'threshold_status_time');
}
if (!defined('LOG_COMPOSITE_KEY_COLUMNS')) {
	define('LOG_COMPOSITE_KEY_COLUMNS', ['threshold_id', 'status', 'time']);
}

function log_composite_key_source() : string {
	return (string) file_get_contents(dirname(__DIR__, 2) . '/includes/database.php');
}

test('anew install creates the key', function (): void {
	$found = preg_match(
		"/\\['name' => '" . LOG_COMPOSITE_KEY_KEY . "', 'columns' => '([^']+)'\\];(?:(?!api_plugin_db_table_create).)*api_plugin_db_table_create\\('thold', '(\\w+)'/s",
		log_composite_key_source(),
		$match
	);

	$this->assertSame(1, $found, 'thold_setup_database() does not define the key');
	$this->assertSame('plugin_thold_log', $match[2]);
	$this->assertSame(LOG_COMPOSITE_KEY_COLUMNS, array_map('trim', explode('`,', str_replace('`, `', '`,', $match[1]))));
});

test('an upgrade adds the same key once whatever the old version', function (): void {
	$source = log_composite_key_source();
	$guard  = "if (!db_index_exists('plugin_thold_log', '" . LOG_COMPOSITE_KEY_KEY . "')) {";
	$add    = "db_add_index('plugin_thold_log', 'INDEX', '" . LOG_COMPOSITE_KEY_KEY . "', ['" . implode("', '", LOG_COMPOSITE_KEY_COLUMNS) . "']);";

	$this->assertSame(1, substr_count($source, $guard));
	$this->assertSame(1, substr_count($source, $add));

	$upgrade = substr($source, (int) strpos($source, 'function thold_upgrade_database('));
	$guardAt = strpos($upgrade, $guard);
	$addAt   = strpos($upgrade, $add);

	$this->assertNotFalse($guardAt);
	$this->assertGreaterThan($guardAt, $addAt);

	// Not inside a version gate: develop installs already at the current version need it too
	foreach (['guard' => $guardAt, 'add' => $addAt] as $what => $at) {
		$before = substr($upgrade, 0, (int) $at);
		$depth  = substr_count($before, '{') - substr_count($before, '}');

		// 1 is the function body; the add sits one level deeper, inside its guard only
		$this->assertSame($what === 'guard' ? 1 : 2, $depth, "the $what is inside a version gate");
	}

	// Nothing but the guard's opening brace separates the two
	$this->assertSame('', trim(substr($upgrade, (int) $guardAt + strlen($guard), (int) $addAt - (int) $guardAt - strlen($guard))));
});

test('the restoral lookup filters on the key columns', function (): void {
	$this->loadPluginSource('includes/functions.php');

	$sql = thold_recent_restoral_sql();

	foreach (LOG_COMPOSITE_KEY_COLUMNS as $column) {
		$this->assertStringContainsString('tl.' . $column, $sql);
	}
});
