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
 * thold_str_replace() performs every tag substitution in notification bodies,
 * subjects and trigger commands.
 *
 * It exists to turn an absent value into an empty string rather than printing
 * the word "null". Zero is a real reading and has to survive.
 */

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('numeric values survive substitution', function ($replace, $expected) {
		expect(thold_str_replace('<X>', $replace, 'v=<X>'))->toBe($expected);
	
})->with(function () {
		return [
			'integer zero'        => [0, 'v=0'],
			'string zero'         => ['0', 'v=0'],
			'float zero'          => [0.0, 'v=0'],
			'negative'            => [-5, 'v=-5'],
			'positive integer'    => [5, 'v=5'],
			'float'               => [2.5, 'v=2.5'],
			'string zero decimal' => ['0.0', 'v=0.0'],
		];
	
});

it('absent values become empty', function ($replace) {
		expect(thold_str_replace('<X>', $replace, 'v=<X>'))->toBe('v=');
	
})->with(function () {
		return [
			'null'         => [null],
			'false'        => [false],
			'empty string' => [''],
		];
	
});

it('every occurrence is replaced', function () {
		expect(thold_str_replace('<X>', 0, '<X> and <X>'))->toBe('0 and 0');
	
});

it('subject without the tag is unchanged', function () {
		expect(thold_str_replace('<X>', 5, 'no tags here'))->toBe('no tags here');
	
});

it('nullable subject is normalized at the boundary', function () {
		$deprecations = [];
		set_error_handler(static function ($severity, $message) use (&$deprecations) {
			if ($severity === E_DEPRECATED) {
				$deprecations[] = $message;

				return true;
			}

			return false;
		});

		try {
			expect(thold_str_replace('<X>', 'value', null))->toBe('');
			expect(thold_str_replace('<X>', null, null))->toBe('');
		} finally {
			restore_error_handler();
		}

		expect($deprecations)->toBe([]);
	
});
