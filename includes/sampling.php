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
 * Reading, validating and persisting samples, and the Threshold Daemon queue.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * Counts a wrapped counter has advanced by, given the previous and current
 * readings.
 *
 * The modulus is 2^32 or 2^64, not one less than it, so the previous code lost
 * exactly one count per wrap. 2^64 is above PHP_INT_MAX and would be parsed as
 * a float, losing about eleven bits at that magnitude, so the 64-bit case goes
 * through GMP. Cacti already requires ext-gmp.
 *
 * @param float|int|string $oldvalue Previous reading.
 * @param float|int|string $newvalue Current reading.
 *
 * @return float|int
 */
function thold_counter_wrap_delta(float|int|string $oldvalue, float|int|string $newvalue): float|int {
	if ($oldvalue > 4294967295) {
		$old_integer = trim((string) $oldvalue);
		$new_integer = trim((string) $newvalue);

		if (!preg_match('/^\d+$/D', $old_integer) || !preg_match('/^\d+$/D', $new_integer)) {
			return (18446744073709551616.0 - (float) $oldvalue) + (float) $newvalue;
		}

		$delta = gmp_add(gmp_sub(gmp_pow(2, 64), gmp_init($old_integer, 10)), gmp_init($new_integer, 10));

		return (float) gmp_strval($delta);
	}

	return (4294967296 - $oldvalue) + $newvalue;
}

/**
 * Whether a valid current sample predates the stored sample clock.
 *
 * @param array<string,mixed>   $thold_data
 * @param array<string,mixed>   $item
 * @param float|int|string|null $currenttime
 *
 * @return bool
 */
function thold_sample_clock_moved_backward(array $thold_data, array $item, float|int|string|null $currenttime): bool {
	$name        = (string) ($thold_data['name'] ?? '');
	$currenttime = (int) $currenttime;
	$lasttime    = (int) ($thold_data['lasttime'] ?? 0);

	return $name !== ''
		&& $currenttime > 0
		&& $lasttime > 0
		&& $currenttime < $lasttime
		&& isset($item[$name])
		&& is_numeric($item[$name]);
}

/**
 * Whether the interval ending at $currenttime is within the effective
 * heartbeat thold_get_currentval() uses to trust a counter/derive/absolute
 * baseline. thold_sample_persistence() uses this only to decide whether to
 * log a stale-gap re-anchor; the pair itself always advances.
 *
 * The caller must already know $currenttime is strictly after a real prior
 * sample (lasttime > 0, currenttime > lasttime); this only computes the
 * heartbeat comparison thold_get_currentval() applies in that situation.
 *
 * @param array<string,mixed>   $thold_data
 * @param float|int|string|null $currenttime
 *
 * @return bool
 */
function thold_sample_interval_eligible(array $thold_data, float|int|string|null $currenttime): bool {
	$elapsed = ((int) $currenttime) - (int) ($thold_data['lasttime'] ?? 0);

	$poller_interval = read_config_option('poller_interval');

	if (!is_numeric($poller_interval) || $poller_interval <= 0) {
		$poller_interval = 300;
	}

	$rrd_step = is_numeric($thold_data['rrd_step'] ?? null) && $thold_data['rrd_step'] > 0
		? (float) $thold_data['rrd_step']
		: 0.0;

	$sample_interval = max($rrd_step, (float) $poller_interval);
	$rrd_heartbeat   = is_numeric($thold_data['rrd_heartbeat'] ?? null) && $thold_data['rrd_heartbeat'] > 0
		? max((float) $thold_data['rrd_heartbeat'], 2 * $sample_interval)
		: 2 * $sample_interval;

	return $elapsed <= $rrd_heartbeat;
}

/**
 * Persist a raw sample and its timestamp as one causal pair.
 *
 * `$thold_data` must provide `name`, `lasttime`, and `oldvalue`; absent values
 * fail closed to an unavailable prior sample. The pair always re-anchors to
 * the current sample when one is available: thold_get_currentval() already
 * rejected the rate for this cycle using the pair as it stood before this
 * call, so freezing lasttime/oldvalue here would buy no extra protection for
 * the current read while permanently disqualifying every later poll, whose
 * elapsed time is measured against that same frozen lasttime and only grows.
 * Re-anchoring instead lets the very next poll compute a fresh, valid rate.
 *
 * @param array<string,mixed>   $thold_data
 * @param array<string,mixed>   $item
 * @param float|int|string|null $currenttime
 *
 * @return array{lasttime:mixed,oldvalue:mixed}
 */
function thold_sample_persistence(array $thold_data, array $item, float|int|string|null $currenttime): array {
	$name        = (string) ($thold_data['name'] ?? '');
	$currenttime = (int) $currenttime;

	$lasttime = (int) ($thold_data['lasttime'] ?? 0);

	if ($name !== '' && $currenttime > 0 && $currenttime !== $lasttime && isset($item[$name]) && is_numeric($item[$name])) {
		$is_rate_bearing  = in_array((int) ($thold_data['data_source_type_id'] ?? 0), [2, 3, 4], true);
		$clock_moved_back = thold_sample_clock_moved_backward($thold_data, $item, $currenttime);

		if ($clock_moved_back) {
			cacti_log(sprintf(
				'WARNING: Threshold %s sample clock moved backwards; re-anchoring its value and timestamp.',
				$thold_data['id'] ?? ($thold_data['thold_id'] ?? 'unknown')
			), false, 'THOLD', POLLER_VERBOSITY_MEDIUM);
		} elseif ($lasttime > 0 && $is_rate_bearing && !thold_sample_interval_eligible($thold_data, $currenttime) && is_numeric($thold_data['lastread'] ?? null)) {
			// Only the poll that first crosses the heartbeat logs: once this
			// source is already persisted as unavailable, every later poll
			// re-anchors again (its own gap is now measured from here) but
			// stays quiet, or a persistently flaky device would flood the
			// log at medium verbosity.
			cacti_log(sprintf(
				'WARNING: Threshold %s sample gap exceeded the effective heartbeat; re-anchoring its rate baseline so the next poll can recover.',
				$thold_data['id'] ?? ($thold_data['thold_id'] ?? 'unknown')
			), false, 'THOLD', POLLER_VERBOSITY_MEDIUM);
		}

		return ['lasttime' => $currenttime, 'oldvalue' => $item[$name]];
	}

	return [
		'lasttime' => $lasttime,
		'oldvalue' => $thold_data['oldvalue'] ?? null,
	];
}

/**
 * Log only the transition from a numeric result to an unavailable result.
 *
 * @param array<string,mixed> $thold_data
 * @param mixed               $currentval
 *
 * @return void
 */
function thold_log_unavailable_transition(array $thold_data, mixed $currentval): void {
	if (is_numeric($currentval) || !is_numeric($thold_data['lastread'] ?? null)) {
		return;
	}

	cacti_log(sprintf(
		'WARNING: Threshold %s (%s) current sample is unavailable; preserving its alert state.',
		$thold_data['id'] ?? ($thold_data['thold_id'] ?? 'unknown'),
		$thold_data['name_cache'] ?? ($thold_data['thold_name'] ?? ($thold_data['name'] ?? 'unknown'))
	), false, 'THOLD', POLLER_VERBOSITY_MEDIUM);
}

/**
 * Persist one daemon sample without manufacturing a zero SQL timestamp.
 *
 * @param array<string,mixed>   $thold_data
 * @param array<string,mixed>   $item
 * @param mixed                 $currentval
 * @param float|int|string|null $currenttime
 * @param array<int, array<string, mixed>> $stored Last successfully persisted sample state by threshold id.
 *
 * @return bool
 */
function thold_daemon_persist_sample(array $thold_data, array $item, mixed $currentval, float|int|string|null $currenttime, array &$stored = []): bool {
	$id     = (int) ($thold_data['thold_id'] ?? 0);
	$tcheck = 1;

	if ($id <= 0) {
		return false;
	}

	$sample = thold_sample_persistence($thold_data, $item, $currenttime);

	if (!thold_sample_clock_moved_backward($thold_data, $item, $currenttime)) {
		thold_log_unavailable_transition($thold_data, $currentval);
	}

	if ($sample['lasttime'] <= 0) {
		$ok = db_execute_prepared('UPDATE thold_data
			SET tcheck = ?, lastread = ?
			WHERE id = ?',
			[$tcheck, $currentval, $id]);
	} else {
		$ok = db_execute_prepared('UPDATE thold_data
			SET tcheck = ?, lastread = ?,
			lasttime = FROM_UNIXTIME(?), oldvalue = ?
			WHERE id = ?',
			[$tcheck, $currentval, $sample['lasttime'], $sample['oldvalue'], $id]);
	}

	if ($ok) {
		$stored[$id] = $sample + ['lastread' => $currentval];
	}

	return $ok;
}

/**
 * Value and store one batch of queued daemon samples.
 *
 * An expression reads the stored state of the other thresholds on its data
 * source, so every sample of one poll is valued before any of them is stored:
 * storing a counter first would leave its expression no interval to measure.
 * The batch is read oldest first. When a threshold's next sample comes up, the
 * samples valued so far are stored first, so expressions valued after that
 * read the later poll's state. All queued rows initially share the same
 * database snapshot for a threshold, so carry its successful writes forward.
 *
 * @param iterable<array<string, mixed>> $tholds The queued samples for this batch.
 *
 * @return Generator<int, array{thold: array<string, mixed>, value: float|int|string, time: float|int|string|null, stored: bool}>
 */
function thold_daemon_process_samples(iterable $tholds): Generator {
	$rrd_reindexed      = [];
	$rrd_time_reindexed = [];
	$pending            = [];
	$stored             = [];

	foreach ($tholds as $thold_data) {
		$id = $thold_data['thold_id'];

		if (isset($pending[$id])) {
			foreach (thold_daemon_store_samples($pending, $stored) as $result) {
				yield $result;
			}
			$pending = [];
		}

		if (isset($stored[$id])) {
			$thold_data = $stored[$id] + $thold_data;
		}

		if (substr($thold_data['rrd_reindexed'], 0, 1) == 'a') {
			$rrd_reindexed[$thold_data['local_data_id']] = cacti_unserialize($thold_data['rrd_reindexed']);
		} else {
			$rrd_reindexed[$thold_data['local_data_id']] = json_decode($thold_data['rrd_reindexed'], true);
		}

		$rrd_time_reindexed[$thold_data['local_data_id']] = $thold_data['rrd_time_reindexed'];

		$item        = [];
		$currenttime = 0;
		$currentval  = thold_get_currentval($thold_data, $rrd_reindexed, $rrd_time_reindexed, $item, $currenttime);

		switch ($thold_data['data_type']) {
			case 1:
				if ($thold_data['cdef'] > 0) {
					$currentval = thold_build_cdef($thold_data['cdef'], $currentval, $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
				}

				break;
			case 2:
				if ($thold_data['percent_ds'] != '') {
					$currentval = thold_calculate_percent($thold_data, $currentval, $rrd_reindexed);
				}

				break;
			case 3:
				if ($thold_data['expression'] != '') {
					$currentval = thold_calculate_expression($thold_data, $currentval, $rrd_reindexed, $rrd_time_reindexed);
				}

				break;
			case 4:
				if ($thold_data['upper_ds'] != '') {
					$currentval = thold_calculate_lower_upper($thold_data, $currentval, $rrd_reindexed);
				}

				break;
		}

		$pending[$id] = [
			'thold' => $thold_data,
			'item'  => is_array($item) ? $item : [],
			'value' => is_numeric($currentval) ? round($currentval, 4) : '',
			'time'  => $currenttime,
		];
	}

	foreach (thold_daemon_store_samples($pending, $stored) as $result) {
		yield $result;
	}
}

/**
 * Store the daemon samples valued so far, in the order they were valued.
 *
 * @param array<int|string, array{thold: array<string, mixed>, item: array<string, mixed>, value: float|int|string, time: float|int|string|null}> $pending
 * @param array<int, array<string, mixed>> $stored Last successfully persisted sample state by threshold id.
 *
 * @return Generator<int, array{thold: array<string, mixed>, value: float|int|string, time: float|int|string|null, stored: bool}>
 */
function thold_daemon_store_samples(array $pending, array &$stored = []): Generator {
	foreach ($pending as $sample) {
		yield [
			'thold'  => $sample['thold'],
			'value'  => $sample['value'],
			'time'   => $sample['time'],
			'stored' => (bool) thold_daemon_persist_sample($sample['thold'], $sample['item'], $sample['value'], $sample['time'], $stored),
		];
	}

}

/**
 * The SQL condition for a threshold that is switched on: enabled itself and,
 * while it follows an enabled template, enabled by that template. The poller
 * and the threshold daemon check exactly these thresholds.
 *
 * @return string A condition on the thold_data alias td.
 */
function thold_enabled_sql(): string {
	return "td.thold_per_enabled = 'on' AND (td.thold_template_id = 0"
		. " OR (td.thold_template_id > 0 AND (td.template_enabled != 'on' OR (td.template_enabled = 'on' AND td.thold_enabled = 'on'))))";
}

/**
 * Keep the main collector's process names and give each remote collector its own slots.
 *
 * @param string $role Parent or child.
 *
 * @return string The process registry task name.
 */
function thold_daemon_task_name(string $role): string {
	global $config;

	$poller_id = (int) $config['poller_id'];

	return $poller_id > 1 ? $role . '_' . $poller_id : $role;
}

/**
 * thold_daemon_forget_settings - clears Cacti's cache of settings, which a command line process
 * keeps until it ends. A daemon calls this in each cycle, so that a setting that is changed while
 * it runs takes effect.
 *
 * @return void
 */
function thold_daemon_forget_settings(): void {
	global $config;

	$config['config_options_array'] = [];
}

/**
 * Register the long-lived process. Cacti handles stale registrations and concurrent starts.
 *
 * @param string $role Parent or child.
 * @param int $thread Worker number, zero for the parent.
 *
 * @return bool Whether this process owns the slot.
 */
function thold_daemon_register(string $role, int $thread): bool {
	global $config;

	if ($config['poller_id'] > 1 && read_config_option('remote_storage_method') != 1) {
		return false;
	}

	return register_process_start('thold', thold_daemon_task_name($role), $thread, 99999999);
}

/**
 * Clear historical samples only for the queue this daemon processes.
 *
 * @return void
 */
function thold_daemon_reset_queue(): void {
	global $config;

	if (read_config_option('remote_storage_method') == 1) {
		db_execute_prepared('DELETE FROM plugin_thold_daemon_data WHERE poller_id = ?', [$config['poller_id']]);
	} else {
		db_execute('TRUNCATE TABLE plugin_thold_daemon_data');
	}
}

/**
 * Restrict a daemon queue query to this poller when remote storage is in use.
 *
 * @return array{0:string,1:array<int,int>} The SQL fragment and its parameters.
 */
function thold_daemon_queue_poller_filter(): array {
	global $config;

	if (read_config_option('remote_storage_method') == 1) {
		return [' AND tdd.poller_id = ?', [(int) $config['poller_id']]];
	}

	return ['', []];
}

/**
 * One positional placeholder per id, for an IN () list.
 *
 * @param array<int,int> $ids
 *
 * @return string
 */
function thold_daemon_queue_placeholders(array $ids): string {
	return implode(', ', array_fill(0, cacti_count($ids), '?'));
}

/**
 * The next batch of threshold ids queued for a daemon worker thread.
 *
 * Ids come back in ascending order after $after_id, so the worker walks its
 * queue in bounded batches and still moves forward if a delete fails.
 *
 * @param int|string $thread   The worker thread.
 * @param int        $cutoff   Only rows queued at or before this Unix time.
 * @param int        $after_id Only ids greater than this.
 * @param int        $limit    The most ids to return: the thresholds a worker
 *                              handles at a time.
 *
 * @return array<int,int>
 */
function thold_daemon_queue_batch_ids(int|string $thread, int $cutoff, int $after_id, int $limit = 1000): array {
	[$poller_sql, $poller_params] = thold_daemon_queue_poller_filter();

	$rows = db_fetch_assoc_prepared('SELECT DISTINCT tdd.id
		FROM plugin_thold_daemon_data AS tdd
		INNER JOIN thold_data AS td
		ON td.id = tdd.id
		WHERE td.thread_id = ?
		AND tdd.time <= FROM_UNIXTIME(?)
		AND tdd.id > ?' . $poller_sql . '
		ORDER BY tdd.id
		LIMIT ' . max(1, (int) $limit),
		array_merge([(int) $thread, (int) $cutoff, (int) $after_id], $poller_params));

	return array_map('intval', array_column(is_array($rows) ? $rows : [], 'id'));
}

/**
 * The queued samples for a batch of thresholds, oldest first per threshold.
 *
 * @param array<int,int> $ids    Threshold ids from thold_daemon_queue_batch_ids().
 * @param int            $cutoff Only rows queued at or before this Unix time.
 * @param int            $limit  Maximum sample rows per page.
 * @param int            $offset Number of sample rows already read.
 *
 * @return array<int,array<string,mixed>>|false False if the query failed.
 */
function thold_daemon_queue_samples(array $ids, int $cutoff, int $limit = 1000, int $offset = 0): array|false {
	if (!cacti_sizeof($ids)) {
		return [];
	}

	[$poller_sql, $poller_params] = thold_daemon_queue_poller_filter();

	$rows = db_fetch_assoc_prepared('SELECT tdd.id, tdd.rrd_reindexed, tdd.rrd_time_reindexed,
		td.id AS thold_id, td.name_cache AS thold_name, td.local_graph_id,
		td.percent_ds, td.expression, td.upper_ds, td.data_type, td.cdef, td.local_data_id,
		td.data_template_rrd_id, td.lastread,
		UNIX_TIMESTAMP(td.lasttime) AS lasttime, td.oldvalue,
		dtr.data_source_name AS name, dtr.data_source_type_id,
		dtd.rrd_step, dtr.rrd_maximum, dtr.rrd_heartbeat
		FROM plugin_thold_daemon_data AS tdd
		INNER JOIN thold_data AS td
		ON td.id = tdd.id
		LEFT JOIN data_template_rrd AS dtr
		ON dtr.id = td.data_template_rrd_id
		LEFT JOIN data_template_data AS dtd
		ON dtd.local_data_id = td.local_data_id
		WHERE tdd.id IN (' . thold_daemon_queue_placeholders($ids) . ')
		AND tdd.time <= FROM_UNIXTIME(?)
		AND dtr.data_source_name != \'\'' . $poller_sql . '
		ORDER BY tdd.time, tdd.id, tdd.rrd_time_reindexed, tdd.poller_id, BINARY tdd.rrd_reindexed
		LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
		array_merge($ids, [(int) $cutoff], $poller_params));

	return is_array($rows) ? $rows : false;
}

/**
 * Read sample pages inside a single repeatable-read transaction. Identical
 * queue rows are interchangeable, including across a page boundary.
 *
 * @param array<int,int> $ids Thresholds in the current batch.
 * @param int $cutoff Last eligible queue timestamp.
 * @param int $limit Maximum rows per result.
 *
 * @return Generator<int,array<string,mixed>>
 */
function thold_daemon_queue_sample_pages(array $ids, int $cutoff, int $limit = 1000): Generator {
	$limit = max(1, $limit);

	for ($offset = 0; ; $offset += $limit) {
		$rows = thold_daemon_queue_samples($ids, $cutoff, $limit, $offset);

		if ($rows === false) {
			throw new RuntimeException('Could not read queued threshold samples.');
		}

		foreach ($rows as $row) {
			yield $row;
		}

		if (cacti_count($rows) < $limit) {
			break;
		}

		unset($rows);
	}
}

/**
 * The thresholds of a batch that are due a breach check, one row each.
 *
 * A threshold with several queued samples is checked once: the samples have
 * already been folded into its stored value.
 *
 * @param int|string     $thread The worker thread.
 * @param array<int,int> $ids    Threshold ids from thold_daemon_queue_batch_ids().
 *
 * @return array<int,array<string,mixed>>
 */
function thold_daemon_queue_checks(int|string $thread, array $ids): array {
	if (!cacti_sizeof($ids)) {
		return [];
	}

	$rows = db_fetch_assoc_prepared('SELECT td.*, h.hostname,
		h.description, h.status, h.site_id, h.location, h.notes AS dnotes, h.snmp_engine_id,
		h.availability_method, h.status_event_count, h.status_fail_date, h.status_rec_date,
		h.status_last_error, h.total_polls, h.snmp_sysUpTimeInstance
		FROM thold_data AS td
		LEFT JOIN host AS h
		ON td.host_id = h.id
		WHERE td.id IN (' . thold_daemon_queue_placeholders($ids) . ')
		AND td.thread_id = ?
		AND ' . thold_enabled_sql() . '
		AND td.tcheck = 1
		AND h.status = 3
		ORDER BY td.id',
		array_merge($ids, [(int) $thread]));

	return api_plugin_hook_function('thold_get_live_hosts', is_array($rows) ? $rows : []);
}

/**
 * Remove the queued rows a worker has processed for a batch of thresholds.
 *
 * The delete names the rows by threshold id and queue time, not by the
 * threshold's current thread, so a rebalance during the cycle cannot strand
 * them.
 *
 * @param array<int,int> $ids    Threshold ids from thold_daemon_queue_batch_ids().
 * @param int            $cutoff Rows queued at or before this Unix time.
 *
 * @return bool
 */
function thold_daemon_queue_delete(array $ids, int $cutoff): bool {
	if (!cacti_sizeof($ids)) {
		return true;
	}

	[$poller_sql, $poller_params] = thold_daemon_queue_poller_filter();

	return db_execute_prepared('DELETE tdd
		FROM plugin_thold_daemon_data AS tdd
		WHERE tdd.id IN (' . thold_daemon_queue_placeholders($ids) . ')
		AND tdd.time <= FROM_UNIXTIME(?)' . $poller_sql,
		array_merge($ids, [(int) $cutoff], $poller_params));
}

/**
 * Remove queued rows whose threshold no longer exists.
 *
 * thold_api_thold_remove() clears a threshold's queue, but other deletes do
 * not, and a poll in flight can queue a row for a threshold just removed. No
 * worker can match such a row, so it would stay until the daemon restarts.
 *
 * The orphans are found with a plain read and deleted by id, so the scan
 * takes no locks on the queue the poller and workers are writing to.
 *
 * @param int $limit The most orphaned thresholds to clear in one call.
 *
 * @return int The number of rows removed.
 */
function thold_daemon_queue_purge_orphans(int $limit = 1000): int {
	[$poller_sql, $poller_params] = thold_daemon_queue_poller_filter();

	$rows = db_fetch_assoc_prepared('SELECT DISTINCT tdd.id
		FROM plugin_thold_daemon_data AS tdd
		LEFT JOIN thold_data AS td
		ON td.id = tdd.id
		WHERE td.id IS NULL' . $poller_sql . '
		LIMIT ' . max(1, (int) $limit), $poller_params);

	$ids = array_map('intval', array_column(is_array($rows) ? $rows : [], 'id'));

	if (!cacti_sizeof($ids)) {
		return 0;
	}

	db_execute_prepared('DELETE FROM plugin_thold_daemon_data
		WHERE id IN (' . thold_daemon_queue_placeholders($ids) . ')' . ($poller_params ? ' AND poller_id = ?' : ''),
		array_merge($ids, $poller_params));

	return (int) db_affected_rows();
}

/**
 * Assign unassigned thresholds to daemon worker threads.
 *
 * A device's thresholds share one thread. Thresholds on a device that already
 * has a thread join it; a new device goes to the thread with the fewest
 * thresholds. Thresholds on a thread above $processes are reassigned, and all
 * of them are when $truncate is set (the number of processes changed).
 *
 * The daemon calls this every heartbeat. When every threshold is on a valid
 * thread it costs one read of thold_data and writes nothing, so it does not
 * hold row locks against the workers' updates.
 *
 * @param int|string|false|null $processes The number of worker threads.
 * @param bool                  $truncate  Reassign every threshold.
 *
 * @return int The number of thresholds assigned.
 */
function thold_prime_distribution(int|string|false|null $processes, bool $truncate = false): int {
	$processes = max(1, (int) $processes);
	$load      = array_fill(1, $processes, 0);

	if ($truncate) {
		db_execute('UPDATE thold_data SET thread_id = 0');
	} else {
		$pending = false;
		$stale   = false;

		foreach (db_fetch_assoc('SELECT thread_id, COUNT(*) AS total
			FROM thold_data
			GROUP BY thread_id') as $row) {
			$thread = (int) $row['thread_id'];

			if (isset($load[$thread])) {
				$load[$thread] = (int) $row['total'];
			} else {
				$pending = true;
				$stale   = $stale || $thread > $processes;
			}
		}

		if (!$pending) {
			return 0;
		}

		if ($stale) {
			db_execute_prepared('UPDATE thold_data
				SET thread_id = 0
				WHERE thread_id > ?',
				[$processes]);
		}
	}

	$unassigned = db_fetch_assoc('SELECT DISTINCT host_id
		FROM thold_data
		WHERE thread_id = 0
		ORDER BY host_id');

	if (!cacti_sizeof($unassigned)) {
		return 0;
	}

	$host_threads = $truncate ? [] : array_rekey(
		db_fetch_assoc('SELECT host_id, MIN(thread_id) AS thread_id
			FROM thold_data
			WHERE thread_id > 0
			GROUP BY host_id'),
		'host_id', 'thread_id'
	);

	$assigned = 0;

	foreach ($unassigned as $row) {
		$host_id = (int) $row['host_id'];

		if (!isset($host_threads[$host_id])) {
			$host_threads[$host_id] = array_search(min($load), $load, true);
		}

		$thread = (int) $host_threads[$host_id];

		db_execute_prepared('UPDATE thold_data
			SET thread_id = ?
			WHERE host_id = ?
			AND thread_id = 0',
			[$thread, $host_id]);

		$count = (int) db_affected_rows();

		$load[$thread] += $count;
		$assigned      += $count;
	}

	return $assigned;
}

/**
 * Plan the daemon's worker heartbeat from the registered child processes.
 *
 * Every worker is checked, not only the first. A worker whose process is gone
 * is dead and its entry must be unregistered; one that has not heartbeat for
 * $hung_after seconds is hung and must be killed. A healthy worker on a slot
 * above $wanted is surplus. Every slot from 1 to $wanted that no healthy
 * worker holds is launched, so a slot is never launched twice and a launch
 * never reuses the slot of a worker that is still running. Pure.
 *
 * @param array<int, array<string, mixed>> $procs      The thold child rows from the processes table.
 * @param int|string|false|null            $wanted     The configured number of worker threads.
 * @param int                              $now        The current Unix time.
 * @param callable(int): bool              $is_running Whether a pid is still running.
 * @param int                              $hung_after Seconds without a heartbeat before a worker is hung.
 *
 * @return array{dead: array<int, array<string, mixed>>, hung: array<int, array<string, mixed>>, surplus: array<int, array<string, mixed>>, launch: array<int, int>}
 */
function thold_daemon_worker_plan(array $procs, int|string|false|null $wanted, int $now, callable $is_running, int $hung_after = 120): array {
	$wanted  = max(1, (int) $wanted);
	$plan    = ['dead' => [], 'hung' => [], 'surplus' => [], 'launch' => []];
	$healthy = [];

	foreach ($procs as $p) {
		$taskid = (int) $p['taskid'];

		if (!$is_running((int) $p['pid'])) {
			$plan['dead'][] = $p;
		} elseif ((int) strtotime((string) $p['last_update']) + $hung_after < $now) {
			$plan['hung'][] = $p;
		} elseif ($taskid > $wanted || isset($healthy[$taskid])) {
			$plan['surplus'][] = $p;
		} else {
			$healthy[$taskid] = true;
		}
	}

	for ($thread = 1; $thread <= $wanted; $thread++) {
		if (!isset($healthy[$thread])) {
			$plan['launch'][] = $thread;
		}
	}

	return $plan;
}

/**
 * Whether a daemon worker's pid is running. Without the posix functions
 * nothing can be shown to have exited, so the worker counts as running.
 *
 * @param int           $pid    The worker's process id.
 * @param callable|null $exists Reports whether a function exists; tests pass a
 *                              stand-in to take each branch. Defaults to function_exists().
 *
 * @return bool
 */
function thold_daemon_worker_running(int $pid, ?callable $exists = null): bool {
	$exists ??= 'function_exists';

	if ($exists('posix_getpgid')) {
		return posix_getpgid($pid) !== false;
	}

	if ($exists('posix_kill')) {
		return posix_kill($pid, 0) || posix_get_last_error() === 1;
	}

	return true;
}

/**
 * Build one pure poller batching result for sample or status-only updates.
 *
 * @param array<string,mixed>   $thold_data
 * @param array<string,mixed>   $item
 * @param mixed                 $currentval
 * @param float|int|string|null $currenttime
 *
 * @return array{sample_row:array{id:int,tcheck:int,lastread:mixed,lasttime:mixed,oldvalue:mixed}|null,status_row:array{id:int,tcheck:int,lastread:mixed}|null}
 */
function thold_polling_sample_row(array $thold_data, array $item, mixed $currentval, float|int|string|null $currenttime): array {
	$id     = (int) ($thold_data['id'] ?? 0);
	$tcheck = 1;

	if ($id <= 0) {
		return ['sample_row' => null, 'status_row' => null];
	}

	$sample = thold_sample_persistence($thold_data, $item, $currenttime);

	if (!thold_sample_clock_moved_backward($thold_data, $item, $currenttime)) {
		thold_log_unavailable_transition($thold_data, $currentval);
	}

	if ($sample['lasttime'] <= 0) {
		return [
			'sample_row' => null,
			'status_row' => ['id' => $id, 'tcheck' => $tcheck, 'lastread' => $currentval],
		];
	}

	return [
		'sample_row' => [
			'id'       => $id,
			'tcheck'   => $tcheck,
			'lastread' => $currentval,
			'lasttime' => $sample['lasttime'],
			'oldvalue' => $sample['oldvalue'],
		],
		'status_row' => null,
	];
}

/**
 * Remove rows deleted during polling after either update batch ran.
 *
 * @param bool $has_updates
 *
 * @return void
 */
function thold_polling_cleanup(bool $has_updates): void {
	if (!$has_updates) {
		return;
	}

	db_execute_prepared('DELETE FROM thold_data WHERE local_data_id = 0');

	if (db_affected_rows() > 0) {
		set_config_option('time_last_change_thold', time());
	}
}

/**
 * thold_get_currentval - resolves a threshold's current sample value from this cycle's reindexed
 * poller output, applying the correct COUNTER/DERIVE/ABSOLUTE/GAUGE rate calculation (including
 * counter-wrap handling and interface-speed-derived maximums) based on the elapsed step since the
 * last usable sample.
 *
 * @param array &$thold_data The threshold's data-source row (lasttime/oldvalue/rrd_* fields).
 * @param array &$rrd_reindexed local_data_id => (rrd field name => value) map for this poll cycle.
 * @param array &$rrd_time_reindexed local_data_id => sample Unix timestamp map for this poll cycle.
 * @param array|null &$item Set to the current cycle's field-name => value data for this data source.
 * @param float|int|string|null &$currenttime Set to the current cycle's sample timestamp for this data source.
 *
 * @return float|int|string The resolved current value, or an empty string when no usable sample exists.
 */
function thold_get_currentval(array &$thold_data, array &$rrd_reindexed, array &$rrd_time_reindexed, ?array &$item, float|int|string|null &$currenttime): float|int|string {
	// adjust the polling interval by the last read, if applicable
	$currenttime = $rrd_time_reindexed[$thold_data['local_data_id']] ?? null;
	$poller_interval = read_config_option('poller_interval');

	if (!is_numeric($poller_interval) || $poller_interval <= 0) {
		$poller_interval = 300;
	}

	if ($thold_data['lasttime'] > 0) {
		if (is_numeric($currenttime)) {
			$step = $currenttime - $thold_data['lasttime'];
		} else {
			$step = $thold_data['rrd_step'];
		}
	} else {
		$step = $thold_data['rrd_step'];
	}

	$elapsed_step = $step;

	if (!is_numeric($step) || $step <= 0) {
		$step = $poller_interval;
	}

	$rrd_step = is_numeric($thold_data['rrd_step']) && $thold_data['rrd_step'] > 0
		? (float) $thold_data['rrd_step']
		: 0.0;
	$sample_interval        = max($rrd_step, (float) $poller_interval);
	// Use a two-cycle floor so normal scheduler jitter does not discard the
	// only usable pair even when an RRD heartbeat is tighter than poll cadence.
	$rrd_heartbeat          = is_numeric($thold_data['rrd_heartbeat'] ?? null) && $thold_data['rrd_heartbeat'] > 0
		? max((float) $thold_data['rrd_heartbeat'], 2 * $sample_interval)
		: 2 * $sample_interval;
	$previous_sample_usable = $thold_data['lasttime'] > 0
		&& is_numeric($elapsed_step)
		&& $elapsed_step > 0
		&& $elapsed_step <= $rrd_heartbeat;

	if ($thold_data['lasttime'] > 0 && is_numeric($elapsed_step) && $elapsed_step > $rrd_heartbeat && function_exists('thold_debug')) {
		thold_debug(sprintf(
			'Threshold sample gap of %s seconds exceeds the effective heartbeat of %s seconds.',
			$elapsed_step,
			$rrd_heartbeat
		), 'thold');
	}

	$currentval = '';

	if (isset($rrd_reindexed[$thold_data['local_data_id']])) {
		$item = $rrd_reindexed[$thold_data['local_data_id']];

		if (isset($item[$thold_data['name']]) && is_numeric($item[$thold_data['name']])) {
			switch ($thold_data['data_source_type_id']) {
				case 2:	// COUNTER
					// A previous reading of zero is a real reading, not a missing one.
					if ($previous_sample_usable && is_numeric($thold_data['oldvalue']) && $thold_data['oldvalue'] !== '') {
						if ($item[$thold_data['name']] >= $thold_data['oldvalue']) {
							// Everything is Normal
							$currentval = $item[$thold_data['name']] - $thold_data['oldvalue'];
						} else {
							// Possible overflow, see if its 32bit or 64bit
							$currentval = thold_counter_wrap_delta($thold_data['oldvalue'], $item[$thold_data['name']]);
						}

						if (strpos((string) $thold_data['rrd_maximum'], '|query_') !== false) {
							$data_local = db_fetch_row_prepared('SELECT *
								FROM data_local
								WHERE id = ?',
								[$thold_data['local_data_id']]);

							if ($thold_data['rrd_maximum'] == '|query_ifSpeed|' || $thold_data['rrd_maximum'] == '|query_ifHighSpeed|') {
								$highSpeed = db_fetch_cell_prepared("SELECT field_value
									FROM host_snmp_cache
									WHERE host_id = ?
									AND snmp_query_id = ?
									AND snmp_index = ?
									AND field_name = 'ifHighSpeed'",
									[$data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index']]);

								if (!empty($highSpeed)) {
									$thold_data['rrd_maximum'] = $highSpeed * 1000000;
								} else {
									$thold_data['rrd_maximum'] = substitute_snmp_query_data('|query_ifSpeed|', $data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index']);
								}
							} else {
								$thold_data['rrd_maximum'] = substitute_snmp_query_data($thold_data['rrd_maximum'], $data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index']);
							}
						}

						$maximum_value = $thold_data['rrd_maximum'] ?? '';
						$rrd_maximum   = is_numeric($maximum_value) ? (float) $maximum_value : 0.0;

						// assume counter reset if greater than max value
						if ($rrd_maximum > 0 && ($currentval / $step) > $rrd_maximum) {
							$currentval = $item[$thold_data['name']] / $step;
						} elseif ($rrd_maximum === 0.0 && $currentval > 4.25E+9 * max(1, $step / $sample_interval)) {
							$currentval = $item[$thold_data['name']] / $step;
						} else {
							$currentval = $currentval / $step;
						}
					} else {
						$currentval = '';
					}

					break;
				case 3:	// DERIVE
					if ($previous_sample_usable && is_numeric($thold_data['oldvalue'])) {
						$currentval = ($item[$thold_data['name']] - $thold_data['oldvalue']) / $step;
					} else {
						$currentval = '';
					}

					break;
				case 4:	// ABSOLUTE
					$currentval = ($thold_data['lasttime'] <= 0 || $previous_sample_usable)
						? $item[$thold_data['name']] / $step
						: '';

					break;
				case 1:	// GAUGE
				default:
					$currentval = $item[$thold_data['name']];

					break;
			}
		}
	}

	return $currentval;
}

/**
 * thold_rrd_path_is_safe - checks that a data source RRD path can be passed to rrdtool as a single argument.
 *
 * Directory spaces can be quoted. Quotes and control characters cannot be
 * passed through the line-based protocol, even in directory names.
 *
 * @param string $path The RRD file path, as stored for the data source.
 *
 * @return bool Whether the path is usable by the threshold RRD commands.
 */
function thold_rrd_path_is_safe(string $path): bool {
	$file = basename(str_replace('\\', '/', $path));

	return $file !== '' && !str_contains($file, ' ') && preg_match('/[\x00-\x1f\x7f\'"\x60]/', $path) !== 1;
}

/**
 * Quote a validated RRD path when a directory contains a space.
 *
 * @param string $path A path accepted by thold_rrd_path_is_safe().
 *
 * @return string The path as one RRDtool argument.
 */
function thold_rrd_path_argument(string $path): string {
	return str_contains($path, ' ') ? '"' . $path . '"' : $path;
}

/**
 * thold_rrd_last - fetches the last-updated timestamp recorded in a data source's RRD file.
 *
 * @param int|string $local_data_id The local data source id whose RRD file to check.
 *
 * @return string The RRD's last-update Unix timestamp, as returned by rrdtool.
 */
function thold_rrd_last(int|string $local_data_id): string {
	$rrdfile = trim(get_data_source_path($local_data_id, true));

	// An unusable path yields no timestamp, which callers already treat as 'not polled yet'.
	if (!thold_rrd_path_is_safe($rrdfile)) {
		return '';
	}

	$last_time_entry = @rrdtool_execute('last ' . thold_rrd_path_argument($rrdfile), false, RRDTOOL_OUTPUT_STDOUT);

	return trim($last_time_entry);
}

/**
 * get_current_value - fetches a data source's most recent RRD sample directly from its RRD file
 * (flushing Boost's pending output first, if enabled), optionally CDEF-transformed.
 *
 * @param int|string $local_data_id The local data source id to fetch a sample for.
 * @param string $data_template_rrd_id The RRD field name to read from the fetch result.
 * @param int|string $cdef Optional cdef id to transform the raw value through.
 * @param mixed $missing_value The value to return when no usable sample is found.
 *
 * @return mixed The most recent sample value (rounded to 4 decimals), or $missing_value when the
 *   data source, field, or a usable sample doesn't exist.
 */
function get_current_value(int|string $local_data_id, string $data_template_rrd_id, int|string $cdef = 0, mixed $missing_value = 0): mixed {
	// get the information to populate into the rrd files
	if (function_exists('boost_check_correct_enabled') && boost_check_correct_enabled()) {
		boost_process_poller_output($local_data_id);
	}

	$last_time_entry = thold_rrd_last($local_data_id);

	// This should fix and 'did you really mean month 899 errors', this is because your RRD has not polled yet.
	// A missing or unreadable RRD makes rrdtool print nothing, which is not a timestamp either.
	if (!is_numeric($last_time_entry) || $last_time_entry == -1) {
		$last_time_entry = time();
	}

	$data_template_data = db_fetch_row_prepared('SELECT *
		FROM data_template_data
		WHERE local_data_id = ?',
		[$local_data_id]);

	$step = $data_template_data['rrd_step'];

	// Round down to the nearest 100
	$last_time_entry = (intval($last_time_entry / 100) * 100) - $step;
	$last_needed     = $last_time_entry + $step;

	$result = rrdtool_function_fetch($local_data_id, trim((string) $last_time_entry), trim((string) $last_needed));

	// Return Blank if the data source is not found (Newly created?)
	if (!isset($result['data_source_names'])) {
		return $missing_value;
	}

	// array_search() reports a miss as false. Testing for null let the miss
	// through, and $result['values'][false] then read index 0, so a lookup for
	// a data source that does not exist returned the first one's value.
	$idx = array_search($data_template_rrd_id, $result['data_source_names'], true);

	// Return Blank if the value was not found (Cache Cleared?)
	if ($idx === false || !isset($result['values'][$idx]) || !cacti_sizeof($result['values'][$idx])) {
		return $missing_value;
	}

	$value = array_values($result['values'][$idx])[0];

	if ($cdef > 0) {
		$value = thold_build_cdef($cdef, $value, $local_data_id, $data_template_rrd_id);
	}

	// A stored 'U'/'nan'/blank reading, or a fail-closed CDEF result, must stay missing rather than crash or coerce to zero.
	if (!is_numeric($value)) {
		return $missing_value;
	}

	return round($value, 4);
}
