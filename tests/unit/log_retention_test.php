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
 * Alert Log Retention set to 'Indefinitely' keeps the log (#907).
 *
 * The setting stores -1. thold_cleanup_log() used it as a number of days, so the cutoff was
 * tomorrow and every poller run deleted the whole of plugin_thold_log.
 */

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSource('includes/polling.php');
});

test('indefinite retention deletes nothing', function (): void {
	CactiStubs::$configOptions['thold_log_storage'] = '-1';

	thold_cleanup_log();

	$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
	$this->assertSame('-1', CactiStubs::$configOptions['thold_log_storage']);
});

test('indefinite is an offered retention', function (): void {
	TestCase::loadPluginSourceAlways('includes/arrays.php');

	$this->assertArrayHasKey('-1', $GLOBALS['thold_log_retention']);
});

test('apositive retention deletes only older entries', function (): void {
	CactiStubs::$configOptions['thold_log_storage'] = '31';

	$before = time();
	thold_cleanup_log();
	$after = time();

	$deletes = CactiStubs::callsTo('db_execute_prepared');

	$this->assertCount(1, $deletes);
	$this->assertStringContainsString('DELETE FROM plugin_thold_log', $deletes[0]['sql']);
	$this->assertGreaterThanOrEqual($before - 31 * 86400, $deletes[0]['params'][0]);
	$this->assertLessThanOrEqual($after - 31 * 86400, $deletes[0]['params'][0]);
});

test('an unset retention falls back to amonth', function (): void {
	unset(CactiStubs::$configOptions['thold_log_storage']);

	thold_cleanup_log();

	$this->assertSame('31', CactiStubs::$configOptions['thold_log_storage']);
	$this->assertCount(1, CactiStubs::callsTo('db_execute_prepared'));
});
