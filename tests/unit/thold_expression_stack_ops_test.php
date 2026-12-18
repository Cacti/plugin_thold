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
	$this->assertSame([1, 7, 7], thold_expression_stack_ops_stackOp([1, 7], 'DUP'));
});

test('pop discards the top of the stack', function (): void {
	$this->assertSame([1], thold_expression_stack_ops_stackOp([1, 7], 'POP'));
});

test('exc exchanges the top two elements', function (): void {
	$this->assertSame([2, 1], thold_expression_stack_ops_stackOp([1, 2], 'EXC'));
});

test('exc leaves deeper elements alone', function (): void {
	$this->assertSame([9, 8, 2, 1], thold_expression_stack_ops_stackOp([9, 8, 1, 2], 'EXC'));
});

test('exc on ashort stack flags an error', function (): void {
	thold_expression_stack_ops_stackOp([1], 'EXC');

	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('dup on an empty stack flags an error', function (): void {
	$this->assertSame([], thold_expression_stack_ops_stackOp([], 'DUP'));
	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('unrecognised set operator leaves the stack untouched', function (): void {
	$this->assertSame([1, 2], thold_expression_stack_ops_setOp([1, 2], 'NOSUCHOP'));
	expect($GLOBALS['rpn_error'])->toBeFalse();
});

test('rev reverses the requested number of elements', function (): void {
	$this->assertSame([3, 2, 1], thold_expression_stack_ops_setOp([1, 2, 3, 3], 'REV'));
});

test('rev leaves deeper elements alone', function (): void {
	$this->assertSame([9, 3, 2, 1], thold_expression_stack_ops_setOp([9, 1, 2, 3, 3], 'REV'));
});

test('rev of zero elements leaves the stack unchanged', function (): void {
	$this->assertSame([1, 2], thold_expression_stack_ops_setOp([1, 2, 0], 'REV'));
});

test('fractional set count is rejected', function (): void {
	$this->assertSame([1, 2, 3], thold_expression_stack_ops_setOp([1, 2, 3, 2.5], 'REV'));
	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('sort orders the requested elements ascending', function (): void {
	$this->assertSame([1, 2, 3], thold_expression_stack_ops_setOp([3, 1, 2, 3], 'SORT'));
});

test('sort leaves deeper elements alone', function (): void {
	$this->assertSame([9, 1, 2, 3], thold_expression_stack_ops_setOp([9, 3, 1, 2, 3], 'SORT'));
});

test('sort and rev are inverses over the same span', function (): void {
	$sorted   = thold_expression_stack_ops_setOp([3, 1, 2, 3], 'SORT');
	$sorted[] = 3;

	$this->assertSame([3, 2, 1], thold_expression_stack_ops_setOp($sorted, 'REV'));
});

test('avg divides the sum by the count', function (): void {
	$this->assertEqualsWithDelta([3], thold_expression_stack_ops_setOp([2, 4, 2], 'AVG'), 1.0e-9);
});

test('avg skips unknown samples instead of throwing', function (): void {
	$this->assertEqualsWithDelta([3], thold_expression_stack_ops_setOp([2, 4, 'U', 3], 'AVG'), 1.0e-9);
});

test('avg skips nan samples', function (): void {
	$this->assertEqualsWithDelta([3], thold_expression_stack_ops_setOp([2, 4, 'NAN', 3], 'AVG'), 1.0e-9);
});

test('avg of only unknown samples is unknown', function (): void {
	$this->assertSame(['U'], thold_expression_stack_ops_setOp(['U', 'NAN', 2], 'AVG'));
});

test('avg propagates infinity', function (): void {
	$this->assertSame(['INF'], thold_expression_stack_ops_setOp([2, 'INF', 2], 'AVG'));
	$this->assertSame(['NEGINF'], thold_expression_stack_ops_setOp([2, 'NEGINF', 2], 'AVG'));
});

test('underflow flags an error and pushes nothing', function ($operator): void {
	$this->assertSame([], thold_expression_stack_ops_setOp([1, 5], $operator));
	expect($GLOBALS['rpn_error'])->toBeTrue();
})->with(thold_expression_stack_ops_setOperatorProvider());

test('missing count flags an error and pushes nothing', function ($operator): void {
	$this->assertSame([], thold_expression_stack_ops_setOp([], $operator));
	expect($GLOBALS['rpn_error'])->toBeTrue();
})->with(thold_expression_stack_ops_setOperatorProvider());
