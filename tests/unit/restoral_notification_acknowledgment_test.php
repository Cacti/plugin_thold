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
 * Restoral notifications under the acknowledgment options (#747).
 *
 * acknowledgment = "on" means a breach is waiting for the operator. Most
 * restoral sends also required '', so a threshold that returned to normal
 * before anyone acknowledged it restored silently, while other restoral sends
 * did not check at all. Whether a restoral is mailed is now decided by the
 * "Disable Restoration Email" option alone.
 */

function restoral_notification_acknowledgment_restored(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + [
		'lastread'         => 50,
		'thold_hi'         => 90,
		'thold_alert'      => STAT_HI,
		'thold_fail_count' => 3,
		'persist_ack'      => 'on',
		'acknowledgment'   => 'on',
	])->alertRecipient('ops@example.org');
}

function restoral_notification_acknowledgment_copiedToWarningList(ThresholdScenario $scenario) {
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails FROM plugin_notification_lists', 'list@example.org');

	return $scenario->option('thold_notify_alerts_to_warning_recipients', 'on');
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

test('alert restoral is mailed while awaiting acknowledgment', function (): void {
	$outcome = restoral_notification_acknowledgment_copiedToWarningList(restoral_notification_acknowledgment_restored([
		'notify_alert'   => 1,
		'notify_warning' => 2,
	]))->poll();

	$this->assertSame(2, $outcome->mailCount());
	$this->assertSame(STAT_NORMAL, $outcome->persistedAlertState());
});

test('suspendible alert restoral is mailed while awaiting acknowledgment', function (): void {
	$outcome = restoral_notification_acknowledgment_restored([
		'persist_ack' => '',
		'reset_ack'   => 'on',
	])->poll();

	$this->assertSame(1, $outcome->mailCount());
});

test('warning restoral is mailed while awaiting acknowledgment', function (): void {
	$outcome = restoral_notification_acknowledgment_restored([
		'thold_hi'                 => 1000,
		'thold_warning_hi'         => 90,
		'thold_fail_count'         => 0,
		'thold_warning_fail_count' => 3,
		'notify_warning_extra'     => 'warn@example.org',
	])->poll();

	$this->assertSame(1, $outcome->mailCount());
	$this->assertStringStartsWith('warn@example.org', $outcome->recipients()[0]);
});

test('restoral is not mailed when restoration email is disabled', function (): void {
	$outcome = restoral_notification_acknowledgment_restored(['restored_alert' => 'on'])->poll();

	$this->assertSame(0, $outcome->mailCount());
});

test('baseline restoral is mailed while awaiting acknowledgment', function (): void {
	$outcome = restoral_notification_acknowledgment_copiedToWarningList(restoral_notification_acknowledgment_restored([
		'thold_type'     => 1,
		'bl_pct_up'      => 10,
		'bl_alert'       => STAT_HI,
		'bl_fail_count'  => 3,
		'notify_alert'   => 1,
		'notify_warning' => 2,
	]))->referenceStatistics(50, 50, 50, 50)->poll();

	$this->assertSame(2, $outcome->mailCount());
});

test('time based alert restoral is mailed while awaiting acknowledgment', function (): void {
	$scenario = restoral_notification_acknowledgment_copiedToWarningList(restoral_notification_acknowledgment_restored([
		'thold_type'                => 2,
		'time_hi'                   => 90,
		'time_fail_trigger'         => 1,
		'time_warning_fail_trigger' => 3,
		'notify_alert'              => 1,
		'notify_warning'            => 2,
	]));

	array_unshift(CactiStubs::$matchedReturns['db_fetch_cell_prepared'], ['SELECT COUNT(id)', 1]);

	$outcome = $scenario->poll();

	$this->assertSame(2, $outcome->mailCount());
});

test('time based restoral resets state when restoration email is disabled', function (): void {
	$scenario = restoral_notification_acknowledgment_restored([
		'thold_type'                => 2,
		'time_hi'                   => 90,
		'time_fail_trigger'         => 1,
		'time_warning_fail_trigger' => 3,
		'restored_alert'            => 'on',
	]);

	array_unshift(CactiStubs::$matchedReturns['db_fetch_cell_prepared'], ['SELECT COUNT(id)', 1]);

	$outcome = $scenario->poll();

	$this->assertSame(0, $outcome->mailCount());
	$this->assertSame([], $outcome->logStatuses());
	$this->assertSame(STAT_NORMAL, $outcome->persistedAlertState());
});
