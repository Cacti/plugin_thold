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

	expect($outcome->isSilent())->toBeTrue();
});

test('breach at trigger notifies and logs the alert', function (): void {
	$outcome = threshold_time_based_characterization_bounded(['lastread' => 95, 'time_fail_trigger' => 1])->poll();

	expect($outcome->mailCount())->toBe(1);
	expect($outcome->logStatuses())->toBe([ST_NOTIFYAL]);
	expect($outcome->persistedAlertState())->toBe(STAT_HI);
});

test('breach below the lower bound records the low state', function (): void {
	$outcome = threshold_time_based_characterization_bounded(['lastread' => 5, 'time_fail_trigger' => 1])->poll();

	expect($outcome->persistedAlertState())->toBe(STAT_LO);
});

test('restoral logs and mails the alert recipients', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'                  => 50,
		'thold_alert'               => STAT_HI,
		'thold_fail_count'          => 3,
		'time_fail_trigger'         => 0,
		'time_warning_fail_trigger' => 0,
	])->poll();

	expect($outcome->logStatuses())->toBe([ST_NOTIFYRS]);
	expect($outcome->persistedAlertState())->toBe(STAT_NORMAL);
	expect($outcome->mailCount())->toBe(1);
	expect($outcome->recipients()[0])->toStartWith('ops@example.org');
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

	expect($outcome->persistedFailCounts())->toBe(['alert' => 0, 'warning' => 0]);
});

test('restoral clears acknowledgment when reset ack enabled', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'         => 50,
		'thold_alert'      => STAT_HI,
		'thold_fail_count' => 3,
		'acknowledgment'   => 'on',
		'reset_ack'        => 'on',
	])->poll();

	expect($outcome->acknowledgmentCleared())->toBeTrue();
});

test('maintenance window suppresses notification', function (): void {
	$scenario = threshold_time_based_characterization_bounded(['lastread' => 95, 'time_fail_trigger' => 1])
		->inMaintenance();
		$fixture_root = realpath(dirname(__DIR__) . '/Fixtures');
	$base_path    = realpath($GLOBALS['config']['base_path']);

	expect($fixture_root)->not->toBeFalse();
	expect($base_path)->not->toBeFalse();
	expect($base_path . DIRECTORY_SEPARATOR)->toStartWith($fixture_root . DIRECTORY_SEPARATOR);

	$outcome = $scenario->poll();

	expect($outcome->mailCount())->toBe(0);
});

test('breach awaiting acknowledgment is mailed', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'          => 95,
		'time_fail_trigger' => 1,
		'acknowledgment'    => 'on',
	])->poll();

	expect($outcome->mailCount())->toBe(1);
});

test('unknown reading emits no alert', function (): void {
	$outcome = threshold_time_based_characterization_bounded([
		'lastread'         => 'U',
		'thold_alert'      => 2,
		'thold_fail_count' => 3,
	])->poll();

	expect($outcome->mailCount())->toBe(0);
	expect($outcome->persistedAlertState())->toBeNull();
});

test('threshold with no bounds never breaches', function (): void {
	$outcome = ThresholdScenario::threshold(['thold_type' => 2, 'lastread' => 99999])
		->alertRecipient('ops@example.org')
		->poll();

	expect($outcome->isSilent())->toBeTrue();
});
