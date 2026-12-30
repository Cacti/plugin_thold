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
 * Feature: a Time Based threshold alerts when a limit is breached a number of
 * times within a window, counting the breaches it logged earlier.
 *
 * The window counts come from plugin_thold_log, so each scenario programs how
 * many breaches the log already holds for the alert and the warning window.
 */

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * A Time Based threshold with alert limits 10..90 and warning limits 20..80,
 * whose log already holds the given breaches in each window.
 *
 * @param array<string, mixed> $overrides     Threshold columns.
 * @param int                  $alerts        Alert breaches logged in the alert window.
 * @param int                  $warnings      Warning breaches logged in the warning window.
 * @param int|false            $lastemailtime Time of the last alert or warning notification.
 * @param array<int, int>      $sent          The statuses logged for the current breach, newest first; an
 *                                            alert when there is a $lastemailtime.
 *
 * @return ThresholdScenario
 */
function bdd_time(array $overrides = [], $alerts = 0, $warnings = 0, $lastemailtime = false, array $sent = []) {
	$scenario = ThresholdScenario::threshold($overrides + [
		'thold_type'       => 2,
		'time_hi'          => 90,
		'time_low'         => 10,
		'time_warning_hi'  => 80,
		'time_warning_low' => 20,
	])->alertRecipient('ops@example.org');

	// The alert window is counted first, then the warning window.
	$counts = [$alerts, $warnings];

	array_unshift(CactiStubs::$matchedReturns['db_fetch_cell_prepared'], ['SELECT COUNT(id)', function () use (&$counts) {
		return count($counts) ? array_shift($counts) : 0;
	}]);

	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT time FROM plugin_thold_log', $lastemailtime);

	if ($sent === [] && $lastemailtime !== false) {
		$sent = [ST_NOTIFYAL];
	}

	// As the database: the newest logged status among the ones the query names, or false
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_thold_log AS tl', function ($sql) use ($sent) {
		preg_match('/tl\.status IN \(([\d, ]+)\)/', $sql, $match);

		return current(array_intersect($sent, explode(', ', $match[1])));
	});

	return $scenario;
}

/**
 * The column values of the plugin_thold_log rows the poll wrote.
 *
 * @param string $column
 *
 * @return array<int, mixed>
 */
function bdd_time_logged($column) {
	$values = [];

	foreach (CactiStubs::callsTo('sql_save') as $call) {
		if ($call['sql'] === 'plugin_thold_log') {
			$values[] = $call['params'][$column];
		}
	}

	return $values;
}

describe('Feature: a Time Based threshold counts breaches within its window', function () {
	test('a reading is classified against the time based limits only', function ($reading, array $limits, array $expected) {
		// Given a threshold with these time based limits and unrelated hi / low limits
		$thold = $limits + [
			'time_hi' => '', 'time_low' => '', 'time_warning_hi' => '', 'time_warning_low' => '',
			'thold_hi' => 1, 'thold_low' => 0, 'lastread' => $reading,
		];

		// When it is classified
		// Then only the time based limits decide
		expect(array_keys(array_filter(thold_time_classify($thold))))->toBe($expected);
	})->with([
		'above the time high limit'         => [95, ['time_hi' => 90], ['breach_up']],
		'equal to the time high limit'      => [90, ['time_hi' => 90], []],
		'below the time low limit'          => [5, ['time_low' => 10], ['breach_down']],
		'in the time warning high band'     => [85, ['time_hi' => 90, 'time_warning_hi' => 80], ['warning_breach_up']],
		'in the time warning low band'      => [15, ['time_low' => 10, 'time_warning_low' => 20], ['warning_breach_down']],
		'with no time based limit set'      => [500, [], []],
		'an unavailable reading'            => ['nan', ['time_hi' => 90], []],
	]);

	test('the window reaches back fail length steps of the data source', function ($length, $step) {
		// Given a window of this many steps of this size
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_step', $step);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(id)', 0);

		// When the window is counted
		$before = time();
		$window = thold_time_window_counts(['id' => 1, 'local_data_id' => 4, 'time_fail_trigger' => 1, 'time_fail_length' => $length, 'time_warning_fail_trigger' => 1, 'time_warning_fail_length' => $length]);
		$after  = time();

		// Then it starts that many seconds ago
		expect($window['time'])->toBeGreaterThanOrEqual($before - $length * $step)
			->and($window['time'])->toBeLessThanOrEqual($after - $length * $step);
	})->with([
		'two five minute steps' => [2, 300],
		'twelve one minute steps' => [12, 60],
	]);

	test('the warning window count includes the alert breaches', function () {
		// Given three alert and two warning breaches in the log
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_step', 300);
		$counts = [3, 2];
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(id)', function () use (&$counts) {
			return array_shift($counts);
		});

		// When the windows are counted
		$window = thold_time_window_counts(['id' => 1, 'local_data_id' => 4, 'time_fail_trigger' => 1, 'time_fail_length' => 1, 'time_warning_fail_trigger' => 1, 'time_warning_fail_length' => 1]);

		// Then the warning failures are five
		expect($window['failures'])->toBe(3)
			->and($window['warning_failures'])->toBe(5);
	});

	test('a re-alert is due only after the repeat interval since the last notification', function ($notified, $failures, $trigger, $repeat, $last, $interval, $due) {
		// Given the window failures, the trigger and when the last notification went out
		// When the re-alert rule is applied at time 10000
		// Then a re-alert is due only in the expected cases
		expect(thold_time_realert_due($notified, $failures, $trigger, $repeat, $last, $interval, 10000))->toBe($due);
	})->with([
		'past the trigger and the interval has passed'       => [true, 3, 2, 2, 9000, 600, true],
		'past the trigger and exactly at the interval'       => [true, 3, 2, 2, 9400, 600, true],
		'past the trigger but notified too recently'         => [true, 3, 2, 2, 9500, 600, false],
		'at the trigger when this breach has alerted'        => [true, 2, 2, 2, 9000, 600, true],
		'at the trigger is a first alert not a re-alert'     => [false, 2, 2, 2, 9000, 600, false],
		'with re-alerts turned off'                          => [true, 3, 2, 0, 9000, 600, false],
		'with no earlier notification on record'             => [true, 3, 2, 2, false, 600, false],
	]);
});

describe('Feature: a Time Based threshold alerts when the breaches in its window reach the trigger', function () {
	test('the breach that completes the trigger count notifies the alert', function ($reading, $state, $limit) {
		// Given two earlier breaches logged in the window and a trigger of three
		// When a third breaching reading arrives
		$outcome = bdd_time(['lastread' => $reading, 'time_fail_trigger' => 3], 2, 0)->poll();

		// Then the alert is mailed and logged against the time based limit
		expect($outcome->mailCount())->toBe(1)
			->and($outcome->logStatuses())->toBe([ST_NOTIFYAL])
			->and(bdd_time_logged('threshold_value'))->toBe([$limit])
			->and(bdd_time_logged('type'))->toBe([2])
			->and($outcome->persistedAlertState())->toBe($state);
	})->with([
		'above the high limit' => [95, STAT_HI, 90],
		'below the low limit'  => [5, STAT_LO, 10],
	]);

	test('a breach short of the trigger is logged as a trigger event without mail', function () {
		// Given one earlier breach and a trigger of three
		// When a second breaching reading arrives
		$outcome = bdd_time(['lastread' => 95, 'time_fail_trigger' => 3], 1, 0)->poll();

		// Then it is logged as an alert trigger so the window can count it, and nothing is sent
		expect($outcome->mailCount())->toBe(0)
			->and($outcome->logStatuses())->toBe([ST_TRIGGERA])
			->and(bdd_time_logged('description'))->toBe(['TRIGGER: CPU utilisation went above Threshold of 90.00 with 95.00']);
	});

	test('the stored fail count is the window count including this breach', function () {
		// Given four breaches logged in the window
		$outcome = bdd_time(['lastread' => 95, 'time_fail_trigger' => 9], 4, 0)->poll();

		// Then five is stored
		expect($outcome->persistedFailCounts()['alert'])->toBe(5);
	});

	test('a breach past the trigger re-alerts once the repeat interval has passed', function ($last, $status, $mail) {
		// Given three breaches already logged, a trigger of two and a repeat of two steps, so one step must pass
		// When another breach arrives
		$outcome = bdd_time(['lastread' => 95, 'time_fail_trigger' => 2, 'repeat_alert' => 2, 'thold_alert' => STAT_HI], 3, 0, $last)->poll();

		// Then it is a re-alert only when the last notification is old enough
		expect($outcome->logStatuses())->toBe([$status])
			->and($outcome->mailCount())->toBe($mail);
	})->with([
		'last notified an hour ago'               => [time() - 3600, ST_NOTIFYRA, 1],
		'last notified just over one step ago'    => [time() - 400, ST_NOTIFYRA, 1],
		'last notified a minute ago'              => [time() - 60, ST_TRIGGERA, 0],
	]);

	test('a breach during maintenance is logged but not counted or mailed', function () {
		// Given a device in a maintenance window with a trigger already met
		$outcome = bdd_time(['lastread' => 95, 'time_fail_trigger' => 2], 2, 0)->inMaintenance()->poll();

		// Then the count stays and nothing is mailed
		expect($outcome->mailCount())->toBe(0)
			->and($outcome->persistedFailCounts()['alert'])->toBe(2)
			->and($outcome->logStatuses())->toBe([ST_TRIGGERA]);
	});
});

describe('Feature: a Time Based threshold alerts on a breach that lasted through maintenance', function () {
	test('the first breach after maintenance alerts when the window already holds the trigger', function () {
		// Given a breach that was logged through a maintenance window, so the window holds the trigger of two, and no alert was sent
		$outcome = bdd_time(['lastread' => 95, 'time_fail_trigger' => 2], 2, 0)->poll();

		// When the device leaves maintenance and the breach continues, the alert is sent
		expect($outcome->logStatuses())->toBe([ST_NOTIFYAL])
			->and($outcome->mailCount())->toBe(1);
	});
});

describe('Feature: a Time Based threshold notifies a breach once and then only re-alerts', function () {
	test('a breach that alerted does not alert again while the window holds exactly the trigger', function ($last, $status, $mail) {
		// Given a window no longer than the trigger, so that it holds two earlier breaches in every poll, and an alert already sent for this breach
		$outcome = bdd_time(['lastread' => 95, 'time_fail_trigger' => 3, 'time_fail_length' => 3, 'repeat_alert' => 4, 'thold_alert' => STAT_HI], 2, 0, $last)->poll();

		// Then the breach is only logged until the repeat interval has passed
		expect($outcome->logStatuses())->toBe([$status])
			->and($outcome->mailCount())->toBe($mail);
	})->with([
		'one step after the alert'        => [time() - 300, ST_TRIGGERA, 0],
		'after the interval has passed'   => [time() - 1000, ST_NOTIFYRA, 1],
	]);

	test('a breach that alerted does not alert again when re-alerts are off', function () {
		$outcome = bdd_time(['lastread' => 95, 'time_fail_trigger' => 1, 'time_fail_length' => 1, 'repeat_alert' => 0, 'thold_alert' => STAT_HI], 0, 0, time() - 86400)->poll();

		expect($outcome->logStatuses())->toBe([ST_TRIGGERA])
			->and($outcome->mailCount())->toBe(0);
	});

	test('an alert that eased to a warning alerts again', function () {
		// Given a breach whose alert was followed by a logged change to warning
		$outcome = bdd_time(['lastread' => 95, 'time_fail_trigger' => 2, 'thold_alert' => STAT_HI], 1, 0, time() - 300, [ST_NOTIFYAW, ST_NOTIFYAL])->poll();

		expect($outcome->logStatuses())->toBe([ST_NOTIFYAL])
			->and($outcome->mailCount())->toBe(1);
	});

	test('a warning that was sent is not sent again while the window holds exactly the trigger', function ($last, $status) {
		$outcome = bdd_time(['lastread' => 85, 'time_warning_fail_trigger' => 2, 'time_warning_fail_length' => 2, 'repeat_alert' => 4, 'thold_alert' => STAT_HI], 0, 1, $last, [ST_NOTIFYWA])->poll();

		expect($outcome->logStatuses())->toBe([$status]);
	})->with([
		'one step after the warning'      => [time() - 300, ST_TRIGGERW],
		'after the interval has passed'   => [time() - 1000, ST_NOTIFYRAW],
	]);

	test('a warning after maintenance is sent when the window already holds more than the trigger', function () {
		$outcome = bdd_time(['lastread' => 85, 'time_warning_fail_trigger' => 2, 'notify_warning_extra' => 'noc@example.org'], 0, 4)->poll();

		expect($outcome->logStatuses())->toBe([ST_NOTIFYWA])
			->and($outcome->mailCount())->toBe(1);
	});

	test('an alert is restored after its breaches have left the window', function (array $sent, $recipient) {
		// Given a notification for this breach and one breach left in the window
		$outcome = bdd_time(['lastread' => 50, 'time_fail_trigger' => 3, 'time_warning_fail_trigger' => 3, 'thold_alert' => STAT_HI, 'notify_warning_extra' => 'noc@example.org'], 1, 0, time() - 900, $sent)->poll();

		// Then the people who were told about it get the restoral
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRS])
			->and($outcome->recipients()[0])->toStartWith($recipient);
	})->with([
		'an alert'   => [[ST_NOTIFYAL], 'ops@example.org'],
		'a warning'  => [[ST_NOTIFYWA], 'noc@example.org'],
	]);

	test('the warning recipients get the text of the alert when there are no alert recipients', function () {
		// Given a threshold whose only address is on its warning list
		CactiStubs::$configOptions['thold_alert_text'] = 'the body';
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';

		$scenario = bdd_time(['lastread' => 95, 'time_fail_trigger' => 1, 'notify_warning' => 2]);
		// bdd_time() adds an alert contact, and the first answer that matches is used
		array_unshift(CactiStubs::$matchedReturns['db_fetch_assoc_prepared'], ['FROM plugin_thold_contacts', []]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails', 'noc@example.org');
		$outcome = $scenario->poll();

		expect($outcome->recipients())->toBe(['noc@example.org'])
			->and(CactiStubs::$mail[0]['body'])->toContain('the body');
	});
});

describe('Feature: a Time Based threshold warns when warning breaches reach the warning trigger', function () {
	test('the warning breach that completes the warning trigger notifies the warning', function ($reading, $limit) {
		// Given one warning breach logged and a warning trigger of two
		$outcome = bdd_time(['lastread' => $reading, 'time_warning_fail_trigger' => 2], 0, 1)->poll();

		// Then the warning is logged against the warning limit
		expect($outcome->logStatuses())->toBe([ST_NOTIFYWA])
			->and(bdd_time_logged('threshold_value'))->toBe([$limit]);
	})->with([
		'above the warning high limit' => [85, 80],
		'below the warning low limit'  => [15, 20],
	]);

	test('a warning breach short of the warning trigger is logged as a warning trigger', function () {
		// Given no earlier breaches and a warning trigger of three
		$outcome = bdd_time(['lastread' => 85, 'time_warning_fail_trigger' => 3], 0, 0)->poll();

		// Then it is logged as a warning trigger
		expect($outcome->logStatuses())->toBe([ST_TRIGGERW])
			->and($outcome->mailCount())->toBe(0);
	});

	test('alert breaches in the window count towards the warning trigger', function () {
		// Given two alert breaches logged and a warning trigger of three
		// When the reading falls into the warning band
		$outcome = bdd_time(['lastread' => 85, 'time_warning_fail_trigger' => 3, 'time_fail_trigger' => 5], 2, 0)->poll();

		// Then the warning notifies on this third breach
		expect($outcome->logStatuses())->toBe([ST_NOTIFYWA]);
	});

	test('an alert easing into the warning band below both triggers logs the change to warning', function () {
		// Given an alerting threshold with no breaches left in either window
		$outcome = bdd_time(['lastread' => 85, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 3, 'time_warning_fail_trigger' => 3], 0, 0)->poll();

		// Then the change is logged as alert to warning
		expect($outcome->logStatuses())->toBe([ST_NOTIFYAW])
			->and(bdd_time_logged('description'))->toBe(['ALERT > WARNING: CPU utilisation changed to Warning Threshold with value 85.00']);
	});
});

describe('Feature: a Time Based threshold restores when the reading returns inside its limits', function () {
	test('a warning that reached its trigger restores to the warning recipients', function () {
		// Given an alerting threshold whose warning window met its trigger
		$outcome = bdd_time(['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 5, 'time_warning_fail_trigger' => 2], 0, 2)->poll();

		// Then the restoral is logged and the state cleared
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRS])
			->and($outcome->persistedAlertState())->toBe(STAT_NORMAL)
			->and(bdd_time_logged('description'))->toBe(['NORMAL: CPU utilisation restored to Normal Threshold with value 50.00']);
	});

	test('a warning restores to the warning recipients once its count reaches the warning trigger exactly', function ($warnings, $mails) {
		// Given an alerting threshold with a warning address, a warning trigger of three, an alert trigger of five and this many warning breaches
		$outcome = bdd_time(['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 5, 'time_warning_fail_trigger' => 3, 'notify_warning_extra' => 'noc@example.org'], 0, $warnings)->poll();

		// Then only a count that reached the trigger mails the restoral to the warning address
		expect($outcome->mailCount())->toBe($mails)
			->and($outcome->logStatuses())->toBe([ST_NOTIFYRS]);
	})->with([
		'a count equal to the trigger' => [3, 1],
		'a count one short'            => [2, 0],
	]);

	test('an alert that reached its trigger restores to the alert recipients', function () {
		// Given an alerting threshold whose alert window met its trigger of two, with the default warning trigger
		$outcome = bdd_time(['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 2, 'time_warning_fail_trigger' => 1], 2, 0)->poll();

		// Then the alert recipients receive the restoral
		expect($outcome->mailCount())->toBe(1)
			->and($outcome->logStatuses())->toBe([ST_NOTIFYRS]);
	});

	test('an alert restores to the alert recipients when the warning trigger is above the alert count', function () {
		// Given an alerting threshold with two alert breaches and a warning trigger of five
		$outcome = bdd_time(['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 2, 'time_warning_fail_trigger' => 5], 2, 0)->poll();

		// Then the alert recipients receive the restoral
		expect($outcome->mailCount())->toBe(1)
			->and($outcome->recipients()[0])->toStartWith('ops@example.org')
			->and($outcome->logStatuses())->toBe([ST_NOTIFYRS]);
	});

	test('an alert that never reached a trigger restores with a log row and no mail', function () {
		// Given an alerting threshold with no breaches left in either window
		$outcome = bdd_time(['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 3, 'time_warning_fail_trigger' => 3], 0, 0)->poll();

		// Then the restoral is logged without mail and the state cleared
		expect($outcome->mailCount())->toBe(0)
			->and($outcome->logStatuses())->toBe([ST_NOTIFYRS])
			->and($outcome->persistedAlertState())->toBe(STAT_NORMAL);
	});

	test('a normal threshold stays normal and only refreshes its window counts', function () {
		// Given a normal threshold with one old breach in the window
		$outcome = bdd_time(['lastread' => 50, 'time_fail_trigger' => 3], 1, 0)->poll();

		// Then nothing is logged and the counts are stored
		expect($outcome->isSilent())->toBeTrue()
			->and($outcome->persistedFailCounts())->toBe(['alert' => 1, 'warning' => 1]);
	});

	test('a restoral with Disable Restoration Email does not notify', function () {
		// Given an alerting threshold that met its alert trigger, with restoration email disabled
		$outcome = bdd_time(['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 2, 'time_warning_fail_trigger' => 5, 'restored_alert' => 'on'], 2, 0)->poll();

		// Then nothing is mailed or logged
		expect($outcome->mailCount())->toBe(0)
			->and($outcome->logStatuses())->toBe([]);
	});

	test('a restoral of a threshold that resets acknowledgment clears the acknowledgment', function () {
		// Given an alerting threshold with reset acknowledgment on
		$outcome = bdd_time(['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 2, 'time_warning_fail_trigger' => 5, 'reset_ack' => 'on', 'acknowledgment' => 'on'], 2, 0)->poll();

		// Then the acknowledgment is cleared
		expect($outcome->acknowledgmentCleared())->toBeTrue();
	});
});
