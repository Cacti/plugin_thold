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
 * Have the real daemon worker, thold_process.php, send an alert whose text has
 * a <GRAPH> tag. thold_mail() calls get_timespan() for it, from lib/time.php,
 * which the worker did not load: the call was a fatal error and Cacti then
 * disabled the plugin.
 *
 * The alert goes to the notification queue, so no mail is sent. It needs an
 * installed Cacti with thold, and refuses to run unless THOLD_DAEMON_DB_CHECK=1
 * is set and thold_data and plugin_thold_daemon_data are empty. It removes the
 * rows it creates and restores the settings it changes.
 *
 *   THOLD_DAEMON_DB_CHECK=1 php plugins/thold/tests/bin/daemon-graph-alert-check.php
 */

if (getenv('THOLD_DAEMON_DB_CHECK') !== '1') {
	fwrite(STDERR, "Set THOLD_DAEMON_DB_CHECK=1 to run this check against a disposable database.\n");

	exit(2);
}

chdir(dirname(__DIR__, 4));

require_once './include/cli_check.php';

if ((int) db_fetch_cell('SELECT COUNT(*) FROM thold_data') > 0 || (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_daemon_data') > 0) {
	fwrite(STDERR, "thold_data or plugin_thold_daemon_data is not empty; refusing to run.\n");

	exit(2);
}

$host_id  = (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM host') + 1000;
$dtr_id   = (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM data_template_rrd') + 1000;
$ldi      = (int) db_fetch_cell('SELECT COALESCE(MAX(local_data_id), 0) FROM data_template_data') + 1000;
$queued   = (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM notification_queue');
$settings = ['thold_notification_queue' => 'on', 'thold_alert_text' => 'Errors on <HOSTNAME> <GRAPH>'];
$saved    = [];
$failures = [];
$worker   = null;

foreach ($settings as $name => $value) {
	$saved[$name] = db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$name]);
	set_config_option($name, $value);
}

try {
	db_execute_prepared('INSERT INTO host (id, description, hostname, status) VALUES (?, ?, ?, 3)',
		[$host_id, 'daemon-graph-alert-check', '192.0.2.2']);
	db_execute_prepared("INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES (?, ?, 'traffic_in')",
		[$dtr_id, $ldi]);
	db_execute_prepared('INSERT INTO data_template_data (local_data_id, rrd_step) VALUES (?, 300)', [$ldi]);

	// A high threshold of 10 that one queued sample of 100 breaches.
	db_execute_prepared("INSERT INTO thold_data
		(id, name_cache, host_id, local_data_id, local_graph_id, data_template_rrd_id, thread_id,
		thold_enabled, thold_per_enabled, thold_type, tcheck, thold_hi, thold_fail_trigger,
		notify_extra, notify_alert, thold_alert)
		VALUES (1, 'Graph alert check', ?, ?, 1, ?, 1, 'on', 'on', 0, 0, 10, 1, 'ops@example.org', 0, 0)",
		[$host_id, $ldi, $dtr_id]);
	db_execute("INSERT INTO plugin_thold_daemon_data (poller_id, id, thread_id, rrd_reindexed, rrd_time_reindexed, time)
		VALUES (1, 1, 1, '{\"traffic_in\":100}', UNIX_TIMESTAMP() - 60, NOW() - INTERVAL 60 SECOND)");

	$worker = proc_open([PHP_BINARY, 'plugins/thold/thold_process.php', '--thread=1'],
		[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

	$deadline = time() + 60;

	while (is_resource($worker) && time() < $deadline && proc_get_status($worker)['running']
		&& (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_daemon_data') > 0) {
		sleep(1);
	}

	// Let the worker finish the breach check that follows the queue read.
	sleep(2);

	if (!is_resource($worker) || !proc_get_status($worker)['running']) {
		$failures[] = 'the worker exited';
	}

	if (db_fetch_cell("SELECT status FROM plugin_config WHERE directory = 'thold'") != 1) {
		$failures[] = 'the plugin is no longer enabled';
	}

	if ((int) db_fetch_cell('SELECT thold_alert FROM thold_data WHERE id = 1') == 0) {
		$failures[] = 'the threshold did not enter the alert state';
	}

	if ((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM notification_queue WHERE id > ?', [$queued]) == 0) {
		$failures[] = 'no alert reached the notification queue';
	}
} finally {
	if (is_resource($worker)) {
		// SIGKILL rather than SIGTERM: the worker's SIGTERM handler logs a
		// WARNING, which the CI log check treats as a failure.
		proc_terminate($worker, 9);
		proc_close($worker);
	}

	foreach ($saved as $name => $value) {
		if ($value === false || $value === null) {
			db_execute_prepared('DELETE FROM settings WHERE name = ?', [$name]);
		} else {
			set_config_option($name, $value);
		}
	}

	// Re-enable the plugin if the worker's fatal error disabled it, so later
	// CI steps still run against an enabled thold.
	db_execute("UPDATE plugin_config SET status = 1 WHERE directory = 'thold' AND status = 4");

	db_execute_prepared('DELETE FROM notification_queue WHERE id > ?', [$queued]);
	db_execute("DELETE FROM processes WHERE tasktype = 'thold' AND taskname = 'child'");
	db_execute('DELETE FROM plugin_thold_daemon_data');
	db_execute('DELETE FROM thold_data');
	db_execute_prepared('DELETE FROM data_template_data WHERE local_data_id = ?', [$ldi]);
	db_execute_prepared('DELETE FROM data_template_rrd WHERE id = ?', [$dtr_id]);
	db_execute_prepared('DELETE FROM host WHERE id = ?', [$host_id]);
}

if ($failures) {
	print 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n";

	exit(1);
}

print "OK: the worker sent a <GRAPH> alert and the plugin stayed enabled\n";

exit(0);
