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
 * Verify thold_get_allowed_devices() returns live COUNT(*) totals after a
 * host status change against a real Cacti database (#1051).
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

$host = db_fetch_row('SELECT id, status FROM host LIMIT 1');

if (!cacti_sizeof($host)) {
	fwrite(STDOUT, "SKIP: no host rows in database.\n");

	exit(0);
}

$host_id         = (int) $host['id'];
$original_status = (int) $host['status'];
$target_status   = $original_status === 1 ? 3 : 1;

$liveCount = static function (int $status) : int {
	return (int) db_fetch_cell_prepared('SELECT COUNT(DISTINCT id) FROM host WHERE status = ?', [$status]);
};

try {
	$total_rows = 0;
	thold_get_allowed_devices("h.status = $target_status", 'description', '0,30', $total_rows, -1, 0);
	$initial_count = $liveCount($target_status);
	$check((int) $total_rows === $initial_count, 'initial total_rows matches live COUNT(*)');

	db_execute_prepared('UPDATE host SET status = ? WHERE id = ?', [$target_status, $host_id]);

	$total_rows = 0;
	thold_get_allowed_devices("h.status = $target_status", 'description', '0,30', $total_rows, -1, 0);
	$updated_count = $liveCount($target_status);
	$check($updated_count === $initial_count + 1, 'changing one host increases the live count by one');
	$check((int) $total_rows === $updated_count, 'updated total_rows matches live COUNT(*) after host status change');
} finally {
	db_execute_prepared('UPDATE host SET status = ? WHERE id = ?', [$original_status, $host_id]);
	$restored = db_fetch_cell_prepared('SELECT status FROM host WHERE id = ?', [$host_id]);
	$check(is_numeric($restored) && (int) $restored === $original_status, 'original host status restored');
}

if ($failures > 0) {
	fwrite(STDERR, "$failures/$checks checks failed.\n");

	exit(1);
}

fwrite(STDOUT, "OK: $checks/$checks live device count checks passed.\n");
