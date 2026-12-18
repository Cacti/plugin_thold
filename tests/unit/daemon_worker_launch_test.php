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

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/polling.php');

	if (function_exists('thold_launch_worker')) {
		return;
	}

	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold_daemon.php');

	if (!preg_match('/^function thold_launch_worker\(.*?^\}$/ms', $source, $matches)) {
		PHPUnit\Framework\Assert::fail('thold_daemon.php no longer defines thold_launch_worker()');
	}

	TestCase::requireExtractedCode($matches[0]);
});

afterEach(function (): void {
	unset($GLOBALS['__thold_test_exec_background'], $GLOBALS['debug']);
	$GLOBALS['config']['cacti_server_os'] = 'unix';

});

test('worker script and arguments are escaped', function (): void {
	CactiStubs::$configOptions['path_php_binary'] = '/usr/bin/php';

	$GLOBALS['config']['base_path'] = '/var/www/cacti $(id)';
	$GLOBALS['debug']               = true;

	thold_launch_worker('3; reboot');

	$this->assertSame([[
		'/usr/bin/php',
		escapeshellarg('/var/www/cacti $(id)/plugins/thold/thold_process.php') . " '--thread=3' '--debug'",
	]], $GLOBALS['__thold_test_exec_background']);
});

test('abinary the shell would read differently is not launched', function (): void {
	CactiStubs::$configOptions['path_php_binary'] = '/opt/php(8.3)/bin/php;touch pwned';

	$this->assertFalse(thold_launch_php_script('/var/www/cacti/plugins/thold/thold_notify.php'));

	$this->assertArrayNotHasKey('__thold_test_exec_background', $GLOBALS);
	$this->assertStringContainsString('thold_notify.php was not started', (string) end($GLOBALS['__test_cacti_log']));
});

test('abinary with aspace is not launched', function (): void {
	CactiStubs::$configOptions['path_php_binary'] = '/opt/my php/bin/php';

	$this->assertFalse(thold_launch_php_script('/var/www/cacti/plugins/thold/thold_notify.php'));

	$this->assertArrayNotHasKey('__thold_test_exec_background', $GLOBALS);
});

test('awindows binary is passed unchanged', function (): void {
	$GLOBALS['config']['cacti_server_os']         = 'win32';
	CactiStubs::$configOptions['path_php_binary'] = 'C:\\php\\php.exe';

	$this->assertTrue(thold_launch_php_script('C:/cacti/plugins/thold/poller_thold.php'));

	$this->assertSame([['C:\\php\\php.exe', escapeshellarg('C:/cacti/plugins/thold/poller_thold.php')]], $GLOBALS['__thold_test_exec_background']);
});

test('poller bottom launches the poller script', function (): void {
	CactiStubs::$configOptions['path_php_binary'] = '/usr/bin/php';

	thold_poller_bottom();

	$script = $GLOBALS['config']['base_path'] . '/plugins/thold/poller_thold.php';

	$this->assertFileExists($script);
	$this->assertSame([['/usr/bin/php', escapeshellarg($script)]], $GLOBALS['__thold_test_exec_background']);
});
