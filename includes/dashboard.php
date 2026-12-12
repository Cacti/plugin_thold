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
 * The Threshold Dashboard (thold_graph.php?action=dashboard): status cards
 * built on the shared Card API. Every card is scoped to a multi-select Site
 * filter and to the thresholds the viewing user may see under Cacti's graph
 * permissions. Live cards read thold_data; timespan cards read
 * plugin_thold_log over Cacti's graph timespan. The same card bodies are
 * registered as Intropage panels (includes/intropage.php).
 */

include_once(__DIR__ . '/functions.php');
include_once(__DIR__ . '/dashboard_common.php');

/**
 * The user whose permissions scope the dashboard: the web session's user, or
 * the user an Intropage panel is being rendered for (set by
 * thold_intropage_update(), which runs in Intropage's poller without a
 * session).
 *
 * @param int|null $user_id Render for this user from now on; 0 clears it.
 *
 * @return int The user id, or 0 for the session user.
 */
function thold_dash_user(?int $user_id = null): int {
	static $render_user = 0;

	if ($user_id !== null) {
		$render_user = max(0, $user_id);
	}

	return $render_user;
}

/**
 * Whether a user holds the thold realm registered for a file, directly or
 * through a user group.
 *
 * @param string $file    A file of the realm (e.g. 'thold_graph.php').
 * @param int    $user_id The user; 0 checks the session user.
 *
 * @return bool
 */
function thold_dash_realm_allowed(string $file, int $user_id = 0): bool {
	$realm = (int) db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND FIND_IN_SET(?, file)',
		['thold', $file]);

	if ($realm <= 0) {
		return false;
	}

	// Plugin realms are stored in the auth tables offset by 100.
	return (bool) ($user_id > 0 ? is_realm_allowed($realm + 100, $user_id) : is_realm_allowed($realm + 100));
}

/**
 * Normalize a Site scope to a sorted list of unique site ids. Accepts an
 * array of ids or a comma separated list; -1 or an empty value means all
 * Sites (an empty list), 0 means devices without a Site, and pieces that are
 * not whole numbers are dropped.
 *
 * @param mixed $value The requested or remembered Site scope.
 *
 * @return int[] The site ids; empty for all Sites.
 */
function thold_dash_site_list(mixed $value): array {
	$pieces = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');
	$sites  = [];

	foreach ($pieces as $piece) {
		if (!is_scalar($piece) || !preg_match('/^\s*-?[0-9]+\s*$/', (string) $piece)) {
			continue;
		}

		$site = (int) $piece;

		if ($site === -1) {
			return [];
		}

		if ($site >= 0) {
			$sites[$site] = $site;
		}
	}

	sort($sites);

	return array_values($sites);
}

/**
 * The request/setting value of a Site scope: the comma separated site ids,
 * or -1 for all Sites.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function thold_dash_site_value(array $sites): string {
	return cacti_sizeof($sites) ? implode(',', $sites) : '-1';
}

/**
 * A comma separated list of $count prepared statement placeholders.
 *
 * @param int $count The number of placeholders.
 *
 * @return string
 */
function thold_dash_placeholders(int $count): string {
	return implode(', ', array_fill(0, max(1, $count), '?'));
}

/**
 * Drop the Sites of a scope that no longer exist, keeping 0 (no Site).
 *
 * @param int[] $sites The Site scope.
 *
 * @return int[]
 */
function thold_dash_known_sites(array $sites): array {
	$ids = array_values(array_filter($sites, function ($site) {
		return $site > 0;
	}));

	if (!cacti_sizeof($ids)) {
		return $sites;
	}

	$rows  = db_fetch_assoc_prepared('SELECT id
		FROM sites
		WHERE id IN (' . thold_dash_placeholders(cacti_sizeof($ids)) . ')',
		$ids);
	$known = array_map('intval', array_column(is_array($rows) ? $rows : [], 'id'));

	return array_values(array_filter($sites, function ($site) use ($known) {
		return $site === 0 || in_array($site, $known, true);
	}));
}

/**
 * Resolve the Sites the dashboard is scoped to. A 'site' request variable (a
 * comma separated list of site ids) wins and is remembered; otherwise the
 * remembered Sites are used.
 *
 * @return int[] The site ids (0 for devices without a Site); empty for all.
 */
function thold_dash_resolve_site(): array {
	if (isset_request_var('site')) {
		$sites = thold_dash_known_sites(thold_dash_site_list(get_filter_request_var('site', FILTER_VALIDATE_IS_NUMERIC_LIST)));
		$value = thold_dash_site_value($sites);

		if ((string) read_user_setting('thold_dash_site', '-1') !== $value) {
			set_user_setting('thold_dash_site', $value);
		}

		return $sites;
	}

	return thold_dash_known_sites(thold_dash_site_list(read_user_setting('thold_dash_site', '-1')));
}

/**
 * The host condition (over alias 'h') and bound values for a Site scope.
 * Site 0 matches thresholds whose device has no Site, including devices
 * whose Site was deleted.
 *
 * @param int[] $sites The site ids; empty for all Sites.
 *
 * @return array{0: string, 1: array} The condition ('' for all Sites) and its values.
 */
function thold_dash_site_clause(array $sites): array {
	if (!cacti_sizeof($sites)) {
		return ['', []];
	}

	$ids = array_values(array_filter($sites, function ($site) {
		return $site > 0;
	}));

	$clauses = [];

	if (cacti_sizeof($ids)) {
		$clauses[] = 'h.site_id IN (' . thold_dash_placeholders(cacti_sizeof($ids)) . ')';
	}

	if (in_array(0, $sites, true)) {
		$clauses[] = thold_dash_no_site_sql();
	}

	return ['(' . implode(' OR ', $clauses) . ')', $ids];
}

/**
 * The condition (over alias 'h') of No Site: thresholds without a device,
 * devices without a Site and devices whose Site was deleted.
 *
 * @return string
 */
function thold_dash_no_site_sql(): string {
	return '(h.id IS NULL OR NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id))';
}

/**
 * The WHERE clause and bound values limiting thold_data (alias td, joined as
 * in thold_dash_from()) to a Site scope and to the thresholds the dashboard
 * user may see under Cacti's graph permissions.
 *
 * @param int[]  $sites  The Site scope.
 * @param string $extra  An additional condition, or ''.
 * @param array  $params The values bound by $extra.
 *
 * @return array{0: string, 1: array} The 'WHERE ...' clause and its values.
 */
function thold_dash_where(array $sites, string $extra = '', array $params = []): array {
	[$site_where, $site_params] = thold_dash_site_clause($sites);

	$where = implode(' AND ', array_filter([$site_where, $extra], 'strlen'));

	$clauses = thold_allowed_sql_clauses($where, '', '', thold_dash_user(), 0, array_merge($site_params, $params));

	if ($clauses === false) {
		return ['WHERE 1 = 0', []];
	}

	return [$clauses[0] !== '' ? $clauses[0] : 'WHERE 1 = 1', $clauses[3]];
}

/**
 * The joins every threshold query shares, matching get_allowed_thresholds()
 * so Cacti's graph permission policy applies unchanged.
 *
 * @return string
 */
function thold_dash_from(): string {
	return 'thold_data AS td
		INNER JOIN graph_local AS gl
		ON gl.id = td.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		LEFT JOIN thold_template AS tt
		ON tt.id = td.thold_template_id';
}

/**
 * The thresholds in a Site scope the dashboard user may see, with the columns
 * the cards and get_thold_severity() need. Memoized per user and Site scope.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<int, array> Keyed by threshold id.
 */
function thold_dash_thresholds(array $sites): array {
	static $cache = [];
	static $owner = null;

	// Intropage renders many users in one process: keep only the current user's entries.
	if ($owner !== thold_dash_user()) {
		$cache = [];
		$owner = thold_dash_user();
	}

	$key = thold_dash_user() . '|' . implode(',', $sites);

	if (!array_key_exists($key, $cache)) {
		[$where, $params] = thold_dash_where($sites);

		// The Thresholds tab's own severity and Recovered rules, so a tile's count matches the list it opens
		$rows = db_fetch_assoc_prepared('SELECT td.id, td.name, td.name_cache, td.host_id, td.local_graph_id,
			td.thold_template_id, td.thold_type, td.acknowledgment, td.lastread,
			UNIX_TIMESTAMP(td.lastchanged) AS lastchanged_ts,
			' . thold_severity_sql() . ' AS severity,
			' . thold_recent_restoral_sql() . ' AS recovered,
			IFNULL(tt.name, "") AS template_name, IFNULL(h.description, "") AS hdescription,
			IFNULL(h.disabled, "") AS hdisabled, IFNULL(h.status, 0) AS hstatus, IFNULL(h.site_id, 0) AS site_id
			FROM ' . thold_dash_from() . '
			' . $where,
			$params);

		$cache[$key] = [];

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$row['state'] = thold_dash_threshold_state($row);

			$cache[$key][(int) $row['id']] = $row;
		}
	}

	return $cache[$key];
}

/**
 * The display name of a threshold.
 *
 * @param array $row The threshold (name_cache, name, id).
 *
 * @return string
 */
function thold_dash_threshold_name(array $row): string {
	foreach (['name_cache', 'name'] as $column) {
		if (isset($row[$column]) && trim((string) $row[$column]) !== '') {
			return (string) $row[$column];
		}
	}

	return __('Threshold %d', (int) ($row['id'] ?? $row['threshold_id'] ?? 0), 'thold');
}

/**
 * The dashboard state of a threshold, from the Thresholds tab's own rules
 * (thold_severity_sql() and the Recovered window), so every state matches a
 * Status filter of that tab. That tab lists only thresholds whose device is
 * up, so the others form a state of their own.
 *
 * @param array $row The threshold (hstatus, severity, recovered).
 *
 * @return string A key of thold_dash_states().
 */
function thold_dash_threshold_state(array $row): string {
	if ((int) ($row['hstatus'] ?? 0) !== 3) {
		return 'nodevice';
	}

	switch ((int) ($row['severity'] ?? 5)) {
		case 1:
			return 'alert';
		case 2:
			return 'baseline';
		case 3:
			return 'warning';
		case 4:
			return 'notice';
		case 6:
			return 'ack';
		case 7:
			return 'disabled';
	}

	return empty($row['recovered']) ? 'ok' : 'recovered';
}

/**
 * The label, severity token and Thresholds tab Status filter of every
 * threshold state.
 *
 * @return array<string, array{label: string, severity: string, filter: int}>
 */
function thold_dash_states(): array {
	return [
		'alert'     => ['label' => __('Alert', 'thold'),          'severity' => 'down', 'filter' => 101],
		'baseline'  => ['label' => __('Baseline Alert', 'thold'), 'severity' => 'down', 'filter' => 102],
		'warning'   => ['label' => __('Warning', 'thold'),        'severity' => 'warn', 'filter' => 103],
		'notice'    => ['label' => __('Notice', 'thold'),         'severity' => 'warn', 'filter' => 104],
		'ack'       => ['label' => __('Ack Required', 'thold'),   'severity' => 'warn', 'filter' => 106],
		'recovered' => ['label' => __('Recovered', 'thold'),      'severity' => 'up',   'filter' => 108],
		'ok'        => ['label' => __('OK', 'thold'),             'severity' => 'up',   'filter' => 105],
		'disabled'  => ['label' => __('Disabled', 'thold'),       'severity' => 'none', 'filter' => 107],
		'nodevice'  => ['label' => __('Device Not Up', 'thold'),  'severity' => 'none', 'filter' => 0],
	];
}

/**
 * The Thresholds tab URL listing a Status filter in a Site scope, with every
 * other filter cleared. That tab filters one Site at a time, so a scope of
 * several Sites (or of No Site, which it cannot express) lists all Sites.
 *
 * @param int[] $sites   The Site scope.
 * @param int   $filter  The Status filter (e.g. 101 for Alert, 4 for Ack Required, -1 for all).
 * @param int   $host_id A device to list, or -1 for every device.
 *
 * @return string
 */
function thold_dash_list_url(array $sites, int $filter, int $host_id = -1): string {
	global $config;

	$site = (cacti_sizeof($sites) === 1 && $sites[0] > 0) ? $sites[0] : -1;

	return $config['url_path'] . 'plugins/thold/thold_graph.php?action=thold&state=' . $filter . '&site_id=' . $site
		. '&host_id=' . $host_id . '&thold_template_id=-1&data_template_id=-1&rfilter=&page=1';
}

/**
 * The URL a state tile opens: the Thresholds tab filtered to that state, or
 * the Device Status tab for thresholds whose device is not up.
 *
 * @param int[]  $sites The Site scope.
 * @param string $state A key of thold_dash_states().
 *
 * @return string
 */
function thold_dash_state_url(array $sites, string $state): string {
	if ($state === 'nodevice') {
		return thold_dash_hoststat_url($sites, -4);
	}

	return thold_dash_list_url($sites, thold_dash_states()[$state]['filter']);
}

/**
 * Whether a state is a breach: the value is past its limit now.
 *
 * @param string $state A thold_dash_threshold_state() value.
 *
 * @return bool
 */
function thold_dash_is_breach(string $state): bool {
	return in_array($state, ['alert', 'baseline', 'warning', 'notice'], true);
}

/**
 * The number of thresholds in each state for a Site scope.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<string, int> Every state of thold_dash_states(), plus 'total'.
 */
function thold_dash_state_counts(array $sites): array {
	$counts = array_fill_keys(array_keys(thold_dash_states()), 0);

	foreach (thold_dash_thresholds($sites) as $row) {
		$counts[$row['state']]++;
	}

	$counts['total'] = array_sum($counts);

	return $counts;
}

/**
 * The severity of a set of state counts: down when anything alerts, warn when
 * anything warns, breaches below its trigger or awaits acknowledgment, up when
 * something is monitored.
 *
 * @param array $counts State counts (see thold_dash_state_counts()).
 *
 * @return string
 */
function thold_dash_counts_severity(array $counts): string {
	if (($counts['alert'] ?? 0) + ($counts['baseline'] ?? 0) > 0) {
		return 'down';
	}

	if (($counts['warning'] ?? 0) + ($counts['notice'] ?? 0) + ($counts['ack'] ?? 0) > 0) {
		return 'warn';
	}

	return ($counts['ok'] ?? 0) + ($counts['recovered'] ?? 0) > 0 ? 'up' : '';
}

/**
 * The threshold types and their labels (thold_data.thold_type).
 *
 * @return array<int, string>
 */
function thold_dash_types(): array {
	return [
		0 => __('High / Low', 'thold'),
		1 => __('Baseline Deviation', 'thold'),
		2 => __('Time Based', 'thold'),
	];
}

/**
 * Resolve the timespan the log cards cover from Cacti's graph timespan
 * session (a preset or a custom From/To range), or set it.
 *
 * @param array|null $set A window to use from now on (Intropage panels have
 *                        no session timespan).
 *
 * @return array{begin: int, end: int, custom: bool, preset: int}
 */
function thold_dash_window(?array $set = null): array {
	static $window = null;

	if ($set !== null) {
		$window = $set;
	}

	if ($window !== null) {
		return $window;
	}

	// Reads Cacti's timespan session, which needs a running Cacti.
	// @codeCoverageIgnoreStart
	global $config;

	include($config['base_path'] . '/lib/timespan_settings.php');

	$end   = (int) ($_SESSION['sess_current_timespan_end_now'] ?? time());
	$begin = (int) ($_SESSION['sess_current_timespan_begin_now'] ?? ($end - 86400));

	$window = [
		'begin'  => min($begin, $end - 60),
		'end'    => $end,
		'custom' => (int) ($_SESSION['sess_current_timespan'] ?? -1) === 0,
		'preset' => (int) ($_SESSION['sess_current_timespan'] ?? GT_LAST_DAY),
	];

	return $window;
	// @codeCoverageIgnoreEnd
}

/**
 * The days thold keeps its log (thold_log_storage); 0 keeps it forever.
 *
 * @return int
 */
function thold_dash_retention(): int {
	$days = read_config_option('thold_log_storage');

	if ($days === '' || $days === false || $days === null) {
		return 31;
	}

	return max(0, (int) $days);
}

/**
 * The hint of a timespan card: what it measures over which timespan and,
 * when the timespan reaches back past the log retention, how far the log
 * goes.
 *
 * @param string $measure What the card measures.
 *
 * @return string
 */
function thold_dash_window_hint(string $measure): string {
	global $graph_timespans;

	$window = thold_dash_window();

	if ($window['custom'] || !isset($graph_timespans[$window['preset']])) {
		$span = __('%s to %s', date('Y-m-d H:i', $window['begin']), date('Y-m-d H:i', $window['end']), 'thold');
	} else {
		$span = $graph_timespans[$window['preset']];
	}

	$hint      = $measure . ' · ' . $span;
	$retention = thold_dash_retention();

	if ($retention > 0 && $window['begin'] < time() - $retention * 86400) {
		$hint .= ' · ' . __('the log is kept for %d days', $retention, 'thold');
	}

	return $hint;
}

/**
 * The hint of a card showing the current state.
 *
 * @param string $measure What the card measures.
 *
 * @return string
 */
function thold_dash_live_hint(string $measure): string {
	return $measure . ' · ' . __('now', 'thold');
}

/**
 * The number of trend buckets for a timespan: 24, or one per minute for a
 * timespan too short for that.
 *
 * @param array $window A thold_dash_window() value.
 *
 * @return int
 */
function thold_dash_bucket_count(array $window): int {
	return max(1, min(24, intdiv($window['end'] - $window['begin'], 60)));
}

/**
 * The width of one trend bucket, in seconds.
 *
 * @param array $window A thold_dash_window() value.
 *
 * @return int
 */
function thold_dash_bucket_seconds(array $window): int {
	return max(1, (int) ceil(($window['end'] - $window['begin']) / thold_dash_bucket_count($window)));
}

/**
 * The SQL summing the log rows of each event class, one row per transition:
 * alerts (4), re-alerts (2), warnings (3), re-warnings (8), alert to warning
 * (7) and restorals (0, 5). The Baseline and Time Based evaluators also log
 * a sample (1 alert, 6 warning) on every poll while breached; those are not
 * events and are left out (see thold_dash_sample_sql()). Acknowledgments are
 * logged with type 99 and excluded by the callers.
 *
 * @return string
 */
function thold_dash_event_sums(): string {
	return 'SUM(tl.status = 4) AS alerts,
		SUM(tl.status = 3) AS warnings,
		SUM(tl.status = 2) AS realerts,
		SUM(tl.status = 8) AS rewarnings,
		SUM(tl.status = 7) AS downgrades,
		SUM(tl.status IN (0, 5)) AS restorals';
}

/**
 * The condition leaving out the per-poll breach samples (statuses 1 and 6)
 * the Baseline and Time Based evaluators log while a threshold stays
 * breached, so they never count as new events.
 *
 * @return string
 */
function thold_dash_sample_sql(): string {
	return 'tl.status NOT IN (1, 6)';
}

/**
 * The event label and severity of a log row.
 *
 * @param int $status The log status (ST_*).
 * @param int $type   The log type (the threshold type, or 99 for an acknowledgment).
 *
 * @return array{0: string, 1: string}
 */
function thold_dash_event_label(int $status, int $type): array {
	if ($type === 99) {
		return [__('Acknowledged', 'thold'), 'none'];
	}

	switch ($status) {
		case 4:
			return [__('Alert', 'thold'), 'down'];
		case 2:
			return [__('Re-Alert', 'thold'), 'down'];
		case 3:
			return [__('Warning', 'thold'), 'warn'];
		case 8:
			return [__('Re-Warning', 'thold'), 'warn'];
		case 7:
			return [__('Alert to Warning', 'thold'), 'warn'];
	}

	return [__('Restored', 'thold'), 'up'];
}

/**
 * The log event totals of a Site scope between two times. Memoized.
 *
 * @param int[] $sites The Site scope.
 * @param int   $begin The start (unix time).
 * @param int   $end   The end (unix time).
 *
 * @return array{alerts: int, warnings: int, realerts: int, rewarnings: int, downgrades: int, restorals: int, breaches: int}
 */
function thold_dash_log_totals(array $sites, int $begin, int $end): array {
	static $cache = [];
	static $owner = null;

	// Intropage renders many users in one process: keep only the current user's entries.
	if ($owner !== thold_dash_user()) {
		$cache = [];
		$owner = thold_dash_user();
	}

	$key = thold_dash_user() . '|' . implode(',', $sites) . "|$begin|$end";

	if (!isset($cache[$key])) {
		[$where, $params] = thold_dash_where($sites, 'tl.type != 99 AND tl.time BETWEEN ? AND ?', [$begin, $end]);

		$row = db_fetch_row_prepared('SELECT ' . thold_dash_event_sums() . '
			FROM plugin_thold_log AS tl
			INNER JOIN ' . thold_dash_from() . '
			ON td.id = tl.threshold_id
			' . $where,
			$params);

		$totals = [];

		foreach (['alerts', 'warnings', 'realerts', 'rewarnings', 'downgrades', 'restorals'] as $column) {
			$totals[$column] = (int) ($row[$column] ?? 0);
		}

		$totals['breaches'] = $totals['alerts'] + $totals['warnings'];
		$cache[$key]        = $totals;
	}

	return $cache[$key];
}

/**
 * The log event classes of a Site scope per trend bucket of the timespan.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array{alerts: int[], warnings: int[], restorals: int[]} Counts, oldest bucket first.
 */
function thold_dash_log_series(array $sites): array {
	$window  = thold_dash_window();
	$count   = thold_dash_bucket_count($window);
	$seconds = thold_dash_bucket_seconds($window);
	$series  = ['alerts' => array_fill(0, $count, 0), 'warnings' => array_fill(0, $count, 0), 'restorals' => array_fill(0, $count, 0)];

	[$where, $params] = thold_dash_where($sites, 'tl.type != 99 AND tl.time BETWEEN ? AND ?', [$window['begin'], $window['end']]);

	$rows = db_fetch_assoc_prepared('SELECT FLOOR((tl.time - ?) / ?) AS bucket, ' . thold_dash_event_sums() . '
		FROM plugin_thold_log AS tl
		INNER JOIN ' . thold_dash_from() . '
		ON td.id = tl.threshold_id
		' . $where . '
		GROUP BY bucket',
		array_merge([$window['begin'], $seconds], $params));

	foreach ((is_array($rows) ? $rows : []) as $row) {
		$bucket = min($count - 1, max(0, (int) $row['bucket']));

		$series['alerts'][$bucket]    += (int) $row['alerts'] + (int) $row['realerts'];
		$series['warnings'][$bucket]  += (int) $row['warnings'] + (int) $row['rewarnings'] + (int) $row['downgrades'];
		$series['restorals'][$bucket] += (int) $row['restorals'];
	}

	return $series;
}

/**
 * The new breaches (alerts and warnings) of the timespan grouped by a column.
 *
 * @param int[]  $sites  The Site scope.
 * @param string $column The grouping column: 'td.thold_template_id', 'td.host_id' or 'tl.threshold_id'.
 *
 * @return array<int, array{events: int, last: int}> Keyed by the column's value.
 */
function thold_dash_breaches_by(array $sites, string $column): array {
	$window = thold_dash_window();

	[$where, $params] = thold_dash_where($sites, 'tl.type != 99 AND tl.status IN (3, 4) AND tl.time BETWEEN ? AND ?', [$window['begin'], $window['end']]);

	$rows = db_fetch_assoc_prepared('SELECT ' . $column . ' AS id, COUNT(*) AS events, MAX(tl.time) AS last
		FROM plugin_thold_log AS tl
		INNER JOIN ' . thold_dash_from() . '
		ON td.id = tl.threshold_id
		' . $where . '
		GROUP BY ' . $column,
		$params);

	$result = [];

	foreach ((is_array($rows) ? $rows : []) as $row) {
		$result[(int) $row['id']] = ['events' => (int) $row['events'], 'last' => (int) $row['last']];
	}

	return $result;
}

/**
 * The row budget of a card rendered for an Intropage panel: how many of a
 * table's rows to show, adding those left out to thold_dash_cut().
 *
 * @param int  $count The table's rows.
 * @param ?int $lines The panel's row limit; null for none.
 * @param int  $used  The rows the card uses before the table (its header included).
 *
 * @return int The rows to show (at least one).
 */
function thold_dash_take(int $count, ?int $lines, int $used): int {
	if ($lines === null || $count + $used <= $lines) {
		return $count;
	}

	// One row goes to the "+N more" line.
	$keep = max(1, $lines - $used - 1);

	thold_dash_cut($count - $keep);

	return $keep;
}

/**
 * Count, or reset, the rows a row-limited card render left out.
 *
 * @param int  $add   Rows to add to the count.
 * @param bool $reset Start a new count.
 *
 * @return int The rows left out so far.
 */
function thold_dash_cut(int $add = 0, bool $reset = false): int {
	static $cut = 0;

	if ($reset) {
		$cut = 0;
	}

	$cut += max(0, $add);

	return $cut;
}

/**
 * The view URL of a graph.
 *
 * @param int $local_graph_id The graph.
 *
 * @return string
 */
function thold_dash_graph_url(int $local_graph_id): string {
	global $config;

	return $config['url_path'] . 'graph.php?action=view&local_graph_id=' . $local_graph_id . '&rra_id=all';
}

/**
 * A threshold table cell: its name linked to its graph.
 *
 * @param array $row The threshold (name_cache, name, local_graph_id).
 *
 * @return string
 */
function thold_dash_threshold_td(array $row): string {
	$name = thold_dash_threshold_name($row);

	if (empty($row['local_graph_id'])) {
		return '<td class="tholdDashName" title="' . html_escape($name) . '">' . html_escape($name) . '</td>';
	}

	return '<td class="tholdDashName" title="' . html_escape($name) . '"><a class="linkEditMain" href="' . html_escape(thold_dash_graph_url((int) $row['local_graph_id'])) . '">' . html_escape($name) . '</a></td>';
}

/**
 * The Thresholds tab URL listing every threshold of a device, with the tab's
 * other remembered filters cleared.
 *
 * @param int[] $sites   The Site scope.
 * @param int   $host_id The device.
 *
 * @return string
 */
function thold_dash_device_url(array $sites, int $host_id): string {
	return thold_dash_list_url($sites, -1, $host_id);
}

/**
 * Every dashboard card in its default order: title, column span (out of 8)
 * and whether the card clips with a "show more" control.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function thold_dash_card_catalog(): array {
	return [
		'health'        => ['title' => __('Threshold Health', 'thold'),        'span' => 4, 'expandable' => false],
		'events'        => ['title' => __('Breach Events', 'thold'),           'span' => 4, 'expandable' => false],
		'breached'      => ['title' => __('Breached Thresholds', 'thold'),     'span' => 4, 'expandable' => true],
		'templates'     => ['title' => __('Breaches by Template', 'thold'),    'span' => 4, 'expandable' => true],
		'trend'         => ['title' => __('Alerts and Restorals', 'thold'),    'span' => 4, 'expandable' => false],
		'types'         => ['title' => __('Threshold Types', 'thold'),         'span' => 4, 'expandable' => false],
		'devices'       => ['title' => __('Top Devices', 'thold'),             'span' => 4, 'expandable' => true],
		'offenders'     => ['title' => __('Noisiest Thresholds', 'thold'),     'span' => 4, 'expandable' => true],
		'ack'           => ['title' => __('Awaiting Acknowledgment', 'thold'), 'span' => 4, 'expandable' => true],
		'device_status' => ['title' => __('Device Status', 'thold'),           'span' => 4, 'expandable' => false],
		'run_stats'     => ['title' => __('Run Statistics', 'thold'),          'span' => 4, 'expandable' => false],
		'notify'        => ['title' => __('Notification Queue', 'thold'),      'span' => 4, 'expandable' => false],
		'recent'        => ['title' => __('Recent Events', 'thold'),           'span' => 8, 'expandable' => true],
	];
}

/**
 * Whether a card is available to the dashboard user: Run Statistics needs
 * the Configure Thresholds realm and the Notification Queue the Manage
 * Notification realm, as their own pages do.
 *
 * @param string $key The card identifier.
 *
 * @return bool
 */
function thold_dash_card_available(string $key): bool {
	switch ($key) {
		case 'run_stats':
			return thold_dash_realm_allowed('thold.php', thold_dash_user());
		case 'notify':
			return db_table_exists('notification_queue') && thold_dash_realm_allowed('notify_queue.php', thold_dash_user());
	}

	return array_key_exists($key, thold_dash_card_catalog());
}

/**
 * The cards available to the dashboard user.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function thold_dash_card_meta(): array {
	static $cache = [];

	$user = thold_dash_user();

	if (!isset($cache[$user])) {
		$cache[$user] = [];

		foreach (thold_dash_card_catalog() as $key => $card) {
			if (thold_dash_card_available($key)) {
				$cache[$user][$key] = $card;
			}
		}
	}

	return $cache[$user];
}

/**
 * Threshold Health: a ring of the share of enabled thresholds within their
 * limits beside one tile per state.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function thold_dash_body_health(array $sites): string {
	$counts = thold_dash_state_counts($sites);

	if ($counts['total'] === 0) {
		return thold_dash_empty(__('No thresholds in this scope.', 'thold'));
	}

	$monitored = $counts['total'] - $counts['disabled'] - $counts['nodevice'];
	$breached  = $counts['alert'] + $counts['baseline'] + $counts['warning'] + $counts['notice'];
	$pct       = $monitored > 0 ? ($monitored - $breached) / $monitored * 100 : 0.0;
	$tiles     = [];

	foreach (thold_dash_states() as $state => $info) {
		// Recovered and Device Not Up appear only when they hold thresholds.
		if ($counts[$state] === 0 && in_array($state, ['recovered', 'nodevice'], true)) {
			continue;
		}

		$tiles[] = [
			'value'    => number_format_i18n($counts[$state], 0),
			'label'    => $info['label'],
			'severity' => $counts[$state] > 0 ? $info['severity'] : '',
			'href'     => thold_dash_state_url($sites, $state),
			'title'    => $state === 'nodevice' ? __('Thresholds on devices that are not up; the Thresholds tab does not list them', 'thold') : __('List these thresholds', 'thold'),
		];
	}

	return '<div class="tholdDashSplit">'
		. thold_dash_ring($pct, thold_dash_pct($monitored > 0 ? round($pct, 1) : null), __('within limits', 'thold'), thold_dash_counts_severity($counts))
		. thold_dash_tiles($tiles)
		. '</div>'
		. '<p class="tholdDashNote">' . __esc('%s thresholds, %s monitored', number_format_i18n($counts['total'], 0), number_format_i18n($monitored, 0), 'thold')
		. (cacti_sizeof($sites) > 1 || $sites === [0] ? ' · ' . __esc('the Thresholds tab filters a single Site, so the tiles list all Sites', 'thold') : '') . '</p>';
}

/**
 * Breach Events: the new breaches of the timespan with the change from the
 * previous period of the same length, a column per trend bucket and the
 * breakdown by event class.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function thold_dash_body_events(array $sites): string {
	$window = thold_dash_window();
	$totals = thold_dash_log_totals($sites, $window['begin'], $window['end']);
	$length = $window['end'] - $window['begin'];
	$delta  = null;

	$retention = thold_dash_retention();

	// The previous period counts only when the log still covers all of it.
	if ($retention === 0 || $window['begin'] - $length >= time() - $retention * 86400) {
		$delta = thold_dash_delta($totals['breaches'], thold_dash_log_totals($sites, $window['begin'] - $length, $window['begin'] - 1)['breaches']);
	}

	$series = thold_dash_log_series($sites);
	$counts = [];

	foreach (array_keys($series['alerts']) as $bucket) {
		$counts[] = $series['alerts'][$bucket] + $series['warnings'][$bucket];
	}

	return thold_dash_stat(number_format_i18n($totals['breaches'], 0), __('new alerts and warnings', 'thold'), $delta, false)
		. thold_dash_columns($counts, __('Alerts and warnings per interval', 'thold'), $totals['alerts'] > 0 ? 'down' : ($totals['warnings'] > 0 ? 'warn' : 'up'))
		. (thold_dash_stack([
			['count' => $totals['alerts'], 'severity' => 'down', 'label' => __('Alerts', 'thold')],
			['count' => $totals['realerts'], 'severity' => 'down', 'label' => __('Re-Alerts', 'thold')],
			['count' => $totals['warnings'] + $totals['downgrades'], 'severity' => 'warn', 'label' => __('Warnings', 'thold')],
			['count' => $totals['rewarnings'], 'severity' => 'warn', 'label' => __('Re-Warnings', 'thold')],
			['count' => $totals['restorals'], 'severity' => 'up', 'label' => __('Restorals', 'thold')],
		]) ?: thold_dash_empty(__('No threshold events in this timespan.', 'thold')));
}

/**
 * Breached Thresholds: the thresholds past their limits now, alerts first,
 * then the longest in that state.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function thold_dash_body_breached(array $sites, ?int $lines = null): string {
	$states = thold_dash_states();
	$rank   = ['alert' => 0, 'baseline' => 1, 'warning' => 2, 'notice' => 3];
	$rows   = array_values(array_filter(thold_dash_thresholds($sites), function ($row) {
		return thold_dash_is_breach($row['state']);
	}));

	if (!cacti_sizeof($rows)) {
		return thold_dash_empty(__('No threshold is breached.', 'thold'));
	}

	usort($rows, function ($a, $b) use ($rank) {
		return [$rank[$a['state']], (int) $a['lastchanged_ts']] <=> [$rank[$b['state']], (int) $b['lastchanged_ts']];
	});

	$now  = time();
	$html = '<table class="tholdDashTable"><thead><tr>'
		. thold_dash_th(__('Threshold', 'thold')) . thold_dash_th(__('Device', 'thold'))
		. thold_dash_th(__('Current', 'thold'), true) . thold_dash_th(__('For', 'thold'), true) . thold_dash_th(__('State', 'thold'))
		. '</tr></thead><tbody>';

	foreach (array_slice($rows, 0, thold_dash_take(cacti_sizeof($rows), $lines, 1)) as $row) {
		$since = (int) $row['lastchanged_ts'] > 0 ? $now - (int) $row['lastchanged_ts'] : null;

		$html .= '<tr>' . thold_dash_threshold_td($row)
			. '<td>' . html_escape($row['hdescription']) . '</td>'
			. thold_dash_num_td(is_numeric($row['lastread']) ? thold_format_number($row['lastread'], 2, 1000) : (string) $row['lastread'], $row['lastread'])
			. thold_dash_num_td(thold_dash_duration($since), $since)
			. '<td>' . thold_dash_pill($states[$row['state']]['label'], $states[$row['state']]['severity']) . '</td></tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Breaches by Template: per threshold template, the new breaches of the
 * timespan as ranked bars, then the thresholds, those breached now and the
 * breaches of each template.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function thold_dash_body_templates(array $sites, ?int $lines = null): string {
	$events    = thold_dash_breaches_by($sites, 'td.thold_template_id');
	$templates = [];

	foreach (thold_dash_thresholds($sites) as $row) {
		$id = (int) $row['thold_template_id'];

		if (!isset($templates[$id])) {
			$templates[$id] = [
				'name'     => $id === 0 ? __('No Template', 'thold') : ($row['template_name'] !== '' ? $row['template_name'] : __('Template %d', $id, 'thold')),
				'total'    => 0,
				'breached' => 0,
				'alerting' => 0,
				'events'   => $events[$id]['events'] ?? 0,
			];
		}

		$templates[$id]['total']++;

		if (thold_dash_is_breach($row['state'])) {
			$templates[$id]['breached']++;
		}

		if (in_array($row['state'], ['alert', 'baseline'], true)) {
			$templates[$id]['alerting']++;
		}
	}

	if (!cacti_sizeof($templates)) {
		return thold_dash_empty(__('No thresholds in this scope.', 'thold'));
	}

	uasort($templates, function ($a, $b) {
		return [$b['events'], $b['breached'], $a['name']] <=> [$a['events'], $a['breached'], $b['name']];
	});

	$bars = [];

	// In a panel the bars leave room for the table header, a row and the "+N more" line.
	$limit = $lines === null ? 5 : max(0, min(5, $lines - 3));

	foreach (array_slice($templates, 0, $limit) as $template) {
		if ($template['events'] > 0) {
			$bars[] = ['label' => $template['name'], 'value' => $template['events'], 'display' => number_format_i18n($template['events'], 0), 'severity' => $template['alerting'] > 0 ? 'down' : 'warn'];
		}
	}

	$used = $lines === null ? 1 : cacti_sizeof($bars) + 1;
	$html = cacti_sizeof($bars) ? thold_dash_distribution($bars) : '';

	$html .= '<table class="tholdDashTable"><thead><tr>'
		. thold_dash_th(__('Template', 'thold')) . thold_dash_th(__('Thresholds', 'thold'), true)
		. thold_dash_th(__('Breached Now', 'thold'), true) . thold_dash_th(__('Breaches', 'thold'), true)
		. '</tr></thead><tbody>';

	foreach (array_slice($templates, 0, thold_dash_take(cacti_sizeof($templates), $lines, $used)) as $template) {
		$html .= '<tr><td class="tholdDashName" title="' . html_escape($template['name']) . '">' . html_escape($template['name']) . '</td>'
			. thold_dash_num_td(number_format_i18n($template['total'], 0), $template['total'])
			. thold_dash_num_td(number_format_i18n($template['breached'], 0), $template['breached'])
			. thold_dash_num_td(number_format_i18n($template['events'], 0), $template['events']) . '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Alerts and Restorals: the alerts, warnings and restorals logged per trend
 * bucket of the timespan.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function thold_dash_body_trend(array $sites): string {
	$series = thold_dash_log_series($sites);

	if (array_sum($series['alerts']) + array_sum($series['warnings']) + array_sum($series['restorals']) === 0) {
		return thold_dash_empty(__('No threshold events in this timespan.', 'thold'));
	}

	return thold_dash_multiline([
		['values' => $series['alerts'], 'label' => __('Alerts', 'thold')],
		['values' => $series['warnings'], 'label' => __('Warnings', 'thold')],
		['values' => $series['restorals'], 'label' => __('Restorals', 'thold')],
	], __('Alerts, warnings and restorals per interval', 'thold'));
}

/**
 * Threshold Types: the thresholds of each type as a donut, then those
 * breached now per type.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function thold_dash_body_types(array $sites): string {
	$types  = thold_dash_types();
	$counts = array_fill_keys(array_keys($types), ['total' => 0, 'breached' => 0]);

	foreach (thold_dash_thresholds($sites) as $row) {
		$type = isset($types[(int) $row['thold_type']]) ? (int) $row['thold_type'] : 0;

		$counts[$type]['total']++;

		if (thold_dash_is_breach($row['state'])) {
			$counts[$type]['breached']++;
		}
	}

	$segments = [];
	$total    = 0;

	foreach ($types as $type => $label) {
		$segments[] = ['count' => $counts[$type]['total'], 'label' => $label];
		$total     += $counts[$type]['total'];
	}

	if ($total === 0) {
		return thold_dash_empty(__('No thresholds in this scope.', 'thold'));
	}

	$html = thold_dash_donut($segments, number_format_i18n($total, 0), __('thresholds', 'thold'))
		. '<table class="tholdDashTable"><thead><tr>'
		. thold_dash_th(__('Type', 'thold')) . thold_dash_th(__('Thresholds', 'thold'), true) . thold_dash_th(__('Breached Now', 'thold'), true)
		. '</tr></thead><tbody>';

	foreach ($types as $type => $label) {
		$html .= '<tr><td>' . html_escape($label) . '</td>'
			. thold_dash_num_td(number_format_i18n($counts[$type]['total'], 0), $counts[$type]['total'])
			. thold_dash_num_td(number_format_i18n($counts[$type]['breached'], 0), $counts[$type]['breached']) . '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Top Devices: the devices with breached thresholds now or breaches in the
 * timespan, most affected first.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function thold_dash_body_devices(array $sites, ?int $lines = null): string {
	$events  = thold_dash_breaches_by($sites, 'td.host_id');
	$devices = [];

	foreach (thold_dash_thresholds($sites) as $row) {
		$id = (int) $row['host_id'];

		if (!isset($devices[$id])) {
			$devices[$id] = ['name' => $row['hdescription'], 'total' => 0, 'breached' => 0, 'events' => $events[$id]['events'] ?? 0];
		}

		$devices[$id]['total']++;

		if (thold_dash_is_breach($row['state'])) {
			$devices[$id]['breached']++;
		}
	}

	$devices = array_filter($devices, function ($device) {
		return $device['breached'] > 0 || $device['events'] > 0;
	});

	if (!cacti_sizeof($devices)) {
		return thold_dash_empty(__('No device has breached a threshold in this timespan.', 'thold'));
	}

	uasort($devices, function ($a, $b) {
		return [$b['breached'], $b['events'], $a['name']] <=> [$a['breached'], $a['events'], $b['name']];
	});

	$html = '<table class="tholdDashTable"><thead><tr>'
		. thold_dash_th(__('Device', 'thold')) . thold_dash_th(__('Thresholds', 'thold'), true)
		. thold_dash_th(__('Breached Now', 'thold'), true) . thold_dash_th(__('Breaches', 'thold'), true)
		. '</tr></thead><tbody>';

	foreach (array_slice($devices, 0, thold_dash_take(cacti_sizeof($devices), $lines, 1), true) as $id => $device) {
		$name  = $device['name'] !== '' ? $device['name'] : __('Device %d', $id, 'thold');
		$html .= '<tr><td class="tholdDashName" title="' . html_escape($name) . '"><a class="linkEditMain" href="' . html_escape(thold_dash_device_url($sites, $id)) . '">' . html_escape($name) . '</a></td>'
			. thold_dash_num_td(number_format_i18n($device['total'], 0), $device['total'])
			. thold_dash_num_td(number_format_i18n($device['breached'], 0), $device['breached'])
			. thold_dash_num_td(number_format_i18n($device['events'], 0), $device['events']) . '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Noisiest Thresholds: the thresholds that breached most often in the
 * timespan.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function thold_dash_body_offenders(array $sites, ?int $lines = null): string {
	$events     = thold_dash_breaches_by($sites, 'tl.threshold_id');
	$thresholds = thold_dash_thresholds($sites);
	$rows       = [];

	foreach ($events as $id => $event) {
		if (isset($thresholds[$id])) {
			$rows[] = $thresholds[$id] + $event;
		}
	}

	if (!cacti_sizeof($rows)) {
		return thold_dash_empty(__('No threshold breached in this timespan.', 'thold'));
	}

	usort($rows, function ($a, $b) {
		return [$b['events'], $b['last']] <=> [$a['events'], $a['last']];
	});

	$rows = array_slice($rows, 0, 25);
	$now  = time();
	$html = '<table class="tholdDashTable"><thead><tr>'
		. thold_dash_th(__('Threshold', 'thold')) . thold_dash_th(__('Device', 'thold'))
		. thold_dash_th(__('Breaches', 'thold'), true) . thold_dash_th(__('Last', 'thold'), true)
		. '</tr></thead><tbody>';

	foreach (array_slice($rows, 0, thold_dash_take(cacti_sizeof($rows), $lines, 1)) as $row) {
		$html .= '<tr>' . thold_dash_threshold_td($row)
			. '<td>' . html_escape($row['hdescription']) . '</td>'
			. thold_dash_num_td(number_format_i18n($row['events'], 0), $row['events'])
			. thold_dash_num_td(__('%s ago', thold_dash_duration(max(0, $now - $row['last'])), 'thold'), $row['last']) . '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * Awaiting Acknowledgment: the thresholds that require an acknowledgment,
 * whether or not they still breach.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function thold_dash_body_ack(array $sites, ?int $lines = null): string {
	$states = thold_dash_states();
	$rows   = array_values(array_filter(thold_dash_thresholds($sites), function ($row) {
		return $row['acknowledgment'] === 'on' && $row['state'] !== 'nodevice';
	}));

	if (!cacti_sizeof($rows)) {
		return thold_dash_empty(__('No threshold awaits an acknowledgment.', 'thold'));
	}

	usort($rows, function ($a, $b) {
		return (int) $a['lastchanged_ts'] <=> (int) $b['lastchanged_ts'];
	});

	$now  = time();
	$html = '<table class="tholdDashTable"><thead><tr>'
		. thold_dash_th(__('Threshold', 'thold')) . thold_dash_th(__('Device', 'thold'))
		. thold_dash_th(__('Waiting', 'thold'), true) . thold_dash_th(__('State', 'thold'))
		. '</tr></thead><tbody>';

	foreach (array_slice($rows, 0, thold_dash_take(cacti_sizeof($rows), $lines, 1)) as $row) {
		$since = (int) $row['lastchanged_ts'] > 0 ? $now - (int) $row['lastchanged_ts'] : null;

		$html .= '<tr>' . thold_dash_threshold_td($row)
			. '<td>' . html_escape($row['hdescription']) . '</td>'
			. thold_dash_num_td(thold_dash_duration($since), $since)
			. '<td>' . thold_dash_pill($states[$row['state']]['label'], $states[$row['state']]['severity']) . '</td></tr>';
	}

	return $html . '</tbody></table>' . thold_dash_list_link($sites, 4, $lines, cacti_sizeof($rows));
}

/**
 * A note linking a card to the Thresholds tab filtered to the same
 * thresholds. Intropage panels end in their own "+N more" link instead.
 *
 * @param int[] $sites  The Site scope.
 * @param int   $filter The Thresholds tab Status filter.
 * @param ?int  $lines  The panel row limit; null on the dashboard.
 * @param int   $count  The thresholds the card counts.
 *
 * @return string
 */
function thold_dash_list_link(array $sites, int $filter, ?int $lines, int $count): string {
	if ($lines !== null) {
		return '';
	}

	return '<p class="tholdDashNote"><a class="linkEditMain" href="' . html_escape(thold_dash_list_url($sites, $filter)) . '">'
		. __esc('List all %s in the Thresholds tab', number_format_i18n($count, 0), 'thold') . '</a></p>';
}

/**
 * The Device Status tab URL listing one of its status filters in a Site
 * scope, with its other remembered filters cleared. That tab filters one Site
 * at a time and its No Site leaves out devices whose Site was deleted, so a
 * scope of several Sites, or with No Site, lists all Sites.
 *
 * @param int[] $sites  The Site scope.
 * @param int   $status The tab's host_status filter (3 Up, 1 Down, -2 Disabled, -4 Not Up or Disabled, ...).
 *
 * @return string
 */
function thold_dash_hoststat_url(array $sites, int $status): string {
	global $config;

	$site = (cacti_sizeof($sites) === 1 && $sites[0] > 0) ? $sites[0] : -1;

	return $config['url_path'] . 'plugins/thold/thold_graph.php?action=hoststat&host_status=' . $status . '&site_id=' . $site
		. '&host_template_id=-1&rfilter=&page=1';
}

/**
 * The status counts of the devices the Device Status tab lists for the
 * dashboard user in a Site scope, classified as that tab classifies them: a
 * device whose Thold failure count override is reached counts as Down unless
 * it is recovering. Every count matches one of that tab's status filters, so
 * Disabled and Not Monitored may overlap.
 *
 * @param int[] $sites The Site scope; Site 0 also covers devices whose Site was deleted, as on every card.
 *
 * @return array{up: int, down: int, recovering: int, unknown: int, error: int, disabled: int, notmon: int}
 */
function thold_dash_device_counts(array $sites): array {
	static $cache = [];
	static $owner = null;

	// Intropage renders many users in one process: keep only the current user's entries.
	if ($owner !== thold_dash_user()) {
		$cache = [];
		$owner = thold_dash_user();
	}

	$key = thold_dash_user() . '|' . implode(',', $sites);

	if (!isset($cache[$key])) {
		// thold_get_allowed_devices() takes no bound values, so the whole-number ids are inlined.
		$ids     = array_map('intval', array_filter($sites, fn ($site) => $site > 0));
		$clauses = cacti_sizeof($ids) ? ['h.site_id IN (' . implode(', ', $ids) . ')'] : [];

		if (in_array(0, $sites, true)) {
			$clauses[] = thold_dash_no_site_sql();
		}

		$total   = 0;
		$devices = thold_get_allowed_devices(cacti_sizeof($clauses) ? '(' . implode(' OR ', $clauses) . ')' : '', 'description', '', $total, thold_dash_user());
		$counts  = ['up' => 0, 'down' => 0, 'recovering' => 0, 'unknown' => 0, 'error' => 0, 'disabled' => 0, 'notmon' => 0];

		foreach ($devices as $device) {
			$status = (int) $device['status'];

			if ((int) $device['availability_method'] === 0) {
				$counts['notmon']++;
			}

			if ($device['disabled'] === 'on') {
				$counts['disabled']++;
			} elseif ((int) $device['availability_method'] !== 0) {
				if ((int) $device['thold_failure_count'] > 0 && $status !== 2 && (int) $device['status_event_count'] >= (int) $device['thold_failure_count']) {
					$counts['down']++;
				} else {
					$counts[[1 => 'down', 2 => 'recovering', 3 => 'up', 4 => 'error'][$status] ?? 'unknown']++;
				}
			}
		}

		$cache[$key] = $counts;
	}

	return $cache[$key];
}

/**
 * Device Status: the devices of the Device Status tab per status, each tile
 * opening that tab filtered to it.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function thold_dash_body_device_status(array $sites): string {
	$counts = thold_dash_device_counts($sites);

	if (array_sum($counts) === 0) {
		return thold_dash_empty(__('No devices in this scope.', 'thold'));
	}

	$tiles = [
		['up', 3, __('Up', 'thold'), 'up'],
		['down', 1, __('Down', 'thold'), 'down'],
		['recovering', 2, __('Recovering', 'thold'), 'warn'],
		['unknown', 0, __('Unknown', 'thold'), ''],
		['error', 4, __('Error', 'thold'), 'down'],
		['disabled', -2, __('Disabled', 'thold'), ''],
		['notmon', -5, __('Not Monitored', 'thold'), ''],
	];
	$html = [];

	foreach ($tiles as [$key, $filter, $label, $severity]) {
		// Error and Not Monitored appear only when they hold devices.
		if ($counts[$key] === 0 && in_array($key, ['error', 'notmon'], true)) {
			continue;
		}

		$html[] = [
			'value'    => number_format_i18n($counts[$key], 0),
			'label'    => $label,
			'severity' => $counts[$key] > 0 ? $severity : '',
			'href'     => thold_dash_hoststat_url($sites, $filter),
			'title'    => __('List these devices', 'thold'),
		];
	}

	return thold_dash_tiles($html) . thold_dash_stack([
		['count' => $counts['up'], 'severity' => 'up', 'label' => __('Up', 'thold')],
		['count' => $counts['recovering'], 'severity' => 'warn', 'label' => __('Recovering', 'thold')],
		['count' => $counts['down'] + $counts['error'], 'severity' => 'down', 'label' => __('Down or Error', 'thold')],
		['count' => $counts['unknown'], 'severity' => 'none', 'label' => __('Unknown', 'thold')],
	]) . (cacti_sizeof($sites) > 1 || in_array(0, $sites, true) ? '<p class="tholdDashNote">' . __esc('the Device Status tab filters a single Site, so the tiles list all Sites', 'thold') . '</p>' : '');
}

/**
 * Parse a thold statistics setting ('Time:1.23 Tholds:45 ...') into numbers.
 *
 * @param string $stats The setting value.
 *
 * @return array<string, float> Keyed by statistic name.
 */
function thold_dash_parse_stats(string $stats): array {
	$values = [];

	foreach (preg_split('/\s+/', trim($stats)) as $pair) {
		$parts = explode(':', $pair, 2);

		if (count($parts) === 2 && is_numeric($parts[1])) {
			$values[$parts[0]] = (float) $parts[1];
		}
	}

	return $values;
}

/**
 * The latest thold run statistics: per data collector when the threshold
 * daemon runs (stats_thold_<poller>), otherwise the poller hook's
 * (stats_thold); with the daemon heartbeat and its pending work.
 *
 * @return array{daemon: bool, interval: int, heartbeat: float, queued: int, runs: array}
 */
function thold_dash_run_stats(): array {
	$daemon   = read_config_option('thold_daemon_enable', true) === 'on';
	$interval = max(1, (int) read_config_option('poller_interval', true) ?: 300);
	$runs     = [];

	if ($daemon) {
		$pollers = db_fetch_assoc('SELECT id, name
			FROM poller
			ORDER BY id');

		foreach ((is_array($pollers) ? $pollers : []) as $poller) {
			$stats = thold_dash_parse_stats((string) read_config_option('stats_thold_' . $poller['id'], true));

			if (cacti_sizeof($stats)) {
				$runs[] = ['name' => (string) $poller['name'], 'stats' => $stats];
			}
		}
	} else {
		$stats = thold_dash_parse_stats((string) read_config_option('stats_thold', true));

		if (cacti_sizeof($stats)) {
			$runs[] = ['name' => __('Main Poller', 'thold'), 'stats' => $stats];
		}
	}

	return [
		'daemon'    => $daemon,
		'interval'  => $interval,
		'heartbeat' => (float) read_config_option('thold_daemon_heartbeat', true),
		'queued'    => $daemon ? (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_thold_daemon_data') : 0,
		'runs'      => $runs,
	];
}

/**
 * The severity of the run statistics: down when the daemon is enabled but
 * silent for three polling intervals, warn when a run takes 80% of the
 * polling interval or more, up otherwise.
 *
 * @param array $run A thold_dash_run_stats() value.
 *
 * @return string
 */
function thold_dash_run_severity(array $run): string {
	if ($run['daemon'] && ($run['heartbeat'] <= 0 || microtime(true) - $run['heartbeat'] > 3 * $run['interval'])) {
		return 'down';
	}

	if (!cacti_sizeof($run['runs'])) {
		return '';
	}

	return thold_dash_run_max($run) / $run['interval'] * 100 >= 80 ? 'warn' : 'up';
}

/**
 * The longest run time of the latest runs, in seconds.
 *
 * @param array $run A thold_dash_run_stats() value.
 *
 * @return float
 */
function thold_dash_run_max(array $run): float {
	$max = 0.0;

	foreach ($run['runs'] as $entry) {
		$max = max($max, (float) ($entry['stats']['Time'] ?? 0));
	}

	return $max;
}

/**
 * Run Statistics: how long the latest threshold check took against the
 * polling interval, what it checked and, with the daemon, its heartbeat.
 *
 * @param ?int $lines The panel row limit; null for none.
 *
 * @return string
 */
function thold_dash_body_run_stats(?int $lines = null): string {
	$run      = thold_dash_run_stats();
	$severity = thold_dash_run_severity($run);
	$html     = '';

	if ($run['daemon']) {
		$age   = $run['heartbeat'] > 0 ? (int) (microtime(true) - $run['heartbeat']) : null;
		$html .= '<p class="tholdDashNote">' . __esc('Threshold Daemon', 'thold') . ' · '
			. ($age === null ? thold_dash_pill(__('Not Running', 'thold'), 'down') : thold_dash_pill(__('Heartbeat %s ago', thold_dash_duration($age), 'thold'), $severity === 'down' ? 'down' : 'up'))
			. ' · ' . __esc('%s queued', number_format_i18n($run['queued'], 0), 'thold') . '</p>';
	}

	if (!cacti_sizeof($run['runs'])) {
		return $html . thold_dash_empty(__('No threshold run has been recorded yet.', 'thold'));
	}

	$max   = thold_dash_run_max($run);
	$html .= thold_dash_gauge($max / $run['interval'] * 100, __('%s s', number_format_i18n($max, 2), 'thold'), __('of a %s s polling interval', number_format_i18n($run['interval'], 0), 'thold'), $severity, [80]);

	$html .= '<table class="tholdDashTable"><thead><tr>'
		. thold_dash_th(__('Collector', 'thold')) . thold_dash_th(__('Run Time', 'thold'), true)
		. thold_dash_th(__('Thresholds', 'thold'), true) . thold_dash_th(__('Devices', 'thold'), true) . thold_dash_th(__('Down', 'thold'), true)
		. '</tr></thead><tbody>';

	// The daemon note, the gauge (three rows) and the table header come first.
	$used = ($run['daemon'] ? 1 : 0) + 4;

	foreach (array_slice($run['runs'], 0, thold_dash_take(cacti_sizeof($run['runs']), $lines, $used)) as $entry) {
		$stats      = $entry['stats'];
		$thresholds = $stats['Tholds'] ?? $stats['Thresholds'] ?? null;

		$html .= '<tr><td>' . html_escape($entry['name']) . '</td>'
			. thold_dash_num_td(__('%s s', number_format_i18n($stats['Time'] ?? 0, 2), 'thold'), $stats['Time'] ?? 0)
			. thold_dash_num_td(thold_dash_num($thresholds), $thresholds)
			. thold_dash_num_td(thold_dash_num($stats['TotalDevices'] ?? null), $stats['TotalDevices'] ?? null)
			. thold_dash_num_td(thold_dash_num($stats['DownDevices'] ?? null), $stats['DownDevices'] ?? null) . '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * The ids of the devices the dashboard user may see under Cacti's device
 * permissions, or null when Cacti runs without authentication. Memoized per
 * user.
 *
 * @return int[]|null
 */
function thold_dash_allowed_host_ids(): ?array {
	static $cache = [];
	static $owner = null;

	// Intropage renders many users in one process: keep only the current user's entries.
	if ($owner !== thold_dash_user()) {
		$cache = [];
		$owner = thold_dash_user();
	}

	if ((int) read_config_option('auth_method') === 0) {
		return null;
	}

	$user = thold_dash_user();

	if (!isset($cache[$user])) {
		$total = 0;
		$rows  = get_allowed_devices('', 'description', '', $total, $user);

		$cache[$user] = array_map('intval', array_column(is_array($rows) ? $rows : [], 'id'));
	}

	return $cache[$user];
}

/**
 * The notification queue of a Site scope: pending and retrying now, sent and
 * failed in the timespan. Only rows of devices the dashboard user may see are
 * counted.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array{pending: int, retrying: int, sent: int, failed: int}
 */
function thold_dash_notify_counts(array $sites): array {
	$window = thold_dash_window();

	[$site_where, $site_params] = thold_dash_site_clause($sites);

	$where = $site_where !== '' ? [$site_where] : [];
	$hosts = thold_dash_allowed_host_ids();

	if ($hosts !== null) {
		$where[] = cacti_sizeof($hosts) ? 'nq.host_id IN (' . implode(', ', $hosts) . ')' : '1 = 0';
	}

	$row = db_fetch_row_prepared('SELECT SUM(nq.event_processed = 0) AS pending,
		SUM(nq.event_processed = 0 AND nq.attempt_count > 0) AS retrying,
		SUM(nq.event_processed = 1 AND nq.error_code = 0 AND nq.event_processed_time BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)) AS sent,
		SUM(nq.event_processed = 1 AND nq.error_code != 0 AND nq.event_processed_time BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)) AS failed
		FROM notification_queue AS nq
		LEFT JOIN host AS h
		ON h.id = nq.host_id
		' . (cacti_sizeof($where) ? 'WHERE ' . implode(' AND ', $where) : ''),
		array_merge([$window['begin'], $window['end'], $window['begin'], $window['end']], $site_params));

	return [
		'pending'  => (int) ($row['pending'] ?? 0),
		'retrying' => (int) ($row['retrying'] ?? 0),
		'sent'     => (int) ($row['sent'] ?? 0),
		'failed'   => (int) ($row['failed'] ?? 0),
	];
}

/**
 * Notification Queue: the queued notifications and the delivery results of
 * the timespan.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function thold_dash_body_notify(array $sites): string {
	global $config;

	$counts = thold_dash_notify_counts($sites);
	$url    = $config['url_path'] . 'plugins/thold/notify_queue.php';
	$done   = $counts['sent'] + $counts['failed'];

	return thold_dash_tiles([
		['value' => number_format_i18n($counts['pending'], 0), 'label' => __('Pending', 'thold'), 'severity' => $counts['pending'] > 0 ? 'warn' : '', 'href' => $url],
		['value' => number_format_i18n($counts['retrying'], 0), 'label' => __('Retrying', 'thold'), 'severity' => $counts['retrying'] > 0 ? 'warn' : '', 'href' => $url],
		['value' => number_format_i18n($counts['sent'], 0), 'label' => __('Sent', 'thold'), 'severity' => $counts['sent'] > 0 ? 'up' : '', 'href' => $url],
		['value' => number_format_i18n($counts['failed'], 0), 'label' => __('Failed', 'thold'), 'severity' => $counts['failed'] > 0 ? 'down' : '', 'href' => $url],
	]) . ($done > 0 ? '<p class="tholdDashNote">' . __esc('%s of notifications delivered', thold_dash_pct(round($counts['sent'] / $done * 100, 1)), 'thold') . '</p>' : '');
}

/**
 * Recent Events: the latest threshold log entries of the timespan.
 *
 * @param int[] $sites The Site scope.
 * @param ?int  $lines The panel row limit; null for none.
 *
 * @return string
 */
function thold_dash_body_recent(array $sites, ?int $lines = null): string {
	$window = thold_dash_window();

	[$where, $params] = thold_dash_where($sites, thold_dash_sample_sql() . ' AND tl.time BETWEEN ? AND ?', [$window['begin'], $window['end']]);

	$rows = db_fetch_assoc_prepared('SELECT tl.time, tl.status, tl.type, tl.current, tl.threshold_id,
		td.name, td.name_cache, td.local_graph_id, IFNULL(h.description, "") AS hdescription
		FROM plugin_thold_log AS tl
		INNER JOIN ' . thold_dash_from() . '
		ON td.id = tl.threshold_id
		' . $where . '
		ORDER BY tl.time DESC, tl.id DESC
		LIMIT 50',
		$params);

	if (!is_array($rows) || !cacti_sizeof($rows)) {
		return thold_dash_empty(__('No threshold events in this timespan.', 'thold'));
	}

	$html = '<table class="tholdDashTable"><thead><tr>'
		. thold_dash_th(__('Time', 'thold'), true) . thold_dash_th(__('Threshold', 'thold')) . thold_dash_th(__('Device', 'thold'))
		. thold_dash_th(__('Event', 'thold')) . thold_dash_th(__('Value', 'thold'), true)
		. '</tr></thead><tbody>';

	foreach (array_slice($rows, 0, thold_dash_take(cacti_sizeof($rows), $lines, 1)) as $row) {
		[$label, $severity] = thold_dash_event_label((int) $row['status'], (int) $row['type']);

		$html .= '<tr>' . thold_dash_num_td(date('Y-m-d H:i:s', (int) $row['time']), $row['time'])
			. thold_dash_threshold_td($row)
			. '<td>' . html_escape($row['hdescription']) . '</td>'
			. '<td>' . thold_dash_pill($label, $severity) . '</td>'
			. thold_dash_num_td(is_numeric($row['current']) ? thold_format_number($row['current'], 2, 1000) : (string) $row['current'], $row['current']) . '</tr>';
	}

	return $html . '</tbody></table>';
}

/**
 * The hint of a card: what it measures and whether it is live or covers the
 * timespan.
 *
 * @param string $key The card identifier.
 *
 * @return string
 */
function thold_dash_card_hint(string $key): string {
	switch ($key) {
		case 'health':
			return thold_dash_live_hint(__('Thresholds by current state', 'thold'));
		case 'events':
			return thold_dash_window_hint(__('New alerts and warnings logged', 'thold'));
		case 'breached':
			return thold_dash_live_hint(__('Thresholds past their limits', 'thold'));
		case 'templates':
			return thold_dash_window_hint(__('Breaches per threshold template', 'thold'));
		case 'trend':
			return thold_dash_window_hint(__('Threshold events per interval', 'thold'));
		case 'types':
			return thold_dash_live_hint(__('Thresholds per type', 'thold'));
		case 'devices':
			return thold_dash_window_hint(__('Devices with the most breaches', 'thold'));
		case 'offenders':
			return thold_dash_window_hint(__('Thresholds that breached most often', 'thold'));
		case 'ack':
			return thold_dash_live_hint(__('Thresholds requiring an acknowledgment', 'thold'));
		case 'device_status':
			return thold_dash_live_hint(__('Devices per Device Status tab status', 'thold'));
		case 'run_stats':
			return thold_dash_live_hint(__('Latest threshold check, all Sites', 'thold'));
		case 'notify':
			return thold_dash_window_hint(__('Pending now, delivered and failed', 'thold'));
		case 'recent':
			return thold_dash_window_hint(__('Latest threshold log entries', 'thold'));
	}

	return '';
}

/**
 * Render a card body.
 *
 * @param string $key   The card identifier.
 * @param int[]  $sites The Site scope.
 * @param ?int   $lines The panel row limit; null for none.
 *
 * @return string
 */
function thold_dash_card_body(string $key, array $sites, ?int $lines = null): string {
	switch ($key) {
		case 'health':
			return thold_dash_body_health($sites);
		case 'events':
			return thold_dash_body_events($sites);
		case 'breached':
			return thold_dash_body_breached($sites, $lines);
		case 'templates':
			return thold_dash_body_templates($sites, $lines);
		case 'trend':
			return thold_dash_body_trend($sites);
		case 'types':
			return thold_dash_body_types($sites);
		case 'devices':
			return thold_dash_body_devices($sites, $lines);
		case 'offenders':
			return thold_dash_body_offenders($sites, $lines);
		case 'ack':
			return thold_dash_body_ack($sites, $lines);
		case 'device_status':
			return thold_dash_body_device_status($sites);
		case 'run_stats':
			return thold_dash_body_run_stats($lines);
		case 'notify':
			return thold_dash_body_notify($sites);
		case 'recent':
			return thold_dash_body_recent($sites, $lines);
	}

	return '';
}

/**
 * The header severity accent of a card.
 *
 * @param string $key   The card identifier.
 * @param int[]  $sites The Site scope.
 *
 * @return string 'up', 'warn', 'down' or ''.
 */
function thold_dash_card_state(string $key, array $sites): string {
	switch ($key) {
		case 'health':
		case 'breached':
		case 'templates':
		case 'types':
			return thold_dash_counts_severity(thold_dash_state_counts($sites));
		case 'events':
		case 'trend':
			$window = thold_dash_window();
			$totals = thold_dash_log_totals($sites, $window['begin'], $window['end']);

			return $totals['alerts'] + $totals['realerts'] > 0 ? 'down' : ($totals['warnings'] + $totals['rewarnings'] + $totals['downgrades'] > 0 ? 'warn' : 'up');
		case 'ack':
			foreach (thold_dash_thresholds($sites) as $row) {
				if ($row['acknowledgment'] === 'on' && $row['state'] !== 'nodevice') {
					return 'warn';
				}
			}

			return '';
		case 'device_status':
			$counts = thold_dash_device_counts($sites);

			return $counts['down'] + $counts['error'] > 0 ? 'down' : ($counts['recovering'] > 0 ? 'warn' : ($counts['up'] > 0 ? 'up' : ''));
		case 'run_stats':
			return thold_dash_run_severity(thold_dash_run_stats());
		case 'notify':
			$counts = thold_dash_notify_counts($sites);

			return $counts['failed'] > 0 ? 'down' : ($counts['retrying'] > 0 ? 'warn' : 'up');
	}

	return '';
}

/**
 * Render a complete card.
 *
 * @param string $key      The card identifier.
 * @param int[]  $sites    The Site scope.
 * @param bool   $expanded Whether the card opens expanded.
 *
 * @return string '' for an unknown or unavailable card.
 */
function thold_dash_render_card(string $key, array $sites, bool $expanded = false): string {
	$meta = thold_dash_card_meta();

	if (!isset($meta[$key])) {
		return '';
	}

	return thold_dash_card_chrome($key, $meta[$key]['title'], $meta[$key]['span'], $meta[$key]['expandable'], $expanded, thold_dash_card_state($key, $sites), thold_dash_card_hint($key), thold_dash_card_body($key, $sites));
}

/**
 * The Site filter options: "All Sites" (-1), "No Site" (0), each Site holding
 * thresholds the user may see and any selected Site, so a selection can
 * always be cleared.
 *
 * @param int[] $selected The selected site ids.
 *
 * @return array<int, string>
 */
function thold_dash_site_options(array $selected = []): array {
	$options = [-1 => __('All Sites', 'thold'), 0 => __('No Site', 'thold')];
	$ids     = $selected;

	foreach (thold_dash_thresholds([]) as $row) {
		$ids[] = (int) $row['site_id'];
	}

	$ids = array_values(array_unique(array_filter($ids, function ($site) {
		return $site > 0;
	})));

	sort($ids);

	if (cacti_sizeof($ids)) {
		$rows = db_fetch_assoc_prepared('SELECT id, name
			FROM sites
			WHERE id IN (' . thold_dash_placeholders(cacti_sizeof($ids)) . ')
			ORDER BY name',
			$ids);

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$options[(int) $row['id']] = (string) $row['name'];
		}
	}

	return $options;
}

/**
 * AJAX: render one card.
 *
 * @return string A JSON document with the card key and HTML.
 */
function thold_dash_card_ajax(): string {
	if (!thold_dash_valid_post()) {
		return thold_dash_json(['error' => __('Invalid request. Please try again.', 'thold')]);
	}

	$sites = thold_dash_resolve_site();
	$key   = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!isset(thold_dash_card_meta()[$key])) {
		return thold_dash_json(['error' => __('Unknown card.', 'thold')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

	return thold_dash_json(['card' => $key, 'html' => thold_dash_render_card($key, $sites, $expanded)]);
}

/**
 * AJAX: persist the posted layout for the current user.
 *
 * @return string A JSON status document.
 */
function thold_dash_layout_save(): string {
	if (!thold_dash_valid_post()) {
		return thold_dash_json(['error' => __('Invalid request. Please try again.', 'thold')]);
	}

	return thold_dash_layout_store('thold_dash_layout', array_keys(thold_dash_card_meta()));
}

/**
 * AJAX: persist the posted auto-refresh interval for the current user.
 *
 * @return string A JSON status document.
 */
function thold_dash_refresh_store(): string {
	return thold_dash_refresh_save('thold_dash_refresh');
}

/**
 * Render the dashboard page. Called from thold_graph.php for action=dashboard.
 *
 * @return void
 */
function thold_dash_page(): void {
	global $config;

	$sites     = thold_dash_resolve_site();
	$scope     = thold_dash_site_value($sites);
	$window    = thold_dash_window();
	$meta      = thold_dash_card_meta();
	$available = array_keys($meta);
	$layout    = thold_dash_layout_normalize(json_decode((string) read_user_setting('thold_dash_layout', '', true), true), $available);
	$absent    = array_values(array_diff($available, $layout['order']));
	$refresh   = (int) read_user_setting('thold_dash_refresh', 0);
	$reload    = 'thold_graph.php?action=dashboard&site=' . $scope;
	$page      = $config['url_path'] . 'plugins/thold/' . $reload . '&header=false';

	thold_dash_print_css();
	thold_dash_print_scripts();
	thold_dash_print_refresh($refresh, $page);

	thold_dash_toolbar([
		'options'  => thold_dash_site_options($sites),
		'selected' => cacti_sizeof($sites) ? $sites : [-1],
	], $window, $absent, $meta, $refresh);

	print '<div id="thold_dashboard" class="ccGrid"'
		. ' data-scope="' . html_escape($scope) . '"'
		. ' data-core-timer="' . html_escape((string) json_encode(thold_dash_core_timer())) . '"'
		. ' data-reload="' . html_escape($reload) . '">';

	foreach ($layout['order'] as $key) {
		print thold_dash_render_card($key, $sites, !empty($layout['expanded'][$key]));
	}

	print '</div>';

	thold_dash_print_init($meta, $available);
}
