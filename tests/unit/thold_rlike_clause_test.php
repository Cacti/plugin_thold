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
 * thold_rlike_clause() quoting.
 *
 * The bootstrap does not define db_qstr_rlike(), so these exercise the
 * fallback path taken on Cacti 1.2.25 through 1.2.30. The 1.2.31+ path
 * delegates to core and is core's to test.
 */

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('fallback emits the operator and a quoted operand', function () {
		expect(thold_rlike_clause('router'))->toBe("RLIKE 'router'");
	
});

it('quotes in the filter are escaped', function () {
		$clause = thold_rlike_clause("' OR 1=1 -- ");

		expect($clause)->toBe("RLIKE ''' OR 1=1 -- '");
	
});

it('empty filter still produces a valid clause', function () {
		expect(thold_rlike_clause(''))->toBe("RLIKE ''");
	
});

it('core helper is preferred when available', function () {
		if (!function_exists('db_qstr_rlike')) {
			expect(thold_rlike_clause('x'))->toBe("RLIKE 'x'");

			return;
		}

		expect(thold_rlike_clause('x'))->toBe(db_qstr_rlike('x'));
	
});
