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
 * Breach notifications under the acknowledgment options (#729, #742).
 *
 * acknowledgment = "on" means the breach is waiting for the operator; the
 * Acknowledge action clears it to ''. Breach sends used to require '' as
 * well, so with either acknowledgment option a re-alert could never be
 * mailed: before the operator acknowledged, the send check refused it; after,
 * the Suspendible Notification check did. Under Persistent Acknowledgment the
 * first alert of a later breach was refused too, because a restoral does not
 * clear the flag.
 */

function thold_test_breach_notification_acknowledgment_breached(array $overrides = []) {
		return ThresholdScenario::threshold($overrides + [
			'lastread'           => 95,
			'thold_hi'           => 90,
			'thold_fail_trigger' => 1,
			'repeat_alert'       => 2,
		])->alertRecipient('ops@example.org');

}

function thold_test_breach_notification_acknowledgment_copiedToWarningList(ThresholdScenario $scenario) {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails FROM plugin_notification_lists', 'list@example.org');
	
		return $scenario->option('thold_notify_alerts_to_warning_recipients', 'on');

}

function thold_test_breach_notification_acknowledgment_timeBasedHistory($failures, $lastAlert) {
		array_unshift(CactiStubs::$matchedReturns['db_fetch_cell_prepared'],
			['SELECT COUNT(id)', $failures],
			['SELECT time', $lastAlert ? time() - $lastAlert : false],
			['SELECT tl.status', $lastAlert ? ST_NOTIFYAL : false]
		);

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

it('suspendible re alert is mailed while awaiting acknowledgment', function () {
		$outcome = thold_test_breach_notification_acknowledgment_breached([
			'reset_ack'        => 'on',
			'acknowledgment'   => 'on',
			'thold_alert'      => STAT_HI,
			'thold_fail_count' => 1,
		])->poll();

		expect($outcome->mailCount())->toBe(1);
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRA]);
	
});

it('suspendible re alert is suppressed once acknowledged', function () {
		$outcome = thold_test_breach_notification_acknowledgment_breached([
			'reset_ack'        => 'on',
			'acknowledgment'   => '',
			'thold_alert'      => STAT_HI,
			'thold_fail_count' => 1,
		])->poll();

		expect($outcome->mailCount())->toBe(0);
	
});

it('persistent re alert is mailed while awaiting acknowledgment', function () {
		$outcome = thold_test_breach_notification_acknowledgment_breached([
			'persist_ack'      => 'on',
			'acknowledgment'   => 'on',
			'thold_alert'      => STAT_HI,
			'thold_fail_count' => 1,
		])->poll();

		expect($outcome->mailCount())->toBe(1);
	
});

it('persistent first alert of a new breach is mailed', function () {
		$outcome = thold_test_breach_notification_acknowledgment_breached([
			'persist_ack'    => 'on',
			'acknowledgment' => 'on',
		])->poll();

		expect($outcome->mailCount())->toBe(1);
		expect($outcome->logStatuses())->toBe([ST_NOTIFYAL]);
	
});

it('re alert copied to the warning list is mailed while awaiting acknowledgment', function () {
		$outcome = thold_test_breach_notification_acknowledgment_copiedToWarningList(thold_test_breach_notification_acknowledgment_breached([
			'reset_ack'        => 'on',
			'acknowledgment'   => 'on',
			'thold_alert'      => STAT_HI,
			'thold_fail_count' => 1,
			'notify_alert'     => 1,
			'notify_warning'   => 2,
		]))->poll();

		expect($outcome->mailCount())->toBe(2);
	
});

it('alert to warning is mailed while awaiting acknowledgment', function () {
		$outcome = thold_test_breach_notification_acknowledgment_copiedToWarningList(thold_test_breach_notification_acknowledgment_breached([
			'thold_hi'                 => 1000,
			'thold_warning_hi'         => 90,
			'reset_ack'                => 'on',
			'acknowledgment'           => 'on',
			'thold_alert'              => STAT_HI,
			'thold_fail_count'         => 1,
			'thold_warning_fail_count' => 1,
			'repeat_alert'             => 0,
			'notify_alert'             => 1,
			'notify_warning'           => 2,
		]))->poll();

		expect($outcome->mailCount())->toBe(2);
	
});

it('baseline re alert is mailed while awaiting acknowledgment', function () {
		$outcome = thold_test_breach_notification_acknowledgment_copiedToWarningList(thold_test_breach_notification_acknowledgment_breached([
			'thold_type'     => 1,
			'bl_pct_up'      => 10,
			'reset_ack'      => 'on',
			'acknowledgment' => 'on',
			'bl_alert'       => STAT_HI,
			'bl_fail_count'  => 1,
			'notify_alert'   => 1,
			'notify_warning' => 2,
		]))->referenceStatistics(50, 50, 50, 50)->poll();

		expect($outcome->mailCount())->toBe(2);
	
});

it('time based re alert is mailed while awaiting acknowledgment', function () {
		$scenario = thold_test_breach_notification_acknowledgment_copiedToWarningList(thold_test_breach_notification_acknowledgment_breached([
			'thold_type'     => 2,
			'time_hi'        => 90,
			'reset_ack'      => 'on',
			'acknowledgment' => 'on',
			'thold_alert'    => STAT_HI,
			'notify_alert'   => 1,
			'notify_warning' => 2,
		]));

		thold_test_breach_notification_acknowledgment_timeBasedHistory(2, 1000);

		$outcome = $scenario->poll();

		expect($outcome->mailCount())->toBe(2);
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRA]);
	
});

it('time based warning is mailed while awaiting acknowledgment', function () {
		$outcome = thold_test_breach_notification_acknowledgment_breached([
			'thold_type'           => 2,
			'time_hi'              => 1000,
			'time_warning_hi'      => 90,
			'persist_ack'          => 'on',
			'acknowledgment'       => 'on',
			'notify_warning_extra' => 'warn@example.org',
		])->poll();

		expect($outcome->mailCount())->toBe(1);
		expect($outcome->logStatuses())->toBe([ST_NOTIFYWA]);
	
});
