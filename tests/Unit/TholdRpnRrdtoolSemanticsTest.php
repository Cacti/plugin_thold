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
 * Threshold expression operators that must mean what they mean in rrdtool's
 * src/rrd_rpncalc.c, with thold's U standing for rrdtool's NaN.
 *
 * Each expression is evaluated as the poller does, for a data source sampled
 * at 1700000300.
 */
final class TholdRpnRrdtoolSemanticsTest extends TestCase {
	private const SAMPLE_TIME = 1700000300;

	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @param string           $expression
	 * @param array<int, int>  $time_reindexed local_data_id => sample time.
	 *
	 * @return mixed
	 */
	private function evaluate($expression, array $time_reindexed = [4 => self::SAMPLE_TIME]) {
		$thold = [
			'id'             => 1,
			'name'           => 'CPU',
			'local_data_id'  => 4,
			'local_graph_id' => 7,
			'expression'     => $expression,
		];

		$reindexed = [4 => []];

		return thold_calculate_expression($thold, 0, $reindexed, $time_reindexed);
	}

	/**
	 * rrdtool compares an infinity with a finite number numerically.
	 *
	 * @return void
	 */
	public function testMinAndMaxCompareInfinitiesNumerically(): void {
		$this->assertEqualsWithDelta(3, $this->evaluate('INF,3,MIN'), 1.0e-9);
		$this->assertEqualsWithDelta(3, $this->evaluate('NEGINF,3,MAX'), 1.0e-9);
		$this->assertSame('NEGINF', $this->evaluate('INF,NEGINF,MIN'));
		$this->assertSame('INF', $this->evaluate('NEGINF,INF,MAX'));
	}

	/**
	 * An unknown operand makes MIN and MAX unknown, even beside an infinity.
	 *
	 * @return void
	 */
	public function testMinAndMaxWithAnUnknownOperandAreUnknown(): void {
		$this->assertSame('U', $this->evaluate('UNKN,INF,MIN'));
		$this->assertSame('U', $this->evaluate('NEGINF,UNKN,MAX'));
	}

	/**
	 * ATAN2 takes y then x: 1,0,ATAN2 is atan2(1, 0), a quarter turn.
	 *
	 * @return void
	 */
	public function testAtan2TakesYThenX(): void {
		$this->assertEqualsWithDelta(M_PI / 2, $this->evaluate('1,0,ATAN2'), 1.0e-9);
	}

	/**
	 * @return void
	 */
	public function testAtan2OfAnUnknownIsUnknown(): void {
		$this->assertSame('U', $this->evaluate('UNKN,1,ATAN2'));
	}

	/**
	 * Two unknowns added with ADDNAN stay unknown: a real zero would pass the
	 * unavailable-sample guard and be judged as a reading.
	 *
	 * @return void
	 */
	public function testAddnanOfTwoUnknownsIsUnknown(): void {
		$this->assertSame('U', $this->evaluate('UNKN,UNKN,ADDNAN'));
	}

	/**
	 * @return void
	 */
	public function testAddnanWithAnInfinityIsThatInfinity(): void {
		$this->assertSame('INF', $this->evaluate('INF,3,ADDNAN'));
		$this->assertSame('NEGINF', $this->evaluate('UNKN,NEGINF,ADDNAN'));
	}

	/**
	 * The mean of no values is unknown, not a missing stack entry.
	 *
	 * @return void
	 */
	public function testAvgOverNoValuesIsUnknown(): void {
		$this->assertSame('U', $this->evaluate('0,AVG'));
	}

	/**
	 * @return void
	 */
	public function testTimeIsTheSampleTime(): void {
		$this->assertSame(1, (int) $this->evaluate('1700000300,TIME,EQ'));
	}

	/**
	 * LTIME is the sample time shifted by the local offset from UTC.
	 *
	 * @return void
	 */
	public function testLtimeIsTheSampleTimeInLocalTime(): void {
		$timezone = date_default_timezone_get();
		date_default_timezone_set('America/New_York');

		try {
			// 1700000300 is in November, when New York is UTC-5.
			$this->assertEqualsWithDelta(self::SAMPLE_TIME - 18000, $this->evaluate('LTIME'), 1.0e-9);
		} finally {
			date_default_timezone_set($timezone);
		}
	}

	/**
	 * Without a sample time TIME has nothing to push, so the expression is
	 * unavailable rather than judged on the operand below it.
	 *
	 * @return void
	 */
	public function testTimeWithoutASampleTimeIsUnavailable(): void {
		$this->assertSame('', $this->evaluate('5,TIME', []));
		$this->assertTrue($GLOBALS['rpn_error']);
		$this->assertCount(1, array_filter(CactiStubs::$log, function ($line) {
			return strpos($line, '"TIME" needs the sample time') !== false;
		}));
	}

	/**
	 * rrdtool takes the else branch for an unknown condition.
	 *
	 * @return void
	 */
	public function testIfWithAnUnknownConditionTakesTheElseBranch(): void {
		$this->assertEqualsWithDelta(20, $this->evaluate('UNKN,10,20,IF'), 1.0e-9);
	}

	/**
	 * An unknown is not true, as in the comparisons (UNKN,1,GT is 0).
	 *
	 * @return void
	 */
	public function testAndAndOrDoNotCountAnUnknownAsTrue(): void {
		$this->assertSame('0', $this->evaluate('UNKN,1,AND'));
		$this->assertSame('0', $this->evaluate('UNKN,0,OR'));
		$this->assertSame('1', $this->evaluate('UNKN,1,OR'));
	}
}
