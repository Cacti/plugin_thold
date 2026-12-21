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
 * thold_calculate_expression() evaluates a whole RPN expression and returns
 * the single value the threshold is compared against.
 */

function thold_test_thold_calculate_expression_evaluate($expression) {
		$thold = [
			'id'             => 1,
			'name'           => 'CPU',
			'local_data_id'  => 4,
			'local_graph_id' => 7,
			'expression'     => $expression,
		];
	
		$reindexed      = [];
		$time_reindexed = [];
	
		return thold_calculate_expression($thold, 0, $reindexed, $time_reindexed);

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('expressions reduce to the top of the stack', function ($expression, $expected) {
		expect(thold_test_thold_calculate_expression_evaluate($expression))->toEqualWithDelta($expected, 1.0e-9);
	
})->with(function () {
		return [
			'addition'       => ['2,3,+', 5],
			'subtraction'    => ['8,2,-', 6],
			'multiplication' => ['4,3,*', 12],
			'nested'         => ['2,3,+,4,*', 20],
			'single value'   => ['7', 7],
		];
	
});

it('unbalanced expression is rejected rather than returning an operand', function () {
		// '' (not numeric 0) is this function's unavailable-sample sentinel:
		// polling.php's fail-closed guard only catches non-numeric values, so
		// a manufactured 0 here would be persisted/alerted on as a real reading.
		expect(thold_test_thold_calculate_expression_evaluate('1,2,3,+'))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
	
});

it('unsupported token fails the expression', function () {
		expect(thold_test_thold_calculate_expression_evaluate('2,NOSUCHOP'))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
	
});

it('zero divisor fails closed rather than returning zero', function ($expression) {
		expect(thold_test_thold_calculate_expression_evaluate($expression))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
	
})->with(function () {
		return [
			'division by zero' => ['5,0,/'],
			'modulo by zero'   => ['5,0,%'],
		];
	
});

it('unresolved pipe token fails closed rather than returning zero', function () {
		$graph = ['id' => 7, 'host_id' => 2, 'snmp_query_id' => '0', 'snmp_index' => ''];

		// thold_calculate_expression() and thold_expand_string() each look up
		// graph_local independently.
		CactiStubs::willReturn('db_fetch_row_prepared', $graph);
		CactiStubs::willReturn('db_fetch_row_prepared', $graph);
		CactiStubs::willReturn('expand_title', '');

		expect(thold_test_thold_calculate_expression_evaluate('|query_ifName|'))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
	
});

it('special graph tokens reach their handler', function ($token) {
		// The handler reads the step off the data source before asking rrdtool.
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM data_template_data', ['rrd_step' => 300]);

		try {
			thold_test_thold_calculate_expression_evaluate($token);
		} catch (Throwable $reached_the_rrd_layer) {
			// Expected: the handler runs and asks rrdtool for a value.
		}

		$unsupported = array_filter(CactiStubs::$log, static function ($message) {
			return strpos($message, 'Unsupported Field') !== false;
		});

		expect(array_values($unsupported))->toBe([]);
	
})->with(function () {
		return [
			'graph maximum' => ['CURRENT_GRAPH_MAXIMUM_VALUE'],
			'graph minimum' => ['CURRENT_GRAPH_MINIMUM_VALUE'],
		];
	
});
