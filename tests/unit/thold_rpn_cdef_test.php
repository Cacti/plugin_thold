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
 * thold_rpn() applies one CDEF operation to a pair of values.
 *
 * Its sentinel for an operation that cannot produce a number is the empty
 * string; the caller checks for that. A numeric sentinel would be compared
 * against the threshold bounds as though it were a reading.
 */

define('thold_test_thold_rpn_cdef_ADD', 1);
define('thold_test_thold_rpn_cdef_SUB', 2);
define('thold_test_thold_rpn_cdef_MUL', 3);
define('thold_test_thold_rpn_cdef_DIV', 4);
define('thold_test_thold_rpn_cdef_MOD', 5);

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('arithmetic operations', function ($x, $y, $op, $expected) {
		expect(thold_rpn($x, $y, $op))->toEqualWithDelta($expected, 1.0e-9);
	
})->with(function () {
		return [
			'addition'         => [8, 2, thold_test_thold_rpn_cdef_ADD, 10],
			'subtraction'      => [8, 2, thold_test_thold_rpn_cdef_SUB, 6],
			'multiplication'   => [8, 2, thold_test_thold_rpn_cdef_MUL, 16],
			'division'         => [8, 2, thold_test_thold_rpn_cdef_DIV, 4],
			'modulo'           => [8, 3, thold_test_thold_rpn_cdef_MOD, 2],
			'float division'   => [5, 2, thold_test_thold_rpn_cdef_DIV, 2.5],
			'negative operand' => [-8, 2, thold_test_thold_rpn_cdef_DIV, -4],
		];
	
});

it('division by zero returns the invalid sentinel', function () {
		expect(thold_rpn(8, 0, thold_test_thold_rpn_cdef_DIV))->toBe('');
	
});

it('modulo by zero returns the invalid sentinel instead of throwing', function () {
		expect(thold_rpn(8, 0, thold_test_thold_rpn_cdef_MOD))->toBe('');
	
});

it('non numeric operands return the invalid sentinel', function ($x, $y) {
		expect(thold_rpn($x, $y, thold_test_thold_rpn_cdef_ADD))->toBe('');
		expect(CactiStubs::$log)->not->toBeEmpty();
	
})->with(function () {
		return [
			'text first operand'  => ['abc', 2],
			'text second operand' => [8, 'abc'],
		];
	
});

it('unknown operands are treated as zero', function () {
		expect(thold_rpn('U', 2, thold_test_thold_rpn_cdef_ADD))->toBe(2);
		expect(thold_rpn(2, 'U', thold_test_thold_rpn_cdef_ADD))->toBe(2);
	
});

it('unrecognised operation returns the invalid sentinel', function () {
		expect(thold_rpn(8, 2, 99))->toBe('');
	
});
