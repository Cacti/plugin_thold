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
 * Stack and set operators, checked against rrdtool's RPN semantics.
 *
 * Stacks are written bottom element first, so the last entry is the top.
 */

function thold_expression_stack_ops_stackOp(array $stack, $operator) {
	thold_expression_stackops_rpn($operator, $stack);

	return $stack;
}

function thold_expression_stack_ops_setOp(array $stack, $operator) {
	thold_expression_setops_rpn($operator, $stack);

	return $stack;
}

function thold_expression_stack_ops_setOperatorProvider() {
	return [
		'SORT' => ['SORT'],
		'REV'  => ['REV'],
		'AVG'  => ['AVG'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('dup copies the top of the stack', function (): void {
	expect(thold_expression_stack_ops_stackOp([1, 7], 'DUP'))->toBe([1, 7, 7]);
});

test('pop discards the top of the stack', function (): void {
	expect(thold_expression_stack_ops_stackOp([1, 7], 'POP'))->toBe([1]);
});

test('exc exchanges the top two elements', function (): void {
	expect(thold_expression_stack_ops_stackOp([1, 2], 'EXC'))->toBe([2, 1]);
});

test('exc leaves deeper elements alone', function (): void {
	expect(thold_expression_stack_ops_stackOp([9, 8, 1, 2], 'EXC'))->toBe([9, 8, 2, 1]);
});

test('exc on ashort stack flags an error', function (): void {
	thold_expression_stack_ops_stackOp([1], 'EXC');

	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('dup on an empty stack flags an error', function (): void {
	expect(thold_expression_stack_ops_stackOp([], 'DUP'))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('unrecognised set operator leaves the stack untouched', function (): void {
	expect(thold_expression_stack_ops_setOp([1, 2], 'NOSUCHOP'))->toBe([1, 2]);
	expect($GLOBALS['rpn_error'])->toBeFalse();
});

test('rev reverses the requested number of elements', function (): void {
	expect(thold_expression_stack_ops_setOp([1, 2, 3, 3], 'REV'))->toBe([3, 2, 1]);
});

test('rev leaves deeper elements alone', function (): void {
	expect(thold_expression_stack_ops_setOp([9, 1, 2, 3, 3], 'REV'))->toBe([9, 3, 2, 1]);
});

test('rev of zero elements leaves the stack unchanged', function (): void {
	expect(thold_expression_stack_ops_setOp([1, 2, 0], 'REV'))->toBe([1, 2]);
});

test('fractional set count is rejected', function (): void {
	expect(thold_expression_stack_ops_setOp([1, 2, 3, 2.5], 'REV'))->toBe([1, 2, 3]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('sort orders the requested elements ascending', function (): void {
	expect(thold_expression_stack_ops_setOp([3, 1, 2, 3], 'SORT'))->toBe([1, 2, 3]);
});

test('sort leaves deeper elements alone', function (): void {
	expect(thold_expression_stack_ops_setOp([9, 3, 1, 2, 3], 'SORT'))->toBe([9, 1, 2, 3]);
});

test('sort and rev are inverses over the same span', function (): void {
	$sorted   = thold_expression_stack_ops_setOp([3, 1, 2, 3], 'SORT');
	$sorted[] = 3;

	expect(thold_expression_stack_ops_setOp($sorted, 'REV'))->toBe([3, 2, 1]);
});

test('avg divides the sum by the count', function (): void {
	expect(thold_expression_stack_ops_setOp([2, 4, 2], 'AVG'))->toEqualWithDelta([3], 1.0e-9);
});

test('avg skips unknown samples instead of throwing', function (): void {
	expect(thold_expression_stack_ops_setOp([2, 4, 'U', 3], 'AVG'))->toEqualWithDelta([3], 1.0e-9);
});

test('avg skips nan samples', function (): void {
	expect(thold_expression_stack_ops_setOp([2, 4, 'NAN', 3], 'AVG'))->toEqualWithDelta([3], 1.0e-9);
});

test('avg of only unknown samples is unknown', function (): void {
	expect(thold_expression_stack_ops_setOp(['U', 'NAN', 2], 'AVG'))->toBe(['U']);
});

test('avg propagates infinity', function (): void {
	expect(thold_expression_stack_ops_setOp([2, 'INF', 2], 'AVG'))->toBe(['INF']);
	expect(thold_expression_stack_ops_setOp([2, 'NEGINF', 2], 'AVG'))->toBe(['NEGINF']);
});

test('underflow flags an error and pushes nothing', function ($operator): void {
	expect(thold_expression_stack_ops_setOp([1, 5], $operator))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
})->with(thold_expression_stack_ops_setOperatorProvider());

test('missing count flags an error and pushes nothing', function ($operator): void {
	expect(thold_expression_stack_ops_setOp([], $operator))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
})->with(thold_expression_stack_ops_setOperatorProvider());
