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
 * Core schema helpers for UpgradeSchemaCacheTest. Each one that changes the schema
 * records whether core's schema cache was bypassed when it was called.
 */

function thold_test_record_schema_call(string $name): bool {
	$GLOBALS['schema_calls'][] = [$name, defined('IN_PLUGIN_INSTALL')];

	return true;
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create(...$args) {
		return thold_test_record_schema_call('api_plugin_db_table_create');
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column(...$args) {
		return thold_test_record_schema_call('api_plugin_db_add_column');
	}
}

if (!function_exists('db_add_column')) {
	function db_add_column(...$args) {
		return thold_test_record_schema_call('db_add_column');
	}
}

if (!function_exists('db_add_index')) {
	function db_add_index(...$args) {
		return thold_test_record_schema_call('db_add_index');
	}
}

if (!function_exists('api_plugin_upgrade_register')) {
	function api_plugin_upgrade_register(...$args) {
		return thold_test_record_schema_call('api_plugin_upgrade_register');
	}
}

if (!function_exists('db_index_exists')) {
	function db_index_exists(...$args) {
		return true;
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists(...$args) {
		return true;
	}
}
