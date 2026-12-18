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
 * thold_str_replace() performs every tag substitution in notification bodies,
 * subjects and trigger commands.
 *
 * It exists to turn an absent value into an empty string rather than printing
 * the word "null". Zero is a real reading and has to survive.
 */

function thold_str_replace_preservedValueProvider() {
	return [
		'integer zero'        => [0, 'v=0'],
		'string zero'         => ['0', 'v=0'],
		'float zero'          => [0.0, 'v=0'],
		'negative'            => [-5, 'v=-5'],
		'positive integer'    => [5, 'v=5'],
		'float'               => [2.5, 'v=2.5'],
		'string zero decimal' => ['0.0', 'v=0.0'],
	];
}

function thold_str_replace_absentValueProvider() {
	return [
		'null'         => [null],
		'false'        => [false],
		'empty string' => [''],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('numeric values survive substitution', function ($replace, $expected): void {
	$this->assertSame($expected, thold_str_replace('<X>', $replace, 'v=<X>'));
})->with(thold_str_replace_preservedValueProvider());

test('absent values become empty', function ($replace): void {
	$this->assertSame('v=', thold_str_replace('<X>', $replace, 'v=<X>'));
})->with(thold_str_replace_absentValueProvider());

test('every occurrence is replaced', function (): void {
	$this->assertSame('0 and 0', thold_str_replace('<X>', 0, '<X> and <X>'));
});

test('subject without the tag is unchanged', function (): void {
	$this->assertSame('no tags here', thold_str_replace('<X>', 5, 'no tags here'));
});

test('nullable subject is normalized at the boundary', function (): void {
	$deprecations = [];
	set_error_handler(static function ($severity, $message) use (&$deprecations) {
		if ($severity === E_DEPRECATED) {
			$deprecations[] = $message;

			return true;
		}

		return false;
	});

	try {
		$this->assertSame('', thold_str_replace('<X>', 'value', null));
		$this->assertSame('', thold_str_replace('<X>', null, null));
	} finally {
		restore_error_handler();
	}

	$this->assertSame([], $deprecations);
});
