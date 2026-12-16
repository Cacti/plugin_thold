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
 * Feature: a daemon worker values a batch of queued samples.
 *
 * Each queued row is valued as its threshold's data type asks and then
 * stored. An expression reads the stored state of the other thresholds on its
 * data source, so the samples of one poll are all valued before any is stored.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/polling.php');

/**
 * One queued sample row as thold_daemon_queue_samples() returns it.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_batch_row(array $overrides = []) {
	return $overrides + [
		'id'                   => 1,
		'thold_id'             => 1,
		'thold_name'           => 'Traffic',
		'local_graph_id'       => 7,
		'local_data_id'        => 4,
		'data_template_rrd_id' => 11,
		'name'                 => 'traffic_in',
		'data_source_type_id'  => 1,
		'data_type'            => 0,
		'cdef'                 => 0,
		'percent_ds'           => '',
		'expression'           => '',
		'upper_ds'             => '',
		'rrd_step'             => 300,
		'rrd_maximum'          => 0,
		'rrd_heartbeat'        => 600,
		'lastread'             => '',
		'lasttime'             => 1000,
		'oldvalue'             => '',
		'rrd_reindexed'        => json_encode(['traffic_in' => 400, 'traffic_total' => 1600]),
		'rrd_time_reindexed'   => 1300,
	];
}

/**
 * The thold_data rows the sibling lookup of an expression reads: the counter
 * threshold as it is stored at the time of the read.
 *
 * @param array<string, mixed> $counter The counter threshold's starting state.
 *
 * @return void
 */
function bdd_batch_stored_counter(array $counter) {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data AS td', function () use ($counter) {
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], 'lasttime = FROM_UNIXTIME') !== false && end($call['params']) == $counter['thold_id']) {
				$counter['lasttime'] = $call['params'][2];
				$counter['oldvalue'] = $call['params'][3];
			}
		}

		return ['id' => $counter['thold_id']] + $counter;
	});
}

describe('Feature: a daemon worker values a batch of queued samples', function () {
	test('an expression over a counter uses the counter interval of the same poll', function () {
		// Given a counter threshold queued ahead of an expression that reads it
		$counter = bdd_batch_row(['data_source_type_id' => 2, 'oldvalue' => 100]);

		bdd_batch_stored_counter($counter);

		$results = iterator_to_array(thold_daemon_process_samples([
			$counter,
			bdd_batch_row(['id' => 2, 'thold_id' => 2, 'data_type' => 3, 'expression' => '|ds:traffic_in|,2,*', 'lastread' => 1]),
		]));

		// Then both are valued from the 300 second interval and both are stored
		expect(array_column($results, 'value'))->toEqual([1, 2])
			->and(array_column($results, 'stored'))->toBe([true, true]);
	});

	test('the next sample page retains the counter baseline', function () {
		$counter = bdd_batch_row(['data_source_type_id' => 2, 'oldvalue' => 100]);
		$next = array_replace($counter, [
			'rrd_reindexed' => json_encode(['traffic_in' => 1000]),
			'rrd_time_reindexed' => $counter['rrd_time_reindexed'] + 300,
		]);

		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'LIMIT 1 OFFSET 0', [$counter]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'LIMIT 1 OFFSET 1', [$next]);

		$samples = thold_daemon_queue_sample_pages([1], 1700000600, 1);
		$results = iterator_to_array(thold_daemon_process_samples($samples));

		expect(array_column($results, 'value'))->toEqual([1, 2])
			->and(array_column($results, 'stored'))->toBe([true, true]);
	});

	test('a failed page is distinguished from the end of the sample queue', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'LIMIT 1 OFFSET 0', [bdd_batch_row()]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'LIMIT 1 OFFSET 1', false);

		expect(fn () => iterator_to_array(thold_daemon_queue_sample_pages([1], 1700000600, 1)))
			->toThrow(RuntimeException::class, 'Could not read queued threshold samples.');
	});

	test('a threshold with a second sample in the batch stores the first before valuing the next', function () {
		// Both queue rows join the same stored state before either poll has been written.
		$counter = bdd_batch_row(['data_source_type_id' => 2, 'oldvalue' => 100]);

		$results = iterator_to_array(thold_daemon_process_samples([
			$counter,
			['rrd_reindexed' => json_encode(['traffic_in' => 1000]), 'rrd_time_reindexed' => 1600] + $counter,
		]));

		// Then each poll is stored in turn
		$stored = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), function ($call) {
			return strpos($call['sql'], 'lasttime = FROM_UNIXTIME') !== false;
		}));

		expect(array_column($results, 'value'))->toEqual([1, 2])
			->and(array_column(array_column($stored, 'params'), 2))->toEqual([1300, 1600]);
	});

	test('each data type is valued as its threshold asks', function (array $row, $expected) {
		// Given a sample serialised as the poller stores it
		$results = iterator_to_array(thold_daemon_process_samples([bdd_batch_row($row + ['rrd_reindexed' => serialize(['traffic_in' => 400, 'traffic_total' => 1600])])]));

		// Then the stored value is the reading after its data type
		expect($results[0]['value'])->toEqual($expected);
	})->with([
		'exact value'        => [[], 400],
		'percentage'         => [['data_type' => 2, 'percent_ds' => 'traffic_total'], 25],
		'lower and upper'    => [['data_type' => 4, 'upper_ds' => 'traffic_total'], 1600 * 4294967296 + 400],
		'missing percentage' => [['data_type' => 2, 'percent_ds' => 'absent'], ''],
	]);

	test('a CDEF threshold applies its CDEF', function () {
		// Given a threshold with a CDEF
		iterator_to_array(thold_daemon_process_samples([bdd_batch_row(['data_type' => 1, 'cdef' => 3])]));

		// Then the CDEF items are read
		$reads = array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), function ($call) {
			return strpos($call['sql'], 'FROM cdef_items') !== false;
		});

		expect($reads)->not->toBe([]);
	});

	test('a failed write leaves the last successful counter baseline in place', function () {
		$counter = bdd_batch_row(['data_source_type_id' => 2, 'oldvalue' => 100]);
		CactiStubs::willReturn('db_execute_prepared', true);
		CactiStubs::willReturn('db_execute_prepared', false);

		$results = iterator_to_array(thold_daemon_process_samples([
			$counter,
			['rrd_reindexed' => json_encode(['traffic_in' => 1000]), 'rrd_time_reindexed' => 1600] + $counter,
			['rrd_reindexed' => json_encode(['traffic_in' => 2200]), 'rrd_time_reindexed' => 1900] + $counter,
		]));

		// The third rate spans 600 seconds from 400, not 300 seconds from the rejected 1000.
		expect(array_column($results, 'stored'))->toBe([true, false, true])
			->and(array_column($results, 'value'))->toEqual([1, 2, 3]);
	});

	test('unavailable readings preserve the previous numeric sample for each threshold', function () {
		$counter = bdd_batch_row(['data_source_type_id' => 2, 'oldvalue' => 100]);
		$second  = ['id' => 2, 'thold_id' => 2, 'rrd_reindexed' => json_encode(['traffic_in' => 700])] + $counter;

		$results = iterator_to_array(thold_daemon_process_samples([
			$counter,
			$second,
			['rrd_reindexed' => json_encode(['traffic_in' => 'U']), 'rrd_time_reindexed' => 1600] + $counter,
			['rrd_reindexed' => json_encode(['traffic_in' => 1600]), 'rrd_time_reindexed' => 1600] + $second,
			['rrd_reindexed' => json_encode(['traffic_in' => 1600]), 'rrd_time_reindexed' => 1900] + $counter,
		]));

		expect(array_column($results, 'value'))->toEqual([1, 2, '', 3, 2]);
	});

	test('a sample that cannot be stored is reported as not stored', function () {
		// Given the database refuses the write
		CactiStubs::willAlwaysReturn('db_execute_prepared', false);

		$results = iterator_to_array(thold_daemon_process_samples([bdd_batch_row()]));

		// Then the result says so
		expect($results[0]['stored'])->toBeFalse();
	});
});
