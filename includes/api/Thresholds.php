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

trait TholdThresholdOperations {
	/**
	 * List visible thresholds in ascending ID order.
	 *
	 * @param array  $context Trusted caller.
	 * @param string $by      Device, graph or data_source selector.
	 * @param int    $id      Selected ID.
	 * @param int    $after   Exclusive threshold ID cursor.
	 * @param int    $limit   Maximum rows to return.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function find(array $context, string $by, int $id, int $after = 0, int $limit = 100): array {
		$filter = ['device' => 'device_id', 'graph' => 'graph_id', 'data_source' => 'data_source_id'][$by] ?? null;

		if (!$filter) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return self::page($context, [$filter => $id, 'after' => $after, 'limit' => $limit])['items'];
	}

	/**
	 * Validate proposed Hi/Low fields without modifying a threshold.
	 *
	 * @param array<string,mixed> $fields Limits, trigger counts and repeat interval.
	 *
	 * @return void
	 */
	public static function validate(array $fields): void {
		if (!$fields || array_diff_key($fields, array_flip(self::EDITABLE))) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		foreach ($fields as $key => $value) {
			if (in_array($key, ['thold_fail_trigger', 'thold_warning_fail_trigger', 'repeat_alert'], true)
				? (!is_int($value) || $value < 0 || $value > 2147483647)
				: ($value !== null && $value !== '' && (!is_numeric($value) || !is_finite((float) $value) || strlen((string) $value) > 100))) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		foreach (['thold_', 'thold_warning_'] as $prefix) {
			if (is_numeric($fields[$prefix . 'low'] ?? '') && is_numeric($fields[$prefix . 'hi'] ?? '')
				&& $fields[$prefix . 'low'] >= $fields[$prefix . 'hi']) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}
	}
}
