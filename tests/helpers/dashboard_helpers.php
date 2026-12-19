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

// Cacti's include/global_constants.php
if (!defined('FILTER_VALIDATE_IS_NUMERIC_LIST')) {
	define('FILTER_VALIDATE_IS_NUMERIC_LIST', 100001);
}

// Cacti core functions the dashboard calls that the shared bootstrap does not declare.
if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm, $check_user = false) {
		CactiStubs::record('is_realm_allowed', '', [$realm, $check_user]);

		return CactiStubs::nextReturn('is_realm_allowed', false);
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists(...$args) {
		return CactiStubs::nextReturn('db_table_exists', true);
	}
}

// Records as tests/behaviour/install_and_upgrade_test.php does, whichever is defined first
if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['bdd_install_schema'][] = ['api_plugin_db_table_create', $plugin, $table, $data];
		$GLOBALS['schema_calls'][]       = ['api_plugin_db_table_create', defined('IN_PLUGIN_INSTALL')];

		return true;
	}
}

if (!function_exists('set_user_setting')) {
	function set_user_setting($name, $value, $user = -1) {
		CactiStubs::record('set_user_setting', '', [$name, $value]);
	}
}

if (!function_exists('csrf_check')) {
	function csrf_check($fatal = true) {
		return !empty($GLOBALS['thold_test_csrf_ok']);
	}
}

if (!function_exists('get_allowed_devices')) {
	function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0, $user_id = 0, $device_id = 0) {
		CactiStubs::record('get_allowed_devices', (string) $sql_where);

		return CactiStubs::nextReturn('get_allowed_devices', []);
	}
}

if (!function_exists('get_simple_device_perms')) {
	function get_simple_device_perms($user_id) {
		return CactiStubs::nextReturn('get_simple_device_perms', true);
	}
}

if (!function_exists('set_page_refresh')) {
	function set_page_refresh($refresh) {
		$GLOBALS['thold_test_page_refresh'] = $refresh;
	}
}

if (!function_exists('load_current_session_value')) {
	function load_current_session_value($request_var_name, $session_var_name, $default_value) {
	}
}

if (!function_exists('plugin_thold_csp_nonce')) {
	require_once dirname(__DIR__, 2) . '/includes/display.php';
}

function dashboard_row(array $overrides = []) : array {
	return $overrides + [
		'id'                         => 1,
		'name'                       => 'raw name',
		'name_cache'                 => 'router - cpu',
		'host_id'                    => 1,
		'local_graph_id'             => 10,
		'thold_template_id'          => 0,
		'template_enabled'           => '',
		'thold_enabled'              => 'on',
		'thold_per_enabled'          => 'on',
		'thold_type'                 => 0,
		'thold_alert'                => 0,
		'thold_hi'                   => '90',
		'thold_low'                  => '',
		'thold_fail_count'           => 0,
		'thold_fail_trigger'         => 1,
		'thold_warning_hi'           => '',
		'thold_warning_low'          => '',
		'thold_warning_fail_count'   => 0,
		'thold_warning_fail_trigger' => 1,
		'time_hi'                    => '',
		'time_low'                   => '',
		'time_fail_trigger'          => 1,
		'time_warning_hi'            => '',
		'time_warning_low'           => '',
		'time_warning_fail_trigger'  => 1,
		'bl_alert'                   => 0,
		'bl_fail_count'              => 0,
		'bl_fail_trigger'            => 1,
		'acknowledgment'             => '',
		'lastread'                   => '50',
		'lastchanged_ts'             => time() - 3600,
		'template_name'              => '',
		'hdescription'               => 'router',
		'hdisabled'                  => '',
		'hstatus'                    => 3,
		'site_id'                    => 0,
		'severity'                   => 5,
		'recovered'                  => 0,
		'bucket'                     => 0,
	];
}

function dashboard_fleet() : array {
	return [
		dashboard_row(['id' => 1, 'severity' => 1, 'lastread' => '95', 'thold_template_id' => 7, 'template_name' => 'CPU', 'lastchanged_ts' => time() - 90061]),
		dashboard_row(['id' => 2, 'severity' => 3, 'host_id' => 2, 'hdescription' => 'switch', 'thold_template_id' => 7, 'template_name' => 'CPU']),
		dashboard_row(['id' => 3, 'severity' => 4, 'lastread' => 'n/a', 'acknowledgment' => 'on']),
		dashboard_row(['id' => 4, 'severity' => 2, 'thold_type' => 1, 'thold_template_id' => 9]),
		dashboard_row(['id' => 5, 'severity' => 6, 'acknowledgment' => 'on', 'name_cache' => '', 'host_id' => 3, 'lastchanged_ts' => 0]),
		dashboard_row(['id' => 6, 'severity' => 7, 'host_id' => 4, 'hdisabled' => 'on']),
		dashboard_row(['id' => 7, 'thold_type' => 2, 'local_graph_id' => 0, 'host_id' => 5, 'hstatus' => 0, 'site_id' => 4, 'bucket' => 4]),
		dashboard_row(['id' => 8, 'recovered' => 1]),
		dashboard_row(['id' => 9, 'host_id' => 7, 'hstatus' => 2, 'acknowledgment' => 'on']),
		dashboard_row(['id' => 10, 'host_id' => 8, 'hstatus' => 1]),
	];
}

function dashboard_seed(array $rows) : void {
	// A later match never replaces an earlier one, so start the stubs afresh.
	CactiStubs::reset();
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_realms', 5);
	CactiStubs::willAlwaysReturn('is_realm_allowed', true);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'td.acknowledgment, td.lastread', $rows);
}

function dashboard_seedLog() : void {
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FLOOR((tl.time', [
		['bucket' => 0, 'slot' => 0, 'alerts' => 2, 'warnings' => 1, 'realerts' => 1, 'rewarnings' => 0, 'downgrades' => 0, 'restorals' => 0],
		['bucket' => 0, 'slot' => 99, 'alerts' => 2, 'warnings' => 2, 'realerts' => 0, 'rewarnings' => 2, 'downgrades' => 1, 'restorals' => 2],
	]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'AS bucket, SUM(', [['bucket' => 0, 'alerts' => 4, 'warnings' => 3, 'realerts' => 1, 'rewarnings' => 2, 'downgrades' => 1, 'restorals' => 2]]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'COUNT(*) AS events', [
		['id' => 1, 'events' => 4, 'last' => time() - 60],
		['id' => 2, 'events' => 4, 'last' => time()],
		['id' => 4, 'events' => 1, 'last' => time()],
		['id' => 99, 'events' => 9, 'last' => time()],
	]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'ORDER BY tl.time DESC', [
		['time' => time(), 'status' => 4, 'type' => 0, 'current' => '95', 'threshold_id' => 1, 'name' => 'n', 'name_cache' => 'router - cpu', 'local_graph_id' => 10, 'hdescription' => 'router'],
		['time' => time(), 'status' => 0, 'type' => 99, 'current' => '', 'threshold_id' => 2, 'name' => 'm', 'name_cache' => '', 'local_graph_id' => 0, 'hdescription' => ''],
	]);
}

function dashboard_capture(callable $fn) : string {
	ob_start();

	try {
		$fn();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

function dashboard_asCacheViewer() : void {
	thold_dash_user(0);
	thold_dash_window(['begin' => time() - 86400 - (dashboard_next_user()), 'end' => time(), 'custom' => false, 'preset' => GT_LAST_DAY]);
	CactiStubs::$configOptions['auth_method'] = '0';
}

function dashboard_seedSnapshot(int $age) : void {
	$site4 = thold_dash_empty_data(24, true);
	$site0 = thold_dash_empty_data(24, true);

	$site4['states']['alert']      = 2;
	$site4['templates'][7]         = ['name' => 'CPU', 'total' => 2, 'breached' => 2, 'alerting' => 2, 'events' => 3];
	$site0['states']['ok']         = 5;
	$site0['templates'][7]         = ['name' => 'CPU', 'total' => 5, 'breached' => 0, 'alerting' => 0, 'events' => 1];
	$site0['totals']['alerts']     = 1;
	$site0['series']['breaches'][] = 1;

	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM plugin_thold_dashboard_cache', ['data' => json_encode(['version' => THOLD_DASH_SNAPSHOT_VERSION, 'buckets' => [4 => $site4, 0 => $site0]]), 'last_update' => time() - $age]);
}

function dashboard_device(array $overrides) : array {
	return $overrides + ['status' => 3, 'disabled' => '', 'availability_method' => 2, 'thold_failure_count' => 0, 'status_event_count' => 0];
}

function dashboard_next_user(): int {
	static $user = 0;

	return ++$user;
}
