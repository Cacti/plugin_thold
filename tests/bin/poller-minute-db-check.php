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
 * Reproduce the 22,000-switch, 176,000-source, one-minute poller lab.
 * Run from an installed disposable Cacti root with the Thold plugin enabled:
 * THOLD_POLLER_BENCHMARK=1 php plugins/thold/tests/bin/poller-minute-db-check.php 100000 sync 3
 * The dedicated thold_pr_qa schema must be empty of thresholds and samples.
 * All native poller rows are synthetic. Boost defers physical RRD writes.
 */
if (getenv('THOLD_POLLER_BENCHMARK') !== '1') {
	fwrite(STDERR, "Use an isolated Cacti installation with THOLD_POLLER_BENCHMARK=1.\n");
	exit(2);
}

require './include/cli_check.php';
foreach (['poller', 'dsstats', 'dsdebug', 'boost'] as $library) {
	require_once './lib/' . $library . '.php';
}
require_once './plugins/thold/includes/functions.php';
require_once './plugins/thold/includes/polling.php';

/**
 * Stop the benchmark when its QA scope or an observed result differs.
 *
 * @param bool $ok Whether the expected condition holds.
 * @param string $message Failure description.
 *
 * @return void
 */
function thold_switch_assert(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

thold_switch_assert(db_fetch_cell('SELECT DATABASE()') === 'thold_pr_qa', 'Wrong database');
$target = (int) ($argv[1] ?? 0);
$mode = $argv[2] ?? '';
$cycles = (int) ($argv[3] ?? 3);
thold_switch_assert(in_array($cycles, [1, 3], true), 'Use one or three cycles');
thold_switch_assert(in_array($target, [88000, 100000], true) && in_array($mode, ['enqueue', 'sync'], true), 'Invalid case');
foreach (['thold_data', 'poller_output', 'plugin_thold_daemon_data', 'notification_queue'] as $table) {
	thold_switch_assert((int) db_fetch_cell("SELECT COUNT(*) FROM $table") === 0, 'Unclean dataset: ' . $table);
}
$engine = db_fetch_cell("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='poller_output'");
thold_switch_assert(in_array($engine, ['MEMORY', 'InnoDB'], true), 'Unexpected poller output engine');
if ($engine === 'MEMORY') {
	thold_switch_assert(db_execute('ALTER TABLE poller_output ENGINE=InnoDB'), 'Could not make QA poller_output rollbackable');
}

// Generate the fixture using ordinary SQL on both engines.
$digits = '(SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
	UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
thold_switch_assert(db_execute('CREATE TEMPORARY TABLE qa_thold_source_seq (seq INT PRIMARY KEY)'), 'Could not create QA sequence');
thold_switch_assert(db_execute("INSERT INTO qa_thold_source_seq (seq)
	SELECT 1 + a.n + b.n * 10 + c.n * 100 + d.n * 1000 + e.n * 10000 + f.n * 100000
	FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d
	CROSS JOIN $digits e CROSS JOIN $digits f
	WHERE a.n + b.n * 10 + c.n * 100 + d.n * 1000 + e.n * 10000 + f.n * 100000 < 176000"), 'QA sequence seed failed');

db_execute('START TRANSACTION');
try {
	foreach ([
		'thold_daemon_enable' => $mode === 'enqueue' ? 'on' : '',
		'boost_rrd_update_enable' => 'on',
		'boost_rrd_update_system_enable' => 'on',
		'dsstats_enable' => '',
		'thold_notification_queue' => 'on',
		'thold_log_debug' => '',
		'thold_disable_all' => '',
		'alert_exempt' => '',
		'poller_interval' => '60',
	] as $key => $value) {
		set_config_option($key, $value);
	}

	thold_switch_assert(db_execute("INSERT INTO host (id, hostname, description, status)
		SELECT 900000 + seq, CONCAT('qa-switch-', seq), 'Switch fixture', 3 FROM qa_thold_source_seq WHERE seq <= 22000"), 'Device seed failed');

	thold_switch_assert(db_execute("INSERT INTO data_local (id, host_id)
		SELECT 3000000 + seq, 900001 + FLOOR((seq - 1)/8) FROM qa_thold_source_seq"), 'Source seed failed');

	// One independent local_data_id per metric per interface.
	$metric = "ELT(1 + MOD(seq - 1,4),'traffic_in','traffic_out','errors_in','errors_out')";
	thold_switch_assert(db_execute("INSERT INTO poller_item (local_data_id,host_id,rrd_name,rrd_path,rrd_num)
		SELECT 3000000 + seq, 900001 + FLOOR((seq - 1)/8), $metric,
		CONCAT('/nonexistent-qa-rrd/',seq,'.rrd'), 1 FROM qa_thold_source_seq"), 'Poller item seed failed');

	// Each switch monitors errors in both directions on both interfaces. For
	// the 100k variant also monitor traffic on interface 1 of 6,000 switches.
	$filter = 'MOD(seq - 1,4) IN (2,3)';
	if ($target === 100000) {
		$filter .= ' OR (seq <= 48000 AND MOD(seq - 1,8) IN (0,1))';
	}
	thold_switch_assert(db_execute("INSERT INTO data_template_rrd (id,local_data_id,data_source_name,data_source_type_id,rrd_maximum)
		SELECT 3000000 + seq, 3000000 + seq, $metric, 1, '1000000'
		FROM qa_thold_source_seq"), 'RRD metadata seed failed');
	thold_switch_assert(db_execute("INSERT INTO data_template_data (local_data_id,rrd_step)
		SELECT 3000000 + seq, 60 FROM qa_thold_source_seq"), 'Data template seed failed');
	thold_switch_assert(db_execute("INSERT INTO thold_data
		(id,name,name_cache,host_id,local_data_id,data_template_rrd_id,data_source_name,thread_id,thold_type,thold_hi,thold_low)
		SELECT 3000000 + seq, CONCAT('qa-switch-thold-',seq), CONCAT('qa-switch-thold-',seq),
		900001 + FLOOR((seq - 1)/8), 3000000 + seq, 3000000 + seq, $metric,
		1 + MOD(FLOOR((seq - 1)/8),4), 0, 90, 0
		FROM qa_thold_source_seq WHERE $filter"), 'Threshold seed failed');
	$counts = db_fetch_row('SELECT COUNT(*) AS thresholds, COUNT(DISTINCT local_data_id) AS distinct_sources,
		COUNT(DISTINCT host_id) AS switches, SUM(data_source_name LIKE "errors_%") AS errors FROM thold_data');
	thold_switch_assert((int) $counts['thresholds'] === $target && (int) $counts['distinct_sources'] === $target
		&& (int) $counts['switches'] === 22000 && (int) $counts['errors'] === 88000, 'Topology counts differ');
	$counts['rrd_metadata_rows'] = (int) db_fetch_cell('SELECT COUNT(*) FROM data_template_rrd WHERE id BETWEEN 3000001 AND 3176000');
	thold_switch_assert($counts['rrd_metadata_rows'] === 176000, 'Incomplete metadata fixture');
	echo 'topology=' . json_encode($counts) . PHP_EOL;

	$epoch = microtime(true);
	for ($cycle = 0; $cycle < $cycles; $cycle++) {
		$scheduled = $epoch + 60 * $cycle;
		while (($remaining = $scheduled - microtime(true)) > 0) {
			usleep((int) min(1000000, $remaining * 1000000));
		}
		$started = microtime(true);
		$stamp = (int) $scheduled;
		$pipe = false;
		$total_s = 0.0;
		$total_q = 0;
		$peak_mib = 0.0;
		for ($shard = 0; $shard < 4; $shard++) {
			$low = 3000001 + $shard * 44000;
			thold_switch_assert(db_execute_prepared("INSERT INTO poller_output (local_data_id,rrd_name,time,output)
				SELECT local_data_id, rrd_name, FROM_UNIXTIME(?), IF(rrd_name LIKE 'errors_%','1','42')
				FROM poller_item WHERE local_data_id BETWEEN ? AND ?", [$stamp, $low, $low + 43999]), 'Poller output seed failed');
			$before = (int) ($GLOBALS['database_total_queries'] ?? 0);
			memory_reset_peak_usage();
			$start = hrtime(true);
			process_poller_output($pipe);
			$seconds = (hrtime(true) - $start) / 1e9;
			$queries = (int) $GLOBALS['database_total_queries'] - $before;
			$memory = memory_get_peak_usage(true) / 1048576;
			thold_switch_assert((int) db_fetch_cell('SELECT COUNT(*) FROM poller_output') === 0, 'Cacti did not drain poller_output');
			$total_s += $seconds;
			$total_q += $queries;
			$peak_mib = max($peak_mib, $memory);
			printf("shard=%d devices=5500 sources=44000 seconds=%.3f sql_calls=%d php_peak_mib=%.1f\n", $shard + 1, $seconds, $queries, $memory);
		}

		$check_s = 0.0;
		$check_q = 0;
		if ($mode === 'enqueue') {
			$queued = db_fetch_row('SELECT COUNT(*) AS samples, COUNT(DISTINCT id) AS thresholds,
				COALESCE(SUM(JSON_VALID(rrd_reindexed)),0) AS valid FROM plugin_thold_daemon_data');
			thold_switch_assert((int) $queued['samples'] === $target && (int) $queued['thresholds'] === $target
				&& (int) $queued['valid'] === $target, 'Queue mismatch');
		} else {
			thold_switch_assert((int) db_fetch_cell("SELECT COUNT(*) FROM thold_data
				WHERE tcheck=1 AND lastread=IF(data_source_name LIKE 'errors_%','1','42')") === $target, 'Incorrect stored samples');
			$before = (int) $GLOBALS['database_total_queries'];
			$start = hrtime(true);
			$checked = thold_check_all_thresholds();
			$check_s = (hrtime(true) - $start) / 1e9;
			$check_q = (int) $GLOBALS['database_total_queries'] - $before;
			thold_switch_assert($checked === $target && (int) db_fetch_cell('SELECT COUNT(*) FROM thold_data WHERE tcheck = 1') === 0, 'Threshold check mismatch');
		}
		thold_switch_assert((int) db_fetch_cell('SELECT COUNT(*) FROM notification_queue') === 0, 'Unexpected notification');
		$phase_elapsed = microtime(true) - $started;
		printf("minute_tick=%d schedule_lag_s=%.3f elapsed_s=%.3f slack_s=%.3f overrun=%s\n", $cycle + 1, $started - $scheduled, $phase_elapsed, 60 - ($started - $scheduled) - $phase_elapsed, microtime(true) >= $scheduled + 60 ? 'yes' : 'no');
		if ($mode === 'enqueue') {
			db_execute('DELETE FROM plugin_thold_daemon_data');
		}
		printf("result thresholds=%d devices=22000 data_sources=176000 mode=%s core_and_hook_s=%.3f core_and_hook_sql=%d ingest_peak_mib=%.1f evaluate_s=%.3f evaluate_sql=%d\n",
			$target, $mode, $total_s, $total_q, $peak_mib, $check_s, $check_q);
	}
} finally {
	db_execute('ROLLBACK');
	db_execute('DROP TEMPORARY TABLE IF EXISTS qa_thold_source_seq');
	if ($engine === 'MEMORY') {
		db_execute('ALTER TABLE poller_output ENGINE=MEMORY');
	}
}
