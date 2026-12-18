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
 * What a time-based threshold does over one poll.
 *
 * This arm is a copy of the hi/low arm that has drifted, so several tests here
 * exist to record where the two now disagree. Those are marked, with the issue
 * that tracks the disagreement.
 */

function threshold_time_based_characterization_bounded(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + [
		'thold_type' => 2,
		'time_hi'    => 90,
		'time_low'   => 10,
	])->alertRecipient('ops@example.org');
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

test('reading inside both bounds emits nothing', function (): void {
	$outcome = threshold_time_based_characterization_bounded(['lastread' => 50])->poll();

	$this->assertTrue($outcome->isSilent());
});

test('breach at trigger notifies and logs the alert', function (): void {
	$outcome = threshold_time_based_characterization_bounded(['lastread' => 95, 'time_fail_trigger' => 1])->poll();

	$this->assertSame(1, $outcome->mailCount());
	$this->assertSame([ST_NOTIFYAL], $outcome->logStatuses());
	$this->assertSame(STAT_HI, $outcome->persistedAlertState());
});

test('breach below the lower bound records the low state', function (): void {
	$outcome = threshold_time_based_characterization_bounded(['lastread' => 5, 'time_fail_trigger' => 1])->poll();

	$this->assertSame(STAT_LO, $outcome->persistedAlertState());
});

test('restoral logs and mails the alert recipients', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'                  => 50,
		'thold_alert'               => STAT_HI,
		'thold_fail_count'          => 3,
		'time_fail_trigger'         => 0,
		'time_warning_fail_trigger' => 0,
	])->poll();

	$this->assertSame([ST_NOTIFYRS], $outcome->logStatuses());
	$this->assertSame(STAT_NORMAL, $outcome->persistedAlertState());
	$this->assertSame(1, $outcome->mailCount());
	$this->assertStringStartsWith('ops@example.org', $outcome->recipients()[0]);
});

test('restoral resets the fail counts', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'                  => 50,
		'thold_alert'               => STAT_HI,
		'thold_fail_count'          => 3,
		'thold_warning_fail_count'  => 2,
		'time_fail_trigger'         => 0,
		'time_warning_fail_trigger' => 0,
	])->poll();

	$this->assertSame(['alert' => 0, 'warning' => 0], $outcome->persistedFailCounts());
});

test('restoral clears acknowledgment when reset ack enabled', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'         => 50,
		'thold_alert'      => STAT_HI,
		'thold_fail_count' => 3,
		'acknowledgment'   => 'on',
		'reset_ack'        => 'on',
	])->poll();

	$this->assertTrue($outcome->acknowledgmentCleared());
});

test('maintenance window suppresses notification', function (): void {
	$scenario = threshold_time_based_characterization_bounded(['lastread' => 95, 'time_fail_trigger' => 1])
		->inMaintenance();
		$fixture_root = realpath(dirname(__DIR__) . '/Fixtures');
	$base_path    = realpath($GLOBALS['config']['base_path']);

	$this->assertNotFalse($fixture_root);
	$this->assertNotFalse($base_path);
	$this->assertStringStartsWith($fixture_root . DIRECTORY_SEPARATOR, $base_path . DIRECTORY_SEPARATOR);

	$outcome = $scenario->poll();

	$this->assertSame(0, $outcome->mailCount());
});

test('breach awaiting acknowledgment is mailed', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'          => 95,
		'time_fail_trigger' => 1,
		'acknowledgment'    => 'on',
	])->poll();

	$this->assertSame(1, $outcome->mailCount());
});

test('unknown reading emits no alert', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'         => 'U',
		'thold_alert'      => 2,
		'thold_fail_count' => 3,
	])->poll();

	$this->assertSame(0, $outcome->mailCount());
	$this->assertNull($outcome->persistedAlertState());
});

test('threshold with no bounds never breaches', function (): void {
	$outcome = ThresholdScenario::threshold(['thold_type' => 2, 'lastread' => 99999])
		->alertRecipient('ops@example.org')
		->poll();

	$this->assertTrue($outcome->isSilent());
});
