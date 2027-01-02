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

/*
 * The decisions behind Time Based evaluation (#906): which limits a reading
 * breaches, how many breaches each window holds, and when a re-alert is due.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	CactiStubs::reset();
});

it('classifies a reading against each Time Based limit', function () {
	$row = ['time_hi' => '90', 'time_low' => '10', 'time_warning_hi' => '80', 'time_warning_low' => '20'];

	expect(thold_time_classify(['lastread' => 85] + $row))
		->toBe(['breach_up' => false, 'breach_down' => false, 'warning_breach_up' => true, 'warning_breach_down' => false]);
	expect(thold_time_classify(['lastread' => 5] + $row))
		->toBe(['breach_up' => false, 'breach_down' => true, 'warning_breach_up' => false, 'warning_breach_down' => true]);
	expect(array_filter(thold_time_classify(['lastread' => 'U'] + $row)))->toBe([]);
	expect(array_filter(thold_time_classify(['lastread' => 1000, 'time_hi' => '', 'time_low' => '', 'time_warning_hi' => '', 'time_warning_low' => ''])))->toBe([]);
});

it('counts every logged breach in each window, alert breaches included in the warning count', function () {
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_step', 300);
	CactiStubs::willReturn('db_fetch_cell_prepared', 4);
	CactiStubs::willReturn('db_fetch_cell_prepared', 2);

	$before = time();
	$window = thold_time_window_counts(['id' => 7, 'local_data_id' => 3, 'time_fail_trigger' => 3, 'time_fail_length' => 2,
		'time_warning_fail_trigger' => 5, 'time_warning_fail_length' => 4]);

	expect($window['step'])->toBe(300)
		->and($window['trigger'])->toBe(3)
		->and($window['failures'])->toBe(4)
		->and($window['warning_trigger'])->toBe(5)
		->and($window['warning_failures'])->toBe(6)
		->and($window['time'])->toBeGreaterThanOrEqual($before - 600)->toBeLessThanOrEqual(time() - 600)
		->and($window['warning_time'])->toBeGreaterThanOrEqual($before - 1200)->toBeLessThanOrEqual(time() - 1200);

	$counts = array_values(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'), fn($call) => strpos($call['sql'], 'COUNT(id)') !== false));

	expect($counts[0]['params'])->toBe([7, ST_TRIGGERA, ST_NOTIFYRA, ST_NOTIFYAL, $window['time']])
		->and($counts[1]['params'])->toBe([7, ST_NOTIFYWA, ST_TRIGGERW, ST_NOTIFYRAW, $window['warning_time']]);
});

it('is due a re-alert only at or past the trigger, when it repeats, has notified this breach and the interval has passed', function () {
	$now = 10000;

	expect(thold_time_realert_due(true, 4, 3, 2, 9000, 600, $now))->toBeTrue();
	expect(thold_time_realert_due(true, 4, 3, 2, 9000, 1000, $now))->toBeTrue();
	expect(thold_time_realert_due(true, 3, 3, 2, 9000, 600, $now))->toBeTrue();
	expect(thold_time_realert_due(true, 4, 3, 2, 9500, 600, $now))->toBeFalse();
	expect(thold_time_realert_due(true, 2, 3, 2, 9000, 600, $now))->toBeFalse();
	expect(thold_time_realert_due(false, 4, 3, 2, 9000, 600, $now))->toBeFalse();
	expect(thold_time_realert_due(true, 4, 3, 0, 9000, 600, $now))->toBeFalse();
	expect(thold_time_realert_due(true, 4, 3, 2, '', 600, $now))->toBeFalse();
});

it('counts the windows when the step and fail lengths are missing (#979)', function () {
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_step', false);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(id)', false);

	$before = time();
	$window = thold_time_window_counts(['id' => 7, 'local_data_id' => 3, 'time_fail_trigger' => 3, 'time_fail_length' => '',
		'time_warning_fail_trigger' => 5, 'time_warning_fail_length' => '']);

	expect($window['step'])->toBe(0)
		->and($window['failures'])->toBe(0)
		->and($window['warning_failures'])->toBe(0)
		->and($window['time'])->toBeGreaterThanOrEqual($before);
});
