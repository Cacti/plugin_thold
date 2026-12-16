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
 * Feature: a percentage threshold compares one data source with another.
 *
 * The poller turns the pair of readings into a percentage and stores it as the
 * threshold's current value; thold_check_threshold() then judges that stored
 * percentage against the Hi / Low limits. Scenarios here run both halves.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/polling.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * Run one polling cycle for a percentage threshold on data source "used",
 * measured against "total", and return what the poller stored as its reading.
 *
 * @param array<string, mixed> $sample    Readings the poller output carries for the data source.
 * @param array<string, mixed> $overrides Columns of the threshold row to change.
 * @param int                  $time      Sample timestamp.
 *
 * @return mixed
 */
function bdd_percent_poll(array $sample, array $overrides = [], $time = 1700000300) {
	CactiStubs::willReturn('db_fetch_assoc_prepared', [$overrides + [
		'id'                   => 9,
		'thold_name'           => 'Disk used',
		'local_graph_id'       => 7,
		'percent_ds'           => 'total',
		'expression'           => '',
		'upper_ds'             => '',
		'data_type'            => 2,
		'cdef'                 => 0,
		'local_data_id'        => 4,
		'data_template_rrd_id' => 9,
		'lastread'             => '',
		'lasttime'             => 0,
		'oldvalue'             => '',
		'name'                 => 'used',
		'data_source_type_id'  => 1,
		'rrd_step'             => 300,
		'rrd_maximum'          => 0,
		'rrd_heartbeat'        => 600,
	]]);

	$update = [['local_data_id' => 4, 'times' => [$time => $sample]]];

	thold_poller_output($update);

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'INSERT INTO thold_data') !== false) {
			return $call['params'][2];
		}
	}

	return null;
}

/**
 * A percentage threshold alerting above 80 and below 15, with a warning above 70.
 *
 * @param array<string, mixed> $overrides
 *
 * @return ThresholdScenario
 */
function bdd_percent_threshold(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + [
		'data_type'         => 2,
		'percent_ds'        => 'total',
		'thold_hi'          => 80,
		'thold_low'         => 15,
		'thold_warning_hi'  => 70,
		'thold_warning_low' => '',
	])->alertRecipient('ops@example.org');
}

describe('Feature: the poller stores one data source as a percentage of another', function () {
	test('the reading is the used share of the reference, as a percentage', function ($used, $total, $expected) {
		// Given a percentage threshold on "used" measured against "total"
		// When the poller sees these two readings
		$stored = bdd_percent_poll(['used' => $used, 'total' => $total]);

		// Then the stored reading is used / total * 100
		expect($stored)->toEqualWithDelta($expected, 1e-9);
	})->with([
		'a quarter of the reference'                 => [50, 200, 25],
		'all of the reference'                       => [200, 200, 100],
		'more than the reference'                    => [300, 200, 150],
		'nothing used'                               => [0, 200, 0],
		'a negative reading'                         => [-50, 200, -25],
		'a reference below one is not rounded away'  => [0.25, 0.5, 50],
		'a reference given as a numeric string'      => [50, '200', 25],
		'a third keeps its fraction'                 => [1, 3, 33.333333333333336],
		'a reference of zero gives zero, not an error' => [50, 0, 0],
	]);

	test('a missing or unusable reference leaves the reading unavailable', function (array $sample) {
		// Given a percentage threshold on "used" measured against "total"
		// When the reference cannot be used this cycle
		$stored = bdd_percent_poll($sample);

		// Then the stored reading is empty rather than a fabricated number
		expect($stored)->toBe('');
	})->with([
		'the reference data source is absent'           => [['used' => 50]],
		'the reference is unknown'                      => [['used' => 50, 'total' => 'U']],
		'the reference is blank'                        => [['used' => 50, 'total' => '']],
		'the reference name differs only in case'       => [['used' => 50, 'TOTAL' => 200]],
		'the reading itself is unknown'                 => [['used' => 'U', 'total' => 200]],
		'the reading itself is absent'                  => [['total' => 200]],
	]);

	test('a threshold with no reference configured keeps the raw reading', function () {
		// Given a percentage threshold whose reference data source was never chosen
		// When the poller sees a reading
		$stored = bdd_percent_poll(['used' => 50, 'total' => 200], ['percent_ds' => '']);

		// Then the reading is stored unchanged
		expect($stored)->toBe(50);
	});

	test('an exact value threshold ignores a leftover reference data source', function () {
		// Given a threshold of data type exact value that still carries a percent_ds
		// When the poller sees a reading
		$stored = bdd_percent_poll(['used' => 50, 'total' => 200], ['data_type' => 0]);

		// Then the raw reading is stored, not a percentage
		expect($stored)->toBe(50);
	});

	test('a counter is turned into a rate before it is divided by the raw reference', function () {
		// Given a counter that advanced 3000 over one 300 second step
		$counter = ['data_source_type_id' => 2, 'lasttime' => 1700000000, 'oldvalue' => 1000];

		// When the poller divides it by a reference of 200
		$stored = bdd_percent_poll(['used' => 4000, 'total' => 200], $counter);

		// Then the 10 per second rate is the numerator: 5 percent
		expect($stored)->toEqualWithDelta(5, 1e-9);
	});

	test('the first sample of a counter has no rate and so no percentage', function () {
		// Given a counter that was never sampled before
		// When the poller sees its first reading
		$stored = bdd_percent_poll(['used' => 4000, 'total' => 200], ['data_source_type_id' => 2]);

		// Then the reading stays unavailable
		expect($stored)->toBe('');
	});
});

describe('Feature: a percentage threshold alerts on the stored percentage', function () {
	test('the percentage, not the raw reading, is judged against the limits', function ($used, $total, $mails, $subject) {
		// Given used and total readings that the poller reduces to a percentage
		$percentage = bdd_percent_poll(['used' => $used, 'total' => $total]);

		// When that percentage is checked against alert limits of 15 and 80
		$outcome = bdd_percent_threshold(['lastread' => $percentage])->poll();

		// Then it alerts only if the percentage, not the raw 190 or 160, crosses a limit
		expect($outcome->mailCount())->toBe($mails)
			->and($outcome->subjects())->toBe($subject);
	})->with([
		'95 percent is above the high limit'  => [190, 200, 1, ['ALERT: CPU utilisation went above Threshold of 80.00 with 95.00']],
		'5 percent is below the low limit'    => [10, 200, 1, ['ALERT: CPU utilisation went below Threshold of 15.00 with 5.00']],
		'exactly 80 percent is not a breach'  => [160, 200, 0, []],
		'a mid-range percentage is quiet'     => [100, 200, 0, []],
	]);

	test('a percentage beyond the warning limit only warns', function () {
		// Given a warning limit of 70 below the alert limit of 80
		// When the percentage is 75
		$outcome = bdd_percent_threshold(['lastread' => 75, 'notify_warning' => 'on'])->poll();

		// Then a warning is logged, not an alert
		expect($outcome->logStatuses())->toBe([ST_NOTIFYWA]);
	});

	test('a breaching percentage is stored as the alert state', function () {
		// Given a percentage over the high limit
		// When it is polled
		$outcome = bdd_percent_threshold(['lastread' => 95])->poll();

		// Then the high alert state is persisted
		expect($outcome->persistedAlertState())->toBe(STAT_HI);
	});

	test('an unavailable percentage neither alerts nor restores', function ($lastread) {
		// Given a threshold already in alert
		// When the reference was missing so the stored reading is empty
		$outcome = bdd_percent_threshold(['lastread' => $lastread, 'thold_alert' => STAT_HI])->poll();

		// Then nothing is mailed, logged or persisted
		expect($outcome->isSilent())->toBeTrue()
			->and($outcome->persistedAlertState())->toBeNull();
	})->with([
		'an empty reading'    => [''],
		'an unknown reading'  => ['U'],
	]);

	test('a CDEF on the threshold does not rescale the percentage limits', function () {
		// Given a CDEF that would multiply by a thousand
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM cdef_items', [
			['type' => 4, 'value' => 'CURRENT_DATA_SOURCE', 'id' => 1],
			['type' => 6, 'value' => '1000', 'id' => 2],
			['type' => 2, 'value' => 3, 'id' => 3],
		]);

		// When a percentage threshold with that CDEF breaches
		$outcome = bdd_percent_threshold(['lastread' => 95, 'cdef' => 5])->poll();

		// Then the limit is still reported as 80, not 80000
		expect($outcome->subjects())->toBe(['ALERT: CPU utilisation went above Threshold of 80.00 with 95.00']);
	});
});

describe('Feature: a percentage is shown without the binary prefix', function () {
	test('a large percentage drops the binary i that the same value would carry as an exact value', function ($data_type, $subject) {
		// Given a graph whose base is 1024 and a threshold that shows units
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'base_value', 1024);

		// When a reading of 3000 breaches an alert limit of 2048
		$outcome = bdd_percent_threshold([
			'data_type'  => $data_type,
			'show_units' => 'on',
			'thold_hi'   => 2048,
			'lastread'   => 3000,
		])->poll();

		// Then only the exact value carries the i of Ki
		expect($outcome->subjects())->toBe([$subject]);
	})->with([
		'a percentage'  => [2, 'ALERT: CPU utilisation went above Threshold of 2.00 K with 2.93 K'],
		'an exact value' => [0, 'ALERT: CPU utilisation went above Threshold of 2.00 Ki with 2.93 Ki'],
	]);

	test('decimals set on the threshold round the percentage in the subject', function ($decimals, $subject) {
		// Given 100 of 300, which is 33.33 recurring percent
		$percentage = bdd_percent_poll(['used' => 100, 'total' => 300]);

		// When it breaches a limit of 30 on a threshold showing a given number of decimals
		$outcome = bdd_percent_threshold(['lastread' => $percentage, 'thold_hi' => 30, 'decimals' => $decimals])->poll();

		// Then the subject rounds to that many places
		expect($outcome->subjects())->toBe([$subject]);
	})->with([
		'no decimals'  => [0, 'ALERT: CPU utilisation went above Threshold of 30 with 33'],
		'one decimal'  => [1, 'ALERT: CPU utilisation went above Threshold of 30.0 with 33.3'],
		'three decimals' => [3, 'ALERT: CPU utilisation went above Threshold of 30.000 with 33.333'],
	]);
});
