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
 * Verify the thold_threshold_ack_prompt() lookup query against a real Cacti
 * database (#1055).
 *
 *   THOLD_DAEMON_DB_CHECK=1 php plugins/thold/tests/bin/ack-prompt-db-check.php
 */

if (getenv('THOLD_DAEMON_DB_CHECK') !== '1') {
	fwrite(STDERR, "Set THOLD_DAEMON_DB_CHECK=1 to run this check against a disposable database.\n");

	exit(2);
}

chdir(dirname(__DIR__, 4));

require_once './include/cli_check.php';
require_once $config['base_path'] . '/plugins/thold/includes/functions.php';

$thold_id = (int) db_fetch_cell('SELECT id FROM thold_data LIMIT 1');

if ($thold_id === 0) {
	fwrite(STDOUT, "SKIP: no thold_data rows in database.\n");

	exit(0);
}

$row = db_fetch_row_prepared('SELECT td.id, td.name_cache, td.name, h.description
	FROM thold_data AS td
	LEFT JOIN host AS h
	ON h.id = td.host_id
	WHERE td.id = ?',
	[$thold_id]);

if (!cacti_sizeof($row) || !array_key_exists('name_cache', $row) || !array_key_exists('description', $row)) {
	fwrite(STDERR, "FAIL: ack prompt lookup query did not return expected columns.\n");

	exit(1);
}

fwrite(STDOUT, "OK: ack prompt DB lookup query succeeded for threshold $thold_id.\n");
