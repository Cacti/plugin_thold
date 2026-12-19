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
 * Threshold expression operators that must mean what they mean in rrdtool's
 * src/rrd_rpncalc.c, with thold's U standing for rrdtool's NaN.
 *
 * Each expression is evaluated as the poller does, for a data source sampled
 * at 1700000300.
 */

if (!defined('THOLD_RPN_RRDTOOL_SEMANTICS_SAMPLE_TIME')) {
	define('THOLD_RPN_RRDTOOL_SEMANTICS_SAMPLE_TIME', 1700000300);
}

function thold_rpn_rrdtool_semantics_evaluate($expression, array $time_reindexed = [4 => THOLD_RPN_RRDTOOL_SEMANTICS_SAMPLE_TIME]) {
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

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('min and max compare infinities numerically', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('INF,3,MIN'))->toEqualWithDelta(3, 1.0e-9);
	expect(thold_rpn_rrdtool_semantics_evaluate('NEGINF,3,MAX'))->toEqualWithDelta(3, 1.0e-9);
	expect(thold_rpn_rrdtool_semantics_evaluate('INF,NEGINF,MIN'))->toBe('NEGINF');
	expect(thold_rpn_rrdtool_semantics_evaluate('NEGINF,INF,MAX'))->toBe('INF');
});

test('min and max with an unknown operand are unknown', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('UNKN,INF,MIN'))->toBe('U');
	expect(thold_rpn_rrdtool_semantics_evaluate('NEGINF,UNKN,MAX'))->toBe('U');
});

test('atan2 takes ythen x', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('1,0,ATAN2'))->toEqualWithDelta(M_PI / 2, 1.0e-9);
});

test('atan2 of an unknown is unknown', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('UNKN,1,ATAN2'))->toBe('U');
});

test('addnan of two unknowns is unknown', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('UNKN,UNKN,ADDNAN'))->toBe('U');
});

test('addnan with an infinity is that infinity', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('INF,3,ADDNAN'))->toBe('INF');
	expect(thold_rpn_rrdtool_semantics_evaluate('UNKN,NEGINF,ADDNAN'))->toBe('NEGINF');
});

test('avg over no values is unknown', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('0,AVG'))->toBe('U');
});

test('time is the sample time', function (): void {
	expect((int) thold_rpn_rrdtool_semantics_evaluate('1700000300,TIME,EQ'))->toBe(1);
});

test('ltime is the sample time in local time', function (): void {
	$timezone = date_default_timezone_get();
	date_default_timezone_set('America/New_York');

	try {
		// 1700000300 is in November, when New York is UTC-5.
		expect(thold_rpn_rrdtool_semantics_evaluate('LTIME'))->toEqualWithDelta(THOLD_RPN_RRDTOOL_SEMANTICS_SAMPLE_TIME - 18000, 1.0e-9);
	} finally {
		date_default_timezone_set($timezone);
	}
});

test('time without asample time is unavailable', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('5,TIME', []))->toBe('');
	expect($GLOBALS['rpn_error'])->toBeTrue();
	expect(array_filter(CactiStubs::$log, function ($line) {
		return strpos($line, '"TIME" needs the sample time') !== false;
	}))->toHaveCount(1);
});

test('if with an unknown condition takes the else branch', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('UNKN,10,20,IF'))->toEqualWithDelta(20, 1.0e-9);
});

test('and and or do not count an unknown as true', function (): void {
	expect(thold_rpn_rrdtool_semantics_evaluate('UNKN,1,AND'))->toBe('0');
	expect(thold_rpn_rrdtool_semantics_evaluate('UNKN,0,OR'))->toBe('0');
	expect(thold_rpn_rrdtool_semantics_evaluate('UNKN,1,OR'))->toBe('1');
});
