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
final class DaemonQueueTest extends TestCase {
	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['config']['poller_id'] = 3;
	}

	/**
	 * @param string $fn
	 *
	 * @return array{fn: string, sql: string, params: array<int|string, mixed>}
	 */
	private function lastCall($fn) {
		$calls = CactiStubs::callsTo($fn);

		$this->assertNotEmpty($calls, "no call to $fn");

		return end($calls);
	}

	/**
	 * @param string $sql
	 *
	 * @return string
	 */
	private function flat($sql) {
		return preg_replace('/\s+/', ' ', $sql);
	}

	/**
	 * @return void
	 */
	public function testThePollerFilterAppliesOnlyToRemoteStorage(): void {
		$this->assertSame(['', []], thold_daemon_queue_poller_filter());

		CactiStubs::$configOptions['remote_storage_method'] = 1;

		$this->assertSame([' AND tdd.poller_id = ?', [3]], thold_daemon_queue_poller_filter());
	}

	/**
	 * @return void
	 */
	public function testBatchIdsWalkTheThreadQueueInBoundedSteps(): void {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => '7'], ['id' => '12']]);

		$this->assertSame([7, 12], thold_daemon_queue_batch_ids(2, 1700000000, 5, 250));

		$call = $this->lastCall('db_fetch_assoc_prepared');
		$sql  = $this->flat($call['sql']);

		$this->assertStringContainsString('WHERE td.thread_id = ? AND tdd.time <= FROM_UNIXTIME(?) AND tdd.id > ?', $sql);
		$this->assertStringContainsString('ORDER BY tdd.id LIMIT 250', $sql);
		$this->assertSame([2, 1700000000, 5], $call['params']);
	}

	/**
	 * @return void
	 */
	public function testBatchIdsUseTheDefaultBatchAndThePollerOnRemoteStorage(): void {
		CactiStubs::$configOptions['remote_storage_method'] = 1;

		$this->assertSame([], thold_daemon_queue_batch_ids(1, 100, 0));

		$call = $this->lastCall('db_fetch_assoc_prepared');

		$this->assertStringContainsString('AND tdd.poller_id = ? ORDER BY tdd.id LIMIT 1000', $this->flat($call['sql']));
		$this->assertSame([1, 100, 0, 3], $call['params']);
	}

	/**
	 * @return void
	 */
	public function testBatchIdsSurviveAFailedQueryAndANonPositiveLimit(): void {
		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		$this->assertSame([], thold_daemon_queue_batch_ids(1, 100, 0, 0));
		$this->assertStringContainsString('LIMIT 1', $this->lastCall('db_fetch_assoc_prepared')['sql']);
	}

	/**
	 * @return void
	 */
	public function testSamplesAreReadForTheBatchOldestFirst(): void {
		$rows = [['id' => 7, 'thold_id' => 7], ['id' => 7, 'thold_id' => 7]];
		CactiStubs::willReturn('db_fetch_assoc_prepared', $rows);

		$this->assertSame($rows, thold_daemon_queue_samples([7, 12], 1700000000));

		$call = $this->lastCall('db_fetch_assoc_prepared');
		$sql  = $this->flat($call['sql']);

		$this->assertStringContainsString('WHERE tdd.id IN (?, ?) AND tdd.time <= FROM_UNIXTIME(?)', $sql);
		$this->assertStringContainsString("AND dtr.data_source_name != '' ORDER BY tdd.id, tdd.time", $sql);
		$this->assertStringNotContainsString('thread_id', $sql);
		$this->assertSame([7, 12, 1700000000], $call['params']);
	}

	/**
	 * @return void
	 */
	public function testSamplesRespectTheRemotePollerAndSkipEmptyBatches(): void {
		$this->assertSame([], thold_daemon_queue_samples([], 100));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_assoc_prepared'));

		CactiStubs::$configOptions['remote_storage_method'] = 1;
		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		$this->assertSame([], thold_daemon_queue_samples([4], 100));
		$this->assertSame([4, 100, 3], $this->lastCall('db_fetch_assoc_prepared')['params']);
	}

	/**
	 * A threshold with several queued samples is checked once, from thold_data.
	 *
	 * @return void
	 */
	public function testChecksReturnOneRowPerThreshold(): void {
		$rows = [['id' => 7], ['id' => 12]];
		CactiStubs::willReturn('db_fetch_assoc_prepared', $rows);

		$this->assertSame($rows, thold_daemon_queue_checks(2, [7, 12]));

		$call = $this->lastCall('db_fetch_assoc_prepared');
		$sql  = $this->flat($call['sql']);

		$this->assertStringContainsString('FROM thold_data AS td LEFT JOIN host AS h ON td.host_id = h.id WHERE td.id IN (?, ?) AND td.thread_id = ?', $sql);
		$this->assertStringContainsString("td.tcheck = 1 AND h.status = 3 ORDER BY td.id", $sql);
		$this->assertStringNotContainsString('plugin_thold_daemon_data', $sql);
		$this->assertSame([7, 12, 2], $call['params']);
	}

	/**
	 * @return void
	 */
	public function testChecksSkipEmptyBatchesAndSurviveAFailedQuery(): void {
		$this->assertSame([], thold_daemon_queue_checks(1, []));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_assoc_prepared'));

		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		$this->assertSame([], thold_daemon_queue_checks(1, [4]));
	}

	/**
	 * The delete names rows by threshold id and queue time, not by thread.
	 *
	 * @return void
	 */
	public function testDeleteRemovesExactlyTheBatchUpToTheCutoff(): void {
		$this->assertTrue(thold_daemon_queue_delete([7, 12], 1700000000));

		$call = $this->lastCall('db_execute_prepared');
		$sql  = $this->flat($call['sql']);

		$this->assertSame('DELETE tdd FROM plugin_thold_daemon_data AS tdd WHERE tdd.id IN (?, ?) AND tdd.time <= FROM_UNIXTIME(?)', trim($sql));
		$this->assertSame([7, 12, 1700000000], $call['params']);
	}

	/**
	 * @return void
	 */
	public function testDeleteSkipsEmptyBatchesAndReportsFailure(): void {
		$this->assertTrue(thold_daemon_queue_delete([], 100));
		$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));

		CactiStubs::$configOptions['remote_storage_method'] = 1;
		CactiStubs::willReturn('db_execute_prepared', false);

		$this->assertFalse(thold_daemon_queue_delete([4], 100));
		$this->assertStringEndsWith('AND tdd.poller_id = ?', trim($this->lastCall('db_execute_prepared')['sql']));
		$this->assertSame([4, 100, 3], $this->lastCall('db_execute_prepared')['params']);
	}

	/**
	 * @return void
	 */
	public function testPurgeRemovesRowsWithoutAThreshold(): void {
		CactiStubs::willReturn('db_affected_rows', 4);

		$this->assertSame(4, thold_daemon_queue_purge_orphans());
		$this->assertStringContainsString('LEFT JOIN thold_data AS td ON td.id = tdd.id WHERE td.id IS NULL', $this->flat($this->lastCall('db_execute')['sql']));
	}

	/**
	 * A tick with nothing unassigned only clears stale threads above the
	 * process count: no full reset and no per-device updates.
	 *
	 * @return void
	 */
	public function testAssignmentWithNothingUnassignedLeavesThreadsAlone(): void {
		$this->assertSame(0, thold_prime_distribution('4'));

		$this->assertSame([], CactiStubs::callsTo('db_execute'));

		$updates = CactiStubs::callsTo('db_execute_prepared');

		$this->assertCount(1, $updates);
		$this->assertStringContainsString('SET thread_id = 0 WHERE thread_id > ?', $this->flat($updates[0]['sql']));
		$this->assertSame([4], $updates[0]['params']);
	}

	/**
	 * @return void
	 */
	public function testAChangedProcessCountReassignsEverything(): void {
		thold_prime_distribution(2, true);

		$this->assertSame('UPDATE thold_data SET thread_id = 0', $this->lastCall('db_execute')['sql']);
		$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
	}

	/**
	 * Existing devices keep their thread; new devices go to the least-loaded
	 * thread, and the load counts what each assignment added.
	 *
	 * @return void
	 */
	public function testUnassignedThresholdsJoinTheirDeviceOrTheLeastLoadedThread(): void {
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [
			['host_id' => 10], ['host_id' => 20], ['host_id' => 30], ['host_id' => 40],
		]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT host_id, MIN(thread_id)', [
			['host_id' => 10, 'thread_id' => 3],
		]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [
			['thread_id' => 1, 'total' => 50],
			['thread_id' => 2, 'total' => 10],
			['thread_id' => 3, 'total' => 40],
			// A thread above the process count does not count toward the load.
			['thread_id' => 9, 'total' => 1],
		]);

		// Rows each per-device update assigns: host 10, 20, 30, 40.
		foreach ([2, 45, 5, 1] as $affected) {
			CactiStubs::willReturn('db_affected_rows', $affected);
		}

		$this->assertSame(53, thold_prime_distribution(3));

		$assignments = array_map(static function ($call) {
			return $call['params'];
		}, array_slice(CactiStubs::callsTo('db_execute_prepared'), 1));

		// Host 10 keeps thread 3. Host 20 goes to thread 2 (10 thresholds),
		// which then holds 55, so host 30 goes to thread 3 (42) and host 40
		// to thread 3 again (47 against 50 and 55).
		$this->assertSame([[3, 10], [2, 20], [3, 30], [3, 40]], $assignments);
		$this->assertStringContainsString('WHERE host_id = ? AND thread_id = 0', $this->flat($this->lastCall('db_execute_prepared')['sql']));
	}

	/**
	 * @return void
	 */
	public function testAZeroProcessCountStillAssignsToOneThread(): void {
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [['host_id' => 5]]);

		$this->assertSame(1, thold_prime_distribution(0));
		$this->assertSame([1, 5], $this->lastCall('db_execute_prepared')['params']);
	}
}
