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
 * Feature: a Baseline threshold derives its limits from reference statistics
 * of the data source and alerts when a reading strays from them.
 *
 * Every scenario uses the same reference: average 100, maximum 120, minimum
 * 80 and last 110.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * A Baseline threshold over the shared reference statistics.
 *
 * @param array<string, mixed> $overrides
 *
 * @return ThresholdScenario
 */
function bdd_baseline(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + [
		'thold_type'  => 1,
		'bl_type'     => 0,
		'bl_pct_up'   => 10,
		'bl_pct_down' => 10,
		'bl_cf'       => 'AVG',
		'lastread'    => 100,
	])->alertRecipient('ops@example.org')->referenceStatistics(100, 120, 80, 110);
}

describe('Feature: a Baseline threshold derives its limits from the reference', function () {
	test('each baseline type turns the deviation into a low and a high limit', function ($type, $cf, $low, $high) {
		// Given a baseline type allowing a deviation of 10 either way
		// When a reading is polled
		$outcome = bdd_baseline(['bl_type' => $type, 'bl_cf' => $cf])->poll();

		// Then the limits it stored follow the type's rule
		$columns = $outcome->persistedColumns();

		expect((float) $columns['thold_low'])->toEqualWithDelta($low, 0.0001)
			->and((float) $columns['thold_hi'])->toEqualWithDelta($high, 0.0001);
	})->with([
		'percent of the minimum and maximum'       => [0, 'AVG', 72, 132],
		'percent of the average consolidation'     => [1, 'AVG', 90, 110],
		'percent of the maximum consolidation'     => [1, 'MAX', 108, 132],
		'percent of the minimum consolidation'     => [1, 'MIN', 72, 88],
		'percent of the last consolidation'        => [1, 'LAST', 99, 121],
		'absolute from the minimum and maximum'    => [2, 'AVG', 70, 130],
		'absolute from the average consolidation'  => [3, 'AVG', 90, 110],
		'absolute from the maximum consolidation'  => [3, 'MAX', 110, 130],
		'percent of the floating average'          => [4, 'AVG', 90, 110],
		'absolute from the floating average'       => [6, 'AVG', 90, 110],
	]);

	test('the reference window is a day long past two days of range, an hour long past two hours, and a single point otherwise', function ($range, $window) {
		// Given a percent-of-consolidation baseline looking back over this range
		bdd_baseline(['bl_type' => 1, 'bl_ref_time_range' => $range])->poll();

		// When rrdtool is asked for the reference statistics
		$graph = array_values(array_filter(CactiStubs::callsTo('rrdtool_execute'), function ($call) {
			return strpos($call['sql'], 'graph x --start') === 0;
		}));

		preg_match('/--start (\d+) --end (\d+)/', $graph[0]['sql'], $times);

		// Then the window between start and end has the expected length
		expect((int) $times[2] - (int) $times[1])->toBe($window);
	})->with([
		'just over two days'  => [172801, 86400],
		'exactly two days'    => [172800, 3600],
		'just over two hours' => [7201, 3600],
		'exactly two hours'   => [7200, 0],
	]);

	test('a deviation left empty leaves that side of the baseline open', function ($column, $other) {
		// Given only one direction configured
		$outcome = bdd_baseline([$column => ''])->poll();

		// Then the other limit is computed and this one stays empty
		$columns = $outcome->persistedColumns();

		expect($columns[$column === 'bl_pct_up' ? 'thold_hi' : 'thold_low'])->toBe('')
			->and($columns[$other])->not->toBe('');
	})->with([
		'no upward deviation'   => ['bl_pct_up', 'thold_low'],
		'no downward deviation' => ['bl_pct_down', 'thold_hi'],
	]);

	test('the reference statistics are stored on the threshold', function () {
		// When a baseline threshold is evaluated
		bdd_baseline()->poll();

		// Then the reference values are written back for display
		$stored = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), function ($call) {
			return strpos($call['sql'], 'bl_reference_min') !== false;
		}));

		expect($stored[0]['params'])->toBe(['80', '120', '100', '110', 1]);
	});
});

describe('Feature: a Baseline threshold alerts when a reading strays from the baseline', function () {
	test('a reading outside the baseline is classified by direction', function ($reading, $state) {
		// Given percent-of-average limits 90..110
		// When this reading is polled
		$outcome = bdd_baseline(['bl_type' => 1, 'lastread' => $reading])->poll();

		// Then the baseline state stored says which side was crossed
		expect((int) $outcome->persistedColumns()['bl_alert'])->toBe($state);
	})->with([
		'above the high limit'      => [111, STAT_HI],
		'below the low limit'       => [89, STAT_LO],
		'exactly on the high limit' => [110, 0],
		'exactly on the low limit'  => [90, 0],
		'inside the baseline'       => [100, 0],
	]);

	test('a breach at the baseline trigger notifies the alert against the deviation', function ($reading, $deviation, $subject) {
		// Given a baseline trigger of one, ten percent up and twenty percent down
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_pct_down' => 20, 'lastread' => $reading])->poll();

		// Then the alert is mailed and logged with the configured deviation as the limit
		$logged = CactiStubs::callsTo('sql_save')[0]['params'];

		expect($outcome->mailCount())->toBe(1)
			->and($outcome->logStatuses())->toBe([ST_NOTIFYAL])
			->and($logged['threshold_value'])->toBe($deviation)
			->and($logged['type'])->toBe(1)
			->and($outcome->subjects())->toBe([$subject]);
	})->with([
		'above' => [125, 10, 'ALERT: CPU utilisation went above Baseline Threshold of 110.00 with 125.00'],
		'below' => [70, 20, 'ALERT: CPU utilisation went below Baseline Threshold of 80.00 with 70.00'],
	]);

	test('a breach short of the baseline trigger is cached in the log without mail', function () {
		// Given a baseline trigger of three
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_fail_trigger' => 3, 'lastread' => 125])->poll();

		// Then the breach is logged as a trigger with the cache subject and counted
		expect($outcome->mailCount())->toBe(0)
			->and($outcome->logStatuses())->toBe([ST_TRIGGERA])
			->and(CactiStubs::callsTo('sql_save')[0]['params']['description'])->toBe('Thold Baseline Cache Log')
			->and((int) $outcome->persistedColumns()['bl_fail_count'])->toBe(1);
	});

	test('a threshold without its own baseline trigger uses the global baseline trigger', function () {
		// Given the global Baseline Trigger Count set to two and none on the threshold
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_fail_trigger' => '', 'bl_fail_count' => 1, 'lastread' => 125])
			->option('alert_bl_trigger', 2)
			->poll();

		// Then the second breach notifies
		expect($outcome->logStatuses())->toBe([ST_NOTIFYAL]);
	});

	test('a baseline re-alert is due on the repeat interval past the trigger', function ($count, $trigger, $repeat, $global, $due) {
		// Given a breach count, the trigger, the threshold repeat and the global repeat
		// Then a re-alert is due only on a multiple past the trigger
		expect(thold_baseline_realert_due($count, $trigger, $repeat, $global))->toBe($due);
	})->with([
		'on the threshold repeat interval'               => [4, 2, 2, '', true],
		'off the threshold repeat interval'              => [5, 2, 2, '', false],
		'at the trigger itself'                          => [2, 2, 2, '', false],
		'the global repeat applies when none is set'     => [6, 2, '', 3, true],
		'the threshold repeat wins over the global one'  => [6, 2, 4, 3, false],
		'no repeat anywhere never re-alerts'             => [6, 2, '', '', false],
	]);

	test('a baseline re-alert is logged as a re-alert and says still', function () {
		// Given an alerting baseline at three breaches with a repeat of two
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_fail_count' => 3, 'bl_alert' => STAT_HI, 'repeat_alert' => 2, 'lastread' => 125])->poll();

		// Then the fourth breach is a re-alert
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRA])
			->and($outcome->subjects()[0])->toContain('is still above Baseline Threshold');
	});

	test('the hi / low alert state is always cleared for a baseline threshold', function () {
		// Given a baseline threshold that breaches
		$outcome = bdd_baseline(['bl_type' => 1, 'lastread' => 125, 'thold_alert' => STAT_HI])->poll();

		// Then thold_alert is written as zero because the baseline keeps its own state
		expect($outcome->persistedAlertState())->toBe(STAT_NORMAL);
	});
});

describe('Feature: a Baseline threshold restores when the reading returns to the baseline', function () {
	test('a baseline breach that was notified restores and is logged as a restoral', function () {
		// Given a baseline that alerted at its trigger
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_alert' => STAT_HI, 'bl_fail_count' => 1, 'lastread' => 100])->poll();

		// Then the restoral is mailed, logged as ST_RESTORAL and the count reset
		expect($outcome->mailCount())->toBe(1)
			->and($outcome->logStatuses())->toBe([ST_RESTORAL])
			->and((int) $outcome->persistedColumns()['bl_fail_count'])->toBe(0)
			->and($outcome->touchedLastChanged())->toBeTrue();
	});

	test('a baseline breach that never reached its trigger restores silently', function () {
		// Given a baseline that counted one of three breaches
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_alert' => STAT_HI, 'bl_fail_count' => 1, 'bl_fail_trigger' => 3, 'lastread' => 100])->poll();

		// Then nothing is sent or logged and the count is reset
		expect($outcome->isSilent())->toBeTrue()
			->and((int) $outcome->persistedColumns()['bl_fail_count'])->toBe(0);
	});

	test('a baseline restoral with restoration email disabled stays silent', function () {
		// Given a notified baseline breach with Disable Restoration Email on
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_alert' => STAT_LO, 'bl_fail_count' => 2, 'restored_alert' => 'on', 'lastread' => 100])->poll();

		// Then nothing is mailed or logged
		expect($outcome->isSilent())->toBeTrue();
	});

	test('a baseline restoral clears the acknowledgment of a threshold that resets it', function () {
		// Given a notified baseline breach that resets acknowledgment
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_alert' => STAT_HI, 'bl_fail_count' => 1, 'reset_ack' => 'on', 'acknowledgment' => 'on', 'lastread' => 100])->poll();

		// Then the acknowledgment is cleared
		expect($outcome->acknowledgmentCleared())->toBeTrue();
	});
});

describe('Feature: a Baseline threshold does nothing without reference data', function () {
	test('a threshold whose RRD file returns no statistics stores the missing-reference state', function () {
		// Given a data source with no RRD path on record
		$outcome = ThresholdScenario::threshold(['thold_type' => 1, 'bl_type' => 1, 'bl_pct_up' => 10, 'lastread' => 500])
			->alertRecipient('ops@example.org')
			->poll();

		// Then bl_alert is -1, nothing is sent and a warning is written to the Cacti log
		expect((int) $outcome->persistedColumns()['bl_alert'])->toBe(-1)
			->and($outcome->isSilent())->toBeTrue()
			->and(implode("\n", CactiStubs::$log))->toContain('RRDtool was unable to return any reference values to TH[1]');
	});

	test('a reference window with no data does not restore an active baseline alert', function () {
		// Given a notified baseline breach whose reference window holds no data, which rrdtool prints as nan
		$outcome = ThresholdScenario::threshold(['thold_type' => 1, 'bl_type' => 1, 'bl_pct_up' => 10, 'bl_pct_down' => 10, 'bl_cf' => 'AVG', 'bl_alert' => STAT_HI, 'bl_fail_count' => 2, 'lastread' => 100])
			->alertRecipient('ops@example.org')
			->referenceStatistics('nan', 'nan', 'nan', 'nan')
			->poll();

		// Then it is treated as a missing reference: nothing is sent and the missing-reference state is stored
		expect($outcome->isSilent())->toBeTrue()
			->and((int) $outcome->persistedColumns()['bl_alert'])->toBe(-1);
	});

	test('a reference window with no data is missing even when the RRD lacks some consolidation functions', function () {
		// Given an RRD whose archives give no minimum or last value, so those statistics are filled in as 0
		$outcome = ThresholdScenario::threshold(['thold_type' => 1, 'bl_type' => 1, 'bl_pct_up' => 10, 'bl_pct_down' => 10, 'bl_cf' => 'AVG', 'bl_alert' => STAT_HI, 'bl_fail_count' => 2, 'lastread' => 100])
			->alertRecipient('ops@example.org')
			->referenceStatistics('nan', 'nan', 0, 0)
			->poll();

		// Then the nan average and maximum still make it a missing reference
		expect($outcome->isSilent())->toBeTrue()
			->and((int) $outcome->persistedColumns()['bl_alert'])->toBe(-1);
	});
});

describe('Feature: a Baseline threshold in maintenance', function () {
	test('a breach held at its trigger during maintenance does not re-arm the acknowledgment', function () {
		// Given a baseline breach at its trigger that persists its acknowledgment, on a device in maintenance
		$outcome = bdd_baseline(['bl_type' => 1, 'bl_fail_trigger' => 2, 'bl_fail_count' => 2, 'persist_ack' => 'on', 'lastread' => 500])
			->inMaintenance()
			->poll();

		// Then neither the acknowledgment nor the time of the last change is touched
		expect($outcome->acknowledged())->toBeFalse()
			->and($outcome->touchedLastChanged())->toBeFalse()
			->and($outcome->mailCount())->toBe(0);
	});
});
