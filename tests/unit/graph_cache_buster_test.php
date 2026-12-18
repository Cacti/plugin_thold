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

uses(TestCase::class);

/**
 * The graph image cache-buster on the threshold edit page must never make
 * editing fatal. random_int() throws Random\RandomException on CSPRNG
 * failure; mt_rand() does not throw and is the correct tool for a
 * non-security cache-buster.
 */

test('mt rand does not throw and produces integer', function (): void {
	// mt_rand() must not throw under any circumstance
	$value = mt_rand();

	$this->assertIsInt($value);
	$this->assertGreaterThan(0, $value);
});

test('mt rand produces varying values across calls', function (): void {
	$values = [];

	for ($i = 0; $i < 100; $i++) {
		$values[] = mt_rand();
	}

	// At least two distinct values in 100 calls — cache-busting requires variation
	$this->assertGreaterThan(1, count(array_unique($values)));
});

test('cache buster value is html safe', function (): void {
	$value = mt_rand();

	$escaped = html_escape((string) $value);

	$this->assertSame((string) $value, $escaped);
});
