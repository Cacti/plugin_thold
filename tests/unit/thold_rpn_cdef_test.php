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
 * thold_rpn() applies one CDEF operation to a pair of values.
 *
 * Its sentinel for an operation that cannot produce a number is the empty
 * string; the caller checks for that. A numeric sentinel would be compared
 * against the threshold bounds as though it were a reading.
 */

if (!defined('THOLD_RPN_CDEF_ADD')) {
	define('THOLD_RPN_CDEF_ADD', 1);
}
if (!defined('THOLD_RPN_CDEF_SUB')) {
	define('THOLD_RPN_CDEF_SUB', 2);
}
if (!defined('THOLD_RPN_CDEF_MUL')) {
	define('THOLD_RPN_CDEF_MUL', 3);
}
if (!defined('THOLD_RPN_CDEF_DIV')) {
	define('THOLD_RPN_CDEF_DIV', 4);
}
if (!defined('THOLD_RPN_CDEF_MOD')) {
	define('THOLD_RPN_CDEF_MOD', 5);
}

function thold_rpn_cdef_arithmeticProvider() {
	return [
		'addition'         => [8, 2, THOLD_RPN_CDEF_ADD, 10],
		'subtraction'      => [8, 2, THOLD_RPN_CDEF_SUB, 6],
		'multiplication'   => [8, 2, THOLD_RPN_CDEF_MUL, 16],
		'division'         => [8, 2, THOLD_RPN_CDEF_DIV, 4],
		'modulo'           => [8, 3, THOLD_RPN_CDEF_MOD, 2],
		'float division'   => [5, 2, THOLD_RPN_CDEF_DIV, 2.5],
		'negative operand' => [-8, 2, THOLD_RPN_CDEF_DIV, -4],
	];
}

function thold_rpn_cdef_nonNumericProvider() {
	return [
		'text first operand'  => ['abc', 2],
		'text second operand' => [8, 'abc'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('arithmetic operations', function ($x, $y, $op, $expected): void {
	$this->assertEqualsWithDelta($expected, thold_rpn($x, $y, $op), 1.0e-9);
})->with(thold_rpn_cdef_arithmeticProvider());

test('division by zero returns the invalid sentinel', function (): void {
	$this->assertSame('', thold_rpn(8, 0, THOLD_RPN_CDEF_DIV));
});

test('modulo by zero returns the invalid sentinel instead of throwing', function (): void {
	$this->assertSame('', thold_rpn(8, 0, THOLD_RPN_CDEF_MOD));
});

test('non numeric operands return the invalid sentinel', function ($x, $y): void {
	$this->assertSame('', thold_rpn($x, $y, THOLD_RPN_CDEF_ADD));
	expect(CactiStubs::$log)->not->toBeEmpty();
})->with(thold_rpn_cdef_nonNumericProvider());

test('unknown operands are treated as zero', function (): void {
	$this->assertSame(2, thold_rpn('U', 2, THOLD_RPN_CDEF_ADD));
	$this->assertSame(2, thold_rpn(2, 'U', THOLD_RPN_CDEF_ADD));
});

test('unrecognised operation returns the invalid sentinel', function (): void {
	$this->assertSame('', thold_rpn(8, 2, 99));
});
