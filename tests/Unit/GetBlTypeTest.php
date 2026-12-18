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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

it('renders an empty baseline label for an unknown baseline type', function () {
	expect(get_bl_type('9', 'AVG'))->toBe('');
});

it('classifies percentage baseline types consistently for numeric and database values', function () {
	foreach ([0, 1, 2, 3, 4, 5, 6, 7, 9] as $type) {
		$expected = in_array($type, [0, 1, 4, 5], true);
		expect(thold_baseline_uses_percent($type))->toBe($expected)
			->and(thold_baseline_uses_percent((string) $type))->toBe($expected);
	}
});
