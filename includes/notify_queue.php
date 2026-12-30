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
 * The notification queue worker and device-down notification delays.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * pre_process_device_notifications - implements device-down notification storm suppression:
 * evaluates the 'alert_notification_pause' rule set (global event count, per-site count, percent
 * of a site's hosts, or percent of all hosts) against unprocessed device-down queue entries since
 * the last check, then delegates to check_for_expired_delays()/check_for_new_delays() to send
 * final notifications for expired delay windows and start delay windows for newly-triggered rules.
 *
 * @return void
 */
function pre_process_device_notifications(): void {
	$delay_criteria = read_config_option('alert_notification_pause');
	$now            = time();
	$triggers       = [];
	$last_check     = (int) read_config_option('alert_deadnotify_last_check');
	$last_trigger   = read_config_option('alert_deadnotify_state');

	if ($last_trigger != '') {
		$last_trigger = json_decode($last_trigger, true);
	}

	if ($delay_criteria != '') {
		$options = explode(',', $delay_criteria);

		foreach ($options as $option) {
			$value_array = explode('|', $option);

			$value = $value_array[0];

			if (isset($value_array[1])) {
				$type = $value_array[1];
			} else {
				$type = '';
			}

			switch($type) {
				case 'eg':  // Global events
					$events = db_fetch_cell_prepared('SELECT COUNT(*) AS events
						FROM notification_queue
						WHERE event_processed = 0
						AND topic IN ("thold_dhost_mail", "thold_dhost_cmd")
						AND event_time BETWEEN ? AND ?',
						[
							date('Y-m-d H:i:s', $last_check),
							date('Y-m-d H:i:s', $now)
						]
					);

					if ($events > $value) {
						$triggers[$option] = [
							'events' => $events,
							'time'   => $now
						];
					}

					break;
				case 'es': // Events per Site
					$events = db_fetch_assoc_prepared('SELECT site_id, COUNT(*) AS events
						FROM notification_queue AS nq
						INNER JOIN host AS h
						ON nq.host_id = h.id
						WHERE event_processed = 0
						AND topic IN ("thold_dhost_mail", "thold_dhost_cmd")
						AND event_time BETWEEN ? AND ?
						GROUP BY site_id
						HAVING events > ?',
						[
							date('Y-m-d H:i:s', $last_check),
							date('Y-m-d H:i:s', $now),
							$value
						]
					);

					if (cacti_sizeof($events)) {
						foreach ($events as $e) {
							$triggers[$option . '|' . $e['site_id']] = [
								'events' => $e['events'],
								'time'   => $now
							];
						}
					}

					break;
				case 'pes': // Percent of events per Site
					$events = db_fetch_assoc_prepared('SELECT h.site_id, COUNT(*) AS events, th.total_hosts
						FROM notification_queue AS nq
						INNER JOIN host AS h
						ON nq.host_id = h.id
						INNER JOIN (
							SELECT site_id, COUNT(*) AS total_hosts
							FROM host
							WHERE disabled = ""
							AND deleted = ""
							GROUP BY site_id
						) AS th
						ON th.site_id = h.site_id
						WHERE nq.event_processed = 0
						AND nq.topic IN ("thold_dhost_mail", "thold_dhost_cmd")
						AND nq.event_time BETWEEN ? AND ?
						GROUP BY h.site_id
						HAVING (events / total_hosts) * 100 > ?',
						[
							date('Y-m-d H:i:s', $last_check),
							date('Y-m-d H:i:s', $now),
							$value
						]
					);

					if (cacti_sizeof($events)) {
						foreach ($events as $e) {
							$triggers[$option . '|' . $e['site_id']] = [
								'events' => $e['events'],
								'time'   => $now
							];
						}
					}

					break;
				case 'peg': // Percent of events Globally
					$events = db_fetch_row_prepared('SELECT
						(SELECT COUNT(*) FROM host WHERE disabled = "" AND deleted = "") AS total_hosts,
						COUNT(nq.host_id) AS events
						FROM notification_queue AS nq
						INNER JOIN host AS h
						ON h.id = nq.host_id
						WHERE h.disabled = ""
						AND h.deleted = ""
						AND nq.event_processed = 0
						AND nq.topic IN ("thold_dhost_mail", "thold_dhost_cmd")
						AND nq.event_time BETWEEN ? AND ?
						HAVING (events / total_hosts) * 100 > ?',
						[
							date('Y-m-d H:i:s', $last_check),
							date('Y-m-d H:i:s', $now),
							$value
						]
					);

					if (cacti_sizeof($events)) {
						$triggers[$option] = [
							'events' => $events['events'],
							'time'   => $now
						];
					}

					break;
				default:
					$events   = [];
					$triggers = [];

					break;
			}
		}
	}

	/**
	 * Review the old triggers first to see if the trigger period is over
	 * and it's time to provide final notification and communication
	 *
	 * This function will provide initial notification to the notification
	 * list associated with the devices of the initial event.
	 */
	check_for_expired_delays($last_trigger, $triggers, $now, $last_check);

	/**
	 * Review the new triggers now to see if there are any new triggers
	 * and to setup notification delay for them.  The prior step will
	 * unset any active triggers leaving only new triggers to setup
	 * and deal with.
	 *
	 * This function will also provide any final notification and set the
	 * JSON config option for future notification delay actions
	 */
	check_for_new_delays($last_trigger, $triggers, $now, $last_check);
}

/**
 * check_for_expired_delays - This function will look at the start time of
 *   any trigger delays, and if the delay time has expired, it will check
 *   the status of the hosts in question, and if they are still in a down
 *   state, a final notification will be sent via Email and or Command with
 *
 * @param mixed      $last_trigger Any active triggers that may or may not remain active
 *                                (the decoded JSON setting, or '' when unset).
 * @param array      $triggers     Any new triggers that may be part of an existing delay
 *                                 or a new delay based upon the ruleset.
 * @param int        $now          The Unix Timestamp of the start time for the sample period.
 * @param int|string|null $last_check The Unix Timestamp of the last time that a check was performed.
 *
 * @return void Though the trigger variable that was passed by reference
 *              will be modified based upon the findings.  For example, if a
 *              delay has expired and we provided notification the delay will
 *              be unset, also if we find additional events for and existing
 *              delay, it will be removed from the new events.
 */
function check_for_expired_delays(mixed &$last_trigger, array $triggers, int $now, int|string|null $last_check): void {
	$delay_period   = read_config_option('alert_notification_delay');

	if (cacti_sizeof($last_trigger)) {
		foreach ($last_trigger as $type => $details) {
			$parts = explode('|', $type);

			/**
			 * Its time to provide the final notification for this notification
			 * delay.  Check the type, the variout notification lists and the
			 * status of the hosts.  If they are no longer down, you can cancel
			 * any notifications if not and send out an all clear event.
			 * Otherwise, trigger the notifications as directed.
			 */
			if ($now - $details['start_time'] >= $delay_period) {
				switch($parts[0]) {
					case 'eg':
					case 'peg':
						$hosts_down = db_fetch_assoc_prepared('SELECT h.*,
							nq.id AS notification_id, nq.notification_list_id, nq.topic,
							nq.event_data, nq.event_time
							FROM host AS h
							INNER JOIN notification_queue AS nq
							ON h.id = nq.host_id
							WHERE nq.event_processed = 0
							AND nq.topic IN ("thold_dhost_mail", "thold_dhost_cmd")
							AND nq.event_time BETWEEN ? AND ?
							AND h.status NOT IN (?, ?)',
							[
								date('Y-m-d H:i:s', $details['start_time']),
								date('Y-m-d H:i:s', $now),
								HOST_RECOVERING,
								HOST_UP
							]
						);

						if (cacti_sizeof($hosts_down)) {
							// perform notification of errors
							$hosts = array_rekey($hosts_down, 'id', 'id');
						} else {
							// perform notification of clearing of errors
						}

						if (isset($triggers[$type])) {
							unset($triggers[$type]);
						}

						break;
					case 'es':
					case 'pes':
						$hosts_down = db_fetch_assoc_prepared('SELECT h.*,
							nq.id AS notification_id, nq.notification_list_id, nq.topic,
							nq.event_data, nq.event_time
							FROM host AS h
							INNER JOIN notification_queue AS nq
							ON h.id = nq.host_id
							WHERE nq.event_processed = 0
							AND h.site_id = ?
							AND nq.topic IN ("thold_dhost_mail", "thold_dhost_cmd")
							AND nq.event_time BETWEEN ? AND ?
							AND h.status NOT IN (?, ?)',
							[
								$parts[2],
								date('Y-m-d H:i:s', $details['start_time']),
								date('Y-m-d H:i:s', $now),
								HOST_RECOVERING,
								HOST_UP
							]
						);

						if (cacti_sizeof($hosts_down)) {
							// perform notification of errors
							$hosts = array_rekey($hosts_down, 'id', 'id');
						} else {
							// perform notification of clearing of errors
						}

						if (isset($triggers[$type])) {
							unset($triggers[$type]);
						}
				}
			}
		}
	}
}

/**
 * check_for_new_delays - Given the list of existing triggers and any
 *   new triggers, we will re-establish the triggers and provide the
 *   appropriate initial notification as required.  The function in the
 *   end will set the config option for the next sampling interval to
 *   evaluate.
 *
 * @param mixed      $last_trigger Any active triggers that may or may not remain active
 *                                (the decoded JSON setting, or '' when unset).
 * @param array      $triggers     Any new triggers that may be part of an existing delay
 *                                 or a new delay based upon the ruleset.
 * @param int        $now          The Unix Timestamp of the start time for the sample period.
 * @param int|string|null $last_check The Unix Timestamp of the last time that a check was performed.
 *
 * @return void
 */
function check_for_new_delays(mixed $last_trigger, array $triggers, int $now, int|string|null $last_check): void {
	$delay_period   = read_config_option('alert_notification_delay');
}

/**
 * Database advisory-lock name for one notification worker slot.
 *
 * @param int|string $thread
 *
 * @return string
 */
function thold_notification_lock_name(int|string $thread): string {
	return 'thold_notify_child_' . (int) $thread;
}

/**
 * Acquire the cross-platform worker lease without waiting.
 *
 * The lease is a 'notify_child' task in Cacti's process registry when the
 * registry can admit one holder across a database cluster, and the named lock
 * otherwise. Each heartbeat renews a registry lease, so the lease is held for
 * at most ten minutes, well under the worker timeout: a worker that stopped
 * heartbeating, such as one on a failed host, gives up its slot that soon.
 *
 * @param int|string $thread
 * @param int|string $timeout The worker timeout; the lease expires after at most 600 seconds without a heartbeat.
 *
 * @return bool
 */
function thold_notification_acquire_lock(int|string $thread, int|string $timeout = 3600): bool {
	$registered = thold_task_lock('notify_child', (int) $thread, 0, min(max(1, (int) $timeout), 600));

	if ($registered !== null) {
		if ($registered) {
			$GLOBALS['thold_notification_leases'][(int) $thread] = true;
		}

		return $registered;
	}

	return (int) db_fetch_cell_prepared("SELECT GET_LOCK(CONCAT(DATABASE(), ':', ?), 0)", [thold_notification_lock_name($thread)]) === 1;
}

/**
 * Verify that this worker still owns its lease: the registry entry it
 * registered (by row id) is still there and is renewed, or this database
 * connection holds the named lock.
 *
 * @param int|string $thread
 *
 * @return bool
 */
function thold_notification_owns_lock(int|string $thread): bool {
	if (!empty($GLOBALS['thold_notification_leases'][(int) $thread])) {
		return thold_task_renew('notify_child', (int) $thread);
	}

	return (int) db_fetch_cell_prepared("SELECT IS_USED_LOCK(CONCAT(DATABASE(), ':', ?)) = CONNECTION_ID()", [thold_notification_lock_name($thread)]) === 1;
}

/**
 * Release the worker lease held by this process or database connection.
 *
 * @param int|string $thread
 *
 * @return bool
 */
function thold_notification_release_lock(int|string $thread): bool {
	if (!empty($GLOBALS['thold_notification_leases'][(int) $thread])) {
		unset($GLOBALS['thold_notification_leases'][(int) $thread]);

		return thold_task_unlock('notify_child', (int) $thread);
	}

	return (int) db_fetch_cell_prepared("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':', ?))", [thold_notification_lock_name($thread)]) === 1;
}

/**
 * Probe Unix process liveness without treating a permission error as death.
 *
 * @param int|string          $pid
 * @param callable|false|null $getpgid
 * @param callable|false|null $kill
 * @param callable|false|null $last_error
 *
 * @return bool|null True when alive, false when confirmed gone, null when unknown.
 */
function thold_notification_probe_process(int|string $pid, callable|false|null $getpgid = null, callable|false|null $kill = null, callable|false|null $last_error = null): ?bool {
	$pid = (int) $pid;

	if ($pid <= 0) {
		return false;
	}

	if ($getpgid === null && function_exists('posix_getpgid')) {
		$getpgid = 'posix_getpgid';
	}

	if (is_callable($getpgid) && $getpgid($pid) !== false) {
		return true;
	}

	if ($kill === null && function_exists('posix_kill')) {
		$kill = 'posix_kill';
	}

	if (!is_callable($kill)) {
		return null;
	}

	if ($kill($pid, 0)) {
		return true;
	}

	if ($last_error === null && function_exists('posix_get_last_error')) {
		$last_error = 'posix_get_last_error';
	}

	if (!is_callable($last_error)) {
		return null;
	}

	$error = $last_error();

	if ($error === 1) {
		return true;
	}

	if ($error === 3) {
		return false;
	}

	return null;
}

/**
 * Verify that a live PID was already running when its process row was created.
 *
 * @param int|string    $pid
 * @param int|string    $registered_at
 * @param int|string    $current_timestamp
 * @param callable|null $elapsed Optional process-age probe used by tests.
 *
 * @return bool|null True for the registered process, false for a reused PID,
 *                   or null when process identity cannot be verified.
 */
function thold_notification_process_matches(int|string $pid, int|string $registered_at, int|string $current_timestamp, ?callable $elapsed = null): ?bool {
	$pid               = (int) $pid;
	$registered_at     = (int) $registered_at;
	$current_timestamp = (int) $current_timestamp;

	if ($pid <= 0 || $registered_at <= 0 || $current_timestamp < $registered_at) {
		return null;
	}

	$process_age = false;

	if (is_callable($elapsed)) {
		try {
			$process_age = $elapsed($pid);
		} catch (Throwable $error) {
			return null;
		}
	} else {
		$process_age = thold_notification_probe_elapsed($pid);
	}

	if (!is_int($process_age) || $process_age < 0) {
		return null;
	}

	$row_age = $current_timestamp - $registered_at;

	// The worker necessarily predates its database row. A younger process proves
	// that the operating system reused the recorded PID.
	return $process_age + 5 >= $row_age;
}

/**
 * Read process age using procps seconds with a portable ps fallback.
 *
 * @param int|string          $pid
 * @param callable|false|null $runner Optional command runner used by tests.
 *
 * @return int|false
 */
function thold_notification_probe_elapsed(int|string $pid, callable|false|null $runner = null): int|false {
	$pid = (int) $pid;

	if ($runner === null && function_exists('exec')) {
		$runner = static function (string $field, int $process_id): array {
			$output = [];
			$status = 1;
			exec('LC_ALL=C ps -o ' . $field . '= -p ' . (int) $process_id, $output, $status);

			return [$status, $output];
		};
	}

	if (!is_callable($runner)) {
		return false;
	}

	foreach (['etimes', 'etime'] as $field) {
		try {
			[$status, $output] = $runner($field, $pid);
		} catch (Throwable $error) {
			return false;
		}

		if ((int) $status === 0 && isset($output[0])) {
			$seconds = thold_notification_elapsed_seconds($output[0]);

			if ($seconds !== false) {
				return $seconds;
			}
		}
	}

	return false;
}

/**
 * Parse procps seconds or the portable [[days-]hours:]minutes:seconds format.
 *
 * @param mixed $elapsed
 *
 * @return int|false
 */
function thold_notification_elapsed_seconds(mixed $elapsed): int|false {
	$elapsed = trim((string) $elapsed);

	if (ctype_digit($elapsed)) {
		return (int) $elapsed;
	}

	if (!preg_match('/^(?:(\d+)-)?(?:(\d+):)?(\d+):(\d+)$/D', $elapsed, $parts)) {
		return false;
	}

	$days    = $parts[1] !== '' ? (int) $parts[1] : 0;
	$hours   = $parts[2] !== '' ? (int) $parts[2] : 0;
	$minutes = (int) $parts[3];
	$seconds = (int) $parts[4];

	return $days * 86400 + $hours * 3600 + $minutes * 60 + $seconds;
}

/**
 * A process row is stale only after its latest heartbeat exceeds the timeout.
 *
 * @param array<string,mixed> $process
 * @param int|string          $timeout
 *
 * @return bool
 */
function thold_notification_process_is_stale(array $process, int|string $timeout): bool {
	$heartbeat = (int) ($process['heartbeat_at'] ?? ($process['started_at'] ?? 0));
	$now       = (int) ($process['current_timestamp'] ?? time());
	$timeout   = max(1, (int) $timeout);

	return $heartbeat > 0 && $now >= $heartbeat && ($now - $heartbeat) >= $timeout;
}

/**
 * Register a worker only after acquiring its database-backed lease.
 *
 * @param int|string    $thread
 * @param int|string    $timeout
 * @param callable|null $lock    Optional lease acquisition used by tests.
 * @param callable|null $probe   Optional process liveness probe used by tests.
 * @param callable|null $identity Optional process-start probe used by tests.
 *
 * @return bool
 */
function thold_notification_register_process(int|string $thread, int|string $timeout = 3600, ?callable $lock = null, ?callable $probe = null, ?callable $identity = null): bool {
	global $config;

	$acquired = is_callable($lock) ? (bool) $lock($thread) : thold_notification_acquire_lock($thread, $timeout);

	if (!$acquired) {
		cacti_log(sprintf('WARNING: Notification thread %s already has an active worker lease.', $thread), false, 'THOLD');

		return false;
	}

	$process = db_fetch_row_prepared('SELECT pid,
		UNIX_TIMESTAMP(started) AS started_at,
		GREATEST(UNIX_TIMESTAMP(started), UNIX_TIMESTAMP(last_update)) AS heartbeat_at,
		UNIX_TIMESTAMP() AS `current_timestamp`
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		['thold_notify', 'child', $thread]);

	if ($process === false) {
		thold_notification_release_lock($thread);

		return false;
	}

	if (!cacti_sizeof($process)) {
		$registered = register_process_start('thold_notify', 'child', $thread, $timeout);

		if (!$registered) {
			thold_notification_release_lock($thread);
		}

		return $registered;
	}

	$running_pid = (int) ($process['pid'] ?? 0);
	$running     = null;

	if (is_callable($probe)) {
		$running = $probe($running_pid);
	} elseif (($config['cacti_server_os'] ?? '') === 'unix') {
		$running = thold_notification_probe_process($running_pid);
	}

	// The lease prevents a new overlap, but it is not evidence that the
	// recorded process died: a reconnect drops GET_LOCK while PHP lives, and a
	// registry lease is retired once its worker stops heartbeating.
	// Confirmed death can recover immediately. Unknown liveness waits for an
	// expired heartbeat. A live PID is trusted while fresh; after timeout its
	// elapsed age must prove that it predates the recorded worker row.
	$stale = thold_notification_process_is_stale($process, $timeout);
	$match = $running === true && $stale
		? thold_notification_process_matches(
			$running_pid,
			$process['started_at'] ?? 0,
			$process['current_timestamp'] ?? time(),
			$identity
		)
		: null;

	if (($running === true && (!$stale || $match !== false)) || ($running === null && !$stale)) {
		thold_notification_release_lock($thread);
		cacti_log(sprintf('WARNING: Notification thread %s has an existing worker that is live or cannot be verified dead.', $thread), false, 'THOLD');

		return false;
	}

	thold_notification_release_claim($running_pid);
	unregister_process('thold_notify', 'child', $thread, $running_pid);

	$registered = register_process_start('thold_notify', 'child', $thread, $timeout);

	if (!$registered) {
		thold_notification_release_lock($thread);
	}

	return $registered;
}

/**
 * Claim the oldest ready, unowned queue rows for one registered worker.
 *
 * @param int|string $pid
 * @param int $limit Maximum number of ready queue rows to claim.
 *
 * @return int|false The number of claimed rows, or false when the row count is unavailable.
 */
function thold_notification_claim(int|string $pid, int $limit = 500): int|false {
	$pid = (int) $pid;
	$limit = max(1, $limit);

	if ($pid <= 0) {
		return 0;
	}

	// SIGKILL cannot run cleanup. Probe the small set of currently owned rows
	// before running the recovery UPDATE; process_id > 0 can use its index and
	// avoids scanning completed queue history on every poller cycle.
	$orphaned = db_fetch_cell_prepared('SELECT 1
		FROM notification_queue AS nq
		LEFT JOIN processes AS p
		ON p.pid = nq.process_id
		AND p.tasktype = ?
		AND p.taskname = ?
		WHERE nq.process_id > 0
		AND nq.event_processed = 0
		AND p.pid IS NULL
		LIMIT 1',
		['thold_notify', 'child']);

	if ($orphaned) {
		db_execute_prepared('UPDATE notification_queue AS nq
			LEFT JOIN processes AS p
			ON p.pid = nq.process_id
			AND p.tasktype = ?
			AND p.taskname = ?
			SET nq.process_id = 0
			WHERE nq.process_id > 0
			AND nq.event_processed = 0
			AND p.pid IS NULL',
			['thold_notify', 'child']);
	}

	db_execute_prepared('UPDATE notification_queue
		SET process_id = ?
		WHERE event_processed = 0
		AND (next_attempt IS NULL OR next_attempt <= NOW())
		AND process_id = 0
		ORDER BY event_time ASC, id ASC
		LIMIT ' . $limit,
		[$pid]);

	return db_affected_rows();
}

/**
 * Release unfinished rows when a worker stops or suspends.
 *
 * @param int|string $pid
 *
 * @return bool
 */
function thold_notification_release_claim(int|string $pid): bool {
	$pid = (int) $pid;

	if ($pid <= 0) {
		return true;
	}

	return db_execute_prepared('UPDATE notification_queue
		SET process_id = 0
		WHERE process_id = ?
		AND event_processed = 0',
		[$pid]);
}

/**
 * Release queue and process ownership exactly once during shutdown.
 *
 * @param int|string|null $pid
 * @param int|string|null $thread
 * @param bool|null       $registered
 *
 * @return bool
 */
function thold_notification_cleanup(int|string|null $pid, int|string|null $thread, ?bool &$registered): bool {
	if (!$registered) {
		return true;
	}

	$released = thold_notification_release_claim($pid);

	if (!$released) {
		cacti_log(sprintf('WARNING: Failed to release unfinished notification claims for process %s.', $pid), false, 'THOLD');
	}

	unregister_process('thold_notify', 'child', $thread, $pid);
	thold_notification_release_lock($thread);
	$registered = false;

	return $released;
}

/**
 * Shutdown callback available before the CLI installs signal handlers.
 *
 * @return void
 */
function thold_notification_shutdown(): void {
	global $notification_registered, $pid, $thread;

	thold_notification_cleanup($pid, $thread, $notification_registered);
}

/**
 * Execute a terminal queue update and prove the worker still owns every row.
 *
 * @param string     $sql
 * @param array      $params
 * @param array<int> $ids
 * @param int|string $pid
 *
 * @return bool
 *
 * @throws RuntimeException When the claim was revoked before completion.
 */
function thold_notification_complete(string $sql, array $params, array $ids, int|string $pid): bool {
	$ids      = array_values(array_filter(array_map('intval', $ids)));
	$expected = cacti_sizeof($ids);
	$updated  = db_execute_prepared($sql, $params);

	if (!$updated) {
		$message = sprintf(
			'ERROR: Notification process %s could not complete queue row(s) %s because the database update failed.',
			(int) $pid,
			implode(', ', $ids)
		);
		cacti_log($message, false, 'THOLD');
		$placeholders = implode(', ', array_fill(0, $expected, '?'));
		$fallback     = $expected > 0 && db_execute_prepared("UPDATE notification_queue
			SET error_code = 1, error_message = 'Completion update failed',
				event_processed = 1, event_processed_time = NOW()
			WHERE id IN ($placeholders)
			AND process_id = ?", array_merge($ids, [(int) $pid]));

		if ($fallback && db_affected_rows() >= $expected) {
			return true;
		}

		throw new UnexpectedValueException($message);
	}

	$affected = db_affected_rows();

	if ($expected === 0 || $affected < $expected) {
		$message = sprintf(
			'ERROR: Notification process %s lost ownership before completing queue row(s) %s.',
			(int) $pid,
			implode(', ', $ids)
		);
		cacti_log($message, false, 'THOLD');

		throw new RuntimeException($message);
	}

	return true;
}

/**
 * Bound queue error text to the notification_queue.error_message column.
 *
 * @param mixed $message
 *
 * @return string
 */
function thold_notification_error_message(mixed $message): string {
	$message = str_replace(["\r", "\n"], ' ', (string) $message);

	if (function_exists('mb_check_encoding') && !mb_check_encoding($message, 'UTF-8')) {
		$message = mb_convert_encoding($message, 'UTF-8', 'UTF-8');
	}

	return function_exists('mb_substr')
		? mb_substr($message, 0, 128, 'UTF-8')
		: substr($message, 0, 128);
}

/**
 * Refresh a worker heartbeat only while this connection owns its lease.
 *
 * @param int|string $thread
 *
 * @return void
 *
 * @throws RuntimeException When the lease was lost.
 */
function thold_notification_heartbeat(int|string $thread): void {
	if (!thold_notification_owns_lock($thread)) {
		throw new RuntimeException('Notification worker lease was lost.');
	}

	heartbeat_process('thold_notify', 'child', $thread);
}

/**
 * Own and run one notification worker from registration through cleanup.
 *
 * Optional callables keep the startup ordering executable in unit tests. The
 * CLI passes none of them and therefore uses the production implementations.
 *
 * @param int|string      $thread
 * @param int|string      $timeout
 * @param int|string|null $worker_pid
 * @param callable|null $shutdown_registrar
 * @param callable|null $register_worker
 * @param callable|null $run_worker
 *
 * @return bool False when registration fails; true after a completed drain.
 */
function thold_notification_main(int|string $thread, int|string $timeout = 3600, int|string|null $worker_pid = null, ?callable $shutdown_registrar = null, ?callable $register_worker = null, ?callable $run_worker = null): bool {
	global $notification_registered, $pid;

	$pid                     = $worker_pid === null ? getmypid() : (int) $worker_pid;
	$GLOBALS['thread']       = (int) $thread;
	$notification_registered = true;
	$shutdown_registrar      = is_callable($shutdown_registrar) ? $shutdown_registrar : 'register_shutdown_function';
	$register_worker         = is_callable($register_worker) ? $register_worker : 'thold_notification_register_process';
	$run_worker              = is_callable($run_worker) ? $run_worker : 'thold_notification_run';

	// Install cleanup before ownership acquisition. A signal can then release
	// a lease acquired by register_worker even before that call returns.
	$shutdown_registrar('thold_notification_shutdown');

	$start = microtime(true);

	try {
		if (!$register_worker($thread, $timeout)) {
			$notification_registered = false;

			return false;
		}

		$total_rows = $run_worker($pid, 'all', static function () use ($thread): void {
			thold_notification_heartbeat($thread);
		});
	} catch (Throwable $error) {
		cacti_log('ERROR: Notification worker stopped: ' . $error->getMessage(), false, 'THOLD');

		return false;
	} finally {
		thold_notification_shutdown();
	}

	$end = microtime(true);
	cacti_log(sprintf('THOLD NOTIFY STATS: Time:%0.2f Notifications:%s', $end - $start, $total_rows), false, 'SYSTEM');

	return true;
}

/**
 * Mark an unsupported queue topic terminal so it cannot poison every run.
 *
 * @param int|string  $id
 * @param int|string  $pid
 * @param string|null $topic
 *
 * @return bool
 */
function thold_notification_reject_unknown_topic(int|string $id, int|string $pid, ?string $topic): bool {
	$message = thold_notification_error_message('Unsupported notification topic: ' . (string) $topic);

	return thold_notification_complete('UPDATE notification_queue
		SET error_code = 1, error_message = ?, event_processed = 1,
			event_processed_time = NOW()
		WHERE id = ?
		AND process_id = ?',
		[$message, (int) $id, (int) $pid],
		[(int) $id],
		$pid);
}

/**
 * Claim and drain the queue in batches, and always release what is left.
 *
 * Another batch is claimed while the last one was full and one more of the
 * same length fits in the poller interval, so a backlog does not wait a cycle
 * per batch. A record limit or suspended notifications end the run after one.
 *
 * @param int|string    $pid
 * @param int|string    $max_records
 * @param callable|null $heartbeat
 *
 * @return int|false The number of claimed rows, or false when the row count is unavailable.
 */
function thold_notification_run(int|string $pid, int|string $max_records = 'all', ?callable $heartbeat = null): int|false {
	if (is_callable($heartbeat)) {
		$heartbeat();
	}

	$total_rows = 0;
	$limit      = 500;
	$interval   = (int) read_config_option('poller_interval');
	$interval   = $interval > 0 ? $interval : 300;
	$start      = microtime(true);

	try {
		do {
			$batch_start = microtime(true);
			$claimed     = thold_notification_claim($pid, $limit);
			$total_rows  = $claimed === false ? false : (int) $total_rows + $claimed;

			thold_notification_execute($pid, $max_records, $heartbeat);

			$now = microtime(true);
		} while ($max_records == 'all'
			&& $claimed >= $limit
			&& read_config_option('thold_notification_suspended', true) != 1
			&& ($now - $start) + ($now - $batch_start) < $interval);
	} finally {
		try {
			if (is_callable($heartbeat)) {
				$heartbeat();
			}
		} finally {
			thold_notification_release_claim($pid);
		}
	}

	return $total_rows;
}

/**
 * thold_notification_execute - drains one worker's claimed slice of the notification_queue:
 * applies device-down notification-storm delay processing, then processes non-device
 * notifications, then device notifications, with a heartbeat callback invoked between each phase.
 *
 * @param int|string $pid The worker process id that has already claimed queue rows to process.
 * @param int|string $max_records The maximum number of records to process, or 'all'.
 * @param callable|null $heartbeat Optional callback invoked between phases to refresh the
 *   worker's lease.
 *
 * @return void
 */
function thold_notification_execute(int|string $pid = 0, int|string $max_records = 'all', ?callable $heartbeat = null): void {
	$pid = (int) $pid;

	if ($pid <= 0) {
		cacti_log('ERROR: Refusing to drain an unclaimed Thold notification queue.', false, 'THOLD');

		return;
	}

	// See if and administrator has suspended notifications
	$prev_suspended = read_config_option('thold_notification_suspended', true);

	if (is_callable($heartbeat)) {
		$heartbeat();
	}

	/**
	 * See if notification delay is active and mark the events as such,
	 * which will potentially leave less events to process.
	 * This process will also enable notification once the delay is over
	 * for the devices or allow them to be sent.
	 */
	pre_process_device_notifications();

	if (is_callable($heartbeat)) {
		$heartbeat();
	}

	/**
	 * Process any non-device up/down notifications first.  These
	 * notifications are not subject to notification delay
	 */
	process_non_device_notifications($pid, $max_records, $prev_suspended, $heartbeat);

	if (is_callable($heartbeat)) {
		$heartbeat();
	}

	/**
	 * Last process expired notification delays or device
	 * notifications that are not subject to notification delay
	 * not matching any rule type.
	 */
	process_device_notifications($pid, $max_records, $prev_suspended, $heartbeat);
}

/**
 * thold_notification_retry_delay - computes a bounded exponential backoff delay (in seconds) for
 * a retried notification delivery attempt.
 *
 * @param int|string $attempt The attempt number (1-based; values below 1 are clamped to 1).
 *
 * @return int The delay in seconds, doubling per attempt and capped at 3600.
 */
function thold_notification_retry_delay(int|string $attempt): int {
	$attempt = max(1, (int) $attempt);

	return min(3600, 60 * (2 ** ($attempt - 1)));
}

/**
 * Values for the delivery-status columns, in the same order as their headers.
 *
 * @param array<string,mixed> $notification
 *
 * @return array<string,mixed>
 */
function thold_notification_queue_status_cells(array $notification): array {
	$processed = (int) ($notification['event_processed'] ?? 0);

	return [
		'event_processed'          => $processed === 0 ? __('Pending', 'thold') : __('Done', 'thold'),
		'error_code'               => $processed === 0 ? __('N/A', 'thold') : ((int) ($notification['error_code'] ?? 0) > 0 ? __('Errored', 'thold') : __('Success', 'thold')),
		'attempt_count'            => (int) ($notification['attempt_count'] ?? 0),
		'next_attempt'             => !empty($notification['next_attempt']) ? $notification['next_attempt'] : __('N/A', 'thold'),
		'event_processed_runtime'  => $processed === 0 ? __('N/A', 'thold') : number_format_i18n($notification['event_processed_runtime'] ?? 0, 2),
	];
}

/**
 * thold_notification_fields - the named fields of a queued notification's event data, with ''
 * for any that are missing or null.
 *
 * @param mixed $data  The decoded event data (normally an array, or null when undecodable).
 * @param array $names The field names to read.
 *
 * @return array<string, mixed> The fields, keyed by name.
 */
function thold_notification_fields(mixed $data, array $names): array {
	$fields = [];

	foreach ($names as $name) {
		$fields[$name] = isset($data[$name]) ? $data[$name] : '';
	}

	return $fields;
}

/**
 * Record one queued email delivery without losing transient failures.
 *
 * The fifth failed attempt is terminal. Earlier failures release the claim and
 * schedule a bounded exponential retry, so a permanent SMTP error cannot spin
 * every poller cycle forever.
 *
 * @param int|string      $id
 * @param int|string      $pid
 * @param mixed           $error             The mailer result ('' on success).
 * @param int|float       $runtime
 * @param int|string|null $previous_attempts
 *
 * @return bool
 */
function thold_notification_record_delivery(int|string $id, int|string $pid, mixed $error, int|float $runtime, int|string|null $previous_attempts = 0): bool {
	return thold_notification_record_deliveries([(int) $id => $previous_attempts], $pid, $error, $runtime);
}

/**
 * Record one grouped mail result with a single prepared update.
 *
 * @param array<int,int> $records Record ID => previous attempt count.
 * @param int|string     $pid     Owning notification worker.
 * @param mixed          $error   The mailer result ('' on success).
 * @param int|float      $runtime
 *
 * @return bool
 */
function thold_notification_record_deliveries(array $records, int|string $pid, mixed $error, int|float $runtime): bool {
	$pid = (int) $pid;

	if ($pid <= 0 || !cacti_sizeof($records)) {
		return true;
	}

	$error          = thold_notification_error_message($error);
	$attempt_cases  = [];
	$attempt_params = [];
	$next_cases     = [];
	$next_params    = [];
	$process_cases  = [];
	$process_params = [];
	$done_cases     = [];
	$done_params    = [];
	$time_cases     = [];
	$time_params    = [];
	$ids            = [];

	foreach ($records as $id => $previous_attempts) {
		$id = (int) $id;

		if ($id <= 0) {
			continue;
		}

		$attempt   = max(0, (int) $previous_attempts) + 1;
		$retryable = $error !== '' && $attempt < 5;
		$done      = $retryable ? 0 : 1;

		$attempt_cases[]  = 'WHEN ? THEN ?';
		$attempt_params[] = $id;
		$attempt_params[] = $attempt;

		if ($retryable) {
			$next_cases[]     = 'WHEN ? THEN FROM_UNIXTIME(UNIX_TIMESTAMP() + ?)';
			$next_params[]    = $id;
			$next_params[]    = thold_notification_retry_delay($attempt);
			$process_cases[]  = 'WHEN ? THEN 0';
		} else {
			$next_cases[]     = 'WHEN ? THEN NULL';
			$next_params[]    = $id;
			$process_cases[]  = 'WHEN ? THEN process_id';
		}

		$process_params[] = $id;
		$done_cases[]     = 'WHEN ? THEN ?';
		$done_params[]    = $id;
		$done_params[]    = $done;
		$time_cases[]     = $done ? 'WHEN ? THEN NOW()' : 'WHEN ? THEN event_processed_time';
		$time_params[]    = $id;
		$ids[]            = $id;
	}

	if (!cacti_sizeof($ids)) {
		return true;
	}

	$placeholders = implode(',', array_fill(0, cacti_sizeof($ids), '?'));
	$params       = array_merge(
		[$error === '' ? 0 : 1, $error],
		$attempt_params,
		$next_params,
		$process_params,
		$done_params,
		$time_params,
		[$runtime],
		$ids,
		[$pid]
	);

	return thold_notification_complete('UPDATE notification_queue
		SET error_code = ?, error_message = ?,
			attempt_count = CASE id ' . implode(' ', $attempt_cases) . ' ELSE attempt_count END,
			next_attempt = CASE id ' . implode(' ', $next_cases) . ' ELSE next_attempt END,
			process_id = CASE id ' . implode(' ', $process_cases) . ' ELSE process_id END,
			event_processed = CASE id ' . implode(' ', $done_cases) . ' ELSE event_processed END,
			event_processed_time = CASE id ' . implode(' ', $time_cases) . ' ELSE event_processed_time END,
			event_processed_runtime = ?
		WHERE id IN (' . $placeholders . ')
		AND process_id = ?',
		$params,
		$ids,
		$pid);
}

/**
 * Checks a command that was queued before replacement values went into its environment. Its values
 * are quoted for a plain argument and are already part of the command, so it is safe only when every
 * tag of the threshold's commands is one. The entry does not say which of them it holds, or which
 * plugin tags it had.
 *
 * @param array $thold The threshold row stored with the command.
 *
 * @return string The problem, as TholdCommand::problem() gives it, or ''.
 */
function thold_queued_command_problem(array $thold): string {
	$known = false;

	foreach (thold_command_columns() as $column) {
		$text  = (string) ($thold[$column] ?? '');
		$known = $known || $text !== '';

		// Both ways: what looks like a plugin tag can also be a part of the command
		foreach ([false, true] as $plugins) {
			$command = thold_check_command($text, $plugins);

			if ($command->problem() != '') {
				return $command->problem();
			}

			if (!$command->isPlain()) {
				return 'queued';
			}
		}
	}

	return $known ? '' : 'queued';
}

/**
 * thold_notification_run_command - runs a claimed command notification with only the THOLD_*
 * environment queued with it, clearing the variables an earlier command set, then records the
 * command's output and marks the entry processed.
 *
 * @param array      $r      The claimed notification_queue row.
 * @param int|string $pid    The worker's process id, which owns the claim.
 * @param string     $topic  The notification topic.
 * @param float      $nstart microtime(true) when processing of the row began.
 *
 * @return void
 */
function thold_notification_run_command(array $r, int|string $pid, string $topic, float $nstart): void {
	$event = json_decode($r['event_data'] ?? '', true);

	['command' => $command, 'data' => $data] = thold_notification_fields($event, ['command', 'data']);
	$environment = $event['environment'] ?? [];

	thold_clear_environ();

	// A malformed command is terminal. Complete its claim so the next row can run.
	$valid = is_string($command) && trim($command) !== '' && !str_contains($command, "\0")
		&& is_array($data) && isset($data['id']) && is_numeric($data['id'])
		&& is_array($environment);

	if ($valid) {
		foreach ($environment as $e) {
			if (!is_string($e) || !preg_match('/^THOLD_[A-Z0-9_]+=/', $e) || str_contains($e, "\0")) {
				$valid = false;

				break;
			}
		}
	}

	if ($valid && $topic == 'thold_cmd' && ($event['values'] ?? '') !== 'environment') {
		$problem = thold_queued_command_problem($data);

		if ($problem != '') {
			thold_log_command_problem($data, '', $problem);

			$valid = false;
		}
	}

	if ($valid) {
		foreach ($environment as $e) {
			putenv($e);
		}

		$output = [];
		$return = 0;

		exec($command, $output, $return); // nosemgrep: php.lang.security.exec-use.exec-use -- admin-configured notification command; TholdCommand passes the replaced values in the environment

		thold_process_command_output($output, $return, $topic, $data, $command);
	} else {
		$output = ['Invalid command notification data'];
		$return = 1;
	}

	$nend = microtime(true);

	thold_notification_complete('UPDATE notification_queue
		SET error_code = ?, error_message = ?, event_processed = 1, event_processed_time=NOW(), event_processed_runtime = ?
		WHERE id = ?
		AND process_id = ?',
		[$return, thold_notification_error_message(implode("\n", $output)), $nend - $nstart, $r['id'], $pid],
		[$r['id']],
		$pid);
}

/**
 * process_device_notifications - drains this worker's claimed device up/down notification_queue
 * entries (mail and command topics), sending mail (optionally consolidating all device
 * notifications for this run into a single digest email) or running the configured command, and
 * recording each delivery result.
 *
 * @param int|string $pid The worker process id that has already claimed the queue rows to process.
 * @param int|string $max_records The maximum number of records to process, or 'all'.
 * @param mixed $prev_suspended Whether notifications were already suspended before this run
 *   started (suppresses a duplicate suspend log line).
 * @param callable|null $heartbeat Optional callback invoked between records to refresh the
 *   worker's lease.
 *
 * @return void
 */
function process_device_notifications(int|string $pid, int|string $max_records, mixed $prev_suspended, ?callable $heartbeat = null): void {
	$one_email = read_config_option('alert_deadnotify_one_mail') == 'on' ? true : false;
	$emails    = [];

	if (!defined('TXT_SEP')) {
		define('TXT_SEP', '----------------------------------------------------------');
	}

	if ($max_records == 'all') {
		$sql_limit = '';
	} else {
		$sql_limit = 'LIMIT ' . (int) $max_records;
	}

	$records = db_fetch_assoc_prepared("SELECT *
		FROM notification_queue
		WHERE event_processed = 0
		AND (next_attempt IS NULL OR next_attempt <= NOW())
		AND topic IN ('thold_dhost_mail', 'thold_uhost_mail', 'thold_dhost_cmd', 'thold_uhost_cmd')
		AND process_id = ?
		ORDER BY event_time ASC
		$sql_limit",
		[$pid]);

	if ($prev_suspended == 0) {
		foreach ($records as $index => $r) {
			if (is_callable($heartbeat)) {
				$heartbeat();
			}

			$nstart = microtime(true);

			// if notification is suspended, break from this loop
			$suspended = read_config_option('thold_notification_suspended', true);

			if ($suspended == 1) {
				if ($prev_suspended == 0) {
					debounce_run_notification('notify_suspend', 'WARNING: Notifications have been suspended by an operator.  Returning from processing loop');
				}

				break;
			}

			$topic     = $r['topic'];
			$processed = false;

			if ($one_email) {
				$host_subject = read_config_option('alert_deadnotify_subject');

				if ($host_subject == '') {
					$host_subject = 'Thold Device Notification: Up/Down Devices Found';
				}
			}

			switch($topic) {
				case 'thold_dhost_mail':
				case 'thold_uhost_mail':
					$data = json_decode($r['event_data'], true);

					[
						'from'        => $from,
						'to'          => $to,
						'cc'          => $cc,
						'bcc'         => $bcc,
						'replyto'     => $replyto,
						'subject'     => $subject,
						'body'        => $body,
						'body_text'   => $body_text,
						'attachments' => $attachments,
						'headers'     => $headers,
						'html'        => $html,
					] = thold_notification_fields($data, ['from', 'to', 'cc', 'bcc', 'replyto', 'subject', 'body', 'body_text', 'attachments', 'headers', 'html']);

					// reverse the base64 encoding
					if (cacti_sizeof($attachments)) {
						foreach ($attachments as $index => $attach) {
							$attachments[$index]['attachment'] = base64_decode($attach['attachment'], true);
						}
					}

					if (!$one_email) {
						$error = thold_dispatch_mail($from, $to, $cc, $bcc, $replyto, $subject, $body, $body_text, $attachments, $headers, $html);

						if ($error != '') {
							cacti_log("ERROR: Sending Email Failed To:$to Subject:$subject.  Error was:'$error'", true, 'THOLD');
						}

						$nend = microtime(true);

						thold_notification_record_delivery($r['id'], $pid, $error, $nend - $nstart, $r['attempt_count'] ?? 0);
					} else {
						$id = hash('sha256', json_encode([$from, $to, $cc, $bcc, $replyto]));

						if (!isset($emails[$id])) {
							$emails[$id]['from']          = $from;
							$emails[$id]['to']            = $to;
							$emails[$id]['cc']            = $cc;
							$emails[$id]['bcc']           = $bcc;
							$emails[$id]['replyto']       = $replyto;
							$emails[$id]['subject']       = $host_subject;
							$emails[$id]['body_text']     = $body_text;
							$emails[$id]['body']          = str_replace(['<body>', '</body>'], '', $body);
							$emails[$id]['pre_body']      = $subject;
							$emails[$id]['pre_body_text'] = $subject;
							$emails[$id]['html']          = $html;
							$emails[$id]['headers']       = $headers;

							if (cacti_sizeof($attachments)) {
								$emails[$id]['attachments'] = $attachments;
							} else {
								$emails[$id]['attachments'] = [];
							}
						} else {
							$emails[$id]['body_text'] .= PHP_EOL . TXT_SEP . PHP_EOL . $body_text;
							$emails[$id]['body'] .= str_replace(['<body>', '</body>'], '', $body);
							$emails[$id]['pre_body_text'] .= PHP_EOL . $subject;
							$emails[$id]['pre_body'] .= '<br>' . $subject;

							if (cacti_sizeof($attachments)) {
								$emails[$id]['attachments'] = array_merge($emails[$id]['attachments'], $attachments);
							}
						}

						$emails[$id]['records'][$r['id']] = $r['attempt_count'] ?? 0;
					}

					break;
				case 'thold_dhost_cmd':
				case 'thold_uhost_cmd':
					thold_notification_run_command($r, $pid, (string) $topic, (float) $nstart);

					break;
				default:
					cacti_log(sprintf('ERROR: Unable to process Thold Notification of topic %s', $topic), false, 'THOLD');
					thold_notification_reject_unknown_topic($r['id'] ?? 0, $pid, $topic);
			}
		}

		if (cacti_sizeof($emails) && $one_email) {
			foreach ($emails as $email) {
				if (is_callable($heartbeat)) {
					$heartbeat();
				}

				$attachments   = $email['attachments'];
				$from          = $email['from'];
				$to            = $email['to'];
				$cc            = $email['cc'];
				$bcc           = $email['bcc'];
				$replyto       = $email['replyto'];
				$subject       = $email['subject'];
				$body          = $email['body'];
				$body_text     = $email['body_text'];
				$headers       = $email['headers'];
				$html          = $email['html'];
				$pre_body      = $email['pre_body'];
				$pre_body_text = $email['pre_body_text'];

				// The attachments were decoded when the record was grouped.
				$body      = $pre_body . '<br><hr><br>' . $body;
				$body_text = $pre_body_text . PHP_EOL . PHP_EOL . $body_text;

				cacti_log("NOTE: Sending One Email Device Notification to:$to, bcc:$bcc, from:{$from[0]}, subject: $subject", false, 'THOLD');

				$error = thold_dispatch_mail($from, $to, $cc, $bcc, $replyto, $subject, $body, $body_text, $attachments, $headers, $html);

				if ($error != '') {
					cacti_log("ERROR: Sending Email Failed To:$to Subject:$subject.  Error was:'$error'", true, 'THOLD');
				}

				$nend = microtime(true);

				thold_notification_record_deliveries($email['records'], $pid, $error, $nend - $nstart);
			}
		}
	} else {
		debounce_run_notification('notify_suspend', 'WARNING: Notifications have been suspended by an operator.  Returning from processing loop');
	}
}

/**
 * process_non_device_notifications - drains this worker's claimed threshold notification_queue
 * entries (mail and command topics, excluding device up/down topics), sending mail or running the
 * configured command, and recording each delivery result.
 *
 * @param int|string $pid The worker process id that has already claimed the queue rows to process.
 * @param int|string $max_records The maximum number of records to process, or 'all'.
 * @param mixed $prev_suspended Whether notifications were already suspended before this run
 *   started (suppresses a duplicate suspend log line).
 * @param callable|null $heartbeat Optional callback invoked between records to refresh the
 *   worker's lease.
 *
 * @return void
 */
function process_non_device_notifications(int|string $pid, int|string $max_records, mixed $prev_suspended, ?callable $heartbeat = null): void {
	if ($max_records == 'all') {
		$sql_limit = '';
	} else {
		$sql_limit = 'LIMIT ' . (int) $max_records;
	}

	$records = db_fetch_assoc_prepared("SELECT *
		FROM notification_queue
		WHERE event_processed = 0
		AND (next_attempt IS NULL OR next_attempt <= NOW())
		AND topic NOT IN ('thold_dhost_mail', 'thold_uhost_mail', 'thold_dhost_cmd', 'thold_uhost_cmd')
		AND process_id = ?
		ORDER BY event_time ASC
		$sql_limit",
		[$pid]);

	if ($prev_suspended == 0) {
		foreach ($records as $r) {
			if (is_callable($heartbeat)) {
				$heartbeat();
			}

			$nstart = microtime(true);

			// if notification is suspended, break from this loop
			$suspended = read_config_option('thold_notification_suspended', true);

			if ($suspended == 1) {
				if ($prev_suspended == 0) {
					debounce_run_notification('notify_suspend', 'WARNING: Notifications have been suspended by an operator.  Returning from processing loop');
				}

				break;
			}

			$topic     = $r['topic'];
			$processed = false;

			switch($topic) {
				case 'thold_mail':
					$data = json_decode($r['event_data'], true);

					[
						'from'        => $from,
						'to'          => $to,
						'cc'          => $cc,
						'bcc'         => $bcc,
						'replyto'     => $replyto,
						'subject'     => $subject,
						'body'        => $body,
						'body_text'   => $body_text,
						'attachments' => $attachments,
						'headers'     => $headers,
						'html'        => $html,
					] = thold_notification_fields($data, ['from', 'to', 'cc', 'bcc', 'replyto', 'subject', 'body', 'body_text', 'attachments', 'headers', 'html']);

					if (cacti_sizeof($attachments)) {
						foreach ($attachments as $index => $attach) {
							$attachments[$index]['attachment'] = base64_decode($attach['attachment'], true);
						}
					}

					$error = thold_dispatch_mail($from, $to, $cc, $bcc, $replyto, $subject, $body, $body_text, $attachments, $headers, $html);

					if ($error != '') {
						cacti_log("ERROR: Sending Email Failed To:$to Subject:$subject.  Error was:'$error'", true, 'THOLD');
					}

					$nend = microtime(true);

					thold_notification_record_delivery($r['id'], $pid, $error, $nend - $nstart, $r['attempt_count'] ?? 0);

					break;
				case 'thold_cmd':
					thold_notification_run_command($r, $pid, (string) $topic, (float) $nstart);

					break;
				default:
					cacti_log(sprintf('ERROR: Unable to process Thold Notification of topic %s', $topic), false, 'THOLD');
					thold_notification_reject_unknown_topic($r['id'] ?? 0, $pid, $topic);
			}
		}
	} else {
		debounce_run_notification('notify_suspend', 'WARNING: Notifications have been suspended by an operator.  Returning from processing loop');
	}
}
