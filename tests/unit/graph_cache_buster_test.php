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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * The graph image cache-buster on the threshold edit page must never make
 * editing fatal. random_int() throws Random\RandomException on CSPRNG
 * failure; mt_rand() does not throw and is the correct tool for a
 * non-security cache-buster.
 */

it('mt rand does not throw and produces integer', function () {
		// mt_rand() must not throw under any circumstance
		$value = mt_rand();

		expect($value)->toBeInt();
		expect($value)->toBeGreaterThan(0);
	
});

it('mt rand produces varying values across calls', function () {
		$values = [];

		for ($i = 0; $i < 100; $i++) {
			$values[] = mt_rand();
		}

		// At least two distinct values in 100 calls — cache-busting requires variation
		expect(count(array_unique($values)))->toBeGreaterThan(1);
	
});

it('cache buster value is html safe', function () {
		$value = mt_rand();

		$escaped = html_escape((string) $value);

		expect($escaped)->toBe((string) $value);
	
});
