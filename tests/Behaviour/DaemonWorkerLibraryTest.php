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

/*
 * Feature: a daemon worker runs on the function library alone.
 *
 * thold_process.php loads includes/functions.php and nothing from the poller,
 * so every function its batch loop calls must come from that library.
 */

uses(TestCase::class);

describe('Feature: a daemon worker runs on the function library alone', function () {
	test('the checks due in a batch are read with only the function library loaded', function () {
		// Given a fresh PHP process with the test stubs and includes/functions.php only
		$root     = dirname(__DIR__, 2);
		$autoload = dirname((new ReflectionClass(Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php';
		$script   = '<?php require ' . var_export($autoload, true) . ';'
			. ' require ' . var_export($root . '/tests/bootstrap-unit.php', true) . ';'
			. ' require_once ' . var_export($root . '/includes/functions.php', true) . ';'
			. ' CactiStubs::willReturn("db_fetch_assoc_prepared", [["id" => 7]]);'
			. ' $due = thold_daemon_queue_checks(1, [7]);'
			. ' echo json_encode([function_exists("thold_check_all_thresholds"), array_column($due, "id")]);';

		$file = tempnam(sys_get_temp_dir(), 'thold-worker-');
		file_put_contents($file, $script);

		// When the worker reads the thresholds due a check
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $status);
		unlink($file);

		// Then it runs without the poller library and gets the due threshold
		expect($status)->toBe(0)
			->and(implode("\n", $output))->toBe('[false,[7]]');
	});
});
