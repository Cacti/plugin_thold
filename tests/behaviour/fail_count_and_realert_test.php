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
 * Feature: a threshold notifies only once its fail count reaches the trigger,
 * and repeats the notification every repeat_alert breaches after that.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * Poll a Hi / Low threshold once per reading, carrying the state each poll
 * writes to thold_data into the next, as the poller does.
 *
 * @param array<string, mixed> $row      Threshold columns.
 * @param array<int, float>    $readings One reading per poll.
 * @param array<string, mixed> $options  Global settings.
 *
 * @return array<int, array{mail: int, log: array<int, int>, subjects: array<int, string>}>
 */
function bdd_failcount_polls(array $row, array $readings, array $options = []) {
	$polls = [];

	foreach ($readings as $reading) {
		CactiStubs::reset();

		$scenario = ThresholdScenario::threshold(['lastread' => $reading] + $row)->alertRecipient('ops@example.org');

		foreach ($options as $name => $value) {
			$scenario->option($name, $value);
		}

		$outcome = $scenario->poll();

		$polls[] = ['mail' => $outcome->mailCount(), 'log' => $outcome->logStatuses(), 'subjects' => $outcome->subjects()];

		// What the poll wrote to thold_data is what the next poll reads back.
		$written = $outcome->persistedColumns();

		foreach (['thold_fail_count', 'thold_warning_fail_count', 'thold_alert'] as $column) {
			if (isset($written[$column])) {
				$row[$column] = (int) $written[$column];
			}
		}
	}

	return $polls;
}

describe('Feature: the fail count decides when a breach is notified', function () {
	test('one breaching reading advances the count and decides whether to notify', function ($count, $trigger, $repeat, $maint, array $expected) {
		// Given a fail count, a trigger and a repeat interval
		// When one more breach is counted
		$step = thold_breach_count_step($count, $trigger, $repeat, $maint);

		// Then the new count, the re-alert flag and the notify decision follow
		expect($step)->toBe($expected);
	})->with([
		'the first breach of a trigger of one notifies'           => [0, 1, 0, false, ['count' => 1, 'ra' => false, 'notify' => true]],
		'a breach short of the trigger does not notify'           => [0, 3, 0, false, ['count' => 1, 'ra' => false, 'notify' => false]],
		'the breach that reaches the trigger notifies'            => [2, 3, 0, false, ['count' => 3, 'ra' => false, 'notify' => true]],
		'a breach past the trigger without repeat stays quiet'    => [3, 3, 0, false, ['count' => 4, 'ra' => false, 'notify' => false]],
		'a breach past the trigger on the repeat interval'        => [3, 2, 2, false, ['count' => 4, 'ra' => true, 'notify' => true]],
		'a breach past the trigger off the repeat interval'       => [4, 2, 2, false, ['count' => 5, 'ra' => false, 'notify' => false]],
		'the trigger itself on a repeat multiple is not a repeat' => [1, 2, 2, false, ['count' => 2, 'ra' => false, 'notify' => true]],
		'a device in maintenance does not count'                  => [0, 1, 0, true, ['count' => 0, 'ra' => false, 'notify' => false]],
		'a device in maintenance at the trigger is not notified'  => [3, 3, 0, true, ['count' => 3, 'ra' => false, 'notify' => false]],
		'a re-alert is held back during maintenance'              => [4, 2, 2, true, ['count' => 4, 'ra' => true, 'notify' => false]],
		'a repeat interval of one re-alerts every breach'         => [5, 1, 1, false, ['count' => 6, 'ra' => true, 'notify' => true]],
	]);

	test('a series of breaching polls notifies on the trigger and on each repeat', function (array $row, array $readings, array $mails) {
		// Given a threshold with a trigger and a repeat interval
		// When the poller reads these values one after another
		$polls = bdd_failcount_polls($row + ['thold_hi' => 90], $readings);

		// Then mail goes out on exactly these polls
		expect(array_column($polls, 'mail'))->toBe($mails);
	})->with([
		'a trigger of three notifies on the third breach only'     => [['thold_fail_trigger' => 3], [95, 95, 95, 95, 95], [0, 0, 1, 0, 0]],
		'a repeat of two re-notifies every second breach'          => [['thold_fail_trigger' => 1, 'repeat_alert' => 2], [95, 95, 95, 95, 95], [1, 1, 0, 1, 0]],
		'a normal reading in the middle restarts the count'        => [['thold_fail_trigger' => 2], [95, 50, 95, 95], [0, 0, 0, 1]],
		'an alert that restores and breaches again re-notifies'    => [['thold_fail_trigger' => 1], [95, 50, 95], [1, 1, 1]],
	]);

	test('a repeated notification is logged as a re-alert and says the value is still beyond the limit', function () {
		// Given a threshold that already alerted four polls ago and repeats every five
		// When the fifth breach past the trigger arrives
		$polls = bdd_failcount_polls(['thold_hi' => 90, 'thold_fail_trigger' => 1, 'repeat_alert' => 5, 'thold_fail_count' => 4, 'thold_alert' => STAT_HI], [96]);

		// Then the log says re-alert and the subject says "is still above"
		expect($polls[0]['log'])->toBe([ST_NOTIFYRA])
			->and($polls[0]['subjects'])->toBe(['ALERT: CPU utilisation is still above Threshold of 90.00 with 96.00']);
	});

	test('a repeated warning is logged as a warning re-alert', function () {
		// Given a threshold in the warning band past its warning trigger
		// When the breach lands on the repeat interval
		$polls = bdd_failcount_polls(
			['thold_hi' => 90, 'thold_warning_hi' => 80, 'thold_warning_fail_trigger' => 1, 'repeat_alert' => 2, 'thold_warning_fail_count' => 1, 'thold_alert' => STAT_HI],
			[85]
		);

		// Then it is logged as a warning re-alert
		expect($polls[0]['log'])->toBe([ST_NOTIFYRAW]);
	});

	test('a threshold with no trigger of its own uses the global alert trigger', function ($column, $reading) {
		// Given the global Alert Trigger set to two and the threshold trigger left empty
		// When two breaching polls arrive
		$polls = bdd_failcount_polls(
			['thold_hi' => 90, 'thold_warning_hi' => 80, $column => ''],
			[$reading, $reading],
			['alert_trigger' => 2]
		);

		// Then only the second is logged
		expect(array_map('count', array_column($polls, 'log')))->toBe([0, 1]);
	})->with([
		'the alert trigger'   => ['thold_fail_trigger', 95],
		'the warning trigger' => ['thold_warning_fail_trigger', 85],
	]);

	test('the threshold trigger wins over the global alert trigger', function () {
		// Given a global trigger of five and a threshold trigger of one
		$polls = bdd_failcount_polls(['thold_hi' => 90, 'thold_fail_trigger' => 1], [95], ['alert_trigger' => 5]);

		// Then the first breach notifies
		expect($polls[0]['mail'])->toBe(1);
	});

	test('a breach in a maintenance window is not counted or notified', function () {
		// Given a device inside a maintenance window
		$outcome = ThresholdScenario::threshold(['thold_hi' => 90, 'lastread' => 95])
			->alertRecipient('ops@example.org')
			->inMaintenance()
			->poll();

		// Then the count stays at zero and nothing is mailed
		expect($outcome->persistedFailCounts())->toBe(['alert' => 0, 'warning' => 0])
			->and($outcome->mailCount())->toBe(0);
	});
});

describe('Feature: an acknowledged-and-reset threshold holds back its re-alerts', function () {
	test('a re-alert is suspended only when the threshold resets acknowledgment and the operator cleared it', function ($ra, $reset_ack, $acknowledgment, $suspended) {
		// Given the re-alert flag and the acknowledgment settings
		// When the suspension rule is applied
		$result = thold_realert_suspended($ra, ['reset_ack' => $reset_ack, 'acknowledgment' => $acknowledgment]);

		// Then the re-alert is held back only in that one combination
		expect($result)->toBe($suspended);
	})->with([
		'a re-alert after the operator acknowledged'      => [true, 'on', '', true],
		'a re-alert still waiting for the operator'       => [true, 'on', 'on', false],
		'a re-alert on a threshold that does not reset'   => [true, '', '', false],
		'a first alert is never suspended'                => [false, 'on', '', false],
	]);

	test('a suspended re-alert is still logged but not mailed', function () {
		// Given an alerting threshold that resets acknowledgment and was acknowledged
		// When the re-alert interval comes round
		$polls = bdd_failcount_polls(
			['thold_hi' => 90, 'thold_fail_trigger' => 1, 'repeat_alert' => 2, 'thold_fail_count' => 1, 'thold_alert' => STAT_HI, 'reset_ack' => 'on', 'acknowledgment' => ''],
			[95]
		);

		// Then the re-alert is recorded without mail
		expect($polls[0]['mail'])->toBe(0)
			->and($polls[0]['log'])->toBe([ST_NOTIFYRA]);
	});
});
