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

/*
 * Steps of cli/upgrade_legacy.php that must run before it builds the current schema. They are kept
 * here, out of includes/database.php, which migrates only from the upgrade baseline (#839).
 */

/**
 * thold_legacy_preserve_columns - before cli/upgrade_legacy.php builds the current schema, carry
 * over what that build would lose: the misspelled acknowledgement column of installs before 1.2.1,
 * which the schema installer drops as undeclared, and the settings installs before 1.2 enabled when
 * their tables had the email_body or trigger_cmd_high columns the build adds to every install.
 *
 * @param string $oldv The installed version.
 *
 * @return void
 */
function thold_legacy_preserve_columns(string $oldv): void {
	if (cacti_version_compare($oldv, '1.2', '<')) {
		if (db_column_exists('thold_data', 'email_body')) {
			set_config_option('thold_enable_per_thold_body', 'on');
		}

		if (db_column_exists('thold_data', 'trigger_cmd_high')) {
			set_config_option('thold_enable_scripts', 'on');
		}
	}

	if (cacti_version_compare($oldv, '1.2.1', '<') && db_column_exists('thold_data', 'acknowledgement')) {
		if (!db_column_exists('thold_data', 'acknowledgment')) {
			db_execute('ALTER TABLE thold_data
				CHANGE COLUMN acknowledgement acknowledgment
				char(3) NOT NULL default ""');
		} else {
			db_execute('UPDATE thold_data
				SET acknowledgment = acknowledgement
				WHERE acknowledgment = ""');

			db_execute('ALTER TABLE thold_data DROP COLUMN acknowledgement');
		}
	}
}
