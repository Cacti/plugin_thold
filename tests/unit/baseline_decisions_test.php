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

/*
 * The Baseline re-alert decision (#906). Unlike Hi / Low, a threshold with
 * no repeat interval of its own falls back to the global re-alert setting.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

it('re-alerts on multiples of the threshold repeat interval past the trigger', function () {
	expect(thold_baseline_realert_due(6, 2, 3, 0))->toBeTrue();
	expect(thold_baseline_realert_due(7, 2, 3, 0))->toBeFalse();
	expect(thold_baseline_realert_due(3, 3, 3, 0))->toBeFalse();
});

it('falls back to the global re-alert setting when the threshold has none', function () {
	expect(thold_baseline_realert_due(8, 2, '', 4))->toBeTrue();
	expect(thold_baseline_realert_due(6, 2, '', 4))->toBeFalse();

	// The threshold's own interval wins over the global one
	expect(thold_baseline_realert_due(8, 2, 3, 4))->toBeFalse();
});

it('never re-alerts without any interval', function () {
	expect(thold_baseline_realert_due(10, 2, '', 0))->toBeFalse();
	expect(thold_baseline_realert_due(10, 2, 0, 5))->toBeFalse();
});
