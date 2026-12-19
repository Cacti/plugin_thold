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

	expect($outcome->isSilent())->toBeTrue();
	expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
});

test('breach at trigger notifies and logs the alert', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 95, 'thold_fail_trigger' => 1])->poll();

	expect($outcome->mailCount())->toBe(1);
	expect($outcome->logStatuses())->toBe([ST_NOTIFYAL]);
	expect($outcome->touchedLastChanged())->toBeTrue();

	/*
	 * The legacy contact list is joined with the global address and the
	 * device address whether or not those are set, so the To header carries
	 * trailing empty entries. Recorded, not endorsed.
	 */
	expect($outcome->recipients())->toBe(['ops@example.org,,']);
});

test('breach below trigger counts but does not notify', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'           => 95,
		'thold_fail_trigger' => 3,
		'thold_fail_count'   => 0,
	])->poll();

	expect($outcome->mailCount())->toBe(0);

	/*
	 * No log row either. ST_TRIGGERA exists for this case but is only
	 * written by the time-based arm, so a hi/low threshold counting up to
	 * its trigger leaves no trace in the log.
	 */
	expect($outcome->logStatuses())->toBe([]);

	/*
	 * An alert breach also zeroes the warning counter, so a threshold that
	 * crosses the warning bound on its way up loses that progress.
	 */
	expect($outcome->persistedFailCounts())->toBe(['alert' => 1, 'warning' => 0]);
});

test('alert state is recorded before the trigger is met', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'           => 95,
		'thold_fail_trigger' => 3,
	])->poll();

	expect($outcome->persistedAlertState())->toBe(STAT_HI);
});

test('breach below the lower bound records the low state', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 5])->poll();

	expect($outcome->persistedAlertState())->toBe(STAT_LO);
	expect($outcome->logStatuses())->toBe([ST_NOTIFYAL]);
});

test('reading between warning and alert bounds notifies the warning', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 85])->poll();

	expect($outcome->logStatuses())->toBe([ST_NOTIFYWA]);
});

test('falling from alert into the warning band notifies the downgrade', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'                 => 85,
		'thold_alert'              => STAT_HI,
		'thold_fail_count'         => 5,
		'thold_warning_fail_count' => 5,
	])->poll();

	expect($outcome->logStatuses())->toBe([ST_NOTIFYAW]);
	expect($outcome->subjects()[0])->toStartWith('ALERT > WARNING');
});

test('restoral from alert notifies and clears the state', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'         => 50,
		'thold_alert'      => STAT_HI,
		'thold_fail_count' => 3,
	])->poll();

	expect($outcome->logStatuses())->toBe([ST_NOTIFYRS]);
	expect($outcome->persistedAlertState())->toBe(STAT_NORMAL);
	expect($outcome->mailCount())->toBe(1);
});

test('restoral resets both fail counts', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'                 => 50,
		'thold_alert'              => STAT_HI,
		'thold_fail_count'         => 3,
		'thold_warning_fail_count' => 2,
	])->poll();

	expect($outcome->persistedFailCounts())->toBe(['alert' => 0, 'warning' => 0]);
});

test('repeat alert notifies again on the configured interval', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'           => 95,
		'thold_fail_trigger' => 1,
		'thold_fail_count'   => 3,
		'repeat_alert'       => 2,
	])->poll();

	expect($outcome->logStatuses())->toBe([ST_NOTIFYRA]);
});

test('repeat alert stays quiet between intervals', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'           => 95,
		'thold_fail_trigger' => 1,
		'thold_fail_count'   => 1,
		'repeat_alert'       => 3,
	])->poll();

	expect($outcome->mailCount())->toBe(0);
});

test('breach awaiting acknowledgment is mailed', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'       => 95,
		'acknowledgment' => 'on',
	])->poll();

	expect($outcome->mailCount())->toBe(1);
});

test('persist ack sets the acknowledgment on first notification', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'    => 95,
		'persist_ack' => 'on',
	])->poll();

	expect($outcome->acknowledged())->toBeTrue();
});

test('maintenance window suppresses notification', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 95])->inMaintenance()->poll();

	expect($outcome->mailCount())->toBe(0);
	expect($outcome->logStatuses())->toBe([]);
});

test('unknown reading emits no alert', function (): void {
	$outcome = threshold_hi_low_characterization_bounded([
		'lastread'         => 'U',
		'thold_alert'      => 2,
		'thold_fail_count' => 3,
	])->poll();

	expect($outcome->mailCount())->toBe(0);
	expect($outcome->persistedAlertState())->toBeNull();
});

test('threshold with no bounds never breaches', function (): void {
	$outcome = ThresholdScenario::threshold(['lastread' => 99999])
		->alertRecipient('ops@example.org')
		->poll();

	expect($outcome->isSilent())->toBeTrue();
});

test('disabled globally stops before any evaluation', function (): void {
	$outcome = threshold_hi_low_characterization_bounded(['lastread' => 95])
		->option('thold_disable_all', 'on')
		->poll();

	expect($outcome->isSilent())->toBeTrue();
});
