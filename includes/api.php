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

require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/evaluate.php';
require_once __DIR__ . '/evaluate_hilow.php';
require_once __DIR__ . '/mcp.php';
require_once __DIR__ . '/queries.php';
require_once __DIR__ . '/evaluate_time.php';
require_once __DIR__ . '/evaluate_baseline.php';
require_once __DIR__ . '/baseline.php';
require_once __DIR__ . '/api/Records.php';
require_once __DIR__ . '/api/windows.php';
require_once __DIR__ . '/api/Thresholds.php';
require_once __DIR__ . '/api/Metrics.php';

/** @return array{version: int, operations: list<string>} */
function thold_api_capabilities(): array {
	return [
		'version'    => 1,
		'operations' => [
			'hilow.get', 'hilow.evaluate', 'hilow.replay', 'thresholds.find', 'thresholds.validate',
			'threshold.page', 'state.get', 'event.page', 'events.byDevice', 'events.history',
			'acknowledgment.change', 'acknowledgment.apply', 'templates.preview', 'dependencies.describe',
			'notifications.attempts', 'notifications.counts', 'notifications.publishFailures', 'notification.get',
			'baseline.calculate', 'baseline.evaluate', 'time.evaluate', 'samples.register', 'samples.get',
			'samples.submit', 'samples.batch', 'samples.process', 'samples.drain', 'samples.prune'
		]
	];
}

/**
 * Validate the identity supplied by a trusted Cacti adapter. The source
 * describes the caller and never increases the user's permissions.
 *
 * @param array<string, mixed> $context
 */
function thold_api_user(array $context): int {
	if (array_diff_key($context, ['user_id' => true, 'source' => true, 'poller_id' => true])
		|| !is_int($context['user_id'] ?? null) || $context['user_id'] < 1
		|| !in_array($context['source'] ?? null, ['web', 'cli', 'poller'], true)
		|| (($context['source'] === 'poller' || array_key_exists('poller_id', $context))
			&& (!is_int($context['poller_id'] ?? null) || $context['poller_id'] < 1))) {
		throw new InvalidArgumentException('INVALID_ARGUMENT');
	}

	return $context['user_id'];
}

/** Read one authorized snapshot, keeping the definition and counters together. */
final class TholdThresholdApi {
	use TholdThresholdOperations;

	/**
	 * Retrieve a bounded initial history, with graph scoping from the caller's snapshot.
	 *
	 * @param int   $id         Authorized threshold.
	 * @param array $definition Effective time windows.
	 * @param int   $graph      Authorized graph.
	 *
	 * @return list<array{time:int,status:int}>
	 */
	private static function history(int $id, array $definition, int $graph): array {
		$seconds = max($definition['window'], $definition['warning_window']) * $definition['step'];
		$rows    = thold_api_rows('SELECT time, status FROM plugin_thold_log
			WHERE threshold_id = ? AND local_graph_id = ? AND time > ? AND status IN (1,2,3,4,6,8)
			ORDER BY time, id LIMIT 1001', [$id, $graph, time() - $seconds]);

		if (cacti_sizeof($rows) > 1000) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return array_map(static fn ($row) => ['time' => (int) $row['time'], 'status' => (int) $row['status']], $rows);
	}

	public const EDITABLE = ['thold_hi', 'thold_low', 'thold_warning_hi', 'thold_warning_low', 'thold_fail_trigger', 'thold_warning_fail_trigger', 'repeat_alert'];

	/**
	 * Page through authorized thresholds by device, graph or local data source.
	 *
	 * @param array $context Trusted caller.
	 * @param array $filter  Numeric selectors, cursor and page size.
	 *
	 * @return array{items: list<array<string,mixed>>, next: int|null}
	 */
	public static function page(array $context, array $filter = []): array {
		return thold_api_select_page($context, $filter, false);
	}

	/**
	 * @param  array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function get(array $context, int $id): array {
		$user = thold_api_user($context);

		if ($id < 1) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		thold_api_viewer($context);

		$params = [$id];
		$sql    = 'SELECT td.local_graph_id, td.thold_type, td.data_type, td.cdef,
			td.thold_hi, td.thold_low, td.thold_warning_hi, td.thold_warning_low,
			td.thold_fail_trigger, td.thold_warning_fail_trigger, td.repeat_alert,
			td.thold_alert, td.thold_fail_count, td.thold_warning_fail_count,
			td.lastread, td.lastchanged, td.thold_enabled, td.thold_per_enabled, td.prev_thold_alert, td.template_enabled, td.host_id,
			td.local_data_id, td.thold_template_id, td.acknowledgment, td.notify_alert, td.notify_warning,
			td.bl_type, td.bl_alert, td.bl_fail_count, td.bl_fail_trigger, td.bl_pct_down, td.bl_pct_up, td.bl_cf,
			td.time_hi, td.time_low, td.time_warning_hi, td.time_warning_low,
			td.time_fail_trigger, td.time_fail_length, td.time_warning_fail_trigger, td.time_warning_fail_length,
			UNIX_TIMESTAMP(td.lasttime) AS last_evaluation, UNIX_TIMESTAMP(td.lastchanged) AS changed,
			ev.id AS event_id, ev.status AS event_status, dtd.rrd_step
			FROM thold_data AS td
			INNER JOIN graph_local AS gl ON gl.id = td.local_graph_id
			INNER JOIN host AS h ON h.id = gl.host_id AND h.id = td.host_id
			LEFT JOIN data_template_data AS dtd ON dtd.local_data_id = td.local_data_id
			LEFT JOIN plugin_thold_log AS ev ON ev.id = (SELECT MAX(l.id) FROM plugin_thold_log AS l
				WHERE l.threshold_id = td.id AND l.local_graph_id = td.local_graph_id AND l.status <> 99)
			WHERE td.id = ?';

		if (isset($context['poller_id'])) {
			$sql .= ' AND h.poller_id = ?';
			$params[] = $context['poller_id'];
		}

		$rows = thold_api_rows($sql, $params);

		if (!$rows || !is_graph_allowed((int) $rows[0]['local_graph_id'], $user)) {
			throw new RuntimeException('NOT_FOUND');
		}

		$row = $rows[0];

		// A CDEF changes the limits before evaluation. Never return raw bounds
		// as if they were already in the units of a transformed sample.
		if (!in_array((int) $row['thold_type'], [0, 1, 2], true)
			|| ($row['thold_type'] == 2 && empty($row['rrd_step'])) || ($row['data_type'] == 1 && $row['cdef'] > 0)) {
			throw new RuntimeException('UNSUPPORTED_DEFINITION');
		}

		$default = read_config_option('alert_trigger');

		$snapshot = [
			'id'               => $id,
			'device_id'        => (int) ($row['host_id'] ?? 0),
			'data_source_id'   => (int) ($row['local_data_id'] ?? 0),
			'template_id'      => (int) ($row['thold_template_id'] ?? 0),
			'last_evaluation'  => (int) ($row['last_evaluation'] ?? 0),
			'duration'         => empty($row['changed']) ? null : max(0, time() - (int) $row['changed']),
			'event_id'         => (int) ($row['event_id'] ?? 0),
			'previous_alert'   => (int) ($row['prev_thold_alert'] ?? 0),
			'event_status'     => (int) ($row['event_status'] ?? -1),
			'ack_required'     => ($row['acknowledgment'] ?? '') === 'on',
			'routing'          => ['alert' => (int) ($row['notify_alert'] ?? 0), 'warning' => (int) ($row['notify_warning'] ?? 0)],
			'graph_id'         => (int) $row['local_graph_id'],
			'enabled'          => $row['thold_enabled']    === 'on' && ($row['thold_per_enabled'] ?? 'on') === 'on',
			'template_enabled' => $row['template_enabled'] === 'on',
			'lastread'         => $row['lastread'],
			'lastchanged'      => $row['lastchanged'],
			'definition'       => [
				'thold_hi'                 => $row['thold_hi'],
				'thold_low'                => $row['thold_low'],
				'thold_warning_hi'         => $row['thold_warning_hi'],
				'thold_warning_low'        => $row['thold_warning_low'],
				'trigger'                  => (int) ($row['thold_fail_trigger'] == '' ? $default : $row['thold_fail_trigger']),
				'warning_trigger'          => (int) ($row['thold_warning_fail_trigger'] == '' ? $default : $row['thold_warning_fail_trigger']),
				'repeat_alert'             => (int) $row['repeat_alert']
			],
			'state'            => [
				'thold_alert'              => (int) $row['thold_alert'],
				'thold_fail_count'         => (int) $row['thold_fail_count'],
				'thold_warning_fail_count' => (int) $row['thold_warning_fail_count']
			]
		];

		if ($row['thold_type'] == 1) {
			$snapshot['definition'] = [
				'type'         => 'baseline', 'bl_type' => (int) $row['bl_type'], 'bl_cf' => $row['bl_cf'],
				'bl_pct_down'  => $row['bl_pct_down'], 'bl_pct_up' => $row['bl_pct_up'],
				'trigger'      => (int) ($row['bl_fail_trigger'] == '' ? read_config_option('alert_bl_trigger') : $row['bl_fail_trigger']),
				'repeat_alert' => (int) ($row['repeat_alert'] == '' ? read_config_option('alert_repeat') : $row['repeat_alert'])
			];
			$snapshot['state']['thold_alert']      = max(0, (int) $row['bl_alert']);
			$snapshot['state']['thold_fail_count'] = (int) $row['bl_fail_count'];
		} elseif ($row['thold_type'] == 2) {
			$snapshot['definition'] = [
				'type'            => 'time', 'step' => (int) $row['rrd_step'],
				'trigger'         => (int) $row['time_fail_trigger'], 'warning_trigger' => (int) $row['time_warning_fail_trigger'],
				'window'          => (int) $row['time_fail_length'], 'warning_window' => (int) $row['time_warning_fail_length'],
				'repeat_alert'    => (int) $row['repeat_alert'],
				'time_hi'         => $row['time_hi'], 'time_low' => $row['time_low'],
				'time_warning_hi' => $row['time_warning_hi'], 'time_warning_low' => $row['time_warning_low']
			];
			$snapshot['state']['events'] = self::history($id, $snapshot['definition'], (int) $row['local_graph_id']);

			// Repeat clocks survive the rolling window. The first alert after
			// maintenance is scoped to the current episode, just as in a live poll.
			$last = thold_api_rows('SELECT
				MAX(CASE WHEN status IN (?, ?) THEN time END) AS last_alert,
				MAX(CASE WHEN status IN (?, ?) THEN time END) AS last_warning
				FROM plugin_thold_log WHERE threshold_id = ? AND local_graph_id = ?',
				[ST_NOTIFYRA, ST_NOTIFYAL, ST_NOTIFYRAW, ST_NOTIFYWA, $id, $row['local_graph_id']]);
			$snapshot['state']['last_alert']   = (int) ($last[0]['last_alert'] ?? 0);
			$snapshot['state']['last_warning'] = (int) ($last[0]['last_warning'] ?? 0);
			$snapshot['state']['alerted']      = $snapshot['state']['thold_alert'] !== STAT_NORMAL
				&& isset($last[0]['last_alert']) && $last[0]['last_alert'] >= $row['changed'];
		}

		return $snapshot;
	}
}

final class TholdEvaluationApi {
	/**
	 * Decide one already converted reading. No queries or notifications.
	 *
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $definition
	 * @param  array<string, mixed> $state
	 * @param  array<string, mixed> $sample
	 * @return array<string, mixed>
	 */
	public static function evaluate(array $context, array $definition, array $state, array $sample): array {
		thold_api_user($context);

		if (is_array($definition['definition'] ?? null)) {
			$definition = $definition['definition'];
		}

		if (is_array($state['state'] ?? null)) {
			$state = $state['state'];
		}

		if (($definition['mode'] ?? '') === 'time') {
			$definition['type'] = 'time';
			unset($definition['mode']);

			foreach (['time_fail_length' => 'window', 'time_warning_fail_length' => 'warning_window',
				'time_fail_trigger'         => 'trigger', 'time_warning_fail_trigger' => 'warning_trigger'] as $field => $name) {
				$definition[$name] = $definition[$field] ?? null;
				unset($definition[$field]);
			}

			$state += ['thold_alert' => STAT_NORMAL, 'thold_fail_count' => 0, 'thold_warning_fail_count' => 0];
		}

		if (($definition['type'] ?? '') === 'baseline') {
			return TholdBaselineApi::evaluate($context, $definition, $state, $sample);
		}

		if (($definition['type'] ?? '') === 'time') {
			return TholdTimeWindow::evaluate($definition, $state, $sample);
		}

		$limits = ['thold_hi', 'thold_low', 'thold_warning_hi', 'thold_warning_low'];
		$keys   = array_merge($limits, ['trigger', 'warning_trigger', 'repeat_alert']);

		if (array_diff_key($definition, array_flip($keys))
			|| array_diff_key($state, ['thold_alert' => 1, 'thold_fail_count' => 1, 'thold_warning_fail_count' => 1])
			|| !in_array($state['thold_alert'] ?? null, [STAT_NORMAL, STAT_HI, STAT_LO], true)
			|| !is_int($sample['timestamp'] ?? null) || $sample['timestamp'] < 0
			|| !array_key_exists('value', $sample)
			|| array_diff_key($sample, ['timestamp' => true, 'value' => true, 'maintenance' => true, 'suppressed' => true])
			|| (array_key_exists('suppressed', $sample) && !is_bool($sample['suppressed']))
			|| (array_key_exists('maintenance', $sample) && !is_bool($sample['maintenance']))) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		foreach (['trigger', 'warning_trigger', 'repeat_alert', 'thold_fail_count', 'thold_warning_fail_count'] as $key) {
			$value = $definition[$key] ?? $state[$key] ?? null;

			if (!is_int($value) || $value < 0 || $value > 4294967295) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		foreach ($limits as $key) {
			$value = $definition[$key] ?? '';

			if ($value !== '' && (!is_numeric($value) || !is_finite((float) $value))) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$definition[$key] = $value;
		}

		$value  = $sample['value'];
		$result = ['timestamp' => $sample['timestamp'], 'limits' => array_intersect_key($definition, array_flip($limits))];

		if ($value === null || $value === 'U') {
			return $result + ['level' => 'missing', 'reason' => 'missing_value', 'state' => $state, 'triggered' => false, 'repeat' => false, 'eased' => false];
		}

		if (!is_numeric($value) || !is_finite((float) $value)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$step = thold_hilow_decision($definition + $state + ['lastread' => $value],
			$definition['trigger'], $definition['warning_trigger'], $sample['maintenance'] ?? false);

		$notify = $step['notify'] && empty($sample['suppressed']);

		return $result + [
			'level'     => $step['level'],
			'reason'    => !empty($sample['maintenance']) ? 'maintenance' : (!empty($sample['suppressed']) ? 'suppressed' :
				(array_search(true, $step['breach'], true) ?: 'within_limits')),
			'triggered' => $notify,
			'repeat'    => $notify && $step['ra'],
			'eased'     => $step['eased'],
			'state'     => $step['state']
		];
	}
}

final class TholdSimulationApi {
	/**
	 * @param  array<string, mixed>       $context
	 * @param  array<string, mixed>       $definition
	 * @param  array<string, mixed>       $state
	 * @param  list<array<string, mixed>> $samples
	 * @return list<array<string, mixed>>
	 */
	public static function replay(array $context, array $definition, array $state, array $samples): array {
		thold_api_user($context);

		if (!array_is_list($samples) || cacti_sizeof($samples) > 1000) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$history  = [];
		$previous = -1;

		foreach ($samples as $sample) {
			if (!is_array($sample)) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$decision = TholdEvaluationApi::evaluate($context, $definition, $state, $sample);

			if ($decision['timestamp'] <= $previous) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$previous  = $decision['timestamp'];
			$state     = $decision['state'];
			$history[] = $decision;
		}

		return $history;
	}
}
