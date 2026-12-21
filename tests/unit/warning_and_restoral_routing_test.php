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
 * Warning and restoral notifications reach the right list with a body (#944).
 *
 * With alerts copied to the warning recipients, the message text was only
 * built inside the alert-recipient guard, so a threshold with no alert
 * recipients sent the warning list an empty body. A Time Based alert easing
 * to warning was logged as a warning re-alert, and its alert restoral was
 * routed to the warning list because the warning count includes alert breaches.
 */

function thold_test_warning_and_restoral_routing_onlyAWarningList() {
		CactiStubs::$configOptions['thold_notification_queue']                  = 'on';
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';
	
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails FROM plugin_notification_lists', 'warn@example.org');
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT bcc_emails FROM plugin_notification_lists', '');

}

function thold_test_warning_and_restoral_routing_queuedMail() {
		$mail = [];
	
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
				$mail[] = json_decode($call['params'][7], true);
			}
		}
	
		return $mail;

}

function thold_test_warning_and_restoral_routing_loggedDescriptions() {
		$descriptions = [];
	
		foreach (CactiStubs::callsTo('sql_save') as $call) {
			if ($call['sql'] === 'plugin_thold_log') {
				$descriptions[] = $call['params']['description'];
			}
		}
	
		return $descriptions;

}

function thold_test_warning_and_restoral_routing_timeBased(array $overrides, $alerts, $warnings) {
		$scenario = ThresholdScenario::threshold($overrides + [
			'thold_type'       => 2,
			'time_hi'          => 90,
			'time_low'         => 10,
			'time_warning_hi'  => 80,
			'time_warning_low' => 20,
		]);
	
		// The alert window is counted first, then the warning window.
		$counts = [$alerts, $warnings];
	
		array_unshift(CactiStubs::$matchedReturns['db_fetch_cell_prepared'], ['SELECT COUNT(id)', function () use (&$counts) {
			return count($counts) ? array_shift($counts) : 0;
		}]);
	
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT time FROM plugin_thold_log', false);
	
		return $scenario;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

it('hi low alert gives warning recipients the alert text', function () {
		thold_test_warning_and_restoral_routing_onlyAWarningList();

		ThresholdScenario::threshold(['thold_hi' => 90, 'lastread' => 95, 'notify_warning' => 6])->poll();

		$mail = thold_test_warning_and_restoral_routing_queuedMail();

		expect($mail)->toHaveCount(1);
		expect($mail[0]['to'])->toBe('warn@example.org');
		expect($mail[0]['body_text'])->toContain('An alert has been issued');
	
});

it('hi low restoral gives warning recipients the restoral text', function () {
		thold_test_warning_and_restoral_routing_onlyAWarningList();

		ThresholdScenario::threshold([
			'thold_hi'         => 90,
			'lastread'         => 50,
			'thold_alert'      => STAT_HI,
			'thold_fail_count' => 3,
			'notify_warning'   => 6,
		])->poll();

		$mail = thold_test_warning_and_restoral_routing_queuedMail();

		expect($mail)->toHaveCount(1);
		expect($mail[0]['to'])->toBe('warn@example.org');
		expect($mail[0]['body_text'])->toContain('returned to normal');
	
});

it('time based restoral gives warning recipients the restoral text', function () {
		thold_test_warning_and_restoral_routing_onlyAWarningList();

		thold_test_warning_and_restoral_routing_timeBased([
			'lastread'                  => 50,
			'thold_alert'               => STAT_HI,
			'time_fail_trigger'         => 0,
			'time_warning_fail_trigger' => 5,
			'notify_warning'            => 6,
		], 0, 0)->poll();

		$mail = thold_test_warning_and_restoral_routing_queuedMail();

		expect($mail)->toHaveCount(1);
		expect($mail[0]['to'])->toBe('warn@example.org');
		expect($mail[0]['body_text'])->toContain('returned to normal');
	
});

it('time based alert easing to warning is logged as alert to warning', function () {
		$outcome = thold_test_warning_and_restoral_routing_timeBased([
			'lastread'                  => 85,
			'thold_alert'               => STAT_HI,
			'time_fail_trigger'         => 3,
			'time_warning_fail_trigger' => 3,
		], 0, 0)->poll();

		expect($outcome->logStatuses())->toBe([ST_NOTIFYAW]);
		expect(thold_test_warning_and_restoral_routing_loggedDescriptions()[0])->toStartWith('ALERT > WARNING:');
	
});

it('time based alert restoral goes to the alert recipients', function () {
		$outcome = thold_test_warning_and_restoral_routing_timeBased([
			'lastread'                  => 50,
			'thold_alert'               => STAT_HI,
			'time_fail_trigger'         => 2,
			'time_warning_fail_trigger' => 1,
			'notify_warning_extra'      => 'warn@example.org',
		], 2, 0)->alertRecipient('ops@example.org')->poll();

		expect($outcome->mailCount())->toBe(1);
		expect($outcome->recipients()[0])->toStartWith('ops@example.org');
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRS]);
	
});
