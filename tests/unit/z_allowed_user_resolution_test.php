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
 * Which user id get_allowed_thresholds() and get_allowed_threshold_logs()
 * resolve and hand to the core row-count cache.
 *
 * The cache is keyed per user, so a wrong id would serve one user's count to
 * another. The row-count helper is a core function the plugin only calls when
 * it exists, so this file defines it through the optional-core fixture. It is
 * sorted after the fallback-path tests for the same reason as
 * OptionalCoreFunctionTest.
 */

function z_allowed_user_resolution_accessorProvider() {
	return [
		'thresholds' => ['get_allowed_thresholds', 'thold'],
		'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
	];
}

function z_allowed_user_resolution_cacheScope() {
	$calls = CactiStubs::callsTo('get_total_row_data_scope');

	PHPUnit\Framework\Assert::assertCount(1, $calls);

	return [
		'user'   => $calls[0]['params'][0],
		'class'  => $calls[0]['sql'],
		'params' => CactiStubs::callsTo('get_total_row_data')[0]['params'],
	];
}

beforeEach(function (): void {
require_once dirname(__DIR__) . '/Fixtures/optional-core-functions.php';
	require_once dirname(__DIR__, 2) . '/includes/functions.php';
});

afterEach(function (): void {
	unset($_SESSION['sess_user_id']);

});

test('an explicit user is used even when asession user exists', function ($function, $class): void {
	CactiStubs::$configOptions['auth_method'] = 1;
	$_SESSION['sess_user_id']                 = 9;

	$total = 0;
	$function('td.thold_type = ?', 'td.name', '', $total, 5, 0, [3]);

	$scope = z_allowed_user_resolution_cacheScope();

	$this->assertSame(5, $scope['user']);
	$this->assertSame($class, $scope['class']);
	$this->assertSame([3], $scope['params']);
})->with(z_allowed_user_resolution_accessorProvider());

test('the session user is used when no user is passed', function ($function, $class): void {
	CactiStubs::$configOptions['auth_method'] = 1;
	$_SESSION['sess_user_id']                 = 9;

	$total = 0;
	$function('', 'td.name', '', $total, 0, 0);

	$this->assertSame(9, z_allowed_user_resolution_cacheScope()['user']);
})->with(z_allowed_user_resolution_accessorProvider());

test('minus one skips authentication and ignores the session', function ($function, $class): void {
	CactiStubs::$configOptions['auth_method'] = 1;
	$_SESSION['sess_user_id']                 = 9;

	$total = 0;
	$function('', 'td.name', '', $total, -1, 0);

	$this->assertSame(-1, z_allowed_user_resolution_cacheScope()['user']);
})->with(z_allowed_user_resolution_accessorProvider());

test('zero stays zero when authentication is off', function ($function, $class): void {
	CactiStubs::$configOptions['auth_method'] = 0;
	$_SESSION['sess_user_id']                 = 9;

	$total = 0;
	$function('', 'td.name', '', $total, 0, 0);

	$this->assertSame(0, z_allowed_user_resolution_cacheScope()['user']);
})->with(z_allowed_user_resolution_accessorProvider());

test('no cache lookup happens when no user can be resolved', function ($function, $class): void {
	CactiStubs::$configOptions['auth_method'] = 1;

	$total = 0;
	$function('', 'td.name', '', $total, 0, 0);

	$this->assertSame([], CactiStubs::callsTo('get_total_row_data'));
})->with(z_allowed_user_resolution_accessorProvider());
