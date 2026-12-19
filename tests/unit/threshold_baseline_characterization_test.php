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
 * What a baseline threshold does over one poll.
 *
 * This arm compares the reading against statistics rrdtool reports for a
 * reference window, so the scenario supplies those statistics rather than the
 * bounds the other two arms use. A reference average of 100 with a ten percent
 * band puts the normal range at 90 to 110.
 */

function threshold_baseline_characterization_baseline(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + [
		'thold_type'        => 1,
		'bl_type'           => 0,
		'bl_pct_up'         => 10,
		'bl_pct_down'       => 10,
		'bl_ref_time_range' => 3600,
		'bl_fail_trigger'   => 1,
	])
		->alertRecipient('ops@example.org')
		->referenceStatistics(100, 100, 100, 100);
}

function threshold_baseline_characterization_cfAverageBaselineTypeProvider() : array {
	return [
		'type 5, percentage deviation (#960)' => [5],
		'type 7, absolute deviation (#966)'   => [7],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

test('reading inside the band emits nothing', function (): void {
	$outcome = threshold_baseline_characterization_baseline(['lastread' => 100])->poll();

	expect($outcome->isSilent())->toBeTrue();
	expect($outcome->thold['bl_alert'])->toBe(0);
});

test('reading above the band alerts', function (): void {
	$outcome = threshold_baseline_characterization_baseline(['lastread' => 500])->poll();

	expect($outcome->thold['bl_alert'])->toBe(STAT_HI);
	expect($outcome->logStatuses())->toBe([ST_NOTIFYAL]);
	expect($outcome->mailCount())->toBe(1);
});

test('reading below the band alerts', function (): void {
	$outcome = threshold_baseline_characterization_baseline(['lastread' => 1])->poll();

	expect($outcome->thold['bl_alert'])->toBe(STAT_LO);
	expect($outcome->logStatuses())->toBe([ST_NOTIFYAL]);
	expect($outcome->mailCount())->toBe(1);
});

test('returning to the band notifies the restoral', function (): void {
	$outcome = threshold_baseline_characterization_baseline([
		'lastread'      => 100,
		'bl_alert'      => STAT_HI,
		'bl_fail_count' => 3,
	])->poll();

	expect($outcome->thold['bl_alert'])->toBe(0);
	expect($outcome->logStatuses())->toBe([ST_RESTORAL]);
	expect($outcome->mailCount())->toBe(1);
});

test('missing reference statistics emits nothing', function (): void {
	$outcome = ThresholdScenario::threshold([
		'thold_type'  => 1,
		'bl_type'     => 0,
		'bl_pct_up'   => 10,
		'bl_pct_down' => 10,
		'lastread'    => 50,
	])->alertRecipient('ops@example.org')->poll();

	expect($outcome->thold['bl_alert'])->toBe(-1);
	expect($outcome->isSilent())->toBeTrue();
});

test('cf deviation without aconsolidation function emits nothing', function (): void {
	$outcome = threshold_baseline_characterization_baseline([
		'bl_type'  => 1,
		'bl_cf'    => '',
		'lastread' => 500,
	])->poll();

	expect($outcome->thold['bl_alert'])->toBe(0);
	expect($outcome->isSilent())->toBeTrue();
});

test('breach below the trigger does not notify', function (): void {
	$outcome = threshold_baseline_characterization_baseline([
		'lastread'        => 500,
		'bl_fail_trigger' => 3,
		'bl_fail_count'   => 0,
	])->poll();

	expect($outcome->mailCount())->toBe(0);
});

test('maintenance window suppresses notification', function (): void {
	$outcome = threshold_baseline_characterization_baseline(['lastread' => 500])->inMaintenance()->poll();

	expect($outcome->mailCount())->toBe(0);
});

test('breach awaiting acknowledgment is mailed', function (): void {
	$outcome = threshold_baseline_characterization_baseline([
		'lastread'       => 500,
		'acknowledgment' => 'on',
	])->poll();

	expect($outcome->mailCount())->toBe(1);
});

test('absolute deviation uses the band as an amount', function (): void {
	$inside = threshold_baseline_characterization_baseline([
		'bl_type'     => 2,
		'lastread'    => 105,
		'bl_pct_up'   => 10,
		'bl_pct_down' => 10,
	])->poll();

	expect($inside->thold['bl_alert'])->toBe(0);
});

test('absolute deviation alerts outside the amount', function (): void {
	$outcome = threshold_baseline_characterization_baseline([
		'bl_type'     => 2,
		'lastread'    => 200,
		'bl_pct_up'   => 10,
		'bl_pct_down' => 10,
	])->poll();

	expect($outcome->thold['bl_alert'])->toBe(STAT_HI);
});

test('percentage deviation of cf average bands the cf average', function (): void {
	// Not baseline(): its default statistics would answer the graph command first
	$outcome = ThresholdScenario::threshold([
		'thold_type'        => 1,
		'bl_type'           => 5,
		'bl_cf'             => 'MAX',
		'bl_pct_up'         => 10,
		'bl_pct_down'       => 10,
		'bl_ref_time_range' => 3600,
		'bl_fail_trigger'   => 1,
		'lastread'          => 150,
	])
		->alertRecipient('ops@example.org')
		->referenceStatistics(100, 130, 100, 100, 'traffic_in', 130)
		->poll();

	expect((float) $outcome->thold['thold_low'])->toEqualWithDelta(117, 0.0001);
	expect((float) $outcome->thold['thold_hi'])->toEqualWithDelta(143, 0.0001);
	expect($outcome->thold['bl_alert'])->toBe(STAT_HI);
});

test('cf average types without acf average band the plain average', function (int $bl_type): void {
	$outcome = ThresholdScenario::threshold([
		'thold_type'        => 1,
		'bl_type'           => $bl_type,
		'bl_cf'             => '',
		'bl_pct_up'         => 10,
		'bl_pct_down'       => 10,
		'bl_ref_time_range' => 3600,
		'bl_fail_trigger'   => 1,
		'lastread'          => 105,
	])
		->alertRecipient('ops@example.org')
		->referenceStatistics(100, 130, 100, 100)
		->poll();

	expect((float) $outcome->thold['thold_low'])->toEqualWithDelta(90, 0.0001);
	expect((float) $outcome->thold['thold_hi'])->toEqualWithDelta(110, 0.0001);
	expect($outcome->thold['bl_alert'])->toBe(STAT_NORMAL);
})->with(threshold_baseline_characterization_cfAverageBaselineTypeProvider());
