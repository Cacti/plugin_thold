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

/** Bindings keep provider data independent of RRD identifiers. */
final class TholdSampleApi {
	/**
	 * Drain a bounded slice per binding as the authorized service account.
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function drain(array $context): array {
		$user = thold_api_realm($context);
		$keys = thold_api_statement("SELECT b.binding FROM plugin_thold_api_metrics b
			JOIN plugin_thold_api_samples s ON s.binding=b.binding JOIN host h ON h.id=b.device_id
			WHERE b.owner_id=? AND (h.poller_id=? OR CAST(? AS SIGNED)=0) AND s.status='pending'
			GROUP BY b.binding ORDER BY MIN(s.received),b.binding LIMIT 20",
			[$user, $context['poller_id'] ?? 0, $context['poller_id'] ?? 0])->fetchAll(PDO::FETCH_COLUMN);
		$results = [];

		foreach ($keys as $key) {
			try {
				$results[$key] = self::process($context,$key);
			} catch (RuntimeException $error) {
				// The samples stay pending. The oldest binding comes first on every run,
				// so its failure must not keep the others from being evaluated.
				$results[$key] = ['error'=>$error->getMessage()];
			}
		}

		return $results;
	}

	private const EMPTY_STATE = ['thold_alert'=>0, 'thold_fail_count'=>0, 'thold_warning_fail_count'=>0];

	/** @param array<string,mixed> $record */
	private static function key(array $record): string {
		$dims = $record['dimensions'] ?? [];

		if (!is_array($dims) || count($dims) > 16 || !is_int($record['device_id'] ?? null) || $record['device_id'] < 1) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		foreach (['provider', 'metric'] as $field) {
			if (!is_string($record[$field] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$record[$field])) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		foreach ($dims as $key=>$value) {
			if (!is_string($key) || (!is_string($value) && !is_int($value)) || strlen((string)$value) > 128) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		ksort($dims);

		return hash('sha256',serialize([$record['provider'], $record['metric'], $record['device_id'], $dims]));
	}

	/** @param array<string,mixed> $context */
	private static function access(array $context,int $device,int $graph): int {
		$user = thold_api_realm($context);

		if (!is_device_allowed($device,$user) || ($graph && !is_graph_allowed($graph,$user))
			|| (isset($context['poller_id']) && (int) db_fetch_cell_prepared('SELECT poller_id FROM host WHERE id=?',[$device]) !== $context['poller_id'])) {
			throw new RuntimeException('NOT_FOUND');
		}

		return $user;
	}

	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $metric
	 * @param array<string,mixed> $definition
	 */
	public static function register(array $context,array $metric,array $definition,int $listId = 0): string {
		thold_api_realm($context,'thold.php');
		$key   = self::key($metric);
		$graph = $metric['graph_id'] ?? 0;

		if (!is_string($metric['units'] ?? null) || !preg_match('/^[a-zA-Z0-9_%\/.-]{1,40}$/D',$metric['units'])
			|| !is_int($metric['interval'] ?? null) || $metric['interval'] < 1 || $metric['interval'] > 86400
			|| !is_int($graph) || $graph < 0 || $listId < 0) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$user = self::access($context,$metric['device_id'],$graph);

		if ($graph && !thold_api_statement('SELECT id FROM graph_local WHERE id=? AND host_id=?',[$graph, $metric['device_id']])->fetchColumn()) {
			throw new RuntimeException('NOT_FOUND');
		}

		if ($listId) {
			thold_api_realm($context,'notify_lists.php');

			if (!thold_api_statement('SELECT id FROM plugin_notification_lists WHERE id=?',[$listId])->fetchColumn()) {
				throw new RuntimeException('NOT_FOUND');
			}
		}

		TholdEvaluationApi::evaluate($context,$definition,self::EMPTY_STATE,['value'=>null, 'timestamp'=>0]);
		thold_api_statement('INSERT INTO plugin_thold_api_metrics
			(binding,owner_id,device_id,graph_id,name,units,period,definition,state,list_id) VALUES (?,?,?,?,?,?,?,?,?,?)',
			[$key, $user, $metric['device_id'], $graph, $metric['provider'] . '.' . $metric['metric'], $metric['units'], $metric['interval'],
				json_encode($definition), json_encode(self::EMPTY_STATE), $listId]);

		return $key;
	}

	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	private static function binding(array $context,string $key): array {
		// Serialize submissions and evaluation of this binding on the same connection.
		thold_api_statement('UPDATE plugin_thold_api_metrics SET active=active WHERE binding=? AND owner_id=?',[$key, thold_api_user($context)]);
		$binding = thold_api_statement('SELECT * FROM plugin_thold_api_metrics WHERE binding=? AND owner_id=?',
			[$key, $context['user_id']])->fetch(PDO::FETCH_ASSOC);

		if (!$binding) {
			throw new RuntimeException('NOT_FOUND');
		}

		self::access($context,(int)$binding['device_id'],(int)$binding['graph_id']);

		return $binding;
	}

	/**
	 * @param  array<string,mixed>  $context
	 * @param  array<string,mixed>  $sample
	 * @return array<string,string>
	 */
	public static function submit(array $context,array $sample): array {
		return self::batch($context,[$sample])[0];
	}

	/**
	 * @param  array<string,mixed>            $context
	 * @param  array<int,array<string,mixed>> $samples
	 * @return list<array<string,string>>
	 */
	public static function batch(array $context,array $samples): array {
		if (!array_is_list($samples) || !$samples || count($samples) > 500) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return thold_api_transaction(static function () use ($context,$samples) {
			$receipts = [];

			foreach ($samples as $sample) {
				$key     = self::key($sample);
				$binding = self::binding($context,$key);
				$now     = time();
				$at      = $sample['timestamp'] ?? null;
				$value   = $sample['value'] ?? null;

				if (!is_int($at) || $at < $now - 86400 || $at > $now || !array_key_exists('value',$sample)
					|| ($value !== null && (!is_numeric($value) || !is_finite((float)$value)))
					|| !is_string($sample['sample_id'] ?? null) || trim($sample['sample_id']) === '' || strlen($sample['sample_id']) > 255
					|| ($sample['units'] ?? $binding['units']) !== $binding['units']
					|| ($sample['interval'] ?? (int)$binding['period']) !== (int)$binding['period']) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}

				$receipt = hash('sha256',$key . ':' . $sample['sample_id']);
				$payload = json_encode(['timestamp'=>$at, 'value'=>$value],JSON_THROW_ON_ERROR);
				$digest  = hash('sha256',$payload);
				$stored  = thold_api_statement('SELECT digest,status FROM plugin_thold_api_samples WHERE receipt=?',[$receipt])->fetch(PDO::FETCH_ASSOC);

				if ($stored && $stored['digest'] !== $digest) {
					throw new RuntimeException('SAMPLE_CONFLICT');
				}

				if (!$stored) {
					thold_api_statement("INSERT INTO plugin_thold_api_samples (receipt,binding,digest,event_time,received,payload,status)
						VALUES (?,?,?,?,?,?,'pending')",[$receipt, $key, $digest, $at, $now, $payload]);
				}

				$receipts[] = ['receipt'=>$receipt, 'status'=>$stored['status'] ?? 'pending'];
			}

			return $receipts;
		});
	}

	/**
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function process(array $context,string $key,int $limit = 100): array {
		if ($limit < 1 || $limit > 500 || !in_array($context['source'] ?? '',['cli', 'poller'],true)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$events = thold_api_transaction(static function () use ($context,$key,$limit) {
			$b          = self::binding($context,$key);
			$state      = json_decode($b['state'],true);
			$definition = json_decode($b['definition'],true);
			$events     = [];
			$pending    = thold_api_statement("SELECT receipt,payload FROM plugin_thold_api_samples WHERE binding=? AND status='pending'
				ORDER BY event_time, receipt LIMIT $limit",[$key])->fetchAll(PDO::FETCH_ASSOC);

			foreach ($pending as $row) {
				$sample     = json_decode($row['payload'],true);
				$at         = $sample['timestamp'];
				$status     = 'late';
				$transition = null;

				if ($at > (int)$b['last_sample']) {
					$d                = TholdEvaluationApi::evaluate($context,$definition,$state,$sample);
					$state            = $d['state'];
					$b['last_sample'] = $at;
					$status           = $d['level'] === 'missing' ? 'missing' : 'done';

					if (!$b['active'] && $d['triggered']) {
						$b['active'] = 1;
						$transition  = 'breached';
					} elseif ($b['active'] && $d['level'] === 'recovery') {
						$b['active'] = 0;
						$transition  = 'recovered';
					}

					if ($transition !== null) {
						$events[] = ['transition'=>$transition, 'receipt'=>$row['receipt'], 'time'=>$at];

						if ($b['list_id']) {
							self::notify($b,$transition);
						}
					}
				}

				thold_api_statement('UPDATE plugin_thold_api_samples SET status=?,transition=? WHERE receipt=?',[$status, $transition, $row['receipt']]);
			}

			thold_api_statement('UPDATE plugin_thold_api_metrics SET state=?,last_sample=?,active=? WHERE binding=?',
				[json_encode($state), $b['last_sample'], $b['active'], $key]);

			return $events;
		});

		foreach ($events as $event) {
			thold_api_event('thold_threshold_' . $event['transition'],$key,$event['receipt'],$event['time'],$context['user_id']);
		}

		return $events;
	}

	/** @param array<string,mixed> $binding */
	private static function notify(array $binding,string $transition): void {
		$list  = (int)$binding['list_id'];
		$route = thold_api_statement("SELECT emails, bcc_emails FROM plugin_notification_lists WHERE id=? AND enabled='on'",[$list])->fetch(PDO::FETCH_ASSOC);
		$to    = trim((string)($route['emails'] ?? ''));
		$bcc   = trim((string)($route['bcc_emails'] ?? ''));

		if ($to === '' && $bcc === '') {
			throw new RuntimeException('UNAVAILABLE');
		}

		$subject = $binding['name'] . ' ' . $transition;
		$mail    = ['from'=> [read_config_option('settings_from_email'), read_config_option('settings_from_name')],
			'to'             => $to, 'cc'=>'', 'bcc'=>$bcc, 'replyto'=>'', 'subject'=>$subject,
			'body'           => $subject, 'body_text'=>$subject, 'attachments'=>[], 'headers'=>[], 'html'=>false];
		thold_api_statement("INSERT INTO notification_queue (topic,notification_list_id,host_id,object_name,event_data)
			VALUES ('thold_mail',?,?,?,?)",[$list, $binding['device_id'], $binding['name'], json_encode($mail,JSON_THROW_ON_ERROR)]);
	}

	/** @param array<string,mixed> $context */
	public static function prune(array $context,string $key): int {
		return thold_api_transaction(static function () use ($context,$key) {
			self::binding($context,$key);
			$old = thold_api_statement("SELECT receipt FROM plugin_thold_api_samples WHERE binding=? AND status<>'pending'
				AND received < ? ORDER BY received LIMIT 500",[$key, time() - 172800])->fetchAll(PDO::FETCH_COLUMN);

			foreach ($old as $receipt) {
				thold_api_statement('DELETE FROM plugin_thold_api_samples WHERE receipt=?',[$receipt]);
			}

			return count($old);
		});
	}
}
