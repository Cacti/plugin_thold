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

// Cacti core's shell helpers and exec_background(); the stub records the command it was given.
if (!function_exists('cacti_escapeshellcmd')) {
	function cacti_escapeshellcmd($string) {
		return escapeshellcmd((string) $string);
	}
}

if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['__thold_test_exec_background'][] = [$filename, $args];
	}
}

if (!function_exists('thold_daemon_parent_debug')) {
	function thold_daemon_parent_debug($message) {
	}
}

/**
 * The poller, notification and daemon processes are started through
 * thold_launch_php_script(). This file covers Cacti releases without
 * exec_background_process(), where exec_background() checks the PHP binary
 * with file_exists() and, on Unix, hands it to the shell unquoted (#989,
 * GHSA-rhxg-7f38-97r7). ZOptionalCoreFunctionTest covers the shell-free path.
 * The daemon runs at top level, so thold_launch_worker() is taken from its
 * source.
 */
final class DaemonWorkerLaunchTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/polling.php');

		if (function_exists('thold_launch_worker')) {
			return;
		}

		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold_daemon.php');

		if (!preg_match('/^function thold_launch_worker\(.*?^\}$/ms', $source, $matches)) {
			self::fail('thold_daemon.php no longer defines thold_launch_worker()');
		}

		self::requireExtractedCode($matches[0]);
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		unset($GLOBALS['__thold_test_exec_background'], $GLOBALS['debug']);
		$GLOBALS['config']['cacti_server_os'] = 'unix';

		parent::tearDown();
	}

	/**
	 * @return void
	 */
	public function testWorkerScriptAndArgumentsAreEscaped(): void {
		CactiStubs::$configOptions['path_php_binary'] = '/usr/bin/php';

		$GLOBALS['config']['base_path'] = '/var/www/cacti $(id)';
		$GLOBALS['debug']               = true;

		thold_launch_worker('3; reboot');

		$this->assertSame([[
			'/usr/bin/php',
			escapeshellarg('/var/www/cacti $(id)/plugins/thold/thold_process.php') . " '--thread=3' '--debug'",
		]], $GLOBALS['__thold_test_exec_background']);
	}

	/**
	 * The binary goes to file_exists() before the shell, so it cannot be
	 * escaped; one that escaping would change is refused and logged.
	 *
	 * @return void
	 */
	public function testABinaryTheShellWouldReadDifferentlyIsNotLaunched(): void {
		CactiStubs::$configOptions['path_php_binary'] = '/opt/php(8.3)/bin/php;touch pwned';

		$this->assertFalse(thold_launch_php_script('/var/www/cacti/plugins/thold/thold_notify.php'));

		$this->assertArrayNotHasKey('__thold_test_exec_background', $GLOBALS);
		$this->assertStringContainsString('thold_notify.php was not started', (string) end($GLOBALS['__test_cacti_log']));
	}

	/**
	 * The shell splits an unquoted name at whitespace, so a path with a space
	 * is refused as well.
	 *
	 * @return void
	 */
	public function testABinaryWithASpaceIsNotLaunched(): void {
		CactiStubs::$configOptions['path_php_binary'] = '/opt/my php/bin/php';

		$this->assertFalse(thold_launch_php_script('/var/www/cacti/plugins/thold/thold_notify.php'));

		$this->assertArrayNotHasKey('__thold_test_exec_background', $GLOBALS);
	}

	/**
	 * On Windows exec_background() escapes the name after its file_exists()
	 * check, so the configured path has to reach it unchanged.
	 *
	 * @return void
	 */
	public function testAWindowsBinaryIsPassedUnchanged(): void {
		$GLOBALS['config']['cacti_server_os']         = 'win32';
		CactiStubs::$configOptions['path_php_binary'] = 'C:\\php\\php.exe';

		$this->assertTrue(thold_launch_php_script('C:/cacti/plugins/thold/poller_thold.php'));

		$this->assertSame([['C:\\php\\php.exe', escapeshellarg('C:/cacti/plugins/thold/poller_thold.php')]], $GLOBALS['__thold_test_exec_background']);
	}

	/**
	 * @return void
	 */
	public function testPollerBottomLaunchesThePollerScript(): void {
		CactiStubs::$configOptions['path_php_binary'] = '/usr/bin/php';

		thold_poller_bottom();

		$script = $GLOBALS['config']['base_path'] . '/plugins/thold/poller_thold.php';

		$this->assertFileExists($script);
		$this->assertSame([['/usr/bin/php', escapeshellarg($script)]], $GLOBALS['__thold_test_exec_background']);
	}
}
