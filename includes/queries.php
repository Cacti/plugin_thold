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
 * Permission-filtered threshold, log and device queries, status filters and status SQL.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_template_avail_devices - builds a SQL WHERE-clause fragment restricting a device list to
 * hosts that are still eligible to have a threshold created from the given (or, if none is
 * given, any) threshold template - i.e. hosts using a graph template the template applies to that
 * either allow multiple graphs or don't already have one.
 *
 * @param int|string|null $thold_template_id The threshold template id to check, or 0 for any template.
 *
 * @return string A `h.id IN (...)` SQL fragment, or an empty string when no devices qualify.
 */
function thold_template_avail_devices(int|string|null $thold_template_id = 0): string {
	// display the host dropdown
	if ($thold_template_id > 0) {
		$graph_templates = array_rekey(db_fetch_assoc_prepared('SELECT DISTINCT gt.id
			FROM graph_templates AS gt
			INNER JOIN graph_templates_item AS gti
			ON gt.id=gti.graph_template_id
			AND local_graph_id=0
			INNER JOIN data_template_rrd AS dtr
			ON dtr.id=task_item_id
			INNER JOIN thold_template AS tt
			ON tt.data_template_id=dtr.data_template_id
			INNER JOIN thold_data AS td
			ON td.data_template_id=dtr.data_template_id
			AND gt.id=td.graph_template_id
			AND tt.id = ?',
			[$thold_template_id]), 'id', 'id');
	} else {
		$graph_templates = array_rekey(db_fetch_assoc('SELECT DISTINCT gt.id
			FROM graph_templates AS gt
			INNER JOIN graph_templates_item AS gti
			ON gt.id=gti.graph_template_id
			AND local_graph_id=0
			INNER JOIN data_template_rrd AS dtr
			ON dtr.id=task_item_id
			INNER JOIN thold_template AS tt
			ON tt.data_template_id=dtr.data_template_id
			INNER JOIN thold_data AS td
			ON td.data_template_id=dtr.data_template_id
			AND gt.id=td.graph_template_id'), 'id', 'id');
	}

	// Limit the hosts to only hosts that either have a graph template
	// Listed as multiple, or do not have a threshold created
	// Using the Graph Template listed
	$device_ids = [];

	if (cacti_sizeof($graph_templates)) {
		$device_ids = array_rekey(db_fetch_assoc('SELECT DISTINCT rs.id
			FROM (
				SELECT h.id, gt.id AS gti, gt.multiple
				FROM host AS h,graph_templates AS gt
			) AS rs
			LEFT JOIN graph_local AS gl
			ON gl.graph_template_id=rs.gti
			AND gl.host_id=rs.id
			WHERE (gti IN(' . implode(', ', $graph_templates) . ')
			AND host_id IS NULL)
			OR rs.multiple = "on"'), 'id', 'id');
	}

	return (cacti_sizeof($device_ids) ? 'h.id IN (' . implode(', ', $device_ids) . ')' : '');
}

/**
 * thold_quote_sort_column - backtick-quotes a (possibly table-qualified) column name for use in
 * an ORDER BY clause.
 *
 * @param string $column The column name, e.g. 'name' or 'h.hostname'.
 *
 * @return string The quoted column, e.g. '`h`.`hostname`'.
 */
function thold_quote_sort_column(string $column): string {
	$column = preg_replace('/[^A-Za-z0-9_.]/', '', $column) ?? '';

	return '`' . implode('`.`', explode('.', $column)) . '`';
}

/**
 * thold_sanitize_order_by - builds an ORDER BY expression from a requested sort column and
 * direction. The column must be on the page's allowlist and the direction must be ASC or DESC;
 * anything else is replaced by the defaults, so request input never reaches the SQL verbatim.
 *
 * @param mixed  $column            The requested sort column.
 * @param mixed  $direction         The requested sort direction.
 * @param array  $allowed           The sortable column names for the page.
 * @param string $default_column    The column to sort on when $column is not allowed.
 * @param string $default_direction The direction to use when $direction is not ASC or DESC.
 *
 * @return string The '`column` DIRECTION' expression, without the ORDER BY keyword.
 */
function thold_sanitize_order_by(mixed $column, mixed $direction, array $allowed, string $default_column, string $default_direction = 'ASC'): string {
	$column = is_string($column) ? trim($column) : '';

	if (!in_array($column, $allowed, true)) {
		$column = $default_column;
	}

	$direction = is_string($direction) ? strtoupper(trim($direction)) : '';

	if ($direction !== 'ASC' && $direction !== 'DESC') {
		$direction = strtoupper($default_direction) === 'DESC' ? 'DESC' : 'ASC';
	}

	return thold_quote_sort_column($column) . ' ' . $direction;
}

/**
 * thold_get_order_by - returns the page's ORDER BY expression, restricted to allowlisted columns.
 * Cacti's get_order_string() keeps multi-column sorts in the session; each of its terms is
 * re-validated here and rebuilt from the allowlist. If any term is not a plain allowlisted column
 * with an ASC/DESC direction, the request's single sort_column/sort_direction is used instead,
 * through thold_sanitize_order_by().
 *
 * @param array  $allowed           The sortable column names for the page.
 * @param string $default_column    The column to sort on when the request's column is not allowed.
 * @param string $default_direction The direction to use when the request's direction is invalid.
 *
 * @return string The ORDER BY expression, without the ORDER BY keyword.
 */
function thold_get_order_by(array $allowed, string $default_column, string $default_direction = 'ASC'): string {
	$order = function_exists('get_order_string') ? (string) get_order_string() : '';
	$order = trim(preg_replace('/^\s*ORDER\s+BY\s+/i', '', $order) ?? '');
	$terms = [];

	if ($order !== '') {
		foreach (explode(',', $order) as $term) {
			if (!preg_match('/^\s*(?:(INET_ATON|NATURAL_SORT_KEY)\(\s*)?(`?[A-Za-z0-9_]+`?(?:\.`?[A-Za-z0-9_]+`?)?)(?(1)\s*\))\s+(ASC|DESC)\s*$/i', $term, $matches)) {
				$terms = [];

				break;
			}

			$column = str_replace('`', '', $matches[2]);

			if (!in_array($column, $allowed, true)) {
				$terms = [];

				break;
			}

			$quoted = thold_quote_sort_column($column);

			if ($matches[1] !== '') {
				$quoted = strtoupper($matches[1]) . '(' . $quoted . ')';
			}

			$terms[] = $quoted . ' ' . strtoupper($matches[3]);
		}
	}

	if (cacti_sizeof($terms)) {
		return implode(', ', $terms);
	}

	return thold_sanitize_order_by(get_request_var('sort_column'), get_request_var('sort_direction'), $allowed, $default_column, $default_direction);
}

/**
 * thold_allowed_sql_clauses - builds the WHERE, ORDER BY and LIMIT clauses shared by
 * get_allowed_thresholds() and get_allowed_threshold_logs(), binding the graph id and applying
 * the graph authentication policy of the resolved user.
 *
 * @param string $sql_where Additional SQL WHERE conditions (without the WHERE keyword).
 * @param string $order_by SQL ORDER BY expression (without the ORDER BY keyword).
 * @param int|string $sql_limit SQL LIMIT clause contents (without the LIMIT keyword).
 * @param int|string $user_id The user id to check permissions for; 0 uses the session user, -1 skips
 *   authentication entirely.
 * @param int $graph_id Graph id to restrict results to a single graph, or 0.
 * @param array $sql_params Bound parameters for any placeholders already present in $sql_where.
 *
 * @return array|false The WHERE clause, ORDER BY clause, LIMIT clause, bound parameters and
 *   resolved user id, or false when authentication is on and no user could be resolved.
 */
function thold_allowed_sql_clauses(string $sql_where, string $order_by, int|string $sql_limit, int|string $user_id, int $graph_id, array $sql_params): array|false {
	// The caller's condition may hold an OR; every condition added below must hold as well.
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if ($sql_limit != '') {
		$sql_limit = "LIMIT $sql_limit";
	}

	if ($order_by != '') {
		$order_by = "ORDER BY $order_by";
	}

	$params = $sql_params;

	if ($graph_id > 0) {
		$sql_where .= (strlen($sql_where) ? ' AND ' : ' ') . ' gl.id = ?';
		$params[]   = $graph_id;
	}

	if (strlen($sql_where)) {
		$sql_where = "WHERE $sql_where";
	}

	if ($user_id == -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($auth_method > 0 && $user_id == 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return false;
		}
	}

	// see if permissions are simple
	$simple_perms = get_simple_graph_perms($user_id);

	// in case we need to review get the graph_auth_method
	$graph_auth_method = read_config_option('graph_auth_method');

	// get policies for all groups and user
	$policies = get_policies($user_id);

	if (!$simple_perms && $auth_method != 0) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	return [$sql_where, $order_by, $sql_limit, $params, $user_id];
}

/**
 * get_allowed_thresholds - fetches the thresholds a user is permitted to see, applying graph
 * authentication policy filtering and optional caller-supplied WHERE/ORDER BY/LIMIT clauses.
 *
 * @param string $sql_where Additional SQL WHERE conditions (without the WHERE keyword).
 * @param string $order_by SQL ORDER BY expression (without the ORDER BY keyword).
 * @param int|string $sql_limit SQL LIMIT clause contents (without the LIMIT keyword).
 * @param mixed &$total_rows Set to the total matching row count (ignoring $sql_limit).
 * @param int|string $user_id The user id to check permissions for; 0 uses the session user, -1 skips
 *   authentication entirely.
 * @param int|string $graph_id Optional graph id to restrict results to a single graph.
 * @param array $sql_params Bound parameters for any placeholders already present in $sql_where.
 *
 * @return array The matching thold_data rows, joined with template/graph/host/data-source info.
 */
function get_allowed_thresholds(string $sql_where = '', string $order_by = 'td.name', int|string $sql_limit = '', mixed &$total_rows = 0, int|string $user_id = 0, int|string $graph_id = 0, array $sql_params = []): array {
	$graph_id = (int) $graph_id;
	$clauses  = thold_allowed_sql_clauses($sql_where, $order_by, $sql_limit, $user_id, $graph_id, $sql_params);

	if ($clauses === false) {
		return [];
	}

	[$sql_where, $order_by, $sql_limit, $params, $user_id] = $clauses;

	$tholds_sql = ("SELECT
		td.*, dtd.rrd_step, tt.name AS template_name, dtr.data_source_name AS data_source,
		IF(IFNULL(td.`lastread`,'') = '',NULL,(td.`lastread` + 0.0)) AS `flastread`,
		IF(IFNULL(td.`oldvalue`,'') = '',NULL,(td.`oldvalue` + 0.0)) AS `foldvalue`,
		UNIX_TIMESTAMP() - UNIX_TIMESTAMP(lastchanged) AS `instate`
		FROM thold_data AS td
		INNER JOIN graph_local AS gl
		ON gl.id = td.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		LEFT JOIN thold_template AS tt
		ON tt.id = td.thold_template_id
		LEFT JOIN data_template_data AS dtd
		ON dtd.local_data_id = td.local_data_id
		LEFT JOIN data_template_rrd AS dtr
		ON dtr.id = td.data_template_rrd_id
		$sql_where
		$order_by
		$sql_limit");

	$tholds = db_fetch_assoc_prepared($tholds_sql, $params);

	$sql = "SELECT COUNT(*)
		FROM (
			SELECT td.id
			FROM thold_data AS td
			INNER JOIN graph_local AS gl
			ON gl.id=td.local_graph_id
			LEFT JOIN graph_templates AS gt
			ON gt.id=gl.graph_template_id
			LEFT JOIN host AS h
			ON h.id=gl.host_id
			LEFT JOIN thold_template AS tt
			ON tt.id=td.thold_template_id
			$sql_where
		) AS rower";

	if (function_exists('get_total_row_data') && $graph_id == 0) {
		$total_rows = get_total_row_data($user_id, $sql, $params, 'thold', 10);
	} else {
		$total_rows = db_fetch_cell_prepared($sql, $params);
	}

	return $tholds;
}

/**
 * get_allowed_threshold_logs - fetches the plugin_thold_log entries a user is permitted to see,
 * applying graph authentication policy filtering and optional caller-supplied WHERE/ORDER
 * BY/LIMIT clauses.
 *
 * @param string $sql_where Additional SQL WHERE conditions (without the WHERE keyword).
 * @param string $order_by SQL ORDER BY expression (without the ORDER BY keyword).
 * @param int|string $sql_limit SQL LIMIT clause contents (without the LIMIT keyword).
 * @param mixed &$total_rows Set to the total matching row count (ignoring $sql_limit).
 * @param int|string $user_id The user id to check permissions for; 0 uses the session user, -1 skips
 *   authentication entirely.
 * @param int|string $graph_id Optional graph id to restrict results to a single graph.
 * @param array $sql_params Bound parameters for any placeholders already present in $sql_where.
 *
 * @return array The matching plugin_thold_log rows, joined with threshold/graph/host info.
 */
function get_allowed_threshold_logs(string $sql_where = '', string $order_by = 'td.name', int|string $sql_limit = '', mixed &$total_rows = 0, int|string $user_id = 0, int|string $graph_id = 0, array $sql_params = []): array {
	$graph_id = (int) $graph_id;
	$clauses  = thold_allowed_sql_clauses($sql_where, $order_by, $sql_limit, $user_id, $graph_id, $sql_params);

	if ($clauses === false) {
		return [];
	}

	[$sql_where, $order_by, $sql_limit, $params, $user_id] = $clauses;

	$tholds = db_fetch_assoc_prepared("SELECT
		tl.`id`, tl.`time`, tl.`host_id`, tl.`local_graph_id`, tl.`threshold_id`,
		IF(IFNULL(tl.`threshold_value`,'')='',NULL,(tl.`threshold_value` + 0.0)) AS `threshold_value`,
		IF(IFNULL(tl.`current`,'')='',NULL,(tl.`current` + 0.0)) AS `current`, tl.`status`, tl.`type`,
		tl.`description`, h.description AS hdescription, td.name, gtg.title_cache
		FROM plugin_thold_log AS tl
		INNER JOIN thold_data AS td
		ON tl.threshold_id=td.id
		INNER JOIN graph_local AS gl
		ON gl.id=td.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id=gl.graph_template_id
		LEFT JOIN graph_templates_graph AS gtg
		ON gtg.local_graph_id=gl.id
		LEFT JOIN host AS h
		ON h.id=gl.host_id
		$sql_where
		$order_by
		$sql_limit", $params);

	$sql = "SELECT COUNT(*)
		FROM (
			SELECT tl.id
			FROM plugin_thold_log AS tl
			INNER JOIN thold_data AS td
			ON tl.threshold_id=td.id
			INNER JOIN graph_local AS gl
			ON gl.id=td.local_graph_id
			LEFT JOIN graph_templates AS gt
			ON gt.id=gl.graph_template_id
			LEFT JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id=gl.id
			LEFT JOIN host AS h
			ON h.id=gl.host_id
			$sql_where
		) AS rower";

	if (function_exists('get_total_row_data') && $graph_id == 0) {
		$total_rows = get_total_row_data($user_id, $sql, $params, 'thold_log', 10);
	} else {
		$total_rows = db_fetch_cell_prepared($sql, $params);
	}

	return $tholds;
}

/**
 * thold_get_state_filter - builds a SQL WHERE-clause fragment for the threshold list's 'state'
 * request-variable filter (All/Breached/Triggered/Enabled/Disabled/Ack Required, etc.).
 *
 * @param int|string|null $state Non-empty to apply the currently-selected 'state' request variable.
 *
 * @return string The SQL fragment for the selected state, or an empty string for 'All'/unset.
 */
function thold_get_state_filter(int|string|null $state): string {
	$statefilter = '';

	$breached_or_triggered = '((td.thold_enabled = "on" AND td.thold_per_enabled = "on") AND
				(td.thold_alert != 0 OR td.bl_alert > 0 OR ((td.thold_alert != 0 AND td.thold_fail_count >= td.thold_fail_trigger) OR (td.bl_alert > 0 AND td.bl_fail_count >= td.bl_fail_trigger))))';

	if ($state != '') {
		if (get_request_var('state') == '-1') { // All
			$statefilter = '';
		} elseif (get_request_var('state') == '0') { // Breached or Triggered
			$statefilter = $breached_or_triggered;
		} elseif (get_request_var('state') == '8') { // Breached, Triggered or Recently Recovered
			$statefilter = '(' . $breached_or_triggered . ' OR ' . thold_recently_recovered_sql() . ')';
		} elseif (get_request_var('state') == '108') { // Recently Recovered (status pill)
			$statefilter = thold_recently_recovered_sql();
		} elseif (get_request_var('state') == '7') { // Disabled at Template
			$statefilter = '(td.thold_enabled = "off")';
		} elseif (get_request_var('state') == '2') { // Enabled
			$statefilter = '(td.thold_enabled = "on" AND td.thold_per_enabled = "on")';
		} elseif (get_request_var('state') == '1') { // Breached
			$statefilter = '((td.thold_enabled = "on" AND td.thold_per_enabled = "on") AND (td.thold_alert != 0 OR td.bl_alert > 0))';
		} elseif (get_request_var('state') == '3') { // Triggered
			$statefilter = '((td.thold_enabled = "on" AND td.thold_per_enabled = "on") AND ((td.thold_alert != 0 AND td.thold_fail_count >= td.thold_fail_trigger) OR (td.bl_alert > 0 AND td.bl_fail_count >= td.bl_fail_trigger)))';
		} elseif (get_request_var('state') == '4') { // Ack Required
			$statefilter = '(td.acknowledgment = "on")';
		} elseif (get_request_var('state') == '5') { // Disabled at Thold
			$statefilter = '(td.thold_per_enabled = "")';
		} elseif (get_request_var('state') == '6') { // Disabled all together
			$statefilter = '(td.thold_per_enabled = "" OR td.thold_enabled = "off")';
		} elseif (get_request_var('state') == '105') { // Ok, without the rows shown as Recovered
			$statefilter = '(' . thold_severity_sql() . ' = 5 AND NOT ' . thold_recent_restoral_sql() . ')';
		} elseif (get_request_var('state') >= 101 && get_request_var('state') <= 107) { // Severity (status pill) 101=Alert .. 107=Disabled
			$statefilter = '(' . thold_severity_sql() . ' = ' . ((int) get_request_var('state') - 100) . ')';
		}
	}

	return $statefilter;
}

/**
 * thold_notify_list_state_filter - SQL condition (on thold_data aliased td) for the State filter of
 * a notification list's Thresholds tab. It stands beside other conditions, so an OR in it needs
 * parentheses of its own.
 *
 * @param int|string|null $state The state filter value.
 *
 * @return string The condition, or an empty string when every state is shown.
 */
function thold_notify_list_state_filter(int|string|null $state): string {
	switch ((string) $state) {
		case '0':
			return "td.thold_enabled = 'off'";
		case '1':
			return '(td.thold_alert != 0 OR td.bl_alert > 0)';
		case '2':
			return "td.thold_enabled = 'on'";
		case '3':
			return '((td.thold_alert != 0 AND td.thold_fail_count >= td.thold_fail_trigger) OR (td.bl_alert > 0 AND td.bl_fail_count >= td.bl_fail_trigger))';
		default:
			return '';
	}
}

/**
 * thold_recent_restoral_sql - SQL condition (on thold_data aliased td) that the threshold logged a
 * restoral within the Recent Time window.
 *
 * @return string
 */
function thold_recent_restoral_sql(): string {
	return 'EXISTS (SELECT 1 FROM plugin_thold_log AS tl
		WHERE tl.threshold_id = td.id
		AND tl.status IN (' . THOLD_LOG_RESTORAL_STATUSES . ')
		AND tl.time >= UNIX_TIMESTAMP() - ' . thold_recent_seconds() . ')';
}

/**
 * thold_recently_recovered_sql - SQL condition (on thold_data aliased td) for the rows shown with
 * the Recovered pill: the same Ok status the pill replaces (thold_severity_sql() rank 5), plus a
 * restoral within the Recent Time window.
 *
 * @return string
 */
function thold_recently_recovered_sql(): string {
	return '(' . thold_severity_sql() . ' = 5 AND ' . thold_recent_restoral_sql() . ')';
}

/**
 * thold_status_rank_sql - the Status column sort key: thold_severity_sql(), with Recovered ranked
 * between Notice (4) and Ok (5).
 *
 * @return string
 */
function thold_status_rank_sql(): string {
	return '(CASE WHEN ' . thold_recently_recovered_sql() . ' THEN 4.5 ELSE ' . thold_severity_sql() . ' END)';
}

/**
 * thold_get_event_times - for a page of thresholds, the time of each one's last logged breach and
 * of its last restoral inside the Recent Time window, from plugin_thold_log.
 *
 * @param array $ids Threshold ids.
 *
 * @return array threshold id => ['breach' => int|null, 'restoral' => int|null].
 */
function thold_get_event_times(array $ids): array {
	$ids = array_values(array_filter(array_map('intval', $ids)));

	if (!cacti_sizeof($ids)) {
		return [];
	}

	$rows = db_fetch_assoc_prepared('SELECT threshold_id,
		MAX(CASE WHEN status IN (' . THOLD_LOG_BREACH_STATUSES . ') THEN time END) AS breach,
		MAX(CASE WHEN status IN (' . THOLD_LOG_RESTORAL_STATUSES . ') AND time >= ? THEN time END) AS restoral
		FROM plugin_thold_log
		WHERE threshold_id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')
		GROUP BY threshold_id',
		array_merge([time() - thold_recent_seconds()], $ids));

	$times = [];

	foreach ($rows as $row) {
		$times[$row['threshold_id']] = [
			'breach'   => $row['breach'] === null ? null : (int) $row['breach'],
			'restoral' => $row['restoral'] === null ? null : (int) $row['restoral'],
		];
	}

	return $times;
}

/**
 * is_thold_allowed_graph - checks whether the current user is permitted to view the graph a
 * threshold belongs to. An empty graph id is never permitted.
 *
 * @param int|string|null $local_graph_id The local graph id to check.
 *
 * @return bool True if the current user is permitted to view the graph.
 */
function is_thold_allowed_graph(int|string|null $local_graph_id): bool {
	if (empty($local_graph_id)) {
		return false;
	}

	return is_graph_allowed($local_graph_id);
}

/**
 * thold_resolve_graph_id - returns the graph a threshold is checked against: the graph stored on
 * its row, or, when the row has none, the first graph that displays its data source.
 *
 * @param int|string|null $local_graph_id The graph id stored on the threshold, if any.
 * @param int|string|null $local_data_id  The data source the threshold watches, if any.
 *
 * @return int The local graph id, or 0 when none resolves.
 */
function thold_resolve_graph_id(int|string|null $local_graph_id, int|string|null $local_data_id): int {
	if (!empty($local_graph_id)) {
		return (int) $local_graph_id;
	}

	if (empty($local_data_id)) {
		return 0;
	}

	return (int) db_fetch_cell_prepared('SELECT gti.local_graph_id
		FROM graph_templates_item AS gti
		INNER JOIN data_template_rrd AS dtr
		ON dtr.id = gti.task_item_id
		WHERE dtr.local_data_id = ?
		AND gti.local_graph_id > 0
		LIMIT 1',
		[$local_data_id]);
}

/**
 * thold_threshold_graph_id - returns the graph an existing threshold is checked against.
 *
 * @param int|string|null $id The threshold id.
 *
 * @return int The local graph id, or 0 when the threshold is not found or no graph resolves.
 */
function thold_threshold_graph_id(int|string|null $id): int {
	$row = db_fetch_row_prepared('SELECT local_graph_id, local_data_id
		FROM thold_data
		WHERE id = ?',
		[$id]);

	if (!cacti_sizeof($row)) {
		return 0;
	}

	return thold_resolve_graph_id($row['local_graph_id'], $row['local_data_id']);
}

/**
 * is_thold_allowed - checks whether the current user is permitted to view the graph a threshold
 * belongs to, resolved from the threshold id.
 *
 * @param int|string|null $id The threshold id to check.
 *
 * @return bool True if the current user is permitted to view the threshold's graph.
 */
function is_thold_allowed(int|string|null $id): bool {
	return is_thold_allowed_graph(thold_threshold_graph_id($id));
}

/**
 * thold_data_source_on_graph - checks whether a graph displays any item of a data source.
 *
 * @param int|string|null $local_data_id  The data source id.
 * @param int|string|null $local_graph_id The local graph id.
 *
 * @return bool True if the graph displays the data source.
 */
function thold_data_source_on_graph(int|string|null $local_data_id, int|string|null $local_graph_id): bool {
	if (empty($local_data_id) || empty($local_graph_id)) {
		return false;
	}

	return (int) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM graph_templates_item AS gti
		INNER JOIN data_template_rrd AS dtr
		ON dtr.id = gti.task_item_id
		WHERE dtr.local_data_id = ?
		AND gti.local_graph_id = ?',
		[$local_data_id, $local_graph_id]) > 0;
}

/**
 * thold_data_source_graph_ids - returns the graphs that draw any item of a data source.
 *
 * @param int|string|null $local_data_id The data source id.
 *
 * @return array<int, int> The local graph ids.
 */
function thold_data_source_graph_ids(int|string|null $local_data_id): array {
	if (empty($local_data_id)) {
		return [];
	}

	return array_map('intval', array_column(db_fetch_assoc_prepared('SELECT DISTINCT gti.local_graph_id
		FROM graph_templates_item AS gti
		INNER JOIN data_template_rrd AS dtr
		ON dtr.id = gti.task_item_id
		WHERE dtr.local_data_id = ?
		AND gti.local_graph_id > 0',
		[$local_data_id]), 'local_graph_id'));
}

/**
 * thold_edit_allowed - checks whether the current user may open the threshold edit form for a
 * threshold row. An existing threshold is checked against its own graph. A new threshold is
 * checked against the requested graph (or the graph of the requested data source); that graph
 * must draw the data source, and a chosen item must belong to it. The form itself picks the
 * data source's first item when none is given, and offers every graph of the data source, so
 * the graph need not draw the chosen item itself.
 *
 * @param array $thold_data The threshold row, or the request values for a new threshold.
 *
 * @return bool True if the current user may open the form.
 */
function thold_edit_allowed(array $thold_data): bool {
	$graph_id = thold_resolve_graph_id($thold_data['local_graph_id'] ?? 0, $thold_data['local_data_id'] ?? 0);

	if (!is_thold_allowed_graph($graph_id)) {
		return false;
	}

	if (empty($thold_data['id'])) {
		$data_id = (int) ($thold_data['local_data_id'] ?? 0);
		$item_id = $thold_data['data_template_rrd_id'] ?? 0;

		if (!empty($item_id)) {
			// A chosen item must belong to the requested data source, which the form describes.
			$item_data_id = (int) db_fetch_cell_prepared('SELECT local_data_id
				FROM data_template_rrd
				WHERE id = ?',
				[$item_id]);

			if ($data_id > 0 && $item_data_id !== $data_id) {
				return false;
			}

			$data_id = $item_data_id;
		}

		if (!thold_data_source_on_graph($data_id, $graph_id)) {
			return false;
		}
	}

	return true;
}

/**
 * thold_severity_sql - returns a SQL expression (over the `thold_data td` alias) that computes a
 * threshold's status as a legend-order rank, mirroring get_thold_severity(): 1=Alert,
 * 2=Baseline Alert, 3=Warning, 4=Notice, 5=Ok, 6=Acknowledgment, 7=Disabled. Used to make the
 * status-pill column sortable and to drive the severity options in the Status filter.
 *
 * @return string The CASE expression (parenthesised, no alias) for use in ORDER BY / WHERE.
 */
function thold_severity_sql(): string {
	return <<<'SQL'
(CASE
	WHEN ((td.template_enabled = 'on' AND td.thold_enabled = 'off') OR td.thold_per_enabled = '') THEN 7
	WHEN td.thold_type = 0 THEN (CASE
		WHEN td.thold_alert != 0 THEN (CASE
			WHEN (td.thold_hi != '' OR td.thold_low != '') THEN (CASE
				WHEN td.thold_fail_count >= td.thold_fail_trigger THEN 1
				WHEN (td.thold_hi != '' AND (td.lastread + 0.0) > (td.thold_hi + 0.0) AND td.thold_fail_trigger = 0) THEN 1
				WHEN (td.thold_low != '' AND (td.lastread + 0.0) < (td.thold_low + 0.0) AND td.thold_fail_trigger = 0) THEN 1
				WHEN (td.thold_warning_hi != '' OR td.thold_warning_low != '') THEN (CASE
					WHEN td.thold_warning_fail_count >= td.thold_warning_fail_trigger THEN 3
					WHEN (td.thold_warning_hi != '' AND (td.lastread + 0.0) > (td.thold_warning_hi + 0.0) AND td.thold_warning_fail_trigger = 0) THEN 3
					WHEN (td.thold_warning_low != '' AND (td.lastread + 0.0) < (td.thold_warning_low + 0.0) AND td.thold_warning_fail_trigger = 0) THEN 3
					ELSE 4 END)
				ELSE 4 END)
			WHEN (td.thold_warning_hi != '' OR td.thold_warning_low != '') THEN (CASE
				WHEN td.thold_warning_fail_count >= td.thold_warning_fail_trigger THEN 3
				WHEN (td.thold_warning_hi != '' AND (td.lastread + 0.0) > (td.thold_warning_hi + 0.0) AND td.thold_warning_fail_trigger = 0) THEN 3
				WHEN (td.thold_warning_low != '' AND (td.lastread + 0.0) < (td.thold_warning_low + 0.0) AND td.thold_warning_fail_trigger = 0) THEN 3
				ELSE 4 END)
			ELSE 5 END)
		WHEN td.acknowledgment = 'on' THEN 6
		ELSE 5 END)
	WHEN td.thold_type = 1 THEN (CASE
		WHEN td.bl_alert IN (1, 2) THEN (CASE WHEN td.bl_fail_count >= td.bl_fail_trigger THEN 2 ELSE 4 END)
		WHEN td.acknowledgment = 'on' THEN 6
		ELSE 5 END)
	WHEN td.thold_type = 2 THEN (CASE
		WHEN td.thold_alert != 0 THEN (CASE
			WHEN (td.time_hi != '' OR td.time_low != '') THEN (CASE
				WHEN td.thold_fail_count >= td.time_fail_trigger THEN 1
				WHEN (td.time_hi != '' AND (td.lastread + 0.0) > (td.time_hi + 0.0) AND td.time_fail_trigger = 0) THEN 1
				WHEN (td.time_low != '' AND (td.lastread + 0.0) < (td.time_low + 0.0) AND td.time_fail_trigger = 0) THEN 1
				WHEN (td.time_warning_hi != '' OR td.time_warning_low NOT IN ('', '0')) THEN (CASE
					WHEN td.thold_warning_fail_count >= td.time_warning_fail_trigger THEN 3
					WHEN (td.time_warning_hi != '' AND (td.lastread + 0.0) > (td.time_warning_hi + 0.0) AND td.time_warning_fail_trigger = 0) THEN 3
					WHEN (td.time_warning_low != '' AND (td.lastread + 0.0) < (td.time_warning_low + 0.0) AND td.time_warning_fail_trigger = 0) THEN 3
					ELSE 4 END)
				ELSE 4 END)
			WHEN (td.time_warning_hi != '' OR td.time_warning_low NOT IN ('', '0')) THEN (CASE
				WHEN td.thold_warning_fail_count >= td.time_warning_fail_trigger THEN 3
				WHEN (td.time_warning_hi != '' AND (td.lastread + 0.0) > (td.time_warning_hi + 0.0) AND td.time_warning_fail_trigger = 0) THEN 3
				WHEN (td.time_warning_low != '' AND (td.lastread + 0.0) < (td.time_warning_low + 0.0) AND td.time_warning_fail_trigger = 0) THEN 3
				ELSE 4 END)
			ELSE 5 END)
		WHEN td.acknowledgment = 'on' THEN 6
		ELSE 5 END)
	ELSE 5 END)
SQL;
}

/**
 * thold_get_allowed_devices - fetches the devices a user is permitted to see (via their graph
 * permissions), applying graph authentication policy filtering and optional caller-supplied
 * WHERE/ORDER BY/LIMIT clauses.
 *
 * @param string $sql_where Additional SQL WHERE conditions (without the WHERE keyword).
 * @param string $order_by SQL ORDER BY expression (without the ORDER BY keyword).
 * @param int|string $sql_limit SQL LIMIT clause contents (without the LIMIT keyword).
 * @param mixed &$total_rows Set to the total matching row count (ignoring $sql_limit).
 * @param int|string $user_id The user id to check permissions for; 0 uses the session user, -1 skips
 *   authentication entirely.
 * @param int|string $device_id Optional device id to restrict results to a single device.
 *
 * @return array The matching host rows, including computed graph/data-source counts and instate.
 */
function thold_get_allowed_devices(string $sql_where = '', string $order_by = 'description', int|string $sql_limit = '', mixed &$total_rows = 0, int|string $user_id = 0, int|string $device_id = 0): array {
	if ($user_id == -1) {
		$auth_method = 0;
	} else {
		$auth_method = read_config_option('auth_method');
	}

	if ($user_id == 0) {
		if (isset($_SESSION['sess_user_id'])) {
			$user_id = $_SESSION['sess_user_id'];
		} else {
			return [];
		}
	}

	$simple_perms = get_simple_device_perms($user_id);

	$init_rows = $total_rows;

	$host_list = [];

	if ($sql_limit != '' && $sql_limit != -1) {
		$sql_limit = "LIMIT $sql_limit";
	} else {
		$sql_limit = '';
	}

	if ($order_by != '') {
		$order_by = "ORDER BY $order_by";
	}

	// The caller's condition may hold an OR; every condition added below must hold as well.
	if ($sql_where != '') {
		$sql_where = "($sql_where)";
	}

	if (read_user_setting('hide_disabled') == 'on') {
		$sql_where .= ($sql_where != '' ? ' AND' : '') . ' (h.disabled = "" OR h.disabled IS NULL)';
	}

	if ($sql_where != '') {
		$sql_where = "WHERE $sql_where";
	}

	if ($device_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . ' h.id = ' . (int) $device_id;
	}

	$graph_auth_method = read_config_option('graph_auth_method');

	$poller_interval = read_config_option('poller_interval');

	// get policies for all groups and user
	$policies = get_policies($user_id);

	if (!$simple_perms && $auth_method != 0) {
		$sql_where = get_policy_where($graph_auth_method, $policies, $sql_where);
	}

	if (db_column_exists('host', 'graphs')) {
		$host_list = db_fetch_assoc("SELECT h1.*, graphs, data_sources,
			CAST(IF(availability_method = 0, '0',
				IF(status_event_count > 0 AND status IN (1, 2), status_event_count*$poller_interval,
				IF(UNIX_TIMESTAMP(status_rec_date) < 943916400 AND status IN (0, 3), total_polls*$poller_interval,
				IF(UNIX_TIMESTAMP(status_rec_date) > 943916400, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(status_rec_date),
				IF(snmp_sysUptimeInstance>0 AND snmp_version > 0, snmp_sysUptimeInstance/100, UNIX_TIMESTAMP()
			))))) AS unsigned) AS instate
			FROM host AS h1
			INNER JOIN (
				SELECT DISTINCT id
				FROM (
					SELECT h.id
					FROM host AS h
					LEFT JOIN graph_local AS gl
					ON h.id = gl.host_id
					LEFT JOIN graph_templates AS gt
					ON gt.id = gl.graph_template_id
					LEFT JOIN host_template AS ht
					ON h.host_template_id = ht.id
					$sql_where
				) AS rs1
			) AS rs2
			ON rs2.id = h1.id
			$order_by
			$sql_limit"
		);

		$sql = "SELECT COUNT(DISTINCT id)
			FROM (
				SELECT h.id
				FROM host AS h
				LEFT JOIN graph_local AS gl
				ON h.id = gl.host_id
				LEFT JOIN graph_templates AS gt
				ON gt.id = gl.graph_template_id
				LEFT JOIN host_template AS ht
				ON h.host_template_id = ht.id
				$sql_where
			) AS rower";
	} else {
		$host_list = db_fetch_assoc("SELECT h1.*, graphs, data_sources,
			CAST(IF(availability_method = 0, '0',
				IF(status_event_count > 0 AND status IN (1, 2), status_event_count*$poller_interval,
				IF(UNIX_TIMESTAMP(status_rec_date) < 943916400 AND status IN (0, 3), total_polls*$poller_interval,
				IF(UNIX_TIMESTAMP(status_rec_date) > 943916400, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(status_rec_date),
				IF(snmp_sysUptimeInstance>0 AND snmp_version > 0, snmp_sysUptimeInstance/100, UNIX_TIMESTAMP()
			))))) AS unsigned) AS instate
			FROM host AS h1
			INNER JOIN (
				SELECT DISTINCT id
				FROM (
					SELECT h.id
					FROM host AS h
					LEFT JOIN graph_local AS gl
					ON h.id = gl.host_id
					LEFT JOIN graph_templates AS gt
					ON gt.id = gl.graph_template_id
					LEFT JOIN host_template AS ht
					ON h.host_template_id = ht.id
					$sql_where
				) AS rs1
			) AS rs2
			ON rs2.id = h1.id
			LEFT JOIN (SELECT host_id, COUNT(*) AS graphs FROM graph_local GROUP BY host_id) AS gl
			ON h1.id = gl.host_id
			LEFT JOIN (SELECT host_id, COUNT(*) AS data_sources FROM data_local GROUP BY host_id) AS dl
			ON h1.id = dl.host_id
			$order_by
			$sql_limit"
		);

		$sql = "SELECT COUNT(DISTINCT id)
			FROM (
				SELECT h.id
				FROM host AS h
				LEFT JOIN graph_local AS gl
				ON h.id = gl.host_id
				LEFT JOIN graph_templates AS gt
				ON gt.id = gl.graph_template_id
				LEFT JOIN host_template AS ht
				ON h.host_template_id = ht.id
				$sql_where
			) AS rower";
	}

	// Device state can change between poll cycles without a Thold notification.
	$total_rows = db_fetch_cell($sql);

	return $host_list;
}

/**
 * Quote a user-supplied value for use as the operand of an RLIKE comparison.
 *
 * Cacti 1.2.31 added db_qstr_rlike() as the remediation for GHSA-69gg-xrh3-gp82:
 * on top of quoting, it caps the operand at 255 bytes and strips the alternation
 * and quantifier characters that made the regular expression a denial-of-service
 * vector. The plugin still supports 1.2.25, which predates that helper, so fall
 * back to plain quoting there.
 *
 * @param string $value Raw filter value.
 *
 * @return string RLIKE operator and quoted operand, ready to concatenate.
 */
function thold_rlike_clause(string $value): string {
	if (function_exists('db_qstr_rlike')) {
		return db_qstr_rlike($value);
	}

	return 'RLIKE ' . db_qstr($value);
}
