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
 * The notification worker lease in Cacti's process registry (Cacti/plugin_syslog#502):
 * the thold_task_* helper on its own, then the lease driven through the worker on
 * the registry path and on the named lock fallback.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

// Stands in for cacti_process_registry_ensure_table() on Cacti 1.2.32 and later.
function thold_test_registry_core(): bool {
	CactiStubs::record('cacti_process_registry_ensure_table');

	return (bool) CactiStubs::nextReturn('cacti_process_registry_ensure_table', true);
}

/** A clock that only moves when paused, and records each pause, so waits cost nothing. */
function thold_test_lock_clock(): void {
	$GLOBALS['thold_test_clock']      = ['now' => 1000.0, 'pauses' => []];
	$GLOBALS['thold_task_lock_clock'] = static function (int $usec): float {
		if ($usec > 0) {
			$GLOBALS['thold_test_clock']['pauses'][] = $usec;
			$GLOBALS['thold_test_clock']['now'] += $usec / 1000000;
		}

		return $GLOBALS['thold_test_clock']['now'];
	};
}

/** The registry is ready through Cacti 1.2.32's own check. */
function thold_test_registry_ready(): void {
	$GLOBALS['thold_task_registry_core'] = 'thold_test_registry_core';
}

/** Cacti 1.2.29 to 1.2.31: no core check, so the table itself decides. */
function thold_test_registry_legacy(?array $table): void {
	$GLOBALS['thold_task_registry_core'] = 'thold_test_no_such_core_function';
	unset($GLOBALS['thold_task_registry_converted']);
	CactiStubs::willReturnFor('db_fetch_row', 'information_schema.TABLES', $table ?? []);
}

/** A pid that no process on this host has. */
function thold_test_dead_pid(): int {
	$pid = 4194000;

	while (posix_kill($pid, 0) || posix_get_last_error() === 1) {
		$pid--;
	}

	return $pid;
}

beforeEach(function () {
	thold_test_lock_clock();
	CactiStubs::willAlwaysReturn('db_fetch_insert_id', '41');
});

afterEach(function () {
	unset($GLOBALS['thold_task_registry_core'], $GLOBALS['thold_task_registry_hostname'], $GLOBALS['thold_task_lock_clock'], $GLOBALS['thold_test_clock'], $GLOBALS['thold_notification_leases'], $GLOBALS['thold_task_ids']);
	$GLOBALS['thold_task_registry_converted'] = false;
});

describe('thold_task_lock()', function () {
	test('registers through Cacti when the registry is ready and keeps its row id', function () {
		thold_test_registry_ready();

		expect(thold_task_lock('notify_child', 2, 0, 300))->toBeTrue()
			->and(CactiStubs::callsTo('register_process')[0]['params'])->toBe(['thold', 'notify_child', 2, getmypid(), 300])
			->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([])
			->and($GLOBALS['thold_task_ids'])->toBe(['notify_child:2' => 41]);
	});

	test('on Cacti 1.3.0 registers through its host-aware register_process() once the upgrade converted the table', function () {
		thold_test_registry_legacy(['ENGINE' => 'InnoDB', 'task_key' => '3']);
		$GLOBALS['thold_task_registry_hostname'] = 'thold_test_registry_core';

		expect(thold_task_lock('notify_child', 2, 0, 300))->toBeTrue()
			->and(CactiStubs::callsTo('register_process'))->toHaveCount(1)
			->and(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	});

	test('gives up a won entry whose row id is unavailable, without a pid-only cleanup', function () {
		CactiStubs::reset();
		thold_test_registry_ready();

		expect(thold_task_lock('notify_child', 2, 0, 300))->toBeFalse()
			->and(CactiStubs::callsTo('unregister_process'))->toBe([])
			->and(CactiStubs::$log[0])->toContain('row id is unavailable')
			->and($GLOBALS['thold_task_ids'] ?? [])->toBe([]);
	});

	test('hands back to the named lock when Cacti cannot ready the registry', function () {
		thold_test_registry_ready();
		CactiStubs::willReturn('cacti_process_registry_ensure_table', false);

		expect(thold_task_lock('notify_child', 2, 0, 300))->toBeNull()
			->and(CactiStubs::callsTo('register_process'))->toBe([]);
	});

	test('on Cacti 1.2.29 to 1.2.31 uses a converted table with its own guarded insert', function () {
		thold_test_registry_legacy(['ENGINE' => 'InnoDB', 'task_key' => '3']);

		expect(thold_task_lock('notify_child', 2, 0, 300))->toBeTrue()
			->and(thold_task_lock('notify_child', 3, 0, 300))->toBeTrue();

		$inserts = CactiStubs::callsTo('db_execute_prepared');

		expect(CactiStubs::callsTo('db_fetch_row'))->toHaveCount(1)
			->and(CactiStubs::callsTo('register_process'))->toBe([])
			->and($inserts[0]['sql'])->toContain('INSERT IGNORE INTO processes')
			->and($inserts[0]['params'])->toBe(['thold', 'notify_child', 2, getmypid(), 300]);
	});

	test('on Cacti 1.2.29 to 1.2.31 keeps the named lock until the table is converted', function ($table) {
		thold_test_registry_legacy($table);

		expect(thold_task_lock('notify_child', 2, 0, 300))->toBeNull()
			->and(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	})->with([
		'a MEMORY table'          => [['ENGINE' => 'MEMORY', 'task_key' => '0']],
		'InnoDB without the key'  => [['ENGINE' => 'InnoDB', 'task_key' => '0']],
		'no processes table'      => [null],
	]);

	test('is busy when another process won the insert and nothing expired', function () {
		thold_test_registry_ready();
		CactiStubs::willReturn('register_process', false);
		CactiStubs::willReturn('db_affected_rows', 0);

		expect(thold_task_lock('notify_child', 2, 0, 300))->toBeFalse()
			->and(CactiStubs::callsTo('register_process'))->toHaveCount(1)
			->and(CactiStubs::callsTo('db_execute_prepared')[0]['sql'])->toContain('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()')
			->and($GLOBALS['thold_test_clock']['pauses'])->toBe([]);
	});

	test('retires an expired holder on age alone and takes the task', function () {
		thold_test_registry_ready();
		CactiStubs::willReturn('register_process', false);

		expect(thold_task_lock('notify_child', 2, 0, 300))->toBeTrue()
			->and(CactiStubs::callsTo('register_process'))->toHaveCount(2)
			->and(CactiStubs::callsTo('db_execute_prepared')[0]['params'])->toBe(['thold', 'notify_child', 2]);
	});

	test('waits for a holder in quarter seconds until its deadline', function () {
		thold_test_registry_ready();
		CactiStubs::willAlwaysReturn('register_process', false);
		CactiStubs::willAlwaysReturn('db_affected_rows', 0);

		expect(thold_task_lock('notify_child', 2, 1, 300))->toBeFalse()
			->and($GLOBALS['thold_test_clock']['pauses'])->toBe([250000, 250000, 250000, 250000])
			->and(CactiStubs::callsTo('register_process'))->toHaveCount(5);
	});

	test('with a local pid keeps an expired holder that still runs', function ($holder) {
		thold_test_registry_ready();
		CactiStubs::willReturn('register_process', false);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT id, pid', $holder);

		expect(thold_task_lock('notify_child', 2, 0, 300, true))->toBeFalse()
			->and(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	})->with([
		'this process'      => [fn () => ['id' => '7', 'pid' => (string) getmypid()]],
		'no expired holder' => [[]],
	]);

	test('with a local pid retires an expired holder that has exited by its row id', function () {
		thold_test_registry_ready();
		CactiStubs::willReturn('register_process', false);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT id, pid', ['id' => '7', 'pid' => (string) thold_test_dead_pid()]);

		expect(thold_task_lock('notify_child', 2, 0, 300, true))->toBeTrue();

		$sweep = CactiStubs::callsTo('db_execute_prepared')[0];

		expect($sweep['sql'])->toContain('WHERE id = ?')
			->and($sweep['params'])->toBe([7, 'thold', 'notify_child', 2]);
	});

	test('reads the real clock without pausing', function () {
		$before = microtime(true);

		expect(thold_task_lock_clock(0))->toBeGreaterThanOrEqual($before);
	});
});

describe('thold_task_renew() and thold_task_unlock()', function () {
	test('renewal and release need the row id this process registered', function () {
		expect(thold_task_renew('notify_child', 2))->toBeFalse()
			->and(thold_task_unlock('notify_child', 2))->toBeFalse()
			->and(CactiStubs::$calls)->toBe([]);
	});

	test('a held task is renewed by its row id', function () {
		$GLOBALS['thold_task_ids']['notify_child:2'] = 41;

		expect(thold_task_renew('notify_child', 2))->toBeTrue();

		$update = CactiStubs::callsTo('db_execute_prepared')[0];

		expect($update['sql'])->toContain('SET started = NOW(), last_update = NOW()')
			->and($update['sql'])->toContain('WHERE id = ?')
			->and($update['params'])->toBe([41, 'thold', 'notify_child', 2])
			->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
	});

	test('a renewal that changed nothing counts only while the row is still there', function ($count, $held) {
		$GLOBALS['thold_task_ids']['notify_child:2'] = 41;
		CactiStubs::willReturn('db_affected_rows', 0);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(*)', $count);

		expect(thold_task_renew('notify_child', 2))->toBe($held)
			->and(CactiStubs::callsTo('db_fetch_cell_prepared')[0]['params'])->toBe([41, 'thold', 'notify_child', 2]);
	})->with([
		'renewed twice in one second' => ['1', true],
		'retired or taken over'       => ['0', false],
	]);

	test('a renewal whose write fails is a lost task', function () {
		$GLOBALS['thold_task_ids']['notify_child:2'] = 41;
		CactiStubs::willReturn('db_execute_prepared', false);

		expect(thold_task_renew('notify_child', 2))->toBeFalse();
	});

	test('unlocking removes only the row this process registered', function ($affected, $released) {
		$GLOBALS['thold_task_ids']['notify_child:2'] = 41;
		CactiStubs::willReturn('db_affected_rows', $affected);

		expect(thold_task_unlock('notify_child', 2))->toBe($released)
			->and(CactiStubs::callsTo('db_execute_prepared')[0]['params'])->toBe([41, 'thold', 'notify_child', 2])
			->and(CactiStubs::callsTo('unregister_process'))->toBe([])
			->and($GLOBALS['thold_task_ids'])->toBe([]);
	})->with([
		'its row'          => [1, true],
		'its row was gone' => [0, false],
	]);
});

describe('the notification worker lease in the process registry', function () {
	test('is acquired, owned while renewed, and released', function () {
		thold_test_registry_ready();

		expect(thold_notification_acquire_lock(2, 600))->toBeTrue()
			->and(CactiStubs::callsTo('register_process')[0]['params'])->toBe(['thold', 'notify_child', 2, getmypid(), 600])
			->and(thold_notification_owns_lock(2))->toBeTrue()
			->and(thold_notification_release_lock(2))->toBeTrue()
			->and(end(CactiStubs::$calls)['params'])->toBe([41, 'thold', 'notify_child', 2])
			->and($GLOBALS['thold_notification_leases'])->toBe([]);

		$sql = implode("\n", array_column(CactiStubs::$calls, 'sql'));

		expect($sql)->not->toContain('GET_LOCK')
			->and($sql)->not->toContain('IS_USED_LOCK')
			->and($sql)->not->toContain('RELEASE_LOCK');
	});

	test('is busy while another worker holds it', function () {
		thold_test_registry_ready();
		CactiStubs::willReturn('register_process', false);
		CactiStubs::willReturn('db_affected_rows', 0);

		expect(thold_notification_register_process(2, 600))->toBeFalse()
			->and(CactiStubs::$log[0])->toContain('already has an active worker lease')
			->and($GLOBALS['thold_notification_leases'] ?? [])->toBe([])
			->and(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
	});

	test('is lost once its entry was retired, which stops the worker at its next heartbeat', function () {
		thold_test_registry_ready();
		CactiStubs::willReturn('db_affected_rows', 0);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(*)', '0');

		expect(thold_notification_acquire_lock(2))->toBeTrue()
			->and(fn () => thold_notification_heartbeat(2))->toThrow(RuntimeException::class, 'Notification worker lease was lost.')
			->and(CactiStubs::callsTo('heartbeat_process'))->toBe([]);
	});

	test('is released when the worker succeeds, returns early, or throws', function ($outcome) {
		thold_test_registry_ready();

		if ($outcome === 'early return') {
			// A fresh worker row that is still running: registration gives the lease back.
			CactiStubs::willReturn('db_fetch_row_prepared', ['pid' => 99, 'started_at' => 900, 'heartbeat_at' => 990, 'current_timestamp' => 1000]);
		}

		$ran    = 0;
		$result = thold_notification_main(2, 600, 4242, static function (): void {
		}, static function ($thread, $timeout) {
			return thold_notification_register_process($thread, $timeout, null, static fn () => true);
		}, static function ($pid, $max, $heartbeat) use ($outcome, &$ran) {
			$ran++;
			$heartbeat();

			if ($outcome === 'exception') {
				throw new RuntimeException('mail server down');
			}

			return 1;
		});

		expect($result)->toBe($outcome === 'success')
			->and($ran)->toBe($outcome === 'early return' ? 0 : 1)
			->and(CactiStubs::callsTo('heartbeat_process'))->toHaveCount($outcome === 'early return' ? 0 : 1)
			->and(array_column(CactiStubs::callsTo('db_execute_prepared'), 'params'))->toContain([41, 'thold', 'notify_child', 2])
			->and($GLOBALS['thold_notification_leases'])->toBe([]);
	})->with(['success', 'early return', 'exception']);
});

describe('the notification worker lease as a named lock', function () {
	test('keeps the named lock when the registry is not ready', function () {
		thold_test_registry_legacy(['ENGINE' => 'MEMORY', 'task_key' => '0']);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'GET_LOCK', '1');
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'IS_USED_LOCK', '1');
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');

		expect(thold_notification_acquire_lock(2))->toBeTrue()
			->and(thold_notification_owns_lock(2))->toBeTrue()
			->and(thold_notification_release_lock(2))->toBeTrue()
			->and(array_column(CactiStubs::callsTo('db_fetch_cell_prepared'), 'sql'))->toBe([
				"SELECT GET_LOCK(CONCAT(DATABASE(), ':', ?), 0)",
				"SELECT IS_USED_LOCK(CONCAT(DATABASE(), ':', ?)) = CONNECTION_ID()",
				"SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':', ?))",
			])
			->and(CactiStubs::callsTo('register_process'))->toBe([])
			->and(CactiStubs::callsTo('unregister_process'))->toBe([]);
	});
});
