<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * How a drain of the notification queue scopes itself.
 *
 * thold_notify.php stamps its own identifier on the rows it intends to handle,
 * then drains. If the drain ignores that stamp, two overlapping runs mail the
 * same notifications.
 */

function thold_test_notification_queue_claim_queueQueries() {
		$queries = [];
	
		foreach (CactiStubs::$calls as $call) {
			if (strpos($call['sql'], 'notification_queue') !== false) {
				$sql = $call['sql'];
	
				foreach ($call['params'] as $param) {
					$placeholder = strpos($sql, '?');
	
					if ($placeholder === false) {
						break;
					}
	
					$sql = substr($sql, 0, $placeholder) . (int) $param . substr($sql, $placeholder + 1);
				}
	
				$queries[] = preg_replace('/\s+/', ' ', $sql);
			}
		}
	
		return $queries;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('a drain with an identifier only takes that processes rows', function () {
		thold_notification_execute(4242);

		$queries = thold_test_notification_queue_claim_queueQueries();

		expect($queries)->not->toBeEmpty();

		foreach ($queries as $sql) {
			expect($sql)->toContain('process_id = 4242');
		}
	
});

it('a drain without an identifier fails closed', function () {
		thold_notification_execute();

		expect(thold_test_notification_queue_claim_queueQueries())->toBe([]);
		expect(CactiStubs::$log)->not->toBeEmpty();
	
});

it('both stages that read the queue are scoped', function () {
		thold_notification_execute(77);

		$queries = thold_test_notification_queue_claim_queueQueries();

		// the non-device stage and the device stage each select from the queue
		expect($queries)->toHaveCount(2);

		foreach ($queries as $sql) {
			expect($sql)->toContain('process_id = 77');
		}
	
});

it('the drain respects a record limit', function () {
		thold_notification_execute(5, 10);

		$limited = array_filter(thold_test_notification_queue_claim_queueQueries(), static function ($sql) {
			return strpos($sql, 'LIMIT 10') !== false;
		});

		expect($limited)->not->toBeEmpty();
	
});

it('a claim recovers orphans then takes only unheld rows', function () {
		expect(thold_notification_claim(0))->toBe(0);
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);
		CactiStubs::willReturn('db_affected_rows', 3);

		expect(thold_notification_claim(4242))->toBe(3);

		$calls = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return $call['fn'] === 'db_execute_prepared';
		}));

		expect($calls)->toHaveCount(2);
		expect($calls[0]['sql'])->toContain('LEFT JOIN processes');
		expect($calls[0]['sql'])->toContain('p.pid IS NULL');
		expect($calls[0]['params'])->toBe(['thold_notify', 'child']);
		expect($calls[1]['sql'])->toContain('(next_attempt IS NULL OR next_attempt <= NOW())');
		expect($calls[1]['sql'])->toContain('AND process_id = 0');
		expect($calls[1]['sql'])->toContain('LIMIT 500');
		expect($calls[1]['params'])->toBe([4242]);
	
});

it('a claim skips the recovery update when no orphan exists', function () {
		thold_notification_claim(4242);
		$updates = CactiStubs::callsTo('db_execute_prepared');

		expect($updates)->toHaveCount(1);
		expect($updates[0]['sql'])->toContain('SET process_id = ?');
	
});

it('a release returns only the workers unfinished rows', function () {
		expect(thold_notification_release_claim(0))->toBeTrue();
		expect(thold_notification_release_claim(4242))->toBeTrue();

		$calls = CactiStubs::$calls;
		$call  = end($calls);

		expect($call['fn'])->toBe('db_execute_prepared');
		expect($call['sql'])->toContain('SET process_id = 0');
		expect($call['sql'])->toContain('AND event_processed = 0');
		expect($call['params'])->toBe([4242]);
	
});

it('database lease operations are connection scoped', function () {
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);

		expect(thold_notification_lock_name(2))->toBe('thold_notify_child_2');
		expect(thold_notification_acquire_lock(2))->toBeTrue();
		expect(thold_notification_owns_lock(2))->toBeTrue();
		expect(thold_notification_release_lock(2))->toBeTrue();

		expect(array_column(CactiStubs::$calls, 'sql'))->toBe([
				"SELECT GET_LOCK(CONCAT(DATABASE(), ':', ?), 0)",
				"SELECT IS_USED_LOCK(CONCAT(DATABASE(), ':', ?)) = CONNECTION_ID()",
				"SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':', ?))",
			]);

		foreach (CactiStubs::$calls as $call) {
			expect($call['params'])->toBe(['thold_notify_child_2']);
		}
	
});

it('registration requires the lease and handles query failures', function () {
		expect(thold_notification_register_process(2, 300, static function () {
			return false;
		}))->toBeFalse();
		expect(array_column(CactiStubs::$calls, 'fn'))->toBe(['cacti_log']);
		expect(CactiStubs::$log)->not->toBeEmpty();

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', false);

		expect(thold_notification_register_process(2, 300, static function () {
			return true;
		}))->toBeFalse();
		expect(array_column(CactiStubs::$calls, 'fn'))->toBe(['db_fetch_row_prepared', 'db_fetch_cell_prepared']);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		expect(thold_notification_register_process(2, 300, static function () {
			return true;
		}))->toBeTrue();
		expect(array_column(CactiStubs::$calls, 'fn'))->toBe(['db_fetch_row_prepared', 'register_process_start']);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('register_process_start', false);

		expect(thold_notification_register_process(2, 300, static function () {
			return true;
		}))->toBeFalse();
		$last = end(CactiStubs::$calls);
		expect($last['fn'])->toBe('db_fetch_cell_prepared');
		expect($last['sql'])->toContain('RELEASE_LOCK');
	
});

it('registration uses liveness and bounded heartbeat fallbacks', function () {
		$process = [
			'pid'               => 42,
			'started_at'        => 500,
			'heartbeat_at'      => 600,
			'current_timestamp' => 1000,
		];
		$lock = static function () {
			return true;
		};
		$same_process = static function () {
			return 600;
		};

		CactiStubs::willReturn('db_fetch_row_prepared', $process);
		expect(thold_notification_register_process(2, 300, $lock, static function () {
			return true;
		}, $same_process))->toBeFalse();

		CactiStubs::reset();
		$fresh                 = $process;
		$fresh['heartbeat_at'] = 900;
		CactiStubs::willReturn('db_fetch_row_prepared', $fresh);
		expect(thold_notification_register_process(2, 300, $lock, static function () {
			return null;
		}))->toBeFalse();

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', $fresh);
		expect(thold_notification_register_process(2, 300, $lock, static function () {
			return false;
		}))->toBeTrue();

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', $process);
		expect(thold_notification_register_process(2, 300, $lock, static function () {
			return null;
		}))->toBeTrue();

		CactiStubs::reset();
		$expired                      = $process;
		$expired['heartbeat_at']      = 100;
		$expired['current_timestamp'] = 2000;
		CactiStubs::willReturn('db_fetch_row_prepared', $expired);
		expect(thold_notification_register_process(2, 300, $lock, static function () {
			return true;
		}, static function () {
			return 1600;
		}))->toBeFalse();

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', $expired);
		expect(thold_notification_register_process(2, 300, $lock, static function () {
			return true;
		}, static function () {
			return 700;
		}))->toBeTrue();

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', $expired);
		expect(thold_notification_register_process(2, 300, $lock, static function () {
			return true;
		}, static function () {
			return false;
		}))->toBeFalse();

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', $process);
		expect(thold_notification_register_process(2, 300, $lock, static function () {
			return false;
		}))->toBeTrue();
		expect(array_column(CactiStubs::$calls, 'fn'))->toBe(['db_fetch_row_prepared', 'db_execute_prepared', 'unregister_process', 'register_process_start']);
		expect(CactiStubs::$calls[2]['params'])->toBe(['thold_notify', 'child', 2, 42]);
	
});

it('process probe distinguishes death from permission errors', function () {
		$missing = static function () {
			return false;
		};

		expect(thold_notification_probe_process(42, static function () {
			return 42;
		}))->toBeTrue();
		expect(thold_notification_probe_process(42, $missing, static function () {
			return true;
		}))->toBeTrue();
		expect(thold_notification_probe_process(42, $missing, $missing, static function () {
			return 1;
		}))->toBeTrue();
		expect(thold_notification_probe_process(42, $missing, $missing, static function () {
			return 3;
		}))->toBeFalse();
		expect(thold_notification_probe_process(42, $missing, false, false))->toBeNull();
		expect(thold_notification_probe_process(42, $missing, $missing, false))->toBeNull();
		expect(thold_notification_probe_process(42, $missing, $missing, static function () {
			return 99;
		}))->toBeNull();
		expect(thold_notification_probe_process(getmypid()))->toBeTrue();
		expect(thold_notification_probe_process(getmypid(), $missing))->toBeTrue();
		expect([false, null])->toContain(thold_notification_probe_process(2147483647, $missing, $missing));
		expect(thold_notification_probe_process(0))->toBeFalse();
	
});

it('process identity detects pid reuse', function () {
		expect(thold_notification_process_matches(0, 500, 1000))->toBeNull();
		expect(thold_notification_process_matches(42, 500, 1000, static function () {
			return 600;
		}))->toBeTrue();
		expect(thold_notification_process_matches(42, 500, 1000, static function () {
			return 495;
		}))->toBeTrue();
		expect(thold_notification_process_matches(42, 500, 1000, static function () {
			return 494;
		}))->toBeFalse();
		expect(thold_notification_process_matches(42, 500, 1000, static function () {
			return false;
		}))->toBeNull();
		expect(thold_notification_process_matches(42, 500, 1000, static function () {
			throw new RuntimeException('process probe failed');
		}))->toBeNull();
	
});

it('elapsed process time accepts linux and portable formats', function () {
		expect(thold_notification_elapsed_seconds('83'))->toBe(83);
		expect(thold_notification_elapsed_seconds('01:23'))->toBe(83);
		expect(thold_notification_elapsed_seconds('01:02:03'))->toBe(3723);
		expect(thold_notification_elapsed_seconds('1-01:02:03'))->toBe(90123);
		expect(thold_notification_elapsed_seconds('unknown'))->toBeFalse();
	
});

it('process age probe falls back to portable ps output', function () {
		$fields = [];
		$runner = static function ($field, $pid) use (&$fields) {
			$fields[] = [$field, $pid];

			return $field === 'etimes' ? [1, []] : [0, ['01:23']];
		};

		expect(thold_notification_probe_elapsed(42, $runner))->toBe(83);
		expect($fields)->toBe([['etimes', 42], ['etime', 42]]);
		expect(thold_notification_probe_elapsed(42, false))->toBeFalse();
		expect(thold_notification_probe_elapsed(42, static function () {
			return [0, ['unknown']];
		}))->toBeFalse();
		expect(thold_notification_probe_elapsed(42, static function () {
			throw new RuntimeException('ps failed');
		}))->toBeFalse();
	
});

it('default process identity probe is timezone independent', function () {
		$timezone = date_default_timezone_get();
		$now      = time();

		try {
			foreach (['UTC', 'America/Los_Angeles'] as $candidate) {
				date_default_timezone_set($candidate);
				expect(thold_notification_process_matches(getmypid(), $now, $now))->toBeTrue();
			}
		} finally {
			date_default_timezone_set($timezone);
		}
	
});

it('default unix probe keeps a live worker registered', function () {
		$now = time();
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'pid'               => getmypid(),
			'started_at'        => $now,
			'heartbeat_at'      => $now - 400,
			'current_timestamp' => $now,
		]);

		expect(thold_notification_register_process(2, 300, static function () {
			return true;
		}))->toBeFalse();
		expect(array_column(CactiStubs::$calls, 'fn'))->toBe(['db_fetch_row_prepared', 'db_fetch_cell_prepared', 'cacti_log']);
	
});

it('registration failure after reclaim releases the lease', function () {
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'pid'               => 42,
			'started_at'        => 500,
			'heartbeat_at'      => 600,
			'current_timestamp' => 1000,
		]);
		CactiStubs::willReturn('register_process_start', false);

		expect(thold_notification_register_process(2, 300, static function () {
			return true;
		}, static function () {
			return false;
		}))->toBeFalse();
		$last = end(CactiStubs::$calls);
		expect($last['fn'])->toBe('db_fetch_cell_prepared');
		expect($last['sql'])->toContain('RELEASE_LOCK');
	
});

it('a suspended run releases its claim and remains scoped', function () {
		CactiStubs::$configOptions['thold_notification_suspended'] = '1';
		CactiStubs::willReturn('db_affected_rows', 2);
		$heartbeats = 0;

		expect(thold_notification_run(77, 'all', static function () use (&$heartbeats) {
			$heartbeats++;
		}))->toBe(2);
		expect($heartbeats)->toBe(5);

		foreach (thold_test_notification_queue_claim_queueQueries() as $sql) {
			if (strpos($sql, 'SELECT *') !== false) {
				expect($sql)->toContain('process_id = 77');
			}
		}

		$calls   = CactiStubs::$calls;
		$release = end($calls);
		expect($release['fn'])->toBe('db_execute_prepared');
		expect($release['sql'])->toContain('SET process_id = 0');
		expect($release['params'])->toBe([77]);
	
});

it('a heartbeat failure cannot skip claim release', function () {
		CactiStubs::$configOptions['thold_notification_suspended'] = '1';
		$heartbeats                                                = 0;

		try {
			thold_notification_run(77, 'all', static function () use (&$heartbeats) {
				$heartbeats++;

				if ($heartbeats === 5) {
					throw new RuntimeException('heartbeat failed');
				}
			});

			$this->fail('Expected the heartbeat failure to propagate.');
		} catch (RuntimeException $error) {
			expect($error->getMessage())->toBe('heartbeat failed');
		}

		$calls   = CactiStubs::$calls;
		$release = end($calls);
		expect($release['fn'])->toBe('db_execute_prepared');
		expect($release['sql'])->toContain('SET process_id = 0');
		expect($release['params'])->toBe([77]);
	
});

it('queue loops heartbeat for every record', function () {
		$records = [
			['id' => 91, 'topic' => 'unknown-device'],
			['id' => 92, 'topic' => 'unknown-device'],
		];
		CactiStubs::willReturn('db_fetch_assoc_prepared', $records);
		CactiStubs::willReturn('db_fetch_assoc_prepared', $records);
		$heartbeats = 0;
		$heartbeat  = static function () use (&$heartbeats) {
			$heartbeats++;
		};

		process_device_notifications(77, 'all', 0, $heartbeat);
		process_non_device_notifications(77, 'all', 0, $heartbeat);

		expect($heartbeats)->toBe(4);

		$terminal = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return $call['fn'] === 'db_execute_prepared'
				&& strpos($call['sql'], 'error_code = 1, error_message') !== false;
		}));
		expect($terminal)->toHaveCount(4);

		foreach ($terminal as $call) {
			expect($call['sql'])->toContain('event_processed = 1');
			expect($call['params'][2])->toBe(77);
		}
	
});

it('unknown topic message is bound and truncated', function () {
		expect(thold_notification_reject_unknown_topic(91, 77, str_repeat('é', 200)))->toBeTrue();
		$call = end(CactiStubs::$calls);

		expect($call['fn'])->toBe('db_execute_prepared');
		expect(mb_strlen($call['params'][0], 'UTF-8'))->toBe(128);
		expect(array_slice($call['params'], 1))->toBe([91, 77]);
		expect($call['sql'])->toContain('AND process_id = ?');
	
});

it('completion database failure uses a safe terminal fallback', function () {
		CactiStubs::willReturn('db_execute_prepared', false);

		expect(thold_notification_complete('UPDATE notification_queue SET event_processed = 1', [77], [91], 77))->toBeTrue();
		$calls = CactiStubs::callsTo('db_execute_prepared');
		expect($calls)->toHaveCount(2);
		expect($calls[1]['sql'])->toContain('Completion update failed');
		expect($calls[1]['params'])->toBe([91, 77]);
	
});

it('completion aborts when both database updates fail', function () {
		CactiStubs::willReturn('db_execute_prepared', false);
		CactiStubs::willReturn('db_execute_prepared', false);

		expect(fn () => thold_notification_complete('UPDATE notification_queue SET event_processed = 1', [77], [91], 77))
			->toThrow(UnexpectedValueException::class, 'database update failed');
	
});

it('notification errors normalize invalid utf8', function () {
		$message = thold_notification_error_message("\xff\xfe" . str_repeat('a', 200));

		expect(mb_check_encoding($message, 'UTF-8'))->toBeTrue();
		expect(mb_strlen($message, 'UTF-8'))->toBeLessThanOrEqual(128);
	
});

it('completion rejects an empty claim', function () {
		expect(fn () => thold_notification_complete('UPDATE notification_queue SET event_processed = 1', [77], [], 77))
			->toThrow(RuntimeException::class, 'queue row(s)');
	
});

it('revoked single row claim is logged and aborts the drain', function () {
		CactiStubs::willReturn('db_affected_rows', 0);

		expect(fn () => thold_notification_complete(
			'UPDATE notification_queue SET event_processed = 1 WHERE id = ? AND process_id = ?',
			[91, 77],
			[91],
			77
		))->toThrow(RuntimeException::class, 'queue row(s) 91');

		expect(end(CactiStubs::$log))->toContain('process 77');
	
});

it('partially revoked grouped claim is logged and aborts the drain', function () {
		CactiStubs::willReturn('db_affected_rows', 1);

		expect(fn () => thold_notification_complete(
			'UPDATE notification_queue SET event_processed = 1 WHERE id IN (91, 92) AND process_id = ?',
			[77],
			[91, 92],
			77
		))->toThrow(RuntimeException::class, 'queue row(s) 91, 92');
	
});

it('device command and grouped mail complete', function () {
		CactiStubs::$configOptions['alert_deadnotify_one_mail'] = 'on';
		CactiStubs::$configOptions['alert_deadnotify_subject']  = 'Device alerts';
		CactiStubs::willReturn('mailer', str_repeat('é', 200));
		CactiStubs::willReturn('db_fetch_assoc_prepared', [
			[
				'id'         => 101,
				'topic'      => 'thold_dhost_cmd',
				'event_data' => json_encode([
					'environment' => ['THOLD_DEVICE_TEST=1'],
					'command'     => "printf '%0130d' 0",
					'data'        => ['id' => 7],
				]),
			],
			[
				'id'         => 102,
				'topic'      => 'thold_dhost_mail',
				'event_data' => json_encode([
					'from'        => ['sender@example.com'],
					'to'          => 'recipient@example.com',
					'cc'          => '',
					'bcc'         => '',
					'replyto'     => '',
					'subject'     => 'Device down',
					'body'        => '<body>Down</body>',
					'body_text'   => 'Down',
					'attachments' => [],
					'headers'     => [],
					'html'        => true,
				]),
			],
		]);
		$heartbeats = 0;

		process_device_notifications(77, 'all', 0, static function () use (&$heartbeats) {
			$heartbeats++;
		});
		putenv('THOLD_DEVICE_TEST');

		$updates = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return $call['fn'] === 'db_execute_prepared'
				&& (strpos($call['sql'], 'event_processed = 1') !== false
					|| strpos($call['sql'], 'attempt_count = CASE id') !== false);
		}));

		expect($updates)->toHaveCount(2);
		expect($updates[0]['params'][3])->toBe(101);
		expect($updates[0]['params'][4])->toBe(77);
		expect(strlen($updates[0]['params'][1]))->toBe(128);
		expect($updates[1]['params'][0])->toBe(1);
		expect(mb_strlen($updates[1]['params'][1], 'UTF-8'))->toBe(128);
		expect(array_slice($updates[1]['params'], -2))->toBe([102, 77]);
		expect($updates[0]['sql'])->toContain('AND process_id = ?');
		expect($updates[1]['sql'])->toContain('AND process_id = ?');
		expect($heartbeats)->toBe(3);
	
});

it('queued commands start from a cleared environment', function () {
		foreach (['thold_dhost_cmd' => 'process_device_notifications', 'thold_cmd' => 'process_non_device_notifications'] as $topic => $process) {
			CactiStubs::reset();
			putenv('THOLD_STALE=earlier command');
			CactiStubs::willReturn('db_fetch_assoc_prepared', [[
				'id'         => 103,
				'topic'      => $topic,
				'event_data' => json_encode([
					'environment' => ['THOLD_EXTERNAL_ID=INC-7'],
					'command'     => 'true',
					'data'        => ['id' => 7, 'trigger_cmd_high' => 'true'],
				]),
			]]);

			try {
				$process(77, 'all', 0);

				expect(getenv('THOLD_STALE'))->toBeFalse();
				expect(getenv('THOLD_EXTERNAL_ID'))->toBe('INC-7');
			} finally {
				thold_clear_environ();
			}
		}
	
});

it('individual device mail completion requires its owner', function () {
		CactiStubs::willReturn('mailer', str_repeat('é', 200));
		CactiStubs::willReturn('db_fetch_assoc_prepared', [[
			'id'         => 104,
			'topic'      => 'thold_dhost_mail',
			'event_data' => json_encode([
				'from'        => ['sender@example.com'],
				'to'          => 'recipient@example.com',
				'bcc'         => '',
				'replyto'     => '',
				'subject'     => 'Device down',
				'body'        => '<body>Down</body>',
				'body_text'   => 'Down',
				'attachments' => [['attachment' => base64_encode('attachment')]],
				'headers'     => [],
				'html'        => true,
			]),
		]]);

		process_device_notifications(77, 'all', 0);
		$call = end(CactiStubs::$calls);

		expect($call['sql'])->toContain('AND process_id = ?');
		expect(mb_strlen($call['params'][1], 'UTF-8'))->toBe(128);
		expect(array_slice($call['params'], -2))->toBe([104, 77]);
	
});

it('grouped device mail decodes each attachment once', function () {
		CactiStubs::$configOptions['alert_deadnotify_one_mail'] = 'on';

		$rows = [];

		foreach ([106 => 'first', 107 => 'second'] as $id => $image) {
			$rows[] = [
				'id'         => $id,
				'topic'      => 'thold_dhost_mail',
				'event_data' => json_encode([
					'from'        => ['sender@example.com'],
					'to'          => 'recipient@example.com',
					'cc'          => '',
					'bcc'         => '',
					'replyto'     => '',
					'subject'     => 'Device down',
					'body'        => '<body>Down</body>',
					'body_text'   => 'Down',
					'attachments' => [['attachment' => base64_encode("\x89PNG $image"), 'filename' => "$image.png"]],
					'headers'     => [],
					'html'        => true,
				]),
			];
		}

		CactiStubs::willReturn('db_fetch_assoc_prepared', $rows);
		CactiStubs::willReturn('db_affected_rows', 2);

		process_device_notifications(77, 'all', 0);

		expect(CactiStubs::$mail)->toHaveCount(1);
		expect(CactiStubs::$mail[0]['attachments'])->toBe([
			['attachment' => "\x89PNG first", 'filename' => 'first.png'],
			['attachment' => "\x89PNG second", 'filename' => 'second.png'],
		]);
	
});

it('non device command completes with its environment', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [[
			'id'         => 103,
			'topic'      => 'thold_cmd',
			'event_data' => json_encode([
				'environment' => ['THOLD_COMMAND_TEST=1'],
				'command'     => "printf '%0130d' 0",
				'data'        => ['id' => 8, 'trigger_cmd_high' => "printf '%0130d' 0"],
			]),
		]]);

		process_non_device_notifications(77, 'all', 0);
		putenv('THOLD_COMMAND_TEST');

		$call = end(CactiStubs::$calls);
		expect($call['fn'])->toBe('db_execute_prepared');
		expect($call['sql'])->toContain('event_processed = 1');
		expect(strlen($call['params'][1]))->toBe(128);
		expect($call['params'][3])->toBe(103);
		expect($call['params'][4])->toBe(77);
		expect($call['sql'])->toContain('AND process_id = ?');
	
});

it('non device mail completion requires its owner', function () {
		CactiStubs::willReturn('mailer', str_repeat('é', 200));
		CactiStubs::willReturn('db_fetch_assoc_prepared', [[
			'id'         => 105,
			'topic'      => 'thold_mail',
			'event_data' => json_encode([
				'from'        => ['sender@example.com'],
				'to'          => 'recipient@example.com',
				'bcc'         => '',
				'replyto'     => '',
				'subject'     => 'Threshold alert',
				'body'        => '<body>Alert</body>',
				'body_text'   => 'Alert',
				'attachments' => [],
				'headers'     => [],
				'html'        => true,
			]),
		]]);

		process_non_device_notifications(77, 'all', 0);
		$call = end(CactiStubs::$calls);

		expect($call['sql'])->toContain('AND process_id = ?');
		expect(mb_strlen($call['params'][1], 'UTF-8'))->toBe(128);
		expect(array_slice($call['params'], -2))->toBe([105, 77]);
	
});

it('cleanup releases and unregisters only once', function () {
		$registered = true;
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);

		expect(thold_notification_cleanup(77, 2, $registered))->toBeTrue();
		expect($registered)->toBeFalse();
		expect(array_column(CactiStubs::$calls, 'fn'))->toBe(['db_execute_prepared', 'unregister_process', 'db_fetch_cell_prepared']);

		expect(thold_notification_cleanup(77, 2, $registered))->toBeTrue();
		expect(CactiStubs::$calls)->toHaveCount(3);
	
});

it('cleanup reports a claim release failure', function () {
		$registered = true;
		CactiStubs::willReturn('db_execute_prepared', false);

		expect(thold_notification_cleanup(77, 2, $registered))->toBeFalse();
		expect($registered)->toBeFalse();
		expect(CactiStubs::$log)->not->toBeEmpty();
	
});

it('named shutdown is idempotent', function () {
		$GLOBALS['notification_registered'] = true;
		$GLOBALS['pid']                     = 77;
		$GLOBALS['thread']                  = 2;
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);

		thold_notification_shutdown();
		thold_notification_shutdown();

		expect($GLOBALS['notification_registered'])->toBeFalse();
		expect(CactiStubs::$calls)->toHaveCount(3);
	
});

it('main installs shutdown before registration and fails closed', function () {
		$events = [];

		expect(thold_notification_main(
			2,
			300,
			77,
			static function ($callback) use (&$events) {
				$events[] = 'shutdown:' . $callback;
			},
			static function ($thread, $timeout) use (&$events) {
				$events[] = "register:$thread:$timeout";

				return false;
			},
			static function () use (&$events) {
				$events[] = 'run';

				return 0;
			}
		))->toBeFalse();
		expect($events)->toBe(['shutdown:thold_notification_shutdown', 'register:2:300']);
		expect($GLOBALS['notification_registered'])->toBeFalse();
	
});

it('main logs and cleans up a registration exception', function () {
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);

		expect(thold_notification_main(
			2,
			300,
			77,
			static function () {
			},
			static function () {
				throw new RuntimeException('registration failed');
			},
			static function () {
				throw new RuntimeException('drain must not run');
			}
		))->toBeFalse();

		expect(end(CactiStubs::$log))->toContain('registration failed');
		expect($GLOBALS['notification_registered'])->toBeFalse();
		expect(array_column(CactiStubs::$calls, 'fn'))->toBe(['cacti_log', 'db_execute_prepared', 'unregister_process', 'db_fetch_cell_prepared']);
	
});

it('main runs the lease heartbeat and always cleans up', function () {
		$events = [];
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);

		expect(thold_notification_main(
			2,
			300,
			77,
			static function ($callback) use (&$events) {
				$events[] = 'shutdown:' . $callback;
			},
			static function ($thread, $timeout) use (&$events) {
				$events[] = "register:$thread:$timeout";

				return true;
			},
			static function ($pid, $limit, $heartbeat) use (&$events) {
				$events[] = "run:$pid:$limit";
				$heartbeat();

				return 4;
			}
		))->toBeTrue();
		expect($events)->toBe(['shutdown:thold_notification_shutdown', 'register:2:300', 'run:77:all']);
		expect($GLOBALS['notification_registered'])->toBeFalse();
		expect($GLOBALS['thread'])->toBe(2);
		expect(array_column(CactiStubs::$calls, 'fn'))->toContain('heartbeat_process');
		expect(end(CactiStubs::$log))->toContain('Notifications:4');
	
});

it('heartbeat throws as soon as the lease is lost', function () {
		CactiStubs::willReturn('db_fetch_cell_prepared', 0);

		expect(fn () => thold_notification_heartbeat(2))
			->toThrow(RuntimeException::class, 'Notification worker lease was lost.');
	
});

it('main logs lease loss and returns failure after cleanup', function () {
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);

		expect(thold_notification_main(
			2,
			300,
			77,
			static function () {
			},
			static function () {
				return true;
			},
			static function () {
				throw new RuntimeException('lease lost');
			}
		))->toBeFalse();
		expect($GLOBALS['notification_registered'])->toBeFalse();
		expect(end(CactiStubs::$log))->toContain('lease lost');
	
});
