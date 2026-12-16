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
 * thold_error_handler() writes a PHP error to the Cacti log at debug verbosity.
 *
 * Its table of error types no longer names E_STRICT, which PHP 8.4 deprecates.
 */
final class ErrorHandlerTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/logging.php');
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		CactiStubs::$log = [];
	}

	/**
	 * @return void
	 */
	public function testLogsTheErrorTypeByNameAtDebugVerbosity(): void {
		CactiStubs::$configOptions['log_verbosity'] = POLLER_VERBOSITY_DEBUG;

		thold_error_handler(E_USER_NOTICE, 'something odd', '/srv/thold.php', 12);
		thold_error_handler(E_WARNING, 'a warning', '/srv/thold.php', 13);

		$this->assertSame([
			"PROGERR: ERRNO:'" . E_USER_NOTICE . "' TYPE:'User Notice' MESSAGE:'something odd' IN FILE:'/srv/thold.php' LINE NO:'12'",
			"PROGERR: ERRNO:'" . E_WARNING . "' TYPE:'Warning' MESSAGE:'a warning' IN FILE:'/srv/thold.php' LINE NO:'13'",
		], CactiStubs::$log);
	}

	/**
	 * @return void
	 */
	public function testNamesDeprecationsAndRecoverableErrors(): void {
		CactiStubs::$configOptions['log_verbosity'] = POLLER_VERBOSITY_DEBUG;

		thold_error_handler(E_DEPRECATED, 'old call', 'a.php', 1);
		thold_error_handler(E_RECOVERABLE_ERROR, 'bad type', 'a.php', 2);
		thold_error_handler(E_USER_DEPRECATED, 'old hook', 'a.php', 3);
		thold_error_handler(99999, 'unrecognized', 'a.php', 4);

		$this->assertStringContainsString("TYPE:'Deprecated Warning'", CactiStubs::$log[0]);
		$this->assertStringContainsString("TYPE:'Catchable Fatal Error'", CactiStubs::$log[1]);
		$this->assertStringContainsString("TYPE:'User Deprecated Warning'", CactiStubs::$log[2]);
		$this->assertStringContainsString("TYPE:'Unknown'", CactiStubs::$log[3]);
	}

	/**
	 * @return void
	 */
	public function testSkipsTheTwoKnownBenignMessages(): void {
		CactiStubs::$configOptions['log_verbosity'] = POLLER_VERBOSITY_DEBUG;

		thold_error_handler(E_WARNING, 'date_default_timezone_get(): not set', 'a.php', 1);
		thold_error_handler(E_NOTICE, 'Only variables should be passed by reference', 'a.php', 2);

		$this->assertSame([], CactiStubs::$log);
	}

	/**
	 * @return void
	 */
	public function testLogsNothingBelowDebugVerbosity(): void {
		CactiStubs::$configOptions['log_verbosity'] = POLLER_VERBOSITY_DEBUG - 1;

		thold_error_handler(E_WARNING, 'a warning', 'a.php', 1);

		$this->assertSame([], CactiStubs::$log);
	}
}
