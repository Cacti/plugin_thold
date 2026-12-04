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
final class AllowedUserResolutionTest extends TestCase {
	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once dirname(__DIR__) . '/Fixtures/optional-core-functions.php';
		require_once dirname(__DIR__, 2) . '/includes/functions.php';
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		unset($_SESSION['sess_user_id']);

		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function accessorProvider() {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	}

	/**
	 * The scope handed to the row-count cache by the last call.
	 *
	 * @return array{user: mixed, class: string, params: array<int, mixed>}
	 */
	private function cacheScope() {
		$calls = CactiStubs::callsTo('get_total_row_data_scope');

		$this->assertCount(1, $calls);

		return [
			'user'   => $calls[0]['params'][0],
			'class'  => $calls[0]['sql'],
			'params' => CactiStubs::callsTo('get_total_row_data')[0]['params'],
		];
	}

	/**
	 * @dataProvider accessorProvider
	 *
	 * @param string $function
	 * @param string $class
	 *
	 * @return void
	 */
	public function testAnExplicitUserIsUsedEvenWhenASessionUserExists($function, $class): void {
		CactiStubs::$configOptions['auth_method'] = 1;
		$_SESSION['sess_user_id']                 = 9;

		$total = 0;
		$function('td.thold_type = ?', 'td.name', '', $total, 5, 0, [3]);

		$scope = $this->cacheScope();

		$this->assertSame(5, $scope['user']);
		$this->assertSame($class, $scope['class']);
		$this->assertSame([3], $scope['params']);
	}

	/**
	 * @dataProvider accessorProvider
	 *
	 * @param string $function
	 * @param string $class
	 *
	 * @return void
	 */
	public function testTheSessionUserIsUsedWhenNoUserIsPassed($function, $class): void {
		CactiStubs::$configOptions['auth_method'] = 1;
		$_SESSION['sess_user_id']                 = 9;

		$total = 0;
		$function('', 'td.name', '', $total, 0, 0);

		$this->assertSame(9, $this->cacheScope()['user']);
	}

	/**
	 * -1 means the caller has already authorised the request: no session
	 * lookup, and the cache is keyed on -1 whatever the session holds.
	 *
	 * @dataProvider accessorProvider
	 *
	 * @param string $function
	 * @param string $class
	 *
	 * @return void
	 */
	public function testMinusOneSkipsAuthenticationAndIgnoresTheSession($function, $class): void {
		CactiStubs::$configOptions['auth_method'] = 1;
		$_SESSION['sess_user_id']                 = 9;

		$total = 0;
		$function('', 'td.name', '', $total, -1, 0);

		$this->assertSame(-1, $this->cacheScope()['user']);
	}

	/**
	 * With authentication off there is no user to resolve, so 0 stays 0 even
	 * when a session id is present.
	 *
	 * @dataProvider accessorProvider
	 *
	 * @param string $function
	 * @param string $class
	 *
	 * @return void
	 */
	public function testZeroStaysZeroWhenAuthenticationIsOff($function, $class): void {
		CactiStubs::$configOptions['auth_method'] = 0;
		$_SESSION['sess_user_id']                 = 9;

		$total = 0;
		$function('', 'td.name', '', $total, 0, 0);

		$this->assertSame(0, $this->cacheScope()['user']);
	}

	/**
	 * @dataProvider accessorProvider
	 *
	 * @param string $function
	 * @param string $class
	 *
	 * @return void
	 */
	public function testNoCacheLookupHappensWhenNoUserCanBeResolved($function, $class): void {
		CactiStubs::$configOptions['auth_method'] = 1;

		$total = 0;
		$function('', 'td.name', '', $total, 0, 0);

		$this->assertSame([], CactiStubs::callsTo('get_total_row_data'));
	}
}
