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
 * Creates a temporary table with thold's two zero-date timestamp defaults on
 * the database connection Cacti opens, then on the same connection switched to
 * a strict sql_mode, and prints the outcome as JSON. Run by
 * tests/integration/zero_date_defaults_test.php; it needs an installed Cacti and
 * writes nothing but session-scoped temporary tables.
 */

chdir(dirname(__DIR__, 4));

require_once './include/cli_check.php';

$ddl = static function (string $table): string {
	return "CREATE TEMPORARY TABLE $table (
		id INT UNSIGNED NOT NULL,
		lasttime timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
		delay_start timestamp NOT NULL DEFAULT '0000-00-00')";
};

$result = [
	'session_mode' => (string) db_fetch_cell('SELECT @@SESSION.sql_mode'),
	'created'      => (bool) db_execute($ddl('thold_zero_date_probe'), false),
];

$result['inserted'] = $result['created'] && db_execute('INSERT INTO thold_zero_date_probe (id) VALUES (1)', false);
$result['row']      = $result['inserted'] ? db_fetch_row('SELECT lasttime, delay_start FROM thold_zero_date_probe') : [];

db_execute("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE'", false);

$result['strict_created'] = (bool) db_execute($ddl('thold_zero_date_probe_strict'), false);

print json_encode($result) . "\n";
