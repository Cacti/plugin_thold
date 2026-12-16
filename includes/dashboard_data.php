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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The Threshold Dashboard's data: what the threshold cards show, per Site,
 * and the snapshot of it the main thold run keeps.
 *
 * thold_dash_build() works out, per Site (0 being No Site), the threshold
 * states, types, templates and devices, the breached, acknowledgment and
 * noisiest threshold lists, and the log totals and trend of the timespan.
 * thold_dash_merge() adds the Sites of a scope together, so every card
 * renders from one structure whether it was read live or from the snapshot.
 *
 * The snapshot (plugin_thold_dashboard_cache) is built for all thresholds,
 * without permissions, for the last day. It is used only when that is what
 * the viewer would get live: a web user who sees every graph, looking at the
 * last day. Everyone else, every other timespan, Intropage panels and a card
 * refresh get live data; a refresh by a user who sees every graph also
 * rebuilds the snapshot.
 */

/**
 * The longest list a Site keeps of the breached and acknowledgment cards.
 */
const THOLD_DASH_LIST_ROWS = 100;

/**
 * The longest list a Site keeps of the noisiest thresholds.
 */
const THOLD_DASH_OFFENDER_ROWS = 25;

/**
 * The name the snapshot is kept under in plugin_thold_dashboard_cache.
 */
const THOLD_DASH_SNAPSHOT = 'snapshot';

// Bump when a dataset's shape changes, so an older snapshot is rebuilt rather than read
const THOLD_DASH_SNAPSHOT_VERSION = 2;

/**
 * Whether the current request reads live data: a card refresh does.
 *
 * @param bool|null $live Read live from now on (true) or not (false).
 *
 * @return bool
 */
function thold_dash_live(?bool $live = null): bool {
	static $current = false;

	if ($live !== null) {
		$current = $live;
	}

	return $current;
}

/**
 * The Site bucket of a threshold (over alias 'h'): its device's Site, or 0
 * for No Site, which also covers devices whose Site was deleted.
 *
 * @return string
 */
function thold_dash_bucket_sql(): string {
	return 'IF(' . thold_dash_no_site_sql() . ', 0, h.site_id)';
}

/**
 * The thresholds of a Site scope with the columns the cards need, each with
 * its dashboard state and Site bucket.
 *
 * @param int[] $sites        The Site scope.
 * @param bool  $unrestricted Every threshold, ignoring graph permissions (the snapshot).
 *
 * @return array<int, array> Keyed by threshold id.
 */
function thold_dash_thresholds(array $sites, bool $unrestricted = false): array {
	[$where, $params] = thold_dash_where($sites, '', [], $unrestricted);

	// The Thresholds tab's own severity and Recovered rules, so a tile's count matches the list it opens
	$rows = db_fetch_assoc_prepared('SELECT td.id, td.name, td.name_cache, td.host_id, td.local_graph_id,
		td.thold_template_id, td.thold_type, td.acknowledgment, td.lastread,
		UNIX_TIMESTAMP(td.lastchanged) AS lastchanged_ts,
		' . thold_severity_sql() . ' AS severity,
		' . thold_recent_restoral_sql() . ' AS recovered,
		' . thold_dash_bucket_sql() . ' AS bucket,
		IFNULL(tt.name, "") AS template_name, IFNULL(h.description, "") AS hdescription,
		IFNULL(h.disabled, "") AS hdisabled, IFNULL(h.status, 0) AS hstatus, IFNULL(h.site_id, 0) AS site_id
		FROM ' . thold_dash_from() . '
		' . $where,
		$params);

	$thresholds = [];

	foreach ((is_array($rows) ? $rows : []) as $row) {
		$row['state'] = thold_dash_threshold_state($row);

		$thresholds[(int) $row['id']] = $row;
	}

	return $thresholds;
}

/**
 * The log event totals of every Site bucket of a scope between two times.
 *
 * @param int[] $sites        The Site scope.
 * @param bool  $unrestricted Ignore graph permissions.
 * @param int   $begin        The start (unix time).
 * @param int   $end          The end (unix time).
 *
 * @return array<int, array<string, int>> Keyed by Site bucket.
 */
function thold_dash_log_totals(array $sites, bool $unrestricted, int $begin, int $end): array {
	[$where, $params] = thold_dash_where($sites, 'tl.type != 99 AND tl.time BETWEEN ? AND ?', [$begin, $end], $unrestricted);

	$rows = db_fetch_assoc_prepared('SELECT ' . thold_dash_bucket_sql() . ' AS bucket, ' . thold_dash_event_sums() . '
		FROM plugin_thold_log AS tl
		INNER JOIN ' . thold_dash_from() . '
		ON td.id = tl.threshold_id
		' . $where . '
		GROUP BY bucket',
		$params);

	$totals = [];

	foreach ((is_array($rows) ? $rows : []) as $row) {
		$totals[(int) $row['bucket']] = thold_dash_totals($row);
	}

	return $totals;
}

/**
 * The event totals of a row of thold_dash_event_sums() columns.
 *
 * @param array $row The row (missing columns count as 0).
 *
 * @return array{alerts: int, warnings: int, realerts: int, rewarnings: int, downgrades: int, restorals: int, breaches: int}
 */
function thold_dash_totals(array $row): array {
	$totals = [];

	foreach (['alerts', 'warnings', 'realerts', 'rewarnings', 'downgrades', 'restorals'] as $column) {
		$totals[$column] = (int) ($row[$column] ?? 0);
	}

	$totals['breaches'] = $totals['alerts'] + $totals['warnings'];

	return $totals;
}

/**
 * An empty card dataset for one Site, or for a scope before Sites are added.
 *
 * @param int  $slots    The trend buckets of the timespan.
 * @param bool $previous Whether the previous period is covered by the log.
 *
 * @return array
 */
function thold_dash_empty_data(int $slots, bool $previous): array {
	return [
		'states'          => array_fill_keys(array_keys(thold_dash_states()), 0),
		'types'           => array_fill_keys(array_keys(thold_dash_types()), ['total' => 0, 'breached' => 0]),
		'templates'       => [],
		'devices'         => [],
		'breached'        => [],
		'breached_total'  => 0,
		'ack'             => [],
		'ack_total'       => 0,
		'offenders'       => [],
		'offenders_total' => 0,
		'totals'          => thold_dash_totals([]),
		'previous'        => $previous ? thold_dash_totals([]) : null,
		'series'          => array_fill_keys(['alerts', 'warnings', 'restorals', 'breaches'], array_fill(0, $slots, 0)),
	];
}

/**
 * When each threshold awaiting an acknowledgment started to: its first new
 * alert or warning after its last acknowledgment. With persistent
 * acknowledgment a threshold keeps awaiting one through a restoral, which
 * resets lastchanged, so that cannot be used; with reset acknowledgment a
 * restoral clears it without writing an acknowledgment, so a restoral ends
 * the previous wait too.
 *
 * @param int[] $sites        The Site scope.
 * @param bool  $unrestricted Ignore graph permissions.
 *
 * @return array<int, int> Unix times keyed by threshold id; a threshold whose
 *                         breach the log no longer holds is left out.
 */
function thold_dash_ack_since(array $sites, bool $unrestricted): array {
	[$where, $params] = thold_dash_where($sites, 'td.acknowledgment = "on" AND tl.type != 99 AND tl.status IN (3, 4) AND tl.time > IFNULL(ak.acked, 0)', [], $unrestricted);

	$rows = db_fetch_assoc_prepared('SELECT tl.threshold_id AS id, MIN(tl.time) AS since
		FROM plugin_thold_log AS tl
		INNER JOIN ' . thold_dash_from() . '
		ON td.id = tl.threshold_id
		LEFT JOIN (
			SELECT a.threshold_id, MAX(a.time) AS acked
			FROM plugin_thold_log AS a
			INNER JOIN thold_data AS ad
			ON ad.id = a.threshold_id
			AND ad.acknowledgment = "on"
			WHERE a.type = 99
			OR (ad.reset_ack = "on" AND a.status IN (0, 5))
			GROUP BY a.threshold_id
		) AS ak
		ON ak.threshold_id = tl.threshold_id
		' . $where . '
		GROUP BY tl.threshold_id',
		$params);

	return array_map('intval', array_column(is_array($rows) ? $rows : [], 'since', 'id'));
}

/**
 * Work out the card datasets of a Site scope for the current timespan, one
 * per Site bucket.
 *
 * @param int[] $sites        The Site scope; empty for all Sites.
 * @param bool  $unrestricted Every threshold, ignoring graph permissions (the snapshot).
 *
 * @return array<int, array> Keyed by Site bucket (0 for No Site).
 */
function thold_dash_build(array $sites, bool $unrestricted = false): array {
	$window   = thold_dash_window();
	$slots    = thold_dash_bucket_count($window);
	$seconds  = thold_dash_bucket_seconds($window);
	$length   = $window['end'] - $window['begin'];
	$days     = thold_dash_retention();
	$previous = $days === 0 || $window['begin'] - $length >= time() - $days * 86400;
	$data     = [];

	$bucket = function (int $id) use (&$data, $slots, $previous): void {
		if (!isset($data[$id])) {
			$data[$id] = thold_dash_empty_data($slots, $previous);
		}
	};

	// The new breaches of each threshold in the timespan, for the template, device and noisiest cards
	[$where, $params] = thold_dash_where($sites, 'tl.type != 99 AND tl.status IN (3, 4) AND tl.time BETWEEN ? AND ?', [$window['begin'], $window['end']], $unrestricted);

	$rows   = db_fetch_assoc_prepared('SELECT tl.threshold_id AS id, COUNT(*) AS events, MAX(tl.time) AS last
		FROM plugin_thold_log AS tl
		INNER JOIN ' . thold_dash_from() . '
		ON td.id = tl.threshold_id
		' . $where . '
		GROUP BY tl.threshold_id',
		$params);
	$events = array_column(is_array($rows) ? $rows : [], null, 'id');
	$rows   = thold_dash_thresholds($sites, $unrestricted);

	// The log is only searched when some threshold awaits an acknowledgment
	$acked = in_array('on', array_column($rows, 'acknowledgment'), true) ? thold_dash_ack_since($sites, $unrestricted) : [];

	foreach ($rows as $id => $row) {
		$site   = (int) $row['bucket'];
		$breach = thold_dash_is_breach($row['state']);
		$count  = (int) ($events[$id]['events'] ?? 0);
		$type   = array_key_exists((int) $row['thold_type'], thold_dash_types()) ? (int) $row['thold_type'] : 0;
		$entry  = array_intersect_key($row, array_flip(['id', 'name', 'name_cache', 'local_graph_id', 'hdescription', 'lastread', 'state']));

		$bucket($site);

		$data[$site]['states'][$row['state']]++;
		$data[$site]['types'][$type]['total']++;
		$data[$site]['types'][$type]['breached'] += $breach ? 1 : 0;

		$template = (int) $row['thold_template_id'];

		$data[$site]['templates'][$template] ??= [
			'name'     => $template === 0 ? __('No Template', 'thold') : ($row['template_name'] !== '' ? $row['template_name'] : __('Template %d', $template, 'thold')),
			'total'    => 0,
			'breached' => 0,
			'alerting' => 0,
			'events'   => 0,
		];

		$data[$site]['templates'][$template]['total']++;
		$data[$site]['templates'][$template]['breached'] += $breach ? 1 : 0;
		$data[$site]['templates'][$template]['alerting'] += in_array($row['state'], ['alert', 'baseline'], true) ? 1 : 0;
		$data[$site]['templates'][$template]['events']   += $count;

		$host = (int) $row['host_id'];

		$data[$site]['devices'][$host] ??= ['name' => $row['hdescription'], 'total' => 0, 'breached' => 0, 'events' => 0];

		$data[$site]['devices'][$host]['total']++;
		$data[$site]['devices'][$host]['breached'] += $breach ? 1 : 0;
		$data[$site]['devices'][$host]['events']   += $count;

		if ($breach) {
			// A Notice has not reached its trigger, so lastchanged still holds the previous transition
			$data[$site]['breached'][] = $entry + ['since' => $row['state'] === 'notice' ? 0 : (int) $row['lastchanged_ts']];
			$data[$site]['breached_total']++;
		}

		// The Thresholds tab's Ack Required list holds only thresholds of devices that are up
		if ($row['acknowledgment'] === 'on' && $row['state'] !== 'nodevice') {
			$data[$site]['ack'][] = $entry + ['since' => $acked[$id] ?? 0];
			$data[$site]['ack_total']++;
		}

		if ($count > 0) {
			$data[$site]['offenders'][] = $entry + ['events' => $count, 'last' => (int) $events[$id]['last']];
			$data[$site]['offenders_total']++;
		}
	}

	foreach (thold_dash_log_totals($sites, $unrestricted, $window['begin'], $window['end']) as $site => $totals) {
		$bucket($site);

		$data[$site]['totals'] = $totals;
	}

	if ($previous) {
		foreach (thold_dash_log_totals($sites, $unrestricted, $window['begin'] - $length, $window['begin'] - 1) as $site => $totals) {
			$bucket($site);

			$data[$site]['previous'] = $totals;
		}
	}

	[$where, $params] = thold_dash_where($sites, 'tl.type != 99 AND tl.time BETWEEN ? AND ?', [$window['begin'], $window['end']], $unrestricted);

	$rows = db_fetch_assoc_prepared('SELECT ' . thold_dash_bucket_sql() . ' AS bucket, FLOOR((tl.time - ?) / ?) AS slot, ' . thold_dash_event_sums() . '
		FROM plugin_thold_log AS tl
		INNER JOIN ' . thold_dash_from() . '
		ON td.id = tl.threshold_id
		' . $where . '
		GROUP BY bucket, slot',
		array_merge([$window['begin'], $seconds], $params));

	foreach ((is_array($rows) ? $rows : []) as $row) {
		$site = (int) $row['bucket'];
		$slot = min($slots - 1, max(0, (int) $row['slot']));

		$bucket($site);

		$data[$site]['series']['alerts'][$slot]    += (int) $row['alerts'] + (int) $row['realerts'];
		$data[$site]['series']['warnings'][$slot]  += (int) $row['warnings'] + (int) $row['rewarnings'] + (int) $row['downgrades'];
		$data[$site]['series']['restorals'][$slot] += (int) $row['restorals'];
		$data[$site]['series']['breaches'][$slot]  += (int) $row['alerts'] + (int) $row['warnings'];
	}

	foreach ($data as $site => $dataset) {
		$data[$site] = thold_dash_sort_lists($dataset);
	}

	return $data;
}

/**
 * Sort a dataset's lists as their cards show them and keep their longest
 * shown length: breached alerts first, then the longest in their state;
 * acknowledgments oldest first; the noisiest thresholds by breaches.
 *
 * @param array $data A dataset.
 *
 * @return array
 */
function thold_dash_sort_lists(array $data): array {
	$rank = ['alert' => 0, 'baseline' => 1, 'warning' => 2, 'notice' => 3];

	usort($data['breached'], function ($a, $b) use ($rank) {
		return [$rank[$a['state']] ?? 4, (int) $a['since'], (int) $a['id']] <=> [$rank[$b['state']] ?? 4, (int) $b['since'], (int) $b['id']];
	});

	usort($data['ack'], function ($a, $b) {
		// An unknown start (0) is older than the log goes back, so it sorts first
		return [(int) $a['since'], (int) $a['id']] <=> [(int) $b['since'], (int) $b['id']];
	});

	usort($data['offenders'], function ($a, $b) {
		return [$b['events'], $b['last'], (int) $a['id']] <=> [$a['events'], $a['last'], (int) $b['id']];
	});

	$data['breached']  = array_slice($data['breached'], 0, THOLD_DASH_LIST_ROWS);
	$data['ack']       = array_slice($data['ack'], 0, THOLD_DASH_LIST_ROWS);
	$data['offenders'] = array_slice($data['offenders'], 0, THOLD_DASH_OFFENDER_ROWS);

	return $data;
}

/**
 * Add the Site datasets of a scope together.
 *
 * @param array<int, array> $buckets  The datasets, keyed by Site bucket.
 * @param int[]             $sites    The Site scope; empty for every bucket.
 * @param int               $slots    The trend buckets of the timespan.
 * @param bool              $previous Whether the previous period is covered by the log.
 *
 * @return array The scope's dataset.
 */
function thold_dash_merge(array $buckets, array $sites, int $slots, bool $previous): array {
	$scope = thold_dash_empty_data($slots, $previous);

	foreach ($buckets as $site => $data) {
		if (cacti_sizeof($sites) && !in_array((int) $site, $sites, true)) {
			continue;
		}

		foreach ($data['states'] as $state => $count) {
			$scope['states'][$state] = ($scope['states'][$state] ?? 0) + (int) $count;
		}

		foreach ($data['types'] as $type => $count) {
			$scope['types'][$type]['total']    += (int) $count['total'];
			$scope['types'][$type]['breached'] += (int) $count['breached'];
		}

		foreach ($data['templates'] as $id => $template) {
			if (!isset($scope['templates'][$id])) {
				$scope['templates'][$id] = $template;
			} else {
				foreach (['total', 'breached', 'alerting', 'events'] as $column) {
					$scope['templates'][$id][$column] += (int) $template[$column];
				}
			}
		}

		// A device belongs to one Site
		$scope['devices'] += $data['devices'];

		foreach (['breached', 'ack', 'offenders'] as $list) {
			$scope[$list] = array_merge($scope[$list], $data[$list]);
		}

		$scope['breached_total']  += (int) $data['breached_total'];
		$scope['ack_total']       += (int) $data['ack_total'];
		$scope['offenders_total'] += (int) $data['offenders_total'];

		foreach ($data['totals'] as $column => $count) {
			$scope['totals'][$column] += (int) $count;
		}

		if ($scope['previous'] !== null && is_array($data['previous'])) {
			foreach ($data['previous'] as $column => $count) {
				$scope['previous'][$column] += (int) $count;
			}
		}

		foreach ($data['series'] as $series => $counts) {
			foreach (array_slice(array_values($counts), 0, $slots) as $slot => $count) {
				$scope['series'][$series][$slot] += (int) $count;
			}
		}
	}

	return thold_dash_sort_lists($scope);
}

/**
 * The card dataset of a Site scope for the current request, read from the
 * snapshot when that is what the viewer would get live, otherwise worked out
 * now. Memoized per request for the current user.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array The dataset, with 'source' ('cache' or 'live') and 'taken' (unix time).
 */
function thold_dash_data(array $sites): array {
	static $cache = [];
	static $owner = null;

	// Intropage renders many users in one process: keep only the current user's entries.
	if ($owner !== thold_dash_user()) {
		$cache = [];
		$owner = thold_dash_user();
	}

	$window = thold_dash_window();
	$key    = implode(',', $sites) . '|' . $window['begin'] . '|' . $window['end'] . '|' . (thold_dash_live() ? 'live' : '');

	if (isset($cache[$key])) {
		return $cache[$key];
	}

	$slots    = thold_dash_bucket_count($window);
	$length   = $window['end'] - $window['begin'];
	$days     = thold_dash_retention();
	$previous = $days === 0 || $window['begin'] - $length >= time() - $days * 86400;
	$source   = 'live';
	$taken    = time();
	$buckets  = null;

	if (thold_dash_cache_eligible()) {
		$snapshot = thold_dash_live() ? null : thold_dash_cache_get();

		if ($snapshot !== null) {
			$buckets = $snapshot['buckets'];
			$source  = 'cache';
			$taken   = $snapshot['taken'];
		} elseif (thold_dash_cache_lock(true)) {
			// What this viewer sees is the whole snapshot, so it is rebuilt and kept for the next page
			try {
				$buckets = thold_dash_build([], true);

				thold_dash_cache_set($buckets, $taken);
			} finally {
				thold_dash_cache_lock(false);
			}
		}
	}

	$data = thold_dash_merge($buckets ?? thold_dash_build($sites), $sites, $slots, $previous);

	$cache[$key] = $data + ['source' => $source, 'taken' => $taken];

	return $cache[$key];
}

/**
 * Whether the snapshot answers the current request: a web page (Intropage
 * panels are rendered live per user) of the last day, viewed by a user whose
 * graph permissions hide nothing, so the unfiltered snapshot is exactly what
 * a live read would give.
 *
 * @return bool
 */
function thold_dash_cache_eligible(): bool {
	if (thold_dash_user() !== 0) {
		return false;
	}

	$window = thold_dash_window();

	if ($window['custom'] || $window['preset'] !== GT_LAST_DAY) {
		return false;
	}

	if ((int) read_config_option('auth_method') === 0) {
		return true;
	}

	// thold_allowed_sql_clauses() applies no graph policy for simple permissions
	return !empty($_SESSION['sess_user_id']) && get_simple_graph_perms((int) $_SESSION['sess_user_id']);
}

/**
 * How long the snapshot answers: three polling intervals, at least 15 minutes.
 *
 * @return int Seconds.
 */
function thold_dash_cache_max_age(): int {
	return max(900, 3 * (int) read_config_option('poller_interval'));
}

/**
 * Register the snapshot table with Cacti, which drops it on uninstall.
 *
 * @return void
 */
function thold_dash_cache_create(): void {
	$data              = [];
	$data['columns'][] = ['name' => 'name', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'data', 'type' => 'mediumtext', 'NULL' => false];
	$data['columns'][] = ['name' => 'last_update', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['primary']   = 'name';
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Threshold Dashboard data kept by the thold run';

	api_plugin_db_table_create('thold', 'plugin_thold_dashboard_cache', $data);
}

/**
 * The snapshot, while it is recent.
 *
 * @return array{taken: int, buckets: array}|null Null when there is none, or it is too old.
 */
function thold_dash_cache_get(): ?array {
	if (!db_table_exists('plugin_thold_dashboard_cache')) {
		return null;
	}

	$row = db_fetch_row_prepared('SELECT data, last_update
		FROM plugin_thold_dashboard_cache
		WHERE name = ?',
		[THOLD_DASH_SNAPSHOT]);

	if (!is_array($row) || !isset($row['data']) || (int) $row['last_update'] < time() - thold_dash_cache_max_age()) {
		return null;
	}

	$snapshot = json_decode((string) $row['data'], true);

	if (!is_array($snapshot) || ($snapshot['version'] ?? 0) !== THOLD_DASH_SNAPSHOT_VERSION || !is_array($snapshot['buckets'] ?? null)) {
		return null;
	}

	return ['taken' => (int) $row['last_update'], 'buckets' => $snapshot['buckets']];
}

/**
 * Keep the snapshot.
 *
 * @param array $buckets The datasets of every Site bucket.
 * @param int   $taken   When they were worked out.
 *
 * @return bool
 */
function thold_dash_cache_set(array $buckets, int $taken): bool {
	if (!db_table_exists('plugin_thold_dashboard_cache')) {
		thold_dash_cache_create();
	}

	return (bool) db_execute_prepared('REPLACE INTO plugin_thold_dashboard_cache
		(name, data, last_update)
		VALUES (?, ?, ?)',
		[THOLD_DASH_SNAPSHOT, (string) json_encode(['version' => THOLD_DASH_SNAPSHOT_VERSION, 'buckets' => $buckets]), $taken]);
}

/**
 * Take or release the lock that lets one request rebuild the snapshot while
 * concurrent ones, such as two viewers refreshing at once, read live. The
 * lock is a task in Cacti's process registry where that admits one holder
 * across a database cluster, and a named lock otherwise.
 *
 * @param bool $take Take the lock (true) or release it (false).
 *
 * @return bool Whether the lock was taken.
 */
function thold_dash_cache_lock(bool $take): bool {
	include_once(__DIR__ . '/functions.php');

	// Preserve existing lock names that fit. MySQL rejects
	// names longer than 64 characters, including the database prefix.
	$name = "CONCAT(DATABASE(), ':thold_dashboard_cache')";
	$lock = "IF(CHAR_LENGTH($name) > 64, SHA2($name, 256), $name)";

	if (!$take) {
		if (!empty($GLOBALS['thold_dash_cache_lease'])) {
			thold_task_unlock('dashboard_cache', 0);
		} else {
			db_fetch_cell("SELECT RELEASE_LOCK($lock)");
		}

		unset($GLOBALS['thold_dash_cache_lease']);

		return false;
	}

	$registered = thold_task_lock('dashboard_cache', 0, 0, 600);

	if ($registered !== null) {
		$GLOBALS['thold_dash_cache_lease'] = $registered;

		return $registered;
	}

	$GLOBALS['thold_dash_cache_lease'] = false;

	return (int) db_fetch_cell("SELECT GET_LOCK($lock, 0)") === 1;
}

/**
 * Rebuild the snapshot, for the thold run. It is skipped while nobody has
 * opened the dashboard for a day.
 *
 * @param bool $force Rebuild even when the dashboard is idle.
 *
 * @return bool Whether the snapshot was rebuilt.
 */
function thold_dash_cache_refresh(bool $force = false): bool {
	if (!$force && time() - (int) read_config_option('thold_dash_viewed', true) > 86400) {
		return false;
	}

	$now = time();

	// The Last Day the page shows, so a card reads the same figures from the snapshot as live
	thold_dash_window(thold_dash_preset_window(GT_LAST_DAY));

	if (!thold_dash_cache_lock(true)) {
		return false;
	}

	try {
		return thold_dash_cache_set(thold_dash_build([], true), $now);
	} finally {
		thold_dash_cache_lock(false);
	}
}

/**
 * Note that the dashboard was opened, at most once an hour, so the thold
 * run keeps its snapshot while it is in use.
 *
 * @return void
 */
function thold_dash_mark_viewed(): void {
	if (time() - (int) read_config_option('thold_dash_viewed') > 3600) {
		set_config_option('thold_dash_viewed', time());
	}
}
