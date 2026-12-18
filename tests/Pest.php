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

uses(TestCase::class)->in(__DIR__ . '/unit', __DIR__ . '/security', __DIR__ . '/integration', __DIR__ . '/behaviour');

beforeEach(function (): void {
	CactiStubs::reset();
	$GLOBALS['rpn_error'] = false;
	$_SESSION = [];
});

afterEach(function (): void {
	$GLOBALS['config']['base_path'] = $GLOBALS['__test_original_base_path'];
});

expect()->extend('toBeEscapedHtml', function (): void {
	expect($this->value)
		->not->toContain('<script')
		->not->toContain('onerror=');
});

dataset('cacti_themes', [
	'classic',
	'dark',
	'deepness',
	'emerald',
	'linklight',
	'midwinter',
	'modern',
	'paper-plane',
	'paw',
	'sunrise',
]);

dataset('baseline_types', [
	'TIP % min/max'   => [0, true],
	'TIP % CF'        => [1, true],
	'TIP abs min/max' => [2, false],
	'TIP abs CF'      => [3, false],
	'AOT % avg'       => [4, true],
	'AOT % avg CF'    => [5, true],
	'AOT abs avg'     => [6, false],
	'AOT abs avg CF'  => [7, false],
]);
