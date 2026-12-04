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
final class TholdRecentRecoveryTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return array<string, array{0: mixed, 1: int}>
	 */
	public static function recentTimeProvider(): array {
		return [
			'unset'         => [null, 1800],
			'ten minutes'   => ['600', 600],
			'eight hours'   => ['28800', 28800],
			'not an option' => ['999', 1800],
		];
	}

	/**
	 * @dataProvider recentTimeProvider
	 *
	 * @param mixed $setting
	 * @param int   $expected
	 *
	 * @return void
	 */
	public function testRecentSecondsUsesOnlyOfferedWindows($setting, int $expected): void {
		if ($setting !== null) {
			CactiStubs::$configOptions['thold_recent_time'] = $setting;
		}

		$this->assertSame($expected, thold_recent_seconds());
	}

	/**
	 * @return void
	 */
	public function testOfferedWindowsAndRefreshIntervals(): void {
		$this->assertSame([600, 1200, 1800, 3600, 7200, 14400, 28800], array_keys(thold_recent_times()));
		$this->assertSame([0, 30, 60, 120, 300, 600], array_keys(thold_refresh_intervals()));
	}

	/**
	 * @return void
	 */
	public function testRecoveredFiltersUseTheRecentWindow(): void {
		CactiStubs::$configOptions['thold_recent_time'] = '7200';

		CactiStubs::$requestVars['state'] = '108';
		$recovered = thold_get_state_filter('108');

		// Recovered is exactly the Ok status plus a recent restoral, so the pill and the filter agree
		$this->assertSame('(' . thold_severity_sql() . ' = 5 AND ' . thold_recent_restoral_sql() . ')', $recovered);
		$this->assertStringContainsString('tl.status IN (0, 5)', $recovered);
		$this->assertStringContainsString('UNIX_TIMESTAMP() - 7200', $recovered);

		CactiStubs::$requestVars['state'] = '105';
		$this->assertSame('(' . thold_severity_sql() . ' = 5 AND NOT ' . thold_recent_restoral_sql() . ')', thold_get_state_filter('105'));

		CactiStubs::$requestVars['state'] = '0';
		$breached = thold_get_state_filter('0');

		CactiStubs::$requestVars['state'] = '8';
		$this->assertSame('(' . $breached . ' OR ' . $recovered . ')', thold_get_state_filter('8'));
	}

	/**
	 * @return void
	 */
	public function testStatusSortRanksRecoveredBetweenNoticeAndOk(): void {
		$this->assertSame('(CASE WHEN ' . thold_recently_recovered_sql() . ' THEN 4.5 ELSE ' . thold_severity_sql() . ' END)', thold_status_rank_sql());
	}

	/**
	 * @return void
	 */
	public function testEventTimesSkipTheQueryWithoutIds(): void {
		$this->assertSame([], thold_get_event_times([0, '']));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_assoc_prepared'));
	}

	/**
	 * @return void
	 */
	public function testEventTimesReturnLastBreachAndRecentRestoral(): void {
		CactiStubs::$configOptions['thold_recent_time'] = '600';
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM plugin_thold_log', [
			['threshold_id' => '3', 'breach' => '1700000000', 'restoral' => '1700000600'],
			['threshold_id' => '9', 'breach' => null, 'restoral' => null],
		]);

		$before = time();
		$times  = thold_get_event_times([3, '9']);

		$this->assertSame([
			3 => ['breach' => 1700000000, 'restoral' => 1700000600],
			9 => ['breach' => null, 'restoral' => null],
		], $times);

		$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		$this->assertStringContainsString('status IN (1, 2, 3, 4, 6, 7, 8)', $call['sql']);
		$this->assertStringContainsString('WHERE threshold_id IN (?, ?)', $call['sql']);
		$this->assertSame([3, 9], array_slice($call['params'], 1));
		$this->assertGreaterThanOrEqual($before - 600, $call['params'][0]);
		$this->assertLessThanOrEqual(time() - 600, $call['params'][0]);
	}

	/**
	 * @return void
	 */
	public function testAutoRefreshScriptIsScopedToItsForm(): void {
		$script = thold_auto_refresh_script('form_devices');

		$this->assertStringContainsString('function tholdScheduleRefresh()', $script);
		$this->assertSame(2, substr_count($script, '$("#form_devices #auto_refresh")'));
		$this->assertStringContainsString('applyFilter();', $script);
	}

	/**
	 * @return void
	 */
	public function testAutoRefreshWaitsWhileTheSearchTextIsBeingEdited(): void {
		$script = thold_auto_refresh_script('thold');

		$this->assertStringContainsString('$("#thold #rfilter").val() !== $("#thold #rfilter").prop(\'defaultValue\')', $script);
	}
}
