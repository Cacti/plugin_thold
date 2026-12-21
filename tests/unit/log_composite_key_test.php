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

define('thold_test_log_composite_key_KEY', 'threshold_status_time');
define('thold_test_log_composite_key_COLUMNS', ['threshold_id', 'status', 'time']);

function thold_test_log_composite_key_source(): string {
		return (string) file_get_contents(dirname(__DIR__, 2) . '/includes/database.php');

}

it('a new install creates the key', function () {
		$found = preg_match(
			"/\\['name' => '" . thold_test_log_composite_key_KEY . "', 'columns' => '([^']+)'\\];(?:(?!api_plugin_db_table_create).)*api_plugin_db_table_create\\('thold', '(\\w+)'/s",
			thold_test_log_composite_key_source(),
			$match
		);

		expect($found)->toBe(1);
		expect($match[2])->toBe('plugin_thold_log');
		expect(array_map('trim', explode('`,', str_replace('`, `', '`,', $match[1]))))->toBe(thold_test_log_composite_key_COLUMNS);
	
});

it('an upgrade adds the same key once whatever the old version', function () {
		$source = thold_test_log_composite_key_source();
		$guard  = "if (!db_index_exists('plugin_thold_log', '" . thold_test_log_composite_key_KEY . "')) {";
		$add    = "db_add_index('plugin_thold_log', 'INDEX', '" . thold_test_log_composite_key_KEY . "', ['" . implode("', '", thold_test_log_composite_key_COLUMNS) . "']);";

		expect(substr_count($source, $guard))->toBe(1);
		expect(substr_count($source, $add))->toBe(1);

		$upgrade = substr($source, (int) strpos($source, 'function thold_upgrade_database('));
		$guardAt = strpos($upgrade, $guard);
		$addAt   = strpos($upgrade, $add);

		expect($guardAt)->not->toBeFalse();
		expect($addAt)->toBeGreaterThan($guardAt);

		// Not inside a version gate: develop installs already at the current version need it too
		foreach (['guard' => $guardAt, 'add' => $addAt] as $what => $at) {
			$before = substr($upgrade, 0, (int) $at);
			$depth  = substr_count($before, '{') - substr_count($before, '}');

			// 1 is the function body; the add sits one level deeper, inside its guard only
			expect($depth)->toBe($what === 'guard' ? 1 : 2);
		}

		// Nothing but the guard's opening brace separates the two
		expect(trim(substr($upgrade, (int) $guardAt + strlen($guard), (int) $addAt - (int) $guardAt - strlen($guard))))->toBe('');
	
});

it('the restoral lookup filters on the key columns', function () {
		thold_load_source('includes/functions.php');

		$sql = thold_recent_restoral_sql();

		foreach (thold_test_log_composite_key_COLUMNS as $column) {
			expect($sql)->toContain('tl.' . $column);
		}
	
});
