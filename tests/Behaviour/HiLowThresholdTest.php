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
 * Feature: a Hi / Low threshold raises an alert or a warning when a reading
 * leaves its limits and restores when the reading returns.
 *
 * Every scenario drives one poll through thold_check_threshold() and reads
 * what it emitted: mail, threshold log rows and the state written back.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * A threshold with alert limits 10..90 and warning limits 20..80 and one
 * alert recipient.
 *
 * @param array<string, mixed> $overrides
 *
 * @return ThresholdScenario
 */
function bdd_hilow(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + [
		'thold_hi'          => 90,
		'thold_low'         => 10,
		'thold_warning_hi'  => 80,
		'thold_warning_low' => 20,
	])->alertRecipient('ops@example.org');
}

/**
 * The column values of the plugin_thold_log rows the poll wrote.
 *
 * @param string $column
 *
 * @return array<int, mixed>
 */
function bdd_hilow_logged($column) {
	$values = [];

	foreach (CactiStubs::callsTo('sql_save') as $call) {
		if ($call['sql'] === 'plugin_thold_log') {
			$values[] = $call['params'][$column];
		}
	}

	return $values;
}

describe('Feature: Hi / Low limits classify a reading', function () {
	test('a reading is compared with each configured limit and strictly beyond it', function ($reading, array $limits, array $expected) {
		// Given a threshold with these limits
		$thold = $limits + ['thold_hi' => '', 'thold_low' => '', 'thold_warning_hi' => '', 'thold_warning_low' => '', 'lastread' => $reading];

		// When the reading is classified
		$breach = thold_hilow_classify($thold);

		// Then exactly the expected limits are breached
		expect(array_keys(array_filter($breach)))->toBe($expected);
	})->with([
		'above the alert high limit'                  => [95, ['thold_hi' => 90], ['breach_up']],
		'equal to the alert high limit'               => [90, ['thold_hi' => 90], []],
		'just above the alert high limit'             => [90.001, ['thold_hi' => 90], ['breach_up']],
		'below the alert low limit'                   => [5, ['thold_low' => 10], ['breach_down']],
		'equal to the alert low limit'                => [10, ['thold_low' => 10], []],
		'above the warning high limit only'           => [85, ['thold_hi' => 90, 'thold_warning_hi' => 80], ['warning_breach_up']],
		'below the warning low limit only'            => [15, ['thold_low' => 10, 'thold_warning_low' => 20], ['warning_breach_down']],
		'beyond both the alert and warning high'      => [95, ['thold_hi' => 90, 'thold_warning_hi' => 80], ['breach_up', 'warning_breach_up']],
		'with every limit left empty'                 => [1e9, [], []],
		'a zero low limit is a real limit'            => [-1, ['thold_low' => 0], ['breach_down']],
		'a negative reading against a negative limit' => [-20, ['thold_low' => -10], ['breach_down']],
		'a numeric string reading'                    => ['95', ['thold_hi' => '90'], ['breach_up']],
		'a reading that is not a number'              => ['U', ['thold_hi' => 90, 'thold_low' => 10], []],
	]);
});

describe('Feature: a Hi / Low threshold alerts when a reading leaves its alert limits', function () {
	test('a reading beyond an alert limit at the trigger notifies and records the alert', function ($reading, $state, $limit) {
		// Given a threshold with a fail trigger of one
		// When a reading beyond the alert limit is polled
		$outcome = bdd_hilow(['lastread' => $reading])->poll();

		// Then one alert is mailed, logged against the crossed limit and stored as the state
		expect($outcome->mailCount())->toBe(1)
			->and($outcome->logStatuses())->toBe([ST_NOTIFYAL])
			->and(bdd_hilow_logged('threshold_value'))->toBe([$limit])
			->and($outcome->persistedAlertState())->toBe($state);
	})->with([
		'above the high limit' => [95, STAT_HI, 90],
		'below the low limit'  => [5, STAT_LO, 10],
	]);

	test('the alert subject names the direction and both values', function ($reading, $subject) {
		// Given a threshold named CPU utilisation
		// When a breaching reading is polled
		$outcome = bdd_hilow(['lastread' => $reading])->poll();

		// Then the subject reads as an alert with the limit and the reading
		expect($outcome->subjects())->toBe([$subject]);
	})->with([
		'going above' => [95, 'ALERT: CPU utilisation went above Threshold of 90.00 with 95.00'],
		'going below' => [5, 'ALERT: CPU utilisation went below Threshold of 10.00 with 5.00'],
	]);

	test('a breach stamps the time the threshold changed state', function () {
		// Given a normal threshold
		// When it breaches at its trigger
		$outcome = bdd_hilow(['lastread' => 95])->poll();

		// Then lastchanged is stamped
		expect($outcome->touchedLastChanged())->toBeTrue();
	});

	test('the logged row carries the reading and the threshold type', function () {
		// Given a Hi / Low threshold
		// When it breaches
		bdd_hilow(['lastread' => 97.5])->poll();

		// Then the log row stores the reading as current and type 0
		expect(bdd_hilow_logged('current'))->toBe([97.5])
			->and(bdd_hilow_logged('type'))->toBe([0]);
	});

	test('a breach starts the alert count and clears the warning count', function () {
		// Given a threshold that had counted two warning breaches
		// When the reading jumps past the alert limit
		$outcome = bdd_hilow(['lastread' => 95, 'thold_warning_fail_count' => 2, 'thold_fail_trigger' => 3])->poll();

		// Then the alert count is one and the warning count is reset
		expect($outcome->persistedFailCounts())->toBe(['alert' => 1, 'warning' => 0]);
	});

	test('the alert is mailed to the alert recipients', function () {
		// Given an alert contact
		// When the threshold alerts
		$outcome = bdd_hilow(['lastread' => 95])->poll();

		// Then the contact is the recipient
		expect($outcome->recipients()[0])->toStartWith('ops@example.org');
	});

	test('a breach without any recipient is still logged but sends no mail', function () {
		// Given a threshold with no recipients at all
		$outcome = ThresholdScenario::threshold(['thold_hi' => 90, 'lastread' => 95])->poll();

		// Then the alert is logged and nothing is mailed
		expect($outcome->mailCount())->toBe(0)
			->and($outcome->logStatuses())->toBe([ST_NOTIFYAL]);
	});
});

describe('Feature: a Hi / Low threshold warns when a reading is between its warning and alert limits', function () {
	test('a reading in the warning band notifies a warning against the warning limit', function ($reading, $state, $limit) {
		// Given warning limits inside the alert limits
		// When a reading falls in the warning band
		$outcome = bdd_hilow(['lastread' => $reading])->poll();

		// Then a warning is logged against the warning limit and the direction is stored
		expect($outcome->logStatuses())->toBe([ST_NOTIFYWA])
			->and(bdd_hilow_logged('threshold_value'))->toBe([$limit])
			->and($outcome->persistedAlertState())->toBe($state);
	})->with([
		'above the warning high limit' => [85, STAT_HI, 80],
		'below the warning low limit'  => [15, STAT_LO, 20],
	]);

	test('the warning subject reads as a warning', function ($reading, $subject) {
		// Given warning limits 20..80
		// When a reading falls in the warning band
		$outcome = bdd_hilow(['lastread' => $reading])->poll();

		// Then the logged subject names the warning limit
		expect(bdd_hilow_logged('description'))->toBe([$subject]);
	})->with([
		'above' => [85, 'WARNING: CPU utilisation went above Threshold of 80.00 with 85.00'],
		'below' => [15, 'WARNING: CPU utilisation went below Threshold of 20.00 with 15.00'],
	]);

	test('a warning breach starts the warning count and clears the alert count', function () {
		// Given a threshold with a warning trigger of three
		// When the first warning reading arrives
		$outcome = bdd_hilow(['lastread' => 85, 'thold_warning_fail_trigger' => 3, 'thold_fail_count' => 2])->poll();

		// Then only the warning counter advances, the alert count is written as zero and nothing is sent
		$columns = $outcome->persistedColumns();

		expect([$columns['thold_fail_count'], $columns['thold_warning_fail_count']])->toBe(['0', '1'])
			->and($outcome->mailCount())->toBe(0);
	});

	test('a warning with only a warning limit configured still warns', function () {
		// Given a threshold with only a warning high limit
		$outcome = ThresholdScenario::threshold(['thold_warning_hi' => 80, 'lastread' => 81])
			->alertRecipient('ops@example.org')
			->poll();

		// Then the warning is logged
		expect($outcome->logStatuses())->toBe([ST_NOTIFYWA]);
	});

	test('an alert that eases into the warning band notifies the downgrade once both triggers were met', function () {
		// Given a threshold in alert whose counters met both triggers
		// When the reading falls back to the warning band
		$outcome = bdd_hilow([
			'lastread'                 => 85,
			'thold_alert'              => STAT_HI,
			'thold_fail_count'         => 4,
			'thold_warning_fail_count' => 4,
		])->poll();

		// Then an ALERT > WARNING is logged and mailed, and the alert count clears so it is sent once
		expect($outcome->logStatuses())->toBe([ST_NOTIFYAW])
			->and($outcome->subjects()[0])->toBe('ALERT > WARNING: CPU utilisation changed to Warning Threshold with value 85.00')
			->and($outcome->persistedFailCounts()['alert'])->toBe(0);
	});

	test('an alert that eases into the warning band before the warning trigger stays quiet', function () {
		// Given a threshold in alert that never counted a warning
		// When the reading falls back into the warning band with a warning trigger of three
		$outcome = bdd_hilow([
			'lastread'                   => 85,
			'thold_alert'                => STAT_HI,
			'thold_fail_count'           => 4,
			'thold_warning_fail_trigger' => 3,
		])->poll();

		// Then nothing is sent or logged and the notified alert keeps its count
		expect($outcome->isSilent())->toBeTrue()
			->and($outcome->persistedFailCounts())->toBe(['alert' => 4, 'warning' => 1]);
	});
});

describe('Feature: a Hi / Low threshold restores when the reading returns inside its limits', function () {
	test('a notified alert that eased into the warning band restores when the reading returns to normal', function () {
		// Given a notified alert whose reading eased into the warning band before the warning trigger of three
		$eased = bdd_hilow([
			'lastread'                   => 85,
			'thold_alert'                => STAT_HI,
			'thold_fail_count'           => 4,
			'thold_warning_fail_trigger' => 3,
		])->poll()->persistedFailCounts();

		CactiStubs::reset();

		// When the next reading is inside every limit
		$outcome = bdd_hilow([
			'lastread'                   => 50,
			'thold_alert'                => STAT_HI,
			'thold_fail_count'           => $eased['alert'],
			'thold_warning_fail_count'   => $eased['warning'],
			'thold_warning_fail_trigger' => 3,
		])->poll();

		// Then the alert recipients get the restoral
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRS])
			->and($outcome->mailCount())->toBe(1);
	});

	test('a notified alert or warning restores with a NORMAL notification', function (array $state) {
		// Given a threshold that had notified
		// When a reading inside every limit arrives
		$outcome = bdd_hilow(['lastread' => 50] + $state)->poll();

		// Then the restoral is logged, mailed and the state cleared
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRS])
			->and($outcome->persistedAlertState())->toBe(STAT_NORMAL)
			->and(bdd_hilow_logged('description'))->toBe(['NORMAL: CPU utilisation restored to Normal Threshold with value 50.00']);
	})->with([
		'from a high alert'   => [['thold_alert' => STAT_HI, 'thold_fail_count' => 1]],
		'from a low alert'    => [['thold_alert' => STAT_LO, 'thold_fail_count' => 3]],
		'from a high warning' => [['thold_alert' => STAT_HI, 'thold_warning_fail_count' => 1]],
		'from a low warning'  => [['thold_alert' => STAT_LO, 'thold_warning_fail_count' => 2]],
	]);

	test('a restoral resets both counters and stamps the change', function () {
		// Given a threshold in alert
		// When it restores
		$outcome = bdd_hilow(['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 2, 'thold_warning_fail_count' => 1])->poll();

		// Then both counters are zero and lastchanged is stamped
		expect($outcome->persistedFailCounts())->toBe(['alert' => 0, 'warning' => 0])
			->and($outcome->touchedLastChanged())->toBeTrue();
	});

	test('a threshold that was normal and stays normal does nothing', function ($reading) {
		// Given a normal threshold
		// When a reading inside its limits arrives
		$outcome = bdd_hilow(['lastread' => $reading])->poll();

		// Then nothing is sent, logged or written
		expect($outcome->isSilent())->toBeTrue()
			->and($outcome->persistedColumns())->toBe([]);
	})->with([
		'in the middle'               => [50],
		'exactly on the warning high' => [80],
		'exactly on the warning low'  => [20],
	]);

	test('an alert that never reached its trigger restores silently', function () {
		// Given a threshold that counted one breach towards a trigger of three
		// When the reading returns to normal
		$outcome = bdd_hilow(['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 1, 'thold_fail_trigger' => 3])->poll();

		// Then the state is cleared without a restoral notification
		expect($outcome->mailCount())->toBe(0)
			->and($outcome->logStatuses())->toBe([])
			->and($outcome->persistedAlertState())->toBe(STAT_NORMAL);
	});

	test('the restoral mail is suppressed when restoration email is disabled for the threshold', function () {
		// Given a threshold with Disable Restoration Email on
		// When it restores from an alert
		$outcome = bdd_hilow(['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 1, 'restored_alert' => 'on'])->poll();

		// Then the state clears but no restoral is mailed or logged
		expect($outcome->mailCount())->toBe(0)
			->and($outcome->logStatuses())->toBe([])
			->and($outcome->persistedAlertState())->toBe(STAT_NORMAL);
	});

	test('a restoral of a non-numeric reading is not treated as a recovery', function () {
		// Given a threshold in alert
		// When the poller returns an unavailable reading
		$outcome = bdd_hilow(['lastread' => 'U', 'thold_alert' => STAT_HI, 'thold_fail_count' => 1])->poll();

		// Then the alert stays as it was
		expect($outcome->isSilent())->toBeTrue()
			->and($outcome->persistedAlertState())->toBeNull();
	});
});
