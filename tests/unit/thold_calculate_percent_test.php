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
 * thold_calculate_percent() expresses a reading as a percentage of a second
 * data source on the same RRD.
 *
 * An empty string is the engine's "no usable value" sentinel; zero is a real
 * percentage and is compared against the bounds as one.
 */

function thold_test_thold_calculate_percent_threshold() {
		return ['percent_ds' => 'total', 'local_data_id' => 4];

}

function thold_test_thold_calculate_percent_percent($denominator, $reading = 50) {
		return thold_calculate_percent(thold_test_thold_calculate_percent_threshold(), $reading, [4 => ['total' => $denominator]]);

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('reading is expressed as a percentage of the reference', function () {
		expect(thold_test_thold_calculate_percent_percent(200))->toEqualWithDelta(25, 1.0e-9);
	
});

it('fractional denominator is not truncated', function () {
		expect(thold_test_thold_calculate_percent_percent(0.5, 5))->toEqualWithDelta(1000, 1.0e-9);
	
});

it('negative denominator gives a negative percentage', function () {
		expect(thold_test_thold_calculate_percent_percent(-200))->toEqualWithDelta(-25, 1.0e-9);
	
});

it('zero denominator gives zero rather than dividing by zero', function () {
		expect(thold_test_thold_calculate_percent_percent(0))->toBe(0);
	
});

it('non numeric denominator yields the no value sentinel', function () {
		expect(thold_test_thold_calculate_percent_percent('U'))->toBe('');
	
});

it('non numeric reading yields the no value sentinel', function () {
		expect(thold_test_thold_calculate_percent_percent(200, 'U'))->toBe('');
	
});

it('missing reference data source yields the no value sentinel', function () {
		expect(thold_calculate_percent(thold_test_thold_calculate_percent_threshold(), 50, [4 => ['other' => 200]]))->toBe('');
	
});
