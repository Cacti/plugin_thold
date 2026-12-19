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
 * thold_user_admin_setup_sql_save() checks is_error_message() before it
 * validates the email address, so a validation failure there would leave a
 * contact written for a form Cacti then refuses. Cacti's own user form
 * validates email_address the same way (no pattern, empty allowed), which
 * never fails, so the address is stored as entered and no error is raised.
 *
 * The behaviour depends on Cacti's real form_input_validate() and request
 * functions, which this suite stubs, so it runs
 * tests/bin/user-email-contact-probe.php in its own PHP process. It needs an
 * installed Cacti with thold and runs only when CACTI_E2E_DB_HOST is set, as
 * it is in the plugin CI workflow, and the Cacti config file is readable.
 */

$plugin_root = dirname(__DIR__, 2);

describe('a user\'s email address on a live Cacti', function () use ($plugin_root) {
	test('is stored as entered without raising a form error', function (string $email) use ($plugin_root) {
		$process = proc_open([PHP_BINARY, "$plugin_root/tests/bin/user-email-contact-probe.php", $email], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$stdout  = stream_get_contents($pipes[1]);
		$stderr  = stream_get_contents($pipes[2]);
		$status  = proc_close($process);

		expect($status)->toBe(0, $stderr);

		$lines  = array_filter(explode("\n", trim((string) $stdout)));
		$result = json_decode((string) end($lines), true);

		expect($result)->toBeArray()
			->and($result['error'])->toBeFalse()
			->and($result['id'])->toBe($result['user_id'])
			->and($result['contact'])->toBe($email);
	})->with([
		'an address'       => ['ops@example.org'],
		'not an address'   => ['not an address'],
		'an empty address' => [''],
	])->skip(fn () => getenv('CACTI_E2E_DB_HOST') === false || !is_readable(dirname($plugin_root, 2) . '/include/config.php'), 'needs an installed Cacti with thold (CACTI_E2E_DB_HOST)');
});
