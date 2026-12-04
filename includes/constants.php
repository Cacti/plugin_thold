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
 * Plugin log status (ST_*), message level, threshold status and severity, and log status constants.
 * The single definition of each: includes/functions.php and thold_config_insert() load this file.
 */

if (!defined('ST_RESTORAL')) {
	define('ST_RESTORAL', 0);  // Restoral
	define('ST_TRIGGERA', 1);  // Trigger Alert
	define('ST_NOTIFYRA', 2);  // Notify Alert Retrigger
	define('ST_NOTIFYWA', 3);  // Notify Warning
	define('ST_NOTIFYAL', 4);  // Notify Alert
	define('ST_NOTIFYRS', 5);  // Notify Restoral
	define('ST_TRIGGERW', 6);  // Trigger Warning
	define('ST_NOTIFYAW', 7);  // Notify Restoral to Warning
	define('ST_NOTIFYRAW', 8); // Notify Warning Retrigger
}

if (!defined('MESSAGE_LEVEL_NONE')) {
	define('MESSAGE_LEVEL_NONE',  0);
	define('MESSAGE_LEVEL_INFO',  1);
	define('MESSAGE_LEVEL_WARN',  2);
	define('MESSAGE_LEVEL_ERROR', 3);
	define('MESSAGE_LEVEL_CSRF',  4);
}

if (!defined('STAT_HI')) {
	define('STAT_HI',     2);
	define('STAT_LO',     1);
	define('STAT_NORMAL', 0);
}

if (!defined('THOLD_SEVERITY_NORMAL')) {
	define('THOLD_SEVERITY_NORMAL',   0);
	define('THOLD_SEVERITY_ALERT',    1);
	define('THOLD_SEVERITY_WARNING',  2);
	define('THOLD_SEVERITY_NOTICE',   3);
	define('THOLD_SEVERITY_ACKREQ',   4);
	define('THOLD_SEVERITY_DISABLED', 5);
	define('THOLD_SEVERITY_BASELINE', 6);
}

if (!defined('THOLD_LOG_BREACH_STATUSES')) {
	// plugin_thold_log.status values (the ST_* codes) that record a breach, and those that record a restoral
	define('THOLD_LOG_BREACH_STATUSES', '1, 2, 3, 4, 6, 7, 8');
	define('THOLD_LOG_RESTORAL_STATUSES', '0, 5');
}
