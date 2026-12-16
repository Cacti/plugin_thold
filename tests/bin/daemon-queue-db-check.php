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
 * Run the daemon queue helpers and thread assignment against a real database
 * (#889, #890). The unit suite checks the SQL these helpers build; this checks
 * what that SQL does on MariaDB or MySQL.
 *
 * It needs an installed Cacti with thold, and refuses to run unless
 * THOLD_DAEMON_DB_CHECK=1 is set and thold_data and plugin_thold_daemon_data
 * are empty, because thread assignment works on the whole table. It removes
 * every row it creates.
 *
 *   THOLD_DAEMON_DB_CHECK=1 php plugins/thold/tests/bin/daemon-queue-db-check.php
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

$check = function ($condition, $message) use (&$failures, &$checks) {
	$checks++;

	if (!$condition) {
		$failures++;
		print "FAIL: $message\n";
	}
};

$threads = function () {
	return array_map('intval', array_rekey(db_fetch_assoc('SELECT id, thread_id FROM thold_data ORDER BY id'), 'id', 'thread_id'));
};

$queued = function ($now) {
	return array_map(static function ($row) {
		return [(int) $row['id'], (int) $row['age']];
	}, db_fetch_assoc_prepared('SELECT id, ? - UNIX_TIMESTAMP(time) AS age FROM plugin_thold_daemon_data ORDER BY id, time', [$now]));
};

if ((int) db_fetch_cell('SELECT COUNT(*) FROM thold_data') > 0 || (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_daemon_data') > 0) {
	fwrite(STDERR, "thold_data or plugin_thold_daemon_data is not empty; refusing to run.\n");

	exit(2);
}

$host_base = (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM host') + 1000;
$hosts     = [$host_base + 1, $host_base + 2, $host_base + 3];
$dtr_base  = (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM data_template_rrd') + 1000;
$ldi_base  = (int) db_fetch_cell('SELECT COALESCE(MAX(local_data_id), 0) FROM data_template_data') + 1000;

// Thresholds 1-6: id => [host, thread]. 1-3 are queued; 4-6 test assignment.
$tholds = [
	1 => [$hosts[0], 1],
	2 => [$hosts[0], 1],
	3 => [$hosts[1], 2],
	4 => [$hosts[2], 0],
	5 => [$hosts[0], 0],
	6 => [$hosts[1], 5],
];

try {
	foreach ($hosts as $host_id) {
		$check(db_execute_prepared('INSERT INTO host (id, description, hostname, status) VALUES (?, ?, ?, 3)',
			[$host_id, 'daemon-check-' . $host_id, '192.0.2.' . ($host_id % 250)]), "create host $host_id");
	}

	foreach ($tholds as $id => [$host_id, $thread]) {
		$check(db_execute_prepared('INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES (?, ?, ?)',
			[$dtr_base + $id, $ldi_base + $id, 'traffic_in']), "create data source item $id");
		$check(db_execute_prepared('INSERT INTO data_template_data (local_data_id, rrd_step) VALUES (?, 300)',
			[$ldi_base + $id]), "create data source $id");
		$check(db_execute_prepared('INSERT INTO thold_data
			(id, name_cache, host_id, local_data_id, data_template_rrd_id, thread_id, thold_enabled, thold_per_enabled, tcheck)
			VALUES (?, ?, ?, ?, ?, ?, \'on\', \'on\', 1)',
			[$id, 'Daemon check ' . $id, $host_id, $ldi_base + $id, $dtr_base + $id, $thread]), "create threshold $id");
	}

	$now = (int) db_fetch_cell('SELECT UNIX_TIMESTAMP()');

	// Threshold 1 has a backlog of three samples plus one queued after the
	// cutoff; 2 and 3 have one each; 99 has no threshold.
	$queue = [[1, 300], [1, 200], [1, 100], [1, -100], [2, 50], [3, 50], [99, 50]];

	foreach ($queue as [$id, $age]) {
		$check(db_execute_prepared('INSERT INTO plugin_thold_daemon_data
			(poller_id, id, thread_id, rrd_reindexed, rrd_time_reindexed, time)
			VALUES (1, ?, 1, ?, ?, FROM_UNIXTIME(?))',
			[$id, json_encode(['traffic_in' => $age]), $now - $age, $now - $age]), "queue $id");
	}

	// Batches walk this thread's queue in id order within the limit.
	$check(thold_daemon_queue_batch_ids(1, $now, 0, 1) === [1], 'first batch of one is threshold 1');
	$check(thold_daemon_queue_batch_ids(1, $now, 1, 10) === [2], 'the next batch starts after threshold 1');
	$check(thold_daemon_queue_batch_ids(1, $now, 2, 10) === [], 'thread 1 has nothing after threshold 2');
	$check(thold_daemon_queue_batch_ids(2, $now, 0, 10) === [3], 'thread 2 sees only threshold 3');

	// Samples come oldest first and stop at the cutoff.
	$samples = thold_daemon_queue_samples([1], $now);
	$check(array_map('intval', array_column($samples, 'rrd_time_reindexed')) === [$now - 300, $now - 200, $now - 100], 'threshold 1 samples, oldest first, before the cutoff');
	db_execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
	db_execute('START TRANSACTION');
	$paged = iterator_to_array(thold_daemon_queue_sample_pages([1], $now, 2));
	db_execute('COMMIT');
	$check($paged === $samples, 'sample pages return exactly the same rows in chronological order');
	$check(cacti_sizeof($samples) && $samples[0]['name'] === 'traffic_in' && (int) $samples[0]['thold_id'] === 1, 'samples carry the threshold and data source columns');

	// Checks: one row per threshold, not one per queued sample.
	$checks_rows = thold_daemon_queue_checks(1, [1, 2]);
	$check(array_map('intval', array_column($checks_rows, 'id')) === [1, 2], 'one breach check per threshold');
	$check(cacti_sizeof($checks_rows) && $checks_rows[0]['hostname'] !== null, 'checks carry the device columns');

	// A rebalance moves threshold 1 to thread 2 mid-cycle; the rows thread 1
	// read are still removed, and the row queued after the cutoff stays.
	db_execute('UPDATE thold_data SET thread_id = 2 WHERE id = 1');
	$check(thold_daemon_queue_delete([1, 2], $now) === true, 'delete succeeds');
	$check($queued($now) === [[1, -100], [3, 50], [99, 50]], 'delete removes exactly the batch up to the cutoff');

	// Rows without a threshold are purged; the others stay.
	$check(thold_daemon_queue_purge_orphans() === 1, 'purge removes one orphaned row');
	$check($queued($now) === [[1, -100], [3, 50]], 'purge keeps rows that have a threshold');

	// Assignment: 6 is on a thread above the process count, 4 and 5 are
	// unassigned. 5 joins its device's thread, the others go to the least
	// loaded thread, and assigned thresholds do not move.
	db_execute('UPDATE thold_data SET thread_id = 1 WHERE id = 1');
	$check(thold_prime_distribution(2) === 3, 'three thresholds assigned');
	$after = $threads();
	$check($after[1] === 1 && $after[2] === 1 && $after[3] === 2, 'assigned thresholds keep their thread');
	$check($after[5] === 1, 'an unassigned threshold joins its device thread');
	$check($after[6] === 2, 'a threshold above the process count joins its device thread');
	$check($after[4] === 2, 'a new device goes to the least-loaded thread');
	$check(thold_prime_distribution(2) === 0, 'a second pass assigns nothing');

	// A changed process count reassigns everything, one thread per device.
	$check(thold_prime_distribution(1, true) === 6, 'a full reassignment assigns all six');
	$check(array_values(array_unique($threads())) === [1], 'one process means one thread');
	thold_prime_distribution(3, true);
	$after = $threads();
	$check($after[1] === $after[2] && $after[2] === $after[5], 'a device keeps one thread after reassignment');
	$check(min($after) >= 1 && max($after) <= 3, 'every threshold is on a thread within the process count');

	// The daemon checks the thresholds the poller checks: 7 left a template that
	// was disabled when it was made, 8 still follows that disabled template.
	foreach ([7 => '', 8 => 'on'] as $id => $template_enabled) {
		$check(db_execute_prepared('INSERT INTO thold_data
			(id, name_cache, host_id, local_data_id, data_template_rrd_id, thread_id, thold_template_id, template_enabled, thold_enabled, thold_per_enabled, tcheck)
			VALUES (?, ?, ?, ?, ?, 1, 5, ?, \'off\', \'on\', 1)',
			[$id, 'Daemon check ' . $id, $hosts[0], $ldi_base + 1, $dtr_base + 1, $template_enabled]), "create templated threshold $id");
	}

	$enabled = array_map('intval', array_column(db_fetch_assoc('SELECT td.id FROM thold_data AS td WHERE td.id IN (7, 8) AND ' . thold_enabled_sql()), 'id'));
	$check($enabled === [7], 'a threshold off its disabled template is enabled, one on it is not');
	$check(array_map('intval', array_column(thold_daemon_queue_checks(1, [7, 8]), 'id')) === [7], 'the daemon checks the enabled templated threshold only');
} finally {
	db_execute('DELETE FROM plugin_thold_daemon_data');
	db_execute('DELETE FROM thold_data');
	db_execute_prepared('DELETE FROM data_template_data WHERE local_data_id > ?', [$ldi_base]);
	db_execute_prepared('DELETE FROM data_template_rrd WHERE id > ?', [$dtr_base]);
	db_execute_prepared('DELETE FROM host WHERE id > ?', [$host_base]);
}

printf("%s: %d of %d checks passed\n", $failures ? 'FAIL' : 'OK', $checks - $failures, $checks);

exit($failures ? 1 : 0);
