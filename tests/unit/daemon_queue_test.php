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

/**
 * The daemon queue helpers and thread assignment (#889, #890).
 *
 * Workers read their queue in bounded batches, check each threshold once,
 * and delete exactly the rows they read. Thread assignment only touches
 * unassigned thresholds. tests/bin/daemon-queue-db-check.php runs the same
 * helpers against a real database.
 */

function thold_test_daemon_queue_lastCall($fn) {
		$calls = CactiStubs::callsTo($fn);
	
		expect($calls)->not->toBeEmpty();
	
		return end($calls);

}

function thold_test_daemon_queue_flat($sql) {
		return preg_replace('/\s+/', ' ', $sql);

}

function thold_test_daemon_queue_worker($taskid, $pid, $last_update) {
		return ['taskid' => $taskid, 'pid' => $pid, 'last_update' => date('Y-m-d H:i:s', $last_update)];

}

beforeEach(function () {
		$GLOBALS['config']['poller_id'] = 3;
	
});

it('the poller filter applies only to remote storage', function () {
		expect(thold_daemon_queue_poller_filter())->toBe(['', []]);

		CactiStubs::$configOptions['remote_storage_method'] = 1;

		expect(thold_daemon_queue_poller_filter())->toBe([' AND tdd.poller_id = ?', [3]]);
	
});

it('batch ids walk the thread queue in bounded steps', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => '7'], ['id' => '12']]);

		expect(thold_daemon_queue_batch_ids(2, 1700000000, 5, 250))->toBe([7, 12]);

		$call = thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared');
		$sql  = thold_test_daemon_queue_flat($call['sql']);

		expect($sql)->toContain('WHERE td.thread_id = ? AND tdd.time <= FROM_UNIXTIME(?) AND tdd.id > ?');
		expect($sql)->toContain('ORDER BY tdd.id LIMIT 250');
		expect($call['params'])->toBe([2, 1700000000, 5]);
	
});

it('batch ids use the default batch and the poller on remote storage', function () {
		CactiStubs::$configOptions['remote_storage_method'] = 1;

		expect(thold_daemon_queue_batch_ids(1, 100, 0))->toBe([]);

		$call = thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared');

		expect(thold_test_daemon_queue_flat($call['sql']))->toContain('AND tdd.poller_id = ? ORDER BY tdd.id LIMIT 1000');
		expect($call['params'])->toBe([1, 100, 0, 3]);
	
});

it('batch ids survive a failed query and a non positive limit', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		expect(thold_daemon_queue_batch_ids(1, 100, 0, 0))->toBe([]);
		expect(thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared')['sql'])->toContain('LIMIT 1');
	
});

it('samples are read for the batch oldest first', function () {
		$rows = [['id' => 7, 'thold_id' => 7], ['id' => 7, 'thold_id' => 7]];
		CactiStubs::willReturn('db_fetch_assoc_prepared', $rows);

		expect(thold_daemon_queue_samples([7, 12], 1700000000))->toBe($rows);

		$call = thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared');
		$sql  = thold_test_daemon_queue_flat($call['sql']);

		expect($sql)->toContain('WHERE tdd.id IN (?, ?) AND tdd.time <= FROM_UNIXTIME(?)');
		expect($sql)->toContain("AND dtr.data_source_name != '' ORDER BY tdd.time, tdd.id");
		expect($sql)->not->toContain('thread_id');
		expect($call['params'])->toBe([7, 12, 1700000000]);
	
});

it('samples respect the remote poller and skip empty batches', function () {
		expect(thold_daemon_queue_samples([], 100))->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);

		CactiStubs::$configOptions['remote_storage_method'] = 1;
		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		expect(thold_daemon_queue_samples([4], 100))->toBeFalse();
		expect(thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared')['params'])->toBe([4, 100, 3]);
	
});

it('checks return one row per threshold', function () {
		$rows = [['id' => 7], ['id' => 12]];
		CactiStubs::willReturn('db_fetch_assoc_prepared', $rows);

		expect(thold_daemon_queue_checks(2, [7, 12]))->toBe($rows);

		$call = thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared');
		$sql  = thold_test_daemon_queue_flat($call['sql']);

		expect($sql)->toContain('FROM thold_data AS td LEFT JOIN host AS h ON td.host_id = h.id WHERE td.id IN (?, ?) AND td.thread_id = ?');
		expect($sql)->toContain("td.tcheck = 1 AND h.status = 3 ORDER BY td.id");
		expect($sql)->not->toContain('plugin_thold_daemon_data');
		expect($call['params'])->toBe([7, 12, 2]);
	
});

it('the device columns that the evaluator reuses are selected', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', []);

		thold_daemon_queue_checks(2, [7]);

		$selected = explode(' FROM ', thold_test_daemon_queue_flat(thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared')['sql']))[0];
		$reused   = thold_evaluation_device(['id' => 7, 'host_id' => 2, 'status' => 3]);

		foreach (array_diff(array_keys($reused), ['id', 'thold_id']) as $column) {
			expect($selected)->toMatch('/\\bh\\.' . $column . '\\b/');
		}
	
});

it('checks skip empty batches and survive a failed query', function () {
		expect(thold_daemon_queue_checks(1, []))->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);

		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		expect(thold_daemon_queue_checks(1, [4]))->toBe([]);
	
});

it('delete removes exactly the batch up to the cutoff', function () {
		expect(thold_daemon_queue_delete([7, 12], 1700000000))->toBeTrue();

		$call = thold_test_daemon_queue_lastCall('db_execute_prepared');
		$sql  = thold_test_daemon_queue_flat($call['sql']);

		expect(trim($sql))->toBe('DELETE tdd FROM plugin_thold_daemon_data AS tdd WHERE tdd.id IN (?, ?) AND tdd.time <= FROM_UNIXTIME(?)');
		expect($call['params'])->toBe([7, 12, 1700000000]);
	
});

it('delete skips empty batches and reports failure', function () {
		expect(thold_daemon_queue_delete([], 100))->toBeTrue();
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);

		CactiStubs::$configOptions['remote_storage_method'] = 1;
		CactiStubs::willReturn('db_execute_prepared', false);

		expect(thold_daemon_queue_delete([4], 100))->toBeFalse();
		expect(trim(thold_test_daemon_queue_lastCall('db_execute_prepared')['sql']))->toEndWith('AND tdd.poller_id = ?');
		expect(thold_test_daemon_queue_lastCall('db_execute_prepared')['params'])->toBe([4, 100, 3]);
	
});

it('purge reads orphans then deletes them by id', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => '99'], ['id' => '104']]);
		CactiStubs::willReturn('db_affected_rows', 4);

		expect(thold_daemon_queue_purge_orphans(50))->toBe(4);

		expect(thold_test_daemon_queue_flat(thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared')['sql']))->toContain('LEFT JOIN thold_data AS td ON td.id = tdd.id WHERE td.id IS NULL LIMIT 50');
		expect(CactiStubs::callsTo('db_execute'))->toBe([]);

		$delete = thold_test_daemon_queue_lastCall('db_execute_prepared');

		expect(trim(thold_test_daemon_queue_flat($delete['sql'])))->toBe('DELETE FROM plugin_thold_daemon_data WHERE id IN (?, ?)');
		expect($delete['params'])->toBe([99, 104]);
	
});

it('purge without orphans writes nothing', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		expect(thold_daemon_queue_purge_orphans(0))->toBe(0);
		expect(thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared')['sql'])->toContain('LIMIT 1');
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	
});

it('assignment with every threshold placed only reads', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [
			['thread_id' => 1, 'total' => 5],
			['thread_id' => 4, 'total' => 7],
		]);

		expect(thold_prime_distribution('4'))->toBe(0);

		expect(CactiStubs::callsTo('db_fetch_assoc'))->toHaveCount(1);
		expect(CactiStubs::callsTo('db_execute'))->toBe([]);
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	
});

it('a changed process count reassigns everything', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [['host_id' => 10], ['host_id' => 20]]);
		CactiStubs::willReturn('db_affected_rows', 3);
		CactiStubs::willReturn('db_affected_rows', 4);

		expect(thold_prime_distribution(2, true))->toBe(7);

		expect(thold_test_daemon_queue_lastCall('db_execute')['sql'])->toBe('UPDATE thold_data SET thread_id = 0');
		expect(CactiStubs::callsTo('db_fetch_assoc'))->toHaveCount(1);

		$assignments = array_map(static function ($call) {
			return $call['params'];
		}, CactiStubs::callsTo('db_execute_prepared'));

		expect($assignments)->toBe([[1, 10], [2, 20]]);
	
});

it('unassigned thresholds join their device or the least loaded thread', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [
			['thread_id' => 0, 'total' => 52],
			['thread_id' => 1, 'total' => 50],
			['thread_id' => 2, 'total' => 10],
			['thread_id' => 3, 'total' => 40],
			['thread_id' => 9, 'total' => 1],
		]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [
			['host_id' => 10], ['host_id' => 20], ['host_id' => 30], ['host_id' => 40],
		]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT host_id, MIN(thread_id)', [
			['host_id' => 10, 'thread_id' => 3],
		]);

		// Rows each per-device update assigns: host 10, 20, 30, 40.
		foreach ([2, 45, 5, 1] as $affected) {
			CactiStubs::willReturn('db_affected_rows', $affected);
		}

		expect(thold_prime_distribution(3))->toBe(53);

		$updates = CactiStubs::callsTo('db_execute_prepared');

		expect(thold_test_daemon_queue_flat($updates[0]['sql']))->toContain('SET thread_id = 0 WHERE thread_id > ?');
		expect($updates[0]['params'])->toBe([3]);

		$assignments = array_map(static function ($call) {
			return $call['params'];
		}, array_slice($updates, 1));

		// Host 10 keeps thread 3. Host 20 goes to thread 2 (10 thresholds),
		// which then holds 55, so host 30 goes to thread 3 (42) and host 40
		// to thread 3 again (47 against 50 and 55).
		expect($assignments)->toBe([[3, 10], [2, 20], [3, 30], [3, 40]]);
		expect(thold_test_daemon_queue_flat(end($updates)['sql']))->toContain('WHERE host_id = ? AND thread_id = 0');
	
});

it('unassigned thresholds need no reset and may already be gone', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [['thread_id' => 0, 'total' => 1]]);

		expect(thold_prime_distribution(2))->toBe(0);
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	
});

it('a zero process count still assigns to one thread', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [['thread_id' => 0, 'total' => 1]]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [['host_id' => 5]]);

		expect(thold_prime_distribution(0))->toBe(1);
		expect(thold_test_daemon_queue_lastCall('db_execute_prepared')['params'])->toBe([1, 5]);
	
});

it('the heartbeat plan checks every worker and relaunches only free slots', function () {
		$now   = 1700000000;
		$procs = [
			thold_test_daemon_queue_worker(1, 101, $now),
			thold_test_daemon_queue_worker(2, 102, $now),
			thold_test_daemon_queue_worker(3, 103, $now - 600),
			thold_test_daemon_queue_worker(4, 104, $now),
		];

		$plan = thold_daemon_worker_plan($procs, 4, $now, function ($pid) {
			return $pid !== 102;
		});

		expect(array_column($plan['dead'], 'pid'))->toBe([102]);
		expect(array_column($plan['hung'], 'pid'))->toBe([103]);
		expect($plan['surplus'])->toBe([]);
		expect($plan['launch'])->toBe([2, 3]);
	
});

it('the heartbeat plan follows the configured thread count', function () {
		$now     = 1700000000;
		$running = function ($pid) {
			return true;
		};
		$procs   = [thold_test_daemon_queue_worker(1, 101, $now), thold_test_daemon_queue_worker(2, 102, $now), thold_test_daemon_queue_worker(3, 103, $now)];

		$shrink = thold_daemon_worker_plan($procs, 2, $now, $running);
		expect(array_column($shrink['surplus'], 'pid'))->toBe([103]);
		expect($shrink['launch'])->toBe([]);

		$grow = thold_daemon_worker_plan($procs, '5', $now, $running);
		expect($grow['surplus'])->toBe([]);
		expect($grow['launch'])->toBe([4, 5]);
	
});

it('worker liveness uses whichever posix check exists', function () {
		if (!function_exists('posix_getpgid') || !function_exists('posix_kill')) {
			$this->markTestSkipped('posix is not available');
		}

		$only = fn (string $available) => fn (string $function) => $function === $available;

		expect(thold_daemon_worker_running(getmypid()))->toBeTrue();
		expect(thold_daemon_worker_running(getmypid(), $only('posix_kill')))->toBeTrue();
		expect(thold_daemon_worker_running(2147483646, $only('posix_kill')))->toBeFalse();
		expect(thold_daemon_worker_running(2147483646, $only('none')))->toBeTrue();
	
});

it('registration rejects central remotes and leaves busy slots alone', function () {
		expect(thold_daemon_register('parent', 0))->toBeFalse();
		expect(thold_daemon_register('child', 1))->toBeFalse();
		expect(CactiStubs::callsTo('register_process_start'))->toBe([]);

		CactiStubs::$configOptions['remote_storage_method'] = 1;
		CactiStubs::willReturn('register_process_start', false);
		expect(thold_daemon_register('parent', 0))->toBeFalse();
		expect(thold_test_daemon_queue_lastCall('register_process_start')['params'])->toBe(['thold', 'parent_3', 0, 99999999]);
		expect(CactiStubs::callsTo('unregister_process'))->toBe([]);

		expect(thold_daemon_register('child', 1))->toBeTrue();
		expect(thold_test_daemon_queue_lastCall('register_process_start')['params'])->toBe(['thold', 'child_3', 1, 99999999]);

		$GLOBALS['config']['poller_id'] = 1;
		expect(thold_daemon_register('child', 1))->toBeTrue();
		expect(thold_test_daemon_queue_lastCall('register_process_start')['params'])->toBe(['thold', 'child', 1, 99999999]);
	
});

it('remote startup and orphan removal stay on one collector', function () {
		CactiStubs::$configOptions['remote_storage_method'] = 1;
		thold_daemon_reset_queue();
		expect(CactiStubs::callsTo('db_execute'))->toBe([]);
		expect(thold_test_daemon_queue_lastCall('db_execute_prepared')['sql'])->toContain('WHERE poller_id = ?');
		expect(thold_test_daemon_queue_lastCall('db_execute_prepared')['params'])->toBe([3]);

		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 5]]);
		thold_daemon_queue_purge_orphans();
		expect(thold_test_daemon_queue_lastCall('db_fetch_assoc_prepared')['params'])->toBe([3]);
		expect(thold_test_daemon_queue_lastCall('db_execute_prepared')['params'])->toBe([5, 3]);
		expect(thold_test_daemon_queue_lastCall('db_execute_prepared')['sql'])->toContain('AND poller_id = ?');

		CactiStubs::$configOptions['remote_storage_method'] = 0;
		$GLOBALS['config']['poller_id'] = 1;
		thold_daemon_reset_queue();
		expect(thold_test_daemon_queue_lastCall('db_execute')['sql'])->toBe('TRUNCATE TABLE plugin_thold_daemon_data');
	
});

it('each daemon cycle reads the settings again', function () {
		$GLOBALS['config']['config_options_array'] = ['thold_disable_all' => ''];

		thold_daemon_forget_settings();

		expect($GLOBALS['config']['config_options_array'])->toBe([]);
		expect(file_get_contents(dirname(__DIR__, 2) . '/thold_process.php'))->toMatch('/while \(true\) \{\s+if \(thold_db_connection\(\)\) \{\s+thold_daemon_forget_settings\(\);/');
});
