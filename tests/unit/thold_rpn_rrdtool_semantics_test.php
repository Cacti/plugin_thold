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

define('thold_test_thold_rpn_rrdtool_semantics_SAMPLE_TIME', 1700000300);

function thold_test_thold_rpn_rrdtool_semantics_evaluate($expression, array $time_reindexed = [4 => thold_test_thold_rpn_rrdtool_semantics_SAMPLE_TIME]) {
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

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('min and max compare infinities numerically', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('INF,3,MIN'))->toEqualWithDelta(3, 1.0e-9);
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('NEGINF,3,MAX'))->toEqualWithDelta(3, 1.0e-9);
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('INF,NEGINF,MIN'))->toBe('NEGINF');
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('NEGINF,INF,MAX'))->toBe('INF');
	
});

it('min and max with an unknown operand are unknown', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('UNKN,INF,MIN'))->toBe('U');
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('NEGINF,UNKN,MAX'))->toBe('U');
	
});

it('atan2 takes y then x', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('1,0,ATAN2'))->toEqualWithDelta(M_PI / 2, 1.0e-9);
	
});

it('atan2 of an unknown is unknown', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('UNKN,1,ATAN2'))->toBe('U');
	
});

it('addnan of two unknowns is unknown', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('UNKN,UNKN,ADDNAN'))->toBe('U');
	
});

it('addnan with an infinity is that infinity', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('INF,3,ADDNAN'))->toBe('INF');
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('UNKN,NEGINF,ADDNAN'))->toBe('NEGINF');
	
});

it('avg over no values is unknown', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('0,AVG'))->toBe('U');
	
});

it('time is the sample time', function () {
		expect((int) thold_test_thold_rpn_rrdtool_semantics_evaluate('1700000300,TIME,EQ'))->toBe(1);
	
});

it('ltime is the sample time in local time', function () {
		$timezone = date_default_timezone_get();
		date_default_timezone_set('America/New_York');

		try {
			// 1700000300 is in November, when New York is UTC-5.
			expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('LTIME'))->toEqualWithDelta(thold_test_thold_rpn_rrdtool_semantics_SAMPLE_TIME - 18000, 1.0e-9);
		} finally {
			date_default_timezone_set($timezone);
		}
	
});

it('time without a sample time is unavailable', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('5,TIME', []))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
		expect(array_filter(CactiStubs::$log, function ($line) {
			return strpos($line, '"TIME" needs the sample time') !== false;
		}))->toHaveCount(1);
	
});

it('if with an unknown condition takes the else branch', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('UNKN,10,20,IF'))->toEqualWithDelta(20, 1.0e-9);
	
});

it('and and or do not count an unknown as true', function () {
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('UNKN,1,AND'))->toBe('0');
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('UNKN,0,OR'))->toBe('0');
		expect(thold_test_thold_rpn_rrdtool_semantics_evaluate('UNKN,1,OR'))->toBe('1');
	
});
