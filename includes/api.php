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

/** @return array{version: int, operations: list<string>} */
function thold_api_capabilities(): array {
	return [
		'version'    => 1,
		'operations' => ['hilow.get', 'hilow.evaluate', 'hilow.replay']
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
	/**
	 * @param  array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function get(array $context, int $id): array {
		$user = thold_api_user($context);

		if ($id < 1) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		if (!thold_mcp_can_view($user)) {
			throw new RuntimeException('FORBIDDEN');
		}

		$params = [$id];
		$sql    = 'SELECT td.local_graph_id, td.thold_type, td.data_type, td.cdef,
			td.thold_hi, td.thold_low, td.thold_warning_hi, td.thold_warning_low,
			td.thold_fail_trigger, td.thold_warning_fail_trigger, td.repeat_alert,
			td.thold_alert, td.thold_fail_count, td.thold_warning_fail_count,
			td.lastread, td.lastchanged, td.thold_enabled, td.template_enabled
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
			'enabled'          => $row['thold_enabled']    === 'on',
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
	 * Decide one already converted reading. No queries or notifications.
	 *
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $definition
	 * @param  array<string, int>   $state
	 * @param  array<string, mixed> $sample
	 * @return array<string, mixed>
	 */
	public static function evaluate(array $context, array $definition, array $state, array $sample): array {
		thold_api_user($context);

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
			return $result + ['level' => 'missing', 'state' => $state, 'triggered' => false, 'repeat' => false, 'eased' => false];
		}

		if (!is_numeric($value) || !is_finite((float) $value)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$step = thold_hilow_decision($definition + $state + ['lastread' => $value],
			$definition['trigger'], $definition['warning_trigger'], $sample['maintenance'] ?? false);

		return $result + [
			'level'     => $step['level'],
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
	 * @param  array<string, int>         $state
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
