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
 * Feature: the poller samples thresholds, and the threshold daemon works a
 * queue of those samples.
 *
 * Each poll either writes a sample straight into a threshold or, with the
 * daemon on, leaves it in a queue. A daemon worker takes the queued rows of
 * its own thread, checks each threshold once, and deletes exactly the rows it
 * took. Devices are spread over the worker threads, a threshold that loses its
 * sample is logged once, and an rrd file whose name cannot be passed to rrdtool
 * is never queried. These scenarios follow a sample through that path.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the scenarios run.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/polling.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

beforeEach(function () {
	// The bootstrap defines no poller id; remember that so it can be put back.
	$GLOBALS['__bdd_daemon_saved_poller'] = array_key_exists('poller_id', $GLOBALS['config'])
		? [$GLOBALS['config']['poller_id']]
		: [];
	$GLOBALS['config']['poller_id'] = 3;
});

afterEach(function () {
	if ($GLOBALS['__bdd_daemon_saved_poller'] === []) {
		unset($GLOBALS['config']['poller_id']);
	} else {
		$GLOBALS['config']['poller_id'] = $GLOBALS['__bdd_daemon_saved_poller'][0];
	}

	unset($GLOBALS['__bdd_daemon_saved_poller']);
});

afterAll(function () {
	$base = $GLOBALS['__bdd_daemon_tree'] ?? '';

	if ($base === '' || !is_dir($base)) {
		return;
	}

	@unlink($base . '/plugins/thold');
	@unlink($base . '/lib/time.php');
	@rmdir($base . '/plugins');
	@rmdir($base . '/lib');
	@rmdir($base);
});

/**
 * The most recent recorded call to a Cacti function, with its SQL on one line.
 *
 * @param string $fn
 *
 * @return array{fn: string, sql: string, params: array<int|string, mixed>}
 */
function bdd_daemon_last($fn) {
	$calls = CactiStubs::callsTo($fn);
	$last  = end($calls);
	$last['sql'] = trim(preg_replace('/\s+/', ' ', $last['sql']));

	return $last;
}

/**
 * Turn the remote storage setting on, so the queue is scoped to a poller.
 *
 * @return void
 */
function bdd_daemon_remote_storage() {
	CactiStubs::$configOptions['remote_storage_method'] = 1;
}

/**
 * A threshold as the daemon reads it from the queue.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_daemon_queued($overrides = []) {
	return $overrides + [
		'thold_id'            => 7,
		'thold_name'          => 'Core CPU',
		'name'                => 'traffic_in',
		'data_source_type_id' => 2,
		'lastread'            => 20,
		'lasttime'            => 1700000000,
		'oldvalue'            => 100,
		'rrd_step'            => 300,
		'rrd_heartbeat'       => 600,
	];
}

/**
 * A threshold row with every column the evaluator reads, set so that it
 * evaluates quietly.
 *
 * @param int $id
 *
 * @return array<string, mixed>
 */
function bdd_daemon_threshold($id) {
	return [
		'id'                   => $id, 'host_id' => 2, 'local_data_id' => 4, 'local_graph_id' => 9,
		'data_template_rrd_id' => 3, 'name' => 'CPU', 'name_cache' => 'CPU',
		'data_source_name'     => 'traffic_in', 'thold_type' => 0, 'data_type' => 0,
		'lastread'             => 50, 'oldvalue' => 50, 'lasttime' => 0, 'rrd_step' => 300,
		'thold_hi'             => '', 'thold_low' => '', 'thold_warning_hi' => '', 'thold_warning_low' => '',
		'thold_fail_trigger'   => 1, 'thold_warning_fail_trigger' => 1,
		'thold_fail_count'     => 0, 'thold_warning_fail_count' => 0,
		'thold_alert'          => 0, 'repeat_alert' => 0,
		'time_hi'              => '', 'time_low' => '', 'time_warning_hi' => '', 'time_warning_low' => '',
		'time_fail_trigger'    => 1, 'time_warning_fail_trigger' => 1,
		'time_fail_length'     => 300, 'time_warning_fail_length' => 300,
		'bl_fail_count'        => 0, 'bl_alert' => 0, 'bl_pct_down' => '', 'bl_pct_up' => '',
		'bl_fail_trigger'      => 1, 'bl_ref_time_range' => 3600, 'bl_type' => 0,
		'bl_cf'                => 'AVG', 'bl_thold_valid' => 0, 'cdef' => 0,
		'notify_warning'       => 0, 'notify_alert' => 0, 'notify_extra' => '',
		'notify_warning_extra' => '', 'persist_ack' => '', 'reset_ack' => '',
		'acknowledgment'       => '', 'exempt' => '', 'restored_alert' => '',
		'syslog_enabled'       => '', 'syslog_priority' => 5, 'syslog_facility' => 1,
		'snmp_event_severity'  => 3, 'snmp_event_description' => '', 'snmp_engine_id' => '',
		'trigger_cmd_high'     => '', 'trigger_cmd_low' => '', 'trigger_cmd_norm' => '',
		'notes'                => '', 'dnotes' => '', 'external_id' => '',
		'email_subject'        => '', 'email_subject_warn' => '', 'email_subject_restoral' => '',
		'graph_timespan'       => 7, 'show_units' => '', 'units_suffix' => '', 'decimals' => 2,
		'format_file'          => '', 'thold_enabled' => 'on', 'thold_daemon_id' => 0,
	];
}

/**
 * The device every threshold above sits on, answering as reachable.
 *
 * @return void
 */
function bdd_daemon_device() {
	// thold_check_all_thresholds() includes plugin files and Cacti's lib/time.php
	// under base_path; point it at a private tree with an empty time.php. The
	// tree is unique to this run and removed in afterAll.
	if (empty($GLOBALS['__bdd_daemon_tree'])) {
		$tree = sys_get_temp_dir() . '/thold-bdd-daemon-' . getmypid() . '-' . bin2hex(random_bytes(4));

		mkdir($tree . '/plugins', 0700, true);
		mkdir($tree . '/lib', 0700, true);
		symlink(dirname(__DIR__, 2), $tree . '/plugins/thold');
		file_put_contents($tree . '/lib/time.php', "<?php\n");

		if (realpath($tree . '/plugins/thold') !== realpath(dirname(__DIR__, 2))) {
			throw new RuntimeException('the daemon scenario tree does not point at this checkout');
		}

		$GLOBALS['__bdd_daemon_tree'] = $tree;
	}

	$base = $GLOBALS['__bdd_daemon_tree'];

	$GLOBALS['config']['base_path'] = $base;

	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host WHERE id = ?', [
		'id'                => 2,
		'description'       => 'core-switch-1',
		'hostname'          => '10.0.0.1',
		'location'          => 'rack 4',
		'site_id'           => 1,
		'status'            => 3,
		'status_fail_date'  => '2026-01-01 00:00:00',
		'status_rec_date'   => '2026-01-02 00:00:00',
		'status_last_error' => '',
		'snmp_engine_id'    => '',
		'notes'             => '',
	]);
}

describe('Feature: a worker takes the queued samples of its own thread, in bounded batches', function () {
	test('the batch holds the ids queued for the thread up to the cutoff and after the last id seen', function () {
		// Given a thread with two thresholds queued
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => '21'], ['id' => '34']]);

		// When the worker asks for its next batch of 100 after id 20
		$ids  = thold_daemon_queue_batch_ids(4, 1700000300, 20, 100);
		$call = bdd_daemon_last('db_fetch_assoc_prepared');

		// Then the ids come back as numbers in queue order, scoped to the thread, cutoff and last id
		expect($ids)->toBe([21, 34])
			->and($call['sql'])->toContain('WHERE td.thread_id = ? AND tdd.time <= FROM_UNIXTIME(?) AND tdd.id > ?')
			->and($call['sql'])->toContain('ORDER BY tdd.id LIMIT 100')
			->and($call['params'])->toBe([4, 1700000300, 20]);
	});

	test('with remote storage the worker takes only the rows of its own poller', function () {
		// Given remote storage and a worker on poller 3
		bdd_daemon_remote_storage();

		// When it asks for a batch, reads the samples and deletes what it took
		thold_daemon_queue_batch_ids(1, 1700000300, 0);
		$batch = bdd_daemon_last('db_fetch_assoc_prepared');

		thold_daemon_queue_samples([5], 1700000300);
		$samples = bdd_daemon_last('db_fetch_assoc_prepared');

		thold_daemon_queue_delete([5], 1700000300);
		$delete = bdd_daemon_last('db_execute_prepared');

		// Then every one of the three statements is limited to poller 3
		expect($batch['sql'])->toContain('AND tdd.poller_id = ?')
			->and($batch['params'])->toBe([1, 1700000300, 0, 3])
			->and($samples['sql'])->toContain('AND tdd.poller_id = ?')
			->and($samples['params'])->toBe([5, 1700000300, 3])
			->and($delete['sql'])->toContain('AND tdd.poller_id = ?')
			->and($delete['params'])->toBe([5, 1700000300, 3]);
	});

	test('the samples of a batch are read for those ids only, oldest first, and a failed read gives none', function () {
		// Given a read that the database fails
		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		// When the samples of a batch of two thresholds are read
		$samples = thold_daemon_queue_samples([7, 12], 1700000300);
		$call    = bdd_daemon_last('db_fetch_assoc_prepared');

		// Then the worker gets no samples, not an error, and the read named the batch and cutoff
		expect($samples)->toBeFalse()
			->and($call['sql'])->toContain('WHERE tdd.id IN (?, ?) AND tdd.time <= FROM_UNIXTIME(?)')
			->and($call['sql'])->toContain("AND dtr.data_source_name != ''")
			->and($call['sql'])->toContain('ORDER BY tdd.time, tdd.id')
			->and($call['params'])->toBe([7, 12, 1700000300]);
	});

	test('the thresholds due a check come from thold_data, only if enabled, dirty and up', function () {
		// Given a batch of two thresholds
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 7], ['id' => 12]]);

		// When the worker asks which of them are due a check
		$due  = thold_daemon_queue_checks(4, [7, 12]);
		$call = bdd_daemon_last('db_fetch_assoc_prepared');
		$hook = bdd_daemon_last('api_plugin_hook_function');

		// Then the due thresholds are read from thold_data rather than the queue, for this thread,
		// and the live-hosts hook gets the chance to drop some
		expect($due)->toHaveCount(2)
			->and($call['sql'])->toContain('FROM thold_data AS td')
			->and($call['sql'])->not->toContain('plugin_thold_daemon_data')
			->and($call['sql'])->toContain(thold_enabled_sql())
			->and($call['sql'])->toContain('td.tcheck = 1')
			->and($call['sql'])->toContain('h.status = 3')
			->and($call['params'])->toBe([7, 12, 4])
			->and($hook['sql'])->toBe('thold_get_live_hosts');
	});

	test('a sample that was checked is deleted by id and queue time, and a failed delete is reported', function () {
		// Given a batch that was checked
		// When the worker deletes it
		$deleted = thold_daemon_queue_delete([7, 12], 1700000300);
		$call    = bdd_daemon_last('db_execute_prepared');

		// Then exactly those rows go, named by id and time and not by thread
		expect($deleted)->toBeTrue()
			->and($call['sql'])->toContain('DELETE tdd FROM plugin_thold_daemon_data AS tdd')
			->and($call['sql'])->toContain('tdd.id IN (?, ?) AND tdd.time <= FROM_UNIXTIME(?)')
			->and($call['sql'])->not->toContain('thread_id')
			->and($call['params'])->toBe([7, 12, 1700000300]);

		// And when the database refuses the delete, the worker is told
		CactiStubs::willReturn('db_execute_prepared', false);

		expect(thold_daemon_queue_delete([7], 1700000300))->toBeFalse();
	});

	test('a worker with nothing queued runs no further statements', function () {
		// Given a thread with an empty queue
		CactiStubs::willReturn('db_fetch_assoc_prepared', []);

		// When the worker walks it
		$ids     = thold_daemon_queue_batch_ids(2, 1700000300, 0);
		$samples = thold_daemon_queue_samples($ids, 1700000300);
		$due     = thold_daemon_queue_checks(2, $ids);
		$deleted = thold_daemon_queue_delete($ids, 1700000300);

		// Then only the first query ran, and the delete of nothing succeeds
		expect($ids)->toBe([])
			->and($samples)->toBe([])
			->and($due)->toBe([])
			->and($deleted)->toBeTrue()
			->and(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toHaveCount(1)
			->and(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	});

	test('queued samples of thresholds that no longer exist are cleared by id', function () {
		// Given queued rows for two thresholds that were deleted
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => '88'], ['id' => '91']]);
		CactiStubs::willReturn('db_affected_rows', 5);

		// When the daemon purges the orphans
		$removed = thold_daemon_queue_purge_orphans(10);
		$delete  = bdd_daemon_last('db_execute_prepared');

		// Then five rows are reported removed, by a delete that names the two ids
		expect($removed)->toBe(5)
			->and($delete['sql'])->toContain('DELETE FROM plugin_thold_daemon_data')
			->and($delete['sql'])->toContain('id IN (?, ?)')
			->and($delete['params'])->toBe([88, 91]);

		// And a queue with no orphans costs no write
		CactiStubs::reset();

		expect(thold_daemon_queue_purge_orphans(10))->toBe(0)
			->and(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	});
});

describe('Feature: devices are spread over the worker threads', function () {
	test('a new device goes to the least loaded thread and the load grows with what it adds', function () {
		// Given two threads holding 5 and 1 thresholds, and six unassigned thresholds on devices 10 and 20
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT thread_id, COUNT(*)', [
			['thread_id' => 0, 'total' => 6],
			['thread_id' => 1, 'total' => 5],
			['thread_id' => 2, 'total' => 1],
		]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [['host_id' => 10], ['host_id' => 20]]);
		CactiStubs::willReturn('db_affected_rows', 4);
		CactiStubs::willReturn('db_affected_rows', 2);

		// When the threads are primed
		$assigned = thold_prime_distribution(2);

		// Then device 10 takes the lighter thread, which is then level with the other,
		// so device 20 goes to the first thread
		$moves = array_column(CactiStubs::callsTo('db_execute_prepared'), 'params');

		expect($assigned)->toBe(6)
			->and($moves)->toBe([[2, 10], [1, 20]]);
	});

	test('a changed number of workers clears every thread and deals the devices out again', function () {
		// Given three workers and three devices, with the process count changed
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT host_id', [
			['host_id' => 1], ['host_id' => 2], ['host_id' => 3],
		]);

		// When the threads are primed with the truncate flag
		$assigned = thold_prime_distribution(3, true);

		// Then every thread is cleared first, the old placement is not consulted,
		// and each device lands on its own thread
		$reads = array_filter(CactiStubs::callsTo('db_fetch_assoc'), function ($call) {
			return strpos($call['sql'], 'MIN(thread_id)') !== false;
		});

		$moves = array_column(CactiStubs::callsTo('db_execute_prepared'), 'params');

		expect($assigned)->toBe(3)
			->and(bdd_daemon_last('db_execute')['sql'])->toContain('SET thread_id = 0')
			->and($reads)->toBe([])
			->and($moves)->toBe([[1, 1], [2, 2], [3, 3]]);
	});
});

describe('Feature: a sample the daemon checked is stored with its time', function () {
	test('the reading, the sample time and the sample itself are stored together', function () {
		// Given a counter sampled at 1700000300 with a reading of 3.5
		$thold = bdd_daemon_queued();

		// When the daemon stores it
		$stored = thold_daemon_persist_sample($thold, ['traffic_in' => 500], 3.5, 1700000300);
		$call   = bdd_daemon_last('db_execute_prepared');

		// Then the threshold is marked checked, with the reading, the time and the raw sample
		expect($stored)->toBeTrue()
			->and($call['sql'])->toContain('SET tcheck = ?, lastread = ?, lasttime = FROM_UNIXTIME(?), oldvalue = ? WHERE id = ?')
			->and($call['params'])->toBe([1, 3.5, 1700000300, 500, 7]);
	});

	test('a sample that has no usable time never writes a zero timestamp', function () {
		// Given a threshold that has never had a sample, and a poll that brought none
		$thold = bdd_daemon_queued(['lasttime' => 0, 'lastread' => '', 'oldvalue' => '']);

		// When the daemon stores the unavailable reading
		thold_daemon_persist_sample($thold, [], '', 0);
		$call = bdd_daemon_last('db_execute_prepared');

		// Then only the reading and the checked flag are written
		expect($call['sql'])->not->toContain('lasttime')
			->and($call['sql'])->toContain('SET tcheck = ?, lastread = ? WHERE id = ?')
			->and($call['params'])->toBe([1, '', 7]);
	});

	test('a threshold that loses its sample is logged once, with its name', function () {
		// Given a threshold that had a reading of 20
		$thold = bdd_daemon_queued();

		// When the next poll brings no usable sample
		thold_daemon_persist_sample($thold, [], '', 1700000300);

		// Then one warning names the threshold and says its alert state is kept
		$warnings = array_values(array_filter(CactiStubs::$log, function ($line) {
			return strpos($line, 'current sample is unavailable') !== false;
		}));

		expect($warnings)->toBe(['WARNING: Threshold 7 (Core CPU) current sample is unavailable; preserving its alert state.']);
	});

	test('a threshold that was already unavailable, or that has a reading, is not logged again', function () {
		// Given a threshold already stored as unavailable and one that still has a reading
		$already = bdd_daemon_queued(['lastread' => '']);
		$healthy = bdd_daemon_queued();

		// When the first gets another unavailable poll and the second a numeric one
		thold_daemon_persist_sample($already, [], '', 1700000300);
		thold_daemon_persist_sample($healthy, ['traffic_in' => 500], 3.5, 1700000300);

		// Then neither poll writes a warning
		$warnings = array_filter(CactiStubs::$log, function ($line) {
			return strpos($line, 'current sample is unavailable') !== false;
		});

		expect($warnings)->toBe([]);
	});
});

describe('Feature: the poller batches what it samples', function () {
	test('a sample becomes a full row and a missing one only a status row', function () {
		// Given a threshold with a previous sample, and a new threshold
		$known = ['id' => 9, 'name' => 'traffic_in', 'lasttime' => 1700000000, 'oldvalue' => 100, 'lastread' => 4, 'data_source_type_id' => 1];
		$fresh = ['id' => 10, 'name' => 'traffic_in', 'lasttime' => 0, 'oldvalue' => '', 'lastread' => '', 'data_source_type_id' => 1];

		// When one is polled with a sample and the other without, and a third has no id
		$full    = thold_polling_sample_row($known, ['traffic_in' => 120], 6, 1700000300);
		$status  = thold_polling_sample_row($fresh, [], '', 1700000300);
		$unknown = thold_polling_sample_row(['id' => 0], ['traffic_in' => 1], 1, 1700000300);

		// Then the sample carries its time and raw value, the missing one only its status, and the id-less nothing
		expect($full)->toBe([
			'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => 6, 'lasttime' => 1700000300, 'oldvalue' => 120],
			'status_row' => null,
		])
			->and($status)->toBe([
				'sample_row' => null,
				'status_row' => ['id' => 10, 'tcheck' => 1, 'lastread' => ''],
			])
			->and($unknown)->toBe(['sample_row' => null, 'status_row' => null]);
	});

	test('rows deleted during polling are removed after an update, and the views are told only if some went', function () {
		// Given a poll that wrote no updates
		thold_polling_cleanup(false);

		// Then nothing is deleted
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);

		// And given a poll that wrote updates and found two orphaned rows
		CactiStubs::willReturn('db_affected_rows', 2);

		// When the cleanup runs
		thold_polling_cleanup(true);

		// Then the rows with no data source are deleted and the change time is stored
		expect(bdd_daemon_last('db_execute_prepared')['sql'])->toContain('DELETE FROM thold_data')
			->and(bdd_daemon_last('db_execute_prepared')['sql'])->toContain('local_data_id = 0')
			->and(isset(CactiStubs::$configOptions['time_last_change_thold']))->toBeTrue();

		// And a poll that finds none leaves the change time alone
		CactiStubs::reset();
		CactiStubs::willReturn('db_affected_rows', 0);
		thold_polling_cleanup(true);

		expect(isset(CactiStubs::$configOptions['time_last_change_thold']))->toBeFalse();
	});

	test('with the daemon on a poll queues its readings instead of evaluating them', function () {
		// Given the daemon on and one threshold on thread 2 whose data source was polled
		CactiStubs::$configOptions['thold_daemon_enable'] = 'on';
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT id, local_data_id, thread_id', [
			['id' => 7, 'local_data_id' => 4, 'thread_id' => 2],
		]);
		$update = [['local_data_id' => 4, 'times' => [1700000300 => ['traffic_in' => 5]]]];

		// When the poller output is handled
		$returned = thold_poller_output($update);

		// Then the reading is queued for poller 3, thread 2, with its sample time, and nothing is evaluated
		$queued = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), function ($call) {
			return strpos($call['sql'], 'INSERT INTO plugin_thold_daemon_data') !== false;
		}));

		expect($returned)->toBe($update)
			->and($queued)->toHaveCount(1)
			->and($queued[0]['sql'])->toContain('(?, ?, ?, ?, ?)')
			->and($queued[0]['params'])->toBe([3, 7, 2, '{"traffic_in":5}', 1700000300])
			->and(CactiStubs::callsTo('db_execute'))->toBe([]);
	});
});

describe('Feature: only an rrd file that can be passed to rrdtool is queried', function () {
	test('a file name with a space or a quote is refused without running rrdtool, and a plain one is read', function () {
		// Given data sources whose rrd names contain a space and a quote
		$refused = [];

		foreach (['/var/lib/cacti/rra/router 4.rrd', "/var/lib/cacti/rra/it's.rrd", '/var/lib/cacti/rra/a"b.rrd'] as $path) {
			CactiStubs::willReturn('get_data_source_path', $path);
			$refused[] = thold_rrd_last(4);
		}

		// When rrdtool would be asked, and then a data source with a plain name is read
		$run_before = CactiStubs::callsTo('rrdtool_execute');

		CactiStubs::willReturn('get_data_source_path', '/var/lib/cacti/rra/router_4.rrd');
		CactiStubs::willReturn('rrdtool_execute', "1700000300\n");
		$last = thold_rrd_last(4);

		// Then the unsafe names yield no timestamp and no command, and the plain one is read
		expect($refused)->toBe(['', '', ''])
			->and($run_before)->toBe([])
			->and($last)->toBe('1700000300')
			->and(CactiStubs::callsTo('rrdtool_execute')[0]['sql'])->toBe('last /var/lib/cacti/rra/router_4.rrd')
			->and(thold_rrd_path_is_safe('C:\\rra\\router 4.rrd'))->toBeFalse()
			->and(thold_rrd_path_is_safe('C:\\rra\\router_4.rrd'))->toBeTrue();
	});
});

describe('Feature: a poller evaluates only what it owns', function () {
	test('the poller and the daemon check the same enabled thresholds', function () {
		// Given a dirty threshold on a device that is up
		bdd_daemon_device();
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 7]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td INNER JOIN host', [bdd_daemon_threshold(7)]);

		// When the poller checks its thresholds and a daemon worker asks which are due
		thold_check_all_thresholds();
		thold_daemon_queue_checks(1, [7]);

		// Then both select by the one enabled condition: a threshold that left a
		// disabled template is checked by either, one that follows it by neither
		$poller = CactiStubs::callsTo('db_fetch_assoc_prepared')[1]['sql'];
		$daemon = bdd_daemon_last('db_fetch_assoc_prepared')['sql'];

		expect($poller)->toContain(thold_enabled_sql())
			->and($daemon)->toContain(thold_enabled_sql())
			->and(thold_enabled_sql())->toBe("td.thold_per_enabled = 'on' AND (td.thold_template_id = 0 OR (td.thold_template_id > 0 AND (td.template_enabled != 'on' OR (td.template_enabled = 'on' AND td.thold_enabled = 'on'))))");
	});

	test('with remote storage the main poller checks its own devices and those with no poller', function () {
		// Given remote storage and the main poller
		bdd_daemon_remote_storage();
		bdd_daemon_device();
		$GLOBALS['config']['poller_id'] = 1;
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 7]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td INNER JOIN host', []);

		// When it checks its thresholds
		thold_check_all_thresholds();

		// Then the devices of poller 1 and those without a poller are in scope
		$query = trim(preg_replace('/\s+/', ' ', CactiStubs::callsTo('db_fetch_assoc_prepared')[1]['sql']));

		expect($query)->toContain(thold_enabled_sql() . ' AND (h.poller_id = 1 OR h.poller_id IS NULL) AND td.tcheck = 1');
	});

	test('a remote poller checks the thresholds of its own devices and clears only those flags', function () {
		// Given remote storage, poller 3, and two dirty thresholds on its devices
		bdd_daemon_remote_storage();
		bdd_daemon_device();
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 7], ['id' => 9]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td INNER JOIN host', [bdd_daemon_threshold(7), bdd_daemon_threshold(9)]);

		// When the poller checks its thresholds
		$checked = thold_check_all_thresholds();

		// Then the query is for devices of poller 3 that are up and dirty, both are counted,
		// and the dirty flag is cleared by id for those two only
		$query  = trim(preg_replace('/\s+/', ' ', CactiStubs::callsTo('db_fetch_assoc_prepared')[1]['sql']));
		$clears = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), function ($call) {
			return strpos($call['sql'], 'SET tcheck = 0') !== false;
		}));

		expect($checked)->toBe(2)
			->and($query)->toContain('AND h.poller_id = 3')
			->and($query)->toContain('AND td.tcheck = 1 AND h.status = 3')
			->and($clears)->toHaveCount(1)
			->and($clears[0]['params'])->toBe([7, 9]);
	});
});
