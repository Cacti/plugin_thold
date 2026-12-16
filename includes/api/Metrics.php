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
 * Durable, single-binding batches. The administrator binds a provider to
 * a dedicated principal and specifies the limits and routing, never the sender.
 */
final class TholdSampleApi {
	public const RETRY_WINDOW  = 86400;
	public const BATCH_LIMIT   = 100;
	public const BINDING_LIMIT = 32;

	private const INITIAL = ['thold_alert' => 0, 'thold_fail_count' => 0, 'thold_warning_fail_count' => 0];

	/**
	 * Resolve principal ownership once. A principal assigned to multiple
	 * providers cannot submit for any of them, even if one is paused.
	 *
	 * @param array $bindings Explicit server configuration.
	 *
	 * @return array<int,string|false> Provider names or ambiguous owners.
	 */
	private static function owners(array $bindings): array {
		if (cacti_sizeof($bindings) > self::BINDING_LIMIT) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$owners = [];

		foreach ($bindings as $binding) {
			$user = $binding['user_id'] ?? null;

			if (is_int($user)) {
				$name          = $binding['provider'] ?? false;
				$owners[$user] = is_string($name) && ($owners[$user] ?? $name) === $name ? $name : false;
			}
		}

		return $owners;
	}

	/**
	 * Validate the server-side grant and recheck the service, provider, device,
	 * graph and collector on every operation, including worker claims.
	 *
	 * @param array      $context Caller supplied by the trusted adapter.
	 * @param int        $id      Provisioned binding ID.
	 * @param array|null $owners  Principal ownership map for this poll.
	 * @param bool       $lock    Serialize an existing binding before opening a read snapshot.
	 *
	 * @return array<string,mixed>
	 */
	private static function grant(array $context, int $id, ?array $owners = null, bool $lock = false): array {
		global $config;

		$user     = thold_api_user($context);
		$bindings = $config['thold_metric_bindings'] ?? [];
		$grant    = $bindings[$id] ?? null;

		if ($id < 1 || !is_array($grant) || ($grant['enabled'] ?? false) !== true || ($grant['user_id'] ?? null) !== $user
			|| !is_string($grant['provider'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $grant['provider'])) {
			throw new RuntimeException('FORBIDDEN');
		}

		$owners ??= self::owners($bindings);

		if (($owners[$user] ?? false) !== $grant['provider']) {
			throw new RuntimeException('FORBIDDEN');
		}

		$grant += ['graph_id' => 0, 'notification_list_id' => 0, 'dimensions' => []];

		foreach (['device_id', 'graph_id', 'interval', 'revision', 'notification_list_id'] as $field) {
			if (!is_int($grant[$field] ?? null) || $grant[$field] < (in_array($field, ['graph_id', 'notification_list_id'], true) ? 0 : 1)
				|| $grant[$field] > 4294967295) {
				throw new RuntimeException('UNAVAILABLE');
			}
		}

		if (!is_string($grant['metric'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $grant['metric'])
			|| !is_string($grant['units'] ?? null) || $grant['units'] === '' || strlen($grant['units']) > 64
			|| !is_array($grant['dimensions']) || cacti_sizeof($grant['dimensions']) > 16
			|| !is_array($grant['definition'] ?? null) || isset($grant['definition']['type']) || isset($grant['definition']['mode'])) {
			throw new RuntimeException('UNAVAILABLE');
		}

		foreach ($grant['dimensions'] as $key => $value) {
			if (!is_string($key) || (!is_string($value) && !is_int($value)) || strlen($key) > 64 || strlen((string) $value) > 128) {
				throw new RuntimeException('UNAVAILABLE');
			}
		}

		ksort($grant['dimensions']);
		ksort($grant['definition']);

		try {
			TholdEvaluationApi::evaluate($context, $grant['definition'], self::INITIAL, ['timestamp' => 0, 'value' => null]);
		} catch (InvalidArgumentException) {
			throw new RuntimeException('UNAVAILABLE');
		}

		// MariaDB may report "record changed" for a locking read if the
		// transaction already saw an older snapshot. Serialize first, before
		// looking up current permissions or reading any receipts.
		if ($lock && !thold_api_rows('SELECT binding_id FROM plugin_thold_metric_binding
			WHERE binding_id = ? AND provider = ? AND user_id = ? FOR UPDATE', [$id, $grant['provider'], $user])) {
			throw new RuntimeException('NOT_FOUND');
		}

		thold_api_viewer($context);

		if (!api_plugin_is_enabled($grant['provider'], true)) {
			throw new RuntimeException('FORBIDDEN');
		}

		$rows = thold_api_rows("SELECT h.poller_id, h.hostname FROM host AS h
			INNER JOIN user_auth AS u ON u.id = ? AND u.enabled = 'on'
			LEFT JOIN graph_local AS gl ON gl.id = ? AND gl.host_id = h.id
			WHERE h.id = ? AND (? = 0 OR gl.id IS NOT NULL)", [$user, $grant['graph_id'], $grant['device_id'], $grant['graph_id']]);

		if (!$rows || (isset($context['poller_id']) && $context['poller_id'] !== (int) $rows[0]['poller_id'])
			|| !is_device_allowed($grant['device_id'], $user) || ($grant['graph_id'] && !is_graph_allowed($grant['graph_id'], $user))) {
			throw new RuntimeException('NOT_FOUND');
		}

		return $grant + ['hostname' => $rows[0]['hostname']];
	}

	/**
	 * Serialize bounded records before writing to transactional storage.
	 *
	 * @param array $record Validated data.
	 *
	 * @return string Canonical JSON.
	 */
	private static function encode(array $record): string {
		$data = json_encode($record, JSON_THROW_ON_ERROR);

		if (strlen($data) > 8192) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return $data;
	}

	/**
	 * Ensure that all tables in the transaction use the same local InnoDB database.
	 *
	 * @param bool $queue Whether to require the mail queue.
	 *
	 * @return void
	 */
	private static function storage(bool $queue): void {
		$tables = ['plugin_thold_metric_binding', 'plugin_thold_metric_sample', 'plugin_thold_metric_event'];

		if ($queue) {
			$tables[] = 'notification_queue';
		}

		$marks = implode(',', array_fill(0, cacti_sizeof($tables), '?'));
		$rows  = thold_api_rows("SELECT TABLE_NAME FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN ($marks)", $tables);

		if (cacti_sizeof($rows) !== cacti_sizeof($tables)) {
			throw new RuntimeException('UNAVAILABLE');
		}
	}

	/**
	 * Resolve a binding without modifying it. Reject reuse of an ID for a
	 * different source or definition until explicitly registered.
	 *
	 * @param int   $id    Provisioned ID.
	 * @param array $grant Checked server configuration.
	 * @param bool  $lock  Lock the binding for one atomic submission or poll.
	 *
	 * @return array<string,mixed>
	 */
	private static function binding(int $id, array $grant, bool $lock): array {
		$rows = thold_api_rows('SELECT provider, user_id, host_id, graph_id, metadata, definition, revision,
			state, last_time, last_reading FROM plugin_thold_metric_binding WHERE binding_id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
		$row = $rows[0] ?? null;

		if (!$row || $row['provider'] !== $grant['provider'] || (int) $row['user_id'] !== $grant['user_id']
			|| (int) $row['host_id'] !== $grant['device_id'] || (int) $row['graph_id'] !== $grant['graph_id']) {
			throw new RuntimeException('NOT_FOUND');
		}

		if ((int) $row['revision'] !== $grant['revision'] || $row['definition'] !== self::encode($grant['definition'])
			|| $row['metadata'] !== self::metadata($grant)) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return $row;
	}

	/**
	 * Extract only the stable, public metric fields.
	 *
	 * @param array $grant Provisioned binding.
	 *
	 * @return string JSON metadata.
	 */
	private static function metadata(array $grant): string {
		return self::encode(['metric' => $grant['metric'], 'units' => $grant['units'], 'interval' => $grant['interval'], 'dimensions' => $grant['dimensions']]);
	}

	/**
	 * Resolve the adapter's stable metric identity against explicit configuration.
	 * A proposed registration must agree with the authorized definition and list.
	 *
	 * @param array      $context    Trusted caller.
	 * @param array      $record     Provider metadata, optionally accompanied by a sample.
	 * @param array|null $definition Expected limits at registration.
	 * @param int        $listId     Expected route at registration.
	 *
	 * @return int Administrator-assigned binding ID.
	 */
	private static function resolve(array $context, array $record, ?array $definition = null, int $listId = 0): int {
		global $config;

		$user       = thold_api_user($context);
		$dimensions = $record['dimensions'] ?? [];

		if (!is_array($dimensions) || cacti_sizeof($dimensions) > 16 || !is_int($record['device_id'] ?? null)
			|| $record['device_id'] < 1 || !is_string($record['provider'] ?? null) || !is_string($record['metric'] ?? null)
			|| !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $record['provider']) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $record['metric'])
			|| (isset($record['interval']) && (!is_int($record['interval']) || $record['interval'] < 1))
			|| (isset($record['units']) && (!is_string($record['units']) || $record['units'] === ''))) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		foreach ($dimensions as $key => $value) {
			if (!is_string($key) || (!is_string($value) && !is_int($value)) || strlen($key) > 64 || strlen((string) $value) > 128) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}
		}

		ksort($dimensions);
		$ids      = [];
		$bindings = $config['thold_metric_bindings'] ?? [];

		if (cacti_sizeof($bindings) > self::BINDING_LIMIT) {
			throw new RuntimeException('UNAVAILABLE');
		}

		foreach ($bindings as $id => $binding) {
			$expected = $binding['dimensions'] ?? [];

			if (!is_int($id) || !is_array($expected) || ($binding['user_id'] ?? null) !== $user
				|| ($binding['device_id'] ?? null) !== $record['device_id'] || ($binding['provider'] ?? null) !== $record['provider']
				|| ($binding['metric'] ?? null) !== $record['metric']
				|| (isset($record['graph_id']) && ($binding['graph_id'] ?? 0) !== $record['graph_id'])) {
				continue;
			}

			ksort($expected);

			if ($dimensions === $expected) {
				$ids[] = $id;
			}
		}

		if (cacti_sizeof($ids) !== 1) {
			throw new RuntimeException('NOT_FOUND');
		}

		$binding = $bindings[$ids[0]];

		if ((isset($record['units']) && $record['units'] !== $binding['units'])
			|| (isset($record['interval']) && $record['interval'] !== $binding['interval'])) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		if ($definition !== null && ($definition != $binding['definition'] || $listId !== ($binding['notification_list_id'] ?? 0))) {
			throw new RuntimeException('FORBIDDEN');
		}

		return $ids[0];
	}

	/**
	 * Register the exact binding approved by the installation administrator.
	 * Repeating registration preserves the cursor and state.
	 *
	 * @param array      $context    Trusted provider principal.
	 * @param array|int  $metric     Metadata or configured binding ID.
	 * @param array|null $definition Expected limits for a metadata registration.
	 * @param int        $listId     Expected notification route.
	 *
	 * @return int Registered ID.
	 */
	public static function register(array $context, array|int $metric, ?array $definition = null, int $listId = 0): int {
		$id = is_int($metric) ? $metric : self::resolve($context, $metric, $definition, $listId);

		return thold_api_transaction(static function () use ($context, $id) {
			// There may be no binding row yet. Serialize the provider's first
			// registrations on its account before opening a consistent read.
			if (!thold_api_rows("SELECT id FROM user_auth WHERE id = ? AND enabled = 'on' FOR UPDATE", [thold_api_user($context)])) {
				throw new RuntimeException('FORBIDDEN');
			}

			$grant = self::grant($context, $id);
			self::storage($grant['notification_list_id'] > 0);

			if ($grant['notification_list_id']) {
				thold_api_viewer($context, 'notify_lists.php');

				if (!thold_api_rows('SELECT id FROM plugin_notification_lists WHERE id = ?', [$grant['notification_list_id']])) {
					throw new RuntimeException('NOT_FOUND');
				}
			}

			$metadata = self::metadata($grant);
			$identity = hash('sha256', self::encode([$grant['device_id'], $grant['graph_id'], $grant['metric'], $grant['dimensions']]));

			thold_api_write('INSERT INTO plugin_thold_metric_binding
				(binding_id, provider, identity_hash, user_id, host_id, graph_id, metadata, revision, definition, state)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE binding_id = binding_id',
				[$id, $grant['provider'], $identity, $grant['user_id'], $grant['device_id'], $grant['graph_id'],
					$metadata, $grant['revision'], self::encode($grant['definition']), self::encode(self::INITIAL)]);
			self::binding($id, $grant, true);

			return $id;
		});
	}

	/**
	 * Read the effective metric definition and latest proposed state.
	 *
	 * @param array $context Trusted provider.
	 * @param int   $id      Registered binding ID.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(array $context, int $id): array {
		$row = self::binding($id, self::grant($context, $id), false);

		return ['binding_id' => $id, 'provider' => $row['provider'], 'revision' => (int) $row['revision'],
			'metadata'          => self::decode($row['metadata']), 'definition' => self::decode($row['definition']),
			'state'             => self::decode($row['state']), 'lastread' => $row['last_reading'], 'timestamp' => $row['last_time']];
	}

	/**
	 * Avoid exposing stored payloads or JSON diagnostics to providers.
	 *
	 * @param string $json Persisted record.
	 *
	 * @return array<string,mixed>
	 */
	private static function decode(string $json): array {
		$data = json_decode($json, true);

		if (!is_array($data)) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return $data;
	}

	/**
	 * Submit one sample to a provisioned binding.
	 *
	 * @param array $context Trusted provider.
	 * @param array $sample  Binding, provider, sample ID, value and UTC second.
	 *
	 * @return array{receipt:int,status:string} Durable receipt and current status.
	 */
	public static function submit(array $context, array $sample): array {
		return self::batch($context, [$sample])[0];
	}

	/**
	 * Submit at most 100 samples for one binding in a single transaction.
	 * Deduplicate before applying the accepted event-time window.
	 *
	 * @param array $context Trusted provider.
	 * @param array $samples Ordered list of sample records.
	 *
	 * @return list<array{receipt:int,status:string}> Receipts in caller order.
	 */
	public static function batch(array $context, array $samples): array {
		thold_api_user($context);

		if (!$samples || !array_is_list($samples) || cacti_sizeof($samples) > self::BATCH_LIMIT || !is_array($samples[0])) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		if (!isset($samples[0]['binding_id'])) {
			$id       = self::resolve($context, $samples[0]);
			$identity = array_diff_key($samples[0], array_flip(['sample_id', 'timestamp', 'value']));

			foreach ($samples as $index => $sample) {
				if (!is_array($sample) || array_diff_key($sample, array_flip(['sample_id', 'timestamp', 'value'])) !== $identity
					|| array_diff_key($identity, array_flip(['provider', 'metric', 'device_id', 'graph_id', 'interval', 'units', 'dimensions']))) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}

				$samples[$index] = ['binding_id' => $id, 'provider' => $identity['provider']] + array_diff_key($sample, $identity);
			}
		}

		if (!is_int($samples[0]['binding_id'])) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		return thold_api_transaction(static function () use ($context, $samples) {
			$id    = $samples[0]['binding_id'];
			$grant = self::grant($context, $id, null, true);
			self::storage(false);
			self::binding($id, $grant, false);
			$unique = [];
			$keys   = [];

			foreach ($samples as $sample) {
				if (!is_array($sample) || ($sample['binding_id'] ?? null) !== $id || ($sample['provider'] ?? '') !== $grant['provider']
					|| array_diff_key($sample, array_flip(['binding_id', 'provider', 'sample_id', 'value', 'timestamp']))
					|| !is_string($sample['sample_id'] ?? null) || !preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $sample['sample_id'])
					|| !is_int($sample['timestamp'] ?? null) || $sample['timestamp'] < 0 || !array_key_exists('value', $sample)
					|| ($sample['value'] !== null && (!is_numeric($sample['value']) || !is_finite((float) $sample['value'])))) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}

				$key    = $sample['sample_id'];
				$value  = $sample['value'] === null ? null : (float) $sample['value'];
				$digest = hash('sha256', self::encode([$sample['timestamp'], $value]));

				if (isset($unique[$key]) && $unique[$key]['digest'] !== $digest) {
					throw new RuntimeException('SAMPLE_CONFLICT');
				}

				$unique[$key] = ['digest' => $digest, 'value' => $value, 'timestamp' => $sample['timestamp']];
				$keys[]       = $key;
			}

			$marks = implode(',', array_fill(0, cacti_sizeof($unique), '?'));
			$sql   = "SELECT id, sample_id, digest, status FROM plugin_thold_metric_sample
				WHERE binding_id = ? AND provider = ? AND sample_id IN ($marks) FOR UPDATE";
			$params   = array_merge([$id, $grant['provider']], array_map('strval', array_keys($unique)));
			$receipts = [];

			foreach (thold_api_rows($sql, $params) as $existing) {
				if ($unique[$existing['sample_id']]['digest'] !== $existing['digest']) {
					throw new RuntimeException('SAMPLE_CONFLICT');
				}

				$receipts[$existing['sample_id']] = ['receipt' => (int) $existing['id'], 'status' => $existing['status']];
			}

			$now  = time();
			$rows = $values = [];

			foreach (array_diff_key($unique, $receipts) as $key => $sample) {
				if ($sample['timestamp'] < $now - self::RETRY_WINDOW || $sample['timestamp'] > $now + $grant['interval']) {
					throw new RuntimeException('EXPIRED');
				}

				$rows[]  = "(?, ?, ?, ?, ?, ?, ?, 'pending', ?)";
				$payload = self::encode(['value' => $sample['value'], 'definition' => $grant['definition']]);
				array_push($values, $id, $grant['provider'], (string) $key, $sample['digest'], $sample['timestamp'], $now, $grant['revision'], $payload);
			}

			if ($rows) {
				thold_api_write('INSERT INTO plugin_thold_metric_sample
					(binding_id, provider, sample_id, digest, event_time, received, revision, status, payload) VALUES ' . implode(',', $rows), $values);

				foreach (thold_api_rows($sql, $params) as $receipt) {
					$receipts[$receipt['sample_id']] = ['receipt' => (int) $receipt['id'], 'status' => $receipt['status']];
				}
			}

			if (cacti_sizeof($receipts) !== cacti_sizeof($unique)) {
				throw new RuntimeException('UNAVAILABLE');
			}

			return array_map(static fn ($key) => $receipts[$key], $keys);
		});
	}

	/**
	 * Process one due batch under the binding lock. A worker crash releases
	 * the lock and rolls back state, receipt, event and mail handoff together.
	 *
	 * @param array $context Trusted poller.
	 * @param int   $key     Binding ID.
	 * @param int   $limit   Number of due samples to process.
	 *
	 * @return list<array<string,mixed>> Committed transitions.
	 */
	public static function process(array $context, int $key, int $limit = 100): array {
		thold_api_user($context);

		if ($limit < 1 || $limit > self::BATCH_LIMIT) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		if (!in_array($context['source'], ['poller', 'cli'], true)) {
			throw new RuntimeException('FORBIDDEN');
		}

		return self::run($context, $key, null, $limit);
	}

	/**
	 * Process one binding. Only poll() can supply a prevalidated ownership map.
	 *
	 * @param array      $context Poller caller.
	 * @param int        $id      Registered binding ID.
	 * @param array|null $owners  Preflighted poll or null for standalone processing.
	 * @param int        $limit   Maximum samples to process.
	 *
	 * @return list<array<string,mixed>> Committed transitions.
	 */
	private static function run(array $context, int $id, ?array $owners, int $limit = self::BATCH_LIMIT): array {
		$events = thold_api_transaction(static function () use ($context, $id, $owners, $limit) {
			$grant = self::grant($context, $id, $owners, true);

			if ($owners === null) {
				self::storage($grant['notification_list_id'] > 0);
			}

			$row     = self::binding($id, $grant, false);
			$now     = time();
			$samples = thold_api_rows("SELECT id, event_time, revision, payload FROM plugin_thold_metric_sample
				WHERE binding_id = ? AND status = 'pending' AND event_time <= ?
				ORDER BY event_time, id LIMIT $limit FOR UPDATE", [$id, $now]);

			$state  = self::decode($row['state']);
			$cursor = $row['last_time'];
			$value  = $row['last_reading'];
			$events = $complete = [];
			$route  = null;

			foreach ($samples as $sample) {
				$time = (int) $sample['event_time'];

				if ($cursor !== null && $time <= $cursor) {
					$complete['late'][] = $sample['id'];

					continue;
				}

				$payload = self::decode($sample['payload']);

				if ((int) $sample['revision'] !== $grant['revision'] || $payload['definition'] !== self::decode($row['definition'])
					|| !array_key_exists('value', $payload)) {
					throw new RuntimeException('UNAVAILABLE');
				}

				$cursor   = $time;
				$value    = $payload['value'];
				$limits   = $payload['definition'];
				$decision = TholdEvaluationApi::evaluate($context, $limits, $state, ['timestamp' => $cursor, 'value' => $value]);
				$restore  = $decision['level'] === 'recovery' &&
					(($limits['trigger'] && $state['thold_fail_count'] >= $limits['trigger']) ||
						($limits['warning_trigger'] && $state['thold_warning_fail_count'] >= $limits['warning_trigger']));

				if ($decision['triggered'] || $decision['eased'] || $restore) {
					$event = [
						'provider'   => $grant['provider'], 'binding_id' => $id, 'receipt_id' => (int) $sample['id'],
						'device_id'  => $grant['device_id'], 'graph_id' => $grant['graph_id'], 'timestamp' => $time,
						'transition' => $decision['level'], 'reason' => $decision['reason'], 'repeat' => $decision['repeat']
					];
					thold_api_write('INSERT INTO plugin_thold_metric_event
						(binding_id, receipt_id, event_time, revision, transition, reason, state)
						VALUES (?, ?, ?, ?, ?, ?, ?)', [$id, $sample['id'], $time, $sample['revision'],
							$event['transition'], $event['reason'], self::encode($decision['state'])]);
					$event['event_id'] = thold_api_insert_id();

					if ($grant['notification_list_id']) {
						$route ??= self::route($grant['notification_list_id']);
						self::enqueue($event, $grant, $route, $value);
					}

					$events[] = $event;
				}

				$state                                            = $decision['state'];
				$complete[$value === null ? 'missing' : 'done'][] = $sample['id'];
			}

			if ($complete) {
				thold_api_write('UPDATE plugin_thold_metric_binding SET state = ?, last_time = ?, last_reading = ? WHERE binding_id = ?',
					[self::encode($state), $cursor, $value, $id]);

				foreach ($complete as $status => $ids) {
					$marks = implode(',', array_fill(0, cacti_sizeof($ids), '?'));
					thold_api_write("UPDATE plugin_thold_metric_sample SET status = ?, completed = ?
						WHERE binding_id = ? AND id IN ($marks)", array_merge([$status, $now, $id], $ids));
				}
			}

			self::cleanup($id, $now);

			return $events;
		});

		foreach ($events as $event) {
			thold_api_emit($event['transition'] === 'recovery' ? 'thold_threshold_recovered' : 'thold_threshold_breached', $event);
		}

		foreach ($events as $key => $event) {
			$events[$key] += ['time' => $event['timestamp'], 'receipt' => $event['receipt_id'], 'level' => $event['transition']];
			$events[$key]['transition'] = $event['transition'] === 'recovery' ? 'recovered' : 'breached';
		}

		return $events;
	}

	/**
	 * Resolve a configured route once per batch and never fall back to sending inline.
	 *
	 * @param int $list Approved list ID.
	 *
	 * @return array Mail addresses.
	 */
	private static function route(int $list): array {
		$rows = thold_api_rows("SELECT emails, bcc_emails FROM plugin_notification_lists WHERE id = ? AND enabled = 'on' FOR UPDATE", [$list]);

		$to  = trim((string) ($rows[0]['emails'] ?? ''));
		$bcc = trim((string) ($rows[0]['bcc_emails'] ?? ''));

		if (read_config_option('thold_notification_queue', true) !== 'on' || ($to === '' && $bcc === '')) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return ['emails' => $to, 'bcc_emails' => $bcc];
	}

	/**
	 * Write the existing mail worker format. Object zero cannot collide with an RRD threshold.
	 *
	 * @param array $event Stable event identity.
	 * @param array $grant Binding configuration.
	 * @param array $route Approved recipients.
	 * @param float $value Reading.
	 *
	 * @return void
	 */
	private static function enqueue(array $event, array $grant, array $route, float $value): void {
		$name    = $grant['provider'] . '.' . $grant['metric'];
		$subject = $name . ' ' . $event['transition'] . ' #' . $event['event_id'];
		$mail    = [
			'from'        => [read_config_option('thold_from_email') ?: 'cacti@' . gethostname(), read_config_option('thold_from_name') ?: 'Cacti'],
			'to'          => $route['emails'], 'cc' => '', 'bcc' => $route['bcc_emails'], 'replyto' => '',
			'subject'     => $subject, 'body' => '', 'body_text' => self::encode($event + ['value' => $value, 'units' => $grant['units']]),
			'attachments' => [], 'headers' => [], 'html' => false, 'metric_event_id' => $event['event_id']
		];
		thold_api_write("INSERT INTO notification_queue (notification_list_id, topic, object_id, object_name, host_id, hostname,
			delay_start, delay_end, event_time, event_processed_time, event_data)
			VALUES (?, 'thold_mail', 0, ?, ?, ?, NOW(), NOW(), FROM_UNIXTIME(?), NOW(), ?)",
			[$grant['notification_list_id'], substr($name, 0, 128), $grant['device_id'], substr($grant['hostname'], 0, 64),
				$event['timestamp'], self::encode($mail)]);
		thold_api_write('UPDATE plugin_thold_metric_event SET queue_id = ? WHERE id = ?', [thold_api_insert_id(), $event['event_id']]);
	}

	/**
	 * Claim only the requesting provider's pending bindings, oldest receipts first.
	 *
	 * @param array $context Trusted CLI or collector.
	 *
	 * @return array<int,array> Committed transitions by binding.
	 */
	public static function drain(array $context): array {
		$user = thold_api_viewer($context);

		if (!in_array($context['source'], ['poller', 'cli'], true)) {
			throw new RuntimeException('FORBIDDEN');
		}

		$grants = $GLOBALS['config']['thold_metric_bindings'] ?? [];
		$owners = self::owners($grants);
		$ids    = [];

		foreach ($grants as $id => $grant) {
			if (is_int($id) && ($grant['user_id'] ?? null) === $user && ($grant['enabled'] ?? false) === true) {
				$ids[] = $id;
			}
		}

		if (!$ids) {
			return [];
		}

		self::storage(true);
		$marks    = implode(',', array_fill(0, cacti_sizeof($ids), '?'));
		$bindings = thold_api_rows("SELECT b.binding_id FROM plugin_thold_metric_binding b
			INNER JOIN plugin_thold_metric_sample s ON s.binding_id = b.binding_id
			INNER JOIN host h ON h.id = b.host_id
			WHERE b.user_id = ? AND (h.poller_id = ? OR CAST(? AS SIGNED) = 0)
			AND s.status = 'pending' AND s.event_time <= ? AND b.binding_id IN ($marks)
			GROUP BY b.binding_id ORDER BY MIN(s.received), b.binding_id",
			array_merge([$user, $context['poller_id'] ?? 0, $context['poller_id'] ?? 0, time()], $ids));
		$events = [];

		foreach ($bindings as $binding) {
			$id = (int) $binding['binding_id'];

			try {
				$events[$id] = self::run($context, $id, $owners);
			} catch (RuntimeException $error) {
				// Leave this binding pending. Other bindings can still advance.
				$events[$id] = ['error' => $error->getMessage()];
			}
		}

		return $events;
	}

	/**
	 * Prune completed work for one authorized binding.
	 *
	 * @param array $context Trusted provider.
	 * @param int   $key     Binding ID.
	 *
	 * @return int Deleted receipts.
	 */
	public static function prune(array $context, int $key): int {
		return thold_api_transaction(static function () use ($context, $key) {
			self::grant($context, $key, null, true);
			self::storage(false);

			return self::cleanup($key, time());
		});
	}

	/**
	 * Drop terminal receipts only after the retry window and history retention.
	 * Preserve references to mail still in the delivery queue.
	 *
	 * @param int $id  Locked binding ID.
	 * @param int $now Current Unix second.
	 *
	 * @return int Removed receipt count.
	 */
	private static function cleanup(int $id, int $now): int {
		$days      = (int) (read_config_option('thold_log_storage') ?: 31);
		$threshold = $now - self::RETRY_WINDOW;

		thold_api_write("UPDATE plugin_thold_metric_sample SET payload = NULL
			WHERE binding_id = ? AND completed < ? AND status <> 'pending' AND payload IS NOT NULL LIMIT 500", [$id, $threshold]);

		if ($days < 0) {
			return 0;
		}

		$cutoff = min($threshold, $now - 86400 * $days);
		thold_api_write("DELETE FROM plugin_thold_metric_event WHERE binding_id = ? AND event_time < ?
			AND EXISTS (SELECT 1 FROM plugin_thold_metric_sample s WHERE s.id = receipt_id AND s.completed < ? AND s.status <> 'pending')
			AND NOT EXISTS (SELECT 1 FROM notification_queue q WHERE q.id = queue_id AND q.event_processed = 0) LIMIT 500", [$id, $cutoff, $cutoff]);
		thold_api_write("DELETE FROM plugin_thold_metric_sample WHERE binding_id = ? AND completed < ? AND status <> 'pending'
			AND NOT EXISTS (SELECT 1 FROM plugin_thold_metric_event e WHERE e.receipt_id = plugin_thold_metric_sample.id) LIMIT 500", [$id, $cutoff]);

		return (int) db_affected_rows();
	}

	/**
	 * Poll a bounded set of local bindings. Validate database colocation once
	 * per pass, then recheck individual permissions inside each transaction.
	 *
	 * @param int $poller Current collector ID.
	 *
	 * @return void
	 */
	public static function poll(int $poller): void {
		global $config;

		$bindings = $config['thold_metric_bindings'] ?? [];

		if (!$bindings) {
			return;
		}

		try {
			$owners = self::owners($bindings);
			$ids    = [];

			foreach ($bindings as $id => $grant) {
				if (is_int($id) && ($grant['enabled'] ?? false) === true) {
					$ids[] = $id;
				}
			}

			if (!$ids) {
				return;
			}

			self::storage(true);
			$marks = implode(',', array_fill(0, cacti_sizeof($ids), '?'));
			$local = thold_api_rows("SELECT b.binding_id FROM plugin_thold_metric_binding AS b
				INNER JOIN host AS h ON b.host_id = h.id
				WHERE h.poller_id = ? AND b.binding_id IN ($marks)", array_merge([$poller], $ids));
		} catch (Throwable) {
			cacti_log('WARNING: Cannot load Thold metric bindings', false, 'THOLD');

			return;
		}

		foreach ($local as $row) {
			$id = (int) $row['binding_id'];

			try {
				self::run(['user_id' => $bindings[$id]['user_id'] ?? null, 'source' => 'poller', 'poller_id' => $poller], $id, $owners);
			} catch (Throwable) {
				cacti_log("WARNING: Cannot process Thold metric binding $id", false, 'THOLD');
			}
		}
	}
}
