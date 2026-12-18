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

require_once(__DIR__ . '/constants.php');
require_once(__DIR__ . '/evaluate.php');
require_once(__DIR__ . '/evaluate_hilow.php');
require_once(__DIR__ . '/mcp.php');

/**
 * Read a threshold and try readings against it without changing anything.
 *
 * Covers Hi / Low thresholds.
 *
 * get() checks the account you pass: it must be enabled, hold the realm for
 * viewing thresholds and be allowed to view the threshold's graph. replay() only
 * works on the values you pass, so it needs no account.
 *
 * Neither method throws for a problem a caller can meet. The result's $error is
 * null on success, or one of these codes:
 *
 * - invalid_request:       an ID, setting, state or sample is not usable
 * - access_denied:         the account is missing, disabled or may not view
 *                          thresholds, or Cacti authentication is off
 * - not_found:             the threshold does not exist or the user may not view
 *                          its graph
 * - unsupported_threshold: it is a Baseline or Time Based threshold, or a CDEF
 *                          changes its limits before each check
 * - read_failed:           a query failed; the Cacti log has the details
 */
final class TholdThreshold {
	/** The most samples one replay takes. */
	public const MAX_SAMPLES = 1000;

	/** The settings replay() needs, with their values for a threshold that never alerts. */
	private const SETTINGS = [
		'thold_hi'        => '', 'thold_low' => '', 'thold_warning_hi' => '', 'thold_warning_low' => '',
		'trigger'         => 1, 'warning_trigger' => 1, 'repeat_alert' => 0,
		'notify_restoral' => true
	];

	/** The state of a threshold that has not breached. */
	private const NORMAL = ['thold_alert' => STAT_NORMAL, 'thold_fail_count' => 0, 'thold_warning_fail_count' => 0];

	/**
	 * Read the settings and current state that a poll would use.
	 *
	 * @param int $user_id      The account whose permissions apply.
	 * @param int $threshold_id The threshold.
	 *
	 * @return TholdThresholdResult
	 */
	public static function get(int $user_id, int $threshold_id): TholdThresholdResult {
		if ($user_id < 1 || $threshold_id < 1) {
			return new TholdThresholdResult(error: 'invalid_request');
		}

		// Cacti keeps a disabled account's realms, so check the account too.
		if (!thold_mcp_can_view($user_id) || !db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id = ? AND enabled = 'on'", [$user_id])) {
			return new TholdThresholdResult(error: 'access_denied');
		}

		$rows = db_fetch_assoc_prepared('SELECT td.local_graph_id, td.thold_type, td.data_type, td.cdef,
			td.thold_hi, td.thold_low, td.thold_warning_hi, td.thold_warning_low,
			td.thold_fail_trigger, td.thold_warning_fail_trigger, td.repeat_alert, td.restored_alert,
			td.thold_alert, td.thold_fail_count, td.thold_warning_fail_count
			FROM thold_data AS td
			INNER JOIN graph_local AS gl
			ON gl.id = td.local_graph_id
			WHERE td.id = ?',
			[$threshold_id]);

		if (!is_array($rows)) {
			return new TholdThresholdResult(error: 'read_failed');
		}

		if (!cacti_sizeof($rows) || !is_graph_allowed((int) $rows[0]['local_graph_id'], $user_id)) {
			return new TholdThresholdResult(error: 'not_found');
		}

		$row = $rows[0];

		// Limits that a CDEF rewrites on every check are not in the units of a reading.
		if ($row['thold_type'] != 0 || ($row['data_type'] == 1 && $row['cdef'] > 0)) {
			return new TholdThresholdResult(error: 'unsupported_threshold');
		}

		// An unset trigger falls back to the global default, as in thold_evaluation_context().
		$default = read_config_option('alert_trigger');

		return new TholdThresholdResult([
			'thold_hi'          => (string) $row['thold_hi'],
			'thold_low'         => (string) $row['thold_low'],
			'thold_warning_hi'  => (string) $row['thold_warning_hi'],
			'thold_warning_low' => (string) $row['thold_warning_low'],
			'trigger'           => (int) ($row['thold_fail_trigger'] == '' ? $default : $row['thold_fail_trigger']),
			'warning_trigger'   => (int) ($row['thold_warning_fail_trigger'] == '' ? $default : $row['thold_warning_fail_trigger']),
			'repeat_alert'      => (int) $row['repeat_alert'],
			'notify_restoral'   => $row['restored_alert'] != 'on'
		], [
			'thold_alert'              => (int) $row['thold_alert'],
			'thold_fail_count'         => (int) $row['thold_fail_count'],
			'thold_warning_fail_count' => (int) $row['thold_warning_fail_count']
		]);
	}

	/**
	 * Run readings through the decision a live poll makes, each starting from
	 * the state the one before left. Sends and stores nothing.
	 *
	 * @param array $settings The settings from get(), with any you want to try changed, or just
	 *                        some of them. A missing limit is unset, a missing trigger is 1, a
	 *                        missing repeat_alert is 0 and notify_restoral is true.
	 * @param array $samples  Up to 1000 readings, oldest first. Each is an array with timestamp
	 *                        (Unix seconds, later than the one before), value (a number in the
	 *                        threshold's units, or null when the reading is missing) and
	 *                        optionally maintenance (true while the device is in a maintenance
	 *                        window).
	 * @param array $state    The state to start from, such as the one from get(). Empty for a
	 *                        threshold that has not breached.
	 *
	 * @return TholdReplayResult
	 */
	public static function replay(array $settings, array $samples, array $state = []): TholdReplayResult {
		$settings += self::SETTINGS;
		$state    += self::NORMAL;

		if (!self::areSettingsValid($settings) || !self::isStateValid($state)
			|| !array_is_list($samples) || cacti_sizeof($samples) > self::MAX_SAMPLES) {
			return new TholdReplayResult([], null, 'invalid_request');
		}

		$steps    = [];
		$previous = -1;

		foreach ($samples as $sample) {
			if (!self::isSampleValid($sample, $previous)) {
				return new TholdReplayResult([], null, 'invalid_request');
			}

			$previous     = $sample['timestamp'];
			$level        = 'missing';
			$notification = null;
			$repeat       = false;

			// A live poll skips a reading it does not have, and the state stays as it was.
			if ($sample['value'] !== null) {
				$maintenance = $sample['maintenance'] ?? false;
				$decision    = thold_hilow_decision(['lastread' => $sample['value']] + $settings + $state,
					$settings['trigger'], $settings['warning_trigger'], $maintenance);
				$level       = $decision['level'];
				$state       = $decision['state'];
				$repeat      = $decision['notify'] && $decision['ra'];

				if ($decision['notify']) {
					$notification = $level;
				} elseif ($decision['eased'] && !$maintenance) {
					$notification = 'alert_to_warning';
				} elseif ($decision['restoral'] !== '' && $settings['notify_restoral']) {
					$notification = 'restoral';
				}
			}

			$steps[] = [
				'timestamp'    => $sample['timestamp'],
				'value'        => $sample['value'],
				'level'        => $level,
				'notification' => $notification,
				'repeat'       => $repeat,
				'state'        => $state
			];
		}

		return new TholdReplayResult($steps, $state);
	}

	/**
	 * Check that the settings are ones a Hi / Low threshold can have.
	 *
	 * @param array $settings The settings, with every key filled in.
	 *
	 * @return bool
	 */
	private static function areSettingsValid(array $settings): bool {
		foreach (['thold_hi', 'thold_low', 'thold_warning_hi', 'thold_warning_low'] as $name) {
			if ($settings[$name] !== '' && !self::isNumber($settings[$name])) {
				return false;
			}
		}

		return !array_diff_key($settings, self::SETTINGS) && is_bool($settings['notify_restoral'])
			&& self::isCount($settings['trigger']) && self::isCount($settings['warning_trigger']) && self::isCount($settings['repeat_alert']);
	}

	/**
	 * Check a starting state.
	 *
	 * @param array $state The state, with every key filled in.
	 *
	 * @return bool
	 */
	private static function isStateValid(array $state): bool {
		return !array_diff_key($state, self::NORMAL) && in_array($state['thold_alert'], [STAT_NORMAL, STAT_HI, STAT_LO], true)
			&& self::isCount($state['thold_fail_count']) && self::isCount($state['thold_warning_fail_count']);
	}

	/**
	 * Check one sample and that it comes after the previous one.
	 *
	 * @param mixed $sample   The sample.
	 * @param int   $previous The timestamp of the sample before it, or -1.
	 *
	 * @return bool
	 */
	private static function isSampleValid(mixed $sample, int $previous): bool {
		return is_array($sample) && !array_diff_key($sample, ['timestamp' => 1, 'value' => 1, 'maintenance' => 1])
			&& is_int($sample['timestamp'] ?? null) && $sample['timestamp'] > $previous
			&& array_key_exists('value', $sample) && ($sample['value'] === null || self::isNumber($sample['value']))
			&& is_bool($sample['maintenance'] ?? false);
	}

	/**
	 * Check for a finite number, as an int, a float or a numeric string.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 */
	private static function isNumber(mixed $value): bool {
		return is_numeric($value) && is_finite((float) $value);
	}

	/**
	 * Check for a whole number that a threshold's counters can hold.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 */
	private static function isCount(mixed $value): bool {
		return is_int($value) && $value >= 0 && $value <= 4294967295;
	}
}

/** The settings and state from TholdThreshold::get(). */
final class TholdThresholdResult {
	/**
	 * @param array|null  $settings thold_hi, thold_low, thold_warning_hi, thold_warning_low ('' when unset), trigger,
	 *                              warning_trigger, repeat_alert and notify_restoral; null when there is an error.
	 * @param array|null  $state    thold_alert (0 normal, 1 low, 2 high), thold_fail_count and thold_warning_fail_count;
	 *                              null when there is an error.
	 * @param string|null $error    Null on success, or a code listed on TholdThreshold.
	 */
	public function __construct(
		public readonly ?array $settings = null,
		public readonly ?array $state = null,
		public readonly ?string $error = null
	) {
	}
}

/**
 * The outcome of TholdThreshold::replay().
 *
 * Each step has the sample's timestamp and value, its level (normal, warning, alert or missing),
 * the state it leaves, the notification due (alert, warning, alert_to_warning, restoral or null)
 * and repeat, which is true for a re-alert.
 */
final class TholdReplayResult {
	/**
	 * @param array       $steps One step for each sample, in order; empty when there is an error.
	 * @param array|null  $state The state after the last sample, to pass to the next replay; null when there is an error.
	 * @param string|null $error Null on success, or a code listed on TholdThreshold.
	 */
	public function __construct(
		public readonly array $steps,
		public readonly ?array $state,
		public readonly ?string $error = null
	) {
	}
}
