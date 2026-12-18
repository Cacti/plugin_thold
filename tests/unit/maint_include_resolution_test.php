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

/**
 * Both maintenance-aware entry points resolve the maint plugin the same way:
 * the functions.php that ships at the plugin root, the includes/functions.php
 * of the newer layout, or an error log when neither is present. These tests
 * drive all three outcomes for thold_check_threshold() and
 * thold_update_host_status() so a future change to the lookup is caught.
 */

function maint_include_resolution_baseline(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + [
		'thold_type'        => 1,
		'bl_type'           => 0,
		'bl_pct_up'         => 10,
		'bl_pct_down'       => 10,
		'bl_ref_time_range' => 3600,
		'bl_fail_trigger'   => 1,
	])
		->alertRecipient('ops@example.org')
		->referenceStatistics(100, 100, 100, 100);
}

function maint_include_resolution_fixtureRoot($name) {
	return dirname(__DIR__) . '/Fixtures/' . $name;
}

function maint_include_resolution_runHostStatus($cactiRoot) {
	CactiStubs::willAlwaysReturn('api_plugin_is_enabled', true);
	CactiStubs::$configOptions['alert_deadnotify'] = 'on';
	$GLOBALS['config']['base_path'] = $cactiRoot;

	set_error_handler(static fn (): bool => true);
	ob_start();

	try {
		thold_update_host_status();
	} catch (\Throwable $e) {
		// Reaching the maint include block is the point.
	} finally {
		ob_end_clean();
		restore_error_handler();
	}
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSource('includes/polling.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

test('check threshold resolves maint from includes layout', function (): void {
	$outcome = maint_include_resolution_baseline(['lastread' => 500])
		->inMaintenance(maint_include_resolution_fixtureRoot('cacti-root-maint-includes'))
		->poll();

	$this->assertSame(0, $outcome->mailCount());
});

test('check threshold logs when maint functions missing', function (): void {
	maint_include_resolution_baseline(['lastread' => 500])
		->inMaintenance(maint_include_resolution_fixtureRoot('cacti-root-no-maint'))
		->poll();

	$this->assertContains('ERROR: cannot include maint functions', CactiStubs::$log);
});

test('host status resolves maint from plugin root', function (): void {
	maint_include_resolution_runHostStatus(maint_include_resolution_fixtureRoot('cacti-root'));

	$this->assertNotContains('ERROR: cannot include maint functions', CactiStubs::$log);
});

test('host status resolves maint from includes layout', function (): void {
	maint_include_resolution_runHostStatus(maint_include_resolution_fixtureRoot('cacti-root-maint-includes'));

	$this->assertNotContains('ERROR: cannot include maint functions', CactiStubs::$log);
});

test('host status logs when maint functions missing', function (): void {
	maint_include_resolution_runHostStatus(maint_include_resolution_fixtureRoot('cacti-root-no-maint'));

	$this->assertContains('ERROR: cannot include maint functions', CactiStubs::$log);
});
