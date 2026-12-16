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
require_once __DIR__ . '/evaluate_time.php';
require_once __DIR__ . '/mcp.php';
require_once __DIR__ . '/api/Records.php';
require_once __DIR__ . '/api/Thresholds.php';
require_once __DIR__ . '/api/Metrics.php';

/** @return array{version: int, operations: list<string>} */
function thold_api_capabilities(): array {
	return [
		'version'    => 1,
		'operations' => ['hilow.get', 'hilow.evaluate', 'hilow.replay', 'thresholds.find', 'thresholds.validate', 'thresholds.create',
			'thresholds.update', 'thresholds.setEnabled', 'state.get', 'events.history', 'acknowledgment.change',
			'samples.register', 'samples.submit', 'samples.batch', 'samples.process', 'samples.drain', 'notifications.publishFailures', 'events.byDevice', 'samples.prune',
			'templates.preview', 'templates.apply', 'notifications.attempts', 'notifications.counts', 'baseline.calculate', 'time.evaluate', 'dependencies.describe']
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

	public const EDITABLE = ['thold_hi', 'thold_low', 'thold_warning_hi', 'thold_warning_low', 'thold_fail_trigger', 'thold_warning_fail_trigger', 'repeat_alert'];

	/**
	 * @param  array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function get(array $context, int $id): array {
		$user = thold_api_user($context);

		if ($id < 1) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		if (!thold_mcp_can_view($user) || !thold_api_enabled($user)) {
			throw new RuntimeException('FORBIDDEN');
		}

		$params = [$id];
		$sql    = 'SELECT td.local_graph_id, td.thold_type, td.data_type, td.cdef,
			td.thold_hi, td.thold_low, td.thold_warning_hi, td.thold_warning_low,
			td.thold_fail_trigger, td.thold_warning_fail_trigger, td.repeat_alert,
			td.thold_alert, td.thold_fail_count, td.thold_warning_fail_count,
			td.lastread, td.lastchanged, td.thold_enabled, td.thold_per_enabled, td.template_enabled, td.thold_template_id
			FROM thold_data AS td
			INNER JOIN graph_local AS gl ON gl.id = td.local_graph_id
			INNER JOIN host AS h ON h.id = gl.host_id
			WHERE td.id = ?';

		if (isset($context['poller_id'])) {
			$sql .= ' AND h.poller_id = ?';
			$params[] = $context['poller_id'];
		}

		$rows = db_fetch_assoc_prepared($sql, $params);

		if (!is_array($rows)) {
			throw new RuntimeException('UNAVAILABLE');
		}

		if (!$rows || !is_graph_allowed((int) $rows[0]['local_graph_id'], $user)) {
			throw new RuntimeException('NOT_FOUND');
		}

		$row = $rows[0];

		// A CDEF changes the limits before evaluation. Never return raw bounds
		// as if they were already in the units of a transformed sample.
		if ($row['thold_type'] != 0 || ($row['data_type'] == 1 && $row['cdef'] > 0)) {
			throw new RuntimeException('UNSUPPORTED_DEFINITION');
		}

		$default = read_config_option('alert_trigger');

		return [
			'id'               => $id,
			'graph_id'         => (int) $row['local_graph_id'],
			'enabled'          => $row['thold_enabled'] === 'on' && ($row['thold_per_enabled'] ?? 'on') === 'on',
			'template_id'      => (int) ($row['thold_template_id'] ?? 0),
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
	}
}

final class TholdEvaluationApi {
	/**
	 * Evaluate a rolling time threshold using the live classifier and repeat rule.
	 *
	 * @param  array<string,mixed> $definition
	 * @param  array<string,mixed> $state
	 * @param  array<string,mixed> $sample
	 * @return array<string,mixed>
	 */
	private static function window(array $definition, array $state, array $sample): array {
		$now   = $sample['timestamp'] ?? null;
		$value = $sample['value'] ?? null;

		if (!is_int($now) || $now < 0 || !array_key_exists('value', $sample)
			|| !is_bool($sample['maintenance'] ?? false)
			|| ($value !== null && $value !== 'U' && (!is_numeric($value) || !is_finite((float) $value)))) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		foreach (['step', 'time_fail_length', 'time_fail_trigger', 'time_warning_fail_length', 'time_warning_fail_trigger', 'repeat_alert'] as $key) {
			if (!is_int($definition[$key] ?? null) || $definition[$key] < ($key === 'repeat_alert' ? 0 : 1) || $definition[$key] > 86400) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		$limits = [];

		foreach (['time_hi', 'time_low', 'time_warning_hi', 'time_warning_low'] as $key) {
			$bound = $definition[$key] ?? '';

			if ($bound !== '' && (!is_numeric($bound) || !is_finite((float) $bound))) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$limits[$key] = $bound;
		}

		$base = ['timestamp' => $now, 'limits' => $limits, 'eased' => false];

		if ($value === null || $value === 'U') {
			return $base + ['level'=>'missing', 'reason'=>'missing_value', 'state'=>$state, 'triggered'=>false, 'repeat'=>false];
		}

		$flags = thold_time_classify($limits + ['lastread'=>$value]);
		$level = $flags['breach_up'] || $flags['breach_down'] ? 'alert' :
			($flags['warning_breach_up'] || $flags['warning_breach_down'] ? 'warning' : (!empty($state['thold_alert']) ? 'recovery' : 'normal'));
		$maintenance = $sample['maintenance'] ?? false;
		$notify      = $repeat = false;

		foreach (['alert'=>'time_', 'warning'=>'time_warning_'] as $severity=>$prefix) {
			$start = $now - $definition[$prefix . 'fail_length'] * $definition['step'];
			$times = array_values(array_filter($state[$severity] ?? [], static fn ($t) => is_int($t) && $t > $start && $t < $now));

			if ($level === $severity && !$maintenance) {
				$trigger = $definition[$prefix . 'fail_trigger'];
				$repeat  = thold_time_realert_due(count($times),$trigger,$definition['repeat_alert'],$state['last_' . $severity] ?? null,
					($definition['repeat_alert'] - 1) * $definition['step'],$now);
				$times[] = $now;
				$notify  = $repeat || count($times) === $trigger;

				if ($notify) {
					$state['last_' . $severity] = $now;
				}
			}

			$state[$severity] = $times;
		}

		if (!$maintenance) {
			$state['thold_alert'] = $flags['breach_up'] || $flags['warning_breach_up'] ? STAT_HI :
				($flags['breach_down'] || $flags['warning_breach_down'] ? STAT_LO : STAT_NORMAL);
		}

		return $base + ['level'=>$level, 'reason'=>$maintenance ? 'maintenance' : $level, 'state'=>$state, 'triggered'=>$notify, 'repeat'=>$repeat];
	}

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
			return self::window($definition, $state, $sample);
		}

		$limits = ['thold_hi', 'thold_low', 'thold_warning_hi', 'thold_warning_low'];
		$keys   = array_merge($limits, ['trigger', 'warning_trigger', 'repeat_alert']);

		if (array_diff_key($definition, array_flip($keys))
			|| array_diff_key($state, ['thold_alert' => 1, 'thold_fail_count' => 1, 'thold_warning_fail_count' => 1])
			|| !in_array($state['thold_alert'] ?? null, [STAT_NORMAL, STAT_HI, STAT_LO], true)
			|| !is_int($sample['timestamp'] ?? null) || $sample['timestamp'] < 0
			|| !array_key_exists('value', $sample)
			|| array_diff_key($sample, ['timestamp' => true, 'value' => true, 'maintenance' => true])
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

		return $result + [
			'level'     => $step['level'],
			'reason'    => !empty($sample['maintenance']) ? 'maintenance' : ($step['notify'] ? 'trigger' : $step['level']),
			'triggered' => $step['notify'],
			'repeat'    => $step['notify'] && $step['ra'],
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
		$history  = [];
		$previous = -1;

		foreach ($samples as $sample) {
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
