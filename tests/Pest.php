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
