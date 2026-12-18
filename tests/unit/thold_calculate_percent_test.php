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
 * thold_calculate_percent() expresses a reading as a percentage of a second
 * data source on the same RRD.
 *
 * An empty string is the engine's "no usable value" sentinel; zero is a real
 * percentage and is compared against the bounds as one.
 */

function thold_calculate_percent_threshold() {
	return ['percent_ds' => 'total', 'local_data_id' => 4];
}

function thold_calculate_percent_percent($denominator, $reading = 50) {
	return thold_calculate_percent(thold_calculate_percent_threshold(), $reading, [4 => ['total' => $denominator]]);
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('reading is expressed as apercentage of the reference', function (): void {
	$this->assertEqualsWithDelta(25, thold_calculate_percent_percent(200), 1.0e-9);
});

test('fractional denominator is not truncated', function (): void {
	$this->assertEqualsWithDelta(1000, thold_calculate_percent_percent(0.5, 5), 1.0e-9);
});

test('negative denominator gives anegative percentage', function (): void {
	$this->assertEqualsWithDelta(-25, thold_calculate_percent_percent(-200), 1.0e-9);
});

test('zero denominator gives zero rather than dividing by zero', function (): void {
	$this->assertSame(0, thold_calculate_percent_percent(0));
});

test('non numeric denominator yields the no value sentinel', function (): void {
	$this->assertSame('', thold_calculate_percent_percent('U'));
});

test('non numeric reading yields the no value sentinel', function (): void {
	$this->assertSame('', thold_calculate_percent_percent(200, 'U'));
});

test('missing reference data source yields the no value sentinel', function (): void {
	$this->assertSame('', thold_calculate_percent(thold_calculate_percent_threshold(), 50, [4 => ['other' => 200]]));
});
