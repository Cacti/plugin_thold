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

/*
 * Several thold timestamp columns default to a zero date. A strict sql_mode
 * (STRICT_*, TRADITIONAL, NO_ZERO_DATE, NO_ZERO_IN_DATE) refuses that default;
 * MySQL 8 enables these modes by default. The schema installs because
 * Cacti's db_connect_real() removes those modes from every session it opens.
 *
 * The live check runs tests/bin/zero-date-defaults-probe.php in its own PHP
 * process, so that it loads the real Cacti include/ and lib/ files instead of
 * this suite's stubs. It needs an installed Cacti and runs only when
 * CACTI_E2E_DB_HOST is set, as it is in the plugin CI workflow, and the Cacti
 * config file is readable.
 */

$plugin_root = dirname(__DIR__, 2);

describe('zero-date timestamp defaults', function () use ($plugin_root) {
	test('they come in only the two forms the live check creates', function () use ($plugin_root) {
		$forms = [];

		foreach (['includes/database.php', 'cli/upgrade_legacy.php'] as $file) {
			preg_match_all("/'default'\s*=>\s*'(0000-00-00[^']*)'/", (string) file_get_contents("$plugin_root/$file"), $matches);

			$forms = array_merge($forms, $matches[1]);
		}

		$forms = array_values(array_unique($forms));
		sort($forms);

		expect($forms)->toBe(['0000-00-00', '0000-00-00 00:00:00']);
	});

	test('they are accepted on a Cacti connection and refused by a strict session', function () use ($plugin_root) {
		$process = proc_open([PHP_BINARY, "$plugin_root/tests/bin/zero-date-defaults-probe.php"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$stdout  = stream_get_contents($pipes[1]);
		$stderr  = stream_get_contents($pipes[2]);
		$status  = proc_close($process);

		expect($status)->toBe(0, $stderr);

		$lines  = array_filter(explode("\n", trim((string) $stdout)));
		$result = json_decode((string) end($lines), true);

		expect($result)->toBeArray()
			->and(array_intersect(explode(',', $result['session_mode']), ['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE']))->toBe([])
			->and($result['created'])->toBeTrue()
			->and($result['inserted'])->toBeTrue()
			->and($result['row'])->toBe(['lasttime' => '0000-00-00 00:00:00', 'delay_start' => '0000-00-00 00:00:00'])
			->and($result['strict_created'])->toBeFalse();
	})->skip(fn () => getenv('CACTI_E2E_DB_HOST') === false || !is_readable(dirname($plugin_root, 2) . '/include/config.php'), 'needs an installed Cacti (CACTI_E2E_DB_HOST)');
});
