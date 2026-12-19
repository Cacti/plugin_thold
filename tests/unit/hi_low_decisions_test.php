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

/*
 * The pure decisions behind Hi / Low evaluation (#906): which limits a
 * reading breaches, how a breach counter advances, and when a re-alert is
 * held back.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	CactiStubs::reset();
});

function thold_hilow_row(array $overrides = []): array {
	return $overrides + ['lastread' => 50, 'thold_hi' => '', 'thold_low' => '', 'thold_warning_hi' => '', 'thold_warning_low' => ''];
}

it('classifies a reading against each Hi / Low limit', function () {
	$limits = ['thold_hi' => '90', 'thold_low' => '10', 'thold_warning_hi' => '80', 'thold_warning_low' => '20'];

	expect(thold_hilow_classify(thold_hilow_row(['lastread' => 95] + $limits)))
		->toBe(['breach_up' => true, 'breach_down' => false, 'warning_breach_up' => true, 'warning_breach_down' => false]);

	expect(thold_hilow_classify(thold_hilow_row(['lastread' => 15] + $limits)))
		->toBe(['breach_up' => false, 'breach_down' => false, 'warning_breach_up' => false, 'warning_breach_down' => true]);

	// On the limit is not a breach
	expect(thold_hilow_classify(thold_hilow_row(['lastread' => 90] + $limits))['breach_up'])->toBeFalse();
});

it('treats an empty limit as unset and a non-numeric reading as no breach', function () {
	expect(array_filter(thold_hilow_classify(thold_hilow_row(['lastread' => -1000]))))->toBe([]);
	expect(array_filter(thold_hilow_classify(thold_hilow_row(['lastread' => 'U', 'thold_hi' => '1']))))->toBe([]);
});

it('notifies when the breach count reaches the trigger, and only then without a repeat', function () {
	expect(thold_breach_count_step(0, 2, 0, false))->toBe(['count' => 1, 'ra' => false, 'notify' => false]);
	expect(thold_breach_count_step(1, 2, 0, false))->toBe(['count' => 2, 'ra' => false, 'notify' => true]);
	expect(thold_breach_count_step(2, 2, 0, false))->toBe(['count' => 3, 'ra' => false, 'notify' => false]);
});

it('re-alerts on each multiple of the repeat interval past the trigger', function () {
	expect(thold_breach_count_step(5, 2, 3, false))->toBe(['count' => 6, 'ra' => true, 'notify' => true]);
	expect(thold_breach_count_step(6, 2, 3, false))->toBe(['count' => 7, 'ra' => false, 'notify' => false]);

	// A multiple of the interval that is not past the trigger is the first alert, not a re-alert
	expect(thold_breach_count_step(2, 3, 3, false))->toBe(['count' => 3, 'ra' => false, 'notify' => true]);
});

it('neither counts nor notifies while the device is in maintenance', function () {
	expect(thold_breach_count_step(1, 2, 0, true))->toBe(['count' => 1, 'ra' => false, 'notify' => false]);
	expect(thold_breach_count_step(6, 2, 3, true))->toBe(['count' => 6, 'ra' => true, 'notify' => false]);
});

it('counts an empty fail count and repeat interval as zero (#979)', function () {
	expect(thold_breach_count_step('', 2, '', false))->toBe(['count' => 1, 'ra' => false, 'notify' => false]);
	expect(thold_breach_count_step(null, 1, '', false))->toBe(['count' => 1, 'ra' => false, 'notify' => true]);
});

it('holds back a re-alert only when the acknowledgment is reset and cleared', function () {
	$row = ['reset_ack' => 'on', 'acknowledgment' => ''];

	expect(thold_realert_suspended(true, $row))->toBeTrue();
	expect(thold_realert_suspended(false, $row))->toBeFalse();
	expect(thold_realert_suspended(true, ['acknowledgment' => 'on'] + $row))->toBeFalse();
	expect(thold_realert_suspended(true, ['reset_ack' => ''] + $row))->toBeFalse();
});

it('stamps a new breach and requires an acknowledgment when configured', function () {
	$before = time();
	thold_mark_new_breach(['id' => 3, 'persist_ack' => '', 'reset_ack' => '']);
	thold_mark_new_breach(['id' => 4, 'persist_ack' => 'on', 'reset_ack' => '']);
	$after = time();

	$calls = CactiStubs::callsTo('db_execute_prepared');
	$sql   = array_map(fn($call) => preg_replace('/\s+/', ' ', $call['sql']) . ' ' . json_encode(array_slice($call['params'], -1)), $calls);

	// The breach is stamped with the PHP clock that also times its log row
	expect($sql)->toBe([
		'UPDATE thold_data SET lastchanged = FROM_UNIXTIME(?) WHERE id = ? [3]',
		'UPDATE thold_data SET lastchanged = FROM_UNIXTIME(?) WHERE id = ? [4]',
		'UPDATE thold_data SET acknowledgment = "on" WHERE id = ? [4]',
	])->and($calls[0]['params'][0])->toBeGreaterThanOrEqual($before)
		->and($calls[1]['params'][0])->toBeLessThanOrEqual($after);
});

it('only logs the restoral of an alert while the device is in maintenance', function () {
	$base = $GLOBALS['config']['base_path'];

	try {
		$outcome = ThresholdScenario::threshold(['thold_hi' => '90', 'lastread' => 50, 'thold_alert' => 2, 'thold_fail_count' => 3])
			->inMaintenance()
			->poll();
	} finally {
		$GLOBALS['config']['base_path'] = $base;
	}

	$log = array_values(array_filter(CactiStubs::callsTo('sql_save'), fn($call) => $call['sql'] === 'plugin_thold_log'));

	expect($outcome->logStatuses())->toBe([ST_NOTIFYRS])
		->and($outcome->mailCount())->toBe(0)
		->and($log[0]['params']['description'])->toContain('Only logging, maint device');
});
