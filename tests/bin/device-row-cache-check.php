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
 * Verify thold_get_allowed_devices() against a real Cacti database when
 * user_auth_row_cache holds a stale zero row count (#1053).
 *
 *   THOLD_DAEMON_DB_CHECK=1 php plugins/thold/tests/bin/device-row-cache-check.php
 */

if (getenv('THOLD_DAEMON_DB_CHECK') !== '1') {
	fwrite(STDERR, "Set THOLD_DAEMON_DB_CHECK=1 to run this check against a disposable database.\n");

	exit(2);
}

chdir(dirname(__DIR__, 4));

require_once './include/cli_check.php';
require_once $config['base_path'] . '/plugins/thold/includes/functions.php';

$failures = 0;
$checks   = 0;

$check = function (bool $condition, string $message) use (&$failures, &$checks): void {
	$checks++;

	if (!$condition) {
		$failures++;
		fwrite(STDERR, "FAIL: $message\n");
	}
};

$host_id = (int) db_fetch_cell('SELECT id FROM host LIMIT 1');
$user_id = (int) db_fetch_cell('SELECT id FROM user_auth WHERE enabled = "on" ORDER BY id LIMIT 1');

if ($host_id === 0 || $user_id === 0) {
	fwrite(STDOUT, "SKIP: no host or enabled user_auth rows in database.\n");

	exit(0);
}

// Seed a stale zero count for the exact query hash used by thold_get_allowed_devices().
$count_sql = "SELECT COUNT(DISTINCT id)
			FROM (
				SELECT h.id
				FROM host AS h
				LEFT JOIN graph_local AS gl
				ON h.id = gl.host_id
				LEFT JOIN graph_templates AS gt
				ON gt.id = gl.graph_template_id
				LEFT JOIN host_template AS ht
				ON h.host_template_id = ht.id
				WHERE h.id = $host_id
			) AS rower";
$hash = md5($count_sql);

db_execute_prepared('REPLACE INTO user_auth_row_cache (user_id, class, hash, total_rows, time) VALUES (?, ?, ?, 0, NOW())', [$user_id, 'thold_device', $hash]);

try {
	$total_rows = 0;
	$hosts      = thold_get_allowed_devices("h.id = $host_id", 'description', '0,30', $total_rows, $user_id, 0);

	if (cacti_sizeof($hosts) === 1) {
		$check((int) $total_rows === 1, 'thold_get_allowed_devices() overrides stale cached 0 when host is returned');
	} else {
		fwrite(STDOUT, "SKIP: user $user_id has no permission on host $host_id.\n");
	}
} finally {
	db_execute_prepared('DELETE FROM user_auth_row_cache WHERE user_id = ? AND class = ? AND hash = ?', [$user_id, 'thold_device', $hash]);
}

if ($failures > 0) {
	fwrite(STDERR, "$failures/$checks checks failed.\n");

	exit(1);
}

fwrite(STDOUT, "OK: $checks/$checks device row-cache checks passed.\n");
