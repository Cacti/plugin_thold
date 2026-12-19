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
 * The pair that moves a threshold bound between what an operator types and
 * what is stored.
 *
 * They have to be inverses. A threshold is read out of the database, rendered
 * into the form, and written back on every save, so any disagreement between
 * them compounds each time the form is opened.
 */

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('each suffix scales by its si factor', function ($typed, $stored) {
		expect(thold_display_to_raw($typed, 'thold_hi'))->toEqualWithDelta($stored, abs($stored) * 1.0e-9);
	
})->with(function () {
		return [
			'yocto' => ['5y', 5.0e-24],
			'zepto' => ['5z', 5.0e-21],
			'atto'  => ['5a', 5.0e-18],
			'femto' => ['5f', 5.0e-15],
			'pico'  => ['5p', 5.0e-12],
			'nano'  => ['5n', 5.0e-9],
			'micro' => ['5u', 5.0e-6],
			'milli' => ['5m', 5.0e-3],
			'kilo'  => ['5K', 5.0e3],
			'mega'  => ['5M', 5.0e6],
			'giga'  => ['5G', 5.0e9],
			'tera'  => ['5T', 5.0e12],
			'peta'  => ['5P', 5.0e15],
			'exa'   => ['5E', 5.0e18],
			'zetta' => ['5Z', 5.0e21],
			'yotta' => ['5Y', 5.0e24],
		];
	
});

it('each stored value renders with its si suffix', function ($typed, $stored) {
		expect(thold_raw_to_display($stored))->toBe($typed);
	
})->with(function () {
		return [
			'yocto' => ['5y', 5.0e-24],
			'zepto' => ['5z', 5.0e-21],
			'atto'  => ['5a', 5.0e-18],
			'femto' => ['5f', 5.0e-15],
			'pico'  => ['5p', 5.0e-12],
			'nano'  => ['5n', 5.0e-9],
			'micro' => ['5u', 5.0e-6],
			'milli' => ['5m', 5.0e-3],
			'kilo'  => ['5K', 5.0e3],
			'mega'  => ['5M', 5.0e6],
			'giga'  => ['5G', 5.0e9],
			'tera'  => ['5T', 5.0e12],
			'peta'  => ['5P', 5.0e15],
			'exa'   => ['5E', 5.0e18],
			'zetta' => ['5Z', 5.0e21],
			'yotta' => ['5Y', 5.0e24],
		];
	
});

it('a value survives being displayed and re entered', function ($typed, $stored) {
		$round_tripped = thold_display_to_raw(thold_raw_to_display($stored), 'thold_hi');

		expect($round_tripped)->toEqualWithDelta($stored, abs($stored) * 1.0e-9);
	
})->with(function () {
		return [
			'yocto' => ['5y', 5.0e-24],
			'zepto' => ['5z', 5.0e-21],
			'atto'  => ['5a', 5.0e-18],
			'femto' => ['5f', 5.0e-15],
			'pico'  => ['5p', 5.0e-12],
			'nano'  => ['5n', 5.0e-9],
			'micro' => ['5u', 5.0e-6],
			'milli' => ['5m', 5.0e-3],
			'kilo'  => ['5K', 5.0e3],
			'mega'  => ['5M', 5.0e6],
			'giga'  => ['5G', 5.0e9],
			'tera'  => ['5T', 5.0e12],
			'peta'  => ['5P', 5.0e15],
			'exa'   => ['5E', 5.0e18],
			'zetta' => ['5Z', 5.0e21],
			'yotta' => ['5Y', 5.0e24],
		];
	
});

it('a plain number is left alone', function () {
		expect(thold_display_to_raw('42', 'thold_hi'))->toBe('42');
		expect(thold_raw_to_display(42))->toBe('42');
	
});

it('zero is left alone', function () {
		expect(thold_raw_to_display(0))->toBe('0');
	
});

it('negative values keep their sign', function () {
		expect(thold_raw_to_display(-5000))->toBe('-5K');
		expect(thold_display_to_raw('-5K', 'thold_hi'))->toEqualWithDelta(-5000, 1.0e-6);
	
});

it('unusable input is rejected and flagged', function ($typed) {
		expect(thold_display_to_raw($typed, 'thold_hi'))->toBeFalse();
		expect($_SESSION['sess_error_fields'])->toHaveKey('thold_hi');
	
})->with(function () {
		return [
			'unknown suffix' => ['5x'],
			'letters only'   => ['abc'],
			'empty'          => [''],
		];
	
});

it('non numeric input has no display form', function () {
		expect(thold_raw_to_display('abc'))->toBeFalse();
	
});

it('magnitudes beyond the largest suffix keep their scale', function () {
		$rendered = thold_raw_to_display(5.0e27);

		expect($rendered)->not->toBe('5');
		expect((float) thold_display_to_raw($rendered, 'thold_hi'))->toEqualWithDelta(5.0e27, 5.0e18);
	
});

it('magnitudes below the smallest suffix keep their scale', function () {
		$rendered = thold_raw_to_display(5.0e-18);

		expect($rendered)->not->toBe('5');
		expect((float) thold_display_to_raw($rendered, 'thold_hi'))->toEqualWithDelta(5.0e-18, 5.0e-27);
	
});
