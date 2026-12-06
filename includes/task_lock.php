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
 * Tasks held in Cacti's process registry instead of a named lock.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * Hold a Thold task in Cacti's process registry instead of a named lock.
 *
 * GET_LOCK() belongs to one database server, so two Galera nodes can grant
 * the same lock (Cacti/plugin_syslog#502). From Cacti 1.2.32 the registry is
 * an InnoDB table with a unique task key, and register_process() reports
 * whether its insert won, so one holder is admitted across the cluster. On
 * Cacti 1.3.0 the same holds once its upgrade has converted the table, and on
 * Cacti 1.2.29 to 1.2.31 once an administrator has converted it as the README
 * describes; either is detected through cacti_process_registry_ensure_table()
 * or the converted-table check. Otherwise the caller keeps its named lock.
 *
 * register_process_start() is not used: it treats a holder running another
 * script as dead and takes over, and signals a holder that outlives its
 * timeout. Here a holder is never signalled. Cacti's poller maintenance
 * removes the entry of a holder that died on this host. An entry older than
 * $timeout seconds is retired as well, so $timeout must exceed the longest
 * legitimate run (or the time between thold_task_renew() calls), except that
 * with $pid_is_local an expired entry is kept while its process still runs.
 *
 * $pid_is_local is only for tasks that run from the command line and whose
 * $taskid is this host's poller id: the entry's pid then names a process on
 * this host and can be probed here. Any other task expires on age alone.
 *
 * @param string $task         Task name, unique among Thold tasks.
 * @param int    $taskid       The instance of the task, such as a worker slot.
 * @param int    $wait         Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout      Seconds after which the entry counts as abandoned.
 * @param bool   $pid_is_local Retire an expired entry only once its process
 *                             has exited.
 *
 * @return bool|null Whether the task was acquired, or null when the caller
 *                   must use its named lock.
 */
function thold_task_lock(string $task, int $taskid, int $wait, int $timeout, bool $pid_is_local = false): ?bool {
	if (!thold_task_registry_ready()) {
		return null;
	}

	$clock    = $GLOBALS['thold_task_lock_clock'] ?? 'thold_task_lock_clock';
	$deadline = $clock(0) + $wait;

	while (true) {
		if (thold_task_register($task, $taskid, $timeout)) {
			return true;
		}

		if ($pid_is_local) {
			$holder = db_fetch_row_prepared('SELECT id, pid
				FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['thold', $task, $taskid]);

			// Without posix_kill() nothing can be shown to have exited, so the holder counts as running.
			$swept = is_array($holder) && isset($holder['id'], $holder['pid'])
				&& function_exists('posix_kill') && !thold_task_pid_running((int) $holder['pid'])
				&& db_execute_prepared('DELETE FROM processes
					WHERE id = ?
					AND tasktype = ?
					AND taskname = ?
					AND taskid = ?
					AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
					[(int) $holder['id'], 'thold', $task, $taskid]);
		} else {
			$swept = db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['thold', $task, $taskid]);
		}

		if ($swept && db_affected_rows() > 0 && thold_task_register($task, $taskid, $timeout)) {
			return true;
		}

		if ($clock(0) >= $deadline) {
			return false;
		}

		$clock(250000);
	}
}

/**
 * Pause, then read the time, for thold_task_lock(). Unit tests put a fake
 * clock in $GLOBALS['thold_task_lock_clock'] so a wait costs no real time.
 *
 * @param int $usec Microseconds to pause; 0 only reads the time.
 *
 * @return float The current Unix time.
 */
function thold_task_lock_clock(int $usec): float {
	usleep($usec);

	return microtime(true);
}

/**
 * Release a task taken by thold_task_lock(). Only the entry this process
 * registered is removed, by its row id, so a holder whose entry was retired
 * cannot release its successor, even one with the same pid on another host.
 *
 * @param string $task   Task name passed to thold_task_lock().
 * @param int    $taskid Task id passed to thold_task_lock().
 *
 * @return bool Whether this process's entry was removed.
 */
function thold_task_unlock(string $task, int $taskid): bool {
	$id = thold_task_forget($task, $taskid);

	if ($id === null) {
		return false;
	}

	return db_execute_prepared('DELETE FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		[$id, 'thold', $task, $taskid]) && db_affected_rows() > 0;
}

/**
 * Whether this process still holds a task taken by thold_task_lock(), and if
 * so restart the entry's timeout. Ownership is the row id this process
 * registered: an entry retired as abandoned, or taken over since, has another
 * id, so the task counts as lost.
 *
 * @param string $task   Task name passed to thold_task_lock().
 * @param int    $taskid Task id passed to thold_task_lock().
 *
 * @return bool Whether this process holds the task.
 */
function thold_task_renew(string $task, int $taskid): bool {
	$id = $GLOBALS['thold_task_ids'][$task . ':' . $taskid] ?? null;

	if ($id === null) {
		return false;
	}

	$params = [$id, 'thold', $task, $taskid];

	if (!db_execute_prepared('UPDATE processes
		SET started = NOW(), last_update = NOW()
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		$params)) {
		return false;
	}

	if (db_affected_rows() > 0) {
		return true;
	}

	// Without CLIENT_FOUND_ROWS a renewal in the same second changes nothing; the row must still be there.
	return (int) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		$params) > 0;
}

/**
 * Drop the row id kept for a task.
 *
 * @param string $task
 * @param int    $taskid
 *
 * @return int|null The row id this process held, if any.
 */
function thold_task_forget(string $task, int $taskid): ?int {
	$key = $task . ':' . $taskid;
	$id  = $GLOBALS['thold_task_ids'][$key] ?? null;

	unset($GLOBALS['thold_task_ids'][$key]);

	return $id;
}

/**
 * Whether the registry can admit exactly one holder across a cluster.
 *
 * Unit tests name another function in $GLOBALS['thold_task_registry_core']
 * to stand in for cacti_process_registry_ensure_table().
 *
 * @return bool
 */
function thold_task_registry_ready(): bool {
	$core = $GLOBALS['thold_task_registry_core'] ?? 'cacti_process_registry_ensure_table';

	if (function_exists($core)) {
		return (bool) $core();
	}

	// Cacti 1.2.29 to 1.2.31: only when an administrator converted the table as the README describes
	return thold_task_registry_converted();
}

/**
 * Whether the processes table is InnoDB with the unique `task` key, checked
 * with the query the README gives. The answer is cached for the process in
 * $GLOBALS['thold_task_registry_converted']; unset it to check again.
 *
 * @return bool
 */
function thold_task_registry_converted(): bool {
	if (!isset($GLOBALS['thold_task_registry_converted'])) {
		$table = db_fetch_row("SELECT t.ENGINE,
			(SELECT COUNT(*)
				FROM information_schema.STATISTICS AS s
				WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
				AND s.TABLE_NAME = t.TABLE_NAME
				AND s.INDEX_NAME = 'task'
				AND s.NON_UNIQUE = 0) AS task_key
			FROM information_schema.TABLES AS t
			WHERE t.TABLE_SCHEMA = SCHEMA()
			AND t.TABLE_NAME = 'processes'");

		$engine   = is_array($table) ? (string) ($table['ENGINE'] ?? '') : '';
		$task_key = is_array($table) ? (int) ($table['task_key'] ?? 0) : 0;

		$GLOBALS['thold_task_registry_converted'] = strcasecmp($engine, 'InnoDB') === 0 && $task_key === 3;
	}

	return (bool) $GLOBALS['thold_task_registry_converted'];
}

/**
 * Register this process on a task and keep the row id it was given, which
 * identifies this holder for renewal and release.
 *
 * @param string $task    Task name.
 * @param int    $taskid  Task id.
 * @param int    $timeout Seconds after which the entry counts as abandoned.
 *
 * @return bool True only when this insert won.
 *
 * @phpstan-impure
 */
function thold_task_register(string $task, int $taskid, int $timeout): bool {
	$pid = (int) getmypid();

	if (thold_task_core_registers()) {
		$won = (bool) register_process('thold', $task, $taskid, $pid, $timeout);
	} else {
		db_execute_prepared('INSERT IGNORE INTO processes
			(tasktype, taskname, taskid, pid, timeout, started, last_update)
			VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
			['thold', $task, $taskid, $pid, $timeout]);

		$won = db_affected_rows() > 0;
	}

	if (!$won) {
		return false;
	}

	// The id of this connection's own insert: a read back could see a successor's row, or a lagging replica.
	$id = (int) db_fetch_insert_id();

	if ($id <= 0) {
		// Nothing identifies the row safely, so it is left for the timeout, or for poller maintenance once this process exits.
		cacti_log(sprintf('WARNING: Thold task %s:%d was registered, but its process registry row id is unavailable.', $task, $taskid), false, 'THOLD');

		return false;
	}

	$GLOBALS['thold_task_ids'][$task . ':' . $taskid] = $id;

	return true;
}

/**
 * Whether Cacti's register_process() reports its own INSERT IGNORE: Cacti
 * 1.2.32 and later 1.2.x (with cacti_process_registry_ensure_table()) and
 * 1.3.0 (whose host-aware registry records the host with each row). Unit
 * tests name stand-ins in $GLOBALS['thold_task_registry_core'] and
 * $GLOBALS['thold_task_registry_hostname'].
 *
 * @return bool
 */
function thold_task_core_registers(): bool {
	$core = $GLOBALS['thold_task_registry_core'] ?? 'cacti_process_registry_ensure_table';
	$host = $GLOBALS['thold_task_registry_hostname'] ?? 'cacti_process_registry_hostname';

	return function_exists($core) || function_exists($host);
}

/**
 * Whether a pid on this host is running. A pid this account may not signal
 * (EPERM) still exists.
 *
 * @param int $pid
 *
 * @return bool
 */
function thold_task_pid_running(int $pid): bool {
	return posix_kill($pid, 0) || posix_get_last_error() === 1;
}
