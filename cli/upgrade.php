<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

global $config;

include_once(__DIR__ . '/../../../include/cli_check.php');

chdir($config['base_path']);

include_once('./plugins/thold/includes/database.php');

print 'Force Running Thold Upgrade' . PHP_EOL;

if (!thold_upgrade_lock()) {
	print 'ERROR: Another Thold upgrade is running. Try again when it has finished.' . PHP_EOL;

	exit(1);
}

try {
	$refused = thold_upgrade_database(true) === false;
} finally {
	thold_upgrade_unlock();
}

if ($refused) {
	print 'ERROR: This Thold install is older than ' . THOLD_UPGRADE_BASELINE . ' and was not upgraded.' . PHP_EOL;
	print 'Run \'php plugins/thold/cli/upgrade_legacy.php\' from the Cacti directory first.' . PHP_EOL;

	exit(1);
}

print 'Upgrade Complete!' . PHP_EOL;
print 'Check your cacti.log for errors.' . PHP_EOL;
print 'If you find them, please report on GitHub!' . PHP_EOL;
