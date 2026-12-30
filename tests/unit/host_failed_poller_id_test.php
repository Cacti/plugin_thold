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

function thold_test_host_failed_poller_id_rebuildOn($poller) {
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
	
		$this->fail('the failed-host table was not rebuilt');

}

function thold_test_host_failed_poller_id_failedRecordDeletedWhenLookupReturns($host) {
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

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/polling.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

beforeEach(function () {
		$this->savedPollerId = $GLOBALS['config']['poller_id'] ?? null;
	
});

afterEach(function () {
		if ($this->savedPollerId === null) {
			unset($GLOBALS['config']['poller_id']);
		} else {
			$GLOBALS['config']['poller_id'] = $this->savedPollerId;
		}

		
});

it('a remote poller records its own id', function () {
		$sql = thold_test_host_failed_poller_id_rebuildOn(3);

		expect($sql)->toContain('(poller_id, host_id, withheld)');
		expect($sql)->toContain('VALUES (3, 77, "")');
	
});

it('the main poller records one', function () {
		expect(thold_test_host_failed_poller_id_rebuildOn(1))->toContain('VALUES (1, 77, "")');
	
});

it('a failed device lookup keeps the record', function () {
		expect(thold_test_host_failed_poller_id_failedRecordDeletedWhenLookupReturns(false))->toBeFalse();
	
});

it('a missing device has its record removed', function () {
		expect(thold_test_host_failed_poller_id_failedRecordDeletedWhenLookupReturns([]))->toBeTrue();
	
});
