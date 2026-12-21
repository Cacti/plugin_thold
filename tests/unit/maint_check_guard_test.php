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

/**
 * thold_update_host_status() consults the maint plugin for both the
 * recovering-device and down-device notification loops. The call is now
 * guarded by function_exists('plugin_maint_check_cacti_host') so a maint
 * plugin that is enabled but whose functions file could not be included no
 * longer fatals with an undefined-function error. These tests drive both
 * maintenance-gated branches so that guard stays in place.
 */

function thold_test_maint_check_guard_maintIncludesRoot() {
		return dirname(__DIR__) . '/fixtures/cacti-root-maint-includes';

}

function thold_test_maint_check_guard_runHostStatus() {
		CactiStubs::willAlwaysReturn('api_plugin_is_enabled', true);
		CactiStubs::willAlwaysReturn('plugin_maint_check_cacti_host', true);
		CactiStubs::$configOptions['alert_deadnotify'] = 'on';
		$GLOBALS['config']['base_path'] = thold_test_maint_check_guard_maintIncludesRoot();
	
		set_error_handler(static fn (): bool => true);
		ob_start();
	
		try {
			thold_update_host_status();
		} finally {
			ob_end_clean();
			restore_error_handler();
		}

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/polling.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

it('recovering device in maintenance is logged not alerted', function () {
		CactiStubs::willReturnFor('db_fetch_assoc', 'plugin_thold_host_failed', [['host_id' => 42]]);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host WHERE id', [
			'id'               => 42,
			'hostname'         => 'dev42',
			'description'      => 'Device 42',
			'status'           => HOST_UP,
			'snmp_community'   => '',
			'snmp_username'    => '',
			'snmp_version'     => 0,
			'site_id'          => 0,
			'location'         => '',
			'notes'            => '',
			'status_fail_date' => '0000-00-00 00:00:00',
			'availability'     => 100,
			'total_polls'      => 1,
			'failed_polls'     => 0,
			'cur_time'         => 0,
			'avg_time'         => 0,
			'thold_send_email' => '0',
		]);

		thold_test_maint_check_guard_runHostStatus();

		expect(CactiStubs::$log)->toContain('WARNING: Device[42] Hostname[dev42] is recovering! Only logging, maint device');
	
});

it('down device in maintenance is logged not alerted', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'availability_method', [[
			'id'       => 77,
			'hostname' => 'dev77',
		]]);

		thold_test_maint_check_guard_runHostStatus();

		expect(CactiStubs::$log)->toContain('WARNING: Device[77] Hostname[dev77] is DOWN. Only logging, maint device');
	
});
