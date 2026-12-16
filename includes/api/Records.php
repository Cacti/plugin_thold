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

/** @internal Use the same primary connection for the entire transaction. */
function thold_api_db(): PDO {
	global $local_db_cnn_id, $remote_db_cnn_id, $config;

	$db = ($config['poller_id'] ?? 1) > 1 ? $remote_db_cnn_id : $local_db_cnn_id;

	if (!$db instanceof PDO) {
		throw new RuntimeException('UNAVAILABLE');
	}

	return $db;
}

/** @param array<mixed> $params */
function thold_api_statement(string $sql, array $params = []): PDOStatement {
	try {
		$stmt = thold_api_db()->prepare($sql);

		if (!$stmt || !$stmt->execute($params)) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return $stmt;
	} catch (PDOException $error) {
		throw new RuntimeException('UNAVAILABLE');
	}
}

function thold_api_transaction(callable $work): mixed {
	$db = thold_api_db();

	if ($db->inTransaction()) {
		throw new RuntimeException('UNAVAILABLE');
	}

	try {
		$db->beginTransaction();
		$result = $work();
		$db->commit();

		return $result;
	} catch (Throwable $error) {
		if (thold_api_db()->inTransaction()) {
			$db->rollBack();
		}

		throw $error instanceof PDOException ? new RuntimeException('UNAVAILABLE') : $error;
	}
}

/** @param array<string,mixed> $context */
function thold_api_realm(array $context, string $file = 'thold_graph.php'): int {
	$user = thold_api_user($context);
	$id   = (int) db_fetch_cell_prepared('SELECT id FROM plugin_realms WHERE plugin = ? AND FIND_IN_SET(?, file)', ['thold', $file]);

	if (!$id || !(int) read_config_option('auth_method') || !is_realm_allowed($id + 100, $user) || !thold_api_enabled($user)) {
		throw new RuntimeException('FORBIDDEN');
	}

	return $user;
}

/** Cacti keeps a disabled account's realms, so is_realm_allowed() alone still accepts it. */
function thold_api_enabled(int $user): bool {
	return (bool) db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id = ? AND enabled = 'on'", [$user]);
}

/**
 * @param  array<string,mixed> $context
 * @return array<string,mixed>
 */
function thold_api_row(array $context, int $id, bool $write = false): array {
	$user = thold_api_realm($context, $write ? 'thold.php' : 'thold_graph.php');
	$row  = thold_api_statement('SELECT t.*, h.poller_id FROM thold_data t
		JOIN graph_local g ON g.id=t.local_graph_id AND g.host_id=t.host_id
		JOIN host h ON h.id=g.host_id WHERE t.id=?', [$id])->fetch(PDO::FETCH_ASSOC);

	if (!$row || (isset($context['poller_id']) && (int) $row['poller_id'] !== $context['poller_id'])
		|| !is_graph_allowed((int) $row['local_graph_id'], $user)) {
		throw new RuntimeException('NOT_FOUND');
	}

	return $row;
}

/** @param array<string,mixed> $row */
function thold_api_episode(array $row): string {
	return hash('sha256', implode(':', [$row['id'], $row['lastchanged'], $row['thold_alert'], $row['bl_alert']]));
}

/** @internal */
function thold_api_event(string $hook, int|string $id, string $event, int $time, int $user): void {
	api_plugin_hook_function($hook, ['event_id'=>hash('sha256', "$hook:$id:$event"), 'time'=>$time, 'id'=>$id, 'user_id'=>$user]);
}

final class TholdStateApi {
	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function get(array $context, int $id): array {
		$row     = thold_api_row($context,$id);
		$active  = (bool) ($row['thold_alert'] || $row['bl_alert']);
		$changed = strtotime($row['lastchanged']);

		return ['value'=> $row['lastread'], 'last_evaluation'=>$row['lasttime'], 'active'=>$active,
			'episode'     => $active ? thold_api_episode($row) : null, 'last_changed'=>$row['lastchanged'],
			'duration'    => $active && $changed > 0 ? max(0,time() - $changed) : 0,
			'recovered'   => !$active && (bool) $row['prev_thold_alert'], 'acknowledgment'=>$row['acknowledgment'],
			'state'       => ['thold_alert'=> (int) $row['thold_alert'], 'thold_fail_count'=>(int) $row['thold_fail_count'],
				'thold_warning_fail_count'    => (int) $row['thold_warning_fail_count']]];
	}
}

final class TholdEventApi {
	/**
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function byDevice(array $context,int $device,int $since,int $until,int $before = 0,int $limit = 100): array {
		$user = thold_api_realm($context);

		if ($since < 0 || $until <= $since || $before < 0 || $limit < 1 || $limit > 500) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$rows = thold_api_statement('SELECT l.id,l.local_graph_id,l.threshold_id,l.time,l.status,l.type,l.description FROM plugin_thold_log l JOIN host h ON h.id=l.host_id
			WHERE l.host_id=? AND l.time>=? AND l.time<? AND (CAST(? AS SIGNED)=0 OR l.id<?) AND (h.poller_id=? OR CAST(? AS SIGNED)=0) ORDER BY l.id DESC',
			[$device, $since, $until, $before, $before, $context['poller_id'] ?? 0, $context['poller_id'] ?? 0]);
		$events = [];

		while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
			if (is_graph_allowed((int)$row['local_graph_id'],$user)) {
				$events[] = $row;

				if (count($events) === $limit) {
					break;
				}
			}
		}

		return $events;
	}

	/**
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function history(array $context, int $id, int $since, int $until, int $before = 0, int $limit = 100): array {
		$row = thold_api_row($context, $id);

		if ($since < 0 || $until <= $since || $before < 0 || $limit < 1 || $limit > 500) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return thold_api_statement("SELECT id, time, status, type, threshold_value, current, description FROM plugin_thold_log
			WHERE threshold_id = ? AND host_id = ? AND local_graph_id = ? AND time >= ? AND time < ?
			AND (CAST(? AS SIGNED) = 0 OR id < ?) ORDER BY id DESC LIMIT $limit",
			[$id, $row['host_id'], $row['local_graph_id'], $since, $until, $before, $before])->fetchAll(PDO::FETCH_ASSOC);
	}
}

final class TholdAcknowledgmentApi {
	/**
	 * @param array<string,mixed> $context
	 */
	public static function change(array $context, int $id, string $episode, string $action, string $reason): int {
		if (!in_array($action,['acknowledge', 'suspend', 'resume'],true) || trim($reason) === '' || strlen($reason) > 180) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$now   = time();
		$event = thold_api_transaction(static function () use ($context,$id,$episode,$action,$reason,$now) {
			$row  = thold_api_row($context,$id,true);
			$next = $action === 'resume' ? 'on' : '';

			if ((!$row['thold_alert'] && !$row['bl_alert']) || $episode !== thold_api_episode($row)
				|| ($action !== 'acknowledge' && $row['reset_ack'] !== 'on') || $row['acknowledgment'] === $next) {
				throw new RuntimeException('STALE_EVENT');
			}

			$changed = thold_api_statement('UPDATE thold_data SET acknowledgment = ? WHERE id = ? AND lastchanged = ?
				AND thold_alert = ? AND bl_alert = ? AND acknowledgment = ? AND local_graph_id = ? AND reset_ack = ?',
				[$next, $id, $row['lastchanged'], $row['thold_alert'], $row['bl_alert'], $row['acknowledgment'], $row['local_graph_id'], $row['reset_ack']]);

			if (!$changed->rowCount()) {
				throw new RuntimeException('STALE_EVENT');
			}

			thold_api_statement('INSERT INTO plugin_thold_log
				(time,host_id,local_graph_id,threshold_id,threshold_value,current,status,type,description)
				VALUES (?,?,?,?,?,?,99,99,?)', [$now, $row['host_id'], $row['local_graph_id'], $id, '', (string)$row['lastread'],
				$action . ' by user ' . $context['user_id'] . ' [' . substr($episode,0,16) . '] ' . $reason]);

			return (int) thold_api_db()->lastInsertId();
		});

		thold_api_event('thold_threshold_acknowledged',$id,(string)$event,$now,$context['user_id']);

		return $event;
	}
}

final class TholdNotificationApi {
	/**
	 * Publish a terminal failure only on a change from pending to failed.
	 * @param  array<string,mixed> $context
	 * @param  list<int>           $previous
	 * @return list<int>
	 */
	public static function publishFailures(array $context,int $id,array $previous): array {
		$failed = [];

		foreach (self::attempts($context,$id)['attempts'] as $row) {
			if ($row['event_processed'] && $row['error_code'] > 0) {
				$key      = (int)$row['id'];
				$failed[] = $key;

				if (!in_array($key,$previous,true)) {
					thold_api_event('thold_notification_failed',$id,(string)$key,time(),$context['user_id']);
				}
			}
		}

		return $failed;
	}

	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,int>
	 */
	public static function counts(array $context): array {
		thold_api_realm($context, 'notify_queue.php');
		$counts = ['pending'=>0, 'claimed'=>0, 'retrying'=>0, 'failed'=>0, 'completed'=>0];
		$params = [];
		$where  = '';

		if (isset($context['poller_id'])) {
			$where    = ' WHERE host_id IN (SELECT id FROM host WHERE poller_id = ?)';
			$params[] = $context['poller_id'];
		}

		$rows = thold_api_statement("SELECT CASE WHEN event_processed <> 0 AND error_code > 0 THEN 'failed'
			WHEN event_processed <> 0 THEN 'completed' WHEN process_id <> 0 THEN 'claimed'
			WHEN attempt_count > 0 OR next_attempt IS NOT NULL THEN 'retrying' ELSE 'pending' END AS bucket,
			COUNT(*) AS total FROM notification_queue $where GROUP BY bucket", $params);

		foreach ($rows as $row) {
			$counts[$row['bucket']] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function attempts(array $context, int $id): array {
		thold_api_realm($context, 'notify_queue.php');
		$row = thold_api_row($context,$id);

		return ['alert_list'=> $row['notify_alert'], 'warning_list'=>$row['notify_warning'],
			'attempts'         => thold_api_statement("SELECT id,topic,notification_list_id,attempt_count,next_attempt,event_processed,error_code
				FROM notification_queue WHERE object_id=? AND host_id=? AND topic IN ('thold_mail','thold_cmd')
				ORDER BY id DESC LIMIT 100", [$id, $row['host_id']])->fetchAll(PDO::FETCH_ASSOC)];
	}
}

final class TholdDependencyApi {
	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function describe(array $context, int $id): array {
		thold_api_row($context,$id);
		$info  = ['parents'=>[], 'children'=>[], 'suppressed'=>false];
		$edges = thold_api_statement('SELECT parent_id, child_id FROM plugin_thold_api_dependencies
			WHERE parent_id=? OR child_id=?', [$id, $id]);

		foreach ($edges as $edge) {
			$parent                                   = (int) $edge['child_id'] === $id;
			$other                                    = (int) ($parent ? $edge['parent_id'] : $edge['child_id']);
			$state                                    = TholdStateApi::get($context,$other);
			$info[$parent ? 'parents' : 'children'][] = $other;

			if ($parent && $state['active']) {
				$info['suppressed'] = true;
			}
		}

		return $info;
	}
}
