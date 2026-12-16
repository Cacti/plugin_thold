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
/*
 * Run the plugin_thold_log key definition and its upgrade step against a real
 * database (#910). The unit suite reads the source; this checks that a fresh
 * install has the key and that the upgrade adds it to a table that lacks it.
 *
 * It needs an installed Cacti with thold, and refuses to run unless
 * THOLD_DAEMON_DB_CHECK=1 is set, because it drops and re-adds a key. It leaves
 * the table as an install has it.
 *
 *   THOLD_DAEMON_DB_CHECK=1 php plugins/thold/tests/bin/log-key-upgrade-check.php
 */

if (getenv('THOLD_DAEMON_DB_CHECK') !== '1') {
	fwrite(STDERR, "Set THOLD_DAEMON_DB_CHECK=1 to run this check against a disposable database.\n");

	exit(2);
}

chdir(dirname(__DIR__, 4));

require_once './include/cli_check.php';
require_once $config['base_path'] . '/plugins/thold/includes/database.php';

$failures = 0;
$checks   = 0;

$check = function ($condition, $message) use (&$failures, &$checks) {
	$checks++;

	if (!$condition) {
		$failures++;
		print 'FAIL: ' . $message . PHP_EOL;
	}
};

// The key's columns in order, or an empty array when the key does not exist
$key_columns = function () {
	return array_column(db_fetch_assoc("SELECT COLUMN_NAME
		FROM information_schema.STATISTICS
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = 'plugin_thold_log'
		AND INDEX_NAME = 'threshold_status_time'
		ORDER BY SEQ_IN_INDEX"), 'COLUMN_NAME');
};

$expected = ['threshold_id', 'status', 'time'];

$check($key_columns() === $expected, 'a fresh install does not create threshold_status_time on (threshold_id, status, time)');

// An install from before the key existed
if (cacti_sizeof($key_columns())) {
	db_execute('ALTER TABLE plugin_thold_log DROP INDEX threshold_status_time');
}

$check($key_columns() === [], 'could not remove the key to set up the upgrade case');

$check(thold_upgrade_database(true) !== false, 'the upgrade was refused');
$check($key_columns() === $expected, 'the upgrade did not add threshold_status_time on (threshold_id, status, time)');

// A second run finds the key and preserves both threshold enable flags.
$fixtures = [];
try {
	foreach ([[0, 'off', 'off'], [1, 'off', 'on'], [1, 'on', 'off']] as [$template, $linked, $per_enabled]) {
		if (!db_execute_prepared('INSERT INTO thold_data
			(name, thold_template_id, template_enabled, thold_enabled, thold_per_enabled)
			VALUES (?, ?, ?, ?, ?)',
			['Upgrade enable regression', $template, $linked, 'off', $per_enabled])) {
			$check(false, 'could not insert threshold enable fixture');

			break;
		}

		$fixtures[(int) db_fetch_insert_id()] = $per_enabled;
	}

	$check(thold_upgrade_database(true) !== false, 'the second upgrade was refused');
	$check($key_columns() === $expected, 'a second upgrade changed the key');

	foreach ($fixtures as $id => $per_enabled) {
		$row = db_fetch_row_prepared('SELECT thold_enabled, thold_per_enabled
			FROM thold_data
			WHERE id = ?', [$id]);
		$check(($row['thold_enabled'] ?? null) === 'off', 'upgrade changed the editor enable flag');
		$check(($row['thold_per_enabled'] ?? null) === $per_enabled, 'upgrade changed the per-threshold enable flag');
	}
} finally {
	foreach (array_keys($fixtures) as $id) {
		db_execute_prepared('DELETE FROM thold_data WHERE id = ?', [$id]);
	}
}

$explain = db_fetch_assoc("EXPLAIN SELECT 1 FROM plugin_thold_log AS tl
	WHERE tl.threshold_id = 1 AND tl.status IN (0, 5) AND tl.time >= UNIX_TIMESTAMP() - 1800");

$check(cacti_sizeof($explain) && strpos((string) $explain[0]['possible_keys'], 'threshold_status_time') !== false, 'the restoral lookup cannot use the key');

print ($failures ? 'FAILED' : 'OK') . ': ' . ($checks - $failures) . ' of ' . $checks . ' checks passed' . PHP_EOL;

exit($failures ? 1 : 0);
