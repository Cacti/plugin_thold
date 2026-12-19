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
 * thold_calculate_expression() evaluates a whole RPN expression and returns
 * the single value the threshold is compared against.
 */
beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

function evaluate_thold_expression(string $expression): mixed {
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

describe('thold_calculate_expression()', function (): void {
	it('reduces expressions to the top of the stack', function (string $expression, float|int $expected): void {
		expect(evaluate_thold_expression($expression))->toEqualWithDelta($expected, 1.0e-9);
	})->with([
		'addition'       => ['2,3,+', 5],
		'subtraction'    => ['8,2,-', 6],
		'multiplication' => ['4,3,*', 12],
		'nested'         => ['2,3,+,4,*', 20],
		'single value'   => ['7', 7],
	]);

	/*
	 * An expression that leaves more than one value is an authoring error. It
	 * used to return the first operand pushed, which looks like a plausible
	 * reading and is compared against the bounds as though it were one.
	 */
	it('rejects an unbalanced expression rather than returning an operand', function (): void {
		// '' (not numeric 0) is this function's unavailable-sample sentinel:
		// polling.php's fail-closed guard only catches non-numeric values, so
		// a manufactured 0 here would be persisted/alerted on as a real reading.
		expect(evaluate_thold_expression('1,2,3,+'))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
	});

	it('fails the expression on an unsupported token', function (): void {
		expect(evaluate_thold_expression('2,NOSUCHOP'))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
	});

	/*
	 * Division/modulo by zero (with a non-zero numerator) is flagged by
	 * thold_expression_math_rpn() as an rpn_error. The whole-expression
	 * evaluator must fail closed with '' rather than a manufactured 0.
	 */
	it('fails closed on zero divisor rather than returning zero', function (string $expression): void {
		expect(evaluate_thold_expression($expression))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
	})->with([
		'division by zero' => ['5,0,/'],
		'modulo by zero'   => ['5,0,%'],
	]);

	/*
	 * A |pipe| token thold_expand_string() cannot resolve returns ''.
	 * Converting that to '0' would let a manufactured zero flow through the
	 * RPN stack as a valid operand instead of failing the expression closed.
	 */
	it('fails closed on an unresolved pipe token rather than returning zero', function (): void {
		$graph = ['id' => 7, 'host_id' => 2, 'snmp_query_id' => '0', 'snmp_index' => ''];

		// thold_calculate_expression() and thold_expand_string() each look up
		// graph_local independently.
		CactiStubs::willReturn('db_fetch_row_prepared', $graph);
		CactiStubs::willReturn('db_fetch_row_prepared', $graph);
		CactiStubs::willReturn('expand_title', '');

		expect(evaluate_thold_expression('|query_ifName|'))->toBe('');
		expect($GLOBALS['rpn_error'])->toBeTrue();
	});

	/*
	 * CURRENT_GRAPH_MAXIMUM_VALUE was missing from the dispatch list even
	 * though the evaluator handles it, so every expression using it failed as
	 * an unsupported field and returned zero.
	 *
	 * Reaching the handler is the whole assertion: what it then reads out of
	 * the RRD needs a live rrdtool and is not this test's concern.
	 */
	it('routes special graph tokens to their handler', function (string $token): void {
		// The handler reads the step off the data source before asking rrdtool.
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM data_template_data', ['rrd_step' => 300]);

		try {
			evaluate_thold_expression($token);
		} catch (Throwable $reached_the_rrd_layer) {
			// Expected: the handler runs and asks rrdtool for a value.
		}

		$unsupported = array_filter(CactiStubs::$log, static function (string $message): bool {
			return strpos($message, 'Unsupported Field') !== false;
		});

		expect(array_values($unsupported))->toBe([]);
	})->with([
		'graph maximum' => ['CURRENT_GRAPH_MAXIMUM_VALUE'],
		'graph minimum' => ['CURRENT_GRAPH_MINIMUM_VALUE'],
	]);
});
