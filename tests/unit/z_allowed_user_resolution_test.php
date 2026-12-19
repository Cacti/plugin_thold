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
 * Which user id get_allowed_thresholds() and get_allowed_threshold_logs()
 * resolve and hand to the core row-count cache.
 *
 * The cache is keyed per user, so a wrong id would serve one user's count to
 * another. The row-count helper is a core function the plugin only calls when
 * it exists, so this file defines it through the optional-core fixture. It is
 * sorted after the fallback-path tests for the same reason as
 * OptionalCoreFunctionTest.
 */

function thold_test_z_allowed_user_resolution_cacheScope() {
		$calls = CactiStubs::callsTo('get_total_row_data_scope');
	
		expect($calls)->toHaveCount(1);
	
		return [
			'user'   => $calls[0]['params'][0],
			'class'  => $calls[0]['sql'],
			'params' => CactiStubs::callsTo('get_total_row_data')[0]['params'],
		];

}

beforeEach(function () {
		require_once dirname(__DIR__) . '/fixtures/optional-core-functions.php';
		require_once dirname(__DIR__, 2) . '/includes/functions.php';
	
});

afterEach(function () {
		unset($_SESSION['sess_user_id']);

		
});

it('an explicit user is used even when a session user exists', function ($function, $class) {
		CactiStubs::$configOptions['auth_method'] = 1;
		$_SESSION['sess_user_id']                 = 9;

		$total = 0;
		$function('td.thold_type = ?', 'td.name', '', $total, 5, 0, [3]);

		$scope = thold_test_z_allowed_user_resolution_cacheScope();

		expect($scope['user'])->toBe(5);
		expect($scope['class'])->toBe($class);
		expect($scope['params'])->toBe([3]);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	
});

it('the session user is used when no user is passed', function ($function, $class) {
		CactiStubs::$configOptions['auth_method'] = 1;
		$_SESSION['sess_user_id']                 = 9;

		$total = 0;
		$function('', 'td.name', '', $total, 0, 0);

		expect(thold_test_z_allowed_user_resolution_cacheScope()['user'])->toBe(9);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	
});

it('minus one skips authentication and ignores the session', function ($function, $class) {
		CactiStubs::$configOptions['auth_method'] = 1;
		$_SESSION['sess_user_id']                 = 9;

		$total = 0;
		$function('', 'td.name', '', $total, -1, 0);

		expect(thold_test_z_allowed_user_resolution_cacheScope()['user'])->toBe(-1);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	
});

it('zero stays zero when authentication is off', function ($function, $class) {
		CactiStubs::$configOptions['auth_method'] = 0;
		$_SESSION['sess_user_id']                 = 9;

		$total = 0;
		$function('', 'td.name', '', $total, 0, 0);

		expect(thold_test_z_allowed_user_resolution_cacheScope()['user'])->toBe(0);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	
});

it('no cache lookup happens when no user can be resolved', function ($function, $class) {
		CactiStubs::$configOptions['auth_method'] = 1;

		$total = 0;
		$function('', 'td.name', '', $total, 0, 0);

		expect(CactiStubs::callsTo('get_total_row_data'))->toBe([]);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	
});
