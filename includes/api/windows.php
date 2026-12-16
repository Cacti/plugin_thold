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

final class TholdBaselineApi {
	/**
	 * Summarize ordered finite values inside [start, end). Unknown readings
	 * do not become zero. Supply a separate consolidation series for CFA.
	 *
	 * @param array      $context Trusted caller.
	 * @param array      $samples Unix second => value or a list of timestamp/value pairs with percentages.
	 * @param int        $since   Inclusive second.
	 * @param int        $until   Exclusive second.
	 * @param int        $minimum Minimum number of known readings.
	 * @param float|null $down    Lower percentage from the mean.
	 * @param float|null $up      Upper percentage from the mean.
	 *
	 * @return array<string,mixed> Availability, known count and statistics.
	 */
	public static function calculate(array $context, array $samples, int $since, int $until, int $minimum = 1, ?float $down = null, ?float $up = null): array {
		thold_api_user($context);

		if ($since < 0 || $until <= $since || $minimum < 1 || $minimum > 10000 || cacti_sizeof($samples) > 10000) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		if ($down !== null || $up !== null) {
			if ($down === null || $up === null || $down < 0 || $up < 0 || !is_finite($down + $up)) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$ordered = [];

			foreach ($samples as $point) {
				if (!is_array($point) || !is_int($point['timestamp'] ?? null) || !array_key_exists('value', $point)) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}

				$ordered[$point['timestamp']] = $point['value'];
			}

			ksort($ordered);
			$stats = self::calculate($context, $ordered, $since, $until, $minimum);

			if (!$stats['reference']) {
				return ['status' => 'insufficient_history', 'count' => $stats['count']];
			}

			[$low, $high] = thold_baseline_bounds(['bl_type' => 4, 'bl_cf' => 'AVG', 'bl_pct_down' => $down, 'bl_pct_up' => $up],
				$stats['reference']);

			return ['status' => 'ok', 'count' => $stats['count'], 'mean' => $stats['reference']['AVG'], 'thold_low' => $low, 'thold_hi' => $high];
		}

		$known    = [];
		$previous = -1;

		foreach ($samples as $time => $value) {
			if (!is_int($time) || $time <= $previous) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$previous = $time;

			if ($time < $since || $time >= $until || $value === null || $value === 'U') {
				continue;
			}

			if (!is_numeric($value) || !is_finite((float) $value)) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$known[] = (float) $value;
		}

		$count = cacti_sizeof($known);

		if (!$known || $count < $minimum) {
			return ['count' => $count, 'reason' => 'insufficient_history', 'reference' => null];
		}

		$average = array_sum($known) / $count;

		if (!is_finite($average)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return ['count' => $count, 'reason' => 'available', 'reference' => [
			'MIN' => min($known), 'MAX' => max($known), 'AVG' => $average, 'LAST' => end($known)
		]];
	}

	/**
	 * Evaluate one reading with the same converted baseline bounds as the poller.
	 *
	 * @param array $context    Trusted caller.
	 * @param array $definition Effective baseline parameters.
	 * @param array $state      Prior counters.
	 * @param array $sample     Reading and optional precomputed reference.
	 *
	 * @return array<string,mixed>
	 */
	public static function evaluate(array $context, array $definition, array $state, array $sample): array {
		if (array_diff_key($definition, array_flip(['type', 'trigger', 'repeat_alert', 'bl_type', 'bl_cf', 'bl_pct_down', 'bl_pct_up']))
			|| !in_array($definition['bl_type'] ?? null, range(0, 7), true)
			|| !in_array($definition['bl_cf'] ?? 'AVG', ['AVG', 'MIN', 'MAX', 'LAST'], true)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$definition += ['bl_pct_up' => '', 'bl_pct_down' => '', 'bl_cf' => 'AVG'];

		foreach (['bl_pct_up', 'bl_pct_down'] as $key) {
			if ($definition[$key] != '' && (!is_numeric($definition[$key]) || !is_finite((float) $definition[$key]))) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		$reference = $sample['reference'] ?? null;
		unset($sample['reference']);
		$limits = ['trigger' => $definition['trigger'] ?? null, 'warning_trigger' => 0, 'repeat_alert' => $definition['repeat_alert'] ?? null];

		if ($reference !== null) {
			if (!is_array($reference) || array_diff(['MIN', 'MAX', 'AVG', 'LAST'], array_keys($reference))
				|| array_diff_key($reference, array_flip(['MIN', 'MAX', 'AVG', 'LAST', 'CFA']))) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			foreach ($reference as $number) {
				if (!is_numeric($number) || !is_finite((float) $number)) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}
			}

			[$limits['thold_low'], $limits['thold_hi']] = thold_baseline_bounds($definition, $reference);
		}

		$result = TholdEvaluationApi::evaluate($context, $limits, $state, $sample);

		if ($reference === null && $result['level'] !== 'missing') {
			$result['level']  = 'unavailable';
			$result['reason'] = 'insufficient_history';
			$result['state']  = $state;
		}

		return $result;
	}
}

/** @internal Time-based decisions use the poller's open left boundary and repeat clock. */
final class TholdTimeWindow {
	/**
	 * Advance a supplied event window using the live time classifier and repeat rules.
	 *
	 * @param array $definition Converted limits, step and window sizes in steps.
	 * @param array $state      Prior state and optional events.
	 * @param array $sample     Current reading.
	 *
	 * @return array<string,mixed>
	 */
	public static function evaluate(array $definition, array $state, array $sample): array {
		$limits   = ['time_hi', 'time_low', 'time_warning_hi', 'time_warning_low'];
		$counters = ['window', 'warning_window', 'trigger', 'warning_trigger', 'repeat_alert', 'step'];

		if (array_diff_key($definition, array_flip(array_merge($limits, $counters, ['type'])))
			|| array_diff_key($state, array_flip(['events', 'last_alert', 'last_warning', 'alerted', 'thold_alert', 'thold_fail_count', 'thold_warning_fail_count']))
			|| !in_array($state['thold_alert'] ?? null, [STAT_NORMAL, STAT_LO, STAT_HI], true)
			|| !is_int($sample['timestamp'] ?? null) || $sample['timestamp'] < 0 || !array_key_exists('value', $sample)
			|| array_diff_key($sample, array_flip(['timestamp', 'value', 'maintenance', 'suppressed']))
			|| (array_key_exists('alerted', $state) && !is_bool($state['alerted']))
			|| !is_bool($sample['maintenance'] ?? false) || !is_bool($sample['suppressed'] ?? false)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		foreach ($counters as $field) {
			if (!is_int($definition[$field] ?? null) || $definition[$field] < ($field === 'repeat_alert' ? 0 : 1) || $definition[$field] > 2147483647) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		foreach (['thold_fail_count', 'thold_warning_fail_count'] as $field) {
			if (!is_int($state[$field] ?? null) || $state[$field] < 0) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		foreach ($limits as $field) {
			$definition[$field] ??= '';

			if ($definition[$field] !== '' && (!is_numeric($definition[$field]) || !is_finite((float) $definition[$field]))) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		$now    = $sample['timestamp'];
		$result = ['timestamp' => $now, 'limits' => array_intersect_key($definition, array_flip($limits))];
		$value  = $sample['value'];
		$events = $state['events'] ?? [];

		if (!is_array($events) || !array_is_list($events) || cacti_sizeof($events) > 1000) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		foreach (['last_alert', 'last_warning'] as $clock) {
			if (array_key_exists($clock, $state) && (!is_int($state[$clock]) || $state[$clock] < 0 || $state[$clock] > $now)) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		$lastAlert   = $state['last_alert'] ?? 0;
		$lastWarning = $state['last_warning'] ?? 0;
		$history     = [];
		$alerts      = $warnings = 0;
		$previous    = -1;

		foreach ($events as $event) {
			if (!is_array($event) || !is_int($event['time'] ?? null) || $event['time'] < $previous || $event['time'] >= $now
				|| !in_array($event['status'] ?? null, [ST_TRIGGERA, ST_NOTIFYRA, ST_NOTIFYAL, ST_NOTIFYWA, ST_TRIGGERW, ST_NOTIFYRAW], true)) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$previous = $event['time'];
			$alert    = in_array($event['status'], [ST_TRIGGERA, ST_NOTIFYRA, ST_NOTIFYAL], true);
			$span     = $alert ? $definition['window'] : $definition['warning_window'];

			if ($alert && $event['status'] !== ST_TRIGGERA) {
				$lastAlert = max($lastAlert, $previous);
			} elseif (!$alert && $event['status'] !== ST_TRIGGERW) {
				$lastWarning = max($lastWarning, $previous);
			}

			if ($previous <= $now - $span * $definition['step']) {
				continue;
			}

			$history[] = $event;

			if ($alert) {
				$alerts++;
			}

			$warnings++;
		}

		if ($value === null || $value === 'U') {
			return $result + ['level' => 'missing', 'reason' => 'missing_value', 'state' => $state, 'triggered' => false, 'repeat' => false, 'eased' => false];
		}

		if (!is_numeric($value) || !is_finite((float) $value)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$breach    = thold_time_classify($definition + ['lastread' => $value]);
		$alert     = $breach['breach_up'] || $breach['breach_down'];
		$warning   = !$alert && ($breach['warning_breach_up'] || $breach['warning_breach_down']);
		$level     = $alert ? 'alert' : ($warning ? 'warning' : ($state['thold_alert'] ? 'recovery' : 'normal'));
		$maint     = !empty($sample['maintenance']);
		$notify    = $repeat = $eased = false;
		$direction = STAT_NORMAL;
		$alerted   = $state['alerted'] ?? ($state['thold_alert'] !== STAT_NORMAL && $lastAlert > 0);

		if ($alert || $warning) {
			$direction = ($alert ? $breach['breach_up'] : $breach['warning_breach_up']) ? STAT_HI : STAT_LO;
			$failures  = $alert ? $alerts : $warnings;
			$trigger   = $alert ? $definition['trigger'] : $definition['warning_trigger'];
			$last      = $alert ? $lastAlert : $lastWarning;
			$repeat    = thold_time_realert_due($failures, $trigger, $definition['repeat_alert'], $last,
				($definition['repeat_alert'] - 1) * $definition['step'], $now);
			$failures += $maint ? 0 : 1;
			$notify = thold_time_should_notify($failures, $trigger, $repeat, $maint, $alert && !$alerted);

			if ($notify && $alert) {
				$lastAlert = $now;
				$alerted   = true;
			} elseif ($notify) {
				$lastWarning = $now;

				if (!$repeat) {
					$alerted = false;
				}
			}
			$eased  = !$notify && $warning && $state['thold_alert'] && $failures < $trigger && $alerts < $definition['trigger'];

			if (!$eased) {
				$status = $alert ? ($notify ? ($repeat ? ST_NOTIFYRA : ST_NOTIFYAL) : ST_TRIGGERA)
					: ($notify ? ($repeat ? ST_NOTIFYRAW : ST_NOTIFYWA) : ST_TRIGGERW);
				$history[] = ['time' => $now, 'status' => $status];
			}

			if ($alert) {
				$alerts   = $failures;
				$warnings = $state['thold_warning_fail_count'];
			} else {
				$warnings = $failures;
			}
		}

		if (cacti_sizeof($history) > 1000) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$notify = $notify && empty($sample['suppressed']);

		return $result + [
			'level' => $level, 'reason' => $maint ? 'maintenance' : (!empty($sample['suppressed']) ? 'suppressed' :
				(array_search(true, $breach, true) ?: 'within_limits')),
			'triggered' => $notify, 'repeat' => $notify && $repeat, 'eased' => $eased,
			'state'     => ['thold_alert' => $direction, 'thold_fail_count' => $alerts, 'thold_warning_fail_count' => $warnings, 'events' => $history,
				'last_alert'                 => $lastAlert, 'last_warning' => $lastWarning, 'alerted' => $direction !== STAT_NORMAL && $alerted]
		];
	}
}
