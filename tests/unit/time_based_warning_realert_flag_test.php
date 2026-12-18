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

uses(TestCase::class);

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

function time_based_warning_realert_flag_poll($lastWarning) {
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
		['SELECT time', $lastWarning ? time() - $lastWarning : false]
	);

	return $scenario->poll();
}

function time_based_warning_realert_flag_loggedDescriptions() {
	$descriptions = [];

	foreach (CactiStubs::callsTo('sql_save') as $call) {
		if ($call['sql'] === 'plugin_thold_log') {
			$descriptions[] = $call['params']['description'];
		}
	}

	return $descriptions;
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

test('warning past its trigger without arealert is not logged as one', function (): void {
	$outcome = time_based_warning_realert_flag_poll(0);

	$this->assertSame(0, $outcome->mailCount());
	$this->assertCount(1, time_based_warning_realert_flag_loggedDescriptions());
	$this->assertStringContainsString(' went above ', time_based_warning_realert_flag_loggedDescriptions()[0]);
});

test('due warning realert is mailed as arealert', function (): void {
	$outcome = time_based_warning_realert_flag_poll(1000);

	$this->assertSame(1, $outcome->mailCount());
	$this->assertStringContainsString(' is still above ', $outcome->subjects()[0]);
	$this->assertSame([ST_NOTIFYRAW], $outcome->logStatuses());
});
