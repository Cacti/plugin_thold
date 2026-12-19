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
 * Behaviour of thold_expression_math_rpn(), the arithmetic half of the
 * threshold expression evaluator.
 *
 * These pin down the semantics that used to come from eval(). The evaluator
 * pops the right operand first, so a stack of [a, b] with operator OP
 * computes a OP b.
 */

function thold_expression_math_rpn_evaluate(array $stack, $operator) {
	thold_expression_math_rpn($operator, $stack);

	return $stack;
}

function thold_expression_math_rpn_binaryOperatorProvider() {
	return [
		'addition'                 => [[8, 2], '+', 10],
		'subtraction keeps order'  => [[8, 2], '-', 6],
		'multiplication'           => [[8, 2], '*', 16],
		'division keeps order'     => [[8, 2], '/', 4],
		'modulo'                   => [[8, 3], '%', 2],
		'float addition'           => [[1.5, 2.25], '+', 3.75],
		'numeric string operands'  => [['8', '2'], '-', 6],
		'negative operands'        => [[-8, 2], '/', -4],
	];
}

function thold_expression_math_rpn_nonNumericOperandProvider() {
	return [
		'unknown right operand' => [[8, 'U'], '+'],
		'unknown left operand'  => [['U', 8], '+'],
		'NaN right operand'     => [[8, 'NAN'], '*'],
		'text operand'          => [[8, 'abc'], '-'],
	];
}

function thold_expression_math_rpn_unaryFunctionProvider() {
	return [
		'SIN'     => [0, 'SIN', 0.0],
		'COS'     => [0, 'COS', 1.0],
		'TAN'     => [0, 'TAN', 0.0],
		'ATAN'    => [0, 'ATAN', 0.0],
		'SQRT'    => [9, 'SQRT', 3.0],
		'FLOOR'   => [2.7, 'FLOOR', 2.0],
		'CEIL'    => [2.1, 'CEIL', 3.0],
		'DEG2RAD' => [180, 'DEG2RAD', M_PI],
		'RAD2DEG' => [M_PI, 'RAD2DEG', 180.0],
		'ABS'     => [-5, 'ABS', 5],
		'EXP'     => [0, 'EXP', 1.0],
		'LOG'     => [M_E, 'LOG', 1.0],
	];
}

function thold_expression_math_rpn_undefinedResultProvider() {
	return [
		'square root of a negative' => [-1, 'SQRT'],
		'log of zero'               => [0, 'LOG'],
		'log of a negative'         => [-1, 'LOG'],
	];
}

function thold_expression_math_rpn_addNanProvider() {
	return [
		'both known'      => [[3, 4], 7],
		'right unknown'   => [[3, 'U'], 3],
		'left unknown'    => [['U', 4], 4],
		'right NaN'       => [[3, 'NAN'], 3],
		'both unknown'    => [['U', 'NAN'], 'U'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('binary operators compute in stack order', function (array $stack, $operator, $expected): void {
	expect(thold_expression_math_rpn_evaluate($stack, $operator))->toBe([$expected]);
	expect($GLOBALS['rpn_error'])->toBeFalse();
})->with(thold_expression_math_rpn_binaryOperatorProvider());

test('caret operator is integer xor not exponentiation', function (): void {
	expect(thold_expression_math_rpn_evaluate([5, 3], '^'))->toBe([6]);
	expect(thold_expression_math_rpn_evaluate([2, 3], '^'))->toBe([1]);
});

test('caret operator truncates float operands to integers', function (): void {
	expect(thold_expression_math_rpn_evaluate([5.9, 3.9], '^'))->toBe([6]);
});

test('modulo truncates float operands to integers', function (): void {
	expect(thold_expression_math_rpn_evaluate([7.9, 3.2], '%'))->toBe([1]);
});

test('zero divided by zero yields zero without error', function (): void {
	expect(thold_expression_math_rpn_evaluate([0, 0], '/'))->toBe([0]);
	expect($GLOBALS['rpn_error'])->toBeFalse();
});

test('division by zero flags error and pushes nothing', function (): void {
	expect(thold_expression_math_rpn_evaluate([8, 0], '/'))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('modulo by zero flags error instead of throwing', function (): void {
	expect(thold_expression_math_rpn_evaluate([8, 0], '%'))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('modulo by fractional zero divisor flags error instead of throwing', function (): void {
	expect(thold_expression_math_rpn_evaluate([8, 0.5], '%'))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('non numeric operands flag error and push nothing', function (array $stack, $operator): void {
	expect(thold_expression_math_rpn_evaluate($stack, $operator))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
	expect(CactiStubs::$log)->not->toBeEmpty();
})->with(thold_expression_math_rpn_nonNumericOperandProvider());

test('unary functions dispatch to native math', function ($operand, $operator, $expected): void {
	$stack = thold_expression_math_rpn_evaluate([$operand], $operator);

	expect($stack)->toHaveCount(1);
	expect($stack[0])->toEqualWithDelta($expected, 1.0e-9);
	expect($GLOBALS['rpn_error'])->toBeFalse();
})->with(thold_expression_math_rpn_unaryFunctionProvider());

test('unary function rejects non numeric operand', function (): void {
	expect(thold_expression_math_rpn_evaluate(['U'], 'SQRT'))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
});

test('undefined results flag error instead of pushing nan or inf', function ($operand, $operator): void {
	expect(thold_expression_math_rpn_evaluate([$operand], $operator))->toBe([]);
	expect($GLOBALS['rpn_error'])->toBeTrue();
})->with(thold_expression_math_rpn_undefinedResultProvider());

test('atan2 computes against both operands', function (): void {
	$stack = thold_expression_math_rpn_evaluate([1, 1], 'ATAN2');

	expect($stack[0])->toEqualWithDelta(M_PI / 4, 1.0e-9);
});

test('add nan skips unknown operands', function (array $stack, $expected): void {
	expect(thold_expression_math_rpn_evaluate($stack, 'ADDNAN'))->toBe([$expected]);
})->with(thold_expression_math_rpn_addNanProvider());

test('unknown operator leaves stack untouched', function (): void {
	expect(thold_expression_math_rpn_evaluate([1, 2], 'NOSUCHOP'))->toBe([1, 2]);
});

test('underflow flags error rather than popping an empty stack', function (): void {
	thold_expression_math_rpn_evaluate([], '+');

	expect($GLOBALS['rpn_error'])->toBeTrue();
});
