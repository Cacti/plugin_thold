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
 * Run the real daemon worker, thold_process.php, against a queued backlog
 * (#889). The worker is an entry point the unit suite cannot load; this
 * checks that it drains its queue in batches, stores the newest sample for
 * each threshold, and clears the check flag.
 *
 * It needs an installed Cacti with thold, and refuses to run unless
 * THOLD_DAEMON_DB_CHECK=1 is set and thold_data and plugin_thold_daemon_data
 * are empty. It removes every row it creates.
 *
 *   THOLD_DAEMON_DB_CHECK=1 php plugins/thold/tests/bin/daemon-worker-check.php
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

// More thresholds than one 1000-id batch, so the worker needs two batches.
$thresholds = 1200;
$samples    = 3;
$host_id    = (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM host') + 1000;
$dtr_base   = (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM data_template_rrd') + 1000;
$ldi_base   = (int) db_fetch_cell('SELECT COALESCE(MAX(local_data_id), 0) FROM data_template_data') + 1000;
$now        = (int) db_fetch_cell('SELECT UNIX_TIMESTAMP()');
$failures   = [];
$worker     = null;

try {
	db_execute_prepared('INSERT INTO host (id, description, hostname, status) VALUES (?, ?, ?, 3)',
		[$host_id, 'daemon-worker-check', '192.0.2.1']);

	foreach (array_chunk(range(1, $thresholds), 500) as $ids) {
		$dtr = $dtd = $td = $queue = [];

		foreach ($ids as $id) {
			$dtr[] = sprintf("(%d, %d, 'traffic_in')", $dtr_base + $id, $ldi_base + $id);
			$dtd[] = sprintf('(%d, 300)', $ldi_base + $id);
			// A high threshold the samples never reach, so no alert is sent.
			$td[]  = sprintf("(%d, 'Worker check %d', %d, %d, %d, 1, 'on', 'on', 0, 0, 1000000)",
				$id, $id, $host_id, $ldi_base + $id, $dtr_base + $id);

			// Oldest first; the newest sample's value is $id + 1.
			for ($s = $samples; $s >= 1; $s--) {
				$time    = $now - $s * 300;
				$queue[] = sprintf("(1, %d, 1, '%s', %d, FROM_UNIXTIME(%d))", $id, json_encode(['traffic_in' => $id + $s]), $time, $time);
			}
		}

		db_execute('INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES ' . implode(', ', $dtr));
		db_execute('INSERT INTO data_template_data (local_data_id, rrd_step) VALUES ' . implode(', ', $dtd));
		db_execute('INSERT INTO thold_data (id, name_cache, host_id, local_data_id, data_template_rrd_id, thread_id,
			thold_enabled, thold_per_enabled, thold_type, tcheck, thold_hi) VALUES ' . implode(', ', $td));
		db_execute('INSERT INTO plugin_thold_daemon_data (poller_id, id, thread_id, rrd_reindexed, rrd_time_reindexed, time) VALUES ' . implode(', ', $queue));
	}

	$worker = proc_open([PHP_BINARY, 'plugins/thold/thold_process.php', '--thread=1'],
		[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($worker)) {
		$failures[] = 'the worker did not start';
	} else {
		stream_set_blocking($pipes[2], false);

		$deadline = time() + 120;

		while (time() < $deadline && (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_daemon_data') > 0 && proc_get_status($worker)['running']) {
			sleep(1);
		}

		$errors = trim((string) stream_get_contents($pipes[2]));

		if ($errors !== '') {
			$failures[] = "the worker wrote to stderr:\n$errors";
		}

		if (!proc_get_status($worker)['running']) {
			$failures[] = 'the worker exited';
		}
	}

	$left    = (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_daemon_data');
	$newest  = (int) db_fetch_cell('SELECT COUNT(*) FROM thold_data WHERE lastread = id + 1');
	$pending = (int) db_fetch_cell('SELECT COUNT(*) FROM thold_data WHERE tcheck = 1');

	if ($left !== 0) {
		$failures[] = "$left queued rows were not processed";
	}

	if ($newest !== $thresholds) {
		$failures[] = "$newest of $thresholds thresholds stored their newest sample";
	}

	if ($pending !== 0) {
		$failures[] = "$pending thresholds still wait for a breach check";
	}
} finally {
	if (is_resource($worker)) {
		// SIGKILL rather than SIGTERM: the worker's SIGTERM handler logs a
		// WARNING, which the CI log check treats as a failure.
		proc_terminate($worker, 9);
		proc_close($worker);
	}

	db_execute("DELETE FROM processes WHERE tasktype = 'thold' AND taskname = 'child'");
	db_execute('DELETE FROM plugin_thold_daemon_data');
	db_execute('DELETE FROM thold_data');
	db_execute_prepared('DELETE FROM data_template_data WHERE local_data_id > ?', [$ldi_base]);
	db_execute_prepared('DELETE FROM data_template_rrd WHERE id > ?', [$dtr_base]);
	db_execute_prepared('DELETE FROM host WHERE id = ?', [$host_id]);
}

if ($failures) {
	print 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n";

	exit(1);
}

printf("OK: the worker drained %d queued rows for %d thresholds\n", $thresholds * $samples, $thresholds);

exit(0);
