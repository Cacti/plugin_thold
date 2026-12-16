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

/**
 * Read a prepared statement and keep driver errors inside the plugin.
 *
 * @param string $sql    Internal query.
 * @param array  $params Bound values.
 *
 * @return list<array<string,mixed>>
 */
function thold_api_rows(string $sql, array $params = []): array {
	try {
		$rows = db_fetch_assoc_prepared($sql, $params, false);
	} catch (Throwable) {
		throw new RuntimeException('UNAVAILABLE');
	}

	if (!is_array($rows)) {
		throw new RuntimeException('UNAVAILABLE');
	}

	return array_values($rows);
}

/**
 * Abort the enclosing transaction on any failed write.
 *
 * @param string $sql    Internal statement.
 * @param array  $params Bound values.
 *
 * @return void
 */
function thold_api_write(string $sql, array $params): void {
	if (!db_execute_prepared($sql, $params, false)) {
		throw new RuntimeException('UNAVAILABLE');
	}
}

/**
 * Execute one bounded unit. Do not roll back a caller's transaction on a failed begin.
 *
 * @param callable $operation Work to run under the lock.
 *
 * @return mixed Committed result.
 */
function thold_api_transaction(callable $operation): mixed {
	$active = false;

	try {
		if (!db_begin_transaction()) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$active = true;
		$result = $operation();

		if (!db_commit_transaction()) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return $result;
	} catch (Throwable $e) {
		if ($active) {
			try {
				db_rollback_transaction();
			} catch (Throwable) {
				throw new RuntimeException('UNAVAILABLE');
			}
		}

		if ($e instanceof InvalidArgumentException && $e->getMessage() === 'INVALID_ARGUMENT') {
			throw $e;
		}

		if ($e instanceof RuntimeException && in_array($e->getMessage(), ['NOT_FOUND', 'FORBIDDEN', 'SAMPLE_CONFLICT', 'STALE_EVENT', 'EXPIRED'], true)) {
			throw $e;
		}

		throw new RuntimeException('UNAVAILABLE');
	}
}

/**
 * Fail closed when an account, realm or graph policy denies access.
 *
 * @param bool|array $allowed Account status or the resolved graph policy.
 * @phpstan-assert !false $allowed
 *
 * @return void
 */
function thold_api_require_permission(bool|array $allowed): void {
	if (!$allowed) {
		throw new RuntimeException('FORBIDDEN');
	}
}

/**
 * Require viewer access, plus the specified management realm for a write.
 *
 * @param array  $context Trusted caller.
 * @param string $realm   Optional additional Thold realm.
 *
 * @return int Authorized user ID.
 */
function thold_api_viewer(array $context, string $realm = ''): int {
	$user = thold_api_user($context);

	try {
		$allowed = thold_mcp_can_view($user) && db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id = ? AND enabled = 'on'", [$user]);

		if ($allowed && $realm !== '') {
			$id      = (int) db_fetch_cell_prepared('SELECT id FROM plugin_realms WHERE plugin = ? AND FIND_IN_SET(?, file)', ['thold', $realm]);
			$allowed = $id > 0 && is_realm_allowed($id + 100, $user);
		}
	} catch (Throwable) {
		throw new RuntimeException('UNAVAILABLE');
	}

	thold_api_require_permission($allowed);

	return $user;
}

/**
 * Validate bounded, numeric pagination filters.
 *
 * @param array $filter  Supplied cursor and selectors.
 * @param array $allowed Supported selector names.
 *
 * @return void
 */
function thold_api_page(array $filter, array $allowed): void {
	if (array_diff_key($filter, array_flip(array_merge(['after', 'limit'], $allowed))) || ($filter['limit'] ?? 0) > 500) {
		throw new InvalidArgumentException('INVALID_ARGUMENT');
	}

	foreach ($filter as $key => $value) {
		if (!is_int($value) || $value < (in_array($key, ['after', 'since', 'until'], true) ? 0 : 1)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}
	}
}

/**
 * Page under the same graph policy as the Threshold Status view. Apply the
 * policy before the cursor and limit so neither IDs nor counts reveal hidden rows.
 *
 * @param array $context Trusted caller.
 * @param array $filter  Numeric filters and cursor.
 * @param bool  $events  Select history instead of current definitions.
 *
 * @return array{items: list<array<string,mixed>>, next: int|null}
 */
function thold_api_select_page(array $context, array $filter, bool $events): array {
	$columns = ['device_id' => 'h.id', 'graph_id' => 'gl.id', 'data_source_id' => 'td.local_data_id'];

	if ($events) {
		$columns += ['threshold_id' => 'td.id', 'since' => 'l.time', 'until' => 'l.time', 'before' => 'l.id'];
	}

	thold_api_page($filter, array_keys($columns));

	if (isset($filter['since'], $filter['until']) && $filter['since'] > $filter['until']) {
		throw new InvalidArgumentException('INVALID_ARGUMENT');
	}

	$user   = thold_api_viewer($context);
	$limit  = $filter['limit'] ?? 50;
	$id     = $events ? 'l.id' : 'td.id';
	$where  = ["$id > ?", "h.deleted = ''"];

	if (read_user_setting('hide_disabled', false, false, $user) === 'on') {
		$where[] = "h.disabled = ''";
	}

	$params = [$filter['after'] ?? 0];

	if (isset($context['poller_id'])) {
		$where[]  = 'h.poller_id = ?';
		$params[] = $context['poller_id'];
	}

	foreach ($columns as $name => $column) {
		if (isset($filter[$name])) {
			$where[]  = $column . match ($name) {
				'since'  => ' >= ?',
				'until'  => ' <= ?',
				'before' => ' < ?',
				default  => ' = ?'
			};
			$params[] = $filter[$name];
		}
	}

	$clauses = thold_allowed_sql_clauses(implode(' AND ', $where), $id . (isset($filter['before']) ? ' DESC' : ''), $limit + 1, $user, 0, $params);

	thold_api_require_permission($clauses);

	[$where, $order, $size, $params] = $clauses;
	$sql                             = $events
		? 'SELECT l.id, l.time, l.status, l.type, l.threshold_id, l.current, l.threshold_value, l.description, l.local_graph_id,
			gl.id AS graph_id, h.id AS device_id
			FROM plugin_thold_log AS l
			INNER JOIN thold_data AS td ON td.id = l.threshold_id AND l.local_graph_id = td.local_graph_id AND l.host_id = td.host_id'
		: 'SELECT td.id, td.local_graph_id, td.host_id, td.local_data_id, td.name_cache, td.thold_template_id,
			td.thold_type, td.thold_per_enabled, h.poller_id, td.name_cache AS name, td.local_data_id AS data_source_id, td.thold_template_id AS template_id,
			td.template_enabled, td.thold_enabled, gl.id AS graph_id, h.id AS device_id
			FROM thold_data AS td';

	$items = thold_api_rows($sql . "
		INNER JOIN graph_local AS gl ON gl.id = td.local_graph_id
		INNER JOIN host AS h ON h.id = gl.host_id AND h.id = td.host_id
		INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = gl.id
		LEFT JOIN graph_templates AS gt ON gt.id = gl.graph_template_id
		$where $order $size", $params);
	$next = null;

	if (cacti_sizeof($items) > $limit) {
		array_pop($items);
		$next = (int) $items[$limit - 1]['id'];
	}

	return ['items' => $items, 'next' => $next];
}

final class TholdEventApi {
	/**
	 * Read a device's events in descending ID order, with an exclusive end time.
	 *
	 * @param array $context Trusted caller.
	 * @param int   $device  Device ID.
	 * @param int   $since   Inclusive start second.
	 * @param int   $until   Exclusive end second.
	 * @param int   $before  Exclusive event ID cursor or zero.
	 * @param int   $limit   Maximum rows to return.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function byDevice(array $context, int $device, int $since, int $until, int $before = 0, int $limit = 100): array {
		return self::range($context, ['device_id' => $device], $since, $until, $before, $limit);
	}

	/**
	 * Read an authorized threshold's events in descending ID order.
	 *
	 * @param array $context Trusted caller.
	 * @param int   $id      Threshold ID.
	 * @param int   $since   Inclusive start second.
	 * @param int   $until   Exclusive end second.
	 * @param int   $before  Exclusive event ID cursor or zero.
	 * @param int   $limit   Maximum rows to return.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function history(array $context, int $id, int $since, int $until, int $before = 0, int $limit = 100): array {
		TholdThresholdApi::get($context, $id);

		return self::range($context, ['threshold_id' => $id], $since, $until, $before, $limit);
	}

	/**
	 * Validate a half-open interval and map it to the common page query.
	 *
	 * @param array $context Trusted caller.
	 * @param array $filter  Numeric selectors.
	 * @param int   $since   Inclusive start second.
	 * @param int   $until   Exclusive end second.
	 * @param int   $before  Exclusive event ID cursor or zero.
	 * @param int   $limit   Maximum rows to return.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function range(array $context, array $filter, int $since, int $until, int $before, int $limit): array {
		if ($since < 0 || $until <= $since || $before < 0) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return self::page($context, $filter + ['since' => $since, 'until' => $until - 1,
			'before'                                      => $before ?: PHP_INT_MAX, 'limit' => $limit])['items'];
	}

	/**
	 * Read an authorized log page in stable event ID order.
	 *
	 * @param array $context Trusted caller.
	 * @param array $filter  Optional selectors, inclusive Unix seconds and cursor.
	 *
	 * @return array{items: list<array<string,mixed>>, next: int|null}
	 */
	public static function page(array $context, array $filter = []): array {
		return thold_api_select_page($context, $filter, true);
	}
}

final class TholdStateApi {
	/**
	 * Read a fresh state, including the current or most recent event and elapsed seconds.
	 *
	 * @param array $context Trusted caller.
	 * @param int   $id      Threshold ID.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(array $context, int $id): array {
		$row = TholdThresholdApi::get($context, $id);

		$active = $row['state']['thold_alert'] > 0;

		return $row['state'] + [
			'state'           => $row['state'],
			'episode'         => $active ? thold_api_episode($id, $row['lastchanged'], $row['event_id']) : null,
			'last_changed'    => $row['lastchanged'],
			'acknowledgment'  => $row['ack_required'] ? 'on' : '',
			'value'           => $row['lastread'],
			'last_evaluation' => $row['last_evaluation'],
			'active'          => $active,
			'duration'        => $active ? $row['duration'] : 0,
			'event_id'        => $row['event_id'],
			'recovered'       => !$active && ($row['previous_alert'] || in_array($row['event_status'], [ST_RESTORAL, ST_NOTIFYRS], true)),
			'ack_required'    => $row['ack_required']
		];
	}
}

final class TholdNotificationApi {
	/**
	 * Publish a terminal failure only on a change from pending to failed.
	 * @param  array<string,mixed> $context
	 * @param  int                 $id       Threshold ID.
	 * @param  list<int>           $previous
	 * @return list<int>
	 */
	public static function publishFailures(array $context, int $id, array $previous): array {
		$failed = [];

		foreach (self::attempts($context, $id)['attempts'] as $row) {
			if ($row['event_processed'] && $row['error_code'] > 0) {
				$key      = (int) $row['id'];
				$failed[] = $key;

				if (!in_array($key, $previous, true)) {
					thold_api_emit('thold_notification_failed', [
						'event_id' => $key, 'threshold_id' => $id, 'user_id' => $context['user_id'], 'timestamp' => time()
					]);
				}
			}
		}

		return $failed;
	}

	/**
	 * Return the collector's queue totals under the existing queue realm.
	 *
	 * @param array $context Trusted caller.
	 *
	 * @return array<string,int> Five exclusive buckets.
	 */
	public static function counts(array $context): array {
		thold_api_viewer($context, 'notify_queue.php');
		$selector = isset($context['poller_id']) ? 'host_id IN (SELECT id FROM host WHERE poller_id = ?)' : '1 = 1';

		return self::summary($selector, isset($context['poller_id']) ? [$context['poller_id']] : [])['counts'];
	}

	/**
	 * Inspect the last hundred attempts without exposing addresses or bodies.
	 *
	 * @param array $context Trusted caller.
	 * @param int   $id      Threshold ID.
	 *
	 * @return array<string,mixed> List IDs and attempts.
	 */
	public static function attempts(array $context, int $id): array {
		thold_api_viewer($context, 'notify_queue.php');
		$row = TholdThresholdApi::get($context, $id);

		return ['alert_list' => $row['routing']['alert'], 'warning_list' => $row['routing']['warning'],
			'attempts'          => thold_api_rows("SELECT id, topic, notification_list_id, attempt_count, next_attempt, event_processed, error_code
				FROM notification_queue WHERE object_id = ? AND host_id = ? AND topic IN ('thold_mail','thold_cmd')
				ORDER BY id DESC LIMIT 100", [$id, $row['device_id']])];
	}

	/**
	 * Read aggregate queue state for one authorized threshold without claiming or fetching bodies.
	 *
	 * @param array $context Trusted caller.
	 * @param int   $id      Threshold ID.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(array $context, int $id): array {
		$row = TholdThresholdApi::get($context, $id);
		thold_api_viewer($context, 'notify_queue.php');

		return ['routing' => $row['routing']] + self::summary("object_id = ? AND host_id = ? AND topic IN ('thold_mail','thold_cmd')",
			[$id, $row['device_id']]);
	}

	/**
	 * Read totals for the fixed selector chosen by the authorized operation.
	 *
	 * @param string $selector Internal queue filter.
	 * @param array  $params   Bound scope.
	 *
	 * @return array<string,mixed>
	 */
	private static function summary(string $selector, array $params): array {
		$items = thold_api_rows("SELECT
			CASE WHEN event_processed <> 0 AND error_code <> 0 THEN 'failed'
				WHEN event_processed <> 0 THEN 'completed'
				WHEN process_id <> 0 THEN 'claimed'
				WHEN attempt_count > 0 OR next_attempt IS NOT NULL THEN 'retrying'
				ELSE 'pending' END AS bucket,
			COUNT(*) AS total, SUM(attempt_count) AS attempts, MIN(next_attempt) AS next_attempt
			FROM notification_queue
			WHERE $selector
			GROUP BY bucket", $params);

		$counts   = ['pending' => 0, 'claimed' => 0, 'retrying' => 0, 'failed' => 0, 'completed' => 0];
		$attempts = 0;
		$retry    = null;

		foreach ($items as $item) {
			$counts[$item['bucket']] = (int) $item['total'];
			$attempts += (int) $item['attempts'];

			if ($item['bucket'] === 'retrying') {
				$retry = $item['next_attempt'];
			}
		}

		return ['counts' => $counts, 'attempts' => $attempts, 'next_attempt' => $retry];
	}
}

/**
 * Distinguish rebreaches even when lastchanged has only second precision.
 *
 * @param int         $id      Threshold ID.
 * @param string|null $changed Last change time.
 * @param int         $event   Latest event ID.
 *
 * @return string Opaque episode hash.
 */
function thold_api_episode(int $id, ?string $changed, int $event): string {
	return hash('sha256', implode(':', [$id, $changed, $event]));
}

final class TholdAcknowledgmentApi {
	/**
	 * Apply a change to the exact episode returned by the state adapter.
	 *
	 * @param array  $context Trusted caller.
	 * @param int    $id      Threshold ID.
	 * @param string $episode Current episode hash.
	 * @param string $action  acknowledge, suspend or resume.
	 * @param string $reason  Audit reason.
	 *
	 * @return int Audit event ID.
	 */
	public static function change(array $context, int $id, string $episode, string $action, string $reason): int {
		return self::apply($context, $id, $episode, $reason, $action)['event_id'];
	}

	/**
	 * Act on the latest breach only. Lock the threshold before checking the
	 * event and recording the acting principal. The hook runs after commit.
	 *
	 * @param array      $context Trusted caller.
	 * @param int        $id      Threshold ID.
	 * @param int|string $event   Expected current breach event ID or episode hash.
	 * @param string     $reason  Operator's explanation.
	 * @param string     $action  acknowledge, suspend or resume.
	 *
	 * @return array<string,mixed>
	 */
	public static function apply(array $context, int $id, int|string $event, string $reason, string $action = 'acknowledge'): array {
		if ($id < 1 || (is_int($event) ? $event < 1 : strlen($event) !== 64) || trim($reason) === '' || strlen($reason) > 160 || !in_array($action, ['acknowledge', 'suspend', 'resume'], true)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$result = thold_api_transaction(static function () use ($context, $id, $event, $action, $reason) {
			$user = thold_api_viewer($context, 'thold.php');
			$rows = thold_api_rows('SELECT td.local_graph_id, td.host_id, td.reset_ack, td.acknowledgment, td.lastchanged,
				td.thold_alert, td.bl_alert, td.lastread, h.poller_id
				FROM thold_data AS td
				INNER JOIN graph_local AS gl ON gl.id = td.local_graph_id AND gl.host_id = td.host_id
				INNER JOIN host AS h ON h.id = td.host_id
				WHERE td.id = ? FOR UPDATE', [$id]);
			$row = $rows[0] ?? null;

			if (!$row || (isset($context['poller_id']) && $context['poller_id'] !== (int) $row['poller_id'])
				|| !is_graph_allowed((int) $row['local_graph_id'], $user)) {
				throw new RuntimeException('NOT_FOUND');
			}

			$latest = thold_api_rows('SELECT id, status FROM plugin_thold_log
				WHERE threshold_id = ? AND local_graph_id = ? AND status <> 99 ORDER BY id DESC LIMIT 1 FOR UPDATE', [$id, $row['local_graph_id']]);
			$target = $action === 'resume' ? 'on' : '';

			thold_api_require_permission($action === 'acknowledge' || $row['reset_ack'] === 'on');

			$current  = (int) ($latest[0]['id'] ?? 0);
			$expected = is_int($event) ? $current : thold_api_episode($id, $row['lastchanged'], $current);

			if ($expected !== $event || in_array((int) ($latest[0]['status'] ?? -1), [ST_RESTORAL, ST_NOTIFYRS], true)
				|| max((int) $row['thold_alert'], (int) $row['bl_alert']) < 1 || $row['acknowledgment'] === $target) {
				throw new RuntimeException('STALE_EVENT');
			}

			$now = time();
			thold_api_write('UPDATE thold_data SET acknowledgment = ? WHERE id = ?', [$target, $id]);

			if (db_affected_rows() !== 1) {
				throw new RuntimeException('STALE_EVENT');
			}

			thold_api_write('INSERT INTO plugin_thold_log (time, host_id, local_graph_id, threshold_id, current, status, type, description)
				VALUES (?, ?, ?, ?, ?, 99, 99, ?)', [$now, $row['host_id'], $row['local_graph_id'], $id, $row['lastread'] ?? '',
					"$action by user $user event=$current $reason"]);

			return ['event_id' => thold_api_insert_id(), 'threshold_id' => $id, 'breach_id' => $current, 'timestamp' => $now,
				'user_id'         => $user, 'action' => $action];
		});

		thold_api_emit('thold_threshold_acknowledged', $result);

		return $result;
	}
}

final class TholdTemplateApi {
	/**
	 * Preview threshold bounds and trigger differences without applying them.
	 *
	 * @param array    $context  Trusted caller.
	 * @param int      $id       Threshold ID.
	 * @param int|null $template Optional expected template ID.
	 *
	 * @return array<string,mixed>
	 */
	public static function preview(array $context, int $id, ?int $template = null): array {
		$row = TholdThresholdApi::get($context, $id);
		thold_api_viewer($context, 'thold_templates.php');

		if ($template !== null && $template !== $row['template_id']) {
			throw new RuntimeException('NOT_FOUND');
		}

		if (!$row['template_id']) {
			return ['template_id' => null, 'controlled' => false, 'differences' => []];
		}

		$fields = thold_api_rows('SELECT thold_hi, thold_low, thold_warning_hi, thold_warning_low, thold_fail_trigger AS `trigger`,
			thold_warning_fail_trigger AS warning_trigger, time_hi, time_low, time_warning_hi, time_warning_low, bl_type,
			bl_pct_down, bl_pct_up, bl_cf, repeat_alert, bl_fail_trigger, time_fail_trigger, time_warning_fail_trigger,
			time_fail_length, time_warning_fail_length, notify_templated, notify_alert, notify_warning FROM thold_template WHERE id = ?', [$row['template_id']]);

		if (!$fields) {
			throw new RuntimeException('NOT_FOUND');
		}

		$definition = $row['definition'];
		$values     = $fields[0];

		if (($definition['type'] ?? '') === 'time') {
			$values['trigger']         = $values['time_fail_trigger'];
			$values['warning_trigger'] = $values['time_warning_fail_trigger'];
			$values['window']          = $values['time_fail_length'];
			$values['warning_window']  = $values['time_warning_fail_length'];
		} elseif (($definition['type'] ?? '') === 'baseline') {
			$values['trigger'] = $values['bl_fail_trigger'];
		}

		$differences = [];

		foreach (array_intersect_key($values, $definition) as $name => $value) {
			if ((string) $row['definition'][$name] !== (string) $value) {
				$differences[$name] = ['current' => $row['definition'][$name], 'template' => $value];
			}
		}

		$routing = $values['notify_templated'] === 'on' && $row['template_enabled'];

		return ['template_id' => $row['template_id'], 'controlled' => $row['template_enabled'], 'differences' => $differences,
			'linked'             => $row['template_enabled'], 'changes' => $differences, 'values' => array_intersect_key($values, $definition),
			'overrides'          => $routing ? [] : $row['routing']];
	}
}

/**
 * Require a durable event identity before committing transitions.
 *
 * @return int Auto-incremented row ID.
 */
function thold_api_insert_id(): int {
	$id = (int) db_fetch_insert_id();

	if ($id < 1) {
		throw new RuntimeException('UNAVAILABLE');
	}

	return $id;
}

/**
 * A failed subscriber cannot undo a committed operation.
 *
 * @param string $hook  Lifecycle name.
 * @param array  $event Event identity and affected objects.
 *
 * @return void
 */
function thold_api_emit(string $hook, array $event): void {
	try {
		api_plugin_hook_function($hook, $event);
	} catch (Throwable) {
		cacti_log("WARNING: Subscriber failed for $hook event " . $event['event_id'], false, 'THOLD');
	}
}

final class TholdDependencyApi {
	/**
	 * Explain advisory suppression from visible, active parents without
	 * revealing identifiers of unauthorized dependencies.
	 *
	 * @param array $context Trusted caller.
	 * @param int   $id      Threshold ID.
	 *
	 * @return array{parents:list<int>,children:list<int>,suppressed:bool}
	 */
	public static function describe(array $context, int $id): array {
		TholdThresholdApi::get($context, $id);
		$user   = thold_api_viewer($context);
		$where  = "h.deleted = '' AND (edge.parent_id = ? OR edge.child_id = ?)";
		$params = [$id, $id];

		if (isset($context['poller_id'])) {
			$where .= ' AND h.poller_id = ?';
			$params[] = $context['poller_id'];
		}

		$clauses = thold_allowed_sql_clauses($where, 'td.id', 501, $user, 0, $params);

		thold_api_require_permission($clauses);

		[$where, $order, $limit, $params] = $clauses;
		$edges                            = thold_api_rows("SELECT edge.parent_id, edge.child_id, td.thold_alert, td.bl_alert
			FROM plugin_thold_api_dependencies AS edge
			INNER JOIN thold_data AS td ON td.id = CASE WHEN edge.parent_id = ? THEN edge.child_id ELSE edge.parent_id END
			INNER JOIN graph_local AS gl ON gl.id = td.local_graph_id AND gl.host_id = td.host_id
			INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = gl.id
			LEFT JOIN graph_templates AS gt ON gt.id = gl.graph_template_id
			INNER JOIN host AS h ON h.id = td.host_id
			$where $order $limit", array_merge([$id], $params));

		if (cacti_sizeof($edges) > 500) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$result = ['parents' => [], 'children' => [], 'suppressed' => false];

		foreach ($edges as $edge) {
			$parent                                     = (int) $edge['child_id'] === $id;
			$result[$parent ? 'parents' : 'children'][] = (int) ($parent ? $edge['parent_id'] : $edge['child_id']);

			if ($parent && max((int) $edge['thold_alert'], (int) $edge['bl_alert']) > 0) {
				$result['suppressed'] = true;
			}
		}

		return $result;
	}
}
