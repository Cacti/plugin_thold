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

uses(TestCase::class);

/**
 * The daemon queue helpers and thread assignment (#889, #890).
 *
 * Workers read their queue in bounded batches, check each threshold once,
 * and delete exactly the rows they read. Thread assignment only touches
 * unassigned thresholds. tests/bin/daemon-queue-db-check.php runs the same
 * helpers against a real database.
 */

function daemon_queue_lastCall($fn) {
	$calls = CactiStubs::callsTo($fn);

	PHPUnit\Framework\Assert::assertNotEmpty($calls, "no call to $fn");

	return end($calls);
}

function daemon_queue_flat($sql) {
	return preg_replace('/\s+/', ' ', $sql);
}

function daemon_queue_worker($taskid, $pid, $last_update) {
	return ['taskid' => $taskid, 'pid' => $pid, 'last_update' => date('Y-m-d H:i:s', $last_update)];
}

beforeEach(function (): void {
$GLOBALS['config']['poller_id'] = 3;
});

test('the poller filter applies only to remote storage', function (): void {
	$this->assertSame(['', []], thold_daemon_queue_poller_filter());

	CactiStubs::$configOptions['remote_storage_method'] = 1;

	$this->assertSame([' AND tdd.poller_id = ?', [3]], thold_daemon_queue_poller_filter());
});

test('batch ids walk the thread queue in bounded steps', function (): void {
	CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => '7'], ['id' => '12']]);

	$this->assertSame([7, 12], thold_daemon_queue_batch_ids(2, 1700000000, 5, 250));

	$call = daemon_queue_lastCall('db_fetch_assoc_prepared');
	$sql  = daemon_queue_flat($call['sql']);

	$this->assertStringContainsString('WHERE td.thread_id = ? AND tdd.time <= FROM_UNIXTIME(?) AND tdd.id > ?', $sql);
	$this->assertStringContainsString('ORDER BY tdd.id LIMIT 250', $sql);
	$this->assertSame([2, 1700000000, 5], $call['params']);
});

test('batch ids use the default batch and the poller on remote storage', function (): void {
	CactiStubs::$configOptions['remote_storage_method'] = 1;

	$this->assertSame([], thold_daemon_queue_batch_ids(1, 100, 0));

	$call = daemon_queue_lastCall('db_fetch_assoc_prepared');

	$this->assertStringContainsString('AND tdd.poller_id = ? ORDER BY tdd.id LIMIT 1000', daemon_queue_flat($call['sql']));
	$this->assertSame([1, 100, 0, 3], $call['params']);
});

test('batch ids survive afailed query and anon positive limit', function (): void {
	CactiStubs::willReturn('db_fetch_assoc_prepared', false);

	$this->assertSame([], thold_daemon_queue_batch_ids(1, 100, 0, 0));
	$this->assertStringContainsString('LIMIT 1', daemon_queue_lastCall('db_fetch_assoc_prepared')['sql']);
});

test('samples are read for the batch oldest first', function (): void {
	$rows = [['id' => 7, 'thold_id' => 7], ['id' => 7, 'thold_id' => 7]];
	CactiStubs::willReturn('db_fetch_assoc_prepared', $rows);

	$this->assertSame($rows, thold_daemon_queue_samples([7, 12], 1700000000));

	$call = daemon_queue_lastCall('db_fetch_assoc_prepared');
	$sql  = daemon_queue_flat($call['sql']);

	$this->assertStringContainsString('WHERE tdd.id IN (?, ?) AND tdd.time <= FROM_UNIXTIME(?)', $sql);
	$this->assertStringContainsString("AND dtr.data_source_name != '' ORDER BY tdd.time, tdd.id", $sql);
	$this->assertStringNotContainsString('thread_id', $sql);
	$this->assertSame([7, 12, 1700000000], $call['params']);
});

test('samples respect the remote poller and skip empty batches', function (): void {
	$this->assertSame([], thold_daemon_queue_samples([], 100));
	$this->assertSame([], CactiStubs::callsTo('db_fetch_assoc_prepared'));

	CactiStubs::$configOptions['remote_storage_method'] = 1;
	CactiStubs::willReturn('db_fetch_assoc_prepared', false);

	$this->assertFalse(thold_daemon_queue_samples([4], 100));
	$this->assertSame([4, 100, 3], daemon_queue_lastCall('db_fetch_assoc_prepared')['params']);
});

test('checks return one row per threshold', function (): void {
	$rows = [['id' => 7], ['id' => 12]];
	CactiStubs::willReturn('db_fetch_assoc_prepared', $rows);

	$this->assertSame($rows, thold_daemon_queue_checks(2, [7, 12]));

	$call = daemon_queue_lastCall('db_fetch_assoc_prepared');
	$sql  = daemon_queue_flat($call['sql']);

	$this->assertStringContainsString('FROM thold_data AS td LEFT JOIN host AS h ON td.host_id = h.id WHERE td.id IN (?, ?) AND td.thread_id = ?', $sql);
	$this->assertStringContainsString("td.tcheck = 1 AND h.status = 3 ORDER BY td.id", $sql);
	$this->assertStringNotContainsString('plugin_thold_daemon_data', $sql);
	$this->assertSame([7, 12, 2], $call['params']);
});

test('the device columns that the evaluator reuses are selected', function (): void {
	CactiStubs::willReturn('db_fetch_assoc_prepared', []);

	thold_daemon_queue_checks(2, [7]);

	$selected = explode(' FROM ', daemon_queue_flat(daemon_queue_lastCall('db_fetch_assoc_prepared')['sql']))[0];
	$reused   = thold_evaluation_device(['id' => 7, 'host_id' => 2, 'status' => 3]);

	foreach (array_diff(array_keys($reused), ['id', 'thold_id']) as $column) {
		$this->assertMatchesRegularExpression('/\\bh\\.' . $column . '\\b/', $selected);
	}
});

test('checks skip empty batches and survive afailed query', function (): void {
	$this->assertSame([], thold_daemon_queue_checks(1, []));
	$this->assertSame([], CactiStubs::callsTo('db_fetch_assoc_prepared'));

	CactiStubs::willReturn('db_fetch_assoc_prepared', false);

	$this->assertSame([], thold_daemon_queue_checks(1, [4]));
});

test('delete removes exactly the batch up to the cutoff', function (): void {
	$this->assertTrue(thold_daemon_queue_delete([7, 12], 1700000000));

	$call = daemon_queue_lastCall('db_execute_prepared');
	$sql  = daemon_queue_flat($call['sql']);

	$this->assertSame('DELETE tdd FROM plugin_thold_daemon_data AS tdd WHERE tdd.id IN (?, ?) AND tdd.time <= FROM_UNIXTIME(?)', trim($sql));
	$this->assertSame([7, 12, 1700000000], $call['params']);
});

test('delete skips empty batches and reports failure', function (): void {
	$this->assertTrue(thold_daemon_queue_delete([], 100));
	$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));

	CactiStubs::$configOptions['remote_storage_method'] = 1;
	CactiStubs::willReturn('db_execute_prepared', false);

	$this->assertFalse(thold_daemon_queue_delete([4], 100));
	$this->assertStringEndsWith('AND tdd.poller_id = ?', trim(daemon_queue_lastCall('db_execute_prepared')['sql']));
	$this->assertSame([4, 100, 3], daemon_queue_lastCall('db_execute_prepared')['params']);
});

test('purge reads orphans then deletes them by id', function (): void {
	CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => '99'], ['id' => '104']]);
	CactiStubs::willReturn('db_affected_rows', 4);

	$this->assertSame(4, thold_daemon_queue_purge_orphans(50));

	$this->assertStringContainsString('LEFT JOIN thold_data AS td ON td.id = tdd.id WHERE td.id IS NULL LIMIT 50', daemon_queue_flat(daemon_queue_lastCall('db_fetch_assoc_prepared')['sql']));
	$this->assertSame([], CactiStubs::callsTo('db_execute'));

	$delete = daemon_queue_lastCall('db_execute_prepared');

	$this->assertSame('DELETE FROM plugin_thold_daemon_data WHERE id IN (?, ?)', trim(daemon_queue_flat($delete['sql'])));
	$this->assertSame([99, 104], $delete['params']);
});

test('purge without orphans writes nothing', function (): void {
	CactiStubs::willReturn('db_fetch_assoc_prepared', false);

	$this->assertSame(0, thold_daemon_queue_purge_orphans(0));
	$this->assertStringContainsString('LIMIT 1', daemon_queue_lastCall('db_fetch_assoc_prepared')['sql']);
	$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
});

test('assignment with every threshold placed only reads', function (): void {
	CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [
		['thread_id' => 1, 'total' => 5],
		['thread_id' => 4, 'total' => 7],
	]);

	$this->assertSame(0, thold_prime_distribution('4'));

	$this->assertCount(1, CactiStubs::callsTo('db_fetch_assoc'));
	$this->assertSame([], CactiStubs::callsTo('db_execute'));
	$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
});

test('achanged process count reassigns everything', function (): void {
	CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [['host_id' => 10], ['host_id' => 20]]);
	CactiStubs::willReturn('db_affected_rows', 3);
	CactiStubs::willReturn('db_affected_rows', 4);

	$this->assertSame(7, thold_prime_distribution(2, true));

	$this->assertSame('UPDATE thold_data SET thread_id = 0', daemon_queue_lastCall('db_execute')['sql']);
	$this->assertCount(1, CactiStubs::callsTo('db_fetch_assoc'));

	$assignments = array_map(static function ($call) {
		return $call['params'];
	}, CactiStubs::callsTo('db_execute_prepared'));

	$this->assertSame([[1, 10], [2, 20]], $assignments);
});

test('unassigned thresholds join their device or the least loaded thread', function (): void {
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

	$this->assertSame(53, thold_prime_distribution(3));

	$updates = CactiStubs::callsTo('db_execute_prepared');

	$this->assertStringContainsString('SET thread_id = 0 WHERE thread_id > ?', daemon_queue_flat($updates[0]['sql']));
	$this->assertSame([3], $updates[0]['params']);

	$assignments = array_map(static function ($call) {
		return $call['params'];
	}, array_slice($updates, 1));

	// Host 10 keeps thread 3. Host 20 goes to thread 2 (10 thresholds),
	// which then holds 55, so host 30 goes to thread 3 (42) and host 40
	// to thread 3 again (47 against 50 and 55).
	$this->assertSame([[3, 10], [2, 20], [3, 30], [3, 40]], $assignments);
	$this->assertStringContainsString('WHERE host_id = ? AND thread_id = 0', daemon_queue_flat(end($updates)['sql']));
});

test('unassigned thresholds need no reset and may already be gone', function (): void {
	CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [['thread_id' => 0, 'total' => 1]]);

	$this->assertSame(0, thold_prime_distribution(2));
	$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
});

test('azero process count still assigns to one thread', function (): void {
	CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [['thread_id' => 0, 'total' => 1]]);
	CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [['host_id' => 5]]);

	$this->assertSame(1, thold_prime_distribution(0));
	$this->assertSame([1, 5], daemon_queue_lastCall('db_execute_prepared')['params']);
});

test('the heartbeat plan checks every worker and relaunches only free slots', function (): void {
	$now   = 1700000000;
	$procs = [
		daemon_queue_worker(1, 101, $now),
		daemon_queue_worker(2, 102, $now),
		daemon_queue_worker(3, 103, $now - 600),
		daemon_queue_worker(4, 104, $now),
	];

	$plan = thold_daemon_worker_plan($procs, 4, $now, function ($pid) {
		return $pid !== 102;
	});

	$this->assertSame([102], array_column($plan['dead'], 'pid'));
	$this->assertSame([103], array_column($plan['hung'], 'pid'));
	$this->assertSame([], $plan['surplus']);
	$this->assertSame([2, 3], $plan['launch']);
});

test('the heartbeat plan follows the configured thread count', function (): void {
	$now     = 1700000000;
	$running = function ($pid) {
		return true;
	};
	$procs   = [daemon_queue_worker(1, 101, $now), daemon_queue_worker(2, 102, $now), daemon_queue_worker(3, 103, $now)];

	$shrink = thold_daemon_worker_plan($procs, 2, $now, $running);
	$this->assertSame([103], array_column($shrink['surplus'], 'pid'));
	$this->assertSame([], $shrink['launch']);

	$grow = thold_daemon_worker_plan($procs, '5', $now, $running);
	$this->assertSame([], $grow['surplus']);
	$this->assertSame([4, 5], $grow['launch']);
});

test('worker liveness uses whichever posix check exists', function (): void {
	if (!function_exists('posix_getpgid') || !function_exists('posix_kill')) {
		$this->markTestSkipped('posix is not available');
	}

	$only = fn (string $available) => fn (string $function) => $function === $available;

	$this->assertTrue(thold_daemon_worker_running(getmypid()));
	$this->assertTrue(thold_daemon_worker_running(getmypid(), $only('posix_kill')));
	$this->assertFalse(thold_daemon_worker_running(2147483646, $only('posix_kill')));
	$this->assertTrue(thold_daemon_worker_running(2147483646, $only('none')));
});

test('registration rejects central remotes and leaves busy slots alone', function (): void {
	$this->assertFalse(thold_daemon_register('parent', 0));
	$this->assertFalse(thold_daemon_register('child', 1));
	$this->assertSame([], CactiStubs::callsTo('register_process_start'));

	CactiStubs::$configOptions['remote_storage_method'] = 1;
	CactiStubs::willReturn('register_process_start', false);
	$this->assertFalse(thold_daemon_register('parent', 0));
	$this->assertSame(['thold', 'parent_3', 0, 99999999], daemon_queue_lastCall('register_process_start')['params']);
	$this->assertSame([], CactiStubs::callsTo('unregister_process'));

	$this->assertTrue(thold_daemon_register('child', 1));
	$this->assertSame(['thold', 'child_3', 1, 99999999], daemon_queue_lastCall('register_process_start')['params']);

	$GLOBALS['config']['poller_id'] = 1;
	$this->assertTrue(thold_daemon_register('child', 1));
	$this->assertSame(['thold', 'child', 1, 99999999], daemon_queue_lastCall('register_process_start')['params']);
});

test('remote startup and orphan removal stay on one collector', function (): void {
	CactiStubs::$configOptions['remote_storage_method'] = 1;
	thold_daemon_reset_queue();
	$this->assertSame([], CactiStubs::callsTo('db_execute'));
	$this->assertStringContainsString('WHERE poller_id = ?', daemon_queue_lastCall('db_execute_prepared')['sql']);
	$this->assertSame([3], daemon_queue_lastCall('db_execute_prepared')['params']);

	CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 5]]);
	thold_daemon_queue_purge_orphans();
	$this->assertSame([3], daemon_queue_lastCall('db_fetch_assoc_prepared')['params']);
	$this->assertSame([5, 3], daemon_queue_lastCall('db_execute_prepared')['params']);
	$this->assertStringContainsString('AND poller_id = ?', daemon_queue_lastCall('db_execute_prepared')['sql']);

	CactiStubs::$configOptions['remote_storage_method'] = 0;
	$GLOBALS['config']['poller_id'] = 1;
	thold_daemon_reset_queue();
	$this->assertSame('TRUNCATE TABLE plugin_thold_daemon_data', daemon_queue_lastCall('db_execute')['sql']);
});
