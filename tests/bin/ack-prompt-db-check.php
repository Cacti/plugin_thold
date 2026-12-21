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
 * It creates a threshold on a new graph and two users: one with the thold.php
 * realm and one without. The prompt must show the threshold name to the first
 * and "Threshold unavailable." to the second, so both branches run. The prompt's
 * footer closes the database connection, so each prompt renders in a child
 * process and this process removes the rows it created.
 *
 * It refuses to run unless THOLD_DAEMON_DB_CHECK=1 is set and thold_data is empty.
 *
 *   THOLD_DAEMON_DB_CHECK=1 php plugins/thold/tests/bin/ack-prompt-db-check.php
 */

if (getenv('THOLD_DAEMON_DB_CHECK') !== '1') {
	fwrite(STDERR, "Set THOLD_DAEMON_DB_CHECK=1 to run this check against a disposable database.\n");

	exit(2);
}

chdir(dirname(__DIR__, 4));

require_once './include/cli_check.php';

$render_user = null;
$render_id   = null;

foreach (array_slice($argv, 1) as $arg) {
	if (str_starts_with($arg, '--render-user=')) {
		$render_user = (int) substr($arg, 14);
	} elseif (str_starts_with($arg, '--render-threshold=')) {
		$render_id = (int) substr($arg, 19);
	}
}

if ($render_user !== null && $render_id !== null) {
	// Child process: print the prompt as this user.
	require_once $config['base_path'] . '/plugins/thold/includes/functions.php';
	require_once $config['base_path'] . '/plugins/thold/includes/threshold_api.php';

	// The CLI bootstrap omits the request URI and session options used by the prompt's footer.
	$_SERVER['REQUEST_URI']      ??= $config['url_path'] . 'plugins/thold/thold_graph.php?action=ack';
	$config['cacti_session_name'] ??= 'Cacti';
	$config['cookie_options']     ??= ['use_cookies' => false, 'read_and_close' => true];
	set_request_var('header', 'false');
	$_SESSION['sess_user_id'] = $render_user;

	// The prompt's footer starts a session to clear the page messages. In the CLI any output
	// before that counts as headers sent, so session_name()/session_start() warn and the CI
	// log scan fails. Buffer the page until the footer is done.
	ob_start();

	thold_threshold_ack_prompt($render_id);

	ob_end_flush();

	exit(0);
}

if ((int) db_fetch_cell('SELECT COUNT(*) FROM thold_data') > 0) {
	fwrite(STDERR, "thold_data is not empty; refusing to run.\n");

	exit(2);
}

$realm_id = (int) db_fetch_cell("SELECT id + 100 FROM plugin_realms WHERE file = 'thold.php' AND plugin = 'thold' LIMIT 1");

if ($realm_id <= 100) {
	fwrite(STDERR, "FAIL: the thold.php realm is not registered; is the thold plugin installed?\n");

	exit(1);
}

$base       = 900000 + (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM host');
$host_id    = $base;
$graph_id   = $base;
$dtr_id     = $base;
$ldi        = $base;
$thold_id   = $base;
$user_allow = $base;
$user_deny  = $base + 1;
$name_cache = 'ack-prompt-db-check';
$failures   = [];

$render = static function (int $user_id) use ($thold_id): string {
	$cmd = [PHP_BINARY, __FILE__, "--render-user=$user_id", "--render-threshold=$thold_id"];
	$env = ['THOLD_DAEMON_DB_CHECK' => '1'] + getenv();
	$p   = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);

	if (!is_resource($p)) {
		return '';
	}

	$out = (string) stream_get_contents($pipes[1]);
	stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($p);

	return $out;
};

try {
	db_execute_prepared('INSERT INTO host (id, description, hostname, status) VALUES (?, ?, ?, 3)', [$host_id, $name_cache, '192.0.2.3']);
	db_execute_prepared('INSERT INTO graph_local (id, host_id) VALUES (?, ?)', [$graph_id, $host_id]);
	db_execute_prepared('INSERT INTO graph_templates_graph (local_graph_id, title_cache) VALUES (?, ?)', [$graph_id, $name_cache]);
	db_execute_prepared("INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES (?, ?, 'traffic_in')", [$dtr_id, $ldi]);
	db_execute_prepared('INSERT INTO data_template_data (local_data_id, rrd_step) VALUES (?, 300)', [$ldi]);
	db_execute_prepared("INSERT INTO thold_data
		(id, name_cache, host_id, local_data_id, local_graph_id, data_template_rrd_id, thread_id,
		thold_enabled, thold_per_enabled, thold_type, tcheck, thold_hi, thold_fail_trigger)
		VALUES (?, ?, ?, ?, ?, ?, 1, 'on', 'on', 0, 0, 10, 1)",
		[$thold_id, $name_cache, $host_id, $ldi, $graph_id, $dtr_id]);

	foreach ([$user_allow, $user_deny] as $uid) {
		db_execute_prepared("INSERT INTO user_auth
			(id, username, password, realm, full_name, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates)
			VALUES (?, ?, '', 0, 'ack check', 'on', 1, 1, 1, 1)",
			[$uid, "ack-check-$uid"]);
	}

	db_execute_prepared('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (?, ?)', [$realm_id, $user_allow]);

	$html = $render($user_allow);

	if (!str_contains($html, html_escape($name_cache)) || !str_contains($html, "name='action' value='ack_confirm'")) {
		$failures[] = 'a user with the thold.php realm did not get the acknowledgement prompt';
	}

	$html = $render($user_deny);

	if (!str_contains($html, 'Threshold unavailable.') || str_contains($html, "value='ack_confirm'")) {
		$failures[] = 'a user without the thold.php realm did not get the unavailable message';
	}
} finally {
	db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id IN (?, ?)', [$user_allow, $user_deny]);
	db_execute_prepared('DELETE FROM user_auth WHERE id IN (?, ?)', [$user_allow, $user_deny]);
	db_execute_prepared('DELETE FROM thold_data WHERE id = ?', [$thold_id]);
	db_execute_prepared('DELETE FROM data_template_data WHERE local_data_id = ?', [$ldi]);
	db_execute_prepared('DELETE FROM data_template_rrd WHERE id = ?', [$dtr_id]);
	db_execute_prepared('DELETE FROM graph_templates_graph WHERE local_graph_id = ?', [$graph_id]);
	db_execute_prepared('DELETE FROM graph_local WHERE id = ?', [$graph_id]);
	db_execute_prepared('DELETE FROM host WHERE id = ?', [$host_id]);
}

if ($failures !== []) {
	foreach ($failures as $failure) {
		fwrite(STDERR, "FAIL: $failure.\n");
	}

	exit(1);
}

fwrite(STDOUT, "OK: thold_threshold_ack_prompt() showed the prompt to a permitted user and the unavailable message to another.\n");
