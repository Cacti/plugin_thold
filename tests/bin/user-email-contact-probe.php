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
 * Runs thold_user_admin_setup_sql_save() for an existing user with the
 * email address given as the first argument, using the real Cacti request and
 * form validation functions, and prints as JSON whether a form error was
 * raised and which contact was stored. Run by
 * tests/integration/user_email_contact_test.php; it needs an installed Cacti with
 * thold, and rolls back everything it writes.
 */

chdir(dirname(__DIR__, 4));

require_once './include/cli_check.php';
require_once $config['base_path'] . '/plugins/thold/setup.php';

$user_id  = (int) db_fetch_cell('SELECT MIN(id) FROM user_auth');
$_SESSION = [];

set_request_var('email_address', $argv[1] ?? '');

db_execute('START TRANSACTION');

$save = thold_user_admin_setup_sql_save(['id' => $user_id]);

$result = [
	'error'   => is_error_message(),
	'id'      => $save['id'] ?? null,
	'contact' => db_fetch_cell_prepared('SELECT data
		FROM plugin_thold_contacts
		WHERE type = "email"
		AND user_id = ?',
		[$user_id]),
];

db_execute('ROLLBACK');

$result['user_id'] = $user_id;

print json_encode($result) . "\n";
