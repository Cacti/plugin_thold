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
 * Failed-host rows record the poller that wrote them.
 *
 * With remote storage, thold_update_host_status() reads and deletes
 * plugin_thold_host_failed rows WHERE poller_id = this poller. The rebuild at
 * the end of the run inserted only host_id, so every row took the column
 * default of 1: on any other poller its rows were never read back, recovery
 * notices were lost, and the rows piled up.
 */

uses(TestCase::class);

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSource('includes/polling.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

function host_failed_poller_id_rebuildOn($poller) {
	$GLOBALS['config']['poller_id'] = $poller;

	CactiStubs::$configOptions['alert_deadnotify']      = 'on';
	CactiStubs::$configOptions['remote_storage_method'] = 1;

	// No device is newly down, and device 77 is still down when the table is rebuilt.
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'availability_method', []);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id, status, hostname', [
		['id' => 77, 'status' => HOST_DOWN, 'hostname' => 'dev77'],
	]);

	set_error_handler(static fn (): bool => true);
	ob_start();

	try {
		thold_update_host_status();
	} finally {
		ob_end_clean();
		restore_error_handler();
	}

	foreach (CactiStubs::callsTo('db_execute') as $call) {
		if (strpos($call['sql'], 'INSERT INTO plugin_thold_host_failed') !== false) {
			return preg_replace('/\s+/', ' ', $call['sql']);
		}
	}

	test()->fail('the failed-host table was not rebuilt');
}

function host_failed_poller_id_failedRecordDeletedWhenLookupReturns($host) {
	$GLOBALS['config']['poller_id'] = 1;

	CactiStubs::$configOptions['alert_deadnotify'] = 'on';

	CactiStubs::willReturnFor('db_fetch_assoc', 'FROM plugin_thold_host_failed', [['host_id' => 77]]);
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host', $host);

	set_error_handler(static fn (): bool => true);
	ob_start();

	try {
		thold_update_host_status();
	} finally {
		ob_end_clean();
		restore_error_handler();
	}

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'FROM plugin_thold_host_failed') !== false && $call['params'] === [77]) {
			return true;
		}
	}

	return false;
}

beforeEach(function (): void {
	$this->savedPollerId = $GLOBALS['config']['poller_id'] ?? null;
});

afterEach(function (): void {
	if ($this->savedPollerId === null) {
		unset($GLOBALS['config']['poller_id']);
	} else {
		$GLOBALS['config']['poller_id'] = $this->savedPollerId;
	}

});

test('aremote poller records its own id', function (): void {
	$sql = host_failed_poller_id_rebuildOn(3);

	expect($sql)->toContain('(poller_id, host_id)');
	expect($sql)->toContain('VALUES (3, 77)');
});

test('the main poller records one', function (): void {
	expect(host_failed_poller_id_rebuildOn(1))->toContain('VALUES (1, 77)');
});

test('afailed device lookup keeps the record', function (): void {
	expect(host_failed_poller_id_failedRecordDeletedWhenLookupReturns(false))->toBeFalse();
});

test('amissing device has its record removed', function (): void {
	expect(host_failed_poller_id_failedRecordDeletedWhenLookupReturns([]))->toBeTrue();
});
