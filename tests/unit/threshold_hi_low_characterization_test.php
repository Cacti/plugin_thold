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
 * What a hi/low threshold does over one poll.
 *
 * These record present behaviour so the evaluator can be restructured without
 * changing it. Where present behaviour is a filed bug the assertion says so
 * and names the issue, so the fix is a deliberate edit here rather than a
 * silent change in a refactor.
 */

function threshold_hi_low_characterization_bounded(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + [
		'thold_hi'          => 90,
		'thold_low'         => 10,
		'thold_warning_hi'  => 80,
		'thold_warning_low' => 20,
	])->alertRecipient('ops@example.org');
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

test('reading inside both bounds emits nothing', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 50])->poll();

	$this->assertTrue($outcome->isSilent());
	$this->assertSame([], CactiStubs::callsTo('db_fetch_row_prepared'));
});

test('breach at trigger notifies and logs the alert', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 95, 'thold_fail_trigger' => 1])->poll();

	$this->assertSame(1, $outcome->mailCount());
	$this->assertSame([ST_NOTIFYAL], $outcome->logStatuses());
	$this->assertTrue($outcome->touchedLastChanged());

	/*
	 * The legacy contact list is joined with the global address and the
	 * device address whether or not those are set, so the To header carries
	 * trailing empty entries. Recorded, not endorsed.
	 */
	$this->assertSame(['ops@example.org,,'], $outcome->recipients());
});

test('breach below trigger counts but does not notify', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'           => 95,
		'thold_fail_trigger' => 3,
		'thold_fail_count'   => 0,
	])->poll();

	$this->assertSame(0, $outcome->mailCount());

	/*
	 * No log row either. ST_TRIGGERA exists for this case but is only
	 * written by the time-based arm, so a hi/low threshold counting up to
	 * its trigger leaves no trace in the log.
	 */
	$this->assertSame([], $outcome->logStatuses());

	/*
	 * An alert breach also zeroes the warning counter, so a threshold that
	 * crosses the warning bound on its way up loses that progress.
	 */
	$this->assertSame(['alert' => 1, 'warning' => 0], $outcome->persistedFailCounts());
});

test('alert state is recorded before the trigger is met', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'           => 95,
		'thold_fail_trigger' => 3,
	])->poll();

	$this->assertSame(STAT_HI, $outcome->persistedAlertState());
});

test('breach below the lower bound records the low state', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 5])->poll();

	$this->assertSame(STAT_LO, $outcome->persistedAlertState());
	$this->assertSame([ST_NOTIFYAL], $outcome->logStatuses());
});

test('reading between warning and alert bounds notifies the warning', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 85])->poll();

	$this->assertSame([ST_NOTIFYWA], $outcome->logStatuses());
});

test('falling from alert into the warning band notifies the downgrade', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'                 => 85,
		'thold_alert'              => STAT_HI,
		'thold_fail_count'         => 5,
		'thold_warning_fail_count' => 5,
	])->poll();

	$this->assertSame([ST_NOTIFYAW], $outcome->logStatuses());
	$this->assertStringStartsWith('ALERT > WARNING', $outcome->subjects()[0]);
});

test('restoral from alert notifies and clears the state', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'         => 50,
		'thold_alert'      => STAT_HI,
		'thold_fail_count' => 3,
	])->poll();

	$this->assertSame([ST_NOTIFYRS], $outcome->logStatuses());
	$this->assertSame(STAT_NORMAL, $outcome->persistedAlertState());
	$this->assertSame(1, $outcome->mailCount());
});

test('restoral resets both fail counts', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'                 => 50,
		'thold_alert'              => STAT_HI,
		'thold_fail_count'         => 3,
		'thold_warning_fail_count' => 2,
	])->poll();

	$this->assertSame(['alert' => 0, 'warning' => 0], $outcome->persistedFailCounts());
});

test('repeat alert notifies again on the configured interval', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'           => 95,
		'thold_fail_trigger' => 1,
		'thold_fail_count'   => 3,
		'repeat_alert'       => 2,
	])->poll();

	$this->assertSame([ST_NOTIFYRA], $outcome->logStatuses());
});

test('repeat alert stays quiet between intervals', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'           => 95,
		'thold_fail_trigger' => 1,
		'thold_fail_count'   => 1,
		'repeat_alert'       => 3,
	])->poll();

	$this->assertSame(0, $outcome->mailCount());
});

test('breach awaiting acknowledgment is mailed', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'       => 95,
		'acknowledgment' => 'on',
	])->poll();

	$this->assertSame(1, $outcome->mailCount());
});

test('persist ack sets the acknowledgment on first notification', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'    => 95,
		'persist_ack' => 'on',
	])->poll();

	$this->assertTrue($outcome->acknowledged());
});

test('maintenance window suppresses notification', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 95])->inMaintenance()->poll();

	$this->assertSame(0, $outcome->mailCount());
	$this->assertSame([], $outcome->logStatuses());
});

test('unknown reading emits no alert', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'         => 'U',
		'thold_alert'      => 2,
		'thold_fail_count' => 3,
	])->poll();

	$this->assertSame(0, $outcome->mailCount());
	$this->assertNull($outcome->persistedAlertState());
});

test('threshold with no bounds never breaches', function (): void {
	$outcome = ThresholdScenario::threshold(['lastread' => 99999])
		->alertRecipient('ops@example.org')
		->poll();

	$this->assertTrue($outcome->isSilent());
});

test('disabled globally stops before any evaluation', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 95])
		->option('thold_disable_all', 'on')
		->poll();

	$this->assertTrue($outcome->isSilent());
});
