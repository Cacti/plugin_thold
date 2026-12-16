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
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function find(array $context, string $by, int $id, int $after = 0, int $limit = 100): array {
		$user   = thold_api_realm($context);
		$column = ['device'=>'host_id', 'graph'=>'local_graph_id', 'data_source'=>'local_data_id'][$by] ?? '';

		if (!$column || $id < 1 || $after < 0 || $limit < 1 || $limit > 500) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$result = [];
		$rows   = thold_api_statement("SELECT t.id,t.local_graph_id,t.host_id,t.local_data_id,t.name_cache,t.thold_template_id,
			t.template_enabled,t.thold_type,t.thold_enabled,t.thold_per_enabled,h.poller_id
			FROM thold_data t JOIN graph_local g ON g.id=t.local_graph_id AND g.host_id=t.host_id
			JOIN host h ON h.id=t.host_id WHERE t.$column=? AND t.id>? ORDER BY t.id",[$id, $after]);

		foreach ($rows as $row) {
			if ((!isset($context['poller_id']) || $context['poller_id'] === (int)$row['poller_id']) && is_graph_allowed((int)$row['local_graph_id'],$user)) {
				$result[] = $row;

				if (count($result) === $limit) {
					break;
				}
			}
		}

		return $result;
	}

	/** @param array<string,mixed> $fields */
	public static function validate(array $fields): void {
		if (!$fields || array_diff_key($fields,array_flip(self::EDITABLE))) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		foreach ($fields as $key=>$value) {
			if (in_array($key,['thold_fail_trigger', 'thold_warning_fail_trigger', 'repeat_alert'],true)
				? (!is_int($value) || $value < 0 || $value > 2147483647)
				: ($value !== null && $value !== '' && (!is_numeric($value) || !is_finite((float)$value) || strlen((string)$value) > 100))) {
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

	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $fields
	 */
	public static function create(array $context, int $graph, int $rrd, string $name, array $fields): int {
		self::validate($fields);
		$user = thold_api_realm($context,'thold.php');

		if (trim($name) === '' || strlen($name) > 150 || !is_graph_allowed($graph,$user)) {
			throw new RuntimeException('NOT_FOUND');
		}

		$source = thold_api_statement('SELECT DISTINCT g.host_id, g.graph_template_id, d.local_data_id, d.data_source_name,
			l.data_template_id, h.poller_id FROM graph_local g JOIN host h ON h.id=g.host_id
			JOIN graph_templates_item i ON i.local_graph_id=g.id JOIN data_template_rrd d ON i.task_item_id=d.id
			JOIN data_local l ON l.id=d.local_data_id AND l.host_id=g.host_id WHERE g.id=? AND d.id=?',[$graph, $rrd])->fetch(PDO::FETCH_ASSOC);

		if (!$source || (isset($context['poller_id']) && $context['poller_id'] !== (int)$source['poller_id'])) {
			throw new RuntimeException('NOT_FOUND');
		}

		unset($source['poller_id']);
		$record = $source + $fields + ['local_graph_id'=> $graph, 'data_template_rrd_id'=>$rrd, 'name'=>$name, 'name_cache'=>$name,
			'thold_type'                                  => 0, 'thold_enabled'=>'on', 'thold_per_enabled'=>'on', 'template_enabled'=>'', 'lasttime'=>date('Y-m-d H:i:s'), 'lastchanged'=>date('Y-m-d H:i:s')];
		$keys = implode(',',array_keys($record));
		$bind = implode(',',array_fill(0,count($record),'?'));
		thold_api_statement("INSERT INTO thold_data ($keys) VALUES ($bind)",array_values($record));

		return (int) thold_api_db()->lastInsertId();
	}

	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $fields
	 */
	public static function update(array $context, int $id, array $fields): void {
		self::validate($fields);
		$row = thold_api_row($context,$id,true);

		if ($row['template_enabled'] === 'on' || (int)$row['thold_type'] !== 0) {
			throw new RuntimeException('LOCKED_DEFINITION');
		}

		self::validate($fields + array_intersect_key($row,array_flip(array_slice(self::EDITABLE,0,4))));
		$set = implode('=?, ',array_keys($fields)) . '=?';
		thold_api_statement("UPDATE thold_data SET $set WHERE id=? AND local_graph_id=? AND template_enabled!='on' AND thold_type=0",
			[...array_values($fields), $id, $row['local_graph_id']]);
	}

	/** @param array<string,mixed> $context */
	public static function setEnabled(array $context,int $id,bool $enabled): bool {
		$row  = thold_api_row($context,$id,true);
		$flag = $enabled ? 'on' : '';

		return thold_api_statement('UPDATE thold_data SET thold_per_enabled=?,thold_fail_count=0,thold_warning_fail_count=0,
			bl_fail_count=0,thold_alert=0,bl_alert=0 WHERE id=? AND local_graph_id=? AND thold_per_enabled<>?',
			[$flag, $id, $row['local_graph_id'], $flag])->rowCount() === 1;
	}
}

final class TholdTemplateApi {
	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function preview(array $context,int $id,int $template): array {
		thold_api_realm($context,'thold_templates.php');
		$row    = thold_api_row($context,$id,true);
		$fields = implode(',',TholdThresholdApi::EDITABLE);
		$values = thold_api_statement("SELECT $fields FROM thold_template WHERE id=? AND data_template_id=?
			AND data_source_name=? AND thold_type=0",[$template, $row['data_template_id'], $row['data_source_name']])->fetch(PDO::FETCH_ASSOC);

		if (!$values || (int)$row['thold_template_id'] !== $template || (int)$row['thold_type'] !== 0) {
			throw new RuntimeException('NOT_FOUND');
		}

		return ['linked'=>$row['template_enabled'] === 'on', 'changes'=>array_diff_assoc($values,$row), 'values'=>$values];
	}

	/**
	 * @param  array<string,mixed> $context
	 * @param  list<int>           $targets
	 * @return array<int,string>
	 */
	public static function apply(array $context,int $template,array $targets): array {
		$result = [];

		foreach (array_unique($targets) as $id) {
			$preview = self::preview($context,$id,$template);

			if (!$preview['linked'] || !$preview['changes']) {
				$result[$id] = $preview['linked'] ? 'current' : 'overridden';

				continue;
			}

			$set     = implode('=?, ',TholdThresholdApi::EDITABLE) . '=?';
			$updated = thold_api_statement("UPDATE thold_data SET $set WHERE id=? AND thold_template_id=? AND template_enabled='on' AND thold_type=0",
				[...array_values($preview['values']), $id, $template])->rowCount();
			$result[$id] = $updated ? 'updated' : 'stale';

			if ($updated) {
				thold_api_event('thold_template_applied',$id,$template . serialize($preview['changes']),time(),$context['user_id']);
			}
		}

		return $result;
	}
}

final class TholdBaselineApi {
	/**
	 * @param  array<string,mixed>                    $context
	 * @param  list<array{timestamp:int,value:mixed}> $samples
	 * @return array<string,mixed>
	 */
	public static function calculate(array $context,array $samples,int $since,int $until,int $minimum,float $down,float $up): array {
		thold_api_user($context);

		if ($since < 0 || $since >= $until || $minimum < 1 || $down < 0 || $up < 0 || !is_finite($down + $up)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$values = [];

		foreach ($samples as $sample) {
			$time  = $sample['timestamp'];
			$value = $sample['value'];

			if ($time >= $since && $time < $until && is_numeric($value) && is_finite((float)$value)) {
				$values[$time] = (float)$value;
			}
		}

		if (count($values) < $minimum) {
			return ['status'=>'insufficient_history', 'count'=>count($values)];
		}

		$mean = array_sum($values) / count($values);

		return ['status'=>'ok', 'count'=>count($values), 'mean'=>$mean, 'thold_low'=>$mean - abs($mean) * $down / 100, 'thold_hi'=>$mean + abs($mean) * $up / 100];
	}
}
