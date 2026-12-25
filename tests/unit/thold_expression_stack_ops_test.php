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
 * Stack and set operators, checked against rrdtool's RPN semantics.
 *
 * Stacks are written bottom element first, so the last entry is the top.
 */

function thold_test_thold_expression_stack_ops_stackOp(array $stack, $operator) {
		thold_expression_stackops_rpn($operator, $stack);
	
		return $stack;

}

function thold_test_thold_expression_stack_ops_setOp(array $stack, $operator) {
		thold_expression_setops_rpn($operator, $stack);
	
		return $stack;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('dup copies the top of the stack', function () {
		expect(thold_test_thold_expression_stack_ops_stackOp([1, 7], 'DUP'))->toBe([1, 7, 7]);
	
});

it('pop discards the top of the stack', function () {
		expect(thold_test_thold_expression_stack_ops_stackOp([1, 7], 'POP'))->toBe([1]);
	
});

it('exc exchanges the top two elements', function () {
		expect(thold_test_thold_expression_stack_ops_stackOp([1, 2], 'EXC'))->toBe([2, 1]);
	
});

it('exc leaves deeper elements alone', function () {
		expect(thold_test_thold_expression_stack_ops_stackOp([9, 8, 1, 2], 'EXC'))->toBe([9, 8, 2, 1]);
	
});

it('exc on a short stack flags an error', function () {
		thold_test_thold_expression_stack_ops_stackOp([1], 'EXC');

		expect($GLOBALS['rpn_error'])->toBeTrue();
	
});

it('dup on an empty stack flags an error', function () {
		expect(thold_test_thold_expression_stack_ops_stackOp([], 'DUP'))->toBe([]);
		expect($GLOBALS['rpn_error'])->toBeTrue();
	
});

it('unrecognised set operator leaves the stack untouched', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([1, 2], 'NOSUCHOP'))->toBe([1, 2]);
		expect($GLOBALS['rpn_error'])->toBeFalse();
	
});

it('rev reverses the requested number of elements', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([1, 2, 3, 3], 'REV'))->toBe([3, 2, 1]);
	
});

it('rev leaves deeper elements alone', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([9, 1, 2, 3, 3], 'REV'))->toBe([9, 3, 2, 1]);
	
});

it('rev of zero elements leaves the stack unchanged', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([1, 2, 0], 'REV'))->toBe([1, 2]);
	
});

it('fractional set count is rejected', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([1, 2, 3, 2.5], 'REV'))->toBe([1, 2, 3]);
		expect($GLOBALS['rpn_error'])->toBeTrue();
	
});

it('sort orders the requested elements ascending', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([3, 1, 2, 3], 'SORT'))->toBe([1, 2, 3]);
	
});

it('sort leaves deeper elements alone', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([9, 3, 1, 2, 3], 'SORT'))->toBe([9, 1, 2, 3]);
	
});

it('sort and rev are inverses over the same span', function () {
		$sorted   = thold_test_thold_expression_stack_ops_setOp([3, 1, 2, 3], 'SORT');
		$sorted[] = 3;

		expect(thold_test_thold_expression_stack_ops_setOp($sorted, 'REV'))->toBe([3, 2, 1]);
	
});

it('avg divides the sum by the count', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([2, 4, 2], 'AVG'))->toEqualWithDelta([3], 1.0e-9);
	
});

it('avg skips unknown samples instead of throwing', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([2, 4, 'U', 3], 'AVG'))->toEqualWithDelta([3], 1.0e-9);
	
});

it('avg skips nan samples', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([2, 4, 'NAN', 3], 'AVG'))->toEqualWithDelta([3], 1.0e-9);
	
});

it('avg of only unknown samples is unknown', function () {
		expect(thold_test_thold_expression_stack_ops_setOp(['U', 'NAN', 2], 'AVG'))->toBe(['U']);
	
});

it('avg propagates infinity', function () {
		expect(thold_test_thold_expression_stack_ops_setOp([2, 'INF', 2], 'AVG'))->toBe(['INF']);
		expect(thold_test_thold_expression_stack_ops_setOp([2, 'NEGINF', 2], 'AVG'))->toBe(['NEGINF']);
	
});

it('underflow flags an error and pushes nothing', function ($operator) {
		expect(thold_test_thold_expression_stack_ops_setOp([1, 5], $operator))->toBe([]);
		expect($GLOBALS['rpn_error'])->toBeTrue();
	
})->with(function () {
		return [
			'SORT' => ['SORT'],
			'REV'  => ['REV'],
			'AVG'  => ['AVG'],
		];
	
});

it('missing count flags an error and pushes nothing', function ($operator) {
		expect(thold_test_thold_expression_stack_ops_setOp([], $operator))->toBe([]);
		expect($GLOBALS['rpn_error'])->toBeTrue();
	
})->with(function () {
		return [
			'SORT' => ['SORT'],
			'REV'  => ['REV'],
			'AVG'  => ['AVG'],
		];
	
});
