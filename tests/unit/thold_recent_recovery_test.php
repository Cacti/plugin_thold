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
 * Threshold Status view additions from #709: the Recent Time window that marks
 * a restored threshold as Recovered, the per-page last breach / restoral
 * lookup, and the auto-refresh timer.
 */

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('recent seconds uses only offered windows', function ($setting, int $expected) {
		if ($setting !== null) {
			CactiStubs::$configOptions['thold_recent_time'] = $setting;
		}

		expect(thold_recent_seconds())->toBe($expected);
	
})->with(function () {
		return [
			'unset'         => [null, 1800],
			'ten minutes'   => ['600', 600],
			'eight hours'   => ['28800', 28800],
			'not an option' => ['999', 1800],
		];
	
});

it('offered windows and refresh intervals', function () {
		expect(array_keys(thold_recent_times()))->toBe([600, 1200, 1800, 3600, 7200, 14400, 28800]);
		expect(array_keys(thold_refresh_intervals()))->toBe([0, 30, 60, 120, 300, 600]);
	
});

it('recovered filters use the recent window', function () {
		CactiStubs::$configOptions['thold_recent_time'] = '7200';

		CactiStubs::$requestVars['state'] = '108';
		$recovered = thold_get_state_filter('108');

		// Recovered is exactly the Ok status plus a recent restoral, so the pill and the filter agree
		expect($recovered)->toBe('(' . thold_severity_sql() . ' = 5 AND ' . thold_recent_restoral_sql() . ')');
		expect($recovered)->toContain('tl.status IN (0, 5)');
		expect($recovered)->toContain('UNIX_TIMESTAMP() - 7200');

		CactiStubs::$requestVars['state'] = '105';
		expect(thold_get_state_filter('105'))->toBe('(' . thold_severity_sql() . ' = 5 AND NOT ' . thold_recent_restoral_sql() . ')');

		CactiStubs::$requestVars['state'] = '0';
		$breached = thold_get_state_filter('0');

		CactiStubs::$requestVars['state'] = '8';
		expect(thold_get_state_filter('8'))->toBe('(' . $breached . ' OR ' . $recovered . ')');
	
});

it('status sort ranks recovered between notice and ok', function () {
		expect(thold_status_rank_sql())->toBe('(CASE WHEN ' . thold_recently_recovered_sql() . ' THEN 4.5 ELSE ' . thold_severity_sql() . ' END)');
	
});

it('event times skip the query without ids', function () {
		expect(thold_get_event_times([0, '']))->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);
	
});

it('event times return last breach and recent restoral', function () {
		CactiStubs::$configOptions['thold_recent_time'] = '600';
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM plugin_thold_log', [
			['threshold_id' => '3', 'breach' => '1700000000', 'restoral' => '1700000600'],
			['threshold_id' => '9', 'breach' => null, 'restoral' => null],
		]);

		$before = time();
		$times  = thold_get_event_times([3, '9']);

		expect($times)->toBe([
			3 => ['breach' => 1700000000, 'restoral' => 1700000600],
			9 => ['breach' => null, 'restoral' => null],
		]);

		$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($call['sql'])->toContain('status IN (1, 2, 3, 4, 6, 7, 8)');
		expect($call['sql'])->toContain('WHERE threshold_id IN (?, ?)');
		expect(array_slice($call['params'], 1))->toBe([3, 9]);
		expect($call['params'][0])->toBeGreaterThanOrEqual($before - 600);
		expect($call['params'][0])->toBeLessThanOrEqual(time() - 600);
	
});

it('auto refresh script is scoped to its form', function () {
		$script = thold_auto_refresh_script('form_devices');

		expect($script)->toContain('function tholdScheduleRefresh()');
		expect(substr_count($script, '$("#form_devices #auto_refresh")'))->toBe(2);
		expect($script)->toContain('applyFilter();');
	
});

it('auto refresh waits while the search text is being edited', function () {
		$script = thold_auto_refresh_script('thold');

		expect($script)->toContain('$("#thold #rfilter").val() !== $("#thold #rfilter").prop(\'defaultValue\')');
	
});
