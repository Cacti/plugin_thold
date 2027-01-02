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
 * The time-based warning path keeps the re-alert flag it computed (#744).
 *
 * $ra is worked out from the re-alert window (time since the last warning
 * mail), then was replaced by $warning_failures > $warning_trigger. On a poll
 * that mails, both expressions agree, so mail and the thold_action hook were
 * unaffected; the replacement only changed the subject recorded in the log on
 * polls that do not mail. The hi/low and time-based alert paths use the
 * computed flag throughout, and so does this path now.
 */

function thold_test_time_based_warning_realert_flag_poll($lastWarning) {
		$scenario = ThresholdScenario::threshold([
			'thold_type'           => 2,
			'lastread'             => 95,
			'time_hi'              => 1000,
			'time_warning_hi'      => 90,
			'repeat_alert'         => 2,
			'notify_warning_extra' => 'warn@example.org',
		]);
	
		array_unshift(CactiStubs::$matchedReturns['db_fetch_cell_prepared'],
			['SELECT COUNT(id)', 1],
			['SELECT time', $lastWarning ? time() - $lastWarning : false],
			['SELECT tl.status', ST_NOTIFYWA]
		);
	
		return $scenario->poll();

}

function thold_test_time_based_warning_realert_flag_loggedDescriptions() {
		$descriptions = [];
	
		foreach (CactiStubs::callsTo('sql_save') as $call) {
			if ($call['sql'] === 'plugin_thold_log') {
				$descriptions[] = $call['params']['description'];
			}
		}
	
		return $descriptions;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

it('warning past its trigger without a realert is not logged as one', function () {
		$outcome = thold_test_time_based_warning_realert_flag_poll(0);

		expect($outcome->mailCount())->toBe(0);
		expect(thold_test_time_based_warning_realert_flag_loggedDescriptions())->toHaveCount(1);
		expect(thold_test_time_based_warning_realert_flag_loggedDescriptions()[0])->toContain(' went above ');
	
});

it('due warning realert is mailed as a realert', function () {
		$outcome = thold_test_time_based_warning_realert_flag_poll(1000);

		expect($outcome->mailCount())->toBe(1);
		expect($outcome->subjects()[0])->toContain(' is still above ');
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRAW]);
	
});
