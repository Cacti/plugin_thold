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
 * thold_calculate_lower_upper() reassembles a 64-bit counter that the device
 * reports as two 32-bit data sources: the threshold's own data source carries
 * the low word and upper_ds carries the high word.
 */

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('high word is shifted and combined with the low word', function (): void {
	$thold = ['upper_ds' => 'octets_hi', 'local_data_id' => 4];
	$rrd   = [4 => ['octets_hi' => 2]];

	expect(thold_calculate_lower_upper($thold, 100, $rrd))->toBe((float) ((2 << 32) + 100));
});

test('fails closed when the high word is absent', function (): void {
	$thold = ['upper_ds' => 'octets_hi', 'local_data_id' => 4];
	$rrd   = [4 => ['octets_lo' => 5]];

	expect(thold_calculate_lower_upper($thold, 100, $rrd))->toBe('');
});

test('fails closed when the data source has no readings', function (): void {
	$thold = ['upper_ds' => 'octets_hi', 'local_data_id' => 4];

	expect(thold_calculate_lower_upper($thold, 100, []))->toBe('');
});

test('high word of zero leaves the value unchanged', function (): void {
	$thold = ['upper_ds' => 'octets_hi', 'local_data_id' => 4];
	$rrd   = [4 => ['octets_hi' => 0]];

	expect(thold_calculate_lower_upper($thold, 100, $rrd))->toBe(100.0);
});

test('fails closed when the current value is not numeric', function (): void {
	$thold = ['upper_ds' => 'octets_hi', 'local_data_id' => 4];
	$rrd   = [4 => ['octets_hi' => 2]];

	expect(thold_calculate_lower_upper($thold, '', $rrd))->toBe('');
});

test('fails closed when the high word is out of range', function (): void {
	$thold = ['upper_ds' => 'octets_hi', 'local_data_id' => 4];
	$rrd   = [4 => ['octets_hi' => 4294967296]];

	expect(thold_calculate_lower_upper($thold, 100, $rrd))->toBe('');
});
