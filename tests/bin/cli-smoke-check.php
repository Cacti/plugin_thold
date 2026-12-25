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
 * Smoke-test thold CLI and poller entry points (--help) against a real Cacti
 * installation.
 *
 *   THOLD_DAEMON_DB_CHECK=1 php plugins/thold/tests/bin/cli-smoke-check.php
 */

if (getenv('THOLD_DAEMON_DB_CHECK') !== '1') {
	fwrite(STDERR, "Set THOLD_DAEMON_DB_CHECK=1 to run this check against a disposable database.\n");

	exit(2);
}

$plugin_dir = dirname(__DIR__, 2);
$scripts    = [
	'cli/thresholds.php',
	'cli/import.php',
	'poller_thold.php',
	'thold_daemon.php',
];

$failures = 0;

foreach ($scripts as $script) {
	$path = $plugin_dir . '/' . $script;
	$cmd  = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' --help 2>&1';
	$out  = [];
	$rc   = 0;

	exec($cmd, $out, $rc);

	if ($rc !== 0) {
		$failures++;
		fwrite(STDERR, "FAIL: $script --help exited with $rc:\n" . implode("\n", $out) . "\n");
	}
}

if ($failures > 0) {
	exit(1);
}

fwrite(STDOUT, 'OK: ' . count($scripts) . " CLI/poller entry points responded cleanly to --help.\n");
