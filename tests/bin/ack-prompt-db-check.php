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
 * Verify thold_threshold_ack_prompt() against a real Cacti database (#1051).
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
require_once $config['base_path'] . '/plugins/thold/includes/threshold_api.php';

$row = db_fetch_row('SELECT id, name_cache FROM thold_data LIMIT 1');

if (!cacti_sizeof($row)) {
	fwrite(STDOUT, "SKIP: no thold_data rows in database.\n");

	exit(0);
}

$thold_id   = (int) $row['id'];
$name_cache = (string) $row['name_cache'];
$user_id    = (int) db_fetch_cell("SELECT id FROM user_auth WHERE enabled = 'on' ORDER BY id LIMIT 1");

if ($user_id === 0) {
	fwrite(STDOUT, "SKIP: no enabled user_auth rows in database.\n");

	exit(0);
}

// The CLI bootstrap omits the request URI and session options used by the prompt's footer.
$_SERVER['REQUEST_URI']      ??= $config['url_path'] . 'plugins/thold/thold_graph.php?action=ack';
$config['cacti_session_name'] ??= 'Cacti';
$config['cookie_options']     ??= ['use_cookies' => false, 'read_and_close' => true];
set_request_var('header', 'false');
$_SESSION['sess_user_id'] = $user_id;

// Rendering the footer can close both the session and the database connection.
$allowed = api_user_realm_auth('thold.php') && is_thold_allowed($thold_id);

ob_start();
thold_threshold_ack_prompt($thold_id);
$html = (string) ob_get_clean();

if ($allowed) {
	if (!str_contains($html, html_escape($name_cache)) || !str_contains($html, "name='action' value='ack_confirm'")) {
		fwrite(STDERR, "FAIL: thold_threshold_ack_prompt() did not render expected prompt for threshold $thold_id.\n");

		exit(1);
	}
} else {
	if (!str_contains($html, 'Threshold unavailable.')) {
		fwrite(STDERR, "FAIL: thold_threshold_ack_prompt() did not render unavailable message for unauthorized threshold $thold_id.\n");

		exit(1);
	}
}

fwrite(STDOUT, "OK: thold_threshold_ack_prompt() rendered expected markup for threshold $thold_id.\n");
