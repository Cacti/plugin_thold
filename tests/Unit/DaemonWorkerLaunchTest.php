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
 * thold_launch_worker() passes the PHP binary and the worker script path to
 * the shell, so both have to be escaped (GHSA-rhxg-7f38-97r7). The daemon runs
 * at top level, so the function is taken from its source.
 */
final class DaemonWorkerLaunchTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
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

		parent::tearDown();
	}

	/**
	 * @return void
	 */
	public function testBinaryAndScriptPathAreEscaped(): void {
		CactiStubs::$configOptions['path_php_binary'] = '/usr/bin/php;touch pwned';

		$GLOBALS['config']['base_path'] = '/var/www/cacti $(id)';
		$GLOBALS['debug']               = false;

		thold_launch_worker('3; reboot');

		$this->assertCount(1, $GLOBALS['__thold_test_exec_background']);

		[$binary, $args] = $GLOBALS['__thold_test_exec_background'][0];

		$this->assertSame(escapeshellcmd('/usr/bin/php;touch pwned'), $binary);
		$this->assertSame(escapeshellarg('/var/www/cacti $(id)/plugins/thold/thold_process.php') . ' --thread=3 > /dev/null', $args);
	}
}
